<?php

namespace VentureDrake\LaravelCrm\Livewire\Onboarding;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Onboarding\DomainCrawlService;
use VentureDrake\LaravelCrm\Services\Onboarding\IcpProfileService;

class OnboardingWizard extends Component
{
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
        $this->step = max(1, min(5, $target));
        $this->profile()->update(['onboarding_step' => $this->step]);
    }

    public function saveDomainStep(): void
    {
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

        $this->step = 4;
        $this->success('Social channels saved and reputation baseline initialized.');
    }

    public function setWalkthroughStop(int $index): void
    {
        $this->walkthroughStop = max(0, min(4, $index));
    }

    public function finishOnboarding(): void
    {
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
        $icp = is_array($profile->icp_structured_json) ? $profile->icp_structured_json : [];
        $keywords = array_slice((array) ($icp['search_keywords'] ?? ['b2b outbound', 'lead generation']), 0, 3);
        $signals = array_slice((array) ($icp['buying_signals'] ?? ['Asking for tool recommendations']), 0, 3);

        $previewOpportunities = [];
        foreach ($keywords as $idx => $kw) {
            $previewOpportunities[] = [
                'type' => $idx % 2 === 0 ? 'High-Intent Post to Comment' : 'High-Intent Prospect to DM',
                'keyword' => $kw,
                'signal' => $signals[$idx] ?? 'Active buying intent signal matched to your ICP',
                'channel' => ($profile->selected_channels_json[$idx]['platform'] ?? ($profile->selected_channels_json[0]['platform'] ?? 'linkedin')),
            ];
        }

        $walkthroughStops = [
            [
                'title' => '1. Command Dashboard',
                'desc' => 'Track live pipeline value, new leads, deals won, and recent workspace activity at a glance.',
                'route' => route('laravel-crm.dashboard'),
                'cta' => 'Open Dashboard',
            ],
            [
                'title' => '2. Alchemy AI Copilot',
                'desc' => 'Your internal Cloudflare-powered AI copilot is now grounded in your domain, ICP, and channel health. Draft sequences, replies, and comments in one click.',
                'route' => route('laravel-crm.chat.index'),
                'cta' => 'Open Alchemy AI',
            ],
            [
                'title' => '3. Channel Health & Internal Warmup',
                'desc' => 'Monitor SPF/DKIM/DMARC domain readiness, internal mailbox cross-warmup, and 3-stage social safety governors before ramping volume.',
                'route' => route('laravel-crm.channels.index'),
                'cta' => 'Open Channel Health',
            ],
            [
                'title' => '4. Social & Email Outreach',
                'desc' => 'Launch coordinated multichannel sequences across LinkedIn, X, Instagram, Facebook, Skool, Email, and SMS/WhatsApp with automatic stop-on-reply.',
                'route' => route('laravel-crm.linkedin-campaigns.index'),
                'cta' => 'Open Social Outreach',
            ],
            [
                'title' => '5. Pipeline & Branded Documents',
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
            'previewOpportunities' => $previewOpportunities,
            'walkthroughStops' => $walkthroughStops,
            'trustpilotUrl' => (string) config('laravel-crm.trustpilot_url', 'https://www.trustpilot.com/evaluate/techfusion-alchemy.xyz'),
        ]);
    }
}
