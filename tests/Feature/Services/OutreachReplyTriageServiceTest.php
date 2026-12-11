<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\ProcessInboundOutreachReplyJob;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\LinkedinCampaignCreate;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\LinkedinCampaignEdit;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;

beforeEach(function () {
    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'timeout_seconds' => 10,
        'reply_autonomy_mode' => 'hitl',
        'reply_confidence_threshold' => 0.88,
        'reply_autonomy_unlock_rate' => 0.95,
        'reply_booking_url' => 'https://cal.com/techfusion/15min',
        'reply_knowledge_snippet' => 'Techfusion Automata builds sovereign B2B AI pipelines deployed on client infrastructure.',
    ]);

    config()->set('laravel-crm.agent.telegram_bot_token', 'test-bot-token');
    config()->set('laravel-crm.agent.telegram_admin_chat_id', '999999');
});

function createTriageFixture(array $campaignOverrides = [], array $recipientOverrides = []): array
{
    $person = Person::create([
        'first_name' => 'Lakshaya',
        'last_name' => 'Patel',
    ]);

    $lead = Lead::create([
        'title' => 'Numida - Head of B2B',
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'description' => 'Expanding B2B working capital in East Africa.',
    ]);

    $campaign = LinkedinCampaign::create(array_merge([
        'name' => 'Numida B2B Outreach',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'template' => 'Hi {{first_name}}'],
            ['step' => 2, 'action' => 'dm', 'template' => 'Following up on sovereign AI GTM.'],
        ],
    ], $campaignOverrides));

    $recipient = LinkedinCampaignRecipient::create(array_merge([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/lakshaya-patel/',
        'profile_url' => 'https://www.linkedin.com/in/lakshaya-patel/',
        'normalized_handle' => 'lakshaya-patel',
        'normalized_linkedin_slug' => 'lakshaya-patel',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'replied_at' => now(),
    ], $recipientOverrides));

    LinkedinOutreachMessage::create([
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'direction' => LinkedinOutreachMessage::DIRECTION_OUTBOUND,
        'source' => LinkedinOutreachMessage::SOURCE_WORKER,
        'step' => 2,
        'body_snippet' => 'Hey Lakshaya, saw Numida expanding into B2B — open to a quick 15-min look at our self-hosted GTM harness?',
        'content_hash' => LinkedinOutreachMessage::computeContentHash('Hey Lakshaya, saw Numida expanding into B2B'),
        'occurred_at' => now()->subHours(3),
    ]);

    return compact('person', 'lead', 'campaign', 'recipient');
}

test('triages INTERESTED reply in HITL mode, persists OutreachReplyDraft, sends Telegram card with inline buttons, and is idempotent', function () {
    $fixture = createTriageFixture();
    $telegramPayloads = [];

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => "<think>Prospect wants to chat.</think>\n".json_encode([
                        'intent' => 'INTERESTED',
                        'confidence' => 0.94,
                        'requires_escalation' => false,
                        'escalation_reason' => null,
                        'draft_text' => 'Awesome Lakshaya — grab any 15-min slot here: https://cal.com/techfusion/15min',
                    ]),
                ],
            ]],
        ], 200),
        'https://api.telegram.org/*' => function ($request) use (&$telegramPayloads) {
            $telegramPayloads[] = $request->data();

            return Http::response(['ok' => true, 'result' => ['message_id' => 42]], 200);
        },
    ]);

    $service = app(OutreachReplyTriageService::class);
    $draft = $service->triageInboundReply($fixture['recipient'], 'Sounds interesting, let us chat next week!');

    expect($draft)->toBeInstanceOf(OutreachReplyDraft::class)
        ->and($draft->intent)->toBe(OutreachReplyDraft::INTENT_INTERESTED)
        ->and($draft->confidence)->toBe(0.94)
        ->and($draft->requires_escalation)->toBeFalse()
        ->and($draft->status)->toBe(OutreachReplyDraft::STATUS_PENDING_HITL)
        ->and($draft->draft_text)->toContain('https://cal.com/techfusion/15min')
        ->and($draft->model_used)->toBe('Qwen3-4B-Instruct-2507-Q4_0');

    expect($telegramPayloads)->toHaveCount(1);
    $buttons = $telegramPayloads[0]['reply_markup']['inline_keyboard'][0] ?? [];
    $callbackData = array_column($buttons, 'callback_data');
    expect($callbackData)->toContain("reply_draft:approve:{$draft->id}")
        ->and($callbackData)->toContain("reply_draft:escalate:{$draft->id}")
        ->and($callbackData)->toContain("reply_draft:discard:{$draft->id}");

    // Idempotency: calling again with same inbound text returns the existing draft without extra LLM or Telegram calls.
    $duplicate = $service->triageInboundReply($fixture['recipient'], 'Sounds interesting, let us chat next week!');
    expect($duplicate->id)->toBe($draft->id)
        ->and(OutreachReplyDraft::count())->toBe(1)
        ->and($telegramPayloads)->toHaveCount(1);
});

