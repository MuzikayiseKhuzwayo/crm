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
        'extra_seats' => 'integer',
        'extra_enterprise_slots' => 'integer',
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

    public function isUnlimitedTier(): bool
    {
        return $this->tier === 'scale';
    }

    public function allowsSmsWhatsapp(): bool
    {
        return in_array($this->tier, ['velocity', 'scale'], true);
    }

    public function effectiveMaxSeats(): ?int
    {
        if ($this->isUnlimitedTier() || $this->max_seats === null) {
            return null;
        }

        return $this->max_seats + max(0, (int) ($this->extra_seats ?? 0));
    }

    public function effectiveMaxMailboxes(): ?int
    {
        if ($this->isUnlimitedTier() || $this->max_mailboxes === null) {
            return null;
        }

        return $this->max_mailboxes;
    }

    public function effectiveMaxLinkedinSeats(): ?int
    {
        if ($this->isUnlimitedTier() || $this->max_linkedin_seats === null) {
            return null;
        }

        return $this->max_linkedin_seats;
    }

    public function effectiveMaxEnterprises(): ?int
    {
        if ($this->isUnlimitedTier()) {
            return null;
        }

        return 1 + max(0, (int) ($this->extra_enterprise_slots ?? 0));
    }

    public function effectiveMaxDailyOpportunityDiscoveries(): ?int
    {
        if ($this->isUnlimitedTier()) {
            return null;
        }

        $limits = config('laravel-crm.opportunities.daily_discovery_limits', [
            'ignition' => 5,
            'velocity' => 25,
            'scale' => null,
        ]);

        $tier = strtolower(trim((string) $this->tier));
        if (array_key_exists($tier, $limits)) {
            return $limits[$tier] === null ? null : max(1, (int) $limits[$tier]);
        }

        return max(1, (int) ($limits['ignition'] ?? 5));
    }
}
