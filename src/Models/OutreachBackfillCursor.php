<?php

namespace VentureDrake\LaravelCrm\Models;

use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachBackfillCursor extends Model
{
    use BelongsToTeams;

    public const PRIORITY_MANUAL_REQUEST = 100;

    public const PRIORITY_CALL_SCHEDULED_OR_DEAL = 80;

    public const PRIORITY_STALE_INBOX = 70;

    public const PRIORITY_REPLIED = 60;

    public const PRIORITY_CONTACTED = 40;

    public const PRIORITY_INBOX_DISCOVERED = 20;

    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_STALE = 'stale';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETE,
        self::STATUS_STALE,
        self::STATUS_FAILED,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'priority' => self::PRIORITY_INBOX_DISCOVERED,
        'status' => self::STATUS_PENDING,
        'messages_synced_count' => 0,
        'attempts' => 0,
    ];

    protected $casts = [
        'priority' => 'integer',
        'messages_synced_count' => 'integer',
        'attempts' => 'integer',
        'oldest_synced_at' => 'datetime',
        'newest_synced_at' => 'datetime',
        'claimed_at' => 'datetime',
        'next_retry_at' => 'datetime',
        'last_backfilled_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_backfill_cursors';
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function person()
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function recipient()
    {
        return $this->belongsTo(LinkedinCampaignRecipient::class, 'linkedin_campaign_recipient_id');
    }

    public function candidate()
    {
        return $this->belongsTo(OutreachContactCandidate::class, 'candidate_id');
    }

    public function resolvedProfileUrl(): ?string
    {
        if ($this->recipient?->resolvedProfileUrl()) {
            return $this->recipient->resolvedProfileUrl();
        }

        $column = match ($this->platform) {
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'instagram',
            LinkedinCampaign::PLATFORM_FACEBOOK => 'facebook',
            LinkedinCampaign::PLATFORM_X => 'x_handle',
            LinkedinCampaign::PLATFORM_SKOOL => 'skool',
            default => 'linkedin',
        };

        $raw = trim((string) ($this->lead?->{$column} ?? $this->person?->{$column} ?? ''));
        if ($raw !== '' && (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://'))) {
            return $raw;
        }

        $handle = trim((string) $this->normalized_handle);
        if ($handle === '') {
            return null;
        }

        return match ($this->platform) {
            LinkedinCampaign::PLATFORM_LINKEDIN => 'https://www.linkedin.com/in/'.$handle,
            LinkedinCampaign::PLATFORM_X => 'https://x.com/'.ltrim($handle, '@'),
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'https://www.instagram.com/'.ltrim($handle, '@'),
            LinkedinCampaign::PLATFORM_FACEBOOK => 'https://www.facebook.com/'.ltrim($handle, '@'),
            LinkedinCampaign::PLATFORM_SKOOL => 'https://www.skool.com/@'.ltrim($handle, '@'),
            default => $handle,
        };
    }

    public static function isValidThreadUrl(?string $platform, ?string $url): bool
    {
        $trimmed = trim((string) $url);
        if ($trimmed === '' || (! str_starts_with($trimmed, 'http://') && ! str_starts_with($trimmed, 'https://'))) {
            return false;
        }

        $platform = strtolower(trim((string) $platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            return preg_match('~^https?://(?:[a-z0-9-]+\.)?linkedin\.com/(?:messaging/thread/(?!new(?:[/?#]|$))[^/?#]+|sales/inbox/(?!new(?:[/?#]|$)|compose(?:[/?#]|$))[^/?#]+)~i', $trimmed) === 1;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toClaimArray(): array
    {
        $personName = trim((string) ($this->person?->name ?? $this->lead?->person?->name ?? ''));
        $validThreadUrl = self::isValidThreadUrl($this->platform, $this->thread_url) ? $this->thread_url : null;

        return [
            'cursor_id' => $this->id,
            'lead_id' => $this->lead_id,
            'person_id' => $this->person_id,
            'recipient_id' => $this->linkedin_campaign_recipient_id,
            'platform' => $this->platform,
            'account_key' => $this->account_key,
            'handle' => $this->normalized_handle,
            'person_name' => $personName !== '' ? $personName : null,
            'profile_url' => $this->resolvedProfileUrl(),
            'thread_url' => $validThreadUrl,
            'priority' => (int) $this->priority,
            'status' => $this->status,
            'oldest_synced_at' => $this->oldest_synced_at?->toIso8601String(),
            'newest_synced_at' => $this->newest_synced_at?->toIso8601String(),
            'messages_synced_count' => (int) $this->messages_synced_count,
            'attempts' => (int) $this->attempts,
            'claimed_at' => $this->claimed_at?->toIso8601String(),
            'last_backfilled_at' => $this->last_backfilled_at?->toIso8601String(),
        ];
    }
}
