<div class="crm-content">
    <x-mary-header title="{{ $campaign->name }}" subtitle="{{ strtoupper($campaign->effectivePlatform()) }} · {{ $campaign->effectiveAccountKey() }} · {{ ucfirst(str_replace('_', ' ', $campaign->status)) }} · {{ count($campaign->sequence_steps ?? []) }} steps · {{ $campaign->timezone }}">
        <x-slot:actions>
            @can('update', $campaign)
                @if($isRedditHitl)
                    <x-mary-button
                        label="Check Replies Now"
                        wire:click="pollRedditRepliesNow"
                        icon="o-arrow-path"
                        class="btn-primary text-white"
                        spinner="pollRedditRepliesNow"
                        responsive
                    />
                @else
                    <x-mary-button
                        label="Bulk Enroll Leads"
                        wire:click="openEnrollModal"
                        icon="o-user-plus"
                        class="btn-primary text-white"
                        responsive
                    />
                @endif

                @if($campaign->isCircuitBroken())
                    <x-mary-button
                        label="Reset & Resume"
                        wire:click="resetCircuitBreaker(true)"
                        icon="o-play"
                        class="btn-error text-white"
                        spinner="resetCircuitBreaker"
                        responsive
                    />
                @elseif($campaign->status !== \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_COMPLETED)
                    <x-mary-button
                        wire:click="toggleStatus"
                        :label="$campaign->isActive() ? 'Pause' : 'Activate'"
                        :icon="$campaign->isActive() ? 'o-pause' : 'o-play'"
                        :class="$campaign->isActive() ? 'btn-warning' : 'btn-success text-white'"
                        spinner="toggleStatus"
                        responsive
                    />
                @endif
            @endcan

            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back')) }}" link="{{ route('laravel-crm.linkedin-campaigns.index') }}" />
        </x-slot:actions>
    </x-mary-header>

    {{-- Circuit Breaker Banner --}}
    @if($campaign->isCircuitBroken())
        <div role="alert" class="alert alert-error mb-5 shadow">
            <x-mary-icon name="o-shield-exclamation" class="w-6 h-6 shrink-0" />
            <div class="flex-1">
                <h3 class="font-bold">Circuit Breaker Tripped</h3>
                <div class="text-xs">
                    Reason: <span class="font-mono font-semibold">{{ $campaign->circuit_broken_reason ?? 'unknown' }}</span>
                    @if($campaign->circuit_broken_at)
                        · {{ $campaign->circuit_broken_at->diffForHumans() }}
                    @endif
                </div>
            </div>
            <div class="flex gap-2">
                <x-mary-button label="Reset (Keep Paused)" wire:click="resetCircuitBreaker(false)" class="btn-sm btn-ghost border border-current" />
                <x-mary-button label="Reset & Resume" wire:click="resetCircuitBreaker(true)" icon="o-play" class="btn-sm btn-neutral text-white" />
            </div>
        </div>
    @endif

    {{-- Funnel Metrics --}}
    @if($isRedditHitl && $redditMetrics)
        <div class="grid sm:grid-cols-2 lg:grid-cols-5 gap-4 mb-5 tabular-nums">
            <x-mary-stat title="Peak-Need Queue" :value="$redditMetrics['queued']" :description="$redditMetrics['discovered'].' discovered total'" icon="o-fire" class="border border-base-200" />
            <x-mary-stat title="Commented" :value="$redditMetrics['commented']" :description="$redditMetrics['pacing']['campaign_used_today'].'/'.$redditMetrics['pacing']['campaign_daily_limit'].' today'" icon="o-chat-bubble-left-ellipsis" class="border border-base-200" />
            <x-mary-stat title="Warm Replies" :value="$redditMetrics['replies']" icon="o-sparkles" class="border border-base-200" />
            <x-mary-stat title="1:1 DMs Sent" :value="$redditMetrics['dms_sent']" icon="o-paper-airplane" class="border border-base-200" />
            <x-mary-stat title="Mod Removals" :value="$redditMetrics['removed_warnings']" :description="$redditMetrics['removed_warnings'] > 0 ? 'Review tone/rules' : 'Clean standing'" icon="o-shield-check" class="border border-base-200" />
        </div>

        @if(!empty($redditMetrics['poll_telemetry']))
            <div role="alert" class="alert alert-warning mb-5">
                <x-mary-icon name="o-exclamation-triangle" class="w-5 h-5 shrink-0" />
                <div class="text-xs">
                    Reddit reply polling hit HTTP {{ $redditMetrics['poll_telemetry']['status'] ?? '429' }} — backing off until {{ $redditMetrics['poll_telemetry']['backoff_until'] ?? 'shortly' }}. Configure <code>REDDIT_CLIENT_ID</code> / <code>REDDIT_CLIENT_SECRET</code> for OAuth polling.
                </div>
            </div>
        @endif
    @else
        <div class="grid sm:grid-cols-2 lg:grid-cols-5 gap-4 mb-5">
            <x-mary-stat title="Enrolled" :value="$campaign->total_recipients" icon="o-users" class="border border-base-200" />
            <x-mary-stat title="Connects Sent" :value="$campaign->connects_sent_count" icon="o-paper-airplane" class="border border-base-200" />
            <x-mary-stat title="Accepted" :value="$campaign->accepted_count" :description="$campaign->acceptanceRate().'% acceptance'" icon="o-check-circle" class="border border-base-200" />
            <x-mary-stat title="DMs Sent" :value="$campaign->dms_sent_count" icon="o-chat-bubble-left" class="border border-base-200" />
            <x-mary-stat title="Replied" :value="$campaign->replied_count" :description="$campaign->replyRate().'% reply rate'" icon="o-sparkles" class="border border-base-200" />
        </div>
    @endif

    {{-- Pre-Launch Sales Assets Readiness Bar --}}
    <div class="mb-5 rounded-xl border border-base-300 bg-base-100 px-4 py-3 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <span class="text-sm font-semibold text-base-content">Sales Assets Readiness</span>
            <div class="flex flex-wrap items-center gap-2 text-xs tabular-nums">
                <span class="badge badge-success badge-sm text-white">Ready: {{ $assetReadiness['ready'] ?? 0 }}</span>
                <span class="badge badge-info badge-sm text-white">Generating: {{ $assetReadiness['generating'] ?? 0 }}</span>
                <span class="badge badge-error badge-sm text-white">Failed: {{ $assetReadiness['failed'] ?? 0 }}</span>
                <span class="badge badge-ghost badge-sm">Missing: {{ $assetReadiness['missing'] ?? 0 }}</span>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a
                href="{{ route('laravel-crm.outreach.campaigns.asset-preview', $campaign) }}"
                target="_blank"
                rel="noopener noreferrer"
                class="btn btn-xs btn-ghost border border-base-300"
            >
                Preview Asset
            </a>
            @can('update', $campaign)
                <x-mary-button
                    label="Generate Missing Assets"
                    wire:click="generateMissingAssets"
                    icon="o-sparkles"
                    class="btn-xs btn-outline"
                    spinner="generateMissingAssets"
                />
                <x-mary-button
                    label="Retry Failed Assets"
                    wire:click="retryFailedAssets"
                    icon="o-arrow-path"
                    class="btn-xs btn-outline btn-error"
                    spinner="retryFailedAssets"
                />
            @endcan
        </div>
    </div>

    {{-- Section Tabs --}}
    <div role="tablist" class="tabs tabs-boxed bg-base-200/70 p-1 mb-5 inline-flex flex-wrap gap-1">
        @if($isRedditHitl)
            <button
                type="button"
                role="tab"
                wire:click="$set('activeTab', 'copilot')"
                class="tab {{ $activeTab === 'copilot' ? 'tab-active bg-base-100 font-semibold shadow-sm' : '' }}"
            >
                Reddit Copilot Queue ({{ $redditQueue->count() }})
            </button>
            <button
                type="button"
                role="tab"
                wire:click="$set('activeTab', 'handoffs')"
                class="tab {{ $activeTab === 'handoffs' ? 'tab-active bg-base-100 font-semibold shadow-sm' : '' }}"
            >
                Warm Replies &amp; 1:1 Handoff ({{ $redditWarmHandoffs->count() }})
            </button>
        @else
            <button
                type="button"
                role="tab"
                wire:click="$set('activeTab', 'recipients')"
                class="tab {{ $activeTab === 'recipients' ? 'tab-active bg-base-100 font-semibold shadow-sm' : '' }}"
            >
                Recipients Queue ({{ $campaign->total_recipients }})
            </button>
            <button
                type="button"
                role="tab"
                wire:click="$set('activeTab', 'sequence')"
                class="tab {{ $activeTab === 'sequence' ? 'tab-active bg-base-100 font-semibold shadow-sm' : '' }}"
            >
                Sequence Editor ({{ count($sequence_steps) }})
            </button>
        @endif
        <button
            type="button"
            role="tab"
            wire:click="$set('activeTab', 'settings')"
            class="tab {{ $activeTab === 'settings' ? 'tab-active bg-base-100 font-semibold shadow-sm' : '' }}"
        >
            Safety & Schedule
        </button>
        @if(!$isRedditHitl)
            <button
                type="button"
                role="tab"
                wire:click="$set('activeTab', 'extension')"
                class="tab {{ $activeTab === 'extension' ? 'tab-active bg-base-100 font-semibold shadow-sm' : '' }}"
            >
                Chrome Extension API
            </button>
        @endif
    </div>

    {{-- Reddit HITL Tab A: Copilot Comment Queue --}}
    @if($isRedditHitl && $activeTab === 'copilot')
        <x-mary-card shadow>
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <div>
                    <h3 class="text-sm font-semibold text-base-content">Human-in-the-Loop Reddit Comment Queue</h3>
                    <p class="text-xs text-base-content/70">Zero-link helpful comments only. Automated posting is disabled on Reddit to protect account CQS and avoid mod bans.</p>
                </div>
                <div class="flex items-center gap-2 text-xs tabular-nums">
                    <span class="badge {{ $redditMetrics['pacing']['campaign_cap_reached'] ? 'badge-warning' : 'badge-outline' }}">
                        Campaign today: {{ $redditMetrics['pacing']['campaign_used_today'] }}/{{ $redditMetrics['pacing']['campaign_daily_limit'] }}
                    </span>
                    <span class="badge badge-outline">
                        Per-sub cap: {{ $campaign->effectivePerSubredditDailyLimit() }}/day
                    </span>
                </div>
            </div>

            @forelse($redditQueue as $opp)
                @php
                    $sub = $opp->resolvedSubreddit();
                    $subPacing = $redditGuardrail->dailyPacingStatus($campaign, $sub);
                    $draftText = (string) ($redditDrafts[$opp->id] ?? $opp->ai_draft ?? '');
                    $lint = $redditGuardrail->lintDraft($draftText);
                @endphp
                <div class="rounded-xl border border-base-content/10 p-4 mb-3 space-y-3">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2 text-xs tabular-nums">
                                @if($sub)
                                    <span class="badge badge-sm badge-neutral">r/{{ $sub }}</span>
                                    <span class="badge badge-xs {{ $subPacing['subreddit_cap_reached'] ? 'badge-warning' : 'badge-ghost' }}">
                                        {{ $subPacing['subreddit_used_today'] }}/{{ $subPacing['subreddit_daily_limit'] }} in r/{{ $sub }} today
                                    </span>
                                @endif
                                <span class="badge badge-xs badge-primary badge-outline">Intent {{ $opp->intent_score }}/100</span>
                                @if($opp->comment_count !== null)
                                    <span class="badge badge-xs badge-ghost">{{ $opp->comment_count }} comments</span>
                                @endif
                                @if($opp->posted_at)
                                    <span class="text-base-content/60">Posted {{ $opp->posted_at->diffForHumans() }}</span>
                                @endif
                            </div>
                            <a href="{{ $opp->source_url }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-sm hover:underline block">
                                {{ $opp->title ?: $opp->source_url }}
                            </a>
                            <p class="text-xs text-base-content/75 line-clamp-3">{{ $opp->snippet }}</p>
                        </div>
                        <a href="{{ $opp->source_url }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline">
                            Open Thread
                        </a>
                    </div>

                    <div>
                        <label for="reddit-draft-{{ $opp->id }}" class="block text-xs font-medium mb-1">Helpful Comment Draft (Zero Links)</label>
                        <textarea
                            id="reddit-draft-{{ $opp->id }}"
                            wire:model.live.debounce.300ms="redditDrafts.{{ $opp->id }}"
                            rows="3"
                            class="textarea textarea-bordered textarea-sm w-full"
                        ></textarea>
                        @if($lint['has_url'])
                            <p class="text-xs text-warning mt-1">{{ $lint['warnings'][0] }}</p>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div class="flex-1 min-w-[220px]">
                            <label for="reddit-comment-url-{{ $opp->id }}" class="block text-xs font-medium mb-1">Comment Permalink (optional — auto-matched via {{ $campaign->effectiveAccountKey() }})</label>
                            <input
                                id="reddit-comment-url-{{ $opp->id }}"
                                type="url"
                                wire:model="redditCommentUrls.{{ $opp->id }}"
                                placeholder="https://www.reddit.com/r/{{ $sub ?: 'subreddit' }}/comments/..."
                                class="input input-bordered input-xs w-full"
                            />
                        </div>
                        <button
                            type="button"
                            wire:click="markRedditCommented({{ $opp->id }})"
                            class="btn btn-sm btn-primary text-white"
                        >
                            Mark Commented
                        </button>
                    </div>
                </div>
            @empty
                <p class="text-sm text-base-content/60 py-6 text-center">No queued peak-need Reddit threads yet. Run your linked Reddit Opportunity Search to populate this queue.</p>
            @endforelse
        </x-mary-card>
    @endif

    {{-- Reddit HITL Tab B: Warm Replies & 1:1 Handoff --}}
    @if($isRedditHitl && $activeTab === 'handoffs')
        <x-mary-card shadow>
            <div class="mb-4">
                <h3 class="text-sm font-semibold text-base-content">Warm Replies &amp; 1:1 Reddit Chat Handoff</h3>
                <p class="text-xs text-base-content/70">Prospects who replied to your helpful comment are auto-promoted to CRM Leads with both a public follow-up reply and a 1:1 DM opener ready.</p>
            </div>

            @forelse($redditWarmHandoffs as $opp)
                @php
                    $replyHandle = $opp->last_reply_author ?: $opp->author_handle ?: 'u/redditor';
                    $chatUrl = $redditGuardrail->buildRedditChatUrl($replyHandle);
                @endphp
                <div class="rounded-xl border border-base-content/10 p-4 mb-3 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <span class="badge badge-sm badge-success text-white">{{ $replyHandle }}</span>
                            @if($opp->resolvedSubreddit())
                                <span class="badge badge-xs badge-neutral">r/{{ $opp->resolvedSubreddit() }}</span>
                            @endif
                            @if($opp->comment_removed_at)
                                <span class="badge badge-xs badge-error text-white">Mod Removed</span>
                            @endif
                            @if($opp->dm_sent_at)
                                <span class="badge badge-xs badge-info text-white">1:1 DM Sent {{ $opp->dm_sent_at->diffForHumans() }}</span>
                            @endif
                            @if($opp->lead_id)
                                <span class="badge badge-xs badge-outline">Lead #{{ $opp->lead_id }}</span>
                            @endif
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <a href="{{ $opp->comment_url ?: $opp->source_url }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-ghost border border-base-300">
                                Open Reply
                            </a>
                            <a href="{{ $chatUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-primary">
                                Open 1:1 Reddit Message
                            </a>
                            @if(!$opp->dm_sent_at)
                                <button
                                    type="button"
                                    wire:click="markRedditDmSent({{ $opp->id }})"
                                    class="btn btn-xs btn-success text-white"
                                >
                                    Mark DM Sent
                                </button>
                            @endif
                        </div>
                    </div>

                    @if($opp->last_reply_snippet)
                        <div class="rounded-lg bg-base-200/60 p-2.5 text-xs">
                            <span class="font-semibold">{{ $replyHandle }} replied:</span>
                            <span>{{ $opp->last_reply_snippet }}</span>
                        </div>
                    @endif

                    <div class="grid md:grid-cols-2 gap-3 text-xs">
                        <div class="rounded-lg border border-base-content/10 p-2.5">
                            <div class="font-semibold mb-1">Public In-Thread Follow-Up Draft</div>
                            <p class="text-base-content/80 whitespace-pre-line">{{ $opp->reply_followup_draft ?: 'No follow-up draft generated yet.' }}</p>
                        </div>
                        <div class="rounded-lg border border-base-content/10 p-2.5">
                            <div class="font-semibold mb-1">1:1 Reddit Chat / DM Opener</div>
                            <p class="text-base-content/80 whitespace-pre-line">{{ $opp->dm_draft ?: 'No DM opener generated yet.' }}</p>
                        </div>
                    </div>
                </div>
            @empty
                <p class="text-sm text-base-content/60 py-6 text-center">No warm replies yet. Click "Check Replies Now" after commenting on Reddit threads.</p>
            @endforelse
        </x-mary-card>
    @endif

    {{-- Tab 1: Recipients Queue --}}
    @if(!$isRedditHitl && $activeTab === 'recipients')
        <x-mary-card shadow>
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <div class="flex flex-wrap items-center gap-3 flex-1">
                    <div class="w-full sm:w-64">
                        <x-mary-input wire:model.live.debounce.300ms="recipientSearch" placeholder="Search lead, slug, opener..." icon="o-magnifying-glass" clearable />
                    </div>
                    <div class="w-full sm:w-48">
                        <x-mary-select wire:model.live="recipientStatus" :options="$recipientStatuses" placeholder="All statuses" placeholder-value="" />
                    </div>
                </div>
                @can('update', $campaign)
                    <x-mary-button label="Bulk Enroll Leads" wire:click="openEnrollModal" icon="o-user-plus" class="btn-sm btn-primary text-white" />
                @endcan
            </div>

            <div class="overflow-x-auto">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>Lead / Contact</th>
                            <th>Status</th>
                            <th>Step</th>
                            <th>Personalized Opener</th>
                            <th>Next Action</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($recipients as $recipient)
                            @php
                                $person = $recipient->person ?? $recipient->lead?->person;
                                $organization = $recipient->lead?->organization ?? $person?->organization;
                                $displayName = trim((string) ($person?->name ?: $recipient->lead?->title ?: $recipient->normalized_linkedin_slug));
                                $statusBadge = match ($recipient->status) {
                                    'queued' => 'badge-neutral text-white',
                                    'leased' => 'badge-info text-white',
                                    'connect_sent' => 'badge-primary text-white',
                                    'connected', 'in_sequence' => 'badge-accent text-white',
                                    'replied', 'completed' => 'badge-success text-white',
                                    'skipped' => 'badge-warning',
                                    'failed' => 'badge-error text-white',
                                    default => 'badge-ghost',
                                };
                            @endphp
                            <tr wire:key="recipient-{{ $recipient->id }}">
                                <td>
                                    <div class="font-medium">{{ $displayName }}</div>
                                    <div class="text-xs text-base-content/60 flex flex-wrap items-center gap-2">
                                        @if($organization)
                                            <span>{{ $organization->name }}</span>
                                        @endif
                                        @php
                                            $recipientPlatform = strtolower((string) ($recipient->platform ?: 'linkedin'));
                                            $recipientProfileUrl = $recipient->resolvedProfileUrl();
                                            $recipientHandle = $recipient->resolvedNormalizedHandle();
                                            $recipientHref = $recipientPlatform === 'email'
                                                ? 'mailto:'.($recipientHandle ?: $recipientProfileUrl)
                                                : $recipientProfileUrl;
                                            $recipientLabel = match ($recipientPlatform) {
                                                'linkedin' => '/in/'.$recipientHandle,
                                                'email' => $recipientHandle ?: $recipientProfileUrl,
                                                default => '@'.$recipientHandle,
                                            };
                                        @endphp
                                        @if($recipientProfileUrl)
                                            <a href="{{ $recipientHref }}" @if($recipientPlatform !== 'email') target="_blank" rel="noopener noreferrer" @endif class="link link-primary font-mono">
                                                {{ $recipientLabel }}
                                            </a>
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    <x-mary-badge :value="ucfirst(str_replace('_', ' ', $recipient->status))" :class="$statusBadge" />
                                    @if($recipient->last_error_code)
                                        <div class="text-xs text-error font-mono mt-0.5" title="{{ $recipient->last_error_message }}">
                                            {{ $recipient->last_error_code }}
                                        </div>
                                    @endif
                                </td>
                                <td class="tabular-nums">
                                    {{ $recipient->current_step }} / {{ count($campaign->sequence_steps ?? []) }}
                                </td>
                                <td class="max-w-xs">
                                    @if($editingRecipientId === $recipient->id)
                                        <div class="flex flex-col gap-1.5">
                                            <textarea
                                                wire:model="editingOpener"
                                                rows="2"
                                                class="textarea textarea-bordered textarea-xs w-full"
                                                placeholder="Custom opener for @{{personalized_opener}}..."
                                            ></textarea>
                                            <div class="flex gap-1">
                                                <button type="button" wire:click="saveOpener" class="btn btn-xs btn-primary text-white">Save</button>
                                                <button type="button" wire:click="cancelEditingOpener" class="btn btn-xs btn-ghost">Cancel</button>
                                            </div>
                                        </div>
                                    @else
                                        <div class="flex items-start justify-between gap-2">
                                            <span class="text-xs {{ $recipient->personalized_opener ? 'text-base-content' : 'text-base-content/40 italic' }} line-clamp-2">
                                                {{ $recipient->personalized_opener ?: 'No custom opener' }}
                                            </span>
                                            @can('update', $campaign)
                                                <button
                                                    type="button"
                                                    wire:click="startEditingOpener({{ $recipient->id }})"
                                                    class="btn btn-xs btn-ghost shrink-0"
                                                    title="Edit personalized opener"
                                                >
                                                    <x-mary-icon name="o-pencil" class="w-3.5 h-3.5" />
                                                </button>
                                            @endcan
                                        </div>
                                    @endif
                                </td>
                                <td class="text-xs tabular-nums text-base-content/70">
                                    @if($recipient->next_action_at)
                                        {{ $recipient->next_action_at->diffForHumans() }}
                                    @elseif($recipient->replied_at)
                                        Replied {{ $recipient->replied_at->diffForHumans() }}
                                    @elseif($recipient->completed_at)
                                        Done {{ $recipient->completed_at->diffForHumans() }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    <div class="flex gap-1 justify-end">
                                        <x-mary-button
                                            icon="o-eye"
                                            wire:click="openMessagePreview({{ $recipient->id }})"
                                            class="btn-xs btn-square btn-outline"
                                            tooltip="Preview Rendered Message"
                                        />
                                        @can('update', $campaign)
                                            @if(in_array($recipient->status, ['failed', 'skipped'], true))
                                                <x-mary-button
                                                    icon="o-arrow-path"
                                                    wire:click="retryRecipient({{ $recipient->id }})"
                                                    class="btn-xs btn-square btn-info text-white"
                                                    tooltip="Retry Lead"
                                                />
                                            @elseif(! in_array($recipient->status, ['replied', 'completed'], true))
                                                <x-mary-button
                                                    icon="o-forward"
                                                    wire:click="skipRecipient({{ $recipient->id }})"
                                                    class="btn-xs btn-square btn-warning"
                                                    tooltip="Skip Lead"
                                                />
                                            @endif
                                            <x-mary-button
                                                icon="o-trash"
                                                wire:click="removeRecipient({{ $recipient->id }})"
                                                wire:confirm="Remove {{ $displayName }} from this campaign? The lead will remain in your CRM."
                                                class="btn-xs btn-square btn-error text-white"
                                                tooltip="Remove from Campaign"
                                                aria-label="Remove {{ $displayName }} from campaign"
                                            />
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center py-8 text-base-content/60">
                                    No recipients match this filter yet. Click <strong>Bulk Enroll Leads</strong> to enroll matching leads into this campaign.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4">
                {{ $recipients->links() }}
            </div>
        </x-mary-card>
    @endif

    {{-- Tab 2: Sequence Editor --}}
    @if($activeTab === 'sequence')
        <x-mary-form wire:submit="saveSequence">
            <x-mary-card shadow>
                @include('laravel-crm::livewire.linkedin-campaigns._sequence-editor')
                <div class="mt-5 flex justify-end">
                    <x-mary-button label="Save Sequence" type="submit" class="btn-primary text-white" spinner="saveSequence" />
                </div>
            </x-mary-card>
        </x-mary-form>
    @endif

    {{-- Tab 3: Safety & Schedule --}}
    @if($activeTab === 'settings')
        <x-mary-form wire:submit="saveSettings">
            <x-mary-card shadow title="Campaign Safety Caps & Working Schedule">
                <div class="mb-5">
                    <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.name')) }}" required />
                </div>
                @include('laravel-crm::livewire.linkedin-campaigns._safety-schedule-form')
                <div class="mt-5 flex justify-end">
                    <x-mary-button label="Save Safety & Schedule" type="submit" class="btn-primary text-white" spinner="saveSettings" />
                </div>
            </x-mary-card>
        </x-mary-form>
    @endif

    {{-- Tab 4: Chrome Extension API Token --}}
    @if($activeTab === 'extension')
        <x-mary-card shadow title="Connect Local Chrome Extension">
            @include('laravel-crm::livewire.linkedin-campaigns._api-token-panel')
        </x-mary-card>
    @endif

    {{-- Bulk Enroll Leads Modal --}}
    <x-mary-modal wire:model="showEnrollModal" title="Bulk Enroll Leads into {{ $campaign->name }}" subtitle="Pre-filtered to leads with a matching channel handle/URL on Lead or Contact Person" box-class="max-w-3xl">
        <div class="space-y-4">
            <div class="grid sm:grid-cols-2 gap-3">
                <x-mary-select
                    wire:model.live="enrollLeadSourceId"
                    :options="$leadSources"
                    option-value="id"
                    option-label="name"
                    placeholder="All Lead Sources (e.g. Opportunities, Apify, CSV)"
                    placeholder-value=""
                    label="Lead Source"
                />
                <x-mary-select
                    wire:model.live="enrollLabelId"
                    :options="$labels"
                    option-value="id"
                    option-label="name"
                    placeholder="All Labels"
                    placeholder-value=""
                    label="Label"
                />
                <x-mary-select
                    wire:model.live="enrollRelayStatus"
                    :options="$relayStatuses"
                    placeholder="Any Relay Status"
                    placeholder-value=""
                    label="Relay Status"
                />
                <x-mary-input
                    wire:model.live.debounce.300ms="enrollSearch"
                    label="Search"
                    placeholder="Title, company, email, or social handle..."
                    icon="o-magnifying-glass"
                    clearable
                />
            </div>

            @if($enrollmentPreview)
                <div class="grid grid-cols-3 gap-3">
                    <div class="rounded-lg border border-success/40 bg-success/10 p-3 text-center">
                        <div class="text-2xl font-bold tabular-nums text-success">{{ $enrollmentPreview['enrollable_count'] }}</div>
                        <div class="text-xs text-base-content/70">Valid /in/ URLs Ready</div>
                    </div>
                    <div class="rounded-lg border border-warning/40 bg-warning/10 p-3 text-center">
                        <div class="text-2xl font-bold tabular-nums text-warning">{{ $enrollmentPreview['duplicate_count'] }}</div>
                        <div class="text-xs text-base-content/70">Will Be Deduplicated</div>
                    </div>
                    <div class="rounded-lg border border-base-300 bg-base-200/50 p-3 text-center">
                        <div class="text-2xl font-bold tabular-nums">{{ $enrollmentPreview['invalid_url_count'] }}</div>
                        <div class="text-xs text-base-content/70">Non-/in/ URLs Skipped</div>
                    </div>
                </div>

                @if(! empty($enrollmentPreview['sample_leads']))
                    <div class="rounded-lg border border-base-300 overflow-hidden">
                        <div class="bg-base-200/60 px-3 py-1.5 text-xs font-semibold text-base-content/70">
                            Preview (showing {{ count($enrollmentPreview['sample_leads']) }} of {{ $enrollmentPreview['total_matched'] }} matching leads)
                        </div>
                        <div class="divide-y divide-base-200 max-h-48 overflow-y-auto">
                            @foreach($enrollmentPreview['sample_leads'] as $sample)
                                <div class="flex items-center justify-between gap-2 px-3 py-2 text-xs">
                                    <div class="truncate">
                                        <span class="font-medium">{{ $sample['title'] }}</span>
                                        <span class="text-base-content/50 font-mono ml-1">{{ $sample['linkedin_url'] }}</span>
                                    </div>
                                    @if($sample['status'] === 'ready')
                                        <span class="badge badge-success badge-xs text-white shrink-0">Ready</span>
                                    @elseif($sample['status'] === 'duplicate')
                                        <span class="badge badge-warning badge-xs shrink-0">Duplicate</span>
                                    @else
                                        <span class="badge badge-ghost badge-xs shrink-0">Invalid URL</span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endif
        </div>

        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" wire:click="$set('showEnrollModal', false)" />
            <x-mary-button
                label="Enroll {{ $enrollmentPreview['enrollable_count'] ?? 0 }} Leads"
                wire:click="enrollFilteredLeads"
                icon="o-user-plus"
                class="btn-primary text-white"
                :disabled="($enrollmentPreview['enrollable_count'] ?? 0) === 0"
                spinner="enrollFilteredLeads"
            />
        </x-slot:actions>
    </x-mary-modal>

    {{-- Message Preview Modal --}}
    <x-mary-modal wire:model="showMessagePreviewModal" title="Message Preview — {{ $previewRecipientName }}" subtitle="{{ $previewStepLabel }}">
        <div class="space-y-3">
            <div class="rounded-lg border border-base-300 bg-base-200/40 p-4 whitespace-pre-wrap text-sm">
                {{ $previewRenderedBody !== '' ? $previewRenderedBody : 'No message body configured for this step.' }}
            </div>
            <div class="flex items-center justify-between text-xs tabular-nums text-base-content/60">
                <span>{{ mb_strlen($previewRenderedBody, 'UTF-8') }} / {{ number_format($previewMaxLength) }} characters</span>
                @if($previewTruncated)
                    <span class="badge badge-warning badge-xs">Truncated to fit LinkedIn limit</span>
                @endif
            </div>
        </div>
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.close')) }}" wire:click="$set('showMessagePreviewModal', false)" />
        </x-slot:actions>
    </x-mary-modal>
</div>
