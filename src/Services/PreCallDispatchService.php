<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Mime\Email;
use Throwable;
use VentureDrake\LaravelCrm\Mail\PreCallTouchpointMail;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\PreCallTouchpoint;

class PreCallDispatchService
{
    public function __construct(
        protected PreCallSequenceService $sequenceService,
        protected EmailAccountMailerService $accountMailerService,
    ) {}

    /**
     * Claim and dispatch all due pending pre-call touchpoints atomically.
     *
     * @return array{claimed: int, sent: int, failed: int, skipped: int}
     */
    public function dispatchDue(?CarbonInterface $now = null, int $limit = 50): array
    {
        $nowUtc = ($now ? Carbon::instance($now) : now())->copy()->utc();

        $candidates = PreCallTouchpoint::query()
            ->where('status', PreCallTouchpoint::STATUS_PENDING)
            ->whereNotNull('scheduled_for')
            ->where('scheduled_for', '<=', $nowUtc)
            ->whereHas('booking', function ($query): void {
                $query->whereIn('status', PreCallBooking::DISPATCHABLE_STATUSES);
            })
            ->orderBy('scheduled_for')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        $stats = [
            'claimed' => 0,
            'sent' => 0,
            'failed' => 0,
            'skipped' => 0,
        ];

        foreach ($candidates as $candidate) {
            // Atomic claim: prevents double-sends across overlapping cron ticks or workers.
            $claimedRows = PreCallTouchpoint::query()
                ->where('id', $candidate->id)
                ->where('status', PreCallTouchpoint::STATUS_PENDING)
                ->update([
                    'status' => PreCallTouchpoint::STATUS_PROCESSING,
                    'updated_at' => now(),
                ]);

            if ($claimedRows !== 1) {
                $stats['skipped']++;

                continue;
            }

            $stats['claimed']++;
            $touchpoint = $candidate->fresh(['booking.lead', 'booking.emailAccount']);
            if (! $touchpoint || ! $touchpoint->booking) {
                $stats['skipped']++;

                continue;
            }

            $ok = $this->sendTouchpoint($touchpoint, $nowUtc);
            if ($ok) {
                $stats['sent']++;
            } else {
                $stats['failed']++;
            }
        }

        return $stats;
    }

    public function sendTouchpoint(PreCallTouchpoint $touchpoint, ?CarbonInterface $now = null): bool
    {
        $booking = $touchpoint->booking->fresh(['lead', 'emailAccount']);
        $attendees = $this->sequenceService->normalizeEmails($booking->attendee_emails ?? []);

        if ($attendees === []) {
            $touchpoint->update([
                'status' => PreCallTouchpoint::STATUS_FAILED,
                'error_message' => 'No valid attendee email addresses on booking.',
            ]);

            return false;
        }

        $sender = $this->resolveSender($booking->emailAccount);
        $messageId = $this->generateMessageId($booking, $touchpoint, $sender['email']);
        $threadIds = is_array($booking->thread_message_ids) ? $booking->thread_message_ids : [];
        $capturedRawMime = null;

        try {
            $mailable = new PreCallTouchpointMail(
                emailSubject: $touchpoint->subject,
                emailBody: $touchpoint->body,
                generatedMessageId: $messageId,
                isReply: (bool) $touchpoint->is_reply,
                threadMessageIds: $threadIds,
                attachmentPaths: is_array($touchpoint->attachments) ? $touchpoint->attachments : [],
                fromAddress: $sender['email'] !== '' ? $sender['email'] : null,
                fromName: $sender['name'] !== '' ? $sender['name'] : null,
                onSymfonyEmailBuilt: function (Email $email) use (&$capturedRawMime): void {
                    $capturedRawMime = $email->toString();
                },
            );

            if ($booking->emailAccount && $booking->emailAccount->driver === 'smtp') {
                $mailer = $this->accountMailerService->buildIsolatedMailer($booking->emailAccount);
                $mailer->to($attendees)->send($mailable);
            } else {
                $mailerName = config('laravel-crm.pre_call.mailer');
                $pending = $mailerName ? Mail::mailer($mailerName)->to($attendees) : Mail::to($attendees);
                $pending->send($mailable);
            }

            $sentAt = ($now ? Carbon::instance($now) : now())->copy()->utc();

            $touchpoint->update([
                'status' => PreCallTouchpoint::STATUS_SENT,
                'sent_at' => $sentAt,
                'message_id' => $messageId,
                'error_message' => null,
            ]);

            $threadIds[] = $messageId;
            $bookingUpdates = [
                'thread_message_ids' => array_values(array_unique($threadIds)),
            ];

            $remaining = $booking->touchpoints()
                ->whereIn('status', [PreCallTouchpoint::STATUS_PENDING, PreCallTouchpoint::STATUS_PROCESSING])
                ->count();

            if ($remaining === 0) {
                $bookingUpdates['status'] = PreCallBooking::STATUS_COMPLETED;
            }

            $booking->update($bookingUpdates);

            if ($booking->lead) {
                $this->sequenceService->logLeadNote(
                    $booking->lead,
                    sprintf(
                        'Pre-Call Email Sent [%s]: "%s" to %s (Message-ID: %s)',
                        $touchpoint->touchLabel(),
                        $touchpoint->subject,
                        implode(', ', $attendees),
                        $messageId
                    ),
                    $booking->user_owner_id
                );
            }

            if (is_string($capturedRawMime) && $capturedRawMime !== '') {
                $this->archiveToImapSent($capturedRawMime);
            }

            return true;
        } catch (Throwable $e) {
            Log::error('PreCallDispatchService failed sending touchpoint '.$touchpoint->id.': '.$e->getMessage());

            $touchpoint->update([
                'status' => PreCallTouchpoint::STATUS_FAILED,
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
            ]);

            return false;
        }
    }

