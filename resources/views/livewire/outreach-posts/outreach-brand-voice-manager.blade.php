<div class="crm-content">
    <x-mary-header title="Voice &amp; Content DNA" subtitle="Add your own posts, comments, and articles so Opportunities, Comment Copilot, and Content AI write in your voice" progress-indicator>
        <x-slot:actions>
            <x-mary-button label="Opportunities" link="{{ route('laravel-crm.opportunities.index') }}" icon="o-bolt" class="btn-outline" responsive />
            <x-mary-button label="Bulk Draft with AI" link="{{ route('laravel-crm.outreach-posts.bulk-draft') }}" icon="o-sparkles" class="btn-primary text-white" responsive />
            <x-mary-button label="Content Queue" link="{{ route('laravel-crm.outreach-posts.index') }}" icon="o-arrow-left" class="btn-outline" responsive />
        </x-slot:actions>
    </x-mary-header>

    <div class="grid lg:grid-cols-3 gap-6">
        <div class="space-y-5">
            <x-mary-card title="Voice Profile" class="border border-base-300">
                <div class="space-y-4">
                    <x-mary-select
                        label="Active Voice Profile"
                        wire:model.live="brand_persona"
                        :options="$brands"
                    />

                    <form wire:submit="createProfile" class="flex items-end gap-2 pt-1 border-t border-base-300/60">
                        <div class="flex-1">
                            <x-mary-input
                                label="New Custom Voice Profile"
                                placeholder="e.g. Founder Personal, Product Voice"
                                wire:model="new_profile_name"
                            />
                        </div>
                        <x-mary-button
                            label="Create"
                            type="submit"
                            icon="o-plus"
                            class="btn-outline btn-sm"
                            spinner="createProfile"
                        />
                    </form>

                    <div class="flex items-center justify-between text-xs rounded-lg border border-base-300 p-3 bg-base-200/50">
                        <span>Profile State</span>
                        <span class="badge badge-sm {{ $is_customized ? 'badge-primary text-white' : 'badge-ghost' }}">
                            {{ $is_customized ? 'Customised in DB' : 'Pre-seeded Default' }}
                        </span>
                    </div>

                    <x-mary-input
                        label="Display Name"
                        wire:model="display_name"
                    />

                    <div class="pt-2 space-y-2">
                        <x-mary-button
                            label="Save Voice Profile"
                            icon="o-check"
                            wire:click="save"
                            class="btn-primary text-white w-full"
                            spinner="save"
                        />
                        @if($is_customized)
                            <x-mary-button
                                label="Reset to Pre-Seeded Default"
                                icon="o-arrow-path"
                                wire:click="resetToDefaults"
                                wire:confirm="Restore this brand to the canonical pre-seeded voice defaults?"
                                class="btn-outline w-full"
                            />
                        @endif
                    </div>
                </div>
            </x-mary-card>

            <x-mary-card title="Guardrails & IP Shield" class="border border-base-300">
                <div class="space-y-4">
                    <x-mary-textarea
                        label="Banned Phrases / Anti-Slop (one per line)"
                        wire:model="banned_phrases_text"
                        rows="6"
                    />
                    <x-mary-textarea
                        label="IP-Shield Forbidden Terms (one per line)"
                        wire:model="ip_shield_terms_text"
                        rows="6"
                        hint="Any generated draft containing these terms is automatically blocked from auto-scheduling."
                    />
                </div>
            </x-mary-card>
        </div>

        <div class="lg:col-span-2 space-y-5">
            <x-mary-card title="Positioning, Verified Offers & Voice Rules" class="border border-base-300">
                <div class="space-y-4">
                    <x-mary-textarea
                        label="Positioning, Target Audience & Verified Offers"
                        wire:model="positioning"
                        rows="7"
                    />
                    <x-mary-textarea
                        label="Voice, Tone & Structural Mandates"
                        wire:model="voice_rules"
                        rows="7"
                    />
                </div>
            </x-mary-card>

            <x-mary-card title="Your Writing Samples (Voice Training)" class="border border-base-300">
                <div class="space-y-4">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs text-base-content/70">Paste real posts, comments, threads, or articles you wrote (max 10). The AI clones your sentence rhythm and tone without copying their topic.</span>
                        <x-mary-button label="Add Sample" icon="o-plus" wire:click="addGoldExampleSlot" class="btn-xs btn-outline shrink-0" />
                    </div>

                    @if (empty($gold_examples))
                        <div class="rounded-lg border border-dashed border-base-300 p-4 text-center text-xs text-base-content/60">
                            No writing samples added yet. Click <strong>Add Sample</strong> to paste your own content so Opportunities &amp; Comment Copilot learn your voice.
                        </div>
                    @endif

                    @foreach($gold_examples as $idx => $example)
                        <div class="space-y-1" wire:key="gold-example-{{ $idx }}">
                            <div class="flex items-center justify-between">
                                <label class="text-xs font-medium">Writing Sample #{{ $idx + 1 }}</label>
                                <x-mary-button
                                    icon="o-x-mark"
                                    aria-label="Remove writing sample {{ $idx + 1 }}"
                                    wire:click="removeGoldExampleSlot({{ $idx }})"
                                    class="btn-xs btn-ghost text-error"
                                />
                            </div>
                            <x-mary-textarea
                                wire:model="gold_examples.{{ $idx }}"
                                placeholder="Paste a real post, reply, or excerpt written in your natural voice..."
                                rows="4"
                            />
                        </div>
                    @endforeach
                </div>
            </x-mary-card>

            <x-mary-card title="Platform Adapters" class="border border-base-300">
                <div class="space-y-3">
                    @foreach($platforms as $key => $label)
                        <x-mary-textarea
                            label="{{ $label }} Guidelines"
                            wire:model="platform_guidelines.{{ $key }}"
                            rows="2"
                        />
                    @endforeach
                </div>
            </x-mary-card>
        </div>
    </div>
</div>
