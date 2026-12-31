<?php

namespace VentureDrake\LaravelCrm\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OpportunitySearch extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const SCHEDULE_MANUAL = 'manual';

    public const SCHEDULE_HOURLY = 'hourly';

    public const SCHEDULE_EVERY_6H = 'every_6h';

    public const SCHEDULE_DAILY = 'daily';

    /** @var array<string, string> */
    public const SCHEDULES = [
        self::SCHEDULE_MANUAL => 'Manual',
        self::SCHEDULE_HOURLY => 'Hourly',
        self::SCHEDULE_EVERY_6H => 'Every 6 Hours',
        self::SCHEDULE_DAILY => 'Daily',
    ];

    public const DEFAULT_MIN_INTENT_SCORE = 75;

    public const DEFAULT_MAX_POST_AGE_DAYS = 7;

    public const DEFAULT_REDDIT_MAX_COMMENT_COUNT = 50;

    public const DEFAULT_X_MIN_INTENT_SCORE = 75;

    public const DEFAULT_X_MAX_POST_AGE_HOURS = 24;

    public const DEFAULT_X_MAX_REPLY_COUNT = 50;

    public const DEFAULT_X_AUTHOR_DEDUPE_DAYS = 30;

    public const DEFAULT_LINKEDIN_AUTHOR_DEDUPE_DAYS = 30;

    public const DEFAULT_INSTAGRAM_AUTHOR_DEDUPE_DAYS = 30;

    public const DEFAULT_FACEBOOK_AUTHOR_DEDUPE_DAYS = 30;

    public const PLATFORM_HACKERNEWS = 'hackernews';

    public const HN_TRIGGER_AFTER_COMMENT = 'after_comment';

    public const HN_TRIGGER_AFTER_REPLY = 'after_reply';

    public const HN_TRIGGER_ON_DISCOVERY = 'on_discovery';

    /** @var array<string, string> */
    public const HN_TRIGGER_MODES = [
        self::HN_TRIGGER_AFTER_COMMENT => 'After HN Comment (Recommended)',
        self::HN_TRIGGER_AFTER_REPLY => 'After Author Reply',
        self::HN_TRIGGER_ON_DISCOVERY => 'Direct on Discovery (Show/Launch HN)',
    ];

    /** @var array<string, string> */
    public const HN_TYPES = [
        'ask_hn' => 'Ask HN',
        'show_hn' => 'Show HN',
        'launch_hn' => 'Launch HN',
        'story' => 'Stories',
        'comment' => 'Comments',
    ];

    /** @var array<int, string> */
    public const DEFAULT_HN_TYPES = ['ask_hn', 'show_hn', 'launch_hn'];

    /** @var array<int, string> */
    public const DEFAULT_HN_CHANNEL_PRIORITY = [
        LinkedinCampaign::PLATFORM_EMAIL,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        LinkedinCampaign::PLATFORM_X,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'min_intent_score' => self::DEFAULT_MIN_INTENT_SCORE,
        'max_post_age_days' => self::DEFAULT_MAX_POST_AGE_DAYS,
        'schedule' => self::SCHEDULE_MANUAL,
        'hn_trigger_mode' => self::HN_TRIGGER_AFTER_COMMENT,
        'is_active' => true,
        'last_discovered_count' => 0,
        'last_enrolled_count' => 0,
    ];

    protected $casts = [
        'target_subreddits' => 'array',
        'excluded_subreddits' => 'array',
        'target_handles' => 'array',
        'hn_types' => 'array',
        'target_campaign_ids' => 'array',
        'channel_priority' => 'array',
        'min_intent_score' => 'integer',
        'max_post_age_days' => 'integer',
        'max_post_age_hours' => 'integer',
        'max_comment_count' => 'integer',
        'is_active' => 'boolean',
        'last_run_at' => 'datetime',
        'last_discovered_count' => 'integer',
        'last_enrolled_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $search): void {
            if (empty($search->external_id)) {
                $search->external_id = (string) Str::uuid();
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix', 'crm_').'opportunity_searches';
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(LinkedinCampaign::class, 'linkedin_campaign_id');
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class, 'opportunity_search_id');
    }

    public function effectivePlatform(): string
    {
        $platform = strtolower(trim((string) ($this->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN)));

        return match ($platform) {
            'twitter' => LinkedinCampaign::PLATFORM_X,
            'ig' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'fb' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'hn', 'hacker_news' => self::PLATFORM_HACKERNEWS,
            default => $platform,
        };
    }

    public function isHackerNews(): bool
    {
        return $this->effectivePlatform() === self::PLATFORM_HACKERNEWS;
    }

    public function isReddit(): bool
    {
        return $this->effectivePlatform() === LinkedinCampaign::PLATFORM_REDDIT;
    }

    public function isX(): bool
    {
        return $this->effectivePlatform() === LinkedinCampaign::PLATFORM_X;
    }

    public function isInstagram(): bool
    {
        return $this->effectivePlatform() === LinkedinCampaign::PLATFORM_INSTAGRAM;
    }

    public function isLinkedIn(): bool
    {
        return $this->effectivePlatform() === LinkedinCampaign::PLATFORM_LINKEDIN;
    }

    public function isFacebook(): bool
    {
        return $this->effectivePlatform() === LinkedinCampaign::PLATFORM_FACEBOOK;
    }

    public function isLinkedToCampaign(): bool
    {
        if ($this->linkedin_campaign_id !== null) {
            return true;
        }

        return $this->resolvedTargetCampaignIds() !== [];
    }

    public function resolvedHnTriggerMode(): string
    {
        $mode = strtolower(trim((string) ($this->hn_trigger_mode ?? self::HN_TRIGGER_AFTER_COMMENT)));

        return array_key_exists($mode, self::HN_TRIGGER_MODES)
            ? $mode
            : self::HN_TRIGGER_AFTER_COMMENT;
    }

    /**
     * @return array<int, string>
     */
    public function resolvedHnTypes(): array
    {
        $raw = is_array($this->hn_types) ? $this->hn_types : [];
        $valid = array_values(array_unique(array_filter(
            array_map(static fn ($t): string => strtolower(trim((string) $t)), $raw),
            static fn (string $t): bool => array_key_exists($t, self::HN_TYPES)
        )));

        return $valid !== [] ? $valid : self::DEFAULT_HN_TYPES;
    }

    /**
     * @return array<string, int>
     */
    public function resolvedTargetCampaignIds(): array
    {
        $raw = is_array($this->target_campaign_ids) ? $this->target_campaign_ids : [];
        $allowed = self::DEFAULT_HN_CHANNEL_PRIORITY;
        $resolved = [];

        foreach ($raw as $channel => $id) {
            $key = strtolower(trim((string) $channel));
            if (in_array($key, $allowed, true) && is_numeric($id) && (int) $id > 0) {
                $resolved[$key] = (int) $id;
            }
        }

        return $resolved;
    }

    /**
     * @return array<int, string>
     */
    public function resolvedChannelPriority(): array
    {
        $raw = is_array($this->channel_priority) ? $this->channel_priority : [];
        $allowed = self::DEFAULT_HN_CHANNEL_PRIORITY;
        $valid = array_values(array_unique(array_filter(
            array_map(static fn ($c): string => strtolower(trim((string) $c)), $raw),
            static fn (string $c): bool => in_array($c, $allowed, true)
        )));

        return $valid !== [] ? $valid : self::DEFAULT_HN_CHANNEL_PRIORITY;
    }

    public function isDueToRun(?CarbonInterface $now = null): bool
    {
        if (! $this->is_active || $this->schedule === self::SCHEDULE_MANUAL) {
            return false;
        }

        if ($this->last_run_at === null) {
            return true;
        }

        $timestamp = $now ? Carbon::instance($now) : now();
        $intervalHours = match ($this->schedule) {
            self::SCHEDULE_HOURLY => 1,
            self::SCHEDULE_EVERY_6H => 6,
            default => 24,
        };

        return $this->last_run_at->copy()->addHours($intervalHours)->lte($timestamp);
    }

    public function effectiveMinIntentScore(): int
    {
        if ($this->min_intent_score !== null && $this->min_intent_score > 0) {
            return (int) $this->min_intent_score;
        }

        return self::DEFAULT_MIN_INTENT_SCORE;
    }

    public function effectiveMaxPostAgeHours(): int
    {
        if ($this->max_post_age_hours !== null && $this->max_post_age_hours > 0) {
            return (int) $this->max_post_age_hours;
        }

        if ($this->isX()) {
            return self::DEFAULT_X_MAX_POST_AGE_HOURS;
        }

        return max(1, (int) ($this->max_post_age_days ?: self::DEFAULT_MAX_POST_AGE_DAYS)) * 24;
    }

    public function effectiveMaxCommentCount(): ?int
    {
        if ($this->max_comment_count !== null) {
            return max(0, (int) $this->max_comment_count);
        }

        if ($this->isX()) {
            return self::DEFAULT_X_MAX_REPLY_COUNT;
        }

        if ($this->isReddit()) {
            return self::DEFAULT_REDDIT_MAX_COMMENT_COUNT;
        }

        return null;
    }

    public function resolvedMaxCommentCount(): ?int
    {
        return $this->effectiveMaxCommentCount();
    }

    /**
     * @return array<int, string>
     */
    public static function normalizeSubredditList(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $items = is_array($raw)
            ? $raw
            : preg_split('/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($items)) {
            return [];
        }

        $normalized = [];
        $seen = [];

        foreach ($items as $item) {
            $value = trim((string) $item);
            if ($value === '') {
                continue;
            }

            if (preg_match('#reddit\.com/r/([A-Za-z0-9_]+)#i', $value, $matches) === 1) {
                $value = $matches[1];
            } else {
                $value = preg_replace('#^/?r/#i', '', $value) ?? $value;
                $value = trim($value, "/ \t\n\r\0\x0B");
            }

            if ($value === '' || ! preg_match('/^[A-Za-z0-9_]{2,50}$/', $value)) {
                continue;
            }

            $key = strtolower($value);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $normalized[] = $value;
        }

        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    public function resolvedTargetSubreddits(): array
    {
        return self::normalizeSubredditList($this->target_subreddits);
    }

    /**
     * @return array<int, string>
     */
    public function resolvedExcludedSubreddits(): array
    {
        return self::normalizeSubredditList($this->excluded_subreddits);
    }

    /**
     * Resolve per-search Instagram target handles, falling back to WorkspaceProfile defaults when empty.
     *
     * @return array<int, string>
     */
    public function resolvedTargetHandles(?WorkspaceProfile $profile = null): array
    {
        $raw = $this->target_handles;
        $searchHandles = (is_array($raw) || is_string($raw))
            ? WorkspaceProfile::sanitizeInstagramHandles($raw)
            : [];

        if ($searchHandles !== []) {
            return $searchHandles;
        }

        return $profile ? $profile->resolvedInstagramTargetHandles() : [];
    }
}
