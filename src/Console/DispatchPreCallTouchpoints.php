<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Services\PreCallDispatchService;

class DispatchPreCallTouchpoints extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'crm:dispatch-precall-touchpoints
                            {--limit=50 : Maximum number of due touchpoints to claim and send per run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Claim and dispatch due pre-call show-up touchpoints via SMTP with RFC-5322 threading';

    public function handle(PreCallDispatchService $dispatchService): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $stats = $dispatchService->dispatchDue(now(), $limit);

        $this->info(sprintf(
            'Pre-call dispatch complete: claimed=%d sent=%d failed=%d skipped=%d',
            $stats['claimed'],
            $stats['sent'],
            $stats['failed'],
            $stats['skipped']
        ));

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
