<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Team;
use VentureDrake\LaravelCrm\Models\TeamSubscription;
use VentureDrake\LaravelCrm\Models\UserInvitation;
use VentureDrake\LaravelCrm\Services\PlanEntitlementService;
use VentureDrake\LaravelCrm\Services\WhopProvisioningService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    config()->set('laravel-crm.teams', true);
    config()->set('laravel-crm.whop.provision_secret', 'test-secret-xyz');
    config()->set('laravel-crm.whop.enterprise_addon_plan_id', 'plan_enterprise_addon_1x');
    config()->set('laravel-crm.whop.seat_addon_plan_id', 'plan_seat_pack_2x');
});

test('Team::allUsers resolves owner and members and SelectOptions::usersOptions does not throw 500', function () {
    $owner = User::create([
        'name' => 'Owner Alice',
        'email' => 'owner-alice@example.com',
        'password' => bcrypt('password'),
    ]);

    $member = User::create([
        'name' => 'Member Bob',
        'email' => 'member-bob@example.com',
        'password' => bcrypt('password'),
    ]);

    $team = Team::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'name' => 'Alchemy Primary',
        'user_id' => $owner->id,
    ]);

    DB::table(config('laravel-crm.db_table_prefix', 'crm_').'team_user')->insert([
        'crm_team_id' => $team->id,
        'user_id' => $member->id,
    ]);

    $owner->forceFill(['current_team_id' => $team->id])->save();
    $owner->setRelation('currentTeam', $team);
    $this->actingAs($owner);

    $allUsers = $team->allUsers();
    expect($allUsers->pluck('id')->all())->toContain($owner->id, $member->id);

    $options = \VentureDrake\LaravelCrm\Http\Helpers\SelectOptions\usersOptions(false);
    $names = array_column($options, 'name');
    expect($names)->toContain('Owner Alice', 'Member Bob');
});

test('internal bootstrap workspace without TeamSubscription is exempt from all plan caps', function () {
    $owner = User::create([
        'name' => 'Internal Admin',
        'email' => 'internal-admin@example.com',
        'password' => bcrypt('password'),
    ]);
    $team = Team::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'name' => 'Techfusion Internal',
        'user_id' => $owner->id,
    ]);
    $owner->forceFill(['current_team_id' => $team->id])->save();

    $entitlements = app(PlanEntitlementService::class);
    expect($entitlements->isExempt($owner, $team->id))->toBeTrue();
    expect($entitlements->seatUsage($owner, $team->id)['allowed'])->toBeTrue();
    expect($entitlements->mailboxUsage($owner, $team->id)['allowed'])->toBeTrue();
    expect($entitlements->linkedinUsage($owner, $team->id)['allowed'])->toBeTrue();
    expect($entitlements->canUseSmsWhatsapp($owner, $team->id)['allowed'])->toBeTrue();
    expect($entitlements->enterpriseUsage($owner)['allowed'])->toBeTrue();
});

test('ignition subscription enforces seats, mailboxes, linkedin identities, sms/whatsapp gate, and enterprise cap', function () {
    $owner = User::create([
        'name' => 'Ignition Founder',
        'email' => 'founder@ignition-co.io',
        'password' => bcrypt('password'),
    ]);
    $team = Team::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'name' => 'Ignition Co',
        'user_id' => $owner->id,
    ]);
    $owner->forceFill(['current_team_id' => $team->id])->save();

    TeamSubscription::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $team->id,
        'user_id' => $owner->id,
        'provider' => 'whop',
        'whop_membership_id' => 'mem_ign_1',
        'tier' => 'ignition',
        'status' => 'active',
        'max_seats' => 2,
        'max_mailboxes' => 5,
        'max_linkedin_seats' => 1,
        'email' => $owner->email,
        'activated_at' => now(),
    ]);

    $entitlements = app(PlanEntitlementService::class);

    // 1. Seats: 1 owner + 1 pending invite = 2/2 -> blocked
    expect($entitlements->seatUsage($owner, $team->id)['used'])->toBe(1);
    expect($entitlements->seatUsage($owner, $team->id)['allowed'])->toBeTrue();

    UserInvitation::create([
        'email' => 'teammate@ignition-co.io',
        'team_id' => $team->id,
        'invited_by' => $owner->id,
        'last_sent_at' => now(),
    ]);
    expect($entitlements->seatUsage($owner, $team->id)['used'])->toBe(2);
    expect($entitlements->seatUsage($owner, $team->id)['allowed'])->toBeFalse();

    // 2. Mailboxes: 5 allowed, 6th blocked
    for ($i = 1; $i <= 5; $i++) {
        EmailAccount::withoutGlobalScopes()->create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $team->id,
            'name' => "Inbox {$i}",
            'from_email' => "inbox{$i}@ignition-co.io",
            'driver' => 'smtp',
        ]);
    }
    expect($entitlements->mailboxUsage($owner, $team->id)['used'])->toBe(5);
    expect($entitlements->mailboxUsage($owner, $team->id)['allowed'])->toBeFalse();

    // 3. LinkedIn: 1 distinct account_key allowed; reusing it is allowed; 2nd distinct key is blocked
    LinkedinCampaign::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $team->id,
        'name' => 'LI Campaign 1',
        'platform' => 'linkedin',
        'account_key' => 'founder-main',
        'status' => 'draft',
    ]);
    expect($entitlements->canUseLinkedinAccountKey('founder-main', $owner, $team->id)['allowed'])->toBeTrue();
    expect($entitlements->canUseLinkedinAccountKey('sdr-second', $owner, $team->id)['allowed'])->toBeFalse();

    // 4. SMS & WhatsApp: blocked on Ignition
    expect($entitlements->canUseSmsWhatsapp($owner, $team->id)['allowed'])->toBeFalse();

    // 5. Enterprises: 1/1 used -> blocked
    expect($entitlements->enterpriseUsage($owner)['used'])->toBe(1);
    expect($entitlements->enterpriseUsage($owner)['limit'])->toBe(1);
    expect($entitlements->enterpriseUsage($owner)['allowed'])->toBeFalse();
});