test('handles all 6 intents and immediately suppresses recipient with zero draft on UNSUBSCRIBE', function () {
    $intents = [
        ['intent' => 'INTERESTED', 'text' => 'Yes, send me your calendar link.'],
        ['intent' => 'QUESTION', 'text' => 'Does it run on our own VPC?'],
        ['intent' => 'OBJECTION', 'text' => 'We already have an SDR team doing this.'],
        ['intent' => 'REFERRAL', 'text' => 'You should speak to our VP Sales, Jane.'],
        ['intent' => 'OOO', 'text' => 'Out of office until Monday, back next week.'],
    ];

    $sequence = Http::fakeSequence('http://127.0.0.1:8080/v1/chat/completions');
    foreach ($intents as $case) {
        $sequence->push([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'intent' => $case['intent'],
                        'confidence' => 0.92,
                        'requires_escalation' => false,
                        'draft_text' => "Draft reply for {$case['intent']}",
                    ]),
                ],
            ]],
        ], 200);
    }
    $sequence->push([
        'choices' => [[
            'message' => [
                'content' => json_encode([
                    'intent' => 'UNSUBSCRIBE',
                    'confidence' => 0.99,
                    'requires_escalation' => false,
                    'draft_text' => 'Sorry to bother you!',
                ]),
            ],
        ]],
    ], 200);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    foreach ($intents as $idx => $case) {
        $fixture = createTriageFixture([], [
            'linkedin_url' => "https://www.linkedin.com/in/prospect-{$idx}/",
            'profile_url' => "https://www.linkedin.com/in/prospect-{$idx}/",
            'normalized_handle' => "prospect-{$idx}",
            'normalized_linkedin_slug' => "prospect-{$idx}",
        ]);

        $draft = app(OutreachReplyTriageService::class)->triageInboundReply($fixture['recipient'], $case['text']);
        expect($draft->intent)->toBe($case['intent'])
            ->and($draft->draft_text)->toBe("Draft reply for {$case['intent']}")
            ->and($draft->status)->toBe(OutreachReplyDraft::STATUS_PENDING_HITL);
    }

    // 6th intent: UNSUBSCRIBE -> suppresses recipient immediately, zero reply drafted
    $unsubFixture = createTriageFixture([], [
        'linkedin_url' => 'https://www.linkedin.com/in/unsub-user/',
        'profile_url' => 'https://www.linkedin.com/in/unsub-user/',
        'normalized_handle' => 'unsub-user',
        'normalized_linkedin_slug' => 'unsub-user',
    ]);

    $unsubDraft = app(OutreachReplyTriageService::class)->triageInboundReply(
        $unsubFixture['recipient'],
        'Please unsubscribe me and do not contact me again.'
    );

    $unsubFixture['recipient']->refresh();
    $unsubFixture['lead']->refresh();

    expect($unsubDraft->intent)->toBe(OutreachReplyDraft::INTENT_UNSUBSCRIBE)
        ->and($unsubDraft->draft_text)->toBeNull()
        ->and($unsubDraft->status)->toBe(OutreachReplyDraft::STATUS_DISCARDED)
        ->and($unsubFixture['recipient']->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($unsubFixture['recipient']->last_error_code)->toBe('unsubscribed')
        ->and($unsubFixture['lead']->relay_status)->toBe('disqualified')
        ->and(LinkedinOutreachEvent::where('linkedin_campaign_recipient_id', $unsubFixture['recipient']->id)
            ->where('action', LinkedinOutreachEvent::ACTION_SKIPPED)->exists())->toBeTrue();
});

