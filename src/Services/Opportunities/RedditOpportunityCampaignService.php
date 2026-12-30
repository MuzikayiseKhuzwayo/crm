<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class RedditOpportunityCampaignService
{
    public const DEFAULT_CAMPAIGN_PRIORITY = 10;

    public function __construct(
        private ?OpportunityDiscoveryService $discoveryService = null,
    ) {}

    /**
     * Turn a Reddit Saved Opportunity Search into a HITL-only Reddit Copilot campaign
     * (or return the existing linked campaign).
     */
    public function createCampaignForSearch(
        OpportunitySearch $search,
        ?int $userId = null,
        ?string $accountKey = null,
        bool $activate = true
    ): LinkedinCampaign {
        if ($search->linkedin_campaign_id !== null) {
            $existing = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
                ->find($search->linkedin_campaign_id);
            if ($existing !== null) {
                return $existing;
            }
        }

        $ownerId = $userId ?? $search->user_created_id;
        $campaignName = mb_substr('Opportunity: '.trim($search->name ?: $search->query), 0, 190);

        $campaign = LinkedinCampaign::create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $search->team_id,
            'name' => $campaignName,
            'platform' => LinkedinCampaign::PLATFORM_REDDIT,
            'account_key' => trim((string) ($accountKey ?: 'default')) ?: 'default',
            'status' => $activate ? LinkedinCampaign::STATUS_ACTIVE : LinkedinCampaign::STATUS_DRAFT,
            'priority' => self::DEFAULT_CAMPAIGN_PRIORITY,
            'daily_comment_limit' => LinkedinCampaign::DEFAULT_REDDIT_DAILY_COMMENT_LIMIT,
            'per_subreddit_daily_limit' => LinkedinCampaign::DEFAULT_REDDIT_PER_SUBREDDIT_DAILY_LIMIT,
            'daily_dm_limit' => LinkedinCampaign::DEFAULT_REDDIT_DAILY_COMMENT_LIMIT,
            'daily_connect_limit' => 0,
            'weekly_connect_limit' => 0,
            'sequence_steps' => [
                [
                    'step' => 1,
                    'action' => 'comment',
                    'mode' => 'hitl_manual',
                    'delay_hours' => 0,
                    'wait_for_reply' => true,
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'mode' => 'hitl_warm_reply_handoff',
                    'delay_hours' => 0,
                    'body' => '',
                ],
            ],
            'user_owner_id' => $ownerId,
            'user_created_id' => $ownerId,
            'user_updated_id' => $ownerId,
        ]);

        $nextSchedule = $search->schedule === OpportunitySearch::SCHEDULE_MANUAL
            ? OpportunitySearch::SCHEDULE_DAILY
            : $search->schedule;

        $search->update([
            'linkedin_campaign_id' => $campaign->id,
            'schedule' => $nextSchedule,
        ]);

        return $campaign;
    }

    /**
     * Run peak-need SERP discovery for a Reddit OpportunitySearch and queue qualifying threads
     * into the HITL Copilot queue (never creating cold CRM Leads or worker recipients).
     *
     * @return array{
     *     discovered: int,
     *     enrolled: int,
     *     skipped_ineligible: int,
     *     skipped_no_profile: int,
     *     skipped_duplicate: int,
     *     opportunities: Collection<int, Opportunity>
     * }
     */
    public function runSearch(
        OpportunitySearch $search,
        ?WorkspaceProfile $profile = null,
        int $maxPerSource = 5
    ): array {
        $discovery = $this->discoveryService ?? app(OpportunityDiscoveryService::class);
        $profile ??= $this->resolveProfileForSearch($search);

        $discovery->withSearchOptions([
            'only_platform' => LinkedinCampaign::PLATFORM_REDDIT,
            'target_subreddits' => $search->resolvedTargetSubreddits(),
            'excluded_subreddits' => $search->resolvedExcludedSubreddits(),
            'max_post_age_days' => max(1, (int) ($search->max_post_age_days ?: OpportunitySearch::DEFAULT_REDDIT_MAX_POST_AGE_DAYS)),
            'max_comment_count' => $search->resolvedMaxCommentCount(),
            'offer_context' => $search->offer_context,
        ]);

        $found = $discovery->discoverForWorkspace($profile, $search->query, $maxPerSource);

        foreach ($found as $opp) {
            if ($opp->opportunity_search_id === null) {
                $opp->update(['opportunity_search_id' => $search->id]);
            }
        }

        $queueSummary = [
            'enrolled' => 0,
            'skipped_ineligible' => 0,
            'skipped_no_profile' => 0,
            'skipped_duplicate' => 0,
        ];

        if ($search->linkedin_campaign_id !== null && $found->isNotEmpty()) {
            $queueSummary = $this->queueHitlOpportunitiesForSearch($search, $found);
        }

        $search->update([
            'last_run_at' => now(),
            'last_discovered_count' => $found->count(),
            'last_enrolled_count' => $queueSummary['enrolled'],
        ]);

        return array_merge($queueSummary, [
            'discovered' => $found->count(),
            'opportunities' => $found,
        ]);
    }

    /**
     * Qualify peak-need Reddit threads for the HITL Copilot queue without creating cold CRM Leads
     * or automated worker recipients.
     *
     * @param  Collection<int, Opportunity>  $opportunities
     * @return array{
     *     enrolled: int,
     *     skipped_ineligible: int,
     *     skipped_no_profile: int,
     *     skipped_duplicate: int
     * }
     */
    public function queueHitlOpportunitiesForSearch(OpportunitySearch $search, Collection $opportunities): array
    {
        $summary = [
            'enrolled' => 0,
            'skipped_ineligible' => 0,
            'skipped_no_profile' => 0,
            'skipped_duplicate' => 0,
        ];

        $minIntent = max(0, min(100, (int) $search->min_intent_score));
        $maxAgeDays = max(0, (int) ($search->max_post_age_days ?: OpportunitySearch::DEFAULT_REDDIT_MAX_POST_AGE_DAYS));
        $recencyCutoff = $maxAgeDays > 0 ? now()->subDays($maxAgeDays) : null;
        $maxComments = $search->resolvedMaxCommentCount();
        $targetSubs = array_map('strtolower', $search->resolvedTargetSubreddits());
        $excludedSubs = array_map('strtolower', $search->resolvedExcludedSubreddits());

        foreach ($opportunities as $opp) {
            if (! $opp instanceof Opportunity) {
                continue;
            }

            if (strtolower(trim((string) $opp->platform)) !== LinkedinCampaign::PLATFORM_REDDIT) {
                $summary['skipped_ineligible']++;

                continue;
            }

            if (in_array($opp->status, [Opportunity::STATUS_DEAD, Opportunity::STATUS_DISMISSED], true)) {
                $summary['skipped_ineligible']++;

                continue;
            }

            if ((int) $opp->intent_score < $minIntent) {
                $summary['skipped_ineligible']++;

                continue;
            }

            $postedAt = $opp->effectivePostedAt();
            if ($recencyCutoff !== null && $postedAt !== null && $postedAt->lt($recencyCutoff)) {
                $summary['skipped_ineligible']++;

                continue;
            }

            if ($maxComments !== null && $opp->comment_count !== null && (int) $opp->comment_count > $maxComments) {
                $summary['skipped_ineligible']++;

                continue;
            }

            $subreddit = $opp->resolvedSubreddit();
            $lowerSub = $subreddit !== null ? strtolower($subreddit) : null;
            if ($lowerSub !== null && $excludedSubs !== [] && in_array($lowerSub, $excludedSubs, true)) {
                $summary['skipped_ineligible']++;

                continue;
            }
            if ($targetSubs !== [] && ($lowerSub === null || ! in_array($lowerSub, $targetSubs, true))) {
                $summary['skipped_ineligible']++;

                continue;
            }

            $updates = [];
            if ($opp->opportunity_search_id !== $search->id) {
                $updates['opportunity_search_id'] = $search->id;
            }
            if ($subreddit !== null && ($opp->subreddit === null || $opp->subreddit === '')) {
                $updates['subreddit'] = $subreddit;
            }
            if ($updates !== []) {
                $opp->update($updates);
            }

            $summary['enrolled']++;
        }

        return $summary;
    }

    protected function resolveProfileForSearch(OpportunitySearch $search): WorkspaceProfile
    {
        if ($search->team_id !== null) {
            $existing = WorkspaceProfile::withoutGlobalScopes()
                ->where('team_id', $search->team_id)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return WorkspaceProfile::forCurrentWorkspace();
    }
}
