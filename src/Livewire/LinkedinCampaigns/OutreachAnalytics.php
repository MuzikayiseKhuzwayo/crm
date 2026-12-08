<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns;

use Livewire\Component;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\OutreachAnalyticsService;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;

class OutreachAnalytics extends Component
{
    public bool $compact = false;

    public string $range = OutreachAnalyticsService::RANGE_ALL;

    public string $platform = '';

    public string $campaignId = '';

    public string $replyFilter = 'actionable';

    /** @var array<int, string> */
    public array $draftEdits = [];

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

    public function setReplyFilter(string $filter): void
    {
        if (in_array($filter, ['actionable', 'all'], true)) {
            $this->replyFilter = $filter;
        }
    }

    public function approveReplyDraft(int $draftId, OutreachReplyTriageService $triageService): void
    {
        $draft = OutreachReplyDraft::query()->with('campaign')->find($draftId);
        if (! $draft) {
            return;
        }

        $this->authorize('update', $draft->campaign ?? LinkedinCampaign::class);

        $editedText = array_key_exists($draftId, $this->draftEdits)
            ? $this->draftEdits[$draftId]
            : null;

        $triageService->approveDraft($draft, $editedText);
        unset($this->draftEdits[$draftId]);
    }

    public function escalateReplyDraft(int $draftId, OutreachReplyTriageService $triageService): void
    {
        $draft = OutreachReplyDraft::query()->with('campaign')->find($draftId);
        if (! $draft) {
            return;
        }

        $this->authorize('update', $draft->campaign ?? LinkedinCampaign::class);

        $triageService->escalateDraft($draft, 'crm_ui_escalated');
        unset($this->draftEdits[$draftId]);
    }

    public function discardReplyDraft(int $draftId, OutreachReplyTriageService $triageService): void
    {
        $draft = OutreachReplyDraft::query()->with('campaign')->find($draftId);
        if (! $draft) {
            return;
        }

        $this->authorize('update', $draft->campaign ?? LinkedinCampaign::class);

        $triageService->discardDraft($draft);
        unset($this->draftEdits[$draftId]);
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

        $replyDrafts = collect();
        if (! $this->compact) {
            $draftQuery = OutreachReplyDraft::query()
                ->with(['recipient.person', 'lead.person', 'campaign'])
                ->orderByDesc('created_at')
                ->orderByDesc('id');

            if ($this->replyFilter === 'actionable') {
                $draftQuery->whereIn('status', [
                    OutreachReplyDraft::STATUS_PENDING_HITL,
                    OutreachReplyDraft::STATUS_ESCALATED,
                ]);
            }

            if ($this->platform !== '') {
                $draftQuery->where('platform', $this->platform);
            }

            if ($this->campaignId !== '' && ctype_digit((string) $this->campaignId)) {
                $draftQuery->where('campaign_id', (int) $this->campaignId);
            }

            $replyDrafts = $draftQuery->limit(20)->get();

            foreach ($replyDrafts as $draft) {
                if (! array_key_exists($draft->id, $this->draftEdits)) {
                    $this->draftEdits[$draft->id] = (string) ($draft->draft_text ?? '');
                }
            }
        }

        return view('laravel-crm::livewire.linkedin-campaigns.outreach-analytics', [
            'summary' => $summary,
            'funnel' => $summary['funnel'],
            'rates' => $summary['rates'],
            'byCampaign' => $summary['by_campaign'],
            'byPlatform' => $summary['by_platform'],
            'aiEngine' => $summary['ai_engine'],
            'replyAutonomy' => $summary['reply_autonomy'] ?? [],
            'replyDrafts' => $replyDrafts,
            'platformOptions' => $this->platformOptions(),
            'campaignOptions' => $campaignOptions,
            'rangeOptions' => $this->rangeOptions(),
        ]);
    }
}
