<?php

namespace VentureDrake\LaravelCrm\Contracts;

interface DnsResolverInterface
{
    /**
     * Return TXT record strings for the given hostname.
     *
     * @return list<string>
     */
    public function getTxtRecords(string $hostname): array;

    /**
     * Return MX records for the given hostname, sorted by priority ascending.
     *
     * @return list<array{host: string, priority: int}>
     */
    public function getMxRecords(string $hostname): array;

    /**
     * Return IPv4 A records for the given hostname.
     *
     * @return list<string>
     */
    public function getARecords(string $hostname): array;
}
