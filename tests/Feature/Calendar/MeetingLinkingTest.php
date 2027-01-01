<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Livewire\Calendar\CalendarIndex;
use VentureDrake\LaravelCrm\Livewire\Meetings\MeetingPerformanceIndex;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\CalendarSyncService;
use VentureDrake\LaravelCrm\Services\MeetingLinkingService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Test Operator',
        'email' => 'operator@example.com',
        'password' => bcrypt('password'),
    ]);
    $this->actingAs($this->user);
    Gate::before(fn () => true);
});

test('MeetingLinkingService suggests attendee-matched Leads and People first and filters by query', function () {
    $org = Organization::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Levatus Capital',
    ]);
    $person = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'first_name' => 'Valle',
        'last_name' => 'Lindholm',
        'organization_id' => $org->id,
    ]);
    Email::create([
        'external_id' => Uuid::uuid4()->toString(),
        'address' => 'valle@levatus.eu',
        'primary' => 1,
        'emailable_type' => $person->getMorphClass(),
        'emailable_id' => $person->id,
    ]);
    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Levatus Capital - Automation Discovery',
        'person_id' => $person->id,
        'organization_id' => $org->id,
    ]);

    $otherPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'first_name' => 'Unrelated',
        'last_name' => 'Prospect',
    ]);

    $meeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Kickoff with Valle',
        'start_at' => now()->addDay(),
        'finish_at' => now()->addDay()->addMinutes(30),
        'attendees' => [['email' => 'valle@levatus.eu', 'name' => 'Valle Lindholm']],
        'user_owner_id' => $this->user->id,
    ]);

    $service = app(MeetingLinkingService::class);
    $suggestions = $service->searchCandidates('', $meeting);

    expect($suggestions)->not->toBeEmpty()
        ->and($suggestions[0]['type'])->toBe('lead')
        ->and($suggestions[0]['id'])->toBe($lead->id)
        ->and($suggestions[0]['suggested'])->toBeTrue();

    $filtered = $service->searchCandidates('unrelated', $meeting);
    expect($filtered)->toHaveCount(1)
        ->and($filtered[0]['type'])->toBe('person')
        ->and($filtered[0]['id'])->toBe($otherPerson->id);
});

test('CalendarIndex popup links and unlinks a meeting to a Lead or Person and syncs Activity + MeetingOutcome', function () {
    $person = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'first_name' => 'Sarah',
        'last_name' => 'Chen',
    ]);
    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Acme Ops - Inbound Routing',
        'person_id' => $person->id,
    ]);

    $meeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Discovery Call with Sarah',
        'start_at' => now('Africa/Johannesburg')->setTime(11, 0)->utc(),
        'finish_at' => now('Africa/Johannesburg')->setTime(11, 30)->utc(),
        'user_owner_id' => $this->user->id,
    ]);

    $outcome = MeetingOutcome::create([
        'meeting_id' => $meeting->id,
        'title' => $meeting->name,
        'meeting_at' => $meeting->start_at,
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'user_owner_id' => $this->user->id,
    ]);

    Livewire::test(CalendarIndex::class)
        ->call('openEvent', 'meeting', $meeting->id)
        ->assertSet('showEventModal', true)
        ->call('openLinkPicker')
        ->assertSet('showLinkPicker', true)
        ->set('linkSearch', 'Acme Ops')
        ->assertSee('Acme Ops - Inbound Routing')
        ->call('linkSelectedMeeting', 'lead', $lead->id)
        ->assertSet('showLinkPicker', false)
        ->assertSet('selectedEvent.linked_label', 'Lead: Acme Ops - Inbound Routing');

    $meeting->refresh();
    $outcome->refresh();

    expect($meeting->meetingable_type)->toBe($lead->getMorphClass())
        ->and((int) $meeting->meetingable_id)->toBe($lead->id)
        ->and($meeting->meetingable_manually_linked_at)->not->toBeNull()
        ->and((int) $outcome->lead_id)->toBe($lead->id);

    $activity = Activity::where('recordable_type', $meeting->getMorphClass())
        ->where('recordable_id', $meeting->id)
        ->first();
    expect($activity)->not->toBeNull()
        ->and($activity->timelineable_type)->toBe($lead->getMorphClass())
        ->and((int) $activity->timelineable_id)->toBe($lead->id);

    // Re-link to Person and then Unlink
    Livewire::test(CalendarIndex::class)
        ->call('openEvent', 'meeting', $meeting->id)
        ->call('linkSelectedMeeting', 'person', $person->id)
        ->assertSet('selectedEvent.linked_label', 'Contact: Sarah Chen')
        ->call('unlinkSelectedMeeting')
        ->assertSet('selectedEvent.linked_label', null);

    $meeting->refresh();
    $outcome->refresh();

    expect($meeting->meetingable_type)->toBeNull()
        ->and($meeting->meetingable_id)->toBeNull()
        ->and($meeting->meetingable_manually_linked_at)->not->toBeNull()
        ->and($outcome->lead_id)->toBeNull();
});

