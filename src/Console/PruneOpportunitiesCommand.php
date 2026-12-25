<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityActivityEvaluator;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

class PruneOpportunitiesCommand extends Command
{
    protected $signature = 'laravelcrm:prune-opportunities
                            {--team= : Optional team ID to scope pruning}
                            {--reddit-days= : Delete Reddit opportunities older than this many days since posted (defaults to config: 14)}
                            {--backfill-reddit-dates : Backfill missing posted_at timestamps from Reddit JSON before pruning}
                            {--limit=200 : Max Reddit rows to backfill per run}
                            {--dry-run : Preview counts without modifying or deleting rows}
                            {--force : Permanently delete instead of soft-deleting}';

    protected $description = 'Backfill missing Reddit post dates and prune Reddit opportunities older than 14 days since posted.';

    public function handle(
        OpportunityDiscoveryService $discoveryService,
        OpportunityActivityEvaluator $activityEvaluator
    ): int {
        if (! Schema::hasTable((new Opportunity)->getTable())) {
            $this->info('Opportunities table not migrated yet — skipping.');

            return self::SUCCESS;
        }

        $teamOption = $this->option('team');
        $teamId = is_numeric($teamOption) ? (int) $teamOption : null;
        $daysOption = $this->option('reddit-days');
        $redditDays = is_numeric($daysOption)
            ? max(1, (int) $daysOption)
            : max(1, (int) config('laravel-crm.opportunities.reddit_prune_days', 14));
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $limit = max(1, min(1000, (int) ($this->option('limit') ?: 200)));

        $backfilled = 0;
        $deadFlagged = 0;

        if ((bool) $this->option('backfill-reddit-dates')) {
            $missingQuery = Opportunity::withoutGlobalScopes()
                ->where('platform', 'reddit')
                ->whereNull('posted_at')
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->orderBy('discovered_at')
                ->limit($limit);

            foreach ($missingQuery->get() as $opp) {
                $meta = $discoveryService->fetchRedditThreadMetadata((string) $opp->source_url);
                if ($meta === null) {
                    continue;
                }

                $backfilled++;

                if (! $dryRun) {
                    $updates = [];
                    if ($meta['posted_at'] !== null) {
                        $updates['posted_at'] = $meta['posted_at'];
                        $updates['last_activity_at'] = $opp->last_activity_at ?? $meta['posted_at'];
                    }
                    if ($meta['comment_count'] !== null) {
                        $updates['comment_count'] = $meta['comment_count'];
                    }
                    if ($meta['engagement_score'] !== null) {
                        $updates['engagement_score'] = $meta['engagement_score'];
                    }
                    if ($updates !== []) {
                        $opp->update($updates);
                    }

                    $eval = $activityEvaluator->evaluateOpportunity($opp->fresh(), [
                        'locked' => $meta['locked'],
                        'archived' => $meta['archived'],
                        'removed' => $meta['removed'],
                    ], true);

                    if ($eval['flagged']) {
                        $deadFlagged++;
                    }
                }
            }
        }

        $cutoff = now()->subDays($redditDays);

        $pruneQuery = Opportunity::withoutGlobalScopes()
            ->where('platform', 'reddit')
            ->where('status', '!=', Opportunity::STATUS_PROMOTED)
            ->whereNull('lead_id')
            ->whereRaw('COALESCE(posted_at, discovered_at) < ?', [$cutoff->toDateTimeString()])
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId));

        $matchingCount = (clone $pruneQuery)->count();
        $deletedCount = 0;

        if (! $dryRun && $matchingCount > 0) {
            if ($force) {
                $deletedCount = $pruneQuery->forceDelete();
            } else {
                $deletedCount = $pruneQuery->delete();
            }
        }

        $this->info(sprintf(
            'Opportunity prune (%s): reddit_days=%d backfilled=%d dead_flagged=%d matched=%d deleted=%d mode=%s',
            $dryRun ? 'DRY-RUN' : 'LIVE',
            $redditDays,
            $backfilled,
            $deadFlagged,
            $matchingCount,
            $deletedCount,
            $force ? 'force' : 'soft'
        ));

        return self::SUCCESS;
    }
}
