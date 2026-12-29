<?php

use Carbon\Carbon;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function linkedinApiUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'LinkedIn API User',
        'email' => 'linkedin-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ], $attributes));
}

function linkedinApiHeaders(User $user, ?int $teamId = null, array $extra = []): array
{
    $token = $user->createToken('chrome-extension')->plainTextToken;

    $headers = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];

    if ($teamId !== null) {
        $headers['X-Team-ID'] = (string) $teamId;
    }

    return array_merge($headers, $extra);
}

function makeActiveCampaign(array $overrides = []): LinkedinCampaign
{
    return LinkedinCampaign::create(array_merge([
        'name' => 'Founders Q2',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 15,
        'daily_dm_limit' => 30,
        'weekly_connect_limit' => 80,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            [
                'step' => 1,
                'action' => 'connect',
                'body' => 'Hi {{first_name}}, would love to connect!',
            ],
            [
                'step' => 2,
                'action' => 'dm',
                'delay_hours' => 24,
                'body' => 'Thanks for connecting {{first_name}}!',
            ],
        ],
    ], $overrides));
}

function makeDueRecipient(LinkedinCampaign $campaign, array $overrides = []): LinkedinCampaignRecipient
{
    $slug = $overrides['normalized_linkedin_slug'] ?? 'jane-doe-'.uniqid();

    return LinkedinCampaignRecipient::create(array_merge([
        'team_id' => $campaign->team_id,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/'.$slug.'/',
        'normalized_linkedin_slug' => $slug,
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'next_action_at' => now()->subMinute(),
    ], $overrides));
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00', 'UTC'));

    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

afterEach(function () {
    Carbon::setTestNow();
    config()->set('laravel-crm.teams', false);
    config()->set('laravel-crm.api.allow_chrome_extensions', true);
    config()->set('laravel-crm.api.allowed_extension_ids', []);
});

test('all linkedin outreach endpoints reject unauthenticated requests with 401', function () {
    $uuid = (string) Str::uuid();

    $this->getJson('/crm/api/v2/linkedin/status')->assertStatus(401);
    $this->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-1'])->assertStatus(401);
    $this->postJson("/crm/api/v2/linkedin/tasks/{$uuid}/complete", ['lease_token' => 'tok'])->assertStatus(401);
    $this->postJson("/crm/api/v2/linkedin/tasks/{$uuid}/fail", ['lease_token' => 'tok', 'error_code' => 'transient_dom_error'])->assertStatus(401);
    $this->postJson('/crm/api/v2/linkedin/inbox/sync', ['accepted_slugs' => [], 'replies' => []])->assertStatus(401);
    $this->postJson('/crm/api/v2/linkedin/circuit-breaker/reset')->assertStatus(401);
});

test('GET linkedin/status returns active campaigns, quotas, due count, and updates heartbeat', function () {
    $user = linkedinApiUser();
    $campaign = makeActiveCampaign(['total_recipients' => 2]);
    makeDueRecipient($campaign);
    makeDueRecipient($campaign, ['next_action_at' => now()->addHour()]);

    $response = $this->withHeaders(linkedinApiHeaders($user))
        ->getJson('/crm/api/v2/linkedin/status?worker_id=chrome-ext-1');

    $response->assertOk();
    $data = $response->json('data');

    expect($data['worker_id'])->toBe('chrome-ext-1');
    expect($data['heartbeat_at'])->not->toBeNull();
    expect($data['active_campaigns_count'])->toBe(1);
    expect($data['active_campaigns'][0]['id'])->toBe($campaign->external_id);
    expect($data['due_tasks_count'])->toBe(1);
    expect($data['remaining_today'])->toBe(['connect' => 15, 'dm' => 30]);
    expect($data['next_eligible_at'])->toBeNull();
    expect($data['circuit_broken'])->toBeFalse();
    expect($data['circuit_broken_reason'])->toBeNull();

    expect($campaign->fresh()->last_worker_heartbeat_at)->not->toBeNull();
});

test('POST linkedin/tasks/claim leases the next due task and returns meta when nothing is eligible', function () {
    $user = linkedinApiUser();
    $person = Person::create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $lead = Lead::create([
        'title' => 'Ada Lead',
        'person_id' => $person->id,
        'linkedin' => 'https://www.linkedin.com/in/ada-lovelace/',
    ]);
    $campaign = makeActiveCampaign();
    $recipient = makeDueRecipient($campaign, [
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_url' => 'https://www.linkedin.com/in/ada-lovelace/',
        'normalized_linkedin_slug' => 'ada-lovelace',
    ]);

    $claimResponse = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'worker_id' => 'ext-worker-1',
            'lease_seconds' => 180,
        ]);

    $claimResponse->assertOk();
    $task = $claimResponse->json('data');

    expect($task['recipient_external_id'])->toBe($recipient->external_id);
    expect($task['lease_token'])->toBeString()->not->toBeEmpty();
    expect($task['action'])->toBe('connect');
    expect($task['step'])->toBe(1);
    expect($task['linkedin_url'])->toBe('https://www.linkedin.com/in/ada-lovelace/');
    expect($task['message_body'])->toBe('Hi Ada, would love to connect!');
    expect($task['person_name'])->toBe('Ada Lovelace');

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_LEASED);
    expect($recipient->worker_id)->toBe('ext-worker-1');

    // Second claim has nothing left due.
    $emptyResponse = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'worker_id' => 'ext-worker-1',
        ]);

    $emptyResponse->assertOk();
    expect($emptyResponse->json('data'))->toBeNull();
    expect($emptyResponse->json('meta.reason'))->toBe('no_due_tasks');
});

