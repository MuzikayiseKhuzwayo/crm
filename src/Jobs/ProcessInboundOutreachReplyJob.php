<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;

class ProcessInboundOutreachReplyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public int $recipientId,
        public string $inboundText,
        public ?string $inboundMessageHash = null,
        public ?string $inboundOccurredAt = null
    ) {
        $replyQueue = trim((string) config('laravel-crm.outreach_ai.reply_queue', 'default'));
        if ($replyQueue !== '') {
            $this->onQueue($replyQueue);
        }
    }

    public function handle(OutreachReplyTriageService $triageService): void
    {
        $cleanText = trim($this->inboundText);
        if (! $triageService->isSubstantiveInboundText($cleanText)) {
            return;
        }

        $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->find($this->recipientId);

        if (! $recipient) {
            return;
        }

        if ($triageService->shouldSkipInboundReply($recipient, $this->inboundOccurredAt)) {
            return;
        }

        $triageService->triageInboundReply($recipient, $cleanText, $this->inboundMessageHash);
    }
}
