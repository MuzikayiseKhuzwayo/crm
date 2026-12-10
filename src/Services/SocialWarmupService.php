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
     * @return array{stage: int, label: string, daily_cap_percent: int, allow_dm: bool, engagement_only: bool, min_days_to_advance: int}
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
            ],
            self::STAGE_LOW_VOLUME => [
                'stage' => 2,
                'label' => 'Stage 2 · Low-Volume Connects & DMs',
                'daily_cap_percent' => 50,
                'allow_dm' => true,
                'engagement_only' => false,
                'min_days_to_advance' => 10,
            ],
            default => [
                'stage' => 3,
                'label' => 'Stage 3 · Full Cadence',
                'daily_cap_percent' => 100,
                'allow_dm' => true,
                'engagement_only' => false,
                'min_days_to_advance' => 0,
            ],
        };
    }

    /**
     * Advance eligible social warmup accounts and rescore identities.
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
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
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
            $social->isProbationActive()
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
            ],
            'occurred_at' => $timestamp,
        ]);

        return true;
    }
}
