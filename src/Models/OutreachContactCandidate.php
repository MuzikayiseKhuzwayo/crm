<?php

namespace VentureDrake\LaravelCrm\Models;

use App\User;
use Illuminate\Database\Eloquent\SoftDeletes;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachContactCandidate extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const SOURCE_INBOX_THREAD = 'inbox_thread';

    public const SOURCE_CONNECTIONS_LIST = 'connections_list';

    public const SOURCE_IMAP_SENT = 'imap_sent';

    public const SOURCE_IMAP_INBOX = 'imap_inbox';

    public const DISCOVERY_SOURCES = [
        self::SOURCE_INBOX_THREAD,
        self::SOURCE_CONNECTIONS_LIST,
        self::SOURCE_IMAP_SENT,
        self::SOURCE_IMAP_INBOX,
    ];

    public const STATUS_PENDING_TRIAGE = 'pending_triage';

    public const STATUS_PROMOTED_LEAD = 'promoted_lead';

    public const STATUS_SAVED_CONTACT = 'saved_contact';

    public const STATUS_IGNORED = 'ignored';

    public const STATUSES = [
        self::STATUS_PENDING_TRIAGE,
        self::STATUS_PROMOTED_LEAD,
        self::STATUS_SAVED_CONTACT,
        self::STATUS_IGNORED,
    ];

    public const DISPOSITION_LEAD = 'lead';

    public const DISPOSITION_CONTACT = 'contact';

    public const DISPOSITION_IGNORE = 'ignore';

    public const DISPOSITIONS = [
        self::DISPOSITION_LEAD,
        self::DISPOSITION_CONTACT,
        self::DISPOSITION_IGNORE,
    ];

    public const MAX_SAMPLE_MESSAGES = 10;

    protected $guarded = ['id'];

    protected $attributes = [
        'account_key' => 'default',
        'status' => self::STATUS_PENDING_TRIAGE,
        'message_count' => 0,
    ];

    protected $casts = [
        'message_count' => 'integer',
        'first_interaction_at' => 'datetime',
        'last_interaction_at' => 'datetime',
        'sample_messages' => 'array',
        'ai_confidence' => 'float',
        'classified_at' => 'datetime',
        'triaged_at' => 'datetime',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $candidate): void {
            if (empty($candidate->external_id)) {
                $candidate->external_id = Uuid::uuid4()->toString();
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_contact_candidates';
    }

    public function suggestedChannelIdentity()
    {
        return $this->belongsTo(ChannelIdentity::class, 'suggested_channel_identity_id');
    }

    public function promotedLead()
    {
        return $this->belongsTo(Lead::class, 'promoted_lead_id');
    }

    public function person()
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function triagedBy()
    {
        $userModel = config('auth.providers.users.model', User::class);

        return $this->belongsTo($userModel, 'triaged_by_user_id');
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'external_id' => $this->external_id,
            'platform' => $this->platform,
            'account_key' => $this->account_key,
            'normalized_handle' => $this->normalized_handle,
            'email' => $this->email,
            'display_name' => $this->display_name,
            'headline' => $this->headline,
            'company_name' => $this->company_name,
            'profile_url' => $this->profile_url,
            'thread_url' => $this->thread_url,
            'discovery_source' => $this->discovery_source,
            'status' => $this->status,
            'message_count' => (int) $this->message_count,
            'first_interaction_at' => $this->first_interaction_at?->toIso8601String(),
            'last_interaction_at' => $this->last_interaction_at?->toIso8601String(),
            'sample_messages' => is_array($this->sample_messages) ? $this->sample_messages : [],
            'suggested_disposition' => $this->suggested_disposition,
            'suggested_channel_identity_id' => $this->suggested_channel_identity_id,
            'ai_confidence' => $this->ai_confidence,
            'ai_summary' => $this->ai_summary,
            'ai_reasoning' => $this->ai_reasoning,
            'classified_at' => $this->classified_at?->toIso8601String(),
            'triaged_by_user_id' => $this->triaged_by_user_id,
            'triaged_at' => $this->triaged_at?->toIso8601String(),
            'promoted_lead_id' => $this->promoted_lead_id,
            'person_id' => $this->person_id,
            'metadata' => is_array($this->metadata) ? $this->metadata : [],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
