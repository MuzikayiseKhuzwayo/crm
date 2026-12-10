<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Services\ChannelIdentityService;
use VentureDrake\LaravelCrm\Services\SocialWarmupService;

class ChannelWarmupTickCommand extends Command
{
    protected $signature = 'laravelcrm:channel-warmup-tick
                            {--team= : Optional team ID to scope tick}';

    protected $description = 'Advance eligible social warmup stages and recompute Channel Identity reputation scores.';

    public function handle(SocialWarmupService $warmupService, ChannelIdentityService $identityService): int
    {
        $teamOption = $this->option('team');
        $teamId = is_numeric($teamOption) ? (int) $teamOption : null;

        $summary = $warmupService->tickAll($teamId);
        $identities = $identityService->syncAndScoreAll($teamId);

        $this->info(sprintf(
            'Channel warmup tick complete: social_checked=%d advanced=%d held=%d identities_scored=%d',
            $summary['checked'],
            $summary['advanced'],
            $summary['held'],
            $identities->count(),
        ));

        return self::SUCCESS;
    }
}
