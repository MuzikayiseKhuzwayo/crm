<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

class DiscoverOpportunitiesCommand extends Command
{
    protected $signature = 'laravelcrm:discover-opportunities
                            {--team= : Optional team ID to scope discovery}
                            {--limit= : Max candidates per source (defaults to config)}
                            {--min-score= : Auto-dismiss newly discovered opportunities below this intent score}';

    protected $description = 'Discover fresh multi-channel opportunities off-screen for active workspaces and auto-filter low-intent noise.';

    public function handle(OpportunityDiscoveryService $discoveryService): int
    {
        if (! Schema::hasTable((new WorkspaceProfile)->getTable()) || ! Schema::hasTable((new Opportunity)->getTable())) {
            $this->info('Opportunities tables not migrated yet — skipping.');

            return self::SUCCESS;
        }

        $teamOption = $this->option('team');
        $limitOption = $this->option('limit');
        $minScoreOption = $this->option('min-score');

        $maxPerSource = is_numeric($limitOption)
            ? max(1, min(15, (int) $limitOption))
            : max(1, min(15, (int) config('laravel-crm.opportunities.auto_discover_max_per_source', 5)));

        $minIntentScore = is_numeric($minScoreOption)
            ? max(0, min(100, (int) $minScoreOption))
            : max(0, min(100, (int) config('laravel-crm.opportunities.auto_discover_min_intent', 55)));

        $keywordsPerRun = max(1, min(5, (int) config('laravel-crm.opportunities.auto_discover_keywords_per_run', 2)));

        $query = WorkspaceProfile::withoutGlobalScopes();
        if (is_numeric($teamOption)) {
            $query->where('team_id', (int) $teamOption);
        }

        $profiles = $query->get();

        $workspacesScanned = 0;
        $keywordsScanned = 0;
        $discoveredTotal = 0;
        $autoDismissed = 0;

        $slot = intdiv((int) now()->hour, 2);

        foreach ($profiles as $profile) {
            $icp = is_array($profile->icp_structured_json) ? $profile->icp_structured_json : [];
            $keywords = array_values(array_filter(array_map(
                fn ($kw) => trim((string) $kw),
                (array) ($icp['search_keywords'] ?? [])
            )));

            if ($keywords === []) {
                $fallbackKeyword = trim((string) ($profile->company_name ?? ''));
                if ($fallbackKeyword === '') {
                    continue;
                }
                $keywords = [$fallbackKeyword];
            }

            $selectedKeywords = $this->selectRotatingKeywords($keywords, $keywordsPerRun, $slot);
            $workspacesScanned++;

            foreach ($selectedKeywords as $keyword) {
                $keywordsScanned++;

                try {
                    $found = $discoveryService->discoverForWorkspace($profile, $keyword, $maxPerSource);
                    $discoveredTotal += $found->count();

                    if ($minIntentScore > 0) {
                        foreach ($found as $opp) {
                            if (
                                $opp->status === Opportunity::STATUS_NEW
                                && $opp->author_touchpoint_count === 0
                                && (int) $opp->intent_score < $minIntentScore
                            ) {
                                $opp->update(['status' => Opportunity::STATUS_DISMISSED]);
                                $autoDismissed++;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    $this->warn("Workspace #{$profile->id} keyword \"{$keyword}\" failed: {$e->getMessage()}");
                }
            }
        }

        $this->info(sprintf(
            'Opportunity discovery complete: workspaces=%d keywords=%d processed=%d auto_dismissed=%d min_score=%d',
            $workspacesScanned,
            $keywordsScanned,
            $discoveredTotal,
            $autoDismissed,
            $minIntentScore
        ));

        return self::SUCCESS;
    }

    /**
     * Deterministically rotate through a workspace's ICP keywords across 2-hour slots
     * so every keyword gets swept over the day without multiplying API spend per run.
     *
     * @param  array<int, string>  $keywords
     * @return array<int, string>
     */
    protected function selectRotatingKeywords(array $keywords, int $count, int $slot): array
    {
        $total = count($keywords);
        if ($total <= $count) {
            return $keywords;
        }

        $selected = [];
        $start = ($slot * $count) % $total;
        for ($i = 0; $i < $count; $i++) {
            $selected[] = $keywords[($start + $i) % $total];
        }

        return array_values(array_unique($selected));
    }
}
