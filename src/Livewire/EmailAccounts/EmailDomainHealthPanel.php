<?php

namespace VentureDrake\LaravelCrm\Livewire\EmailAccounts;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Services\EmailDomainHealthService;

class EmailDomainHealthPanel extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $newDomain = '';

    public string $newDkimSelector = '';

    public ?int $editingSelectorId = null;

    public string $editingSelectorValue = '';

    /** @var array<int, bool> */
    public array $expandedDomains = [];

    public function domainHealths(): Collection
    {
        return EmailDomainHealth::query()
            ->orderBy('domain')
            ->get();
    }

    public function runAllChecks(): void
    {
        $this->authorize('create', EmailDomainHealth::class);

        $service = app(EmailDomainHealthService::class);
        $teamId = $this->currentTeamId();

        $checkedConnected = $service->checkAllConnectedDomains($teamId);

        // Also refresh any manually added domains already tracked for this team.
        $existing = EmailDomainHealth::query()->get();
        foreach ($existing as $record) {
            $service->checkDomain($record->domain, $record->dkim_selector, $record->team_id);
        }

        $total = max($checkedConnected, $existing->count());
        $this->success("Health check completed for {$total} domain(s).");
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
        return view('laravel-crm::livewire.email-accounts.email-domain-health-panel', [
            'domainHealths' => $this->domainHealths(),
        ]);
    }
}
