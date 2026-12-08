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
                    @if($post->title)
                        <div class="font-semibold text-sm truncate">{{ $post->title }}</div>
                    @endif
                    <div class="text-sm text-base-content/80 line-clamp-2">{{ \Illuminate\Support\Str::limit($post->body, 140) }}</div>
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
                    @if($post->published_url)
                        <a href="{{ $post->published_url }}" target="_blank" rel="noopener noreferrer" class="link link-primary text-xs font-medium">
                            View Live Post
                        </a>
                    @else
                        <span class="text-xs text-base-content/40">—</span>
                    @endif
                    @if(in_array($post->status, ['failed', 'draft'], true))
                        <x-mary-button label="Queue" wire:click="retry('{{ $post->external_id }}')" class="btn-xs btn-outline" />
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
</div>
