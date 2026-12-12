<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Jobs\ExtractConversationContextJob;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadShow;
use VentureDrake\LaravelCrm\Livewire\PreCall\PreCallBookingModal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Services\ConversationIntelligenceService;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;
use VentureDrake\LaravelCrm\Services\PreCallSequenceService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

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
    ]);

    config()->set('laravel-crm.pre_call.sender_email', 'muzi@techfusion-ventures.xyz');
});

function createConversationLeadFixture(): array
{
    $org = Organization::create([
        'name' => 'Numida Technologies',
    ]);

    $person = Person::create([
        'first_name' => 'Lakshaya',
        'last_name' => 'Soin',
        'organization_id' => $org->id,
    ]);

    $lead = Lead::create([
        'title' => 'Numida Technologies - Head of B2B',
        'person_id' => $person->id,
        'organization_id' => $org->id,
        'lead_status_id' => 1,
        'description' => 'Initial LinkedIn prospect.',
    ]);

    return compact('org', 'person', 'lead');
}

test('extracts deterministic regex signals with activity provenance and Qwen3-4B structured intelligence onto Lead', function () {
    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];
    $person = $fixture['person'];

    $a1 = OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'msg-1'),
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'body' => 'Hi Lakshaya, happy to share our sovereign GTM harness. Reach me at muzi@techfusion-ventures.xyz or https://cal.com/techfusion/30min.',
        'occurred_at' => now()->subDays(2),
    ]);

    $a2 = OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'msg-2'),
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'sender_name' => 'Lakshaya Soin',
        'body' => 'Interested! Email me at lakshaya.soin@numidatech.com or WhatsApp +256 772 123 456. Also loop in Chris.kariuki@numidatech.com — we need to automate our East Africa B2B pipeline at https://numidatech.com. Here is our room: https://meet.google.com/abc-defg-hij',
        'occurred_at' => now()->subDay(),
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => "<think>Analyzing Numida thread.</think>\n".json_encode([
                        'summary_bullets' => [
                            'Lakshaya expressed interest in automating East Africa B2B pipeline.',
                            'Requested looping in colleague Chris Kariuki.',
                        ],
                        'stakeholders' => [
                            [
                                'name' => 'Lakshaya Soin',
                                'role' => 'Head of B2B',
                                'email' => 'lakshaya.soin@numidatech.com',
                                'phone' => '+256 772 123 456',
                            ],
                            [
                                'name' => 'Chris Kariuki',
                                'role' => 'Engineering Lead',
                                'email' => 'chris.kariuki@numidatech.com',
                                'phone' => null,
                            ],
                        ],
                        'company_details' => [
                            'name' => 'Numida Technologies',
                            'domain' => 'numidatech.com',
                            'industry' => 'Fintech / Working Capital',
                            'size' => '50-100',
                        ],
                        'pain_points' => [
                            'Manual East Africa B2B outbound pipeline',
                        ],
                        'objections' => [
                            'Needs data sovereignty for Ugandan SMEs',
                        ],
                        'buying_signals' => [
                            'Shared personal email, WhatsApp, and teammate email',
                        ],
                        'committed_next_step' => '30-min discovery call with Lakshaya and Chris',
                        'preferred_channel' => 'email',
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $service = app(ConversationIntelligenceService::class);
    $result = $service->analyzeLead($lead);

    $lead->refresh();
    $person->refresh();

    expect($lead->conversation_intelligence_synced_at)->not->toBeNull()
        ->and($result['llm_status'])->toBe('ok')
        ->and($result['summary_bullets'])->toHaveCount(2)
        ->and($result['pain_points'])->toContain('Manual East Africa B2B outbound pipeline')
        ->and($result['objections'])->toContain('Needs data sovereignty for Ugandan SMEs')
        ->and($result['committed_next_step'])->toBe('30-min discovery call with Lakshaya and Chris')
        ->and($result['preferred_channel'])->toBe('email')
        ->and($result['company_details']['domain'])->toBe('numidatech.com');

    // Pass 1 deterministic provenance
    $emailsByValue = collect($result['deterministic']['emails'])->keyBy('value');
    expect($emailsByValue->has('muzi@techfusion-ventures.xyz'))->toBeTrue()
        ->and($emailsByValue['muzi@techfusion-ventures.xyz']['is_own_domain'])->toBeTrue()
        ->and($emailsByValue['muzi@techfusion-ventures.xyz']['outreach_activity_id'])->toBe($a1->id)
        ->and($emailsByValue->has('lakshaya.soin@numidatech.com'))->toBeTrue()
        ->and($emailsByValue['lakshaya.soin@numidatech.com']['is_own_domain'])->toBeFalse()
        ->and($emailsByValue['lakshaya.soin@numidatech.com']['outreach_activity_id'])->toBe($a2->id)
        ->and($emailsByValue->has('chris.kariuki@numidatech.com'))->toBeTrue();

    expect($result['deterministic']['phones'])->toHaveCount(1)
        ->and($result['deterministic']['phones'][0]['outreach_activity_id'])->toBe($a2->id)
        ->and($result['deterministic']['meeting_links'])->toHaveCount(2);

    // Safe auto-enrichment attached Lakshaya's email & phone, NOT our own email and NOT Chris as a DB Person
    expect($person->getPrimaryEmail()?->address)->toBe('lakshaya.soin@numidatech.com')
        ->and($person->getPrimaryPhone()?->number)->toContain('256')
        ->and(Person::where('first_name', 'Chris')->exists())->toBeFalse()
        ->and(Note::where('noteable_id', $lead->id)->where('content', 'like', '%Auto-enriched%')->exists())->toBeTrue();
});

