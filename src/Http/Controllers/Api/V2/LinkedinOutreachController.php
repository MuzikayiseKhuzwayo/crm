<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use VentureDrake\LaravelCrm\Contracts\OutreachCommentDrafterInterface;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\ClaimLinkedinTaskRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\CompleteLinkedinTaskRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\DraftOutreachCommentRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\FailLinkedinTaskRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\ResetLinkedinCircuitBreakerRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\SyncLinkedinInboxRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\SyncOutreachActivitiesRequest;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;
use VentureDrake\LaravelCrm\Services\OutreachBackfillService;
use VentureDrake\LaravelCrm\Services\OutreachCommentDrafter;
use VentureDrake\LaravelCrm\Services\SocialAccountHealthService;

class LinkedinOutreachController extends ApiController
{
    private OutreachCommentDrafterInterface $commentDrafter;

    private OutreachActivityService $activityService;

    public function __construct(
        private LinkedinOutreachService $outreachService,
        private LinkedinSafetyGovernor $safetyGovernor,
        ?OutreachCommentDrafterInterface $commentDrafter = null,
        ?OutreachActivityService $activityService = null
    ) {
        $this->commentDrafter = $commentDrafter ?? new OutreachCommentDrafter;
        $this->activityService = $activityService ?? new OutreachActivityService;
    }

