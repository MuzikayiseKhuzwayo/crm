<?php

namespace VentureDrake\LaravelCrm\Livewire\EmailCampaigns;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

class EmailCampaignIndex extends Component
{
    use AuthorizesRequests;
    use Toast;
    use WithPagination;

    public $layout = 'index';

    #[Url]
    public string $search = '';

    #[Url]
    public ?string $status = '';

    #[Url]
    public array $sortBy = ['column' => 'created_at', 'direction' => 'desc'];

    public function statuses(): array
    {
        return [
            ['id' => 'draft', 'name' => ucfirst(__('laravel-crm::lang.campaign_status_draft'))],
            ['id' => 'scheduled', 'name' => ucfirst(__('laravel-crm::lang.campaign_status_scheduled'))],
            ['id' => 'sending', 'name' => ucfirst(__('laravel-crm::lang.campaign_status_sending'))],
            ['id' => 'sent', 'name' => ucfirst(__('laravel-crm::lang.campaign_status_sent'))],
            ['id' => 'cancelled', 'name' => ucfirst(__('laravel-crm::lang.campaign_status_cancelled'))],
            ['id' => 'failed', 'name' => ucfirst(__('laravel-crm::lang.campaign_status_failed'))],
        ];
    }

    public function headers(): array
    {
        return [
            ['key' => 'campaign_id', 'label' => ucfirst(__('laravel-crm::lang.number'))],
            ['key' => 'name', 'label' => ucfirst(__('laravel-crm::lang.name'))],
            ['key' => 'subject', 'label' => ucfirst(__('laravel-crm::lang.subject'))],
            ['key' => 'status', 'label' => ucfirst(__('laravel-crm::lang.status'))],
            ['key' => 'total_recipients', 'label' => ucfirst(__('laravel-crm::lang.recipients'))],
            ['key' => 'scheduled_at', 'label' => ucfirst(__('laravel-crm::lang.scheduled_at'))],
            ['key' => 'sent_at', 'label' => ucfirst(__('laravel-crm::lang.sent_at'))],
        ];
    }

    public function campaigns(): LengthAwarePaginator
    {
        return EmailCampaign::query()
            ->when($this->search, function (Builder $q) {
                $q->where(function ($q) {
                    $q->where('name', 'like', "%$this->search%")
                        ->orWhere('subject', 'like', "%$this->search%")
                        ->orWhere('campaign_id', 'like', "%$this->search%");
                });
            })
            ->when($this->status, fn (Builder $q) => $q->where('status', $this->status))
            ->orderBy(...array_values($this->sortBy))
            ->paginate(25);
    }

    /**
     * @return array{
     *     total_mailboxes: int,
     *     active_mailboxes: int,
     *     circuit_broken_count: int,
     *     circuit_broken_reason: ?string,
     *     circuit_broken_at: ?Carbon,
     *     avg_domain_health_score: ?int,
     *     checked_domains_count: int,
     *     domain_health_badge_class: string,
     *     domain_health_label: string,
     *     sent_today: int,
     *     effective_daily_limit: int,
     *     sent_30d: int,
     *     open_rate_30d: float,
     *     click_rate_30d: float
     * }
     */
    public function telemetry(EmailWarmupGovernor $governor): array
    {
        $now = now();
        $accounts = EmailAccount::query()->get();

        $totalMailboxes = $accounts->count();
        $activeAccounts = $accounts->filter(fn (EmailAccount $a) => $a->is_active && ! $a->circuit_broken);
        $activeMailboxes = $activeAccounts->count();

        $circuitBrokenAccounts = $accounts
            ->filter(fn (EmailAccount $a) => (bool) $a->circuit_broken)
            ->sortByDesc('circuit_broken_at');
        $circuitBrokenCount = $circuitBrokenAccounts->count();
        $latestTripped = $circuitBrokenAccounts->first();

        $sentToday = 0;
        $effectiveDailyLimit = 0;
        foreach ($activeAccounts as $account) {
            $sentToday += $account->effectiveSentToday($now);
            $effectiveDailyLimit += $governor->effectiveDailyLimit($account, $now);
        }

        $domainHealths = EmailDomainHealth::query()->get();
        $checkedDomainsCount = $domainHealths->count();
        $avgDomainHealthScore = $checkedDomainsCount > 0
            ? (int) round((float) $domainHealths->avg('score'))
            : null;

        if ($avgDomainHealthScore === null) {
            $domainHealthBadgeClass = 'badge-neutral text-white';
            $domainHealthLabel = 'Unchecked';
        } elseif ($avgDomainHealthScore >= 80) {
            $domainHealthBadgeClass = 'badge-success text-white';
            $domainHealthLabel = 'Healthy';
        } elseif ($avgDomainHealthScore >= 50) {
            $domainHealthBadgeClass = 'badge-warning';
            $domainHealthLabel = 'Warning';
        } else {
            $domainHealthBadgeClass = 'badge-error text-white';
            $domainHealthLabel = 'Critical';
        }

        $cutoff = $now->copy()->subDays(30);
        $recentRecipients = EmailCampaignRecipient::query()
            ->whereHas('campaign')
            ->where('status', 'sent')
            ->where('sent_at', '>=', $cutoff);

        $sent30d = (clone $recentRecipients)->count();
        $opened30d = (clone $recentRecipients)
            ->where(function (Builder $q) {
                $q->whereNotNull('first_opened_at')
                    ->orWhere('opens_count', '>', 0);
            })
            ->count();
        $clicked30d = (clone $recentRecipients)
            ->where(function (Builder $q) {
                $q->whereNotNull('first_clicked_at')
                    ->orWhere('clicks_count', '>', 0);
            })
            ->count();

        $openRate30d = $sent30d > 0 ? round(($opened30d / $sent30d) * 100, 1) : 0.0;
        $clickRate30d = $sent30d > 0 ? round(($clicked30d / $sent30d) * 100, 1) : 0.0;

        return [
            'total_mailboxes' => $totalMailboxes,
            'active_mailboxes' => $activeMailboxes,
            'circuit_broken_count' => $circuitBrokenCount,
            'circuit_broken_reason' => $latestTripped?->circuit_broken_reason,
            'circuit_broken_at' => $latestTripped?->circuit_broken_at,
            'avg_domain_health_score' => $avgDomainHealthScore,
            'checked_domains_count' => $checkedDomainsCount,
            'domain_health_badge_class' => $domainHealthBadgeClass,
            'domain_health_label' => $domainHealthLabel,
            'sent_today' => $sentToday,
            'effective_daily_limit' => $effectiveDailyLimit,
            'sent_30d' => $sent30d,
            'open_rate_30d' => $openRate30d,
            'click_rate_30d' => $clickRate30d,
        ];
    }

    public function delete($id)
    {
        if ($campaign = EmailCampaign::find($id)) {
            $this->authorize('delete', $campaign);
            $campaign->delete();
            $this->success(ucfirst(__('laravel-crm::lang.email_campaign')).' '.__('laravel-crm::lang.deleted'));
        }
    }

    public function render()
    {
        return view('laravel-crm::livewire.email-campaigns.email-campaign-index', [
            'headers' => $this->headers(),
            'campaigns' => $this->campaigns(),
            'statuses' => $this->statuses(),
            'telemetry' => $this->telemetry(app(EmailWarmupGovernor::class)),
        ]);
    }
}