test('never overwrites existing primary email or phone and degrades gracefully when Qwen3-4B is unreachable', function () {
    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];
    $person = $fixture['person'];

    $person->emails()->create([
        'external_id' => Uuid::uuid4()->toString(),
        'address' => 'existing@numidatech.com',
        'type' => 'work',
        'primary' => true,
    ]);
    $person->phones()->create([
        'external_id' => Uuid::uuid4()->toString(),
        'number' => '+256 700 000 001',
        'type' => 'mobile',
        'primary' => true,
    ]);

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'fallback-msg'),
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => OutreachActivity::PLATFORM_EMAIL,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'Please also include brian.ochoo@numidatech.com and call +256 772 999 888.',
        'occurred_at' => now()->subHour(),
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response(['error' => 'offline'], 503),
    ]);

    $result = app(ConversationIntelligenceService::class)->analyzeLead($lead);
    $person->refresh();

    expect($result['llm_status'])->toBe('unavailable')
        ->and($person->getPrimaryEmail()?->address)->toBe('existing@numidatech.com')
        ->and($person->getPrimaryPhone()?->number)->toBe('+256 700 000 001')
        ->and(collect($result['stakeholders'])->pluck('email'))->toContain('brian.ochoo@numidatech.com');
});

test('addStakeholderToCrm creates linked Person with email/phone, logs note, and marks stakeholder as already_in_crm', function () {
    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];

    $lead->forceFill([
        'conversation_intelligence' => [
            'stakeholders' => [
                [
                    'name' => 'Chris Kariuki',
                    'role' => 'VP Engineering',
                    'email' => 'chris.kariuki@numidatech.com',
                    'phone' => '+254 712 345 678',
                    'already_in_crm' => false,
                ],
            ],
        ],
    ])->saveQuietly();

    $service = app(ConversationIntelligenceService::class);
    $added = $service->addStakeholderToCrm($lead, $lead->conversation_intelligence['stakeholders'][0]);

    $lead->refresh();

    expect($added->first_name)->toBe('Chris')
        ->and($added->last_name)->toBe('Kariuki')
        ->and($added->organization_id)->toBe($lead->organization_id)
        ->and($added->getPrimaryEmail()?->address)->toBe('chris.kariuki@numidatech.com')
        ->and($added->getPrimaryPhone()?->number)->toBe('+254 712 345 678')
        ->and($lead->conversation_intelligence['stakeholders'][0]['already_in_crm'])->toBeTrue()
        ->and($lead->conversation_intelligence['stakeholders'][0]['person_id'])->toBe($added->id);
});

