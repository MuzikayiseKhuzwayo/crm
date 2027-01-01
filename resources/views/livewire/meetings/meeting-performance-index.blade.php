<div class="crm-content mp-root">
    <style>
        .mp-root {
            color-scheme: light dark;
            --mp-surface: #ffffff;
            --mp-surface-subtle: #f8fafc;
            --mp-text: #0f172a;
            --mp-muted: #475569;
            --mp-border: #64748b;
            --mp-hairline: #cbd5e1;
            --mp-primary-bg: #0f766e;
            --mp-primary-fg: #ffffff;
            --mp-primary-hover: #115e59;
            --mp-focus: #0f766e;
            --mp-ok-bg: #ecfdf5;
            --mp-ok-fg: #065f46;
            --mp-ok-border: #059669;
            --mp-warn-bg: #fffbeb;
            --mp-warn-fg: #92400e;
            --mp-warn-border: #b45309;
            --mp-danger-bg: #fef2f2;
            --mp-danger-fg: #991b1b;
            --mp-danger-border: #dc2626;
            --mp-info-bg: #eff6ff;
            --mp-info-fg: #1e40af;
            --mp-info-border: #2563eb;
            --mp-bar-host: #0f766e;
            --mp-bar-host-over: #b91c1c;
            --mp-bar-ext: #475569;
        }

        [data-theme="dark"] .mp-root,
        .dark .mp-root {
            --mp-surface: #1d232a;
            --mp-surface-subtle: #191e24;
            --mp-text: #f1f5f9;
            --mp-muted: #cbd5e1;
            --mp-border: #64748b;
            --mp-hairline: #334155;
            --mp-primary-bg: #2dd4bf;
            --mp-primary-fg: #042f2e;
            --mp-primary-hover: #5eead4;
            --mp-focus: #2dd4bf;
            --mp-ok-bg: #052e22;
            --mp-ok-fg: #a7f3d0;
            --mp-ok-border: #34d399;
            --mp-warn-bg: #332106;
            --mp-warn-fg: #fde68a;
            --mp-warn-border: #fbbf24;
            --mp-danger-bg: #3b1116;
            --mp-danger-fg: #fecaca;
            --mp-danger-border: #f87171;
            --mp-info-bg: #112240;
            --mp-info-fg: #bfdbfe;
            --mp-info-border: #60a5fa;
            --mp-bar-host: #2dd4bf;
            --mp-bar-host-over: #f87171;
            --mp-bar-ext: #94a3b8;
        }

        .mp-card {
            background-color: var(--mp-surface);
            color: var(--mp-text);
            border: 1px solid var(--mp-hairline);
            border-radius: 0.75rem;
        }

        .mp-subtle {
            background-color: var(--mp-surface-subtle);
            color: var(--mp-text);
            border: 1px solid var(--mp-hairline);
        }

        .mp-muted {
            color: var(--mp-muted);
        }

        .mp-control {
            background-color: var(--mp-surface);
            color: var(--mp-text);
            border: 1px solid var(--mp-border);
            border-radius: 0.5rem;
            min-height: 2.25rem;
            padding: 0.375rem 0.625rem;
            font-size: 0.875rem;
            line-height: 1.25rem;
        }

        .mp-control:focus-visible,
        .mp-btn:focus-visible,
        .mp-tab:focus-visible {
            outline: 2px solid var(--mp-focus);
            outline-offset: 2px;
        }

        .mp-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.375rem;
            min-height: 2.25rem;
            padding: 0.375rem 0.75rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1.25rem;
            cursor: pointer;
            transition: background-color 150ms ease, border-color 150ms ease, color 150ms ease;
        }

        .mp-btn-sm {
            min-height: 2rem;
            padding: 0.25rem 0.625rem;
            font-size: 0.8125rem;
        }

        .mp-btn-primary {
            background-color: var(--mp-primary-bg);
            color: var(--mp-primary-fg);
            border: 1px solid var(--mp-primary-bg);
        }

        .mp-btn-primary:hover {
            background-color: var(--mp-primary-hover);
            border-color: var(--mp-primary-hover);
        }

        .mp-btn-outline {
            background-color: var(--mp-surface);
            color: var(--mp-text);
            border: 1px solid var(--mp-border);
        }

        .mp-btn-outline:hover {
            background-color: var(--mp-surface-subtle);
        }

        .mp-btn-ok {
            background-color: var(--mp-ok-bg);
            color: var(--mp-ok-fg);
            border: 1px solid var(--mp-ok-border);
        }

        .mp-btn-danger {
            background-color: var(--mp-danger-bg);
            color: var(--mp-danger-fg);
            border: 1px solid var(--mp-danger-border);
        }

        .mp-tab {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            min-height: 2.25rem;
            padding: 0.375rem 0.875rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            font-weight: 500;
            border: 1px solid var(--mp-border);
            background-color: var(--mp-surface);
            color: var(--mp-text);
            cursor: pointer;
            transition: background-color 150ms ease, border-color 150ms ease, color 150ms ease;
        }

        .mp-tab[aria-selected="true"] {
            background-color: var(--mp-primary-bg);
            color: var(--mp-primary-fg);
            border-color: var(--mp-primary-bg);
        }

        .mp-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            padding: 0.125rem 0.5rem;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 600;
            line-height: 1.25rem;
            border: 1px solid transparent;
            white-space: nowrap;
        }

        .mp-badge-ok {
            background-color: var(--mp-ok-bg);
            color: var(--mp-ok-fg);
            border-color: var(--mp-ok-border);
        }

        .mp-badge-warn {
            background-color: var(--mp-warn-bg);
            color: var(--mp-warn-fg);
            border-color: var(--mp-warn-border);
        }

        .mp-badge-danger {
            background-color: var(--mp-danger-bg);
            color: var(--mp-danger-fg);
            border-color: var(--mp-danger-border);
        }

        .mp-badge-info {
            background-color: var(--mp-info-bg);
            color: var(--mp-info-fg);
            border-color: var(--mp-info-border);
        }

        .mp-badge-neutral {
            background-color: var(--mp-surface-subtle);
            color: var(--mp-text);
            border-color: var(--mp-border);
        }

        .mp-alert-danger {
            background-color: var(--mp-danger-bg);
            color: var(--mp-danger-fg);
            border: 1px solid var(--mp-danger-border);
            border-radius: 0.75rem;
        }

        .mp-alert-warn {
            background-color: var(--mp-warn-bg);
            color: var(--mp-warn-fg);
            border: 1px solid var(--mp-warn-border);
            border-radius: 0.75rem;
        }

        @media (prefers-reduced-motion: reduce) {
            .mp-btn,
            .mp-tab {
                transition: none;
            }
        }
    </style>

    {{-- Header --}}
    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight" style="color: var(--mp-text);">Meetings &amp; Performance</h1>
            <p class="text-sm mp-muted mt-0.5">7-day lag audits, C.L.O.S.E.R. call prep, talk-share telemetry, and evidence-gated outcomes.</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <label for="mp-window-days" class="sr-only">Reporting window</label>
            <select id="mp-window-days" wire:model.live="windowDays" class="mp-control">
                <option value="7">Last 7 days</option>
                <option value="14">Last 14 days</option>
                <option value="30">Last 30 days</option>
                <option value="90">Last 90 days</option>
            </select>

            <button
                type="button"
                wire:click="openImportModal"
                class="mp-btn mp-btn-primary"
                data-testid="open-import-transcript-btn"
            >
                <x-mary-icon name="o-document-arrow-up" class="w-4 h-4" />
                <span>Paste / Import Transcript</span>
            </button>
        </div>
    </div>

    {{-- Top KPI Strip (tabular-nums) --}}
    @php
        $metrics = $report['metrics'] ?? [];
        $totals = $report['totals'] ?? [];
        $avgHostTalk = $metrics['avg_host_talk_share_pct'] ?? null;
        $hostTalkOver = $avgHostTalk !== null && (float) $avgHostTalk > 55.0;
        $costPerOutcome = $metrics['cost_per_outcome_hours'] ?? null;
        $hardTriggers = $report['hard_triggers'] ?? [];
    @endphp

    <section aria-label="Meeting performance KPIs" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 mb-4" data-slot="kpi-strip">
        <div class="mp-card p-4 grid gap-1">
            <div class="text-xs font-medium mp-muted">Show Rate</div>
            <div class="text-2xl font-semibold tabular-nums" data-testid="kpi-show-rate">
                {{ number_format((float) ($metrics['show_rate_pct'] ?? 0), 1) }}%
            </div>
            <div class="text-xs mp-muted tabular-nums">
                {{ (int) ($totals['held_count'] ?? 0) }} held · {{ (int) ($totals['no_show_count'] ?? 0) }} no-show
            </div>
        </div>

        <div class="mp-card p-4 grid gap-1">
            <div class="text-xs font-medium mp-muted">Verified HIT Rate</div>
            <div class="text-2xl font-semibold tabular-nums" data-testid="kpi-verified-hit">
                {{ number_format((float) ($metrics['verified_hit_rate_pct'] ?? 0), 1) }}%
            </div>
            <div class="text-xs mp-muted tabular-nums">
                {{ (int) ($totals['verified_hit_count'] ?? 0) }} verified of {{ (int) ($totals['held_count'] ?? 0) }} held
            </div>
        </div>

        <div class="mp-card p-4 grid gap-1">
            <div class="text-xs font-medium mp-muted">False HIT Rate</div>
            <div class="text-2xl font-semibold tabular-nums" data-testid="kpi-false-hit">
                {{ number_format((float) ($metrics['false_hit_rate_pct'] ?? 0), 1) }}%
            </div>
            <div class="text-xs mp-muted tabular-nums">
                {{ (int) ($totals['false_hit_count'] ?? 0) }} flipped of {{ (int) ($totals['hit_count'] ?? 0) }} HITs
            </div>
        </div>

        <div class="mp-card p-4 grid gap-1" style="{{ $hostTalkOver ? 'border-color: var(--mp-danger-border);' : '' }}">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-medium mp-muted">Avg Host Talk-Share</span>
                @if($hostTalkOver)
                    <span class="mp-badge mp-badge-danger" data-testid="host-talk-over-flag">&gt; 55% Alert</span>
                @endif
            </div>
            <div class="text-2xl font-semibold tabular-nums" data-testid="kpi-avg-host-talk">
                {{ $avgHostTalk !== null ? number_format((float) $avgHostTalk, 1).'%' : '—' }}
            </div>
            <div class="text-xs mp-muted tabular-nums">
                Target &le; 40% closer · flag &gt; 55%
            </div>
        </div>

        <div class="mp-card p-4 grid gap-1">
            <div class="text-xs font-medium mp-muted">Cost per Outcome</div>
            <div class="text-2xl font-semibold tabular-nums" data-testid="kpi-cost-per-outcome">
                {{ $costPerOutcome !== null ? number_format((float) $costPerOutcome, 2).'h' : '—' }}
            </div>
            <div class="text-xs mp-muted tabular-nums">
                {{ number_format((float) ($totals['total_person_hours'] ?? 0), 2) }} person-hours total
            </div>
        </div>
    </section>

    {{-- Live Hard Trigger Alert Banners --}}
    @if(! empty($hardTriggers))
        <section aria-label="Hard trigger alerts" class="grid gap-2 mb-4" data-slot="hard-triggers">
            @foreach($hardTriggers as $trigger)
                @php
                    $code = (string) ($trigger['code'] ?? 'ALERT');
                    $isCritical = in_array($code, ['SUNSET_SERIES', 'CONSECUTIVE_MISSES', 'EXTERNAL_FALSE_HIT_SPIKE'], true);
                @endphp
                <div
                    role="alert"
                    class="{{ $isCritical ? 'mp-alert-danger' : 'mp-alert-warn' }} px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-sm"
                    data-testid="hard-trigger-{{ $code }}"
                >
                    <div class="flex flex-wrap items-center gap-2.5">
                        <span class="mp-badge {{ $isCritical ? 'mp-badge-danger' : 'mp-badge-warn' }} font-mono">{{ $code }}</span>
                        <span class="font-medium">{{ $trigger['message'] ?? '' }}</span>
                    </div>
                </div>
            @endforeach
        </section>
    @endif

    {{-- Pinned Tab Bar --}}
    <div data-slot="controls" class="mp-card p-3 mb-4 flex flex-wrap items-center justify-between gap-3">
        <div role="tablist" aria-label="Meeting performance sections" class="flex flex-wrap items-center gap-2">
            <button
                type="button"
                role="tab"
                id="tab-audits"
                aria-selected="{{ $activeTab === 'audits' ? 'true' : 'false' }}"
                aria-controls="panel-audits"
                wire:click="setTab('audits')"
                class="mp-tab"
                data-testid="tab-audits"
            >
                <span>Pending 7-Day Lag Audits</span>
                <span class="mp-badge {{ $pendingAudits->isNotEmpty() ? 'mp-badge-warn' : 'mp-badge-neutral' }} tabular-nums">
                    {{ $pendingAudits->count() }}
                </span>
            </button>

            <button
                type="button"
                role="tab"
                id="tab-upcoming"
                aria-selected="{{ $activeTab === 'upcoming' ? 'true' : 'false' }}"
                aria-controls="panel-upcoming"
                wire:click="setTab('upcoming')"
                class="mp-tab"
                data-testid="tab-upcoming"
            >
                <span>Upcoming &amp; Prep</span>
                <span class="mp-badge mp-badge-neutral tabular-nums">{{ $upcomingItems->count() }}</span>
            </button>

            <button
                type="button"
                role="tab"
                id="tab-history"
                aria-selected="{{ $activeTab === 'history' ? 'true' : 'false' }}"
                aria-controls="panel-history"
                wire:click="setTab('history')"
                class="mp-tab"
                data-testid="tab-history"
            >
                <span>Call History &amp; Drill-Down</span>
                <span class="mp-badge mp-badge-neutral tabular-nums">{{ $historyOutcomes->count() }}</span>
            </button>
        </div>

        <div class="text-xs mp-muted tabular-nums">
            Window: {{ $windowDays }}d · {{ (int) ($totals['scheduled_count'] ?? 0) }} tracked meetings
        </div>
    </div>

    {{-- TAB 1: Pending 7-Day Lag Audits --}}
    @if($activeTab === 'audits')
        <section id="panel-audits" role="tabpanel" aria-labelledby="tab-audits" class="mp-card overflow-hidden">
            @if($pendingAudits->isEmpty())
                <div class="p-8 text-center">
                    <div class="text-base font-medium">No HIT meetings awaiting 7-day lag verification.</div>
                    <p class="text-sm mp-muted mt-1">Once a recorded HIT meeting passes 7 days, it appears here for 1-click verification or defect flip.</p>
                </div>
            @else
                <div class="divide-y" style="border-color: var(--mp-hairline);">
                    @foreach($pendingAudits as $audit)
                        <div class="p-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4" wire:key="audit-{{ $audit->id }}">
                            <div class="grid gap-1 min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-base">{{ $audit->title }}</span>
                                    <span class="mp-badge {{ $audit->mode === 'internal_ops' ? 'mp-badge-info' : 'mp-badge-neutral' }}">
                                        {{ $audit->mode === 'internal_ops' ? 'Internal Ops' : 'External Revenue' }}
                                    </span>
                                    @if($audit->series_key)
                                        <span class="mp-badge mp-badge-neutral font-mono">{{ $audit->series_key }}</span>
                                    @endif
                                </div>
                                <div class="text-xs mp-muted tabular-nums">
                                    Held {{ $audit->meeting_at?->format('M j, Y · H:i') ?? '—' }}
                                    @if($audit->artifact_type)
                                        · Artifact: <strong>{{ $artifactLabels[$audit->artifact_type] ?? $audit->artifact_type }}</strong>
                                    @endif
                                </div>
                                @if($audit->artifact_summary)
                                    <p class="text-sm mt-1">{{ $audit->artifact_summary }}</p>
                                @endif
                            </div>

                            <div class="flex flex-col sm:flex-row sm:items-center gap-2 shrink-0">
                                <button
                                    type="button"
                                    wire:click="verifyLag({{ $audit->id }})"
                                    aria-label="Verify {{ $audit->title }}"
                                    class="mp-btn mp-btn-ok mp-btn-sm"
                                    data-testid="verify-lag-{{ $audit->id }}"
                                >
                                    <x-mary-icon name="o-check-circle" class="w-4 h-4" />
                                    <span>Verify</span>
                                </button>

                                <div class="flex items-center gap-2">
                                    <label for="defect-select-{{ $audit->id }}" class="sr-only">Defect code for {{ $audit->title }}</label>
                                    <select
                                        id="defect-select-{{ $audit->id }}"
                                        wire:model="auditDefectCodes.{{ $audit->id }}"
                                        class="mp-control text-xs"
                                        aria-label="Defect code for {{ $audit->title }}"
                                        data-testid="defect-select-{{ $audit->id }}"
                                    >
                                        <option value="">Select defect code...</option>
                                        @foreach($defectLabels as $code => $label)
                                            <option value="{{ $code }}">{{ $label }}</option>
                                        @endforeach
                                    </select>

                                    <button
                                        type="button"
                                        wire:click="flipToFalseHit({{ $audit->id }})"
                                        aria-label="Flip {{ $audit->title }} to False HIT"
                                        class="mp-btn mp-btn-danger mp-btn-sm whitespace-nowrap"
                                        data-testid="flip-false-hit-{{ $audit->id }}"
                                    >
                                        Flip to False HIT
                                    </button>
                                </div>
                            </div>
                        </div>
                        @error("auditDefectCodes.{$audit->id}")
                            <div class="px-4 pb-3 text-xs font-medium" style="color: var(--mp-danger-fg);" role="alert">{{ $message }}</div>
                        @enderror
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    {{-- TAB 2: Upcoming & Prep --}}
    @if($activeTab === 'upcoming')
        <section id="panel-upcoming" role="tabpanel" aria-labelledby="tab-upcoming" class="mp-card overflow-hidden">
            @if($upcomingItems->isEmpty())
                <div class="p-8 text-center">
                    <div class="text-base font-medium">No armed Pre-Call Bookings or upcoming meetings found.</div>
                    <p class="text-sm mp-muted mt-1">Arm a booking from the Calendar or schedule a CRM meeting to prepare its C.L.O.S.E.R. brief here.</p>
                </div>
            @else
                <div class="divide-y" style="border-color: var(--mp-hairline);">
                    @foreach($upcomingItems as $row)
                        <div class="p-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4" wire:key="upcoming-{{ $row['source_kind'] }}-{{ $row['source_id'] }}">
                            <div class="grid gap-1 min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-base">{{ $row['title'] }}</span>
                                    <span class="mp-badge {{ $row['source_kind'] === 'booking' ? 'mp-badge-info' : 'mp-badge-neutral' }}">
                                        {{ $row['badge_label'] }}
                                    </span>
                                    @if($row['is_prepared'])
                                        <span class="mp-badge mp-badge-ok">Prepared</span>
                                    @else
                                        <span class="mp-badge mp-badge-warn">Needs Prep</span>
                                    @endif
                                    @if($row['touchpoints_label'])
                                        <span class="mp-badge mp-badge-neutral tabular-nums">{{ $row['touchpoints_label'] }}</span>
                                    @endif
                                </div>
                                <div class="text-xs mp-muted tabular-nums">
                                    {{ $row['meeting_at']?->format('D, M j, Y · H:i') ?? 'Unscheduled' }}
                                    @if($row['context_line'])
                                        · {{ $row['context_line'] }}
                                    @endif
                                </div>
                                @if($row['success_criterion'])
                                    <div class="text-xs mt-1">
                                        <span class="font-semibold">Success Criterion:</span> {{ $row['success_criterion'] }}
                                    </div>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-2 shrink-0">
                                @if($row['meeting_url'])
                                    <a
                                        href="{{ $row['meeting_url'] }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="mp-btn mp-btn-outline mp-btn-sm"
                                        aria-label="Open meeting link for {{ $row['title'] }}"
                                    >
                                        Join Link
                                    </a>
                                @endif

                                <button
                                    type="button"
                                    wire:click="openPrepDrawer('{{ $row['source_kind'] }}', {{ $row['source_id'] }})"
                                    aria-label="Generate C.L.O.S.E.R. Prep Brief for {{ $row['title'] }}"
                                    class="mp-btn mp-btn-primary mp-btn-sm"
                                    data-testid="prep-brief-btn-{{ $row['source_kind'] }}-{{ $row['source_id'] }}"
                                >
                                    <x-mary-icon name="o-clipboard-document-check" class="w-4 h-4" />
                                    <span>{{ $row['has_brief'] ? 'Open C.L.O.S.E.R. Prep Brief' : 'Generate C.L.O.S.E.R. Prep Brief' }}</span>
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    {{-- TAB 3: Call History & Drill-Down --}}
    @if($activeTab === 'history')
        <section id="panel-history" role="tabpanel" aria-labelledby="tab-history" class="grid gap-3">
            {{-- Filter Toolbar --}}
            <div data-slot="controls" class="mp-card p-3 flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-2">
                    <label for="mp-mode-filter" class="text-xs font-medium mp-muted">Mode</label>
                    <select id="mp-mode-filter" wire:model.live="modeFilter" class="mp-control text-xs">
                        <option value="">All modes</option>
                        <option value="external_revenue">External Revenue</option>
                        <option value="internal_ops">Internal Ops</option>
                    </select>
                </div>

                <div class="flex items-center gap-2">
                    <label for="mp-series-filter" class="text-xs font-medium mp-muted">Series</label>
                    <select id="mp-series-filter" wire:model.live="seriesFilter" class="mp-control text-xs">
                        <option value="">All series</option>
                        @foreach($availableSeries as $series)
                            <option value="{{ $series }}">{{ $series }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="flex-1 min-w-[180px]">
                    <label for="mp-history-search" class="sr-only">Search call history</label>
                    <input
                        id="mp-history-search"
                        type="search"
                        wire:model.live.debounce.250ms="search"
                        placeholder="Search title, series, criterion, or artifact..."
                        class="mp-control w-full"
                    />
                </div>
            </div>

            <div class="mp-card overflow-x-auto">
                @if($historyOutcomes->isEmpty())
                    <div class="p-8 text-center">
                        <div class="text-base font-medium">No meeting outcomes match the current filters.</div>
                        <p class="text-sm mp-muted mt-1">Paste a transcript or prep an upcoming meeting to begin tracking outcomes.</p>
                    </div>
                @else
                    <table class="w-full text-sm text-left border-collapse">
                        <thead>
                            <tr class="border-b text-xs mp-muted" style="border-color: var(--mp-hairline); background-color: var(--mp-surface-subtle);">
                                <th class="py-2.5 px-4 font-semibold">Meeting</th>
                                <th class="py-2.5 px-3 font-semibold">Mode</th>
                                <th class="py-2.5 px-3 font-semibold">Date</th>
                                <th class="py-2.5 px-3 font-semibold">Outcome &amp; Lag</th>
                                <th class="py-2.5 px-3 font-semibold">Host Talk</th>
                                <th class="py-2.5 px-3 font-semibold">Orphans</th>
                                <th class="py-2.5 px-4 font-semibold text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y" style="border-color: var(--mp-hairline);">
                            @foreach($historyOutcomes as $item)
                                @php
                                    $itemTalkOver = $item->host_talk_share_pct !== null && (float) $item->host_talk_share_pct > 55.0;
                                @endphp
                                <tr wire:key="history-{{ $item->id }}">
                                    <td class="py-3 px-4">
                                        <div class="font-medium">{{ $item->title }}</div>
                                        <div class="text-xs mp-muted flex flex-wrap items-center gap-2 mt-0.5">
                                            @if($item->series_key)
                                                <span class="font-mono">{{ $item->series_key }}</span>
                                            @endif
                                            @if($item->source_provider)
                                                <span>{{ $item->source_provider }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="py-3 px-3">
                                        <span class="mp-badge {{ $item->mode === 'internal_ops' ? 'mp-badge-info' : 'mp-badge-neutral' }}">
                                            {{ $item->mode === 'internal_ops' ? 'Internal Ops' : 'External Revenue' }}
                                        </span>
                                    </td>
                                    <td class="py-3 px-3 tabular-nums text-xs mp-muted whitespace-nowrap">
                                        {{ $item->meeting_at?->format('M j, Y H:i') ?? '—' }}
                                    </td>
                                    <td class="py-3 px-3">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            @if($item->attendance_status !== 'held')
                                                <span class="mp-badge mp-badge-warn">{{ str_replace('_', ' ', $item->attendance_status) }}</span>
                                            @elseif($item->outcome_status === 'hit')
                                                <span class="mp-badge mp-badge-ok">HIT</span>
                                            @elseif($item->outcome_status === 'miss')
                                                <span class="mp-badge mp-badge-danger">MISS</span>
                                            @else
                                                <span class="mp-badge mp-badge-neutral">Open</span>
                                            @endif

                                            @if($item->lag_status === 'verified')
                                                <span class="mp-badge mp-badge-ok">Verified</span>
                                            @elseif($item->lag_status === 'false_hit')
                                                <span class="mp-badge mp-badge-danger">False HIT</span>
                                            @elseif($item->lag_status === 'pending_7d')
                                                <span class="mp-badge mp-badge-warn">7d Pending</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="py-3 px-3 tabular-nums whitespace-nowrap">
                                        @if($item->host_talk_share_pct !== null)
                                            <span class="mp-badge {{ $itemTalkOver ? 'mp-badge-danger' : 'mp-badge-neutral' }}">
                                                {{ number_format((float) $item->host_talk_share_pct, 1) }}%
                                            </span>
                                        @else
                                            <span class="mp-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="py-3 px-3 tabular-nums">
                                        @if((int) $item->orphan_action_count > 0)
                                            <span class="mp-badge mp-badge-danger">{{ (int) $item->orphan_action_count }} [Unassigned]</span>
                                        @else
                                            <span class="mp-muted">0</span>
                                        @endif
                                    </td>
                                    <td class="py-3 px-4 text-right whitespace-nowrap">
                                        <div class="inline-flex items-center gap-1.5">
                                            <button
                                                type="button"
                                                wire:click="openDrillDown({{ $item->id }})"
                                                aria-label="Inspect {{ $item->title }}"
                                                class="mp-btn mp-btn-outline mp-btn-sm"
                                                data-testid="inspect-outcome-{{ $item->id }}"
                                            >
                                                Inspect
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="openCloseModal({{ $item->id }})"
                                                aria-label="Record outcome for {{ $item->title }}"
                                                class="mp-btn mp-btn-primary mp-btn-sm"
                                                data-testid="close-outcome-{{ $item->id }}"
                                            >
                                                Close
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </section>
    @endif

    {{-- DRAWER 1: C.L.O.S.E.R. Prep Brief Drawer --}}
    <x-mary-drawer
        wire:model="showPrepDrawer"
        title="C.L.O.S.E.R. Prep Brief"
        subtitle="{{ $prepTitle ?: 'Pre-meeting dossier' }}"
        class="lg:w-1/2"
        right
        separator
        with-close-button
    >
        <div class="grid gap-4">
            @if($prepBrief)
                <div class="mp-subtle rounded-lg p-3 grid gap-1.5" data-testid="prep-brief-summary">
                    <div class="text-xs font-semibold mp-muted">1-Line Success Criterion</div>
                    <div class="text-sm font-medium">{{ $prepBrief['success_criterion'] ?? 'Define 1-line binary success criterion before call starts.' }}</div>
                    @if(! empty($prepBrief['prospect']['person']) || ! empty($prepBrief['prospect']['organization']) || ! empty($prepBrief['context']))
                        <div class="text-xs mp-muted pt-1.5 border-t" style="border-color: var(--mp-hairline);">
                            @if(! empty($prepBrief['prospect']['person']))
                                <strong>Contact:</strong> {{ $prepBrief['prospect']['person'] }}
                            @endif
                            @if(! empty($prepBrief['prospect']['organization']))
                                · <strong>Company:</strong> {{ $prepBrief['prospect']['organization'] }}
                            @endif
                            @if(! empty($prepBrief['context']))
                                <div class="mt-1">{{ $prepBrief['context'] }}</div>
                            @endif
                        </div>
                    @endif
                </div>

                @if(! empty($prepBrief['closer_checklist']))
                    <div class="mp-card p-4 grid gap-3" data-testid="closer-checklist">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold">7-Block C.L.O.S.E.R. Checklist</h3>
                            <span class="mp-badge mp-badge-info tabular-nums">
                                Host Talk-Share Target &le; {{ (int) ($prepBrief['closer_checklist']['target_host_talk_share_max_pct'] ?? 40) }}%
                            </span>
                        </div>
                        <ol class="grid gap-2 text-xs">
                            @foreach(($prepBrief['closer_checklist']['blocks'] ?? []) as $blockKey => $blockText)
                                <li class="mp-subtle rounded-md p-2.5 flex items-start gap-2.5">
                                    <span class="mp-badge mp-badge-neutral font-mono shrink-0">{{ strtoupper(str_replace('_', ' ', $blockKey)) }}</span>
                                    <span>{{ $blockText }}</span>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @elseif(! empty($prepBrief['internal_ops_checklist']))
                    <div class="mp-card p-4 grid gap-2">
                        <h3 class="text-sm font-semibold">Internal Ops Pre-Read &amp; Close Gates</h3>
                        @foreach($prepBrief['internal_ops_checklist'] as $gateKey => $gateText)
                            <div class="mp-subtle rounded-md p-2.5 text-xs">
                                <span class="font-semibold">{{ strtoupper(str_replace('_', ' ', $gateKey)) }}:</span> {{ $gateText }}
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif

            <form wire:submit="savePrepBrief" class="mp-card p-4 grid gap-3">
                <h3 class="text-sm font-semibold">Lock / Update Prep Criterion</h3>

                <div class="grid gap-1">
                    <label for="prep-title" class="text-xs font-medium mp-muted">Meeting Title</label>
                    <input id="prep-title" type="text" wire:model="prepTitle" class="mp-control w-full" required />
                    @error('prepTitle') <span class="text-xs" style="color: var(--mp-danger-fg);">{{ $message }}</span> @enderror
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="grid gap-1">
                        <label for="prep-mode" class="text-xs font-medium mp-muted">Mode</label>
                        <select id="prep-mode" wire:model="prepMode" class="mp-control w-full">
                            <option value="external_revenue">External Revenue (C.L.O.S.E.R.)</option>
                            <option value="internal_ops">Internal Ops</option>
                        </select>
                    </div>

                    <div class="grid gap-1">
                        <label for="prep-series" class="text-xs font-medium mp-muted">Series Key (optional)</label>
                        <input id="prep-series" type="text" wire:model="prepSeriesKey" placeholder="e.g. weekly-ops-sync" class="mp-control w-full" />
                    </div>
                </div>

                <div class="grid gap-1">
                    <label for="prep-criterion" class="text-xs font-medium mp-muted">1-Line Binary Success Criterion</label>
                    <input
                        id="prep-criterion"
                        type="text"
                        wire:model="prepSuccessCriterion"
                        placeholder="e.g. Lock pilot scope and January kickoff calendar invite"
                        class="mp-control w-full"
                        required
                    />
                    @error('prepSuccessCriterion') <span class="text-xs" style="color: var(--mp-danger-fg);">{{ $message }}</span> @enderror
                </div>

                <div class="grid gap-1">
                    <label for="prep-context" class="text-xs font-medium mp-muted">Prospect / Meeting Context</label>
                    <textarea id="prep-context" wire:model="prepProspectContext" rows="3" class="mp-control w-full"></textarea>
                </div>

                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" wire:click="closePrepDrawer" class="mp-btn mp-btn-outline mp-btn-sm">Close</button>
                    <button type="submit" class="mp-btn mp-btn-primary mp-btn-sm" data-testid="save-prep-brief-btn">Save Prep Brief</button>
                </div>
            </form>
        </div>
    </x-mary-drawer>

    {{-- DRAWER 2: Call History Drill-Down Slide-Over --}}
    <x-mary-drawer
        wire:model="showDrillDownDrawer"
        title="{{ $selectedOutcome?->title ?? 'Meeting Drill-Down' }}"
        subtitle="{{ $selectedOutcome?->meeting_at?->format('D, M j, Y · H:i') ?? '' }}"
        class="lg:w-1/2"
        right
        separator
        with-close-button
    >
        @if($selectedOutcome)
            @php
                $canonical = is_array($selectedOutcome->canonical_artifact) ? $selectedOutcome->canonical_artifact : [];
                $hostPct = $selectedOutcome->host_talk_share_pct;
                $extPct = $selectedOutcome->external_talk_share_pct;
                $hostBarOver = $hostPct !== null && (float) $hostPct > 55.0;
                $decisions = (array) ($canonical['extracted_decisions'] ?? []);
                $actions = (array) ($canonical['extracted_actions'] ?? []);
                $speakers = (array) ($canonical['speakers'] ?? []);
            @endphp

            <div class="grid gap-4" data-testid="drilldown-content">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="mp-badge {{ $selectedOutcome->mode === 'internal_ops' ? 'mp-badge-info' : 'mp-badge-neutral' }}">
                        {{ $selectedOutcome->mode === 'internal_ops' ? 'Internal Ops' : 'External Revenue' }}
                    </span>
                    @if($selectedOutcome->series_key)
                        <span class="mp-badge mp-badge-neutral font-mono">{{ $selectedOutcome->series_key }}</span>
                    @endif
                    <span class="mp-badge mp-badge-neutral tabular-nums">{{ number_format((float) $selectedOutcome->person_hours, 2) }} person-hrs</span>
                    @if($selectedOutcome->outcome_status === 'hit')
                        <span class="mp-badge mp-badge-ok">HIT ({{ $selectedOutcome->lag_status }})</span>
                    @elseif($selectedOutcome->outcome_status === 'miss')
                        <span class="mp-badge mp-badge-danger">MISS ({{ $selectedOutcome->defect_code }})</span>
                    @endif
                </div>

                {{-- Linked CRM Record (Lead / Contact) --}}
                <div class="mp-card p-3.5 grid gap-2" data-slot="drilldown-crm-link">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-xs mp-muted">Linked CRM Record</div>
                            @if(! empty($selectedOutcomeLink['label']) && ! empty($selectedOutcomeLink['url']))
                                <a href="{{ $selectedOutcomeLink['url'] }}" class="link link-primary text-sm font-medium break-words">{{ $selectedOutcomeLink['label'] }}</a>
                            @else
                                <div class="text-xs mp-muted">Not linked to a Lead or Contact yet</div>
                            @endif
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            @if(! $showDrillDownLinkPicker)
                                <button
                                    type="button"
                                    wire:click="openDrillDownLinkPicker"
                                    class="btn btn-outline btn-xs"
                                >{{ ! empty($selectedOutcomeLink['label']) ? 'Change' : 'Link Lead / Contact' }}</button>
                                @if(! empty($selectedOutcomeLink['label']))
                                    <button
                                        type="button"
                                        wire:click="unlinkSelectedOutcome"
                                        class="btn btn-ghost btn-xs text-error"
                                    >Unlink</button>
                                @endif
                            @else
                                <button
                                    type="button"
                                    wire:click="cancelDrillDownLinkPicker"
                                    class="btn btn-ghost btn-xs"
                                >Cancel</button>
                            @endif
                        </div>
                    </div>

                    @if($showDrillDownLinkPicker)
                        <div class="grid gap-2 pt-2 border-t border-base-300" data-slot="drilldown-link-picker">
                            <label class="sr-only" for="drilldown-link-search-input">Search leads or contacts</label>
                            <input
                                id="drilldown-link-search-input"
                                type="search"
                                wire:model.live.debounce.250ms="drillDownLinkSearch"
                                placeholder="Search leads or contacts by name, company, or email..."
                                class="input input-bordered input-sm w-full"
                                autofocus
                            />
                            <div class="grid gap-1 max-h-48 overflow-y-auto">
                                @forelse($drillDownLinkCandidates as $candidate)
                                    <button
                                        type="button"
                                        wire:click="linkSelectedOutcome('{{ $candidate['type'] }}', {{ $candidate['id'] }})"
                                        class="w-full text-left px-2.5 py-2 rounded-md border border-base-300 bg-base-100 hover:bg-base-200 transition-colors flex items-center justify-between gap-2"
                                    >
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5 min-w-0">
                                                <span class="badge badge-xs {{ $candidate['type'] === 'lead' ? 'badge-primary' : 'badge-secondary' }} shrink-0">
                                                    {{ $candidate['type'] === 'lead' ? 'Lead' : 'Contact' }}
                                                </span>
                                                <span class="text-xs font-medium truncate">{{ $candidate['label'] }}</span>
                                                @if($candidate['suggested'])
                                                    <span class="badge badge-xs badge-outline badge-success shrink-0">Suggested</span>
                                                @endif
                                            </div>
                                            @if($candidate['subtitle'] !== '')
                                                <div class="text-[11px] opacity-65 truncate mt-0.5">{{ $candidate['subtitle'] }}</div>
                                            @endif
                                        </div>
                                        <span class="text-[11px] text-primary font-medium shrink-0">Select</span>
                                    </button>
                                @empty
                                    <div class="text-xs mp-muted py-2 text-center">No matching leads or contacts found.</div>
                                @endforelse
                            </div>
                        </div>
                    @endif
                </div>

                {{-- Host vs External Talk-Share Bar --}}
                <div class="mp-card p-4 grid gap-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-semibold">Host vs. External Talk-Share</h3>
                        @if($hostBarOver)
                            <span class="mp-badge mp-badge-danger">Host &gt; 55%</span>
                        @endif
                    </div>

                    @if($hostPct !== null)
                        <div class="flex items-center justify-between text-xs tabular-nums">
                            <span><strong>Host:</strong> {{ number_format((float) $hostPct, 1) }}%</span>
                            <span><strong>External:</strong> {{ number_format((float) ($extPct ?? (100 - $hostPct)), 1) }}%</span>
                        </div>
                        <div
                            class="w-full h-3 rounded-full overflow-hidden flex"
                            style="background-color: var(--mp-surface-subtle); border: 1px solid var(--mp-hairline);"
                            role="img"
                            aria-label="Host talk share {{ number_format((float) $hostPct, 1) }} percent versus external {{ number_format((float) ($extPct ?? (100 - $hostPct)), 1) }} percent"
                        >
                            <div style="width: {{ min(100, max(0, (float) $hostPct)) }}%; background-color: {{ $hostBarOver ? 'var(--mp-bar-host-over)' : 'var(--mp-bar-host)' }};"></div>
                            <div style="width: {{ min(100, max(0, (float) ($extPct ?? (100 - $hostPct)))) }}%; background-color: var(--mp-bar-ext);"></div>
                        </div>

                        @if(! empty($speakers))
                            <div class="flex flex-wrap gap-1.5 pt-1">
                                @foreach($speakers as $spk)
                                    <span class="mp-badge mp-badge-neutral tabular-nums">
                                        {{ $spk['name'] ?? 'Speaker' }}: {{ number_format((float) ($spk['word_share_pct'] ?? 0), 1) }}%
                                    </span>
                                @endforeach
                            </div>
                        @endif
                    @else
                        <p class="text-xs mp-muted">No transcript talk-share telemetry yet. Import a transcript to compute speaker share.</p>
                    @endif
                </div>

                {{-- Extracted Summary & Decisions --}}
                <div class="mp-card p-4 grid gap-2">
                    <h3 class="text-sm font-semibold">Extracted Decisions</h3>
                    @if(! empty($canonical['summary']))
                        <p class="text-xs mp-muted">{{ $canonical['summary'] }}</p>
                    @endif
                    @if(! empty($decisions))
                        <ul class="grid gap-1.5 text-sm list-disc pl-5">
                            @foreach($decisions as $decision)
                                <li>{{ $decision }}</li>
                            @endforeach
                        </ul>
                    @else
                        <p class="text-xs mp-muted">No extracted decisions recorded.</p>
                    @endif
                </div>

                {{-- Extracted Actions with [Unassigned] Orphan Highlighting --}}
                <div class="mp-card p-4 grid gap-2">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-semibold">Extracted Actions</h3>
                        @if((int) $selectedOutcome->orphan_action_count > 0)
                            <span class="mp-badge mp-badge-danger tabular-nums">{{ (int) $selectedOutcome->orphan_action_count }} Orphan [Unassigned]</span>
                        @endif
                    </div>

                    @if(! empty($actions))
                        <ul class="grid gap-2 text-sm">
                            @foreach($actions as $action)
                                @php $isOrphan = ! empty($action['is_orphan']); @endphp
                                <li class="rounded-lg p-2.5 {{ $isOrphan ? 'mp-alert-danger' : 'mp-subtle' }} flex items-start justify-between gap-2">
                                    <div>
                                        <span class="mp-badge {{ $isOrphan ? 'mp-badge-danger' : 'mp-badge-neutral' }} mr-1.5">
                                            [{{ $action['owner'] ?? 'Unassigned' }}]
                                        </span>
                                        <span>{{ $action['text'] ?? '' }}</span>
                                    </div>
                                    @if($isOrphan)
                                        <span class="text-xs font-semibold shrink-0">Orphan</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="text-xs mp-muted">No extracted action items in canonical artifact.</p>
                    @endif
                </div>

                {{-- Evidence & Actions --}}
                @if($selectedOutcome->artifact_summary)
                    <div class="mp-subtle rounded-lg p-3 text-xs grid gap-1">
                        <div class="font-semibold">Recorded Evidence Artifact ({{ $selectedOutcome->artifact_type }})</div>
                        <div>{{ $selectedOutcome->artifact_summary }}</div>
                    </div>
                @endif

                <div class="flex flex-wrap justify-end gap-2 pt-2 border-t" style="border-color: var(--mp-hairline);">
                    <button
                        type="button"
                        wire:click="openImportModal({{ $selectedOutcome->id }})"
                        class="mp-btn mp-btn-outline mp-btn-sm"
                    >
                        Paste / Import Transcript
                    </button>
                    <button
                        type="button"
                        wire:click="openCloseModal({{ $selectedOutcome->id }})"
                        class="mp-btn mp-btn-primary mp-btn-sm"
                    >
                        Evidence-Gated Close
                    </button>
                </div>
            </div>
        @endif
    </x-mary-drawer>

    {{-- MODAL 1: Evidence-Gated Close Modal --}}
    <x-mary-modal wire:model="showCloseModal" title="Evidence-Gated Close" class="backdrop-blur-xs">
        <form wire:submit="submitCloseOutcome" class="grid gap-3">
            <div class="grid gap-1">
                <label for="close-attendance" class="text-xs font-medium mp-muted">Attendance Status</label>
                <select id="close-attendance" wire:model.live="closeAttendanceStatus" class="mp-control w-full">
                    <option value="held">Held</option>
                    <option value="no_show_external">No-Show (External)</option>
                    <option value="no_show_host">No-Show (Host)</option>
                    <option value="rescheduled">Rescheduled</option>
                    <option value="cancelled">Cancelled</option>
                </select>
                @error('closeAttendanceStatus') <span class="text-xs" style="color: var(--mp-danger-fg);">{{ $message }}</span> @enderror
            </div>

            @if($closeAttendanceStatus === 'held')
                <div class="grid gap-1">
                    <label for="close-outcome" class="text-xs font-medium mp-muted">Outcome Verdict</label>
                    <select id="close-outcome" wire:model.live="closeOutcomeStatus" class="mp-control w-full">
                        <option value="hit">HIT (Concrete Artifact Required)</option>
                        <option value="miss">MISS (Closed-Taxonomy Defect Required)</option>
                    </select>
                    @error('closeOutcomeStatus') <span class="text-xs" style="color: var(--mp-danger-fg);">{{ $message }}</span> @enderror
                </div>

                @if($closeOutcomeStatus === 'hit')
                    <div class="grid gap-1">
                        <label for="close-artifact-type" class="text-xs font-medium mp-muted">Evidence Artifact Type</label>
                        <select id="close-artifact-type" wire:model="closeArtifactType" class="mp-control w-full">
                            @foreach($artifactLabels as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('closeArtifactType') <span class="text-xs" style="color: var(--mp-danger-fg);">{{ $message }}</span> @enderror
                    </div>

                    <div class="grid gap-1">
                        <label for="close-artifact-summary" class="text-xs font-medium mp-muted">Artifact Summary (Evidence Gate)</label>
                        <textarea
                            id="close-artifact-summary"
                            wire:model="closeArtifactSummary"
                            rows="3"
                            placeholder="Describe the concrete decision, owned task, deal stage move, or next locked calendar invite..."
                            class="mp-control w-full"
                        ></textarea>
                        @error('closeArtifactSummary') <span class="text-xs font-medium" style="color: var(--mp-danger-fg);" role="alert">{{ $message }}</span> @enderror
                    </div>
                @else
                    <div class="grid gap-1">
                        <label for="close-defect-code" class="text-xs font-medium mp-muted">Closed-Taxonomy Defect Code</label>
                        <select id="close-defect-code" wire:model="closeDefectCode" class="mp-control w-full">
                            <option value="">Select defect code...</option>
                            @foreach($defectLabels as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('closeDefectCode') <span class="text-xs font-medium" style="color: var(--mp-danger-fg);" role="alert">{{ $message }}</span> @enderror
                    </div>
                @endif

                <div class="grid gap-1">
                    <label for="close-topic-key" class="text-xs font-medium mp-muted">Decision Topic Key (optional — tracks re-litigation)</label>
                    <input id="close-topic-key" type="text" wire:model="closeDecisionTopicKey" placeholder="e.g. pricing-tier-v2" class="mp-control w-full" />
                </div>
            @endif

            <div class="flex justify-end gap-2 pt-2">
                <button type="button" wire:click="$set('showCloseModal', false)" class="mp-btn mp-btn-outline mp-btn-sm">Cancel</button>
                <button type="submit" class="mp-btn mp-btn-primary mp-btn-sm" data-testid="submit-close-outcome-btn">Record Outcome</button>
            </div>
        </form>
    </x-mary-modal>

    {{-- MODAL 2: Manual Paste / Import Transcript Modal --}}
    <x-mary-modal wire:model="showImportModal" title="Paste / Import Meeting Transcript" box-class="max-w-2xl" class="backdrop-blur-xs">
        <form wire:submit="submitImportTranscript" class="grid gap-3">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="grid gap-1">
                    <label for="import-provider" class="text-xs font-medium mp-muted">Source Provider</label>
                    <select id="import-provider" wire:model="importProvider" class="mp-control w-full">
                        @foreach($importProviders as $providerKey => $providerLabel)
                            <option value="{{ $providerKey }}">{{ $providerLabel }}</option>
                        @endforeach
                    </select>
                    @error('importProvider') <span class="text-xs" style="color: var(--mp-danger-fg);">{{ $message }}</span> @enderror
                </div>

                <div class="grid gap-1">
                    <label for="import-mode" class="text-xs font-medium mp-muted">Meeting Mode</label>
                    <select id="import-mode" wire:model="importMode" class="mp-control w-full">
                        <option value="external_revenue">External Revenue</option>
                        <option value="internal_ops">Internal Ops</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div class="grid gap-1">
                    <label for="import-title" class="text-xs font-medium mp-muted">Title (optional)</label>
                    <input id="import-title" type="text" wire:model="importTitle" placeholder="Auto-detected from notes" class="mp-control w-full" />
                </div>
                <div class="grid gap-1">
                    <label for="import-host" class="text-xs font-medium mp-muted">Host Name (for talk-share)</label>
                    <input id="import-host" type="text" wire:model="importHostName" placeholder="e.g. Muzikayise Khuzwayo" class="mp-control w-full" />
                </div>
                <div class="grid gap-1">
                    <label for="import-series" class="text-xs font-medium mp-muted">Series Key (optional)</label>
                    <input id="import-series" type="text" wire:model="importSeriesKey" placeholder="e.g. weekly-ops" class="mp-control w-full" />
                </div>
            </div>

            <div class="grid gap-1">
                <label for="import-transcript" class="text-xs font-medium mp-muted">Transcript or Gemini Notes Markdown</label>
                <textarea
                    id="import-transcript"
                    wire:model="importRawTranscript"
                    rows="8"
                    placeholder="Paste Google Meet Gemini Notes markdown, Fireflies/Fathom transcript, or speaker-prefixed lines (Host: ... Prospect: ...)..."
                    class="mp-control w-full font-mono text-xs"
                    required
                ></textarea>
                @error('importRawTranscript') <span class="text-xs font-medium" style="color: var(--mp-danger-fg);" role="alert">{{ $message }}</span> @enderror
            </div>

            <label class="inline-flex items-center gap-2 text-xs cursor-pointer">
                <input type="checkbox" wire:model="importCreateTasks" class="checkbox checkbox-xs" />
                <span>Automatically create CRM Tasks for owned (non-orphan) extracted actions</span>
            </label>

            <div class="flex justify-end gap-2 pt-2">
                <button type="button" wire:click="$set('showImportModal', false)" class="mp-btn mp-btn-outline mp-btn-sm">Cancel</button>
                <button type="submit" class="mp-btn mp-btn-primary mp-btn-sm" data-testid="submit-import-transcript-btn">Import &amp; Analyze</button>
            </div>
        </form>
    </x-mary-modal>
</div>