test('enforces deterministic escalation guardrails for custom pricing, legal/contract, angry sentiment, and low confidence', function () {
    $cases = [
        'custom_pricing' => ['text' => 'Can you send custom pricing and a volume discount?', 'confidence' => 0.96],
        'legal_contract' => ['text' => 'Before anything else, legal needs to review your NDA and MSA contract.', 'confidence' => 0.95],
        'angry_sentiment' => ['text' => 'Stop spamming me, this looks like a scam and I will report you.', 'confidence' => 0.97],
        'low_confidence' => ['text' => 'Maybe sometime later, not sure what you mean.', 'confidence' => 0.72],
    ];

    $sequence = Http::fakeSequence('http://127.0.0.1:8080/v1/chat/completions');
    foreach ($cases as $case) {
        $sequence->push([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'intent' => 'QUESTION',
                        'confidence' => $case['confidence'],
                        'requires_escalation' => false,
                        'draft_text' => 'Sure, happy to discuss!',
                    ]),
                ],
            ]],
        ], 200);
    }

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    // Even in autonomous mode, these guardrails MUST force escalation and NEVER auto-queue.
    config()->set('laravel-crm.outreach_ai.reply_autonomy_mode', 'autonomous');

    foreach ($cases as $key => $case) {
        $fixture = createTriageFixture([], [
            'linkedin_url' => "https://www.linkedin.com/in/guardrail-{$key}/",
            'profile_url' => "https://www.linkedin.com/in/guardrail-{$key}/",
            'normalized_handle' => "guardrail-{$key}",
            'normalized_linkedin_slug' => "guardrail-{$key}",
        ]);

        $draft = app(OutreachReplyTriageService::class)->triageInboundReply($fixture['recipient'], $case['text']);

        expect($draft->requires_escalation)->toBeTrue("Expected escalation for {$key}")
            ->and($draft->status)->toBe(OutreachReplyDraft::STATUS_ESCALATED)
            ->and($draft->approval_outcome)->toBe(OutreachReplyDraft::STATUS_ESCALATED)
            ->and($draft->isQueuedForSend())->toBeFalse();
    }
});

test('autonomous mode stays in HITL until the 95% unedited approval-rate threshold is unlocked', function () {
    config()->set('laravel-crm.outreach_ai.reply_autonomy_mode', 'autonomous');
    $telegramPayloads = [];

    $fixture = createTriageFixture();
    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'intent' => 'QUESTION',
                        'confidence' => 0.96,
                        'requires_escalation' => false,
                        'draft_text' => 'Yes — it deploys directly on your own VPC with zero data leaving your servers.',
                    ]),
                ],
            ]],
        ], 200),
        'https://api.telegram.org/*' => function ($request) use (&$telegramPayloads) {
            $telegramPayloads[] = $request->data();

            return Http::response(['ok' => true], 200);
        },
    ]);

    // Zero prior approvals => autonomy_unlocked is false => must route to HITL, not auto-queue.
    $draft = app(OutreachReplyTriageService::class)->triageInboundReply(
        $fixture['recipient'],
        'Does your AI run on our own servers?'
    );

    expect($draft->status)->toBe(OutreachReplyDraft::STATUS_PENDING_HITL)
        ->and($draft->approved_at)->toBeNull()
        ->and($draft->isQueuedForSend())->toBeFalse()
        ->and($telegramPayloads)->toHaveCount(1)
        ->and($telegramPayloads[0])->toHaveKey('reply_markup');
});

