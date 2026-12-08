<?php

namespace VentureDrake\LaravelCrm\Livewire\SmsCampaigns;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsCampaignRecipient;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;

class SmsCampaignIndex extends Component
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
            ['key' => 'from', 'label' => ucfirst(__('laravel-crm::lang.sender_id'))],
            ['key' => 'status', 'label' => ucfirst(__('laravel-crm::lang.status'))],
            ['key' => 'total_recipients', 'label' => ucfirst(__('laravel-crm::lang.recipients'))],
            ['key' => 'scheduled_at', 'label' => ucfirst(__('laravel-crm::lang.scheduled_at'))],
            ['key' => 'sent_at', 'label' => ucfirst(__('laravel-crm::lang.sent_at'))],
        ];
    }

    public function campaigns(): LengthAwarePaginator
    {
        return SmsCampaign::query()
            ->when($this->search, function (Builder $q) {
                $q->where(function ($q) {
                    $q->where('name', 'like', "%$this->search%")
                        ->orWhere('campaign_id', 'like', "%$this->search%");
                });
            })
            ->when($this->status, fn (Builder $q) => $q->where('status', $this->status))
            ->orderBy(...array_values($this->sortBy))
            ->paginate(25);
    }

    public function delete($id)
    {
        if ($campaign = SmsCampaign::find($id)) {
            $this->authorize('delete', $campaign);
            $campaign->delete();
            $this->success(ucfirst(__('laravel-crm::lang.sms_campaign')).' '.__('laravel-crm::lang.deleted'));
        }
    }

    /**
     * @return array{active_driver: ?string, active_provider_label: string, sms_configured: bool, sent_today: int, delivery_rate: float, opt_outs: int}
     */
    public function telemetry(SmsManager $smsManager): array
    {
        $activeDriver = $smsManager->activeDriverKey();
        $smsConfigured = $smsManager->isConfigured();
        $drivers = $smsManager->availableDrivers();
        $activeProviderLabel = $activeDriver
            ? ($drivers[$activeDriver] ?? ucfirst($activeDriver))
            : ucfirst(__('laravel-crm::lang.not_configured'));

        $sentToday = SmsCampaignRecipient::query()
            ->whereHas('campaign')
            ->whereIn('status', ['sent', 'delivered'])
            ->whereDate('sent_at', Carbon::today())
            ->count();

        $totals = SmsCampaign::query()
            ->selectRaw('COALESCE(SUM(sent_count), 0) as sent, COALESCE(SUM(delivered_count), 0) as delivered, COALESCE(SUM(failed_count), 0) as failed, COALESCE(SUM(unsubscribes_count), 0) as unsubscribes')
            ->first();

        $totalSent = (int) ($totals->sent ?? 0);
        $totalDelivered = (int) ($totals->delivered ?? 0);
        $totalFailed = (int) ($totals->failed ?? 0);
        $optOuts = (int) ($totals->unsubscribes ?? 0);

        if ($totalDelivered > 0) {
            $deliveryRate = round(($totalDelivered / max($totalSent, $totalDelivered)) * 100, 1);
        } elseif (($totalSent + $totalFailed) > 0) {
            $deliveryRate = round(($totalSent / ($totalSent + $totalFailed)) * 100, 1);
        } else {
            $deliveryRate = 0.0;
        }

        return [
            'active_driver' => $activeDriver,
            'active_provider_label' => $activeProviderLabel,
            'sms_configured' => $smsConfigured,
            'sent_today' => $sentToday,
            'delivery_rate' => $deliveryRate,
            'opt_outs' => $optOuts,
        ];
    }

    public function render(SmsManager $smsManager)
    {
        $telemetry = $this->telemetry($smsManager);

        return view('laravel-crm::livewire.sms-campaigns.sms-campaign-index', [
            'headers' => $this->headers(),
            'campaigns' => $this->campaigns(),
            'statuses' => $this->statuses(),
            'smsConfigured' => $telemetry['sms_configured'],
            'telemetry' => $telemetry,
        ]);
    }
}
