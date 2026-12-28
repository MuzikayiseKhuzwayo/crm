<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class LinkedinSafetyGovernor
{
    public const DEFAULT_DAILY_POST_LIMITS = [
        LinkedinCampaign::PLATFORM_LINKEDIN => 2,
        LinkedinCampaign::PLATFORM_SKOOL => 3,
        LinkedinCampaign::PLATFORM_X => 10,
        LinkedinCampaign::PLATFORM_INSTAGRAM => 2,
        LinkedinCampaign::PLATFORM_FACEBOOK => 3,
    ];

    /**
     * Hard per-account safety ceilings across all campaigns sharing (team_id, platform, account_key).
     * Prevents N active campaigns on one account from multiplying safe daily/weekly limits by N.
     */
    public const DEFAULT_ACCOUNT_LIMITS = [
        LinkedinCampaign::PLATFORM_LINKEDIN => [
            'daily_connect' => 30,
            'weekly_connect' => 100,
            'daily_dm' => 50,
        ],
    ];

    /**
     * @param  array{daily_cap_percent: int, min_delay_seconds: ?int, allow_dm: bool}|null  $healthThrottle
     * @return array{daily_connect: int, weekly_connect: int, daily_dm: int}|null
     */
    public function resolveAccountLimits(string $platform, ?array $healthThrottle = null): ?array
    {
        $normalized = strtolower(trim($platform));
        $defaults = self::DEFAULT_ACCOUNT_LIMITS[$normalized] ?? null;
        if ($defaults === null) {
            return null;
        }

        $configured = config("laravel-crm.outreach.account_limits.{$normalized}", []);
        $limits = [
            'daily_connect' => max(1, (int) ($configured['daily_connect'] ?? $defaults['daily_connect'])),
            'weekly_connect' => max(1, (int) ($configured['weekly_connect'] ?? $defaults['weekly_connect'])),
            'daily_dm' => max(1, (int) ($configured['daily_dm'] ?? $defaults['daily_dm'])),
        ];

        if ($healthThrottle !== null && ($healthThrottle['daily_cap_percent'] ?? 100) < 100) {
            $capPercent = (int) $healthThrottle['daily_cap_percent'];
            $limits['daily_connect'] = $this->applyCapPercent($limits['daily_connect'], $capPercent);
            $limits['weekly_connect'] = $this->applyCapPercent($limits['weekly_connect'], $capPercent);
            $limits['daily_dm'] = $this->applyCapPercent($limits['daily_dm'], $capPercent);
        }

        return $limits;
    }

    /**
     * Evaluate all requested actions for a campaign in a single batched pass
     * (2 grouped COUNT queries + at most 1 cooldown query instead of 8 queries per action).
     *
     * @param  array<int, string>  $actions
     * @return array<string, array{
     *     allowed: bool,
     *     reason: ?string,
     *     sent_today: array{connect: int, dm: int, follow: int, like_posts: int, comment: int},
     *     sent_this_week: array{connect: int, dm: int},
     *     remaining_today: array{connect: int, dm: int, follow: int, like_posts: int, comment: int},
     *     next_eligible_at: ?Carbon
     * }>
     */
    public function evaluateAllActions(LinkedinCampaign $campaign, array $actions, ?CarbonInterface $now = null): array
    {
        $platform = $campaign->effectivePlatform();
        $accountKey = $campaign->effectiveAccountKey();
        $campaignId = (int) $campaign->id;
        $timezone = $campaign->timezone ?: 'Africa/Johannesburg';
        $nowUtc = $now ? Carbon::instance($now)->copy()->utc() : Carbon::now('UTC');
        $nowLocal = $nowUtc->copy()->setTimezone($timezone);

        $startOfDayUtc = $nowLocal->copy()->startOfDay()->utc();
        $rollingWeekStartUtc = $nowUtc->copy()->subDays(7);

        $todayRows = $this->scopedEventsQuery($campaign->team_id, $campaignId, $platform, $accountKey)
            ->whereIn('action', [
                LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                LinkedinOutreachEvent::ACTION_DM_SENT,
                LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                LinkedinOutreachEvent::ACTION_LIKES_SENT,
                LinkedinOutreachEvent::ACTION_COMMENT_SENT,
            ])
            ->where('occurred_at', '>=', $startOfDayUtc)
            ->where('occurred_at', '<=', $nowUtc)
            ->selectRaw('action, COUNT(*) as aggregate_count')
            ->groupBy('action')
            ->pluck('aggregate_count', 'action');

        $weekRows = $this->scopedEventsQuery($campaign->team_id, $campaignId, $platform, $accountKey)
            ->whereIn('action', [
                LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                LinkedinOutreachEvent::ACTION_DM_SENT,
            ])
            ->where('occurred_at', '>=', $rollingWeekStartUtc)
            ->where('occurred_at', '<=', $nowUtc)
            ->selectRaw('action, COUNT(*) as aggregate_count')
            ->groupBy('action')
            ->pluck('aggregate_count', 'action');

        $connectsToday = (int) ($todayRows[LinkedinOutreachEvent::ACTION_CONNECT_SENT] ?? 0);
        $connectsThisWeek = (int) ($weekRows[LinkedinOutreachEvent::ACTION_CONNECT_SENT] ?? 0);
        $dmsToday = (int) ($todayRows[LinkedinOutreachEvent::ACTION_DM_SENT] ?? 0);
        $dmsThisWeek = (int) ($weekRows[LinkedinOutreachEvent::ACTION_DM_SENT] ?? 0);
        $followsToday = (int) ($todayRows[LinkedinOutreachEvent::ACTION_FOLLOW_SENT] ?? 0);
        $likesToday = (int) ($todayRows[LinkedinOutreachEvent::ACTION_LIKES_SENT] ?? 0);
        $commentsToday = (int) ($todayRows[LinkedinOutreachEvent::ACTION_COMMENT_SENT] ?? 0);

        $sentToday = [
            'connect' => $connectsToday,
            'dm' => $dmsToday,
            'follow' => $followsToday,
            'like_posts' => $likesToday,
            'comment' => $commentsToday,
        ];
        $sentThisWeek = [
            'connect' => $connectsThisWeek,
            'dm' => $dmsThisWeek,
        ];

        $dailyConnectLimit = $campaign->effectiveLimit((int) $campaign->daily_connect_limit);
        $weeklyConnectLimit = $campaign->effectiveLimit((int) $campaign->weekly_connect_limit);
        $dailyDmLimit = $campaign->effectiveLimit((int) $campaign->daily_dm_limit);
        $weeklyDmLimit = $campaign->effectiveWeeklyDmLimit();
        $dailyFollowLimit = $campaign->effectiveLimit((int) ($campaign->daily_follow_limit ?? 30));
        $dailyLikeLimit = $campaign->effectiveLimit((int) ($campaign->daily_like_limit ?? 60));
        $dailyCommentLimit = $campaign->effectiveLimit((int) ($campaign->daily_comment_limit ?? 15));
        $minDelaySeconds = (int) $campaign->min_delay_seconds;

        $allowDm = true;
        $healthThrottle = $this->resolveHealthThrottle(
            $campaign->team_id !== null ? (int) $campaign->team_id : null,
            $platform,
            $accountKey,
            $nowUtc
        );
        if ($healthThrottle !== null) {
            $allowDm = (bool) ($healthThrottle['allow_dm'] ?? true);
            $capPercent = $healthThrottle['daily_cap_percent'];
            if ($capPercent < 100) {
                $dailyConnectLimit = $this->applyCapPercent($dailyConnectLimit, $capPercent);
                $weeklyConnectLimit = $this->applyCapPercent($weeklyConnectLimit, $capPercent);
                $dailyDmLimit = $this->applyCapPercent($dailyDmLimit, $capPercent);
                if ($weeklyDmLimit !== null) {
                    $weeklyDmLimit = $this->applyCapPercent($weeklyDmLimit, $capPercent);
                }
                $dailyFollowLimit = $this->applyCapPercent($dailyFollowLimit, $capPercent);
                $dailyLikeLimit = $this->applyCapPercent($dailyLikeLimit, $capPercent);
                $dailyCommentLimit = $this->applyCapPercent($dailyCommentLimit, $capPercent);
            }
            if ($healthThrottle['min_delay_seconds'] !== null) {
                $minDelaySeconds = max($minDelaySeconds, $healthThrottle['min_delay_seconds']);
            }
        }

        $accountLimits = $this->resolveAccountLimits($platform, $healthThrottle);
        $accountConnectsToday = 0;
        $accountConnectsThisWeek = 0;
        $accountDmsToday = 0;
        if ($accountLimits !== null) {
            $acctTodayRows = $this->accountEventsQuery($campaign->team_id, $platform, $accountKey)
                ->whereIn('action', [
                    LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                    LinkedinOutreachEvent::ACTION_DM_SENT,
                ])
                ->where('occurred_at', '>=', $startOfDayUtc)
                ->where('occurred_at', '<=', $nowUtc)
                ->selectRaw('action, COUNT(*) as aggregate_count')
                ->groupBy('action')
                ->pluck('aggregate_count', 'action');

            $accountConnectsToday = (int) ($acctTodayRows[LinkedinOutreachEvent::ACTION_CONNECT_SENT] ?? 0);
            $accountDmsToday = (int) ($acctTodayRows[LinkedinOutreachEvent::ACTION_DM_SENT] ?? 0);
            $accountConnectsThisWeek = (int) $this->accountEventsQuery($campaign->team_id, $platform, $accountKey)
                ->where('action', LinkedinOutreachEvent::ACTION_CONNECT_SENT)
                ->where('occurred_at', '>=', $rollingWeekStartUtc)
                ->where('occurred_at', '<=', $nowUtc)
                ->count();
        }

        $connectRemaining = max(0, min($dailyConnectLimit - $connectsToday, $weeklyConnectLimit - $connectsThisWeek));
        $dmRemaining = $weeklyDmLimit !== null
            ? max(0, min($dailyDmLimit - $dmsToday, $weeklyDmLimit - $dmsThisWeek))
            : max(0, $dailyDmLimit - $dmsToday);

        if ($accountLimits !== null) {
            $connectRemaining = min(
                $connectRemaining,
                max(0, min(
                    $accountLimits['daily_connect'] - $accountConnectsToday,
                    $accountLimits['weekly_connect'] - $accountConnectsThisWeek
                ))
            );
            $dmRemaining = min(
                $dmRemaining,
                max(0, $accountLimits['daily_dm'] - $accountDmsToday)
            );
        }

        $remainingToday = [
            'connect' => $connectRemaining,
            'dm' => $dmRemaining,
            'follow' => max(0, $dailyFollowLimit - $followsToday),
            'like_posts' => max(0, $dailyLikeLimit - $likesToday),
            'comment' => max(0, $dailyCommentLimit - $commentsToday),
        ];

        $activeDays = $this->normalizeActiveDays($campaign->active_days);
        $startHour = (int) $campaign->active_start_hour;
        $endHour = (int) $campaign->active_end_hour;

        $cooldownLoaded = false;
        $cooldownNextEligible = null;

        $results = [];
        $igHourlyLoaded = false;
        $igHourlyCounts = [];
        $igHourlyTotal = 0;

        foreach ($actions as $action) {
            $normalizedAction = $this->normalizeAction($action);

            if ($campaign->status !== LinkedinCampaign::STATUS_ACTIVE) {
                $results[$action] = $this->result(false, 'campaign_'.$campaign->status, $remainingToday, null, $sentToday, $sentThisWeek);

                continue;
            }

            if (! $this->isWithinWorkingWindow($nowLocal, $activeDays, $startHour, $endHour)) {
                $nextWindow = $this->nextWorkingWindow($nowLocal, $activeDays, $startHour, $endHour);
                $results[$action] = $this->result(false, 'outside_working_hours', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                continue;
            }

            if ($normalizedAction === 'connect') {
                if ($accountLimits !== null && $accountConnectsToday >= $accountLimits['daily_connect']) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'account_daily_connect_limit_reached', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }

                if ($accountLimits !== null && $accountConnectsThisWeek >= $accountLimits['weekly_connect']) {
                    $excessOffset = max(0, $accountConnectsThisWeek - max(1, $accountLimits['weekly_connect']));
                    $expiringConnect = $this->accountEventsQuery($campaign->team_id, $platform, $accountKey)
                        ->where('action', LinkedinOutreachEvent::ACTION_CONNECT_SENT)
                        ->where('occurred_at', '>=', $rollingWeekStartUtc)
                        ->orderBy('occurred_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->skip($excessOffset)
                        ->first();

                    $nextEligible = $expiringConnect
                        ? $this->alignToWorkingWindow(
                            Carbon::instance($expiringConnect->occurred_at)->copy()->addDays(7)->addSecond()->setTimezone($timezone),
                            $activeDays,
                            $startHour,
                            $endHour
                        )
                        : $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);

                    $results[$action] = $this->result(false, 'account_weekly_connect_limit_reached', $remainingToday, $nextEligible, $sentToday, $sentThisWeek);

                    continue;
                }

                if ($connectsToday >= $dailyConnectLimit) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'daily_connect_limit_reached', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }

                if ($connectsThisWeek >= $weeklyConnectLimit) {
                    $excessOffset = max(0, $connectsThisWeek - max(1, $weeklyConnectLimit));
                    $expiringConnect = $this->scopedEventsQuery($campaign->team_id, $campaignId, $platform, $accountKey)
                        ->where('action', LinkedinOutreachEvent::ACTION_CONNECT_SENT)
                        ->where('occurred_at', '>=', $rollingWeekStartUtc)
                        ->orderBy('occurred_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->skip($excessOffset)
                        ->first();

                    $nextEligible = $expiringConnect
                        ? $this->alignToWorkingWindow(
                            Carbon::instance($expiringConnect->occurred_at)->copy()->addDays(7)->addSecond()->setTimezone($timezone),
                            $activeDays,
                            $startHour,
                            $endHour
                        )
                        : $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);

                    $results[$action] = $this->result(false, 'weekly_connect_limit_reached', $remainingToday, $nextEligible, $sentToday, $sentThisWeek);

                    continue;
                }
            } elseif ($normalizedAction === 'dm') {
                if (! $allowDm) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'warmup_stage_blocks_dm', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }

                if ($accountLimits !== null && $accountDmsToday >= $accountLimits['daily_dm']) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'account_daily_dm_limit_reached', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }

                if ($dmsToday >= $dailyDmLimit) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'daily_dm_limit_reached', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }

                if ($weeklyDmLimit !== null && $dmsThisWeek >= $weeklyDmLimit) {
                    $excessOffset = max(0, $dmsThisWeek - max(1, $weeklyDmLimit));
                    $expiringDm = $this->scopedEventsQuery($campaign->team_id, $campaignId, $platform, $accountKey)
                        ->where('action', LinkedinOutreachEvent::ACTION_DM_SENT)
                        ->where('occurred_at', '>=', $rollingWeekStartUtc)
                        ->orderBy('occurred_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->skip($excessOffset)
                        ->first();

                    $nextEligible = $expiringDm
                        ? $this->alignToWorkingWindow(
                            Carbon::instance($expiringDm->occurred_at)->copy()->addDays(7)->addSecond()->setTimezone($timezone),
                            $activeDays,
                            $startHour,
                            $endHour
                        )
                        : $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);

                    $results[$action] = $this->result(false, 'weekly_dm_limit_reached', $remainingToday, $nextEligible, $sentToday, $sentThisWeek);

                    continue;
                }
            } elseif ($normalizedAction === 'follow') {
                if ($followsToday >= $dailyFollowLimit) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'daily_follow_limit_reached', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }
            } elseif ($normalizedAction === 'like_posts') {
                if ($likesToday >= $dailyLikeLimit) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'daily_like_limit_reached', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }
            } elseif ($normalizedAction === 'comment') {
                if ($commentsToday >= $dailyCommentLimit) {
                    $nextWindow = $this->nextWorkingWindow($nowLocal->copy()->addDay()->startOfDay(), $activeDays, $startHour, $endHour);
                    $results[$action] = $this->result(false, 'daily_comment_limit_reached', $remainingToday, $nextWindow, $sentToday, $sentThisWeek);

                    continue;
                }

                if ($platform === LinkedinCampaign::PLATFORM_X) {
                    $hourlyCommentLimit = $campaign->effectiveLimit(LinkedinCampaign::DEFAULT_X_HOURLY_COMMENT_LIMIT);
                    if ($healthThrottle !== null && $healthThrottle['daily_cap_percent'] < 100) {
                        $hourlyCommentLimit = $this->applyCapPercent($hourlyCommentLimit, $healthThrottle['daily_cap_percent']);
                    }

                    $rollingHourStartUtc = $nowUtc->copy()->subHour();
                    $commentsLastHour = (int) $this->scopedEventsQuery($campaign->team_id, $campaignId, $platform, $accountKey)
                        ->where('action', LinkedinOutreachEvent::ACTION_COMMENT_SENT)
                        ->where('occurred_at', '>=', $rollingHourStartUtc)
                        ->where('occurred_at', '<=', $nowUtc)
                        ->count();

                    if ($commentsLastHour >= $hourlyCommentLimit) {
                        $excessOffset = max(0, $commentsLastHour - max(1, $hourlyCommentLimit));
                        $expiringComment = $this->scopedEventsQuery($campaign->team_id, $campaignId, $platform, $accountKey)
                            ->where('action', LinkedinOutreachEvent::ACTION_COMMENT_SENT)
                            ->where('occurred_at', '>=', $rollingHourStartUtc)
                            ->orderBy('occurred_at', 'asc')
                            ->orderBy('id', 'asc')
                            ->skip($excessOffset)
                            ->first();

                        $nextEligible = $expiringComment
                            ? $this->alignToWorkingWindow(
                                Carbon::instance($expiringComment->occurred_at)->copy()->addHour()->addSecond()->setTimezone($timezone),
                                $activeDays,
                                $startHour,
                                $endHour
                            )
                            : $this->alignToWorkingWindow(
                                $nowLocal->copy()->addHour(),
                                $activeDays,
                                $startHour,
                                $endHour
                            );

                        $results[$action] = $this->result(false, 'hourly_comment_limit_reached', $remainingToday, $nextEligible, $sentToday, $sentThisWeek);

                        continue;
                    }
                }
            } else {
                $results[$action] = $this->result(false, 'unsupported_action', $remainingToday, null, $sentToday, $sentThisWeek);

                continue;
            }

            if ($minDelaySeconds > 0) {
                if (! $cooldownLoaded) {
                    $cooldownLoaded = true;
                    $lastSendEvent = $this->scopedEventsQuery($campaign->team_id, $campaignId, $platform, $accountKey)
                        ->whereIn('action', [
                            LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                            LinkedinOutreachEvent::ACTION_DM_SENT,
                            LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                            LinkedinOutreachEvent::ACTION_LIKES_SENT,
                            LinkedinOutreachEvent::ACTION_COMMENT_SENT,
                        ])
                        ->where('occurred_at', '<=', $nowUtc)
                        ->orderBy('occurred_at', 'desc')
                        ->first();

                    if ($lastSendEvent && $lastSendEvent->occurred_at) {
                        $cooldownEndsAt = Carbon::instance($lastSendEvent->occurred_at)->copy()->utc()->addSeconds($minDelaySeconds);
                        if ($cooldownEndsAt->isAfter($nowUtc)) {
                            $cooldownNextEligible = $this->alignToWorkingWindow(
                                $cooldownEndsAt->copy()->setTimezone($timezone),
                                $activeDays,
                                $startHour,
                                $endHour
                            );
                        }
                    }
                }

                if ($cooldownNextEligible !== null) {
                    $results[$action] = $this->result(false, 'cooldown_active', $remainingToday, $cooldownNextEligible, $sentToday, $sentThisWeek);

                    continue;
                }
            }

            if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && in_array($normalizedAction, ['comment', 'follow', 'dm', 'like_posts'], true)) {
                $rollingHourStartUtc = $nowUtc->copy()->subHour();
                if (! $igHourlyLoaded) {
                    $igHourlyLoaded = true;
                    $igHourlyRows = $this->accountEventsQuery($campaign->team_id, $platform, $accountKey)
                        ->whereIn('action', [
                            LinkedinOutreachEvent::ACTION_COMMENT_SENT,
                            LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                            LinkedinOutreachEvent::ACTION_DM_SENT,
                            LinkedinOutreachEvent::ACTION_LIKES_SENT,
                        ])
                        ->where('occurred_at', '>=', $rollingHourStartUtc)
                        ->where('occurred_at', '<=', $nowUtc)
                        ->selectRaw('action, COUNT(*) as aggregate_count')
                        ->groupBy('action')
                        ->pluck('aggregate_count', 'action');

                    $igHourlyCounts = [
                        'comment' => (int) ($igHourlyRows[LinkedinOutreachEvent::ACTION_COMMENT_SENT] ?? 0),
                        'follow' => (int) ($igHourlyRows[LinkedinOutreachEvent::ACTION_FOLLOW_SENT] ?? 0),
                        'dm' => (int) ($igHourlyRows[LinkedinOutreachEvent::ACTION_DM_SENT] ?? 0),
                        'like_posts' => (int) ($igHourlyRows[LinkedinOutreachEvent::ACTION_LIKES_SENT] ?? 0),
                    ];
                    $igHourlyTotal = array_sum($igHourlyCounts);
                }

                $igActionBaseLimit = match ($normalizedAction) {
                    'comment' => LinkedinCampaign::DEFAULT_INSTAGRAM_HOURLY_COMMENT_LIMIT,
                    'follow' => LinkedinCampaign::DEFAULT_INSTAGRAM_HOURLY_FOLLOW_LIMIT,
                    'dm' => LinkedinCampaign::DEFAULT_INSTAGRAM_HOURLY_DM_LIMIT,
                    default => null,
                };
                $igTotalLimit = $campaign->effectiveLimit(LinkedinCampaign::DEFAULT_INSTAGRAM_HOURLY_TOTAL_LIMIT);
                if ($healthThrottle !== null && $healthThrottle['daily_cap_percent'] < 100) {
                    $igTotalLimit = $this->applyCapPercent($igTotalLimit, $healthThrottle['daily_cap_percent']);
                }

                if ($igActionBaseLimit !== null) {
                    $igActionLimit = $campaign->effectiveLimit($igActionBaseLimit);
                    if ($healthThrottle !== null && $healthThrottle['daily_cap_percent'] < 100) {
                        $igActionLimit = $this->applyCapPercent($igActionLimit, $healthThrottle['daily_cap_percent']);
                    }

                    $actionHourlyCount = (int) ($igHourlyCounts[$normalizedAction] ?? 0);
                    if ($actionHourlyCount >= $igActionLimit) {
                        $eventActionName = match ($normalizedAction) {
                            'comment' => LinkedinOutreachEvent::ACTION_COMMENT_SENT,
                            'follow' => LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                            default => LinkedinOutreachEvent::ACTION_DM_SENT,
                        };
                        $excessOffset = max(0, $actionHourlyCount - max(1, $igActionLimit));
                        $expiringEvent = $this->accountEventsQuery($campaign->team_id, $platform, $accountKey)
                            ->where('action', $eventActionName)
                            ->where('occurred_at', '>=', $rollingHourStartUtc)
                            ->orderBy('occurred_at', 'asc')
                            ->orderBy('id', 'asc')
                            ->skip($excessOffset)
                            ->first();

                        $nextEligible = $expiringEvent
                            ? $this->alignToWorkingWindow(
                                Carbon::instance($expiringEvent->occurred_at)->copy()->addHour()->addSecond()->setTimezone($timezone),
                                $activeDays,
                                $startHour,
                                $endHour
                            )
                            : $this->alignToWorkingWindow($nowLocal->copy()->addHour(), $activeDays, $startHour, $endHour);

                        $results[$action] = $this->result(false, "hourly_{$normalizedAction}_limit_reached", $remainingToday, $nextEligible, $sentToday, $sentThisWeek);

                        continue;
                    }
                }

                if ($igHourlyTotal >= $igTotalLimit) {
                    $excessOffset = max(0, $igHourlyTotal - max(1, $igTotalLimit));
                    $expiringAny = $this->accountEventsQuery($campaign->team_id, $platform, $accountKey)
                        ->whereIn('action', [
                            LinkedinOutreachEvent::ACTION_COMMENT_SENT,
                            LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
                            LinkedinOutreachEvent::ACTION_DM_SENT,
                            LinkedinOutreachEvent::ACTION_LIKES_SENT,
                        ])
                        ->where('occurred_at', '>=', $rollingHourStartUtc)
                        ->orderBy('occurred_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->skip($excessOffset)
                        ->first();

                    $nextEligible = $expiringAny
                        ? $this->alignToWorkingWindow(
                            Carbon::instance($expiringAny->occurred_at)->copy()->addHour()->addSecond()->setTimezone($timezone),
                            $activeDays,
                            $startHour,
                            $endHour
                        )
                        : $this->alignToWorkingWindow($nowLocal->copy()->addHour(), $activeDays, $startHour, $endHour);

                    $results[$action] = $this->result(false, 'hourly_instagram_total_limit_reached', $remainingToday, $nextEligible, $sentToday, $sentThisWeek);

                    continue;
                }
            }

            $results[$action] = $this->result(true, null, $remainingToday, null, $sentToday, $sentThisWeek);
        }

        return $results;
    }

    /**
     * Evaluate whether a campaign (scoped by team_id, linkedin_campaign_id, platform, and account_key)
     * is allowed to execute the given outreach action right now.
     *
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     sent_today: array{connect: int, dm: int, follow: int, like_posts: int, comment: int},
     *     sent_this_week: array{connect: int, dm: int},
     *     remaining_today: array{connect: int, dm: int, follow: int, like_posts: int, comment: int},
     *     next_eligible_at: ?Carbon
     * }
     */
    public function evaluate(LinkedinCampaign $campaign, string $action, ?CarbonInterface $now = null): array
    {
        return $this->evaluateAllActions($campaign, [$action], $now)[$action];
    }

    public function canExecute(LinkedinCampaign $campaign, string $action, ?CarbonInterface $now = null): bool
    {
        return $this->evaluate($campaign, $action, $now)['allowed'];
    }

    /**
     * Evaluate whether a (platform, account_key) pair is allowed to publish a scheduled
     * native post today based on daily post caps and active circuit breakers.
     *
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     published_today: int,
     *     daily_limit: int,
     *     remaining_today: int,
     *     next_eligible_at: ?Carbon
     * }
     */
    public function evaluatePostCap(
        ?int $teamId,
        string $platform,
        string $accountKey = 'default',
        ?CarbonInterface $now = null,
        ?int $dailyLimit = null,
        ?string $timezone = null
    ): array {
        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $accountKey = trim($accountKey) !== '' ? trim($accountKey) : 'default';
        $tz = $timezone ?: (string) config('laravel-crm.timezone', 'Africa/Johannesburg');
        $nowUtc = $now ? Carbon::instance($now)->copy()->utc() : Carbon::now('UTC');
        $nowLocal = $nowUtc->copy()->setTimezone($tz);
        $startOfDayUtc = $nowLocal->copy()->startOfDay()->utc();

        $limit = $dailyLimit ?? $this->dailyPostLimitForPlatform($platform);

        $postsQuery = OutreachPost::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('platform', $platform)
            ->where('account_key', $accountKey)
            ->where('status', OutreachPost::STATUS_PUBLISHED)
            ->where('published_at', '>=', $startOfDayUtc);

        if ($teamId === null) {
            $postsQuery->whereNull('team_id');
        } else {
            $postsQuery->where('team_id', $teamId);
        }

        $publishedToday = $postsQuery->count();
        $remainingToday = max(0, $limit - $publishedToday);

        $circuitBrokenQuery = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('platform', $platform)
            ->where('account_key', $accountKey)
            ->where('status', LinkedinCampaign::STATUS_CIRCUIT_BROKEN);

        if ($teamId === null) {
            $circuitBrokenQuery->whereNull('team_id');
        } else {
            $circuitBrokenQuery->where('team_id', $teamId);
        }

        if ($circuitBrokenQuery->exists()) {
            return [
                'allowed' => false,
                'reason' => 'circuit_breaker_open',
                'published_today' => $publishedToday,
                'daily_limit' => $limit,
                'remaining_today' => $remainingToday,
                'next_eligible_at' => null,
            ];
        }

        $socialHealth = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn (Builder $q) => $q->where('team_id', $teamId),
                fn (Builder $q) => $q->whereNull('team_id')
            )
            ->where('platform', $platform)
            ->whereIn('account_key', LinkedinOutreachService::expandAccountKeyFilter($accountKey) ?? [$accountKey])
            ->first();

        if ($socialHealth) {
            $probationActive = $socialHealth->probation_until !== null && $socialHealth->probation_until->gt($nowUtc);
            $isCritical = $socialHealth->status === SocialAccountHealth::STATUS_CRITICAL || (int) $socialHealth->score < 50;

            if ($probationActive || $isCritical) {
                return [
                    'allowed' => false,
                    'reason' => $probationActive ? 'social_health_probation' : 'social_health_critical',
                    'published_today' => $publishedToday,
                    'daily_limit' => $limit,
                    'remaining_today' => 0,
                    'next_eligible_at' => $socialHealth->probation_until?->copy()->utc(),
                ];
            }
        }

        if ($publishedToday >= $limit) {
            return [
                'allowed' => false,
                'reason' => 'daily_post_limit_reached',
                'published_today' => $publishedToday,
                'daily_limit' => $limit,
                'remaining_today' => 0,
                'next_eligible_at' => $nowLocal->copy()->addDay()->startOfDay()->utc(),
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'published_today' => $publishedToday,
            'daily_limit' => $limit,
            'remaining_today' => $remainingToday,
            'next_eligible_at' => null,
        ];
    }

    public function canPublishPost(
        ?int $teamId,
        string $platform,
        string $accountKey = 'default',
        ?CarbonInterface $now = null,
        ?int $dailyLimit = null,
        ?string $timezone = null
    ): bool {
        return $this->evaluatePostCap($teamId, $platform, $accountKey, $now, $dailyLimit, $timezone)['allowed'];
    }

    public function dailyPostLimitForPlatform(string $platform): int
    {
        $platform = strtolower(trim($platform));
        $configured = config("laravel-crm.outreach_posts.daily_limits.{$platform}");
        if (is_numeric($configured) && (int) $configured > 0) {
            return (int) $configured;
        }

        return self::DEFAULT_DAILY_POST_LIMITS[$platform] ?? 3;
    }

    /**
     * Resolve active post-incident probation, enforced-mode throttling, or Social Warmup stage caps.
     *
     * @return array{daily_cap_percent: int, min_delay_seconds: ?int, allow_dm: bool}|null
     */
    protected function resolveHealthThrottle(?int $teamId, string $platform, string $accountKey, Carbon $nowUtc): ?array
    {
        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey) ?? [$accountKey];

        $health = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn (Builder $q) => $q->where('team_id', $teamId),
                fn (Builder $q) => $q->whereNull('team_id')
            )
            ->where('platform', $platform)
            ->whereIn('account_key', $expandedAccountKeys)
            ->first();

        if (! $health) {
            return null;
        }

        $probationActive = $health->probation_until !== null && $health->probation_until->gt($nowUtc);
        $minDelay = SocialAccountHealthService::PROBATION_MIN_DELAY_SECONDS[$platform] ?? 60;

        $capPercent = 100;
        $resolvedMinDelay = null;
        $allowDm = true;
        $hasThrottle = false;

        if ($probationActive) {
            $capPercent = min($capPercent, 40);
            $resolvedMinDelay = $minDelay;
            $hasThrottle = true;
        } elseif ($health->mode === SocialAccountHealth::MODE_ENFORCED && $health->status !== SocialAccountHealth::STATUS_HEALTHY) {
            $policy = $health->pacingPolicy();
            $enforcedCap = isset($policy['daily_cap_percent']) && is_numeric($policy['daily_cap_percent'])
                ? max(1, min(100, (int) $policy['daily_cap_percent']))
                : ($health->status === SocialAccountHealth::STATUS_CRITICAL ? 30 : 60);
            $capPercent = min($capPercent, $enforcedCap);
            $resolvedMinDelay = isset($policy['min_delay_seconds']) && is_numeric($policy['min_delay_seconds'])
                ? (int) $policy['min_delay_seconds']
                : $minDelay;
            $hasThrottle = true;
        }

        if ($health->warmup_enabled) {
            $stagePolicy = SocialWarmupService::stagePolicy((int) ($health->warmup_stage ?: 1));
            $capPercent = min($capPercent, (int) $stagePolicy['daily_cap_percent']);
            if (! $stagePolicy['allow_dm']) {
                $allowDm = false;
            }
            $hasThrottle = true;
        }

        if (! $hasThrottle) {
            return null;
        }

        return [
            'daily_cap_percent' => $capPercent,
            'min_delay_seconds' => $resolvedMinDelay,
            'allow_dm' => $allowDm,
        ];
    }

    protected function applyCapPercent(int $limit, int $capPercent): int
    {
        if ($limit <= 0 || $capPercent >= 100) {
            return max(0, $limit);
        }

        return max(1, (int) floor(($limit * max(1, $capPercent)) / 100));
    }

    /**
     * @return Builder<LinkedinOutreachEvent>
     */
    protected function scopedEventsQuery(?int $teamId, int $campaignId, string $platform, string $accountKey): Builder
    {
        return $this->teamEventsQuery($teamId)
            ->where('linkedin_campaign_id', $campaignId)
            ->where('platform', $platform)
            ->where('account_key', $accountKey);
    }

    /**
     * @return Builder<LinkedinOutreachEvent>
     */
    protected function accountEventsQuery(?int $teamId, string $platform, string $accountKey): Builder
    {
        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey) ?? [$accountKey];

        return $this->teamEventsQuery($teamId)
            ->where('platform', $platform)
            ->whereIn('account_key', $expandedAccountKeys);
    }

    /**
     * @return Builder<LinkedinOutreachEvent>
     */
    protected function teamEventsQuery(?int $teamId): Builder
    {
        $query = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class);

        return $teamId === null
            ? $query->whereNull('team_id')
            : $query->where('team_id', $teamId);
    }

    protected function normalizeAction(string $action): string
    {
        $action = strtolower(trim($action));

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
     * @param  array<int, int|string>|null  $activeDays
     * @return array<int, int>
     */
    protected function normalizeActiveDays(?array $activeDays): array
    {
        if (empty($activeDays)) {
            return [];
        }

        return array_values(array_unique(array_map('intval', $activeDays)));
    }

    /**
     * @param  array<int, int>  $activeDays
     */
    protected function isWithinWorkingWindow(Carbon $localTime, array $activeDays, int $startHour, int $endHour): bool
    {
        if (empty($activeDays) || $startHour >= $endHour) {
            return false;
        }

        if (! in_array($localTime->dayOfWeekIso, $activeDays, true)) {
            return false;
        }

        return $localTime->hour >= $startHour && $localTime->hour < $endHour;
    }

    /**
     * @param  array<int, int>  $activeDays
     */
    protected function alignToWorkingWindow(Carbon $localTime, array $activeDays, int $startHour, int $endHour): ?Carbon
    {
        if ($this->isWithinWorkingWindow($localTime, $activeDays, $startHour, $endHour)) {
            return $localTime->copy()->utc();
        }

        return $this->nextWorkingWindow($localTime, $activeDays, $startHour, $endHour);
    }

    /**
     * Find the next start-of-window Carbon (in UTC) on or after $fromLocal.
     *
     * @param  array<int, int>  $activeDays
     */
    protected function nextWorkingWindow(Carbon $fromLocal, array $activeDays, int $startHour, int $endHour): ?Carbon
    {
        if (empty($activeDays) || $startHour >= $endHour) {
            return null;
        }

        $candidate = $fromLocal->copy();

        for ($offset = 0; $offset < 8; $offset++) {
            $day = $candidate->copy()->addDays($offset);

            if (! in_array($day->dayOfWeekIso, $activeDays, true)) {
                continue;
            }

            $windowStart = $day->copy()->setTime($startHour, 0, 0);

            if ($offset === 0 && $candidate->gte($windowStart)) {
                continue;
            }

            return $windowStart->utc();
        }

        return null;
    }

    /**
     * @param  array{connect: int, dm: int, follow: int, like_posts: int, comment: int}  $remainingToday
     * @param  array{connect: int, dm: int, follow: int, like_posts: int, comment: int}  $sentToday
     * @param  array{connect: int, dm: int}  $sentThisWeek
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     sent_today: array{connect: int, dm: int, follow: int, like_posts: int, comment: int},
     *     sent_this_week: array{connect: int, dm: int},
     *     remaining_today: array{connect: int, dm: int, follow: int, like_posts: int, comment: int},
     *     next_eligible_at: ?Carbon
     * }
     */
    protected function result(
        bool $allowed,
        ?string $reason,
        array $remainingToday,
        ?Carbon $nextEligibleAt,
        array $sentToday = ['connect' => 0, 'dm' => 0, 'follow' => 0, 'like_posts' => 0, 'comment' => 0],
        array $sentThisWeek = ['connect' => 0, 'dm' => 0]
    ): array {
        return [
            'allowed' => $allowed,
            'reason' => $reason,
            'sent_today' => $sentToday,
            'sent_this_week' => $sentThisWeek,
            'remaining_today' => $remainingToday,
            'next_eligible_at' => $nextEligibleAt,
        ];
    }
}