test('autonomous mode auto-queues safe high-confidence intents once unlocked and gates OBJECTION to HITL', function () {
    config()->set('laravel-crm.outreach_ai.reply_autonomy_mode', 'autonomous');
    $telegramPayloads = [];

    $safeFixture = createTriageFixture();

    // Unlock the 95% approval-rate gate with 19 approved + 1 edited_approved (95.0%).
    for ($i = 0; $i < 19; $i++) {
        OutreachReplyDraft::create([
            'team_id' => $safeFixture['recipient']->team_id,
            'recipient_id' => $safeFixture['recipient']->id,
            'campaign_id' => $safeFixture['campaign']->id,
            'platform' => 'linkedin',
            'inbound_message_hash' => hash('sha256', "seed-approved-{$i}"),
            'inbound_text' => "Seed inbound {$i}",
            'intent' => OutreachReplyDraft::INTENT_QUESTION,
            'confidence' => 0.95,
            'draft_text' => "Seed draft {$i}",
            'status' => OutreachReplyDraft::STATUS_SENT,
            'approval_outcome' => OutreachReplyDraft::STATUS_APPROVED,
        ]);
    }
    OutreachReplyDraft::create([
        'team_id' => $safeFixture['recipient']->team_id,
        'recipient_id' => $safeFixture['recipient']->id,
        'campaign_id' => $safeFixture['campaign']->id,
        'platform' => 'linkedin',
        'inbound_message_hash' => hash('sha256', 'seed-edited-0'),
        'inbound_text' => 'Seed edited inbound',
        'intent' => OutreachReplyDraft::INTENT_QUESTION,
        'confidence' => 0.92,
        'draft_text' => 'Seed edited draft',
        'status' => OutreachReplyDraft::STATUS_SENT,
        'approval_outcome' => OutreachReplyDraft::STATUS_EDITED_APPROVED,
    ]);

    $sequence = Http::fakeSequence('http://127.0.0.1:8080/v1/chat/completions');
    $sequence->push([
        'choices' => [[
            'message' => [
                'content' => json_encode([
                    'intent' => 'QUESTION',
                    'confidence' => 0.93,
                    'requires_escalation' => false,
                    'draft_text' => 'Yes — it deploys directly on your own VPC with zero data leaving your servers.',
                ]),
            ],
        ]],
    ], 200);
    $sequence->push([
        'choices' => [[
            'message' => [
                'content' => json_encode([
                    'intent' => 'OBJECTION',
                    'confidence' => 0.95,
                    'requires_escalation' => false,
                    'draft_text' => 'Totally fair — most teams we work with keep their SDRs and use this for research.',
                ]),
            ],
        ]],
    ], 200);

    Http::fake([
        'https://api.telegram.org/*' => function ($request) use (&$telegramPayloads) {
            $telegramPayloads[] = $request->data();

            return Http::response(['ok' => true], 200);
        },
    ]);

    $safeDraft = app(OutreachReplyTriageService::class)->triageInboundReply(
        $safeFixture['recipient'],
        'Does your AI run on our own servers?'
    );

    expect($safeDraft->status)->toBe(OutreachReplyDraft::STATUS_AUTO_QUEUED)
        ->and($safeDraft->approved_at)->not->toBeNull()
        ->and($safeDraft->isQueuedForSend())->toBeTrue()
        ->and($telegramPayloads)->toHaveCount(1)
        ->and($telegramPayloads[0]['text'])->toContain('Auto-Queued')
        ->and($telegramPayloads[0])->not->toHaveKey('reply_markup');

    // OBJECTION in autonomous mode must still route to HITL (never auto-queued)
    $objectionFixture = createTriageFixture([], [
        'linkedin_url' => 'https://www.linkedin.com/in/objection-lead/',
        'profile_url' => 'https://www.linkedin.com/in/objection-lead/',
        'normalized_handle' => 'objection-lead',
        'normalized_linkedin_slug' => 'objection-lead',
    ]);

    $objectionDraft = app(OutreachReplyTriageService::class)->triageInboundReply(
        $objectionFixture['recipient'],
        'We already have two SDRs handling outbound.'
    );

    expect($objectionDraft->intent)->toBe(OutreachReplyDraft::INTENT_OBJECTION)
        ->and($objectionDraft->status)->toBe(OutreachReplyDraft::STATUS_PENDING_HITL)
        ->and($objectionDraft->isQueuedForSend())->toBeFalse();
});

