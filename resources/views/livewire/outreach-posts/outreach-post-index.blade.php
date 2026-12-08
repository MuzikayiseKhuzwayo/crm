<div class="crm-content">
    <x-mary-header title="Scheduled Posts" subtitle="Multi-Platform Native Posting Queue" progress-indicator>
        <x-slot:middle class="justify-end!">
            <x-mary-input placeholder="Search posts, accounts, URLs..." wire:model.live.debounce="search" icon="o-magnifying-glass" clearable />
        </x-slot:middle>
        <x-slot:actions>
            <x-mary-select wire:model.live="platform" :options="$platforms" placeholder="All Platforms" placeholder-value="" />
            <x-mary-select wire:model.live="brandPersona" :options="$brands" placeholder="All Brands" placeholder-value="" />
            <x-mary-select wire:model.live="status" :options="$statuses" placeholder="All Statuses" placeholder-value="" />
            <x-mary-button label="Campaigns" link="{{ route('laravel-crm.linkedin-campaigns.index') }}" icon="o-megaphone" class="btn-outline" responsive />
            @can('create', \VentureDrake\LaravelCrm\Models\OutreachPost::class)
                <x-mary-button label="Brand Voices" link="{{ route('laravel-crm.outreach-posts.brand-voices') }}" icon="o-adjustments-horizontal" class="btn-outline" responsive />
                <x-mary-button label="Bulk Draft with AI" link="{{ route('laravel-crm.outreach-posts.bulk-draft') }}" icon="o-sparkles" class="btn-secondary text-white" responsive />
                <x-mary-button label="Schedule Post" link="{{ route('laravel-crm.outreach-posts.create') }}" icon="o-plus" class="btn-primary text-white" responsive />
            @endcan
        </x-slot:actions>
    </x-mary-header>

    <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-5">
        <x-mary-stat title="Scheduled" value="{{ $summary['scheduled'] }}" description="Queued for worker" icon="o-clock" class="border border-base-200" />
        <x-mary-stat title="Leased" value="{{ $summary['leased'] }}" description="Currently in browser" icon="o-bolt" class="border border-base-200" />
        <x-mary-stat title="Published Today" value="{{ $summary['published_today'] }}" description="Live across platforms" icon="o-check-circle" class="border border-base-200" />
        <x-mary-stat title="Failed" value="{{ $summary['failed'] }}" description="Needs review or retry" icon="o-exclamation-triangle" class="border border-base-200" />
    </div>

    <x-mary-card shadow>
        <x-mary-table :headers="$headers" :rows="$posts" with-pagination :sort-by="$sortBy">
            @scope('cell_body', $post)
                <div class="max-w-md">
                    <button
                        type="button"
                        wire:click="openPost('{{ $post->external_id }}')"
                        class="text-left w-full group focus-visible:outline-2 focus-visible:outline-primary rounded"
                    >
                        @if($post->title)
                            <div class="font-semibold text-sm truncate group-hover:text-primary">{{ $post->title }}</div>
                        @endif
                        <div class="text-sm text-base-content/80 line-clamp-2 group-hover:text-base-content">{{ \Illuminate\Support\Str::limit($post->body, 140) }}</div>
                    </button>
                    <div class="flex flex-wrap gap-2 mt-1 text-xs text-base-content/50">
                        @if(is_array($post->thread_items) && count($post->thread_items) > 0)
                            <span class="badge badge-ghost badge-xs">Thread ({{ count($post->thread_items) + 1 }} tweets)</span>
                        @endif
                        @if(is_array($post->media_urls) && count($post->media_urls) > 0)
                            <span class="badge badge-ghost badge-xs">{{ count($post->media_urls) }} media</span>
                        @endif
                        @if($post->target_url)
                            <span class="truncate max-w-xs" title="{{ $post->target_url }}">{{ $post->target_url }}</span>
                        @endif
                    </div>
                </div>
            @endscope

            @scope('cell_platform', $post)
                @php
                    $platformBadge = match ($post->effectivePlatform()) {
                        'skool' => 'badge-secondary text-white',
                        'x' => 'badge-neutral text-white',
                        'instagram' => 'badge-accent text-white',
                        'facebook' => 'badge-info text-white',
                        default => 'badge-primary text-white',
                    };
                @endphp
                <span class="badge badge-sm {{ $platformBadge }} uppercase">{{ $post->effectivePlatform() }}</span>
            @endscope

            @scope('cell_brand_persona', $post)
                <div class="text-sm font-medium">{{ $post->brand_persona ? ucwords(str_replace('_', ' ', $post->brand_persona)) : '—' }}</div>
                <div class="text-xs text-base-content/50 font-mono">{{ $post->effectiveAccountKey() }}</div>
            @endscope

            @scope('cell_status', $post)
                @php
                    $statusBadge = match ($post->status) {
                        'published' => 'badge-success text-white',
                        'leased' => 'badge-warning text-white',
                        'scheduled' => 'badge-info text-white',
                        'failed' => 'badge-error text-white',
                        default => 'badge-ghost',
                    };
                @endphp
                <span class="badge badge-sm {{ $statusBadge }}">{{ ucfirst($post->status) }}</span>
                @if($post->last_error_code)
                    <div class="text-xs text-error mt-1 font-mono" title="{{ $post->last_error_message }}">{{ $post->last_error_code }}</div>
                @endif
            @endscope

            @scope('cell_scheduled_at', $post)
                <div class="text-sm tabular-nums">{{ $post->scheduled_at?->format('Y-m-d H:i') ?? 'Immediate' }}</div>
                @if($post->published_at)
                    <div class="text-xs text-success tabular-nums">Pub: {{ $post->published_at->format('Y-m-d H:i') }}</div>
                @endif
            @endscope

            @scope('cell_published_url', $post)
                <div class="flex items-center gap-2">
                    <x-mary-button
                        label="View / Edit"
                        aria-label="View and edit post {{ $post->external_id }}"
                        wire:click="openPost('{{ $post->external_id }}')"
                        class="btn-xs btn-outline"
                    />
                    @if($post->published_url)
                        <a href="{{ $post->published_url }}" target="_blank" rel="noopener noreferrer" class="link link-primary text-xs font-medium">
                            View Live Post
                        </a>
                    @endif
                    @if(in_array($post->status, ['failed', 'draft'], true))
                        <x-mary-button label="Queue" aria-label="Queue post {{ $post->external_id }}" wire:click="retry('{{ $post->external_id }}')" class="btn-xs btn-outline" />
                    @endif
                    <x-mary-button icon="o-trash" aria-label="Delete post {{ $post->external_id }}" wire:click="delete('{{ $post->external_id }}')" wire:confirm="Delete this scheduled post?" class="btn-xs btn-ghost text-error" />
                </div>
            @endscope
        </x-mary-table>
        @if($posts->isEmpty())
            <div class="py-10 text-center space-y-3 border-t border-base-200">
                <div class="font-semibold text-base">No scheduled posts in the queue yet</div>
                <p class="text-sm text-base-content/70 max-w-md mx-auto">
                    Mine recent prospect questions and objections to bulk-draft posts in your Dubstrata or Techfusion Automata brand voice, or compose one manually.
                </p>
                @can('create', \VentureDrake\LaravelCrm\Models\OutreachPost::class)
                    <div class="flex justify-center gap-2 pt-1">
                        <x-mary-button label="Bulk Draft with AI" link="{{ route('laravel-crm.outreach-posts.bulk-draft') }}" icon="o-sparkles" class="btn-primary text-white btn-sm" />
                        <x-mary-button label="Brand Voices" link="{{ route('laravel-crm.outreach-posts.brand-voices') }}" icon="o-adjustments-horizontal" class="btn-outline btn-sm" />
                    </div>
                @endcan
            </div>
        @endif
    </x-mary-card>

    <x-mary-modal wire:model="showPostModal" title="Post Details & Editor" subtitle="Inspect full copy, thread replies, and brand-voice status" box-class="max-w-3xl">
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="badge badge-sm badge-primary text-white uppercase">{{ $editPlatform }}</span>
                    <span class="badge badge-sm badge-ghost">{{ ucfirst($editStatus) }}</span>
                    @if($editLint['passed'])
                        <span class="badge badge-sm badge-success text-white">Voice &amp; IP Clean</span>
                    @else
                        <span class="badge badge-sm badge-error text-white">Lint Violation ({{ count($editLint['violations']) }})</span>
                    @endif
                </div>
                @if($editPublishedUrl)
                    <a href="{{ $editPublishedUrl }}" target="_blank" rel="noopener noreferrer" class="link link-primary font-medium">
                        View Live Post @if($editPublishedAt) ({{ $editPublishedAt }}) @endif
                    </a>
                @endif
            </div>

            @if($editLastErrorCode || $editLastErrorMessage)
                <div class="rounded-lg border border-error/40 bg-error/10 p-3 text-xs space-y-1">
                    <div class="font-semibold text-error">Last Worker Error: {{ $editLastErrorCode }}</div>
                    @if($editLastErrorMessage)
                        <div class="text-base-content/80">{{ $editLastErrorMessage }}</div>
                    @endif
                </div>
            @endif

            @if(count($editLint['violations']) > 0 || count($editLint['warnings']) > 0)
                <div class="rounded-lg border border-warning/40 bg-warning/10 p-3 text-xs space-y-1">
                    @foreach($editLint['violations'] as $violation)
                        <div class="text-error font-medium">Blocked: {{ $violation }}</div>
                    @endforeach
                    @foreach($editLint['warnings'] as $warning)
                        <div class="text-warning-content">Note: {{ $warning }}</div>
                    @endforeach
                </div>
            @endif

            @if($editPlatform === 'skool')
                <x-mary-input label="Post Title (Skool)" wire:model="editTitle" />
            @endif

            <x-mary-textarea
                label="{{ $editPlatform === 'x' ? 'Root Tweet Copy' : 'Full Post Copy' }}"
                wire:model="editBody"
                rows="8"
            />

            @if($editPlatform === 'x')
                <div class="rounded-lg border border-base-300 p-3 space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold">X Thread Replies ({{ count($editThreadItems) }})</span>
                        <x-mary-button label="Add Tweet" icon="o-plus" wire:click="addEditThreadItem" type="button" class="btn-xs btn-outline" />
                    </div>
                    @foreach($editThreadItems as $tIndex => $replyText)
                        <div class="flex gap-2 items-start" wire:key="edit-thread-{{ $tIndex }}">
                            <div class="flex-1">
                                <x-mary-textarea
                                    label="Tweet #{{ $tIndex + 2 }}"
                                    wire:model="editThreadItems.{{ $tIndex }}"
                                    rows="3"
                                />
                            </div>
                            <x-mary-button
                                icon="o-x-mark"
                                aria-label="Remove reply tweet {{ $tIndex + 2 }}"
                                wire:click="removeEditThreadItem({{ $tIndex }})"
                                type="button"
                                class="btn-xs btn-ghost text-error mt-7"
                            />
                        </div>
                    @endforeach
                </div>
            @endif

            @if(count($editMediaUrls) > 0)
                <div class="rounded-lg border border-base-300 p-3 text-xs space-y-1">
                    <div class="font-semibold">Attached Media ({{ count($editMediaUrls) }})</div>
                    @foreach($editMediaUrls as $mUrl)
                        <div class="truncate">
                            <a href="{{ $mUrl }}" target="_blank" rel="noopener noreferrer" class="link link-primary">{{ $mUrl }}</a>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="grid sm:grid-cols-2 gap-3">
                <x-mary-select label="Brand Persona" wire:model="editBrandPersona" :options="$brands" />
                <x-mary-input label="Account Key" wire:model="editAccountKey" />
                <x-mary-select
                    label="Status"
                    wire:model="editStatus"
                    :options="[
                        ['id' => 'draft', 'name' => 'Draft (Hold)'],
                        ['id' => 'scheduled', 'name' => 'Scheduled (Ready for Worker)'],
                    ]"
                />
                <x-mary-input label="Scheduled At" type="datetime-local" wire:model="editScheduledAt" />
            </div>

            @if(in_array($editPlatform, ['skool', 'facebook'], true))
                <x-mary-input label="Target URL" wire:model="editTargetUrl" />
            @endif
        </div>

        <x-slot:actions>
            <x-mary-button label="Save as Gold Example" wire:click="saveEditingAsGoldExample" class="btn-outline btn-sm" />
            <x-mary-button label="Close" @click="$wire.showPostModal = false" class="btn-ghost btn-sm" />
            <x-mary-button label="Save Changes" wire:click="saveEditedPost" class="btn-primary text-white btn-sm" spinner="saveEditedPost" />
        </x-slot:actions>
    </x-mary-modal>
</div>
