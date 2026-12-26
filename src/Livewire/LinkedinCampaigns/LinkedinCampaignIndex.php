<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\Traits\GeneratesExtensionApiToken;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\OutreachCampaignPriorityService;

class LinkedinCampaignIndex extends Component
{
    use AuthorizesRequests;
    use GeneratesExtensionApiToken;
    use Toast;
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public ?string $status = '';

    #[Url]
    public ?string $platform = '';

    #[Url]
    public bool $onlyOverdue = false;

    #[Url]
    public array $sortBy = ['column' => 'created_at', 'direction' => 'desc'];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedPlatform(): void
    {
        $this->resetPage();
    }

    public function updatedOnlyOverdue(): void
    {
        $this->resetPage();
    }

    public function platforms(): array
    {
        return [
            ['id' => LinkedinCampaign::PLATFORM_LINKEDIN, 'name' => 'LinkedIn'],
            ['id' => LinkedinCampaign::PLATFORM_EMAIL, 'name' => 'Email'],
            ['id' => LinkedinCampaign::PLATFORM_SKOOL, 'name' => 'Skool'],
            ['id' => LinkedinCampaign::PLATFORM_X, 'name' => 'X'],
            ['id' => LinkedinCampaign::PLATFORM_INSTAGRAM, 'name' => 'Instagram'],
            ['id' => LinkedinCampaign::PLATFORM_FACEBOOK, 'name' => 'Facebook'],
            ['id' => LinkedinCampaign::PLATFORM_REDDIT, 'name' => 'Reddit'],
        ];
    }

    public function statuses(): array
    {
        return [
            ['id' => LinkedinCampaign::STATUS_DRAFT, 'name' => ucfirst(__('laravel-crm::lang.campaign_status_draft'))],
            ['id' => LinkedinCampaign::STATUS_ACTIVE, 'name' => ucfirst(__('laravel-crm::lang.active'))],
            ['id' => LinkedinCampaign::STATUS_PAUSED, 'name' => ucfirst(__('laravel-crm::lang.paused'))],
            ['id' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN, 'name' => ucfirst(__('laravel-crm::lang.linkedin_status_circuit_broken'))],
            ['id' => LinkedinCampaign::STATUS_COMPLETED, 'name' => ucfirst(__('laravel-crm::lang.completed'))],
        ];
    }

    public function headers(): array
    {
        return [
            ['key' => 'name', 'label' => ucfirst(__('laravel-crm::lang.name'))],
            ['key' => 'platform', 'label' => 'Platform'],
            ['key' => 'status', 'label' => ucfirst(__('laravel-crm::lang.status'))],
            ['key' => 'overdue_tasks_count', 'label' => 'Overdue Tasks'],
            ['key' => 'total_recipients', 'label' => ucfirst(__('laravel-crm::lang.enrolled'))],
            ['key' => 'connects_sent_count', 'label' => ucfirst(__('laravel-crm::lang.connects_sent'))],
            ['key' => 'accepted_count', 'label' => ucfirst(__('laravel-crm::lang.accepted'))],
            ['key' => 'dms_sent_count', 'label' => ucfirst(__('laravel-crm::lang.dms_sent'))],
            ['key' => 'replied_count', 'label' => ucfirst(__('laravel-crm::lang.replied'))],
        ];
    }

    protected function resolveOverdueSubquery(): QueryBuilder
    {
        return app(OutreachCampaignPriorityService::class)->campaignOverdueSubquery();
    }

    public function campaigns(?QueryBuilder $overdueSubquery = null): LengthAwarePaginator
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $campaignsTable = $prefix.'linkedin_campaigns';
        $overdueSubquery ??= $this->resolveOverdueSubquery();

