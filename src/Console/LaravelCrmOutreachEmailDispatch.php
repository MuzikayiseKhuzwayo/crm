<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Services\OutreachEmailSequenceDispatcher;

class LaravelCrmOutreachEmailDispatch extends Command
{
    protected $signature = 'laravelcrm:outreach-email-dispatch
                            {--campaign= : Optional outreach campaign ID to dispatch}';

    protected $description = 'Dispatch due server-side email steps for active multi-step outreach campaigns.';

    public function handle(OutreachEmailSequenceDispatcher $dispatcher): int
    {
        $campaignOption = $this->option('campaign');
        $campaignId = is_numeric($campaignOption) ? (int) $campaignOption : null;

        $summary = $dispatcher->dispatchDue(null, $campaignId);

        $this->info(sprintf(
            'Outreach email dispatch complete: campaigns=%d sent=%d skipped=%d deferred=%d failed=%d',
            $summary['campaigns_checked'],
            $summary['sent'],
            $summary['skipped'],
            $summary['deferred'],
            $summary['failed'],
        ));

        return self::SUCCESS;
    }
}
