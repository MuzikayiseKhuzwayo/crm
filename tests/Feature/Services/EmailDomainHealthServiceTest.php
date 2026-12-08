<?php

use VentureDrake\LaravelCrm\Contracts\DnsResolverInterface;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Services\EmailDomainHealthService;

class FakeDnsResolver implements DnsResolverInterface
{
    /** @param array<string, list<string>> $txt
     * @param  array<string, list<array{host: string, priority: int}>>  $mx
     * @param  array<string, list<string>>  $a
     */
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

test('healthy domain scores 100 and ignores DNSBL rate-limit response codes', function () {
    $resolver = new FakeDnsResolver(
        txt: [
            'acme.test' => ['v=spf1 include:_spf.resend.com ~all'],
            'resend._domainkey.acme.test' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1234567890'],
            '_dmarc.acme.test' => ['v=DMARC1; p=reject; rua=mailto:dmarc@acme.test'],
        ],
        mx: [
            'acme.test' => [['host' => 'mx1.acme.test', 'priority' => 10]],
        ],
        a: [
            'acme.test' => ['203.0.113.10'],
            'mx1.acme.test' => ['203.0.113.20'],
            // Spamhaus open-resolver query-limit error code must NOT be flagged as a blacklist listing.
            '10.113.0.203.zen.spamhaus.org' => ['127.255.255.254'],
        ],
    );

    $service = new EmailDomainHealthService($resolver);
    $health = $service->checkDomain('  ACME.TEST  ');

    expect($health->domain)->toBe('acme.test')
        ->and($health->external_id)->not->toBeEmpty()
        ->and($health->dkim_selector)->toBe('resend')
        ->and($health->score)->toBe(100)
        ->and($health->status)->toBe(EmailDomainHealth::STATUS_HEALTHY)
        ->and($health->spf_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($health->dkim_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($health->dmarc_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($health->mx_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($health->blacklist_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($health->checked_at)->not->toBeNull()
        ->and($health->recommendations())->toBe([]);
});

test('partial domain with monitor-only DMARC and missing DKIM scores 65 warning with fix recommendations', function () {
    $resolver = new FakeDnsResolver(
        txt: [
            'partial.test' => ['v=spf1 include:_spf.google.com -all'],
            '_dmarc.partial.test' => ['v=DMARC1; p=none; rua=mailto:dmarc@partial.test'],
        ],
        mx: [
            'partial.test' => [['host' => 'mail.partial.test', 'priority' => 10]],
        ],
        a: [
            'mail.partial.test' => ['198.51.100.5'],
        ],
    );

    $service = new EmailDomainHealthService($resolver);
    $health = $service->checkDomain('partial.test');

    // SPF 25 + DKIM 0 + DMARC 15 (p=none) + MX 10 + DNSBL 15 = 65
    expect($health->score)->toBe(65)
        ->and($health->status)->toBe(EmailDomainHealth::STATUS_WARNING)
        ->and($health->spf_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($health->dkim_status)->toBe(EmailDomainHealth::CHECK_MISSING)
        ->and($health->dmarc_status)->toBe(EmailDomainHealth::CHECK_WARNING)
        ->and($health->mx_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($health->blacklist_status)->toBe(EmailDomainHealth::CHECK_PASS);

    $checks = array_column($health->recommendations(), 'check');
    expect($checks)->toContain('dkim')->toContain('dmarc');
});

test('missing DMARC deducts 25 points and provides copy-paste _dmarc fix', function () {
    $resolver = new FakeDnsResolver(
        txt: [
            'nodmarc.test' => ['v=spf1 include:_spf.google.com ~all'],
            'google._domainkey.nodmarc.test' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1234567890'],
        ],
        mx: [
            'nodmarc.test' => [['host' => 'aspmx.l.google.com', 'priority' => 1]],
        ],
        a: [
            'aspmx.l.google.com' => ['198.51.100.9'],
        ],
    );

    $service = new EmailDomainHealthService($resolver);
    $health = $service->checkDomain('nodmarc.test');

    expect($health->score)->toBe(75)
        ->and($health->status)->toBe(EmailDomainHealth::STATUS_WARNING)
        ->and($health->dmarc_status)->toBe(EmailDomainHealth::CHECK_MISSING)
        ->and($health->details['dmarc']['fix']['host'])->toBe('_dmarc.nodmarc.test')
        ->and($health->details['dmarc']['fix']['value'])->toContain('v=DMARC1; p=quarantine;');
});

test('permissive +all SPF fails with 5 points and recommends ~all', function () {
    $resolver = new FakeDnsResolver(
        txt: [
            'permissive.test' => ['v=spf1 include:_spf.example.com +all'],
            'default._domainkey.permissive.test' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1234567890'],
            '_dmarc.permissive.test' => ['v=DMARC1; p=quarantine;'],
        ],
        mx: [
            'permissive.test' => [['host' => 'mail.permissive.test', 'priority' => 10]],
        ],
        a: [
            'mail.permissive.test' => ['198.51.100.12'],
        ],
    );

    $service = new EmailDomainHealthService($resolver);
    $health = $service->checkDomain('permissive.test');

    // SPF 5 + DKIM 25 + DMARC 25 + MX 10 + DNSBL 15 = 80, but SPF is fail
    expect($health->spf_status)->toBe(EmailDomainHealth::CHECK_FAIL)
        ->and($health->details['spf']['score'])->toBe(5)
        ->and($health->details['spf']['fix']['value'])->toContain('~all')
        ->and($health->details['spf']['fix']['value'])->not->toContain('+all');
});

test('blacklisted domain is marked critical with 0 blacklist points and listing metadata', function () {
    $resolver = new FakeDnsResolver(
        txt: [
            'listed.test' => ['v=spf1 include:_spf.example.com -all'],
            'selector1._domainkey.listed.test' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1234567890'],
            '_dmarc.listed.test' => ['v=DMARC1; p=reject;'],
        ],
        mx: [
            'listed.test' => [['host' => 'mx.listed.test', 'priority' => 10]],
        ],
        a: [
            'mx.listed.test' => ['192.0.2.44'],
            '44.2.0.192.zen.spamhaus.org' => ['127.0.0.2'],
            '44.2.0.192.bl.spamcop.net' => ['127.0.0.2'],
        ],
    );

    $service = new EmailDomainHealthService($resolver);
    $health = $service->checkDomain('listed.test');

    expect($health->score)->toBe(85)
        ->and($health->blacklist_status)->toBe(EmailDomainHealth::CHECK_FAIL)
        ->and($health->status)->toBe(EmailDomainHealth::STATUS_CRITICAL)
        ->and($health->details['blacklist']['listings'])->toHaveCount(2)
        ->and($health->details['blacklist']['fix']['value'])->toContain('Spamhaus ZEN')
        ->and($health->details['blacklist']['fix']['value'])->toContain('SpamCop');
});

test('custom DKIM selector is respected and revoked empty p= key fails', function () {
    $resolver = new FakeDnsResolver(
        txt: [
            'customdkim.test' => ['v=spf1 -all'],
            's2026._domainkey.customdkim.test' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1234567890'],
            'revoked._domainkey.customdkim.test' => ['v=DKIM1; k=rsa; p='],
            '_dmarc.customdkim.test' => ['v=DMARC1; p=reject;'],
        ],
        mx: [
            'customdkim.test' => [['host' => 'mx.customdkim.test', 'priority' => 10]],
        ],
        a: [
            'mx.customdkim.test' => ['198.51.100.30'],
        ],
    );

    $service = new EmailDomainHealthService($resolver);

    $healthy = $service->checkDomain('customdkim.test', 's2026');
    expect($healthy->dkim_status)->toBe(EmailDomainHealth::CHECK_PASS)
        ->and($healthy->dkim_selector)->toBe('s2026')
        ->and($healthy->score)->toBe(100);

    $revoked = $service->checkDomain('customdkim.test', 'revoked');
    expect($revoked->dkim_status)->toBe(EmailDomainHealth::CHECK_FAIL)
        ->and($revoked->score)->toBe(75);
});

test('checkAllConnectedDomains deduplicates active EmailAccount domains and skips inactive accounts', function () {
    EmailAccount::create([
        'name' => 'Sales 1',
        'from_email' => 'alice@alpha.test',
        'driver' => 'smtp',
        'is_active' => true,
    ]);
    EmailAccount::create([
        'name' => 'Sales 2',
        'from_email' => 'bob@alpha.test',
        'driver' => 'smtp',
        'is_active' => true,
    ]);
    EmailAccount::create([
        'name' => 'Marketing',
        'from_email' => 'news@beta.test',
        'driver' => 'resend',
        'is_active' => true,
    ]);
    EmailAccount::create([
        'name' => 'Paused Account',
        'from_email' => 'old@paused.test',
        'driver' => 'smtp',
        'is_active' => false,
    ]);

    $resolver = new FakeDnsResolver(
        txt: [
            'alpha.test' => ['v=spf1 ~all'],
            'beta.test' => ['v=spf1 -all'],
        ],
    );

    $service = new EmailDomainHealthService($resolver);
    $count = $service->checkAllConnectedDomains();

    expect($count)->toBe(2)
        ->and(EmailDomainHealth::where('domain', 'alpha.test')->exists())->toBeTrue()
        ->and(EmailDomainHealth::where('domain', 'beta.test')->exists())->toBeTrue()
        ->and(EmailDomainHealth::where('domain', 'paused.test')->exists())->toBeFalse();
});

test('artisan command laravelcrm:email-health-check checks connected domains or a single --domain', function () {
    $resolver = new FakeDnsResolver(
        txt: [
            'cmd.test' => ['v=spf1 include:_spf.resend.com -all'],
            'custom._domainkey.cmd.test' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC1234567890'],
            '_dmarc.cmd.test' => ['v=DMARC1; p=reject;'],
        ],
        mx: [
            'cmd.test' => [['host' => 'mx.cmd.test', 'priority' => 10]],
        ],
        a: [
            'mx.cmd.test' => ['203.0.113.50'],
        ],
    );

    app()->instance(DnsResolverInterface::class, $resolver);

    EmailAccount::create([
        'name' => 'Cmd Inbox',
        'from_email' => 'ops@cmd.test',
        'driver' => 'smtp',
        'is_active' => true,
    ]);

    $this->artisan('laravelcrm:email-health-check')
        ->expectsOutputToContain('Checked 1 connected email sending domain(s).')
        ->assertSuccessful();

    $this->artisan('laravelcrm:email-health-check', [
        '--domain' => 'cmd.test',
        '--dkim-selector' => 'custom',
    ])
        ->expectsOutputToContain('Domain cmd.test: score 100/100 (HEALTHY)')
        ->assertSuccessful();

    $this->artisan('laravelcrm:email-health-check', [
        '--domain' => 'not-a-valid-domain',
    ])->assertFailed();
});
