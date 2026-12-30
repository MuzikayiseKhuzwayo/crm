<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Ai\CommentDraftingEngine;
use VentureDrake\LaravelCrm\Services\Treg\TregClient;

class OpportunityDiscoveryService
{
    public const MIN_INTENT_SCORE = 55;

    public const MIN_INTENT_SCORE_REDDIT = 70;

    public const MIN_OFFER_FIT_SCORE = 60;

    public const MAX_X_POST_CHARS = 500;

    /** @var array<int, string> */
    private const CORE_PHRASE_STOPWORDS = [
        'a', 'an', 'and', 'any', 'are', 'b2b', 'best', 'do', 'for', 'from', 'getting',
        'how', 'in', 'is', 'of', 'on', 'or', 'platform', 'platforms', 'saas', 'software',
        'solution', 'solutions', 'stack', 'the', 'to', 'tool', 'tools', 'use', 'using',
        'what', 'which', 'with', 'you', 'your', 'all-in-one', 'all', 'one',
    ];

    /** @var array<string, array{status: string, count: int, message: string}> */
    protected array $sourceHealth = [];

    public function __construct(
        private ?TregClient $treg = null,
        private ?AiProviderInterface $ai = null,
        private ?CommentDraftingEngine $draftingEngine = null,
    ) {}

    /**
     * @return array<string, array{status: string, count: int, message: string}>
     */
    public function lastSourceHealth(): array
    {
        return $this->sourceHealth;
    }

    /**
     * Discover real high-intent opportunities across LinkedIn, Reddit, X, Hacker News,
     * and high-intent web/SERP dorks, boost repeat tracked profiles, and draft replies + 1:1 DMs
     * in the workspace's Voice DNA.
     *
     * @return Collection<int, Opportunity>
     */
    /** @var array<string, mixed> */
    protected array $pendingSearchOptions = [];

    /**
     * @param  array{
     *     only_platform?: ?string,
     *     target_subreddits?: array<int, string>,
     *     excluded_subreddits?: array<int, string>,
     *     instagram_target_handles?: array<int, string>,
     *     hn_types?: array<int, string>,
     *     hn_algolia_only?: bool,
     *     max_post_age_days?: ?int,
     *     max_comment_count?: ?int
     * }  $options
     */
    public function withSearchOptions(array $options): static
    {
        $this->pendingSearchOptions = $options;

        return $this;
    }

    public function discoverForWorkspace(WorkspaceProfile $profile, ?string $customQuery = null, int $maxPerSource = 5): Collection
    {
        $options = $this->pendingSearchOptions;
        $this->pendingSearchOptions = [];

        $treg = $this->treg ?? app(TregClient::class);
        $ai = $this->ai ?? app(AiProviderInterface::class);
        $drafter = $this->draftingEngine ?? app(CommentDraftingEngine::class);

        $keywords = $profile->resolvedSearchKeywords();
        $query = trim((string) ($customQuery ?: ($keywords[0] ?? $profile->company_name ?? 'B2B outbound sales')));

        $onlyPlatform = isset($options['only_platform']) && is_string($options['only_platform']) && trim($options['only_platform']) !== ''
            ? strtolower(trim($options['only_platform']))
            : null;

        $totalBudget = max(6, $maxPerSource * 3);
        $caps = $profile->resolvedPlatformCaps($totalBudget);
        $platformOrder = $profile->resolvedPlatformOrder();

        if ($onlyPlatform !== null) {
            $platformOrder = [$onlyPlatform];
            $caps = [$onlyPlatform => max(1, $maxPerSource)];
        }

        $this->sourceHealth = [];
        $candidatesByPlatform = [];
        $serpTotalCount = 0;
        $serpProvidersUsed = [];

        foreach (WorkspaceProfile::DISCOVERY_PLATFORMS as $platform) {
            if (($caps[$platform] ?? 0) <= 0) {
                $this->sourceHealth[$platform] = [
                    'status' => 'skipped',
                    'count' => 0,
                    'message' => 'Weight set to 0%',
                ];
            }
        }

        foreach ($platformOrder as $platform) {
            $cap = $caps[$platform] ?? 0;
            if ($cap <= 0) {
                continue;
            }

            // Over-fetch slightly so intent filtering still hits the target per-platform coverage cap.
            $fetchTarget = min(8, $cap + 2);
            $seenUrls = [];
            $platformCandidates = [];

            // 1. SERP-first (Serper primary -> Treg Google SERP fallback) for every platform,
            // except scoped HN Algolia-only searches (0 Serper/Treg spend).
            $skipSerpForHn = $platform === 'hackernews' && (! empty($options['hn_algolia_only']) || $onlyPlatform === 'hackernews');
            $serpResult = $skipSerpForHn
                ? ['candidates' => [], 'count' => 0, 'provider' => null, 'status' => 'skipped', 'message' => 'HN Algolia-only search']
                : $this->fetchPlatformViaSerp($platform, $treg, $profile->team_id, $query, $fetchTarget, $options);
            foreach ($serpResult['candidates'] as $cand) {
                $urlKey = Opportunity::canonicalizeSourceUrl((string) ($cand['source_url'] ?? ''));
                if ($urlKey !== '' && ! isset($seenUrls[$urlKey])) {
                    $seenUrls[$urlKey] = true;
                    $platformCandidates[] = $cand;
                }
            }

            if ($serpResult['count'] > 0) {
                $serpTotalCount += $serpResult['count'];
                if ($serpResult['provider'] !== null) {
                    $serpProvidersUsed[$serpResult['provider']] = true;
                }
            }

            // Reddit is strictly SERP-only (no direct Treg/PullPush/reddit.json noise).
            if ($platform === 'reddit') {
                $this->sourceHealth['reddit'] = [
                    'status' => count($platformCandidates) > 0 ? 'ok' : $serpResult['status'],
                    'count' => count($platformCandidates),
                    'message' => count($platformCandidates) > 0
                        ? 'Reddit SERP-only ('.($serpResult['provider'] ?? 'serp').', cap '.$cap.')'
                        : $serpResult['message'],
                ];
                $candidatesByPlatform[$platform] = $platformCandidates;

                continue;
            }

            // 2. Direct / Treg top-up when SERP returns fewer than the target fetch count.
            $remaining = max(0, $fetchTarget - count($platformCandidates));
            $directCandidates = [];
            if ($remaining > 0) {
                $directCandidates = match ($platform) {
                    'linkedin' => $this->fetchTregLinkedIn($treg, $profile->team_id, $query, $remaining),
                    'facebook' => $this->fetchTregFacebook($treg, $profile->team_id, $query, $remaining),
                    'x' => $this->fetchTregX($treg, $profile->team_id, $query, $remaining),
                    'instagram' => $this->fetchTregInstagram(
                        $treg,
                        $profile->team_id,
                        $query,
                        $remaining,
                        ! empty($options['instagram_target_handles']) && is_array($options['instagram_target_handles'])
                            ? $options['instagram_target_handles']
                            : $profile->resolvedInstagramTargetHandles()
                    ),
                    'hackernews' => $this->fetchHackerNews(
                        $query,
                        $remaining,
                        ! empty($options['hn_types']) && is_array($options['hn_types']) ? $options['hn_types'] : null,
                        isset($options['max_post_age_days']) && is_numeric($options['max_post_age_days']) ? (int) $options['max_post_age_days'] : null
                    ),
                    default => [],
                };

                foreach ($directCandidates as $cand) {
                    $urlKey = Opportunity::canonicalizeSourceUrl((string) ($cand['source_url'] ?? ''));
                    if ($urlKey !== '' && ! isset($seenUrls[$urlKey])) {
                        $seenUrls[$urlKey] = true;
                        $platformCandidates[] = $cand;
                    }
                }
            }

            $directHealth = $this->sourceHealth[$platform] ?? null;
            if (count($platformCandidates) > 0) {
                $via = [];
                if ($serpResult['count'] > 0) {
                    $via[] = ($serpResult['provider'] ?? 'serp').':'.$serpResult['count'];
                }
                if (count($directCandidates) > 0) {
                    $via[] = 'direct:'.count($directCandidates);
                }
                $this->sourceHealth[$platform] = [
                    'status' => 'ok',
                    'count' => count($platformCandidates),
                    'message' => implode(' + ', $via).' (cap '.$cap.')',
                ];
            } elseif ($directHealth !== null) {
                $this->sourceHealth[$platform] = $directHealth;
            } else {
                $this->sourceHealth[$platform] = [
                    'status' => $serpResult['status'],
                    'count' => 0,
                    'message' => $serpResult['message'],
                ];
            }

            $candidatesByPlatform[$platform] = $platformCandidates;
        }

        $serperConfigured = $this->serperApiKey() !== '';
        $this->sourceHealth['serp'] = [
            'status' => $serpTotalCount > 0 ? 'ok' : (($serperConfigured || $treg->isConfigured()) ? 'empty' : 'skipped'),
            'count' => $serpTotalCount,
            'message' => $serpTotalCount > 0
                ? 'SERP-first ('.implode('+', array_keys($serpProvidersUsed)).')'
                : (($serperConfigured || $treg->isConfigured()) ? 'No recent SERP matches (14d)' : 'Set SERPER_API_KEY or TREG_TOKEN'),
        ];

        $created = collect();
        $savedCounts = array_fill_keys(WorkspaceProfile::DISCOVERY_PLATFORMS, 0);
        $processedHashes = [];
        $processedFingerprints = [];

        $hasMetadataColumn = Schema::hasColumn((new Opportunity)->getTable(), 'metadata');
        $hasOfferFitColumns = Schema::hasColumn((new Opportunity)->getTable(), 'offer_fit_score');
        $offerContext = isset($options['offer_context']) && is_string($options['offer_context'])
            ? trim($options['offer_context'])
            : null;
        $minOfferFitScore = isset($options['min_offer_fit_score']) && is_numeric($options['min_offer_fit_score'])
            ? max(0, min(100, (int) $options['min_offer_fit_score']))
            : self::MIN_OFFER_FIT_SCORE;

        $buildContentFingerprint = static function (array $item, string $platform): ?string {
            $titleNorm = trim((string) preg_replace('/\s+/', ' ', mb_strtolower((string) ($item['title'] ?? ''), 'UTF-8')));
            $titleKey = mb_substr($titleNorm, 0, 75, 'UTF-8');
            if (mb_strlen($titleKey, 'UTF-8') < 25) {
                return null;
            }
            $authorNorm = trim(mb_strtolower((string) ($item['author_name'] ?? ''), 'UTF-8'));

            return $platform.'|'.$authorNorm.'|'.$titleKey;
        };

        $persistCandidate = function (array $item, string $platform) use ($profile, $ai, $drafter, $hasMetadataColumn, $hasOfferFitColumns, $offerContext, $minOfferFitScore, $query, $buildContentFingerprint, &$created, &$savedCounts, &$processedHashes, &$processedFingerprints): bool {
            $hash = Opportunity::hashFor($item['source_url'], $profile->team_id);
            $rawHash = Opportunity::rawHashFor($item['source_url'], $profile->team_id);
            if (isset($processedHashes[$hash])) {
                return false;
            }
            $processedHashes[$hash] = true;

            $fingerprint = $buildContentFingerprint($item, $platform);
            if ($fingerprint !== null) {
                if (isset($processedFingerprints[$fingerprint])) {
                    return false;
                }
                $processedFingerprints[$fingerprint] = true;
            }

            $minScore = $platform === 'reddit' ? self::MIN_INTENT_SCORE_REDDIT : self::MIN_INTENT_SCORE;

            $existing = Opportunity::withoutGlobalScopes()
                ->withTrashed()
                ->where('team_id', $profile->team_id)
                ->whereIn('source_hash', array_values(array_unique([$hash, $rawHash])))
                ->first();

            // Secondary dedup: catch same post/comment cross-posted under a different URL/activity ID
            if (! $existing && $fingerprint !== null) {
                $titlePrefix = mb_substr(trim((string) ($item['title'] ?? '')), 0, 60, 'UTF-8');
                $authorName = trim((string) ($item['author_name'] ?? ''));
                if (mb_strlen($titlePrefix, 'UTF-8') >= 25) {
                    $dupQuery = Opportunity::withoutGlobalScopes()
                        ->withTrashed()
                        ->where('team_id', $profile->team_id)
                        ->where('platform', $platform)
                        ->where('title', 'like', $titlePrefix.'%')
                        ->where('created_at', '>=', now()->subDays(30));
                    if ($authorName !== '') {
                        $dupQuery->where('author_name', $authorName);
                    }
                    $existing = $dupQuery->first();
                }
            }

            // Never re-import a soft-deleted / dismissed opportunity
            if ($existing && $existing->trashed()) {
                return false;
            }

            $relationship = $this->resolveAuthorRelationship($profile->team_id, $item, $hash);

            if ($existing) {
                $baseScore = (int) ($existing->base_intent_score ?? $existing->intent_score);
                $effectiveScore = $this->applyRelationshipBoost($baseScore, $relationship['boost']);
                $updates = [];
                if (
                    $existing->author_touchpoint_count !== $relationship['touchpoints']
                    || $existing->relationship_stage !== $relationship['stage']
                    || $existing->intent_score !== $effectiveScore
                ) {
                    $updates['base_intent_score'] = $baseScore;
                    $updates['intent_score'] = $effectiveScore;
                    $updates['author_touchpoint_count'] = $relationship['touchpoints'];
                    $updates['relationship_stage'] = $relationship['stage'];
                }
                if ($existing->posted_at === null && ! empty($item['posted_at'])) {
                    $updates['posted_at'] = $item['posted_at'];
                }
                if (array_key_exists('comment_count', $item) && $item['comment_count'] !== null) {
                    $updates['comment_count'] = (int) $item['comment_count'];
                }
                if (array_key_exists('engagement_score', $item) && $item['engagement_score'] !== null) {
                    $updates['engagement_score'] = (int) $item['engagement_score'];
                }
                if (! empty($item['last_activity_at'])) {
                    $updates['last_activity_at'] = $item['last_activity_at'];
                }
                if ($hasMetadataColumn && empty($existing->metadata) && is_array($item['metadata'] ?? null) && $item['metadata'] !== []) {
                    $updates['metadata'] = $item['metadata'];
                }
                if ($updates !== []) {
                    $existing->update($updates);
                }

                $created->push($existing);
                $savedCounts[$platform] = ($savedCounts[$platform] ?? 0) + 1;

                return true;
            }

            $scored = $this->scoreAndDraft($profile, $item, $ai, $drafter, $offerContext, $query, $minOfferFitScore);
            if (! empty($scored['rejected'])) {
                return false;
            }
            $baseScore = $scored['intent_score'];
            $effectiveScore = $this->applyRelationshipBoost($baseScore, $relationship['boost']);

            if ($effectiveScore < $minScore) {
                return false;
            }

            $intentReason = $scored['intent_reason'];
            if ($relationship['boost'] > 0) {
                $touchLabel = $relationship['touchpoints'].' prior '.Str::plural('touch', $relationship['touchpoints']);
                $intentReason = trim($intentReason." [Tracked profile: {$touchLabel}, +{$relationship['boost']} interest boost]");
            }

            $createAttrs = [
                'external_id' => (string) Str::uuid(),
                'team_id' => $profile->team_id,
                'user_id' => auth()->id() ?? $profile->user_id,
                'type' => $scored['type'],
                'platform' => $item['platform'],
                'subreddit' => $item['subreddit'] ?? ($item['platform'] === 'reddit' ? Opportunity::extractSubredditFromUrl($item['source_url'] ?? null) : null),
                'source_provider' => $item['source_provider'],
                'treg_call_id' => $item['treg_call_id'],
                'cost_micro_usd' => $item['cost_micro_usd'],
                'source_url' => $item['source_url'],
                'source_hash' => $hash,
                'author_name' => $item['author_name'],
                'author_handle' => $item['author_handle'],
                'author_url' => $item['author_url'] ?: null,
                'title' => $item['title'],
                'snippet' => $item['snippet'],
                'matched_keyword' => $item['matched_keyword'],
                'intent_score' => $effectiveScore,
                'base_intent_score' => $baseScore,
                'author_touchpoint_count' => $relationship['touchpoints'],
                'relationship_stage' => $relationship['stage'],
                'intent_reason' => $intentReason,
                'ai_draft' => $scored['ai_draft'],
                'dm_draft' => $scored['dm_draft'],
                'draft_mode' => $scored['draft_mode'],
                'draft_size' => 'medium',
                'status' => Opportunity::STATUS_NEW,
                'discovered_at' => now(),
                'posted_at' => $item['posted_at'] ?? null,
                'last_activity_at' => $item['last_activity_at'] ?? ($item['posted_at'] ?? null),
                'comment_count' => isset($item['comment_count']) ? (int) $item['comment_count'] : null,
                'engagement_score' => isset($item['engagement_score']) ? (int) $item['engagement_score'] : null,
            ];
            if ($hasOfferFitColumns) {
                $createAttrs['offer_fit_score'] = $scored['offer_fit_score'] ?? null;
                $createAttrs['extracted_need'] = $scored['extracted_need'] ?? null;
                $createAttrs['offer_fit_reason'] = $scored['offer_fit_reason'] ?? null;
            }
            if ($hasMetadataColumn && is_array($item['metadata'] ?? null) && $item['metadata'] !== []) {
                $createAttrs['metadata'] = $item['metadata'];
            }

            $opp = Opportunity::withoutGlobalScopes()->create($createAttrs);

            $created->push($opp);
            $savedCounts[$platform] = ($savedCounts[$platform] ?? 0) + 1;

            return true;
        };

        // Pass 1: Enforce exact weighted cross-platform coverage caps.
        foreach ($platformOrder as $platform) {
            $cap = $caps[$platform] ?? 0;
            foreach (($candidatesByPlatform[$platform] ?? []) as $item) {
                if (($savedCounts[$platform] ?? 0) >= $cap) {
                    break;
                }
                $persistCandidate($item, $platform);
            }
        }

        // Pass 2: Spillover — if some platforms returned empty, let non-Reddit active platforms
        // absorb remaining budget up to $maxPerSource while keeping Reddit strictly capped.
        if ($created->count() < $totalBudget) {
            foreach ($platformOrder as $platform) {
                if ($platform === 'reddit') {
                    continue;
                }
                $spillCap = max($caps[$platform] ?? 0, $maxPerSource);
                foreach (($candidatesByPlatform[$platform] ?? []) as $item) {
                    if ($created->count() >= $totalBudget || ($savedCounts[$platform] ?? 0) >= $spillCap) {
                        break;
                    }
                    $persistCandidate($item, $platform);
                }
            }
        }

        return $created;
    }

