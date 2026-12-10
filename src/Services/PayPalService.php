<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Support\InvoiceActivityLogger;

class PayPalService
{
    public function isConfigured(): bool
    {
        return filled($this->clientId()) && filled($this->clientSecret());
    }

    public function mode(): string
    {
        $stored = $this->setting('paypal_mode');
        $mode = filled($stored) ? (string) $stored : (string) config('laravel-crm.paypal.mode', 'live');

        return strtolower($mode) === 'sandbox' ? 'sandbox' : 'live';
    }

    public function baseUrl(): string
    {
        return $this->mode() === 'sandbox'
            ? 'https://api-m.sandbox.paypal.com'
            : 'https://api-m.paypal.com';
    }

    public function clientId(): string
    {
        $stored = $this->setting('paypal_client_id');

        return filled($stored) ? (string) $stored : (string) config('laravel-crm.paypal.client_id', '');
    }

    public function clientSecret(): string
    {
        $stored = $this->setting('paypal_client_secret');

        return filled($stored) ? (string) $stored : (string) config('laravel-crm.paypal.client_secret', '');
    }

    public function webhookId(): string
    {
        $stored = $this->setting('paypal_webhook_id');

        return filled($stored) ? (string) $stored : (string) config('laravel-crm.paypal.webhook_id', '');
    }

    public function refresh(): void
    {
        $oldMode = $this->mode();
        $oldClientId = $this->clientId();

        if ($oldClientId !== '') {
            Cache::forget($this->tokenCacheKey($oldMode, $oldClientId));
        }

        if (app()->bound('laravel-crm.settings')) {
            app('laravel-crm.settings')->forgetCache();
        }

        $newClientId = $this->clientId();
        if ($newClientId !== '') {
            Cache::forget($this->tokenCacheKey($this->mode(), $newClientId));
        }
    }

