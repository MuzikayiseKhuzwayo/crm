<?php

use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

it('achieves >= 80% precision and 0% vendor/consumer false positives on the 50-row historical benchmark', function () {
    $fixturePath = __DIR__.'/../Fixtures/opportunity_eval_benchmark_50.json';
    expect(file_exists($fixturePath))->toBeTrue();

    /** @var array<int, array<string, mixed>> $rows */
    $rows = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
    expect($rows)->toHaveCount(50);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Techfusion Automata',
        'business_summary' => 'Custom B2B AI workflow automation, WhatsApp/email speed-to-lead follow-up pipelines, and multichannel LinkedIn/email outbound systems for 10-250 employee companies.',
        'value_proposition' => 'Owned B2B workflow automation and outbound lead-generation systems that eliminate manual follow-up, RFQ/CRM keying, and slow enquiry response.',
        'icp_structured_json' => [
            'offer' => 'Custom B2B workflow automation, sales lead follow-up automation (WhatsApp, Outlook, email, CRM), and multichannel LinkedIn & email outbound systems',
            'pain_points' => [
                'manual sales lead follow-up',
                'slow enquiry response',
                'sending outbound linkedin and email campaigns',
                'automating critical B2B emails and CRM workflows',
            ],
            'target_audience' => 'Founders, CEOs, Managing Directors, COOs, and Heads of Operations/IT at 10-250 employee B2B companies',
        ],
    ]);

    // Offline deterministic AI stub (unconfigured -> tests deterministic buyer-role + lexical offer gate)
    $offlineAi = new class implements AiProviderInterface
    {
        public function name(): string
        {
            return 'offline-benchmark';
        }

        public function isConfigured(): bool
        {
            return false;
        }

        public function chat(array $messages, array $options = []): array
        {
            return ['content' => ''];
        }
    };

    $service = new OpportunityDiscoveryService(null, $offlineAi);

    $tp = 0;
    $fp = 0;
    $fn = 0;
    $fpByClass = [];

    foreach ($rows as $row) {
        $res = $service->evaluateCandidateForBenchmark($profile, [
            'platform' => $row['platform'],
            'author_name' => $row['author_name'],
            'title' => $row['title'],
            'snippet' => $row['snippet'],
            'matched_keyword' => $row['matched_keyword'],
        ]);

        $passed = (bool) ($res['passed'] ?? false);
        $shouldPass = (bool) $row['ground_truth_should_pass'];

        if ($passed && $shouldPass) {
            $tp++;
        } elseif ($passed && ! $shouldPass) {
            $fp++;
            $fpByClass[$row['ground_truth_class']][] = [
                'id' => $row['id'],
                'title' => $row['title'],
                'reason' => $res['offer_fit_reason'] ?? '',
            ];
        } elseif (! $passed && $shouldPass) {
            $fn++;
        }
    }

    $precision = ($tp + $fp) > 0 ? ($tp / ($tp + $fp)) : 0.0;
    $recall = ($tp + $fn) > 0 ? ($tp / ($tp + $fn)) : 0.0;

    expect($fpByClass)->toBe([])
        ->and($precision)->toBeGreaterThanOrEqual(0.80)
        ->and($recall)->toBeGreaterThanOrEqual(0.75);
});

it('hard-rejects Stage 1 AI responses where author_role is not buyer even if offer_fit_score is inflated', function () {
    $fakeAi = new class implements AiProviderInterface
    {
        public function name(): string
        {
            return 'fake-inflated-vendor';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function chat(array $messages, array $options = []): array
        {
            return [
                'content' => json_encode([
                    'author_role' => 'vendor_or_agency',
                    'extracted_need' => 'Agency discussing outbound pipeline leaks for their clients.',
                    'offer_fit_score' => 88,
                    'fit_verdict' => 'strong',
                    'offer_fit_reason' => 'Mentions outbound automation.',
                ]),
            ];
        }
    };

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $service = new OpportunityDiscoveryService(null, $fakeAi);
    $res = $service->evaluateCandidateForBenchmark($profile, [
        'platform' => 'linkedin',
        'author_name' => 'Agency Founder',
        'title' => 'Thoughts on outbound automation',
        'snippet' => 'Here is a reflection on outbound sequencing and CRM workflows.',
        'matched_keyword' => 'outbound automation',
    ]);

    expect($res['passed'])->toBeFalse()
        ->and($res['offer_fit_score'])->toBeLessThanOrEqual(15)
        ->and($res['fit_verdict'])->toBe('irrelevant')
        ->and($res['author_role'])->toBe('vendor_or_agency');
});
