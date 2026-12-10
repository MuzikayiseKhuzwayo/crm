<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Integrations\PayPal;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mary\Traits\Toast;
use Throwable;
use VentureDrake\LaravelCrm\Models\PayPalTransaction;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\PayPalService;
use VentureDrake\LaravelCrm\Services\SettingService;

class PayPalConnect extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $mode = 'live';

    /**
     * Plain-text inputs for entering or rotating credentials.
     * Never seeded with stored secrets so Livewire snapshots never expose them.
     */
    public ?string $client_id_input = null;

    public ?string $client_secret_input = null;

    public ?string $webhook_id_input = null;

    #[Locked]
    public bool $has_client_id = false;

    #[Locked]
    public ?string $client_id_mask = null;

    #[Locked]
    public bool $has_client_secret = false;

    #[Locked]
    public ?string $client_secret_mask = null;

    #[Locked]
    public bool $has_webhook_id = false;

    #[Locked]
    public ?string $webhook_id_mask = null;

    #[Locked]
    public bool $stored_in_db = false;

    #[Locked]
    public bool $verified = false;

    #[Locked]
    public ?string $verified_mode = null;

    #[Locked]
    public ?string $webhook_url = null;

    #[Locked]
    public array $webhook_events = [];

    #[Locked]
    public ?string $errorMessage = null;

    public function mount(PayPalService $payPal): void
    {
        $this->authorize('view', Setting::class);

        $this->loadStoredState($payPal);

        if ($payPal->isConfigured()) {
            $this->runVerification($payPal);
        }
    }

    protected function rules(): array
    {
        return [
            'mode' => 'required|in:live,sandbox',
            'client_id_input' => $this->has_client_id ? 'nullable|string|max:512' : 'required|string|max:512',
            'client_secret_input' => $this->has_client_secret ? 'nullable|string|max:512' : 'required|string|max:512',
            'webhook_id_input' => 'nullable|string|max:255',
        ];
    }

    public function save(PayPalService $payPal, SettingService $settings): void
    {
        $this->authorize('update', Setting::class);

        $this->validate();

        $settings->set('paypal_mode', $this->mode);

        if (filled($this->client_id_input)) {
            $settings->setEncrypted('paypal_client_id', trim((string) $this->client_id_input));
        }

        if (filled($this->client_secret_input)) {
            $settings->setEncrypted('paypal_client_secret', trim((string) $this->client_secret_input));
        }

        if (filled($this->webhook_id_input)) {
            $settings->setEncrypted('paypal_webhook_id', trim((string) $this->webhook_id_input));
        }

        $this->client_id_input = null;
        $this->client_secret_input = null;
        $this->webhook_id_input = null;

        $payPal->refresh();
        $this->loadStoredState($payPal);
        $this->runVerification($payPal);

        if ($this->verified) {
            $this->success('PayPal credentials saved (encrypted) and verified.');
        } else {
            $this->error($this->errorMessage ?? 'PayPal connection verification failed.');
        }
    }

    public function testConnection(PayPalService $payPal): void
    {
        $this->authorize('update', Setting::class);

        $payPal->refresh();
        $this->loadStoredState($payPal);
        $this->runVerification($payPal);

        if ($this->verified) {
            $this->success('PayPal connection verified ('.strtoupper((string) $this->verified_mode).').');
        } else {
            $this->error($this->errorMessage ?? 'PayPal connection verification failed.');
        }
    }

    public function syncTransactions(PayPalService $payPal): void
    {
        $this->authorize('update', Setting::class);

        try {
            $summary = $payPal->syncTransactions(31);
            $this->success(sprintf(
                'Synced %d PayPal transactions (%d incoming payments).',
                $summary['synced'],
                $summary['incoming']
            ));
        } catch (Throwable $e) {
            $this->error('PayPal sync failed: '.$e->getMessage());
        }
    }

    public function clearStoredCredentials(PayPalService $payPal): void
    {
        $this->authorize('update', Setting::class);

        Setting::whereIn('name', [
            'paypal_mode',
            'paypal_client_id',
            'paypal_client_secret',
            'paypal_webhook_id',
        ])->delete();

        $this->client_id_input = null;
        $this->client_secret_input = null;
        $this->webhook_id_input = null;
        $this->verified = false;
        $this->verified_mode = null;
        $this->webhook_url = null;
        $this->webhook_events = [];
        $this->errorMessage = null;

        $payPal->refresh();
        $this->loadStoredState($payPal);

        $this->success('Stored PayPal credentials cleared.');
    }

    private function loadStoredState(PayPalService $payPal): void
    {
        $this->mode = $payPal->mode();

        $clientId = $payPal->clientId();
        $clientSecret = $payPal->clientSecret();
        $webhookId = $payPal->webhookId();

        $this->has_client_id = filled($clientId);
        $this->client_id_mask = $this->has_client_id ? $this->mask($clientId) : null;

        $this->has_client_secret = filled($clientSecret);
        $this->client_secret_mask = $this->has_client_secret ? $this->mask($clientSecret) : null;

        $this->has_webhook_id = filled($webhookId);
        $this->webhook_id_mask = $this->has_webhook_id ? $this->mask($webhookId) : null;

        $this->stored_in_db = Setting::whereIn('name', [
            'paypal_client_id',
            'paypal_client_secret',
            'paypal_webhook_id',
        ])->exists();
    }

    private function runVerification(PayPalService $payPal): void
    {
        $result = $payPal->verifyCredentials();
        $this->verified = $result['ok'];
        $this->verified_mode = $result['mode'];
        $this->webhook_url = $result['webhook_url'];
        $this->webhook_events = $result['webhook_events'];
        $this->errorMessage = $result['error'];
    }

    private function mask(?string $value): string
    {
        $value = (string) $value;

        if (mb_strlen($value) <= 4) {
            return str_repeat('•', max(4, mb_strlen($value)));
        }

        return str_repeat('•', 8).mb_substr($value, -4);
    }

    public function render()
    {
        $recentTransactions = PayPalTransaction::settledIncoming()
            ->with(['invoice', 'person'])
            ->latest('transacted_at')
            ->limit(20)
            ->get();

        return view('laravel-crm::livewire.settings.integrations.paypal.paypal-connect', [
            'recentTransactions' => $recentTransactions,
            'totalIncomingCents' => (int) PayPalTransaction::settledIncoming()->sum('gross_amount'),
        ])->layout('laravel-crm::layouts.app');
    }
}
