<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;
use VentureDrake\LaravelCrm\Services\Opportunities\RedditGuardrailService;
use VentureDrake\LaravelCrm\Services\Opportunities\RedditOpportunityCampaignService;

it('creates a HITL-only Reddit campaign from an OpportunitySearch and excludes it from automated worker task leasing (AC-01)', function () {
    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'SaaS Cold Email Pain',
        'query' => 'cold email deliverability',
        'platform' => LinkedinCampaign::PLATFORM_REDDIT,
        'target_subreddits' => ['r/SaaS', 'sales', 'https://www.reddit.com/r/entrepreneur/'],
        'excluded_subreddits' => ['forhire', 'r/jobs'],
        'min_intent_score' => 75,
        'max_post_age_days' => 3,
        'max_comment_count' => 40,
        'schedule' => OpportunitySearch::SCHEDULE_MANUAL,
    ]);

    expect($search->isReddit())->toBeTrue();
    expect($search->resolvedTargetSubreddits())->toBe(['SaaS', 'sales', 'entrepreneur']);
    expect($search->resolvedExcludedSubreddits())->toBe(['forhire', 'jobs']);

    $service = app(RedditOpportunityCampaignService::class);
    $campaign = $service->createCampaignForSearch($search, userId: 1, accountKey: 'u/alchemy_founder');

    expect($campaign->platform)->toBe(LinkedinCampaign::PLATFORM_REDDIT);
    expect($campaign->isHitlOnlyPlatform())->toBeTrue();
    expect($campaign->daily_comment_limit)->toBe(5);
    expect($campaign->per_subreddit_daily_limit)->toBe(2);
    expect($campaign->daily_connect_limit)->toBe(0);
    expect($campaign->account_key)->toBe('u/alchemy_founder');

    // Even if a stray recipient existed on a Reddit campaign, claimNextTask MUST never lease it.
    $lead = Lead::withoutGlobalScopes()->create([
        'external_id' => 'lead-reddit-worker-test',
        'team_id' => 1,
        'title' => 'Stray Reddit Lead',
    ]);
    LinkedinCampaignRecipient::withoutGlobalScopes()->create([
        'external_id' => 'rec-reddit-worker-test',
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_REDDIT,
        'profile_url' => 'https://www.reddit.com/user/test_redditor',
        'normalized_handle' => 'test_redditor',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'next_action_at' => now()->subMinute(),
    ]);

    $outreach = app(LinkedinOutreachService::class);
    expect($outreach->claimNextTask(1, 'worker-1', 300, null, null, ['reddit']))->toBeNull();
    expect($outreach->claimNextTask(1, 'worker-1', 300, null, null, null))->toBeNull();
});

