<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Jobs\ExtractConversationContextJob;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadShow;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\ConversationIntelligenceService;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function closerApiUser(array $teamIds = [1], ?int $currentTeamId = 1): User
{
    return User::create([
        'name' => 'Closer Operator',
        'email' => 'closer-operator-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => $currentTeamId,
        'team_ids' => json_encode($teamIds),
    ]);
}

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
});

test('ConversationIntelligenceService extracts unified C.L.O.S.E.R. sales_insights and LeadShow renders Sales Insights card', function () {
    $user = closerApiUser();
    $this->actingAs($user);
    Gate::before(fn () => true);

    $org = Organization::create(['name' => 'Apex Systems']);
    $person = Person::create([
        'first_name' => 'Jordan',
        'last_name' => 'Cole',
        'organization_id' => $org->id,
    ]);
    $lead = Lead::create([
        'title' => 'Apex Systems - COO',
        'person_id' => $person->id,
        'organization_id' => $org->id,
        'lead_status_id' => 1,
        'linkedin_url' => 'https://www.linkedin.com/in/jordan-cole-apex/',
    ]);

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'closer-msg-1'),
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'body' => 'Hey Jordan, saw Apex is scaling outbound. Worth a quick look at how we automate reply triage?',
        'occurred_at' => now()->subMinutes(10),
    ]);

    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'closer-msg-2'),
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'sender_name' => 'Jordan Cole',
        'body' => 'Looks promising, though I need to run it by my co-founder before committing budget.',
        'occurred_at' => now()->subMinutes(2),
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'sentiment' => 'positive',
                        'sentiment_trajectory' => 'warming',
                        'offer_interest' => 'exploratory',
                        'affordability_fit' => 'high',
                        'qualified_for_offer' => true,
                        'qualification_rationale' => 'COO interested in outbound automation with active buying intent.',
                        'summary_bullets' => ['Jordan is interested but wants co-founder alignment.'],
                        'stakeholders' => [],
                        'company_details' => ['name' => 'Apex Systems', 'domain' => null, 'industry' => null, 'size' => null],
                        'pain_points' => ['Scaling outbound reply triage'],
                        'objections' => ['Needs co-founder sign-off before committing budget'],
                        'buying_signals' => ['Looks promising'],
                        'committed_next_step' => null,
                        'preferred_channel' => 'linkedin',
                        'sales_insights' => [
                            'closer_stage' => 'E',
                            'closer_stage_rationale' => 'Prospect is warm but surfaced an authority zombie.',
                            'bant_zombies' => [
                                'budget' => ['status' => 'unknown', 'evidence' => 'Budget mentioned alongside co-founder review'],
                                'authority' => ['status' => 'red_flag', 'evidence' => 'Needs to run it by co-founder'],
                                'need' => ['status' => 'confirmed', 'evidence' => 'Scaling outbound reply triage'],
                                'timing' => ['status' => 'unknown', 'evidence' => null],
                            ],
                            'objection_tactic' => [
                                'objection' => 'Need to run it by my co-founder',
                                'tactic_name' => 'Support Not Permission',
                                'acknowledge' => 'Makes total sense to keep your co-founder aligned.',
                                'associate' => 'Most leadership teams we work with bring both partners onto a 15-min walkthrough.',
                                'ask' => 'What do you think their main concern would be?',
                            ],
                            'next_closing_move' => 'Isolate co-founder concern and invite both to a 15-min call.',
                        ],
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $payload = app(ConversationIntelligenceService::class)->analyzeLead($lead);

    expect($payload['version'])->toBe(2)
        ->and($payload['sales_insights']['closer_stage'])->toBe('E')
        ->and($payload['sales_insights']['closer_stage_label'])->toBe('Explain Concerns')
        ->and($payload['sales_insights']['bant_zombies']['authority']['status'])->toBe('red_flag')
        ->and($payload['sales_insights']['objection_tactic']['tactic_name'])->toBe('Support Not Permission')
        ->and($payload['sales_insights']['momentum_cue'])->toContain('Speed-to-lead window');

    Livewire::test(LeadShow::class, ['lead' => $lead->fresh()])
        ->assertSee('Sales Insights')
        ->assertSee('E — Explain Concerns')
        ->assertSee('Support Not Permission')
        ->assertSee('Isolate co-founder concern and invite both to a 15-min call.')
        ->assertSee('Red flag');
});