test('dispatchDebounced coalesces rapid calls and ExtractConversationContextJob runs analysis', function () {
    Queue::fake();

    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];

    $first = ConversationIntelligenceService::dispatchDebounced($lead->id, 15);
    $second = ConversationIntelligenceService::dispatchDebounced($lead->id, 15);

    expect($first)->toBeTrue()
        ->and($second)->toBeFalse();

    Queue::assertPushed(ExtractConversationContextJob::class, 1);
});

test('OutreachActivityService::syncThreadTranscript dispatches debounced ExtractConversationContextJob for matched Lead', function () {
    Queue::fake();

    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];

    $service = app(OutreachActivityService::class);
    $res = $service->syncThreadTranscript(
        null,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'default',
        [
            [
                'direction' => 'inbound',
                'sender_name' => 'Lakshaya Soin',
                'body' => 'Happy to chat next week! Email me at lakshaya.soin@numidatech.com.',
                'occurred_at' => now()->subMinutes(10)->toIso8601String(),
            ],
        ],
        [
            'lead' => $lead,
            'person' => $fixture['person'],
            'mode' => 'backfill',
        ]
    );

    expect($res['created'])->toBe(1)
        ->and($res['matched_lead_id'])->toBe($lead->id);

    Queue::assertPushed(ExtractConversationContextJob::class, fn ($job) => $job->leadId === $lead->id);
});

test('OutreachReplyTriageService injects conversation_intelligence summary, pain points, objections, and last 10 OutreachActivity messages into Qwen3 prompt', function () {
    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];
    $person = $fixture['person'];

    $lead->forceFill([
        'conversation_intelligence' => [
            'summary_bullets' => [
                'Prospect wants sovereign AI lead-gen for East Africa SMEs.',
            ],
            'pain_points' => [
                'Manual spreadsheet lead qualification',
            ],
            'objections' => [
                'Concerned about cloud data residency',
            ],
            'committed_next_step' => 'Review architecture deck before call',
        ],
    ])->saveQuietly();

    for ($i = 1; $i <= 12; $i++) {
        OutreachActivity::create([
            'external_id' => Uuid::uuid4()->toString(),
            'content_hash' => hash('sha256', "history-{$i}"),
            'lead_id' => $lead->id,
            'person_id' => $person->id,
            'platform' => $i % 2 === 0 ? OutreachActivity::PLATFORM_EMAIL : LinkedinCampaign::PLATFORM_LINKEDIN,
            'activity_type' => $i % 2 === 0 ? OutreachActivity::TYPE_MESSAGE_RECEIVED : OutreachActivity::TYPE_MESSAGE_SENT,
            'actor' => $i % 2 === 0 ? OutreachActivity::ACTOR_LEAD : OutreachActivity::ACTOR_USER,
            'direction' => $i % 2 === 0 ? OutreachActivity::DIRECTION_INBOUND : OutreachActivity::DIRECTION_OUTBOUND,
            'body' => sprintf('Cross-channel message #%02d', $i),
            'occurred_at' => now()->subHours(20 - $i),
        ]);
    }

    $campaign = LinkedinCampaign::create([
        'name' => 'Numida Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'dm', 'template' => 'Hi']],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/lakshaya-soin/',
        'profile_url' => 'https://www.linkedin.com/in/lakshaya-soin/',
        'normalized_handle' => 'lakshaya-soin',
        'normalized_linkedin_slug' => 'lakshaya-soin',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
    ]);

    $capturedUserPrompt = '';
    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => function ($request) use (&$capturedUserPrompt) {
            if ($capturedUserPrompt === '') {
                $capturedUserPrompt = (string) data_get($request->data(), 'messages.1.content', '');
            }

            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'intent' => 'INTERESTED',
                            'confidence' => 0.93,
                            'requires_escalation' => false,
                            'escalation_reason' => null,
                            'draft_text' => 'Great — everything runs on-prem for full data residency. Ready to walk through the architecture deck.',
                        ]),
                    ],
                ]],
            ], 200);
        },
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 99]], 200),
    ]);

    app(OutreachReplyTriageService::class)
        ->triageInboundReply($recipient, 'Sounds good, can we verify on-prem deployment?');

    expect($capturedUserPrompt)->toContain('Prospect wants sovereign AI lead-gen for East Africa SMEs.')
        ->and($capturedUserPrompt)->toContain('Manual spreadsheet lead qualification')
        ->and($capturedUserPrompt)->toContain('Concerned about cloud data residency')
        ->and($capturedUserPrompt)->toContain('Cross-channel message #12')
        ->and($capturedUserPrompt)->toContain('Cross-channel message #03')
        ->and($capturedUserPrompt)->not->toContain('Cross-channel message #01')
        ->and($capturedUserPrompt)->not->toContain('Cross-channel message #02');
});

