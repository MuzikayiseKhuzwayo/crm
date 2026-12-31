<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Calendar\CalendarIndex;
use VentureDrake\LaravelCrm\Livewire\Settings\Integrations\Calendar\CalendarConnect;
use VentureDrake\LaravelCrm\Models\AlertDigestItem;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\CalendarMeetingClassifier;
use VentureDrake\LaravelCrm\Services\CalendarSyncService;
use VentureDrake\LaravelCrm\Services\SalesPlaybookService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

test('CalendarSyncService stores encrypted per-team ICS feeds, masks secret URLs, and syncs stored feeds', function () {
    $now = Carbon::parse('2026-12-20 10:00:00', 'UTC');

    $icsPayload = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
X-WR-CALNAME:Founder Google Calendar
BEGIN:VEVENT
UID:team-ics-meeting-1
SUMMARY:Portfolio Kickoff with Valle
DTSTART:20261222T100000Z
DTEND:20261222T104500Z
LOCATION:https://meet.google.com/abc-defg-hij
ATTENDEE:mailto:valle@levatus.eu
STATUS:CONFIRMED
END:VEVENT
END:VCALENDAR
ICS;

    $service = new CalendarSyncService;
    $service->setHttpClient(fn (string $method, string $url) => [
        'status' => 200,
        'body' => $icsPayload,
        'error' => '',
    ]);

    $secretUrl = 'https://calendar.google.com/calendar/ical/founder%40example.com/private-deadbeef12345678/basic.ics';
    expect($service->maskIcsUrl($secretUrl))
        ->toContain('/private-••••••••/')
        ->not->toContain('deadbeef12345678');

    $testResult = $service->testIcsFeed($secretUrl);
    expect($testResult['ok'])->toBeTrue()
        ->and($testResult['calendar_name'])->toBe('Founder Google Calendar')
        ->and($testResult['event_count'])->toBe(1);

    $service->saveTeamFeeds([[
        'label' => 'Founder Google Calendar',
        'url' => $secretUrl,
        'enabled' => true,
    ]]);

    // Verify encrypted at rest in crm_settings
    $rawRow = Setting::where('name', CalendarSyncService::STORED_FEEDS_SETTING_KEY)->first();
    expect($rawRow)->not->toBeNull()
        ->and((string) $rawRow->value)->toStartWith('enc::')
        ->and((string) $rawRow->value)->not->toContain('deadbeef12345678');

    $stats = $service->sync(['days_back' => 1, 'days_ahead' => 30], $now);
    expect($stats['ics_feeds_processed'])->toBe(1)
        ->and($stats['created'])->toBe(1)
        ->and($stats['errors'])->toBeEmpty();

    $meeting = Meeting::where('ical_uid', 'team-ics-meeting-1')->first();
    expect($meeting)->not->toBeNull()
        ->and($meeting->name)->toBe('Portfolio Kickoff with Valle')
        ->and($meeting->calendar_source)->toBe('google_ics')
        ->and($meeting->meeting_url)->toBe('https://meet.google.com/abc-defg-hij');

    $storedAfter = $service->storedTeamFeeds();
    expect($storedAfter)->toHaveCount(1)
        ->and($storedAfter[0]['last_synced_at'])->not->toBeNull()
        ->and($storedAfter[0]['last_error'])->toBeNull();
});

test('CalendarSyncService gives helpful hint when Google Calendar public URL returns 404', function () {
    $service = new CalendarSyncService;
    $service->setHttpClient(fn () => [
        'status' => 404,
        'body' => 'Not Found',
        'error' => '',
    ]);

    $result = $service->testIcsFeed('https://calendar.google.com/calendar/ical/user%40gmail.com/public/basic.ics');

    expect($result['ok'])->toBeFalse()
        ->and($result['status'])->toBe(404)
        ->and($result['error'])->toContain('Secret address in iCal format');
});

