<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns;

use Livewire\Component;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\OutreachAnalyticsService;

class OutreachAnalytics extends Component
{
    public bool $compact = false;

    public string $range = OutreachAnalyticsService::RANGE_ALL;

    public string $platform = '';

    public string $campaignId = '';

    public function mount(bool $compact = false, ?string $platform = null, ?string $range = null): void
    {
        $this->compact = $compact;

        if (! $this->compact) {
            $queryRange = request()->query('range');
            $queryPlatform = request()->query('platform');
            $queryCampaign = request()->query('campaign_id');

            if (is_string($queryRange) && in_array($queryRange, OutreachAnalyticsService::RANGES, true)) {
                $this->range = $queryRange;
            }
            if (is_string($queryPlatform)) {
                $this->platform = $queryPlatform;
            }
            if (is_string($queryCampaign)) {
                $this->campaignId = $queryCampaign;
            }
        }

        if ($range !== null && in_array($range, OutreachAnalyticsService::RANGES, true)) {
            $this->range = $range;
        }

        if ($platform !== null) {
            $this->platform = $platform;
        }
    }

    /** @var array<int, string> */
    protected const ALLOWED_RANGES = [
        OutreachAnalyticsService::RANGE_7D,
        OutreachAnalyticsService::RANGE_30D,
        OutreachAnalyticsService::RANGE_90D,
        OutreachAnalyticsService::RANGE_ALL,
    ];

    public function setRange(string $range): void
    {
        if (in_array($range, self::ALLOWED_RANGES, true)) {
            $this->range = $range;
        }
    }

    public function updatedPlatform(): void
    {
        $this->campaignId = '';
    }

    public function resetFilters(): void
    {
        $this->range = 'all';
        $this->platform = '';
        $this->campaignId = '';
    }

    public function setAiProvider(string $provider, OutreachLlmClient $llmClient): void
    {
        if (in_array($provider, [OutreachLlmClient::PROVIDER_LOCAL_OPENAI, OutreachLlmClient::PROVIDER_GEMINI], true)) {
            $llmClient->setProvider($provider);
        }
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    protected function platformOptions(): array
    {
        return [
            ['id' => 'linkedin', 'name' => 'LinkedIn'],
            ['id' => 'skool', 'name' => 'Skool'],
            ['id' => 'x', 'name' => 'X'],
            ['id' => 'instagram', 'name' => 'Instagram'],
            ['id' => 'facebook', 'name' => 'Facebook'],
            ['id' => 'email', 'name' => 'Email'],
        ];
    }

    /**
     * @return array<int, array{id: string, label: string}>
     */
    protected function rangeOptions(): array
    {
        return [
            ['id' => '7d', 'label' => '7d'],
            ['id' => '30d', 'label' => '30d'],
            ['id' => '90d', 'label' => '90d'],
            ['id' => 'all', 'label' => 'All'],
        ];
    }

    public function render(OutreachAnalyticsService $analyticsService)
    {
        $summary = $analyticsService->summary([
            'range' => $this->range,
            'platform' => $this->platform !== '' ? $this->platform : null,
            'campaign_id' => $this->campaignId !== '' ? $this->campaignId : null,
            'include_ai_health' => true,
        ]);

        $campaignOptions = $this->compact
            ? []
            : $analyticsService->availableCampaigns($this->platform !== '' ? $this->platform : null);

        return view('laravel-crm::livewire.linkedin-campaigns.outreach-analytics', [
            'summary' => $summary,
            'funnel' => $summary['funnel'],
            'rates' => $summary['rates'],
            'byCampaign' => $summary['by_campaign'],
            'byPlatform' => $summary['by_platform'],
            'aiEngine' => $summary['ai_engine'],
            'platformOptions' => $this->platformOptions(),
            'campaignOptions' => $campaignOptions,
            'rangeOptions' => $this->rangeOptions(),
        ]);
    }
}
