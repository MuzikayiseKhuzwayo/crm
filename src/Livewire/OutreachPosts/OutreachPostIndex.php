<?php

namespace VentureDrake\LaravelCrm\Livewire\OutreachPosts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;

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
