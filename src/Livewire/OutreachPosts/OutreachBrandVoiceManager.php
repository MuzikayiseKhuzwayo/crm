<?php

namespace VentureDrake\LaravelCrm\Livewire\OutreachPosts;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Str;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Services\OutreachBrandVoiceService;

class OutreachBrandVoiceManager extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $brand_persona = LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA;

    public string $new_profile_name = '';

    public string $display_name = '';

    public string $positioning = '';

    public string $voice_rules = '';

    public string $banned_phrases_text = '';

    public string $ip_shield_terms_text = '';

    /** @var array<int, string> */
    public array $gold_examples = [];

    /** @var array<string, string> */
    public array $platform_guidelines = [];

    public bool $is_customized = false;

    public function mount(OutreachBrandVoiceService $voiceService): void
    {
        $this->loadProfile($voiceService);
    }

    public function updatedBrandPersona(OutreachBrandVoiceService $voiceService): void
    {
        $this->loadProfile($voiceService);
    }

    protected function loadProfile(OutreachBrandVoiceService $voiceService): void
    {
        $profile = $voiceService->getProfile($this->brand_persona, $this->currentTeamId());

        $this->display_name = (string) ($profile['display_name'] ?? '');
        $this->positioning = (string) ($profile['positioning'] ?? '');
        $this->voice_rules = (string) ($profile['voice_rules'] ?? '');
        $this->banned_phrases_text = implode("\n", $profile['banned_phrases'] ?? []);
        $this->ip_shield_terms_text = implode("\n", $profile['ip_shield_terms'] ?? []);
        $this->gold_examples = array_values($profile['gold_examples'] ?? []);
        $this->platform_guidelines = is_array($profile['platform_guidelines'] ?? null)
            ? $profile['platform_guidelines']
            : [];
        $this->is_customized = (bool) ($profile['is_customized'] ?? false);
    }

    public function addGoldExampleSlot(): void
    {
        $this->authorize('create', OutreachPost::class);

        if (count($this->gold_examples) < OutreachBrandVoiceService::MAX_GOLD_EXAMPLES) {
            $this->gold_examples[] = '';
        }
    }

    public function removeGoldExampleSlot(int $index): void
    {
        unset($this->gold_examples[$index]);
        $this->gold_examples = array_values($this->gold_examples);
    }

    public function save(OutreachBrandVoiceService $voiceService): void
    {
        $this->authorize('create', OutreachPost::class);

        $this->validate([
            'brand_persona' => ['required', 'string', 'max:64'],
            'display_name' => ['required', 'string', 'max:120'],
            'positioning' => ['required', 'string', 'min:10'],
            'voice_rules' => ['required', 'string', 'min:10'],
            'banned_phrases_text' => ['nullable', 'string'],
            'ip_shield_terms_text' => ['nullable', 'string'],
            'gold_examples' => ['nullable', 'array', 'max:'.OutreachBrandVoiceService::MAX_GOLD_EXAMPLES],
            'gold_examples.*' => ['nullable', 'string'],
            'platform_guidelines' => ['nullable', 'array'],
        ]);

        $voiceService->saveProfile($this->brand_persona, [
            'display_name' => $this->display_name,
            'positioning' => $this->positioning,
            'voice_rules' => $this->voice_rules,
            'banned_phrases' => $this->banned_phrases_text,
            'ip_shield_terms' => $this->ip_shield_terms_text,
            'gold_examples' => $this->gold_examples,
            'platform_guidelines' => $this->platform_guidelines,
        ], $this->currentTeamId());

        $this->loadProfile($voiceService);
        $this->success($this->display_name.' brand voice profile saved.');
    }

    public function resetToDefaults(OutreachBrandVoiceService $voiceService): void
    {
        $this->authorize('create', OutreachPost::class);

        $voiceService->resetProfile($this->brand_persona, $this->currentTeamId());
        $this->loadProfile($voiceService);
        $this->success($this->display_name.' restored to pre-seeded canonical voice defaults.');
    }

    public function createProfile(OutreachBrandVoiceService $voiceService): void
    {
        $this->authorize('create', OutreachPost::class);

        $this->validate([
            'new_profile_name' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $name = trim($this->new_profile_name);
        $slug = mb_substr(Str::slug($name, '_'), 0, 64, 'UTF-8');
        if ($slug === '') {
            $this->error('Enter a valid voice profile name.');

            return;
        }

        $defaults = $voiceService->defaultCustomProfile($slug, $name);
        $voiceService->saveProfile($slug, $defaults, $this->currentTeamId());

        $this->brand_persona = $slug;
        $this->new_profile_name = '';
        $this->loadProfile($voiceService);
        $this->success("Created \"{$name}\" voice profile. Paste your writing samples below to train the AI.");
    }

    protected function brands(): array
    {
        return app(OutreachBrandVoiceService::class)->listProfilesForWorkspace($this->currentTeamId());
    }

    protected function currentTeamId(): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $user = auth()->user();
        $teamId = $user?->currentTeam?->id ?? $user?->current_team_id ?? null;

        return $teamId !== null ? (int) $teamId : null;
    }

    public function render()
    {
        return view('laravel-crm::livewire.outreach-posts.outreach-brand-voice-manager', [
            'brands' => $this->brands(),
            'platforms' => [
                LinkedinCampaign::PLATFORM_LINKEDIN => 'LinkedIn',
                LinkedinCampaign::PLATFORM_X => 'X (Twitter)',
                LinkedinCampaign::PLATFORM_SKOOL => 'Skool',
                LinkedinCampaign::PLATFORM_INSTAGRAM => 'Instagram',
                LinkedinCampaign::PLATFORM_FACEBOOK => 'Facebook',
            ],
        ]);
    }
}
