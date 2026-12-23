<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

it('mines normal-user buyer comments from target IG handles and strips author, emoji, and promo noise', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_ig_2hop');
    config()->set('laravel-crm.treg.instagram_max_comment_calls_per_run', 5);
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', '');

    Http::fake([
        'https://treg.to/call/treg.google.serp.organic' => Http::response(['output' => ['results' => []]], 200),
        'https://treg.to/call/treg.instagram.user.posts' => Http::response([
            'output' => [
                'data' => [
                    'posts' => [
                        [
                            'shortcode' => 'POST_CREATOR_1',
                            'url' => 'https://www.instagram.com/p/POST_CREATOR_1/',
                            'username' => 'bigcreator',
                            'caption' => "Here's how we scaled outbound to 10M. Comment PLAYBOOK to get our guide!",
                            'comments_count' => 12,
                        ],
                    ],
                ],
            ],
        ], 200, ['X-Treg-Call-Id' => 'call_user_posts', 'X-Treg-Cost-Micro' => '900']),
        'https://treg.to/call/treg.instagram.post.comments' => Http::response([
            'output' => [
                'comments' => [
                    // 1. Post author self-reply -> MUST be stripped
                    [
                        'id' => 'c_author',
                        'username' => 'bigcreator',
                        'full_name' => 'Big Creator',
                        'text' => 'Make sure you check the link in my bio for the full breakdown!',
                    ],
                    // 2. Emoji-only / ultra-short -> MUST be stripped
                    [
                        'id' => 'c_emoji',
                        'username' => 'fan_one',
                        'text' => '🔥🔥🔥🙌 @friend',
                    ],
                    [
                        'id' => 'c_short',
                        'username' => 'fan_two',
                        'text' => 'So true bro!',
                    ],
                    // 3. Promo / spam comment -> MUST be stripped
                    [
                        'id' => 'c_promo',
                        'username' => 'random_marketer',
                        'text' => 'DM me for a free audit and check my bio to scale your leads!',
                    ],
                    // 4. Company/brand handle with promo pitch -> MUST be stripped
                    [
                        'id' => 'c_brand_promo',
                        'username' => 'acme_growth_agency',
                        'text' => 'Our team can grow your pipeline fast, reach out for our discount offer.',
                    ],
                    // 5. Genuine buyer question from normal user -> MUST be kept!
                    [
                        'id' => 'c_buyer_1',
                        'username' => 'sarah_ops',
                        'full_name' => 'Sarah Jenkins',
                        'text' => 'Does anyone recommend a good alternative to Smartlead? Our domains keep landing in spam.',
                    ],
                    // 6. Second genuine buyer pain comment -> MUST be kept with unique URL fragment!
                    [
                        'id' => 'c_buyer_2',
                        'username' => 'marcus_builds',
                        'full_name' => 'Marcus Lee',
                        'text' => 'Struggling with LinkedIn + cold email CRM tracking for our small agency, what do you use?',
                    ],
                ],
            ],
        ], 200, ['X-Treg-Call-Id' => 'call_post_comments', 'X-Treg-Cost-Micro' => '1100']),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'business_summary' => 'Multichannel outreach with native warmup and CRM.',
        'icp_structured_json' => [
            'search_keywords' => ['cold email warmup'],
            'instagram_target_handles' => ['@BigCreator', 'https://www.instagram.com/bigcreator/'],
            'platform_weights' => [
                'linkedin' => 0,
                'facebook' => 0,
                'x' => 0,
                'hackernews' => 0,
                'instagram' => 100,
                'reddit' => 0,
            ],
        ],
    ]);

    $service = app(OpportunityDiscoveryService::class);
    $found = $service->discoverForWorkspace($profile, null, 5);

    expect($found)->toHaveCount(2);

    $handles = $found->pluck('author_handle')->all();
    expect($handles)->toBe(['@sarah_ops', '@marcus_builds']);

    $first = $found->first();
    expect($first->platform)->toBe('instagram')
        ->and($first->author_name)->toBe('Sarah Jenkins')
        ->and($first->author_url)->toBe('https://www.instagram.com/sarah_ops/')
        ->and($first->source_url)->toBe('https://www.instagram.com/p/POST_CREATOR_1/#comment-c_buyer_1')
        ->and($first->title)->toContain('@bigcreator')
        ->and($first->snippet)->toContain('alternative to Smartlead')
        ->and($first->snippet)->toContain('Parent post by @bigcreator')
        ->and($first->matched_keyword)->toContain('@bigcreator')
        ->and($first->intent_score)->toBeGreaterThanOrEqual(80);

    Http::assertSent(fn ($req) => str_contains($req->url(), 'treg.instagram.user.posts')
        && ($req['username'] ?? null) === 'bigcreator');
    Http::assertSent(fn ($req) => str_contains($req->url(), 'treg.instagram.post.comments')
        && ($req['shortcode'] ?? null) === 'POST_CREATOR_1');
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'treg.instagram.hashtag.posts'));
});

