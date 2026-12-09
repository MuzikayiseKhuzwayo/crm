<?php

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use VentureDrake\LaravelCrm\Livewire\Dashboard;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\CalendarSyncService;

test('syncs Private Email CalDAV events, extracts join URLs, auto-links Leads by email/domain, and is idempotent', function () {
    $now = Carbon::parse('2026-12-09 13:00:00', 'UTC');

    $person = Person::create([
        'external_id' => 'person-numida-1',
        'first_name' => 'Lakshaya',
        'last_name' => 'Soin',
    ]);

    Email::create([
        'external_id' => 'email-numida-1',
        'address' => 'lakshaya.soin@numidatech.com',
        'primary' => 1,
        'type' => 'work',
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
    ]);

    $lead = Lead::create([
        'external_id' => 'lead-numida-1',
        'title' => 'Numida (YC W22) - Commercial Strategy',
        'person_id' => $person->id,
    ]);

    EmailAccount::create([
        'external_id' => 'acc-privateemail-1',
        'name' => 'Techfusion Ventures',
        'from_email' => 'muzikhuzwayo@techfusion-ventures.xyz',
        'driver' => 'smtp',
        'credentials' => [
            'host' => 'mail.privateemail.com',
            'imap_host' => 'mail.privateemail.com',
            'username' => 'muzikhuzwayo@techfusion-ventures.xyz',
            'password' => 'test-secret',
        ],
        'is_active' => true,
    ]);

    $caldavXml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/caldav/10/ev1.ics</d:href>
    <d:propstat>
      <d:prop>
        <c:calendar-data>BEGIN:VCALENDAR
BEGIN:VEVENT
UID:numida-followup-2026
SUMMARY:Numida Follow-Up Scoping
DTSTART:20261215T100000Z
DTEND:20261215T103000Z
LOCATION:https://meet.google.com/zuf-ovaz-zqq
ATTENDEE;CN=Muzi:mailto:muzikhuzwayo@techfusion-ventures.xyz
ATTENDEE;CN=Chris:mailto:chris.kariuki@numidatech.com
STATUS:CONFIRMED
END:VEVENT
BEGIN:VEVENT
UID:apmf-demo-2026
SUMMARY:Techfusion Automata x APMF Group
DTSTART;TZID=Africa/Johannesburg:20261215T090000
DTEND;TZID=Africa/Johannesburg:20261215T093000
LOCATION:https://teams.live.com/meet/9375483468379?p=abc123
ATTENDEE:mailto:muzikhuzwayo@techfusion-ventures.xyz
ATTENDEE:mailto:pearl@apmfglobal.com
STATUS:CONFIRMED
END:VEVENT
BEGIN:VEVENT
UID:solo-sleep-block
SUMMARY:Go To Sleep
DTSTART:20261210T193000Z
DTEND:20261211T010000Z
RRULE:FREQ=DAILY
STATUS:CONFIRMED
END:VEVENT
END:VCALENDAR</c:calendar-data>
      </d:prop>
    </d:propstat>
  </d:response>
</d:multistatus>
XML;

    $service = new CalendarSyncService;
    $service->setHttpClient(function (string $method, string $url, array $headers) use ($caldavXml) {
        if ($method === 'PROPFIND' && str_ends_with($url, '/caldav/')) {
            return [
                'status' => 207,
                'body' => '<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:response><d:propstat><d:prop><c:calendar-home-set><d:href>/caldav/home/</d:href></c:calendar-home-set></d:prop></d:propstat></d:response></d:multistatus>',
                'error' => '',
            ];
        }

        if ($method === 'PROPFIND' && str_ends_with($url, '/caldav/home/')) {
            return [
                'status' => 207,
                'body' => '<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:response><d:href>/caldav/home/</d:href><d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop></d:propstat></d:response><d:response><d:href>/caldav/home/primary/</d:href><d:propstat><d:prop><d:resourcetype><d:collection/><c:calendar/></d:resourcetype></d:prop></d:propstat></d:response></d:multistatus>',
                'error' => '',
            ];
        }

        if ($method === 'REPORT' && str_ends_with($url, '/caldav/home/primary/')) {
            return ['status' => 207, 'body' => $caldavXml, 'error' => ''];
        }

        return ['status' => 404, 'body' => '', 'error' => 'unexpected'];
    });

    $stats = $service->sync([], $now);

    expect($stats['accounts_processed'])->toBe(1)
        ->and($stats['fetched'])->toBe(3)
        ->and($stats['created'])->toBe(2)
        ->and($stats['linked'])->toBe(1)
        ->and($stats['skipped'])->toBe(1)
        ->and($stats['errors'])->toBe([]);

    $numidaMeeting = Meeting::where('ical_uid', 'numida-followup-2026')->first();
    expect($numidaMeeting)->not->toBeNull()
        ->and($numidaMeeting->calendar_source)->toBe('caldav')
        ->and($numidaMeeting->calendar_account)->toBe('muzikhuzwayo@techfusion-ventures.xyz')
        ->and($numidaMeeting->meeting_url)->toBe('https://meet.google.com/zuf-ovaz-zqq')
        ->and($numidaMeeting->attendees)->toBe(['chris.kariuki@numidatech.com'])
        ->and($numidaMeeting->meetingable_type)->toBe(Lead::class)
        ->and((int) $numidaMeeting->meetingable_id)->toBe($lead->id);

    $apmfMeeting = Meeting::where('ical_uid', 'apmf-demo-2026')->first();
    expect($apmfMeeting)->not->toBeNull()
        ->and($apmfMeeting->start_at->format('Y-m-d H:i:s'))->toBe('2026-12-15 07:00:00')
        ->and($apmfMeeting->meeting_url)->toBe('https://teams.live.com/meet/9375483468379?p=abc123');

    // Second run updates idempotently without duplicating rows
    $stats2 = $service->sync([], $now);
    expect($stats2['created'])->toBe(0)
        ->and($stats2['updated'])->toBe(2)
        ->and(Meeting::count())->toBe(2);
});