test('resolves reply booking URL and knowledge snippet from campaign first, then CRM Setting, then config fallback', function () {
    $capturedPrompts = [];

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => function ($request) use (&$capturedPrompts) {
            $messages = $request->data()['messages'] ?? [];
            $capturedPrompts[] = (string) ($messages[1]['content'] ?? '');

            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'intent' => 'INTERESTED',
                            'confidence' => 0.94,
                            'requires_escalation' => false,
                            'draft_text' => 'Happy to chat!',
                        ]),
                    ],
                ]],
            ], 200);
        },
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    // 1. Campaign-level values override CRM Setting and config/.env
    Setting::create([
        'name' => 'outreach_reply_booking_url',
        'value' => 'https://cal.com/team-default/30min',
    ]);
    Setting::create([
        'name' => 'outreach_reply_knowledge_snippet',
        'value' => 'Team-level default offer snippet.',
    ]);

    $campaignFixture = createTriageFixture([
        'reply_booking_url' => 'https://cal.com/dubstrata-desk/15min',
        'reply_knowledge_snippet' => 'Dubstrata Desk institutional macro alpha research.',
    ], [
        'linkedin_url' => 'https://www.linkedin.com/in/campaign-override/',
        'profile_url' => 'https://www.linkedin.com/in/campaign-override/',
        'normalized_handle' => 'campaign-override',
        'normalized_linkedin_slug' => 'campaign-override',
    ]);

    app(OutreachReplyTriageService::class)->triageInboundReply($campaignFixture['recipient'], 'Tell me more!');

    expect($capturedPrompts[0])->toContain('https://cal.com/dubstrata-desk/15min')
        ->and($capturedPrompts[0])->toContain('Dubstrata Desk institutional macro alpha research.')
        ->and($capturedPrompts[0])->not->toContain('https://cal.com/team-default/30min');

    // 2. Blank campaign values fall back to CRM Setting (overriding config/.env)
    $settingFixture = createTriageFixture([
        'reply_booking_url' => null,
        'reply_knowledge_snippet' => null,
    ], [
        'linkedin_url' => 'https://www.linkedin.com/in/setting-fallback/',
        'profile_url' => 'https://www.linkedin.com/in/setting-fallback/',
        'normalized_handle' => 'setting-fallback',
        'normalized_linkedin_slug' => 'setting-fallback',
    ]);

    app(OutreachReplyTriageService::class)->triageInboundReply($settingFixture['recipient'], 'Interested!');

    expect($capturedPrompts[1])->toContain('https://cal.com/team-default/30min')
        ->and($capturedPrompts[1])->toContain('Team-level default offer snippet.')
        ->and($capturedPrompts[1])->not->toContain('https://cal.com/techfusion/15min');
});

test('LinkedinCampaignCreate and LinkedinCampaignEdit persist and update owner-specific reply grounding fields', function () {
    $this->actingAsUserWithPermissions([
        'view crm linkedin-campaigns',
        'create crm linkedin-campaigns',
        'edit crm linkedin-campaigns',
    ]);

    Livewire::test(LinkedinCampaignCreate::class)
        ->set('name', 'Techfusion Sovereign GTM')
        ->set('account_key', 'techfusion_automata')
        ->set('reply_booking_url', 'https://cal.com/muzi/15min')
        ->set('reply_knowledge_snippet', 'Fixed-fee 14-day autonomous B2B GTM sprint on your own VPS.')
        ->call('save')
        ->assertHasNoErrors();

    $campaign = LinkedinCampaign::where('name', 'Techfusion Sovereign GTM')->firstOrFail();

    expect($campaign->reply_booking_url)->toBe('https://cal.com/muzi/15min')
        ->and($campaign->reply_knowledge_snippet)->toBe('Fixed-fee 14-day autonomous B2B GTM sprint on your own VPS.');

    Livewire::test(LinkedinCampaignEdit::class, ['campaign' => $campaign])
        ->assertSet('reply_booking_url', 'https://cal.com/muzi/15min')
        ->set('reply_booking_url', 'https://cal.com/muzi/30min-demo')
        ->set('reply_knowledge_snippet', 'Updated sovereign AI offer with live Numida case study.')
        ->call('save')
        ->assertHasNoErrors();

    $campaign->refresh();

    expect($campaign->reply_booking_url)->toBe('https://cal.com/muzi/30min-demo')
        ->and($campaign->reply_knowledge_snippet)->toBe('Updated sovereign AI offer with live Numida case study.');
});

