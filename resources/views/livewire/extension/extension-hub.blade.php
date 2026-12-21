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

    {{-- One-Click CLI / Agent Browser Login Approval Banner --}}
    @if ($cliCallback && $cliState)
        <div class="rounded-2xl border-2 border-primary bg-primary/10 p-6 shadow-sm space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="space-y-1">
                    <div class="text-xs font-mono uppercase tracking-wider text-primary">CLI / Agent Authorization Request</div>
                    <h2 class="text-lg font-bold">Connect <code class="text-primary">{{ $cliClient }}</code> to your Alchemy workspace</h2>
                    <p class="text-sm text-base-content/75">
                        Approving mints a workspace-pinned API key
                        @if ($currentTeamName)
                            for <strong>{{ $currentTeamName }}</strong>
                        @endif
                        with the <strong>{{ count($selectedScopes) }} selected scopes</strong> below and sends it directly back to your local CLI (<code>{{ $cliCallback }}</code>).
                    </p>
                </div>
                <x-mary-button
                    label="Approve &amp; Connect CLI"
                    icon="o-check-circle"
                    class="btn-primary"
                    wire:click="approveCliLogin"
                    spinner="approveCliLogin"
                />
            </div>
        </div>
    @endif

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

    {{-- Step 2: Scoped API Keys for Extension, CLI & IDE Agents --}}
    <div class="rounded-2xl border border-base-content/10 bg-base-100 p-6 shadow-sm space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold">2. Connect Extension, CLI &amp; IDE Agents</h2>
                <p class="text-sm text-base-content/70">
                    Mint workspace-pinned, scoped API keys for the Alchemy Companion extension or coding agents (Antigravity, Claude Code, Cursor, Codex).
                    @if ($currentTeamName)
                        Keys generated here are pinned to <strong>{{ $currentTeamName }}</strong>.
                    @endif
                </p>
            </div>
        </div>

        <div class="space-y-4" x-data="{ copiedUrl: false, copiedToken: false, copiedCli: false }">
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

            {{-- Presets --}}
            <div class="space-y-2">
                <div class="text-xs font-semibold uppercase tracking-wider text-base-content/60">1. Choose a Scope Preset</div>
                <div class="grid gap-2 md:grid-cols-2">
                    @foreach ($scopePresets as $presetKey => $preset)
                        <button
                            type="button"
                            wire:click="applyPreset('{{ $presetKey }}')"
                            class="text-left rounded-xl border p-3 transition {{ $selectedPreset === $presetKey ? 'border-primary bg-primary/10' : 'border-base-content/10 hover:border-base-content/25 bg-base-200/30' }}"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-semibold">{{ $preset['label'] }}</span>
                                <span class="badge badge-xs font-mono">{{ count($preset['scopes']) }} scopes</span>
                            </div>
                            <p class="mt-1 text-xs text-base-content/70">{{ $preset['description'] }}</p>
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Granular Scope Controls --}}
            <div class="space-y-2">
                <div class="flex items-center justify-between">
                    <div class="text-xs font-semibold uppercase tracking-wider text-base-content/60">
                        2. Fine-Tune Scopes ({{ count($selectedScopes) }} selected)
                    </div>
                    <button
                        type="button"
                        wire:click="$toggle('showCustomScopes')"
                        class="btn btn-ghost btn-xs"
                    >
                        {{ $showCustomScopes ? 'Hide granular scopes' : 'Customise scopes' }}
                    </button>
                </div>

                @if ($showCustomScopes)
                    <div class="grid gap-2 sm:grid-cols-2 rounded-xl border border-base-content/10 bg-base-200/20 p-3">
                        @foreach ($scopeDefinitions as $scopeKey => $meta)
                            <label class="flex items-start gap-2.5 rounded-lg p-2 hover:bg-base-200/50 cursor-pointer">
                                <input
                                    type="checkbox"
                                    value="{{ $scopeKey }}"
                                    wire:model.live="selectedScopes"
                                    class="checkbox checkbox-sm checkbox-primary mt-0.5"
                                />
                                <div class="text-xs leading-snug">
                                    <div class="flex items-center gap-1.5 font-semibold">
                                        <span>{{ $meta['label'] }}</span>
                                        <code class="text-[11px] opacity-70">{{ $scopeKey }}</code>
                                        @if ($meta['elevated'])
                                            <span class="badge badge-warning badge-xs">Elevated</span>
                                        @endif
                                    </div>
                                    <div class="text-base-content/65 mt-0.5">{{ $meta['description'] }}</div>
                                </div>
                            </label>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- Token Label + Generate --}}
            <div class="flex flex-wrap items-end gap-3">
                <div class="flex-1 min-w-[220px]">
                    <label class="label text-xs font-semibold uppercase tracking-wider text-base-content/60">Key Label (optional)</label>
                    <input
                        type="text"
                        wire:model="tokenName"
                        placeholder="e.g. antigravity-laptop, claude-code, chrome-extension"
                        class="input input-bordered input-sm w-full"
                    />
                </div>
                <x-mary-button
                    label="Generate Scoped API Key"
                    icon="o-key"
                    class="btn-primary btn-sm"
                    wire:click="generateToken"
                    spinner="generateToken"
                />
            </div>

            @if ($generatedToken)
                <div class="rounded-xl border border-success/40 bg-success/10 p-4 space-y-3">
                    <div class="text-xs font-semibold text-success">New Scoped API Key (Copy now — hidden after reload)</div>
                    <div class="flex items-center gap-2">
                        <input type="text" readonly value="{{ $generatedToken }}" class="input input-bordered input-sm w-full font-mono text-xs" />
                        <button
                            type="button"
                            class="btn btn-success btn-sm"
                            @click="navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from($generatedToken) }}); copiedToken = true; setTimeout(() => copiedToken = false, 2000)"
                        >
                            <span x-show="!copiedToken">Copy Key</span>
                            <span x-show="copiedToken">Copied!</span>
                        </button>
                    </div>
                    <div class="pt-1 space-y-1">
                        <div class="text-[11px] font-semibold uppercase tracking-wider text-base-content/60">Quick CLI / Agent Login</div>
                        <div class="flex items-center gap-2">
                            <input
                                type="text"
                                readonly
                                value="alchemy login --base-url {{ $apiBaseUrl }} --token {{ $generatedToken }}"
                                class="input input-bordered input-xs w-full font-mono text-[11px]"
                            />
                            <button
                                type="button"
                                class="btn btn-outline btn-xs"
                                @click="navigator.clipboard?.writeText({{ \Illuminate\Support\Js::from('alchemy login --base-url '.$apiBaseUrl.' --token '.$generatedToken) }}); copiedCli = true; setTimeout(() => copiedCli = false, 2000)"
                            >
                                <span x-show="!copiedCli">Copy CLI</span>
                                <span x-show="copiedCli" class="text-success">Copied!</span>
                            </button>
                        </div>
                    </div>
                </div>
            @endif
        </div>

        {{-- Active API Keys Table --}}
        @if ($activeTokens->isNotEmpty())
            <div class="pt-2 space-y-2">
                <div class="text-xs font-semibold uppercase tracking-wider text-base-content/60">Active API Keys ({{ $activeTokens->count() }})</div>
                <div class="overflow-x-auto rounded-xl border border-base-content/10">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Label</th>
                                <th>Scopes</th>
                                <th>Last Used</th>
                                <th class="text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($activeTokens as $tok)
                                <tr wire:key="api-token-{{ $tok['id'] }}">
                                    <td class="font-medium text-xs">
                                        <div>{{ $tok['name'] }}</div>
                                        <div class="text-[11px] text-base-content/50">Created {{ $tok['created_at'] }}</div>
                                    </td>
                                    <td>
                                        <div class="flex flex-wrap gap-1">
                                            @foreach ($tok['scopes'] as $scope)
                                                <span class="badge badge-outline badge-xs font-mono">{{ $scope === '*' ? 'legacy:all' : $scope }}</span>
                                            @endforeach
                                        </div>
                                    </td>
                                    <td class="text-xs text-base-content/70">{{ $tok['last_used_at'] ?? 'Never' }}</td>
                                    <td class="text-right">
                                        <button
                                            type="button"
                                            wire:click="revokeToken({{ $tok['id'] }})"
                                            wire:confirm="Revoke API key '{{ $tok['name'] }}'? Any extension or CLI using it will lose access immediately."
                                            class="btn btn-ghost btn-xs text-error"
                                        >
                                            Revoke
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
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
