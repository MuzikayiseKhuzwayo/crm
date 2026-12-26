<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;

class RedditGuardrailService
{
    /**
     * Lint a Reddit comment draft for promotional URLs or bare domains that trigger AutoModerator bans.
     *
     * @return array{has_url: bool, matches: array<int, string>, warnings: array<int, string>}
     */
    public function lintDraft(string $draft): array
    {
        $matches = [];

        if (preg_match_all('#https?://[^\s\)\]]+#i', $draft, $m)) {
            foreach ($m[0] as $hit) {
                $matches[] = trim($hit);
            }
        }

        if (preg_match_all('/\bwww\.[a-z0-9\-]+(?:\.[a-z]{2,})+(?:\/[^\s\)\]]*)?/i', $draft, $m)) {
            foreach ($m[0] as $hit) {
                $matches[] = trim($hit);
            }
        }

        // Catch bare promotional domains (e.g. mytool.io, app.xyz, example.com/demo) without flagging decimals (v2.0).
        $tlds = 'com|io|ai|co|xyz|app|dev|net|org|so|gg|ly|me|tools|cloud|tech|agency|saas';
        if (preg_match_all('/(?<![a-z0-9@\/\.])\b([a-z0-9\-]{2,}\.(?:'.$tlds.')(?:\/[^\s\)\]]*)?)\b/i', $draft, $m)) {
            foreach ($m[1] as $hit) {
                $matches[] = trim($hit);
            }
        }

        $unique = array_values(array_unique($matches));
        $warnings = [];
        if ($unique !== []) {
            $warnings[] = 'Link detected ('.implode(', ', array_slice($unique, 0, 3)).'). Reddit AutoModerator flags promotional links — remove URLs and offer to share via DM if they ask.';
        }

        return [
            'has_url' => $unique !== [],
            'matches' => $unique,
            'warnings' => $warnings,
        ];
    }

    /**
     * Compute live daily campaign and per-subreddit comment pacing for a Reddit HITL campaign.
     *
     * @return array{
     *     campaign_used_today: int,
     *     campaign_daily_limit: int,
     *     campaign_remaining: int,
     *     campaign_cap_reached: bool,
     *     subreddit: ?string,
     *     subreddit_used_today: int,
     *     subreddit_daily_limit: int,
     *     subreddit_remaining: int,
     *     subreddit_cap_reached: bool
     * }
     */
    public function dailyPacingStatus(LinkedinCampaign $campaign, ?string $subreddit = null): array
    {
        $searchIds = OpportunitySearch::withoutGlobalScopes()
            ->where('linkedin_campaign_id', $campaign->id)
            ->pluck('id');

        $todayStart = now()->startOfDay();
        $baseCampaignLimit = (int) ($campaign->daily_comment_limit ?: LinkedinCampaign::DEFAULT_REDDIT_DAILY_COMMENT_LIMIT);
        $campaignLimit = $campaign->effectiveLimit($baseCampaignLimit);
        $subLimit = $campaign->effectivePerSubredditDailyLimit();

        $actedToday = Opportunity::withoutGlobalScopes()
            ->where('platform', LinkedinCampaign::PLATFORM_REDDIT)
            ->when($campaign->team_id !== null, fn ($q) => $q->where('team_id', $campaign->team_id))
            ->whereIn('status', [Opportunity::STATUS_ACTED, Opportunity::STATUS_PROMOTED])
            ->where('acted_at', '>=', $todayStart)
            ->when($searchIds->isNotEmpty(), fn ($q) => $q->whereIn('opportunity_search_id', $searchIds))
            ->get(['id', 'subreddit', 'source_url']);

        $campaignUsed = $searchIds->isNotEmpty() ? $actedToday->count() : 0;

        $normalizedSub = $subreddit !== null && trim($subreddit) !== ''
            ? strtolower((string) preg_replace('#^/?r/#i', '', trim($subreddit)))
            : null;

        $subUsed = 0;
        if ($normalizedSub !== null) {
            // Count per-subreddit usage across the entire team today so multiple campaigns don't spam the same sub.
            $teamSubActed = Opportunity::withoutGlobalScopes()
                ->where('platform', LinkedinCampaign::PLATFORM_REDDIT)
                ->when($campaign->team_id !== null, fn ($q) => $q->where('team_id', $campaign->team_id))
                ->whereIn('status', [Opportunity::STATUS_ACTED, Opportunity::STATUS_PROMOTED])
                ->where('acted_at', '>=', $todayStart)
                ->get(['id', 'subreddit', 'source_url']);

            foreach ($teamSubActed as $row) {
                $rowSub = strtolower((string) ($row->resolvedSubreddit() ?? ''));
                if ($rowSub === $normalizedSub) {
                    $subUsed++;
                }
            }
        }

        return [
            'campaign_used_today' => $campaignUsed,
            'campaign_daily_limit' => $campaignLimit,
            'campaign_remaining' => max(0, $campaignLimit - $campaignUsed),
            'campaign_cap_reached' => $campaignUsed >= $campaignLimit,
            'subreddit' => $normalizedSub,
            'subreddit_used_today' => $subUsed,
            'subreddit_daily_limit' => $subLimit,
            'subreddit_remaining' => max(0, $subLimit - $subUsed),
            'subreddit_cap_reached' => $normalizedSub !== null && $subUsed >= $subLimit,
        ];
    }

    public function normalizeRedditUsername(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = trim($raw);
        if ($clean === '' || strtolower($clean) === 'default') {
            return null;
        }

        if (preg_match('#reddit\.com/(?:u|user)/([a-zA-Z0-9_\-]+)#i', $clean, $m) === 1) {
            return $m[1];
        }

        $clean = preg_replace('#^/?(?:u|user)/#i', '', $clean) ?? $clean;
        $clean = ltrim($clean, '@/');
        $clean = trim((string) (explode('/', $clean)[0] ?? ''));

        if ($clean === '' || preg_match('/^[a-zA-Z0-9_\-]{3,32}$/', $clean) !== 1) {
            return null;
        }

        return $clean;
    }

    public function buildRedditChatUrl(string $handle): string
    {
        $username = $this->normalizeRedditUsername($handle);
        if ($username === null) {
            return 'https://chat.reddit.com/';
        }

        return 'https://www.reddit.com/message/compose/?to='.rawurlencode($username);
    }

    public function buildRedditProfileUrl(string $handle): ?string
    {
        $username = $this->normalizeRedditUsername($handle);

        return $username !== null ? 'https://www.reddit.com/user/'.$username : null;
    }
}
