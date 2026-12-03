<?php

namespace VentureDrake\LaravelCrm\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachPost extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_LEASED = 'leased';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SCHEDULED,
        self::STATUS_LEASED,
        self::STATUS_PUBLISHED,
        self::STATUS_FAILED,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => self::STATUS_DRAFT,
        'attempt_count' => 0,
    ];

    protected $casts = [
        'thread_items' => 'array',
        'media_urls' => 'array',
        'scheduled_at' => 'datetime',
        'leased_at' => 'datetime',
        'lease_expires_at' => 'datetime',
        'published_at' => 'datetime',
        'attempt_count' => 'integer',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_posts';
    }

    public function getRouteKeyName(): string
    {
        return 'external_id';
    }

    public function effectivePlatform(): string
    {
        $platform = strtolower(trim((string) ($this->platform ?? '')));

        return in_array($platform, LinkedinCampaign::PLATFORMS, true)
            ? $platform
            : LinkedinCampaign::PLATFORM_LINKEDIN;
    }

    public function effectiveAccountKey(): string
    {
        $key = trim((string) ($this->account_key ?? ''));

        return $key !== '' ? $key : 'default';
    }

    public function scopeDueForPublish(Builder $query, ?CarbonInterface $now = null): Builder
    {
        $now = $now ?? now();

        return $query
            ->where('status', self::STATUS_SCHEDULED)
            ->whereNull('lease_token')
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('scheduled_at')
                    ->orWhere('scheduled_at', '<=', $now);
            });
    }
}
