<?php

namespace VentureDrake\LaravelCrm\Models;

use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class LinkedinOutreachEvent extends Model
{
    use BelongsToTeams;

    public const ACTION_CONNECT_SENT = 'connect_sent';

    public const ACTION_ACCEPTED = 'accepted';

    public const ACTION_DM_SENT = 'dm_sent';

    public const ACTION_EMAIL_SENT = 'email_sent';

    public const ACTION_FOLLOW_SENT = 'follow_sent';

    public const ACTION_LIKES_SENT = 'likes_sent';

    public const ACTION_COMMENT_SENT = 'comment_sent';

    public const ACTION_COMMENT_REPLY_DETECTED = 'comment_reply_detected';

    public const ACTION_LEVEL_LOCKED = 'level_locked';

    public const ACTION_REPLY_RECEIVED = 'reply_received';

    public const ACTION_SKIPPED = 'skipped';

    public const ACTION_DISCONNECTED = 'disconnected';

    public const ACTION_FAILED = 'failed';

    public const ACTION_CIRCUIT_BREAKER_TRIPPED = 'circuit_breaker_tripped';

    public const ACTION_STEP_RECONCILED = 'step_reconciled';

    public const ACTIONS = [
        self::ACTION_CONNECT_SENT,
        self::ACTION_ACCEPTED,
        self::ACTION_DM_SENT,
        self::ACTION_EMAIL_SENT,
        self::ACTION_FOLLOW_SENT,
        self::ACTION_LIKES_SENT,
        self::ACTION_COMMENT_SENT,
        self::ACTION_COMMENT_REPLY_DETECTED,
        self::ACTION_LEVEL_LOCKED,
        self::ACTION_REPLY_RECEIVED,
        self::ACTION_SKIPPED,
        self::ACTION_DISCONNECTED,
        self::ACTION_FAILED,
        self::ACTION_CIRCUIT_BREAKER_TRIPPED,
        self::ACTION_STEP_RECONCILED,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
    ];

    protected $casts = [
        'step' => 'integer',
        'payload' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'linkedin_outreach_events';
    }

    public function campaign()
    {
        return $this->belongsTo(LinkedinCampaign::class, 'linkedin_campaign_id');
    }

    public function recipient()
    {
        return $this->belongsTo(LinkedinCampaignRecipient::class, 'linkedin_campaign_recipient_id');
    }
}
