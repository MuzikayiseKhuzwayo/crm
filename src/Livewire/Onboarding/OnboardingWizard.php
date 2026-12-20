<?php

namespace VentureDrake\LaravelCrm\Livewire\Onboarding;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Onboarding\DomainCrawlService;
use VentureDrake\LaravelCrm\Services\Onboarding\IcpProfileService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

class OnboardingWizard extends Component
{
    use AuthorizesRequests;
    use Toast;
    use WithFileUploads;

    public int $step = 1;

    public int $walkthroughStop = 0;

    public string $domain = '';

    public string $themePreset = WorkspaceProfile::PRESET_OBSIDIAN;

    public string $icpText = '';

    /** @var array<int, mixed> */
    public array $icpFiles = [];

    /** @var array<string, array{enabled: bool, handle: string}> */
    public array $channels = [];

    public ?int $profileId = null;

    public const AVAILABLE_CHANNELS = [
        'linkedin' => ['label' => 'LinkedIn', 'placeholder' => 'linkedin.com/in/your-handle'],
        'x' => ['label' => 'X (Twitter)', 'placeholder' => '@yourhandle'],
        'youtube' => ['label' => 'YouTube', 'placeholder' => '@yourchannel'],
        'instagram' => ['label' => 'Instagram', 'placeholder' => '@yourhandle'],
        'facebook' => ['label' => 'Facebook', 'placeholder' => 'facebook.com/yourpage'],
        'reddit' => ['label' => 'Reddit', 'placeholder' => 'u/yourhandle'],
        'skool' => ['label' => 'Skool', 'placeholder' => 'skool.com/your-community'],
    ];

    public function mount(): void
    {
        $profile = WorkspaceProfile::forCurrentWorkspace();
        $this->profileId = $profile->id;
        $this->step = max(1, min(5, (int) ($profile->onboarding_step ?: 1)));
        $this->domain = (string) ($profile->domain ?? '');
        $brandKit = $profile->resolvedBrandKit();
        $this->themePreset = $brandKit['theme_preset'];
        $this->icpText = (string) ($profile->icp_raw_text ?? '');

        $savedChannels = collect($profile->selected_channels_json ?? [])->keyBy('platform');
        foreach (self::AVAILABLE_CHANNELS as $key => $meta) {
            $saved = $savedChannels->get($key);
            $this->channels[$key] = [
                'enabled' => $saved !== null,
                'handle' => (string) ($saved['handle'] ?? ''),
            ];
        }
    }

    public function goToStep(int $target): void
    {
        $this->authorize('update', Setting::class);

        $this->step = max(1, min(5, $target));
        $this->profile()->update(['onboarding_step' => $this->step]);
    }

    public function saveDomainStep(): void
    {
        $this->authorize('update', Setting::class);

        $this->validate([
            'domain' => ['required', 'string', 'max:255'],
            'themePreset' => ['required', 'string', 'in:obsidian,slate,paper'],
        ]);

        $profile = $this->profile();
        $brandKit = is_array($profile->brand_kit_json) ? $profile->brand_kit_json : [];
        $brandKit['theme_preset'] = $this->themePreset;
        $profile->update(['brand_kit_json' => $brandKit]);

        app(DomainCrawlService::class)->crawlAndEnrich($profile, $this->domain);

        $this->step = 2;
        $profile->update(['onboarding_step' => 2]);
        $this->success('Domain analyzed and Brand Kit extracted.');
    }

    public function saveIcpStep(): void
    {
        $this->authorize('update', Setting::class);

        $this->validate([
            'icpText' => ['nullable', 'string', 'max:15000'],
            'icpFiles.*' => ['nullable', 'file', 'max:5120', 'mimes:txt,md,csv,json,pdf,docx'],
        ]);

        if (trim($this->icpText) === '' && count($this->icpFiles) === 0) {
            $this->addError('icpText', 'Describe your ideal customer or upload at least one ICP document.');

            return;
        }

        $storedPaths = [];
        foreach ($this->icpFiles as $file) {
            if ($file) {
                $storedPaths[] = $file->store('alchemy/icp-docs', 'local');
            }
        }

        $profile = $this->profile();
        app(IcpProfileService::class)->process($profile, $this->icpText, $storedPaths);

        $this->icpFiles = [];
        $this->step = 3;
        $profile->update(['onboarding_step' => 3]);
        $this->success('ICP structured and saved to your workspace intelligence.');
    }

    public function saveChannelsStep(): void
    {
        $this->authorize('update', Setting::class);

        $selected = [];
        $reputationPreview = [];
        $profile = $this->profile();

        foreach ($this->channels as $platform => $cfg) {
            if (empty($cfg['enabled'])) {
                continue;
            }

            $handle = trim((string) ($cfg['handle'] ?? ''));
            $selected[] = [
                'platform' => $platform,
                'handle' => $handle,
            ];

            $reputationPreview[] = [
                'platform' => $platform,
                'label' => self::AVAILABLE_CHANNELS[$platform]['label'] ?? Str::headline($platform),
                'handle' => $handle !== '' ? $handle : 'Not specified yet',
                'warmup_stage' => 'Stage 1 · Passive & Engagement-Only (25% cap)',
                'readiness' => $handle !== '' ? 'Ready for audit & safe warmup' : 'Add handle to audit presence',
            ];

            if ($handle !== '' && Schema::hasTable((new SocialAccountHealth)->getTable())) {
                try {
                    SocialAccountHealth::withoutGlobalScopes()->firstOrCreate(
                        [
                            'team_id' => $profile->team_id,
                            'platform' => $platform,
                            'account_key' => $handle,
                        ],
                        [
                            'status' => SocialAccountHealth::STATUS_HEALTHY,
                            'score' => 70,
                            'warmup_enabled' => true,
                            'warmup_stage' => 1,
                            'warmup_started_at' => now(),
                            'discovery_sweep_requested_at' => config('laravel-crm.discovery.auto_sweep_on_onboarding', true)
                                ? now()
                                : null,
                            'checked_at' => now(),
                        ]
                    );
                } catch (\Throwable) {
                    // Skip if optional table columns differ in test environments.
                }
            }
        }

        if (count($selected) === 0) {
            $this->addError('channels', 'Select at least one outreach channel to continue.');

            return;
        }

        $profile->update([
            'selected_channels_json' => $selected,
            'reputation_preview_json' => $reputationPreview,
            'onboarding_step' => 4,
        ]);

        // Discover real high-intent opportunities immediately so Step 4 shows live data.
        try {
            if (Schema::hasTable((new Opportunity)->getTable())) {
                app(OpportunityDiscoveryService::class)->discoverForWorkspace($profile->fresh(), null, 3);
            }
        } catch (\Throwable) {
            // Non-blocking if discovery provider is temporarily unavailable.
        }

        $this->step = 4;
        $this->success('Social channels saved and live opportunities discovered.');
    }