it('builds subreddit-scoped SERP dorks and filters peak-need Reddit threads without creating cold Leads (AC-02)', function () {
    $discovery = app(OpportunityDiscoveryService::class);
    $dork = $discovery->buildSerpDork('reddit', 'cold email', '2026-12-22', [
        'target_subreddits' => ['r/SaaS', 'sales'],
    ]);

    expect($dork)->toContain('(site:reddit.com/r/SaaS OR site:reddit.com/r/sales)');
    expect($dork)->toContain('cold email');
    expect($dork)->toContain('after:2026-12-22');

    config(['laravel-crm.opportunities.serper_api_key' => 'test-serper-key']);

    Http::fake([
        'https://google.serper.dev/search' => Http::response([
            'organic' => [
                [
                    'link' => 'https://www.reddit.com/r/SaaS/comments/abc111/need_deliverability_help/',
                    'title' => 'Best cold email deliverability setup for a small SaaS?',
                    'snippet' => 'Looking for recommendations on warming up new domains.',
                ],
                [
                    'link' => 'https://www.reddit.com/r/jobs/comments/abc222/hiring_sdr/',
                    'title' => 'Excluded subreddit post',
                    'snippet' => 'Should be dropped by excluded_subreddits.',
                ],
                [
                    'link' => 'https://www.reddit.com/r/SaaS/comments/abc333/mega_thread/',
                    'title' => 'Too many comments mega-thread',
                    'snippet' => 'Has 120 comments so OP is no longer reading.',
                ],
                [
                    'link' => 'https://www.reddit.com/r/SaaS/comments/abc444/locked_post/',
                    'title' => 'Locked thread',
                    'snippet' => 'Locked by mods.',
                ],
            ],
        ], 200),
        'https://www.reddit.com/r/SaaS/comments/abc111/need_deliverability_help.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => now()->subHours(8)->getTimestamp(),
                'num_comments' => 12,
                'score' => 18,
                'author' => 'saas_builder',
                'locked' => false,
                'archived' => false,
                'selftext' => 'Looking for recommendations on warming up new domains.',
            ]]]]],
        ], 200),
        'https://www.reddit.com/r/SaaS/comments/abc333/mega_thread.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => now()->subHours(6)->getTimestamp(),
                'num_comments' => 120,
                'score' => 95,
                'author' => 'mega_op',
                'locked' => false,
                'archived' => false,
                'selftext' => 'Huge thread.',
            ]]]]],
        ], 200),
        'https://www.reddit.com/r/SaaS/comments/abc444/locked_post.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => now()->subHours(5)->getTimestamp(),
                'num_comments' => 4,
                'score' => 2,
                'author' => 'locked_op',
                'locked' => true,
                'archived' => false,
                'selftext' => 'Locked.',
            ]]]]],
        ], 200),
    ]);

    $profile = WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => 'wp-reddit-peak-1',
        'team_id' => 1,
        'company_name' => 'Alchemy',
        'offer_summary' => 'Outbound deliverability and reputation engine',
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'Peak Need SaaS Deliverability',
        'query' => 'cold email deliverability',
        'platform' => LinkedinCampaign::PLATFORM_REDDIT,
        'target_subreddits' => ['SaaS', 'sales'],
        'excluded_subreddits' => ['jobs'],
        'min_intent_score' => 1,
        'max_post_age_days' => 3,
        'max_comment_count' => 50,
    ]);

    $enrollment = app(RedditOpportunityCampaignService::class);
    $enrollment->createCampaignForSearch($search);

    $result = $enrollment->runSearch($search, $profile, 5);

    expect($result['discovered'])->toBe(1);
    expect($result['enrolled'])->toBe(1);
    expect(Lead::withoutGlobalScopes()->count())->toBe(0);
    expect(LinkedinCampaignRecipient::withoutGlobalScopes()->count())->toBe(0);

    $opp = $result['opportunities']->first();
    expect($opp)->not->toBeNull();
    expect($opp->subreddit)->toBe('SaaS');
    expect($opp->opportunity_search_id)->toBe($search->id);
    expect($opp->author_handle)->toBe('u/saas_builder');
});

it('lints promotional URLs in Reddit drafts and tracks daily campaign and per-subreddit pacing caps (AC-03)', function () {
    $guardrail = app(RedditGuardrailService::class);

    $clean = $guardrail->lintDraft('Check SPF/DKIM alignment and cap new inboxes at 15/day for v2.0 warmup.');
    expect($clean['has_url'])->toBeFalse();
    expect($clean['warnings'])->toBeEmpty();

    $withUrl = $guardrail->lintDraft('Try https://techfusion-alchemy.xyz or check mytool.io for this.');
    expect($withUrl['has_url'])->toBeTrue();
    expect($withUrl['matches'])->toContain('https://techfusion-alchemy.xyz');
    expect($withUrl['matches'])->toContain('mytool.io');
    expect($withUrl['warnings'])->not->toBeEmpty();

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'Subreddit Pacing Test',
        'query' => 'cold email',
        'platform' => LinkedinCampaign::PLATFORM_REDDIT,
    ]);
    $campaign = app(RedditOpportunityCampaignService::class)->createCampaignForSearch($search);

    for ($i = 1; $i <= 2; $i++) {
        Opportunity::withoutGlobalScopes()->create([
            'external_id' => "opp-sub-cap-{$i}",
            'team_id' => 1,
            'opportunity_search_id' => $search->id,
            'platform' => 'reddit',
            'subreddit' => 'SaaS',
            'source_url' => "https://www.reddit.com/r/SaaS/comments/cap{$i}/test/",
            'source_hash' => Opportunity::hashFor("https://www.reddit.com/r/SaaS/comments/cap{$i}/test/", 1),
            'snippet' => 'Test thread',
            'status' => Opportunity::STATUS_ACTED,
            'acted_at' => now()->subMinutes(10 * $i),
            'discovered_at' => now()->subHour(),
        ]);
    }

    $saasStatus = $guardrail->dailyPacingStatus($campaign, 'r/SaaS');
    expect($saasStatus['campaign_used_today'])->toBe(2);
    expect($saasStatus['campaign_daily_limit'])->toBe(5);
    expect($saasStatus['campaign_cap_reached'])->toBeFalse();
    expect($saasStatus['subreddit_used_today'])->toBe(2);
    expect($saasStatus['subreddit_daily_limit'])->toBe(2);
    expect($saasStatus['subreddit_cap_reached'])->toBeTrue();

    $salesStatus = $guardrail->dailyPacingStatus($campaign, 'sales');
    expect($salesStatus['subreddit_used_today'])->toBe(0);
    expect($salesStatus['subreddit_cap_reached'])->toBeFalse();
});