    public function status(Request $request): JsonResponse
    {
        $now = now();
        $teamId = $this->resolveTeamId($request);
        $workerId = $request->query('worker_id');
        $heartbeatAt = null;
        $accountKey = $this->resolveAccountKeyFilter($request, $request->query('account_key'));
        $platforms = $this->resolvePlatformsFilter($request, $request->query('platforms'));

        if (is_string($workerId) && trim($workerId) !== '') {
            $workerId = trim($workerId);
            $heartbeatAt = $now;

            $this->scopedCampaignsQuery($teamId, $accountKey, $platforms)
                ->where('status', LinkedinCampaign::STATUS_ACTIVE)
                ->update(['last_worker_heartbeat_at' => $now]);
        } else {
            $workerId = null;
        }

        $activeCampaigns = $this->scopedCampaignsQuery($teamId, $accountKey, $platforms)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->orderBy('id')
            ->get();

        $circuitBrokenCampaigns = $this->scopedCampaignsQuery($teamId, $accountKey, $platforms)
            ->where('status', LinkedinCampaign::STATUS_CIRCUIT_BROKEN)
            ->orderByDesc('circuit_broken_at')
            ->get();

        $activePlatformsSet = [];
        foreach ($activeCampaigns as $activeCampaign) {
            $activePlatformsSet[$activeCampaign->effectivePlatform()] = true;
        }

        $circuitBrokenPlatforms = [];
        $seenBrokenPlatforms = [];
        foreach ($circuitBrokenCampaigns as $brokenCampaign) {
            $brokenPlatform = $brokenCampaign->effectivePlatform();
            if (isset($activePlatformsSet[$brokenPlatform]) || isset($seenBrokenPlatforms[$brokenPlatform])) {
                continue;
            }
            $seenBrokenPlatforms[$brokenPlatform] = true;
            $circuitBrokenPlatforms[] = [
                'platform' => $brokenPlatform,
                'reason' => $brokenCampaign->circuit_broken_reason,
                'campaign_id' => $brokenCampaign->external_id,
                'campaign_name' => $brokenCampaign->name,
                'circuit_broken_at' => $brokenCampaign->circuit_broken_at?->toIso8601String(),
            ];
        }

        $allScopedCircuitBroken = $activeCampaigns->isEmpty() && $circuitBrokenCampaigns->isNotEmpty();
        $primaryCircuitBrokenCampaign = $allScopedCircuitBroken ? $circuitBrokenCampaigns->first() : null;

        $actionFilter = $this->normalizeActionFilter($request->query('action_filter'));

        $this->outreachService->reclaimTeamExpiredLeases($teamId, $now);

        $dueCountsByCampaign = [];
        if ($activeCampaigns->isEmpty()) {
            $dueTasksCount = 0;
        } elseif ($actionFilter === null) {
            $dueCountsByCampaign = $this->teamRecipientsQuery($teamId)
                ->whereIn('linkedin_campaign_id', $activeCampaigns->pluck('id'))
                ->dueForAction($now)
                ->selectRaw('linkedin_campaign_id, COUNT(*) as aggregate_count')
                ->groupBy('linkedin_campaign_id')
                ->pluck('aggregate_count', 'linkedin_campaign_id')
                ->map(fn ($count): int => (int) $count)
                ->all();
            $dueTasksCount = array_sum($dueCountsByCampaign);
        } else {
            $filteredStatusesByCampaign = [];
            foreach ($activeCampaigns as $campaign) {
                $statuses = $this->outreachService->resolveStatusesForAction($campaign, $actionFilter);
                if (! empty($statuses)) {
                    $filteredStatusesByCampaign[$campaign->id] = $statuses;
                }
            }

            if (empty($filteredStatusesByCampaign)) {
                $dueTasksCount = 0;
            } else {
                $dueCountsByCampaign = $this->teamRecipientsQuery($teamId)
                    ->dueForAction($now)
                    ->where(function (Builder $q) use ($filteredStatusesByCampaign): void {
                        foreach ($filteredStatusesByCampaign as $campaignId => $statuses) {
                            $q->orWhere(function (Builder $sub) use ($campaignId, $statuses): void {
                                $sub->where('linkedin_campaign_id', $campaignId)
                                    ->whereIn('status', $statuses);
                            });
                        }
                    })
                    ->selectRaw('linkedin_campaign_id, COUNT(*) as aggregate_count')
                    ->groupBy('linkedin_campaign_id')
                    ->pluck('aggregate_count', 'linkedin_campaign_id')
                    ->map(fn ($count): int => (int) $count)
                    ->all();
                $dueTasksCount = array_sum($dueCountsByCampaign);
            }
        }

        $remainingToday = [
            'connect' => 0,
            'dm' => 0,
            'follow' => 0,
            'like_posts' => 0,
            'comment' => 0,
        ];
        $anyAllowed = false;
        $earliestNextEligible = null;
        $evaluatedActions = $actionFilter !== null
            ? [$actionFilter]
            : LinkedinOutreachService::SUPPORTED_ACTIONS;

        $campaignTelemetry = [];
        $platformTelemetry = [];

        $initPlatformBucket = static function (string $platform) use ($seenBrokenPlatforms): array {
            return [
                'platform' => $platform,
                'active_campaigns_count' => 0,
                'due_tasks_count' => 0,
                'sent_today' => [
                    'connect' => 0,
                    'dm' => 0,
                    'follow' => 0,
                    'like_posts' => 0,
                    'comment' => 0,
                    'total' => 0,
                ],
                'sent_this_week' => [
                    'connect' => 0,
                    'dm' => 0,
                ],
                'remaining_today' => [
                    'connect' => 0,
                    'dm' => 0,
                    'follow' => 0,
                    'like_posts' => 0,
                    'comment' => 0,
                ],
                'limits' => [
                    'daily_connect_limit' => 0,
                    'weekly_connect_limit' => 0,
                    'daily_dm_limit' => 0,
                    'weekly_dm_limit' => null,
                    'daily_follow_limit' => 0,
                    'daily_like_limit' => 0,
                    'daily_comment_limit' => 0,
                ],
                'allowed' => false,
                'blocked_reason' => null,
                'next_eligible_at' => null,
                'circuit_broken' => isset($seenBrokenPlatforms[$platform]),
            ];
        };

        foreach ($activeCampaigns as $campaign) {
            $evalsByAction = [];
            $campaignRemaining = [
                'connect' => 0,
                'dm' => 0,
                'follow' => 0,
                'like_posts' => 0,
                'comment' => 0,
            ];
            $campaignSentToday = [
                'connect' => 0,
                'dm' => 0,
                'follow' => 0,
                'like_posts' => 0,
                'comment' => 0,
            ];
            $campaignSentThisWeek = [
                'connect' => 0,
                'dm' => 0,
            ];

            $evalsByAction = $this->safetyGovernor->evaluateAllActions(
                $campaign,
                LinkedinOutreachService::SUPPORTED_ACTIONS,
                $now
            );

            foreach (LinkedinOutreachService::SUPPORTED_ACTIONS as $action) {
                $eval = $evalsByAction[$action];
                $actionRemaining = (int) ($eval['remaining_today'][$action] ?? 0);
                $campaignRemaining[$action] = $actionRemaining;
                $remainingToday[$action] += $actionRemaining;
                $campaignSentToday = $eval['sent_today'] ?? $campaignSentToday;
                $campaignSentThisWeek = $eval['sent_this_week'] ?? $campaignSentThisWeek;
            }

            $campaignAllowed = false;
            $campaignBlockedReason = null;
            $campaignNextEligible = null;

            foreach ($evaluatedActions as $action) {
                $eval = $evalsByAction[$action] ?? null;
                if (! $eval) {
                    continue;
                }
                if ($eval['allowed']) {
                    $anyAllowed = true;
                    $campaignAllowed = true;
                } elseif ($campaignBlockedReason === null && ! empty($eval['reason'])) {
                    $campaignBlockedReason = (string) $eval['reason'];
                }

                $candidate = $eval['next_eligible_at'];
                if ($candidate instanceof Carbon) {
                    if ($earliestNextEligible === null || $candidate->lt($earliestNextEligible)) {
                        $earliestNextEligible = $candidate;
                    }
                    if ($campaignNextEligible === null || $candidate->lt($campaignNextEligible)) {
                        $campaignNextEligible = $candidate;
                    }
                }
            }

            $campaignLimits = [
                'daily_connect_limit' => $campaign->effectiveLimit((int) $campaign->daily_connect_limit),
                'weekly_connect_limit' => $campaign->effectiveLimit((int) $campaign->weekly_connect_limit),
                'daily_dm_limit' => $campaign->effectiveLimit((int) $campaign->daily_dm_limit),
                'weekly_dm_limit' => $campaign->effectiveWeeklyDmLimit(),
                'daily_follow_limit' => $campaign->effectiveLimit((int) ($campaign->daily_follow_limit ?? 30)),
                'daily_like_limit' => $campaign->effectiveLimit((int) ($campaign->daily_like_limit ?? 60)),
                'daily_comment_limit' => $campaign->effectiveLimit((int) ($campaign->daily_comment_limit ?? 15)),
                'min_delay_seconds' => (int) $campaign->min_delay_seconds,
                'max_delay_seconds' => max((int) $campaign->min_delay_seconds, (int) ($campaign->max_delay_seconds ?? $campaign->min_delay_seconds)),
            ];

            $campaignDue = (int) ($dueCountsByCampaign[$campaign->id] ?? 0);
            $campaignTelemetry[$campaign->id] = [
                'due_tasks_count' => $campaignDue,
                'sent_today' => $campaignSentToday,
                'sent_this_week' => $campaignSentThisWeek,
                'remaining_today' => $campaignRemaining,
                'limits' => $campaignLimits,
                'allowed' => $campaignAllowed,
                'blocked_reason' => $campaignAllowed ? null : $campaignBlockedReason,
                'next_eligible_at' => $campaignAllowed ? null : $campaignNextEligible?->toIso8601String(),
            ];

            $platform = $campaign->effectivePlatform();
            if (! isset($platformTelemetry[$platform])) {
                $platformTelemetry[$platform] = $initPlatformBucket($platform);
            }
            $platformTelemetry[$platform]['active_campaigns_count']++;
            $platformTelemetry[$platform]['due_tasks_count'] += $campaignDue;
            foreach (LinkedinOutreachService::SUPPORTED_ACTIONS as $action) {
                $platformTelemetry[$platform]['remaining_today'][$action] += $campaignRemaining[$action];
            }
            $platformTelemetry[$platform]['limits']['daily_connect_limit'] += $campaignLimits['daily_connect_limit'];
            $platformTelemetry[$platform]['limits']['weekly_connect_limit'] += $campaignLimits['weekly_connect_limit'];
            $platformTelemetry[$platform]['limits']['daily_dm_limit'] += $campaignLimits['daily_dm_limit'];
            if ($campaignLimits['weekly_dm_limit'] !== null) {
                $platformTelemetry[$platform]['limits']['weekly_dm_limit'] = ($platformTelemetry[$platform]['limits']['weekly_dm_limit'] ?? 0) + $campaignLimits['weekly_dm_limit'];
            }
            $platformTelemetry[$platform]['limits']['daily_follow_limit'] += $campaignLimits['daily_follow_limit'];
            $platformTelemetry[$platform]['limits']['daily_like_limit'] += $campaignLimits['daily_like_limit'];
            $platformTelemetry[$platform]['limits']['daily_comment_limit'] += $campaignLimits['daily_comment_limit'];

            if ($campaignAllowed) {
                $platformTelemetry[$platform]['allowed'] = true;
                $platformTelemetry[$platform]['blocked_reason'] = null;
                $platformTelemetry[$platform]['next_eligible_at'] = null;
            } elseif (! $platformTelemetry[$platform]['allowed']) {
                if ($platformTelemetry[$platform]['blocked_reason'] === null && $campaignBlockedReason !== null) {
                    $platformTelemetry[$platform]['blocked_reason'] = $campaignBlockedReason;
                }
                if ($campaignNextEligible instanceof Carbon) {
                    $existingNext = $platformTelemetry[$platform]['next_eligible_at']
                        ? Carbon::parse($platformTelemetry[$platform]['next_eligible_at'])
                        : null;
                    if ($existingNext === null || $campaignNextEligible->lt($existingNext)) {
                        $platformTelemetry[$platform]['next_eligible_at'] = $campaignNextEligible->toIso8601String();
                    }
                }
            }
        }

        // Populate true per-platform sent_today & sent_this_week across all campaigns (including paused ones)
        // so swapping from LinkedIn (e.g. 50 sent today) to Facebook shows both platforms' real daily volume.
        $defaultTz = (string) ($activeCampaigns->first()?->timezone ?: config('laravel-crm.timezone', 'Africa/Johannesburg'));
        $startOfDayUtc = $now->copy()->setTimezone($defaultTz)->startOfDay()->utc();
        $rollingWeekStartUtc = $now->copy()->utc()->subDays(7);
        $nowUtc = $now->copy()->utc();
        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey);

