<?php

namespace VentureDrake\LaravelCrm\Models;

use App\User;
use Illuminate\Database\Eloquent\SoftDeletes;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;
use VentureDrake\LaravelCrm\Traits\SearchFilters;

class LinkedinCampaign extends Model
{
    use BelongsToTeams;
    use SearchFilters;
    use SoftDeletes;

    public const PLATFORM_LINKEDIN = 'linkedin';

    public const PLATFORM_SKOOL = 'skool';

    public const PLATFORM_X = 'x';

    public const PLATFORM_INSTAGRAM = 'instagram';

    public const PLATFORM_FACEBOOK = 'facebook';

    public const PLATFORM_EMAIL = 'email';

    public const PLATFORM_REDDIT = 'reddit';

    public const PLATFORMS = [
        self::PLATFORM_LINKEDIN,
        self::PLATFORM_SKOOL,
        self::PLATFORM_X,
        self::PLATFORM_INSTAGRAM,
        self::PLATFORM_FACEBOOK,
        self::PLATFORM_EMAIL,
        self::PLATFORM_REDDIT,
    ];

    public const DEFAULT_REDDIT_DAILY_COMMENT_LIMIT = 5;

    public const DEFAULT_REDDIT_PER_SUBREDDIT_DAILY_LIMIT = 2;

    public const PERSONA_DUBSTRATA = 'dubstrata';

    public const PERSONA_TECHFUSION_AUTOMATA = 'techfusion_automata';

    public const DEFAULT_SKOOL_WEEKLY_DM_LIMIT = 8;

    public const DEFAULT_X_DAILY_COMMENT_LIMIT = 12;

    public const DEFAULT_X_HOURLY_COMMENT_LIMIT = 3;

    public const DEFAULT_X_DAILY_FOLLOW_LIMIT = 15;

    public const DEFAULT_X_DAILY_DM_LIMIT = 10;

    public const DEFAULT_X_WEEKLY_DM_LIMIT = 50;

    public const DEFAULT_X_MIN_DELAY_SECONDS = 240;

    public const DEFAULT_X_MAX_DELAY_SECONDS = 600;

    public const DEFAULT_INSTAGRAM_HOURLY_COMMENT_LIMIT = 6;

    public const DEFAULT_INSTAGRAM_HOURLY_FOLLOW_LIMIT = 8;

    public const DEFAULT_INSTAGRAM_HOURLY_DM_LIMIT = 6;

    public const DEFAULT_INSTAGRAM_HOURLY_TOTAL_LIMIT = 16;

    public const DEFAULT_INSTAGRAM_DAILY_COMMENT_LIMIT = 25;

    public const DEFAULT_INSTAGRAM_DAILY_FOLLOW_LIMIT = 35;

    public const DEFAULT_INSTAGRAM_DAILY_DM_LIMIT = 25;

    public const DEFAULT_INSTAGRAM_DAILY_MESSAGE_REQUEST_LIMIT = 18;

    public const DEFAULT_INSTAGRAM_MIN_DELAY_SECONDS = 180;

    public const DEFAULT_INSTAGRAM_MAX_DELAY_SECONDS = 420;

    public const DEFAULT_INSTAGRAM_RATE_LIMIT_COOLDOWN_HOURS = 12;

    public const DEFAULT_FACEBOOK_DAILY_COMMENT_LIMIT = 20;

    public const DEFAULT_FACEBOOK_DAILY_DM_LIMIT = 10;

    public const DEFAULT_FACEBOOK_WEEKLY_DM_LIMIT = 45;

    public const DEFAULT_FACEBOOK_DAILY_CONNECT_LIMIT = 10;

    public const DEFAULT_FACEBOOK_WEEKLY_CONNECT_LIMIT = 45;

    public const DEFAULT_FACEBOOK_DAILY_FOLLOW_LIMIT = 15;

    public const DEFAULT_FACEBOOK_MIN_DELAY_SECONDS = 240;

