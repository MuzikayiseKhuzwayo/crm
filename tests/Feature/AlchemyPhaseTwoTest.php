<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Onboarding\OnboardingWizard;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AlchemyAiContextBuilder;
use VentureDrake\LaravelCrm\Services\Onboarding\DomainCrawlService;
use VentureDrake\LaravelCrm\Services\Onboarding\IcpProfileService;

it('crawls a public domain, extracts Brand Kit colors, and summarizes business context', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_test');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_test');

    Http::fake([
        'https://acme-outbound.example*' => Http::response(
            '<html><head><title>Acme Outbound | B2B Pipeline Engine</title><meta name="description" content="Automated B2B revenue pipelines."><meta name="theme-color" content="#1d4ed8"></head><body><style>.btn{color:#ea580c;}</style><h1>Acme Outbound</h1><p>We help SaaS founders book demos.</p></body></html>',
            200
        ),
        'https://api.cloudflare.com/client/v4/accounts/acc_test/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'response' => json_encode([
                    'company_name' => 'Acme Outbound',
                    'business_summary' => 'Acme Outbound builds automated B2B outreach systems for SaaS founders.',
                    'value_proposition' => 'Book qualified SaaS demos without burning domain reputation.',
                ]),
            ],
        ], 200),
    ]);

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $updated = app(DomainCrawlService::class)->crawlAndEnrich($profile, 'https://www.acme-outbound.example/');

    expect($updated->domain)->toBe('acme-outbound.example')
        ->and($updated->crawl_status)->toBe('completed')
        ->and($updated->company_name)->toBe('Acme Outbound')
        ->and($updated->business_summary)->toContain('SaaS founders')
        ->and($updated->resolvedBrandKit()['primary_color'])->toBe('#1d4ed8')
        ->and($updated->resolvedBrandKit()['accent_color'])->toBe('#ea580c');
});

it('rejects private/localhost domains safely in DomainCrawlService', function () {
    $profile = WorkspaceProfile::forCurrentWorkspace();
    $updated = app(DomainCrawlService::class)->crawlAndEnrich($profile, 'http://localhost');

    expect($updated->crawl_status)->toBe('failed');
});

it('structures typed ICP input and feeds it into AlchemyAiContextBuilder', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');

    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'domain' => 'acme-outbound.example',
        'company_name' => 'Acme Outbound',
        'business_summary' => 'Automated B2B outbound.',
    ]);

    $updated = app(IcpProfileService::class)->process(
        $profile,
        'We target B2B SaaS Founders and VP Sales struggling with cold email deliverability and LinkedIn limits.'
    );

    expect($updated->icp_status)->toBe('completed')
        ->and($updated->icp_structured_json['summary'])->toContain('B2B SaaS Founders');

    $prompt = app(AlchemyAiContextBuilder::class)->buildSystemPrompt();
    expect($prompt)->toContain('acme-outbound.example')
        ->and($prompt)->toContain('B2B SaaS Founders');
});

it('walks through all 5 steps of OnboardingWizard and renders non-blocking Trustpilot CTA', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');

    Http::fake([
        'https://techfusion-alchemy.xyz*' => Http::response('<html><head><title>Alchemy</title><meta name="theme-color" content="#ff6b1a"></head><body>Multichannel outreach</body></html>', 200),
    ]);

    Livewire::test(OnboardingWizard::class)
        ->assertSee('Step 1 of 5')
        ->set('domain', 'techfusion-alchemy.xyz')
        ->set('themePreset', 'obsidian')
        ->call('saveDomainStep')
        ->assertSet('step', 2)
        ->set('icpText', 'B2B agency owners and SaaS founders scaling multichannel outbound.')
        ->call('saveIcpStep')
        ->assertSet('step', 3)
        ->set('channels.linkedin.enabled', true)
        ->set('channels.linkedin.handle', 'linkedin.com/in/muzikayise')
        ->set('channels.x.enabled', true)
        ->set('channels.x.handle', '@techfusion_ai')
        ->call('saveChannelsStep')
        ->assertSet('step', 4)
        ->assertSee('Leave a Review on Trustpilot')
        ->assertSee('Continue to Interactive Walkthrough')
        ->call('goToStep', 5)
        ->assertSet('step', 5)
        ->assertSee('Interactive App Walkthrough')
        ->call('finishOnboarding')
        ->assertRedirect(route('laravel-crm.dashboard'));

    $profile = WorkspaceProfile::forCurrentWorkspace();
    expect($profile->onboarding_completed_at)->not->toBeNull()
        ->and($profile->walkthrough_completed_at)->not->toBeNull();
});

it('injects Brand Kit CSS tokens into the shared brand-kit-styles partial', function () {
    $profile = WorkspaceProfile::forCurrentWorkspace();
    $profile->update([
        'company_name' => 'Techfusion Automata',
        'domain' => 'techfusion-alchemy.xyz',
        'brand_kit_json' => [
            'theme_preset' => 'obsidian',
            'primary_color' => '#112233',
            'accent_color' => '#ff6b1a',
            'brand_name' => 'Techfusion Automata',
        ],
    ]);

    $html = view('laravel-crm::partials.brand-kit-styles')->render();

    expect($html)->toContain('--alchemy-brand-primary: #112233;')
        ->and($html)->toContain('--alchemy-brand-accent: #ff6b1a;');
});
