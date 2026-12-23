<div class="mx-auto max-w-6xl space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight flex items-center gap-2">
                <x-mary-icon name="o-bolt" class="w-6 h-6 text-primary" />
                <span>Opportunities Radar</span>
            </h1>
            <p class="text-sm text-base-content/60">
                High-intent conversations across Reddit, X, LinkedIn, Facebook, Instagram, Hacker News &amp; Google SERP — drafted in your Voice DNA with helpful public replies + 1:1 DM bridges.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <x-mary-button
                label="Verify &amp; Sync"
                icon="o-shield-check"
                wire:click="reconcileOpportunities"
                spinner="reconcileOpportunities"
                class="btn-outline btn-sm"
            />
            <button
                type="button"
                wire:click="$toggle('showTargetingPanel')"
                aria-expanded="{{ $showTargetingPanel ? 'true' : 'false' }}"
                class="btn btn-sm {{ $showTargetingPanel ? 'btn-primary' : 'btn-outline' }}"
            >
                <x-mary-icon name="o-adjustments-horizontal" class="w-4 h-4" />
                <span>Targeting &amp; Weights</span>
            </button>
            <x-mary-button
                label="Voice & Content DNA"
                icon="o-microphone"
                link="{{ route('laravel-crm.outreach-posts.brand-voices') }}"
                class="btn-outline btn-sm"
            />
            @if ($autoDiscoverEnabled)
                <x-mary-badge
                    value="Auto-Scan · Every {{ $autoDiscoverIntervalHours }}h{{ $lastDiscoveredAt ? ' · Last '.$lastDiscoveredAt->diffForHumans() : '' }}"
                    class="badge-info badge-soft"
                />
            @endif
        </div>
    </div>

    {{-- Collapsible Workspace Targeting & Platform Weights Panel --}}
    @if ($showTargetingPanel)
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-4 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-base-content">Discovery Weights &amp; ICP Keywords</h2>
                    <p class="text-xs text-base-content/60">
                        Control per-scan platform caps and SERP-first priority order (Serper primary, Treg fallback). Reddit runs SERP-only (score 70+) to protect your 10-minute rate limit.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    @foreach ($weightPresets as $presetKey => $preset)
                        <button
                            type="button"
                            wire:click="applyWeightPreset('{{ $presetKey }}')"
                            class="btn btn-xs btn-ghost border border-base-content/15"
                        >
                            {{ $preset['label'] }}
                        </button>
                    @endforeach
                </div>
            </div>

            @php
                $platformLabels = [
                    'linkedin' => 'LinkedIn',
                    'facebook' => 'Facebook',
                    'x' => 'X (Twitter)',
                    'hackernews' => 'Hacker News',
                    'instagram' => 'Instagram',
                    'reddit' => 'Reddit (SERP-only)',
                ];
                $weightTotal = max(1, array_sum(array_map('intval', $platformWeights)));
            @endphp

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div class="space-y-2.5">
                    <div class="flex items-center justify-between text-xs text-base-content/70">
                        <span class="font-medium">Platform Allocation (set 0 to disable)</span>
                        <span class="tabular-nums">Total budget: 15 / scan</span>
                    </div>

                    @foreach ($platformLabels as $platKey => $platLabel)
                        @php
                            $wVal = (int) ($platformWeights[$platKey] ?? 0);
                            $pct = $wVal > 0 ? (int) round(($wVal / $weightTotal) * 100) : 0;
                            $capVal = (int) ($previewCaps[$platKey] ?? 0);
                        @endphp
                        <div class="space-y-1">
                            <div class="flex items-center justify-between text-xs">
                                <label for="weight-{{ $platKey }}" class="font-medium text-base-content">{{ $platLabel }}</label>
                                <span class="tabular-nums text-base-content/70">
                                    {{ $pct }}% · cap {{ $capVal }}/scan
                                </span>
                            </div>
                            <input
                                id="weight-{{ $platKey }}"
                                type="range"
                                min="0"
                                max="100"
                                step="5"
                                wire:model.live="platformWeights.{{ $platKey }}"
                                class="range range-xs range-primary w-full"
                            />
                        </div>
                    @endforeach

                    @if (! empty($previewOrder))
                        <p class="text-[11px] text-base-content/60 pt-1">
                            SERP-first fetch order: {{ implode(' -> ', array_map('ucfirst', $previewOrder)) }}
                        </p>
                    @endif
                </div>

                <div class="space-y-2 flex flex-col">
                    <label for="opp-icp-keywords" class="text-xs font-medium text-base-content">
                        ICP Search Keywords (one per line, max 15 — hydrated from website screening)
                    </label>
                    <textarea
                        id="opp-icp-keywords"
                        wire:model="icpKeywordsText"
                        rows="5"
                        placeholder="sales automation&#10;cold email deliverability&#10;outbound CRM alternatives"
                        class="textarea textarea-bordered w-full text-xs leading-relaxed"
                    ></textarea>

                    <label for="opp-ig-target-handles" class="text-xs font-medium text-base-content pt-1">
                        Instagram Target Creator / Competitor Handles (comma or newline separated)
                    </label>
                    <textarea
                        id="opp-ig-target-handles"
                        wire:model="instagramTargetHandlesText"
                        rows="3"
                        placeholder="@hormozi&#10;@hubspot, @apolloio"
                        class="textarea textarea-bordered w-full text-xs leading-relaxed"
                    ></textarea>
                    <span class="text-[11px] text-base-content/60">
                        Mines buyer-intent comments under these accounts' recent posts (falls back to niche hashtags when blank).
                    </span>
                    <div class="flex items-center justify-between gap-2 pt-1">
                        <span class="text-[11px] text-base-content/60">
                            Used by both manual Discover and 6h Auto-Scan.
                        </span>
                        <button
                            type="button"
                            wire:click="saveTargetingSettings"
                            wire:loading.attr="disabled"
                            class="btn btn-sm btn-primary"
                        >
                            Save Targeting
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Discovery Bar --}}
    <form wire:submit="discover" class="rounded-2xl border border-base-content/10 bg-base-100 p-4 space-y-3">
        <div class="flex flex-wrap items-center gap-3">
            <div class="flex-1 min-w-[240px]">
                <label for="opp-search-query" class="sr-only">Search keyword</label>
                <input
                    id="opp-search-query"
                    type="text"
                    wire:model="searchQuery"
                    placeholder="Enter your category, competitor, or problem (e.g. cold email warmup, Smartlead, CRM automation)..."
                    class="input input-bordered w-full text-sm"
                />
            </div>
            <x-mary-button
                label="Discover Opportunities"
                icon="o-magnifying-glass"
                type="submit"
                class="btn-primary"
                spinner="discover"
                :disabled="! $discoveryUsage['allowed']"
            />
        </div>

        @if ($discoveryUsage['limit'] !== null)
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-base-content/70">
                <span class="tabular-nums">
                    Manual discoveries (24h):
                    <strong class="{{ $discoveryUsage['allowed'] ? 'text-base-content' : 'text-warning' }}">
                        {{ $discoveryUsage['remaining'] }} of {{ $discoveryUsage['limit'] }} remaining
                    </strong>
                    @if ($discoveryUsage['tier'])
                        · {{ ucfirst((string) $discoveryUsage['tier']) }} plan
                    @endif
                </span>
                @if (($discoveryUsage['tier'] ?? null) === 'ignition' && ! empty($checkoutUrls['velocity_upgrade']) && $discoveryUsage['allowed'])
                    <a href="{{ $checkoutUrls['velocity_upgrade'] }}" target="_blank" rel="noopener" class="link link-primary font-medium">
                        Need more daily scans? Upgrade to Velocity
                    </a>
                @endif
            </div>
        @endif

        @if (! $discoveryUsage['allowed'])
            <div class="rounded-xl border border-warning/40 bg-warning/10 p-3.5 flex flex-wrap items-center justify-between gap-3">
                <div class="text-xs sm:text-sm space-y-0.5">
                    <p class="font-semibold text-base-content">Daily Discovery Limit Reached</p>
                    <p class="text-base-content/80">{{ $discoveryUsage['reason'] }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    @if (($discoveryUsage['tier'] ?? null) === 'ignition' && ! empty($checkoutUrls['velocity_upgrade']))
                        <a href="{{ $checkoutUrls['velocity_upgrade'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-primary text-white">
                            Upgrade to Velocity
                        </a>
                    @elseif (($discoveryUsage['tier'] ?? null) === 'velocity' && ! empty($checkoutUrls['scale_upgrade']))
                        <a href="{{ $checkoutUrls['scale_upgrade'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-primary text-white">
                            Upgrade to Scale (Unlimited)
                        </a>
                    @endif
                </div>
            </div>
        @endif

        @if (! empty($savedKeywords))
            <div class="flex flex-wrap items-center gap-1.5 text-xs">
                <span class="text-base-content/50 font-medium">ICP keywords:</span>
                @foreach (array_slice($savedKeywords, 0, 8) as $kw)
                    <button
                        type="button"
                        wire:click="$set('searchQuery', {{ \Illuminate\Support\Js::from($kw) }})"
                        class="badge badge-sm cursor-pointer {{ $searchQuery === $kw ? 'badge-primary' : 'badge-ghost hover:badge-outline' }}"
                    >
                        {{ $kw }}
                    </button>
                @endforeach
            </div>
        @endif

        @if (! empty($lastSourceStatus))
            <div class="flex flex-wrap items-center gap-2 pt-2 border-t border-base-content/10 text-xs">
                <span class="text-base-content/50 font-medium">Last scan sources:</span>
                @foreach ($lastSourceStatus as $sourceKey => $info)
                    @php
                        $badgeClass = match ($info['status'] ?? 'error') {
                            'ok' => 'badge-success badge-soft',
                            'empty' => 'badge-ghost',
                            'skipped' => 'badge-ghost opacity-70',
                            default => 'badge-warning badge-soft',
                        };
                    @endphp
                    <span class="badge badge-sm {{ $badgeClass }}" title="{{ $info['message'] ?? '' }}">
                        {{ strtoupper($sourceKey) }}: {{ $info['count'] ?? 0 }}
                        @if (($info['status'] ?? '') === 'error')
                            ({{ \Illuminate\Support\Str::limit((string) ($info['message'] ?? 'err'), 28) }})
                        @endif
                    </span>
                @endforeach
            </div>
        @endif
    </form>

    {{-- Filters & Criteria Bar --}}
    <div class="rounded-2xl border border-base-content/10 bg-base-100 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="tabs tabs-boxed bg-base-200/60 border border-base-content/10">
                <button type="button" wire:click="$set('statusFilter', 'new')" class="tab {{ $statusFilter === 'new' ? 'tab-active' : '' }}">New ({{ $counts['new'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'attempted')" class="tab {{ $statusFilter === 'attempted' ? 'tab-active' : '' }}">Attempted ({{ $counts['attempted'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'pending_access')" class="tab {{ $statusFilter === 'pending_access' ? 'tab-active' : '' }}">Pending Access ({{ $counts['pending_access'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'acted')" class="tab {{ $statusFilter === 'acted' ? 'tab-active' : '' }}">Engaged ({{ $counts['acted'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'promoted')" class="tab {{ $statusFilter === 'promoted' ? 'tab-active' : '' }}">Promoted ({{ $counts['promoted'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'all')" class="tab {{ $statusFilter === 'all' ? 'tab-active' : '' }}">All</button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <div class="min-w-[200px]">
                    <label for="opp-feed-search" class="sr-only">Filter discovered opportunities</label>
                    <input
                        id="opp-feed-search"
                        type="search"
                        wire:model.live.debounce.250ms="feedSearch"
                        placeholder="Filter feed by keyword, author, topic..."
                        class="input input-bordered input-sm w-full"
                    />
                </div>
                @if ($activeFilterCount > 0)
                    <button type="button" wire:click="resetFilters" class="btn btn-ghost btn-sm text-base-content/70">
                        Reset ({{ $activeFilterCount }})
                    </button>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 pt-2 border-t border-base-content/10">
            <select wire:model.live="platformFilter" class="select select-bordered select-sm" aria-label="Filter by platform">
                <option value="all">All Platforms</option>
                <option value="reddit">Reddit</option>
                <option value="x">X (Twitter)</option>
                <option value="linkedin">LinkedIn</option>
                <option value="facebook">Facebook</option>
                <option value="instagram">Instagram</option>
                <option value="hackernews">Hacker News</option>
                <option value="web">Web / Forums</option>
            </select>

            <select wire:model.live="minIntentScore" class="select select-bordered select-sm" aria-label="Filter by minimum intent score">
                <option value="0">Any Intent Score</option>
                <option value="85">Hot Intent (85+)</option>
                <option value="75">Strong Intent (75+)</option>
                <option value="60">Qualified (60+)</option>
            </select>

            <select wire:model.live="recencyFilter" class="select select-bordered select-sm" aria-label="Filter by freshness">
                <option value="all">Any Freshness</option>
                <option value="24h">Last 24 Hours</option>
                <option value="7d">Last 7 Days</option>
                <option value="14d">Last 14 Days</option>
            </select>

            <select wire:model.live="typeFilter" class="select select-bordered select-sm" aria-label="Filter by action type">
                <option value="all">All Action Types</option>
                <option value="comment_post">Comment on Post</option>
                <option value="high_intent_dm">High-Intent Reply + DM</option>
            </select>

            <select wire:model.live="relationshipFilter" class="select select-bordered select-sm" aria-label="Filter by profile relationship">
                <option value="all">All Profiles</option>
                <option value="warming">Tracked / Warming ({{ $counts['warming'] }})</option>
            </select>

            <select wire:model.live="dmFilter" class="select select-bordered select-sm" aria-label="Filter by paired DM readiness">
                <option value="all">All Drafts</option>
                <option value="has_dm">Has 1:1 DM Ready</option>
            </select>

            <select wire:model.live="sortBy" class="select select-bordered select-sm ml-auto" aria-label="Sort opportunities">
                <option value="intent">Sort: Highest Intent</option>
                <option value="newest">Sort: Most Recent</option>
                <option value="touches">Sort: Most Tracked Touches</option>
            </select>
        </div>
    </div>

    {{-- Opportunity Feed --}}
    @if ($opportunities->isEmpty())
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-10 text-center space-y-3">
            <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-primary/10 text-primary">
                <x-mary-icon name="o-bolt" class="w-6 h-6" />
            </div>
            <h2 class="text-lg font-semibold">No opportunities in this view yet</h2>
            <p class="text-sm text-base-content/60 max-w-md mx-auto">
                Click <strong>Discover Opportunities</strong> above to scan Reddit, X, LinkedIn, Hacker News, and high-intent search threads matching your category.
            </p>
        </div>
    @else
        <div class="space-y-4">
            @foreach ($opportunities as $opp)
                @php
                    $activeMode = $selectedModes[$opp->id] ?? $opp->draft_mode ?? 'helpful';
                    $activeSize = $selectedSizes[$opp->id] ?? $opp->draft_size ?? 'medium';
                    $history = is_array($opp->draft_history_json) ? $opp->draft_history_json : [];
                    $boostDelta = ($opp->base_intent_score !== null && $opp->intent_score > $opp->base_intent_score)
                        ? ($opp->intent_score - $opp->base_intent_score)
                        : 0;
                @endphp
                <article
                    wire:key="opp-{{ $opp->id }}"
                    x-data="{ copiedReply: false, copiedDm: false, showHistory: false }"
                    class="rounded-2xl border border-base-content/10 bg-base-100 p-5 space-y-4"
                >
                    {{-- Header Badges --}}
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="space-y-1.5 min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <span class="badge badge-neutral badge-sm uppercase font-mono">{{ $opp->platform }}</span>
                                <span class="badge {{ $opp->type === 'high_intent_dm' ? 'badge-warning' : 'badge-info' }} badge-soft badge-sm">
                                    {{ $opp->type === 'high_intent_dm' ? 'High-Intent Reply + DM' : 'Comment on Post' }}
                                </span>
                                <span class="badge {{ $opp->intent_score >= 80 ? 'badge-success' : 'badge-outline' }} badge-sm font-mono tabular-nums">
                                    Intent {{ $opp->intent_score }}/100
                                    @if ($boostDelta > 0)
                                        (+{{ $boostDelta }} repeat)
                                    @endif
                                </span>
                                @if ($opp->status === 'attempted')
                                    <span class="badge badge-info badge-soft badge-sm font-medium">
                                        Attempted · Awaiting Confirmation
                                    </span>
                                @elseif ($opp->status === 'pending_access')
                                    <span class="badge badge-warning badge-soft badge-sm font-medium">
                                        Pending Access{{ $opp->stageReasonLabel() ? ' · '.$opp->stageReasonLabel() : '' }}
                                    </span>
                                @elseif ($opp->status === 'promoted' && $opp->auto_promoted_at)
                                    <span class="badge badge-success badge-soft badge-sm font-medium">
                                        {{ $opp->stageReasonLabel() ?: 'Auto-Promoted' }}
                                    </span>
                                @endif
                                @if ($opp->author_touchpoint_count > 0)
                                    <span class="badge badge-secondary badge-soft badge-sm font-medium">
                                        Tracked Profile · {{ $opp->author_touchpoint_count }} prior {{ \Illuminate\Support\Str::plural('touch', $opp->author_touchpoint_count) }}
                                    </span>
                                @endif
                                @if ($opp->matched_keyword)
                                    <span class="text-base-content/50">Matched: "{{ $opp->matched_keyword }}"</span>
                                @endif
                            </div>
                            <h3 class="text-base font-semibold text-base-content">
                                {{ $opp->author_name ?: 'Prospect' }}
                                @if ($opp->title)
                                    <span class="font-normal text-base-content/70">— {{ \Illuminate\Support\Str::limit($opp->title, 110) }}</span>
                                @endif
                            </h3>
                        </div>

                        <a
                            href="{{ $opp->source_url }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="btn btn-ghost btn-xs shrink-0"
                        >
                            View Original ↗
                        </a>
                    </div>

                    <p class="text-sm text-base-content/80 whitespace-pre-line line-clamp-4">{{ $opp->snippet }}</p>

                    @if ($opp->intent_reason)
                        <p class="text-xs text-base-content/60">
                            <strong>Why it matched:</strong> {{ $opp->intent_reason }}
                        </p>
                    @endif

                    {{-- Step 1: Public Reply Draft + Redraft Angle Switcher --}}
                    <div class="rounded-xl border border-primary/20 bg-primary/5 p-4 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-[11px] font-mono uppercase tracking-wider text-primary font-semibold">
                                Step 1 · Public Reply (Non-Pitch · No Links)
                            </div>
                            <div class="flex items-center gap-2">
                                <select
                                    wire:model="selectedSizes.{{ $opp->id }}"
                                    class="select select-bordered select-xs"
                                    aria-label="Draft length for opportunity {{ $opp->id }}"
                                >
                                    @foreach ($sizeOptions as $sizeOpt)
                                        <option value="{{ $sizeOpt['id'] }}">{{ $sizeOpt['label'] }}</option>
                                    @endforeach
                                </select>
                                @if (count($history) > 0)
                                    <button type="button" @click="showHistory = !showHistory" class="btn btn-ghost btn-xs">
                                        History ({{ count($history) }})
                                    </button>
                                @endif
                            </div>
                        </div>

                        {{-- 8 Comment Copilot Angles --}}
                        <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Choose comment angle for opportunity {{ $opp->id }}">
                            @foreach ($modeOptions as $modeOpt)
                                <button
                                    type="button"
                                    wire:click="redraft({{ $opp->id }}, '{{ $modeOpt['id'] }}')"
                                    wire:loading.attr="disabled"
                                    wire:target="redraft({{ $opp->id }}, '{{ $modeOpt['id'] }}')"
                                    title="{{ $modeOpt['description'] }}"
                                    class="btn btn-xs {{ $activeMode === $modeOpt['id'] ? 'btn-primary' : 'btn-outline border-base-content/20' }}"
                                >
                                    {{ $modeOpt['short_label'] }}
                                </button>
                            @endforeach
                        </div>

                        <textarea
                            wire:model="editableDrafts.{{ $opp->id }}"
                            rows="3"
                            aria-label="Public reply draft for opportunity {{ $opp->id }}"
                            class="textarea textarea-bordered w-full text-sm bg-base-100 leading-relaxed"
                            placeholder="Click any angle above to draft a reply in your Voice DNA..."
                        ></textarea>

                        {{-- Custom Steer + Redraft Controls --}}
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                type="text"
                                wire:model="customInstructions.{{ $opp->id }}"
                                placeholder="Optional steer (e.g. challenge their assumption on X, mention 2 alternatives, keep under 15 words)..."
                                aria-label="Custom steer instruction for opportunity {{ $opp->id }}"
                                class="input input-bordered input-xs flex-1 min-w-[200px] bg-base-100"
                            />
                            <x-mary-button
                                label="Redraft"
                                icon="o-arrow-path"
                                wire:click="redraft({{ $opp->id }})"
                                spinner="redraft({{ $opp->id }})"
                                class="btn-primary btn-xs"
                            />
                            <x-mary-button
                                label="Save Edit"
                                wire:click="saveDraftEdits({{ $opp->id }})"
                                spinner="saveDraftEdits({{ $opp->id }})"
                                class="btn-ghost btn-xs"
                            />
                        </div>

                        @if (count($history) > 0)
                            <div x-show="showHistory" x-cloak class="pt-2 border-t border-primary/15 space-y-1.5">
                                <div class="text-[11px] font-medium text-base-content/60">Previous drafts (click to restore):</div>
                                @foreach ($history as $hIdx => $entry)
                                    <button
                                        type="button"
                                        wire:click="restoreDraftVersion({{ $opp->id }}, {{ $hIdx }})"
                                        class="w-full text-left text-xs rounded-lg border border-base-content/10 bg-base-100 p-2 hover:border-primary/40 transition"
                                    >
                                        <span class="badge badge-ghost badge-xs uppercase mr-1">{{ $entry['mode'] ?? 'draft' }}</span>
                                        <span class="text-base-content/80">{{ \Illuminate\Support\Str::limit((string) ($entry['draft'] ?? ''), 150) }}</span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    {{-- Step 2: Paired 1:1 DM Follow-up (Panoski Play) --}}
                    <div class="rounded-xl border border-base-content/10 bg-base-200/40 p-3.5 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="text-[11px] font-mono uppercase tracking-wider text-base-content/70 font-semibold">
                                Step 2 · Paired 1:1 DM Bridge (OP / Active Seekers)
                            </div>
                            <div class="flex items-center gap-1.5">
                                <x-mary-button
                                    label="{{ ! empty($editableDmDrafts[$opp->id]) ? 'Redraft DM' : 'Draft 1:1 DM' }}"
                                    icon="o-chat-bubble-left-right"
                                    wire:click="redraftDm({{ $opp->id }})"
                                    spinner="redraftDm({{ $opp->id }})"
                                    class="btn-outline btn-xs"
                                />
                                @if (! empty($editableDmDrafts[$opp->id]))
                                    <button
                                        type="button"
                                        class="btn btn-ghost btn-xs"
                                        @click="
                                            navigator.clipboard?.writeText($wire.get('editableDmDrafts.{{ $opp->id }}') || '');
                                            copiedDm = true;
                                            setTimeout(() => copiedDm = false, 2000);
                                        "
                                    >
                                        <span x-show="!copiedDm">Copy DM</span>
                                        <span x-show="copiedDm" class="text-success">DM Copied!</span>
                                    </button>
                                @endif
                            </div>
                        </div>

                        @if (! empty($editableDmDrafts[$opp->id]))
                            <textarea
                                wire:model="editableDmDrafts.{{ $opp->id }}"
                                rows="2"
                                aria-label="Paired 1:1 DM draft for opportunity {{ $opp->id }}"
                                class="textarea textarea-bordered w-full text-sm bg-base-100"
                            ></textarea>
                        @else
                            <p class="text-xs text-base-content/50">
                                Click <strong>Draft 1:1 DM</strong> to generate a short conversational DM ("Hey, saw you're [problem]. I built a tool that [fix]. Want to try it out?").
                            </p>
                        @endif
                    </div>

                    {{-- Action Bar + Stage Transitions + Dismiss --}}
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-base-content/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="btn btn-primary btn-sm"
                                aria-label="Engage via Extension for opportunity {{ $opp->id }}"
                                @click="
                                    const draftText = $wire.get('editableDrafts.{{ $opp->id }}') || '';
                                    navigator.clipboard?.writeText(draftText);
                                    window.dispatchEvent(new CustomEvent('alchemy-extension-engage', { detail: { id: {{ $opp->id }}, platform: {{ \Illuminate\Support\Js::from($opp->platform) }}, url: {{ \Illuminate\Support\Js::from($opp->source_url) }}, draft: draftText } }));
                                    window.open({{ \Illuminate\Support\Js::from($opp->source_url) }}, '_blank', 'noopener');
                                    $wire.markAttempted({{ $opp->id }});
                                "
                            >
                                Engage via Extension
                            </button>

                            <button
                                type="button"
                                class="btn btn-outline btn-sm"
                                aria-label="Copy draft and open opportunity {{ $opp->id }}"
                                @click="
                                    const draftText = $wire.get('editableDrafts.{{ $opp->id }}') || '';
                                    navigator.clipboard?.writeText(draftText);
                                    copiedReply = true;
                                    setTimeout(() => copiedReply = false, 2000);
                                    window.open({{ \Illuminate\Support\Js::from($opp->source_url) }}, '_blank', 'noopener');
                                    $wire.markAttempted({{ $opp->id }});
                                "
                            >
                                <span x-show="!copiedReply">Copy &amp; Open</span>
                                <span x-show="copiedReply" class="text-success">Copied &amp; Opened!</span>
                            </button>

                            @if (in_array($opp->status, ['new', 'attempted', 'pending_access', 'saved'], true))
                                <button
                                    type="button"
                                    wire:click="markActed({{ $opp->id }})"
                                    wire:loading.attr="disabled"
                                    aria-label="Confirm engaged for opportunity {{ $opp->id }}"
                                    class="btn btn-success btn-sm"
                                >
                                    Confirm Engaged
                                </button>
                            @endif

                            @if (in_array($opp->status, ['new', 'attempted', 'acted', 'saved'], true))
                                <details class="dropdown dropdown-top">
                                    <summary class="btn btn-warning btn-outline btn-sm list-none">
                                        Pending Access ▾
                                    </summary>
                                    <ul class="dropdown-content z-20 menu p-1.5 shadow bg-base-100 rounded-xl border border-base-content/15 w-52 text-xs">
                                        @foreach ($pendingAccessReasons as $reasonKey => $reasonLabel)
                                            <li>
                                                <button
                                                    type="button"
                                                    wire:click="markPendingAccess({{ $opp->id }}, '{{ $reasonKey }}')"
                                                    onclick="this.closest('details')?.removeAttribute('open')"
                                                >
                                                    {{ $reasonLabel }}
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endif

                            @if ($opp->lead_id)
                                <a href="{{ route('laravel-crm.leads.show', $opp->lead_id) }}" class="btn btn-success btn-soft btn-sm">
                                    View Lead #{{ $opp->lead_id }}
                                </a>
                            @else
                                <x-mary-button
                                    label="Promote to Lead"
                                    class="btn-neutral btn-sm"
                                    wire:click="promoteToLead({{ $opp->id }})"
                                    spinner="promoteToLead({{ $opp->id }})"
                                />
                            @endif
                        </div>

                        @if ($opp->status !== 'dismissed')
                            <div class="flex items-center gap-1">
                                @if (in_array($opp->status, ['new', 'attempted', 'pending_access', 'saved'], true))
                                    <button
                                        type="button"
                                        wire:click="dismiss({{ $opp->id }}, 'comments_locked')"
                                        aria-label="Dismiss opportunity {{ $opp->id }} as comments locked"
                                        class="btn btn-ghost btn-xs text-base-content/60"
                                    >
                                        Comments Locked
                                    </button>
                                @endif
                                <x-mary-button
                                    label="Dismiss"
                                    class="btn-ghost btn-xs text-base-content/50"
                                    wire:click="dismiss({{ $opp->id }})"
                                />
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