it('matches edited operator comments via u/{handle}, auto-backfills comment_url, promotes warm replier to Lead, drafts dual handoffs, and fires Telegram alert (AC-04, AC-06)', function () {
    config([
        'laravel-crm.agent.telegram_bot_token' => 'test-bot-token',
        'laravel-crm.agent.telegram_admin_chat_id' => '999888777',
        'laravel-crm.opportunities.reddit_client_id' => '',
        'laravel-crm.opportunities.reddit_client_secret' => '',
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'Warm Reply Test',
        'query' => 'deliverability',
        'platform' => LinkedinCampaign::PLATFORM_REDDIT,
    ]);
    $campaign = app(RedditOpportunityCampaignService::class)->createCampaignForSearch($search, 1, 'u/alchemy_founder');

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-reddit-author-match',
        'team_id' => 1,
        'opportunity_search_id' => $search->id,
        'platform' => 'reddit',
        'subreddit' => 'SaaS',
        'source_url' => 'https://www.reddit.com/r/SaaS/comments/thread99/deliverability_drop/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/SaaS/comments/thread99/deliverability_drop/', 1),
        'title' => 'Our cold email open rate tanked overnight',
        'snippet' => 'Need advice on DNS and warmup.',
        'ai_draft' => 'Original AI draft that the operator completely rewrote before posting.',
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subHour(),
        'discovered_at' => now()->subHours(2),
    ]);

    Http::fake([
        'https://www.reddit.com/r/SaaS/comments/thread99/deliverability_drop.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'num_comments' => 5,
                'score' => 11,
                'created_utc' => now()->subHours(3)->getTimestamp(),
                'locked' => false,
                'archived' => false,
                'selftext' => 'Need advice on DNS and warmup.',
            ]]]]],
            ['data' => ['children' => [[
                'kind' => 't1',
                'data' => [
                    'id' => 'c_operator_1',
                    'author' => 'alchemy_founder',
                    'permalink' => '/r/SaaS/comments/thread99/deliverability_drop/c_operator_1/',
                    'body' => 'Completely rewritten human comment about SPF and DMARC alignment.',
                    'created_utc' => now()->subMinutes(50)->getTimestamp(),
                    'replies' => [
                        'data' => [
                            'children' => [[
                                'kind' => 't1',
                                'data' => [
                                    'id' => 'c_reply_1',
                                    'author' => 'curious_founder',
                                    'body' => 'Super helpful! Do you have a checklist for DMARC alignment?',
                                    'created_utc' => now()->subMinutes(10)->getTimestamp(),
                                ],
                            ]],
                        ],
                    ],
                ],
            ]]]],
        ], 200),
        'https://api.telegram.org/bottest-bot-token/sendMessage' => Http::response(['ok' => true], 200),
    ]);

    $tracker = app(\VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService::class);
    $res = $tracker->checkOpportunityReplies($opp);

    expect($res['new_replies'])->toBe(1);

    $opp->refresh();
    $campaign->refresh();

    expect($opp->comment_url)->toBe('https://www.reddit.com/r/SaaS/comments/thread99/deliverability_drop/c_operator_1/');
    expect($opp->last_reply_author)->toBe('u/curious_founder');
    expect($opp->status)->toBe(Opportunity::STATUS_PROMOTED);
    expect($opp->lead_id)->not->toBeNull();
    expect($opp->reply_followup_draft)->not->toBeEmpty();
    expect($opp->dm_draft)->not->toBeEmpty();
    expect($campaign->replied_count)->toBe(1);

    $lead = Lead::withoutGlobalScopes()->find($opp->lead_id);
    expect($lead)->not->toBeNull();
    expect($lead->title)->toContain('u/curious_founder');
    expect($lead->description)->toContain('https://www.reddit.com/user/curious_founder');

    Http::assertSent(fn ($req) => str_contains($req->url(), 'api.telegram.org/bottest-bot-token/sendMessage'));

    // Mark 1:1 DM sent and verify outbound OutreachActivity + campaign counter.
    $activity = app(\VentureDrake\LaravelCrm\Services\Opportunities\RedditWarmHandoffService::class)->markDmSent($opp);
    expect($activity)->not->toBeNull();
    expect($activity->activity_type)->toBe('dm_sent');
    expect($activity->direction)->toBe('outbound');
    expect($opp->fresh()->dm_sent_at)->not->toBeNull();
    expect($campaign->fresh()->dms_sent_count)->toBe(1);
});