test('CalendarIndex Create Meeting modal can link a Lead on creation', function () {
    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Northwind - Architecture Review',
    ]);

    $today = now('Africa/Johannesburg')->toDateString();

    Livewire::test(CalendarIndex::class)
        ->call('openCreateModal', $today)
        ->set('newTitle', 'Northwind Kickoff')
        ->set('newStartTime', '14:00')
        ->set('newEndTime', '14:45')
        ->set('createLinkSearch', 'Northwind')
        ->assertSee('Northwind - Architecture Review')
        ->call('selectCreateMeetingLink', 'lead', $lead->id, 'Northwind - Architecture Review')
        ->call('createMeeting')
        ->assertSet('showCreateModal', false);

    $meeting = Meeting::where('name', 'Northwind Kickoff')->first();
    expect($meeting)->not->toBeNull()
        ->and($meeting->meetingable_type)->toBe($lead->getMorphClass())
        ->and((int) $meeting->meetingable_id)->toBe($lead->id)
        ->and($meeting->meetingable_manually_linked_at)->not->toBeNull();
});

test('CalendarSyncService preserves manually linked meeting record on subsequent ICS re-syncs', function () {
    $now = Carbon::parse('2026-12-20 10:00:00', 'UTC');

    $autoPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'first_name' => 'Auto',
        'last_name' => 'Match',
    ]);
    Email::create([
        'external_id' => Uuid::uuid4()->toString(),
        'address' => 'auto@matched.test',
        'primary' => 1,
        'emailable_type' => $autoPerson->getMorphClass(),
        'emailable_id' => $autoPerson->id,
    ]);
    $autoLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Auto Matched Lead',
        'person_id' => $autoPerson->id,
    ]);

    $manualLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Manually Chosen Lead',
    ]);

    $icsPayload = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
X-WR-CALNAME:Team Calendar
BEGIN:VEVENT
UID:manual-lock-ics-1
SUMMARY:Strategy Call
DTSTART:20261222T100000Z
DTEND:20261222T103000Z
ATTENDEE:mailto:auto@matched.test
STATUS:CONFIRMED
END:VEVENT
END:VCALENDAR
ICS;

    $service = new CalendarSyncService;
    $service->setHttpClient(fn () => [
        'status' => 200,
        'body' => $icsPayload,
        'error' => '',
    ]);
    $service->saveTeamFeeds([[
        'label' => 'Team Calendar',
        'url' => 'https://calendar.google.com/calendar/ical/team%40example.com/private-123456/basic.ics',
        'enabled' => true,
    ]]);

    // Initial sync auto-links to $autoLead
    $service->sync(['days_back' => 1, 'days_ahead' => 30], $now);
    $meeting = Meeting::where('ical_uid', 'manual-lock-ics-1')->firstOrFail();
    expect((int) $meeting->meetingable_id)->toBe($autoLead->id);

    // Operator manually links to $manualLead
    app(MeetingLinkingService::class)->linkMeeting($meeting, 'lead', $manualLead->id, $this->user->id);

    // Re-sync must NOT overwrite the manual link
    $service->sync(['days_back' => 1, 'days_ahead' => 30], $now->copy()->addMinutes(15));
    $meeting->refresh();

    expect($meeting->meetingable_type)->toBe($manualLead->getMorphClass())
        ->and((int) $meeting->meetingable_id)->toBe($manualLead->id)
        ->and($meeting->meetingable_manually_linked_at)->not->toBeNull();
});

test('MeetingPerformanceIndex drill-down drawer links and unlinks a meeting to a Lead', function () {
    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Globex - Automation Audit',
    ]);

    $meeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Globex Discovery',
        'start_at' => now()->subHour(),
        'finish_at' => now()->subMinutes(30),
        'user_owner_id' => $this->user->id,
    ]);

    $outcome = MeetingOutcome::create([
        'meeting_id' => $meeting->id,
        'title' => $meeting->name,
        'meeting_at' => $meeting->start_at,
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'user_owner_id' => $this->user->id,
    ]);

    Livewire::test(MeetingPerformanceIndex::class)
        ->call('openDrillDown', $outcome->id)
        ->assertSet('showDrillDownDrawer', true)
        ->call('openDrillDownLinkPicker')
        ->assertSet('showDrillDownLinkPicker', true)
        ->set('drillDownLinkSearch', 'Globex')
        ->assertSee('Globex - Automation Audit')
        ->call('linkSelectedOutcome', 'lead', $lead->id)
        ->assertSet('showDrillDownLinkPicker', false);

    $meeting->refresh();
    $outcome->refresh();

    expect($meeting->meetingable_type)->toBe($lead->getMorphClass())
        ->and((int) $meeting->meetingable_id)->toBe($lead->id)
        ->and((int) $outcome->lead_id)->toBe($lead->id);

    Livewire::test(MeetingPerformanceIndex::class)
        ->call('openDrillDown', $outcome->id)
        ->call('unlinkSelectedOutcome');

    $meeting->refresh();
    $outcome->refresh();

    expect($meeting->meetingable_id)->toBeNull()
        ->and($outcome->lead_id)->toBeNull();
});
