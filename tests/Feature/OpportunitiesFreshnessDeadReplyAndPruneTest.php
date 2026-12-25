<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Console\DiscoverOpportunitiesCommand;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityActivityEvaluator;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService;

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
});

it('records autoscan telemetry for active and skipped workspaces even on zero-insert runs', function () {
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.treg.token', '');

    WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 11,
        'company_name' => 'Active Co',
        'icp_structured_json' => ['search_keywords' => ['crm automation']],
    ]);

    WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 12,
        'company_name' => null,
        'icp_structured_json' => null,
    ]);

    Http::fake(['*' => Http::response(['hits' => []], 200)]);

    $this->artisan('laravelcrm:discover-opportunities')->assertExitCode(0);

    $activeSetting = Setting::withoutGlobalScopes()
        ->where('name', DiscoverOpportunitiesCommand::teamSettingKey(11))
        ->value('value');
    $skippedSetting = Setting::withoutGlobalScopes()
        ->where('name', DiscoverOpportunitiesCommand::teamSettingKey(12))
        ->value('value');
    $heartbeat = Setting::withoutGlobalScopes()
        ->where('name', 'opportunities_scheduler_heartbeat')
        ->value('value');

    expect($activeSetting)->not->toBeNull();
    $activeData = json_decode((string) $activeSetting, true);
    expect($activeData['status'])->toBe('empty')
        ->and($activeData['ran_at'])->not->toBeEmpty();

    expect($skippedSetting)->not->toBeNull();
    $skippedData = json_decode((string) $skippedSetting, true);
    expect($skippedData['status'])->toBe('skipped_no_keywords');

    expect($heartbeat)->not->toBeNull();
});

it('enforces 7-day freshness with Serper qdr:w, Reddit JSON verification, and rejects undated SERP hits', function () {
    config()->set('laravel-crm.opportunities.serper_api_key', 'test-serper-key');
    config()->set('laravel-crm.opportunities.max_post_age_days', 7);
    config()->set('laravel-crm.opportunities.reject_undated_serp', true);
    config()->set('laravel-crm.treg.token', '');

    $profile = WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'company_name' => 'Alchemy',
        'business_summary' => 'Automated outreach CRM',
        'icp_structured_json' => [
            'search_keywords' => ['cold email'],
            'platform_weights' => [
                'reddit' => 50,
                'linkedin' => 50,
                'facebook' => 0,
                'x' => 0,
                'hackernews' => 0,
                'instagram' => 0,
            ],
        ],
    ]);

    $freshTs = now()->subDays(2)->timestamp;
    $staleTs = now()->subDays(12)->timestamp;

    Http::fake([
        'https://google.serper.dev/search' => function ($request) {
            expect($request['tbs'])->toBe('qdr:w');
            $q = (string) ($request['q'] ?? '');
            if (str_contains($q, 'site:reddit.com')) {
                return Http::response([
                    'organic' => [
                        [
                            'link' => 'https://www.reddit.com/r/sales/comments/fresh1/looking_for_cold_email_tool/',
                            'title' => 'Looking for cold email tool recommendations?',
                            'snippet' => 'Anyone recommend a good cold email tool?',
                        ],
                        [
                            'link' => 'https://www.reddit.com/r/sales/comments/stale1/old_cold_email_thread/',
                            'title' => 'Old cold email thread',
                            'snippet' => 'Looking for cold email software?',
                        ],
                        [
                            'link' => 'https://www.reddit.com/r/sales/comments/locked1/locked_thread/',
                            'title' => 'Locked cold email thread',
                            'snippet' => 'Looking for cold email software?',
                        ],
                    ],
                ], 200);
            }

            return Http::response([
                'organic' => [
                    [
                        'link' => 'https://www.linkedin.com/posts/buyer_undated-post-1',
                        'title' => 'Looking for cold email tool',
                        'snippet' => 'Undated Google result that should be dropped',
                    ],
                    [
                        'link' => 'https://www.linkedin.com/posts/buyer_fresh-post-2',
                        'title' => 'Looking for cold email tool',
                        'snippet' => 'Anyone recommend a cold email tool?',
                        'date' => '3 days ago',
                    ],
                ],
            ], 200);
        },
        'https://www.reddit.com/r/sales/comments/fresh1/*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => $freshTs,
                'num_comments' => 14,
                'score' => 28,
                'author' => 'buyer_fresh',
                'locked' => false,
                'archived' => false,
            ]]]]],
        ], 200),
        'https://www.reddit.com/r/sales/comments/stale1/*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => $staleTs,
                'num_comments' => 5,
                'score' => 10,
                'author' => 'buyer_stale',
                'locked' => false,
                'archived' => false,
            ]]]]],
        ], 200),
        'https://www.reddit.com/r/sales/comments/locked1/*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => $freshTs,
                'num_comments' => 3,
                'score' => 4,
                'author' => 'buyer_locked',
                'locked' => true,
                'archived' => false,
            ]]]]],
        ], 200),
    ]);

    $service = app(OpportunityDiscoveryService::class);
    $found = $service->discoverForWorkspace($profile, 'cold email', 5);

    $urls = $found->pluck('source_url')->all();
    expect($urls)->toContain('https://www.reddit.com/r/sales/comments/fresh1/looking_for_cold_email_tool/')
        ->and($urls)->toContain('https://www.linkedin.com/posts/buyer_fresh-post-2')
        ->and($urls)->not->toContain('https://www.reddit.com/r/sales/comments/stale1/old_cold_email_thread/')
        ->and($urls)->not->toContain('https://www.reddit.com/r/sales/comments/locked1/locked_thread/')
        ->and($urls)->not->toContain('https://www.linkedin.com/posts/buyer_undated-post-1');

    $redditOpp = $found->firstWhere('platform', 'reddit');
    expect($redditOpp->posted_at)->not->toBeNull()
        ->and($redditOpp->comment_count)->toBe(14)
        ->and($redditOpp->engagement_score)->toBe(28)
        ->and($redditOpp->author_handle)->toBe('u/buyer_fresh');
});

