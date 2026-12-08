<?php

namespace VentureDrake\LaravelCrm\Services;

use InvalidArgumentException;
use VentureDrake\LaravelCrm\Contracts\DnsResolverInterface;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;

class EmailDomainHealthService
{
    public const COMMON_DKIM_SELECTORS = [
        'default',
        'google',
        'selector1',
        'k1',
        'resend',
    ];

    /** @var array<string, string> */
    public const DNSBL_ZONES = [
        'zen.spamhaus.org' => 'Spamhaus ZEN',
        'b.barracudacentral.org' => 'Barracuda',
        'bl.spamcop.net' => 'SpamCop',
    ];

    public function __construct(
        protected DnsResolverInterface $dns,
    ) {}

    public function checkDomain(string $domain, ?string $dkimSelector = null, ?int $teamId = null): EmailDomainHealth
    {
        $normalizedDomain = self::normalizeDomain($domain);
        $normalizedSelector = self::normalizeSelector($dkimSelector);

        $existing = $this->findExisting($normalizedDomain, $teamId);

        if ($normalizedSelector === null && $existing && $existing->dkim_selector) {
            $normalizedSelector = self::normalizeSelector($existing->dkim_selector);
        }

        $spf = $this->evaluateSpf($normalizedDomain);
        $dkim = $this->evaluateDkim($normalizedDomain, $normalizedSelector);
        $dmarc = $this->evaluateDmarc($normalizedDomain);
        $mx = $this->evaluateMx($normalizedDomain);
        $blacklist = $this->evaluateBlacklists($normalizedDomain, $mx['records']);

        $score = $spf['score'] + $dkim['score'] + $dmarc['score'] + $mx['score'] + $blacklist['score'];
        $status = $this->determineOverallStatus($score, $blacklist['status']);

        $recommendations = array_values(array_filter([
            $spf['fix'] ?? null,
            $dkim['fix'] ?? null,
            $dmarc['fix'] ?? null,
            $mx['fix'] ?? null,
            $blacklist['fix'] ?? null,
        ]));

        $details = [
            'spf' => $spf,
            'dkim' => $dkim,
            'dmarc' => $dmarc,
            'mx' => $mx,
            'blacklist' => $blacklist,
            'recommendations' => $recommendations,
        ];

        $effectiveSelector = $normalizedSelector ?? ($dkim['selector'] ?? null);

        $attributes = [
            'domain' => $normalizedDomain,
            'team_id' => $teamId,
            'dkim_selector' => $effectiveSelector,
            'score' => $score,
            'status' => $status,
            'spf_status' => $spf['status'],
            'dkim_status' => $dkim['status'],
            'dmarc_status' => $dmarc['status'],
            'mx_status' => $mx['status'],
            'blacklist_status' => $blacklist['status'],
            'details' => $details,
            'checked_at' => now(),
        ];

        if ($existing) {
            $existing->fill($attributes);
            $existing->save();

            return $existing->refresh();
        }

        return EmailDomainHealth::create($attributes);
    }

    /**
     * Scan unique domains from all active connected EmailAccount records.
     */
    public function checkAllConnectedDomains(?int $teamId = null): int
    {
        $query = EmailAccount::withoutGlobalScopes()
            ->where('is_active', true);

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $accounts = $query->get(['team_id', 'from_email']);

        $targets = [];
        foreach ($accounts as $account) {
            $domain = self::extractDomainFromEmail((string) $account->from_email);
            if ($domain === null) {
                continue;
            }

            $key = ($account->team_id ?? 'null').'|'.$domain;
            $targets[$key] = [
                'domain' => $domain,
                'team_id' => $account->team_id !== null ? (int) $account->team_id : null,
            ];
        }

        $checked = 0;
        foreach ($targets as $target) {
            $this->checkDomain($target['domain'], null, $target['team_id']);
            $checked++;
        }

        return $checked;
    }

    public static function extractDomainFromEmail(string $email): ?string
    {
        $email = trim($email);
        if (! str_contains($email, '@')) {
            return null;
        }

        $parts = explode('@', $email);
        $candidate = strtolower(trim((string) end($parts)));

        return self::isValidDomain($candidate) ? $candidate : null;
    }

