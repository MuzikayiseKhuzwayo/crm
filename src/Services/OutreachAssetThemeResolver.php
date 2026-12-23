<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachAssetThemeResolver
{
    public const PRESET_OBSIDIAN = 'obsidian';

    public const PRESET_PAPER = 'paper';

    public const PRESET_CLEAN_SAAS = 'clean-saas';

    public const PRESET_MIDNIGHT = 'midnight';

    public const MIN_CONTRAST_RATIO = 4.5;

    /**
     * Curated visual presets with semantic light/dark surface tokens.
     *
     * @var array<string, array{
     *     label: string,
     *     is_dark: bool,
     *     bg: string,
     *     surface: string,
     *     surface_elevated: string,
     *     border: string,
     *     text: string,
     *     text_muted: string,
     *     default_accent: string,
     *     p0_bg: string,
     *     p0_text: string,
     *     p0_border: string,
     *     backdrop: string
     * }>
     */
    public const PRESETS = [
        self::PRESET_OBSIDIAN => [
            'label' => 'Obsidian (Dark Editorial)',
            'is_dark' => true,
            'bg' => '#0a0b0e',
            'surface' => '#111318',
            'surface_elevated' => '#1a1d24',
            'border' => '#232732',
            'text' => '#f4f4f5',
            'text_muted' => '#a1a1aa',
            'default_accent' => '#e4e4e7',
            'p0_bg' => 'rgba(239, 68, 68, 0.12)',
            'p0_text' => '#fca5a5',
            'p0_border' => 'rgba(239, 68, 68, 0.38)',
            'backdrop' => 'rgba(5, 6, 10, 0.78)',
        ],
        self::PRESET_PAPER => [
            'label' => 'Paper (Warm Executive Memo)',
            'is_dark' => false,
            'bg' => '#faf8f5',
            'surface' => '#ffffff',
            'surface_elevated' => '#f3efe8',
            'border' => '#e2dbd0',
            'text' => '#1c1917',
            'text_muted' => '#57534e',
            'default_accent' => '#b45309',
            'p0_bg' => 'rgba(185, 28, 28, 0.08)',
            'p0_text' => '#991b1b',
            'p0_border' => 'rgba(185, 28, 28, 0.28)',
            'backdrop' => 'rgba(28, 25, 23, 0.56)',
        ],
        self::PRESET_CLEAN_SAAS => [
            'label' => 'Clean SaaS (Crisp Slate Briefing)',
            'is_dark' => false,
            'bg' => '#f8fafc',
            'surface' => '#ffffff',
            'surface_elevated' => '#f1f5f9',
            'border' => '#e2e8f0',
            'text' => '#0f172a',
            'text_muted' => '#475569',
            'default_accent' => '#1d4ed8',
            'p0_bg' => 'rgba(220, 38, 38, 0.08)',
            'p0_text' => '#b91c1c',
            'p0_border' => 'rgba(220, 38, 38, 0.28)',
            'backdrop' => 'rgba(15, 23, 42, 0.56)',
        ],
        self::PRESET_MIDNIGHT => [
            'label' => 'Midnight (Deep Navy Executive Deck)',
            'is_dark' => true,
            'bg' => '#0b1120',
            'surface' => '#111827',
            'surface_elevated' => '#1e293b',
            'border' => '#283548',
            'text' => '#f1f5f9',
            'text_muted' => '#94a3b8',
            'default_accent' => '#38bdf8',
            'p0_bg' => 'rgba(248, 113, 113, 0.14)',
            'p0_text' => '#fca5a5',
            'p0_border' => 'rgba(248, 113, 113, 0.36)',
            'backdrop' => 'rgba(2, 6, 23, 0.78)',
        ],
    ];

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public static function presetOptions(): array
    {
        $options = [
            ['id' => '', 'name' => 'Inherit Workspace / Blueprint Default'],
        ];

        foreach (self::PRESETS as $key => $preset) {
            $options[] = ['id' => $key, 'name' => $preset['label']];
        }

        return $options;
    }

    /**
     * Resolve themed Brand Kit and WCAG-clamped CSS variables using the strict inheritance chain:
     * Campaign brand_kit_json -> WorkspaceProfile brand_kit -> explicit legacy brand_persona -> Neutral Workspace/Team fallback.
     *
     * @param  array<string, mixed>|null  $blueprint
     * @return array{
     *     preset: string,
     *     is_dark: bool,
     *     accent_color: string,
     *     accent_raw: string,
     *     accent_ink: string,
     *     contrast_on_bg: float,
     *     contrast_on_surface: float,
     *     contrast_on_button: float,
     *     css_vars: array<string, string>,
     *     brand_name: string,
     *     brand_subtitle: string,
     *     brand_footer_left: string,
     *     brand_email: string,
     *     logo_url: ?string,
     *     booking_url: string,
     *     is_legacy_persona: bool
     * }
     */
    public function resolve(
        ?LinkedinCampaign $campaign = null,
        ?OutreachAsset $asset = null,
        ?WorkspaceProfile $workspaceProfile = null,
        ?array $blueprint = null
    ): array {
        $teamId = $campaign?->team_id ?? $asset?->team_id;
        $profile = $workspaceProfile ?? $this->findWorkspaceProfile($teamId);

        $campaignKit = is_array($campaign?->brand_kit_json) ? $campaign->brand_kit_json : [];
        $workspaceKit = $profile ? $profile->getOutreachBrandKit() : [];

        $explicitPersona = strtolower(trim((string) (
            $campaign?->brand_persona
            ?: $asset?->brand_persona
            ?: ''
        )));
        $legacyMeta = $this->legacyPersonaMeta($explicitPersona);

        $neutralBrandName = $this->resolveNeutralTeamName($teamId) ?: (string) config('app.name', 'Alchemy');
        if (trim($neutralBrandName) === '') {
            $neutralBrandName = 'Alchemy';
        }

        $brandName = $this->firstNonEmpty([
            $campaignKit['brand_name'] ?? null,
            $workspaceKit['brand_name'] ?? null,
            $legacyMeta['brand_name'] ?? null,
            $neutralBrandName,
        ]);

        $brandSubtitle = $this->firstNonEmpty([
            $campaignKit['brand_subtitle'] ?? null,
            $workspaceKit['brand_subtitle'] ?? null,
            $legacyMeta['brand_subtitle'] ?? null,
            'Executive Diagnostic Briefing',
        ]);

        $brandFooterLeft = $this->firstNonEmpty([
            $campaignKit['brand_footer_left'] ?? null,
            $workspaceKit['brand_footer_left'] ?? null,
            $legacyMeta['brand_footer_left'] ?? null,
            "{$brandName} · Confidential Briefing",
        ]);

        $brandEmail = $this->firstNonEmpty([
            $campaignKit['brand_email'] ?? null,
            $workspaceKit['brand_email'] ?? null,
            $legacyMeta['brand_email'] ?? null,
            '',
        ]);

        $logoUrl = $this->firstNonEmpty([
            $campaignKit['logo_url'] ?? null,
            $workspaceKit['logo_url'] ?? null,
        ]);

        $bookingUrl = $this->resolveBookingUrl($campaign, $asset, $campaignKit, $workspaceKit);

        $requestedPreset = $this->firstNonEmpty([
            $campaignKit['theme_preset'] ?? null,
            $workspaceKit['theme_preset'] ?? null,
            $blueprint['recommended_preset'] ?? null,
            self::PRESET_OBSIDIAN,
        ]);
        $presetKey = $this->normalizePresetKey($requestedPreset);
        $preset = self::PRESETS[$presetKey];

        $rawAccentCandidate = $this->firstNonEmpty([
            $campaignKit['accent_color'] ?? null,
            $workspaceKit['accent_color'] ?? null,
            $preset['default_accent'],
        ]);
        $rawAccent = self::normalizeHex($rawAccentCandidate, $preset['default_accent']);

        $clamped = self::clampAccentAndInk(
            $rawAccent,
            $preset['bg'],
            $preset['surface'],
            $preset['is_dark'],
            self::MIN_CONTRAST_RATIO
        );

        $accent = $clamped['accent'];
        $accentInk = $clamped['accent_ink'];

        $accentSoft = self::hexToRgba($accent, $preset['is_dark'] ? 0.14 : 0.10);
        $accentBorder = self::hexToRgba($accent, $preset['is_dark'] ? 0.36 : 0.32);

        $cssVars = [
            '--bg' => $preset['bg'],
            '--surface' => $preset['surface'],
            '--surface-elevated' => $preset['surface_elevated'],
            '--border' => $preset['border'],
            '--text' => $preset['text'],
            '--text-muted' => $preset['text_muted'],
            '--accent' => $accent,
            '--accent-ink' => $accentInk,
            '--accent-soft' => $accentSoft,
            '--accent-border' => $accentBorder,
            '--p0-bg' => $preset['p0_bg'],
            '--p0-text' => $preset['p0_text'],
            '--p0-border' => $preset['p0_border'],
            '--backdrop' => $preset['backdrop'],
        ];

        $isLegacyPersona = $legacyMeta !== null
            && empty($campaignKit['brand_name'])
            && empty($workspaceKit['brand_name']);

        return [
            'preset' => $presetKey,
            'is_dark' => $preset['is_dark'],
            'accent_color' => $accent,
            'accent_raw' => $rawAccent,
            'accent_ink' => $accentInk,
            'contrast_on_bg' => round($clamped['contrast_on_bg'], 2),
            'contrast_on_surface' => round($clamped['contrast_on_surface'], 2),
            'contrast_on_button' => round($clamped['contrast_on_button'], 2),
            'css_vars' => $cssVars,
            'brand_name' => $brandName,
            'brand_subtitle' => $brandSubtitle,
            'brand_footer_left' => $brandFooterLeft,
            'brand_email' => $brandEmail,
            'logo_url' => $logoUrl !== '' ? $logoUrl : null,
            'booking_url' => $bookingUrl,
            'is_legacy_persona' => $isLegacyPersona,
        ];
    }

    /**
     * Clamp an accent hex color so it achieves >= $minRatio WCAG 2.1 contrast against
     * both the preset background and card surface AND against its chosen button ink (#ffffff or #0a0b0e).
     *
     * @return array{accent: string, accent_ink: string, contrast_on_bg: float, contrast_on_surface: float, contrast_on_button: float}
     */
    public static function clampAccentAndInk(
        string $accentHex,
        string $bgHex,
        string $surfaceHex,
        bool $isDark,
        float $minRatio = self::MIN_CONTRAST_RATIO
    ): array {
        $base = self::normalizeHex($accentHex, $isDark ? '#e4e4e7' : '#1d4ed8');
        $targetHex = $isDark ? '#ffffff' : '#0a0b0e';

        $candidate = $base;
        $surfaceMin = min(self::contrastRatio($candidate, $bgHex), self::contrastRatio($candidate, $surfaceHex));

        if ($surfaceMin < $minRatio) {
            $low = 0.0;
            $high = 1.0;
            for ($i = 0; $i < 24; $i++) {
                $mid = ($low + $high) / 2.0;
                $mixed = self::mixHex($base, $targetHex, $mid);
                $ratio = min(self::contrastRatio($mixed, $bgHex), self::contrastRatio($mixed, $surfaceHex));
                if ($ratio >= $minRatio) {
                    $high = $mid;
                    $candidate = $mixed;
                } else {
                    $low = $mid;
                }
            }
            if (min(self::contrastRatio($candidate, $bgHex), self::contrastRatio($candidate, $surfaceHex)) < $minRatio) {
                $candidate = $targetHex;
            }
        }

        $ink = self::pickAccentInk($candidate);
        $btnRatio = self::contrastRatio($candidate, $ink);

        // In the narrow mid-luminance band (L ~ 0.186), #ffffff and #0a0b0e can both be ~4.45:1.
        // Nudge further toward $targetHex (which strictly improves bg/surface contrast too) until button contrast >= $minRatio.
        if ($btnRatio < $minRatio) {
            $nudgeBase = $candidate;
            $low = 0.0;
            $high = 1.0;
            for ($i = 0; $i < 24; $i++) {
                $mid = ($low + $high) / 2.0;
                $mixed = self::mixHex($nudgeBase, $targetHex, $mid);
                $mixedInk = self::pickAccentInk($mixed);
                $mixedBtnRatio = self::contrastRatio($mixed, $mixedInk);
                $mixedSurfRatio = min(self::contrastRatio($mixed, $bgHex), self::contrastRatio($mixed, $surfaceHex));
                if ($mixedBtnRatio >= $minRatio && $mixedSurfRatio >= $minRatio) {
                    $high = $mid;
                    $candidate = $mixed;
                    $ink = $mixedInk;
                } else {
                    $low = $mid;
                }
            }
        }

        return [
            'accent' => $candidate,
            'accent_ink' => $ink,
            'contrast_on_bg' => self::contrastRatio($candidate, $bgHex),
            'contrast_on_surface' => self::contrastRatio($candidate, $surfaceHex),
            'contrast_on_button' => self::contrastRatio($candidate, $ink),
        ];
    }

    public static function pickAccentInk(string $accentHex): string
    {
        $whiteRatio = self::contrastRatio($accentHex, '#ffffff');
        $darkRatio = self::contrastRatio($accentHex, '#0a0b0e');

        return $whiteRatio >= $darkRatio ? '#ffffff' : '#0a0b0e';
    }

    public static function normalizeHex(?string $hex, string $fallback = '#e4e4e7'): string
    {
        $clean = ltrim(trim((string) $hex), '#');
        if (preg_match('/^[0-9a-fA-F]{3}$/', $clean) === 1) {
            $clean = $clean[0].$clean[0].$clean[1].$clean[1].$clean[2].$clean[2];
        }

        if (preg_match('/^[0-9a-fA-F]{6}$/', $clean) === 1) {
            return '#'.strtolower($clean);
        }

        return strtolower($fallback);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    public static function hexToRgb(string $hex): array
    {
        $norm = ltrim(self::normalizeHex($hex, '#000000'), '#');

        return [
            (int) hexdec(substr($norm, 0, 2)),
            (int) hexdec(substr($norm, 2, 2)),
            (int) hexdec(substr($norm, 4, 2)),
        ];
    }

    public static function hexToRgba(string $hex, float $alpha): string
    {
        [$r, $g, $b] = self::hexToRgb($hex);
        $a = max(0.0, min(1.0, $alpha));

        return sprintf('rgba(%d, %d, %d, %.2f)', $r, $g, $b, $a);
    }

    public static function relativeLuminance(string $hex): float
    {
        [$r, $g, $b] = self::hexToRgb($hex);

        $linear = static function (int $channel): float {
            $s = $channel / 255.0;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $linear($r) + 0.7152 * $linear($g) + 0.0722 * $linear($b);
    }

    public static function contrastRatio(string $hexA, string $hexB): float
    {
        $l1 = self::relativeLuminance($hexA);
        $l2 = self::relativeLuminance($hexB);
        $lighter = max($l1, $l2);
        $darker = min($l1, $l2);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    public static function mixHex(string $hexA, string $hexB, float $t): string
    {
        $ratio = max(0.0, min(1.0, $t));
        [$r1, $g1, $b1] = self::hexToRgb($hexA);
        [$r2, $g2, $b2] = self::hexToRgb($hexB);

        $r = (int) round($r1 + ($r2 - $r1) * $ratio);
        $g = (int) round($g1 + ($g2 - $g1) * $ratio);
        $b = (int) round($b1 + ($b2 - $b1) * $ratio);

        return sprintf('#%02x%02x%02x', max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
    }

    protected function normalizePresetKey(string $key): string
    {
        $k = strtolower(trim($key));
        if ($k === 'slate') {
            return self::PRESET_CLEAN_SAAS;
        }

        return array_key_exists($k, self::PRESETS) ? $k : self::PRESET_OBSIDIAN;
    }

    /**
     * @return array{brand_name: string, brand_subtitle: string, brand_footer_left: string, brand_email: string}|null
     */
    protected function legacyPersonaMeta(string $persona): ?array
    {
        if ($persona === LinkedinCampaign::PERSONA_DUBSTRATA) {
            return [
                'brand_name' => 'Dubstrata',
                'brand_subtitle' => 'Institutional Quantitative Data Infrastructure',
                'brand_footer_left' => 'dubstrata.com · Dubstrata Institutional Research',
                'brand_email' => (string) config('laravel-crm.outreach_assets.dubstrata_email', 'research@dubstrata.com'),
            ];
        }

        if ($persona === LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA) {
            return [
                'brand_name' => 'Techfusion Automata',
                'brand_subtitle' => 'AI Systems & Automation Architecture',
                'brand_footer_left' => 'techfusion-ventures.xyz · Techfusion Automata (Pty) Ltd',
                'brand_email' => (string) config('laravel-crm.outreach_assets.contact_email', 'muzikhuzwayo@techfusion-ventures.xyz'),
            ];
        }

        return null;
    }

    protected function findWorkspaceProfile(?int $teamId): ?WorkspaceProfile
    {
        try {
            $table = (new WorkspaceProfile)->getTable();
            if (! Schema::hasTable($table)) {
                return null;
            }

            $query = WorkspaceProfile::withoutGlobalScopes();
            if ($teamId !== null) {
                $query->where('team_id', $teamId);
            } else {
                $query->whereNull('team_id');
            }

            return $query->first();
        } catch (Throwable) {
            return null;
        }
    }

    protected function resolveNeutralTeamName(?int $teamId): ?string
    {
        if ($teamId === null) {
            return null;
        }

        try {
            if (! Schema::hasTable('teams')) {
                return null;
            }

            $name = DB::table('teams')->where('id', $teamId)->value('name');

            return is_string($name) && trim($name) !== '' ? trim($name) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $campaignKit
     * @param  array<string, mixed>  $workspaceKit
     */
    protected function resolveBookingUrl(
        ?LinkedinCampaign $campaign,
        ?OutreachAsset $asset,
        array $campaignKit,
        array $workspaceKit
    ): string {
        $direct = $this->firstNonEmpty([
            $campaignKit['booking_url'] ?? null,
            $campaign?->reply_booking_url,
            $workspaceKit['booking_url'] ?? null,
            $asset?->content_json['booking_url'] ?? null,
        ]);

        if ($direct !== '') {
            return $direct;
        }

        $settingUrl = $this->settingBookingUrl($campaign?->team_id ?? $asset?->team_id);
        if ($settingUrl !== '') {
            return $settingUrl;
        }

        return (string) config('laravel-crm.outreach_assets.booking_url', OutreachAssetModalResolver::DEFAULT_BOOKING_URL);
    }

    protected function settingBookingUrl(?int $teamId): string
    {
        try {
            $table = (new Setting)->getTable();
            if (! Schema::hasTable($table)) {
                return '';
            }

            $query = Setting::query()
                ->withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('name', 'outreach_reply_booking_url');

            if ($teamId !== null) {
                $teamRow = (clone $query)->where('team_id', $teamId)->first();
                if ($teamRow && trim((string) $teamRow->value) !== '') {
                    return trim((string) $teamRow->value);
                }
            }

            $globalRow = $query->where('global', 1)->first() ?? $query->first();

            return $globalRow ? trim((string) $globalRow->value) : '';
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $trimmed = trim((string) ($value ?? ''));
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }
}