        $outboundEventActions = [
            LinkedinOutreachEvent::ACTION_CONNECT_SENT => 'connect',
            LinkedinOutreachEvent::ACTION_DM_SENT => 'dm',
            LinkedinOutreachEvent::ACTION_FOLLOW_SENT => 'follow',
            LinkedinOutreachEvent::ACTION_LIKES_SENT => 'like_posts',
            LinkedinOutreachEvent::ACTION_COMMENT_SENT => 'comment',
        ];

        $platformTodayRows = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->when($expandedAccountKeys !== null, fn (Builder $q) => $q->whereIn('account_key', $expandedAccountKeys))
            ->whereIn('action', array_keys($outboundEventActions))
            ->where('occurred_at', '>=', $startOfDayUtc)
            ->where('occurred_at', '<=', $nowUtc)
            ->selectRaw('platform, action, COUNT(*) as aggregate_count')
            ->groupBy('platform', 'action')
            ->get();

        foreach ($platformTodayRows as $row) {
            $plat = strtolower(trim((string) ($row->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN)));
            $actionKey = $outboundEventActions[$row->action] ?? null;
            if (! $actionKey) {
                continue;
            }
            if (! isset($platformTelemetry[$plat])) {
                $platformTelemetry[$plat] = $initPlatformBucket($plat);
            }
            $cnt = (int) $row->aggregate_count;
            $platformTelemetry[$plat]['sent_today'][$actionKey] += $cnt;
            $platformTelemetry[$plat]['sent_today']['total'] += $cnt;
        }

        $platformWeekRows = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->when($expandedAccountKeys !== null, fn (Builder $q) => $q->whereIn('account_key', $expandedAccountKeys))
            ->whereIn('action', [LinkedinOutreachEvent::ACTION_CONNECT_SENT, LinkedinOutreachEvent::ACTION_DM_SENT])
            ->where('occurred_at', '>=', $rollingWeekStartUtc)
            ->where('occurred_at', '<=', $nowUtc)
            ->selectRaw('platform, action, COUNT(*) as aggregate_count')
            ->groupBy('platform', 'action')
            ->get();

        foreach ($platformWeekRows as $row) {
            $plat = strtolower(trim((string) ($row->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN)));
            $actionKey = $row->action === LinkedinOutreachEvent::ACTION_CONNECT_SENT ? 'connect' : 'dm';
            if (! isset($platformTelemetry[$plat])) {
                $platformTelemetry[$plat] = $initPlatformBucket($plat);
            }
            $platformTelemetry[$plat]['sent_this_week'][$actionKey] += (int) $row->aggregate_count;
        }

        foreach ($seenBrokenPlatforms as $brokenPlat => $_) {
            if (! isset($platformTelemetry[$brokenPlat])) {
                $platformTelemetry[$brokenPlat] = $initPlatformBucket($brokenPlat);
            }
            $platformTelemetry[$brokenPlat]['circuit_broken'] = true;
        }

        // Clamp per-platform telemetry limits and remaining_today by the account-level safety ceiling
        // so N active campaigns on one account never report N× the safe account-wide quota.
        foreach ($platformTelemetry as $plat => &$bucket) {
            if (($bucket['active_campaigns_count'] ?? 0) <= 0) {
                continue;
            }
            $acctLimits = $this->safetyGovernor->resolveAccountLimits($plat);
            if ($acctLimits === null) {
                continue;
            }
            $bucket['limits']['daily_connect_limit'] = min((int) $bucket['limits']['daily_connect_limit'], $acctLimits['daily_connect']);
            $bucket['limits']['weekly_connect_limit'] = min((int) $bucket['limits']['weekly_connect_limit'], $acctLimits['weekly_connect']);
            $bucket['limits']['daily_dm_limit'] = min((int) $bucket['limits']['daily_dm_limit'], $acctLimits['daily_dm']);

            $acctConnectRem = max(0, min(
                $acctLimits['daily_connect'] - (int) ($bucket['sent_today']['connect'] ?? 0),
                $acctLimits['weekly_connect'] - (int) ($bucket['sent_this_week']['connect'] ?? 0)
            ));
            $acctDmRem = max(0, $acctLimits['daily_dm'] - (int) ($bucket['sent_today']['dm'] ?? 0));

            $bucket['remaining_today']['connect'] = min((int) $bucket['remaining_today']['connect'], $acctConnectRem);
            $bucket['remaining_today']['dm'] = min((int) $bucket['remaining_today']['dm'], $acctDmRem);
        }
        unset($bucket);

        $remainingToday = [
            'connect' => 0,
            'dm' => 0,
            'follow' => 0,
            'like_posts' => 0,
            'comment' => 0,
        ];
        foreach ($platformTelemetry as $bucket) {
            foreach (LinkedinOutreachService::SUPPORTED_ACTIONS as $act) {
                $remainingToday[$act] += (int) ($bucket['remaining_today'][$act] ?? 0);
            }
        }

        $responseRemainingToday = $this->isLegacyLinkedinRoute($request)
            ? [
                'connect' => $remainingToday['connect'],
                'dm' => $remainingToday['dm'],
            ]
            : $remainingToday;

        $allPlatformActiveCampaigns = $this->teamCampaignsQuery($teamId)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->when(! empty($platforms), fn (Builder $q) => $q->whereIn('platform', $platforms))
            ->get(['id', 'account_key']);

        $availableAccountKeys = $allPlatformActiveCampaigns
            ->map(fn (LinkedinCampaign $c): string => $c->effectiveAccountKey())
            ->unique()
            ->sort()
            ->values()
            ->all();

