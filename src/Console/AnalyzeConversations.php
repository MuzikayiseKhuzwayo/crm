<?php

namespace VentureDrake\LaravelCrm\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use VentureDrake\LaravelCrm\Jobs\ExtractConversationContextJob;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\ConversationIntelligenceService;

class AnalyzeConversations extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:analyze-conversations
                            {--lead= : Analyze a specific Lead ID}
                            {--limit=50 : Maximum number of leads to process}
                            {--stale-only : Only process leads never analyzed or with newer outreach messages}
                            {--sync : Run analysis synchronously with per-lead latency and LLM status telemetry}
                            {--dry-run : List matching leads without queueing jobs or writing intelligence}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill or refresh Qwen3-4B conversation intelligence for leads with outreach activity transcripts';

    public function handle(ConversationIntelligenceService $service): int
    {
        $leadIdOption = $this->option('lead');
        $limit = max(1, (int) $this->option('limit'));
        $staleOnly = (bool) $this->option('stale-only');
        $runSync = (bool) $this->option('sync');
        $dryRun = (bool) $this->option('dry-run');

        if ($leadIdOption !== null && trim((string) $leadIdOption) !== '') {
            $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find((int) $leadIdOption);
            if (! $lead) {
                $this->error("Lead #{$leadIdOption} not found.");

                return self::FAILURE;
            }
            $leads = collect([$lead]);
        } else {
            $activityTable = (new OutreachActivity)->getTable();
            $leadTable = (new Lead)->getTable();

            $latestPerLead = DB::table($activityTable)
                ->select('lead_id', DB::raw('MAX(occurred_at) as latest_occurred_at'), DB::raw('COUNT(*) as activity_count'))
                ->whereNotNull('lead_id')
                ->whereNotNull('body')
                ->where('body', '!=', '')
                ->whereNull('deleted_at')
                ->groupBy('lead_id')
                ->orderByDesc('latest_occurred_at')
                ->get();

            $candidateIds = [];
            if ($latestPerLead->isNotEmpty()) {
                $leadMap = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->whereIn('id', $latestPerLead->pluck('lead_id')->all())
                    ->get()
                    ->keyBy('id');

                foreach ($latestPerLead as $row) {
                    /** @var Lead|null $candidate */
                    $candidate = $leadMap->get((int) $row->lead_id);
                    if (! $candidate) {
                        continue;
                    }

                    if ($staleOnly && $candidate->conversation_intelligence_synced_at !== null) {
                        $latestAt = $row->latest_occurred_at ? Carbon::parse($row->latest_occurred_at) : null;
                        if ($latestAt === null || $candidate->conversation_intelligence_synced_at->greaterThanOrEqualTo($latestAt)) {
                            continue;
                        }
                    }

                    $candidateIds[] = $candidate->id;
                    if (count($candidateIds) >= $limit) {
                        break;
                    }
                }
            }

            $leads = $candidateIds === []
                ? collect()
                : Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->whereIn('id', $candidateIds)
                    ->get()
                    ->sortBy(fn (Lead $l) => array_search($l->id, $candidateIds, true))
                    ->values();
        }

        $prefix = $dryRun ? '[DRY RUN] ' : '';

        if ($dryRun) {
            foreach ($leads as $lead) {
                $this->line(sprintf('  - Lead #%d: %s (synced_at=%s)', $lead->id, $lead->title, $lead->conversation_intelligence_synced_at?->toIso8601String() ?? 'never'));
            }
            $this->info(sprintf('%sConversation intelligence backfill scan complete: candidates=%d', $prefix, $leads->count()));

            return self::SUCCESS;
        }

        $queued = 0;
        $analyzed = 0;
        $llmOk = 0;
        $llmUnavailable = 0;

        foreach ($leads as $lead) {
            if ($runSync) {
                $start = hrtime(true);
                $result = $service->analyzeLead($lead);
                $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);
                $status = (string) ($result['llm_status'] ?? 'unknown');

                $analyzed++;
                if ($status === 'ok') {
                    $llmOk++;
                } elseif ($status === 'unavailable') {
                    $llmUnavailable++;
                }

                $this->line(sprintf(
                    '  - Lead #%d (%s): llm_status=%s messages=%d bullets=%d stakeholders=%d latency_ms=%d',
                    $lead->id,
                    $lead->title,
                    $status,
                    (int) ($result['messages_analyzed'] ?? 0),
                    count($result['summary_bullets'] ?? []),
                    count($result['stakeholders'] ?? []),
                    $latencyMs
                ));
            } else {
                ExtractConversationContextJob::dispatch($lead->id);
                $queued++;
            }
        }

        $this->info(sprintf(
            'Conversation intelligence complete: candidates=%d queued=%d analyzed=%d llm_ok=%d llm_unavailable=%d',
            $leads->count(),
            $queued,
            $analyzed,
            $llmOk,
            $llmUnavailable
        ));

        return self::SUCCESS;
    }
}
