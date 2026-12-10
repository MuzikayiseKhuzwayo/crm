<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Services\EmailCrossWarmupService;

class EmailCrossWarmupCommand extends Command
{
    protected $signature = 'laravelcrm:email-cross-warmup
                            {--team= : Optional team ID to scope warmup}';

    protected $description = 'Run one cross-inbox email warmup cycle across opted-in active email accounts.';

    public function handle(EmailCrossWarmupService $service): int
    {
        $teamOption = $this->option('team');
        $teamId = is_numeric($teamOption) ? (int) $teamOption : null;

        $summary = $service->runCycle($teamId);

        $this->info(sprintf(
            'Cross-inbox warmup complete: pairs=%d sent=%d replies=%d skipped=%d failed=%d',
            $summary['pairs_attempted'],
            $summary['sent'],
            $summary['replies_sent'],
            $summary['skipped'],
            $summary['failed'],
        ));

        return self::SUCCESS;
    }
}
