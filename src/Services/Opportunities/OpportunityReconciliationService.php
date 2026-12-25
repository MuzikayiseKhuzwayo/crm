<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\ChatConversation;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;

class OpportunityReconciliationService
{
    /** @var array<int, string> */
    private const GENERIC_AUTHOR_NAMES = [
        'linkedin member',
        'redditor',
        'u/redditor',
        'x user',
        'prospect',
        'reddit thread',
        'web thread',
        'facebook user',
        'instagram user',
        'anonymous',
    ];

    /** @var array<int, string> */
    private const CONVERSATION_ACTIVITY_TYPES = [
        OutreachActivity::TYPE_MESSAGE_SENT,
        OutreachActivity::TYPE_MESSAGE_RECEIVED,
    ];

    public function __construct(
        private ?OpportunityDiscoveryService $discoveryService = null,
        private ?OpportunityActivityEvaluator $activityEvaluator = null,
        private ?OpportunityReplyTrackerService $replyTracker = null,
    ) {}

    /**
     * Sweep open opportunities (prioritizing Engaged) to verify against Leads and active conversations,
     * check comment replies, and flag dead/inactive threads.
     *
     * @return array{checked: int, promoted_from_lead: int, promoted_from_conversation: int, leads_created: int, verified_only: int, replies_detected: int, dead_flagged: int}
     */
    public function reconcileForTeam(?int $teamId = null, int $limit = 200): array
    {
        $summary = [
            'checked' => 0,
            'promoted_from_lead' => 0,
            'promoted_from_conversation' => 0,
            'leads_created' => 0,
            'verified_only' => 0,
            'replies_detected' => 0,
            'dead_flagged' => 0,
        ];

        if (! Schema::hasTable((new Opportunity)->getTable())) {
            return $summary;
        }

        $query = Opportunity::withoutGlobalScopes()
            ->whereIn('status', [
                Opportunity::STATUS_ACTED,
                Opportunity::STATUS_ATTEMPTED,
                Opportunity::STATUS_PENDING_ACCESS,
                Opportunity::STATUS_NEW,
                Opportunity::STATUS_SAVED,
            ])
            ->orderByRaw("CASE WHEN status = 'acted' THEN 0 WHEN status = 'attempted' THEN 1 WHEN status = 'pending_access' THEN 2 ELSE 3 END")
            ->orderBy('verified_at')
            ->limit(max(1, min(1000, $limit)));

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $opportunities = $query->get();

        foreach ($opportunities as $opp) {
            $result = $this->reconcileOpportunity($opp);
            $summary['checked']++;

            if ($result['action'] === 'promoted_from_lead') {
                $summary['promoted_from_lead']++;
            } elseif ($result['action'] === 'promoted_from_conversation') {
                $summary['promoted_from_conversation']++;
                if ($result['lead_created']) {
                    $summary['leads_created']++;
                }
            } else {
                $summary['verified_only']++;
                $evaluator = $this->activityEvaluator ?? app(OpportunityActivityEvaluator::class);
                $eval = $evaluator->evaluateOpportunity($opp->fresh(), [], true);
                if ($eval['flagged']) {
                    $summary['dead_flagged']++;
                }
            }
        }

        $replyTracker = $this->replyTracker ?? app(OpportunityReplyTrackerService::class);
        $replySummary = $replyTracker->checkRepliesForTeam($teamId, min(30, max(1, $limit)));
        $summary['replies_detected'] += $replySummary['replies_detected'];
        $summary['dead_flagged'] += $replySummary['dead_flagged'];

        return $summary;
    }