it('falls back to hashtag posts for Hop 1 and mines comments instead of returning promotional post captions', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_ig_fallback');
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', '');

    Http::fake([
        'https://treg.to/call/treg.google.serp.organic' => Http::response(['output' => ['results' => []]], 200),
        'https://treg.to/call/treg.instagram.hashtag.posts' => Http::response([
            'output' => [
                'posts' => [
                    [
                        'shortcode' => 'PROMO_ONLY_POST',
                        'url' => 'https://www.instagram.com/p/PROMO_ONLY_POST/',
                        'username' => 'saas_brand_official',
                        'caption' => 'Looking for the best CRM? Try our tool today! Link in bio.',
                        'comments_count' => 2,
                    ],
                ],
            ],
        ], 200),
        'https://treg.to/call/treg.instagram.post.comments' => Http::response([
            'output' => [
                'comments' => [
                    [
                        'id' => 'c_only_emoji',
                        'username' => 'viewer_1',
                        'text' => '🔥🔥🔥',
                    ],
                    [
                        'id' => 'c_spam',
                        'username' => 'promo_bot',
                        'text' => 'Follow us and DM me for collab opportunities!',
                    ],
                ],
            ],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'icp_structured_json' => [
            'search_keywords' => ['cold email warmup'],
            'platform_weights' => [
                'linkedin' => 0,
                'facebook' => 0,
                'x' => 0,
                'hackernews' => 0,
                'instagram' => 100,
                'reddit' => 0,
            ],
        ],
    ]);

    $service = app(OpportunityDiscoveryService::class);
    $found = $service->discoverForWorkspace($profile, null, 5);

    // Must NOT return the promotional post caption directly when comments are all noise!
    expect($found)->toHaveCount(0);

    Http::assertSent(fn ($req) => str_contains($req->url(), 'treg.instagram.hashtag.posts'));
    Http::assertSent(fn ($req) => str_contains($req->url(), 'treg.instagram.post.comments')
        && ($req['shortcode'] ?? null) === 'PROMO_ONLY_POST');
});

it('enforces instagram_max_comment_calls_per_run cap and prioritizes posts with comments_count > 0', function () {
    config()->set('laravel-crm.treg.token', 'treg_tok_ig_cap');
    config()->set('laravel-crm.treg.instagram_max_comment_calls_per_run', 2);
    config()->set('laravel-crm.opportunities.serper_api_key', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', '');

    $commentShortcodesCalled = [];

    Http::fake([
        'https://treg.to/call/treg.google.serp.organic' => Http::response(['output' => ['results' => []]], 200),
        'https://treg.to/call/treg.instagram.user.posts' => Http::response([
            'data' => [
                'edges' => [
                    ['node' => ['shortcode' => 'ZERO_COMMENTS', 'username' => 'topcreator', 'caption' => 'Post 0', 'comments_count' => 0]],
                    ['node' => ['shortcode' => 'LOW_COMMENTS', 'username' => 'topcreator', 'caption' => 'Post 1', 'comments_count' => 3]],
                    ['node' => ['shortcode' => 'HIGH_COMMENTS_1', 'username' => 'topcreator', 'caption' => 'Post 2', 'comments_count' => 85]],
                    ['node' => ['shortcode' => 'HIGH_COMMENTS_2', 'username' => 'topcreator', 'caption' => 'Post 3', 'comments_count' => 42]],
                    ['node' => ['shortcode' => 'MID_COMMENTS', 'username' => 'topcreator', 'caption' => 'Post 4', 'comments_count' => 10]],
                ],
            ],
        ], 200),
        'https://treg.to/call/treg.instagram.post.comments' => function ($request) use (&$commentShortcodesCalled) {
            $code = (string) ($request['shortcode'] ?? '');
            $commentShortcodesCalled[] = $code;

            return Http::response([
                'output' => [
                    'comments' => [[
                        'id' => 'c_'.$code,
                        'username' => 'buyer_'.strtolower($code),
                        'text' => 'Looking for a reliable outbound automation CRM alternative, any recommendations?',
                    ]],
                ],
            ], 200);
        },
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'icp_structured_json' => [
            'search_keywords' => ['outbound CRM'],
            'instagram_target_handles' => ['topcreator'],
            'platform_weights' => [
                'linkedin' => 0,
                'facebook' => 0,
                'x' => 0,
                'hackernews' => 0,
                'instagram' => 100,
                'reddit' => 0,
            ],
        ],
    ]);

    $service = app(OpportunityDiscoveryService::class);
    $found = $service->discoverForWorkspace($profile, null, 5);

    expect($commentShortcodesCalled)->toBe(['HIGH_COMMENTS_1', 'HIGH_COMMENTS_2'])
        ->and($found)->toHaveCount(2);
});

it('saves and sanitizes target Instagram handles from OpportunitiesIndex targeting panel', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'icp_structured_json' => ['search_keywords' => ['outbound CRM']],
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->toggle('showTargetingPanel')
        ->set('icpKeywordsText', 'outbound CRM')
        ->set('instagramTargetHandlesText', "@Hormozi, hubspot\nhttps://www.instagram.com/apolloio/\n@hormozi")
        ->call('saveTargetingSettings')
        ->assertSet('instagramTargetHandlesText', "@hormozi\n@hubspot\n@apolloio");

    expect($profile->fresh()->resolvedInstagramTargetHandles())
        ->toBe(['hormozi', 'hubspot', 'apolloio']);
});
