<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\SendEmailCampaignRecipient;
use VentureDrake\LaravelCrm\Livewire\EmailAccounts\EmailAccountIndex;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Services\EmailAccountSelectorService;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

beforeEach(function () {
    Cache::flush();
});

test('selector skips circuit-broken accounts and enforces warmup effective daily cap', function () {
    $tripped = EmailAccount::create([
        'name' => 'Tripped Inbox',
        'from_email' => 'tripped@example.com',
        'driver' => 'resend',
        'daily_limit' => 100,
        'is_active' => true,
        'circuit_broken' => true,
        'circuit_broken_reason' => '535 Authentication failed',
        'circuit_broken_at' => now(),
    ]);

    $warming = EmailAccount::create([
        'name' => 'Warming Inbox',
        'from_email' => 'warming@example.com',
        'driver' => 'resend',
        'daily_limit' => 100,
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'warmup_start_limit' => 2,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'is_active' => true,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Warmup Rotation Campaign',
        'subject' => 'Hello',
        'body' => '<p>Body</p>',
        'rotation_enabled' => true,
    ]);

    $selector = new EmailAccountSelectorService;

    // Skips tripped account, picks warming account
    expect($selector->selectForCampaign($campaign)?->id)->toBe($warming->id);

    // After hitting day-0 warmup cap (2), selector returns null even though daily_limit is 100
    $warming->recordSend();
    $warming->recordSend();

    expect($selector->selectForCampaign($campaign))->toBeNull();

    // Resetting tripped account makes it eligible again
    app(EmailWarmupGovernor::class)->resetCircuitBreaker($tripped);
    expect($selector->selectForCampaign($campaign)?->id)->toBe($tripped->id);
});

test('email campaign dispatch respects remaining warmup capacity and applies staggered jittered delays', function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));

    $account = EmailAccount::create([
        'name' => 'Throttled Inbox',
        'from_email' => 'throttled@example.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_throttled_1234'],
        'daily_limit' => 100,
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'warmup_start_limit' => 3,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'min_delay_seconds' => 30,
        'max_delay_seconds' => 60,
        'is_active' => true,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Throttled Launch',
        'subject' => 'Subject',
        'body' => '<p>Body</p>',
        'status' => 'scheduled',
        'scheduled_at' => now()->subMinute(),
        'email_account_id' => $account->id,
    ]);

    for ($i = 1; $i <= 5; $i++) {
        EmailCampaignRecipient::create([
            'email_campaign_id' => $campaign->id,
            'address' => "lead{$i}@prospect.test",
            'tracking_token' => "tok-{$i}",
            'status' => 'pending',
        ]);
    }

    $this->artisan('laravelcrm:email-campaigns-dispatch')->assertExitCode(0);

    // Only 3 jobs dispatched (matching day-0 warmup cap of 3 out of 5 pending recipients)
    Queue::assertPushed(SendEmailCampaignRecipient::class, 3);

    $delays = [];
    Queue::assertPushed(SendEmailCampaignRecipient::class, function (SendEmailCampaignRecipient $job) use (&$delays) {
        expect($job->delay)->not->toBeNull();
        $delays[] = Carbon::instance($job->delay)->timestamp;

        return true;
    });

    // Delays must be strictly increasing and spaced within [30, 60] seconds
    expect($delays)->toHaveCount(3);
    $baseTs = now()->timestamp;
    expect($delays[0] - $baseTs)->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(60);
    expect($delays[1] - $delays[0])->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(60);
    expect($delays[2] - $delays[1])->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(60);

    Carbon::setTestNow();
});

test('email campaign dispatch defers scheduled campaign when mailbox circuit breaker is tripped', function () {
    Queue::fake();

    $account = EmailAccount::create([
        'name' => 'Broken Inbox',
        'from_email' => 'broken@example.com',
        'driver' => 'resend',
        'daily_limit' => 50,
        'is_active' => true,
        'circuit_broken' => true,
        'circuit_broken_reason' => '535 Auth failed',
        'circuit_broken_at' => now(),
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Deferred Campaign',
        'subject' => 'Subject',
        'body' => '<p>Body</p>',
        'status' => 'scheduled',
        'scheduled_at' => now()->subMinute(),
        'email_account_id' => $account->id,
    ]);

    EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'address' => 'lead@prospect.test',
        'tracking_token' => 'tok-broken',
        'status' => 'pending',
    ]);

    $this->artisan('laravelcrm:email-campaigns-dispatch')->assertExitCode(0);

    Queue::assertNothingPushed();
    expect($campaign->fresh()->status)->toBe('scheduled');
});