    /**
     * Event-driven reconciliation when a Lead, DM/email conversation, or touchpoint is recorded for an author.
     */
    public function reconcileForAuthor(
        ?int $teamId,
        ?string $authorUrl = null,
        ?string $authorHandle = null,
        ?string $authorName = null
    ): int {
        if (! Schema::hasTable((new Opportunity)->getTable())) {
            return 0;
        }

        $normUrl = $this->normalizeAuthorUrl((string) ($authorUrl ?? ''));
        $normHandle = $this->normalizeHandle((string) ($authorHandle ?? ''));
        $normName = $this->normalizeName((string) ($authorName ?? ''));

        if ($normUrl === '' && $normHandle === '' && $normName === '') {
            return 0;
        }

        $query = Opportunity::withoutGlobalScopes()
            ->whereIn('status', [
                Opportunity::STATUS_ACTED,
                Opportunity::STATUS_ATTEMPTED,
                Opportunity::STATUS_PENDING_ACCESS,
                Opportunity::STATUS_NEW,
                Opportunity::STATUS_SAVED,
            ]);

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $candidates = $query->orderByDesc('updated_at')->limit(300)->get();
        $promoted = 0;

        foreach ($candidates as $opp) {
            if (! $this->authorMatches($normUrl, $normHandle, $normName, $opp->author_url, $opp->author_handle, $opp->author_name)) {
                continue;
            }

            $res = $this->reconcileOpportunity($opp);
            if (in_array($res['action'], ['promoted_from_lead', 'promoted_from_conversation'], true)) {
                $promoted++;
            }
        }

        return $promoted;
    }

