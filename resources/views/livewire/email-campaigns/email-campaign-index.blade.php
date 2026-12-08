<div class="crm-content">
    <x-mary-header title="{{ ucfirst(__('laravel-crm::lang.email_campaigns')) }}" subtitle="Deliverability Telemetry & Campaigns" progress-indicator>
        <x-slot:middle class="justify-end!">
            <x-mary-input placeholder="{{ ucfirst(__('laravel-crm::lang.email_campaigns')) }}..." wire:model.live.debounce="search" icon="o-magnifying-glass" clearable />
        </x-slot:middle>
        <x-slot:actions>
            <x-mary-select wire:model.live="status" :options="$statuses" placeholder="{{ ucfirst(__('laravel-crm::lang.status')) }}" placeholder-value="" />
            @can('view crm email-campaigns')
                <x-mary-button label="Mailboxes & Health" link="{{ route('laravel-crm.email-accounts.index') }}" icon="o-server-stack" class="btn-outline" responsive />
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.templates')) }}" link="{{ route('laravel-crm.email-templates.index') }}" icon="o-document-text" class="btn-outline" responsive />
            @endcan
            @can('create crm email-campaigns')
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.create')) }}" link="{{ route('laravel-crm.email-campaigns.create') }}" icon="o-plus" class="btn-primary text-white" responsive />
            @endcan
        </x-slot:actions>
    </x-mary-header>

    {{-- Top 4-Card Telemetry Strip --}}
    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-5" data-slot="email-telemetry">
        <div class="stats shadow bg-base-100 border border-base-200">
            <div class="stat">
                <div class="stat-title flex items-center justify-between gap-2">
                    <span>Connected Mailboxes</span>
                    @if($telemetry['circuit_broken_count'] > 0)
                        <x-mary-badge value="{{ $telemetry['circuit_broken_count'] }} Tripped" class="badge-error badge-sm text-white" />
                    @elseif($telemetry['active_mailboxes'] > 0)
                        <x-mary-badge value="Active" class="badge-success badge-sm text-white" />
                    @else
                        <x-mary-badge value="None" class="badge-neutral badge-sm text-white" />
                    @endif
                </div>
                <div class="stat-value text-2xl tabular-nums mt-1">
                    {{ number_format($telemetry['active_mailboxes']) }}
                    @if($telemetry['total_mailboxes'] > $telemetry['active_mailboxes'])
                        <span class="text-sm font-normal text-base-content/60">/ {{ number_format($telemetry['total_mailboxes']) }}</span>
                    @endif
                </div>
                <div class="stat-desc">
                    @if($telemetry['circuit_broken_count'] > 0)
                        {{ $telemetry['circuit_broken_count'] }} {{ \Illuminate\Support\Str::plural('mailbox', $telemetry['circuit_broken_count']) }} circuit-broken
                    @elseif($telemetry['total_mailboxes'] > 0)
                        Ready for campaign sending
                    @else
                        Using default app mailer
                    @endif
                </div>
            </div>
        </div>

        <div class="stats shadow bg-base-100 border border-base-200">
            <div class="stat">
                <div class="stat-title flex items-center justify-between gap-2">
                    <span>Avg Domain Health</span>
                    <x-mary-badge :value="$telemetry['domain_health_label']" class="{{ $telemetry['domain_health_badge_class'] }} badge-sm" />
                </div>
                <div class="stat-value text-2xl tabular-nums mt-1">
                    @if($telemetry['avg_domain_health_score'] !== null)
                        {{ $telemetry['avg_domain_health_score'] }}<span class="text-sm font-normal text-base-content/60">/100</span>
                    @else
                        —
                    @endif
                </div>
                <div class="stat-desc">
                    @if($telemetry['checked_domains_count'] > 0)
                        Across {{ $telemetry['checked_domains_count'] }} checked {{ \Illuminate\Support\Str::plural('domain', $telemetry['checked_domains_count']) }}
                    @else
                        No DNS health checks run yet
                    @endif
                </div>
            </div>
        </div>

        <x-mary-stat
            title="Today's Send Quota"
            value="{{ number_format($telemetry['sent_today']) }} / {{ number_format($telemetry['effective_daily_limit']) }}"
            description="Warmup-governed daily cap"
            icon="o-paper-airplane"
            class="border border-base-200 tabular-nums"
        />

        <x-mary-stat
            title="30-Day Open / Click"
            value="{{ number_format($telemetry['open_rate_30d'], 1) }}% / {{ number_format($telemetry['click_rate_30d'], 1) }}%"
            description="{{ number_format($telemetry['sent_30d']) }} sent in last 30 days"
            icon="o-chart-bar"
            class="border border-base-200 tabular-nums"
        />
    </div>

    {{-- Circuit Breaker Alert Banner --}}
    @if($telemetry['circuit_broken_count'] > 0)
        <div role="alert" class="alert alert-error mb-5 shadow" data-slot="email-circuit-breaker-alert">
            <x-mary-icon name="o-shield-exclamation" class="w-6 h-6 shrink-0" />
            <div class="flex-1">
                <h3 class="font-bold">
                    Circuit Breaker Tripped ({{ $telemetry['circuit_broken_count'] }} {{ \Illuminate\Support\Str::plural('mailbox', $telemetry['circuit_broken_count']) }})
                </h3>
                <div class="text-xs">
                    Reason: <span class="font-mono font-semibold">{{ $telemetry['circuit_broken_reason'] ?? 'delivery failure threshold reached' }}</span>
                    @if($telemetry['circuit_broken_at'])
                        · Tripped {{ $telemetry['circuit_broken_at']->diffForHumans() }}
                    @endif
                    — Sending from tripped mailboxes is paused automatically to protect domain reputation.
                </div>
            </div>
            <div>
                <x-mary-button
                    label="Review Mailboxes"
                    link="{{ route('laravel-crm.email-accounts.index') }}"
                    icon="o-wrench-screwdriver"
                    class="btn-sm btn-neutral text-white"
                />
            </div>
        </div>
    @endif

    {{-- Info Banner When No Mailboxes Are Connected --}}
    @if($telemetry['total_mailboxes'] === 0)
        <div role="alert" class="alert alert-info mb-5" data-slot="email-no-mailboxes-banner">
            <x-mary-icon name="o-information-circle" class="w-6 h-6 shrink-0" />
            <div class="flex-1 text-sm">
                No sending mailboxes are connected yet. Connect an SMTP, Resend, Postmark, Mailgun, SES, or Brevo mailbox to enable warmup caps, inbox rotation, and DNS health monitoring.
            </div>
            <div>
                <x-mary-button
                    label="Connect Mailbox"
                    link="{{ route('laravel-crm.email-accounts.index') }}"
                    icon="o-plus"
                    class="btn-sm btn-outline"
                />
            </div>
        </div>
    @endif

    <x-mary-card shadow>
        <x-mary-table :headers="$headers" :rows="$campaigns" with-pagination :sort-by="$sortBy" class="whitespace-nowrap">
            @scope('cell_status', $campaign)
                @php
                    $statusBadge = match ($campaign->status) {
                        'sent' => 'badge-success text-white',
                        'sending' => 'badge-info text-white',
                        'scheduled' => 'badge-primary text-white',
                        'failed' => 'badge-error text-white',
                        'cancelled' => 'badge-warning',
                        default => 'badge-neutral text-white',
                    };
                @endphp
                <x-mary-badge :value="ucfirst($campaign->status)" :class="$statusBadge" />
            @endscope
            @scope('cell_total_recipients', $campaign)
                <span class="tabular-nums font-medium">{{ number_format((int) $campaign->total_recipients) }}</span>
            @endscope
            @scope('cell_scheduled_at', $campaign)
                {{ $campaign->scheduled_at?->format('Y-m-d H:i') }}
            @endscope
            @scope('cell_sent_at', $campaign)
                {{ $campaign->sent_at?->format('Y-m-d H:i') }}
            @endscope
            @scope('actions', $campaign)
                <div class="flex gap-1 justify-end">
                    @can('view crm email-campaigns')
                        <x-mary-button icon="o-eye" link="{{ route('laravel-crm.email-campaigns.show', $campaign) }}" class="btn-sm btn-square btn-outline" />
                    @endcan
                    @can('edit crm email-campaigns')
                        @if($campaign->isEditable())
                            <x-mary-button icon="o-pencil-square" link="{{ route('laravel-crm.email-campaigns.edit', $campaign) }}" class="btn-sm btn-square btn-outline" />
                        @endif
                    @endcan
                    @can('delete crm email-campaigns')
                        <x-mary-button onclick="modalDeleteEmailCampaign{{ $campaign->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" />
                        <x-crm-delete-confirm model="emailCampaign" id="{{ $campaign->id }}" deleting="email campaign" />
                    @endcan
                </div>
            @endscope
        </x-mary-table>
    </x-mary-card>
</div>