it('tracks comment replies on Reddit and via extension notification sync', function () {
    $actedAt = now()->subHours(3);

    $redditOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'reddit',
        'source_provider' => 'serper',
        'source_url' => 'https://www.reddit.com/r/CRM/comments/abc123/best_crm/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/CRM/comments/abc123/best_crm/'),
        'snippet' => 'Looking for CRM recommendations',
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => $actedAt,
        'comment_url' => 'https://www.reddit.com/r/CRM/comments/abc123/best_crm/mycid99/',
        'discovered_at' => now()->subDay(),
    ]);

    Http::fake([
        'https://www.reddit.com/r/CRM/comments/abc123/best_crm.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => now()->subDays(2)->timestamp,
                'num_comments' => 12,
                'score' => 9,
                'locked' => false,
                'archived' => false,
            ]]]]],
            ['data' => ['children' => [[
                'kind' => 't1',
                'data' => [
                    'id' => 'mycid99',
                    'author' => 'me_user',
                    'body' => 'Here are two CRM options to consider.',
                    'created_utc' => $actedAt->timestamp,
                    'replies' => [
                        'data' => [
                            'children' => [[
                                'kind' => 't1',
                                'data' => [
                                    'id' => 'rep001',
                                    'author' => 'interested_op',
                                    'body' => 'Thanks! Can you share more about how you set up warmup?',
                                    'created_utc' => now()->subHour()->timestamp,
                                ],
                            ]],
                        ],
                    ],
                ],
            ]]]],
        ], 200),
    ]);

    $tracker = app(OpportunityReplyTrackerService::class);
    $res = $tracker->checkOpportunityReplies($redditOpp);

    expect($res['new_replies'])->toBe(1);
    $redditOpp->refresh();
    expect($redditOpp->comment_reply_count)->toBe(1)
        ->and($redditOpp->last_reply_author)->toBe('u/interested_op')
        ->and($redditOpp->last_reply_snippet)->toContain('share more about how you set up warmup');

    expect(OutreachActivity::withoutGlobalScopes()->where('activity_type', 'comment_reply')->count())->toBe(1);

    // Extension notification sync path (LinkedIn)
    $liOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'linkedin',
        'source_provider' => 'treg',
        'source_url' => 'https://www.linkedin.com/posts/jane_outbound-tips-123',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/jane_outbound-tips-123'),
        'snippet' => 'Need outbound help',
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => $actedAt,
        'discovered_at' => now()->subDay(),
    ]);

    $matched = $tracker->recordExtensionCommentReply(
        null,
        'linkedin',
        'jane-doe',
        'https://www.linkedin.com/posts/jane_outbound-tips-123?utm_source=notif',
        'Appreciate the breakdown, DMing you now!',
        Carbon::now()->subMinutes(15)
    );

    expect($matched)->toBe(1);
    $liOpp->refresh();
    expect($liOpp->comment_reply_count)->toBe(1)
        ->and($liOpp->last_reply_author)->toBe('jane-doe')
        ->and($liOpp->last_reply_snippet)->toContain('DMing you now');
});

