<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Ai\CommentDraftingEngine;
use VentureDrake\LaravelCrm\Services\LinkedinMessageRenderer;
use VentureDrake\LaravelCrm\Services\Opportunities\HackerNewsOpportunityCampaignService;
use VentureDrake\LaravelCrm\Services\Opportunities\HnAuthorEnrichmentService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService;

function makeFakeHnDiscoveryService(): OpportunityDiscoveryService
{
    $ai = new class implements AiProviderInterface
    {
        public function chat(array $messages, array $options = []): array
        {
            return [
                'content' => '{"intent_score": 88, "type": "comment_post", "intent_reason": "Founder actively asking for solution"}',
                'model' => 'fake',
                'usage' => ['total_tokens' => 10],
            ];
        }

        public function isConfigured(): bool
        {
            return true;
        }
    };

    $drafter = new class extends CommentDraftingEngine
    {
        public function draft(
            WorkspaceProfile $profile,
            string $platform,
            string $postTitle,
            string $postBody,
            string $authorName = '',
            string $mode = 'helpful',
            string $size = 'medium',
            string $customAngle = ''
        ): array {
            return [
                'comment' => 'Technical peer insight grounded in production benchmarks.',
                'dm' => 'Quick follow-up note.',
                'mode' => $mode,
                'size' => $size,
            ];
        }
    };

    return new OpportunityDiscoveryService(null, $ai, $drafter);
}

it('AC-01: runs HN-only Algolia scoped discovery without calling Serper/Treg and filters by hn_types', function () {
    config()->set('laravel-crm.opportunities.serper_api_key', 'fake-serper-key');
    Cache::flush();

    Http::fake([
        'hn.algolia.com/api/v1/search_by_date*' => Http::response([
            'hits' => [
                [
                    'objectID' => '410001',
                    'title' => 'Ask HN: Best multi-tenant outbound CRM for dev tools?',
                    'story_text' => 'We need something with real warmup and reply tracking.',
                    'author' => 'devfounder',
                    'created_at_i' => now()->subHours(6)->timestamp,
                    'points' => 42,
                    'num_comments' => 14,
                    '_tags' => ['story', 'ask_hn'],
                ],
                [
                    'objectID' => '410002',
                    'title' => 'Show HN: Open-source Postgres queue monitor',
                    'url' => 'https://pgqueue.dev',
                    'story_text' => 'Built this over the weekend for our SaaS.',
                    'author' => 'pgbuilder',
                    'created_at_i' => now()->subHours(4)->timestamp,
                    'points' => 65,
                    'num_comments' => 19,
                    '_tags' => ['story', 'show_hn'],
                ],
                [
                    'objectID' => '410003',
                    'comment_text' => 'Random comment that should be excluded when only ask_hn and show_hn are enabled.',
                    'author' => 'commenter99',
                    'created_at_i' => now()->subHours(2)->timestamp,
                    '_tags' => ['comment'],
                ],
            ],
        ], 200),
        'hn.algolia.com/api/v1/users/*' => Http::response(['about' => ''], 200),
        'google.serper.dev/*' => Http::response(['error' => 'should never be called'], 500),
    ]);

    $profile = WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 1,
        'company_name' => 'Alchemy',
        'icp_structured_json' => ['keywords' => ['outbound crm']],
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'HN DevTools Founders',
        'query' => 'outbound crm',
        'platform' => OpportunitySearch::PLATFORM_HACKERNEWS,
        'hn_types' => ['ask_hn', 'show_hn'],
        'hn_trigger_mode' => OpportunitySearch::HN_TRIGGER_AFTER_COMMENT,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
    ]);

    $enrichment = new HnAuthorEnrichmentService(null, static fn (): array => ['93.184.216.34']);
    $service = new HackerNewsOpportunityCampaignService(makeFakeHnDiscoveryService(), $enrichment);

    $result = $service->runSearch($search, $profile, 5);

    expect($result['discovered'])->toBe(2);
    expect($result['enriched'])->toBe(2);
    expect($result['enrolled'])->toBe(0);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'google.serper.dev'));
    Http::assertSent(fn ($request) => str_contains($request->url(), 'hn.algolia.com/api/v1/search_by_date'));

    $showHnOpp = Opportunity::withoutGlobalScopes()->where('source_url', 'https://news.ycombinator.com/item?id=410002')->first();
    expect($showHnOpp)->not->toBeNull();
    expect($showHnOpp->metadata['hn_post_type'] ?? null)->toBe('show_hn');
    expect($showHnOpp->metadata['external_url'] ?? null)->toBe('https://pgqueue.dev');
});