    public static function normalizeDomain(string $input): string
    {
        $value = strtolower(trim($input));

        if (str_contains($value, '@')) {
            $parts = explode('@', $value);
            $value = (string) end($parts);
        }

        if (str_contains($value, '://')) {
            $parsed = parse_url($value, PHP_URL_HOST);
            $value = is_string($parsed) ? $parsed : '';
        }

        $value = trim($value, " \t\n\r\0\x0B./");

        if (! self::isValidDomain($value)) {
            throw new InvalidArgumentException("Invalid domain: [{$input}]");
        }

        return $value;
    }

    public static function normalizeSelector(?string $selector): ?string
    {
        if ($selector === null) {
            return null;
        }

        $cleaned = strtolower(trim($selector));
        $cleaned = preg_replace('/\._domainkey.*$/i', '', $cleaned) ?? '';
        $cleaned = trim($cleaned, '.');

        return $cleaned !== '' ? $cleaned : null;
    }

    protected static function isValidDomain(string $domain): bool
    {
        return $domain !== ''
            && str_contains($domain, '.')
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    protected function findExisting(string $domain, ?int $teamId): ?EmailDomainHealth
    {
        return EmailDomainHealth::withoutGlobalScopes()
            ->where('domain', $domain)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateSpf(string $domain): array
    {
        $txtRecords = $this->dns->getTxtRecords($domain);
        $spfRecords = array_values(array_filter(
            $txtRecords,
            fn (string $record) => (bool) preg_match('/^\s*v=spf1(\s|$)/i', $record)
        ));

        if ($spfRecords === []) {
            return [
                'status' => EmailDomainHealth::CHECK_MISSING,
                'score' => 0,
                'max_score' => 25,
                'record' => null,
                'records' => [],
                'message' => 'No SPF record found.',
                'fix' => [
                    'check' => 'spf',
                    'title' => 'Add an SPF TXT record',
                    'record_type' => 'TXT',
                    'host' => $domain,
                    'value' => 'v=spf1 include:_spf.yourprovider.com ~all',
                    'summary' => 'Publish an SPF record authorizing your sending mail servers and ending with ~all or -all.',
                ],
            ];
        }

        if (count($spfRecords) > 1) {
            return [
                'status' => EmailDomainHealth::CHECK_FAIL,
                'score' => 5,
                'max_score' => 25,
                'record' => $spfRecords[0],
                'records' => $spfRecords,
                'message' => 'Multiple SPF records found (RFC 7208 PermError). Only one v=spf1 record is allowed.',
                'fix' => [
                    'check' => 'spf',
                    'title' => 'Merge duplicate SPF records into one',
                    'record_type' => 'TXT',
                    'host' => $domain,
                    'value' => $spfRecords[0],
                    'summary' => 'Combine all include/ip4 mechanisms from your multiple v=spf1 TXT records into a single TXT record.',
                ],
            ];
        }

        $record = trim($spfRecords[0]);

        if (preg_match('/(^|\s)\+all(\s|$)/i', $record)) {
            return [
                'status' => EmailDomainHealth::CHECK_FAIL,
                'score' => 5,
                'max_score' => 25,
                'record' => $record,
                'records' => $spfRecords,
                'message' => 'SPF record uses +all, which allows any server on the internet to spoof this domain.',
                'fix' => [
                    'check' => 'spf',
                    'title' => 'Tighten permissive SPF (+all) record',
                    'record_type' => 'TXT',
                    'host' => $domain,
                    'value' => preg_replace('/\+all/i', '~all', $record),
                    'summary' => 'Replace +all with ~all (softfail) or -all (hardfail) so unauthorized senders are rejected.',
                ],
            ];
        }

        if (preg_match('/(^|\s)\?all(\s|$)/i', $record)) {
            return [
                'status' => EmailDomainHealth::CHECK_WARNING,
                'score' => 15,
                'max_score' => 25,
                'record' => $record,
                'records' => $spfRecords,
                'message' => 'SPF record uses neutral ?all policy, offering minimal spoofing protection.',
                'fix' => [
                    'check' => 'spf',
                    'title' => 'Strengthen neutral SPF (?all) record',
                    'record_type' => 'TXT',
                    'host' => $domain,
                    'value' => preg_replace('/\?all/i', '~all', $record),
                    'summary' => 'Replace ?all with ~all or -all to enforce sender authorization.',
                ],
            ];
        }

        if (! preg_match('/(^|\s)([-~]all|redirect=\S+)(\s|$)/i', $record)) {
            return [
                'status' => EmailDomainHealth::CHECK_WARNING,
                'score' => 15,
                'max_score' => 25,
                'record' => $record,
                'records' => $spfRecords,
                'message' => 'SPF record is missing a terminating ~all or -all mechanism.',
                'fix' => [
                    'check' => 'spf',
                    'title' => 'Add terminating mechanism to SPF record',
                    'record_type' => 'TXT',
                    'host' => $domain,
                    'value' => $record.' ~all',
                    'summary' => 'Append ~all or -all to the end of your SPF record.',
                ],
            ];
        }

        return [
            'status' => EmailDomainHealth::CHECK_PASS,
            'score' => 25,
            'max_score' => 25,
            'record' => $record,
            'records' => $spfRecords,
            'message' => 'Valid SPF record found.',
            'fix' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateDkim(string $domain, ?string $customSelector): array
    {
        $selectorsToCheck = $customSelector !== null
            ? [$customSelector]
            : self::COMMON_DKIM_SELECTORS;

        $checkedSelectors = [];

        foreach ($selectorsToCheck as $selector) {
            $checkedSelectors[] = $selector;
            $host = "{$selector}._domainkey.{$domain}";
            $records = $this->dns->getTxtRecords($host);

            foreach ($records as $record) {
                if (! preg_match('/\bv=DKIM1\b|\bp=/i', $record)) {
                    continue;
                }

                // A record with an empty p= tag represents an explicitly revoked DKIM key (RFC 6376 §3.6.1).
                if (preg_match('/(?:^|;\s*)p=\s*(?:;|$)/i', $record)) {
                    return [
                        'status' => EmailDomainHealth::CHECK_FAIL,
                        'score' => 0,
                        'max_score' => 25,
                        'selector' => $selector,
                        'checked_selectors' => $checkedSelectors,
                        'record' => trim($record),
                        'message' => "DKIM key at selector '{$selector}' is revoked (empty p= tag).",
                        'fix' => [
                            'check' => 'dkim',
                            'title' => "Publish an active DKIM public key for '{$selector}'",
                            'record_type' => 'TXT',
                            'host' => $host,
                            'value' => 'v=DKIM1; k=rsa; p=<YOUR_PUBLIC_KEY>',
                            'summary' => 'Generate a new DKIM key pair in your email provider and replace the revoked TXT record.',
                        ],
                    ];
                }

                if (preg_match('/(?:^|;\s*)p=[A-Za-z0-9+\/=]{16,}/i', $record)) {
                    return [
                        'status' => EmailDomainHealth::CHECK_PASS,
                        'score' => 25,
                        'max_score' => 25,
                        'selector' => $selector,
                        'checked_selectors' => $checkedSelectors,
                        'record' => trim($record),
                        'message' => "Valid DKIM public key found at selector '{$selector}'.",
                        'fix' => null,
                    ];
                }
            }
        }

        $targetSelector = $customSelector ?? 'default';

        return [
            'status' => EmailDomainHealth::CHECK_MISSING,
            'score' => 0,
            'max_score' => 25,
            'selector' => $customSelector,
            'checked_selectors' => $checkedSelectors,
            'record' => null,
            'message' => $customSelector !== null
                ? "No DKIM TXT record found for selector '{$customSelector}'."
                : 'No DKIM TXT record found for common selectors ('.implode(', ', $checkedSelectors).').',
            'fix' => [
                'check' => 'dkim',
                'title' => 'Configure a DKIM TXT record',
                'record_type' => 'TXT',
                'host' => "{$targetSelector}._domainkey.{$domain}",
                'value' => 'v=DKIM1; k=rsa; p=<YOUR_PUBLIC_KEY>',
                'summary' => 'Enable DKIM signing in your email provider and publish the generated public key record, or set your custom DKIM selector above.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateDmarc(string $domain): array
    {
        $host = "_dmarc.{$domain}";
        $txtRecords = $this->dns->getTxtRecords($host);
        $dmarcRecords = array_values(array_filter(
            $txtRecords,
            fn (string $record) => (bool) preg_match('/^\s*v=DMARC1\b/i', $record)
        ));

        if ($dmarcRecords === []) {
            return [
                'status' => EmailDomainHealth::CHECK_MISSING,
                'score' => 0,
                'max_score' => 25,
                'policy' => null,
                'record' => null,
                'message' => 'No DMARC record found at _dmarc.'.$domain.'.',
                'fix' => [
                    'check' => 'dmarc',
                    'title' => 'Add a DMARC TXT record',
                    'record_type' => 'TXT',
                    'host' => $host,
                    'value' => "v=DMARC1; p=quarantine; rua=mailto:dmarc@{$domain}; adkim=r; aspf=r;",
                    'summary' => 'Publish a DMARC record to protect your domain from spoofing and receive authentication reports.',
                ],
            ];
        }

        $record = trim($dmarcRecords[0]);
        $policy = null;
        if (preg_match('/(?:^|;\s*)p=([a-z]+)/i', $record, $matches)) {
            $policy = strtolower($matches[1]);
        }

        if (in_array($policy, ['reject', 'quarantine'], true)) {
            return [
                'status' => EmailDomainHealth::CHECK_PASS,
                'score' => 25,
                'max_score' => 25,
                'policy' => $policy,
                'record' => $record,
                'message' => "Enforcing DMARC policy (p={$policy}) detected.",
                'fix' => null,
            ];
        }

        if ($policy === 'none') {
            return [
                'status' => EmailDomainHealth::CHECK_WARNING,
                'score' => 15,
                'max_score' => 25,
                'policy' => 'none',
                'record' => $record,
                'message' => 'DMARC is in monitor-only mode (p=none). Upgrade to p=quarantine or p=reject for enforcement.',
                'fix' => [
                    'check' => 'dmarc',
                    'title' => 'Upgrade DMARC policy from p=none to enforcement',
                    'record_type' => 'TXT',
                    'host' => $host,
                    'value' => preg_replace('/p=none/i', 'p=quarantine', $record),
                    'summary' => 'Once SPF and DKIM pass consistently, change p=none to p=quarantine or p=reject.',
                ],
            ];
        }

        return [
            'status' => EmailDomainHealth::CHECK_FAIL,
            'score' => 5,
            'max_score' => 25,
            'policy' => $policy,
            'record' => $record,
            'message' => 'DMARC record is missing a valid p= policy tag (none, quarantine, or reject).',
            'fix' => [
                'check' => 'dmarc',
                'title' => 'Fix invalid DMARC record syntax',
                'record_type' => 'TXT',
                'host' => $host,
                'value' => "v=DMARC1; p=quarantine; rua=mailto:dmarc@{$domain}; adkim=r; aspf=r;",
                'summary' => 'Ensure your _dmarc TXT record includes a valid p=quarantine or p=reject tag.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function evaluateMx(string $domain): array
    {
        $records = $this->dns->getMxRecords($domain);

        if ($records === []) {
            return [
                'status' => EmailDomainHealth::CHECK_MISSING,
                'score' => 0,
                'max_score' => 10,
                'records' => [],
                'message' => 'No MX records found. Bounce notifications and replies may fail.',
                'fix' => [
                    'check' => 'mx',
                    'title' => 'Add MX records for receiving mail & bounces',
                    'record_type' => 'MX',
                    'host' => $domain,
                    'value' => '10 mail.'.$domain,
                    'summary' => 'Configure MX records pointing to your mail provider so replies and bounce messages can be delivered.',
                ],
            ];
        }

        $nonNull = array_values(array_filter(
            $records,
            fn (array $mx) => ($mx['host'] ?? '') !== '' && ($mx['host'] ?? '') !== '.'
        ));

        if ($nonNull === []) {
            return [
                'status' => EmailDomainHealth::CHECK_WARNING,
                'score' => 0,
                'max_score' => 10,
                'records' => $records,
                'message' => 'Null MX record (.) detected — domain explicitly declines inbound mail.',
                'fix' => [
                    'check' => 'mx',
                    'title' => 'Replace Null MX if expecting replies',
                    'record_type' => 'MX',
                    'host' => $domain,
                    'value' => '10 mail.'.$domain,
                    'summary' => 'If recipients reply to emails from this domain, configure active MX records instead of a null MX.',
                ],
            ];
        }

        return [
            'status' => EmailDomainHealth::CHECK_PASS,
            'score' => 10,
            'max_score' => 10,
            'records' => $nonNull,
            'message' => count($nonNull).' valid MX record(s) found.',
            'fix' => null,
        ];
    }

    /**
     * @param  list<array{host: string, priority: int}>  $mxRecords
     * @return array<string, mixed>
     */
    protected function evaluateBlacklists(string $domain, array $mxRecords): array
    {
        $ips = $this->dns->getARecords($domain);

        $mxHostsChecked = 0;
        foreach ($mxRecords as $mx) {
            if ($mxHostsChecked >= 3) {
                break;
            }
            $host = $mx['host'] ?? '';
            if ($host === '' || $host === '.') {
                continue;
            }

            $ips = array_merge($ips, $this->dns->getARecords($host));
            $mxHostsChecked++;
        }

        $ips = array_values(array_unique(array_filter(
            $ips,
            fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        )));

        if ($ips === []) {
            return [
                'status' => EmailDomainHealth::CHECK_WARNING,
                'score' => 10,
                'max_score' => 15,
                'checked_ips' => [],
                'listings' => [],
                'message' => 'No IPv4 A/MX addresses resolved to check against DNSBL blacklists.',
                'fix' => null,
            ];
        }

        $listings = [];
        foreach ($ips as $ip) {
            $reversed = implode('.', array_reverse(explode('.', $ip)));

            foreach (self::DNSBL_ZONES as $zone => $label) {
                $responses = $this->dns->getARecords("{$reversed}.{$zone}");

                // Ignore DNSBL informational/rate-limit codes (e.g. Spamhaus 127.255.255.254).
                $listingCodes = array_values(array_filter(
                    $responses,
                    fn (string $resp) => str_starts_with($resp, '127.0.0.')
                ));

                if ($listingCodes !== []) {
                    $listings[] = [
                        'ip' => $ip,
                        'zone' => $zone,
                        'blacklist' => $label,
                        'codes' => $listingCodes,
                    ];
                }
            }
        }

        if ($listings !== []) {
            $names = implode(', ', array_unique(array_column($listings, 'blacklist')));

            return [
                'status' => EmailDomainHealth::CHECK_FAIL,
                'score' => 0,
                'max_score' => 15,
                'checked_ips' => $ips,
                'listings' => $listings,
                'message' => "Sending IP listed on {$names}.",
                'fix' => [
                    'check' => 'blacklist',
                    'title' => 'Request delisting from DNSBL blacklists',
                    'record_type' => 'ACTION',
                    'host' => implode(', ', array_unique(array_column($listings, 'ip'))),
                    'value' => "Listed on: {$names}",
                    'summary' => 'Audit compromised accounts/sending volume, resolve abuse causes, and submit a delisting request to each listed DNSBL.',
                ],
            ];
        }

        return [
            'status' => EmailDomainHealth::CHECK_PASS,
            'score' => 15,
            'max_score' => 15,
            'checked_ips' => $ips,
            'listings' => [],
            'message' => 'Clean across Spamhaus ZEN, Barracuda, and SpamCop.',
            'fix' => null,
        ];
    }

    protected function determineOverallStatus(int $score, string $blacklistStatus): string
    {
        if ($blacklistStatus === EmailDomainHealth::CHECK_FAIL) {
            return EmailDomainHealth::STATUS_CRITICAL;
        }

        if ($score >= 80) {
            return EmailDomainHealth::STATUS_HEALTHY;
        }

        if ($score >= 50) {
            return EmailDomainHealth::STATUS_WARNING;
        }

        return EmailDomainHealth::STATUS_CRITICAL;
    }
}
