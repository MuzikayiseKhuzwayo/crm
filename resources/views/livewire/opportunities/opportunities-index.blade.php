<div class="mx-auto max-w-6xl space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight flex items-center gap-2">
                <x-mary-icon name="o-bolt" class="w-6 h-6 text-primary" />
                <span>Opportunities Radar</span>
            </h1>
            <p class="text-sm text-base-content/60">
                Real high-intent posts to comment under and prospects to DM — discovered via Treg &amp; Reddit and scored by Alchemy AI.
            </p>
        </div>

        <div class="flex items-center gap-2">
            @if ($tregConfigured)
                <x-mary-badge value="Treg · Connected" class="badge-success badge-soft" />
            @else
                <x-mary-badge value="Reddit Public Mode" class="badge-warning badge-soft" />
            @endif
        </div>
    </div>

    {{-- Discovery Bar --}}
    <form wire:submit="discover" class="rounded-2xl border border-base-content/10 bg-base-100 p-4 flex flex-wrap items-center gap-3">
        <div class="flex-1 min-w-[240px]">
            <label for="opp-search-query" class="sr-only">Search keyword</label>
            <input
                id="opp-search-query"
                type="text"
                wire:model="searchQuery"
                placeholder="Enter an ICP keyword or buying signal (e.g. cold email deliverability, B2B lead gen)..."
                class="input input-bordered w-full text-sm"
            />
        </div>
        <x-mary-button
            label="Discover Opportunities"
            icon="o-magnifying-glass"
            type="submit"
            class="btn-primary"
            spinner="discover"
        />
    </form>

    {{-- Filters --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="tabs tabs-boxed bg-base-100 border border-base-content/10">
            <button type="button" wire:click="$set('statusFilter', 'new')" class="tab {{ $statusFilter === 'new' ? 'tab-active' : '' }}">New ({{ $counts['new'] }})</button>
            <button type="button" wire:click="$set('statusFilter', 'acted')" class="tab {{ $statusFilter === 'acted' ? 'tab-active' : '' }}">Engaged ({{ $counts['acted'] }})</button>
            <button type="button" wire:click="$set('statusFilter', 'promoted')" class="tab {{ $statusFilter === 'promoted' ? 'tab-active' : '' }}">Promoted ({{ $counts['promoted'] }})</button>
            <button type="button" wire:click="$set('statusFilter', 'all')" class="tab {{ $statusFilter === 'all' ? 'tab-active' : '' }}">All</button>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <select wire:model.live="platformFilter" class="select select-bordered select-sm">
                <option value="all">All Platforms</option>
                <option value="linkedin">LinkedIn</option>
                <option value="reddit">Reddit</option>
                <option value="x">X (Twitter)</option>
            </select>
            <select wire:model.live="typeFilter" class="select select-bordered select-sm">
                <option value="all">All Action Types</option>
                <option value="comment_post">Comment on Post</option>
                <option value="high_intent_dm">High-Intent DM</option>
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
                Click <strong>Discover Opportunities</strong> above to pull real LinkedIn &amp; Reddit posts matching your ICP keywords.
            </p>
        </div>
    @else
        <div class="space-y-3">
            @foreach ($opportunities as $opp)
                <article
                    wire:key="opp-{{ $opp->id }}"
                    x-data="{ copied: false }"
                    class="rounded-2xl border border-base-content/10 bg-base-100 p-5 shadow-sm space-y-3"
                >
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="space-y-1 min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <span class="badge badge-neutral badge-sm uppercase font-mono">{{ $opp->platform }}</span>
                                <span class="badge {{ $opp->type === 'high_intent_dm' ? 'badge-warning' : 'badge-info' }} badge-soft badge-sm">
                                    {{ $opp->type === 'high_intent_dm' ? 'High-Intent DM' : 'Comment on Post' }}
                                </span>
                                <span class="badge {{ $opp->intent_score >= 80 ? 'badge-success' : 'badge-outline' }} badge-sm font-mono">
                                    Intent {{ $opp->intent_score }}/100
                                </span>
                                @if ($opp->matched_keyword)
                                    <span class="text-base-content/50">Keyword: "{{ $opp->matched_keyword }}"</span>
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

                    @if ($opp->ai_draft)
                        <div class="rounded-xl border border-primary/20 bg-primary/5 p-3.5 text-sm space-y-1">
                            <div class="text-[11px] font-mono uppercase tracking-wider text-primary">AI-Drafted {{ $opp->type === 'high_intent_dm' ? 'DM' : 'Comment' }}</div>
                            <p class="text-base-content/90 whitespace-pre-wrap">{{ $opp->ai_draft }}</p>
                        </div>
                    @endif

                    {{-- 3-Action Bar + Dismiss --}}
                    <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-base-content/10">
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="btn btn-primary btn-sm"
                                @click="
                                    navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from($opp->ai_draft ?? '') }});
                                    window.dispatchEvent(new CustomEvent('alchemy-extension-engage', { detail: { id: {{ $opp->id }}, platform: {{ \Illuminate\Support\Js::from($opp->platform) }}, url: {{ \Illuminate\Support\Js::from($opp->source_url) }}, draft: {{ \Illuminate\Support\Js::from($opp->ai_draft ?? '') }} } }));
                                    window.open({{ \Illuminate\Support\Js::from($opp->source_url) }}, '_blank', 'noopener');
                                    $wire.markActed({{ $opp->id }});
                                "
                            >
                                Engage via Extension
                            </button>

                            <button
                                type="button"
                                class="btn btn-outline btn-sm"
                                @click="
                                    navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from($opp->ai_draft ?? '') }});
                                    copied = true;
                                    setTimeout(() => copied = false, 2000);
                                    window.open({{ \Illuminate\Support\Js::from($opp->source_url) }}, '_blank', 'noopener');
                                    $wire.markActed({{ $opp->id }});
                                "
                            >
                                <span x-show="!copied">Copy &amp; Open</span>
                                <span x-show="copied" class="text-success">Copied &amp; Opened!</span>
                            </button>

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
                            <x-mary-button
                                label="Dismiss"
                                class="btn-ghost btn-xs text-base-content/50"
                                wire:click="dismiss({{ $opp->id }})"
                            />
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
