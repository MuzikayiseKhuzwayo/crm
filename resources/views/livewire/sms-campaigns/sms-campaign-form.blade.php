<div class="grid lg:grid-cols-2 gap-5">
    <div>
        <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.name')) }}" />
    </div>
    <div>
        <x-mary-select wire:model.live="sms_template_id"
                       :options="$templates"
                       option-label="name"
                       option-value="id"
                       label="{{ ucfirst(__('laravel-crm::lang.sms_template')) }}"
                       placeholder="-" />
    </div>
    <div>
        <x-mary-input wire:model="from" label="{{ ucfirst(__('laravel-crm::lang.sender_id')) }}" hint="{{ __('laravel-crm::lang.sender_id_hint') }}" />
    </div>
    <div>
        <x-mary-select wire:model="driver"
                       :options="$driverOptions ?? []"
                       option-label="name"
                       option-value="id"
                       label="Delivery Channel / Provider"
                       placeholder="Default active SMS/WhatsApp provider" />
    </div>
    <div class="lg:col-span-2 grid lg:grid-cols-6 gap-5">
        <div class="lg:col-span-5">
            <x-mary-textarea wire:model.live.debounce.300ms="body" rows="6" label="{{ ucfirst(__('laravel-crm::lang.body')) }}" />
            <div class="text-xs text-base-content/60 mt-1 tabular-nums">
                {{ mb_strlen($body ?? '') }} {{ __('laravel-crm::lang.characters') }} —
                {{ $this->segmentCount }} {{ __('laravel-crm::lang.sms_segments') }}
            </div>
        </div>
        <div class="lg:col-span-1">
            @include('laravel-crm::livewire.sms-campaigns._placeholders', ['placeholders' => $placeholders])
        </div>
    </div>

    <div class="lg:col-span-2 border-t border-base-300 pt-5 grid gap-4" data-slot="sms-audience-segmentation">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <div class="text-sm font-semibold">{{ ucfirst(__('laravel-crm::lang.audience')) }}</div>
                <p class="text-xs text-base-content/70 mt-0.5">Target all subscribed contacts or narrow by label, lead source, or organization.</p>
            </div>
            <div class="inline-flex items-center gap-2 rounded-box border border-base-300 bg-base-200/50 px-3 py-1.5 text-sm">
                <span class="text-base-content/70">{{ ucfirst(__('laravel-crm::lang.matched_recipients')) }}:</span>
                <span class="font-semibold tabular-nums" data-testid="matched-recipients-count">{{ number_format($matchedRecipientsCount) }}</span>
                <span class="text-xs text-base-content/60">{{ __('laravel-crm::lang.subscribed_contacts') }}</span>
            </div>
        </div>

        <x-mary-radio
            wire:model.live="audience_mode"
            :options="[
                ['id' => 'all', 'name' => ucfirst(__('laravel-crm::lang.audience_all_subscribed'))],
                ['id' => 'filtered', 'name' => ucfirst(__('laravel-crm::lang.audience_filtered_segment'))],
            ]"
            inline
        />

        @if($audience_mode === 'filtered')
            <div class="grid md:grid-cols-3 gap-4">
                <x-mary-choices-offline
                    wire:model.live="label_ids"
                    :options="$labels"
                    label="{{ ucfirst(__('laravel-crm::lang.labels')) }}"
                    placeholder="Any label"
                    searchable
                />
                <x-mary-choices-offline
                    wire:model.live="lead_source_ids"
                    :options="$leadSources"
                    label="{{ ucfirst(__('laravel-crm::lang.lead_sources')) }}"
                    placeholder="Any lead source"
                    searchable
                />
                <x-mary-choices-offline
                    wire:model.live="organization_ids"
                    :options="$organizations"
                    label="{{ ucfirst(__('laravel-crm::lang.organizations')) }}"
                    placeholder="Any organization"
                    searchable
                />
            </div>
        @endif
    </div>
</div>
