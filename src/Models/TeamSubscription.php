<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class TeamSubscription extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'is_test' => 'boolean',
        'max_seats' => 'integer',
        'max_mailboxes' => 'integer',
        'max_linkedin_seats' => 'integer',
        'activated_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'raw_payload' => 'array',
    ];

    public function getTable(): string
    {
        return config('laravel-crm.db_table_prefix').'team_subscriptions';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function allowsSmsWhatsapp(): bool
    {
        return in_array($this->tier, ['velocity', 'scale'], true);
    }
}
