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

    public const PLATFORMS = [
        self::PLATFORM_LINKEDIN,
        self::PLATFORM_SKOOL,
        self::PLATFORM_X,
        self::PLATFORM_INSTAGRAM,
        self::PLATFORM_FACEBOOK,
        self::PLATFORM_EMAIL,
    ];

    public const PERSONA_DUBSTRATA = 'dubstrata';

    public const PERSONA_TECHFUSION_AUTOMATA = 'techfusion_automata';

    public const DEFAULT_SKOOL_WEEKLY_DM_LIMIT = 8;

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
