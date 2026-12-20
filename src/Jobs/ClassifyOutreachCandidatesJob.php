<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\CandidateClassificationService;
use VentureDrake\LaravelCrm\Services\CandidateTriageService;

class ClassifyOutreachCandidatesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    /**
     * @param  array<int, int>  $candidateIds
     */
    public function __construct(
        public ?int $teamId = null,
        public array $candidateIds = []
    ) {}

    public function handle(
        CandidateClassificationService $service,
        ?CandidateTriageService $triageService = null
    ): void {
        $triage = $triageService ?? app(CandidateTriageService::class);

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $this->candidateIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids !== []) {
            $candidates = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when(
                    $this->teamId === null,
                    fn (Builder $q) => $q->whereNull('team_id'),
                    fn (Builder $q) => $q->where('team_id', $this->teamId)
                )
                ->whereIn('id', $ids)
                ->where('status', OutreachContactCandidate::STATUS_PENDING_TRIAGE)
                ->whereNull('classified_at')
                ->get();

            if ($candidates->isNotEmpty()) {
                $service->classifyBatch($candidates, $this->teamId);
                $triage->autoTriageClassified($this->teamId, $candidates->pluck('id')->all());
            }

            return;
        }

        $stats = $service->classifyPendingForTeam($this->teamId);
        $triage->autoTriageClassified($this->teamId);

        if (($stats['processed'] ?? 0) > 0) {
            $hasRemaining = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when(
                    $this->teamId === null,
                    fn (Builder $q) => $q->whereNull('team_id'),
                    fn (Builder $q) => $q->where('team_id', $this->teamId)
                )
                ->where('status', OutreachContactCandidate::STATUS_PENDING_TRIAGE)
                ->whereNull('classified_at')
                ->exists();

            if ($hasRemaining) {
                self::dispatch($this->teamId);
            }
        }
    }
}
