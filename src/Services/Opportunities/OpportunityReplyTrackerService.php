<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OpportunityReplyTrackerService
{
    public const REDDIT_TELEMETRY_CACHE_PREFIX = 'alchemy:reddit_poll_telemetry:';

    public function __construct(
        private ?OpportunityActivityEvaluator $activityEvaluator = null,
        private ?RedditGuardrailService $redditGuardrail = null,
        private ?RedditWarmHandoffService $redditHandoff = null,
    ) {}

    /**
     * Poll public APIs (Reddit & Hacker News) for replies on engaged/attempted opportunities.
     *
     * @return array{checked: int, replies_detected: int, dead_flagged: int}
     */
    public function checkRepliesForTeam(?int $teamId = null, int $limit = 30): array
    {
        $summary = ['checked' => 0, 'replies_detected' => 0, 'dead_flagged' => 0];

        if (! Schema::hasTable((new Opportunity)->getTable())) {
            return $summary;
        }

        $query = Opportunity::withoutGlobalScopes()
            ->whereIn('status', [Opportunity::STATUS_ACTED, Opportunity::STATUS_ATTEMPTED])
            ->whereIn('platform', ['reddit', 'hackernews'])
            ->where(function ($q) {
                $cutoff = now()->subDays(14);
                $q->where('acted_at', '>=', $cutoff)
                    ->orWhere('attempted_at', '>=', $cutoff)
                    ->orWhere('discovered_at', '>=', $cutoff);
            })
            ->orderByRaw('CASE WHEN reply_checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('reply_checked_at')
            ->limit(max(1, min(100, $limit)));

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        foreach ($query->get() as $opp) {
            $res = $this->checkOpportunityReplies($opp);
            $summary['checked']++;
            $summary['replies_detected'] += $res['new_replies'];
            if ($res['dead_flagged']) {
                $summary['dead_flagged']++;
            }
        }

        return $summary;
    }

    /**
     * @return array{new_replies: int, dead_flagged: bool}
     */
    public function checkOpportunityReplies(Opportunity $opportunity): array
    {
        $platform = strtolower((string) $opportunity->platform);

        if ($platform === 'reddit') {
            return $this->checkRedditReplies($opportunity);
        }

        if ($platform === 'hackernews') {
            return $this->checkHackerNewsReplies($opportunity);
        }

        $opportunity->update(['reply_checked_at' => now()]);

        return ['new_replies' => 0, 'dead_flagged' => false];
    }

    /**
     * Record a comment reply detected by Alchemy Companion (LinkedIn, X, Facebook, Instagram, Skool).
     */
    public function recordExtensionCommentReply(
        ?int $teamId,
        string $platform,
        string $replierHandle,
        string $postUrl,
        string $snippet,
        CarbonInterface $repliedAt
    ): int {
        if (! Schema::hasTable((new Opportunity)->getTable())) {
            return 0;
        }

        $normPostUrl = $this->normalizeUrl($postUrl);
        $normHandle = ltrim(strtolower(trim($replierHandle)), '@/');

        if ($normPostUrl === '' && $normHandle === '') {
            return 0;
        }

        $candidates = Opportunity::withoutGlobalScopes()
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->where('platform', strtolower(trim($platform)))
            ->whereIn('status', [
                Opportunity::STATUS_ACTED,
                Opportunity::STATUS_ATTEMPTED,
                Opportunity::STATUS_PENDING_ACCESS,
                Opportunity::STATUS_NEW,
            ])
            ->latest('discovered_at')
            ->limit(150)
            ->get();

        $matched = 0;

        foreach ($candidates as $opp) {
            $oppUrl = $this->normalizeUrl((string) $opp->source_url);
            $oppHandle = ltrim(strtolower(trim((string) $opp->author_handle)), '@/');

            $urlMatch = $normPostUrl !== '' && $oppUrl !== '' && (
                $oppUrl === $normPostUrl
                || str_contains($oppUrl, $normPostUrl)
                || str_contains($normPostUrl, $oppUrl)
            );
            $handleMatch = $normPostUrl === '' && $normHandle !== '' && $oppHandle !== '' && $oppHandle === $normHandle;

            if (! $urlMatch && ! $handleMatch) {
                continue;
            }

            if (
                $opp->last_reply_at !== null
                && $opp->last_reply_at->greaterThanOrEqualTo($repliedAt)
                && trim((string) $opp->last_reply_snippet) === trim($snippet)
            ) {
                continue;
            }

            $authorLabel = $replierHandle !== '' ? $replierHandle : ($opp->author_name ?: 'Prospect');
            $this->applyDetectedReply($opp, $authorLabel, $snippet, $repliedAt, (int) $opp->comment_reply_count + 1);
            $matched++;
        }

        return $matched;
    }

    /**
     * @return array{new_replies: int, dead_flagged: bool, comment_removed?: bool, rate_limited?: bool}
     */
    protected function checkRedditReplies(Opportunity $opportunity): array
    {
        $url = (string) $opportunity->source_url;
        if (! preg_match('#^https?://(?:www\.|old\.)?reddit\.com/r/[^/]+/comments/[a-z0-9]+#i', $url)) {
            $opportunity->update(['reply_checked_at' => now()]);

            return ['new_replies' => 0, 'dead_flagged' => false];
        }

        // Respect active 403/429 backoff window instead of hammering Reddit.
        $telemetry = self::redditPollTelemetry($opportunity->team_id);
        if (! empty($telemetry['backoff_until']) && Carbon::parse($telemetry['backoff_until'])->isFuture()) {
            return ['new_replies' => 0, 'dead_flagged' => false, 'rate_limited' => true];
        }

        $targetCommentId = $this->extractRedditCommentId((string) ($opportunity->comment_url ?? ''));
        $threadJsonUrl = rtrim((string) (preg_replace('/[?#].*$/', '', $url) ?? $url), '/').'.json?sort=new&limit=50';
        $commentJsonUrl = ($targetCommentId !== null && $opportunity->comment_url)
            ? (rtrim((string) (preg_replace('/[?#].*$/', '', (string) $opportunity->comment_url) ?? $opportunity->comment_url), '/').'.json?limit=50')
            : null;

        try {
            $response = $this->fetchRedditJson($threadJsonUrl, $opportunity->team_id);

            if ($response['rate_limited']) {
                return ['new_replies' => 0, 'dead_flagged' => false, 'rate_limited' => true];
            }

            if (! $response['ok']) {
                $opportunity->update(['reply_checked_at' => now()]);

                return ['new_replies' => 0, 'dead_flagged' => false];
            }

            $payload = $response['data'];
            if (! is_array($payload) || count($payload) < 2) {
                $opportunity->update(['reply_checked_at' => now()]);

                return ['new_replies' => 0, 'dead_flagged' => false];
            }

            $post = $payload[0]['data']['children'][0]['data'] ?? [];
            $comments = $payload[1]['data']['children'] ?? [];
            $updates = ['reply_checked_at' => now()];

            if (is_array($post) && $post !== []) {
                if (isset($post['num_comments'])) {
                    $updates['comment_count'] = max(0, (int) $post['num_comments']);
                }
                if (isset($post['score'])) {
                    $updates['engagement_score'] = max(0, (int) $post['score']);
                }
                if ($opportunity->posted_at === null && isset($post['created_utc']) && is_numeric($post['created_utc'])) {
                    $updates['posted_at'] = Carbon::createFromTimestampUTC((int) $post['created_utc']);
                }
            }

            $latestCommentTs = $this->findLatestRedditCommentTimestamp((array) $comments);
            if ($latestCommentTs !== null) {
                $updates['last_activity_at'] = $latestCommentTs;
            }

            $operatorUsername = $this->resolveOperatorRedditUsername($opportunity);
            $draftPrefix = $this->normalizeSnippetPrefix((string) ($opportunity->ai_draft ?? ''));
            $since = $opportunity->acted_at ?? $opportunity->attempted_at ?? $opportunity->discovered_at ?? now()->subDays(7);

            $replies = [];
            $matchMeta = ['matched' => false, 'matched_permalink' => null, 'comment_removed' => false];
            $this->collectRedditReplies(
                (array) $comments,
                $targetCommentId,
                $draftPrefix,
                $since,
                $replies,
                $operatorUsername,
                $matchMeta
            );

            // If target comment was collapsed under "more" in the top-50 thread listing, fetch its direct permalink JSON.
            if (! $matchMeta['matched'] && $commentJsonUrl !== null) {
                $deepResponse = $this->fetchRedditJson($commentJsonUrl, $opportunity->team_id);
                if ($deepResponse['rate_limited']) {
                    return ['new_replies' => 0, 'dead_flagged' => false, 'rate_limited' => true];
                }
                if ($deepResponse['ok'] && is_array($deepResponse['data']) && count($deepResponse['data']) >= 2) {
                    $deepComments = $deepResponse['data'][1]['data']['children'] ?? [];
                    $this->collectRedditReplies(
                        (array) $deepComments,
                        $targetCommentId,
                        $draftPrefix,
                        $since,
                        $replies,
                        $operatorUsername,
                        $matchMeta
                    );
                }
            }

            if (empty($opportunity->comment_url) && ! empty($matchMeta['matched_permalink'])) {
                $updates['comment_url'] = Str::limit((string) $matchMeta['matched_permalink'], 1000, '');
            }

            $commentRemoved = (bool) ($matchMeta['comment_removed'] ?? false);
            if ($commentRemoved && $opportunity->comment_removed_at === null) {
                $updates['comment_removed_at'] = now();
                $updates['comment_removed_reason'] = 'comment_removed_by_mod';
            }

            $opportunity->update($updates);
            $opportunity->refresh();

            $newReplies = 0;
            if ($replies !== []) {
                usort($replies, static fn (array $a, array $b): int => $b['replied_at']->getTimestamp() <=> $a['replied_at']->getTimestamp());
                $latest = $replies[0];
                $totalFound = count($replies);

                if (
                    $totalFound > (int) $opportunity->comment_reply_count
                    || $opportunity->last_reply_at === null
                    || $latest['replied_at']->greaterThan($opportunity->last_reply_at)
                ) {
                    $newReplies = max(1, $totalFound - (int) $opportunity->comment_reply_count);
                    $this->applyDetectedReply(
                        $opportunity,
                        $latest['author'],
                        $latest['snippet'],
                        $latest['replied_at'],
                        max($totalFound, (int) $opportunity->comment_reply_count + $newReplies)
                    );
                }
            }

            $selftext = strtolower(trim((string) ($post['selftext'] ?? '')));
            $flags = [
                'locked' => (bool) ($post['locked'] ?? false),
                'archived' => (bool) ($post['archived'] ?? false),
                'removed' => ! empty($post['removed_by_category']) || $selftext === '[removed]' || $selftext === '[deleted]',
            ];

            $evaluator = $this->activityEvaluator ?? app(OpportunityActivityEvaluator::class);
            $eval = $evaluator->evaluateOpportunity($opportunity->fresh(), $flags, true);

            return [
                'new_replies' => $newReplies,
                'dead_flagged' => $eval['flagged'],
                'comment_removed' => $commentRemoved,
            ];
        } catch (\Throwable $e) {
            Log::warning('Reddit reply check failed', [
                'opportunity_id' => $opportunity->id,
                'error' => $e->getMessage(),
            ]);
            $opportunity->update(['reply_checked_at' => now()]);

            return ['new_replies' => 0, 'dead_flagged' => false];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function redditPollTelemetry(?int $teamId): ?array
    {
        $key = self::REDDIT_TELEMETRY_CACHE_PREFIX.($teamId ?? 'global');
        $data = Cache::get($key);

        return is_array($data) ? $data : null;
    }

    /**
     * Fetch Reddit JSON via OAuth bearer token when configured, falling back to public JSON.
     * Records explicit backoff telemetry on HTTP 403/429 instead of silently swallowing errors.
     *
     * @return array{ok: bool, status: int, data: mixed, rate_limited: bool}
     */
    protected function fetchRedditJson(string $publicJsonUrl, ?int $teamId): array
    {
        $cacheKey = self::REDDIT_TELEMETRY_CACHE_PREFIX.($teamId ?? 'global');
        $prev = Cache::get($cacheKey);
        if (is_array($prev) && ! empty($prev['backoff_until'])) {
            try {
                if (now()->lt(Carbon::parse((string) $prev['backoff_until']))) {
                    return [
                        'ok' => false,
                        'status' => (int) ($prev['status'] ?? 429),
                        'data' => null,
                        'rate_limited' => true,
                    ];
                }
            } catch (\Throwable) {
                // Ignore malformed cached timestamp and proceed.
            }
        }

        $userAgent = (string) config('laravel-crm.opportunities.reddit_user_agent', 'AlchemyCRM/1.0 (+https://techfusion-alchemy.xyz)');
        $token = $this->resolveRedditOAuthToken($userAgent);

        if ($token !== null) {
            $oauthUrl = (string) preg_replace('#^https?://(?:www\.|old\.)?reddit\.com/#i', 'https://oauth.reddit.com/', $publicJsonUrl);
            $res = Http::withHeaders([
                'Authorization' => 'Bearer '.$token,
                'User-Agent' => $userAgent,
                'Accept' => 'application/json',
            ])->timeout(6)->get($oauthUrl);
        } else {
            $res = Http::withHeaders([
                'User-Agent' => $userAgent,
                'Accept' => 'application/json',
            ])->timeout(6)->get($publicJsonUrl);
        }

        $status = $res->status();

        if (in_array($status, [403, 429], true)) {
            $consecutive = is_array($prev) ? ((int) ($prev['consecutive_errors'] ?? 0) + 1) : 1;
            $headerRetry = is_numeric($res->header('Retry-After')) ? max(60, (int) $res->header('Retry-After')) : 0;
            $expBackoff = (int) min(21600, 120 * (2 ** min($consecutive - 1, 7)));
            $retryAfter = max($headerRetry, $expBackoff);
            $telemetry = [
                'status' => $status,
                'consecutive_errors' => $consecutive,
                'retry_after_seconds' => $retryAfter,
                'backoff_until' => now()->addSeconds($retryAfter)->toIso8601String(),
                'occurred_at' => now()->toIso8601String(),
                'used_oauth' => $token !== null,
            ];
            Cache::put($cacheKey, $telemetry, now()->addSeconds(max(7200, $retryAfter + 600)));
            if (in_array($consecutive, [1, 3, 10], true) || ($consecutive % 25) === 0) {
                Log::warning('Reddit JSON polling rate-limited or blocked', array_merge($telemetry, ['team_id' => $teamId]));
            }

            return ['ok' => false, 'status' => $status, 'data' => null, 'rate_limited' => true];
        }

        if ($res->successful()) {
            Cache::forget($cacheKey);

            return ['ok' => true, 'status' => $status, 'data' => $res->json(), 'rate_limited' => false];
        }

        return ['ok' => false, 'status' => $status, 'data' => null, 'rate_limited' => false];
    }

    protected function resolveRedditOAuthToken(string $userAgent): ?string
    {
        $clientId = trim((string) config('laravel-crm.opportunities.reddit_client_id', ''));
        $clientSecret = trim((string) config('laravel-crm.opportunities.reddit_client_secret', ''));
        if ($clientId === '' || $clientSecret === '') {
            return null;
        }

        $cacheKey = 'alchemy:reddit_oauth_token:'.hash('sha256', $clientId);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $res = Http::withBasicAuth($clientId, $clientSecret)
                ->withHeaders(['User-Agent' => $userAgent])
                ->asForm()
                ->timeout(6)
                ->post('https://www.reddit.com/api/v1/access_token', [
                    'grant_type' => 'client_credentials',
                ]);

            if ($res->successful()) {
                $accessToken = trim((string) ($res->json('access_token') ?? ''));
                $expiresIn = max(300, min(3300, (int) ($res->json('expires_in') ?? 3600) - 300));
                if ($accessToken !== '') {
                    Cache::put($cacheKey, $accessToken, now()->addSeconds($expiresIn));

                    return $accessToken;
                }
            }
        } catch (\Throwable) {
            // Fall through to unauthenticated public JSON.
        }

        return null;
    }

    protected function resolveOperatorRedditUsername(Opportunity $opportunity): ?string
    {
        $guardrail = $this->redditGuardrail ?? app(RedditGuardrailService::class);

        $opportunity->loadMissing('opportunitySearch');
        $campaignId = $opportunity->opportunitySearch?->linkedin_campaign_id;
        if ($campaignId !== null) {
            $campaign = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)->find($campaignId);
            if ($campaign !== null) {
                $fromCampaign = $guardrail->normalizeRedditUsername($campaign->account_key);
                if ($fromCampaign !== null) {
                    return $fromCampaign;
                }
            }
        }

        if (Schema::hasTable((new WorkspaceProfile)->getTable())) {
            $profile = WorkspaceProfile::withoutGlobalScopes()
                ->when($opportunity->team_id !== null, fn ($q) => $q->where('team_id', $opportunity->team_id))
                ->first();

            if ($profile !== null) {
                $handles = is_array($profile->social_handles ?? null) ? $profile->social_handles : [];
                $fromHandle = $guardrail->normalizeRedditUsername(is_string($handles['reddit'] ?? null) ? $handles['reddit'] : null);
                if ($fromHandle !== null) {
                    return $fromHandle;
                }
            }
        }

        return null;
    }

    /**
     * @return array{new_replies: int, dead_flagged: bool}
     */
    protected function checkHackerNewsReplies(Opportunity $opportunity): array
    {
        if (! preg_match('/[?&]id=(\d+)/', (string) $opportunity->source_url, $m)) {
            $opportunity->update(['reply_checked_at' => now()]);

            return ['new_replies' => 0, 'dead_flagged' => false];
        }

        $itemId = $m[1];

        try {
            $res = Http::timeout(6)->get("https://hn.algolia.com/api/v1/items/{$itemId}");
            if (! $res->successful()) {
                $opportunity->update(['reply_checked_at' => now()]);

                return ['new_replies' => 0, 'dead_flagged' => false];
            }

            $data = $res->json();
            if (! is_array($data)) {
                $opportunity->update(['reply_checked_at' => now()]);

                return ['new_replies' => 0, 'dead_flagged' => false];
            }

            $children = is_array($data['children'] ?? null) ? $data['children'] : [];
            $updates = ['reply_checked_at' => now()];

            if (isset($data['points']) && is_numeric($data['points'])) {
                $updates['engagement_score'] = max(0, (int) $data['points']);
            }
            $totalComments = $this->countHnComments($children);
            $updates['comment_count'] = $totalComments;

            if ($opportunity->posted_at === null && isset($data['created_at_i']) && is_numeric($data['created_at_i'])) {
                $updates['posted_at'] = Carbon::createFromTimestampUTC((int) $data['created_at_i']);
            }

            $latestTs = $this->findLatestHnTimestamp($children);
            if ($latestTs !== null) {
                $updates['last_activity_at'] = $latestTs;
            }

            $targetCommentId = null;
            if ($opportunity->comment_url && preg_match('/[?&]id=(\d+)/', (string) $opportunity->comment_url, $cm)) {
                $targetCommentId = $cm[1];
            }
            $draftPrefix = $this->normalizeSnippetPrefix((string) ($opportunity->ai_draft ?? ''));
            $since = $opportunity->acted_at ?? $opportunity->attempted_at ?? $opportunity->discovered_at ?? now()->subDays(7);

            $replies = [];
            $this->collectHnReplies($children, $targetCommentId, $draftPrefix, $since, $replies);

            $opportunity->update($updates);
            $opportunity->refresh();

            $newReplies = 0;
            if ($replies !== []) {
                usort($replies, static fn (array $a, array $b): int => $b['replied_at']->getTimestamp() <=> $a['replied_at']->getTimestamp());
                $latest = $replies[0];
                $totalFound = count($replies);

                if (
                    $totalFound > (int) $opportunity->comment_reply_count
                    || $opportunity->last_reply_at === null
                    || $latest['replied_at']->greaterThan($opportunity->last_reply_at)
                ) {
                    $newReplies = max(1, $totalFound - (int) $opportunity->comment_reply_count);
                    $this->applyDetectedReply(
                        $opportunity,
                        $latest['author'],
                        $latest['snippet'],
                        $latest['replied_at'],
                        max($totalFound, (int) $opportunity->comment_reply_count + $newReplies)
                    );
                }
            }

            $evaluator = $this->activityEvaluator ?? app(OpportunityActivityEvaluator::class);
            $eval = $evaluator->evaluateOpportunity($opportunity->fresh(), [], true);

            return ['new_replies' => $newReplies, 'dead_flagged' => $eval['flagged']];
        } catch (\Throwable) {
            $opportunity->update(['reply_checked_at' => now()]);

            return ['new_replies' => 0, 'dead_flagged' => false];
        }
    }

    protected function applyDetectedReply(
        Opportunity $opportunity,
        string $author,
        string $snippet,
        CarbonInterface $repliedAt,
        int $newCount
    ): void {
        $cleanSnippet = Str::limit(trim($snippet), 500, '');

        $opportunity->update([
            'comment_reply_count' => $newCount,
            'last_reply_at' => $repliedAt,
            'last_reply_author' => Str::limit(trim($author), 250, ''),
            'last_reply_snippet' => $cleanSnippet !== '' ? $cleanSnippet : null,
            'last_activity_at' => $repliedAt,
            'reply_checked_at' => now(),
            'status' => $opportunity->status === Opportunity::STATUS_DEAD ? Opportunity::STATUS_ACTED : $opportunity->status,
            'dead_flagged_at' => null,
            'dead_reason' => null,
        ]);

        if (Schema::hasTable((new OutreachActivity)->getTable())) {
            $bodyText = $cleanSnippet !== '' ? $cleanSnippet : 'New reply on tracked opportunity comment.';
            $contentHash = hash('sha256', implode('|', [
                'opp_reply',
                $opportunity->id,
                strtolower(trim($author)),
                $bodyText,
                $repliedAt->toIso8601String(),
            ]));

            OutreachActivity::withoutGlobalScopes()->create([
                'external_id' => (string) Str::uuid(),
                'team_id' => $opportunity->team_id,
                'lead_id' => $opportunity->lead_id,
                'platform' => $opportunity->platform,
                'activity_type' => 'comment_reply',
                'actor' => 'prospect',
                'direction' => 'inbound',
                'source' => 'opportunity_reply_tracker',
                'sender_name' => Str::limit(trim($author), 190, ''),
                'sender_handle' => Str::limit(trim($author), 190, ''),
                'thread_url' => $opportunity->comment_url ?: $opportunity->source_url,
                'body' => $bodyText,
                'content_hash' => $contentHash,
                'metadata' => [
                    'opportunity_id' => $opportunity->id,
                    'source_url' => $opportunity->source_url,
                    'comment_url' => $opportunity->comment_url,
                ],
                'occurred_at' => $repliedAt,
            ]);
        }

        if (strtolower((string) $opportunity->platform) === LinkedinCampaign::PLATFORM_REDDIT) {
            $handoff = $this->redditHandoff ?? app(RedditWarmHandoffService::class);
            $handoff->handleWarmReply($opportunity->fresh(), $author, $cleanSnippet, $repliedAt);
        }

        if (strtolower((string) $opportunity->platform) === 'hackernews') {
            app(HackerNewsOpportunityCampaignService::class)->handleDetectedReply($opportunity->fresh(), $repliedAt);
        }
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<int, array{author: string, snippet: string, replied_at: Carbon}>  $replies
     * @param  array{matched_permalink: ?string, comment_removed: bool}  $matchMeta
     */
    protected function collectRedditReplies(
        array $nodes,
        ?string $targetCommentId,
        string $draftPrefix,
        Carbon $since,
        array &$replies,
        ?string $operatorUsername = null,
        array &$matchMeta = ['matched_permalink' => null, 'comment_removed' => false]
    ): void {
        foreach ($nodes as $node) {
            if (! is_array($node) || ($node['kind'] ?? '') !== 't1') {
                continue;
            }

            $data = $node['data'] ?? null;
            if (! is_array($data)) {
                continue;
            }

            $commentId = (string) ($data['id'] ?? '');
            $commentAuthor = trim((string) ($data['author'] ?? ''));
            $body = trim((string) ($data['body'] ?? ''));
            $normBody = $this->normalizeSnippetPrefix($body);

            $isTarget = ($targetCommentId !== null && $commentId !== '' && strcasecmp($commentId, $targetCommentId) === 0)
                || ($operatorUsername !== null && $commentAuthor !== '' && strcasecmp($commentAuthor, $operatorUsername) === 0)
                || ($targetCommentId === null && $draftPrefix !== '' && $normBody !== '' && str_starts_with($normBody, $draftPrefix));

            if ($isTarget) {
                $matchMeta['matched'] = true;
                $permalink = trim((string) ($data['permalink'] ?? ''));
                if ($permalink !== '' && empty($matchMeta['matched_permalink'])) {
                    $matchMeta['matched_permalink'] = str_starts_with($permalink, 'http')
                        ? $permalink
                        : 'https://www.reddit.com'.(str_starts_with($permalink, '/') ? $permalink : '/'.$permalink);
                }
                if (strtolower($body) === '[removed]' || ! empty($data['removed_by_category'])) {
                    $matchMeta['comment_removed'] = true;
                }
            }

            $childNodes = is_array($data['replies'] ?? null)
                ? ($data['replies']['data']['children'] ?? [])
                : [];

            if ($isTarget && is_array($childNodes)) {
                foreach ($childNodes as $child) {
                    if (! is_array($child) || ($child['kind'] ?? '') !== 't1' || ! is_array($child['data'] ?? null)) {
                        continue;
                    }
                    $cData = $child['data'];
                    $author = (string) ($cData['author'] ?? 'redditor');
                    if (in_array(strtolower($author), ['[deleted]', '[removed]', 'automoderator'], true)) {
                        continue;
                    }
                    if ($operatorUsername !== null && strcasecmp($author, $operatorUsername) === 0) {
                        continue;
                    }
                    $createdUtc = isset($cData['created_utc']) && is_numeric($cData['created_utc'])
                        ? Carbon::createFromTimestampUTC((int) $cData['created_utc'])
                        : now();
                    if ($createdUtc->lessThan($since->copy()->subMinutes(5))) {
                        continue;
                    }
                    $replies[] = [
                        'author' => 'u/'.$author,
                        'snippet' => trim((string) ($cData['body'] ?? '')),
                        'replied_at' => $createdUtc,
                    ];
                }
            }

            if (is_array($childNodes) && $childNodes !== []) {
                $this->collectRedditReplies($childNodes, $targetCommentId, $draftPrefix, $since, $replies, $operatorUsername, $matchMeta);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<int, array{author: string, snippet: string, replied_at: Carbon}>  $replies
     */
    protected function collectHnReplies(
        array $nodes,
        ?string $targetCommentId,
        string $draftPrefix,
        Carbon $since,
        array &$replies
    ): void {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodeId = (string) ($node['id'] ?? '');
            $text = trim(strip_tags((string) ($node['text'] ?? '')));
            $normText = $this->normalizeSnippetPrefix($text);
            $children = is_array($node['children'] ?? null) ? $node['children'] : [];

            $isTarget = ($targetCommentId !== null && $nodeId !== '' && $nodeId === $targetCommentId)
                || ($targetCommentId === null && $draftPrefix !== '' && $normText !== '' && str_starts_with($normText, $draftPrefix));

            if ($isTarget) {
                foreach ($children as $child) {
                    if (! is_array($child)) {
                        continue;
                    }
                    $author = trim((string) ($child['author'] ?? ''));
                    $childText = trim(strip_tags((string) ($child['text'] ?? '')));
                    if ($author === '' || $childText === '') {
                        continue;
                    }
                    $createdAt = isset($child['created_at_i']) && is_numeric($child['created_at_i'])
                        ? Carbon::createFromTimestampUTC((int) $child['created_at_i'])
                        : now();
                    if ($createdAt->lessThan($since->copy()->subMinutes(5))) {
                        continue;
                    }
                    $replies[] = [
                        'author' => $author,
                        'snippet' => $childText,
                        'replied_at' => $createdAt,
                    ];
                }
            }

            if ($children !== []) {
                $this->collectHnReplies($children, $targetCommentId, $draftPrefix, $since, $replies);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $nodes
     */
    protected function findLatestRedditCommentTimestamp(array $nodes): ?Carbon
    {
        $latest = null;
        foreach ($nodes as $node) {
            if (! is_array($node) || ($node['kind'] ?? '') !== 't1' || ! is_array($node['data'] ?? null)) {
                continue;
            }
            $ts = $node['data']['created_utc'] ?? null;
            if (is_numeric($ts)) {
                $dt = Carbon::createFromTimestampUTC((int) $ts);
                if ($latest === null || $dt->greaterThan($latest)) {
                    $latest = $dt;
                }
            }
            $children = is_array($node['data']['replies'] ?? null)
                ? ($node['data']['replies']['data']['children'] ?? [])
                : [];
            if (is_array($children) && $children !== []) {
                $childLatest = $this->findLatestRedditCommentTimestamp($children);
                if ($childLatest !== null && ($latest === null || $childLatest->greaterThan($latest))) {
                    $latest = $childLatest;
                }
            }
        }

        return $latest;
    }

    /**
     * @param  array<int, mixed>  $nodes
     */
    protected function findLatestHnTimestamp(array $nodes): ?Carbon
    {
        $latest = null;
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (isset($node['created_at_i']) && is_numeric($node['created_at_i'])) {
                $dt = Carbon::createFromTimestampUTC((int) $node['created_at_i']);
                if ($latest === null || $dt->greaterThan($latest)) {
                    $latest = $dt;
                }
            }
            if (! empty($node['children']) && is_array($node['children'])) {
                $childLatest = $this->findLatestHnTimestamp($node['children']);
                if ($childLatest !== null && ($latest === null || $childLatest->greaterThan($latest))) {
                    $latest = $childLatest;
                }
            }
        }

        return $latest;
    }

    /**
     * @param  array<int, mixed>  $nodes
     */
    protected function countHnComments(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $count++;
            if (! empty($node['children']) && is_array($node['children'])) {
                $count += $this->countHnComments($node['children']);
            }
        }

        return $count;
    }

    protected function extractRedditCommentId(string $commentUrl): ?string
    {
        if ($commentUrl === '') {
            return null;
        }
        if (preg_match('#/comments/[a-z0-9]+/[^/]+/([a-z0-9_]+)#i', $commentUrl, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    protected function normalizeSnippetPrefix(string $text): string
    {
        $clean = strtolower((string) preg_replace('/[^a-z0-9]+/i', ' ', $text));
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        return mb_strlen($clean, 'UTF-8') >= 20 ? mb_substr($clean, 0, 36) : '';
    }

    protected function normalizeUrl(string $url): string
    {
        $trimmed = strtolower(trim($url));
        if ($trimmed === '') {
            return '';
        }
        $withoutQuery = preg_replace('/[?#].*$/', '', $trimmed) ?? $trimmed;

        return rtrim($withoutQuery, '/');
    }
}
