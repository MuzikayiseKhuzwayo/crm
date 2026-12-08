<?php

namespace VentureDrake\LaravelCrm\Livewire\OutreachPosts;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Services\OutreachBrandVoiceService;
use VentureDrake\LaravelCrm\Services\OutreachPostBulkDrafterService;

class OutreachPostBulkDraft extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $brand_persona = LinkedinCampaign::PERSONA_DUBSTRATA;

    /** @var array<int, string> */
    public array $platforms = [
        LinkedinCampaign::PLATFORM_LINKEDIN,
        LinkedinCampaign::PLATFORM_X,
    ];

    public int $count = 4;

    public int $days = 30;

    /** @var array<int, string> */
    public array $intents = [
        OutreachReplyDraft::INTENT_QUESTION,
        OutreachReplyDraft::INTENT_OBJECTION,
        OutreachReplyDraft::INTENT_INTERESTED,
        OutreachReplyDraft::INTENT_REFERRAL,
    ];

    public string $topic_hint = '';

    public string $account_key = 'default';

    public ?string $target_url = null;

    public string $save_status = OutreachPost::STATUS_DRAFT;

    public ?string $start_at = null;

    public int $spacing_hours = 24;

    /** @var array<int, array<string, mixed>> */
    public array $generated_drafts = [];

    public ?string $last_source = null;

    public ?string $last_provider = null;

    public ?string $last_model = null;

    public int $last_signals_used = 0;

    public int $last_voice_samples_used = 0;

    public function mount(): void
    {
        $this->start_at = now()->addHours(2)->format('Y-m-d\TH:i');
    }

    public function availablePlatforms(): array
    {
        return [
            ['id' => LinkedinCampaign::PLATFORM_LINKEDIN, 'name' => 'LinkedIn'],
            ['id' => LinkedinCampaign::PLATFORM_X, 'name' => 'X (Twitter)'],
            ['id' => LinkedinCampaign::PLATFORM_SKOOL, 'name' => 'Skool'],
            ['id' => LinkedinCampaign::PLATFORM_INSTAGRAM, 'name' => 'Instagram'],
            ['id' => LinkedinCampaign::PLATFORM_FACEBOOK, 'name' => 'Facebook'],
        ];
    }

    public function availableIntents(): array
    {
        return [
            ['id' => OutreachReplyDraft::INTENT_QUESTION, 'name' => 'Questions'],
            ['id' => OutreachReplyDraft::INTENT_OBJECTION, 'name' => 'Objections'],
            ['id' => OutreachReplyDraft::INTENT_INTERESTED, 'name' => 'Interested'],
            ['id' => OutreachReplyDraft::INTENT_REFERRAL, 'name' => 'Referrals'],
        ];
    }

    public function brands(): array
    {
        return [
            ['id' => LinkedinCampaign::PERSONA_DUBSTRATA, 'name' => 'Dubstrata'],
            ['id' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA, 'name' => 'Techfusion Automata'],
        ];
    }

    public function generate(OutreachPostBulkDrafterService $drafter): void
    {
        $this->authorize('create', OutreachPost::class);

        $this->validate([
            'brand_persona' => ['required', 'string', 'max:64'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => ['required', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'count' => ['required', 'integer', 'min:1', 'max:'.OutreachPostBulkDrafterService::MAX_BATCH_COUNT],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'intents' => ['nullable', 'array'],
            'topic_hint' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $drafter->generateDraftBatch([
            'brand_persona' => $this->brand_persona,
            'platforms' => $this->platforms,
            'count' => $this->count,
            'days' => $this->days,
            'intents' => $this->intents,
            'topic_hint' => $this->topic_hint,
        ], $this->currentTeamId());

        $this->generated_drafts = $result['drafts'];
        $this->last_source = $result['source'];
        $this->last_provider = $result['provider'];
        $this->last_model = $result['model'];
        $this->last_signals_used = (int) $result['signals_used'];
        $this->last_voice_samples_used = (int) $result['voice_samples_used'];

        $label = $this->last_source === 'live'
            ? 'Generated '.count($this->generated_drafts).' drafts via '.$this->last_provider.' ('.$this->last_model.').'
            : 'Generated '.count($this->generated_drafts).' deterministic brand-voice drafts (LLM offline/fallback).';

        $this->success($label);
    }

    public function relintDraft(int $index, OutreachBrandVoiceService $voiceService, OutreachPostBulkDrafterService $drafter): void
    {
        $this->authorize('create', OutreachPost::class);

        if (! isset($this->generated_drafts[$index])) {
            return;
        }

        $profile = $voiceService->getProfile($this->brand_persona, $this->currentTeamId());
        $draft = $this->generated_drafts[$index];

        $this->generated_drafts[$index]['lint'] = $drafter->lintDraftPayload(
            (string) ($draft['body'] ?? ''),
            is_array($draft['thread_items'] ?? null) ? $draft['thread_items'] : [],
            $profile,
            (string) ($draft['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN)
        );
    }

    public function removeDraft(int $index): void
    {
        unset($this->generated_drafts[$index]);
        $this->generated_drafts = array_values($this->generated_drafts);
    }

    public function saveDraftAsGoldExample(int $index, OutreachBrandVoiceService $voiceService): void
    {
        $this->authorize('create', OutreachPost::class);

        $body = trim((string) ($this->generated_drafts[$index]['body'] ?? ''));
        if ($body === '') {
            return;
        }

        $voiceService->addGoldExample($this->brand_persona, $body, $this->currentTeamId());
        $this->success('Saved post copy as a gold voice example for future batches.');
    }

    public function saveSelected(OutreachPostBulkDrafterService $drafter)
    {
        $this->authorize('create', OutreachPost::class);

        $this->validate([
            'account_key' => ['required', 'string', 'max:64'],
            'target_url' => ['nullable', 'url', 'max:2048'],
            'save_status' => ['required', 'string', Rule::in([OutreachPost::STATUS_DRAFT, OutreachPost::STATUS_SCHEDULED])],
            'start_at' => ['nullable', 'date'],
            'spacing_hours' => ['required', 'integer', 'min:1', 'max:168'],
        ]);

        $result = $drafter->saveDraftsToQueue($this->generated_drafts, [
            'brand_persona' => $this->brand_persona,
            'account_key' => $this->account_key,
            'target_url' => $this->target_url,
            'status' => $this->save_status,
            'start_at' => $this->start_at,
            'spacing_hours' => $this->spacing_hours,
        ], $this->currentTeamId());

        if ($result['saved'] === 0) {
            $this->warning('Select at least one non-empty draft to save.');

            return null;
        }

        $message = $result['saved'].' post(s) saved to the queue.';
        if ($result['forced_to_draft'] > 0) {
            $message .= ' '.$result['forced_to_draft'].' held as Draft due to voice/IP-shield lint violations.';
        }

        $this->success($message, redirectTo: route('laravel-crm.outreach-posts.index'));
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

    public function render(OutreachPostBulkDrafterService $drafter, OutreachBrandVoiceService $voiceService)
    {
        $teamId = $this->currentTeamId();
        $previewContext = $drafter->gatherConversationSignals(
            $this->brand_persona,
            $this->days,
            $this->intents,
            25,
            $teamId
        );
        $activeProfile = $voiceService->getProfile($this->brand_persona, $teamId);

        return view('laravel-crm::livewire.outreach-posts.outreach-post-bulk-draft', [
            'availablePlatforms' => $this->availablePlatforms(),
            'availableIntents' => $this->availableIntents(),
            'brands' => $this->brands(),
            'signalCounts' => $previewContext['counts'],
            'activeProfile' => $activeProfile,
        ]);
    }
}
