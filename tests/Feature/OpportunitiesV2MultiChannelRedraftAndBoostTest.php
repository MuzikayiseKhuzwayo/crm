<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

it('discovers multi-channel opportunities across LinkedIn, Reddit, X, Facebook, Instagram, Hacker News, and Treg Google SERP on one TREG_TOKEN', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_multi');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_multi');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_multi');

    Http::fake([
        'https://treg.to/call/anyapi.linkedin.search.posts' => Http::response([
            'output' => ['data' => ['posts' => [[
                'authorName' => 'Elena Ops',
                'authorUrl' => 'https://www.linkedin.com/in/elena-ops',
                'text' => 'Comparing outbound warmup tools for our SDR pod.',
                'url' => 'https://www.linkedin.com/posts/elena-ops-1',
            ]]]],
        ], 200, ['X-Treg-Call-Id' => 'call_li', 'X-Treg-Cost-Micro' => '1000']),
        'https://treg.to/call/treg.reddit.search.posts' => Http::response([
            'posts' => [],
        ], 200),
        'https://www.reddit.com/search.json*' => Http::response(['message' => 'Too Many Requests'], 429),
        'https://treg.to/call/treg.x.search.posts' => Http::response([
            'posts' => [[
                'id' => '998877',
                'authorName' => 'Sam Builder',
                'authorHandle' => 'sambuilder',
                'text' => 'What do you use for B2B cold email warmup without burning domains?',
                'url' => 'https://x.com/sambuilder/status/998877',
            ]],
        ], 200, ['X-Treg-Call-Id' => 'call_x', 'X-Treg-Cost-Micro' => '750']),
        'https://treg.to/call/justoneapi.facebook-search-post-v1*' => Http::response([
            'data' => ['posts' => [[
                'author_name' => 'Maya Agency',
                'author_url' => 'https://www.facebook.com/mayaagency',
                'text' => 'Anyone recommend an outbound CRM that does warmup properly?',
                'url' => 'https://www.facebook.com/mayaagency/posts/12345',
            ]]],
        ], 200, ['X-Treg-Call-Id' => 'call_fb', 'X-Treg-Cost-Micro' => '28000']),
        'https://treg.to/call/treg.instagram.hashtag.posts' => Http::response([
            'posts' => [[
                'username' => 'growthfounder',
                'shortcode' => 'C9abc123',
                'caption' => 'Testing new cold email warmup stacks for our B2B agency.',
                'comments_count' => 3,
            ]],
        ], 200, ['X-Treg-Call-Id' => 'call_ig', 'X-Treg-Cost-Micro' => '1880']),
        'https://treg.to/call/treg.instagram.post.comments' => Http::response([
            'comments' => [[
                'id' => 'cm_101',
                'username' => 'real_buyer_jane',
                'full_name' => 'Jane Buyer',
                'text' => 'What cold email warmup tool are you using? Our domains keep hitting spam.',
            ]],
        ], 200, ['X-Treg-Call-Id' => 'call_ig_comments', 'X-Treg-Cost-Micro' => '1200']),
        'https://hn.algolia.com/api/v1/search*' => Http::response([
            'hits' => [[
                'objectID' => '42424242',
                'title' => 'Ask HN: Best Smartlead alternatives for small B2B teams?',
                'story_text' => 'We need reliable warmup and CRM tracking without bloated pricing.',
                'author' => 'hn_founder',
            ]],
        ], 200),
        'https://treg.to/call/treg.google.serp.organic' => Http::response([
            'results' => [
                [
                    'title' => 'Sponsored ad redirect junk',
                    'url' => 'https://www.google.com/goto?url=CAES_SPONSORED',
                    'snippet' => 'Should be filtered out.',
                ],
                [
                    'title' => 'Best cold email warmup tool in 2026? : r/SaaS',
                    'url' => 'https://www.reddit.com/r/SaaS/comments/99xyz/best_warmup/',
                    'snippet' => 'Looking for alternatives to Instantly and Smartlead with native CRM.',
                    'date' => '2 days ago',
                ],
            ],
        ], 200, ['X-Treg-Call-Id' => 'call_serp', 'X-Treg-Cost-Micro' => '480']),
        'https://api.cloudflare.com/client/v4/accounts/acc_multi/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'response' => json_encode([
                    'type' => 'high_intent_dm',
                    'intent_score' => 86,
                    'intent_reason' => 'Actively comparing alternatives for email warmup.',
                    'ai_draft' => 'Three solid paths here depending on volume: separate sending domains, staggered warmup pools, or an integrated tool like Alchemy that pairs warmup with CRM state.',
                    'dm_draft' => 'Hey, saw you are comparing warmup alternatives. I built Alchemy to handle cross-warmup and DNS guards in one place. Want to try it out?',
                ]),
            ],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'business_summary' => 'Multichannel outreach with native reputation management.',
        'icp_structured_json' => ['search_keywords' => ['cold email warmup']],
    ]);

    $service = app(OpportunityDiscoveryService::class);
    $found = $service->discoverForWorkspace($profile);
    $health = $service->lastSourceHealth();

    $platforms = $found->pluck('platform')->unique()->sort()->values()->all();
    expect($health['x']['status'])->toBe('ok', json_encode($health))
        ->and($platforms)->toBe(['facebook', 'hackernews', 'instagram', 'linkedin', 'reddit', 'x'])
        ->and($health['reddit']['status'])->toBe('ok')
        ->and($health['reddit']['message'])->toContain('SERP-only')
        ->and($health['facebook']['status'])->toBe('ok')
        ->and($health['instagram']['status'])->toBe('ok')
        ->and($health['hackernews']['status'])->toBe('ok')
        ->and($health['x']['status'])->toBe('ok')
        ->and($health['serp']['status'])->toBe('ok');

    $hnOpp = Opportunity::withoutGlobalScopes()->where('platform', 'hackernews')->first();
    expect($hnOpp->dm_draft)->toContain('Want to try it out?')
        ->and($hnOpp->draft_mode)->toBe('direct_solution');
});

