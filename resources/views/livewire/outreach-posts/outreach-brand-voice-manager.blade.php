<div class="crm-content">
    <x-mary-header title="Brand Voice Profiles" subtitle="Pre-seeded from local sales motions, marketing skills, and IP-shield standards" progress-indicator>
        <x-slot:actions>
            <x-mary-button label="Bulk Draft with AI" link="{{ route('laravel-crm.outreach-posts.bulk-draft') }}" icon="o-sparkles" class="btn-primary text-white" responsive />
            <x-mary-button label="Back to Queue" link="{{ route('laravel-crm.outreach-posts.index') }}" icon="o-arrow-left" class="btn-outline" responsive />
        </x-slot:actions>
    </x-mary-header>

    <div class="grid lg:grid-cols-3 gap-6">
        <div class="space-y-5">
            <x-mary-card title="Select Brand" class="border border-base-300">
                <div class="space-y-4">
                    <x-mary-select
                        label="Brand Persona"
                        wire:model.live="brand_persona"
                        :options="$brands"
                    />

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

            <x-mary-card title="Gold Standard Voice Examples" class="border border-base-300">
                <div class="space-y-4">
                    <div class="flex items-center justify-between">
                        <span class="text-xs text-base-content/70">Real posts the LLM uses as few-shot cadence anchors (max 10).</span>
                        <x-mary-button label="Add Example" icon="o-plus" wire:click="addGoldExampleSlot" class="btn-xs btn-outline" />
                    </div>

                    @foreach($gold_examples as $idx => $example)
                        <div class="space-y-1" wire:key="gold-example-{{ $idx }}">
                            <div class="flex items-center justify-between">
                                <label class="text-xs font-medium">Gold Example #{{ $idx + 1 }}</label>
                                <x-mary-button
                                    icon="o-x-mark"
                                    aria-label="Remove gold example {{ $idx + 1 }}"
                                    wire:click="removeGoldExampleSlot({{ $idx }})"
                                    class="btn-xs btn-ghost text-error"
                                />
                            </div>
                            <x-mary-textarea
                                wire:model="gold_examples.{{ $idx }}"
                                rows="5"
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
