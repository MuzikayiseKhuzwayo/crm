<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Jobs\ProcessInboundOutreachReplyJob;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReconciliationService;

class OutreachActivityService
{
    /**
     * Record a first-class OutreachActivity + polymorphic CRM Activity, with idempotent deduplication
     * and in-place upgrade when a full thread scrape supersedes a truncated inbox snippet.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{status: 'created'|'upgraded'|'deduplicated'|'unmatched', activity: ?OutreachActivity}
     */
    public function record(array $attributes): array
    {
        $teamId = isset($attributes['team_id']) ? (int) $attributes['team_id'] : null;
        $platform = strtolower(trim((string) ($attributes['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN)));
        $accountKey = trim((string) ($attributes['account_key'] ?? 'default')) ?: 'default';
        $activityType = strtolower(trim((string) ($attributes['activity_type'] ?? OutreachActivity::TYPE_MESSAGE_SENT)));
        $actor = strtolower(trim((string) ($attributes['actor'] ?? OutreachActivity::ACTOR_USER)));
        $direction = isset($attributes['direction']) && $attributes['direction'] !== null
            ? strtolower(trim((string) $attributes['direction']))
            : $this->inferDirection($activityType, $actor);

        /** @var Lead|null $lead */
        $lead = $attributes['lead'] ?? null;
        /** @var Person|null $person */
        $person = $attributes['person'] ?? null;
        /** @var LinkedinCampaign|null $campaign */
        $campaign = $attributes['campaign'] ?? null;
        /** @var LinkedinCampaignRecipient|null $recipient */
        $recipient = $attributes['recipient'] ?? null;

        if (! $lead && $recipient && $recipient->lead_id) {
            $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->lead_id);
        }
        if (! $person && $lead && $lead->person_id) {
            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id);
        }
        if (! $person && $recipient && $recipient->person_id) {
            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->person_id);
        }

        $target = $lead ?? $person;
        if (! $target) {
            return ['status' => 'unmatched', 'activity' => null];
        }

        $rawBody = isset($attributes['body']) ? trim((string) $attributes['body']) : null;
        if ($rawBody !== null && $rawBody !== '') {
            $rawBody = LinkedinOutreachMessage::stripSenderPrefix($rawBody);
        }
        $body = ($rawBody !== null && $rawBody !== '') ? $rawBody : null;
        $step = isset($attributes['step']) && $attributes['step'] !== null ? (int) $attributes['step'] : null;
        $source = trim((string) ($attributes['source'] ?? OutreachActivity::SOURCE_WORKER)) ?: OutreachActivity::SOURCE_WORKER;
        if (
            $body !== null
            && in_array($source, [OutreachActivity::SOURCE_INBOX_SYNC, OutreachActivity::SOURCE_THREAD_SCRAPE], true)
            && in_array($activityType, [OutreachActivity::TYPE_MESSAGE_SENT, OutreachActivity::TYPE_MESSAGE_RECEIVED], true)
            && $this->isJunkScrapedMessage($body)
        ) {
            return ['status' => 'deduplicated', 'activity' => null];
        }
        $senderName = isset($attributes['sender_name']) && trim((string) $attributes['sender_name']) !== ''
            ? trim((string) $attributes['sender_name'])
            : ($actor === OutreachActivity::ACTOR_LEAD ? ($person?->name ?? null) : null);
        $senderHandle = isset($attributes['sender_handle']) && trim((string) $attributes['sender_handle']) !== ''
            ? trim((string) $attributes['sender_handle'])
            : ($recipient?->resolvedNormalizedHandle());
        $threadUrl = isset($attributes['thread_url']) && trim((string) $attributes['thread_url']) !== ''
            ? trim((string) $attributes['thread_url'])
            : null;
        $metadata = is_array($attributes['metadata'] ?? null) ? $attributes['metadata'] : [];
        if ($campaign && ! isset($metadata['campaign_name'])) {
            $metadata['campaign_name'] = $campaign->name;
        }

        $occurredAt = $this->parseTimestamp($attributes['occurred_at'] ?? null) ?? now();
        $messageId = $platform === OutreachActivity::PLATFORM_EMAIL
            ? trim((string) ($metadata['message_id'] ?? ''))
            : '';
        $fallbackKey = ($recipient?->id ?? $lead?->id ?? $person?->id ?? $senderHandle ?? '0').'|'.($step ?? 0);
        $contentHash = $messageId !== ''
            ? hash('sha256', 'email|'.strtolower($messageId))
            : OutreachActivity::computeContentHash($activityType, $body, $fallbackKey);

        $existing = $this->findExistingDuplicate(
            $teamId ?? $campaign?->team_id ?? $recipient?->team_id ?? $target->team_id,
            $lead?->id,
            $person?->id,
            $recipient?->id,
            $platform,
            $activityType,
            $contentHash,
            $body,
            $messageId !== '' ? $messageId : null
        );

        if ($existing) {
            $upgraded = $this->maybeUpgradeExisting($existing, $body, $source, $occurredAt, $senderName, $threadUrl, $metadata);

            return [
                'status' => $upgraded ? 'upgraded' : 'deduplicated',
                'activity' => $existing,
            ];
        }

        $effectiveTeamId = $teamId ?? $recipient?->team_id ?? $campaign?->team_id ?? $target->team_id;

        $outreachActivity = OutreachActivity::create([
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => $effectiveTeamId,
            'lead_id' => $lead?->id,
            'person_id' => $person?->id,
            'linkedin_campaign_id' => $campaign?->id,
            'linkedin_campaign_recipient_id' => $recipient?->id,
            'platform' => $platform,
            'account_key' => $accountKey,
            'activity_type' => $activityType,
            'actor' => $actor,
            'direction' => $direction,
            'step' => $step,
            'body' => $body,
            'sender_name' => $senderName,
            'sender_handle' => $senderHandle,
            'source' => $source,
            'thread_url' => $threadUrl,
            'content_hash' => $contentHash,
            'metadata' => ! empty($metadata) ? $metadata : null,
            'occurred_at' => $occurredAt,
        ]);

        $this->attachTimelineActivity($outreachActivity, $target, $lead, $person, $campaign, $actor, $occurredAt, $effectiveTeamId);

        if (
            $platform === OutreachActivity::PLATFORM_EMAIL
            && ($direction === OutreachActivity::DIRECTION_INBOUND || $actor === OutreachActivity::ACTOR_LEAD)
        ) {
            $this->haltActiveEmailSequencesOnReply($lead, $person, $effectiveTeamId, $occurredAt);
        }

        if ($this->activitySatisfiesOutreachTasks($outreachActivity)) {
            $this->reconcileOpenOutreachTasksForActivity($outreachActivity, $lead, $person);
        }

        if (in_array($activityType, [OutreachActivity::TYPE_MESSAGE_SENT, OutreachActivity::TYPE_MESSAGE_RECEIVED], true)) {
            app(OpportunityReconciliationService::class)->reconcileForAuthor(
                $effectiveTeamId !== null ? (int) $effectiveTeamId : null,
                (string) ($metadata['post_author_url'] ?? $metadata['profile_url'] ?? ''),
                $senderHandle,
                $senderName ?: $person?->name
            );
        }

        return ['status' => 'created', 'activity' => $outreachActivity];
    }

    public function activitySatisfiesOutreachTasks(OutreachActivity $activity): bool
    {
        $type = strtolower(trim((string) $activity->activity_type));
        $direction = strtolower(trim((string) $activity->direction));

        if (in_array($type, [
            OutreachActivity::TYPE_CONNECTION_SENT,
            OutreachActivity::TYPE_CONNECTION_ACCEPTED,
        ], true)) {
            return true;
        }

        return $type === OutreachActivity::TYPE_MESSAGE_SENT
            && $direction === OutreachActivity::DIRECTION_OUTBOUND;
    }

    /**
     * Auto-complete open outreach playbook tasks that have already been satisfied
     * by an outbound OutreachActivity, without triggering duplicate manual follow-up tasks.
     */
    public function reconcileOpenOutreachTasksForActivity(
        OutreachActivity $activity,
        ?Lead $lead = null,
        ?Person $person = null,
        bool $dryRun = false
    ): int {
        if (! $this->activitySatisfiesOutreachTasks($activity)) {
            return 0;
        }

        if (! $lead && $activity->lead_id) {
            $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($activity->lead_id);
        }
        if (! $person && $activity->person_id) {
            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($activity->person_id);
        }

        if (! $lead && ! $person) {
            return 0;
        }

        $openTasks = Task::withoutGlobalScope(BelongsToTeamsScope::class)
            ->whereNull('completed_at')
            ->where(function (Builder $q) use ($lead, $person) {
                if ($lead) {
                    $q->where(function (Builder $lq) use ($lead) {
                        $lq->whereIn('taskable_type', array_unique([Lead::class, $lead->getMorphClass()]))
                            ->where('taskable_id', $lead->id);
                    });
                }
                if ($person) {
                    $method = $lead ? 'orWhere' : 'where';
                    $q->{$method}(function (Builder $pq) use ($person) {
                        $pq->whereIn('taskable_type', array_unique([Person::class, $person->getMorphClass()]))
                            ->where('taskable_id', $person->id);
                    });
                }
            })
            ->get();

        if ($openTasks->isEmpty()) {
            return 0;
        }

        $completedAt = $activity->occurred_at ?? $activity->created_at ?? now();
        $platformLabel = ucfirst(strtolower(trim((string) ($activity->platform ?: 'outreach'))));
        $actionLabel = str_replace('_', ' ', strtolower(trim((string) $activity->activity_type)));
        $auditNote = "[Auto-completed via {$platformLabel} {$actionLabel} on {$completedAt->format('Y-m-d H:i')}]";

        $completedCount = 0;

        foreach ($openTasks as $task) {
            if (! $this->isTaskSatisfiedByActivity($task, $activity)) {
                continue;
            }

            $completedCount++;

            if ($dryRun) {
                continue;
            }

            $existingDescription = (string) ($task->description ?? '');
            if (! str_contains($existingDescription, '[Auto-completed via ')) {
                $task->description = trim($existingDescription."\n\n".$auditNote);
            }
            $task->completed_at = $completedAt;
            // Bypass TaskObserver so automated outreach does not spawn duplicate manual Playbook Scenario tasks.
            $task->saveQuietly();

            if ($lead) {
                app(LeadStatusAutomationService::class)->handleTaskCompleted($task, autoCreateTasks: false);
            }
        }

        return $completedCount;
    }

    public function isTaskSatisfiedByActivity(Task $task, OutreachActivity $activity): bool
    {
        $taskName = strtolower(trim((string) ($task->name ?? '')));
        if ($taskName === '') {
            return false;
        }

        $initialOutreachPatterns = [
            'linkedin note:',
            'send a connection request',
            'connection request',
            'connection note',
            'connect with prospect',
        ];

        foreach ($initialOutreachPatterns as $pattern) {
            if (str_contains($taskName, $pattern)) {
                return true;
            }
        }

        $type = strtolower(trim((string) $activity->activity_type));
        $direction = strtolower(trim((string) $activity->direction));
        if ($type !== OutreachActivity::TYPE_MESSAGE_SENT || $direction !== OutreachActivity::DIRECTION_OUTBOUND) {
            return false;
        }

        $followUpPlaybookPatterns = [
            'playbook scenario 1',
            'playbook scenario 4',
        ];

        foreach ($followUpPlaybookPatterns as $pattern) {
            if (str_contains($taskName, $pattern)) {
                $occurredAt = $activity->occurred_at ?? $activity->created_at;
                if ($task->created_at === null || $occurredAt === null) {
                    return true;
                }

                return $occurredAt->greaterThanOrEqualTo($task->created_at);
            }
        }

        return false;
    }

    protected function haltActiveEmailSequencesOnReply(
        ?Lead $lead,
        ?Person $person,
        ?int $teamId,
        Carbon $occurredAt
    ): void {
        if (! $lead && ! $person) {
            return;
        }

        $activeRecipients = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with('campaign')
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereIn('status', LinkedinCampaignRecipient::ACTIVE_STATUSES)
            ->where(function (Builder $q) use ($lead, $person) {
                if ($lead) {
                    $q->where('lead_id', $lead->id);
                }
                if ($person) {
                    $lead ? $q->orWhere('person_id', $person->id) : $q->where('person_id', $person->id);
                }
            })
            ->get();

        foreach ($activeRecipients as $activeRecipient) {
            $activeCampaign = $activeRecipient->campaign;
            if (! $activeCampaign) {
                continue;
            }

            $isEmailCampaign = $activeCampaign->effectivePlatform() === LinkedinCampaign::PLATFORM_EMAIL;
            $hasEmailStep = collect(is_array($activeCampaign->sequence_steps) ? $activeCampaign->sequence_steps : [])
                ->contains(fn ($step) => is_array($step) && ($step['action'] ?? null) === 'send_email');

            if (! $isEmailCampaign && ! $hasEmailStep) {
                continue;
            }

            $activeRecipient->update([
                'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
                'replied_at' => $occurredAt,
                'next_action_at' => null,
            ]);

            $activeCampaign->increment('replied_count');
        }
    }

    /**
     * Ingest a chronological transcript of thread messages for a recipient or Lead/Person handle.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<string, mixed>  $context
     * @return array{created: int, upgraded: int, deduplicated: int, unmatched: int, matched_lead_id: ?int}
     */
    public function syncThreadTranscript(
        ?int $teamId,
        string $platform,
        string $accountKey,
        array $messages,
        array $context = []
    ): array {
        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $accountKey = trim($accountKey) ?: 'default';

        /** @var LinkedinCampaignRecipient|null $recipient */
        $recipient = $context['recipient'] ?? null;
        /** @var LinkedinCampaign|null $campaign */
        $campaign = $context['campaign'] ?? null;
        /** @var Lead|null $lead */
        $lead = $context['lead'] ?? null;
        /** @var Person|null $person */
        $person = $context['person'] ?? null;

        if (! $recipient && ! empty($context['recipient_external_id'])) {
            $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->where('external_id', (string) $context['recipient_external_id'])
                ->first();
        }

        $mode = strtolower(trim((string) ($context['mode'] ?? 'live'))) === 'backfill' ? 'backfill' : 'live';
        $isBackfill = $mode === 'backfill';

        $normalizedHandle = ! empty($context['handle'])
            ? $this->normalizeHandle($platform, (string) $context['handle'])
            : ($recipient?->resolvedNormalizedHandle());

        $candidateMemberId = LinkedinCampaignRecipient::extractPlatformMemberId(
            $platform,
            is_string($context['member_urn'] ?? null) ? $context['member_urn'] : null,
            is_string($context['handle'] ?? null) ? $context['handle'] : null,
            is_string($context['thread_url'] ?? null) ? $context['thread_url'] : null
        );

        if (! $recipient && ($normalizedHandle || $candidateMemberId !== null)) {
            $matchingRecipients = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with('campaign')
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->where('platform', $platform)
                ->where(function (Builder $q) use ($normalizedHandle, $candidateMemberId, $platform): void {
                    $hasCond = false;
                    if ($normalizedHandle) {
                        $q->where('normalized_handle', $normalizedHandle);
                        $hasCond = true;
                        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
                            $q->orWhere('normalized_linkedin_slug', $normalizedHandle);
                        }
                    }
                    if ($candidateMemberId !== null) {
                        $hasCond
                            ? $q->orWhere('platform_member_id', $candidateMemberId)
                            : $q->where('platform_member_id', $candidateMemberId);
                    }
                })
                ->orderByDesc('updated_at')
                ->get();

            $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey);
            $recipient = $expandedAccountKeys === null
                ? $matchingRecipients->first()
                : $matchingRecipients->first(
                    fn (LinkedinCampaignRecipient $cand): bool => in_array(
                        $cand->campaign?->effectiveAccountKey() ?? 'default',
                        $expandedAccountKeys,
                        true
                    )
                );

            if (! $recipient && ! $isBackfill) {
                $recipient = $matchingRecipients->first();
            }
        }