test('OutreachActivityService enforces monotonic burst timestamps on live sync and never downgrades exact precision', function () {
    $person = Person::create(['first_name' => 'Maya', 'last_name' => 'Lin']);
    $lead = Lead::create([
        'title' => 'Maya Lin',
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'linkedin_url' => 'https://www.linkedin.com/in/maya-lin-test/',
    ]);

    $service = app(OutreachActivityService::class);
    $minuteTs = '2026-12-18T10:15:00Z';

    $res = $service->syncThreadTranscript(
        null,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'default',
        [
            ['direction' => 'inbound', 'body' => 'Burst message one', 'occurred_at' => $minuteTs, 'timestamp_precision' => 'parsed', 'message_index' => 0],
            ['direction' => 'inbound', 'body' => 'Burst message two', 'occurred_at' => $minuteTs, 'timestamp_precision' => 'parsed', 'message_index' => 1],
            ['direction' => 'inbound', 'body' => 'Burst message three', 'occurred_at' => $minuteTs, 'timestamp_precision' => 'parsed', 'message_index' => 2],
        ],
        [
            'lead' => $lead,
            'person' => $person,
            'handle' => 'maya-lin-test',
            'sync_mode' => 'live_auto',
        ]
    );

    expect($res['created'])->toBe(3);

    $rows = OutreachActivity::where('lead_id', $lead->id)
        ->orderBy('occurred_at')
        ->get();

    expect($rows->pluck('body')->all())->toBe(['Burst message one', 'Burst message two', 'Burst message three'])
        ->and($rows[0]->occurred_at->second)->toBe(0)
        ->and($rows[1]->occurred_at->second)->toBe(1)
        ->and($rows[2]->occurred_at->second)->toBe(2);

    // Upgrade message one to exact precision, then attempt an estimated sync and verify exact precision is preserved.
    $exactTs = '2026-12-18T10:15:17Z';
    $service->syncThreadTranscript(
        null,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'default',
        [
            ['direction' => 'inbound', 'body' => 'Burst message one', 'occurred_at' => $exactTs, 'timestamp_precision' => 'exact', 'raw_timestamp' => '10:15:17'],
        ],
        [
            'lead' => $lead,
            'person' => $person,
            'handle' => 'maya-lin-test',
            'sync_mode' => 'live_auto',
        ]
    );

    $upgraded = OutreachActivity::where('lead_id', $lead->id)->where('body', 'Burst message one')->firstOrFail();
    expect($upgraded->occurred_at->second)->toBe(17)
        ->and($upgraded->metadata['timestamp_precision'])->toBe('exact');

    $service->syncThreadTranscript(
        null,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'default',
        [
            ['direction' => 'inbound', 'body' => 'Burst message one', 'occurred_at' => '2026-12-18T12:00:00Z', 'timestamp_precision' => 'estimated'],
        ],
        [
            'lead' => $lead,
            'person' => $person,
            'handle' => 'maya-lin-test',
            'sync_mode' => 'live_auto',
        ]
    );

    $afterDowngradeAttempt = $upgraded->fresh();
    expect($afterDowngradeAttempt->occurred_at->second)->toBe(17)
        ->and($afterDowngradeAttempt->metadata['timestamp_precision'])->toBe('exact');
});

