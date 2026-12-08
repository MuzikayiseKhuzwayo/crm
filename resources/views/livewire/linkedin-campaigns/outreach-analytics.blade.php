@php
    $enrolledBase = max(1, (int) ($funnel['enrolled'] ?? 0));
    $funnelSteps = [
        [
            'key' => 'enrolled',
            'label' => 'Enrolled',
            'count' => (int) ($funnel['enrolled'] ?? 0),
            'sub' => '100.0% of cohort',
            'pct' => (int) ($funnel['enrolled'] ?? 0) > 0 ? 100 : 0,
            'tone' => 'bg-base-content/70',
        ],
        [
            'key' => 'contacted',
            'label' => 'Contacted',
            'count' => (int) ($funnel['contacted'] ?? 0),
            'sub' => number_format((float) ($rates['contact_rate_pct'] ?? 0), 1).'% of enrolled',
            'pct' => min(100, (int) round(((int) ($funnel['contacted'] ?? 0) / $enrolledBase) * 100)),
            'tone' => 'bg-primary',
        ],
        [
            'key' => 'connected_or_opened',
            'label' => 'Connected / Opened',
            'count' => (int) ($funnel['connected_or_opened'] ?? 0),
            'sub' => number_format((float) ($rates['connection_or_open_rate_pct'] ?? 0), 1).'% of contacted',
            'pct' => min(100, (int) round(((int) ($funnel['connected_or_opened'] ?? 0) / $enrolledBase) * 100)),
            'tone' => 'bg-info',
        ],
        [
            'key' => 'replied',
            'label' => 'Replied',
            'count' => (int) ($funnel['replied'] ?? 0),
            'sub' => number_format((float) ($rates['reply_rate_pct'] ?? 0), 1).'% of contacted',
            'pct' => min(100, (int) round(((int) ($funnel['replied'] ?? 0) / $enrolledBase) * 100)),
            'tone' => 'bg-secondary',
        ],
        [
            'key' => 'positive_or_qualified',
            'label' => 'Positive / Qualified',
            'count' => (int) ($funnel['positive_or_qualified'] ?? 0),
            'sub' => number_format((float) ($rates['positive_reply_rate_pct'] ?? 0), 1).'% of replies',
            'pct' => min(100, (int) round(((int) ($funnel['positive_or_qualified'] ?? 0) / $enrolledBase) * 100)),
            'tone' => 'bg-accent',
        ],
        [
            'key' => 'meetings_booked',
            'label' => 'Meetings Booked',
            'count' => (int) ($funnel['meetings_booked'] ?? 0),
            'sub' => number_format((float) ($rates['booking_rate_of_contacted_pct'] ?? 0), 1).'% of contacted',
            'pct' => min(100, (int) round(((int) ($funnel['meetings_booked'] ?? 0) / $enrolledBase) * 100)),
            'tone' => 'bg-success',
        ],
    ];
@endphp