test('CalendarConnect Livewire component adds, toggles, and removes encrypted ICS feeds', function () {
    $user = User::create([
        'name' => 'Muzi',
        'email' => 'muzi-cal@example.com',
        'password' => bcrypt('secret'),
    ]);
    Gate::before(fn () => true);
    $this->actingAs($user);

    $icsPayload = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
X-WR-CALNAME:Muzi Primary
BEGIN:VEVENT
UID:livewire-ics-ev-1
SUMMARY:Livewire Calendar Sync Check
DTSTART:20261221T090000Z
DTEND:20261221T093000Z
LOCATION:https://meet.google.com/xyz-uvwx-rst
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
    app()->instance(CalendarSyncService::class, $service);

    $url = 'https://calendar.google.com/calendar/ical/muzi%40example.com/private-abcdef987654/basic.ics';

    $component = Livewire::test(CalendarConnect::class)
        ->assertStatus(200)
        ->set('feed_label', 'My Google Calendar')
        ->set('feed_url_input', $url)
        ->call('addFeed')
        ->assertSet('feed_url_input', '')
        ->assertSee('My Google Calendar')
        ->assertDontSee('abcdef987654');

    $feeds = $component->get('feeds');
    expect($feeds)->toHaveCount(1)
        ->and($feeds[0]['enabled'])->toBeTrue();

    $feedId = $feeds[0]['id'];

    $component->call('toggleFeed', $feedId);
    expect($component->get('feeds')[0]['enabled'])->toBeFalse();

    $component->call('removeFeed', $feedId);
    expect($component->get('feeds'))->toHaveCount(0);
});

