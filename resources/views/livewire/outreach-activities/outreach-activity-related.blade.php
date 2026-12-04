<div class="space-y-4">
    <div class="flex flex-wrap items-center gap-3">
        <select wire:model.live="platformFilter" class="select select-bordered select-xs">
            <option value="">All Platforms</option>
            <option value="linkedin">LinkedIn</option>
            <option value="x">X</option>
            <option value="instagram">Instagram</option>
            <option value="facebook">Facebook</option>
            <option value="skool">Skool</option>
        </select>

        <select wire:model.live="actorFilter" class="select select-bordered select-xs">
            <option value="">All Actors (You &amp; Lead)</option>
            <option value="user">You (Outbound)</option>
            <option value="lead">Lead (Inbound)</option>
        </select>
    </div>

    <div class="space-y-3">
        @forelse($this->outreachActivities as $item)
            <livewire:crm-outreachactivity-item
                :outreachactivity="$item"
                :related="true"
                :key="'related-oa-' . $item->id"
            />
        @empty
            <div class="p-6 text-center text-base-content/60 text-sm border border-dashed border-base-300 rounded-lg">
                No outreach conversation activity recorded yet.
            </div>
        @endforelse
    </div>
</div>
