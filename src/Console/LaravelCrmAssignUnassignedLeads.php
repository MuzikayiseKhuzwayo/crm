<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\LeadCampaignClassifierService;

class LaravelCrmAssignUnassignedLeads extends Command
{
    protected $signature = 'laravelcrm:assign-unassigned-leads
                            {--dry-run : Preview classification counts without creating campaign recipients}';

    protected $description = 'Classify and enroll all leads not yet assigned to any campaign (fallen_off/standby/disqualified enrolled as skipped, never queued)';

    public function handle(LeadCampaignClassifierService $classifier): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $recipientTable = (new LinkedinCampaignRecipient)->getTable();
        $leadTable = (new Lead)->getTable();

        $unassignedIds = DB::table("{$leadTable} as l")
            ->whereNull('l.deleted_at')
            ->whereNotExists(function ($q) use ($recipientTable) {
                $q->select(DB::raw(1))
                    ->from("{$recipientTable} as r")
                    ->whereColumn('r.lead_id', 'l.id');
            })
            ->orderBy('l.id')
            ->pluck('l.id')
            ->all();

        $total = count($unassignedIds);
        if ($total === 0) {
            $this->info('All active leads are already assigned to at least one campaign.');

            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '')."Found {$total} unassigned active lead(s). Classifying...");

        $campaignsByTeam = [];
        $byCampaign = [];
        $byStatus = ['queued' => 0, 'skipped' => 0, 'unmatched' => 0];

        foreach (array_chunk($unassignedIds, 200) as $chunkIds) {
            $leads = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with(['leadSource', 'pipelineStage', 'organization', 'person'])
                ->whereIn('id', $chunkIds)
                ->get();

            foreach ($leads as $lead) {
                $teamKey = $lead->team_id ?? 'null';
                if (! isset($campaignsByTeam[$teamKey])) {
                    $campaignsByTeam[$teamKey] = $classifier->loadCampaignsForTeam($lead->team_id);
                }

                $campaigns = $campaignsByTeam[$teamKey];
                if ($dryRun) {
                    $campaign = $classifier->classifyCampaign($lead, $campaigns);
                    if (! $campaign) {
                        $byStatus['unmatched']++;

                        continue;
                    }
                    $label = "[#{$campaign->id}] {$campaign->name}";
                    $byCampaign[$label] = ($byCampaign[$label] ?? 0) + 1;
                    $isQueued = ! in_array((string) $lead->relay_status, ['fallen_off', 'disqualified', 'standby', 'engaged'], true);
                    $byStatus[$isQueued ? 'queued' : 'skipped']++;
                } else {
                    $recipient = $classifier->ensureLeadAssigned($lead, $campaigns);
                    if (! $recipient) {
                        $byStatus['unmatched']++;

                        continue;
                    }
                    $campaign = $campaigns->firstWhere('id', $recipient->linkedin_campaign_id);
                    $label = $campaign ? "[#{$campaign->id}] {$campaign->name}" : "[#{$recipient->linkedin_campaign_id}]";
                    $byCampaign[$label] = ($byCampaign[$label] ?? 0) + 1;
                    $byStatus[$recipient->status === LinkedinCampaignRecipient::STATUS_QUEUED ? 'queued' : 'skipped']++;
                }
            }
        }

        arsort($byCampaign);
        $this->newLine();
        $this->info(($dryRun ? '[DRY RUN] ' : '').'Campaign Assignment Summary:');
        foreach ($byCampaign as $label => $count) {
            $this->line(sprintf('  %4d -> %s', $count, $label));
        }

        $this->newLine();
        $this->info(sprintf(
            '%sTotals: queued=%d, skipped(never messaged)=%d, unmatched=%d',
            $dryRun ? '[DRY RUN] ' : '',
            $byStatus['queued'],
            $byStatus['skipped'],
            $byStatus['unmatched']
        ));

        return self::SUCCESS;
    }
}
