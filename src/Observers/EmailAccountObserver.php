<?php

namespace VentureDrake\LaravelCrm\Observers;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\EmailAccount;

class EmailAccountObserver
{
    public function creating(EmailAccount $account): void
    {
        if (! $account->external_id) {
            $account->external_id = Uuid::uuid4()->toString();
        }

        if (! app()->runningInConsole()) {
            $userId = auth()->user()->id ?? null;
            $account->user_created_id = $account->user_created_id ?? $userId;
            $account->user_owner_id = $account->user_owner_id ?? $userId;
        }
    }

    public function updating(EmailAccount $account): void
    {
        if (! app()->runningInConsole()) {
            $account->user_updated_id = auth()->user()->id ?? null;
        }
    }

    public function saved(EmailAccount $account): void
    {
        if ($account->is_default) {
            EmailAccount::withoutGlobalScopes()
                ->where('id', '!=', $account->id)
                ->when(
                    $account->team_id !== null,
                    fn ($q) => $q->where('team_id', $account->team_id),
                    fn ($q) => $q->whereNull('team_id')
                )
                ->where('is_default', true)
                ->update(['is_default' => false]);
        }
    }

    public function deleting(EmailAccount $account): void
    {
        if (! app()->runningInConsole()) {
            $account->user_deleted_id = auth()->user()->id ?? null;
            $account->saveQuietly();
        }
    }
}