test('CalendarIndex renders unified meetings, tasks, and unpaid invoices and supports creating meetings', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));

    try {
        $user = User::create([
            'name' => 'Muzi',
            'email' => 'muzi-unified@example.com',
            'password' => bcrypt('secret'),
        ]);
        Gate::before(fn () => true);
        $this->actingAs($user);

        Meeting::create([
            'external_id' => 'ext-gcal-1',
            'ical_uid' => 'uid-gcal-1',
            'calendar_source' => 'google_ics',
            'calendar_account' => 'Google Calendar',
            'name' => 'Google Synced Strategy Call',
            'start_at' => Carbon::parse('2026-12-21 10:00:00', 'UTC'),
            'finish_at' => Carbon::parse('2026-12-21 10:30:00', 'UTC'),
            'meeting_url' => 'https://meet.google.com/aaa-bbbb-ccc',
        ]);

        Task::create([
            'external_id' => 'ext-task-1',
            'name' => 'Send Month 2 Invoice Reminder',
            'due_at' => Carbon::parse('2026-12-23 12:00:00', 'UTC'),
        ]);

        $invoice = Invoice::create([
            'reference' => 'TFA-INV1006',
            'due_date' => '2026-12-30',
            'subtotal' => 550,
            'tax' => 0,
            'total' => 550,
            'amount_due' => 550,
            'currency' => 'USD',
        ]);
        $invoiceNumber = $invoice->fresh()->invoice_id;

        Livewire::test(CalendarIndex::class)
            ->assertStatus(200)
            ->assertSee('Google Synced Strategy Call')
            ->assertSee('Send Month 2 Invoice Reminder')
            ->assertSee($invoiceNumber)
            ->call('setViewMode', 'week')
            ->assertSet('viewMode', 'week')
            ->call('setViewMode', 'agenda')
            ->assertSet('viewMode', 'agenda')
            ->set('showInvoices', false)
            ->assertDontSee($invoiceNumber)
            ->call('openCreateModal', '2026-12-22')
            ->set('newTitle', 'Manual CRM Follow-Up')
            ->set('newStartTime', '14:00')
            ->set('newEndTime', '14:45')
            ->set('newLocation', 'https://meet.google.com/new-call-123')
            ->call('createMeeting')
            ->assertSee('Manual CRM Follow-Up');

        expect(Meeting::where('name', 'Manual CRM Follow-Up')->exists())->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('CalendarSyncService syncs Resend+IMAP Private Email accounts using imap_username/imap_password and deduplicates stale duplicate rows', function () {
    $now = Carbon::parse('2026-12-20 10:00:00', 'UTC');

    // Stale SMTP duplicate for the same mailbox (returns 401)
    EmailAccount::create([
        'external_id' => 'acc-muzi-stale',
        'name' => 'Muzi Stale SMTP',
        'from_email' => 'muzi@techfusion-alchemy.xyz',
        'driver' => 'smtp',
        'credentials' => [
            'host' => 'mail.privateemail.com',
            'username' => 'muzi@techfusion-alchemy.xyz',
            'password' => 'stale-wrong-pass',
        ],
        'is_active' => true,
    ]);

    // Active Resend + Private Email IMAP account (valid imap_password)
    EmailAccount::create([
        'external_id' => 'acc-muzi-resend',
        'name' => 'Alchemy Founder (Muzi)',
        'from_email' => 'muzi@techfusion-alchemy.xyz',
        'driver' => 'resend',
        'credentials' => [
            'imap_host' => 'mail.privateemail.com',
            'imap_username' => 'muzi@techfusion-alchemy.xyz',
            'imap_password' => 'valid-imap-pass',
            'api_key' => 're_test_key',
        ],
        'is_active' => true,
    ]);

    $caldavXml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/caldav/1/ev1.ics</d:href>
    <d:propstat>
      <d:prop>
        <c:calendar-data>BEGIN:VCALENDAR
BEGIN:VEVENT
UID:alchemy-founder-call-1
SUMMARY:Alchemy Demo with Enterprise Lead
DTSTART:20261221T140000Z
DTEND:20261221T143000Z
LOCATION:https://meet.google.com/alc-demo-123
STATUS:CONFIRMED
END:VEVENT
END:VCALENDAR</c:calendar-data>
      </d:prop>
    </d:propstat>
  </d:response>
</d:multistatus>
XML;

    $service = new CalendarSyncService;
    $service->setHttpClient(function (string $method, string $url, array $headers, string $body, ?string $user, ?string $pass) use ($caldavXml) {
        if ($pass !== 'valid-imap-pass') {
            return ['status' => 401, 'body' => 'Unauthorized', 'error' => ''];
        }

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

        if ($method === 'REPORT' && str_ends_with($url, '/caldav/home/primary/')) {
            return ['status' => 207, 'body' => $caldavXml, 'error' => ''];
        }

        return ['status' => 404, 'body' => '', 'error' => 'unexpected'];
    });

    $stats = $service->sync(['account' => 'muzi@techfusion-alchemy.xyz'], $now);

    expect($stats['accounts_processed'])->toBe(1)
        ->and($stats['created'])->toBe(1)
        ->and($stats['errors'])->toBeEmpty();

    $meeting = Meeting::where('ical_uid', 'alchemy-founder-call-1')->first();
    expect($meeting)->not->toBeNull()
        ->and($meeting->calendar_account)->toBe('muzi@techfusion-alchemy.xyz')
        ->and($meeting->meeting_url)->toBe('https://meet.google.com/alc-demo-123');
});

test('CalendarMeetingClassifier detects Teams/Zoom/Meet links, external attendees without links, and non-call events with notifications', function () {
    $classifier = new CalendarMeetingClassifier;

    // 1. Microsoft Teams meeting with external attendee
    $teamsMeeting = Meeting::create([
        'external_id' => 'ext-teams-1',
        'name' => 'APMF Global Architecture Review',
        'description' => 'Discuss lead-gen automation scope and timeline.',
        'location' => 'https://teams.microsoft.com/l/meetup-join/19%3ameeting_abc123',
        'attendees' => ['pearl@apmfglobal.com'],
        'start_at' => Carbon::parse('2026-12-23 10:00:00', 'UTC'),
        'finish_at' => Carbon::parse('2026-12-23 10:30:00', 'UTC'),
    ]);
    $teamsResult = $classifier->classify($teamsMeeting);
    expect($teamsResult['status'])->toBe('warmup_eligible')
        ->and($teamsResult['platform'])->toBe('Microsoft Teams')
        ->and($teamsResult['external_attendees'])->toHaveCount(1);

    // 2. Confirmed external meeting without a video link
    $phoneMeeting = Meeting::create([
        'external_id' => 'ext-phone-1',
        'name' => 'In-Person / Phone Scoping with John',
        'attendees' => ['john@enterprise.io'],
        'start_at' => Carbon::parse('2026-12-24 11:00:00', 'UTC'),
        'finish_at' => Carbon::parse('2026-12-24 11:30:00', 'UTC'),
    ]);
    $phoneResult = $classifier->classify($phoneMeeting);
    expect($phoneResult['status'])->toBe('warmup_eligible')
        ->and($phoneResult['platform'])->toBeNull();

    // 3. Non-call event (personal/deadline with no video link)
    $nonCall = Meeting::create([
        'external_id' => 'ext-rfp-1',
        'name' => 'CLOSING DEADLINE: Postbank RFP',
        'start_at' => Carbon::parse('2027-01-15 07:00:00', 'UTC'),
        'finish_at' => Carbon::parse('2027-01-15 08:00:00', 'UTC'),
    ]);
    $nonCallResult = $classifier->classify($nonCall);
    expect($nonCallResult['status'])->toBe('non_call_event');

    // Notifications recorded for both confirmed call and non-call event
    $callAlert = $classifier->recordSyncNotification($teamsMeeting, $teamsResult, 1);
    $nonCallAlert = $classifier->recordSyncNotification($nonCall, $nonCallResult, 1);

    expect($callAlert)->not->toBeNull()
        ->and($callAlert->category)->toBe(AlertDigestItem::CATEGORY_MEETING)
        ->and($nonCallAlert)->not->toBeNull()
        ->and($nonCallAlert->category)->toBe(AlertDigestItem::CATEGORY_GENERAL);
});

test('CalendarIndex arms a 4-touchpoint PreCallBooking directly from a Teams meeting with meeting context', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));

    try {
        $user = User::create([
            'name' => 'Muzi',
            'email' => 'muzi-precall@example.com',
            'password' => bcrypt('secret'),
        ]);
        Gate::before(fn () => true);
        $this->actingAs($user);

        $meeting = Meeting::create([
            'external_id' => 'ext-teams-arm-1',
            'calendar_source' => 'caldav',
            'calendar_account' => 'muzi@techfusion-alchemy.xyz',
            'name' => 'Harsh x Muzi | Automation and Website Lead-Gen',
            'description' => 'Review automated outbound funnel and website conversion plan.',
            'meeting_url' => 'https://teams.live.com/meet/9375483468379',
            'attendees' => ['harsh@leadgen.io'],
            'start_at' => Carbon::parse('2026-12-23 14:00:00', 'UTC'),
            'finish_at' => Carbon::parse('2026-12-23 14:30:00', 'UTC'),
        ]);

        Livewire::test(CalendarIndex::class)
            ->assertSee('ready for Pre-Call Warmups')
            ->call('openWarmupModal', $meeting->id)
            ->assertSet('showWarmupModal', true)
            ->assertSet('warmupAttendeesText', 'harsh@leadgen.io')
            ->assertSet('warmupMeetingUrl', 'https://teams.live.com/meet/9375483468379')
            ->call('armWarmupFromCalendar')
            ->assertSet('showWarmupModal', false);

        $booking = PreCallBooking::first();
        expect($booking)->not->toBeNull()
            ->and($booking->subject)->toContain('Harsh x Muzi')
            ->and($booking->meeting_url)->toBe('https://teams.live.com/meet/9375483468379')
            ->and($booking->prospect_context)->toContain('Review automated outbound funnel')
            ->and($booking->touchpoints()->count())->toBe(4);
    } finally {
        Carbon::setTestNow();
    }
});