    public const DEFAULT_FACEBOOK_MAX_DELAY_SECONDS = 480;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CIRCUIT_BROKEN = 'circuit_broken';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_CIRCUIT_BROKEN,
        self::STATUS_COMPLETED,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => self::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => self::STATUS_DRAFT,
        'priority' => 0,
        'warmup_enabled' => false,
        'warmup_cap_percent' => 40,
        'daily_connect_limit' => 15,
        'daily_dm_limit' => 30,
        'weekly_connect_limit' => 80,
        'daily_follow_limit' => 30,
        'daily_like_limit' => 60,
        'daily_comment_limit' => 15,
        'min_delay_seconds' => 180,
        'max_delay_seconds' => 420,
        'active_days' => '[1,2,3,4,5]',
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
        'total_recipients' => 0,
        'connects_sent_count' => 0,
        'accepted_count' => 0,
        'dms_sent_count' => 0,
        'replied_count' => 0,
        'failed_count' => 0,
    ];

    protected $casts = [
        'sequence_steps' => 'array',
        'active_days' => 'array',
        'rotation_enabled' => 'boolean',
        'priority' => 'integer',
        'warmup_enabled' => 'boolean',
        'warmup_cap_percent' => 'integer',
        'daily_connect_limit' => 'integer',
        'daily_dm_limit' => 'integer',
        'weekly_dm_limit' => 'integer',
        'weekly_connect_limit' => 'integer',
        'daily_follow_limit' => 'integer',
        'daily_like_limit' => 'integer',
        'daily_comment_limit' => 'integer',
        'per_subreddit_daily_limit' => 'integer',
        'min_delay_seconds' => 'integer',
        'max_delay_seconds' => 'integer',
        'active_start_hour' => 'integer',
        'active_end_hour' => 'integer',
        'circuit_broken_at' => 'datetime',
        'last_worker_heartbeat_at' => 'datetime',
        'total_recipients' => 'integer',
        'connects_sent_count' => 'integer',
        'accepted_count' => 'integer',
        'dms_sent_count' => 'integer',
        'replied_count' => 'integer',
        'failed_count' => 'integer',
        'asset_modal_delay_seconds' => 'integer',
        'brand_kit_json' => 'array',
        'asset_blueprint_json' => 'array',
    ];

    protected $searchable = [
        'name',
        'account_key',
    ];

    protected $filterable = [
        'status',
        'platform',
        'account_key',
        'user_owner_id',
    ];

    public function getSearchable()
    {
        return $this->searchable;
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'linkedin_campaigns';
    }

    public function recipients()
    {
        return $this->hasMany(LinkedinCampaignRecipient::class, 'linkedin_campaign_id');
    }

    public function opportunitySearches()
    {
        return $this->hasMany(OpportunitySearch::class, 'linkedin_campaign_id');
    }

    public function emailAccount()
    {
        return $this->belongsTo(EmailAccount::class, 'email_account_id');
    }

    public function events()
    {
        return $this->hasMany(LinkedinOutreachEvent::class, 'linkedin_campaign_id');
    }

    public function ownerUser()
    {
        return $this->belongsTo(User::class, 'user_owner_id');
    }

    public function createdByUser()
    {
        return $this->belongsTo(User::class, 'user_created_id');
    }

    public function updatedByUser()
    {
        return $this->belongsTo(User::class, 'user_updated_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isCircuitBroken(): bool
    {
        return $this->status === self::STATUS_CIRCUIT_BROKEN;
    }

    public function effectivePlatform(): string
    {
        return strtolower((string) ($this->platform ?: self::PLATFORM_LINKEDIN));
    }

    public function isHitlOnlyPlatform(): bool
    {
        return $this->effectivePlatform() === self::PLATFORM_REDDIT;
    }

    public function effectivePerSubredditDailyLimit(): int
    {
        $base = $this->per_subreddit_daily_limit !== null
            ? max(1, (int) $this->per_subreddit_daily_limit)
            : self::DEFAULT_REDDIT_PER_SUBREDDIT_DAILY_LIMIT;

        return $this->effectiveLimit($base);
    }

    public function effectiveAccountKey(): string
    {
        return trim((string) ($this->account_key ?: 'default')) ?: 'default';
    }

    public function effectiveLimit(int $baseLimit): int
    {
        if (! $this->warmup_enabled) {
            return max(0, $baseLimit);
        }

        $percent = max(1, min(100, (int) ($this->warmup_cap_percent ?: 40)));

        return max(1, (int) floor(($baseLimit * $percent) / 100));
    }

    public function effectiveWeeklyDmLimit(): ?int
    {
        if ($this->weekly_dm_limit !== null) {
            return $this->effectiveLimit((int) $this->weekly_dm_limit);
        }

        if ($this->effectivePlatform() === self::PLATFORM_SKOOL) {
            return $this->effectiveLimit(self::DEFAULT_SKOOL_WEEKLY_DM_LIMIT);
        }

        return null;
    }

    /**
     * Conservative anti-shadowban Stage 3 defaults for X Opportunity-Driven campaigns.
     *
     * @return array<string, mixed>
     */
    public static function xOpportunityDefaults(): array
    {
        return [
            'platform' => self::PLATFORM_X,
            'daily_comment_limit' => self::DEFAULT_X_DAILY_COMMENT_LIMIT,
            'daily_follow_limit' => self::DEFAULT_X_DAILY_FOLLOW_LIMIT,
            'daily_dm_limit' => self::DEFAULT_X_DAILY_DM_LIMIT,
            'weekly_dm_limit' => self::DEFAULT_X_WEEKLY_DM_LIMIT,
            'min_delay_seconds' => self::DEFAULT_X_MIN_DELAY_SECONDS,
            'max_delay_seconds' => self::DEFAULT_X_MAX_DELAY_SECONDS,
            'sequence_steps' => self::xOpportunitySequenceSteps(),
        ];
    }

    /**
     * Default X Opportunity-Driven sequence:
     * Step 1: comment on focal tweet (0m),
     * Step 2: follow author (15-45m jitter),
     * Step 3: post-context DM (4-24h, accelerated immediately on tweet reply).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function xOpportunitySequenceSteps(): array
    {
        return [
            [
                'step' => 1,
                'action' => 'comment',
                'delay_hours' => 0,
                'delay_minutes' => 0,
            ],
            [
                'step' => 2,
                'action' => 'follow',
                'delay_hours' => 0,
                'delay_minutes_min' => 15,
                'delay_minutes_max' => 45,
            ],
            [
                'step' => 3,
                'action' => 'dm',
                'delay_hours_min' => 4,
                'delay_hours_max' => 24,
                'body' => 'Saw your post earlier — dropped a quick note in the replies. Happy to share more detail here if helpful.',
            ],
        ];
    }

    /**
     * Stage 3 full-cadence defaults for Instagram Opportunity-Driven campaigns
     * (paired with rolling hourly caps and SocialWarmupService stage scaling).
     *
     * @return array<string, mixed>
     */
    public static function instagramOpportunityDefaults(): array
    {
        return [
            'platform' => self::PLATFORM_INSTAGRAM,
            'daily_comment_limit' => self::DEFAULT_INSTAGRAM_DAILY_COMMENT_LIMIT,
            'daily_follow_limit' => self::DEFAULT_INSTAGRAM_DAILY_FOLLOW_LIMIT,
            'daily_dm_limit' => self::DEFAULT_INSTAGRAM_DAILY_DM_LIMIT,
            'min_delay_seconds' => self::DEFAULT_INSTAGRAM_MIN_DELAY_SECONDS,
            'max_delay_seconds' => self::DEFAULT_INSTAGRAM_MAX_DELAY_SECONDS,
            'sequence_steps' => self::instagramOpportunitySequenceSteps(),
        ];
    }

    /**
     * Default Instagram Opportunity-Driven sequence:
     * Step 1: contextual comment/reply on opportunity post (0h),
     * Step 2: follow prospect + in-DOM account/DM-gating inspection (0h),
     * Step 3: post/comment-context DM (2h, with pre_dm_warmup disabled).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function instagramOpportunitySequenceSteps(): array
    {
        return [
            [
                'step' => 1,
                'action' => 'comment',
                'delay_hours' => 0,
                'wait_for_reply' => false,
            ],
            [
                'step' => 2,
                'action' => 'follow',
                'delay_hours' => 0,
            ],
            [
                'step' => 3,
                'action' => 'dm',
                'delay_hours' => 2,
                'pre_dm_warmup' => false,
                'body' => '',
            ],
        ];
    }

    /**
     * Stage 3 full-cadence defaults for Facebook Opportunity-Driven campaigns.
     *
     * @return array<string, mixed>
     */
    public static function facebookOpportunityDefaults(): array
    {
        return [
            'platform' => self::PLATFORM_FACEBOOK,
            'daily_comment_limit' => self::DEFAULT_FACEBOOK_DAILY_COMMENT_LIMIT,
            'daily_dm_limit' => self::DEFAULT_FACEBOOK_DAILY_DM_LIMIT,
            'weekly_dm_limit' => self::DEFAULT_FACEBOOK_WEEKLY_DM_LIMIT,
            'daily_connect_limit' => self::DEFAULT_FACEBOOK_DAILY_CONNECT_LIMIT,
            'weekly_connect_limit' => self::DEFAULT_FACEBOOK_WEEKLY_CONNECT_LIMIT,
            'daily_follow_limit' => self::DEFAULT_FACEBOOK_DAILY_FOLLOW_LIMIT,
            'min_delay_seconds' => self::DEFAULT_FACEBOOK_MIN_DELAY_SECONDS,
            'max_delay_seconds' => self::DEFAULT_FACEBOOK_MAX_DELAY_SECONDS,
            'sequence_steps' => self::facebookOpportunitySequenceSteps(),
        ];
    }

    /**
     * Conversation-first Facebook Opportunity-Driven sequence:
     * Step 1: direct contextual comment on the discovered post (0h),
     * Step 2: first-contact post-context Messenger DM (2h, no feed pre-DM warmup),
     * Step 3: Friend Request with fallback to Follow (24h).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function facebookOpportunitySequenceSteps(): array
    {
        return [
            [
                'step' => 1,
                'action' => 'comment',
                'delay_hours' => 0,
                'wait_for_reply' => false,
            ],
            [
                'step' => 2,
                'action' => 'dm',
                'delay_hours' => 2,
                'pre_dm_warmup' => false,
                'body' => '',
            ],
            [
                'step' => 3,
                'action' => 'connect',
                'delay_hours' => 24,
                'fallback_to_follow' => true,
            ],
        ];
    }

    public function acceptanceRate(): float
    {
        if ($this->connects_sent_count == 0) {
            return 0.0;
        }

        return round(($this->accepted_count / $this->connects_sent_count) * 100, 1);
    }

    public function replyRate(): float
    {
        if ($this->total_recipients == 0) {
            return 0.0;
        }

        return round(($this->replied_count / $this->total_recipients) * 100, 1);
    }
}
