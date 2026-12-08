<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\PreCallTouchpoint;
use VentureDrake\LaravelCrm\Services\PreCallSequenceService;

function makePreCallLeadFixture(object $user): array
{
    $pipeline = Pipeline::create([
        'name' => 'Leads',
        'model' => Lead::class,
    ]);

    $stageNew = PipelineStage::create([
        'name' => 'New / Cold Prospect',
        'pipeline_id' => $pipeline->id,
        'order' => 1,
    ]);

    $stageCallScheduled = PipelineStage::create([
        'name' => 'Call Scheduled',
        'pipeline_id' => $pipeline->id,
        'order' => 5,
    ]);

    $org = Organization::create([
        'name' => 'Numida',
        'user_owner_id' => $user->id,
    ]);

    $person = Person::create([
        'first_name' => 'Lakshaya',
        'last_name' => 'Soin',
        'organization_id' => $org->id,
        'user_owner_id' => $user->id,
    ]);

    $lead = Lead::create([
        'title' => 'Numida — Agentic B2B GTM',
        'person_id' => $person->id,
        'organization_id' => $org->id,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $stageNew->id,
        'pipeline_stage_order' => 1,
        'user_owner_id' => $user->id,
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'B2B Founders Outbound',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'user_owner_id' => $user->id,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/lakshaya-soin',
        'normalized_linkedin_slug' => 'lakshaya-soin',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'next_action_at' => now()->addHours(2),
    ]);

    return compact('user', 'pipeline', 'stageNew', 'stageCallScheduled', 'org', 'person', 'lead', 'campaign', 'recipient');
}

test('pre-call bookings migration runs cleanly down and up with configured table prefix', function () {
    $migration = require dirname(__DIR__, 2).'/database/updates/2026_12_08_173000_create_pre_call_bookings_tables.php';
    $prefix = config('laravel-crm.db_table_prefix');

    $migration->down();

    expect(Schema::hasTable($prefix.'pre_call_bookings'))->toBeFalse()
        ->and(Schema::hasTable($prefix.'pre_call_touchpoints'))->toBeFalse();

    $migration->up();

    expect(Schema::hasTable($prefix.'pre_call_bookings'))->toBeTrue()
        ->and(Schema::hasTable($prefix.'pre_call_touchpoints'))->toBeTrue();

    // Idempotent re-run
    $migration->up();

    expect(Schema::hasTable($prefix.'pre_call_bookings'))->toBeTrue();
});

