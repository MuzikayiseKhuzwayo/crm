<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\OutreachPosts\OutreachBrandVoiceManager;
use VentureDrake\LaravelCrm\Livewire\OutreachPosts\OutreachPostBulkDraft;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Services\OutreachBrandVoiceService;
use VentureDrake\LaravelCrm\Services\OutreachPostBulkDrafterService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Brand Voice Admin',
        'email' => 'brand_voice_'.Str::random(6).'@example.com',
        'crm_access' => 1,
    ]);

    $this->actingAs($this->user);
});

it('pre-seeds canonical Dubstrata and Techfusion Automata brand voices and enforces IP-shield and anti-slop linting', function () {
    $service = new OutreachBrandVoiceService;

    $dubstrata = $service->getProfile(LinkedinCampaign::PERSONA_DUBSTRATA);
    expect($dubstrata['display_name'])->toBe('Dubstrata')
        ->and($dubstrata['positioning'])->toContain('Deribit DVOL')
        ->and($dubstrata['gold_examples'])->not->toBeEmpty()
        ->and($dubstrata['ip_shield_terms'])->toContain('forecast_horizon_attributions');

    $techfusion = $service->getProfile(LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA);
    expect($techfusion['display_name'])->toBe('Techfusion Automata')
        ->and($techfusion['positioning'])->toContain('5-Day Pilot Sprint')
        ->and($techfusion['gold_examples'])->not->toBeEmpty();

    $badDubstrata = $service->lintCopy(
        'Great synergy! Check public.forecast_horizon_attributions to optimize Sortino 1.71.',
        $dubstrata,
        LinkedinCampaign::PLATFORM_LINKEDIN
    );
    expect($badDubstrata['passed'])->toBeFalse()
        ->and($badDubstrata['violations'])->not->toBeEmpty()
        ->and($badDubstrata['warnings'])->not->toBeEmpty();

    $badTechfusionX = $service->lintCopy(
        'Check https://techfusion-alchemy.xyz right now for a game-changer.',
        $techfusion,
        LinkedinCampaign::PLATFORM_X
    );
    expect($badTechfusionX['passed'])->toBeFalse()
        ->and(implode(' ', $badTechfusionX['violations']))->toContain('External URL in root X post');

    $cleanDubstrata = $service->lintCopy(
        $dubstrata['gold_examples'][0],
        $dubstrata,
        LinkedinCampaign::PLATFORM_LINKEDIN
    );
    expect($cleanDubstrata['passed'])->toBeTrue();
});

