<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Database\Eloquent\Builder;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class CandidateTriageService
{
    public const ACTION_PROMOTE_LEAD = 'promote_lead';

    public const ACTION_SAVE_CONTACT = 'save_contact';

    public const ACTION_IGNORE = 'ignore';

    private OutreachActivityService $activityService;

    public function __construct(?OutreachActivityService $activityService = null)
    {
        $this->activityService = $activityService ?? app(OutreachActivityService::class);
    }

    /**
     * Promote a discovered candidate into a full CRM Person + Lead, attach its Venture Label,
     * sync all captured sample_messages to OutreachActivity, and seed a Pass 2 backfill cursor
     * for social platforms.
     *
     * @return array{
     *     candidate: OutreachContactCandidate,
     *     person: Person,
     *     lead: Lead,
     *     label: ?Label,
     *     activities_synced: int,
     *     cursor: ?OutreachBackfillCursor
     * }
     */
    public function promoteToLead(
        OutreachContactCandidate $candidate,
        ?int $userId = null,
        ?int $channelIdentityId = null,
        ?string $notes = null
    ): array {
        $effectiveChannelIdentityId = $channelIdentityId ?? $candidate->suggested_channel_identity_id;
        $person = $this->findOrCreatePerson($candidate, $userId);
        $lead = $this->findOrCreateLead($candidate, $person, $userId, $notes);
        $label = $this->attachVentureLabel($candidate->team_id, $effectiveChannelIdentityId, $person, $lead);
        $activitiesSynced = $this->syncCandidateSamples($candidate, $lead, $person);

        $metadata = is_array($candidate->metadata) ? $candidate->metadata : [];
        if ($effectiveChannelIdentityId !== null) {
            $metadata['channel_identity_id'] = $effectiveChannelIdentityId;
        }
        if ($notes !== null && trim($notes) !== '') {
            $metadata['triage_notes'] = trim($notes);
        }

        $candidate->update([
            'status' => OutreachContactCandidate::STATUS_PROMOTED_LEAD,
            'promoted_lead_id' => $lead->id,
            'person_id' => $person->id,
            'suggested_channel_identity_id' => $effectiveChannelIdentityId,
            'triaged_by_user_id' => $userId,
            'triaged_at' => now(),
            'metadata' => $metadata !== [] ? $metadata : null,
        ]);

        $cursor = $this->seedPass2CursorIfSocial($candidate, $lead, $person);

        return [
            'candidate' => $candidate->refresh(),
            'person' => $person->refresh(),
            'lead' => $lead->refresh(),
            'label' => $label,
            'activities_synced' => $activitiesSynced,
            'cursor' => $cursor,
        ];
    }

    /**
     * Save a discovered candidate as a CRM Person only (without creating a Lead),
     * attach optional Venture Label, and write sample_messages to OutreachActivity.
     *
     * @return array{
     *     candidate: OutreachContactCandidate,
     *     person: Person,
     *     label: ?Label,
     *     activities_synced: int
     * }
     */
    public function saveAsContact(
        OutreachContactCandidate $candidate,
        ?int $userId = null,
        ?int $channelIdentityId = null
    ): array {
        $effectiveChannelIdentityId = $channelIdentityId ?? $candidate->suggested_channel_identity_id;
        $person = $this->findOrCreatePerson($candidate, $userId);
        $label = $this->attachVentureLabel($candidate->team_id, $effectiveChannelIdentityId, $person, null);
        $activitiesSynced = $this->syncCandidateSamples($candidate, null, $person);

        $metadata = is_array($candidate->metadata) ? $candidate->metadata : [];
        if ($effectiveChannelIdentityId !== null) {
            $metadata['channel_identity_id'] = $effectiveChannelIdentityId;
        }

        $candidate->update([
            'status' => OutreachContactCandidate::STATUS_SAVED_CONTACT,
            'person_id' => $person->id,
            'suggested_channel_identity_id' => $effectiveChannelIdentityId,
            'triaged_by_user_id' => $userId,
            'triaged_at' => now(),
            'metadata' => $metadata !== [] ? $metadata : null,
        ]);

        return [
            'candidate' => $candidate->refresh(),
            'person' => $person->refresh(),
            'label' => $label,
            'activities_synced' => $activitiesSynced,
        ];
    }

    /**
     * Mark a candidate as ignored, activating the permanent suppression shield.
     */
    public function ignore(OutreachContactCandidate $candidate, ?int $userId = null): OutreachContactCandidate
    {
        $candidate->update([
            'status' => OutreachContactCandidate::STATUS_IGNORED,
            'triaged_by_user_id' => $userId,
            'triaged_at' => now(),
        ]);

        return $candidate->refresh();
    }

    /**
     * Bulk triage multiple candidates with a single action.
     *
     * @param  array<int, int>  $candidateIds
     * @return array{processed: int, skipped: int, results: array<int, array<string, mixed>>}
     */
    public function bulkTriage(
        array $candidateIds,
        string $action,
        ?int $teamId = null,
        ?int $userId = null,
        ?int $channelIdentityId = null
    ): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $candidateIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['processed' => 0, 'skipped' => 0, 'results' => []];
        }

        $candidates = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->whereIn('id', $ids)
            ->get();

        $processed = 0;
        $skipped = count($ids) - $candidates->count();
        $results = [];

        foreach ($candidates as $candidate) {
            if ($action === self::ACTION_PROMOTE_LEAD) {
                $res = $this->promoteToLead($candidate, $userId, $channelIdentityId);
                $results[] = [
                    'candidate_id' => $candidate->id,
                    'status' => $res['candidate']->status,
                    'lead_id' => $res['lead']->id,
                    'person_id' => $res['person']->id,
                ];
                $processed++;
            } elseif ($action === self::ACTION_SAVE_CONTACT) {
                $res = $this->saveAsContact($candidate, $userId, $channelIdentityId);
                $results[] = [
                    'candidate_id' => $candidate->id,
                    'status' => $res['candidate']->status,
                    'person_id' => $res['person']->id,
                ];
                $processed++;
            } elseif ($action === self::ACTION_IGNORE) {
                $updated = $this->ignore($candidate, $userId);
                $results[] = [
                    'candidate_id' => $candidate->id,
                    'status' => $updated->status,
                ];
                $processed++;
            } else {
                $skipped++;
            }
        }

        return [
            'processed' => $processed,
            'skipped' => $skipped,
            'results' => $results,
        ];
    }

    /**
     * Zero-touch auto-triage for classified candidates: promotes high-confidence
     * leads (seeding Pass 2 backfill cursors) and suppresses high-confidence noise.
     *
     * @param  array<int, int>  $candidateIds
     * @return array{promoted: int, ignored: int, kept_pending: int}
     */
    public function autoTriageClassified(?int $teamId = null, array $candidateIds = []): array
    {
        $autoPromote = (bool) config('laravel-crm.discovery.auto_promote_leads', true);
        $autoIgnore = (bool) config('laravel-crm.discovery.auto_ignore_noise', true);

        if (! $autoPromote && ! $autoIgnore) {
            return ['promoted' => 0, 'ignored' => 0, 'kept_pending' => 0];
        }

        $promoteMinConfidence = (float) config('laravel-crm.discovery.auto_promote_min_confidence', 0.75);
        $ignoreMinConfidence = (float) config('laravel-crm.discovery.auto_ignore_min_confidence', 0.85);

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $candidateIds),
            static fn (int $id): bool => $id > 0
        )));

        $candidates = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->when($ids !== [], fn (Builder $q) => $q->whereIn('id', $ids))
            ->where('status', OutreachContactCandidate::STATUS_PENDING_TRIAGE)
            ->whereNotNull('classified_at')
            ->get();

        $promoted = 0;
        $ignored = 0;
        $keptPending = 0;

        foreach ($candidates as $candidate) {
            $confidence = (float) ($candidate->ai_confidence ?? 0.0);

            if (
                $autoPromote
                && $candidate->suggested_disposition === OutreachContactCandidate::DISPOSITION_LEAD
                && $confidence >= $promoteMinConfidence
            ) {
                $this->promoteToLead(
                    $candidate,
                    null,
                    $candidate->suggested_channel_identity_id,
                    'Auto-promoted by Zero-Touch Discovery'
                );
                $promoted++;

                continue;
            }

            if (
                $autoIgnore
                && $candidate->suggested_disposition === OutreachContactCandidate::DISPOSITION_IGNORE
                && $confidence >= $ignoreMinConfidence
            ) {
                $this->ignore($candidate, null);
                $ignored++;

                continue;
            }

            $keptPending++;
        }

        return [
            'promoted' => $promoted,
            'ignored' => $ignored,
            'kept_pending' => $keptPending,
        ];
    }

    protected function findOrCreatePerson(OutreachContactCandidate $candidate, ?int $userId): Person
    {
        $teamId = $candidate->team_id;
        $person = null;

        if ($candidate->person_id) {
            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($candidate->person_id);
        }

        if (! $person && $candidate->platform !== OutreachActivity::PLATFORM_EMAIL && $candidate->normalized_handle) {
            $resolved = $this->activityService->resolveTargetByHandle($teamId, $candidate->platform, $candidate->normalized_handle);
            $person = $resolved['person'];
        }

        if (! $person && $candidate->email) {
            $emailRow = Email::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->where('emailable_type', Person::class)
                ->whereRaw('LOWER(address) = ?', [strtolower($candidate->email)])
                ->first();

            if ($emailRow) {
                $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($emailRow->emailable_id);
            }
        }

        $socialColumn = $this->socialColumnForPlatform($candidate->platform);
        $socialValue = $this->resolvePersistableSocialValue($candidate);

        if ($person) {
            if ($socialColumn !== null && $socialValue && empty($person->{$socialColumn})) {
                $person->update([$socialColumn => $socialValue]);
            }
            if ($candidate->email) {
                $this->ensurePersonEmail($person, $candidate->email, $teamId);
            }

            return $person;
        }

        [$firstName, $lastName] = $this->splitDisplayName(
            $candidate->display_name
                ?: ($candidate->normalized_handle ?: ($candidate->email ?: 'Unknown Contact'))
        );

        $attributes = [
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => $teamId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'user_owner_id' => $userId,
            'user_created_id' => $userId,
        ];

        if ($socialColumn !== null && $socialValue) {
            $attributes[$socialColumn] = $socialValue;
        }

        $person = Person::create($attributes);

        if ($candidate->email) {
            $this->ensurePersonEmail($person, $candidate->email, $teamId);
        }

        return $person;
    }

    protected function findOrCreateLead(
        OutreachContactCandidate $candidate,
        Person $person,
        ?int $userId,
        ?string $notes
    ): Lead {
        if ($candidate->promoted_lead_id) {
            $existing = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($candidate->promoted_lead_id);
            if ($existing) {
                return $existing;
            }
        }

        $teamId = $candidate->team_id;
        $leadStatusId = LeadStatus::withoutGlobalScope(BelongsToTeamsScope::class)->orderBy('id')->value('id') ?? 1;

        $pipeline = Pipeline::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->where('model', Lead::class)
            ->first();

        $stageId = $pipeline?->pipelineStages()->orderBy('order')->value('id');

        $title = trim((string) ($candidate->display_name ?: $person->name ?: $candidate->normalized_handle ?: $candidate->email ?: 'Discovered Lead'));
        if ($candidate->company_name && ! str_contains(strtolower($title), strtolower($candidate->company_name))) {
            $title = $candidate->company_name.' - '.$title;
        }

        $descriptionParts = array_filter([
            $candidate->headline ? 'Headline: '.$candidate->headline : null,
            $candidate->ai_summary ? 'Summary: '.$candidate->ai_summary : null,
            $notes !== null && trim($notes) !== '' ? trim($notes) : null,
        ]);

        $attributes = [
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => $teamId,
            'person_id' => $person->id,
            'lead_status_id' => $leadStatusId,
            'pipeline_id' => $pipeline?->id,
            'pipeline_stage_id' => $stageId,
            'title' => mb_substr($title, 0, 191, 'UTF-8'),
            'description' => $descriptionParts !== [] ? implode("\n\n", $descriptionParts) : null,
            'user_owner_id' => $userId,
            'user_created_id' => $userId,
        ];

        $socialColumn = $this->socialColumnForPlatform($candidate->platform);
        $socialValue = $this->resolvePersistableSocialValue($candidate);
        if ($socialColumn !== null && $socialValue) {
            $attributes[$socialColumn] = $socialValue;
        }

        return Lead::create($attributes);
    }

    protected function attachVentureLabel(
        ?int $teamId,
        ?int $channelIdentityId,
        Person $person,
        ?Lead $lead
    ): ?Label {
        if ($channelIdentityId === null) {
            return null;
        }

        $identity = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)->find($channelIdentityId);
        if (! $identity || trim((string) $identity->name) === '') {
            return null;
        }

        $labelName = trim((string) $identity->name);

        $label = Label::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->where('name', $labelName)
            ->first();

        if (! $label) {
            $label = Label::create([
                'external_id' => Uuid::uuid4()->toString(),
                'team_id' => $teamId,
                'name' => $labelName,
                'hex' => '6366f1',
            ]);
        }

        $person->labels()->syncWithoutDetaching([$label->id]);
        if ($lead !== null) {
            $lead->labels()->syncWithoutDetaching([$label->id]);
        }

        return $label;
    }

    protected function syncCandidateSamples(
        OutreachContactCandidate $candidate,
        ?Lead $lead,
        Person $person
    ): int {
        $samples = is_array($candidate->sample_messages) ? $candidate->sample_messages : [];
        if ($samples === []) {
            return 0;
        }

        $synced = 0;
        $source = $candidate->platform === OutreachActivity::PLATFORM_EMAIL
            ? OutreachActivity::SOURCE_IMAP_BACKFILL
            : OutreachActivity::SOURCE_INBOX_SYNC;

        foreach ($samples as $sample) {
            if (! is_array($sample)) {
                continue;
            }

            $body = trim((string) ($sample['body'] ?? ''));
            if ($body === '') {
                continue;
            }

            $direction = strtolower((string) ($sample['direction'] ?? OutreachActivity::DIRECTION_INBOUND));
            $isInbound = $direction === OutreachActivity::DIRECTION_INBOUND;

            $metadata = array_filter([
                'subject' => $sample['subject'] ?? null,
                'message_id' => $sample['message_id'] ?? null,
                'discovery_source' => $candidate->discovery_source,
                'candidate_id' => $candidate->id,
            ], static fn ($v) => $v !== null && $v !== '');

            $res = $this->activityService->record([
                'team_id' => $candidate->team_id,
                'lead' => $lead,
                'person' => $person,
                'platform' => $candidate->platform,
                'account_key' => $candidate->account_key ?: 'default',
                'activity_type' => $isInbound
                    ? OutreachActivity::TYPE_MESSAGE_RECEIVED
                    : OutreachActivity::TYPE_MESSAGE_SENT,
                'actor' => $isInbound ? OutreachActivity::ACTOR_LEAD : OutreachActivity::ACTOR_USER,
                'direction' => $isInbound ? OutreachActivity::DIRECTION_INBOUND : OutreachActivity::DIRECTION_OUTBOUND,
                'body' => $body,
                'sender_name' => $isInbound ? ($candidate->display_name ?: $person->name) : null,
                'sender_handle' => $isInbound ? ($candidate->normalized_handle ?: $candidate->email) : null,
                'source' => $source,
                'thread_url' => $candidate->thread_url,
                'metadata' => $metadata,
                'occurred_at' => $sample['occurred_at'] ?? $candidate->last_interaction_at ?? now()->utc(),
            ]);

            if (in_array($res['status'], ['created', 'upgraded'], true)) {
                $synced++;
            }
        }

        return $synced;
    }

    protected function seedPass2CursorIfSocial(
        OutreachContactCandidate $candidate,
        Lead $lead,
        Person $person
    ): ?OutreachBackfillCursor {
        if ($candidate->platform === OutreachActivity::PLATFORM_EMAIL || empty($candidate->normalized_handle)) {
            return null;
        }

        $platform = strtolower(trim((string) $candidate->platform));
        $accountKey = trim((string) ($candidate->account_key ?: 'default')) ?: 'default';
        $handle = (string) $candidate->normalized_handle;
        $validThreadUrl = OutreachBackfillCursor::isValidThreadUrl($platform, $candidate->thread_url)
            ? $candidate->thread_url
            : null;

        $existing = OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $candidate->team_id === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $candidate->team_id)
            )
            ->where('platform', $platform)
            ->where('account_key', $accountKey)
            ->where('normalized_handle', $handle)
            ->first();

        if ($existing) {
            $existing->update([
                'lead_id' => $existing->lead_id ?: $lead->id,
                'person_id' => $existing->person_id ?: $person->id,
                'candidate_id' => $existing->candidate_id ?: $candidate->id,
                'discovery_source' => $existing->discovery_source ?: $candidate->discovery_source,
                'thread_url' => $existing->thread_url ?: $validThreadUrl,
                'priority' => max((int) $existing->priority, OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST),
                'status' => OutreachBackfillCursor::STATUS_PENDING,
                'claimed_at' => null,
                'next_retry_at' => null,
            ]);

            return $existing->refresh();
        }

        return OutreachBackfillCursor::create([
            'team_id' => $candidate->team_id,
            'lead_id' => $lead->id,
            'person_id' => $person->id,
            'candidate_id' => $candidate->id,
            'discovery_source' => $candidate->discovery_source,
            'platform' => $platform,
            'account_key' => $accountKey,
            'normalized_handle' => $handle,
            'thread_url' => $validThreadUrl,
            'priority' => OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST,
            'status' => OutreachBackfillCursor::STATUS_PENDING,
        ]);
    }

    protected function ensurePersonEmail(Person $person, string $email, ?int $teamId): void
    {
        $needle = strtolower(trim($email));
        if ($needle === '') {
            return;
        }

        $exists = Email::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('emailable_type', Person::class)
            ->where('emailable_id', $person->id)
            ->whereRaw('LOWER(address) = ?', [$needle])
            ->exists();

        if (! $exists) {
            Email::create([
                'external_id' => Uuid::uuid4()->toString(),
                'team_id' => $teamId,
                'emailable_type' => Person::class,
                'emailable_id' => $person->id,
                'address' => $needle,
                'primary' => true,
            ]);
        }
    }

    protected function resolvePersistableSocialValue(OutreachContactCandidate $candidate): ?string
    {
        $profileUrl = trim((string) ($candidate->profile_url ?? ''));
        if ($profileUrl !== '' && preg_match('#^https?://#i', $profileUrl) === 1) {
            return $profileUrl;
        }

        $handle = trim((string) ($candidate->normalized_handle ?? ''));
        if ($handle === '' || preg_match('/^(?:name|thread|urn):/i', $handle) === 1) {
            return null;
        }

        if (strtolower(trim((string) $candidate->platform)) === LinkedinCampaign::PLATFORM_LINKEDIN) {
            if (LinkedinCampaignRecipient::normalizeLinkedinUrl($handle) !== null) {
                return $handle;
            }

            if (preg_match('/^ac[ow]aa[a-z0-9_-]{8,}$/i', $handle) === 1) {
                return null;
            }

            return preg_match('/^[a-z0-9][a-z0-9._-]{1,120}$/i', $handle) === 1
                ? 'https://www.linkedin.com/in/'.rawurlencode(strtolower($handle)).'/'
                : null;
        }

        return $handle;
    }

    protected function socialColumnForPlatform(string $platform): ?string
    {
        return match (strtolower(trim($platform))) {
            LinkedinCampaign::PLATFORM_LINKEDIN => 'linkedin',
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'instagram',
            LinkedinCampaign::PLATFORM_FACEBOOK => 'facebook',
            LinkedinCampaign::PLATFORM_X => 'x_handle',
            LinkedinCampaign::PLATFORM_SKOOL => 'skool',
            default => null,
        };
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitDisplayName(string $name): array
    {
        $trimmed = trim($name);
        if ($trimmed === '') {
            return ['Unknown', ''];
        }

        if (str_contains($trimmed, '@') && ! str_contains($trimmed, ' ')) {
            $local = explode('@', $trimmed, 2)[0];
            $parts = preg_split('/[._-]+/', $local) ?: [$local];
            $first = ucfirst((string) ($parts[0] ?? $local));
            $last = count($parts) > 1 ? ucfirst(implode(' ', array_slice($parts, 1))) : '';

            return [$first, $last];
        }

        $parts = preg_split('/\s+/', $trimmed, 2) ?: [$trimmed];

        return [(string) $parts[0], (string) ($parts[1] ?? '')];
    }
}
