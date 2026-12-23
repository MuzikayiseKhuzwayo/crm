<?php

use Carbon\Carbon;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Services\CalendarSyncService;
use VentureDrake\LaravelCrm\Services\LeadHygieneService;
use VentureDrake\LaravelCrm\Services\PreCallSequenceService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

test('CalendarSyncService matches meetings by LinkedIn URL and name, excludes owner identity, and aggregates new emails onto the canonical Lead', function () {
    $owner = User::create([
        'name' => 'Muzikayise Khuzwayo',
        'email' => 'sales@techfusion-alchemy.xyz',
        'password' => bcrypt('secret'),
        'crm_access' => true,
        'current_team_id' => 1,
    ]);

    EmailAccount::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Techfusion Automata',
        'from_email' => 'sales@techfusion-alchemy.xyz',
        'driver' => 'smtp',
        'is_active' => true,
    ]);

    // Existing Lead with LinkedIn URL only (no email yet)
    $marcusPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Marcus',
        'last_name' => 'Rance',
        'linkedin' => 'https://www.linkedin.com/in/marcusrance/',
    ]);
    $marcusLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Marcus Rance - Advisory',
        'person_id' => $marcusPerson->id,
        'linkedin' => 'https://www.linkedin.com/in/marcusrance/',
    ]);

    // Existing Lead with unique first name + org, no email yet
    $ctcOrg = Organization::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Cloud CTC Pty Ltd',
    ]);
    $upendarPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Upendar',
        'last_name' => 'Unnam',
        'organization_id' => $ctcOrg->id,
        'linkedin' => 'https://www.linkedin.com/in/upendar-unnam-09662a39b/',
    ]);
    $upendarLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Cloud CTC Pty Ltd - Director',
        'person_id' => $upendarPerson->id,
        'organization_id' => $ctcOrg->id,
        'linkedin' => 'https://www.linkedin.com/in/upendar-unnam-09662a39b/',
    ]);

    // Owner accidentally exists as a Person in CRM — must NEVER be matched
    $ownerPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Muzikayise',
        'last_name' => 'Khuzwayo',
    ]);
    Email::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'address' => 'sales@techfusion-alchemy.xyz',
        'primary' => 1,
        'type' => 'work',
        'emailable_type' => Person::class,
        'emailable_id' => $ownerPerson->id,
    ]);

    $ics = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:boardy-marcus-1
SUMMARY:Boardy Intro: Marcus Rance and Muzikayise Khuzwayo
DTSTART:20261224T100000Z
DTEND:20261224T103000Z
DESCRIPTION:Intro for Muzi Khuzwayo (https://www.linkedin.com/in/muzikayise-khuzwayo-121b43171) and Marcus Rance (https://www.linkedin.com/in/marcusrance)
ATTENDEE:mailto:marcrance@gmail.com
ATTENDEE:mailto:boardy@boardy.ai
ATTENDEE:mailto:sales@techfusion-alchemy.xyz
STATUS:CONFIRMED
END:VEVENT
BEGIN:VEVENT
UID:upendar-call-1
SUMMARY:Upendar x Muzi | Catch-up and Lead-Gen Conversation
DTSTART:20261224T150000Z
DTEND:20261224T153000Z
DESCRIPTION:Meeting Link: https://meet.google.com/doh-vrxx-wsh
ATTENDEE:mailto:info@ctccloud.com
ATTENDEE:mailto:sales@techfusion-alchemy.xyz
STATUS:CONFIRMED
END:VEVENT
BEGIN:VEVENT
UID:solo-owner-session
SUMMARY:Startup Session
DTSTART:20261224T120000Z
DTEND:20261224T124500Z
ATTENDEE:mailto:sales@techfusion-alchemy.xyz
STATUS:CONFIRMED
END:VEVENT
END:VCALENDAR
ICS;

    $service = new CalendarSyncService;
    $service->setHttpClient(fn () => ['status' => 200, 'body' => $ics, 'error' => '']);

    $stats = $service->sync([
        'team_id' => 1,
        'owner_id' => $owner->id,
        'ics' => ['sales@techfusion-alchemy.xyz|https://calendar.google.com/calendar/ical/test/basic.ics'],
    ], Carbon::parse('2026-12-23 10:00:00', 'UTC'));

    expect($stats['created'])->toBe(3)
        ->and($stats['linked'])->toBe(2)
        ->and($stats['credentials_aggregated'])->toBe(2);

    $marcusMeeting = Meeting::where('ical_uid', 'boardy-marcus-1')->first();
    expect($marcusMeeting->meetingable_type)->toBe(Lead::class)
        ->and((int) $marcusMeeting->meetingable_id)->toBe($marcusLead->id)
        ->and($marcusMeeting->attendees)->toBe(['marcrance@gmail.com']);

    $upendarMeeting = Meeting::where('ical_uid', 'upendar-call-1')->first();
    expect($upendarMeeting->meetingable_type)->toBe(Lead::class)
        ->and((int) $upendarMeeting->meetingable_id)->toBe($upendarLead->id);

    // Solo owner meeting must NOT match the owner's own Person record
    $ownerMeeting = Meeting::where('ical_uid', 'solo-owner-session')->first();
    expect($ownerMeeting->meetingable_id)->toBeNull();

    // Credentials aggregated onto the existing canonical People
    expect(Email::where('emailable_type', Person::class)->where('emailable_id', $marcusPerson->id)->pluck('address')->all())
        ->toContain('marcrance@gmail.com');
    expect(Email::where('emailable_type', Person::class)->where('emailable_id', $upendarPerson->id)->pluck('address')->all())
        ->toContain('info@ctccloud.com');
});

