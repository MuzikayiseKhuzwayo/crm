<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Channels\ChannelHub;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\ChannelHealthPlaybookService;
use VentureDrake\LaravelCrm\Services\ChannelIdentityService;
use VentureDrake\LaravelCrm\Services\EmailCrossWarmupService;
use VentureDrake\LaravelCrm\Services\EmailHistoryBackfillService;
use VentureDrake\LaravelCrm\Services\IdentityReputationProofService;
use VentureDrake\LaravelCrm\Services\SocialAccountHealthService;
use VentureDrake\LaravelCrm\Services\SocialWarmupService;

test('Phase 1: ChannelIdentityService auto-links channels, computes composite reputation, and flags critical spillover', function () {
    $ea = EmailAccount::create([
        'name' => 'Techfusion Sales',
        'from_email' => 'sales@techfusion-alchemy.xyz',
        'driver' => 'resend',
        'is_active' => true,
    ]);
    $domain = EmailDomainHealth::create([
        'domain' => 'techfusion-alchemy.xyz',
        'score' => 100,
        'status' => 'healthy',
        'spf_status' => 'pass',
        'dkim_status' => 'pass',
        'dmarc_status' => 'pass',
        'mx_status' => 'pass',
    ]);
    $socialHealthy = SocialAccountHealth::create([
        'platform' => 'linkedin',
        'account_key' => 'techfusion_automata',
        'score' => 92,
        'status' => 'healthy',
    ]);
    $socialCritical = SocialAccountHealth::create([
        'platform' => 'instagram',
        'account_key' => 'techfusion_automata',
        'score' => 42,
        'status' => 'critical',
    ]);

    $identities = app(ChannelIdentityService::class)->syncAndScoreAll();
    $tf = $identities->firstWhere('slug', 'techfusion_automata');

    expect($tf)->not->toBeNull();
    expect($ea->fresh()->channel_identity_id)->toBe($tf->id);
    expect($domain->fresh()->channel_identity_id)->toBe($tf->id);
    expect($socialHealthy->fresh()->channel_identity_id)->toBe($tf->id);
    expect($socialCritical->fresh()->channel_identity_id)->toBe($tf->id);
    expect($tf->composite_score)->toBe(78);
    expect($tf->has_critical_spillover)->toBeTrue();
    expect($tf->reputation_tier)->toBe(ChannelIdentity::TIER_AT_RISK);
});

test('Phase 1: /crm/channels route and ChannelHub Livewire tabs load cleanly', function () {
    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
        'view crm settings',
    ]);

    $person = Person::create(['first_name' => 'Sam', 'last_name' => 'Ops']);
    $lead = Lead::create(['title' => 'Sam Lead', 'person_id' => $person->id]);

    SocialAccountHealth::create([
        'platform' => 'x',
        'account_key' => 'techfusion_automata',
        'score' => 95,
        'status' => 'healthy',
    ]);

    OutreachActivity::create([
        'external_id' => (string) Str::uuid(),
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => 'x',
        'account_key' => 'techfusion_automata',
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'Interested in the pilot sprint!',
        'content_hash' => hash('sha256', 'pilot-sprint-inbound-1'),
        'source' => 'worker',
        'occurred_at' => now(),
    ]);

    $this->get(route('laravel-crm.channels.index'))->assertOk();

    Livewire::test(ChannelHub::class)
        ->assertSee('Channels & Identity Reputation')
        ->call('setTab', 'accounts')
        ->assertSet('activeTab', 'accounts')
        ->call('setTab', 'warmup')
        ->assertSet('activeTab', 'warmup')
        ->call('setTab', 'activity')
        ->assertSet('activeTab', 'activity')
        ->assertSee('Interested in the pilot sprint!')
        ->call('setTab', 'identity')
        ->assertSet('activeTab', 'identity');
});

test('Phase 2: Cross-inbox email warmup sends tagged messages, replies on next cycle, and is excluded from lead IMAP backfill', function () {
    Http::fake([
        'https://api.resend.com/emails' => Http::response(['id' => 're_warmup_1'], 200),
    ]);

    $inboxA = EmailAccount::create([
        'name' => 'Inbox A',
        'from_email' => 'muzi@techfusion-alchemy.xyz',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_key_a'],
        'daily_limit' => 50,
        'is_active' => true,
        'cross_warmup_enabled' => true,
        'cross_warmup_daily_target' => 5,
    ]);

    $inboxB = EmailAccount::create([
        'name' => 'Inbox B',
        'from_email' => 'ops@dubstrata.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_key_b'],
        'daily_limit' => 50,
        'is_active' => true,
        'cross_warmup_enabled' => true,
        'cross_warmup_daily_target' => 5,
    ]);

    $now = Carbon::parse('2026-12-10 09:00:00', 'UTC');
    $first = app(EmailCrossWarmupService::class)->runCycle(null, $now);

    expect($first['sent'])->toBe(2);
    expect($first['failed'])->toBe(0);
    expect(ChannelWarmupLog::where('action', ChannelWarmupLog::ACTION_CROSS_SEND)->count())->toBe(2);

    // Next cycle should reply to the initial sends
    $second = app(EmailCrossWarmupService::class)->runCycle(null, $now->copy()->addHour());
    expect($second['replies_sent'])->toBe(2);

    // Ensure IMAP backfill excludes X-CRM-Warmup emails from lead OutreachActivity
    $person = Person::create(['first_name' => 'Peer', 'last_name' => 'Mailbox']);
    Email::create([
        'address' => 'ops@dubstrata.com',
        'primary' => true,
        'subscribed' => true,
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
    ]);
    Lead::create(['title' => 'Peer Lead', 'person_id' => $person->id]);

    $rawWarmup = "From: ops@dubstrata.com\r\nTo: muzi@techfusion-alchemy.xyz\r\nSubject: Re: Quick schedule check\r\nMessage-ID: <warmup-test-1@dubstrata.com>\r\nX-CRM-Warmup: 1\r\nDate: Thu, 10 Dec 2026 09:30:00 +0000\r\n\r\nTuesday works well!";

    $backfill = app(EmailHistoryBackfillService::class);
    $parsed = $backfill->parseRawMessage($rawWarmup);
    expect($parsed['is_warmup'])->toBeTrue();

    $ref = new ReflectionMethod($backfill, 'ingestParsedMessage');
    $ref->setAccessible(true);
    $outcome = $ref->invoke($backfill, $parsed, ['email' => 'muzi@techfusion-alchemy.xyz', 'team_id' => null], false);

    expect($outcome)->toBe('skipped');
    expect(OutreachActivity::where('platform', OutreachActivity::PLATFORM_EMAIL)->count())->toBe(0);
});