it('applies monotonic bounded relationship compounding boost for tracked repeat profiles', function () {
    config()->set('laravel-crm.treg.token', '');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_boost');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_boost');

    $service = app(OpportunityDiscoveryService::class);

    // Non-round Math Rundown: ceiling clamp invariant
    expect($service->applyRelationshipBoost(73, 0))->toBe(73)
        ->and($service->applyRelationshipBoost(73, 12))->toBe(85)
        ->and($service->applyRelationshipBoost(73, 18))->toBe(91)
        ->and($service->applyRelationshipBoost(73, 24))->toBe(97)
        ->and($service->applyRelationshipBoost(89, 24))->toBe(100);

    // Log 1 prior comment touchpoint via Alchemy Companion + 1 acted Opportunity for author "repeat_founder"
    OutreachActivity::create([
        'external_id' => 'act-repeat-1',
        'platform' => 'hackernews',
        'account_key' => 'default',
        'activity_type' => OutreachActivity::TYPE_COMMENT,
        'actor' => 'user',
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'body' => 'Great mechanical point on warmup.',
        'sender_name' => 'repeat_founder',
        'source' => 'alchemy_companion_copilot',
        'thread_url' => 'https://news.ycombinator.com/item?id=10001',
        'content_hash' => hash('sha256', 'repeat-1'),
        'metadata' => ['post_author_url' => 'https://news.ycombinator.com/user?id=repeat_founder'],
        'occurred_at' => now()->subDays(2),
    ]);

    Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-prior-acted',
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'hackernews',
        'source_provider' => 'hn_algolia',
        'source_url' => 'https://news.ycombinator.com/item?id=10002',
        'source_hash' => Opportunity::hashFor('https://news.ycombinator.com/item?id=10002'),
        'author_name' => 'repeat_founder',
        'author_handle' => 'repeat_founder',
        'author_url' => 'https://news.ycombinator.com/user?id=repeat_founder',
        'title' => 'Previous post',
        'snippet' => 'Previous discussion.',
        'intent_score' => 70,
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subDay(),
        'discovered_at' => now()->subDays(3),
    ]);

    Http::fake([
        'https://www.reddit.com/search.json*' => Http::response(['data' => ['children' => []]], 200),
        'https://hn.algolia.com/api/v1/search*' => Http::response([
            'hits' => [[
                'objectID' => '99999',
                'title' => 'Ask HN: Still hunting for a reliable outbound stack',
                'story_text' => 'Need recommendations for multi-channel outreach.',
                'author' => 'repeat_founder',
            ]],
        ], 200),
        'https://api.cloudflare.com/client/v4/accounts/acc_boost/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'response' => json_encode([
                    'type' => 'high_intent_dm',
                    'intent_score' => 73,
                    'intent_reason' => 'Actively looking for an outbound stack.',
                    'ai_draft' => 'Two reliable routes: keep warmup isolated per domain or use a unified engine like Alchemy.',
                    'dm_draft' => 'Hey, saw you are still hunting for a reliable outbound stack. Want to try Alchemy?',
                ]),
            ],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update(['company_name' => 'Alchemy', 'icp_structured_json' => ['search_keywords' => ['outbound stack']]]);

    $found = $service->discoverForWorkspace($profile);
    $opp = $found->firstWhere('source_url', 'https://news.ycombinator.com/item?id=99999');

    expect($opp)->not->toBeNull()
        ->and($opp->base_intent_score)->toBe(73)
        ->and($opp->author_touchpoint_count)->toBe(2)
        ->and($opp->relationship_stage)->toBe(Opportunity::RELATIONSHIP_WARMING)
        ->and($opp->intent_score)->toBe(91)
        ->and($opp->intent_reason)->toContain('+18 interest boost');
});

