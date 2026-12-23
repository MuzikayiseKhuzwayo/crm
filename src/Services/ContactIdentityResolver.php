<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class ContactIdentityResolver
{
    public const FREEMAIL_DOMAINS = [
        'gmail.com',
        'googlemail.com',
        'yahoo.com',
        'yahoo.co.uk',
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

    public const IGNORED_EMAILS = [
        'boardy@boardy.ai',
        'calendar-notification@google.com',
    ];

    public const IGNORED_EMAIL_PREFIXES = [
        'noreply@',
        'no-reply@',
        'donotreply@',
        'do-not-reply@',
        'calendar-notification@',
        'notifications@',
        'mailer-daemon@',
        'postmaster@',
        'bounce@',
        'bounces@',
    ];

    public const GENERIC_LOCAL_PARTS = [
        'info',
        'hello',
        'hi',
        'contact',
        'sales',
        'support',
        'admin',
        'team',
        'office',
        'enquiries',
        'inquiries',
        'help',
        'billing',
        'accounts',
        'careers',
        'hr',
        'marketing',
        'press',
        'media',
        'webmaster',
        'booking',
        'bookings',
        'calendar',
        'events',
    ];

    public const GENERIC_ORG_TOKENS = [
        'group',
        'global',
        'cloud',
        'meeting',
        'call',
        'team',
        'intro',
        'catchup',
        'follow',
        'session',
        'startup',
        'business',
        'consulting',
        'automation',
        'demo',
        'review',
        'prep',
        'check',
        'focus',
        'time',
        'reminder',
        'podcast',
        'episode',
        'tender',
        'platform',
        'digital',
        'services',
        'solutions',
        'ventures',
        'partners',
        'studio',
        'studios',
        'agency',
        'online',
        'briefing',
        'discovery',
        'scoping',
        'pilot',
        'outbound',
        'inbound',
        'lead',
        'leads',
        'client',
        'clients',
        'project',
        'management',
        'contact',
        'centre',
        'center',
        'service',
        'provider',
        'solution',
        'network',
        'media',
        'ventures',
        'capital',
        'holdings',
        'enterprise',
        'enterprises',
        'systems',
        'tech',
        'technology',
        'technologies',
        'digital',
        'international',
        'global',
        'africa',
        'south',
        'north',
        'east',
        'west',
        'marketing',
        'sales',
        'finance',
        'legal',
        'office',
        'company',
        'business',
        'startup',
        'venture',
        'studio',
        'design',
        'works',
        'labs',
        'point',
        'first',
        'prime',
        'direct',
        'smart',
        'future',
        'growth',
        'value',
        'trust',
        'core',
        'edge',
        'peak',
        'link',
        'hub',
        'box',
        'one',
    ];

    /**
     * Collect workspace-owned emails, names, and LinkedIn slugs so the owner/team is never matched as a prospect.
     *
     * @return array{emails: array<string, true>, names: array<string, true>, first_names: array<string, true>, linkedin_slugs: array<string, true>, org_names: array<string, true>}
     */
    public function workspaceOwnContext(?int $teamId = null, ?string $accountLabel = null): array
    {
        $emails = [];
        $names = [];
        $firstNames = [];
        $linkedinSlugs = [];
        $orgNames = [];

        if ($accountLabel !== null && filter_var(trim($accountLabel), FILTER_VALIDATE_EMAIL)) {
            $emails[strtolower(trim($accountLabel))] = true;
        }

        $mailFrom = config('mail.from.address');
        if (is_string($mailFrom) && filter_var(trim($mailFrom), FILTER_VALIDATE_EMAIL)) {
            $emails[strtolower(trim($mailFrom))] = true;
        }

        if (Schema::hasTable((new EmailAccount)->getTable())) {
            $accQuery = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)->where('is_active', true);
            if ($teamId !== null) {
                $accQuery->where('team_id', $teamId);
            }
            foreach ($accQuery->get(['from_email', 'name']) as $acc) {
                $addr = strtolower(trim((string) ($acc->from_email ?? '')));
                if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                    $emails[$addr] = true;
                }
                $accName = $this->normalizeText((string) ($acc->name ?? ''));
                if ($accName !== '' && mb_strlen($accName) >= 4) {
                    $orgNames[$accName] = true;
                }
            }
        }

        // Include stored ICS feed labels that are email addresses (e.g. personal Gmail calendar)
        if (Schema::hasTable((new Setting)->getTable())) {
            try {
                foreach (app(CalendarSyncService::class)->storedTeamFeeds($teamId) as $feed) {
                    $label = strtolower(trim((string) ($feed['label'] ?? '')));
                    if ($label !== '' && filter_var($label, FILTER_VALIDATE_EMAIL)) {
                        $emails[$label] = true;
                    }
                }
            } catch (\Throwable) {
                // Ignore if settings cannot be decrypted in test fixtures
            }
        }

        // Include CRM Users in this team (or all users in single-tenant)
        if (Schema::hasTable('users')) {
            try {
                $userQuery = DB::table('users');
                if ($teamId !== null && Schema::hasColumn('users', 'current_team_id')) {
                    $userQuery->where(function ($q) use ($teamId) {
                        $q->where('current_team_id', $teamId)->orWhereNull('current_team_id');
                    });
                }
                $cols = ['name', 'email'];
                foreach ($userQuery->limit(50)->get($cols) as $u) {
                    $uEmail = strtolower(trim((string) ($u->email ?? '')));
                    if ($uEmail !== '' && filter_var($uEmail, FILTER_VALIDATE_EMAIL)) {
                        $emails[$uEmail] = true;
                    }
                    $uName = $this->normalizeText((string) ($u->name ?? ''));
                    if ($uName !== '') {
                        $names[$uName] = true;
                        $tokens = explode(' ', $uName);
                        if ($tokens[0] !== '' && mb_strlen($tokens[0]) >= 3) {
                            $firstNames[$tokens[0]] = true;
                            // Common short nickname prefix (e.g. "muzikayise" -> "muzi")
                            if (mb_strlen($tokens[0]) >= 6) {
                                $short = mb_substr($tokens[0], 0, 4);
                                $firstNames[$short] = true;
                                if (count($tokens) >= 2) {
                                    $names[$short.' '.$tokens[count($tokens) - 1]] = true;
                                }
                            }
                        }
                        if (count($tokens) >= 2) {
                            $linkedinSlugs[$tokens[0].'-'.$tokens[count($tokens) - 1]] = true;
                        }
                    }
                }
            } catch (\Throwable) {
                // Ignore if users table schema differs
            }
        }

        // Also collect emails belonging to any CRM Person whose name matches a workspace User
        // (e.g. personal Gmail or secondary work email stored on an internal owner Person row)
        if ($names !== [] && Schema::hasTable((new Person)->getTable())) {
            try {
                $ownerPersonIds = [];
                $people = Person::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                    ->get(['id', 'first_name', 'last_name']);
                foreach ($people as $p) {
                    $pFull = $this->normalizeText(trim((string) ($p->first_name ?? '')).' '.trim((string) ($p->last_name ?? '')));
                    if ($pFull === '') {
                        continue;
                    }
                    foreach (array_keys($names) as $ownFullName) {
                        if ($pFull === $ownFullName || str_starts_with($pFull, $ownFullName.' ')) {
                            $ownerPersonIds[] = (int) $p->id;
                            break;
                        }
                    }
                }
                if ($ownerPersonIds !== [] && Schema::hasTable((new Email)->getTable())) {
                    $ownerEmails = Email::withoutGlobalScope(BelongsToTeamsScope::class)
                        ->where('emailable_type', Person::class)
                        ->whereIn('emailable_id', $ownerPersonIds)
                        ->pluck('address');
                    foreach ($ownerEmails as $oe) {
                        $addr = strtolower(trim((string) $oe));
                        if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                            $emails[$addr] = true;
                        }
                    }
                }
            } catch (\Throwable) {
                // Ignore in minimal test schemas
            }
        }

        return [
            'emails' => $emails,
            'names' => $names,
            'first_names' => $firstNames,
            'linkedin_slugs' => $linkedinSlugs,
            'org_names' => $orgNames,
            'owner_person_ids' => $ownerPersonIds ?? [],
        ];
    }

    /**
     * Build a team-scoped multi-signal contact index preferring canonical Leads over duplicates.
     *
     * @return array<string, mixed>
     */
    public function buildIndex(?int $teamId = null): array
    {
        $byEmail = [];
        $byLinkedin = [];
        $byDomain = [];
        $byFullName = [];
        $byFirstName = [];
        $byOrgName = [];
        $peopleMeta = [];

        $leadsQuery = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId));

        $leadCols = ['id', 'title', 'person_id', 'organization_id', 'converted_at', 'team_id'];
        foreach (['linkedin', 'channel_reachability'] as $optCol) {
            if (Schema::hasColumn((new Lead)->getTable(), $optCol)) {
                $leadCols[] = $optCol;
            }
        }
        $leads = $leadsQuery->get($leadCols);

        // Identify leads/people with deals or pre-call bookings for canonical priority
        $leadDealCounts = [];
        $personDealCounts = [];
        if (Schema::hasTable((new Deal)->getTable())) {
            $deals = Deal::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->get(['person_id', 'lead_id']);
            foreach ($deals as $d) {
                if (! empty($d->lead_id)) {
                    $leadDealCounts[(int) $d->lead_id] = ($leadDealCounts[(int) $d->lead_id] ?? 0) + 1;
                }
                if (! empty($d->person_id)) {
                    $personDealCounts[(int) $d->person_id] = ($personDealCounts[(int) $d->person_id] ?? 0) + 1;
                }
            }
        }

        $leadBookingCounts = [];
        if (Schema::hasTable((new PreCallBooking)->getTable())) {
            $bookings = PreCallBooking::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->get(['lead_id']);
            foreach ($bookings as $b) {
                if (! empty($b->lead_id)) {
                    $leadBookingCounts[(int) $b->lead_id] = ($leadBookingCounts[(int) $b->lead_id] ?? 0) + 1;
                }
            }
        }

        $orgNamesById = [];
        if (Schema::hasTable((new Organization)->getTable())) {
            $orgs = Organization::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
                ->get(['id', 'name']);
            foreach ($orgs as $org) {
                $orgNamesById[(int) $org->id] = trim((string) ($org->name ?? ''));
            }
        }

        $personCols = ['id', 'first_name', 'last_name', 'organization_id', 'team_id'];
        if (Schema::hasColumn((new Person)->getTable(), 'linkedin')) {
            $personCols[] = 'linkedin';
        }
        $people = Person::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->get($personCols)
            ->keyBy('id');

        $emails = Email::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))
            ->whereIn('emailable_type', [Person::class, Lead::class])
            ->get(['address', 'emailable_type', 'emailable_id']);

        $emailsByPerson = [];
        $emailsByLead = [];
        foreach ($emails as $emailRow) {
            $addr = strtolower(trim((string) ($emailRow->address ?? '')));
            if ($addr === '' || ! str_contains($addr, '@')) {
                continue;
            }
            if ($emailRow->emailable_type === Person::class) {
                $emailsByPerson[(int) $emailRow->emailable_id][] = $addr;
            } elseif ($emailRow->emailable_type === Lead::class) {
                $emailsByLead[(int) $emailRow->emailable_id][] = $addr;
            }
        }

        // Score every lead so canonical (richest, non-duplicate, oldest) leads always win
        $leadScores = [];
        $canonicalLeadByPerson = [];
        foreach ($leads as $lead) {
            $lid = (int) $lead->id;
            $pid = $lead->person_id ? (int) $lead->person_id : null;
            $score = $this->scoreLead($lead, $pid ? ($people->get($pid) ?? null) : null, $emailsByLead[$lid] ?? [], $pid ? ($emailsByPerson[$pid] ?? []) : [], $leadDealCounts[$lid] ?? 0, $leadBookingCounts[$lid] ?? 0);
            $leadScores[$lid] = $score;

            if ($pid !== null) {
                if (! isset($canonicalLeadByPerson[$pid]) || $score > $leadScores[$canonicalLeadByPerson[$pid]] || ($score === $leadScores[$canonicalLeadByPerson[$pid]] && $lid < $canonicalLeadByPerson[$pid])) {
                    $canonicalLeadByPerson[$pid] = $lid;
                }
            }
        }

        $leadsById = $leads->keyBy('id');

        // Helper to register a target into lookup buckets keeping highest-scoring canonical record first
        $registerTarget = function (array $target, int $score) use (
            &$byEmail,
            &$byLinkedin,
            &$byDomain,
            &$byFullName,
            &$byFirstName,
            &$byOrgName,
            &$peopleMeta,
            $people,
            $leadsById,
            $emailsByPerson,
            $emailsByLead,
            $orgNamesById
        ): void {
            $target['score'] = $score;
            $pid = $target['person_id'];
            $lid = $target['lead_id'];
            $person = $pid ? ($people->get($pid) ?? null) : null;
            $lead = $lid ? ($leadsById->get($lid) ?? null) : null;

            $targetEmails = array_values(array_unique(array_merge(
                $pid ? ($emailsByPerson[$pid] ?? []) : [],
                $lid ? ($emailsByLead[$lid] ?? []) : []
            )));

            foreach ($targetEmails as $addr) {
                if (! isset($byEmail[$addr]) || $score > $byEmail[$addr]['score'] || ($score === $byEmail[$addr]['score'] && $target['id'] < $byEmail[$addr]['id'])) {
                    $byEmail[$addr] = $target;
                }

                $parts = explode('@', $addr);
                if (count($parts) === 2) {
                    $domain = $parts[1];
                    if (! in_array($domain, self::FREEMAIL_DOMAINS, true)) {
                        $byDomain[$domain][$target['type'].':'.$target['id']] = $target;
                    }
                }
            }

            // LinkedIn vanity slugs + opaque URN aliases
            $linkedinCandidates = [];
            if ($lead && ! empty($lead->linkedin)) {
                $linkedinCandidates[] = (string) $lead->linkedin;
            }
            if ($person && ! empty($person->linkedin)) {
                $linkedinCandidates[] = (string) $person->linkedin;
            }
            if ($lead && is_array($lead->channel_reachability ?? null)) {
                foreach (($lead->channel_reachability['linkedin']['urn_aliases'] ?? []) as $alias) {
                    if (is_string($alias) && trim($alias) !== '') {
                        $linkedinCandidates[] = trim($alias);
                    }
                }
            }

            foreach ($linkedinCandidates as $rawLi) {
                $slug = $this->normalizeLinkedinSlug($rawLi);
                if ($slug !== null) {
                    if (! isset($byLinkedin[$slug]) || $score > $byLinkedin[$slug]['score'] || ($score === $byLinkedin[$slug]['score'] && $target['id'] < $byLinkedin[$slug]['id'])) {
                        $byLinkedin[$slug] = $target;
                    }
                }
            }

            $orgId = $lead?->organization_id ?? $person?->organization_id;
            $orgName = $orgId ? ($orgNamesById[(int) $orgId] ?? '') : '';

            if ($person) {
                $cleanFull = $this->normalizePersonName(trim((string) ($person->first_name ?? '')).' '.trim((string) ($person->last_name ?? '')));
                $firstName = $this->normalizeText((string) ($person->first_name ?? ''));
                $lastName = $this->normalizeText((string) ($person->last_name ?? ''));

                $peopleMeta[$pid] = [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'full_name' => $cleanFull,
                    'organization_name' => $this->normalizeOrgName($orgName),
                    'emails' => $targetEmails,
                    'linkedin' => $this->normalizeLinkedinSlug($person->linkedin ?? ($lead->linkedin ?? null)),
                ];

                if ($cleanFull !== null) {
                    if (! isset($byFullName[$cleanFull]) || $score > $byFullName[$cleanFull]['score'] || ($score === $byFullName[$cleanFull]['score'] && $target['id'] < $byFullName[$cleanFull]['id'])) {
                        $byFullName[$cleanFull] = $target;
                    }
                }

                $firstToken = $firstName !== '' ? explode(' ', $firstName)[0] : '';
                if ($firstToken !== '' && mb_strlen($firstToken) >= 3 && ! in_array($firstToken, self::GENERIC_LOCAL_PARTS, true)) {
                    $byFirstName[$firstToken][$target['type'].':'.$target['id']] = $target;
                }
            }

            $normOrg = $this->normalizeOrgName($orgName);
            if ($normOrg !== null) {
                $byOrgName[$normOrg][$target['type'].':'.$target['id']] = $target;
            }
        };

        $ownContext = $this->workspaceOwnContext($teamId);
        $ownerPersonIdSet = array_flip($ownContext['owner_person_ids'] ?? []);
        $ownerEmailSet = $ownContext['emails'] ?? [];

        // Index all leads
        foreach ($leads as $lead) {
            $lid = (int) $lead->id;
            $pid = $lead->person_id ? (int) $lead->person_id : null;
            if ($pid !== null && isset($ownerPersonIdSet[$pid])) {
                continue;
            }
            $registerTarget([
                'type' => Lead::class,
                'id' => $lid,
                'lead_id' => $lid,
                'person_id' => $pid,
            ], $leadScores[$lid]);
        }

        // Index standalone people (without a lead), excluding workspace owner Person records
        foreach ($people as $person) {
            $pid = (int) $person->id;
            if (isset($canonicalLeadByPerson[$pid]) || isset($ownerPersonIdSet[$pid])) {
                continue;
            }
            $pEmails = $emailsByPerson[$pid] ?? [];
            if ($pEmails !== [] && count(array_diff($pEmails, array_keys($ownerEmailSet))) === 0) {
                continue;
            }
            $score = 10
                + (! empty($person->linkedin) && ! LeadHygieneService::isOpaqueLinkedinHandle($person->linkedin) ? 15 : 0)
                + (! empty($emailsByPerson[$pid]) ? 10 : 0)
                + (($personDealCounts[$pid] ?? 0) > 0 ? 40 : 0);

            $registerTarget([
                'type' => Person::class,
                'id' => $pid,
                'lead_id' => null,
                'person_id' => $pid,
            ], $score);
        }

        return [
            'by_email' => $byEmail,
            'by_linkedin' => $byLinkedin,
            'by_domain' => $byDomain,
            'by_full_name' => $byFullName,
            'by_first_name' => $byFirstName,
            'by_org_name' => $byOrgName,
            'people_meta' => $peopleMeta,
        ];
    }

    /**
     * Extract clean external signals from a Meeting model or parsed calendar event array.
     *
     * @param  Meeting|array<string, mixed>  $meeting
     * @param  array<string, mixed>|null  $ownContext
     * @return array{
     *     emails: array<int, string>,
     *     domains: array<int, string>,
     *     linkedin_urls: array<int, string>,
     *     linkedin_slugs: array<int, string>,
     *     candidate_names: array<int, string>,
     *     title: string,
     *     description: string
     * }
     */
    public function extractMeetingSignals(Meeting|array $meeting, ?array $ownContext = null, ?int $teamId = null, ?string $accountLabel = null): array
    {
        if ($meeting instanceof Meeting) {
            $title = (string) ($meeting->name ?? '');
            $description = (string) ($meeting->description ?? '');
            $location = (string) ($meeting->location ?? '');
            $rawAttendees = is_array($meeting->attendees) ? $meeting->attendees : [];
            $attendeeNames = [];
            $accountLabel ??= $meeting->calendar_account ? (string) $meeting->calendar_account : null;
            $teamId ??= $meeting->team_id ? (int) $meeting->team_id : null;
        } else {
            $title = (string) ($meeting['summary'] ?? $meeting['name'] ?? '');
            $description = (string) ($meeting['description'] ?? '');
            $location = (string) ($meeting['location'] ?? '');
            $rawAttendees = is_array($meeting['attendees'] ?? null) ? $meeting['attendees'] : [];
            $attendeeNames = is_array($meeting['attendee_names'] ?? null) ? $meeting['attendee_names'] : [];
        }

        $own = $ownContext ?? $this->workspaceOwnContext($teamId, $accountLabel);

        // 1. External emails from attendees + description
        $emails = [];
        $candidateNames = [];

        foreach ($rawAttendees as $entry) {
            $email = '';
            $cn = '';
            if (is_array($entry)) {
                $email = strtolower(trim((string) ($entry['email'] ?? '')));
                $cn = trim((string) ($entry['name'] ?? ''));
            } elseif (is_string($entry)) {
                $email = strtolower(trim($entry));
                $cn = trim((string) ($attendeeNames[$email] ?? ''));
            }

            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if ($this->isOwnOrIgnoredEmail($email, $own)) {
                continue;
            }

            $emails[] = $email;

            if ($cn !== '' && ! filter_var($cn, FILTER_VALIDATE_EMAIL)) {
                $normCn = $this->normalizeText($cn);
                if ($normCn !== '' && ! $this->isOwnName($normCn, $own)) {
                    $candidateNames[] = $normCn;
                }
            }

            // Extract name from first.last@domain or first_last@domain
            $fromEmail = $this->extractNameFromEmailLocalPart($email);
            if ($fromEmail !== null && ! $this->isOwnName($fromEmail, $own)) {
                $candidateNames[] = $fromEmail;
            }
        }

        // Also scan description for external emails (e.g. Calendly/Cal.com "Email: foo@bar.com")
        if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', strip_tags($description), $emMatches)) {
            foreach ($emMatches[0] as $foundEmail) {
                $addr = strtolower(trim($foundEmail));
                if (filter_var($addr, FILTER_VALIDATE_EMAIL) && ! $this->isOwnOrIgnoredEmail($addr, $own)) {
                    $emails[] = $addr;
                }
            }
        }
        $emails = array_values(array_unique($emails));

        // 2. Non-freemail domains
        $domains = [];
        foreach ($emails as $email) {
            $parts = explode('@', $email);
            if (count($parts) === 2 && ! in_array($parts[1], self::FREEMAIL_DOMAINS, true)) {
                $domains[] = $parts[1];
            }
        }
        $domains = array_values(array_unique($domains));

        // 3. LinkedIn profile URLs from description / location (excluding owner's LinkedIn URL)
        $haystack = html_entity_decode($description."\n".$location, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $linkedinUrls = [];
        $linkedinSlugs = [];

        if (preg_match_all('#(?:([^(\n<>]{2,60})\s*\(\s*)?(https?://(?:www\.)?linkedin\.com/in/[a-zA-Z0-9_%.\-]+/?)#i', $haystack, $liMatches, PREG_SET_ORDER)) {
            foreach ($liMatches as $m) {
                $prefixName = $this->normalizeText(trim((string) ($m[1] ?? '')));
                $rawUrl = rtrim($m[2], '.,;)>]');
                $slug = $this->normalizeLinkedinSlug($rawUrl);
                if ($slug === null) {
                    continue;
                }
                if ($this->isOwnLinkedinSlug($slug, $prefixName, $own)) {
                    continue;
                }
                $linkedinSlugs[] = $slug;
                $linkedinUrls[] = 'https://www.linkedin.com/in/'.$slug.'/';

                // If preceded by "Intro for X (url)" or "and Y (url)", capture the person name too
                if ($prefixName !== '') {
                    $cleanedPrefix = $this->stripIntroPrefix($prefixName);
                    if ($cleanedPrefix !== '' && ! $this->isOwnName($cleanedPrefix, $own)) {
                        $candidateNames[] = $cleanedPrefix;
                    }
                }
            }
        }
        $linkedinUrls = array_values(array_unique($linkedinUrls));
        $linkedinSlugs = array_values(array_unique($linkedinSlugs));

        // 4. Candidate names from meeting title patterns
        foreach ($this->extractNamesFromTitle($title, $own) as $tName) {
            $candidateNames[] = $tName;
        }

        $candidateNames = array_values(array_unique(array_filter($candidateNames)));

        return [
            'emails' => $emails,
            'domains' => $domains,
            'linkedin_urls' => $linkedinUrls,
            'linkedin_slugs' => $linkedinSlugs,
            'candidate_names' => $candidateNames,
            'title' => $title,
            'description' => $description,
        ];
    }

    /**
     * Resolve the canonical CRM Lead or Person matching the extracted signals.
     *
     * @param  array<string, mixed>  $signals
     * @param  array<string, mixed>  $index
     * @return array{type: string, id: int, lead_id: ?int, person_id: ?int, matched_by: string, confidence: int}|null
     */
    public function resolveFromSignals(array $signals, array $index, ?array $ownContext = null): ?array
    {
        $own = $ownContext ?? ['names' => [], 'first_names' => [], 'org_names' => []];

        // Tier 1: Exact Email (100)
        foreach ($signals['emails'] ?? [] as $email) {
            if (isset($index['by_email'][$email])) {
                return $this->formatMatch($index['by_email'][$email], 'email', 100);
            }
        }

        // Tier 2: Exact LinkedIn Slug / Opaque URN Alias (98)
        foreach ($signals['linkedin_slugs'] ?? [] as $slug) {
            if (isset($index['by_linkedin'][$slug])) {
                return $this->formatMatch($index['by_linkedin'][$slug], 'linkedin', 98);
            }
        }

        // Tier 3: Exact Full Name match from candidate names or title/description n-grams (90)
        foreach ($signals['candidate_names'] ?? [] as $cand) {
            $norm = $this->normalizePersonName($cand);
            if ($norm !== null && ! $this->isOwnName($norm, $own) && isset($index['by_full_name'][$norm])) {
                return $this->formatMatch($index['by_full_name'][$norm], 'full_name', 90);
            }
        }

        $textHaystack = $this->normalizeText(
            ($signals['title'] ?? '').' '.mb_substr(strip_tags((string) ($signals['description'] ?? '')), 0, 500)
        );
        if ($textHaystack !== '') {
            foreach ($this->generateNgrams($textHaystack, 2, 4) as $ngram) {
                if (! $this->isOwnName($ngram, $own) && isset($index['by_full_name'][$ngram])) {
                    return $this->formatMatch($index['by_full_name'][$ngram], 'full_name_text', 90);
                }
            }
        }

        // Tier 4: Corporate Email Domain (85), disambiguated by first name if multiple
        foreach ($signals['domains'] ?? [] as $domain) {
            if (! empty($index['by_domain'][$domain])) {
                $best = $this->disambiguateCandidates(
                    array_values($index['by_domain'][$domain]),
                    $signals,
                    $index['people_meta'] ?? []
                );
                if ($best !== null) {
                    return $this->formatMatch($best, 'domain', 85);
                }
            }
        }

        // Tier 5: Unique or org/last-name-disambiguated First Name (80)
        foreach ($signals['candidate_names'] ?? [] as $cand) {
            $tokens = explode(' ', $cand);
            $first = $tokens[0] ?? '';
            if (mb_strlen($first) < 4 || $this->isOwnFirstName($first, $own)) {
                continue;
            }
            $matches = array_values($index['by_first_name'][$first] ?? []);
            if (count($matches) === 1) {
                // If candidate_name has a different explicit last name, do NOT force-match a different person with the same first name
                $candLast = count($tokens) >= 2 ? $tokens[count($tokens) - 1] : '';
                $meta = ($matches[0]['person_id'] ?? null) ? ($index['people_meta'][$matches[0]['person_id']] ?? null) : null;
                if ($candLast !== '' && ! empty($meta['last_name']) && ! str_contains($meta['last_name'], $candLast) && ! str_contains($candLast, $meta['last_name'])) {
                    continue;
                }

                return $this->formatMatch($matches[0], 'unique_first_name', 80);
            }
            if (count($matches) > 1) {
                $disambiguated = $this->disambiguateCandidatesStrict($matches, $signals, $index['people_meta'] ?? [], false);
                if ($disambiguated !== null) {
                    return $this->formatMatch($disambiguated, 'disambiguated_first_name', 82);
                }
            }
        }

        // Tier 6: Organization Name in title/description (75)
        $titleAndLeadText = $this->normalizeText(
            ($signals['title'] ?? '').' '.mb_substr(strip_tags((string) ($signals['description'] ?? '')), 0, 250)
        );
        if ($titleAndLeadText !== '') {
            foreach ($this->generateNgrams($titleAndLeadText, 1, 4) as $ngram) {
                if (mb_strlen($ngram) < 4 || isset($own['org_names'][$ngram])) {
                    continue;
                }
                if (! empty($index['by_org_name'][$ngram])) {
                    $best = $this->disambiguateCandidates(
                        array_values($index['by_org_name'][$ngram]),
                        $signals,
                        $index['people_meta'] ?? []
                    );
                    if ($best !== null) {
                        return $this->formatMatch($best, 'organization', 75);
                    }
                }
            }
        }

        return null;
    }

    /**
     * Resolve an existing Lead/Person by handle, email, or full name (for DiscoveryIngestService & inbound sync).
     *
     * @return array{lead: ?Lead, person: ?Person}
     */
    public function resolveExistingBySignals(?int $teamId, ?string $email, ?string $linkedinUrl, ?string $fullName): array
    {
        $index = $this->buildIndex($teamId);
        $signals = [
            'emails' => $email ? [strtolower(trim($email))] : [],
            'domains' => [],
            'linkedin_urls' => $linkedinUrl ? [$linkedinUrl] : [],
            'linkedin_slugs' => $linkedinUrl && ($slug = $this->normalizeLinkedinSlug($linkedinUrl)) ? [$slug] : [],
            'candidate_names' => $fullName ? [$this->normalizeText($fullName)] : [],
            'title' => '',
            'description' => '',
        ];

        $match = $this->resolveFromSignals($signals, $index);
        if ($match === null) {
            return ['lead' => null, 'person' => null];
        }

        $lead = $match['lead_id'] ? Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($match['lead_id']) : null;
        $person = $match['person_id'] ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($match['person_id']) : null;

        return ['lead' => $lead, 'person' => $person];
    }

    /**
     * Aggregate newly discovered credentials (emails, LinkedIn URLs) onto the matched Person/Lead.
     *
     * @param  array{type: string, id: int, lead_id: ?int, person_id: ?int}  $match
     * @param  array<string, mixed>  $signals
     * @return array{emails_added: array<int, string>, linkedin_updated: bool}
     */
    public function aggregateCredentials(array $match, array $signals, ?int $teamId = null): array
    {
        $result = [
            'emails_added' => [],
            'linkedin_updated' => false,
        ];

        $lead = ! empty($match['lead_id'])
            ? Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find((int) $match['lead_id'])
            : null;

        $personId = $match['person_id'] ?? $lead?->person_id;
        $person = $personId
            ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find((int) $personId)
            : null;

        if (! $person && ! $lead) {
            return $result;
        }

        $effectiveTeamId = $teamId ?? ($lead?->team_id ? (int) $lead->team_id : ($person?->team_id ? (int) $person->team_id : null));

        // 1. Aggregate safe external emails onto Person (or Lead if no Person)
        $safeEmails = $this->selectSafeEmailsForTarget($signals['emails'] ?? [], $person, $lead);
        $emailOwnerType = $person ? Person::class : Lead::class;
        $emailOwnerId = $person ? (int) $person->id : (int) $lead->id;

        if ($safeEmails !== []) {
            $existingOnTarget = Email::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('emailable_type', $emailOwnerType)
                ->where('emailable_id', $emailOwnerId)
                ->pluck('address')
                ->map(fn ($a) => strtolower(trim((string) $a)))
                ->all();
            $existingSet = array_flip($existingOnTarget);
            $hasAnyPrimary = $existingOnTarget !== [];

            foreach ($safeEmails as $addr) {
                if (isset($existingSet[$addr])) {
                    continue;
                }

                // Do not steal an email already assigned to a different active Person in the same team
                $ownedElsewhere = Email::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($effectiveTeamId !== null, fn (Builder $q) => $q->where('team_id', $effectiveTeamId))
                    ->where('emailable_type', Person::class)
                    ->where('emailable_id', '!=', $emailOwnerId)
                    ->whereRaw('LOWER(address) = ?', [$addr])
                    ->exists();

                if ($ownedElsewhere) {
                    continue;
                }

                Email::create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'team_id' => $effectiveTeamId,
                    'address' => $addr,
                    'primary' => $hasAnyPrimary ? 0 : 1,
                    'type' => 'work',
                    'emailable_type' => $emailOwnerType,
                    'emailable_id' => $emailOwnerId,
                ]);
                $hasAnyPrimary = true;
                $existingSet[$addr] = true;
                $result['emails_added'][] = $addr;
            }
        }

        // 2. Aggregate LinkedIn URL when missing or upgrading from opaque URN
        $safeLinkedinUrl = $this->selectSafeLinkedinForTarget($signals['linkedin_urls'] ?? [], $person);
        if ($safeLinkedinUrl !== null) {
            $hygiene = app(LeadHygieneService::class);
            $isNewOpaque = LeadHygieneService::isOpaqueLinkedinHandle($safeLinkedinUrl);

            if ($lead && Schema::hasColumn($lead->getTable(), 'linkedin')) {
                $curLeadLi = trim((string) ($lead->linkedin ?? ''));
                if ($curLeadLi === '' || (LeadHygieneService::isOpaqueLinkedinHandle($curLeadLi) && ! $isNewOpaque)) {
                    if ($curLeadLi !== '' && LeadHygieneService::isOpaqueLinkedinHandle($curLeadLi)) {
                        $hygiene->rememberLinkedinUrnAlias($lead, $curLeadLi);
                    }
                    $lead->forceFill(['linkedin' => $safeLinkedinUrl])->saveQuietly();
                    $result['linkedin_updated'] = true;
                }
            }

            if ($person && Schema::hasColumn($person->getTable(), 'linkedin')) {
                $curPersonLi = trim((string) ($person->linkedin ?? ''));
                if ($curPersonLi === '' || (LeadHygieneService::isOpaqueLinkedinHandle($curPersonLi) && ! $isNewOpaque)) {
                    $person->forceFill(['linkedin' => $safeLinkedinUrl])->saveQuietly();
                    $result['linkedin_updated'] = true;
                }
            }
        }

        return $result;
    }

    /**
     * Create a clean Person + Lead for an unmatched business meeting (never naming the Person "Info" or "Sales").
     *
     * @param  array<string, mixed>  $signals
     */
    public function createLeadForMeeting(Meeting $meeting, array $signals, ?int $userId = null): Lead
    {
        $teamId = $meeting->team_id ? (int) $meeting->team_id : null;
        $ownerId = $userId ?? ($meeting->user_owner_id ? (int) $meeting->user_owner_id : null);

        [$firstName, $lastName] = $this->deriveBestPersonName($signals, (string) ($meeting->name ?? ''));
        $primaryEmail = $signals['emails'][0] ?? null;
        $primaryLinkedin = $signals['linkedin_urls'][0] ?? null;

        $personAttrs = [
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => $teamId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'user_owner_id' => $ownerId,
            'user_created_id' => $ownerId,
        ];
        if ($primaryLinkedin !== null && Schema::hasColumn((new Person)->getTable(), 'linkedin')) {
            $personAttrs['linkedin'] = $primaryLinkedin;
        }

        $person = Person::create($personAttrs);

        if ($primaryEmail !== null) {
            Email::create([
                'external_id' => Uuid::uuid4()->toString(),
                'team_id' => $teamId,
                'address' => $primaryEmail,
                'primary' => 1,
                'type' => 'work',
                'emailable_type' => Person::class,
                'emailable_id' => $person->id,
            ]);
        }

        $fullName = trim($firstName.' '.$lastName);
        $leadAttrs = [
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => $teamId,
            'title' => mb_substr($fullName !== '' ? $fullName.' - '.($meeting->name ?: 'Meeting') : (string) ($meeting->name ?: 'Calendar Lead'), 0, 255),
            'description' => $meeting->description ? mb_substr((string) $meeting->description, 0, 2000) : null,
            'person_id' => $person->id,
            'user_owner_id' => $ownerId,
            'user_assigned_id' => $ownerId,
            'user_created_id' => $ownerId,
        ];
        if ($primaryLinkedin !== null && Schema::hasColumn((new Lead)->getTable(), 'linkedin')) {
            $leadAttrs['linkedin'] = $primaryLinkedin;
        }

        return Lead::create($leadAttrs);
    }

    /**
     * @param  array<int, string>  $emails
     * @return array<int, string>
     */
    protected function selectSafeEmailsForTarget(array $emails, ?Person $person, ?Lead $lead): array
    {
        if ($emails === []) {
            return [];
        }

        // Single external attendee email on a matched meeting is safe to attach directly
        if (count($emails) === 1) {
            return $emails;
        }

        // Group meeting (e.g. tender briefing with 17 attendees): only attach emails clearly belonging to this person
        $first = $this->normalizeText((string) ($person?->first_name ?? ''));
        $last = $this->normalizeText((string) ($person?->last_name ?? ''));
        $matched = [];

        foreach ($emails as $email) {
            [$local] = explode('@', $email, 2);
            $localNorm = preg_replace('/[^a-z0-9]/', '', strtolower($local)) ?? '';
            if (($first !== '' && mb_strlen($first) >= 3 && str_contains($localNorm, $first))
                || ($last !== '' && mb_strlen($last) >= 3 && str_contains($localNorm, $last))) {
                $matched[] = $email;
            }
        }

        return $matched;
    }

    /**
     * @param  array<int, string>  $urls
     */
    protected function selectSafeLinkedinForTarget(array $urls, ?Person $person): ?string
    {
        if ($urls === []) {
            return null;
        }

        if (count($urls) === 1) {
            return $urls[0];
        }

        $first = $this->normalizeText((string) ($person?->first_name ?? ''));
        $last = $this->normalizeText((string) ($person?->last_name ?? ''));

        foreach ($urls as $url) {
            $lower = strtolower($url);
            if (($first !== '' && mb_strlen($first) >= 3 && str_contains($lower, $first))
                || ($last !== '' && mb_strlen($last) >= 3 && str_contains($lower, $last))) {
                return $url;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $signals
     * @return array{0: string, 1: string}
     */
    protected function deriveBestPersonName(array $signals, string $title): array
    {
        // Prefer 2+ token candidate name
        foreach ($signals['candidate_names'] ?? [] as $cand) {
            $parts = array_values(array_filter(explode(' ', trim($cand))));
            if (count($parts) >= 2 && ! in_array($parts[0], self::GENERIC_LOCAL_PARTS, true)) {
                return [ucfirst($parts[0]), ucwords(implode(' ', array_slice($parts, 1)))];
            }
        }

        // Next: LinkedIn vanity slug (e.g. "marcus-rance" -> "Marcus Rance")
        foreach ($signals['linkedin_slugs'] ?? [] as $slug) {
            if (LeadHygieneService::isOpaqueLinkedinHandle($slug)) {
                continue;
            }
            $clean = preg_replace('/-[0-9a-f]{5,}$/i', '', $slug) ?? $slug;
            $parts = array_values(array_filter(preg_split('/[-_.]+/', $clean) ?: [], fn ($p) => ! ctype_digit($p) && mb_strlen($p) >= 2));
            if (count($parts) >= 2) {
                return [ucfirst($parts[0]), ucwords(implode(' ', array_slice($parts, 1, 2)))];
            }
        }

        // Next: 1-token candidate name
        foreach ($signals['candidate_names'] ?? [] as $cand) {
            $parts = array_values(array_filter(explode(' ', trim($cand))));
            if (count($parts) === 1 && mb_strlen($parts[0]) >= 2 && ! in_array($parts[0], self::GENERIC_LOCAL_PARTS, true)) {
                return [ucfirst($parts[0]), ''];
            }
        }

        // Next: non-generic email local part or corporate domain
        $email = $signals['emails'][0] ?? '';
        if ($email !== '' && str_contains($email, '@')) {
            [$local, $domain] = explode('@', $email, 2);
            $localClean = strtolower(trim($local));
            if (! in_array($localClean, self::GENERIC_LOCAL_PARTS, true)) {
                $words = array_values(array_filter(preg_split('/[^a-zA-Z]+/', $local) ?: []));
                if ($words !== []) {
                    return [ucfirst(strtolower($words[0])), count($words) > 1 ? ucwords(strtolower(implode(' ', array_slice($words, 1)))) : ''];
                }
            }
            if (! in_array($domain, self::FREEMAIL_DOMAINS, true)) {
                $company = ucfirst(explode('.', $domain)[0]);

                return [$company, 'Contact'];
            }
        }

        return [mb_substr(trim($title) ?: 'Prospect', 0, 50), ''];
    }

    /**
     * @param  array<string, mixed>  $own
     * @return array<int, string>
     */
    protected function extractNamesFromTitle(string $title, array $own): array
    {
        $names = [];
        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            return [];
        }

        // Remove common leading prefixes
        $stripped = (string) preg_replace('/^(?:boardy\s+intro|intro|follow[\s\-]?up\s+with|call|meeting\s+with|prep\s*&\s*review)\s*:?\s*/i', '', $cleanTitle);

        // Split around separators: "|", "—", "-", "x", "×", "and", "between"
        $primarySegment = preg_split('/\s*[|—]\s*/u', $stripped)[0] ?? $stripped;
        $segments = preg_split('/\s+(?:x|×|and|with|between)\s+/iu', $primarySegment) ?: [];

        foreach ($segments as $seg) {
            $seg = trim((string) preg_replace('/\([^)]*\)/', '', $seg));
            $seg = trim((string) preg_replace('/\b(?:meeting|call|introductory|meetup|catchup|catch-up|discovery|talk|demo|review|session|automation|booked|leads)\b/i', '', $seg));
            $norm = $this->normalizeText($seg);
            if ($norm === '' || mb_strlen($norm) < 3 || $this->isOwnName($norm, $own) || $this->isOwnFirstName($norm, $own)) {
                continue;
            }
            $wordCount = count(explode(' ', $norm));
            if ($wordCount >= 1 && $wordCount <= 3) {
                $names[] = $norm;
            }
        }

        // Also capture parenthesized name lists: "(Lakshaya, Chris, Brian)" or "(Pearl Mthethwa)"
        if (preg_match_all('/\(([^)]{3,80})\)/', $cleanTitle, $pMatches)) {
            foreach ($pMatches[1] as $inside) {
                foreach (explode(',', $inside) as $part) {
                    $norm = $this->normalizeText($part);
                    if ($norm !== '' && mb_strlen($norm) >= 3 && ! $this->isOwnName($norm, $own) && ! $this->isOwnFirstName($norm, $own)) {
                        $names[] = $norm;
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $signals
     * @param  array<int, array<string, mixed>>  $peopleMeta
     * @return array<string, mixed>|null
     */
    protected function disambiguateCandidates(array $candidates, array $signals, array $peopleMeta): ?array
    {
        if ($candidates === []) {
            return null;
        }

        $strict = $this->disambiguateCandidatesStrict($candidates, $signals, $peopleMeta);
        if ($strict !== null) {
            return $strict;
        }

        usort($candidates, fn (array $a, array $b) => ($b['score'] ?? 0) <=> ($a['score'] ?? 0) ?: $a['id'] <=> $b['id']);

        return $candidates[0];
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $signals
     * @param  array<int, array<string, mixed>>  $peopleMeta
     * @return array<string, mixed>|null
     */
    protected function disambiguateCandidatesStrict(array $candidates, array $signals, array $peopleMeta, bool $allowFirstNameEmailMatch = true): ?array
    {
        $haystack = $this->normalizeText(
            ($signals['title'] ?? '').' '.mb_substr(strip_tags((string) ($signals['description'] ?? '')), 0, 500).' '.implode(' ', $signals['emails'] ?? [])
        );
        $best = null;
        $bestHits = 0;

        foreach ($candidates as $cand) {
            $pid = $cand['person_id'] ?? null;
            $meta = $pid ? ($peopleMeta[$pid] ?? null) : null;
            if (! $meta) {
                continue;
            }
            $hits = 0;
            if (! empty($meta['last_name']) && mb_strlen($meta['last_name']) >= 3 && str_contains($haystack, $meta['last_name'])) {
                $hits += 3;
            }
            if (! empty($meta['organization_name']) && mb_strlen($meta['organization_name']) >= 4 && str_contains($haystack, $meta['organization_name'])) {
                $hits += 2;
            }
            if ($allowFirstNameEmailMatch && ! empty($meta['first_name']) && mb_strlen($meta['first_name']) >= 3) {
                foreach ($signals['emails'] ?? [] as $em) {
                    if (str_contains(explode('@', $em)[0], $meta['first_name'])) {
                        $hits += 2;
                    }
                }
            }

            if ($hits > $bestHits) {
                $bestHits = $hits;
                $best = $cand;
            }
        }

        return $bestHits > 0 ? $best : null;
    }

    /**
     * @param  array<int, string>  $leadEmails
     * @param  array<int, string>  $personEmails
     */
    protected function scoreLead(Lead $lead, ?Person $person, array $leadEmails, array $personEmails, int $dealCount, int $bookingCount): int
    {
        $score = 20;
        if ($dealCount > 0) {
            $score += 50;
        }
        if ($bookingCount > 0) {
            $score += 35;
        }
        $title = (string) ($lead->title ?? '');
        if (! LeadHygieneService::isOpaqueLinkedinHandle($title) && ! LeadHygieneService::isPlaceholderInboundName($title)) {
            $score += 25;
        }
        $li = trim((string) ($lead->linkedin ?? ($person?->linkedin ?? '')));
        if ($li !== '' && ! LeadHygieneService::isOpaqueLinkedinHandle($li)) {
            $score += 20;
        }
        if ($leadEmails !== [] || $personEmails !== []) {
            $score += 15;
        }
        if (! empty($lead->organization_id) || ! empty($person?->organization_id)) {
            $score += 10;
        }
        if ($person && in_array(strtolower(trim((string) $person->first_name)), self::GENERIC_LOCAL_PARTS, true)) {
            $score -= 25;
        }

        return $score;
    }

    /**
     * @param  array<string, mixed>  $own
     */
    public function isOwnOrIgnoredEmail(string $email, array $own): bool
    {
        $email = strtolower(trim($email));
        if ($email === '' || isset($own['emails'][$email]) || in_array($email, self::IGNORED_EMAILS, true)) {
            return true;
        }
        if (str_ends_with($email, '@group.calendar.google.com') || str_ends_with($email, '@resource.calendar.google.com')) {
            return true;
        }
        foreach (self::IGNORED_EMAIL_PREFIXES as $prefix) {
            if (str_starts_with($email, $prefix)) {
                return true;
            }
        }

        // Exclude personal emails whose local-part concatenates the workspace owner's full name (e.g. khuzwayomuzikayise@gmail.com)
        [$local] = explode('@', $email, 2);
        $localAlpha = preg_replace('/[^a-z]/', '', $local) ?? '';
        foreach (array_keys($own['names'] ?? []) as $ownFullName) {
            $tokens = array_values(array_filter(explode(' ', $ownFullName), fn ($t) => mb_strlen($t) >= 4));
            if (count($tokens) >= 2 && str_contains($localAlpha, $tokens[0]) && str_contains($localAlpha, $tokens[count($tokens) - 1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $own
     */
    protected function isOwnName(string $normalized, array $own): bool
    {
        return isset($own['names'][$normalized]);
    }

    /**
     * @param  array<string, mixed>  $own
     */
    protected function isOwnFirstName(string $normalized, array $own): bool
    {
        return isset($own['first_names'][$normalized]);
    }

    /**
     * @param  array<string, mixed>  $own
     */
    protected function isOwnLinkedinSlug(string $slug, string $prefixName, array $own): bool
    {
        $slugLower = strtolower($slug);
        if (isset($own['linkedin_slugs'][$slugLower])) {
            return true;
        }
        foreach (array_keys($own['linkedin_slugs'] ?? []) as $ownSlug) {
            if (str_starts_with($slugLower, $ownSlug)) {
                return true;
            }
        }
        if ($prefixName !== '') {
            $cleaned = $this->stripIntroPrefix($prefixName);
            if ($this->isOwnName($cleaned, $own) || $this->isOwnFirstName($cleaned, $own)) {
                return true;
            }
        }

        return false;
    }

    protected function stripIntroPrefix(string $text): string
    {
        $cleaned = (string) preg_replace('/^(?:intro\s+for|boardy\s+intro\s*:?|and|with|for)\s+/i', '', trim($text));

        return trim($cleaned);
    }

    protected function extractNameFromEmailLocalPart(string $email): ?string
    {
        [$local] = explode('@', strtolower(trim($email)), 2);
        if (in_array($local, self::GENERIC_LOCAL_PARTS, true)) {
            return null;
        }
        if (! preg_match('/^[a-z]{2,20}[._\-][a-z]{2,20}$/', $local)) {
            return null;
        }

        return $this->normalizeText(str_replace(['.', '_', '-'], ' ', $local));
    }

    public function normalizeLinkedinSlug(?string $raw): ?string
    {
        $val = trim((string) ($raw ?? ''));
        if ($val === '') {
            return null;
        }

        $normalized = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_LINKEDIN, $val);
        if ($normalized !== null && $normalized !== '') {
            return strtolower($normalized);
        }

        if (preg_match('#linkedin\.com/in/([a-zA-Z0-9_%.\-]+)#i', $val, $m)) {
            return strtolower(rtrim(rawurldecode($m[1]), '/'));
        }

        return null;
    }

    public function normalizePersonName(string $raw): ?string
    {
        // Strip credentials after comma (e.g. "Ahmed Moatasem , CPIM - CSCP" -> "Ahmed Moatasem")
        $beforeComma = explode(',', $raw)[0];
        $norm = $this->normalizeText($beforeComma);
        if ($norm === '' || LeadHygieneService::isPlaceholderInboundName($norm) || LeadHygieneService::isOpaqueLinkedinHandle($norm)) {
            return null;
        }
        if (substr_count($norm, ' ') < 1 || mb_strlen($norm) < 4) {
            return null;
        }

        return $norm;
    }

    public function normalizeOrgName(string $raw): ?string
    {
        $stripped = (string) preg_replace('/\b(?:pty|ltd|limited|llc|inc|corp|co|sa|soc|plc|group)\b\.?/i', '', $raw);
        $norm = $this->normalizeText($stripped);
        if ($norm === '' || mb_strlen($norm) < 4 || in_array($norm, self::GENERIC_ORG_TOKENS, true)) {
            return null;
        }

        return $norm;
    }

    public function normalizeText(string $raw): string
    {
        $clean = strtolower(trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $raw) ?? ''));

        return trim(preg_replace('/\s+/', ' ', $clean) ?? '');
    }

    /**
     * @return array<int, string>
     */
    protected function generateNgrams(string $normalizedText, int $minN, int $maxN): array
    {
        $tokens = array_values(array_filter(explode(' ', $normalizedText)));
        $count = count($tokens);
        $ngrams = [];

        for ($n = $maxN; $n >= $minN; $n--) {
            for ($i = 0; $i <= $count - $n; $i++) {
                $ngrams[] = implode(' ', array_slice($tokens, $i, $n));
            }
        }

        return array_values(array_unique($ngrams));
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array{type: string, id: int, lead_id: ?int, person_id: ?int, matched_by: string, confidence: int}
     */
    protected function formatMatch(array $target, string $matchedBy, int $confidence): array
    {
        return [
            'type' => (string) $target['type'],
            'id' => (int) $target['id'],
            'lead_id' => $target['lead_id'] !== null ? (int) $target['lead_id'] : null,
            'person_id' => $target['person_id'] !== null ? (int) $target['person_id'] : null,
            'matched_by' => $matchedBy,
            'confidence' => $confidence,
        ];
    }
}
