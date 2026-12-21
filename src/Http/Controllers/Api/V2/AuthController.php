<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\IssueTokenRequest;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

class AuthController extends ApiController
{
    public function issueToken(IssueTokenRequest $request): JsonResponse
    {
        $credentials = $request->validated();

        $perAccountKey = 'laravel-crm:api-token:'.Str::lower($credentials['email']);
        $perAccountLimit = (int) config('laravel-crm.api.token_attempts_per_account', 5);
        $perAccountDecay = (int) config('laravel-crm.api.token_attempts_decay_seconds', 600);

        if (RateLimiter::tooManyAttempts($perAccountKey, $perAccountLimit)) {
            $seconds = RateLimiter::availableIn($perAccountKey);

            throw ValidationException::withMessages([
                'email' => ["Too many login attempts. Try again in {$seconds} seconds."],
            ])->status(429);
        }

        $userModel = config('auth.providers.users.model');

        $user = $userModel::where('email', $credentials['email'])->first();

        if (! $user
            || ! Hash::check($credentials['password'], $user->password)
            || ! (bool) ($user->crm_access ?? false)
        ) {
            RateLimiter::hit($perAccountKey, $perAccountDecay);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        RateLimiter::clear($perAccountKey);

        $deviceName = $credentials['device_name'] ?? ($request->userAgent() ?: 'api-token');

        $token = $user->createToken($deviceName);

        return response()->json([
            'token' => $token->plainTextToken,
            'user' => $this->transformUser($user),
        ], 201);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        $abilities = $token instanceof PersonalAccessToken
            ? ($token->abilities ?? [])
            : (is_object($token) && property_exists($token, 'abilities') && is_array($token->abilities) ? $token->abilities : ['*']);

        $currentTeam = $user?->currentTeam;

        return response()->json([
            'user' => $this->transformUser($user),
            'team' => $currentTeam ? [
                'id' => $currentTeam->id ?? (method_exists($currentTeam, 'getKey') ? $currentTeam->getKey() : null),
                'name' => $currentTeam->name ?? null,
            ] : null,
            'token' => $token instanceof PersonalAccessToken ? [
                'id' => $token->getKey(),
                'name' => $token->name,
                'scopes' => ApiKeyScopes::extractScopes($abilities),
                'pinned_team_id' => ApiKeyScopes::extractTeamId($abilities),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'last_used_at' => $token->last_used_at?->toIso8601String(),
            ] : [
                'scopes' => ApiKeyScopes::extractScopes($abilities),
                'pinned_team_id' => ApiKeyScopes::extractTeamId($abilities),
            ],
            'api_version' => 'v2',
        ]);
    }

    public function revokeToken(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();

        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        return response()->noContent();
    }

    protected function transformUser($user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
        ];
    }
}
