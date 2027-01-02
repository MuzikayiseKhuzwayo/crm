<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;
use VentureDrake\LaravelCrm\Jobs\ProcessInboundOutreachReplyJob;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityCampaignEnrollmentService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService;

class LinkedinOutreachService
{
    public const MAX_TRANSIENT_ATTEMPTS = 3;

    public const SUPPORTED_ACTIONS = [
        'connect',
        'follow',
        'like_posts',
        'comment',
        'dm',
    ];

    public const ENGAGEMENT_ACTIONS = [
        'follow',
        'like_posts',
        'comment',
    ];

    public const STOP_OUTREACH_STAGE_KEYWORDS = [
        'replied',
        'nurture',
        'meeting booked',
        'call scheduled',
        'proposal',
        'qualified',
        'engaged',
        'won',
        'lost',
        'do not contact',
        'unsubscribed',
        'disqualified',
        'not qualified',
        'not interested',
    ];

    public const SKIP_ERROR_CODES = [
        'operator_skipped',
        'email_required',
        'profile_unavailable',
        'cannot_message',
        'connection_removed',
        'dm_disabled',
        'page_messaging_disabled',
        'privacy_restricted',
        'comments_locked',
        'post_unavailable',
    ];

    public const CHANNEL_BLOCK_ERROR_CODES = [
        'cannot_message',
        'connection_removed',
        'dm_disabled',
        'page_messaging_disabled',
        'privacy_restricted',
        'profile_unavailable',
    ];

    public const SALES_NAV_TASK_PREFIX = '[Sales Nav Lookup]';

    public const CIRCUIT_BREAKER_ERROR_CODES = [
        'rate_limited',
        'captcha_detected',
        'account_suspended',
        'auth_expired',
    ];

    protected LinkedinSafetyGovernor $safetyGovernor;

    protected LinkedinMessageRenderer $messageRenderer;

    protected OutreachActivityService $outreachActivityService;

    protected OutreachAssetReadinessService $assetReadinessService;

    public function __construct(
        ?LinkedinSafetyGovernor $safetyGovernor = null,
        ?LinkedinMessageRenderer $messageRenderer = null,
        ?OutreachActivityService $outreachActivityService = null,
        ?OutreachAssetReadinessService $assetReadinessService = null
    ) {
        $this->safetyGovernor = $safetyGovernor ?? new LinkedinSafetyGovernor;
        $this->messageRenderer = $messageRenderer ?? new LinkedinMessageRenderer;
        $this->outreachActivityService = $outreachActivityService ?? new OutreachActivityService;
        $this->assetReadinessService = $assetReadinessService ?? new OutreachAssetReadinessService;
    }

    /**
     * Enroll leads into an outreach campaign, skipping leads without a valid profile URL/handle
     * for the campaign's platform and deduplicating per (team_id, platform, normalized_handle).
     *
     * @param  Collection<int, Lead>  $leads
     * @return array{
     *     enrolled: int,
     *     skipped_no_url: int,
     *     skipped_duplicate: int,
     *     recipients: array<int, LinkedinCampaignRecipient>
     * }
     */
    public function enrollLeads(LinkedinCampaign $campaign, Collection $leads): array
    {
        $platform = $campaign->effectivePlatform();

        $blockingStatuses = array_merge(
            LinkedinCampaignRecipient::ACTIVE_STATUSES,
            [
                LinkedinCampaignRecipient::STATUS_COMPLETED,
                LinkedinCampaignRecipient::STATUS_REPLIED,
            ]
        );

        $existingQuery = $this->teamRecipientsQuery($campaign->team_id)
            ->where('platform', $platform)
            ->whereIn('status', $blockingStatuses);

        $existingRows = $existingQuery->get(['normalized_handle', 'normalized_linkedin_slug']);
        $existingHandles = [];
        foreach ($existingRows as $row) {
            if ($row->normalized_handle) {
                $existingHandles[$row->normalized_handle] = true;
            }
            if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $row->normalized_linkedin_slug) {
                $existingHandles[$row->normalized_linkedin_slug] = true;
            }
        }

        $seenHandles = [];
        $enrolled = 0;
        $skippedNoUrl = 0;
        $skippedDuplicate = 0;
        $skippedBlocked = 0;
        $createdRecipients = [];
        $now = now();

        foreach ($leads as $lead) {
            if (! $lead instanceof Lead) {
                continue;
            }

            if ($lead->isChannelBlocked($platform)) {
                $skippedBlocked++;

                continue;
            }

            $lead->loadMissing('person');
            $profileUrl = $lead->profileUrlForPlatform($platform);

            if (! $profileUrl) {
                $skippedNoUrl++;

                continue;
            }

            $handle = LinkedinCampaignRecipient::normalizeProfileUrl($platform, $profileUrl);

            if (! $handle) {
                $skippedNoUrl++;

                continue;
            }

            if (isset($existingHandles[$handle]) || isset($seenHandles[$handle])) {
                $skippedDuplicate++;

                continue;
            }

            $isBlockedRelay = in_array(strtolower(trim((string) ($lead->relay_status ?? ''))), ['fallen_off', 'disqualified'], true);

            $recipient = LinkedinCampaignRecipient::create([
                'team_id' => $campaign->team_id,
                'linkedin_campaign_id' => $campaign->id,
                'lead_id' => $lead->id,
                'person_id' => $lead->person_id,
                'platform' => $platform,
                'profile_url' => $profileUrl,
                'normalized_handle' => $handle,
                'linkedin_url' => $platform === LinkedinCampaign::PLATFORM_LINKEDIN ? $profileUrl : '',
                'normalized_linkedin_slug' => $platform === LinkedinCampaign::PLATFORM_LINKEDIN ? $handle : null,
                'status' => $isBlockedRelay ? LinkedinCampaignRecipient::STATUS_SKIPPED : LinkedinCampaignRecipient::STATUS_QUEUED,
                'current_step' => 0,
                'next_action_at' => $isBlockedRelay ? null : $now,
                'last_error_code' => $isBlockedRelay ? (string) $lead->relay_status : null,
                'last_error_message' => $isBlockedRelay
                    ? "Lead is {$lead->relay_status}; enrolled for tracking only and excluded from outreach queue."
                    : null,
            ]);

            $seenHandles[$handle] = true;
            $createdRecipients[] = $recipient;
            $enrolled++;
        }

        if ($enrolled > 0) {
            $campaign->increment('total_recipients', $enrolled);
        }

