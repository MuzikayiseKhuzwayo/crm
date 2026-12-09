<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Services\CalendarSyncService;

class SyncCalendars extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'crm:sync-calendars
                            {--account= : Filter by EmailAccount ID, from_email, name, or ICS label}
                            {--ics=* : Additional ICS feed URL(s) (optionally label|https://...)}
                            {--days-back=1 : Days before today to include}
                            {--days-ahead=60 : Days ahead to sync}
                            {--include-recurring : Include solo recurring personal blocks without attendees or video links}
                            {--dry-run : Parse and match events without persisting Meeting rows}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync upcoming meetings from Private Email CalDAV accounts and configured ICS feeds into CRM meetings';

    public function handle(CalendarSyncService $service): int
    {
        $options = [
            'account' => $this->option('account'),
            'ics' => $this->option('ics'),
            'days_back' => (int) ($this->option('days-back') ?? 1),
            'days_ahead' => (int) ($this->option('days-ahead') ?? 60),
            'dry_run' => (bool) $this->option('dry-run'),
        ];

        if ($this->option('include-recurring')) {
            $options['include_recurring'] = true;
        }

        $stats = $service->sync($options);
        $prefix = $this->option('dry-run') ? '[DRY RUN] ' : '';

        $this->info(sprintf(
            '%sCalendar sync complete: accounts=%d ics_feeds=%d fetched=%d created=%d updated=%d linked=%d cancelled=%d skipped=%d errors=%d',
            $prefix,
            $stats['accounts_processed'],
            $stats['ics_feeds_processed'],
            $stats['fetched'],
            $stats['created'],
            $stats['updated'],
            $stats['linked'],
            $stats['cancelled'],
            $stats['skipped'],
            count($stats['errors'])
        ));

        foreach ($stats['errors'] as $error) {
            $this->warn($error);
        }

        return count($stats['errors']) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
