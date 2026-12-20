<?php

use Illuminate\Support\Facades\Mail;
use VentureDrake\LaravelCrm\Mail\WelcomeImportedUser;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Team;
use VentureDrake\LaravelCrm\Models\TeamSubscription;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    config()->set('laravel-crm.whop.provision_secret', 'test-whop-provision-secret-123');
});

test('whop provision endpoint fails closed without valid bearer secret', function () {
    $this->postJson('/crm/api/v2/internal/whop/provision', [
        'action' => 'membership.went_valid',
        'data' => [
            'id' => 'mem_unauth_1',
            'plan_id' => 'plan_WTL7ZFV6KtF6C',
            'user' => ['email' => 'buyer@example.com', 'name' => 'Buyer One'],
        ],
    ])->assertStatus(401);

    $this->withToken('wrong-secret')->postJson('/crm/api/v2/internal/whop/provision', [
        'action' => 'membership.went_valid',
        'data' => [
            'id' => 'mem_unauth_2',
            'plan_id' => 'plan_WTL7ZFV6KtF6C',
            'user' => ['email' => 'buyer@example.com'],
        ],
    ])->assertStatus(401);
});

test('provisions isolated workspace, sends confirmation email, and stays idempotent on duplicate webhooks', function () {
    Mail::fake();

    $payload = [
        'source' => 'whop',
        'action' => 'membership.went_valid',
        'data' => [
            'id' => 'mem_test_001',
            'plan_id' => 'plan_WTL7ZFV6KtF6C',
            'user_id' => 'user_whop_001',
            'user' => [
                'email' => 'newbuyer@acme-outbound.io',
                'name' => 'Jordan Blake',
            ],
        ],
    ];

    $first = $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', $payload)
        ->assertOk()
        ->assertJson([
            'status' => 'provisioned',
            'tier' => 'ignition',
            'is_test' => true,
            'confirmation_email_sent' => true,
        ]);

    $teamId = $first->json('team_id');
    $userId = $first->json('user_id');

    expect($teamId)->toBeInt()->toBeGreaterThan(0);
    expect(User::where('email', 'newbuyer@acme-outbound.io')->count())->toBe(1);
    expect(Team::withoutGlobalScopes()->where('id', $teamId)->count())->toBe(1);
    expect(TeamSubscription::withoutGlobalScopes()->where('whop_membership_id', 'mem_test_001')->count())->toBe(1);

    Mail::assertSent(WelcomeImportedUser::class, function (WelcomeImportedUser $mail) {
        return $mail->recipientEmail === 'newbuyer@acme-outbound.io'
            && str_contains($mail->setPasswordUrl, 'password/reset/');
    });

    // Duplicate webhook must not create a second user, team, or subscription
    $second = $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', $payload)
        ->assertOk();

    expect($second->json('team_id'))->toBe($teamId);
    expect($second->json('user_id'))->toBe($userId);
    expect(User::where('email', 'newbuyer@acme-outbound.io')->count())->toBe(1);
    expect(TeamSubscription::withoutGlobalScopes()->where('whop_membership_id', 'mem_test_001')->count())->toBe(1);
});

test('upgrades tier quotas in place and deactivates cleanly on membership.went_invalid', function () {
    Mail::fake();

    // Start on Ignition Monthly
    $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'action' => 'membership.went_valid',
            'data' => [
                'id' => 'mem_upgrade_001',
                'plan_id' => 'plan_aCkqIRlAT9yZA',
                'user' => ['email' => 'founder@growthco.io', 'name' => 'Sam Carter'],
            ],
        ])
        ->assertOk()
        ->assertJson(['tier' => 'ignition', 'is_test' => false]);

    $sub = TeamSubscription::withoutGlobalScopes()->where('whop_membership_id', 'mem_upgrade_001')->first();
    expect($sub->max_seats)->toBe(2);
    expect($sub->max_mailboxes)->toBe(5);
    expect($sub->allowsSmsWhatsapp())->toBeFalse();

    // Upgrade to Velocity
    $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'action' => 'membership.went_valid',
            'data' => [
                'id' => 'mem_upgrade_001',
                'plan_id' => 'plan_gc19aGxaIXqGL',
                'user' => ['email' => 'founder@growthco.io', 'name' => 'Sam Carter'],
            ],
        ])
        ->assertOk()
        ->assertJson(['tier' => 'velocity']);

    $sub->refresh();
    expect($sub->max_seats)->toBe(8);
    expect($sub->max_mailboxes)->toBe(25);
    expect($sub->max_linkedin_seats)->toBe(5);
    expect($sub->allowsSmsWhatsapp())->toBeTrue();

    // Deactivate on cancellation
    $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'action' => 'membership.went_invalid',
            'data' => [
                'id' => 'mem_upgrade_001',
            ],
        ])
        ->assertOk()
        ->assertJson(['status' => 'deactivated']);

    $sub->refresh();
    expect($sub->status)->toBe('inactive');
    expect($sub->isActive())->toBeFalse();
    expect($sub->cancelled_at)->not->toBeNull();
});

