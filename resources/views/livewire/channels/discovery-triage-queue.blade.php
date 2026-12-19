<div class="crm-content space-y-6" data-slot="discovery-triage-queue">
    <x-mary-header
        title="Touchpoint Discovery &amp; Multi-Venture Triage"
        subtitle="Review AI-classified LinkedIn and Email contacts before they enter your CRM pipeline. Ignored contacts are permanently shielded."
    >
        <x-slot:actions>
            <x-mary-button
                label="Scan My Touchpoints"
                icon="o-magnifying-glass"
                wire:click="scanTouchpoints"
                spinner="scanTouchpoints"
                class="btn-outline btn-sm"
            />
            <x-mary-button
                label="Classify Pending{{ ($summary['unclassified'] ?? 0) > 0 ? ' ('.$summary['unclassified'].')' : '' }}"
                icon="o-sparkles"
                wire:click="classifyPending"
                spinner="classifyPending"
                class="btn-outline btn-sm"
            />
            <x-mary-button
                label="Bulk Approve High-Confidence (>= 85%)"
                icon="o-check-badge"
                wire:click="bulkApproveHighConfidence"
                spinner="bulkApproveHighConfidence"
                class="btn-primary text-white btn-sm"
            />
        </x-slot:actions>
    </x-mary-header>

    {{-- Summary Bar (tabular-nums) --}}
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3" data-slot="discovery-summary-bar">
        <div class="rounded-box border border-base-300 bg-base-100 p-3.5">
            <div class="text-xs text-base-content/60">Pending Triage</div>
            <div class="mt-1 text-2xl font-bold tabular-nums">{{ $summary['pending_triage'] }}</div>
        </div>
        <div class="rounded-box border border-base-300 bg-base-100 p-3.5">
            <div class="text-xs text-base-content/60">High-Confidence Leads</div>
            <div class="mt-1 text-2xl font-bold tabular-nums text-primary">{{ $summary['high_confidence_leads'] }}</div>
        </div>
        <div class="rounded-box border border-base-300 bg-base-100 p-3.5">
            <div class="text-xs text-base-content/60">Promoted Leads</div>
            <div class="mt-1 text-2xl font-bold tabular-nums">{{ $summary['promoted_lead'] }}</div>
        </div>
        <div class="rounded-box border border-base-300 bg-base-100 p-3.5">
            <div class="text-xs text-base-content/60">Saved Contacts</div>
            <div class="mt-1 text-2xl font-bold tabular-nums">{{ $summary['saved_contact'] }}</div>
        </div>
        <div class="rounded-box border border-base-300 bg-base-100 p-3.5">
            <div class="text-xs text-base-content/60">Ignored (Shielded)</div>
            <div class="mt-1 text-2xl font-bold tabular-nums">{{ $summary['ignored'] }}</div>
        </div>
    </div>

    {{-- Filters --}}
    <div class="rounded-box border border-base-300 bg-base-100 p-4 space-y-4">
        <div class="grid sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <div>
                <label for="triage-filter-status" class="block text-xs font-medium text-base-content/70 mb-1">Queue Status</label>
                <select id="triage-filter-status" wire:model.live="statusFilter" class="select select-bordered select-sm w-full">
                    <option value="pending_triage">Pending Triage</option>
                    <option value="promoted_lead">Promoted Leads</option>
                    <option value="saved_contact">Saved Contacts</option>
                    <option value="ignored">Ignored (Shielded)</option>
                    <option value="all">All Statuses</option>
                </select>
            </div>
            <div>
                <label for="triage-filter-venture" class="block text-xs font-medium text-base-content/70 mb-1">Venture</label>
                <select id="triage-filter-venture" wire:model.live="ventureFilter" class="select select-bordered select-sm w-full">
                    <option value="all">All Ventures</option>
                    <option value="unassigned">Unassigned</option>
                    @foreach($ventures as $venture)
                        <option value="{{ $venture->id }}">{{ $venture->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="triage-filter-disposition" class="block text-xs font-medium text-base-content/70 mb-1">Suggested Type</label>
                <select id="triage-filter-disposition" wire:model.live="dispositionFilter" class="select select-bordered select-sm w-full">
                    <option value="all">All Types</option>
                    <option value="lead">Lead</option>
                    <option value="contact">Contact</option>
                    <option value="ignore">Ignore</option>
                    <option value="unclassified">Unclassified</option>
                </select>
            </div>
            <div>
                <label for="triage-filter-platform" class="block text-xs font-medium text-base-content/70 mb-1">Platform</label>
                <select id="triage-filter-platform" wire:model.live="platformFilter" class="select select-bordered select-sm w-full">
                    <option value="all">All Platforms</option>
                    <option value="linkedin">LinkedIn</option>
                    <option value="email">Email</option>
                    <option value="facebook">Facebook</option>
                    <option value="instagram">Instagram</option>
                    <option value="x">X</option>
                    <option value="skool">Skool</option>
                </select>
            </div>
            <div>
                <label for="triage-filter-search" class="block text-xs font-medium text-base-content/70 mb-1">Search</label>
                <input
                    id="triage-filter-search"
                    type="search"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Name, handle, email, headline..."
                    class="input input-bordered input-sm w-full"
                />
            </div>
        </div>
    </div>

    {{-- Candidate Rows --}}
    <div class="rounded-box border border-base-300 bg-base-100 divide-y divide-base-300" data-slot="discovery-candidate-list">
        @forelse($candidates as $candidate)
            @php
                $labelName = trim((string) ($candidate->display_name ?: $candidate->normalized_handle ?: $candidate->email ?: 'Candidate #'.$candidate->id));
                $samples = is_array($candidate->sample_messages) ? $candidate->sample_messages : [];
                $isExpanded = ! empty($expandedIds[$candidate->id]);
                $confidencePct = $candidate->ai_confidence !== null ? (int) round($candidate->ai_confidence * 100) : null;
                $dispositionBadge = match ($candidate->suggested_disposition) {
                    'lead' => 'badge-primary text-white',
                    'contact' => 'badge-outline',
                    'ignore' => 'badge-ghost',
                    default => 'badge-ghost',
                };
            @endphp
            <div wire:key="candidate-row-{{ $candidate->id }}" class="p-4 space-y-3">
                <div class="flex flex-col lg:flex-row lg:items-start justify-between gap-4">
                    <div class="min-w-0 flex-1 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold text-sm">{{ $labelName }}</span>
                            <span class="badge badge-xs badge-outline uppercase">{{ $candidate->platform }}</span>
                            @if($candidate->suggested_disposition)
                                <span class="badge badge-xs {{ $dispositionBadge }} uppercase">{{ $candidate->suggested_disposition }}</span>
                            @else
                                <span class="badge badge-xs badge-ghost uppercase">Unclassified</span>
                            @endif
                            @if($confidencePct !== null)
                                <span class="badge badge-xs {{ $confidencePct >= 85 ? 'badge-success text-white' : 'badge-outline' }} tabular-nums">
                                    {{ $confidencePct }}% confidence
                                </span>
                            @endif
                            @if($candidate->last_interaction_at)
                                <span class="text-xs text-base-content/60 tabular-nums">
                                    Last active {{ $candidate->last_interaction_at->diffForHumans() }}
                                </span>
                            @endif
                        </div>

                        @if($candidate->headline || $candidate->company_name || $candidate->email || $candidate->normalized_handle)
                            <div class="text-xs text-base-content/75 flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                @if($candidate->headline)
                                    <span>{{ $candidate->headline }}</span>
                                @endif
                                @if($candidate->company_name)
                                    <span class="font-medium">{{ $candidate->company_name }}</span>
                                @endif
                                @if($candidate->email)
                                    <span class="font-mono text-base-content/60">{{ $candidate->email }}</span>
                                @elseif($candidate->normalized_handle)
                                    <span class="font-mono text-base-content/60">{{ $candidate->normalized_handle }}</span>
                                @endif
                            </div>
                        @endif

                        @if($candidate->ai_summary)
                            <p class="text-xs text-base-content/90">{{ $candidate->ai_summary }}</p>
                        @endif
                        @if($candidate->ai_reasoning)
                            <p class="text-xs text-base-content/60">{{ $candidate->ai_reasoning }}</p>
                        @endif

                        @if(count($samples) > 0)
                            <div class="pt-1">
                                <button
                                    type="button"
                                    wire:click="toggleExpand({{ $candidate->id }})"
                                    aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                                    class="text-xs font-medium link link-hover text-base-content/70"
                                >
                                    {{ $isExpanded ? 'Hide conversation preview' : 'Preview conversation ('.count($samples).' message'.(count($samples) === 1 ? '' : 's').')' }}
                                </button>
                            </div>
                        @endif
                    </div>

                    {{-- Per-Row Venture Override & Triage Controls --}}
                    <div class="flex flex-col sm:flex-row lg:flex-col xl:flex-row items-stretch sm:items-center gap-2 shrink-0">
                        <div class="min-w-[160px]">
                            <label for="venture-select-{{ $candidate->id }}" class="sr-only">Venture for {{ $labelName }}</label>
                            <select
                                id="venture-select-{{ $candidate->id }}"
                                aria-label="Venture for {{ $labelName }}"
                                wire:model="ventureOverrides.{{ $candidate->id }}"
                                class="select select-bordered select-xs w-full"
                            >
                                <option value="">No Venture</option>
                                @foreach($ventures as $venture)
                                    <option value="{{ $venture->id }}">{{ $venture->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        @if($candidate->status === 'pending_triage')
                            <div class="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    wire:click="promoteToLead({{ $candidate->id }})"
                                    aria-label="Promote {{ $labelName }} to Lead"
                                    class="btn btn-xs btn-primary text-white"
                                >
                                    Lead
                                </button>
                                <button
                                    type="button"
                                    wire:click="saveAsContact({{ $candidate->id }})"
                                    aria-label="Save {{ $labelName }} as Contact"
                                    class="btn btn-xs btn-outline"
                                >
                                    Contact
                                </button>
                                <button
                                    type="button"
                                    wire:click="ignoreCandidate({{ $candidate->id }})"
                                    aria-label="Ignore {{ $labelName }}"
                                    class="btn btn-xs btn-ghost text-base-content/70"
                                >
                                    Ignore
                                </button>
                            </div>
                        @else
                            <span class="badge badge-sm badge-outline uppercase">{{ str_replace('_', ' ', $candidate->status) }}</span>
                        @endif
                    </div>
                </div>

                @if($isExpanded && count($samples) > 0)
                    <div class="rounded-box border border-base-300 bg-base-200/40 p-3 space-y-2" data-slot="candidate-conversation-preview">
                        @foreach($samples as $msg)
                            <div class="text-xs space-y-0.5">
                                <div class="flex items-center justify-between gap-2 text-base-content/60">
                                    <span class="uppercase font-semibold">{{ $msg['direction'] ?? 'inbound' }}</span>
                                    @if(! empty($msg['occurred_at']))
                                        <span class="tabular-nums">{{ \Carbon\Carbon::parse($msg['occurred_at'])->diffForHumans() }}</span>
                                    @endif
                                </div>
                                @if(! empty($msg['subject']))
                                    <div class="font-medium text-base-content/85">{{ $msg['subject'] }}</div>
                                @endif
                                <p class="text-base-content/85 whitespace-pre-line">{{ $msg['body'] ?? '' }}</p>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @empty
            <div class="p-8 text-center space-y-2">
                <div class="text-sm font-medium">No discovered candidates match your current filters.</div>
                <p class="text-xs text-base-content/60">
                    Click <strong>Scan My Touchpoints</strong> to index Email IMAP and signal the Companion extension to scan LinkedIn.
                </p>
            </div>
        @endforelse
    </div>

    @if($candidates->hasPages())
        <div class="pt-2">
            {{ $candidates->links() }}
        </div>
    @endif
</div>
