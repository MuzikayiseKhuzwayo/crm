<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\EmailAccounts\EmailAccountIndex;
use VentureDrake\LaravelCrm\Livewire\EmailCampaigns\EmailCampaignCreate;
use VentureDrake\LaravelCrm\Livewire\EmailCampaigns\EmailCampaignEdit;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;

class TestEmailAccountIndex extends EmailAccountIndex
{
    public function render()
    {
        return '<div></div>';
    }
}

class TestEmailCampaignCreateWithAccount extends EmailCampaignCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

class TestEmailCampaignEditWithAccount extends EmailCampaignEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

test('authorized user can create, edit without clobbering masked secrets, verify, send test, and delete an email account', function () {
    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
        'delete crm email-campaigns',
    ]);

    // Create via Livewire
    Livewire::test(TestEmailAccountIndex::class)
        ->call('openCreateModal')
        ->set('name', 'Resend Primary')
        ->set('driver', 'resend')
        ->set('from_email', 'hello@acme.test')
        ->set('from_name', 'Acme Team')
        ->set('reply_to', 'replies@acme.test')
        ->set('api_key', 're_live_secret_9999')
        ->set('daily_limit', 120)
        ->set('is_active', true)
        ->set('is_default', true)
        ->call('save')
        ->assertHasNoErrors();

    $account = EmailAccount::where('name', 'Resend Primary')->first();

    expect($account)->not->toBeNull()
        ->and($account->daily_limit)->toBe(120)
        ->and($account->is_default)->toBeTrue()
        ->and($account->credentials['api_key'])->toBe('re_live_secret_9999');

    // Open edit modal: plaintext api_key must stay empty while maskedSecrets shows preview
    $component = Livewire::test(TestEmailAccountIndex::class)
        ->call('openEditModal', $account->id)
        ->assertSet('api_key', '')
        ->assertSet('maskedSecrets.api_key', '••••9999')
        ->set('name', 'Resend Updated')
        ->set('daily_limit', 200)
        ->call('save')
        ->assertHasNoErrors();

    $account->refresh();
    expect($account->name)->toBe('Resend Updated')
        ->and($account->daily_limit)->toBe(200)
        ->and($account->credentials['api_key'])->toBe('re_live_secret_9999');

    // Verify connection & send test email
    Http::fake([
        'https://api.resend.com/domains' => Http::response(['data' => []], 200),
        'https://api.resend.com/emails' => Http::response(['id' => 're_test_id'], 200),
    ]);

    $component->call('verifyConnection', $account->id);
    expect($account->fresh()->last_verified_at)->not->toBeNull();

    $component->call('openTestModal', $account->id)
        ->set('testRecipientEmail', 'qa@acme.test')
        ->call('sendTestEmail')
        ->assertSet('showTestModal', false);

    // Toggle active
    $component->call('toggleActive', $account->id);
    expect($account->fresh()->is_active)->toBeFalse();

    // Delete
    $component->call('delete', $account->id);
    expect(EmailAccount::count())->toBe(0);
});

test('unauthorized user cannot create or delete email accounts', function () {
    $this->actingAsUserWithPermissions(['view crm email-campaigns']);

    Livewire::test(TestEmailAccountIndex::class)
        ->set('name', 'Blocked')
        ->set('driver', 'resend')
        ->set('from_email', 'blocked@acme.test')
        ->set('api_key', 're_blocked_1234')
        ->call('save')
        ->assertForbidden();

    expect(EmailAccount::count())->toBe(0);
});

test('email campaign create and edit persist pinned sending account and inbox rotation toggle', function () {
    Queue::fake();

    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
    ]);

    $account = EmailAccount::create([
        'name' => 'Sales Inbox',
        'from_email' => 'sales@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_sales_1234'],
    ]);

    Livewire::test(TestEmailCampaignCreateWithAccount::class)
        ->set('name', 'Pinned Launch')
        ->set('subject', 'Launch Subject')
        ->set('body', '<p>Hello</p>')
        ->set('email_account_id', $account->id)
        ->set('rotation_enabled', false)
        ->call('save')
        ->assertHasNoErrors();

    $created = EmailCampaign::where('name', 'Pinned Launch')->first();
    expect($created)->not->toBeNull()
        ->and($created->email_account_id)->toBe($account->id)
        ->and($created->rotation_enabled)->toBeFalse();

    $draft = EmailCampaign::create([
        'name' => 'Draft Campaign',
        'subject' => 'Draft Subject',
        'body' => '<p>Draft</p>',
        'status' => 'draft',
        'email_account_id' => $account->id,
        'rotation_enabled' => false,
    ]);

    Livewire::test(TestEmailCampaignEditWithAccount::class, ['campaign' => $draft])
        ->set('rotation_enabled', true)
        ->call('save')
        ->assertHasNoErrors();

    $draft->refresh();
    expect($draft->rotation_enabled)->toBeTrue()
        ->and($draft->email_account_id)->toBeNull();
});

test('email accounts route renders livewire view for authorized user and forbids unauthorized user', function () {
    EmailAccount::create([
        'name' => 'Rendered SMTP',
        'from_email' => 'render@acme.test',
        'driver' => 'smtp',
        'credentials' => ['host' => 'smtp.acme.test', 'port' => 587, 'password' => 'secret-1234'],
    ]);

    $this->actingAsUserWithPermissions(['view crm email-campaigns']);

    Livewire::test(EmailAccountIndex::class)
        ->assertOk()
        ->assertSee('Rendered SMTP')
        ->assertSee('render@acme.test')
        ->assertDontSee('secret-1234');

    $this->get(route('laravel-crm.email-accounts.index'))
        ->assertOk();

    $this->actingAsUserWithPermissions([]);

    $this->get(route('laravel-crm.email-accounts.index'))
        ->assertForbidden();
});
