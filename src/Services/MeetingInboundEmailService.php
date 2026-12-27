<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Carbon;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Setting;

class MeetingInboundEmailService
{
    public const TOKEN_SETTING_KEY = 'meeting_ingest_token';

    public const ROTATED_AT_SETTING_KEY = 'meeting_ingest_rotated_at';

    /**
     * Sender/bot email fragments ignored during attendee-to-Lead matching.
     *
     * @var list<string>
     */
    private const IGNORED_EMAIL_PATTERNS = [
        'noreply@',
        'no-reply@',
        'donotreply@',
        'do-not-reply@',
        'meetings-noreply@',
        'gemini-notes@',
        'calendar-notification@',
        'notifications@',
        'mailer-daemon@',
        'postmaster@',
        'fred@fireflies.ai',
        'notetaker@',
        'assistant@read.ai',
        'notes@granola.ai',
        'notes@granola.so',
        'summary@fathom.video',
        'support@otter.ai',
    ];

    public function __construct(
        protected MeetingPerformanceService $performanceService,
        protected SettingService $settings,
    ) {}

    /**
     * Return (or lazily generate) the per-team inbound meeting notes email config.
     *
     * @return array{token: string, ingest_email: string, domain: string, local_prefix: string, rotated_at: ?string, setup_guides: array<string, array<string, mixed>>}
     */
    public function getOrCreateTeamConfig(?int $teamId): array
    {
        $row = $this->findTokenSetting($teamId);

        if (! $row || trim((string) $row->value) === '') {
            return $this->rotateTeamToken($teamId);
        }

        $rotatedAtRow = $this->findTeamSetting($teamId, self::ROTATED_AT_SETTING_KEY);
        $token = trim((string) $row->value);

        return $this->formatConfigResponse(
            token: $token,
            rotatedAt: $rotatedAtRow ? trim((string) $rotatedAtRow->value) : $row->updated_at?->utc()->toIso8601String(),
        );
    }

    /**
     * Rotate the team's ingest alias token immediately (invalidating the previous alias).
     *
     * @return array{token: string, ingest_email: string, domain: string, local_prefix: string, rotated_at: string, setup_guides: array<string, array<string, mixed>>}
     */
    public function rotateTeamToken(?int $teamId): array
    {
        $token = $this->generateUniqueToken();
        $rotatedAt = now()->utc()->toIso8601String();

        $this->upsertTeamSetting($teamId, self::TOKEN_SETTING_KEY, $token, 'Meeting Notes Ingest Token');
        $this->upsertTeamSetting($teamId, self::ROTATED_AT_SETTING_KEY, $rotatedAt, 'Meeting Notes Ingest Token Rotated At');

        $this->settings->forgetCache();

        return $this->formatConfigResponse($token, $rotatedAt);
    }

    /**
     * Resolve a tenant team_id from a recipient address such as:
     *   notes+<token>@ingest.techfusion-alchemy.xyz
     *   "Alchemy Notes" <notes+<token>@ingest.techfusion-alchemy.xyz>
     *
     * @return array{team_id: ?int, token: string, setting_id: int}|null
     */
    public function resolveTeamByRecipient(string $recipient): ?array
    {
        $token = $this->extractTokenFromRecipient($recipient);
        if ($token === null) {
            return null;
        }

        $setting = Setting::withoutGlobalScopes()
            ->where('name', self::TOKEN_SETTING_KEY)
            ->whereNull('user_id')
            ->where('value', $token)
            ->first();

        if (! $setting) {
            return null;
        }

        return [
            'team_id' => $setting->team_id !== null ? (int) $setting->team_id : null,
            'token' => $token,
            'setting_id' => (int) $setting->id,
        ];
    }

    /**
     * Extract the plus-address token from a recipient string.
     */
    public function extractTokenFromRecipient(string $recipient): ?string
    {
        $trimmed = trim($recipient);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/<([^>]+)>/', $trimmed, $m)) {
            $address = trim($m[1]);
        } else {
            $address = $trimmed;
        }

