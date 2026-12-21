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
use VentureDrake\LaravelCrm\Services\LeadStatusAutomationService;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

class LaravelCrmReconcileOutreachTasks extends Command
{
    protected $signature = 'laravelcrm:reconcile-outreach-tasks
                            {--campaign= : Restrict reconciliation to leads enrolled in a specific campaign ID}
                            {--cleanup-stale : Also soft-delete open tasks on fallen_off/disqualified leads and close initial outreach tasks on Closed Won/Lost leads}
                            {--archive-capped-connections : Soft-delete overdue initial outreach tasks whose lead is already enrolled in an outreach campaign}
                            {--defer-uncapped-per-day=0 : Stagger remaining overdue uncontacted initial outreach tasks (not in a campaign) across weekday buckets of N/day}
                            {--dry-run : Preview tasks that would be completed or cleaned up without persisting changes}';

    protected $description = 'Auto-complete open outreach playbook tasks already satisfied by OutreachActivity or contacted campaign recipients';

    public function handle(OutreachActivityService $activityService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cleanupStale = (bool) $this->option('cleanup-stale');
        $archiveCappedConnections = (bool) $this->option('archive-capped-connections');
        $deferUncappedPerDay = max(0, (int) $this->option('defer-uncapped-per-day'));
        $campaignId = $this->option('campaign') !== null ? (int) $this->option('campaign') : null;
        $now = now();

        if ($dryRun) {
            $this->warn('DRY RUN MODE: No tasks will be modified.');
        }

        $openTasksQuery = Task::withoutGlobalScope(BelongsToTeamsScope::class)
            ->whereNull('completed_at')
            ->whereIn('taskable_type', [Lead::class, Person::class]);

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

        $activitiesByLead = $activities->filter(fn (OutreachActivity $a) => $a->lead_id !== null)->groupBy('lead_id');
        $activitiesByPerson = $activities->filter(fn (OutreachActivity $a) => $a->person_id !== null)->groupBy('person_id');

        $contactedStatuses = [
            LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
            LinkedinCampaignRecipient::STATUS_CONNECTED,
            LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            LinkedinCampaignRecipient::STATUS_REPLIED,
            LinkedinCampaignRecipient::STATUS_COMPLETED,
        ];

        $allRecipientsByLead = empty($leadIds)
            ? collect()
            : LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->whereIn('lead_id', $leadIds)
                ->orderBy('id', 'asc')
                ->get()
                ->groupBy('lead_id');

        $contactedRecipientsByLead = $allRecipientsByLead->map(
            fn ($recs) => $recs->filter(fn (LinkedinCampaignRecipient $r): bool => in_array($r->status, $contactedStatuses, true))->values()
        )->filter(fn ($recs) => $recs->isNotEmpty());

        $leadsById = empty($leadIds)
            ? collect()
            : Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with('pipelineStage')
                ->whereIn('id', $leadIds)
                ->get()
                ->keyBy('id');

        $completedTasks = 0;
        $softDeletedStaleTasks = 0;
        $archivedCappedTasks = 0;
        $deferredUncappedTasks = 0;
        $affectedLeads = [];

        foreach ($openTasks as $task) {
            // 1. Optional stale cleanup for fallen_off/disqualified or Closed Won/Lost leads
            if ($cleanupStale && $task->taskable_type === Lead::class) {
                /** @var Lead|null $lead */
                $lead = $leadsById->get($task->taskable_id);
                if ($lead) {
                    if (in_array($lead->relay_status, ['standby', 'fallen_off', 'disqualified'], true)) {
                        $softDeletedStaleTasks++;
                        $affectedLeads[$lead->id] = true;

                        if (! $dryRun) {
                            $note = $lead->relay_status === 'standby'
                                ? '[Account Relay: Deferred while lead on standby]'
                                : "[Account Relay: Inactive due to lead {$lead->relay_status}]";
                            if (! str_contains((string) $task->description, $note)) {
                                $task->description = trim(($task->description ?? '')."\n".$note);
                                $task->saveQuietly();
                            }
                            $task->delete();
                        }

                        continue;
                    }

                    $stageName = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
                    if (in_array($stageName, ['closed won', 'closed lost'], true) && $this->isInitialOutreachTask($task)) {
                        $completedTasks++;
                        $affectedLeads[$lead->id] = true;

                        if (! $dryRun) {
                            $auditNote = "[Auto-completed: Lead already in {$lead->pipelineStage->name}]";
                            if (! str_contains((string) $task->description, '[Auto-completed')) {
                                $task->description = trim(($task->description ?? '')."\n\n".$auditNote);
                            }
                            $task->completed_at = now();
                            $task->saveQuietly();
                        }

                        continue;
                    }
                }
            }

            // 2. Match against recorded OutreachActivity rows
            $candidateActivities = $task->taskable_type === Lead::class
                ? ($activitiesByLead->get($task->taskable_id) ?? collect())
                : ($activitiesByPerson->get($task->taskable_id) ?? collect());

            $matchingActivity = $candidateActivities->first(
                fn (OutreachActivity $activity): bool => $activityService->isTaskSatisfiedByActivity($task, $activity)
            );

            if ($matchingActivity) {
                $completedTasks++;
                if ($task->taskable_type === Lead::class) {
                    $affectedLeads[$task->taskable_id] = true;
                }

                if (! $dryRun) {
                    $activityService->reconcileOpenOutreachTasksForActivity($matchingActivity);
                }

                continue;
            }

            // 3. Fallback: initial outreach tasks whose lead already has a contacted campaign recipient (pre-OutreachActivity)
            if ($task->taskable_type === Lead::class && $this->isInitialOutreachTask($task)) {
                $contactedRecipient = ($contactedRecipientsByLead->get($task->taskable_id) ?? collect())->first();
                if ($contactedRecipient) {
                    $completedTasks++;
                    $affectedLeads[$task->taskable_id] = true;

                    if (! $dryRun) {
                        $completedAt = $contactedRecipient->last_dm_sent_at
                            ?? $contactedRecipient->replied_at
                            ?? $contactedRecipient->connected_at
                            ?? $contactedRecipient->connect_sent_at
                            ?? $contactedRecipient->updated_at
                            ?? now();

                        $platformLabel = ucfirst(strtolower(trim((string) ($contactedRecipient->platform ?: 'outreach'))));
                        $auditNote = "[Auto-completed via {$platformLabel} campaign status ({$contactedRecipient->status}) on {$completedAt->format('Y-m-d H:i')}]";
                        if (! str_contains((string) $task->description, '[Auto-completed')) {
                            $task->description = trim(($task->description ?? '')."\n\n".$auditNote);
                        }
                        $task->completed_at = $completedAt;
                        $task->saveQuietly();

                        app(LeadStatusAutomationService::class)->handleTaskCompleted($task, autoCreateTasks: false);
                    }

                    continue;
                }

                // 4. Optional hybrid backlog cleanup for overdue connection-capped initial outreach tasks
                $isOverdue = $task->due_at !== null && $task->due_at->lt($now);
                if ($isOverdue && ($archiveCappedConnections || $deferUncappedPerDay > 0)) {
                    $leadRecipients = $allRecipientsByLead->get($task->taskable_id) ?? collect();

                    if ($archiveCappedConnections && $leadRecipients->isNotEmpty()) {
                        $archivedCappedTasks++;
                        $affectedLeads[$task->taskable_id] = true;

                        if (! $dryRun) {
                            $statusLabel = (string) ($leadRecipients->first()->status ?: 'queued');
                            $auditNote = "[Bulk-archived: LinkedIn connection-capped campaign backlog (status={$statusLabel}) on {$now->format('Y-m-d')}]";
                            if (! str_contains((string) $task->description, '[Bulk-archived:')) {
                                $task->description = trim(($task->description ?? '')."\n\n".$auditNote);
                                $task->saveQuietly();
                            }
                            $task->delete();
                        }

                        continue;
                    }

                    if ($deferUncappedPerDay > 0 && $leadRecipients->isEmpty()) {
                        $bucketIndex = intdiv($deferredUncappedTasks, $deferUncappedPerDay);
                        $deferredUncappedTasks++;
                        $affectedLeads[$task->taskable_id] = true;

                        if (! $dryRun) {
                            $targetDue = $now->copy()->addWeekdays($bucketIndex + 1)->setTime(9, 0, 0);
                            $deferNote = "[Bulk-deferred: Capacity-paced connection queue to {$targetDue->format('Y-m-d')}]";
                            if (! str_contains((string) $task->description, '[Bulk-deferred:')) {
                                $task->description = trim(($task->description ?? '')."\n\n".$deferNote);
                            }
                            $task->start_at = $now->copy();
                            $task->due_at = $targetDue;
                            $task->saveQuietly();
                        }
                    }
                }
            }
        }

        $verb = $dryRun ? 'Would complete' : 'Completed';
        $message = "{$verb} {$completedTasks} open outreach task(s)";
        if ($cleanupStale) {
            $delVerb = $dryRun ? 'would soft-delete' : 'soft-deleted';
            $message .= " and {$delVerb} {$softDeletedStaleTasks} stale fallen_off/disqualified task(s)";
        }
        if ($archiveCappedConnections) {
            $archVerb = $dryRun ? 'would archive' : 'archived';
            $message .= " and {$archVerb} {$archivedCappedTasks} connection-capped campaign task(s)";
        }
        if ($deferUncappedPerDay > 0) {
            $defVerb = $dryRun ? 'would defer' : 'deferred';
            $message .= " and {$defVerb} {$deferredUncappedTasks} uncontacted connection task(s)";
        }
        $message .= ' across '.count($affectedLeads).' lead(s).';

        $this->info($message);

        return self::SUCCESS;
    }

    protected function isInitialOutreachTask(Task $task): bool
    {
        $taskName = strtolower(trim((string) ($task->name ?? '')));
        if ($taskName === '') {
            return false;
        }

        foreach ([
            'linkedin note:',
            'send a connection request',
            'connection request',
            'connection note',
            'connect with prospect',
        ] as $pattern) {
            if (str_contains($taskName, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
