<?php

namespace VentureDrake\LaravelCrm\Services\Imap;

use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Zero-dependency pure-PHP IMAP4rev1 client over TLS sockets (RFC 3501).
 * Works on PHP 8.2+ without ext-imap and uses BODY.PEEK[] so unread flags are never mutated.
 */
class SocketImapClient implements ImapClientInterface
{
    /** @var resource|null */
    private $socket = null;

    private int $tagCounter = 0;

    private int $timeoutSeconds;

    public function __construct(int $timeoutSeconds = 20)
    {
        $this->timeoutSeconds = max(5, $timeoutSeconds);
    }

    public function connect(
        string $host,
        int $port,
        string $username,
        string $password,
        string $encryption = 'ssl'
    ): void {
        $this->disconnect();

        $scheme = strtolower(trim($encryption)) === 'none' ? 'tcp' : 'ssl';
        $remote = sprintf('%s://%s:%d', $scheme, $host, $port > 0 ? $port : 993);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $this->timeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (! is_resource($socket)) {
            throw new RuntimeException("IMAP connect failed to {$host}:{$port} ({$errno}): {$errstr}");
        }

        stream_set_timeout($socket, $this->timeoutSeconds);
        $this->socket = $socket;

        // Read server greeting (* OK ...)
        $greeting = $this->readLine();
        if (! str_starts_with($greeting, '* OK') && ! str_starts_with($greeting, '* PREAUTH')) {
            $this->disconnect();
            throw new RuntimeException("Unexpected IMAP greeting: {$greeting}");
        }

        $this->command(sprintf('LOGIN %s %s', $this->quoteString($username), $this->quoteString($password)));
    }

    public function fetchMessages(string $folder, ?CarbonInterface $since = null, int $limit = 200): array
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('IMAP client is not connected.');
        }

        $limit = max(1, $limit);

        try {
            $this->command('EXAMINE '.$this->quoteString($folder));
        } catch (RuntimeException) {
            return [];
        }

        $searchQuery = $since !== null
            ? 'UID SEARCH SINCE '.$since->copy()->utc()->format('d-M-Y')
            : 'UID SEARCH ALL';

        $searchLines = $this->command($searchQuery);
        $uids = [];

        foreach ($searchLines as $line) {
            if (preg_match('/^\*\s+SEARCH\s+(.+)$/i', trim($line), $matches)) {
                foreach (preg_split('/\s+/', trim($matches[1])) ?: [] as $token) {
                    if (ctype_digit($token)) {
                        $uids[] = (int) $token;
                    }
                }
            }
        }

        if ($uids === []) {
            return [];
        }

        // Newest-to-oldest (highest UID first)
        rsort($uids, SORT_NUMERIC);
        $uids = array_slice(array_values(array_unique($uids)), 0, $limit);

        $messages = [];
        foreach ($uids as $uid) {
            $raw = $this->fetchRawByUid($uid);
            if ($raw !== null && $raw !== '') {
                $messages[] = [
                    'uid' => $uid,
                    'raw' => $raw,
                ];
            }
        }

        return $messages;
    }

    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            try {
                $this->command('LOGOUT');
            } catch (\Throwable) {
                // Best-effort logout
            }
            @fclose($this->socket);
        }

        $this->socket = null;
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    /**
     * @return array<int, string>
     */
    private function command(string $command): array
    {
        $tag = sprintf('A%04d', ++$this->tagCounter);
        $this->write("{$tag} {$command}\r\n");

        $lines = [];
        while (true) {
            $line = $this->readLine();
            if (str_starts_with($line, $tag.' ')) {
                if (! preg_match('/^'.preg_quote($tag, '/').'\s+OK\b/i', $line)) {
                    throw new RuntimeException("IMAP command failed [{$command}]: {$line}");
                }

                break;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private function fetchRawByUid(int $uid): ?string
    {
        $tag = sprintf('A%04d', ++$this->tagCounter);
        $this->write("{$tag} UID FETCH {$uid} (BODY.PEEK[])\r\n");

        $raw = null;

        while (true) {
            $line = $this->readLine();
            if (str_starts_with($line, $tag.' ')) {
                if (! preg_match('/^'.preg_quote($tag, '/').'\s+OK\b/i', $line)) {
                    return null;
                }

                break;
            }

            if (preg_match('/\{(\d+)\}\r?\n?$/', $line, $matches)) {
                $bytes = (int) $matches[1];
                $literal = $this->readExact($bytes);
                if ($raw === null || strlen($literal) > strlen($raw)) {
                    $raw = $literal;
                }
            }
        }

        return $raw;
    }

    private function write(string $data): void
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket closed.');
        }

        $written = @fwrite($this->socket, $data);
        if ($written === false) {
            throw new RuntimeException('Failed to write to IMAP socket.');
        }
    }

    private function readLine(): string
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('IMAP socket closed.');
        }

        $line = @fgets($this->socket);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            if (! empty($meta['timed_out'])) {
                throw new RuntimeException('IMAP socket timed out while reading response.');
            }
            throw new RuntimeException('IMAP connection closed unexpectedly.');
        }

        return rtrim($line, "\r\n");
    }

    private function readExact(int $bytes): string
    {
        $buffer = '';
        $remaining = $bytes;

        while ($remaining > 0) {
            $chunk = @fread($this->socket, min(8192, $remaining));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if (! empty($meta['timed_out'])) {
                    throw new RuntimeException('IMAP socket timed out while reading literal.');
                }
                break;
            }
            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $buffer;
    }

    private function quoteString(string $value): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return '"'.$escaped.'"';
    }
}
