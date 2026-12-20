<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\OutreachAssetEvent;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;

class OutreachAnalyticsService
{
    public const RANGE_7D = '7d';

    public const RANGE_30D = '30d';

    public const RANGE_90D = '90d';

    public const RANGE_ALL = 'all';

    public const RANGES = [
        self::RANGE_7D,
        self::RANGE_30D,
        self::RANGE_90D,
        self::RANGE_ALL,
    ];

    public const PLATFORM_EMAIL = 'email';

    public const PLATFORMS = [
        LinkedinCampaign::PLATFORM_LINKEDIN,
        LinkedinCampaign::PLATFORM_SKOOL,
        LinkedinCampaign::PLATFORM_X,
        LinkedinCampaign::PLATFORM_INSTAGRAM,
        LinkedinCampaign::PLATFORM_FACEBOOK,
        self::PLATFORM_EMAIL,
    ];

    public function __construct(
        protected OutreachLlmClient $llmClient,
        protected ?OutreachReplyTriageService $replyTriage = null
    ) {}

    /**
     * Compute team-scoped outreach funnel, conversion rates, campaign & platform breakdowns,
     * and live sovereign AI engine telemetry.
     *
     * @param  array{
     *     range?: string|null,
     *     platform?: string|null,
     *     campaign_id?: int|string|null,
     *     status?: string|null,
     *     search?: string|null,
     *     include_ai_health?: bool,
     *     include_charts?: bool
     * }  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters = []): array
    {
        $range = $this->normalizeRange($filters['range'] ?? null);
        $platform = $this->normalizePlatform($filters['platform'] ?? null);
        $campaignFilter = $this->normalizeCampaignFilter($filters['campaign_id'] ?? null);
        $statusFilter = $this->normalizeStatusFilter($filters['status'] ?? null);
        $rawSearch = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';
        $searchFilter = $rawSearch !== '' ? $rawSearch : null;
        $includeAiHealth = (bool) ($filters['include_ai_health'] ?? true);
        $includeCharts = (bool) ($filters['include_charts'] ?? true);

        $now = now();
        $from = $this->resolveRangeStart($range, $now);

        $socialRecipients = $this->querySocialRecipients($from, $platform, $campaignFilter, $statusFilter, $searchFilter);
        $emailRecipients = $this->queryEmailRecipients($from, $platform, $campaignFilter, $statusFilter, $searchFilter);

        $totals = $this->emptyBucket();
        $platformBuckets = [];
        $platformsToShow = $platform !== null ? [$platform] : self::PLATFORMS;

        foreach ($platformsToShow as $p) {
            $platformBuckets[$p] = $this->emptyBucket();
        }

        $campaignBuckets = [];
        $campaignMeta = [];

        foreach ($socialRecipients as $recipient) {
            $campaign = $recipient->campaign;
            $effectivePlatform = strtolower((string) ($recipient->platform ?: $campaign?->effectivePlatform() ?: LinkedinCampaign::PLATFORM_LINKEDIN));
            if (! in_array($effectivePlatform, self::PLATFORMS, true)) {
                $effectivePlatform = LinkedinCampaign::PLATFORM_LINKEDIN;
            }

            $metrics = $this->classifySocialRecipient($recipient);

            $this->accumulate($totals, $metrics);

            if (! isset($platformBuckets[$effectivePlatform])) {
                $platformBuckets[$effectivePlatform] = $this->emptyBucket();
            }
            $this->accumulate($platformBuckets[$effectivePlatform], $metrics);

            $campaignKey = 'social:'.($recipient->linkedin_campaign_id ?? 0);
            if (! isset($campaignBuckets[$campaignKey])) {
                $campaignBuckets[$campaignKey] = $this->emptyBucket();
                $campaignMeta[$campaignKey] = [
                    'id' => $campaign?->id ?? $recipient->linkedin_campaign_id,
                    'external_id' => $campaign?->external_id,
                    'name' => $campaign?->name ?? 'Unassigned Campaign',
                    'platform' => $effectivePlatform,
                    'status' => $campaign?->status ?? LinkedinCampaign::STATUS_DRAFT,
                    'source_type' => 'social',
                ];
            }
            $this->accumulate($campaignBuckets[$campaignKey], $metrics);
        }

        $personIds = $emailRecipients->pluck('person_id')->filter()->unique()->values();
        $leadsByPerson = $personIds->isEmpty()
            ? collect()
            : Lead::query()
                ->with('pipelineStage')
                ->whereIn('person_id', $personIds)
                ->orderByDesc('updated_at')
                ->get()
                ->groupBy('person_id');

        foreach ($emailRecipients as $recipient) {
            $campaign = $recipient->campaign;
            $lead = $recipient->person_id ? $leadsByPerson->get($recipient->person_id)?->first() : null;
            $metrics = $this->classifyEmailRecipient($recipient, $lead);

            $this->accumulate($totals, $metrics);

            if (! isset($platformBuckets[self::PLATFORM_EMAIL])) {
                $platformBuckets[self::PLATFORM_EMAIL] = $this->emptyBucket();
            }
            $this->accumulate($platformBuckets[self::PLATFORM_EMAIL], $metrics);

            $campaignKey = 'email:'.($recipient->email_campaign_id ?? 0);
            if (! isset($campaignBuckets[$campaignKey])) {
                $campaignBuckets[$campaignKey] = $this->emptyBucket();
                $campaignMeta[$campaignKey] = [
                    'id' => $campaignKey,
                    'external_id' => $campaign?->external_id,
                    'name' => $campaign?->name ?? 'Email Campaign',
                    'platform' => self::PLATFORM_EMAIL,
                    'status' => $campaign?->status ?? 'draft',
                    'source_type' => 'email',
                ];
            }
            $this->accumulate($campaignBuckets[$campaignKey], $metrics);
        }

        $byPlatform = [];
        foreach ($platformsToShow as $p) {
            $bucket = $platformBuckets[$p] ?? $this->emptyBucket();
            $byPlatform[] = array_merge(
                [
                    'platform' => $p,
                    'label' => $this->platformLabel($p),
                ],
                $this->finalizeBucket($bucket)
            );
        }

        $byCampaign = [];
        foreach ($campaignBuckets as $key => $bucket) {
            $byCampaign[] = array_merge(
                $campaignMeta[$key],
                $this->finalizeBucket($bucket)
            );
        }

        usort($byCampaign, static function (array $a, array $b): int {
            return [$b['meetings_booked'], $b['replied'], $b['contacted'], $b['enrolled']]
                <=> [$a['meetings_booked'], $a['replied'], $a['contacted'], $a['enrolled']];
        });

        $finalTotals = $this->finalizeBucket($totals);

        $dailyTrend = ['labels' => [], 'connects' => [], 'accepted' => [], 'dms' => [], 'replies' => []];
        $stepAttribution = ['labels' => [], 'sent' => [], 'replies' => [], 'reply_rate_pct' => []];

        if ($includeCharts) {
            $socialEvents = $this->querySocialEvents($from, $platform, $campaignFilter, $statusFilter, $searchFilter);
            $dailyTrend = $this->buildDailyTrend($socialEvents, $range, $from, $now);
            $stepAttribution = $this->buildStepAttribution($socialEvents);
        }

        return [
            'filters' => [
                'range' => $range,
                'platform' => $platform,
                'campaign_id' => $campaignFilter,
                'status' => $statusFilter,
                'search' => $searchFilter,
                'from' => $from?->toIso8601String(),
                'to' => $now->toIso8601String(),
            ],
            'funnel' => [
                'enrolled' => $finalTotals['enrolled'],
                'contacted' => $finalTotals['contacted'],
                'connected_or_opened' => $finalTotals['connected_or_opened'],
                'replied' => $finalTotals['replied'],
                'positive_or_qualified' => $finalTotals['positive_or_qualified'],
                'meetings_booked' => $finalTotals['meetings_booked'],
            ],
            'rates' => [
                'contact_rate_pct' => $finalTotals['contact_rate_pct'],
                'connection_or_open_rate_pct' => $finalTotals['connection_or_open_rate_pct'],
                'reply_rate_pct' => $finalTotals['reply_rate_pct'],
                'positive_reply_rate_pct' => $finalTotals['positive_reply_rate_pct'],
                'booking_rate_of_contacted_pct' => $finalTotals['booking_rate_of_contacted_pct'],
                'booking_rate_of_replied_pct' => $finalTotals['booking_rate_of_replied_pct'],
                'median_time_to_reply_hours' => $finalTotals['median_time_to_reply_hours'],
                'median_time_to_reply_label' => $finalTotals['median_time_to_reply_label'],
            ],
            'by_campaign' => $byCampaign,
            'by_platform' => $byPlatform,
            'daily_trend' => $dailyTrend,
            'step_attribution' => $stepAttribution,
            'ai_engine' => $includeAiHealth ? $this->aiEngineStatus() : $this->staticAiEngineStatus(),
            'reply_autonomy' => $this->replyAutonomyMetrics(),
            'asset_engagement' => $this->assetEngagementSummary($from, $platform, $campaignFilter),
        ];
    }

    /**
     * Summarize outreach asset page views, sources, interactions, downloads/saves,
     * anti-selling modal impressions, and meeting CTA clicks.
     *
     * @return array<string, mixed>
     */
    protected function assetEngagementSummary(
        ?CarbonInterface $from,
        ?string $platform,
        ?string $campaignFilter
    ): array {
        $empty = [
            'totals' => [
                'views' => 0,
                'unique_visitors' => 0,
                'downloads' => 0,
                'saves_and_copies' => 0,
                'deep_reads' => 0,
                'avg_dwell_seconds' => 0,
                'modal_shown' => 0,
                'cta_clicks' => 0,
                'cta_rate_pct' => 0.0,
            ],
            'by_source' => [],
            'top_assets' => [],
        ];

        try {
            $eventTable = (new OutreachAssetEvent)->getTable();
            if (! Schema::hasTable($eventTable)) {
                return $empty;
            }
        } catch (\Throwable) {
            return $empty;
        }

        $query = OutreachAssetEvent::query()->with(['asset', 'campaign']);

        if ($from !== null) {
            $query->where('occurred_at', '>=', $from);
        }

        if ($platform !== null) {
            $query->where('source', $platform);
        }

        if ($campaignFilter !== null) {
            $parts = explode(':', $campaignFilter, 2);
            if (count($parts) === 2 && $parts[0] === 'social' && ctype_digit($parts[1])) {
                $query->where('linkedin_campaign_id', (int) $parts[1]);
            } elseif (ctype_digit($campaignFilter)) {
                $query->where('linkedin_campaign_id', (int) $campaignFilter);
            }
        }

        $events = $query->orderByDesc('occurred_at')->limit(5000)->get();
        if ($events->isEmpty()) {
            return $empty;
        }

        $views = 0;
        $downloads = 0;
        $savesAndCopies = 0;
        $modalShown = 0;
        $ctaClicks = 0;
        $uniqueVisitors = [];
        $deepReadVisitors = [];
        $dwellByVisitorAsset = [];
        $sourceCounts = [];
        $byAsset = [];

        foreach ($events as $event) {
            $assetId = (int) $event->outreach_asset_id;
            $visitorKey = (string) ($event->visitor_id ?: 'e_'.$event->id);
            $type = (string) $event->event_type;

            if (! isset($byAsset[$assetId])) {
                $byAsset[$assetId] = [
                    'asset_id' => $assetId,
                    'external_id' => $event->asset?->external_id,
                    'title' => $event->asset?->title ?? 'Asset #'.$assetId,
                    'engine' => $event->asset?->engine ?? 'general',
                    'campaign_name' => $event->campaign?->name,
                    'public_url' => $event->asset?->publicUrl(),
                    'views' => 0,
                    'visitors' => [],
                    'downloads' => 0,
                    'saves_and_copies' => 0,
                    'modal_shown' => 0,
                    'cta_clicks' => 0,
                    'dwell_by_visitor' => [],
                ];
            }

            if ($event->campaign?->name && ! $byAsset[$assetId]['campaign_name']) {
                $byAsset[$assetId]['campaign_name'] = $event->campaign->name;
            }

            if ($type === OutreachAssetEvent::EVENT_PAGE_VIEW) {
                $views++;
                $uniqueVisitors[$visitorKey] = true;
                $byAsset[$assetId]['views']++;
                $byAsset[$assetId]['visitors'][$visitorKey] = true;

                $src = strtolower(trim((string) ($event->source ?: 'direct')));
                $sourceCounts[$src] = ($sourceCounts[$src] ?? 0) + 1;
            } elseif (in_array($type, [OutreachAssetEvent::EVENT_DOWNLOAD_PNG, OutreachAssetEvent::EVENT_DOWNLOAD_PDF], true)) {
                $downloads++;
                $byAsset[$assetId]['downloads']++;
            } elseif (in_array($type, [OutreachAssetEvent::EVENT_COPY_TEXT, OutreachAssetEvent::EVENT_PRINT_SAVE, OutreachAssetEvent::EVENT_EXPAND_TEXT], true)) {
                $savesAndCopies++;
                $byAsset[$assetId]['saves_and_copies']++;
            } elseif ($type === OutreachAssetEvent::EVENT_SCROLL && ((int) $event->event_value) >= 50) {
                $deepReadVisitors[$assetId.':'.$visitorKey] = true;
            } elseif ($type === OutreachAssetEvent::EVENT_DWELL && ((int) $event->event_value) > 0) {
                $sec = (int) $event->event_value;
                $pairKey = $assetId.':'.$visitorKey;
                $dwellByVisitorAsset[$pairKey] = max($dwellByVisitorAsset[$pairKey] ?? 0, $sec);
                $byAsset[$assetId]['dwell_by_visitor'][$visitorKey] = max(
                    $byAsset[$assetId]['dwell_by_visitor'][$visitorKey] ?? 0,
                    $sec
                );
            } elseif ($type === OutreachAssetEvent::EVENT_MODAL_SHOWN) {
                $modalShown++;
                $byAsset[$assetId]['modal_shown']++;
            } elseif ($type === OutreachAssetEvent::EVENT_CTA_CLICK) {
                $ctaClicks++;
                $byAsset[$assetId]['cta_clicks']++;
            }
        }

        arsort($sourceCounts);
        $bySource = [];
        foreach ($sourceCounts as $src => $count) {
            $bySource[] = [
                'source' => $src,
                'views' => $count,
            ];
        }

        $topAssets = [];
        foreach ($byAsset as $row) {
            $dwellVals = array_values($row['dwell_by_visitor']);
            $avgDwell = ! empty($dwellVals) ? (int) round(array_sum($dwellVals) / count($dwellVals)) : 0;
            $base = max(1, (int) $row['views']);
            $topAssets[] = [
                'asset_id' => $row['asset_id'],
                'external_id' => $row['external_id'],
                'title' => $row['title'],
                'engine' => $row['engine'],
                'campaign_name' => $row['campaign_name'],
                'public_url' => $row['public_url'],
                'views' => $row['views'],
                'unique_visitors' => count($row['visitors']),
                'downloads' => $row['downloads'],
                'saves_and_copies' => $row['saves_and_copies'],
                'avg_dwell_seconds' => $avgDwell,
                'modal_shown' => $row['modal_shown'],
                'cta_clicks' => $row['cta_clicks'],
                'cta_rate_pct' => $row['views'] > 0 ? round(($row['cta_clicks'] / $base) * 100, 1) : 0.0,
            ];
        }

        usort($topAssets, static function (array $a, array $b): int {
            return [$b['cta_clicks'], $b['downloads'], $b['views']]
                <=> [$a['cta_clicks'], $a['downloads'], $a['views']];
        });

        $allDwells = array_values($dwellByVisitorAsset);
        $avgDwellTotal = ! empty($allDwells) ? (int) round(array_sum($allDwells) / count($allDwells)) : 0;

        return [
            'totals' => [
                'views' => $views,
                'unique_visitors' => count($uniqueVisitors),
                'downloads' => $downloads,
                'saves_and_copies' => $savesAndCopies,
                'deep_reads' => count($deepReadVisitors),
                'avg_dwell_seconds' => $avgDwellTotal,
                'modal_shown' => $modalShown,
                'cta_clicks' => $ctaClicks,
                'cta_rate_pct' => $views > 0 ? round(($ctaClicks / $views) * 100, 1) : 0.0,
            ],
            'by_source' => array_slice($bySource, 0, 8),
            'top_assets' => array_slice($topAssets, 0, 15),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function replyAutonomyMetrics(): array
    {
        $teamId = null;
        if (config('laravel-crm.teams') && auth()->check()) {
            $user = auth()->user();
            $resolved = $user->currentTeam->id ?? $user->current_team_id ?? $user->current_crm_team_id ?? null;
            $teamId = $resolved !== null ? (int) $resolved : null;
        }

        $service = $this->replyTriage ?? app(OutreachReplyTriageService::class);

        return $service->approvalMetrics($teamId);
    }

    /**
     * @return array<int, array{id: string, name: string, platform: string}>
     */
    public function availableCampaigns(?string $platform = null, ?string $status = null, ?string $search = null): array
    {
        $normalizedPlatform = $this->normalizePlatform($platform);
        $normalizedStatus = $this->normalizeStatusFilter($status);
        $normalizedSearch = $search !== null && trim($search) !== '' ? trim($search) : null;
        $options = [];

        if ($normalizedPlatform === null || $normalizedPlatform !== self::PLATFORM_EMAIL) {
            $social = LinkedinCampaign::query()
                ->when($normalizedPlatform !== null, fn (Builder $q) => $q->where('platform', $normalizedPlatform))
                ->when($normalizedStatus !== null, fn (Builder $q) => $q->where('status', $normalizedStatus))
                ->when($normalizedSearch !== null, fn (Builder $q) => $q->where('name', 'like', '%'.$normalizedSearch.'%'))
                ->orderBy('name')
                ->get(['id', 'name', 'platform']);

            foreach ($social as $c) {
                $options[] = [
                    'id' => (string) $c->id,
                    'name' => $c->name,
                    'platform' => $c->effectivePlatform(),
                ];
            }
        }

        if ($normalizedPlatform === null || $normalizedPlatform === self::PLATFORM_EMAIL) {
            $email = EmailCampaign::query()
                ->when($normalizedStatus !== null, fn (Builder $q) => $q->where('status', $normalizedStatus))
                ->when($normalizedSearch !== null, fn (Builder $q) => $q->where('name', 'like', '%'.$normalizedSearch.'%'))
                ->orderBy('name')
                ->get(['id', 'name']);

            foreach ($email as $c) {
                $options[] = [
                    'id' => 'email:'.$c->id,
                    'name' => $c->name.' (Email)',
                    'platform' => self::PLATFORM_EMAIL,
                ];
            }
        }

        return $options;
    }

    /**
     * @return array{
     *     provider: string,
     *     model: string,
     *     display_name: string,
     *     reachable: bool,
     *     latency_ms: int|null,
     *     sovereign: bool,
     *     zero_leakage: bool
     * }
     */
    public function aiEngineStatus(): array
    {
        $health = $this->llmClient->healthCheck();
        $provider = (string) ($health['provider'] ?? OutreachLlmClient::PROVIDER_LOCAL_OPENAI);
        $model = (string) ($health['model'] ?? OutreachLlmClient::DEFAULT_LOCAL_MODEL);
        $sovereign = $provider === OutreachLlmClient::PROVIDER_LOCAL_OPENAI;

        return [
            'provider' => $provider,
            'model' => $model,
            'display_name' => $this->formatModelDisplayName($model, $sovereign),
            'reachable' => (bool) ($health['reachable'] ?? false),
            'latency_ms' => isset($health['latency_ms']) ? (int) $health['latency_ms'] : null,
            'sovereign' => $sovereign,
            'zero_leakage' => $sovereign,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function staticAiEngineStatus(): array
    {
        $provider = $this->llmClient->provider();
        $model = $this->llmClient->model();
        $sovereign = $provider === OutreachLlmClient::PROVIDER_LOCAL_OPENAI;

        return [
            'provider' => $provider,
            'model' => $model,
            'display_name' => $this->formatModelDisplayName($model, $sovereign),
            'reachable' => false,
            'latency_ms' => null,
            'sovereign' => $sovereign,
            'zero_leakage' => $sovereign,
        ];
    }

    /**
     * @return Collection<int, LinkedinCampaignRecipient>
     */
    protected function querySocialRecipients(
        ?CarbonInterface $from,
        ?string $platform,
        ?string $campaignFilter,
        ?string $statusFilter = null,
        ?string $searchFilter = null
    ): Collection {
        if ($platform === self::PLATFORM_EMAIL) {
            return collect();
        }

        if ($campaignFilter !== null && str_starts_with($campaignFilter, 'email:')) {
            return collect();
        }

        $query = LinkedinCampaignRecipient::query()
            ->with(['campaign', 'lead.pipelineStage'])
            ->whereHas('campaign', function (Builder $cq) use ($statusFilter, $searchFilter): void {
                if ($statusFilter !== null) {
                    $cq->where('status', $statusFilter);
                }

                if ($searchFilter !== null) {
                    $cq->where('name', 'like', '%'.$searchFilter.'%');
                }
            });

        if ($platform !== null) {
            $query->where(function (Builder $q) use ($platform) {
                $q->where('platform', $platform)
                    ->orWhereHas('campaign', fn (Builder $cq) => $cq->where('platform', $platform));
            });
        }

        if ($campaignFilter !== null) {
            if (is_numeric($campaignFilter)) {
                $query->where('linkedin_campaign_id', (int) $campaignFilter);
            } else {
                $query->whereHas('campaign', fn (Builder $cq) => $cq->where('external_id', $campaignFilter));
            }
        }

        if ($from !== null) {
            $query->where(function (Builder $q) use ($from) {
                $q->where('created_at', '>=', $from)
                    ->orWhere('connect_sent_at', '>=', $from)
                    ->orWhere('connected_at', '>=', $from)
                    ->orWhere('last_dm_sent_at', '>=', $from)
                    ->orWhere('replied_at', '>=', $from);
            });
        }

        return $query->get();
    }

    /**
     * @return Collection<int, EmailCampaignRecipient>
     */
    protected function queryEmailRecipients(
        ?CarbonInterface $from,
        ?string $platform,
        ?string $campaignFilter,
        ?string $statusFilter = null,
        ?string $searchFilter = null
    ): Collection {
        if ($platform !== null && $platform !== self::PLATFORM_EMAIL) {
            return collect();
        }

        if ($campaignFilter !== null && ! str_starts_with($campaignFilter, 'email:')) {
            return collect();
        }

        $query = EmailCampaignRecipient::query()
            ->with(['campaign'])
            ->whereHas('campaign', function (Builder $cq) use ($statusFilter, $searchFilter): void {
                if ($statusFilter !== null) {
                    $cq->where('status', $statusFilter);
                }

                if ($searchFilter !== null) {
                    $cq->where('name', 'like', '%'.$searchFilter.'%');
                }
            });

        if ($campaignFilter !== null && str_starts_with($campaignFilter, 'email:')) {
            $identifier = substr($campaignFilter, 6);
            if (is_numeric($identifier)) {
                $query->where('email_campaign_id', (int) $identifier);
            } else {
                $query->whereHas('campaign', fn (Builder $cq) => $cq->where('external_id', $identifier));
            }
        }

        if ($from !== null) {
            $query->where(function (Builder $q) use ($from) {
                $q->where('created_at', '>=', $from)
                    ->orWhere('sent_at', '>=', $from)
                    ->orWhere('first_opened_at', '>=', $from);
            });
        }

        return $query->get();
    }

    /**
     * @return array{
     *     enrolled: int,
     *     contacted: int,
     *     connected_or_opened: int,
     *     replied: int,
     *     positive_or_qualified: int,
     *     meetings_booked: int,
     *     reply_hours: float|null
     * }
     */
    protected function classifySocialRecipient(LinkedinCampaignRecipient $recipient): array
    {
        $status = (string) $recipient->status;
        $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
        $lead = $recipient->lead;

        $meetingBooked = $this->isMeetingBooked($lead, $metadata);
        $replied = $recipient->replied_at !== null
            || $status === LinkedinCampaignRecipient::STATUS_REPLIED
            || $meetingBooked;
        $positive = $replied && ($meetingBooked || $this->isPositiveOrQualified($lead, $metadata));

        $connected = $recipient->connected_at !== null
            || $replied
            || in_array($status, [
                LinkedinCampaignRecipient::STATUS_CONNECTED,
                LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                LinkedinCampaignRecipient::STATUS_REPLIED,
            ], true);

        $contacted = $recipient->connect_sent_at !== null
            || $recipient->last_dm_sent_at !== null
            || $connected
            || in_array($status, [
                LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
                LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY,
                LinkedinCampaignRecipient::STATUS_CONNECTED,
                LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                LinkedinCampaignRecipient::STATUS_REPLIED,
                LinkedinCampaignRecipient::STATUS_COMPLETED,
            ], true);

        $replyHours = $this->calculateReplyHours($recipient);

        return [
            'enrolled' => 1,
            'contacted' => $contacted ? 1 : 0,
            'connected_or_opened' => $connected ? 1 : 0,
            'replied' => $replied ? 1 : 0,
            'positive_or_qualified' => $positive ? 1 : 0,
            'meetings_booked' => $meetingBooked ? 1 : 0,
            'reply_hours' => $replyHours,
        ];
    }

    /**
     * @return array{
     *     enrolled: int,
     *     contacted: int,
     *     connected_or_opened: int,
     *     replied: int,
     *     positive_or_qualified: int,
     *     meetings_booked: int,
     *     reply_hours: float|null
     * }
     */
    protected function classifyEmailRecipient(EmailCampaignRecipient $recipient, ?Lead $lead): array
    {
        $status = strtolower((string) ($recipient->status ?? ''));
        $contacted = $recipient->sent_at !== null || $status === 'sent';
        $opened = $recipient->first_opened_at !== null || ((int) ($recipient->opens_count ?? 0) > 0);
        $meetingBooked = $this->isMeetingBooked($lead, []);
        $positive = $meetingBooked || $this->isPositiveOrQualified($lead, []);
        $replied = $positive;

        return [
            'enrolled' => 1,
            'contacted' => $contacted ? 1 : 0,
            'connected_or_opened' => $opened ? 1 : 0,
            'replied' => $replied ? 1 : 0,
            'positive_or_qualified' => $positive ? 1 : 0,
            'meetings_booked' => $meetingBooked ? 1 : 0,
            'reply_hours' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function isMeetingBooked(?Lead $lead, array $metadata): bool
    {
        if (! empty($metadata['meeting_booked']) || ! empty($metadata['booked_at'])) {
            return true;
        }

        $stageName = strtolower(trim((string) ($lead?->pipelineStage?->name ?? '')));
        if ($stageName === '' || str_contains($stageName, 'lost') || str_contains($stageName, 'disqualif') || str_contains($stageName, 'not qualified') || str_contains($stageName, 'not interested')) {
            return false;
        }

        foreach (['call scheduled', 'call booked', 'meeting booked', 'meeting scheduled', 'demo booked', 'demo scheduled', 'proposal', 'closed won'] as $needle) {
            if (str_contains($stageName, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    protected function isPositiveOrQualified(?Lead $lead, array $metadata): bool
    {
        $stageName = strtolower(trim((string) ($lead?->pipelineStage?->name ?? '')));
        if ($stageName !== '' && (str_contains($stageName, 'lost') || str_contains($stageName, 'disqualif') || str_contains($stageName, 'not qualified') || str_contains($stageName, 'not interested'))) {
            return false;
        }

        // Authoritative internal AI verdict from ConversationIntelligenceService (v2) when present.
        $intel = is_array($lead?->conversation_intelligence) ? $lead->conversation_intelligence : [];
        if (array_key_exists('qualified_for_offer', $intel)) {
            $aiSentiment = strtolower(trim((string) ($intel['sentiment'] ?? '')));
            $aiTrajectory = strtolower(trim((string) ($intel['sentiment_trajectory'] ?? '')));

            return (bool) $intel['qualified_for_offer']
                && ! in_array($aiSentiment, ['polite_pass', 'negative'], true)
                && $aiTrajectory !== 'cooling';
        }

        if (array_key_exists('qualified_for_offer', $metadata)) {
            $metaSentiment = strtolower(trim((string) ($metadata['sentiment'] ?? '')));
            $metaTrajectory = strtolower(trim((string) ($metadata['sentiment_trajectory'] ?? '')));

            return (bool) $metadata['qualified_for_offer']
                && ! in_array($metaSentiment, ['polite_pass', 'negative'], true)
                && $metaTrajectory !== 'cooling';
        }

        // Fallback for triaged recipients before full conversation intelligence v2 runs.
        $sentiment = strtolower(trim((string) ($metadata['sentiment'] ?? '')));
        $intent = strtoupper(trim((string) ($metadata['reply_intent'] ?? '')));

        if (in_array($sentiment, ['polite_pass', 'negative'], true)
            || in_array($intent, ['POLITE_REPLY', 'NOT_INTERESTED', 'UNSUBSCRIBE', 'OOO'], true)) {
            return false;
        }

        return $sentiment === 'positive' || in_array($intent, ['INTERESTED', 'POSITIVE'], true);
    }

    protected function calculateReplyHours(LinkedinCampaignRecipient $recipient): ?float
    {
        if ($recipient->replied_at === null) {
            return null;
        }

        $touches = array_filter([
            $recipient->connect_sent_at,
            $recipient->last_dm_sent_at,
        ]);

        if (empty($touches)) {
            $firstTouch = $recipient->created_at;
        } else {
            usort($touches, static fn (CarbonInterface $a, CarbonInterface $b) => $a->getTimestamp() <=> $b->getTimestamp());
            $firstTouch = $touches[0];
        }

        if ($firstTouch === null || $recipient->replied_at->lt($firstTouch)) {
            return null;
        }

        $seconds = $firstTouch->diffInSeconds($recipient->replied_at);

        return round($seconds / 3600, 2);
    }

    /**
     * @return array{
     *     enrolled: int,
     *     contacted: int,
     *     connected_or_opened: int,
     *     replied: int,
     *     positive_or_qualified: int,
     *     meetings_booked: int,
     *     reply_hours_samples: array<int, float>
     * }
     */
    protected function emptyBucket(): array
    {
        return [
            'enrolled' => 0,
            'contacted' => 0,
            'connected_or_opened' => 0,
            'replied' => 0,
            'positive_or_qualified' => 0,
            'meetings_booked' => 0,
            'reply_hours_samples' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $bucket
     * @param  array<string, mixed>  $metrics
     */
    protected function accumulate(array &$bucket, array $metrics): void
    {
        $bucket['enrolled'] += $metrics['enrolled'];
        $bucket['contacted'] += $metrics['contacted'];
        $bucket['connected_or_opened'] += $metrics['connected_or_opened'];
        $bucket['replied'] += $metrics['replied'];
        $bucket['positive_or_qualified'] += $metrics['positive_or_qualified'];
        $bucket['meetings_booked'] += $metrics['meetings_booked'];

        if ($metrics['reply_hours'] !== null) {
            $bucket['reply_hours_samples'][] = (float) $metrics['reply_hours'];
        }
    }

    /**
     * @param  array<string, mixed>  $bucket
     * @return array<string, mixed>
     */
    protected function finalizeBucket(array $bucket): array
    {
        $enrolled = (int) $bucket['enrolled'];
        $contacted = (int) $bucket['contacted'];
        $connected = (int) $bucket['connected_or_opened'];
        $replied = (int) $bucket['replied'];
        $positive = (int) $bucket['positive_or_qualified'];
        $booked = (int) $bucket['meetings_booked'];

        $medianHours = $this->median($bucket['reply_hours_samples']);

        return [
            'enrolled' => $enrolled,
            'contacted' => $contacted,
            'connected_or_opened' => $connected,
            'replied' => $replied,
            'positive_or_qualified' => $positive,
            'meetings_booked' => $booked,
            'contact_rate_pct' => $this->safePercent($contacted, $enrolled),
            'connection_or_open_rate_pct' => $this->safePercent($connected, $contacted),
            'reply_rate_pct' => $this->safePercent($replied, $contacted),
            'positive_reply_rate_pct' => $this->safePercent($positive, $replied),
            'booking_rate_of_contacted_pct' => $this->safePercent($booked, $contacted),
            'booking_rate_of_replied_pct' => $this->safePercent($booked, $replied),
            'median_time_to_reply_hours' => $medianHours,
            'median_time_to_reply_label' => $this->formatDurationLabel($medianHours),
        ];
    }

    protected function safePercent(int $numerator, int $denominator): float
    {
        if ($denominator <= 0) {
            return 0.0;
        }

        return round(($numerator / $denominator) * 100, 1);
    }

    /**
     * @param  array<int, float>  $samples
     */
    protected function median(array $samples): ?float
    {
        if (empty($samples)) {
            return null;
        }

        sort($samples, SORT_NUMERIC);
        $count = count($samples);
        $mid = intdiv($count, 2);

        if ($count % 2 === 1) {
            return round($samples[$mid], 1);
        }

        return round(($samples[$mid - 1] + $samples[$mid]) / 2, 1);
    }

    protected function formatDurationLabel(?float $hours): string
    {
        if ($hours === null) {
            return '—';
        }

        if ($hours < 1.0) {
            return ((int) round($hours * 60)).'m';
        }

        if ($hours >= 48.0) {
            return round($hours / 24, 1).'d';
        }

        return number_format($hours, 1).'h';
    }

    protected function normalizeRange(?string $range): string
    {
        $value = strtolower(trim((string) ($range ?? '')));

        return in_array($value, self::RANGES, true) ? $value : self::RANGE_ALL;
    }

    protected function normalizePlatform(?string $platform): ?string
    {
        $value = strtolower(trim((string) ($platform ?? '')));
        if ($value === '' || $value === 'all') {
            return null;
        }

        if ($value === 'twitter') {
            $value = LinkedinCampaign::PLATFORM_X;
        }

        return in_array($value, self::PLATFORMS, true) ? $value : null;
    }

    protected function normalizeCampaignFilter(int|string|null $campaignId): ?string
    {
        if ($campaignId === null) {
            return null;
        }

        $trimmed = trim((string) $campaignId);

        return $trimmed !== '' ? $trimmed : null;
    }

    protected function normalizeStatusFilter(?string $status): ?string
    {
        $value = strtolower(trim((string) ($status ?? '')));
        if ($value === '' || $value === 'all') {
            return null;
        }

        $allowed = [
            LinkedinCampaign::STATUS_ACTIVE,
            LinkedinCampaign::STATUS_PAUSED,
            LinkedinCampaign::STATUS_DRAFT,
            LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
            LinkedinCampaign::STATUS_COMPLETED,
        ];

        return in_array($value, $allowed, true) ? $value : null;
    }

    /**
     * @return Collection<int, LinkedinOutreachEvent>
     */
    protected function querySocialEvents(
        ?CarbonInterface $from,
        ?string $platform,
        ?string $campaignFilter,
        ?string $statusFilter = null,
        ?string $searchFilter = null
    ): Collection {
        if ($platform === self::PLATFORM_EMAIL) {
            return collect();
        }

        if ($campaignFilter !== null && str_starts_with($campaignFilter, 'email:')) {
            return collect();
        }

        $query = LinkedinOutreachEvent::query()
            ->whereIn('action', [
                LinkedinOutreachEvent::ACTION_CONNECT_SENT,
                LinkedinOutreachEvent::ACTION_ACCEPTED,
                LinkedinOutreachEvent::ACTION_DM_SENT,
                LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
            ])
            ->whereHas('campaign', function (Builder $cq) use ($platform, $campaignFilter, $statusFilter, $searchFilter): void {
                if ($platform !== null) {
                    $cq->where('platform', $platform);
                }

                if ($statusFilter !== null) {
                    $cq->where('status', $statusFilter);
                }

                if ($searchFilter !== null) {
                    $cq->where('name', 'like', '%'.$searchFilter.'%');
                }

                if ($campaignFilter !== null) {
                    if (is_numeric($campaignFilter)) {
                        $cq->where('id', (int) $campaignFilter);
                    } else {
                        $cq->where('external_id', $campaignFilter);
                    }
                }
            });

        if ($from !== null) {
            $query->where('occurred_at', '>=', $from);
        }

        return $query
            ->orderBy('occurred_at')
            ->get(['action', 'step', 'occurred_at']);
    }

    /**
     * @param  Collection<int, LinkedinOutreachEvent>  $events
     * @return array{labels: array<int, string>, connects: array<int, int>, accepted: array<int, int>, dms: array<int, int>, replies: array<int, int>}
     */
    protected function buildDailyTrend(
        Collection $events,
        string $range,
        ?CarbonInterface $from,
        Carbon $now
    ): array {
        $endDay = $now->copy()->startOfDay();

        if ($from !== null) {
            $startDay = $from->copy()->startOfDay();
        } elseif ($events->isNotEmpty() && $events->first()->occurred_at !== null) {
            $earliest = Carbon::parse($events->first()->occurred_at)->startOfDay();
            $minStart = $endDay->copy()->subDays(29);
            $startDay = $earliest->lt($minStart) ? $minStart : $earliest;
        } else {
            $startDay = $endDay->copy()->subDays(13);
        }

        $days = [];
        $cursor = $startDay->copy();
        while ($cursor->lte($endDay)) {
            $key = $cursor->format('Y-m-d');
            $days[$key] = [
                'label' => $cursor->format('M j'),
                'connects' => 0,
                'accepted' => 0,
                'dms' => 0,
                'replies' => 0,
            ];
            $cursor->addDay();
        }

        foreach ($events as $event) {
            if ($event->occurred_at === null) {
                continue;
            }
            $dayKey = Carbon::parse($event->occurred_at)->format('Y-m-d');
            if (! isset($days[$dayKey])) {
                continue;
            }

            match ($event->action) {
                LinkedinOutreachEvent::ACTION_CONNECT_SENT => $days[$dayKey]['connects']++,
                LinkedinOutreachEvent::ACTION_ACCEPTED => $days[$dayKey]['accepted']++,
                LinkedinOutreachEvent::ACTION_DM_SENT => $days[$dayKey]['dms']++,
                LinkedinOutreachEvent::ACTION_REPLY_RECEIVED => $days[$dayKey]['replies']++,
                default => null,
            };
        }

        return [
            'labels' => array_values(array_column($days, 'label')),
            'connects' => array_values(array_column($days, 'connects')),
            'accepted' => array_values(array_column($days, 'accepted')),
            'dms' => array_values(array_column($days, 'dms')),
            'replies' => array_values(array_column($days, 'replies')),
        ];
    }

    /**
     * @param  Collection<int, LinkedinOutreachEvent>  $events
     * @return array{labels: array<int, string>, sent: array<int, int>, replies: array<int, int>, reply_rate_pct: array<int, float>}
     */
    protected function buildStepAttribution(Collection $events): array
    {
        $maxStep = 0;
        $sentByStep = [];
        $repliesByStep = [];

        foreach ($events as $event) {
            $step = (int) ($event->step ?? 0);
            if ($step < 1) {
                continue;
            }
            $maxStep = max($maxStep, min($step, 10));

            if (in_array($event->action, [LinkedinOutreachEvent::ACTION_CONNECT_SENT, LinkedinOutreachEvent::ACTION_DM_SENT], true)) {
                $sentByStep[$step] = ($sentByStep[$step] ?? 0) + 1;
            } elseif ($event->action === LinkedinOutreachEvent::ACTION_REPLY_RECEIVED) {
                $repliesByStep[$step] = ($repliesByStep[$step] ?? 0) + 1;
            }
        }

        if ($maxStep === 0) {
            return ['labels' => [], 'sent' => [], 'replies' => [], 'reply_rate_pct' => []];
        }

        $labels = [];
        $sent = [];
        $replies = [];
        $replyRates = [];

        for ($s = 1; $s <= $maxStep; $s++) {
            $sCount = $sentByStep[$s] ?? 0;
            $rCount = $repliesByStep[$s] ?? 0;
            $labels[] = $s === 1 ? 'Step 1 (Connect)' : "Step {$s}";
            $sent[] = $sCount;
            $replies[] = $rCount;
            $replyRates[] = $sCount > 0 ? round(($rCount / $sCount) * 100, 1) : 0.0;
        }

        return [
            'labels' => $labels,
            'sent' => $sent,
            'replies' => $replies,
            'reply_rate_pct' => $replyRates,
        ];
    }

    protected function resolveRangeStart(string $range, Carbon $now): ?Carbon
    {
        return match ($range) {
            self::RANGE_7D => $now->copy()->subDays(7),
            self::RANGE_30D => $now->copy()->subDays(30),
            self::RANGE_90D => $now->copy()->subDays(90),
            default => null,
        };
    }

    protected function platformLabel(string $platform): string
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_LINKEDIN => 'LinkedIn',
            LinkedinCampaign::PLATFORM_SKOOL => 'Skool',
            LinkedinCampaign::PLATFORM_X => 'X',
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'Instagram',
            LinkedinCampaign::PLATFORM_FACEBOOK => 'Facebook',
            self::PLATFORM_EMAIL => 'Email',
            default => ucfirst($platform),
        };
    }

    protected function formatModelDisplayName(string $model, bool $sovereign): string
    {
        if (stripos($model, 'qwen3-4b') !== false) {
            return $sovereign ? 'Qwen3-4B Local' : 'Qwen3-4B';
        }

        $short = preg_replace('/-Instruct.*$/i', '', $model) ?: $model;

        return $sovereign ? trim($short).' Local' : trim($short);
    }
}
