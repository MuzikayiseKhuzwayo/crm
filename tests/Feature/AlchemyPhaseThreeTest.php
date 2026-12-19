<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;
use VentureDrake\LaravelCrm\Services\Treg\TregClient;

it('calls Treg HTTP API with X-Treg-Token, team meta, and spend ceiling', function () {
    config()->set('laravel-crm.treg.base_url', 'https://treg.to');
    config()->set('laravel-crm.treg.token', 'treg_tok_test');
    config()->set('laravel-crm.treg.max_cost_usd', '0.02');

    Http::fake([
        'https://treg.to/call/anyapi.linkedin.search.posts' => Http::response(
            ['output' => ['data' => ['posts' => [['url' => 'https://linkedin.com/posts/1', 'text' => 'Looking for outbound tool']]]]],
            200,
            ['X-Treg-Call-Id' => 'call_abc123', 'X-Treg-Cost-Micro' => '1200']
        ),
    ]);

    $res = app(TregClient::class)->call('anyapi.linkedin.search.posts', 'POST', ['query' => 'outbound'], 7);

    expect($res['call_id'])->toBe('call_abc123')
        ->and($res['cost_micro'])->toBe(1200)
        ->and($res['data']['output']['data']['posts'])->toHaveCount(1);

    Http::assertSent(fn ($req) => $req->hasHeader('X-Treg-Token', 'treg_tok_test')
        && $req->hasHeader('X-Treg-Meta', 'team=team_7')
        && $req->hasHeader('X-Treg-Route-Max-Cost', '0.02'));
});

it('discovers, deduplicates, scores, and persists opportunities from Treg and SERP-only Reddit', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_live');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_opp');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_opp');

    Http::fake([
        'https://treg.to/call/anyapi.linkedin.search.posts' => Http::response([
            'output' => [
                'data' => [
                    'posts' => [
                        [
                            'authorName' => 'Sarah Founder',
                            'authorUrl' => 'https://www.linkedin.com/in/sarahfounder',
                            'text' => 'Anyone recommend a B2B outbound tool that protects email deliverability?',
                            'url' => 'https://www.linkedin.com/posts/sarahfounder_outbound-123',
                        ],
                    ],
                ],
            ],
        ], 200, ['X-Treg-Call-Id' => 'call_li_1', 'X-Treg-Cost-Micro' => '1200']),
        'https://treg.to/call/treg.google.serp.organic' => Http::response([
            'output' => [
                'results' => [
                    [
                        'title' => 'Struggling with LinkedIn warmup limits',
                        'snippet' => 'Our SDR accounts keep getting restricted.',
                        'url' => 'https://www.reddit.com/r/sales/comments/abc123/linkedin_warmup/',
                        'date' => '2 days ago',
                    ],
                ],
            ],
        ], 200, ['X-Treg-Call-Id' => 'call_serp_1', 'X-Treg-Cost-Micro' => '480']),
        'https://treg.to/call/treg.x.search.posts' => Http::response(['output' => ['posts' => []]], 200),
        'https://treg.to/call/justoneapi.facebook-search-post-v1*' => Http::response(['data' => ['results' => []]], 200),
        'https://treg.to/call/treg.instagram.hashtag.posts' => Http::response(['output' => ['posts' => []]], 200),
        'https://hn.algolia.com/api/v1/search_by_date*' => Http::response(['hits' => []], 200),
        'https://api.cloudflare.com/client/v4/accounts/acc_opp/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'response' => json_encode([
                    'type' => 'high_intent_dm',
                    'intent_score' => 91,
                    'intent_reason' => 'Directly asking for a deliverability-safe outbound tool.',
                    'ai_draft' => 'Saw your post — we built internal cross-warmup + DNS guards specifically for this. Happy to share how we structure it.',
                ]),
            ],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Techfusion Automata',
        'business_summary' => 'Multichannel outreach with internal reputation management.',
        'icp_structured_json' => ['search_keywords' => ['email deliverability']],
    ]);

    $firstRun = app(OpportunityDiscoveryService::class)->discoverForWorkspace($profile);
    expect($firstRun)->toHaveCount(2);

    // Running again deduplicates by source_hash without creating duplicate rows.
    $secondRun = app(OpportunityDiscoveryService::class)->discoverForWorkspace($profile);
    expect($secondRun)->toHaveCount(2)
        ->and(Opportunity::withoutGlobalScopes()->count())->toBe(2);

    $li = Opportunity::withoutGlobalScopes()->where('platform', 'linkedin')->first();
    expect($li->intent_score)->toBe(91)
        ->and($li->type)->toBe(Opportunity::TYPE_HIGH_INTENT_DM)
        ->and($li->treg_call_id)->toBe('call_li_1');
});

it('promotes an opportunity to a CRM Lead, marks engaged, and dismisses via OpportunitiesIndex', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-ext-1',
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'treg',
        'source_url' => 'https://www.linkedin.com/posts/test-1',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/test-1'),
        'author_name' => 'Alex VP Sales',
        'title' => 'Need better cold email warmup',
        'snippet' => 'Looking for an all-in-one outbound engine.',
        'matched_keyword' => 'cold email warmup',
        'intent_score' => 88,
        'intent_reason' => 'Explicit buyer intent.',
        'ai_draft' => 'Great question — happy to share our warmup ramp playbook.',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now(),
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->assertSee('Opportunities Radar')
        ->assertSee('Alex VP Sales')
        ->assertSee('Engage via Extension')
        ->assertSee('Copy & Open')
        ->assertSee('Promote to Lead')
        ->call('promoteToLead', $opp->id);

    $opp->refresh();
    expect($opp->status)->toBe(Opportunity::STATUS_PROMOTED)
        ->and($opp->lead_id)->not->toBeNull()
        ->and(Lead::withoutGlobalScopes()->find($opp->lead_id)->title)->toContain('Alex VP Sales');

    Livewire::test(OpportunitiesIndex::class)
        ->call('dismiss', $opp->id);

    expect($opp->fresh()->status)->toBe(Opportunity::STATUS_DISMISSED);
});
