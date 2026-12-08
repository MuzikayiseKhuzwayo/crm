<div class="mt-6">
    <x-mary-card shadow>
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 pb-4 border-b border-base-300">
            <div>
                <h2 class="text-lg font-semibold">{{ ucfirst(__('laravel-crm::lang.domain_health')) }}</h2>
                <p class="text-sm text-base-content/70">{{ __('laravel-crm::lang.domain_health_subtitle') }}</p>
            </div>
            @can('create crm email-campaigns')
                <div class="flex items-center gap-2">
                    <x-mary-button
                        label="{{ ucfirst(__('laravel-crm::lang.run_health_check')) }}"
                        icon="o-shield-check"
                        wire:click="runAllChecks"
                        spinner="runAllChecks"
                        class="btn-primary text-white btn-sm"
                    />
                </div>
            @endcan
        </div>

        @can('create crm email-campaigns')
            <form wire:submit="addDomain" class="grid grid-cols-1 md:grid-cols-12 gap-3 pt-4 pb-4 border-b border-base-300 items-end">
                <div class="md:col-span-5">
                    <x-mary-input
                        wire:model="newDomain"
                        label="{{ ucfirst(__('laravel-crm::lang.domain')) }}"
                        placeholder="mail.company.com"
                        class="input-sm"
                    />
                </div>
                <div class="md:col-span-4">
                    <x-mary-input
                        wire:model="newDkimSelector"
                        label="{{ __('laravel-crm::lang.dkim_selector') }} (optional)"
                        placeholder="default, google, resend..."
                        class="input-sm"
                    />
                </div>
                <div class="md:col-span-3">
                    <x-mary-button
                        type="submit"
                        label="{{ ucfirst(__('laravel-crm::lang.check_domain')) }}"
                        icon="o-magnifying-glass"
                        spinner="addDomain"
                        class="btn-outline btn-sm w-full"
                    />
                </div>
            </form>
        @endcan

        @if($domainHealths->isEmpty())
            <div class="py-8 text-center text-sm text-base-content/60">
                {{ __('laravel-crm::lang.no_domains_checked') }}
            </div>
        @else
            <div class="divide-y divide-base-300">
                @foreach($domainHealths as $health)
                    @php
                        $scoreColor = match ($health->status) {
                            'healthy' => 'text-success',
                            'warning' => 'text-warning',
                            default => 'text-error',
                        };
                        $statusBadge = match ($health->status) {
                            'healthy' => 'badge-success text-white',
                            'warning' => 'badge-warning text-warning-content',
                            default => 'badge-error text-white',
                        };
                        $pillClass = fn (string $checkStatus) => match ($checkStatus) {
                            'pass' => 'badge-success text-white',
                            'warning' => 'badge-warning text-warning-content',
                            'fail' => 'badge-error text-white',
                            default => 'badge-ghost',
                        };
                        $recommendations = $health->recommendations();
                        $isExpanded = (bool) ($expandedDomains[$health->id] ?? false);
                    @endphp

                    <div class="py-4" wire:key="domain-health-{{ $health->id }}">
                        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                            <div class="flex items-center gap-4">
                                <div
                                    class="radial-progress {{ $scoreColor }} text-xs font-bold tabular-nums shrink-0"
                                    style="--value:{{ $health->score }}; --size:3.25rem; --thickness:4px;"
                                    role="progressbar"
                                    aria-valuenow="{{ $health->score }}"
                                    aria-valuemin="0"
                                    aria-valuemax="100"
                                    aria-label="Deliverability score for {{ $health->domain }}"
                                >
                                    {{ $health->score }}
                                </div>

                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-semibold text-base truncate">{{ $health->domain }}</span>
                                        <span class="badge badge-sm {{ $statusBadge }} uppercase">{{ $health->status }}</span>
                                        @if($health->checked_at)
                                            <span class="text-xs text-base-content/60">
                                                Checked {{ $health->checked_at->diffForHumans() }}
                                            </span>
                                        @endif
                                    </div>

                                    <div class="flex flex-wrap items-center gap-1.5 mt-2">
                                        <span class="badge badge-sm {{ $pillClass($health->spf_status) }}" title="{{ $health->details['spf']['message'] ?? '' }}">
                                            SPF: {{ $health->spf_status }}
                                        </span>
                                        <span class="badge badge-sm {{ $pillClass($health->dkim_status) }}" title="{{ $health->details['dkim']['message'] ?? '' }}">
                                            DKIM{{ $health->dkim_selector ? ' ('.$health->dkim_selector.')' : '' }}: {{ $health->dkim_status }}
                                        </span>
                                        <span class="badge badge-sm {{ $pillClass($health->dmarc_status) }}" title="{{ $health->details['dmarc']['message'] ?? '' }}">
                                            DMARC: {{ $health->dmarc_status }}
                                        </span>
                                        <span class="badge badge-sm {{ $pillClass($health->mx_status) }}" title="{{ $health->details['mx']['message'] ?? '' }}">
                                            MX: {{ $health->mx_status }}
                                        </span>
                                        <span class="badge badge-sm {{ $pillClass($health->blacklist_status) }}" title="{{ $health->details['blacklist']['message'] ?? '' }}">
                                            DNSBL: {{ $health->blacklist_status }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-1.5 justify-end">
                                @if($recommendations !== [])
                                    <x-mary-button
                                        label="{{ ucfirst(__('laravel-crm::lang.fix_instructions')) }} ({{ count($recommendations) }})"
                                        icon="{{ $isExpanded ? 'o-chevron-up' : 'o-wrench-screwdriver' }}"
                                        wire:click="toggleExpanded({{ $health->id }})"
                                        aria-label="Toggle fix instructions for {{ $health->domain }}"
                                        class="btn-xs btn-outline"
                                    />
                                @endif

                                @can('edit crm email-campaigns')
                                    <x-mary-button
                                        icon="o-key"
                                        wire:click="openSelectorEditor({{ $health->id }})"
                                        tooltip="Edit DKIM selector"
                                        aria-label="Edit DKIM selector for {{ $health->domain }}"
                                        class="btn-xs btn-square btn-outline"
                                    />
                                    <x-mary-button
                                        icon="o-arrow-path"
                                        wire:click="checkDomain({{ $health->id }})"
                                        spinner="checkDomain({{ $health->id }})"
                                        tooltip="Re-check {{ $health->domain }}"
                                        aria-label="Re-check {{ $health->domain }}"
                                        class="btn-xs btn-square btn-outline"
                                    />
                                @endcan

                                @can('delete crm email-campaigns')
                                    <x-mary-button
                                        icon="o-trash"
                                        wire:click="removeDomain({{ $health->id }})"
                                        tooltip="Remove {{ $health->domain }}"
                                        aria-label="Remove {{ $health->domain }}"
                                        class="btn-xs btn-square btn-error text-white"
                                    />
                                @endcan
                            </div>
                        </div>

                        @if($editingSelectorId === $health->id)
                            <form wire:submit="saveDkimSelector({{ $health->id }})" class="mt-3 p-3 rounded-lg bg-base-200 flex flex-col sm:flex-row items-end gap-2">
                                <div class="flex-1 w-full">
                                    <x-mary-input
                                        wire:model="editingSelectorValue"
                                        label="DKIM Selector for {{ $health->domain }}"
                                        placeholder="Leave blank for auto-detect (default, google, selector1, k1, resend)"
                                        class="input-sm"
                                    />
                                </div>
                                <div class="flex gap-2">
                                    <x-mary-button type="submit" label="Save & Re-check" class="btn-primary text-white btn-sm" spinner="saveDkimSelector({{ $health->id }})" />
                                    <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" wire:click="cancelSelectorEditor" class="btn-ghost btn-sm" />
                                </div>
                            </form>
                        @endif

                        @if($isExpanded && $recommendations !== [])
                            <div class="mt-3 space-y-2.5 pl-0 lg:pl-16">
                                @foreach($recommendations as $rec)
                                    <div class="p-3 rounded-lg border border-base-300 bg-base-200/50 text-sm">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <div class="font-medium flex items-center gap-2">
                                                <span class="badge badge-outline badge-xs font-mono">{{ $rec['record_type'] ?? 'TXT' }}</span>
                                                <span>{{ $rec['title'] ?? 'DNS Recommendation' }}</span>
                                            </div>
                                            @if(! empty($rec['value']))
                                                <button
                                                    type="button"
                                                    x-data="{ copied: false }"
                                                    @click="navigator.clipboard?.writeText(@js($rec['value'])); copied = true; setTimeout(() => copied = false, 1500)"
                                                    class="btn btn-xs btn-ghost"
                                                    aria-label="Copy DNS value for {{ $rec['host'] ?? $health->domain }}"
                                                >
                                                    <span x-show="!copied">Copy value</span>
                                                    <span x-show="copied" x-cloak class="text-success">Copied</span>
                                                </button>
                                            @endif
                                        </div>
                                        @if(! empty($rec['summary']))
                                            <p class="text-xs text-base-content/70 mt-1">{{ $rec['summary'] }}</p>
                                        @endif
                                        <div class="mt-2 grid grid-cols-1 md:grid-cols-3 gap-2 font-mono text-xs bg-base-100 p-2 rounded border border-base-300">
                                            <div class="truncate">
                                                <span class="text-base-content/50">Host:</span> {{ $rec['host'] ?? $health->domain }}
                                            </div>
                                            <div class="md:col-span-2 break-all">
                                                <span class="text-base-content/50">Value:</span> {{ $rec['value'] ?? '' }}
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-mary-card>
</div>