test('POST linkedin/tasks/claim validates worker_id and lease_seconds bounds', function () {
    $user = linkedinApiUser();

    $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'lease_seconds' => 10,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['worker_id', 'lease_seconds']);
});

test('POST linkedin/tasks/{recipient}/complete rejects invalid lease_token with 409 and completes valid lease', function () {
    $user = linkedinApiUser();
    $campaign = makeActiveCampaign();
    $recipient = makeDueRecipient($campaign);

    $claim = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-1'])
        ->json('data');

    // Invalid lease token -> 409 Conflict
    $this->withHeaders(linkedinApiHeaders($user))
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/complete", [
            'lease_token' => 'wrong-token',
            'sent_text' => 'Hi there!',
        ])
        ->assertStatus(409);

    // Valid lease token -> 200 OK
    $complete = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/complete", [
            'lease_token' => $claim['lease_token'],
            'sent_text' => 'Hi there, connecting from CRM!',
            'metadata' => ['dom_version' => '2026.1'],
        ]);

    $complete->assertOk();
    expect($complete->json('data.id'))->toBe($recipient->external_id);
    expect($complete->json('data.status'))->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT);
    expect($complete->json('data.current_step'))->toBe(1);
    expect($complete->json('data.connect_sent_at'))->not->toBeNull();

    $event = LinkedinOutreachEvent::query()
        ->where('linkedin_campaign_recipient_id', $recipient->id)
        ->where('action', LinkedinOutreachEvent::ACTION_CONNECT_SENT)
        ->first();

    expect($event)->not->toBeNull();
    expect($event->payload['sent_text'])->toBe('Hi there, connecting from CRM!');
    expect($event->payload['dom_version'])->toBe('2026.1');
});

test('POST linkedin/tasks/{recipient}/fail trips circuit breaker on captcha_detected and reset restores campaign', function () {
    $user = linkedinApiUser();
    $campaign = makeActiveCampaign();
    $recipient = makeDueRecipient($campaign);

    $claim = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-1'])
        ->json('data');

    // Reject unknown error_code
    $this->withHeaders(linkedinApiHeaders($user))
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => $claim['lease_token'],
            'error_code' => 'made_up_error',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['error_code']);

    // Reject wrong lease_token
    $this->withHeaders(linkedinApiHeaders($user))
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => 'wrong-token',
            'error_code' => 'captcha_detected',
        ])
        ->assertStatus(409);

    // Valid captcha_detected trips circuit breaker
    $failResponse = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => $claim['lease_token'],
            'error_code' => 'captcha_detected',
            'error_message' => 'Arkose challenge appeared',
        ]);

    $failResponse->assertOk();
    expect($failResponse->json('data.circuit_broken'))->toBeTrue();
    expect($failResponse->json('data.circuit_broken_reason'))->toBe('captcha_detected');
    expect($failResponse->json('data.status'))->toBe(LinkedinCampaignRecipient::STATUS_QUEUED);

    expect($campaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_CIRCUIT_BROKEN);

    // Status reflects circuit breaker
    $status = $this->withHeaders(linkedinApiHeaders($user))
        ->getJson('/crm/api/v2/linkedin/status')
        ->assertOk()
        ->json('data');
    expect($status['circuit_broken'])->toBeTrue();
    expect($status['circuit_broken_reason'])->toBe('captcha_detected');

    // Reset without resume -> paused (and clears stale circuit-breaker error fields on queued recipients)
    $resetPaused = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/circuit-breaker/reset');

    $resetPaused->assertOk();
    expect($resetPaused->json('data.reset_count'))->toBe(1);
    expect($resetPaused->json('data.status'))->toBe(LinkedinCampaign::STATUS_PAUSED);
    expect($campaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_PAUSED);
    expect($campaign->fresh()->circuit_broken_reason)->toBeNull();
    expect($recipient->fresh()->last_error_code)->toBeNull();
    expect($recipient->fresh()->last_error_message)->toBeNull();

    // Trip again and reset with resume: true -> active
    $campaign->update([
        'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
        'circuit_broken_at' => now(),
        'circuit_broken_reason' => 'rate_limited',
    ]);

    $resetActive = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/circuit-breaker/reset', ['resume' => true]);

    $resetActive->assertOk();
    expect($resetActive->json('data.status'))->toBe(LinkedinCampaign::STATUS_ACTIVE);
    expect($campaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_ACTIVE);
});

