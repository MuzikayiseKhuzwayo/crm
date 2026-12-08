<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\EmailAccount;

test('email account uses prefixed table name and assigns uuid on create', function () {
    expect((new EmailAccount)->getTable())->toBe('crm_email_accounts');

    $account = EmailAccount::create([
        'name' => 'Primary SMTP',
        'from_email' => 'hello@example.com',
        'from_name' => 'Acme',
        'driver' => 'smtp',
        'credentials' => ['host' => 'smtp.example.com', 'port' => 587, 'password' => 'super-secret-9876'],
    ]);

    expect(Str::isUuid($account->external_id))->toBeTrue();
});

test('credentials are encrypted at rest and hidden from array serialization', function () {
    $account = EmailAccount::create([
        'name' => 'Resend Prod',
        'from_email' => 'sales@example.com',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_live_secret_token_9876'],
    ]);

    $raw = DB::table('crm_email_accounts')->where('id', $account->id)->value('credentials');

    expect($raw)->toBeString()
        ->and($raw)->not->toContain('re_live_secret_token_9876')
        ->and($account->fresh()->credentials)->toBe(['api_key' => 're_live_secret_token_9876'])
        ->and($account->toArray())->not->toHaveKey('credentials');
});

test('masked credentials hide secret keys while preserving non-secret fields', function () {
    $account = EmailAccount::create([
        'name' => 'SMTP Inbox',
        'from_email' => 'alex@example.com',
        'driver' => 'smtp',
        'credentials' => [
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'username' => 'alex@example.com',
            'password' => 'app-pass-4321',
        ],
    ]);

    $masked = $account->maskedCredentials();

    expect($masked['host'])->toBe('smtp.gmail.com')
        ->and($masked['port'])->toBe(587)
        ->and($masked['username'])->toBe('alex@example.com')
        ->and($masked['password'])->toBe('••••4321')
        ->and($masked['password'])->not->toContain('app-pass');
});

test('setting a new default email account clears previous default', function () {
    $first = EmailAccount::create([
        'name' => 'First',
        'from_email' => 'first@example.com',
        'driver' => 'resend',
        'is_default' => true,
    ]);

    $second = EmailAccount::create([
        'name' => 'Second',
        'from_email' => 'second@example.com',
        'driver' => 'resend',
        'is_default' => true,
    ]);

    expect($first->fresh()->is_default)->toBeFalse()
        ->and($second->fresh()->is_default)->toBeTrue();
});

test('daily capacity and recordSend handle increments and date rollover', function () {
    $day1 = Carbon::parse('2026-12-08 10:00:00');
    $day2 = Carbon::parse('2026-12-09 08:00:00');

    $account = EmailAccount::create([
        'name' => 'Capped Inbox',
        'from_email' => 'capped@example.com',
        'driver' => 'resend',
        'daily_limit' => 2,
        'is_active' => true,
    ]);

    expect($account->hasDailyCapacity($day1))->toBeTrue()
        ->and($account->remainingToday($day1))->toBe(2);

    $account->recordSend($day1);
    expect($account->sent_today)->toBe(1)
        ->and($account->remainingToday($day1))->toBe(1)
        ->and($account->hasDailyCapacity($day1))->toBeTrue();

    $account->recordSend($day1);
    expect($account->sent_today)->toBe(2)
        ->and($account->remainingToday($day1))->toBe(0)
        ->and($account->hasDailyCapacity($day1))->toBeFalse();

    // Next day resets effective usage automatically
    expect($account->effectiveSentToday($day2))->toBe(0)
        ->and($account->hasDailyCapacity($day2))->toBeTrue();

    $account->recordSend($day2);
    expect($account->sent_today)->toBe(1)
        ->and($account->sent_today_date->toDateString())->toBe('2026-12-09');
});

test('email account uses soft deletes', function () {
    $account = EmailAccount::create([
        'name' => 'Disposable',
        'from_email' => 'temp@example.com',
        'driver' => 'resend',
    ]);

    $account->delete();

    $this->assertSoftDeleted('crm_email_accounts', ['id' => $account->id]);
    expect(EmailAccount::count())->toBe(0)
        ->and(EmailAccount::withTrashed()->count())->toBe(1);
});

test('package update migrations for email accounts run idempotently up and down', function () {
    $createMigration = require dirname(__DIR__, 3).'/database/updates/2026_12_08_000002_create_laravel_crm_email_accounts_table.php';
    $alterMigration = require dirname(__DIR__, 3).'/database/updates/2026_12_08_000003_add_email_account_to_laravel_crm_email_campaigns_table.php';

    // Already created by TestSchema, so running up() must be idempotent
    $createMigration->up();
    $alterMigration->up();

    expect(Schema::hasTable('crm_email_accounts'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_campaigns', 'email_account_id'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_campaigns', 'rotation_enabled'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_campaign_recipients', 'email_account_id'))->toBeTrue();

    // Down and back up cleanly
    $alterMigration->down();
    $createMigration->down();

    expect(Schema::hasTable('crm_email_accounts'))->toBeFalse();

    $createMigration->up();
    $alterMigration->up();

    expect(Schema::hasTable('crm_email_accounts'))->toBeTrue()
        ->and(Schema::hasColumn('crm_email_campaigns', 'email_account_id'))->toBeTrue();
});
