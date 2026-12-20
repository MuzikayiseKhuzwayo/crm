<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class DigestRecipientResolver
{
    public const DEFAULT_TIMEZONE = 'Africa/Johannesburg';

    /**
     * Resolve a valid IANA timezone for a recipient using:
     * 1. Explicit user model `timezone` attribute (if present)
     * 2. Per-user `timezone` setting in crm_settings
     * 3. Team-level `timezone` setting in crm_settings
     * 4. Global `timezone` setting / config('laravel-crm.timezone')
     */
    public function resolveTimezone(object $user, ?int $teamId = null): string
    {
        $resolvedTeamId = $teamId ?? ($user->current_team_id ?? null);

        if (isset($user->timezone) && is_string($user->timezone) && $this->isValidTimezone($user->timezone)) {
            return $user->timezone;
        }

        if ($this->settingsTableExists()) {
            $userId = $user->id ?? null;

            if ($userId && Schema::hasColumn((new Setting)->getTable(), 'user_id')) {
                $userTz = Setting::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('user_id', $userId)
                    ->where('name', 'timezone')
                    ->value('value');

                if (is_string($userTz) && $this->isValidTimezone($userTz)) {
                    return $userTz;
                }
            }

            if ($resolvedTeamId !== null) {
                $teamTz = Setting::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->when(
                        Schema::hasColumn((new Setting)->getTable(), 'user_id'),
                        fn ($q) => $q->whereNull('user_id')
                    )
                    ->where('team_id', $resolvedTeamId)
                    ->where('name', 'timezone')
                    ->value('value');

                if (is_string($teamTz) && $this->isValidTimezone($teamTz)) {
                    return $teamTz;
                }
            }

            $globalTz = Setting::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when(
                    Schema::hasColumn((new Setting)->getTable(), 'user_id'),
                    fn ($q) => $q->whereNull('user_id')
                )
                ->where('name', 'timezone')
                ->value('value');

            if (is_string($globalTz) && $this->isValidTimezone($globalTz)) {
                return $globalTz;
            }
        }

        $configured = (string) config('laravel-crm.timezone', self::DEFAULT_TIMEZONE);

        return $this->isValidTimezone($configured) ? $configured : 'UTC';
    }

    /**
     * Determine whether the current local time is within the configured send window
     * and the digest has not already been sent today in the recipient's timezone.
     */
    public function isDueInLocalWindow(
        Carbon $nowUtc,
        string $timezone,
        int $targetHour,
        int $windowHours,
        string $digestType,
        int $userId,
        ?int $teamId = null,
        bool $force = false
    ): bool {
        if ($force) {
            return true;
        }

        $localNow = $nowUtc->copy()->setTimezone($timezone);
        $localHour = (int) $localNow->format('G');
        $endHour = min(23, $targetHour + max(1, $windowHours) - 1);

        if ($localHour < $targetHour || $localHour > $endHour) {
            return false;
        }

        $localDate = $localNow->format('Y-m-d');

        return ! $this->wasSentOnLocalDate($digestType, $userId, $localDate, $teamId);
    }

    public function wasSentOnLocalDate(string $digestType, int $userId, string $localDate, ?int $teamId = null): bool
    {
        $cacheKey = $this->cacheKey($digestType, $userId, $teamId);

        if (Cache::get($cacheKey) === $localDate) {
            return true;
        }

        if ($this->settingsTableExists() && Schema::hasColumn((new Setting)->getTable(), 'user_id')) {
            $settingName = $this->settingName($digestType, $teamId);
            $stored = Setting::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('user_id', $userId)
                ->where('name', $settingName)
                ->value('value');

            return $stored === $localDate;
        }

        return false;
    }

    public function markSentOnLocalDate(string $digestType, int $userId, string $localDate, ?int $teamId = null): void
    {
        Cache::put($this->cacheKey($digestType, $userId, $teamId), $localDate, now()->addDays(2));

        if ($this->settingsTableExists() && Schema::hasColumn((new Setting)->getTable(), 'user_id')) {
            $settingName = $this->settingName($digestType, $teamId);
            $existing = Setting::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('user_id', $userId)
                ->where('name', $settingName)
                ->first();

            if ($existing) {
                $existing->value = $localDate;
                $existing->save();
            } else {
                Setting::withoutGlobalScope(BelongsToTeamsScope::class)->create([
                    'user_id' => $userId,
                    'team_id' => $teamId,
                    'name' => $settingName,
                    'value' => $localDate,
                ]);
            }
        }
    }

    /**
     * Resolve the email brand kit for a workspace team, falling back to Alchemy's Obsidian theme.
     *
     * @return array{theme_preset: string, brand_name: string, logo_url: ?string, primary_color: string, accent_color: string, surface_color: string, text_color: string, footer_text: string}
     */
    public function resolveBrandKit(?int $teamId = null): array
    {
        $appUrl = rtrim((string) config('app.url', ''), '/');
        $defaultLogo = $appUrl !== '' ? $appUrl.'/alchemy-logo.png' : null;

        $defaults = [
            'theme_preset' => WorkspaceProfile::PRESET_OBSIDIAN,
            'brand_name' => (string) config('app.name', 'Alchemy'),
            'logo_url' => $defaultLogo,
            'primary_color' => '#0f172a',
            'accent_color' => '#ff6b1a',
            'surface_color' => '#f8fafc',
            'text_color' => '#0f172a',
            'footer_text' => 'Alchemy by Techfusion Automata',
        ];

        if ($teamId === null || ! Schema::hasTable((new WorkspaceProfile)->getTable())) {
            return $defaults;
        }

        $profile = WorkspaceProfile::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->first();

        if (! $profile) {
            return $defaults;
        }

        $kit = $profile->resolvedBrandKit();
        if (empty($kit['logo_url']) && $defaultLogo !== null) {
            $kit['logo_url'] = $defaultLogo;
        }

        return $kit;
    }

    public function isValidTimezone(string $tz): bool
    {
        $tz = trim($tz);

        if ($tz === '') {
            return false;
        }

        return in_array($tz, DateTimeZone::listIdentifiers(), true);
    }

    protected function settingsTableExists(): bool
    {
        return Schema::hasTable((new Setting)->getTable());
    }

    protected function settingName(string $digestType, ?int $teamId): string
    {
        return 'digest_last_sent_'.$digestType.($teamId !== null ? '_team_'.$teamId : '');
    }

    protected function cacheKey(string $digestType, int $userId, ?int $teamId): string
    {
        return 'laravel-crm.digest.'.$digestType.'.user.'.$userId.'.team.'.($teamId ?? 'none');
    }
}