test('whop one-time enterprise add-on and monthly +2 seat add-on apply idempotently and inherit quotas', function () {
    Mail::fake();
    $whop = app(WhopProvisioningService::class);
    $entitlements = app(PlanEntitlementService::class);

    // Provision base Ignition plan
    $prov = $whop->handleEvent([
        'action' => 'membership.went_valid',
        'data' => [
            'id' => 'mem_base_01',
            'plan_id' => 'plan_aCkqIRlAT9yZA',
            'user_id' => 'wuser_01',
            'user' => ['email' => 'ceo@agency.io', 'name' => 'Agency CEO'],
        ],
    ]);
    $user = User::findOrFail($prov['user_id']);
    expect($entitlements->enterpriseUsage($user)['allowed'])->toBeFalse();
    expect($entitlements->seatUsage($user)['limit'])->toBe(2);

    // Buy one-time Additional Enterprise Slot (and replay duplicate webhook -> idempotent)
    $entEvent = [
        'action' => 'payment.succeeded',
        'data' => [
            'id' => 'pay_ent_99',
            'plan_id' => 'plan_enterprise_addon_1x',
            'user_id' => 'wuser_01',
            'user' => ['email' => 'ceo@agency.io'],
        ],
    ];
    expect($whop->handleEvent($entEvent)['status'])->toBe('addon_applied');
    expect($whop->handleEvent($entEvent)['status'])->toBe('already_applied');
    expect($entitlements->enterpriseUsage($user)['limit'])->toBe(2);
    expect($entitlements->enterpriseUsage($user)['allowed'])->toBeTrue();

    // Create 2nd enterprise and inherit owner's active plan quotas
    $secondTeam = Team::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'name' => 'Client B Enterprise',
        'user_id' => $user->id,
    ]);
    $inherited = $entitlements->inheritOwnerSubscription($user, $secondTeam->id);
    expect($inherited)->not->toBeNull();
    expect($inherited->tier)->toBe('ignition');
    expect($inherited->max_seats)->toBe(2);
    expect($entitlements->enterpriseUsage($user)['allowed'])->toBeFalse();

    // Buy monthly +2 Seats pack -> propagates to BOTH enterprises!
    $seatEvent = [
        'action' => 'membership.went_valid',
        'data' => [
            'id' => 'mem_seats_01',
            'plan_id' => 'plan_seat_pack_2x',
            'user_id' => 'wuser_01',
            'user' => ['email' => 'ceo@agency.io'],
        ],
    ];
    expect($whop->handleEvent($seatEvent)['status'])->toBe('addon_applied');
    expect($entitlements->seatUsage($user, $prov['team_id'])['limit'])->toBe(4);
    expect($entitlements->seatUsage($user, $secondTeam->id)['limit'])->toBe(4);

    // Cancel monthly +2 Seats pack -> reverts cleanly to 2 seats without deactivating main plan!
    $cancelSeatEvent = [
        'action' => 'membership.went_invalid',
        'data' => [
            'id' => 'mem_seats_01',
            'plan_id' => 'plan_seat_pack_2x',
            'user_id' => 'wuser_01',
            'user' => ['email' => 'ceo@agency.io'],
        ],
    ];
    expect($whop->handleEvent($cancelSeatEvent)['status'])->toBe('addon_revoked');
    expect($entitlements->isActive($user, $prov['team_id']))->toBeTrue();
    expect($entitlements->seatUsage($user, $prov['team_id'])['limit'])->toBe(2);
    expect($entitlements->seatUsage($user, $secondTeam->id)['limit'])->toBe(2);
});

test('alchemy logo and favicon assets exist and layouts reference alchemy-logo.png', function () {
    $root = dirname(__DIR__, 2);
    expect(is_file($root.'/resources/assets/img/alchemy-logo.png'))->toBeTrue();
    expect(is_file($root.'/resources/assets/favicon.ico'))->toBeTrue();
    expect(file_get_contents($root.'/resources/views/layouts/app.blade.php'))->toContain('alchemy-logo.png');
    expect(file_get_contents($root.'/resources/views/layouts/auth.blade.php'))->toContain('alchemy-logo.png');
    expect(file_get_contents($root.'/resources/views/layouts/portal.blade.php'))->toContain('alchemy-logo.png');
    expect(file_get_contents($root.'/resources/views/layouts/partials/favicon.blade.php'))->toContain('alchemy-logo.png');
});