test('Phase 2: SocialWarmupService advances clean accounts, SocialAccountHealthService auto-enforces probation, and Playbook generates DNS snippets', function () {
    $now = Carbon::parse('2026-12-10 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $cleanSocial = SocialAccountHealth::create([
            'platform' => 'linkedin',
            'account_key' => 'clean_acct',
            'score' => 92,
            'status' => 'healthy',
            'warmup_enabled' => true,
            'warmup_stage' => 1,
            'warmup_started_at' => $now->copy()->subDays(5),
        ]);

        // Without proof-of-human comments, Stage 1 must hold even after 5 days
        $heldSummary = app(SocialWarmupService::class)->tickAll(null, $now);
        expect($heldSummary['advanced'])->toBe(0);
        expect($cleanSocial->fresh()->warmup_stage)->toBe(1);

        // Log 5 proof-of-human comments -> Stage 1 advances to Stage 2
        $warmupSvc = app(SocialWarmupService::class);
        for ($i = 1; $i <= 5; $i++) {
            $warmupSvc->recordHumanEngagement('linkedin', 'clean_acct', null, ['source' => 'opportunity'], $now->copy()->subDays(1));
        }

        $summary = $warmupSvc->tickAll(null, $now);
        expect($summary['advanced'])->toBe(1);
        expect($cleanSocial->fresh()->warmup_stage)->toBe(2);

        // Record a severe incident -> probation active -> auto_enforced must flip to true and mode to enforced
        $tripped = app(SocialAccountHealthService::class)->recordIncident('instagram', 'ig_test', 'rate_limited', null, $now);
        expect($tripped->isProbationActive($now))->toBeTrue();
        expect($tripped->isProbationActive())->toBeTrue();
        expect($tripped->auto_enforced)->toBeTrue();
        expect($tripped->mode)->toBe(SocialAccountHealth::MODE_ENFORCED);

        $domain = EmailDomainHealth::create([
            'domain' => 'dubstrata.com',
            'score' => 65,
            'status' => 'warning',
            'spf_status' => 'pass',
            'dkim_status' => 'missing',
            'dmarc_status' => 'missing',
            'mx_status' => 'pass',
        ]);

        $playbook = app(ChannelHealthPlaybookService::class);
        $dnsSnippets = $playbook->dnsRemediationSnippets($domain);
        expect(count($dnsSnippets))->toBe(2);
        expect($playbook->socialPlaybook($tripped))->not->toBeEmpty();
    } finally {
        Carbon::setTestNow();
    }
});

test('Phase 3: Portable Identity Proof returns 404 when disabled and valid HMAC-SHA256 signed JSON & HTML card when enabled', function () {
    $identity = ChannelIdentity::create([
        'slug' => 'techfusion_automata',
        'name' => 'Techfusion Automata',
        'composite_score' => 94,
        'reputation_tier' => ChannelIdentity::TIER_VERIFIED,
        'status' => ChannelIdentity::STATUS_HEALTHY,
        'public_proof_enabled' => false,
    ]);

    EmailDomainHealth::create([
        'channel_identity_id' => $identity->id,
        'domain' => 'techfusion-alchemy.xyz',
        'score' => 100,
        'status' => 'healthy',
        'spf_status' => 'pass',
        'dkim_status' => 'pass',
        'dmarc_status' => 'pass',
        'mx_status' => 'pass',
    ]);

    // Disabled -> 404
    $this->get(route('laravel-crm.identity-proof.show', ['slug' => 'techfusion_automata']))->assertNotFound();
    $this->get(route('laravel-crm.identity-proof.json', ['slug' => 'techfusion_automata']))->assertNotFound();

    // Enable public proof
    $identity->ensureSigningSecret();
    $identity->update(['public_proof_enabled' => true]);

    $this->get(route('laravel-crm.identity-proof.show', ['slug' => 'techfusion_automata']))
        ->assertOk()
        ->assertSee('Techfusion Automata')
        ->assertSee('techfusion-alchemy.xyz');

    $jsonResponse = $this->getJson(route('laravel-crm.identity-proof.json', ['slug' => 'techfusion_automata']))
        ->assertOk();

    $manifest = $jsonResponse->json();
    expect($manifest['signature']['algorithm'])->toBe('HMAC-SHA256');
    expect($manifest['payload']['identity']['slug'])->toBe('techfusion_automata');
    expect(json_encode($manifest))->not->toContain((string) $identity->fresh()->signing_secret);
    expect(app(IdentityReputationProofService::class)->verifyManifest($identity->fresh(), $manifest))->toBeTrue();
});
