<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

it('allocates exact per-scan platform caps with non-round weights and skips zero-weight channels', function () {
    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'icp_structured_json' => [
            'platform_weights' => [
                'linkedin' => 37,
                'facebook' => 23,
                'x' => 19,
                'hackernews' => 11,
                'instagram' => 7,
                'reddit' => 3,
            ],
            'search_keywords' => ['  B2B SaaS sales automation  ', 'b2b saas sales automation', 'outbound CRM'],
        ],
    ]);

    foreach ([15, 10, 6, 4] as $budget) {
        $caps = $profile->resolvedPlatformCaps($budget);
        expect(array_sum($caps))->toBe($budget);
        if ($budget >= 6) {
            foreach (WorkspaceProfile::DISCOVERY_PLATFORMS as $platform) {
                expect($caps[$platform])->toBeGreaterThanOrEqual(1);
            }
        }
    }

    expect($profile->resolvedPlatformOrder())->toBe(['linkedin', 'facebook', 'x', 'hackernews', 'instagram', 'reddit'])
        ->and($profile->resolvedSearchKeywords())->toBe(['B2B SaaS sales automation', 'outbound CRM']);

    // Zero-weight platform is excluded from order and gets cap 0
    $profile->update([
        'icp_structured_json' => [
            'platform_weights' => [
                'linkedin' => 50,
                'facebook' => 30,
                'x' => 20,
                'hackernews' => 0,
                'instagram' => 0,
                'reddit' => 0,
            ],
        ],
    ]);

    $zeroCaps = $profile->resolvedPlatformCaps(15);
    expect($zeroCaps['reddit'])->toBe(0)
        ->and($zeroCaps['instagram'])->toBe(0)
        ->and($zeroCaps['hackernews'])->toBe(0)
        ->and(array_sum($zeroCaps))->toBe(15)
        ->and($profile->resolvedPlatformOrder())->toBe(['linkedin', 'facebook', 'x']);
});

