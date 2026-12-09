<?php

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Schedule;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\EmailHistoryBackfillService;
use VentureDrake\LaravelCrm\Services\Imap\ImapClientInterface;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
    config()->set('laravel-crm.teams', false);

    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

afterEach(function () {
    Carbon::setTestNow();
});

test('OutreachActivity supports email platform labels and headlines', function () {
    $sent = new OutreachActivity([
        'platform' => OutreachActivity::PLATFORM_EMAIL,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'source' => OutreachActivity::SOURCE_IMAP_BACKFILL,
    ]);

    expect($sent->platformLabel())->toBe('Email');
    expect($sent->activityTypeLabel())->toBe('Email Sent');
    expect($sent->headline('Muzi'))->toBe('Muzi sent an Email');

    $received = new OutreachActivity([
        'platform' => OutreachActivity::PLATFORM_EMAIL,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'sender_name' => 'Lakshaya Soin',
        'source' => OutreachActivity::SOURCE_IMAP_BACKFILL,
    ]);

    expect($received->platformLabel())->toBe('Email');
    expect($received->activityTypeLabel())->toBe('Email Received');
    expect($received->headline())->toBe('Lakshaya Soin sent an Email');

    // Social platforms keep their existing labels
    $linkedinDm = new OutreachActivity([
        'platform' => 'linkedin',
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
    ]);

    expect($linkedinDm->platformLabel())->toBe('LinkedIn');
    expect($linkedinDm->activityTypeLabel())->toBe('DM Sent');
});

function fakeImapClient(array $folders = []): ImapClientInterface
{
    return new class($folders) implements ImapClientInterface
    {
        public array $connectedWith = [];

        public bool $disconnected = false;

        /** @var array<string, array<int, array{uid: int, raw: string}>> */
        public array $folders;

        public function __construct(array $folders)
        {
            $this->folders = $folders;
        }

        public function connect(string $host, int $port, string $username, string $password, string $encryption = 'ssl'): void
        {
            $this->connectedWith[] = compact('host', 'port', 'username', 'password', 'encryption');
        }

        public function fetchMessages(string $folder, ?CarbonInterface $since = null, int $limit = 200): array
        {
            $messages = $this->folders[$folder] ?? [];

            return array_slice($messages, 0, $limit);
        }

        public function disconnect(): void
        {
            $this->disconnected = true;
        }
    };
}

