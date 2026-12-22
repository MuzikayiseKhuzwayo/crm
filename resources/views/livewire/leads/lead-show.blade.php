<div class="crm-content">
    {{-- HEADER --}}
    <x-crm-header title="{{ $lead->title }}" class="mb-5" progress-indicator >
        {{-- BADGES --}}
        <x-slot:badges>
            @if($lead->pipelineStage)
                <x-mary-badge :value="$lead->pipelineStage->name" class="badge badge-neutral text-white" />
            @endif
        </x-slot:badges>
            
        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_leads')) }}" link="{{ url(route('laravel-crm.leads.index')) }}" icon="fas.angle-double-left" class="btn-sm btn-outline" responsive />
            @can('edit crm leads')
                <button
                    type="button"
                    wire:click="requestDeepSync"
                    wire:loading.attr="disabled"
                    aria-label="Deep Sync Thread for {{ $lead->title }}"
                    class="btn btn-sm btn-outline"
                >
                    <x-mary-icon name="o-arrow-path" class="w-4 h-4 shrink-0" />
                    <span>Deep Sync Thread</span>
                </button>
                <button
                    type="button"
                    wire:click="$dispatch('open-pre-call-booking-modal', { leadId: {{ $lead->id }} })"
                    aria-label="Book Call and Arm Pre-Call Comms for {{ $lead->title }}"
                    class="btn btn-sm bg-emerald-700 text-white border-emerald-700 hover:bg-emerald-800"
                >
                    <x-mary-icon name="o-calendar-days" class="w-4 h-4 shrink-0" />
                    <span>Book Call &amp; Arm Comms</span>
                </button>
            @endcan
            @hasdealsenabled
            @can('edit crm leads')
                | <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.convert')) }}" link="{{ route('laravel-crm.deals.create', ['model' => 'lead', 'id' => $lead->id]) }}" class="btn-sm btn-success text-white" responsive  />
            @endcan
            @endhasdealsenabled
            | <livewire:crm-activity-menu /> |
            @can('edit crm leads')
                <x-mary-button link="{{ url(route('laravel-crm.leads.edit', $lead)) }}" icon="o-pencil-square" class="btn-sm btn-square btn-outline" responsive />
            @endcan
            @can('delete crm leads')
                <x-mary-button onclick="modalDeleteLead{{ $lead->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                <x-crm-delete-confirm model="lead" id="{{ $lead->id }}" />
            @endcan
        </x-slot:actions>
    </x-crm-header>

    {{-- PRE-CALL SHOW-UP & INDOCTRINATION SEQUENCE PANEL + MODAL --}}
    <livewire:crm-pre-call-booking-modal :lead="$lead" />

    {{-- LEAD HYGIENE & DUPLICATE WARNING BANNER --}}
    @php
        $hygiene = $this->hygieneReport;
    @endphp
    @if($hygiene['flagged'])
        <div class="mb-4 p-4 rounded-xl border border-error/40 bg-error/10 flex flex-col gap-3 text-xs" role="alert">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <x-mary-icon name="o-exclamation-triangle" class="w-5 h-5 text-error shrink-0" />
                    <span class="font-bold uppercase tracking-wider text-error">Lead Hygiene Flag</span>
                    @foreach($hygiene['issues'] as $issue)
                        <x-mary-badge
                            :value="$issue['label']"
                            :class="($issue['severity'] === 'error' ? 'badge-error text-white' : 'badge-warning').' badge-sm'"
                        />
                    @endforeach
                </div>
                @can('edit crm leads')
                    <a href="{{ route('laravel-crm.leads.edit', $lead) }}" class="btn btn-xs btn-outline bg-base-100">
                        Rename / Fix Lead
                    </a>
                @endcan
            </div>

            <ul class="list-disc list-inside space-y-0.5 text-base-content/90">
                @foreach($hygiene['issues'] as $issue)
                    <li>{{ $issue['detail'] }}</li>
                @endforeach
            </ul>

            @if(! empty($hygiene['duplicate_candidates']))
                <div class="pt-2 border-t border-error/20 flex flex-col gap-2">
                    <span class="font-semibold text-[11px] uppercase tracking-wider opacity-80">Suggested Merge Targets</span>
                    @foreach($hygiene['duplicate_candidates'] as $candidate)
                        <div class="flex flex-wrap items-center justify-between gap-2 bg-base-100/80 rounded-lg px-3 py-2 border border-base-content/10">
                            <div class="flex flex-wrap items-center gap-2">
                                @if($candidate['url'])
                                    <a href="{{ $candidate['url'] }}" class="font-bold text-primary hover:underline">
                                        #{{ $candidate['lead_id'] }} {{ $candidate['title'] }}
                                    </a>
                                @else
                                    <span class="font-bold">#{{ $candidate['lead_id'] }} {{ $candidate['title'] }}</span>
                                @endif
                                <span class="opacity-75">— {{ $candidate['reason'] }}</span>
                            </div>
                            @can('edit crm leads')
                                @can('delete crm leads')
                                    <button
                                        type="button"
                                        wire:click="mergeInto({{ $candidate['lead_id'] }})"
                                        wire:confirm="Merge '{{ $lead->title }}' into '#{{ $candidate['lead_id'] }} {{ $candidate['title'] }}'? All messages, notes, tasks, and campaign links will move to the target lead and this duplicate will be archived."
                                        wire:loading.attr="disabled"
                                        class="btn btn-xs btn-error text-white"
                                    >
                                        Merge into #{{ $candidate['lead_id'] }}
                                    </button>
                                @endcan
                            @endcan
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    {{-- BLOCKED OUTREACH CHANNELS & SALES NAV ESCALATION STRIP --}}
    @php
        $blockedChannels = $lead->blockedChannels();
        $hasLinkedinProfile = (bool) $lead->profileUrlForPlatform(\VentureDrake\LaravelCrm\Models\LinkedinCampaign::PLATFORM_LINKEDIN);
        $salesNavCompany = trim((string) ($lead->organization?->name ?? $lead->title ?? ''));
        $salesNavUrl = 'https://www.linkedin.com/sales/search/people?keywords='.rawurlencode(trim($salesNavCompany.' Founder OR Managing Director OR Owner'));
    @endphp
    @if(! empty($blockedChannels))
        <div class="mb-4 px-4 py-3 rounded-xl border border-warning/40 bg-warning/10 flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-bold uppercase tracking-wider text-[11px]">Unreachable Channels:</span>
                @foreach($blockedChannels as $blockedPlatform => $blockedInfo)
                    <x-mary-badge
                        :value="ucfirst($blockedPlatform).' ('.($blockedInfo['reason'] ?? 'blocked').')'"
                        class="badge-warning badge-sm"
                    />
                @endforeach
            </div>
            @if(! $hasLinkedinProfile && $salesNavCompany !== '')
                <a
                    href="{{ $salesNavUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="btn btn-xs btn-outline bg-base-100"
                >
                    Find Key Person on Sales Nav
                </a>
            @endif
        </div>
    @endif

    {{-- ACCOUNT OUTREACH INTELLIGENCE & COLLISION BANNER --}}
    @php
        $companySummary = $this->companyOutreach;
    @endphp
    @if($companySummary)
        <div class="mb-5 p-4 rounded-xl border {{ $companySummary['banner_class'] }} flex flex-col md:flex-row md:items-center justify-between gap-4 shadow-xs">
            <div class="flex items-start gap-3">
                <x-mary-icon :name="$companySummary['icon']" class="w-6 h-6 shrink-0 mt-0.5" />
                <div class="space-y-1">
                    <div class="flex items-center gap-2">
                        <span class="font-bold text-sm tracking-wide uppercase">{{ $companySummary['headline'] }}</span>
                        <x-mary-badge :value="$companySummary['badge_label']" :class="$companySummary['badge_class'].' text-white text-xs'" />
                    </div>
                    <p class="text-xs opacity-90 leading-relaxed">{{ $companySummary['description'] }}</p>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0 self-end md:self-center">
                @if($lead->organization)
                    @if($companySummary['status'] === 'disqualified')
                        <x-mary-button label="Clear Do Not Contact" wire:click="clearCompanyDisqualified" icon="o-check" class="btn-xs btn-outline bg-base-100" spinner="clearCompanyDisqualified" />
                    @else
                        <x-mary-button label="Mark Company as Disqualified" wire:click="markCompanyDisqualified" icon="o-no-symbol" class="btn-xs btn-outline btn-error bg-base-100" spinner="markCompanyDisqualified" />
                    @endif
                    <x-mary-button label="View Company" link="{{ route('laravel-crm.organizations.show', $lead->organization) }}" icon="o-arrow-top-right-on-square" class="btn-xs btn-outline bg-base-100" />
                @endif
            </div>

            @if($lead->organization && $companySummary['total_leads_count'] > 1)
                <div class="w-full pt-3 mt-1 border-t border-base-content/10 flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div class="flex items-center gap-2">
                        <span class="font-bold uppercase tracking-wider text-[11px] opacity-80 flex items-center gap-1">
                            <x-mary-icon name="o-arrow-path-rounded-square" class="w-4 h-4 shrink-0" style="width:16px;height:16px;" />
                            Account Outreach Relay:
                        </span>
                        @php
                            $badge = $lead->relay_badge;
                        @endphp
                        <x-mary-badge :value="$badge['label']" :class="$badge['class'].' badge-sm'" />
                        @if($lead->relay_activated_at && $lead->relay_status === 'active')
                            <span class="text-base-content/70 text-[11px]">
                                (Active {{ $lead->relay_activated_at->diffForHumans() }})
                            </span>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        @php
                            $companyStandbyCount = $lead->organization ? $lead->organization->leads()->where('relay_status', 'standby')->count() : 0;
                        @endphp
                        @if($lead->relay_status === 'standby')
                            <x-mary-button label="Activate from Standby" wire:click="activateFromStandby" icon="o-bolt" class="btn-xs btn-success text-white font-semibold" spinner="activateFromStandby" />
                            @if($companyStandbyCount > 1)
                                <x-mary-button label="Activate All Standby at Co ({{ $companyStandbyCount }})" wire:click="activateAllCompanyStandby" icon="o-bolt" class="btn-xs btn-outline bg-base-100" spinner="activateAllCompanyStandby" />
                            @endif
                        @elseif($lead->relay_status === 'active')
                            @if($companyStandbyCount > 0)
                                <x-mary-button label="Activate All Standby at Co ({{ $companyStandbyCount }})" wire:click="activateAllCompanyStandby" icon="o-bolt" class="btn-xs btn-outline btn-success bg-base-100" spinner="activateAllCompanyStandby" />
                            @endif
                            <x-mary-button label="Pass to Next Colleague" wire:click="rotateRelay('passed by rep')" icon="o-arrow-right-circle" class="btn-xs btn-outline bg-base-100" spinner="rotateRelay" />
                        @elseif(empty($lead->relay_status))
                            <x-mary-button label="Initialize Relay Basket" wire:click="initializeRelayQueue" icon="o-queue-list" class="btn-xs btn-outline bg-base-100" spinner="initializeRelayQueue" />
                        @endif
                    </div>
                </div>
            @endif
        </div>
    @endif

    {{-- PIPELINE STAGE PROGRESSION & QUICK TASK AUTOMATION BAR --}}
    <x-mary-card shadow class="mb-5 border border-base-300">
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <x-mary-icon name="o-funnel" class="w-5 h-5 text-primary shrink-0" />
                    <span class="font-bold text-sm uppercase tracking-wider text-base-content/80">Pipeline Stage:</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    @foreach($this->pipelineStages as $stage)
                        @php
                            $isCurrent = $lead->pipeline_stage_id == $stage->id;
                        @endphp
                        <button wire:click="updateStage({{ $stage->id }})" 
                                class="btn btn-xs rounded-full font-semibold transition-all {{ $isCurrent ? 'btn-primary text-white shadow-xs' : 'btn-outline border-base-300 text-base-content/70 hover:btn-neutral' }}">
                            @if($isCurrent)
                                <x-mary-icon name="o-check-circle" class="w-3.5 h-3.5 mr-0.5 shrink-0" style="width:14px;height:14px;" />
                            @endif
                            <span>{{ $stage->name }}</span>
                        </button>
                    @endforeach
                </div>
            </div>

            @php
                $pb = $this->playbook;
                $recommendedKey = $pb['recommended_angle'];
                $recommendedTemplate = $pb['templates'][$recommendedKey] ?? reset($pb['templates']);
                $isTechfusion = ($pb['brand'] ?? '') === 'techfusion';
            @endphp
            <div class="pt-3 border-t border-base-200 flex flex-col md:flex-row md:items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold uppercase tracking-wider text-xs flex items-center gap-1.5 text-base-content/80">
                        <x-mary-icon name="o-sparkles" class="w-4 h-4 text-warning shrink-0" />
                        {{ $pb['brand_label'] }} Playbook:
                    </span>
                    <x-mary-badge :value="'🎯 Auto-Detected: '.$recommendedTemplate['angle_label']" class="badge-warning text-neutral-900 font-bold text-xs" />
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    @if(str_contains(strtolower($lead->pipelineStage?->name ?? ''), 'connection request'))
                        <x-mary-button 
                            label="✓ Mark Connected" 
                            wire:click="markConnected" 
                            icon="o-check-badge" 
                            class="btn-xs btn-success text-white font-semibold" 
                            spinner="markConnected" 
                        />
                    @endif
                    <x-mary-button 
                        label="+ Connect (Auto Angle)" 
                        wire:click="createStageTask('{{ $recommendedKey }}')" 
                        icon="o-user-plus" 
                        class="btn-xs btn-primary text-white" 
                        spinner="createStageTask" 
                    />
                    @if($isTechfusion)
                        <x-mary-button 
                            label="+ Scenario 1 (Case Study)" 
                            wire:click="createStageTask('tfa_scenario_1')" 
                            icon="o-document-text" 
                            class="btn-xs btn-outline btn-info" 
                            spinner="createStageTask" 
                        />
                        <x-mary-button 
                            label="+ Blueprint & Reliability" 
                            wire:click="createStageTask('tfa_scenario_3_1')" 
                            icon="o-beaker" 
                            class="btn-xs btn-outline btn-secondary" 
                            spinner="createStageTask" 
                        />
                        <x-mary-button 
                            label="+ 30-Min Whiteboard Call" 
                            wire:click="createStageTask('tfa_call_transition')" 
                            icon="o-phone" 
                            class="btn-xs btn-outline btn-warning" 
                            spinner="createStageTask" 
                        />
                    @else
                        <x-mary-button 
                            label="+ Scenario 1 (Audit)" 
                            wire:click="createStageTask('scenario_1')" 
                            icon="o-document-text" 
                            class="btn-xs btn-outline btn-info" 
                            spinner="createStageTask" 
                        />
                        <x-mary-button 
                            label="+ Scenario 2 (Offer Kit)" 
                            wire:click="createStageTask('scenario_2')" 
                            icon="o-beaker" 
                            class="btn-xs btn-outline btn-secondary" 
                            spinner="createStageTask" 
                        />
                        <x-mary-button 
                            label="+ 15-Min Sync Call" 
                            wire:click="createStageTask('call_transition')" 
                            icon="o-phone" 
                            class="btn-xs btn-outline btn-warning" 
                            spinner="createStageTask" 
                        />
                    @endif
                    <x-mary-button 
                        label="Playbook & Objections ({{ count($pb['templates']) }})" 
                        onclick="modalPlaybook{{ $lead->id }}.showModal()" 
                        icon="o-book-open" 
                        class="btn-xs btn-outline btn-neutral" 
                    />
                </div>
            </div>
        </div>
    </x-mary-card>

    <div class="grid lg:grid-cols-2 gap-5 items-start">
        <div class="grid gap-y-5">
            {{-- CONVERSATION INTELLIGENCE PANEL --}}
            @php
                $convIntel = $this->conversationIntelligence;
                $hasIntel = ! empty($convIntel);
                $intelBullets = is_array($convIntel['summary_bullets'] ?? null) ? $convIntel['summary_bullets'] : [];
                $intelStakeholders = is_array($convIntel['stakeholders'] ?? null) ? $convIntel['stakeholders'] : [];
                $intelPainPoints = is_array($convIntel['pain_points'] ?? null) ? $convIntel['pain_points'] : [];
                $intelObjections = is_array($convIntel['objections'] ?? null) ? $convIntel['objections'] : [];
                $intelBuyingSignals = is_array($convIntel['buying_signals'] ?? null) ? $convIntel['buying_signals'] : [];
                $intelCompany = is_array($convIntel['company_details'] ?? null) ? $convIntel['company_details'] : [];
                $intelDeterministic = is_array($convIntel['deterministic'] ?? null) ? $convIntel['deterministic'] : [];
                $intelEmails = array_values(array_filter(
                    is_array($intelDeterministic['emails'] ?? null) ? $intelDeterministic['emails'] : [],
                    fn ($row) => is_array($row) && empty($row['is_own_domain'])
                ));
                $intelPhones = is_array($intelDeterministic['phones'] ?? null) ? $intelDeterministic['phones'] : [];
                $intelMeetings = is_array($intelDeterministic['meeting_links'] ?? null) ? $intelDeterministic['meeting_links'] : [];
                $intelChannels = is_array($convIntel['channels'] ?? null) ? $convIntel['channels'] : [];
            @endphp
            <section
                aria-label="Conversation Intelligence"
                data-slot="conversation-intelligence-card"
                class="rounded-xl border border-base-content/20 bg-base-100 text-base-content"
            >
                <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 border-b border-base-content/15">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-base font-semibold text-base-content">Conversation Intelligence</h2>
                            @if($hasIntel)
                                <span class="inline-flex items-center rounded-md border border-base-content/25 bg-base-200 px-2 py-0.5 text-xs font-medium text-base-content tabular-nums">
                                    {{ (int) ($convIntel['messages_analyzed'] ?? 0) }} msgs
                                </span>
                                @foreach($intelChannels as $channel)
                                    <span class="inline-flex items-center rounded-md border border-base-content/25 bg-base-200 px-2 py-0.5 text-xs font-medium text-base-content capitalize">
                                        {{ $channel }}
                                    </span>
                                @endforeach
                            @endif
                        </div>
                        @if($lead->conversation_intelligence_synced_at)
                            <p class="text-xs text-base-content/80 tabular-nums">
                                Last analyzed {{ $lead->conversation_intelligence_synced_at->diffForHumans() }}
                                @if(! empty($convIntel['preferred_channel']))
                                    · Preferred channel: <span class="font-medium capitalize">{{ $convIntel['preferred_channel'] }}</span>
                                @endif
                            </p>
                        @endif
                    </div>

                    @can('edit crm leads')
                        <button
                            type="button"
                            wire:click="reanalyzeConversation"
                            wire:loading.attr="disabled"
                            wire:target="reanalyzeConversation"
                            aria-label="Re-Analyze Conversation Intelligence for {{ $lead->title }}"
                            class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border border-base-content/60 bg-base-100 text-xs font-medium text-base-content hover:bg-base-200 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary transition-colors cursor-pointer disabled:opacity-60"
                        >
                            <x-mary-icon name="o-sparkles" class="w-4 h-4 shrink-0" />
                            <span wire:loading.remove wire:target="reanalyzeConversation">Re-Analyze Now</span>
                            <span wire:loading wire:target="reanalyzeConversation">Analyzing…</span>
                        </button>
                    @endcan
                </div>

                <div class="p-5 space-y-4">
                    @if(! $hasIntel)
                        <p class="text-sm text-base-content/80 leading-relaxed">
                            No conversation intelligence extracted yet. Click <span class="font-medium text-base-content">Re-Analyze Now</span> to mine this lead's cross-channel transcript for summary bullets, emails, phone numbers, stakeholders, and pain points.
                        </p>
                    @else
                        {{-- Executive Summary --}}
                        @if(! empty($intelBullets))
                            <div class="space-y-2">
                                <h3 class="text-xs font-semibold text-base-content">Executive summary</h3>
                                <ul class="list-disc pl-5 space-y-1 text-sm text-base-content leading-relaxed">
                                    @foreach($intelBullets as $bullet)
                                        <li>{{ $bullet }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        {{-- Committed Next Step --}}
                        @if(! empty($convIntel['committed_next_step']))
                            <div class="rounded-lg border border-base-content/20 bg-base-200/70 px-3.5 py-2.5 text-sm text-base-content">
                                <span class="font-semibold">Committed next step:</span>
                                <span>{{ $convIntel['committed_next_step'] }}</span>
                            </div>
                        @endif

                        {{-- Pain Points, Objections & Buying Signals --}}
                        @if(! empty($intelPainPoints) || ! empty($intelObjections) || ! empty($intelBuyingSignals))
                            <div class="grid sm:grid-cols-2 gap-3 pt-1">
                                @if(! empty($intelPainPoints))
                                    <div class="rounded-lg border border-base-content/20 bg-base-100 p-3 space-y-1.5">
                                        <h3 class="text-xs font-semibold text-base-content">Pain points</h3>
                                        <ul class="list-disc pl-4 space-y-1 text-xs text-base-content leading-relaxed">
                                            @foreach($intelPainPoints as $point)
                                                <li>{{ $point }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                                @if(! empty($intelObjections))
                                    <div class="rounded-lg border border-base-content/20 bg-base-100 p-3 space-y-1.5">
                                        <h3 class="text-xs font-semibold text-base-content">Objections</h3>
                                        <ul class="list-disc pl-4 space-y-1 text-xs text-base-content leading-relaxed">
                                            @foreach($intelObjections as $objection)
                                                <li>{{ $objection }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                                @if(! empty($intelBuyingSignals))
                                    <div class="rounded-lg border border-base-content/20 bg-base-100 p-3 space-y-1.5 sm:col-span-2">
                                        <h3 class="text-xs font-semibold text-base-content">Buying signals</h3>
                                        <ul class="list-disc pl-4 space-y-1 text-xs text-base-content leading-relaxed">
                                            @foreach($intelBuyingSignals as $signal)
                                                <li>{{ $signal }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                            </div>
                        @endif

                        {{-- Extracted Stakeholders with 1-click [Add Contact] --}}
                        @if(! empty($intelStakeholders))
                            <div class="space-y-2 pt-1">
                                <h3 class="text-xs font-semibold text-base-content">Extracted stakeholders</h3>
                                <div class="space-y-2">
                                    @foreach($intelStakeholders as $idx => $stakeholder)
                                        @php
                                            $sName = $stakeholder['name'] ?? 'Unknown Stakeholder';
                                            $sRole = $stakeholder['role'] ?? null;
                                            $sEmail = $stakeholder['email'] ?? null;
                                            $sPhone = $stakeholder['phone'] ?? null;
                                            $inCrm = ! empty($stakeholder['already_in_crm']);
                                            $isPrimary = ! empty($stakeholder['is_primary_contact']);
                                            $personId = $stakeholder['person_id'] ?? null;
                                        @endphp
                                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-base-content/20 bg-base-100 px-3 py-2.5">
                                            <div class="space-y-0.5 min-w-0">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="text-sm font-medium text-base-content">{{ $sName }}</span>
                                                    @if($sRole)
                                                        <span class="text-xs text-base-content/80">· {{ $sRole }}</span>
                                                    @endif
                                                </div>
                                                <div class="flex flex-wrap items-center gap-3 text-xs text-base-content/80">
                                                    @if($sEmail)
                                                        <a href="mailto:{{ $sEmail }}" class="underline underline-offset-2 text-base-content hover:text-primary">{{ $sEmail }}</a>
                                                    @endif
                                                    @if($sPhone)
                                                        <a href="tel:{{ $sPhone }}" class="underline underline-offset-2 text-base-content hover:text-primary tabular-nums">{{ $sPhone }}</a>
                                                    @endif
                                                </div>
                                            </div>
                                            <div class="shrink-0">
                                                @if($inCrm)
                                                    <span class="inline-flex items-center rounded-md border border-base-content/25 bg-base-200 px-2 py-1 text-xs font-medium text-base-content">
                                                        {{ $isPrimary ? 'Primary contact' : 'In CRM' }}
                                                    </span>
                                                @else
                                                    @can('edit crm leads')
                                                        <button
                                                            type="button"
                                                            wire:click="addExtractedStakeholder({{ $idx }})"
                                                            wire:loading.attr="disabled"
                                                            aria-label="Add Contact {{ $sName }}"
                                                            class="inline-flex items-center gap-1 h-8 px-3 rounded-lg border border-emerald-500 bg-emerald-700 text-white text-xs font-medium hover:bg-emerald-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 transition-colors cursor-pointer"
                                                        >
                                                            <x-mary-icon name="o-user-plus" class="w-3.5 h-3.5 shrink-0" />
                                                            <span>Add Contact</span>
                                                        </button>
                                                    @endcan
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        {{-- Extracted Emails, Phones & Meeting Links (Pass 1 Provenance) --}}
                        @if(! empty($intelEmails) || ! empty($intelPhones) || ! empty($intelMeetings))
                            <div class="pt-3 border-t border-base-content/15 space-y-2">
                                <h3 class="text-xs font-semibold text-base-content">Verified contact signals</h3>
                                <div class="flex flex-wrap gap-2 text-xs">
                                    @foreach($intelEmails as $row)
                                        <span class="inline-flex items-center gap-1 rounded-md border border-base-content/25 bg-base-200 px-2 py-1 text-base-content">
                                            <span>{{ $row['value'] }}</span>
                                            @if(! empty($row['outreach_activity_id']))
                                                <span class="text-base-content/80 tabular-nums">#{{ $row['outreach_activity_id'] }}</span>
                                            @endif
                                        </span>
                                    @endforeach
                                    @foreach($intelPhones as $row)
                                        <span class="inline-flex items-center gap-1 rounded-md border border-base-content/25 bg-base-200 px-2 py-1 text-base-content tabular-nums">
                                            <span>{{ $row['value'] }}</span>
                                            @if(! empty($row['outreach_activity_id']))
                                                <span class="text-base-content/80">#{{ $row['outreach_activity_id'] }}</span>
                                            @endif
                                        </span>
                                    @endforeach
                                    @foreach($intelMeetings as $row)
                                        <a href="{{ $row['value'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 rounded-md border border-base-content/30 bg-base-100 px-2 py-1 text-base-content underline underline-offset-2 hover:bg-base-200">
                                            <span>{{ $row['provider'] ?? 'Meeting link' }}</span>
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @endif
                </div>
            </section>

            {{-- Sales Insights (C.L.O.S.E.R. Closing HUD) --}}
            @php
                $salesInsights = is_array($convIntel['sales_insights'] ?? null) ? $convIntel['sales_insights'] : null;
                $closerStage = $salesInsights['closer_stage'] ?? null;
                $closerStageLabel = $salesInsights['closer_stage_label'] ?? null;
                $closerRationale = $salesInsights['closer_stage_rationale'] ?? null;
                $bantZombies = is_array($salesInsights['bant_zombies'] ?? null) ? $salesInsights['bant_zombies'] : [];
                $objectionTactic = is_array($salesInsights['objection_tactic'] ?? null) ? $salesInsights['objection_tactic'] : null;
                $nextClosingMove = $salesInsights['next_closing_move'] ?? null;
                $momentumCue = $salesInsights['momentum_cue'] ?? null;
            @endphp
            <section
                aria-label="Sales Insights"
                data-slot="sales-insights-card"
                class="rounded-xl border border-base-content/20 bg-base-100 text-base-content"
            >
                <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 border-b border-base-content/15">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-base font-semibold text-base-content">Sales Insights</h2>
                            <span class="inline-flex items-center rounded-md border border-base-content/25 bg-base-200 px-2 py-0.5 text-xs font-medium text-base-content">
                                C.L.O.S.E.R.
                            </span>
                            @if($closerStage)
                                <span
                                    data-slot="closer-stage-badge"
                                    class="inline-flex items-center rounded-md border border-primary/50 bg-primary/10 px-2 py-0.5 text-xs font-semibold text-base-content"
                                >
                                    {{ $closerStage }} — {{ $closerStageLabel ?: 'Clarify' }}
                                </span>
                            @endif
                        </div>
                        @if($momentumCue)
                            <p class="text-xs text-base-content/85">
                                {{ $momentumCue }}
                            </p>
                        @endif
                    </div>
                </div>

                <div class="p-5 space-y-4">
                    @if(! $salesInsights)
                        <p class="text-sm text-base-content/80 leading-relaxed">
                            No C.L.O.S.E.R. sales insights generated yet. Run <span class="font-medium text-base-content">Re-Analyze Now</span> above to diagnose the deal stage, BANT zombies, objection tactics, and next closing move.
                        </p>
                    @else
                        @if($closerRationale)
                            <p class="text-sm text-base-content leading-relaxed">
                                {{ $closerRationale }}
                            </p>
                        @endif

                        @if($nextClosingMove)
                            <div
                                data-slot="next-closing-move"
                                class="rounded-lg border border-base-content/25 bg-base-200/70 px-3.5 py-2.5 text-sm text-base-content"
                            >
                                <span class="font-semibold">Next closing move:</span>
                                <span>{{ $nextClosingMove }}</span>
                            </div>
                        @endif

                        {{-- BANT Zombie Radar --}}
                        @if(! empty($bantZombies))
                            <div class="space-y-2">
                                <h3 class="text-xs font-semibold text-base-content">BANT zombie radar</h3>
                                <div class="grid sm:grid-cols-2 gap-2.5">
                                    @foreach(['budget' => 'Budget', 'authority' => 'Authority', 'need' => 'Need', 'timing' => 'Timing'] as $bKey => $bLabel)
                                        @php
                                            $bEntry = is_array($bantZombies[$bKey] ?? null) ? $bantZombies[$bKey] : ['status' => 'unknown', 'evidence' => null];
                                            $bStatus = $bEntry['status'] ?? 'unknown';
                                            $bEvidence = $bEntry['evidence'] ?? null;
                                            $bBadgeLabel = match ($bStatus) {
                                                'confirmed' => 'Confirmed',
                                                'red_flag' => 'Red flag',
                                                default => 'Unknown',
                                            };
                                            $bBadgeClass = match ($bStatus) {
                                                'confirmed' => 'border-emerald-600/50 bg-emerald-600/15 text-base-content',
                                                'red_flag' => 'border-error/60 bg-error/15 text-base-content',
                                                default => 'border-base-content/25 bg-base-200 text-base-content/85',
                                            };
                                        @endphp
                                        <div
                                            data-slot="bant-item"
                                            data-bant-key="{{ $bKey }}"
                                            data-bant-status="{{ $bStatus }}"
                                            class="rounded-lg border border-base-content/20 bg-base-100 p-3 space-y-1"
                                        >
                                            <div class="flex items-center justify-between gap-2">
                                                <span class="text-xs font-semibold text-base-content">{{ $bLabel }}</span>
                                                <span class="inline-flex items-center rounded-md border px-2 py-0.5 text-[11px] font-medium {{ $bBadgeClass }}">
                                                    {{ $bBadgeLabel }}
                                                </span>
                                            </div>
                                            @if($bEvidence)
                                                <p class="text-xs text-base-content/85 leading-relaxed">{{ $bEvidence }}</p>
                                            @else
                                                <p class="text-xs text-base-content/60">Not surfaced in transcript yet.</p>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        {{-- Objection -> AAA Tactic --}}
                        @if(! empty($objectionTactic))
                            <div
                                data-slot="objection-aaa-tactic"
                                class="rounded-lg border border-base-content/20 bg-base-100 p-3.5 space-y-2"
                            >
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h3 class="text-xs font-semibold text-base-content">Objection &amp; AAA tactic</h3>
                                    @if(! empty($objectionTactic['tactic_name']))
                                        <span class="inline-flex items-center rounded-md border border-base-content/30 bg-base-200 px-2 py-0.5 text-xs font-medium text-base-content">
                                            {{ $objectionTactic['tactic_name'] }}
                                        </span>
                                    @endif
                                </div>
                                @if(! empty($objectionTactic['objection']))
                                    <p class="text-xs text-base-content/85">
                                        <span class="font-semibold text-base-content">Detected:</span> {{ $objectionTactic['objection'] }}
                                    </p>
                                @endif
                                <dl class="space-y-1.5 text-xs text-base-content">
                                    @if(! empty($objectionTactic['acknowledge']))
                                        <div>
                                            <dt class="inline font-semibold">Acknowledge:</dt>
                                            <dd class="inline text-base-content/90">{{ $objectionTactic['acknowledge'] }}</dd>
                                        </div>
                                    @endif
                                    @if(! empty($objectionTactic['associate']))
                                        <div>
                                            <dt class="inline font-semibold">Associate:</dt>
                                            <dd class="inline text-base-content/90">{{ $objectionTactic['associate'] }}</dd>
                                        </div>
                                    @endif
                                    @if(! empty($objectionTactic['ask']))
                                        <div>
                                            <dt class="inline font-semibold">Ask:</dt>
                                            <dd class="inline text-base-content/90">{{ $objectionTactic['ask'] }}</dd>
                                        </div>
                                    @endif
                                </dl>
                            </div>
                        @endif
                    @endif
                </div>
            </section>

            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.details')) }}" shadow separator>
                <div class="grid gap-y-3">
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.created')) }}</strong>
                        <span>
                        {{ $lead->created_at->diffForHumans() }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.number')) }}</strong>
                        <span>
                        {{ $lead->lead_id }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.value')) }}</strong>
                        <span>
                       {{ money($lead->amount, $lead->currency) }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.description')) }}</strong>
                        <span>
                        {{ $lead->description }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.lead_source')) }}</strong>
                        <span>
                        {{ $lead->leadSource->name ?? '-' }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.labels')) }}</strong>
                        <span>
                        @foreach($lead->labels as $label)
                            <x-mary-badge :value="$label->name" class="badge-sm text-white" :style="'border-color: #'.$label->hex.'; background-color: #'.$label->hex" />
                        @endforeach
                    </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.owner')) }}</strong>
                        <span>
                        @if( $lead->ownerUser)<a href="{{ route('laravel-crm.users.show', $lead->ownerUser) }}" class="link link-hover link-primary">{{ $lead->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                        </span>
                    </div>
                    <x-crm-custom-field-values :model="$lead"/>
                </div>
            </x-mary-card>
            <x-crm-custom-field-values :model="$lead" :group="true" />
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.contact')) }}" shadow separator>
                <div class="grid gap-y-5">
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.user-circle" />
                        <span>
                        @if($lead->person)<a href="{{ route('laravel-crm.people.show',$lead->person) }}" class="link link-hover link-primary">{{ $lead->person->name }}</a>@endif
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.envelope" />
                        <span>
                        @if($email)
                        <a href="mailto:{{ $email->address }}">{{ $email->address }}</a> ({{ ucfirst($email->type) }})
                        @endif
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.phone" />
                        <span>
                        @if($phone)
                        <a href="tel:{{ $phone->number }}">{{ $phone->number }}</a> ({{ ucfirst($phone->type) }})
                        @endif
                        </span>
                    </div>
                    @php
                        $linkedinUrl = $lead->linkedin_url;
                        $xUrl = $lead->x_url;
                        $skoolUrl = $lead->skool_url;
                        $instagramUrl = $lead->instagram_url;
                        $facebookUrl = $lead->facebook_url;
                        $website = $lead->website ?: $lead->person?->website;
                    @endphp
                    @if($linkedinUrl || $xUrl || $skoolUrl || $instagramUrl || $facebookUrl || $website)
                        <div class="pt-3 border-t border-base-200">
                            <span class="text-xs font-bold text-base-content/70 block mb-2">Social & Web Links:</span>
                            <div class="flex flex-wrap gap-2">
                                @if($linkedinUrl)
                                    <a href="{{ $linkedinUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-primary gap-1">
                                        <x-mary-icon name="o-link" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                                        <span>LinkedIn</span>
                                    </a>
                                @endif
                                @if($skoolUrl)
                                    <a href="{{ $skoolUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-secondary gap-1">
                                        <x-mary-icon name="o-academic-cap" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                                        <span>Skool</span>
                                    </a>
                                @endif
                                @if($xUrl)
                                    <a href="{{ $xUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-info gap-1">
                                        <x-mary-icon name="o-hashtag" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                                        <span>X</span>
                                    </a>
                                @endif
                                @if($instagramUrl)
                                    <a href="{{ $instagramUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-accent gap-1">
                                        <x-mary-icon name="o-camera" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                                        <span>Instagram</span>
                                    </a>
                                @endif
                                @if($facebookUrl)
                                    <a href="{{ $facebookUrl }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-primary gap-1">
                                        <x-mary-icon name="o-user-group" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                                        <span>Facebook</span>
                                    </a>
                                @endif
                                @if($website)
                                    <a href="{{ str_starts_with($website, 'http') ? $website : 'https://'.$website }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline btn-neutral gap-1">
                                        <x-mary-icon name="o-globe-alt" class="w-3.5 h-3.5 shrink-0" style="width:14px;height:14px;" />
                                        <span>Website</span>
                                    </a>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </x-mary-card>
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.organization')) }}" shadow separator>
                <div class="grid gap-y-5">
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.building" />
                        <span>
                        @if($lead->organization)<a href="{{ route('laravel-crm.organizations.show',$lead->organization) }}">{{ $lead->organization->name }}</a>@endif
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.map-marker" />
                        <span>
                        {{ ($address) ? \VentureDrake\LaravelCrm\Http\Helpers\AddressLine\addressSingleLine($address) : null }}
                        </span>
                    </div>
                </div>
            </x-mary-card>
            @if($companySummary && $companySummary['other_leads']->isNotEmpty())
                <x-mary-card title="Colleagues at {{ $lead->organization->name }} ({{ $companySummary['other_leads']->count() }})" shadow separator>
                    <div class="space-y-2.5">
                        @foreach($companySummary['other_leads'] as $otherLead)
                            <div class="flex items-center justify-between p-2.5 rounded-lg border border-base-200 bg-base-100 hover:bg-base-200/50 transition-colors gap-2">
                                <div class="space-y-0.5">
                                    <div class="flex items-center gap-1.5">
                                        <a href="{{ route('laravel-crm.leads.show', $otherLead) }}" class="font-bold text-xs hover:text-primary hover:underline">
                                            {{ $otherLead->person?->name ?: $otherLead->title }}
                                        </a>
                                        @if($otherLead->person && $otherLead->title !== $otherLead->person->name)
                                            <span class="text-[11px] text-base-content/60">· {{ $otherLead->title }}</span>
                                        @endif
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2 text-[11px] text-base-content/60">
                                        <span>Owner: {{ $otherLead->ownerUser?->name ?: 'Unallocated' }}</span>
                                        @if($otherLead->amount)
                                            <span>· {{ money($otherLead->amount, $otherLead->currency) }}</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="flex items-center gap-1.5 shrink-0">
                                    @php
                                        $otherRelayBadge = $otherLead->relay_badge;
                                    @endphp
                                    <x-mary-badge :value="$otherRelayBadge['label']" :class="$otherRelayBadge['class'].' badge-xs'" />
                                    @if($otherLead->pipelineStage)
                                        <x-mary-badge :value="$otherLead->pipelineStage->name" class="badge-xs badge-neutral text-white" />
                                    @endif
                                    <x-mary-button icon="o-arrow-top-right-on-square" link="{{ route('laravel-crm.leads.show', $otherLead) }}" class="btn-xs btn-ghost btn-square" />
                                </div>
                            </div>
                        @endforeach
                    </div>
                </x-mary-card>
            @endif
        </div>
        <div>
            <livewire:crm-activity-tabs :model="$lead" />
        </div>
    </div>

    {{-- PLAYBOOK & OBJECTION HANDLING MODAL --}}
    <x-mary-modal id="modalPlaybook{{ $lead->id }}" class="backdrop-blur-xs" box-class="max-w-4xl max-h-[90vh] overflow-y-auto">
        <div class="space-y-6">
            {{-- MODAL HEADER --}}
            <div class="flex items-start justify-between border-b border-base-200 pb-4">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-mary-icon name="o-bolt" class="w-6 h-6 text-warning" />
                        <h3 class="text-lg font-bold">{{ $pb['name'] }}</h3>
                        <x-mary-badge :value="$pb['id']" class="badge-neutral text-white text-xs font-mono" />
                        <x-mary-badge :value="$pb['brand_label']" class="badge-primary text-white text-xs font-bold" />
                    </div>
                    <p class="text-xs text-base-content/70">
                        <strong>Target Audience:</strong> {{ $pb['target_audience'] }}
                    </p>
                    <p class="text-xs text-base-content/70">
                        <strong>Guiding Principle:</strong> {{ $pb['guiding_principle'] }}
                    </p>
                    <p class="text-xs text-primary font-medium">
                        Prospect: <strong>{{ $this->lead->person?->name ?: $this->lead->title }}</strong> · Organization: <strong>{{ $this->lead->organization?->name ?: 'Not linked' }}</strong>
                    </p>
                </div>
            </div>

            @if($isTechfusion)
                {{-- TECHFUSION AUTOMATA: 1. LINKEDIN CONNECTION NOTES --}}
                <div class="space-y-3">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-link" class="w-4 h-4 text-primary" />
                            1. LinkedIn Connection Notes (&lt; 300 Characters)
                        </h4>
                        <span class="text-xs text-base-content/60">Strictly character-capped, engineer-to-operator tone</span>
                    </div>

                    <div class="grid md:grid-cols-2 gap-3">
                        @foreach(['tfa_connection_angle_a', 'tfa_connection_angle_b', 'tfa_connection_angle_c', 'tfa_connection_angle_d'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border {{ $tmpl['is_recommended'] ? 'border-warning/80 bg-warning/5 ring-1 ring-warning/30' : 'border-base-300 bg-base-100' }} flex flex-col justify-between gap-3 text-xs">
                                    <div class="space-y-1.5">
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-bold">{{ $tmpl['angle_label'] }}</span>
                                            @if($tmpl['is_recommended'])
                                                <x-mary-badge value="RECOMMENDED" class="badge-warning text-neutral-900 badge-xs font-bold" />
                                            @endif
                                        </div>
                                        <div class="p-2 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
                                            {{ $tmpl['body'] }}
                                        </div>
                                    </div>
                                    <div class="flex items-center justify-between pt-2 border-t border-base-200 text-[11px]">
                                        <span class="font-mono {{ $tmpl['is_valid_length'] ? 'text-success' : 'text-error font-bold' }}">
                                            {{ $tmpl['char_count'] }} / 300 chars
                                        </span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-primary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- TECHFUSION AUTOMATA: 2. CONVERSATIONAL CADENCE / SCENARIOS --}}
                <div class="space-y-3 pt-3 border-t border-base-200">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-chat-bubble-left-right" class="w-4 h-4 text-info" />
                            2. Conversational Flow (Event-Driven Steps)
                        </h4>
                        <span class="text-xs text-base-content/60">Triggered by prospect behavior & case studies</span>
                    </div>

                    <div class="grid md:grid-cols-2 gap-3">
                        @foreach(['tfa_scenario_1', 'tfa_scenario_2', 'tfa_scenario_3', 'tfa_scenario_3_1', 'tfa_scenario_3_2', 'tfa_scenario_4', 'tfa_scenario_5', 'tfa_call_transition'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border border-base-300 bg-base-100 flex flex-col justify-between gap-3 text-xs">
                                    <div class="space-y-1.5">
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-bold">{{ $tmpl['angle_label'] }}</span>
                                            <x-mary-badge :value="'+'.$tmpl['due_in_days'].'d delay'" class="badge-neutral text-white badge-xs" />
                                        </div>
                                        <div class="p-2 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed whitespace-pre-line text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
{{ $tmpl['body'] }}
                                        </div>
                                    </div>
                                    <div class="flex items-center justify-between pt-2 border-t border-base-200 text-[11px]">
                                        <span class="text-base-content/60">Target: {{ $tmpl['target_stage'] }}</span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-primary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- TECHFUSION AUTOMATA: 3. OPERATOR OBJECTION HANDLING --}}
                <div class="space-y-3 pt-3 border-t border-base-200">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-shield-check" class="w-4 h-4 text-secondary" />
                            3. Operator Objection Handling (Deterministic & Technical)
                        </h4>
                        <span class="text-xs text-base-content/60">Overcoming Zapier fragility, LLM hallucination & POPIA compliance</span>
                    </div>

                    <div class="space-y-2.5">
                        @foreach(['tfa_objection_zapier', 'tfa_objection_hallucination', 'tfa_objection_pricing', 'tfa_objection_popia_gdpr', 'tfa_objection_security', 'tfa_objection_internal_eng', 'tfa_objection_whatsapp_reliability', 'tfa_objection_saas_lockin'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border border-base-300 bg-base-100 space-y-2 text-xs">
                                    <div class="flex items-center justify-between gap-1">
                                        <span class="font-bold text-primary">{{ $tmpl['angle_label'] }}</span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied objection response to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy Response
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-secondary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                    <div class="p-2.5 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
                                        {{ $tmpl['body'] }}
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- TECHFUSION AUTOMATA: 4. 5-DAY PILOT SOW & SPRINT CUTOVER --}}
                <div class="space-y-3 pt-3 border-t border-base-200">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-check-badge" class="w-4 h-4 text-success" />
                            4. Paid Pilot Sprint SOW & Production Cutover (R15,000 / $850 to Core Build)
                        </h4>
                        <span class="text-xs text-base-content/60">5-Day Sprint Cutover with 100% Rollover Credit & 14-Day Warranty</span>
                    </div>

                    <div class="grid md:grid-cols-2 gap-3">
                        @foreach(['tfa_architecture_session', 'tfa_pilot_sow', 'tfa_sprint_handover', 'tfa_core_conversion'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border border-base-300 bg-base-100 flex flex-col justify-between gap-3 text-xs">
                                    <div class="space-y-1.5">
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-bold">{{ $tmpl['angle_label'] }}</span>
                                            <x-mary-badge :value="'+'.$tmpl['due_in_days'].'d delay'" class="badge-neutral text-white badge-xs" />
                                        </div>
                                        <div class="p-2 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed whitespace-pre-line text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
{{ $tmpl['body'] }}
                                        </div>
                                    </div>
                                    <div class="flex items-center justify-between pt-2 border-t border-base-200 text-[11px]">
                                        <span class="text-base-content/60">Target: {{ $tmpl['target_stage'] }}</span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-primary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>
            @else
                {{-- DUBSTRATA: 1. LINKEDIN CONNECTION NOTES --}}
                <div class="space-y-3">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-link" class="w-4 h-4 text-primary" />
                            1. LinkedIn Connection Notes (&lt; 300 Characters)
                        </h4>
                        <span class="text-xs text-base-content/60">Strictly character-capped, peer-to-peer open ended</span>
                    </div>

                    <div class="grid md:grid-cols-3 gap-3">
                        @foreach(['connection_angle_a', 'connection_angle_b', 'connection_angle_c'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border {{ $tmpl['is_recommended'] ? 'border-warning/80 bg-warning/5 ring-1 ring-warning/30' : 'border-base-300 bg-base-100' }} flex flex-col justify-between gap-3 text-xs">
                                    <div class="space-y-1.5">
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-bold">{{ $tmpl['angle_label'] }}</span>
                                            @if($tmpl['is_recommended'])
                                                <x-mary-badge value="RECOMMENDED" class="badge-warning text-neutral-900 badge-xs font-bold" />
                                            @endif
                                        </div>
                                        <div class="p-2 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
                                            {{ $tmpl['body'] }}
                                        </div>
                                    </div>
                                    <div class="flex items-center justify-between pt-2 border-t border-base-200 text-[11px]">
                                        <span class="font-mono {{ $tmpl['is_valid_length'] ? 'text-success' : 'text-error font-bold' }}">
                                            {{ $tmpl['char_count'] }} / 300 chars
                                        </span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-primary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- DUBSTRATA: 2. CONVERSATIONAL CADENCE / SCENARIOS --}}
                <div class="space-y-3 pt-3 border-t border-base-200">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-chat-bubble-left-right" class="w-4 h-4 text-info" />
                            2. Conversational Flow (Event-Driven Steps)
                        </h4>
                        <span class="text-xs text-base-content/60">Triggered by prospect behavior, not arbitrary calendars</span>
                    </div>

                    <div class="grid md:grid-cols-2 gap-3">
                        @foreach(['scenario_1', 'scenario_2', 'scenario_3', 'scenario_4', 'scenario_5', 'call_transition'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border border-base-300 bg-base-100 flex flex-col justify-between gap-3 text-xs">
                                    <div class="space-y-1.5">
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-bold">{{ $tmpl['angle_label'] }}</span>
                                            <x-mary-badge :value="'+'.$tmpl['due_in_days'].'d delay'" class="badge-neutral text-white badge-xs" />
                                        </div>
                                        <div class="p-2 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed whitespace-pre-line text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
{{ $tmpl['body'] }}
                                        </div>
                                    </div>
                                    <div class="flex items-center justify-between pt-2 border-t border-base-200 text-[11px]">
                                        <span class="text-base-content/60">Target: {{ $tmpl['target_stage'] }}</span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-primary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- DUBSTRATA: 3. INSTITUTIONAL OBJECTION HANDLING --}}
                <div class="space-y-3 pt-3 border-t border-base-200">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-shield-check" class="w-4 h-4 text-secondary" />
                            3. Institutional Objection Handling (Unflappable & Technical)
                        </h4>
                        <span class="text-xs text-base-content/60">Peer engineer rebuttal scripts</span>
                    </div>

                    <div class="space-y-2.5">
                        @foreach(['objection_inhouse', 'objection_wash_trading', 'objection_pricing', 'objection_equities', 'objection_lookahead'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border border-base-300 bg-base-100 space-y-2 text-xs">
                                    <div class="flex items-center justify-between gap-1">
                                        <span class="font-bold text-primary">{{ $tmpl['angle_label'] }}</span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied objection response to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy Response
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-secondary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                    <div class="p-2.5 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
                                        {{ $tmpl['body'] }}
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>

                {{-- DUBSTRATA: 4. POST-EVALUATION & CONTRACT CONVERSION (SALES MOTIONS V2 SEC 7) --}}
                <div class="space-y-3 pt-3 border-t border-base-200">
                    <div class="flex items-center justify-between">
                        <h4 class="font-bold text-sm uppercase tracking-wider text-base-content/80 flex items-center gap-1.5">
                            <x-mary-icon name="o-check-badge" class="w-4 h-4 text-success" />
                            4. Post-Evaluation & Contract Conversion (Sandbox SOW & Enterprise Contract)
                        </h4>
                        <span class="text-xs text-base-content/60">Closing the $15k-$35k Sandbox & $120k-$240k Annual Contract</span>
                    </div>

                    <div class="grid md:grid-cols-2 gap-3">
                        @foreach(['scenario_3_1', 'technical_sync_debrief', 'sandbox_sow', 'cro_clearance', 'production_contract', 'onboarding_production'] as $key)
                            @if(isset($pb['templates'][$key]))
                                @php
                                    $tmpl = $pb['templates'][$key];
                                @endphp
                                <div class="p-3 rounded-xl border border-base-300 bg-base-100 flex flex-col justify-between gap-3 text-xs">
                                    <div class="space-y-1.5">
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-bold">{{ $tmpl['angle_label'] }}</span>
                                            <x-mary-badge :value="'+'.$tmpl['due_in_days'].'d delay'" class="badge-neutral text-white badge-xs" />
                                        </div>
                                        <div class="p-2 rounded bg-base-200/60 font-mono text-[11px] leading-relaxed whitespace-pre-line text-base-content/90 select-all" id="tmpl-{{ $key }}-{{ $lead->id }}">
{{ $tmpl['body'] }}
                                        </div>
                                    </div>
                                    <div class="flex items-center justify-between pt-2 border-t border-base-200 text-[11px]">
                                        <span class="text-base-content/60">Target: {{ $tmpl['target_stage'] }}</span>
                                        <div class="flex items-center gap-1">
                                            <button type="button" 
                                                    onclick="navigator.clipboard.writeText(document.getElementById('tmpl-{{ $key }}-{{ $lead->id }}').innerText.trim()); alert('Copied to clipboard!')" 
                                                    class="btn btn-xs btn-outline">
                                                Copy
                                            </button>
                                            <x-mary-button label="+ Task" wire:click="createStageTask('{{ $key }}')" class="btn-xs btn-primary text-white" spinner="createStageTask" />
                                        </div>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <x-slot:actions>
            <x-mary-button label="Close Playbook" onclick="modalPlaybook{{ $lead->id }}.close()" class="btn" />
        </x-slot:actions>
    </x-mary-modal>
</div>
