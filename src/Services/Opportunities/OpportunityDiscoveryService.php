<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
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
    public function discoverForWorkspace(WorkspaceProfile $profile, ?string $customQuery = null, int $maxPerSource = 5): Collection
    {
        $treg = $this->treg ?? app(TregClient::class);
        $ai = $this->ai ?? app(AiProviderInterface::class);
        $drafter = $this->draftingEngine ?? app(CommentDraftingEngine::class);

        $icp = is_array($profile->icp_structured_json) ? $profile->icp_structured_json : [];
        $keywords = array_values(array_filter(array_map('strval', (array) ($icp['search_keywords'] ?? []))));
        $query = trim((string) ($customQuery ?: ($keywords[0] ?? $profile->company_name ?? 'B2B outbound sales')));

        $this->sourceHealth = [];
        $rawCandidates = [];

        // 1. LinkedIn Post Search via Treg
        $rawCandidates = array_merge($rawCandidates, $this->fetchTregLinkedIn($treg, $profile->team_id, $query, $maxPerSource));

        // 2. Reddit Search (Treg Reddit if configured + public Reddit JSON fallback with explicit status)
        $rawCandidates = array_merge($rawCandidates, $this->fetchReddit($treg, $profile->team_id, $query, $maxPerSource));

        // 3. X (Twitter) Search via Treg
        $rawCandidates = array_merge($rawCandidates, $this->fetchTregX($treg, $profile->team_id, $query, $maxPerSource));

        // 4. Hacker News High-Intent Search via Algolia API (free, reliable, zero datacenter blocks)
        $rawCandidates = array_merge($rawCandidates, $this->fetchHackerNews($query, $maxPerSource));

        // 5. High-Intent Google / SERP Dorks (Panoski: "best [cat] reddit", "[cat] alternatives")
        $rawCandidates = array_merge($rawCandidates, $this->fetchSerpHighIntent($query, $maxPerSource));

        $created = collect();

        foreach ($rawCandidates as $item) {
            $hash = Opportunity::hashFor($item['source_url'], $profile->team_id);

            $existing = Opportunity::withoutGlobalScopes()
                ->where('team_id', $profile->team_id)
                ->where('source_hash', $hash)
                ->first();

            $relationship = $this->resolveAuthorRelationship($profile->team_id, $item, $hash);

            if ($existing) {
                // Refresh relationship compounding boost if user engaged this profile since initial discovery.
                $baseScore = (int) ($existing->base_intent_score ?? $existing->intent_score);
                $effectiveScore = $this->applyRelationshipBoost($baseScore, $relationship['boost']);
                if (
                    $existing->author_touchpoint_count !== $relationship['touchpoints']
                    || $existing->relationship_stage !== $relationship['stage']
                    || $existing->intent_score !== $effectiveScore
                ) {
                    $existing->update([
                        'base_intent_score' => $baseScore,
                        'intent_score' => $effectiveScore,
                        'author_touchpoint_count' => $relationship['touchpoints'],
                        'relationship_stage' => $relationship['stage'],
                    ]);
                }

                $created->push($existing);
                continue;
            }

            $scored = $this->scoreAndDraft($profile, $item, $ai, $drafter);
            $baseScore = $scored['intent_score'];
            $effectiveScore = $this->applyRelationshipBoost($baseScore, $relationship['boost']);

            $intentReason = $scored['intent_reason'];
            if ($relationship['boost'] > 0) {
                $touchLabel = $relationship['touchpoints'].' prior '.Str::plural('touch', $relationship['touchpoints']);
                $intentReason = trim($intentReason." [Tracked profile: {$touchLabel}, +{$relationship['boost']} interest boost]");
            }

            $opp = Opportunity::withoutGlobalScopes()->create([
                'external_id' => (string) Str::uuid(),
                'team_id' => $profile->team_id,
                'user_id' => auth()->id() ?? $profile->user_id,
                'type' => $scored['type'],
                'platform' => $item['platform'],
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
            ]);

            $created->push($opp);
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

            $candidates = [];
            foreach (array_slice((array) $posts, 0, $maxPerSource) as $post) {
                if (! is_array($post) || empty($post['url']) || empty($post['text'])) {
                    continue;
                }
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
    protected function fetchReddit(TregClient $treg, ?int $teamId, string $query, int $maxPerSource): array
    {
        $candidates = [];

        // 1. Try Treg Reddit endpoint when configured
        $tregRedditEndpoint = trim((string) config('laravel-crm.treg.reddit_endpoint', ''));
        if ($treg->isConfigured() && $tregRedditEndpoint !== '') {
            try {
                $res = $treg->call($tregRedditEndpoint, 'POST', [
                    'query' => $query,
                    'sort' => 'new',
                    'time' => 'week',
                    'limit' => $maxPerSource,
                ], $teamId);

                $posts = $res['data']['output']['data']['posts']
                    ?? $res['data']['data']['posts']
                    ?? $res['data']['posts']
                    ?? [];

                foreach (array_slice((array) $posts, 0, $maxPerSource) as $post) {
                    if (! is_array($post) || empty($post['url'])) {
                        continue;
                    }
                    $title = trim((string) ($post['title'] ?? ''));
                    $body = trim((string) ($post['selftext'] ?? $post['text'] ?? ''));
                    $snippet = $body !== '' ? "{$title}\n\n{$body}" : $title;
                    if ($snippet === '') {
                        continue;
                    }
                    $author = ltrim((string) ($post['author'] ?? 'redditor'), 'u/');
                    $candidates[] = [
                        'platform' => 'reddit',
                        'source_provider' => 'treg',
                        'treg_call_id' => $res['call_id'],
                        'cost_micro_usd' => $res['cost_micro'],
                        'source_url' => (string) $post['url'],
                        'author_name' => 'u/'.$author,
                        'author_handle' => 'u/'.$author,
                        'author_url' => 'https://www.reddit.com/user/'.$author,
                        'title' => mb_substr($title ?: $snippet, 0, 200),
                        'snippet' => mb_substr($snippet, 0, 800),
                        'matched_keyword' => $query,
                    ];
                }

                if (count($candidates) > 0) {
                    $this->sourceHealth['reddit'] = ['status' => 'ok', 'count' => count($candidates), 'message' => 'Treg Reddit live'];

                    return $candidates;
                }
            } catch (\Throwable) {
                // Fall through to public Reddit JSON.
            }
        }

        // 2. Public Reddit JSON fallback (explicitly records HTTP 403/429 in sourceHealth instead of silent swallow)
        try {
            $redditRes = Http::withHeaders([
                'User-Agent' => 'AlchemyOpportunityRadar/1.1 (https://techfusion-alchemy.xyz)',
                'Accept' => 'application/json',
            ])->timeout(10)->get('https://www.reddit.com/search.json', [
                'q' => $query,
                'sort' => 'new',
                't' => 'week',
                'limit' => $maxPerSource,
            ]);

            if (! $redditRes->successful()) {
                $this->sourceHealth['reddit'] = [
                    'status' => 'error',
                    'count' => 0,
                    'message' => 'Reddit public JSON HTTP '.$redditRes->status(),
                ];

                return [];
            }

            $children = $redditRes->json('data.children') ?? [];
            foreach (array_slice((array) $children, 0, $maxPerSource) as $child) {
                $d = $child['data'] ?? null;
                if (! is_array($d) || empty($d['permalink'])) {
                    continue;
                }
                $body = trim((string) ($d['selftext'] ?? ''));
                $title = trim((string) ($d['title'] ?? ''));
                $snippet = $body !== '' ? "{$title}\n\n{$body}" : $title;
                if ($snippet === '') {
                    continue;
                }

                $author = (string) ($d['author'] ?? 'redditor');
                $candidates[] = [
                    'platform' => 'reddit',
                    'source_provider' => 'reddit',
                    'treg_call_id' => null,
                    'cost_micro_usd' => 0,
                    'source_url' => 'https://www.reddit.com'.$d['permalink'],
                    'author_name' => 'u/'.$author,
                    'author_handle' => 'u/'.$author,
                    'author_url' => $author !== '' ? 'https://www.reddit.com/user/'.$author : null,
                    'title' => mb_substr($title, 0, 200),
                    'snippet' => mb_substr($snippet, 0, 800),
                    'matched_keyword' => $query,
                ];
            }

            $this->sourceHealth['reddit'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Reddit public JSON live' : 'No matching Reddit threads this week',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['reddit'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function fetchTregX(TregClient $treg, ?int $teamId, string $query, int $maxPerSource): array
    {
        $xEndpoint = trim((string) config('laravel-crm.treg.x_endpoint', ''));
        if (! $treg->isConfigured() || $xEndpoint === '') {
            $this->sourceHealth['x'] = [
                'status' => 'skipped',
                'count' => 0,
                'message' => $treg->isConfigured() ? 'Set TREG_X_ENDPOINT to enable Treg X search' : 'TREG_TOKEN not configured',
            ];

            return [];
        }

        try {
            $res = $treg->call($xEndpoint, 'POST', [
                'query' => $query,
                'limit' => $maxPerSource,
            ], $teamId);

            $tweets = $res['data']['output']['data']['tweets']
                ?? $res['data']['data']['tweets']
                ?? $res['data']['tweets']
                ?? [];

            $candidates = [];
            foreach (array_slice((array) $tweets, 0, $maxPerSource) as $tweet) {
                if (! is_array($tweet) || empty($tweet['text'])) {
                    continue;
                }
                $handle = ltrim((string) ($tweet['authorHandle'] ?? $tweet['username'] ?? ''), '@');
                $url = (string) ($tweet['url'] ?? ($handle !== '' && ! empty($tweet['id']) ? "https://x.com/{$handle}/status/{$tweet['id']}" : ''));
                if ($url === '') {
                    continue;
                }
                $candidates[] = [
                    'platform' => 'x',
                    'source_provider' => 'treg',
                    'treg_call_id' => $res['call_id'],
                    'cost_micro_usd' => $res['cost_micro'],
                    'source_url' => $url,
                    'author_name' => (string) ($tweet['authorName'] ?? ($handle !== '' ? '@'.$handle : 'X User')),
                    'author_handle' => $handle !== '' ? '@'.$handle : null,
                    'author_url' => $handle !== '' ? 'https://x.com/'.$handle : null,
                    'title' => mb_substr(trim((string) $tweet['text']), 0, 110),
                    'snippet' => mb_substr(trim((string) $tweet['text']), 0, 800),
                    'matched_keyword' => $query,
                ];
            }

            $this->sourceHealth['x'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Treg X live' : 'No matching X posts',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['x'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * Hacker News Algolia API — free, unauthenticated, reliable from VPS IPs,
     * rich with Ask HN / tool-comparison / SaaS buyer threads.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchHackerNews(string $query, int $maxPerSource): array
    {
        try {
            $sinceTs = now()->subDays(30)->timestamp;
            $res = Http::timeout(8)->get('https://hn.algolia.com/api/v1/search_by_date', [
                'query' => $query,
                'tags' => '(story,ask_hn)',
                'numericFilters' => "created_at_i>{$sinceTs}",
                'hitsPerPage' => $maxPerSource,
            ]);

            if (! $res->successful()) {
                $this->sourceHealth['hackernews'] = [
                    'status' => 'error',
                    'count' => 0,
                    'message' => 'HN Algolia HTTP '.$res->status(),
                ];

                return [];
            }

            $hits = $res->json('hits') ?? [];
            $candidates = [];
            foreach (array_slice((array) $hits, 0, $maxPerSource) as $hit) {
                if (! is_array($hit) || empty($hit['objectID'])) {
                    continue;
                }
                $title = trim((string) ($hit['title'] ?? ''));
                $storyText = trim(strip_tags((string) ($hit['story_text'] ?? '')));
                $snippet = $storyText !== '' ? "{$title}\n\n{$storyText}" : $title;
                if ($snippet === '') {
                    continue;
                }
                $author = trim((string) ($hit['author'] ?? 'hn_user'));
                $candidates[] = [
                    'platform' => 'hackernews',
                    'source_provider' => 'hn_algolia',
                    'treg_call_id' => null,
                    'cost_micro_usd' => 0,
                    'source_url' => 'https://news.ycombinator.com/item?id='.$hit['objectID'],
                    'author_name' => $author,
                    'author_handle' => $author,
                    'author_url' => $author !== '' ? 'https://news.ycombinator.com/user?id='.$author : null,
                    'title' => mb_substr($title, 0, 200),
                    'snippet' => mb_substr($snippet, 0, 800),
                    'matched_keyword' => $query,
                ];
            }

            $this->sourceHealth['hackernews'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'HN Algolia live' : 'No matching HN threads in 30d',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['hackernews'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * Panoski high-intent Google SERP dorks ("best [category] reddit", "[category] alternatives")
     * via Serper.dev API when SERPER_API_KEY is configured. Automatically maps each hit
     * to its native platform (reddit, x, linkedin, skool, web).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchSerpHighIntent(string $query, int $maxPerSource): array
    {
        $serperKey = trim((string) config('laravel-crm.opportunities.serper_api_key', env('SERPER_API_KEY', '')));
        if ($serperKey === '') {
            $this->sourceHealth['serp'] = ['status' => 'skipped', 'count' => 0, 'message' => 'Set SERPER_API_KEY for Google high-intent dorks'];

            return [];
        }

        $dork = "(site:reddit.com/r/ OR site:x.com OR site:indiehackers.com) \"{$query}\" (best OR alternatives OR recommend OR \"what do you use\")";

        try {
            $res = Http::withHeaders([
                'X-API-KEY' => $serperKey,
                'Content-Type' => 'application/json',
            ])->timeout(10)->post('https://google.serper.dev/search', [
                'q' => $dork,
                'num' => $maxPerSource,
                'tbs' => 'qdr:m',
            ]);

            if (! $res->successful()) {
                $this->sourceHealth['serp'] = ['status' => 'error', 'count' => 0, 'message' => 'Serper HTTP '.$res->status()];

                return [];
            }

            $organic = $res->json('organic') ?? [];
            $candidates = [];
            foreach (array_slice((array) $organic, 0, $maxPerSource) as $hit) {
                if (! is_array($hit) || empty($hit['link'])) {
                    continue;
                }
                $link = (string) $hit['link'];
                $title = trim((string) ($hit['title'] ?? ''));
                $body = trim((string) ($hit['snippet'] ?? ''));
                $snippet = $body !== '' ? "{$title}\n\n{$body}" : $title;
                if ($snippet === '') {
                    continue;
                }

                $platform = $this->detectPlatformFromUrl($link);
                $candidates[] = [
                    'platform' => $platform,
                    'source_provider' => 'serper',
                    'treg_call_id' => null,
                    'cost_micro_usd' => 0,
                    'source_url' => $link,
                    'author_name' => $platform === 'reddit' ? 'Reddit Thread' : ucfirst($platform).' Thread',
                    'author_handle' => null,
                    'author_url' => null,
                    'title' => mb_substr($title, 0, 200),
                    'snippet' => mb_substr($snippet, 0, 800),
                    'matched_keyword' => $query,
                ];
            }

            $this->sourceHealth['serp'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Google high-intent dorks live' : 'No SERP matches',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['serp'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{type: string, intent_score: int, intent_reason: string, ai_draft: string, dm_draft: ?string, draft_mode: string}
     */
    protected function scoreAndDraft(
        WorkspaceProfile $profile,
        array $item,
        AiProviderInterface $ai,
        CommentDraftingEngine $drafter
    ): array {
        $snippetLower = mb_strtolower((string) $item['snippet'], 'UTF-8');
        $isHighIntent = str_contains($snippetLower, '?')
            || str_contains($snippetLower, 'recommend')
            || str_contains($snippetLower, 'alternative')
            || str_contains($snippetLower, 'looking for')
            || str_contains($snippetLower, 'what do you use')
            || str_contains($snippetLower, 'struggling');

        $defaultMode = $isHighIntent ? 'direct_solution' : 'authority';
        $fallbackType = $isHighIntent ? Opportunity::TYPE_HIGH_INTENT_DM : Opportunity::TYPE_COMMENT_POST;
        $fallbackScore = $isHighIntent ? 84 : 72;
        $fallbackReason = $isHighIntent
            ? 'Active question or tool comparison aligned with "'.$item['matched_keyword'].'".'
            : 'Relevant public discussion matching ICP keyword "'.$item['matched_keyword'].'".';

        $type = $fallbackType;
        $intentScore = $fallbackScore;
        $intentReason = $fallbackReason;
        $aiDraft = null;
        $dmDraft = null;

        if ($ai->isConfigured()) {
            try {
                $reply = $ai->chat([
                    [
                        'role' => 'system',
                        'content' => 'Return ONLY valid JSON with keys: "type" ("comment_post" or "high_intent_dm"), "intent_score" (integer 1-100), "intent_reason" (1 short sentence), "ai_draft" (a sharp, human first-person public reply following the non-pitch rule: answer the question first, mention 2-3 approaches if they ask for tools, NEVER include links, NEVER summarize the post in third person), and "dm_draft" (if high_intent_dm, a casual 2-sentence DM: "Hey, saw you\'re [problem]. I built a tool that [ties to problem]. Want to try it out?", otherwise null). No markdown fences.',
                    ],
                    [
                        'role' => 'user',
                        'content' => "Our Business: {$profile->company_name} — {$profile->business_summary}\nPlatform: {$item['platform']}\nAuthor: {$item['author_name']}\nPost:\n".mb_substr((string) $item['snippet'], 0, 650),
                    ],
                ], ['max_tokens' => 360, 'temperature' => 0.35]);

                $clean = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/m', '', (string) ($reply['content'] ?? '')));
                $decoded = json_decode($clean, true);

                if (is_array($decoded)) {
                    if (in_array($decoded['type'] ?? '', [Opportunity::TYPE_COMMENT_POST, Opportunity::TYPE_HIGH_INTENT_DM], true)) {
                        $type = (string) $decoded['type'];
                    }
                    if (isset($decoded['intent_score'])) {
                        $intentScore = max(1, min(100, (int) $decoded['intent_score']));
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
            } catch (\Throwable) {
                // Fall through cleanly to CommentDraftingEngine fallback.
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
            'type' => $type,
            'intent_score' => $intentScore,
            'intent_reason' => $intentReason,
            'ai_draft' => $aiDraft,
            'dm_draft' => $dmDraft,
            'draft_mode' => $type === Opportunity::TYPE_HIGH_INTENT_DM ? 'direct_solution' : $defaultMode,
        ];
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