test('POST linkedin/inbox/sync updates accepted connections, replies, and lead relay_status', function () {
    $user = linkedinApiUser();
    $campaign = makeActiveCampaign();

    $acceptedRecipient = makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'accepted-prospect',
        'linkedin_url' => 'https://www.linkedin.com/in/accepted-prospect/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'current_step' => 1,
        'next_action_at' => null,
    ]);

    $repliedLead = Lead::create([
        'title' => 'Engaged Lead',
        'linkedin' => 'https://www.linkedin.com/in/replied-prospect/',
    ]);
    $repliedRecipient = makeDueRecipient($campaign, [
        'lead_id' => $repliedLead->id,
        'normalized_linkedin_slug' => 'replied-prospect',
        'linkedin_url' => 'https://www.linkedin.com/in/replied-prospect/',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
    ]);

    $response = $this->withHeaders(linkedinApiHeaders($user))
        ->postJson('/crm/api/v2/linkedin/inbox/sync', [
            'accepted_slugs' => ['accepted-prospect'],
            'replies' => [
                [
                    'slug' => 'replied-prospect',
                    'snippet' => 'Sounds interesting, let us chat Thursday!',
                    'replied_at' => '2026-06-10T09:45:00Z',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data'))->toBe([
        'accepted' => 1,
        'replied' => 1,
        'outbound_synced' => 0,
        'comment_replies_unlocked' => 0,
        'updated_recipients' => 2,
    ]);

    expect($acceptedRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED);
    expect($repliedRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED);
    expect($repliedLead->fresh()->relay_status)->toBe('engaged');
});

test('linkedin outreach endpoints enforce strict team scoping', function () {
    config()->set('laravel-crm.teams', true);

    $teamAUser = linkedinApiUser([
        'current_team_id' => 1,
        'team_ids' => json_encode([1]),
    ]);

    $campaignA = makeActiveCampaign(['name' => 'Team A Campaign', 'team_id' => 1]);
    $campaignB = makeActiveCampaign(['name' => 'Team B Campaign', 'team_id' => 2]);

    $recipientA = makeDueRecipient($campaignA, ['team_id' => 1, 'normalized_linkedin_slug' => 'team-a-lead']);
    $recipientB = makeDueRecipient($campaignB, ['team_id' => 2, 'normalized_linkedin_slug' => 'team-b-lead']);

    // Status only shows Team A's campaign
    $status = $this->withHeaders(linkedinApiHeaders($teamAUser))
        ->getJson('/crm/api/v2/linkedin/status')
        ->assertOk()
        ->json('data');

    expect($status['active_campaigns_count'])->toBe(1);
    expect($status['active_campaigns'][0]['id'])->toBe($campaignA->external_id);
    expect($status['due_tasks_count'])->toBe(1);

    // Claim only leases Team A's recipient
    $claimed = $this->withHeaders(linkedinApiHeaders($teamAUser))
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-a'])
        ->assertOk()
        ->json('data');

    expect($claimed['recipient_external_id'])->toBe($recipientA->external_id);

    // Attempting to complete Team B's recipient returns 404
    $this->withHeaders(linkedinApiHeaders($teamAUser))
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipientB->external_id}/complete", [
            'lease_token' => 'any-token',
        ])
        ->assertStatus(404);

    // Passing X-Team-ID for a non-member team returns 403
    $this->withHeaders(linkedinApiHeaders($teamAUser, teamId: 2))
        ->getJson('/crm/api/v2/linkedin/status')
        ->assertStatus(403);
});

