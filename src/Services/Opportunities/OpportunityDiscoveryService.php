<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Treg\TregClient;

class OpportunityDiscoveryService
{
    public function __construct(
        private ?TregClient $treg = null,
        private ?AiProviderInterface $ai = null,
    ) {}

    /**
     * Discover real high-intent opportunities for a workspace using Treg (LinkedIn) + Reddit,
     * then score and draft personalized responses with Cloudflare Workers AI.
     *
     * @return Collection<int, Opportunity>
     */
    public function discoverForWorkspace(WorkspaceProfile $profile, ?string $customQuery = null, int $maxPerSource = 5): Collection
    {
        $treg = $this->treg ?? app(TregClient::class);
        $ai = $this->ai ?? app(AiProviderInterface::class);

        $icp = is_array($profile->icp_structured_json) ? $profile->icp_structured_json : [];
        $keywords = array_values(array_filter(array_map('strval', (array) ($icp['search_keywords'] ?? []))));
        $query = trim((string) ($customQuery ?: ($keywords[0] ?? $profile->company_name ?? 'B2B outbound sales')));

        $rawCandidates = [];

        // 1. Live LinkedIn Post Search via Treg ($0.002/call, spend-capped)
        if ($treg->isConfigured()) {
            try {
                $res = $treg->call('anyapi.linkedin.search.posts', 'POST', [
                    'query' => $query,
                    'datePosted' => 'last-week',
                ], $profile->team_id);

                $posts = $res['data']['output']['data']['posts']
                    ?? $res['data']['data']['posts']
                    ?? $res['data']['posts']
                    ?? [];

                foreach (array_slice((array) $posts, 0, $maxPerSource) as $post) {
                    if (! is_array($post) || empty($post['url']) || empty($post['text'])) {
                        continue;
                    }
                    $rawCandidates[] = [
                        'platform' => 'linkedin',
                        'source_provider' => 'treg',
                        'treg_call_id' => $res['call_id'],
                        'cost_micro_usd' => $res['cost_micro'],
                        'source_url' => (string) $post['url'],
                        'author_name' => (string) ($post['authorName'] ?? 'LinkedIn Member'),
                        'author_handle' => $this->extractHandleFromUrl((string) ($post['authorUrl'] ?? '')),
                        'author_url' => (string) ($post['authorUrl'] ?? ''),
                        'title' => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $post['text']) ?? ''), 0, 110),
                        'snippet' => mb_substr(trim((string) $post['text']), 0, 800),
                        'matched_keyword' => $query,
                    ];
                }
            } catch (\Throwable) {
                // Fall through cleanly to secondary sources.
            }
        }

        // 2. Live Reddit Public Search (free JSON endpoint)
        try {
            $redditRes = Http::withHeaders([
                'User-Agent' => 'AlchemyOpportunityRadar/1.0 (https://techfusion-alchemy.xyz)',
            ])->timeout(10)->get('https://www.reddit.com/search.json', [
                'q' => $query,
                'sort' => 'new',
                't' => 'week',
                'limit' => $maxPerSource,
            ]);

            if ($redditRes->successful()) {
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

                    $rawCandidates[] = [
                        'platform' => 'reddit',
                        'source_provider' => 'reddit',
                        'treg_call_id' => null,
                        'cost_micro_usd' => 0,
                        'source_url' => 'https://www.reddit.com'.$d['permalink'],
                        'author_name' => 'u/'.($d['author'] ?? 'redditor'),
                        'author_handle' => 'u/'.($d['author'] ?? 'redditor'),
                        'author_url' => ! empty($d['author']) ? 'https://www.reddit.com/user/'.$d['author'] : null,
                        'title' => mb_substr($title, 0, 200),
                        'snippet' => mb_substr($snippet, 0, 800),
                        'matched_keyword' => $query,
                    ];
                }
            }
        } catch (\Throwable) {
            // Non-fatal if Reddit rate-limits.
        }

        $created = collect();

        foreach ($rawCandidates as $item) {
            $hash = Opportunity::hashFor($item['source_url'], $profile->team_id);

            $existing = Opportunity::withoutGlobalScopes()
                ->where('team_id', $profile->team_id)
                ->where('source_hash', $hash)
                ->first();

            if ($existing) {
                $created->push($existing);
                continue;
            }

            $scored = $this->scoreAndDraft($profile, $item, $ai);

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
                'intent_score' => $scored['intent_score'],
                'intent_reason' => $scored['intent_reason'],
                'ai_draft' => $scored['ai_draft'],
                'status' => Opportunity::STATUS_NEW,
                'discovered_at' => now(),
            ]);

            $created->push($opp);
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{type: string, intent_score: int, intent_reason: string, ai_draft: string}
     */
    protected function scoreAndDraft(WorkspaceProfile $profile, array $item, AiProviderInterface $ai): array
    {
        $snippetLower = strtolower((string) $item['snippet']);
        $isQuestion = str_contains($snippetLower, '?') || str_contains($snippetLower, 'recommend') || str_contains($snippetLower, 'looking for') || str_contains($snippetLower, 'struggling');

        $fallback = [
            'type' => $isQuestion ? Opportunity::TYPE_HIGH_INTENT_DM : Opportunity::TYPE_COMMENT_POST,
            'intent_score' => $isQuestion ? 84 : 72,
            'intent_reason' => $isQuestion
                ? 'Active question / problem statement aligned with keyword "'.$item['matched_keyword'].'".'
                : 'Relevant public discussion matching ICP keyword "'.$item['matched_keyword'].'".',
            'ai_draft' => $isQuestion
                ? "Saw your post about {$item['matched_keyword']} — we ran into the exact same bottleneck. Happy to share the playbook we use if helpful."
                : "Great point on {$item['matched_keyword']}. Protecting channel health early before scaling volume makes a massive difference.",
        ];

        if (! $ai->isConfigured()) {
            return $fallback;
        }

        try {
            $reply = $ai->chat([
                [
                    'role' => 'system',
                    'content' => 'Return ONLY valid JSON with keys: "type" ("comment_post" or "high_intent_dm"), "intent_score" (integer 1-100), "intent_reason" (1 short sentence), and "ai_draft" (a natural, non-salesy 2-sentence comment or DM). No markdown fences.',
                ],
                [
                    'role' => 'user',
                    'content' => "Our Business: {$profile->company_name} — {$profile->business_summary}\nPlatform: {$item['platform']}\nAuthor: {$item['author_name']}\nPost:\n".mb_substr((string) $item['snippet'], 0, 600),
                ],
            ], ['max_tokens' => 280, 'temperature' => 0.3]);

            $clean = trim(preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $reply['content']) ?? $reply['content']);
            $decoded = json_decode($clean, true);

            if (is_array($decoded) && ! empty($decoded['ai_draft'])) {
                $type = in_array($decoded['type'] ?? '', [Opportunity::TYPE_COMMENT_POST, Opportunity::TYPE_HIGH_INTENT_DM], true)
                    ? (string) $decoded['type']
                    : $fallback['type'];

                return [
                    'type' => $type,
                    'intent_score' => max(1, min(100, (int) ($decoded['intent_score'] ?? $fallback['intent_score']))),
                    'intent_reason' => trim((string) ($decoded['intent_reason'] ?? $fallback['intent_reason'])),
                    'ai_draft' => trim((string) $decoded['ai_draft']),
                ];
            }
        } catch (\Throwable) {
            // Fall back cleanly.
        }

        return $fallback;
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
