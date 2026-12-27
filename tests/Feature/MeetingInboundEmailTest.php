<?php

use Illuminate\Support\Facades\Config;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Settings\Integrations\MeetingNotes\MeetingNotesConnect;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\MeetingInboundEmailService;

function makeInboundTenantActor(int $teamId = 1): array
{
    $user = \VentureDrake\LaravelCrm\Tests\Stubs\User::create([
        'name' => "Tenant {$teamId} Operator",
        'email' => "inbound-t{$teamId}-".uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => $teamId,
        'team_ids' => json_encode([$teamId]),
    ]);

    $token = $user->createToken("inbound-test-t{$teamId}")->plainTextToken;

    return [$user, ['Authorization' => "Bearer {$token}"]];
}

function signInboundPayload(array $payload, string $secret, ?int $timestamp = null): array
{
    $ts = $timestamp ?? time();
    $raw = json_encode($payload, JSON_THROW_ON_ERROR);
    $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, $secret);

    return [
        'raw' => $raw,
        'headers' => [
            'Authorization' => "Bearer {$secret}",
            'X-Alchemy-Timestamp' => (string) $ts,
            'X-Alchemy-Signature' => $sig,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ],
    ];
}

function sampleGoogleMeetGeminiEmailBody(): string
{
    return <<<'MD'
Dec 24, 2026

## **Meeting Dec 24, 2026 at 13:31 SAST**

### **Summary**

Discovery call with Numida on owned outbound automation and CRM pipeline integration.

### **Decisions**

* **Pilot Scope Approved** Proceed with a 14-day multichannel outreach pilot starting Monday.

### **Next steps**

- [ ] \[Lakshaya Soin\] Share ICP filter criteria with Muzikayise Khuzwayo.
- [ ] \[Muzikayise Khuzwayo\] Provision dedicated Alchemy workspace and send onboarding link.

## **Meeting Dec 24, 2026 at 13:31 SAST \- Transcript**

### **00:01:00** {#00:01:00}

**Muzikayise Khuzwayo:** Thanks for joining today, Lakshaya. Let us confirm the pilot goals.

**Lakshaya Soin:** We want 20 qualified enterprise demos per month without relying on shared agency senders.

### **00:25:00** {#00:25:00}

**Lakshaya Soin:** Let us kick off Monday. I will email the ICP sheet tonight.

**Muzikayise Khuzwayo:** Locked in. I will send the workspace setup right after this call.
MD;
}

beforeEach(function () {
    Config::set('laravel-crm.teams', true);
    Config::set('laravel-crm.meeting_ingest.secret', 'test-ingest-secret-64hex-abcdef1234567890');
    Config::set('laravel-crm.meeting_ingest.domain', 'ingest.techfusion-alchemy.xyz');
    Config::set('laravel-crm.meeting_ingest.local_prefix', 'notes');
});

