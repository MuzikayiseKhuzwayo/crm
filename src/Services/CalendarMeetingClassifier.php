<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\AlertDigestItem;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class CalendarMeetingClassifier
{
    public const FILTER_SETTINGS_KEY = 'calendar_precall_filter';

    public const DEFAULT_EXCLUDE_KEYWORDS = [
        'pool date',
        'gym',
        'workout',
        'dentist',
        'doctor',
        'flight',
        'birthday',
        'closing deadline',
        '1-week check',
        'personal',
        'holiday',
        'out of office',
        'ooo',
        'sleep',
    ];

    /**
     * Multi-platform video/conference URL patterns (not limited to Google Meet).
     */
    public const VIDEO_URL_PATTERN = '#https?://(?:meet\.google\.com|teams\.live\.com|teams\.microsoft\.com|[a-z0-9.-]*zoom\.us|[a-z0-9.-]*webex\.com|whereby\.com|meet\.jit\.si|gotomeet\.me|global\.gotomeeting\.com|riverside\.fm|meeting\.zoho\.[a-z.]+|meetings\.ringcentral\.com|bluejeans\.com|around\.co|calendly\.com|cal\.com)/[^\s<>"\')]+#i';

    private const IGNORED_ATTENDEE_PREFIXES = [
        'noreply@',
        'no-reply@',
        'donotreply@',
        'do-not-reply@',
        'calendar-notification@',
        'notifications@',
        'mailer-daemon@',
    ];

    /**
     * @return array{auto_arm: bool, require_meeting_link: bool, notify_non_calls: bool, use_llm_polish: bool, exclude_keywords: array<int, string>}
     */
    public function filterConfig(?int $teamId = null): array
    {
        $defaults = [
            'auto_arm' => false,
            'require_meeting_link' => false,
            'notify_non_calls' => true,
            'use_llm_polish' => false,
            'exclude_keywords' => self::DEFAULT_EXCLUDE_KEYWORDS,
        ];

        $table = (new Setting)->getTable();
        if (! Schema::hasTable($table)) {
            return $defaults;
        }

        $query = Setting::query()
            ->withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('name', self::FILTER_SETTINGS_KEY);

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $row = $query->first();
        if (! $row || ! is_string($row->value) || trim($row->value) === '') {
            return $defaults;
        }

        $decoded = json_decode($row->value, true);
        if (! is_array($decoded)) {
            return $defaults;
        }

        $keywords = is_array($decoded['exclude_keywords'] ?? null)
            ? array_values(array_filter(array_map(fn ($k) => mb_strtolower(trim((string) $k)), $decoded['exclude_keywords'])))
            : self::DEFAULT_EXCLUDE_KEYWORDS;

        return [
            'auto_arm' => (bool) ($decoded['auto_arm'] ?? false),
            'require_meeting_link' => (bool) ($decoded['require_meeting_link'] ?? false),
            'notify_non_calls' => (bool) ($decoded['notify_non_calls'] ?? true),
            'use_llm_polish' => (bool) ($decoded['use_llm_polish'] ?? false),
            'exclude_keywords' => $keywords,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function saveFilterConfig(array $config, ?int $teamId = null): void
    {
        $keywords = $config['exclude_keywords'] ?? self::DEFAULT_EXCLUDE_KEYWORDS;
        if (is_string($keywords)) {
            $keywords = preg_split('/[\r\n,]+/', $keywords) ?: [];
        }

        $normalized = [
            'auto_arm' => (bool) ($config['auto_arm'] ?? false),
            'require_meeting_link' => (bool) ($config['require_meeting_link'] ?? false),
            'notify_non_calls' => (bool) ($config['notify_non_calls'] ?? true),
            'use_llm_polish' => (bool) ($config['use_llm_polish'] ?? false),
            'exclude_keywords' => array_values(array_unique(array_filter(array_map(
                fn ($k) => mb_strtolower(trim((string) $k)),
                is_array($keywords) ? $keywords : []
            )))),
        ];

        $payload = json_encode($normalized);

        if ($teamId !== null) {
            Setting::query()
                ->withoutGlobalScope(BelongsToTeamsScope::class)
                ->updateOrCreate(
                    ['name' => self::FILTER_SETTINGS_KEY, 'team_id' => $teamId],
                    ['value' => $payload, 'label' => 'Calendar Pre-Call Filter']
                );
        } else {
            app(SettingService::class)->set(self::FILTER_SETTINGS_KEY, $payload, 'Calendar Pre-Call Filter');
        }
    }

    public function extractVideoUrl(string $haystack): ?string
    {
        if (preg_match(self::VIDEO_URL_PATTERN, $haystack, $m)) {
            return rtrim($m[0], '.,;)>]');
        }

        return null;
    }

    public function detectVideoPlatform(?string $url): ?string
    {
        $lower = strtolower(trim((string) $url));
        if ($lower === '') {
            return null;
        }

        return match (true) {
            str_contains($lower, 'meet.google.com') => 'Google Meet',
            str_contains($lower, 'teams.microsoft.com') || str_contains($lower, 'teams.live.com') => 'Microsoft Teams',
            str_contains($lower, 'zoom.us') => 'Zoom',
            str_contains($lower, 'webex.com') => 'Webex',
            str_contains($lower, 'whereby.com') => 'Whereby',
            str_contains($lower, 'meet.jit.si') => 'Jitsi Meet',
            str_contains($lower, 'gotomeet') => 'GoToMeeting',
            str_contains($lower, 'riverside.fm') => 'Riverside',
            str_contains($lower, 'zoho.') => 'Zoho Meeting',
            str_contains($lower, 'ringcentral.com') => 'RingCentral',
            str_contains($lower, 'bluejeans.com') => 'BlueJeans',
            str_contains($lower, 'calendly.com') => 'Calendly',
            str_contains($lower, 'cal.com') => 'Cal.com',
            default => 'Video Meeting',
        };
    }

    /**
     * @param  array<int, string>|null  $ownEmails
     * @return array<int, array{email: string, name: string}>
     */
    public function extractExternalAttendees(Meeting $meeting, ?array $ownEmails = null): array
    {
        $own = $ownEmails ?? $this->workspaceOwnEmails($meeting->team_id ? (int) $meeting->team_id : null);
        $ownSet = array_flip(array_map('strtolower', $own));

        if (! empty($meeting->calendar_account) && filter_var($meeting->calendar_account, FILTER_VALIDATE_EMAIL)) {
            $ownSet[strtolower((string) $meeting->calendar_account)] = true;
        }

        $raw = is_array($meeting->attendees) ? $meeting->attendees : [];
        $external = [];
        $seen = [];

        foreach ($raw as $entry) {
            $email = '';
            $name = '';
            if (is_array($entry)) {
                $email = strtolower(trim((string) ($entry['email'] ?? '')));
                $name = trim((string) ($entry['name'] ?? ''));
            } elseif (is_string($entry)) {
                $email = strtolower(trim($entry));
            }

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if (isset($ownSet[$email]) || isset($seen[$email])) {
                continue;
            }
            if (str_contains($email, 'resource.calendar.google.com') || str_contains($email, 'group.calendar.google.com')) {
                continue;
            }

            $isIgnored = false;
            foreach (self::IGNORED_ATTENDEE_PREFIXES as $prefix) {
                if (str_starts_with($email, $prefix)) {
                    $isIgnored = true;
                    break;
                }
            }
            if ($isIgnored) {
                continue;
            }

            $seen[$email] = true;
            $external[] = [
                'email' => $email,
                'name' => $name !== '' ? $name : ucfirst(explode('@', $email)[0]),
            ];
        }

        return $external;
    }

    /**
     * Classify a Meeting for pre-call warmup eligibility using link, attendee list, and meeting content.
     *
     * @param  array<int, string>|null  $ownEmails
     * @param  array<string, mixed>|null  $filterConfig
     * @return array{
     *     status: string,
     *     platform: ?string,
     *     meeting_url: string,
     *     external_attendees: array<int, array{email: string, name: string}>,
     *     reason: string,
     *     booking_id: ?int
     * }
     */
    public function classify(Meeting $meeting, ?array $ownEmails = null, ?array $filterConfig = null): array
    {
        $teamId = $meeting->team_id ? (int) $meeting->team_id : null;
        $config = $filterConfig ?? $this->filterConfig($teamId);

        $meetingUrl = trim((string) ($meeting->meeting_url ?: ''));
        if ($meetingUrl === '') {
            $meetingUrl = (string) ($this->extractVideoUrl(((string) $meeting->location)."\n".((string) $meeting->description)) ?? '');
        }
        $platform = $this->detectVideoPlatform($meetingUrl);
        $externalAttendees = $this->extractExternalAttendees($meeting, $ownEmails);

        $existingBooking = $this->findMatchingBooking($meeting, $externalAttendees);
        if ($existingBooking) {
            return [
                'status' => 'warmup_armed',
                'platform' => $platform,
                'meeting_url' => $meetingUrl,
                'external_attendees' => $externalAttendees,
                'reason' => 'Pre-call warmup armed ('.ucfirst((string) $existingBooking->status).')',
                'booking_id' => (int) $existingBooking->id,
            ];
        }

        $titleLower = mb_strtolower(trim((string) ($meeting->name ?? '')));
        $descLower = mb_strtolower(trim((string) ($meeting->description ?? '')));

        // Check exclusion keywords ONLY when there is no video meeting link —
        // confirmed meetings with an explicit Meet/Teams/Zoom/etc. link are never silently dropped by keyword.
        if ($meetingUrl === '') {
            foreach ($config['exclude_keywords'] as $kw) {
                if ($kw !== '' && (str_contains($titleLower, $kw) || str_contains($descLower, $kw))) {
                    return [
                        'status' => 'non_call_event',
                        'platform' => null,
                        'meeting_url' => '',
                        'external_attendees' => $externalAttendees,
                        'reason' => sprintf('Non-call event (matched "%s", no meeting link)', $kw),
                        'booking_id' => null,
                    ];
                }
            }
        }

        $hasExternal = $externalAttendees !== [];
        $hasLink = $meetingUrl !== '';

        if ($hasLink && $hasExternal) {
            return [
                'status' => 'warmup_eligible',
                'platform' => $platform,
                'meeting_url' => $meetingUrl,
                'external_attendees' => $externalAttendees,
                'reason' => sprintf('%s link + %d external attendee%s', $platform, count($externalAttendees), count($externalAttendees) === 1 ? '' : 's'),
                'booking_id' => null,
            ];
        }

        if ($hasLink) {
            return [
                'status' => 'warmup_eligible',
                'platform' => $platform,
                'meeting_url' => $meetingUrl,
                'external_attendees' => [],
                'reason' => sprintf('%s meeting link detected (add attendee email to arm)', $platform),
                'booking_id' => null,
            ];
        }

        if ($hasExternal && ! $config['require_meeting_link']) {
            return [
                'status' => 'warmup_eligible',
                'platform' => null,
                'meeting_url' => '',
                'external_attendees' => $externalAttendees,
                'reason' => sprintf('Confirmed external meeting (%d external attendee%s)', count($externalAttendees), count($externalAttendees) === 1 ? '' : 's'),
                'booking_id' => null,
            ];
        }

        return [
            'status' => 'non_call_event',
            'platform' => null,
            'meeting_url' => '',
            'external_attendees' => $externalAttendees,
            'reason' => $hasExternal
                ? 'External attendees present, but workspace requires a meeting link'
                : 'No external attendees or meeting link detected',
            'booking_id' => null,
        ];
    }

    /**
     * Build rich pre-call context from the meeting's title, description/agenda, attendees, and linked Lead.
     */
    public function buildMeetingContext(Meeting $meeting, array $externalAttendees = []): string
    {
        $parts = [];

        $title = trim((string) ($meeting->name ?? ''));
        if ($title !== '') {
            $parts[] = 'Meeting: '.$title;
        }

        if ($externalAttendees !== []) {
            $names = array_map(fn ($a) => $a['name'].' <'.$a['email'].'>', array_slice($externalAttendees, 0, 5));
            $parts[] = 'Attendees: '.implode(', ', $names);
        }

        $desc = trim((string) ($meeting->description ?? ''));
        if ($desc !== '') {
            $cleanDesc = trim((string) preg_replace('/\s+/', ' ', strip_tags($desc)));
            $parts[] = 'Agenda / Notes: '.mb_substr($cleanDesc, 0, 400);
        }

        if ($meeting->meetingable instanceof Lead) {
            $leadDesc = trim((string) ($meeting->meetingable->description ?? ''));
            if ($leadDesc !== '') {
                $parts[] = 'Lead Context: '.mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($leadDesc))), 0, 250);
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Record a deduplicated AlertDigestItem notification for a newly synced upcoming calendar event.
     */
    public function recordSyncNotification(Meeting $meeting, array $classification, ?int $userId = null): ?AlertDigestItem
    {
        $table = (new AlertDigestItem)->getTable();
        if (! Schema::hasTable($table)) {
            return null;
        }

        $teamId = $meeting->team_id ? (int) $meeting->team_id : null;
        $config = $this->filterConfig($teamId);

        if ($classification['status'] === 'non_call_event' && ! $config['notify_non_calls']) {
            return null;
        }
        if ($classification['status'] === 'warmup_armed') {
            return null;
        }

        $targetUserId = $userId ?: ($meeting->user_owner_id ? (int) $meeting->user_owner_id : 1);
        $isCall = $classification['status'] === 'warmup_eligible';
        $dedupeKey = ($isCall ? 'calendar_warmup:' : 'calendar_event:').($meeting->ical_uid ?: $meeting->id);

        $existing = AlertDigestItem::query()
            ->withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('dedupe_key', $dedupeKey)
            ->first();

        if ($existing) {
            return $existing;
        }

        $when = $meeting->start_at?->copy()->timezone(config('laravel-crm.calendar_sync.default_timezone', 'Africa/Johannesburg'))->format('D M j, H:i') ?? '';
        $attendeeSummary = $classification['external_attendees'] !== []
            ? implode(', ', array_map(fn ($a) => $a['email'], array_slice($classification['external_attendees'], 0, 3)))
            : 'No external attendees';

        return AlertDigestItem::create([
            'team_id' => $teamId,
            'user_id' => $targetUserId,
            'category' => $isCall ? AlertDigestItem::CATEGORY_MEETING : AlertDigestItem::CATEGORY_GENERAL,
            'severity' => $isCall ? AlertDigestItem::SEVERITY_WARNING : AlertDigestItem::SEVERITY_INFO,
            'title' => ($isCall ? 'Pre-call warmup ready: ' : 'New calendar event: ').mb_substr((string) ($meeting->name ?: 'Untitled'), 0, 210),
            'summary' => sprintf('%s · %s · %s', $when, $classification['reason'], $attendeeSummary),
            'action_url' => route('laravel-crm.calendar.index'),
            'action_label' => $isCall ? 'Arm Pre-Call Warmup' : 'View on Calendar',
            'dedupe_key' => $dedupeKey,
            'occurrences' => 1,
            'metadata_json' => [
                'meeting_id' => $meeting->id,
                'status' => $classification['status'],
                'platform' => $classification['platform'],
                'calendar_account' => $meeting->calendar_account,
            ],
            'occurred_at' => now(),
        ]);
    }

    /**
     * @return array<int, string>
     */
    public function workspaceOwnEmails(?int $teamId = null): array
    {
        $query = EmailAccount::withoutGlobalScopes()->where('is_active', true);
        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $emails = $query->pluck('from_email')->filter()->map(fn ($e) => strtolower(trim((string) $e)))->all();

        $ownerEmail = config('mail.from.address');
        if (is_string($ownerEmail) && filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            $emails[] = strtolower(trim($ownerEmail));
        }

        return array_values(array_unique($emails));
    }

    /**
     * @param  array<int, array{email: string, name: string}>  $externalAttendees
     */
    protected function findMatchingBooking(Meeting $meeting, array $externalAttendees): ?PreCallBooking
    {
        if (! Schema::hasTable((new PreCallBooking)->getTable()) || ! $meeting->start_at) {
            return null;
        }

        $windowStart = $meeting->start_at->copy()->subMinutes(15);
        $windowEnd = $meeting->start_at->copy()->addMinutes(15);

        $candidates = PreCallBooking::query()
            ->withoutGlobalScopes()
            ->where('status', '!=', PreCallBooking::STATUS_CANCELLED)
            ->whereBetween('meeting_at', [$windowStart, $windowEnd])
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $meetingEmails = array_map(fn ($a) => $a['email'], $externalAttendees);
        foreach ($candidates as $booking) {
            if ($meeting->meetingable instanceof Lead && (int) $booking->lead_id === (int) $meeting->meetingable->id) {
                return $booking;
            }
            $bookingEmails = array_map('strtolower', is_array($booking->attendee_emails) ? $booking->attendee_emails : []);
            if ($meetingEmails !== [] && array_intersect($meetingEmails, $bookingEmails) !== []) {
                return $booking;
            }
            if ($meeting->meeting_url && $booking->meeting_url && strcasecmp((string) $meeting->meeting_url, (string) $booking->meeting_url) === 0) {
                return $booking;
            }
        }

        return null;
    }
}