it('mines and anonymizes CRM conversations, drafts via live LLM, and holds IP-violating posts as draft', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Dubstrata Quant Outbound',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/jane-quant',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
    ]);

    OutreachReplyDraft::create([
        'campaign_id' => $campaign->id,
        'recipient_id' => $recipient->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'inbound_message_hash' => hash('sha256', 'msg-1'),
        'inbound_text' => 'Hi from jane@quantfund.io — we think Polymarket volume is mostly wash trading, call +1 555 234 5678 or see https://quantfund.io',
        'intent' => OutreachReplyDraft::INTENT_OBJECTION,
        'draft_text' => 'Fair scepticism. Separating open directional carry stock from flat market-making turnover isolates real conviction.',
        'status' => OutreachReplyDraft::STATUS_EDITED_APPROVED,
    ]);

    LinkedinOutreachMessage::create([
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'direction' => LinkedinOutreachMessage::DIRECTION_INBOUND,
        'body_snippet' => 'How do you benchmark BTC binary contracts against Deribit options? Reach @desklead',
        'content_hash' => LinkedinOutreachMessage::computeContentHash('How do you benchmark BTC binary contracts against Deribit options? Reach @desklead'),
        'occurred_at' => now()->subDay(),
    ]);

    $drafter = new OutreachPostBulkDrafterService;
    $context = $drafter->gatherConversationSignals(LinkedinCampaign::PERSONA_DUBSTRATA, 30);

    expect($context['counts']['reply_drafts'])->toBe(1)
        ->and($context['counts']['inbound_messages'])->toBe(1)
        ->and($context['counts']['voice_samples'])->toBe(1);

    $combinedSignals = implode(' ', array_column($context['signals'], 'text'));
    expect($combinedSignals)->not->toContain('jane@quantfund.io')
        ->and($combinedSignals)->not->toContain('https://quantfund.io')
        ->and($combinedSignals)->not->toContain('@desklead')
        ->and($combinedSignals)->toContain('[email]');

    config()->set('laravel-crm.outreach_ai.provider', 'local_openai');
    config()->set('laravel-crm.outreach_ai.base_url', 'http://127.0.0.1:8080/v1');

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'posts' => [
                            [
                                'platform' => 'linkedin',
                                'angle' => 'Separating directional carry from flat market-making churn',
                                'source_signal' => 'Prospect objected that raw Polymarket volume is noisy.',
                                'title' => null,
                                'body' => "Headline prediction-market volume mixes directional conviction with flat market-making churn.\n\nSeparating open carry stock from zero-inventory turnover turns noisy books into a verifiable upstream thermometer.\n\nInspect the note at https://dubstrata.com.",
                                'thread_items' => [],
                            ],
                            [
                                'platform' => 'x',
                                'angle' => 'Leaked internal table test',
                                'source_signal' => 'Synthetic IP leak check.',
                                'title' => null,
                                'body' => 'We read forecast_horizon_attributions directly to build signals.',
                                'thread_items' => ['Inspect https://dubstrata.com'],
                            ],
                        ],
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $batch = $drafter->generateDraftBatch([
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'platforms' => ['linkedin', 'x'],
        'count' => 2,
    ]);

    expect($batch['source'])->toBe('live')
        ->and($batch['drafts'])->toHaveCount(2)
        ->and($batch['drafts'][0]['lint']['passed'])->toBeTrue()
        ->and($batch['drafts'][1]['lint']['passed'])->toBeFalse();

    $saved = $drafter->saveDraftsToQueue($batch['drafts'], [
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'account_key' => 'dubstrata-main',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'spacing_hours' => 12,
    ]);

    expect($saved['saved'])->toBe(2)
        ->and($saved['forced_to_draft'])->toBe(1);

    $posts = OutreachPost::orderBy('id')->get();
    expect($posts[0]->status)->toBe(OutreachPost::STATUS_SCHEDULED)
        ->and($posts[1]->status)->toBe(OutreachPost::STATUS_DRAFT);
});

it('renders bulk-draft and brand-voices routes and supports editing, gold examples, and saving to queue', function () {
    $this->withoutVite();

    $this->get(route('laravel-crm.outreach-posts.bulk-draft'))
        ->assertOk()
        ->assertSee('Bulk Draft from Conversations');

    $this->get(route('laravel-crm.outreach-posts.brand-voices'))
        ->assertOk()
        ->assertSee('Brand Voice Profiles');

    Livewire::test(OutreachBrandVoiceManager::class)
        ->set('brand_persona', LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA)
        ->set('display_name', 'Techfusion Automata Custom')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('is_customized', true)
        ->call('resetToDefaults')
        ->assertSet('is_customized', false)
        ->assertSet('display_name', 'Techfusion Automata');

    Http::fake([
        '*' => Http::response([], 503),
    ]);

    Livewire::test(OutreachPostBulkDraft::class)
        ->set('brand_persona', LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA)
        ->set('platforms', [LinkedinCampaign::PLATFORM_LINKEDIN, LinkedinCampaign::PLATFORM_X])
        ->set('count', 2)
        ->call('generate')
        ->assertHasNoErrors()
        ->assertSet('last_source', 'fallback')
        ->call('saveDraftAsGoldExample', 0)
        ->call('saveSelected')
        ->assertRedirect(route('laravel-crm.outreach-posts.index'));

    expect(OutreachPost::count())->toBe(2)
        ->and(OutreachPost::where('status', OutreachPost::STATUS_DRAFT)->count())->toBe(2);
});