it('AC-02: de-obfuscates HN bio emails, runs bounded 1-hop GitHub + public site enrichment, caches results, and blocks SSRF private URLs', function () {
    Cache::flush();

    $enrichment = new HnAuthorEnrichmentService(null, static fn (string $host): array => match ($host) {
        'acme-builder.dev' => ['93.184.216.34'],
        'internal.corp' => ['10.0.0.5'],
        default => [],
    });

    // SSRF guard checks
    expect($enrichment->isSafePublicUrl('http://127.0.0.1/admin'))->toBeFalse();
    expect($enrichment->isSafePublicUrl('http://169.254.169.254/latest/meta-data/'))->toBeFalse();
    expect($enrichment->isSafePublicUrl('http://10.0.0.5/secret'))->toBeFalse();
    expect($enrichment->isSafePublicUrl('http://localhost:8080/'))->toBeFalse();
    expect($enrichment->isSafePublicUrl('https://internal.corp/'))->toBeFalse();
    expect($enrichment->isSafePublicUrl('https://acme-builder.dev/'))->toBeTrue();

    Http::fake([
        'hn.algolia.com/api/v1/users/janebuilder' => Http::response([
            'username' => 'janebuilder',
            'about' => 'Founder at Acme. Email: jane [at] acme-builder [dot] dev. Code: https://github.com/janebuilder Site: https://acme-builder.dev',
        ], 200),
        'api.github.com/users/janebuilder' => Http::response([
            'name' => 'Jane Builder',
            'company' => '@AcmeLabs',
            'twitter_username' => 'janebuilds',
            'blog' => 'https://acme-builder.dev',
        ], 200),
        'acme-builder.dev*' => Http::response(
            '<html><head><meta name="author" content="Jane Builder"></head><body><a href="https://www.linkedin.com/in/jane-builder/">LinkedIn</a></body></html>',
            200
        ),
    ]);

    $first = $enrichment->enrichAuthor('janebuilder', null, 1);

    expect($first['email'])->toBe('jane@acme-builder.dev');
    expect($first['x_url'])->toBe('https://x.com/janebuilds');
    expect($first['linkedin_url'])->toBe('https://www.linkedin.com/in/jane-builder');
    expect($first['github_url'])->toBe('https://github.com/janebuilder');
    expect($first['display_name'])->toBe('Jane Builder');
    expect($first['sources'])->toContain('hn_bio', 'github_api', 'website_hop');

    // Second call hits 7-day username cache without re-fetching external HTTP endpoints
    Http::fake();
    $cached = $enrichment->enrichAuthor('janebuilder', null, 1);
    expect($cached['email'])->toBe('jane@acme-builder.dev');
    Http::assertNothingSent();
});

