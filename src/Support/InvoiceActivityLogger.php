<?php

namespace VentureDrake\LaravelCrm\Support;

use Carbon\Carbon;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Invoice;

class InvoiceActivityLogger
{
    public static function logSent(
        Invoice $invoice,
        string $to,
        ?string $subject = null,
        ?string $cc = null,
        ?string $portalUrl = null,
        ?string $paymentUrl = null,
        ?int $userId = null,
        ?string $userMorphClass = null,
    ): void {
        $timezone = app('laravel-crm.settings')->get('timezone', config('laravel-crm.timezone', 'UTC'));
        $sentAt = ($invoice->sent_at ?? Carbon::now())->copy()->timezone($timezone)->format('Y-m-d H:i T');

        $lines = [
            "Invoice {$invoice->invoice_id} sent to {$to}",
            "Sent at: {$sentAt}",
        ];

        if ($cc) {
            $lines[] = "CC: {$cc}";
        }

        if ($subject) {
            $lines[] = "Subject: {$subject}";
        }

        if ($paymentUrl) {
            $lines[] = "Payment link: {$paymentUrl}";
        } elseif ($portalUrl) {
            $lines[] = "Portal link: {$portalUrl}";
        }

        self::record($invoice, implode("\n", $lines), $userId, $userMorphClass);
    }

    public static function logCheckoutStarted(
        Invoice $invoice,
        string $orderId,
        ?string $provider = 'paypal',
    ): void {
        $amount = number_format(($invoice->amount_due ?? 0) / 100, 2);
        $currency = strtoupper($invoice->currency ?: 'USD');

        $lines = [
            "Online checkout started for {$invoice->invoice_id} ({$currency} {$amount})",
            'Provider: '.ucfirst((string) $provider),
            "Order ID: {$orderId}",
        ];

        self::record($invoice, implode("\n", $lines));
    }

    public static function logPaid(
        Invoice $invoice,
        float $amountPaidMajor,
        string $provider = 'manual',
        ?string $referenceId = null,
        ?string $payerEmail = null,
        ?string $payerName = null,
        ?int $userId = null,
        ?string $userMorphClass = null,
    ): void {
        $timezone = app('laravel-crm.settings')->get('timezone', config('laravel-crm.timezone', 'UTC'));
        $paidAt = ($invoice->fully_paid_at ?? Carbon::now())->copy()->timezone($timezone)->format('Y-m-d H:i T');
        $currency = strtoupper($invoice->currency ?: 'USD');
        $formattedAmount = number_format($amountPaidMajor, 2);

        $lines = [
            "Payment received for {$invoice->invoice_id}: {$currency} {$formattedAmount}",
            'Method: '.ucfirst($provider),
            "Confirmed at: {$paidAt}",
        ];

        if ($payerName || $payerEmail) {
            $payer = trim(($payerName ?? '').($payerEmail ? " <{$payerEmail}>" : ''));
            $lines[] = "Payer: {$payer}";
        }

        if ($referenceId) {
            $lines[] = "Transaction ID: {$referenceId}";
        }

        self::record($invoice, implode("\n", $lines), $userId, $userMorphClass);
    }

    protected static function record(
        Invoice $invoice,
        string $content,
        ?int $userId = null,
        ?string $userMorphClass = null,
    ): void {
        $authUser = auth()->user();
        $causeableId = $userId ?? $authUser?->id ?? $invoice->user_owner_id ?? $invoice->user_created_id;
        $causeableType = $userMorphClass ?? $authUser?->getMorphClass();

        if (! $causeableType && $causeableId) {
            $userModel = config('auth.providers.users.model');
            if ($userModel && class_exists($userModel)) {
                $causeableType = (new $userModel)->getMorphClass();
            }
        }

        $note = $invoice->notes()->create([
            'external_id' => Uuid::uuid4()->toString(),
            'content' => $content,
            'noted_at' => Carbon::now(),
            'user_created_id' => $causeableId,
        ]);

        $invoice->activities()->create([
            'causeable_type' => $causeableType,
            'causeable_id' => $causeableId,
            'timelineable_type' => $invoice->getMorphClass(),
            'timelineable_id' => $invoice->id,
            'recordable_type' => $note->getMorphClass(),
            'recordable_id' => $note->id,
        ]);

        if ($invoice->person) {
            $invoice->person->activities()->create([
                'causeable_type' => $causeableType,
                'causeable_id' => $causeableId,
                'timelineable_type' => $invoice->person->getMorphClass(),
                'timelineable_id' => $invoice->person->id,
                'recordable_type' => $note->getMorphClass(),
                'recordable_id' => $note->id,
            ]);
        }
    }
}
