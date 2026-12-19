<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Imap\ImapClientInterface;
use VentureDrake\LaravelCrm\Services\Imap\SocketImapClient;

class EmailHistoryBackfillService
{
    public const FREE_WEBMAIL_DOMAINS = [
        'gmail.com',
        'googlemail.com',
        'outlook.com',
        'hotmail.com',
        'hotmail.co.uk',
        'live.com',
        'msn.com',
        'yahoo.com',
        'yahoo.co.uk',
        'ymail.com',
        'icloud.com',
        'me.com',
        'mac.com',
        'aol.com',
        'proton.me',
        'protonmail.com',
        'zoho.com',
        'gmx.com',
        'gmx.net',
        'mail.com',
        'yandex.com',
        'fastmail.com',
        'hey.com',
    ];

    private OutreachActivityService $activityService;

    private ?Closure $imapClientFactory;

    private ?DiscoveryIngestService $discoveryIngestService;

    public function __construct(
        ?OutreachActivityService $activityService = null,
        ?Closure $imapClientFactory = null,
        ?DiscoveryIngestService $discoveryIngestService = null
    ) {
        $this->activityService = $activityService ?? app(OutreachActivityService::class);
        $this->imapClientFactory = $imapClientFactory;
        $this->discoveryIngestService = $discoveryIngestService;
    }

