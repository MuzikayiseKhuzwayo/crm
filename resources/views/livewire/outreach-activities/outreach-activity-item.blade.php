@php
    $isLead = $outreachactivity->actor === \VentureDrake\LaravelCrm\Models\OutreachActivity::ACTOR_LEAD;
    $directionBadgeClass = $isLead
        ? 'badge-info text-white'
        : 'badge-primary text-white';
    $actorLabel = $isLead ? 'Lead (Inbound)' : 'You (Outbound)';
    $campaignName = $outreachactivity->campaign?->name ?? ($outreachactivity->metadata['campaign_name'] ?? null);
    $precision = $outreachactivity->metadata['timestamp_precision'] ?? null;
@endphp

<div class="rounded-lg border border-base-300 bg-base-100 p-3 text-sm space-y-2">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="badge badge-xs {{ $directionBadgeClass }} font-semibold">
                {{ $actorLabel }}
            </span>
            <span class="badge badge-xs badge-outline font-semibold">
                {{ $outreachactivity->platformLabel() }}
            </span>
            <span class="badge badge-xs badge-ghost font-medium">
                {{ $outreachactivity->activityTypeLabel() }}
            </span>
            @if($campaignName)
                <span class="text-xs text-base-content/70">
                    &middot; {{ $campaignName }}@if($outreachactivity->step) (Step {{ $outreachactivity->step }})@endif
                </span>
            @endif
        </div>

        <div class="flex items-center gap-2 text-xs text-base-content/60 tabular-nums">
            @if($outreachactivity->occurred_at)
                <span title="{{ $outreachactivity->occurred_at->toIso8601String() }}">
                    {{ $outreachactivity->occurred_at->format('M d, Y h:i A') }}
                    @if($precision === 'estimated')
                        <span class="opacity-70">(est.)</span>
                    @endif
                </span>
            @endif
            @if($outreachactivity->thread_url)
                <a href="{{ $outreachactivity->thread_url }}" target="_blank" rel="noopener noreferrer" class="link link-primary text-xs">
                    Open thread
                </a>
            @endif
        </div>
    </div>

    @if($outreachactivity->body)
        <div class="whitespace-pre-line text-sm text-base-content leading-relaxed bg-base-200/50 rounded-md px-3 py-2">
            {{ $outreachactivity->body }}
        </div>
    @endif
</div>
