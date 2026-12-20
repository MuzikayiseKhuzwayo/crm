<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns;

use Illuminate\Support\Str;
use Livewire\Component;
use Mary\Traits\Toast;
use RuntimeException;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Services\OutreachAnalyticsService;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;

class OutreachAnalytics extends Component
{
    use Toast;

    public bool $compact = false;

    public string $range = OutreachAnalyticsService::RANGE_ALL;

    public string $platform = '';

    public string $campaignId = '';

    public string $campaignStatus = '';

    public string $search = '';

    public bool $showFunnel = false;

    public string $replyFilter = 'actionable';

    /** @var array<int, string> */
    public array $draftEdits = [];

    /** @var array<string, mixed> */
    public array $dailyTrendChart = [];

    /** @var array<string, mixed> */
    public array $campaignComparisonChart = [];

    /** @var array<string, mixed> */
    public array $stepAttributionChart = [];

    public function mount(bool $compact = false, ?string $platform = null, ?string $range = null): void
    {
        $this->compact = $compact;

        if (! $this->compact) {
            $queryRange = request()->query('range');
            $queryPlatform = request()->query('platform');
            $queryCampaign = request()->query('campaign_id');
            $queryStatus = request()->query('status');
            $querySearch = request()->query('search');

            if (is_string($queryRange) && in_array($queryRange, OutreachAnalyticsService::RANGES, true)) {
                $this->range = $queryRange;
            }
            if (is_string($queryPlatform)) {
                $this->platform = $queryPlatform;
            }
            if (is_string($queryCampaign)) {
                $this->campaignId = $queryCampaign;
            }
            if (is_string($queryStatus) && in_array($queryStatus, self::ALLOWED_STATUSES, true)) {
                $this->campaignStatus = $queryStatus;
            }
            if (is_string($querySearch)) {
                $this->search = trim($querySearch);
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

    /** @var array<int, string> */
    protected const ALLOWED_STATUSES = [
        '',
        LinkedinCampaign::STATUS_ACTIVE,
        LinkedinCampaign::STATUS_PAUSED,
        LinkedinCampaign::STATUS_DRAFT,
    ];

    public function setRange(string $range): void
    {
        if (in_array($range, self::ALLOWED_RANGES, true)) {
            $this->range = $range;
        }
    }

    public function setCampaignStatus(string $status): void
    {
        if (in_array($status, self::ALLOWED_STATUSES, true)) {
            $this->campaignStatus = $status;
            $this->campaignId = '';
        }
    }

    public function updatedPlatform(): void
    {
        $this->campaignId = '';
    }

    public function updatedCampaignStatus(): void
    {
        $this->campaignId = '';
    }

    public function updatedSearch(): void
    {
        $this->campaignId = '';
    }

    public function toggleFunnel(): void
    {
        $this->showFunnel = ! $this->showFunnel;
    }

    public function resetFilters(): void
    {
        $this->range = 'all';
        $this->platform = '';
        $this->campaignId = '';
        $this->campaignStatus = '';
        $this->search = '';
    }

    public function setAutonomyMode(string $mode, OutreachReplyTriageService $triageService): void
    {
        $this->authorize('update', new LinkedinCampaign);

        if (! in_array($mode, [OutreachReplyTriageService::MODE_HITL, OutreachReplyTriageService::MODE_AUTONOMOUS], true)) {
            return;
        }

        $teamId = null;
        if (config('laravel-crm.teams') && auth()->check()) {
            $user = auth()->user();
            $resolved = $user->currentTeam->id ?? $user->current_team_id ?? $user->current_crm_team_id ?? null;
            $teamId = $resolved !== null ? (int) $resolved : null;
        }

        try {
            $applied = $triageService->setAutonomyMode($mode, $teamId);
            $label = $applied === OutreachReplyTriageService::MODE_AUTONOMOUS ? 'Autonomous' : 'HITL';
            $this->success("Reply autonomy mode set to {$label}.");
        } catch (RuntimeException $e) {
            $this->warning($e->getMessage());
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

        $this->authorize('update', $draft->campaign ?? new LinkedinCampaign);

        $editedText = array_key_exists($draftId, $this->draftEdits)
            ? $this->draftEdits[$draftId]
            : null;

        $effectiveText = trim((string) ($editedText ?? $draft->draft_text ?? ''));
        if ($effectiveText === '') {
            $this->addError("draftEdits.{$draftId}", 'Reply draft cannot be empty.');
            $this->error('Reply draft cannot be empty.');

            return;
        }

        $this->resetErrorBag("draftEdits.{$draftId}");
        $triageService->approveDraft($draft, $editedText);
        unset($this->draftEdits[$draftId]);
        $this->success('Reply approved and queued for sending.');
    }

    public function escalateReplyDraft(int $draftId, OutreachReplyTriageService $triageService): void
    {
        $draft = OutreachReplyDraft::query()->with('campaign')->find($draftId);
        if (! $draft) {
            return;
        }

        $this->authorize('update', $draft->campaign ?? new LinkedinCampaign);

        $this->resetErrorBag("draftEdits.{$draftId}");
        $triageService->escalateDraft($draft, 'crm_ui_escalated');
        unset($this->draftEdits[$draftId]);
        $this->warning('Reply escalated for manual review.');
    }

    public function discardReplyDraft(int $draftId, OutreachReplyTriageService $triageService): void
    {
        $draft = OutreachReplyDraft::query()->with('campaign')->find($draftId);
        if (! $draft) {
            return;
        }

        $this->authorize('update', $draft->campaign ?? new LinkedinCampaign);

        $this->resetErrorBag("draftEdits.{$draftId}");
        $triageService->discardDraft($draft);
        unset($this->draftEdits[$draftId]);
        $this->info('Reply draft discarded.');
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

    /**
     * @return array<int, array{id: string, label: string}>
     */
    protected function statusOptions(): array
    {
        return [
            ['id' => '', 'label' => 'All'],
            ['id' => LinkedinCampaign::STATUS_ACTIVE, 'label' => 'Active'],
            ['id' => LinkedinCampaign::STATUS_PAUSED, 'label' => 'Paused'],
            ['id' => LinkedinCampaign::STATUS_DRAFT, 'label' => 'Draft'],
        ];
    }

    /**
     * @param  array{labels?: array<int, string>, connects?: array<int, int>, accepted?: array<int, int>, dms?: array<int, int>, replies?: array<int, int>}  $trend
     * @return array<string, mixed>
     */
    protected function buildDailyTrendChartConfig(array $trend): array
    {
        return [
            'type' => 'line',
            'data' => [
                'labels' => $trend['labels'] ?? [],
                'datasets' => [
                    [
                        'label' => 'Connects',
                        'data' => $trend['connects'] ?? [],
                        'borderColor' => '#0284c7',
                        'backgroundColor' => 'rgba(2, 132, 199, 0.12)',
                        'tension' => 0.25,
                        'fill' => false,
                    ],
                    [
                        'label' => 'Accepted',
                        'data' => $trend['accepted'] ?? [],
                        'borderColor' => '#0d9488',
                        'backgroundColor' => 'rgba(13, 148, 136, 0.12)',
                        'tension' => 0.25,
                        'fill' => false,
                    ],
                    [
                        'label' => 'DMs Sent',
                        'data' => $trend['dms'] ?? [],
                        'borderColor' => '#4f46e5',
                        'backgroundColor' => 'rgba(79, 70, 229, 0.12)',
                        'tension' => 0.25,
                        'fill' => false,
                    ],
                    [
                        'label' => 'Replies',
                        'data' => $trend['replies'] ?? [],
                        'borderColor' => '#059669',
                        'backgroundColor' => 'rgba(5, 150, 105, 0.16)',
                        'tension' => 0.25,
                        'fill' => false,
                    ],
                ],
            ],
            'options' => [
                'responsive' => true,
                'maintainAspectRatio' => false,
                'interaction' => ['mode' => 'index', 'intersect' => false],
                'plugins' => [
                    'legend' => ['position' => 'top'],
                ],
                'scales' => [
                    'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
                ],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $byCampaign
     * @return array<string, mixed>
     */
    protected function buildCampaignComparisonChartConfig(array $byCampaign): array
    {
        $top = array_slice(
            array_values(array_filter($byCampaign, static fn (array $c): bool => ((int) ($c['contacted'] ?? 0)) > 0)),
            0,
            8
        );

        return [
            'type' => 'bar',
            'data' => [
                'labels' => array_map(static fn (array $c): string => Str::limit((string) ($c['name'] ?? ''), 28), $top),
                'datasets' => [
                    [
                        'label' => 'Accept / Open %',
                        'data' => array_map(static fn (array $c): float => (float) ($c['connection_or_open_rate_pct'] ?? 0.0), $top),
                        'backgroundColor' => '#0284c7',
                        'borderRadius' => 4,
                    ],
                    [
                        'label' => 'Reply %',
                        'data' => array_map(static fn (array $c): float => (float) ($c['reply_rate_pct'] ?? 0.0), $top),
                        'backgroundColor' => '#059669',
                        'borderRadius' => 4,
                    ],
                ],
            ],
            'options' => [
                'indexAxis' => 'y',
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => [
                    'legend' => ['position' => 'top'],
                ],
                'scales' => [
                    'x' => ['beginAtZero' => true, 'max' => 100],
                ],
            ],
        ];
    }

    /**
     * @param  array{labels?: array<int, string>, sent?: array<int, int>, replies?: array<int, int>}  $stepAttribution
     * @return array<string, mixed>
     */
    protected function buildStepAttributionChartConfig(array $stepAttribution): array
    {
        return [
            'type' => 'bar',
            'data' => [
                'labels' => $stepAttribution['labels'] ?? [],
                'datasets' => [
                    [
                        'label' => 'Touches Sent',
                        'data' => $stepAttribution['sent'] ?? [],
                        'backgroundColor' => '#4f46e5',
                        'borderRadius' => 4,
                    ],
                    [
                        'label' => 'Replies',
                        'data' => $stepAttribution['replies'] ?? [],
                        'backgroundColor' => '#059669',
                        'borderRadius' => 4,
                    ],
                ],
            ],
            'options' => [
                'responsive' => true,
                'maintainAspectRatio' => false,
                'plugins' => [
                    'legend' => ['position' => 'top'],
                ],
                'scales' => [
                    'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]],
                ],
            ],
        ];
    }

    public function render(OutreachAnalyticsService $analyticsService)
    {
        $summary = $analyticsService->summary([
            'range' => $this->range,
            'platform' => $this->platform !== '' ? $this->platform : null,
            'campaign_id' => $this->campaignId !== '' ? $this->campaignId : null,
            'status' => $this->campaignStatus !== '' ? $this->campaignStatus : null,
            'search' => trim($this->search) !== '' ? trim($this->search) : null,
            'include_ai_health' => false,
            'include_charts' => ! $this->compact,
        ]);

        $campaignOptions = $this->compact
            ? []
            : $analyticsService->availableCampaigns(
                $this->platform !== '' ? $this->platform : null,
                $this->campaignStatus !== '' ? $this->campaignStatus : null,
                trim($this->search) !== '' ? trim($this->search) : null
            );

        $dailyTrend = $summary['daily_trend'] ?? ['labels' => [], 'connects' => [], 'accepted' => [], 'dms' => [], 'replies' => []];
        $stepAttribution = $summary['step_attribution'] ?? ['labels' => [], 'sent' => [], 'replies' => [], 'reply_rate_pct' => []];
        $hasTrendData = false;
        $hasComparisonData = false;
        $hasStepData = false;

        if (! $this->compact) {
            $this->dailyTrendChart = $this->buildDailyTrendChartConfig($dailyTrend);
            $this->campaignComparisonChart = $this->buildCampaignComparisonChartConfig($summary['by_campaign']);
            $this->stepAttributionChart = $this->buildStepAttributionChartConfig($stepAttribution);

            $hasTrendData = (array_sum($dailyTrend['connects'] ?? []) + array_sum($dailyTrend['accepted'] ?? []) + array_sum($dailyTrend['dms'] ?? []) + array_sum($dailyTrend['replies'] ?? [])) > 0;
            $hasComparisonData = ! empty($this->campaignComparisonChart['data']['labels']);
            $hasStepData = ! empty($stepAttribution['labels']);
        }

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
            'replyAutonomy' => $summary['reply_autonomy'] ?? [],
            'assetEngagement' => $summary['asset_engagement'] ?? [],
            'replyDrafts' => $replyDrafts,
            'hasTrendData' => $hasTrendData,
            'hasComparisonData' => $hasComparisonData,
            'hasStepData' => $hasStepData,
            'platformOptions' => $this->platformOptions(),
            'campaignOptions' => $campaignOptions,
            'rangeOptions' => $this->rangeOptions(),
            'statusOptions' => $this->statusOptions(),
        ]);
    }
}
