<div class="crm-content space-y-6">
    <x-mary-header title="Channels & Identity Reputation" subtitle="Manage email mailboxes, social accounts, SMS/WhatsApp gateways, health diagnostics, warmup builders, and portable identity proofs.">
        <x-slot:actions>
            <x-mary-button
                label="Refresh Identities & Scores"
                icon="o-arrow-path"
                wire:click="refreshIdentities"
                spinner="refreshIdentities"
                class="btn-outline btn-sm"
            />
            <x-mary-button
                label="SMS / WhatsApp Settings"
                icon="o-cog-6-tooth"
                link="{{ route('laravel-crm.integrations.sms') }}"
                class="btn-outline btn-sm"
            />
        </x-slot:actions>
    </x-mary-header>

    {{-- Identity / Reputation Layer Summary Bar --}}
    <div class="grid md:grid-cols-3 gap-4" data-slot="identity-reputation-bar">
        @forelse($identities as $identity)
            @php
                $isSelected = $selectedIdentityId === $identity->id;
                $tierBadge = match ($identity->reputation_tier) {
                    'verified' => 'badge-success text-white',
                    'at_risk' => 'badge-error text-white',
                    default => 'badge-warning text-warning-content',
                };
            @endphp
            <button
                type="button"
                wire:click="selectIdentity({{ $isSelected ? 'null' : $identity->id }})"
                class="text-left rounded-box border {{ $isSelected ? 'border-primary bg-primary/5' : 'border-base-300 bg-base-100' }} p-4 transition-colors hover:border-primary/60"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <div class="font-semibold text-sm truncate">{{ $identity->name }}</div>
                        <div class="text-xs font-mono text-base-content/60">{{ $identity->slug }}</div>
                    </div>
                    <div class="text-right shrink-0">
                        <div class="text-lg font-bold tabular-nums">{{ $identity->composite_score }}/100</div>
                        <span class="badge badge-xs {{ $tierBadge }} uppercase">{{ str_replace('_', ' ', $identity->reputation_tier) }}</span>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-2 text-xs text-base-content/70 tabular-nums">
                    <span>{{ $identity->email_accounts_count }} mailboxes</span>
                    <span>·</span>
                    <span>{{ $identity->email_domain_healths_count }} domains</span>
                    <span>·</span>
                    <span>{{ $identity->social_account_healths_count }} social</span>
                    @if($identity->has_critical_spillover)
                        <span class="badge badge-xs badge-error text-white">Spillover Warning</span>
                    @endif
                    @if($identity->public_proof_enabled)
                        <span class="badge badge-xs badge-outline">Public Proof</span>
                    @endif
                </div>
            </button>
        @empty
            <div class="md:col-span-3 rounded-box border border-base-300 bg-base-100 p-4 text-sm text-base-content/70">
                No channel identities discovered yet. Click <strong>Refresh Identities & Scores</strong> to link connected email domains and social accounts.
            </div>
        @endforelse
    </div>

    {{-- 1-Click Touchpoint Discovery Banner --}}
    <div class="rounded-box border border-base-300 bg-base-100 p-4 flex flex-col lg:flex-row lg:items-center justify-between gap-4" data-slot="touchpoint-discovery-card">
        <div class="space-y-1 min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-sm font-semibold">Touchpoint Discovery &amp; Multi-Venture Triage</h2>
                @if(($discoverySummary['pending_triage'] ?? 0) > 0)
                    <span class="badge badge-xs badge-primary text-white tabular-nums">
                        {{ $discoverySummary['pending_triage'] }} pending triage
                    </span>
                @else
                    <span class="badge badge-xs badge-ghost">Queue clear</span>
                @endif
                @if(! empty($discoverySummary['last_sweep_requested_at']))
                    <span class="text-xs text-base-content/60 tabular-nums">
                        Last sweep requested {{ \Carbon\Carbon::parse($discoverySummary['last_sweep_requested_at'])->diffForHumans() }}
                    </span>
                @endif
            </div>
            <p class="text-xs text-base-content/70">
                Scan Email IMAP and signal the Companion extension to index LinkedIn inbox threads and connections into the AI triage queue without polluting your CRM pipeline.
            </p>
            <div class="flex flex-wrap items-center gap-3 text-xs text-base-content/70 tabular-nums pt-0.5">
                <span><strong>{{ $discoverySummary['promoted_lead'] ?? 0 }}</strong> promoted leads</span>
                <span>·</span>
                <span><strong>{{ $discoverySummary['saved_contact'] ?? 0 }}</strong> saved contacts</span>
                <span>·</span>
                <span><strong>{{ $discoverySummary['ignored'] ?? 0 }}</strong> shielded</span>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <x-mary-button
                label="Scan My Touchpoints"
                icon="o-magnifying-glass"
                wire:click="startTouchpointSweep"
                spinner="startTouchpointSweep"
                class="btn-primary text-white btn-sm"
            />
            <x-mary-button
                label="Triage Queue"
                icon="o-inbox-stack"
                link="{{ route('laravel-crm.channels.discovery') }}"
                class="btn-outline btn-sm"
            />
        </div>
    </div>

    {{-- Primary Channel Hub Tabs --}}
    <div class="flex flex-wrap items-center gap-2 border-b border-base-300 pb-3" role="tablist" aria-label="Channel hub sections">
        @php
            $tabs = [
                'health' => 'Channel Health & Diagnostics',
                'discovery' => 'Discovery & Triage',
                'accounts' => 'Accounts & Connectors',
                'warmup' => 'Warmup & Health Builders',
                'activity' => 'Channel Activity & Sync',
                'identity' => 'Ventures & Identity Proof',
            ];
        @endphp
        @foreach($tabs as $tabKey => $tabLabel)
            <button
                type="button"
                role="tab"
                aria-selected="{{ $activeTab === $tabKey ? 'true' : 'false' }}"
                wire:click="setTab('{{ $tabKey }}')"
                class="btn btn-sm {{ $activeTab === $tabKey ? 'btn-primary text-white' : 'btn-ghost' }}"
            >
                {{ $tabLabel }}
            </button>
        @endforeach
        @if($selectedIdentityId !== null)
            <button type="button" wire:click="selectIdentity(null)" class="btn btn-xs btn-outline ml-auto">
                Clear Identity Filter
            </button>
        @endif
    </div>

    {{-- Tab: Channel Health & Diagnostics --}}
    @if($activeTab === 'health')
        <livewire:crm-channel-health-panel />
    @endif

    {{-- Tab: Discovery & Triage --}}
    @if($activeTab === 'discovery')
        <livewire:crm-discovery-triage-queue />
    @endif

    {{-- Tab: Accounts & Connectors --}}
    @if($activeTab === 'accounts')
        <div class="space-y-6">
            <livewire:crm-email-account-index />

            <x-mary-card shadow title="Social Channel Connectors" subtitle="Live worker heartbeat, Treg profile verification & optimization consensus, backfill queue state, and pacing mode per social account.">
                @if($connectors['social']->isEmpty())
                    <p class="text-sm text-base-content/70">No social accounts tracked yet. Run a Channel Health check or launch a social outreach campaign.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th>Platform</th>
                                    <th>Account & Profile URL</th>
                                    <th>Health</th>
                                    <th>Treg Verification & Optimization</th>
                                    <th>Pacing Mode</th>
                                    <th>Worker Heartbeat</th>
                                    <th class="text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($connectors['social'] as $s)
                                    @php
                                        $verStatus = $s['verification_status'] ?? 'unverified';
                                        $verBadge = match ($verStatus) {
                                            'verified' => 'badge-success text-white',
                                            'not_found', 'failed' => 'badge-error text-white',
                                            default => 'badge-ghost',
                                        };
                                    @endphp
                                    <tr>
                                        <td class="uppercase font-semibold">{{ $s['platform'] }}</td>
                                        <td class="min-w-[220px] space-y-1">
                                            <div class="font-mono text-xs">{{ $s['account_key'] }}</div>
                                            <input
                                                type="text"
                                                wire:model.defer="socialProfileUrls.{{ $s['id'] }}"
                                                placeholder="Profile URL or @handle"
                                                aria-label="Profile URL or handle for {{ $s['platform'] }} {{ $s['account_key'] }}"
                                                class="input input-bordered input-xs w-full font-mono text-xs"
                                            />
                                        </td>
                                        <td class="tabular-nums font-semibold">{{ $s['score'] }}/100</td>
                                        <td>
                                            <div class="flex flex-col gap-1">
                                                <span class="badge badge-xs {{ $verBadge }} uppercase">
                                                    {{ str_replace('_', ' ', $verStatus) }}
                                                    @if($s['optimization_score'] !== null)
                                                        · {{ $s['optimization_score'] }}/100
                                                    @endif
                                                </span>
                                                @if($s['verified_at'])
                                                    <span class="text-[11px] text-base-content/60">Audited {{ \Carbon\Carbon::parse($s['verified_at'])->diffForHumans() }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge badge-xs {{ $s['mode'] === 'enforced' ? 'badge-warning' : 'badge-ghost' }} uppercase">
                                                {{ $s['mode'] }}{{ $s['auto_enforced'] ? ' (auto)' : '' }}
                                            </span>
                                        </td>
                                        <td class="text-xs text-base-content/70">{{ $s['last_heartbeat_at'] ? \Carbon\Carbon::parse($s['last_heartbeat_at'])->diffForHumans() : 'Never' }}</td>
                                        <td class="text-right">
                                            <div class="flex items-center justify-end gap-1.5">
                                                <x-mary-button
                                                    label="{{ $verStatus === 'verified' ? 'Re-Audit' : 'Verify via Treg' }}"
                                                    icon="o-shield-check"
                                                    wire:click="verifySocialChannel({{ $s['id'] }}, {{ $verStatus === 'verified' ? 'true' : 'false' }})"
                                                    spinner="verifySocialChannel({{ $s['id'] }})"
                                                    class="btn-xs btn-primary text-white"
                                                />
                                                <x-mary-button
                                                    label="Sync"
                                                    icon="o-arrow-path"
                                                    wire:click="syncSocialConnector({{ $s['id'] }})"
                                                    spinner="syncSocialConnector({{ $s['id'] }})"
                                                    class="btn-xs btn-outline"
                                                />
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-mary-card>

            <x-mary-card shadow title="SMS & WhatsApp Gateways">
                <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    @foreach($connectors['messaging']['drivers'] as $drv)
                        <div class="rounded-box border border-base-300 p-3 flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="text-sm font-medium truncate">{{ $drv['label'] }}</div>
                                <div class="text-xs font-mono text-base-content/60">{{ $drv['key'] }}</div>
                            </div>
                            <span class="badge badge-xs {{ $drv['configured'] ? 'badge-success text-white' : 'badge-ghost' }}">
                                {{ $drv['active'] ? 'Active' : ($drv['configured'] ? 'Ready' : 'Not set') }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </x-mary-card>
        </div>
    @endif

    {{-- Tab: Warmup & Health Builders --}}
    @if($activeTab === 'warmup')
        <div class="space-y-6">
            <x-mary-card shadow title="Cross-Inbox Email Warmup" subtitle="Automatically pair your own connected mailboxes to send & reply to natural warmup emails (tagged X-CRM-Warmup and hidden from lead timelines).">
                <x-slot:menu>
                    <x-mary-button
                        label="Run Warmup Cycle Now"
                        icon="o-fire"
                        wire:click="runCrossWarmupNow"
                        spinner="runCrossWarmupNow"
                        class="btn-primary text-white btn-xs"
                    />
                </x-slot:menu>
                <div class="overflow-x-auto">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Mailbox</th>
                                <th>Sent / Daily Cap</th>
                                <th>Cross-Inbox Warmup</th>
                                <th class="text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($connectors['email'] as $ea)
                                <tr>
                                    <td>
                                        <div class="font-medium">{{ $ea['name'] }}</div>
                                        <div class="text-xs font-mono text-base-content/60">{{ $ea['from_email'] }}</div>
                                    </td>
                                    <td class="tabular-nums">{{ $ea['sent_today'] }} / {{ $ea['daily_limit'] }}</td>
                                    <td>
                                        <span class="badge badge-xs {{ $ea['cross_warmup_enabled'] ? 'badge-success text-white' : 'badge-ghost' }}">
                                            {{ $ea['cross_warmup_enabled'] ? 'Enabled' : 'Paused' }}
                                        </span>
                                    </td>
                                    <td class="text-right">
                                        <x-mary-button
                                            label="{{ $ea['cross_warmup_enabled'] ? 'Pause' : 'Enable' }}"
                                            wire:click="toggleCrossWarmup({{ $ea['id'] }})"
                                            class="btn-xs btn-outline"
                                        />
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="text-sm text-base-content/60">No email accounts configured yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-mary-card>

            @if(! empty($dnsSnippetsByDomain))
                <x-mary-card shadow title="DNS Remediation Snippets" subtitle="Copy these DNS records into your registrar to lift sub-100 domain scores.">
                    <div class="space-y-4">
                        @foreach($dnsSnippetsByDomain as $entry)
                            <div class="rounded-box border border-base-300 p-4 space-y-2">
                                <div class="flex items-center justify-between">
                                    <span class="font-semibold font-mono text-sm">{{ $entry['domain']->domain }}</span>
                                    <span class="badge badge-sm badge-warning tabular-nums">{{ $entry['domain']->score }}/100</span>
                                </div>
                                @foreach($entry['snippets'] as $snip)
                                    <div class="rounded bg-base-200/60 p-2.5 text-xs space-y-1">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-semibold">{{ $snip['type'] }} · {{ $snip['host'] }}</span>
                                            <span class="badge badge-xs badge-success text-white tabular-nums">+{{ $snip['projected_lift'] }} pts</span>
                                        </div>
                                        <div class="font-mono break-all text-base-content/80">{{ $snip['value'] }}</div>
                                        <div class="text-base-content/60">{{ $snip['reason'] }}</div>
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                </x-mary-card>
            @endif

            <x-mary-card shadow title="Social Warmup Tracks & Health Playbooks" subtitle="3-stage recovery ramp (Stage 1 Engagement-Only → Stage 2 50% Cap → Stage 3 Full Cadence). Critical (<50) and probation accounts auto-enforce safe pacing.">
                <x-slot:menu>
                    <x-mary-button
                        label="Run Warmup Tick Now"
                        icon="o-play"
                        wire:click="runWarmupTickNow"
                        spinner="runWarmupTickNow"
                        class="btn-outline btn-xs"
                    />
                </x-slot:menu>
                <div class="space-y-4">
                    @forelse($socialPlaybooks as $entry)
                        @php
                            $s = $entry['social'];
                            $stage = $entry['stage_policy'];
                            $progress = $entry['warmup_progress'];
                            $verification = $entry['verification'];
                        @endphp
                        <div class="rounded-box border border-base-300 p-4 space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-semibold uppercase">{{ $s->platform }}</span>
                                    <span class="font-mono text-xs text-base-content/70">{{ $s->account_key }}</span>
                                    <span class="badge badge-xs badge-outline tabular-nums">{{ $s->score }}/100</span>
                                    @if($s->warmup_enabled)
                                        <span class="badge badge-xs badge-primary text-white">{{ $stage['label'] }}</span>
                                    @endif
                                    @if($s->verification_status === 'verified')
                                        <span class="badge badge-xs badge-success text-white tabular-nums">Treg Verified · {{ $s->optimization_score ?? 0 }}/100</span>
                                    @elseif($s->verification_status === 'not_found')
                                        <span class="badge badge-xs badge-error text-white">Profile Not Found</span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2">
                                    <x-mary-button
                                        label="{{ $s->warmup_enabled ? 'Disable Warmup' : 'Enable Warmup' }}"
                                        wire:click="toggleSocialWarmup({{ $s->id }})"
                                        class="btn-xs btn-outline"
                                    />
                                    <x-mary-button
                                        label="Mode: {{ ucfirst($s->mode ?: 'advisory') }}"
                                        wire:click="toggleSocialEnforcementMode({{ $s->id }})"
                                        class="btn-xs btn-ghost"
                                    />
                                </div>
                            </div>
                            @if($s->warmup_enabled && $stage['stage'] < 3)
                                <div class="flex flex-wrap items-center gap-4 text-xs text-base-content/75 tabular-nums bg-base-200/40 rounded px-3 py-2">
                                    <span><strong>Proof-of-Human Comments:</strong> {{ $progress['human_comments'] }} / {{ $progress['min_human_comments'] }}</span>
                                    <span>·</span>
                                    <span><strong>Warmup Days:</strong> {{ $progress['days_elapsed'] }} / {{ $progress['min_days'] }}</span>
                                    @if($progress['ready_to_advance'])
                                        <span class="badge badge-xs badge-success text-white">Ready to advance</span>
                                    @endif
                                </div>
                            @endif
                            @if(is_array($verification) && ! empty($verification['checks']))
                                <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-2 text-xs">
                                    @foreach($verification['checks'] as $chk)
                                        <div class="rounded border border-base-300/80 px-2.5 py-1.5 flex items-center justify-between gap-2">
                                            <span class="truncate">{{ $chk['label'] }}</span>
                                            <span class="badge badge-xs {{ $chk['passed'] ? 'badge-success text-white' : 'badge-warning' }} tabular-nums shrink-0">{{ $chk['score'] }}/{{ $chk['max_score'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                            @if(! empty($entry['items']))
                                <ul class="space-y-1.5 text-xs">
                                    @foreach($entry['items'] as $item)
                                        <li class="flex items-start justify-between gap-3 rounded bg-base-200/40 px-3 py-2">
                                            <div>
                                                <span class="font-semibold">{{ $item['title'] }}:</span>
                                                <span class="text-base-content/80">{{ $item['action'] }}</span>
                                            </div>
                                            <span class="badge badge-xs badge-success text-white shrink-0 tabular-nums">+{{ $item['projected_lift'] }} pts</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-base-content/60">No social accounts tracked yet.</p>
                    @endforelse
                </div>
            </x-mary-card>

            @if($warmupLogs->isNotEmpty())
                <x-mary-card shadow title="Recent Warmup & Enforcement Telemetry">
                    <div class="overflow-x-auto">
                        <table class="table table-xs">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Channel</th>
                                    <th>Action</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($warmupLogs as $log)
                                    <tr>
                                        <td class="text-xs text-base-content/70">{{ $log->occurred_at?->diffForHumans() }}</td>
                                        <td class="uppercase text-xs">{{ $log->channel_type }} #{{ $log->channel_id }}</td>
                                        <td class="font-mono text-xs">{{ $log->action }}</td>
                                        <td><span class="badge badge-xs badge-ghost">{{ $log->status }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-mary-card>
            @endif
        </div>
    @endif

    {{-- Tab: Channel Activity & Sync --}}
    @if($activeTab === 'activity')
        <x-mary-card shadow title="Unified Channel Activity Inspector" subtitle="Inspect inbound and outbound messages across email and social connectors, or trigger on-demand syncs.">
            <div class="grid md:grid-cols-3 gap-3 pb-4 border-b border-base-300">
                <x-mary-select
                    wire:model.live="activityPlatform"
                    label="Channel"
                    :options="[
                        ['id' => 'all', 'name' => 'All Channels'],
                        ['id' => 'email', 'name' => 'Email'],
                        ['id' => 'linkedin', 'name' => 'LinkedIn'],
                        ['id' => 'x', 'name' => 'X (Twitter)'],
                        ['id' => 'instagram', 'name' => 'Instagram'],
                        ['id' => 'facebook', 'name' => 'Facebook'],
                        ['id' => 'skool', 'name' => 'Skool'],
                    ]"
                />
                <x-mary-select
                    wire:model.live="activityDirection"
                    label="Direction"
                    :options="[
                        ['id' => 'all', 'name' => 'Inbound & Outbound'],
                        ['id' => 'inbound', 'name' => 'Inbound'],
                        ['id' => 'outbound', 'name' => 'Outbound'],
                    ]"
                />
                <x-mary-input
                    wire:model.live.debounce.300ms="activitySearch"
                    label="Search body / handle / account"
                    placeholder="Filter messages..."
                />
            </div>

            <div class="flex flex-wrap gap-2 py-3 border-b border-base-300">
                @foreach($connectors['email'] as $ea)
                    <x-mary-button
                        label="Sync IMAP: {{ $ea['from_email'] }}"
                        icon="o-arrow-path"
                        wire:click="syncEmailConnector({{ $ea['id'] }})"
                        spinner="syncEmailConnector({{ $ea['id'] }})"
                        class="btn-xs btn-outline"
                    />
                @endforeach
            </div>

            <div class="divide-y divide-base-300 pt-2">
                @forelse($activities as $act)
                    <div class="py-3 flex flex-col md:flex-row md:items-start justify-between gap-2 text-sm">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="badge badge-xs badge-outline uppercase">{{ $act->platform }}</span>
                                <span class="badge badge-xs {{ $act->direction === 'inbound' ? 'badge-success text-white' : 'badge-ghost' }} uppercase">{{ $act->direction }}</span>
                                <span class="font-mono text-xs text-base-content/70">{{ $act->account_key }}</span>
                                @if($act->sender_handle)
                                    <span class="text-xs text-base-content/60">↔ {{ $act->sender_handle }}</span>
                                @endif
                            </div>
                            <p class="text-xs text-base-content/85 whitespace-pre-line">{{ \Illuminate\Support\Str::limit((string) $act->body, 280) }}</p>
                        </div>
                        <div class="text-xs text-base-content/60 shrink-0 tabular-nums">
                            {{ $act->occurred_at?->diffForHumans() }}
                        </div>
                    </div>
                @empty
                    <div class="py-6 text-center text-sm text-base-content/60">No matching channel activity found.</div>
                @endforelse
            </div>
        </x-mary-card>
    @endif

    {{-- Tab: Ventures & Portable Identity Proof --}}
    @if($activeTab === 'identity')
        <div class="space-y-6">
            <x-mary-card shadow title="Venture AI Classification Context" subtitle="Define each venture or brand identity so the AI triage classifier routes discovered prospects to the right pipeline and label (e.g., Alchemy vs. Dubstrata).">
                <x-slot:menu>
                    <x-mary-button
                        label="{{ $showAddVentureForm ? 'Close Form' : 'Add Venture / Identity' }}"
                        icon="{{ $showAddVentureForm ? 'o-x-mark' : 'o-plus' }}"
                        wire:click="toggleAddVentureForm"
                        class="btn-outline btn-xs"
                    />
                </x-slot:menu>

                @if($showAddVentureForm)
                    <form wire:submit="createVentureIdentity" class="rounded-box border border-base-300 bg-base-200/30 p-4 mb-4 space-y-3">
                        <div class="grid md:grid-cols-2 gap-3">
                            <x-mary-input
                                wire:model="newVentureName"
                                label="Venture / Brand Name"
                                placeholder="e.g., Dubstrata"
                                required
                            />
                            <x-mary-textarea
                                wire:model="newVentureContext"
                                label="AI Classification Context"
                                placeholder="e.g., Quantitative trading, algorithmic backtesting, institutional partners, Dubstrata Pty Ltd"
                                rows="2"
                            />
                        </div>
                        <div class="flex justify-end">
                            <x-mary-button
                                label="Save Venture Identity"
                                type="submit"
                                spinner="createVentureIdentity"
                                class="btn-primary text-white btn-xs"
                            />
                        </div>
                    </form>
                @endif

                <div class="space-y-4">
                    @forelse($identities as $identity)
                        <div class="rounded-box border border-base-300 p-4 space-y-3">
                            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                                <div class="space-y-1 min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-semibold">{{ $identity->name }}</span>
                                        <span class="font-mono text-xs text-base-content/60">{{ $identity->slug }}</span>
                                        <span class="badge badge-xs badge-outline tabular-nums">{{ $identity->composite_score }}/100 · {{ strtoupper($identity->reputation_tier) }}</span>
                                    </div>
                                    @if($identity->public_proof_enabled)
                                        <div class="text-xs space-x-3">
                                            <a href="{{ route('laravel-crm.identity-proof.show', ['slug' => $identity->slug]) }}" target="_blank" class="link link-primary">
                                                Public Reputation Card
                                            </a>
                                            <a href="{{ route('laravel-crm.identity-proof.json', ['slug' => $identity->slug]) }}" target="_blank" class="link link-primary font-mono">
                                                Signed JSON Manifest
                                            </a>
                                        </div>
                                    @else
                                        <div class="text-xs text-base-content/60">Public proof is currently disabled (returns HTTP 404).</div>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-2 shrink-0">
                                    <x-mary-button
                                        label="{{ $identity->public_proof_enabled ? 'Disable Public Proof' : 'Enable Public Proof' }}"
                                        wire:click="togglePublicProof({{ $identity->id }})"
                                        class="btn-xs {{ $identity->public_proof_enabled ? 'btn-outline btn-error' : 'btn-primary text-white' }}"
                                    />
                                    @if($identity->public_proof_enabled)
                                        <x-mary-button
                                            label="Rotate Signing Key"
                                            wire:click="rotateProofSecret({{ $identity->id }})"
                                            class="btn-xs btn-outline"
                                        />
                                    @endif
                                </div>
                            </div>

                            <div class="border-t border-base-300 pt-3 flex flex-col md:flex-row md:items-end gap-3">
                                <div class="flex-1">
                                    <label for="venture-context-{{ $identity->id }}" class="block text-xs font-medium text-base-content/80 mb-1">
                                        AI Classification Context for {{ $identity->name }}
                                    </label>
                                    <textarea
                                        id="venture-context-{{ $identity->id }}"
                                        wire:model="classificationContexts.{{ $identity->id }}"
                                        rows="2"
                                        placeholder="Describe target buyers, topics, and keywords for {{ $identity->name }}..."
                                        class="textarea textarea-bordered textarea-sm w-full text-xs"
                                    ></textarea>
                                </div>
                                <div class="shrink-0">
                                    <x-mary-button
                                        label="Save Context"
                                        icon="o-check"
                                        aria-label="Save AI classification context for {{ $identity->name }}"
                                        wire:click="saveClassificationContext({{ $identity->id }})"
                                        spinner="saveClassificationContext({{ $identity->id }})"
                                        class="btn-outline btn-xs"
                                    />
                                </div>
                            </div>
                        </div>
                    @empty
                        <p class="text-sm text-base-content/60">No identities available yet. Click <strong>Add Venture / Identity</strong> above to create one.</p>
                    @endforelse
                </div>
            </x-mary-card>
        </div>
    @endif
</div>
