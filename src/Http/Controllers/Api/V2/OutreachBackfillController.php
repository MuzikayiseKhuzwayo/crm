<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\OutreachBackfillService;

class OutreachBackfillController extends ApiController
{
    public function __construct(
        private OutreachBackfillService $backfillService
    ) {}

    public function next(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'account_key' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $teamId = $this->resolveTeamId($request);
        $platform = strtolower((string) ($validated['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN));
        $accountKey = trim((string) ($validated['account_key'] ?? 'default')) ?: 'default';
        $limit = (int) ($validated['limit'] ?? 5);

        $cursors = $this->backfillService->claimNext($teamId, $platform, $accountKey, $limit);

        return response()->json([
            'data' => $cursors->map(fn (OutreachBackfillCursor $c): array => $c->toClaimArray())->values()->all(),
        ]);
    }

    public function seed(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'account_key' => ['nullable', 'string', 'max:64'],
        ]);

        $teamId = $this->resolveTeamId($request);
        $platform = strtolower((string) ($validated['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN));
        $accountKey = trim((string) ($validated['account_key'] ?? 'default')) ?: 'default';

        $counts = $this->backfillService->seed($teamId, $platform, $accountKey);

        return response()->json([
            'data' => $counts,
        ]);
    }

    public function fail(Request $request, int $cursor): JsonResponse
    {
        $validated = $request->validate([
            'error' => ['required', 'string', 'max:2000'],
            'backoff_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        $teamId = $this->resolveTeamId($request);

        $model = OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId === null, fn ($q) => $q->whereNull('team_id'), fn ($q) => $q->where('team_id', $teamId))
            ->where('id', $cursor)
            ->first();

        if (! $model) {
            return response()->json(['message' => 'Backfill cursor not found.'], 404);
        }

        $updated = $this->backfillService->recordFailure(
            $model,
            $validated['error'],
            isset($validated['backoff_minutes']) ? (int) $validated['backoff_minutes'] : null
        );

        return response()->json([
            'data' => array_merge($updated->toClaimArray(), [
                'last_error' => $updated->last_error,
                'next_retry_at' => $updated->next_retry_at?->toIso8601String(),
            ]),
        ]);
    }

    protected function resolveTeamId(Request $request): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $user = $request->user();
        if (! $user) {
            return null;
        }

        $teamId = $user->currentTeam->id ?? $user->current_team_id ?? $user->current_crm_team_id ?? null;

        return $teamId !== null ? (int) $teamId : null;
    }
}
