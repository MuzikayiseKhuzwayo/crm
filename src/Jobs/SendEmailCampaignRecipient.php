<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Throwable;
use VentureDrake\LaravelCrm\Mail\EmailCampaignMessage;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Services\EmailAccountMailerService;
use VentureDrake\LaravelCrm\Services\EmailAccountSelectorService;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

class SendEmailCampaignRecipient implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public EmailCampaignRecipient $recipient;

    public function __construct(EmailCampaignRecipient $recipient)
    {
        $this->recipient = $recipient;
        $this->onQueue('email');
    }

    public function handle(
        ?EmailAccountSelectorService $selector = null,
        ?EmailAccountMailerService $mailerService = null,
        ?EmailWarmupGovernor $governor = null
    ): void {
        $recipient = $this->recipient->fresh();

        if (! $recipient || $recipient->status !== 'pending') {
            return;
        }

        if ($recipient->email && ! $recipient->email->subscribed) {
            $recipient->update([
                'status' => 'skipped',
                'error' => 'Recipient unsubscribed before send',
            ]);

            return;
        }

        $governor ??= app(EmailWarmupGovernor::class);
        $selector ??= app(EmailAccountSelectorService::class);
        $mailerService ??= app(EmailAccountMailerService::class);

        $campaign = $recipient->campaign;
        $account = $campaign ? $selector->selectForCampaign($campaign) : null;

        if ($account) {
            $mailable = new EmailCampaignMessage($recipient, $account);

            try {
                $mailerService->sendMailable($account, $recipient->address, $mailable);
            } catch (Throwable $e) {
                $governor->recordFailure($account, $e->getMessage());
                throw $e;
            }

            $governor->recordSuccess($account);

            $recipient->update([
                'status' => 'sent',
                'sent_at' => now(),
                'email_account_id' => $account->id,
                'error' => null,
            ]);

            return;
        }

        if ($campaign && $selector->hasExplicitAccountConfig($campaign)) {
            $recipient->update([
                'error' => 'Daily sending limit reached or no active email account available.',
            ]);

            if ($this->job) {
                $this->release(3600);
            }

            return;
        }

        Mail::to($recipient->address)->send(new EmailCampaignMessage($recipient));

        $recipient->update([
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }

    public function failed(Throwable $e): void
    {
        $this->recipient->update([
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 1000),
        ]);
    }
}
