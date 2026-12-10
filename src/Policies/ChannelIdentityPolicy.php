<?php

namespace VentureDrake\LaravelCrm\Policies;

use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;

class ChannelIdentityPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('view crm email-campaigns')
            || $user->hasPermissionTo('view crm settings');
    }

    public function view(User $user, ChannelIdentity $identity): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo('create crm email-campaigns')
            || $user->hasPermissionTo('edit crm settings');
    }

    public function update(User $user, ChannelIdentity $identity): bool
    {
        return $user->hasPermissionTo('edit crm email-campaigns')
            || $user->hasPermissionTo('create crm email-campaigns')
            || $user->hasPermissionTo('edit crm settings');
    }

    public function delete(User $user, ChannelIdentity $identity): bool
    {
        return $user->hasPermissionTo('delete crm email-campaigns')
            || $user->hasPermissionTo('edit crm settings');
    }
}
