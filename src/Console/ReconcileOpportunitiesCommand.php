<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReconciliationService;

class ReconcileOpportunitiesCommand extends Command
{
    protected $signature = 'laravelcrm:reconcile-opportunities
                            {--team= : Optional team ID to scope reconciliation}
                            {--limit=200 : Max opportunities to verify per run}';

    protected $description = 'Verify engaged and open opportunities against CRM Leads and active conversations, auto-promoting matches.';

    public function handle(OpportunityReconciliationService $reconciliationService): int
    {
        if (! Schema::hasTable((new Opportunity)->getTable())) {
            $this->info('Opportunities table not migrated yet — skipping.');

            return self::SUCCESS;
        }

        $teamOption = $this->option('team');
        $teamId = is_numeric($teamOption) ? (int) $teamOption : null;
        $limit = max(1, min(1000, (int) ($this->option('limit') ?: 200)));

        $summary = $reconciliationService->reconcileForTeam($teamId, $limit);

        $this->info(sprintf(
            'Opportunity reconciliation complete: checked=%d promoted_lead=%d promoted_conversation=%d leads_created=%d replies_detected=%d dead_flagged=%d verified_only=%d',
            $summary['checked'],
            $summary['promoted_from_lead'],
            $summary['promoted_from_conversation'],
            $summary['leads_created'],
            $summary['replies_detected'] ?? 0,
            $summary['dead_flagged'] ?? 0,
            $summary['verified_only']
        ));

        return self::SUCCESS;
    }
}
