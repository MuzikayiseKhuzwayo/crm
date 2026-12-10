<?php

namespace VentureDrake\LaravelCrm\Models;

use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class EmailDomainHealth extends Model
{
    use BelongsToTeams;

    public const STATUS_HEALTHY = 'healthy';

    public const STATUS_WARNING = 'warning';

    public const STATUS_CRITICAL = 'critical';

    public const CHECK_PASS = 'pass';

    public const CHECK_WARNING = 'warning';

    public const CHECK_FAIL = 'fail';

    public const CHECK_MISSING = 'missing';

    protected $guarded = ['id'];

    protected $casts = [
        'score' => 'integer',
        'details' => 'array',
        'checked_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'email_domain_healths';
    }

    public function channelIdentity()
    {
        return $this->belongsTo(ChannelIdentity::class, 'channel_identity_id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recommendations(): array
    {
        $recommendations = $this->details['recommendations'] ?? [];

        return is_array($recommendations) ? $recommendations : [];
    }

    public function isHealthy(): bool
    {
        return $this->status === self::STATUS_HEALTHY;
    }

    public function isCritical(): bool
    {
        return $this->status === self::STATUS_CRITICAL;
    }
}
