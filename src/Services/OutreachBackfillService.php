<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachBackfillService
{
    public const LEASE_TIMEOUT_MINUTES = 15;

    public const MAX_ATTEMPTS = 5;

    /**
     * Atomically reclaim expired in_progress leases (>15 min) and claim the highest-priority
     * pending/stale cursors for the requested platform & account_key.
     *
     * @return Collection<int, OutreachBackfillCursor>
     */
    public function claimNext(
        ?int $teamId,
        string $platform = LinkedinCampaign::PLATFORM_LINKEDIN,
        ?string $accountKey = 'default',
        int $limit = 5,
        ?Carbon $now = null
    ): Collection {
        $now = $now ? $now->copy() : now();
        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $accountKey = $accountKey !== null && trim($accountKey) !== '' ? trim($accountKey) : 'default';
        $limit = max(1, min(50, $limit));
        $staleCutoff = $now->copy()->subMinutes(self::LEASE_TIMEOUT_MINUTES);

        // Reclaim stale in_progress leases before opening the claim transaction so
        // gap locks on in_progress rows cannot deadlock against pending/stale claims.
        $this->baseQuery($teamId, $platform, $accountKey)
            ->where('status', OutreachBackfillCursor::STATUS_IN_PROGRESS)
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<=', $staleCutoff)
            ->update([
                'status' => OutreachBackfillCursor::STATUS_PENDING,
                'claimed_at' => null,
            ]);

        return DB::transaction(function () use ($teamId, $platform, $accountKey, $limit, $now): Collection {
            $candidatesQuery = $this->baseQuery($teamId, $platform, $accountKey)
                ->whereIn('status', [
                    OutreachBackfillCursor::STATUS_PENDING,
                    OutreachBackfillCursor::STATUS_STALE,
                ])
                ->where(function (Builder $q) use ($now): void {
                    $q->whereNull('next_retry_at')
                        ->orWhere('next_retry_at', '<=', $now);
                })
                ->orderByDesc('priority')
                ->orderByRaw('CASE WHEN attempts = 0 THEN 0 ELSE 1 END ASC')
                ->orderByRaw('CASE WHEN last_backfilled_at IS NULL THEN 0 ELSE 1 END ASC')
                ->orderBy('last_backfilled_at')
                ->orderBy('id')
                ->limit($limit);

            if (DB::connection()->getDriverName() === 'sqlite') {
                $candidatesQuery->lockForUpdate();
            } else {
                $candidatesQuery->lock('for update skip locked');
            }

            $candidates = $candidatesQuery->get();

            if ($candidates->isEmpty()) {
                return collect();
            }

            $ids = $candidates->pluck('id')->all();

            OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
                ->whereIn('id', $ids)
                ->update([
                    'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
                    'claimed_at' => $now,
                ]);

            return OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with(['lead.person', 'person', 'recipient'])
                ->whereIn('id', $ids)
                ->orderByDesc('priority')
                ->orderByRaw('CASE WHEN attempts = 0 THEN 0 ELSE 1 END ASC')
                ->orderBy('id')
                ->get();
        }, 3);
    }

    /**
     * Seed backfill cursors for existing Recipients and Leads with social handles,
     * auto-scoring priority by pipeline stage, active deal, and replied/contacted status.
     *
     * @return array{seeded: int, updated: int, skipped: int}
     */
    public function seed(
        ?int $teamId,
        string $platform = LinkedinCampaign::PLATFORM_LINKEDIN,
        ?string $accountKey = 'default'
    ): array {
        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $accountKey = $accountKey !== null && trim($accountKey) !== '' ? trim($accountKey) : 'default';
        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey);
        $isWildcardAccount = $expandedAccountKeys === null;
        $fallbackStorageAccountKey = $this->resolveConcreteAccountKey($accountKey);

        $seeded = 0;
        $updated = 0;
        $skipped = 0;

        $dealLeadIds = Deal::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereNotNull('lead_id')
            ->pluck('lead_id')
            ->flip()
            ->all();

        $dealPersonIds = Deal::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereNotNull('person_id')
            ->pluck('person_id')
            ->flip()
            ->all();

        // 1. Seed from campaign recipients on this platform
        $recipients = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with(['lead.pipelineStage', 'campaign'])
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->where('platform', $platform)
            ->get();

        $matchingAccountLeadIds = [];
        $matchingAccountHandles = [];
        $foreignAccountLeadIds = [];
        $foreignAccountHandles = [];

        foreach ($recipients as $recipient) {
            $rawProfileUrl = trim((string) ($recipient->resolvedProfileUrl() ?? ''));
            $handle = $recipient->resolvedNormalizedHandle();
            if (
                $handle === null
                || $handle === ''
                || preg_match('/^(?:name|thread):/i', $handle) === 1
                || preg_match('/^(?:name|thread):/i', $rawProfileUrl) === 1
            ) {
                $skipped++;

                continue;
            }

            if ($this->shouldSkipSeeding($recipient->lead, $recipient, $dealLeadIds, $dealPersonIds)) {
                $skipped++;

                continue;
            }

            $recipientAccountKey = $recipient->campaign?->effectiveAccountKey() ?: $fallbackStorageAccountKey;
            if (! $isWildcardAccount && ! in_array($recipientAccountKey, $expandedAccountKeys, true)) {
                if ($recipient->lead_id) {
                    $foreignAccountLeadIds[$recipient->lead_id] = true;
                }
                $foreignAccountHandles[$handle] = true;

                continue;
            }

            if ($recipient->lead_id) {
                $matchingAccountLeadIds[$recipient->lead_id] = true;
            }
            $matchingAccountHandles[$handle] = true;

            $priority = $this->scorePriority($recipient->lead, $recipient, $dealLeadIds, $dealPersonIds);

            $result = $this->upsertSeedCursor([
                'team_id' => $teamId,
                'lead_id' => $recipient->lead_id,
                'person_id' => $recipient->person_id ?? $recipient->lead?->person_id,
                'linkedin_campaign_recipient_id' => $recipient->id,
                'platform' => $platform,
                'account_key' => $recipientAccountKey,
                'normalized_handle' => $handle,
                'priority' => $priority,
            ]);

            if ($result === 'created') {
                $seeded++;
            } elseif ($result === 'updated') {
                $updated++;
            } else {
                $skipped++;
            }
        }

        // 2. Seed from Leads with a handle for this platform (excluding leads enrolled in other account_key campaigns)
        $column = $this->socialColumnForPlatform($platform);
        $leads = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with(['pipelineStage', 'person'])
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->get();

        foreach ($leads as $lead) {
            $handle = $this->normalizeHandle($platform, (string) $lead->{$column});
            if ($handle === null || $handle === '') {
                $skipped++;

                continue;
            }

            if ($isWildcardAccount && (isset($matchingAccountLeadIds[$lead->id]) || isset($matchingAccountHandles[$handle]))) {
                $skipped++;

                continue;
            }

            if (
                (isset($foreignAccountLeadIds[$lead->id]) && ! isset($matchingAccountLeadIds[$lead->id]))
                || (isset($foreignAccountHandles[$handle]) && ! isset($matchingAccountHandles[$handle]))
            ) {
                $skipped++;

                continue;
            }

            if ($this->shouldSkipSeeding($lead, null, $dealLeadIds, $dealPersonIds)) {
                $skipped++;

                continue;
            }

            $priority = $this->scorePriority($lead, null, $dealLeadIds, $dealPersonIds);

            $result = $this->upsertSeedCursor([
                'team_id' => $teamId,
                'lead_id' => $lead->id,
                'person_id' => $lead->person_id,
                'linkedin_campaign_recipient_id' => null,
                'platform' => $platform,
                'account_key' => $fallbackStorageAccountKey,
                'normalized_handle' => $handle,
                'priority' => $priority,
            ]);

            if ($result === 'created') {
                $seeded++;
            } elseif ($result === 'updated') {
                $updated++;
            } else {
                $skipped++;
            }
        }

        return [
            'seeded' => $seeded,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    /**
     * Record a backfill failure with exponential backoff.
     */
    public function recordFailure(
        OutreachBackfillCursor $cursor,
        string $error,
        ?int $backoffMinutes = null,
        ?Carbon $now = null
    ): OutreachBackfillCursor {
        $now = $now ? $now->copy() : now();
        $attempts = ((int) $cursor->attempts) + 1;
        $computedBackoff = $backoffMinutes !== null
            ? max(1, $backoffMinutes)
            : min(1440, (int) (5 * (2 ** max(0, $attempts - 1))));

        $cursor->update([
            'attempts' => $attempts,
            'last_error' => mb_substr(trim($error), 0, 2000, 'UTF-8'),
            'claimed_at' => null,
            'next_retry_at' => $attempts >= self::MAX_ATTEMPTS ? null : $now->copy()->addMinutes($computedBackoff),
            'status' => $attempts >= self::MAX_ATTEMPTS
                ? OutreachBackfillCursor::STATUS_FAILED
                : OutreachBackfillCursor::STATUS_PENDING,
        ]);

        return $cursor->refresh();
    }

    /**
     * Update a cursor after a backfill transcript sync completes.
     */
    public function markSynced(
        ?int $teamId,
        string $platform,
        string $accountKey,
        ?string $normalizedHandle,
        ?int $cursorId,
        ?Carbon $earliestOccurredAt,
        ?Carbon $latestOccurredAt,
        int $messagesCreatedCount,
        bool $reachedThreadStart,
        array $context = []
    ): ?OutreachBackfillCursor {
        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $lookupAccountKey = trim($accountKey) ?: 'default';
        $storageAccountKey = $this->resolveConcreteAccountKey($lookupAccountKey);

        $cursor = null;
        if ($cursorId !== null) {
            $cursor = OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
                ->where('id', $cursorId)
                ->first();
        }

        if (! $cursor && $normalizedHandle !== null && $normalizedHandle !== '') {
            $cursor = $this->baseQuery($teamId, $platform, $lookupAccountKey)
                ->where('normalized_handle', $normalizedHandle)
                ->first();
        }

        $candidateThreadUrl = ! empty($context['thread_url']) ? trim((string) $context['thread_url']) : null;
        if ($candidateThreadUrl !== null && ! OutreachBackfillCursor::isValidThreadUrl($platform, $candidateThreadUrl)) {
            $candidateThreadUrl = null;
        }
        if ($candidateThreadUrl !== null && $normalizedHandle !== null && $normalizedHandle !== '') {
            $collides = $this->baseQuery($teamId, $platform, $lookupAccountKey)
                ->where('thread_url', $candidateThreadUrl)
                ->where('normalized_handle', '!=', $normalizedHandle)
                ->exists();
            if ($collides) {
                $candidateThreadUrl = null;
            }
        }

        if (
            ! $cursor
            && $normalizedHandle !== null
            && $normalizedHandle !== ''
            && (
                ! empty($context['lead_id'])
                || ! empty($context['person_id'])
                || ! empty($context['recipient_id'])
                || $messagesCreatedCount > 0
            )
        ) {
            $cursor = OutreachBackfillCursor::create([
                'team_id' => $teamId,
                'lead_id' => $context['lead_id'] ?? null,
                'person_id' => $context['person_id'] ?? null,
                'linkedin_campaign_recipient_id' => $context['recipient_id'] ?? null,
                'platform' => $platform,
                'account_key' => $storageAccountKey,
                'normalized_handle' => $normalizedHandle,
                'thread_url' => $candidateThreadUrl,
                'priority' => OutreachBackfillCursor::PRIORITY_INBOX_DISCOVERED,
                'status' => OutreachBackfillCursor::STATUS_PENDING,
            ]);
        }

        if (! $cursor) {
            return null;
        }

        $oldest = $cursor->oldest_synced_at;
        if ($earliestOccurredAt !== null && ($oldest === null || $earliestOccurredAt->lt($oldest))) {
            $oldest = $earliestOccurredAt;
        }

        $newest = $cursor->newest_synced_at;
        if ($latestOccurredAt !== null && ($newest === null || $latestOccurredAt->gt($newest))) {
            $newest = $latestOccurredAt;
        }

        $updates = [
            'oldest_synced_at' => $oldest,
            'newest_synced_at' => $newest,
            'messages_synced_count' => (int) $cursor->messages_synced_count + max(0, $messagesCreatedCount),
            'status' => $reachedThreadStart
                ? OutreachBackfillCursor::STATUS_COMPLETE
                : OutreachBackfillCursor::STATUS_PENDING,
            'claimed_at' => null,
            'next_retry_at' => null,
            'last_error' => null,
            'last_backfilled_at' => now(),
        ];

        if (! $cursor->lead_id && ! empty($context['lead_id'])) {
            $updates['lead_id'] = (int) $context['lead_id'];
        }
        if (! $cursor->person_id && ! empty($context['person_id'])) {
            $updates['person_id'] = (int) $context['person_id'];
        }
        if (! $cursor->linkedin_campaign_recipient_id && ! empty($context['recipient_id'])) {
            $updates['linkedin_campaign_recipient_id'] = (int) $context['recipient_id'];
        }
        if ($candidateThreadUrl !== null) {
            $updates['thread_url'] = $candidateThreadUrl;
        } elseif ($cursor->thread_url !== null && ! OutreachBackfillCursor::isValidThreadUrl($platform, $cursor->thread_url)) {
            $updates['thread_url'] = null;
        }

        $cursor->update($updates);

        return $cursor->refresh();
    }

    /**
     * Flip an already-complete cursor to stale (priority 70) when inbox scan sees a newer message,
     * and optionally prioritize pending/missing cursors on new active outbound activity so hidden replies get scraped.
     *
     * @param  array{lead_id?: int|null, person_id?: int|null, recipient_id?: int|null}  $context
     */
    public function markStaleIfNewer(
        ?int $teamId,
        string $platform,
        string $accountKey,
        ?string $normalizedHandle,
        ?Carbon $messageOccurredAt = null,
        bool $prioritizePending = false,
        array $context = []
    ): bool {
        if ($normalizedHandle === null || trim($normalizedHandle) === '') {
            return false;
        }

        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $lookupAccountKey = trim($accountKey) ?: 'default';
        $storageAccountKey = $this->resolveConcreteAccountKey($lookupAccountKey);
        $normalizedHandle = $this->normalizeHandle($platform, $normalizedHandle) ?? strtolower(trim($normalizedHandle));

        $cursor = $this->baseQuery($teamId, $platform, $lookupAccountKey)
            ->where('normalized_handle', $normalizedHandle)
            ->first();

        if (! $cursor) {
            if (
                $prioritizePending
                && (! empty($context['lead_id']) || ! empty($context['person_id']) || ! empty($context['recipient_id']))
            ) {
                OutreachBackfillCursor::create([
                    'team_id' => $teamId,
                    'lead_id' => $context['lead_id'] ?? null,
                    'person_id' => $context['person_id'] ?? null,
                    'linkedin_campaign_recipient_id' => $context['recipient_id'] ?? null,
                    'platform' => $platform,
                    'account_key' => $storageAccountKey,
                    'normalized_handle' => $normalizedHandle,
                    'priority' => OutreachBackfillCursor::PRIORITY_STALE_INBOX,
                    'status' => OutreachBackfillCursor::STATUS_PENDING,
                ]);

                return true;
            }

            return false;
        }

        if ($cursor->status === OutreachBackfillCursor::STATUS_COMPLETE) {
            if ($messageOccurredAt !== null && $cursor->newest_synced_at !== null && $messageOccurredAt->lte($cursor->newest_synced_at)) {
                return false;
            }

            $cursor->update([
                'status' => OutreachBackfillCursor::STATUS_STALE,
                'priority' => max((int) $cursor->priority, OutreachBackfillCursor::PRIORITY_STALE_INBOX),
                'next_retry_at' => null,
            ]);

            return true;
        }

        if (
            $prioritizePending
            && in_array($cursor->status, [OutreachBackfillCursor::STATUS_PENDING, OutreachBackfillCursor::STATUS_STALE], true)
            && ((int) $cursor->priority < OutreachBackfillCursor::PRIORITY_STALE_INBOX || $cursor->next_retry_at !== null)
        ) {
            $cursor->update([
                'priority' => max((int) $cursor->priority, OutreachBackfillCursor::PRIORITY_STALE_INBOX),
                'next_retry_at' => null,
            ]);

            return true;
        }

        return false;
    }

    /**
     * Create or bump a Lead's backfill cursor to manual_request priority (100) and pending status.
     */
    public function requestManualDeepSync(Lead $lead, ?string $platform = null, string $accountKey = 'default'): ?OutreachBackfillCursor
    {
        $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with('campaign')
            ->where('lead_id', $lead->id)
            ->when($platform !== null, fn (Builder $q) => $q->where('platform', strtolower($platform)))
            ->orderByDesc('updated_at')
            ->first();

        $teamId = config('laravel-crm.teams', false)
            ? ($recipient?->team_id ?? $recipient?->campaign?->team_id ?? ($lead->team_id !== null ? (int) $lead->team_id : null))
            : null;

        $resolvedPlatform = null;
        $resolvedHandle = null;
        $resolvedAccountKey = trim($accountKey) ?: 'default';

        if ($recipient && $recipient->resolvedNormalizedHandle()) {
            $resolvedPlatform = strtolower((string) ($recipient->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN));
            $resolvedHandle = $recipient->resolvedNormalizedHandle();
            $resolvedAccountKey = $recipient->campaign?->effectiveAccountKey() ?: $resolvedAccountKey;
        } else {
            $platformsToCheck = $platform !== null
                ? [strtolower($platform)]
                : [
                    LinkedinCampaign::PLATFORM_LINKEDIN,
                    LinkedinCampaign::PLATFORM_SKOOL,
                    LinkedinCampaign::PLATFORM_X,
                    LinkedinCampaign::PLATFORM_INSTAGRAM,
                    LinkedinCampaign::PLATFORM_FACEBOOK,
                ];

            foreach ($platformsToCheck as $candPlatform) {
                $col = $this->socialColumnForPlatform($candPlatform);
                $raw = trim((string) ($lead->{$col} ?? $lead->person?->{$col} ?? ''));
                if ($raw === '') {
                    continue;
                }
                $norm = $this->normalizeHandle($candPlatform, $raw);
                if ($norm !== null && $norm !== '') {
                    $resolvedPlatform = $candPlatform;
                    $resolvedHandle = $norm;
                    break;
                }
            }
        }

        if ($resolvedPlatform === null || $resolvedHandle === null) {
            return null;
        }

        $cursor = $this->baseQuery($teamId, $resolvedPlatform, $resolvedAccountKey)
            ->where('normalized_handle', $resolvedHandle)
            ->first();

        if ($cursor) {
            $cursor->update([
                'lead_id' => $cursor->lead_id ?: $lead->id,
                'person_id' => $cursor->person_id ?: $lead->person_id,
                'linkedin_campaign_recipient_id' => $cursor->linkedin_campaign_recipient_id ?: $recipient?->id,
                'priority' => OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST,
                'status' => OutreachBackfillCursor::STATUS_PENDING,
                'claimed_at' => null,
                'next_retry_at' => null,
                'last_error' => null,
            ]);

            return $cursor->refresh();
        }

        return OutreachBackfillCursor::create([
            'team_id' => $teamId,
            'lead_id' => $lead->id,
            'person_id' => $lead->person_id,
            'linkedin_campaign_recipient_id' => $recipient?->id,
            'platform' => $resolvedPlatform,
            'account_key' => $resolvedAccountKey,
            'normalized_handle' => $resolvedHandle,
            'priority' => OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST,
            'status' => OutreachBackfillCursor::STATUS_PENDING,
        ]);
    }

    /**
     * Promote an existing pending/stale backfill cursor's priority when a recipient
     * reaches a higher-value milestone (connected, DM sent, or replied).
     */
    public function promotePriorityForRecipient(
        LinkedinCampaignRecipient $recipient,
        ?LinkedinCampaign $campaign,
        int $minPriority
    ): void {
        $handle = $recipient->resolvedNormalizedHandle();
        if ($handle === null || $handle === '') {
            return;
        }

        $platform = strtolower((string) ($recipient->platform ?: $campaign?->effectivePlatform() ?: LinkedinCampaign::PLATFORM_LINKEDIN));
        $accountKey = $campaign?->effectiveAccountKey() ?: 'default';
        $teamId = config('laravel-crm.teams', false)
            ? ($recipient->team_id ?? $campaign?->team_id)
            : null;

        $cursor = $this->baseQuery($teamId, $platform, $accountKey)
            ->where('normalized_handle', $handle)
            ->first();

        if (! $cursor) {
            return;
        }

        $updates = [];
        if ((int) $cursor->priority < $minPriority) {
            $updates['priority'] = $minPriority;
        }
        if (! $cursor->linkedin_campaign_recipient_id) {
            $updates['linkedin_campaign_recipient_id'] = $recipient->id;
        }
        if (! $cursor->lead_id && $recipient->lead_id) {
            $updates['lead_id'] = $recipient->lead_id;
        }
        if (! $cursor->person_id && $recipient->person_id) {
            $updates['person_id'] = $recipient->person_id;
        }

        if (! empty($updates)) {
            $cursor->update($updates);
        }
    }

    /**
     * Prune unstarted backfill cursors when a lead becomes fallen_off or disqualified
     * without ever having connected, received a DM, or replied.
     */
    public function pruneUnstartedForInactiveLead(Lead $lead): int
    {
        if (! in_array(strtolower(trim((string) $lead->relay_status)), ['fallen_off', 'disqualified'], true)) {
            return 0;
        }

        $hasConversation = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('lead_id', $lead->id)
            ->where(function (Builder $q): void {
                $q->whereNotNull('connected_at')
                    ->orWhereNotNull('last_dm_sent_at')
                    ->orWhereNotNull('replied_at')
                    ->orWhereIn('status', [
                        LinkedinCampaignRecipient::STATUS_CONNECTED,
                        LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                        LinkedinCampaignRecipient::STATUS_COMPLETED,
                        LinkedinCampaignRecipient::STATUS_REPLIED,
                    ]);
            })
            ->exists();

        if ($hasConversation) {
            return 0;
        }

        return OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('lead_id', $lead->id)
            ->where('status', OutreachBackfillCursor::STATUS_PENDING)
            ->whereNull('last_backfilled_at')
            ->where('messages_synced_count', 0)
            ->where('priority', '<', OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST)
            ->delete();
    }

    /**
     * Skip seeding dead/un-connected fallen_off, disqualified, or permanently un-messageable
     * records that have no prior connection, DM, reply, or active deal/call milestone.
     *
     * @param  array<int, int>  $dealLeadIds
     * @param  array<int, int>  $dealPersonIds
     */
    protected function shouldSkipSeeding(
        ?Lead $lead,
        ?LinkedinCampaignRecipient $recipient,
        array $dealLeadIds,
        array $dealPersonIds
    ): bool {
        if ($lead !== null) {
            if (
                $lead->converted_at !== null
                || isset($dealLeadIds[$lead->id])
                || ($lead->person_id && isset($dealPersonIds[$lead->person_id]))
            ) {
                return false;
            }

            $stageName = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
            if (
                $stageName !== ''
                && (
                    str_contains($stageName, 'call')
                    || str_contains($stageName, 'meeting')
                    || str_contains($stageName, 'booked')
                    || str_contains($stageName, 'demo')
                    || str_contains($stageName, 'proposal')
                    || str_contains($stageName, 'negotiation')
                    || str_contains($stageName, 'deal')
                    || str_contains($stageName, 'won')
                    || str_contains($stageName, 'replied')
                    || str_contains($stageName, 'engaged')
                    || str_contains($stageName, 'interested')
                )
            ) {
                return false;
            }
        }

        if (
            $recipient && (
                $recipient->connected_at !== null
                || $recipient->last_dm_sent_at !== null
                || $recipient->replied_at !== null
                || in_array($recipient->status, [
                    LinkedinCampaignRecipient::STATUS_CONNECTED,
                    LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                    LinkedinCampaignRecipient::STATUS_COMPLETED,
                    LinkedinCampaignRecipient::STATUS_REPLIED,
                ], true)
            )
        ) {
            return false;
        }

        $relayStatus = strtolower(trim((string) ($lead?->relay_status ?? '')));
        if (in_array($relayStatus, ['fallen_off', 'disqualified'], true)) {
            return true;
        }

        if (
            $recipient
            && $recipient->status === LinkedinCampaignRecipient::STATUS_SKIPPED
            && in_array((string) $recipient->last_error_code, [
                'fallen_off',
                'profile_unavailable',
                'cannot_message',
                'email_required',
            ], true)
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<int, int>  $dealLeadIds
     * @param  array<int, int>  $dealPersonIds
     */
    protected function scorePriority(
        ?Lead $lead,
        ?LinkedinCampaignRecipient $recipient,
        array $dealLeadIds,
        array $dealPersonIds
    ): int {
        if ($lead !== null) {
            if (
                $lead->converted_at !== null
                || isset($dealLeadIds[$lead->id])
                || ($lead->person_id && isset($dealPersonIds[$lead->person_id]))
            ) {
                return OutreachBackfillCursor::PRIORITY_CALL_SCHEDULED_OR_DEAL;
            }

            $stageName = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
            if (
                $stageName !== ''
                && (
                    str_contains($stageName, 'call')
                    || str_contains($stageName, 'meeting')
                    || str_contains($stageName, 'booked')
                    || str_contains($stageName, 'demo')
                    || str_contains($stageName, 'proposal')
                    || str_contains($stageName, 'negotiation')
                    || str_contains($stageName, 'deal')
                    || str_contains($stageName, 'won')
                )
            ) {
                return OutreachBackfillCursor::PRIORITY_CALL_SCHEDULED_OR_DEAL;
            }
        }

        if ($recipient && $recipient->status === LinkedinCampaignRecipient::STATUS_REPLIED) {
            return OutreachBackfillCursor::PRIORITY_REPLIED;
        }

        if ($lead !== null) {
            $stageName = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
            if (
                $lead->relay_status === 'engaged'
                || str_contains($stageName, 'replied')
                || str_contains($stageName, 'engaged')
                || str_contains($stageName, 'interested')
            ) {
                return OutreachBackfillCursor::PRIORITY_REPLIED;
            }
        }

        $isNonLinkedinConnectOnly = $recipient
            && $recipient->platform !== LinkedinCampaign::PLATFORM_LINKEDIN
            && ($recipient->connect_sent_at !== null || $recipient->status === LinkedinCampaignRecipient::STATUS_CONNECT_SENT);

        if (
            $recipient && (
                $recipient->last_dm_sent_at !== null
                || $recipient->connected_at !== null
                || $recipient->replied_at !== null
                || $isNonLinkedinConnectOnly
                || in_array($recipient->status, [
                    LinkedinCampaignRecipient::STATUS_CONNECTED,
                    LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                    LinkedinCampaignRecipient::STATUS_COMPLETED,
                ], true)
            )
        ) {
            return OutreachBackfillCursor::PRIORITY_CONTACTED;
        }

        if ($lead !== null) {
            $stageName = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
            if (
                str_contains($stageName, 'contacted')
                || str_contains($stageName, 'connected')
                || str_contains($stageName, 'dm sent')
            ) {
                return OutreachBackfillCursor::PRIORITY_CONTACTED;
            }
        }

        return OutreachBackfillCursor::PRIORITY_INBOX_DISCOVERED;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return 'created'|'updated'|'skipped'
     */
    protected function upsertSeedCursor(array $data): string
    {
        $existing = $this->baseQuery($data['team_id'], $data['platform'], $data['account_key'])
            ->where('normalized_handle', $data['normalized_handle'])
            ->first();

        if (! $existing) {
            OutreachBackfillCursor::create([
                'team_id' => $data['team_id'],
                'lead_id' => $data['lead_id'],
                'person_id' => $data['person_id'],
                'linkedin_campaign_recipient_id' => $data['linkedin_campaign_recipient_id'],
                'platform' => $data['platform'],
                'account_key' => $data['account_key'],
                'normalized_handle' => $data['normalized_handle'],
                'priority' => $data['priority'],
                'status' => OutreachBackfillCursor::STATUS_PENDING,
            ]);

            return 'created';
        }

        $updates = [];
        if ((int) $data['priority'] > (int) $existing->priority) {
            $updates['priority'] = (int) $data['priority'];
        }
        if (! $existing->lead_id && $data['lead_id']) {
            $updates['lead_id'] = $data['lead_id'];
        }
        if (! $existing->person_id && $data['person_id']) {
            $updates['person_id'] = $data['person_id'];
        }
        if (! $existing->linkedin_campaign_recipient_id && $data['linkedin_campaign_recipient_id']) {
            $updates['linkedin_campaign_recipient_id'] = $data['linkedin_campaign_recipient_id'];
        }

        if (empty($updates)) {
            return 'skipped';
        }

        $existing->update($updates);

        return 'updated';
    }

    /**
     * @return Builder<OutreachBackfillCursor>
     */
    protected function baseQuery(?int $teamId, string $platform, ?string $accountKey): Builder
    {
        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey);

        return OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->where('platform', $platform)
            ->when($expandedAccountKeys !== null, fn (Builder $q) => $q->whereIn('account_key', $expandedAccountKeys));
    }

    protected function resolveConcreteAccountKey(?string $accountKey): string
    {
        $trimmed = trim((string) $accountKey);
        if ($trimmed === '' || LinkedinOutreachService::expandAccountKeyFilter($trimmed) === null) {
            return 'default';
        }

        return $trimmed;
    }

    protected function normalizeHandle(string $platform, string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/^(?:name|thread):/i', $trimmed) === 1) {
            return null;
        }

        $normalized = LinkedinCampaignRecipient::normalizeProfileUrl($platform, $trimmed);
        if ($normalized !== null && $normalized !== '' && preg_match('/^(?:name|thread):/i', $normalized) !== 1) {
            return $normalized;
        }

        if (! str_contains($trimmed, '/') && ! str_contains($trimmed, '://')) {
            return strtolower(ltrim($trimmed, '@'));
        }

        return null;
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
}
