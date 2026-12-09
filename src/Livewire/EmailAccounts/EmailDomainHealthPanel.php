<?php

namespace VentureDrake\LaravelCrm\Livewire\EmailAccounts;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\ChannelHealthOverviewService;
use VentureDrake\LaravelCrm\Services\EmailDomainHealthService;
use VentureDrake\LaravelCrm\Services\SocialAccountHealthService;

class EmailDomainHealthPanel extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $activeTab = 'all';

    public string $newDomain = '';

    public string $newDkimSelector = '';

    public ?int $editingSelectorId = null;

    public string $editingSelectorValue = '';

    /** @var array<int, bool> */
    public array $expandedDomains = [];

    /** @var array<int, bool> */
    public array $expandedSocials = [];

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['all', 'email', 'social'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function domainHealths(): Collection
    {
        return EmailDomainHealth::query()
            ->orderBy('domain')
            ->get();
    }

    public function socialHealths(): Collection
    {
        return SocialAccountHealth::query()
            ->orderBy('score')
            ->orderBy('platform')
            ->orderBy('account_key')
            ->get();
    }

    public function runAllChecks(): void
    {
        $this->authorize('create', EmailDomainHealth::class);

        $service = app(EmailDomainHealthService::class);
        $socialService = app(SocialAccountHealthService::class);
        $teamId = $this->currentTeamId();

        $checkedConnected = $service->checkAllConnectedDomains($teamId);

        // Also refresh any manually added domains already tracked for this team.
        $existing = EmailDomainHealth::query()->get();
        foreach ($existing as $record) {
            $service->checkDomain($record->domain, $record->dkim_selector, $record->team_id);
        }

        $checkedSocial = $socialService->evaluateAllConnectedAccounts($teamId);
        $totalEmail = max($checkedConnected, $existing->count());

        $this->success("Health check completed for {$totalEmail} email domain(s) and {$checkedSocial} social account(s).");
    }

    public function recheckSocialAccount(int $id): void
    {
        $health = SocialAccountHealth::findOrFail($id);
        $this->authorize('update', $health);

        $updated = app(SocialAccountHealthService::class)->evaluateAccount(
            $health->platform,
            $health->account_key,
            $health->team_id !== null ? (int) $health->team_id : null,
        );

        $this->success("Re-checked {$updated->platform} ({$updated->account_key}): {$updated->score}/100 ({$updated->status}).");
    }

    public function clearSocialProbation(int $id): void
    {
        $health = SocialAccountHealth::findOrFail($id);
        $this->authorize('update', $health);

        $updated = app(SocialAccountHealthService::class)->clearProbation($health);

        $this->success("Cleared probation for {$updated->platform} ({$updated->account_key}): {$updated->score}/100.");
    }

    public function toggleSocialExpanded(int $id): void
    {
        $this->expandedSocials[$id] = ! ($this->expandedSocials[$id] ?? false);
    }

    public function addDomain(): void
    {
        $this->authorize('create', EmailDomainHealth::class);

        $this->validate([
            'newDomain' => ['required', 'string', 'max:253'],
            'newDkimSelector' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $health = app(EmailDomainHealthService::class)->checkDomain(
                $this->newDomain,
                $this->newDkimSelector !== '' ? $this->newDkimSelector : null,
                $this->currentTeamId(),
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('newDomain', $e->getMessage());

            return;
        }

        $this->newDomain = '';
        $this->newDkimSelector = '';
        $this->expandedDomains[$health->id] = ! $health->isHealthy();

        $this->success("Checked {$health->domain}: {$health->score}/100 ({$health->status}).");
    }

    public function checkDomain(int $id): void
    {
        $health = EmailDomainHealth::findOrFail($id);
        $this->authorize('update', $health);

        $updated = app(EmailDomainHealthService::class)->checkDomain(
            $health->domain,
            $health->dkim_selector,
            $health->team_id,
        );

        $this->success("Re-checked {$updated->domain}: {$updated->score}/100 ({$updated->status}).");
    }

    public function openSelectorEditor(int $id): void
    {
        $health = EmailDomainHealth::findOrFail($id);
        $this->editingSelectorId = $health->id;
        $this->editingSelectorValue = (string) ($health->dkim_selector ?? '');
    }

    public function cancelSelectorEditor(): void
    {
        $this->editingSelectorId = null;
        $this->editingSelectorValue = '';
    }

    public function saveDkimSelector(int $id): void
    {
        $health = EmailDomainHealth::findOrFail($id);
        $this->authorize('update', $health);

        $this->validate([
            'editingSelectorValue' => ['nullable', 'string', 'max:128'],
        ]);

        $selector = trim($this->editingSelectorValue) !== '' ? trim($this->editingSelectorValue) : null;
        $health->dkim_selector = $selector;
        $health->save();

        $updated = app(EmailDomainHealthService::class)->checkDomain(
            $health->domain,
            $selector,
            $health->team_id,
        );

        $this->cancelSelectorEditor();

        $this->success("Updated DKIM selector and re-checked {$updated->domain}: {$updated->score}/100.");
    }

    public function removeDomain(int $id): void
    {
        $health = EmailDomainHealth::findOrFail($id);
        $this->authorize('delete', $health);

        $domain = $health->domain;
        $health->delete();
        unset($this->expandedDomains[$id]);

        $this->success("Removed {$domain} from domain health monitoring.");
    }

    public function toggleExpanded(int $id): void
    {
        $this->expandedDomains[$id] = ! ($this->expandedDomains[$id] ?? false);
    }

    protected function currentTeamId(): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $teamId = auth()->user()?->currentTeam?->id;

        return $teamId !== null ? (int) $teamId : null;
    }

    public function render()
    {
        $domainHealths = $this->domainHealths();
        $socialHealths = $this->socialHealths();
        $summary = app(ChannelHealthOverviewService::class)->summary($domainHealths, $socialHealths);

        return view('laravel-crm::livewire.email-accounts.email-domain-health-panel', [
            'domainHealths' => $domainHealths,
            'socialHealths' => $socialHealths,
            'healthSummary' => $summary,
        ]);
    }
}
