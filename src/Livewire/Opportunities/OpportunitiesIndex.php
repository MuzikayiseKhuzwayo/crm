<?php

namespace VentureDrake\LaravelCrm\Livewire\Opportunities;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Str;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\CommentDraftingEngine;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReconciliationService;
use VentureDrake\LaravelCrm\Services\PlanEntitlementService;

class OpportunitiesIndex extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $statusFilter = Opportunity::STATUS_NEW;

    public string $platformFilter = 'all';

    public string $typeFilter = 'all';

    public string $relationshipFilter = 'all';

    public string $minIntentScore = '0';

    public string $recencyFilter = 'all';

    public string $dmFilter = 'all';

    public string $sortBy = 'intent';

    public string $feedSearch = '';

    public string $searchQuery = '';

    /** @var array<int, string> */
    public array $selectedModes = [];

    /** @var array<int, string> */
    public array $selectedSizes = [];

    /** @var array<int, string> */
    public array $customInstructions = [];

    /** @var array<int, string> */
    public array $editableDrafts = [];

    /** @var array<int, string> */
    public array $editableDmDrafts = [];

    /** @var array<string, array{status: string, count: int, message: string}> */
    public array $lastSourceStatus = [];

    public bool $showTargetingPanel = false;

    /** @var array<string, int> */
    public array $platformWeights = [];

    public string $icpKeywordsText = '';

    public string $instagramTargetHandlesText = '';

    public function mount(): void
    {
        $profile = WorkspaceProfile::forCurrentWorkspace();
        $keywords = $profile->resolvedSearchKeywords();
        $this->platformWeights = $profile->resolvedPlatformWeights();
        $this->icpKeywordsText = implode("\n", $keywords);
        $this->instagramTargetHandlesText = implode(
            "\n",
            array_map(static fn (string $h): string => '@'.$h, $profile->resolvedInstagramTargetHandles())
        );
        if (! empty($keywords[0])) {
            $this->searchQuery = (string) $keywords[0];
        }
    }

    public function applyWeightPreset(string $presetKey): void
    {
        $preset = WorkspaceProfile::DISCOVERY_WEIGHT_PRESETS[$presetKey] ?? null;
        if ($preset === null) {
            return;
        }

        $this->platformWeights = $preset['weights'];
    }

    public function saveTargetingSettings(): void
    {
        $this->authorize('viewAny', Lead::class);

        $sanitizedWeights = [];
        $weightSum = 0;
        foreach (WorkspaceProfile::DISCOVERY_PLATFORMS as $platform) {
            $val = max(0, min(100, (int) ($this->platformWeights[$platform] ?? 0)));
            $sanitizedWeights[$platform] = $val;
            $weightSum += $val;
        }

        if ($weightSum <= 0) {
            $this->warning('Set at least one platform weight above 0 before saving.');

            return;
        }

        $rawLines = preg_split('/[\r\n,]+/', $this->icpKeywordsText) ?: [];
        $seen = [];
        $keywords = [];
        foreach ($rawLines as $line) {
            $clean = trim((string) preg_replace('/\s+/', ' ', (string) $line));
            if ($clean === '') {
                continue;
            }
            $key = mb_strtolower($clean, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $keywords[] = mb_substr($clean, 0, 120);
            if (count($keywords) >= 15) {
                break;
            }
        }

        if ($keywords === []) {
            $this->warning('Add at least one ICP search keyword before saving.');

            return;
        }

        $instagramHandles = WorkspaceProfile::sanitizeInstagramHandles($this->instagramTargetHandlesText);

        $profile = WorkspaceProfile::forCurrentWorkspace();
        $icp = is_array($profile->icp_structured_json) ? $profile->icp_structured_json : [];
        $icp['platform_weights'] = $sanitizedWeights;
        $icp['search_keywords'] = $keywords;
        $icp['instagram_target_handles'] = $instagramHandles;

        $profile->update(['icp_structured_json' => $icp]);

        $this->platformWeights = $profile->resolvedPlatformWeights();
        $this->icpKeywordsText = implode("\n", $keywords);
        $this->instagramTargetHandlesText = implode(
            "\n",
            array_map(static fn (string $h): string => '@'.$h, $profile->resolvedInstagramTargetHandles())
        );
        if (trim($this->searchQuery) === '') {
            $this->searchQuery = $keywords[0];
        }

        $handleSummary = count($instagramHandles) > 0
            ? ' and '.count($instagramHandles).' IG '.Str::plural('handle', count($instagramHandles))
            : '';

        $this->success('Saved platform weights, '.count($keywords).' ICP '.Str::plural('keyword', count($keywords)).$handleSummary.'.');
    }

    public function discover(): void
    {
        $this->authorize('viewAny', Lead::class);

        $entitlements = app(PlanEntitlementService::class);
        $usage = $entitlements->opportunityDiscoveryUsage();

        if (! $usage['allowed']) {
            $this->warning($usage['reason'] ?? 'Daily discovery limit reached. Upgrade your plan or try again tomorrow.');

            return;
        }

        $entitlements->recordOpportunityDiscovery();

        $profile = WorkspaceProfile::forCurrentWorkspace();
        $query = trim($this->searchQuery) !== '' ? trim($this->searchQuery) : null;

        $service = app(OpportunityDiscoveryService::class);
        $found = $service->discoverForWorkspace($profile, $query, 5);
        $this->lastSourceStatus = $service->lastSourceHealth();

        if ($found->isEmpty()) {
            $this->warning('No new opportunities matched that keyword right now. Try a broader ICP keyword or check source status below.');

            return;
        }

        $this->statusFilter = Opportunity::STATUS_NEW;
        $this->success("Discovered {$found->count()} live opportunities.");
    }

    public function redraft(int $opportunityId, ?string $mode = null): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $chosenMode = $mode ?: ($this->selectedModes[$opportunityId] ?? $opp->draft_mode ?? 'authority');
        $chosenSize = $this->selectedSizes[$opportunityId] ?? $opp->draft_size ?? 'medium';
        $instruction = trim((string) ($this->customInstructions[$opportunityId] ?? ''));

        $this->selectedModes[$opportunityId] = $chosenMode;
        $this->selectedSizes[$opportunityId] = $chosenSize;

        $profile = WorkspaceProfile::forCurrentWorkspace();
        $result = app(CommentDraftingEngine::class)->draftComment([
            'platform' => $opp->platform,
            'post_text' => $opp->snippet,
            'post_url' => $opp->source_url,
            'post_author' => $opp->author_name,
            'mode' => $chosenMode,
            'size' => $chosenSize,
            'custom_instruction' => $instruction,
            'workspace_profile' => $profile,
        ]);

        $history = is_array($opp->draft_history_json) ? $opp->draft_history_json : [];
        if (trim((string) $opp->ai_draft) !== '' && trim((string) $opp->ai_draft) !== trim($result['draft'])) {
            array_unshift($history, [
                'draft' => (string) $opp->ai_draft,
                'mode' => (string) ($opp->draft_mode ?: 'helpful'),
                'size' => (string) ($opp->draft_size ?: 'medium'),
                'created_at' => now()->toIso8601String(),
            ]);
            $history = array_slice($history, 0, 8);
        }

        $opp->update([
            'ai_draft' => $result['draft'],
            'draft_mode' => $result['mode'],
            'draft_size' => $result['size'],
            'draft_history_json' => $history,
        ]);

        $this->editableDrafts[$opportunityId] = $result['draft'];
        $modeLabel = CommentDraftingEngine::MODES[$result['mode']]['label'] ?? ucfirst($result['mode']);
        $this->success("Redrafted in {$modeLabel} angle.");
    }

    public function redraftDm(int $opportunityId): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $instruction = trim((string) ($this->customInstructions[$opportunityId] ?? ''));
        $profile = WorkspaceProfile::forCurrentWorkspace();

        $result = app(CommentDraftingEngine::class)->draftPairedDm([
            'platform' => $opp->platform,
            'post_author' => $opp->author_name,
            'post_text' => $opp->snippet,
            'custom_instruction' => $instruction,
            'workspace_profile' => $profile,
        ]);

        $opp->update(['dm_draft' => $result['draft']]);
        $this->editableDmDrafts[$opportunityId] = $result['draft'];
        $this->success('Drafted 1:1 DM follow-up.');
    }

    public function saveDraftEdits(int $opportunityId): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $updates = [];

        if (array_key_exists($opportunityId, $this->editableDrafts)) {
            $updates['ai_draft'] = trim((string) $this->editableDrafts[$opportunityId]);
        }
        if (array_key_exists($opportunityId, $this->editableDmDrafts)) {
            $updates['dm_draft'] = trim((string) $this->editableDmDrafts[$opportunityId]) ?: null;
        }

        if ($updates !== []) {
            $opp->update($updates);
            $this->success('Draft saved.');
        }
    }

    public function restoreDraftVersion(int $opportunityId, int $historyIndex): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $history = is_array($opp->draft_history_json) ? $opp->draft_history_json : [];

        if (! isset($history[$historyIndex]['draft'])) {
            return;
        }

        $restored = $history[$historyIndex];
        $opp->update([
            'ai_draft' => (string) $restored['draft'],
            'draft_mode' => (string) ($restored['mode'] ?? $opp->draft_mode ?? 'authority'),
            'draft_size' => (string) ($restored['size'] ?? $opp->draft_size ?? 'medium'),
        ]);

        $this->editableDrafts[$opportunityId] = (string) $restored['draft'];
        $this->selectedModes[$opportunityId] = (string) ($restored['mode'] ?? 'authority');
        $this->selectedSizes[$opportunityId] = (string) ($restored['size'] ?? 'medium');
        $this->info('Restored previous draft.');
    }

    public function markAttempted(int $opportunityId): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        if (in_array($opp->status, [Opportunity::STATUS_ACTED, Opportunity::STATUS_PROMOTED], true)) {
            return;
        }

        $opp->update([
            'status' => Opportunity::STATUS_ATTEMPTED,
            'stage_reason' => null,
            'stage_note' => null,
            'attempted_at' => now(),
        ]);

        $this->info('Moved to Attempted. Confirm Engaged once posted, or flag Pending Access if gated.');
    }

    public function markPendingAccess(int $opportunityId, string $reason = Opportunity::REASON_GROUP_JOIN_PENDING, ?string $note = null): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $validReason = array_key_exists($reason, Opportunity::PENDING_ACCESS_REASONS)
            ? $reason
            : Opportunity::REASON_ACCESS_OTHER;

        $cleanNote = $note !== null ? trim($note) : null;

        $opp->update([
            'status' => Opportunity::STATUS_PENDING_ACCESS,
            'stage_reason' => $validReason,
            'stage_note' => ($cleanNote !== null && $cleanNote !== '') ? mb_substr($cleanNote, 0, 500) : null,
            'attempted_at' => $opp->attempted_at ?? now(),
        ]);

        $label = Opportunity::PENDING_ACCESS_REASONS[$validReason] ?? 'Pending Access';
        $this->warning("Moved to Pending Access ({$label}). Re-engage once access is granted.");
    }

    public function markActed(int $opportunityId): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $wasPromoted = $opp->status === Opportunity::STATUS_PROMOTED && $opp->lead_id !== null;

        if (! $wasPromoted) {
            $opp->update([
                'status' => Opportunity::STATUS_ACTED,
                'stage_reason' => null,
                'stage_note' => null,
                'attempted_at' => $opp->attempted_at ?? now(),
                'acted_at' => now(),
            ]);
        }

        $platform = \VentureDrake\LaravelCrm\Services\SocialWarmupService::normalizePlatform((string) ($opp->platform ?: 'linkedin'));
        $teamId = $opp->team_id !== null ? (int) $opp->team_id : null;
        $accountKey = \VentureDrake\LaravelCrm\Models\SocialAccountHealth::withoutGlobalScopes()
            ->where('platform', $platform)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->value('account_key') ?: 'default';

        app(\VentureDrake\LaravelCrm\Services\SocialWarmupService::class)->recordHumanEngagement(
            $platform,
            (string) $accountKey,
            $teamId,
            [
                'source' => 'opportunity',
                'opportunity_id' => $opp->id,
                'post_url' => $opp->source_url,
                'comment_preview' => \Illuminate\Support\Str::limit((string) ($this->editableDrafts[$opportunityId] ?? $opp->ai_draft ?? ''), 160),
            ]
        );

        $reconciled = app(OpportunityReconciliationService::class)->reconcileOpportunity($opp->fresh());
        if (in_array($reconciled['action'], ['promoted_from_lead', 'promoted_from_conversation'], true) && $reconciled['lead_id']) {
            $this->success("Marked as engaged & auto-promoted to Lead #{$reconciled['lead_id']}.");

            return;
        }

        $this->success('Marked as engaged & logged as proof-of-human warmup.');
    }

    public function reconcileOpportunities(): void
    {
        $this->authorize('viewAny', Lead::class);

        $profile = WorkspaceProfile::forCurrentWorkspace();
        $teamId = $profile->team_id !== null ? (int) $profile->team_id : null;

        $summary = app(OpportunityReconciliationService::class)->reconcileForTeam($teamId, 200);
        $promoted = $summary['promoted_from_lead'] + $summary['promoted_from_conversation'];

        if ($promoted > 0) {
            $this->success("Verified {$summary['checked']} opportunities: auto-promoted {$promoted} ({$summary['promoted_from_lead']} Lead, {$summary['promoted_from_conversation']} Conversation).");

            return;
        }

        $this->info("Verified {$summary['checked']} opportunities — all synced, no new Lead or conversation matches yet.");
    }

    public function dismiss(int $opportunityId, ?string $reason = null): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $validReason = ($reason !== null && array_key_exists($reason, Opportunity::DISMISS_REASONS))
            ? $reason
            : null;

        $opp->update([
            'status' => Opportunity::STATUS_DISMISSED,
            'stage_reason' => $validReason,
        ]);

        if ($validReason !== null) {
            $label = Opportunity::DISMISS_REASONS[$validReason];
            $this->info("Opportunity dismissed ({$label}).");

            return;
        }

        $this->info('Opportunity dismissed.');
    }

    public function promoteToLead(int $opportunityId): void
    {
        $this->authorize('create', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);

        if ($opp->lead_id) {
            $this->info('Already promoted to a Lead.');

            return;
        }

        $leadData = [
            'external_id' => (string) Str::uuid(),
            'title' => mb_substr(($opp->author_name ? $opp->author_name.' — ' : '').($opp->title ?: 'High-Intent Opportunity'), 0, 250),
            'description' => trim(implode("\n", array_filter([
                "Source ({$opp->platform}): {$opp->source_url}",
                "Keyword: {$opp->matched_keyword}",
                "Intent ({$opp->intent_score}/100): {$opp->intent_reason}",
                $opp->author_touchpoint_count > 0 ? "Tracked Profile Touchpoints: {$opp->author_touchpoint_count} ({$opp->relationship_stage})" : null,
                "\nSnippet:\n{$opp->snippet}",
                $opp->ai_draft ? "\nPublic Reply Draft:\n{$opp->ai_draft}" : null,
                $opp->dm_draft ? "\nPaired 1:1 DM Draft:\n{$opp->dm_draft}" : null,
            ]))),
            'user_owner_id' => auth()->id(),
            'user_created_id' => auth()->id(),
        ];

        $lead = Lead::create($leadData);

        $opp->update([
            'lead_id' => $lead->id,
            'status' => Opportunity::STATUS_PROMOTED,
            'relationship_stage' => Opportunity::RELATIONSHIP_LEAD,
            'acted_at' => $opp->acted_at ?? now(),
        ]);

        $this->success("Promoted to Lead #{$lead->id}.");
    }

    public function resetFilters(): void
    {
        $this->platformFilter = 'all';
        $this->typeFilter = 'all';
        $this->relationshipFilter = 'all';
        $this->minIntentScore = '0';
        $this->recencyFilter = 'all';
        $this->dmFilter = 'all';
        $this->sortBy = 'intent';
        $this->feedSearch = '';
    }

    public function render()
    {
        $query = Opportunity::query();

        match ($this->sortBy) {
            'newest' => $query->orderByDesc('discovered_at')->orderByDesc('intent_score'),
            'touches' => $query->orderByDesc('author_touchpoint_count')->orderByDesc('intent_score')->orderByDesc('discovered_at'),
            default => $query->orderByDesc('intent_score')->orderByDesc('author_touchpoint_count')->orderByDesc('discovered_at'),
        };

        if ($this->statusFilter !== 'all') {
            $query->where('status', $this->statusFilter);
        } else {
            $query->where('status', '!=', Opportunity::STATUS_DISMISSED);
        }

        if ($this->platformFilter !== 'all') {
            $query->where('platform', $this->platformFilter);
        }

        if ($this->typeFilter !== 'all') {
            $query->where('type', $this->typeFilter);
        }

        if ($this->relationshipFilter === 'warming') {
            $query->where(function ($q) {
                $q->where('author_touchpoint_count', '>', 0)
                    ->orWhere('relationship_stage', '!=', Opportunity::RELATIONSHIP_COLD);
            });
        }

        $minScore = (int) $this->minIntentScore;
        if ($minScore > 0) {
            $query->where('intent_score', '>=', $minScore);
        }

        if ($this->recencyFilter !== 'all') {
            $cutoff = match ($this->recencyFilter) {
                '24h' => now()->subDay(),
                '7d' => now()->subDays(7),
                '14d' => now()->subDays(14),
                default => null,
            };
            if ($cutoff !== null) {
                $query->where('discovered_at', '>=', $cutoff);
            }
        }

        if ($this->dmFilter === 'has_dm') {
            $query->whereNotNull('dm_draft')->where('dm_draft', '!=', '');
        }

        $feedNeedle = trim($this->feedSearch);
        if ($feedNeedle !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $feedNeedle).'%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)
                    ->orWhere('snippet', 'like', $like)
                    ->orWhere('author_name', 'like', $like)
                    ->orWhere('matched_keyword', 'like', $like)
                    ->orWhere('intent_reason', 'like', $like);
            });
        }

        $opportunities = $query->limit(40)->get();

        foreach ($opportunities as $opp) {
            if (! array_key_exists($opp->id, $this->selectedModes)) {
                $this->selectedModes[$opp->id] = (string) ($opp->draft_mode ?: 'helpful');
            }
            if (! array_key_exists($opp->id, $this->selectedSizes)) {
                $this->selectedSizes[$opp->id] = (string) ($opp->draft_size ?: 'medium');
            }
            if (! array_key_exists($opp->id, $this->editableDrafts)) {
                $this->editableDrafts[$opp->id] = (string) ($opp->ai_draft ?? '');
            }
            if (! array_key_exists($opp->id, $this->editableDmDrafts)) {
                $this->editableDmDrafts[$opp->id] = (string) ($opp->dm_draft ?? '');
            }
        }

        $counts = [
            'new' => Opportunity::query()->where('status', Opportunity::STATUS_NEW)->count(),
            'attempted' => Opportunity::query()->where('status', Opportunity::STATUS_ATTEMPTED)->count(),
            'pending_access' => Opportunity::query()->where('status', Opportunity::STATUS_PENDING_ACCESS)->count(),
            'acted' => Opportunity::query()->where('status', Opportunity::STATUS_ACTED)->count(),
            'promoted' => Opportunity::query()->where('status', Opportunity::STATUS_PROMOTED)->count(),
            'warming' => Opportunity::query()->where('status', '!=', Opportunity::STATUS_DISMISSED)->where('author_touchpoint_count', '>', 0)->count(),
        ];

        $activeFilterCount = collect([
            $this->platformFilter !== 'all',
            $this->typeFilter !== 'all',
            $this->relationshipFilter !== 'all',
            (int) $this->minIntentScore > 0,
            $this->recencyFilter !== 'all',
            $this->dmFilter !== 'all',
            $this->sortBy !== 'intent',
            $feedNeedle !== '',
        ])->filter()->count();

        $lastDiscoveredAt = Opportunity::query()->max('discovered_at');
        $entitlements = app(PlanEntitlementService::class);
        $previewProfile = new WorkspaceProfile([
            'icp_structured_json' => ['platform_weights' => $this->platformWeights],
        ]);
        $savedProfile = WorkspaceProfile::forCurrentWorkspace();

        return view('laravel-crm::livewire.opportunities.opportunities-index', [
            'opportunities' => $opportunities,
            'counts' => $counts,
            'activeFilterCount' => $activeFilterCount,
            'autoDiscoverEnabled' => (bool) config('laravel-crm.opportunities.auto_discover_enabled', true),
            'autoDiscoverIntervalHours' => max(1, (int) config('laravel-crm.opportunities.auto_discover_interval_hours', 6)),
            'lastDiscoveredAt' => $lastDiscoveredAt ? \Illuminate\Support\Carbon::parse($lastDiscoveredAt) : null,
            'discoveryUsage' => $entitlements->opportunityDiscoveryUsage(),
            'checkoutUrls' => $entitlements->checkoutUrls(),
            'modeOptions' => CommentDraftingEngine::modeOptions(),
            'sizeOptions' => CommentDraftingEngine::sizeOptions(),
            'previewCaps' => $previewProfile->resolvedPlatformCaps(15),
            'previewOrder' => $previewProfile->resolvedPlatformOrder(),
            'weightPresets' => WorkspaceProfile::DISCOVERY_WEIGHT_PRESETS,
            'savedKeywords' => $savedProfile->resolvedSearchKeywords(),
            'pendingAccessReasons' => Opportunity::PENDING_ACCESS_REASONS,
        ]);
    }
}
