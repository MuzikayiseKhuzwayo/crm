<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class PreCallBooking extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const STATUS_ARMED = 'armed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_RESCHEDULED = 'rescheduled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_ARMED,
        self::STATUS_COMPLETED,
        self::STATUS_RESCHEDULED,
        self::STATUS_CANCELLED,
    ];

    public const DISPATCHABLE_STATUSES = [
        self::STATUS_ARMED,
        self::STATUS_RESCHEDULED,
    ];

    public const DEFAULT_BRIEFING_URL = 'https://techfusion-ventures.xyz/briefing';

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => self::STATUS_ARMED,
        'prospect_timezone' => 'Africa/Johannesburg',
        'briefing_url' => self::DEFAULT_BRIEFING_URL,
    ];

    protected $casts = [
        'attendee_emails' => 'array',
        'meeting_at' => 'datetime',
        'thread_message_ids' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $booking): void {
            if (empty($booking->external_id)) {
                $booking->external_id = Uuid::uuid4()->toString();
            }
            if ($booking->thread_message_ids === null) {
                $booking->thread_message_ids = [];
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'pre_call_bookings';
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class, 'email_account_id');
    }

    public function touchpoints(): HasMany
    {
        return $this->hasMany(PreCallTouchpoint::class, 'pre_call_booking_id')
            ->orderByRaw("CASE touch_key
                WHEN 't_minus_7d' THEN 1
                WHEN 't_minus_24h' THEN 2
                WHEN 't_day_of_morning' THEN 3
                WHEN 't_minus_15m' THEN 4
                ELSE 5 END");
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $touchpoints = $this->relationLoaded('touchpoints')
            ? $this->touchpoints->map(fn (PreCallTouchpoint $tp) => $tp->toApiArray())->values()->all()
            : [];

        return [
            'id' => $this->id,
            'external_id' => $this->external_id,
            'team_id' => $this->team_id,
            'lead_id' => $this->lead_id,
            'person_id' => $this->person_id,
            'attendee_emails' => $this->attendee_emails ?? [],
            'meeting_at' => $this->meeting_at?->copy()->utc()->toIso8601String(),
            'prospect_timezone' => $this->prospect_timezone,
            'meeting_url' => $this->meeting_url,
            'briefing_url' => $this->briefing_url,
            'prospect_context' => $this->prospect_context,
            'subject' => $this->subject,
            'status' => $this->status,
            'thread_message_ids' => $this->thread_message_ids ?? [],
            'touchpoints' => $touchpoints,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