    /**
     * Backfill historical Sent & Received emails from connected EmailAccount mailboxes
     * (or configured fallback IMAP mailbox) into OutreachActivity / Activity timelines.
     *
     * @param  array{
     *     account?: string|int|null,
     *     since?: string|Carbon|null,
     *     folders?: array<int, string>|string|null,
     *     limit?: int,
     *     dry_run?: bool,
     *     team_id?: int|null,
     *     discover_unmatched?: bool
     * }  $options
     * @return array{
     *     accounts_processed: int,
     *     fetched: int,
     *     created: int,
     *     upgraded: int,
     *     deduplicated: int,
     *     unmatched: int,
     *     discovered: int,
     *     skipped: int,
     *     errors: array<int, string>
     * }
     */
    public function backfill(array $options = []): array
    {
        $summary = [
            'accounts_processed' => 0,
            'fetched' => 0,
            'created' => 0,
            'upgraded' => 0,
            'deduplicated' => 0,
            'unmatched' => 0,
            'discovered' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        $since = $this->parseSince($options['since'] ?? '90d');
        $folders = $this->normalizeFolders($options['folders'] ?? ['INBOX', 'Sent']);
        $limit = max(1, (int) ($options['limit'] ?? 200));
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $discoverUnmatched = (bool) ($options['discover_unmatched'] ?? false);
        $accountFilter = $options['account'] ?? null;
        $teamId = isset($options['team_id']) ? (int) $options['team_id'] : null;

        $mailboxes = $this->resolveMailboxes($accountFilter, $teamId);

        foreach ($mailboxes as $mailbox) {
            $summary['accounts_processed']++;
            $client = $this->makeImapClient($mailbox);

            try {
                $client->connect(
                    $mailbox['host'],
                    $mailbox['port'],
                    $mailbox['username'],
                    $mailbox['password'],
                    $mailbox['encryption']
                );

                foreach ($folders as $folder) {
                    $rawMessages = $client->fetchMessages($folder, $since, $limit);

                    foreach ($rawMessages as $item) {
                        $summary['fetched']++;
                        $raw = (string) ($item['raw'] ?? '');
                        if (trim($raw) === '') {
                            $summary['skipped']++;

                            continue;
                        }

                        $parsed = $this->parseRawMessage($raw);
                        $parsed['folder'] = $folder;
                        $parsed['uid'] = isset($item['uid']) ? (int) $item['uid'] : null;

                        if ($since !== null && $parsed['occurred_at'] !== null && $parsed['occurred_at']->lt($since)) {
                            $summary['skipped']++;

                            continue;
                        }

                        $outcome = $this->ingestParsedMessage($parsed, $mailbox, $dryRun, $discoverUnmatched);
                        if (isset($summary[$outcome])) {
                            $summary[$outcome]++;
                        }
                    }
                }
            } catch (Throwable $e) {
                $message = sprintf('[%s] %s', $mailbox['label'], $e->getMessage());
                $summary['errors'][] = $message;
                Log::warning('Email history backfill failed for mailbox', [
                    'mailbox' => $mailbox['label'],
                    'error' => $e->getMessage(),
                ]);
            } finally {
                try {
                    $client->disconnect();
                } catch (Throwable) {
                    // Best-effort cleanup
                }
            }
        }

        return $summary;
    }

    /**
     * Parse a raw RFC-822 / MIME email into structured headers and cleaned plain-text body.
     *
     * @return array{
     *     message_id: ?string,
     *     in_reply_to: ?string,
     *     references: ?string,
     *     subject: string,
     *     from_email: ?string,
     *     from_name: ?string,
     *     to: array<int, string>,
     *     cc: array<int, string>,
     *     occurred_at: ?Carbon,
     *     body: string
     * }
     */
    public function parseRawMessage(string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        $parts = explode("\n\n", $normalized, 2);
        $headerBlock = $parts[0] ?? '';
        $bodyBlock = $parts[1] ?? '';

        $headers = $this->parseHeaders($headerBlock);

        $fromParsed = $this->parseAddressList($headers['from'] ?? '');
        $toParsed = $this->parseAddressList($headers['to'] ?? '');
        $ccParsed = $this->parseAddressList($headers['cc'] ?? '');

        $subject = $this->decodeMimeHeader($headers['subject'] ?? '');
        $messageId = $this->normalizeHeaderValue($headers['message-id'] ?? null);
        $inReplyTo = $this->normalizeHeaderValue($headers['in-reply-to'] ?? null);
        $references = $this->normalizeHeaderValue($headers['references'] ?? null);
        $isWarmupHeader = trim((string) ($headers['x-crm-warmup'] ?? '')) !== '';
        $hasListUnsubscribe = trim((string) ($headers['list-unsubscribe'] ?? '')) !== '';
        $autoSubmitted = strtolower(trim((string) ($headers['auto-submitted'] ?? '')));
        $precedence = strtolower(trim((string) ($headers['precedence'] ?? '')));
        $isAutomatedHeader = ($autoSubmitted !== '' && $autoSubmitted !== 'no')
            || in_array($precedence, ['bulk', 'list', 'junk', 'auto_reply'], true);

        $addressNames = [];
        foreach (array_merge($fromParsed, $toParsed, $ccParsed) as $addrItem) {
            if (! empty($addrItem['email']) && ! empty($addrItem['name'])) {
                $addressNames[strtolower((string) $addrItem['email'])] = (string) $addrItem['name'];
            }
        }

        $occurredAt = $this->parseRfc5322Date($headers['date'] ?? null);

        $rawText = $this->extractPlainTextBody(
            $bodyBlock,
            $headers['content-type'] ?? 'text/plain',
            $headers['content-transfer-encoding'] ?? ''
        );

        $cleanBody = $this->stripQuotedReplies($rawText);

        return [
            'message_id' => $messageId,
            'in_reply_to' => $inReplyTo,
            'references' => $references,
            'is_warmup' => $isWarmupHeader,
            'has_list_unsubscribe' => $hasListUnsubscribe,
            'is_automated' => $isAutomatedHeader,
            'subject' => trim($subject),
            'from_email' => $fromParsed[0]['email'] ?? null,
            'from_name' => $fromParsed[0]['name'] ?? null,
            'address_names' => $addressNames,
            'to' => array_values(array_unique(array_filter(array_column($toParsed, 'email')))),
            'cc' => array_values(array_unique(array_filter(array_column($ccParsed, 'email')))),
            'occurred_at' => $occurredAt,
            'body' => $cleanBody,
        ];
    }

    /**
     * Strip quoted reply chains ("On ... wrote:", "> ..." blocks, Outlook dividers)
     * while preserving the author's new message body.
     */
    public function stripQuotedReplies(string $text): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $normalized);
        $kept = [];

        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);

            // Gmail / Apple Mail quote header: "On Tue, Dec 1, 2026 at 10:00 AM ... wrote:"
            if (preg_match('/^On\s+.+wrote:\s*$/i', $trimmed)) {
                break;
            }

            // Two-line wrapped "On ..., ... \n ... wrote:" header
            if (preg_match('/^On\s+.+/i', $trimmed) && isset($lines[$i + 1]) && preg_match('/wrote:\s*$/i', trim($lines[$i + 1]))) {
                break;
            }

            // Outlook / Exchange original message separator
            if (preg_match('/^-{2,}\s*(Original Message|Forwarded message)\s*-{2,}$/i', $trimmed)) {
                break;
            }

            // Outlook header block: "From: ..." followed closely by "Sent:" or "Date:"
            if (preg_match('/^From:\s+.+/i', $trimmed)) {
                $next = trim((string) ($lines[$i + 1] ?? ''));
                $next2 = trim((string) ($lines[$i + 2] ?? ''));
                if (preg_match('/^(Sent|Date|To):\s+/i', $next) || preg_match('/^(Sent|Date|To):\s+/i', $next2)) {
                    break;
                }
            }

            // Leading quoted lines ("> ...")
            if (str_starts_with(ltrim($line), '>')) {
                continue;
            }

            $kept[] = rtrim($line);
        }

        $result = trim(implode("\n", $kept));
        $result = preg_replace("/\n{3,}/", "\n\n", $result) ?? $result;

        return trim($result);
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $mailbox
     */
    protected function ingestParsedMessage(array $parsed, array $mailbox, bool $dryRun, bool $discoverUnmatched = false): string
    {
        if (! empty($parsed['is_warmup']) || $this->isKnownWarmupMessage($parsed)) {
            return 'skipped';
        }

        $ownEmail = strtolower(trim((string) ($mailbox['email'] ?? $mailbox['username'] ?? '')));
        $ownDomain = $this->extractDomain($ownEmail);

        $fromEmail = $parsed['from_email'] ? strtolower($parsed['from_email']) : null;
        $isOutbound = $this->isOutboundMessage($fromEmail, $ownEmail, (string) ($parsed['folder'] ?? ''));

        $counterparties = $isOutbound
            ? array_merge($parsed['to'], $parsed['cc'])
            : array_merge($fromEmail ? [$fromEmail] : [], $parsed['to'], $parsed['cc']);

        $counterparties = array_values(array_unique(array_filter(
            array_map('strtolower', $counterparties),
            static fn (string $addr) => $addr !== '' && $addr !== $ownEmail
        )));

        if ($counterparties === []) {
            return 'unmatched';
        }

        $teamId = $mailbox['team_id'] ?? null;
        $match = $this->matchCounterparties($teamId, $counterparties, $ownDomain);

        if (! $match['lead'] && ! $match['person']) {
            if (! $discoverUnmatched) {
                return 'unmatched';
            }

            return $this->discoverUnmatchedCounterparties($parsed, $mailbox, $counterparties, $isOutbound, $fromEmail, $dryRun);
        }

        $activityType = $isOutbound
            ? OutreachActivity::TYPE_MESSAGE_SENT
            : OutreachActivity::TYPE_MESSAGE_RECEIVED;
        $actor = $isOutbound ? OutreachActivity::ACTOR_USER : OutreachActivity::ACTOR_LEAD;
        $direction = $isOutbound ? OutreachActivity::DIRECTION_OUTBOUND : OutreachActivity::DIRECTION_INBOUND;

        $body = $parsed['body'] !== '' ? $parsed['body'] : ($parsed['subject'] !== '' ? $parsed['subject'] : '(No body)');

        $metadata = array_filter([
            'message_id' => $parsed['message_id'],
            'in_reply_to' => $parsed['in_reply_to'],
            'references' => $parsed['references'],
            'subject' => $parsed['subject'] !== '' ? $parsed['subject'] : null,
            'from' => $fromEmail,
            'to' => $parsed['to'] !== [] ? $parsed['to'] : null,
            'cc' => $parsed['cc'] !== [] ? $parsed['cc'] : null,
            'folder' => $parsed['folder'] ?? null,
            'uid' => $parsed['uid'] ?? null,
            'match_strategy' => $match['strategy'],
            'matched_email' => $match['matched_email'],
            'timestamp_precision' => 'exact',
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);

        if ($dryRun) {
            return 'created';
        }

        $res = $this->activityService->record([
            'team_id' => $teamId ?? $match['lead']?->team_id ?? $match['person']?->team_id,
            'lead' => $match['lead'],
            'person' => $match['person'],
            'platform' => OutreachActivity::PLATFORM_EMAIL,
            'account_key' => $mailbox['account_key'],
            'activity_type' => $activityType,
            'actor' => $actor,
            'direction' => $direction,
            'body' => $body,
            'sender_name' => $isOutbound ? ($mailbox['from_name'] ?? null) : ($parsed['from_name'] ?: $match['person']?->name),
            'sender_handle' => $isOutbound ? $ownEmail : $fromEmail,
            'source' => OutreachActivity::SOURCE_IMAP_BACKFILL,
            'metadata' => $metadata,
            'occurred_at' => $parsed['occurred_at'] ?? now()->utc(),
        ]);

        return $res['status'];
    }

    /**
     * Route unmatched, non-automated email counterparties into DiscoveryIngestService.
     *
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $mailbox
     * @param  array<int, string>  $counterparties
     */
    protected function discoverUnmatchedCounterparties(
        array $parsed,
        array $mailbox,
        array $counterparties,
        bool $isOutbound,
        ?string $fromEmail,
        bool $dryRun
    ): string {
        if (! empty($parsed['has_list_unsubscribe']) || ! empty($parsed['is_automated'])) {
            return 'skipped';
        }

        $discoveryService = $this->discoveryIngestService ??= app(DiscoveryIngestService::class);
        $ownEmail = strtolower(trim((string) ($mailbox['email'] ?? $mailbox['username'] ?? '')));

        $targetEmails = $isOutbound
            ? array_values(array_filter(array_map('strtolower', $parsed['to'] ?? []), static fn (string $addr): bool => $addr !== '' && $addr !== $ownEmail))
            : ($fromEmail !== null && $fromEmail !== $ownEmail ? [$fromEmail] : [$counterparties[0]]);

        if ($targetEmails === []) {
            $targetEmails = [$counterparties[0]];
        }

        $direction = $isOutbound ? OutreachActivity::DIRECTION_OUTBOUND : OutreachActivity::DIRECTION_INBOUND;
        $body = $parsed['body'] !== '' ? $parsed['body'] : ($parsed['subject'] !== '' ? $parsed['subject'] : '(No body)');
        $occurredAt = ($parsed['occurred_at'] ?? now()->utc())->toIso8601String();
        $addressNames = is_array($parsed['address_names'] ?? null) ? $parsed['address_names'] : [];

        $contacts = [];
        foreach ($targetEmails as $email) {
            $displayName = $addressNames[$email] ?? (! $isOutbound ? ($parsed['from_name'] ?? null) : null);
            $contacts[] = [
                'email' => $email,
                'display_name' => $displayName,
                'has_list_unsubscribe' => (bool) ($parsed['has_list_unsubscribe'] ?? false),
                'is_automated' => (bool) ($parsed['is_automated'] ?? false),
                'last_interaction_at' => $occurredAt,
                'sample_messages' => [[
                    'direction' => $direction,
                    'body' => mb_substr($body, 0, 2000, 'UTF-8'),
                    'subject' => $parsed['subject'] !== '' ? $parsed['subject'] : null,
                    'message_id' => $parsed['message_id'] ?? null,
                    'occurred_at' => $occurredAt,
                ]],
            ];
        }

        if ($dryRun) {
            foreach ($contacts as $contact) {
                if (! $discoveryService->isNoiseContact($contact, $contact['email'])) {
                    return 'discovered';
                }
            }

            return 'skipped';
        }

        $res = $discoveryService->ingestContacts(
            $mailbox['team_id'] ?? null,
            OutreachActivity::PLATFORM_EMAIL,
            (string) ($mailbox['account_key'] ?? 'default'),
            $isOutbound ? OutreachContactCandidate::SOURCE_IMAP_SENT : OutreachContactCandidate::SOURCE_IMAP_INBOX,
            $contacts
        );

        if ($res['created'] > 0 || $res['updated'] > 0) {
            return 'discovered';
        }

        if ($res['filtered_noise'] > 0 || $res['suppressed_ignored'] > 0 || $res['already_triaged'] > 0) {
            return 'skipped';
        }

        return 'unmatched';
    }

    /**
     * Match counterparty email addresses against CRM Person / Lead / Organization:
     * 1. Exact email address match (Person -> Lead, Lead, Organization -> Lead/Person).
     * 2. Corporate domain fallback (excluding free webmail domains and our own domain).
     *
     * @param  array<int, string>  $counterparties
     * @return array{lead: ?Lead, person: ?Person, strategy: ?string, matched_email: ?string}
     */
    protected function matchCounterparties(?int $teamId, array $counterparties, ?string $ownDomain): array
    {
        // Pass 1: Exact email address match
        foreach ($counterparties as $email) {
            $resolved = $this->findByExactEmail($teamId, $email);
            if ($resolved['lead'] || $resolved['person']) {
                return [
                    'lead' => $resolved['lead'],
                    'person' => $resolved['person'],
                    'strategy' => 'exact_email',
                    'matched_email' => $email,
                ];
            }
        }

        // Pass 2: Corporate domain fallback (exclude free webmail + own mailbox domain)
        foreach ($counterparties as $email) {
            $domain = $this->extractDomain($email);
            if ($domain === null || $this->isFreeWebmailDomain($domain) || ($ownDomain !== null && $domain === $ownDomain)) {
                continue;
            }

            $resolved = $this->findByCorporateDomain($teamId, $domain);
            if ($resolved['lead'] || $resolved['person']) {
                return [
                    'lead' => $resolved['lead'],
                    'person' => $resolved['person'],
                    'strategy' => 'corporate_domain',
                    'matched_email' => $email,
                ];
            }
        }

        return ['lead' => null, 'person' => null, 'strategy' => null, 'matched_email' => null];
    }

    /**
     * @return array{lead: ?Lead, person: ?Person}
     */
    protected function findByExactEmail(?int $teamId, string $email): array
    {
        $needle = strtolower(trim($email));
        if ($needle === '') {
            return ['lead' => null, 'person' => null];
        }

        $query = Email::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId));

        if (! config('laravel-crm.encrypt_db_fields', false)) {
            $matches = (clone $query)
                ->whereRaw('LOWER(address) = ?', [$needle])
                ->orderByDesc('updated_at')
                ->limit(10)
                ->get();
        } else {
            $matches = (clone $query)
                ->orderByDesc('updated_at')
                ->get()
                ->filter(fn (Email $row) => strtolower(trim((string) $row->address)) === $needle);
        }

        return $this->resolveLeadAndPersonFromEmails($teamId, $matches);
    }

    /**
     * @return array{lead: ?Lead, person: ?Person}
     */
    protected function findByCorporateDomain(?int $teamId, string $domain): array
    {
        $suffix = '@'.strtolower(trim($domain));

        $query = Email::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId));

        if (! config('laravel-crm.encrypt_db_fields', false)) {
            $matches = (clone $query)
                ->whereRaw('LOWER(address) LIKE ?', ['%'.$suffix])
                ->orderByDesc('updated_at')
                ->limit(25)
                ->get();
        } else {
            $matches = (clone $query)
                ->orderByDesc('updated_at')
                ->get()
                ->filter(fn (Email $row) => str_ends_with(strtolower(trim((string) $row->address)), $suffix));
        }

        $resolved = $this->resolveLeadAndPersonFromEmails($teamId, $matches);
        if ($resolved['lead'] || $resolved['person']) {
            return $resolved;
        }

        // Fallback: Organization website / domain match (e.g., Organization.website = 'https://numidatech.com')
        $orgs = Organization::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->get();

        foreach ($orgs as $org) {
            $orgDomain = $this->extractHostFromUrl((string) ($org->website ?? ''));
            if ($orgDomain === $domain) {
                $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                    ->where('organization_id', $org->id)
                    ->orderByDesc('updated_at')
                    ->first();

                $person = $lead?->person_id
                    ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id)
                    : Person::withoutGlobalScope(BelongsToTeamsScope::class)
                        ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                        ->where('organization_id', $org->id)
                        ->orderByDesc('updated_at')
                        ->first();

                if ($lead || $person) {
                    return ['lead' => $lead, 'person' => $person];
                }
            }
        }

        return ['lead' => null, 'person' => null];
    }

    /**
     * @param  iterable<Email>  $emails
     * @return array{lead: ?Lead, person: ?Person}
     */
    protected function resolveLeadAndPersonFromEmails(?int $teamId, iterable $emails): array
    {
        $fallbackPerson = null;

        foreach ($emails as $emailRow) {
            $type = (string) $emailRow->emailable_type;
            $id = (int) $emailRow->emailable_id;

            if ($type === Lead::class) {
                $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($id);
                if ($lead) {
                    $person = $lead->person_id
                        ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id)
                        : null;

                    return ['lead' => $lead, 'person' => $person];
                }
            }

            if ($type === Person::class) {
                $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($id);
                if ($person) {
                    $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                        ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                        ->where('person_id', $person->id)
                        ->orderByDesc('updated_at')
                        ->first();

                    if ($lead) {
                        return ['lead' => $lead, 'person' => $person];
                    }

                    $fallbackPerson ??= $person;
                }
            }

            if ($type === Organization::class) {
                $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                    ->where('organization_id', $id)
                    ->orderByDesc('updated_at')
                    ->first();

                if ($lead) {
                    $person = $lead->person_id
                        ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id)
                        : null;

                    return ['lead' => $lead, 'person' => $person];
                }

                $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                    ->where('organization_id', $id)
                    ->orderByDesc('updated_at')
                    ->first();

                if ($person) {
                    $fallbackPerson ??= $person;
                }
            }
        }

        return ['lead' => null, 'person' => $fallbackPerson];
    }

    /**
     * Resolve IMAP-capable mailboxes from EmailAccount records or configured fallback mailbox.
     *
     * @return array<int, array{
     *     label: string,
     *     account_key: string,
     *     team_id: ?int,
     *     email: string,
     *     from_name: ?string,
     *     host: string,
     *     port: int,
     *     username: string,
     *     password: string,
     *     encryption: string
     * }>
     */
    protected function resolveMailboxes(string|int|null $accountFilter, ?int $teamId): array
    {
        $query = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('is_active', true);

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        if ($accountFilter !== null && trim((string) $accountFilter) !== '') {
            $filter = trim((string) $accountFilter);
            $query->where(function (Builder $q) use ($filter): void {
                if (ctype_digit($filter)) {
                    $q->orWhere('id', (int) $filter);
                }
                $q->orWhere('from_email', $filter)
                    ->orWhere('name', $filter);
            });
        }

        $mailboxes = [];

        foreach ($query->get() as $account) {
            $resolved = $this->extractImapConfigFromAccount($account);
            if ($resolved !== null) {
                $mailboxes[] = $resolved;
            }
        }

        if ($mailboxes === [] && ($accountFilter === null || trim((string) $accountFilter) === '')) {
            $fallback = $this->resolveFallbackMailbox($teamId);
            if ($fallback !== null) {
                $mailboxes[] = $fallback;
            }
        }

        return $mailboxes;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function extractImapConfigFromAccount(EmailAccount $account): ?array
    {
        $creds = is_array($account->credentials) ? $account->credentials : [];

        $host = trim((string) ($creds['imap_host'] ?? ''));
        if ($host === '' && ! empty($creds['host'])) {
            $host = $this->inferImapHostFromSmtp((string) $creds['host']);
        }

        $username = trim((string) ($creds['imap_username'] ?? $creds['username'] ?? $account->from_email ?? ''));
        $password = (string) ($creds['imap_password'] ?? $creds['password'] ?? '');

        if ($host === '' || $username === '' || $password === '') {
            return null;
        }

        return [
            'label' => $account->name ?: $account->from_email,
            'account_key' => strtolower(trim((string) $account->from_email)) ?: ('email-account-'.$account->id),
            'team_id' => $account->team_id,
            'email' => strtolower(trim((string) $account->from_email)),
            'from_name' => $account->from_name ?: null,
            'host' => $host,
            'port' => (int) ($creds['imap_port'] ?? 993) ?: 993,
            'username' => $username,
            'password' => $password,
            'encryption' => strtolower(trim((string) ($creds['imap_encryption'] ?? 'ssl'))) ?: 'ssl',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolveFallbackMailbox(?int $teamId): ?array
    {
        $host = trim((string) config('laravel-crm.email_backfill.imap_host', config('laravel-crm.pre_call.imap_host', '')));
        $port = (int) config('laravel-crm.email_backfill.imap_port', config('laravel-crm.pre_call.imap_port', 993));
        $username = trim((string) config('laravel-crm.email_backfill.imap_username', config('laravel-crm.pre_call.imap_username', '')));
        $password = (string) config('laravel-crm.email_backfill.imap_password', config('laravel-crm.pre_call.imap_password', ''));
        $email = trim((string) config('laravel-crm.email_backfill.email', config('laravel-crm.pre_call.sender_email', $username)));

        if ($host === '' || $username === '' || $password === '') {
            return null;
        }

        return [
            'label' => 'Fallback IMAP ('.$email.')',
            'account_key' => strtolower($email) ?: 'imap-default',
            'team_id' => $teamId,
            'email' => strtolower($email),
            'from_name' => config('laravel-crm.pre_call.sender_name') ?: null,
            'host' => $host,
            'port' => $port > 0 ? $port : 993,
            'username' => $username,
            'password' => $password,
            'encryption' => strtolower(trim((string) config('laravel-crm.email_backfill.imap_encryption', 'ssl'))) ?: 'ssl',
        ];
    }

    protected function inferImapHostFromSmtp(string $smtpHost): string
    {
        $host = strtolower(trim($smtpHost));
        if ($host === '') {
            return '';
        }

        if (str_starts_with($host, 'smtp.')) {
            return 'imap.'.substr($host, 5);
        }

        return $host;
    }

    protected function makeImapClient(array $mailbox): ImapClientInterface
    {
        if ($this->imapClientFactory !== null) {
            return ($this->imapClientFactory)($mailbox);
        }

        return new SocketImapClient;
    }

    protected function parseSince(string|Carbon|null $since): ?Carbon
    {
        if ($since === null || $since === '') {
            return null;
        }

        if ($since instanceof Carbon) {
            return $since->copy()->utc();
        }

        $value = strtolower(trim($since));
        if (preg_match('/^(\d+)\s*d$/', $value, $matches)) {
            return now()->utc()->subDays((int) $matches[1]);
        }
        if (preg_match('/^(\d+)\s*h$/', $value, $matches)) {
            return now()->utc()->subHours((int) $matches[1]);
        }

        try {
            return Carbon::parse($since)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, string>|string|null  $folders
     * @return array<int, string>
     */
    protected function normalizeFolders(array|string|null $folders): array
    {
        if (is_string($folders)) {
            $folders = explode(',', $folders);
        }

        if (! is_array($folders)) {
            return ['INBOX', 'Sent'];
        }

        $clean = array_values(array_filter(array_map('trim', $folders), static fn (string $f) => $f !== ''));

        return $clean !== [] ? $clean : ['INBOX', 'Sent'];
    }

    protected function isOutboundMessage(?string $fromEmail, string $ownEmail, string $folder): bool
    {
        if ($fromEmail !== null && $ownEmail !== '' && strtolower($fromEmail) === strtolower($ownEmail)) {
            return true;
        }

        $lowerFolder = strtolower(trim($folder));

        return str_contains($lowerFolder, 'sent');
    }

    protected function isFreeWebmailDomain(string $domain): bool
    {
        return in_array(strtolower(trim($domain)), self::FREE_WEBMAIL_DOMAINS, true);
    }

    protected function extractDomain(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }

        $parts = explode('@', strtolower(trim($email)));
        $domain = trim((string) end($parts));

        return $domain !== '' ? $domain : null;
    }

    protected function extractHostFromUrl(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        if (! preg_match('#^https?://#i', $trimmed)) {
            $trimmed = 'https://'.$trimmed;
        }

        $host = parse_url($trimmed, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return preg_replace('/^www\./i', '', strtolower($host));
    }

    /**
     * @return array<string, string>
     */
    protected function parseHeaders(string $headerBlock): array
    {
        // Unfold RFC-5322 folded headers (CRLF/LF followed by whitespace)
        $unfolded = preg_replace("/\n[ \t]+/", ' ', $headerBlock) ?? $headerBlock;
        $headers = [];

        foreach (explode("\n", $unfolded) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $key = strtolower(trim($name));
            $val = trim($value);
            if ($key !== '') {
                $headers[$key] = isset($headers[$key]) ? $headers[$key].', '.$val : $val;
            }
        }

        return $headers;
    }

    /**
     * @return array<int, array{name: ?string, email: string}>
     */
    protected function parseAddressList(string $header): array
    {
        $decoded = $this->decodeMimeHeader($header);
        if (trim($decoded) === '') {
            return [];
        }

        $results = [];
        // Split on commas outside double quotes
        $segments = preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $decoded) ?: [$decoded];

        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            if (preg_match('/^(.*?)<\s*([^<>\s]+@[^<>\s]+)\s*>/', $segment, $matches)) {
                $name = trim($matches[1], " \t\"'");
                $email = strtolower(trim($matches[2]));
                $results[] = [
                    'name' => $name !== '' ? $name : null,
                    'email' => $email,
                ];
            } elseif (preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $segment, $matches)) {
                $results[] = [
                    'name' => null,
                    'email' => strtolower(trim($matches[1])),
                ];
            }
        }

        return $results;
    }

    protected function decodeMimeHeader(string $value): string
    {
        if (trim($value) === '') {
            return '';
        }

        if (function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if ($decoded !== false) {
                return trim($decoded);
            }
        }

        if (function_exists('mb_decode_mimeheader')) {
            return trim((string) @mb_decode_mimeheader($value));
        }

        return trim($value);
    }

    protected function normalizeHeaderValue(?string $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }

    protected function parseRfc5322Date(?string $dateHeader): ?Carbon
    {
        $trimmed = trim((string) ($dateHeader ?? ''));
        if ($trimmed === '') {
            return null;
        }

        // Strip trailing parenthesized timezone comments like "(UTC)" or "(SAST)"
        $cleaned = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', $trimmed));

        try {
            return Carbon::parse($cleaned)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    protected function extractPlainTextBody(string $body, string $contentType, string $transferEncoding): string
    {
        if (preg_match('/boundary\s*=\s*"?([^";\s]+)"?/i', $contentType, $matches)) {
            $boundary = $matches[1];
            $chunks = explode('--'.$boundary, $body);
            $plainText = null;
            $htmlText = null;

            foreach ($chunks as $chunk) {
                $chunk = ltrim($chunk, "\n");
                if ($chunk === '' || str_starts_with($chunk, '--')) {
                    continue;
                }

                $subParts = explode("\n\n", $chunk, 2);
                if (count($subParts) < 2) {
                    continue;
                }

                $subHeaders = $this->parseHeaders($subParts[0]);
                $subType = strtolower($subHeaders['content-type'] ?? 'text/plain');
                $subEnc = strtolower($subHeaders['content-transfer-encoding'] ?? '');
                $subBody = $subParts[1];

                if (str_contains($subType, 'multipart/')) {
                    $nested = $this->extractPlainTextBody($subBody, $subHeaders['content-type'] ?? '', $subEnc);
                    if ($nested !== '' && $plainText === null) {
                        $plainText = $nested;
                    }
                } elseif (str_contains($subType, 'text/plain') && $plainText === null) {
                    $plainText = $this->decodeTransferEncoding($subBody, $subEnc);
                } elseif (str_contains($subType, 'text/html') && $htmlText === null) {
                    $htmlText = $this->htmlToPlainText($this->decodeTransferEncoding($subBody, $subEnc));
                }
            }

            if ($plainText !== null) {
                return trim($plainText);
            }
            if ($htmlText !== null) {
                return trim($htmlText);
            }
        }

        $decoded = $this->decodeTransferEncoding($body, strtolower($transferEncoding));
        if (str_contains(strtolower($contentType), 'text/html')) {
            return trim($this->htmlToPlainText($decoded));
        }

        return trim($decoded);
    }

    protected function decodeTransferEncoding(string $content, string $encoding): string
    {
        return match (strtolower(trim($encoding))) {
            'quoted-printable' => quoted_printable_decode($content),
            'base64' => (string) (base64_decode($content, true) ?: $content),
            default => $content,
        };
    }

    protected function htmlToPlainText(string $html): string
    {
        $text = preg_replace('/<(br|\/p|\/div|\/tr|\/li)\b[^>]*>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $text) ?? $text;
        $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($text);
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    protected function isKnownWarmupMessage(array $parsed): bool
    {
        $candidates = array_values(array_filter([
            trim((string) ($parsed['message_id'] ?? '')),
            trim((string) ($parsed['in_reply_to'] ?? '')),
        ]));

        if ($candidates === []) {
            return false;
        }

        return ChannelWarmupLog::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('channel_type', ChannelWarmupLog::TYPE_EMAIL)
            ->whereIn('message_id', $candidates)
            ->exists();
    }
}
