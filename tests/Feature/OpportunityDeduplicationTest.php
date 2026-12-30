<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

beforeEach(function () {
    config()->set('laravel-crm.treg.token', '');
    config()->set('laravel-crm.opportunities.serper_api_key', 'serper_test_dedup');
});

it('canonicalizes equivalent LinkedIn, Reddit, X, and tracking-param URLs to the same source_hash', function () {
    $liFeed = 'https://www.linkedin.com/feed/update/urn:li:activity:7541092509402357760/';
    $liPost = 'https://www.linkedin.com/posts/muhammad-ahmed-tech_buildinpublic-activity-7541092509402357760-1a2W?utm_source=share';
    expect(Opportunity::hashFor($liFeed, 1))->toBe(Opportunity::hashFor($liPost, 1));

    $redditOld = 'https://old.reddit.com/r/sales/comments/abc123/looking_for_crm_tool/?utm_source=google&rdt=999';
    $redditWww = 'https://www.reddit.com/r/sales/comments/abc123/looking_for_crm_tool/';
    expect(Opportunity::hashFor($redditOld, 1))->toBe(Opportunity::hashFor($redditWww, 1));

    $xOld = 'https://twitter.com/founder/status/1900000000000000001?s=20';
    $xNew = 'https://x.com/founder/status/1900000000000000001';
    expect(Opportunity::hashFor($xOld, 1))->toBe(Opportunity::hashFor($xNew, 1));
});

it('prevents duplicate opportunities across LinkedIn URL variants, identical cross-posts, and soft-deleted rows', function () {
    Http::fake([
        'google.serper.dev/*' => Http::response([
            'organic' => [
                [
                    'title' => 'Looking for workflow automation for our sales team CRM',
                    'link' => 'https://www.linkedin.com/feed/update/urn:li:activity:7549999999999999999/',
                    'snippet' => 'We are looking for a B2B workflow automation system to automate our sales team follow-up and CRM intake.',
                    'date' => '1 day ago',
                ],
                [
                    'title' => 'Looking for workflow automation for our sales team CRM',
                    'link' => 'https://www.linkedin.com/posts/jane-ceo_workflow-activity-7549999999999999999-xyz1?utm_source=share',
                    'snippet' => 'We are looking for a B2B workflow automation system to automate our sales team follow-up and CRM intake.',
                    'date' => '1 day ago',
                ],
                [
                    'title' => 'Looking for workflow automation for our sales team CRM',
                    'link' => 'https://www.linkedin.com/feed/update/urn:li:activity:7549999999999999998/',
                    'snippet' => 'We are looking for a B2B workflow automation system to automate our sales team follow-up and CRM intake.',
                    'date' => '1 day ago',
                ],
            ],
        ], 200),
    ]);

    $fakeAi = new class implements AiProviderInterface
    {
        public function name(): string
        {
            return 'fake-dedup';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function chat(array $messages, array $options = []): array
        {
            $system = (string) ($messages[0]['content'] ?? '');
            if (str_contains($system, 'Stage 1')) {
                return [
                    'content' => json_encode([
                        'author_role' => 'buyer',
                        'extracted_need' => 'Needs workflow automation for sales team CRM intake.',
                        'offer_fit_score' => 92,
                        'fit_verdict' => 'strong',
                        'offer_fit_reason' => 'Direct Track A match.',
                    ]),
                ];
            }

            return [
                'content' => json_encode([
                    'type' => Opportunity::TYPE_HIGH_INTENT_DM,
                    'intent_score' => 88,
                    'intent_reason' => 'Active buyer requesting CRM workflow automation.',
                    'ai_draft' => 'Start by capturing enquiries into a single webhook before routing to your CRM.',
                    'dm_draft' => 'Hey, saw you are automating sales CRM intake. Want a 1-page flow breakdown?',
                ]),
            ];
        }
    };

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Techfusion Automata',
        'business_summary' => 'Custom B2B workflow automation and CRM follow-up systems.',
        'icp_structured_json' => [
            'search_keywords' => ['workflow automation CRM'],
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
    $firstRun = $service->withSearchOptions(['only_platform' => 'linkedin'])
        ->discoverForWorkspace($profile, 'workflow automation CRM', 5);

    expect($firstRun)->toHaveCount(1)
        ->and(Opportunity::withoutGlobalScopes()->count())->toBe(1);

    // Soft-delete the opportunity and re-run discovery: must NOT re-create it
    $firstRun->first()->delete();
    $secondRun = $service->withSearchOptions(['only_platform' => 'linkedin'])
        ->discoverForWorkspace($profile, 'workflow automation CRM', 5);

    expect($secondRun)->toHaveCount(0)
        ->and(Opportunity::withoutGlobalScopes()->withTrashed()->count())->toBe(1);
});
