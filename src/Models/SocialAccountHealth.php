<?php

namespace VentureDrake\LaravelCrm\Models;

use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class SocialAccountHealth extends Model
{
    use BelongsToTeams;

    public const STATUS_HEALTHY = 'healthy';

    public const STATUS_WARNING = 'warning';

    public const STATUS_CRITICAL = 'critical';

    public const MODE_ADVISORY = 'advisory';

    public const MODE_ENFORCED = 'enforced';

    public const CHECK_PASS = 'pass';

    public const CHECK_WARNING = 'warning';

    public const CHECK_FAIL = 'fail';

    public const VERIFICATION_UNVERIFIED = 'unverified';

    public const VERIFICATION_VERIFIED = 'verified';

    public const VERIFICATION_NOT_FOUND = 'not_found';

    public const VERIFICATION_FAILED = 'failed';

    protected $guarded = ['id'];

    protected $casts = [
        'score' => 'integer',
        'trust_score' => 'integer',
        'velocity_score' => 'integer',
        'engagement_score' => 'integer',
        'friction_score' => 'integer',
        'warmup_enabled' => 'boolean',
        'warmup_stage' => 'integer',
        'warmup_started_at' => 'datetime',
        'warmup_daily_cap_override' => 'integer',
        'warmup_target_cap' => 'integer',
        'auto_enforced' => 'boolean',
        'probation_until' => 'datetime',
        'last_incident_at' => 'datetime',
        'details' => 'array',
        'checked_at' => 'datetime',
        'discovery_sweep_requested_at' => 'datetime',
        'last_discovery_sweep_at' => 'datetime',
        'optimization_score' => 'integer',
        'verified_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'social_account_healths';
    }

    public function channelIdentity()
    {
        return $this->belongsTo(ChannelIdentity::class, 'channel_identity_id');
    }

    public function isProbationActive(?\DateTimeInterface $asOf = null): bool
    {
        if ($this->probation_until === null) {
            return false;
        }

        return $asOf !== null
            ? $this->probation_until->greaterThan($asOf)
            : $this->probation_until->isFuture();
    }

    public function isHealthy(): bool
    {
        return $this->status === self::STATUS_HEALTHY;
    }

    public function isCritical(): bool
    {
        return $this->status === self::STATUS_CRITICAL;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recommendations(): array
    {
        $recommendations = $this->details['recommendations'] ?? [];

        return is_array($recommendations) ? $recommendations : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function pacingPolicy(): array
    {
        $policy = $this->details['pacing_policy'] ?? null;
        if (is_array($policy)) {
            $policy['delay_multiplier'] = (float) ($policy['delay_multiplier'] ?? 1.0);

            return $policy;
        }

        $probationActive = $this->isProbationActive();

        return [
            'mode' => $this->mode ?: self::MODE_ADVISORY,
            'delay_multiplier' => $probationActive ? 2.0 : 1.0,
            'daily_cap_percent' => $probationActive ? 40 : 100,
            'disable_backfill' => $probationActive,
            'probation_active' => $probationActive,
            'probation_until' => $this->probation_until?->toIso8601String(),
            'min_delay_seconds' => $probationActive ? 90 : null,
        ];
    }
}
