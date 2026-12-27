<div class="crm-content">
    <x-mary-header title="{{ ucwords(__('laravel-crm::lang.integrations')) }}" class="mb-5" progress-indicator>
        <x-slot:actions>
            <x-mary-button
                label="Open Calendar"
                icon="o-calendar"
                link="{{ route('laravel-crm.calendar.index') }}"
                class="btn-outline btn-sm"
            />
        </x-slot:actions>
    </x-mary-header>

    <x-laravel-crm::integration-tabs>
        <div class="grid gap-y-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h3 class="text-base font-semibold">Universal Meeting Notes Ingest (Zero-OAuth Email Forward)</h3>
                    <p class="text-sm opacity-75 mt-1 max-w-3xl">
                        Auto-forward meeting recaps from <strong>Google Meet Gemini</strong>, <strong>Fathom</strong>, <strong>Fireflies</strong>, <strong>Otter</strong>, <strong>Granola</strong>, <strong>Read.ai</strong>, or <strong>Zoom AI Companion</strong> directly into your workspace. Attendees are automatically linked to matching Pre-Call Bookings and Leads.
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="badge badge-outline badge-sm tabular-nums">{{ $ingestedCount }} ingested</span>
                    @if($lastIngestedAt)
                        <span class="text-xs opacity-70 tabular-nums">Last received {{ $lastIngestedAt }}</span>
                    @endif
                </div>
            </div>

            @if($statusMessage)
                <div role="alert" class="alert alert-success text-sm">
                    <span>{{ $statusMessage }}</span>
                </div>
            @endif

            <div class="rounded-lg border border-base-300 bg-base-200/40 p-5 grid gap-4 max-w-3xl" x-data="{ copied: false }">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <label for="meeting-ingest-email-input" class="text-sm font-medium">
                        Your Workspace Ingest Email Address
                    </label>
                    @if($rotatedAt)
                        <span class="text-xs opacity-65 tabular-nums">Active since {{ \Illuminate\Support\Carbon::parse($rotatedAt)->format('M j, Y H:i') }} UTC</span>
                    @endif
                </div>

                <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                    <input
                        id="meeting-ingest-email-input"
                        type="text"
                        readonly
                        value="{{ $ingestEmail }}"
                        class="input input-bordered input-sm font-mono text-xs flex-1 bg-base-100"
                        aria-label="Workspace meeting notes ingest email address"
                    />
                    <button
                        type="button"
                        class="btn btn-primary btn-sm text-white shrink-0"
                        x-on:click="navigator.clipboard.writeText('{{ $ingestEmail }}').then(() => { copied = true; setTimeout(() => copied = false, 2000); })"
                    >
                        <span x-show="!copied">Copy Address</span>
                        <span x-show="copied" x-cloak>Copied</span>
                    </button>
                    <button
                        type="button"
                        wire:click="rotateAddress"
                        wire:confirm="Rotating invalidates your current ingest address immediately. Any existing Gmail, Outlook, or notetaker forwarding rules will need the new address. Continue?"
                        data-agent-confirm="Rotating invalidates the current workspace meeting ingest address immediately."
                        class="btn btn-outline btn-sm shrink-0"
                    >
                        Rotate Address
                    </button>
                </div>

                <p class="text-xs opacity-75">
                    Unique to this workspace. Emails sent to this address are parsed, deduplicated by Message-ID, and stored strictly in your tenant's Meeting Performance ledger.
                </p>
            </div>

            <div class="grid gap-y-4 max-w-3xl">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="text-sm font-semibold">3-Step Auto-Forward Setup Guide</h4>
                    <div role="tablist" aria-label="Setup guide provider" class="join">
                        <button
                            type="button"
                            role="tab"
                            aria-selected="{{ $activeGuide === 'gmail' ? 'true' : 'false' }}"
                            wire:click="selectGuide('gmail')"
                            class="btn btn-xs join-item {{ $activeGuide === 'gmail' ? 'btn-primary text-white' : 'btn-outline' }}"
                        >
                            Gmail Filter
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected="{{ $activeGuide === 'outlook' ? 'true' : 'false' }}"
                            wire:click="selectGuide('outlook')"
                            class="btn btn-xs join-item {{ $activeGuide === 'outlook' ? 'btn-primary text-white' : 'btn-outline' }}"
                        >
                            Outlook Rule
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected="{{ $activeGuide === 'direct' ? 'true' : 'false' }}"
                            wire:click="selectGuide('direct')"
                            class="btn btn-xs join-item {{ $activeGuide === 'direct' ? 'btn-primary text-white' : 'btn-outline' }}"
                        >
                            Fathom / Fireflies
                        </button>
                    </div>
                </div>

                @if(isset($setupGuides[$activeGuide]))
                    <div class="rounded-lg border border-base-300 bg-base-100 p-5 grid gap-3">
                        <h5 class="text-sm font-medium">{{ $setupGuides[$activeGuide]['title'] }}</h5>
                        <ol class="list-decimal list-inside space-y-2 text-sm opacity-85 leading-relaxed">
                            @foreach($setupGuides[$activeGuide]['steps'] as $step)
                                <li>{{ $step }}</li>
                            @endforeach
                        </ol>
                    </div>
                @endif
            </div>
        </div>
    </x-laravel-crm::integration-tabs>
</div>