test('CORS middleware allows chrome-extension origins safely without weakening auth', function () {
    $extensionOrigin = 'chrome-extension://abcdefghijklmnopabcdefghijklmnop';

    // Preflight OPTIONS succeeds without Bearer token and returns exact extension origin
    $preflight = $this->withHeaders([
        'Origin' => $extensionOrigin,
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'Authorization, Content-Type, X-Team-ID',
    ])->options('/crm/api/v2/linkedin/tasks/claim');

    $preflight->assertStatus(204);
    expect($preflight->headers->get('Access-Control-Allow-Origin'))->toBe($extensionOrigin);
    expect($preflight->headers->get('Access-Control-Allow-Headers'))->toContain('Authorization');
    expect($preflight->headers->get('Access-Control-Allow-Credentials'))->toBeNull();

    // Unauthenticated GET with extension origin is still 401 (auth not weakened), with CORS header attached
    $unauth = $this->withHeaders(['Origin' => $extensionOrigin])
        ->getJson('/crm/api/v2/linkedin/status');
    $unauth->assertStatus(401);
    expect($unauth->headers->get('Access-Control-Allow-Origin'))->toBe($extensionOrigin);

    // Arbitrary web origin receives NO Access-Control-Allow-Origin
    $user = linkedinApiUser();
    $evil = $this->withHeaders(linkedinApiHeaders($user, extra: ['Origin' => 'https://evil.example']))
        ->getJson('/crm/api/v2/linkedin/status');
    $evil->assertOk();
    expect($evil->headers->get('Access-Control-Allow-Origin'))->toBeNull();

    // Configured allowlist blocks unlisted extension IDs
    config()->set('laravel-crm.api.allowed_extension_ids', ['zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz']);
    $blockedExt = $this->withHeaders(linkedinApiHeaders($user, extra: ['Origin' => $extensionOrigin]))
        ->getJson('/crm/api/v2/linkedin/status');
    $blockedExt->assertOk();
    expect($blockedExt->headers->get('Access-Control-Allow-Origin'))->toBeNull();
});

test('API v2 supports step_messages on claim, completed_step on complete, step_already_sent on fail, and outbound inbox sync', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);

    $campaign = makeActiveCampaign([
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}}!'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'DM 1 for {{first_name}}'],
            ['step' => 3, 'action' => 'dm', 'delay_hours' => 24, 'body' => 'DM 2 for {{first_name}}'],
            ['step' => 4, 'action' => 'dm', 'delay_hours' => 48, 'body' => 'DM 3 for {{first_name}}'],
        ],
    ]);

    $person = Person::create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    $recipient = makeDueRecipient($campaign, [
        'person_id' => $person->id,
        'normalized_linkedin_slug' => 'grace-hopper',
        'linkedin_url' => 'https://www.linkedin.com/in/grace-hopper/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connected_at' => now()->subHour(),
    ]);

    // 1. Claim includes step_messages and outbound_messages_count
    $claim = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-copilot'])
        ->assertOk()
        ->json('data');

    expect($claim['action'])->toBe('dm')
        ->and($claim['step'])->toBe(2)
        ->and($claim['outbound_messages_count'])->toBe(0)
        ->and($claim['step_messages'])->toHaveCount(3)
        ->and($claim['step_messages'][0]['label'])->toBe('DM 1')
        ->and($claim['step_messages'][0]['body'])->toBe('DM 1 for Grace');

    // 2. Fail with step_already_sent reconciles forward instead of failing
    $fail = $this->withHeaders($headers)
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => $claim['lease_token'],
            'error_code' => 'step_already_sent',
            'error_message' => 'Intro already sent',
            'metadata' => [
                'prior_outbound_count' => 1,
                'last_sender' => 'self',
                'last_outbound_snippet' => 'DM 1 for Grace',
            ],
        ])
        ->assertOk()
        ->json('data');

    expect($fail['status'])->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($fail['current_step'])->toBe(2)
        ->and($fail['outbound_messages_count'])->toBe(1)
        ->and($fail['last_error_code'])->toBeNull();

    // 3. Manual outbound DM via inbox/sync advances to step 3 and deduplicates on retry
    $sync1 = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/inbox/sync', [
            'outbound' => [
                [
                    'slug' => 'grace-hopper',
                    'snippet' => 'You: DM 2 for Grace manually sent',
                    'sent_at' => now()->toIso8601String(),
                ],
            ],
        ])
        ->assertOk()
        ->json('data');

    expect($sync1)->toBe([
        'accepted' => 0,
        'replied' => 0,
        'outbound_synced' => 1,
        'comment_replies_unlocked' => 0,
        'updated_recipients' => 1,
    ]);
    expect($recipient->fresh()->current_step)->toBe(3);

    $sync2 = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/inbox/sync', [
            'outbound' => [
                [
                    'slug' => 'grace-hopper',
                    'snippet' => 'DM 2 for Grace manually sent',
                ],
            ],
        ])
        ->assertOk()
        ->json('data');

    expect($sync2['outbound_synced'])->toBe(0);
});

