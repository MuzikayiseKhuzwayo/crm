<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Jobs\ClassifyOutreachCandidatesJob;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\CandidateTriageService;
use VentureDrake\LaravelCrm\Services\DiscoveryIngestService;
use VentureDrake\LaravelCrm\Services\EmailHistoryBackfillService;

class OutreachDiscoveryController extends ApiController
{
    public function __construct(
        private DiscoveryIngestService $ingestService,
        private CandidateTriageService $triageService,
        private ?EmailHistoryBackfillService $emailBackfillService = null
    ) {}

    public function ingest(Request $request): JsonResponse
    {
        $allowedPlatforms = array_values(array_unique(array_merge(
            LinkedinCampaign::PLATFORMS,
            [OutreachActivity::PLATFORM_EMAIL]
        )));

        $validated = $request->validate([
            'platform' => ['required', 'string', Rule::in($allowedPlatforms)],
            'account_key' => ['nullable', 'string', 'max:191'],
            'discovery_source' => ['required', 'string', Rule::in(OutreachContactCandidate::DISCOVERY_SOURCES)],
            'contacts' => ['required', 'array', 'min:1', 'max:500'],
            'contacts.*.handle' => ['nullable', 'string', 'max:500'],
            'contacts.*.normalized_handle' => ['nullable', 'string', 'max:191'],
            'contacts.*.email' => ['nullable', 'string', 'max:191'],
            'contacts.*.display_name' => ['nullable', 'string', 'max:191'],
            'contacts.*.headline' => ['nullable', 'string', 'max:255'],
            'contacts.*.company_name' => ['nullable', 'string', 'max:191'],
            'contacts.*.profile_url' => ['nullable', 'string', 'max:500'],
            'contacts.*.thread_url' => ['nullable', 'string', 'max:500'],
            'contacts.*.message_count' => ['nullable', 'integer', 'min:0'],
            'contacts.*.first_interaction_at' => ['nullable', 'string'],
            'contacts.*.last_interaction_at' => ['nullable', 'string'],
            'contacts.*.last_message_at' => ['nullable', 'string'],
            'contacts.*.is_automated' => ['nullable', 'boolean'],
            'contacts.*.has_list_unsubscribe' => ['nullable', 'boolean'],
            'contacts.*.sample_messages' => ['nullable', 'array', 'max:50'],
            'contacts.*.sample_messages.*.direction' => ['nullable', 'string', Rule::in([
                OutreachActivity::DIRECTION_INBOUND,
                OutreachActivity::DIRECTION_OUTBOUND,
            ])],
            'contacts.*.sample_messages.*.body' => ['nullable', 'string', 'max:5000'],
            'contacts.*.sample_messages.*.text' => ['nullable', 'string', 'max:5000'],
            'contacts.*.sample_messages.*.occurred_at' => ['nullable', 'string'],
            'contacts.*.sample_messages.*.subject' => ['nullable', 'string', 'max:255'],
            'contacts.*.sample_messages.*.message_id' => ['nullable', 'string', 'max:255'],
            'contacts.*.metadata' => ['nullable', 'array'],
        ]);

        $teamId = $this->resolveTeamId($request);
        $platform = strtolower((string) $validated['platform']);
        $accountKey = trim((string) ($validated['account_key'] ?? 'default')) ?: 'default';
        $discoverySource = strtolower((string) $validated['discovery_source']);

        $counts = $this->ingestService->ingestContacts(
            $teamId,
            $platform,
            $accountKey,
            $discoverySource,
            $validated['contacts']
        );

        if (($counts['created'] ?? 0) > 0 || ($counts['updated'] ?? 0) > 0) {
            ClassifyOutreachCandidatesJob::dispatch($teamId);
        }

        return response()->json([
            'data' => $counts,
        ]);
    }

    public function startSweep(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'run_email_discovery' => ['nullable', 'boolean'],
            'email_since' => ['nullable', 'string', 'max:64'],
            'email_limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $teamId = $this->resolveTeamId($request);
        $now = now();

        $socialQuery = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->when(
                ! empty($validated['platform']),
                fn (Builder $q) => $q->where('platform', strtolower((string) $validated['platform']))
            );

        $signaledCount = $socialQuery->update([
            'discovery_sweep_requested_at' => $now,
        ]);

        $emailSummary = null;
        if (! empty($validated['run_email_discovery'])) {
            $emailService = $this->emailBackfillService ?? app(EmailHistoryBackfillService::class);
            $emailSummary = $emailService->backfill([
                'team_id' => $teamId,
                'since' => $validated['email_since'] ?? '90d',
                'limit' => (int) ($validated['email_limit'] ?? 200),
                'discover_unmatched' => true,
            ]);
        }

        $snapshot = $this->buildStatusSnapshot($teamId);
        $snapshot['social_accounts_signaled'] = $signaledCount;
        $snapshot['sweep_requested_at'] = $now->toIso8601String();
        if ($emailSummary !== null) {
            $snapshot['email_discovery'] = $emailSummary;
        }

        return response()->json([
            'data' => $snapshot,
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);

        return response()->json([
            'data' => $this->buildStatusSnapshot($teamId),
        ]);
    }

    public function triage(Request $request, string $candidate): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in([
                CandidateTriageService::ACTION_PROMOTE_LEAD,
                CandidateTriageService::ACTION_SAVE_CONTACT,
                CandidateTriageService::ACTION_IGNORE,
            ])],
            'channel_identity_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $teamId = $this->resolveTeamId($request);
        $userId = $request->user()?->getKey();

