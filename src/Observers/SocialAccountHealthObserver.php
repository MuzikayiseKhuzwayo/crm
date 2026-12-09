<?php

namespace VentureDrake\LaravelCrm\Observers;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;

class SocialAccountHealthObserver
{
    public function creating(SocialAccountHealth $health): void
    {
        if (! $health->external_id) {
            $health->external_id = Uuid::uuid4()->toString();
        }

        if ($health->platform) {
            $health->platform = strtolower(trim($health->platform));
        }

        if ($health->account_key) {
            $health->account_key = trim($health->account_key);
        } else {
            $health->account_key = 'default';
        }
    }

    public function updating(SocialAccountHealth $health): void
    {
        if ($health->platform) {
            $health->platform = strtolower(trim($health->platform));
        }

        if ($health->account_key) {
            $health->account_key = trim($health->account_key);
        }
    }
}
