<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

class LaravelCrmReconcileOutreachTasks extends Command
{
    protected $signature = 'laravelcrm:reconcile-outreach-tasks
                            {--campaign= : Restrict reconciliation to leads enrolled in a specific campaign ID}
                            {--dry-run : Preview tasks that would be completed without persisting changes}';

    protected $description = 'Auto-complete open outreach playbook tasks that have already been satisfied by recorded OutreachActivity rows';

    public function handle(OutreachActivityService $activityService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $campaignId = $this->option('campaign') !== null ? (int) $this->option('campaign') : null;

        if ($dryRun) {
            $this->warn('DRY RUN MODE: No tasks will be modified.');
        }

        $openTasksQuery = Task::withoutGlobalScope(BelongsToTeamsScope::class)
            ->whereNull('completed_at')
            ->whereIn('taskable_type', [Lead::class, Person::class]);

        $campaignLeadIds = null;
        if ($campaignId !== null && $campaignId > 0) {
            $campaignLeadIds = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('linkedin_campaign_id', $campaignId)
                ->pluck('lead_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (empty($campaignLeadIds)) {
                $this->info("No leads found for campaign #{$campaignId}.");

                return self::SUCCESS;
            }

            $openTasksQuery->where('taskable_type', Lead::class)
                ->whereIn('taskable_id', $campaignLeadIds);
        }

        $openTasks = $openTasksQuery->orderBy('id')->get();

        if ($openTasks->isEmpty()) {
            $this->info('No open lead/person tasks found.');

            return self::SUCCESS;
        }

        $leadIds = $openTasks->where('taskable_type', Lead::class)->pluck('taskable_id')->unique()->values()->all();
        $personIds = $openTasks->where('taskable_type', Person::class)->pluck('taskable_id')->unique()->values()->all();

        $activities = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where(function (Builder $q) {
                $q->whereIn('activity_type', [
                    OutreachActivity::TYPE_CONNECTION_SENT,
                    OutreachActivity::TYPE_CONNECTION_ACCEPTED,
                ])->orWhere(function (Builder $mq) {
                    $mq->where('activity_type', OutreachActivity::TYPE_MESSAGE_SENT)
                        ->where('direction', OutreachActivity::DIRECTION_OUTBOUND);
                });
            })
            ->where(function (Builder $q) use ($leadIds, $personIds) {
                if (! empty($leadIds)) {
                    $q->whereIn('lead_id', $leadIds);
                }
                if (! empty($personIds)) {
                    ! empty($leadIds) ? $q->orWhereIn('person_id', $personIds) : $q->whereIn('person_id', $personIds);
                }
            })
            ->orderBy('occurred_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($activities->isEmpty()) {
            $this->info('No qualifying outbound outreach activities match any open tasks.');

            return self::SUCCESS;
        }

        $activitiesByLead = $activities->filter(fn (OutreachActivity $a) => $a->lead_id !== null)->groupBy('lead_id');
        $activitiesByPerson = $activities->filter(fn (OutreachActivity $a) => $a->person_id !== null)->groupBy('person_id');

        $completedTasks = 0;
        $affectedLeads = [];

        foreach ($openTasks as $task) {
            $candidateActivities = $task->taskable_type === Lead::class
                ? ($activitiesByLead->get($task->taskable_id) ?? collect())
                : ($activitiesByPerson->get($task->taskable_id) ?? collect());

            $matchingActivity = $candidateActivities->first(
                fn (OutreachActivity $activity): bool => $activityService->isTaskSatisfiedByActivity($task, $activity)
            );

            if (! $matchingActivity) {
                continue;
            }

            $completedTasks++;
            if ($task->taskable_type === Lead::class) {
                $affectedLeads[$task->taskable_id] = true;
            }

            if ($dryRun) {
                continue;
            }

            $activityService->reconcileOpenOutreachTasksForActivity($matchingActivity);
        }

        $verb = $dryRun ? 'Would complete' : 'Completed';
        $this->info("{$verb} {$completedTasks} open outreach task(s) across ".count($affectedLeads).' lead(s).');

        return self::SUCCESS;
    }
}