    /**
     * Verify a single opportunity against existing Leads and active conversations.
     *
     * @return array{action: string, lead_id: ?int, lead_created: bool, reason: ?string}
     */
    public function reconcileOpportunity(Opportunity $opportunity): array
    {
        if ($opportunity->status === Opportunity::STATUS_DISMISSED) {
            return ['action' => 'skipped', 'lead_id' => $opportunity->lead_id, 'lead_created' => false, 'reason' => null];
        }

        $now = now();

        if ($opportunity->lead_id !== null) {
            if ($opportunity->status !== Opportunity::STATUS_PROMOTED) {
                $opportunity->update([
                    'status' => Opportunity::STATUS_PROMOTED,
                    'relationship_stage' => Opportunity::RELATIONSHIP_LEAD,
                    'stage_reason' => $opportunity->stage_reason ?: Opportunity::REASON_AUTO_PROMOTED_LEAD,
                    'acted_at' => $opportunity->acted_at ?? $now,
                    'auto_promoted_at' => $opportunity->auto_promoted_at ?? $now,
                    'verified_at' => $now,
                ]);

                return [
                    'action' => 'promoted_from_lead',
                    'lead_id' => (int) $opportunity->lead_id,
                    'lead_created' => false,
                    'reason' => Opportunity::REASON_AUTO_PROMOTED_LEAD,
                ];
            }

            $opportunity->update(['verified_at' => $now]);

            return ['action' => 'verified_only', 'lead_id' => (int) $opportunity->lead_id, 'lead_created' => false, 'reason' => null];
        }

        $teamId = $opportunity->team_id !== null ? (int) $opportunity->team_id : null;
        $normUrl = $this->normalizeAuthorUrl((string) ($opportunity->author_url ?? ''));
        $normHandle = $this->normalizeHandle((string) ($opportunity->author_handle ?? ''));
        $normName = $this->normalizeName((string) ($opportunity->author_name ?? ''));

        if ($normUrl === '' && $normHandle === '' && $normName === '') {
            $opportunity->update(['verified_at' => $now]);

            return ['action' => 'verified_only', 'lead_id' => null, 'lead_created' => false, 'reason' => null];
        }

        // 1. Check if author already exists in CRM Leads (via Person or Lead title)
        $matchedPerson = $this->findMatchingPerson($teamId, $normUrl, $normHandle, $normName);
        $matchedLead = $this->findMatchingLead($teamId, $matchedPerson, $normName);

        if ($matchedLead) {
            $opportunity->update([
                'lead_id' => $matchedLead->id,
                'status' => Opportunity::STATUS_PROMOTED,
                'relationship_stage' => Opportunity::RELATIONSHIP_LEAD,
                'stage_reason' => Opportunity::REASON_AUTO_PROMOTED_LEAD,
                'acted_at' => $opportunity->acted_at ?? $now,
                'auto_promoted_at' => $now,
                'verified_at' => $now,
            ]);

            return [
                'action' => 'promoted_from_lead',
                'lead_id' => (int) $matchedLead->id,
                'lead_created' => false,
                'reason' => Opportunity::REASON_AUTO_PROMOTED_LEAD,
            ];
        }

        // 2. Check if author has an active conversation (OutreachActivity DM/reply or ChatConversation)
        $conversationMatch = $this->findActiveConversation($teamId, $matchedPerson, $normUrl, $normHandle, $normName);

        if ($conversationMatch !== null) {
            $leadCreated = false;
            $leadId = $conversationMatch['lead_id'];

            if ($leadId === null && $conversationMatch['person_id'] !== null) {
                $existingPersonLead = Lead::withoutGlobalScopes()
                    ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                    ->where('person_id', $conversationMatch['person_id'])
                    ->latest('id')
                    ->first(['id']);
                $leadId = $existingPersonLead?->id;
            }

            if ($leadId === null) {
                $lead = $this->createLeadForConversation($opportunity, $conversationMatch['person_id'] ?? $matchedPerson?->id, $conversationMatch['summary']);
                $leadId = (int) $lead->id;
                $leadCreated = true;
            }

            $opportunity->update([
                'lead_id' => $leadId,
                'status' => Opportunity::STATUS_PROMOTED,
                'relationship_stage' => Opportunity::RELATIONSHIP_LEAD,
                'stage_reason' => Opportunity::REASON_AUTO_PROMOTED_CONVERSATION,
                'acted_at' => $opportunity->acted_at ?? $now,
                'auto_promoted_at' => $now,
                'verified_at' => $now,
            ]);

            return [
                'action' => 'promoted_from_conversation',
                'lead_id' => $leadId,
                'lead_created' => $leadCreated,
                'reason' => Opportunity::REASON_AUTO_PROMOTED_CONVERSATION,
            ];
        }

        // 3. No Lead or active conversation yet — refresh relationship touchpoints and stamp verified_at
        $discovery = $this->discoveryService ?? app(OpportunityDiscoveryService::class);
        $relationship = $discovery->resolveAuthorRelationship($teamId, [
            'author_url' => $opportunity->author_url,
            'author_handle' => $opportunity->author_handle,
            'author_name' => $opportunity->author_name,
        ], $opportunity->source_hash);

        $updates = ['verified_at' => $now];
        if ($opportunity->author_touchpoint_count !== $relationship['touchpoints']) {
            $updates['author_touchpoint_count'] = $relationship['touchpoints'];
        }
        if ($opportunity->relationship_stage !== $relationship['stage']) {
            $updates['relationship_stage'] = $relationship['stage'];
        }

        $opportunity->update($updates);

        return ['action' => 'verified_only', 'lead_id' => null, 'lead_created' => false, 'reason' => null];
    }