test('send job records failure and trips circuit breaker on immediate auth error', function () {
    Http::fake([
        'https://api.resend.com/emails' => Http::response(['message' => 'Invalid API key'], 401),
    ]);

    $account = EmailAccount::create([
        'name' => 'Bad Key Inbox',
        'from_email' => 'badkey@example.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_bad_key'],
        'daily_limit' => 50,
        'is_active' => true,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Auth Error Campaign',
        'subject' => 'Subject',
        'body' => '<p>Body</p>',
        'email_account_id' => $account->id,
    ]);

    $recipient = EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'address' => 'target@prospect.test',
        'tracking_token' => 'tok-auth-fail',
        'status' => 'pending',
    ]);

    expect(fn () => (new SendEmailCampaignRecipient($recipient))->handle())
        ->toThrow(RuntimeException::class);

    $account->refresh();
    expect($account->circuit_broken)->toBeTrue()
        ->and($account->consecutive_failures)->toBe(1)
        ->and($account->circuit_broken_reason)->toContain('401');
});

test('email account index configures warmup, displays Day X progress, surfaces circuit breaker banner, and resets it', function () {
    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
    ]);

    Livewire::test(EmailAccountIndex::class)
        ->call('openCreateModal')
        ->set('name', 'Warmup Mailbox')
        ->set('driver', 'resend')
        ->set('from_email', 'warmup@acme.test')
        ->set('api_key', 're_warmup_1234')
        ->set('daily_limit', 100)
        ->set('warmup_enabled', true)
        ->set('warmup_start_limit', 5)
        ->set('warmup_daily_increment', 5)
        ->set('warmup_max_limit', 50)
        ->set('min_delay_seconds', 45)
        ->set('max_delay_seconds', 90)
        ->call('save')
        ->assertHasNoErrors();

    $account = EmailAccount::where('name', 'Warmup Mailbox')->firstOrFail();

    expect($account->warmup_enabled)->toBeTrue()
        ->and($account->warmup_started_at)->not->toBeNull()
        ->and($account->warmup_start_limit)->toBe(5)
        ->and($account->min_delay_seconds)->toBe(45)
        ->and($account->max_delay_seconds)->toBe(90);

    // Trip circuit breaker and verify banner + warmup progress text + reset action
    app(EmailWarmupGovernor::class)->recordFailure($account, '535 Authentication failed');

    Livewire::test(EmailAccountIndex::class)
        ->assertSee('Day 1 · 0/5 cap')
        ->assertSee('Circuit Breaker Tripped (1 mailbox)')
        ->assertSee('535 Authentication failed')
        ->call('resetCircuitBreaker')
        ->assertDontSee('Circuit Breaker Tripped');

    expect($account->fresh()->circuit_broken)->toBeFalse()
        ->and($account->fresh()->consecutive_failures)->toBe(0);
});

test('warmup columns update migration runs idempotently up and down', function () {
    $migration = require dirname(__DIR__, 3).'/database/updates/2026_12_08_150000_add_warmup_columns_to_laravel_crm_email_accounts_table.php';

    // Columns already exist in TestSchema — up() must be idempotent
    $migration->up();

    expect(Schema::hasColumn('crm_email_accounts', 'warmup_enabled'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_accounts', 'circuit_broken'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_accounts', 'circuit_broken_reason'))->toBeTrue();

    // Down and back up cleanly
    $migration->down();
    expect(Schema::hasColumn('crm_email_accounts', 'warmup_enabled'))->toBeFalse()
        ->and(Schema::hasColumn('crm_email_accounts', 'circuit_broken'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('crm_email_accounts', 'warmup_enabled'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_accounts', 'circuit_broken'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_accounts', 'min_delay_seconds'))->toBeTrue();
});
