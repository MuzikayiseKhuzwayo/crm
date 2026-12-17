<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Onboarding\DomainCrawlService;

class CrawlBusinessDomainJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 60;

    public function __construct(
        public int $workspaceProfileId,
        public string $domain,
    ) {}

    public function handle(DomainCrawlService $crawler): void
    {
        $profile = WorkspaceProfile::withoutGlobalScopes()->find($this->workspaceProfileId);

        if (! $profile) {
            return;
        }

        $crawler->crawlAndEnrich($profile, $this->domain);
    }
}