test('booking 14 days out arms all 4 touches, moves lead to Call Scheduled, and halts cold outreach', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    // Meeting 14 days out at 14:00 Asia/Muscat (UTC+4 -> 10:00 UTC)
    $meetingUtc = Carbon::parse('2026-12-22 10:00:00', 'UTC');

    $service = app(PreCallSequenceService::class);
    $booking = $service->bookCall($fx['lead'], [
        'attendee_emails' => ['Lakshaya.soin@numidatech.com', 'Chris.kariuki@numidatech.com'],
        'meeting_at' => $meetingUtc->toIso8601String(),
        'prospect_timezone' => 'Asia/Muscat',
        'meeting_url' => 'https://meet.google.com/num-ida-call',
        'prospect_context' => 'Launching a new B2B vertical across East Africa and exploring owned agentic lead gen.',
        'briefing_url' => 'https://techfusion-ventures.xyz/briefing',
    ]);

    expect($booking)->toBeInstanceOf(PreCallBooking::class)
        ->and($booking->status)->toBe(PreCallBooking::STATUS_ARMED)
        ->and($booking->attendee_emails)->toBe(['lakshaya.soin@numidatech.com', 'chris.kariuki@numidatech.com']);

    $touchpoints = $booking->touchpoints()->get()->keyBy('touch_key');
    expect($touchpoints)->toHaveCount(4);

    // Touch 0: T-7d at 10:00 Asia/Muscat on 2026-12-15 -> 06:00 UTC
    $t7d = $touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_7D);
    expect($t7d->status)->toBe(PreCallTouchpoint::STATUS_PENDING)
        ->and($t7d->is_reply)->toBeFalse()
        ->and($t7d->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-15T06:00:00+00:00')
        ->and($t7d->body)->toContain('https://techfusion-ventures.xyz/briefing');

    // Touch 1: T-24h -> 2026-12-21 10:00 UTC, replies in-thread since T-7d is armed
    $t24h = $touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_24H);
    expect($t24h->status)->toBe(PreCallTouchpoint::STATUS_PENDING)
        ->and($t24h->is_reply)->toBeTrue()
        ->and($t24h->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-21T10:00:00+00:00')
        ->and($t24h->body)->toContain('Launching a new B2B vertical');

    // Touch 2: Day-Of Morning -> 08:45 Asia/Muscat on 2026-12-22 -> 04:45 UTC
    $tMorning = $touchpoints->get(PreCallTouchpoint::TOUCH_DAY_OF_MORNING);
    expect($tMorning->status)->toBe(PreCallTouchpoint::STATUS_PENDING)
        ->and($tMorning->is_reply)->toBeTrue()
        ->and($tMorning->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-22T04:45:00+00:00');

    // Touch 3: T-15m -> 2026-12-22 09:45 UTC
    $t15m = $touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_15M);
    expect($t15m->status)->toBe(PreCallTouchpoint::STATUS_PENDING)
        ->and($t15m->is_reply)->toBeTrue()
        ->and($t15m->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-22T09:45:00+00:00')
        ->and($t15m->body)->toContain('https://meet.google.com/num-ida-call')
        ->and(strtolower($t15m->body))->toContain('live walkthrough ready');

    // Lead moved to Call Scheduled
    $fx['lead']->refresh();
    expect($fx['lead']->pipeline_stage_id)->toBe($fx['stageCallScheduled']->id);

    // Cold outreach sequence halted
    $fx['recipient']->refresh();
    expect($fx['recipient']->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($fx['recipient']->next_action_at)->toBeNull()
        ->and(data_get($fx['recipient']->metadata, 'halted_reason'))->toBe('call_booked');

    Carbon::setTestNow();
});

test('booking 2 days out skips T-7d and arms 3 touches with T-24h starting the thread', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    // Meeting 2 days out at 14:00 Asia/Muscat (10:00 UTC)
    $meetingUtc = Carbon::parse('2026-12-10 10:00:00', 'UTC');

    $booking = app(PreCallSequenceService::class)->bookCall($fx['lead'], [
        'attendee_emails' => ['lakshaya.soin@numidatech.com'],
        'meeting_at' => $meetingUtc->toIso8601String(),
        'prospect_timezone' => 'Asia/Muscat',
        'meeting_url' => 'https://meet.google.com/num-2day',
    ]);

    $touchpoints = $booking->touchpoints()->get()->keyBy('touch_key');

    $t7d = $touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_7D);
    expect($t7d->status)->toBe(PreCallTouchpoint::STATUS_SKIPPED)
        ->and($t7d->skip_reason)->toBe(PreCallTouchpoint::SKIP_BOOKED_WITHIN_6_DAYS)
        ->and($t7d->scheduled_for)->toBeNull();

    $t24h = $touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_24H);
    expect($t24h->status)->toBe(PreCallTouchpoint::STATUS_PENDING)
        ->and($t24h->is_reply)->toBeFalse()
        ->and($t24h->subject)->not->toStartWith('Re:')
        ->and($t24h->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-09T10:00:00+00:00');

    expect($touchpoints->get(PreCallTouchpoint::TOUCH_DAY_OF_MORNING)->status)->toBe(PreCallTouchpoint::STATUS_PENDING)
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_15M)->status)->toBe(PreCallTouchpoint::STATUS_PENDING);

    Carbon::setTestNow();
});

test('booking before 10:00 local time skips day-of-morning touchpoint', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    // 09:30 Africa/Johannesburg (UTC+2 -> 07:30 UTC)
    $meetingUtc = Carbon::parse('2026-12-10 07:30:00', 'UTC');

    $booking = app(PreCallSequenceService::class)->bookCall($fx['lead'], [
        'attendee_emails' => ['founder@acme.co.za'],
        'meeting_at' => $meetingUtc->toIso8601String(),
        'prospect_timezone' => 'Africa/Johannesburg',
        'meeting_url' => 'https://meet.google.com/early-call',
    ]);

    $tMorning = $booking->touchpoints()->where('touch_key', PreCallTouchpoint::TOUCH_DAY_OF_MORNING)->first();
    expect($tMorning->status)->toBe(PreCallTouchpoint::STATUS_SKIPPED)
        ->and($tMorning->skip_reason)->toBe(PreCallTouchpoint::SKIP_MEETING_BEFORE_10AM)
        ->and($tMorning->scheduled_for)->toBeNull();

    Carbon::setTestNow();
});

