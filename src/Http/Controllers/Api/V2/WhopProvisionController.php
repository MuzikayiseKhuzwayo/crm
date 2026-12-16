<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use VentureDrake\LaravelCrm\Services\WhopProvisioningService;

class WhopProvisionController extends Controller
{
    public function __construct(
        protected WhopProvisioningService $provisioningService,
    ) {}

    public function provision(Request $request): JsonResponse
    {
        if (! $this->isAuthorized($request)) {
            return response()->json(['error' => 'Unauthorized provisioning request.'], 401);
        }

        try {
            $result = $this->provisioningService->handleEvent($request->all());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($result, 200);
    }

    public function resend(Request $request): JsonResponse
    {
        if (! $this->isAuthorized($request)) {
            return response()->json(['error' => 'Unauthorized provisioning request.'], 401);
        }

        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $sent = $this->provisioningService->resendConfirmation($validated['email']);

        return response()->json([
            'ok' => true,
            'sent' => $sent,
        ], 200);
    }

    protected function isAuthorized(Request $request): bool
    {
        $configuredSecret = (string) config('laravel-crm.whop.provision_secret', '');

        if ($configuredSecret === '') {
            return false;
        }

        $bearer = (string) ($request->bearerToken() ?? '');

        return $bearer !== '' && hash_equals($configuredSecret, $bearer);
    }
}