it('detects silent [removed] comments, uses oauth.reddit.com when configured, and records 429 backoff telemetry (AC-05)', function () {
    \Illuminate\Support\Facades\Cache::flush();

    config([
        'laravel-crm.opportunities.reddit_client_id' => 'reddit-app-id',
        'laravel-crm.opportunities.reddit_client_secret' => 'reddit-app-secret',
    ]);

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-reddit-removed-oauth',
        'team_id' => 1,
        'platform' => 'reddit',
        'subreddit' => 'SaaS',
        'source_url' => 'https://www.reddit.com/r/SaaS/comments/rem123/test/',
        'comment_url' => 'https://www.reddit.com/r/SaaS/comments/rem123/test/c_mod_del/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/SaaS/comments/rem123/test/', 1),
        'snippet' => 'Test thread',
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subHour(),
        'discovered_at' => now()->subHours(2),
    ]);

    Http::fake([
        'https://www.reddit.com/api/v1/access_token' => Http::response([
            'access_token' => 'oauth-bearer-123',
            'expires_in' => 3600,
        ], 200),
        'https://oauth.reddit.com/r/SaaS/comments/rem123/test.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'num_comments' => 60,
                'score' => 10,
                'created_utc' => now()->subHours(2)->getTimestamp(),
                'locked' => false,
                'archived' => false,
                'selftext' => 'Test thread',
            ]]]]],
            ['data' => ['children' => []]],
        ], 200),
        'https://oauth.reddit.com/r/SaaS/comments/rem123/test/c_mod_del.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'num_comments' => 2,
                'score' => 1,
                'created_utc' => now()->subHours(2)->getTimestamp(),
                'locked' => false,
                'archived' => false,
                'selftext' => 'Test thread',
            ]]]]],
            ['data' => ['children' => [[
                'kind' => 't1',
                'data' => [
                    'id' => 'c_mod_del',
                    'author' => 'alchemy_founder',
                    'body' => '[removed]',
                    'created_utc' => now()->subMinutes(40)->getTimestamp(),
                ],
            ]]]],
        ], 200),
    ]);

    $tracker = app(\VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService::class);
    $res = $tracker->checkOpportunityReplies($opp);

    expect($res['comment_removed'])->toBeTrue();
    expect($opp->fresh()->comment_removed_at)->not->toBeNull();
    expect($opp->fresh()->comment_removed_reason)->toBe('comment_removed_by_mod');

    Http::assertSent(fn ($req) => str_contains($req->url(), 'https://oauth.reddit.com/r/SaaS/comments/rem123/test/c_mod_del.json'));

    // Now test 429 rate-limit backoff telemetry (never silently swallowed).
    $opp2 = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-reddit-429',
        'team_id' => 2,
        'platform' => 'reddit',
        'subreddit' => 'sales',
        'source_url' => 'https://www.reddit.com/r/sales/comments/rl429/test/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/sales/comments/rl429/test/', 2),
        'snippet' => 'Rate limited test',
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subHour(),
        'discovered_at' => now()->subHours(2),
    ]);

    config([
        'laravel-crm.opportunities.reddit_client_id' => '',
        'laravel-crm.opportunities.reddit_client_secret' => '',
    ]);

    Http::fake([
        'https://www.reddit.com/r/sales/comments/rl429/test.json*' => Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '300']),
    ]);

    $rateRes = $tracker->checkOpportunityReplies($opp2);
    expect($rateRes['rate_limited'])->toBeTrue();

    $telemetry = \VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService::redditPollTelemetry(2);
    expect($telemetry)->not->toBeNull();
    expect($telemetry['status'])->toBe(429);
    expect($telemetry['retry_after_seconds'])->toBe(300);
});