test('rescheduling recalculates pending touchpoint times without altering already sent touches', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    $service = app(PreCallSequenceService::class);
    $booking = $service->bookCall($fx['lead'], [
        'attendee_emails' => ['lakshaya.soin@numidatech.com'],
        'meeting_at' => '2026-12-22T10:00:00Z',
        'prospect_timezone' => 'Asia/Muscat',
        'meeting_url' => 'https://meet.google.com/num-orig',
    ]);

    // Simulate T-7d already sent
    $t7d = $booking->touchpoints()->where('touch_key', PreCallTouchpoint::TOUCH_T_MINUS_7D)->first();
    $t7d->update([
        'status' => PreCallTouchpoint::STATUS_SENT,
        'sent_at' => Carbon::parse('2026-12-15 06:00:00', 'UTC'),
        'message_id' => '<precall.1.t_minus_7d@techfusion-automata.com>',
    ]);

    // Reschedule 3 days later to 2026-12-25 11:00 UTC (15:00 Asia/Muscat)
    $updated = $service->rescheduleBooking($booking, [
        'meeting_at' => '2026-12-25T11:00:00Z',
        'meeting_url' => 'https://meet.google.com/num-moved',
    ]);

    expect($updated->status)->toBe(PreCallBooking::STATUS_RESCHEDULED)
        ->and($updated->meeting_url)->toBe('https://meet.google.com/num-moved');

    $touchpoints = $updated->touchpoints()->get()->keyBy('touch_key');

    // Already sent T-7d stays sent and untouched
    expect($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_7D)->status)->toBe(PreCallTouchpoint::STATUS_SENT)
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_7D)->message_id)->toBe('<precall.1.t_minus_7d@techfusion-automata.com>');

    // Pending touches recalculated
    expect($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_24H)->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-24T11:00:00+00:00')
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_24H)->is_reply)->toBeTrue()
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_DAY_OF_MORNING)->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-25T04:45:00+00:00')
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_15M)->scheduled_for->copy()->utc()->toIso8601String())->toBe('2026-12-25T10:45:00+00:00');

    Carbon::setTestNow();
});

test('cancelling a booking marks all pending touchpoints cancelled', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    $service = app(PreCallSequenceService::class);
    $booking = $service->bookCall($fx['lead'], [
        'attendee_emails' => ['lakshaya.soin@numidatech.com'],
        'meeting_at' => '2026-12-10T10:00:00Z',
        'prospect_timezone' => 'Asia/Muscat',
        'meeting_url' => 'https://meet.google.com/num-cancel',
    ]);

    $cancelled = $service->cancelBooking($booking, 'Prospect postponed to Q1');

    expect($cancelled->status)->toBe(PreCallBooking::STATUS_CANCELLED);

    $touchpoints = $cancelled->touchpoints()->get()->keyBy('touch_key');
    expect($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_7D)->status)->toBe(PreCallTouchpoint::STATUS_SKIPPED)
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_24H)->status)->toBe(PreCallTouchpoint::STATUS_CANCELLED)
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_DAY_OF_MORNING)->status)->toBe(PreCallTouchpoint::STATUS_CANCELLED)
        ->and($touchpoints->get(PreCallTouchpoint::TOUCH_T_MINUS_15M)->status)->toBe(PreCallTouchpoint::STATUS_CANCELLED);

    Carbon::setTestNow();
});

