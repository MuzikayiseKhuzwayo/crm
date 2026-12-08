<?php

use Illuminate\Support\Carbon;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

test('effectiveDailyLimit computes day-0 and day-N progressive ramp bounded by warmup_max_limit and daily_limit', function () {
    $governor = new EmailWarmupGovernor;
    $start = Carbon::parse('2026-12-01 09:30:00');

    $account = EmailAccount::create([
        'name' => 'Warmup Inbox',
        'from_email' => 'warm@example.com',
        'driver' => 'resend',
        'daily_limit' => 100,
        'warmup_enabled' => true,
        'warmup_started_at' => $start,
        'warmup_start_limit' => 7,
        'warmup_daily_increment' => 4,
        'warmup_max_limit' => 30,
    ]);

    // Day 0 (same day): 7 + 0*4 = 7
    expect($governor->effectiveDailyLimit($account, Carbon::parse('2026-12-01 23:00:00')))->toBe(7)
        ->and($governor->warmupDayNumber($account, Carbon::parse('2026-12-01 23:00:00')))->toBe(1);

    // Day 1: 7 + 1*4 = 11
    expect($governor->effectiveDailyLimit($account, Carbon::parse('2026-12-02 08:00:00')))->toBe(11)
        ->and($governor->warmupDayNumber($account, Carbon::parse('2026-12-02 08:00:00')))->toBe(2);

    // Day 4: 7 + 4*4 = 23
    expect($governor->effectiveDailyLimit($account, Carbon::parse('2026-12-05 12:00:00')))->toBe(23);

    // Day 10: 7 + 10*4 = 47 -> clamped by warmup_max_limit (30)
    expect($governor->effectiveDailyLimit($account, Carbon::parse('2026-12-11 12:00:00')))->toBe(30);

    // Bounded by daily_limit when daily_limit < warmup_max_limit
    $account->update(['daily_limit' => 18]);
    expect($governor->effectiveDailyLimit($account, Carbon::parse('2026-12-11 12:00:00')))->toBe(18);

    // When warmup is disabled, returns daily_limit directly
    $account->update(['warmup_enabled' => false, 'daily_limit' => 75]);
    expect($governor->effectiveDailyLimit($account, Carbon::parse('2026-12-01 12:00:00')))->toBe(75)
        ->and($governor->warmupDayNumber($account))->toBe(0);
});

test('canSend rolls over sent_today after midnight and blocks inactive, circuit-broken, or capped accounts', function () {
    $governor = new EmailWarmupGovernor;
    $day1 = Carbon::parse('2026-12-08 18:00:00');
    $day2 = Carbon::parse('2026-12-09 00:05:00');

    $account = EmailAccount::create([
        'name' => 'Rollover Inbox',
        'from_email' => 'roll@example.com',
        'driver' => 'resend',
        'daily_limit' => 50,
        'warmup_enabled' => true,
        'warmup_started_at' => $day1,
        'warmup_start_limit' => 5,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'sent_today' => 5,
        'sent_today_date' => '2026-12-08',
        'is_active' => true,
    ]);

    // At day-0 warmup cap (5/5)
    expect($governor->canSend($account, $day1))->toBeFalse()
        ->and($governor->remainingCapacity($account, $day1))->toBe(0);

    // After midnight, canSend resets sent_today in DB and allows sending under day-1 cap (10)
    expect($governor->canSend($account, $day2))->toBeTrue()
        ->and($account->fresh()->sent_today)->toBe(0)
        ->and($account->fresh()->sent_today_date->toDateString())->toBe('2026-12-09')
        ->and($governor->remainingCapacity($account->fresh(), $day2))->toBe(10);

    // Inactive blocks
    $account->update(['is_active' => false]);
    expect($governor->canSend($account->fresh(), $day2))->toBeFalse();

    // Circuit broken blocks even when active
    $account->update(['is_active' => true, 'circuit_broken' => true]);
    expect($governor->canSend($account->fresh(), $day2))->toBeFalse();
});

test('recordFailure trips circuit breaker after 5 consecutive failures and recordSuccess resets failure streak', function () {
    $governor = new EmailWarmupGovernor;

    $account = EmailAccount::create([
        'name' => 'Flaky Inbox',
        'from_email' => 'flaky@example.com',
        'driver' => 'smtp',
        'daily_limit' => 50,
    ]);

    // 3 transient failures do not trip the circuit breaker
    for ($i = 1; $i <= 3; $i++) {
        $governor->recordFailure($account, "Temporary timeout #{$i}");
        expect($account->circuit_broken)->toBeFalse()
            ->and($account->consecutive_failures)->toBe($i);
    }

    // A successful send resets the consecutive failure counter
    $governor->recordSuccess($account);
    expect($account->consecutive_failures)->toBe(0)
        ->and($account->sent_today)->toBe(1)
        ->and($account->last_error)->toBeNull();

    // 5 consecutive transient failures trip the circuit breaker
    for ($i = 1; $i <= 4; $i++) {
        $governor->recordFailure($account, "Connection reset #{$i}");
        expect($account->circuit_broken)->toBeFalse();
    }

    $governor->recordFailure($account, 'Connection reset #5');
    expect($account->circuit_broken)->toBeTrue()
        ->and($account->consecutive_failures)->toBe(5)
        ->and($account->circuit_broken_reason)->toBe('Connection reset #5')
        ->and($account->circuit_broken_at)->not->toBeNull();

    // Reset clears everything cleanly
    $governor->resetCircuitBreaker($account);
    expect($account->circuit_broken)->toBeFalse()
        ->and($account->consecutive_failures)->toBe(0)
        ->and($account->circuit_broken_reason)->toBeNull()
        ->and($account->circuit_broken_at)->toBeNull();
});

test('recordFailure trips circuit breaker immediately on SMTP auth or block errors', function (string $errorMessage) {
    $governor = new EmailWarmupGovernor;

    $account = EmailAccount::create([
        'name' => 'Auth Fail Inbox',
        'from_email' => 'auth@example.com',
        'driver' => 'smtp',
        'daily_limit' => 50,
    ]);

    $governor->recordFailure($account, $errorMessage);

    expect($account->circuit_broken)->toBeTrue()
        ->and($account->consecutive_failures)->toBe(1)
        ->and($account->circuit_broken_reason)->toBe($errorMessage)
        ->and($account->circuit_broken_at)->not->toBeNull();
})->with([
    'SMTP 535 auth failed' => ['535 5.7.8 Username and Password not accepted'],
    'Resend 401 invalid API key' => ['Resend API error (401): Invalid API key'],
    'SMTP 554 spam block' => ['554 5.7.1 Message rejected as spam by Spamhaus'],
]);

test('nextDelaySeconds returns jittered delay bounded by min and max delay settings', function () {
    $governor = new EmailWarmupGovernor;

    $account = EmailAccount::create([
        'name' => 'Jitter Inbox',
        'from_email' => 'jitter@example.com',
        'driver' => 'resend',
        'min_delay_seconds' => 25,
        'max_delay_seconds' => 45,
    ]);

    for ($i = 0; $i < 20; $i++) {
        $delay = $governor->nextDelaySeconds($account);
        expect($delay)->toBeGreaterThanOrEqual(25)
            ->and($delay)->toBeLessThanOrEqual(45);
    }

    $account->update(['min_delay_seconds' => 60, 'max_delay_seconds' => 60]);
    expect($governor->nextDelaySeconds($account->fresh()))->toBe(60);
});
