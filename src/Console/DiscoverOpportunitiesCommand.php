<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\HackerNewsOpportunityCampaignService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityCampaignEnrollmentService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;
use VentureDrake\LaravelCrm\Services\Opportunities\RedditOpportunityCampaignService;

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
        $savedSearchesRun = 0;
        $savedSearchesEnrolled = 0;

        $slot = intdiv((int) now()->hour, 6);
        $hasSavedSearchesTable = Schema::hasTable((new OpportunitySearch)->getTable());
        $enrollmentService = $hasSavedSearchesTable ? app(OpportunityCampaignEnrollmentService::class) : null;

        foreach ($profiles as $profile) {
            $keywords = $profile->resolvedSearchKeywords();

            if ($keywords === []) {
                $fallbackKeyword = trim((string) ($profile->company_name ?? ''));
                if ($fallbackKeyword === '') {
                    $this->recordAutoScanStatus($profile->team_id, [
                        'ran_at' => now()->toIso8601String(),
                        'status' => 'skipped_no_keywords',
                        'inserted' => 0,
                        'processed' => 0,
                        'auto_dismissed' => 0,
                        'keywords' => [],
                    ]);
                } else {
                    $keywords = [$fallbackKeyword];
                }
            }

            $globalDiscoveredForTeam = collect();

            if ($keywords !== []) {
                $selectedKeywords = $this->selectRotatingKeywords($keywords, $keywordsPerRun, $slot);
                $workspacesScanned++;
                $workspaceProcessed = 0;
                $workspaceInserted = 0;
                $workspaceDismissed = 0;
                $workspaceErrors = 0;

                foreach ($selectedKeywords as $keyword) {
                    $keywordsScanned++;

                    try {
                        $found = $discoveryService->discoverForWorkspace($profile, $keyword, $maxPerSource);
                        $workspaceProcessed += $found->count();
                        $discoveredTotal += $found->count();

                        foreach ($found as $opp) {
                            if ($opp->wasRecentlyCreated) {
                                $workspaceInserted++;
                            }
                        }

                        if ($minIntentScore > 0) {
                            foreach ($found as $opp) {
                                if (
                                    $opp->status === Opportunity::STATUS_NEW
                                    && $opp->author_touchpoint_count === 0
                                    && (int) $opp->intent_score < $minIntentScore
                                ) {
                                    $opp->update(['status' => Opportunity::STATUS_DISMISSED]);
                                    $autoDismissed++;
                                    $workspaceDismissed++;
                                }
                            }
                        }

                        $globalDiscoveredForTeam = $globalDiscoveredForTeam->merge(
                            $found->filter(fn ($opp) => $opp->status === Opportunity::STATUS_NEW)
                        );
                    } catch (\Throwable $e) {
                        $workspaceErrors++;
                        $this->warn("Workspace #{$profile->id} keyword \"{$keyword}\" failed: {$e->getMessage()}");
                    }
                }

                $status = match (true) {
                    $workspaceInserted > 0 => 'ok',
                    $workspaceErrors > 0 && $workspaceProcessed === 0 => 'error',
                    default => 'empty',
                };

                $this->recordAutoScanStatus($profile->team_id, [
                    'ran_at' => now()->toIso8601String(),
                    'status' => $status,
                    'inserted' => $workspaceInserted,
                    'processed' => $workspaceProcessed,
                    'auto_dismissed' => $workspaceDismissed,
                    'keywords' => $selectedKeywords,
                ]);
            }

            if ($hasSavedSearchesTable && $enrollmentService !== null) {
                $activeSearches = OpportunitySearch::withoutGlobalScopes()
                    ->where('is_active', true)
                    ->when(
                        $profile->team_id !== null,
                        fn ($q) => $q->where('team_id', $profile->team_id),
                        fn ($q) => $q->whereNull('team_id')
                    )
                    ->get();

                if ($globalDiscoveredForTeam->isNotEmpty()) {
                    foreach ($activeSearches->whereNotNull('linkedin_campaign_id') as $linkedSearch) {
                        if ($linkedSearch->isReddit() || $linkedSearch->isHackerNews()) {
                            continue;
                        }
                        try {
                            $enrollmentService->enrollOpportunitiesForSearch($linkedSearch, $globalDiscoveredForTeam);
                        } catch (\Throwable $e) {
                            $this->warn("Auto-enroll for linked search #{$linkedSearch->id} failed: {$e->getMessage()}");
                        }
                    }
                }

                $dueSearches = $activeSearches->where('schedule', '!=', OpportunitySearch::SCHEDULE_MANUAL);

                foreach ($dueSearches as $savedSearch) {
                    if (! $savedSearch->isDueToRun()) {
                        continue;
                    }

                    try {
                        $runResult = match (true) {
                            $savedSearch->isReddit() => app(RedditOpportunityCampaignService::class)->runSearch($savedSearch, $profile, $maxPerSource),
                            $savedSearch->isHackerNews() => app(HackerNewsOpportunityCampaignService::class)->runSearch($savedSearch, $profile, $maxPerSource),
                            default => $enrollmentService->runSearch($savedSearch, $profile, $maxPerSource),
                        };
                        $savedSearchesRun++;
                        $discoveredTotal += (int) ($runResult['discovered'] ?? 0);
                        $savedSearchesEnrolled += (int) ($runResult['enrolled'] ?? 0);
                    } catch (\Throwable $e) {
                        $this->warn("Saved search #{$savedSearch->id} ({$savedSearch->name}) failed: {$e->getMessage()}");
                    }
                }
            }
        }

        $this->recordGlobalHeartbeat([
            'ran_at' => now()->toIso8601String(),
            'workspaces' => $workspacesScanned,
            'keywords' => $keywordsScanned,
            'processed' => $discoveredTotal,
            'saved_searches_run' => $savedSearchesRun,
            'saved_searches_enrolled' => $savedSearchesEnrolled,
        ]);

        $this->info(sprintf(
            'Opportunity discovery complete: workspaces=%d keywords=%d processed=%d auto_dismissed=%d saved_searches=%d enrolled=%d min_score=%d',
            $workspacesScanned,
            $keywordsScanned,
            $discoveredTotal,
            $autoDismissed,
            $savedSearchesRun,
            $savedSearchesEnrolled,
            $minIntentScore
        ));

        return self::SUCCESS;
    }

    /**
     * Deterministically rotate through a workspace's ICP keywords across 6-hour slots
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

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function recordAutoScanStatus(?int $teamId, array $payload): void
    {
        $name = self::teamSettingKey($teamId);
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';

        Cache::put('laravel-crm.'.$name, $payload, now()->addDays(7));

        if (! Schema::hasTable((new Setting)->getTable())) {
            return;
        }

        $existing = Setting::withoutGlobalScopes()
            ->where('name', $name)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->first();

        if ($existing) {
            $existing->value = $encoded;
            $existing->save();
        } else {
            Setting::withoutGlobalScopes()->create([
                'team_id' => $teamId,
                'name' => $name,
                'value' => $encoded,
                'global' => 1,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function recordGlobalHeartbeat(array $payload): void
    {
        $name = 'opportunities_scheduler_heartbeat';
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';

        Cache::put('laravel-crm.'.$name, $payload, now()->addDays(7));

        if (! Schema::hasTable((new Setting)->getTable())) {
            return;
        }

        $existing = Setting::withoutGlobalScopes()
            ->where('name', $name)
            ->whereNull('team_id')
            ->first();

        if ($existing) {
            $existing->value = $encoded;
            $existing->save();
        } else {
            Setting::withoutGlobalScopes()->create([
                'team_id' => null,
                'name' => $name,
                'value' => $encoded,
                'global' => 1,
            ]);
        }
    }

    public static function teamSettingKey(?int $teamId): string
    {
        return 'opportunities_last_autoscan_team_'.($teamId !== null ? $teamId : 'global');
    }
}
