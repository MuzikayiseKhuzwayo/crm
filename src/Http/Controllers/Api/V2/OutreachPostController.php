<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\ClaimOutreachPostRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\CompleteOutreachPostRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\FailOutreachPostRequest;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\OutreachPostService;

class OutreachPostController extends ApiController
{
    public function __construct(private OutreachPostService $postService) {}

    public function claim(ClaimOutreachPostRequest $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validated();

        $post = $this->postService->claimNextPost(
            $teamId,
            $validated['worker_id'],
            (int) ($validated['lease_seconds'] ?? OutreachPostService::DEFAULT_LEASE_SECONDS),
            $validated['account_key'] ?? null,
            $validated['platforms'] ?? null
        );

        return response()->json([
            'data' => $post,
        ]);
    }

    public function complete(CompleteOutreachPostRequest $request, string $post): JsonResponse
    {
        $model = $this->resolvePostForTeam($request, $post);
        if (! $model) {
            return response()->json(['message' => 'Outreach post not found.'], 404);
        }

        $validated = $request->validated();

        try {
            $updated = $this->postService->completePost(
                $model,
                $validated['lease_token'],
                $validated['published_url'] ?? null,
                $validated['metadata'] ?? null
            );
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'invalid_lease_token') {
                return response()->json([
                    'message' => 'Invalid or expired lease token.',
                    'error_code' => 'invalid_lease_token',
                ], 409);
            }

            throw $e;
        }

        return response()->json([
            'data' => [
                'post_id' => $updated->external_id,
                'status' => $updated->status,
                'published_url' => $updated->published_url,
                'published_at' => $updated->published_at?->toIso8601String(),
            ],
        ]);
    }

    public function fail(FailOutreachPostRequest $request, string $post): JsonResponse
    {
        $model = $this->resolvePostForTeam($request, $post);
        if (! $model) {
            return response()->json(['message' => 'Outreach post not found.'], 404);
        }

        $validated = $request->validated();

        try {
            $updated = $this->postService->failPost(
                $model,
                $validated['lease_token'],
                $validated['error_code'],
                $validated['error_message'] ?? null,
                $validated['metadata'] ?? null
            );
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'invalid_lease_token') {
                return response()->json([
                    'message' => 'Invalid or expired lease token.',
                    'error_code' => 'invalid_lease_token',
                ], 409);
            }

            throw $e;
        }

        return response()->json([
            'data' => [
                'post_id' => $updated->external_id,
                'status' => $updated->status,
                'attempt_count' => (int) $updated->attempt_count,
                'scheduled_at' => $updated->scheduled_at?->toIso8601String(),
                'last_error_code' => $updated->last_error_code,
                'last_error_message' => $updated->last_error_message,
            ],
        ]);
    }

    protected function resolveTeamId(Request $request): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $user = $request->user();
        $teamId = $user?->currentTeam?->id ?? $user?->current_team_id ?? null;

        return $teamId !== null ? (int) $teamId : null;
    }

    protected function resolvePostForTeam(Request $request, string $externalId): ?OutreachPost
    {
        $teamId = $this->resolveTeamId($request);

        $query = OutreachPost::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('external_id', $externalId);

        if ($teamId === null) {
            $query->whereNull('team_id');
        } else {
            $query->where('team_id', $teamId);
        }

        return $query->first();
    }
}
