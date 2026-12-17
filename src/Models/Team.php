<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class Team extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    /**
     * The table associated with the team model.
     *
     * @var string
     */
    protected $table = 'crm_teams';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name', 'user_id', 'personal_team',
    ];

    protected function resolveUserModel(): string
    {
        $configured = config('auth.providers.users.model');
        if (is_string($configured) && class_exists($configured)) {
            return $configured;
        }

        if (class_exists(\App\Models\User::class)) {
            return \App\Models\User::class;
        }

        return \App\User::class;
    }

    public function userCreated(): BelongsTo
    {
        return $this->belongsTo($this->resolveUserModel(), 'user_id');
    }

    public function owner(): BelongsTo
    {
        return $this->userCreated();
    }

    /**
     * Get all of the users the team belongs to.
     *
     * @return BelongsToMany
     */
    public function users()
    {
        return $this->belongsToMany($this->resolveUserModel(), 'crm_team_user', 'crm_team_id', 'user_id');
    }

    /**
     * Get all users that belong to or own this team (Jetstream-compatible contract).
     *
     * @return Collection<int, \Illuminate\Foundation\Auth\User>
     */
    public function allUsers(): Collection
    {
        $userModel = $this->resolveUserModel();
        $members = collect();

        if (Schema::hasTable('crm_team_user')) {
            $members = $members->merge($this->users()->get());
        }

        if ($this->user_id && ($owner = $this->userCreated()->first())) {
            $members->push($owner);
        }

        $userTable = (new $userModel)->getTable();
        if (Schema::hasColumn($userTable, 'current_team_id')) {
            $members = $members->merge(
                $userModel::query()->where('current_team_id', $this->getKey())->get()
            );
        }

        return $members->filter()->unique('id')->values();
    }
}