test('CalendarIndex excludes outreach and playbook template tasks while keeping user-created tasks', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));

    try {
        $user = User::create([
            'name' => 'Muzi',
            'email' => 'muzi-cal-filter@example.com',
            'password' => bcrypt('secret'),
        ]);
        Gate::before(fn () => true);
        $this->actingAs($user);

        $dueAt = Carbon::parse('2026-12-21 12:00:00', 'UTC');

        // User-created tasks that MUST appear on the calendar
        Task::create([
            'external_id' => 'ext-custom-task-1',
            'name' => 'Prepare Q4 Board Deck',
            'due_at' => $dueAt,
        ]);
        Task::create([
            'external_id' => 'ext-custom-task-2',
            'name' => 'Follow up with Valle on contract',
            'due_at' => $dueAt,
        ]);

        // Outreach / playbook template tasks that MUST NOT appear on the calendar
        $outreachTemplates = [
            'LinkedIn Note: Angle A (Lead Velocity & Speed-to-Lead)',
            'LinkedIn Note: Angle B (Systematic Macro)',
            'Playbook Scenario 1: Accept in Silence (Audit Paper)',
            'Playbook Call Transition: Propose 30-Min Architecture Whiteboard Session',
            'Send a Connection Request and get accepted',
            'Send an introductory DM',
            'Send a DM to prospect',
            'Send an Offer DM',
            'Reach out to Jane Doe (Account Relay: John Smith was unresponsive)',
            'Follow up with Acme Lead (Nurture / Timing check-in)',
        ];

        foreach ($outreachTemplates as $idx => $name) {
            Task::create([
                'external_id' => 'ext-outreach-tpl-'.$idx,
                'name' => $name,
                'due_at' => $dueAt,
            ]);
        }

        // Verify in Month view and Agenda view (what "+more" opens via focusDay)
        $component = Livewire::test(CalendarIndex::class)
            ->assertStatus(200)
            ->assertSee('Prepare Q4 Board Deck')
            ->assertSee('Follow up with Valle on contract')
            ->assertDontSee('LinkedIn Note: Angle A')
            ->assertDontSee('Playbook Scenario 1')
            ->assertDontSee('Send a Connection Request')
            ->assertDontSee('Send an introductory DM')
            ->assertDontSee('Account Relay:')
            ->assertDontSee('Nurture / Timing check-in')
            ->assertDontSee('more')
            ->call('focusDay', '2026-12-21')
            ->assertSet('viewMode', 'agenda')
            ->assertSeeHtml('alchemy-cal-agenda-row')
            ->assertSeeHtml('alchemy-cal-agenda-card')
            ->assertSeeHtml('alchemy-cal-wrap')
            ->assertSeeHtml('data-slot="calendar-agenda-card"')
            ->assertSee('Prepare Q4 Board Deck')
            ->assertSee('Follow up with Valle on contract')
            ->assertDontSee('LinkedIn Note: Angle A')
            ->assertDontSee('Playbook Scenario 1')
            ->assertDontSee('Send a Connection Request')
            ->assertDontSee('Account Relay:');

        // Every SalesPlaybookService template name must be excluded by the scope & helper
        $playbookTemplates = app(SalesPlaybookService::class)->getTemplates();
        expect($playbookTemplates)->not->toBeEmpty();
        foreach ($playbookTemplates as $template) {
            $probe = new Task(['name' => $template['name']]);
            expect($probe->isOutreachTemplateTask())
                ->toBeTrue("Expected playbook template '{$template['name']}' to be excluded from calendar.");
        }
    } finally {
        Carbon::setTestNow();
    }
});

