<?php

namespace VentureDrake\LaravelCrm\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Jobs\SendEmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Services\EmailAccountSelectorService;
use VentureDrake\LaravelCrm\Services\EmailWarmupGovernor;

class LaravelCrmEmailCampaignsDispatch extends Command
{
    protected $signature = 'laravelcrm:email-campaigns-dispatch';

    protected $description = 'Dispatch scheduled CRM email campaigns whose send time has arrived.';

    public function handle(
        ?EmailAccountSelectorService $selector = null,
        ?EmailWarmupGovernor $governor = null
    ): int {
        $selector ??= app(EmailAccountSelectorService::class);
        $governor ??= app(EmailWarmupGovernor::class);
        $now = Carbon::now('UTC');

        EmailCampaign::query()
            ->where('status', 'scheduled')
            ->where('scheduled_at', '<=', $now)
            ->chunkById(50, function ($campaigns) use ($selector, $governor, $now) {
                foreach ($campaigns as $campaign) {
                    $this->dispatchCampaign($campaign, $selector, $governor, $now);
                }
            });

        EmailCampaign::query()
            ->where('status', 'sending')
            ->whereDoesntHave('recipients', function ($query) {
                $query->where('status', 'pending');
            })
            ->chunkById(50, function ($campaigns) {
                foreach ($campaigns as $campaign) {
                    $campaign->update([
                        'status' => 'sent',
                        'sent_at' => Carbon::now('UTC'),
                    ]);

                    $this->info("Campaign {$campaign->campaign_id} marked as sent.");
                }
            });

        return self::SUCCESS;
    }

    private function dispatchCampaign(
        EmailCampaign $campaign,
        EmailAccountSelectorService $selector,
        EmailWarmupGovernor $governor,
        Carbon $now
    ): void {
        $eligibleAccounts = $selector->eligibleAccountsForCampaign($campaign, $now);
        $hasAccountConfig = $selector->hasExplicitAccountConfig($campaign) || $eligibleAccounts->isNotEmpty();

        if ($hasAccountConfig) {
            $remainingCapacity = (int) $eligibleAccounts->sum(
                fn (EmailAccount $account) => $governor->remainingCapacity($account, $now)
            );

            if ($remainingCapacity <= 0) {
                $this->warn("Campaign {$campaign->campaign_id} deferred: no remaining daily capacity or circuit breaker tripped.");

                return;
            }

            $campaign->update(['status' => 'sending']);

            $accountCount = $eligibleAccounts->count();
            $dispatched = 0;
            $cumulativeDelay = 0;

            $recipients = $campaign->recipients()
                ->where('status', 'pending')
                ->orderBy('id')
                ->limit($remainingCapacity)
                ->get();

            foreach ($recipients as $recipient) {
                /** @var EmailAccount $delayAccount */
                $delayAccount = $eligibleAccounts[$dispatched % $accountCount];
                $cumulativeDelay += $governor->nextDelaySeconds($delayAccount);

                SendEmailCampaignRecipient::dispatch($recipient)
                    ->delay($now->copy()->addSeconds($cumulativeDelay));

                $dispatched++;
            }

            $this->info("Dispatched {$dispatched} recipient(s) for campaign {$campaign->campaign_id}.");

            return;
        }

        $campaign->update(['status' => 'sending']);

        $campaign->recipients()
            ->where('status', 'pending')
            ->chunkById(200, function ($recipients) {
                foreach ($recipients as $recipient) {
                    SendEmailCampaignRecipient::dispatch($recipient);
                }
            });

        $this->info("Dispatched campaign {$campaign->campaign_id}.");
    }
}
