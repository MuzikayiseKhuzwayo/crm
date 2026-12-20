<?php

namespace VentureDrake\LaravelCrm\Models;

use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class AlertDigestItem extends Model
{
    use BelongsToTeams;

    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_INFO = 'info';

    public const SEVERITY_SUCCESS = 'success';

    public const CATEGORY_MONITOR = 'monitor';

    public const CATEGORY_TASK = 'task';

    public const CATEGORY_CALL = 'call';

    public const CATEGORY_MEETING = 'meeting';

    public const CATEGORY_LUNCH = 'lunch';

    public const CATEGORY_CHAT = 'chat';

    public const CATEGORY_GENERAL = 'general';

    protected $guarded = ['id'];

    protected $casts = [
        'occurrences' => 'integer',
        'metadata_json' => 'array',
        'occurred_at' => 'datetime',
        'digested_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix', 'crm_').'alert_digest_items';
    }

    public function severityWeight(): int
    {
        return match ($this->severity) {
            self::SEVERITY_CRITICAL => 0,
            self::SEVERITY_WARNING => 1,
            self::SEVERITY_INFO => 2,
            self::SEVERITY_SUCCESS => 3,
            default => 4,
        };
    }
}