        $address = mb_strtolower($address);
        if (! str_contains($address, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $address, 2);
        $configuredDomain = mb_strtolower(trim((string) config('laravel-crm.meeting_ingest.domain', 'ingest.techfusion-alchemy.xyz')));
        $configuredPrefix = mb_strtolower(trim((string) config('laravel-crm.meeting_ingest.local_prefix', 'notes')));

        if ($configuredDomain !== '' && $domain !== $configuredDomain) {
            return null;
        }

        if (! str_contains($local, '+')) {
            return null;
        }

        [$prefix, $token] = explode('+', $local, 2);
        if ($configuredPrefix !== '' && $prefix !== $configuredPrefix) {
            return null;
        }

        $token = trim($token);
        if (! preg_match('/^[a-f0-9]{16,64}$/', $token)) {
            return null;
        }

        return $token;
    }

    /**
     * Auto-detect the upstream notetaker provider from sender, subject, and body content.
     */
    public function detectNotetakerFormat(string $from, string $subject, string $body): string
    {
        $fromLower = mb_strtolower($from);
        $subjectLower = mb_strtolower($subject);
        $bodyLower = mb_strtolower($body);

        if (
            str_contains($fromLower, 'meetings-noreply@google.com')
            || str_contains($fromLower, 'gemini-notes@google.com')
            || str_contains($subjectLower, 'notes by gemini')
            || (str_starts_with(ltrim($subjectLower), 'notes:') && (str_contains($bodyLower, 'gemini') || str_contains($bodyLower, '### **summary**')))
            || str_contains($bodyLower, 'notes by gemini')
            || (str_contains($bodyLower, '### **summary**') && str_contains($bodyLower, '### **next steps**'))
        ) {
            return MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI;
        }

        if (str_contains($fromLower, 'fathom.video') || str_contains($bodyLower, 'fathom.video/calls/')) {
            return MeetingOutcome::PROVIDER_FATHOM;
        }

        if (str_contains($fromLower, 'fireflies.ai') || str_contains($bodyLower, 'app.fireflies.ai')) {
            return MeetingOutcome::PROVIDER_FIREFLIES;
        }

        if (str_contains($fromLower, 'otter.ai') || str_contains($bodyLower, 'otter.ai/u/')) {
            return MeetingOutcome::PROVIDER_OTTER;
        }

        if (str_contains($fromLower, 'granola.ai') || str_contains($fromLower, 'granola.so') || str_contains($bodyLower, 'notes.granola.ai')) {
            return MeetingOutcome::PROVIDER_GRANOLA;
        }

        if (str_contains($fromLower, 'read.ai') || str_contains($bodyLower, 'app.read.ai')) {
            return MeetingOutcome::PROVIDER_READ_AI;
        }

        if (str_contains($fromLower, 'zoom.us') || str_contains($subjectLower, 'zoom ai companion') || str_contains($bodyLower, 'ai companion for zoom')) {
            return MeetingOutcome::PROVIDER_ZOOM;
        }

        if (str_contains($fromLower, 'teams.mail.microsoft') || str_contains($subjectLower, 'meeting recap')) {
            return MeetingOutcome::PROVIDER_TEAMS;
        }

        return MeetingOutcome::PROVIDER_EMAIL_FORWARD;
    }

