<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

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

    public const MAX_X_POST_CHARS = 500;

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

        // 2. Reddit Search (Treg treg.reddit.search.posts + public Reddit JSON fallback)
        $rawCandidates = array_merge($rawCandidates, $this->fetchReddit($treg, $profile->team_id, $query, $maxPerSource));

        // 3. X (Twitter) Search via Treg (treg.x.search.posts)
        $rawCandidates = array_merge($rawCandidates, $this->fetchTregX($treg, $profile->team_id, $query, $maxPerSource));

        // 4. Facebook Public Post Search via Treg (justoneapi.facebook-search-post-v1)
        $rawCandidates = array_merge($rawCandidates, $this->fetchTregFacebook($treg, $profile->team_id, $query, $maxPerSource));

        // 5. Instagram Hashtag Post Search via Treg (treg.instagram.hashtag.posts)
        $rawCandidates = array_merge($rawCandidates, $this->fetchTregInstagram($treg, $profile->team_id, $query, $maxPerSource));

        // 6. Hacker News High-Intent Search via Algolia API (free, reliable, zero datacenter blocks)
        $rawCandidates = array_merge($rawCandidates, $this->fetchHackerNews($query, $maxPerSource));

        // 7. High-Intent Google / SERP Dorks via Treg (treg.google.serp.organic) or optional Serper BYOK
        $rawCandidates = array_merge($rawCandidates, $this->fetchSerpHighIntent($treg, $profile->team_id, $query, $maxPerSource));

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

            if ($effectiveScore < self::MIN_INTENT_SCORE) {
                continue;
            }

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

        // 1. Try Treg Reddit endpoint (default: treg.reddit.search.posts, POST {"q": "...", "sort": "new"})
        $tregRedditEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.reddit_endpoint', 'treg.reddit.search.posts');
        if ($treg->isConfigured() && $tregRedditEndpoint !== '') {
            try {
                $res = $treg->call($tregRedditEndpoint, 'POST', [
                    'q' => $query,
                    'sort' => 'new',
                    'time' => 'week',
                    'limit' => $maxPerSource,
                ], $teamId);

                $posts = $res['data']['output']['posts']
                    ?? $res['data']['posts']
                    ?? $res['data']['output']['data']['posts']
                    ?? $res['data']['data']['posts']
                    ?? $res['data']['results']
                    ?? [];

                foreach (array_slice((array) $posts, 0, $maxPerSource * 2) as $post) {
                    if (! is_array($post)) {
                        continue;
                    }
                    $postDate = $post['created_utc'] ?? $post['created_at'] ?? $post['createdAt'] ?? $post['date'] ?? $post['time'] ?? null;
                    if (! $this->isWithinRecencyWindow($postDate, 14)) {
                        continue;
                    }
                    $permalink = (string) ($post['permalink'] ?? '');
                    $url = (string) ($post['url'] ?? ($permalink !== '' ? 'https://www.reddit.com'.$permalink : ''));
                    if ($url === '') {
                        continue;
                    }
                    $title = trim((string) ($post['title'] ?? ''));
                    $body = trim((string) ($post['selftext'] ?? $post['text'] ?? $post['body'] ?? ''));
                    $snippet = $body !== '' ? "{$title}\n\n{$body}" : $title;
                    if ($snippet === '') {
                        continue;
                    }
                    $author = ltrim((string) ($post['author'] ?? $post['username'] ?? 'redditor'), 'u/');
                    $candidates[] = [
                        'platform' => 'reddit',
                        'source_provider' => 'treg',
                        'treg_call_id' => $res['call_id'],
                        'cost_micro_usd' => $res['cost_micro'],
                        'source_url' => $url,
                        'author_name' => 'u/'.$author,
                        'author_handle' => 'u/'.$author,
                        'author_url' => $author !== '' ? 'https://www.reddit.com/user/'.$author : null,
                        'title' => mb_substr($title ?: $snippet, 0, 200),
                        'snippet' => mb_substr($snippet, 0, 800),
                        'matched_keyword' => $query,
                    ];
                    if (count($candidates) >= $maxPerSource) {
                        break;
                    }
                }

                if (count($candidates) > 0) {
                    $this->sourceHealth['reddit'] = ['status' => 'ok', 'count' => count($candidates), 'message' => 'Treg Reddit live (recent)'];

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
                $pullpush = $this->fetchRedditViaPullPush($query, $maxPerSource);
                if ($pullpush !== null) {
                    return $pullpush;
                }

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
            $pullpush = $this->fetchRedditViaPullPush($query, $maxPerSource);
            if ($pullpush !== null) {
                return $pullpush;
            }

            $this->sourceHealth['reddit'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * Zero-key Reddit archive fallback (PullPush) when reddit.com blocks datacenter IPs (HTTP 403/429).
     *
     * @return array<int, array<string, mixed>>|null
     */
    protected function fetchRedditViaPullPush(string $query, int $maxPerSource): ?array
    {
        try {
            $res = Http::timeout(12)->acceptJson()->get('https://api.pullpush.io/reddit/search/submission/', [
                'q' => $query,
                'size' => $maxPerSource,
                'sort' => 'desc',
                'sort_type' => 'created_utc',
            ]);

            if (! $res->successful()) {
                return null;
            }

            $rows = $res->json('data') ?? [];
            $candidates = [];
            foreach (array_slice((array) $rows, 0, $maxPerSource) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $permalink = (string) ($row['permalink'] ?? '');
                $url = $permalink !== '' ? 'https://www.reddit.com'.$permalink : (string) ($row['full_link'] ?? $row['url'] ?? '');
                if ($url === '') {
                    continue;
                }
                $title = trim((string) ($row['title'] ?? ''));
                $body = trim((string) ($row['selftext'] ?? ''));
                $snippet = $body !== '' ? "{$title}\n\n{$body}" : $title;
                if ($snippet === '') {
                    continue;
                }
                $author = ltrim((string) ($row['author'] ?? 'redditor'), 'u/');
                $candidates[] = [
                    'platform' => 'reddit',
                    'source_provider' => 'pullpush',
                    'treg_call_id' => null,
                    'cost_micro_usd' => 0,
                    'source_url' => $url,
                    'author_name' => 'u/'.$author,
                    'author_handle' => 'u/'.$author,
                    'author_url' => $author !== '' && $author !== '[deleted]' ? 'https://www.reddit.com/user/'.$author : null,
                    'title' => mb_substr($title ?: $snippet, 0, 200),
                    'snippet' => mb_substr($snippet, 0, 800),
                    'matched_keyword' => $query,
                ];
            }

            $this->sourceHealth['reddit'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Reddit PullPush live' : 'No matching Reddit threads',
            ];

            return $candidates;
        } catch (\Throwable) {
            return null;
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
            $sinceDate = now()->subDays(7)->toDateString();
            $quotedQuery = str_contains($query, ' ') && ! str_contains($query, '"')
                ? '"'.$query.'"'
                : $query;
            $baseFilters = "-filter:retweets -filter:replies -filter:links lang:en since:{$sinceDate}";
            $buyerIntentTerms = '("looking for" OR "anyone recommend" OR "what do you use" OR "any recommendations" OR "alternative to" OR "switched from" OR "anyone using")';

            $queries = [
                "{$quotedQuery} {$buyerIntentTerms} {$baseFilters}",
                "{$quotedQuery} {$baseFilters}",
            ];

            $candidates = [];
            $seenUrls = [];

            foreach ($queries as $searchQuery) {
                $res = $treg->call($xEndpoint, 'POST', [
                    'q' => $searchQuery,
                ], $teamId);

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
                    if (! $this->isWithinRecencyWindow($tweetDate, 14)) {
                        continue;
                    }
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
                    ];

                    if (count($candidates) >= $maxPerSource) {
                        break 2;
                    }
                }

                // Only run the broader fallback query if the strict buyer-intent query returned zero passing posts.
                if (count($candidates) > 0) {
                    break;
                }
            }

            $this->sourceHealth['x'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Treg X live (buyer-filtered)' : 'No matching buyer-intent X posts',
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
            '/\b(here\'?s (what happened|exactly what|how (we|i|to))|we run |we built |case study|step[- ]by[- ]step guide|ultimate guide|complete guide|bookmark this|a thread|comment ["\']?[a-z0-9]+["\']? (and|to|for) (i\'?ll|get|receive)|dm me ["\']?[a-z0-9]+["\']?)\b|🧵/iu',
            $text
        ) === 1;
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
            $res = $treg->call($fbEndpoint, 'GET', [
                'keyword' => $query,
                'startDate' => now()->subDays(14)->toDateString(),
                'endDate' => now()->toDateString(),
            ], $teamId, '0.05');

            $posts = $res['data']['data']['posts']
                ?? $res['data']['posts']
                ?? $res['data']['data']
                ?? $res['data']['results']
                ?? [];

            $candidates = [];
            foreach (array_slice((array) $posts, 0, $maxPerSource) as $post) {
                if (! is_array($post)) {
                    continue;
                }
                $text = trim((string) ($post['text'] ?? $post['message'] ?? $post['content'] ?? ''));
                $url = (string) ($post['url'] ?? $post['post_url'] ?? $post['permalink'] ?? '');
                if ($url === '' || $text === '') {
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
                ];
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
     * Public Instagram hashtag post search via Treg (default: treg.instagram.hashtag.posts).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchTregInstagram(TregClient $treg, ?int $teamId, string $query, int $maxPerSource): array
    {
        $igEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.instagram_endpoint', 'treg.instagram.hashtag.posts');
        if (! $treg->isConfigured() || $igEndpoint === '') {
            $this->sourceHealth['instagram'] = [
                'status' => 'skipped',
                'count' => 0,
                'message' => $treg->isConfigured() ? 'Treg Instagram endpoint disabled' : 'TREG_TOKEN not configured',
            ];

            return [];
        }

        $hashtag = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $query));
        if ($hashtag === '') {
            $this->sourceHealth['instagram'] = ['status' => 'skipped', 'count' => 0, 'message' => 'Empty hashtag'];

            return [];
        }

        try {
            $res = $treg->call($igEndpoint, 'POST', [
                'hashtag' => $hashtag,
                'limit' => $maxPerSource,
            ], $teamId);

            $posts = $res['data']['posts']
                ?? $res['data']['output']['data']['posts']
                ?? $res['data']['data']['posts']
                ?? $res['data']['items']
                ?? [];

            $candidates = [];
            foreach (array_slice((array) $posts, 0, $maxPerSource) as $post) {
                if (! is_array($post)) {
                    continue;
                }
                $caption = trim((string) ($post['caption'] ?? $post['text'] ?? ($post['caption']['text'] ?? '')));
                $shortcode = (string) ($post['shortcode'] ?? $post['code'] ?? '');
                $url = (string) ($post['url'] ?? ($shortcode !== '' ? "https://www.instagram.com/p/{$shortcode}/" : ''));
                if ($url === '' || $caption === '') {
                    continue;
                }
                $username = ltrim((string) ($post['username'] ?? $post['ownerUsername'] ?? ($post['owner']['username'] ?? '')), '@');
                $candidates[] = [
                    'platform' => 'instagram',
                    'source_provider' => 'treg',
                    'treg_call_id' => $res['call_id'],
                    'cost_micro_usd' => $res['cost_micro'],
                    'source_url' => $url,
                    'author_name' => $username !== '' ? '@'.$username : 'Instagram Creator',
                    'author_handle' => $username !== '' ? '@'.$username : null,
                    'author_url' => $username !== '' ? 'https://www.instagram.com/'.$username.'/' : null,
                    'title' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $caption)), 0, 110),
                    'snippet' => mb_substr($caption, 0, 800),
                    'matched_keyword' => '#'.$hashtag,
                ];
            }

            $this->sourceHealth['instagram'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Treg Instagram live' : 'No matching Instagram posts',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['instagram'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * Hacker News Algolia API — free, unauthenticated, reliable from VPS IPs.
     * Strictly filters for hyper-recent threads (last 7 days) sorted newest-first with phrase matching.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchHackerNews(string $query, int $maxPerSource): array
    {
        try {
            $sinceTs = now()->subDays(7)->timestamp;
            $res = Http::timeout(15)->retry(2, 300)->get('https://hn.algolia.com/api/v1/search_by_date', [
                'query' => '"'.$query.'"',
                'tags' => '(story,ask_hn)',
                'restrictSearchableAttributes' => 'title,story_text',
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
                if (isset($hit['created_at_i']) && (int) $hit['created_at_i'] < $sinceTs) {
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
     * split into dedicated Reddit + Multi-Social (X, Facebook Groups, Instagram, LinkedIn) queries,
     * filtering out google.com/goto & ad redirect junk.
     * Runs on Treg (`treg.google.serp.organic`) first, falling back to BYOK Serper.dev (`SERPER_API_KEY`).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetchSerpHighIntent(TregClient $treg, ?int $teamId, string $query, int $maxPerSource): array
    {
        $afterDate = now()->subDays(14)->toDateString();
        $dorks = [
            "site:reddit.com/r/ {$query} (best OR alternatives OR recommend OR \"what do you use\" OR \"looking for\") after:{$afterDate}",
            "(site:facebook.com/groups/ OR site:instagram.com/p/ OR site:linkedin.com/posts/) \"{$query}\" (best OR alternatives OR recommend OR help OR tool) after:{$afterDate}",
        ];
        $perDork = max(2, (int) ceil($maxPerSource / 2));

        // 1. Primary: Treg Google SERP (runs on the same TREG_TOKEN with zero extra API keys)
        $tregSerpEndpoint = $this->resolveTregEndpoint('laravel-crm.treg.serp_endpoint', 'treg.google.serp.organic');
        if ($treg->isConfigured() && $tregSerpEndpoint !== '') {
            $candidates = [];
            try {
                foreach ($dorks as $dork) {
                    $res = $treg->call($tregSerpEndpoint, 'POST', [
                        'q' => $dork,
                        'limit' => $perDork,
                    ], $teamId);

                    $results = $res['data']['output']['results']
                        ?? $res['data']['results']
                        ?? $res['data']['organic']
                        ?? [];

                    foreach (array_slice((array) $results, 0, $perDork) as $hit) {
                        if (! is_array($hit)) {
                            continue;
                        }
                        if (! $this->isWithinRecencyWindow($hit['date'] ?? null, 14)) {
                            continue;
                        }
                        $link = (string) ($hit['url'] ?? $hit['link'] ?? '');
                        if ($link === '' || $this->isJunkRedirectUrl($link)) {
                            continue;
                        }
                        $title = trim((string) ($hit['title'] ?? ''));
                        $body = trim((string) ($hit['snippet'] ?? $hit['description'] ?? ''));
                        $snippet = $body !== '' ? "{$title}\n\n{$body}" : $title;
                        if ($snippet === '') {
                            continue;
                        }
                        $platform = $this->detectPlatformFromUrl($link);
                        $candidates[] = [
                            'platform' => $platform,
                            'source_provider' => 'treg',
                            'treg_call_id' => $res['call_id'],
                            'cost_micro_usd' => $res['cost_micro'],
                            'source_url' => $link,
                            'author_name' => $platform === 'reddit' ? 'Reddit Thread' : ucfirst($platform).' Thread',
                            'author_handle' => null,
                            'author_url' => null,
                            'title' => mb_substr($title, 0, 200),
                            'snippet' => mb_substr($snippet, 0, 800),
                            'matched_keyword' => $query,
                        ];
                    }
                }

                if (count($candidates) > 0) {
                    $this->sourceHealth['serp'] = [
                        'status' => 'ok',
                        'count' => count($candidates),
                        'message' => 'Treg Google SERP live (14d)',
                    ];

                    return $candidates;
                }
            } catch (\Throwable) {
                // Fall through to optional Serper BYOK.
            }
        }

        // 2. Fallback: Serper.dev (BYOK SERPER_API_KEY)
        $serperKey = trim((string) config('laravel-crm.opportunities.serper_api_key', env('SERPER_API_KEY', '')));
        if ($serperKey === '') {
            $this->sourceHealth['serp'] = [
                'status' => $treg->isConfigured() ? 'empty' : 'skipped',
                'count' => 0,
                'message' => $treg->isConfigured() ? 'No recent SERP matches (14d)' : 'Set TREG_TOKEN or SERPER_API_KEY for Google high-intent dorks',
            ];

            return [];
        }

        try {
            $candidates = [];
            foreach ($dorks as $dork) {
                $res = Http::withHeaders([
                    'X-API-KEY' => $serperKey,
                    'Content-Type' => 'application/json',
                ])->timeout(10)->post('https://google.serper.dev/search', [
                    'q' => $dork,
                    'num' => $perDork,
                    'tbs' => 'qdr:w',
                ]);

                if (! $res->successful()) {
                    $this->sourceHealth['serp'] = ['status' => 'error', 'count' => count($candidates), 'message' => 'Serper HTTP '.$res->status()];

                    return $candidates;
                }

                $organic = $res->json('organic') ?? [];
                foreach (array_slice((array) $organic, 0, $perDork) as $hit) {
                    if (! is_array($hit) || empty($hit['link'])) {
                        continue;
                    }
                    if (! $this->isWithinRecencyWindow($hit['date'] ?? null, 14)) {
                        continue;
                    }
                    $link = (string) $hit['link'];
                    if ($this->isJunkRedirectUrl($link)) {
                        continue;
                    }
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
            }

            $this->sourceHealth['serp'] = [
                'status' => count($candidates) > 0 ? 'ok' : 'empty',
                'count' => count($candidates),
                'message' => count($candidates) > 0 ? 'Serper Google high-intent dorks live (7d)' : 'No recent SERP matches',
            ];

            return $candidates;
        } catch (\Throwable $e) {
            $this->sourceHealth['serp'] = ['status' => 'error', 'count' => 0, 'message' => $e->getMessage()];

            return [];
        }
    }

    /**
     * Hard client-side recency guard: drops any post whose timestamp/date string is older than $maxAgeDays.
     * Returns true when timestamp is missing/unparseable (relies on upstream query filter).
     */
    public function isWithinRecencyWindow(mixed $rawDate, int $maxAgeDays = 14): bool
    {
        if ($rawDate === null || $rawDate === '') {
            return true;
        }

        $cutoffTs = now()->subDays($maxAgeDays)->timestamp;

        if (is_numeric($rawDate)) {
            $ts = (int) $rawDate;
            if ($ts > 9999999999) {
                $ts = (int) floor($ts / 1000);
            }

            return $ts >= $cutoffTs;
        }

        $str = strtolower(trim((string) $rawDate));
        if ($str === '') {
            return true;
        }

        if (preg_match('/(\d+)\s+(year|month)s?\s+ago/', $str, $m) === 1) {
            $val = (int) $m[1];
            $days = $m[2] === 'year' ? $val * 365 : $val * 30;

            return $days <= $maxAgeDays;
        }

        if (preg_match('/(\d+)\s+week(s)?\s+ago/', $str, $m) === 1) {
            return ((int) $m[1] * 7) <= $maxAgeDays;
        }

        if (preg_match('/(\d+)\s+day(s)?\s+ago/', $str, $m) === 1) {
            return (int) $m[1] <= $maxAgeDays;
        }

        if (preg_match('/(hour|minute|second|just now|today|yesterday)/', $str) === 1) {
            return true;
        }

        $parsed = strtotime((string) $rawDate);
        if ($parsed !== false) {
            return $parsed >= $cutoffTs;
        }

        return true;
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
     * @param  array<string, mixed>  $item
     * @return array{type: string, intent_score: int, intent_reason: string, ai_draft: string, dm_draft: ?string, draft_mode: string}
     */
    protected function scoreAndDraft(
        WorkspaceProfile $profile,
        array $item,
        AiProviderInterface $ai,
        CommentDraftingEngine $drafter
    ): array {
        $snippetText = (string) $item['snippet'];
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

        if ($ai->isConfigured()) {
            try {
                $reply = $ai->chat([
                    [
                        'role' => 'system',
                        'content' => 'Return ONLY valid JSON with keys: "type" ("comment_post" or "high_intent_dm"), "intent_score" (integer 1-100), "intent_reason" (1 short sentence), "ai_draft" (a sharp, human first-person public reply following the non-pitch rule: answer the question first, mention 2-3 approaches if they ask for tools, NEVER include links, NEVER summarize the post in third person), and "dm_draft" (if high_intent_dm, a casual 2-sentence DM: "Hey, saw you\'re [problem]. I built a tool that [ties to problem]. Want to try it out?", otherwise null). Scoring rubric: score 75-100 ONLY when the author is an active buyer/seeker asking for tools, alternatives, recommendations, or help with a current problem; score 55-74 for genuine first-person discussions of a relevant pain point; score 1-25 for articles, essays, guides, listicles, case studies, newsletters, news, job posts, lead-magnet engagement bait, or vendor self-promotion (even if they contain rhetorical questions). No markdown fences.',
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
            } catch (\Throwable $e) {
                Log::warning('OpportunityDiscoveryService::scoreAndDraft AI call failed; falling back to CommentDraftingEngine.', [
                    'platform' => $item['platform'] ?? null,
                    'source_url' => $item['source_url'] ?? null,
                    'error' => $e->getMessage(),
                ]);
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
