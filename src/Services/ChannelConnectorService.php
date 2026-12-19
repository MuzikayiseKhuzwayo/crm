<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;

class ChannelConnectorService
{
    public function __construct(
        private ?SmsManager $smsManager = null,
        private ?EmailHistoryBackfillService $emailBackfill = null,
    ) {
        $this->smsManager ??= app(SmsManager::class);
        $this->emailBackfill ??= app(EmailHistoryBackfillService::class);
    }

    /**
     * Build a unified connector status snapshot across Email, Social, and SMS/WhatsApp.
     *
     * @return array{
     *     email: Collection<int, array<string, mixed>>,
     *     social: Collection<int, array<string, mixed>>,
     *     messaging: array<string, mixed>
     * }
     */
    public function connectorSnapshot(?int $teamId = null, ?int $identityId = null): array
    {
        $emailAccounts = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($identityId !== null, fn ($q) => $q->where('channel_identity_id', $identityId))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(function (EmailAccount $account) use ($teamId): array {
                $lastActivity = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
                    ->where('platform', OutreachActivity::PLATFORM_EMAIL)
                    ->where('account_key', (string) $account->from_email)
                    ->max('occurred_at');

                return [
                    'id' => $account->id,
                    'name' => $account->name,
                    'from_email' => $account->from_email,
                    'driver' => $account->driver,
                    'channel_identity_id' => $account->channel_identity_id,
                    'is_active' => (bool) $account->is_active,
                    'circuit_broken' => (bool) $account->circuit_broken,
                    'last_verified_at' => $account->last_verified_at,
                    'last_synced_at' => $lastActivity,
                    'sent_today' => $account->effectiveSentToday(),
                    'daily_limit' => app(EmailWarmupGovernor::class)->effectiveDailyLimit($account),
                    'cross_warmup_enabled' => (bool) $account->cross_warmup_enabled,
                ];
            });

        $socialHealths = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($identityId !== null, fn ($q) => $q->where('channel_identity_id', $identityId))
            ->orderBy('platform')
            ->orderBy('account_key')
            ->get()
            ->map(function (SocialAccountHealth $social) use ($teamId): array {
                $lastHeartbeat = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
                    ->where('platform', $social->platform)
                    ->where('account_key', $social->account_key)
                    ->max('last_worker_heartbeat_at');

                $pendingBackfills = OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
                    ->where('platform', $social->platform)
                    ->where('account_key', $social->account_key)
                    ->whereIn('status', ['pending', 'in_progress'])
                    ->count();

                $lastActivity = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
                    ->where('platform', $social->platform)
                    ->where('account_key', $social->account_key)
                    ->max('occurred_at');

                return [
                    'id' => $social->id,
                    'platform' => $social->platform,
                    'account_key' => $social->account_key,
                    'profile_url' => $social->profile_url,
                    'verification_status' => $social->verification_status ?: SocialAccountHealth::VERIFICATION_UNVERIFIED,
                    'optimization_score' => $social->optimization_score,
                    'verified_at' => $social->verified_at,
                    'verification' => is_array($social->details['verification'] ?? null) ? $social->details['verification'] : null,
                    'channel_identity_id' => $social->channel_identity_id,
                    'score' => (int) $social->score,
                    'status' => $social->status,
                    'mode' => $social->mode ?: SocialAccountHealth::MODE_ADVISORY,
                    'auto_enforced' => (bool) $social->auto_enforced,
                    'warmup_enabled' => (bool) $social->warmup_enabled,
                    'warmup_stage' => (int) ($social->warmup_stage ?: 1),
                    'probation_active' => $social->isProbationActive(),
                    'last_heartbeat_at' => $lastHeartbeat,
                    'pending_backfills' => $pendingBackfills,
                    'last_synced_at' => $lastActivity,
                ];
            });

        $activeDriver = $this->smsManager->activeDriverKey();
        $drivers = [];
        foreach ($this->smsManager->availableDrivers() as $key => $label) {
            $drivers[] = [
                'key' => $key,
                'label' => $label,
                'configured' => $this->smsManager->isConfigured($key),
                'active' => $activeDriver === $key,
            ];
        }

        return [
            'email' => $emailAccounts,
            'social' => $socialHealths,
            'messaging' => [
                'active_driver' => $activeDriver,
                'drivers' => $drivers,
            ],
        ];
    }

    /**
     * Trigger an on-demand IMAP backfill for a single EmailAccount.
     *
     * @return array{ok: bool, message: string, summary: array<string, mixed>}
     */
    public function syncEmailAccount(EmailAccount $account, string $since = '7d'): array
    {
        try {
            $summary = $this->emailBackfill->backfill([
                'account' => $account->id,
                'since' => $since,
                'limit' => 100,
                'team_id' => $account->team_id,
            ]);

            $created = (int) ($summary['created'] ?? 0);
            $upgraded = (int) ($summary['upgraded'] ?? 0);

            return [
                'ok' => empty($summary['errors']),
                'message' => empty($summary['errors'])
                    ? "Synced {$account->from_email}: {$created} new, {$upgraded} updated."
                    : implode('; ', $summary['errors']),
                'summary' => $summary,
            ];
        } catch (Throwable $e) {
            Log::warning('On-demand email connector sync failed', [
                'email_account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'summary' => [],
            ];
        }
    }

    /**
     * Re-queue social backfill cursors for an account so the browser worker refreshes thread activity.
     *
     * @return array{ok: bool, queued: int, message: string}
     */
    public function enqueueSocialSync(SocialAccountHealth $social): array
    {
        $updated = OutreachBackfillCursor::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($social->team_id !== null, fn ($q) => $q->where('team_id', $social->team_id), fn ($q) => $q->whereNull('team_id'))
            ->where('platform', $social->platform)
            ->where('account_key', $social->account_key)
            ->whereIn('status', [OutreachBackfillCursor::STATUS_COMPLETE, OutreachBackfillCursor::STATUS_FAILED])
            ->update([
                'status' => OutreachBackfillCursor::STATUS_PENDING,
                'attempts' => 0,
                'next_retry_at' => now(),
                'last_error' => null,
            ]);

        return [
            'ok' => true,
            'queued' => (int) $updated,
            'message' => $updated > 0
                ? "Queued {$updated} {$social->platform} ({$social->account_key}) thread(s) for browser worker sync."
                : "No completed cursors to re-queue for {$social->platform} ({$social->account_key}); worker will pick up active threads on next heartbeat.",
        ];
    }
}
