<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Services\PreCallSequenceService;

class PreCallBookingController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = PreCallBooking::query()
            ->with('touchpoints')
            ->orderByDesc('meeting_at')
            ->orderByDesc('id');

        $status = trim((string) $request->query('status', ''));
        if ($status !== '' && in_array($status, PreCallBooking::STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($request->filled('lead_id')) {
            $lead = $this->resolveLead((string) $request->query('lead_id'));
            if ($lead) {
                $query->where('lead_id', $lead->id);
            } else {
                return response()->json(['data' => []]);
            }
        }

        $limit = max(1, min(100, (int) $request->query('limit', 50)));
        $bookings = $query->limit($limit)->get();

        return response()->json([
            'data' => $bookings->map(fn (PreCallBooking $b) => $b->toApiArray())->values()->all(),
        ]);
    }

    public function store(Request $request, PreCallSequenceService $sequenceService): JsonResponse
    {
        $validated = $request->validate([
            'lead_id' => ['required'],
            'person_id' => ['nullable', 'integer'],
            'email_account_id' => ['nullable', 'integer'],
            'attendee_emails' => ['required', 'array', 'min:1'],
            'attendee_emails.*' => ['required', 'email'],
            'meeting_at' => ['required', 'date'],
            'prospect_timezone' => ['nullable', 'string', 'timezone'],
            'meeting_url' => ['required', 'url', 'max:2048'],
            'briefing_url' => ['nullable', 'url', 'max:2048'],
            'prospect_context' => ['nullable', 'string', 'max:4000'],
            'subject' => ['nullable', 'string', 'max:255'],
            'attach_service_offering_pdf' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array'],
            'attachments.*' => ['string', 'max:1024'],
            'touchpoint_overrides' => ['nullable', 'array'],
            'use_llm_polish' => ['nullable', 'boolean'],
        ]);

        $lead = $this->resolveLead((string) $validated['lead_id']);
        if (! $lead) {
            return response()->json(['message' => 'Lead not found.'], 404);
        }

        $payload = $validated;
        $payload['user_id'] = $request->user()?->id;
        $payload['team_id'] = $this->resolveTeamId($request) ?? $lead->team_id;

        $booking = $sequenceService->bookCall($lead, $payload);

        return response()->json([
            'data' => $booking->toApiArray(),
        ], 201);
    }

    public function reschedule(
        Request $request,
        string $booking,
        PreCallSequenceService $sequenceService
    ): JsonResponse {
        $model = $this->findBooking($booking);
        if (! $model) {
            return response()->json(['message' => 'Pre-call booking not found.'], 404);
        }

        $validated = $request->validate([
            'meeting_at' => ['required', 'date'],
            'prospect_timezone' => ['nullable', 'string', 'timezone'],
            'meeting_url' => ['nullable', 'url', 'max:2048'],
        ]);

        $updated = $sequenceService->rescheduleBooking($model, $validated);

        return response()->json([
            'data' => $updated->toApiArray(),
        ]);
    }

    public function cancel(
        Request $request,
        string $booking,
        PreCallSequenceService $sequenceService
    ): JsonResponse {
        $model = $this->findBooking($booking);
        if (! $model) {
            return response()->json(['message' => 'Pre-call booking not found.'], 404);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $cancelled = $sequenceService->cancelBooking($model, $validated['reason'] ?? null);

        return response()->json([
            'data' => $cancelled->toApiArray(),
        ]);
    }

    protected function resolveLead(string $identifier): ?Lead
    {
        $query = Lead::query();

        if (ctype_digit($identifier)) {
            return $query->where('id', (int) $identifier)->first();
        }

        return $query->where('external_id', $identifier)
            ->orWhere('lead_id', $identifier)
            ->first();
    }

    protected function findBooking(string $identifier): ?PreCallBooking
    {
        $query = PreCallBooking::query();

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