test('PreCallSequenceService resolves existing Lead by name and never creates an Info duplicate Person', function () {
    $person = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Upendar',
        'last_name' => 'Unnam',
    ]);
    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Cloud CTC Pty Ltd - Director',
        'person_id' => $person->id,
    ]);

    $meeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Upendar x Muzi | Catch-up',
        'start_at' => Carbon::parse('2026-12-26 15:00:00', 'UTC'),
        'finish_at' => Carbon::parse('2026-12-26 15:30:00', 'UTC'),
        'meeting_url' => 'https://meet.google.com/abc-defg-hij',
        'attendees' => ['info@ctccloud.com'],
    ]);

    $booking = app(PreCallSequenceService::class)->bookCallFromMeeting($meeting, [], Carbon::parse('2026-12-23 10:00:00', 'UTC'));

    expect((int) $booking->lead_id)->toBe($lead->id)
        ->and(Person::where('first_name', 'Info')->count())->toBe(0)
        ->and(Email::where('emailable_type', Person::class)->where('emailable_id', $person->id)->pluck('address')->all())
        ->toContain('info@ctccloud.com');
});

test('LeadHygieneService autoMergeSafeDuplicates aggregates Person emails, phones, deals, and meetings into canonical Lead', function () {
    $canonicalPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Upendar',
        'last_name' => 'Unnam',
        'linkedin' => 'https://www.linkedin.com/in/upendar-unnam-09662a39b/',
    ]);
    $canonicalLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Cloud CTC Pty Ltd - Director',
        'person_id' => $canonicalPerson->id,
        'linkedin' => 'https://www.linkedin.com/in/upendar-unnam-09662a39b/',
    ]);

    // Duplicate lead from Zero-Touch Discovery with email on its duplicate Person
    $dupPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Upendar',
        'last_name' => 'Unnam',
    ]);
    Email::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'address' => 'info@ctccloud.com',
        'primary' => 1,
        'type' => 'work',
        'emailable_type' => Person::class,
        'emailable_id' => $dupPerson->id,
    ]);
    $dupLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Upendar Unnam',
        'description' => 'Auto-promoted by Zero-Touch Discovery',
        'person_id' => $dupPerson->id,
    ]);

    // Standalone duplicate Person holding a Deal and Phone (no Lead)
    $dealPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Upendar',
        'last_name' => 'Unnam',
    ]);
    Phone::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'number' => '0743253241',
        'primary' => 1,
        'type' => 'mobile',
        'phoneable_type' => Person::class,
        'phoneable_id' => $dealPerson->id,
    ]);
    $deal = Deal::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Cloud CTC Pty Ltd - DFY B2B Lead Gen',
        'person_id' => $dealPerson->id,
        'amount' => 200000,
    ]);

    $hygiene = app(LeadHygieneService::class);
    $res = $hygiene->autoMergeSafeDuplicates(1, false);

    expect($res['leads_merged'])->toBe(1)
        ->and($res['people_merged'])->toBe(1)
        ->and(Lead::find($dupLead->id))->toBeNull()
        ->and(Person::find($dupPerson->id))->toBeNull()
        ->and(Person::find($dealPerson->id))->toBeNull();

    expect(Email::where('emailable_type', Person::class)->where('emailable_id', $canonicalPerson->id)->pluck('address')->all())
        ->toContain('info@ctccloud.com');
    expect(Phone::where('phoneable_type', Person::class)->where('phoneable_id', $canonicalPerson->id)->pluck('number')->all())
        ->toContain('0743253241');
    expect((int) $deal->fresh()->person_id)->toBe($canonicalPerson->id);
});

