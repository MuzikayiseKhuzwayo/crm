<?php

namespace VentureDrake\LaravelCrm\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;
use VentureDrake\LaravelCrm\Mail\EmailCampaignMessage;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\EmailAccountMailerService;
use VentureDrake\LaravelCrm\Services\EmailAccountSelectorService;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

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

            $this->recordOutreachActivity($recipient, $campaign, $account);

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

        $this->recordOutreachActivity($recipient, $campaign, null);
    }

    private function recordOutreachActivity(
        EmailCampaignRecipient $recipient,
        ?EmailCampaign $campaign,
        ?EmailAccount $account
    ): void {
        try {
            $person = $recipient->person_id
                ? Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->person_id)
                : null;

            $lead = $person
                ? Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('person_id', $person->id)
                    ->orderByDesc('id')
                    ->first()
                : null;

            if (! $lead && ! $person) {
                return;
            }

            $subject = trim((string) ($campaign?->subject ?? ''));
            $plainBody = trim(strip_tags((string) ($campaign?->body ?? '')));
            $bodyText = $subject !== ''
                ? $subject.($plainBody !== '' ? "\n\n".mb_substr($plainBody, 0, 1000) : '')
                : mb_substr($plainBody, 0, 1000);

            app(OutreachActivityService::class)->record([
                'team_id' => $recipient->team_id ?? $campaign?->team_id,
                'lead' => $lead,
                'person' => $person,
                'platform' => OutreachActivity::PLATFORM_EMAIL,
                'account_key' => $account ? (string) $account->from_email : 'default',
                'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
                'actor' => OutreachActivity::ACTOR_USER,
                'direction' => OutreachActivity::DIRECTION_OUTBOUND,
                'body' => $bodyText !== '' ? $bodyText : null,
                'sender_name' => $account?->from_name ?: $account?->from_email,
                'sender_handle' => $recipient->address,
                'source' => 'email_campaign',
                'occurred_at' => $recipient->sent_at ?? now(),
                'metadata' => array_filter([
                    'email_campaign_id' => $campaign?->id,
                    'email_campaign_name' => $campaign?->name,
                    'email_campaign_recipient_id' => $recipient->id,
                    'email_account_id' => $account?->id,
                    'subject' => $subject !== '' ? $subject : null,
                    'to' => $recipient->address,
                ], static fn ($v) => $v !== null),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to record email campaign OutreachActivity', [
                'recipient_id' => $recipient->id,
                'campaign_id' => $campaign?->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->recipient->update([
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 1000),
        ]);
    }
}