test('GET linkedin/status reclaims expired leases so stale leased recipients return to due_tasks_count', function () {
    $user = linkedinApiUser();
    $campaign = makeActiveCampaign(['total_recipients' => 1]);
    $recipient = makeDueRecipient($campaign, [
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'expired-tok',
        'leased_at' => now()->subMinutes(10),
        'lease_expires_at' => now()->subMinutes(5),
        'worker_id' => 'ext-stalled',
    ]);

    $response = $this->withHeaders(linkedinApiHeaders($user))
        ->getJson('/crm/api/v2/linkedin/status?worker_id=ext-recovered');

    $response->assertOk();
    expect($response->json('data.due_tasks_count'))->toBe(1);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($recipient->lease_token)->toBeNull()
        ->and($recipient->lease_expires_at)->toBeNull();
});

test('status and claim support action_filter for connect-only and dm-only outreach modes', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);
    $campaign = makeActiveCampaign(['total_recipients' => 2]);

    $queuedConnect = makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'connect-only-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
    ]);
    $readyDm = makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'dm-only-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connected_at' => now()->subHour(),
    ]);

    // Status due_tasks_count respects action_filter
    expect($this->withHeaders($headers)->getJson('/crm/api/v2/linkedin/status')->json('data.due_tasks_count'))->toBe(2);
    expect($this->withHeaders($headers)->getJson('/crm/api/v2/linkedin/status?action_filter=connect')->json('data.due_tasks_count'))->toBe(1);
    expect($this->withHeaders($headers)->getJson('/crm/api/v2/linkedin/status?action_filter=dm')->json('data.due_tasks_count'))->toBe(1);

    // Connect-only claim skips ready DM and claims queued connect
    $connectClaim = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'worker_id' => 'ext-connect-mode',
            'action_filter' => 'connect',
        ])
        ->assertOk()
        ->json('data');

    expect($connectClaim['recipient_external_id'])->toBe($queuedConnect->external_id)
        ->and($connectClaim['action'])->toBe('connect');

    // Second connect-only claim returns null even though a DM is still due
    $emptyConnect = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'worker_id' => 'ext-connect-mode',
            'action_filter' => 'connect',
        ])
        ->assertOk();
    expect($emptyConnect->json('data'))->toBeNull()
        ->and($emptyConnect->json('meta.reason'))->toBe('no_due_tasks');

    // DM-only claim claims the connected recipient
    $dmClaim = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'worker_id' => 'ext-dm-mode',
            'action_filter' => 'dm',
        ])
        ->assertOk()
        ->json('data');

    expect($dmClaim['recipient_external_id'])->toBe($readyDm->external_id)
        ->and($dmClaim['action'])->toBe('dm');
});

test('POST linkedin/tasks/claim does not sleep until tomorrow when only connects are capped and DM quota remains', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);

    $campaign = makeActiveCampaign([
        'daily_connect_limit' => 1,
        'daily_dm_limit' => 10,
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'UTC',
    ]);

    // Exhaust daily connect limit (1/1), leaving DMs allowed (0/10).
    LinkedinOutreachEvent::create([
        'team_id' => $campaign->team_id,
        'linkedin_campaign_id' => $campaign->id,
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'step' => 1,
        'occurred_at' => now()->subMinutes(5),
    ]);

    // Due queued connect recipient (cannot run due to connect cap) + upcoming DM due in 15 min.
    makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'capped-connect-user',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
    ]);
    $upcomingDmAt = now()->addMinutes(15);
    makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'upcoming-dm-user',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connected_at' => now()->subHour(),
        'next_action_at' => $upcomingDmAt,
    ]);

    $response = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-mixed-mode'])
        ->assertOk();

    expect($response->json('data'))->toBeNull()
        ->and($response->json('meta.reason'))->toBe('no_due_tasks')
        ->and($response->json('meta.next_eligible_at'))->toBe($upcomingDmAt->utc()->toIso8601String());

    // When action_filter=connect explicitly, it returns the connect quota block reason and next day window.
    $connectOnly = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'worker_id' => 'ext-connect-mode',
            'action_filter' => 'connect',
        ])
        ->assertOk();

    expect($connectOnly->json('data'))->toBeNull()
        ->and($connectOnly->json('meta.reason'))->toBe('daily_connect_limit_reached');
});