test('PreCallSequenceService::buildSuggestedPrefill and PreCallBookingModal auto-prefill prospect_context and attendee_emails from conversation_intelligence', function () {
    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];

    $lead->forceFill([
        'conversation_intelligence' => [
            'summary_bullets' => [
                'Numida wants to automate East Africa B2B lead routing.',
            ],
            'pain_points' => [
                'Slow manual follow-up across Uganda and Kenya',
            ],
            'committed_next_step' => '30-min architecture walkthrough with Lakshaya and Chris',
            'stakeholders' => [
                ['name' => 'Lakshaya Soin', 'email' => 'lakshaya.soin@numidatech.com', 'role' => 'Head of B2B'],
                ['name' => 'Chris Kariuki', 'email' => 'chris.kariuki@numidatech.com', 'role' => 'VP Eng'],
            ],
            'deterministic' => [
                'emails' => [
                    ['value' => 'muzi@techfusion-ventures.xyz', 'is_own_domain' => true],
                    ['value' => 'brian.ochoo@numidatech.com', 'is_own_domain' => false],
                ],
            ],
        ],
    ])->saveQuietly();

    $prefill = app(PreCallSequenceService::class)
        ->buildSuggestedPrefill($lead);

    expect($prefill['prospect_context'])->toContain('Numida wants to automate East Africa B2B lead routing.')
        ->and($prefill['prospect_context'])->toContain('Slow manual follow-up across Uganda and Kenya')
        ->and($prefill['attendee_emails'])->toContain('lakshaya.soin@numidatech.com')
        ->and($prefill['attendee_emails'])->toContain('chris.kariuki@numidatech.com')
        ->and($prefill['attendee_emails'])->toContain('brian.ochoo@numidatech.com')
        ->and($prefill['attendee_emails'])->not->toContain('muzi@techfusion-ventures.xyz');

    Livewire::test(PreCallBookingModal::class, ['lead' => $lead])
        ->assertSet('prospectContext', $prefill['prospect_context'])
        ->assertSet('attendeeEmailsText', implode(', ', $prefill['attendee_emails']));
});

