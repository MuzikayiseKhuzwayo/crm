<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\ConversationIntelligenceService;

class ExtractConversationContextJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(
        public int $leadId
    ) {}

    public function handle(ConversationIntelligenceService $service): void
    {
        Cache::forget("laravel_crm:conversation_intelligence:queued:{$this->leadId}");

        $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
            ->find($this->leadId);

        if (! $lead) {
            return;
        }

        $service->analyzeLead($lead);
    }
}