test('backfills exact-email matched inbound and outbound emails with historical Activity.created_at and stripped quoted replies', function () {
    $person = Person::create(['first_name' => 'Lakshaya', 'last_name' => 'Soin']);
    Email::create([
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
        'address' => 'Lakshaya.soin@numidatech.com',
        'primary' => true,
    ]);
    $lead = Lead::create([
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Numida - Lakshaya Soin',
    ]);

    $account = EmailAccount::create([
        'name' => 'Muzi PrivateEmail',
        'driver' => 'smtp',
        'from_name' => 'Muzi',
        'from_email' => 'muzi@techfusionautomata.com',
        'is_active' => true,
        'credentials' => [
            'host' => 'mail.privateemail.com',
            'port' => 465,
            'encryption' => 'ssl',
            'username' => 'muzi@techfusionautomata.com',
            'password' => 'secret-pass',
        ],
    ]);

    $rawInbound = implode("\r\n", [
        'Message-ID: <reply-001@numidatech.com>',
        'In-Reply-To: <outbound-001@techfusionautomata.com>',
        'References: <outbound-001@techfusionautomata.com>',
        'Date: Tue, 01 Dec 2026 14:22:15 +0300',
        'From: "Lakshaya Soin" <lakshaya.soin@numidatech.com>',
        'To: Muzi <muzi@techfusionautomata.com>',
        'Cc: Chris Kariuki <chris.kariuki@numidatech.com>, Brian Ochoo <brian.ochoo@numidatech.com>',
        'Subject: Re: Numida AI Automation Briefing',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Hi Muzi,',
        '',
        'Thanks for sending this over. Looping in Chris and Brian for Thursday.',
        '',
        'On Tue, Dec 1, 2026 at 10:00 AM Muzi <muzi@techfusionautomata.com> wrote:',
        '> Hi Lakshaya,',
        '> Here is the briefing ahead of our call.',
        '> Best, Muzi',
    ]);

    $rawOutbound = implode("\r\n", [
        'Message-ID: <outbound-001@techfusionautomata.com>',
        'Date: Tue, 01 Dec 2026 08:00:00 +0000',
        'From: Muzi <muzi@techfusionautomata.com>',
        'To: Lakshaya Soin <lakshaya.soin@numidatech.com>',
        'Subject: Numida AI Automation Briefing',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Hi Lakshaya,',
        '',
        'Here is the briefing ahead of our call.',
    ]);

    $fakeImap = fakeImapClient([
        'INBOX' => [['uid' => 102, 'raw' => $rawInbound]],
        'Sent' => [['uid' => 55, 'raw' => $rawOutbound]],
    ]);

    $service = new EmailHistoryBackfillService(
        app(OutreachActivityService::class),
        fn () => $fakeImap
    );

    $result = $service->backfill([
        'account' => $account->id,
        'since' => '90d',
        'folders' => ['INBOX', 'Sent'],
        'limit' => 200,
    ]);

    expect($result['created'])->toBe(2);
    expect($result['deduplicated'])->toBe(0);
    expect($result['unmatched'])->toBe(0);
    expect($fakeImap->disconnected)->toBeTrue();

    $activities = OutreachActivity::query()->orderBy('occurred_at')->get();
    expect($activities)->toHaveCount(2);

    $outbound = $activities[0];
    expect($outbound->platform)->toBe('email');
    expect($outbound->source)->toBe('imap_backfill');
    expect($outbound->activity_type)->toBe(OutreachActivity::TYPE_MESSAGE_SENT);
    expect($outbound->direction)->toBe(OutreachActivity::DIRECTION_OUTBOUND);
    expect($outbound->lead_id)->toBe($lead->id);
    expect($outbound->occurred_at->utc()->toIso8601String())->toBe('2026-12-01T08:00:00+00:00');
    expect($outbound->metadata['message_id'])->toBe('<outbound-001@techfusionautomata.com>');
    expect($outbound->metadata['subject'])->toBe('Numida AI Automation Briefing');
    expect($outbound->metadata['timestamp_precision'])->toBe('exact');

    $inbound = $activities[1];
    expect($inbound->platform)->toBe('email');
    expect($inbound->activity_type)->toBe(OutreachActivity::TYPE_MESSAGE_RECEIVED);
    expect($inbound->direction)->toBe(OutreachActivity::DIRECTION_INBOUND);
    expect($inbound->lead_id)->toBe($lead->id);
    expect($inbound->occurred_at->utc()->toIso8601String())->toBe('2026-12-01T11:22:15+00:00');
    expect($inbound->body)->toContain('Looping in Chris and Brian');
    expect($inbound->body)->not->toContain('On Tue, Dec 1, 2026');
    expect($inbound->body)->not->toContain('> Hi Lakshaya');
    expect($inbound->metadata['in_reply_to'])->toBe('<outbound-001@techfusionautomata.com>');
    expect($inbound->metadata['cc'])->toContain('chris.kariuki@numidatech.com');

    // Exact historical Activity.created_at placed on Lead timeline
    $timelineActivity = Activity::query()
        ->where('recordable_type', $inbound->getMorphClass())
        ->where('recordable_id', $inbound->id)
        ->first();

    expect($timelineActivity)->not->toBeNull();
    expect($timelineActivity->timelineable_id)->toBe($lead->id);
    expect($timelineActivity->created_at->utc()->toIso8601String())->toBe('2026-12-01T11:22:15+00:00');
});

