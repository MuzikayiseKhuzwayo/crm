<div class="mx-auto max-w-5xl space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight">Alchemy Workspace Onboarding</h1>
            <p class="text-sm text-base-content/60">
                5 steps to calibrate your business context, ICP, Brand Kit, and multichannel reputation baseline.
            </p>
        </div>
        <span class="badge badge-primary badge-soft">Step {{ $step }} of 5</span>
    </div>

    {{-- 5-Step Progress Bar --}}
    <ul class="steps steps-horizontal w-full text-xs">
        <li class="step {{ $step >= 1 ? 'step-primary' : '' }} cursor-pointer" wire:click="goToStep(1)">Domain &amp; Brand</li>
        <li class="step {{ $step >= 2 ? 'step-primary' : '' }} cursor-pointer" wire:click="goToStep(2)">Ideal Customer (ICP)</li>
        <li class="step {{ $step >= 3 ? 'step-primary' : '' }} cursor-pointer" wire:click="goToStep(3)">Social Channels</li>
        <li class="step {{ $step >= 4 ? 'step-primary' : '' }} cursor-pointer" wire:click="goToStep(4)">Intel &amp; Opportunities</li>
        <li class="step {{ $step >= 5 ? 'step-primary' : '' }} cursor-pointer" wire:click="goToStep(5)">App Walkthrough</li>
    </ul>

    {{-- STEP 1: DOMAIN & BRAND KIT --}}
    @if ($step === 1)
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm space-y-5">
            <div class="rounded-xl border border-primary/20 bg-primary/5 p-4 text-sm">
                <strong class="text-primary">Why this matters:</strong>
                Crawling your domain lets Alchemy extract your positioning, audit your email DNS health (SPF/DKIM/DMARC), and auto-style your generated PDFs and outreach assets with your Brand Kit.
            </div>

            <form wire:submit="saveDomainStep" class="space-y-4">
                <x-mary-input
                    label="Your Business Domain"
                    wire:model="domain"
                    placeholder="techfusion-alchemy.xyz"
                    icon="o-globe-alt"
                    hint="Enter your root domain (e.g. yourcompany.com). We crawl public pages only."
                    required
                />

                <div>
                    <label class="label text-sm font-medium">Document Theme Preset (Fallback / Base Style)</label>
                    <div class="grid gap-3 sm:grid-cols-3 mt-1">
                        @foreach ($presets as $key => $preset)
                            <label class="cursor-pointer rounded-xl border p-3 flex items-center gap-3 {{ $themePreset === $key ? 'border-primary bg-primary/5' : 'border-base-content/10' }}">
                                <input type="radio" wire:model="themePreset" value="{{ $key }}" class="radio radio-primary radio-sm" />
                                <div class="flex-1 min-w-0">
                                    <div class="text-sm font-semibold truncate">{{ $preset['label'] }}</div>
                                    <div class="mt-1 flex items-center gap-1.5">
                                        <span class="inline-block h-3.5 w-3.5 rounded-full border border-base-content/20" style="background: {{ $preset['primary_color'] }}"></span>
                                        <span class="inline-block h-3.5 w-3.5 rounded-full border border-base-content/20" style="background: {{ $preset['accent_color'] }}"></span>
                                    </div>
                                </div>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="flex justify-end pt-2">
                    <x-mary-button label="Analyze Domain & Continue" type="submit" icon-right="o-arrow-right" class="btn-primary" spinner="saveDomainStep" />
                </div>
            </form>
        </div>
    @endif

    {{-- STEP 2: ICP UPLOAD OR TEXT --}}
    @if ($step === 2)
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm space-y-5">
            <div class="rounded-xl border border-primary/20 bg-primary/5 p-4 text-sm">
                <strong class="text-primary">Why this matters:</strong>
                A sharp ICP lets Alchemy AI score inbound replies, tailor cold outreach copy, and surface high-intent posts &amp; prospects worth approaching instead of generic spam.
            </div>

            <form wire:submit="saveIcpStep" class="space-y-4">
                <div>
                    <label for="icp-text" class="label text-sm font-medium">Describe Your Ideal Customer (ICP)</label>
                    <textarea
                        id="icp-text"
                        wire:model="icpText"
                        rows="5"
                        class="textarea textarea-bordered w-full text-sm"
                        placeholder="Who do you sell to? Include job titles, company size, industries, biggest pain points, and buying triggers..."
                    ></textarea>
                    @error('icpText') <p class="mt-1 text-xs text-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="icp-files" class="label text-sm font-medium">Or Upload ICP / Offer Documents (PDF, DOCX, TXT, MD, CSV)</label>
                    <input
                        id="icp-files"
                        type="file"
                        wire:model="icpFiles"
                        multiple
                        accept=".pdf,.docx,.txt,.md,.csv,.json"
                        class="file-input file-input-bordered w-full"
                    />
                    @error('icpFiles.*') <p class="mt-1 text-xs text-error">{{ $message }}</p> @enderror
                </div>

                <div class="flex items-center justify-between pt-2">
                    <x-mary-button label="Back" icon="o-arrow-left" class="btn-ghost" wire:click="goToStep(1)" />
                    <x-mary-button label="Process ICP & Continue" type="submit" icon-right="o-arrow-right" class="btn-primary" spinner="saveIcpStep" />
                </div>
            </form>
        </div>
    @endif

    {{-- STEP 3: SOCIAL CHANNELS --}}
    @if ($step === 3)
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm space-y-5">
            <div class="rounded-xl border border-primary/20 bg-primary/5 p-4 text-sm">
                <strong class="text-primary">Why this matters:</strong>
                Declaring your active social channels lets Alchemy establish your safe 3-stage warmup baseline, audit how you show up to prospects, and target opportunity discovery where your buyers hang out.
            </div>

            <form wire:submit="saveChannelsStep" class="space-y-4">
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ($availableChannels as $key => $meta)
                        <div class="rounded-xl border p-4 space-y-2 {{ !empty($channels[$key]['enabled']) ? 'border-primary bg-primary/5' : 'border-base-content/10' }}">
                            <label class="flex items-center gap-2.5 cursor-pointer font-semibold text-sm">
                                <input type="checkbox" wire:model.live="channels.{{ $key }}.enabled" class="checkbox checkbox-primary checkbox-sm" />
                                <span>{{ $meta['label'] }}</span>
                            </label>
                            @if (!empty($channels[$key]['enabled']))
                                <input
                                    type="text"
                                    wire:model="channels.{{ $key }}.handle"
                                    placeholder="{{ $meta['placeholder'] }}"
                                    class="input input-bordered input-sm w-full"
                                />
                            @endif
                        </div>
                    @endforeach
                </div>
                @error('channels') <p class="text-xs text-error">{{ $message }}</p> @enderror

                <div class="flex items-center justify-between pt-2">
                    <x-mary-button label="Back" icon="o-arrow-left" class="btn-ghost" wire:click="goToStep(2)" />
                    <x-mary-button label="Save Channels & Reveal Intelligence" type="submit" icon-right="o-arrow-right" class="btn-primary" spinner="saveChannelsStep" />
                </div>
            </form>
        </div>
    @endif

    {{-- STEP 4: CONTEXT, REPUTATION, OPPORTUNITIES PREVIEW & NON-BLOCKING TRUSTPILOT CTA --}}
    @if ($step === 4)
        <div class="space-y-5">
            <div class="grid gap-4 md:grid-cols-2">
                {{-- Business & Brand Kit Card --}}
                <div class="rounded-2xl border border-base-content/10 bg-base-100 p-5 space-y-3">
                    <div class="flex items-center justify-between">
                        <h2 class="text-base font-semibold">Extracted Business &amp; Brand Kit</h2>
                        <span class="badge badge-outline badge-sm">{{ $profile->domain ?: 'No domain' }}</span>
                    </div>
                    <p class="text-sm font-medium">{{ $profile->company_name ?: $brandKit['brand_name'] }}</p>
                    <p class="text-sm text-base-content/70">{{ $profile->business_summary ?: 'Business context ready.' }}</p>
                    <div class="flex items-center gap-2 pt-1 text-xs text-base-content/60">
                        <span>PDF Theme:</span>
                        <span class="inline-block h-4 w-4 rounded-full border border-base-content/20" style="background: {{ $brandKit['primary_color'] }}" title="Primary {{ $brandKit['primary_color'] }}"></span>
                        <span class="inline-block h-4 w-4 rounded-full border border-base-content/20" style="background: {{ $brandKit['accent_color'] }}" title="Accent {{ $brandKit['accent_color'] }}"></span>
                        <span class="font-mono">{{ $brandKit['primary_color'] }} / {{ $brandKit['accent_color'] }}</span>
                    </div>
                </div>

                {{-- Structured ICP Card --}}
                <div class="rounded-2xl border border-base-content/10 bg-base-100 p-5 space-y-3">
                    <h2 class="text-base font-semibold">Structured ICP Intelligence</h2>
                    <p class="text-sm text-base-content/70">{{ $profile->icp_structured_json['summary'] ?? 'ICP profile captured.' }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach (($profile->icp_structured_json['target_titles'] ?? []) as $title)
                            <span class="badge badge-primary badge-soft badge-sm">{{ $title }}</span>
                        @endforeach
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach (($profile->icp_structured_json['search_keywords'] ?? []) as $kw)
                            <span class="badge badge-outline badge-xs">{{ $kw }}</span>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- Reputation Baseline --}}
            <div class="rounded-2xl border border-base-content/10 bg-base-100 p-5 space-y-3">
                <h2 class="text-base font-semibold">Reputation &amp; Presence Baseline</h2>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach (($profile->reputation_preview_json ?? []) as $rep)
                        <div class="rounded-xl border border-base-content/10 bg-base-200/40 p-3 text-xs space-y-1">
                            <div class="font-semibold text-sm">{{ $rep['label'] ?? ucfirst($rep['platform'] ?? 'Channel') }}</div>
                            <div class="text-base-content/70 truncate">{{ $rep['handle'] ?? '' }}</div>
                            <div class="text-primary font-medium">{{ $rep['warmup_stage'] ?? 'Stage 1 Warmup' }}</div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Live Discovered Opportunities (Powered by Treg + Reddit + Cloudflare AI) --}}
            <div class="rounded-2xl border border-base-content/10 bg-base-100 p-5 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-semibold">Live Discovered Opportunities</h2>
                        <p class="text-xs text-base-content/60">Real public posts &amp; high-intent prospects matched to your ICP right now.</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="badge badge-success badge-soft badge-sm">{{ $liveOpportunities->count() }} Live Found</span>
                        <x-mary-button
                            label="Refresh Live"
                            icon="o-arrow-path"
                            class="btn-ghost btn-xs"
                            wire:click="refreshLiveOpportunities"
                            spinner="refreshLiveOpportunities"
                        />
                        <a href="{{ route('laravel-crm.opportunities.index') }}" class="btn btn-outline btn-xs">
                            Open Opportunities Radar →
                        </a>
                    </div>
                </div>

                @if ($liveOpportunities->isEmpty())
                    <div class="rounded-xl border border-dashed border-base-content/20 p-4 text-sm text-base-content/70 flex flex-wrap items-center justify-between gap-3">
                        <span>No live opportunities fetched yet — click Refresh Live to scan LinkedIn &amp; Reddit for your ICP keywords.</span>
                        <x-mary-button label="Scan Now" class="btn-primary btn-xs" wire:click="refreshLiveOpportunities" spinner="refreshLiveOpportunities" />
                    </div>
                @else
                    <div class="grid gap-3 md:grid-cols-2">
                        @foreach ($liveOpportunities->take(4) as $opp)
                            <div class="rounded-xl border border-base-content/10 p-4 text-sm space-y-2 flex flex-col justify-between">
                                <div class="space-y-1.5">
                                    <div class="flex items-center justify-between gap-2 text-xs">
                                        <span class="font-mono uppercase text-primary">{{ $opp->platform }} · {{ $opp->type === 'high_intent_dm' ? 'High-Intent DM' : 'Comment Post' }}</span>
                                        <span class="badge badge-success badge-soft badge-xs font-mono">Intent {{ $opp->intent_score }}/100</span>
                                    </div>
                                    <div class="font-semibold line-clamp-1">{{ $opp->author_name ?: 'Prospect' }} — {{ \Illuminate\Support\Str::limit($opp->title, 70) }}</div>
                                    <p class="text-xs text-base-content/70 line-clamp-3">{{ $opp->snippet }}</p>
                                    @if ($opp->ai_draft)
                                        <div class="rounded-lg bg-primary/5 border border-primary/15 px-2.5 py-2 text-xs text-base-content/85 line-clamp-2">
                                            <strong class="text-primary">Suggested draft:</strong> {{ $opp->ai_draft }}
                                        </div>
                                    @endif
                                </div>
                                <div class="flex items-center justify-between pt-2 border-t border-base-content/10 text-xs">
                                    <a href="{{ $opp->source_url }}" target="_blank" rel="noopener noreferrer" class="link link-primary">View Original ↗</a>
                                    <a href="{{ route('laravel-crm.opportunities.index') }}" class="font-medium text-base-content/70 hover:text-primary">Engage in Radar →</a>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- Non-Blocking, ToS-Neutral Trustpilot Review Prompt --}}
            <div class="rounded-2xl border border-base-content/15 bg-base-100 p-5 flex flex-wrap items-center justify-between gap-4">
                <div class="space-y-1 max-w-2xl">
                    <h3 class="text-base font-semibold">Enjoying Alchemy so far?</h3>
                    <p class="text-sm text-base-content/70">
                        Share an honest review on Trustpilot to help other operators discover Alchemy — completely optional, takes 30 seconds.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <a
                        href="{{ $trustpilotUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="btn btn-outline btn-sm"
                    >
                        Leave a Review on Trustpilot
                    </a>
                    <x-mary-button
                        label="Continue to Interactive Walkthrough"
                        icon-right="o-arrow-right"
                        class="btn-primary btn-sm"
                        wire:click="goToStep(5)"
                    />
                </div>
            </div>
        </div>
    @endif

    {{-- STEP 5: INTERACTIVE APP WALKTHROUGH WITH LIVE SIDEBAR SPOTLIGHT --}}
    @if ($step === 5)
        @php($currentStop = $walkthroughStops[$walkthroughStop] ?? $walkthroughStops[0])
        <div
            wire:key="walkthrough-stop-{{ $walkthroughStop }}"
            x-data="{
                target: {{ \Illuminate\Support\Js::from($currentStop['target']) }},
                highlight() {
                    document.querySelectorAll('.alchemy-walkthrough-spotlight').forEach(el => el.classList.remove('alchemy-walkthrough-spotlight'));
                    const el = document.querySelector(`[data-walkthrough-id='${this.target}']`);
                    if (el) {
                        el.classList.add('alchemy-walkthrough-spotlight');
                        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                },
                destroy() {
                    document.querySelectorAll('.alchemy-walkthrough-spotlight').forEach(el => el.classList.remove('alchemy-walkthrough-spotlight'));
                }
            }"
            x-init="highlight()"
            class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm space-y-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-lg font-bold">Interactive App Walkthrough</h2>
                    <p class="text-xs text-base-content/60">Watch the highlighted section in your left sidebar as we walk through each workspace pillar.</p>
                </div>
                <span class="badge badge-primary badge-soft badge-sm">Stop {{ $walkthroughStop + 1 }} of {{ count($walkthroughStops) }}</span>
            </div>

            <div class="grid gap-4 md:grid-cols-3">
                <div class="space-y-2">
                    @foreach ($walkthroughStops as $idx => $stop)
                        <button
                            type="button"
                            wire:click="setWalkthroughStop({{ $idx }})"
                            class="w-full text-left rounded-xl border p-3 text-sm transition {{ $walkthroughStop === $idx ? 'border-primary bg-primary/10 font-semibold text-primary' : 'border-base-content/10 hover:bg-base-200/60' }}"
                        >
                            {{ $stop['title'] }}
                        </button>
                    @endforeach
                </div>

                <div class="md:col-span-2 rounded-2xl border border-base-content/10 bg-base-200/40 p-6 flex flex-col justify-between space-y-4">
                    <div class="space-y-2">
                        <div class="text-xs font-mono uppercase tracking-wider text-primary">Workspace Guide</div>
                        <h3 class="text-xl font-bold">{{ $currentStop['title'] }}</h3>
                        <p class="text-sm text-base-content/80 leading-relaxed">{{ $currentStop['desc'] }}</p>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-3 pt-4 border-t border-base-content/10">
                        <a href="{{ $currentStop['route'] }}" class="btn btn-outline btn-sm">
                            {{ $currentStop['cta'] }}
                        </a>
                        <div class="flex items-center gap-2">
                            @if ($walkthroughStop > 0)
                                <x-mary-button label="Previous" class="btn-ghost btn-sm" wire:click="setWalkthroughStop({{ $walkthroughStop - 1 }})" />
                            @endif
                            @if ($walkthroughStop < count($walkthroughStops) - 1)
                                <x-mary-button label="Next Stop" class="btn-primary btn-sm" wire:click="setWalkthroughStop({{ $walkthroughStop + 1 }})" />
                            @else
                                <x-mary-button label="Finish & Open Dashboard" icon-right="o-check" class="btn-primary btn-sm" wire:click="finishOnboarding" />
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