    /**
     * Ingest a verified inbound meeting-notes email for a resolved tenant.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     outcome: MeetingOutcome,
     *     duplicate: bool,
     *     detected_provider: string,
     *     matched_booking_id: ?int,
     *     matched_lead_id: ?int,
     *     diagnostics: array<string, mixed>,
     *     tasks_created: int
     * }
     */
    public function ingestInboundEmail(?int $teamId, array $payload): array
    {
        $from = trim((string) ($payload['from'] ?? ''));
        $subject = trim((string) ($payload['subject'] ?? ''));
        $rawBody = $this->extractBestBody($payload);
        $detectedProvider = $this->detectNotetakerFormat($from, $subject, $rawBody);

        $meetingAt = ! empty($payload['received_at'])
            ? Carbon::parse((string) $payload['received_at'])
            : now();

        $externalDocId = $this->buildDeterministicDocId($teamId, $payload, $rawBody);

        $existingQuery = MeetingOutcome::withoutGlobalScopes()
            ->where('source_provider', MeetingOutcome::PROVIDER_EMAIL_FORWARD)
            ->where('external_doc_id', $externalDocId);

        if ($teamId !== null) {
            $existingQuery->where('team_id', $teamId);
        } else {
            $existingQuery->whereNull('team_id');
        }

        $existing = $existingQuery->first();
        if ($existing) {
            $canonical = is_array($existing->canonical_artifact) ? $existing->canonical_artifact : [];

            return [
                'outcome' => $existing,
                'duplicate' => true,
                'detected_provider' => (string) ($canonical['detected_provider'] ?? $detectedProvider),
                'matched_booking_id' => $existing->pre_call_booking_id ? (int) $existing->pre_call_booking_id : null,
                'matched_lead_id' => $existing->lead_id ? (int) $existing->lead_id : null,
                'diagnostics' => is_array($canonical['diagnostics'] ?? null) ? $canonical['diagnostics'] : [],
                'tasks_created' => 0,
            ];
        }

        $candidateEmails = $this->extractCandidateAttendeeEmails($payload, $rawBody);
        $matched = $this->matchBookingAndLead($teamId, $candidateEmails, $meetingAt);

        $cleanTitle = $this->cleanSubjectTitle($subject);

        $artifactPayload = [
            'team_id' => $teamId,
            'pre_call_booking_id' => $matched['pre_call_booking_id'],
            'lead_id' => $matched['lead_id'],
            'user_owner_id' => $matched['user_owner_id'],
            'title' => $cleanTitle !== '' ? $cleanTitle : null,
            'meeting_at' => $meetingAt->copy()->utc()->toIso8601String(),
            'external_doc_id' => $externalDocId,
            'external_doc_url' => ! empty($payload['external_doc_url']) ? trim((string) $payload['external_doc_url']) : null,
            'raw_markdown' => $rawBody,
            'detected_provider' => $detectedProvider,
            'attendee_emails' => $candidateEmails,
            'create_tasks' => (bool) ($payload['create_tasks'] ?? false),
        ];

        $result = $this->performanceService->ingestArtifact(
            MeetingOutcome::PROVIDER_EMAIL_FORWARD,
            $artifactPayload,
        );

        return [
            'outcome' => $result['outcome'],
            'duplicate' => false,
            'detected_provider' => $detectedProvider,
            'matched_booking_id' => $matched['pre_call_booking_id'],
            'matched_lead_id' => $matched['lead_id'],
            'diagnostics' => $result['diagnostics'],
            'tasks_created' => $result['tasks_created'],
        ];
    }

