<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class CalendarSyncService
{
    public const STORED_FEEDS_SETTING_KEY = 'calendar_ics_feeds';

    public const TIMEZONE_SETTING_KEY = 'calendar_sync_timezone';

    public const SKIP_ROUTINE_SETTING_KEY = 'calendar_sync_skip_routine';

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
        $teamFilter = isset($options['team_id']) && $options['team_id'] !== '' ? (int) $options['team_id'] : null;
        $ownerFilter = isset($options['owner_id']) && $options['owner_id'] !== '' ? (int) $options['owner_id'] : null;
        $defaultTimezone = (string) ($options['timezone'] ?? config('laravel-crm.calendar_sync.default_timezone', 'Africa/Johannesburg'));

        $windowStart = $nowUtc->copy()->subDays($daysBack)->startOfDay();
        $windowEnd = $nowUtc->copy()->addDays($daysAhead)->endOfDay();

        $stats = [
            'accounts_processed' => 0,
            'ics_feeds_processed' => 0,
            'fetched' => 0,
            'created' => 0,
            'updated' => 0,
            'linked' => 0,
            'credentials_aggregated' => 0,
            'cancelled' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        $resolver = app(ContactIdentityResolver::class);
        $indexCache = [];
        $getIndex = function (?int $tid) use (&$indexCache, $resolver): array {
            $key = $tid ?? 0;
            if (! isset($indexCache[$key])) {
                $indexCache[$key] = $resolver->buildIndex($tid);
            }

            return $indexCache[$key];
        };
        $contactIndex = $getIndex($teamFilter);

        // 1. CalDAV sync across active EmailAccounts (deduplicated per team + mailbox;
        //    Resend/API accounts store Private Email mailbox creds under imap_username/imap_password)
        $accounts = $this->resolveCalDavAccounts($accountFilter, $teamFilter);
        $accountsByMailbox = [];
        foreach ($accounts as $account) {
            $caldavBase = $this->resolveCalDavBaseUrl($account);
            if ($caldavBase === null) {
                continue;
            }

            $creds = $this->decodeCredentials($account);
            $username = (string) ($creds['caldav_username'] ?? $creds['imap_username'] ?? $creds['username'] ?? $account->from_email);
            $password = (string) ($creds['caldav_password'] ?? $creds['imap_password'] ?? $creds['password'] ?? '');

            if ($username === '' || $password === '') {
                continue;
            }

            $priority = ! empty($creds['caldav_password']) ? 0 : (! empty($creds['imap_password']) ? 1 : 2);
            $mailboxKey = ($account->team_id ? (int) $account->team_id : 0).'|'.strtolower((string) $account->from_email);
            $accountsByMailbox[$mailboxKey][] = [
                'account' => $account,
                'caldavBase' => $caldavBase,
                'username' => $username,
                'password' => $password,
                'priority' => $priority,
            ];
        }

        foreach ($accountsByMailbox as $candidates) {
            usort($candidates, fn (array $a, array $b) => $a['priority'] <=> $b['priority']);

            $stats['accounts_processed']++;
            $lastError = null;
            $synced = false;

            foreach ($candidates as $candidate) {
                $account = $candidate['account'];
                try {
                    $events = $this->fetchCalDavEvents(
                        $candidate['caldavBase'],
                        $candidate['username'],
                        $candidate['password'],
                        $windowStart,
                        $windowEnd,
                        $defaultTimezone
                    );
                    $this->ingestEvents(
                        events: $events,
                        source: 'caldav',
                        accountLabel: strtolower((string) $account->from_email),
                        teamId: $account->team_id ? (int) $account->team_id : $teamFilter,
                        ownerId: $account->user_owner_id ? (int) $account->user_owner_id : $ownerFilter,
                        windowStart: $windowStart,
                        windowEnd: $windowEnd,
                        skipRoutine: $skipRoutine,
                        dryRun: $dryRun,
                        contactIndex: $contactIndex,
                        stats: $stats,
                        nowUtc: $nowUtc
                    );
                    $synced = true;
                    break;
                } catch (\Throwable $e) {
                    $lastError = sprintf('[%s] CalDAV sync failed: %s', $account->from_email, $e->getMessage());
                }
            }

            if (! $synced && $lastError !== null) {
                $stats['errors'][] = $lastError;
            }
        }

        // 2. ICS feed sync (per-tenant DB feeds + global .env feeds + CLI --ics feeds)
        $icsFeeds = $this->resolveIcsFeeds($options['ics'] ?? null, $accountFilter, $teamFilter);
        $feedStatuses = [];

        foreach ($icsFeeds as $feed) {
            $stats['ics_feeds_processed']++;

            try {
                $res = $this->request('GET', $feed['url']);
                if ($res['status'] < 200 || $res['status'] >= 300) {
                    $err = sprintf('HTTP %d: %s', $res['status'], $res['error'] ?: 'non-2xx response');
                    $stats['errors'][] = sprintf('[%s] ICS fetch failed (%s)', $feed['label'], $err);
                    if (! empty($feed['feed_id'])) {
                        $feedStatuses[$feed['team_id'] ?? 0][$feed['feed_id']] = [
                            'last_synced_at' => $nowUtc->toIso8601String(),
                            'last_error' => $err,
                        ];
                    }

                    continue;
                }

                $events = $this->parseIcsEvents($res['body'], $defaultTimezone);
                $this->ingestEvents(
                    events: $events,
                    source: $feed['source'],
                    accountLabel: $feed['label'],
                    teamId: $feed['team_id'] ?? $teamFilter,
                    ownerId: $ownerFilter,
                    windowStart: $windowStart,
                    windowEnd: $windowEnd,
                    skipRoutine: $skipRoutine,
                    dryRun: $dryRun,
                    contactIndex: $contactIndex,
                    stats: $stats,
                    nowUtc: $nowUtc
                );

                if (! empty($feed['feed_id'])) {
                    $feedStatuses[$feed['team_id'] ?? 0][$feed['feed_id']] = [
                        'last_synced_at' => $nowUtc->toIso8601String(),
                        'last_error' => null,
                    ];
                }
            } catch (\Throwable $e) {
                $stats['errors'][] = sprintf('[%s] ICS sync failed: %s', $feed['label'], $e->getMessage());
                if (! empty($feed['feed_id'])) {
                    $feedStatuses[$feed['team_id'] ?? 0][$feed['feed_id']] = [
                        'last_synced_at' => $nowUtc->toIso8601String(),
                        'last_error' => $e->getMessage(),
                    ];
                }
            }
        }

        if (! $dryRun && $feedStatuses !== []) {
            $this->persistFeedSyncStatuses($feedStatuses);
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
            $attendeeNames = [];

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
                            if (! empty($params['CN']) && ! isset($attendeeNames[$email])) {
                                $attendeeNames[$email] = trim($params['CN']);
                            }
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
                'attendee_names' => $attendeeNames,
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
        $resolver = app(ContactIdentityResolver::class);
        $ownContext = $resolver->workspaceOwnContext($teamId, $accountLabel);
        $resolvedIndex = $teamId !== null ? $resolver->buildIndex($teamId) : $contactIndex;

        foreach ($events as $event) {
            /** @var Carbon $startAt */
            $startAt = $event['start_at'];
            if ($startAt->lt($windowStart) || $startAt->gt($windowEnd)) {
                continue;
            }

            $stats['fetched']++;

            $externalAttendees = array_values(array_filter(
                $event['attendees'],
                fn (string $email) => ! $resolver->isOwnOrIgnoredEmail($email, $ownContext)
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

            $signals = $resolver->extractMeetingSignals($event, $ownContext, $teamId, $accountLabel);
            $linked = $resolver->resolveFromSignals($signals, $resolvedIndex, $ownContext);
            if ($linked !== null) {
                $stats['linked']++;
                if (! $dryRun) {
                    $agg = $resolver->aggregateCredentials($linked, $signals, $teamId);
                    if ($agg['emails_added'] !== [] || $agg['linkedin_updated']) {
                        $stats['credentials_aggregated'] = ($stats['credentials_aggregated'] ?? 0) + 1;
                    }
                }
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

            if ($linked !== null && ! ($existing && $existing->meetingable_manually_linked_at !== null)) {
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
                    $createdMeeting = Meeting::create(array_merge($payload, [
                        'external_id' => Uuid::uuid4()->toString(),
                        'team_id' => $teamId,
                        'user_owner_id' => $ownerId,
                        'user_assigned_id' => $ownerId,
                        'user_created_id' => $ownerId,
                    ]));

                    if ($createdMeeting->start_at && $createdMeeting->start_at->greaterThan($nowUtc)) {
                        try {
                            $classifier = app(CalendarMeetingClassifier::class);
                            $filterCfg = $classifier->filterConfig($teamId);
                            $classification = $classifier->classify($createdMeeting, null, $filterCfg);

                            if (
                                $filterCfg['auto_arm']
                                && $classification['status'] === 'warmup_eligible'
                                && $classification['external_attendees'] !== []
                                && $classification['meeting_url'] !== ''
                            ) {
                                app(PreCallSequenceService::class)->bookCallFromMeeting($createdMeeting, [
                                    'use_llm_polish' => $filterCfg['use_llm_polish'],
                                    'user_id' => $ownerId,
                                ], $nowUtc);
                            } else {
                                $classifier->recordSyncNotification($createdMeeting, $classification, $ownerId);
                            }
                        } catch (\Throwable) {
                            // Never fail calendar ingestion if notification or auto-arm encounters an edge case
                        }
                    }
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
    protected function resolveCalDavAccounts(?string $accountFilter, ?int $teamFilter = null)
    {
        $query = EmailAccount::withoutGlobalScopes()->where('is_active', true);

        if ($teamFilter !== null) {
            $query->where('team_id', $teamFilter);
        }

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
     * Test connectivity and parseability of an ICS feed URL before saving.
     *
     * @return array{ok: bool, status: int, calendar_name: ?string, event_count: int, error: ?string}
     */
    public function testIcsFeed(string $url, string $defaultTimezone = 'Africa/Johannesburg'): array
    {
        $url = trim($url);
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return [
                'ok' => false,
                'status' => 0,
                'calendar_name' => null,
                'event_count' => 0,
                'error' => 'Please enter a valid http:// or https:// iCal (.ics) URL.',
            ];
        }

        $res = $this->request('GET', $url);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            $hint = '';
            if ($res['status'] === 404 && str_contains(strtolower($url), 'calendar.google.com') && str_contains($url, '/public/')) {
                $hint = ' Use Google Calendar\'s "Secret address in iCal format" (/private-.../basic.ics) instead of the public URL.';
            }

            return [
                'ok' => false,
                'status' => $res['status'],
                'calendar_name' => null,
                'event_count' => 0,
                'error' => sprintf('Feed returned HTTP %d.%s', $res['status'], $hint ?: ($res['error'] ? ' '.$res['error'] : '')),
            ];
        }

        if (! str_contains($res['body'], 'BEGIN:VCALENDAR')) {
            return [
                'ok' => false,
                'status' => $res['status'],
                'calendar_name' => null,
                'event_count' => 0,
                'error' => 'The URL did not return a valid iCalendar (VCALENDAR) feed.',
            ];
        }

        $calendarName = null;
        if (preg_match('/^X-WR-CALNAME(?:;[^:]+)?:(.+)$/mi', $res['body'], $m)) {
            $calendarName = trim($m[1]);
        }

        $events = $this->parseIcsEvents($res['body'], $defaultTimezone);

        return [
            'ok' => true,
            'status' => $res['status'],
            'calendar_name' => $calendarName,
            'event_count' => count($events),
            'error' => null,
        ];
    }

    /**
     * Read encrypted per-team ICS feeds stored in crm_settings.
     *
     * @return array<int, array{id: string, label: string, url: string, source: string, enabled: bool, team_id: ?int, last_synced_at: ?string, last_error: ?string}>
     */
    public function storedTeamFeeds(?int $teamId = null): array
    {
        $table = (new Setting)->getTable();
        if (! Schema::hasTable($table)) {
            return [];
        }

        $query = Setting::query()
            ->withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('name', self::STORED_FEEDS_SETTING_KEY);

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $feeds = [];
        foreach ($query->get() as $row) {
            $raw = $this->decryptSettingValue($row->value);
            if ($raw === null || trim($raw) === '') {
                continue;
            }

            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                continue;
            }

            $rowTeamId = $row->team_id ? (int) $row->team_id : null;

            foreach ($decoded as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $url = trim((string) ($item['url'] ?? ''));
                if ($url === '' || ! str_starts_with($url, 'http')) {
                    continue;
                }

                $label = trim((string) ($item['label'] ?? ''));
                if ($label === '') {
                    $label = $this->deriveIcsLabel($url);
                }

                $feeds[] = [
                    'id' => (string) ($item['id'] ?? Uuid::uuid4()->toString()),
                    'label' => $label,
                    'url' => $url,
                    'source' => (string) ($item['source'] ?? $this->detectIcsSource($url)),
                    'enabled' => (bool) ($item['enabled'] ?? true),
                    'team_id' => $rowTeamId,
                    'last_synced_at' => isset($item['last_synced_at']) ? (string) $item['last_synced_at'] : null,
                    'last_error' => isset($item['last_error']) ? (string) $item['last_error'] : null,
                ];
            }
        }

        return $feeds;
    }

    /**
     * Save encrypted ICS feeds for a team (or current tenant when null).
     *
     * @param  array<int, array<string, mixed>>  $feeds
     */
    public function saveTeamFeeds(array $feeds, ?int $teamId = null): void
    {
        $normalized = [];
        foreach ($feeds as $item) {
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '' || ! str_starts_with($url, 'http')) {
                continue;
            }

            $label = trim((string) ($item['label'] ?? ''));
            if ($label === '') {
                $label = $this->deriveIcsLabel($url);
            }

            $normalized[] = [
                'id' => (string) ($item['id'] ?? Uuid::uuid4()->toString()),
                'label' => $label,
                'url' => $url,
                'source' => $this->detectIcsSource($url),
                'enabled' => (bool) ($item['enabled'] ?? true),
                'last_synced_at' => $item['last_synced_at'] ?? null,
                'last_error' => $item['last_error'] ?? null,
            ];
        }

        $encrypted = SettingService::ENCRYPTED_PREFIX.Crypt::encryptString(json_encode($normalized));

        if ($teamId !== null) {
            Setting::query()
                ->withoutGlobalScope(BelongsToTeamsScope::class)
                ->updateOrCreate(
                    ['name' => self::STORED_FEEDS_SETTING_KEY, 'team_id' => $teamId],
                    ['value' => $encrypted, 'label' => 'Calendar ICS Feeds']
                );
        } else {
            app(SettingService::class)->set(self::STORED_FEEDS_SETTING_KEY, $encrypted, 'Calendar ICS Feeds');
        }
    }

    public function detectIcsSource(string $url): string
    {
        $lower = strtolower($url);
        if (str_contains($lower, 'calendar.google.com')) {
            return 'google_ics';
        }
        if (str_contains($lower, 'icloud.com')) {
            return 'icloud_ics';
        }
        if (str_contains($lower, 'outlook.live.com') || str_contains($lower, 'outlook.office365.com')) {
            return 'outlook_ics';
        }

        return 'ics';
    }

    public function maskIcsUrl(string $url): string
    {
        $masked = preg_replace('#/private-[^/]+/#i', '/private-••••••••/', $url) ?? $url;
        if ($masked !== $url) {
            return $masked;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return '••••••••';
        }

        $path = (string) ($parts['path'] ?? '');
        $suffix = mb_strlen($path) > 12 ? '…'.mb_substr($path, -12) : $path;

        return ($parts['scheme'] ?? 'https').'://'.$parts['host'].'/'.$suffix;
    }

    protected function decryptSettingValue(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        if (str_starts_with($value, SettingService::ENCRYPTED_PREFIX)) {
            try {
                return Crypt::decryptString(substr($value, strlen(SettingService::ENCRYPTED_PREFIX)));
            } catch (DecryptException) {
                return null;
            }
        }

        return $value;
    }

    /**
     * @param  array<int, array<string, array{last_synced_at: string, last_error: ?string}>>  $statusesByTeam
     */
    protected function persistFeedSyncStatuses(array $statusesByTeam): void
    {
        foreach ($statusesByTeam as $teamKey => $byId) {
            $teamId = $teamKey > 0 ? (int) $teamKey : null;
            $feeds = $this->storedTeamFeeds($teamId);
            if ($feeds === []) {
                continue;
            }

            $changed = false;
            foreach ($feeds as &$feed) {
                $fid = $feed['id'];
                if (isset($byId[$fid])) {
                    $feed['last_synced_at'] = $byId[$fid]['last_synced_at'];
                    $feed['last_error'] = $byId[$fid]['last_error'];
                    $changed = true;
                }
            }
            unset($feed);

            if ($changed) {
                $this->saveTeamFeeds($feeds, $teamId);
            }
        }
    }

    /**
     * @return array<int, array{label: string, url: string, source: string, team_id: ?int, feed_id: ?string}>
     */
    protected function resolveIcsFeeds(mixed $optionFeeds, ?string $accountFilter, ?int $teamFilter = null): array
    {
        $feeds = [];
        $seen = [];

        // 1. Per-tenant stored ICS feeds from crm_settings
        foreach ($this->storedTeamFeeds($teamFilter) as $stored) {
            if (! $stored['enabled']) {
                continue;
            }

            if ($accountFilter !== null && strcasecmp($stored['label'], $accountFilter) !== 0) {
                continue;
            }

            $dedupeKey = ($stored['team_id'] ?? 0).'|'.$stored['url'];
            $seen[$dedupeKey] = true;

            $feeds[] = [
                'label' => $stored['label'],
                'url' => $stored['url'],
                'source' => $stored['source'],
                'team_id' => $stored['team_id'],
                'feed_id' => $stored['id'],
            ];
        }

        // 2. Global .env feeds + CLI --ics feeds
        $rawItems = [];

        if ($teamFilter === null) {
            $configured = config('laravel-crm.calendar_sync.ics_feeds', '');
            if (is_array($configured)) {
                $rawItems = array_merge($rawItems, $configured);
            } elseif (is_string($configured) && trim($configured) !== '') {
                $rawItems = array_merge($rawItems, preg_split('/\s*,\s*/', trim($configured)) ?: []);
            }
        }

        if (is_array($optionFeeds)) {
            $rawItems = array_merge($rawItems, $optionFeeds);
        } elseif (is_string($optionFeeds) && trim($optionFeeds) !== '') {
            $rawItems[] = trim($optionFeeds);
        }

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

            $dedupeKey = ($teamFilter ?? 0).'|'.$url;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $feeds[] = [
                'label' => $label,
                'url' => $url,
                'source' => $this->detectIcsSource($url),
                'team_id' => $teamFilter,
                'feed_id' => null,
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
     * Retroactively re-match existing synced meetings against canonical CRM Leads/People,
     * aggregate newly discovered credentials, and optionally create leads for unmatched business meetings.
     *
     * @return array{scanned: int, matched: int, updated: int, credentials_aggregated: int, leads_created: int, still_unmatched: int, details: array<int, array<string, mixed>>}
     */
    public function rematchMeetings(?int $teamId = null, bool $createMissing = false, bool $dryRun = false): array
    {
        $resolver = app(ContactIdentityResolver::class);
        $classifier = app(CalendarMeetingClassifier::class);

        $meetings = Meeting::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->orderByDesc('start_at')
            ->get();

        $indexByTeam = [];
        $ownByTeam = [];

        $stats = [
            'scanned' => $meetings->count(),
            'matched' => 0,
            'updated' => 0,
            'credentials_aggregated' => 0,
            'leads_created' => 0,
            'still_unmatched' => 0,
            'details' => [],
        ];

        foreach ($meetings as $meeting) {
            if ($meeting->meetingable_manually_linked_at !== null) {
                $stats['details'][] = [
                    'meeting_id' => (int) $meeting->id,
                    'name' => (string) $meeting->name,
                    'status' => 'locked_manual',
                    'target' => $meeting->meetingable_type && $meeting->meetingable_id
                        ? class_basename($meeting->meetingable_type).'#'.$meeting->meetingable_id
                        : null,
                    'matched_by' => 'manual_link',
                    'emails_added' => [],
                    'linkedin_updated' => false,
                ];

                continue;
            }

            $mTeamId = $meeting->team_id ? (int) $meeting->team_id : $teamId;
            $teamKey = $mTeamId ?? 0;
            if (! isset($indexByTeam[$teamKey])) {
                $indexByTeam[$teamKey] = $resolver->buildIndex($mTeamId);
                $ownByTeam[$teamKey] = $resolver->workspaceOwnContext($mTeamId);
            }

            $own = $ownByTeam[$teamKey];
            if (! empty($meeting->calendar_account) && filter_var($meeting->calendar_account, FILTER_VALIDATE_EMAIL)) {
                $own['emails'][strtolower((string) $meeting->calendar_account)] = true;
            }

            $signals = $resolver->extractMeetingSignals($meeting, $own, $mTeamId, $meeting->calendar_account);
            $match = $resolver->resolveFromSignals($signals, $indexByTeam[$teamKey], $own);

            if ($match !== null) {
                $stats['matched']++;
                $needsUpdate = $meeting->meetingable_type !== $match['type']
                    || (int) $meeting->meetingable_id !== (int) $match['id'];

                if ($needsUpdate) {
                    if (! $dryRun) {
                        $meeting->forceFill([
                            'meetingable_type' => $match['type'],
                            'meetingable_id' => $match['id'],
                        ])->saveQuietly();
                    }
                    $stats['updated']++;
                }

                $agg = ['emails_added' => [], 'linkedin_updated' => false];
                if (! $dryRun) {
                    $agg = $resolver->aggregateCredentials($match, $signals, $mTeamId);
                    if ($agg['emails_added'] !== [] || $agg['linkedin_updated']) {
                        $stats['credentials_aggregated']++;
                    }
                }

                $stats['details'][] = [
                    'meeting_id' => (int) $meeting->id,
                    'name' => (string) $meeting->name,
                    'status' => $needsUpdate ? 'relinked' : 'confirmed',
                    'target' => class_basename($match['type']).'#'.$match['id'],
                    'matched_by' => $match['matched_by'],
                    'emails_added' => $agg['emails_added'],
                    'linkedin_updated' => $agg['linkedin_updated'],
                ];

                continue;
            }

            // No existing CRM match: optionally create a clean Lead+Person for genuine external business meetings
            $classification = $classifier->classify($meeting);
            $hasActionableSignal = $signals['emails'] !== [] || $signals['linkedin_urls'] !== [];
            $isGroupBriefing = count($signals['emails']) > 5;

            if ($createMissing && $hasActionableSignal && ! $isGroupBriefing && $classification['status'] !== 'non_call_event') {
                if (! $dryRun) {
                    $lead = $resolver->createLeadForMeeting($meeting, $signals, $meeting->user_owner_id ? (int) $meeting->user_owner_id : null);
                    $meeting->forceFill([
                        'meetingable_type' => Lead::class,
                        'meetingable_id' => $lead->id,
                    ])->saveQuietly();
                    // Refresh team index so subsequent meetings with same person match this newly created lead
                    $indexByTeam[$teamKey] = $resolver->buildIndex($mTeamId);

                    $stats['details'][] = [
                        'meeting_id' => (int) $meeting->id,
                        'name' => (string) $meeting->name,
                        'status' => 'created_lead',
                        'target' => 'Lead#'.$lead->id,
                        'matched_by' => 'auto_created',
                        'emails_added' => $signals['emails'],
                        'linkedin_updated' => $signals['linkedin_urls'] !== [],
                    ];
                } else {
                    $stats['details'][] = [
                        'meeting_id' => (int) $meeting->id,
                        'name' => (string) $meeting->name,
                        'status' => 'would_create_lead',
                        'target' => null,
                        'matched_by' => 'dry_run',
                        'emails_added' => $signals['emails'],
                        'linkedin_updated' => $signals['linkedin_urls'] !== [],
                    ];
                }
                $stats['leads_created']++;

                continue;
            }

            $stats['still_unmatched']++;
            $stats['details'][] = [
                'meeting_id' => (int) $meeting->id,
                'name' => (string) $meeting->name,
                'status' => 'unmatched',
                'target' => null,
                'matched_by' => $classification['status'],
                'emails_added' => [],
                'linkedin_updated' => false,
            ];
        }

        return $stats;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildContactIndex(): array
    {
        return app(ContactIdentityResolver::class)->buildIndex();
    }

    /**
     * @param  array<int, string>  $externalAttendees
     * @param  array<string, mixed>  $contactIndex
     * @return array{type: string, id: int}|null
     */
    protected function matchCrmEntity(array $externalAttendees, array $contactIndex): ?array
    {
        $resolver = app(ContactIdentityResolver::class);
        $signals = [
            'emails' => $externalAttendees,
            'domains' => array_values(array_unique(array_filter(array_map(function (string $email) {
                $parts = explode('@', $email);

                return count($parts) === 2 && ! in_array($parts[1], ContactIdentityResolver::FREEMAIL_DOMAINS, true) ? $parts[1] : null;
            }, $externalAttendees)))),
            'linkedin_urls' => [],
            'linkedin_slugs' => [],
            'candidate_names' => [],
            'title' => '',
            'description' => '',
        ];

        $match = $resolver->resolveFromSignals($signals, $contactIndex);

        return $match ? ['type' => $match['type'], 'id' => $match['id']] : null;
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
        return app(CalendarMeetingClassifier::class)->extractVideoUrl($haystack);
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