test('matches corporate domain fallback while excluding free webmail domains', function () {
    // Numida lead with Lakshaya's corporate email
    $numidaOrg = Organization::create(['name' => 'Numida']);
    $lakshaya = Person::create([
        'first_name' => 'Lakshaya',
        'last_name' => 'Soin',
        'organization_id' => $numidaOrg->id,
    ]);
    Email::create([
        'emailable_type' => Person::class,
        'emailable_id' => $lakshaya->id,
        'address' => 'lakshaya.soin@numidatech.com',
        'primary' => true,
    ]);
    $numidaLead = Lead::create([
        'person_id' => $lakshaya->id,
        'organization_id' => $numidaOrg->id,
        'lead_status_id' => 1,
        'title' => 'Numida Deal',
    ]);

    // Separate lead with a free Gmail address
    $gmailPerson = Person::create(['first_name' => 'Jane', 'last_name' => 'Personal']);
    Email::create([
        'emailable_type' => Person::class,
        'emailable_id' => $gmailPerson->id,
        'address' => 'jane.personal@gmail.com',
        'primary' => true,
    ]);
    Lead::create([
        'person_id' => $gmailPerson->id,
        'lead_status_id' => 1,
        'title' => 'Jane Personal Lead',
    ]);

    $account = EmailAccount::create([
        'name' => 'Primary Mailbox',
        'driver' => 'smtp',
        'from_email' => 'muzi@techfusionautomata.com',
        'is_active' => true,
        'credentials' => [
            'imap_host' => 'mail.privateemail.com',
            'imap_port' => 993,
            'username' => 'muzi@techfusionautomata.com',
            'password' => 'secret',
        ],
    ]);

    // Email from a NEW stakeholder at numidatech.com (not yet in CRM) -> should match Numida via corporate domain
    $corporateMsg = implode("\r\n", [
        'Message-ID: <corp-001@numidatech.com>',
        'Date: Wed, 02 Dec 2026 09:15:00 +0000',
        'From: Chris Kariuki <chris.kariuki@numidatech.com>',
        'To: Muzi <muzi@techfusionautomata.com>',
        'Subject: Re: Numida AI Automation Briefing',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Looking forward to seeing the credit scoring workflow demo.',
        '',
        '-----Original Message-----',
        'From: Muzi <muzi@techfusionautomata.com>',
        'Sent: Tuesday, December 1, 2026 10:00 AM',
        'Subject: Numida AI Automation Briefing',
        'Original thread body here.',
    ]);

    // Email from a random gmail.com stranger -> MUST NOT match Jane's gmail.com lead
    $gmailStrangerMsg = implode("\r\n", [
        'Message-ID: <gmail-stranger@gmail.com>',
        'Date: Wed, 02 Dec 2026 10:00:00 +0000',
        'From: Random Stranger <random.stranger@gmail.com>',
        'To: Muzi <muzi@techfusionautomata.com>',
        'Subject: Unrelated Gmail',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Hey there from a random gmail address.',
    ]);

    // Email from outlook.com stranger -> MUST NOT match anything
    $outlookStrangerMsg = implode("\r\n", [
        'Message-ID: <outlook-stranger@outlook.com>',
        'Date: Wed, 02 Dec 2026 10:05:00 +0000',
        'From: Another Stranger <stranger@outlook.com>',
        'To: Muzi <muzi@techfusionautomata.com>',
        'Subject: Unrelated Outlook',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Hey there from outlook.',
    ]);

    $fakeImap = fakeImapClient([
        'INBOX' => [
            ['uid' => 201, 'raw' => $corporateMsg],
            ['uid' => 202, 'raw' => $gmailStrangerMsg],
            ['uid' => 203, 'raw' => $outlookStrangerMsg],
        ],
    ]);

    $service = new EmailHistoryBackfillService(
        app(OutreachActivityService::class),
        fn () => $fakeImap
    );

    $result = $service->backfill([
        'account' => $account->id,
        'since' => '90d',
        'folders' => ['INBOX'],
    ]);

    expect($result['created'])->toBe(1);
    expect($result['unmatched'])->toBe(2);

    $activity = OutreachActivity::query()->first();
    expect($activity)->not->toBeNull();
    expect($activity->lead_id)->toBe($numidaLead->id);
    expect($activity->metadata['match_strategy'])->toBe('corporate_domain');
    expect($activity->body)->toBe('Looking forward to seeing the credit scoring workflow demo.');
    expect($activity->body)->not->toContain('Original Message');
});

