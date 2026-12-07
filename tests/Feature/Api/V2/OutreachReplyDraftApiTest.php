<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function replyDraftApiUser(array $teamIds = [1], ?int $currentTeamId = 1): User
{
    return User::create([
        'name' => 'Reply Operator',
        'email' => 'reply-operator-'.uniqid().'@example.com',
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
        'reply_autonomy_mode' => 'hitl',
        'reply_confidence_threshold' => 0.88,
        'reply_autonomy_unlock_rate' => 0.95,
        'reply_booking_url' => 'https://cal.com/techfusion/15min',
        'reply_knowledge_snippet' => 'Sovereign B2B GTM harness deployed on your own infrastructure.',
    ]);

    config()->set('laravel-crm.agent.telegram_bot_token', 'test-bot-token');
    config()->set('laravel-crm.agent.telegram_admin_chat_id', '999999');
});

afterEach(function () {
    config()->set('laravel-crm.teams', false);
});

test('full HITL loop: inbox/sync triages reply -> API approve queues task -> worker claims DM -> complete marks draft sent while keeping recipient replied', function () {
    $user = replyDraftApiUser();
    $token = $user->createToken('reply-worker')->plainTextToken;

    $person = Person::create(['first_name' => 'Amara', 'last_name' => 'Okafor']);
    $lead = Lead::create([
        'title' => 'Fintech Corp - VP Growth',
        'person_id' => $person->id,
        'lead_status_id' => 1,
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'B2B Sovereign AI',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 23,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'template' => 'Hi {{first_name}}'],
            ['step' => 2, 'action' => 'dm', 'template' => 'Cold follow-up'],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/amara-okafor/',
        'profile_url' => 'https://www.linkedin.com/in/amara-okafor/',
        'normalized_handle' => 'amara-okafor',
        'normalized_linkedin_slug' => 'amara-okafor',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 1,
        'connected_at' => now()->subDay(),
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'intent' => 'INTERESTED',
                        'confidence' => 0.96,
                        'requires_escalation' => false,
                        'draft_text' => 'Great to hear Amara! Grab a 15-min slot here: https://cal.com/techfusion/15min',
                    ]),
                ],
            ]],
        ], 200),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200),
    ]);

    // 1. Worker syncs prospect reply via POST /crm/api/v2/outreach/inbox/sync
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'accepted_slugs' => [],
            'replies' => [
                ['slug' => 'amara-okafor', 'snippet' => 'Yes, would love to see how this works!'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.replied', 1);

    $draft = OutreachReplyDraft::where('recipient_id', $recipient->id)->first();
    expect($draft)->not->toBeNull()
        ->and($draft->intent)->toBe(OutreachReplyDraft::INTENT_INTERESTED)
        ->and($draft->status)->toBe(OutreachReplyDraft::STATUS_PENDING_HITL);

    // Before approval, claimNextTask must NOT return the unapproved reply
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/crm/api/v2/outreach/tasks/claim', ['worker_id' => 'worker-1'])
        ->assertOk()
        ->assertJsonPath('data', null);

    // 2. Operator approves draft via API
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson("/crm/api/v2/outreach/reply-drafts/{$draft->id}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', OutreachReplyDraft::STATUS_APPROVED)
        ->assertJsonPath('meta.metrics.approved_count', 1)
        ->assertJsonPath('meta.metrics.unedited_approval_rate', 100);

    // 3. Worker claims the approved reply as a standard `dm` task
    $claimResponse = $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/crm/api/v2/outreach/tasks/claim', ['worker_id' => 'worker-1'])
        ->assertOk();

    $claimData = $claimResponse->json('data');
    expect($claimData)->not->toBeNull()
        ->and($claimData['action'])->toBe('dm')
        ->and($claimData['recipient_external_id'])->toBe($recipient->external_id)
        ->and($claimData['message_body'])->toBe('Great to hear Amara! Grab a 15-min slot here: https://cal.com/techfusion/15min')
        ->and($claimData['metadata']['is_ai_reply'])->toBeTrue();

    // 4. Worker completes the DM task
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson("/crm/api/v2/outreach/tasks/{$recipient->external_id}/complete", [
            'lease_token' => $claimData['lease_token'],
            'sent_text' => $claimData['message_body'],
        ])
        ->assertOk();

    $draft->refresh();
    $recipient->refresh();

    expect($draft->status)->toBe(OutreachReplyDraft::STATUS_SENT)
        ->and($draft->sent_at)->not->toBeNull()
        ->and($draft->approval_outcome)->toBe(OutreachReplyDraft::STATUS_APPROVED)
        ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED);

    // Unedited approval metric still counts the sent draft!
    $metrics = app(OutreachReplyTriageService::class)->approvalMetrics();
    expect($metrics['approved_count'])->toBe(1)
        ->and($metrics['sent_count'])->toBe(1)
        ->and($metrics['unedited_approval_rate'])->toBe(100.0);
});