it('runs Serper-first before Treg, caps Reddit to SERP-only (score >= 70), fixes FB/IG JSON envelopes, and recovers X from 429 via SERP', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_cov');
    config()->set('laravel-crm.opportunities.serper_api_key', 'serper_tok_live');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_cov');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_cov');

    $service = app(OpportunityDiscoveryService::class);
    expect($service->deriveCorePhrase('B2B SaaS sales automation'))->toBe('sales automation')
        ->and($service->deriveCorePhrase('What tools do you use for lead-generation'))->toBe('lead generation')
        ->and($service->deriveHashtag('B2B SaaS sales automation'))->toBe('salesautomation')
        ->and($service->isJobOrHiringPost('https://www.facebook.com/groups/jobspaki/posts/1', "We're Hiring SaaS Sales Specialist"))->toBeTrue();

    Http::fake([
        'https://google.serper.dev/search' => function ($request) {
            $q = (string) ($request['q'] ?? '');

            if (str_contains($q, 'site:reddit.com/r/')) {
                return Http::response([
                    'organic' => [
                        [
                            'title' => 'Low-intent Reddit chatter',
                            'link' => 'https://www.reddit.com/r/sales/comments/r_low/low/',
                            'snippet' => 'General thoughts on sales.',
                            'date' => '2 days ago',
                        ],
                        [
                            'title' => 'Best sales automation tool for small team?',
                            'link' => 'https://www.reddit.com/r/sales/comments/r_hi1/best1/',
                            'snippet' => 'Looking for alternatives to HubSpot for sales automation.',
                            'date' => '1 day ago',
                        ],
                        [
                            'title' => 'Another high-intent Reddit thread beyond cap',
                            'link' => 'https://www.reddit.com/r/sales/comments/r_hi2/best2/',
                            'snippet' => 'Recommend a sales automation stack?',
                            'date' => '1 day ago',
                        ],
                    ],
                ], 200);
            }

            if (str_contains($q, 'site:x.com/*/status')) {
                return Http::response([
                    'organic' => [
                        [
                            'title' => 'Looking for sales automation alternatives?',
                            'link' => 'https://x.com/founder_x/status/9001',
                            'snippet' => 'Anyone recommend a clean sales automation tool with warmup?',
                            'date' => '3 days ago',
                        ],
                    ],
                ], 200);
            }

            return Http::response(['organic' => []], 200);
        },
        'https://treg.to/call/treg.google.serp.organic' => Http::response(['output' => ['results' => []]], 200),
        'https://treg.to/call/anyapi.linkedin.search.posts' => Http::response([
            'output' => ['data' => ['posts' => [[
                'authorName' => 'Liam VP',
                'authorUrl' => 'https://www.linkedin.com/in/liamvp',
                'text' => 'Comparing sales automation tools for our outbound team — what do you use?',
                'url' => 'https://www.linkedin.com/posts/liamvp_1',
            ]]]],
        ], 200),
        'https://treg.to/call/justoneapi.facebook-search-post-v1*' => Http::response([
            'code' => 0,
            'data' => [
                'results' => [
                    [
                        'post_id' => 'job1',
                        'url' => 'https://www.facebook.com/groups/jobspaki/posts/job1/',
                        'message' => "We're Hiring SaaS Sales Specialist. Apply now!",
                    ],
                    [
                        'post_id' => 'buyer1',
                        'url' => 'https://www.facebook.com/groups/saasfounders/posts/buyer1/',
                        'message' => 'Anyone recommend a sales automation CRM that handles deliverability?',
                        'author_name' => 'Dana Founder',
                    ],
                ],
            ],
        ], 200),
        'https://treg.to/call/treg.x.search.posts' => Http::response([
            'output' => ['posts' => []],
            '_treg' => [
                'outcome' => 'miss',
                'tried' => [['endpoint_id' => 'anyapi.x.search.posts', 'status' => 429]],
            ],
        ], 200),
        'https://treg.to/call/treg.instagram.hashtag.posts' => Http::response([
            'output' => [
                'posts' => [[
                    'shortcode' => 'DgTest123',
                    'url' => 'https://www.instagram.com/p/DgTest123/',
                    'caption' => 'Check out our sales automation software launch.',
                    'username' => 'ig_brand_creator',
                    'comments_count' => 4,
                ]],
            ],
        ], 200),
        'https://treg.to/call/treg.instagram.post.comments' => Http::response([
            'output' => [
                'comments' => [[
                    'id' => 'ig_c_77',
                    'username' => 'ig_buyer',
                    'full_name' => 'Alex Buyer',
                    'text' => 'Looking for sales automation software that actually works without burning domains?',
                ]],
            ],
        ], 200),
        'https://hn.algolia.com/api/v1/search_by_date*' => Http::response([
            'hits' => [[
                'objectID' => '88801',
                'title' => 'Ask HN: Best sales automation tools in 2026?',
                'created_at_i' => now()->subDays(2)->timestamp,
                'author' => 'hn_buyer',
            ]],
        ], 200),
        'https://api.cloudflare.com/client/v4/accounts/acc_cov/ai/run/*' => function ($request) {
            $body = json_encode($request->data());
            $score = str_contains($body, 'Low-intent Reddit chatter') ? 69 : 88;

            return Http::response([
                'success' => true,
                'result' => [
                    'response' => json_encode([
                        'type' => 'high_intent_dm',
                        'intent_score' => $score,
                        'intent_reason' => $score >= 70 ? 'Active buyer request.' : 'Below Reddit threshold.',
                        'ai_draft' => 'Helpful non-pitch answer comparing two practical approaches.',
                        'dm_draft' => 'Hey, saw your post. I built a tool for this. Want to try it out?',
                    ]),
                ],
            ], 200);
        },
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'icp_structured_json' => [
            'search_keywords' => ['B2B SaaS sales automation'],
            'platform_weights' => [
                'linkedin' => 30,
                'facebook' => 25,
                'x' => 20,
                'hackernews' => 10,
                'instagram' => 10,
                'reddit' => 5,
            ],
        ],
    ]);

    $found = $service->discoverForWorkspace($profile, null, 3); // totalBudget = 9, reddit cap = 1
    $platforms = $found->pluck('platform')->unique()->sort()->values()->all();
    $redditRows = $found->where('platform', 'reddit');

    expect($platforms)->toBe(['facebook', 'hackernews', 'instagram', 'linkedin', 'reddit', 'x'])
        ->and($redditRows)->toHaveCount(1)
        ->and($redditRows->first()->source_url)->toBe('https://www.reddit.com/r/sales/comments/r_hi1/best1/')
        ->and($redditRows->first()->source_provider)->toBe('serper')
        ->and($found->firstWhere('platform', 'facebook')->source_url)->toBe('https://www.facebook.com/groups/saasfounders/posts/buyer1/')
        ->and($found->firstWhere('platform', 'x')->source_url)->toBe('https://x.com/founder_x/status/9001')
        ->and($found->firstWhere('platform', 'instagram')->source_url)->toBe('https://www.instagram.com/p/DgTest123/#comment-ig_c_77');

    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'treg.reddit.search.posts')
        || str_contains($req->url(), 'reddit.com/search.json')
        || str_contains($req->url(), 'pullpush.io'));

    Http::assertSent(fn ($req) => str_contains($req->url(), 'treg.instagram.hashtag.posts')
        && ($req['hashtag'] ?? null) === 'salesautomation');
});

it('allows users to edit platform weights and ICP keywords from OpportunitiesIndex', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'icp_structured_json' => ['search_keywords' => ['initial scraped keyword']],
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->assertSet('showTargetingPanel', false)
        ->toggle('showTargetingPanel')
        ->assertSet('showTargetingPanel', true)
        ->call('applyWeightPreset', 'b2b_focus')
        ->set('platformWeights.reddit', 5)
        ->set('platformWeights.linkedin', 40)
        ->set('icpKeywordsText', "sales automation\ncold email deliverability\nsales automation")
        ->call('saveTargetingSettings');

    $fresh = $profile->fresh();
    expect($fresh->resolvedPlatformWeights()['linkedin'])->toBe(40)
        ->and($fresh->resolvedPlatformWeights()['reddit'])->toBe(5)
        ->and($fresh->resolvedSearchKeywords())->toBe(['sales automation', 'cold email deliverability']);
});