test('syncs Google ICS feeds, soft-deletes cancelled meetings, and runs via crm:sync-calendars command', function () {
    $icsBody = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:gcal-jennifer-1
SUMMARY:Jennifer Woods Peterka and Muzi Khuzwayo
DTSTART:20261214T180000Z
DTEND:20261214T183000Z
DESCRIPTION:Join via https://meet.google.com/aqb-kvdn-hyr
ATTENDEE:mailto:pinkjenniferstudios@gmail.com
STATUS:CONFIRMED
END:VEVENT
END:VCALENDAR
ICS;

    $cancelledIcsBody = str_replace('STATUS:CONFIRMED', 'STATUS:CANCELLED', $icsBody);
    $currentBody = &$icsBody;

    $service = new CalendarSyncService;
    $service->setHttpClient(function (string $method, string $url) use (&$currentBody) {
        return ['status' => 200, 'body' => $currentBody, 'error' => ''];
    });

    app()->instance(CalendarSyncService::class, $service);

    Carbon::setTestNow(Carbon::parse('2026-12-09 13:00:00', 'UTC'));

    try {
        // Dry run creates nothing
        $this->artisan('crm:sync-calendars', [
            '--ics' => ['khuzwayomuzikayise@gmail.com|https://calendar.google.com/calendar/ical/example/basic.ics'],
            '--dry-run' => true,
        ])->assertSuccessful();

        expect(Meeting::count())->toBe(0);

        // Real run persists Google ICS meeting
        $this->artisan('crm:sync-calendars', [
            '--ics' => ['khuzwayomuzikayise@gmail.com|https://calendar.google.com/calendar/ical/example/basic.ics'],
        ])->assertSuccessful();

        $meeting = Meeting::where('ical_uid', 'gcal-jennifer-1')->first();
        expect($meeting)->not->toBeNull()
            ->and($meeting->calendar_source)->toBe('google_ics')
            ->and($meeting->calendar_account)->toBe('khuzwayomuzikayise@gmail.com')
            ->and($meeting->meeting_url)->toBe('https://meet.google.com/aqb-kvdn-hyr');

        // Dashboard upcomingMeetings surfaces it
        $dashboard = new Dashboard;
        $upcoming = $dashboard->getUpcomingMeetingsProperty();
        expect($upcoming->pluck('ical_uid')->all())->toContain('gcal-jennifer-1');

        // Cancelled event soft-deletes the existing meeting
        $currentBody = $cancelledIcsBody;
        $this->artisan('crm:sync-calendars', [
            '--ics' => ['khuzwayomuzikayise@gmail.com|https://calendar.google.com/calendar/ical/example/basic.ics'],
        ])->assertSuccessful();

        expect(Meeting::where('ical_uid', 'gcal-jennifer-1')->first())->toBeNull()
            ->and(Meeting::withTrashed()->where('ical_uid', 'gcal-jennifer-1')->first()?->trashed())->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('fails closed and surfaces CalDAV REPORT errors without silent suppression', function () {
    EmailAccount::create([
        'external_id' => 'acc-privateemail-err',
        'name' => 'Broken CalDAV',
        'from_email' => 'broken@techfusion-ventures.xyz',
        'driver' => 'smtp',
        'credentials' => [
            'host' => 'mail.privateemail.com',
            'username' => 'broken@techfusion-ventures.xyz',
            'password' => 'test-secret',
        ],
        'is_active' => true,
    ]);

    $service = new CalendarSyncService;
    $service->setHttpClient(function (string $method, string $url) {
        if ($method === 'PROPFIND' && str_ends_with($url, '/caldav/')) {
            return [
                'status' => 207,
                'body' => '<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:response><d:propstat><d:prop><c:calendar-home-set><d:href>/caldav/home/</d:href></c:calendar-home-set></d:prop></d:propstat></d:response></d:multistatus>',
                'error' => '',
            ];
        }

        if ($method === 'PROPFIND' && str_ends_with($url, '/caldav/home/')) {
            return [
                'status' => 207,
                'body' => '<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:response><d:href>/caldav/home/primary/</d:href><d:propstat><d:prop><d:resourcetype><d:collection/><c:calendar/></d:resourcetype></d:prop></d:propstat></d:response></d:multistatus>',
                'error' => '',
            ];
        }

        return ['status' => 500, 'body' => 'Upstream CalDAV error', 'error' => 'server failure'];
    });

    app()->instance(CalendarSyncService::class, $service);

    $this->artisan('crm:sync-calendars')->assertFailed();
});

test('schedules crm:sync-calendars every 15 minutes', function () {
    $schedule = app(Schedule::class);
    $events = collect($schedule->events());

    $event = $events->first(fn ($e) => str_contains((string) $e->command, 'crm:sync-calendars'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/15 * * * *');
});
