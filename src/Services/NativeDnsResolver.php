<?php

namespace VentureDrake\LaravelCrm\Services;

use VentureDrake\LaravelCrm\Contracts\DnsResolverInterface;

class NativeDnsResolver implements DnsResolverInterface
{
    public function getTxtRecords(string $hostname): array
    {
        $records = $this->query($hostname, DNS_TXT);

        $results = [];
        foreach ($records as $record) {
            if (isset($record['entries']) && is_array($record['entries'])) {
                $value = implode('', $record['entries']);
            } else {
                $value = (string) ($record['txt'] ?? '');
            }

            if ($value !== '') {
                $results[] = $value;
            }
        }

        return $results;
    }

    public function getMxRecords(string $hostname): array
    {
        $records = $this->query($hostname, DNS_MX);

        $results = [];
        foreach ($records as $record) {
            $target = isset($record['target']) ? (string) $record['target'] : '';
            $host = $target === '.' ? '.' : rtrim($target, '.');

            if ($host !== '') {
                $results[] = [
                    'host' => strtolower($host),
                    'priority' => (int) ($record['pri'] ?? 0),
                ];
            }
        }

        usort($results, fn (array $a, array $b) => $a['priority'] <=> $b['priority']);

        return $results;
    }

    public function getARecords(string $hostname): array
    {
        $records = $this->query($hostname, DNS_A);

        $ips = [];
        foreach ($records as $record) {
            $ip = (string) ($record['ip'] ?? '');
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Safely execute dns_get_record without leaking PHP warnings on NXDOMAIN or transient DNS errors.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function query(string $hostname, int $type): array
    {
        $hostname = trim($hostname);
        if ($hostname === '') {
            return [];
        }

        set_error_handler(static fn () => true);

        try {
            $result = dns_get_record($hostname, $type);

            return is_array($result) ? $result : [];
        } catch (\Throwable) {
            return [];
        } finally {
            restore_error_handler();
        }
    }
}
