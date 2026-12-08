<div class="crm-content">
    <x-mary-header title="{{ ucfirst(__('laravel-crm::lang.sms_campaigns')) }}" progress-indicator>
        <x-slot:middle class="justify-end!">
            <x-mary-input placeholder="{{ ucfirst(__('laravel-crm::lang.sms_campaigns')) }}..." wire:model.live.debounce="search" icon="o-magnifying-glass" clearable />
        </x-slot:middle>
        <x-slot:actions>
            <x-mary-select wire:model.live="status" :options="$statuses" placeholder="{{ ucfirst(__('laravel-crm::lang.status')) }}" placeholder-value="" />
            @canany(['edit crm settings', 'view crm integrations'])
                <x-mary-button label="{{ ucwords(__('laravel-crm::lang.sms_provider')) }}" link="{{ route('laravel-crm.integrations.sms') }}" icon="o-cog-6-tooth" class="btn-outline" responsive />
            @endcanany
            @can('create crm sms-campaigns')
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.create')) }}" link="{{ route('laravel-crm.sms-campaigns.create') }}" icon="o-plus" class="btn-primary text-white" responsive />
            @endcan
        </x-slot:actions>
    </x-mary-header>

    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-5" data-slot="sms-telemetry">
        <div class="rounded-box border border-base-300 bg-base-100 p-4 flex flex-col justify-between gap-2">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-medium text-base-content/70">{{ ucfirst(__('laravel-crm::lang.active_provider')) }}</span>
                @if($telemetry['sms_configured'])
                    <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.connected')) }}" class="badge-success badge-sm text-white" />
                @else
                    <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.not_configured')) }}" class="badge-warning badge-sm" />
                @endif
            </div>
            <div class="text-base font-medium truncate" title="{{ $telemetry['active_provider_label'] }}">
                {{ $telemetry['active_provider_label'] }}
            </div>
        </div>

        <div class="rounded-box border border-base-300 bg-base-100 p-4 flex flex-col justify-between gap-2">
            <span class="text-xs font-medium text-base-content/70">{{ ucfirst(__('laravel-crm::lang.sent_today')) }}</span>
            <div class="text-2xl font-medium tabular-nums">
                {{ number_format($telemetry['sent_today']) }}
            </div>
        </div>

        <div class="rounded-box border border-base-300 bg-base-100 p-4 flex flex-col justify-between gap-2">
            <span class="text-xs font-medium text-base-content/70">{{ ucfirst(__('laravel-crm::lang.delivery_rate')) }}</span>
            <div class="text-2xl font-medium tabular-nums">
                {{ number_format($telemetry['delivery_rate'], 1) }}%
            </div>
        </div>

        <div class="rounded-box border border-base-300 bg-base-100 p-4 flex flex-col justify-between gap-2">
            <span class="text-xs font-medium text-base-content/70">{{ ucfirst(__('laravel-crm::lang.opt_outs')) }}</span>
            <div class="text-2xl font-medium tabular-nums">
                {{ number_format($telemetry['opt_outs']) }}
            </div>
        </div>
    </div>

    @if(! $smsConfigured)
        <div role="alert" class="alert alert-warning mb-5">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 shrink-0 stroke-current" fill="none" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
            </svg>
            <span>
                {{ __('laravel-crm::lang.sms_provider_not_configured') }}
                @canany(['edit crm settings', 'view crm integrations'])
                    <a href="{{ route('laravel-crm.integrations.sms') }}" class="link font-semibold">{{ ucwords(__('laravel-crm::lang.sms_provider')) }}</a>.
                @endcanany
            </span>
        </div>
    @endif

    <x-mary-card shadow>
        <x-mary-table :headers="$headers" :rows="$campaigns" with-pagination :sort-by="$sortBy" class="whitespace-nowrap">
            @scope('cell_status', $campaign)
                <x-mary-badge :value="ucfirst($campaign->status)" class="badge-neutral text-white" />
            @endscope
            @scope('cell_scheduled_at', $campaign)
                {{ $campaign->scheduled_at?->format('Y-m-d H:i') }}
            @endscope
            @scope('cell_sent_at', $campaign)
                {{ $campaign->sent_at?->format('Y-m-d H:i') }}
            @endscope
            @scope('actions', $campaign)
                <div class="flex gap-1 justify-end">
                    @can('view crm sms-campaigns')
                        <x-mary-button icon="o-eye" link="{{ route('laravel-crm.sms-campaigns.show', $campaign) }}" class="btn-sm btn-square btn-outline" />
                    @endcan
                    @can('edit crm sms-campaigns')
                        @if($campaign->isEditable())
                            <x-mary-button icon="o-pencil-square" link="{{ route('laravel-crm.sms-campaigns.edit', $campaign) }}" class="btn-sm btn-square btn-outline" />
                        @endif
                    @endcan
                    @can('delete crm sms-campaigns')
                        <x-mary-button onclick="modalDeleteSmsCampaign{{ $campaign->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                        <x-crm-delete-confirm model="smsCampaign" id="{{ $campaign->id }}" deleting="sms campaign" />
                    @endcan
                </div>
            @endscope
        </x-mary-table>
    </x-mary-card>
</div>