test('Telegram webhook callback handles approve, escalate, and discard buttons cleanly', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Telegram HITL Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/tg-prospect/',
        'profile_url' => 'https://www.linkedin.com/in/tg-prospect/',
        'normalized_handle' => 'tg-prospect',
        'normalized_linkedin_slug' => 'tg-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'replied_at' => now(),
    ]);

    $draftApprove = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'platform' => 'linkedin',
        'inbound_message_hash' => hash('sha256', 'msg-1'),
        'inbound_text' => 'Interested in learning more.',
        'intent' => OutreachReplyDraft::INTENT_INTERESTED,
        'confidence' => 0.94,
        'draft_text' => 'Happy to share a quick demo!',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    $draftEscalate = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'platform' => 'linkedin',
        'inbound_message_hash' => hash('sha256', 'msg-2'),
        'inbound_text' => 'Need custom enterprise SLA.',
        'intent' => OutreachReplyDraft::INTENT_QUESTION,
        'confidence' => 0.85,
        'draft_text' => 'Let me connect you with our founder.',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    $draftDiscard = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'platform' => 'linkedin',
        'inbound_message_hash' => hash('sha256', 'msg-3'),
        'inbound_text' => 'Thanks!',
        'intent' => OutreachReplyDraft::INTENT_OOO,
        'confidence' => 0.90,
        'draft_text' => 'Speak soon!',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $this->postJson('/p/agent/telegram/webhook', [
        'callback_query' => [
            'id' => 'cb-1',
            'data' => "reply_draft:approve:{$draftApprove->id}",
            'message' => ['message_id' => 101, 'chat' => ['id' => '999999']],
        ],
    ])->assertOk()->assertJsonPath('ok', true);

    $this->postJson('/p/agent/telegram/webhook', [
        'callback_query' => [
            'id' => 'cb-2',
            'data' => "reply_draft:escalate:{$draftEscalate->id}",
            'message' => ['message_id' => 102, 'chat' => ['id' => '999999']],
        ],
    ])->assertOk();

    $this->postJson('/p/agent/telegram/webhook', [
        'callback_query' => [
            'id' => 'cb-3',
            'data' => "reply_draft:discard:{$draftDiscard->id}",
            'message' => ['message_id' => 103, 'chat' => ['id' => '999999']],
        ],
    ])->assertOk();

    expect($draftApprove->fresh()->status)->toBe(OutreachReplyDraft::STATUS_APPROVED)
        ->and($draftEscalate->fresh()->status)->toBe(OutreachReplyDraft::STATUS_ESCALATED)
        ->and($draftDiscard->fresh()->status)->toBe(OutreachReplyDraft::STATUS_DISCARDED);
});