test('backfill is idempotent by message_id and preserves distinct messages with identical short bodies', function () {
    $person = Person::create(['first_name' => 'Brian', 'last_name' => 'Ochoo']);
    Email::create([
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
        'address' => 'brian.ochoo@numidatech.com',
        'primary' => true,
    ]);
    $lead = Lead::create([
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Numida - Brian Ochoo',
    ]);

    $account = EmailAccount::create([
        'name' => 'Primary Mailbox',
        'driver' => 'smtp',
        'from_email' => 'muzi@techfusionautomata.com',
        'is_active' => true,
        'credentials' => [
            'imap_host' => 'mail.privateemail.com',
            'imap_port' => 993,
            'username' => 'muzi@techfusionautomata.com',
            'password' => 'secret',
        ],
    ]);

    $msg1 = implode("\r\n", [
        'Message-ID: <msg-unique-1@numidatech.com>',
        'Date: Thu, 03 Dec 2026 09:00:00 +0000',
        'From: Brian Ochoo <brian.ochoo@numidatech.com>',
        'To: Muzi <muzi@techfusionautomata.com>',
        'Subject: Re: Demo Time',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Sounds good, see you then!',
    ]);

    $msg2 = implode("\r\n", [
        'Message-ID: <msg-unique-2@numidatech.com>',
        'Date: Fri, 04 Dec 2026 11:00:00 +0000',
        'From: Brian Ochoo <brian.ochoo@numidatech.com>',
        'To: Muzi <muzi@techfusionautomata.com>',
        'Subject: Re: Follow-up Call',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Sounds good, see you then!',
    ]);

    $fakeImap = fakeImapClient([
        'INBOX' => [
            ['uid' => 302, 'raw' => $msg2],
            ['uid' => 301, 'raw' => $msg1],
        ],
    ]);

    $service = new EmailHistoryBackfillService(
        app(OutreachActivityService::class),
        fn () => $fakeImap
    );

    // Dry-run writes nothing
    $dry = $service->backfill([
        'account' => $account->id,
        'folders' => ['INBOX'],
        'dry_run' => true,
    ]);
    expect($dry['created'])->toBe(2);
    expect(OutreachActivity::query()->count())->toBe(0);

    // First real run creates both distinct Message-IDs even though bodies are identical
    $first = $service->backfill([
        'account' => $account->id,
        'folders' => ['INBOX'],
    ]);
    expect($first['created'])->toBe(2);
    expect($first['deduplicated'])->toBe(0);
    expect(OutreachActivity::query()->where('lead_id', $lead->id)->count())->toBe(2);
    expect(Activity::query()->where('timelineable_id', $lead->id)->count())->toBe(2);

    // Second run with same messages is 100% idempotent
    $second = $service->backfill([
        'account' => $account->id,
        'folders' => ['INBOX'],
    ]);
    expect($second['created'])->toBe(0);
    expect($second['deduplicated'])->toBe(2);
    expect(OutreachActivity::query()->where('lead_id', $lead->id)->count())->toBe(2);
    expect(Activity::query()->where('timelineable_id', $lead->id)->count())->toBe(2);
});

test('parses multipart MIME quoted-printable bodies and runs via crm:backfill-email-history Artisan command', function () {
    $person = Person::create(['first_name' => 'Lakshaya', 'last_name' => 'Soin']);
    Email::create([
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
        'address' => 'lakshaya.soin@numidatech.com',
        'primary' => true,
    ]);
    $lead = Lead::create([
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Numida Multipart Test',
    ]);

    config()->set('laravel-crm.email_backfill', [
        'imap_host' => 'mail.privateemail.com',
        'imap_port' => 993,
        'imap_encryption' => 'ssl',
        'imap_username' => 'muzi@techfusionautomata.com',
        'imap_password' => 'fallback-pass',
        'email' => 'muzi@techfusionautomata.com',
    ]);

    $multipartRaw = implode("\r\n", [
        'Message-ID: <mime-001@numidatech.com>',
        'Date: Sat, 05 Dec 2026 15:30:00 +0000',
        'From: Lakshaya Soin <lakshaya.soin@numidatech.com>',
        'To: Muzi <muzi@techfusionautomata.com>',
        'Subject: =?UTF-8?Q?Numida_=E2=80=94_Pre-Call_Notes?=',
        'Content-Type: multipart/alternative; boundary="bndry_123"',
        '',
        '--bndry_123',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        '',
        'We want to automate=20collections and credit underwriting.',
        '',
        'On Fri, Dec 4, 2026 at 5:00 PM Muzi <muzi@techfusionautomata.com> wrote:',
        '> Excited to chat next week!',
        '--bndry_123',
        'Content-Type: text/html; charset=UTF-8',
        '',
        '<p>We want to automate collections and credit underwriting.</p>',
        '--bndry_123--',
    ]);

    $fakeImap = fakeImapClient([
        'INBOX' => [['uid' => 401, 'raw' => $multipartRaw]],
    ]);

    app()->bind(EmailHistoryBackfillService::class, fn () => new EmailHistoryBackfillService(
        app(OutreachActivityService::class),
        fn () => $fakeImap
    ));

    $this->artisan('crm:backfill-email-history', [
        '--since' => '90d',
        '--folders' => 'INBOX',
        '--limit' => 50,
    ])
        ->expectsOutputToContain('accounts=1 fetched=1 created=1')
        ->assertExitCode(0);

    $activity = OutreachActivity::query()->where('lead_id', $lead->id)->first();
    expect($activity)->not->toBeNull();
    expect($activity->body)->toBe('We want to automate collections and credit underwriting.');
    expect($activity->metadata['subject'])->toBe('Numida — Pre-Call Notes');
});

test('schedules incremental crm:backfill-email-history every 30 minutes', function () {
    $schedule = app(Schedule::class);
    $events = collect($schedule->events());

    $event = $events->first(fn ($e) => str_contains((string) $e->command, 'crm:backfill-email-history --since=2d'));

    expect($event)->not->toBeNull();
    expect($event->expression)->toBe('*/30 * * * *');
});
