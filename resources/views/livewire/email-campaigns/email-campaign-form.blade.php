<div class="grid lg:grid-cols-2 gap-5">
    <div>
        <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.name')) }}" />
    </div>
    <div>
        <x-mary-select wire:model.live="email_template_id"
                       :options="$templates"
                       option-label="name"
                       option-value="id"
                       label="{{ ucfirst(__('laravel-crm::lang.email_template')) }}"
                       placeholder="-" />
    </div>
    <div>
        <x-mary-select wire:model="email_account_id"
                       :options="$emailAccounts ?? []"
                       option-label="name"
                       option-value="id"
                       label="{{ ucfirst(__('laravel-crm::lang.sending_account')) }}"
                       placeholder="{{ __('laravel-crm::lang.default_mail_account_placeholder') }}"
                       :disabled="$rotation_enabled ?? false" />
    </div>
    <div class="flex items-end pb-2">
        <x-mary-toggle wire:model.live="rotation_enabled"
                       label="{{ ucfirst(__('laravel-crm::lang.enable_inbox_rotation')) }}"
                       hint="{{ __('laravel-crm::lang.inbox_rotation_hint') }}" />
    </div>
    <div class="lg:col-span-2">
        <x-mary-input wire:model="subject" label="{{ ucfirst(__('laravel-crm::lang.subject')) }}" />
    </div>
    <div class="lg:col-span-2">
        <x-mary-input wire:model="preview_text" label="{{ ucfirst(__('laravel-crm::lang.preview_text')) }}" hint="{{ __('laravel-crm::lang.preview_text_hint') }}" />
    </div>
    <div class="lg:col-span-2 grid lg:grid-cols-6 gap-5">
        <div class="lg:col-span-5">
            <x-mary-editor wire:model="body" gpl-license :config="['min_height' => 600, 'autoresize_bottom_margin' => 20, 'plugins' => 'autoresize']" label="{{ ucfirst(__('laravel-crm::lang.body')) }}" />
        </div>
        <div class="lg:col-span-1">
            @include('laravel-crm::livewire.email-campaigns._placeholders', ['placeholders' => $placeholders])
        </div>
    </div>

    <div class="lg:col-span-2 border-t border-base-300 pt-5 grid gap-4" data-slot="email-audience-segmentation">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <div class="text-sm font-semibold">{{ ucfirst(__('laravel-crm::lang.audience')) }}</div>
                <p class="text-xs text-base-content/70 mt-0.5">Target all subscribed contacts or narrow by label, lead source, pipeline stage, or organization.</p>
            </div>
            <div class="inline-flex items-center gap-2 rounded-box border border-base-300 bg-base-200/50 px-3 py-1.5 text-sm">
                <span class="text-base-content/70">{{ ucfirst(__('laravel-crm::lang.matched_recipients')) }}:</span>
                <span class="font-semibold tabular-nums" data-testid="matched-recipients-count">{{ number_format($matchedRecipientsCount ?? 0) }}</span>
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

        @if(($audience_mode ?? 'all') === 'filtered')
            <div class="grid md:grid-cols-2 lg:grid-cols-4 gap-4">
                <x-mary-choices-offline
                    wire:model.live="label_ids"
                    :options="$labels ?? []"
                    label="{{ ucfirst(__('laravel-crm::lang.labels')) }}"
                    placeholder="Any label"
                    searchable
                />
                <x-mary-choices-offline
                    wire:model.live="lead_source_ids"
                    :options="$leadSources ?? []"
                    label="{{ ucfirst(__('laravel-crm::lang.lead_sources')) }}"
                    placeholder="Any lead source"
                    searchable
                />
                <x-mary-choices-offline
                    wire:model.live="pipeline_stage_ids"
                    :options="$pipelineStages ?? []"
                    label="{{ ucfirst(__('laravel-crm::lang.pipeline_stages')) }}"
                    placeholder="Any pipeline stage"
                    searchable
                />
                <x-mary-choices-offline
                    wire:model.live="organization_ids"
                    :options="$organizations ?? []"
                    label="{{ ucfirst(__('laravel-crm::lang.organizations')) }}"
                    placeholder="Any organization"
                    searchable
                />
                <x-mary-choices-offline
                    wire:model.live="outreach_campaign_ids"
                    :options="$outreachCampaigns ?? []"
                    label="Outreach campaigns"
                    placeholder="Any outreach campaign"
                    searchable
                />
            </div>
        @endif
    </div>
</div>
