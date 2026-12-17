<div class="mx-auto max-w-5xl space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold tracking-tight flex items-center gap-2">
                <x-mary-icon name="o-sparkles" class="w-6 h-6 text-primary" />
                <span>Alchemy AI</span>
            </h1>
            <p class="text-sm text-base-content/60">
                Internal outreach, reputation, and pipeline copilot grounded in your live workspace context.
            </p>
        </div>

        <div class="flex items-center gap-2">
            @if ($isConfigured)
                <x-mary-badge value="Cloudflare AI · Connected" class="badge-success badge-soft" />
            @else
                <x-mary-badge value="Cloudflare AI · Not Configured" class="badge-warning badge-soft" />
            @endif

            @if (count($messages) > 0)
                <x-mary-button
                    label="New Thread"
                    icon="o-arrow-path"
                    class="btn-ghost btn-sm"
                    wire:click="clearThread"
                />
            @endif
        </div>
    </div>

    {{-- Grounded workspace context pills --}}
    <div class="flex flex-wrap items-center gap-2 rounded-xl border border-base-content/10 bg-base-100 px-4 py-3 text-xs">
        <span class="font-semibold uppercase tracking-wider text-base-content/50">Active Context:</span>
        <span class="badge badge-neutral badge-sm">{{ $contextSnapshot['team_name'] ?? 'Workspace' }}</span>
        <span class="badge badge-outline badge-sm">{{ $contextSnapshot['open_leads'] ?? 0 }} Open Leads</span>
        <span class="badge badge-outline badge-sm">{{ $contextSnapshot['open_deals'] ?? 0 }} Open Deals</span>
        <span class="badge badge-outline badge-sm">{{ count($contextSnapshot['email_domains'] ?? []) }} Email Domains</span>
        <span class="badge badge-outline badge-sm">{{ count($contextSnapshot['social_channels'] ?? []) }} Social Accounts</span>
    </div>

    @if ($errorMessage)
        <x-mary-alert icon="o-exclamation-triangle" class="alert-error">
            {{ $errorMessage }}
        </x-mary-alert>
    @endif

    {{-- Conversation card --}}
    <div class="rounded-2xl border border-base-content/10 bg-base-100 shadow-sm flex flex-col min-h-[480px]">
        <div class="flex-1 space-y-4 overflow-y-auto p-5 max-h-[60vh]">
            @if (count($messages) === 0)
                <div class="py-8 text-center space-y-5">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-primary/10 text-primary">
                        <x-mary-icon name="o-sparkles" class="w-6 h-6" />
                    </div>
                    <div class="space-y-1">
                        <h2 class="text-lg font-semibold">Ask Alchemy AI anything about your outreach or pipeline</h2>
                        <p class="text-sm text-base-content/60 max-w-lg mx-auto">
                            Draft multichannel sequences, review channel reputation &amp; warmup health, or generate high-intent social replies.
                        </p>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2 max-w-2xl mx-auto text-left">
                        @foreach ($starters as $starter)
                            <button
                                type="button"
                                wire:click="useStarter({{ \Illuminate\Support\Js::from($starter) }})"
                                class="rounded-xl border border-base-content/10 bg-base-200/50 p-3 text-sm text-base-content/80 hover:border-primary/50 hover:bg-base-200 transition text-left"
                            >
                                {{ $starter }}
                            </button>
                        @endforeach
                    </div>
                </div>
            @else
                @foreach ($messages as $msg)
                    @if ($msg['role'] === 'user')
                        <div class="flex justify-end">
                            <div class="max-w-[80%] rounded-2xl rounded-tr-sm bg-primary px-4 py-3 text-sm text-primary-content">
                                <div class="whitespace-pre-wrap">{{ $msg['content'] }}</div>
                                <div class="mt-1 text-[10px] opacity-70 text-right">{{ $msg['created_at'] }}</div>
                            </div>
                        </div>
                    @else
                        <div class="flex justify-start" x-data="{ copied: false }">
                            <div class="max-w-[85%] rounded-2xl rounded-tl-sm border border-base-content/10 bg-base-200/60 px-4 py-3 text-sm text-base-content">
                                <div class="whitespace-pre-wrap leading-relaxed">{{ $msg['content'] }}</div>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-base-content/10 pt-2 text-[11px] text-base-content/60">
                                    <span>{{ $msg['model'] ?? 'Cloudflare AI' }} · {{ $msg['created_at'] }}</span>
                                    <div class="flex items-center gap-2">
                                        <button
                                            type="button"
                                            class="btn btn-ghost btn-xs"
                                            @click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($msg['content']) }}); copied = true; setTimeout(() => copied = false, 2000)"
                                        >
                                            <span x-show="!copied">Copy Draft</span>
                                            <span x-show="copied" class="text-success">Copied!</span>
                                        </button>
                                        <a href="{{ route('laravel-crm.leads.create') }}" class="btn btn-ghost btn-xs">
                                            Create Lead
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif
                @endforeach
            @endif

            <div wire:loading wire:target="send,useStarter" class="flex justify-start">
                <div class="inline-flex items-center gap-2 rounded-2xl border border-base-content/10 bg-base-200/60 px-4 py-2.5 text-sm text-base-content/70">
                    <span class="loading loading-dots loading-xs"></span>
                    <span>Alchemy AI is thinking...</span>
                </div>
            </div>
        </div>

        <form wire:submit="send" class="border-t border-base-content/10 p-4">
            <div class="flex items-end gap-2">
                <div class="flex-1">
                    <label for="alchemy-ai-prompt" class="sr-only">Message Alchemy AI</label>
                    <textarea
                        id="alchemy-ai-prompt"
                        wire:model="prompt"
                        rows="2"
                        placeholder="Ask Alchemy AI to draft an outreach sequence, review channel health, or write a reply..."
                        class="textarea textarea-bordered w-full resize-none text-sm"
                        @keydown.enter.prevent="if (!$event.shiftKey) { $wire.send() }"
                    ></textarea>
                </div>
                <x-mary-button
                    label="Send"
                    icon="o-paper-airplane"
                    type="submit"
                    class="btn-primary"
                    spinner="send"
                />
            </div>
        </form>
    </div>
</div>
