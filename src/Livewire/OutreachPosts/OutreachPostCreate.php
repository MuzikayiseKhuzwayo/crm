<?php

namespace VentureDrake\LaravelCrm\Livewire\OutreachPosts;

use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;

class OutreachPostCreate extends Component
{
    use AuthorizesRequests;
    use Toast;
    use WithFileUploads;

    /** @var array<int, string> */
    public array $platforms = [LinkedinCampaign::PLATFORM_LINKEDIN];

    public string $account_key = 'default';

    public string $brand_persona = LinkedinCampaign::PERSONA_DUBSTRATA;

    public ?string $target_url = null;

    public ?string $title = null;

    public string $body = '';

    /** @var array<int, string> */
    public array $thread_items = [];

    /** @var array<int, mixed> */
    public array $media_uploads = [];

    public string $media_urls_text = '';

    public string $status = OutreachPost::STATUS_SCHEDULED;

    public ?string $scheduled_at = null;

    public function mount(): void
    {
        $this->scheduled_at = now()->addMinutes(15)->format('Y-m-d\TH:i');
    }

    public function addThreadItem(): void
    {
        $this->thread_items[] = '';
    }

    public function removeThreadItem(int $index): void
    {
        unset($this->thread_items[$index]);
        $this->thread_items = array_values($this->thread_items);
    }

    public function availablePlatforms(): array
    {
        return [
            ['id' => LinkedinCampaign::PLATFORM_LINKEDIN, 'name' => 'LinkedIn'],
            ['id' => LinkedinCampaign::PLATFORM_SKOOL, 'name' => 'Skool'],
            ['id' => LinkedinCampaign::PLATFORM_X, 'name' => 'X (Twitter)'],
            ['id' => LinkedinCampaign::PLATFORM_INSTAGRAM, 'name' => 'Instagram'],
            ['id' => LinkedinCampaign::PLATFORM_FACEBOOK, 'name' => 'Facebook'],
        ];
    }

    public function brands(): array
    {
        return [
            ['id' => LinkedinCampaign::PERSONA_DUBSTRATA, 'name' => 'Dubstrata'],
            ['id' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA, 'name' => 'Techfusion Automata'],
        ];
    }

    public function save()
    {
        $this->authorize('create', OutreachPost::class);

        $validated = $this->validate([
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => ['required', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'account_key' => ['required', 'string', 'max:64'],
            'brand_persona' => ['nullable', 'string', 'max:64'],
            'target_url' => ['nullable', 'url', 'max:2048'],
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'min:1'],
            'thread_items' => ['nullable', 'array'],
            'thread_items.*' => ['nullable', 'string'],
            'media_uploads' => ['nullable', 'array', 'max:10'],
            'media_uploads.*' => ['file', 'max:20480', 'mimes:jpg,jpeg,png,gif,webp,mp4,mov'],
            'media_urls_text' => ['nullable', 'string'],
            'status' => ['required', 'string', Rule::in([OutreachPost::STATUS_DRAFT, OutreachPost::STATUS_SCHEDULED])],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        $mediaUrls = $this->resolveMediaUrls();
        $cleanThreadItems = array_values(array_filter(
            array_map(fn ($item) => trim((string) $item), $validated['thread_items'] ?? []),
            fn (string $item) => $item !== ''
        ));

        $scheduledAt = ! empty($validated['scheduled_at'])
            ? Carbon::parse($validated['scheduled_at'])->utc()
            : ($validated['status'] === OutreachPost::STATUS_SCHEDULED ? now() : null);

        $createdCount = 0;
        foreach (array_values(array_unique($validated['platforms'])) as $platform) {
            OutreachPost::create([
                'platform' => $platform,
                'account_key' => trim($validated['account_key']) ?: 'default',
                'brand_persona' => $validated['brand_persona'] ?: null,
                'target_url' => $validated['target_url'] ?: null,
                'title' => $platform === LinkedinCampaign::PLATFORM_SKOOL ? ($validated['title'] ?: null) : null,
                'body' => $validated['body'],
                'thread_items' => ($platform === LinkedinCampaign::PLATFORM_X && count($cleanThreadItems) > 0)
                    ? $cleanThreadItems
                    : null,
                'media_urls' => count($mediaUrls) > 0 ? $mediaUrls : null,
                'status' => $validated['status'],
                'scheduled_at' => $scheduledAt,
            ]);
            $createdCount++;
        }

        $this->success(
            $createdCount === 1
                ? 'Post saved to outreach queue.'
                : "{$createdCount} platform posts queued.",
            redirectTo: route('laravel-crm.outreach-posts.index')
        );
    }

    /**
     * @return array<int, string>
     */
    protected function resolveMediaUrls(): array
    {
        $urls = [];
        $disk = (string) config('laravel-crm.outreach_posts.media_disk', 'public');
        $directory = trim((string) config('laravel-crm.outreach_posts.media_directory', 'laravel-crm/outreach-posts'), '/');

        foreach ($this->media_uploads as $file) {
            if ($file && method_exists($file, 'store')) {
                $path = $file->store($directory, $disk);
                if ($path) {
                    $urls[] = Storage::disk($disk)->url($path);
                }
            }
        }

        if (trim($this->media_urls_text) !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $this->media_urls_text) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '' && filter_var($line, FILTER_VALIDATE_URL)) {
                    $urls[] = $line;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    public function render()
    {
        return view('laravel-crm::livewire.outreach-posts.outreach-post-create', [
            'availablePlatforms' => $this->availablePlatforms(),
            'brands' => $this->brands(),
        ]);
    }
}
