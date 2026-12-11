<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachReplyDraft extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const INTENT_INTERESTED = 'INTERESTED';

    public const INTENT_QUESTION = 'QUESTION';

    public const INTENT_OBJECTION = 'OBJECTION';

    public const INTENT_REFERRAL = 'REFERRAL';

    public const INTENT_OOO = 'OOO';

    public const INTENT_POLITE_REPLY = 'POLITE_REPLY';

    public const INTENT_NOT_INTERESTED = 'NOT_INTERESTED';

    public const INTENT_UNSUBSCRIBE = 'UNSUBSCRIBE';

    public const INTENTS = [
        self::INTENT_INTERESTED,
        self::INTENT_QUESTION,
        self::INTENT_OBJECTION,
        self::INTENT_REFERRAL,
        self::INTENT_OOO,
        self::INTENT_POLITE_REPLY,
        self::INTENT_NOT_INTERESTED,
        self::INTENT_UNSUBSCRIBE,
    ];

    public const SAFE_AUTONOMOUS_INTENTS = [
        self::INTENT_INTERESTED,
        self::INTENT_QUESTION,
        self::INTENT_OOO,
        self::INTENT_REFERRAL,
    ];

    public const STATUS_PENDING_HITL = 'pending_hitl';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_AUTO_QUEUED = 'auto_queued';

    public const STATUS_EDITED_APPROVED = 'edited_approved';

    public const STATUS_ESCALATED = 'escalated';

    public const STATUS_SENT = 'sent';

    public const STATUS_DISCARDED = 'discarded';

    public const STATUSES = [
        self::STATUS_PENDING_HITL,
        self::STATUS_APPROVED,
        self::STATUS_AUTO_QUEUED,
        self::STATUS_EDITED_APPROVED,
        self::STATUS_ESCALATED,
        self::STATUS_SENT,
        self::STATUS_DISCARDED,
    ];

    public const QUEUED_FOR_SEND_STATUSES = [
        self::STATUS_APPROVED,
        self::STATUS_AUTO_QUEUED,
        self::STATUS_EDITED_APPROVED,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'confidence' => 0.0,
        'requires_escalation' => false,
        'status' => self::STATUS_PENDING_HITL,
    ];

    protected $casts = [
        'confidence' => 'float',
        'requires_escalation' => 'boolean',
        'metadata' => 'array',
        'approved_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $draft): void {
            if (empty($draft->external_id)) {
                $draft->external_id = (string) Str::uuid();
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_reply_drafts';
    }

    public function recipient()
    {
        return $this->belongsTo(LinkedinCampaignRecipient::class, 'recipient_id');
    }

    public function campaign()
    {
        return $this->belongsTo(LinkedinCampaign::class, 'campaign_id');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function isQueuedForSend(): bool
    {
        return in_array($this->status, self::QUEUED_FOR_SEND_STATUSES, true);
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'external_id' => $this->external_id,
            'team_id' => $this->team_id,
            'recipient_id' => $this->recipient_id,
            'recipient_external_id' => $this->recipient?->external_id,
            'campaign_id' => $this->campaign_id,
            'lead_id' => $this->lead_id,
            'platform' => $this->platform,
            'inbound_message_hash' => $this->inbound_message_hash,
            'inbound_text' => $this->inbound_text,
            'intent' => $this->intent,
            'confidence' => round((float) $this->confidence, 4),
            'requires_escalation' => (bool) $this->requires_escalation,
            'escalation_reason' => $this->escalation_reason,
            'draft_text' => $this->draft_text,
            'status' => $this->status,
            'approval_outcome' => $this->approval_outcome,
            'model_used' => $this->model_used,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
