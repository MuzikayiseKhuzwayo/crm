<x-crm::app-layout title="{{ __('Create enterprise') }}">
    <div class="crm-content">
        <x-mary-header
            title="{{ __('Create enterprise') }}"
            subtitle="{{ __('Create a new enterprise to collaborate with others') }}"
            class="mb-5"
        />

        <div class="max-w-xl space-y-4">
            @php
                $usage = $enterpriseUsage ?? ['used' => 0, 'limit' => null, 'allowed' => true, 'reason' => null, 'tier' => null];
                $urls = $checkoutUrls ?? ['enterprise_addon' => '', 'velocity_upgrade' => ''];
            @endphp

            @if(! empty($usage['limit']))
                <div class="flex items-center justify-between rounded-xl border border-base-300 bg-base-100 px-4 py-3 text-sm">
                    <span class="font-medium text-base-content/80">Enterprise Workspaces</span>
                    <span class="badge {{ $usage['allowed'] ? 'badge-neutral' : 'badge-warning' }} tabular-nums font-semibold">
                        {{ $usage['used'] }} / {{ $usage['limit'] }} used
                    </span>
                </div>
            @endif

            @if(! $usage['allowed'])
                <x-mary-card>
                    <div class="space-y-4">
                        <div class="alert alert-warning">
                            <x-mary-icon name="o-lock-closed" class="w-5 h-5 shrink-0" />
                            <div class="text-sm">
                                <p class="font-semibold">Additional Enterprise Slot Required</p>
                                <p class="opacity-90 mt-0.5">{{ $usage['reason'] }}</p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-3 pt-1">
                            @if(! empty($urls['enterprise_addon']))
                                <a href="{{ $urls['enterprise_addon'] }}" target="_blank" rel="noopener" class="btn btn-primary text-white">
                                    Unlock Additional Enterprise (One-Time)
                                </a>
                            @endif
                            <x-mary-button
                                label="{{ __('Back to dashboard') }}"
                                link="{{ url(route('laravel-crm.dashboard')) }}"
                                class="btn"
                            />
                        </div>
                    </div>
                </x-mary-card>
            @else
                <x-mary-card>
                    <form method="POST" action="{{ route('laravel-crm.host-teams.store') }}" class="space-y-4">
                        @csrf

                        @error('enterprise_limit')
                            <p class="text-error text-sm">{{ $message }}</p>
                        @enderror

                        <x-mary-input
                            label="{{ __('Name') }}"
                            name="name"
                            value="{{ old('name') }}"
                            required
                            autofocus
                        />

                        @error('name')
                            <p class="text-error text-sm">{{ $message }}</p>
                        @enderror

                        <div class="flex items-center gap-3 pt-2">
                            <x-mary-button
                                label="{{ __('Cancel') }}"
                                link="{{ url(route('laravel-crm.dashboard')) }}"
                                class="btn"
                            />
                            <x-mary-button
                                label="{{ __('Create enterprise') }}"
                                class="btn-primary text-white"
                                type="submit"
                            />
                        </div>
                    </form>
                </x-mary-card>
            @endif
        </div>
    </div>
</x-crm::app-layout>
