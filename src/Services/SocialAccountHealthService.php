<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class SocialAccountHealthService
{
    /** @var array<string, int> Safe 24h outbound touchpoint ceilings per platform */
    public const SAFE_DAILY_TOUCHPOINT_CEILINGS = [
        'instagram' => 40,
        'linkedin' => 60,
        'facebook' => 40,
        'x' => 80,
        'skool' => 50,
    ];

    /** @var array<string, int> Minimum action spacing in seconds while in probation */
    public const PROBATION_MIN_DELAY_SECONDS = [
        'instagram' => 90,
        'skool' => 90,
        'facebook' => 60,
        'linkedin' => 60,
        'x' => 45,
    ];

    public const PROBATION_DAYS_SEVERE = 14;

    public const PROBATION_HOURS_RATE_LIMIT = 48;

    public const FRICTION_ERROR_CODES = [
        'transient_dom_error',
        'cannot_message',
        'profile_unavailable',
        'pending_invite',
    ];

    public function evaluateAccount(
        string $platform,
        string $accountKey = 'default',
        ?int $teamId = null,
        ?Carbon $now = null
    ): SocialAccountHealth {
        $now = $now ? $now->copy() : now();
        $normalizedPlatform = strtolower(trim($platform));
        $normalizedAccountKey = trim($accountKey) !== '' ? trim($accountKey) : 'default';

        $existing = $this->findExisting($normalizedPlatform, $normalizedAccountKey, $teamId);

        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($normalizedAccountKey) ?? [$normalizedAccountKey];

        $campaigns = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('platform', $normalizedPlatform)
            ->whereIn('account_key', $expandedAccountKeys)
            ->get();

        $campaignIds = $campaigns->pluck('id')->all();
        $hasActiveCircuitBreaker = $campaigns->contains(
            fn (LinkedinCampaign $c): bool => $c->status === LinkedinCampaign::STATUS_CIRCUIT_BROKEN
        );

        $latestBroken = $campaigns
            ->filter(fn (LinkedinCampaign $c): bool => $c->circuit_broken_at !== null)
            ->sortByDesc('circuit_broken_at')
            ->first();

        $latestTripEvent = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('platform', $normalizedPlatform)
            ->whereIn('account_key', $expandedAccountKeys)
            ->where('action', LinkedinOutreachEvent::ACTION_CIRCUIT_BREAKER_TRIPPED)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        $candidateIncidentAt = $latestBroken?->circuit_broken_at;
        $candidateIncidentCode = $latestBroken?->circuit_broken_reason;

        if ($latestTripEvent?->occurred_at !== null) {
            $eventAt = Carbon::instance($latestTripEvent->occurred_at)->copy();
            $eventPayload = is_array($latestTripEvent->payload) ? $latestTripEvent->payload : [];
            $eventCode = isset($eventPayload['reason']) && is_string($eventPayload['reason']) && trim($eventPayload['reason']) !== ''
                ? strtolower(trim($eventPayload['reason']))
                : null;

            if ($candidateIncidentAt === null || $eventAt->gt($candidateIncidentAt)) {
                $candidateIncidentAt = $eventAt;
                $candidateIncidentCode = $eventCode ?? $candidateIncidentCode;
            }
        }

        $lastIncidentAt = $existing?->last_incident_at;
        $lastIncidentCode = $existing?->last_incident_code;
        $probationUntil = $existing?->probation_until;

        if ($candidateIncidentAt !== null && ($lastIncidentAt === null || $candidateIncidentAt->gt($lastIncidentAt))) {
            $lastIncidentAt = $candidateIncidentAt;
            $lastIncidentCode = $candidateIncidentCode;
            if ($lastIncidentCode !== null) {
                $derivedProbation = $this->computeProbationEnd($lastIncidentCode, $lastIncidentAt);
                if ($derivedProbation !== null && $derivedProbation->gt($now) && ($probationUntil === null || $derivedProbation->gt($probationUntil))) {
                    $probationUntil = $derivedProbation;
                }
            }
        }

        $probationActive = $probationUntil !== null && $probationUntil->gt($now);

        // 1. Trust & Incident Memory (0–35 pts)
        $trust = $this->evaluateTrust(
            $hasActiveCircuitBreaker,
            $probationActive,
            $probationUntil,
            $lastIncidentAt,
            $lastIncidentCode,
            $now
        );

        // 2. Velocity & Load (0–25 pts)
        $touchpoints24h = 0;
        if ($campaignIds !== []) {
            $touchpoints24h = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
                ->whereIn('linkedin_campaign_id', $campaignIds)
                ->where('occurred_at', '>=', $now->copy()->subHours(24))
                ->whereIn('action', [
                    LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                    LinkedinOutreachEvent::ACTION_DM_SENT,
                    'follow_sent',
                    'like_posts_sent',
                    'comment_sent',
                ])
                ->count();
        }
        $velocity = $this->evaluateVelocity($normalizedPlatform, $touchpoints24h);

        // 3. Engagement & Reputation (0–25 pts)
        $totalDms = (int) $campaigns->sum('dms_sent_count');
        $totalReplied = (int) $campaigns->sum('replied_count');
        $totalConnects = (int) $campaigns->sum('connects_sent_count');
        $totalAccepted = (int) $campaigns->sum('accepted_count');
        $engagement = $this->evaluateEngagement($totalDms, $totalReplied, $totalConnects, $totalAccepted);

        // 4. Soft Friction / Early Warnings (0–15 pts)
        $frictionCount24h = 0;
        if ($campaignIds !== []) {
            $frictionCount24h = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->whereIn('linkedin_campaign_id', $campaignIds)
                ->whereIn('last_error_code', self::FRICTION_ERROR_CODES)
                ->where('updated_at', '>=', $now->copy()->subHours(24))
                ->count();
        }
        $friction = $this->evaluateFriction($frictionCount24h, $touchpoints24h);

        $humanComments7d = 0;
        if ($existing) {
            $humanComments7d = ChannelWarmupLog::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('channel_type', ChannelWarmupLog::TYPE_SOCIAL)
                ->where('channel_id', $existing->id)
                ->where('action', ChannelWarmupLog::ACTION_HUMAN_COMMENT)
                ->where('occurred_at', '>=', $now->copy()->subDays(7))
                ->count();
        }

        if ($humanComments7d >= 5 && $engagement['score'] < 25) {
            $engagement['score'] = min(25, (int) $engagement['score'] + 5);
            $engagement['human_comments_7d'] = $humanComments7d;
            $engagement['message'] .= " Boosted by {$humanComments7d} proof-of-human comments in 7d.";
        } else {
            $engagement['human_comments_7d'] = $humanComments7d;
        }

        $verificationDelta = 0;
        $existingVerification = is_array($existing?->details['verification'] ?? null)
            ? $existing->details['verification']
            : null;
        $verificationRecommendations = [];

        if ($existing) {
            if ($existing->verification_status === SocialAccountHealth::VERIFICATION_NOT_FOUND) {
                $verificationDelta = -20;
                $verificationRecommendations[] = [
                    'check' => 'verification',
                    'title' => 'Social profile not found via Treg',
                    'summary' => 'Verify the profile URL/handle in Channel Hub — unverified or broken profiles hurt identity reputation.',
                ];
            } elseif ($existing->verification_status === SocialAccountHealth::VERIFICATION_VERIFIED && $existing->optimization_score !== null) {
                if ((int) $existing->optimization_score < 60) {
                    $verificationDelta = -8;
                    foreach ((array) ($existingVerification['recommendations'] ?? []) as $rec) {
                        if (is_array($rec)) {
                            $verificationRecommendations[] = $rec;
                        }
                    }
                } elseif ((int) $existing->optimization_score >= 80) {
                    $verificationDelta = 5;
                }
            }
        }

        $score = max(0, min(100, $trust['score'] + $velocity['score'] + $engagement['score'] + $friction['score'] + $verificationDelta));
        $status = $this->determineStatus($score, $hasActiveCircuitBreaker, $probationActive);

        // Policy (Decision 5A): auto-enforce safe pacing on critical (<50) or active probation,
        // and restore advisory mode automatically once auto-enforced conditions clear.
        $shouldAutoEnforce = $score < 50 || $status === SocialAccountHealth::STATUS_CRITICAL || $probationActive;
        $wasAutoEnforced = (bool) ($existing?->auto_enforced ?? false);
        $mode = $shouldAutoEnforce
            ? SocialAccountHealth::MODE_ENFORCED
            : ($wasAutoEnforced ? SocialAccountHealth::MODE_ADVISORY : ($existing?->mode ?: SocialAccountHealth::MODE_ADVISORY));

        $pacingPolicy = $this->buildPacingPolicy(
            $normalizedPlatform,
            $mode,
            $status,
            $probationActive,
            $probationUntil
        );

        if ($existing?->warmup_enabled) {
            $stagePolicy = SocialWarmupService::stagePolicy((int) ($existing->warmup_stage ?: 1));
            $pacingPolicy['warmup_enabled'] = true;
            $pacingPolicy['warmup_stage'] = $stagePolicy['stage'];
            $pacingPolicy['allow_dm'] = $stagePolicy['allow_dm'];
            $pacingPolicy['daily_cap_percent'] = min(
                (int) ($pacingPolicy['daily_cap_percent'] ?? 100),
                $stagePolicy['daily_cap_percent']
            );
        }

        $recommendations = array_values(array_filter(array_merge([
            $trust['fix'] ?? null,
            $velocity['fix'] ?? null,
            $engagement['fix'] ?? null,
            $friction['fix'] ?? null,
        ], $verificationRecommendations)));

        $details = [
            'trust' => $trust,
            'velocity' => $velocity,
            'engagement' => $engagement,
            'friction' => $friction,
            'pacing_policy' => $pacingPolicy,
            'recommendations' => $recommendations,
            'circuit_broken' => $hasActiveCircuitBreaker,
            'campaigns_count' => $campaigns->count(),
            'human_comments_7d' => $humanComments7d,
        ];

        if ($existingVerification !== null) {
            $details['verification'] = $existingVerification;
        }

        $attributes = [
            'team_id' => $teamId,
            'platform' => $normalizedPlatform,
            'account_key' => $normalizedAccountKey,
            'score' => $score,
            'status' => $status,
            'mode' => $mode,
            'auto_enforced' => $shouldAutoEnforce,
            'trust_score' => $trust['score'],
            'velocity_score' => $velocity['score'],
            'engagement_score' => $engagement['score'],
            'friction_score' => $friction['score'],
            'probation_until' => $probationUntil,
            'last_incident_at' => $lastIncidentAt,
            'last_incident_code' => $lastIncidentCode,
            'details' => $details,
            'checked_at' => $now,
        ];

        if ($existing) {
            $existing->fill($attributes);
            $existing->save();
            $record = $existing->refresh();
        } else {
            if (config('laravel-crm.discovery.auto_sweep_on_onboarding', true)) {
                $attributes['discovery_sweep_requested_at'] = $now;
            }
            $record = SocialAccountHealth::create($attributes);
        }

        if ($shouldAutoEnforce && ! $wasAutoEnforced) {
            ChannelWarmupLog::create([
                'team_id' => $teamId,
                'channel_type' => ChannelWarmupLog::TYPE_SOCIAL,
                'channel_id' => $record->id,
                'action' => ChannelWarmupLog::ACTION_AUTO_ENFORCE,
                'status' => 'enforced',
                'metadata' => [
                    'platform' => $normalizedPlatform,
                    'account_key' => $normalizedAccountKey,
                    'score' => $score,
                    'probation_active' => $probationActive,
                ],
                'occurred_at' => $now,
            ]);
        }

        return $record;
    }

    public function recordIncident(
        string $platform,
        string $accountKey,
        string $errorCode,
        ?int $teamId = null,
        ?Carbon $now = null
    ): SocialAccountHealth {
        $now = $now ? $now->copy() : now();
        $normalizedPlatform = strtolower(trim($platform));
        $normalizedAccountKey = trim($accountKey) !== '' ? trim($accountKey) : 'default';

        $existing = $this->findExisting($normalizedPlatform, $normalizedAccountKey, $teamId);
        $probationEnd = $this->computeProbationEnd($errorCode, $now);

        if ($existing) {
            $existing->last_incident_at = $now;
            $existing->last_incident_code = $errorCode;
            if ($probationEnd !== null && ($existing->probation_until === null || $probationEnd->gt($existing->probation_until))) {
                $existing->probation_until = $probationEnd;
            }
            $existing->save();
        } else {
            SocialAccountHealth::create([
                'team_id' => $teamId,
                'platform' => $normalizedPlatform,
                'account_key' => $normalizedAccountKey,
                'mode' => SocialAccountHealth::MODE_ADVISORY,
                'last_incident_at' => $now,
                'last_incident_code' => $errorCode,
                'probation_until' => $probationEnd,
                'checked_at' => $now,
            ]);
        }

        return $this->evaluateAccount($normalizedPlatform, $normalizedAccountKey, $teamId, $now);
    }

    public function clearProbation(SocialAccountHealth $health, ?Carbon $now = null): SocialAccountHealth
    {
        $health->probation_until = null;
        $health->save();

        return $this->evaluateAccount(
            $health->platform,
            $health->account_key,
            $health->team_id !== null ? (int) $health->team_id : null,
            $now
        );
    }

    public function evaluateAllConnectedAccounts(?int $teamId = null, ?Carbon $now = null): int
    {
        $now = $now ? $now->copy() : now();

        $campaigns = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q
            )
            ->get(['team_id', 'platform', 'account_key']);

        $targets = [];
        foreach ($campaigns as $campaign) {
            $platform = $campaign->effectivePlatform();
            $accountKey = $campaign->effectiveAccountKey();
            $tId = $campaign->team_id !== null ? (int) $campaign->team_id : null;
            $key = ($tId ?? 'null').'|'.$platform.'|'.$accountKey;
            $targets[$key] = [
                'team_id' => $tId,
                'platform' => $platform,
                'account_key' => $accountKey,
            ];
        }

        $count = 0;
        foreach ($targets as $target) {
            $this->evaluateAccount($target['platform'], $target['account_key'], $target['team_id'], $now);
            $count++;
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function toWorkerPayload(SocialAccountHealth $health): array
    {
        return [
            'platform' => $health->platform,
            'account_key' => $health->account_key,
            'score' => (int) $health->score,
            'status' => $health->status,
            'mode' => $health->mode ?: SocialAccountHealth::MODE_ADVISORY,
            'probation_active' => $health->isProbationActive(),
            'probation_until' => $health->probation_until?->toIso8601String(),
            'pacing_policy' => $health->pacingPolicy(),
            'recommendations' => $health->recommendations(),
            'checked_at' => $health->checked_at?->toIso8601String(),
        ];
    }

    protected function findExisting(string $platform, string $accountKey, ?int $teamId): ?SocialAccountHealth
    {
        return SocialAccountHealth::withoutGlobalScopes()
            ->where('platform', $platform)
            ->where('account_key', $accountKey)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->first();
    }

    protected function computeProbationEnd(string $errorCode, Carbon $incidentAt): ?Carbon
    {
        return match ($errorCode) {
            'account_suspended', 'captcha_detected' => $incidentAt->copy()->addDays(self::PROBATION_DAYS_SEVERE),
            'rate_limited' => $incidentAt->copy()->addHours(self::PROBATION_HOURS_RATE_LIMIT),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateTrust(
        bool $hasActiveCircuitBreaker,
        bool $probationActive,
        ?Carbon $probationUntil,
        ?Carbon $lastIncidentAt,
        ?string $lastIncidentCode,
        Carbon $now
    ): array {
        $score = 35;
        $status = SocialAccountHealth::CHECK_PASS;
        $message = 'No recent safety challenges or account restrictions.';
        $fix = null;

        if ($hasActiveCircuitBreaker) {
            $score = 0;
            $status = SocialAccountHealth::CHECK_FAIL;
            $message = 'Campaign circuit breaker is currently active ('.($lastIncidentCode ?: 'safety_block').').';
            $fix = [
                'check' => 'trust',
                'title' => 'Resolve active safety block before resuming',
                'summary' => 'Verify account standing in the native app and reset the circuit breaker only after cooldown.',
            ];
        } elseif ($probationActive && $probationUntil !== null) {
            $daysLeft = max(1, (int) ceil($now->diffInHours($probationUntil) / 24));
            $score = max(8, 35 - min(22, $daysLeft * 2));
            $status = SocialAccountHealth::CHECK_WARNING;
            $message = "Post-incident probation active ({$daysLeft}d remaining after ".($lastIncidentCode ?: 'safety event').').';
            $fix = [
                'check' => 'trust',
                'title' => 'Stay in post-incident probation ramp',
                'summary' => "Keep delays doubled and thread backfill disabled until {$probationUntil->toDateString()}.",
            ];
        } elseif ($lastIncidentAt !== null && $lastIncidentAt->gt($now->copy()->subDays(30))) {
            $score = 26;
            $status = SocialAccountHealth::CHECK_WARNING;
            $message = 'Recent safety incident logged '.$lastIncidentAt->diffForHumans($now).' ('.($lastIncidentCode ?: 'incident').').';
        }

        return [
            'status' => $status,
            'score' => $score,
            'max_score' => 35,
            'last_incident_code' => $lastIncidentCode,
            'last_incident_at' => $lastIncidentAt?->toIso8601String(),
            'probation_active' => $probationActive,
            'probation_until' => $probationUntil?->toIso8601String(),
            'message' => $message,
            'fix' => $fix,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateVelocity(string $platform, int $touchpoints24h): array
    {
        $ceiling = self::SAFE_DAILY_TOUCHPOINT_CEILINGS[$platform] ?? 50;
        $utilization = $ceiling > 0 ? round(($touchpoints24h / $ceiling) * 100, 1) : 0.0;

        if ($utilization <= 60.0) {
            return [
                'status' => SocialAccountHealth::CHECK_PASS,
                'score' => 25,
                'max_score' => 25,
                'touchpoints_24h' => $touchpoints24h,
                'safe_ceiling' => $ceiling,
                'utilization_percent' => $utilization,
                'message' => "{$touchpoints24h}/{$ceiling} touchpoints in last 24h ({$utilization}%).",
                'fix' => null,
            ];
        }

        if ($utilization <= 85.0) {
            return [
                'status' => SocialAccountHealth::CHECK_WARNING,
                'score' => 18,
                'max_score' => 25,
                'touchpoints_24h' => $touchpoints24h,
                'safe_ceiling' => $ceiling,
                'utilization_percent' => $utilization,
                'message' => "Elevated 24h velocity: {$touchpoints24h}/{$ceiling} touchpoints ({$utilization}%).",
                'fix' => [
                    'check' => 'velocity',
                    'title' => 'Increase inter-action spacing',
                    'summary' => "Keep {$platform} below 80% of its {$ceiling}/day safe ceiling and widen jitter.",
                ],
            ];
        }

        $score = $utilization <= 100.0 ? 10 : 4;

        return [
            'status' => SocialAccountHealth::CHECK_FAIL,
            'score' => $score,
            'max_score' => 25,
            'touchpoints_24h' => $touchpoints24h,
            'safe_ceiling' => $ceiling,
            'utilization_percent' => $utilization,
            'message' => "High 24h velocity: {$touchpoints24h}/{$ceiling} touchpoints ({$utilization}%).",
            'fix' => [
                'check' => 'velocity',
                'title' => 'Lower daily caps and pause idle backfill',
                'summary' => "Daily touchpoints ({$touchpoints24h}) are near or above the {$ceiling}/day safe ceiling.",
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateEngagement(
        int $dmsSent,
        int $replied,
        int $connectsSent,
        int $accepted
    ): array {
        $totalOutbound = $dmsSent + $connectsSent;
        if ($totalOutbound < 10) {
            return [
                'status' => SocialAccountHealth::CHECK_PASS,
                'score' => 20,
                'max_score' => 25,
                'reply_rate_percent' => null,
                'acceptance_rate_percent' => null,
                'sample_size' => $totalOutbound,
                'message' => "Insufficient sample size ({$totalOutbound} outbound actions); neutral score applied.",
                'fix' => null,
            ];
        }

        $replyRate = $dmsSent > 0 ? round(($replied / $dmsSent) * 100, 1) : null;
        $acceptRate = $connectsSent > 0 ? round(($accepted / $connectsSent) * 100, 1) : null;
        $effectiveRate = $replyRate ?? $acceptRate ?? 0.0;

        if ($effectiveRate >= 15.0) {
            return [
                'status' => SocialAccountHealth::CHECK_PASS,
                'score' => 25,
                'max_score' => 25,
                'reply_rate_percent' => $replyRate,
                'acceptance_rate_percent' => $acceptRate,
                'sample_size' => $totalOutbound,
                'message' => "Healthy engagement signal ({$effectiveRate}% response rate across {$totalOutbound} actions).",
                'fix' => null,
            ];
        }

        if ($effectiveRate >= 5.0) {
            return [
                'status' => SocialAccountHealth::CHECK_WARNING,
                'score' => 16,
                'max_score' => 25,
                'reply_rate_percent' => $replyRate,
                'acceptance_rate_percent' => $acceptRate,
                'sample_size' => $totalOutbound,
                'message' => "Moderate engagement ({$effectiveRate}% response rate).",
                'fix' => [
                    'check' => 'engagement',
                    'title' => 'Tighten targeting or opener personalization',
                    'summary' => 'Higher two-way reply rates significantly improve platform trust scores.',
                ],
            ];
        }

        return [
            'status' => SocialAccountHealth::CHECK_FAIL,
            'score' => 7,
            'max_score' => 25,
            'reply_rate_percent' => $replyRate,
            'acceptance_rate_percent' => $acceptRate,
            'sample_size' => $totalOutbound,
            'message' => "Low engagement ({$effectiveRate}% response rate across {$totalOutbound} outbound actions).",
            'fix' => [
                'check' => 'engagement',
                'title' => 'Reduce cold volume and improve reply rate',
                'summary' => 'High outbound volume with near-zero replies is a primary spam trigger.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateFriction(int $frictionCount24h, int $touchpoints24h): array
    {
        $denominator = max(1, $touchpoints24h + $frictionCount24h);
        $frictionRate = round(($frictionCount24h / $denominator) * 100, 1);

        if ($frictionCount24h <= 2 && $frictionRate < 15.0) {
            return [
                'status' => SocialAccountHealth::CHECK_PASS,
                'score' => 15,
                'max_score' => 15,
                'friction_events_24h' => $frictionCount24h,
                'friction_rate_percent' => $frictionRate,
                'message' => "Minimal soft friction ({$frictionCount24h} events in 24h).",
                'fix' => null,
            ];
        }

        if ($frictionCount24h <= 6 && $frictionRate < 30.0) {
            return [
                'status' => SocialAccountHealth::CHECK_WARNING,
                'score' => 9,
                'max_score' => 15,
                'friction_events_24h' => $frictionCount24h,
                'friction_rate_percent' => $frictionRate,
                'message' => "Elevated soft friction ({$frictionCount24h} DOM/invite-lock failures in 24h, {$frictionRate}%).",
                'fix' => [
                    'check' => 'friction',
                    'title' => 'Watch for silent soft blocks',
                    'summary' => 'Repeated transient DOM or cannot-message failures often precede a hard rate limit.',
                ],
            ];
        }

        return [
            'status' => SocialAccountHealth::CHECK_FAIL,
            'score' => 3,
            'max_score' => 15,
            'friction_events_24h' => $frictionCount24h,
            'friction_rate_percent' => $frictionRate,
            'message' => "High soft friction ({$frictionCount24h} failures in 24h, {$frictionRate}%).",
            'fix' => [
                'check' => 'friction',
                'title' => 'Slow down immediately and audit target list',
                'summary' => 'Frequent silent action failures or unavailable profiles signal shadow throttling.',
            ],
        ];
    }

    protected function determineStatus(int $score, bool $hasActiveCircuitBreaker, bool $probationActive): string
    {
        if ($hasActiveCircuitBreaker || $score < 50) {
            return SocialAccountHealth::STATUS_CRITICAL;
        }

        if ($probationActive || $score < 80) {
            return SocialAccountHealth::STATUS_WARNING;
        }

        return SocialAccountHealth::STATUS_HEALTHY;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildPacingPolicy(
        string $platform,
        string $mode,
        string $status,
        bool $probationActive,
        ?Carbon $probationUntil
    ): array {
        $minDelay = self::PROBATION_MIN_DELAY_SECONDS[$platform] ?? 60;

        // Hard safety guardrail: post-ban probation always applies conservative pacing even in advisory mode.
        if ($probationActive) {
            return [
                'mode' => $mode,
                'delay_multiplier' => 2.0,
                'daily_cap_percent' => 40,
                'disable_backfill' => true,
                'probation_active' => true,
                'probation_until' => $probationUntil?->toIso8601String(),
                'min_delay_seconds' => $minDelay,
            ];
        }

        if ($mode === SocialAccountHealth::MODE_ENFORCED && $status !== SocialAccountHealth::STATUS_HEALTHY) {
            return [
                'mode' => $mode,
                'delay_multiplier' => $status === SocialAccountHealth::STATUS_CRITICAL ? 2.5 : 1.5,
                'daily_cap_percent' => $status === SocialAccountHealth::STATUS_CRITICAL ? 30 : 60,
                'disable_backfill' => true,
                'probation_active' => false,
                'probation_until' => null,
                'min_delay_seconds' => $minDelay,
            ];
        }

        return [
            'mode' => $mode,
            'delay_multiplier' => 1.0,
            'daily_cap_percent' => 100,
            'disable_backfill' => false,
            'probation_active' => false,
            'probation_until' => null,
            'min_delay_seconds' => null,
        ];
    }
}
