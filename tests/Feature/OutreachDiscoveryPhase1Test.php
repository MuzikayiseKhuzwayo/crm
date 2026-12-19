<?php

use Carbon\Carbon;
use Carbon\CarbonInterface;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\CandidateTriageService;
use VentureDrake\LaravelCrm\Services\DiscoveryIngestService;
use VentureDrake\LaravelCrm\Services\EmailHistoryBackfillService;
use VentureDrake\LaravelCrm\Services\Imap\ImapClientInterface;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function discApiUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Discovery User',
        'email' => 'disc-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ], $attributes));
}

function discApiHeaders(User $user): array
{
    $token = $user->createToken('discovery-worker')->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

function discFakeImapClient(array $folders): ImapClientInterface
{
    return new class($folders) implements ImapClientInterface
    {
        public function __construct(public array $folders) {}

        public function connect(string $host, int $port, string $username, string $password, string $encryption = 'ssl'): void {}

        public function fetchMessages(string $folder, ?CarbonInterface $since = null, int $limit = 200): array
        {
            return array_slice($this->folders[$folder] ?? [], 0, $limit);
        }

        public function disconnect(): void {}
    };
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00', 'UTC'));
    config()->set('laravel-crm.teams', true);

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

test('AC-01 & AC-03: discovery ingest stages unknown contacts with zero pipeline pollution and filters deterministic noise', function () {
    $service = app(DiscoveryIngestService::class);

    $result = $service->ingestContacts(42, 'linkedin', 'muzi-li', OutreachContactCandidate::SOURCE_INBOX_THREAD, [
        [
            'handle' => 'https://www.linkedin.com/in/quant-partner/',
            'display_name' => 'Elena Vance',
            'headline' => 'Head of Quant Research at Apex Fund',
            'company_name' => 'Apex Fund',
            'profile_url' => 'https://www.linkedin.com/in/quant-partner',
            'thread_url' => 'https://www.linkedin.com/messaging/thread/2-abc123/',
            'sample_messages' => [
                [
                    'direction' => 'inbound',
                    'body' => 'Saw your backtesting engine work at Dubstrata, open to a chat?',
                    'occurred_at' => '2026-12-18T14:00:00Z',
                ],
            ],
        ],
        [
            'email' => 'noreply@linkedin.com',
            'display_name' => 'LinkedIn Notifications',
        ],
        [
            'email' => 'no-reply+digest@substack.com',
            'display_name' => 'Digest',
        ],
        [
            'email' => 'newsletter@saasweekly.io',
            'display_name' => 'SaaS Weekly',
        ],
        [
            'email' => 'human@marketingblast.com',
            'has_list_unsubscribe' => true,
        ],
        [
            'handle' => 'auto-bot',
            'is_automated' => true,
        ],
    ]);

    expect($result)->toMatchArray([
        'created' => 1,
        'updated' => 0,
        'matched_existing' => 0,
        'suppressed_ignored' => 0,
        'already_triaged' => 0,
        'filtered_noise' => 5,
        'skipped' => 0,
    ]);

    expect(Lead::withoutGlobalScopes()->count())->toBe(0);
    expect(Person::withoutGlobalScopes()->count())->toBe(0);

    $candidate = OutreachContactCandidate::withoutGlobalScopes()->first();
    expect($candidate)->not->toBeNull();
    expect($candidate->team_id)->toBe(42);
    expect($candidate->normalized_handle)->toBe('quant-partner');
    expect($candidate->status)->toBe(OutreachContactCandidate::STATUS_PENDING_TRIAGE);
    expect($candidate->message_count)->toBe(1);
    expect($candidate->sample_messages)->toHaveCount(1);
});

test('AC-02: idempotent dedup merges pending candidates, routes existing CRM leads straight to OutreachActivity, and enforces ignored suppression shield', function () {
    $ingest = app(DiscoveryIngestService::class);
    $triage = app(CandidateTriageService::class);

    // Existing CRM Lead that must NOT be staged
    $existingPerson = Person::create([
        'team_id' => 42,
        'first_name' => 'Marcus',
        'last_name' => 'Known',
        'linkedin' => 'https://www.linkedin.com/in/marcus-known',
    ]);
    $existingLead = Lead::create([
        'team_id' => 42,
        'person_id' => $existingPerson->id,
        'lead_status_id' => 1,
        'title' => 'Marcus Known',
        'linkedin' => 'https://www.linkedin.com/in/marcus-known',
    ]);

    // First sweep: 1 existing lead, 1 new prospect, 1 noise/personal contact to ignore
    $first = $ingest->ingestContacts(42, 'linkedin', 'muzi-li', OutreachContactCandidate::SOURCE_INBOX_THREAD, [
        [
            'handle' => 'marcus-known',
            'display_name' => 'Marcus Known',
            'thread_url' => 'https://www.linkedin.com/messaging/thread/2-marcus/',
            'sample_messages' => [
                ['direction' => 'inbound', 'body' => 'Hey Marcus here, lets sync Thursday.', 'occurred_at' => '2026-12-18T09:00:00Z'],
            ],
        ],
        [
            'handle' => 'sarah-founder',
            'display_name' => 'Sarah Founder',
            'sample_messages' => [
                ['direction' => 'outbound', 'body' => 'Hi Sarah, saw your post on outbound.', 'occurred_at' => '2026-12-17T10:00:00Z'],
            ],
        ],
        [
            'handle' => 'cousin-bob',
            'display_name' => 'Bob Family',
        ],
    ]);

    expect($first['matched_existing'])->toBe(1);
    expect($first['created'])->toBe(2);
    expect(OutreachActivity::withoutGlobalScopes()->where('lead_id', $existingLead->id)->count())->toBe(1);

    // Ignore cousin-bob
    $bob = OutreachContactCandidate::withoutGlobalScopes()->where('normalized_handle', 'cousin-bob')->firstOrFail();
    $triage->ignore($bob, 7);

    // Second sweep: cousin-bob re-appears (must be suppressed), sarah-founder gets 11 new messages (must merge & cap at 10)
    $manyMessages = [];
    for ($i = 1; $i <= 11; $i++) {
        $manyMessages[] = [
            'direction' => $i % 2 === 0 ? 'inbound' : 'outbound',
            'body' => "Follow-up message #{$i}",
            'occurred_at' => Carbon::parse('2026-12-18 10:00:00', 'UTC')->addMinutes($i)->toIso8601String(),
        ];
    }

    $second = $ingest->ingestContacts(42, 'linkedin', 'muzi-li', OutreachContactCandidate::SOURCE_INBOX_THREAD, [
        [
            'handle' => 'cousin-bob',
            'display_name' => 'Bob Family Updated',
            'sample_messages' => [
                ['direction' => 'inbound', 'body' => 'Happy holidays!', 'occurred_at' => '2026-12-19T08:00:00Z'],
            ],
        ],
        [
            'handle' => 'sarah-founder',
            'headline' => 'CEO at ScaleOps',
            'sample_messages' => $manyMessages,
        ],
    ]);

    expect($second['created'])->toBe(0);
    expect($second['updated'])->toBe(1);
    expect($second['suppressed_ignored'])->toBe(1);

    $bob->refresh();
    expect($bob->status)->toBe(OutreachContactCandidate::STATUS_IGNORED);
    expect($bob->display_name)->toBe('Bob Family');

    $sarah = OutreachContactCandidate::withoutGlobalScopes()->where('normalized_handle', 'sarah-founder')->firstOrFail();
    $sarahSamples = $sarah->sample_messages;
    expect($sarah->headline)->toBe('CEO at ScaleOps');
    expect($sarahSamples)->toHaveCount(OutreachContactCandidate::MAX_SAMPLE_MESSAGES);
    expect(end($sarahSamples)['body'])->toBe('Follow-up message #11');
});

test('AC-05: promoteToLead creates Person + Lead, attaches Venture Label, syncs sample_messages to OutreachActivity, and seeds Pass 2 cursor', function () {
    $dubstrata = ChannelIdentity::create([
        'external_id' => 'ci-dubstrata',
        'team_id' => 42,
        'name' => 'Dubstrata',
        'slug' => 'dubstrata',
    ]);

    $candidate = OutreachContactCandidate::create([
        'team_id' => 42,
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'elena-quant',
        'email' => 'elena@apexquant.io',
        'display_name' => 'Elena Vance',
        'headline' => 'Managing Partner, Quant Research',
        'company_name' => 'Apex Quant',
        'profile_url' => 'https://www.linkedin.com/in/elena-quant',
        'thread_url' => 'https://www.linkedin.com/messaging/thread/2-elena-thread/',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'status' => OutreachContactCandidate::STATUS_PENDING_TRIAGE,
        'suggested_channel_identity_id' => $dubstrata->id,
        'message_count' => 2,
        'sample_messages' => [
            [
                'direction' => 'outbound',
                'body' => 'Elena, sharing our Dubstrata backtest research.',
                'occurred_at' => '2026-12-17T09:00:00Z',
            ],
            [
                'direction' => 'inbound',
                'body' => 'Looks sharp — can we review next week?',
                'occurred_at' => '2026-12-18T11:30:00Z',
            ],
        ],
    ]);

    $result = app(CandidateTriageService::class)->promoteToLead($candidate, 99, null, 'High-intent quant partner');

    expect($result['candidate']->status)->toBe(OutreachContactCandidate::STATUS_PROMOTED_LEAD);
    expect($result['candidate']->triaged_by_user_id)->toBe(99);
    expect($result['candidate']->promoted_lead_id)->toBe($result['lead']->id);
    expect($result['candidate']->person_id)->toBe($result['person']->id);

    expect($result['person']->first_name)->toBe('Elena');
    expect($result['person']->last_name)->toBe('Vance');
    expect($result['person']->linkedin)->toBe('https://www.linkedin.com/in/elena-quant');
    expect(Email::withoutGlobalScopes()->where('emailable_id', $result['person']->id)->where('address', 'elena@apexquant.io')->exists())->toBeTrue();

    expect($result['lead']->person_id)->toBe($result['person']->id);
    expect($result['lead']->linkedin)->toBe('https://www.linkedin.com/in/elena-quant');
    expect($result['label'])->not->toBeNull();
    expect($result['label']->name)->toBe('Dubstrata');
    expect($result['lead']->labels()->where('name', 'Dubstrata')->exists())->toBeTrue();

    expect($result['activities_synced'])->toBe(2);
    expect(OutreachActivity::withoutGlobalScopes()->where('lead_id', $result['lead']->id)->count())->toBe(2);

    expect($result['cursor'])->not->toBeNull();
    expect($result['cursor']->priority)->toBe(OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST);
    expect($result['cursor']->candidate_id)->toBe($candidate->id);
    expect($result['cursor']->thread_url)->toBe('https://www.linkedin.com/messaging/thread/2-elena-thread/');
});

test('saveAsContact creates Person without Lead and bulkTriage processes multiple candidates', function () {
    $alchemy = ChannelIdentity::create([
        'external_id' => 'ci-alchemy',
        'team_id' => 42,
        'name' => 'Alchemy',
        'slug' => 'alchemy',
    ]);

    $c1 = OutreachContactCandidate::create([
        'team_id' => 42,
        'platform' => 'email',
        'account_key' => 'muzi@techfusion-alchemy.xyz',
        'email' => 'mentor@advisor.io',
        'display_name' => 'David Mentor',
        'discovery_source' => OutreachContactCandidate::SOURCE_IMAP_INBOX,
        'sample_messages' => [
            ['direction' => 'inbound', 'body' => 'Great catching up over coffee.', 'occurred_at' => '2026-12-18T12:00:00Z'],
        ],
    ]);
    $c2 = OutreachContactCandidate::create([
        'team_id' => 42,
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'recruiter-spam',
        'display_name' => 'Recruiter Spam',
        'discovery_source' => OutreachContactCandidate::SOURCE_CONNECTIONS_LIST,
    ]);

    $triage = app(CandidateTriageService::class);
    $saved = $triage->saveAsContact($c1, 5, $alchemy->id);

    expect($saved['candidate']->status)->toBe(OutreachContactCandidate::STATUS_SAVED_CONTACT);
    expect($saved['person']->first_name)->toBe('David');
    expect($saved['label']?->name)->toBe('Alchemy');
    expect($saved['activities_synced'])->toBe(1);
    expect(Lead::withoutGlobalScopes()->count())->toBe(0);
    expect(OutreachActivity::withoutGlobalScopes()->where('person_id', $saved['person']->id)->count())->toBe(1);

    $bulk = $triage->bulkTriage([$c2->id], CandidateTriageService::ACTION_IGNORE, 42, 5);
    expect($bulk['processed'])->toBe(1);
    expect($c2->refresh()->status)->toBe(OutreachContactCandidate::STATUS_IGNORED);
});

test('EmailHistoryBackfillService discover_unmatched mode stages unmatched human emails while preserving default backwards compatibility', function () {
    config()->set('laravel-crm.teams', false);

    EmailAccount::create([
        'name' => 'Alchemy Primary',
        'from_email' => 'muzi@techfusion-alchemy.xyz',
        'from_name' => 'Muzi',
        'driver' => 'smtp',
        'is_active' => true,
        'credentials' => [
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_username' => 'muzi@techfusion-alchemy.xyz',
            'imap_password' => 'secret',
        ],
    ]);

    $rawInboundHuman = implode("\r\n", [
        'From: Jordan Blake <jordan@prospectco.com>',
        'To: muzi@techfusion-alchemy.xyz',
        'Subject: Interested in Alchemy outbound',
        'Date: Fri, 18 Dec 2026 14:30:00 +0000',
        'Message-ID: <msg-inbound-human-1@prospectco.com>',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Hey Muzi, we want to automate our B2B outreach.',
    ]);

    $rawOutboundHuman = implode("\r\n", [
        'From: Muzi <muzi@techfusion-alchemy.xyz>',
        'To: Priya Patel <priya@quantlab.ai>',
        'Subject: Dubstrata strategy overview',
        'Date: Fri, 18 Dec 2026 16:00:00 +0000',
        'Message-ID: <msg-outbound-human-1@techfusion-alchemy.xyz>',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Hi Priya, attached is the backtest summary.',
    ]);

    $rawNewsletter = implode("\r\n", [
        'From: Weekly Digest <digest@newsletter-site.com>',
        'To: muzi@techfusion-alchemy.xyz',
        'Subject: Top 10 AI Tools',
        'List-Unsubscribe: <mailto:unsub@newsletter-site.com>',
        'Date: Fri, 18 Dec 2026 11:00:00 +0000',
        'Message-ID: <msg-newsletter-1@newsletter-site.com>',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Unsubscribe anytime.',
    ]);

    $rawNoReply = implode("\r\n", [
        'From: System <noreply@stripe.com>',
        'To: muzi@techfusion-alchemy.xyz',
        'Subject: Receipt',
        'Date: Fri, 18 Dec 2026 12:00:00 +0000',
        'Message-ID: <msg-noreply-1@stripe.com>',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        'Your invoice is paid.',
    ]);

    $service = new EmailHistoryBackfillService(
        imapClientFactory: fn () => discFakeImapClient([
            'INBOX' => [
                ['uid' => 1, 'raw' => $rawInboundHuman],
                ['uid' => 2, 'raw' => $rawNewsletter],
                ['uid' => 3, 'raw' => $rawNoReply],
            ],
            'Sent' => [
                ['uid' => 4, 'raw' => $rawOutboundHuman],
            ],
        ])
    );

    // 1. Default mode (discover_unmatched = false): 0 candidates created
    $defaultSummary = $service->backfill(['since' => '30d']);
    expect($defaultSummary['discovered'])->toBe(0);
    expect($defaultSummary['unmatched'])->toBe(4);
    expect(OutreachContactCandidate::withoutGlobalScopes()->count())->toBe(0);

    // 2. Discovery mode (discover_unmatched = true): stages 2 human contacts, skips newsletter + noreply
    $discSummary = $service->backfill(['since' => '30d', 'discover_unmatched' => true]);
    expect($discSummary['discovered'])->toBe(2);
    expect($discSummary['skipped'])->toBe(2);

    $jordan = OutreachContactCandidate::withoutGlobalScopes()->where('email', 'jordan@prospectco.com')->first();
    expect($jordan)->not->toBeNull();
    expect($jordan->discovery_source)->toBe(OutreachContactCandidate::SOURCE_IMAP_INBOX);
    expect($jordan->display_name)->toBe('Jordan Blake');
    expect($jordan->sample_messages[0]['subject'])->toBe('Interested in Alchemy outbound');

    $priya = OutreachContactCandidate::withoutGlobalScopes()->where('email', 'priya@quantlab.ai')->first();
    expect($priya)->not->toBeNull();
    expect($priya->discovery_source)->toBe(OutreachContactCandidate::SOURCE_IMAP_SENT);
    expect($priya->display_name)->toBe('Priya Patel');
    expect($priya->sample_messages[0]['direction'])->toBe(OutreachActivity::DIRECTION_OUTBOUND);
});

test('REST API v2 discovery endpoints ingest, start-sweep, status, and triage end-to-end with team isolation', function () {
    $user = discApiUser(['current_team_id' => 77]);
    $headers = discApiHeaders($user);

    $identity = ChannelIdentity::create([
        'external_id' => 'ci-alchemy-77',
        'team_id' => 77,
        'name' => 'Alchemy',
        'slug' => 'alchemy',
    ]);

    $health = SocialAccountHealth::create([
        'external_id' => 'sah-77',
        'team_id' => 77,
        'channel_identity_id' => $identity->id,
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
    ]);

    // 1. Start sweep
    $sweepResp = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/discovery/start-sweep', [
            'platform' => 'linkedin',
        ])
        ->assertOk()
        ->assertJsonPath('data.social_accounts_signaled', 1);

    expect($health->refresh()->discovery_sweep_requested_at)->not->toBeNull();

    // 2. Ingest discovered contacts
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/discovery/ingest', [
            'platform' => 'linkedin',
            'account_key' => 'muzi-li',
            'discovery_source' => 'inbox_thread',
            'contacts' => [
                [
                    'handle' => 'alex-cto',
                    'display_name' => 'Alex Rivera',
                    'headline' => 'CTO at FinEdge',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/2-alex-cto/',
                    'sample_messages' => [
                        ['direction' => 'inbound', 'body' => 'Tell me more about Alchemy.', 'occurred_at' => '2026-12-18T15:00:00Z'],
                    ],
                ],
                [
                    'email' => 'noreply@automated.com',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.created', 1)
        ->assertJsonPath('data.filtered_noise', 1);

    // 3. Status endpoint reflects counts + active sweep request
    $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/discovery/status')
        ->assertOk()
        ->assertJsonPath('data.pending_triage', 1)
        ->assertJsonPath('data.counts.pending_triage', 1)
        ->assertJsonCount(1, 'data.social_sweep_requests');

    $candidate = OutreachContactCandidate::withoutGlobalScopes()->where('normalized_handle', 'alex-cto')->firstOrFail();

    // 4. Triage endpoint promotes to Lead
    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/outreach/discovery/candidates/{$candidate->id}/triage", [
            'action' => 'promote_lead',
            'channel_identity_id' => $identity->id,
            'notes' => 'Warm inbound',
        ])
        ->assertOk()
        ->assertJsonPath('data.candidate.status', OutreachContactCandidate::STATUS_PROMOTED_LEAD)
        ->assertJsonPath('data.label_name', 'Alchemy')
        ->assertJsonPath('data.activities_synced', 1);

    expect($candidate->refresh()->promoted_lead_id)->not->toBeNull();

    // 5. Cross-team isolation returns 404
    auth()->forgetGuards();
    $otherUser = discApiUser(['current_team_id' => 999]);
    $this->withHeaders(discApiHeaders($otherUser))
        ->postJson("/crm/api/v2/outreach/discovery/candidates/{$candidate->id}/triage", [
            'action' => 'ignore',
        ])
        ->assertNotFound();
});
