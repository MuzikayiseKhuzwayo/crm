<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\EmailAccount;

test('email warmup tick does nothing when peer warmup config is disabled', function () {
    config()->set('laravel-crm.email_peer_warmup_enabled', false);
    Http::fake();

    EmailAccount::create([
        'name' => 'Box A',
        'from_email' => 'a@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_a'],
        'daily_limit' => 50,
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'is_active' => true,
    ]);

    EmailAccount::create([
        'name' => 'Box B',
        'from_email' => 'b@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_b'],
        'daily_limit' => 50,
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'is_active' => true,
    ]);

    $this->artisan('laravelcrm:email-warmup-tick')
        ->expectsOutputToContain('Peer email warmup is disabled')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

test('email warmup tick skips when fewer than 2 eligible warmup-enabled mailboxes exist', function () {
    config()->set('laravel-crm.email_peer_warmup_enabled', true);
    Http::fake();

    EmailAccount::create([
        'name' => 'Only One',
        'from_email' => 'solo@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_solo'],
        'daily_limit' => 50,
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'is_active' => true,
    ]);

    // Warmup disabled — not eligible
    EmailAccount::create([
        'name' => 'No Warmup',
        'from_email' => 'nowarmup@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_no'],
        'daily_limit' => 50,
        'warmup_enabled' => false,
        'is_active' => true,
    ]);

    $this->artisan('laravelcrm:email-warmup-tick')
        ->expectsOutputToContain('at least 2 active warmup-enabled mailboxes')
        ->assertExitCode(0);

    Http::assertNothingSent();
});

test('email warmup tick pairs active warmup mailboxes, sets X-CRM-Warmup header, and respects governor caps', function () {
    config()->set('laravel-crm.email_peer_warmup_enabled', true);

    Http::fake([
        'https://api.resend.com/emails' => Http::response(['id' => 'msg_warmup_1'], 200),
    ]);

    $boxA = EmailAccount::create([
        'name' => 'Box A',
        'from_email' => 'a@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_a'],
        'daily_limit' => 50,
        'sent_today' => 0,
        'sent_today_date' => now()->toDateString(),
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'warmup_start_limit' => 5,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'is_active' => true,
    ]);

    $boxB = EmailAccount::create([
        'name' => 'Box B',
        'from_email' => 'b@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_b'],
        'daily_limit' => 50,
        'sent_today' => 1,
        'sent_today_date' => now()->toDateString(),
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'warmup_start_limit' => 5,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'is_active' => true,
    ]);

    // Capped mailbox: sent_today (5) == warmup_start_limit (5) => must NOT be paired or sent
    $boxCapped = EmailAccount::create([
        'name' => 'Box Capped',
        'from_email' => 'capped@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_capped'],
        'daily_limit' => 50,
        'sent_today' => 5,
        'sent_today_date' => now()->toDateString(),
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'warmup_start_limit' => 5,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'is_active' => true,
    ]);

    $this->artisan('laravelcrm:email-warmup-tick')
        ->expectsOutputToContain('Peer warmup tick complete: 2 sent, 0 failed.')
        ->assertExitCode(0);

    Http::assertSentCount(2);

    Http::assertSent(function (Request $request) {
        $data = $request->data();

        return $request->url() === 'https://api.resend.com/emails'
            && ($data['from'] ?? null) === 'a@acme.test'
            && ($data['to'] ?? null) === ['b@acme.test']
            && ($data['headers']['X-CRM-Warmup'] ?? null) === '1';
    });

    Http::assertSent(function (Request $request) {
        $data = $request->data();

        return $request->url() === 'https://api.resend.com/emails'
            && ($data['from'] ?? null) === 'b@acme.test'
            && ($data['to'] ?? null) === ['a@acme.test']
            && ($data['headers']['X-CRM-Warmup'] ?? null) === '1';
    });

    expect($boxA->fresh()->sent_today)->toBe(1);
    expect($boxB->fresh()->sent_today)->toBe(2);
    expect($boxCapped->fresh()->sent_today)->toBe(5);
});

test('email warmup tick records governor failure and trips circuit breaker on immediate auth error', function () {
    config()->set('laravel-crm.email_peer_warmup_enabled', true);

    Http::fake([
        'https://api.resend.com/emails' => Http::sequence()
            ->push(['message' => '401 Unauthorized invalid api key'], 401)
            ->push(['id' => 'msg_ok'], 200),
    ]);

    $boxA = EmailAccount::create([
        'name' => 'Bad Key Box',
        'from_email' => 'bad@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_bad'],
        'daily_limit' => 50,
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'is_active' => true,
    ]);

    $boxB = EmailAccount::create([
        'name' => 'Good Box',
        'from_email' => 'good@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_good'],
        'daily_limit' => 50,
        'warmup_enabled' => true,
        'warmup_started_at' => now(),
        'is_active' => true,
    ]);

    $this->artisan('laravelcrm:email-warmup-tick')
        ->expectsOutputToContain('Peer warmup tick complete: 1 sent, 1 failed.')
        ->assertExitCode(0);

    expect($boxA->fresh()->circuit_broken)->toBeTrue();
    expect($boxB->fresh()->circuit_broken)->toBeFalse();
    expect($boxB->fresh()->sent_today)->toBe(1);
});