    /**
     * Extract candidate attendee emails from headers, explicit list, and body text.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function extractCandidateAttendeeEmails(array $payload, string $body): array
    {
        $rawCandidates = [];

        foreach ((array) ($payload['attendee_emails'] ?? []) as $email) {
            if (is_string($email)) {
                $rawCandidates[] = $email;
            }
        }

        foreach (['to', 'cc'] as $headerKey) {
            foreach ((array) ($payload[$headerKey] ?? []) as $entry) {
                if (is_string($entry)) {
                    $rawCandidates[] = $entry;
                }
            }
        }

        foreach (['reply_to', 'from'] as $singleKey) {
            if (! empty($payload[$singleKey]) && is_string($payload[$singleKey])) {
                $rawCandidates[] = $payload[$singleKey];
            }
        }

        if ($body !== '' && preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $body, $matches)) {
            foreach ($matches[0] as $found) {
                $rawCandidates[] = $found;
            }
        }

        $ingestDomain = mb_strtolower(trim((string) config('laravel-crm.meeting_ingest.domain', 'ingest.techfusion-alchemy.xyz')));
        $normalized = [];

        foreach ($rawCandidates as $candidate) {
            if (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $candidate, $m)) {
                $email = mb_strtolower(trim($m[0]));
            } else {
                continue;
            }

            if ($ingestDomain !== '' && str_ends_with($email, '@'.$ingestDomain)) {
                continue;
            }

            $ignored = false;
            foreach (self::IGNORED_EMAIL_PATTERNS as $pattern) {
                if (str_contains($email, $pattern)) {
                    $ignored = true;
                    break;
                }
            }

            if (! $ignored) {
                $normalized[$email] = true;
            }
        }

        return array_keys($normalized);
    }

    /**
     * Tenant-isolated lookup for a matching PreCallBooking and/or Lead by attendee email.
     *
     * @param  list<string>  $candidateEmails
     * @return array{pre_call_booking_id: ?int, lead_id: ?int, user_owner_id: ?int}
     */
    protected function matchBookingAndLead(?int $teamId, array $candidateEmails, Carbon $meetingAt): array
    {
        $bookingId = null;
        $leadId = null;
        $ownerId = null;

        if ($candidateEmails === []) {
            return [
                'pre_call_booking_id' => null,
                'lead_id' => null,
                'user_owner_id' => null,
            ];
        }

        $emailLookup = array_flip($candidateEmails);

        // 1. Match PreCallBooking within ±14 days in the exact tenant scope
        $bookingQuery = PreCallBooking::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('status', [
                PreCallBooking::STATUS_ARMED,
                PreCallBooking::STATUS_RESCHEDULED,
                PreCallBooking::STATUS_COMPLETED,
            ])
            ->whereBetween('meeting_at', [
                $meetingAt->copy()->subDays(14),
                $meetingAt->copy()->addDays(14),
            ])
            ->orderByDesc('meeting_at');

        if ($teamId !== null) {
            $bookingQuery->where('team_id', $teamId);
        }

        foreach ($bookingQuery->limit(100)->get() as $booking) {
            $bookingEmails = array_map(
                static fn ($e): string => mb_strtolower(trim((string) $e)),
                (array) ($booking->attendee_emails ?? [])
            );

            foreach ($bookingEmails as $bEmail) {
                if ($bEmail !== '' && isset($emailLookup[$bEmail])) {
                    $bookingId = (int) $booking->id;
                    $leadId = $booking->lead_id ? (int) $booking->lead_id : null;
                    $ownerId = $booking->user_owner_id ? (int) $booking->user_owner_id : null;
                    break 2;
                }
            }
        }

        // 2. Fallback: match Lead via Person email (crm_emails) strictly within the same tenant
        if ($leadId === null) {
            $emailQuery = Email::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->whereIn('emailable_type', [Person::class, Lead::class]);

            if ($teamId !== null) {
                $emailQuery->where('team_id', $teamId);
            }

            $matchedPersonIds = [];
            $matchedLeadIds = [];

            foreach ($emailQuery->get() as $emailModel) {
                $addr = mb_strtolower(trim((string) $emailModel->address));
                if ($addr === '' || ! isset($emailLookup[$addr])) {
                    continue;
                }
                if ($emailModel->emailable_type === Lead::class) {
                    $matchedLeadIds[] = (int) $emailModel->emailable_id;
                } elseif ($emailModel->emailable_type === Person::class) {
                    $matchedPersonIds[] = (int) $emailModel->emailable_id;
                }
            }

            if ($matchedLeadIds !== []) {
                $lead = Lead::withoutGlobalScopes()
                    ->whereNull('deleted_at')
                    ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                    ->whereIn('id', $matchedLeadIds)
                    ->orderByDesc('updated_at')
                    ->first();

                if ($lead) {
                    $leadId = (int) $lead->id;
                    $ownerId ??= $lead->user_owner_id ? (int) $lead->user_owner_id : null;
                }
            } elseif ($matchedPersonIds !== []) {
                $lead = Lead::withoutGlobalScopes()
                    ->whereNull('deleted_at')
                    ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                    ->whereIn('person_id', $matchedPersonIds)
                    ->orderByDesc('updated_at')
                    ->first();

                if ($lead) {
                    $leadId = (int) $lead->id;
                    $ownerId ??= $lead->user_owner_id ? (int) $lead->user_owner_id : null;
                }
            }
        }

        return [
            'pre_call_booking_id' => $bookingId,
            'lead_id' => $leadId,
            'user_owner_id' => $ownerId,
        ];
    }

    /**
     * Build a deterministic idempotency key per tenant + email.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function buildDeterministicDocId(?int $teamId, array $payload, string $body): string
    {
        $tenantPrefix = (string) ($teamId ?? 0);
        $messageId = trim((string) ($payload['message_id'] ?? ''), " \t\n\r\0\x0B<>");

        if ($messageId !== '') {
            return 'email:'.hash('sha256', $tenantPrefix.'|msgid|'.mb_strtolower($messageId));
        }

        $fingerprint = implode('|', [
            $tenantPrefix,
            mb_strtolower(trim((string) ($payload['from'] ?? ''))),
            mb_strtolower(trim((string) ($payload['subject'] ?? ''))),
            mb_substr(trim($body), 0, 512),
        ]);

        return 'email:'.hash('sha256', $fingerprint);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractBestBody(array $payload): string
    {
        foreach (['markdown', 'text'] as $key) {
            if (! empty($payload[$key]) && is_string($payload[$key])) {
                $trimmed = trim($payload[$key]);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        if (! empty($payload['html']) && is_string($payload['html'])) {
            $stripped = html_entity_decode(strip_tags(
                preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6])\b[^>]*>/i', "\n", $payload['html']) ?? $payload['html']
            ), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return trim((string) preg_replace("/\n{3,}/", "\n\n", $stripped));
        }

        return '';
    }

    protected function cleanSubjectTitle(string $subject): string
    {
        $cleaned = trim((string) preg_replace('/^(?:(?:fwd?|re)\s*:\s*)+/i', '', $subject));
        $cleaned = trim((string) preg_replace('/^Notes:\s*/i', '', $cleaned));

