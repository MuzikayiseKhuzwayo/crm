<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class PreCallTouchpoint extends Model
{
    use BelongsToTeams;

    public const TOUCH_T_MINUS_7D = 't_minus_7d';

    public const TOUCH_T_MINUS_24H = 't_minus_24h';

    public const TOUCH_DAY_OF_MORNING = 't_day_of_morning';

    public const TOUCH_T_MINUS_15M = 't_minus_15m';

    public const TOUCH_KEYS = [
        self::TOUCH_T_MINUS_7D,
        self::TOUCH_T_MINUS_24H,
        self::TOUCH_DAY_OF_MORNING,
        self::TOUCH_T_MINUS_15M,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SENT = 'sent';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_SENT,
        self::STATUS_SKIPPED,
        self::STATUS_CANCELLED,
        self::STATUS_FAILED,
    ];

    public const SKIP_BOOKED_WITHIN_6_DAYS = 'booked_within_6_days';

    public const SKIP_MEETING_BEFORE_10AM = 'meeting_before_10am_local';

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'is_reply' => false,
    ];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'sent_at' => 'datetime',
        'attachments' => 'array',
        'is_reply' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $touchpoint): void {
            if (empty($touchpoint->external_id)) {
                $touchpoint->external_id = Uuid::uuid4()->toString();
            }
            if ($touchpoint->attachments === null) {
                $touchpoint->attachments = [];
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'pre_call_touchpoints';
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(PreCallBooking::class, 'pre_call_booking_id');
    }

    public function touchLabel(): string
    {
        return match ($this->touch_key) {
            self::TOUCH_T_MINUS_7D => 'T-7d Anchor',
            self::TOUCH_T_MINUS_24H => 'T-24h VSL Briefing',
            self::TOUCH_DAY_OF_MORNING => 'Day-Of Morning Check-In',
            self::TOUCH_T_MINUS_15M => 'T-15m Direct Link',
            default => $this->touch_key,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'external_id' => $this->external_id,
            'pre_call_booking_id' => $this->pre_call_booking_id,
            'touch_key' => $this->touch_key,
            'touch_label' => $this->touchLabel(),
            'scheduled_for' => $this->scheduled_for?->copy()->utc()->toIso8601String(),
            'subject' => $this->subject,
            'body' => $this->body,
            'attachments' => $this->attachments ?? [],
            'is_reply' => (bool) $this->is_reply,
            'status' => $this->status,
            'skip_reason' => $this->skip_reason,
            'sent_at' => $this->sent_at?->copy()->utc()->toIso8601String(),
            'message_id' => $this->message_id,
            'error_message' => $this->error_message,
        ];
    }
}