test('POST linkedin/tasks/claim returns earlier blocked connect reset instead of far-future scheduled DM', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);

    $campaign = makeActiveCampaign([
        'daily_connect_limit' => 1,
        'daily_dm_limit' => 10,
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'UTC',
    ]);

    // Exhaust daily connect limit (1/1), leaving DMs allowed (0/10).
    LinkedinOutreachEvent::create([
        'team_id' => $campaign->team_id,
        'linkedin_campaign_id' => $campaign->id,
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'step' => 1,
        'occurred_at' => now()->subMinutes(5),
    ]);

    // Due queued connect waiting right now + scheduled DM 72 hours from now.
    makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'waiting-connect-user',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
    ]);
    makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'far-future-dm-user',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
        'connected_at' => now()->subDays(2),
        'last_dm_sent_at' => now()->subHour(),
        'next_action_at' => now()->addHours(72),
    ]);

    $response = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-mixed-sleep'])
        ->assertOk();

    // Next eligible time must be tomorrow 08:00 UTC (22h away), NOT +72h.
    $expectedReset = Carbon::parse('2026-06-11 08:00:00', 'UTC')->toIso8601String();
    expect($response->json('data'))->toBeNull()
        ->and($response->json('meta.reason'))->toBe('daily_connect_limit_reached')
        ->and($response->json('meta.next_eligible_at'))->toBe($expectedReset);
});

test('POST linkedin/tasks/{recipient}/fail with operator_cancelled releases lease cleanly without backoff', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);
    $campaign = makeActiveCampaign();
    $dueAt = now()->subMinutes(10);
    $recipient = makeDueRecipient($campaign, ['next_action_at' => $dueAt]);

    $claim = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-cancel'])
        ->assertOk()
        ->json('data');

    $fail = $this->withHeaders($headers)
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => $claim['lease_token'],
            'error_code' => 'operator_cancelled',
            'error_message' => 'Cancelled by operator in Co-Pilot mode.',
        ])
        ->assertOk()
        ->json('data');

    expect($fail['status'])->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($fail['attempt_count'])->toBe(0);

    $fresh = $recipient->fresh();
    expect($fresh->lease_token)->toBeNull()
        ->and($fresh->next_action_at->equalTo($dueAt))->toBeTrue();
});

test('GET linkedin/status with action_filter counts queued recipients of DM-first campaigns under dm instead of connect', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);
    $campaign = makeActiveCampaign([
        'total_recipients' => 1,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Direct DM for {{first_name}}'],
        ],
    ]);

    makeDueRecipient($campaign, [
        'normalized_linkedin_slug' => 'dm-first-queued-user',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
    ]);

    expect($this->withHeaders($headers)->getJson('/crm/api/v2/linkedin/status?action_filter=connect')->json('data.due_tasks_count'))->toBe(0)
        ->and($this->withHeaders($headers)->getJson('/crm/api/v2/linkedin/status?action_filter=dm')->json('data.due_tasks_count'))->toBe(1);
});

test('POST linkedin/limits applies account-wide limits to draft campaigns as well as active and paused campaigns', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);

    $activeCampaign = makeActiveCampaign([
        'name' => 'Active Campaign',
        'daily_connect_limit' => 15,
        'weekly_connect_limit' => 80,
        'daily_dm_limit' => 30,
    ]);
    $draftCampaign = makeActiveCampaign([
        'name' => 'Draft Campaign',
        'status' => LinkedinCampaign::STATUS_DRAFT,
        'daily_connect_limit' => 15,
        'weekly_connect_limit' => 80,
        'daily_dm_limit' => 30,
    ]);
    $completedCampaign = makeActiveCampaign([
        'name' => 'Completed Campaign',
        'status' => LinkedinCampaign::STATUS_COMPLETED,
        'daily_connect_limit' => 15,
        'weekly_connect_limit' => 80,
        'daily_dm_limit' => 30,
    ]);

    $response = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/limits', [
            'daily_connect_limit' => 100,
            'weekly_connect_limit' => 500,
            'daily_dm_limit' => 200,
        ])
        ->assertOk();

    expect($response->json('data.updated_count'))->toBe(2)
        ->and($activeCampaign->fresh()->weekly_connect_limit)->toBe(500)
        ->and($draftCampaign->fresh()->daily_connect_limit)->toBe(100)
        ->and($draftCampaign->fresh()->weekly_connect_limit)->toBe(500)
        ->and($draftCampaign->fresh()->daily_dm_limit)->toBe(200)
        ->and($completedCampaign->fresh()->weekly_connect_limit)->toBe(80);
});