it('renders the Reddit HITL Copilot Queue and Warm Handoff cockpit in LinkedinCampaignShow and saves Reddit searches in OpportunitiesIndex (AC-07)', function () {
    $user = \App\User::create([
        'name' => 'Reddit Operator',
        'email' => 'reddit-op@example.com',
        'password' => bcrypt('password'),
    ]);
    $this->actingAs($user);
    \Illuminate\Support\Facades\Gate::before(fn () => true);

    \Livewire\Livewire::test(\VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex::class)
        ->set('newSearchPlatform', LinkedinCampaign::PLATFORM_REDDIT)
        ->set('newSearchName', 'Reddit Deliverability Buyers')
        ->set('newSearchQuery', 'cold email deliverability')
        ->set('newSearchTargetSubreddits', 'r/SaaS, sales')
        ->set('newSearchExcludedSubreddits', 'jobs')
        ->set('newSearchMaxAgeDays', 3)
        ->set('newSearchMaxCommentCount', 45)
        ->call('saveOpportunitySearch')
        ->assertHasNoErrors();

    $search = OpportunitySearch::withoutGlobalScopes()->where('name', 'Reddit Deliverability Buyers')->first();
    expect($search)->not->toBeNull();
    expect($search->platform)->toBe(LinkedinCampaign::PLATFORM_REDDIT);
    expect($search->resolvedTargetSubreddits())->toBe(['SaaS', 'sales']);
    expect($search->resolvedExcludedSubreddits())->toBe(['jobs']);
    expect($search->max_comment_count)->toBe(45);

    \Livewire\Livewire::test(\VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex::class)
        ->call('turnSearchIntoCampaign', $search->id)
        ->assertHasNoErrors();

    $search->refresh();
    $campaign = LinkedinCampaign::withoutGlobalScopes()->find($search->linkedin_campaign_id);
    expect($campaign)->not->toBeNull();
    expect($campaign->isHitlOnlyPlatform())->toBeTrue();

    $queuedOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-ui-queued-1',
        'team_id' => $campaign->team_id,
        'opportunity_search_id' => $search->id,
        'platform' => 'reddit',
        'subreddit' => 'SaaS',
        'source_url' => 'https://www.reddit.com/r/SaaS/comments/ui111/need_warmup/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/SaaS/comments/ui111/need_warmup/', $campaign->team_id),
        'title' => 'Need warmup advice for new domain',
        'snippet' => 'What daily cap should I use on week 1?',
        'ai_draft' => 'Start at 10-15/day and verify SPF/DKIM/DMARC before scaling.',
        'intent_score' => 89,
        'comment_count' => 8,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(4),
        'discovered_at' => now()->subHours(2),
    ]);

    $warmOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-ui-warm-1',
        'team_id' => $campaign->team_id,
        'opportunity_search_id' => $search->id,
        'platform' => 'reddit',
        'subreddit' => 'SaaS',
        'source_url' => 'https://www.reddit.com/r/SaaS/comments/ui222/dmarc_help/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/SaaS/comments/ui222/dmarc_help/', $campaign->team_id),
        'title' => 'DMARC quarantine help',
        'snippet' => 'Emails landing in spam.',
        'status' => Opportunity::STATUS_PROMOTED,
        'comment_reply_count' => 1,
        'last_reply_author' => 'u/warm_buyer',
        'last_reply_snippet' => 'Can you send me that checklist?',
        'last_reply_at' => now()->subMinutes(15),
        'reply_followup_draft' => 'Happy to share the checklist via DM if helpful.',
        'dm_draft' => 'Hey u/warm_buyer, saw your reply on r/SaaS — sending the checklist now.',
        'discovered_at' => now()->subHours(3),
    ]);

    \Livewire\Livewire::test(\VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\LinkedinCampaignShow::class, ['campaign' => $campaign])
        ->assertSet('activeTab', 'copilot')
        ->assertSee('Human-in-the-Loop Reddit Comment Queue')
        ->assertSee('Need warmup advice for new domain')
        ->call('markRedditCommented', $queuedOpp->id)
        ->set('activeTab', 'handoffs')
        ->assertSee('u/warm_buyer')
        ->assertSee('Can you send me that checklist?')
        ->call('markRedditDmSent', $warmOpp->id)
        ->assertHasNoErrors();

    expect($queuedOpp->fresh()->status)->toBe(Opportunity::STATUS_ACTED);
    expect($warmOpp->fresh()->dm_sent_at)->not->toBeNull();
});