test('LeadShow renders Conversation Intelligence panel, supports Re-Analyze Now, and 1-click Add Contact for stakeholders', function () {
    $fixture = createConversationLeadFixture();
    $lead = $fixture['lead'];
    $person = $fixture['person'];

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'ui-msg-1'),
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'sender_name' => 'Lakshaya Soin',
        'body' => 'Please loop in chris.kariuki@numidatech.com for our data pipeline review.',
        'occurred_at' => now()->subHour(),
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'summary_bullets' => ['Lakshaya requested looping in Chris Kariuki for data pipeline review.'],
                        'stakeholders' => [
                            ['name' => 'Chris Kariuki', 'role' => 'VP Engineering', 'email' => 'chris.kariuki@numidatech.com', 'phone' => null],
                        ],
                        'company_details' => ['name' => 'Numida Technologies', 'domain' => 'numidatech.com', 'industry' => 'Fintech', 'size' => null],
                        'pain_points' => ['Fragmented data pipeline'],
                        'objections' => [],
                        'buying_signals' => ['Invited VP Engineering'],
                        'committed_next_step' => 'Schedule technical review',
                        'preferred_channel' => 'linkedin',
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $user = User::create([
        'name' => 'CRM Tester',
        'email' => 'tester@example.com',
        'password' => bcrypt('password'),
    ]);
    $this->actingAs($user);
    Gate::before(fn () => true);

    Livewire::test(LeadShow::class, ['lead' => $lead])
        ->assertSee('Conversation Intelligence')
        ->call('reanalyzeConversation')
        ->assertSee('Lakshaya requested looping in Chris Kariuki for data pipeline review.')
        ->assertSee('Fragmented data pipeline')
        ->assertSee('Chris Kariuki')
        ->assertSee('Add Contact')
        ->call('addExtractedStakeholder', 0)
        ->assertSee('In CRM');

    expect(Person::where('first_name', 'Chris')->where('last_name', 'Kariuki')->exists())->toBeTrue();
});

test('laravelcrm:analyze-conversations supports --dry-run, --stale-only queued dispatch, and --sync profiling', function () {
    Queue::fake();

    $freshFixture = createConversationLeadFixture();
    $freshLead = $freshFixture['lead'];
    $freshLead->forceFill([
        'conversation_intelligence_synced_at' => now(),
    ])->saveQuietly();

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'fresh-msg'),
        'lead_id' => $freshLead->id,
        'person_id' => $freshFixture['person']->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'Already analyzed message.',
        'occurred_at' => now()->subHour(),
    ]);

    $staleFixture = createConversationLeadFixture();
    $staleLead = $staleFixture['lead'];
    $staleLead->update(['title' => 'Stale Lead - CTO']);
    $staleLead->forceFill([
        'conversation_intelligence_synced_at' => now()->subDays(2),
    ])->saveQuietly();

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'stale-msg'),
        'lead_id' => $staleLead->id,
        'person_id' => $staleFixture['person']->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'New reply arrived after last analysis — reach me at cto@numidatech.com.',
        'occurred_at' => now()->subMinutes(10),
    ]);

    // 1. --dry-run should not queue any jobs
    $this->artisan('laravelcrm:analyze-conversations', ['--stale-only' => true, '--dry-run' => true])
        ->expectsOutputToContain('[DRY RUN] Conversation intelligence backfill scan complete: candidates=1')
        ->assertExitCode(0);

    Queue::assertNothingPushed();

    // 2. --stale-only without --sync queues only the stale lead
    $this->artisan('laravelcrm:analyze-conversations', ['--stale-only' => true])
        ->expectsOutputToContain('queued=1')
        ->assertExitCode(0);

    Queue::assertPushed(ExtractConversationContextJob::class, 1);
    Queue::assertPushed(ExtractConversationContextJob::class, fn ($job) => $job->leadId === $staleLead->id);

    // 3. --sync --lead={id} runs inline with latency + llm_status output
    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'summary_bullets' => ['CTO shared direct email for follow-up.'],
                        'stakeholders' => [['name' => 'CTO', 'role' => 'CTO', 'email' => 'cto@numidatech.com', 'phone' => null]],
                        'company_details' => ['name' => 'Numida Technologies', 'domain' => 'numidatech.com', 'industry' => 'Fintech', 'size' => null],
                        'pain_points' => ['Manual follow-up'],
                        'objections' => [],
                        'buying_signals' => ['Shared direct email'],
                        'committed_next_step' => 'Send proposal',
                        'preferred_channel' => 'email',
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $this->artisan('laravelcrm:analyze-conversations', ['--lead' => $staleLead->id, '--sync' => true])
        ->expectsOutputToContain('llm_status=ok')
        ->expectsOutputToContain('analyzed=1')
        ->assertExitCode(0);

    $staleLead->refresh();
    expect($staleLead->conversation_intelligence['llm_status'] ?? null)->toBe('ok')
        ->and($staleLead->conversation_intelligence['summary_bullets'] ?? [])->toContain('CTO shared direct email for follow-up.');
});