test('POST outreach/inbox/sync matches recently accepted connect_sent recipients by accepted_names and ignores ambiguous duplicates', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);
    $campaign = makeActiveCampaign();

    $uniquePerson = Person::create(['first_name' => 'Jose', 'last_name' => 'Garcia']);
    $uniqueRecipient = makeDueRecipient($campaign, [
        'person_id' => $uniquePerson->id,
        'linkedin_url' => 'https://www.linkedin.com/in/jose-garcia-macro/',
        'normalized_linkedin_slug' => 'jose-garcia-macro',
        'normalized_handle' => 'jose-garcia-macro',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'current_step' => 1,
        'connect_sent_at' => now()->subHours(6),
        'next_action_at' => null,
    ]);

    $dupPersonA = Person::create(['first_name' => 'Alex', 'last_name' => 'Smith']);
    $dupRecipientA = makeDueRecipient($campaign, [
        'person_id' => $dupPersonA->id,
        'linkedin_url' => 'https://www.linkedin.com/in/alex-smith-1/',
        'normalized_linkedin_slug' => 'alex-smith-1',
        'normalized_handle' => 'alex-smith-1',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'current_step' => 1,
        'connect_sent_at' => now()->subHours(5),
        'next_action_at' => null,
    ]);

    $dupPersonB = Person::create(['first_name' => 'Alex', 'last_name' => 'Smith']);
    $dupRecipientB = makeDueRecipient($campaign, [
        'person_id' => $dupPersonB->id,
        'linkedin_url' => 'https://www.linkedin.com/in/alex-smith-2/',
        'normalized_linkedin_slug' => 'alex-smith-2',
        'normalized_handle' => 'alex-smith-2',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'current_step' => 1,
        'connect_sent_at' => now()->subHours(4),
        'next_action_at' => null,
    ]);

    $replyPerson = Person::create(['first_name' => 'Nadia', 'last_name' => 'Khumalo']);
    $replyRecipient = makeDueRecipient($campaign, [
        'person_id' => $replyPerson->id,
        'linkedin_url' => 'https://www.linkedin.com/in/nadia-khumalo/',
        'normalized_linkedin_slug' => 'nadia-khumalo',
        'normalized_handle' => 'nadia-khumalo',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connect_sent_at' => now()->subDay(),
        'connected_at' => now()->subHours(12),
    ]);

    $response = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'accepted_slugs' => [],
            'accepted_names' => ['José García, CFA', 'Alex Smith'],
            'replies' => [
                [
                    'participant_name' => 'Nadia Khumalo',
                    'snippet' => 'Happy to chat this week!',
                ],
            ],
            'outbound' => [],
        ])
        ->assertOk();

    expect($response->json('data.accepted'))->toBe(1)
        ->and($response->json('data.replied'))->toBe(1)
        ->and($uniqueRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($uniqueRecipient->fresh()->connected_at)->not->toBeNull()
        ->and($uniqueRecipient->fresh()->next_action_at)->not->toBeNull()
        ->and($dupRecipientA->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT)
        ->and($dupRecipientB->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT)
        ->and($replyRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED);
});

test('POST outreach/inbox/sync does not advance current_step for historical outbound messages sent before last_dm_sent_at', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);
    $campaign = makeActiveCampaign([
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'First DM'],
            ['step' => 3, 'action' => 'follow_up', 'delay_hours' => 72, 'body' => 'Follow up 1'],
        ],
    ]);

    $lastDmAt = now()->subMinutes(40);
    $scheduledNextAt = $lastDmAt->copy()->addHours(72);

    $recipient = makeDueRecipient($campaign, [
        'linkedin_url' => 'https://www.linkedin.com/in/historical-outbound-lead/',
        'normalized_linkedin_slug' => 'historical-outbound-lead',
        'normalized_handle' => 'historical-outbound-lead',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
        'connected_at' => now()->subDay(),
        'last_dm_sent_at' => $lastDmAt,
        'next_action_at' => $scheduledNextAt,
    ]);

    $response = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'accepted_slugs' => [],
            'replies' => [],
            'outbound' => [
                [
                    'slug' => 'historical-outbound-lead',
                    'snippet' => 'Hey man, just checking in earlier!',
                    'sent_at' => $lastDmAt->copy()->subMinutes(5)->toIso8601String(),
                    'timestamp_precision' => 'parsed',
                ],
            ],
        ])
        ->assertOk();

    expect($response->json('data.outbound_synced'))->toBe(1);

    $fresh = $recipient->fresh();
    expect($fresh->current_step)->toBe(2)
        ->and($fresh->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($fresh->next_action_at->equalTo($scheduledNextAt))->toBeTrue()
        ->and($fresh->last_dm_sent_at->equalTo($lastDmAt))->toBeTrue();
});

