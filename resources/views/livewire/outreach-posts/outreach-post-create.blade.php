<div class="crm-content">
    <x-mary-header title="Schedule Native Post" subtitle="Compose once, publish across platforms via logged-in worker" progress-indicator>
        <x-slot:actions>
            <x-mary-button label="Back to Queue" link="{{ route('laravel-crm.outreach-posts.index') }}" icon="o-arrow-left" class="btn-outline" />
        </x-slot:actions>
    </x-mary-header>

    <form wire:submit="save" class="grid lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 space-y-5">
            <x-mary-card title="Post Content" shadow>
                <div class="space-y-4">
                    @if(in_array('skool', $platforms, true))
                        <x-mary-input
                            label="Post Title (Skool)"
                            wire:model="title"
                            placeholder="e.g. How we automated 40+ outbound workflows..."
                        />
                    @endif

                    <x-mary-textarea
                        label="Body / Caption / First Tweet"
                        wire:model="body"
                        rows="6"
                        placeholder="Write your native post copy..."
                        required
                    />

                    @if(in_array('x', $platforms, true))
                        <div class="border border-base-300 rounded-lg p-4 space-y-3">
                            <div class="flex items-center justify-between">
                                <span class="font-medium text-sm">X Thread Replies (Optional)</span>
                                <x-mary-button label="Add Tweet" icon="o-plus" wire:click="addThreadItem" type="button" class="btn-xs btn-outline" />
                            </div>
                            @foreach($thread_items as $index => $item)
                                <div class="flex gap-2 items-start" wire:key="thread-item-{{ $index }}">
                                    <div class="flex-1">
                                        <x-mary-textarea
                                            label="Tweet #{{ $index + 2 }}"
                                            wire:model="thread_items.{{ $index }}"
                                            rows="3"
                                            placeholder="Follow-up tweet in thread..."
                                        />
                                    </div>
                                    <x-mary-button
                                        icon="o-x-mark"
                                        wire:click="removeThreadItem({{ $index }})"
                                        type="button"
                                        class="btn-sm btn-ghost text-error mt-7"
                                    />
                                </div>
                            @endforeach
                        </div>
                    @endif

                    <div class="grid sm:grid-cols-2 gap-4">
                        <div>
                            <label class="label"><span class="label-text font-medium">Upload Media (Images / Video)</span></label>
                            <input
                                type="file"
                                wire:model="media_uploads"
                                multiple
                                accept="image/*,video/mp4,video/quicktime"
                                class="file-input file-input-bordered w-full"
                            />
                            @error('media_uploads.*')
                                <div class="text-error text-xs mt-1">{{ $message }}</div>
                            @enderror
                        </div>
                        <x-mary-textarea
                            label="Or External Media URLs (one per line)"
                            wire:model="media_urls_text"
                            rows="3"
                            placeholder="https://cdn.example.com/slide-1.png"
                        />
                    </div>
                </div>
            </x-mary-card>
        </div>

        <div class="space-y-5">
            <x-mary-card title="Targeting & Schedule" shadow>
                <div class="space-y-4">
                    <div>
                        <label class="label"><span class="label-text font-medium">Target Platforms</span></label>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach($availablePlatforms as $p)
                                <label class="flex items-center gap-2 p-2 rounded border border-base-300 cursor-pointer">
                                    <input type="checkbox" wire:model.live="platforms" value="{{ $p['id'] }}" class="checkbox checkbox-sm checkbox-primary" />
                                    <span class="text-sm">{{ $p['name'] }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('platforms')
                            <div class="text-error text-xs mt-1">{{ $message }}</div>
                        @enderror
                    </div>

                    <x-mary-select
                        label="Brand Persona"
                        wire:model="brand_persona"
                        :options="$brands"
                    />

                    <x-mary-input
                        label="Account Key"
                        wire:model="account_key"
                        placeholder="default"
                        hint="Matches worker account_key for daily post cap isolation"
                    />

                    <x-mary-input
                        label="Target URL (Skool Community or Facebook Page)"
                        wire:model="target_url"
                        placeholder="https://www.skool.com/your-community"
                    />

                    <x-mary-input
                        label="Scheduled At"
                        type="datetime-local"
                        wire:model="scheduled_at"
                    />

                    <x-mary-select
                        label="Initial Status"
                        wire:model="status"
                        :options="[
                            ['id' => 'scheduled', 'name' => 'Scheduled (Ready for Worker)'],
                            ['id' => 'draft', 'name' => 'Draft (Hold)'],
                        ]"
                    />

                    <div class="pt-2">
                        <x-mary-button label="Queue Post(s)" type="submit" icon="o-paper-airplane" class="btn-primary text-white w-full" spinner="save" />
                    </div>
                </div>
            </x-mary-card>
        </div>
    </form>
</div>
