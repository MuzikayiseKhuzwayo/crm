<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Onboarding\IcpProfileService;

class ProcessIcpProfileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 60;

    /**
     * @param  array<int, string>  $storedPaths
     */
    public function __construct(
        public int $workspaceProfileId,
        public string $typedText = '',
        public array $storedPaths = [],
    ) {}

    public function handle(IcpProfileService $icpService): void
    {
        $profile = WorkspaceProfile::withoutGlobalScopes()->find($this->workspaceProfileId);

        if (! $profile) {
            return;
        }

        $icpService->process($profile, $this->typedText, $this->storedPaths);
    }
}