        $otherAccountsActiveCount = max(0, $allPlatformActiveCampaigns->count() - $activeCampaigns->count());

        return response()->json([
            'data' => [
                'worker_id' => $workerId,
                'account_key' => $accountKey,
                'platforms' => $platforms,
                'available_account_keys' => $availableAccountKeys,
                'active_campaigns_other_accounts_count' => $otherAccountsActiveCount,
                'heartbeat_at' => $heartbeatAt?->toIso8601String(),
                'active_campaigns_count' => $activeCampaigns->count(),
                'active_campaigns' => $activeCampaigns->map(function (LinkedinCampaign $campaign) use ($campaignTelemetry): array {
                    $t = $campaignTelemetry[$campaign->id] ?? null;

                    return [
                        'id' => $campaign->external_id,
                        'name' => $campaign->name,
                        'platform' => $campaign->effectivePlatform(),
                        'account_key' => $campaign->effectiveAccountKey(),
                        'brand_persona' => $campaign->brand_persona,
                        'community_url' => $campaign->community_url,
                        'warmup_enabled' => (bool) $campaign->warmup_enabled,
                        'warmup_cap_percent' => (int) $campaign->warmup_cap_percent,
                        'status' => $campaign->status,
                        'total_recipients' => (int) $campaign->total_recipients,
                        'connects_sent_count' => (int) $campaign->connects_sent_count,
                        'accepted_count' => (int) $campaign->accepted_count,
                        'dms_sent_count' => (int) $campaign->dms_sent_count,
                        'replied_count' => (int) $campaign->replied_count,
                        'failed_count' => (int) $campaign->failed_count,
                        'due_tasks_count' => $t['due_tasks_count'] ?? 0,
                        'sent_today' => $t['sent_today'] ?? null,
                        'sent_this_week' => $t['sent_this_week'] ?? null,
                        'remaining_today' => $t['remaining_today'] ?? null,
                        'limits' => $t['limits'] ?? null,
                        'allowed' => $t['allowed'] ?? false,
                        'blocked_reason' => $t['blocked_reason'] ?? null,
                        'next_eligible_at' => $t['next_eligible_at'] ?? null,
                        'last_worker_heartbeat_at' => $campaign->last_worker_heartbeat_at?->toIso8601String(),
                    ];
                })->values()->all(),
                'due_tasks_count' => $dueTasksCount,
                'remaining_today' => $responseRemainingToday,
                'platform_telemetry' => $platformTelemetry,
                'platform_health' => $this->resolvePlatformHealthMap(
                    $teamId,
                    $accountKey,
                    $platforms,
                    $activeCampaigns,
                    $circuitBrokenCampaigns,
                    $now
                ),
                'limits' => $activeCampaigns->isEmpty() ? null : [
                    'daily_connect_limit' => (int) $activeCampaigns->sum(fn (LinkedinCampaign $c): int => $c->effectiveLimit((int) $c->daily_connect_limit)),
                    'weekly_connect_limit' => (int) $activeCampaigns->sum(fn (LinkedinCampaign $c): int => $c->effectiveLimit((int) $c->weekly_connect_limit)),
                    'daily_dm_limit' => (int) $activeCampaigns->sum(fn (LinkedinCampaign $c): int => $c->effectiveLimit((int) $c->daily_dm_limit)),
                    'weekly_dm_limit' => $activeCampaigns
                        ->map(fn (LinkedinCampaign $c): ?int => $c->effectiveWeeklyDmLimit())
                        ->filter(fn (?int $limit): bool => $limit !== null)
                        ->min(),
                    'daily_follow_limit' => (int) $activeCampaigns->sum(fn (LinkedinCampaign $c): int => $c->effectiveLimit((int) ($c->daily_follow_limit ?? 30))),
                    'daily_like_limit' => (int) $activeCampaigns->sum(fn (LinkedinCampaign $c): int => $c->effectiveLimit((int) ($c->daily_like_limit ?? 60))),
                    'daily_comment_limit' => (int) $activeCampaigns->sum(fn (LinkedinCampaign $c): int => $c->effectiveLimit((int) ($c->daily_comment_limit ?? 15))),
                    'min_delay_seconds' => (int) $activeCampaigns->min('min_delay_seconds'),
                ],
                'next_eligible_at' => $anyAllowed ? null : $earliestNextEligible?->toIso8601String(),
                'circuit_broken' => $allScopedCircuitBroken,
                'circuit_broken_reason' => $primaryCircuitBrokenCampaign?->circuit_broken_reason,
                'circuit_broken_platforms' => $circuitBrokenPlatforms,
            ],
        ]);
    }

    public function claim(ClaimLinkedinTaskRequest $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validated();
        $actionFilter = $this->normalizeActionFilter($validated['action_filter'] ?? null);
        $accountKey = $this->resolveAccountKeyFilter($request, $validated['account_key'] ?? null);
        $platforms = $this->resolvePlatformsFilter($request, $validated['platforms'] ?? null);

        $task = $this->outreachService->claimNextTask(
            $teamId,
            $validated['worker_id'],
            (int) ($validated['lease_seconds'] ?? 300),
            $actionFilter,
            $accountKey,
            $platforms
        );

        if ($task !== null) {
            return response()->json(['data' => $task]);
        }

        return response()->json([
            'data' => null,
            'meta' => $this->resolveIneligibleMeta($teamId, $actionFilter, $accountKey, $platforms),
        ]);
    }

    public function complete(CompleteLinkedinTaskRequest $request, LinkedinCampaignRecipient $recipient): JsonResponse
    {
        $this->ensureRecipientInTeam($request, $recipient);

        $validated = $request->validated();
        $result = $validated['metadata'] ?? [];

        if (array_key_exists('sent_text', $validated) && $validated['sent_text'] !== null) {
            $result['sent_text'] = $validated['sent_text'];
            $result['message_body'] = $validated['sent_text'];
        }

        if (array_key_exists('completed_step', $validated) && $validated['completed_step'] !== null) {
            $result['completed_step'] = (int) $validated['completed_step'];
        }

        if (array_key_exists('prior_outbound_count', $validated) && $validated['prior_outbound_count'] !== null) {
            $result['prior_outbound_count'] = (int) $validated['prior_outbound_count'];
        }

        if (array_key_exists('last_sender', $validated) && $validated['last_sender'] !== null) {
            $result['last_sender'] = $validated['last_sender'];
        }

        try {
            $this->outreachService->completeTask($recipient, $validated['lease_token'], $result);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        $recipient->refresh();

        return response()->json([
            'data' => $this->formatRecipientSummary($recipient),
        ]);
    }

    public function fail(FailLinkedinTaskRequest $request, LinkedinCampaignRecipient $recipient): JsonResponse
    {
        $this->ensureRecipientInTeam($request, $recipient);

        $validated = $request->validated();

        try {
            $this->outreachService->failTask(
                $recipient,
                $validated['lease_token'],
                $validated['error_code'],
                $validated['error_message'] ?? null,
                $validated['metadata'] ?? []
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        $recipient->refresh();
        $campaign = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->find($recipient->linkedin_campaign_id);

        return response()->json([
            'data' => array_merge($this->formatRecipientSummary($recipient), [
                'attempt_count' => (int) $recipient->attempt_count,
                'last_error_code' => $recipient->last_error_code,
                'last_error_message' => $recipient->last_error_message,
                'circuit_broken' => $campaign?->isCircuitBroken() ?? false,
                'circuit_broken_reason' => $campaign?->circuit_broken_reason,
            ]),
        ]);
    }

    public function syncInbox(SyncLinkedinInboxRequest $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validated();

        $platform = $validated['platform'] ?? ($this->isLegacyLinkedinRoute($request) ? LinkedinCampaign::PLATFORM_LINKEDIN : null);
        $accountKey = $this->resolveAccountKeyFilter($request, $validated['account_key'] ?? null);

        $counts = $this->outreachService->syncInboxEvents(
            $teamId,
            $validated['accepted_slugs'] ?? [],
            $validated['replies'] ?? [],
            $validated['outbound'] ?? [],
            $platform,
            $accountKey,
            $validated['comment_replies'] ?? [],
            $validated['accepted_names'] ?? []
        );

        $commentRepliesUnlocked = (int) ($counts['comment_replies_unlocked'] ?? 0);

        return response()->json([
            'data' => [
                'accepted' => $counts['accepted'],
                'replied' => $counts['replied'],
                'outbound_synced' => $counts['outbound_synced'],
                'comment_replies_unlocked' => $commentRepliesUnlocked,
                'updated_recipients' => $counts['accepted'] + $counts['replied'] + $counts['outbound_synced'] + $commentRepliesUnlocked,
            ],
        ]);
    }

    public function syncActivities(SyncOutreachActivitiesRequest $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validated();

        $defaultPlatform = strtolower((string) ($validated['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN));
        $rawDefaultAccountKey = $this->resolveAccountKeyFilter($request, $validated['account_key'] ?? null) ?? 'default';
        $concreteDefaultAccountKey = LinkedinOutreachService::expandAccountKeyFilter($rawDefaultAccountKey) === null
            ? 'default'
            : $rawDefaultAccountKey;
        $mode = strtolower((string) ($validated['mode'] ?? 'live'));
        $defaultCursorId = isset($validated['backfill_cursor_id']) ? (int) $validated['backfill_cursor_id'] : null;
        $defaultReachedStart = (bool) ($validated['reached_thread_start'] ?? false);

        $created = 0;
        $upgraded = 0;
        $deduplicated = 0;
        $unmatched = 0;
        $matchedLeadIds = [];

        $conversations = $validated['conversations'] ?? [];

        if (empty($conversations) && $mode === 'backfill' && $defaultCursorId !== null) {
            app(OutreachBackfillService::class)->markSynced(
                $teamId,
                $defaultPlatform,
                $rawDefaultAccountKey,
                null,
                $defaultCursorId,
                null,
                null,
                0,
                $defaultReachedStart
            );
        }

        foreach ($conversations as $conv) {
            $platform = strtolower((string) ($conv['platform'] ?? $defaultPlatform));
            $accountKey = trim((string) ($conv['account_key'] ?? $rawDefaultAccountKey)) ?: 'default';

            $res = $this->activityService->syncThreadTranscript(
                $teamId,
                $platform,
                $accountKey,
                $conv['messages'] ?? [],
                [
                    'recipient_external_id' => $conv['recipient_external_id'] ?? null,
                    'handle' => $conv['handle'] ?? null,
                    'member_urn' => $conv['member_urn'] ?? null,
                    'participant_name' => $conv['participant_name'] ?? null,
                    'thread_url' => $conv['thread_url'] ?? null,
                    'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
                    'mode' => $mode,
                    'backfill_cursor_id' => $conv['backfill_cursor_id'] ?? $defaultCursorId,
                    'reached_thread_start' => array_key_exists('reached_thread_start', $conv)
                        ? (bool) $conv['reached_thread_start']
                        : $defaultReachedStart,
                ]
            );

            $created += $res['created'];
            $upgraded += $res['upgraded'];
            $deduplicated += $res['deduplicated'];
            $unmatched += $res['unmatched'];
            if ($res['matched_lead_id'] !== null) {
                $matchedLeadIds[$res['matched_lead_id']] = true;
            } elseif ($res['unmatched'] > 0) {
                Log::warning('Outreach activity sync had unmatched conversation', [
                    'team_id' => $teamId,
                    'platform' => $platform,
                    'account_key' => $accountKey,
                    'mode' => $mode,
                    'handle' => $conv['handle'] ?? null,
                    'thread_url' => $conv['thread_url'] ?? null,
                    'recipient_external_id' => $conv['recipient_external_id'] ?? null,
                    'message_count' => count($conv['messages'] ?? []),
                    'unmatched' => $res['unmatched'],
                ]);
            }
        }

        foreach ($validated['events'] ?? [] as $evt) {
            $platform = strtolower((string) ($evt['platform'] ?? $defaultPlatform));
            $rawEventAccountKey = trim((string) ($evt['account_key'] ?? $concreteDefaultAccountKey)) ?: 'default';
            $accountKey = LinkedinOutreachService::expandAccountKeyFilter($rawEventAccountKey) === null
                ? 'default'
                : $rawEventAccountKey;

            $recipient = null;
            if (! empty($evt['recipient_external_id'])) {
                $recipient = $this->teamRecipientsQuery($teamId)
                    ->where('external_id', (string) $evt['recipient_external_id'])
                    ->first();
            }

            $lead = null;
            $person = null;
            $campaign = null;

            if ($recipient) {
                $campaign = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->find($recipient->linkedin_campaign_id);
            } elseif (! empty($evt['handle'])) {
                $resolved = $this->activityService->resolveTargetByHandle($teamId, $platform, (string) $evt['handle']);
                $lead = $resolved['lead'];
                $person = $resolved['person'];
            }

            $res = $this->activityService->record([
                'team_id' => $teamId,
                'lead' => $lead,
                'person' => $person,
                'campaign' => $campaign,
                'recipient' => $recipient,
                'platform' => $platform,
                'account_key' => $accountKey,
                'activity_type' => $evt['activity_type'],
                'actor' => $evt['actor'] ?? OutreachActivity::ACTOR_USER,
                'direction' => $evt['direction'] ?? null,
                'body' => $evt['body'] ?? null,
                'sender_name' => $evt['sender_name'] ?? null,
                'sender_handle' => $evt['sender_handle'] ?? ($evt['handle'] ?? null),
                'source' => OutreachActivity::SOURCE_WORKER,
                'thread_url' => $evt['thread_url'] ?? null,
                'metadata' => $evt['metadata'] ?? [],
                'occurred_at' => $evt['occurred_at'] ?? null,
            ]);

            match ($res['status']) {
                'created' => $created++,
                'upgraded' => $upgraded++,
                'deduplicated' => $deduplicated++,
                default => $unmatched++,
            };

            if ($res['activity']?->lead_id !== null) {
                $matchedLeadIds[$res['activity']->lead_id] = true;
            }
        }

        return response()->json([
            'data' => [
                'created' => $created,
                'upgraded' => $upgraded,
                'deduplicated' => $deduplicated,
                'unmatched' => $unmatched,
                'matched_leads' => count($matchedLeadIds),
            ],
        ]);
    }

    public function activities(Request $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validate([
            'lead_id' => ['nullable', 'integer'],
            'person_id' => ['nullable', 'integer'],
            'platform' => ['nullable', 'string', 'in:'.implode(',', LinkedinCampaign::PLATFORMS)],
            'actor' => ['nullable', 'string', 'in:user,lead,system'],
            'direction' => ['nullable', 'string', 'in:outbound,inbound'],
            'activity_type' => ['nullable', 'string', 'in:'.implode(',', OutreachActivity::ACTIVITY_TYPES)],
            'since' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with(['campaign', 'recipient'])
            ->when($teamId === null, fn (Builder $q) => $q->whereNull('team_id'), fn (Builder $q) => $q->where('team_id', $teamId))
            ->when(! empty($validated['lead_id']), fn (Builder $q) => $q->where('lead_id', (int) $validated['lead_id']))
            ->when(! empty($validated['person_id']), fn (Builder $q) => $q->where('person_id', (int) $validated['person_id']))
            ->when(! empty($validated['platform']), fn (Builder $q) => $q->where('platform', strtolower($validated['platform'])))
            ->when(! empty($validated['actor']), fn (Builder $q) => $q->where('actor', strtolower($validated['actor'])))
            ->when(! empty($validated['direction']), fn (Builder $q) => $q->where('direction', strtolower($validated['direction'])))
            ->when(! empty($validated['activity_type']), fn (Builder $q) => $q->where('activity_type', strtolower($validated['activity_type'])))
            ->when(! empty($validated['since']), fn (Builder $q) => $q->where('occurred_at', '>=', Carbon::parse($validated['since'])))
            ->when(! empty($validated['until']), fn (Builder $q) => $q->where('occurred_at', '<=', Carbon::parse($validated['until'])))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        $perPage = (int) ($validated['per_page'] ?? 50);
        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (OutreachActivity $a) => $a->toApiArray())->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function resetCircuitBreaker(ResetLinkedinCircuitBreakerRequest $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validated();
        $resume = (bool) ($validated['resume'] ?? false);
        $targetStatus = $resume ? LinkedinCampaign::STATUS_ACTIVE : LinkedinCampaign::STATUS_PAUSED;

        $platform = $validated['platform'] ?? ($this->isLegacyLinkedinRoute($request) ? LinkedinCampaign::PLATFORM_LINKEDIN : null);
        $accountKey = $this->resolveAccountKeyFilter($request, $validated['account_key'] ?? null);

        $query = $this->teamCampaignsQuery($teamId)
            ->where('status', LinkedinCampaign::STATUS_CIRCUIT_BROKEN);

        if (! empty($validated['campaign_id'])) {
            $query->where('external_id', $validated['campaign_id']);
        } else {
            if ($platform !== null && $platform !== '') {
                $query->where('platform', strtolower($platform));
            }
            $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey);
            if ($expandedAccountKeys !== null) {
                $query->whereIn('account_key', $expandedAccountKeys);
            }
        }

        $campaigns = $query->get();

        foreach ($campaigns as $campaign) {
            $this->outreachService->resetCampaignCircuitBreaker($campaign, $resume);
        }

        return response()->json([
            'data' => [
                'reset_count' => $campaigns->count(),
                'status' => $targetStatus,
                'campaigns' => $campaigns->map(fn (LinkedinCampaign $campaign): array => [
                    'id' => $campaign->external_id,
                    'name' => $campaign->name,
                    'platform' => $campaign->effectivePlatform(),
                    'account_key' => $campaign->effectiveAccountKey(),
                    'status' => $campaign->status,
                ])->values()->all(),
            ],
        ]);
    }

    public function updateLimits(Request $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validate([
            'daily_connect_limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'weekly_connect_limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'daily_dm_limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'weekly_dm_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'daily_follow_limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'daily_like_limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'daily_comment_limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'warmup_enabled' => ['sometimes', 'boolean'],
            'warmup_cap_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'min_delay_seconds' => ['sometimes', 'integer', 'min:0', 'max:3600'],
            'campaign_id' => ['nullable', 'string'],
            'platform' => ['nullable', 'string', 'in:'.implode(',', LinkedinCampaign::PLATFORMS)],
            'platforms' => ['nullable', 'array'],
            'platforms.*' => ['string', 'in:'.implode(',', LinkedinCampaign::PLATFORMS)],
            'account_key' => ['nullable', 'string', 'max:64'],
        ]);

        $updates = array_intersect_key($validated, array_flip([
            'daily_connect_limit',
            'weekly_connect_limit',
            'daily_dm_limit',
            'weekly_dm_limit',
            'daily_follow_limit',
            'daily_like_limit',
            'daily_comment_limit',
            'warmup_enabled',
            'warmup_cap_percent',
            'min_delay_seconds',
        ]));

        $platform = $validated['platform'] ?? ($this->isLegacyLinkedinRoute($request) ? LinkedinCampaign::PLATFORM_LINKEDIN : null);
        $accountKey = $this->resolveAccountKeyFilter($request, $validated['account_key'] ?? null);
        $platforms = ! empty($validated['platforms'])
            ? array_values(array_unique(array_map('strtolower', $validated['platforms'])))
            : ($platform ? [strtolower($platform)] : null);

        $query = $this->scopedCampaignsQuery($teamId, $accountKey, $platforms);
        if (! empty($validated['campaign_id'])) {
            $query->where('external_id', $validated['campaign_id']);
        } else {
            $query->whereIn('status', [
                LinkedinCampaign::STATUS_DRAFT,
                LinkedinCampaign::STATUS_ACTIVE,
                LinkedinCampaign::STATUS_PAUSED,
                LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
            ]);
        }

        $campaigns = $query->get();
        if (! empty($updates)) {
            foreach ($campaigns as $campaign) {
                $campaignUpdates = $updates;
                if (
                    array_key_exists('min_delay_seconds', $campaignUpdates)
                    && (int) $campaign->max_delay_seconds < (int) $campaignUpdates['min_delay_seconds']
                ) {
                    $campaignUpdates['max_delay_seconds'] = (int) $campaignUpdates['min_delay_seconds'];
                }
                $campaign->update($campaignUpdates);
            }
        }

        $now = now();
        $activeCampaigns = $this->scopedCampaignsQuery($teamId, $accountKey, $platforms)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->get();

        $remainingToday = [
            'connect' => 0,
            'dm' => 0,
            'follow' => 0,
            'like_posts' => 0,
            'comment' => 0,
        ];
        foreach ($activeCampaigns as $campaign) {
            $evals = $this->safetyGovernor->evaluateAllActions($campaign, LinkedinOutreachService::SUPPORTED_ACTIONS, $now);
            foreach (LinkedinOutreachService::SUPPORTED_ACTIONS as $action) {
                $remainingToday[$action] += (int) ($evals[$action]['remaining_today'][$action] ?? 0);
            }
        }

        $source = $activeCampaigns->isNotEmpty() ? $activeCampaigns : $campaigns;

        return response()->json([
            'data' => [
                'updated_count' => $campaigns->count(),
                'limits' => [
                    'daily_connect_limit' => (int) ($source->max('daily_connect_limit') ?? ($updates['daily_connect_limit'] ?? 0)),
                    'weekly_connect_limit' => (int) ($source->max('weekly_connect_limit') ?? ($updates['weekly_connect_limit'] ?? 0)),
                    'daily_dm_limit' => (int) ($source->max('daily_dm_limit') ?? ($updates['daily_dm_limit'] ?? 0)),
                    'weekly_dm_limit' => $source
                        ->map(fn (LinkedinCampaign $c): ?int => $c->effectiveWeeklyDmLimit())
                        ->filter(fn (?int $limit): bool => $limit !== null)
                        ->min() ?? ($updates['weekly_dm_limit'] ?? null),
                    'daily_follow_limit' => (int) ($source->max('daily_follow_limit') ?? ($updates['daily_follow_limit'] ?? 0)),
                    'daily_like_limit' => (int) ($source->max('daily_like_limit') ?? ($updates['daily_like_limit'] ?? 0)),
                    'daily_comment_limit' => (int) ($source->max('daily_comment_limit') ?? ($updates['daily_comment_limit'] ?? 0)),
                    'min_delay_seconds' => (int) ($source->min('min_delay_seconds') ?? ($updates['min_delay_seconds'] ?? 0)),
                ],
                'remaining_today' => $remainingToday,
            ],
        ]);
    }

    public function draftComment(DraftOutreachCommentRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('external_id', $validated['recipient_external_id'])
            ->firstOrFail();

        $this->ensureRecipientInTeam($request, $recipient);

        $platform = strtolower((string) ($validated['platform'] ?? $recipient->platform ?? LinkedinCampaign::PLATFORM_LINKEDIN));

        $result = $this->commentDrafter->draft(
            $recipient,
            $platform,
            $validated['post_text'],
            $validated['post_author'] ?? null,
            $validated['post_url'] ?? null
        );

        return response()->json([
            'data' => [
                'draft' => $result['draft'],
                'draft_text' => $result['draft'],
                'persona' => $result['persona'],
                'source' => $result['source'],
            ],
        ]);
    }

    protected function resolveTeamId(Request $request): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $teamId = $request->user()?->currentTeam?->id;

        return $teamId !== null ? (int) $teamId : null;
    }

    protected function ensureRecipientInTeam(Request $request, LinkedinCampaignRecipient $recipient): void
    {
        if (! config('laravel-crm.teams')) {
            return;
        }

        $teamId = $this->resolveTeamId($request);

        if ((int) $recipient->team_id !== (int) $teamId) {
            abort(404);
        }
    }

    /**
     * @param  array<int, string>|null  $platforms
     * @return array{reason: string, next_eligible_at: ?string}
     */
    protected function resolveIneligibleMeta(
        ?int $teamId,
        ?string $actionFilter = null,
        ?string $accountKey = null,
        ?array $platforms = null
    ): array {
        $now = now();

        $activeCampaigns = $this->scopedCampaignsQuery($teamId, $accountKey, $platforms)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->get();

        if ($activeCampaigns->isEmpty()) {
            $hasCircuitBroken = $this->scopedCampaignsQuery($teamId, $accountKey, $platforms)
                ->where('status', LinkedinCampaign::STATUS_CIRCUIT_BROKEN)
                ->exists();

            return [
                'reason' => $hasCircuitBroken ? 'circuit_broken' : 'no_active_campaigns',
                'next_eligible_at' => null,
            ];
        }

        $safetyCache = [];
        $allowedCampaignStatuses = [];

        foreach ($activeCampaigns as $campaign) {
            $statuses = $this->outreachService->resolveAllowedStatusesForCampaign(
                $campaign,
                $actionFilter,
                $now,
                $safetyCache
            );

            if (! empty($statuses)) {
                $allowedCampaignStatuses[$campaign->id] = $statuses;
            }
        }

        $nextActionAt = null;
        if (! empty($allowedCampaignStatuses)) {
            $upcomingQuery = $this->teamRecipientsQuery($teamId)
                ->whereIn('status', LinkedinCampaignRecipient::ACTIONABLE_STATUSES)
                ->whereNotNull('next_action_at')
                ->where('next_action_at', '>', $now)
                ->where(function (Builder $q) use ($allowedCampaignStatuses): void {
                    foreach ($allowedCampaignStatuses as $campaignId => $statuses) {
                        $q->orWhere(function (Builder $sub) use ($campaignId, $statuses): void {
                            $sub->where('linkedin_campaign_id', $campaignId)
                                ->whereIn('status', $statuses);
                        });
                    }
                });
            $rawNextActionAt = $upcomingQuery->min('next_action_at');
            if ($rawNextActionAt) {
                $nextActionAt = Carbon::parse($rawNextActionAt)->utc();
            }
        }

        $evaluatedActions = $actionFilter !== null
            ? [$actionFilter]
            : LinkedinOutreachService::SUPPORTED_ACTIONS;
        $blockedReason = null;
        $earliestBlockedAt = null;

        foreach ($activeCampaigns as $campaign) {
            foreach ($evaluatedActions as $action) {
                $eval = $safetyCache[$campaign->id.':'.$action] ?? null;
                if (! $eval || $eval['allowed']) {
                    continue;
                }

                $actionStatuses = $this->outreachService->resolveStatusesForAction($campaign, $action);
                if (empty($actionStatuses)) {
                    continue;
                }

                $hasDueForBlockedAction = $this->teamRecipientsQuery($teamId)
                    ->where('linkedin_campaign_id', $campaign->id)
                    ->whereIn('status', $actionStatuses)
                    ->dueForAction($now)
                    ->exists();

                if (! $hasDueForBlockedAction) {
                    continue;
                }

                $candidate = $eval['next_eligible_at'];
                if ($candidate instanceof Carbon) {
                    $candidateUtc = $candidate->copy()->utc();
                    if ($earliestBlockedAt === null || $candidateUtc->lt($earliestBlockedAt)) {
                        $earliestBlockedAt = $candidateUtc;
                        $blockedReason = $eval['reason'];
                    }
                } elseif ($blockedReason === null && $eval['reason'] !== null) {
                    $blockedReason = $eval['reason'];
                }
            }
        }

        if (! empty($allowedCampaignStatuses)) {
            if ($earliestBlockedAt !== null && ($nextActionAt === null || $earliestBlockedAt->lte($nextActionAt))) {
                return [
                    'reason' => $blockedReason ?? 'no_due_tasks',
                    'next_eligible_at' => $earliestBlockedAt->toIso8601String(),
                ];
            }

            return [
                'reason' => 'no_due_tasks',
                'next_eligible_at' => $nextActionAt?->toIso8601String(),
            ];
        }

        $reason = $blockedReason;
        $earliestNextEligible = $earliestBlockedAt;

        if ($earliestNextEligible === null) {
            foreach ($safetyCache as $eval) {
                if (! $eval['allowed'] && $eval['reason'] !== null && $reason === null) {
                    $reason = $eval['reason'];
                }

                $candidate = $eval['next_eligible_at'];
                if ($candidate instanceof Carbon && ($earliestNextEligible === null || $candidate->lt($earliestNextEligible))) {
                    $earliestNextEligible = $candidate->copy()->utc();
                }
            }
        }

        return [
            'reason' => $reason ?? 'no_due_tasks',
            'next_eligible_at' => $earliestNextEligible?->toIso8601String(),
        ];
    }

    protected function normalizeActionFilter(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));

        if ($normalized === '' || $normalized === 'all') {
            return null;
        }

        return in_array($normalized, LinkedinOutreachService::SUPPORTED_ACTIONS, true) ? $normalized : null;
    }

    protected function isLegacyLinkedinRoute(Request $request): bool
    {
        return (bool) ($request->route()?->defaults['legacy_linkedin'] ?? false);
    }

    protected function resolveAccountKeyFilter(Request $request, mixed $raw): ?string
    {
        if (is_string($raw) && trim($raw) !== '') {
            return trim($raw);
        }

        return $this->isLegacyLinkedinRoute($request) ? 'default' : null;
    }

    /**
     * @return array<int, string>|null
     */
    protected function resolvePlatformsFilter(Request $request, mixed $raw): ?array
    {
        $items = [];

        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $items = explode(',', $raw);
        }

        $valid = [];
        foreach ($items as $item) {
            $p = strtolower(trim((string) $item));
            if ($p !== '' && in_array($p, LinkedinCampaign::PLATFORMS, true)) {
                $valid[] = $p;
            }
        }

        if (! empty($valid)) {
            return array_values(array_unique($valid));
        }

        return $this->isLegacyLinkedinRoute($request) ? [LinkedinCampaign::PLATFORM_LINKEDIN] : null;
    }

    /**
     * @param  array<int, string>|null  $platforms
     * @return Builder<LinkedinCampaign>
     */
    protected function scopedCampaignsQuery(?int $teamId, ?string $accountKey = null, ?array $platforms = null): Builder
    {
        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey);

        return $this->teamCampaignsQuery($teamId)
            ->when($expandedAccountKeys !== null, fn (Builder $q) => $q->whereIn('account_key', $expandedAccountKeys))
            ->when(! empty($platforms), fn (Builder $q) => $q->whereIn('platform', $platforms));
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatRecipientSummary(LinkedinCampaignRecipient $recipient): array
    {
        $recipient->loadMissing('lead.pipelineStage');

        $outboundCount = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_OUTBOUND)
            ->count();

        return [
            'id' => $recipient->external_id,
            'platform' => $recipient->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN,
            'profile_url' => $recipient->resolvedProfileUrl(),
            'status' => $recipient->status,
            'current_step' => (int) $recipient->current_step,
            'lead_stage' => $recipient->lead?->pipelineStage?->name,
            'outbound_messages_count' => $outboundCount,
            'metadata' => $recipient->metadata,
            'connect_sent_at' => $recipient->connect_sent_at?->toIso8601String(),
            'connected_at' => $recipient->connected_at?->toIso8601String(),
            'last_dm_sent_at' => $recipient->last_dm_sent_at?->toIso8601String(),
            'next_action_at' => $recipient->next_action_at?->toIso8601String(),
            'completed_at' => $recipient->completed_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, LinkedinCampaign>  $activeCampaigns
     * @param  Collection<int, LinkedinCampaign>  $circuitBrokenCampaigns
     * @return array<string, array<string, mixed>>
     */
    protected function resolvePlatformHealthMap(
        ?int $teamId,
        ?string $accountKey,
        ?array $requestedPlatforms,
        Collection $activeCampaigns,
        Collection $circuitBrokenCampaigns,
        Carbon $now
    ): array {
        $effectiveAccountKey = $accountKey ?: 'default';
        $platformSet = [];

        foreach ($activeCampaigns as $campaign) {
            $platformSet[$campaign->effectivePlatform()] = $campaign->effectiveAccountKey();
        }
        foreach ($circuitBrokenCampaigns as $campaign) {
            $platform = $campaign->effectivePlatform();
            if (! isset($platformSet[$platform])) {
                $platformSet[$platform] = $campaign->effectiveAccountKey();
            }
        }
        if (is_array($requestedPlatforms)) {
            foreach ($requestedPlatforms as $platform) {
                if (! isset($platformSet[$platform])) {
                    $platformSet[$platform] = $effectiveAccountKey;
                }
            }
        }

        if ($platformSet === []) {
            return [];
        }

        $service = app(SocialAccountHealthService::class);
        $out = [];
        foreach ($platformSet as $platform => $acctKey) {
            $health = $service->evaluateAccount($platform, $acctKey, $teamId, $now);
            $out[$platform] = $service->toWorkerPayload($health);
        }

        return $out;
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
}