test('ProcessInboundOutreachReplyJob skips separator-only and punctuation-only snippets without creating drafts or alerting Telegram', function () {
    $fixture = createTriageFixture([], [
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'linkedin_url' => '',
        'profile_url' => 'https://www.facebook.com/828556283874126/',
        'normalized_handle' => '828556283874126',
    ]);

    Http::fake();

    $triageService = app(OutreachReplyTriageService::class);
    foreach (['·', '•', '...', '   ', '—'] as $junk) {
        (new ProcessInboundOutreachReplyJob(
            $fixture['recipient']->id,
            $junk
        ))->handle($triageService);
    }

    expect(OutreachReplyDraft::count())->toBe(0);
    Http::assertNothingSent();
});

test('OutreachReplyTriageService passes at least 120s timeout_seconds to OutreachLlmClient for local CPU inference', function () {
    config()->set('laravel-crm.outreach_ai.timeout_seconds', 30);

    $capturedOptions = null;
    $mockClient = Mockery::mock(OutreachLlmClient::class);
    $mockClient->shouldReceive('chatJson')
        ->once()
        ->withArgs(function (string $system, string $user, array $options) use (&$capturedOptions): bool {
            $capturedOptions = $options;

            return true;
        })
        ->andReturn([
            'intent' => 'INTERESTED',
            'confidence' => 0.95,
            'requires_escalation' => false,
            'draft_text' => 'Happy to share a quick walkthrough.',
        ]);
    $mockClient->shouldReceive('model')->andReturn('Qwen3-4B-Instruct-2507-Q4_0');

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $fixture = createTriageFixture();
    app()->instance(OutreachLlmClient::class, $mockClient);
    $service = app(OutreachReplyTriageService::class);
    $draft = $service->triageInboundReply($fixture['recipient'], 'Yes, please send over the deck.');

    expect($capturedOptions)->toBeArray()
        ->and($capturedOptions['timeout_seconds'])->toBeGreaterThanOrEqual(120)
        ->and($draft->intent)->toBe(OutreachReplyDraft::INTENT_INTERESTED)
        ->and($draft->escalation_reason)->toBeNull();
});

test('syncThreadTranscript dispatches zero triage jobs when thread ends in outbound and coalesces trailing inbound bubbles into one job', function () {
    Queue::fake();

    $activityService = app(OutreachActivityService::class);
    $answeredFixture = createTriageFixture([], [
        'linkedin_url' => 'https://www.linkedin.com/in/already-answered/',
        'profile_url' => 'https://www.linkedin.com/in/already-answered/',
        'normalized_handle' => 'already-answered',
        'normalized_linkedin_slug' => 'already-answered',
    ]);

    // AC-01: Thread ending in outbound (user already replied) -> 0 jobs dispatched.
    $activityService->syncThreadTranscript(
        1,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'default',
        [
            ['direction' => 'outbound', 'body' => 'Hi there, saw your work.', 'occurred_at' => '2026-12-10T10:00:00Z'],
            ['direction' => 'inbound', 'body' => 'Sounds interesting!', 'occurred_at' => '2026-12-10T10:05:00Z'],
            ['direction' => 'outbound', 'body' => 'Awesome, just sent you the link.', 'occurred_at' => '2026-12-10T10:10:00Z'],
        ],
        [
            'recipient' => $answeredFixture['recipient'],
            'campaign' => $answeredFixture['campaign'],
            'mode' => 'live',
        ]
    );

    Queue::assertNotPushed(ProcessInboundOutreachReplyJob::class);

    // AC-02: Thread ending in 3 consecutive inbound bubbles -> 1 coalesced job carrying the latest timestamp.
    $unansweredFixture = createTriageFixture([], [
        'linkedin_url' => 'https://www.linkedin.com/in/multi-bubble/',
        'profile_url' => 'https://www.linkedin.com/in/multi-bubble/',
        'normalized_handle' => 'multi-bubble',
        'normalized_linkedin_slug' => 'multi-bubble',
    ]);

    $activityService->syncThreadTranscript(
        1,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'default',
        [
            ['direction' => 'outbound', 'body' => 'Thanks for connecting!', 'occurred_at' => '2026-12-10T10:00:00Z'],
            ['direction' => 'inbound', 'body' => 'Old answered reply', 'occurred_at' => '2026-12-10T10:05:00Z'],
            ['direction' => 'outbound', 'body' => 'Replying to old message', 'occurred_at' => '2026-12-10T10:10:00Z'],
            ['direction' => 'inbound', 'body' => 'Hi, doing great!', 'occurred_at' => '2026-12-10T11:00:00Z'],
            ['direction' => 'inbound', 'body' => 'We need lead gen help.', 'occurred_at' => '2026-12-10T11:01:00Z'],
            ['direction' => 'inbound', 'body' => '0743253241 is my number', 'occurred_at' => '2026-12-10T11:02:00Z'],
        ],
        [
            'recipient' => $unansweredFixture['recipient'],
            'campaign' => $unansweredFixture['campaign'],
            'mode' => 'live',
        ]
    );

    Queue::assertPushed(ProcessInboundOutreachReplyJob::class, 1);
    Queue::assertPushed(ProcessInboundOutreachReplyJob::class, function (ProcessInboundOutreachReplyJob $job) use ($unansweredFixture): bool {
        return $job->recipientId === $unansweredFixture['recipient']->id
            && $job->inboundText === "Hi, doing great!\nWe need lead gen help.\n0743253241 is my number"
            && $job->inboundOccurredAt === '2026-12-10T11:02:00+00:00';
    });
});

