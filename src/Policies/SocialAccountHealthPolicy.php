<?php

namespace VentureDrake\LaravelCrm\Policies;

use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;

class SocialAccountHealthPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user)
    {
        if ($user->hasPermissionTo('view crm email-campaigns') || $user->hasPermissionTo('view crm leads')) {
            return true;
        }
    }

    public function view(User $user, SocialAccountHealth $health)
    {
        if ($user->hasPermissionTo('view crm email-campaigns') || $user->hasPermissionTo('view crm leads')) {
            return true;
        }
    }

    public function create(User $user)
    {
        if ($user->hasPermissionTo('create crm email-campaigns') || $user->hasPermissionTo('create crm leads')) {
            return true;
        }
    }

    public function update(User $user, SocialAccountHealth $health)
    {
        if ($user->hasPermissionTo('edit crm email-campaigns') || $user->hasPermissionTo('edit crm leads')) {
            return true;
        }
    }

    public function delete(User $user, SocialAccountHealth $health)
    {
        if ($user->hasPermissionTo('delete crm email-campaigns') || $user->hasPermissionTo('delete crm leads')) {
            return true;
        }
    }
}