test('resend confirmation endpoint sends welcome email for active provisioned buyers', function () {
    Mail::fake();

    $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'action' => 'membership.went_valid',
            'data' => [
                'id' => 'mem_resend_001',
                'plan_id' => 'plan_WTL7ZFV6KtF6C',
                'user' => ['email' => 'resend@acme.io', 'name' => 'Taylor Reed'],
            ],
        ])
        ->assertOk();

    Mail::fake();

    $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/resend', [
            'email' => 'resend@acme.io',
        ])
        ->assertOk()
        ->assertJson(['ok' => true, 'sent' => true]);

    Mail::assertSent(WelcomeImportedUser::class, fn (WelcomeImportedUser $m) => $m->recipientEmail === 'resend@acme.io');
});

test('multi-tenant isolation keeps leads strictly scoped to each provisioned team', function () {
    Mail::fake();
    config()->set('laravel-crm.teams', true);

    $resA = $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'action' => 'membership.went_valid',
            'data' => [
                'id' => 'mem_iso_a',
                'plan_id' => 'plan_WTL7ZFV6KtF6C',
                'user' => ['email' => 'alpha@tenant-a.io', 'name' => 'Alpha Owner'],
            ],
        ])->assertOk();

    $resB = $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'action' => 'membership.went_valid',
            'data' => [
                'id' => 'mem_iso_b',
                'plan_id' => 'plan_WTL7ZFV6KtF6C',
                'user' => ['email' => 'beta@tenant-b.io', 'name' => 'Beta Owner'],
            ],
        ])->assertOk();

    $userA = User::findOrFail($resA->json('user_id'));
    $userB = User::findOrFail($resB->json('user_id'));

    $this->actingAs($userA);
    Lead::create([
        'title' => 'Secret Alpha Enterprise Deal',
        'team_id' => $resA->json('team_id'),
        'user_owner_id' => $userA->id,
    ]);

    $this->actingAs($userB);
    Lead::create([
        'title' => 'Beta Prospect Lead',
        'team_id' => $resB->json('team_id'),
        'user_owner_id' => $userB->id,
    ]);

    // Team B must only see Beta's lead, never Alpha's
    $visibleToB = Lead::pluck('title')->all();
    expect($visibleToB)->toContain('Beta Prospect Lead');
    expect($visibleToB)->not->toContain('Secret Alpha Enterprise Deal');

    // Team A must only see Alpha's lead, never Beta's
    $this->actingAs($userA);
    $visibleToA = Lead::pluck('title')->all();
    expect($visibleToA)->toContain('Secret Alpha Enterprise Deal');
    expect($visibleToA)->not->toContain('Beta Prospect Lead');
});

test('payment.succeeded uses membership.id instead of payment id so later cancellation matches', function () {
    Mail::fake();

    $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'source' => 'whop',
            'action' => 'payment.succeeded',
            'data' => [
                'id' => 'pay_999888777',
                'membership' => ['id' => 'mem_pay_match_001'],
                'plan' => ['id' => 'plan_gc19aGxaIXqGL'],
                'user' => ['id' => 'user_pay_001', 'email' => 'paybuyer@acme.io', 'name' => 'Pay Buyer'],
            ],
        ])
        ->assertOk()
        ->assertJson([
            'status' => 'provisioned',
            'tier' => 'velocity',
        ]);

    $sub = TeamSubscription::withoutGlobalScopes()
        ->where('whop_membership_id', 'mem_pay_match_001')
        ->first();

    expect($sub)->not->toBeNull();
    expect($sub->whop_membership_id)->toBe('mem_pay_match_001');

    // Subsequent cancellation arrives with data.id = mem_pay_match_001
    $this->withToken('test-whop-provision-secret-123')
        ->postJson('/crm/api/v2/internal/whop/provision', [
            'source' => 'whop',
            'action' => 'membership.went_invalid',
            'data' => [
                'id' => 'mem_pay_match_001',
            ],
        ])
        ->assertOk()
        ->assertJson(['status' => 'deactivated']);

    $sub->refresh();
    expect($sub->status)->toBe('inactive');
});