        $rawThreadUrlForMatch = isset($context['thread_url']) ? trim((string) $context['thread_url']) : '';
        if (! $recipient && $rawThreadUrlForMatch !== '') {
            $priorActivity = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->where('platform', $platform)
                ->where('thread_url', $rawThreadUrlForMatch)
                ->where(function (Builder $q): void {
                    $q->whereNotNull('linkedin_campaign_recipient_id')
                        ->orWhereNotNull('lead_id');
                })
                ->orderByDesc('id')
                ->first();

            if ($priorActivity) {
                if ($priorActivity->linkedin_campaign_recipient_id) {
                    $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                        ->find($priorActivity->linkedin_campaign_recipient_id);
                }
                if (! $lead && $priorActivity->lead_id) {
                    $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($priorActivity->lead_id);
                }
                if (! $person && $priorActivity->person_id) {
                    $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($priorActivity->person_id);
                }
            }
        }

        if ($recipient && $candidateMemberId !== null && $recipient->platform_member_id !== $candidateMemberId) {
            $recipient->update(['platform_member_id' => $candidateMemberId]);
        }

        if ($recipient && ! $campaign) {
            $campaign = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
                ->find($recipient->linkedin_campaign_id);
        }

        if ($recipient) {
            $lead = $lead ?? ($recipient->lead_id ? Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->lead_id) : null);
            $person = $person ?? ($recipient->person_id ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->person_id) : null);
        }

        if (! $lead && ! $person && $normalizedHandle) {
            $resolved = $this->resolveTargetByHandle($teamId, $platform, $normalizedHandle);
            $lead = $resolved['lead'];
            $person = $resolved['person'];
        }
        $cursorTeamId = config('laravel-crm.teams', false)
            ? ($teamId ?? $recipient?->team_id ?? $campaign?->team_id)
            : null;
        $backfillCursorId = isset($context['backfill_cursor_id']) && is_numeric($context['backfill_cursor_id'])
            ? (int) $context['backfill_cursor_id']
            : null;
        if (LinkedinOutreachService::expandAccountKeyFilter($accountKey) === null) {
            $cursorAccountKey = null;
            if ($backfillCursorId !== null) {
                $cursorAccountKey = OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('id', $backfillCursorId)
                    ->value('account_key');
            }
            $accountKey = $campaign?->effectiveAccountKey()
                ?: ($cursorAccountKey && LinkedinOutreachService::expandAccountKeyFilter($cursorAccountKey) !== null ? $cursorAccountKey : null)
                ?: 'default';
        }
        $reachedThreadStart = (bool) ($context['reached_thread_start'] ?? false);
        $rawThreadUrl = isset($context['thread_url']) ? trim((string) $context['thread_url']) : null;
        $threadUrl = ($rawThreadUrl !== null && $rawThreadUrl !== '' && OutreachBackfillCursor::isValidThreadUrl($platform, $rawThreadUrl))
            ? $rawThreadUrl
            : null;

        if (! $lead && ! $person) {
            if ($backfillCursorId !== null) {
                app(OutreachBackfillService::class)->markSynced(
                    $cursorTeamId,
                    $platform,
                    $accountKey,
                    $normalizedHandle,
                    $backfillCursorId,
                    null,
                    null,
                    0,
                    $reachedThreadStart,
                    ['thread_url' => $threadUrl]
                );
            }

            return [
                'created' => 0,
                'upgraded' => 0,
                'deduplicated' => 0,
                'unmatched' => count($messages),
                'matched_lead_id' => null,
            ];
        }

        $counts = [
            'created' => 0,
            'upgraded' => 0,
            'deduplicated' => 0,
            'unmatched' => 0,
            'matched_lead_id' => $lead?->id,
        ];

        $source = (string) ($context['source'] ?? OutreachActivity::SOURCE_THREAD_SCRAPE);

        $minuteBurstCounts = [];
        $lastEmittedAt = null;
        $earliestOccurredAt = null;
        $latestOccurredAt = null;
        $latestInboundAt = null;
        $latestInboundSnippet = null;
        $trailingInbound = [];
        $effectiveTeamId = $teamId ?? $recipient?->team_id ?? $campaign?->team_id ?? $lead?->team_id ?? $person?->team_id;
        $messages = $this->normalizeThreadMessageDirections(
            $messages,
            $campaign,
            $recipient,
            $person,
            $lead,
            $normalizedHandle
        );

        $outreachService = null;
        $resolveOutreachService = static function () use (&$outreachService): LinkedinOutreachService {
            return $outreachService ??= app(LinkedinOutreachService::class);
        };

        $parsedTimestamps = [];
        $hasRealTimestamp = [];
        $lastRealTs = null;
        foreach ($messages as $idx => $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $precision = strtolower(trim((string) ($msg['timestamp_precision'] ?? '')));
            $parsed = $this->parseTimestamp($msg['occurred_at'] ?? null);
            $isReal = $parsed !== null && $precision !== 'estimated';
            $hasRealTimestamp[$idx] = $isReal;
            if ($isReal) {
                $parsedTimestamps[$idx] = $parsed;
                $lastRealTs = $parsed->copy();
            } elseif ($lastRealTs !== null) {
                $parsedTimestamps[$idx] = $lastRealTs->copy()->addSeconds($idx % 60);
            }
        }

        $nextRealTs = null;
        for ($idx = count($messages) - 1; $idx >= 0; $idx--) {
            if (! empty($hasRealTimestamp[$idx]) && isset($parsedTimestamps[$idx])) {
                $nextRealTs = $parsedTimestamps[$idx]->copy();
            } elseif (! isset($parsedTimestamps[$idx]) && $nextRealTs !== null) {
                $parsedTimestamps[$idx] = $nextRealTs->copy();
            }
        }

        $historicalFallbackTs = $recipient?->last_dm_sent_at
            ?? $recipient?->connected_at
            ?? $recipient?->connect_sent_at
            ?? $recipient?->created_at
            ?? $lead?->created_at;

        foreach ($messages as $idx => $msg) {
            if (! is_array($msg)) {
                continue;
            }

            $body = trim((string) ($msg['body'] ?? $msg['text'] ?? ''));
            if ($body === '' || $this->isJunkScrapedMessage($body)) {
                continue;
            }

            $direction = strtolower(trim((string) ($msg['direction'] ?? 'outbound')));
            $isInbound = $direction === OutreachActivity::DIRECTION_INBOUND;
            $activityType = $isInbound
                ? OutreachActivity::TYPE_MESSAGE_RECEIVED
                : OutreachActivity::TYPE_MESSAGE_SENT;
            $actor = $isInbound ? OutreachActivity::ACTOR_LEAD : OutreachActivity::ACTOR_USER;

            $isRealTs = ! empty($hasRealTimestamp[$idx]);
            if (isset($parsedTimestamps[$idx])) {
                $occurredAt = $parsedTimestamps[$idx]->copy();
            } elseif ($isBackfill && $historicalFallbackTs !== null) {
                $occurredAt = $historicalFallbackTs->copy()->addSeconds($idx % 60);
            } else {
                $occurredAt = $this->parseTimestamp($msg['occurred_at'] ?? null) ?? now();
            }

            $msgPrecision = strtolower(trim((string) ($msg['timestamp_precision'] ?? '')));
            $currentMinuteKey = $occurredAt->format('Y-m-d H:i');
            if ($msgPrecision !== 'exact') {
                if ($occurredAt->second === 0) {
                    $burstOffset = $minuteBurstCounts[$currentMinuteKey] ?? 0;
                    $minuteBurstCounts[$currentMinuteKey] = min(59, $burstOffset + 1);
                    if ($burstOffset > 0) {
                        $occurredAt = $occurredAt->copy()->addSeconds($burstOffset);
                    }
                }
                if (
                    $lastEmittedAt !== null
                    && $occurredAt->lte($lastEmittedAt)
                    && $currentMinuteKey === $lastEmittedAt->format('Y-m-d H:i')
                ) {
                    $nextSec = min(59, $lastEmittedAt->second + 1);
                    $occurredAt = $occurredAt->copy()->setSecond($nextSec);
                }
            }
            $lastEmittedAt = $occurredAt->copy();

            if ($isRealTs) {
                if ($earliestOccurredAt === null || $occurredAt->lt($earliestOccurredAt)) {
                    $earliestOccurredAt = $occurredAt->copy();
                }
                if ($latestOccurredAt === null || $occurredAt->gt($latestOccurredAt)) {
                    $latestOccurredAt = $occurredAt->copy();
                }
            }

            $metadata = array_filter([
                'raw_timestamp' => $msg['raw_timestamp'] ?? null,
                'timestamp_precision' => $msg['timestamp_precision'] ?? null,
                'message_index' => isset($msg['message_index']) ? (int) $msg['message_index'] : $idx,
                'sync_mode' => $isBackfill ? 'backfill' : null,
            ], static fn ($v) => $v !== null && $v !== '');

            $msgStep = isset($msg['step']) && is_numeric($msg['step'])
                ? (int) $msg['step']
                : ($recipient ? (int) $recipient->current_step : null);

            if ($resolveOutreachService()->isSystemPlaceholderSnippet($body)) {
                continue;
            }

            if ($recipient && $campaign) {
                $this->recordLegacyMessageIfUnseen(
                    $recipient,
                    $campaign,
                    $isInbound ? LinkedinOutreachMessage::DIRECTION_INBOUND : LinkedinOutreachMessage::DIRECTION_OUTBOUND,
                    LinkedinOutreachMessage::SOURCE_THREAD_RECONCILE,
                    $body,
                    $msgStep ?? (int) $recipient->current_step,
                    $occurredAt
                );
            }

            $res = $this->record([
                'team_id' => $effectiveTeamId,
                'lead' => $lead,
                'person' => $person,
                'campaign' => $campaign,
                'recipient' => $recipient,
                'platform' => $platform,
                'account_key' => $accountKey,
                'activity_type' => $activityType,
                'actor' => $actor,
                'direction' => $isInbound ? OutreachActivity::DIRECTION_INBOUND : OutreachActivity::DIRECTION_OUTBOUND,
                'step' => $msgStep,
                'body' => $body,
                'sender_name' => $msg['sender_name'] ?? null,
                'sender_handle' => $msg['sender_handle'] ?? ($isInbound ? $normalizedHandle : null),
                'source' => $source,
                'thread_url' => $threadUrl,
                'metadata' => $metadata,
                'occurred_at' => $occurredAt,
            ]);

            $counts[$res['status']]++;

            if ($isInbound) {
                $trailingInbound[] = [
                    'body' => $body,
                    'occurred_at' => $occurredAt->copy(),
                    'created' => $res['status'] === 'created',
                ];
            } else {
                // Any earlier inbound bubbles have already been answered by this outbound message.
                $trailingInbound = [];
            }

            if (
                $isInbound
                && ! $resolveOutreachService()->isLikelyAutomatedReply($body)
                && ($latestInboundAt === null || $occurredAt->gte($latestInboundAt))
            ) {
                $latestInboundAt = $occurredAt->copy();
                $latestInboundSnippet = $body;
            }
        }

        if (! $isBackfill && $recipient && ! empty($trailingInbound)) {
            $hasNewTrailingInbound = false;
            foreach ($trailingInbound as $entry) {
                if ($entry['created']) {
                    $hasNewTrailingInbound = true;
                    break;
                }
            }

            if ($hasNewTrailingInbound) {
                $coalescedBody = implode("\n", array_column($trailingInbound, 'body'));
                $lastTrailing = end($trailingInbound);
                /** @var Carbon $lastTrailingAt */
                $lastTrailingAt = $lastTrailing['occurred_at'];

                ProcessInboundOutreachReplyJob::dispatch(
                    $recipient->id,
                    $coalescedBody,
                    LinkedinOutreachMessage::computeContentHash($coalescedBody),
                    $lastTrailingAt->toIso8601String()
                )->afterCommit();
            }
        }

        $outreachAnchor = $recipient?->connect_sent_at ?? $recipient?->connected_at ?? $recipient?->created_at;
        $isPostOutreachInbound = $latestInboundAt !== null
            && (! $isBackfill || $outreachAnchor === null || $latestInboundAt->gte($outreachAnchor->copy()->subMinutes(5)));

        if (
            $recipient
            && $campaign
            && $isPostOutreachInbound
            && empty(($recipient->metadata ?? [])['pending_reply_draft_id'])
            && (
                in_array($recipient->status, [
                    LinkedinCampaignRecipient::STATUS_QUEUED,
                    LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
                    LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY,
                    LinkedinCampaignRecipient::STATUS_CONNECTED,
                    LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                ], true)
                || ($recipient->status === LinkedinCampaignRecipient::STATUS_COMPLETED && $recipient->replied_at === null)
            )
        ) {
            $recipient->update([
                'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
                'replied_at' => $recipient->replied_at ?? $latestInboundAt,
                'next_action_at' => null,
                'lease_token' => null,
                'leased_at' => null,
                'lease_expires_at' => null,
                'worker_id' => null,
                'attempt_count' => 0,
            ]);

            $campaign->increment('replied_count');

            LinkedinOutreachEvent::create([
                'team_id' => $effectiveTeamId,
                'linkedin_campaign_id' => $campaign->id,
                'linkedin_campaign_recipient_id' => $recipient->id,
                'platform' => $platform,
                'account_key' => $accountKey,
                'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
                'step' => (int) $recipient->current_step,
                'payload' => array_filter([
                    'source' => $source,
                    'snippet' => $latestInboundSnippet !== null ? mb_substr($latestInboundSnippet, 0, 400) : null,
                    'thread_url' => $threadUrl,
                ], static fn ($v) => $v !== null && $v !== ''),
                'occurred_at' => $latestInboundAt,
            ]);

            if ($lead) {
                $lead->update(['relay_status' => 'engaged']);
            }

            $resolveOutreachService()->syncLeadStageForOutreachEvent($recipient, 'replied');
        }

        if ($isBackfill || $backfillCursorId !== null) {
            app(OutreachBackfillService::class)->markSynced(
                $cursorTeamId,
                $platform,
                $accountKey,
                $normalizedHandle,
                $backfillCursorId,
                $earliestOccurredAt,
                $latestOccurredAt,
                $counts['created'],
                $reachedThreadStart,
                [
                    'lead_id' => $lead?->id,
                    'person_id' => $person?->id,
                    'recipient_id' => $recipient?->id,
                    'thread_url' => $threadUrl,
                ]
            );
        }

        if ($lead && ($counts['created'] > 0 || $counts['upgraded'] > 0)) {
            ConversationIntelligenceService::dispatchDebounced($lead->id);
        }

        return $counts;
    }

    /**
     * Fallback handle matcher for non-campaign Leads/People across supported social columns.
     *
     * @return array{lead: ?Lead, person: ?Person}
     */
    public function resolveTargetByHandle(?int $teamId, string $platform, string $rawHandle): array
    {
        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $normalized = $this->normalizeHandle($platform, $rawHandle);

        if ($normalized === null || $normalized === '') {
            return ['lead' => null, 'person' => null];
        }

        $column = $this->socialColumnForPlatform($platform);
        $likeNeedle = '%'.$normalized.'%';

        $leads = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereNotNull($column)
            ->where($column, 'like', $likeNeedle)
            ->orderByDesc('updated_at')
            ->limit(25)
            ->get();

        foreach ($leads as $lead) {
            $candidate = $this->normalizeHandle($platform, (string) $lead->{$column});
            if ($candidate === $normalized) {
                $person = $lead->person_id
                    ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id)
                    : null;

                return ['lead' => $lead, 'person' => $person];
            }
        }

        $people = Person::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereNotNull($column)
            ->where($column, 'like', $likeNeedle)
            ->orderByDesc('updated_at')
            ->limit(25)
            ->get();

        foreach ($people as $person) {
            $candidate = $this->normalizeHandle($platform, (string) $person->{$column});
            if ($candidate === $normalized) {
                $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                    ->where('person_id', $person->id)
                    ->orderByDesc('updated_at')
                    ->first();

                return ['lead' => $lead, 'person' => $person];
            }
        }

        return ['lead' => null, 'person' => null];
    }

    protected function isJunkScrapedMessage(string $body): bool
    {
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $body));
        if ($collapsed === '') {
            return true;
        }

        if (preg_match('/[\p{L}\p{N}\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $collapsed) !== 1) {
            return true;
        }

        return preg_match(
            '/^(?:questions\?\s*visit our help center\.?|manage your account and privacy\s*go to your settings\.?|recommendation transparency\s*learn more about recommended content\.?)$/i',
            $collapsed
        ) === 1;
    }

    protected function normalizeHandle(string $platform, string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $normalized = LinkedinCampaignRecipient::normalizeProfileUrl($platform, $trimmed);
        if ($normalized !== null && $normalized !== '') {
            return $normalized;
        }

        if (! str_contains($trimmed, '/') && ! str_contains($trimmed, '://')) {
            return strtolower(ltrim($trimmed, '@'));
        }

        return null;
    }

    protected function findExistingDuplicate(
        ?int $teamId,
        ?int $leadId,
        ?int $personId,
        ?int $recipientId,
        string $platform,
        string $activityType,
        string $contentHash,
        ?string $body,
        ?string $messageId = null
    ): ?OutreachActivity {
        $baseQuery = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->where('platform', $platform)
            ->where('activity_type', $activityType)
            ->where(function (Builder $q) use ($leadId, $personId, $recipientId): void {
                if ($recipientId !== null) {
                    $q->orWhere('linkedin_campaign_recipient_id', $recipientId);
                }
                if ($leadId !== null) {
                    $q->orWhere('lead_id', $leadId);
                }
                if ($personId !== null) {
                    $q->orWhere('person_id', $personId);
                }
            });

        $exact = (clone $baseQuery)->where('content_hash', $contentHash)->first();
        if ($exact) {
            return $exact;
        }

        // Distinct RFC-5322 Message-IDs are distinct emails; never collapse them via fuzzy body prefix matching.
        if ($messageId !== null && $messageId !== '') {
            return null;
        }

        if ($body !== null && mb_strlen($body, 'UTF-8') >= 20) {
            $normNew = LinkedinOutreachMessage::normalizeForHash($body);
            if (mb_strlen($normNew, 'UTF-8') >= 16) {
                $recentCandidates = (clone $baseQuery)
                    ->whereNotNull('body')
                    ->orderByDesc('occurred_at')
                    ->limit(25)
                    ->get();

                foreach ($recentCandidates as $candidate) {
                    $normOld = LinkedinOutreachMessage::normalizeForHash((string) $candidate->body);
                    if ($normOld === '' || mb_strlen($normOld, 'UTF-8') < 16) {
                        continue;
                    }
                    if (str_starts_with($normNew, $normOld) || str_starts_with($normOld, $normNew)) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Upgrade an existing snippet row in-place if the incoming payload has richer text or higher timestamp precision.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function maybeUpgradeExisting(
        OutreachActivity $existing,
        ?string $body,
        string $source,
        Carbon $occurredAt,
        ?string $senderName,
        ?string $threadUrl,
        array $metadata
    ): bool {
        $updates = [];

        if ($body !== null && mb_strlen($body, 'UTF-8') > mb_strlen((string) $existing->body, 'UTF-8')) {
            $updates['body'] = $body;
            $hasEmailMessageId = $existing->platform === OutreachActivity::PLATFORM_EMAIL
                && trim((string) ($existing->metadata['message_id'] ?? $metadata['message_id'] ?? '')) !== '';
            if (! $hasEmailMessageId) {
                $updates['content_hash'] = OutreachActivity::computeContentHash($existing->activity_type, $body);
            }
            if ($source === OutreachActivity::SOURCE_THREAD_SCRAPE) {
                $updates['source'] = $source;
            }
        }

        $oldPrecision = $this->precisionRank($existing->metadata['timestamp_precision'] ?? null);
        $newPrecision = $this->precisionRank($metadata['timestamp_precision'] ?? null);
        $wasIngestedAsNow = $existing->created_at !== null
            && $existing->occurred_at !== null
            && abs($existing->created_at->diffInSeconds($existing->occurred_at)) <= 300
            && $occurredAt->lt($existing->occurred_at->copy()->subMinutes(5));

        if ($newPrecision > $oldPrecision || ($wasIngestedAsNow && $newPrecision >= 2)) {
            $preserveHistoricalParsed = $oldPrecision >= 2
                && ! $wasIngestedAsNow
                && $existing->occurred_at !== null
                && abs($existing->occurred_at->diffInSeconds($occurredAt)) > 86400;

            if (! $preserveHistoricalParsed) {
                $updates['occurred_at'] = $occurredAt;
            }
        }

        if ($senderName && ! $existing->sender_name) {
            $updates['sender_name'] = $senderName;
        }

        if ($threadUrl && ! $existing->thread_url) {
            $updates['thread_url'] = $threadUrl;
        }

        if (! empty($metadata)) {
            $existingMeta = is_array($existing->metadata) ? $existing->metadata : [];
            $merged = array_merge($existingMeta, $metadata);
            if ($oldPrecision > $newPrecision) {
                if (isset($existingMeta['timestamp_precision'])) {
                    $merged['timestamp_precision'] = $existingMeta['timestamp_precision'];
                }
                if (isset($existingMeta['raw_timestamp'])) {
                    $merged['raw_timestamp'] = $existingMeta['raw_timestamp'];
                }
            }
            if ($merged !== $existingMeta) {
                $updates['metadata'] = $merged;
            }
        }

        if (empty($updates)) {
            return false;
        }

        $existing->update($updates);

        if (isset($updates['occurred_at'])) {
            Activity::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('recordable_type', $existing->getMorphClass())
                ->where('recordable_id', $existing->id)
                ->update([
                    'created_at' => $occurredAt,
                    'updated_at' => $occurredAt,
                ]);
        }

        return true;
    }

    protected function attachTimelineActivity(
        OutreachActivity $outreachActivity,
        Lead|Person $target,
        ?Lead $lead,
        ?Person $person,
        ?LinkedinCampaign $campaign,
        string $actor,
        Carbon $occurredAt,
        ?int $teamId
    ): void {
        if ($actor === OutreachActivity::ACTOR_LEAD) {
            $causeModel = $person ?? $lead ?? $target;
            $causeableType = $causeModel->getMorphClass();
            $causeableId = $causeModel->id;
        } else {
            $causeableType = auth()->user()
                ? auth()->user()->getMorphClass()
                : (config('auth.providers.users.model')
                    ?? (class_exists('VentureDrake\LaravelCrm\Tests\Stubs\User')
                        ? 'VentureDrake\LaravelCrm\Tests\Stubs\User'
                        : 'App\Models\User'));
            $causeableId = auth()->id() ?: ($campaign?->user_owner_id ?: ($target->user_owner_id ?? 1));
        }

        $activity = new Activity([
            'causeable_type' => $causeableType,
            'causeable_id' => $causeableId,
            'timelineable_type' => $target->getMorphClass(),
            'timelineable_id' => $target->id,
            'recordable_type' => $outreachActivity->getMorphClass(),
            'recordable_id' => $outreachActivity->id,
            'team_id' => $teamId,
        ]);
        $activity->created_at = $occurredAt;
        $activity->updated_at = $occurredAt;
        $activity->save();
    }

    protected function recordLegacyMessageIfUnseen(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        string $direction,
        string $source,
        string $body,
        int $step,
        Carbon $occurredAt
    ): void {
        $cleaned = LinkedinOutreachMessage::stripSenderPrefix($body);
        if ($cleaned === '') {
            return;
        }

        $contentHash = LinkedinOutreachMessage::computeContentHash($cleaned);

        $existing = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', $direction)
            ->where('content_hash', $contentHash)
            ->first();

        if ($existing) {
            $wasIngestedAsNow = $existing->created_at !== null
                && $existing->occurred_at !== null
                && abs($existing->created_at->diffInSeconds($existing->occurred_at)) <= 300
                && $occurredAt->lt($existing->occurred_at->copy()->subMinutes(5));

            if ($wasIngestedAsNow) {
                $existing->update(['occurred_at' => $occurredAt]);
            }

            return;
        }

        LinkedinOutreachMessage::create([
            'team_id' => $recipient->team_id ?? $campaign->team_id,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_campaign_recipient_id' => $recipient->id,
            'platform' => $campaign->effectivePlatform(),
            'account_key' => $campaign->effectiveAccountKey(),
            'direction' => $direction,
            'step' => $step,
            'source' => $source,
            'body_snippet' => mb_substr($cleaned, 0, 2000, 'UTF-8'),
            'content_hash' => $contentHash,
            'occurred_at' => $occurredAt,
        ]);
    }

    protected function inferDirection(string $activityType, string $actor): ?string
    {
        return match ($activityType) {
            OutreachActivity::TYPE_MESSAGE_SENT,
            OutreachActivity::TYPE_CONNECTION_SENT,
            OutreachActivity::TYPE_FOLLOW,
            OutreachActivity::TYPE_LIKE,
            OutreachActivity::TYPE_COMMENT => OutreachActivity::DIRECTION_OUTBOUND,
            OutreachActivity::TYPE_MESSAGE_RECEIVED,
            OutreachActivity::TYPE_CONNECTION_ACCEPTED => OutreachActivity::DIRECTION_INBOUND,
            default => $actor === OutreachActivity::ACTOR_LEAD
                ? OutreachActivity::DIRECTION_INBOUND
                : OutreachActivity::DIRECTION_OUTBOUND,
        };
    }

    protected function socialColumnForPlatform(string $platform): string
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'instagram',
            LinkedinCampaign::PLATFORM_FACEBOOK => 'facebook',
            LinkedinCampaign::PLATFORM_X => 'x_handle',
            LinkedinCampaign::PLATFORM_SKOOL => 'skool',
            default => 'linkedin',
        };
    }

    protected function precisionRank(?string $precision): int
    {
        return match (strtolower((string) $precision)) {
            'exact' => 3,
            'parsed' => 2,
            'estimated' => 1,
            default => 0,
        };
    }

    protected function parseTimestamp(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }
        if (is_string($value) && trim($value) !== '') {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Correct misattributed outbound thread messages when sender_name or sender_handle
     * unambiguously identifies the prospect rather than the campaign/CRM owner.
     *
     * @param  array<int, mixed>  $messages
     * @return array<int, mixed>
     */
    public function normalizeThreadMessageDirections(
        array $messages,
        ?LinkedinCampaign $campaign = null,
        ?LinkedinCampaignRecipient $recipient = null,
        ?Person $person = null,
        ?Lead $lead = null,
        ?string $normalizedHandle = null
    ): array {
        if (empty($messages)) {
            return $messages;
        }

        if (! $lead && $recipient?->lead_id) {
            $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->lead_id);
        }
        if (! $person && $lead?->person_id) {
            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id);
        }
        if (! $person && $recipient?->person_id) {
            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->person_id);
        }

        $prospectName = trim((string) ($person?->name ?? ''));
        $prospectHandle = $normalizedHandle ?: $recipient?->resolvedNormalizedHandle();
        $ownerName = trim((string) ($campaign?->ownerUser?->name ?? $lead?->ownerUser?->name ?? auth()->user()?->name ?? ''));
        $platform = $campaign?->effectivePlatform() ?? $recipient?->platform ?? LinkedinCampaign::PLATFORM_LINKEDIN;

        $outreachService = null;
        $resolveOutreachService = static function () use (&$outreachService): LinkedinOutreachService {
            return $outreachService ??= app(LinkedinOutreachService::class);
        };

        foreach ($messages as $idx => $msg) {
            if (! is_array($msg)) {
                continue;
            }

            $direction = strtolower(trim((string) ($msg['direction'] ?? 'outbound')));
            if ($direction === OutreachActivity::DIRECTION_INBOUND) {
                continue;
            }

            $senderName = trim((string) ($msg['sender_name'] ?? ''));
            $senderHandle = ! empty($msg['sender_handle'])
                ? $this->normalizeHandle($platform, (string) $msg['sender_handle'])
                : null;

            $matchesOwner = $ownerName !== '' && $senderName !== '' && $this->personNamesMatch($senderName, $ownerName);
            if ($matchesOwner) {
                continue;
            }

            $matchesProspectName = $prospectName !== '' && $senderName !== '' && $this->personNamesMatch($senderName, $prospectName);
            $matchesProspectHandle = $prospectHandle !== null && $prospectHandle !== '' && $senderHandle === $prospectHandle;

            if ($matchesProspectName || $matchesProspectHandle) {
                $msg['direction'] = OutreachActivity::DIRECTION_INBOUND;
                $messages[$idx] = $msg;
            }
        }

        return $messages;
    }

    protected function personNamesMatch(string $a, string $b): bool
    {
        $tokenize = static function (string $raw): array {
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $raw) ?: $raw;
            $cleaned = preg_replace('/\([^)]{1,24}\)/', ' ', mb_strtolower($ascii, 'UTF-8')) ?? $ascii;
            $cleaned = preg_replace('/[^a-z0-9\s-]/', ' ', $cleaned) ?? $cleaned;
            $parts = preg_split('/\s+/', trim($cleaned)) ?: [];

            return array_values(array_filter($parts, static fn (string $t): bool => $t !== ''));
        };

        $tokensA = $tokenize($a);
        $tokensB = $tokenize($b);

        if (count($tokensA) < 2 || count($tokensB) < 2) {
            return $tokensA !== [] && $tokensA === $tokensB;
        }

        if ($tokensA[0] === $tokensB[0] && end($tokensA) === end($tokensB)) {
            return true;
        }

        $overlap = count(array_intersect($tokensA, $tokensB));

        return $overlap >= min(count($tokensA), count($tokensB));
    }
}