    /**
     * Force a fresh OAuth token exchange (and optional webhook check) to verify credentials.
     *
     * @return array{ok: bool, mode: string, webhook_url: ?string, webhook_events: array<int, string>, error: ?string}
     */
    public function verifyCredentials(): array
    {
        $mode = $this->mode();

        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'mode' => $mode,
                'webhook_url' => null,
                'webhook_events' => [],
                'error' => 'PayPal Client ID and Client Secret are not configured.',
            ];
        }

        Cache::forget($this->tokenCacheKey($mode, $this->clientId()));

        try {
            $token = $this->accessToken();
            $webhookUrl = null;
            $webhookEvents = [];

            if (filled($this->webhookId())) {
                $webhookRes = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(15)
                    ->get($this->baseUrl().'/v1/notifications/webhooks/'.urlencode($this->webhookId()));

                if ($webhookRes->successful()) {
                    $webhookUrl = $webhookRes->json('url');
                    $webhookEvents = array_values(array_filter(array_map(
                        fn ($item) => is_array($item) ? ($item['name'] ?? null) : null,
                        (array) $webhookRes->json('event_types', [])
                    )));
                }
            }

            return [
                'ok' => true,
                'mode' => $mode,
                'webhook_url' => $webhookUrl,
                'webhook_events' => $webhookEvents,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'mode' => $mode,
                'webhook_url' => null,
                'webhook_events' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    public function accessToken(): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('PayPal credentials are not configured.');
        }

        $cacheKey = $this->tokenCacheKey($this->mode(), $this->clientId());

        return Cache::remember($cacheKey, 240, function () {
            $response = Http::withBasicAuth($this->clientId(), $this->clientSecret())
                ->asForm()
                ->acceptJson()
                ->timeout(15)
                ->post($this->baseUrl().'/v1/oauth2/token', [
                    'grant_type' => 'client_credentials',
                ]);

            if (! $response->successful() || ! $response->json('access_token')) {
                throw new RuntimeException('PayPal OAuth failed: '.$response->status());
            }

            return (string) $response->json('access_token');
        });
    }

    protected function tokenCacheKey(string $mode, string $clientId): string
    {
        return 'laravel_crm_paypal_token_'.$mode.'_'.md5($clientId);
    }

    protected function setting(string $name): mixed
    {
        if (! app()->bound('laravel-crm.settings')) {
            return null;
        }

        try {
            return app('laravel-crm.settings')->get($name);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Create a dynamic PayPal Orders v2 checkout order for an invoice.
     *
     * @return array{id: string, approve_url: string, raw: array}
     */
    public function createOrder(Invoice $invoice, string $returnUrl, string $cancelUrl): array
    {
        $amountCents = (int) ($invoice->amount_due ?? $invoice->total ?? 0);
        if ($amountCents <= 0) {
            throw new RuntimeException('Invoice has no remaining balance due.');
        }

        $currency = strtoupper((string) ($invoice->currency ?: 'USD'));
        $value = number_format($amountCents / 100, 2, '.', '');
        $description = trim('Invoice '.$invoice->invoice_id.($invoice->reference ? ' - '.$invoice->reference : ''));

        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => [
                [
                    'reference_id' => $invoice->invoice_id,
                    'custom_id' => (string) $invoice->external_id,
                    'invoice_id' => $invoice->invoice_id,
                    'description' => mb_substr($description, 0, 127),
                    'amount' => [
                        'currency_code' => $currency,
                        'value' => $value,
                    ],
                ],
            ],
            'application_context' => [
                'brand_name' => mb_substr((string) app('laravel-crm.settings')->get('organization_name', config('app.name', 'CRM')), 0, 127),
                'landing_page' => 'NO_PREFERENCE',
                'user_action' => 'PAY_NOW',
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
            ],
        ];

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->timeout(20)
            ->post($this->baseUrl().'/v2/checkout/orders', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('PayPal order creation failed: '.$response->status().' '.$response->body());
        }

        $data = $response->json();
        $approveUrl = null;
        foreach (($data['links'] ?? []) as $link) {
            if (($link['rel'] ?? null) === 'approve' && ! empty($link['href'])) {
                $approveUrl = (string) $link['href'];
                break;
            }
        }

        if (empty($data['id']) || ! $approveUrl) {
            throw new RuntimeException('PayPal order response missing order ID or approve link.');
        }

        return [
            'id' => (string) $data['id'],
            'approve_url' => $approveUrl,
            'raw' => $data,
        ];
    }

    public function captureOrder(string $orderId): array
    {
        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->withHeaders(['Content-Type' => 'application/json'])
            ->timeout(20)
            ->send('POST', $this->baseUrl().'/v2/checkout/orders/'.urlencode($orderId).'/capture', [
                'body' => '{}',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('PayPal capture failed: '.$response->status().' '.$response->body());
        }

        return (array) $response->json();
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        if (! $this->isConfigured() || blank($this->webhookId())) {
            return false;
        }

        $transmissionId = $request->header('PAYPAL-TRANSMISSION-ID');
        $transmissionTime = $request->header('PAYPAL-TRANSMISSION-TIME');
        $certUrl = $request->header('PAYPAL-CERT-URL');
        $authAlgo = $request->header('PAYPAL-AUTH-ALGO');
        $transmissionSig = $request->header('PAYPAL-TRANSMISSION-SIG');

        if (! $transmissionId || ! $transmissionTime || ! $certUrl || ! $authAlgo || ! $transmissionSig) {
            return false;
        }

        $event = $request->json()->all();
        if (empty($event)) {
            return false;
        }

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->timeout(15)
            ->post($this->baseUrl().'/v1/notifications/verify-webhook-signature', [
                'auth_algo' => $authAlgo,
                'cert_url' => $certUrl,
                'transmission_id' => $transmissionId,
                'transmission_sig' => $transmissionSig,
                'transmission_time' => $transmissionTime,
                'webhook_id' => $this->webhookId(),
                'webhook_event' => $event,
            ]);

        if (! $response->successful()) {
            return false;
        }

        return strtoupper((string) $response->json('verification_status')) === 'SUCCESS';
    }

    /**
     * Idempotently record a confirmed PayPal payment on an invoice.
     *
     * @param  array{
     *     amount_major?: float,
     *     currency?: string|null,
     *     order_id?: string|null,
     *     capture_id?: string|null,
     *     payer_email?: string|null,
     *     payer_name?: string|null,
     *     event_id?: string|null,
     *     source?: string|null
     * }  $details
     */
    public function recordPayment(Invoice $invoice, array $details): Invoice
    {
        return DB::transaction(function () use ($invoice, $details) {
            /** @var Invoice $locked */
            $locked = Invoice::withoutGlobalScopes()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            $captureId = $details['capture_id'] ?? null;
            if ($locked->fully_paid_at !== null || ($captureId && $locked->paypal_capture_id === $captureId)) {
                return $locked;
            }

            $currentPaidMajor = ((int) ($locked->amount_paid ?? 0)) / 100;
            $currentDueMajor = ((int) ($locked->amount_due ?? $locked->total ?? 0)) / 100;
            $paidMajor = isset($details['amount_major']) && $details['amount_major'] > 0
                ? (float) $details['amount_major']
                : $currentDueMajor;

            $newPaidMajor = round($currentPaidMajor + $paidMajor, 2);
            $newDueMajor = max(0.0, round($currentDueMajor - $paidMajor, 2));

            $metadata = array_merge($locked->payment_metadata ?? [], array_filter([
                'provider' => 'paypal',
                'order_id' => $details['order_id'] ?? $locked->paypal_order_id,
                'capture_id' => $captureId,
                'payer_email' => $details['payer_email'] ?? null,
                'payer_name' => $details['payer_name'] ?? null,
                'event_id' => $details['event_id'] ?? null,
                'source' => $details['source'] ?? 'paypal',
                'confirmed_at' => Carbon::now()->toIso8601String(),
            ], fn ($v) => $v !== null && $v !== ''));

            $locked->update([
                'amount_paid' => $newPaidMajor,
                'amount_due' => $newDueMajor,
                'fully_paid_at' => $newDueMajor <= 0 ? Carbon::now() : null,
                'payment_provider' => 'paypal',
                'paypal_order_id' => $details['order_id'] ?? $locked->paypal_order_id,
                'paypal_capture_id' => $captureId ?? $locked->paypal_capture_id,
                'payment_metadata' => $metadata,
            ]);

            InvoiceActivityLogger::logPaid(
                invoice: $locked,
                amountPaidMajor: $paidMajor,
                provider: 'paypal',
                referenceId: $captureId ?? ($details['order_id'] ?? null),
                payerEmail: $details['payer_email'] ?? null,
                payerName: $details['payer_name'] ?? null,
            );

            return $locked->fresh();
        });
    }
}