test('crm:sync-calendars --rematch --create-missing-leads links unmatched business meetings and aggregates credentials', function () {
    $meeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Chris x Muzi Introductory Meetup',
        'start_at' => Carbon::parse('2026-12-28 07:30:00', 'UTC'),
        'finish_at' => Carbon::parse('2026-12-28 08:00:00', 'UTC'),
        'meeting_url' => 'https://meet.google.com/xyz-abcd-efg',
        'attendees' => ['chris@synqora.co.za'],
    ]);

    $this->artisan('crm:sync-calendars', [
        '--rematch' => true,
        '--create-missing-leads' => true,
        '--team' => 1,
    ])->assertSuccessful();

    $meeting->refresh();
    expect($meeting->meetingable_type)->toBe(Lead::class)
        ->and($meeting->meetingable_id)->not->toBeNull();

    $lead = Lead::find($meeting->meetingable_id);
    expect($lead)->not->toBeNull()
        ->and($lead->person?->first_name)->toBe('Chris');
});

test('ContactIdentityResolver never cross-matches common first names or generic org names like Contact or owner personal emails', function () {
    User::create([
        'name' => 'Muzikayise Khuzwayo',
        'email' => 'sales@techfusion-alchemy.xyz',
        'password' => bcrypt('secret'),
        'crm_access' => true,
        'current_team_id' => 1,
    ]);

    $contactOrg = Organization::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Contact',
    ]);
    $mohamed = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Mohamed',
        'last_name' => 'Hassanein',
        'organization_id' => $contactOrg->id,
    ]);
    Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Contact - Commercial Director',
        'person_id' => $mohamed->id,
        'organization_id' => $contactOrg->id,
    ]);

    foreach (['Ragsdale', 'Smith'] as $last) {
        $p = Person::create([
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => 1,
            'first_name' => 'Andrew',
            'last_name' => $last,
        ]);
        Lead::create([
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => 1,
            'title' => "Andrew {$last}",
            'person_id' => $p->id,
        ]);
    }

    // Meeting for a brand-new Andrew Morizio must NOT match Andrew Ragsdale
    $andrewMeeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Boardy Intro: Andrew Morizio and Muzikayise Khuzwayo',
        'start_at' => Carbon::parse('2026-12-27 14:00:00', 'UTC'),
        'finish_at' => Carbon::parse('2026-12-27 14:30:00', 'UTC'),
        'attendees' => ['andrew@heirloom.run', 'boardy@boardy.ai'],
    ]);

    // Postbank Cloud Contact Centre deadline must NOT match org named "Contact"
    $rfpMeeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'CLOSING DEADLINE: Postbank Cloud Contact Centre (RFP)',
        'start_at' => Carbon::parse('2027-01-15 07:00:00', 'UTC'),
        'finish_at' => Carbon::parse('2027-01-15 07:30:00', 'UTC'),
        'attendees' => [],
    ]);

    // Personal Gmail containing owner's name must NOT match or create a lead
    $startupMeeting = Meeting::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Startup Session',
        'start_at' => Carbon::parse('2026-12-16 12:00:00', 'UTC'),
        'finish_at' => Carbon::parse('2026-12-16 12:45:00', 'UTC'),
        'attendees' => ['khuzwayomuzikayise@gmail.com'],
    ]);

    $stats = app(CalendarSyncService::class)->rematchMeetings(1, true, false);

    $andrewMeeting->refresh();
    $rfpMeeting->refresh();
    $startupMeeting->refresh();

    expect($rfpMeeting->meetingable_id)->toBeNull()
        ->and($startupMeeting->meetingable_id)->toBeNull()
        ->and($andrewMeeting->meetingable_type)->toBe(Lead::class);

    $createdAndrew = Lead::find($andrewMeeting->meetingable_id);
    expect($createdAndrew->person?->first_name)->toBe('Andrew')
        ->and($createdAndrew->person?->last_name)->toBe('Morizio');
});