test('POST linkedin/tasks/claim accepts Co-Pilot 900s lease and POST fail honors unleased Co-Pilot dispositions after lease expiry while guarding active leases', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);
    $campaign = makeActiveCampaign();
    $recipient = makeDueRecipient($campaign, [
        'linkedin_url' => 'https://www.linkedin.com/in/copilot-expired-skip/',
        'normalized_linkedin_slug' => 'copilot-expired-skip',
        'normalized_handle' => 'copilot-expired-skip',
    ]);

    $claim = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', [
            'worker_id' => 'ext-copilot-1',
            'lease_seconds' => 900,
        ])
        ->assertOk()
        ->json('data');

    expect($claim['recipient_external_id'])->toBe($recipient->external_id);

    // Simulate lease expiry + status poll reclamation while operator left Co-Pilot tab open
    $recipient->refresh();
    $recipient->update([
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'lease_token' => null,
        'leased_at' => null,
        'lease_expires_at' => null,
        'worker_id' => null,
    ]);

    // Non-disposition failure on an unleased recipient still returns 409
    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => $claim['lease_token'],
            'error_code' => 'transient_dom_error',
        ])
        ->assertStatus(409);

    // Explicit Co-Pilot operator_skipped succeeds cleanly when unleased
    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => $claim['lease_token'],
            'error_code' => 'operator_skipped',
            'error_message' => 'Skipped by operator in Co-Pilot mode.',
        ])
        ->assertOk();

    expect($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED);

    // Another active lease held by worker-2 MUST still block stale worker-1 dispositions with 409
    $other = makeDueRecipient($campaign, [
        'linkedin_url' => 'https://www.linkedin.com/in/copilot-active-other/',
        'normalized_linkedin_slug' => 'copilot-active-other',
        'normalized_handle' => 'copilot-active-other',
    ]);
    $otherClaim = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-copilot-2'])
        ->assertOk()
        ->json('data');

    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/linkedin/tasks/{$other->external_id}/fail", [
            'lease_token' => 'stale-token-from-worker-1',
            'error_code' => 'operator_skipped',
        ])
        ->assertStatus(409);

    expect($other->fresh()->lease_token)->toBe($otherClaim['lease_token']);
});

test('POST linkedin/tasks/claim exposes was_connected and POST fail with connection_removed immediately skips without retries and logs disconnected event', function () {
    $user = linkedinApiUser();
    $headers = linkedinApiHeaders($user);
    $campaign = makeActiveCampaign();
    $connectedAt = now()->subDays(3);

    $recipient = makeDueRecipient($campaign, [
        'linkedin_url' => 'https://www.linkedin.com/in/disconnected-prospect/',
        'normalized_linkedin_slug' => 'disconnected-prospect',
        'normalized_handle' => 'disconnected-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 1,
        'connected_at' => $connectedAt,
        'last_dm_sent_at' => now()->subDays(2),
    ]);

    $claim = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/linkedin/tasks/claim', ['worker_id' => 'ext-disconnect-1'])
        ->assertOk()
        ->json('data');

    expect($claim['recipient_external_id'])->toBe($recipient->external_id)
        ->and($claim['was_connected'])->toBeTrue();

    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/linkedin/tasks/{$recipient->external_id}/fail", [
            'lease_token' => $claim['lease_token'],
            'error_code' => 'connection_removed',
            'error_message' => 'Recipient disconnected from us on LinkedIn.',
            'metadata' => ['relation' => 'not_connected', 'was_connected' => true],
        ])
        ->assertOk()
        ->assertJsonPath('data.status', LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->assertJsonPath('data.last_error_code', 'connection_removed');

    $fresh = $recipient->fresh();
    expect($fresh->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($fresh->attempt_count)->toBe(0)
        ->and($fresh->next_action_at)->toBeNull()
        ->and($fresh->last_error_code)->toBe('connection_removed')
        ->and($fresh->metadata['connection_removed'] ?? null)->toBeTrue()
        ->and($fresh->metadata['disconnected_at'] ?? null)->not->toBeNull();

    $event = LinkedinOutreachEvent::query()
        ->where('linkedin_campaign_recipient_id', $recipient->id)
        ->where('action', LinkedinOutreachEvent::ACTION_DISCONNECTED)
        ->first();

    expect($event)->not->toBeNull()
        ->and($event->payload['error_code'] ?? null)->toBe('connection_removed');
});