        return trim($cleaned);
    }

    /**
     * @return array{token: string, ingest_email: string, domain: string, local_prefix: string, rotated_at: ?string, setup_guides: array<string, array<string, mixed>>}
     */
    protected function formatConfigResponse(string $token, ?string $rotatedAt): array
    {
        $domain = trim((string) config('laravel-crm.meeting_ingest.domain', 'ingest.techfusion-alchemy.xyz'));
        $prefix = trim((string) config('laravel-crm.meeting_ingest.local_prefix', 'notes'));
        $ingestEmail = "{$prefix}+{$token}@{$domain}";

        return [
            'token' => $token,
            'ingest_email' => $ingestEmail,
            'domain' => $domain,
            'local_prefix' => $prefix,
            'rotated_at' => $rotatedAt,
            'setup_guides' => $this->setupGuides($ingestEmail),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function setupGuides(string $ingestEmail): array
    {
        return [
            'gmail' => [
                'title' => 'Gmail Auto-Forward Filter (Google Meet Gemini, Fathom, Fireflies, Otter, Read.ai, Zoom)',
                'steps' => [
                    "Open Gmail Settings → Forwarding and POP/IMAP → Add a forwarding address and enter {$ingestEmail}.",
                    'Create a Gmail Filter matching From: (meetings-noreply@google.com OR gemini-notes@google.com OR summary@fathom.video OR fred@fireflies.ai OR no-reply@otter.ai OR assistant@read.ai) OR Subject: ("Notes:" OR "Meeting summary" OR "Meeting recap").',
                    "Check 'Forward it to {$ingestEmail}' and save. Every future meeting recap automatically syncs into Alchemy with zero OAuth.",
                ],
            ],
            'outlook' => [
                'title' => 'Outlook / Microsoft 365 Auto-Forward Rule',
                'steps' => [
                    'Open Outlook Settings → Mail → Rules → Add new rule (name it "Alchemy Meeting Notes").',
                    'Add condition: Sender address includes meetings-noreply@google.com, fathom.video, fireflies.ai, otter.ai, read.ai, or Subject includes "Notes:" / "Meeting recap".',
                    "Add action: Forward to {$ingestEmail} and save.",
                ],
            ],
            'direct' => [
                'title' => 'Fathom / Fireflies / Granola Direct Share',
                'steps' => [
                    'In Fathom (Settings → Sharing) or Fireflies (Settings → Integrations → Email Recap), add a custom recap recipient.',
                    "Paste {$ingestEmail} as the auto-share destination email.",
                    'Save — Alchemy automatically matches attendees to your Pre-Call Bookings and Leads.',
                ],
            ],
        ];
    }

    protected function findTokenSetting(?int $teamId): ?Setting
    {
        return $this->findTeamSetting($teamId, self::TOKEN_SETTING_KEY);
    }

    protected function findTeamSetting(?int $teamId, string $name): ?Setting
    {
        $query = Setting::withoutGlobalScopes()
            ->where('name', $name)
            ->whereNull('user_id');

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        } else {
            $query->whereNull('team_id');
        }

        return $query->first();
    }

    protected function upsertTeamSetting(?int $teamId, string $name, string $value, string $label): Setting
    {
        $existing = $this->findTeamSetting($teamId, $name);

        if ($existing) {
            $existing->value = $value;
            $existing->label = $label;
            $existing->save();

            return $existing;
        }

        return Setting::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'user_id' => null,
            'name' => $name,
            'label' => $label,
            'value' => $value,
            'global' => 0,
        ]);
    }

    protected function generateUniqueToken(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = bin2hex(random_bytes(16));
            $exists = Setting::withoutGlobalScopes()
                ->where('name', self::TOKEN_SETTING_KEY)
                ->where('value', $candidate)
                ->exists();

            if (! $exists) {
                return $candidate;
            }
        }

        return bin2hex(random_bytes(20));
    }
}
