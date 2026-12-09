<?php

namespace VentureDrake\LaravelCrm\Services\Imap;

use Carbon\CarbonInterface;

interface ImapClientInterface
{
    public function connect(
        string $host,
        int $port,
        string $username,
        string $password,
        string $encryption = 'ssl'
    ): void;

    /**
     * Fetch raw RFC-822 messages from a mailbox folder, newest-to-oldest.
     *
     * @return array<int, array{uid: int, raw: string}>
     */
    public function fetchMessages(string $folder, ?CarbonInterface $since = null, int $limit = 200): array;

    public function disconnect(): void;
}