        return [
            'enrolled' => $enrolled,
            'skipped_no_url' => $skippedNoUrl,
            'skipped_duplicate' => $skippedDuplicate,
            'skipped_blocked' => $skippedBlocked,
            'recipients' => $createdRecipients,
        ];
    }

    /**
     * Enroll a single Lead across multiple platform campaigns independently.
     *
     * @param  array<string, int|string>  $campaignIdsByPlatform
     * @return array<string, array{enrolled: int, skipped_no_url: int, skipped_duplicate: int, recipients: array<int, LinkedinCampaignRecipient>}>
     */
    public function enrollLeadAcrossAllPlatforms(Lead $lead, array $campaignIdsByPlatform): array
    {
        $results = [];

        foreach ($campaignIdsByPlatform as $platform => $campaignIdentifier) {
            $platformKey = strtolower(trim((string) $platform));

            $campaignQuery = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class);
            $campaign = is_numeric($campaignIdentifier)
                ? $campaignQuery->find((int) $campaignIdentifier)
                : $campaignQuery->where('external_id', (string) $campaignIdentifier)->first();

            if (! $campaign || $campaign->effectivePlatform() !== $platformKey) {
                $results[$platformKey] = [
                    'enrolled' => 0,
                    'skipped_no_url' => 0,
                    'skipped_duplicate' => 0,
                    'recipients' => [],
                ];

                continue;
            }

            $results[$platformKey] = $this->enrollLeads($campaign, collect([$lead]));
        }

        return $results;
    }

    /**
     * Atomically reclaim expired leases and claim the highest-priority due outreach task
     * permitted by the safety governor for the given team, account_key, and platforms.
     *
     * @param  array<int, string>|null  $platforms
     * @return array<string, mixed>|null
     */
    /**
     * Expand an account_key filter into matching DB account_key values.
     * Returns null when no account_key filtering should be applied (empty, "all", or "*").
     *
     * @return array<int, string>|null
     */
    public static function expandAccountKeyFilter(?string $accountKey): ?array
    {
        if ($accountKey === null) {
            return null;
        }

        $trimmed = trim($accountKey);
        if ($trimmed === '' || in_array(strtolower($trimmed), ['all', '*'], true)) {
            return null;
        }

        $aliases = [
            'techfusion' => ['techfusion', 'techfusion_automata'],
            'techfusion_automata' => ['techfusion', 'techfusion_automata'],
            'dubstrata' => ['dubstrata', 'dubstrata_desk'],
            'dubstrata_desk' => ['dubstrata', 'dubstrata_desk'],
        ];

        $lower = strtolower($trimmed);

        return $aliases[$lower] ?? [$trimmed];
    }

    public function claimNextTask(
        ?int $teamId,
        string $workerId,
        int $leaseSeconds = 300,
        ?string $actionFilter = null,
        ?string $accountKey = null,
        ?array $platforms = null
    ): ?array {
        $normalizedFilter = $actionFilter !== null && trim($actionFilter) !== '' && strtolower(trim($actionFilter)) !== 'all'
            ? $this->normalizeStepAction($actionFilter)
            : null;
        if ($normalizedFilter !== null && ! in_array($normalizedFilter, self::SUPPORTED_ACTIONS, true)) {
            $normalizedFilter = null;
        }

        $expandedAccountKeys = self::expandAccountKeyFilter($accountKey);
        $normalizedPlatforms = $this->normalizePlatformsFilter($platforms);

        return DB::transaction(function () use ($teamId, $workerId, $leaseSeconds, $normalizedFilter, $expandedAccountKeys, $normalizedPlatforms): ?array {
            $now = now();

            $this->reclaimExpiredLeases($teamId, $now);

            $activeCampaigns = $this->teamCampaignsQuery($teamId)
                ->where('status', LinkedinCampaign::STATUS_ACTIVE)
                ->where('platform', '!=', LinkedinCampaign::PLATFORM_REDDIT)
                ->when($expandedAccountKeys !== null, fn (Builder $q) => $q->whereIn('account_key', $expandedAccountKeys))
                ->when(! empty($normalizedPlatforms), fn (Builder $q) => $q->whereIn('platform', $normalizedPlatforms))
                ->get()
                ->keyBy('id');

            if ($activeCampaigns->isEmpty()) {
                return null;
            }

            $safetyCache = [];

            if ($normalizedFilter === null || $normalizedFilter === 'dm') {
                $replyTask = $this->claimNextQueuedReplyTask(
                    $teamId,
                    $activeCampaigns,
                    $workerId,
                    $leaseSeconds,
                    $now,
                    $safetyCache
                );

                if ($replyTask !== null) {
                    return $replyTask;
                }
            }

            $allowedCampaignStatuses = [];

            foreach ($activeCampaigns as $campaign) {
                $statuses = $this->resolveAllowedStatusesForCampaign($campaign, $normalizedFilter, $now, $safetyCache);

                if (! empty($statuses)) {
                    $allowedCampaignStatuses[$campaign->id] = $statuses;
                }
            }

            if (empty($allowedCampaignStatuses)) {
                return null;
            }

            return $this->claimCandidateWithPlatformFairness(
                $teamId,
                $activeCampaigns,
                $allowedCampaignStatuses,
                $workerId,
                $leaseSeconds,
                $normalizedFilter,
                $expandedAccountKeys,
                $now,
                $safetyCache
            );
        });
    }

    /**
     * Balance task claiming across eligible platforms using least-recently-active ordering
     * so a large backlog on one platform cannot starve other active platforms.
     *
     * @param  Collection<int, LinkedinCampaign>  $activeCampaigns
     * @param  array<int, array<int, string>>  $allowedCampaignStatuses
     * @param  array<int, string>|null  $expandedAccountKeys
     * @param  array<string, array<string, mixed>>  $safetyCache
     * @return array<string, mixed>|null
     */
    protected function claimCandidateWithPlatformFairness(
        ?int $teamId,
        Collection $activeCampaigns,
        array $allowedCampaignStatuses,
        string $workerId,
        int $leaseSeconds,
        ?string $normalizedFilter,
        ?array $expandedAccountKeys,
        Carbon $now,
        array &$safetyCache
    ): ?array {
        $statusesByPlatform = [];
        foreach ($allowedCampaignStatuses as $campaignId => $statuses) {
            /** @var LinkedinCampaign|null $campaign */
            $campaign = $activeCampaigns->get($campaignId);
            if (! $campaign) {
                continue;
            }
            $platform = $campaign->effectivePlatform();
            $statusesByPlatform[$platform][$campaignId] = $statuses;
        }

        if (count($statusesByPlatform) <= 1) {
            return $this->claimCandidateFromAllowedCampaigns(
                $teamId,
                $activeCampaigns,
                $allowedCampaignStatuses,
                $workerId,
                $leaseSeconds,
                $normalizedFilter,
                $now,
                $safetyCache
            );
        }

        $platforms = array_keys($statusesByPlatform);
        $allowedCampaignIds = array_keys($allowedCampaignStatuses);

        // Measure fairness strictly on worker-executed outbound sends so passive inbox_sync
        // events (accepted/replied/skipped/manual DMs) never starve a platform's worker queue.
        $eventStatsByPlatform = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->when($expandedAccountKeys !== null, fn (Builder $q) => $q->whereIn('account_key', $expandedAccountKeys))
            ->whereIn('platform', $platforms)
            ->whereIn('action', [
                LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                LinkedinOutreachEvent::ACTION_DM_SENT,
                LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                LinkedinOutreachEvent::ACTION_LIKES_SENT,
                LinkedinOutreachEvent::ACTION_COMMENT_SENT,
                LinkedinOutreachEvent::ACTION_SKIPPED,
                LinkedinOutreachEvent::ACTION_FAILED,
            ])
            ->where(function (Builder $q): void {
                $q->whereNull('payload')
                    ->orWhere(function (Builder $sub): void {
                        $sub->where('payload', 'not like', '%"source":"inbox_sync"%')
                            ->where('payload', 'not like', '%"source": "inbox_sync"%')
                            ->where('payload', 'not like', '%"source":"thread_reconcile"%')
                            ->where('payload', 'not like', '%"source": "thread_reconcile"%');
                    });
            })
            ->where('occurred_at', '>=', $now->copy()->subDay())
            ->selectRaw('platform, MAX(occurred_at) as last_at, COUNT(*) as recent_count')
            ->groupBy('platform')
            ->get()
            ->keyBy('platform');

        $leaseStatsByPlatform = $this->teamRecipientsQuery($teamId)
            ->whereIn('linkedin_campaign_id', $allowedCampaignIds)
            ->whereNotNull('leased_at')
            ->selectRaw('platform, MAX(leased_at) as last_at, COUNT(*) as active_count')
            ->groupBy('platform')
            ->get()
            ->keyBy('platform');

        // Include recent transient failure retries (attempt_count < 3 does not emit ACTION_FAILED)
        // so a repeatedly failing platform rotates fairly instead of starving healthy platforms.
        $retryStatsByPlatform = $this->teamRecipientsQuery($teamId)
            ->whereIn('linkedin_campaign_id', $allowedCampaignIds)
            ->where('attempt_count', '>=', 1)
            ->whereNotNull('last_error_code')
            ->where('updated_at', '>=', $now->copy()->subDay())
            ->selectRaw('platform, MAX(updated_at) as last_at, COUNT(*) as retry_count')
            ->groupBy('platform')
            ->get()
            ->keyBy('platform');

        $untouchedStatuses = [];
        $touchedPlatformScores = [];

        foreach ($platforms as $platform) {
            $eventRow = $eventStatsByPlatform->get($platform);
            $leaseRow = $leaseStatsByPlatform->get($platform);
            $retryRow = $retryStatsByPlatform->get($platform);

            $eventTs = $eventRow && $eventRow->last_at
                ? Carbon::parse((string) $eventRow->last_at, 'UTC')->getTimestamp()
                : 0;
            $leaseTs = $leaseRow && $leaseRow->last_at
                ? Carbon::parse((string) $leaseRow->last_at, 'UTC')->getTimestamp()
                : 0;
            $retryTs = $retryRow && $retryRow->last_at
                ? Carbon::parse((string) $retryRow->last_at, 'UTC')->getTimestamp()
                : 0;
            $lastTs = max($eventTs, $leaseTs, $retryTs);
            $activityCount = (int) ($eventRow->recent_count ?? 0)
                + (int) ($leaseRow->active_count ?? 0)
                + (int) ($retryRow->retry_count ?? 0);

            if ($lastTs === 0 && $activityCount === 0) {
                foreach ($statusesByPlatform[$platform] as $cid => $statuses) {
                    $untouchedStatuses[$cid] = $statuses;
                }
            } else {
                $touchedPlatformScores[$platform] = [$lastTs, $activityCount];
            }
        }

        if (! empty($untouchedStatuses)) {
            $claimed = $this->claimCandidateFromAllowedCampaigns(
                $teamId,
                $activeCampaigns,
                $untouchedStatuses,
                $workerId,
                $leaseSeconds,
                $normalizedFilter,
                $now,
                $safetyCache
            );
            if ($claimed !== null) {
                return $claimed;
            }
        }

        uasort($touchedPlatformScores, static fn (array $a, array $b): int => $a <=> $b);
        foreach (array_keys($touchedPlatformScores) as $platform) {
            $claimed = $this->claimCandidateFromAllowedCampaigns(
                $teamId,
                $activeCampaigns,
                $statusesByPlatform[$platform],
                $workerId,
                $leaseSeconds,
                $normalizedFilter,
                $now,
                $safetyCache
            );
            if ($claimed !== null) {
                return $claimed;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, LinkedinCampaign>  $activeCampaigns
     * @param  array<int, array<int, string>>  $allowedCampaignStatuses
     * @param  array<string, array<string, mixed>>  $safetyCache
     * @return array<string, mixed>|null
     */
    protected function claimCandidateFromAllowedCampaigns(
        ?int $teamId,
        Collection $activeCampaigns,
        array $allowedCampaignStatuses,
        string $workerId,
        int $leaseSeconds,
        ?string $normalizedFilter,
        Carbon $now,
        array &$safetyCache
    ): ?array {
        $excludedIds = [];

        while (true) {
            $candidatesQuery = $this->teamRecipientsQuery($teamId)
                ->dueForAction($now)
                ->when(! empty($excludedIds), fn (Builder $q) => $q->whereNotIn('id', $excludedIds))
                ->where(function (Builder $q) use ($allowedCampaignStatuses): void {
                    foreach ($allowedCampaignStatuses as $campaignId => $statuses) {
                        $q->orWhere(function (Builder $sub) use ($campaignId, $statuses): void {
                            $sub->where('linkedin_campaign_id', $campaignId)
                                ->whereIn('status', $statuses);
                        });
                    }
                });

            $prioritizedCampaigns = [];
            foreach (array_keys($allowedCampaignStatuses) as $cid) {
                $prio = (int) ($activeCampaigns->get($cid)?->priority ?? 0);
                if ($prio > 0) {
                    $prioritizedCampaigns[(int) $cid] = $prio;
                }
            }

            if (count($allowedCampaignStatuses) > 1) {
                $todayWorkerCounts = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->whereIn('linkedin_campaign_id', array_keys($allowedCampaignStatuses))
                    ->whereIn('action', [
                        LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                        LinkedinOutreachEvent::ACTION_DM_SENT,
                        LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                        LinkedinOutreachEvent::ACTION_LIKES_SENT,
                        LinkedinOutreachEvent::ACTION_COMMENT_SENT,
                    ])
                    ->where('occurred_at', '>=', $now->copy()->startOfDay())
                    ->where(function (Builder $q): void {
                        $q->whereNull('payload')
                            ->orWhere(function (Builder $sub): void {
                                $sub->where('payload', 'not like', '%"source":"inbox_sync"%')
                                    ->where('payload', 'not like', '%"source": "inbox_sync"%');
                            });
                    })
                    ->selectRaw('linkedin_campaign_id, COUNT(*) as cnt')
                    ->groupBy('linkedin_campaign_id')
                    ->pluck('cnt', 'linkedin_campaign_id')
                    ->map(fn ($v): int => (int) $v)
                    ->all();

                $burstThreshold = 10;
                $hasUnderBurstCampaign = false;
                $overBurstIds = [];
                foreach (array_keys($allowedCampaignStatuses) as $cid) {
                    $sentCount = $todayWorkerCounts[$cid] ?? 0;
                    if ($sentCount >= $burstThreshold) {
                        $overBurstIds[] = (int) $cid;
                    } else {
                        $hasUnderBurstCampaign = true;
                    }
                }

                // Prevent a single high-priority campaign from taking 100% of daily account sends
                // once it has already completed a burst of 10+ worker sends today while peer campaigns wait.
                if ($hasUnderBurstCampaign && ! empty($overBurstIds)) {
                    $burstCase = implode(',', $overBurstIds);
                    $candidatesQuery->orderByRaw("CASE WHEN linkedin_campaign_id IN ({$burstCase}) THEN 1 ELSE 0 END ASC");
                }
            }

            if (! empty($prioritizedCampaigns)) {
                $caseParts = [];
                foreach ($prioritizedCampaigns as $cid => $prio) {
                    $caseParts[] = "WHEN {$cid} THEN {$prio}";
                }
                $candidatesQuery->orderByRaw('CASE linkedin_campaign_id '.implode(' ', $caseParts).' ELSE 0 END DESC');
            }

            $prefix = config('laravel-crm.db_table_prefix', 'crm_');
            $tasksTable = $prefix.'tasks';
            $recipientsTable = $prefix.'linkedin_campaign_recipients';

            // Prefer fresh (attempt_count = 0) leads ahead of recent retries so retry loops cannot
            // starve untouched prospects; age warm retries (>24h) and cold queued retries (>72h)
            // back into priority 0 so overdue leads never starve permanently behind fresh queues.
            $warmRetryAgingCutoff = $now->copy()->subHours(24)->toDateTimeString();
            $coldRetryAgingCutoff = $now->copy()->subHours(72)->toDateTimeString();
            $candidatesQuery
                ->orderByRaw(
                    "CASE
                        WHEN attempt_count = 0 THEN 0
                        WHEN status IN ('in_sequence', 'connected') AND next_action_at IS NOT NULL AND next_action_at <= ? THEN 0
                        WHEN status = 'queued' AND next_action_at IS NOT NULL AND next_action_at <= ? THEN 0
                        ELSE 1
                    END",
                    [$warmRetryAgingCutoff, $coldRetryAgingCutoff]
                )
                ->orderByRaw(
                    "CASE WHEN EXISTS (
                        SELECT 1 FROM {$tasksTable} t
                        WHERE t.deleted_at IS NULL
                          AND t.completed_at IS NULL
                          AND t.due_at IS NOT NULL
                          AND t.due_at < ?
                          AND (
                              (t.taskable_type = ? AND {$recipientsTable}.lead_id IS NOT NULL AND t.taskable_id = {$recipientsTable}.lead_id)
                              OR (t.taskable_type = ? AND {$recipientsTable}.person_id IS NOT NULL AND t.taskable_id = {$recipientsTable}.person_id)
                          )
                    ) THEN 0 ELSE 1 END",
                    [$now->toDateTimeString(), Lead::class, Person::class]
                )
                ->orderByRaw("CASE status WHEN 'in_sequence' THEN 1 WHEN 'connected' THEN 2 WHEN 'queued' THEN 3 ELSE 4 END")
                ->orderByRaw('CASE WHEN next_action_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('next_action_at', 'asc')
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->limit(50);

            if (DB::connection()->getDriverName() === 'sqlite') {
                $candidatesQuery->lockForUpdate();
            } else {
                $candidatesQuery->lock('for update skip locked');
            }

            $candidates = $candidatesQuery->get();

            if ($candidates->isEmpty()) {
                return null;
            }

            if ($candidates->count() > 1 && $activeCampaigns->contains(fn (LinkedinCampaign $c) => $c->effectivePlatform() === LinkedinCampaign::PLATFORM_INSTAGRAM)) {
                $candidates = $candidates->values()->sortBy(function (LinkedinCampaignRecipient $r, int $idx) use ($activeCampaigns): array {
                    $c = $activeCampaigns->get($r->linkedin_campaign_id);
                    $prio = (int) ($c?->priority ?? 0);
                    $isFresh = ((int) $r->attempt_count === 0) ? 0 : 1;
                    $igTypeRank = 1;
                    if ($c && $c->effectivePlatform() === LinkedinCampaign::PLATFORM_INSTAGRAM) {
                        $meta = is_array($r->metadata) ? $r->metadata : [];
                        $igTypeRank = match ($meta['ig_account_type'] ?? null) {
                            'business_or_creator' => 0,
                            'personal' => 2,
                            default => 1,
                        };
                    }

                    return [-$prio, $isFresh, $igTypeRank, $idx];
                })->values();
            }

            foreach ($candidates as $recipient) {
                $excludedIds[] = $recipient->id;

                /** @var LinkedinCampaign|null $campaign */
                $campaign = $activeCampaigns->get($recipient->linkedin_campaign_id);

                if (! $campaign) {
                    continue;
                }

                $lead = $this->resolveLead($recipient);

                if ($lead && $this->isLeadInStopOutreachStage($lead)) {
                    $stageLabel = $lead->converted_at !== null
                        ? 'Converted'
                        : trim((string) ($lead->pipelineStage?->name ?? 'Stop Stage'));

                    $recipient->update([
                        'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                        'next_action_at' => null,
                        'attempt_count' => 0,
                        'last_error_code' => 'stop_stage_reached',
                        'last_error_message' => "Lead reached stop-outreach stage ({$stageLabel}); outreach stopped.",
                    ]);

                    LinkedinOutreachEvent::create([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'linkedin_campaign_id' => $campaign->id,
                        'linkedin_campaign_recipient_id' => $recipient->id,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                        'step' => (int) $recipient->current_step + 1,
                        'payload' => [
                            'error_code' => 'stop_stage_reached',
                            'stage' => $stageLabel,
                        ],
                        'occurred_at' => $now,
                    ]);

                    continue;
                }

                if (empty(($recipient->metadata ?? [])['pending_reply_draft_id'])) {
                    $existingInboundAt = $this->findRecordedInboundTimestamp($recipient);
                    if ($existingInboundAt !== null) {
                        $recipient->update([
                            'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
                            'replied_at' => $recipient->replied_at ?? $existingInboundAt,
                            'next_action_at' => null,
                            'attempt_count' => 0,
                        ]);

                        $campaign->increment('replied_count');

                        LinkedinOutreachEvent::create([
                            'team_id' => $recipient->team_id ?? $campaign->team_id,
                            'linkedin_campaign_id' => $campaign->id,
                            'linkedin_campaign_recipient_id' => $recipient->id,
                            'platform' => $campaign->effectivePlatform(),
                            'account_key' => $campaign->effectiveAccountKey(),
                            'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
                            'step' => (int) $recipient->current_step,
                            'payload' => ['source' => 'recorded_inbound_guard'],
                            'occurred_at' => $existingInboundAt,
                        ]);

                        if ($lead) {
                            $lead->update(['relay_status' => 'engaged']);
                        }
                        $this->syncLeadStageForOutreachEvent($recipient, 'replied');
                        app(OutreachBackfillService::class)->promotePriorityForRecipient(
                            $recipient,
                            $campaign,
                            OutreachBackfillCursor::PRIORITY_REPLIED
                        );

                        continue;
                    }
                }

                $nextStep = $this->getNextStep($campaign, (int) $recipient->current_step);

                if ($nextStep === null) {
                    $recipient->update([
                        'status' => LinkedinCampaignRecipient::STATUS_COMPLETED,
                        'completed_at' => $now,
                        'next_action_at' => null,
                    ]);

                    continue;
                }

                $taskStep = (int) ($nextStep['step'] ?? ($recipient->current_step + 1));
                $recipientMetadata = is_array($recipient->metadata) ? $recipient->metadata : [];
                $action = $this->normalizeStepAction((string) ($nextStep['action'] ?? 'connect'));
                if (
                    ! empty($recipientMetadata['fallback_action'])
                    && ((int) ($recipientMetadata['fallback_for_step'] ?? 0)) === $taskStep
                ) {
                    $action = $this->normalizeStepAction((string) $recipientMetadata['fallback_action']);
                }

                if ($normalizedFilter !== null && $action !== $normalizedFilter) {
                    continue;
                }

                if (
                    $campaign->effectivePlatform() === LinkedinCampaign::PLATFORM_LINKEDIN
                    && in_array($action, ['connect', 'dm', 'follow'], true)
                ) {
                    $resolvedUrlForAction = trim((string) ($recipient->resolvedProfileUrl() ?? ''));
                    if ($resolvedUrlForAction === '' || preg_match('~linkedin\.com/in/[^/?#]+~i', $resolvedUrlForAction) !== 1) {
                        $guardMeta = $recipientMetadata;
                        $guardMeta['connect_skipped_reason'] = $guardMeta['connect_skipped_reason'] ?? 'no_personal_profile_url';
                        $recipient->update([
                            'status' => LinkedinCampaignRecipient::STATUS_COMPLETED,
                            'completed_at' => $now,
                            'next_action_at' => null,
                            'metadata' => $guardMeta,
                        ]);

                        continue;
                    }
                }

                $cacheKey = $campaign->id.':'.$action;

                if (! array_key_exists($cacheKey, $safetyCache)) {
                    $safetyCache[$cacheKey] = $this->safetyGovernor->evaluate($campaign, $action, $now);
                }

                if (! $safetyCache[$cacheKey]['allowed']) {
                    continue;
                }

                $assetReadiness = $this->assetReadinessService->ensureReadyOrDefer($recipient, $campaign, $nextStep);
                if (! $assetReadiness['ready']) {
                    continue;
                }

                $leaseToken = (string) Str::uuid();

                $recipient->update([
                    'status' => LinkedinCampaignRecipient::STATUS_LEASED,
                    'lease_token' => $leaseToken,
                    'leased_at' => $now,
                    'lease_expires_at' => $now->copy()->addSeconds($leaseSeconds),
                    'worker_id' => $workerId,
                ]);

                $campaign->last_worker_heartbeat_at = $now;
                $campaign->saveQuietly();

                $messageBody = $this->renderStepMessage($nextStep, $recipient);
                [$personName, $companyName] = $this->resolveRecipientNames($recipient, $lead);
                $stepMessages = $this->buildStepMessages($campaign, $recipient, 0);
                $outboundCount = $this->countOutboundMessages($recipient);
                $profileUrl = $recipient->resolvedProfileUrl();
                $actionConfig = $this->buildActionConfig($nextStep);
                $targetUrl = null;
                if ($action === 'comment' && ! empty($recipientMetadata['reply_post_url'])) {
                    $targetUrl = (string) $recipientMetadata['reply_post_url'];
                } elseif ($action === 'comment' && ! empty($recipientMetadata['discovered_post_url'])) {
                    $targetUrl = (string) $recipientMetadata['discovered_post_url'];
                } elseif ($action === 'comment' && ! empty($recipientMetadata['latest_post_url'])) {
                    $targetUrl = (string) $recipientMetadata['latest_post_url'];
                }
                if ($action === 'comment' && (($recipientMetadata['comment_mode'] ?? null) === 'reply_to_comment')) {
                    $actionConfig['reply_to_comment'] = true;
                }
                if ($action === 'comment' && ! empty($actionConfig['reply_to_comment'])) {
                    $replyHandle = $recipientMetadata['reply_target_handle'] ?? $recipient->normalized_handle ?? null;
                    if (is_string($replyHandle) && trim($replyHandle) !== '') {
                        $actionConfig['reply_to_handle'] = ltrim(trim($replyHandle), '@');
                    }
                    $replySnippet = $recipientMetadata['last_comment_reply_snippet']
                        ?? $recipientMetadata['opportunity_comment_text']
                        ?? null;
                    if (is_string($replySnippet) && trim($replySnippet) !== '') {
                        $actionConfig['reply_context_snippet'] = trim($replySnippet);
                    }
                }
                if ($action === 'dm') {
                    if (array_key_exists('pre_dm_warmup', $recipientMetadata)) {
                        $actionConfig['pre_dm_warmup'] = (bool) $recipientMetadata['pre_dm_warmup'];
                    } elseif (array_key_exists('pre_dm_warmup', $nextStep)) {
                        $actionConfig['pre_dm_warmup'] = (bool) $nextStep['pre_dm_warmup'];
                    }
                }

                return [
                    'recipient_external_id' => $recipient->external_id,
                    'lease_token' => $leaseToken,
                    'campaign_id' => $campaign->external_id,
                    'campaign_name' => $campaign->name,
                    'campaign_settings' => $this->buildCampaignTaskSettings($campaign),
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'brand_persona' => $campaign->brand_persona,
                    'community_url' => $campaign->community_url,
                    'profile_url' => $profileUrl,
                    'post_url' => $action === 'comment' ? $targetUrl : null,
                    'target_url' => $targetUrl,
                    'action' => $action,
                    'action_config' => $actionConfig,
                    'step' => $taskStep,
                    'dm_ordinal' => $action === 'dm' ? $this->resolveDmNumberForStep($campaign, $taskStep) : null,
                    'linkedin_url' => $recipient->linkedin_url,
                    'message_body' => $messageBody,
                    'person_name' => $personName,
                    'company_name' => $companyName,
                    'lead_stage' => $lead?->pipelineStage?->name,
                    'has_connect_note' => $this->hasConnectNoteEvidence($campaign, $recipient),
                    'was_connected' => $recipient->connected_at !== null
                        || in_array($recipient->status, [
                            LinkedinCampaignRecipient::STATUS_CONNECTED,
                            LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                        ], true),
                    'outbound_messages_count' => $outboundCount,
                    'step_messages' => $stepMessages,
                    'metadata' => $recipientMetadata,
                ];
            }

            if ($candidates->count() < 50) {
                return null;
            }
        }
    }

    /**
     * Reset a circuit-broken campaign (to active or paused) and clear any circuit-breaker
     * error markers on active/queued recipients so stale block errors do not linger.
     */
    public function resetCampaignCircuitBreaker(LinkedinCampaign $campaign, bool $resume = true): LinkedinCampaign
    {
        $targetStatus = $resume
            ? LinkedinCampaign::STATUS_ACTIVE
            : LinkedinCampaign::STATUS_PAUSED;

        DB::transaction(function () use ($campaign, $targetStatus): void {
            $campaign->update([
                'status' => $targetStatus,
                'circuit_broken_at' => null,
                'circuit_broken_reason' => null,
            ]);

            LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('linkedin_campaign_id', $campaign->id)
                ->whereIn('status', LinkedinCampaignRecipient::ACTIVE_STATUSES)
                ->whereIn('last_error_code', self::CIRCUIT_BREAKER_ERROR_CODES)
                ->update([
                    'last_error_code' => null,
                    'last_error_message' => null,
                ]);
        });

        $refreshed = $campaign->refresh();

        app(SocialAccountHealthService::class)->evaluateAccount(
            $refreshed->effectivePlatform(),
            $refreshed->effectiveAccountKey(),
            $refreshed->team_id !== null ? (int) $refreshed->team_id : null
        );

        return $refreshed;
    }

    /**
     * Mark a leased task as completed, record the outreach event, update counters,
     * schedule the next step (or wait for acceptance / complete), and log CRM Note + Activity.
     *
     * @param  array<string, mixed>  $result
     */
    public function completeTask(LinkedinCampaignRecipient $recipient, string $leaseToken, array $result = []): void
    {
        $this->assertValidLease($recipient, $leaseToken);

        DB::transaction(function () use ($recipient, $result): void {
            $now = now();
            $campaign = $this->resolveCampaign($recipient);
            $recipientMetadata = is_array($recipient->metadata) ? $recipient->metadata : [];

            if (! empty($recipientMetadata['pending_reply_draft_id'])) {
                $this->completeQueuedReplyTask($recipient, $campaign, $result, $now);

                return;
            }

            $executedStep = $this->getNextStep($campaign, (int) $recipient->current_step);

            $taskStep = (int) ($result['step'] ?? $executedStep['step'] ?? ($recipient->current_step + 1));
            $fallbackAction = ! empty($recipientMetadata['fallback_action'])
                && ((int) ($recipientMetadata['fallback_for_step'] ?? 0)) === $taskStep
                ? (string) $recipientMetadata['fallback_action']
                : null;
            $action = $this->normalizeStepAction((string) ($result['action'] ?? $fallbackAction ?? $executedStep['action'] ?? 'connect'));
            $isConnect = $action === 'connect';
            $isEngagement = in_array($action, self::ENGAGEMENT_ACTIONS, true);
            $platform = $campaign->effectivePlatform();
            $accountKey = $campaign->effectiveAccountKey();

            $messagePreview = trim((string) ($result['sent_text'] ?? $result['message_body'] ?? $result['message'] ?? ''));

            if ($isConnect || $isEngagement) {
                $stepNumber = isset($result['completed_step']) ? max($taskStep, (int) $result['completed_step']) : $taskStep;
            } else {
                $stepNumber = $taskStep;

                if (isset($result['completed_step'])) {
                    // Never regress current_step below the claimed step (e.g. from a local quick-reply label).
                    $stepNumber = max($stepNumber, (int) $result['completed_step']);
                }

                $normalizedThreadMessages = ! empty($result['thread_messages']) && is_array($result['thread_messages'])
                    ? $this->outreachActivityService->normalizeThreadMessageDirections(
                        $result['thread_messages'],
                        $campaign,
                        $recipient
                    )
                    : [];

                $priorOutboundCount = isset($result['prior_outbound_count']) && is_numeric($result['prior_outbound_count'])
                    ? (int) $result['prior_outbound_count']
                    : null;

                if (! empty($normalizedThreadMessages)) {
                    $rawPriorOutbound = $this->countPriorOutboundFromThreadMessages(
                        $result['thread_messages'],
                        $messagePreview,
                        ! empty($result['message_verified']),
                        $now
                    );
                    $derivedPriorOutbound = $this->countPriorOutboundFromThreadMessages(
                        $normalizedThreadMessages,
                        $messagePreview,
                        ! empty($result['message_verified']),
                        $now
                    );
                    if ($derivedPriorOutbound < $rawPriorOutbound) {
                        $priorOutboundCount = $derivedPriorOutbound;
                    } elseif ($priorOutboundCount === null || $priorOutboundCount === 0) {
                        if ($derivedPriorOutbound > ($priorOutboundCount ?? 0)) {
                            $priorOutboundCount = $derivedPriorOutbound;
                        }
                    }
                }

                $hasExplicitCopilotVariant = is_string($result['selected_variant'] ?? null)
                    && trim((string) $result['selected_variant']) !== ''
                    && isset($result['completed_step']);

                if ($priorOutboundCount !== null && ! $hasExplicitCopilotVariant) {
                    // LinkedIn displays a Step 1 connect note as an outbound message in the thread.
                    $priorDmCount = $priorOutboundCount;
                    if ($this->hasConnectNoteEvidence($campaign, $recipient, $normalizedThreadMessages) && $priorDmCount > 0) {
                        $priorDmCount--;
                    }
                    $stepNumber = max($stepNumber, $this->resolveStepForDmCount($campaign, $priorDmCount + 1));
                }

                $maxStep = $this->getMaxStep($campaign);
                if ($maxStep > 0) {
                    $stepNumber = min($stepNumber, $maxStep);
                }
            }

            $eventAction = match ($action) {
                'connect' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                'follow' => LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                'like_posts' => LinkedinOutreachEvent::ACTION_LIKES_SENT,
                'comment' => LinkedinOutreachEvent::ACTION_COMMENT_SENT,
                default => LinkedinOutreachEvent::ACTION_DM_SENT,
            };

            if ($messagePreview !== '' && ! $isEngagement) {
                $this->recordMessageIfUnseen(
                    $recipient,
                    $campaign,
                    LinkedinOutreachMessage::DIRECTION_OUTBOUND,
                    LinkedinOutreachMessage::SOURCE_WORKER,
                    $messagePreview,
                    $isConnect ? 0 : $stepNumber,
                    $now
                );
            }

            LinkedinOutreachEvent::create([
                'team_id' => $recipient->team_id ?? $campaign->team_id,
                'linkedin_campaign_id' => $campaign->id,
                'linkedin_campaign_recipient_id' => $recipient->id,
                'platform' => $platform,
                'account_key' => $accountKey,
                'action' => $eventAction,
                'step' => $stepNumber,
                'payload' => $result,
                'occurred_at' => $now,
            ]);

            if ($eventAction === LinkedinOutreachEvent::ACTION_COMMENT_SENT) {
                app(SocialWarmupService::class)->recordHumanEngagement(
                    $platform,
                    $accountKey,
                    $recipient->team_id !== null ? (int) $recipient->team_id : ($campaign->team_id !== null ? (int) $campaign->team_id : null),
                    [
                        'source' => 'campaign_worker',
                        'campaign_id' => $campaign->id,
                        'recipient_id' => $recipient->id,
                        'post_url' => $result['post_url'] ?? null,
                        'comment_preview' => Str::limit((string) ($result['comment'] ?? $messagePreview), 160),
                    ],
                    $now
                );
            }

            if (is_array($result['discovered_contacts'] ?? null)) {
                $this->applyDiscoveredContactsAndWaterfall(
                    $recipient,
                    $campaign,
                    $result,
                    $now,
                    false
                );
            }

            if ($isConnect) {
                $campaign->increment('connects_sent_count');
            } elseif (! $isEngagement) {
                $campaign->increment('dms_sent_count');
            }

            $nextStep = $this->getNextStep($campaign, $stepNumber);

            $updates = [
                'current_step' => $stepNumber,
                'lease_token' => null,
                'leased_at' => null,
                'lease_expires_at' => null,
                'worker_id' => null,
                'attempt_count' => 0,
                'last_error_code' => null,
                'last_error_message' => null,
            ];

            $extractedMemberId = LinkedinCampaignRecipient::extractPlatformMemberId(
                $platform,
                is_string($result['member_urn'] ?? null) ? $result['member_urn'] : null,
                is_string($result['platform_member_id'] ?? null) ? $result['platform_member_id'] : null,
                is_string($result['page_url'] ?? null) ? $result['page_url'] : null,
                is_string($result['thread_url'] ?? null) ? $result['thread_url'] : null
            );
            if ($extractedMemberId !== null && $recipient->platform_member_id !== $extractedMemberId) {
                $updates['platform_member_id'] = $extractedMemberId;
            }

            if ($isConnect) {
                $updates['status'] = LinkedinCampaignRecipient::STATUS_CONNECT_SENT;
                $updates['connect_sent_at'] = $now;
                $updates['next_action_at'] = null;
            } elseif ($isEngagement) {
                $waitForReply = $action === 'comment' && ! empty($executedStep['wait_for_reply']);
                $postUrlFromResult = $result['metadata']['post_url'] ?? $result['post_url'] ?? null;
                $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                $metaChanged = false;
                if (is_string($postUrlFromResult) && trim($postUrlFromResult) !== '') {
                    $existingMeta['commented_post_url'] = trim($postUrlFromResult);
                    $metaChanged = true;
                }
                if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK && $action === 'comment') {
                    $resultMeta = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
                    $resolvedProfileUrl = trim((string) ($resultMeta['resolved_profile_url'] ?? $result['resolved_profile_url'] ?? ''));
                    if ($resolvedProfileUrl !== '' && ! str_contains(strtolower($resolvedProfileUrl), '/groups/')) {
                        $resolvedHandle = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_FACEBOOK, $resolvedProfileUrl);
                        if ($resolvedHandle !== null) {
                            $updates['profile_url'] = $resolvedProfileUrl;
                            $existingMeta['fb_resolved_profile_url'] = $resolvedProfileUrl;
                            $existingMeta['fb_needs_profile_resolution'] = false;
                            $metaChanged = true;
                            if ($recipient->lead_id) {
                                $leadModel = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->lead_id);
                                if ($leadModel && Schema::hasColumn($leadModel->getTable(), 'facebook')) {
                                    $leadModel->forceFill(['facebook' => $resolvedProfileUrl])->saveQuietly();
                                }
                            }
                        }
                    }
                }
                $linkedinSkipRemainingSteps = false;
                if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $action === 'comment') {
                    $resultMeta = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
                    if (array_key_exists('post_liked', $resultMeta) || array_key_exists('post_liked', $result)) {
                        $existingMeta['post_liked'] = (bool) ($resultMeta['post_liked'] ?? $result['post_liked']);
                        $metaChanged = true;
                    }
                    if (! empty($resultMeta['resolved_author_type'])) {
                        $existingMeta['resolved_author_type'] = (string) $resultMeta['resolved_author_type'];
                        $metaChanged = true;
                    }
                    if (! empty($resultMeta['resolved_company_url'])) {
                        $existingMeta['resolved_company_url'] = (string) $resultMeta['resolved_company_url'];
                        $metaChanged = true;
                    }
                    if (! empty($resultMeta['resolved_author_name'])) {
                        $existingMeta['resolved_author_name'] = (string) $resultMeta['resolved_author_name'];
                        $metaChanged = true;
                    }
                    if (! empty($resultMeta['resolved_author_headline'])) {
                        $existingMeta['resolved_author_headline'] = (string) $resultMeta['resolved_author_headline'];
                        $metaChanged = true;
                    }

                    $resolvedProfileUrl = trim((string) ($resultMeta['resolved_profile_url'] ?? $result['resolved_profile_url'] ?? ''));
                    $hasPersonalResolved = $resolvedProfileUrl !== ''
                        && preg_match('~^https?://(?:www\.)?linkedin\.com/in/[^/?#]+~i', $resolvedProfileUrl) === 1;

                    if ($hasPersonalResolved) {
                        $resolvedSlug = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_LINKEDIN, $resolvedProfileUrl);
                        if ($resolvedSlug !== null) {
                            $existingMeta['li_resolved_profile_url'] = $resolvedProfileUrl;
                            $existingMeta['li_needs_profile_resolution'] = false;
                            $metaChanged = true;

                            $siblingInCampaign = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                                ->where('linkedin_campaign_id', $campaign->id)
                                ->where('id', '!=', $recipient->id)
                                ->where(function (Builder $q) use ($resolvedSlug): void {
                                    $q->where('normalized_handle', $resolvedSlug)
                                        ->orWhere('normalized_linkedin_slug', $resolvedSlug);
                                })
                                ->first();

                            if ($siblingInCampaign !== null) {
                                $existingMeta['duplicate_of_recipient_id'] = $siblingInCampaign->id;
                                $existingMeta['connect_skipped_reason'] = 'duplicate_in_campaign';
                                $linkedinSkipRemainingSteps = true;
                            } else {
                                $recentContactExists = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                                    ->when(
                                        $campaign->team_id !== null,
                                        fn (Builder $q) => $q->where('team_id', $campaign->team_id),
                                        fn (Builder $q) => $q->whereNull('team_id')
                                    )
                                    ->where('platform', LinkedinCampaign::PLATFORM_LINKEDIN)
                                    ->where('id', '!=', $recipient->id)
                                    ->where(function (Builder $q) use ($resolvedSlug): void {
                                        $q->where('normalized_handle', $resolvedSlug)
                                            ->orWhere('normalized_linkedin_slug', $resolvedSlug);
                                    })
                                    ->where(function (Builder $q) use ($now): void {
                                        $q->where('created_at', '>=', $now->copy()->subDays(30))
                                            ->orWhereIn('status', [
                                                LinkedinCampaignRecipient::STATUS_CONNECTED,
                                                LinkedinCampaignRecipient::STATUS_REPLIED,
                                                LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                                            ]);
                                    })
                                    ->exists();

                                $existingLeadForSlug = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                                    ->when(
                                        $campaign->team_id !== null,
                                        fn (Builder $q) => $q->where('team_id', $campaign->team_id),
                                        fn (Builder $q) => $q->whereNull('team_id')
                                    )
                                    ->where('linkedin', 'like', '%/in/'.$resolvedSlug.'%')
                                    ->first();

                                $targetLead = $existingLeadForSlug
                                    ?? ($recipient->lead_id ? Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->lead_id) : null);

                                if ($existingLeadForSlug !== null && $recipient->lead_id !== $existingLeadForSlug->id) {
                                    $updates['lead_id'] = $existingLeadForSlug->id;
                                    if ($existingLeadForSlug->person_id) {
                                        $updates['person_id'] = $existingLeadForSlug->person_id;
                                    }
                                } elseif ($targetLead !== null) {
                                    $leadBackfill = [];
                                    if (Schema::hasColumn($targetLead->getTable(), 'linkedin') && empty($targetLead->linkedin)) {
                                        $leadBackfill['linkedin'] = $resolvedProfileUrl;
                                    }
                                    if (! empty($resultMeta['resolved_author_headline']) && empty($targetLead->description)) {
                                        $leadBackfill['description'] = Str::limit((string) $resultMeta['resolved_author_headline'], 500, '');
                                    }
                                    if ($leadBackfill !== []) {
                                        $targetLead->forceFill($leadBackfill)->saveQuietly();
                                    }
                                }

                                $updates['linkedin_url'] = $resolvedProfileUrl;
                                $updates['profile_url'] = $resolvedProfileUrl;
                                $updates['normalized_linkedin_slug'] = $resolvedSlug;
                                $updates['normalized_handle'] = $resolvedSlug;

                                if (
                                    $recentContactExists
                                    || ($targetLead !== null && ($targetLead->isChannelBlocked(LinkedinCampaign::PLATFORM_LINKEDIN) || $this->isLeadInStopOutreachStage($targetLead)))
                                ) {
                                    $existingMeta['connect_skipped_reason'] = 'channel_blocked_or_recent_contact';
                                    $linkedinSkipRemainingSteps = true;
                                }
                            }
                        }
                    } elseif (! empty($existingMeta['li_needs_profile_resolution'])) {
                        $existingMeta['li_needs_profile_resolution'] = false;
                        $existingMeta['connect_skipped_reason'] = 'no_personal_profile_url';
                        $metaChanged = true;
                        $linkedinSkipRemainingSteps = true;
                    }

                    $finalProfileForNextStep = trim((string) ($updates['linkedin_url'] ?? $recipient->resolvedProfileUrl() ?? ''));
                    if (
                        ! $linkedinSkipRemainingSteps
                        && $nextStep !== null
                        && in_array($this->normalizeStepAction((string) ($nextStep['action'] ?? '')), ['connect', 'dm', 'follow'], true)
                        && preg_match('~linkedin\.com/in/[^/?#]+~i', $finalProfileForNextStep) !== 1
                    ) {
                        $existingMeta['connect_skipped_reason'] = 'no_personal_profile_url';
                        $metaChanged = true;
                        $linkedinSkipRemainingSteps = true;
                    }

                    $opportunityId = $existingMeta['opportunity_id'] ?? null;
                    if (is_numeric($opportunityId) && (int) $opportunityId > 0) {
                        $linkedOpp = Opportunity::withoutGlobalScopes()->find((int) $opportunityId);
                        if ($linkedOpp) {
                            $oppUpdates = [];
                            if (in_array($linkedOpp->status, [Opportunity::STATUS_NEW, Opportunity::STATUS_PROMOTED], true)) {
                                $oppUpdates['status'] = Opportunity::STATUS_ACTED;
                            }
                            if ($hasPersonalResolved && empty($linkedOpp->author_url)) {
                                $oppUpdates['author_url'] = $resolvedProfileUrl;
                            }
                            if (! empty($resultMeta['resolved_author_name']) && empty($linkedOpp->author_name)) {
                                $oppUpdates['author_name'] = Str::limit((string) $resultMeta['resolved_author_name'], 120, '');
                            }
                            if ($oppUpdates !== []) {
                                $linkedOpp->update($oppUpdates);
                            }
                        }
                    }
                }
                $wasFollowFallback = $action === 'follow'
                    && ($existingMeta['fallback_action'] ?? null) === 'follow'
                    && ((int) ($existingMeta['fallback_for_step'] ?? 0)) === $taskStep;
                if ($wasFollowFallback) {
                    unset($existingMeta['fallback_action'], $existingMeta['fallback_for_step']);
                    $existingMeta['followed_via_fallback'] = true;
                    $metaChanged = true;
                }

                $igPrivateFollowWait = false;
                $igShortCircuitNoMessageButton = false;
                $igBioContacts = [];

                if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && $action === 'follow') {
                    $resultMeta = is_array($result['metadata'] ?? null) ? $result['metadata'] : [];
                    $followState = strtolower(trim((string) ($resultMeta['follow_state'] ?? $result['follow_state'] ?? '')));
                    $isPrivate = (bool) ($resultMeta['private_account'] ?? $result['private_account'] ?? ($followState === 'requested'));
                    $accountType = strtolower(trim((string) ($resultMeta['account_type'] ?? $result['account_type'] ?? '')));
                    $hasMessageButton = $resultMeta['has_message_button'] ?? $result['has_message_button'] ?? null;
                    $bioEmail = trim((string) ($resultMeta['bio_email'] ?? $result['bio_email'] ?? ''));
                    $bioLink = trim((string) ($resultMeta['bio_link'] ?? $result['bio_link'] ?? ''));

                    if ($accountType !== '') {
                        $existingMeta['ig_account_type'] = $accountType;
                        $metaChanged = true;
                    }
                    if ($isPrivate || array_key_exists('private_account', $resultMeta) || array_key_exists('private_account', $result)) {
                        $existingMeta['ig_private_account'] = $isPrivate;
                        $metaChanged = true;
                    }
                    if ($hasMessageButton !== null) {
                        $existingMeta['ig_has_message_button'] = (bool) $hasMessageButton;
                        $metaChanged = true;
                    }
                    if ($bioEmail !== '') {
                        $igBioContacts['email'] = $bioEmail;
                    }
                    if ($bioLink !== '') {
                        $igBioContacts['website'] = $bioLink;
                    }

                    $nextIsDm = $nextStep !== null && $this->normalizeStepAction((string) ($nextStep['action'] ?? '')) === 'dm';
                    if ($nextIsDm && ($isPrivate || $followState === 'requested')) {
                        $igPrivateFollowWait = true;
                        $existingMeta['ig_private_account'] = true;
                        $existingMeta['ig_private_follow_checks'] = (int) ($existingMeta['ig_private_follow_checks'] ?? 0);
                        $metaChanged = true;
                    } elseif ($nextIsDm && ! $isPrivate && $hasMessageButton === false) {
                        $igShortCircuitNoMessageButton = true;
                    }
                }

                if ($metaChanged) {
                    $updates['metadata'] = $existingMeta;
                }

                $nextStepRequiresConnection = $wasFollowFallback
                    && $nextStep !== null
                    && $platform === LinkedinCampaign::PLATFORM_LINKEDIN
                    && $this->normalizeStepAction((string) ($nextStep['action'] ?? '')) === 'dm'
                    && $recipient->connected_at === null;

                if ($igShortCircuitNoMessageButton) {
                    $updates['status'] = LinkedinCampaignRecipient::STATUS_SKIPPED;
                    $updates['next_action_at'] = null;
                    $updates['last_error_code'] = 'cannot_message_non_follower';
                    $updates['last_error_message'] = 'Public Instagram profile does not expose a Message button; skipped DM step.';
                } elseif ($linkedinSkipRemainingSteps) {
                    $updates['status'] = LinkedinCampaignRecipient::STATUS_COMPLETED;
                    $updates['completed_at'] = $now;
                    $updates['next_action_at'] = null;
                } elseif ($nextStep !== null && ! $nextStepRequiresConnection) {
                    if ($igPrivateFollowWait) {
                        $updates['status'] = LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
                        $updates['next_action_at'] = $now->copy()->addHours(48);
                    } elseif ($waitForReply) {
                        $updates['status'] = LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY;
                        $updates['next_action_at'] = null;
                    } else {
                        $updates['status'] = LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
                        $updates['next_action_at'] = $this->computeNextStepAt($campaign, $nextStep, $now);
                    }
                } else {
                    $updates['status'] = LinkedinCampaignRecipient::STATUS_COMPLETED;
                    $updates['completed_at'] = $now;
                    $updates['next_action_at'] = null;
                }
            } else {
                $updates['connected_at'] = $recipient->connected_at ?? $now;
                $updates['last_dm_sent_at'] = $now;

                if ($nextStep !== null) {
                    $delayHours = (int) ($nextStep['delay_hours'] ?? 24);
                    $jitterSeconds = $this->computeJitterSeconds($campaign);

                    $updates['status'] = LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
                    $updates['next_action_at'] = $now->copy()->addHours($delayHours)->addSeconds($jitterSeconds);
                } else {
                    $updates['status'] = LinkedinCampaignRecipient::STATUS_COMPLETED;
                    $updates['completed_at'] = $now;
                    $updates['next_action_at'] = null;
                }
            }

            $recipient->update($updates);

            if (! empty($igBioContacts ?? []) || ! empty($igShortCircuitNoMessageButton ?? false)) {
                $waterfallPayload = ! empty($igBioContacts)
                    ? ['discovered_contacts' => $igBioContacts]
                    : $result;
                $this->applyDiscoveredContactsAndWaterfall(
                    $recipient,
                    $campaign,
                    $waterfallPayload,
                    $now,
                    ! empty($igShortCircuitNoMessageButton),
                    ! empty($igShortCircuitNoMessageButton) ? 'cannot_message_non_follower' : null
                );

                if (! empty($igShortCircuitNoMessageButton)) {
                    LinkedinOutreachEvent::create([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'linkedin_campaign_id' => $campaign->id,
                        'linkedin_campaign_recipient_id' => $recipient->id,
                        'platform' => $platform,
                        'account_key' => $accountKey,
                        'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                        'step' => $stepNumber + 1,
                        'payload' => [
                            'error_code' => 'cannot_message_non_follower',
                            'message' => 'Public Instagram profile does not expose a Message button; skipped DM step.',
                            'short_circuited_at_follow' => true,
                        ],
                        'occurred_at' => $now,
                    ]);
                }
            }

            if ($isConnect) {
                $this->syncLeadStageForOutreachEvent($recipient, 'connect_sent');
            } elseif (! $isEngagement) {
                $dmNumber = $this->resolveDmNumberForStep($campaign, $stepNumber);
                $this->syncLeadStageForOutreachEvent(
                    $recipient,
                    $nextStep === null ? 'sequence_complete' : 'dm_sent',
                    $dmNumber
                );
                app(OutreachBackfillService::class)->promotePriorityForRecipient(
                    $recipient,
                    $campaign,
                    OutreachBackfillCursor::PRIORITY_CONTACTED
                );
            }

            $outreachActivityType = match ($action) {
                'connect' => OutreachActivity::TYPE_CONNECTION_SENT,
                'follow' => OutreachActivity::TYPE_FOLLOW,
                'like_posts' => OutreachActivity::TYPE_LIKE,
                'comment' => OutreachActivity::TYPE_COMMENT,
                default => OutreachActivity::TYPE_MESSAGE_SENT,
            };

            if (! empty($normalizedThreadMessages ?? null)) {
                $annotatedThreadMessages = $this->annotatePriorThreadMessageSteps($campaign, $recipient, $normalizedThreadMessages);
                $this->outreachActivityService->syncThreadTranscript(
                    $recipient->team_id ?? $campaign->team_id,
                    $platform,
                    $accountKey,
                    $annotatedThreadMessages,
                    [
                        'recipient' => $recipient,
                        'campaign' => $campaign,
                        'thread_url' => $result['thread_url'] ?? null,
                        'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
                    ]
                );
            } elseif (! empty($result['thread_messages']) && is_array($result['thread_messages'])) {
                $annotatedThreadMessages = $this->annotatePriorThreadMessageSteps($campaign, $recipient, $result['thread_messages']);
                $this->outreachActivityService->syncThreadTranscript(
                    $recipient->team_id ?? $campaign->team_id,
                    $platform,
                    $accountKey,
                    $annotatedThreadMessages,
                    [
                        'recipient' => $recipient,
                        'campaign' => $campaign,
                        'thread_url' => $result['thread_url'] ?? null,
                        'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
                    ]
                );
            }

            $recipient->refresh();
            if ($recipient->status === LinkedinCampaignRecipient::STATUS_REPLIED) {
                $this->syncLeadStageForOutreachEvent($recipient, 'replied');
            }

            $this->outreachActivityService->record([
                'team_id' => $recipient->team_id ?? $campaign->team_id,
                'campaign' => $campaign,
                'recipient' => $recipient,
                'platform' => $platform,
                'account_key' => $accountKey,
                'activity_type' => $outreachActivityType,
                'actor' => OutreachActivity::ACTOR_USER,
                'direction' => OutreachActivity::DIRECTION_OUTBOUND,
                'step' => $stepNumber,
                'body' => $messagePreview !== '' ? $messagePreview : null,
                'source' => OutreachActivity::SOURCE_WORKER,
                'thread_url' => $result['thread_url'] ?? null,
                'metadata' => array_filter([
                    'campaign_name' => $campaign->name,
                    'post_url' => $result['post_url'] ?? null,
                    'like_count' => $result['like_count'] ?? null,
                    'timestamp_precision' => 'exact',
                ], static fn ($v) => $v !== null),
                'occurred_at' => $now,
            ]);

            $platformLabel = $this->platformDisplayName($platform);
            $actionLabel = match ($action) {
                'connect' => "{$platformLabel} connection request sent",
                'follow' => "{$platformLabel} profile followed",
                'like_posts' => "{$platformLabel} posts liked",
                'comment' => "{$platformLabel} comment posted",
                default => "{$platformLabel} DM sent",
            };
            $noteContent = "[{$campaign->name}] {$actionLabel} (Step {$stepNumber})";
            if ($messagePreview !== '') {
                $noteContent .= "\n\n{$messagePreview}";
            }
            $this->logLegacyNoteOnly($recipient, $campaign, $noteContent, $now);
        });
    }

    /**
     * Handle a failed task execution according to its structured error code.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function failTask(
        LinkedinCampaignRecipient $recipient,
        string $leaseToken,
        string $errorCode,
        ?string $errorMessage = null,
        array $metadata = []
    ): void {
        $code = strtolower(trim($errorCode));

        $canApplyUnleasedDisposition = in_array($code, ['operator_skipped', 'set_stage', 'closed_warm', 'closed_cold'], true)
            && $recipient->lease_token === null
            && in_array($recipient->status, [
                LinkedinCampaignRecipient::STATUS_QUEUED,
                LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
                LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY,
                LinkedinCampaignRecipient::STATUS_CONNECTED,
                LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            ], true);

        if (! $canApplyUnleasedDisposition) {
            $this->assertValidLease($recipient, $leaseToken);
        }

        DB::transaction(function () use ($recipient, $code, $errorMessage, $metadata): void {
            $now = now();
            $campaign = $this->resolveCampaign($recipient);

            $clearLease = [
                'lease_token' => null,
                'leased_at' => null,
                'lease_expires_at' => null,
                'worker_id' => null,
            ];

            if ($code === 'step_already_sent') {
                $pendingStep = $this->getNextStep($campaign, (int) $recipient->current_step);
                $taskStep = (int) ($pendingStep['step'] ?? ((int) $recipient->current_step + 1));
                $normalizedMetaThread = ! empty($metadata['thread_messages']) && is_array($metadata['thread_messages'])
                    ? $this->outreachActivityService->normalizeThreadMessageDirections(
                        $metadata['thread_messages'],
                        $campaign,
                        $recipient
                    )
                    : [];
                $priorDmCount = isset($metadata['prior_outbound_count']) && is_numeric($metadata['prior_outbound_count'])
                    ? (int) $metadata['prior_outbound_count']
                    : null;
                if ($priorDmCount !== null && $this->hasConnectNoteEvidence($campaign, $recipient, $normalizedMetaThread) && $priorDmCount > 0) {
                    $priorDmCount--;
                }
                $stepFromPrior = ($priorDmCount !== null && $priorDmCount > 0)
                    ? $this->resolveStepForDmCount($campaign, $priorDmCount)
                    : $taskStep;

                $reconciledStep = max((int) $recipient->current_step, $taskStep, $stepFromPrior);
                $maxStep = $this->getMaxStep($campaign);
                if ($maxStep > 0) {
                    $reconciledStep = min($reconciledStep, $maxStep);
                }

                $lastOutboundSnippet = trim((string) ($metadata['last_outbound_snippet'] ?? ''));
                if ($lastOutboundSnippet !== '') {
                    $this->recordMessageIfUnseen(
                        $recipient,
                        $campaign,
                        LinkedinOutreachMessage::DIRECTION_OUTBOUND,
                        LinkedinOutreachMessage::SOURCE_THREAD_RECONCILE,
                        $lastOutboundSnippet,
                        $reconciledStep,
                        $now
                    );
                }

                if (! empty($normalizedMetaThread)) {
                    $annotatedThreadMessages = $this->annotatePriorThreadMessageSteps($campaign, $recipient, $normalizedMetaThread);
                    $this->outreachActivityService->syncThreadTranscript(
                        $recipient->team_id ?? $campaign->team_id,
                        $campaign->effectivePlatform(),
                        $campaign->effectiveAccountKey(),
                        $annotatedThreadMessages,
                        [
                            'recipient' => $recipient,
                            'campaign' => $campaign,
                            'thread_url' => $metadata['thread_url'] ?? null,
                            'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
                        ]
                    );
                } elseif ($lastOutboundSnippet !== '') {
                    $this->outreachActivityService->record([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'campaign' => $campaign,
                        'recipient' => $recipient,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
                        'actor' => OutreachActivity::ACTOR_USER,
                        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
                        'step' => $reconciledStep,
                        'body' => $lastOutboundSnippet,
                        'source' => OutreachActivity::SOURCE_THREAD_RECONCILE,
                        'occurred_at' => $now,
                    ]);
                }

                $lastDmSentAt = $recipient->last_dm_sent_at ?? $now;
                if (! empty($normalizedMetaThread)) {
                    foreach ($normalizedMetaThread as $tm) {
                        if (! is_array($tm)) {
                            continue;
                        }
                        if (strtolower(trim((string) ($tm['direction'] ?? 'outbound'))) !== LinkedinOutreachMessage::DIRECTION_OUTBOUND) {
                            continue;
                        }
                        if (! empty($tm['occurred_at'])) {
                            try {
                                $ts = Carbon::parse((string) $tm['occurred_at'])->utc();
                                if ($ts->lessThanOrEqualTo($now) && $ts->greaterThan($lastDmSentAt)) {
                                    $lastDmSentAt = $ts;
                                }
                            } catch (Throwable) {
                                // ignore unparseable timestamp
                            }
                        }
                    }
                }
                $nextStep = $this->getNextStep($campaign, $reconciledStep);

                $updates = array_merge($clearLease, [
                    'connected_at' => $recipient->connected_at ?? $now,
                    'current_step' => $reconciledStep,
                    'last_dm_sent_at' => $lastDmSentAt,
                    'attempt_count' => 0,
                    'last_error_code' => null,
                    'last_error_message' => null,
                ]);

                if ($nextStep !== null) {
                    $delayHours = (int) ($nextStep['delay_hours'] ?? 24);
                    $jitterSeconds = $this->computeJitterSeconds($campaign);
                    $candidateNextAt = $lastDmSentAt->copy()->addHours($delayHours)->addSeconds($jitterSeconds);
                    if ($candidateNextAt->lt($now)) {
                        $candidateNextAt = $now->copy()->addHours($delayHours)->addSeconds($jitterSeconds);
                    }

                    $updates['status'] = LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
                    $updates['next_action_at'] = $candidateNextAt;
                } else {
                    $updates['status'] = LinkedinCampaignRecipient::STATUS_COMPLETED;
                    $updates['completed_at'] = $now;
                    $updates['next_action_at'] = null;
                }

                $recipient->update($updates);

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_STEP_RECONCILED,
                    'step' => $reconciledStep,
                    'payload' => array_merge($metadata, [
                        'error_code' => $code,
                        'message' => $errorMessage,
                    ]),
                    'occurred_at' => $now,
                ]);

                $dmNumber = $this->resolveDmNumberForStep($campaign, $reconciledStep);
                $this->syncLeadStageForOutreachEvent(
                    $recipient,
                    $nextStep === null ? 'sequence_complete' : 'dm_sent',
                    $dmNumber
                );

                return;
            }

            if ($code === 'reply_detected') {
                $hasExplicitSnippet = array_key_exists('reply_snippet', $metadata) || array_key_exists('snippet', $metadata);
                $snippet = trim((string) ($hasExplicitSnippet
                    ? ($metadata['reply_snippet'] ?? $metadata['snippet'] ?? '')
                    : ($errorMessage ?? '')));

                // Reject LinkedIn/platform deleted-message placeholders (e.g. "This message has been deleted.")
                if ($snippet !== '' && $this->isSystemPlaceholderSnippet($snippet)) {
                    $recipient->update(array_merge($clearLease, [
                        'status' => (int) $recipient->current_step >= 1
                            ? LinkedinCampaignRecipient::STATUS_IN_SEQUENCE
                            : LinkedinCampaignRecipient::STATUS_QUEUED,
                        'next_action_at' => $now->copy()->addMinutes(15),
                        'last_error_code' => 'ignored_system_placeholder',
                        'last_error_message' => 'Ignored deleted/system message placeholder in reply_detected.',
                    ]));

                    return;
                }

                // Resolve the true inbound message timestamp from thread_messages or metadata.replied_at
                // so historical replies (e.g. 11-day-old connection notes) do not inflate today's reply count.
                $replyOccurredAt = $now;
                if (! empty($metadata['replied_at'])) {
                    try {
                        $replyOccurredAt = Carbon::parse((string) $metadata['replied_at'])->utc();
                    } catch (Throwable) {
                        $replyOccurredAt = $now;
                    }
                } elseif (! empty($metadata['thread_messages']) && is_array($metadata['thread_messages'])) {
                    $latestInboundTs = null;
                    foreach ($metadata['thread_messages'] as $tm) {
                        if (! is_array($tm)) {
                            continue;
                        }
                        if (strtolower(trim((string) ($tm['direction'] ?? ''))) !== 'inbound') {
                            continue;
                        }
                        $tmBody = trim((string) ($tm['body'] ?? ''));
                        if ($tmBody !== '' && $this->isSystemPlaceholderSnippet($tmBody)) {
                            continue;
                        }
                        if (! empty($tm['occurred_at'])) {
                            try {
                                $ts = Carbon::parse((string) $tm['occurred_at'])->utc();
                                if ($latestInboundTs === null || $ts->greaterThan($latestInboundTs)) {
                                    $latestInboundTs = $ts;
                                }
                            } catch (Throwable) {
                                // ignore unparseable timestamp
                            }
                        }
                    }
                    if ($latestInboundTs !== null) {
                        $replyOccurredAt = $latestInboundTs;
                    }
                }

                if ($snippet !== '') {
                    $this->recordMessageIfUnseen(
                        $recipient,
                        $campaign,
                        LinkedinOutreachMessage::DIRECTION_INBOUND,
                        LinkedinOutreachMessage::SOURCE_THREAD_RECONCILE,
                        $snippet,
                        (int) $recipient->current_step,
                        $replyOccurredAt
                    );
                }

                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
                    'replied_at' => $recipient->replied_at ?? $replyOccurredAt,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => null,
                    'last_error_message' => null,
                ]));

                $campaign->increment('replied_count');

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
                    'step' => (int) $recipient->current_step,
                    'payload' => array_merge($metadata, [
                        'error_code' => $code,
                        'snippet' => $snippet,
                    ]),
                    'occurred_at' => $replyOccurredAt,
                ]);

                if (! empty($metadata['thread_messages']) && is_array($metadata['thread_messages'])) {
                    $normalizedMetaThread = $this->outreachActivityService->normalizeThreadMessageDirections(
                        $metadata['thread_messages'],
                        $campaign,
                        $recipient
                    );
                    $annotatedThreadMessages = $this->annotatePriorThreadMessageSteps($campaign, $recipient, $normalizedMetaThread);
                    $this->outreachActivityService->syncThreadTranscript(
                        $recipient->team_id ?? $campaign->team_id,
                        $campaign->effectivePlatform(),
                        $campaign->effectiveAccountKey(),
                        $annotatedThreadMessages,
                        [
                            'recipient' => $recipient,
                            'campaign' => $campaign,
                            'thread_url' => $metadata['thread_url'] ?? null,
                            'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
                        ]
                    );
                }

                $this->outreachActivityService->record([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'campaign' => $campaign,
                    'recipient' => $recipient,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
                    'actor' => OutreachActivity::ACTOR_LEAD,
                    'direction' => OutreachActivity::DIRECTION_INBOUND,
                    'step' => (int) $recipient->current_step,
                    'body' => $snippet !== '' ? $snippet : null,
                    'sender_name' => $metadata['sender_name'] ?? null,
                    'source' => OutreachActivity::SOURCE_THREAD_RECONCILE,
                    'thread_url' => $metadata['thread_url'] ?? null,
                    'occurred_at' => $now,
                ]);

                $platformLabel = $this->platformDisplayName($campaign->effectivePlatform());
                $noteContent = "[{$campaign->name}] {$platformLabel} reply detected";
                if ($snippet !== '') {
                    $noteContent .= ":\n\n\"{$snippet}\"";
                }
                $this->logLegacyNoteOnly($recipient, $campaign, $noteContent, $now);

                $lead = $this->resolveLead($recipient);
                if ($lead) {
                    $lead->update(['relay_status' => 'engaged']);
                }

                $this->syncLeadStageForOutreachEvent($recipient, 'replied');
                app(OutreachBackfillService::class)->promotePriorityForRecipient(
                    $recipient,
                    $campaign,
                    OutreachBackfillCursor::PRIORITY_REPLIED
                );

                return;
            }

            if ($code === 'already_connected') {
                $firstDmStep = $this->getFirstDmStep($campaign);

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_ACCEPTED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => array_merge($metadata, ['error_code' => $code, 'message' => $errorMessage]),
                    'occurred_at' => $now,
                ]);

                $campaign->increment('accepted_count');

                $this->outreachActivityService->record([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'campaign' => $campaign,
                    'recipient' => $recipient,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'activity_type' => OutreachActivity::TYPE_CONNECTION_ACCEPTED,
                    'actor' => OutreachActivity::ACTOR_LEAD,
                    'direction' => OutreachActivity::DIRECTION_INBOUND,
                    'step' => (int) $recipient->current_step + 1,
                    'source' => OutreachActivity::SOURCE_WORKER,
                    'occurred_at' => $now,
                ]);

                if ($firstDmStep !== null) {
                    $delayHours = (int) ($firstDmStep['delay_hours'] ?? 0);
                    $nextActionAt = $delayHours > 0 ? $now->copy()->addHours($delayHours) : $now;

                    $recipient->update(array_merge($clearLease, [
                        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
                        'connected_at' => $recipient->connected_at ?? $now,
                        'current_step' => max(0, ((int) $firstDmStep['step']) - 1),
                        'next_action_at' => $nextActionAt,
                        'attempt_count' => 0,
                        'last_error_code' => null,
                        'last_error_message' => null,
                    ]));
                } else {
                    $recipient->update(array_merge($clearLease, [
                        'status' => LinkedinCampaignRecipient::STATUS_COMPLETED,
                        'connected_at' => $recipient->connected_at ?? $now,
                        'completed_at' => $now,
                        'next_action_at' => null,
                        'attempt_count' => 0,
                        'last_error_code' => null,
                        'last_error_message' => null,
                    ]));
                }

                $this->syncLeadStageForOutreachEvent($recipient, 'connected');
                app(OutreachBackfillService::class)->promotePriorityForRecipient(
                    $recipient,
                    $campaign,
                    OutreachBackfillCursor::PRIORITY_CONTACTED
                );

                return;
            }

            if ($code === 'pending_invite') {
                $inviteMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                if ($campaign->effectivePlatform() === LinkedinCampaign::PLATFORM_INSTAGRAM) {
                    $inviteMeta['ig_waiting_invite_accept'] = true;
                    $inviteMeta['ig_invite_parked_at'] = $now->toIso8601String();
                }

                $pendingStep = $this->getNextStep($campaign, (int) $recipient->current_step);
                $pendingAction = $pendingStep
                    ? $this->normalizeStepAction((string) ($pendingStep['action'] ?? ''))
                    : '';
                $resolvedStep = $pendingAction === 'connect'
                    ? max((int) $recipient->current_step, (int) ($pendingStep['step'] ?? 1))
                    : max((int) $recipient->current_step, 1);

                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
                    'connect_sent_at' => $recipient->connect_sent_at ?? $now,
                    'current_step' => $resolvedStep,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                    'metadata' => $inviteMeta,
                ]));

                $this->syncLeadStageForOutreachEvent($recipient, 'connect_sent');

                return;
            }

            if ($code === 'set_stage') {
                $requestedStage = trim((string) ($metadata['target_stage'] ?? ''));
                $lowerStage = strtolower($requestedStage);
                $isExitColdStage = str_contains($lowerStage, 'not interested')
                    || str_contains($lowerStage, 'not qualified')
                    || str_contains($lowerStage, 'closed lost')
                    || str_contains($lowerStage, 'disqualif')
                    || str_contains($lowerStage, 'lost');

                // Manual Co-Pilot stage updates halt outreach without faking an inbound reply_received event
                $preserveReplied = ! $isExitColdStage && $recipient->replied_at !== null;
                $recipient->update(array_merge($clearLease, [
                    'status' => $preserveReplied
                        ? LinkedinCampaignRecipient::STATUS_REPLIED
                        : LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'replied_at' => $recipient->replied_at,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => (int) $recipient->current_step,
                    'payload' => array_merge($metadata, [
                        'error_code' => $code,
                        'target_stage' => $requestedStage,
                        'message' => $errorMessage,
                    ]),
                    'occurred_at' => $now,
                ]);

                $lead = $this->resolveLead($recipient);
                if ($lead && ! $isExitColdStage) {
                    $lead->update(['relay_status' => 'engaged']);
                }

                $appliedStage = $this->applyExplicitLeadStage($recipient, $requestedStage, $now);

                $noteContent = "[{$campaign->name}] Stage updated to \"".($appliedStage ?: $requestedStage).'" from Co-Pilot (automated outreach stopped).';
                $this->logCrmNoteAndActivity($recipient, $campaign, $noteContent, $now);

                return;
            }

            if ($code === 'closed_warm') {
                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
                    'replied_at' => $recipient->replied_at ?? $now,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                ]));

                $campaign->increment('replied_count');

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
                    'step' => (int) $recipient->current_step,
                    'payload' => array_merge($metadata, [
                        'error_code' => $code,
                        'disposition' => 'closed_warm',
                        'message' => $errorMessage,
                    ]),
                    'occurred_at' => $now,
                ]);

                $lead = $this->resolveLead($recipient);
                if ($lead) {
                    $lead->update(['relay_status' => 'engaged']);
                }

                $this->syncLeadStageForOutreachEvent($recipient, 'closed_warm');

                $noteContent = "[{$campaign->name}] Marked Closed Warm in Co-Pilot (promised to get back; automated follow-ups stopped).";
                $this->logCrmNoteAndActivity($recipient, $campaign, $noteContent, $now);

                return;
            }

            if ($code === 'closed_cold') {
                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => (int) $recipient->current_step,
                    'payload' => array_merge($metadata, [
                        'error_code' => $code,
                        'disposition' => 'closed_cold',
                        'message' => $errorMessage,
                    ]),
                    'occurred_at' => $now,
                ]);

                $this->syncLeadStageForOutreachEvent($recipient, 'closed_cold');

                $noteContent = "[{$campaign->name}] Marked Closed Cold in Co-Pilot (not interested; automated outreach stopped).";
                $this->logCrmNoteAndActivity($recipient, $campaign, $noteContent, $now);

                return;
            }

            if ($code === 'operator_cancelled') {
                $recipient->update(array_merge($clearLease, [
                    'status' => $this->resolveReclaimStatus($recipient),
                ]));

                return;
            }

            if ($code === 'level_locked') {
                $backoffHours = isset($metadata['backoff_hours']) && is_numeric($metadata['backoff_hours'])
                    ? max(1, (int) $metadata['backoff_hours'])
                    : 24;
                $communityLevel = isset($metadata['community_level']) && is_numeric($metadata['community_level'])
                    ? (int) $metadata['community_level']
                    : 1;

                $existingMetadata = is_array($recipient->metadata) ? $recipient->metadata : [];
                $mergedMetadata = array_merge($existingMetadata, $metadata, [
                    'community_level' => $communityLevel,
                    'level_locked' => true,
                    'level_locked_at' => $now->toIso8601String(),
                ]);

                $recipient->update(array_merge($clearLease, [
                    'status' => $this->resolveReclaimStatus($recipient),
                    'next_action_at' => $now->copy()->addHours($backoffHours),
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                    'metadata' => $mergedMetadata,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_LEVEL_LOCKED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => array_merge($metadata, [
                        'error_code' => $code,
                        'message' => $errorMessage,
                        'community_level' => $communityLevel,
                        'backoff_hours' => $backoffHours,
                    ]),
                    'occurred_at' => $now,
                ]);

                return;
            }

            if ($code === 'facebook_page_detected') {
                $platform = $campaign->effectivePlatform();
                $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                $mergedMeta = array_merge($existingMeta, $metadata, [
                    'is_facebook_page' => true,
                    'facebook_page_detected_at' => $now->toIso8601String(),
                ]);

                $pageName = trim((string) ($metadata['page_name'] ?? ''));
                $pageCategory = trim((string) ($metadata['page_category'] ?? ''));
                $resolvedMessage = trim((string) $errorMessage) !== ''
                    ? trim((string) $errorMessage)
                    : 'Facebook Business Page detected'.($pageName !== '' ? " ({$pageName})" : '').'; removed from Facebook outreach.';

                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => 'facebook_page_detected',
                    'last_error_message' => $resolvedMessage,
                    'metadata' => $mergedMeta,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $platform,
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => array_merge($metadata, [
                        'error_code' => 'facebook_page_detected',
                        'message' => $resolvedMessage,
                    ]),
                    'occurred_at' => $now,
                ]);

                if ($platform !== LinkedinCampaign::PLATFORM_EMAIL) {
                    $this->handleChannelUnreachable(
                        $recipient,
                        $campaign,
                        'facebook_page_detected',
                        $resolvedMessage,
                        $metadata,
                        $now,
                        1
                    );
                }

                $details = array_filter([
                    $pageName !== '' ? "Page: {$pageName}" : null,
                    $pageCategory !== '' ? "Category: {$pageCategory}" : null,
                    ! empty($metadata['discovered_contacts']['website']) ? 'Website: '.$metadata['discovered_contacts']['website'] : null,
                ]);
                $noteContent = "[{$campaign->name}] Skipped Facebook Business Page and removed from campaign"
                    .($details !== [] ? ' ('.implode(' · ', $details).')' : '')
                    .'. Use Decision-Maker Research to find the Founder/Owner instead.';
                $this->logCrmNoteAndActivity($recipient, $campaign, $noteContent, $now);

                return;
            }

            if ($code === 'thread_messages_missing') {
                $platform = $campaign->effectivePlatform();
                $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                $mergedMeta = array_merge($existingMeta, $metadata, [
                    'thread_messages_missing' => true,
                    'thread_messages_missing_at' => $now->toIso8601String(),
                    'missing_at_step' => (int) $recipient->current_step + 1,
                ]);

                $resolvedMessage = trim((string) $errorMessage) !== ''
                    ? trim((string) $errorMessage)
                    : 'Prior outbound messages were deleted or missing in Messenger thread; removed from campaign.';

                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => 'thread_messages_missing',
                    'last_error_message' => $resolvedMessage,
                    'metadata' => $mergedMeta,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $platform,
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => array_merge($metadata, [
                        'error_code' => 'thread_messages_missing',
                        'message' => $resolvedMessage,
                    ]),
                    'occurred_at' => $now,
                ]);

                $noteContent = "[{$campaign->name}] Aborted follow-up DM and removed recipient from campaign: prior Messenger messages were missing/deleted.";
                $this->logCrmNoteAndActivity($recipient, $campaign, $noteContent, $now);

                return;
            }

            if ($code === 'connection_removed') {
                $platform = $campaign->effectivePlatform();
                $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                $mergedMeta = array_merge($existingMeta, $metadata, [
                    'connection_removed' => true,
                    'disconnected_at' => $now->toIso8601String(),
                    'disconnected_at_step' => (int) $recipient->current_step + 1,
                    'previous_connected_at' => $recipient->connected_at?->toIso8601String(),
                ]);

                $resolvedMessage = trim((string) $errorMessage) !== ''
                    ? trim((string) $errorMessage)
                    : 'Recipient disconnected from us on '.ucfirst($platform).'.';

                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => 'connection_removed',
                    'last_error_message' => $resolvedMessage,
                    'metadata' => $mergedMeta,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $platform,
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_DISCONNECTED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => array_merge($metadata, [
                        'error_code' => 'connection_removed',
                        'message' => $resolvedMessage,
                        'previous_connected_at' => $recipient->connected_at?->toIso8601String(),
                    ]),
                    'occurred_at' => $now,
                ]);

                if ($platform !== LinkedinCampaign::PLATFORM_EMAIL) {
                    $this->handleChannelUnreachable(
                        $recipient,
                        $campaign,
                        'connection_removed',
                        $resolvedMessage,
                        $metadata,
                        $now,
                        1
                    );
                }

                return;
            }

            $isPostAcceptLinkedinCannotMessage = $code === 'cannot_message'
                && $campaign->effectivePlatform() === LinkedinCampaign::PLATFORM_LINKEDIN
                && $recipient->connected_at !== null
                && (int) $recipient->current_step >= 1;

            if ($isPostAcceptLinkedinCannotMessage) {
                $attempts = (int) $recipient->attempt_count + 1;

                if ($attempts < self::MAX_TRANSIENT_ATTEMPTS) {
                    $backoffMinutes = 5 * (2 ** ($attempts - 1));

                    $recipient->update(array_merge($clearLease, [
                        'status' => $this->resolveReclaimStatus($recipient),
                        'attempt_count' => $attempts,
                        'next_action_at' => $now->copy()->addMinutes($backoffMinutes),
                        'last_error_code' => $code,
                        'last_error_message' => $errorMessage,
                    ]));

                    return;
                }
            }

            $pendingStep = $this->getNextStep($campaign, (int) $recipient->current_step);
            $pendingAction = $pendingStep !== null
                ? $this->normalizeStepAction((string) ($pendingStep['action'] ?? 'connect'))
                : null;
            $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
            $isConnectBlocked = in_array($code, ['email_required', 'connect_unavailable', 'cannot_connect'], true);

            if (
                $isConnectBlocked
                && $pendingAction === 'connect'
                && ! empty($pendingStep['fallback_to_follow'])
                && ($existingMeta['fallback_action'] ?? null) !== 'follow'
            ) {
                $fallbackStep = (int) ($pendingStep['step'] ?? ((int) $recipient->current_step + 1));
                $existingMeta['fallback_action'] = 'follow';
                $existingMeta['fallback_for_step'] = $fallbackStep;
                $existingMeta['fallback_reason'] = $code;

                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                    'next_action_at' => $now,
                    'attempt_count' => 0,
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                    'metadata' => $existingMeta,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => $fallbackStep,
                    'payload' => [
                        'error_code' => $code,
                        'message' => $errorMessage,
                        'fallback_to_follow' => true,
                    ],
                    'occurred_at' => $now,
                ]);

                return;
            }

            $isInstagramCannotMessage = $code === 'cannot_message'
                && $campaign->effectivePlatform() === LinkedinCampaign::PLATFORM_INSTAGRAM;

            if ($isInstagramCannotMessage) {
                $igMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                $isPrivateAccount = ! empty($igMeta['ig_private_account']) || ! empty($metadata['private_account']);

                if ($isPrivateAccount) {
                    $checks = (int) ($igMeta['ig_private_follow_checks'] ?? 0);
                    $igMeta['ig_private_account'] = true;

                    if ($checks < 1) {
                        $igMeta['ig_private_follow_checks'] = $checks + 1;
                        $recipient->update(array_merge($clearLease, [
                            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                            'next_action_at' => $now->copy()->addHours(72),
                            'attempt_count' => 0,
                            'last_error_code' => 'private_follow_pending',
                            'last_error_message' => $errorMessage !== '' ? $errorMessage : 'Private Instagram account has not accepted follow request yet; re-checking in 72h.',
                            'metadata' => $igMeta,
                        ]));

                        return;
                    }

                    $igMeta['ig_private_follow_checks'] = $checks + 1;
                    $recipient->update(array_merge($clearLease, [
                        'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                        'next_action_at' => null,
                        'attempt_count' => 0,
                        'last_error_code' => 'private_follow_pending',
                        'last_error_message' => $errorMessage !== '' ? $errorMessage : 'Private Instagram account did not accept follow request after 2 checks.',
                        'metadata' => $igMeta,
                    ]));

                    LinkedinOutreachEvent::create([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'linkedin_campaign_id' => $campaign->id,
                        'linkedin_campaign_recipient_id' => $recipient->id,
                        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
                        'account_key' => $campaign->effectiveAccountKey(),
                        'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                        'step' => (int) $recipient->current_step + 1,
                        'payload' => [
                            'error_code' => 'private_follow_pending',
                            'raw_error_code' => $code,
                            'message' => $errorMessage,
                            'checks_completed' => $igMeta['ig_private_follow_checks'],
                        ],
                        'occurred_at' => $now,
                    ]);

                    return;
                }

                $igMeta['ig_dm_restricted'] = true;
                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => 'cannot_message_non_follower',
                    'last_error_message' => $errorMessage !== '' ? $errorMessage : 'Instagram account restricts non-follower DMs.',
                    'metadata' => $igMeta,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => [
                        'error_code' => 'cannot_message_non_follower',
                        'raw_error_code' => $code,
                        'message' => $errorMessage,
                    ],
                    'occurred_at' => $now,
                ]);

                $this->applyDiscoveredContactsAndWaterfall(
                    $recipient,
                    $campaign,
                    $metadata,
                    $now,
                    true,
                    $errorMessage !== '' ? $errorMessage : 'cannot_message_non_follower'
                );

                return;
            }

            $isXClosedDmNonMutual = in_array($code, ['cannot_message', 'dm_disabled'], true)
                && $campaign->effectivePlatform() === LinkedinCampaign::PLATFORM_X;

            if ($isXClosedDmNonMutual) {
                $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                $existingMeta['x_dm_closed'] = true;
                $existingMeta['x_dm_closed_at'] = $now->toIso8601String();
                $hadPriorEngagement = (int) $recipient->current_step > 0;

                $recipient->update(array_merge($clearLease, [
                    'status' => $hadPriorEngagement
                        ? LinkedinCampaignRecipient::STATUS_COMPLETED
                        : LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'completed_at' => $hadPriorEngagement ? $now : $recipient->completed_at,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => 'dm_closed_non_mutual',
                    'last_error_message' => $errorMessage !== '' ? $errorMessage : 'X inbox closed for non-mutual account.',
                    'metadata' => $existingMeta,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => [
                        'error_code' => 'dm_closed_non_mutual',
                        'raw_error_code' => $code,
                        'message' => $errorMessage,
                        'preserved_prior_engagement' => $hadPriorEngagement,
                    ],
                    'occurred_at' => $now,
                ]);

                // Keep X unblocked on the Lead while still allowing cross-channel waterfall (LinkedIn/Email/IG).
                $this->applyDiscoveredContactsAndWaterfall(
                    $recipient,
                    $campaign,
                    $metadata,
                    $now,
                    true,
                    $errorMessage !== '' ? $errorMessage : 'dm_closed_non_mutual'
                );

                return;
            }

            if ($code === 'group_join_pending' && $campaign->effectivePlatform() === LinkedinCampaign::PLATFORM_FACEBOOK) {
                $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                $firstPendingRaw = $existingMeta['group_join_pending_since'] ?? null;
                $firstPendingAt = $now;
                if (is_string($firstPendingRaw) && trim($firstPendingRaw) !== '') {
                    try {
                        $firstPendingAt = Carbon::parse($firstPendingRaw);
                    } catch (Throwable) {
                        $firstPendingAt = $now;
                    }
                }

                $attempts = (int) ($existingMeta['group_join_pending_attempts'] ?? 0) + 1;
                $groupUrl = trim((string) ($metadata['group_url'] ?? $existingMeta['fb_group_url'] ?? ''));
                $existingMeta['group_join_pending_since'] = $firstPendingAt->toIso8601String();
                $existingMeta['group_join_pending_attempts'] = $attempts;
                if ($groupUrl !== '') {
                    $existingMeta['fb_group_url'] = $groupUrl;
                }

                $expired = $firstPendingAt->diffInDays($now) >= 7;
                $recipient->update(array_merge($clearLease, [
                    'status' => $expired
                        ? LinkedinCampaignRecipient::STATUS_SKIPPED
                        : ((int) $recipient->current_step >= 1
                            ? LinkedinCampaignRecipient::STATUS_IN_SEQUENCE
                            : LinkedinCampaignRecipient::STATUS_QUEUED),
                    'next_action_at' => $expired ? null : $now->copy()->addHours(24),
                    'attempt_count' => 0,
                    'last_error_code' => $expired ? 'group_join_pending_expired' : 'group_join_pending',
                    'last_error_message' => $errorMessage ?: 'Facebook Group membership required before commenting.',
                    'metadata' => $existingMeta,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => $expired ? LinkedinOutreachEvent::ACTION_SKIPPED : LinkedinOutreachEvent::ACTION_FAILED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => [
                        'error_code' => $expired ? 'group_join_pending_expired' : 'group_join_pending',
                        'group_url' => $groupUrl !== '' ? $groupUrl : null,
                        'attempts' => $attempts,
                        'message' => $errorMessage,
                    ],
                    'occurred_at' => $now,
                ]);

                $opportunityId = $existingMeta['opportunity_id'] ?? null;
                if (is_numeric($opportunityId) && (int) $opportunityId > 0) {
                    $linkedOpp = Opportunity::withoutGlobalScopes()->find((int) $opportunityId);
                    if ($linkedOpp && ! in_array($linkedOpp->status, [Opportunity::STATUS_ACTED, Opportunity::STATUS_DEAD, Opportunity::STATUS_DISMISSED], true)) {
                        $linkedOpp->update([
                            'status' => Opportunity::STATUS_PENDING_ACCESS,
                            'stage_reason' => Opportunity::REASON_GROUP_JOIN_PENDING,
                        ]);
                    }
                }

                return;
            }

            if (
                $campaign->effectivePlatform() === LinkedinCampaign::PLATFORM_FACEBOOK
                && in_array($code, ['privacy_restricted', 'cannot_message', 'dm_disabled', 'page_messaging_disabled'], true)
            ) {
                $pendingStep = $this->getNextStep($campaign, (int) $recipient->current_step);
                $pendingAction = $pendingStep ? $this->normalizeStepAction((string) ($pendingStep['action'] ?? '')) : '';
                $pendingStepNum = (int) ($pendingStep['step'] ?? ((int) $recipient->current_step + 1));

                if ($pendingAction === 'dm') {
                    $followingStep = $this->getNextStep($campaign, $pendingStepNum);
                    $followingAction = $followingStep ? $this->normalizeStepAction((string) ($followingStep['action'] ?? '')) : '';
                    if ($followingStep !== null && in_array($followingAction, ['connect', 'follow'], true)) {
                        $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                        $existingMeta['fb_dm_blocked_fallback_to_connect'] = true;
                        $existingMeta['fb_dm_blocked_reason'] = $code;

                        $recipient->update(array_merge($clearLease, [
                            'current_step' => $pendingStepNum,
                            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                            'next_action_at' => $now,
                            'attempt_count' => 0,
                            'last_error_code' => null,
                            'last_error_message' => null,
                            'metadata' => $existingMeta,
                        ]));

                        LinkedinOutreachEvent::create([
                            'team_id' => $recipient->team_id ?? $campaign->team_id,
                            'linkedin_campaign_id' => $campaign->id,
                            'linkedin_campaign_recipient_id' => $recipient->id,
                            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
                            'account_key' => $campaign->effectiveAccountKey(),
                            'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                            'step' => $pendingStepNum,
                            'payload' => [
                                'error_code' => $code,
                                'fallback_to_step' => (int) ($followingStep['step'] ?? ($pendingStepNum + 1)),
                                'fallback_action' => $followingAction,
                                'message' => $errorMessage,
                            ],
                            'occurred_at' => $now,
                        ]);

                        return;
                    }
                }
            }

            if (in_array($code, self::SKIP_ERROR_CODES, true)) {
                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'next_action_at' => null,
                    'attempt_count' => 0,
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                ]));

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => ['error_code' => $code, 'message' => $errorMessage],
                    'occurred_at' => $now,
                ]);

                if (
                    in_array($code, self::CHANNEL_BLOCK_ERROR_CODES, true)
                    && $campaign->effectivePlatform() !== LinkedinCampaign::PLATFORM_EMAIL
                ) {
                    $this->handleChannelUnreachable(
                        $recipient,
                        $campaign,
                        $code,
                        $errorMessage,
                        $metadata,
                        $now,
                        1
                    );
                }

                return;
            }

            if (in_array($code, self::CIRCUIT_BREAKER_ERROR_CODES, true)) {
                $recipient->update(array_merge($clearLease, [
                    'status' => $this->resolveReclaimStatus($recipient),
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                ]));

                $platform = $campaign->effectivePlatform();
                $accountKey = $campaign->effectiveAccountKey();
                $expandedAccountKeys = self::expandAccountKeyFilter($accountKey);

                $activeCampaigns = $this->teamCampaignsQuery($campaign->team_id)
                    ->where('platform', $platform)
                    ->whereIn('account_key', $expandedAccountKeys ?? [$accountKey])
                    ->where('status', LinkedinCampaign::STATUS_ACTIVE)
                    ->get();

                if (! $activeCampaigns->contains('id', $campaign->id)) {
                    $activeCampaigns->push($campaign);
                }

                foreach ($activeCampaigns as $activeCampaign) {
                    $activeCampaign->update([
                        'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
                        'circuit_broken_at' => $now,
                        'circuit_broken_reason' => $code,
                    ]);

                    $cbPayload = ['reason' => $code, 'message' => $errorMessage];
                    if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && $code === 'rate_limited') {
                        $cbPayload['recommended_cooldown_until'] = $now
                            ->copy()
                            ->addHours(LinkedinCampaign::DEFAULT_INSTAGRAM_RATE_LIMIT_COOLDOWN_HOURS)
                            ->toIso8601String();
                    }

                    LinkedinOutreachEvent::create([
                        'team_id' => $activeCampaign->team_id,
                        'linkedin_campaign_id' => $activeCampaign->id,
                        'linkedin_campaign_recipient_id' => $activeCampaign->id === $campaign->id ? $recipient->id : null,
                        'platform' => $activeCampaign->effectivePlatform(),
                        'account_key' => $activeCampaign->effectiveAccountKey(),
                        'action' => LinkedinOutreachEvent::ACTION_CIRCUIT_BREAKER_TRIPPED,
                        'step' => $activeCampaign->id === $campaign->id ? ((int) $recipient->current_step + 1) : null,
                        'payload' => $cbPayload,
                        'occurred_at' => $now,
                    ]);
                }

                app(SocialAccountHealthService::class)->recordIncident(
                    $platform,
                    $accountKey,
                    $code,
                    $campaign->team_id !== null ? (int) $campaign->team_id : null,
                    $now
                );

                return;
            }

            $attempts = (int) $recipient->attempt_count + 1;

            if ($attempts < self::MAX_TRANSIENT_ATTEMPTS) {
                $backoffMinutes = 5 * (2 ** ($attempts - 1));

                $recipient->update(array_merge($clearLease, [
                    'status' => $this->resolveReclaimStatus($recipient),
                    'attempt_count' => $attempts,
                    'next_action_at' => $now->copy()->addMinutes($backoffMinutes),
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                ]));
            } else {
                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_FAILED,
                    'attempt_count' => $attempts,
                    'next_action_at' => null,
                    'last_error_code' => $code,
                    'last_error_message' => $errorMessage,
                ]));

                $campaign->increment('failed_count');

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_FAILED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => ['error_code' => $code, 'message' => $errorMessage, 'attempts' => $attempts],
                    'occurred_at' => $now,
                ]);

                if ($campaign->effectivePlatform() !== LinkedinCampaign::PLATFORM_EMAIL) {
                    $this->handleChannelUnreachable(
                        $recipient,
                        $campaign,
                        $code,
                        $errorMessage,
                        $metadata,
                        $now,
                        $attempts
                    );
                }
            }
        });
    }

    /**
     * Synchronize accepted connection invitations, inbound replies, and manual outbound DMs
     * from inbox polling, optionally scoped by platform and account_key.
     *
     * @param  array<int, string>  $acceptedSlugs
     * @param  array<int, array{slug?: string, snippet?: string, replied_at?: string|null}>  $replies
     * @param  array<int, array{slug?: string, snippet?: string, sent_at?: string|null}>  $outbound
     * @return array{accepted: int, replied: int, outbound_synced: int}
     */
    public function syncInboxEvents(
        ?int $teamId,
        array $acceptedSlugs,
        array $replies,
        array $outbound = [],
        ?string $platform = null,
        ?string $accountKey = null,
        array $commentReplies = [],
        array $acceptedNames = []
    ): array {
        $targetPlatform = strtolower(trim((string) ($platform ?: LinkedinCampaign::PLATFORM_LINKEDIN)));
        $normalizedAccountKey = $accountKey !== null && trim($accountKey) !== '' ? trim($accountKey) : null;
        $expandedAccountKeys = self::expandAccountKeyFilter($normalizedAccountKey);
        $fallbackAccountKey = ($normalizedAccountKey !== null && $expandedAccountKeys !== null)
            ? $normalizedAccountKey
            : 'default';

        return DB::transaction(function () use ($teamId, $acceptedSlugs, $acceptedNames, $replies, $outbound, $commentReplies, $targetPlatform, $expandedAccountKeys, $fallbackAccountKey): array {
            $now = now();
            $acceptedCount = 0;
            $repliedCount = 0;
            $outboundSyncedCount = 0;
            $commentRepliesUnlockedCount = 0;
            $activitiesLoggedCount = 0;
            $fallbackMatchedCount = 0;

            $campaignIdsFilter = null;
            if ($expandedAccountKeys !== null) {
                $campaignIdsFilter = $this->teamCampaignsQuery($teamId)
                    ->where('platform', $targetPlatform)
                    ->whereIn('account_key', $expandedAccountKeys)
                    ->pluck('id')
                    ->all();

                if (empty($campaignIdsFilter)) {
                    return [
                        'accepted' => 0,
                        'replied' => 0,
                        'outbound_synced' => 0,
                        'comment_replies_unlocked' => 0,
                    ];
                }
            }

            $normalizedAccepted = array_values(array_unique(array_filter(array_map(
                fn ($slug) => $this->normalizeHandleForPlatform($targetPlatform, (string) $slug),
                $acceptedSlugs
            ))));
            $acceptedRecipientIds = [];

            if (! empty($normalizedAccepted)) {
                $connectSentRecipients = $this->teamRecipientsQuery($teamId)
                    ->where('platform', $targetPlatform)
                    ->when($campaignIdsFilter !== null, fn (Builder $q) => $q->whereIn('linkedin_campaign_id', $campaignIdsFilter))
                    ->where('status', LinkedinCampaignRecipient::STATUS_CONNECT_SENT)
                    ->where(function (Builder $q) use ($normalizedAccepted, $targetPlatform): void {
                        $q->whereIn('normalized_handle', $normalizedAccepted);
                        if ($targetPlatform === LinkedinCampaign::PLATFORM_LINKEDIN) {
                            $q->orWhereIn('normalized_linkedin_slug', $normalizedAccepted);
                        }
                    })
                    ->get();

                foreach ($connectSentRecipients as $recipient) {
                    $acceptedRecipientIds[$recipient->id] = true;
                    if ($this->markRecipientAcceptedFromInbox($recipient, $now)) {
                        $activitiesLoggedCount++;
                    }
                    $acceptedCount++;
                }
            }

            $normalizedAcceptedNames = array_values(array_unique(array_filter(array_map(
                fn ($name) => $this->normalizeParticipantName((string) $name),
                $acceptedNames
            ))));

            if (! empty($normalizedAcceptedNames)) {
                $remainingConnectSent = $this->teamRecipientsQuery($teamId)
                    ->with(['person', 'lead.person'])
                    ->where('platform', $targetPlatform)
                    ->when($campaignIdsFilter !== null, fn (Builder $q) => $q->whereIn('linkedin_campaign_id', $campaignIdsFilter))
                    ->where('status', LinkedinCampaignRecipient::STATUS_CONNECT_SENT)
                    ->when(! empty($acceptedRecipientIds), fn (Builder $q) => $q->whereNotIn('id', array_keys($acceptedRecipientIds)))
                    ->get();

                $connectSentByName = $this->indexRecipientsByNormalizedName($remainingConnectSent);

                foreach ($normalizedAcceptedNames as $normName) {
                    $matches = $connectSentByName[$normName] ?? [];
                    if (count($matches) !== 1) {
                        continue;
                    }

                    /** @var LinkedinCampaignRecipient $recipient */
                    $recipient = $matches[0];
                    if (isset($acceptedRecipientIds[$recipient->id])) {
                        continue;
                    }

                    $acceptedRecipientIds[$recipient->id] = true;
                    if ($this->markRecipientAcceptedFromInbox($recipient, $now, ['matched_by' => 'name', 'participant_name' => $normName])) {
                        $activitiesLoggedCount++;
                    }
                    $acceptedCount++;
                }
            }

            $activeRecipientsByName = null;
            $resolveActiveRecipientsByName = function (string $rawName) use (&$activeRecipientsByName, $teamId, $targetPlatform, $campaignIdsFilter): Collection {
                $normName = $this->normalizeParticipantName($rawName);
                if ($normName === null) {
                    return collect();
                }

                if ($activeRecipientsByName === null) {
                    $candidates = $this->teamRecipientsQuery($teamId)
                        ->with(['person', 'lead.person'])
                        ->where('platform', $targetPlatform)
                        ->when($campaignIdsFilter !== null, fn (Builder $q) => $q->whereIn('linkedin_campaign_id', $campaignIdsFilter))
                        ->whereNotIn('status', [
                            LinkedinCampaignRecipient::STATUS_SKIPPED,
                            LinkedinCampaignRecipient::STATUS_FAILED,
                        ])
                        ->get();
                    $activeRecipientsByName = $this->indexRecipientsByNormalizedName($candidates);
                }

                $matches = $activeRecipientsByName[$normName] ?? [];

                return count($matches) === 1 ? collect($matches) : collect();
            };

            foreach ($replies as $reply) {
                $slug = $this->normalizeHandleForPlatform($targetPlatform, (string) ($reply['slug'] ?? ''));
                $participantName = trim((string) ($reply['participant_name'] ?? ''));

                if ($slug === null && $participantName === '') {
                    continue;
                }

                $snippet = trim((string) ($reply['snippet'] ?? ''));
                $repliedAt = $this->parseInboxTimestamp($reply['replied_at'] ?? null, $now);
                $timestampPrecision = $reply['timestamp_precision'] ?? (! empty($reply['replied_at']) ? 'parsed' : 'estimated');

                $candidateMemberId = LinkedinCampaignRecipient::extractPlatformMemberId(
                    $targetPlatform,
                    is_string($item['member_urn'] ?? null) ? $item['member_urn'] : null,
                    is_string($item['slug'] ?? null) ? $item['slug'] : null,
                    is_string($item['thread_url'] ?? null) ? $item['thread_url'] : null
                );

                $matchingRecipients = ($slug !== null || $candidateMemberId !== null)
                    ? $this->teamRecipientsQuery($teamId)
                        ->where('platform', $targetPlatform)
                        ->when($campaignIdsFilter !== null, fn (Builder $q) => $q->whereIn('linkedin_campaign_id', $campaignIdsFilter))
                        ->where(function (Builder $q) use ($slug, $candidateMemberId, $targetPlatform): void {
                            $hasCond = false;
                            if ($slug !== null) {
                                $q->where('normalized_handle', $slug);
                                $hasCond = true;
                                if ($targetPlatform === LinkedinCampaign::PLATFORM_LINKEDIN) {
                                    $q->orWhere('normalized_linkedin_slug', $slug);
                                }
                            }
                            if ($candidateMemberId !== null) {
                                $hasCond
                                    ? $q->orWhere('platform_member_id', $candidateMemberId)
                                    : $q->where('platform_member_id', $candidateMemberId);
                            }
                        })
                        ->whereNotIn('status', [
                            LinkedinCampaignRecipient::STATUS_SKIPPED,
                            LinkedinCampaignRecipient::STATUS_FAILED,
                        ])
                        ->get()
                    : $resolveActiveRecipientsByName($participantName);

                if ($matchingRecipients->isEmpty()) {
                    $isParticipantEcho = $participantName !== '' && mb_strtolower($snippet) === mb_strtolower($participantName);
                    if ($this->hasSubstantiveInboxSnippet($snippet) && $slug !== null && ! $isParticipantEcho) {
                        $resolved = $this->outreachActivityService->resolveTargetByHandle($teamId, $targetPlatform, $slug);
                        if ($resolved['lead'] || $resolved['person']) {
                            $fallbackRes = $this->outreachActivityService->record([
                                'team_id' => $teamId,
                                'lead' => $resolved['lead'],
                                'person' => $resolved['person'],
                                'platform' => $targetPlatform,
                                'account_key' => $fallbackAccountKey,
                                'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
                                'actor' => OutreachActivity::ACTOR_LEAD,
                                'direction' => OutreachActivity::DIRECTION_INBOUND,
                                'body' => $snippet,
                                'sender_handle' => $slug,
                                'source' => OutreachActivity::SOURCE_INBOX_SYNC,
                                'metadata' => ['timestamp_precision' => $timestampPrecision],
                                'occurred_at' => $repliedAt,
                            ]);
                            if ($fallbackRes['status'] === 'created') {
                                $activitiesLoggedCount++;
                                $fallbackMatchedCount++;
                            }
                            app(OutreachBackfillService::class)->markStaleIfNewer(
                                $teamId,
                                $targetPlatform,
                                $fallbackAccountKey,
                                $slug,
                                $repliedAt
                            );
                        }
                    }

                    continue;
                }

                foreach ($matchingRecipients as $recipient) {
                    $resolvedSlug = $slug ?? $recipient->resolvedNormalizedHandle();
                    $campaign = $this->resolveCampaign($recipient);
                    $alreadyReplied = $recipient->status === LinkedinCampaignRecipient::STATUS_REPLIED;

                    if ($snippet !== '' && ! $this->hasSubstantiveInboxSnippet($snippet)) {
                        continue;
                    }

                    if ($snippet !== '' && $this->isSystemPlaceholderSnippet($snippet)) {
                        continue;
                    }

                    if ($snippet !== '' && $this->isOutboundEchoSnippet($recipient, $campaign, $snippet)) {
                        continue;
                    }

                    if ($snippet !== '' && $this->isParticipantNameOnlySnippet($recipient, $snippet, $participantName)) {
                        continue;
                    }

                    if (
                        $snippet === ''
                        && $recipient->status === LinkedinCampaignRecipient::STATUS_QUEUED
                        && (int) $recipient->current_step === 0
                        && $recipient->last_dm_sent_at === null
                        && $recipient->connect_sent_at === null
                    ) {
                        continue;
                    }

                    $recordedMessage = false;
                    if ($snippet !== '') {
                        $recordedMessage = $this->recordMessageIfUnseen(
                            $recipient,
                            $campaign,
                            LinkedinOutreachMessage::DIRECTION_INBOUND,
                            LinkedinOutreachMessage::SOURCE_INBOX_SYNC,
                            $snippet,
                            (int) $recipient->current_step,
                            $repliedAt
                        );
                    }

                    $activityRes = $this->outreachActivityService->record([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'campaign' => $campaign,
                        'recipient' => $recipient,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
                        'actor' => OutreachActivity::ACTOR_LEAD,
                        'direction' => OutreachActivity::DIRECTION_INBOUND,
                        'step' => (int) $recipient->current_step,
                        'body' => $snippet !== '' ? $snippet : null,
                        'sender_handle' => $resolvedSlug,
                        'source' => OutreachActivity::SOURCE_INBOX_SYNC,
                        'metadata' => ['timestamp_precision' => $timestampPrecision],
                        'occurred_at' => $repliedAt,
                    ]);
                    if ($activityRes['status'] === 'created') {
                        $activitiesLoggedCount++;
                    }

                    app(OutreachBackfillService::class)->markStaleIfNewer(
                        $recipient->team_id ?? $campaign->team_id,
                        $campaign->effectivePlatform(),
                        $campaign->effectiveAccountKey(),
                        $resolvedSlug,
                        $repliedAt
                    );

                    if ($alreadyReplied) {
                        if ($snippet !== '' && $this->isLikelyAutomatedReply($snippet)) {
                            continue;
                        }

                        if ($recordedMessage || $activityRes['status'] === 'created') {
                            LinkedinOutreachEvent::create([
                                'team_id' => $recipient->team_id ?? $campaign->team_id,
                                'linkedin_campaign_id' => $campaign->id,
                                'linkedin_campaign_recipient_id' => $recipient->id,
                                'platform' => $campaign->effectivePlatform(),
                                'account_key' => $campaign->effectiveAccountKey(),
                                'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
                                'step' => (int) $recipient->current_step,
                                'payload' => [
                                    'slug' => $resolvedSlug,
                                    'snippet' => $snippet,
                                    'replied_at' => $repliedAt->toIso8601String(),
                                    'follow_up_reply' => true,
                                ],
                                'occurred_at' => $repliedAt,
                            ]);

                            if ($snippet !== '') {
                                ProcessInboundOutreachReplyJob::dispatch(
                                    $recipient->id,
                                    $snippet,
                                    LinkedinOutreachMessage::computeContentHash($snippet),
                                    $repliedAt->toIso8601String()
                                )->afterCommit();
                            }
                        }

                        continue;
                    }

                    if ($snippet !== '' && $this->isLikelyAutomatedReply($snippet)) {
                        $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                        $existingMeta['last_automated_reply_snippet'] = mb_substr($snippet, 0, 240);
                        $existingMeta['last_automated_reply_at'] = $repliedAt->toIso8601String();
                        $recipient->update(['metadata' => $existingMeta]);

                        continue;
                    }

                    $recipient->update([
                        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
                        'replied_at' => $repliedAt,
                        'next_action_at' => null,
                        'lease_token' => null,
                        'leased_at' => null,
                        'lease_expires_at' => null,
                        'worker_id' => null,
                        'attempt_count' => 0,
                        'last_error_code' => null,
                        'last_error_message' => null,
                    ]);

                    $campaign->increment('replied_count');

                    LinkedinOutreachEvent::create([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'linkedin_campaign_id' => $campaign->id,
                        'linkedin_campaign_recipient_id' => $recipient->id,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
                        'step' => (int) $recipient->current_step,
                        'payload' => [
                            'slug' => $resolvedSlug,
                            'snippet' => $snippet,
                            'replied_at' => $repliedAt->toIso8601String(),
                        ],
                        'occurred_at' => $repliedAt,
                    ]);

                    $platformLabel = $this->platformDisplayName($campaign->effectivePlatform());
                    $noteContent = "[{$campaign->name}] {$platformLabel} reply received";
                    if ($snippet !== '') {
                        $noteContent .= ":\n\n\"{$snippet}\"";
                    }
                    $this->logLegacyNoteOnly($recipient, $campaign, $noteContent, $repliedAt);

                    $lead = $this->resolveLead($recipient);
                    if ($lead) {
                        $lead->update([
                            'relay_status' => 'engaged',
                        ]);
                    }

                    $this->syncLeadStageForOutreachEvent($recipient, 'replied');
                    app(OutreachBackfillService::class)->promotePriorityForRecipient(
                        $recipient,
                        $campaign,
                        OutreachBackfillCursor::PRIORITY_REPLIED
                    );

                    if ($snippet !== '') {
                        ProcessInboundOutreachReplyJob::dispatch(
                            $recipient->id,
                            $snippet,
                            LinkedinOutreachMessage::computeContentHash($snippet),
                            $repliedAt->toIso8601String()
                        )->afterCommit();
                    }

                    $repliedCount++;
                }
            }

            foreach ($outbound as $item) {
                $slug = $this->normalizeHandleForPlatform($targetPlatform, (string) ($item['slug'] ?? ''));
                $participantName = trim((string) ($item['participant_name'] ?? ''));
                $rawSnippet = (string) ($item['snippet'] ?? '');
                $cleanSnippet = LinkedinOutreachMessage::stripSenderPrefix($rawSnippet);

                if (
                    ($slug === null && $participantName === '')
                    || ! $this->hasSubstantiveInboxSnippet($cleanSnippet)
                    || $this->isSystemPlaceholderSnippet($cleanSnippet)
                ) {
                    continue;
                }

                $sentAt = $this->parseInboxTimestamp($item['sent_at'] ?? null, $now);
                $timestampPrecision = $item['timestamp_precision'] ?? (! empty($item['sent_at']) ? 'parsed' : 'estimated');

                $candidateMemberId = LinkedinCampaignRecipient::extractPlatformMemberId(
                    $targetPlatform,
                    is_string($item['member_urn'] ?? null) ? $item['member_urn'] : null,
                    is_string($item['slug'] ?? null) ? $item['slug'] : null,
                    is_string($item['thread_url'] ?? null) ? $item['thread_url'] : null
                );

                $matchingRecipients = ($slug !== null || $candidateMemberId !== null)
                    ? $this->teamRecipientsQuery($teamId)
                        ->where('platform', $targetPlatform)
                        ->when($campaignIdsFilter !== null, fn (Builder $q) => $q->whereIn('linkedin_campaign_id', $campaignIdsFilter))
                        ->where(function (Builder $q) use ($slug, $candidateMemberId, $targetPlatform): void {
                            $hasCond = false;
                            if ($slug !== null) {
                                $q->where('normalized_handle', $slug);
                                $hasCond = true;
                                if ($targetPlatform === LinkedinCampaign::PLATFORM_LINKEDIN) {
                                    $q->orWhere('normalized_linkedin_slug', $slug);
                                }
                            }
                            if ($candidateMemberId !== null) {
                                $hasCond
                                    ? $q->orWhere('platform_member_id', $candidateMemberId)
                                    : $q->where('platform_member_id', $candidateMemberId);
                            }
                        })
                        ->whereNotIn('status', [
                            LinkedinCampaignRecipient::STATUS_SKIPPED,
                            LinkedinCampaignRecipient::STATUS_FAILED,
                        ])
                        ->get()
                    : $resolveActiveRecipientsByName($participantName);

                if ($matchingRecipients->isEmpty()) {
                    if ($slug !== null) {
                        $resolved = $this->outreachActivityService->resolveTargetByHandle($teamId, $targetPlatform, $slug);
                        if ($resolved['lead'] || $resolved['person']) {
                            $fallbackRes = $this->outreachActivityService->record([
                                'team_id' => $teamId,
                                'lead' => $resolved['lead'],
                                'person' => $resolved['person'],
                                'platform' => $targetPlatform,
                                'account_key' => $fallbackAccountKey,
                                'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
                                'actor' => OutreachActivity::ACTOR_USER,
                                'direction' => OutreachActivity::DIRECTION_OUTBOUND,
                                'body' => $cleanSnippet,
                                'sender_handle' => $slug,
                                'source' => OutreachActivity::SOURCE_INBOX_SYNC,
                                'metadata' => ['timestamp_precision' => $timestampPrecision],
                                'occurred_at' => $sentAt,
                            ]);
                            if ($fallbackRes['status'] === 'created') {
                                $activitiesLoggedCount++;
                                $fallbackMatchedCount++;
                            }
                            app(OutreachBackfillService::class)->markStaleIfNewer(
                                $teamId,
                                $targetPlatform,
                                $fallbackAccountKey,
                                $slug,
                                $sentAt
                            );
                        }
                    }

                    continue;
                }

                foreach ($matchingRecipients as $recipient) {
                    $resolvedSlug = $slug ?? $recipient->resolvedNormalizedHandle();
                    $campaign = $this->resolveCampaign($recipient);
                    $isPostSequence = in_array($recipient->status, [
                        LinkedinCampaignRecipient::STATUS_REPLIED,
                        LinkedinCampaignRecipient::STATUS_COMPLETED,
                    ], true);
                    $isHistoricalPreLastDm = ! $isPostSequence
                        && $timestampPrecision !== 'estimated'
                        && $recipient->last_dm_sent_at !== null
                        && $sentAt->lt($recipient->last_dm_sent_at->copy()->subMinutes(2));

                    if ($this->isAlreadyRecordedOutboundSnippet($recipient, $campaign, $cleanSnippet)) {
                        continue;
                    }

                    $connectStep = $this->findConnectStep($campaign);
                    $connectStepNum = $connectStep !== null ? max(1, (int) ($connectStep['step'] ?? 1)) : null;
                    $sentBeforeOrAtAccept = $recipient->connected_at !== null
                        && $sentAt->lte($recipient->connected_at->copy()->addMinutes(5));
                    $isConnectNoteOutbound = $connectStepNum !== null
                        && (int) $recipient->current_step <= $connectStepNum
                        && $recipient->last_dm_sent_at === null
                        && (
                            $this->matchesStoredConnectNote($recipient, $cleanSnippet)
                            || $this->looksLikeConnectNoteMessage($cleanSnippet)
                            || ($sentBeforeOrAtAccept && ! $this->looksLikePostConnectDmMessage($cleanSnippet))
                        );

                    if ($isConnectNoteOutbound) {
                        $recordedNote = $this->recordMessageIfUnseen(
                            $recipient,
                            $campaign,
                            LinkedinOutreachMessage::DIRECTION_OUTBOUND,
                            LinkedinOutreachMessage::SOURCE_INBOX_SYNC,
                            $cleanSnippet,
                            $connectStepNum,
                            $sentAt
                        );
                        if ($recordedNote) {
                            $this->outreachActivityService->record([
                                'team_id' => $recipient->team_id ?? $campaign->team_id,
                                'campaign' => $campaign,
                                'recipient' => $recipient,
                                'platform' => $campaign->effectivePlatform(),
                                'account_key' => $campaign->effectiveAccountKey(),
                                'activity_type' => OutreachActivity::TYPE_CONNECTION_SENT,
                                'actor' => OutreachActivity::ACTOR_USER,
                                'direction' => OutreachActivity::DIRECTION_OUTBOUND,
                                'step' => $connectStepNum,
                                'body' => $cleanSnippet,
                                'sender_handle' => $resolvedSlug,
                                'source' => OutreachActivity::SOURCE_INBOX_SYNC,
                                'metadata' => ['timestamp_precision' => $timestampPrecision],
                                'occurred_at' => $sentAt,
                            ]);
                            $noteUpdates = [
                                'connect_sent_at' => $recipient->connect_sent_at ?? $sentAt,
                                'current_step' => max($connectStepNum, (int) $recipient->current_step),
                            ];
                            if ($candidateMemberId !== null && $recipient->platform_member_id !== $candidateMemberId) {
                                $noteUpdates['platform_member_id'] = $candidateMemberId;
                            }
                            $recipient->update($noteUpdates);
                        }

                        continue;
                    }

                    $nextDmStep = $this->getNextDmStep($campaign, (int) $recipient->current_step);
                    $maxStep = $this->getMaxStep($campaign);
                    $newStep = ($isPostSequence || $isHistoricalPreLastDm)
                        ? (int) $recipient->current_step
                        : ($nextDmStep !== null
                            ? (int) $nextDmStep['step']
                            : max((int) $recipient->current_step, $maxStep));

                    $recorded = $this->recordMessageIfUnseen(
                        $recipient,
                        $campaign,
                        LinkedinOutreachMessage::DIRECTION_OUTBOUND,
                        LinkedinOutreachMessage::SOURCE_INBOX_SYNC,
                        $cleanSnippet,
                        $newStep,
                        $sentAt
                    );

                    if (! $recorded) {
                        continue;
                    }

                    $outActivityRes = $this->outreachActivityService->record([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'campaign' => $campaign,
                        'recipient' => $recipient,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
                        'actor' => OutreachActivity::ACTOR_USER,
                        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
                        'step' => $newStep,
                        'body' => $cleanSnippet,
                        'sender_handle' => $resolvedSlug,
                        'source' => OutreachActivity::SOURCE_INBOX_SYNC,
                        'metadata' => [
                            'timestamp_precision' => $timestampPrecision,
                            ...($isHistoricalPreLastDm ? ['historical_pre_last_dm' => true] : []),
                        ],
                        'occurred_at' => $sentAt,
                    ]);
                    if ($outActivityRes['status'] === 'created') {
                        $activitiesLoggedCount++;
                    }

                    $cursorTeamId = config('laravel-crm.teams', false)
                        ? ($recipient->team_id ?? $campaign->team_id)
                        : null;
                    app(OutreachBackfillService::class)->markStaleIfNewer(
                        $cursorTeamId,
                        $campaign->effectivePlatform(),
                        $campaign->effectiveAccountKey(),
                        $resolvedSlug,
                        $sentAt,
                        ! $isPostSequence && ! $isHistoricalPreLastDm,
                        [
                            'lead_id' => $recipient->lead_id,
                            'person_id' => $recipient->person_id,
                            'recipient_id' => $recipient->id,
                        ]
                    );

                    if ($isPostSequence || $isHistoricalPreLastDm) {
                        if ($isPostSequence) {
                            $recipient->update([
                                'last_dm_sent_at' => $recipient->last_dm_sent_at && $recipient->last_dm_sent_at->gt($sentAt)
                                    ? $recipient->last_dm_sent_at
                                    : $sentAt,
                            ]);
                        }

                        LinkedinOutreachEvent::create([
                            'team_id' => $recipient->team_id ?? $campaign->team_id,
                            'linkedin_campaign_id' => $campaign->id,
                            'linkedin_campaign_recipient_id' => $recipient->id,
                            'platform' => $campaign->effectivePlatform(),
                            'account_key' => $campaign->effectiveAccountKey(),
                            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
                            'step' => $newStep,
                            'payload' => [
                                'slug' => $resolvedSlug,
                                'snippet' => $cleanSnippet,
                                'sent_at' => $sentAt->toIso8601String(),
                                'source' => LinkedinOutreachMessage::SOURCE_INBOX_SYNC,
                                ...($isPostSequence ? ['post_sequence' => true] : ['historical_pre_last_dm' => true]),
                            ],
                            'occurred_at' => $sentAt,
                        ]);

                        $outboundSyncedCount++;

                        continue;
                    }

                    $wasUnconnected = $recipient->connected_at === null;
                    $lastDmSentAt = $recipient->last_dm_sent_at && $recipient->last_dm_sent_at->gt($sentAt)
                        ? $recipient->last_dm_sent_at
                        : $sentAt;

                    $afterStep = $this->getNextStep($campaign, $newStep);

                    $updates = [
                        'connected_at' => $recipient->connected_at ?? $sentAt,
                        'current_step' => $newStep,
                        'last_dm_sent_at' => $lastDmSentAt,
                        'lease_token' => null,
                        'leased_at' => null,
                        'lease_expires_at' => null,
                        'worker_id' => null,
                        'attempt_count' => 0,
                        'last_error_code' => null,
                        'last_error_message' => null,
                    ];

                    if ($afterStep !== null) {
                        $delayHours = (int) ($afterStep['delay_hours'] ?? 24);
                        $jitterSeconds = $this->computeJitterSeconds($campaign);

                        $updates['status'] = LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
                        $updates['next_action_at'] = $lastDmSentAt->copy()->addHours($delayHours)->addSeconds($jitterSeconds);
                    } else {
                        $updates['status'] = LinkedinCampaignRecipient::STATUS_COMPLETED;
                        $updates['completed_at'] = $now;
                        $updates['next_action_at'] = null;
                    }

                    $recipient->update($updates);

                    if ($wasUnconnected) {
                        $campaign->increment('accepted_count');
                    }

                    $campaign->increment('dms_sent_count');

                    LinkedinOutreachEvent::create([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'linkedin_campaign_id' => $campaign->id,
                        'linkedin_campaign_recipient_id' => $recipient->id,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
                        'step' => $newStep,
                        'payload' => [
                            'slug' => $resolvedSlug,
                            'snippet' => $cleanSnippet,
                            'sent_at' => $sentAt->toIso8601String(),
                            'source' => LinkedinOutreachMessage::SOURCE_INBOX_SYNC,
                        ],
                        'occurred_at' => $sentAt,
                    ]);

                    $platformLabel = $this->platformDisplayName($campaign->effectivePlatform());
                    $noteContent = "[{$campaign->name}] {$platformLabel} DM synced from inbox (Step {$newStep})\n\n{$cleanSnippet}";
                    $this->logLegacyNoteOnly($recipient, $campaign, $noteContent, $sentAt);

                    $dmNumber = $this->resolveDmNumberForStep($campaign, $newStep);
                    $this->syncLeadStageForOutreachEvent(
                        $recipient,
                        $afterStep === null ? 'sequence_complete' : 'dm_sent',
                        $dmNumber
                    );

                    $outboundSyncedCount++;
                }
            }

            foreach ($commentReplies as $commentReply) {
                $slug = $this->normalizeHandleForPlatform($targetPlatform, (string) ($commentReply['slug'] ?? ''));
                if ($slug === null || $slug === '') {
                    continue;
                }

                $snippet = trim((string) ($commentReply['snippet'] ?? ''));
                $postUrl = trim((string) ($commentReply['post_url'] ?? ''));
                $repliedAt = $this->parseInboxTimestamp($commentReply['replied_at'] ?? null, $now);

                app(OpportunityReplyTrackerService::class)
                    ->recordExtensionCommentReply($teamId, $targetPlatform, $slug, $postUrl, $snippet, $repliedAt);

                $awaitingRecipients = $this->teamRecipientsQuery($teamId)
                    ->where('platform', $targetPlatform)
                    ->when($campaignIdsFilter !== null, fn (Builder $q) => $q->whereIn('linkedin_campaign_id', $campaignIdsFilter))
                    ->whereIn('status', [
                        LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY,
                        LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                    ])
                    ->where('normalized_handle', $slug)
                    ->get();

                foreach ($awaitingRecipients as $recipient) {
                    $campaign = $this->resolveCampaign($recipient);
                    $nextStep = $this->getNextStep($campaign, (int) $recipient->current_step);
                    $wasAwaiting = $recipient->status === LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY;

                    if (! $wasAwaiting) {
                        $nextAction = $nextStep !== null
                            ? $this->normalizeStepAction((string) ($nextStep['action'] ?? ''))
                            : null;
                        if (
                            $targetPlatform !== LinkedinCampaign::PLATFORM_X
                            || $nextAction !== 'dm'
                            || ($recipient->next_action_at !== null && $recipient->next_action_at->lte($now))
                        ) {
                            continue;
                        }
                    }

                    $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
                    $existingMeta['reply_target_handle'] = $slug;
                    if ($snippet !== '') {
                        $existingMeta['last_comment_reply_snippet'] = $snippet;
                    }
                    if ($postUrl !== '') {
                        $existingMeta['reply_post_url'] = $postUrl;
                    }
                    $existingMeta['comment_reply_detected_at'] = $repliedAt->toIso8601String();

                    if ($nextStep !== null) {
                        if (! $wasAwaiting) {
                            $recipient->update([
                                'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                                'next_action_at' => $now,
                                'attempt_count' => 0,
                                'last_error_code' => null,
                                'last_error_message' => null,
                                'metadata' => $existingMeta,
                            ]);
                        } else {
                            $delayHours = (int) ($nextStep['delay_hours'] ?? 0);
                            $jitterSeconds = $this->computeJitterSeconds($campaign);

                            $recipient->update([
                                'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                                'next_action_at' => $now->copy()->addHours($delayHours)->addSeconds($jitterSeconds),
                                'attempt_count' => 0,
                                'last_error_code' => null,
                                'last_error_message' => null,
                                'metadata' => $existingMeta,
                            ]);
                        }
                    } else {
                        $recipient->update([
                            'status' => LinkedinCampaignRecipient::STATUS_COMPLETED,
                            'completed_at' => $now,
                            'next_action_at' => null,
                            'attempt_count' => 0,
                            'last_error_code' => null,
                            'last_error_message' => null,
                            'metadata' => $existingMeta,
                        ]);
                    }

                    LinkedinOutreachEvent::create([
                        'team_id' => $recipient->team_id ?? $campaign->team_id,
                        'linkedin_campaign_id' => $campaign->id,
                        'linkedin_campaign_recipient_id' => $recipient->id,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'action' => LinkedinOutreachEvent::ACTION_COMMENT_REPLY_DETECTED,
                        'step' => (int) $recipient->current_step,
                        'payload' => [
                            'slug' => $slug,
                            'snippet' => $snippet,
                            'post_url' => $postUrl !== '' ? $postUrl : null,
                            'replied_at' => $repliedAt->toIso8601String(),
                        ],
                        'occurred_at' => $repliedAt,
                    ]);

                    $commentRepliesUnlockedCount++;
                }
            }

            return [
                'accepted' => $acceptedCount,
                'replied' => $repliedCount,
                'outbound_synced' => $outboundSyncedCount,
                'comment_replies_unlocked' => $commentRepliesUnlockedCount,
            ];
        });
    }

    protected function parseInboxTimestamp(mixed $rawTimestamp, Carbon $now): Carbon
    {
        if (empty($rawTimestamp)) {
            return $now->copy();
        }

        $parsed = Carbon::parse((string) $rawTimestamp)->setTimezone($now->getTimezone());

        return $parsed->gt($now) ? $now->copy() : $parsed;
    }

    /**
     * @param  array<string, mixed>  $extraPayload
     */
    protected function markRecipientAcceptedFromInbox(
        LinkedinCampaignRecipient $recipient,
        Carbon $now,
        array $extraPayload = []
    ): bool {
        $campaign = $this->resolveCampaign($recipient);
        $nextStep = $this->getNextStep($campaign, (int) $recipient->current_step);

        if ($nextStep !== null) {
            $delayHours = (int) ($nextStep['delay_hours'] ?? 0);
            $nextActionAt = $delayHours > 0
                ? $now->copy()->addHours($delayHours)->addSeconds($this->computeJitterSeconds($campaign))
                : $now;

            $recipient->update([
                'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
                'connected_at' => $now,
                'next_action_at' => $nextActionAt,
                'attempt_count' => 0,
                'last_error_code' => null,
                'last_error_message' => null,
            ]);
        } else {
            $recipient->update([
                'status' => LinkedinCampaignRecipient::STATUS_COMPLETED,
                'connected_at' => $now,
                'completed_at' => $now,
                'next_action_at' => null,
                'attempt_count' => 0,
                'last_error_code' => null,
                'last_error_message' => null,
            ]);
        }

        $campaign->increment('accepted_count');

        LinkedinOutreachEvent::create([
            'team_id' => $recipient->team_id ?? $campaign->team_id,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_campaign_recipient_id' => $recipient->id,
            'platform' => $campaign->effectivePlatform(),
            'account_key' => $campaign->effectiveAccountKey(),
            'action' => LinkedinOutreachEvent::ACTION_ACCEPTED,
            'step' => (int) $recipient->current_step,
            'payload' => array_merge(['slug' => $recipient->resolvedNormalizedHandle()], $extraPayload),
            'occurred_at' => $now,
        ]);

        $acceptActivity = $this->outreachActivityService->record([
            'team_id' => $recipient->team_id ?? $campaign->team_id,
            'campaign' => $campaign,
            'recipient' => $recipient,
            'platform' => $campaign->effectivePlatform(),
            'account_key' => $campaign->effectiveAccountKey(),
            'activity_type' => OutreachActivity::TYPE_CONNECTION_ACCEPTED,
            'actor' => OutreachActivity::ACTOR_LEAD,
            'direction' => OutreachActivity::DIRECTION_INBOUND,
            'step' => (int) $recipient->current_step,
            'sender_handle' => $recipient->resolvedNormalizedHandle(),
            'source' => OutreachActivity::SOURCE_INBOX_SYNC,
            'occurred_at' => $now,
        ]);

        $this->syncLeadStageForOutreachEvent($recipient, 'connected');
        app(OutreachBackfillService::class)->promotePriorityForRecipient(
            $recipient,
            $campaign,
            OutreachBackfillCursor::PRIORITY_CONTACTED
        );

        return $acceptActivity['status'] === 'created';
    }

    /**
     * @param  Collection<int, LinkedinCampaignRecipient>  $recipients
     * @return array<string, array<int, LinkedinCampaignRecipient>>
     */
    protected function indexRecipientsByNormalizedName(Collection $recipients): array
    {
        $byName = [];

        foreach ($recipients as $recipient) {
            $person = $recipient->person ?? $recipient->lead?->person;
            $rawName = trim((string) ($person?->name ?? ''));
            $normName = $this->normalizeParticipantName($rawName);

            if ($normName === null) {
                continue;
            }

            $byName[$normName][] = $recipient;
        }

        return $byName;
    }

    protected function normalizeParticipantName(string $value): ?string
    {
        $ascii = strtolower(trim(Str::ascii($value)));
        if ($ascii === '') {
            return null;
        }

        // Strip trailing credentials after a comma (e.g. "Jane Doe, CFA" -> "jane doe").
        $primary = trim((string) preg_replace('/,.*$/', '', $ascii));
        $normalized = trim((string) preg_replace('/[^a-z0-9\s-]+/', ' ', $primary));
        $normalized = trim((string) preg_replace('/\s+/', ' ', $normalized));

        if (strlen($normalized) < 2 || in_array($normalized, ['linkedin member', 'sponsored', 'inmail'], true)) {
            return null;
        }

        return $normalized;
    }

    public function reclaimTeamExpiredLeases(?int $teamId, ?Carbon $now = null): int
    {
        $at = $now ?? now();

        if (! $this->teamRecipientsQuery($teamId)->expiredLeases($at)->exists()) {
            return 0;
        }

        return DB::transaction(fn (): int => $this->reclaimExpiredLeases($teamId, $at));
    }

    /**
     * Reclaim any expired outreach leases across all teams (used by scheduled background maintenance).
     */
    public function reclaimAllExpiredLeases(?Carbon $now = null): int
    {
        $at = $now ?? now();

        if (! LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)->expiredLeases($at)->exists()) {
            return 0;
        }

        return DB::transaction(function () use ($at): int {
            return $this->reclaimExpiredFromQuery(
                LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class),
                $at
            );
        });
    }

    /**
     * Resolve recipient statuses mapped to a specific outreach action for the given campaign.
     *
     * @return array<int, string>
     */
    public function resolveStatusesForAction(LinkedinCampaign $campaign, string $action): array
    {
        $targetAction = $this->normalizeStepAction($action);
        $steps = $this->sortedSteps($campaign);
        $firstStep = $steps[0] ?? null;
        $queuedAction = $this->normalizeStepAction((string) ($firstStep['action'] ?? 'connect'));

        $statuses = [];
        if ($queuedAction === $targetAction) {
            $statuses[] = LinkedinCampaignRecipient::STATUS_QUEUED;
        }

        $subsequentActions = [];
        foreach (array_slice($steps, 1) as $step) {
            $subsequentActions[] = $this->normalizeStepAction((string) ($step['action'] ?? 'dm'));
        }

        if ($targetAction === 'dm' || in_array($targetAction, $subsequentActions, true)) {
            $statuses[] = LinkedinCampaignRecipient::STATUS_CONNECTED;
            $statuses[] = LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
        }

        return array_values(array_unique($statuses));
    }

    /**
     * Resolve recipient statuses eligible for claiming on a campaign given the current
     * safety governor state and optional action filter.
     *
     * @param  array<string, array{allowed: bool, reason: ?string, remaining_today: array<string, int>, next_eligible_at: ?Carbon}>  $safetyCache
     * @return array<int, string>
     */
    public function resolveAllowedStatusesForCampaign(
        LinkedinCampaign $campaign,
        ?string $normalizedFilter,
        Carbon $now,
        array &$safetyCache = []
    ): array {
        $steps = $this->sortedSteps($campaign);
        $firstStep = $steps[0] ?? null;
        $queuedAction = $this->normalizeStepAction((string) ($firstStep['action'] ?? 'connect'));

        $subsequentActions = [];
        if ($queuedAction === 'connect' && ! empty($firstStep['fallback_to_follow'])) {
            $subsequentActions[] = 'follow';
        }
        foreach (array_slice($steps, 1) as $step) {
            $stepAction = $this->normalizeStepAction((string) ($step['action'] ?? 'dm'));
            $subsequentActions[] = $stepAction;
            if ($stepAction === 'connect' && ! empty($step['fallback_to_follow'])) {
                $subsequentActions[] = 'follow';
            }
        }
        $subsequentActions = array_values(array_unique(array_merge($subsequentActions, ['dm'])));

        $actionsToCheck = array_values(array_unique(array_merge([$queuedAction], $subsequentActions)));
        $allowedByAction = [];

        foreach ($actionsToCheck as $action) {
            if ($normalizedFilter !== null && $action !== $normalizedFilter) {
                $allowedByAction[$action] = false;

                continue;
            }

            $cacheKey = $campaign->id.':'.$action;
            $safetyCache[$cacheKey] ??= $this->safetyGovernor->evaluate($campaign, $action, $now);
            $allowedByAction[$action] = (bool) $safetyCache[$cacheKey]['allowed'];
        }

        $statuses = [];
        if (($allowedByAction[$queuedAction] ?? false) === true) {
            $statuses[] = LinkedinCampaignRecipient::STATUS_QUEUED;
        }

        $anySubsequentAllowed = false;
        foreach ($subsequentActions as $action) {
            if (($allowedByAction[$action] ?? false) === true) {
                $anySubsequentAllowed = true;
                break;
            }
        }

        if ($anySubsequentAllowed) {
            $statuses[] = LinkedinCampaignRecipient::STATUS_CONNECTED;
            $statuses[] = LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
        }

        return $statuses;
    }

    protected function assertValidLease(LinkedinCampaignRecipient $recipient, string $leaseToken): void
    {
        if (
            $recipient->status !== LinkedinCampaignRecipient::STATUS_LEASED
            || $recipient->lease_token === null
            || ! hash_equals((string) $recipient->lease_token, $leaseToken)
        ) {
            throw new RuntimeException('Invalid or expired lease token.');
        }
    }

    protected function reclaimExpiredLeases(?int $teamId, Carbon $now): int
    {
        return $this->reclaimExpiredFromQuery($this->teamRecipientsQuery($teamId), $now);
    }

    /**
     * @param  Builder<LinkedinCampaignRecipient>  $baseQuery
     */
    protected function reclaimExpiredFromQuery(Builder $baseQuery, Carbon $now): int
    {
        $expired = $baseQuery
            ->expiredLeases($now)
            ->lockForUpdate()
            ->get();

        foreach ($expired as $recipient) {
            $clearLease = [
                'lease_token' => null,
                'leased_at' => null,
                'lease_expires_at' => null,
                'worker_id' => null,
            ];

            $isReplyDraftLease = ! empty(($recipient->metadata ?? [])['pending_reply_draft_id']);
            if ($isReplyDraftLease) {
                $recipient->update(array_merge($clearLease, [
                    'status' => $this->resolveReclaimStatus($recipient),
                ]));

                continue;
            }

            $attempts = (int) $recipient->attempt_count + 1;
            if ($attempts >= self::MAX_TRANSIENT_ATTEMPTS) {
                $errorMessage = 'Task lease expired repeatedly before the worker reported an outcome.';

                $recipient->update(array_merge($clearLease, [
                    'status' => LinkedinCampaignRecipient::STATUS_FAILED,
                    'attempt_count' => $attempts,
                    'next_action_at' => null,
                    'last_error_code' => 'lease_expired',
                    'last_error_message' => $errorMessage,
                ]));

                $campaign = $this->resolveCampaign($recipient);
                $campaign->increment('failed_count');

                LinkedinOutreachEvent::create([
                    'team_id' => $recipient->team_id ?? $campaign->team_id,
                    'linkedin_campaign_id' => $campaign->id,
                    'linkedin_campaign_recipient_id' => $recipient->id,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'action' => LinkedinOutreachEvent::ACTION_FAILED,
                    'step' => (int) $recipient->current_step + 1,
                    'payload' => [
                        'error_code' => 'lease_expired',
                        'message' => $errorMessage,
                        'attempts' => $attempts,
                    ],
                    'occurred_at' => $now,
                ]);
            } else {
                // Refresh next_action_at to now() on 1st expiry so stale multi-day timestamps cannot
                // trigger the 72h retry-aging override and starve fresh leads; apply explicit backoff
                // on repeated lease expirations (attempt >= 2).
                $nextActionAt = $attempts >= 2
                    ? $now->copy()->addMinutes(5 * $attempts)
                    : $now->copy();
                $recipient->update(array_merge($clearLease, [
                    'status' => $this->resolveReclaimStatus($recipient),
                    'attempt_count' => $attempts,
                    'next_action_at' => $nextActionAt,
                    'last_error_code' => 'lease_expired',
                    'last_error_message' => 'Task lease expired before the worker reported an outcome.',
                ]));
            }
        }

        return $expired->count();
    }

    /**
     * Claim the oldest approved/auto-queued AI reply draft for an active campaign and
     * return a standard `dm` worker task payload.
     *
     * @param  Collection<int, LinkedinCampaign>  $activeCampaigns
     * @param  array<string, array<string, mixed>>  $safetyCache
     * @return array<string, mixed>|null
     */
    protected function claimNextQueuedReplyTask(
        ?int $teamId,
        Collection $activeCampaigns,
        string $workerId,
        int $leaseSeconds,
        Carbon $now,
        array &$safetyCache
    ): ?array {
        $campaignIds = $activeCampaigns->keys()->all();
        if (empty($campaignIds)) {
            return null;
        }

        $draftQuery = OutreachReplyDraft::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereIn('campaign_id', $campaignIds)
            ->whereIn('status', OutreachReplyDraft::QUEUED_FOR_SEND_STATUSES)
            ->whereNotNull('draft_text')
            ->where('draft_text', '!=', '')
            ->orderBy('approved_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit(25);

        if (DB::connection()->getDriverName() === 'sqlite') {
            $draftQuery->lockForUpdate();
        } else {
            $draftQuery->lock('for update skip locked');
        }

        $drafts = $draftQuery->get();

        foreach ($drafts as $draft) {
            /** @var LinkedinCampaign|null $campaign */
            $campaign = $activeCampaigns->get($draft->campaign_id);
            if (! $campaign) {
                continue;
            }

            $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->find($draft->recipient_id);

            if (! $recipient || in_array($recipient->status, [
                LinkedinCampaignRecipient::STATUS_LEASED,
                LinkedinCampaignRecipient::STATUS_SKIPPED,
                LinkedinCampaignRecipient::STATUS_FAILED,
            ], true)) {
                continue;
            }

            $cacheKey = $campaign->id.':dm';
            if (! array_key_exists($cacheKey, $safetyCache)) {
                $safetyCache[$cacheKey] = $this->safetyGovernor->evaluate($campaign, 'dm', $now);
            }

            if (! $safetyCache[$cacheKey]['allowed']) {
                continue;
            }

            $leaseToken = (string) Str::uuid();
            $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
            $metadata['pending_reply_draft_id'] = $draft->id;
            $metadata['pending_reply_text'] = $draft->draft_text;
            $metadata['pre_lease_status'] = $recipient->status;

            $recipient->update([
                'status' => LinkedinCampaignRecipient::STATUS_LEASED,
                'lease_token' => $leaseToken,
                'leased_at' => $now,
                'lease_expires_at' => $now->copy()->addSeconds($leaseSeconds),
                'worker_id' => $workerId,
                'metadata' => $metadata,
            ]);

            $campaign->last_worker_heartbeat_at = $now;
            $campaign->saveQuietly();

            $lead = $this->resolveLead($recipient);
            [$personName, $companyName] = $this->resolveRecipientNames($recipient, $lead);
            $taskStep = max(1, (int) $recipient->current_step);
            $outboundCount = $this->countOutboundMessages($recipient);

            return [
                'recipient_external_id' => $recipient->external_id,
                'lease_token' => $leaseToken,
                'campaign_id' => $campaign->external_id,
                'campaign_name' => $campaign->name,
                'campaign_settings' => $this->buildCampaignTaskSettings($campaign),
                'platform' => $campaign->effectivePlatform(),
                'account_key' => $campaign->effectiveAccountKey(),
                'brand_persona' => $campaign->brand_persona,
                'community_url' => $campaign->community_url,
                'profile_url' => $recipient->resolvedProfileUrl(),
                'target_url' => null,
                'action' => 'dm',
                'action_config' => ['is_ai_reply' => true, 'reply_draft_id' => $draft->id],
                'step' => $taskStep,
                'linkedin_url' => $recipient->linkedin_url,
                'message_body' => (string) $draft->draft_text,
                'person_name' => $personName,
                'company_name' => $companyName,
                'lead_stage' => $lead?->pipelineStage?->name,
                'outbound_messages_count' => $outboundCount,
                'step_messages' => [],
                'metadata' => array_merge($metadata, [
                    'reply_draft_id' => $draft->id,
                    'reply_draft_external_id' => $draft->external_id,
                    'is_ai_reply' => true,
                ]),
            ];
        }

        return null;
    }

    /**
     * Complete a leased AI reply draft task without restarting the cold outreach sequence.
     *
     * @param  array<string, mixed>  $result
     */
    protected function completeQueuedReplyTask(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        array $result,
        Carbon $now
    ): void {
        $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
        $draftId = (int) ($metadata['pending_reply_draft_id'] ?? 0);
        $draft = $draftId > 0
            ? OutreachReplyDraft::withoutGlobalScope(BelongsToTeamsScope::class)->find($draftId)
            : null;

        $sentText = trim((string) ($result['sent_text'] ?? $result['message_body'] ?? $result['message'] ?? $draft?->draft_text ?? ''));
        $platform = $campaign->effectivePlatform();
        $accountKey = $campaign->effectiveAccountKey();
        $stepNumber = max(1, (int) $recipient->current_step);

        if ($draft) {
            $draft->update([
                'status' => OutreachReplyDraft::STATUS_SENT,
                'sent_at' => $now,
            ]);
        }

        if ($sentText !== '') {
            $this->recordMessageIfUnseen(
                $recipient,
                $campaign,
                LinkedinOutreachMessage::DIRECTION_OUTBOUND,
                LinkedinOutreachMessage::SOURCE_WORKER,
                $sentText,
                $stepNumber,
                $now
            );
        }

        LinkedinOutreachEvent::create([
            'team_id' => $recipient->team_id ?? $campaign->team_id,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_campaign_recipient_id' => $recipient->id,
            'platform' => $platform,
            'account_key' => $accountKey,
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'step' => $stepNumber,
            'payload' => array_merge($result, [
                'is_ai_reply' => true,
                'reply_draft_id' => $draft?->id,
            ]),
            'occurred_at' => $now,
        ]);

        $campaign->increment('dms_sent_count');

        unset($metadata['pending_reply_draft_id'], $metadata['pending_reply_text'], $metadata['pre_lease_status']);

        $recipient->update([
            'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
            'last_dm_sent_at' => $now,
            'next_action_at' => null,
            'lease_token' => null,
            'leased_at' => null,
            'lease_expires_at' => null,
            'worker_id' => null,
            'attempt_count' => 0,
            'last_error_code' => null,
            'last_error_message' => null,
            'metadata' => $metadata,
        ]);

        $this->outreachActivityService->record([
            'team_id' => $recipient->team_id ?? $campaign->team_id,
            'campaign' => $campaign,
            'recipient' => $recipient,
            'platform' => $platform,
            'account_key' => $accountKey,
            'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
            'actor' => OutreachActivity::ACTOR_USER,
            'direction' => OutreachActivity::DIRECTION_OUTBOUND,
            'step' => $stepNumber,
            'body' => $sentText !== '' ? $sentText : null,
            'source' => OutreachActivity::SOURCE_WORKER,
            'thread_url' => $result['thread_url'] ?? null,
            'metadata' => [
                'campaign_name' => $campaign->name,
                'is_ai_reply' => true,
                'reply_draft_id' => $draft?->id,
                'timestamp_precision' => 'exact',
            ],
            'occurred_at' => $now,
        ]);

        $platformLabel = $this->platformDisplayName($platform);
        $noteContent = "[{$campaign->name}] {$platformLabel} AI reply sent";
        if ($sentText !== '') {
            $noteContent .= "\n\n{$sentText}";
        }
        $this->logLegacyNoteOnly($recipient, $campaign, $noteContent, $now);
    }

    protected function findRecordedInboundTimestamp(LinkedinCampaignRecipient $recipient): ?Carbon
    {
        $activity = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('activity_type', OutreachActivity::TYPE_MESSAGE_RECEIVED)
            ->where('direction', OutreachActivity::DIRECTION_INBOUND)
            ->orderByDesc('occurred_at')
            ->first(['occurred_at']);

        if ($activity?->occurred_at) {
            return Carbon::parse($activity->occurred_at);
        }

        $legacyMessage = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_INBOUND)
            ->orderByDesc('occurred_at')
            ->first(['occurred_at']);

        return $legacyMessage?->occurred_at ? Carbon::parse($legacyMessage->occurred_at) : null;
    }

    protected function resolveReclaimStatus(LinkedinCampaignRecipient $recipient): string
    {
        if ($recipient->replied_at !== null || (($recipient->metadata['pre_lease_status'] ?? null) === LinkedinCampaignRecipient::STATUS_REPLIED)) {
            return LinkedinCampaignRecipient::STATUS_REPLIED;
        }

        if ($recipient->last_dm_sent_at !== null) {
            return LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
        }

        if ($recipient->connected_at !== null) {
            return LinkedinCampaignRecipient::STATUS_CONNECTED;
        }

        if ((int) $recipient->current_step > 0 && $recipient->connect_sent_at === null) {
            return LinkedinCampaignRecipient::STATUS_IN_SEQUENCE;
        }

        return LinkedinCampaignRecipient::STATUS_QUEUED;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getNextStep(LinkedinCampaign $campaign, int $currentStep): ?array
    {
        $steps = $this->sortedSteps($campaign);

        foreach ($steps as $step) {
            if ((int) ($step['step'] ?? 0) > $currentStep) {
                return $step;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function getDmSteps(LinkedinCampaign $campaign): array
    {
        $dmSteps = [];

        foreach ($this->sortedSteps($campaign) as $step) {
            $action = strtolower((string) ($step['action'] ?? ''));

            if (in_array($action, ['dm', 'follow_up', 'message'], true)) {
                $dmSteps[] = $step;
            }
        }

        return $dmSteps;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getNextDmStep(LinkedinCampaign $campaign, int $currentStep): ?array
    {
        foreach ($this->getDmSteps($campaign) as $step) {
            if ((int) ($step['step'] ?? 0) > $currentStep) {
                return $step;
            }
        }

        return null;
    }

    protected function getMaxStep(LinkedinCampaign $campaign): int
    {
        $steps = $this->sortedSteps($campaign);

        if (empty($steps)) {
            return 0;
        }

        $last = end($steps);

        return (int) ($last['step'] ?? 0);
    }

    protected function resolveStepForDmCount(LinkedinCampaign $campaign, int $dmCount): int
    {
        $dmSteps = $this->getDmSteps($campaign);

        if (empty($dmSteps)) {
            return max(1, $dmCount);
        }

        $index = max(0, min($dmCount - 1, count($dmSteps) - 1));

        return (int) ($dmSteps[$index]['step'] ?? $dmCount);
    }

    /**
     * Annotate pre-send scraped thread_messages with their true chronological campaign step
     * so historical outbound messages are not mis-labeled with the post-completion current_step.
     *
     * @param  array<int, mixed>  $threadMessages
     * @return array<int, mixed>
     */
    protected function annotatePriorThreadMessageSteps(
        LinkedinCampaign $campaign,
        LinkedinCampaignRecipient $recipient,
        array $threadMessages
    ): array {
        $outboundOrdinal = 0;
        $lastStep = (int) $recipient->current_step;
        $hasConnectNote = $this->hasConnectNoteEvidence($campaign, $recipient, $threadMessages);
        $annotated = [];

        foreach ($threadMessages as $msg) {
            if (! is_array($msg)) {
                $annotated[] = $msg;

                continue;
            }

            if (isset($msg['step']) && is_numeric($msg['step'])) {
                $lastStep = (int) $msg['step'];
                $annotated[] = $msg;

                continue;
            }

            $direction = strtolower(trim((string) ($msg['direction'] ?? 'outbound')));
            if ($direction === LinkedinOutreachMessage::DIRECTION_INBOUND) {
                $msg['step'] = $lastStep;
            } else {
                $outboundOrdinal++;
                if ($hasConnectNote && $outboundOrdinal === 1) {
                    $msg['step'] = 0;
                } else {
                    $dmOrdinal = $hasConnectNote ? ($outboundOrdinal - 1) : $outboundOrdinal;
                    $msg['step'] = $this->resolveStepForDmCount($campaign, $dmOrdinal);
                }
                $lastStep = (int) $msg['step'];
            }

            $annotated[] = $msg;
        }

        return $annotated;
    }

    /**
     * Derive prior outbound count from scraped thread_messages when the worker reported 0/null
     * (e.g. due to late thread hydration), excluding any freshly sent trailing outbound message.
     *
     * @param  array<int, mixed>  $threadMessages
     */
    protected function countPriorOutboundFromThreadMessages(
        array $threadMessages,
        string $messagePreview,
        bool $messageVerified,
        Carbon $now
    ): int {
        $outbound = [];
        foreach ($threadMessages as $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $direction = strtolower(trim((string) ($msg['direction'] ?? 'outbound')));
            if ($direction === LinkedinOutreachMessage::DIRECTION_OUTBOUND) {
                $outbound[] = $msg;
            }
        }

        if (empty($outbound)) {
            return 0;
        }

        $last = end($outbound);
        $lastOccurredAt = null;
        if (! empty($last['occurred_at']) && is_string($last['occurred_at'])) {
            try {
                $lastOccurredAt = Carbon::parse($last['occurred_at']);
            } catch (Throwable) {
                $lastOccurredAt = null;
            }
        }

        // Historical messages sent well before this task (>15 min old) are always prior outbound.
        $isRecentOrUnparsed = $lastOccurredAt === null || abs($now->diffInSeconds($lastOccurredAt)) <= 900;
        if ($isRecentOrUnparsed) {
            $normPreview = mb_strtolower(preg_replace('/\s+/', ' ', trim($messagePreview)) ?? '', 'UTF-8');
            $normLastBody = mb_strtolower(preg_replace('/\s+/', ' ', trim((string) ($last['body'] ?? $last['text'] ?? ''))) ?? '', 'UTF-8');
            $matchesPreview = $normPreview !== ''
                && $normLastBody !== ''
                && (str_contains($normLastBody, mb_substr($normPreview, 0, 40, 'UTF-8'))
                    || str_contains($normPreview, mb_substr($normLastBody, 0, 40, 'UTF-8')));

            if ($messageVerified || $matchesPreview) {
                array_pop($outbound);
            }
        }

        return count($outbound);
    }

    protected function resolveDmNumberForStep(LinkedinCampaign $campaign, int $stepNumber): int
    {
        $dmSteps = $this->getDmSteps($campaign);

        foreach ($dmSteps as $idx => $step) {
            if ((int) ($step['step'] ?? 0) === $stepNumber) {
                return $idx + 1;
            }
        }

        $count = 0;
        foreach ($dmSteps as $step) {
            if ((int) ($step['step'] ?? 0) <= $stepNumber) {
                $count++;
            }
        }

        return max(1, $count);
    }

    /**
     * Build rendered DM step templates for Co-Pilot variant selection.
     *
     * @return array<int, array{step: int, label: string, body: string}>
     */
    protected function buildStepMessages(LinkedinCampaign $campaign, LinkedinCampaignRecipient $recipient, int $minStep = 0): array
    {
        $messages = [];
        $dmIndex = 0;

        foreach ($this->getDmSteps($campaign) as $step) {
            $dmIndex++;
            $stepNumber = (int) ($step['step'] ?? $dmIndex);

            if ($minStep > 0 && $stepNumber < $minStep) {
                continue;
            }

            $body = $this->renderStepMessage($step, $recipient);
            if ($body === '') {
                continue;
            }

            $messages[] = [
                'step' => $stepNumber,
                'label' => trim((string) ($step['label'] ?? "DM {$dmIndex}")),
                'body' => $body,
            ];
        }

        return $messages;
    }

    protected function recordMessageIfUnseen(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        string $direction,
        string $source,
        string $bodySnippet,
        ?int $step,
        Carbon $occurredAt
    ): bool {
        $cleaned = LinkedinOutreachMessage::stripSenderPrefix($bodySnippet);
        if ($cleaned === '') {
            return false;
        }

        $contentHash = LinkedinOutreachMessage::computeContentHash($cleaned);

        $exists = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', $direction)
            ->where('content_hash', $contentHash)
            ->exists();

        if ($exists) {
            return false;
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

        return true;
    }

    protected function countOutboundMessages(LinkedinCampaignRecipient $recipient): int
    {
        return LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_OUTBOUND)
            ->count();
    }

    /**
     * Detect whether a connect note was already sent (via connect_sent_at, a reconciled step<=1 message,
     * or the first outbound message in scraped thread_messages) so already-connected recipients do not
     * miscount a historical invite note as a prior DM.
     *
     * @param  array<int, mixed>  $threadMessages
     */
    /**
     * @return array<string, mixed>|null
     */
    protected function findConnectStep(LinkedinCampaign $campaign): ?array
    {
        foreach ($this->sortedSteps($campaign) as $step) {
            if ($this->normalizeStepAction((string) ($step['action'] ?? '')) === 'connect') {
                return $step;
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $threadMessages
     */
    protected function hasConnectNoteEvidence(
        LinkedinCampaign $campaign,
        LinkedinCampaignRecipient $recipient,
        array $threadMessages = []
    ): bool {
        if ($recipient->connect_sent_at !== null) {
            return true;
        }

        $connectStep = $this->findConnectStep($campaign);
        if ($connectStep === null) {
            return false;
        }

        $connectStepNumber = max(1, (int) ($connectStep['step'] ?? 1));

        $hasStoredNote = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_OUTBOUND)
            ->where('step', '<=', $connectStepNumber)
            ->exists();

        if ($hasStoredNote) {
            return true;
        }

        foreach ($threadMessages as $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $direction = strtolower(trim((string) ($msg['direction'] ?? 'outbound')));
            if ($direction !== LinkedinOutreachMessage::DIRECTION_OUTBOUND) {
                continue;
            }
            if (isset($msg['step']) && is_numeric($msg['step']) && (int) $msg['step'] > $connectStepNumber) {
                return false;
            }

            return $this->looksLikeConnectNoteMessage((string) ($msg['body'] ?? $msg['text'] ?? ''));
        }

        return false;
    }

    protected function looksLikePostConnectDmMessage(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        $head = mb_substr($trimmed, 0, 180, 'UTF-8');
        $normalizedHead = trim((string) preg_replace('/\s+/', ' ', mb_strtolower($head, 'UTF-8')));

        return preg_match('/\b(?:thanks?\s+for\s+connecting|thank\s+you\s+for\s+connecting|thanks?\s+for\s+accepting|great\s+to\s+connect|great\s+to\s+be\s+connected|appreciate\s+(?:the\s+connection|you\s+connecting)|glad\s+we\s+connected|nice\s+to\s+connect|if\s+we\s+could)\b/i', $normalizedHead) === 1;
    }

    protected function looksLikeConnectNoteMessage(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        if ($this->looksLikePostConnectDmMessage($trimmed)) {
            return false;
        }

        $head = mb_substr($trimmed, 0, 350, 'UTF-8');

        return preg_match('/\b(?:would love to connect|love to connect|mind if i connect|glad to connect|happy to connect|open to connect(?:ing)?|worth connecting|would be good to connect|good to connect|figured we should connect|wanted to stay connected|let[\'\x{2019}]?s connect|wanted to connect|want to connect|looking forward to connecting|reaching out so i can send|connecting to share|connect with you|just commented on your post|saw your post|saw you(?:\'re|\x{2019}re)?\s+(?:lead|run|driving)|saw what you(?:\'re|\x{2019}re)?\s+building|following your\s+(?:tech\s+)?leadership|noticed your\s+(?:ops|tech|procurement)?\s*(?:role|leadership))\b/iu', $head) === 1;
    }

    protected function matchesStoredConnectNote(LinkedinCampaignRecipient $recipient, string $cleanSnippet): bool
    {
        $meta = is_array($recipient->metadata) ? $recipient->metadata : [];
        $storedNote = trim((string) ($meta['connect_note'] ?? ''));
        if ($storedNote === '') {
            return false;
        }

        return $this->matchesAnyNormalizedBody([$cleanSnippet], [$storedNote]);
    }

    protected function hasSubstantiveInboxSnippet(string $snippet): bool
    {
        $trimmed = trim($snippet);
        if ($trimmed === '') {
            return false;
        }

        // Require at least one letter, digit, or emoji so Messenger/IG UI dots ("·", "•")
        // and separator punctuation never register as inbound replies or outbound messages.
        return preg_match('/[\p{L}\p{N}\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $trimmed) === 1;
    }

    protected function isParticipantNameOnlySnippet(
        LinkedinCampaignRecipient $recipient,
        string $snippet,
        string $participantName = ''
    ): bool {
        if (str_contains($snippet, '?') || str_contains($snippet, '!')) {
            return false;
        }

        $normSnippet = $this->normalizeParticipantName($snippet);
        if ($normSnippet === null) {
            return false;
        }

        $snippetWords = array_values(array_filter(explode(' ', $normSnippet)));
        if (count($snippetWords) > 8) {
            return false;
        }

        $lead = $this->resolveLead($recipient);
        $person = $this->resolvePerson($recipient, $lead);
        $org = $lead?->organization ?? $person?->organization;

        $personFullName = trim((string) (($person?->first_name ?? '').' '.($person?->last_name ?? '')));
        $handleText = str_replace(['-', '_', '.'], ' ', (string) ($recipient->resolvedNormalizedHandle() ?? ''));

        $identityCandidates = array_filter([
            $participantName,
            $personFullName,
            $org?->name,
            $handleText,
        ], static fn ($val): bool => is_string($val) && trim($val) !== '');

        $stopwords = [
            'team', 'dental', 'dentistry', 'orthodontics', 'orthodontic', 'clinic', 'surgery',
            'practice', 'center', 'centre', 'studio', 'office', 'group', 'associates', 'family',
            'cosmetic', 'implant', 'implants', 'care', 'dds', 'dmd', 'llc', 'inc', 'ltd', 'pllc',
            'pc', 'dr', 'the', 'and', 'of', 'at',
        ];
        $distinctiveSnippetTokens = array_values(array_filter(
            $snippetWords,
            static fn (string $token): bool => strlen($token) >= 3 && ! in_array($token, $stopwords, true)
        ));

        foreach ($identityCandidates as $candidate) {
            $normCandidate = $this->normalizeParticipantName((string) $candidate);
            if ($normCandidate === null) {
                continue;
            }
            if ($normSnippet === $normCandidate) {
                return true;
            }
            if (count($distinctiveSnippetTokens) >= 2) {
                $candidateWords = array_values(array_filter(explode(' ', $normCandidate)));
                $distinctiveCandidateTokens = array_values(array_filter(
                    $candidateWords,
                    static fn (string $token): bool => strlen($token) >= 3 && ! in_array($token, $stopwords, true)
                ));
                if (
                    count($distinctiveCandidateTokens) >= 2
                    && empty(array_diff($distinctiveSnippetTokens, $distinctiveCandidateTokens))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function isOutboundEchoSnippet(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        string $snippet
    ): bool {
        $candidates = [$snippet];
        $withoutColonPrefix = trim((string) preg_replace('/^\s*[^:\n]{1,60}:\s*/u', '', trim($snippet)));
        if ($withoutColonPrefix !== '' && $withoutColonPrefix !== $snippet) {
            $candidates[] = $withoutColonPrefix;
        }

        $outboundBodies = $this->collectOutboundBodies($recipient, $campaign, includeFutureSteps: true);

        return $this->matchesAnyNormalizedBody($candidates, $outboundBodies);
    }

    protected function isAlreadyRecordedOutboundSnippet(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        string $cleanSnippet
    ): bool {
        $outboundBodies = $this->collectOutboundBodies($recipient, $campaign, includeFutureSteps: false);

        return $this->matchesAnyNormalizedBody([$cleanSnippet], $outboundBodies);
    }

    /**
     * @return array<int, string>
     */
    protected function collectOutboundBodies(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        bool $includeFutureSteps
    ): array {
        $outboundBodies = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_OUTBOUND)
            ->pluck('body_snippet')
            ->all();

        // Also include historical sent_text/message_body from prior events so template edits
        // after connect_sent don't cause inbox_sync to misclassify a connect note as a DM.
        $sentEvents = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->whereIn('action', [
                LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                LinkedinOutreachEvent::ACTION_DM_SENT,
            ])
            ->get(['payload']);

        foreach ($sentEvents as $event) {
            if (! is_array($event->payload)) {
                continue;
            }
            foreach (['sent_text', 'message_body', 'snippet'] as $key) {
                $val = trim((string) ($event->payload[$key] ?? ''));
                if ($val !== '') {
                    $outboundBodies[] = $val;
                }
            }
        }

        $currentStep = (int) $recipient->current_step;
        $connectStep = $this->findConnectStep($campaign);
        $connectStepNum = $connectStep !== null ? max(1, (int) ($connectStep['step'] ?? 1)) : null;
        foreach ($this->sortedSteps($campaign) as $step) {
            $stepNumber = (int) ($step['step'] ?? 0);
            $isSentStep = $stepNumber > 0 && (
                $stepNumber <= $currentStep
                || ($connectStepNum !== null && $stepNumber === $connectStepNum && $recipient->connect_sent_at !== null)
            );
            if (! $includeFutureSteps && ! $isSentStep) {
                continue;
            }
            $rendered = $this->renderStepMessage($step, $recipient);
            if ($rendered !== '') {
                $outboundBodies[] = $rendered;
            }
        }

        return $outboundBodies;
    }

    /**
     * @param  array<int, string>  $candidates
     * @param  array<int, string>  $referenceBodies
     */
    protected function matchesAnyNormalizedBody(array $candidates, array $referenceBodies): bool
    {
        $normalizedCandidates = [];
        foreach ($candidates as $candidate) {
            $norm = LinkedinOutreachMessage::normalizeForHash($candidate);
            if (mb_strlen($norm, 'UTF-8') >= 20) {
                $normalizedCandidates[] = $norm;
            }
        }

        if (empty($normalizedCandidates)) {
            return false;
        }

        foreach ($referenceBodies as $referenceBody) {
            $normRef = LinkedinOutreachMessage::normalizeForHash((string) $referenceBody);
            if (mb_strlen($normRef, 'UTF-8') < 20) {
                continue;
            }

            foreach ($normalizedCandidates as $normCandidate) {
                if (
                    $normRef === $normCandidate
                    || (mb_strlen($normCandidate, 'UTF-8') >= 24 && str_starts_with($normRef, $normCandidate))
                    || (mb_strlen($normRef, 'UTF-8') >= 24 && str_starts_with($normCandidate, $normRef))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function isLeadInStopOutreachStage(Lead $lead): bool
    {
        if ($lead->converted_at !== null) {
            return true;
        }

        $stageName = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
        if ($stageName === '') {
            return false;
        }

        foreach (self::STOP_OUTREACH_STAGE_KEYWORDS as $keyword) {
            if (str_contains($stageName, $keyword)) {
                return true;
            }
        }

        return false;
    }

    public function syncLeadStageForOutreachEvent(
        LinkedinCampaignRecipient $recipient,
        string $eventType,
        int $dmNumber = 0
    ): ?string {
        $lead = $this->resolveLead($recipient);

        if (! $lead) {
            return null;
        }

        $pipeline = $lead->pipeline_id
            ? Pipeline::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->pipeline_id)
            : Pipeline::withoutGlobalScope(BelongsToTeamsScope::class)->where('model', Lead::class)->first();

        if (! $pipeline) {
            return $lead->pipelineStage?->name;
        }

        $stages = PipelineStage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('pipeline_id', $pipeline->id)
            ->orderBy('order', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($stages->isEmpty()) {
            return $lead->pipelineStage?->name;
        }

        $keywords = match ($eventType) {
            'connect_sent' => ['connect sent', 'connection request sent', 'connection request'],
            'connected' => ['connected', 'connected / dm sent'],
            'dm_sent' => array_filter([
                $dmNumber > 0 ? "dm {$dmNumber} sent" : null,
                'connected / dm sent',
                'dm sent',
            ]),
            'sequence_complete' => ['sequence complete', 'connected / dm sent', 'dm sent'],
            'replied' => ['replied / qualifying', 'replied', 'connected / dm sent', 'connected'],
            'closed_warm' => ['nurture / timing', 'closed warm', 'warm', 'engaged / qualified', 'engaged', 'qualified'],
            'closed_cold' => ['not interested', 'closed cold', 'closed lost', 'lost', 'disqualified', 'do not contact'],
            default => [],
        };

        $targetStage = null;
        foreach ($keywords as $keyword) {
            // Prefer the highest-order matching stage so legacy order=0 duplicates do not shadow active stages.
            $match = $stages->last(
                fn (PipelineStage $stage): bool => strtolower(trim((string) $stage->name)) === $keyword
            ) ?? $stages->last(
                fn (PipelineStage $stage): bool => str_contains(strtolower((string) $stage->name), $keyword)
            );

            if ($match) {
                $targetStage = $match;
                break;
            }
        }

        if (! $targetStage) {
            return $lead->pipelineStage?->name;
        }

        $currentRank = $stages->search(fn (PipelineStage $s): bool => (int) $s->id === (int) $lead->pipeline_stage_id);
        $targetRank = $stages->search(fn (PipelineStage $s): bool => (int) $s->id === (int) $targetStage->id);

        if ($currentRank === false || ($targetRank !== false && $targetRank > $currentRank)) {
            $lead->update([
                'pipeline_id' => $targetStage->pipeline_id,
                'pipeline_stage_id' => $targetStage->id,
                'pipeline_stage_order' => $targetStage->order,
            ]);

            return $targetStage->name;
        }

        return $lead->pipelineStage?->name;
    }

    /**
     * Explicitly move a Lead to an operator-chosen pipeline stage (allowing forward, lateral, or
     * backward transitions) and auto-schedule a 21-day follow-up Task when moved to Nurture / Timing.
     */
    protected function applyExplicitLeadStage(
        LinkedinCampaignRecipient $recipient,
        string $requestedStageName,
        Carbon $now
    ): ?string {
        $lead = $this->resolveLead($recipient);
        if (! $lead || trim($requestedStageName) === '') {
            return $lead?->pipelineStage?->name;
        }

        $pipeline = $lead->pipeline_id
            ? Pipeline::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->pipeline_id)
            : Pipeline::withoutGlobalScope(BelongsToTeamsScope::class)->where('model', Lead::class)->first();

        if (! $pipeline) {
            return $lead->pipelineStage?->name;
        }

        $stages = PipelineStage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('pipeline_id', $pipeline->id)
            ->orderBy('order', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $needle = strtolower(trim($requestedStageName));
        $targetStage = $stages->last(
            fn (PipelineStage $s): bool => strtolower(trim((string) $s->name)) === $needle
        ) ?? $stages->last(
            fn (PipelineStage $s): bool => str_contains(strtolower(trim((string) $s->name)), $needle)
        );

        if (! $targetStage) {
            return $lead->pipelineStage?->name;
        }

        $lead->update([
            'pipeline_id' => $targetStage->pipeline_id,
            'pipeline_stage_id' => $targetStage->id,
            'pipeline_stage_order' => $targetStage->order,
        ]);

        if (str_contains(strtolower((string) $targetStage->name), 'nurture')) {
            try {
                if (Schema::hasTable(config('laravel-crm.db_table_prefix', 'crm_').'tasks')) {
                    $existingOpen = Task::withoutGlobalScope(BelongsToTeamsScope::class)
                        ->where('taskable_type', $lead->getMorphClass())
                        ->where('taskable_id', $lead->id)
                        ->whereNull('completed_at')
                        ->where('name', 'like', '%Nurture / Timing%')
                        ->exists();

                    if (! $existingOpen) {
                        Task::create([
                            'external_id' => (string) Uuid::uuid4(),
                            'team_id' => $lead->team_id,
                            'name' => 'Follow up with '.trim((string) ($lead->title ?: 'Lead')).' (Nurture / Timing check-in)',
                            'description' => 'Scheduled automatically when lead was moved to Nurture / Timing. Draft a fresh check-in message.',
                            'due_at' => $now->copy()->addDays(21),
                            'taskable_type' => $lead->getMorphClass(),
                            'taskable_id' => $lead->id,
                            'user_owner_id' => $lead->user_owner_id ?? 1,
                            'user_assigned_id' => $lead->user_owner_id ?? 1,
                            'user_created_id' => $lead->user_owner_id ?? 1,
                        ]);
                    }
                }
            } catch (Throwable) {
                // Non-fatal in minimal test schemas.
            }
        }

        return $targetStage->name;
    }

    /**
     * Record a blocked/unreachable social channel on the Lead, persist any discovered contacts,
     * auto-rotate to the next reachable channel (including any email on file), and create/update
     * a deduped Sales Nav Lookup task whenever the lead has no LinkedIn decision-maker or hits a dead end.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function handleChannelUnreachable(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        string $errorCode,
        string $errorMessage,
        array $metadata,
        Carbon $now,
        int $failures = 1
    ): void {
        try {
            $lead = $this->resolveLead($recipient);
            if (! $lead) {
                return;
            }

            $sourcePlatform = $campaign->effectivePlatform();
            $this->recordBlockedChannel($lead, $sourcePlatform, $errorCode, $errorMessage, $campaign->id, $failures, $now);

            $waterfallResult = $this->applyDiscoveredContactsAndWaterfall(
                $recipient,
                $campaign,
                $metadata,
                $now,
                true,
                $errorMessage !== '' ? $errorMessage : $errorCode
            );

            $lead->refresh();
            $lead->loadMissing(['person.emails', 'person.phones', 'emails', 'organization']);

            $hasLinkedin = (bool) $lead->profileUrlForPlatform(LinkedinCampaign::PLATFORM_LINKEDIN);
            $rotatedTo = $waterfallResult['rotated_to'] ?? null;

            if ($rotatedTo === null || ! $hasLinkedin) {
                $this->ensureSalesNavLookupTask($lead, $campaign, $sourcePlatform, $errorCode, $waterfallResult, $now);
            }
        } catch (Throwable) {
            // Non-fatal in minimal test schemas.
        }
    }

    protected function recordBlockedChannel(
        Lead $lead,
        string $platform,
        string $reason,
        string $message,
        int $campaignId,
        int $failures,
        Carbon $now
    ): void {
        if (! Schema::hasColumn($lead->getTable(), 'channel_reachability')) {
            return;
        }

        $reachability = is_array($lead->channel_reachability) ? $lead->channel_reachability : [];
        $existing = is_array($reachability[$platform] ?? null) ? $reachability[$platform] : [];
        $reachability[$platform] = [
            'status' => 'blocked',
            'reason' => $reason,
            'message' => $message,
            'failures' => max($failures, (int) ($existing['failures'] ?? 0) + 1),
            'blocked_at' => $now->toIso8601String(),
            'campaign_id' => $campaignId,
        ];

        $lead->forceFill(['channel_reachability' => $reachability])->saveQuietly();
    }

    /**
     * Safely enrich a Lead's Person/Organization with passively scraped social Page contact
     * channels (Email, Instagram, WhatsApp/Phone, Website) without overwriting existing values,
     * and optionally waterfall unmessageable social leads into the next reachable channel campaign.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{rotated_to: ?string, target_campaign: ?string, target_profile: ?string}
     */
    protected function applyDiscoveredContactsAndWaterfall(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        array $metadata,
        Carbon $now,
        bool $triggerWaterfall,
        ?string $failureReason = null
    ): array {
        $result = [
            'rotated_to' => null,
            'target_campaign' => null,
            'target_profile' => null,
        ];

        try {
            $lead = $this->resolveLead($recipient);
            if (! $lead) {
                return $result;
            }
            $lead->loadMissing(['person.emails', 'person.phones', 'emails', 'organization']);
            $person = $lead->person;

            $contacts = is_array($metadata['discovered_contacts'] ?? null)
                ? $metadata['discovered_contacts']
                : [];

            $discoveredEmail = strtolower(trim((string) ($contacts['email'] ?? '')));
            $discoveredInstagram = trim((string) ($contacts['instagram'] ?? ''));
            $discoveredPhone = trim((string) ($contacts['phone'] ?? ''));
            $discoveredWebsite = trim((string) ($contacts['website'] ?? ''));

            if ($person) {
                if (
                    $discoveredEmail !== ''
                    && filter_var($discoveredEmail, FILTER_VALIDATE_EMAIL) !== false
                    && Schema::hasTable(config('laravel-crm.db_table_prefix', 'crm_').'emails')
                ) {
                    $hasEmail = $person->emails()->get()->contains(
                        fn ($row): bool => strtolower(trim((string) ($row->address ?? ''))) === $discoveredEmail
                    );
                    if (! $hasEmail) {
                        $person->emails()->create([
                            'external_id' => (string) Uuid::uuid4(),
                            'address' => $discoveredEmail,
                            'type' => 'work',
                            'primary' => $person->emails()->count() === 0,
                            'team_id' => $lead->team_id,
                        ]);
                    }
                }

                if (
                    $discoveredInstagram !== ''
                    && Schema::hasColumn($person->getTable(), 'instagram')
                    && trim((string) ($person->instagram ?? '')) === ''
                ) {
                    $person->forceFill(['instagram' => $discoveredInstagram])->saveQuietly();
                }

                if (
                    $discoveredPhone !== ''
                    && Schema::hasTable(config('laravel-crm.db_table_prefix', 'crm_').'phones')
                    && $person->phones()->count() === 0
                ) {
                    $person->phones()->create([
                        'external_id' => (string) Uuid::uuid4(),
                        'number' => $discoveredPhone,
                        'type' => 'work',
                        'primary' => true,
                        'team_id' => $lead->team_id,
                    ]);
                }
            }

            if (
                $discoveredWebsite !== ''
                && $lead->organization
                && Schema::hasColumn($lead->organization->getTable(), 'website')
                && trim((string) ($lead->organization->website ?? '')) === ''
            ) {
                $lead->organization->forceFill(['website' => $discoveredWebsite])->saveQuietly();
            }

            if (! $triggerWaterfall) {
                return $result;
            }

            $lead->refresh();
            $lead->loadMissing(['person.emails', 'emails']);

            $sourcePlatform = $campaign->effectivePlatform();
            $blockedPlatforms = array_keys($lead->blockedChannels());
            $blockedPlatforms[] = $sourcePlatform;

            $previouslyBlocked = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('lead_id', $lead->id)
                ->whereIn('status', [
                    LinkedinCampaignRecipient::STATUS_SKIPPED,
                    LinkedinCampaignRecipient::STATUS_FAILED,
                ])
                ->pluck('platform')
                ->filter()
                ->map(static fn ($p): string => strtolower(trim((string) $p)))
                ->all();

            $excludedPlatforms = array_unique(array_merge($blockedPlatforms, $previouslyBlocked));

            $emailAddr = $discoveredEmail !== ''
                ? $discoveredEmail
                : strtolower(trim((string) (
                    $lead->person?->emails?->first()?->address
                    ?? $lead->emails?->first()?->address
                    ?? ''
                )));

            $candidateOrder = [
                LinkedinCampaign::PLATFORM_INSTAGRAM => trim((string) ($lead->profileUrlForPlatform(LinkedinCampaign::PLATFORM_INSTAGRAM) ?: $discoveredInstagram)),
                LinkedinCampaign::PLATFORM_FACEBOOK => trim((string) ($lead->profileUrlForPlatform(LinkedinCampaign::PLATFORM_FACEBOOK) ?: '')),
                LinkedinCampaign::PLATFORM_LINKEDIN => trim((string) ($lead->profileUrlForPlatform(LinkedinCampaign::PLATFORM_LINKEDIN) ?: '')),
                LinkedinCampaign::PLATFORM_EMAIL => filter_var($emailAddr, FILTER_VALIDATE_EMAIL) !== false ? $emailAddr : '',
            ];

            foreach ($candidateOrder as $targetPlatform => $targetProfile) {
                if ($targetProfile === '' || in_array($targetPlatform, $excludedPlatforms, true)) {
                    continue;
                }

                $normalized = LinkedinCampaignRecipient::normalizeProfileUrl($targetPlatform, $targetProfile);
                if (! $normalized) {
                    continue;
                }

                $fallbackCampaign = $this->teamCampaignsQuery($campaign->team_id)
                    ->where('platform', $targetPlatform)
                    ->where('status', LinkedinCampaign::STATUS_ACTIVE)
                    ->orderByDesc('priority')
                    ->orderBy('id')
                    ->first();

                if (! $fallbackCampaign) {
                    continue;
                }

                $alreadyEnrolled = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('linkedin_campaign_id', $fallbackCampaign->id)
                    ->where(function ($q) use ($lead, $normalized) {
                        $q->where('lead_id', $lead->id)
                            ->orWhere('normalized_handle', $normalized);
                    })
                    ->exists();

                if (! $alreadyEnrolled) {
                    LinkedinCampaignRecipient::create([
                        'external_id' => (string) Uuid::uuid4(),
                        'team_id' => $fallbackCampaign->team_id,
                        'linkedin_campaign_id' => $fallbackCampaign->id,
                        'lead_id' => $lead->id,
                        'person_id' => $lead->person_id,
                        'platform' => $targetPlatform,
                        'profile_url' => $targetProfile,
                        'normalized_handle' => $normalized,
                        'linkedin_url' => $targetPlatform === LinkedinCampaign::PLATFORM_LINKEDIN ? $targetProfile : '',
                        'normalized_linkedin_slug' => $targetPlatform === LinkedinCampaign::PLATFORM_LINKEDIN ? $normalized : null,
                        'personalized_opener' => $recipient->personalized_opener,
                        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
                        'current_step' => 0,
                        'next_action_at' => $now,
                        'metadata' => [
                            'waterfalled_from_campaign_id' => $campaign->id,
                            'waterfalled_from_platform' => $sourcePlatform,
                            'waterfalled_reason' => $failureReason ?: 'cannot_message',
                            'waterfalled_at' => $now->toIso8601String(),
                        ],
                    ]);
                    $fallbackCampaign->increment('total_recipients');

                    $platformLabel = ucfirst($sourcePlatform);
                    $noteContent = "[{$campaign->name}] {$platformLabel} unavailable ({$failureReason}). Auto-waterfalled lead to {$targetPlatform} campaign \"{$fallbackCampaign->name}\" ({$targetProfile}).";
                    $this->logCrmNoteAndActivity($recipient, $campaign, $noteContent, $now);
                }

                $result = [
                    'rotated_to' => $targetPlatform,
                    'target_campaign' => $fallbackCampaign->name,
                    'target_profile' => $targetProfile,
                ];

                break;
            }
        } catch (Throwable) {
            // Non-fatal in minimal test schemas.
        }

        return $result;
    }

    /**
     * Create or update a deduped founder task with a pre-filled Sales Navigator search URL
     * when a lead hits blocked social channels and lacks a LinkedIn decision-maker or fallback.
     *
     * @param  array{rotated_to: ?string, target_campaign: ?string, target_profile: ?string}  $waterfallResult
     */
    protected function ensureSalesNavLookupTask(
        Lead $lead,
        LinkedinCampaign $campaign,
        string $sourcePlatform,
        string $errorCode,
        array $waterfallResult,
        Carbon $now
    ): void {
        if (! Schema::hasTable(config('laravel-crm.db_table_prefix', 'crm_').'tasks')) {
            return;
        }

        $companyName = trim((string) ($lead->organization?->name ?? ''));
        $label = $companyName !== '' ? $companyName : trim((string) ($lead->title ?: "Lead #{$lead->id}"));
        $taskName = self::SALES_NAV_TASK_PREFIX." Find key person — {$label}";

        $blockedSummary = collect($lead->blockedChannels())
            ->map(static fn (array $info, string $plat): string => ucfirst($plat).' ('.($info['reason'] ?? 'blocked').')')
            ->values()
            ->implode(', ');

        if ($blockedSummary === '') {
            $blockedSummary = ucfirst($sourcePlatform)." ({$errorCode})";
        }

        $rotationSummary = $waterfallResult['rotated_to'] !== null
            ? "Auto-rotated to {$waterfallResult['rotated_to']} campaign \"{$waterfallResult['target_campaign']}\" ({$waterfallResult['target_profile']})."
            : 'No reachable fallback campaign/channel available — outreach paused until key person is associated.';

        $emailOnFile = trim((string) (
            $lead->person?->emails?->first()?->address
            ?? $lead->emails?->first()?->address
            ?? ''
        ));
        $websiteOnFile = trim((string) ($lead->organization?->website ?? $lead->website ?? ''));

        $salesNavQuery = trim($label.' Founder OR Managing Director OR Owner');
        $salesNavUrl = 'https://www.linkedin.com/sales/search/people?keywords='.rawurlencode($salesNavQuery);

        $lines = [
            "Blocked channels: {$blockedSummary}",
            "Fallback status: {$rotationSummary}",
            "Source campaign: {$campaign->name}",
        ];
        if ($emailOnFile !== '') {
            $lines[] = "Email on file: {$emailOnFile}";
        }
        if ($websiteOnFile !== '') {
            $lines[] = "Website: {$websiteOnFile}";
        }
        $lines[] = "Sales Navigator search: {$salesNavUrl}";
        $lines[] = 'Next step: Find the key decision-maker on Sales Navigator and add their LinkedIn URL/email to this Lead to auto-close this task and resume outreach.';

        $description = implode("\n", $lines);

        $existingTask = Task::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('taskable_type', $lead->getMorphClass())
            ->where('taskable_id', $lead->id)
            ->whereNull('completed_at')
            ->where('name', 'like', self::SALES_NAV_TASK_PREFIX.'%')
            ->first();

        if ($existingTask) {
            $existingTask->update(['description' => $description]);

            return;
        }

        Task::create([
            'external_id' => (string) Uuid::uuid4(),
            'team_id' => $lead->team_id,
            'name' => $taskName,
            'description' => $description,
            'due_at' => $now->copy()->addDay(),
            'taskable_type' => $lead->getMorphClass(),
            'taskable_id' => $lead->id,
            'user_owner_id' => $lead->user_owner_id ?? 1,
            'user_assigned_id' => $lead->user_owner_id ?? 1,
            'user_created_id' => $lead->user_owner_id ?? 1,
        ]);
    }

    /**
     * When a founder associates a LinkedIn profile with a Lead that has an open Sales Nav Lookup task,
     * auto-complete the task and enroll the Lead into the highest-priority active LinkedIn campaign.
     */
    public function resolveSalesNavLookupIfReady(?Lead $lead): bool
    {
        if (! $lead) {
            return false;
        }

        $lead->loadMissing('person');
        $linkedinUrl = $lead->profileUrlForPlatform(LinkedinCampaign::PLATFORM_LINKEDIN);
        if (! $linkedinUrl || $lead->isChannelBlocked(LinkedinCampaign::PLATFORM_LINKEDIN)) {
            return false;
        }

        if (! Schema::hasTable(config('laravel-crm.db_table_prefix', 'crm_').'tasks')) {
            return false;
        }

        $openTasks = Task::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('taskable_type', $lead->getMorphClass())
            ->where('taskable_id', $lead->id)
            ->whereNull('completed_at')
            ->where('name', 'like', self::SALES_NAV_TASK_PREFIX.'%')
            ->get();

        if ($openTasks->isEmpty()) {
            return false;
        }

        $now = now();
        foreach ($openTasks as $task) {
            $task->update(['completed_at' => $now]);
        }

        $linkedinCampaign = $this->teamCampaignsQuery($lead->team_id)
            ->where('platform', LinkedinCampaign::PLATFORM_LINKEDIN)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->orderByDesc('priority')
            ->orderBy('id')
            ->first();

        if ($linkedinCampaign) {
            $this->enrollLeads($linkedinCampaign, collect([$lead]));
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getFirstDmStep(LinkedinCampaign $campaign): ?array
    {
        foreach ($this->sortedSteps($campaign) as $step) {
            $action = strtolower((string) ($step['action'] ?? ''));

            if (in_array($action, ['dm', 'follow_up', 'message'], true)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function sortedSteps(LinkedinCampaign $campaign): array
    {
        $steps = is_array($campaign->sequence_steps) ? $campaign->sequence_steps : [];

        usort($steps, static fn (array $a, array $b): int => ((int) ($a['step'] ?? 0)) <=> ((int) ($b['step'] ?? 0)));

        return $steps;
    }

    /**
     * Compute the next_action_at timestamp for a sequence step, supporting
     * minute-range jitter (delay_minutes_min/max), hour-range jitter (delay_hours_min/max),
     * or standard delay_hours + campaign jitter.
     *
     * @param  array<string, mixed>  $nextStep
     */
    protected function computeNextStepAt(LinkedinCampaign $campaign, array $nextStep, Carbon $now): Carbon
    {
        if (isset($nextStep['delay_minutes_min']) || isset($nextStep['delay_minutes_max'])) {
            $min = max(0, (int) ($nextStep['delay_minutes_min'] ?? $nextStep['delay_minutes_max'] ?? 0));
            $max = max($min, (int) ($nextStep['delay_minutes_max'] ?? $min));
            $minutes = $max > $min ? random_int($min, $max) : $min;

            return $now->copy()->addMinutes($minutes);
        }

        if (isset($nextStep['delay_hours_min']) || isset($nextStep['delay_hours_max'])) {
            $minHours = max(0, (int) ($nextStep['delay_hours_min'] ?? $nextStep['delay_hours_max'] ?? 4));
            $maxHours = max($minHours, (int) ($nextStep['delay_hours_max'] ?? $minHours));
            $minutes = $maxHours > $minHours ? random_int($minHours * 60, $maxHours * 60) : ($minHours * 60);

            return $now->copy()->addMinutes($minutes);
        }

        $delayHours = (int) ($nextStep['delay_hours'] ?? 24);
        $jitterSeconds = $this->computeJitterSeconds($campaign);

        return $now->copy()->addHours($delayHours)->addSeconds($jitterSeconds);
    }

    /**
     * @param  array<string, mixed>  $step
     */
    protected function renderStepMessage(array $step, LinkedinCampaignRecipient $recipient): string
    {
        $action = $this->normalizeStepAction((string) ($step['action'] ?? 'connect'));
        $meta = is_array($recipient->metadata) ? $recipient->metadata : [];
        $platform = strtolower((string) ($recipient->platform ?: $recipient->campaign?->effectivePlatform() ?: LinkedinCampaign::PLATFORM_LINKEDIN));

        if ($action === 'comment' && ! empty($meta['comment_draft'])) {
            $draft = trim((string) $meta['comment_draft']);

            return $platform === LinkedinCampaign::PLATFORM_X
                ? OpportunityCampaignEnrollmentService::sanitizeXReplyCopy($draft)
                : $draft;
        }

        if ($action === 'connect' && ! empty($meta['connect_note'])) {
            return trim((string) $meta['connect_note']);
        }

        $templateId = $step['template_id'] ?? null;

        if ($templateId) {
            $template = LinkedinTemplate::withoutGlobalScope(BelongsToTeamsScope::class)->find($templateId);

            if ($template) {
                $rendered = $this->messageRenderer->render($template, $recipient);

                return ($action === 'comment' && $platform === LinkedinCampaign::PLATFORM_X)
                    ? OpportunityCampaignEnrollmentService::sanitizeXReplyCopy($rendered)
                    : $rendered;
            }
        }

        $inlineBody = (string) ($step['body'] ?? '');
        if ($inlineBody !== '') {
            $type = ($action === 'connect')
                ? LinkedinTemplate::TYPE_CONNECT_NOTE
                : LinkedinTemplate::TYPE_DM;

            $rendered = $this->messageRenderer->renderBody(
                $inlineBody,
                $this->messageRenderer->extractVariables($recipient),
                $type,
                $this->messageRenderer->seedForRecipient($recipient, (string) ($step['step'] ?? '0'))
            )['body'];

            return ($action === 'comment' && $platform === LinkedinCampaign::PLATFORM_X)
                ? OpportunityCampaignEnrollmentService::sanitizeXReplyCopy($rendered)
                : $rendered;
        }

        if ($action === 'dm' && ! empty($meta['dm_draft'])) {
            return trim((string) $meta['dm_draft']);
        }

        return '';
    }

    public function normalizeStepAction(string $rawAction): string
    {
        $action = strtolower(trim($rawAction));

        return match ($action) {
            'connect', 'connect_note', 'connection_request' => 'connect',
            'dm', 'follow_up', 'message' => 'dm',
            'follow' => 'follow',
            'like_posts', 'like', 'likes' => 'like_posts',
            'comment' => 'comment',
            default => $action,
        };
    }

    /**
     * @param  array<int, string>|null  $platforms
     * @return array<int, string>
     */
    protected function normalizePlatformsFilter(?array $platforms): array
    {
        if (empty($platforms)) {
            return [];
        }

        $normalized = [];
        foreach ($platforms as $platform) {
            $p = strtolower(trim((string) $platform));
            if ($p !== '' && in_array($p, LinkedinCampaign::PLATFORMS, true)) {
                $normalized[] = $p;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    protected function buildActionConfig(array $step): array
    {
        $action = $this->normalizeStepAction((string) ($step['action'] ?? 'connect'));
        $config = [];

        if ($action === 'like_posts') {
            $config['like_count'] = max(1, (int) ($step['count'] ?? $step['like_count'] ?? 3));
        }

        if ($action === 'connect' && ! empty($step['fallback_to_follow'])) {
            $config['fallback_to_follow'] = true;
        }

        if ($action === 'comment') {
            if (! empty($step['tone'])) {
                $config['tone'] = (string) $step['tone'];
            }
            if (! empty($step['prompt_hint'])) {
                $config['prompt_hint'] = (string) $step['prompt_hint'];
            }
            if (! empty($step['wait_for_reply'])) {
                $config['wait_for_reply'] = true;
            }
            if (! empty($step['reply_to_comment'])) {
                $config['reply_to_comment'] = true;
            }
            if (array_key_exists('also_like', $step)) {
                $config['also_like'] = (bool) $step['also_like'];
            }
        }

        return $config;
    }

    protected function platformDisplayName(string $platform): string
    {
        return match (strtolower(trim($platform))) {
            LinkedinCampaign::PLATFORM_SKOOL => 'Skool',
            LinkedinCampaign::PLATFORM_X => 'X',
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'Instagram',
            LinkedinCampaign::PLATFORM_FACEBOOK => 'Facebook',
            LinkedinCampaign::PLATFORM_REDDIT => 'Reddit',
            default => 'LinkedIn',
        };
    }

    protected function normalizeHandleForPlatform(string $platform, string $value): ?string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            return $this->normalizeSlug($trimmed);
        }

        return LinkedinCampaignRecipient::normalizeProfileUrl($platform, $trimmed);
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function resolveRecipientNames(LinkedinCampaignRecipient $recipient, ?Lead $lead = null): array
    {
        $lead ??= $this->resolveLead($recipient);
        $person = $this->resolvePerson($recipient, $lead);
        $organization = $lead?->organization ?? $person?->organization;

        return [
            trim((string) ($person?->name ?? '')),
            trim((string) ($organization?->name ?? '')),
        ];
    }

    protected function computeJitterSeconds(LinkedinCampaign $campaign): int
    {
        $min = max(0, (int) $campaign->min_delay_seconds);
        $max = max($min, (int) $campaign->max_delay_seconds);

        return $min === $max ? $min : random_int($min, $max);
    }

    protected function logLegacyNoteOnly(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        string $content,
        Carbon $notedAt
    ): void {
        $lead = $this->resolveLead($recipient);
        $person = $this->resolvePerson($recipient, $lead);
        $target = $lead ?? $person;

        if (! $target) {
            return;
        }

        $target->notes()->create([
            'external_id' => Uuid::uuid4()->toString(),
            'content' => $content,
            'noted_at' => $notedAt,
            'team_id' => $recipient->team_id ?? $campaign->team_id,
        ]);
    }

    protected function logCrmNoteAndActivity(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        string $content,
        Carbon $notedAt
    ): void {
        $lead = $this->resolveLead($recipient);
        $person = $this->resolvePerson($recipient, $lead);
        $target = $lead ?? $person;

        if (! $target) {
            return;
        }

        $note = $target->notes()->create([
            'external_id' => Uuid::uuid4()->toString(),
            'content' => $content,
            'noted_at' => $notedAt,
            'team_id' => $recipient->team_id ?? $campaign->team_id,
        ]);

        $causeableType = auth()->user()
            ? auth()->user()->getMorphClass()
            : (config('auth.providers.users.model')
                ?? (class_exists('VentureDrake\LaravelCrm\Tests\Stubs\User')
                    ? 'VentureDrake\LaravelCrm\Tests\Stubs\User'
                    : 'App\Models\User'));

        $causeableId = auth()->id() ?: ($campaign->user_owner_id ?: ($target->user_owner_id ?? 1));

        $target->activities()->create([
            'causeable_type' => $causeableType,
            'causeable_id' => $causeableId,
            'timelineable_type' => $target->getMorphClass(),
            'timelineable_id' => $target->id,
            'recordable_type' => $note->getMorphClass(),
            'recordable_id' => $note->id,
            'team_id' => $recipient->team_id ?? $campaign->team_id,
        ]);
    }

    protected function normalizeSlug(string $value): ?string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (str_contains($trimmed, '/') || str_contains(strtolower($trimmed), 'linkedin.com')) {
            return LinkedinCampaignRecipient::normalizeLinkedinUrl($trimmed);
        }

        return strtolower(rawurldecode($trimmed));
    }

    protected function resolveCampaign(LinkedinCampaignRecipient $recipient): LinkedinCampaign
    {
        return LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->findOrFail($recipient->linkedin_campaign_id);
    }

    protected function resolveLead(LinkedinCampaignRecipient $recipient): ?Lead
    {
        if (! $recipient->lead_id) {
            return null;
        }

        return Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with(['person', 'organization', 'pipelineStage'])
            ->find($recipient->lead_id);
    }

    protected function resolvePerson(LinkedinCampaignRecipient $recipient, ?Lead $lead = null): ?Person
    {
        if ($recipient->person_id) {
            return Person::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with('organization')
                ->find($recipient->person_id);
        }

        return $lead?->person;
    }

    /**
     * Build the effective per-campaign limits and pacing metadata attached to every claimed task
     * so multi-campaign workers inherit the exact settings of each lead's campaign.
     *
     * @return array{
     *     daily_connect_limit: int,
     *     weekly_connect_limit: int,
     *     daily_dm_limit: int,
     *     weekly_dm_limit: ?int,
     *     daily_follow_limit: int,
     *     daily_like_limit: int,
     *     daily_comment_limit: int,
     *     min_delay_seconds: int,
     *     max_delay_seconds: int,
     *     warmup_enabled: bool,
     *     warmup_cap_percent: int
     * }
     */
    protected function buildCampaignTaskSettings(LinkedinCampaign $campaign): array
    {
        $minDelay = max(0, (int) $campaign->min_delay_seconds);
        $maxDelay = max($minDelay, (int) ($campaign->max_delay_seconds ?? $minDelay));

        return [
            'daily_connect_limit' => $campaign->effectiveLimit((int) $campaign->daily_connect_limit),
            'weekly_connect_limit' => $campaign->effectiveLimit((int) $campaign->weekly_connect_limit),
            'daily_dm_limit' => $campaign->effectiveLimit((int) $campaign->daily_dm_limit),
            'weekly_dm_limit' => $campaign->effectiveWeeklyDmLimit(),
            'daily_follow_limit' => $campaign->effectiveLimit((int) ($campaign->daily_follow_limit ?? 30)),
            'daily_like_limit' => $campaign->effectiveLimit((int) ($campaign->daily_like_limit ?? 60)),
            'daily_comment_limit' => $campaign->effectiveLimit((int) ($campaign->daily_comment_limit ?? 15)),
            'min_delay_seconds' => $minDelay,
            'max_delay_seconds' => $maxDelay,
            'warmup_enabled' => (bool) $campaign->warmup_enabled,
            'warmup_cap_percent' => (int) $campaign->warmup_cap_percent,
        ];
    }

    /**
     * @return Builder<LinkedinCampaign>
     */
    protected function teamCampaignsQuery(?int $teamId): Builder
    {
        $query = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class);

        return $teamId === null
            ? $query->whereNull('team_id')
            : $query->where('team_id', $teamId);
    }

    /**
     * @return Builder<LinkedinCampaignRecipient>
     */
    protected function teamRecipientsQuery(?int $teamId): Builder
    {
        $query = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class);

        return $teamId === null
            ? $query->whereNull('team_id')
            : $query->where('team_id', $teamId);
    }

    /**
     * Identify platform system placeholders (e.g. LinkedIn's "This message has been deleted.")
     * that must never be recorded as human inbound replies.
     */
    public function isSystemPlaceholderSnippet(?string $snippet): bool
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', (string) $snippet));
        if ($normalized === '') {
            return false;
        }

        // Strip optional "FirstName: " prefix added by inbox list previews
        $withoutSender = trim((string) preg_replace('/^[^:]{1,40}:\s+/u', '', $normalized));

        return preg_match(
            '/^(?:this\s+message\s+(?:has\s+been|was)\s+(?:deleted|removed|unsent)|message\s+(?:deleted|removed|unsent)|you\s+(?:deleted|unsent)\s+(?:this|a)\s+message|deleted\s+message)\.?$/i',
            $withoutSender
        ) === 1;
    }

    /**
     * Identify common Facebook Page / Instagram Business / LinkedIn automated greetings and
     * out-of-office responders so outreach sequences do not halt prematurely waiting for a human reply.
     */
    public function isLikelyAutomatedReply(?string $snippet): bool
    {
        if ($this->isSystemPlaceholderSnippet($snippet)) {
            return true;
        }

        $normalized = trim((string) preg_replace('/\s+/u', ' ', (string) $snippet));
        if ($normalized === '') {
            return false;
        }

        $explicitPatterns = [
            '/\b(?:this is an?\s+)?auto(?:mated|matic)?\s*(?:reply|response|message|greeting)\b/i',
            '/\bauto[\s-]?responder\b/i',
            '/\baway\s+message\b/i',
            '/\bout\s+of\s+(?:the\s+)?office\b/i',
            '/\b(?:our\s+)?(?:office|clinic|practice|team)\s+is\s+currently\s+(?:closed|away|unavailable)\b/i',
            '/\bplease\s+(?:select|choose)\s+(?:an\s+option|from\s+the\s+options|one\s+of\s+the\s+(?:options|following))\b/i',
            '/\bif\s+this\s+is\s+an?\s+(?:dental|medical)\s+emergency\b/i',
        ];
        foreach ($explicitPatterns as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        $thanksContact = '/\bthanks?\s+for\s+(?:contacting|messaging|reaching\s+out(?:\s+to)?|getting\s+in\s+touch(?:\s+with)?)\s+us\b|\bthank\s+you\s+for\s+(?:contacting|messaging|reaching\s+out(?:\s+to)?|getting\s+in\s+touch(?:\s+with)?)\b/i';
        $autoAck = '/\b(?:received\s+your\s+message|get\s+back\s+to\s+you|respond\s+(?:as\s+soon|shortly|soon|during)|appreciate\s+you\s+(?:reaching|contacting|messaging)|try\s+to\s+be\s+as\s+responsive|currently\s+(?:away|closed|unavailable)|someone\s+(?:from\s+our\s+team\s+)?will\s+(?:be\s+with|reply|respond|get\s+back)|business\s+hours|office\s+hours|as\s+soon\s+as\s+possible|shortly)\b/i';
        $receivedMsg = '/\bwe(?:\'|’| )?(?:ve|have)\s+received\s+your\s+message\b/i';
        $currentlyAway = '/\b(?:we\s+are|we\'re|we’re)\s+(?:currently\s+)?(?:away|closed|unavailable|not\s+available\s+right\s+now)\b/i';

        if (preg_match($autoAck, $normalized) === 1 && (
            preg_match($thanksContact, $normalized) === 1 ||
            preg_match($receivedMsg, $normalized) === 1 ||
            preg_match($currentlyAway, $normalized) === 1
        )) {
            return true;
        }

        if (mb_strlen($normalized) <= 140 && preg_match('/^(?:hi|hello|hey|welcome|thanks?\s+for\s+(?:contacting|messaging|reaching\s+out))\b.*\bhow\s+can\s+(?:we|i)\s+help\s+you\s+today\??\s*$/is', $normalized) === 1) {
            return true;
        }

        return false;
    }
}
