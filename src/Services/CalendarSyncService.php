<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Person;

class CalendarSyncService
{
    private const FREEMAIL_DOMAINS = [
        'gmail.com',
        'googlemail.com',
        'yahoo.com',
        'outlook.com',
        'hotmail.com',
        'live.com',
        'icloud.com',
        'me.com',
        'proton.me',
        'protonmail.com',
        'aol.com',
        'boardy.ai',
    ];

    /**
     * Optional injectable HTTP transport for deterministic testing.
     * Signature: fn (string $method, string $url, array $headers, string $body, ?string $user, ?string $pass): array{status: int, body: string, error: string}
     *
     * @var callable|null
     */
    protected $httpClient = null;

    public function setHttpClient(?callable $httpClient): self
    {
        $this->httpClient = $httpClient;

        return $this;
    }

    /**
     * Sync upcoming meetings from active CalDAV EmailAccounts and configured ICS feeds.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function sync(array $options = [], ?CarbonInterface $now = null): array
    {
        $nowUtc = ($now ? Carbon::instance($now) : now())->copy()->utc();
        $daysBack = max(0, (int) ($options['days_back'] ?? config('laravel-crm.calendar_sync.lookback_days', 1)));
        $daysAhead = max(1, (int) ($options['days_ahead'] ?? config('laravel-crm.calendar_sync.lookahead_days', 60)));
        $skipRoutine = array_key_exists('include_recurring', $options)
            ? ! (bool) $options['include_recurring']
            : (bool) config('laravel-crm.calendar_sync.skip_routine_recurring', true);
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $accountFilter = isset($options['account']) && $options['account'] !== '' ? trim((string) $options['account']) : null;
        $defaultTimezone = (string) config('laravel-crm.calendar_sync.default_timezone', 'Africa/Johannesburg');

        $windowStart = $nowUtc->copy()->subDays($daysBack)->startOfDay();
        $windowEnd = $nowUtc->copy()->addDays($daysAhead)->endOfDay();

        $stats = [
            'accounts_processed' => 0,
            'ics_feeds_processed' => 0,
            'fetched' => 0,
            'created' => 0,
            'updated' => 0,
            'linked' => 0,
            'cancelled' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        $contactIndex = $this->buildContactIndex();

        // 1. CalDAV sync across active EmailAccounts
        $accounts = $this->resolveCalDavAccounts($accountFilter);
        foreach ($accounts as $account) {
            $caldavBase = $this->resolveCalDavBaseUrl($account);
            if ($caldavBase === null) {
                continue;
            }

            $creds = $this->decodeCredentials($account);
            $username = (string) ($creds['username'] ?? $account->from_email);
            $password = (string) ($creds['password'] ?? '');

            if ($username === '' || $password === '') {
                continue;
            }

            $stats['accounts_processed']++;

            try {
                $events = $this->fetchCalDavEvents($caldavBase, $username, $password, $windowStart, $windowEnd, $defaultTimezone);
                $this->ingestEvents(
                    events: $events,
                    source: 'caldav',
                    accountLabel: strtolower((string) $account->from_email),
                    teamId: $account->team_id ? (int) $account->team_id : null,
                    ownerId: $account->user_owner_id ? (int) $account->user_owner_id : null,
                    windowStart: $windowStart,
                    windowEnd: $windowEnd,
                    skipRoutine: $skipRoutine,
                    dryRun: $dryRun,
                    contactIndex: $contactIndex,
                    stats: $stats,
                    nowUtc: $nowUtc
                );
            } catch (\Throwable $e) {
                $stats['errors'][] = sprintf('[%s] CalDAV sync failed: %s', $account->from_email, $e->getMessage());
            }
        }

        // 2. ICS feed sync (Google Calendar secret iCal URLs, Apple iCloud, etc.)
        $icsFeeds = $this->resolveIcsFeeds($options['ics'] ?? null, $accountFilter);
        foreach ($icsFeeds as $feed) {
            $stats['ics_feeds_processed']++;

            try {
                $res = $this->request('GET', $feed['url']);
                if ($res['status'] < 200 || $res['status'] >= 300) {
                    $stats['errors'][] = sprintf('[%s] ICS fetch failed (HTTP %d): %s', $feed['label'], $res['status'], $res['error'] ?: 'non-2xx response');

                    continue;
                }

                $events = $this->parseIcsEvents($res['body'], $defaultTimezone);
                $this->ingestEvents(
                    events: $events,
                    source: $feed['source'],
                    accountLabel: $feed['label'],
                    teamId: null,
                    ownerId: null,
                    windowStart: $windowStart,
                    windowEnd: $windowEnd,
                    skipRoutine: $skipRoutine,
                    dryRun: $dryRun,
                    contactIndex: $contactIndex,
                    stats: $stats,
                    nowUtc: $nowUtc
                );
            } catch (\Throwable $e) {
                $stats['errors'][] = sprintf('[%s] ICS sync failed: %s', $feed['label'], $e->getMessage());
            }
        }

        return $stats;
    }

    /**
     * Parse RFC 5545 VEVENT blocks from raw iCalendar / CalDAV XML payload.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseIcsEvents(string $rawPayload, string $defaultTimezone = 'Africa/Johannesburg'): array
    {
        $decoded = html_entity_decode($rawPayload, ENT_QUOTES | ENT_XML1, 'UTF-8');
        if (! preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/is', $decoded, $matches)) {
            return [];
        }

        $events = [];
        foreach ($matches[1] as $block) {
            $unfolded = (string) preg_replace("/\r?\n[ \t]/", '', $block);
            $lines = preg_split("/\r?\n/", $unfolded) ?: [];

            $uid = '';
            $summary = '';
            $description = '';
            $location = '';
            $status = 'CONFIRMED';
            $rrule = '';
            $startAt = null;
            $finishAt = null;
            $attendees = [];

            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || ! str_contains($line, ':')) {
                    continue;
                }

                [$keyPart, $value] = explode(':', $line, 2);
                $keySegments = explode(';', $keyPart);
                $prop = strtoupper(trim($keySegments[0]));
                $params = $this->parseIcalParams(array_slice($keySegments, 1));

                switch ($prop) {
                    case 'UID':
                        $uid = trim($value);
                        break;
                    case 'SUMMARY':
                        $summary = $this->unescapeIcalText($value);
                        break;
                    case 'DESCRIPTION':
                        $description = $this->unescapeIcalText($value);
                        break;
                    case 'LOCATION':
                        $location = $this->unescapeIcalText($value);
                        break;
                    case 'STATUS':
                        $status = strtoupper(trim($value));
                        break;
                    case 'RRULE':
                        $rrule = trim($value);
                        break;
                    case 'DTSTART':
                        $startAt = $this->parseIcalDateTime($value, $params, $defaultTimezone);
                        break;
                    case 'DTEND':
                        $finishAt = $this->parseIcalDateTime($value, $params, $defaultTimezone);
                        break;
                    case 'ATTENDEE':
                        $email = strtolower(trim((string) preg_replace('/^mailto:/i', '', trim($value))));
                        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $attendees[] = $email;
                        }
                        break;
                }
            }

            if ($uid === '' || $startAt === null) {
                continue;
            }

            $attendees = array_values(array_unique($attendees));
            $meetingUrl = $this->extractMeetingUrl($location."\n".$description);

            $events[] = [
                'uid' => $uid,
                'summary' => $summary !== '' ? $summary : '(Untitled Meeting)',
                'description' => $description !== '' ? $description : null,
                'location' => $location !== '' ? mb_substr($location, 0, 255) : null,
                'meeting_url' => $meetingUrl,
                'status' => $status,
                'is_recurring' => $rrule !== '',
                'start_at' => $startAt,
                'finish_at' => $finishAt ?? $startAt->copy()->addMinutes(30),
                'attendees' => $attendees,
            ];
        }

        return $events;
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @param  array{by_email: array<string, array{type: string, id: int}>, by_domain: array<string, array{type: string, id: int}>}  $contactIndex
     * @param  array<string, mixed>  $stats
     */
    protected function ingestEvents(
        array $events,
        string $source,
        string $accountLabel,
        ?int $teamId,
        ?int $ownerId,
        Carbon $windowStart,
        Carbon $windowEnd,
        bool $skipRoutine,
        bool $dryRun,
        array $contactIndex,
        array &$stats,
        Carbon $nowUtc
    ): void {
        foreach ($events as $event) {
            /** @var Carbon $startAt */
            $startAt = $event['start_at'];
            if ($startAt->lt($windowStart) || $startAt->gt($windowEnd)) {
                continue;
            }

            $stats['fetched']++;

            $externalAttendees = array_values(array_filter(
                $event['attendees'],
                fn (string $email) => $email !== $accountLabel
                    && ! str_ends_with($email, '@group.calendar.google.com')
                    && ! str_ends_with($email, '@resource.calendar.google.com')
            ));

            if ($event['status'] === 'CANCELLED') {
                $existing = Meeting::withoutGlobalScopes()
                    ->where('ical_uid', $event['uid'])
                    ->where('calendar_account', $accountLabel)
                    ->first();

                if ($existing && ! $dryRun) {
                    $existing->delete();
                }

                if ($existing) {
                    $stats['cancelled']++;
                } else {
                    $stats['skipped']++;
                }

                continue;
            }

            if ($skipRoutine && $event['is_recurring'] && $externalAttendees === [] && $event['meeting_url'] === null) {
                $stats['skipped']++;

                continue;
            }

            $linked = $this->matchCrmEntity($externalAttendees, $contactIndex);
            if ($linked !== null) {
                $stats['linked']++;
            }

            $existing = Meeting::withoutGlobalScopes()
                ->withTrashed()
                ->where('ical_uid', $event['uid'])
                ->where('calendar_account', $accountLabel)
                ->first();

            $payload = [
                'ical_uid' => $event['uid'],
                'calendar_source' => $source,
                'calendar_account' => $accountLabel,
                'name' => mb_substr((string) $event['summary'], 0, 255),
                'description' => $event['description'],
                'start_at' => $startAt->copy()->utc(),
                'finish_at' => $event['finish_at']->copy()->utc(),
                'location' => $event['location'],
                'meeting_url' => $event['meeting_url'],
                'attendees' => $externalAttendees,
                'synced_at' => $nowUtc,
            ];

            if ($linked !== null) {
                $payload['meetingable_type'] = $linked['type'];
                $payload['meetingable_id'] = $linked['id'];
            }

            if ($existing) {
                if (! $dryRun) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }
                    $existing->fill($payload);
                    $existing->save();
                }
                $stats['updated']++;
            } else {
                if (! $dryRun) {
                    Meeting::create(array_merge($payload, [
                        'external_id' => Uuid::uuid4()->toString(),
                        'team_id' => $teamId,
                        'user_owner_id' => $ownerId,
                        'user_assigned_id' => $ownerId,
                        'user_created_id' => $ownerId,
                    ]));
                }
                $stats['created']++;
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function fetchCalDavEvents(
        string $baseUrl,
        string $username,
        string $password,
        Carbon $windowStart,
        Carbon $windowEnd,
        string $defaultTimezone
    ): array {
        $baseUrl = rtrim($baseUrl, '/');
        $propfindPrincipal = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-home-set/><d:current-user-principal/></d:prop></d:propfind>';

        $r1 = $this->request('PROPFIND', $baseUrl.'/caldav/', ['Depth: 0'], $propfindPrincipal, $username, $password);
        if ($r1['status'] < 200 || $r1['status'] >= 300) {
            throw new \RuntimeException('PROPFIND /caldav/ returned HTTP '.$r1['status'].($r1['error'] ? ' ('.$r1['error'].')' : ''));
        }

        $homeUrl = $this->extractXmlHref($r1['body'], 'calendar-home-set', $baseUrl);
        if ($homeUrl === null) {
            $principalUrl = $this->extractXmlHref($r1['body'], 'current-user-principal', $baseUrl);
            if ($principalUrl !== null) {
                $r1b = $this->request(
                    'PROPFIND',
                    $principalUrl,
                    ['Depth: 0'],
                    '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-home-set/></d:prop></d:propfind>',
                    $username,
                    $password
                );
                if ($r1b['status'] >= 200 && $r1b['status'] < 300) {
                    $homeUrl = $this->extractXmlHref($r1b['body'], 'calendar-home-set', $baseUrl);
                }
            }
        }

        if ($homeUrl === null) {
            return [];
        }

        $r2 = $this->request(
            'PROPFIND',
            $homeUrl,
            ['Depth: 1'],
            '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:resourcetype/><d:displayname/></d:prop></d:propfind>',
            $username,
            $password
        );
        if ($r2['status'] < 200 || $r2['status'] >= 300) {
            throw new \RuntimeException('PROPFIND home-set returned HTTP '.$r2['status']);
        }

        $calendarUrls = $this->extractCalendarCollectionUrls($r2['body'], $homeUrl, $baseUrl);
        $startStr = $windowStart->copy()->utc()->format('Ymd\THis\Z');
        $endStr = $windowEnd->copy()->utc()->format('Ymd\THis\Z');

        $reportBody = '<?xml version="1.0" encoding="utf-8"?>'
            .'<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">'
            .'<d:prop><d:getetag/><c:calendar-data/></d:prop>'
            .'<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">'
            .'<c:time-range start="'.$startStr.'" end="'.$endStr.'"/>'
            .'</c:comp-filter></c:comp-filter></c:filter>'
            .'</c:calendar-query>';

        $allEvents = [];
        foreach ($calendarUrls as $calUrl) {
            $r3 = $this->request('REPORT', $calUrl, ['Depth: 1'], $reportBody, $username, $password);
            if ($r3['status'] < 200 || $r3['status'] >= 300) {
                throw new RuntimeException('REPORT '.$calUrl.' returned HTTP '.$r3['status'].($r3['error'] ? ' ('.$r3['error'].')' : ''));
            }

            foreach ($this->parseIcsEvents($r3['body'], $defaultTimezone) as $event) {
                $allEvents[] = $event;
            }
        }

        return $allEvents;
    }

    /**
     * @return Collection<int, EmailAccount>
     */
    protected function resolveCalDavAccounts(?string $accountFilter)
    {
        $query = EmailAccount::withoutGlobalScopes()->where('is_active', true);

        if ($accountFilter !== null) {
            $query->where(function ($q) use ($accountFilter) {
                if (ctype_digit($accountFilter)) {
                    $q->where('id', (int) $accountFilter)->orWhere('from_email', $accountFilter);
                } else {
                    $q->where('from_email', $accountFilter)->orWhere('name', $accountFilter);
                }
            });
        }

        return $query->get();
    }

    protected function resolveCalDavBaseUrl(EmailAccount $account): ?string
    {
        $creds = $this->decodeCredentials($account);

        if (! empty($creds['caldav_url'])) {
            return rtrim((string) $creds['caldav_url'], '/');
        }

        $smtpHost = strtolower((string) ($creds['host'] ?? $creds['smtp_host'] ?? ''));
        $imapHost = strtolower((string) ($creds['imap_host'] ?? ''));

        if (str_contains($smtpHost, 'privateemail') || str_contains($imapHost, 'privateemail')) {
            return rtrim((string) config('laravel-crm.calendar_sync.caldav_default_host', 'https://dav.privateemail.com'), '/');
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeCredentials(EmailAccount $account): array
    {
        $raw = $account->credentials;
        if (is_array($raw)) {
            return $raw;
        }

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<int, array{label: string, url: string, source: string}>
     */
    protected function resolveIcsFeeds(mixed $optionFeeds, ?string $accountFilter): array
    {
        $rawItems = [];

        $configured = config('laravel-crm.calendar_sync.ics_feeds', '');
        if (is_array($configured)) {
            $rawItems = array_merge($rawItems, $configured);
        } elseif (is_string($configured) && trim($configured) !== '') {
            $rawItems = array_merge($rawItems, preg_split('/\s*,\s*/', trim($configured)) ?: []);
        }

        if (is_array($optionFeeds)) {
            $rawItems = array_merge($rawItems, $optionFeeds);
        } elseif (is_string($optionFeeds) && trim($optionFeeds) !== '') {
            $rawItems[] = trim($optionFeeds);
        }

        $feeds = [];
        foreach ($rawItems as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }

            if (str_contains($item, '|')) {
                [$label, $url] = explode('|', $item, 2);
                $label = trim($label);
                $url = trim($url);
            } else {
                $url = $item;
                $label = $this->deriveIcsLabel($url);
            }

            if ($url === '' || ! str_starts_with($url, 'http')) {
                continue;
            }

            if ($accountFilter !== null && strcasecmp($label, $accountFilter) !== 0) {
                continue;
            }

            $source = str_contains(strtolower($url), 'calendar.google.com') ? 'google_ics' : 'ics';
            $feeds[] = [
                'label' => $label,
                'url' => $url,
                'source' => $source,
            ];
        }

        return $feeds;
    }

    protected function deriveIcsLabel(string $url): string
    {
        if (preg_match('#/ical/([^/]+)/#i', $url, $m)) {
            return strtolower(urldecode($m[1]));
        }

        return strtolower((string) (parse_url($url, PHP_URL_HOST) ?: 'ics-feed'));
    }

    /**
     * @return array{by_email: array<string, array{type: string, id: int}>, by_domain: array<string, array{type: string, id: int}>}
     */
    protected function buildContactIndex(): array
    {
        $byEmail = [];
        $byDomain = [];

        $emails = Email::withoutGlobalScopes()
            ->where('emailable_type', Person::class)
            ->get();

        $personIds = $emails->pluck('emailable_id')->filter()->unique()->values()->all();
        $leadsByPerson = [];

        if ($personIds !== []) {
            $leads = Lead::withoutGlobalScopes()
                ->whereIn('person_id', $personIds)
                ->orderByDesc('id')
                ->get(['id', 'person_id']);

            foreach ($leads as $lead) {
                $pid = (int) $lead->person_id;
                if (! isset($leadsByPerson[$pid])) {
                    $leadsByPerson[$pid] = (int) $lead->id;
                }
            }
        }

        foreach ($emails as $emailModel) {
            $addr = strtolower(trim((string) $emailModel->address));
            $personId = (int) $emailModel->emailable_id;
            if ($addr === '' || $personId <= 0) {
                continue;
            }

            $target = isset($leadsByPerson[$personId])
                ? ['type' => Lead::class, 'id' => $leadsByPerson[$personId]]
                : ['type' => Person::class, 'id' => $personId];

            $byEmail[$addr] = $target;

            $parts = explode('@', $addr);
            if (count($parts) === 2) {
                $domain = $parts[1];
                if (! in_array($domain, self::FREEMAIL_DOMAINS, true) && ! isset($byDomain[$domain])) {
                    $byDomain[$domain] = $target;
                }
            }
        }

        return [
            'by_email' => $byEmail,
            'by_domain' => $byDomain,
        ];
    }

    /**
     * @param  array<int, string>  $externalAttendees
     * @param  array{by_email: array<string, array{type: string, id: int}>, by_domain: array<string, array{type: string, id: int}>}  $contactIndex
     * @return array{type: string, id: int}|null
     */
    protected function matchCrmEntity(array $externalAttendees, array $contactIndex): ?array
    {
        foreach ($externalAttendees as $email) {
            if (isset($contactIndex['by_email'][$email])) {
                return $contactIndex['by_email'][$email];
            }
        }

        foreach ($externalAttendees as $email) {
            $parts = explode('@', $email);
            if (count($parts) === 2 && isset($contactIndex['by_domain'][$parts[1]])) {
                return $contactIndex['by_domain'][$parts[1]];
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $segments
     * @return array<string, string>
     */
    protected function parseIcalParams(array $segments): array
    {
        $params = [];
        foreach ($segments as $segment) {
            if (! str_contains($segment, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $segment, 2);
            $params[strtoupper(trim($k))] = trim($v, "\" \t");
        }

        return $params;
    }

    /**
     * @param  array<string, string>  $params
     */
    protected function parseIcalDateTime(string $raw, array $params, string $defaultTimezone): ?Carbon
    {
        $val = trim($raw);
        if ($val === '') {
            return null;
        }

        try {
            if (($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $val)) {
                return Carbon::createFromFormat('Ymd', substr($val, 0, 8), $defaultTimezone)->startOfDay()->utc();
            }

            if (str_ends_with($val, 'Z')) {
                return Carbon::createFromFormat('Ymd\THis\Z', $val, 'UTC')->utc();
            }

            $tz = $params['TZID'] ?? $defaultTimezone;
            try {
                return Carbon::createFromFormat('Ymd\THis', $val, $tz)->utc();
            } catch (\Throwable) {
                return Carbon::createFromFormat('Ymd\THis', $val, $defaultTimezone)->utc();
            }
        } catch (\Throwable) {
            return null;
        }
    }

    protected function unescapeIcalText(string $value): string
    {
        return trim(str_replace(
            ['\\n', '\\N', '\\,', '\\;', '\\\\'],
            ["\n", "\n", ',', ';', '\\'],
            $value
        ));
    }

    protected function extractMeetingUrl(string $haystack): ?string
    {
        $pattern = '#https?://(?:meet\.google\.com|teams\.live\.com|teams\.microsoft\.com|[a-z0-9.-]*zoom\.us|calendly\.com|cal\.com|whereby\.com)/[^\s<>"\')]+#i';
        if (preg_match($pattern, $haystack, $m)) {
            return rtrim($m[0], '.,;');
        }

        return null;
    }

    protected function extractXmlHref(string $xml, string $containerTag, string $baseUrl): ?string
    {
        $pattern = '#'.preg_quote($containerTag, '#').'[^>]*>\s*<[^:>]*:href[^>]*>([^<]+)</[^:>]*:href>#is';
        if (! preg_match($pattern, $xml, $m)) {
            return null;
        }

        $href = trim($m[1]);

        return str_starts_with($href, 'http') ? $href : $baseUrl.$href;
    }

    /**
     * @return array<int, string>
     */
    protected function extractCalendarCollectionUrls(string $xml, string $homeUrl, string $baseUrl): array
    {
        $urls = [];
        $homePath = rtrim((string) parse_url($homeUrl, PHP_URL_PATH), '/');

        if (! preg_match_all('#<[^:>]*:response[^>]*>(.*?)</[^:>]*:response>#is', $xml, $responses)) {
            return [];
        }

        foreach ($responses[1] as $respXml) {
            if (stripos($respXml, 'calendar') === false || stripos($respXml, 'schedule-') !== false) {
                continue;
            }

            if (! preg_match('#<[^:>]*:href[^>]*>([^<]+)</[^:>]*:href>#i', $respXml, $hm)) {
                continue;
            }

            $href = trim($hm[1]);
            if (rtrim($href, '/') === $homePath) {
                continue;
            }

            $urls[] = str_starts_with($href, 'http') ? $href : $baseUrl.$href;
        }

        return array_values(array_unique($urls));
    }

    /**
     * @param  array<int, string>  $headers
     * @return array{status: int, body: string, error: string}
     */
    protected function request(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        ?string $user = null,
        ?string $pass = null
    ): array {
        if ($this->httpClient !== null) {
            return ($this->httpClient)($method, $url, $headers, $body, $user, $pass);
        }

        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/xml; charset=utf-8'], $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
        ];

        if ($body !== '') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }

        if ($user !== null && $pass !== null) {
            $opts[CURLOPT_USERPWD] = $user.':'.$pass;
        }

        curl_setopt_array($ch, $opts);
        $response = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => $response,
            'error' => $error,
        ];
    }
}
