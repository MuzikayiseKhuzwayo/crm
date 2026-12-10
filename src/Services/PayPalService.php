<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\PayPalTransaction;
use VentureDrake\LaravelCrm\Models\Person;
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

            $txId = $captureId ?: ($details['order_id'] ?? null);
            if ($txId) {
                $this->upsertTransaction([
                    'transaction_id' => (string) $txId,
                    'order_id' => $details['order_id'] ?? $locked->paypal_order_id,
                    'status' => 'S',
                    'direction' => 'incoming',
                    'gross_amount' => (int) round($paidMajor * 100),
                    'fee_amount' => 0,
                    'net_amount' => (int) round($paidMajor * 100),
                    'currency' => strtoupper((string) ($details['currency'] ?? $locked->currency ?? 'USD')),
                    'payer_email' => $details['payer_email'] ?? null,
                    'payer_name' => $details['payer_name'] ?? null,
                    'subject' => 'Invoice '.$locked->invoice_id,
                    'invoice_id' => $locked->id,
                    'person_id' => $locked->person_id,
                    'source' => $details['source'] ?? 'paypal',
                    'transacted_at' => Carbon::now(),
                ]);
            }

            return $locked->fresh();
        });
    }

    /**
     * Pull transactions from PayPal Transaction Search API and upsert into crm_paypal_transactions.
     * Automatically chunks ranges > 31 days to satisfy PayPal's 31-day window limit.
     *
     * @return array{synced: int, incoming: int, linked: int, unlinked_revenue_cents: int}
     */
    public function syncTransactions(int $days = 31): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('PayPal credentials are not configured.');
        }

        $days = max(1, min(365, $days));
        $token = $this->accessToken();
        $windowEnd = Carbon::now('UTC');
        $earliest = $windowEnd->copy()->subDays($days);

        $synced = 0;
        $incoming = 0;
        $linked = 0;
        $unlinkedRevenueCents = 0;

        $nonRevenueCodes = ['T0007', 'T0300', 'T0301', 'T0400', 'T0401', 'T1107', 'T1108', 'T1501', 'T1503'];

        while ($windowEnd->greaterThan($earliest)) {
            $windowStart = $windowEnd->copy()->subDays(30);
            if ($windowStart->lessThan($earliest)) {
                $windowStart = $earliest->copy();
            }

            $page = 1;
            do {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(20)
                    ->get($this->baseUrl().'/v1/reporting/transactions', [
                        'start_date' => $windowStart->format('Y-m-d\TH:i:s\Z'),
                        'end_date' => $windowEnd->format('Y-m-d\TH:i:s\Z'),
                        'fields' => 'transaction_info,payer_info',
                        'page_size' => 100,
                        'page' => $page,
                    ]);

                if (! $response->successful()) {
                    throw new RuntimeException('PayPal Transaction Search failed: '.$response->status().' '.$response->body());
                }

                $items = (array) $response->json('transaction_details', []);
                $totalPages = (int) $response->json('total_pages', 1);

                foreach ($items as $item) {
                    $info = (array) ($item['transaction_info'] ?? []);
                    $payer = (array) ($item['payer_info'] ?? []);
                    $txId = $info['transaction_id'] ?? null;

                    if (! is_string($txId) || $txId === '') {
                        continue;
                    }

                    $eventCode = (string) ($info['transaction_event_code'] ?? '');
                    $status = (string) ($info['transaction_status'] ?? 'S');
                    $grossFloat = (float) ($info['transaction_amount']['value'] ?? 0);
                    $feeFloat = (float) ($info['fee_amount']['value'] ?? 0);
                    $grossCents = (int) round($grossFloat * 100);
                    $feeCents = (int) round(abs($feeFloat) * 100);
                    $currency = strtoupper((string) ($info['transaction_amount']['currency_code'] ?? 'USD'));
                    $direction = ($grossCents > 0 && ! in_array($eventCode, $nonRevenueCodes, true))
                        ? 'incoming'
                        : 'outgoing';

                    $payerEmail = $payer['email_address'] ?? null;
                    $payerName = $payer['payer_name']['alternate_full_name']
                        ?? trim((string) (($payer['payer_name']['given_name'] ?? '').' '.($payer['payer_name']['surname'] ?? '')))
                        ?: null;

                    $invoice = $this->findMatchingInvoiceForTransaction($txId, $info['paypal_reference_id'] ?? null, $info['custom_field'] ?? null, $info['invoice_id'] ?? null);
                    $personId = $invoice?->person_id ?? $this->findPersonIdByPayer($payerEmail, $payerName);

                    $transactedAt = ! empty($info['transaction_initiation_date'])
                        ? Carbon::parse($info['transaction_initiation_date'])
                        : Carbon::now();

                    $tx = $this->upsertTransaction([
                        'transaction_id' => $txId,
                        'order_id' => $info['paypal_reference_id'] ?? null,
                        'event_code' => $eventCode ?: null,
                        'status' => $status,
                        'direction' => $direction,
                        'gross_amount' => abs($grossCents),
                        'fee_amount' => $feeCents,
                        'net_amount' => max(0, abs($grossCents) - $feeCents),
                        'currency' => $currency,
                        'payer_email' => $payerEmail,
                        'payer_name' => $payerName,
                        'subject' => $info['transaction_subject'] ?? null,
                        'invoice_id' => $invoice?->id,
                        'person_id' => $personId,
                        'source' => 'sync',
                        'transacted_at' => $transactedAt,
                        'raw_payload' => $item,
                    ]);

                    $synced++;
                    if ($tx->direction === 'incoming' && $tx->status === 'S' && $tx->gross_amount > 0) {
                        $incoming++;
                        if ($tx->invoice_id) {
                            $linked++;
                        } else {
                            $unlinkedRevenueCents += $tx->gross_amount;
                        }
                    }
                }

                $page++;
            } while ($page <= $totalPages);

            $windowEnd = $windowStart->copy()->subSecond();
        }

        return [
            'synced' => $synced,
            'incoming' => $incoming,
            'linked' => $linked,
            'unlinked_revenue_cents' => $unlinkedRevenueCents,
        ];
    }

    public function upsertTransaction(array $data): PayPalTransaction
    {
        $existing = PayPalTransaction::withoutGlobalScopes()
            ->where('transaction_id', $data['transaction_id'])
            ->first();

        $attributes = [
            'order_id' => $data['order_id'] ?? $existing?->order_id,
            'event_code' => $data['event_code'] ?? $existing?->event_code,
            'status' => $data['status'] ?? $existing?->status ?? 'S',
            'direction' => $data['direction'] ?? $existing?->direction ?? 'incoming',
            'gross_amount' => $data['gross_amount'] ?? $existing?->gross_amount ?? 0,
            'fee_amount' => $data['fee_amount'] ?? $existing?->fee_amount ?? 0,
            'net_amount' => $data['net_amount'] ?? $existing?->net_amount ?? 0,
            'currency' => $data['currency'] ?? $existing?->currency ?? 'USD',
            'payer_email' => $data['payer_email'] ?? $existing?->payer_email,
            'payer_name' => $data['payer_name'] ?? $existing?->payer_name,
            'subject' => $data['subject'] ?? $existing?->subject,
            'invoice_id' => $data['invoice_id'] ?? $existing?->invoice_id,
            'person_id' => $data['person_id'] ?? $existing?->person_id,
            'source' => $existing ? $existing->source : ($data['source'] ?? 'sync'),
            'transacted_at' => $data['transacted_at'] ?? $existing?->transacted_at ?? Carbon::now(),
            'raw_payload' => $data['raw_payload'] ?? $existing?->raw_payload,
        ];

        if ($existing) {
            $existing->update($attributes);

            return $existing->fresh();
        }

        return PayPalTransaction::create(array_merge([
            'external_id' => Uuid::uuid4()->toString(),
            'transaction_id' => $data['transaction_id'],
        ], $attributes));
    }

    protected function findMatchingInvoiceForTransaction(?string $txId, ?string $orderId, ?string $customId, ?string $invoiceNumber): ?Invoice
    {
        if (filled($txId)) {
            $inv = Invoice::withoutGlobalScopes()->where('paypal_capture_id', $txId)->first();
            if ($inv) {
                return $inv;
            }
        }

        if (filled($orderId)) {
            $inv = Invoice::withoutGlobalScopes()->where('paypal_order_id', $orderId)->first();
            if ($inv) {
                return $inv;
            }
        }

        if (filled($customId)) {
            $inv = Invoice::withoutGlobalScopes()->where('external_id', $customId)->first();
            if ($inv) {
                return $inv;
            }
        }

        if (filled($invoiceNumber)) {
            return Invoice::withoutGlobalScopes()->where('invoice_id', $invoiceNumber)->first();
        }

        return null;
    }

    protected function findPersonIdByPayer(?string $email, ?string $name): ?int
    {
        if (filled($email)) {
            $match = Email::withoutGlobalScopes()
                ->where('emailable_type', Person::class)
                ->whereRaw('LOWER(address) = ?', [strtolower(trim((string) $email))])
                ->first();

            if ($match) {
                return (int) $match->emailable_id;
            }
        }

        if (filled($name)) {
            $parts = preg_split('/\s+/', trim((string) $name));
            if (is_array($parts) && count($parts) >= 2) {
                $first = strtolower($parts[0]);
                $last = strtolower($parts[count($parts) - 1]);
                $person = Person::withoutGlobalScopes()
                    ->whereRaw('LOWER(first_name) = ?', [$first])
                    ->whereRaw('LOWER(last_name) = ?', [$last])
                    ->first();

                if ($person) {
                    return (int) $person->id;
                }
            }
        }

        return null;
    }
}