        $model = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->where(function (Builder $q) use ($candidate): void {
                if (ctype_digit($candidate)) {
                    $q->where('id', (int) $candidate);
                } else {
                    $q->where('external_id', $candidate);
                }
            })
            ->first();

        if (! $model) {
            return response()->json(['message' => 'Discovery candidate not found.'], 404);
        }

        $action = (string) $validated['action'];
        $channelIdentityId = isset($validated['channel_identity_id'])
            ? (int) $validated['channel_identity_id']
            : null;
        $notes = $validated['notes'] ?? null;

        if ($action === CandidateTriageService::ACTION_PROMOTE_LEAD) {
            $result = $this->triageService->promoteToLead($model, $userId, $channelIdentityId, $notes);

            return response()->json([
                'data' => [
                    'candidate' => $result['candidate']->toApiArray(),
                    'lead_id' => $result['lead']->id,
                    'person_id' => $result['person']->id,
                    'label_id' => $result['label']?->id,
                    'label_name' => $result['label']?->name,
                    'activities_synced' => $result['activities_synced'],
                    'cursor_id' => $result['cursor']?->id,
                ],
            ]);
        }

        if ($action === CandidateTriageService::ACTION_SAVE_CONTACT) {
            $result = $this->triageService->saveAsContact($model, $userId, $channelIdentityId);

            return response()->json([
                'data' => [
                    'candidate' => $result['candidate']->toApiArray(),
                    'lead_id' => null,
                    'person_id' => $result['person']->id,
                    'label_id' => $result['label']?->id,
                    'label_name' => $result['label']?->name,
                    'activities_synced' => $result['activities_synced'],
                    'cursor_id' => null,
                ],
            ]);
        }

        $updated = $this->triageService->ignore($model, $userId);

        return response()->json([
            'data' => [
                'candidate' => $updated->toApiArray(),
                'lead_id' => null,
                'person_id' => $updated->person_id,
                'label_id' => null,
                'label_name' => null,
                'activities_synced' => 0,
                'cursor_id' => null,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildStatusSnapshot(?int $teamId): array
    {
        $baseCandidates = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            );

        $rawCounts = (clone $baseCandidates)
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status')
            ->all();

        $counts = [
            OutreachContactCandidate::STATUS_PENDING_TRIAGE => (int) ($rawCounts[OutreachContactCandidate::STATUS_PENDING_TRIAGE] ?? 0),
            OutreachContactCandidate::STATUS_PROMOTED_LEAD => (int) ($rawCounts[OutreachContactCandidate::STATUS_PROMOTED_LEAD] ?? 0),
            OutreachContactCandidate::STATUS_SAVED_CONTACT => (int) ($rawCounts[OutreachContactCandidate::STATUS_SAVED_CONTACT] ?? 0),
            OutreachContactCandidate::STATUS_IGNORED => (int) ($rawCounts[OutreachContactCandidate::STATUS_IGNORED] ?? 0),
        ];

        $classifiedCount = (clone $baseCandidates)
            ->whereNotNull('classified_at')
            ->count();

        $sweepRequests = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->whereNotNull('discovery_sweep_requested_at')
            ->orderByDesc('discovery_sweep_requested_at')
            ->get()
            ->map(static fn (SocialAccountHealth $row): array => [
                'id' => $row->id,
                'platform' => $row->platform,
                'account_key' => $row->account_key,
                'discovery_sweep_requested_at' => $row->discovery_sweep_requested_at?->toIso8601String(),
                'last_discovery_sweep_at' => $row->last_discovery_sweep_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'counts' => $counts,
            'total' => array_sum($counts),
            'pending_triage' => $counts[OutreachContactCandidate::STATUS_PENDING_TRIAGE],
            'classified' => $classifiedCount,
            'social_sweep_requests' => $sweepRequests,
        ];
    }
}
