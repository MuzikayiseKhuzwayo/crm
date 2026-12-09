<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Services\EmailHistoryBackfillService;

class BackfillEmailHistory extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'crm:backfill-email-history
                            {--account= : Filter by EmailAccount ID, from_email, or name}
                            {--since=90d : Lookback window (e.g. 90d, 2d, 24h, or YYYY-MM-DD)}
                            {--folders=INBOX,Sent : Comma-separated IMAP folders to scan}
                            {--limit=200 : Maximum messages to fetch per folder}
                            {--dry-run : Parse and match without writing OutreachActivity rows}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recursively backfill historical Sent & Received IMAP emails into Lead/Person OutreachActivity timelines';

    public function handle(EmailHistoryBackfillService $service): int
    {
        $stats = $service->backfill([
            'account' => $this->option('account'),
            'since' => (string) ($this->option('since') ?: '90d'),
            'folders' => (string) ($this->option('folders') ?: 'INBOX,Sent'),
            'limit' => max(1, (int) $this->option('limit')),
            'dry_run' => (bool) $this->option('dry-run'),
        ]);

        $prefix = $this->option('dry-run') ? '[DRY RUN] ' : '';

        $this->info(sprintf(
            '%sEmail history backfill complete: accounts=%d fetched=%d created=%d upgraded=%d deduplicated=%d unmatched=%d skipped=%d errors=%d',
            $prefix,
            $stats['accounts_processed'],
            $stats['fetched'],
            $stats['created'],
            $stats['upgraded'],
            $stats['deduplicated'],
            $stats['unmatched'],
            $stats['skipped'],
            count($stats['errors'])
        ));

        foreach ($stats['errors'] as $error) {
            $this->warn($error);
        }

        return count($stats['errors']) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