        $sortColumn = (string) ($this->sortBy['column'] ?? 'created_at');
        $sortDirection = strtolower((string) ($this->sortBy['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $allowedTableColumns = [
            'name',
            'platform',
            'status',
            'priority',
            'total_recipients',
            'connects_sent_count',
            'accepted_count',
            'dms_sent_count',
            'replied_count',
            'created_at',
        ];

        $query = LinkedinCampaign::query()
            ->leftJoinSub($overdueSubquery, 'overdue_stats', function ($join) use ($campaignsTable) {
                $join->on('overdue_stats.linkedin_campaign_id', '=', $campaignsTable.'.id');
            })
            ->select($campaignsTable.'.*')
            ->selectRaw('COALESCE(overdue_stats.overdue_tasks_count, 0) AS overdue_tasks_count')
            ->selectRaw('COALESCE(overdue_stats.overdue_recipients_count, 0) AS overdue_recipients_count')
            ->selectRaw('COALESCE(overdue_stats.actionable_overdue_count, 0) AS actionable_overdue_count')
            ->selectRaw('overdue_stats.oldest_overdue_at AS oldest_overdue_at')
            ->when($this->search, fn (Builder $q) => $q->where(function (Builder $sub) use ($campaignsTable) {
                $sub->where($campaignsTable.'.name', 'like', "%{$this->search}%")
                    ->orWhere($campaignsTable.'.account_key', 'like', "%{$this->search}%");
            }))
            ->when($this->status, fn (Builder $q) => $q->where($campaignsTable.'.status', $this->status))
            ->when($this->platform, fn (Builder $q) => $q->where($campaignsTable.'.platform', $this->platform))
            ->when($this->onlyOverdue, fn (Builder $q) => $q->whereRaw('COALESCE(overdue_stats.overdue_tasks_count, 0) > 0'));

        if ($sortColumn === 'overdue_tasks_count') {
            $query->orderBy('overdue_tasks_count', $sortDirection)
                ->orderByDesc($campaignsTable.'.priority')
                ->orderByDesc($campaignsTable.'.created_at');
        } elseif (in_array($sortColumn, $allowedTableColumns, true)) {
            $query->orderBy($campaignsTable.'.'.$sortColumn, $sortDirection);
        } else {
            $query->orderByDesc($campaignsTable.'.created_at');
        }

        return $query->paginate(25);
    }

    /**
     * @return array{
     *     worker_online: bool,
     *     last_heartbeat_at: ?Carbon,
     *     connects_today: int,
     *     daily_connect_limit: int,
     *     dms_today: int,
     *     daily_dm_limit: int,
     *     due_tasks_count: int,
     *     circuit_broken: bool,
     *     circuit_broken_reason: ?string,
     *     circuit_broken_at: ?Carbon,
     *     circuit_broken_count: int
     * }
     */
    public function telemetry(): array
    {
        $now = now();
        $activeCampaigns = LinkedinCampaign::query()
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->get();

        $timezone = $activeCampaigns->first()?->timezone
            ?: config('laravel-crm.timezone', 'Africa/Johannesburg')
            ?: 'Africa/Johannesburg';

        $startOfDayUtc = Carbon::now($timezone)->startOfDay()->utc();

        $connectsToday = LinkedinOutreachEvent::query()
            ->where('action', LinkedinOutreachEvent::ACTION_CONNECT_SENT)
            ->where('occurred_at', '>=', $startOfDayUtc)
            ->count();

        $dmsToday = LinkedinOutreachEvent::query()
            ->where('action', LinkedinOutreachEvent::ACTION_DM_SENT)
            ->where('occurred_at', '>=', $startOfDayUtc)
            ->count();

        $dailyConnectLimit = $activeCampaigns->isNotEmpty()
            ? (int) $activeCampaigns->max('daily_connect_limit')
            : 15;

        $dailyDmLimit = $activeCampaigns->isNotEmpty()
            ? (int) $activeCampaigns->max('daily_dm_limit')
            : 30;

        $latestHeartbeatRaw = LinkedinCampaign::query()
            ->whereNotNull('last_worker_heartbeat_at')
            ->max('last_worker_heartbeat_at');

        $lastHeartbeat = $latestHeartbeatRaw ? Carbon::parse($latestHeartbeatRaw) : null;
        $workerOnline = $lastHeartbeat !== null && $lastHeartbeat->gt($now->copy()->subMinutes(5));

        $dueTasksCount = $activeCampaigns->isEmpty()
            ? 0
            : LinkedinCampaignRecipient::query()
                ->whereIn('linkedin_campaign_id', $activeCampaigns->pluck('id'))
                ->dueForAction($now)
                ->count();

        $circuitBrokenCampaigns = LinkedinCampaign::query()
            ->where('status', LinkedinCampaign::STATUS_CIRCUIT_BROKEN)
            ->orderByDesc('circuit_broken_at')
            ->get();

        $latestTripped = $circuitBrokenCampaigns->first();

        return [
            'worker_online' => $workerOnline,
            'last_heartbeat_at' => $lastHeartbeat,
            'connects_today' => $connectsToday,
            'daily_connect_limit' => $dailyConnectLimit,
            'dms_today' => $dmsToday,
            'daily_dm_limit' => $dailyDmLimit,
            'due_tasks_count' => $dueTasksCount,
            'circuit_broken' => $circuitBrokenCampaigns->isNotEmpty(),
            'circuit_broken_reason' => $latestTripped?->circuit_broken_reason,
            'circuit_broken_at' => $latestTripped?->circuit_broken_at,
            'circuit_broken_count' => $circuitBrokenCampaigns->count(),
        ];
    }

    public function toggleStatus(int $id): void
    {
        $campaign = LinkedinCampaign::find($id);

        if (! $campaign) {
            return;
        }

        $this->authorize('update', $campaign);

        if ($campaign->isCircuitBroken()) {
            $this->warning('Reset the circuit breaker before activating this campaign.');

            return;
        }

        $newStatus = $campaign->isActive()
            ? LinkedinCampaign::STATUS_PAUSED
            : LinkedinCampaign::STATUS_ACTIVE;

        $campaign->update(['status' => $newStatus]);

        $this->success(
            $newStatus === LinkedinCampaign::STATUS_ACTIVE
                ? "Campaign \"{$campaign->name}\" activated."
                : "Campaign \"{$campaign->name}\" paused."
        );
    }

    public function resetCircuitBreaker(bool $resume = true): void
    {
        $trippedCampaigns = LinkedinCampaign::query()
            ->where('status', LinkedinCampaign::STATUS_CIRCUIT_BROKEN)
            ->get();

        if ($trippedCampaigns->isEmpty()) {
            return;
        }

        $outreachService = app(LinkedinOutreachService::class);
        foreach ($trippedCampaigns as $campaign) {
            $this->authorize('update', $campaign);

            $outreachService->resetCampaignCircuitBreaker($campaign, $resume);
        }

        $count = $trippedCampaigns->count();
        $actionLabel = $resume ? 'reset and resumed' : 'reset (kept paused)';
        $this->success("Circuit breaker cleared — {$count} campaign(s) {$actionLabel}.");
    }

    public function pushUpByOverdueTasks(): void
    {
        $campaigns = LinkedinCampaign::query()
            ->when($this->platform, fn (Builder $q) => $q->where('platform', $this->platform))
            ->where('status', '!=', LinkedinCampaign::STATUS_COMPLETED)
            ->get();

        foreach ($campaigns as $campaign) {
            $this->authorize('update', $campaign);
        }

        $result = app(OutreachCampaignPriorityService::class)
            ->pushUpByOverdueTasks(null, $this->platform ?: null);

        $this->sortBy = ['column' => 'overdue_tasks_count', 'direction' => 'desc'];
        $this->resetPage();

        if ($result['prioritized_campaigns'] === 0) {
            $this->info('No overdue CRM tasks or due queue recipients are currently linked to active or paused outreach campaigns.');

            return;
        }

        if ($result['total_overdue_tasks_covered'] > 0) {
            $this->success(
                "Pushed up {$result['prioritized_campaigns']} campaign(s) covering ".number_format($result['total_overdue_tasks_covered']).' overdue task(s).'
            );

            return;
        }

        $this->success(
            "Pushed up {$result['prioritized_campaigns']} campaign(s) covering ".number_format($result['total_due_recipients_covered']).' due recipient(s) in queue.'
        );
    }

    public function boostCampaign(int $id): void
    {
        $campaign = LinkedinCampaign::find($id);

        if (! $campaign) {
            return;
        }

        $this->authorize('update', $campaign);

        $newPriority = app(OutreachCampaignPriorityService::class)->boostCampaign($campaign);

        $this->success("Pushed \"{$campaign->name}\" to top of outreach queue (Priority {$newPriority}).");
    }

    public function resetPriority(int $id): void
    {
        $campaign = LinkedinCampaign::find($id);

        if (! $campaign) {
            return;
        }

        $this->authorize('update', $campaign);

        app(OutreachCampaignPriorityService::class)->resetCampaignPriority($campaign);

        $this->info("Cleared queue priority for \"{$campaign->name}\".");
    }

    public function delete(int $id): void
    {
        if ($campaign = LinkedinCampaign::find($id)) {
            $this->authorize('delete', $campaign);
            $campaign->delete();
            $this->success(ucfirst(__('laravel-crm::lang.linkedin_campaign')).' '.__('laravel-crm::lang.deleted'));
        }
    }

    public function render()
    {
        $priorityService = app(OutreachCampaignPriorityService::class);

        return view('laravel-crm::livewire.linkedin-campaigns.linkedin-campaign-index', [
            'headers' => $this->headers(),
            'campaigns' => $this->campaigns($priorityService->campaignOverdueSubquery()),
            'statuses' => $this->statuses(),
            'platforms' => $this->platforms(),
            'telemetry' => $this->telemetry(),
            'nextUp' => $priorityService->nextUpCampaigns(5, $this->platform ?: null),
            'overdueSummary' => $priorityService->overdueBacklogSummary(),
        ]);
    }
}