    protected function findMatchingPerson(?int $teamId, string $normUrl, string $normHandle, string $normName): ?Person
    {
        if (! Schema::hasTable((new Person)->getTable())) {
            return null;
        }

        $personTable = (new Person)->getTable();
        $socialColumns = ['linkedin_url', 'x_url', 'instagram_url', 'facebook_url', 'skool_url', 'linkedin', 'x_handle'];
        $existingCols = array_values(array_filter($socialColumns, fn (string $c): bool => Schema::hasColumn($personTable, $c)));

        if (($normUrl !== '' || $normHandle !== '') && $existingCols !== []) {
            $query = Person::withoutGlobalScopes();
            if ($teamId !== null) {
                $query->where('team_id', $teamId);
            }

            $query->where(function ($q) use ($existingCols, $normUrl, $normHandle) {
                foreach ($existingCols as $col) {
                    if ($normUrl !== '') {
                        $q->orWhereRaw("LOWER(TRIM({$col})) = ?", [$normUrl]);
                        $q->orWhereRaw("LOWER(TRIM({$col})) = ?", [$normUrl.'/']);
                    }
                    if ($normHandle !== '') {
                        $q->orWhereRaw("LOWER(TRIM({$col})) = ?", [$normHandle]);
                        $q->orWhereRaw("LOWER(TRIM({$col})) = ?", ['@'.$normHandle]);
                    }
                }
            });

            $found = $query->first(['id', 'first_name', 'last_name']);
            if ($found) {
                return $found;
            }
        }

        if ($normName !== '' && mb_strlen($normName, 'UTF-8') >= 4 && str_contains($normName, ' ')) {
            $parts = preg_split('/\s+/', $normName, 2) ?: [];
            $first = trim((string) ($parts[0] ?? ''));
            $last = trim((string) ($parts[1] ?? ''));

            if ($first !== '' && $last !== '') {
                $query = Person::withoutGlobalScopes()
                    ->whereRaw('LOWER(TRIM(first_name)) = ?', [$first])
                    ->whereRaw('LOWER(TRIM(last_name)) = ?', [$last]);
                if ($teamId !== null) {
                    $query->where('team_id', $teamId);
                }

                return $query->first(['id', 'first_name', 'last_name']);
            }
        }

        return null;
    }

