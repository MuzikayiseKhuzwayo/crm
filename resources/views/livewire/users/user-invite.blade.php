<div class="crm-content">
    {{-- HEADER --}}
    <x-mary-header title="{{ ucfirst(__('laravel-crm::lang.invite_user')) }}" class="mb-5" progress-indicator>

        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_users')) }}" link="{{ url(route('laravel-crm.users.index')) }}" icon="fas.angle-double-left" class="btn-sm" responsive />
        </x-slot:actions>
    </x-mary-header>

    @php
        $entitlements = app(\VentureDrake\LaravelCrm\Services\PlanEntitlementService::class);
        $seatUsage = $entitlements->seatUsage();
        $checkoutUrls = $entitlements->checkoutUrls();
    @endphp

    @if(! empty($seatUsage['limit']))
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-base-300 bg-base-100 px-4 py-3 text-sm">
            <span class="font-medium text-base-content/80">Team Seats ({{ ucfirst((string) ($seatUsage['tier'] ?? 'plan')) }})</span>
            <span class="badge {{ $seatUsage['allowed'] ? 'badge-neutral' : 'badge-warning' }} tabular-nums font-semibold">
                {{ $seatUsage['used'] }} / {{ $seatUsage['limit'] }} seats used
            </span>
        </div>
    @endif

    @if(! $seatUsage['allowed'])
        <div class="mb-4 rounded-xl border border-warning/40 bg-warning/10 p-4 space-y-3">
            <div class="text-sm">
                <p class="font-semibold">Team Seat Limit Reached</p>
                <p class="opacity-90 mt-0.5">{{ $seatUsage['reason'] }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if(($seatUsage['tier'] ?? null) === 'ignition' && ! empty($checkoutUrls['velocity_upgrade']))
                    <a href="{{ $checkoutUrls['velocity_upgrade'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-primary text-white">
                        Upgrade to Velocity (8 Seats)
                    </a>
                @endif
                @if(! empty($checkoutUrls['seat_addon']))
                    <a href="{{ $checkoutUrls['seat_addon'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline">
                        Add +2 Seats / Month
                    </a>
                @endif
            </div>
        </div>
    @endif

    <x-mary-form wire:submit="save">
        <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.details')) }}" separator>
            <div class="grid gap-3">
                <x-mary-input wire:model="email" label="{{ ucfirst(__('laravel-crm::lang.email')) }}" type="email" />
                <x-mary-select wire:model="role_id" :options="$roles" label="{{ ucfirst(__('laravel-crm::lang.CRM_role')) }}" />
            </div>
        </x-mary-card>

        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" class="btn" link="{{ url(route('laravel-crm.users.index')) }}" />
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.send_invite')) }}" class="btn-primary text-white" type="submit" spinner="save" />
        </x-slot:actions>
    </x-mary-form>
</div>
