<?php

namespace VentureDrake\LaravelCrm\Observers;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;

class EmailDomainHealthObserver
{
    public function creating(EmailDomainHealth $health): void
    {
        if (! $health->external_id) {
            $health->external_id = Uuid::uuid4()->toString();
        }

        if ($health->domain) {
            $health->domain = strtolower(trim($health->domain));
        }
    }

    public function updating(EmailDomainHealth $health): void
    {
        if ($health->domain) {
            $health->domain = strtolower(trim($health->domain));
        }
    }
}