    /**
     * @return array{email: string, name: string}
     */
    protected function resolveSender(?EmailAccount $account): array
    {
        if ($account && ! empty($account->from_email)) {
            return [
                'email' => (string) $account->from_email,
                'name' => (string) ($account->from_name ?: config('laravel-crm.pre_call.sender_name', 'Techfusion Automata')),
            ];
        }

        $email = trim((string) (
            config('laravel-crm.pre_call.sender_email')
            ?: config('mail.from.address', 'hello@techfusion-automata.com')
        ));
        $name = trim((string) (
            config('laravel-crm.pre_call.sender_name')
            ?: config('mail.from.name', 'Techfusion Automata')
        ));

        return ['email' => $email, 'name' => $name];
    }

    protected function generateMessageId(PreCallBooking $booking, PreCallTouchpoint $touchpoint, string $fromEmail): string
    {
        $domain = 'techfusion-automata.com';
        if (str_contains($fromEmail, '@')) {
            $parsed = trim((string) substr(strrchr($fromEmail, '@'), 1));
            if ($parsed !== '') {
                $domain = $parsed;
            }
        }

        $token = substr(str_replace('-', '', Uuid::uuid4()->toString()), 0, 12);

        return sprintf('<precall.%d.%s.%s@%s>', $booking->id, $touchpoint->touch_key, $token, $domain);
    }

    protected function archiveToImapSent(string $rawMime): void
    {
        if (! config('laravel-crm.pre_call.imap_archive_enabled', false)) {
            return;
        }

        if (! function_exists('imap_open') || ! function_exists('imap_append')) {
            return;
        }

        $host = trim((string) config('laravel-crm.pre_call.imap_host', ''));
        $port = (int) config('laravel-crm.pre_call.imap_port', 993);
        $mailbox = trim((string) config('laravel-crm.pre_call.imap_mailbox', 'Sent'));
        $username = trim((string) config('laravel-crm.pre_call.imap_username', ''));
        $password = (string) config('laravel-crm.pre_call.imap_password', '');

        if ($host === '' || $username === '' || $password === '') {
            return;
        }

        $mailboxString = sprintf('{%s:%d/imap/ssl}%s', $host, $port > 0 ? $port : 993, $mailbox);

        try {
            $stream = @imap_open($mailboxString, $username, $password);
            if ($stream !== false) {
                @imap_append($stream, $mailboxString, $rawMime, '\\Seen');
                @imap_close($stream);
            }
        } catch (Throwable $e) {
            Log::warning('PreCallDispatchService IMAP Sent archive skipped: '.$e->getMessage());
        }
    }
}