test('tracks unedited approval rate toward the 95% autonomy unlock gate and exposes it on API and analytics', function () {
    $user = replyDraftApiUser();
    $token = $user->createToken('metrics-reader')->plainTextToken;

    $campaign = LinkedinCampaign::create([
        'name' => 'Unlock Gate Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/gate-test/',
        'profile_url' => 'https://www.linkedin.com/in/gate-test/',
        'normalized_handle' => 'gate-test',
        'normalized_linkedin_slug' => 'gate-test',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'replied_at' => now(),
    ]);

    // Seed 18 approved (mix of approved + sent with approval_outcome=approved), 1 edited_approved, 1 escalated => 18/20 = 90.0%
    for ($i = 1; $i <= 18; $i++) {
        OutreachReplyDraft::create([
            'recipient_id' => $recipient->id,
            'campaign_id' => $campaign->id,
            'platform' => 'linkedin',
            'inbound_message_hash' => hash('sha256', "approved-{$i}"),
            'inbound_text' => "Reply {$i}",
            'intent' => OutreachReplyDraft::INTENT_INTERESTED,
            'confidence' => 0.95,
            'draft_text' => "Draft {$i}",
            'status' => $i <= 10 ? OutreachReplyDraft::STATUS_SENT : OutreachReplyDraft::STATUS_APPROVED,
            'approval_outcome' => OutreachReplyDraft::STATUS_APPROVED,
            'approved_at' => now(),
        ]);
    }

    $draftToEdit = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'platform' => 'linkedin',
        'inbound_message_hash' => hash('sha256', 'edited-1'),
        'inbound_text' => 'Need more info.',
        'intent' => OutreachReplyDraft::INTENT_QUESTION,
        'confidence' => 0.91,
        'draft_text' => 'Original draft text.',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    $draftToEscalate = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'platform' => 'linkedin',
        'inbound_message_hash' => hash('sha256', 'escalated-1'),
        'inbound_text' => 'Send custom quote.',
        'intent' => OutreachReplyDraft::INTENT_QUESTION,
        'confidence' => 0.91,
        'draft_text' => 'Draft quote.',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson("/crm/api/v2/outreach/reply-drafts/{$draftToEdit->id}/approve", [
            'draft_text' => 'Human-edited draft text.',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', OutreachReplyDraft::STATUS_EDITED_APPROVED);

    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson("/crm/api/v2/outreach/reply-drafts/{$draftToEscalate->id}/escalate", [
            'reason' => 'custom_pricing',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', OutreachReplyDraft::STATUS_ESCALATED)
        ->assertJsonPath('meta.metrics.approved_count', 18)
        ->assertJsonPath('meta.metrics.edited_approved_count', 1)
        ->assertJsonPath('meta.metrics.escalated_count', 1)
        ->assertJsonPath('meta.metrics.unedited_approval_rate', 90)
        ->assertJsonPath('meta.metrics.autonomy_unlocked', false);

    // Add 20 more unedited approvals => 38 / 40 = 95.0% -> autonomy unlocked!
    for ($i = 19; $i <= 38; $i++) {
        OutreachReplyDraft::create([
            'recipient_id' => $recipient->id,
            'campaign_id' => $campaign->id,
            'platform' => 'linkedin',
            'inbound_message_hash' => hash('sha256', "approved-{$i}"),
            'inbound_text' => "Reply {$i}",
            'intent' => OutreachReplyDraft::INTENT_QUESTION,
            'confidence' => 0.95,
            'draft_text' => "Draft {$i}",
            'status' => OutreachReplyDraft::STATUS_APPROVED,
            'approval_outcome' => OutreachReplyDraft::STATUS_APPROVED,
            'approved_at' => now(),
        ]);
    }

    Http::fake([
        'http://127.0.0.1:8080/health' => Http::response(['status' => 'ok'], 200),
        'http://127.0.0.1:8080/v1/models' => Http::response(['data' => [['id' => 'Qwen3-4B-Instruct-2507-Q4_0']]], 200),
    ]);

    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/crm/api/v2/outreach/reply-drafts')
        ->assertOk()
        ->assertJsonPath('meta.metrics.unedited_approval_rate', 95)
        ->assertJsonPath('meta.metrics.autonomy_unlocked', true);

    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/crm/api/v2/outreach/analytics')
        ->assertOk()
        ->assertJsonPath('data.reply_autonomy.unedited_approval_rate', 95)
        ->assertJsonPath('data.reply_autonomy.autonomy_unlocked', true);
});

test('autonomous mode auto-queues safe reply directly for worker claim without human approval', function () {
    config()->set('laravel-crm.outreach_ai.reply_autonomy_mode', 'autonomous');

    $user = replyDraftApiUser();
    $token = $user->createToken('auto-worker')->plainTextToken;

    $campaign = LinkedinCampaign::create([
        'name' => 'Autonomous Mode Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 23,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/auto-prospect/',
        'profile_url' => 'https://www.linkedin.com/in/auto-prospect/',
        'normalized_handle' => 'auto-prospect',
        'normalized_linkedin_slug' => 'auto-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 1,
        'connected_at' => now()->subDay(),
    ]);

    // Unlock the 95% unedited approval-rate gate prior to testing autonomous worker claiming.
    for ($i = 0; $i < 20; $i++) {
        OutreachReplyDraft::create([
            'team_id' => $recipient->team_id,
            'recipient_id' => $recipient->id,
            'campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'inbound_message_hash' => hash('sha256', "api-auto-seed-{$i}"),
            'inbound_text' => "Seed inbound {$i}",
            'intent' => OutreachReplyDraft::INTENT_QUESTION,
            'confidence' => 0.96,
            'draft_text' => "Seed draft {$i}",
            'status' => OutreachReplyDraft::STATUS_SENT,
            'approval_outcome' => OutreachReplyDraft::STATUS_APPROVED,
        ]);
    }

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'intent' => 'REFERRAL',
                        'confidence' => 0.92,
                        'requires_escalation' => false,
                        'draft_text' => 'Thanks for the pointer — appreciate you connecting me with your VP of Sales!',
                    ]),
                ],
            ]],
        ], 200),
        'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'accepted_slugs' => [],
            'replies' => [
                ['slug' => 'auto-prospect', 'snippet' => 'You should speak to our VP of Sales Sarah instead.'],
            ],
        ])
        ->assertOk();

    // Immediately claimable without HITL approval!
    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/crm/api/v2/outreach/tasks/claim', ['worker_id' => 'worker-auto'])
        ->assertOk()
        ->assertJsonPath('data.action', 'dm')
        ->assertJsonPath('data.message_body', 'Thanks for the pointer — appreciate you connecting me with your VP of Sales!');
});
