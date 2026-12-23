<div class="grid gap-5">
    <div class="grid md:grid-cols-3 gap-4">
        <x-mary-select
            wire:model.live="platform"
            :options="$platformOptions"
            label="Platform"
        />
        <x-mary-input
            wire:model="account_key"
            label="Account Key"
            placeholder="e.g. default, muzi-personal, dubstrata, techfusion"
            hint="Browser profile / brand account identifier"
            required
        />
        <x-mary-select
            wire:model="brand_persona"
            :options="$brandPersonaOptions"
            label="AI Brand Persona"
            hint="Used by the AI comment drafter"
        />
    </div>

    <div class="grid md:grid-cols-2 gap-4 items-end">
        <x-mary-select
            wire:model="email_account_id"
            :options="$emailAccounts ?? []"
            option-label="name"
            option-value="id"
            label="Email Sending Account (for Email steps)"
            placeholder="Default active email account"
            :disabled="$rotation_enabled ?? false"
        />
        <div class="pb-1">
            <x-mary-toggle
                wire:model.live="rotation_enabled"
                label="Enable Inbox Rotation for Email Steps"
                hint="Rotates across active warmed email accounts respecting daily caps"
            />
        </div>
    </div>

    <div class="grid md:grid-cols-3 gap-4 items-end">
        <x-mary-input
            wire:model="community_url"
            label="Community / Feed URL (Skool)"
            placeholder="https://www.skool.com/community-slug"
            hint="Optional for community engagement tasks"
        />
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

    <div class="grid gap-4 rounded-xl border border-base-300 bg-base-200/30 p-4">
        <div>
            <h4 class="text-sm font-semibold text-base-content">AI Reply Grounding (Owner / Campaign Specific)</h4>
            <p class="text-xs text-base-content/70">Injected into Alchemy AI when drafting replies to prospects in this campaign. Leave blank to inherit team defaults.</p>
        </div>
        <x-mary-input
            wire:model="reply_booking_url"
            type="url"
            label="Booking / Calendar Link"
            placeholder="https://cal.com/your-handle/15min"
            hint="Shared automatically when a prospect replies with interest"
        />
        <x-mary-textarea
            wire:model="reply_knowledge_snippet"
            label="Approved Offer &amp; FAQ Knowledge Snippet"
            rows="3"
            placeholder="Brief positioning, deployment model, pricing guardrails, and FAQs the AI is allowed to reference..."
            hint="Keeps drafted replies grounded strictly in this account's approved offer"
        />
    </div>

    <div class="grid gap-4 rounded-xl border border-base-300 bg-base-200/30 p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h4 class="text-sm font-semibold text-base-content">Sales Asset Blueprint &amp; Brand Kit (Campaign Theming)</h4>
                <p class="text-xs text-base-content/70">Select a vertical Asset Blueprint and visual Brand Kit for generated sales assets. Leave Brand Kit fields blank to inherit your Workspace Brand Kit.</p>
            </div>
            @if(isset($campaign) && $campaign->exists)
                @php
                    $previewQuery = array_filter([
                        'blueprint' => $asset_blueprint_key ?? '',
                        'preset' => $brand_kit_theme_preset ?? '',
                        'accent' => $brand_kit_accent_color ?? '',
                        'brand_name' => $brand_kit_brand_name ?? '',
                    ], static fn ($v) => is_string($v) && trim($v) !== '');
                    $previewHref = route('laravel-crm.outreach.campaigns.asset-preview', $campaign)
                        .($previewQuery !== [] ? '?'.http_build_query($previewQuery) : '');
                @endphp
                <a
                    href="{{ $previewHref }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="btn btn-sm btn-outline"
                >
                    Preview Themed Asset
                </a>
            @endif
        </div>
        <div class="grid md:grid-cols-3 gap-4">
            <x-mary-select
                wire:model.live="asset_blueprint_key"
                :options="$assetBlueprintOptions ?? []"
                label="Asset Blueprint"
                hint="Controls active phases, vertical KPIs &amp; framing"
            />
            <x-mary-select
                wire:model.live="brand_kit_theme_preset"
                :options="$themePresetOptions ?? []"
                label="Visual Theme Preset"
                hint="Obsidian, Paper, Clean SaaS, or Midnight"
            />
            <x-mary-input
                wire:model.live="brand_kit_accent_color"
                label="Accent Color (Hex)"
                placeholder="#b45309"
                hint="Auto-clamped to >= 4.5:1 WCAG contrast"
            />
        </div>
        <div class="grid md:grid-cols-3 gap-4">
            <x-mary-input
                wire:model="brand_kit_brand_name"
                label="Brand Name Override"
                placeholder="e.g. Acme Growth Partners"
            />
            <x-mary-input
                wire:model="brand_kit_brand_subtitle"
                label="Brand Subtitle Override"
                placeholder="e.g. Community Retention Advisory"
            />
            <x-mary-input
                wire:model="brand_kit_brand_email"
                type="email"
                label="Contact Email Override"
                placeholder="hello@yourdomain.com"
            />
        </div>
        <div class="grid md:grid-cols-2 gap-4">
            <x-mary-input
                wire:model="brand_kit_brand_footer_left"
                label="Footer Left Text Override"
                placeholder="yourdomain.com · Confidential Briefing"
            />
            <x-mary-input
                wire:model="brand_kit_logo_url"
                type="url"
                label="Logo URL Override"
                placeholder="https://yourdomain.com/logo.png"
            />
        </div>
        <div class="grid md:grid-cols-2 gap-4">
            <x-mary-input
                wire:model="asset_target_business_label"
                label="Target Business Label (Optional)"
                placeholder="e.g. Skool Community Owner"
            />
            <x-mary-input
                wire:model="asset_kpi_labels"
                label="KPI Labels (Comma-Separated, Optional)"
                placeholder="Member Activation, Free-to-Paid Conversion, Monthly Churn Risk"
            />
        </div>
        <x-mary-textarea
            wire:model="asset_offer_angle"
            label="Offer Framing / Value Angle (Optional)"
            rows="2"
            placeholder="Describe the core value framing for this campaign's diagnostic assets..."
        />
    </div>

    <div class="grid gap-4 rounded-xl border border-base-300 bg-base-200/30 p-4">
        <div>
            <h4 class="text-sm font-semibold text-base-content">Asset Page Anti-Selling Popup Modal (Campaign Specific)</h4>
            <p class="text-xs text-base-content/70">Customizes the timed popup modal shown on every outreach asset link sent by this campaign. Uses the Booking / Calendar Link above. Leave blank to use the persona/engine default.</p>
        </div>
        <div class="grid md:grid-cols-3 gap-4">
            <x-mary-input
                wire:model="asset_modal_eyebrow"
                label="Wait Eyebrow"
                placeholder="Wait — before you spend another euro on Meta ads"
                class="md:col-span-2"
            />
            <x-mary-input
                wire:model="asset_modal_delay_seconds"
                type="number"
                min="1"
                max="120"
                label="Popup Delay (seconds)"
                placeholder="10"
                hint="Default: 10s"
            />
        </div>
        <x-mary-input
            wire:model="asset_modal_hook"
            label="Anti-Selling Hook Headline"
            placeholder="Don't buy more ads — and don't hire us yet."
        />
        <x-mary-textarea
            wire:model="asset_modal_body"
            label="Why Pay Attention (Body Copy)"
            rows="3"
            placeholder="Explain the core leak/cost-of-inaction and what they get in the walkthrough..."
        />
        <div class="grid md:grid-cols-2 gap-4">
            <x-mary-input
                wire:model="asset_modal_cta"
                label="Meeting Button Label"
                placeholder="Book 15-Min Live Walkthrough"
            />
            <x-mary-input
                wire:model="asset_modal_reassurance"
                label="Reassurance Line"
                placeholder="Zero pitch deck · Keep the fix notes either way"
            />
        </div>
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
            label="Daily DM Limit"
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

    <div class="grid md:grid-cols-3 gap-4">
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
