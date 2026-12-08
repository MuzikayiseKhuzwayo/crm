<div class="crm-content">
    <x-mary-header title="Bulk Draft from Conversations" subtitle="Turn real prospect questions and objections into brand-locked posts" progress-indicator>
        <x-slot:actions>
            <x-mary-button label="Brand Voices" link="{{ route('laravel-crm.outreach-posts.brand-voices') }}" icon="o-adjustments-horizontal" class="btn-outline" responsive />
            <x-mary-button label="Back to Queue" link="{{ route('laravel-crm.outreach-posts.index') }}" icon="o-arrow-left" class="btn-outline" responsive />
        </x-slot:actions>
    </x-mary-header>

    <div class="grid lg:grid-cols-3 gap-6">
        <div class="space-y-5">
            <x-mary-card title="1. Context & Voice Source" class="border border-base-300">
                <div class="space-y-4">
                    <x-mary-select
                        label="Brand Voice Persona"
                        wire:model.live="brand_persona"
                        :options="$brands"
                    />

                    <div class="rounded-lg border border-base-300 bg-base-200/50 p-3 text-xs space-y-1.5">
                        <div class="flex items-center justify-between">
                            <span class="font-semibold">{{ $activeProfile['display_name'] }} Voice Profile</span>
                            <span class="badge badge-xs {{ $activeProfile['is_customized'] ? 'badge-primary text-white' : 'badge-ghost' }}">
                                {{ $activeProfile['is_customized'] ? 'Customised' : 'Pre-seeded' }}
                            </span>
                        </div>
                        <div class="grid grid-cols-3 gap-2 pt-1 tabular-nums">
                            <div>
                                <div class="text-base-content/60">Triaged Replies</div>
                                <div class="font-semibold text-sm">{{ $signalCounts['reply_drafts'] }}</div>
                            </div>
                            <div>
                                <div class="text-base-content/60">Inbound DMs</div>
                                <div class="font-semibold text-sm">{{ $signalCounts['inbound_messages'] }}</div>
                            </div>
                            <div>
                                <div class="text-base-content/60">Voice Anchors</div>
                                <div class="font-semibold text-sm">{{ $signalCounts['voice_samples'] }}</div>
                            </div>
                        </div>
                        <div class="text-base-content/60 pt-1">
                            {{ count($activeProfile['gold_examples'] ?? []) }} gold examples · {{ count($activeProfile['ip_shield_terms'] ?? []) }} IP-shield guards active
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <x-mary-input
                            label="Posts to Draft"
                            type="number"
                            min="1"
                            max="10"
                            wire:model="count"
                        />
                        <x-mary-select
                            label="Lookback Window"
                            wire:model.live="days"
                            :options="[
                                ['id' => 7, 'name' => 'Last 7 days'],
                                ['id' => 14, 'name' => 'Last 14 days'],
                                ['id' => 30, 'name' => 'Last 30 days'],
                                ['id' => 90, 'name' => 'Last 90 days'],
                            ]"
                        />
                    </div>

                    <div>
                        <label class="label"><span class="label-text font-medium">Target Platforms</span></label>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach($availablePlatforms as $p)
                                <label class="flex items-center gap-2 p-2 rounded border border-base-300 cursor-pointer">
                                    <input type="checkbox" wire:model.live="platforms" value="{{ $p['id'] }}" class="checkbox checkbox-sm checkbox-primary" />
                                    <span class="text-sm">{{ $p['name'] }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('platforms')
                            <div class="text-error text-xs mt-1">{{ $message }}</div>
                        @enderror
                    </div>

                    <div>
                        <label class="label"><span class="label-text font-medium">Conversation Intents to Mine</span></label>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach($availableIntents as $intent)
                                <label class="flex items-center gap-2 p-2 rounded border border-base-300 cursor-pointer">
                                    <input type="checkbox" wire:model.live="intents" value="{{ $intent['id'] }}" class="checkbox checkbox-sm checkbox-primary" />
                                    <span class="text-sm">{{ $intent['name'] }}</span>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <x-mary-textarea
                        label="Optional Focus / Campaign Angle"
                        wire:model="topic_hint"
                        rows="3"
                        placeholder="e.g. Address objections about noisy Polymarket volume, or highlight our 5-Day Pilot Sprint DLQ architecture..."
                    />

                    <x-mary-button
                        label="Generate Brand-Locked Drafts"
                        icon="o-sparkles"
                        wire:click="generate"
                        class="btn-primary text-white w-full"
                        spinner="generate"
                    />
                </div>
            </x-mary-card>
        </div>

        <div class="lg:col-span-2 space-y-5">
            @if(count($generated_drafts) === 0)
                <x-mary-card class="border border-base-300">
                    <div class="py-10 text-center space-y-2">
                        <div class="font-semibold text-base">No drafts generated yet</div>
                        <p class="text-sm text-base-content/70 max-w-lg mx-auto">
                            Choose a brand voice persona, select target platforms, and click <strong>Generate Brand-Locked Drafts</strong>.
                            All prospect names, emails, and URLs are anonymised before drafting, and every draft is checked against the brand's IP-shield and anti-slop rules.
                        </p>
                    </div>
                </x-mary-card>
            @else
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-base-300 bg-base-100 px-4 py-3 text-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="badge {{ $last_source === 'live' ? 'badge-success text-white' : 'badge-warning text-white' }}">
                            {{ $last_source === 'live' ? 'Live AI: '.$last_provider.' ('.$last_model.')' : 'Deterministic Brand Fallback' }}
                        </span>
                        <span class="text-base-content/70 tabular-nums">
                            {{ count($generated_drafts) }} drafts · {{ $last_signals_used }} conversation signals · {{ $last_voice_samples_used }} approved reply anchors
                        </span>
                    </div>
                </div>

                @foreach($generated_drafts as $index => $draft)
                    @php
                        $lint = $draft['lint'] ?? ['passed' => true, 'violations' => [], 'warnings' => []];
                        $platformBadge = match ($draft['platform'] ?? 'linkedin') {
                            'skool' => 'badge-secondary text-white',
                            'x' => 'badge-neutral text-white',
                            'instagram' => 'badge-accent text-white',
                            'facebook' => 'badge-info text-white',
                            default => 'badge-primary text-white',
                        };
                    @endphp
                    <x-mary-card class="border border-base-300" wire:key="bulk-draft-{{ $draft['uid'] ?? $index }}">
                        <div class="space-y-4">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <label class="flex items-start gap-3 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        wire:model="generated_drafts.{{ $index }}.selected"
                                        class="checkbox checkbox-sm checkbox-primary mt-1"
                                    />
                                    <div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="badge badge-sm {{ $platformBadge }} uppercase">{{ $draft['platform'] }}</span>
                                            <span class="font-semibold text-sm">{{ $draft['angle'] }}</span>
                                            @if($lint['passed'])
                                                <span class="badge badge-xs badge-success text-white">Voice &amp; IP Clean</span>
                                            @else
                                                <span class="badge badge-xs badge-error text-white">Needs Review ({{ count($lint['violations']) }})</span>
                                            @endif
                                        </div>
                                        @if(! empty($draft['source_signal']))
                                            <div class="text-xs text-base-content/60 mt-1">
                                                Signal: {{ $draft['source_signal'] }}
                                            </div>
                                        @endif
                                    </div>
                                </label>

                                <div class="flex items-center gap-1.5">
                                    <x-mary-button
                                        label="Re-check Voice"
                                        wire:click="relintDraft({{ $index }})"
                                        class="btn-xs btn-outline"
                                    />
                                    <x-mary-button
                                        label="Save as Gold Example"
                                        wire:click="saveDraftAsGoldExample({{ $index }})"
                                        class="btn-xs btn-outline"
                                    />
                                    <x-mary-button
                                        icon="o-trash"
                                        aria-label="Remove draft {{ $index + 1 }}"
                                        wire:click="removeDraft({{ $index }})"
                                        class="btn-xs btn-ghost text-error"
                                    />
                                </div>
                            </div>

                            @if(count($lint['violations']) > 0 || count($lint['warnings']) > 0)
                                <div class="rounded-lg border border-warning/40 bg-warning/10 p-3 text-xs space-y-1">
                                    @foreach($lint['violations'] as $violation)
                                        <div class="text-error font-medium">Blocked: {{ $violation }}</div>
                                    @endforeach
                                    @foreach($lint['warnings'] as $warning)
                                        <div class="text-warning-content">Note: {{ $warning }}</div>
                                    @endforeach
                                </div>
                            @endif

                            @if(($draft['platform'] ?? '') === 'skool')
                                <x-mary-input
                                    label="Skool Post Title"
                                    wire:model="generated_drafts.{{ $index }}.title"
                                />
                            @endif

                            <x-mary-textarea
                                label="{{ ($draft['platform'] ?? '') === 'x' ? 'Root Tweet (no external URLs for Techfusion)' : 'Post Copy' }}"
                                wire:model="generated_drafts.{{ $index }}.body"
                                rows="6"
                            />

                            @if(($draft['platform'] ?? '') === 'x' && is_array($draft['thread_items'] ?? null) && count($draft['thread_items']) > 0)
                                <div class="space-y-3 border-l-2 border-base-300 pl-4">
                                    @foreach($draft['thread_items'] as $tIndex => $replyText)
                                        <x-mary-textarea
                                            label="Thread Reply #{{ $tIndex + 2 }}"
                                            wire:model="generated_drafts.{{ $index }}.thread_items.{{ $tIndex }}"
                                            rows="3"
                                        />
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </x-mary-card>
                @endforeach

                <x-mary-card title="2. Save Selected Drafts to Queue" class="border border-base-300">
                    <div class="grid sm:grid-cols-2 gap-4">
                        <x-mary-input
                            label="Account Key"
                            wire:model="account_key"
                            placeholder="default"
                            hint="Matches browser worker account_key"
                        />
                        <x-mary-select
                            label="Initial Queue Status"
                            wire:model.live="save_status"
                            :options="[
                                ['id' => 'draft', 'name' => 'Draft (Review before publishing)'],
                                ['id' => 'scheduled', 'name' => 'Scheduled (Staggered auto-queue)'],
                            ]"
                        />

                        @if($save_status === 'scheduled')
                            <x-mary-input
                                label="First Post Scheduled At"
                                type="datetime-local"
                                wire:model="start_at"
                            />
                            <x-mary-input
                                label="Spacing Between Posts (Hours)"
                                type="number"
                                min="1"
                                max="168"
                                wire:model="spacing_hours"
                            />
                        @endif

                        @if(in_array('skool', $platforms, true) || in_array('facebook', $platforms, true))
                            <div class="sm:col-span-2">
                                <x-mary-input
                                    label="Target URL (Skool Community or Facebook Page)"
                                    wire:model="target_url"
                                    placeholder="https://www.skool.com/your-community"
                                />
                            </div>
                        @endif
                    </div>

                    <div class="mt-4 flex justify-end">
                        <x-mary-button
                            label="Save Selected to Queue"
                            icon="o-check-circle"
                            wire:click="saveSelected"
                            class="btn-primary text-white"
                            spinner="saveSelected"
                        />
                    </div>
                </x-mary-card>
            @endif
        </div>
    </div>
</div>
