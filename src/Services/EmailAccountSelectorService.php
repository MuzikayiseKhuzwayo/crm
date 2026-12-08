<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;

class EmailAccountSelectorService
{
    public function hasExplicitAccountConfig(EmailCampaign $campaign): bool
    {
        return (bool) ($campaign->rotation_enabled || $campaign->email_account_id);
    }

    public function selectForCampaign(EmailCampaign $campaign, ?CarbonInterface $now = null): ?EmailAccount
    {
        $timestamp = $now ?? now();

        if ($campaign->rotation_enabled) {
            return $this->selectRotatedAccount($campaign, $timestamp);
        }

        if ($campaign->email_account_id) {
            $pinned = EmailAccount::withoutGlobalScopes()->find($campaign->email_account_id);

            if ($pinned && $pinned->hasDailyCapacity($timestamp)) {
                return $pinned;
            }

            return null;
        }

        $default = $this->scopedActiveQuery($campaign)
            ->where('is_default', true)
            ->orderBy('id')
            ->first();

        if ($default && $default->hasDailyCapacity($timestamp)) {
            return $default;
        }

        return null;
    }

    protected function selectRotatedAccount(EmailCampaign $campaign, CarbonInterface $now): ?EmailAccount
    {
        $eligible = $this->scopedActiveQuery($campaign)
            ->orderBy('id')
            ->get()
            ->filter(fn (EmailAccount $account) => $account->hasDailyCapacity($now))
            ->values();

        if ($eligible->isEmpty()) {
            return null;
        }

        $cacheKey = $this->rotationCacheKey($campaign);
        $lastAccountId = Cache::get($cacheKey);

        if ($lastAccountId === null) {
            $lastAccountId = EmailCampaignRecipient::query()
                ->where('email_campaign_id', $campaign->id)
                ->whereNotNull('email_account_id')
                ->orderByDesc('id')
                ->value('email_account_id');
        }

        $selected = $lastAccountId !== null
            ? ($eligible->first(fn (EmailAccount $account) => $account->id > (int) $lastAccountId) ?? $eligible->first())
            : $eligible->first();

        Cache::put($cacheKey, $selected->id, now()->addDays(7));

        return $selected;
    }

    protected function scopedActiveQuery(EmailCampaign $campaign)
    {
        return EmailAccount::withoutGlobalScopes()
            ->where('is_active', true)
            ->when(
                $campaign->team_id !== null,
                fn ($q) => $q->where('team_id', $campaign->team_id)
            );
    }

    protected function rotationCacheKey(EmailCampaign $campaign): string
    {
        return 'crm:email_rotation:last_account:'.$campaign->id;
    }
}
