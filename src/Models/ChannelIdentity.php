<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class ChannelIdentity extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const TIER_VERIFIED = 'verified';

    public const TIER_BUILDING = 'building';

    public const TIER_AT_RISK = 'at_risk';

    public const STATUS_HEALTHY = 'healthy';

    public const STATUS_WARNING = 'warning';

    public const STATUS_CRITICAL = 'critical';

    protected $guarded = ['id'];

    protected $hidden = ['signing_secret'];

    protected $attributes = [
        'composite_score' => 100,
        'reputation_tier' => self::TIER_BUILDING,
        'status' => self::STATUS_HEALTHY,
        'has_critical_spillover' => false,
        'public_proof_enabled' => false,
    ];

    protected $casts = [
        'composite_score' => 'integer',
        'has_critical_spillover' => 'boolean',
        'public_proof_enabled' => 'boolean',
        'metadata' => 'array',
        'last_scored_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'channel_identities';
    }

    public function brandVoice()
    {
        return $this->belongsTo(OutreachBrandVoice::class, 'brand_voice_id');
    }

    public function emailAccounts()
    {
        return $this->hasMany(EmailAccount::class, 'channel_identity_id');
    }

    public function emailDomainHealths()
    {
        return $this->hasMany(EmailDomainHealth::class, 'channel_identity_id');
    }

    public function socialAccountHealths()
    {
        return $this->hasMany(SocialAccountHealth::class, 'channel_identity_id');
    }

    public function ensureSigningSecret(): string
    {
        if (filled($this->signing_secret)) {
            return (string) $this->signing_secret;
        }

        $secret = bin2hex(random_bytes(32));
        $this->update(['signing_secret' => $secret]);

        return $secret;
    }

    public function rotateSigningSecret(): string
    {
        $secret = bin2hex(random_bytes(32));
        $this->update(['signing_secret' => $secret]);

        return $secret;
    }

    public static function normalizeSlug(string $value): string
    {
        $slug = Str::slug(str_replace('_', '-', trim($value)), '_');

        return $slug !== '' ? mb_substr($slug, 0, 64) : 'default';
    }
}
