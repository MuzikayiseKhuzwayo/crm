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
                            {--rematch : Re-match existing CRM meetings against canonical Leads/People and aggregate credentials}
                            {--create-missing-leads : When used with --rematch, create clean Lead/Person records for unmatched external business meetings}
                            {--team= : Restrict --rematch to a specific team_id}
                            {--dry-run : Parse and match events without persisting Meeting rows}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync upcoming meetings from Private Email CalDAV accounts and configured ICS feeds into CRM meetings';

    public function handle(CalendarSyncService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? '[DRY RUN] ' : '';

        if ((bool) $this->option('rematch')) {
            $teamId = $this->option('team') !== null ? (int) $this->option('team') : null;
            $rematch = $service->rematchMeetings(
                teamId: $teamId,
                createMissing: (bool) $this->option('create-missing-leads'),
                dryRun: $dryRun
            );

            $this->info(sprintf(
                '%sMeeting rematch complete: scanned=%d matched=%d relinked=%d credentials_aggregated=%d leads_created=%d unmatched=%d',
                $prefix,
                $rematch['scanned'],
                $rematch['matched'],
                $rematch['updated'],
                $rematch['credentials_aggregated'],
                $rematch['leads_created'],
                $rematch['still_unmatched']
            ));

            return self::SUCCESS;
        }

        $options = [
            'account' => $this->option('account'),
            'ics' => $this->option('ics'),
            'days_back' => (int) ($this->option('days-back') ?? 1),
            'days_ahead' => (int) ($this->option('days-ahead') ?? 60),
            'dry_run' => $dryRun,
        ];

        if ($this->option('include-recurring')) {
            $options['include_recurring'] = true;
        }

        $stats = $service->sync($options);

        $this->info(sprintf(
            '%sCalendar sync complete: accounts=%d ics_feeds=%d fetched=%d created=%d updated=%d linked=%d credentials_aggregated=%d cancelled=%d skipped=%d errors=%d',
            $prefix,
            $stats['accounts_processed'],
            $stats['ics_feeds_processed'],
            $stats['fetched'],
            $stats['created'],
            $stats['updated'],
            $stats['linked'],
            $stats['credentials_aggregated'] ?? 0,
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
