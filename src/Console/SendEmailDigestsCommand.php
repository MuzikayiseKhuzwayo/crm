<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Services\AlertDigestService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDigestService;

class SendEmailDigestsCommand extends Command
{
    protected $signature = 'laravelcrm:send-email-digests
                            {--type=all : Which digest to send: all, alerts, or opportunities}
                            {--team= : Optional team ID filter for opportunity digests}
                            {--user= : Optional user ID filter}
                            {--force : Bypass local timezone window and once-per-day guard}';

    protected $description = 'Dispatch timezone-aware daily alert digests and morning opportunity aggregate emails.';

    public function handle(
        AlertDigestService $alertDigestService,
        OpportunityDigestService $opportunityDigestService
    ): int {
        $type = strtolower(trim((string) $this->option('type')));
        $teamOption = $this->option('team');
        $userOption = $this->option('user');
        $force = (bool) $this->option('force');

        $onlyTeamId = is_numeric($teamOption) ? (int) $teamOption : null;
        $onlyUserId = is_numeric($userOption) ? (int) $userOption : null;

        if ($type === 'all' || $type === 'alerts') {
            $alertStats = $alertDigestService->dispatchDueDigests(
                now: null,
                onlyUserId: $onlyUserId,
                force: $force
            );

            $this->info(sprintf(
                'Alert digests: sent=%d skipped=%d alerts_digested=%d',
                $alertStats['sent'],
                $alertStats['skipped'],
                $alertStats['alerts_digested']
            ));
        }

        if ($type === 'all' || $type === 'opportunities') {
            $oppStats = $opportunityDigestService->dispatchDueDigests(
                now: null,
                onlyTeamId: $onlyTeamId,
                onlyUserId: $onlyUserId,
                force: $force
            );

            $this->info(sprintf(
                'Opportunity digests: sent=%d skipped=%d opportunities_featured=%d',
                $oppStats['sent'],
                $oppStats['skipped'],
                $oppStats['opportunities_featured']
            ));
        }

        return self::SUCCESS;
    }
}
