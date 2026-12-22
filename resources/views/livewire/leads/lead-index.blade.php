<div class="crm-content">
    {{-- HEADER --}}
    <x-mary-header title="{{ ucfirst(__('laravel-crm::lang.leads')) }}" progress-indicator>
        {{-- SEARCH --}}
        <x-slot:middle class="justify-end!">
            <x-mary-input placeholder="{{ ucfirst(__('laravel-crm::lang.search_leads')) ?? 'Search leads...' }}..." wire:model.live.debounce="search" icon="o-magnifying-glass" clearable />
        </x-slot:middle>

        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-dropdown 
                label="{{ $relay_status === 'active' ? 'Active Relay Only' : ($relay_status === 'standby' ? 'Standby Queue (' . ($standbyCount ?? 0) . ')' : 'All Relay (' . ($standbyCount ?? 0) . ' Standby)') }}" 
                icon="o-queue-list" 
                class="btn-sm {{ $relay_status ? 'btn-primary text-white' : 'btn-outline' }}" 
                right>
                <x-mary-menu-item title="All Relay Statuses" icon="o-squares-2x2" wire:click="$set('relay_status', '')" />
                <x-mary-menu-item title="Active in Relay Only" icon="o-bolt" wire:click="$set('relay_status', 'active')" />
                <x-mary-menu-item title="Standby Queue Only ({{ $standbyCount ?? 0 }})" icon="o-pause-circle" wire:click="$set('relay_status', 'standby')" />
                <x-mary-menu-item title="Engaged Only" icon="o-fire" wire:click="$set('relay_status', 'engaged')" />
                <x-mary-menu-item title="Fallen Off Only" icon="o-archive-box" wire:click="$set('relay_status', 'fallen_off')" />
            </x-mary-dropdown>

            @can('edit crm leads')
                @if(($standbyCount ?? 0) > 0)
                    <x-mary-button 
                        label="Release All Standby ({{ $standbyCount }})" 
                        icon="o-bolt" 
                        wire:click="releaseAllStandby" 
                        wire:confirm="Are you sure you want to activate all {{ $standbyCount }} standby leads into active outreach? Both these leads and any currently active colleagues at the same companies will remain active."
                        class="btn-sm btn-warning text-neutral-900 font-semibold" 
                        spinner="releaseAllStandby"
                        responsive />
                @endif
            @endcan

            @if(($hygieneCount ?? 0) > 0 || $hygiene_only)
                <x-mary-button
                    label="Needs Review ({{ $hygieneCount ?? 0 }})"
                    icon="o-exclamation-triangle"
                    wire:click="$toggle('hygiene_only')"
                    class="btn-sm {{ $hygiene_only ? 'btn-error text-white' : 'btn-outline border-error/50 text-error' }}"
                    responsive />
            @endif

            <x-mary-button label="Filters"
                           icon="o-funnel"
                           :badge="$filterCount ?? 0"
                           badge-classes="font-mono badge-primary badge-soft"
                           @click="$wire.showFilters = true"
                           responsive />

            <x-crm-index-toggle :layout="$layout" model="leads"/>
            @can('create crm leads')
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.create_lead')) }}" link="{{ url(route('laravel-crm.leads.create')) }}" icon="o-plus" class="btn-primary text-white" responsive />
            @endcan
        </x-slot:actions>
    </x-mary-header>

    {{-- ACTIVE FILTERS SUMMARY PILLS BAR --}}
    @if($filterCount > 0)
        <div class="flex flex-wrap items-center gap-2 mb-4 p-3 bg-base-200/60 rounded-xl text-xs">
            <span class="font-bold text-base-content/70 flex items-center gap-1">
                <x-mary-icon name="o-funnel" class="w-3.5 h-3.5 text-primary shrink-0" style="width:14px;height:14px;" />
                Active Filters:
            </span>

            @if($lead_status !== 'active')
                <x-mary-badge value="Status: {{ ucfirst($lead_status) }}" icon-right="o-x-mark" wire:click="$set('lead_status', 'active')" class="badge-neutral text-white gap-1 cursor-pointer" />
            @endif

            @if($company_status !== '')
                <x-mary-badge value="Company: {{ ucfirst($company_status) }}" icon-right="o-x-mark" wire:click="$set('company_status', '')" class="badge-warning text-white gap-1 cursor-pointer" />
            @endif

            @if($relay_status !== '')
                <x-mary-badge value="Relay: {{ ucfirst(str_replace('_', ' ', $relay_status)) }}" icon-right="o-x-mark" wire:click="$set('relay_status', '')" class="badge-primary text-white gap-1 cursor-pointer" />
            @endif

            @if($hygiene_only)
                <x-mary-badge value="Hygiene: Needs Review" icon-right="o-x-mark" wire:click="$set('hygiene_only', false)" class="badge-error text-white gap-1 cursor-pointer" />
            @endif

            @if(!empty($user_id))
                <x-mary-badge value="Owners: {{ count((array)$user_id) }}" icon-right="o-x-mark" wire:click="$set('user_id', [])" class="badge-primary text-white gap-1 cursor-pointer" />
            @endif

            @if(!empty($pipeline_stage_id))
                <x-mary-badge value="Stages: {{ count((array)$pipeline_stage_id) }}" icon-right="o-x-mark" wire:click="$set('pipeline_stage_id', [])" class="badge-secondary text-white gap-1 cursor-pointer" />
            @endif

            @if(!empty($lead_source_id))
                <x-mary-badge value="Sources: {{ count((array)$lead_source_id) }}" icon-right="o-x-mark" wire:click="$set('lead_source_id', [])" class="badge-info text-white gap-1 cursor-pointer" />
            @endif

            @if(!empty($label_id))
                <x-mary-badge value="Labels: {{ count((array)$label_id) }}" icon-right="o-x-mark" wire:click="$set('label_id', [])" class="badge-accent text-white gap-1 cursor-pointer" />
            @endif

            @if($amount_preset || $min_amount || $max_amount)
                <x-mary-badge value="Value Filter Active" icon-right="o-x-mark" wire:click="$set('amount_preset', ''); $set('min_amount', null); $set('max_amount', null);" class="badge-success text-white gap-1 cursor-pointer" />
            @endif

            @if($created_preset || $created_from || $created_to)
                <x-mary-badge value="Created Date Filter Active" icon-right="o-x-mark" wire:click="$set('created_preset', ''); $set('created_from', null); $set('created_to', null);" class="badge-warning text-white gap-1 cursor-pointer" />
            @endif

            <button wire:click="clear" class="btn btn-xs btn-ghost text-error font-semibold hover:underline ms-auto">
                Clear All
            </button>
        </div>
    @endif

    {{-- TABLE --}}
    <x-mary-card shadow>
        <x-mary-table :headers="$headers" :rows="$leads" :link="route('laravel-crm.leads.show', ['lead' => '[id]'])" with-pagination :sort-by="$sortBy" class="whitespace-nowrap">
            @scope('cell_lead_id', $lead)
                <span class="font-mono text-xs font-bold text-primary">{{ $lead->lead_id }}</span>
            @endscope

            @scope('cell_title', $lead)
                <div class="flex flex-wrap items-center gap-1.5">
                    <a href="{{ route('laravel-crm.leads.show', $lead) }}" class="font-bold text-xs text-base-content hover:text-primary hover:underline">
                        {{ $lead->title }}
                    </a>
                    @if(isset($hygieneMap[$lead->id]))
                        @foreach($hygieneMap[$lead->id]['issues'] as $hIssue)
                            <x-mary-badge
                                :value="$hIssue['label']"
                                :class="($hIssue['severity'] === 'error' ? 'badge-error text-white' : 'badge-warning').' badge-xs text-[10px]'"
                            />
                        @endforeach
                    @endif
                </div>
            @endscope

            @scope('cell_labels', $lead)
                <div class="flex flex-wrap gap-1">
                    @foreach($lead->labels as $label)
                        <x-mary-badge :value="$label->name" class="text-white text-[10px]" :style="'border-color: #'.$label->hex.'; background-color: #'.$label->hex" />
                    @endforeach
                </div>
            @endscope

            @scope('cell_person_name', $lead)
                @if($lead->person)
                    <a href="{{ route('laravel-crm.people.show', $lead->person) }}" class="inline-flex items-center gap-1 text-xs text-info hover:underline">
                        <x-mary-icon name="o-user" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                        <span>{{ $lead->person->name }}</span>
                    </a>
                @else
                    <span class="text-xs text-neutral-content/40">-</span>
                @endif
            @endscope

            @scope('cell_organization_name', $lead)
                @if($lead->organization)
                    <div class="flex flex-col gap-0.5">
                        <a href="{{ route('laravel-crm.organizations.show', $lead->organization) }}" class="inline-flex items-center gap-1 text-xs text-accent hover:underline font-semibold">
                            <x-mary-icon name="o-building-office" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                            <span>{{ $lead->organization->name }}</span>
                        </a>
                        @php
                            $summary = $lead->company_outreach_summary;
                        @endphp
                        @if($summary)
                            @if($summary['status'] === 'disqualified')
                                <span class="inline-flex items-center gap-1 text-[10px] font-bold text-error">
                                    <x-mary-icon name="o-no-symbol" class="w-3 h-3 shrink-0" style="width:12px;height:12px;" />
                                    Co. Disqualified
                                </span>
                            @elseif($summary['status'] === 'active')
                                <span class="inline-flex items-center gap-1 text-[10px] font-semibold text-warning" title="{{ $summary['description'] }}">
                                    <x-mary-icon name="o-exclamation-triangle" class="w-3 h-3 shrink-0" style="width:12px;height:12px;" />
                                    Active ({{ $summary['total_leads_count'] }} at Co)
                                </span>
                            @elseif($summary['total_leads_count'] > 1)
                                <span class="inline-flex items-center gap-1 text-[10px] text-base-content/60">
                                    <x-mary-icon name="o-users" class="w-3 h-3 shrink-0" style="width:12px;height:12px;" />
                                    {{ $summary['total_leads_count'] }} at Company
                                </span>
                            @endif
                        @endif
                    </div>
                @else
                    <span class="text-xs text-neutral-content/40">-</span>
                @endif
            @endscope

            @scope('cell_pipeline_stage', $lead)
                <div class="flex flex-col gap-1 items-start">
                    @if($lead->pipelineStage)
                        <x-mary-badge :value="$lead->pipelineStage->name" class="badge badge-neutral text-white text-[11px]" />
                    @else
                        <span class="text-xs text-neutral-content/40">-</span>
                    @endif
                    @if($lead->relay_status === 'standby')
                        @php $rBadge = $lead->relay_badge; @endphp
                        <x-mary-badge :value="$rBadge['label']" class="badge-warning badge-outline text-[10px] font-semibold" />
                    @endif
                </div>
            @endscope

            @scope('actions', $lead)
                <div class="flex gap-1 justify-end items-center">
                    @can('edit crm leads')
                        @if($lead->relay_status === 'standby')
                            <x-mary-button 
                                label="Activate" 
                                icon="o-bolt" 
                                wire:click="activateStandby({{ $lead->id }})" 
                                onclick="event.stopPropagation();"
                                class="btn-sm btn-warning text-neutral-900 font-semibold" 
                                title="Move out of Standby Queue (Keep colleagues active)"
                                spinner="activateStandby({{ $lead->id }})" />
                        @endif
                        <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.convert')) }}" link="{{ route('laravel-crm.deals.create', ['model' => 'lead', 'id' => $lead->id]) }}" class="btn-sm btn-success text-white" />
                    @endcan
                    @can('view crm leads')
                        <x-mary-button icon="o-eye" link="{{ url(route('laravel-crm.leads.show', $lead)) }}" class="btn-sm btn-square btn-outline" />
                    @endcan
                    @can('edit crm leads')    
                        <x-mary-button icon="o-pencil-square" link="{{ url(route('laravel-crm.leads.edit', $lead)) }}" class="btn-sm btn-square btn-outline" />
                    @endcan
                    @can('delete crm leads')
                        <x-mary-button onclick="modalDeleteLead{{ $lead->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                        <x-crm-delete-confirm model="lead" id="{{ $lead->id }}" />
                    @endcan    
                </div>
            @endscope
        </x-mary-table>
    </x-mary-card>

    {{-- FILTERS DRAWER --}}
    <x-mary-drawer wire:model="showFilters" title="Filter Leads" class="lg:w-1/3" right separator with-close-button>
        <div class="grid gap-6" @keydown.enter="$wire.showFilters = false">
            {{-- 1. LEAD STATUS --}}
            <div>
                <label class="block text-xs font-bold text-base-content/80 mb-2">Lead Status:</label>
                <div class="join w-full">
                    <button type="button" wire:click="$set('lead_status', 'active')" class="join-item btn btn-sm flex-1 {{ $lead_status === 'active' ? 'btn-primary text-white' : 'btn-outline' }}">Active</button>
                    <button type="button" wire:click="$set('lead_status', 'converted')" class="join-item btn btn-sm flex-1 {{ $lead_status === 'converted' ? 'btn-primary text-white' : 'btn-outline' }}">Converted</button>
                    <button type="button" wire:click="$set('lead_status', 'all')" class="join-item btn btn-sm flex-1 {{ $lead_status === 'all' ? 'btn-primary text-white' : 'btn-outline' }}">All Leads</button>
                </div>
            </div>

            {{-- 2. COMPANY OUTREACH STATUS --}}
            <div>
                <x-mary-select label="Company Outreach Status" wire:model.live="company_status" :options="$companyStatusOptions" icon="o-building-office" inline />
            </div>

            {{-- 2B. ACCOUNT RELAY QUEUE STATUS --}}
            <div>
                <x-mary-select label="Account Relay Queue" wire:model.live="relay_status" :options="$relayStatusOptions" icon="o-queue-list" inline />
            </div>

            {{-- 3. PIPELINE STAGE --}}
            <div>
                <x-mary-choices label="Pipeline Stage" wire:model.live="pipeline_stage_id" :options="$pipelineStages" icon="o-chart-bar" allow-all />
            </div>

            {{-- 3. LEAD SOURCE --}}
            <div>
                <x-mary-choices label="{{ ucwords(__('laravel-crm::lang.lead_source')) }}" wire:model.live="lead_source_id" :options="$leadSources" icon="o-funnel" allow-all />
            </div>

            {{-- 4. OWNER --}}
            <div>
                <x-mary-choices label="Lead Owner" wire:model.live="user_id" :options="$userFilterOptions" icon="o-user" searchable search-function="searchUsers" clearable />
            </div>

            {{-- 5. LABEL --}}
            <div>
                <x-mary-choices label="Labels" wire:model.live="label_id" :options="$labels" icon="o-tag" allow-all />
            </div>

            {{-- 6. LEAD VALUE RANGE --}}
            <div class="space-y-3 bg-base-200/50 p-3.5 rounded-xl border border-base-300">
                <label class="block text-xs font-bold text-base-content/80">Lead Value ($):</label>
                <x-mary-select wire:model.live="amount_preset" :options="$amountPresets" icon="o-currency-dollar" inline />
                <div class="grid grid-cols-2 gap-2">
                    <x-mary-input label="Min ($)" wire:model.live.debounce="min_amount" type="number" placeholder="Min" inline />
                    <x-mary-input label="Max ($)" wire:model.live.debounce="max_amount" type="number" placeholder="Max" inline />
                </div>
            </div>

            {{-- 7. CREATED DATE --}}
            <div class="space-y-3 bg-base-200/50 p-3.5 rounded-xl border border-base-300">
                <label class="block text-xs font-bold text-base-content/80">Created Date:</label>
                <x-mary-select wire:model.live="created_preset" :options="$createdPresets" icon="o-calendar" inline />
                <div class="grid grid-cols-2 gap-2">
                    <x-mary-input label="From" wire:model.live="created_from" type="date" inline />
                    <x-mary-input label="To" wire:model.live="created_to" type="date" inline />
                </div>
            </div>
        </div>

        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="Reset All" icon="o-x-mark" wire:click="clear" spinner />
            <x-mary-button label="Apply Filters" icon="o-check" class="btn-primary text-white" @click="$wire.showFilters = false" />
        </x-slot:actions>
    </x-mary-drawer>
</div>
