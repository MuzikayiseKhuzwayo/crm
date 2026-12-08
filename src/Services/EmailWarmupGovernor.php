<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use VentureDrake\LaravelCrm\Models\EmailAccount;

class EmailWarmupGovernor
{
    public const FAILURE_THRESHOLD = 5;

    /**
     * Error substrings / SMTP status codes that indicate immediate authentication
     * failure, account suspension, or hard sender/IP blocks.
     *
     * @var array<int, string>
     */
    public const IMMEDIATE_TRIP_PATTERNS = [
        '535',
        '534',
        '530',
        '554',
        '5.7.0',
        '5.7.1',
        '5.7.5',
        '5.7.8',
        'authentication failed',
        'authentication required',
        'invalid credentials',
        'username and password not accepted',
        'invalid api key',
        'api key is invalid',
        'unauthorized',
        '401',
        '403',
        'account suspended',
        'sending paused',
        'sender blocked',
        'blacklisted',
        'blocklist',
        'spamhaus',
        'rejected as spam',
        'blocked by',
    ];

    public function daysElapsed(EmailAccount $account, ?CarbonInterface $now = null): int
    {
        if (! $account->warmup_enabled || ! $account->warmup_started_at) {
            return 0;
        }

        $start = Carbon::instance($account->warmup_started_at)->copy()->startOfDay();
        $current = ($now ? Carbon::instance($now) : now())->copy()->startOfDay();

        if ($current->lt($start)) {
            return 0;
        }

        return (int) $start->diffInDays($current);
    }

    public function warmupDayNumber(EmailAccount $account, ?CarbonInterface $now = null): int
    {
        if (! $account->warmup_enabled) {
            return 0;
        }

        return $this->daysElapsed($account, $now) + 1;
    }

    public function effectiveDailyLimit(EmailAccount $account, ?CarbonInterface $now = null): int
    {
        $hardCap = max(0, (int) $account->daily_limit);

        if (! $account->warmup_enabled) {
            return $hardCap;
        }

        $startLimit = max(1, (int) ($account->warmup_start_limit ?? 5));
        $increment = max(0, (int) ($account->warmup_daily_increment ?? 5));
        $maxWarmup = max($startLimit, (int) ($account->warmup_max_limit ?? 50));

        $ramped = $startLimit + ($this->daysElapsed($account, $now) * $increment);

        return min($ramped, $maxWarmup, $hardCap);
    }

    public function remainingCapacity(EmailAccount $account, ?CarbonInterface $now = null): int
    {
        if (! $account->is_active || $account->circuit_broken) {
            return 0;
        }

        $timestamp = $now ? Carbon::instance($now) : now();

        return max(0, $this->effectiveDailyLimit($account, $timestamp) - $account->effectiveSentToday($timestamp));
    }

    public function canSend(EmailAccount $account, ?CarbonInterface $now = null): bool
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $this->rolloverDailyCounterIfNeeded($account, $timestamp);

        if (! $account->is_active || $account->circuit_broken) {
            return false;
        }

        return $account->effectiveSentToday($timestamp) < $this->effectiveDailyLimit($account, $timestamp);
    }

    public function recordSuccess(EmailAccount $account, ?CarbonInterface $now = null): void
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $account->recordSend($timestamp);

        if ((int) $account->consecutive_failures > 0 || $account->last_error !== null) {
            EmailAccount::withoutGlobalScopes()
                ->where('id', $account->id)
                ->update([
                    'consecutive_failures' => 0,
                    'last_error' => null,
                    'updated_at' => $timestamp,
                ]);

            $account->refresh();
        }
    }

    public function recordFailure(EmailAccount $account, string $reason, ?CarbonInterface $now = null): void
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $truncated = mb_substr(trim($reason) !== '' ? trim($reason) : 'Unknown delivery error', 0, 1000);

        $fresh = EmailAccount::withoutGlobalScopes()->find($account->id);
        $currentFailures = $fresh ? (int) $fresh->consecutive_failures : (int) $account->consecutive_failures;
        $newFailures = $currentFailures + 1;

        $shouldTrip = $newFailures >= self::FAILURE_THRESHOLD || $this->isImmediateTripReason($truncated);

        $updates = [
            'consecutive_failures' => $newFailures,
            'last_error' => $truncated,
            'updated_at' => $timestamp,
        ];

        if ($shouldTrip) {
            $updates['circuit_broken'] = true;
            $updates['circuit_broken_reason'] = $truncated;
            $updates['circuit_broken_at'] = $timestamp;
        }

        EmailAccount::withoutGlobalScopes()
            ->where('id', $account->id)
            ->update($updates);

        $account->refresh();
    }

    public function resetCircuitBreaker(EmailAccount $account): void
    {
        EmailAccount::withoutGlobalScopes()
            ->where('id', $account->id)
            ->update([
                'circuit_broken' => false,
                'circuit_broken_reason' => null,
                'circuit_broken_at' => null,
                'consecutive_failures' => 0,
                'last_error' => null,
                'updated_at' => now(),
            ]);

        $account->refresh();
    }

    public function nextDelaySeconds(EmailAccount $account): int
    {
        $min = max(0, (int) ($account->min_delay_seconds ?? 30));
        $max = max($min, (int) ($account->max_delay_seconds ?? 120));

        if ($min === $max) {
            return $min;
        }

        return random_int($min, $max);
    }

    public function isImmediateTripReason(string $reason): bool
    {
        $haystack = mb_strtolower($reason);

        foreach (self::IMMEDIATE_TRIP_PATTERNS as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return true;
            }
        }

        return false;
    }

    protected function rolloverDailyCounterIfNeeded(EmailAccount $account, CarbonInterface $now): void
    {
        $todayStr = $now->toDateString();
        $storedDate = $account->sent_today_date?->toDateString();

        if ($storedDate === $todayStr) {
            return;
        }

        if ($account->exists && ((int) $account->sent_today > 0 || $storedDate !== null)) {
            EmailAccount::withoutGlobalScopes()
                ->where('id', $account->id)
                ->update([
                    'sent_today' => 0,
                    'sent_today_date' => $todayStr,
                    'updated_at' => $now,
                ]);

            $account->sent_today = 0;
            $account->sent_today_date = Carbon::parse($todayStr);
        }
    }
}
