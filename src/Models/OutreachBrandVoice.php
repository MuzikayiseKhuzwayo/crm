<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class OutreachBrandVoice extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'banned_phrases' => 'array',
        'ip_shield_terms' => 'array',
        'gold_examples' => 'array',
        'platform_guidelines' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $voice): void {
            if (empty($voice->external_id)) {
                $voice->external_id = (string) Str::uuid();
            }
        });
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'outreach_brand_voices';
    }

    public function getRouteKeyName(): string
    {
        return 'external_id';
    }
}
