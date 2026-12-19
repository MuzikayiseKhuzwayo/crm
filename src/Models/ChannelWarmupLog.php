<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class ChannelWarmupLog extends Model
{
    use BelongsToTeams;

    public const TYPE_EMAIL = 'email';

    public const TYPE_SOCIAL = 'social';

    public const ACTION_CROSS_SEND = 'cross_send';

    public const ACTION_CROSS_REPLY = 'cross_reply';

    public const ACTION_STAGE_ADVANCE = 'stage_advance';

    public const ACTION_AUTO_ENFORCE = 'auto_enforce';

    public const ACTION_HUMAN_COMMENT = 'human_comment';

    public const ACTION_TREG_VERIFY = 'treg_verify';

    protected $guarded = ['id'];

    protected $casts = [
        'metadata' => 'array',
        'occurred_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            if (empty($log->external_id)) {
                $log->external_id = (string) Str::uuid();
            }
            if (empty($log->occurred_at)) {
                $log->occurred_at = now();
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'channel_warmup_logs';
    }
}