test('dispatcher preserves RFC-5322 Message-ID, In-Reply-To, and References threading across touches and logs Lead notes', function () {
    config()->set('mail.default', 'array');
    config()->set('laravel-crm.pre_call.mailer', 'array');
    config()->set('laravel-crm.pre_call.sender_email', 'muzi@techfusion-automata.com');

    $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
    $transport->flush();

    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    // Book 14 days out so all 4 touches are armed
    $booking = app(PreCallSequenceService::class)->bookCall($fx['lead'], [
        'attendee_emails' => ['lakshaya.soin@numidatech.com', 'chris.kariuki@numidatech.com'],
        'meeting_at' => '2026-12-22T10:00:00Z',
        'prospect_timezone' => 'Asia/Muscat',
        'meeting_url' => 'https://meet.google.com/num-thread',
        'prospect_context' => 'New B2B vertical GTM harness',
    ]);

    // 1) Advance to T-7d (2026-12-15 06:00 UTC) and dispatch
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:01:00', 'UTC'));
    $this->artisan('crm:dispatch-precall-touchpoints')->assertExitCode(0);

    $sentMessages = $transport->messages();
    expect($sentMessages)->toHaveCount(1);

    $msg1 = $sentMessages[0]->getOriginalMessage();
    $id1 = '<'.trim($msg1->getHeaders()->get('Message-ID')->getBodyAsString(), '<>').'>';
    expect($msg1->getHeaders()->has('In-Reply-To'))->toBeFalse()
        ->and($msg1->getHeaders()->has('References'))->toBeFalse();

    $booking->refresh();
    expect($booking->thread_message_ids)->toBe([$id1])
        ->and($booking->status)->toBe(PreCallBooking::STATUS_ARMED);

    // 2) Advance to T-24h (2026-12-21 10:00 UTC) and dispatch
    Carbon::setTestNow(Carbon::parse('2026-12-21 10:01:00', 'UTC'));
    $this->artisan('crm:dispatch-precall-touchpoints')->assertExitCode(0);

    $sentMessages = $transport->messages();
    expect($sentMessages)->toHaveCount(2);

    $msg2 = $sentMessages[1]->getOriginalMessage();
    $id2 = '<'.trim($msg2->getHeaders()->get('Message-ID')->getBodyAsString(), '<>').'>';
    expect($msg2->getHeaders()->get('In-Reply-To')->getBodyAsString())->toBe($id1)
        ->and($msg2->getHeaders()->get('References')->getBodyAsString())->toBe($id1);

    // 3) Advance to Day-Of Morning (2026-12-22 04:45 UTC) and dispatch
    Carbon::setTestNow(Carbon::parse('2026-12-22 04:46:00', 'UTC'));
    $this->artisan('crm:dispatch-precall-touchpoints')->assertExitCode(0);

    $sentMessages = $transport->messages();
    expect($sentMessages)->toHaveCount(3);

    $msg3 = $sentMessages[2]->getOriginalMessage();
    $id3 = '<'.trim($msg3->getHeaders()->get('Message-ID')->getBodyAsString(), '<>').'>';
    expect($msg3->getHeaders()->get('In-Reply-To')->getBodyAsString())->toBe($id2)
        ->and($msg3->getHeaders()->get('References')->getBodyAsString())->toBe("{$id1} {$id2}");

    // 4) Advance to T-15m (2026-12-22 09:45 UTC) and dispatch
    Carbon::setTestNow(Carbon::parse('2026-12-22 09:46:00', 'UTC'));
    $this->artisan('crm:dispatch-precall-touchpoints')->assertExitCode(0);

    $sentMessages = $transport->messages();
    expect($sentMessages)->toHaveCount(4);

    $msg4 = $sentMessages[3]->getOriginalMessage();
    $id4 = '<'.trim($msg4->getHeaders()->get('Message-ID')->getBodyAsString(), '<>').'>';
    expect($msg4->getHeaders()->get('In-Reply-To')->getBodyAsString())->toBe($id3)
        ->and($msg4->getHeaders()->get('References')->getBodyAsString())->toBe("{$id1} {$id2} {$id3}");

    $booking->refresh();
    expect($booking->thread_message_ids)->toBe([$id1, $id2, $id3, $id4])
        ->and($booking->status)->toBe(PreCallBooking::STATUS_COMPLETED);

    // Verify Lead timeline notes were logged (1 armed + 4 sent = 5 notes)
    expect($fx['lead']->notes()->count())->toBe(5);

    Carbon::setTestNow();
});

