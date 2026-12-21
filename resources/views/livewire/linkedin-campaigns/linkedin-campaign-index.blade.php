<div class="crm-content">
    <x-mary-header title="{{ ucfirst(__('laravel-crm::lang.linkedin_outreach')) }}" subtitle="Control Center & Campaigns" progress-indicator>
        <x-slot:middle class="justify-end!">
            <x-mary-input placeholder="{{ ucfirst(__('laravel-crm::lang.linkedin_campaigns')) }}..." wire:model.live.debounce="search" icon="o-magnifying-glass" clearable />
        </x-slot:middle>
        <x-slot:actions>
            <x-mary-select wire:model.live="platform" :options="$platforms" placeholder="All Platforms" placeholder-value="" />
            <x-mary-select wire:model.live="status" :options="$statuses" placeholder="{{ ucfirst(__('laravel-crm::lang.status')) }}" placeholder-value="" />
            <x-mary-button label="Channel Health" link="{{ route('laravel-crm.channels.index') }}" icon="o-shield-check" class="btn-outline" responsive />
            <x-mary-button label="Analytics" link="{{ route('laravel-crm.outreach-analytics.index') }}" icon="o-chart-bar" class="btn-outline" responsive />
            <x-mary-button label="Connect Extension" wire:click="$set('showTokenModal', true)" icon="o-key" class="btn-outline" responsive />
            <x-mary-button label="Scheduled Posts" link="{{ route('laravel-crm.outreach-posts.index') }}" icon="o-calendar-days" class="btn-outline" responsive />
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.templates')) }}" link="{{ route('laravel-crm.linkedin-templates.index') }}" icon="o-document-text" class="btn-outline" responsive />
            @can('create', \VentureDrake\LaravelCrm\Models\LinkedinCampaign::class)
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.create')) }}" link="{{ route('laravel-crm.linkedin-campaigns.create') }}" icon="o-plus" class="btn-primary text-white" responsive />
            @endcan
        </x-slot:actions>
    </x-mary-header>

    {{-- Top Telemetry Bar --}}
    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-5">
        <div class="stats shadow bg-base-100 border border-base-200">
            <div class="stat">
                <div class="stat-title flex items-center justify-between">
                    <span>Local Worker Status</span>
                    @if($telemetry['worker_online'])
                        <span class="badge badge-success badge-sm text-white">Online</span>
                    @else
                        <span class="badge badge-neutral badge-sm text-white">Offline</span>
                    @endif
                </div>
                <div class="stat-value text-xl mt-1">
                    {{ $telemetry['worker_online'] ? 'Connected' : 'Disconnected' }}
                </div>
                <div class="stat-desc">
                    @if($telemetry['last_heartbeat_at'])
                        Last heartbeat {{ $telemetry['last_heartbeat_at']->diffForHumans() }}
                    @else
                        No heartbeat received yet
                    @endif
                </div>
            </div>
        </div>

        <x-mary-stat
            title="Today's Connects"
            value="{{ $telemetry['connects_today'] }} / {{ $telemetry['daily_connect_limit'] }}"
            description="Daily safety cap"
            icon="o-user-plus"
            class="border border-base-200"
        />

        <x-mary-stat
            title="Today's DMs"
            value="{{ $telemetry['dms_today'] }} / {{ $telemetry['daily_dm_limit'] }}"
            description="Daily messaging cap"
            icon="o-chat-bubble-left-right"
            class="border border-base-200"
        />

        <x-mary-stat
            title="Due Tasks"
            value="{{ $telemetry['due_tasks_count'] }}"
            description="Ready for extension lease"
            icon="o-queue-list"
            class="border border-base-200"
        />
    </div>

    {{-- Circuit Breaker Alert Banner --}}
    @if($telemetry['circuit_broken'])
        <div role="alert" class="alert alert-error mb-5 shadow">
            <x-mary-icon name="o-shield-exclamation" class="w-6 h-6 shrink-0" />
            <div class="flex-1">
                <h3 class="font-bold">Circuit Breaker Tripped ({{ $telemetry['circuit_broken_count'] }} {{ \Illuminate\Support\Str::plural('campaign', $telemetry['circuit_broken_count']) }})</h3>
                <div class="text-xs">
                    Reason: <span class="font-mono font-semibold">{{ $telemetry['circuit_broken_reason'] ?? 'unknown' }}</span>
                    @if($telemetry['circuit_broken_at'])
                        · Tripped {{ $telemetry['circuit_broken_at']->diffForHumans() }}
                    @endif
                    — All active LinkedIn outreach has been automatically halted to protect your account.
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <x-mary-button
                    label="Reset (Keep Paused)"
                    wire:click="resetCircuitBreaker(false)"
                    class="btn-sm btn-ghost border border-current"
                    spinner="resetCircuitBreaker"
                />
                <x-mary-button
                    label="Reset & Resume"
                    wire:click="resetCircuitBreaker(true)"
                    icon="o-play"
                    class="btn-sm btn-neutral text-white"
                    spinner="resetCircuitBreaker"
                />
            </div>
        </div>
    @endif

    {{-- Live Outreach Conversion & Booking Analytics Strip --}}
    <livewire:crm-outreach-analytics :compact="true" />

    {{-- Tackle Next — Overdue Task Priority Queue --}}
    <section
        data-slot="tackle-next-queue"
        aria-labelledby="tackle-next-heading"
        class="mb-5 rounded-box border border-base-300 bg-base-100"
    >
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-base-200 px-4 py-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 id="tackle-next-heading" class="text-base font-semibold text-base-content">
                        Tackle Next
                    </h2>
                    @if($overdueSummary['total_overdue_tasks'] > 0)
                        <span class="badge badge-error badge-sm text-white tabular-nums font-medium">
                            {{ number_format($overdueSummary['total_overdue_tasks']) }} overdue {{ \Illuminate\Support\Str::plural('task', $overdueSummary['total_overdue_tasks']) }}
                        </span>
                    @else
                        <span class="badge badge-success badge-sm text-white font-medium">
                            Backlog clear
                        </span>
                    @endif
                    <span class="text-xs text-base-content/70 tabular-nums">
                        {{ number_format($overdueSummary['enrolled_overdue_tasks']) }} in {{ $overdueSummary['campaigns_with_overdue'] }} {{ \Illuminate\Support\Str::plural('campaign', $overdueSummary['campaigns_with_overdue']) }}
                    </span>
                    @if($overdueSummary['unenrolled_overdue_tasks'] > 0)
                        <a
                            href="{{ route('laravel-crm.tasks.index', ['status' => 'overdue']) }}"
                            class="text-xs link link-hover text-base-content/70 tabular-nums"
                        >
                            · {{ number_format($overdueSummary['unenrolled_overdue_tasks']) }} not yet in a campaign
                        </a>
                    @endif
                </div>
                <p class="mt-0.5 text-xs text-base-content/65">
                    Campaigns ranked by overdue CRM tasks. Pushing up moves overdue campaigns and leads to the front of the outreach worker and email dispatch queues.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2" data-slot="tackle-next-controls">
                <button
                    type="button"
                    wire:click="$toggle('onlyOverdue')"
                    aria-pressed="{{ $onlyOverdue ? 'true' : 'false' }}"
                    class="btn btn-sm {{ $onlyOverdue ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                >
                    Overdue Only
                </button>
                <x-mary-button
                    label="Push Up by Overdue Tasks"
                    wire:click="pushUpByOverdueTasks"
                    icon="o-arrow-trending-up"
                    class="btn-sm btn-primary text-white"
                    spinner="pushUpByOverdueTasks"
                />
            </div>
        </div>

        @if($nextUp->isEmpty())
            <div class="flex min-h-[3.5rem] items-center justify-between px-4 py-3 text-sm text-base-content/70">
                <span>No overdue CRM tasks are currently linked to active, paused, or draft campaigns.</span>
                @if($overdueSummary['unenrolled_overdue_tasks'] > 0)
                    <a href="{{ route('laravel-crm.tasks.index', ['status' => 'overdue']) }}" class="btn btn-xs btn-outline">
                        Review Overdue Tasks
                    </a>
                @endif
            </div>
        @else
            <ol class="divide-y divide-base-200" aria-label="Campaigns to tackle next">
                @foreach($nextUp as $item)
                    @php
                        $nextCampaign = $item['campaign'];
                        $nextPlatformBadge = match ($nextCampaign->effectivePlatform()) {
                            'skool' => 'badge-secondary text-white',
                            'x' => 'badge-neutral text-white',
                            'instagram' => 'badge-accent text-white',
                            'facebook' => 'badge-info text-white',
                            'email' => 'badge-warning text-warning-content',
                            default => 'badge-primary text-white',
                        };
                        $nextStatusBadge = match ($nextCampaign->status) {
                            \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_ACTIVE => 'badge-success text-white',
                            \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_PAUSED => 'badge-warning text-warning-content',
                            \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_CIRCUIT_BROKEN => 'badge-error text-white',
                            default => 'badge-neutral text-white',
                        };
                    @endphp
                    <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-md border border-base-300 bg-base-200 text-xs font-semibold tabular-nums text-base-content">
                                #{{ $item['rank'] }}
                            </span>
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <a href="{{ route('laravel-crm.linkedin-campaigns.show', $nextCampaign) }}" class="truncate font-medium link link-hover text-base-content">
                                        {{ $nextCampaign->name }}
                                    </a>
                                    <x-mary-badge :value="strtoupper($nextCampaign->effectivePlatform())" :class="'badge-xs '.$nextPlatformBadge" />
                                    <x-mary-badge :value="ucfirst(str_replace('_', ' ', $nextCampaign->status))" :class="'badge-xs '.$nextStatusBadge" />
                                    @if((int) $nextCampaign->priority > 0)
                                        <span class="badge badge-xs badge-outline border-primary text-primary tabular-nums font-medium">
                                            Priority {{ $nextCampaign->priority }}
                                        </span>
                                    @endif
                                </div>
                                <div class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-base-content/70 tabular-nums">
                                    @if($item['overdue_tasks_count'] > 0)
                                        <span class="font-semibold text-error">
                                            {{ number_format($item['overdue_tasks_count']) }} overdue {{ \Illuminate\Support\Str::plural('task', $item['overdue_tasks_count']) }}
                                        </span>
                                        <span>
                                            {{ number_format($item['actionable_overdue_count']) }} actionable {{ \Illuminate\Support\Str::plural('lead', $item['actionable_overdue_count']) }}
                                        </span>
                                        <span>
                                            {{ number_format($item['due_now_overdue_count']) }} ready now
                                        </span>
                                        @if($item['oldest_overdue_at'])
                                            <span>
                                                Oldest due {{ $item['oldest_overdue_at']->diffForHumans() }}
                                            </span>
                                        @endif
                                    @else
                                        <span class="font-semibold text-base-content">
                                            {{ number_format($item['due_now_total_count']) }} due in queue
                                        </span>
                                        @if(($item['due_now_warm_count'] ?? 0) > 0)
                                            <span class="font-medium text-primary">
                                                {{ number_format($item['due_now_warm_count']) }} warm {{ \Illuminate\Support\Str::plural('follow-up', $item['due_now_warm_count']) }}
                                            </span>
                                        @endif
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            @if($item['recommended_action'] === 'activate')
                                @can('update', $nextCampaign)
                                    <x-mary-button
                                        wire:click="toggleStatus({{ $nextCampaign->id }})"
                                        label="Activate"
                                        icon="o-play"
                                        aria-label="Activate {{ $nextCampaign->name }}"
                                        class="btn-xs btn-success text-white"
                                        spinner="toggleStatus({{ $nextCampaign->id }})"
                                    />
                                @endcan
                            @elseif($item['recommended_action'] === 'reset_circuit_breaker')
                                @can('update', $nextCampaign)
                                    <x-mary-button
                                        wire:click="resetCircuitBreaker(true)"
                                        label="Reset & Resume"
                                        icon="o-shield-exclamation"
                                        aria-label="Reset circuit breaker for {{ $nextCampaign->name }}"
                                        class="btn-xs btn-error text-white"
                                        spinner="resetCircuitBreaker"
                                    />
                                @endcan
                            @elseif($item['recommended_action'] === 'boost')
                                @can('update', $nextCampaign)
                                    <x-mary-button
                                        wire:click="boostCampaign({{ $nextCampaign->id }})"
                                        label="Push Up"
                                        icon="o-arrow-up-circle"
                                        aria-label="Push up {{ $nextCampaign->name }}"
                                        class="btn-xs btn-primary text-white"
                                        spinner="boostCampaign({{ $nextCampaign->id }})"
                                    />
                                @endcan
                            @else
                                <span class="badge badge-xs badge-success badge-outline font-medium">
                                    In Priority Queue
                                </span>
                            @endif

                            @can('view', $nextCampaign)
                                <x-mary-button
                                    label="Open"
                                    link="{{ route('laravel-crm.linkedin-campaigns.show', $nextCampaign) }}"
                                    aria-label="Open {{ $nextCampaign->name }}"
                                    class="btn-xs btn-outline"
                                />
                            @endcan
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>

    {{-- Campaigns Table --}}
    <x-mary-card shadow>
        <x-mary-table :headers="$headers" :rows="$campaigns" with-pagination :sort-by="$sortBy" class="whitespace-nowrap">
            @scope('cell_name', $campaign)
                <a href="{{ route('laravel-crm.linkedin-campaigns.show', $campaign) }}" class="link link-hover font-medium">
                    {{ $campaign->name }}
                </a>
                <div class="text-xs text-base-content/50">
                    {{ count($campaign->sequence_steps ?? []) }} {{ \Illuminate\Support\Str::plural('step', count($campaign->sequence_steps ?? [])) }}
                    · {{ $campaign->effectiveAccountKey() }}
                    @if($campaign->warmup_enabled)
                        · Warmup {{ $campaign->warmup_cap_percent }}%
                    @endif
                </div>
            @endscope

            @scope('cell_platform', $campaign)
                @php
                    $platformBadge = match ($campaign->effectivePlatform()) {
                        'skool' => 'badge-secondary text-white',
                        'x' => 'badge-neutral text-white',
                        'instagram' => 'badge-accent text-white',
                        'facebook' => 'badge-info text-white',
                        'email' => 'badge-warning text-warning-content',
                        default => 'badge-primary text-white',
                    };
                @endphp
                <x-mary-badge :value="strtoupper($campaign->effectivePlatform())" :class="$platformBadge" />
            @endscope

            @scope('cell_status', $campaign)
                @php
                    $statusBadge = match ($campaign->status) {
                        \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_ACTIVE => 'badge-success text-white',
                        \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_PAUSED => 'badge-warning',
                        \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_CIRCUIT_BROKEN => 'badge-error text-white',
                        \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_COMPLETED => 'badge-info text-white',
                        default => 'badge-neutral text-white',
                    };
                @endphp
                <x-mary-badge :value="ucfirst(str_replace('_', ' ', $campaign->status))" :class="$statusBadge" />
            @endscope

            @scope('cell_overdue_tasks_count', $campaign)
                @php
                    $overdueCount = (int) ($campaign->overdue_tasks_count ?? 0);
                    $oldestAt = ! empty($campaign->oldest_overdue_at) ? \Carbon\Carbon::parse((string) $campaign->oldest_overdue_at) : null;
                @endphp
                <div class="flex items-center gap-1.5">
                    @if($overdueCount > 0)
                        <span class="badge badge-error badge-sm text-white tabular-nums font-medium">
                            {{ number_format($overdueCount) }}
                        </span>
                    @else
                        <span class="tabular-nums text-base-content/50">0</span>
                    @endif
                    @if((int) $campaign->priority > 0)
                        <span class="badge badge-outline badge-xs border-primary text-primary tabular-nums" title="Queue Priority">
                            P{{ $campaign->priority }}
                        </span>
                    @endif
                </div>
                @if($oldestAt)
                    <div class="text-xs text-base-content/60">
                        Oldest {{ $oldestAt->diffForHumans() }}
                    </div>
                @endif
            @endscope

            @scope('cell_total_recipients', $campaign)
                <span class="tabular-nums font-medium">{{ $campaign->total_recipients }}</span>
            @endscope

            @scope('cell_connects_sent_count', $campaign)
                <span class="tabular-nums">{{ $campaign->connects_sent_count }}</span>
            @endscope

            @scope('cell_accepted_count', $campaign)
                <span class="tabular-nums font-medium">{{ $campaign->acceptanceRate() }}%</span>
                <span class="text-xs text-base-content/60 tabular-nums">({{ $campaign->accepted_count }})</span>
            @endscope

            @scope('cell_dms_sent_count', $campaign)
                <span class="tabular-nums">{{ $campaign->dms_sent_count }}</span>
            @endscope

            @scope('cell_replied_count', $campaign)
                <span class="tabular-nums font-medium">{{ $campaign->replyRate() }}%</span>
                <span class="text-xs text-base-content/60 tabular-nums">({{ $campaign->replied_count }})</span>
            @endscope

            @scope('actions', $campaign)
                <div class="flex gap-1 justify-end items-center">
                    @can('update', $campaign)
                        @if($campaign->status !== \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_COMPLETED)
                            <x-mary-button
                                wire:click="boostCampaign({{ $campaign->id }})"
                                icon="o-arrow-up-circle"
                                aria-label="Push up {{ $campaign->name }}"
                                class="btn-sm btn-square btn-outline"
                                spinner="boostCampaign({{ $campaign->id }})"
                                tooltip="Push up in outreach queue"
                            />
                        @endif
                        @if(! $campaign->isCircuitBroken() && $campaign->status !== \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_COMPLETED)
                            <x-mary-button
                                wire:click="toggleStatus({{ $campaign->id }})"
                                :label="$campaign->isActive() ? 'Pause' : 'Activate'"
                                :icon="$campaign->isActive() ? 'o-pause' : 'o-play'"
                                aria-label="{{ $campaign->isActive() ? 'Pause' : 'Activate' }} {{ $campaign->name }}"
                                :class="$campaign->isActive() ? 'btn-sm btn-warning' : 'btn-sm btn-success text-white'"
                                spinner="toggleStatus({{ $campaign->id }})"
                            />
                        @endif
                    @endcan
                    @can('view', $campaign)
                        <x-mary-button icon="o-eye" link="{{ route('laravel-crm.linkedin-campaigns.show', $campaign) }}" aria-label="Open {{ $campaign->name }}" class="btn-sm btn-square btn-outline" tooltip="Open Campaign Builder" />
                    @endcan
                    @can('update', $campaign)
                        <x-mary-button icon="o-pencil-square" link="{{ route('laravel-crm.linkedin-campaigns.edit', $campaign) }}" aria-label="Edit {{ $campaign->name }}" class="btn-sm btn-square btn-outline" tooltip="{{ ucfirst(__('laravel-crm::lang.edit')) }}" />
                    @endcan
                    @can('delete', $campaign)
                        <x-mary-button wire:click="delete({{ $campaign->id }})" wire:confirm="Delete this LinkedIn campaign?" icon="o-trash" aria-label="Delete {{ $campaign->name }}" class="btn-sm btn-square btn-error text-white" spinner tooltip="{{ ucfirst(__('laravel-crm::lang.delete')) }}" />
                    @endcan
                </div>
            @endscope
        </x-mary-table>
    </x-mary-card>

    {{-- API Token Quick-Copy Modal --}}
    <x-mary-modal wire:model="showTokenModal" title="Connect LinkedIn Chrome Extension" subtitle="10-second Sanctum API setup" box-class="max-w-2xl">
        @include('laravel-crm::livewire.linkedin-campaigns._api-token-panel')
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.close')) }}" wire:click="$set('showTokenModal', false)" />
        </x-slot:actions>
    </x-mary-modal>
</div>