it('AC-03 & AC-04 & AC-05 & AC-06: enforces trigger gating, CRM deduplication, single-channel fallback waterfall, and truthful provenance rendering', function () {
    Cache::flush();

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'HN Outbound Builders',
        'query' => 'outbound deliverability',
        'platform' => OpportunitySearch::PLATFORM_HACKERNEWS,
        'hn_trigger_mode' => OpportunitySearch::HN_TRIGGER_AFTER_COMMENT,
        'hn_types' => ['ask_hn', 'show_hn'],
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
        'connect_note_template' => 'happy to share our internal warmup benchmark.',
    ]);

    $service = app(HackerNewsOpportunityCampaignService::class);
    $emailCampaign = $service->createCampaignForSearch($search);

    expect($emailCampaign->platform)->toBe(LinkedinCampaign::PLATFORM_EMAIL);
    expect($emailCampaign->priority)->toBe(10);
    expect($emailCampaign->sequence_steps[0]['action'])->toBe('send_email');

    $linkedinCampaign = LinkedinCampaign::create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 1,
        'name' => 'HN LinkedIn Fallback',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'delay_hours' => 0]],
    ]);

    $xCampaign = LinkedinCampaign::create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 1,
        'name' => 'HN X Fallback',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'dm', 'delay_hours' => 0]],
    ]);

    $service->bindFallbackCampaign($search, LinkedinCampaign::PLATFORM_LINKEDIN, $linkedinCampaign->id);
    $service->bindFallbackCampaign($search, LinkedinCampaign::PLATFORM_X, $xCampaign->id);
    $search->refresh();

    // Pre-existing CRM Lead with email matching author #1 (AC-03 dedupe)
    $existingPerson = Person::create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 1,
        'first_name' => 'Alex',
        'last_name' => 'Founder',
    ]);
    Email::create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 1,
        'address' => 'alex@existing-saas.io',
        'primary' => true,
        'subscribed' => true,
        'emailable_type' => Person::class,
        'emailable_id' => $existingPerson->id,
    ]);
    $existingLead = Lead::create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 1,
        'person_id' => $existingPerson->id,
        'title' => 'Alex Founder — Existing CRM Lead',
    ]);

    // Author #1 has Email + LinkedIn + X -> should enroll ONLY in Email (priority #1) and reuse $existingLead
    $opp1 = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-hn-1',
        'team_id' => 1,
        'opportunity_search_id' => $search->id,
        'platform' => 'hackernews',
        'source_provider' => 'hn_algolia',
        'source_url' => 'https://news.ycombinator.com/item?id=500001',
        'source_hash' => Opportunity::hashFor('https://news.ycombinator.com/item?id=500001', 1),
        'author_name' => 'alexhn',
        'author_handle' => 'alexhn',
        'title' => 'Ask HN: How are you handling cold email warmup in 2026?',
        'snippet' => 'Looking for technical options.',
        'intent_score' => 90,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(5),
        'discovered_at' => now(),
        'metadata' => ['hn_post_type' => 'ask_hn'],
        'author_enrichment_json' => [
            'username' => 'alexhn',
            'display_name' => 'Alex Founder',
            'email' => 'alex@existing-saas.io',
            'linkedin_url' => 'https://www.linkedin.com/in/alex-founder',
            'x_url' => 'https://x.com/alexfounder',
            'matched_lead_id' => $existingLead->id,
            'matched_person_id' => $existingPerson->id,
        ],
        'author_enriched_at' => now(),
    ]);

    // AC-04: Before commenting, on_discovery call is gated by after_comment
    $blocked = $service->enrollOpportunity($opp1, $search, OpportunitySearch::HN_TRIGGER_ON_DISCOVERY);
    expect($blocked['status'])->toBe('awaiting_comment');

    // Now mark acted (human commented on HN) -> enrolls in Email ONLY
    $opp1->update([
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now(),
        'comment_url' => 'https://news.ycombinator.com/item?id=500099',
    ]);

    $enrolled1 = $service->handleCommentActed($opp1->fresh());
    expect($enrolled1['status'])->toBe('enrolled');
    expect($enrolled1['channel'])->toBe(LinkedinCampaign::PLATFORM_EMAIL);
    expect($enrolled1['lead_id'])->toBe($existingLead->id);

    // Verify single-channel only: 1 Email recipient, 0 LinkedIn, 0 X
    expect(LinkedinCampaignRecipient::withoutGlobalScopes()->where('linkedin_campaign_id', $emailCampaign->id)->count())->toBe(1);
    expect(LinkedinCampaignRecipient::withoutGlobalScopes()->where('linkedin_campaign_id', $linkedinCampaign->id)->count())->toBe(0);
    expect(LinkedinCampaignRecipient::withoutGlobalScopes()->where('linkedin_campaign_id', $xCampaign->id)->count())->toBe(0);

    // AC-06: Verify truthful provenance rendering via LinkedinMessageRenderer
    $recipient1 = LinkedinCampaignRecipient::withoutGlobalScopes()->find($enrolled1['recipient_id']);
    $renderer = app(LinkedinMessageRenderer::class);
    $vars1 = $renderer->extractVariables($recipient1);
    $renderedBody = $renderer->renderBody($emailCampaign->sequence_steps[0]['body'], $vars1)['body'];

    expect($vars1['hn_username'])->toBe('alexhn');
    expect($vars1['hn_comment_url'])->toBe('https://news.ycombinator.com/item?id=500099');
    expect($renderedBody)->toContain('Just replied on your Ask HN thread about How are you handling cold email warmup in 2026');
    expect($renderedBody)->toContain('happy to share our internal warmup benchmark.');

    // Duplicate thread by same author -> skipped as duplicate, does NOT spill into LinkedIn or X
    $opp1Dup = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-hn-1-dup',
        'team_id' => 1,
        'opportunity_search_id' => $search->id,
        'platform' => 'hackernews',
        'source_provider' => 'hn_algolia',
        'source_url' => 'https://news.ycombinator.com/item?id=500002',
        'source_hash' => Opportunity::hashFor('https://news.ycombinator.com/item?id=500002', 1),
        'author_name' => 'alexhn',
        'author_handle' => 'alexhn',
        'title' => 'Ask HN: Follow-up DNS guard question',
        'snippet' => 'Still debugging DMARC.',
        'intent_score' => 86,
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now(),
        'posted_at' => now()->subHours(2),
        'discovered_at' => now(),
        'author_enrichment_json' => [
            'username' => 'alexhn',
            'display_name' => 'Alex Founder',
            'email' => 'alex@existing-saas.io',
            'linkedin_url' => 'https://www.linkedin.com/in/alex-founder',
            'x_url' => 'https://x.com/alexfounder',
            'matched_lead_id' => $existingLead->id,
            'matched_person_id' => $existingPerson->id,
        ],
        'author_enriched_at' => now(),
    ]);

    $dupRes = $service->handleCommentActed($opp1Dup);
    expect($dupRes['status'])->toBe('duplicate');
    expect(LinkedinCampaignRecipient::withoutGlobalScopes()->where('linkedin_campaign_id', $linkedinCampaign->id)->count())->toBe(0);
    expect(LinkedinCampaignRecipient::withoutGlobalScopes()->where('linkedin_campaign_id', $xCampaign->id)->count())->toBe(0);

    // Author #2 has ONLY X handle -> waterfall falls back cleanly to X campaign
    $opp2 = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-hn-2',
        'team_id' => 1,
        'opportunity_search_id' => $search->id,
        'platform' => 'hackernews',
        'source_provider' => 'hn_algolia',
        'source_url' => 'https://news.ycombinator.com/item?id=500003',
        'source_hash' => Opportunity::hashFor('https://news.ycombinator.com/item?id=500003', 1),
        'author_name' => 'xonlydev',
        'author_handle' => 'xonlydev',
        'title' => 'Show HN: Lightweight SMTP relay in Go',
        'snippet' => 'Built a tiny relay.',
        'intent_score' => 84,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(3),
        'discovered_at' => now(),
        'metadata' => ['hn_post_type' => 'show_hn'],
        'author_enrichment_json' => [
            'username' => 'xonlydev',
            'display_name' => 'Sam X',
            'email' => null,
            'linkedin_url' => null,
            'x_url' => 'https://x.com/samxdev',
        ],
        'author_enriched_at' => now(),
    ]);

    // Switch search to on_discovery and verify truthful Show HN opener (never fabricates a comment)
    $search->update(['hn_trigger_mode' => OpportunitySearch::HN_TRIGGER_ON_DISCOVERY]);
    $enrolled2 = $service->enrollOpportunity($opp2, $search->fresh(), OpportunitySearch::HN_TRIGGER_ON_DISCOVERY);
    expect($enrolled2['status'])->toBe('enrolled');
    expect($enrolled2['channel'])->toBe(LinkedinCampaign::PLATFORM_X);

    $recipient2 = LinkedinCampaignRecipient::withoutGlobalScopes()->find($enrolled2['recipient_id']);
    $vars2 = $renderer->extractVariables($recipient2);
    expect($vars2['post_context_opener'])->toStartWith('Saw your Show HN post about Lightweight SMTP relay in Go');
    expect($vars2['post_context_opener'])->not->toContain('replied');
});