test('re-running dispatcher is strictly idempotent and never double-sends', function () {
    config()->set('mail.default', 'array');
    config()->set('laravel-crm.pre_call.mailer', 'array');
    config()->set('laravel-crm.pre_call.sender_email', 'muzi@techfusion-automata.com');

    $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
    $transport->flush();

    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    app(PreCallSequenceService::class)->bookCall($fx['lead'], [
        'attendee_emails' => ['lakshaya.soin@numidatech.com'],
        'meeting_at' => '2026-12-10T10:00:00Z',
        'prospect_timezone' => 'Asia/Muscat',
        'meeting_url' => 'https://meet.google.com/num-idempotent',
    ]);

    // Advance to T-24h due time and run dispatcher 3 times back-to-back
    Carbon::setTestNow(Carbon::parse('2026-12-09 10:05:00', 'UTC'));
    $this->artisan('crm:dispatch-precall-touchpoints')->assertExitCode(0);
    $this->artisan('crm:dispatch-precall-touchpoints')->assertExitCode(0);
    $this->artisan('crm:dispatch-precall-touchpoints')->assertExitCode(0);

    expect($transport->messages())->toHaveCount(1);

    Carbon::setTestNow();
});

test('POST /crm/api/v2/outreach/precall-bookings arms touchpoints and supports reschedule and cancel APIs', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = \VentureDrake\LaravelCrm\Tests\Stubs\User::create([
        'name' => 'PreCall Operator',
        'email' => 'precall-op-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => 1,
        'team_ids' => json_encode([1]),
    ]);
    $fx = makePreCallLeadFixture($user);
    $token = $user->createToken('precall-test')->plainTextToken;
    $headers = ['Authorization' => "Bearer {$token}"];

    $response = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/precall-bookings', [
            'lead_id' => $fx['lead']->id,
            'attendee_emails' => ['Lakshaya.soin@numidatech.com', 'Brian.ochoo@numidatech.com'],
            'meeting_at' => '2026-12-22T10:00:00Z',
            'prospect_timezone' => 'Asia/Muscat',
            'meeting_url' => 'https://meet.google.com/num-api-call',
            'prospect_context' => 'Scaling B2B outbound with owned AI infrastructure',
            'briefing_url' => 'https://techfusion-ventures.xyz/briefing',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', PreCallBooking::STATUS_ARMED)
        ->assertJsonPath('data.lead_id', $fx['lead']->id)
        ->assertJsonCount(4, 'data.touchpoints');

    $bookingExternalId = $response->json('data.external_id');

    $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/precall-bookings?lead_id='.$fx['lead']->id)
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->withHeaders($headers)
        ->patchJson("/crm/api/v2/outreach/precall-bookings/{$bookingExternalId}/reschedule", [
            'meeting_at' => '2026-12-24T12:00:00Z',
            'meeting_url' => 'https://meet.google.com/num-api-moved',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', PreCallBooking::STATUS_RESCHEDULED)
        ->assertJsonPath('data.meeting_url', 'https://meet.google.com/num-api-moved');

    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/outreach/precall-bookings/{$bookingExternalId}/cancel", [
            'reason' => 'Client moved to next month',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', PreCallBooking::STATUS_CANCELLED);

    Carbon::setTestNow();
});

test('PreCallBookingModal Livewire component previews, edits, arms, and renders live status badges', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $user = $this->actingAsUser();
    $fx = makePreCallLeadFixture($user);

    \Livewire\Livewire::test(\VentureDrake\LaravelCrm\Livewire\PreCall\PreCallBookingModal::class, ['lead' => $fx['lead']])
        ->call('openModal', $fx['lead']->id, 'Scaling sovereign AI lead gen')
        ->assertSet('modalOpen', true)
        ->set('attendeeEmailsText', 'lakshaya.soin@numidatech.com, chris.kariuki@numidatech.com')
        ->set('prospectTimezone', 'Asia/Muscat')
        ->set('meetingAtLocal', '2026-12-22T14:00')
        ->set('meetingUrl', 'https://meet.google.com/num-livewire')
        ->set('touchpointDrafts.t_minus_15m.body', 'Custom 15m reminder with live walkthrough ready!')
        ->call('armSequence')
        ->assertSet('modalOpen', false)
        ->assertDispatched('pre-call-booking-armed')
        ->assertSee('Pre-Call Show-Up Comms')
        ->assertSee('Scheduled');

    $booking = PreCallBooking::where('lead_id', $fx['lead']->id)->first();
    expect($booking)->not->toBeNull();
    $t15m = $booking->touchpoints()->where('touch_key', PreCallTouchpoint::TOUCH_T_MINUS_15M)->first();
    expect($t15m->body)->toBe('Custom 15m reminder with live walkthrough ready!');

    Carbon::setTestNow();
});