test('CalendarIndex allows marking open and completed tasks as uncompleted with a required reason and clearing it on completion', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));

    try {
        $user = User::create([
            'name' => 'Muzi',
            'email' => 'muzi-uncomplete@example.com',
            'password' => bcrypt('secret'),
        ]);
        Gate::before(fn () => true);
        $this->actingAs($user);

        $task = Task::create([
            'external_id' => 'ext-uncomplete-task-1',
            'name' => 'Finalize Q1 Partner Proposal',
            'due_at' => Carbon::parse('2026-12-22 14:00:00', 'UTC'),
        ]);

        // 1. Open task in calendar modal -> validation requires a real reason
        Livewire::test(CalendarIndex::class)
            ->call('openEvent', 'task', $task->id)
            ->assertSet('showEventModal', true)
            ->assertSee('Mark Uncompleted')
            ->assertSee('Mark Complete')
            ->call('openUncompleteForm')
            ->assertSet('showUncompleteForm', true)
            ->set('uncompleteReason', '  ')
            ->call('markSelectedUncompleted')
            ->assertHasErrors(['uncompleteReason' => 'required'])
            ->set('uncompleteReason', 'Client postponed review until Friday due to budget sign-off')
            ->call('markSelectedUncompleted')
            ->assertHasNoErrors()
            ->assertSet('showEventModal', false)
            ->assertSet('showUncompleteForm', false);

        $task->refresh();
        expect($task->completed_at)->toBeNull()
            ->and($task->uncompleted_at)->not->toBeNull()
            ->and($task->uncompleted_reason)->toBe('Client postponed review until Friday due to budget sign-off');

        // 2. Uncompleted task remains visible in Agenda view & Modal with its reason, and can be marked complete
        Livewire::test(CalendarIndex::class)
            ->call('setViewMode', 'agenda')
            ->assertSee('Finalize Q1 Partner Proposal')
            ->assertSee('Uncompleted')
            ->assertSee('Client postponed review until Friday due to budget sign-off')
            ->call('openEvent', 'task', $task->id)
            ->assertSee('Edit Uncompleted Reason')
            ->assertSee('Client postponed review until Friday due to budget sign-off')
            ->call('completeSelected')
            ->assertSet('showEventModal', false);

        $task->refresh();
        expect($task->completed_at)->not->toBeNull()
            ->and($task->uncompleted_at)->toBeNull()
            ->and($task->uncompleted_reason)->toBeNull();

        // 3. Toggling Completed Tasks reveals completed task and lets user mark it uncompleted with a reason
        Livewire::test(CalendarIndex::class)
            ->assertDontSee('Finalize Q1 Partner Proposal')
            ->set('showCompletedTasks', true)
            ->assertSee('Finalize Q1 Partner Proposal')
            ->call('openEvent', 'task', $task->id)
            ->assertSee('Mark Uncompleted')
            ->call('openUncompleteForm')
            ->set('uncompleteReason', 'Wrong deck version attached; needs revision')
            ->call('markSelectedUncompleted')
            ->assertHasNoErrors();

        $task->refresh();
        expect($task->completed_at)->toBeNull()
            ->and($task->uncompleted_at)->not->toBeNull()
            ->and($task->uncompleted_reason)->toBe('Wrong deck version attached; needs revision');
    } finally {
        Carbon::setTestNow();
    }
});