test('ProcessInboundOutreachReplyJob skips triage when operator already replied after inbound or when inbound is stale', function () {
    $now = Carbon::parse('2026-12-11 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        config()->set('laravel-crm.outreach_ai.reply_max_age_hours', 24);
        config()->set('laravel-crm.outreach_ai.reply_queue', 'outreach-replies');
        Http::fake();

        $triageService = app(OutreachReplyTriageService::class);

        // AC-03: Operator already sent a newer outbound OutreachActivity after inboundOccurredAt -> skip.
        $repliedFixture = createTriageFixture([], [
            'linkedin_url' => 'https://www.linkedin.com/in/operator-replied/',
            'profile_url' => 'https://www.linkedin.com/in/operator-replied/',
            'normalized_handle' => 'operator-replied',
            'normalized_linkedin_slug' => 'operator-replied',
        ]);

        OutreachActivity::create([
            'external_id' => (string) Str::uuid(),
            'team_id' => 1,
            'lead_id' => $repliedFixture['lead']->id,
            'person_id' => $repliedFixture['person']->id,
            'linkedin_campaign_id' => $repliedFixture['campaign']->id,
            'linkedin_campaign_recipient_id' => $repliedFixture['recipient']->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'default',
            'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
            'actor' => OutreachActivity::ACTOR_USER,
            'direction' => OutreachActivity::DIRECTION_OUTBOUND,
            'body' => 'Just replied directly in LinkedIn!',
            'source' => OutreachActivity::SOURCE_INBOX_SYNC,
            'content_hash' => hash('sha256', 'just-replied'),
            'occurred_at' => $now->copy()->subMinutes(5),
        ]);

        $job1 = new ProcessInboundOutreachReplyJob(
            $repliedFixture['recipient']->id,
            'Can we chat this week?',
            null,
            $now->copy()->subMinutes(15)->toIso8601String()
        );
        expect($job1->queue)->toBe('outreach-replies');
        $job1->handle($triageService);

        // AC-04: Inbound message older than 24h staleness cutoff -> skip.
        $staleFixture = createTriageFixture([], [
            'linkedin_url' => 'https://www.linkedin.com/in/stale-reply/',
            'profile_url' => 'https://www.linkedin.com/in/stale-reply/',
            'normalized_handle' => 'stale-reply',
            'normalized_linkedin_slug' => 'stale-reply',
        ]);

        (new ProcessInboundOutreachReplyJob(
            $staleFixture['recipient']->id,
            'Yes send me info',
            null,
            $now->copy()->subHours(30)->toIso8601String()
        ))->handle($triageService);

        expect(OutreachReplyDraft::count())->toBe(0);
        Http::assertNothingSent();
    } finally {
        Carbon::setTestNow();
    }
});
