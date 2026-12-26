<?php

namespace VentureDrake\LaravelCrm\Models;

use App\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class MeetingOutcome extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const MODE_INTERNAL_OPS = 'internal_ops';

    public const MODE_EXTERNAL_REVENUE = 'external_revenue';

    public const MODES = [
        self::MODE_INTERNAL_OPS,
        self::MODE_EXTERNAL_REVENUE,
    ];

    public const ATTENDANCE_HELD = 'held';

    public const ATTENDANCE_NO_SHOW_EXTERNAL = 'no_show_external';

    public const ATTENDANCE_NO_SHOW_HOST = 'no_show_host';

    public const ATTENDANCE_RESCHEDULED = 'rescheduled';

    public const ATTENDANCE_CANCELLED = 'cancelled';

    public const ATTENDANCE_STATUSES = [
        self::ATTENDANCE_HELD,
        self::ATTENDANCE_NO_SHOW_EXTERNAL,
        self::ATTENDANCE_NO_SHOW_HOST,
        self::ATTENDANCE_RESCHEDULED,
        self::ATTENDANCE_CANCELLED,
    ];

    public const OUTCOME_HIT = 'hit';

    public const OUTCOME_MISS = 'miss';

    public const OUTCOME_STATUSES = [
        self::OUTCOME_HIT,
        self::OUTCOME_MISS,
    ];

    public const LAG_PENDING = 'pending_7d';

    public const LAG_VERIFIED = 'verified';

    public const LAG_FALSE_HIT = 'false_hit';

    public const LAG_NA = 'n_a';

    public const LAG_STATUSES = [
        self::LAG_PENDING,
        self::LAG_VERIFIED,
        self::LAG_FALSE_HIT,
        self::LAG_NA,
    ];

    public const ARTIFACT_DECISION = 'decision';

    public const ARTIFACT_TASK = 'task';

    public const ARTIFACT_DEAL_STAGE = 'deal_stage';

    public const ARTIFACT_NEXT_MEETING = 'next_meeting';

    public const ARTIFACT_DISQUALIFIED = 'disqualified';

    public const ARTIFACT_TYPES = [
        self::ARTIFACT_DECISION,
        self::ARTIFACT_TASK,
        self::ARTIFACT_DEAL_STAGE,
        self::ARTIFACT_NEXT_MEETING,
        self::ARTIFACT_DISQUALIFIED,
    ];

    public const DEFECT_STATUS_THEATER = 'status_theater';

    public const DEFECT_MISSING_DECISION_MAKER = 'missing_decision_maker';

    public const DEFECT_UNPREPARED_SCOPE = 'unprepared_scope';

    public const DEFECT_ORPHAN_ACTION = 'orphan_action';

    public const DEFECT_HOLLOW_CLOSE = 'hollow_close';

    public const DEFECT_RE_LITIGATED = 're_litigated';

    public const DEFECT_ZOMBIE_RECURRING = 'zombie_recurring';

    public const DEFECT_CODES = [
        self::DEFECT_STATUS_THEATER,
        self::DEFECT_MISSING_DECISION_MAKER,
        self::DEFECT_UNPREPARED_SCOPE,
        self::DEFECT_ORPHAN_ACTION,
        self::DEFECT_HOLLOW_CLOSE,
        self::DEFECT_RE_LITIGATED,
        self::DEFECT_ZOMBIE_RECURRING,
    ];

    public const PROVIDER_GOOGLE_MEET_GEMINI = 'google_meet_gemini';

    public const PROVIDER_FIREFLIES = 'fireflies';

    public const PROVIDER_FATHOM = 'fathom';

    public const PROVIDER_OTTER = 'otter';

    public const PROVIDER_GRANOLA = 'granola';

    public const PROVIDER_READ_AI = 'read_ai';

    public const PROVIDER_ZOOM = 'zoom';

    public const PROVIDER_TEAMS = 'teams';

    public const PROVIDER_EMAIL_FORWARD = 'email_forward';

    public const PROVIDER_MANUAL = 'manual';

    public const PROVIDERS = [
        self::PROVIDER_GOOGLE_MEET_GEMINI,
        self::PROVIDER_FIREFLIES,
        self::PROVIDER_FATHOM,
        self::PROVIDER_OTTER,
        self::PROVIDER_GRANOLA,
        self::PROVIDER_READ_AI,
        self::PROVIDER_ZOOM,
        self::PROVIDER_TEAMS,
        self::PROVIDER_EMAIL_FORWARD,
        self::PROVIDER_MANUAL,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'mode' => self::MODE_EXTERNAL_REVENUE,
        'attendance_status' => self::ATTENDANCE_HELD,
        'lag_status' => self::LAG_NA,
        'source_provider' => self::PROVIDER_MANUAL,
        'attendee_count' => 2,
        'person_hours' => 0,
        'orphan_action_count' => 0,
    ];

    protected $casts = [
        'meeting_at' => 'datetime',
        'prepared_at' => 'datetime',
        'lag_audited_at' => 'datetime',
        'false_hit_at' => 'datetime',
        'duration_minutes' => 'float',
        'person_hours' => 'float',
        'host_talk_share_pct' => 'float',
        'external_talk_share_pct' => 'float',
        'closer_score' => 'integer',
        'attendee_count' => 'integer',
        'orphan_action_count' => 'integer',
        'prep_brief' => 'array',
        'closer_breakdown' => 'array',
        'canonical_artifact' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $outcome): void {
            if (empty($outcome->external_id)) {
                $outcome->external_id = Uuid::uuid4()->toString();
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'meeting_outcomes';
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'meeting_id');
    }

    public function preCallBooking(): BelongsTo
    {
        return $this->belongsTo(PreCallBooking::class, 'pre_call_booking_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class, 'deal_id');
    }

    public function nextMeeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class, 'next_meeting_id');
    }

    public function ownerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_owner_id');
    }

    public function tasks(): MorphMany
    {
        return $this->morphMany(Task::class, 'taskable');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'external_id' => $this->external_id,
            'team_id' => $this->team_id,
            'meeting_id' => $this->meeting_id,
            'pre_call_booking_id' => $this->pre_call_booking_id,
            'lead_id' => $this->lead_id,
            'deal_id' => $this->deal_id,
            'next_meeting_id' => $this->next_meeting_id,
            'user_owner_id' => $this->user_owner_id,
            'mode' => $this->mode,
            'series_key' => $this->series_key,
            'decision_topic_key' => $this->decision_topic_key,
            'title' => $this->title,
            'meeting_at' => $this->meeting_at?->copy()->utc()->toIso8601String(),
            'duration_minutes' => $this->duration_minutes,
            'attendee_count' => $this->attendee_count,
            'person_hours' => $this->person_hours,
            'success_criterion' => $this->success_criterion,
            'prepared_at' => $this->prepared_at?->copy()->utc()->toIso8601String(),
            'prep_brief' => $this->prep_brief,
            'attendance_status' => $this->attendance_status,
            'outcome_status' => $this->outcome_status,
            'lag_status' => $this->lag_status,
            'artifact_type' => $this->artifact_type,
            'artifact_summary' => $this->artifact_summary,
            'defect_code' => $this->defect_code,
            'lag_audited_at' => $this->lag_audited_at?->copy()->utc()->toIso8601String(),
            'false_hit_at' => $this->false_hit_at?->copy()->utc()->toIso8601String(),
            'source_provider' => $this->source_provider,
            'external_doc_id' => $this->external_doc_id,
            'external_doc_url' => $this->external_doc_url,
            'host_talk_share_pct' => $this->host_talk_share_pct,
            'external_talk_share_pct' => $this->external_talk_share_pct,
            'closer_score' => $this->closer_score,
            'closer_breakdown' => $this->closer_breakdown,
            'orphan_action_count' => $this->orphan_action_count,
            'canonical_artifact' => $this->canonical_artifact,
            'created_at' => $this->created_at?->copy()->utc()->toIso8601String(),
            'updated_at' => $this->updated_at?->copy()->utc()->toIso8601String(),
        ];
    }
}
