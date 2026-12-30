<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

beforeEach(function () {
    config()->set('laravel-crm.treg.token', '');
    config()->set('laravel-crm.opportunities.serper_api_key', 'serper_test_two_stage');
});

it('rejects off-offer high-intent posts in Stage 1 without calling Stage 2 and persists strong need-to-offer matches', function () {
    Http::fake([
        'google.serper.dev/*' => Http::response([
            'organic' => [
                [
                    'title' => 'Looking for a reliable plumber in Austin?',
                    'link' => 'https://www.linkedin.com/posts/jane-homeowner_plumber-activity-1111111111111111111-abcd',
                    'snippet' => 'Can anyone recommend a great residential plumber? Urgently looking for alternatives!',
                    'date' => '1 day ago',
                ],
                [
                    'title' => 'Cold email deliverability tanking across 12 inboxes',
                    'link' => 'https://www.linkedin.com/posts/alex-founder_outbound-activity-2222222222222222222-efgh',
                    'snippet' => 'Our B2B agency cold email campaigns keep landing in spam. Looking for an outreach tool with native warmup and CRM tracking.',
                    'date' => '2 days ago',
                ],
            ],
        ], 200),
    ]);

    $calls = [];
    $fakeAi = new class($calls) implements AiProviderInterface
    {
        public function __construct(public array &$calls) {}

        public function name(): string
        {
            return 'fake-two-stage';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function chat(array $messages, array $options = []): array
        {
            $this->calls[] = $messages;
            $system = (string) ($messages[0]['content'] ?? '');
            $user = (string) ($messages[1]['content'] ?? '');

            if (str_contains($system, 'Stage 1')) {
                if (str_contains(strtolower($user), 'plumber')) {
                    return [
                        'content' => json_encode([
                            'extracted_need' => 'Needs a local residential plumber in Austin.',
                            'offer_fit_score' => 14,
                            'fit_verdict' => 'irrelevant',
                            'offer_fit_reason' => 'Home plumbing has zero relation to B2B multichannel outreach and email warmup.',
                        ]),
                    ];
                }

                return [
                    'content' => json_encode([
                        'extracted_need' => 'Needs a B2B cold email outreach tool with native warmup and CRM tracking to fix spam placement.',
                        'offer_fit_score' => 91,
                        'fit_verdict' => 'strong',
                        'offer_fit_reason' => 'Directly matches our multichannel outreach, native warmup, and CRM offer.',
                    ]),
                ];
            }

            // Stage 2
            return [
                'content' => json_encode([
                    'type' => Opportunity::TYPE_HIGH_INTENT_DM,
                    'intent_score' => 88,
                    'intent_reason' => 'Agency founder actively shopping for an outreach + warmup platform.',
                    'ai_draft' => 'Fixing inbox placement starts with isolating domains and pacing sends alongside real warmup threads.',
                    'dm_draft' => 'Hey Alex, saw your agency is fighting spam placement across 12 inboxes. I built Alchemy to pair multichannel outreach with native warmup and CRM tracking. Want to take a look?',
                ]),
            ];
        }
    };

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'business_summary' => 'Multichannel B2B outreach engine with native email warmup and built-in CRM.',
        'icp_structured_json' => [
            'offer' => 'Automated multichannel outreach with native deliverability warmup and CRM',
            'pain_points' => ['cold email landing in spam', 'fragmented outbound CRM'],
            'target_audience' => 'B2B agencies and SaaS founders',
            'search_keywords' => ['cold email warmup'],
            'platform_weights' => [
                'linkedin' => 100,
                'facebook' => 0,
                'x' => 0,
                'hackernews' => 0,
                'instagram' => 0,
                'reddit' => 0,
            ],
        ],
    ]);

    $service = new OpportunityDiscoveryService(null, $fakeAi);
    $found = $service->withSearchOptions([
        'only_platform' => 'linkedin',
        'offer_context' => 'Focus on B2B agencies struggling with cold email deliverability',
    ])->discoverForWorkspace($profile, 'cold email warmup', 5);

    expect($found)->toHaveCount(1);

    // 3 AI calls total: Stage 1 (plumber -> rejected, NO Stage 2), Stage 1 (alex -> passed), Stage 2 (alex).
    expect($calls)->toHaveCount(3);
    expect((string) $calls[2][1]['content'])
        ->toContain('Stage 1 Extracted Need:')
        ->toContain('Focus on B2B agencies struggling with cold email deliverability');

    $opp = $found->first();
    // Composite score: round(0.55 * 91 + 0.45 * 88) = round(50.05 + 39.6) = 90
    expect($opp->offer_fit_score)->toBe(91)
        ->and($opp->intent_score)->toBe(90)
        ->and($opp->base_intent_score)->toBe(90)
        ->and($opp->extracted_need)->toContain('native warmup')
        ->and($opp->offer_fit_reason)->toContain('multichannel outreach');
});

it('caps final composite score by offer_fit_score + 10 so partial fits cannot masquerade as 85+ high intent', function () {
    expect(OpportunityDiscoveryService::computeCompositeMatchScore(63, 92))->toBe(73)
        ->and(OpportunityDiscoveryService::computeCompositeMatchScore(91, 88))->toBe(90)
        ->and(OpportunityDiscoveryService::computeCompositeMatchScore(87, 61))->toBe(75);
});

it('rejects unrelated recommendation questions even when AI is unconfigured', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');

    Http::fake([
        'google.serper.dev/*' => Http::response([
            'organic' => [
                [
                    'title' => 'Best dog walker app recommendation?',
                    'link' => 'https://www.linkedin.com/posts/pet-owner_dogs-activity-3333333333333333333-wxyz',
                    'snippet' => 'Looking for an alternative dog walking app? What do you use? Struggling to schedule walks.',
                    'date' => '1 day ago',
                ],
            ],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Alchemy',
        'business_summary' => 'Multichannel B2B outreach engine with native email warmup and built-in CRM.',
        'icp_structured_json' => [
            'search_keywords' => ['cold email warmup'],
            'platform_weights' => [
                'linkedin' => 100,
                'facebook' => 0,
                'x' => 0,
                'hackernews' => 0,
                'instagram' => 0,
                'reddit' => 0,
            ],
        ],
    ]);

    $found = app(OpportunityDiscoveryService::class)
        ->withSearchOptions(['only_platform' => 'linkedin'])
        ->discoverForWorkspace($profile, 'cold email warmup', 5);

    expect($found)->toHaveCount(0);
});
