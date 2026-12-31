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
                wire:click="$toggle('showSavedSearchesPanel')"
                aria-expanded="{{ $showSavedSearchesPanel ? 'true' : 'false' }}"
                class="btn btn-sm {{ $showSavedSearchesPanel ? 'btn-primary' : 'btn-outline' }}"
            >
                <x-mary-icon name="o-rocket-launch" class="w-4 h-4" />
                <span>Saved Searches</span>
                @if ($savedSearches->isNotEmpty())
                    <span class="badge badge-xs badge-neutral tabular-nums">{{ $savedSearches->count() }}</span>
                @endif
            </button>
            <button
                type="button"
                wire:click="$toggle('showTargetingPanel')"
                aria-expanded="{{ $showTargetingPanel ? 'true' : 'false' }}"
                class="btn btn-sm {{ $showTargetingPanel ? 'btn-primary' : 'btn-outline' }}"
            >
                <x-mary-icon name="o-adjustments-horizontal" class="w-4 h-4" />
                <span>Targeting &amp; Weights</span>
            </button>
            <button
                type="button"
                wire:click="$toggle('showVoiceCalibrationPanel')"
                aria-expanded="{{ $showVoiceCalibrationPanel ? 'true' : 'false' }}"
                class="btn btn-sm {{ $showVoiceCalibrationPanel ? 'btn-primary' : 'btn-outline' }}"
            >
                <x-mary-icon name="o-chat-bubble-bottom-center-text" class="w-4 h-4" />
                <span>Calibrate My Voice</span>
                <span class="badge badge-xs badge-neutral tabular-nums">{{ ($voiceExemplarCounts['public'] ?? 0) + ($voiceExemplarCounts['direct'] ?? 0) }}</span>
            </button>
            <x-mary-button
                label="Voice & Content DNA"
                icon="o-microphone"
                link="{{ route('laravel-crm.outreach-posts.brand-voices') }}"
                class="btn-outline btn-sm"
            />
            @if ($autoDiscoverEnabled)
                @php
                    $scanTimestamp = $autoScanMeta['ran_at'] ?? $lastDiscoveredAt;
                    $scanBadgeClass = match (true) {
                        $autoScanMeta['status'] === 'skipped_no_keywords' => 'badge-warning badge-soft',
                        $autoScanMeta['status'] === 'error' || $autoScanMeta['is_stale'] => 'badge-warning badge-soft',
                        default => 'badge-info badge-soft',
                    };
                    $scanLabel = 'Auto-Scan · Every '.$autoDiscoverIntervalHours.'h';
                    if ($autoScanMeta['status'] === 'skipped_no_keywords') {
                        $scanLabel .= ' · Needs ICP keywords';
                    } elseif ($scanTimestamp) {
                        $scanLabel .= ' · Last run '.$scanTimestamp->diffForHumans();
                        if ($autoScanMeta['inserted'] > 0) {
                            $scanLabel .= ' (+'.$autoScanMeta['inserted'].')';
                        }
                    }
                @endphp
                <span
                    class="badge {{ $scanBadgeClass }} tabular-nums"
                    title="{{ $autoScanMeta['tooltip'] }}"
                >
                    {{ $scanLabel }}
                </span>
            @endif
        </div>
    </div>

    {{-- Collapsible 2-Minute Voice Calibration & Starter Packs Panel --}}
    @if ($showVoiceCalibrationPanel)
        <div class="rounded-2xl border border-primary/20 bg-base-100 p-4 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-base-content">2-Minute Voice Calibration</h2>
                    <p class="text-xs text-base-content/60">
                        Reply naturally like you're texting a friend — casual, blunt, shortform, whatever sounds like you. Every reply is saved as a real voice sample ({{ $voiceExemplarCounts['public'] ?? 0 }} public · {{ $voiceExemplarCounts['direct'] ?? 0 }} direct).
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    @foreach ($starterVoicePacks as $packKey => $pack)
                        <button
                            type="button"
                            wire:click="applyStarterVoicePack('{{ $packKey }}')"
                            wire:loading.attr="disabled"
                            title="{{ $pack['description'] }}"
                            class="btn btn-outline btn-xs"
                        >
                            {{ $pack['label'] }}
                        </button>
                    @endforeach
                </div>
            </div>

            <form wire:submit="saveVoiceCalibration" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                @foreach ($calibrationPrompts as $prompt)
                    <div class="rounded-xl border border-base-content/10 bg-base-200/40 p-3 space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-semibold text-base-content">{{ $prompt['label'] }}</span>
                            <span class="badge badge-ghost badge-xs uppercase">{{ $prompt['bucket'] }}</span>
                        </div>
                        <p class="text-xs text-base-content/75 leading-relaxed">"{{ $prompt['prompt'] }}"</p>
                        <textarea
                            wire:model="calibrationReplies.{{ $prompt['id'] }}"
                            rows="2"
                            aria-label="Your natural reply to {{ $prompt['label'] }}"
                            class="textarea textarea-bordered w-full text-xs bg-base-100"
                            placeholder="Type how you'd actually reply..."
                        ></textarea>
                    </div>
                @endforeach
                <div class="md:col-span-2 flex justify-end gap-2 pt-1">
                    <button type="button" wire:click="$set('showVoiceCalibrationPanel', false)" class="btn btn-ghost btn-sm">Cancel</button>
                    <x-mary-button type="submit" label="Save My Real Voice" icon="o-check" spinner="saveVoiceCalibration" class="btn-primary btn-sm" />
                </div>
            </form>
        </div>
    @endif

    {{-- Collapsible Saved Opportunity Searches & Campaigns Panel --}}
    @if ($showSavedSearchesPanel)
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-4 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-base-content">Saved Opportunity Searches &amp; LinkedIn Campaigns</h2>
                    <p class="text-xs text-base-content/60">
                        Save niche searches and turn any search into a priority LinkedIn campaign (Comment on post → Connect with post-context opener → DM on accept).
                    </p>
                </div>
            </div>

            <form wire:submit="saveOpportunitySearch" class="grid grid-cols-1 md:grid-cols-12 gap-3 rounded-xl border border-base-content/10 bg-base-200/40 p-3">
                <div class="md:col-span-2">
                    <label for="saved-search-platform" class="block text-xs font-medium text-base-content mb-1">Platform</label>
                    <select id="saved-search-platform" wire:model.live="newSearchPlatform" class="select select-bordered select-sm w-full">
                        <option value="linkedin">LinkedIn</option>
                        <option value="facebook">Facebook</option>
                        <option value="instagram">Instagram</option>
                        <option value="x">X (Twitter)</option>
                        <option value="reddit">Reddit (HITL)</option>
                        <option value="hackernews">Hacker News (HITL + Bridge)</option>
                    </select>
                </div>
                <div class="md:col-span-3">
                    <label for="saved-search-name" class="block text-xs font-medium text-base-content mb-1">Niche Name</label>
                    <input
                        id="saved-search-name"
                        type="text"
                        wire:model="newSearchName"
                        placeholder="e.g. Cold Email Deliverability"
                        class="input input-bordered input-sm w-full"
                    />
                </div>
                <div class="md:col-span-3">
                    <label for="saved-search-query" class="block text-xs font-medium text-base-content mb-1">Search Query</label>
                    <input
                        id="saved-search-query"
                        type="text"
                        wire:model="newSearchQuery"
                        placeholder="cold email deliverability help"
                        class="input input-bordered input-sm w-full"
                    />
                </div>
                <div class="md:col-span-1">
                    <label for="saved-search-intent" class="block text-xs font-medium text-base-content mb-1">Intent</label>
                    <input
                        id="saved-search-intent"
                        type="number"
                        min="0"
                        max="100"
                        wire:model="newSearchMinIntent"
                        class="input input-bordered input-sm w-full tabular-nums"
                    />
                </div>
                <div class="md:col-span-1">
                    <label for="saved-search-age" class="block text-xs font-medium text-base-content mb-1">Days</label>
                    <input
                        id="saved-search-age"
                        type="number"
                        min="1"
                        max="90"
                        wire:model="newSearchMaxAgeDays"
                        class="input input-bordered input-sm w-full tabular-nums"
                    />
                </div>
                <div class="md:col-span-2">
                    <label for="saved-search-schedule" class="block text-xs font-medium text-base-content mb-1">Schedule</label>
                    <select id="saved-search-schedule" wire:model="newSearchSchedule" class="select select-bordered select-sm w-full">
                        @foreach ($scheduleOptions as $schedKey => $schedLabel)
                            <option value="{{ $schedKey }}">{{ $schedLabel }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($newSearchPlatform === 'reddit')
                    <div class="md:col-span-4">
                        <label for="saved-search-target-subs" class="block text-xs font-medium text-base-content mb-1">Target Subreddits (optional CSV)</label>
                        <input
                            id="saved-search-target-subs"
                            type="text"
                            wire:model="newSearchTargetSubreddits"
                            placeholder="SaaS, sales, entrepreneur"
                            class="input input-bordered input-sm w-full"
                        />
                    </div>
                    <div class="md:col-span-3">
                        <label for="saved-search-excluded-subs" class="block text-xs font-medium text-base-content mb-1">Exclude Subreddits</label>
                        <input
                            id="saved-search-excluded-subs"
                            type="text"
                            wire:model="newSearchExcludedSubreddits"
                            placeholder="jobs, forhire"
                            class="input input-bordered input-sm w-full"
                        />
                    </div>
                    <div class="md:col-span-2">
                        <label for="saved-search-max-comments" class="block text-xs font-medium text-base-content mb-1">Max Comments</label>
                        <input
                            id="saved-search-max-comments"
                            type="number"
                            min="1"
                            max="500"
                            wire:model="newSearchMaxCommentCount"
                            class="input input-bordered input-sm w-full tabular-nums"
                        />
                    </div>
                @elseif ($newSearchPlatform === 'instagram')
                    <div class="md:col-span-4">
                        <label for="saved-search-target-handles" class="block text-xs font-medium text-base-content mb-1">Target Creator/Competitor Handles (optional)</label>
                        <input
                            id="saved-search-target-handles"
                            type="text"
                            wire:model="newSearchTargetHandles"
                            placeholder="@creator1, @competitor2 (falls back to Workspace handles)"
                            class="input input-bordered input-sm w-full"
                        />
                    </div>
                    <div class="md:col-span-5">
                        <label for="saved-search-connect-note" class="block text-xs font-medium text-base-content mb-1">
                            DM Follow-up Context (appended after post/comment opener)
                        </label>
                        <input
                            id="saved-search-connect-note"
                            type="text"
                            maxlength="300"
                            wire:model="newSearchConnectNote"
                            placeholder="happy to share the exact workflow we use for this."
                            class="input input-bordered input-sm w-full"
                        />
                    </div>
                @elseif ($newSearchPlatform === 'hackernews')
                    <div class="md:col-span-3">
                        <label for="saved-search-hn-trigger" class="block text-xs font-medium text-base-content mb-1">Cross-Channel Enrollment Trigger</label>
                        <select id="saved-search-hn-trigger" wire:model="newSearchHnTriggerMode" class="select select-bordered select-sm w-full">
                            @foreach ($hnTriggerModes as $modeKey => $modeLabel)
                                <option value="{{ $modeKey }}">{{ $modeLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="md:col-span-3">
                        <span class="block text-xs font-medium text-base-content mb-1">HN Thread Types</span>
                        <div class="flex flex-wrap gap-2 pt-1">
                            @foreach ($hnTypeOptions as $typeKey => $typeLabel)
                                <label class="inline-flex items-center gap-1 text-xs cursor-pointer">
                                    <input type="checkbox" value="{{ $typeKey }}" wire:model="newSearchHnTypes" class="checkbox checkbox-xs" />
                                    <span>{{ $typeLabel }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>
                    <div class="md:col-span-3">
                        <label for="saved-search-connect-note" class="block text-xs font-medium text-base-content mb-1">
                            Bridge Tail Context (after truthful HN opener)
                        </label>
                        <input
                            id="saved-search-connect-note"
                            type="text"
                            maxlength="300"
                            wire:model="newSearchConnectNote"
                            placeholder="happy to share the exact setup we used on our side."
                            class="input input-bordered input-sm w-full"
                        />
                    </div>
                @elseif ($newSearchPlatform === 'facebook')
                    <div class="md:col-span-9">
                        <label for="saved-search-connect-note" class="block text-xs font-medium text-base-content mb-1">
                            Messenger DM Context (appended after automatic post-context opener)
                        </label>
                        <input
                            id="saved-search-connect-note"
                            type="text"
                            maxlength="300"
                            wire:model="newSearchConnectNote"
                            placeholder="happy to share the exact setup we used on our side."
                            class="input input-bordered input-sm w-full"
                        />
                    </div>
                @else
                    <div class="md:col-span-9">
                        <label for="saved-search-connect-note" class="block text-xs font-medium text-base-content mb-1">
                            Connection Note Context (appended after the automatic post-context opener)
                        </label>
                        <input
                            id="saved-search-connect-note"
                            type="text"
                            maxlength="300"
                            wire:model="newSearchConnectNote"
                            placeholder="we built an internal warmup + deliverability stack and would love to compare notes."
                            class="input input-bordered input-sm w-full"
                        />
                    </div>
                @endif
                <div class="md:col-span-3 flex items-end">
                    <button type="submit" class="btn btn-sm btn-primary w-full">
                        Save Niche Search
                    </button>
                </div>
            </form>

            @if ($savedSearches->isEmpty())
                <p class="text-xs text-base-content/60">
                    No saved niche searches yet. Save one above to run on demand or turn into an automated LinkedIn campaign.
                </p>
            @else
                <div class="space-y-2">
                    @foreach ($savedSearches as $savedSearch)
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-base-content/10 px-3 py-2.5">
                            <div class="min-w-0 space-y-0.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="badge badge-xs {{ $savedSearch->isReddit() ? 'badge-warning' : ($savedSearch->isHackerNews() ? 'badge-accent' : 'badge-info') }}">{{ strtoupper($savedSearch->platform) }}</span>
                                    <span class="text-sm font-semibold text-base-content">{{ $savedSearch->name }}</span>
                                    <span class="badge badge-xs badge-outline tabular-nums">Intent {{ $savedSearch->min_intent_score }}+</span>
                                    <span class="badge badge-xs badge-outline tabular-nums">&le; {{ $savedSearch->max_post_age_days }}d</span>
                                    @if ($savedSearch->isReddit() && $savedSearch->resolvedMaxCommentCount() !== null)
                                        <span class="badge badge-xs badge-outline tabular-nums">&le; {{ $savedSearch->resolvedMaxCommentCount() }} comments</span>
                                    @endif
                                    @if ($savedSearch->isHackerNews())
                                        <span class="badge badge-xs badge-outline">{{ $hnTriggerModes[$savedSearch->resolvedHnTriggerMode()] ?? $savedSearch->resolvedHnTriggerMode() }}</span>
                                        <span class="badge badge-xs badge-ghost font-mono">{{ implode(',', $savedSearch->resolvedHnTypes()) }}</span>
                                    @endif
                                    <span class="badge badge-xs badge-ghost">{{ $scheduleOptions[$savedSearch->schedule] ?? $savedSearch->schedule }}</span>
                                    <button
                                        type="button"
                                        wire:click="$set('searchFilter', '{{ $searchFilter === (string) $savedSearch->id ? '' : (string) $savedSearch->id }}')"
                                        class="btn btn-ghost btn-xs"
                                    >
                                        {{ $searchFilter === (string) $savedSearch->id ? 'Clear Filter' : 'Filter Feed' }}
                                    </button>
                                    @if ($savedSearch->campaign)
                                        <span class="badge badge-xs badge-success badge-soft">
                                            Campaign: {{ $savedSearch->campaign->name }}
                                        </span>
                                    @endif
                                </div>
                                <p class="text-xs text-base-content/60 truncate">
                                    Query: <span class="font-mono">{{ $savedSearch->query }}</span>
                                    @if ($savedSearch->last_run_at)
                                        · Last run {{ $savedSearch->last_run_at->diffForHumans() }}
                                        (<span class="tabular-nums">{{ $savedSearch->last_discovered_count }} found, {{ $savedSearch->last_enrolled_count }} enrolled</span>)
                                    @endif
                                </p>
                                @if ($savedSearch->isHackerNews() && $savedSearch->isLinkedToCampaign())
                                    @php $hnTargets = $savedSearch->resolvedTargetCampaignIds(); @endphp
                                    <div class="flex flex-wrap items-center gap-2 pt-1.5 text-xs">
                                        <span class="text-base-content/60 font-medium">Waterfall:</span>
                                        @foreach (['email' => '1. Email', 'linkedin' => '2. LinkedIn', 'x' => '3. X'] as $chKey => $chLabel)
                                            <label class="inline-flex items-center gap-1">
                                                <span class="text-base-content/70">{{ $chLabel }}</span>
                                                <select
                                                    aria-label="{{ $chLabel }} fallback campaign for {{ $savedSearch->name }}"
                                                    wire:change="bindHnFallbackCampaign({{ $savedSearch->id }}, '{{ $chKey }}', $event.target.value)"
                                                    class="select select-bordered select-xs"
                                                >
                                                    <option value="">None</option>
                                                    @foreach ($fallbackCampaignOptions[$chKey] ?? [] as $opt)
                                                        <option value="{{ $opt['id'] }}" @selected(($hnTargets[$chKey] ?? null) === $opt['id'])>{{ $opt['name'] }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <button
                                    type="button"
                                    wire:click="runSavedSearch({{ $savedSearch->id }})"
                                    wire:loading.attr="disabled"
                                    aria-label="Run saved search {{ $savedSearch->name }}"
                                    class="btn btn-xs btn-outline"
                                >
                                    Run Now
                                </button>
                                @if (! $savedSearch->campaign)
                                    <button
                                        type="button"
                                        wire:click="turnSearchIntoCampaign({{ $savedSearch->id }})"
                                        wire:loading.attr="disabled"
                                        aria-label="Turn {{ $savedSearch->name }} into LinkedIn campaign"
                                        class="btn btn-xs btn-primary"
                                    >
                                        Turn into Campaign
                                    </button>
                                @endif
                                <button
                                    type="button"
                                    wire:click="deleteSavedSearch({{ $savedSearch->id }})"
                                    aria-label="Delete saved search {{ $savedSearch->name }}"
                                    class="btn btn-xs btn-ghost text-error"
                                >
                                    Delete
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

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
            <button
                type="button"
                wire:click="openSaveCurrentSearch"
                class="btn btn-outline"
            >
                Save Search
            </button>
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
            <div class="tabs tabs-boxed bg-base-200/60 border border-base-content/10 flex-wrap">
                <button type="button" wire:click="$set('statusFilter', 'new')" class="tab {{ $statusFilter === 'new' ? 'tab-active' : '' }}">New ({{ $counts['new'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'attempted')" class="tab {{ $statusFilter === 'attempted' ? 'tab-active' : '' }}">Attempted ({{ $counts['attempted'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'pending_access')" class="tab {{ $statusFilter === 'pending_access' ? 'tab-active' : '' }}">Pending Access ({{ $counts['pending_access'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'acted')" class="tab {{ $statusFilter === 'acted' ? 'tab-active' : '' }}">Engaged ({{ $counts['acted'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'replied')" class="tab {{ $statusFilter === 'replied' ? 'tab-active' : '' }}">Replied ({{ $counts['replied'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'promoted')" class="tab {{ $statusFilter === 'promoted' ? 'tab-active' : '' }}">Promoted ({{ $counts['promoted'] }})</button>
                <button type="button" wire:click="$set('statusFilter', 'dead')" class="tab {{ $statusFilter === 'dead' ? 'tab-active' : '' }}">Dead ({{ $counts['dead'] }})</button>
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
                @php
                    $totalCleanable = $staleCounts['7d'] + $staleCounts['dead'];
                @endphp
                <details class="dropdown dropdown-end">
                    <summary class="btn btn-outline btn-sm list-none tabular-nums {{ $totalCleanable > 0 ? 'border-error/40 text-error hover:bg-error/10' : 'text-base-content/70' }}">
                        <x-mary-icon name="o-trash" class="w-4 h-4" />
                        <span>Clean Up Stale</span>
                        @if ($totalCleanable > 0)
                            <span class="badge badge-xs badge-error badge-soft tabular-nums">{{ $totalCleanable }}</span>
                        @endif
                    </summary>
                    <ul class="dropdown-content z-30 menu p-1.5 shadow-lg bg-base-100 rounded-xl border border-base-content/15 w-64 text-xs mt-1">
                        <li>
                            <button
                                type="button"
                                wire:click="deleteStaleOpportunities('7d')"
                                wire:confirm="Delete {{ $staleCounts['7d'] }} non-promoted opportunities older than {{ $maxAgeDays }} days?"
                                onclick="this.closest('details')?.removeAttribute('open')"
                                class="flex items-center justify-between"
                            >
                                <span>Delete older than {{ $maxAgeDays }} days</span>
                                <span class="badge badge-xs badge-ghost tabular-nums">{{ $staleCounts['7d'] }}</span>
                            </button>
                        </li>
                        <li>
                            <button
                                type="button"
                                wire:click="deleteStaleOpportunities('14d')"
                                wire:confirm="Delete {{ $staleCounts['14d'] }} non-promoted opportunities older than 14 days?"
                                onclick="this.closest('details')?.removeAttribute('open')"
                                class="flex items-center justify-between"
                            >
                                <span>Delete older than 14 days</span>
                                <span class="badge badge-xs badge-ghost tabular-nums">{{ $staleCounts['14d'] }}</span>
                            </button>
                        </li>
                        <li>
                            <button
                                type="button"
                                wire:click="deleteStaleOpportunities('dead')"
                                wire:confirm="Delete {{ $staleCounts['dead'] }} dead opportunities?"
                                onclick="this.closest('details')?.removeAttribute('open')"
                                class="flex items-center justify-between text-error"
                            >
                                <span>Delete all Dead opportunities</span>
                                <span class="badge badge-xs badge-error badge-soft tabular-nums">{{ $staleCounts['dead'] }}</span>
                            </button>
                        </li>
                    </ul>
                </details>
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

    {{-- Staged Radar Sweep & Pipeline Loader (CLS = 0) --}}
    <div
        wire:loading.delay.short
        wire:target="discover,reconcileOpportunities"
        class="w-full space-y-4"
        role="status"
        aria-live="polite"
    >
        <div
            x-data="{
                step: 0,
                activePlatform: 0,
                platforms: {{ \Illuminate\Support\Js::from(! empty($previewOrder) ? array_map('ucfirst', $previewOrder) : ['LinkedIn', 'Facebook', 'X', 'Hacker News', 'Instagram', 'Reddit']) }},
                steps: [
                    'Scanning configured platform feeds & Google SERP',
                    'Enforcing {{ $maxAgeDays }}-day freshness window & deduplicating threads',
                    'Scoring buyer intent against your ICP profile',
                    'Drafting Voice DNA replies & 1:1 DM bridges'
                ],
                init() {
                    const stepTimer = setInterval(() => {
                        this.step = (this.step + 1) % this.steps.length;
                    }, 3200);
                    const platTimer = setInterval(() => {
                        this.activePlatform = (this.activePlatform + 1) % this.platforms.length;
                    }, 1100);
                    this.$cleanup = () => { clearInterval(stepTimer); clearInterval(platTimer); };
                }
            }"
            class="rounded-2xl border border-base-content/10 bg-base-100 p-6 space-y-5"
        >
            <div class="flex flex-col sm:flex-row items-center gap-5">
                {{-- Concentric Instrument Radar --}}
                <div class="relative flex h-20 w-20 shrink-0 items-center justify-center" aria-hidden="true">
                    <svg viewBox="0 0 80 80" class="h-20 w-20 text-primary">
                        <circle cx="40" cy="40" r="36" fill="none" stroke="currentColor" stroke-opacity="0.14" stroke-width="1" />
                        <circle cx="40" cy="40" r="24" fill="none" stroke="currentColor" stroke-opacity="0.2" stroke-width="1" />
                        <circle cx="40" cy="40" r="12" fill="none" stroke="currentColor" stroke-opacity="0.28" stroke-width="1" />
                        <line x1="40" y1="4" x2="40" y2="76" stroke="currentColor" stroke-opacity="0.1" stroke-width="1" />
                        <line x1="4" y1="40" x2="76" y2="40" stroke="currentColor" stroke-opacity="0.1" stroke-width="1" />
                        <g class="origin-center animate-spin motion-reduce:animate-none" style="animation-duration: 2.8s;">
                            <path d="M40 40 L40 4 A36 36 0 0 1 71.18 22 Z" fill="currentColor" fill-opacity="0.22" />
                            <line x1="40" y1="40" x2="40" y2="4" stroke="currentColor" stroke-width="1.5" />
                        </g>
                        <circle cx="40" cy="40" r="3" fill="currentColor" />
                        <circle cx="56" cy="26" r="2.2" fill="currentColor" class="animate-ping motion-reduce:animate-none" style="animation-duration: 2.2s;" />
                        <circle cx="25" cy="52" r="2" fill="currentColor" class="animate-pulse motion-reduce:animate-none" />
                    </svg>
                </div>

                <div class="flex-1 min-w-0 space-y-2 text-center sm:text-left">
                    <div class="flex flex-wrap items-center justify-center sm:justify-start gap-2">
                        <span class="text-sm font-semibold text-base-content">Scanning for live buyer conversations</span>
                        <span class="badge badge-sm badge-primary badge-soft tabular-nums">{{ $maxAgeDays }}d freshness guard</span>
                    </div>
                    <p class="text-xs text-base-content/70" x-text="steps[step]"></p>
                    <div class="flex flex-wrap items-center justify-center sm:justify-start gap-1.5 pt-1">
                        <template x-for="(plat, idx) in platforms" :key="plat">
                            <span
                                class="badge badge-xs transition-colors duration-200"
                                :class="idx === activePlatform ? 'badge-primary' : 'badge-ghost text-base-content/60'"
                                x-text="plat"
                            ></span>
                        </template>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-3 border-t border-base-content/10">
                <template x-for="(label, idx) in ['1. Fetch', '2. Freshness', '3. Intent AI', '4. Voice Drafts']" :key="label">
                    <div
                        class="rounded-lg border px-2.5 py-1.5 text-xs transition-colors duration-200 flex items-center gap-2"
                        :class="idx <= step ? 'border-primary/40 bg-primary/5 text-base-content font-medium' : 'border-base-content/10 text-base-content/50'"
                    >
                        <span
                            class="h-1.5 w-1.5 rounded-full shrink-0"
                            :class="idx === step ? 'bg-primary animate-pulse motion-reduce:animate-none' : (idx < step ? 'bg-success' : 'bg-base-content/25')"
                        ></span>
                        <span x-text="label"></span>
                    </div>
                </template>
            </div>
        </div>

        {{-- Geometry-matched Skeleton Cards (CLS = 0) --}}
        <div class="space-y-4" aria-hidden="true">
            @for ($s = 0; $s < 2; $s++)
                <div class="rounded-2xl border border-base-content/10 bg-base-100 p-5 space-y-4">
                    <div class="flex items-center gap-2">
                        <div class="h-5 w-16 rounded-full bg-base-200 animate-pulse motion-reduce:animate-none"></div>
                        <div class="h-5 w-28 rounded-full bg-base-200 animate-pulse motion-reduce:animate-none"></div>
                        <div class="h-5 w-20 rounded-full bg-base-200 animate-pulse motion-reduce:animate-none"></div>
                    </div>
                    <div class="h-5 w-2/3 rounded bg-base-200 animate-pulse motion-reduce:animate-none"></div>
                    <div class="space-y-2">
                        <div class="h-3.5 w-full rounded bg-base-200 animate-pulse motion-reduce:animate-none"></div>
                        <div class="h-3.5 w-5/6 rounded bg-base-200 animate-pulse motion-reduce:animate-none"></div>
                    </div>
                    <div class="h-24 w-full rounded-xl bg-base-200/70 animate-pulse motion-reduce:animate-none"></div>
                </div>
            @endfor
        </div>
    </div>

    {{-- Opportunity Feed --}}
    <div wire:loading.remove wire:target="discover">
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
                    $effectivePostedAt = $opp->effectivePostedAt();
                    $vitality = $opp->vitalityState();
                @endphp
                <article
                    wire:key="opp-{{ $opp->id }}"
                    x-data="{ copiedReply: false, copiedDm: false, showHistory: false }"
                    class="rounded-2xl border {{ $opp->status === 'dead' ? 'border-error/25 bg-base-100/80' : 'border-base-content/10 bg-base-100' }} p-5 space-y-4"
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
                                @if ($opp->offer_fit_score !== null)
                                    <span
                                        class="badge {{ $opp->offer_fit_score >= 80 ? 'badge-primary badge-soft' : 'badge-outline' }} badge-sm font-mono tabular-nums"
                                        title="{{ $opp->offer_fit_reason ?: 'Stage 1 Need-to-Offer semantic fit' }}"
                                    >
                                        Offer Fit {{ $opp->offer_fit_score }}/100
                                    </span>
                                @endif
                                @if ($effectivePostedAt)
                                    <span
                                        class="badge badge-ghost badge-sm tabular-nums"
                                        title="Posted: {{ $opp->posted_at ? $opp->posted_at->toDateTimeString().' UTC' : 'Estimated from discovery' }} · Discovered: {{ $opp->discovered_at?->toDateTimeString() }} UTC"
                                    >
                                        {{ $opp->posted_at ? 'Posted' : 'Found' }} {{ $effectivePostedAt->diffForHumans() }}
                                    </span>
                                @endif
                                @if ($opp->comment_count !== null)
                                    <span class="badge badge-ghost badge-sm tabular-nums">
                                        {{ $opp->comment_count }} {{ \Illuminate\Support\Str::plural('comment', $opp->comment_count) }}
                                    </span>
                                @endif
                                @if ($opp->comment_reply_count > 0)
                                    <span class="badge badge-success badge-sm font-medium tabular-nums">
                                        {{ $opp->comment_reply_count }} {{ \Illuminate\Support\Str::plural('Reply', $opp->comment_reply_count) }} Received
                                    </span>
                                @endif
                                @if ($opp->platform === 'hackernews' && is_array($opp->author_enrichment_json))
                                    @php $hnEnrich = $opp->author_enrichment_json; @endphp
                                    @if (! empty($hnEnrich['email']))
                                        <span class="badge badge-success badge-outline badge-sm font-mono" title="{{ $hnEnrich['email'] }}">Email</span>
                                    @endif
                                    @if (! empty($hnEnrich['linkedin_url']))
                                        <span class="badge badge-info badge-outline badge-sm font-mono" title="{{ $hnEnrich['linkedin_url'] }}">LI</span>
                                    @endif
                                    @if (! empty($hnEnrich['x_url']))
                                        <span class="badge badge-neutral badge-outline badge-sm font-mono" title="{{ $hnEnrich['x_url'] }}">X</span>
                                    @endif
                                    @if (! empty($hnEnrich['github_url']))
                                        <span class="badge badge-ghost badge-sm font-mono" title="{{ $hnEnrich['github_url'] }}">GH</span>
                                    @endif
                                @endif
                                @if ($opp->cross_channel_enrolled_at && $opp->cross_channel_platform)
                                    <span class="badge badge-primary badge-soft badge-sm font-medium">
                                        Enrolled · {{ strtoupper($opp->cross_channel_platform) }}
                                    </span>
                                @endif
                                @if ($opp->status === 'dead')
                                    <span class="badge badge-error badge-soft badge-sm font-medium">
                                        Dead{{ $opp->deadReasonLabel() ? ' · '.$opp->deadReasonLabel() : '' }}
                                    </span>
                                @elseif ($vitality === 'cooling')
                                    <span class="badge badge-warning badge-soft badge-sm font-medium">
                                        Cooling Activity
                                    </span>
                                @elseif ($opp->status === 'attempted')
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

                    @if ($opp->extracted_need)
                        <p class="text-xs text-base-content/70">
                            <strong>Detected need:</strong> {{ $opp->extracted_need }}
                        </p>
                    @endif

                    @if ($opp->intent_reason)
                        <p class="text-xs text-base-content/60">
                            <strong>Why it matched:</strong> {{ $opp->intent_reason }}
                        </p>
                    @endif

                    {{-- Comment Reply Tracking Banner & Permalink Input --}}
                    @if ($opp->comment_reply_count > 0)
                        <div class="rounded-xl border border-success/30 bg-success/10 p-3.5 space-y-1.5">
                            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                                <span class="font-semibold text-success">
                                    Latest Comment Reply · {{ $opp->last_reply_author ?: 'Prospect' }}
                                </span>
                                @if ($opp->last_reply_at)
                                    <span class="text-base-content/60 tabular-nums">{{ $opp->last_reply_at->diffForHumans() }}</span>
                                @endif
                            </div>
                            @if ($opp->last_reply_snippet)
                                <p class="text-sm text-base-content/90 whitespace-pre-line">{{ $opp->last_reply_snippet }}</p>
                            @endif
                        </div>
                    @endif

                    @if (in_array($opp->status, ['attempted', 'acted', 'promoted'], true))
                        <div class="flex flex-wrap items-center gap-2 rounded-xl border border-base-content/10 bg-base-200/30 px-3 py-2">
                            <label for="opp-comment-url-{{ $opp->id }}" class="text-xs font-medium text-base-content/70 shrink-0">
                                Comment permalink (reply tracking):
                            </label>
                            <input
                                id="opp-comment-url-{{ $opp->id }}"
                                type="url"
                                wire:model="commentUrls.{{ $opp->id }}"
                                placeholder="Paste your comment URL to track replies automatically..."
                                class="input input-bordered input-xs flex-1 min-w-[200px] bg-base-100"
                            />
                            <button
                                type="button"
                                wire:click="saveCommentUrl({{ $opp->id }})"
                                wire:loading.attr="disabled"
                                aria-label="Save comment permalink for opportunity {{ $opp->id }}"
                                class="btn btn-outline btn-xs"
                            >
                                Track Replies
                            </button>
                        </div>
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

                        @php
                            $draftOptions = is_array($opp->draft_options_json) ? $opp->draft_options_json : [];
                            $activeOptIdx = (int) ($selectedOptionIndices[$opp->id] ?? 0);
                        @endphp

                        @if (count($draftOptions) > 1)
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-2" role="group" aria-label="Choose 1 of 3 voice variations for opportunity {{ $opp->id }}">
                                @foreach ($draftOptions as $oIdx => $opt)
                                    <button
                                        type="button"
                                        wire:click="selectDraftOption({{ $opp->id }}, {{ $oIdx }})"
                                        class="text-left rounded-xl border p-2.5 text-xs transition {{ $activeOptIdx === $oIdx ? 'border-primary bg-primary/10' : 'border-base-content/15 bg-base-100 hover:border-primary/40' }}"
                                    >
                                        <div class="font-mono text-[10px] uppercase tracking-wider text-base-content/60 mb-1">
                                            Option {{ $oIdx + 1 }} · {{ $opt['label'] ?? 'Variation' }}
                                        </div>
                                        <div class="text-base-content/90 leading-relaxed line-clamp-3">{{ $opt['text'] ?? '' }}</div>
                                    </button>
                                @endforeach
                            </div>
                        @elseif (trim((string) ($editableDrafts[$opp->id] ?? '')) === '')
                            <div class="flex items-center justify-between gap-2 rounded-xl border border-dashed border-primary/30 bg-base-100/80 px-3 py-2.5">
                                <span class="text-xs text-base-content/70">Drafted on-demand in your voice — zero batch slop.</span>
                                <x-mary-button
                                    label="Draft 3 Variations"
                                    icon="o-sparkles"
                                    wire:click="redraft({{ $opp->id }})"
                                    spinner="redraft({{ $opp->id }})"
                                    class="btn-primary btn-xs"
                                />
                            </div>
                        @endif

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

                        <div class="flex flex-wrap items-center gap-1">
                            @if ($opp->status === 'dead')
                                <button
                                    type="button"
                                    wire:click="reviveOpportunity({{ $opp->id }})"
                                    aria-label="Restore dead opportunity {{ $opp->id }}"
                                    class="btn btn-ghost btn-xs text-primary"
                                >
                                    Restore
                                </button>
                            @elseif ($opp->status !== 'promoted')
                                <button
                                    type="button"
                                    wire:click="flagDead({{ $opp->id }})"
                                    aria-label="Flag opportunity {{ $opp->id }} as dead"
                                    class="btn btn-ghost btn-xs text-warning"
                                >
                                    Flag Dead
                                </button>
                            @endif

                            @if ($opp->status !== 'dismissed' && $opp->status !== 'dead')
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
                                <button
                                    type="button"
                                    wire:click="dismiss({{ $opp->id }})"
                                    aria-label="Dismiss opportunity {{ $opp->id }}"
                                    class="btn btn-ghost btn-xs text-base-content/50"
                                >
                                    Dismiss
                                </button>
                            @endif

                            @if ($opp->status !== 'promoted')
                                <button
                                    type="button"
                                    wire:click="deleteOpportunity({{ $opp->id }})"
                                    wire:confirm="Delete opportunity #{{ $opp->id }}?"
                                    aria-label="Delete opportunity {{ $opp->id }}"
                                    class="btn btn-ghost btn-xs text-error/80 hover:text-error"
                                >
                                    Delete
                                </button>
                            @endif
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
    </div>
</div>