it('redrafts opportunity comments across angles, stores draft history, restores versions, and drafts paired 1:1 DMs via OpportunitiesIndex', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_ui');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_ui');

    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-redraft-1',
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'reddit',
        'source_provider' => 'reddit',
        'source_url' => 'https://www.reddit.com/r/sales/comments/redraft1/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/sales/comments/redraft1/'),
        'author_name' => 'u/ops_director',
        'title' => 'Leads sitting overnight in our inbox',
        'snippet' => 'Our reps take 12 hours to reply to inbound leads.',
        'matched_keyword' => 'speed to lead',
        'intent_score' => 82,
        'base_intent_score' => 70,
        'author_touchpoint_count' => 1,
        'relationship_stage' => Opportunity::RELATIONSHIP_WARMING,
        'intent_reason' => 'Explicit lead response bottleneck.',
        'ai_draft' => 'Initial draft text.',
        'draft_mode' => 'helpful',
        'draft_size' => 'medium',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now(),
    ]);

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_ui/ai/run/*' => Http::sequence()
            ->push([
                'success' => true,
                'result' => ['response' => 'Speed beats clever copywriting. Even a 2-minute triage rule outperforms a 12-hour personalized reply.'],
            ], 200)
            ->push([
                'success' => true,
                'result' => ['response' => 'Hey ops_director, saw leads are sitting overnight in your inbox. I built a tool that handles sub-60s intake routing. Want to try it out?'],
            ], 200),
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->assertSee('Tracked Profile · 1 prior touch')
        ->assertSee('Contrarian')
        ->set("customInstructions.{$opp->id}", 'Challenge the idea that reps need long replies')
        ->call('redraft', $opp->id, 'contrarian')
        ->assertSet("selectedModes.{$opp->id}", 'contrarian')
        ->call('redraftDm', $opp->id);

    $opp->refresh();
    expect($opp->draft_mode)->toBe('contrarian')
        ->and($opp->ai_draft)->toContain('Speed beats clever copywriting')
        ->and($opp->draft_history_json)->toHaveCount(1)
        ->and($opp->draft_history_json[0]['draft'])->toBe('Initial draft text.')
        ->and($opp->dm_draft)->toContain('Want to try it out?');

    // Restore prior version
    Livewire::test(OpportunitiesIndex::class)
        ->call('restoreDraftVersion', $opp->id, 0);

    expect($opp->fresh()->ai_draft)->toBe('Initial draft text.');
});

it('drops stale Reddit (>14d) and Hacker News (>7d) posts and sends recency filters to Treg', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_recency');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');

    $service = app(OpportunityDiscoveryService::class);

    expect($service->isWithinRecencyWindow('2 years ago', 14))->toBeFalse()
        ->and($service->isWithinRecencyWindow('4 months ago', 14))->toBeFalse()
        ->and($service->isWithinRecencyWindow(now()->subDays(90)->timestamp, 14))->toBeFalse()
        ->and($service->isWithinRecencyWindow('3 days ago', 14))->toBeTrue()
        ->and($service->isWithinRecencyWindow('5 hours ago', 14))->toBeTrue()
        ->and($service->isWithinRecencyWindow(now()->subDays(2)->timestamp, 14))->toBeTrue();

    Http::fake([
        'https://treg.to/call/anyapi.linkedin.search.posts' => Http::response(['posts' => []], 200),
        'https://treg.to/call/treg.reddit.search.posts' => Http::response([
            'output' => ['posts' => [
                [
                    'title' => 'Ancient 2-year-old Reddit thread',
                    'url' => 'https://www.reddit.com/r/sales/comments/old1/ancient/',
                    'created_utc' => now()->subYears(2)->timestamp,
                    'author' => 'old_user',
                ],
                [
                    'title' => 'Fresh Reddit thread from yesterday',
                    'url' => 'https://www.reddit.com/r/sales/comments/new1/fresh/',
                    'created_utc' => now()->subDay()->timestamp,
                    'author' => 'fresh_user',
                ],
            ]],
        ], 200),
        'https://treg.to/call/treg.x.search.posts' => Http::response(['output' => ['posts' => []]], 200),
        'https://treg.to/call/justoneapi.facebook-search-post-v1*' => Http::response(['data' => ['posts' => []]], 200),
        'https://treg.to/call/treg.instagram.hashtag.posts' => Http::response(['posts' => []], 200),
        'https://hn.algolia.com/api/v1/search_by_date*' => Http::response([
            'hits' => [
                [
                    'objectID' => '111111',
                    'title' => 'Stale HN post from 4 months ago',
                    'created_at_i' => now()->subDays(120)->timestamp,
                    'author' => 'stale_hn',
                ],
                [
                    'objectID' => '222222',
                    'title' => 'Brand new HN post from today',
                    'created_at_i' => now()->subHours(6)->timestamp,
                    'author' => 'fresh_hn',
                ],
            ],
        ], 200),
        'https://treg.to/call/treg.google.serp.organic' => Http::response([
            'output' => ['results' => [
                [
                    'title' => 'Old SERP thread',
                    'url' => 'https://www.reddit.com/r/SaaS/comments/serp_old/',
                    'snippet' => 'Old thread.',
                    'date' => '2 years ago',
                ],
                [
                    'title' => 'Fresh Reddit thread from yesterday',
                    'url' => 'https://www.reddit.com/r/sales/comments/new1/fresh/',
                    'snippet' => 'Looking for cold email tool recommendations?',
                    'date' => '1 day ago',
                ],
            ]],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update(['company_name' => 'Alchemy', 'icp_structured_json' => ['search_keywords' => ['cold email']]]);

    $found = $service->discoverForWorkspace($profile);
    $urls = $found->pluck('source_url')->all();

    expect($urls)->toContain('https://www.reddit.com/r/sales/comments/new1/fresh/')
        ->and($urls)->toContain('https://news.ycombinator.com/item?id=222222')
        ->and($urls)->not->toContain('https://news.ycombinator.com/item?id=111111')
        ->and($urls)->not->toContain('https://www.reddit.com/r/SaaS/comments/serp_old/');

    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'treg.reddit.search.posts'));
    Http::assertSent(fn ($req) => str_contains($req->url(), 'treg.google.serp.organic')
        && str_contains((string) ($req['q'] ?? ''), 'after:'));
});

it('rejects X Articles, long-form note tweets, replies, retweets, stale createdUtc, and vendor playbooks while canonicalizing anyapi X posts', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_x_filter');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_xf');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_xf');

    $service = app(OpportunityDiscoveryService::class);

    $longEssay = str_repeat('Cold email deliverability tips and outbound playbook strategy. ', 12);
    expect($service->isLowIntentOrArticleXPost([], 'https://x.com/i/article/12345', 'Short title'))->toBeTrue()
        ->and($service->isLowIntentOrArticleXPost(['article' => ['id' => 'a1']], 'https://x.com/u/status/1', 'Short title'))->toBeTrue()
        ->and($service->isLowIntentOrArticleXPost([], 'https://x.com/u/status/2', $longEssay))->toBeTrue()
        ->and($service->isLowIntentOrArticleXPost(['isReply' => true], 'https://x.com/u/status/3', 'Totally agree!'))->toBeTrue()
        ->and($service->isLowIntentOrArticleXPost(['retweetedPost' => ['id' => '9']], 'https://x.com/u/status/4', 'Looking for cold email tool'))->toBeTrue()
        ->and($service->isLowIntentOrArticleXPost([], 'https://x.com/u/status/5', 'One agency sent 11,459 cold emails. Here is what happened. We run Swokei.'))->toBeTrue()
        ->and($service->isLowIntentOrArticleXPost(['isReply' => false], 'https://x.com/u/status/6', 'Looking for a Smartlead alternative for cold email — what do you use?'))->toBeFalse();

    Http::fake([
        'https://treg.to/call/anyapi.linkedin.search.posts' => Http::response(['posts' => []], 200),
        'https://treg.to/call/treg.reddit.search.posts' => Http::response(['output' => ['posts' => []]], 200),
        'https://www.reddit.com/search.json*' => Http::response(['data' => ['children' => []]], 200),
        'https://treg.to/call/treg.x.search.posts' => Http::response([
            'output' => ['posts' => [
                [
                    'id' => '1001',
                    'authorName' => 'Essay Guru',
                    'authorUsername' => 'essayguru',
                    'createdUtc' => now()->subDay()->timestamp,
                    'isReply' => false,
                    'text' => $longEssay,
                    'url' => 'https://x.com/i/web/status/1001',
                ],
                [
                    'id' => '1002',
                    'authorName' => 'Article Writer',
                    'authorUsername' => 'articlewriter',
                    'createdUtc' => now()->subDay()->timestamp,
                    'isReply' => false,
                    'text' => 'Ultimate guide to cold email',
                    'url' => 'https://x.com/articlewriter/article/1002',
                ],
                [
                    'id' => '1003',
                    'authorName' => 'Reply Bot',
                    'authorUsername' => 'replybot',
                    'createdUtc' => now()->subDay()->timestamp,
                    'isReply' => true,
                    'text' => '@someone looking for cold email tool?',
                    'url' => 'https://x.com/i/web/status/1003',
                ],
                [
                    'id' => '1004',
                    'authorName' => 'Stale Buyer',
                    'authorUsername' => 'stalebuyer',
                    'createdUtc' => now()->subDays(30)->timestamp,
                    'isReply' => false,
                    'text' => 'Looking for a cold email alternative?',
                    'url' => 'https://x.com/i/web/status/1004',
                ],
                [
                    'id' => '1005',
                    'authorName' => 'Vendor Promo',
                    'authorUsername' => 'swokei_app',
                    'createdUtc' => now()->subHours(4)->timestamp,
                    'isReply' => false,
                    'text' => 'We run Swokei and sent 11,459 cold emails. Comment PLAYBOOK and I will DM you.',
                    'url' => 'https://x.com/i/web/status/1005',
                ],
                [
                    'id' => '1006',
                    'authorName' => 'Real Buyer',
                    'authorUsername' => 'real_buyer',
                    'createdUtc' => now()->subHours(3)->timestamp,
                    'isReply' => false,
                    'text' => 'Looking for a solid cold email tool with built-in warmup. What do you use?',
                    'url' => 'https://x.com/i/web/status/1006',
                ],
            ]],
        ], 200, ['X-Treg-Call-Id' => 'call_x_clean', 'X-Treg-Cost-Micro' => '750']),
        'https://treg.to/call/justoneapi.facebook-search-post-v1*' => Http::response(['data' => ['posts' => []]], 200),
        'https://treg.to/call/treg.instagram.hashtag.posts' => Http::response(['posts' => []], 200),
        'https://hn.algolia.com/api/v1/search_by_date*' => Http::response(['hits' => []], 200),
        'https://treg.to/call/treg.google.serp.organic' => Http::response(['output' => ['results' => []]], 200),
        'https://api.cloudflare.com/client/v4/accounts/acc_xf/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'response' => json_encode([
                    'type' => 'high_intent_dm',
                    'intent_score' => 89,
                    'intent_reason' => 'Buyer explicitly asking for a cold email tool with warmup.',
                    'ai_draft' => 'Most teams split sending domains and run gradual ramp pools; integrated setups like Alchemy handle warmup and CRM state together.',
                    'dm_draft' => 'Hey, saw you are looking for a cold email tool with built-in warmup. I built Alchemy for that exact workflow. Want to try it out?',
                ]),
            ],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update(['company_name' => 'Alchemy', 'icp_structured_json' => ['search_keywords' => ['cold email']]]);

    $found = $service->discoverForWorkspace($profile);

    expect($found)->toHaveCount(1);
    $xOpp = $found->first();
    expect($xOpp->platform)->toBe('x')
        ->and($xOpp->source_url)->toBe('https://x.com/real_buyer/status/1006')
        ->and($xOpp->author_handle)->toBe('@real_buyer')
        ->and($xOpp->author_url)->toBe('https://x.com/real_buyer')
        ->and($xOpp->intent_score)->toBe(89);

    Http::assertSent(fn ($req) => str_contains($req->url(), 'treg.x.search.posts')
        && str_contains((string) ($req['q'] ?? ''), '"cold email"')
        && str_contains((string) ($req['q'] ?? ''), '-filter:retweets -filter:replies -filter:links')
        && ! array_key_exists('sort', $req->data())
        && ! array_key_exists('limit', $req->data()));
});

it('drops candidates below MIN_INTENT_SCORE (54 dropped, 55 kept) and prevents low-intent articles from persisting', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_threshold');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_thr');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_thr');

    Http::fake([
        'https://treg.to/call/anyapi.linkedin.search.posts' => Http::response(['posts' => []], 200),
        'https://treg.to/call/treg.reddit.search.posts' => Http::response(['output' => ['posts' => []]], 200),
        'https://www.reddit.com/search.json*' => Http::response(['data' => ['children' => []]], 200),
        'https://treg.to/call/treg.x.search.posts' => Http::response([
            'output' => ['posts' => [
                [
                    'id' => '2001',
                    'authorName' => 'Low Intent',
                    'authorUsername' => 'lowintent',
                    'createdUtc' => now()->subHour()->timestamp,
                    'isReply' => false,
                    'text' => 'Random cold email musing without any buying intent.',
                    'url' => 'https://x.com/i/web/status/2001',
                ],
                [
                    'id' => '2002',
                    'authorName' => 'Threshold Buyer',
                    'authorUsername' => 'thresholdbuyer',
                    'createdUtc' => now()->subHour()->timestamp,
                    'isReply' => false,
                    'text' => 'Comparing cold email options for our 4-person sales team.',
                    'url' => 'https://x.com/i/web/status/2002',
                ],
            ]],
        ], 200),
        'https://treg.to/call/justoneapi.facebook-search-post-v1*' => Http::response(['data' => ['posts' => []]], 200),
        'https://treg.to/call/treg.instagram.hashtag.posts' => Http::response(['posts' => []], 200),
        'https://hn.algolia.com/api/v1/search_by_date*' => Http::response(['hits' => []], 200),
        'https://treg.to/call/treg.google.serp.organic' => Http::response(['output' => ['results' => []]], 200),
        'https://api.cloudflare.com/client/v4/accounts/acc_thr/ai/run/*' => Http::sequence()
            ->push([
                'success' => true,
                'result' => [
                    'response' => json_encode([
                        'type' => 'comment_post',
                        'intent_score' => 54,
                        'intent_reason' => 'General commentary with no buying intent.',
                        'ai_draft' => 'Interesting take.',
                        'dm_draft' => null,
                    ]),
                ],
            ], 200)
            ->push([
                'success' => true,
                'result' => [
                    'response' => json_encode([
                        'type' => 'comment_post',
                        'intent_score' => 55,
                        'intent_reason' => 'Active team comparison of cold email options.',
                        'ai_draft' => 'For a 4-person team, keeping domain warmup isolated per rep matters most.',
                        'dm_draft' => null,
                    ]),
                ],
            ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update(['company_name' => 'Alchemy', 'icp_structured_json' => ['search_keywords' => ['cold email']]]);

    $found = app(OpportunityDiscoveryService::class)->discoverForWorkspace($profile);

    expect($found)->toHaveCount(1)
        ->and($found->first()->source_url)->toBe('https://x.com/thresholdbuyer/status/2002')
        ->and($found->first()->intent_score)->toBe(55)
        ->and(Opportunity::withoutGlobalScopes()->where('source_url', 'https://x.com/lowintent/status/2001')->exists())->toBeFalse();
});
