<?php

namespace VentureDrake\LaravelCrm\Observers;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;

class ChannelIdentityObserver
{
    public function creating(ChannelIdentity $identity): void
    {
        if (empty($identity->external_id)) {
            $identity->external_id = Uuid::uuid4()->toString();
        }

        if (empty($identity->slug)) {
            $identity->slug = ChannelIdentity::normalizeSlug((string) ($identity->name ?: 'default'));
        }

        if (! app()->runningInConsole() && auth()->check()) {
            $identity->user_created_id = $identity->user_created_id ?? auth()->id();
            $identity->user_owner_id = $identity->user_owner_id ?? auth()->id();
        }
    }

    public function updating(ChannelIdentity $identity): void
    {
        if (! app()->runningInConsole() && auth()->check()) {
            $identity->user_updated_id = auth()->id();
        }
    }
}