test('inbound email endpoint rejects missing, invalid, or expired HMAC/Bearer credentials', function () {
    $payload = [
        'recipient' => 'notes+0123456789abcdef0123456789abcdef@ingest.techfusion-alchemy.xyz',
        'from' => 'meetings-noreply@google.com',
        'subject' => 'Notes: Discovery Call',
        'markdown' => sampleGoogleMeetGeminiEmailBody(),
    ];

    // 1. Missing credentials
    $this->postJson('/crm/api/v2/internal/meetings/inbound-email', $payload)
        ->assertStatus(401);

    // 2. Wrong Bearer token
    $this->withHeaders(['Authorization' => 'Bearer wrong-secret'])
        ->postJson('/crm/api/v2/internal/meetings/inbound-email', $payload)
        ->assertStatus(401);

    // 3. Tampered HMAC signature
    $signed = signInboundPayload($payload, 'test-ingest-secret-64hex-abcdef1234567890');
    $badSigHeaders = $signed['headers'];
    $badSigHeaders['X-Alchemy-Signature'] = 'sha256='.str_repeat('0', 64);
    $this->call('POST', '/crm/api/v2/internal/meetings/inbound-email', [], [], [], [
        'HTTP_AUTHORIZATION' => $badSigHeaders['Authorization'],
        'HTTP_X_ALCHEMY_TIMESTAMP' => $badSigHeaders['X-Alchemy-Timestamp'],
        'HTTP_X_ALCHEMY_SIGNATURE' => $badSigHeaders['X-Alchemy-Signature'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $signed['raw'])->assertStatus(401);

    // 4. Expired HMAC timestamp (> 5 minutes old)
    $expired = signInboundPayload($payload, 'test-ingest-secret-64hex-abcdef1234567890', time() - 600);
    $this->call('POST', '/crm/api/v2/internal/meetings/inbound-email', [], [], [], [
        'HTTP_AUTHORIZATION' => $expired['headers']['Authorization'],
        'HTTP_X_ALCHEMY_TIMESTAMP' => $expired['headers']['X-Alchemy-Timestamp'],
        'HTTP_X_ALCHEMY_SIGNATURE' => $expired['headers']['X-Alchemy-Signature'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $expired['raw'])->assertStatus(401);

    // 5. Fails closed when secret is unset
    Config::set('laravel-crm.meeting_ingest.secret', '');
    $this->withHeaders(['Authorization' => 'Bearer anything'])
        ->postJson('/crm/api/v2/internal/meetings/inbound-email', $payload)
        ->assertStatus(401);
});

test('ingest config API generates unique per-tenant addresses and rotation invalidates old alias', function () {
    [$user1, $headers1] = makeInboundTenantActor(1);
    [$user2, $headers2] = makeInboundTenantActor(2);

    $res1 = $this->withHeaders($headers1)->getJson('/crm/api/v2/meetings/ingest-config')
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'ingest_email',
                'domain',
                'local_prefix',
                'rotated_at',
                'setup_guides' => ['gmail', 'outlook', 'direct'],
            ],
        ]);

    auth()->forgetGuards();

    $res2 = $this->withHeaders($headers2)->getJson('/crm/api/v2/meetings/ingest-config')
        ->assertOk();

    $email1 = $res1->json('data.ingest_email');
    $email2 = $res2->json('data.ingest_email');

    expect($email1)->toMatch('/^notes\+[a-f0-9]{32}@ingest\.techfusion-alchemy\.xyz$/');
    expect($email2)->toMatch('/^notes\+[a-f0-9]{32}@ingest\.techfusion-alchemy\.xyz$/');
    expect($email1)->not->toBe($email2);

    // Rotate Team 1 address
    auth()->forgetGuards();
    $rotated = $this->withHeaders($headers1)->postJson('/crm/api/v2/meetings/ingest-config/rotate')
        ->assertOk();

    $newEmail1 = $rotated->json('data.ingest_email');
    expect($newEmail1)->not->toBe($email1);

    // Old alias now returns 404
    $secret = 'test-ingest-secret-64hex-abcdef1234567890';
    $oldPayload = [
        'recipient' => $email1,
        'from' => 'meetings-noreply@google.com',
        'subject' => 'Notes: Old Alias Test',
        'markdown' => sampleGoogleMeetGeminiEmailBody(),
    ];
    $signedOld = signInboundPayload($oldPayload, $secret);
    $this->call('POST', '/crm/api/v2/internal/meetings/inbound-email', [], [], [], [
        'HTTP_AUTHORIZATION' => $signedOld['headers']['Authorization'],
        'HTTP_X_ALCHEMY_TIMESTAMP' => $signedOld['headers']['X-Alchemy-Timestamp'],
        'HTTP_X_ALCHEMY_SIGNATURE' => $signedOld['headers']['X-Alchemy-Signature'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $signedOld['raw'])->assertStatus(404);
});

test('inbound Google Meet Gemini email isolates tenants, auto-matches PreCallBooking & Lead, and deduplicates replays', function () {
    [$user1, $headers1] = makeInboundTenantActor(1);
    [$user2, $headers2] = makeInboundTenantActor(2);

    $service = app(MeetingInboundEmailService::class);
    $team1Config = $service->getOrCreateTeamConfig(1);
    $team2Config = $service->getOrCreateTeamConfig(2);

    // Create matching PreCallBooking + Lead in Team 1
    $org1 = Organization::withoutGlobalScopes()->create(['name' => 'Numida', 'team_id' => 1, 'user_owner_id' => $user1->id]);
    $person1 = Person::withoutGlobalScopes()->create(['first_name' => 'Lakshaya', 'last_name' => 'Soin', 'organization_id' => $org1->id, 'team_id' => 1, 'user_owner_id' => $user1->id]);
    $lead1 = Lead::withoutGlobalScopes()->create(['title' => 'Numida Pilot', 'person_id' => $person1->id, 'organization_id' => $org1->id, 'team_id' => 1, 'user_owner_id' => $user1->id]);
    $booking1 = PreCallBooking::withoutGlobalScopes()->create([
        'team_id' => 1,
        'lead_id' => $lead1->id,
        'person_id' => $person1->id,
        'attendee_emails' => ['lakshaya@numida.com'],
        'meeting_at' => now()->subHours(2),
        'meeting_url' => 'https://meet.google.com/abc-defg-hij',
        'subject' => 'Numida Outbound Pilot Discovery',
        'user_owner_id' => $user1->id,
    ]);

    // Create a same-email booking in Team 2 to prove strict cross-tenant isolation
    $lead2 = Lead::withoutGlobalScopes()->create(['title' => 'Team 2 Numida', 'team_id' => 2, 'user_owner_id' => $user2->id]);
    PreCallBooking::withoutGlobalScopes()->create([
        'team_id' => 2,
        'lead_id' => $lead2->id,
        'attendee_emails' => ['lakshaya@numida.com'],
        'meeting_at' => now()->subHours(1),
        'meeting_url' => 'https://meet.google.com/xyz-uvwx-rst',
        'subject' => 'Team 2 Booking',
        'user_owner_id' => $user2->id,
    ]);

    $secret = 'test-ingest-secret-64hex-abcdef1234567890';
    $payload = [
        'recipient' => $team1Config['ingest_email'],
        'from' => 'Google Meet <meetings-noreply@google.com>',
        'subject' => 'Notes: "Numida Outbound Pilot Discovery" Dec 24, 2026',
        'message_id' => '<gemini-msg-998877@google.com>',
        'received_at' => now()->toIso8601String(),
        'attendee_emails' => ['lakshaya@numida.com', 'meetings-noreply@google.com'],
        'markdown' => sampleGoogleMeetGeminiEmailBody(),
        'create_tasks' => true,
    ];

    $signed = signInboundPayload($payload, $secret);
    $res = $this->call('POST', '/crm/api/v2/internal/meetings/inbound-email', [], [], [], [
        'HTTP_AUTHORIZATION' => $signed['headers']['Authorization'],
        'HTTP_X_ALCHEMY_TIMESTAMP' => $signed['headers']['X-Alchemy-Timestamp'],
        'HTTP_X_ALCHEMY_SIGNATURE' => $signed['headers']['X-Alchemy-Signature'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $signed['raw']);

    $res->assertStatus(201)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('duplicate', false)
        ->assertJsonPath('detected_provider', MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI)
        ->assertJsonPath('matched_booking_id', $booking1->id)
        ->assertJsonPath('matched_lead_id', $lead1->id)
        ->assertJsonPath('data.source_provider', MeetingOutcome::PROVIDER_EMAIL_FORWARD)
        ->assertJsonPath('data.team_id', 1)
        ->assertJsonPath('tasks_created', 2);

    // Team 1 sees it in GET /crm/api/v2/meetings/outcomes; Team 2 does NOT
    auth()->forgetGuards();
    $this->withHeaders($headers1)->getJson('/crm/api/v2/meetings/outcomes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.pre_call_booking_id', $booking1->id)
        ->assertJsonPath('data.0.lead_id', $lead1->id);

    auth()->forgetGuards();
    $this->withHeaders($headers2)->getJson('/crm/api/v2/meetings/outcomes')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // Replay the exact same Message-ID -> idempotent 200 duplicate=true, zero extra rows/tasks
    $signedReplay = signInboundPayload($payload, $secret);
    $this->call('POST', '/crm/api/v2/internal/meetings/inbound-email', [], [], [], [
        'HTTP_AUTHORIZATION' => $signedReplay['headers']['Authorization'],
        'HTTP_X_ALCHEMY_TIMESTAMP' => $signedReplay['headers']['X-Alchemy-Timestamp'],
        'HTTP_X_ALCHEMY_SIGNATURE' => $signedReplay['headers']['X-Alchemy-Signature'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $signedReplay['raw'])
        ->assertStatus(200)
        ->assertJsonPath('duplicate', true)
        ->assertJsonPath('tasks_created', 0);

    expect(MeetingOutcome::withoutGlobalScopes()->count())->toBe(1);
    expect(Task::withoutGlobalScopes()->count())->toBe(2);

    // Team 2 forwarding the same Message-ID still gets its own isolated outcome (tenant-scoped idempotency)
    $team2Payload = array_merge($payload, ['recipient' => $team2Config['ingest_email'], 'create_tasks' => false]);
    $signedT2 = signInboundPayload($team2Payload, $secret);
    $this->call('POST', '/crm/api/v2/internal/meetings/inbound-email', [], [], [], [
        'HTTP_AUTHORIZATION' => $signedT2['headers']['Authorization'],
        'HTTP_X_ALCHEMY_TIMESTAMP' => $signedT2['headers']['X-Alchemy-Timestamp'],
        'HTTP_X_ALCHEMY_SIGNATURE' => $signedT2['headers']['X-Alchemy-Signature'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $signedT2['raw'])
        ->assertStatus(201)
        ->assertJsonPath('duplicate', false)
        ->assertJsonPath('matched_lead_id', $lead2->id)
        ->assertJsonPath('data.team_id', 2);
});

test('inbound email falls back to matching Lead via Person email in crm_emails when no PreCallBooking exists', function () {
    [$user1] = makeInboundTenantActor(1);
    $service = app(MeetingInboundEmailService::class);
    $team1Config = $service->getOrCreateTeamConfig(1);

    $person = Person::withoutGlobalScopes()->create([
        'first_name' => 'Elena',
        'last_name' => 'Vance',
        'team_id' => 1,
        'user_owner_id' => $user1->id,
    ]);
    Email::withoutGlobalScopes()->create([
        'address' => 'elena@acme-corp.io',
        'type' => 'work',
        'primary' => true,
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
        'team_id' => 1,
    ]);
    $lead = Lead::withoutGlobalScopes()->create([
        'title' => 'Acme Corp Enterprise',
        'person_id' => $person->id,
        'team_id' => 1,
        'user_owner_id' => $user1->id,
    ]);

    $secret = 'test-ingest-secret-64hex-abcdef1234567890';
    $payload = [
        'recipient' => $team1Config['ingest_email'],
        'from' => 'summary@fathom.video',
        'subject' => 'Fathom Meeting Summary: Acme Corp',
        'text' => "Attendees: elena@acme-corp.io\n00:01 Elena Vance: We are ready to review pricing.\n00:12 Operator: Sending proposal today.",
    ];
    $signed = signInboundPayload($payload, $secret);

    $this->call('POST', '/crm/api/v2/internal/meetings/inbound-email', [], [], [], [
        'HTTP_AUTHORIZATION' => $signed['headers']['Authorization'],
        'HTTP_X_ALCHEMY_TIMESTAMP' => $signed['headers']['X-Alchemy-Timestamp'],
        'HTTP_X_ALCHEMY_SIGNATURE' => $signed['headers']['X-Alchemy-Signature'],
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $signed['raw'])
        ->assertStatus(201)
        ->assertJsonPath('detected_provider', MeetingOutcome::PROVIDER_FATHOM)
        ->assertJsonPath('matched_booking_id', null)
        ->assertJsonPath('matched_lead_id', $lead->id);
});

test('MeetingNotesConnect Livewire component displays workspace ingest address and rotates it cleanly', function () {
    [$user] = makeInboundTenantActor(1);
    $this->actingAs($user);

    $component = Livewire::test(MeetingNotesConnect::class)
        ->assertSee('Universal Meeting Notes Ingest')
        ->assertSee('@ingest.techfusion-alchemy.xyz');

    $initialEmail = $component->get('ingestEmail');
    expect($initialEmail)->toMatch('/^notes\+[a-f0-9]{32}@ingest\.techfusion-alchemy\.xyz$/');

    $component->call('selectGuide', 'outlook')
        ->assertSet('activeGuide', 'outlook')
        ->assertSee('Outlook / Microsoft 365 Auto-Forward Rule');

    $component->call('rotateAddress');
    expect($component->get('ingestEmail'))->not->toBe($initialEmail);
});