    protected function findMatchingLead(?int $teamId, ?Person $person, string $normName): ?Lead
    {
        if (! Schema::hasTable((new Lead)->getTable())) {
            return null;
        }

        if ($person !== null) {
            $lead = Lead::withoutGlobalScopes()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->where('person_id', $person->id)
                ->latest('id')
                ->first(['id', 'person_id', 'title']);

            if ($lead) {
                return $lead;
            }
        }

        if ($normName !== '' && mb_strlen($normName, 'UTF-8') >= 4) {
            $leads = Lead::withoutGlobalScopes()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->whereRaw('LOWER(title) LIKE ?', [$normName.'%'])
                ->latest('id')
                ->limit(15)
                ->get(['id', 'person_id', 'title']);

            foreach ($leads as $candidate) {
                $title = strtolower(trim((string) $candidate->title));
                if (
                    $title === $normName
                    || str_starts_with($title, $normName.' —')
                    || str_starts_with($title, $normName.' -')
                    || str_starts_with($title, $normName.' |')
                ) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * @return array{lead_id: ?int, person_id: ?int, summary: string}|null
     */
    protected function findActiveConversation(
        ?int $teamId,
        ?Person $person,
        string $normUrl,
        string $normHandle,
        string $normName
    ): ?array {
        if (Schema::hasTable((new OutreachActivity)->getTable())) {
            $actQuery = OutreachActivity::withoutGlobalScopes()
                ->whereIn('activity_type', self::CONVERSATION_ACTIVITY_TYPES)
                ->latest('occurred_at')
                ->limit(500);

            if ($teamId !== null) {
                $actQuery->where('team_id', $teamId);
            }

            $activities = $actQuery->get([
                'id',
                'lead_id',
                'person_id',
                'platform',
                'activity_type',
                'direction',
                'sender_name',
                'sender_handle',
                'thread_url',
                'metadata',
                'occurred_at',
            ]);

            foreach ($activities as $act) {
                $matchesPerson = $person !== null && $act->person_id !== null && (int) $act->person_id === (int) $person->id;
                $meta = is_array($act->metadata) ? $act->metadata : [];
                $actUrl = (string) ($meta['post_author_url'] ?? $meta['profile_url'] ?? '');
                $actHandle = (string) ($act->sender_handle ?: ($meta['author_handle'] ?? ''));

                if ($matchesPerson || $this->authorMatches($normUrl, $normHandle, $normName, $actUrl, $actHandle, $act->sender_name)) {
                    return [
                        'lead_id' => $act->lead_id !== null ? (int) $act->lead_id : null,
                        'person_id' => $act->person_id !== null ? (int) $act->person_id : null,
                        'summary' => sprintf(
                            'Active %s conversation (%s, %s)',
                            $act->platform ?: 'social',
                            $act->activity_type,
                            $act->direction ?: 'outbound'
                        ),
                    ];
                }
            }
        }

        if ($normName !== '' && mb_strlen($normName, 'UTF-8') >= 4 && Schema::hasTable((new ChatConversation)->getTable())) {
            $convQuery = ChatConversation::withoutGlobalScopes()
                ->with('visitor')
                ->latest('last_message_at')
                ->limit(200);

            if ($teamId !== null) {
                $convQuery->where('team_id', $teamId);
            }

            foreach ($convQuery->get() as $conv) {
                $visitorName = $this->normalizeName((string) ($conv->visitor?->name ?? ''));
                if ($visitorName !== '' && $visitorName === $normName) {
                    return [
                        'lead_id' => $conv->lead_id !== null ? (int) $conv->lead_id : null,
                        'person_id' => null,
                        'summary' => 'Active live chat conversation (#'.$conv->id.')',
                    ];
                }
            }
        }

        return null;
    }

    protected function createLeadForConversation(Opportunity $opportunity, ?int $personId, string $conversationSummary): Lead
    {
        return Lead::withoutGlobalScopes()->create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $opportunity->team_id,
            'person_id' => $personId,
            'title' => mb_substr(($opportunity->author_name ? $opportunity->author_name.' — ' : '').($opportunity->title ?: 'High-Intent Opportunity'), 0, 250),
            'description' => trim(implode("\n", array_filter([
                'Auto-promoted from Opportunities Radar: '.$conversationSummary,
                "Source ({$opportunity->platform}): {$opportunity->source_url}",
                $opportunity->matched_keyword ? "Keyword: {$opportunity->matched_keyword}" : null,
                "Intent ({$opportunity->intent_score}/100): {$opportunity->intent_reason}",
                "\nSnippet:\n{$opportunity->snippet}",
            ]))),
            'user_owner_id' => $opportunity->user_id,
            'user_created_id' => $opportunity->user_id,
        ]);
    }

    protected function authorMatches(
        string $normUrl,
        string $normHandle,
        string $normName,
        ?string $otherUrl,
        ?string $otherHandle,
        ?string $otherName
    ): bool {
        $oUrl = $this->normalizeAuthorUrl((string) ($otherUrl ?? ''));
        if ($normUrl !== '' && $oUrl !== '' && $normUrl === $oUrl) {
            return true;
        }

        $oHandle = $this->normalizeHandle((string) ($otherHandle ?? ''));
        if ($normHandle !== '' && $oHandle !== '' && $normHandle === $oHandle) {
            return true;
        }

        $oName = $this->normalizeName((string) ($otherName ?? ''));
        if ($normName !== '' && $oName !== '' && mb_strlen($normName, 'UTF-8') >= 4 && $normName === $oName) {
            return true;
        }

        return false;
    }

    protected function normalizeAuthorUrl(string $url): string
    {
        $trimmed = strtolower(trim($url));
        if ($trimmed === '') {
            return '';
        }
        $withoutQuery = preg_replace('/[?#].*$/', '', $trimmed);

        return rtrim((string) ($withoutQuery ?? $trimmed), '/');
    }

    protected function normalizeHandle(string $handle): string
    {
        $clean = strtolower(trim($handle));
        $clean = ltrim($clean, '@/');
        if (str_starts_with($clean, 'u/')) {
            $clean = substr($clean, 2);
        }

        return trim($clean, '/');
    }

    protected function normalizeName(string $name): string
    {
        $clean = strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
        if (in_array($clean, self::GENERIC_AUTHOR_NAMES, true)) {
            return '';
        }

        return $clean;
    }
}