it('AC-04 (after_reply): triggers cross-channel enrollment when OpportunityReplyTrackerService detects an HN reply', function () {
    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'HN Reply-Gated Search',
        'query' => 'postgres queue',
        'platform' => OpportunitySearch::PLATFORM_HACKERNEWS,
        'hn_trigger_mode' => OpportunitySearch::HN_TRIGGER_AFTER_REPLY,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
    ]);

    $service = app(HackerNewsOpportunityCampaignService::class);
    $emailCampaign = $service->createCampaignForSearch($search);

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-hn-reply-1',
        'team_id' => 1,
        'opportunity_search_id' => $search->id,
        'platform' => 'hackernews',
        'source_provider' => 'hn_algolia',
        'source_url' => 'https://news.ycombinator.com/item?id=600001',
        'source_hash' => Opportunity::hashFor('https://news.ycombinator.com/item?id=600001', 1),
        'author_name' => 'replyfounder',
        'author_handle' => 'replyfounder',
        'title' => 'Ask HN: Postgres job queue trade-offs?',
        'snippet' => 'Debating SKIP LOCKED vs Redis.',
        'intent_score' => 92,
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subHour(),
        'comment_url' => 'https://news.ycombinator.com/item?id=600010',
        'posted_at' => now()->subHours(4),
        'discovered_at' => now()->subHours(2),
        'metadata' => ['hn_post_type' => 'ask_hn'],
        'author_enrichment_json' => [
            'username' => 'replyfounder',
            'display_name' => 'Pat Queue',
            'email' => 'pat@queuedb.io',
        ],
        'author_enriched_at' => now(),
    ]);

    // Acting alone does NOT enroll when mode is after_reply
    expect($service->handleCommentActed($opp)['status'])->toBe('deferred_until_reply');

    Http::fake([
        'hn.algolia.com/api/v1/items/600001' => Http::response([
            'id' => 600001,
            'points' => 30,
            'created_at_i' => now()->subHours(4)->timestamp,
            'children' => [
                [
                    'id' => 600010,
                    'author' => 'our_hn_account',
                    'text' => 'Use SKIP LOCKED with a dedicated heartbeat index.',
                    'created_at_i' => now()->subHour()->timestamp,
                    'children' => [
                        [
                            'id' => 600011,
                            'author' => 'replyfounder',
                            'text' => 'Super helpful, do you have a benchmark write-up?',
                            'created_at_i' => now()->subMinutes(10)->timestamp,
                            'children' => [],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    $replyRes = app(OpportunityReplyTrackerService::class)->checkOpportunityReplies($opp);
    expect($replyRes['new_replies'])->toBe(1);

    $opp->refresh();
    expect($opp->cross_channel_enrolled_at)->not->toBeNull();
    expect($opp->cross_channel_platform)->toBe(LinkedinCampaign::PLATFORM_EMAIL);

    $recipient = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $emailCampaign->id)
        ->first();

    expect($recipient)->not->toBeNull();
    expect($recipient->metadata['post_context_opener'] ?? '')->toStartWith('Thanks for replying on your Ask HN thread about');
});