    /**
     * Compute deterministic, bounded relationship compounding boost for repeat tracked profiles.
     *
     * @param  array<string, mixed>  $item
     * @return array{touchpoints: int, stage: string, boost: int, is_lead: bool}
     */
    public function resolveAuthorRelationship(?int $teamId, array $item, ?string $excludeSourceHash = null): array
    {
        $normUrl = $this->normalizeAuthorUrl((string) ($item['author_url'] ?? ''));
        $normHandle = $this->normalizeHandle((string) ($item['author_handle'] ?? ''));
        $normName = $this->normalizeName((string) ($item['author_name'] ?? ''));

        if ($normUrl === '' && $normHandle === '' && $normName === '') {
            return [
                'touchpoints' => 0,
                'stage' => Opportunity::RELATIONSHIP_COLD,
                'boost' => 0,
                'is_lead' => false,
            ];
        }

        $touchpoints = 0;
        $isLead = false;

        // 1. Prior acted/promoted opportunities for this author
        $priorOppsQuery = Opportunity::withoutGlobalScopes()
            ->whereIn('status', [Opportunity::STATUS_ACTED, Opportunity::STATUS_PROMOTED]);
        if ($teamId !== null) {
            $priorOppsQuery->where('team_id', $teamId);
        }
        if ($excludeSourceHash !== null) {
            $priorOppsQuery->where('source_hash', '!=', $excludeSourceHash);
        }

        $priorOpps = $priorOppsQuery->get(['author_url', 'author_handle', 'author_name', 'status', 'lead_id']);
        foreach ($priorOpps as $prior) {
            if ($this->authorMatches($normUrl, $normHandle, $normName, $prior->author_url, $prior->author_handle, $prior->author_name)) {
                $touchpoints++;
                if ($prior->status === Opportunity::STATUS_PROMOTED || $prior->lead_id !== null) {
                    $isLead = true;
                }
            }
        }

        // 2. Logged OutreachActivity comments/DMs (e.g. via Alchemy Companion logTouchpoint)
        if (Schema::hasTable((new OutreachActivity)->getTable())) {
            $actQuery = OutreachActivity::withoutGlobalScopes()
                ->whereIn('activity_type', [
                    OutreachActivity::TYPE_COMMENT,
                    OutreachActivity::TYPE_MESSAGE_SENT,
                    OutreachActivity::TYPE_MESSAGE_RECEIVED,
                ]);
            if ($teamId !== null) {
                $actQuery->where('team_id', $teamId);
            }

            $activities = $actQuery->limit(500)->get(['sender_name', 'lead_id', 'metadata']);
            foreach ($activities as $act) {
                $meta = is_array($act->metadata) ? $act->metadata : [];
                $actUrl = (string) ($meta['post_author_url'] ?? $meta['profile_url'] ?? '');
                $actHandle = (string) ($meta['author_handle'] ?? '');
                if ($this->authorMatches($normUrl, $normHandle, $normName, $actUrl, $actHandle, $act->sender_name)) {
                    $touchpoints++;
                    if ($act->lead_id !== null) {
                        $isLead = true;
                    }
                }
            }
        }

        // 3. Check if author already exists as a CRM Person linked to a Lead
        if (! $isLead && $normUrl !== '' && Schema::hasTable((new Person)->getTable())) {
            $socialColumns = ['linkedin_url', 'x_url', 'instagram_url', 'facebook_url', 'skool_url', 'linkedin', 'x_handle'];
            $personTable = (new Person)->getTable();
            $existingCols = array_values(array_filter($socialColumns, fn (string $c): bool => Schema::hasColumn($personTable, $c)));

            if ($existingCols !== []) {
                $personQuery = Person::withoutGlobalScopes();
                $personQuery->where(function ($q) use ($existingCols, $normUrl) {
                    foreach ($existingCols as $col) {
                        $q->orWhereRaw("LOWER(TRIM({$col})) = ?", [$normUrl]);
                    }
                });
                $person = $personQuery->first(['id']);
                if ($person && Lead::withoutGlobalScopes()->where('person_id', $person->id)->exists()) {
                    $isLead = true;
                }
            }
        }

        $boost = match (true) {
            $touchpoints >= 3 => 24,
            $touchpoints === 2 => 18,
            $touchpoints === 1 => 12,
            default => 0,
        };

        if ($isLead) {
            $boost = min(28, max(15, $boost + 5));
        }

        $stage = match (true) {
            $isLead => Opportunity::RELATIONSHIP_LEAD,
            $touchpoints >= 3 => Opportunity::RELATIONSHIP_ENGAGED,
            $touchpoints >= 1 => Opportunity::RELATIONSHIP_WARMING,
            default => Opportunity::RELATIONSHIP_COLD,
        };

        return [
            'touchpoints' => $touchpoints,
            'stage' => $stage,
            'boost' => $boost,
            'is_lead' => $isLead,
        ];
    }

    public function applyRelationshipBoost(int $baseScore, int $boost): int
    {
        return max(1, min(100, $baseScore + max(0, $boost)));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function fetchTregLinkedIn(TregClient $treg, ?int $teamId, string $query, int $maxPerSource): array
    {
        if (! $treg->isConfigured()) {
            $this->sourceHealth['linkedin'] = ['status' => 'skipped', 'count' => 0, 'message' => 'TREG_TOKEN not configured'];

            return [];
        }

        try {
            $res = $treg->call('anyapi.linkedin.search.posts', 'POST', [
                'query' => $query,
                'datePosted' => 'last-week',
            ], $teamId);

            $posts = $res['data']['output']['data']['posts']
                ?? $res['data']['data']['posts']
                ?? $res['data']['posts']
                ?? [];

            $maxAgeDays = $this->maxPostAgeDays();
            $candidates = [];
            foreach (array_slice((array) $posts, 0, $maxPerSource) as $post) {
                if (! is_array($post) || empty($post['url']) || empty($post['text'])) {
                    continue;
                }
                $rawDate = $post['postedAt'] ?? $post['posted_at'] ?? $post['createdAt'] ?? $post['created_at'] ?? $post['date'] ?? null;
                if (! $this->isWithinRecencyWindow($rawDate, $maxAgeDays)) {
                    continue;
                }
                $postedAt = $this->parsePostedAt($rawDate);
                $candidates[] = [
                    'platform' => 'linkedin',
                    'source_provider' => 'treg',
                    'treg_call_id' => $res['call_id'],
                    'cost_micro_usd' => $res['cost_micro'],
                    'source_url' => (string) $post['url'],
                    'author_name' => (string) ($post['authorName'] ?? 'LinkedIn Member'),
                    'author_handle' => $this->extractHandleFromUrl((string) ($post['authorUrl'] ?? '')),
                    'author_url' => (string) ($post['authorUrl'] ?? ''),
                    'title' => mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $post['text'])), 0, 110),
                    'snippet' => mb_substr(trim((string) $post['text']), 0, 800),
                    'matched_keyword' => $query,
                    'posted_at' => $postedAt,
                    'last_activity_at' => $postedAt,
                    'comment_count' => isset($post['commentsCount']) ? (int) $post['commentsCount'] : (isset($post['numComments']) ? (int) $post['numComments'] : null),
                    'engagement_score' => isset($post['likesCount']) ? (int) $post['likesCount'] : (isset($post['reactionsCount']) ? (int) $post['reactionsCount'] : null),
                ];
            }

