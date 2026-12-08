<?php

namespace VentureDrake\LaravelCrm\Policies;

use App\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;

class EmailDomainHealthPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user)
    {
        if ($this->isEnabled() && $user->hasPermissionTo('view crm email-campaigns')) {
            return true;
        }
    }

    public function view(User $user, EmailDomainHealth $health)
    {
        if ($this->isEnabled() && $user->hasPermissionTo('view crm email-campaigns')) {
            return true;
        }
    }

    public function create(User $user)
    {
        if ($this->isEnabled() && $user->hasPermissionTo('create crm email-campaigns')) {
            return true;
        }
    }

    public function update(User $user, EmailDomainHealth $health)
    {
        if ($this->isEnabled() && $user->hasPermissionTo('edit crm email-campaigns')) {
            return true;
        }
    }

    public function delete(User $user, EmailDomainHealth $health)
    {
        if ($this->isEnabled() && $user->hasPermissionTo('delete crm email-campaigns')) {
            return true;
        }
    }

    protected function isEnabled()
    {
        if (is_array(config('laravel-crm.modules')) && in_array('email-marketing', config('laravel-crm.modules'))) {
            return true;
        } elseif (! config('laravel-crm.modules')) {
            return true;
        }
    }
}
