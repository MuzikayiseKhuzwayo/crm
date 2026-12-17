<div class="mx-auto max-w-5xl space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight flex items-center gap-2">
                <x-mary-icon name="o-puzzle-piece" class="w-6 h-6 text-primary" />
                <span>Alchemy Companion Extension</span>
            </h1>
            <p class="text-sm text-base-content/60">
                One unified Chrome/Edge extension combining multichannel outreach, AI Comment Copilot (8 modes × 3 sizes), universal touchpoint tracking, and full conversation backfill.
            </p>
        </div>

        <div class="flex items-center gap-2">
            @if ($lastHeartbeat)
                <x-mary-badge value="Worker Seen · {{ \Illuminate\Support\Carbon::parse($lastHeartbeat)->diffForHumans() }}" class="badge-success badge-soft" />
            @else
                <x-mary-badge value="Awaiting First Connection" class="badge-warning badge-soft" />
            @endif
            <span class="badge badge-outline font-mono">v{{ $extensionVersion }}</span>
        </div>
    </div>

    {{-- Live Telemetry Summary --}}
    <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-4">
            <div class="text-xs uppercase tracking-wider text-base-content/50">Tracked Digital Touchpoints</div>
            <div class="mt-1 text-2xl font-bold font-mono">{{ number_format($totalActivities) }}</div>
            <div class="text-xs text-base-content/60">DMs, connects, comments &amp; backfilled threads</div>
        </div>
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-4">
            <div class="text-xs uppercase tracking-wider text-base-content/50">Comment Outreach Logged</div>
            <div class="mt-1 text-2xl font-bold font-mono text-primary">{{ number_format($commentTouchpoints) }}</div>
            <div class="text-xs text-base-content/60">Linked to posts, post authors &amp; social health</div>
        </div>
        <div class="rounded-2xl border border-base-content/10 bg-base-100 p-4">
            <div class="text-xs uppercase tracking-wider text-base-content/50">Distribution Channel</div>
            <div class="mt-1 text-base font-semibold">Direct .zip + Unlisted CWS</div>
            <div class="text-xs text-base-content/60">Pure Void &amp; Twin-Flame Alchemy Theme</div>
        </div>
    </div>

    {{-- Step 1: Download & Install --}}
    <div class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold">1. Download Alchemy Companion (v{{ $extensionVersion }})</h2>
                <p class="text-sm text-base-content/70">
                    Replaces both legacy extensions (<code>comment-copilot</code> &amp; <code>linkedin-outreach-worker</code>) with one unified MV3 package covering LinkedIn, X, Reddit, Instagram, Facebook, and Skool.
                </p>
            </div>
            @if ($zipExists)
                <a href="{{ route('laravel-crm.extension.download') }}" class="btn btn-primary">
                    Download .zip ({{ $zipSizeKb }} KB)
                </a>
            @else
                <span class="badge badge-warning">Package Build Pending</span>
            @endif
        </div>

        <div class="grid gap-3 md:grid-cols-3 pt-2">
            <div class="rounded-xl border border-base-content/10 bg-base-200/40 p-4 text-sm space-y-1">
                <div class="font-mono text-xs text-primary">STEP A · UNZIP</div>
                <div class="font-semibold">Extract the downloaded .zip</div>
                <p class="text-xs text-base-content/70">Unzip <code>alchemy-companion-3.0.0-chrome.zip</code> to a permanent folder on your computer.</p>
            </div>
            <div class="rounded-xl border border-base-content/10 bg-base-200/40 p-4 text-sm space-y-1">
                <div class="font-mono text-xs text-primary">STEP B · LOAD UNPACKED</div>
                <div class="font-semibold">Open <code>chrome://extensions</code></div>
                <p class="text-xs text-base-content/70">Toggle <strong>Developer mode</strong> (top-right), click <strong>Load unpacked</strong>, and select the extracted folder.</p>
            </div>
            <div class="rounded-xl border border-base-content/10 bg-base-200/40 p-4 text-sm space-y-1">
                <div class="font-mono text-xs text-primary">STEP C · CONNECT CRM</div>
                <div class="font-semibold">Paste API URL &amp; Token</div>
                <p class="text-xs text-base-content/70">Open the Alchemy Companion popup, paste your CRM URL and token below, and click <strong>Test Connection</strong>.</p>
            </div>
        </div>
    </div>

    {{-- Step 2: Connect API Credentials --}}
    <div class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">2. Connect to Your Alchemy Workspace</h2>
                <p class="text-sm text-base-content/70">
                    Every AI comment draft, posted comment touchpoint, outreach task, and backfilled conversation syncs securely to this workspace.
                </p>
            </div>
            <x-mary-button
                label="Generate New API Token"
                icon="o-key"
                class="btn-primary btn-sm"
                wire:click="generateToken"
                spinner="generateToken"
            />
        </div>

        <div class="space-y-3" x-data="{ copiedUrl: false, copiedToken: false }">
            <div>
                <label class="label text-xs font-semibold uppercase tracking-wider text-base-content/60">CRM API Base URL</label>
                <div class="flex items-center gap-2">
                    <input type="text" readonly value="{{ $apiBaseUrl }}" class="input input-bordered input-sm w-full font-mono text-xs" />
                    <button
                        type="button"
                        class="btn btn-outline btn-sm"
                        @click="navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from($apiBaseUrl) }}); copiedUrl = true; setTimeout(() => copiedUrl = false, 2000)"
                    >
                        <span x-show="!copiedUrl">Copy URL</span>
                        <span x-show="copiedUrl" class="text-success">Copied!</span>
                    </button>
                </div>
            </div>

            @if ($generatedToken)
                <div class="rounded-xl border border-success/40 bg-success/10 p-4 space-y-2">
                    <div class="text-xs font-semibold text-success">New Extension API Token (Copy now — hidden after reload)</div>
                    <div class="flex items-center gap-2">
                        <input type="text" readonly value="{{ $generatedToken }}" class="input input-bordered input-sm w-full font-mono text-xs" />
                        <button
                            type="button"
                            class="btn btn-success btn-sm"
                            @click="navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from($generatedToken) }}); copiedToken = true; setTimeout(() => copiedToken = false, 2000)"
                        >
                            <span x-show="!copiedToken">Copy Token</span>
                            <span x-show="copiedToken">Copied!</span>
                        </button>
                    </div>
                </div>
            @endif
        </div>
    </div>

    {{-- Capabilities Summary --}}
    <div class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm grid gap-4 md:grid-cols-3 text-sm">
        <div class="space-y-1">
            <div class="font-semibold">Comment Outreach (8 Modes × 3 Sizes)</div>
            <p class="text-xs text-base-content/70">Draft Authority, Helpful, Open Loop, DM Bridge, Soft Pivot, Direct Solution, Contrarian, or Question comments in Micro, Medium, or Deep lengths — every comment logged to CRM.</p>
        </div>
        <div class="space-y-1">
            <div class="font-semibold">Full Conversation Backfill</div>
            <p class="text-xs text-base-content/70">Scrolls and syncs full historical DM threads into CRM so every past relationship is searchable and attributed.</p>
        </div>
        <div class="space-y-1">
            <div class="font-semibold">Lead vs. Contact Classification</div>
            <p class="text-xs text-base-content/70">Mark any backfilled conversation or commented post owner as a <strong>Lead</strong> (enters sales pipeline) or <strong>Contact (Non-Lead)</strong> (stored cleanly under Contacts without pipeline clutter).</p>
        </div>
    </div>
</div>
