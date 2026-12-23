<div class="crm-content">
    <x-mary-header title="{{ ucfirst(__('laravel-crm::lang.create')) }} {{ __('laravel-crm::lang.linkedin_campaign') }}" subtitle="4-step guided campaign setup with live Sales Asset preview">
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back')) }}" link="{{ route('laravel-crm.linkedin-campaigns.index') }}" />
        </x-slot:actions>
    </x-mary-header>

    @php
        $wizardSteps = [
            1 => ['label' => 'Channel & Basics', 'desc' => 'Name, platform, account'],
            2 => ['label' => 'Blueprint & Preview', 'desc' => 'Brand theme & live asset'],
            3 => ['label' => 'Sequence & Messaging', 'desc' => 'Starter steps & copy'],
            4 => ['label' => 'Safety & Schedule', 'desc' => 'Limits, hours & launch'],
        ];
    @endphp

    {{-- 4-Step Progress Indicator --}}
    <nav aria-label="Campaign setup progress" class="mb-5">
        <ol class="grid grid-cols-2 lg:grid-cols-4 gap-3">
            @foreach($wizardSteps as $num => $meta)
                @php
                    $isActive = $step === $num;
                    $isCompleted = $step > $num;
                @endphp
                <li>
                    <button
                        type="button"
                        wire:click="goToStep({{ $num }})"
                        class="w-full text-left rounded-xl border p-3 transition-colors {{ $isActive ? 'border-primary bg-primary/5' : ($isCompleted ? 'border-success/50 bg-success/5' : 'border-base-300 bg-base-100 hover:border-base-content/30') }}"
                    >
                        <div class="flex items-center gap-2.5">
                            <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold tabular-nums {{ $isActive ? 'bg-primary text-primary-content' : ($isCompleted ? 'bg-success text-success-content' : 'bg-base-200 text-base-content/70') }}">
                                {{ $isCompleted ? '✓' : $num }}
                            </span>
                            <div class="min-w-0">
                                <div class="text-sm font-semibold truncate {{ $isActive ? 'text-primary' : 'text-base-content' }}">
                                    {{ $meta['label'] }}
                                </div>
                                <div class="text-xs text-base-content/60 truncate">{{ $meta['desc'] }}</div>
                            </div>
                        </div>
                    </button>
                </li>
            @endforeach
        </ol>
    </nav>

    <x-mary-form wire:submit="save" novalidate>
        {{-- Step 1: Channel & Basics --}}
        @if($step === 1)
            <x-mary-card shadow title="Step 1 — Channel & Basics" subtitle="Choose your outreach channel, browser profile / account key, and initial launch status.">
                <div class="grid gap-5">
                    <div class="grid md:grid-cols-2 gap-4">
                        <x-mary-input
                            wire:model="name"
                            label="{{ ucfirst(__('laravel-crm::lang.name')) }}"
                            placeholder="e.g. Skool Community Owners Q2"
                            required
                        />
                        <x-mary-select
                            wire:model="status"
                            label="Initial Status"
                            :options="[
                                ['id' => \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_DRAFT, 'name' => 'Draft (recommended until leads are enrolled)'],
                                ['id' => \VentureDrake\LaravelCrm\Models\LinkedinCampaign::STATUS_ACTIVE, 'name' => 'Active immediately'],
                            ]"
                        />
                    </div>

                    <div class="grid md:grid-cols-3 gap-4">
                        <x-mary-select
                            wire:model.live="platform"
                            :options="$platformOptions"
                            label="Platform"
                        />
                        <x-mary-input
                            wire:model="account_key"
                            label="Account Key"
                            placeholder="e.g. default, muzi-personal, brand-main"
                            hint="Browser profile / brand account identifier"
                            required
                        />
                        <x-mary-select
                            wire:model="brand_persona"
                            :options="$brandPersonaOptions"
                            label="AI Brand Persona (Optional)"
                            hint="Used by the AI comment drafter"
                        />
                    </div>

                    @if($platform === \VentureDrake\LaravelCrm\Models\LinkedinCampaign::PLATFORM_EMAIL)
                        <div class="grid md:grid-cols-2 gap-4 items-end rounded-xl border border-base-300 bg-base-200/30 p-4">
                            <x-mary-select
                                wire:model="email_account_id"
                                :options="$emailAccounts ?? []"
                                option-label="name"
                                option-value="id"
                                label="Email Sending Account"
                                placeholder="Default active email account"
                                :disabled="$rotation_enabled ?? false"
                            />
                            <div class="pb-1">
                                <x-mary-toggle
                                    wire:model.live="rotation_enabled"
                                    label="Enable Inbox Rotation"
                                    hint="Rotates across active warmed email accounts respecting daily caps"
                                />
                            </div>
                        </div>
                    @endif

                    <div class="grid md:grid-cols-2 gap-4">
                        <x-mary-input
                            wire:model="community_url"
                            label="{{ $platform === \VentureDrake\LaravelCrm\Models\LinkedinCampaign::PLATFORM_SKOOL ? 'Skool Community URL' : 'Community / Feed URL (Optional)' }}"
                            placeholder="https://www.skool.com/community-slug"
                            hint="{{ $platform === \VentureDrake\LaravelCrm\Models\LinkedinCampaign::PLATFORM_SKOOL ? 'Target Skool community for member engagement & DMs' : 'Optional for community engagement tasks' }}"
                        />
                    </div>
                </div>
            </x-mary-card>
        @endif

        {{-- Step 2: Sales Asset Blueprint, Brand Theme & Live Preview --}}
        @if($step === 2)
            <div class="grid xl:grid-cols-12 gap-5 items-start">
                <div class="xl:col-span-6 space-y-5">
                    <x-mary-card shadow title="Step 2 — Sales Asset Blueprint & Brand Theme" subtitle="Select a blueprint and theme preset. Leave Brand Kit overrides blank to inherit your Workspace Brand Kit.">
                        <div class="grid gap-4">
                            <div class="grid sm:grid-cols-2 gap-4">
                                <x-mary-select
                                    wire:model.live="asset_blueprint_key"
                                    :options="$assetBlueprintOptions"
                                    label="Sales Asset Blueprint"
                                    hint="Controls vertical KPIs, active phases & starter sequence"
                                />
                                <x-mary-select
                                    wire:model.live="brand_kit_theme_preset"
                                    :options="$themePresetOptions"
                                    label="Visual Theme Preset"
                                    hint="Obsidian, Paper, Clean SaaS, or Midnight"
                                />
                            </div>

                            <div class="grid sm:grid-cols-2 gap-4 items-end">
                                <div class="flex items-end gap-2">
                                    <div class="flex-1">
                                        <x-mary-input
                                            wire:model.live.debounce.300ms="brand_kit_accent_color"
                                            label="Accent Color (Hex)"
                                            placeholder="#b45309"
                                            hint="Auto-clamped to >= 4.5:1 WCAG contrast"
                                        />
                                    </div>
                                    <input
                                        type="color"
                                        aria-label="Campaign accent color swatch"
                                        value="{{ preg_match('/^#[0-9a-fA-F]{6}$/', (string) $brand_kit_accent_color) ? $brand_kit_accent_color : '#b45309' }}"
                                        wire:model.live="brand_kit_accent_color"
                                        class="mb-6 h-10 w-10 shrink-0 cursor-pointer rounded border border-base-300 bg-transparent p-0.5"
                                    />
                                </div>
                                <x-mary-input
                                    wire:model.live.debounce.300ms="reply_booking_url"
                                    type="url"
                                    label="Booking / Calendar URL"
                                    placeholder="https://cal.com/your-handle/15min"
                                    hint="Used on the asset page CTA & popup modal"
                                />
                            </div>

                            <div class="grid sm:grid-cols-2 gap-4">
                                <x-mary-input
                                    wire:model.live.debounce.300ms="brand_kit_brand_name"
                                    label="Brand Name Override"
                                    placeholder="Inherits Workspace Brand Kit"
                                />
                                <x-mary-input
                                    wire:model.live.debounce.300ms="brand_kit_brand_subtitle"
                                    label="Brand Subtitle Override"
                                    placeholder="e.g. Community Retention Advisory"
                                />
                            </div>

                            <div class="grid sm:grid-cols-3 gap-4">
                                <x-mary-input
                                    wire:model.live.debounce.300ms="brand_kit_brand_email"
                                    type="email"
                                    label="Contact Email"
                                    placeholder="hello@yourdomain.com"
                                />
                                <x-mary-input
                                    wire:model.live.debounce.300ms="brand_kit_brand_footer_left"
                                    label="Footer Left Text"
                                    placeholder="yourdomain.com · Briefing"
                                />
                                <x-mary-input
                                    wire:model.live.debounce.300ms="brand_kit_logo_url"
                                    type="url"
                                    label="Logo URL"
                                    placeholder="https://yourdomain.com/logo.png"
                                />
                            </div>

                            <div class="rounded-xl border border-base-300 bg-base-200/30 p-4 space-y-3">
                                <div>
                                    <h4 class="text-sm font-semibold text-base-content">Popup Modal Overrides (Optional)</h4>
                                    <p class="text-xs text-base-content/70">Leave blank to use your chosen Blueprint's built-in high-converting modal copy.</p>
                                </div>
                                <div class="grid sm:grid-cols-3 gap-3">
                                    <x-mary-input
                                        wire:model.live.debounce.300ms="asset_modal_eyebrow"
                                        label="Modal Eyebrow"
                                        placeholder="Wait — before you..."
                                        class="sm:col-span-2"
                                    />
                                    <x-mary-input
                                        wire:model.live.debounce.300ms="asset_modal_delay_seconds"
                                        type="number"
                                        min="1"
                                        max="120"
                                        label="Delay (sec)"
                                        placeholder="10"
                                    />
                                </div>
                                <x-mary-input
                                    wire:model.live.debounce.300ms="asset_modal_hook"
                                    label="Modal Hook Headline"
                                    placeholder="Don't pour more leads into a leaky funnel..."
                                />
                                <x-mary-textarea
                                    wire:model.live.debounce.300ms="asset_modal_body"
                                    label="Modal Body Copy"
                                    rows="2"
                                    placeholder="Short explanation of the leak and what they get in 15 minutes..."
                                />
                                <div class="grid sm:grid-cols-2 gap-3">
                                    <x-mary-input
                                        wire:model.live.debounce.300ms="asset_modal_cta"
                                        label="Modal CTA Label"
                                        placeholder="Book 15-Min Walkthrough"
                                    />
                                    <x-mary-input
                                        wire:model.live.debounce.300ms="asset_modal_reassurance"
                                        label="Reassurance Line"
                                        placeholder="Zero pitch deck · Keep the notes either way"
                                    />
                                </div>
                            </div>
                        </div>
                    </x-mary-card>
                </div>

                <div class="xl:col-span-6">
                    <x-mary-card shadow>
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                            <div>
                                <h3 class="text-sm font-semibold text-base-content">Live Interactive Asset Preview</h3>
                                <p class="text-xs text-base-content/60">Updates automatically as you adjust Blueprint, Preset, Accent, Brand Kit, or Modal copy.</p>
                            </div>
                            <a
                                href="{{ $draftPreviewUrl }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="btn btn-sm btn-outline shrink-0"
                            >
                                Open Full Preview in New Tab
                            </a>
                        </div>
                        <div class="rounded-xl border border-base-300 overflow-hidden bg-base-200">
                            <iframe
                                src="{{ $draftPreviewUrl }}"
                                title="Live Draft Sales Asset Preview"
                                class="w-full h-[640px] border-0 bg-white"
                            ></iframe>
                        </div>
                    </x-mary-card>
                </div>
            </div>
        @endif

        {{-- Step 3: Sequence & Messaging --}}
        @if($step === 3)
            <x-mary-card shadow title="Step 3 — Sequence & Messaging" subtitle="Customize your outreach steps. Use @{{asset_url}} to inject each lead's personalized sales asset link (fail-closed JIT protected).">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-base-300 bg-base-200/40 px-4 py-3">
                    <div class="text-xs text-base-content/75">
                        @if($asset_blueprint_key !== '')
                            Active Blueprint: <span class="font-semibold font-mono">{{ $asset_blueprint_key }}</span> · Channel: <span class="font-semibold uppercase">{{ $platform }}</span>
                        @else
                            No blueprint selected — you can still load a clean starter sequence for <span class="font-semibold uppercase">{{ $platform }}</span>.
                        @endif
                    </div>
                    <x-mary-button
                        label="Load Blueprint Starter Sequence"
                        wire:click="loadBlueprintStarterSequence"
                        icon="o-sparkles"
                        class="btn-sm btn-outline"
                        type="button"
                        spinner="loadBlueprintStarterSequence"
                    />
                </div>

                @include('laravel-crm::livewire.linkedin-campaigns._sequence-editor')
            </x-mary-card>
        @endif

        {{-- Step 4: Safety Caps, Schedule & Save --}}
        @if($step === 4)
            <x-mary-card shadow title="Step 4 — Safety Caps, Schedule & Launch" subtitle="Set human-like daily limits, warmup scaling, jitter delays, and active working hours.">
                <div class="grid gap-5">
                    <div class="grid md:grid-cols-2 gap-4 items-end rounded-xl border border-base-300 bg-base-200/30 p-4">
                        <div class="pb-1">
                            <x-mary-checkbox
                                wire:model.live="warmup_enabled"
                                label="Enable Account Warmup Scaling"
                                hint="Scales daily & weekly caps down for new accounts"
                            />
                        </div>
                        <x-mary-input
                            wire:model="warmup_cap_percent"
                            type="number"
                            min="1"
                            max="100"
                            label="Warmup Cap (%)"
                            hint="Floor of 1 action/day when warmup is active"
                            :disabled="! $warmup_enabled"
                        />
                    </div>

                    <div class="grid md:grid-cols-3 gap-4">
                        <x-mary-input
                            wire:model="daily_connect_limit"
                            type="number"
                            min="1"
                            max="100"
                            label="Daily Connect Limit"
                            hint="Recommended: 15/day"
                        />
                        <x-mary-input
                            wire:model="daily_dm_limit"
                            type="number"
                            min="1"
                            max="200"
                            label="Daily DM / Email Limit"
                            hint="Recommended: 30/day"
                        />
                        <x-mary-input
                            wire:model="weekly_connect_limit"
                            type="number"
                            min="1"
                            max="500"
                            label="Rolling 7-Day Connect Cap"
                            hint="Recommended: 80/week"
                        />
                    </div>

                    <div class="grid md:grid-cols-4 gap-4">
                        <x-mary-input
                            wire:model="weekly_dm_limit"
                            type="number"
                            min="1"
                            max="500"
                            label="Weekly DM Cap (Optional)"
                            hint="Skool default: 75/week"
                        />
                        <x-mary-input
                            wire:model="daily_follow_limit"
                            type="number"
                            min="1"
                            max="500"
                            label="Daily Follow Limit"
                            hint="Recommended: 30/day"
                        />
                        <x-mary-input
                            wire:model="daily_like_limit"
                            type="number"
                            min="1"
                            max="1000"
                            label="Daily Like Limit"
                            hint="Recommended: 60/day"
                        />
                        <x-mary-input
                            wire:model="daily_comment_limit"
                            type="number"
                            min="1"
                            max="200"
                            label="Daily Comment Limit"
                            hint="Recommended: 15/day"
                        />
                    </div>

                    <div class="grid md:grid-cols-2 gap-4">
                        <x-mary-input
                            wire:model="min_delay_seconds"
                            type="number"
                            min="10"
                            max="3600"
                            label="Min Jitter Delay (seconds)"
                            hint="Cooldown between actions (e.g. 180s)"
                        />
                        <x-mary-input
                            wire:model="max_delay_seconds"
                            type="number"
                            min="10"
                            max="7200"
                            label="Max Jitter Delay (seconds)"
                            hint="Upper bound for human-like spacing (e.g. 420s)"
                        />
                    </div>

                    <div class="grid md:grid-cols-3 gap-4">
                        <x-mary-input
                            wire:model="active_start_hour"
                            type="number"
                            min="0"
                            max="23"
                            label="Business Hours Start (0-23)"
                        />
                        <x-mary-input
                            wire:model="active_end_hour"
                            type="number"
                            min="1"
                            max="24"
                            label="Business Hours End (1-24)"
                        />
                        <x-mary-select
                            wire:model="timezone"
                            :options="$timezones"
                            label="Timezone"
                        />
                    </div>

                    <div>
                        <label class="text-sm font-medium block mb-2">Active Days</label>
                        <div class="flex flex-wrap gap-3">
                            @foreach($weekdays as $day)
                                <label class="label cursor-pointer gap-2 rounded-lg border border-base-300 px-3 py-1.5 bg-base-100">
                                    <input
                                        type="checkbox"
                                        value="{{ $day['id'] }}"
                                        wire:model="active_days"
                                        class="checkbox checkbox-sm checkbox-primary"
                                    />
                                    <span class="label-text text-sm">{{ $day['label'] }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('active_days')
                            <div class="text-error text-xs mt-1">{{ $message }}</div>
                        @enderror
                    </div>
                </div>
            </x-mary-card>
        @endif

        {{-- Wizard Navigation Bar --}}
        <div class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-base-300 bg-base-100 px-4 py-3">
            <div class="flex items-center gap-2">
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" link="{{ route('laravel-crm.linkedin-campaigns.index') }}" class="btn-ghost" />
                @if($step > 1)
                    <x-mary-button label="Back" wire:click="previousStep" icon="o-arrow-left" class="btn-outline" type="button" />
                @endif
            </div>

            <div class="text-xs font-medium text-base-content/60 tabular-nums">
                Step {{ $step }} of 4
            </div>

            <div class="flex items-center gap-2">
                @if($step < 4)
                    <x-mary-button label="Next" wire:click="nextStep" icon-right="o-arrow-right" class="btn-primary text-white" type="button" spinner="nextStep" />
                @else
                    <x-mary-button label="Create Campaign" class="btn-primary text-white" type="submit" spinner="save" />
                @endif
            </div>
        </div>
    </x-mary-form>
</div>
