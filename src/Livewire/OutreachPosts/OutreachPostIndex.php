<?php

namespace VentureDrake\LaravelCrm\Livewire\OutreachPosts;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Services\OutreachBrandVoiceService;
use VentureDrake\LaravelCrm\Services\OutreachPostBulkDrafterService;

class OutreachPostIndex extends Component
{
    use AuthorizesRequests;
    use Toast;
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public ?string $platform = '';

    #[Url]
    public ?string $status = '';

    #[Url]
    public ?string $brandPersona = '';

    #[Url]
    public array $sortBy = ['column' => 'scheduled_at', 'direction' => 'desc'];

    public bool $showPostModal = false;

    public ?string $editingExternalId = null;

    public string $editPlatform = LinkedinCampaign::PLATFORM_LINKEDIN;

    public string $editBrandPersona = LinkedinCampaign::PERSONA_DUBSTRATA;

    public string $editAccountKey = 'default';

    public ?string $editTargetUrl = null;

    public ?string $editTitle = null;

    public string $editBody = '';

    /** @var array<int, string> */
    public array $editThreadItems = [];

    /** @var array<int, string> */
    public array $editMediaUrls = [];

    public string $editStatus = OutreachPost::STATUS_DRAFT;

    public ?string $editScheduledAt = null;

    public ?string $editPublishedUrl = null;

    public ?string $editPublishedAt = null;

    public ?string $editLastErrorCode = null;

    public ?string $editLastErrorMessage = null;

