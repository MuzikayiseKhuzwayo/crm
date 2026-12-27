<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Services\MeetingInboundEmailService;
use VentureDrake\LaravelCrm\Services\MeetingPerformanceService;

class MeetingPerformanceController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = MeetingOutcome::query()
            ->orderByDesc('meeting_at')
            ->orderByDesc('id');

        $teamId = $this->resolveTeamId($request);
        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        if ($request->filled('mode') && in_array($request->query('mode'), MeetingOutcome::MODES, true)) {
            $query->where('mode', (string) $request->query('mode'));
        }

        if ($request->filled('series_key')) {
            $query->where('series_key', (string) $request->query('series_key'));
        }

        if ($request->filled('attendance_status') && in_array($request->query('attendance_status'), MeetingOutcome::ATTENDANCE_STATUSES, true)) {
            $query->where('attendance_status', (string) $request->query('attendance_status'));
        }

        if ($request->filled('lag_status') && in_array($request->query('lag_status'), MeetingOutcome::LAG_STATUSES, true)) {
            $query->where('lag_status', (string) $request->query('lag_status'));
        }

        if ($request->boolean('pending_lag')) {
            $minDays = max(0, (int) $request->query('min_days', 7));
            $query->where('outcome_status', MeetingOutcome::OUTCOME_HIT)
                ->where('lag_status', MeetingOutcome::LAG_PENDING)
                ->where('meeting_at', '<=', now()->subDays($minDays));
        }

        $limit = max(1, min(100, (int) $request->query('limit', 50)));
        $outcomes = $query->limit($limit)->get();

        return response()->json([
            'data' => $outcomes->map(fn (MeetingOutcome $m): array => $m->toApiArray())->values()->all(),
        ]);
    }

    public function report(Request $request, MeetingPerformanceService $service): JsonResponse
    {
        $days = max(1, min(365, (int) $request->query('days', 30)));
        $teamId = $this->resolveTeamId($request);

        return response()->json([
            'data' => $service->weeklyReport($teamId, $days),
        ]);
    }

    public function prep(Request $request, MeetingPerformanceService $service): JsonResponse
    {
        $validated = $request->validate([
            'meeting_id' => ['nullable', 'integer'],
            'pre_call_booking_id' => ['nullable', 'integer'],
            'lead_id' => ['nullable', 'integer'],
            'deal_id' => ['nullable', 'integer'],
            'mode' => ['nullable', 'string', Rule::in(MeetingOutcome::MODES)],
            'series_key' => ['nullable', 'string', 'max:128'],
            'decision_topic_key' => ['nullable', 'string', 'max:128'],
            'title' => ['nullable', 'string', 'max:255'],
            'meeting_at' => ['nullable', 'date'],
            'success_criterion' => ['required', 'string', 'max:500'],
            'prospect_context' => ['nullable', 'string', 'max:4000'],
        ]);

        $validated['user_id'] = $request->user()?->id;
        $validated['user_owner_id'] = $request->user()?->id;
        $validated['team_id'] = $this->resolveTeamId($request);

        $outcome = $service->prepareMeeting($validated);

        return response()->json([
            'data' => $outcome->toApiArray(),
        ], 201);
    }

    public function ingestArtifact(
        Request $request,
        string $provider,
        MeetingPerformanceService $service
    ): JsonResponse {
        $validated = $request->validate([
            'meeting_outcome_id' => ['nullable', 'integer'],
            'meeting_id' => ['nullable', 'integer'],
            'pre_call_booking_id' => ['nullable', 'integer'],
            'lead_id' => ['nullable', 'integer'],
            'deal_id' => ['nullable', 'integer'],
            'mode' => ['nullable', 'string', Rule::in(MeetingOutcome::MODES)],
            'series_key' => ['nullable', 'string', 'max:128'],
            'decision_topic_key' => ['nullable', 'string', 'max:128'],
            'title' => ['nullable', 'string', 'max:255'],
            'meeting_at' => ['nullable', 'date'],
            'success_criterion' => ['nullable', 'string', 'max:500'],
            'attendance_status' => ['nullable', 'string', Rule::in(MeetingOutcome::ATTENDANCE_STATUSES)],
            'host_name' => ['nullable', 'string', 'max:128'],
            'external_doc_id' => ['nullable', 'string', 'max:255'],
            'external_doc_url' => ['nullable', 'url', 'max:2048'],
            'raw_markdown' => ['nullable', 'string'],
            'raw_transcript' => ['nullable', 'string'],
            'summary' => ['nullable', 'string'],
            'decisions' => ['nullable', 'array'],
            'actions' => ['nullable', 'array'],
            'utterances' => ['nullable', 'array'],
            'duration_minutes' => ['nullable', 'numeric', 'min:0'],
            'attendee_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'closer_score' => ['nullable', 'integer', 'min:0', 'max:7'],
            'closer_breakdown' => ['nullable', 'array'],
            'create_tasks' => ['nullable', 'boolean'],
        ]);

        $validated['user_id'] = $request->user()?->id;
        $validated['user_owner_id'] = $request->user()?->id;
        $validated['team_id'] = $this->resolveTeamId($request);
        if (empty($validated['host_name']) && $request->user()?->name) {
            $validated['host_name'] = (string) $request->user()->name;
        }

        $result = $service->ingestArtifact($provider, $validated);

        return response()->json([
            'data' => $result['outcome']->toApiArray(),
            'diagnostics' => $result['diagnostics'],
            'tasks_created' => $result['tasks_created'],
        ], 201);
    }

    public function close(
        Request $request,
        string $outcome,
        MeetingPerformanceService $service
    ): JsonResponse {
        $model = $this->findOutcome($outcome, $this->resolveTeamId($request));
        if (! $model) {
            return response()->json(['message' => 'Meeting outcome not found.'], 404);
        }

        $validated = $request->validate([
            'attendance_status' => ['nullable', 'string', Rule::in(MeetingOutcome::ATTENDANCE_STATUSES)],
            'outcome_status' => ['nullable', 'string', Rule::in(MeetingOutcome::OUTCOME_STATUSES)],
            'artifact_type' => ['nullable', 'string', Rule::in(MeetingOutcome::ARTIFACT_TYPES)],
            'artifact_summary' => ['nullable', 'string', 'max:2000'],
            'defect_code' => ['nullable', 'string', Rule::in(MeetingOutcome::DEFECT_CODES)],
            'next_meeting_id' => ['nullable', 'integer'],
            'deal_id' => ['nullable', 'integer'],
            'decision_topic_key' => ['nullable', 'string', 'max:128'],
            'closer_score' => ['nullable', 'integer', 'min:0', 'max:7'],
            'closer_breakdown' => ['nullable', 'array'],
        ]);
        $validated['user_id'] = $request->user()?->id;

        $updated = $service->recordOutcome($model, $validated);

        return response()->json([
            'data' => $updated->toApiArray(),
        ]);
    }

    public function auditLag(
        Request $request,
        string $outcome,
        MeetingPerformanceService $service
    ): JsonResponse {
        $model = $this->findOutcome($outcome, $this->resolveTeamId($request));
        if (! $model) {
            return response()->json(['message' => 'Meeting outcome not found.'], 404);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([MeetingOutcome::LAG_VERIFIED, MeetingOutcome::LAG_FALSE_HIT])],
            'defect_code' => ['nullable', 'string', Rule::in(MeetingOutcome::DEFECT_CODES)],
        ]);

        $updated = $service->auditLag(
            $model,
            $validated['status'],
            $validated['defect_code'] ?? null,
            $request->user()?->id
        );

        return response()->json([
            'data' => $updated->toApiArray(),
        ]);
    }

    public function ingestConfig(Request $request, MeetingInboundEmailService $inboundEmailService): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $config = $inboundEmailService->getOrCreateTeamConfig($teamId);

        return response()->json([
            'data' => [
                'ingest_email' => $config['ingest_email'],
                'domain' => $config['domain'],
                'local_prefix' => $config['local_prefix'],
                'rotated_at' => $config['rotated_at'],
                'setup_guides' => $config['setup_guides'],
            ],
        ]);
    }

    public function rotateIngestConfig(Request $request, MeetingInboundEmailService $inboundEmailService): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $config = $inboundEmailService->rotateTeamToken($teamId);

        return response()->json([
            'data' => [
                'ingest_email' => $config['ingest_email'],
                'domain' => $config['domain'],
                'local_prefix' => $config['local_prefix'],
                'rotated_at' => $config['rotated_at'],
                'setup_guides' => $config['setup_guides'],
            ],
        ]);
    }

    protected function findOutcome(string $identifier, ?int $teamId): ?MeetingOutcome
    {
        $query = MeetingOutcome::query();
        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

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
