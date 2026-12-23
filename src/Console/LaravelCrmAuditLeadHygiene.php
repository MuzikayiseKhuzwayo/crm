<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\LeadHygieneService;

class LaravelCrmAuditLeadHygiene extends Command
{
    protected $signature = 'laravelcrm:audit-lead-hygiene
                            {--team= : Restrict audit to a specific team_id}
                            {--include-converted : Include already-converted leads}
                            {--json : Output machine-readable JSON}
                            {--auto-merge-safe : Deterministically merge high-confidence duplicate leads & standalone duplicate people}
                            {--dry-run : Preview --auto-merge-safe without mutating records}
                            {--merge-duplicate= : Explicit duplicate Lead ID to merge into --into}
                            {--into= : Explicit surviving target Lead ID for --merge-duplicate}';

    protected $description = 'Audit CRM leads for opaque LinkedIn URN names, placeholder inbound names, and likely duplicates (dry-run by default; explicit --merge-duplicate/--into or --auto-merge-safe to merge).';

    public function handle(LeadHygieneService $hygieneService): int
    {
        $mergeDupId = $this->option('merge-duplicate');
        $mergeTargetId = $this->option('into');

        if ($mergeDupId !== null || $mergeTargetId !== null) {
            return $this->handleExplicitMerge($hygieneService, $mergeDupId, $mergeTargetId);
        }

        $teamId = $this->option('team') !== null ? (int) $this->option('team') : null;

        if ((bool) $this->option('auto-merge-safe')) {
            $dryRun = (bool) $this->option('dry-run');
            $res = $hygieneService->autoMergeSafeDuplicates($teamId, $dryRun);
            $prefix = $dryRun ? '[DRY RUN] ' : '';

            if ((bool) $this->option('json')) {
                $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            $this->info(sprintf(
                '%sAuto-merge complete: clusters=%d leads_merged=%d people_merged=%d',
                $prefix,
                $res['clusters'],
                $res['leads_merged'],
                $res['people_merged']
            ));

            return self::SUCCESS;
        }

        $includeConverted = (bool) $this->option('include-converted');

        $flagged = $hygieneService->auditTeam($teamId, $includeConverted);

        if ((bool) $this->option('json')) {
            $this->line(json_encode([
                'flagged_count' => count($flagged),
                'items' => array_values($flagged),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($flagged === []) {
            $this->info('Lead hygiene audit clean: 0 bad-name or duplicate leads found.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($flagged as $item) {
            $issueLabels = implode(', ', array_map(fn (array $i) => $i['label'], $item['issues']));
            $topDup = $item['duplicate_candidates'][0] ?? null;
            $suggested = $topDup
                ? sprintf('#%d %s (%s)', $topDup['lead_id'], $topDup['title'], $topDup['reason'])
                : '-';

            $rows[] = [
                $item['lead_id'],
                $item['title'],
                $issueLabels,
                $suggested,
            ];
        }

        $this->warn(sprintf('Found %d flagged lead(s) needing review:', count($flagged)));
        $this->table(['Lead ID', 'Title', 'Flags', 'Suggested Merge Target'], $rows);
        $this->line('To merge a confirmed duplicate: php artisan laravelcrm:audit-lead-hygiene --merge-duplicate=<DUP_ID> --into=<TARGET_ID>');

        return self::SUCCESS;
    }

    protected function handleExplicitMerge(LeadHygieneService $hygieneService, mixed $dupId, mixed $targetId): int
    {
        if (! is_numeric($dupId) || ! is_numeric($targetId)) {
            $this->error('Both --merge-duplicate=<ID> and --into=<ID> must be numeric Lead IDs.');

            return self::FAILURE;
        }

        $duplicate = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find((int) $dupId);
        $target = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find((int) $targetId);

        if (! $duplicate) {
            $this->error("Duplicate lead #{$dupId} not found.");

            return self::FAILURE;
        }

        if (! $target) {
            $this->error("Target lead #{$targetId} not found.");

            return self::FAILURE;
        }

        try {
            $stats = $hygieneService->mergeLeadInto($duplicate, $target);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Merged lead #%d ("%s") into #%d ("%s"): activities=%d, recipients=%d, notes=%d, tasks=%d, urn_aliases=%d.',
            $stats['duplicate_id'],
            $duplicate->title,
            $stats['target_id'],
            $target->title,
            $stats['outreach_activities_moved'],
            $stats['campaign_recipients_moved'],
            $stats['notes_moved'],
            $stats['tasks_moved'],
            count($stats['urn_aliases_saved'])
        ));

        return self::SUCCESS;
    }
}
