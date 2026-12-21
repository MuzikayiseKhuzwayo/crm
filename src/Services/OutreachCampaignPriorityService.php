<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;

class OutreachCampaignPriorityService
{
    public function resolveTeamId(?int $teamId = null): ?int
    {
        if ($teamId !== null) {
            return $teamId;
        }

        if (config('laravel-crm.teams') && auth()->hasUser() && auth()->user()?->currentTeam) {
            return (int) auth()->user()->currentTeam->id;
        }

        return null;
    }

    /**
     * Subquery returning one row per campaign with overdue CRM task metrics.
     * Columns: linkedin_campaign_id, overdue_tasks_count, overdue_recipients_count,
     *          actionable_overdue_count, due_now_overdue_count, oldest_overdue_at
     */
    public function campaignOverdueSubquery(?int $teamId = null, ?CarbonInterface $now = null): QueryBuilder
    {
        $at = ($now ? Carbon::instance($now) : now())->toDateTimeString();
        $resolvedTeamId = $this->resolveTeamId($teamId);
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tasksTable = $prefix.'tasks';
        $leadsTable = $prefix.'leads';
        $recipientsTable = $prefix.'linkedin_campaign_recipients';

        $leadMatches = $this->buildRecipientTaskMatchBranch(
            $tasksTable,
            $leadsTable,
            $recipientsTable,
            Lead::class,
            'lead_id',
            $resolvedTeamId,
            $at
        );

        $personMatches = $this->buildRecipientTaskMatchBranch(
            $tasksTable,
            $leadsTable,
            $recipientsTable,
            Person::class,
            'person_id',
            $resolvedTeamId,
            $at
        );

        return DB::query()
            ->fromSub($leadMatches->union($personMatches), 'overdue_matches')
            ->selectRaw('
                linkedin_campaign_id,
                COUNT(DISTINCT task_id) AS overdue_tasks_count,
                COUNT(DISTINCT recipient_id) AS overdue_recipients_count,
                COUNT(DISTINCT CASE WHEN is_actionable = 1 THEN recipient_id END) AS actionable_overdue_count,
                COUNT(DISTINCT CASE WHEN is_due_now = 1 THEN recipient_id END) AS due_now_overdue_count,
                MIN(task_due_at) AS oldest_overdue_at
            ')
            ->groupBy('linkedin_campaign_id');
    }

    /**
     * Return per-campaign overdue metrics keyed by linkedin_campaign_id.
     *
     * @return array<int, array{
     *     overdue_tasks_count: int,
     *     overdue_recipients_count: int,
     *     actionable_overdue_count: int,
     *     due_now_overdue_count: int,
     *     oldest_overdue_at: ?Carbon
     * }>
     */
    public function campaignOverdueMetrics(?int $teamId = null, ?CarbonInterface $now = null): array
    {
        $rows = $this->campaignOverdueSubquery($teamId, $now)->get();
        $metrics = [];

        foreach ($rows as $row) {
            $metrics[(int) $row->linkedin_campaign_id] = [
                'overdue_tasks_count' => (int) $row->overdue_tasks_count,
                'overdue_recipients_count' => (int) $row->overdue_recipients_count,
                'actionable_overdue_count' => (int) $row->actionable_overdue_count,
                'due_now_overdue_count' => (int) $row->due_now_overdue_count,
                'oldest_overdue_at' => $row->oldest_overdue_at ? Carbon::parse((string) $row->oldest_overdue_at) : null,
            ];
        }

        return $metrics;
    }

    /**
     * High-level overdue backlog summary across the workspace.
     *
     * @return array{
     *     total_overdue_tasks: int,
     *     enrolled_overdue_tasks: int,
     *     unenrolled_overdue_tasks: int,
     *     campaigns_with_overdue: int
     * }
     */
    public function overdueBacklogSummary(?int $teamId = null, ?CarbonInterface $now = null): array
    {
        $at = ($now ? Carbon::instance($now) : now())->toDateTimeString();
        $resolvedTeamId = $this->resolveTeamId($teamId);
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tasksTable = $prefix.'tasks';
        $leadsTable = $prefix.'leads';
        $recipientsTable = $prefix.'linkedin_campaign_recipients';
        $campaignsTable = $prefix.'linkedin_campaigns';

        $totalOverdue = (int) DB::table($tasksTable.' as t')
            ->leftJoin($leadsTable.' as tl', function ($join) {
                $join->on('tl.id', '=', 't.taskable_id')
                    ->where('t.taskable_type', '=', Lead::class)
                    ->whereNull('tl.deleted_at');
            })
            ->whereNull('t.deleted_at')
            ->whereNull('t.completed_at')
            ->whereNotNull('t.due_at')
            ->where('t.due_at', '<', $at)
            ->when($resolvedTeamId !== null, fn (QueryBuilder $q) => $q->where('t.team_id', $resolvedTeamId))
            ->where(function (QueryBuilder $q) {
                $q->whereNull('tl.id')
                    ->orWhereNull('tl.relay_status')
                    ->orWhere('tl.relay_status', '!=', 'standby');
            })
            ->count();

        $leadMatches = $this->buildRecipientTaskMatchBranch(
            $tasksTable,
            $leadsTable,
            $recipientsTable,
            Lead::class,
            'lead_id',
            $resolvedTeamId,
            $at,
            $campaignsTable
        );

        $personMatches = $this->buildRecipientTaskMatchBranch(
            $tasksTable,
            $leadsTable,
            $recipientsTable,
            Person::class,
            'person_id',
            $resolvedTeamId,
            $at,
            $campaignsTable
        );

        $enrolledRow = DB::query()
            ->fromSub($leadMatches->union($personMatches), 'enrolled_overdue')
            ->selectRaw('COUNT(DISTINCT task_id) AS enrolled_tasks, COUNT(DISTINCT linkedin_campaign_id) AS campaign_count')
            ->first();

        $enrolledOverdue = (int) ($enrolledRow->enrolled_tasks ?? 0);
        $campaignsWithOverdue = (int) ($enrolledRow->campaign_count ?? 0);

        return [
            'total_overdue_tasks' => $totalOverdue,
            'enrolled_overdue_tasks' => $enrolledOverdue,
            'unenrolled_overdue_tasks' => max(0, $totalOverdue - $enrolledOverdue),
            'campaigns_with_overdue' => $campaignsWithOverdue,
        ];
    }

    /**
     * Subquery returning one row per campaign with due-now recipient queue metrics.
     * Columns: linkedin_campaign_id, due_now_total_count, due_now_warm_count
     */
    public function campaignDueQueueSubquery(?int $teamId = null, ?CarbonInterface $now = null): QueryBuilder
    {
        $at = ($now ? Carbon::instance($now) : now())->toDateTimeString();
        $resolvedTeamId = $this->resolveTeamId($teamId);
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $warmStatuses = [
            LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            LinkedinCampaignRecipient::STATUS_CONNECTED,
        ];
        $warmList = implode("','", $warmStatuses);

        return DB::table($prefix.'linkedin_campaign_recipients')
            ->selectRaw("
                linkedin_campaign_id,
                COUNT(*) AS due_now_total_count,
                SUM(CASE WHEN status IN ('{$warmList}') THEN 1 ELSE 0 END) AS due_now_warm_count
            ")
            ->whereIn('status', LinkedinCampaignRecipient::ACTIONABLE_STATUSES)
            ->whereNull('replied_at')
            ->whereNull('completed_at')
            ->where(function (QueryBuilder $q) use ($at) {
                $q->whereNull('next_action_at')
                    ->orWhere('next_action_at', '<=', $at);
            })
            ->where(function (QueryBuilder $q) use ($at) {
                $q->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<=', $at);
            })
            ->when($resolvedTeamId !== null, fn (QueryBuilder $q) => $q->where('team_id', $resolvedTeamId))
            ->groupBy('linkedin_campaign_id');
    }

    /**
     * Ranked list of campaigns that should be tackled next based on overdue VIP tasks,
     * manual priority, and queue-native due recipients (warm follow-ups ahead of cold queued).
     *
     * @return Collection<int, array{
     *     rank: int,
     *     campaign: LinkedinCampaign,
     *     overdue_tasks_count: int,
     *     overdue_recipients_count: int,
     *     actionable_overdue_count: int,
     *     due_now_overdue_count: int,
     *     due_now_total_count: int,
     *     due_now_warm_count: int,
     *     oldest_overdue_at: ?Carbon,
     *     recommended_action: string,
     *     urgency: string
     * }>
     */
    public function nextUpCampaigns(int $limit = 5, ?string $platform = null, ?int $teamId = null, ?CarbonInterface $now = null): Collection
    {
        $at = $now ? Carbon::instance($now) : now();
        $resolvedTeamId = $this->resolveTeamId($teamId);
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $campaignsTable = $prefix.'linkedin_campaigns';

        $overdueSubquery = $this->campaignOverdueSubquery($resolvedTeamId, $at);
        $dueTotalSubquery = $this->campaignDueQueueSubquery($resolvedTeamId, $at);

        $campaigns = LinkedinCampaign::query()
            ->leftJoinSub($overdueSubquery, 'overdue_stats', function ($join) use ($campaignsTable) {
                $join->on('overdue_stats.linkedin_campaign_id', '=', $campaignsTable.'.id');
            })
            ->leftJoinSub($dueTotalSubquery, 'due_stats', function ($join) use ($campaignsTable) {
                $join->on('due_stats.linkedin_campaign_id', '=', $campaignsTable.'.id');
            })
            ->select($campaignsTable.'.*')
            ->selectRaw('COALESCE(overdue_stats.overdue_tasks_count, 0) AS overdue_tasks_count')
            ->selectRaw('COALESCE(overdue_stats.overdue_recipients_count, 0) AS overdue_recipients_count')
            ->selectRaw('COALESCE(overdue_stats.actionable_overdue_count, 0) AS actionable_overdue_count')
            ->selectRaw('COALESCE(overdue_stats.due_now_overdue_count, 0) AS due_now_overdue_count')
            ->selectRaw('COALESCE(due_stats.due_now_total_count, 0) AS due_now_total_count')
            ->selectRaw('COALESCE(due_stats.due_now_warm_count, 0) AS due_now_warm_count')
            ->selectRaw('overdue_stats.oldest_overdue_at AS oldest_overdue_at')
            ->where($campaignsTable.'.status', '!=', LinkedinCampaign::STATUS_COMPLETED)
            ->when($platform, fn ($q) => $q->where($campaignsTable.'.platform', $platform))
            ->where(function ($q) use ($campaignsTable) {
                $q->whereRaw('COALESCE(overdue_stats.overdue_tasks_count, 0) > 0')
                    ->orWhere($campaignsTable.'.priority', '>', 0)
                    ->orWhereRaw('COALESCE(due_stats.due_now_total_count, 0) > 0');
            })
            ->orderByDesc('overdue_tasks_count')
            ->orderByDesc('actionable_overdue_count')
            ->orderByRaw('CASE WHEN overdue_stats.oldest_overdue_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('overdue_stats.oldest_overdue_at', 'asc')
            ->orderByDesc($campaignsTable.'.priority')
            ->orderByDesc('due_now_warm_count')
            ->orderByDesc('due_now_total_count')
            ->limit($limit)
            ->get();

        return $campaigns->values()->map(function (LinkedinCampaign $campaign, int $index) use ($at): array {
            $overdueTasks = (int) ($campaign->overdue_tasks_count ?? 0);
            $actionableOverdue = (int) ($campaign->actionable_overdue_count ?? 0);
            $dueNowTotal = (int) ($campaign->due_now_total_count ?? 0);
            $dueNowWarm = (int) ($campaign->due_now_warm_count ?? 0);
            $oldestAt = $campaign->oldest_overdue_at ? Carbon::parse((string) $campaign->oldest_overdue_at) : null;

            $recommendedAction = match (true) {
                $campaign->isCircuitBroken() => 'reset_circuit_breaker',
                ! $campaign->isActive() => 'activate',
                ($overdueTasks > 0 && (int) $campaign->priority < $overdueTasks) || (int) $campaign->priority === 0 => 'boost',
                default => 'running',
            };

            $oldestDays = $oldestAt ? $oldestAt->diffInDays($at) : 0;
            $urgency = match (true) {
                $overdueTasks >= 25 || $oldestDays >= 14 || $dueNowWarm >= 25 => 'critical',
                $overdueTasks >= 5 || $oldestDays >= 3 || $dueNowWarm >= 5 => 'high',
                default => 'queued',
            };

            return [
                'rank' => $index + 1,
                'campaign' => $campaign,
                'overdue_tasks_count' => $overdueTasks,
                'overdue_recipients_count' => (int) ($campaign->overdue_recipients_count ?? 0),
                'actionable_overdue_count' => $actionableOverdue,
                'due_now_overdue_count' => (int) ($campaign->due_now_overdue_count ?? 0),
                'due_now_total_count' => $dueNowTotal,
                'due_now_warm_count' => $dueNowWarm,
                'oldest_overdue_at' => $oldestAt,
                'recommended_action' => $recommendedAction,
                'urgency' => $urgency,
            ];
        });
    }

    /**
     * Push campaigns up in execution priority using overdue CRM tasks when present,
     * falling back to queue-native due-now recipients (weighted 5x for warm in_sequence/connected)
     * so campaigns with active queues are never zeroed out.
     *
     * @return array{updated_campaigns: int, prioritized_campaigns: int, total_overdue_tasks_covered: int, total_due_recipients_covered: int}
     */
    public function pushUpByOverdueTasks(?int $teamId = null, ?string $platform = null, ?CarbonInterface $now = null): array
    {
        $resolvedTeamId = $this->resolveTeamId($teamId);
        $metrics = $this->campaignOverdueMetrics($resolvedTeamId, $now);
        $dueRows = $this->campaignDueQueueSubquery($resolvedTeamId, $now)->get()->keyBy('linkedin_campaign_id');

        $campaigns = LinkedinCampaign::query()
            ->when($platform, fn ($q) => $q->where('platform', $platform))
            ->where('status', '!=', LinkedinCampaign::STATUS_COMPLETED)
            ->get();

        $updated = 0;
        $prioritized = 0;
        $totalOverdueCovered = 0;
        $totalDueCovered = 0;

        foreach ($campaigns as $campaign) {
            $overdueCount = (int) ($metrics[$campaign->id]['overdue_tasks_count'] ?? 0);
            $dueRow = $dueRows->get($campaign->id);
            $dueTotal = (int) ($dueRow->due_now_total_count ?? 0);
            $dueWarm = (int) ($dueRow->due_now_warm_count ?? 0);

            $targetPriority = $overdueCount > 0
                ? $overdueCount
                : ($dueTotal > 0 ? ($dueWarm * 5) + $dueTotal : 0);

            if ($targetPriority > 0) {
                $prioritized++;
                $totalOverdueCovered += $overdueCount;
                $totalDueCovered += $dueTotal;
            }

            if ((int) $campaign->priority !== $targetPriority) {
                $campaign->update(['priority' => $targetPriority]);
                $updated++;
            }
        }

        return [
            'updated_campaigns' => $updated,
            'prioritized_campaigns' => $prioritized,
            'total_overdue_tasks_covered' => $totalOverdueCovered,
            'total_due_recipients_covered' => $totalDueCovered,
        ];
    }

    /**
     * Manually push a single campaign to the top of the execution queue.
     */
    public function boostCampaign(LinkedinCampaign $campaign): int
    {
        $maxPriority = (int) LinkedinCampaign::query()
            ->where('id', '!=', $campaign->id)
            ->max('priority');

        $metrics = $this->campaignOverdueMetrics($campaign->team_id);
        $overdueCount = (int) ($metrics[$campaign->id]['overdue_tasks_count'] ?? 0);
        $newPriority = max($maxPriority + 1, $overdueCount, (int) $campaign->priority + 1);

        $campaign->update(['priority' => $newPriority]);

        return $newPriority;
    }

    public function resetCampaignPriority(LinkedinCampaign $campaign): void
    {
        $campaign->update(['priority' => 0]);
    }

    /**
     * Subquery returning overdue CRM tasks per recipient (earliest due_at per recipient_id)
     * for use by worker/email dispatchers so overdue leads are claimed first.
     */
    public function recipientOverdueSubquery(?int $teamId = null, ?CarbonInterface $now = null): QueryBuilder
    {
        $at = ($now ? Carbon::instance($now) : now())->toDateTimeString();
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tasksTable = $prefix.'tasks';
        $leadsTable = $prefix.'leads';
        $recipientsTable = $prefix.'linkedin_campaign_recipients';

        $leadMatches = $this->buildRecipientTaskMatchBranch(
            $tasksTable,
            $leadsTable,
            $recipientsTable,
            Lead::class,
            'lead_id',
            $teamId,
            $at
        );

        $personMatches = $this->buildRecipientTaskMatchBranch(
            $tasksTable,
            $leadsTable,
            $recipientsTable,
            Person::class,
            'person_id',
            $teamId,
            $at
        );

        return DB::query()
            ->fromSub($leadMatches->union($personMatches), 'recipient_overdue_matches')
            ->selectRaw('recipient_id, COUNT(DISTINCT task_id) AS overdue_task_count, MIN(task_due_at) AS earliest_overdue_due_at')
            ->groupBy('recipient_id');
    }

    protected function buildRecipientTaskMatchBranch(
        string $tasksTable,
        string $leadsTable,
        string $recipientsTable,
        string $morphClass,
        string $recipientForeignKey,
        ?int $teamId,
        string $at,
        ?string $excludeCompletedCampaignsTable = null
    ): QueryBuilder {
        $actionableList = implode("','", LinkedinCampaignRecipient::ACTIONABLE_STATUSES);

        $query = DB::table($recipientsTable.' as r')
            ->join($tasksTable.' as t', function ($join) use ($morphClass, $recipientForeignKey) {
                $join->on('t.taskable_id', '=', 'r.'.$recipientForeignKey)
                    ->where('t.taskable_type', '=', $morphClass);
            })
            ->leftJoin($leadsTable.' as tl', function ($join) {
                $join->on('tl.id', '=', 't.taskable_id')
                    ->where('t.taskable_type', '=', Lead::class)
                    ->whereNull('tl.deleted_at');
            });

        if ($excludeCompletedCampaignsTable !== null) {
            $query->join($excludeCompletedCampaignsTable.' as c', function ($join) {
                $join->on('c.id', '=', 'r.linkedin_campaign_id')
                    ->whereNull('c.deleted_at')
                    ->where('c.status', '!=', LinkedinCampaign::STATUS_COMPLETED);
            });
        }

        return $query
            ->whereNotNull('r.'.$recipientForeignKey)
            ->whereIn('r.status', LinkedinCampaignRecipient::ACTIVE_STATUSES)
            ->whereNull('r.replied_at')
            ->whereNull('r.completed_at')
            ->whereNull('t.deleted_at')
            ->whereNull('t.completed_at')
            ->whereNotNull('t.due_at')
            ->where('t.due_at', '<', $at)
            ->when($teamId !== null, function (QueryBuilder $q) use ($teamId) {
                $q->where('r.team_id', $teamId)
                    ->where('t.team_id', $teamId);
            })
            ->where(function (QueryBuilder $q) {
                $q->whereNull('tl.id')
                    ->orWhereNull('tl.relay_status')
                    ->orWhere('tl.relay_status', '!=', 'standby');
            })
            ->selectRaw(
                "r.linkedin_campaign_id,
                 r.id AS recipient_id,
                 t.id AS task_id,
                 t.due_at AS task_due_at,
                 CASE WHEN r.status IN ('{$actionableList}') THEN 1 ELSE 0 END AS is_actionable,
                 CASE WHEN r.status IN ('{$actionableList}')
                      AND (r.next_action_at IS NULL OR r.next_action_at <= ?)
                      AND (r.lease_expires_at IS NULL OR r.lease_expires_at <= ?)
                 THEN 1 ELSE 0 END AS is_due_now",
                [$at, $at]
            );
    }
}