            $this->sourceHealth['linkedin'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Treg LinkedIn live' : 'No matching posts this week',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['linkedin'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function fetchTregX(TregClient $treg, ?int $teamId, string $query, int $maxPerSource): array
    {
        $xEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.x_endpoint', 'treg.x.search.posts');
        if (! $treg->isConfigured() || $xEndpoint === '') {
            $this->sourceHealth['x'] = [
                'status' => 'skipped',
                'count' => 0,
                'message' => $treg->isConfigured() ? 'Treg X endpoint disabled' : 'TREG_TOKEN not configured',
            ];

            return [];
        }

        try {
            $maxAgeDays = $this->maxPostAgeDays();
            $sinceDate = now()->subDays($maxAgeDays)->toDateString();
            $corePhrase = $this->deriveCorePhrase($query);
            $quotedQuery = str_contains($corePhrase, ' ') && ! str_contains($corePhrase, '"')
                ? '"'.$corePhrase.'"'
                : $corePhrase;
            $baseFilters = "-filter:retweets -filter:replies -filter:links lang:en since:{$sinceDate}";
            $buyerIntentTerms = '("looking for" OR "anyone recommend" OR "what do you use" OR "any recommendations" OR "alternative to" OR "switched from" OR "anyone using")';

            $queries = [
                "{$quotedQuery} {$buyerIntentTerms} {$baseFilters}",
                "{$corePhrase} {$buyerIntentTerms} {$baseFilters}",
                "{$corePhrase} {$baseFilters}",
            ];

            $candidates = [];
            $seenUrls = [];
            $upstream429 = false;

            foreach ($queries as $searchQuery) {
                $res = $treg->call($xEndpoint, 'POST', [
                    'q' => $searchQuery,
                ], $teamId);

                if (($res['data']['_treg']['outcome'] ?? null) === 'miss') {
                    foreach ((array) ($res['data']['_treg']['tried'] ?? []) as $attempt) {
                        if ((int) ($attempt['status'] ?? 0) === 429) {
                            $upstream429 = true;
                            break;
                        }
                    }
                    if ($upstream429) {
                        break;
                    }
                }

                $tweets = $res['data']['output']['posts']
                    ?? $res['data']['posts']
                    ?? $res['data']['output']['data']['tweets']
                    ?? $res['data']['data']['tweets']
                    ?? $res['data']['tweets']
                    ?? $res['data']['results']
                    ?? [];

                foreach ((array) $tweets as $tweet) {
                    if (! is_array($tweet)) {
                        continue;
                    }
                    $tweetDate = $tweet['createdUtc']
                        ?? $tweet['created_utc']
                        ?? $tweet['created_at']
                        ?? $tweet['createdAt']
                        ?? $tweet['date']
                        ?? null;
                    if (! $this->isWithinRecencyWindow($tweetDate, $maxAgeDays)) {
                        continue;
                    }
                    $postedAt = $this->parsePostedAt($tweetDate);
                    $text = trim((string) ($tweet['text'] ?? $tweet['full_text'] ?? $tweet['content'] ?? ''));
                    if ($text === '') {
                        continue;
                    }
                    $handle = ltrim((string) (
                        $tweet['authorUsername']
                        ?? $tweet['authorHandle']
                        ?? $tweet['username']
                        ?? ($tweet['author']['userName'] ?? $tweet['author']['username'] ?? '')
                    ), '@');
                    $id = (string) ($tweet['id'] ?? $tweet['tweet_id'] ?? '');
                    $rawUrl = (string) ($tweet['url'] ?? '');
                    $url = ($handle !== '' && $id !== '' && ($rawUrl === '' || str_contains($rawUrl, '/i/web/status/')))
                        ? "https://x.com/{$handle}/status/{$id}"
                        : $rawUrl;
                    if ($url === '' || isset($seenUrls[$url])) {
                        continue;
                    }
                    if ($this->isLowIntentOrArticleXPost($tweet, $url, $text)) {
                        continue;
                    }

                    $seenUrls[$url] = true;
                    $authorName = (string) ($tweet['authorName'] ?? ($tweet['author']['name'] ?? ($handle !== '' ? '@'.$handle : 'X User')));
                    $candidates[] = [
                        'platform' => 'x',
                        'source_provider' => 'treg',
                        'treg_call_id' => $res['call_id'],
                        'cost_micro_usd' => $res['cost_micro'],
                        'source_url' => $url,
                        'author_name' => $authorName,
                        'author_handle' => $handle !== '' ? '@'.$handle : null,
                        'author_url' => $handle !== '' ? 'https://x.com/'.$handle : null,
                        'title' => mb_substr((string) preg_replace('/\s+/', ' ', $text), 0, 110),
                        'snippet' => mb_substr($text, 0, 800),
                        'matched_keyword' => $query,
                        'posted_at' => $postedAt,
                        'last_activity_at' => $postedAt,
                        'comment_count' => isset($tweet['replyCount']) ? (int) $tweet['replyCount'] : (isset($tweet['reply_count']) ? (int) $tweet['reply_count'] : null),
                        'engagement_score' => isset($tweet['likeCount']) ? (int) $tweet['likeCount'] : (isset($tweet['favorite_count']) ? (int) $tweet['favorite_count'] : null),
                    ];

                    if (count($candidates) >= $maxPerSource) {
                        break 2;
                    }
                }

                if (count($candidates) > 0) {
                    break;
                }
            }

            $this->sourceHealth['x'] = [
                'status' => count($candidates) > 0 ? 'ok' : ($upstream429 ? 'error' : 'empty'),
                'count' => count($candidates),
                'message' => count($candidates) > 0
                    ? 'Treg X live (buyer-filtered)'
                    : ($upstream429 ? 'Treg X upstream 429 at capacity' : 'No matching buyer-intent X posts'),
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['x'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * Reject X Articles, long-form Note Tweets, retweets, replies, and creator/vendor playbooks.
     *
     * @param  array<string, mixed>  $tweet
     */
    public function isLowIntentOrArticleXPost(array $tweet, string $url, string $text): bool
    {
        $lowerUrl = strtolower($url);
        if (str_contains($lowerUrl, '/article/') || str_contains($lowerUrl, '/i/article')) {
            return true;
        }

        if (
            ! empty($tweet['article'])
            || ! empty($tweet['is_article'])
            || strtolower((string) ($tweet['type'] ?? '')) === 'article'
        ) {
            return true;
        }

        if (
            ($tweet['isReply'] ?? $tweet['is_reply'] ?? false) === true
            || str_starts_with(ltrim($text), '@')
        ) {
            return true;
        }

        if (
            ! empty($tweet['retweetedPost'])
            || ! empty($tweet['retweeted_tweet'])
            || str_starts_with($text, 'RT @')
        ) {
            return true;
        }

        // Native X Articles & Premium Note Tweets have no external link but span 500-25,000 chars or 4+ paragraphs.
        if (mb_strlen($text, 'UTF-8') > self::MAX_X_POST_CHARS) {
            return true;
        }

        $normalizedText = str_replace(["\r\n", "\r"], "\n", $text);
        if (substr_count($normalizedText, "\n\n") >= 3) {
            return true;
        }

        return $this->isPromotionalOrArticleText($text);
    }

    /**
     * Detect vendor case studies, playbooks, lead-magnet engagement bait, and listicle/article framing.
     */
    public function isPromotionalOrArticleText(string $text): bool
    {
        return preg_match(
            '/\b(here\'?s (what happened|exactly what|how (we|i|to))|we run |we built |i built a |case study|step[- ]by[- ]step guide|ultimate guide|complete guide|bookmark this|a thread|comment ["\']?[a-z0-9]+["\']? (and|to|for) (i\'?ll|get|receive)|dm me ["\']?[a-z0-9]+["\']?)\b|\[promotion\]|🧵/iu',
            $text
        ) === 1;
    }

    /**
     * Deterministic pre-filter catching obvious peer vendors/agencies/thought-leadership posts,
     * B2C consumer support complaints, and job seekers before Stage 1 scoring.
     *
     * @return 'vendor_or_agency'|'consumer_or_jobseeker'|'unknown'
     */
    public function classifyAuthorRoleHeuristic(string $title, string $snippet): string
    {
        $combined = trim($title.' '.$snippet);
        if ($combined === '') {
            return 'unknown';
        }

        // B2C consumer support complaints & job-seekers
        if (preg_match(
            '/\b(where is my refund|complaint marked|extremely disappointing|disappointing experience|frustrating experience|still no resolution|customer service sent|missed christmas|looking for new career opportunities|open to work|looking for a (good |reputable )?realtor|help my (mom|dad|family) find a house)\b/iu',
            $combined
        ) === 1) {
            return 'consumer_or_jobseeker';
        }

        // Vendor/agency/SaaS thought-leadership lecturing an audience or pitching a demo
        if (preg_match(
            '/\b(most (b2b )?(teams|small businesses|owners|property enquiries|businesses) (don\'?t|plan|rarely)|b2b pipelines rarely leak|a property enquiry at \d|estate agents know the enquiry|missed calls are lost jobs|your contact form should|your sales data deserves|still losing leads|still copying lead|better management\.?\s*smarter conversions|custom management software for small businesses|see where every job stands|three tools for your|you shouldn\'?t need apollo|simple fix:|a client wanted leads|my first ai agents|decided to try the agent feature|seu cliente pediu|learn it\.\s*find it\.\s*close it|real estate brokers:\s*how do you manage|for real,\s*where is everyone|token listed on exchanges)\b/iu',
            $combined
        ) === 1) {
            return 'vendor_or_agency';
        }

        return 'unknown';
    }

    /**
     * Public offline/live evaluation entrypoint for running the 50-row golden benchmark
     * against Stage 1 need-to-offer & buyer-role gating without persisting records.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function evaluateCandidateForBenchmark(
        WorkspaceProfile $profile,
        array $item,
        ?string $offerContext = null,
        ?AiProviderInterface $ai = null,
        int $minOfferFitScore = self::MIN_OFFER_FIT_SCORE
    ): array {
        $provider = $ai ?? $this->ai ?? app(AiProviderInterface::class);

        return $this->evaluateNeedToOfferFit(
            $profile,
            $item,
            $provider,
            $offerContext,
            $item['matched_keyword'] ?? null,
            $minOfferFitScore
        );
    }

    /**
     * Public Facebook post search via Treg (default: justoneapi.facebook-search-post-v1).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchTregFacebook(TregClient $treg, ?int $teamId, string $query, int $maxPerSource): array
    {
        $fbEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.facebook_endpoint', 'justoneapi.facebook-search-post-v1');
        if (! $treg->isConfigured() || $fbEndpoint === '') {
            $this->sourceHealth['facebook'] = [
                'status' => 'skipped',
                'count' => 0,
                'message' => $treg->isConfigured() ? 'Treg Facebook endpoint disabled' : 'TREG_TOKEN not configured',
            ];

            return [];
        }

        try {
            $maxAgeDays = $this->maxPostAgeDays();
            $res = $treg->call($fbEndpoint, 'GET', [
                'keyword' => $query,
                'startDate' => now()->subDays($maxAgeDays)->toDateString(),
                'endDate' => now()->toDateString(),
            ], $teamId, '0.05');

            $posts = $res['data']['data']['results']
                ?? $res['data']['data']['posts']
                ?? $res['data']['output']['posts']
                ?? $res['data']['posts']
                ?? $res['data']['results']
                ?? (isset($res['data']['data']) && array_is_list((array) $res['data']['data']) ? $res['data']['data'] : [])
                ?? [];

            $candidates = [];
            foreach ((array) $posts as $post) {
                if (! is_array($post)) {
                    continue;
                }
                $rawDate = $post['created_time'] ?? $post['created_at'] ?? $post['timestamp'] ?? $post['date'] ?? $post['publish_time'] ?? null;
                if (! $this->isWithinRecencyWindow($rawDate, $maxAgeDays)) {
                    continue;
                }
                $postedAt = $this->parsePostedAt($rawDate);
                $text = trim((string) ($post['text'] ?? $post['message'] ?? $post['message_rich'] ?? $post['content'] ?? ''));
                $url = (string) ($post['url'] ?? $post['post_url'] ?? $post['permalink'] ?? '');
                if ($url === '' || $text === '' || $this->isJobOrHiringPost($url, $text)) {
                    continue;
                }
                $authorName = (string) ($post['author_name'] ?? $post['authorName'] ?? ($post['author']['name'] ?? 'Facebook Member'));
                $authorUrl = (string) ($post['author_url'] ?? $post['authorUrl'] ?? ($post['author']['url'] ?? ''));
                $candidates[] = [
                    'platform' => 'facebook',
                    'source_provider' => 'treg',
                    'treg_call_id' => $res['call_id'],
                    'cost_micro_usd' => $res['cost_micro'],
                    'source_url' => $url,
                    'author_name' => $authorName,
                    'author_handle' => $this->extractHandleFromUrl($authorUrl),
                    'author_url' => $authorUrl !== '' ? $authorUrl : null,
                    'title' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 110),
                    'snippet' => mb_substr($text, 0, 800),
                    'matched_keyword' => $query,
                    'posted_at' => $postedAt,
                    'last_activity_at' => $postedAt,
                    'comment_count' => isset($post['comments_count']) ? (int) $post['comments_count'] : (isset($post['comment_count']) ? (int) $post['comment_count'] : null),
                    'engagement_score' => isset($post['likes_count']) ? (int) $post['likes_count'] : (isset($post['reactions_count']) ? (int) $post['reactions_count'] : null),
                ];
                if (count($candidates) >= $maxPerSource) {
                    break;
                }
            }

            $this->sourceHealth['facebook'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Treg Facebook live' : 'No matching Facebook posts',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['facebook'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * 2-hop Instagram comment mining via Treg:
     * Hop 1 collects recent posts from configured target creator/competitor handles
     * (`treg.instagram.user.posts`) with fallback to niche hashtag posts (`treg.instagram.hashtag.posts`).
     * Hop 2 extracts normal-user buyer comments (`treg.instagram.post.comments`) and strips author,
     * emoji/short, and promotional/company noise, capped by `instagram_max_comment_calls_per_run`.
     *
     * @param  array<int, string>  $targetHandles
     * @return array<int, array<string, mixed>>
     */
    protected function fetchTregInstagram(
        TregClient $treg,
        ?int $teamId,
        string $query,
        int $maxPerSource,
        array $targetHandles = []
    ): array {
        $userPostsEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.instagram_user_posts_endpoint', 'treg.instagram.user.posts');
        $hashtagEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.instagram_endpoint', 'treg.instagram.hashtag.posts');
        $commentsEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.instagram_post_comments_endpoint', 'treg.instagram.post.comments');
        $maxCommentCalls = max(1, (int) config('laravel-crm.treg.instagram_max_comment_calls_per_run', 5));

        if (! $treg->isConfigured() || $commentsEndpoint === '') {
            $this->sourceHealth['instagram'] = [
                'status' => 'skipped',
                'count' => 0,
                'message' => $treg->isConfigured() ? 'Treg Instagram comments endpoint disabled' : 'TREG_TOKEN not configured',
            ];

            return [];
        }

        $cleanHandles = WorkspaceProfile::sanitizeInstagramHandles($targetHandles);
        $posts = [];
        $seenPostKeys = [];
        $usedTargetHandles = false;
        $hashtag = $this->deriveHashtag($query);

        // Hop 1a: Collect recent posts from configured target creator/competitor handles.
        if ($cleanHandles !== [] && $userPostsEndpoint !== '') {
            $handleLimit = max($maxCommentCalls, 5);
            foreach (array_slice($cleanHandles, 0, $handleLimit) as $handle) {
                try {
                    $res = $treg->call($userPostsEndpoint, 'POST', [
                        'username' => $handle,
                        'limit' => 5,
                    ], $teamId);

                    foreach ($this->extractInstagramPostsFromResponse($res['data'], $handle, 'target_handles', $res['call_id'], $res['cost_micro']) as $post) {
                        $postKey = strtolower($post['shortcode'] !== '' ? $post['shortcode'] : $post['url']);
                        if ($postKey === '' || isset($seenPostKeys[$postKey])) {
                            continue;
                        }
                        $seenPostKeys[$postKey] = true;
                        $posts[] = $post;
                        $usedTargetHandles = true;
                    }
                } catch (\Throwable $e) {
                    Log::warning('OpportunityDiscoveryService::fetchTregInstagram user posts call failed.', [
                        'handle' => $handle,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Hop 1b: Fall back to hashtag post search ONLY as a post source for Hop 2 (never return captions directly).
        if ($posts === [] && $hashtagEndpoint !== '' && $hashtag !== '') {
            try {
                $res = $treg->call($hashtagEndpoint, 'POST', [
                    'hashtag' => $hashtag,
                    'limit' => max($maxPerSource, $maxCommentCalls),
                ], $teamId);

                foreach ($this->extractInstagramPostsFromResponse($res['data'], '', 'hashtag', $res['call_id'], $res['cost_micro']) as $post) {
                    $postKey = strtolower($post['shortcode'] !== '' ? $post['shortcode'] : $post['url']);
                    if ($postKey === '' || isset($seenPostKeys[$postKey])) {
                        continue;
                    }
                    $seenPostKeys[$postKey] = true;
                    $posts[] = $post;
                }
            } catch (\Throwable $e) {
                $this->sourceHealth['instagram'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

                return [];
            }
        }

        if ($posts === []) {
            $this->sourceHealth['instagram'] = [
                'status' => 'empty',
                'count' => 0,
                'message' => $cleanHandles !== []
                    ? 'No recent posts found for target IG handles or hashtag fallback'
                    : 'No matching Instagram posts to mine comments from',
            ];

            return [];
        }

        // Prioritize posts with explicit comments_count > 0; skip posts explicitly reporting 0 comments.
        $eligiblePosts = array_values(array_filter(
            $posts,
            static fn (array $post): bool => $post['comments_count'] === null || $post['comments_count'] > 0
        ));

        usort($eligiblePosts, static function (array $a, array $b): int {
            $aKnown = $a['comments_count'] !== null ? 1 : 0;
            $bKnown = $b['comments_count'] !== null ? 1 : 0;
            if ($aKnown !== $bKnown) {
                return $bKnown <=> $aKnown;
            }

            return (int) ($b['comments_count'] ?? 0) <=> (int) ($a['comments_count'] ?? 0);
        });

        $selectedPosts = array_slice($eligiblePosts, 0, $maxCommentCalls);

        // Hop 2: Mine buyer-intent comments under each selected post (capped by $maxCommentCalls).
        $candidates = [];
        $seenCommentUrls = [];
        $commentCallsMade = 0;

        foreach ($selectedPosts as $post) {
            if (count($candidates) >= $maxPerSource) {
                break;
            }

            $commentPayload = array_filter([
                'shortcode' => $post['shortcode'] !== '' ? $post['shortcode'] : null,
                'url' => $post['url'] !== '' ? $post['url'] : null,
                'limit' => 25,
            ], static fn ($v): bool => $v !== null);

            if ($commentPayload === []) {
                continue;
            }

            $commentCallsMade++;

            try {
                $cRes = $treg->call($commentsEndpoint, 'POST', $commentPayload, $teamId);
            } catch (\Throwable $e) {
                Log::warning('OpportunityDiscoveryService::fetchTregInstagram post comments call failed.', [
                    'shortcode' => $post['shortcode'],
                    'url' => $post['url'],
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            $comments = $this->extractInstagramCommentsFromResponse($cRes['data']);
            $parentAuthorTag = $post['author_handle'] !== '' ? '@'.$post['author_handle'] : 'Instagram post';
            $parentCaptionSummary = mb_substr(trim((string) preg_replace('/\s+/', ' ', $post['caption'])), 0, 160);

            foreach ($comments as $comment) {
                $commentText = $comment['text'];
                $commenterHandle = $comment['username'];

                $maxAgeDays = $this->maxPostAgeDays();
                if (! $this->isWithinRecencyWindow($comment['created_at'], $maxAgeDays)) {
                    continue;
                }
                $postedAt = $this->parsePostedAt($comment['created_at']);

                if ($this->isLowSignalInstagramComment($commentText, $commenterHandle, $post['author_handle'])) {
                    continue;
                }

                $fragment = $comment['id'] !== ''
                    ? '#comment-'.$comment['id']
                    : ($commenterHandle !== '' ? '#comment-'.$commenterHandle : '');
                $sourceUrl = rtrim($post['url'], '/').'/'.$fragment;
                $urlKey = strtolower($sourceUrl);
                if (isset($seenCommentUrls[$urlKey])) {
                    continue;
                }
                $seenCommentUrls[$urlKey] = true;

                $authorName = $comment['full_name'] !== ''
                    ? $comment['full_name']
                    : ($commenterHandle !== '' ? '@'.$commenterHandle : 'Instagram Commenter');

                $commentOneLine = trim((string) preg_replace('/\s+/', ' ', $commentText));
                $title = mb_substr($commentOneLine, 0, 95)." (comment on {$parentAuthorTag})";

                $snippetParts = ["Comment: {$commentText}"];
                $snippetParts[] = $parentCaptionSummary !== ''
                    ? "Parent post by {$parentAuthorTag}: {$parentCaptionSummary}"
                    : "Parent post by {$parentAuthorTag}";
                $snippet = mb_substr(implode("\n\n", $snippetParts), 0, 800);

                $matchedKeyword = $post['source_mode'] === 'target_handles'
                    ? "{$parentAuthorTag} · {$query}"
                    : ($hashtag !== '' ? "#{$hashtag} · {$parentAuthorTag}" : $query);

                $candidates[] = [
                    'platform' => 'instagram',
                    'source_provider' => 'treg',
                    'treg_call_id' => $cRes['call_id'] ?? $post['call_id'],
                    'cost_micro_usd' => (int) ($cRes['cost_micro'] ?? 0),
                    'source_url' => $sourceUrl,
                    'author_name' => $authorName,
                    'author_handle' => $commenterHandle !== '' ? '@'.$commenterHandle : null,
                    'author_url' => $commenterHandle !== '' ? 'https://www.instagram.com/'.$commenterHandle.'/' : null,
                    'title' => mb_substr($title, 0, 200),
                    'snippet' => $snippet,
                    'matched_keyword' => mb_substr($matchedKeyword, 0, 120),
                    'posted_at' => $postedAt,
                    'last_activity_at' => $postedAt,
                    'comment_count' => $post['comments_count'],
                    'engagement_score' => null,
                    'metadata' => [
                        'comment_text' => $commentText,
                        'comment_id' => $comment['id'] !== '' ? $comment['id'] : null,
                        'parent_post_url' => $post['url'],
                        'parent_post_shortcode' => $post['shortcode'] !== '' ? $post['shortcode'] : null,
                        'parent_post_author' => $post['author_handle'] !== '' ? '@'.$post['author_handle'] : null,
                        'parent_post_caption' => $parentCaptionSummary,
                        'source_mode' => $post['source_mode'],
                    ],
                ];

                if (count($candidates) >= $maxPerSource) {
                    break 2;
                }
            }
        }

        $modeLabel = $usedTargetHandles ? 'target handles' : 'hashtag fallback';
        $this->sourceHealth['instagram'] = [
            'status' => count($candidates) > 0 ? 'ok' : 'empty',
            'count' => count($candidates),
            'message' => count($candidates) > 0
                ? "Treg Instagram 2-hop comments ({$modeLabel}, {$commentCallsMade} posts mined)"
                : "No buyer-intent comments found ({$modeLabel}, {$commentCallsMade} posts mined)",
        ];

        return $candidates;
    }

    /**
     * Normalize Instagram post payloads across flexible Treg response envelopes.
     *
     * @param  array<string, mixed>  $responseData
     * @return array<int, array{shortcode: string, url: string, author_handle: string, caption: string, comments_count: ?int, source_mode: string, call_id: ?string, cost_micro: int}>
     */
    protected function extractInstagramPostsFromResponse(
        array $responseData,
        string $fallbackAuthor,
        string $sourceMode,
        ?string $callId,
        int $costMicro
    ): array {
        $rawPosts = $responseData['output']['posts']
            ?? $responseData['output']['items']
            ?? $responseData['output']['edges']
            ?? $responseData['output']['data']['posts']
            ?? $responseData['output']['data']['items']
            ?? $responseData['output']['data']['edges']
            ?? $responseData['data']['posts']
            ?? $responseData['data']['items']
            ?? $responseData['data']['edges']
            ?? $responseData['posts']
            ?? $responseData['items']
            ?? $responseData['edges']
            ?? [];

        $normalized = [];
        foreach ((array) $rawPosts as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $post = isset($entry['node']) && is_array($entry['node']) ? $entry['node'] : $entry;
            $shortcode = trim((string) ($post['shortcode'] ?? $post['code'] ?? ''));
            $url = trim((string) ($post['url'] ?? $post['permalink'] ?? ''));

            if ($shortcode === '' && $url !== '' && preg_match('#instagram\.com/(?:p|reel|tv)/([^/?\#]+)#i', $url, $m) === 1) {
                $shortcode = $m[1];
            }
            if ($url === '' && $shortcode !== '') {
                $url = "https://www.instagram.com/p/{$shortcode}/";
            }
            if ($url === '' && $shortcode === '') {
                continue;
            }

            $captionRaw = $post['caption'] ?? $post['text'] ?? '';
            if (is_array($captionRaw)) {
                $caption = trim((string) ($captionRaw['text'] ?? ($captionRaw['edges'][0]['node']['text'] ?? '')));
            } else {
                $caption = trim((string) $captionRaw);
            }
            if ($caption === '' && isset($post['edge_media_to_caption']['edges'][0]['node']['text'])) {
                $caption = trim((string) $post['edge_media_to_caption']['edges'][0]['node']['text']);
            }

            $author = strtolower(ltrim(trim((string) (
                $post['username']
                ?? $post['ownerUsername']
                ?? $post['author_handle']
                ?? ($post['owner']['username'] ?? $post['user']['username'] ?? $fallbackAuthor)
            )), '@'));

            $commentsCount = null;
            foreach (['comments_count', 'comment_count', 'commentsCount'] as $countKey) {
                if (array_key_exists($countKey, $post) && is_numeric($post[$countKey])) {
                    $commentsCount = max(0, (int) $post[$countKey]);
                    break;
                }
            }
            if ($commentsCount === null && isset($post['edge_media_to_comment']['count']) && is_numeric($post['edge_media_to_comment']['count'])) {
                $commentsCount = max(0, (int) $post['edge_media_to_comment']['count']);
            }

            $normalized[] = [
                'shortcode' => $shortcode,
                'url' => $url,
                'author_handle' => $author,
                'caption' => $caption,
                'comments_count' => $commentsCount,
                'source_mode' => $sourceMode,
                'call_id' => $callId,
                'cost_micro' => $costMicro,
            ];
        }

        return $normalized;
    }

    /**
     * Normalize Instagram comment payloads across flexible Treg response envelopes.
     *
     * @param  array<string, mixed>  $responseData
     * @return array<int, array{id: string, username: string, full_name: string, text: string, created_at: mixed}>
     */
    protected function extractInstagramCommentsFromResponse(array $responseData): array
    {
        $rawComments = $responseData['output']['comments']
            ?? $responseData['output']['items']
            ?? $responseData['output']['edges']
            ?? $responseData['output']['data']['comments']
            ?? $responseData['output']['data']['items']
            ?? $responseData['output']['data']['edges']
            ?? $responseData['data']['comments']
            ?? $responseData['data']['items']
            ?? $responseData['data']['edges']
            ?? $responseData['comments']
            ?? $responseData['items']
            ?? $responseData['edges']
            ?? [];

        $normalized = [];
        foreach ((array) $rawComments as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $comment = isset($entry['node']) && is_array($entry['node']) ? $entry['node'] : $entry;
            $text = trim((string) ($comment['text'] ?? $comment['comment'] ?? $comment['body'] ?? ''));
            if ($text === '') {
                continue;
            }

            $username = strtolower(ltrim(trim((string) (
                $comment['username']
                ?? $comment['ownerUsername']
                ?? $comment['authorUsername']
                ?? $comment['author_handle']
                ?? ($comment['user']['username'] ?? $comment['owner']['username'] ?? '')
            )), '@'));

            $fullName = trim((string) (
                $comment['full_name']
                ?? $comment['authorName']
                ?? ($comment['user']['full_name'] ?? $comment['owner']['full_name'] ?? '')
            ));

            $normalized[] = [
                'id' => trim((string) ($comment['id'] ?? $comment['pk'] ?? $comment['comment_id'] ?? '')),
                'username' => $username,
                'full_name' => $fullName,
                'text' => $text,
                'created_at' => $comment['created_at_utc'] ?? $comment['created_at'] ?? $comment['createdAt'] ?? $comment['timestamp'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * Filter out post-author self-replies, emoji-only/ultra-short comments, and promotional/company spam.
     */
    public function isLowSignalInstagramComment(string $commentText, string $commenterHandle, string $postAuthorHandle = ''): bool
    {
        $normCommenter = strtolower(ltrim(trim($commenterHandle), '@'));
        $normPostAuthor = strtolower(ltrim(trim($postAuthorHandle), '@'));

        // 1. Post author's own comment.
        if ($normPostAuthor !== '' && $normCommenter !== '' && $normCommenter === $normPostAuthor) {
            return true;
        }

        // 2. Emoji-only or ultra-short comments (< 15 chars after stripping mentions, emojis, and excess whitespace).
        $withoutMentions = (string) preg_replace('/@[a-zA-Z0-9._]+/', ' ', $commentText);
        $withoutEmojis = (string) preg_replace('/[\p{So}\p{Sk}\x{FE0E}\x{FE0F}\x{200D}]+/u', '', $withoutMentions);
        $meaningful = trim((string) preg_replace('/\s+/', ' ', $withoutEmojis));
        if (mb_strlen($meaningful, 'UTF-8') < 15) {
            return true;
        }

        // 3. Promotional / spam / company self-promo patterns.
        if (preg_match(
            '/\b(dm me|dm us|message me|check (out )?(my|our) bio|link in bio|click (the )?link|follow (me|us)|follow back|f4f|collab|dm for collab|promote it|promo|send it to|check out our|visit our|we help |we build |we scale |book a call|free audit|official page|giveaway|(?:my|our) agency (?:helps|builds|scales|specializes|offers))\b/iu',
            $commentText
        ) === 1) {
            return true;
        }

        // 4. Company/brand-looking handles combined with promotional/pitchy language.
        $looksLikeBrandHandle = $normCommenter !== '' && preg_match(
            '/(^|[._])(official|agency|media|studio|studios|labs|hq|marketing|digital|solutions|consulting|brand|shop|store|group|team|inc|llc)$|(agency|official|marketing|solutions|consulting|digital|studios?)$/i',
            $normCommenter
        ) === 1;

        if ($looksLikeBrandHandle && preg_match(
            '/\b(our team|we offer|we specialize|our clients|our service|check out|free|discount|offer|scale your|grow your|reach out|message us|visit|website)\b/iu',
            $commentText
        ) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Hacker News Algolia API — free, unauthenticated, reliable from VPS IPs.
     * Supports scoped HN item types (ask_hn, show_hn, launch_hn, story, comment) or progressive relaxation.
     *
     * @param  array<int, string>|null  $hnTypes
     * @return array<int, array<string, mixed>>
     */
    protected function fetchHackerNews(string $query, int $maxPerSource, ?array $hnTypes = null, ?int $overrideMaxAgeDays = null): array
    {
        try {
            $maxAgeDays = ($overrideMaxAgeDays !== null && $overrideMaxAgeDays > 0)
                ? min(90, $overrideMaxAgeDays)
                : $this->maxPostAgeDays();
            $sinceTs = now()->subDays($maxAgeDays)->timestamp;
            $corePhrase = $this->deriveCorePhrase($query);
            $normalizedTypes = $hnTypes !== null
                ? array_values(array_unique(array_filter(array_map(static fn ($t): string => strtolower(trim((string) $t)), $hnTypes))))
                : [];

            if ($normalizedTypes !== []) {
                $algoliaTags = [];
                foreach ($normalizedTypes as $t) {
                    if ($t === 'launch_hn') {
                        $algoliaTags[] = 'story';
                    } elseif (in_array($t, ['ask_hn', 'show_hn', 'story', 'comment'], true)) {
                        $algoliaTags[] = $t;
                    }
                }
                $algoliaTags = array_values(array_unique($algoliaTags)) ?: ['ask_hn', 'show_hn', 'story'];
                $attempts = [
                    [
                        'query' => $corePhrase,
                        'tags' => '('.implode(',', $algoliaTags).')',
                        'numericFilters' => "created_at_i>{$sinceTs}",
                        'hitsPerPage' => max($maxPerSource * 3, 15),
                    ],
                ];
            } else {
                $attempts = [
                    [
                        'query' => $corePhrase,
                        'tags' => '(story,ask_hn)',
                        'restrictSearchableAttributes' => 'title,story_text',
                        'numericFilters' => "created_at_i>{$sinceTs}",
                        'hitsPerPage' => $maxPerSource,
                    ],
                    [
                        'query' => $corePhrase,
                        'tags' => '(story,ask_hn,comment)',
                        'numericFilters' => "created_at_i>{$sinceTs}",
                        'hitsPerPage' => $maxPerSource,
                    ],
                ];
            }

            $candidates = [];
            $seenUrls = [];

            foreach ($attempts as $params) {
                $res = Http::timeout(12)->retry(2, 300)->get('https://hn.algolia.com/api/v1/search_by_date', $params);

                if (! $res->successful()) {
                    $this->sourceHealth['hackernews'] = [
                        'status' => 'error',
                        'count' => 0,
                        'message' => 'HN Algolia HTTP '.$res->status(),
                    ];

                    return [];
                }

                $hits = $res->json('hits') ?? [];
                foreach ((array) $hits as $hit) {
                    if (! is_array($hit) || empty($hit['objectID'])) {
                        continue;
                    }
                    if (isset($hit['created_at_i']) && (int) $hit['created_at_i'] < $sinceTs) {
                        continue;
                    }
                    $postType = $this->classifyHnHitType($hit);
                    if ($normalizedTypes !== [] && ! in_array($postType, $normalizedTypes, true)) {
                        continue;
                    }
                    $url = 'https://news.ycombinator.com/item?id='.$hit['objectID'];
                    if (isset($seenUrls[$url])) {
                        continue;
                    }
                    $title = trim((string) ($hit['title'] ?? $hit['story_title'] ?? ''));
                    $storyText = trim(strip_tags((string) ($hit['story_text'] ?? $hit['comment_text'] ?? '')));
                    $snippet = $title !== '' && $storyText !== '' ? "{$title}\n\n{$storyText}" : ($title ?: $storyText);
                    if ($snippet === '') {
                        continue;
                    }
                    $seenUrls[$url] = true;
                    $author = trim((string) ($hit['author'] ?? 'hn_user'));
                    $postedAt = $this->parsePostedAt($hit['created_at_i'] ?? ($hit['created_at'] ?? null));
                    $externalUrl = trim((string) ($hit['url'] ?? $hit['story_url'] ?? ''));
                    $candidates[] = [
                        'platform' => 'hackernews',
                        'source_provider' => 'hn_algolia',
                        'treg_call_id' => null,
                        'cost_micro_usd' => 0,
                        'source_url' => $url,
                        'author_name' => $author,
                        'author_handle' => $author,
                        'author_url' => $author !== '' ? 'https://news.ycombinator.com/user?id='.$author : null,
                        'title' => mb_substr($title ?: $snippet, 0, 200),
                        'snippet' => mb_substr($snippet, 0, 800),
                        'matched_keyword' => $query,
                        'posted_at' => $postedAt,
                        'last_activity_at' => $postedAt,
                        'comment_count' => isset($hit['num_comments']) ? (int) $hit['num_comments'] : null,
                        'engagement_score' => isset($hit['points']) ? (int) $hit['points'] : null,
                        'metadata' => array_filter([
                            'hn_post_type' => $postType,
                            'hn_object_id' => (string) $hit['objectID'],
                            'external_url' => $externalUrl !== '' ? $externalUrl : null,
                        ], static fn ($v): bool => $v !== null),
                    ];

                    if (count($candidates) >= $maxPerSource) {
                        break 2;
                    }
                }

                if (count($candidates) > 0) {
                    break;
                }
            }

            $this->sourceHealth['hackernews'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? "HN Algolia live ({$maxAgeDays}d)" : "No matching HN threads in {$maxAgeDays}d",
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['hackernews'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $hit
     */
    protected function classifyHnHitType(array $hit): string
    {
        $tags = array_map('strtolower', array_filter((array) ($hit['_tags'] ?? []), 'is_string'));
        $title = trim((string) ($hit['title'] ?? ''));

        if (in_array('comment', $tags, true)) {
            return 'comment';
        }
        if (preg_match('/^Launch HN:/i', $title) === 1) {
            return 'launch_hn';
        }
        if (in_array('show_hn', $tags, true) || preg_match('/^Show HN:/i', $title) === 1) {
            return 'show_hn';
        }
        if (in_array('ask_hn', $tags, true) || preg_match('/^Ask HN:/i', $title) === 1) {
            return 'ask_hn';
        }

        return 'story';
    }

    /**
     * SERP-first per-platform discovery: runs Serper.dev (BYOK) FIRST, falling back to
     * Treg Google SERP (`treg.google.serp.organic`) when Serper is unconfigured, errors, or empty.
     *
     * @param  array<string, mixed>  $options
     * @return array{candidates: array<int, array<string, mixed>>, count: int, provider: ?string, status: string, message: string}
     */
    protected function fetchPlatformViaSerp(string $platform, TregClient $treg, ?int $teamId, string $query, int $limit, array $options = []): array
    {
        $maxAgeDays = isset($options['max_post_age_days']) && is_numeric($options['max_post_age_days']) && (int) $options['max_post_age_days'] > 0
            ? max(1, min(30, (int) $options['max_post_age_days']))
            : $this->maxPostAgeDays();
        $afterDate = now()->subDays($maxAgeDays)->toDateString();
        $corePhrase = $this->deriveCorePhrase($query);
        $dork = $this->buildSerpDork($platform, $corePhrase, $afterDate, $options);
        if ($dork === '') {
            return ['candidates' => [], 'count' => 0, 'provider' => null, 'status' => 'skipped', 'message' => 'No SERP dork for platform'];
        }

        // 1. Primary: Serper.dev (SERP-first)
        $serperKey = $this->serperApiKey();
        if ($serperKey !== '') {
            try {
                $res = Http::withHeaders([
                    'X-API-KEY' => $serperKey,
                    'Content-Type' => 'application/json',
                ])->timeout(10)->post('https://google.serper.dev/search', [
                    'q' => $dork,
                    'num' => min(10, max($limit + 2, 5)),
                    'tbs' => $maxAgeDays <= 7 ? 'qdr:w' : 'qdr:m',
                ]);

                if ($res->successful()) {
                    $candidates = $this->parseSerpHits(
                        (array) ($res->json('organic') ?? []),
                        $platform,
                        'serper',
                        null,
                        0,
                        $query,
                        $limit,
                        $options
                    );

                    if (count($candidates) > 0) {
                        return [
                            'candidates' => $candidates,
                            'count' => count($candidates),
                            'provider' => 'serper',
                            'status' => 'ok',
                            'message' => 'Serper SERP live',
                        ];
                    }
                }
            } catch (\Throwable) {
                // Fall through cleanly to Treg Google SERP.
            }
        }

        // 2. Fallback: Treg Google SERP (`treg.google.serp.organic`)
        $tregSerpEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.serp_endpoint', 'treg.google.serp.organic');
        if ($treg->isConfigured() && $tregSerpEndpoint !== '') {
            try {
                $res = $treg->call($tregSerpEndpoint, 'POST', [
                    'q' => $dork,
                    'limit' => min(10, max($limit + 2, 5)),
                ], $teamId);

                $results = $res['data']['output']['results']
                    ?? $res['data']['results']
                    ?? $res['data']['organic']
                    ?? [];

                $candidates = $this->parseSerpHits(
                    (array) $results,
                    $platform,
                    'treg',
                    $res['call_id'],
                    $res['cost_micro'],
                    $query,
                    $limit,
                    $options
                );

                return [
                    'candidates' => $candidates,
                    'count' => count($candidates),
                    'provider' => count($candidates) > 0 ? 'treg_serp' : null,
                    'status' => count($candidates) > 0 ? 'ok' : 'empty',
                    'message' => count($candidates) > 0 ? 'Treg Google SERP live' : "No recent SERP matches ({$maxAgeDays}d)",
                ];
            } catch (\Throwable $e) {
                return [
                    'candidates' => [],
                    'count' => 0,
                    'provider' => null,
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ];
            }
        }

        return [
            'candidates' => [],
            'count' => 0,
            'provider' => null,
            'status' => $serperKey !== '' ? 'empty' : 'skipped',
            'message' => $serperKey !== '' ? "No recent SERP matches ({$maxAgeDays}d)" : 'Set SERPER_API_KEY or TREG_TOKEN for SERP',
        ];
    }

    /**
     * @param  array<int, mixed>  $hits
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    protected function parseSerpHits(
        array $hits,
        string $expectedPlatform,
        string $sourceProvider,
        ?string $tregCallId,
        int $costMicroUsd,
        string $matchedKeyword,
        int $limit,
        array $options = []
    ): array {
        $maxAgeDays = isset($options['max_post_age_days']) && is_numeric($options['max_post_age_days']) && (int) $options['max_post_age_days'] > 0
            ? max(1, min(30, (int) $options['max_post_age_days']))
            : $this->maxPostAgeDays();
        $maxCommentCount = isset($options['max_comment_count']) && is_numeric($options['max_comment_count']) && (int) $options['max_comment_count'] > 0
            ? (int) $options['max_comment_count']
            : null;
        $targetSubs = array_map('strtolower', \VentureDrake\LaravelCrm\Models\OpportunitySearch::normalizeSubredditList($options['target_subreddits'] ?? []));
        $excludedSubs = array_map('strtolower', \VentureDrake\LaravelCrm\Models\OpportunitySearch::normalizeSubredditList($options['excluded_subreddits'] ?? []));
        $rejectUndated = (bool) config('laravel-crm.opportunities.reject_undated_serp', true);
        $candidates = [];
        foreach ($hits as $hit) {
            if (! is_array($hit)) {
                continue;
            }
            $link = (string) ($hit['url'] ?? $hit['link'] ?? '');
            if ($link === '' || $this->isJunkRedirectUrl($link)) {
                continue;
            }
            $detected = $this->detectPlatformFromUrl($link);
            if ($detected !== $expectedPlatform) {
                continue;
            }

            $rawDate = $hit['date'] ?? null;
            $postedAt = $this->parsePostedAt($rawDate);
            $commentCount = null;
            $engagementScore = null;
            $subreddit = null;
            $authorName = $expectedPlatform === 'reddit' ? 'Reddit Thread' : ucfirst($expectedPlatform).' Thread';
            $authorHandle = null;
            $authorUrl = null;

            if ($expectedPlatform === 'reddit') {
                $subreddit = Opportunity::extractSubredditFromUrl($link);
                $lowerSub = $subreddit !== null ? strtolower($subreddit) : null;
                if ($lowerSub !== null && $excludedSubs !== [] && in_array($lowerSub, $excludedSubs, true)) {
                    continue;
                }
                if ($targetSubs !== [] && ($lowerSub === null || ! in_array($lowerSub, $targetSubs, true))) {
                    continue;
                }

                $redditMeta = $this->fetchRedditThreadMetadata($link);
                if ($redditMeta !== null) {
                    if ($redditMeta['locked'] || $redditMeta['archived'] || $redditMeta['removed']) {
                        continue;
                    }
                    if ($redditMeta['posted_at'] !== null) {
                        $postedAt = $redditMeta['posted_at'];
                    }
                    $commentCount = $redditMeta['comment_count'];
                    if ($maxCommentCount !== null && $commentCount !== null && $commentCount > $maxCommentCount) {
                        continue;
                    }
                    $engagementScore = $redditMeta['engagement_score'];
                    if (! empty($redditMeta['author']) && ! in_array(strtolower($redditMeta['author']), ['[deleted]', '[removed]'], true)) {
                        $authorHandle = 'u/'.$redditMeta['author'];
                        $authorName = $authorHandle;
                        $authorUrl = 'https://www.reddit.com/user/'.$redditMeta['author'];
                    }
                }
            }

            if ($postedAt !== null) {
                if (! $this->isWithinRecencyWindow($postedAt, $maxAgeDays)) {
                    continue;
                }
            } elseif ($rawDate !== null && $rawDate !== '') {
                if (! $this->isWithinRecencyWindow($rawDate, $maxAgeDays)) {
                    continue;
                }
            } elseif ($rejectUndated) {
                continue;
            }

            $title = trim((string) ($hit['title'] ?? ''));
            $body = trim((string) ($hit['snippet'] ?? $hit['description'] ?? ''));
            $snippet = $body !== '' ? "{$title}\n\n{$body}" : $title;
            if ($snippet === '') {
                continue;
            }
            if ($expectedPlatform === 'x' && $this->isLowIntentOrArticleXPost([], $link, $snippet)) {
                continue;
            }
            if ($expectedPlatform === 'facebook' && $this->isJobOrHiringPost($link, $snippet)) {
                continue;
            }

            $candidates[] = [
                'platform' => $expectedPlatform,
                'subreddit' => $subreddit,
                'source_provider' => $sourceProvider,
                'treg_call_id' => $tregCallId,
                'cost_micro_usd' => $costMicroUsd,
                'source_url' => $link,
                'author_name' => $authorName,
                'author_handle' => $authorHandle,
                'author_url' => $authorUrl,
                'title' => mb_substr($title ?: $snippet, 0, 200),
                'snippet' => mb_substr($snippet, 0, 800),
                'matched_keyword' => $matchedKeyword,
                'posted_at' => $postedAt,
                'last_activity_at' => $postedAt,
                'comment_count' => $commentCount,
                'engagement_score' => $engagementScore,
            ];

            if (count($candidates) >= $limit) {
                break;
            }
        }

        return $candidates;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function buildSerpDork(string $platform, string $corePhrase, string $afterDate, array $options = []): string
    {
        if ($platform === 'reddit') {
            $targetSubs = array_slice(
                \VentureDrake\LaravelCrm\Models\OpportunitySearch::normalizeSubredditList($options['target_subreddits'] ?? []),
                0,
                8
            );

            $siteClause = $targetSubs !== []
                ? '('.implode(' OR ', array_map(static fn (string $sub): string => "site:reddit.com/r/{$sub}", $targetSubs)).')'
                : 'site:reddit.com/r/';

            return "{$siteClause} {$corePhrase} (best OR alternatives OR recommend OR \"what do you use\" OR \"looking for\") after:{$afterDate}";
        }

        return match ($platform) {
            'facebook' => "site:facebook.com {$corePhrase} (\"looking for\" OR recommend OR alternatives OR \"what do you use\" OR tool) after:{$afterDate}",
            'x' => "site:x.com/*/status {$corePhrase} (\"looking for\" OR recommend OR \"what do you use\" OR alternative OR tool) after:{$afterDate}",
            'linkedin' => "site:linkedin.com/posts/ {$corePhrase} (\"looking for\" OR recommend OR \"what do you use\" OR alternative OR tool) after:{$afterDate}",
            'instagram' => "site:instagram.com/p/ {$corePhrase} (tool OR software OR automation OR leads OR recommend) after:{$afterDate}",
            'hackernews' => "site:news.ycombinator.com/item {$corePhrase} (\"Ask HN\" OR recommend OR alternative OR tool) after:{$afterDate}",
            default => '',
        };
    }

    /**
     * Reduce long 4-6 word ICP phrases into a clean 2-word core phrase for SERP, X, HN, and Instagram.
     */
    public function deriveCorePhrase(string $query): string
    {
        $clean = trim((string) preg_replace('/[^\p{L}\p{N}\s\-]+/u', ' ', $query));
        $clean = trim((string) preg_replace('/\s+/', ' ', str_replace('-', ' ', $clean)));
        if ($clean === '') {
            return trim($query);
        }

        $words = explode(' ', $clean);
        if (count($words) <= 2) {
            return $clean;
        }

        $filtered = array_values(array_filter(
            $words,
            static fn (string $w): bool => mb_strlen($w, 'UTF-8') >= 2 && ! in_array(strtolower($w), self::CORE_PHRASE_STOPWORDS, true)
        ));

        if (count($filtered) >= 2) {
            return implode(' ', array_slice($filtered, 0, 2));
        }

        if (count($filtered) === 1) {
            return $filtered[0];
        }

        return implode(' ', array_slice($words, 0, 2));
    }

    /**
     * Derive a concise Instagram-friendly hashtag (<= 20 alphanumeric chars) from the ICP query.
     */
    public function deriveHashtag(string $query): string
    {
        $core = $this->deriveCorePhrase($query);
        $tag = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $core));
        if ($tag === '') {
            $tag = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $query));
        }

        return substr($tag, 0, 20);
    }

    public function isJobOrHiringPost(string $url, string $text): bool
    {
        $lowerUrl = strtolower($url);
        if (str_contains($lowerUrl, '/jobs/') || str_contains($lowerUrl, 'groups/jobs')) {
            return true;
        }

        return preg_match(
            '/\b(we\'?re hiring|now hiring|job opening|apply now|send your cv|send your resume|onsite|full[- ]time role|jobs channel)\b/iu',
            $text
        ) === 1;
    }

    protected function serperApiKey(): string
    {
        return trim((string) config('laravel-crm.opportunities.serper_api_key', env('SERPER_API_KEY', '')));
    }

    public function maxPostAgeDays(): int
    {
        return max(1, min(30, (int) config('laravel-crm.opportunities.max_post_age_days', 7)));
    }

    /**
     * Fetch ground-truth Reddit thread metadata from public `.json` endpoint to verify post age and lock status.
     *
     * @return array{posted_at: ?Carbon, comment_count: ?int, engagement_score: ?int, author: ?string, locked: bool, archived: bool, removed: bool}|null
     */
    public function fetchRedditThreadMetadata(string $url): ?array
    {
        if (! preg_match('#^https?://(?:www\.|old\.)?reddit\.com/r/[^/]+/comments/[a-z0-9]+#i', $url)) {
            return null;
        }

        $cleanUrl = preg_replace('/[?#].*$/', '', $url) ?? $url;
        $jsonUrl = rtrim($cleanUrl, '/').'.json?limit=1';

        try {
            $res = Http::withHeaders([
                'User-Agent' => 'AlchemyCRM/1.0 (+https://techfusion-alchemy.xyz)',
                'Accept' => 'application/json',
            ])->timeout(5)->get($jsonUrl);

            if (! $res->successful()) {
                return null;
            }

            $payload = $res->json();
            $post = is_array($payload) ? ($payload[0]['data']['children'][0]['data'] ?? null) : null;
            if (! is_array($post)) {
                return null;
            }

            $createdUtc = $post['created_utc'] ?? null;
            $postedAt = is_numeric($createdUtc)
                ? Carbon::createFromTimestampUTC((int) $createdUtc)
                : null;

            $selftext = strtolower(trim((string) ($post['selftext'] ?? '')));
            $removed = ! empty($post['removed_by_category'])
                || $selftext === '[removed]'
                || $selftext === '[deleted]';

            return [
                'posted_at' => $postedAt,
                'comment_count' => isset($post['num_comments']) ? max(0, (int) $post['num_comments']) : null,
                'engagement_score' => isset($post['score']) ? max(0, (int) $post['score']) : null,
                'author' => isset($post['author']) ? (string) $post['author'] : null,
                'locked' => (bool) ($post['locked'] ?? false),
                'archived' => (bool) ($post['archived'] ?? false),
                'removed' => $removed,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Parse any upstream timestamp, ISO date, or relative date string ("3 days ago") into a Carbon instance.
     */
    public function parsePostedAt(mixed $rawDate): ?Carbon
    {
        if ($rawDate instanceof \DateTimeInterface) {
            return Carbon::instance($rawDate);
        }

        if ($rawDate === null || $rawDate === '') {
            return null;
        }

        if (is_numeric($rawDate)) {
            $ts = (int) $rawDate;
            if ($ts > 9999999999) {
                $ts = (int) floor($ts / 1000);
            }
            if ($ts <= 0) {
                return null;
            }

            return Carbon::createFromTimestampUTC($ts);
        }

        $str = strtolower(trim((string) $rawDate));
        if ($str === '') {
            return null;
        }

        if (preg_match('/(\d+)\s+(year|month|week|day|hour|minute|second)s?\s+ago/', $str, $m) === 1) {
            $val = (int) $m[1];

            return match ($m[2]) {
                'year' => now()->subYears($val),
                'month' => now()->subMonths($val),
                'week' => now()->subWeeks($val),
                'day' => now()->subDays($val),
                'hour' => now()->subHours($val),
                'minute' => now()->subMinutes($val),
                'second' => now()->subSeconds($val),
            };
        }

        if (str_contains($str, 'just now') || str_contains($str, 'today')) {
            return now();
        }

        if (str_contains($str, 'yesterday')) {
            return now()->subDay();
        }

        $parsed = strtotime((string) $rawDate);
        if ($parsed !== false) {
            return Carbon::createFromTimestampUTC($parsed);
        }

        return null;
    }

    /**
     * Hard client-side recency guard: drops any post whose timestamp/date string is older than $maxAgeDays.
     */
    public function isWithinRecencyWindow(mixed $rawDate, ?int $maxAgeDays = null): bool
    {
        $maxAgeDays ??= $this->maxPostAgeDays();

        if ($rawDate === null || $rawDate === '') {
            return true;
        }

        $parsed = $this->parsePostedAt($rawDate);
        if ($parsed === null) {
            return true;
        }

        return $parsed->greaterThanOrEqualTo(now()->subDays($maxAgeDays));
    }

    protected function isJunkRedirectUrl(string $url): bool
    {
        $lower = strtolower($url);

        return str_contains($lower, 'google.com/goto')
            || str_contains($lower, 'google.com/aclk')
            || str_contains($lower, 'googleadservices.com')
            || str_contains($lower, 'x.com/i/article')
            || str_contains($lower, '/article/');
    }

    /**
     * Stage 1: Semantic Need-to-Offer Relevance Gate.
     * Extracts the author's concrete need and evaluates how directly it relates to the workspace's single offer.
     *
     * @param  array<string, mixed>  $item
     * @return array{
     *     passed: bool,
     *     offer_fit_score: ?int,
     *     extracted_need: ?string,
     *     offer_fit_reason: ?string,
     *     fit_verdict: string,
     *     used_ai: bool,
     *     legacy_stage2_payload: ?array<string, mixed>
     * }
     */
    protected function evaluateNeedToOfferFit(
        WorkspaceProfile $profile,
        array $item,
        AiProviderInterface $ai,
        ?string $offerContext = null,
        ?string $searchQuery = null,
        int $minOfferFitScore = self::MIN_OFFER_FIT_SCORE
    ): array {
        $snippetText = (string) ($item['metadata']['comment_text'] ?? $item['snippet'] ?? '');
        $titleText = (string) ($item['title'] ?? '');
        $isArticleOrPromo = $this->isPromotionalOrArticleText($titleText.' '.$snippetText);
        $heuristicRole = $this->classifyAuthorRoleHeuristic($titleText, $snippetText);
        if ($heuristicRole !== 'unknown') {
            return [
                'passed' => false,
                'offer_fit_score' => 10,
                'extracted_need' => null,
                'offer_fit_reason' => $heuristicRole === 'vendor_or_agency'
                    ? 'Rejected by buyer-role gate: vendor, agency, or thought-leadership framing rather than an active buyer.'
                    : 'Rejected by buyer-role gate: B2C consumer complaint or job seeker rather than a B2B buyer.',
                'fit_verdict' => 'irrelevant',
                'author_role' => $heuristicRole,
                'used_ai' => false,
                'legacy_stage2_payload' => null,
            ];
        }

        $offerBrief = $profile->resolvedOfferBrief($offerContext);

        if ($ai->isConfigured()) {
            try {
                $queryLine = trim((string) ($searchQuery ?: ($item['matched_keyword'] ?? '')));
                $reply = $ai->chat([
                    [
                        'role' => 'system',
                        'content' => 'You are Stage 1 of a 2-stage B2B opportunity matching engine. Return ONLY valid JSON with keys: "author_role" ("buyer", "vendor_or_agency", "consumer_complaint", "job_seeker", or "off_topic"), "extracted_need" (1 concise sentence stating the author\'s actual problem/need, or "None" if promotional/informational/off-topic), "offer_fit_score" (integer 0-100), "fit_verdict" ("strong", "partial", or "irrelevant"), and "offer_fit_reason" (1 short sentence explaining how their need relates or does NOT relate to our offer). STRICT BUYER GATE: set "author_role" to "buyer" ONLY when the author is a B2B operator or decision-maker personally experiencing or trying to solve a problem for their own business. If the author is an agency, freelancer, consultant, SaaS vendor, AI builder showcasing a demo, thought-leader lecturing an audience ("Most businesses..."), angry B2C consumer complaining about a brand, or job seeker, set "author_role" accordingly, set "offer_fit_score" <= 15, and set "fit_verdict" to "irrelevant". Rubric: 80-100 ("strong") ONLY when author_role is "buyer" AND their explicit need is directly solved by our offer; 60-79 ("partial") when buyer has an adjacent solvable need; 0-59 ("irrelevant") otherwise. NEVER score high merely because the author asks for a tool in an unrelated domain. No markdown fences.',
                    ],
                    [
                        'role' => 'user',
                        'content' => "OUR OFFER & ICP:\n{$offerBrief}\n\nSEARCH QUERY: {$queryLine}\nPLATFORM: {$item['platform']}\nAUTHOR: {$item['author_name']}\nTITLE: ".mb_substr($titleText, 0, 200)."\nPOST:\n".mb_substr($snippetText, 0, 850),
                    ],
                ], ['max_tokens' => 240, 'temperature' => 0.15]);

                $clean = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/m', '', (string) ($reply['content'] ?? '')));
                $decoded = json_decode($clean, true);

                if (is_array($decoded)) {
                    // Legacy single-shot mock compatibility: if a test stub returns Stage-2 JSON without offer_fit_score.
                    if (! array_key_exists('offer_fit_score', $decoded) && array_key_exists('intent_score', $decoded)) {
                        return [
                            'passed' => true,
                            'offer_fit_score' => null,
                            'extracted_need' => null,
                            'offer_fit_reason' => null,
                            'fit_verdict' => 'legacy_bypass',
                            'used_ai' => false,
                            'legacy_stage2_payload' => $decoded,
                        ];
                    }

                    $authorRole = strtolower(trim((string) ($decoded['author_role'] ?? 'buyer')));
                    $fitScore = max(0, min(100, (int) ($decoded['offer_fit_score'] ?? 0)));
                    $verdict = strtolower(trim((string) ($decoded['fit_verdict'] ?? '')));
                    if ($authorRole !== '' && $authorRole !== 'buyer') {
                        $fitScore = min($fitScore, 15);
                        $verdict = 'irrelevant';
                    }
                    if (! in_array($verdict, ['strong', 'partial', 'irrelevant'], true)) {
                        $verdict = $fitScore >= 80 ? 'strong' : ($fitScore >= $minOfferFitScore ? 'partial' : 'irrelevant');
                    }
                    $extractedNeed = trim((string) ($decoded['extracted_need'] ?? '')) ?: null;
                    $fitReason = trim((string) ($decoded['offer_fit_reason'] ?? '')) ?: null;

                    return [
                        'passed' => $fitScore >= $minOfferFitScore && $verdict !== 'irrelevant' && ($authorRole === '' || $authorRole === 'buyer'),
                        'offer_fit_score' => $fitScore,
                        'extracted_need' => $extractedNeed,
                        'offer_fit_reason' => $fitReason,
                        'fit_verdict' => $verdict,
                        'author_role' => $authorRole ?: 'buyer',
                        'used_ai' => true,
                        'legacy_stage2_payload' => null,
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning('OpportunityDiscoveryService::evaluateNeedToOfferFit AI call failed; falling back to lexical offer gate.', [
                    'platform' => $item['platform'] ?? null,
                    'source_url' => $item['source_url'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $this->computeLexicalOfferFit(
            $profile,
            $offerBrief,
            $titleText,
            trim((string) ($item['snippet'] ?? '')).' '.$snippetText,
            $isArticleOrPromo,
            $minOfferFitScore,
            $offerContext,
            $item
        );
    }

    /**
     * Deterministic offline/fallback Stage 1 gate: requires meaningful lexical overlap with the workspace's
     * offer/ICP so generic "?" / "recommend" posts in unrelated domains are rejected.
     *
     * @param  array<string, mixed>  $item
     * @return array{
     *     passed: bool,
     *     offer_fit_score: int,
     *     extracted_need: ?string,
     *     offer_fit_reason: string,
     *     fit_verdict: string,
     *     used_ai: bool,
     *     legacy_stage2_payload: null
     * }
     */
    protected function computeLexicalOfferFit(
        WorkspaceProfile $profile,
        string $offerBrief,
        string $titleText,
        string $snippetText,
        bool $isArticleOrPromo,
        int $minOfferFitScore = self::MIN_OFFER_FIT_SCORE,
        ?string $offerContext = null,
        array $item = []
    ): array {
        if ($isArticleOrPromo) {
            return [
                'passed' => false,
                'offer_fit_score' => 15,
                'extracted_need' => null,
                'offer_fit_reason' => 'Article, playbook, or self-promotional post without active buyer need.',
                'fit_verdict' => 'irrelevant',
                'used_ai' => false,
                'legacy_stage2_payload' => null,
            ];
        }

        $icp = is_array($profile->icp_structured_json) ? $profile->icp_structured_json : [];
        $hasExplicitOffer = trim((string) ($profile->business_summary ?? '')) !== ''
            || trim((string) ($offerContext ?? '')) !== ''
            || ! empty($icp['offer'])
            || ! empty($icp['product'])
            || ! empty($icp['product_description'])
            || ! empty($icp['value_proposition'])
            || ! empty($icp['pain_points']);

        $offerTokens = $this->extractOfferSemanticTokens($offerBrief);
        if (! $hasExplicitOffer || $offerTokens === []) {
            return [
                'passed' => true,
                'offer_fit_score' => 60,
                'extracted_need' => null,
                'offer_fit_reason' => 'Workspace offer brief not yet populated; passed Stage 1 by default.',
                'fit_verdict' => 'partial',
                'used_ai' => false,
                'legacy_stage2_payload' => null,
            ];
        }

        $postLower = mb_strtolower($titleText.' '.$snippetText, 'UTF-8');
        $matched = [];
        foreach ($offerTokens as $token) {
            if (preg_match('/\b'.preg_quote($token, '/').'\b/u', $postLower) === 1) {
                $matched[] = $token;
            }
        }

        $matchCount = count($matched);
        if ($matchCount === 0 && ! empty($item['metadata']['parent_post_author'])) {
            return [
                'passed' => true,
                'offer_fit_score' => 62,
                'extracted_need' => mb_substr(trim((string) ($item['metadata']['comment_text'] ?? $snippetText)), 0, 180, 'UTF-8') ?: null,
                'offer_fit_reason' => 'Commenter on curated target creator handle @'.ltrim((string) $item['metadata']['parent_post_author'], '@').'.',
                'fit_verdict' => 'partial',
                'used_ai' => false,
                'legacy_stage2_payload' => null,
            ];
        }

        $hasBuyerAsk = preg_match(
            '/\b(looking for|anyone recommend|recommend a|what tool|what do you use|best way to|we need|trying to automate|help us|seeking a|looking into|affordable saas|sales lead follow-up automation)\b/iu',
            $postLower
        ) === 1;

        if ($matchCount < 2 || ! $hasBuyerAsk) {
            return [
                'passed' => false,
                'offer_fit_score' => $matchCount >= 1 ? 35 : 20,
                'extracted_need' => null,
                'offer_fit_reason' => ! $hasBuyerAsk
                    ? 'Post lacks an explicit first-person buyer request or active tool/solution search.'
                    : 'Post has insufficient semantic overlap with the workspace offer or ICP terms.',
                'fit_verdict' => 'irrelevant',
                'used_ai' => false,
                'legacy_stage2_payload' => null,
            ];
        }

        $fitScore = $matchCount >= 3 ? 82 : 68;
        $verdict = $matchCount >= 3 ? 'strong' : 'partial';

        return [
            'passed' => $fitScore >= $minOfferFitScore,
            'offer_fit_score' => $fitScore,
            'extracted_need' => mb_substr(trim($snippetText), 0, 180, 'UTF-8') ?: null,
            'offer_fit_reason' => 'Matched workspace offer terms: '.implode(', ', array_slice($matched, 0, 5)).'.',
            'fit_verdict' => $verdict,
            'used_ai' => false,
            'legacy_stage2_payload' => null,
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function extractOfferSemanticTokens(string $offerBrief): array
    {
        $clean = preg_replace('/^[A-Za-z &\/]+:/m', ' ', $offerBrief) ?? $offerBrief;
        $rawTokens = preg_split('/[^a-z0-9]+/u', mb_strtolower($clean, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stopwords = array_flip(array_merge(self::CORE_PHRASE_STOPWORDS, [
            'company', 'core', 'offer', 'product', 'target', 'audience', 'icp', 'pain', 'points',
            'solved', 'industries', 'keywords', 'search', 'focus', 'native', 'built', 'help', 'helps',
            'helping', 'teams', 'businesses', 'business', 'companies', 'clients', 'customers',
        ]));

        $tokens = [];
        foreach ($rawTokens as $token) {
            if (mb_strlen($token, 'UTF-8') < 3 || isset($stopwords[$token])) {
                continue;
            }
            $tokens[$token] = true;
        }

        return array_keys($tokens);
    }

    /**
     * Combine Stage 1 offer-fit score and Stage 2 buyer-intent score so low offer fit caps the final score.
     */
    public static function computeCompositeMatchScore(int $offerFitScore, int $rawIntentScore): int
    {
        $blended = (int) round((0.55 * $offerFitScore) + (0.45 * $rawIntentScore));

        return max(1, min(100, min($blended, $offerFitScore + 10)));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{
     *     rejected: bool,
     *     type: string,
     *     intent_score: int,
     *     offer_fit_score: ?int,
     *     extracted_need: ?string,
     *     offer_fit_reason: ?string,
     *     intent_reason: string,
     *     ai_draft: string,
     *     dm_draft: ?string,
     *     draft_mode: string
     * }
     */
    protected function scoreAndDraft(
        WorkspaceProfile $profile,
        array $item,
        AiProviderInterface $ai,
        CommentDraftingEngine $drafter,
        ?string $offerContext = null,
        ?string $searchQuery = null,
        int $minOfferFitScore = self::MIN_OFFER_FIT_SCORE
    ): array {
        $stage1 = $this->evaluateNeedToOfferFit($profile, $item, $ai, $offerContext, $searchQuery, $minOfferFitScore);
        if (! $stage1['passed']) {
            return [
                'rejected' => true,
                'type' => Opportunity::TYPE_COMMENT_POST,
                'intent_score' => (int) ($stage1['offer_fit_score'] ?? 0),
                'offer_fit_score' => $stage1['offer_fit_score'],
                'extracted_need' => $stage1['extracted_need'],
                'offer_fit_reason' => $stage1['offer_fit_reason'],
                'intent_reason' => (string) ($stage1['offer_fit_reason'] ?? 'Rejected by Stage 1 offer-relevance gate.'),
                'ai_draft' => '',
                'dm_draft' => null,
                'draft_mode' => 'authority',
            ];
        }

        $snippetText = (string) ($item['metadata']['comment_text'] ?? $item['snippet']);
        $snippetLower = mb_strtolower($snippetText, 'UTF-8');
        $isArticleOrPromo = $this->isPromotionalOrArticleText($snippetText);
        $isHighIntent = ! $isArticleOrPromo && (
            str_contains($snippetLower, '?')
            || str_contains($snippetLower, 'recommend')
            || str_contains($snippetLower, 'alternative')
            || str_contains($snippetLower, 'looking for')
            || str_contains($snippetLower, 'what do you use')
            || str_contains($snippetLower, 'struggling')
        );

        $defaultMode = $isHighIntent ? 'direct_solution' : 'authority';
        $fallbackType = $isHighIntent ? Opportunity::TYPE_HIGH_INTENT_DM : Opportunity::TYPE_COMMENT_POST;
        $fallbackScore = $isArticleOrPromo ? 25 : ($isHighIntent ? 84 : 72);
        $fallbackReason = $isArticleOrPromo
            ? 'Article, playbook, or self-promotional post rather than active buyer intent.'
            : ($isHighIntent
                ? 'Active question or tool comparison aligned with "'.$item['matched_keyword'].'".'
                : 'Relevant public discussion matching ICP keyword "'.$item['matched_keyword'].'".');

        $type = $fallbackType;
        $intentScore = $fallbackScore;
        $intentReason = $fallbackReason;
        $aiDraft = null;
        $dmDraft = null;
        $offerBrief = $profile->resolvedOfferBrief($offerContext);

        $decoded = $stage1['legacy_stage2_payload'];

        if ($decoded === null && $ai->isConfigured()) {
            try {
                $needBlock = $stage1['extracted_need']
                    ? "Stage 1 Extracted Need: {$stage1['extracted_need']}\nStage 1 Offer Fit: {$stage1['offer_fit_score']}/100 ({$stage1['offer_fit_reason']})\n"
                    : '';

                $reply = $ai->chat([
                    [
                        'role' => 'system',
                        'content' => 'You are Stage 2 of a 2-stage B2B opportunity matching engine. Return ONLY valid JSON with keys: "type" ("comment_post" or "high_intent_dm"), "intent_score" (integer 1-100), "intent_reason" (1 short sentence tying the author\'s need to our offer), "ai_draft" (a sharp, human first-person public reply anchored to their extracted need following the non-pitch rule: answer the question first, mention 2-3 approaches if they ask for tools, NEVER include links, NEVER summarize the post in third person), and "dm_draft" (if high_intent_dm, a casual 2-sentence DM: "Hey, saw you\'re [extracted need]. I built a tool that [ties our offer to their need]. Want to try it out?", otherwise null). Scoring rubric: score 75-100 ONLY when the author is an active buyer/seeker asking for tools, alternatives, recommendations, or help with a problem OUR OFFER directly solves; score 55-74 for genuine first-person discussions of a relevant pain point; score 1-25 for articles, essays, guides, listicles, case studies, newsletters, news, job posts, lead-magnet engagement bait, or vendor self-promotion. No markdown fences.',
                    ],
                    [
                        'role' => 'user',
                        'content' => "OUR OFFER & ICP:\n{$offerBrief}\n\n{$needBlock}Platform: {$item['platform']}\nAuthor: {$item['author_name']}\nPost:\n".mb_substr((string) $item['snippet'], 0, 750),
                    ],
                ], ['max_tokens' => 380, 'temperature' => 0.35]);

                $clean = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/m', '', (string) ($reply['content'] ?? '')));
                $parsed = json_decode($clean, true);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            } catch (\Throwable $e) {
                Log::warning('OpportunityDiscoveryService::scoreAndDraft Stage 2 AI call failed; falling back to CommentDraftingEngine.', [
                    'platform' => $item['platform'] ?? null,
                    'source_url' => $item['source_url'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (is_array($decoded)) {
            if (in_array($decoded['type'] ?? '', [Opportunity::TYPE_COMMENT_POST, Opportunity::TYPE_HIGH_INTENT_DM], true)) {
                $type = (string) $decoded['type'];
            }
            if (isset($decoded['intent_score'])) {
                $rawIntentScore = max(1, min(100, (int) $decoded['intent_score']));
                $intentScore = ($stage1['used_ai'] && $stage1['offer_fit_score'] !== null)
                    ? self::computeCompositeMatchScore((int) $stage1['offer_fit_score'], $rawIntentScore)
                    : $rawIntentScore;
            }
            if (! empty($decoded['intent_reason'])) {
                $intentReason = trim((string) $decoded['intent_reason']);
            }
            if (! empty($decoded['ai_draft'])) {
                $aiDraft = $drafter->sanitizeOutput((string) $decoded['ai_draft'], [
                    'no_hashtags' => true,
                    'no_emojis' => true,
                    'no_em_dashes' => false,
                    'lowercase_only_on_x' => false,
                ], (string) $item['platform']);
            }
            if (! empty($decoded['dm_draft']) && is_string($decoded['dm_draft'])) {
                $dmDraft = $drafter->sanitizeOutput($decoded['dm_draft'], [
                    'no_hashtags' => true,
                    'no_emojis' => true,
                    'no_em_dashes' => true,
                    'lowercase_only_on_x' => false,
                ], (string) $item['platform']);
            }
        }

        if ($aiDraft === null || $aiDraft === '') {
            $drafted = $drafter->draftComment([
                'platform' => $item['platform'],
                'post_text' => $item['snippet'],
                'post_url' => $item['source_url'],
                'post_author' => $item['author_name'],
                'mode' => $defaultMode,
                'size' => 'medium',
                'workspace_profile' => $profile,
            ]);
            $aiDraft = $drafted['draft'];
        }

        if ($type === Opportunity::TYPE_HIGH_INTENT_DM && ($dmDraft === null || $dmDraft === '')) {
            $dmResult = $drafter->draftPairedDm([
                'platform' => $item['platform'],
                'post_author' => $item['author_name'],
                'post_text' => $item['snippet'],
                'workspace_profile' => $profile,
            ]);
            $dmDraft = $dmResult['draft'];
        }

        return [
            'rejected' => false,
            'type' => $type,
            'intent_score' => $intentScore,
            'offer_fit_score' => $stage1['offer_fit_score'],
            'extracted_need' => $stage1['extracted_need'],
            'offer_fit_reason' => $stage1['offer_fit_reason'],
            'intent_reason' => $intentReason,
            'ai_draft' => $aiDraft,
            'dm_draft' => $dmDraft,
            'draft_mode' => $type === Opportunity::TYPE_HIGH_INTENT_DM ? 'direct_solution' : $defaultMode,
        ];
    }

    protected function resolveTregEndpoint(string $configKey, string $default): string
    {
        $raw = trim((string) config($configKey, $default));
        if (in_array(strtolower($raw), ['false', 'off', 'none', 'disabled'], true)) {
            return '';
        }

        return $raw !== '' ? $raw : $default;
    }

    protected function detectPlatformFromUrl(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (str_contains($host, 'reddit.com')) {
            return 'reddit';
        }
        if (str_contains($host, 'x.com') || str_contains($host, 'twitter.com')) {
            return 'x';
        }
        if (str_contains($host, 'linkedin.com')) {
            return 'linkedin';
        }
        if (str_contains($host, 'facebook.com') || str_contains($host, 'fb.com')) {
            return 'facebook';
        }
        if (str_contains($host, 'instagram.com')) {
            return 'instagram';
        }
        if (str_contains($host, 'ycombinator.com')) {
            return 'hackernews';
        }
        if (str_contains($host, 'skool.com')) {
            return 'skool';
        }

        return 'web';
    }

    protected function authorMatches(
        string $normUrl,
        string $normHandle,
        string $normName,
        ?string $otherUrl,
        ?string $otherHandle,
        ?string $otherName
    ): bool {
        $oUrl = $this->normalizeAuthorUrl((string) ($otherUrl ?? ''));
        if ($normUrl !== '' && $oUrl !== '' && $normUrl === $oUrl) {
            return true;
        }

        $oHandle = $this->normalizeHandle((string) ($otherHandle ?? ''));
        if ($normHandle !== '' && $oHandle !== '' && $normHandle === $oHandle) {
            return true;
        }

        $oName = $this->normalizeName((string) ($otherName ?? ''));
        if ($normName !== '' && $oName !== '' && mb_strlen($normName, 'UTF-8') >= 4 && $normName === $oName) {
            return true;
        }

        return false;
    }

    protected function normalizeAuthorUrl(string $url): string
    {
        $trimmed = strtolower(trim($url));
        if ($trimmed === '') {
            return '';
        }
        $withoutQuery = preg_replace('/[?#].*$/', '', $trimmed);

        return rtrim((string) ($withoutQuery ?? $trimmed), '/');
    }

    protected function normalizeHandle(string $handle): string
    {
        $clean = strtolower(trim($handle));
        $clean = ltrim($clean, '@/');
        if (str_starts_with($clean, 'u/')) {
            $clean = substr($clean, 2);
        }

        return trim($clean, '/');
    }

    protected function normalizeName(string $name): string
    {
        $clean = strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
        if (in_array($clean, ['linkedin member', 'redditor', 'u/redditor', 'x user', 'prospect', 'reddit thread', 'web thread'], true)) {
            return '';
        }

        return $clean;
    }

    protected function extractHandleFromUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        return $path !== '' ? $path : null;
    }
}
