<?php

namespace VentureDrake\LaravelCrm\Livewire\Opportunities;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Str;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;
use VentureDrake\LaravelCrm\Services\Treg\TregClient;

class OpportunitiesIndex extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $statusFilter = Opportunity::STATUS_NEW;

    public string $platformFilter = 'all';

    public string $typeFilter = 'all';

    public string $searchQuery = '';

    public function mount(): void
    {
        $profile = WorkspaceProfile::forCurrentWorkspace();
        $keywords = $profile->icp_structured_json['search_keywords'] ?? [];
        if (is_array($keywords) && ! empty($keywords[0])) {
            $this->searchQuery = (string) $keywords[0];
        }
    }

    public function discover(): void
    {
        $this->authorize('viewAny', Lead::class);

        $profile = WorkspaceProfile::forCurrentWorkspace();
        $query = trim($this->searchQuery) !== '' ? trim($this->searchQuery) : null;

        $found = app(OpportunityDiscoveryService::class)->discoverForWorkspace($profile, $query, 5);

        if ($found->isEmpty()) {
            $this->warning('No new opportunities matched that keyword right now. Try a broader ICP keyword.');

            return;
        }

        $this->statusFilter = Opportunity::STATUS_NEW;
        $this->success("Discovered {$found->count()} live opportunities.");
    }

    public function markActed(int $opportunityId): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $opp->update([
            'status' => Opportunity::STATUS_ACTED,
            'acted_at' => now(),
        ]);

        $this->success('Marked as engaged.');
    }

    public function dismiss(int $opportunityId): void
    {
        $this->authorize('viewAny', Lead::class);

        $opp = Opportunity::findOrFail($opportunityId);
        $opp->update(['status' => Opportunity::STATUS_DISMISSED]);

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
            'description' => trim("Source ({$opp->platform}): {$opp->source_url}\nKeyword: {$opp->matched_keyword}\nIntent ({$opp->intent_score}/100): {$opp->intent_reason}\n\nSnippet:\n{$opp->snippet}\n\nSuggested Draft:\n{$opp->ai_draft}"),
            'user_owner_id' => auth()->id(),
            'user_created_id' => auth()->id(),
        ];

        $lead = Lead::create($leadData);

        $opp->update([
            'lead_id' => $lead->id,
            'status' => Opportunity::STATUS_PROMOTED,
            'acted_at' => $opp->acted_at ?? now(),
        ]);

        $this->success("Promoted to Lead #{$lead->id}.");
    }

    public function render()
    {
        $query = Opportunity::query()
            ->orderByDesc('intent_score')
            ->orderByDesc('discovered_at');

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

        $counts = [
            'new' => Opportunity::query()->where('status', Opportunity::STATUS_NEW)->count(),
            'acted' => Opportunity::query()->where('status', Opportunity::STATUS_ACTED)->count(),
            'promoted' => Opportunity::query()->where('status', Opportunity::STATUS_PROMOTED)->count(),
        ];

        return view('laravel-crm::livewire.opportunities.opportunities-index', [
            'opportunities' => $query->limit(40)->get(),
            'counts' => $counts,
            'tregConfigured' => app(TregClient::class)->isConfigured(),
        ]);
    }
}
