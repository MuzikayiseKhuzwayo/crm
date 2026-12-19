<?php

namespace VentureDrake\LaravelCrm\Livewire\Channels;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Jobs\ClassifyOutreachCandidatesJob;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\CandidateClassificationService;
use VentureDrake\LaravelCrm\Services\CandidateTriageService;
use VentureDrake\LaravelCrm\Services\EmailHistoryBackfillService;

class DiscoveryTriageQueue extends Component
{
    use AuthorizesRequests;
    use Toast;
    use WithPagination;

    #[Url(as: 'status')]
    public string $statusFilter = OutreachContactCandidate::STATUS_PENDING_TRIAGE;

    #[Url(as: 'venture')]
    public string $ventureFilter = 'all';

    #[Url(as: 'disposition')]
    public string $dispositionFilter = 'all';

    #[Url(as: 'platform')]
    public string $platformFilter = 'all';

    #[Url(as: 'q')]
    public string $search = '';

    /** @var array<int, string|int|null> */
    public array $ventureOverrides = [];

    /** @var array<int, bool> */
    public array $expandedIds = [];

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingVentureFilter(): void
    {
        $this->resetPage();
    }

    public function updatingDispositionFilter(): void
    {
        $this->resetPage();
    }

    public function updatingPlatformFilter(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function toggleExpand(int $candidateId): void
    {
        if (! empty($this->expandedIds[$candidateId])) {
            unset($this->expandedIds[$candidateId]);
        } else {
            $this->expandedIds[$candidateId] = true;
        }
    }

    public function scanTouchpoints(EmailHistoryBackfillService $emailBackfillService): void
    {
        $this->authorize('create', EmailAccount::class);

        $teamId = $this->currentTeamId();
        $now = now();

        $signaled = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->update(['discovery_sweep_requested_at' => $now]);

        $emailSummary = $emailBackfillService->backfill([
            'team_id' => $teamId,
            'since' => '90d',
            'limit' => 200,
            'discover_unmatched' => true,
        ]);

        if (($emailSummary['discovered'] ?? 0) > 0) {
            ClassifyOutreachCandidatesJob::dispatch($teamId);
        }

        $this->success(sprintf(
            'Touchpoint sweep started: %d social account(s) signaled, %d email contact(s) discovered.',
            $signaled,
            (int) ($emailSummary['discovered'] ?? 0)
        ));
    }

    public function classifyPending(CandidateClassificationService $classificationService): void
    {
        $this->authorize('create', EmailAccount::class);

        $stats = $classificationService->classifyPendingForTeam($this->currentTeamId(), 25);

        if ($stats['processed'] === 0 && $stats['unclassified'] === 0) {
            $this->info('All pending candidates are already classified.');

            return;
        }

        $this->success(sprintf(
            'Classified %d candidate(s) (%d AI, %d silent fast-path, %d pending retry).',
            $stats['processed'],
            $stats['llm'],
            $stats['deterministic'],
            $stats['unclassified']
        ));
    }

    public function promoteToLead(int $candidateId, CandidateTriageService $triageService): void
    {
        $this->authorize('create', Lead::class);

        $candidate = $this->findScopedCandidate($candidateId);
        if (! $candidate) {
            $this->warning('Candidate not found.');

            return;
        }

        $ventureId = $this->resolveVentureOverride($candidateId, $candidate->suggested_channel_identity_id);
        $result = $triageService->promoteToLead($candidate, auth()->id(), $ventureId);

        $labelSuffix = $result['label'] ? " ({$result['label']->name})" : '';
        $this->success("Promoted {$this->candidateDisplayLabel($candidate)} to Lead{$labelSuffix}.");
    }

    public function saveAsContact(int $candidateId, CandidateTriageService $triageService): void
    {
        $this->authorize('create', Person::class);

        $candidate = $this->findScopedCandidate($candidateId);
        if (! $candidate) {
            $this->warning('Candidate not found.');

            return;
        }

        $ventureId = $this->resolveVentureOverride($candidateId, $candidate->suggested_channel_identity_id);
        $result = $triageService->saveAsContact($candidate, auth()->id(), $ventureId);

        $labelSuffix = $result['label'] ? " ({$result['label']->name})" : '';
        $this->success("Saved {$this->candidateDisplayLabel($candidate)} as Contact{$labelSuffix}.");
    }

    public function ignoreCandidate(int $candidateId, CandidateTriageService $triageService): void
    {
        $this->authorize('create', EmailAccount::class);

        $candidate = $this->findScopedCandidate($candidateId);
        if (! $candidate) {
            $this->warning('Candidate not found.');

            return;
        }

        $triageService->ignore($candidate, auth()->id());
        $this->success("Ignored and shielded {$this->candidateDisplayLabel($candidate)}.");
    }

    public function bulkApproveHighConfidence(CandidateTriageService $triageService): void
    {
        $this->authorize('create', Lead::class);

        $teamId = $this->currentTeamId();
        $userId = auth()->id();

        $candidates = $this->baseTeamQuery($teamId)
            ->where('status', OutreachContactCandidate::STATUS_PENDING_TRIAGE)
            ->where('ai_confidence', '>=', CandidateClassificationService::HIGH_CONFIDENCE_THRESHOLD)
            ->whereIn('suggested_disposition', [
                OutreachContactCandidate::DISPOSITION_LEAD,
                OutreachContactCandidate::DISPOSITION_CONTACT,
            ])
            ->when(
                $this->ventureFilter === 'unassigned',
                fn (Builder $q) => $q->whereNull('suggested_channel_identity_id'),
                fn (Builder $q) => $this->ventureFilter !== 'all' && ctype_digit($this->ventureFilter)
                    ? $q->where('suggested_channel_identity_id', (int) $this->ventureFilter)
                    : $q
            )
            ->when(
                $this->platformFilter !== 'all',
                fn (Builder $q) => $q->where('platform', $this->platformFilter)
            )
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('No pending high-confidence candidates (>= 85%) to approve.');

            return;
        }

        $leads = 0;
        $contacts = 0;

        foreach ($candidates as $candidate) {
            $ventureId = $this->resolveVentureOverride($candidate->id, $candidate->suggested_channel_identity_id);
            if ($candidate->suggested_disposition === OutreachContactCandidate::DISPOSITION_LEAD) {
                $triageService->promoteToLead($candidate, $userId, $ventureId);
                $leads++;
            } else {
                $triageService->saveAsContact($candidate, $userId, $ventureId);
                $contacts++;
            }
        }

        $this->success("Bulk approved high-confidence candidates: {$leads} lead(s) promoted, {$contacts} contact(s) saved.");
    }

