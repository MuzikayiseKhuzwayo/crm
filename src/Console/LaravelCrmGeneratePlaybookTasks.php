<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\SalesPlaybookService;

class LaravelCrmGeneratePlaybookTasks extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:generate-playbook-tasks
                            {--lead= : Specific Lead ID to generate playbook tasks for}
                            {--stage= : Target pipeline stage ID (default: all active leads without tasks)}
                            {--limit=0 : Maximum number of leads to process (0 for unlimited)}
                            {--force : Force regenerate tasks even if a task already exists}
                            {--dry-run : Preview leads missing tasks without persisting changes}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill and generate personalized Sales Playbook V2 tasks for leads without assigned tasks';

    /**
     * Execute the console command.
     */
    public function handle(SalesPlaybookService $playbookService): int
    {
        $this->info('Initializing Institutional Sales Motions V2 Task Generator (DUB-REV-SALES-MOTIONS-V2-002 / TFA-REV-SALES-MOTIONS-V2-001)...');

        $query = Lead::whereNull('deleted_at')->with(['person', 'organization', 'pipelineStage', 'ownerUser', 'assignedToUser', 'labels']);

        if ($leadId = $this->option('lead')) {
            $query->where('id', $leadId);
        } elseif ($stageId = $this->option('stage')) {
            $query->where('pipeline_stage_id', $stageId);
        }

        if ($limit = (int) $this->option('limit')) {
            $query->limit($limit);
        }

        $leads = $query->get();
        $force = (bool) $this->option('force');
        $isDryRun = (bool) $this->option('dry-run');

        if ($isDryRun) {
            $this->warn('DRY RUN MODE ENABLED: No tasks will be written to the database.');
        }

        $this->info("Evaluating {$leads->count()} candidate leads for Playbook task generation...");

        $createdCount = 0;
        $skippedExistingCount = 0;
        $skippedIneligibleCount = 0;
        $updatedCount = 0;
        $angleCounts = [];

        $progressBar = $this->output->createProgressBar($leads->count());
        $progressBar->start();

        foreach ($leads as $lead) {
            if (! $playbookService->isEligibleForInitialTask($lead)) {
                $skippedIneligibleCount++;
                $progressBar->advance();

                continue;
            }

            $existingCount = Task::where(function ($q) use ($lead) {
                $q->where('taskable_type', $lead->getMorphClass())
                    ->orWhere('taskable_type', Lead::class);
            })
                ->where('taskable_id', $lead->id)
                ->count();

            if ($existingCount > 0 && ! $force) {
                $skippedExistingCount++;
                $progressBar->advance();

                continue;
            }

            $recommendedAngle = $playbookService->detectRecommendedAngle($lead);
            $angleCounts[$recommendedAngle] = ($angleCounts[$recommendedAngle] ?? 0) + 1;

            if ($isDryRun) {
                if ($existingCount > 0 && $force) {
                    $updatedCount++;
                } else {
                    $createdCount++;
                }
                $progressBar->advance();

                continue;
            }

            $task = $playbookService->ensureInitialTaskForLead($lead, $force);
            if ($task) {
                if ($existingCount > 0 && $force) {
                    $updatedCount++;
                } else {
                    $createdCount++;
                }
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $this->newLine(2);

        $rows = [
            ['Total Leads Evaluated', $leads->count()],
            ['Tasks Created', $createdCount],
            ['Tasks Updated (Forced)', $updatedCount],
            ['Leads Skipped (Task Already Exists)', $skippedExistingCount],
            ['Leads Skipped (Terminal / Converted / Inactive)', $skippedIneligibleCount],
            ['Dubstrata Angle A (Crypto Prop / MMs)', $angleCounts['connection_angle_a'] ?? 0],
            ['Dubstrata Angle B (Systematic Macro)', $angleCounts['connection_angle_b'] ?? 0],
            ['Dubstrata Angle C (Quant Devs / Infra)', $angleCounts['connection_angle_c'] ?? 0],
            ['Techfusion Angle A (Inbound / Speed-to-Lead)', $angleCounts['tfa_connection_angle_a'] ?? 0],
            ['Techfusion Angle B (Operations / OMS)', $angleCounts['tfa_connection_angle_b'] ?? 0],
            ['Techfusion Angle C (CTOs / Pipelines)', $angleCounts['tfa_connection_angle_c'] ?? 0],
            ['Techfusion Angle D (Marketing / Content)', $angleCounts['tfa_connection_angle_d'] ?? 0],
        ];

        $this->table(['Metric', 'Count'], $rows);

        $this->info('Playbook task generation completed successfully.');

        return self::SUCCESS;
    }
}
