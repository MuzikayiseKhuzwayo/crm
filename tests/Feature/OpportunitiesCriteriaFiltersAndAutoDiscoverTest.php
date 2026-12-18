<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;

it('filters opportunities by min intent score, freshness, paired DM readiness, and feed search with reset', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-crit-hot',
        'type' => Opportunity::TYPE_HIGH_INTENT_DM,
        'platform' => 'reddit',
        'source_provider' => 'treg',
        'source_url' => 'https://www.reddit.com/r/SaaS/comments/hot1/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/SaaS/comments/hot1/'),
        'author_name' => 'u/hot_buyer',
        'title' => 'Need Smartlead alternative urgently',
        'snippet' => 'Looking for a deliverability-first outbound engine.',
        'matched_keyword' => 'Smartlead alternative',
        'intent_score' => 92,
        'ai_draft' => 'Helpful reply.',
        'dm_draft' => 'Hey, saw you need a Smartlead alternative. Want to try Alchemy?',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now()->subHours(3),
    ]);

    Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-crit-cool',
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'treg',
        'source_url' => 'https://www.linkedin.com/posts/cool-1',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/cool-1'),
        'author_name' => 'Cool Marketer',
        'title' => 'General marketing thoughts',
        'snippet' => 'Content marketing takes patience.',
        'matched_keyword' => 'marketing',
        'intent_score' => 64,
        'ai_draft' => 'Nice point.',
        'dm_draft' => null,
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now()->subDays(5),
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->assertSee('u/hot_buyer')
        ->assertSee('Cool Marketer')
        ->set('minIntentScore', '85')
        ->assertSee('u/hot_buyer')
        ->assertDontSee('Cool Marketer')
        ->set('minIntentScore', '0')
        ->set('recencyFilter', '24h')
        ->assertSee('u/hot_buyer')
        ->assertDontSee('Cool Marketer')
        ->set('recencyFilter', 'all')
        ->set('dmFilter', 'has_dm')
        ->assertSee('u/hot_buyer')
        ->assertDontSee('Cool Marketer')
        ->call('resetFilters')
        ->assertSet('dmFilter', 'all')
        ->assertSee('Cool Marketer')
        ->set('feedSearch', 'Smartlead')
        ->assertSee('u/hot_buyer')
        ->assertDontSee('Cool Marketer');
});

it('runs off-screen background discovery via laravelcrm:discover-opportunities and auto-dismisses low-intent noise', function () {
    config()->set('laravel-crm.treg.token', '');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_bg');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_bg');

    WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => 'wp-bg-1',
        'team_id' => 99,
        'company_name' => 'Alchemy',
        'business_summary' => 'Multichannel outreach with reputation guards.',
        'icp_structured_json' => ['search_keywords' => ['cold email warmup']],
    ]);

    Http::fake([
        'https://www.reddit.com/search.json*' => Http::response(['data' => ['children' => []]], 200),
        'https://api.pullpush.io/*' => Http::response(['data' => []], 200),
        'https://hn.algolia.com/api/v1/search_by_date*' => Http::response([
            'hits' => [
                [
                    'objectID' => '70001',
                    'title' => 'Ask HN: Best cold email warmup tool?',
                    'created_at_i' => now()->subHours(2)->timestamp,
                    'author' => 'high_intent_hn',
                ],
                [
                    'objectID' => '70002',
                    'title' => 'Random passing mention of cold email warmup',
                    'created_at_i' => now()->subHours(3)->timestamp,
                    'author' => 'low_intent_hn',
                ],
            ],
        ], 200),
        'https://api.cloudflare.com/client/v4/accounts/acc_bg/ai/run/*' => Http::sequence()
            ->push([
                'success' => true,
                'result' => ['response' => json_encode([
                    'type' => 'high_intent_dm',
                    'intent_score' => 90,
                    'intent_reason' => 'Direct tool recommendation request.',
                    'ai_draft' => 'Two strong approaches: isolate sending domains or use a unified warmup engine like Alchemy.',
                    'dm_draft' => 'Hey, saw you asking about warmup tools. Want to try Alchemy?',
                ])],
            ], 200)
            ->push([
                'success' => true,
                'result' => ['response' => json_encode([
                    'type' => 'comment_post',
                    'intent_score' => 62,
                    'intent_reason' => 'Moderate-intent discussion below custom background threshold.',
                    'ai_draft' => 'Interesting note.',
                    'dm_draft' => null,
                ])],
            ], 200),
    ]);

    $this->artisan('laravelcrm:discover-opportunities', [
        '--team' => 99,
        '--limit' => 2,
        '--min-score' => 70,
    ])->assertExitCode(0);

    $high = Opportunity::withoutGlobalScopes()->where('source_url', 'https://news.ycombinator.com/item?id=70001')->first();
    $low = Opportunity::withoutGlobalScopes()->where('source_url', 'https://news.ycombinator.com/item?id=70002')->first();

    expect($high)->not->toBeNull()
        ->and($high->status)->toBe(Opportunity::STATUS_NEW)
        ->and($low)->not->toBeNull()
        ->and($low->status)->toBe(Opportunity::STATUS_DISMISSED);
});
