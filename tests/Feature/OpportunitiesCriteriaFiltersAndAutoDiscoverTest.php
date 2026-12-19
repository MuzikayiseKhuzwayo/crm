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

it('schedules background opportunity discovery every 6 hours and hides Treg badge with clean Voice & Content DNA label', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    config()->set('laravel-crm.treg.token', 'test-treg-token');

    $schedule = app(\Illuminate\Console\Scheduling\Schedule::class);
    $event = collect($schedule->events())->first(
        fn ($e) => ($e->description ?? '') === 'laravelCrmDiscoverOpportunities'
    );

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 */6 * * *');

    $component = Livewire::test(OpportunitiesIndex::class)
        ->assertSee('Auto-Scan · Every 6h')
        ->assertDontSee('Auto-Scan · Every 2h')
        ->assertDontSee('Treg · Multi-Channel')
        ->assertDontSee('Open Web + HN + Reddit Mode')
        ->assertSee('Voice & Content DNA');

    expect($component->html())->not->toContain('Voice &amp;amp; Content DNA');
});

it('gates manual opportunity discoveries by subscription tier over a rolling 24-hour window', function () {
    \Illuminate\Support\Facades\Cache::flush();

    $user = $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    $subscription = \VentureDrake\LaravelCrm\Models\TeamSubscription::withoutGlobalScopes()->create([
        'external_id' => 'sub-opp-gate-1',
        'team_id' => $user->currentTeam?->id ?? $user->current_team_id,
        'user_id' => $user->id,
        'email' => $user->email,
        'provider' => 'whop',
        'tier' => 'ignition',
        'status' => 'active',
        'max_seats' => 2,
        'max_mailboxes' => 5,
        'max_linkedin_seats' => 1,
    ]);

    $discoverCalls = 0;
    $fakeDiscovery = new class($discoverCalls) extends \VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService
    {
        public function __construct(public int &$calls) {}

        public function discoverForWorkspace(\VentureDrake\LaravelCrm\Models\WorkspaceProfile $profile, ?string $query = null, int $maxPerSource = 5): \Illuminate\Support\Collection
        {
            $this->calls++;

            return collect();
        }

        public function lastSourceHealth(): array
        {
            return [];
        }
    };
    app()->instance(\VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService::class, $fakeDiscovery);

    $component = Livewire::test(OpportunitiesIndex::class)
        ->assertSee('5 of 5 remaining');

    for ($i = 0; $i < 5; $i++) {
        $component->call('discover');
    }

    expect($discoverCalls)->toBe(5);
    $component
        ->assertSee('0 of 5 remaining')
        ->assertSee('Daily Discovery Limit Reached')
        ->assertSee('Upgrade to Velocity');

    // 6th click within 24 hours is blocked without hitting discovery service
    $component->call('discover');
    expect($discoverCalls)->toBe(5);

    // Upgrading to Velocity (Tier 2: 25/24h) immediately unlocks more discoveries
    $subscription->update(['tier' => 'velocity']);
    $component->call('discover');
    expect($discoverCalls)->toBe(6);
    $component->assertSee('19 of 25 remaining');

    // Upgrading to Scale (Tier 3) grants unlimited discoveries
    $subscription->update(['tier' => 'scale']);
    $entitlements = app(\VentureDrake\LaravelCrm\Services\PlanEntitlementService::class);
    $scaleUsage = $entitlements->opportunityDiscoveryUsage($user);
    expect($scaleUsage['limit'])->toBeNull()
        ->and($scaleUsage['allowed'])->toBeTrue();

    // Rolling 24-hour window resets after 24 hours on Ignition
    $subscription->update(['tier' => 'ignition']);
    \Illuminate\Support\Carbon::setTestNow(now()->addHours(24)->addMinute());
    try {
        $resetUsage = $entitlements->opportunityDiscoveryUsage($user);
        expect($resetUsage['used'])->toBe(0)
            ->and($resetUsage['remaining'])->toBe(5)
            ->and($resetUsage['allowed'])->toBeTrue();
    } finally {
        \Illuminate\Support\Carbon::setTestNow();
    }
});
