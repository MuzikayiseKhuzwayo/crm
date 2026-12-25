<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;

class OpportunityReplyTrackerService
{
    public function __construct(
        private ?OpportunityActivityEvaluator $activityEvaluator = null,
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
        Carbon $repliedAt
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
     * @return array{new_replies: int, dead_flagged: bool}
     */
    protected function checkRedditReplies(Opportunity $opportunity): array
    {
        $url = (string) $opportunity->source_url;
        if (! preg_match('#^https?://(?:www\.|old\.)?reddit\.com/r/[^/]+/comments/[a-z0-9]+#i', $url)) {
            $opportunity->update(['reply_checked_at' => now()]);

            return ['new_replies' => 0, 'dead_flagged' => false];
        }

        $cleanUrl = preg_replace('/[?#].*$/', '', $url) ?? $url;
        $jsonUrl = rtrim($cleanUrl, '/').'.json?sort=new&limit=50';

        try {
            $res = Http::withHeaders([
                'User-Agent' => 'AlchemyCRM/1.0 (+https://techfusion-alchemy.xyz)',
                'Accept' => 'application/json',
            ])->timeout(6)->get($jsonUrl);

            if (! $res->successful()) {
                $opportunity->update(['reply_checked_at' => now()]);

                return ['new_replies' => 0, 'dead_flagged' => false];
            }

            $payload = $res->json();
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

            $targetCommentId = $this->extractRedditCommentId((string) ($opportunity->comment_url ?? ''));
            $draftPrefix = $this->normalizeSnippetPrefix((string) ($opportunity->ai_draft ?? ''));
            $since = $opportunity->acted_at ?? $opportunity->attempted_at ?? $opportunity->discovered_at ?? now()->subDays(7);

            $replies = [];
            $this->collectRedditReplies((array) $comments, $targetCommentId, $draftPrefix, $since, $replies);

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

            return ['new_replies' => $newReplies, 'dead_flagged' => $eval['flagged']];
        } catch (\Throwable) {
            $opportunity->update(['reply_checked_at' => now()]);

            return ['new_replies' => 0, 'dead_flagged' => false];
        }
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
        Carbon $repliedAt,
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
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<int, array{author: string, snippet: string, replied_at: Carbon}>  $replies
     */
    protected function collectRedditReplies(
        array $nodes,
        ?string $targetCommentId,
        string $draftPrefix,
        Carbon $since,
        array &$replies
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
            $body = trim((string) ($data['body'] ?? ''));
            $normBody = $this->normalizeSnippetPrefix($body);

            $isTarget = ($targetCommentId !== null && $commentId !== '' && strcasecmp($commentId, $targetCommentId) === 0)
                || ($targetCommentId === null && $draftPrefix !== '' && $normBody !== '' && str_starts_with($normBody, $draftPrefix));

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
                $this->collectRedditReplies($childNodes, $targetCommentId, $draftPrefix, $since, $replies);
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
        if (preg_match('#/comments/[a-z0-9]+/[^/]+/([a-z0-9]+)#i', $commentUrl, $m) === 1) {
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