<div class="{{ $compact ? 'mb-5' : 'crm-content' }}" data-slot="outreach-analytics">
    @if(! $compact)
        <x-mary-header title="Outreach Performance & Conversion Analytics" subtitle="Live response rates, meeting booking conversion, and sovereign AI telemetry" progress-indicator>
            <x-slot:actions>
                {{-- AI Provider Switcher (Internal Sovereign AI vs Gemini Cloud) --}}
                <div role="group" aria-label="AI provider mode" class="join" data-slot="ai-provider-switch">
                    <button
                        type="button"
                        wire:click="setAiProvider('local_openai')"
                        aria-pressed="{{ $aiEngine['provider'] === 'local_openai' ? 'true' : 'false' }}"
                        class="btn btn-sm join-item {{ $aiEngine['provider'] === 'local_openai' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                    >
                        Internal AI
                    </button>
                    <button
                        type="button"
                        wire:click="setAiProvider('gemini')"
                        aria-pressed="{{ $aiEngine['provider'] === 'gemini' ? 'true' : 'false' }}"
                        class="btn btn-sm join-item {{ $aiEngine['provider'] === 'gemini' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                    >
                        Gemini
                    </button>
                </div>

                {{-- Sovereign AI Engine Status Pill --}}
                <div
                    data-slot="sovereign-ai-pill"
                    class="inline-flex items-center gap-2 rounded-full border border-base-300 bg-base-100 px-3 py-1.5 text-xs font-medium text-base-content"
                    title="Provider: {{ $aiEngine['provider'] }} · Model: {{ $aiEngine['model'] }}"
                >
                    <span class="relative flex h-2 w-2 shrink-0" aria-hidden="true">
                        @if($aiEngine['reachable'])
                            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-success opacity-60 motion-reduce:hidden"></span>
                            <span class="relative inline-flex h-2 w-2 rounded-full bg-success"></span>
                        @else
                            <span class="relative inline-flex h-2 w-2 rounded-full bg-error"></span>
                        @endif
                    </span>
                    <span class="font-semibold">{{ $aiEngine['display_name'] }}</span>
                    <span class="text-base-content/40" aria-hidden="true">·</span>
                    <span class="tabular-nums text-base-content/80">
                        @if($aiEngine['reachable'] && $aiEngine['latency_ms'] !== null)
                            {{ $aiEngine['latency_ms'] }} ms
                        @elseif($aiEngine['reachable'])
                            Online
                        @else
                            Offline
                        @endif
                    </span>
                    @if($aiEngine['zero_leakage'])
                        <span class="badge badge-success badge-xs font-medium">Zero-Leakage</span>
                    @else
                        <span class="badge badge-info badge-xs font-medium">Cloud</span>
                    @endif
                </div>

                <x-mary-button
                    label="Campaigns"
                    link="{{ route('laravel-crm.linkedin-campaigns.index') }}"
                    icon="o-arrow-left"
                    class="btn-sm btn-outline"
                    responsive
                />
            </x-slot:actions>
        </x-mary-header>

        {{-- Pinned Filter Bar --}}
        <div
            data-slot="controls"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-base-300 bg-base-100 px-4 py-3 mb-5"
        >
            <div class="flex flex-wrap items-center gap-3">
                <div role="group" aria-label="Date range filter" class="join">
                    @foreach($rangeOptions as $opt)
                        <button
                            type="button"
                            wire:click="setRange('{{ $opt['id'] }}')"
                            aria-pressed="{{ $range === $opt['id'] ? 'true' : 'false' }}"
                            class="btn btn-sm join-item {{ $range === $opt['id'] ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                        >
                            {{ $opt['label'] }}
                        </button>
                    @endforeach
                </div>

                <div role="group" aria-label="Campaign status filter" class="join" data-slot="campaign-status-filter">
                    @foreach($statusOptions as $opt)
                        <button
                            type="button"
                            wire:click="setCampaignStatus('{{ $opt['id'] }}')"
                            aria-pressed="{{ $campaignStatus === $opt['id'] ? 'true' : 'false' }}"
                            class="btn btn-sm join-item {{ $campaignStatus === $opt['id'] ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                        >
                            {{ $opt['label'] }}
                        </button>
                    @endforeach
                </div>

                <div class="w-44">
                    <x-mary-select
                        wire:model.live="platform"
                        :options="$platformOptions"
                        placeholder="All Platforms"
                        placeholder-value=""
                        aria-label="Filter by platform"
                        class="select-sm"
                    />
                </div>

                <div class="w-60">
                    <x-mary-select
                        wire:model.live="campaignId"
                        :options="$campaignOptions"
                        placeholder="All Campaigns"
                        placeholder-value=""
                        aria-label="Filter by campaign"
                        class="select-sm"
                    />
                </div>
            </div>

            @if($range !== 'all' || $platform !== '' || $campaignId !== '' || $campaignStatus !== '')
                <button
                    type="button"
                    wire:click="resetFilters"
                    class="btn btn-sm btn-ghost text-base-content/80"
                >
                    Reset filters
                </button>
            @endif
        </div>
    @else
        {{-- Compact Embedded Header inside LinkedinCampaignIndex --}}
        <div class="rounded-xl border border-base-300 bg-base-100 p-4">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <div>
                    <h2 class="text-base font-semibold text-base-content">Conversion &amp; Booking Performance</h2>
                    <p class="text-xs text-base-content/75">Live team-scoped funnel across outreach campaigns</p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div role="group" aria-label="AI provider mode" class="join" data-slot="ai-provider-switch">
                        <button
                            type="button"
                            wire:click="setAiProvider('local_openai')"
                            aria-pressed="{{ $aiEngine['provider'] === 'local_openai' ? 'true' : 'false' }}"
                            class="btn btn-xs join-item {{ $aiEngine['provider'] === 'local_openai' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                        >
                            Internal AI
                        </button>
                        <button
                            type="button"
                            wire:click="setAiProvider('gemini')"
                            aria-pressed="{{ $aiEngine['provider'] === 'gemini' ? 'true' : 'false' }}"
                            class="btn btn-xs join-item {{ $aiEngine['provider'] === 'gemini' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                        >
                            Gemini
                        </button>
                    </div>

                    <div
                        data-slot="sovereign-ai-pill"
                        class="inline-flex items-center gap-2 rounded-full border border-base-300 bg-base-200/60 px-3 py-1 text-xs font-medium text-base-content"
                        title="Provider: {{ $aiEngine['provider'] }} · Model: {{ $aiEngine['model'] }}"
                    >
                        <span class="inline-flex h-2 w-2 rounded-full {{ $aiEngine['reachable'] ? 'bg-success' : 'bg-error' }}" aria-hidden="true"></span>
                        <span class="font-semibold">{{ $aiEngine['display_name'] }}</span>
                        <span class="tabular-nums text-base-content/75">
                            {{ $aiEngine['reachable'] && $aiEngine['latency_ms'] !== null ? $aiEngine['latency_ms'].' ms' : ($aiEngine['reachable'] ? 'Online' : 'Offline') }}
                        </span>
                        @if($aiEngine['zero_leakage'])
                            <span class="badge badge-success badge-xs font-medium">Zero-Leakage</span>
                        @else
                            <span class="badge badge-info badge-xs font-medium">Cloud</span>
                        @endif
                    </div>

                    <div role="group" aria-label="Date range filter" class="join">
                        @foreach($rangeOptions as $opt)
                            <button
                                type="button"
                                wire:click="setRange('{{ $opt['id'] }}')"
                                aria-pressed="{{ $range === $opt['id'] ? 'true' : 'false' }}"
                                class="btn btn-xs join-item {{ $range === $opt['id'] ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                            >
                                {{ $opt['label'] }}
                            </button>
                        @endforeach
                    </div>

                    <a
                        href="{{ route('laravel-crm.outreach-analytics.index') }}"
                        class="btn btn-xs btn-outline border-base-300"
                    >
                        Full Analytics
                    </a>
                </div>
            </div>
    @endif

    {{-- Primary Conversion Rates Row --}}
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-5">
        <div class="rounded-xl border border-base-300 bg-base-100 p-4">
            <div class="text-xs font-medium text-base-content/75">Reply Rate</div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-base-content">
                {{ number_format((float) $rates['reply_rate_pct'], 1) }}%
            </div>
            <div class="mt-1 text-xs tabular-nums text-base-content/70">
                {{ number_format($funnel['replied']) }} replied / {{ number_format($funnel['contacted']) }} contacted
            </div>
        </div>

        <div class="rounded-xl border border-base-300 bg-base-100 p-4">
            <div class="text-xs font-medium text-base-content/75">Positive Reply Rate</div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-base-content">
                {{ number_format((float) $rates['positive_reply_rate_pct'], 1) }}%
            </div>
            <div class="mt-1 text-xs tabular-nums text-base-content/70">
                {{ number_format($funnel['positive_or_qualified']) }} qualified / {{ number_format($funnel['replied']) }} replies
            </div>
        </div>

        <div class="rounded-xl border border-base-300 bg-base-100 p-4">
            <div class="text-xs font-medium text-base-content/75">Meeting Booking Rate</div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-emerald-700 [[data-theme=dark]_&]:text-emerald-400">
                {{ number_format((float) $rates['booking_rate_of_contacted_pct'], 1) }}%
            </div>
            <div class="mt-1 text-xs tabular-nums text-base-content/70">
                {{ number_format($funnel['meetings_booked']) }} booked · {{ number_format((float) $rates['booking_rate_of_replied_pct'], 1) }}% of replies
            </div>
        </div>

        <div class="rounded-xl border border-base-300 bg-base-100 p-4">
            <div class="text-xs font-medium text-base-content/75">Connection / Open Rate</div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-base-content">
                {{ number_format((float) $rates['connection_or_open_rate_pct'], 1) }}%
            </div>
            <div class="mt-1 text-xs tabular-nums text-base-content/70">
                {{ number_format((float) $rates['contact_rate_pct'], 1) }}% contacted ({{ number_format($funnel['enrolled']) }} enrolled)
            </div>
        </div>

        <div class="rounded-xl border border-base-300 bg-base-100 p-4 col-span-2 lg:col-span-1">
            <div class="text-xs font-medium text-base-content/75">Median Time to Reply</div>
            <div class="mt-1 text-2xl font-semibold tabular-nums text-base-content">
                {{ $rates['median_time_to_reply_label'] }}
            </div>
            <div class="mt-1 text-xs text-base-content/70">
                First touch to inbound reply
            </div>
        </div>
    </div>

    {{-- 6-Stage Conversion Funnel --}}
    <div class="rounded-xl border border-base-300 bg-base-100 p-4 {{ $compact ? '' : 'mb-5' }}" data-slot="conversion-funnel">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-base-content">End-to-End Conversion Funnel</h3>
            <span class="text-xs tabular-nums text-base-content/70">
                {{ number_format($funnel['enrolled']) }} total enrolled
            </span>
        </div>

        <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-6 gap-3">
            @foreach($funnelSteps as $step)
                <div class="rounded-lg border border-base-200 bg-base-200/40 p-3">
                    <div class="text-xs font-medium text-base-content/75">{{ $step['label'] }}</div>
                    <div class="mt-1 text-xl font-semibold tabular-nums text-base-content">
                        {{ number_format($step['count']) }}
                    </div>
                    <div class="mt-2 h-1.5 w-full rounded-full bg-base-300 overflow-hidden" aria-hidden="true">
                        <div class="h-full rounded-full {{ $step['tone'] }}" style="width: {{ $step['pct'] }}%"></div>
                    </div>
                    <div class="mt-1.5 text-xs tabular-nums text-base-content/70">
                        {{ $step['sub'] }}
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    @if($compact)
        </div>
    @else
        {{-- Visual Performance Charts --}}
        <div class="grid grid-cols-1 gap-5 mb-5">
            {{-- Daily Outreach Trend --}}
            <div class="rounded-xl border border-base-300 bg-base-100 p-4" data-slot="daily-trend-chart">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                    <div>
                        <h3 class="text-sm font-semibold text-base-content">Daily Outreach Trend</h3>
                        <p class="text-xs text-base-content/70">Daily connects, acceptances, DMs sent, and replies over the selected window</p>
                    </div>
                </div>
                <div class="h-72">
                    @if($hasTrendData)
                        <x-mary-chart wire:model="dailyTrendChart" class="!h-full" />
                    @else
                        <div class="h-full flex items-center justify-center rounded-lg border border-dashed border-base-300 text-sm text-base-content/70">
                            No outreach events recorded in this filter window yet.
                        </div>
                    @endif
                </div>
            </div>

            {{-- Campaign Comparison & Sequence Step Attribution --}}
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                <div class="rounded-xl border border-base-300 bg-base-100 p-4" data-slot="campaign-comparison-chart">
                    <div class="mb-3">
                        <h3 class="text-sm font-semibold text-base-content">Campaign Conversion Comparison</h3>
                        <p class="text-xs text-base-content/70">Accept / Open % vs Reply % across top active &amp; contacted campaigns</p>
                    </div>
                    <div class="h-72">
                        @if($hasComparisonData)
                            <x-mary-chart wire:model="campaignComparisonChart" class="!h-full" />
                        @else
                            <div class="h-full flex items-center justify-center rounded-lg border border-dashed border-base-300 text-sm text-base-content/70">
                                No contacted campaigns to compare for the current filters.
                            </div>
                        @endif
                    </div>
                </div>

                <div class="rounded-xl border border-base-300 bg-base-100 p-4" data-slot="step-attribution-chart">
                    <div class="mb-3">
                        <h3 class="text-sm font-semibold text-base-content">Sequence Step Attribution</h3>
                        <p class="text-xs text-base-content/70">Touches sent vs replies generated by sequence step</p>
                    </div>
                    <div class="h-72">
                        @if($hasStepData)
                            <x-mary-chart wire:model="stepAttributionChart" class="!h-full" />
                        @else
                            <div class="h-full flex items-center justify-center rounded-lg border border-dashed border-base-300 text-sm text-base-content/70">
                                No step-level outreach events recorded for the current filters.
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- Full-Page Breakdown Tables --}}
        <div class="grid grid-cols-1 gap-5">
            {{-- By Platform Breakdown --}}
            <div class="rounded-xl border border-base-300 bg-base-100 overflow-hidden" data-slot="platform-breakdown">
                <div class="flex items-center justify-between px-4 py-3 border-b border-base-200">
                    <div>
                        <h3 class="text-sm font-semibold text-base-content">Performance by Platform</h3>
                        <p class="text-xs text-base-content/70">Omni-channel conversion across social and email</p>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="table table-sm w-full">
                        <thead>
                            <tr class="text-xs text-base-content/75 border-b border-base-200">
                                <th>Platform</th>
                                <th class="text-right">Enrolled</th>
                                <th class="text-right">Contacted</th>
                                <th class="text-right">Conn / Open</th>
                                <th class="text-right">Replied</th>
                                <th class="text-right">Reply %</th>
                                <th class="text-right">Positive %</th>
                                <th class="text-right">Booked</th>
                                <th class="text-right">Book / Contact %</th>
                                <th class="text-right">Book / Reply %</th>
                                <th class="text-right">Median Reply</th>
                            </tr>
                        </thead>
                        <tbody class="tabular-nums">
                            @foreach($byPlatform as $row)
                                @php
                                    $platformBadge = match ($row['platform']) {
                                        'skool' => 'bg-purple-700 text-white border-purple-700',
                                        'x' => 'bg-slate-800 text-white border-slate-800',
                                        'instagram' => 'bg-pink-700 text-white border-pink-700',
                                        'facebook' => 'bg-blue-700 text-white border-blue-700',
                                        'email' => 'badge-warning',
                                        default => 'bg-sky-700 text-white border-sky-700',
                                    };
                                @endphp
                                <tr class="hover:bg-base-200/40">
                                    <td>
                                        <span class="badge badge-sm {{ $platformBadge }}">{{ $row['label'] }}</span>
                                    </td>
                                    <td class="text-right font-medium">{{ number_format($row['enrolled']) }}</td>
                                    <td class="text-right">{{ number_format($row['contacted']) }}</td>
                                    <td class="text-right">
                                        {{ number_format($row['connected_or_opened']) }}
                                        <span class="text-xs text-base-content/65">({{ number_format((float) $row['connection_or_open_rate_pct'], 1) }}%)</span>
                                    </td>
                                    <td class="text-right">{{ number_format($row['replied']) }}</td>
                                    <td class="text-right font-medium">{{ number_format((float) $row['reply_rate_pct'], 1) }}%</td>
                                    <td class="text-right">{{ number_format((float) $row['positive_reply_rate_pct'], 1) }}%</td>
                                    <td class="text-right font-semibold {{ $row['meetings_booked'] > 0 ? 'text-emerald-700 [[data-theme=dark]_&]:text-emerald-400' : '' }}">
                                        {{ number_format($row['meetings_booked']) }}
                                    </td>
                                    <td class="text-right font-medium">{{ number_format((float) $row['booking_rate_of_contacted_pct'], 1) }}%</td>
                                    <td class="text-right">{{ number_format((float) $row['booking_rate_of_replied_pct'], 1) }}%</td>
                                    <td class="text-right text-base-content/80">{{ $row['median_time_to_reply_label'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- By Campaign Breakdown --}}
            <div class="rounded-xl border border-base-300 bg-base-100 overflow-hidden" data-slot="campaign-breakdown">
                <div class="flex items-center justify-between px-4 py-3 border-b border-base-200">
                    <div>
                        <h3 class="text-sm font-semibold text-base-content">Performance by Campaign</h3>
                        <p class="text-xs text-base-content/70">Ranked by meetings booked and reply volume</p>
                    </div>
                    <span class="text-xs tabular-nums text-base-content/70">
                        {{ count($byCampaign) }} {{ \Illuminate\Support\Str::plural('campaign', count($byCampaign)) }}
                    </span>
                </div>

                @if(empty($byCampaign))
                    <div class="p-8 text-center text-sm text-base-content/70">
                        No campaign recipient activity matches the current filter window.
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="table table-sm w-full">
                            <thead>
                                <tr class="text-xs text-base-content/75 border-b border-base-200">
                                    <th>Campaign</th>
                                    <th>Status</th>
                                    <th>Platform</th>
                                    <th class="text-right">Enrolled</th>
                                    <th class="text-right">Contacted</th>
                                    <th class="text-right">Conn / Open</th>
                                    <th class="text-right">Replied</th>
                                    <th class="text-right">Reply %</th>
                                    <th class="text-right">Positive %</th>
                                    <th class="text-right">Booked</th>
                                    <th class="text-right">Book / Contact %</th>
                                    <th class="text-right">Book / Reply %</th>
                                    <th class="text-right">Median Reply</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                @foreach($byCampaign as $row)
                                    @php
                                        $platformBadge = match ($row['platform']) {
                                            'skool' => 'bg-purple-700 text-white border-purple-700',
                                            'x' => 'bg-slate-800 text-white border-slate-800',
                                            'instagram' => 'bg-pink-700 text-white border-pink-700',
                                            'facebook' => 'bg-blue-700 text-white border-blue-700',
                                            'email' => 'bg-amber-700 text-white border-amber-700',
                                            default => 'bg-sky-700 text-white border-sky-700',
                                        };
                                        $campaignRowStatus = strtolower((string) ($row['status'] ?? 'draft'));
                                        $statusBadge = match ($campaignRowStatus) {
                                            'active' => 'bg-emerald-700 text-white border-emerald-700',
                                            'paused' => 'bg-amber-700 text-white border-amber-700',
                                            'circuit_broken' => 'bg-red-700 text-white border-red-700',
                                            'completed' => 'bg-sky-700 text-white border-sky-700',
                                            default => 'bg-slate-600 text-white border-slate-600',
                                        };
                                    @endphp
                                    <tr class="hover:bg-base-200/40">
                                        <td class="font-medium">
                                            @if(($row['source_type'] ?? 'social') === 'social' && ! empty($row['id']))
                                                <a
                                                    href="{{ route('laravel-crm.linkedin-campaigns.show', $row['id']) }}"
                                                    class="link link-hover text-base-content"
                                                >
                                                    {{ $row['name'] }}
                                                </a>
                                            @else
                                                <span>{{ $row['name'] }}</span>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="badge badge-sm {{ $statusBadge }}">{{ ucwords(str_replace('_', ' ', $campaignRowStatus)) }}</span>
                                        </td>
                                        <td>
                                            <span class="badge badge-sm {{ $platformBadge }}">{{ strtoupper($row['platform']) }}</span>
                                        </td>
                                        <td class="text-right font-medium">{{ number_format($row['enrolled']) }}</td>
                                        <td class="text-right">{{ number_format($row['contacted']) }}</td>
                                        <td class="text-right">
                                            {{ number_format($row['connected_or_opened']) }}
                                            <span class="text-xs text-base-content/65">({{ number_format((float) $row['connection_or_open_rate_pct'], 1) }}%)</span>
                                        </td>
                                        <td class="text-right">{{ number_format($row['replied']) }}</td>
                                        <td class="text-right font-medium">{{ number_format((float) $row['reply_rate_pct'], 1) }}%</td>
                                        <td class="text-right">{{ number_format((float) $row['positive_reply_rate_pct'], 1) }}%</td>
                                        <td class="text-right font-semibold {{ $row['meetings_booked'] > 0 ? 'text-emerald-700 [[data-theme=dark]_&]:text-emerald-400' : '' }}">
                                            {{ number_format($row['meetings_booked']) }}
                                        </td>
                                        <td class="text-right font-medium">{{ number_format((float) $row['booking_rate_of_contacted_pct'], 1) }}%</td>
                                        <td class="text-right">{{ number_format((float) $row['booking_rate_of_replied_pct'], 1) }}%</td>
                                        <td class="text-right text-base-content/80">{{ $row['median_time_to_reply_label'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            {{-- Graduated Autonomy & Inbound Reply Queue --}}
            @php
                $autonomyMode = strtoupper((string) ($replyAutonomy['autonomy_mode'] ?? 'hitl'));
                $approvalRate = (float) ($replyAutonomy['unedited_approval_rate'] ?? 0);
                $unlockTarget = (float) ($replyAutonomy['unlock_threshold_percent'] ?? 95.0);
                $autonomyUnlocked = (bool) ($replyAutonomy['autonomy_unlocked'] ?? false);
                $reviewedTotal = (int) ($replyAutonomy['reviewed_total'] ?? 0);
                $progressPct = $unlockTarget > 0 ? min(100, (int) round(($approvalRate / $unlockTarget) * 100)) : 0;
            @endphp
            <div class="rounded-xl border border-base-300 bg-base-100 overflow-hidden" data-slot="reply-autonomy-panel">
                <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-b border-base-200">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-sm font-semibold text-base-content">Graduated Autonomy &amp; Reply Queue</h3>
                        <span class="badge badge-sm {{ $autonomyMode === 'AUTONOMOUS' ? 'bg-indigo-700 text-white border-indigo-700' : 'bg-slate-700 text-white border-slate-700' }}">
                            Mode: {{ $autonomyMode }}
                        </span>
                        @if($autonomyUnlocked)
                            <span class="badge badge-sm bg-emerald-700 text-white border-emerald-700">Autonomy Unlocked</span>
                        @else
                            <span class="badge badge-sm badge-outline border-base-content/40 text-base-content">Locked · Target {{ number_format($unlockTarget, 1) }}%</span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <div role="group" aria-label="Reply autonomy mode" class="join" data-slot="autonomy-mode-switch">
                            <button
                                type="button"
                                wire:click="setAutonomyMode('hitl')"
                                aria-pressed="{{ $autonomyMode === 'HITL' ? 'true' : 'false' }}"
                                class="btn btn-xs join-item {{ $autonomyMode === 'HITL' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                            >
                                HITL
                            </button>
                            <button
                                type="button"
                                wire:click="setAutonomyMode('autonomous')"
                                aria-pressed="{{ $autonomyMode === 'AUTONOMOUS' ? 'true' : 'false' }}"
                                @if(! $autonomyUnlocked) disabled aria-disabled="true" title="Unlocks once unedited approval reaches {{ number_format($unlockTarget, 1) }}%" @endif
                                class="btn btn-xs join-item {{ $autonomyMode === 'AUTONOMOUS' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                            >
                                Autonomous
                            </button>
                        </div>

                        <div role="group" aria-label="Reply draft filter" class="join">
                            <button
                                type="button"
                                wire:click="setReplyFilter('actionable')"
                                aria-pressed="{{ $replyFilter === 'actionable' ? 'true' : 'false' }}"
                                class="btn btn-xs join-item {{ $replyFilter === 'actionable' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                            >
                                Needs Review
                            </button>
                            <button
                                type="button"
                                wire:click="setReplyFilter('all')"
                                aria-pressed="{{ $replyFilter === 'all' ? 'true' : 'false' }}"
                                class="btn btn-xs join-item {{ $replyFilter === 'all' ? 'bg-base-content text-base-100 border-base-content hover:bg-base-content/90' : 'btn-outline border-base-300' }}"
                            >
                                All Drafts
                            </button>
                        </div>
                    </div>
                </div>

                {{-- Autonomy Progress Bar & Counters --}}
                <div class="px-4 py-3 border-b border-base-200 bg-base-200/30">
                    <div class="flex flex-wrap items-baseline justify-between gap-2 mb-1.5">
                        <span class="text-xs font-medium text-base-content/80">
                            Unedited Approval Rate (toward {{ number_format($unlockTarget, 1) }}% unlock gate)
                        </span>
                        <span class="text-sm font-semibold tabular-nums text-base-content">
                            {{ number_format($approvalRate, 1) }}%
                            <span class="text-xs font-normal text-base-content/65">
                                ({{ number_format((int) ($replyAutonomy['approved_count'] ?? 0)) }} / {{ number_format($reviewedTotal) }} reviewed)
                            </span>
                        </span>
                    </div>
                    <div class="w-full h-2 rounded-full bg-base-300 overflow-hidden" role="progressbar" aria-valuenow="{{ (int) round($approvalRate) }}" aria-valuemin="0" aria-valuemax="100" aria-label="Unedited approval rate progress">
                        <div class="h-full rounded-full {{ $autonomyUnlocked ? 'bg-success' : 'bg-primary' }}" style="width: {{ $progressPct }}%"></div>
                    </div>
                    <div class="mt-2.5 flex flex-wrap gap-x-4 gap-y-1 text-xs tabular-nums text-base-content/75">
                        <span>Pending HITL: <strong class="text-base-content">{{ number_format((int) ($replyAutonomy['pending_hitl_count'] ?? 0)) }}</strong></span>
                        <span>Approved: <strong class="text-base-content">{{ number_format((int) ($replyAutonomy['approved_count'] ?? 0)) }}</strong></span>
                        <span>Edited: <strong class="text-base-content">{{ number_format((int) ($replyAutonomy['edited_approved_count'] ?? 0)) }}</strong></span>
                        <span>Escalated: <strong class="text-base-content">{{ number_format((int) ($replyAutonomy['escalated_count'] ?? 0)) }}</strong></span>
                        <span>Auto-Queued: <strong class="text-base-content">{{ number_format((int) ($replyAutonomy['auto_queued_count'] ?? 0)) }}</strong></span>
                        <span>Sent: <strong class="text-base-content">{{ number_format((int) ($replyAutonomy['sent_count'] ?? 0)) }}</strong></span>
                    </div>
                </div>

                {{-- Reply Draft Queue --}}
                @if($replyDrafts->isEmpty())
                    <div class="p-6 text-center text-sm text-base-content/70">
                        {{ $replyFilter === 'actionable' ? 'No pending or escalated reply drafts awaiting review.' : 'No triaged reply drafts recorded yet.' }}
                    </div>
                @else
                    <div class="divide-y divide-base-200">
                        @foreach($replyDrafts as $draft)
                            @php
                                $prospectName = trim((string) ($draft->recipient?->person?->name ?? $draft->lead?->person?->name ?? $draft->recipient?->resolvedNormalizedHandle() ?? "Recipient #{$draft->recipient_id}"));
                                $confidencePct = round(((float) $draft->confidence) * 100, 1);
                                $isActionable = in_array($draft->status, [
                                    \VentureDrake\LaravelCrm\Models\OutreachReplyDraft::STATUS_PENDING_HITL,
                                    \VentureDrake\LaravelCrm\Models\OutreachReplyDraft::STATUS_ESCALATED,
                                ], true);
                                $intentBadge = match ($draft->intent) {
                                    'INTERESTED' => 'badge-success',
                                    'QUESTION', 'REFERRAL' => 'badge-info',
                                    'OBJECTION' => 'badge-warning',
                                    'UNSUBSCRIBE' => 'badge-error',
                                    default => 'badge-ghost',
                                };
                            @endphp
                            <div class="p-4 space-y-3" wire:key="reply-draft-{{ $draft->id }}">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium text-sm text-base-content">{{ $prospectName }}</span>
                                        <span class="badge badge-xs badge-outline">{{ strtoupper((string) $draft->platform) }}</span>
                                        <span class="badge badge-xs {{ $intentBadge }}">{{ $draft->intent }}</span>
                                        <span class="text-xs tabular-nums text-base-content/70">{{ number_format($confidencePct, 1) }}% conf</span>
                                        @if($draft->escalation_reason)
                                            <span class="badge badge-xs badge-error badge-outline">Escalation: {{ $draft->escalation_reason }}</span>
                                        @endif
                                    </div>
                                    <span class="badge badge-xs badge-ghost uppercase">{{ str_replace('_', ' ', (string) $draft->status) }}</span>
                                </div>

                                <div class="rounded-lg border border-base-200 bg-base-200/40 px-3 py-2 text-xs text-base-content/85">
                                    <span class="font-semibold text-base-content">Prospect:</span> {{ $draft->inbound_text }}
                                </div>

                                @if($isActionable)
                                    <div class="space-y-2">
                                        <label for="reply-draft-input-{{ $draft->id }}" class="block text-xs font-medium text-base-content/75">
                                            Drafted reply (edit before approving if needed)
                                        </label>
                                        <textarea
                                            id="reply-draft-input-{{ $draft->id }}"
                                            wire:model.defer="draftEdits.{{ $draft->id }}"
                                            rows="2"
                                            aria-invalid="{{ $errors->has('draftEdits.'.$draft->id) ? 'true' : 'false' }}"
                                            class="textarea textarea-bordered textarea-sm w-full text-sm {{ $errors->has('draftEdits.'.$draft->id) ? 'textarea-error' : '' }}"
                                        ></textarea>
                                        @error('draftEdits.'.$draft->id)
                                            <p class="text-xs text-error" role="alert">{{ $message }}</p>
                                        @enderror
                                        <div class="flex flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                wire:click="approveReplyDraft({{ $draft->id }})"
                                                aria-label="Approve and queue reply for {{ $prospectName }}"
                                                class="btn btn-xs bg-emerald-700 text-white border-emerald-700 hover:bg-emerald-800"
                                            >
                                                Approve &amp; Queue
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="escalateReplyDraft({{ $draft->id }})"
                                                aria-label="Escalate reply for {{ $prospectName }}"
                                                class="btn btn-xs btn-outline border-amber-700 text-amber-800 hover:bg-amber-700 hover:text-white [[data-theme=dark]_&]:border-amber-400 [[data-theme=dark]_&]:text-amber-300"
                                            >
                                                Escalate
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="discardReplyDraft({{ $draft->id }})"
                                                aria-label="Discard reply for {{ $prospectName }}"
                                                class="btn btn-xs btn-ghost"
                                            >
                                                Discard
                                            </button>
                                            @if($draft->lead_id)
                                                <button
                                                    type="button"
                                                    wire:click="$dispatch('open-pre-call-booking-modal', { leadId: {{ (int) $draft->lead_id }}, prefillContext: @js($draft->inbound_text) })"
                                                    aria-label="Book Call and Arm Pre-Call Comms for {{ $prospectName }}"
                                                    class="btn btn-xs btn-outline border-sky-700 text-sky-800 hover:bg-sky-700 hover:text-white [[data-theme=dark]_&]:border-sky-400 [[data-theme=dark]_&]:text-sky-300"
                                                >
                                                    Book Call &amp; Arm Comms
                                                </button>
                                            @endif
                                        </div>
                                    </div>
                                @elseif($draft->draft_text)
                                    <div class="text-xs text-base-content/80">
                                        <span class="font-semibold text-base-content">Reply:</span> {{ $draft->draft_text }}
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        @php
            $assetTotals = $assetEngagement['totals'] ?? [];
            $assetSources = $assetEngagement['by_source'] ?? [];
            $topAssets = $assetEngagement['top_assets'] ?? [];
        @endphp
        <div class="mt-6 rounded-xl border border-base-300 bg-base-100 p-5" data-slot="asset-engagement-analytics">
            <div class="flex flex-wrap items-center justify-between gap-2 pb-4 border-b border-base-200">
                <div>
                    <h3 class="text-sm font-semibold text-base-content">Outreach Asset Engagement &amp; Modal Conversion</h3>
                    <p class="text-xs text-base-content/70">Entry sources, dwell time, downloads/saves, anti-selling modal impressions, and meeting CTA clicks across every public asset page.</p>
                </div>
                @if(! empty($assetSources))
                    <div class="flex flex-wrap items-center gap-1.5">
                        @foreach($assetSources as $src)
                            <span class="badge badge-sm badge-ghost tabular-nums">{{ ucfirst((string) $src['source']) }}: {{ number_format((int) $src['views']) }}</span>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">Asset Views</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">{{ number_format((int) ($assetTotals['views'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">Unique Visitors</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">{{ number_format((int) ($assetTotals['unique_visitors'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">Downloads</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">{{ number_format((int) ($assetTotals['downloads'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">Saves / Copies</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">{{ number_format((int) ($assetTotals['saves_and_copies'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">50%+ Scroll</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">{{ number_format((int) ($assetTotals['deep_reads'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">Avg Dwell</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">{{ (int) ($assetTotals['avg_dwell_seconds'] ?? 0) }}s</div>
                </div>
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">Modal Shown</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">{{ number_format((int) ($assetTotals['modal_shown'] ?? 0)) }}</div>
                </div>
                <div class="rounded-lg border border-base-200 bg-base-200/30 p-3">
                    <div class="text-[11px] uppercase tracking-wide text-base-content/60">Meeting CTAs</div>
                    <div class="mt-1 text-lg font-bold tabular-nums text-base-content">
                        {{ number_format((int) ($assetTotals['cta_clicks'] ?? 0)) }}
                        <span class="text-xs font-medium text-base-content/65">({{ number_format((float) ($assetTotals['cta_rate_pct'] ?? 0), 1) }}%)</span>
                    </div>
                </div>
            </div>

            @if(! empty($topAssets))
                <div class="mt-4 overflow-x-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr class="text-xs text-base-content/65">
                                <th>Asset</th>
                                <th>Campaign / Engine</th>
                                <th class="text-right">Views</th>
                                <th class="text-right">Uniques</th>
                                <th class="text-right">Downloads</th>
                                <th class="text-right">Saves/Copies</th>
                                <th class="text-right">Avg Dwell</th>
                                <th class="text-right">Modal Shown</th>
                                <th class="text-right">CTA Clicks</th>
                            </tr>
                        </thead>
                        <tbody class="tabular-nums">
                            @foreach($topAssets as $assetRow)
                                <tr>
                                    <td class="font-medium text-base-content">
                                        @if(! empty($assetRow['public_url']))
                                            <a href="{{ $assetRow['public_url'] }}" target="_blank" rel="noopener noreferrer" class="link link-hover">{{ $assetRow['title'] }}</a>
                                        @else
                                            {{ $assetRow['title'] }}
                                        @endif
                                    </td>
                                    <td class="text-xs text-base-content/75">
                                        {{ $assetRow['campaign_name'] ?: ucfirst((string) $assetRow['engine']) }}
                                    </td>
                                    <td class="text-right">{{ number_format((int) $assetRow['views']) }}</td>
                                    <td class="text-right">{{ number_format((int) $assetRow['unique_visitors']) }}</td>
                                    <td class="text-right">{{ number_format((int) $assetRow['downloads']) }}</td>
                                    <td class="text-right">{{ number_format((int) $assetRow['saves_and_copies']) }}</td>
                                    <td class="text-right">{{ (int) $assetRow['avg_dwell_seconds'] }}s</td>
                                    <td class="text-right">{{ number_format((int) $assetRow['modal_shown']) }}</td>
                                    <td class="text-right font-semibold">
                                        {{ number_format((int) $assetRow['cta_clicks']) }}
                                        <span class="text-xs font-normal text-base-content/60">({{ number_format((float) $assetRow['cta_rate_pct'], 1) }}%)</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="mt-4 text-xs text-base-content/65">No asset engagement events recorded for the selected filters yet.</p>
            @endif
        </div>
    @endif

    <livewire:crm-pre-call-booking-modal :show-bookings-panel="false" />
</div>
