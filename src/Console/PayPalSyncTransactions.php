<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Throwable;
use VentureDrake\LaravelCrm\Services\PayPalService;

class PayPalSyncTransactions extends Command
{
    protected $signature = 'laravelcrm:paypal-sync-transactions {--days=31 : Number of days of PayPal history to sync (1-365)}';

    protected $description = 'Sync settled PayPal transactions into crm_paypal_transactions for CRM revenue metrics';

    public function handle(PayPalService $payPalService): int
    {
        if (! $payPalService->isConfigured()) {
            $this->info('PayPal is not configured; skipping transaction sync.');

            return self::SUCCESS;
        }

        $days = (int) $this->option('days');

        try {
            $summary = $payPalService->syncTransactions($days);
            $unlinkedDollars = number_format($summary['unlinked_revenue_cents'] / 100, 2);

            $this->info(sprintf(
                'PayPal sync complete (%d days): %d transactions synced (%d incoming, %d linked to invoices, $%s direct PayPal revenue).',
                $days,
                $summary['synced'],
                $summary['incoming'],
                $summary['linked'],
                $unlinkedDollars
            ));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('PayPal transaction sync failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
