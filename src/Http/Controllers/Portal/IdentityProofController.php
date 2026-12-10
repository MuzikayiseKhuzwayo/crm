<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Portal;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\IdentityReputationProofService;

class IdentityProofController extends Controller
{
    public function show(string $slug, IdentityReputationProofService $proofService): View
    {
        $identity = $this->resolvePublicIdentity($slug);
        $manifest = $proofService->buildSignedManifest($identity);

        return view('laravel-crm::portal.identity.proof', [
            'identity' => $identity,
            'manifest' => $manifest,
            'jsonUrl' => route('laravel-crm.identity-proof.json', ['slug' => $identity->slug]),
        ]);
    }

    public function json(string $slug, IdentityReputationProofService $proofService): JsonResponse
    {
        $identity = $this->resolvePublicIdentity($slug);
        $manifest = $proofService->buildSignedManifest($identity);

        return response()->json($manifest, 200, [
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    protected function resolvePublicIdentity(string $slug): ChannelIdentity
    {
        $normalized = ChannelIdentity::normalizeSlug($slug);

        $identity = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('slug', $normalized)
            ->where('public_proof_enabled', true)
            ->first();

        if (! $identity) {
            abort(404);
        }

        return $identity;
    }
}
