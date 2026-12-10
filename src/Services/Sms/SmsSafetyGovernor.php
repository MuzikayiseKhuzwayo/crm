<?php

namespace VentureDrake\LaravelCrm\Services\Sms;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use VentureDrake\LaravelCrm\Services\SettingService;

class SmsSafetyGovernor
{
    public const DEFAULT_FAILURE_THRESHOLD = 5;

    public const DEFAULT_COOLDOWN_MINUTES = 60;

    public function __construct(private ?SettingService $settingService = null)
    {
        $this->settingService ??= app(SettingService::class);
    }

    /**
     * @return array{allowed: bool, reason: ?string, sent_today: int, daily_cap: ?int, consecutive_failures: int}
     */
    public function canSend(string $driver, ?CarbonInterface $now = null): array
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $key = $this->normalizeDriver($driver);
        $sentToday = $this->sentToday($key, $timestamp);
        $dailyCap = $this->dailyCapForDriver($key);
        $failures = (int) Cache::get($this->failuresKey($key), 0);

        $brokenUntil = Cache::get($this->circuitKey($key));
        if (is_string($brokenUntil) && Carbon::parse($brokenUntil)->gt($timestamp)) {
            return [
                'allowed' => false,
                'reason' => 'sms_circuit_breaker_open',
                'sent_today' => $sentToday,
                'daily_cap' => $dailyCap,
                'consecutive_failures' => $failures,
            ];
        }

        if ($dailyCap !== null && $sentToday >= $dailyCap) {
            return [
                'allowed' => false,
                'reason' => 'sms_daily_cap_reached',
                'sent_today' => $sentToday,
                'daily_cap' => $dailyCap,
                'consecutive_failures' => $failures,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'sent_today' => $sentToday,
            'daily_cap' => $dailyCap,
            'consecutive_failures' => $failures,
        ];
    }

    public function recordSuccess(string $driver, ?CarbonInterface $now = null): void
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $key = $this->normalizeDriver($driver);

        Cache::forget($this->failuresKey($key));
        Cache::forget($this->circuitKey($key));

        $dailyKey = $this->dailyCountKey($key, $timestamp);
        $current = (int) Cache::get($dailyKey, 0);
        Cache::put($dailyKey, $current + 1, $timestamp->copy()->endOfDay()->addHour());
    }

    /**
     * Record a send failure; returns true if the circuit breaker tripped.
     */
    public function recordFailure(string $driver, string $error, ?CarbonInterface $now = null): bool
    {
        $timestamp = $now ? Carbon::instance($now) : now();
        $key = $this->normalizeDriver($driver);

        $threshold = $this->failureThreshold();
        $failures = ((int) Cache::get($this->failuresKey($key), 0)) + 1;
        Cache::put($this->failuresKey($key), $failures, now()->addHours(12));

        if ($failures >= $threshold) {
            $cooldownMinutes = $this->cooldownMinutes();
            $until = $timestamp->copy()->addMinutes($cooldownMinutes);
            Cache::put($this->circuitKey($key), $until->toIso8601String(), $until->copy()->addMinutes(5));

            Log::warning('SMS/WhatsApp circuit breaker tripped', [
                'driver' => $key,
                'consecutive_failures' => $failures,
                'cooldown_until' => $until->toIso8601String(),
                'last_error' => mb_substr($error, 0, 500),
            ]);

            return true;
        }

        return false;
    }

    public function resetCircuitBreaker(string $driver): void
    {
        $key = $this->normalizeDriver($driver);
        Cache::forget($this->failuresKey($key));
        Cache::forget($this->circuitKey($key));
    }

    public function sentToday(string $driver, ?CarbonInterface $now = null): int
    {
        $timestamp = $now ? Carbon::instance($now) : now();

        return (int) Cache::get($this->dailyCountKey($this->normalizeDriver($driver), $timestamp), 0);
    }

    public function dailyCapForDriver(string $driver): ?int
    {
        $key = $this->normalizeDriver($driver);
        $specific = $this->settingService->get("sms_{$key}_daily_cap");
        if (is_numeric($specific) && (int) $specific > 0) {
            return (int) $specific;
        }

        $global = $this->settingService->get('sms_daily_cap');
        if (is_numeric($global) && (int) $global > 0) {
            return (int) $global;
        }

        return null;
    }

    protected function failureThreshold(): int
    {
        $configured = $this->settingService->get('sms_circuit_breaker_threshold');

        return is_numeric($configured) && (int) $configured > 0
            ? (int) $configured
            : self::DEFAULT_FAILURE_THRESHOLD;
    }

    protected function cooldownMinutes(): int
    {
        $configured = $this->settingService->get('sms_circuit_breaker_cooldown_minutes');

        return is_numeric($configured) && (int) $configured > 0
            ? (int) $configured
            : self::DEFAULT_COOLDOWN_MINUTES;
    }

    protected function normalizeDriver(string $driver): string
    {
        $normalized = strtolower(trim($driver));

        return $normalized !== '' ? $normalized : 'default';
    }

    protected function failuresKey(string $driver): string
    {
        return "crm:sms_safety:failures:{$driver}";
    }

    protected function circuitKey(string $driver): string
    {
        return "crm:sms_safety:circuit_until:{$driver}";
    }

    protected function dailyCountKey(string $driver, Carbon $now): string
    {
        return "crm:sms_safety:daily:{$driver}:".$now->toDateString();
    }
}