test('POST closer-reply-draft auto-creates Lead for unmatched Instagram DM, syncs stream, and returns C.L.O.S.E.R. draft', function () {
    Queue::fake();

    $user = closerApiUser();
    $this->actingAs($user, 'sanctum');

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'draft' => 'Appreciate you reaching out, Alex. Before I throw ideas at you, what is the main bottleneck in your current outbound flow right now?',
                        'closer_stage' => 'C',
                        'tactic_used' => 'Clarify Why Now',
                        'rationale' => 'Establishes their immediate goal before pitching any offer.',
                        'next_closing_move' => 'Label the gap once they describe the bottleneck.',
                        'bant_zombies' => [
                            'budget' => ['status' => 'unknown', 'evidence' => null],
                            'authority' => ['status' => 'unknown', 'evidence' => null],
                            'need' => ['status' => 'unknown', 'evidence' => null],
                            'timing' => ['status' => 'unknown', 'evidence' => null],
                        ],
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $response = $this->postJson('/crm/api/v2/outreach/closer-reply-draft', [
        'platform' => 'instagram',
        'slug' => 'alex_founder_ig',
        'participant_name' => 'Alex Rivera',
        'profile_url' => 'https://www.instagram.com/alex_founder_ig/',
        'tweak' => 'default',
        'messages' => [
            [
                'direction' => 'inbound',
                'body' => 'Hey saw your post on outbound systems, how does it work?',
                'sender_name' => 'Alex Rivera',
                'occurred_at' => '2026-12-18T11:30:12Z',
                'timestamp_precision' => 'exact',
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.lead_created', true)
        ->assertJsonPath('data.closer_stage', 'C')
        ->assertJsonPath('data.tactic_used', 'Clarify Why Now')
        ->assertJsonPath('data.resolved_offer.key', 'neutral_discovery')
        ->assertJsonPath('data.sync_summary.created', 1);

    $leadId = $response->json('data.lead_id');
    expect($leadId)->not->toBeNull();
    expect(OutreachActivity::where('lead_id', $leadId)->count())->toBe(1);
    Queue::assertPushed(ExtractConversationContextJob::class);
});

test('POST closer-reply-draft resolves campaign offer for matched LinkedIn Lead and supports offer_override + tweak', function () {
    Queue::fake();

    $user = closerApiUser();
    $this->actingAs($user, 'sanctum');

    $person = Person::create([
        'first_name' => 'Elena',
        'last_name' => 'Vance',
        'linkedin_url' => 'https://www.linkedin.com/in/elena-vance-quant/',
    ]);
    $lead = Lead::create([
        'title' => 'Elena Vance - Quant PM',
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'linkedin_url' => 'https://www.linkedin.com/in/elena-vance-quant/',
    ]);
    $campaign = LinkedinCampaign::create([
        'name' => 'Dubstrata Institutional Quants',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_slug' => 'elena-vance-quant',
        'linkedin_url' => 'https://www.linkedin.com/in/elena-vance-quant/',
        'full_name' => 'Elena Vance',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'draft' => 'Glad it resonates, Elena. Easiest way to walk through the 16-channel schema is a 15-min call — does tomorrow at 2pm or Thursday at 11am work better?',
                        'closer_stage' => 'S',
                        'tactic_used' => 'Propose 2 Call Slots',
                        'rationale' => 'Moves warm quant lead directly to a tight booking window.',
                        'next_closing_move' => 'Confirm slot and send calendar invite immediately.',
                        'bant_zombies' => [
                            'budget' => ['status' => 'unknown', 'evidence' => null],
                            'authority' => ['status' => 'confirmed', 'evidence' => 'Quant PM'],
                            'need' => ['status' => 'confirmed', 'evidence' => 'Requested walkthrough'],
                            'timing' => ['status' => 'confirmed', 'evidence' => 'Active evaluation'],
                        ],
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $response = $this->postJson('/crm/api/v2/outreach/closer-reply-draft', [
        'platform' => 'linkedin',
        'slug' => 'elena-vance-quant',
        'participant_name' => 'Elena Vance',
        'tweak' => 'push_for_call',
        'messages' => [
            [
                'direction' => 'inbound',
                'body' => 'Interesting — would love to see how the point-in-time Parquet partitions are structured.',
                'occurred_at' => '2026-12-18T14:05:00Z',
                'timestamp_precision' => 'parsed',
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.lead_created', false)
        ->assertJsonPath('data.lead_id', $lead->id)
        ->assertJsonPath('data.tweak', 'push_for_call')
        ->assertJsonPath('data.resolved_offer.key', LinkedinCampaign::PERSONA_DUBSTRATA)
        ->assertJsonPath('data.resolved_offer.source', 'campaign');
});

test('OutreachLlmClient falls back to CloudflareWorkersAiProvider when local_openai is unreachable', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare', [
        'account_id' => 'cf-acct-123',
        'api_token' => 'cf-token-456',
        'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
        'fallback_model' => '@cf/meta/llama-3.1-8b-instruct-fast',
        'timeout' => 10,
    ]);

    Http::fake([
        'http://127.0.0.1:8080/*' => Http::response([], 503),
        'https://api.cloudflare.com/client/v4/accounts/cf-acct-123/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'response' => json_encode([
                    'draft' => 'Live Cloudflare Llama 3.3 C.L.O.S.E.R. draft!',
                    'closer_stage' => 'O',
                    'tactic_used' => 'Overview Past Pain',
                    'rationale' => 'Surfaces bottleneck before pitching.',
                    'next_closing_move' => 'Confirm urgency.',
                    'bant_zombies' => [
                        'budget' => ['status' => 'unknown', 'evidence' => null],
                        'authority' => ['status' => 'unknown', 'evidence' => null],
                        'need' => ['status' => 'confirmed', 'evidence' => 'Mentions Apollo'],
                        'timing' => ['status' => 'unknown', 'evidence' => null],
                    ],
                ]),
            ],
        ], 200),
    ]);

    $user = closerApiUser();
    $this->actingAs($user, 'sanctum');

    $response = $this->postJson('/crm/api/v2/outreach/closer-reply-draft', [
        'platform' => 'linkedin',
        'slug' => 'cf-fallback-prospect',
        'participant_name' => 'Samir Patel',
        'create_lead_if_missing' => false,
        'messages' => [
            [
                'direction' => 'inbound',
                'body' => 'Apollo is super powerful, how is yours different?',
                'occurred_at' => '2026-12-18T16:18:00Z',
                'timestamp_precision' => 'exact',
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.llm_status', 'ok')
        ->assertJsonPath('data.closer_stage', 'O')
        ->assertJsonPath('data.draft', 'Live Cloudflare Llama 3.3 C.L.O.S.E.R. draft!');
});
