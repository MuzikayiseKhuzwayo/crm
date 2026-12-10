<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Portal;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Services\PayPalService;

class PayPalWebhookController extends Controller
{
    public function __construct(
        protected PayPalService $payPalService
    ) {}

    public function handle(Request $request): JsonResponse
    {
        if (! $this->payPalService->verifyWebhookSignature($request)) {
            Log::warning('PayPal webhook signature verification failed.', [
                'event_id' => $request->input('id'),
                'event_type' => $request->input('event_type'),
            ]);

            return response()->json(['status' => 'invalid_signature'], 401);
        }

        $eventType = (string) $request->input('event_type', '');
        $eventId = (string) $request->input('id', '');
        $resource = (array) $request->input('resource', []);

        if ($eventType === 'PAYMENT.CAPTURE.COMPLETED') {
            $invoice = $this->resolveInvoiceFromCapture($resource);

            if (! $invoice) {
                $captureId = $resource['id'] ?? null;
                $amountMajor = isset($resource['amount']['value']) ? (float) $resource['amount']['value'] : 0.0;
                $currency = strtoupper((string) ($resource['amount']['currency_code'] ?? 'USD'));
                $orderId = $resource['supplementary_data']['related_ids']['order_id'] ?? null;
                $payerEmail = $resource['payer']['email_address'] ?? null;
                $payerName = trim((string) (($resource['payer']['name']['given_name'] ?? '').' '.($resource['payer']['name']['surname'] ?? ''))) ?: null;

                if (is_string($captureId) && $captureId !== '' && $amountMajor > 0) {
                    $cents = (int) round($amountMajor * 100);
                    $this->payPalService->upsertTransaction([
                        'transaction_id' => $captureId,
                        'order_id' => $orderId,
                        'status' => 'S',
                        'direction' => 'incoming',
                        'gross_amount' => $cents,
                        'fee_amount' => 0,
                        'net_amount' => $cents,
                        'currency' => $currency,
                        'payer_email' => $payerEmail,
                        'payer_name' => $payerName,
                        'source' => 'webhook',
                        'raw_payload' => $resource,
                    ]);
                }

                Log::info('PayPal webhook PAYMENT.CAPTURE.COMPLETED recorded as direct PayPal revenue (no matching CRM invoice).', [
                    'event_id' => $eventId,
                    'capture_id' => $captureId,
                    'custom_id' => $resource['custom_id'] ?? null,
                    'invoice_id' => $resource['invoice_id'] ?? null,
                ]);

                return response()->json(['status' => 'recorded_direct_revenue']);
            }

            $amountMajor = isset($resource['amount']['value']) ? (float) $resource['amount']['value'] : null;
            $orderId = $resource['supplementary_data']['related_ids']['order_id'] ?? null;

            $this->payPalService->recordPayment($invoice, [
                'amount_major' => $amountMajor,
                'currency' => $resource['amount']['currency_code'] ?? null,
                'order_id' => $orderId,
                'capture_id' => $resource['id'] ?? null,
                'payer_email' => $resource['payer']['email_address'] ?? null,
                'payer_name' => trim((string) (($resource['payer']['name']['given_name'] ?? '').' '.($resource['payer']['name']['surname'] ?? ''))) ?: null,
                'event_id' => $eventId,
                'source' => 'webhook',
            ]);

            return response()->json([
                'status' => 'processed',
                'invoice_id' => $invoice->invoice_id,
            ]);
        }

        return response()->json(['status' => 'ignored', 'event_type' => $eventType]);
    }

    protected function resolveInvoiceFromCapture(array $resource): ?Invoice
    {
        $customId = $resource['custom_id'] ?? null;
        if (is_string($customId) && $customId !== '') {
            $invoice = Invoice::withoutGlobalScopes()->where('external_id', $customId)->first();
            if ($invoice) {
                return $invoice;
            }
        }

        $invoiceNumber = $resource['invoice_id'] ?? null;
        if (is_string($invoiceNumber) && $invoiceNumber !== '') {
            $invoice = Invoice::withoutGlobalScopes()->where('invoice_id', $invoiceNumber)->first();
            if ($invoice) {
                return $invoice;
            }
        }

        $orderId = $resource['supplementary_data']['related_ids']['order_id'] ?? null;
        if (is_string($orderId) && $orderId !== '') {
            $invoice = Invoice::withoutGlobalScopes()->where('paypal_order_id', $orderId)->first();
            if ($invoice) {
                return $invoice;
            }
        }

        // Static PayPal NCP links do not carry custom_id — fall back to a unique
        // unpaid invoice that has an explicit payment_url matching exact amount & currency.
        $amountValue = $resource['amount']['value'] ?? null;
        $currency = $resource['amount']['currency_code'] ?? null;
        if ($amountValue !== null && $currency) {
            $cents = (int) round(((float) $amountValue) * 100);
            $candidates = Invoice::withoutGlobalScopes()
                ->whereNull('fully_paid_at')
                ->whereNotNull('payment_url')
                ->where('amount_due', $cents)
                ->whereRaw('UPPER(currency) = ?', [strtoupper((string) $currency)])
                ->get();

            if ($candidates->count() === 1) {
                return $candidates->first();
            }
        }

        return null;
    }
}
