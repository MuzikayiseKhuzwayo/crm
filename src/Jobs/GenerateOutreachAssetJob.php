<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Services\OutreachAssetGeneratorService;

class GenerateOutreachAssetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public int $leadId,
        public string $campaignTrack,
        public ?string $phaseKey = null,
        public array $options = []
    ) {}

    public function handle(OutreachAssetGeneratorService $generator): void
    {
        $lead = Lead::find($this->leadId);
        if (! $lead) {
            return;
        }

        if ($this->phaseKey !== null && $this->phaseKey !== '') {
            $generator->generateForLead($lead, $this->campaignTrack, $this->phaseKey, $this->options);

            return;
        }

        $generator->generateTrackForLead($lead, $this->campaignTrack, $this->options);
    }
}
