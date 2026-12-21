<?php

namespace VentureDrake\LaravelCrm\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

class RequireApiScope
{
    public function handle(Request $request, Closure $next, string $scope)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! ApiKeyScopes::tokenAllows($user, $scope)) {
            return response()->json([
                'message' => "Missing required API scope: {$scope}.",
                'required_scope' => $scope,
                'granted_scopes' => ApiKeyScopes::grantedScopesForUser($user),
            ], 403);
        }

        return $next($request);
    }
}