    public function refreshLiveOpportunities(): void
    {
        $this->authorize('update', Setting::class);

        $profile = $this->profile();
        if (Schema::hasTable((new Opportunity)->getTable())) {
            $found = app(OpportunityDiscoveryService::class)->discoverForWorkspace($profile, null, 4);
            $this->success("Refreshed {$found->count()} live opportunities.");
        }
    }

    public function setWalkthroughStop(int $index): void
    {
        $this->walkthroughStop = max(0, min(5, $index));
    }

    public function finishOnboarding(): void
    {
        $this->authorize('update', Setting::class);

        $profile = $this->profile();
        $profile->update([
            'onboarding_step' => 5,
            'onboarding_completed_at' => $profile->onboarding_completed_at ?? now(),
            'walkthrough_completed_at' => now(),
        ]);

        $this->success('Onboarding complete! Welcome to Alchemy.');
        $this->redirect(route('laravel-crm.dashboard'));
    }

    protected function profile(): WorkspaceProfile
    {
        if ($this->profileId) {
            $found = WorkspaceProfile::withoutGlobalScopes()->find($this->profileId);
            if ($found) {
                return $found;
            }
        }

        $profile = WorkspaceProfile::forCurrentWorkspace();
        $this->profileId = $profile->id;

        return $profile;
    }

    public function render()
    {
        $profile = $this->profile();
        $liveOpportunities = collect();
        try {
            if (Schema::hasTable((new Opportunity)->getTable())) {
                $liveOpportunities = Opportunity::withoutGlobalScopes()
                    ->where('team_id', $profile->team_id)
                    ->where('status', '!=', Opportunity::STATUS_DISMISSED)
                    ->orderByDesc('intent_score')
                    ->orderByDesc('discovered_at')
                    ->limit(6)
                    ->get();
            }
        } catch (\Throwable) {
            $liveOpportunities = collect();
        }

        $walkthroughStops = [
            [
                'target' => 'dashboard',
                'title' => '1. Command Dashboard',
                'desc' => 'Track live pipeline value, new leads, deals won, and recent workspace activity at a glance.',
                'route' => route('laravel-crm.dashboard'),
                'cta' => 'Open Dashboard',
            ],
            [
                'target' => 'alchemy-ai',
                'title' => '2. Alchemy AI Copilot',
                'desc' => 'Your internal Cloudflare-powered AI copilot is now grounded in your domain, ICP, and channel health. Draft sequences, replies, and comments in one click.',
                'route' => route('laravel-crm.chat.index'),
                'cta' => 'Open Alchemy AI',
            ],
            [
                'target' => 'opportunities',
                'title' => '3. Opportunities Radar',
                'desc' => 'Discover real high-intent posts to comment under and prospects to DM — then Engage via Extension, Copy & Open, or Promote directly to a CRM Lead.',
                'route' => route('laravel-crm.opportunities.index'),
                'cta' => 'Open Opportunities',
            ],
            [
                'target' => 'channel-health',
                'title' => '4. Channel Health & Internal Warmup',
                'desc' => 'Monitor SPF/DKIM/DMARC domain readiness, internal mailbox cross-warmup, and 3-stage social safety governors before ramping volume.',
                'route' => route('laravel-crm.channels.index'),
                'cta' => 'Open Channel Health',
            ],
            [
                'target' => 'social-outreach',
                'title' => '5. Social & Email Outreach',
                'desc' => 'Launch coordinated multichannel sequences across LinkedIn, X, Instagram, Facebook, Skool, Email, and SMS/WhatsApp with automatic stop-on-reply.',
                'route' => route('laravel-crm.linkedin-campaigns.index'),
                'cta' => 'Open Social Outreach',
            ],
            [
                'target' => 'leads',
                'title' => '6. Pipeline & Branded Documents',
                'desc' => 'Manage Leads, Deals, Quotes, and Invoices — every generated PDF and outreach asset now carries your extracted Brand Kit styling automatically.',
                'route' => route('laravel-crm.leads.index'),
                'cta' => 'Open Leads Pipeline',
            ],
        ];

        return view('laravel-crm::livewire.onboarding.onboarding-wizard', [
            'profile' => $profile,
            'brandKit' => $profile->resolvedBrandKit(),
            'presets' => WorkspaceProfile::BRAND_PRESETS,
            'availableChannels' => self::AVAILABLE_CHANNELS,
            'liveOpportunities' => $liveOpportunities,
            'walkthroughStops' => $walkthroughStops,
            'trustpilotUrl' => (string) config('laravel-crm.trustpilot_url', 'https://www.trustpilot.com/evaluate/techfusion-alchemy.xyz'),
        ]);
    }
}
