<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Throwable;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class DiscoveryIngestService
{
    public const NOISE_LOCAL_PART_REGEX = '/^(?:no[-_.]?reply|do[-_.]?not[-_.]?reply|mailer[-_.]?daemon|postmaster|notifications?|newsletters?|bounces?|automated|auto[-_.]?reply)(?:[+._-].*)?$/i';

    private OutreachActivityService $activityService;

    public function __construct(?OutreachActivityService $activityService = null)
    {
        $this->activityService = $activityService ?? app(OutreachActivityService::class);
    }

    /**
     * Ingest discovered contacts into the staging table with deterministic noise filtering,
     * existing CRM Lead/Person dedup, and permanent ignored-contact suppression.
     *
     * @param  array<int, array<string, mixed>>  $contacts
     * @return array{
     *     created: int,
     *     updated: int,
     *     matched_existing: int,
     *     suppressed_ignored: int,
     *     already_triaged: int,
     *     filtered_noise: int,
     *     skipped: int
     * }
     */
    public function ingestContacts(
        ?int $teamId,
        string $platform,
        string $accountKey,
        string $discoverySource,
        array $contacts
    ): array {
        $platform = strtolower(trim($platform)) ?: LinkedinCampaign::PLATFORM_LINKEDIN;
        $accountKey = trim($accountKey) ?: 'default';
        $discoverySource = strtolower(trim($discoverySource)) ?: OutreachContactCandidate::SOURCE_INBOX_THREAD;

        $counts = [
            'created' => 0,
            'updated' => 0,
            'matched_existing' => 0,
            'suppressed_ignored' => 0,
            'already_triaged' => 0,
            'filtered_noise' => 0,
            'skipped' => 0,
        ];

        foreach ($contacts as $contact) {
            if (! is_array($contact)) {
                $counts['skipped']++;

                continue;
            }

            $email = $this->normalizeEmail($contact['email'] ?? null);
            if ($this->isNoiseContact($contact, $email)) {
                $counts['filtered_noise']++;

                continue;
            }

            $normalizedHandle = null;
            if ($platform !== OutreachActivity::PLATFORM_EMAIL) {
                $rawHandle = $contact['handle']
                    ?? $contact['normalized_handle']
                    ?? $contact['profile_url']
                    ?? null;
                $normalizedHandle = $this->normalizeHandle($platform, is_string($rawHandle) ? $rawHandle : null);
            }

            if ($normalizedHandle === null && $email === null) {
                $counts['skipped']++;

                continue;
            }

            $sampleMessages = $this->normalizeSampleMessages(
                is_array($contact['sample_messages'] ?? null) ? $contact['sample_messages'] : []
            );

            // 1. Check existing CRM Lead / Person first — never stage already-known contacts.
            $existingTarget = $this->findExistingCrmTarget(
                $teamId,
                $platform,
                $normalizedHandle,
                $email,
                $this->cleanString($contact['display_name'] ?? null, 191),
                $this->cleanString($contact['profile_url'] ?? null, 500)
            );
            if ($existingTarget['lead'] !== null || $existingTarget['person'] !== null) {
                if ($sampleMessages !== []) {
                    $this->syncSamplesToOutreachActivity(
                        $teamId,
                        $platform,
                        $accountKey,
                        $discoverySource,
                        $existingTarget['lead'],
                        $existingTarget['person'],
                        $sampleMessages,
                        [
                            'display_name' => $this->cleanString($contact['display_name'] ?? null, 191),
                            'sender_handle' => $normalizedHandle ?? $email,
                            'thread_url' => $this->cleanString($contact['thread_url'] ?? null, 500),
                        ]
                    );
                }

                $counts['matched_existing']++;

                continue;
            }

            // 2. Check existing OutreachContactCandidate for dedup / suppression shield.
            $existingCandidate = $this->findExistingCandidate(
                $teamId,
                $platform,
                $accountKey,
                $normalizedHandle,
                $email
            );

            if ($existingCandidate !== null) {
                if ($existingCandidate->status === OutreachContactCandidate::STATUS_IGNORED) {
                    $counts['suppressed_ignored']++;

                    continue;
                }

                if (in_array($existingCandidate->status, [
                    OutreachContactCandidate::STATUS_PROMOTED_LEAD,
                    OutreachContactCandidate::STATUS_SAVED_CONTACT,
                ], true)) {
                    if ($sampleMessages !== [] && ($existingCandidate->promoted_lead_id || $existingCandidate->person_id)) {
                        $lead = $existingCandidate->promoted_lead_id
                            ? Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($existingCandidate->promoted_lead_id)
                            : null;
                        $person = $existingCandidate->person_id
                            ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($existingCandidate->person_id)
                            : null;

                        if ($lead !== null || $person !== null) {
                            $this->syncSamplesToOutreachActivity(
                                $teamId,
                                $platform,
                                $accountKey,
                                $discoverySource,
                                $lead,
                                $person,
                                $sampleMessages,
                                [
                                    'display_name' => $existingCandidate->display_name,
                                    'sender_handle' => $existingCandidate->normalized_handle ?? $existingCandidate->email,
                                    'thread_url' => $existingCandidate->thread_url,
                                ]
                            );
                        }
                    }

                    $counts['already_triaged']++;

                    continue;
                }

                $this->mergePendingCandidate($existingCandidate, $contact, $email, $normalizedHandle, $sampleMessages);
                $counts['updated']++;

                continue;
            }

            // 3. Create new pending_triage candidate.
            [$firstAt, $lastAt] = $this->resolveInteractionBounds($contact, $sampleMessages);
            $incomingMessageCount = isset($contact['message_count']) && is_numeric($contact['message_count'])
                ? max(0, (int) $contact['message_count'])
                : 0;

            OutreachContactCandidate::create([
                'team_id' => $teamId,
                'platform' => $platform,
                'account_key' => $accountKey,
                'normalized_handle' => $normalizedHandle,
                'email' => $email,
                'display_name' => $this->cleanString($contact['display_name'] ?? null, 191),
                'headline' => $this->cleanString($contact['headline'] ?? null, 255),
                'company_name' => $this->cleanString($contact['company_name'] ?? null, 191),
                'profile_url' => $this->cleanString($contact['profile_url'] ?? null, 500),
                'thread_url' => $this->cleanString($contact['thread_url'] ?? null, 500),
                'discovery_source' => $discoverySource,
                'status' => OutreachContactCandidate::STATUS_PENDING_TRIAGE,
                'message_count' => max($incomingMessageCount, count($sampleMessages)),
                'first_interaction_at' => $firstAt,
                'last_interaction_at' => $lastAt,
                'sample_messages' => $sampleMessages !== [] ? $sampleMessages : null,
                'metadata' => is_array($contact['metadata'] ?? null) ? $contact['metadata'] : null,
            ]);

            $counts['created']++;
        }

        return $counts;
    }

    /**
     * Deterministic noise filter executed prior to staging (and before any LLM spend).
     *
     * @param  array<string, mixed>  $contact
     */
    public function isNoiseContact(array $contact, ?string $email = null): bool
    {
        if (! empty($contact['is_automated']) || ! empty($contact['has_list_unsubscribe'])) {
            return true;
        }

        $email = $email ?? $this->normalizeEmail($contact['email'] ?? null);
        if ($email === null || ! str_contains($email, '@')) {
            return false;
        }

        [$localPart] = explode('@', $email, 2);
        $localPart = trim($localPart);
        if ($localPart === '') {
            return true;
        }

        return preg_match(self::NOISE_LOCAL_PART_REGEX, $localPart) === 1;
    }

    /**
     * @return array{lead: ?Lead, person: ?Person}
     */
    protected function findExistingCrmTarget(
        ?int $teamId,
        string $platform,
        ?string $normalizedHandle,
        ?string $email,
        ?string $displayName = null,
        ?string $profileUrl = null
    ): array {
        if ($platform !== OutreachActivity::PLATFORM_EMAIL && $normalizedHandle !== null) {
            $resolved = $this->activityService->resolveTargetByHandle($teamId, $platform, $normalizedHandle);
            if ($resolved['lead'] !== null || $resolved['person'] !== null) {
                return $resolved;
            }
        }

        if ($email !== null) {
            $byEmail = $this->findCrmTargetByEmail($teamId, $email);
            if ($byEmail['lead'] !== null || $byEmail['person'] !== null) {
                return $byEmail;
            }
        }

        if ($displayName !== null || $profileUrl !== null) {
            $fallback = app(ContactIdentityResolver::class)->resolveExistingBySignals(
                $teamId,
                $email,
                $profileUrl,
                $displayName
            );
            if ($fallback['lead'] !== null || $fallback['person'] !== null) {
                return $fallback;
            }
        }

        return ['lead' => null, 'person' => null];
    }

    /**
     * @return array{lead: ?Lead, person: ?Person}
     */
    protected function findCrmTargetByEmail(?int $teamId, string $email): array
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

        $fallbackPerson = null;

        foreach ($matches as $emailRow) {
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
        }

        return ['lead' => null, 'person' => $fallbackPerson];
    }

    protected function findExistingCandidate(
        ?int $teamId,
        string $platform,
        string $accountKey,
        ?string $normalizedHandle,
        ?string $email
    ): ?OutreachContactCandidate {
        $base = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->where('platform', $platform)
            ->where('account_key', $accountKey);

        if ($normalizedHandle !== null) {
            $found = (clone $base)->where('normalized_handle', $normalizedHandle)->first();
            if ($found) {
                return $found;
            }
        }

        if ($email !== null) {
            return (clone $base)->where('email', $email)->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $contact
     * @param  array<int, array<string, mixed>>  $incomingSamples
     */
    protected function mergePendingCandidate(
        OutreachContactCandidate $existing,
        array $contact,
        ?string $email,
        ?string $normalizedHandle,
        array $incomingSamples
    ): void {
        $existingSamples = is_array($existing->sample_messages) ? $existing->sample_messages : [];
        [$mergedSamples, $addedCount] = $this->mergeSampleMessages($existingSamples, $incomingSamples);

        [$incomingFirst, $incomingLast] = $this->resolveInteractionBounds($contact, $incomingSamples);

        $firstAt = $existing->first_interaction_at;
        if ($incomingFirst !== null && ($firstAt === null || $incomingFirst->lt($firstAt))) {
            $firstAt = $incomingFirst;
        }

        $lastAt = $existing->last_interaction_at;
        if ($incomingLast !== null && ($lastAt === null || $incomingLast->gt($lastAt))) {
            $lastAt = $incomingLast;
        }

        $incomingMessageCount = isset($contact['message_count']) && is_numeric($contact['message_count'])
            ? max(0, (int) $contact['message_count'])
            : 0;

        $mergedMeta = is_array($existing->metadata) ? $existing->metadata : [];
        if (is_array($contact['metadata'] ?? null)) {
            $mergedMeta = array_merge($mergedMeta, $contact['metadata']);
        }

        $existing->update([
            'normalized_handle' => $existing->normalized_handle ?: $normalizedHandle,
            'email' => $existing->email ?: $email,
            'display_name' => $this->cleanString($contact['display_name'] ?? null, 191) ?: $existing->display_name,
            'headline' => $this->cleanString($contact['headline'] ?? null, 255) ?: $existing->headline,
            'company_name' => $this->cleanString($contact['company_name'] ?? null, 191) ?: $existing->company_name,
            'profile_url' => $this->cleanString($contact['profile_url'] ?? null, 500) ?: $existing->profile_url,
            'thread_url' => $this->cleanString($contact['thread_url'] ?? null, 500) ?: $existing->thread_url,
            'first_interaction_at' => $firstAt,
            'last_interaction_at' => $lastAt,
            'sample_messages' => $mergedSamples !== [] ? $mergedSamples : null,
            'message_count' => max((int) $existing->message_count + $addedCount, count($mergedSamples), $incomingMessageCount),
            'metadata' => $mergedMeta !== [] ? $mergedMeta : null,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $samples
     * @param  array{display_name?: ?string, sender_handle?: ?string, thread_url?: ?string}  $context
     */
    protected function syncSamplesToOutreachActivity(
        ?int $teamId,
        string $platform,
        string $accountKey,
        string $discoverySource,
        ?Lead $lead,
        ?Person $person,
        array $samples,
        array $context = []
    ): int {
        $synced = 0;
        $source = $platform === OutreachActivity::PLATFORM_EMAIL
            ? OutreachActivity::SOURCE_IMAP_BACKFILL
            : OutreachActivity::SOURCE_INBOX_SYNC;

        foreach ($samples as $sample) {
            $body = trim((string) ($sample['body'] ?? ''));
            if ($body === '') {
                continue;
            }

            $direction = strtolower((string) ($sample['direction'] ?? OutreachActivity::DIRECTION_INBOUND));
            $isInbound = $direction === OutreachActivity::DIRECTION_INBOUND;

            $metadata = array_filter([
                'subject' => $sample['subject'] ?? null,
                'message_id' => $sample['message_id'] ?? null,
                'discovery_source' => $discoverySource,
            ], static fn ($v) => $v !== null && $v !== '');

            $res = $this->activityService->record([
                'team_id' => $teamId ?? $lead?->team_id ?? $person?->team_id,
                'lead' => $lead,
                'person' => $person,
                'platform' => $platform,
                'account_key' => $accountKey,
                'activity_type' => $isInbound
                    ? OutreachActivity::TYPE_MESSAGE_RECEIVED
                    : OutreachActivity::TYPE_MESSAGE_SENT,
                'actor' => $isInbound ? OutreachActivity::ACTOR_LEAD : OutreachActivity::ACTOR_USER,
                'direction' => $isInbound ? OutreachActivity::DIRECTION_INBOUND : OutreachActivity::DIRECTION_OUTBOUND,
                'body' => $body,
                'sender_name' => $isInbound ? ($context['display_name'] ?? $person?->name) : null,
                'sender_handle' => $isInbound ? ($context['sender_handle'] ?? null) : null,
                'source' => $source,
                'thread_url' => $context['thread_url'] ?? null,
                'metadata' => $metadata,
                'occurred_at' => $sample['occurred_at'] ?? now()->utc(),
            ]);

            if (in_array($res['status'], ['created', 'upgraded'], true)) {
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * @param  array<int, mixed>  $rawSamples
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeSampleMessages(array $rawSamples): array
    {
        $normalized = [];

        foreach ($rawSamples as $item) {
            if (! is_array($item)) {
                continue;
            }

            $body = trim((string) ($item['body'] ?? $item['text'] ?? ''));
            if ($body === '') {
                continue;
            }

            $direction = strtolower(trim((string) ($item['direction'] ?? OutreachActivity::DIRECTION_INBOUND)));
            if (! in_array($direction, [OutreachActivity::DIRECTION_INBOUND, OutreachActivity::DIRECTION_OUTBOUND], true)) {
                $direction = OutreachActivity::DIRECTION_INBOUND;
            }

            $occurredAt = $this->parseTimestamp($item['occurred_at'] ?? null);

            $entry = [
                'direction' => $direction,
                'body' => mb_substr($body, 0, 2000, 'UTF-8'),
                'occurred_at' => $occurredAt?->toIso8601String(),
            ];

            if (! empty($item['subject'])) {
                $entry['subject'] = mb_substr(trim((string) $item['subject']), 0, 255, 'UTF-8');
            }
            if (! empty($item['message_id'])) {
                $entry['message_id'] = trim((string) $item['message_id']);
            }

            $normalized[] = $entry;
        }

        return $this->dedupAndCapSamples($normalized);
    }

    /**
     * @param  array<int, array<string, mixed>>  $existing
     * @param  array<int, array<string, mixed>>  $incoming
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    protected function mergeSampleMessages(array $existing, array $incoming): array
    {
        $seen = [];
        $combined = [];

        foreach ($existing as $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $key = $this->sampleKey($msg);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $combined[] = $msg;
            }
        }

        $addedCount = 0;
        foreach ($incoming as $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $key = $this->sampleKey($msg);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $combined[] = $msg;
                $addedCount++;
            }
        }

        return [$this->dedupAndCapSamples($combined), $addedCount];
    }

    /**
     * Deduplicate and keep the MAX_SAMPLE_MESSAGES (10) most recent messages, sorted chronologically.
     *
     * @param  array<int, array<string, mixed>>  $samples
     * @return array<int, array<string, mixed>>
     */
    protected function dedupAndCapSamples(array $samples): array
    {
        $unique = [];
        $seen = [];
        foreach ($samples as $msg) {
            $key = $this->sampleKey($msg);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $msg;
            }
        }

        usort($unique, static function (array $a, array $b): int {
            $tsA = isset($a['occurred_at']) ? strtotime((string) $a['occurred_at']) : 0;
            $tsB = isset($b['occurred_at']) ? strtotime((string) $b['occurred_at']) : 0;

            return $tsA <=> $tsB;
        });

        if (count($unique) > OutreachContactCandidate::MAX_SAMPLE_MESSAGES) {
            $unique = array_slice($unique, -OutreachContactCandidate::MAX_SAMPLE_MESSAGES);
        }

        return array_values($unique);
    }

    /**
     * @param  array<string, mixed>  $msg
     */
    protected function sampleKey(array $msg): string
    {
        $messageId = trim((string) ($msg['message_id'] ?? ''));
        if ($messageId !== '') {
            return 'mid:'.strtolower($messageId);
        }

        $direction = strtolower((string) ($msg['direction'] ?? 'inbound'));
        $body = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) ($msg['body'] ?? ''))));
        $occurredAt = (string) ($msg['occurred_at'] ?? '');

        return hash('sha256', $direction.'|'.$body.'|'.$occurredAt);
    }

    /**
     * @param  array<string, mixed>  $contact
     * @param  array<int, array<string, mixed>>  $samples
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected function resolveInteractionBounds(array $contact, array $samples): array
    {
        $timestamps = [];

        foreach (['first_interaction_at', 'last_interaction_at', 'last_message_at'] as $key) {
            $parsed = $this->parseTimestamp($contact[$key] ?? null);
            if ($parsed !== null) {
                $timestamps[] = $parsed;
            }
        }

        foreach ($samples as $sample) {
            $parsed = $this->parseTimestamp($sample['occurred_at'] ?? null);
            if ($parsed !== null) {
                $timestamps[] = $parsed;
            }
        }

        if ($timestamps === []) {
            return [null, null];
        }

        usort($timestamps, static fn (Carbon $a, Carbon $b): int => $a->getTimestamp() <=> $b->getTimestamp());

        return [$timestamps[0], $timestamps[count($timestamps) - 1]];
    }

    protected function normalizeEmail(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = strtolower(trim($value));
        if ($clean === '' || ! str_contains($clean, '@')) {
            return null;
        }

        return mb_substr($clean, 0, 191, 'UTF-8');
    }

    protected function normalizeHandle(string $platform, ?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $normalized = LinkedinCampaignRecipient::normalizeProfileUrl($platform, $trimmed);
        if ($normalized !== null && $normalized !== '') {
            return mb_substr($normalized, 0, 191, 'UTF-8');
        }

        if (! str_contains($trimmed, '/') && ! str_contains($trimmed, '://')) {
            $handle = strtolower(ltrim($trimmed, '@'));

            return $handle !== '' ? mb_substr($handle, 0, 191, 'UTF-8') : null;
        }

        return null;
    }

    protected function cleanString(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? mb_substr($trimmed, 0, $maxLength, 'UTF-8') : null;
    }

    protected function parseTimestamp(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy()->utc();
        }

        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
