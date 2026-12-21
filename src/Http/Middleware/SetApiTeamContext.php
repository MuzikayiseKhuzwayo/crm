<?php

namespace VentureDrake\LaravelCrm\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

class SetApiTeamContext
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $pinnedTeamId = $this->resolvePinnedTeamId($user);

        if ($pinnedTeamId !== null) {
            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if ($request->hasHeader('X-Team-ID') && (string) $request->header('X-Team-ID') !== (string) $pinnedTeamId) {
                return response()->json([
                    'message' => 'This API key is scoped to a different workspace.',
                ], 403);
            }

            $team = $this->findUserTeam($user, (string) $pinnedTeamId);

            if (! $team) {
                return response()->json([
                    'message' => 'You are no longer a member of the workspace bound to this API key.',
                ], 403);
            }

            $user->setRelation('currentTeam', $team);

            if (config('laravel-crm.teams')) {
                app(PermissionRegistrar::class)->setPermissionsTeamId($team->id);
            }

            return $next($request);
        }

        if (! $request->hasHeader('X-Team-ID')) {
            $this->applyCurrentTeam();

            return $next($request);
        }

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $teamId = $request->header('X-Team-ID');
        $team = $this->findUserTeam($user, (string) $teamId);

        if (! $team) {
            return response()->json([
                'message' => 'You are not a member of the requested team.',
            ], 403);
        }

        $user->setRelation('currentTeam', $team);

        if (config('laravel-crm.teams')) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($team->id);
        }

        return $next($request);
    }

    protected function resolvePinnedTeamId($user): ?int
    {
        if (! $user || ! method_exists($user, 'currentAccessToken')) {
            return null;
        }

        $token = $user->currentAccessToken();
        if (! $token) {
            return null;
        }

        $abilities = $token instanceof PersonalAccessToken
            ? ($token->abilities ?? [])
            : (property_exists($token, 'abilities') && is_array($token->abilities) ? $token->abilities : []);

        return ApiKeyScopes::extractTeamId($abilities);
    }

    protected function findUserTeam($user, string $teamId)
    {
        $teams = method_exists($user, 'allTeams') ? $user->allTeams() : collect();

        $match = collect($teams)->first(function ($candidate) use ($teamId) {
            return (string) ($candidate->id ?? null) === $teamId;
        });

        if ($match) {
            return $match;
        }

        if (isset($user->currentTeam) && (string) ($user->currentTeam->id ?? null) === $teamId) {
            return $user->currentTeam;
        }

        return null;
    }

    protected function applyCurrentTeam(): void
    {
        if (! config('laravel-crm.teams')) {
            return;
        }

        $user = auth()->user();

        if ($user && $user->currentTeam) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($user->currentTeam->id);
        }
    }
}
