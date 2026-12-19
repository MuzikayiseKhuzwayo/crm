<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class SocialWarmupService
{
    public const STAGE_ENGAGEMENT_ONLY = 1;

    public const STAGE_LOW_VOLUME = 2;

    public const STAGE_FULL_CADENCE = 3;

    /**
     * @return array{stage: int, label: string, daily_cap_percent: int, allow_dm: bool, engagement_only: bool, min_days_to_advance: int, min_human_comments: int}
     */
    public static function stagePolicy(int $stage): array
    {
        return match ($stage) {
            self::STAGE_ENGAGEMENT_ONLY => [
                'stage' => 1,
                'label' => 'Stage 1 · Passive & Engagement-Only',
                'daily_cap_percent' => 25,
                'allow_dm' => false,
                'engagement_only' => true,
                'min_days_to_advance' => 4,
                'min_human_comments' => 5,
            ],
            self::STAGE_LOW_VOLUME => [
                'stage' => 2,
                'label' => 'Stage 2 · Low-Volume Connects & DMs',
                'daily_cap_percent' => 50,
                'allow_dm' => true,
                'engagement_only' => false,
                'min_days_to_advance' => 10,
                'min_human_comments' => 15,
            ],
            default => [
                'stage' => 3,
                'label' => 'Stage 3 · Full Cadence',
                'daily_cap_percent' => 100,
                'allow_dm' => true,
                'engagement_only' => false,
                'min_days_to_advance' => 0,
                'min_human_comments' => 0,
            ],
        };
    }

    /**
     * Record a human comment/engagement action as proof-of-human warmup credit.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordHumanEngagement(
        string $platform,
        string $accountKey = 'default',
        ?int $teamId = null,
        array $metadata = [],
        ?CarbonInterface $now = null
    ): ChannelWarmupLog {
        $timestamp = $now ? Carbon::instance($now) : now();
        $normalizedPlatform = self::normalizePlatform($platform);
        $normalizedAccountKey = trim($accountKey) !== '' ? trim($accountKey) : 'default';

        $social = SocialAccountHealth::withoutGlobalScopes()
            ->where('platform', $normalizedPlatform)
            ->where('account_key', $normalizedAccountKey)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->first();

        if (! $social) {
            $social = SocialAccountHealth::create([
                'team_id' => $teamId,
                'platform' => $normalizedPlatform,
                'account_key' => $normalizedAccountKey,
                'score' => 95,
                'status' => SocialAccountHealth::STATUS_HEALTHY,
                'mode' => SocialAccountHealth::MODE_ADVISORY,
                'warmup_enabled' => false,
                'warmup_stage' => self::STAGE_ENGAGEMENT_ONLY,
                'warmup_started_at' => $timestamp,
                'checked_at' => $timestamp,
            ]);
        } elseif ($social->warmup_enabled && $social->warmup_started_at === null) {
            $social->update(['warmup_started_at' => $timestamp]);
        }

        return ChannelWarmupLog::create([
            'team_id' => $social->team_id,
            'channel_type' => ChannelWarmupLog::TYPE_SOCIAL,
            'channel_id' => $social->id,
            'action' => ChannelWarmupLog::ACTION_HUMAN_COMMENT,
            'status' => 'completed',
            'metadata' => array_merge([
                'platform' => $normalizedPlatform,
                'account_key' => $normalizedAccountKey,
            ], $metadata),
            'occurred_at' => $timestamp,
        ]);
    }

    public function humanCommentCount(SocialAccountHealth $social, ?CarbonInterface $since = null): int
    {
        $query = ChannelWarmupLog::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('channel_type', ChannelWarmupLog::TYPE_SOCIAL)
            ->where('channel_id', $social->id)
            ->where('action', ChannelWarmupLog::ACTION_HUMAN_COMMENT);

        if ($since !== null) {
            $query->where('occurred_at', '>=', Carbon::instance($since));
        }

        return $query->count();
    }

    /**
     * @return array{days_elapsed: int, min_days: int, human_comments: int, min_human_comments: int, ready_to_advance: bool}
     */
    public function warmupProgress(SocialAccountHealth $social, ?CarbonInterface $now = null): array
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $currentStage = max(1, min(3, (int) ($social->warmup_stage ?: 1)));
        $policy = self::stagePolicy($currentStage);
        $startedAt = $social->warmup_started_at ?? $social->created_at ?? $timestamp;
        $daysElapsed = (int) $startedAt->diffInDays($timestamp);
        $humanComments = $this->humanCommentCount($social, $social->warmup_started_at);

        $ready = $currentStage < self::STAGE_FULL_CADENCE
            && ! $social->isProbationActive($timestamp)
            && (int) $social->score >= 75
            && (! $social->last_incident_at || ! $social->last_incident_at->gt($timestamp->copy()->subHours(48)))
            && $daysElapsed >= $policy['min_days_to_advance']
            && $humanComments >= $policy['min_human_comments'];

        return [
            'days_elapsed' => $daysElapsed,
            'min_days' => $policy['min_days_to_advance'],
            'human_comments' => $humanComments,
            'min_human_comments' => $policy['min_human_comments'],
            'ready_to_advance' => $ready,
        ];
    }

    /**
     * Advance eligible social warmup accounts across all teams (or a specific team).
     *
     * @return array{checked: int, advanced: int, held: int}
     */
    public function tickAll(?int $teamId = null, ?CarbonInterface $now = null): array
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $summary = ['checked' => 0, 'advanced' => 0, 'held' => 0];

        $accounts = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId)
            )
            ->where('warmup_enabled', true)
            ->get();

        foreach ($accounts as $social) {
            $summary['checked']++;

            if ($this->tickAccount($social, $timestamp)) {
                $summary['advanced']++;
            } else {
                $summary['held']++;
            }
        }

        return $summary;
    }

    public function tickAccount(SocialAccountHealth $social, ?CarbonInterface $now = null): bool
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $currentStage = max(1, min(3, (int) ($social->warmup_stage ?: 1)));

        if ($currentStage >= self::STAGE_FULL_CADENCE) {
            return false;
        }

        // Hold progression if in probation, critical/warning (<75), or had an incident within 48h.
        if (
            $social->isProbationActive($timestamp)
            || (int) $social->score < 75
            || ($social->last_incident_at && $social->last_incident_at->gt($timestamp->copy()->subHours(48)))
        ) {
            return false;
        }

        $startedAt = $social->warmup_started_at ?? $social->created_at ?? $timestamp;
        $daysElapsed = (int) $startedAt->diffInDays($timestamp);
        $policy = self::stagePolicy($currentStage);

        if ($daysElapsed < $policy['min_days_to_advance']) {
            return false;
        }

        $humanComments = $this->humanCommentCount($social, $social->warmup_started_at);
        if ($humanComments < $policy['min_human_comments']) {
            return false;
        }

        $nextStage = $currentStage + 1;
        $social->update([
            'warmup_stage' => $nextStage,
        ]);

        ChannelWarmupLog::create([
            'team_id' => $social->team_id,
            'channel_type' => ChannelWarmupLog::TYPE_SOCIAL,
            'channel_id' => $social->id,
            'action' => ChannelWarmupLog::ACTION_STAGE_ADVANCE,
            'status' => 'completed',
            'metadata' => [
                'platform' => $social->platform,
                'account_key' => $social->account_key,
                'from_stage' => $currentStage,
                'to_stage' => $nextStage,
                'human_comments' => $humanComments,
                'days_elapsed' => $daysElapsed,
            ],
            'occurred_at' => $timestamp,
        ]);

        return true;
    }

    public static function normalizePlatform(string $platform): string
    {
        $normalized = strtolower(trim($platform));

        return match ($normalized) {
            'twitter' => 'x',
            'ig' => 'instagram',
            'fb' => 'facebook',
            'li' => 'linkedin',
            default => $normalized !== '' ? $normalized : 'linkedin',
        };
    }
}
