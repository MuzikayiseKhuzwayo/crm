<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachActivity extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const TYPE_MESSAGE_SENT = 'message_sent';

    public const TYPE_MESSAGE_RECEIVED = 'message_received';

    public const TYPE_CONNECTION_SENT = 'connection_sent';

    public const TYPE_CONNECTION_ACCEPTED = 'connection_accepted';

    public const TYPE_FOLLOW = 'follow';

    public const TYPE_LIKE = 'like';

    public const TYPE_COMMENT = 'comment';

    public const ACTIVITY_TYPES = [
        self::TYPE_MESSAGE_SENT,
        self::TYPE_MESSAGE_RECEIVED,
        self::TYPE_CONNECTION_SENT,
        self::TYPE_CONNECTION_ACCEPTED,
        self::TYPE_FOLLOW,
        self::TYPE_LIKE,
        self::TYPE_COMMENT,
    ];

    public const ACTOR_USER = 'user';

    public const ACTOR_LEAD = 'lead';

    public const ACTOR_SYSTEM = 'system';

    public const DIRECTION_OUTBOUND = 'outbound';

    public const DIRECTION_INBOUND = 'inbound';

    public const PLATFORM_EMAIL = 'email';

    public const SOURCE_WORKER = 'worker';

    public const SOURCE_THREAD_SCRAPE = 'thread_scrape';

    public const SOURCE_INBOX_SYNC = 'inbox_sync';

    public const SOURCE_THREAD_RECONCILE = 'thread_reconcile';

    public const SOURCE_IMAP_BACKFILL = 'imap_backfill';

    public const SOURCE_MANUAL = 'manual';

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'actor' => self::ACTOR_USER,
        'source' => self::SOURCE_WORKER,
    ];

    protected $casts = [
        'step' => 'integer',
        'metadata' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_activities';
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function person()
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function campaign()
    {
        return $this->belongsTo(LinkedinCampaign::class, 'linkedin_campaign_id');
    }

    public function recipient()
    {
        return $this->belongsTo(LinkedinCampaignRecipient::class, 'linkedin_campaign_recipient_id');
    }

    public function activities()
    {
        return $this->morphMany(Activity::class, 'recordable');
    }

    public function platformLabel(): string
    {
        return match (strtolower((string) $this->platform)) {
            self::PLATFORM_EMAIL => 'Email',
            LinkedinCampaign::PLATFORM_SKOOL => 'Skool',
            LinkedinCampaign::PLATFORM_X => 'X',
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'Instagram',
            LinkedinCampaign::PLATFORM_FACEBOOK => 'Facebook',
            default => 'LinkedIn',
        };
    }

    public function activityTypeLabel(): string
    {
        if (strtolower((string) $this->platform) === self::PLATFORM_EMAIL) {
            return match ($this->activity_type) {
                self::TYPE_MESSAGE_SENT => 'Email Sent',
                self::TYPE_MESSAGE_RECEIVED => 'Email Received',
                default => ucwords(str_replace('_', ' ', (string) $this->activity_type)),
            };
        }

        return match ($this->activity_type) {
            self::TYPE_MESSAGE_SENT => 'DM Sent',
            self::TYPE_MESSAGE_RECEIVED => 'Reply Received',
            self::TYPE_CONNECTION_SENT => 'Connection Sent',
            self::TYPE_CONNECTION_ACCEPTED => 'Connection Accepted',
            self::TYPE_FOLLOW => 'Followed',
            self::TYPE_LIKE => 'Liked Posts',
            self::TYPE_COMMENT => 'Comment Posted',
            default => ucwords(str_replace('_', ' ', (string) $this->activity_type)),
        };
    }

    public function headline(?string $actorName = null): string
    {
        $platform = $this->platformLabel();
        $isLead = $this->actor === self::ACTOR_LEAD;
        $subject = $actorName ?: ($isLead ? ($this->sender_name ?: ($this->person?->name ?? 'Lead')) : 'You');

        if (strtolower((string) $this->platform) === self::PLATFORM_EMAIL) {
            return match ($this->activity_type) {
                self::TYPE_MESSAGE_SENT,
                self::TYPE_MESSAGE_RECEIVED => "{$subject} sent an {$platform}",
                default => "{$subject} logged {$platform} outreach",
            };
        }

        return match ($this->activity_type) {
            self::TYPE_MESSAGE_SENT => "{$subject} sent a {$platform} DM",
            self::TYPE_MESSAGE_RECEIVED => "{$subject} replied on {$platform}",
            self::TYPE_CONNECTION_SENT => "{$subject} sent a {$platform} connection request",
            self::TYPE_CONNECTION_ACCEPTED => "{$subject} accepted {$platform} connection",
            self::TYPE_FOLLOW => "{$subject} followed on {$platform}",
            self::TYPE_LIKE => "{$subject} liked posts on {$platform}",
            self::TYPE_COMMENT => "{$subject} commented on {$platform}",
            default => "{$subject} logged {$platform} outreach",
        };
    }

    public static function computeContentHash(
        string $activityType,
        ?string $body,
        ?string $fallbackKey = null
    ): string {
        $trimmedBody = trim((string) $body);

        if ($trimmedBody !== '') {
            return LinkedinOutreachMessage::computeContentHash($trimmedBody);
        }

        $key = strtolower(trim($activityType)).'|'.strtolower(trim((string) $fallbackKey));

        return hash('sha256', $key);
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->external_id,
            'lead_id' => $this->lead_id,
            'person_id' => $this->person_id,
            'campaign_id' => $this->campaign?->external_id,
            'recipient_id' => $this->recipient?->external_id,
            'platform' => $this->platform,
            'account_key' => $this->account_key,
            'activity_type' => $this->activity_type,
            'actor' => $this->actor,
            'direction' => $this->direction,
            'step' => $this->step,
            'body' => $this->body,
            'sender_name' => $this->sender_name,
            'sender_handle' => $this->sender_handle,
            'source' => $this->source,
            'thread_url' => $this->thread_url,
            'metadata' => $this->metadata ?? [],
            'occurred_at' => $this->occurred_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