it('evaluates dead opportunities deterministically and supports 1-click flag dead and bulk stale delete in UI', function () {
    $evaluator = app(OpportunityActivityEvaluator::class);

    $zeroActOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'x',
        'source_url' => 'https://x.com/user/status/111',
        'source_hash' => Opportunity::hashFor('https://x.com/user/status/111'),
        'snippet' => 'Zero activity thread',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDays(6),
        'comment_count' => 0,
        'discovered_at' => now()->subDays(6),
    ]);

    $eval = $evaluator->evaluateOpportunity($zeroActOpp);
    expect($eval['flagged'])->toBeTrue()
        ->and($eval['dead_reason'])->toBe(Opportunity::DEAD_REASON_ZERO_ACTIVITY);
    expect($zeroActOpp->fresh()->status)->toBe(Opportunity::STATUS_DEAD);

    $staleOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/posts/stale-1',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/stale-1'),
        'snippet' => 'Stale post',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDays(10),
        'discovered_at' => now()->subDays(10),
    ]);

    $lead = Lead::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'title' => 'Protected Lead',
    ]);

    $promotedStale = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'reddit',
        'source_url' => 'https://www.reddit.com/r/sales/comments/keep1/promoted/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/sales/comments/keep1/promoted/'),
        'snippet' => 'Promoted thread must never be deleted by stale cleanup',
        'status' => Opportunity::STATUS_PROMOTED,
        'lead_id' => $lead->id,
        'posted_at' => now()->subDays(20),
        'discovered_at' => now()->subDays(20),
    ]);

    $freshOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'reddit',
        'source_url' => 'https://www.reddit.com/r/sales/comments/fresh2/active/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/sales/comments/fresh2/active/'),
        'snippet' => 'Fresh active thread',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDays(2),
        'discovered_at' => now()->subDays(2),
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->call('flagDead', $freshOpp->id)
        ->assertSet('statusFilter', Opportunity::STATUS_NEW);

    expect($freshOpp->fresh()->status)->toBe(Opportunity::STATUS_DEAD)
        ->and($freshOpp->fresh()->dead_reason)->toBe(Opportunity::DEAD_REASON_MANUAL);

    Livewire::test(OpportunitiesIndex::class)
        ->call('reviveOpportunity', $freshOpp->id)
        ->call('deleteStaleOpportunities', '7d');

    expect($staleOpp->fresh()->trashed())->toBeTrue()
        ->and($promotedStale->fresh()->trashed())->toBeFalse()
        ->and($freshOpp->fresh()->trashed())->toBeFalse();
});

it('backfills missing Reddit posted_at and prunes Reddit opportunities older than 14 days since posted', function () {
    $oldReddit = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'reddit',
        'source_url' => 'https://www.reddit.com/r/CRM/comments/old15d/very_old_post/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/CRM/comments/old15d/very_old_post/'),
        'snippet' => 'Old Reddit post discovered yesterday',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => null,
        'discovered_at' => now()->subDay(),
    ]);

    $recentReddit = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'reddit',
        'source_url' => 'https://www.reddit.com/r/CRM/comments/new5d/recent_post/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/CRM/comments/new5d/recent_post/'),
        'snippet' => 'Recent Reddit post',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDays(5),
        'discovered_at' => now()->subDays(2),
    ]);

    $oldLinkedIn = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/posts/old-li-20d',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/old-li-20d'),
        'snippet' => 'Old LinkedIn post should not be pruned by Reddit-only rule',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDays(20),
        'discovered_at' => now()->subDays(20),
    ]);

    Http::fake([
        'https://www.reddit.com/r/CRM/comments/old15d/very_old_post.json*' => Http::response([
            ['data' => ['children' => [['data' => [
                'created_utc' => now()->subDays(16)->timestamp,
                'num_comments' => 8,
                'score' => 12,
                'locked' => false,
                'archived' => false,
            ]]]]],
        ], 200),
    ]);

    $this->artisan('laravelcrm:prune-opportunities', [
        '--reddit-days' => 14,
        '--backfill-reddit-dates' => true,
        '--dry-run' => true,
    ])->assertExitCode(0);

    expect($oldReddit->fresh()->trashed())->toBeFalse();

    $this->artisan('laravelcrm:prune-opportunities', [
        '--reddit-days' => 14,
        '--backfill-reddit-dates' => true,
    ])->assertExitCode(0);

    expect($oldReddit->fresh()->trashed())->toBeTrue()
        ->and($oldReddit->fresh()->posted_at)->not->toBeNull()
        ->and($recentReddit->fresh()->trashed())->toBeFalse()
        ->and($oldLinkedIn->fresh()->trashed())->toBeFalse();
});
