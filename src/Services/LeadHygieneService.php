<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Call;
use VentureDrake\LaravelCrm\Models\ChatConversation;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Lunch;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\OutreachAssetEvent;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class LeadHygieneService
{
    public const ISSUE_OPAQUE_URN_TITLE = 'opaque_urn_title';

    public const ISSUE_OPAQUE_URN_HANDLE = 'opaque_urn_handle';

    public const ISSUE_PLACEHOLDER_NAME = 'placeholder_inbound_name';

    public const ISSUE_POSSIBLE_DUPLICATE = 'possible_duplicate';

    /**
     * Regex matching LinkedIn opaque member IDs (e.g. ACoAAGKEcE0B9__G-ihxP5o9VCcpv9wL6h27kPg).
     */
    public const OPAQUE_LINKEDIN_URN_PATTERN = '/\bac[ow]aa[a-z0-9_-]{8,}\b/i';

    public static function extractOpaqueLinkedinUrn(?string $value): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }

        $decoded = rawurldecode($raw);
        if (preg_match(self::OPAQUE_LINKEDIN_URN_PATTERN, $decoded, $matches) === 1) {
            return strtolower($matches[0]);
        }

        return null;
    }

    public static function isOpaqueLinkedinHandle(?string $value): bool
    {
        return self::extractOpaqueLinkedinUrn($value) !== null;
    }

    public static function isPlaceholderInboundName(?string $value): bool
    {
        $clean = strtolower(trim((string) ($value ?? '')));
        if ($clean === '') {
            return false;
        }

        return (bool) preg_match(
            '/^(?:inbound\s+prospect(?:\s*\([^)]*inbound\))?|(?:linkedin|facebook|instagram|x|skool)\s+inbound(?:\s+lead)?|unknown\s+contact|conversation\s+list(?:\s*\([^)]*\))?|(?:linkedin\s+)?messaging(?:\s*\([^)]*\))?|inbox(?:\s*\([^)]*\))?)$/i',
            $clean
        );
    }

    /**
     * Find an existing Lead by opaque LinkedIn URN alias stored in channel_reachability,
     * or via prior OutreachActivity / OutreachBackfillCursor thread_url or handle records.
     *
     * @return array{lead: ?Lead, person: ?Person}
     */
    public function resolveLeadByOpaqueUrnOrThread(
        ?int $teamId,
        string $platform,
        ?string $rawHandle,
        ?string $threadUrl = null
    ): array {
        $opaqueUrn = self::extractOpaqueLinkedinUrn($rawHandle) ?? self::extractOpaqueLinkedinUrn($threadUrl);
        $cleanThreadUrl = trim((string) ($threadUrl ?? ''));

        if ($opaqueUrn !== null && Schema::hasColumn((new Lead)->getTable(), 'channel_reachability')) {
            $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->whereNotNull('channel_reachability')
                ->where('channel_reachability', 'like', '%'.$opaqueUrn.'%')
                ->orderByDesc('updated_at')
                ->first();

            if ($lead) {
                return ['lead' => $lead, 'person' => $this->loadPersonForLead($lead)];
            }
        }

        if ($cleanThreadUrl !== '' && Schema::hasTable((new OutreachActivity)->getTable())) {
            $activity = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->where('platform', $platform)
                ->where('thread_url', $cleanThreadUrl)
                ->whereNotNull('lead_id')
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->first();

            if ($activity && $activity->lead_id) {
                $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($activity->lead_id);
                if ($lead) {
                    return ['lead' => $lead, 'person' => $this->loadPersonForLead($lead)];
                }
            }
        }

        if (($cleanThreadUrl !== '' || $opaqueUrn !== null) && Schema::hasTable((new OutreachBackfillCursor)->getTable())) {
            $cursor = OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->where('platform', $platform)
                ->whereNotNull('lead_id')
                ->where(function (Builder $q) use ($cleanThreadUrl, $opaqueUrn) {
                    if ($cleanThreadUrl !== '') {
                        $q->where('thread_url', $cleanThreadUrl);
                    }
                    if ($opaqueUrn !== null) {
                        $method = $cleanThreadUrl !== '' ? 'orWhere' : 'where';
                        $q->{$method}('normalized_handle', $opaqueUrn);
                    }
                })
                ->orderByDesc('updated_at')
                ->first();

            if ($cursor && $cursor->lead_id) {
                $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($cursor->lead_id);
                if ($lead) {
                    return ['lead' => $lead, 'person' => $this->loadPersonForLead($lead)];
                }
            }
        }

        return ['lead' => null, 'person' => null];
    }

    /**
     * Persist a LinkedIn opaque URN alias onto a Lead's channel_reachability JSON
     * so future inbound thread syncs resolve deterministically to this Lead.
     */
    public function rememberLinkedinUrnAlias(Lead $lead, string $urn): void
    {
        $normalized = self::extractOpaqueLinkedinUrn($urn);
        if ($normalized === null || ! Schema::hasColumn($lead->getTable(), 'channel_reachability')) {
            return;
        }

        $reachability = is_array($lead->channel_reachability) ? $lead->channel_reachability : [];
        $linkedin = is_array($reachability['linkedin'] ?? null) ? $reachability['linkedin'] : [];
        $aliases = is_array($linkedin['urn_aliases'] ?? null) ? $linkedin['urn_aliases'] : [];

        if (! in_array($normalized, $aliases, true)) {
            $aliases[] = $normalized;
            $linkedin['urn_aliases'] = array_values(array_unique($aliases));
            $reachability['linkedin'] = $linkedin;
            $lead->forceFill(['channel_reachability' => $reachability])->saveQuietly();
        }
    }

    /**
     * Inspect a single Lead for naming defects and likely duplicate Leads in the same team.
     *
     * @return array{
     *     flagged: bool,
     *     issues: array<int, array{code: string, label: string, severity: string, detail: string}>,
     *     duplicate_candidates: array<int, array{lead_id: int, title: string, reason: string, score: int, url: ?string}>
     * }
     */
    public function inspectLead(Lead $lead): array
    {
        $lead->loadMissing(['person', 'emails']);
        $issues = $this->detectLocalNamingIssues($lead);
        $duplicates = $this->findDuplicateCandidatesForLead($lead);

        if ($duplicates !== []) {
            $top = $duplicates[0];
            $issues[] = [
                'code' => self::ISSUE_POSSIBLE_DUPLICATE,
                'label' => 'Possible Duplicate',
                'severity' => 'error',
                'detail' => sprintf(
                    'Matches #%d "%s" (%s).',
                    $top['lead_id'],
                    $top['title'],
                    $top['reason']
                ),
            ];
        }

        return [
            'flagged' => $issues !== [],
            'issues' => $issues,
            'duplicate_candidates' => $duplicates,
        ];
    }

    /**
     * Return all flagged Lead IDs for a team (or current query scope) for list filtering & badge counts.
     *
     * @return array<int, array{lead_id: int, title: string, issues: array<int, array{code: string, label: string, severity: string, detail: string}>, duplicate_candidates: array<int, array{lead_id: int, title: string, reason: string, score: int, url: ?string}>}>
     */
    public function auditTeam(?int $teamId = null, bool $includeConverted = false): array
    {
        $leads = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with(['person', 'emails'])
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->when(! $includeConverted, fn (Builder $q) => $q->whereNull('converted_at'))
            ->orderByDesc('id')
            ->get();

        if ($leads->isEmpty()) {
            return [];
        }

        $threadMap = $this->buildThreadUrlMap($leads->pluck('id')->all());
        $bySocialHandle = [];
        $byPersonName = [];
        $byEmail = [];
        $byThreadUrl = [];

        foreach ($leads as $lead) {
            foreach ($this->extractNormalizedSocialKeys($lead) as $key) {
                $bySocialHandle[$key][] = $lead;
            }

            $personNameKey = $this->normalizedPersonName($lead);
            if ($personNameKey !== null) {
                $byPersonName[$personNameKey][] = $lead;
            }

            foreach ($this->extractLeadEmails($lead) as $email) {
                $byEmail[$email][] = $lead;
            }

            foreach ($threadMap[$lead->id] ?? [] as $threadUrl) {
                $byThreadUrl[$threadUrl][] = $lead;
            }
        }

        $flagged = [];

        foreach ($leads as $lead) {
            $issues = $this->detectLocalNamingIssues($lead);
            $candidates = [];

            foreach ($this->extractNormalizedSocialKeys($lead) as $key) {
                foreach ($bySocialHandle[$key] ?? [] as $other) {
                    if ($other->id === $lead->id || (int) ($other->team_id ?? 0) !== (int) ($lead->team_id ?? 0)) {
                        continue;
                    }
                    $this->addCandidate($candidates, $other, 'shared social handle ('.$key.')', 100);
                }
            }

            foreach ($threadMap[$lead->id] ?? [] as $threadUrl) {
                foreach ($byThreadUrl[$threadUrl] ?? [] as $other) {
                    if ($other->id === $lead->id || (int) ($other->team_id ?? 0) !== (int) ($lead->team_id ?? 0)) {
                        continue;
                    }
                    $this->addCandidate($candidates, $other, 'shared messaging thread URL', 95);
                }
            }

            foreach ($this->extractLeadEmails($lead) as $email) {
                foreach ($byEmail[$email] ?? [] as $other) {
                    if ($other->id === $lead->id || (int) ($other->team_id ?? 0) !== (int) ($lead->team_id ?? 0)) {
                        continue;
                    }
                    $this->addCandidate($candidates, $other, 'shared email ('.$email.')', 90);
                }
            }

            $personNameKey = $this->normalizedPersonName($lead);
            if ($personNameKey !== null) {
                foreach ($byPersonName[$personNameKey] ?? [] as $other) {
                    if ($other->id === $lead->id || (int) ($other->team_id ?? 0) !== (int) ($lead->team_id ?? 0)) {
                        continue;
                    }
                    $this->addCandidate($candidates, $other, 'matching contact name', 75);
                }
            }

            $candidateList = $this->sortCandidates($candidates);

            if ($candidateList !== []) {
                $top = $candidateList[0];
                $issues[] = [
                    'code' => self::ISSUE_POSSIBLE_DUPLICATE,
                    'label' => 'Possible Duplicate',
                    'severity' => 'error',
                    'detail' => sprintf('Matches #%d "%s" (%s).', $top['lead_id'], $top['title'], $top['reason']),
                ];
            }

            if ($issues !== []) {
                $flagged[$lead->id] = [
                    'lead_id' => $lead->id,
                    'title' => (string) $lead->title,
                    'issues' => $issues,
                    'duplicate_candidates' => $candidateList,
                ];
            }
        }

        return $flagged;
    }

    /**
     * Transactionally merge a duplicate/bad-name Lead into a surviving target Lead.
     *
     * @return array{
     *     duplicate_id: int,
     *     target_id: int,
     *     outreach_activities_moved: int,
     *     campaign_recipients_moved: int,
     *     notes_moved: int,
     *     tasks_moved: int,
     *     urn_aliases_saved: array<int, string>
     * }
     */
    public function mergeLeadInto(Lead $duplicate, Lead $target, ?int $actorUserId = null): array
    {
        if ($duplicate->id === $target->id) {
            throw new \InvalidArgumentException('Cannot merge a lead into itself.');
        }

        if ($duplicate->team_id !== null && $target->team_id !== null && (int) $duplicate->team_id !== (int) $target->team_id) {
            throw new \InvalidArgumentException('Cannot merge leads across different teams.');
        }

        return DB::transaction(function () use ($duplicate, $target, $actorUserId): array {
            $duplicate->loadMissing('person');
            $target->loadMissing('person');

            $stats = [
                'duplicate_id' => (int) $duplicate->id,
                'target_id' => (int) $target->id,
                'outreach_activities_moved' => 0,
                'campaign_recipients_moved' => 0,
                'notes_moved' => 0,
                'tasks_moved' => 0,
                'urn_aliases_saved' => [],
            ];

            // 1. Preserve any opaque LinkedIn URNs as aliases on the target Lead before soft-deleting duplicate.
            $candidateUrns = array_filter([
                self::extractOpaqueLinkedinUrn($duplicate->title),
                self::extractOpaqueLinkedinUrn($duplicate->linkedin ?? null),
                self::extractOpaqueLinkedinUrn($duplicate->person?->linkedin ?? null),
                self::extractOpaqueLinkedinUrn($duplicate->person?->first_name ?? null),
            ]);
            foreach (array_values(array_unique($candidateUrns)) as $urn) {
                $this->rememberLinkedinUrnAlias($target, $urn);
                $stats['urn_aliases_saved'][] = $urn;
            }

            // 2. Backfill non-opaque social columns and organization_id onto target Lead when missing.
            foreach (['linkedin', 'instagram', 'facebook', 'x_handle', 'skool'] as $col) {
                if (! Schema::hasColumn($target->getTable(), $col)) {
                    continue;
                }
                $dupVal = trim((string) ($duplicate->{$col} ?? ''));
                $targetVal = trim((string) ($target->{$col} ?? ''));
                if ($targetVal === '' && $dupVal !== '' && ! ($col === 'linkedin' && self::isOpaqueLinkedinHandle($dupVal))) {
                    $target->forceFill([$col => $dupVal])->saveQuietly();
                }
            }
            if (empty($target->organization_id) && ! empty($duplicate->organization_id)) {
                $target->forceFill(['organization_id' => $duplicate->organization_id])->saveQuietly();
            }

            // 3. Reparent OutreachActivity rows (deduplicating on content_hash if target already has same message).
            if (Schema::hasTable((new OutreachActivity)->getTable())) {
                $existingHashes = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('lead_id', $target->id)
                    ->whereNotNull('content_hash')
                    ->pluck('content_hash')
                    ->all();
                $existingHashSet = array_flip($existingHashes);

                $dupActivities = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('lead_id', $duplicate->id)
                    ->get();

                foreach ($dupActivities as $act) {
                    if ($act->content_hash && isset($existingHashSet[$act->content_hash])) {
                        $act->delete();

                        continue;
                    }
                    $act->forceFill([
                        'lead_id' => $target->id,
                        'person_id' => $target->person_id ?? $act->person_id,
                    ])->saveQuietly();
                    $stats['outreach_activities_moved']++;
                }
            }

            // 4. Reparent LinkedinCampaignRecipient rows without duplicating campaign enrollment.
            if (Schema::hasTable((new LinkedinCampaignRecipient)->getTable())) {
                $targetCampaignIds = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('lead_id', $target->id)
                    ->pluck('linkedin_campaign_id')
                    ->all();
                $targetCampaignSet = array_flip($targetCampaignIds);

                $dupRecipients = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('lead_id', $duplicate->id)
                    ->get();

                foreach ($dupRecipients as $recipient) {
                    if (isset($targetCampaignSet[$recipient->linkedin_campaign_id])) {
                        $recipient->delete();

                        continue;
                    }
                    $recipient->forceFill(['lead_id' => $target->id])->saveQuietly();
                    $targetCampaignSet[$recipient->linkedin_campaign_id] = true;
                    $stats['campaign_recipients_moved']++;
                }
            }

            // 5. Reparent direct lead_id child tables when present.
            $directTables = [
                [OutreachBackfillCursor::class, 'lead_id', true],
                [OutreachReplyDraft::class, 'lead_id', false],
                [PreCallBooking::class, 'lead_id', false],
                [Opportunity::class, 'lead_id', false],
                [OutreachAsset::class, 'lead_id', false],
                [OutreachAssetEvent::class, 'lead_id', false],
                [ChatConversation::class, 'lead_id', false],
                [OutreachContactCandidate::class, 'promoted_lead_id', false],
            ];

            foreach ($directTables as [$modelClass, $fkCol, $alsoPerson]) {
                $instance = new $modelClass;
                if (! Schema::hasTable($instance->getTable()) || ! Schema::hasColumn($instance->getTable(), $fkCol)) {
                    continue;
                }
                $updates = [$fkCol => $target->id];
                if ($alsoPerson && $target->person_id && Schema::hasColumn($instance->getTable(), 'person_id')) {
                    $updates['person_id'] = $target->person_id;
                }
                $modelClass::withoutGlobalScopes()
                    ->where($fkCol, $duplicate->id)
                    ->update($updates);
            }

            // 6. Reparent polymorphic relations attached to Lead.
            $morphSpecs = [
                [Note::class, 'noteable_type', 'noteable_id', 'notes_moved'],
                [Task::class, 'taskable_type', 'taskable_id', 'tasks_moved'],
                [Call::class, 'callable_type', 'callable_id', null],
                [Meeting::class, 'meetingable_type', 'meetingable_id', null],
                [Lunch::class, 'lunchable_type', 'lunchable_id', null],
                [Activity::class, 'timelineable_type', 'timelineable_id', null],
                [Email::class, 'emailable_type', 'emailable_id', null],
                [Phone::class, 'phoneable_type', 'phoneable_id', null],
                [Address::class, 'addressable_type', 'addressable_id', null],
            ];

            $leadMorph = $duplicate->getMorphClass();
            foreach ($morphSpecs as [$modelClass, $typeCol, $idCol, $statKey]) {
                $instance = new $modelClass;
                if (! Schema::hasTable($instance->getTable())) {
                    continue;
                }
                $moved = $modelClass::withoutGlobalScopes()
                    ->where($typeCol, $leadMorph)
                    ->where($idCol, $duplicate->id)
                    ->update([$idCol => $target->id]);

                if ($statKey !== null) {
                    $stats[$statKey] = (int) $moved;
                }
            }

            // 7. Soft-delete duplicate Lead, then merge duplicate Person credentials & relations into target Person.
            $dupPerson = $duplicate->person;
            if ($actorUserId !== null && Schema::hasColumn($duplicate->getTable(), 'user_deleted_id')) {
                $duplicate->forceFill(['user_deleted_id' => $actorUserId])->saveQuietly();
            }
            $duplicate->delete();

            if ($dupPerson && $target->person && $dupPerson->id !== $target->person->id) {
                $stillReferenced = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('person_id', $dupPerson->id)
                    ->exists();
                if (! $stillReferenced) {
                    $this->mergePersonInto($dupPerson, $target->person, $actorUserId);
                }
            } elseif (
                $dupPerson
                && $dupPerson->id !== $target->person_id
                && (self::isOpaqueLinkedinHandle($dupPerson->first_name) || self::isPlaceholderInboundName($dupPerson->name))
            ) {
                $stillReferenced = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('person_id', $dupPerson->id)
                    ->exists();
                if (! $stillReferenced) {
                    $dupPerson->delete();
                }
            }

            return $stats;
        });
    }

    /**
     * Merge a duplicate Person into a surviving target Person, aggregating all emails, phones,
     * addresses, social handles, deals, meetings, outreach activities, notes, and tasks.
     *
     * @return array{emails_moved: int, phones_moved: int, deals_moved: int, meetings_moved: int}
     */
    public function mergePersonInto(Person $duplicate, Person $target, ?int $actorUserId = null): array
    {
        if ($duplicate->id === $target->id) {
            return ['emails_moved' => 0, 'phones_moved' => 0, 'deals_moved' => 0, 'meetings_moved' => 0];
        }

        return DB::transaction(function () use ($duplicate, $target, $actorUserId): array {
            $stats = [
                'emails_moved' => 0,
                'phones_moved' => 0,
                'deals_moved' => 0,
                'meetings_moved' => 0,
            ];

            // Backfill missing social handles & organization_id on target Person
            foreach (['linkedin', 'instagram', 'facebook', 'x_handle', 'skool'] as $col) {
                if (! Schema::hasColumn($target->getTable(), $col)) {
                    continue;
                }
                $dupVal = trim((string) ($duplicate->{$col} ?? ''));
                $targetVal = trim((string) ($target->{$col} ?? ''));
                if ($targetVal === '' && $dupVal !== '' && ! ($col === 'linkedin' && self::isOpaqueLinkedinHandle($dupVal))) {
                    $target->forceFill([$col => $dupVal])->saveQuietly();
                }
            }
            if (empty($target->organization_id) && ! empty($duplicate->organization_id)) {
                $target->forceFill(['organization_id' => $duplicate->organization_id])->saveQuietly();
            }

            // Move & deduplicate Email rows
            if (Schema::hasTable((new Email)->getTable())) {
                $existingEmails = Email::withoutGlobalScopes()
                    ->where('emailable_type', Person::class)
                    ->where('emailable_id', $target->id)
                    ->pluck('address')
                    ->map(fn ($a) => strtolower(trim((string) $a)))
                    ->all();
                $existingSet = array_flip($existingEmails);
                $targetHasPrimary = $existingEmails !== [];

                $dupEmails = Email::withoutGlobalScopes()
                    ->where('emailable_type', Person::class)
                    ->where('emailable_id', $duplicate->id)
                    ->get();

                foreach ($dupEmails as $email) {
                    $addr = strtolower(trim((string) ($email->address ?? '')));
                    if ($addr === '' || isset($existingSet[$addr])) {
                        $email->delete();

                        continue;
                    }
                    $email->forceFill([
                        'emailable_id' => $target->id,
                        'primary' => $targetHasPrimary ? 0 : 1,
                    ])->saveQuietly();
                    $targetHasPrimary = true;
                    $existingSet[$addr] = true;
                    $stats['emails_moved']++;
                }
            }

            // Move & deduplicate Phone rows
            if (Schema::hasTable((new Phone)->getTable())) {
                $existingPhones = Phone::withoutGlobalScopes()
                    ->where('phoneable_type', Person::class)
                    ->where('phoneable_id', $target->id)
                    ->pluck('number')
                    ->map(fn ($n) => preg_replace('/\D+/', '', (string) $n))
                    ->all();
                $phoneSet = array_flip(array_filter($existingPhones));

                $dupPhones = Phone::withoutGlobalScopes()
                    ->where('phoneable_type', Person::class)
                    ->where('phoneable_id', $duplicate->id)
                    ->get();

                foreach ($dupPhones as $phone) {
                    $digits = preg_replace('/\D+/', '', (string) ($phone->number ?? ''));
                    if ($digits === '' || isset($phoneSet[$digits])) {
                        $phone->delete();

                        continue;
                    }
                    $phone->forceFill(['phoneable_id' => $target->id])->saveQuietly();
                    $phoneSet[$digits] = true;
                    $stats['phones_moved']++;
                }
            }

            // Reparent direct person_id tables
            $personDirectTables = [
                [Deal::class, 'person_id', 'deals_moved'],
                [OutreachActivity::class, 'person_id', null],
                [OutreachBackfillCursor::class, 'person_id', null],
                [PreCallBooking::class, 'person_id', null],
            ];
            foreach ($personDirectTables as [$modelClass, $col, $statKey]) {
                $instance = new $modelClass;
                if (! Schema::hasTable($instance->getTable()) || ! Schema::hasColumn($instance->getTable(), $col)) {
                    continue;
                }
                $moved = $modelClass::withoutGlobalScopes()
                    ->where($col, $duplicate->id)
                    ->update([$col => $target->id]);
                if ($statKey !== null) {
                    $stats[$statKey] = (int) $moved;
                }
            }

            // Reparent polymorphic relations on Person
            $personMorphSpecs = [
                [Meeting::class, 'meetingable_type', 'meetingable_id', 'meetings_moved'],
                [Note::class, 'noteable_type', 'noteable_id', null],
                [Task::class, 'taskable_type', 'taskable_id', null],
                [Call::class, 'callable_type', 'callable_id', null],
                [Lunch::class, 'lunchable_type', 'lunchable_id', null],
                [Activity::class, 'timelineable_type', 'timelineable_id', null],
                [Address::class, 'addressable_type', 'addressable_id', null],
            ];
            $personMorph = $duplicate->getMorphClass();
            foreach ($personMorphSpecs as [$modelClass, $typeCol, $idCol, $statKey]) {
                $instance = new $modelClass;
                if (! Schema::hasTable($instance->getTable())) {
                    continue;
                }
                $moved = $modelClass::withoutGlobalScopes()
                    ->where($typeCol, $personMorph)
                    ->where($idCol, $duplicate->id)
                    ->update([$idCol => $target->id]);
                if ($statKey !== null) {
                    $stats[$statKey] = (int) $moved;
                }
            }

            if ($actorUserId !== null && Schema::hasColumn($duplicate->getTable(), 'user_deleted_id')) {
                $duplicate->forceFill(['user_deleted_id' => $actorUserId])->saveQuietly();
            }
            $duplicate->delete();

            return $stats;
        });
    }

    /**
     * Deterministically auto-merge high-confidence duplicate Leads and orphaned duplicate People
     * into their canonical surviving record, aggregating all credentials.
     *
     * @return array{clusters: int, leads_merged: int, people_merged: int, actions: array<int, array<string, mixed>>}
     */
    public function autoMergeSafeDuplicates(?int $teamId = null, bool $dryRun = true, ?int $actorUserId = null): array
    {
        $flagged = $this->auditTeam($teamId, true);
        $actions = [];
        $clusters = 0;
        $leadsMerged = 0;
        $peopleMerged = 0;

        // Build adjacency list of safe merge pairs
        $adj = [];
        $allLeadIds = [];
        foreach ($flagged as $leadId => $item) {
            foreach ($item['duplicate_candidates'] as $cand) {
                $otherId = (int) $cand['lead_id'];
                $reason = (string) $cand['reason'];
                $isSafe = str_starts_with($reason, 'shared social handle')
                    || str_starts_with($reason, 'shared messaging thread')
                    || str_starts_with($reason, 'shared email')
                    || str_starts_with($reason, 'matching contact name');

                if (! $isSafe) {
                    continue;
                }
                $adj[$leadId][$otherId] = $reason;
                $adj[$otherId][$leadId] = $reason;
                $allLeadIds[$leadId] = true;
                $allLeadIds[$otherId] = true;
            }
        }

        if ($allLeadIds !== []) {
            $leadsById = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with(['person', 'emails'])
                ->whereIn('id', array_keys($allLeadIds))
                ->get()
                ->keyBy('id');

            $visited = [];
            foreach (array_keys($adj) as $startId) {
                if (isset($visited[$startId])) {
                    continue;
                }
                $component = [];
                $queue = [$startId];
                $visited[$startId] = true;
                while ($queue !== []) {
                    $cur = array_shift($queue);
                    $component[] = $cur;
                    foreach (array_keys($adj[$cur] ?? []) as $nbr) {
                        if (! isset($visited[$nbr])) {
                            $visited[$nbr] = true;
                            $queue[] = $nbr;
                        }
                    }
                }

                $models = collect($component)->map(fn ($id) => $leadsById->get($id))->filter()->values();
                if ($models->count() < 2) {
                    continue;
                }

                // Pick canonical survivor: richest (LinkedIn + email + org + non-discovery + oldest id)
                $sorted = $models->sort(function (Lead $a, Lead $b): int {
                    $scoreDiff = $this->canonicalSurvivorScore($b) <=> $this->canonicalSurvivorScore($a);

                    return $scoreDiff !== 0 ? $scoreDiff : $a->id <=> $b->id;
                })->values();

                /** @var Lead $survivor */
                $survivor = $sorted->first();
                $duplicates = $sorted->slice(1);
                $clusters++;

                foreach ($duplicates as $dup) {
                    $reason = $adj[$dup->id][$survivor->id] ?? 'duplicate cluster';
                    if (! $dryRun) {
                        $this->mergeLeadInto($dup, $survivor, $actorUserId);
                    }
                    $leadsMerged++;
                    $actions[] = [
                        'kind' => 'lead_merge',
                        'duplicate_id' => (int) $dup->id,
                        'duplicate_title' => (string) $dup->title,
                        'target_id' => (int) $survivor->id,
                        'target_title' => (string) $survivor->title,
                        'reason' => $reason,
                    ];
                }
            }
        }

        // Also merge standalone duplicate People (no active Lead) into canonical Person with same full name
        $people = Person::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->get(['id', 'first_name', 'last_name', 'linkedin', 'organization_id', 'team_id']);

        $activeLeadPersonIds = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereNotNull('person_id')
            ->pluck('person_id')
            ->flip()
            ->all();

        $resolver = app(ContactIdentityResolver::class);
        $peopleByName = [];
        foreach ($people as $p) {
            $norm = $resolver->normalizePersonName(trim((string) ($p->first_name ?? '')).' '.trim((string) ($p->last_name ?? '')));
            if ($norm !== null) {
                $peopleByName[$norm][] = $p;
            }
        }

        foreach ($peopleByName as $normName => $group) {
            if (count($group) < 2) {
                continue;
            }

            // Pick canonical Person: one that has an active Lead (and oldest id)
            usort($group, function (Person $a, Person $b) use ($activeLeadPersonIds): int {
                $aHasLead = isset($activeLeadPersonIds[$a->id]) ? 1 : 0;
                $bHasLead = isset($activeLeadPersonIds[$b->id]) ? 1 : 0;
                if ($aHasLead !== $bHasLead) {
                    return $bHasLead <=> $aHasLead;
                }

                return $a->id <=> $b->id;
            });

            $canonical = $group[0];
            foreach (array_slice($group, 1) as $dupPerson) {
                if (isset($activeLeadPersonIds[$dupPerson->id])) {
                    continue;
                }
                if (! $dryRun) {
                    $this->mergePersonInto($dupPerson, $canonical, $actorUserId);
                }
                $peopleMerged++;
                $actions[] = [
                    'kind' => 'person_merge',
                    'duplicate_id' => (int) $dupPerson->id,
                    'duplicate_title' => trim($dupPerson->first_name.' '.$dupPerson->last_name),
                    'target_id' => (int) $canonical->id,
                    'target_title' => trim($canonical->first_name.' '.$canonical->last_name),
                    'reason' => 'duplicate standalone person ('.$normName.')',
                ];
            }
        }

        return [
            'clusters' => $clusters,
            'leads_merged' => $leadsMerged,
            'people_merged' => $peopleMerged,
            'actions' => $actions,
        ];
    }

    protected function canonicalSurvivorScore(Lead $lead): int
    {
        $score = 0;
        $title = (string) ($lead->title ?? '');
        $desc = (string) ($lead->description ?? '');

        if (! self::isOpaqueLinkedinHandle($title) && ! self::isPlaceholderInboundName($title)) {
            $score += 30;
        }
        $li = trim((string) ($lead->linkedin ?? ($lead->person?->linkedin ?? '')));
        if ($li !== '' && ! self::isOpaqueLinkedinHandle($li)) {
            $score += 25;
        }
        if ($this->extractLeadEmails($lead) !== []) {
            $score += 15;
        }
        if (! empty($lead->organization_id) || ! empty($lead->person?->organization_id)) {
            $score += 15;
        }
        if (! empty($lead->lead_source_id)) {
            $score += 10;
        }
        if (str_contains($desc, 'Auto-promoted by Zero-Touch Discovery')) {
            $score -= 20;
        }

        return $score;
    }

    /**
     * @return array<int, array{code: string, label: string, severity: string, detail: string}>
     */
    protected function detectLocalNamingIssues(Lead $lead): array
    {
        $issues = [];
        $title = trim((string) ($lead->title ?? ''));
        $linkedin = trim((string) ($lead->linkedin ?? ''));
        $personLinkedin = trim((string) ($lead->person?->linkedin ?? ''));
        $personName = trim((string) ($lead->person?->name ?? ''));

        if (self::isOpaqueLinkedinHandle($title)) {
            $issues[] = [
                'code' => self::ISSUE_OPAQUE_URN_TITLE,
                'label' => 'Bad Name (LinkedIn URN)',
                'severity' => 'error',
                'detail' => 'Lead title contains an opaque LinkedIn member ID instead of the contact name.',
            ];
        }

        if (self::isOpaqueLinkedinHandle($linkedin) || self::isOpaqueLinkedinHandle($personLinkedin)) {
            $issues[] = [
                'code' => self::ISSUE_OPAQUE_URN_HANDLE,
                'label' => 'Opaque LinkedIn URN',
                'severity' => 'warning',
                'detail' => 'Stored LinkedIn handle is an encoded member URN (ACoAA...) rather than a vanity profile URL.',
            ];
        }

        if (self::isPlaceholderInboundName($title) || self::isPlaceholderInboundName($personName)) {
            $issues[] = [
                'code' => self::ISSUE_PLACEHOLDER_NAME,
                'label' => 'Placeholder Name',
                'severity' => 'warning',
                'detail' => 'Lead or contact uses a generic inbound fallback name and needs renaming or merging.',
            ];
        }

        return $issues;
    }

    /**
     * @return array<int, array{lead_id: int, title: string, reason: string, score: int, url: ?string}>
     */
    protected function findDuplicateCandidatesForLead(Lead $lead): array
    {
        $teamId = $lead->team_id;
        $candidates = [];

        $baseQuery = fn () => Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with('person')
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->where('id', '!=', $lead->id)
            ->whereNull('converted_at');

        // 1. Shared social handle across platforms
        $socialKeys = $this->extractNormalizedSocialKeys($lead);
        foreach ($socialKeys as $key) {
            [$platform, $slug] = explode(':', $key, 2);
            $col = $this->columnForPlatform($platform);
            if ($col === null || ! Schema::hasColumn($lead->getTable(), $col)) {
                continue;
            }
            $matches = $baseQuery()->where($col, 'like', '%'.$slug.'%')->limit(10)->get();
            foreach ($matches as $other) {
                if (in_array($key, $this->extractNormalizedSocialKeys($other), true)) {
                    $this->addCandidate($candidates, $other, 'shared social handle ('.$key.')', 100);
                }
            }
        }

        // 2. Shared messaging thread URL
        $threadUrls = $this->buildThreadUrlMap([$lead->id])[$lead->id] ?? [];
        if ($threadUrls !== [] && Schema::hasTable((new OutreachActivity)->getTable())) {
            $otherLeadIds = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->whereIn('thread_url', $threadUrls)
                ->whereNotNull('lead_id')
                ->where('lead_id', '!=', $lead->id)
                ->distinct()
                ->pluck('lead_id')
                ->all();

            if ($otherLeadIds !== []) {
                foreach ($baseQuery()->whereIn('id', $otherLeadIds)->get() as $other) {
                    $this->addCandidate($candidates, $other, 'shared messaging thread URL', 95);
                }
            }
        }

        // 3. Shared email address
        $emails = $this->extractLeadEmails($lead);
        if ($emails !== [] && Schema::hasTable((new Email)->getTable()) && ! config('laravel-crm.encrypt_db_fields', false)) {
            $emailRows = Email::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->whereIn(DB::raw('LOWER(address)'), $emails)
                ->get();

            $personIds = $emailRows->where('emailable_type', Person::class)->pluck('emailable_id')->all();
            $leadIds = $emailRows->where('emailable_type', Lead::class)->pluck('emailable_id')->all();

            if ($personIds !== [] || $leadIds !== []) {
                $matches = $baseQuery()
                    ->where(function (Builder $q) use ($personIds, $leadIds) {
                        if ($leadIds !== []) {
                            $q->whereIn('id', $leadIds);
                        }
                        if ($personIds !== []) {
                            $method = $leadIds !== [] ? 'orWhereIn' : 'whereIn';
                            $q->{$method}('person_id', $personIds);
                        }
                    })
                    ->limit(10)
                    ->get();

                foreach ($matches as $other) {
                    $this->addCandidate($candidates, $other, 'shared email address', 90);
                }
            }
        }

        // 4. Matching contact full name (non-generic, 2+ tokens)
        $personName = $this->normalizedPersonName($lead);
        if ($personName !== null) {
            [$first, $rest] = array_pad(explode(' ', $personName, 2), 2, '');
            if ($first !== '' && $rest !== '') {
                $matches = $baseQuery()
                    ->whereHas('person', function (Builder $q) use ($first, $rest) {
                        $q->whereRaw('LOWER(TRIM(first_name)) = ?', [$first])
                            ->whereRaw('LOWER(TRIM(last_name)) = ?', [$rest]);
                    })
                    ->limit(10)
                    ->get();

                foreach ($matches as $other) {
                    $this->addCandidate($candidates, $other, 'matching contact name', 75);
                }
            }
        }

        return $this->sortCandidates($candidates);
    }

    /**
     * @return array<int, string>
     */
    protected function extractNormalizedSocialKeys(Lead $lead): array
    {
        $keys = [];
        $platforms = [
            LinkedinCampaign::PLATFORM_LINKEDIN => ['linkedin'],
            LinkedinCampaign::PLATFORM_INSTAGRAM => ['instagram'],
            LinkedinCampaign::PLATFORM_FACEBOOK => ['facebook'],
            LinkedinCampaign::PLATFORM_X => ['x_handle'],
            LinkedinCampaign::PLATFORM_SKOOL => ['skool'],
        ];

        foreach ($platforms as $platform => $cols) {
            foreach ($cols as $col) {
                foreach ([$lead->{$col} ?? null, $lead->person?->{$col} ?? null] as $raw) {
                    $val = trim((string) ($raw ?? ''));
                    if ($val === '') {
                        continue;
                    }
                    $normalized = LinkedinCampaignRecipient::normalizeProfileUrl($platform, $val);
                    if ($normalized !== null && $normalized !== '') {
                        $keys[] = $platform.':'.$normalized;
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    protected function normalizedPersonName(Lead $lead): ?string
    {
        $raw = trim((string) ($lead->person?->name ?? ''));
        if ($raw === '' || self::isPlaceholderInboundName($raw) || self::isOpaqueLinkedinHandle($raw)) {
            return null;
        }

        $collapsed = strtolower((string) preg_replace('/\s+/', ' ', $raw));
        if (substr_count($collapsed, ' ') < 1 || mb_strlen($collapsed) < 4) {
            return null;
        }

        return $collapsed;
    }

    /**
     * @return array<int, string>
     */
    protected function extractLeadEmails(Lead $lead): array
    {
        $emails = [];
        foreach ([$lead->emails, $lead->person?->emails] as $collection) {
            if (! $collection instanceof Collection) {
                continue;
            }
            foreach ($collection as $email) {
                $addr = strtolower(trim((string) ($email->address ?? '')));
                if ($addr !== '' && str_contains($addr, '@')) {
                    $emails[] = $addr;
                }
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * @param  array<int, int>  $leadIds
     * @return array<int, array<int, string>>
     */
    protected function buildThreadUrlMap(array $leadIds): array
    {
        if ($leadIds === [] || ! Schema::hasTable((new OutreachActivity)->getTable())) {
            return [];
        }

        $rows = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->whereIn('lead_id', $leadIds)
            ->whereNotNull('thread_url')
            ->where('thread_url', '!=', '')
            ->select(['lead_id', 'thread_url'])
            ->distinct()
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $url = trim((string) $row->thread_url);
            if ($url !== '') {
                $map[(int) $row->lead_id][] = $url;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, array{lead_id: int, title: string, reason: string, score: int, url: ?string}>  $candidates
     */
    protected function addCandidate(array &$candidates, Lead $other, string $reason, int $score): void
    {
        $id = (int) $other->id;
        if (isset($candidates[$id]) && $candidates[$id]['score'] >= $score) {
            return;
        }

        // Prefer non-opaque, cleanly named leads as merge targets.
        $adjustedScore = $score;
        if (self::isOpaqueLinkedinHandle($other->title) || self::isPlaceholderInboundName($other->title)) {
            $adjustedScore -= 20;
        }

        $url = null;
        if (Route::has('laravel-crm.leads.show')) {
            try {
                $url = route('laravel-crm.leads.show', $other);
            } catch (\Throwable) {
                $url = null;
            }
        }

        $candidates[$id] = [
            'lead_id' => $id,
            'title' => (string) $other->title,
            'reason' => $reason,
            'score' => $adjustedScore,
            'url' => $url,
        ];
    }

    /**
     * @param  array<int, array{lead_id: int, title: string, reason: string, score: int, url: ?string}>  $candidates
     * @return array<int, array{lead_id: int, title: string, reason: string, score: int, url: ?string}>
     */
    protected function sortCandidates(array $candidates): array
    {
        $list = array_values($candidates);
        usort($list, fn (array $a, array $b) => $b['score'] <=> $a['score'] ?: $a['lead_id'] <=> $b['lead_id']);

        return array_slice($list, 0, 5);
    }

    protected function columnForPlatform(string $platform): ?string
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_LINKEDIN => 'linkedin',
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'instagram',
            LinkedinCampaign::PLATFORM_FACEBOOK => 'facebook',
            LinkedinCampaign::PLATFORM_X => 'x_handle',
            LinkedinCampaign::PLATFORM_SKOOL => 'skool',
            default => null,
        };
    }

    protected function loadPersonForLead(Lead $lead): ?Person
    {
        return $lead->person_id
            ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id)
            : null;
    }
}
