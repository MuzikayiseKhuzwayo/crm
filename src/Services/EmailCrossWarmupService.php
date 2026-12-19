<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class EmailCrossWarmupService
{
    public const WARMUP_HEADER = 'X-CRM-Warmup';

    /** @var list<array{subject: string, body: string, reply: string}> */
    private const CONVERSATIONS = [
        [
            'subject' => 'Quick schedule check for next week',
            'body' => 'Hey, just checking if Tuesday afternoon still works for our sync on the Q4 rollout notes.',
            'reply' => 'Tuesday afternoon works well on my end. I will share the updated outline beforehand.',
        ],
        [
            'subject' => 'Confirming the updated brief',
            'body' => 'Thanks for sending over the revised draft earlier. Everything looks aligned from our side.',
            'reply' => 'Glad to hear it looks aligned. Let me know if any small tweaks come up before Friday.',
        ],
        [
            'subject' => 'Follow-up on yesterday’s metrics review',
            'body' => 'Quick note to confirm the numbers from yesterday’s review are logged and ready for the summary.',
            'reply' => 'Appreciate the quick confirmation — I have those numbers queued for the summary deck.',
        ],
        [
            'subject' => 'Checking delivery on the latest checklist',
            'body' => 'Wanted to make sure the operations checklist came through cleanly on your side.',
            'reply' => 'Received it cleanly, thanks! All items are checked off on our end.',
        ],
    ];

    public function __construct(
        private ?EmailAccountMailerService $mailerService = null,
        private ?EmailWarmupGovernor $governor = null,
    ) {
        $this->mailerService ??= app(EmailAccountMailerService::class);
        $this->governor ??= app(EmailWarmupGovernor::class);
    }

    /**
     * Execute one cross-inbox warmup cycle across opted-in active EmailAccounts.
     * When $teamId is null, iterates every distinct team (including null for single-tenant installs).
     *
     * @return array{pairs_attempted: int, sent: int, replies_sent: int, skipped: int, failed: int, teams_processed: int}
     */
    public function runCycle(?int $teamId = null, ?CarbonInterface $now = null): array
    {
        $timestamp = $now ? Carbon::instance($now) : now();

        if ($teamId === null) {
            $teamIds = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('is_active', true)
                ->where('circuit_broken', false)
                ->where('cross_warmup_enabled', true)
                ->distinct()
                ->pluck('team_id')
                ->map(fn ($id) => $id !== null ? (int) $id : null)
                ->unique(fn ($id) => $id === null ? '__null__' : (string) $id)
                ->values()
                ->all();

            $aggregate = [
                'pairs_attempted' => 0,
                'sent' => 0,
                'replies_sent' => 0,
                'skipped' => 0,
                'failed' => 0,
                'teams_processed' => 0,
            ];

            foreach ($teamIds as $discoveredTeamId) {
                $teamSummary = $this->runTeamCycle($discoveredTeamId, $timestamp);
                $aggregate['pairs_attempted'] += $teamSummary['pairs_attempted'];
                $aggregate['sent'] += $teamSummary['sent'];
                $aggregate['replies_sent'] += $teamSummary['replies_sent'];
                $aggregate['skipped'] += $teamSummary['skipped'];
                $aggregate['failed'] += $teamSummary['failed'];
                $aggregate['teams_processed']++;
            }

            return $aggregate;
        }

        $summary = $this->runTeamCycle($teamId, $timestamp);
        $summary['teams_processed'] = 1;

        return $summary;
    }

    /**
     * @return array{pairs_attempted: int, sent: int, replies_sent: int, skipped: int, failed: int}
     */
    protected function runTeamCycle(?int $teamId, Carbon $timestamp): array
    {
        $today = $timestamp->toDateString();

        $summary = [
            'pairs_attempted' => 0,
            'sent' => 0,
            'replies_sent' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        $accounts = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('is_active', true)
            ->where('circuit_broken', false)
            ->where('cross_warmup_enabled', true)
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            return $summary;
        }

        if ($accounts->count() === 1) {
            return $this->runSingleMailboxSeedWarmup($accounts->first(), $timestamp, $today, $summary);
        }

        // 1. Send natural replies to recent unanswered cross-warmup sends
        $pendingSends = ChannelWarmupLog::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('channel_type', ChannelWarmupLog::TYPE_EMAIL)
            ->where('action', ChannelWarmupLog::ACTION_CROSS_SEND)
            ->where('status', 'sent')
            ->whereNotNull('peer_account_id')
            ->where('occurred_at', '>=', $timestamp->copy()->subDays(2))
            ->orderBy('id')
            ->limit(10)
            ->get();

        $accountsById = $accounts->keyBy('id');

        foreach ($pendingSends as $sendLog) {
            $responder = $accountsById->get($sendLog->peer_account_id);
            $originalSender = $accountsById->get($sendLog->channel_id);

            if (! $responder || ! $originalSender || ! $this->canCrossWarmupToday($responder, $timestamp)) {
                continue;
            }

            $meta = is_array($sendLog->metadata) ? $sendLog->metadata : [];
            $subject = 'Re: '.((string) ($meta['subject'] ?? 'Quick check-in'));
            $replyText = (string) ($meta['reply_template'] ?? 'Thanks, received cleanly on my end.');
            $replyMessageId = $this->generateMessageId($responder);

            $summary['pairs_attempted']++;

            try {
                $this->mailerService->sendRaw(
                    $responder,
                    (string) $originalSender->from_email,
                    $subject,
                    '<p>'.e($replyText).'</p>',
                    $replyText,
                    array_filter([
                        self::WARMUP_HEADER => '1',
                        'X-CRM-Warmup-Action' => 'reply',
                        'Message-ID' => $replyMessageId,
                        'In-Reply-To' => $sendLog->message_id,
                    ])
                );

                $this->recordAccountWarmupSend($responder, $today);
                $this->governor->recordSuccess($responder, $timestamp);

                $sendLog->update(['status' => 'replied']);

                ChannelWarmupLog::create([
                    'team_id' => $responder->team_id,
                    'channel_type' => ChannelWarmupLog::TYPE_EMAIL,
                    'channel_id' => $responder->id,
                    'peer_account_id' => $originalSender->id,
                    'action' => ChannelWarmupLog::ACTION_CROSS_REPLY,
                    'message_id' => $replyMessageId,
                    'status' => 'sent',
                    'metadata' => [
                        'in_reply_to' => $sendLog->message_id,
                        'subject' => $subject,
                    ],
                    'occurred_at' => $timestamp,
                ]);

                $summary['replies_sent']++;
            } catch (Throwable $e) {
                $this->governor->recordFailure($responder, $e->getMessage());
                Log::warning('Cross-inbox warmup reply failed', [
                    'responder_id' => $responder->id,
                    'error' => $e->getMessage(),
                ]);
                $summary['failed']++;
            }
        }

        // 2. Send one new warmup message per eligible mailbox to a distinct peer
        foreach ($accounts as $sender) {
            if (! $this->canCrossWarmupToday($sender, $timestamp)) {
                $summary['skipped']++;

                continue;
            }

            $peer = $this->selectPeerAccount($sender, $accounts);
            if (! $peer) {
                $summary['skipped']++;

                continue;
            }

            $conversation = self::CONVERSATIONS[($sender->id + $timestamp->dayOfYear) % count(self::CONVERSATIONS)];
            $messageId = $this->generateMessageId($sender);
            $summary['pairs_attempted']++;

            try {
                $this->mailerService->sendRaw(
                    $sender,
                    (string) $peer->from_email,
                    $conversation['subject'],
                    '<p>'.e($conversation['body']).'</p>',
                    $conversation['body'],
                    [
                        self::WARMUP_HEADER => '1',
                        'X-CRM-Warmup-Action' => 'send',
                        'Message-ID' => $messageId,
                    ]
                );

                $this->recordAccountWarmupSend($sender, $today);
                $this->governor->recordSuccess($sender, $timestamp);

                ChannelWarmupLog::create([
                    'team_id' => $sender->team_id,
                    'channel_type' => ChannelWarmupLog::TYPE_EMAIL,
                    'channel_id' => $sender->id,
                    'peer_account_id' => $peer->id,
                    'action' => ChannelWarmupLog::ACTION_CROSS_SEND,
                    'message_id' => $messageId,
                    'status' => 'sent',
                    'metadata' => [
                        'to' => $peer->from_email,
                        'subject' => $conversation['subject'],
                        'reply_template' => $conversation['reply'],
                    ],
                    'occurred_at' => $timestamp,
                ]);

                $summary['sent']++;
            } catch (Throwable $e) {
                $this->governor->recordFailure($sender, $e->getMessage());
                Log::warning('Cross-inbox warmup send failed', [
                    'sender_id' => $sender->id,
                    'peer_id' => $peer->id,
                    'error' => $e->getMessage(),
                ]);
                $summary['failed']++;
            }
        }

        return $summary;
    }

    protected function canCrossWarmupToday(EmailAccount $account, Carbon $now): bool
    {
        if (! $this->governor->canSend($account, $now)) {
            return false;
        }

        $target = max(1, (int) ($account->cross_warmup_daily_target ?: 5));
        $sentToday = ($account->cross_warmup_sent_date && $account->cross_warmup_sent_date->toDateString() === $now->toDateString())
            ? (int) $account->cross_warmup_sent_today
            : 0;

        return $sentToday < $target;
    }

    protected function recordAccountWarmupSend(EmailAccount $account, string $today): void
    {
        $sentToday = ($account->cross_warmup_sent_date && $account->cross_warmup_sent_date->toDateString() === $today)
            ? ((int) $account->cross_warmup_sent_today) + 1
            : 1;

        $account->update([
            'cross_warmup_sent_today' => $sentToday,
            'cross_warmup_sent_date' => $today,
        ]);
    }

    /**
     * Prefer a peer on a different domain; fall back to any distinct active opted-in account.
     *
     * @param  Collection<int, EmailAccount>  $accounts
     */
    protected function selectPeerAccount(EmailAccount $sender, $accounts): ?EmailAccount
    {
        $senderDomain = $this->extractDomain((string) $sender->from_email);

        $crossDomain = $accounts->first(
            fn (EmailAccount $candidate): bool => $candidate->id !== $sender->id
                && $this->extractDomain((string) $candidate->from_email) !== $senderDomain
        );

        if ($crossDomain) {
            return $crossDomain;
        }

        return $accounts->first(fn (EmailAccount $candidate): bool => $candidate->id !== $sender->id);
    }

    protected function extractDomain(string $email): string
    {
        if (! str_contains($email, '@')) {
            return '';
        }

        [, $domain] = explode('@', strtolower(trim($email)), 2);

        return $domain;
    }

    protected function generateMessageId(EmailAccount $account): string
    {
        $domain = $this->extractDomain((string) $account->from_email) ?: 'crm.local';

        return '<crm-warmup-'.Str::uuid()->toString().'@'.$domain.'>';
    }

    /**
     * When a tenant only has a single active mailbox, warm it up against an optional
     * configured seed pool (config('laravel-crm.email_warmup_seed_pool')) if available.
     *
     * @param  array{pairs_attempted: int, sent: int, replies_sent: int, skipped: int, failed: int}  $summary
     * @return array{pairs_attempted: int, sent: int, replies_sent: int, skipped: int, failed: int}
     */
    protected function runSingleMailboxSeedWarmup(EmailAccount $sender, Carbon $timestamp, string $today, array $summary): array
    {
        if (! $this->canCrossWarmupToday($sender, $timestamp)) {
            $summary['skipped']++;

            return $summary;
        }

        $senderEmail = strtolower(trim((string) $sender->from_email));
        $pool = array_values(array_filter(
            (array) config('laravel-crm.email_warmup_seed_pool', []),
            fn ($email) => is_string($email)
                && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false
                && strtolower(trim($email)) !== $senderEmail
        ));

        if ($pool === []) {
            $summary['skipped']++;

            return $summary;
        }

        $seedRecipient = trim($pool[($sender->id + $timestamp->dayOfYear) % count($pool)]);
        $conversation = self::CONVERSATIONS[($sender->id + $timestamp->dayOfYear) % count(self::CONVERSATIONS)];
        $messageId = $this->generateMessageId($sender);
        $summary['pairs_attempted']++;

        try {
            $this->mailerService->sendRaw(
                $sender,
                $seedRecipient,
                $conversation['subject'],
                '<p>'.e($conversation['body']).'</p>',
                $conversation['body'],
                [
                    self::WARMUP_HEADER => '1',
                    'X-CRM-Warmup-Action' => 'seed_send',
                    'Message-ID' => $messageId,
                ]
            );

            $this->recordAccountWarmupSend($sender, $today);
            $this->governor->recordSuccess($sender, $timestamp);

            ChannelWarmupLog::create([
                'team_id' => $sender->team_id,
                'channel_type' => ChannelWarmupLog::TYPE_EMAIL,
                'channel_id' => $sender->id,
                'peer_account_id' => null,
                'action' => ChannelWarmupLog::ACTION_CROSS_SEND,
                'message_id' => $messageId,
                'status' => 'sent',
                'metadata' => [
                    'to' => $seedRecipient,
                    'seed_pool' => true,
                    'subject' => $conversation['subject'],
                ],
                'occurred_at' => $timestamp,
            ]);

            $summary['sent']++;
        } catch (Throwable $e) {
            $this->governor->recordFailure($sender, $e->getMessage());
            Log::warning('Single-mailbox seed warmup send failed', [
                'sender_id' => $sender->id,
                'seed_recipient' => $seedRecipient,
                'error' => $e->getMessage(),
            ]);
            $summary['failed']++;
        }

        return $summary;
    }
}