    /** @var array{passed: bool, violations: array<int, string>, warnings: array<int, string>} */
    public array $editLint = ['passed' => true, 'violations' => [], 'warnings' => []];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPlatform(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedBrandPersona(): void
    {
        $this->resetPage();
    }

    public function platforms(): array
    {
        return [
            ['id' => LinkedinCampaign::PLATFORM_LINKEDIN, 'name' => 'LinkedIn'],
            ['id' => LinkedinCampaign::PLATFORM_SKOOL, 'name' => 'Skool'],
            ['id' => LinkedinCampaign::PLATFORM_X, 'name' => 'X'],
            ['id' => LinkedinCampaign::PLATFORM_INSTAGRAM, 'name' => 'Instagram'],
            ['id' => LinkedinCampaign::PLATFORM_FACEBOOK, 'name' => 'Facebook'],
        ];
    }

    public function statuses(): array
    {
        return [
            ['id' => OutreachPost::STATUS_DRAFT, 'name' => 'Draft'],
            ['id' => OutreachPost::STATUS_SCHEDULED, 'name' => 'Scheduled'],
            ['id' => OutreachPost::STATUS_LEASED, 'name' => 'Leased'],
            ['id' => OutreachPost::STATUS_PUBLISHED, 'name' => 'Published'],
            ['id' => OutreachPost::STATUS_FAILED, 'name' => 'Failed'],
        ];
    }

    public function brands(): array
    {
        return [
            ['id' => LinkedinCampaign::PERSONA_DUBSTRATA, 'name' => 'Dubstrata'],
            ['id' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA, 'name' => 'Techfusion Automata'],
        ];
    }

    public function headers(): array
    {
        return [
            ['key' => 'body', 'label' => 'Post'],
            ['key' => 'platform', 'label' => 'Platform'],
            ['key' => 'brand_persona', 'label' => 'Brand / Account'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'scheduled_at', 'label' => 'Scheduled'],
            ['key' => 'published_url', 'label' => 'Live URL'],
        ];
    }

    public function posts(): LengthAwarePaginator
    {
        return OutreachPost::query()
            ->when($this->search, fn (Builder $q) => $q->where(function (Builder $sub) {
                $sub->where('body', 'like', "%{$this->search}%")
                    ->orWhere('title', 'like', "%{$this->search}%")
                    ->orWhere('account_key', 'like', "%{$this->search}%")
                    ->orWhere('published_url', 'like', "%{$this->search}%");
            }))
            ->when($this->platform, fn (Builder $q) => $q->where('platform', $this->platform))
            ->when($this->status, fn (Builder $q) => $q->where('status', $this->status))
            ->when($this->brandPersona, fn (Builder $q) => $q->where('brand_persona', $this->brandPersona))
            ->orderBy(...array_values($this->sortBy))
            ->paginate(25);
    }

    /**
     * @return array{scheduled: int, leased: int, published_today: int, failed: int}
     */
    public function summary(): array
    {
        $startOfDay = now()->startOfDay();

        return [
            'scheduled' => OutreachPost::query()->where('status', OutreachPost::STATUS_SCHEDULED)->count(),
            'leased' => OutreachPost::query()->where('status', OutreachPost::STATUS_LEASED)->count(),
            'published_today' => OutreachPost::query()
                ->where('status', OutreachPost::STATUS_PUBLISHED)
                ->where('published_at', '>=', $startOfDay)
                ->count(),
            'failed' => OutreachPost::query()->where('status', OutreachPost::STATUS_FAILED)->count(),
        ];
    }

    public function openPost(string $externalId, OutreachBrandVoiceService $voiceService, OutreachPostBulkDrafterService $drafter): void
    {
        $post = OutreachPost::query()->where('external_id', $externalId)->firstOrFail();
        $this->authorize('view', $post);

        $this->editingExternalId = $post->external_id;
        $this->editPlatform = $post->effectivePlatform();
        $this->editBrandPersona = (string) ($post->brand_persona ?: LinkedinCampaign::PERSONA_DUBSTRATA);
        $this->editAccountKey = $post->effectiveAccountKey();
        $this->editTargetUrl = $post->target_url;
        $this->editTitle = $post->title;
        $this->editBody = (string) $post->body;
        $this->editThreadItems = is_array($post->thread_items) ? array_values($post->thread_items) : [];
        $this->editMediaUrls = is_array($post->media_urls) ? array_values($post->media_urls) : [];
        $this->editStatus = (string) $post->status;
        $this->editScheduledAt = $post->scheduled_at?->format('Y-m-d\TH:i');
        $this->editPublishedUrl = $post->published_url;
        $this->editPublishedAt = $post->published_at?->format('Y-m-d H:i');
        $this->editLastErrorCode = $post->last_error_code;
        $this->editLastErrorMessage = $post->last_error_message;

        $profile = $voiceService->getProfile($this->editBrandPersona, $this->currentTeamId());
        $this->editLint = $drafter->lintDraftPayload($this->editBody, $this->editThreadItems, $profile, $this->editPlatform);

        $this->showPostModal = true;
    }

    public function addEditThreadItem(): void
    {
        $this->editThreadItems[] = '';
    }

    public function removeEditThreadItem(int $index): void
    {
        unset($this->editThreadItems[$index]);
        $this->editThreadItems = array_values($this->editThreadItems);
    }

    public function saveEditedPost(OutreachBrandVoiceService $voiceService, OutreachPostBulkDrafterService $drafter): void
    {
        if (! $this->editingExternalId) {
            return;
        }

        $post = OutreachPost::query()->where('external_id', $this->editingExternalId)->firstOrFail();
        $this->authorize('update', $post);

        $validated = $this->validate([
            'editBrandPersona' => ['nullable', 'string', 'max:64'],
            'editAccountKey' => ['required', 'string', 'max:64'],
            'editTargetUrl' => ['nullable', 'url', 'max:2048'],
            'editTitle' => ['nullable', 'string', 'max:255'],
            'editBody' => ['required', 'string', 'min:1'],
            'editThreadItems' => ['nullable', 'array'],
            'editThreadItems.*' => ['nullable', 'string'],
            'editStatus' => ['required', 'string', Rule::in([OutreachPost::STATUS_DRAFT, OutreachPost::STATUS_SCHEDULED, OutreachPost::STATUS_FAILED, OutreachPost::STATUS_PUBLISHED, OutreachPost::STATUS_LEASED])],
            'editScheduledAt' => ['nullable', 'date'],
        ]);

        $cleanThreadItems = $this->editPlatform === LinkedinCampaign::PLATFORM_X
            ? array_values(array_filter(
                array_map(fn ($item) => trim((string) $item), $validated['editThreadItems'] ?? []),
                fn (string $item) => $item !== ''
            ))
            : [];

        $profile = $voiceService->getProfile($validated['editBrandPersona'] ?: $this->editBrandPersona, $this->currentTeamId());
        $this->editLint = $drafter->lintDraftPayload($validated['editBody'], $cleanThreadItems, $profile, $this->editPlatform);

        $nextStatus = $validated['editStatus'];
        $heldAsDraft = false;

        if ($nextStatus === OutreachPost::STATUS_SCHEDULED && ! $this->editLint['passed']) {
            $nextStatus = OutreachPost::STATUS_DRAFT;
            $this->editStatus = OutreachPost::STATUS_DRAFT;
            $heldAsDraft = true;
        }

        $scheduledAt = ! empty($validated['editScheduledAt'])
            ? Carbon::parse($validated['editScheduledAt'])->utc()
            : ($nextStatus === OutreachPost::STATUS_SCHEDULED ? now()->utc() : null);

        $post->forceFill([
            'brand_persona' => $validated['editBrandPersona'] ?: null,
            'account_key' => trim($validated['editAccountKey']) ?: 'default',
            'target_url' => $validated['editTargetUrl'] ?: null,
            'title' => $this->editPlatform === LinkedinCampaign::PLATFORM_SKOOL ? ($validated['editTitle'] ?: null) : null,
            'body' => $validated['editBody'],
            'thread_items' => count($cleanThreadItems) > 0 ? $cleanThreadItems : null,
            'status' => $nextStatus,
            'scheduled_at' => $scheduledAt,
        ])->save();

        if ($heldAsDraft) {
            $this->warning('Post saved as Draft — resolve the voice/IP-shield violation before scheduling.');

            return;
        }

        $this->showPostModal = false;
        $this->success('Post updated.');
    }

    public function saveEditingAsGoldExample(OutreachBrandVoiceService $voiceService): void
    {
        if (! $this->editingExternalId) {
            return;
        }

        $post = OutreachPost::query()->where('external_id', $this->editingExternalId)->firstOrFail();
        $this->authorize('update', $post);

        $cleanBody = trim($this->editBody);
        if ($cleanBody === '') {
            return;
        }

        $voiceService->addGoldExample($this->editBrandPersona, $cleanBody, $this->currentTeamId());
        $this->success('Saved post copy as a gold voice example.');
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

    public function retry(string $externalId): void
    {
        $post = OutreachPost::query()->where('external_id', $externalId)->firstOrFail();
        $this->authorize('update', $post);

        $post->forceFill([
            'status' => OutreachPost::STATUS_SCHEDULED,
            'scheduled_at' => now(),
            'attempt_count' => 0,
            'lease_token' => null,
            'leased_at' => null,
            'lease_expires_at' => null,
            'worker_id' => null,
            'last_error_code' => null,
            'last_error_message' => null,
        ])->save();

        $this->success('Post re-queued for immediate publishing.');
    }

    public function delete(string $externalId): void
    {
        $post = OutreachPost::query()->where('external_id', $externalId)->firstOrFail();
        $this->authorize('delete', $post);

        $post->delete();
        $this->success('Scheduled post deleted.');
    }

    public function render()
    {
        return view('laravel-crm::livewire.outreach-posts.outreach-post-index', [
            'posts' => $this->posts(),
            'headers' => $this->headers(),
            'platforms' => $this->platforms(),
            'statuses' => $this->statuses(),
            'brands' => $this->brands(),
            'summary' => $this->summary(),
        ]);
    }
}