    protected function currentTeamId(): ?int
    {
        $user = auth()->user();

        if ($user && isset($user->current_team_id) && $user->current_team_id) {
            return (int) $user->current_team_id;
        }

        return null;
    }

    protected function baseTeamQuery(?int $teamId): Builder
    {
        return OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            );
    }

    protected function findScopedCandidate(int $candidateId): ?OutreachContactCandidate
    {
        return $this->baseTeamQuery($this->currentTeamId())
            ->where('id', $candidateId)
            ->first();
    }

    protected function resolveVentureOverride(int $candidateId, ?int $defaultVentureId): ?int
    {
        if (! array_key_exists($candidateId, $this->ventureOverrides)) {
            return $defaultVentureId;
        }

        $raw = $this->ventureOverrides[$candidateId];
        if ($raw === '' || $raw === null) {
            return null;
        }

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : $defaultVentureId;
    }

    protected function candidateDisplayLabel(OutreachContactCandidate $candidate): string
    {
        return trim((string) (
            $candidate->display_name
            ?: $candidate->normalized_handle
            ?: $candidate->email
            ?: "Candidate #{$candidate->id}"
        ));
    }

    public function render()
    {
        $teamId = $this->currentTeamId();

        $ventures = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->orderBy('name')
            ->get();

        $baseQuery = $this->baseTeamQuery($teamId);

        $rawStatusCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status')
            ->all();

        $highConfidenceLeadsCount = (clone $baseQuery)
            ->where('status', OutreachContactCandidate::STATUS_PENDING_TRIAGE)
            ->where('suggested_disposition', OutreachContactCandidate::DISPOSITION_LEAD)
            ->where('ai_confidence', '>=', CandidateClassificationService::HIGH_CONFIDENCE_THRESHOLD)
            ->count();

        $unclassifiedCount = (clone $baseQuery)
            ->where('status', OutreachContactCandidate::STATUS_PENDING_TRIAGE)
            ->whereNull('classified_at')
            ->count();

        $summary = [
            'pending_triage' => (int) ($rawStatusCounts[OutreachContactCandidate::STATUS_PENDING_TRIAGE] ?? 0),
            'high_confidence_leads' => $highConfidenceLeadsCount,
            'promoted_lead' => (int) ($rawStatusCounts[OutreachContactCandidate::STATUS_PROMOTED_LEAD] ?? 0),
            'saved_contact' => (int) ($rawStatusCounts[OutreachContactCandidate::STATUS_SAVED_CONTACT] ?? 0),
            'ignored' => (int) ($rawStatusCounts[OutreachContactCandidate::STATUS_IGNORED] ?? 0),
            'unclassified' => $unclassifiedCount,
        ];

        $query = $this->baseTeamQuery($teamId)->with('suggestedChannelIdentity');

        if ($this->statusFilter !== 'all') {
            $query->where('status', $this->statusFilter);
        }

        if ($this->ventureFilter === 'unassigned') {
            $query->whereNull('suggested_channel_identity_id');
        } elseif ($this->ventureFilter !== 'all' && ctype_digit($this->ventureFilter)) {
            $query->where('suggested_channel_identity_id', (int) $this->ventureFilter);
        }

        if ($this->dispositionFilter === 'unclassified') {
            $query->whereNull('suggested_disposition');
        } elseif ($this->dispositionFilter !== 'all') {
            $query->where('suggested_disposition', $this->dispositionFilter);
        }

        if ($this->platformFilter !== 'all') {
            $query->where('platform', $this->platformFilter);
        }

        if (trim($this->search) !== '') {
            $needle = '%'.trim($this->search).'%';
            $query->where(function (Builder $q) use ($needle): void {
                $q->where('display_name', 'like', $needle)
                    ->orWhere('normalized_handle', 'like', $needle)
                    ->orWhere('email', 'like', $needle)
                    ->orWhere('headline', 'like', $needle)
                    ->orWhere('company_name', 'like', $needle)
                    ->orWhere('ai_summary', 'like', $needle);
            });
        }

        $candidates = $query
            ->orderByDesc('ai_confidence')
            ->orderByDesc('last_interaction_at')
            ->orderByDesc('id')
            ->paginate(20);

        foreach ($candidates as $candidate) {
            if (! array_key_exists($candidate->id, $this->ventureOverrides)) {
                $this->ventureOverrides[$candidate->id] = $candidate->suggested_channel_identity_id !== null
                    ? (string) $candidate->suggested_channel_identity_id
                    : '';
            }
        }

        return view('laravel-crm::livewire.channels.discovery-triage-queue', [
            'candidates' => $candidates,
            'ventures' => $ventures,
            'summary' => $summary,
        ]);
    }
}