test('ConversationIntelligenceService v2 routes polite/cooling to Not Interested, low-affordability to Not Qualified, and qualified buyers to Engaged / Qualified (never Closed Lost)', function () {
    $pipeline = Pipeline::create(['name' => 'Lead Pipeline', 'model' => Lead::class]);
    $connectedStage = PipelineStage::create(['name' => 'Connected / DM Sent', 'pipeline_id' => $pipeline->id, 'order' => 3]);
    $engagedStage = PipelineStage::create(['name' => 'Engaged / Qualified', 'pipeline_id' => $pipeline->id, 'order' => 4]);
    PipelineStage::create(['name' => 'Closed Lost', 'pipeline_id' => $pipeline->id, 'order' => 8]);
    $notQualifiedStage = PipelineStage::create(['name' => 'Not Qualified', 'pipeline_id' => $pipeline->id, 'order' => 9]);
    $notInterestedStage = PipelineStage::create(['name' => 'Not Interested', 'pipeline_id' => $pipeline->id, 'order' => 10]);

    // 1. Polite-only reply currently sitting in Engaged / Qualified -> routed to Not Interested (NOT Closed Lost)
    $politeFixture = createConversationLeadFixture();
    $politeLead = $politeFixture['lead'];
    $politeLead->forceFill(['pipeline_id' => $pipeline->id, 'pipeline_stage_id' => $engagedStage->id, 'qualified' => 1])->saveQuietly();

    $campaign = LinkedinCampaign::create([
        'name' => 'Dubstrata V4 — B: Institutional Quant',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'dm', 'template' => 'Hi']],
    ]);

    $politeRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $politeLead->id,
        'person_id' => $politeFixture['person']->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/polite-only/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'replied_at' => now()->subHour(),
    ]);

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'polite-msg-1'),
        'lead_id' => $politeLead->id,
        'person_id' => $politeFixture['person']->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'Thanks for connecting, appreciate the note!',
        'occurred_at' => now()->subMinutes(30),
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::sequence()
            ->push([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sentiment' => 'polite_pass',
                            'sentiment_trajectory' => 'initial',
                            'offer_interest' => 'polite_only',
                            'affordability_fit' => 'medium',
                            'qualified_for_offer' => true, // Deterministic guardrail must override to false
                            'qualification_rationale' => 'Only sent a polite thank-you with no interest in evaluating the service.',
                            'summary_bullets' => ['Prospect sent a brief polite thank-you reply.'],
                            'stakeholders' => [],
                            'company_details' => ['name' => 'Numida Technologies', 'domain' => null, 'industry' => null, 'size' => null],
                            'pain_points' => [],
                            'objections' => [],
                            'buying_signals' => [],
                            'committed_next_step' => null,
                            'preferred_channel' => 'linkedin',
                        ]),
                    ],
                ]],
            ], 200)
            ->push([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sentiment' => 'positive',
                            'sentiment_trajectory' => 'warming',
                            'offer_interest' => 'explicit',
                            'affordability_fit' => 'low',
                            'qualified_for_offer' => true, // Deterministic guardrail must override to false
                            'qualification_rationale' => 'Solo student without institutional budget for this offer.',
                            'summary_bullets' => ['Solo student expressed curiosity without budget.'],
                            'stakeholders' => [],
                            'company_details' => ['name' => 'Numida Technologies', 'domain' => null, 'industry' => null, 'size' => null],
                            'pain_points' => [],
                            'objections' => [],
                            'buying_signals' => ['Asked about product'],
                            'committed_next_step' => null,
                            'preferred_channel' => 'linkedin',
                        ]),
                    ],
                ]],
            ], 200)
            ->push([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'sentiment' => 'positive',
                            'sentiment_trajectory' => 'warming',
                            'offer_interest' => 'explicit',
                            'affordability_fit' => 'high',
                            'qualified_for_offer' => true,
                            'qualification_rationale' => 'Head of systematic desk ($150M AUM) explicitly requested an eval walkthrough.',
                            'summary_bullets' => ['Institutional quant buyer requested a walkthrough of the eval kit.'],
                            'stakeholders' => [],
                            'company_details' => ['name' => 'Numida Technologies', 'domain' => null, 'industry' => 'Quant Finance', 'size' => null],
                            'pain_points' => [],
                            'objections' => [],
                            'buying_signals' => ['Requested eval kit walkthrough'],
                            'committed_next_step' => 'Book walkthrough next week',
                            'preferred_channel' => 'linkedin',
                        ]),
                    ],
                ]],
            ], 200),
    ]);

    $politeIntel = app(ConversationIntelligenceService::class)->analyzeLead($politeLead);
    $politeLead->refresh();
    $politeRecipient->refresh();

    expect($politeIntel['version'])->toBe(2)
        ->and($politeIntel['sentiment'])->toBe('polite_pass')
        ->and($politeIntel['offer_interest'])->toBe('polite_only')
        ->and($politeIntel['qualified_for_offer'])->toBeFalse()
        ->and((int) $politeLead->qualified)->toBe(0)
        ->and((int) $politeLead->pipeline_stage_id)->toBe($notInterestedStage->id)
        ->and($politeRecipient->metadata['qualified_for_offer'])->toBeFalse()
        ->and($politeRecipient->metadata['sentiment'])->toBe('polite_pass');

    // 2. Low-affordability reply -> routed to Not Qualified (NOT Closed Lost)
    $lowAffFixture = createConversationLeadFixture();
    $lowAffLead = $lowAffFixture['lead'];
    $lowAffLead->forceFill(['pipeline_id' => $pipeline->id, 'pipeline_stage_id' => $connectedStage->id, 'qualified' => 0])->saveQuietly();
    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'low-aff-msg-1'),
        'lead_id' => $lowAffLead->id,
        'person_id' => $lowAffFixture['person']->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'Looks cool, I am a student trading $500 on my own account, do you have a free tier?',
        'occurred_at' => now()->subMinutes(25),
    ]);

    $lowAffIntel = app(ConversationIntelligenceService::class)->analyzeLead($lowAffLead);
    $lowAffLead->refresh();

    expect($lowAffIntel['affordability_fit'])->toBe('low')
        ->and($lowAffIntel['qualified_for_offer'])->toBeFalse()
        ->and((int) $lowAffLead->qualified)->toBe(0)
        ->and((int) $lowAffLead->pipeline_stage_id)->toBe($notQualifiedStage->id);

    // 3. Genuine interested + high affordability fit currently in Connected / DM Sent -> promoted to Engaged / Qualified
    $qualFixture = createConversationLeadFixture();
    $qualLead = $qualFixture['lead'];
    $qualLead->forceFill(['pipeline_id' => $pipeline->id, 'pipeline_stage_id' => $connectedStage->id, 'qualified' => 0])->saveQuietly();

    $qualRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $qualLead->id,
        'person_id' => $qualFixture['person']->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/genuine-buyer/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'replied_at' => now()->subMinutes(20),
    ]);

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'qual-msg-1'),
        'lead_id' => $qualLead->id,
        'person_id' => $qualFixture['person']->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'We run a $150M systematic desk and want to test your eval kit next week. Can we book a walkthrough?',
        'occurred_at' => now()->subMinutes(15),
    ]);

    $qualIntel = app(ConversationIntelligenceService::class)->analyzeLead($qualLead);
    $qualLead->refresh();
    $qualRecipient->refresh();

    expect($qualIntel['qualified_for_offer'])->toBeTrue()
        ->and($qualIntel['sentiment_trajectory'])->toBe('warming')
        ->and($qualIntel['affordability_fit'])->toBe('high')
        ->and((int) $qualLead->qualified)->toBe(1)
        ->and((int) $qualLead->pipeline_stage_id)->toBe($engagedStage->id)
        ->and($qualRecipient->metadata['qualified_for_offer'])->toBeTrue();
});
