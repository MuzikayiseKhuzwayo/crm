<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;

class OutreachReplyDraftController extends ApiController
{
    public function index(Request $request, OutreachReplyTriageService $triageService): JsonResponse
    {
        $query = OutreachReplyDraft::query()
            ->with('recipient')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $status = trim((string) $request->query('status', ''));
        if ($status !== '' && in_array($status, OutreachReplyDraft::STATUSES, true)) {
            $query->where('status', $status);
        }

        $intent = strtoupper(trim((string) $request->query('intent', '')));
        if ($intent !== '' && in_array($intent, OutreachReplyDraft::INTENTS, true)) {
            $query->where('intent', $intent);
        }

        $limit = max(1, min(100, (int) $request->query('limit', 50)));
        $drafts = $query->limit($limit)->get();

        return response()->json([
            'data' => $drafts->map(fn (OutreachReplyDraft $d) => $d->toApiArray())->values()->all(),
            'meta' => [
                'metrics' => $triageService->approvalMetrics($this->resolveTeamId($request)),
            ],
        ]);
    }

    public function approve(
        Request $request,
        string $draft,
        OutreachReplyTriageService $triageService
    ): JsonResponse {
        $model = $this->findDraft($draft);
        if (! $model) {
            return response()->json(['message' => 'Reply draft not found.'], 404);
        }

        $validated = $request->validate([
            'draft_text' => ['nullable', 'string', 'max:4000'],
        ]);

        $updated = $triageService->approveDraft($model, $validated['draft_text'] ?? null);
        $updated->loadMissing('recipient');

        return response()->json([
            'data' => $updated->toApiArray(),
            'meta' => [
                'metrics' => $triageService->approvalMetrics($this->resolveTeamId($request)),
            ],
        ]);
    }

    public function escalate(
        Request $request,
        string $draft,
        OutreachReplyTriageService $triageService
    ): JsonResponse {
        $model = $this->findDraft($draft);
        if (! $model) {
            return response()->json(['message' => 'Reply draft not found.'], 404);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $triageService->escalateDraft($model, $validated['reason'] ?? null);
        $updated->loadMissing('recipient');

        return response()->json([
            'data' => $updated->toApiArray(),
            'meta' => [
                'metrics' => $triageService->approvalMetrics($this->resolveTeamId($request)),
            ],
        ]);
    }

    public function discard(
        Request $request,
        string $draft,
        OutreachReplyTriageService $triageService
    ): JsonResponse {
        $model = $this->findDraft($draft);
        if (! $model) {
            return response()->json(['message' => 'Reply draft not found.'], 404);
        }

        $updated = $triageService->discardDraft($model);
        $updated->loadMissing('recipient');

        return response()->json([
            'data' => $updated->toApiArray(),
            'meta' => [
                'metrics' => $triageService->approvalMetrics($this->resolveTeamId($request)),
            ],
        ]);
    }

    protected function findDraft(string $identifier): ?OutreachReplyDraft
    {
        $query = OutreachReplyDraft::query();

        if (ctype_digit($identifier)) {
            return $query->where('id', (int) $identifier)->first();
        }

        return $query->where('external_id', $identifier)->first();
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
