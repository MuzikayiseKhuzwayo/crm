<?php

use Livewire\Livewire;
use VentureDrake\LaravelCrm\Contracts\DnsResolverInterface;
use VentureDrake\LaravelCrm\Livewire\EmailAccounts\EmailDomainHealthPanel;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;

class PanelFakeDnsResolver implements DnsResolverInterface
{
    public function __construct(
        public array $txt = [],
        public array $mx = [],
        public array $a = [],
    ) {}

    public function getTxtRecords(string $hostname): array
    {
        return $this->txt[strtolower($hostname)] ?? [];
    }

    public function getMxRecords(string $hostname): array
    {
        return $this->mx[strtolower($hostname)] ?? [];
    }

    public function getARecords(string $hostname): array
    {
        return $this->a[strtolower($hostname)] ?? [];
    }
}

class TestEmailDomainHealthPanel extends EmailDomainHealthPanel
{
    public function render()
    {
        return '<div></div>';
    }
}

test('authorized user can run health checks, add a domain, edit DKIM selector, toggle fixes, and remove a domain', function () {
    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
        'delete crm email-campaigns',
    ]);

    $resolver = new PanelFakeDnsResolver(
        txt: [
            'connected.test' => ['v=spf1 ~all'],
            'custom._domainkey.connected.test' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1234567890'],
            '_dmarc.connected.test' => ['v=DMARC1; p=reject;'],
            'manual.test' => ['v=spf1 +all'],
        ],
        mx: [
            'connected.test' => [['host' => 'mx.connected.test', 'priority' => 10]],
        ],
        a: [
            'mx.connected.test' => ['203.0.113.77'],
        ],
    );

    app()->instance(DnsResolverInterface::class, $resolver);

    EmailAccount::create([
        'name' => 'Connected Inbox',
        'from_email' => 'team@connected.test',
        'driver' => 'smtp',
        'is_active' => true,
    ]);

    $component = Livewire::test(TestEmailDomainHealthPanel::class)
        ->call('runAllChecks');

    $connected = EmailDomainHealth::where('domain', 'connected.test')->first();
    expect($connected)->not->toBeNull()
        ->and($connected->score)->toBe(75)
        ->and($connected->dkim_status)->toBe(EmailDomainHealth::CHECK_MISSING);

    // Edit DKIM selector to 'custom' and re-check -> score jumps to 100
    $component->call('openSelectorEditor', $connected->id)
        ->assertSet('editingSelectorId', $connected->id)
        ->set('editingSelectorValue', 'custom')
        ->call('saveDkimSelector', $connected->id)
        ->assertSet('editingSelectorId', null);

    expect($connected->fresh()->score)->toBe(100)
        ->and($connected->fresh()->dkim_selector)->toBe('custom')
        ->and($connected->fresh()->status)->toBe(EmailDomainHealth::STATUS_HEALTHY);

    // Manually add another domain
    $component->set('newDomain', 'manual.test')
        ->call('addDomain')
        ->assertHasNoErrors()
        ->assertSet('newDomain', '');

    $manual = EmailDomainHealth::where('domain', 'manual.test')->first();
    expect($manual)->not->toBeNull()
        ->and($manual->spf_status)->toBe(EmailDomainHealth::CHECK_FAIL);

    // Toggle expanded fix instructions & re-check single domain
    $component->call('toggleExpanded', $manual->id)
        ->call('checkDomain', $manual->id);

    // Remove manual domain
    $component->call('removeDomain', $manual->id);
    expect(EmailDomainHealth::where('domain', 'manual.test')->exists())->toBeFalse();
});

test('unauthorized user cannot trigger health checks or mutate domain health records', function () {
    $this->actingAsUserWithPermissions(['view crm email-campaigns']);

    $health = EmailDomainHealth::create([
        'domain' => 'protected.test',
        'score' => 50,
        'status' => EmailDomainHealth::STATUS_WARNING,
    ]);

    Livewire::test(TestEmailDomainHealthPanel::class)
        ->call('runAllChecks')
        ->assertForbidden();

    Livewire::test(TestEmailDomainHealthPanel::class)
        ->set('newDomain', 'new.test')
        ->call('addDomain')
        ->assertForbidden();

    Livewire::test(TestEmailDomainHealthPanel::class)
        ->call('checkDomain', $health->id)
        ->assertForbidden();

    Livewire::test(TestEmailDomainHealthPanel::class)
        ->set('editingSelectorValue', 'google')
        ->call('saveDkimSelector', $health->id)
        ->assertForbidden();

    Livewire::test(TestEmailDomainHealthPanel::class)
        ->call('removeDomain', $health->id)
        ->assertForbidden();
});
