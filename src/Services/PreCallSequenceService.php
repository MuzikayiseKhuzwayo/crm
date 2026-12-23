<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\PreCallTouchpoint;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;

class PreCallSequenceService
{
    public function __construct(
        protected ?OutreachLlmClient $llmClient = null,
    ) {}

    /**
     * Build a deterministic 4-touchpoint preview without persisting to the database.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function previewTouchpoints(Lead $lead, array $input, ?CarbonInterface $now = null): array
    {
        $nowUtc = ($now ? Carbon::instance($now) : now())->copy()->utc();
        $timezone = $this->resolveTimezone((string) ($input['prospect_timezone'] ?? config('laravel-crm.pre_call.default_timezone', 'Africa/Johannesburg')));
        $meetingUtc = Carbon::parse($input['meeting_at'], $timezone)->utc();
        $meetingLocal = $meetingUtc->copy()->setTimezone($timezone);

        $attendeeEmails = $this->normalizeEmails($input['attendee_emails'] ?? []);
        $meetingUrl = trim((string) ($input['meeting_url'] ?? ''));
        $briefingUrl = trim((string) ($input['briefing_url'] ?? '')) ?: (string) config('laravel-crm.pre_call.default_briefing_url', PreCallBooking::DEFAULT_BRIEFING_URL);
        $prospectContext = trim((string) ($input['prospect_context'] ?? ''));
        $attachments = $this->resolveAttachments($input);
        $useLlm = (bool) ($input['use_llm_polish'] ?? config('laravel-crm.pre_call.use_llm_context_polish', false));

        $lead->loadMissing(['person', 'organization']);
        $companyName = $this->resolveCompanyName($lead);
        $greetingNames = $this->resolveGreetingNames($lead, $attendeeEmails);
        $baseSubject = trim((string) ($input['subject'] ?? '')) ?: $this->defaultSubject($companyName);

        $contextLine = $this->buildContextLine($prospectContext, $companyName, $useLlm);
        $overrides = is_array($input['touchpoint_overrides'] ?? null) ? $input['touchpoint_overrides'] : [];

        $schedulePlan = $this->computeSchedulePlan($meetingUtc, $timezone, $nowUtc);
        $t7dScheduled = $schedulePlan[PreCallTouchpoint::TOUCH_T_MINUS_7D]['status'] === PreCallTouchpoint::STATUS_PENDING;

        $rendered = [];
        foreach (PreCallTouchpoint::TOUCH_KEYS as $touchKey) {
            $slot = $schedulePlan[$touchKey];
            $isReply = match ($touchKey) {
                PreCallTouchpoint::TOUCH_T_MINUS_7D => false,
                PreCallTouchpoint::TOUCH_T_MINUS_24H => $t7dScheduled,
                default => true,
            };

            $defaultSubject = $isReply ? $this->ensureReplySubject($baseSubject) : $baseSubject;
            $defaultBody = $this->renderTouchBody(
                $touchKey,
                $greetingNames,
                $companyName,
                $meetingLocal,
                $timezone,
                $meetingUrl,
                $briefingUrl,
                $contextLine,
                $attachments !== [],
                $t7dScheduled
            );

            $override = is_array($overrides[$touchKey] ?? null) ? $overrides[$touchKey] : [];
            $subject = trim((string) ($override['subject'] ?? '')) ?: $defaultSubject;
            $body = trim((string) ($override['body'] ?? '')) !== '' ? (string) $override['body'] : $defaultBody;
            $touchAttachments = in_array($touchKey, [PreCallTouchpoint::TOUCH_T_MINUS_7D, PreCallTouchpoint::TOUCH_T_MINUS_24H], true)
                ? $attachments
                : [];

            $rendered[$touchKey] = [
                'touch_key' => $touchKey,
                'scheduled_for' => $slot['scheduled_for']?->copy()->utc(),
                'status' => $slot['status'],
                'skip_reason' => $slot['skip_reason'],
                'is_reply' => $isReply,
                'subject' => $subject,
                'body' => $body,
                'attachments' => $touchAttachments,
            ];
        }

        return [
            'subject' => $baseSubject,
            'attendee_emails' => $attendeeEmails,
            'meeting_at' => $meetingUtc,
            'prospect_timezone' => $timezone,
            'meeting_url' => $meetingUrl,
            'briefing_url' => $briefingUrl,
            'prospect_context' => $prospectContext,
            'touchpoints' => $rendered,
        ];
    }

    /**
     * Book a call, arm the 4-touchpoint sequence, move Lead to Call Scheduled,
     * halt active cold outreach sequences, and log a timeline note.
     *
     * @param  array<string, mixed>  $input
     */
    public function bookCall(Lead $lead, array $input, ?CarbonInterface $now = null): PreCallBooking
    {
        $preview = $this->previewTouchpoints($lead, $input, $now);

        if ($preview['attendee_emails'] === []) {
            throw new \InvalidArgumentException('At least one valid attendee email address is required.');
        }

        if ($preview['meeting_url'] === '') {
            throw new \InvalidArgumentException('A meeting URL is required.');
        }

        return DB::transaction(function () use ($lead, $input, $preview): PreCallBooking {
            $userId = $input['user_id'] ?? auth()->id() ?? $lead->user_owner_id;
            $teamId = $input['team_id'] ?? $lead->team_id;

            $booking = PreCallBooking::create([
                'external_id' => Uuid::uuid4()->toString(),
                'team_id' => $teamId,
                'lead_id' => $lead->id,
                'person_id' => $input['person_id'] ?? $lead->person_id,
                'email_account_id' => $input['email_account_id'] ?? null,
                'attendee_emails' => $preview['attendee_emails'],
                'meeting_at' => $preview['meeting_at'],
                'prospect_timezone' => $preview['prospect_timezone'],
                'meeting_url' => $preview['meeting_url'],
                'briefing_url' => $preview['briefing_url'],
                'prospect_context' => $preview['prospect_context'] !== '' ? $preview['prospect_context'] : null,
                'subject' => $preview['subject'],
                'status' => PreCallBooking::STATUS_ARMED,
                'thread_message_ids' => [],
                'user_owner_id' => $userId,
                'user_created_id' => $userId,
                'user_updated_id' => $userId,
            ]);

            foreach ($preview['touchpoints'] as $tp) {
                PreCallTouchpoint::create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'team_id' => $teamId,
                    'pre_call_booking_id' => $booking->id,
                    'touch_key' => $tp['touch_key'],
                    'scheduled_for' => $tp['scheduled_for'],
                    'subject' => $tp['subject'],
                    'body' => $tp['body'],
                    'attachments' => $tp['attachments'],
                    'is_reply' => $tp['is_reply'],
                    'status' => $tp['status'],
                    'skip_reason' => $tp['skip_reason'],
                ]);
            }

            $this->moveLeadToCallScheduled($lead);
            $haltedCount = $this->haltColdOutreach($lead, $booking);

            $meetingLocalStr = $preview['meeting_at']->copy()->setTimezone($preview['prospect_timezone'])->format('D, M j Y \a\t H:i');
            $armedCount = collect($preview['touchpoints'])->where('status', PreCallTouchpoint::STATUS_PENDING)->count();
            $this->logLeadNote(
                $lead,
                sprintf(
                    'Pre-Call Comms Armed (%d touchpoints scheduled) for %s (%s). Attendees: %s. Meeting URL: %s. Halted cold outreach sequences: %d.',
                    $armedCount,
                    $meetingLocalStr,
                    $preview['prospect_timezone'],
                    implode(', ', $preview['attendee_emails']),
                    $preview['meeting_url'],
                    $haltedCount
                ),
                $userId
            );

            return $booking->fresh('touchpoints');
        });
    }

    /**
     * Build pre-call form prefill from a synced or manual Meeting using its full context.
     *
     * @return array<string, mixed>
     */
    public function buildPrefillFromMeeting(Meeting $meeting, ?string $timezone = null): array
    {
        $classifier = app(CalendarMeetingClassifier::class);
        $classification = $classifier->classify($meeting);
        $tz = $this->resolveTimezone($timezone ?: (string) config('laravel-crm.pre_call.default_timezone', 'Africa/Johannesburg'));

        $emailAccountId = null;
        if (! empty($meeting->calendar_account) && filter_var($meeting->calendar_account, FILTER_VALIDATE_EMAIL)) {
            $account = EmailAccount::withoutGlobalScopes()
                ->where('from_email', strtolower((string) $meeting->calendar_account))
                ->where('is_active', true)
                ->first();
            $emailAccountId = $account?->id;
        }

        $meetingUrl = $classification['meeting_url'];
        if ($meetingUrl === '' && ! empty($meeting->location)) {
            $meetingUrl = trim((string) $meeting->location);
        }

        return [
            'subject' => trim((string) ($meeting->name ?: '')),
            'attendee_emails' => array_map(fn ($a) => $a['email'], $classification['external_attendees']),
            'meeting_at' => $meeting->start_at?->copy()->setTimezone($tz)->format('Y-m-d\TH:i') ?? now($tz)->addDay()->format('Y-m-d\TH:i'),
            'prospect_timezone' => $tz,
            'meeting_url' => $meetingUrl,
            'briefing_url' => (string) config('laravel-crm.pre_call.default_briefing_url', PreCallBooking::DEFAULT_BRIEFING_URL),
            'prospect_context' => $classifier->buildMeetingContext($meeting, $classification['external_attendees']),
            'email_account_id' => $emailAccountId,
            'classification' => $classification,
        ];
    }

    /**
     * Arm a 4-touchpoint pre-call warmup directly from a Calendar Meeting,
     * auto-resolving or creating & linking a Lead if none is attached yet.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function bookCallFromMeeting(Meeting $meeting, array $overrides = [], ?CarbonInterface $now = null): PreCallBooking
    {
        $prefill = $this->buildPrefillFromMeeting($meeting, $overrides['prospect_timezone'] ?? null);
        $attendeeEmails = $this->normalizeEmails($overrides['attendee_emails'] ?? $prefill['attendee_emails']);

        if ($attendeeEmails === []) {
            throw new \InvalidArgumentException('At least one external attendee email is required to arm pre-call warmups.');
        }

        $userId = $overrides['user_id'] ?? auth()->id() ?? $meeting->user_owner_id;
        $lead = $this->resolveOrCreateLeadForMeeting($meeting, $attendeeEmails, $userId ? (int) $userId : null);

        $meetingUrl = trim((string) ($overrides['meeting_url'] ?? $prefill['meeting_url'] ?? ''));
        if ($meetingUrl === '') {
            $meetingUrl = trim((string) ($meeting->location ?: 'Confirmed Calendar Invite'));
        }

        $input = array_merge([
            'subject' => $prefill['subject'],
            'attendee_emails' => $attendeeEmails,
            'meeting_at' => $prefill['meeting_at'],
            'prospect_timezone' => $prefill['prospect_timezone'],
            'meeting_url' => $meetingUrl,
            'briefing_url' => $prefill['briefing_url'],
            'prospect_context' => $prefill['prospect_context'],
            'email_account_id' => $prefill['email_account_id'],
            'team_id' => $meeting->team_id,
            'user_id' => $userId,
        ], $overrides, [
            'attendee_emails' => $attendeeEmails,
            'meeting_url' => $meetingUrl,
        ]);

        return $this->bookCall($lead, $input, $now);
    }

    /**
     * @param  array<int, string>  $attendeeEmails
     */
    protected function resolveOrCreateLeadForMeeting(Meeting $meeting, array $attendeeEmails, ?int $userId = null): Lead
    {
        $resolver = app(ContactIdentityResolver::class);
        $teamId = $meeting->team_id ? (int) $meeting->team_id : null;
        $own = $resolver->workspaceOwnContext($teamId, $meeting->calendar_account);
        $signals = $resolver->extractMeetingSignals($meeting, $own, $teamId, $meeting->calendar_account);

        // Merge any explicit override attendee emails into signals (still excluding workspace own emails)
        foreach ($attendeeEmails as $em) {
            $addr = strtolower(trim($em));
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) && ! $resolver->isOwnOrIgnoredEmail($addr, $own)) {
                $signals['emails'][] = $addr;
            }
        }
        $signals['emails'] = array_values(array_unique($signals['emails']));

        if ($meeting->meetingable instanceof Lead) {
            $resolver->aggregateCredentials([
                'type' => Lead::class,
                'id' => (int) $meeting->meetingable->id,
                'lead_id' => (int) $meeting->meetingable->id,
                'person_id' => $meeting->meetingable->person_id ? (int) $meeting->meetingable->person_id : null,
            ], $signals, $teamId);

            return $meeting->meetingable;
        }

        $index = $resolver->buildIndex($teamId);
        $match = $resolver->resolveFromSignals($signals, $index, $own);

        if ($match !== null) {
            $resolver->aggregateCredentials($match, $signals, $teamId);

            if (! empty($match['lead_id'])) {
                $lead = Lead::withoutGlobalScopes()->find((int) $match['lead_id']);
                if ($lead) {
                    $meeting->update([
                        'meetingable_type' => Lead::class,
                        'meetingable_id' => $lead->id,
                    ]);

                    return $lead;
                }
            }

            if (! empty($match['person_id'])) {
                $person = Person::withoutGlobalScopes()->find((int) $match['person_id']);
                if ($person) {
                    $lead = Lead::create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'team_id' => $meeting->team_id,
                        'title' => mb_substr((string) ($meeting->name ?: 'Call with '.$person->name), 0, 255),
                        'description' => $meeting->description ? mb_substr((string) $meeting->description, 0, 2000) : null,
                        'person_id' => $person->id,
                        'organization_id' => $person->organization_id,
                        'linkedin' => $person->linkedin ?? null,
                        'user_owner_id' => $userId,
                        'user_assigned_id' => $userId,
                        'user_created_id' => $userId,
                    ]);

                    $meeting->update([
                        'meetingable_type' => Lead::class,
                        'meetingable_id' => $lead->id,
                    ]);

                    return $lead;
                }
            }
        }

        $lead = $resolver->createLeadForMeeting($meeting, $signals, $userId);

        $meeting->update([
            'meetingable_type' => Lead::class,
            'meetingable_id' => $lead->id,
        ]);

        return $lead;
    }

    /**
     * Reschedule a booking and recalculate all remaining pending/skipped touchpoints.
     *
     * @param  array<string, mixed>  $updates
     */
    public function rescheduleBooking(PreCallBooking $booking, array $updates, ?CarbonInterface $now = null): PreCallBooking
    {
        $nowUtc = ($now ? Carbon::instance($now) : now())->copy()->utc();
        $timezone = $this->resolveTimezone((string) ($updates['prospect_timezone'] ?? $booking->prospect_timezone));
        $meetingUtc = Carbon::parse($updates['meeting_at'], $timezone)->utc();
        $meetingUrl = trim((string) ($updates['meeting_url'] ?? $booking->meeting_url));

        return DB::transaction(function () use ($booking, $meetingUtc, $timezone, $meetingUrl, $nowUtc): PreCallBooking {
            $booking->update([
                'meeting_at' => $meetingUtc,
                'prospect_timezone' => $timezone,
                'meeting_url' => $meetingUrl,
                'status' => PreCallBooking::STATUS_RESCHEDULED,
                'user_updated_id' => auth()->id() ?? $booking->user_updated_id,
            ]);

            $schedulePlan = $this->computeSchedulePlan($meetingUtc, $timezone, $nowUtc);
            $touchpoints = $booking->touchpoints()->get()->keyBy('touch_key');

            $t7d = $touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_7D);
            $t7dAlreadySent = $t7d && $t7d->status === PreCallTouchpoint::STATUS_SENT;
            $t7dActive = $t7dAlreadySent || ($schedulePlan[PreCallTouchpoint::TOUCH_T_MINUS_7D]['status'] === PreCallTouchpoint::STATUS_PENDING);

            foreach (PreCallTouchpoint::TOUCH_KEYS as $touchKey) {
                $tp = $touchpoints->get($touchKey);
                if (! $tp) {
                    continue;
                }

                // Never mutate already sent or explicitly cancelled touchpoints.
                if (in_array($tp->status, [PreCallTouchpoint::STATUS_SENT, PreCallTouchpoint::STATUS_PROCESSING], true)) {
                    continue;
                }

                $slot = $schedulePlan[$touchKey];
                $isReply = match ($touchKey) {
                    PreCallTouchpoint::TOUCH_T_MINUS_7D => false,
                    PreCallTouchpoint::TOUCH_T_MINUS_24H => $t7dActive,
                    default => true,
                };

                $tp->update([
                    'scheduled_for' => $slot['scheduled_for']?->copy()->utc(),
                    'status' => $slot['status'],
                    'skip_reason' => $slot['skip_reason'],
                    'is_reply' => $isReply,
                    'subject' => $isReply ? $this->ensureReplySubject($booking->subject) : $booking->subject,
                    'error_message' => null,
                ]);
            }

            if ($booking->lead) {
                $meetingLocalStr = $meetingUtc->copy()->setTimezone($timezone)->format('D, M j Y \a\t H:i');
                $this->logLeadNote(
                    $booking->lead,
                    sprintf('Pre-Call Booking rescheduled to %s (%s). Remaining pending touchpoints recalculated.', $meetingLocalStr, $timezone),
                    auth()->id() ?? $booking->user_owner_id
                );
            }

            return $booking->fresh('touchpoints');
        });
    }

    /**
     * Cancel a booking and mark all pending touchpoints as cancelled.
     */
    public function cancelBooking(PreCallBooking $booking, ?string $reason = null): PreCallBooking
    {
        return DB::transaction(function () use ($booking, $reason): PreCallBooking {
            $booking->update([
                'status' => PreCallBooking::STATUS_CANCELLED,
                'user_updated_id' => auth()->id() ?? $booking->user_updated_id,
            ]);

            $booking->touchpoints()
                ->where('status', PreCallTouchpoint::STATUS_PENDING)
                ->update([
                    'status' => PreCallTouchpoint::STATUS_CANCELLED,
                    'error_message' => $reason ? mb_substr(trim($reason), 0, 500) : null,
                ]);

            if ($booking->lead) {
                $note = 'Pre-Call Booking cancelled — all pending pre-call emails stopped.';
                if ($reason && trim($reason) !== '') {
                    $note .= ' Reason: '.trim($reason);
                }
                $this->logLeadNote($booking->lead, $note, auth()->id() ?? $booking->user_owner_id);
            }

            return $booking->fresh('touchpoints');
        });
    }

    /**
     * Compute deterministic UTC schedule timestamps and skip reasons for all 4 touchpoints.
     *
     * @return array<string, array{scheduled_for: ?Carbon, status: string, skip_reason: ?string}>
     */
    public function computeSchedulePlan(CarbonInterface $meetingUtc, string $timezone, ?CarbonInterface $now = null): array
    {
        $nowUtc = ($now ? Carbon::instance($now) : now())->copy()->utc();
        $meetingUtcCopy = Carbon::instance($meetingUtc)->copy()->utc();
        $meetingLocal = $meetingUtcCopy->copy()->setTimezone($timezone);

        // Touch 0: T-7d (only when meeting_at is >= 6 days away)
        if ($meetingUtcCopy->greaterThanOrEqualTo($nowUtc->copy()->addDays(6))) {
            $t7dUtc = $meetingLocal->copy()->subDays(7)->setTime(10, 0, 0)->setTimezone('UTC');
            if ($t7dUtc->lt($nowUtc)) {
                $t7dUtc = $nowUtc->copy();
            }
            $t7d = [
                'scheduled_for' => $t7dUtc,
                'status' => PreCallTouchpoint::STATUS_PENDING,
                'skip_reason' => null,
            ];
        } else {
            $t7d = [
                'scheduled_for' => null,
                'status' => PreCallTouchpoint::STATUS_SKIPPED,
                'skip_reason' => PreCallTouchpoint::SKIP_BOOKED_WITHIN_6_DAYS,
            ];
        }

        // Touch 1: T-24h
        $t24hUtc = $meetingUtcCopy->copy()->subHours(24);
        if ($t24hUtc->lt($nowUtc)) {
            $t24hUtc = $nowUtc->copy();
        }
        $t24h = [
            'scheduled_for' => $t24hUtc,
            'status' => PreCallTouchpoint::STATUS_PENDING,
            'skip_reason' => null,
        ];

        // Touch 2: Day-Of Morning (08:45 prospect local time; skipped if meeting is before 10:00 local)
        if ((int) $meetingLocal->format('H') < 10) {
            $tMorning = [
                'scheduled_for' => null,
                'status' => PreCallTouchpoint::STATUS_SKIPPED,
                'skip_reason' => PreCallTouchpoint::SKIP_MEETING_BEFORE_10AM,
            ];
        } else {
            $tMorningUtc = $meetingLocal->copy()->setTime(8, 45, 0)->setTimezone('UTC');
            if ($tMorningUtc->lt($nowUtc)) {
                $tMorningUtc = $nowUtc->copy();
            }
            $tMorning = [
                'scheduled_for' => $tMorningUtc,
                'status' => PreCallTouchpoint::STATUS_PENDING,
                'skip_reason' => null,
            ];
        }

        // Touch 3: T-15m
        $t15mUtc = $meetingUtcCopy->copy()->subMinutes(15);
        if ($t15mUtc->lt($nowUtc)) {
            $t15mUtc = $nowUtc->copy();
        }
        $t15m = [
            'scheduled_for' => $t15mUtc,
            'status' => PreCallTouchpoint::STATUS_PENDING,
            'skip_reason' => null,
        ];

        return [
            PreCallTouchpoint::TOUCH_T_MINUS_7D => $t7d,
            PreCallTouchpoint::TOUCH_T_MINUS_24H => $t24h,
            PreCallTouchpoint::TOUCH_DAY_OF_MORNING => $tMorning,
            PreCallTouchpoint::TOUCH_T_MINUS_15M => $t15m,
        ];
    }

    public function moveLeadToCallScheduled(Lead $lead): void
    {
        $pipeline = $lead->pipeline ?: Pipeline::where('model', Lead::class)->first();
        $stages = $pipeline
            ? $pipeline->pipelineStages()->orderBy('order', 'asc')->get()
            : PipelineStage::orderBy('order', 'asc')->get();

        $targetStage = $stages->first(function (PipelineStage $stage): bool {
            $name = strtolower(trim((string) $stage->name));

            return str_contains($name, 'call scheduled') || str_contains($name, 'call booked');
        }) ?? $stages->firstWhere('order', 5);

        $updates = ['relay_status' => 'engaged'];
        if ($targetStage) {
            $updates['pipeline_stage_id'] = $targetStage->id;
            $updates['pipeline_stage_order'] = $targetStage->order;
            $updates['pipeline_id'] = $targetStage->pipeline_id ?? $lead->pipeline_id;
        }

        $lead->update($updates);
    }

    public function haltColdOutreach(Lead $lead, PreCallBooking $booking): int
    {
        $query = LinkedinCampaignRecipient::query()
            ->whereIn('status', LinkedinCampaignRecipient::ACTIVE_STATUSES)
            ->where(function ($q) use ($lead): void {
                $q->where('lead_id', $lead->id);
                if ($lead->person_id) {
                    $q->orWhere('person_id', $lead->person_id);
                }
            });

        $recipients = $query->get();
        $count = 0;

        foreach ($recipients as $recipient) {
            $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
            $metadata['halted_reason'] = 'call_booked';
            $metadata['halted_at'] = now()->toIso8601String();
            $metadata['pre_call_booking_id'] = $booking->id;

            $recipient->update([
                'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                'next_action_at' => null,
                'lease_expires_at' => null,
                'metadata' => $metadata,
            ]);

            $count++;
        }

        return $count;
    }

    public function logLeadNote(Lead $lead, string $content, ?int $userId = null): Note
    {
        $note = Note::create([
            'external_id' => Uuid::uuid4()->toString(),
            'content' => $content,
            'noteable_type' => $lead->getMorphClass(),
            'noteable_id' => $lead->id,
            'user_created_id' => $userId,
            'user_updated_id' => $userId,
            'team_id' => $lead->team_id,
        ]);

        $lead->activities()->create([
            'causeable_type' => $userId ? (config('auth.providers.users.model') ?: 'App\\Models\\User') : null,
            'causeable_id' => $userId,
            'timelineable_type' => $lead->getMorphClass(),
            'timelineable_id' => $lead->id,
            'recordable_type' => $note->getMorphClass(),
            'recordable_id' => $note->id,
            'team_id' => $lead->team_id,
        ]);

        return $note;
    }

    /**
     * Build auto-prefilled prospect_context and suggested attendee_emails[] from
     * the Lead's primary contact and stored conversation_intelligence.
     *
     * @return array{prospect_context: string, attendee_emails: array<int, string>}
     */
    public function buildSuggestedPrefill(Lead $lead): array
    {
        $lead->loadMissing(['person.emails', 'organization']);

        $intel = is_array($lead->conversation_intelligence) ? $lead->conversation_intelligence : [];
        $ownDomains = app(ConversationIntelligenceService::class)->resolveOwnDomains();

        $rawEmails = [];
        $primaryEmail = $lead->getPrimaryEmail();
        if ($primaryEmail && ! empty($primaryEmail->address)) {
            $rawEmails[] = (string) $primaryEmail->address;
        }

        if (isset($intel['stakeholders']) && is_array($intel['stakeholders'])) {
            foreach ($intel['stakeholders'] as $stakeholder) {
                if (is_array($stakeholder) && ! empty($stakeholder['email']) && is_string($stakeholder['email'])) {
                    $rawEmails[] = $stakeholder['email'];
                }
            }
        }

        $detEmails = is_array($intel['deterministic']['emails'] ?? null) ? $intel['deterministic']['emails'] : [];
        foreach ($detEmails as $emailRow) {
            if (! is_array($emailRow) || ($emailRow['is_own_domain'] ?? false) === true) {
                continue;
            }
            if (! empty($emailRow['value']) && is_string($emailRow['value'])) {
                $rawEmails[] = $emailRow['value'];
            }
        }

        $attendeeEmails = array_values(array_filter(
            $this->normalizeEmails($rawEmails),
            function (string $email) use ($ownDomains): bool {
                $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

                return ! in_array($domain, $ownDomains, true);
            }
        ));

        $contextParts = [];
        $summaryBullets = array_values(array_filter(is_array($intel['summary_bullets'] ?? null) ? $intel['summary_bullets'] : [], 'is_string'));
        $painPoints = array_values(array_filter(is_array($intel['pain_points'] ?? null) ? $intel['pain_points'] : [], 'is_string'));
        $nextStep = is_string($intel['committed_next_step'] ?? null) ? trim($intel['committed_next_step']) : '';

        if ($summaryBullets !== []) {
            $contextParts[] = implode(' ', array_slice($summaryBullets, 0, 2));
        }
        if ($painPoints !== []) {
            $contextParts[] = 'Key pain points: '.implode('; ', array_slice($painPoints, 0, 3)).'.';
        }
        if ($nextStep !== '') {
            $contextParts[] = "Next step: {$nextStep}.";
        }

        $prospectContext = trim(implode(' ', $contextParts));
        if ($prospectContext === '') {
            $prospectContext = trim((string) ($lead->description ?? ''));
        }

        return [
            'prospect_context' => $prospectContext,
            'attendee_emails' => $attendeeEmails,
        ];
    }

    /**
     * @param  array<int, string>|string  $raw
     * @return array<int, string>
     */
    public function normalizeEmails(array|string $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $clean = [];
        foreach ($raw as $email) {
            $normalized = strtolower(trim((string) $email));
            if ($normalized !== '' && filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false) {
                $clean[$normalized] = $normalized;
            }
        }

        return array_values($clean);
    }

    protected function resolveTimezone(string $tz): string
    {
        $tz = trim($tz);
        if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return 'Africa/Johannesburg';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    protected function resolveAttachments(array $input): array
    {
        if (isset($input['attachments']) && is_array($input['attachments'])) {
            return array_values(array_filter(array_map('trim', $input['attachments']), fn (string $p) => $p !== ''));
        }

        $attachPdf = (bool) ($input['attach_service_offering_pdf'] ?? true);
        if (! $attachPdf) {
            return [];
        }

        $defaultPdf = trim((string) config('laravel-crm.pre_call.default_pdf_path', ''));

        return $defaultPdf !== '' ? [$defaultPdf] : [];
    }

    protected function resolveCompanyName(Lead $lead): string
    {
        if ($lead->organization && trim((string) $lead->organization->name) !== '') {
            return trim((string) $lead->organization->name);
        }

        $title = trim((string) $lead->title);
        if (str_contains($title, ' - ')) {
            return trim(explode(' - ', $title, 2)[0]);
        }
        if (str_contains($title, ' — ')) {
            return trim(explode(' — ', $title, 2)[0]);
        }

        return $title !== '' ? $title : 'your team';
    }

    /**
     * @param  array<int, string>  $attendeeEmails
     */
    protected function resolveGreetingNames(Lead $lead, array $attendeeEmails): string
    {
        $names = [];

        if ($lead->person && trim((string) $lead->person->first_name) !== '') {
            $names[] = trim((string) $lead->person->first_name);
        }

        foreach ($attendeeEmails as $email) {
            $localPart = explode('@', $email)[0] ?? '';
            $firstSegment = preg_split('/[._-]+/', $localPart)[0] ?? '';
            $candidate = ucfirst(strtolower(trim($firstSegment)));
            if ($candidate !== '' && strlen($candidate) >= 2 && ! in_array($candidate, ['Info', 'Hello', 'Team', 'Admin', 'Sales', 'Contact'], true)) {
                if (! in_array($candidate, $names, true)) {
                    $names[] = $candidate;
                }
            }
        }

        if ($names === []) {
            return 'there';
        }

        if (count($names) === 1) {
            return $names[0];
        }

        if (count($names) === 2) {
            return $names[0].' and '.$names[1];
        }

        $last = array_pop($names);

        return implode(', ', $names).', and '.$last;
    }

    protected function defaultSubject(string $companyName): string
    {
        return "Quick 3-min briefing + service overview ahead of our call ({$companyName} x Techfusion Automata)";
    }

    protected function ensureReplySubject(string $subject): string
    {
        return preg_match('/^re:\s*/i', $subject) ? $subject : 'Re: '.$subject;
    }

    protected function buildContextLine(string $prospectContext, string $companyName, bool $useLlm): string
    {
        if ($prospectContext === '') {
            return "your {$companyName} pipeline, data workflows, and highest-leverage automation wedge";
        }

        if ($useLlm) {
            $client = $this->llmClient ?? app(OutreachLlmClient::class);
            $polished = $client->chatText(
                'Rewrite the prospect context into one concise, natural clause (max 22 words, no quotes, no preamble) that completes the sentence: "So we can skip the generic intro and spend our 30 minutes directly on ...". Preserve all concrete facts.',
                "Company: {$companyName}\nContext: {$prospectContext}",
                ['max_tokens' => 80, 'temperature' => 0.2, 'timeout_seconds' => 6]
            );

            if (is_string($polished) && trim($polished) !== '') {
                return rtrim(trim($polished, " \t\n\r\0\x0B\"'."), '.');
            }
        }

        return rtrim($prospectContext, '.');
    }

    protected function renderTouchBody(
        string $touchKey,
        string $greetingNames,
        string $companyName,
        Carbon $meetingLocal,
        string $timezone,
        string $meetingUrl,
        string $briefingUrl,
        string $contextLine,
        bool $hasPdf,
        bool $t7dScheduled
    ): string {
        $senderName = (string) config('laravel-crm.pre_call.sender_name', 'Muzikayise Khuzwayo');
        $senderShort = (string) config('laravel-crm.pre_call.sender_short_name', 'Muzi');
        $senderTitle = (string) config('laravel-crm.pre_call.sender_title', 'Founder, Techfusion Automata');
        $dateLabel = $meetingLocal->format('l, M j');
        $timeLabel = $meetingLocal->format('H:i').' '.$timezone;
        $pdfLine = $hasPdf
            ? "\nI've also attached our 4-page Service Offering overview for reference."
            : '';

        return match ($touchKey) {
            PreCallTouchpoint::TOUCH_T_MINUS_7D => <<<TEXT
Hi {$greetingNames},

Confirming our upcoming call on {$dateLabel} at {$timeLabel} ({$companyName} x Techfusion Automata).

So we can skip the generic intro and spend our time directly on {$contextLine}, I put together a quick 3.5-minute briefing covering our four engineering principles for owned agentic lead gen & data streamlining, plus verified client outcomes:

-> Watch here (3.5 min): {$briefingUrl}{$pdfLine}

Meeting link for your calendar: {$meetingUrl}

Looking forward to speaking next week,
{$senderName}
{$senderTitle}
TEXT,

            PreCallTouchpoint::TOUCH_T_MINUS_24H => $t7dScheduled
                ? <<<TEXT
Hi {$greetingNames},

Looking forward to our conversation tomorrow at {$timeLabel}.

Ahead of our call, here is the quick 3.5-minute briefing link again so we can dive straight into {$contextLine}:

-> Watch here (3.5 min): {$briefingUrl}{$pdfLine}

Proposed agenda for tomorrow:
1. {$companyName}'s current workflow, target ICP, and bottleneck ({$contextLine}) (10 min)
2. How we apply our engineering principles, self-hosted AI, and channel/data adapters to your stack + live walkthrough (10 min)
3. Scoping a focused 5-to-14-day Phase 1 sprint if there's a clear fit (10 min)

See you tomorrow,
{$senderName}
{$senderTitle}
TEXT
                : <<<TEXT
Hi {$greetingNames},

Looking forward to our conversation tomorrow at {$timeLabel}.

So we can skip the generic intro and spend our 30 minutes directly on {$contextLine}, I recorded a quick 3.5-minute briefing covering our four engineering principles for owned agentic lead gen & data streamlining, verified client outcomes, and a brief look at our own live system:

-> Watch here (3.5 min): {$briefingUrl}{$pdfLine}

Proposed agenda for tomorrow:
1. {$companyName}'s current workflow, target ICP, and bottleneck ({$contextLine}) (10 min)
2. How we apply our engineering principles, self-hosted AI, and channel/data adapters to your stack + live walkthrough (10 min)
3. Scoping a focused 5-to-14-day Phase 1 sprint if there's a clear fit (10 min)

See you tomorrow,
{$senderName}
{$senderTitle}
TEXT,

            PreCallTouchpoint::TOUCH_DAY_OF_MORNING => <<<TEXT
Hi {$greetingNames},

Quick check-in ahead of our call later today at {$timeLabel} — did you get a chance to watch the 3.5-minute briefing?

If there are any specific questions you want to cover live on how this applies to {$companyName}, feel free to reply here and I'll make sure we address them directly.

Best,
{$senderShort}
TEXT,

            PreCallTouchpoint::TOUCH_T_MINUS_15M => <<<TEXT
Hi {$greetingNames} — jumping on in 15 minutes ({$timeLabel}) with the live walkthrough ready.

Here's the meeting link for quick access: {$meetingUrl}

See you shortly,
{$senderShort}
TEXT,

            default => '',
        };
    }
}
