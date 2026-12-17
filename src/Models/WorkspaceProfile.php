<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class WorkspaceProfile extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const PRESET_OBSIDIAN = 'obsidian';

    public const PRESET_SLATE = 'slate';

    public const PRESET_PAPER = 'paper';

    /**
     * @var array<string, array{label: string, primary_color: string, accent_color: string, surface_color: string, text_color: string}>
     */
    public const BRAND_PRESETS = [
        self::PRESET_OBSIDIAN => [
            'label' => 'Obsidian (Dark Flame)',
            'primary_color' => '#0f172a',
            'accent_color' => '#ff6b1a',
            'surface_color' => '#f8fafc',
            'text_color' => '#0f172a',
        ],
        self::PRESET_SLATE => [
            'label' => 'Slate (Executive Blue)',
            'primary_color' => '#1e3a8a',
            'accent_color' => '#0ea5e9',
            'surface_color' => '#f8fafc',
            'text_color' => '#1e293b',
        ],
        self::PRESET_PAPER => [
            'label' => 'Paper (Editorial Minimal)',
            'primary_color' => '#18181b',
            'accent_color' => '#059669',
            'surface_color' => '#ffffff',
            'text_color' => '#18181b',
        ],
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'crawl_pages_json' => 'array',
        'dns_audit_json' => 'array',
        'brand_kit_json' => 'array',
        'icp_document_paths' => 'array',
        'icp_structured_json' => 'array',
        'selected_channels_json' => 'array',
        'reputation_preview_json' => 'array',
        'onboarding_step' => 'integer',
        'onboarding_completed_at' => 'datetime',
        'walkthrough_completed_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix', 'crm_').'workspace_profiles';
    }

    public static function forCurrentWorkspace(?int $teamId = null, ?int $userId = null): self
    {
        $resolvedTeamId = $teamId ?? auth()->user()?->current_team_id;
        $resolvedUserId = $userId ?? auth()->id();

        $query = static::withoutGlobalScopes();

        if ($resolvedTeamId !== null) {
            $query->where('team_id', $resolvedTeamId);
        } else {
            $query->whereNull('team_id');
        }

        $profile = $query->first();

        if (! $profile) {
            $profile = static::withoutGlobalScopes()->create([
                'external_id' => (string) Str::uuid(),
                'team_id' => $resolvedTeamId,
                'user_id' => $resolvedUserId,
                'onboarding_step' => 1,
                'brand_kit_json' => [
                    'theme_preset' => self::PRESET_OBSIDIAN,
                    'primary_color' => self::BRAND_PRESETS[self::PRESET_OBSIDIAN]['primary_color'],
                    'accent_color' => self::BRAND_PRESETS[self::PRESET_OBSIDIAN]['accent_color'],
                ],
            ]);
        }

        return $profile;
    }

    /**
     * Return a normalized, CSS-safe Brand Kit array with preset fallbacks.
     *
     * @return array{theme_preset: string, brand_name: string, logo_url: ?string, primary_color: string, accent_color: string, surface_color: string, text_color: string, footer_text: string}
     */
    public function resolvedBrandKit(): array
    {
        $raw = is_array($this->brand_kit_json) ? $this->brand_kit_json : [];
        $presetKey = (string) ($raw['theme_preset'] ?? self::PRESET_OBSIDIAN);
        $preset = self::BRAND_PRESETS[$presetKey] ?? self::BRAND_PRESETS[self::PRESET_OBSIDIAN];

        $sanitizeHex = static function (?string $value, string $fallback): string {
            $candidate = trim((string) $value);

            return preg_match('/^#[0-9a-fA-F]{6}$/', $candidate) === 1 ? strtolower($candidate) : $fallback;
        };

        $brandName = trim((string) ($raw['brand_name'] ?? $this->company_name ?? config('app.name', 'Alchemy')));
        $footerText = trim((string) ($raw['footer_text'] ?? ($this->domain ? "{$brandName} · {$this->domain}" : $brandName)));

        return [
            'theme_preset' => array_key_exists($presetKey, self::BRAND_PRESETS) ? $presetKey : self::PRESET_OBSIDIAN,
            'brand_name' => $brandName !== '' ? $brandName : 'Alchemy',
            'logo_url' => ! empty($raw['logo_url']) ? (string) $raw['logo_url'] : null,
            'primary_color' => $sanitizeHex($raw['primary_color'] ?? null, $preset['primary_color']),
            'accent_color' => $sanitizeHex($raw['accent_color'] ?? null, $preset['accent_color']),
            'surface_color' => $sanitizeHex($raw['surface_color'] ?? null, $preset['surface_color']),
            'text_color' => $sanitizeHex($raw['text_color'] ?? null, $preset['text_color']),
            'footer_text' => $footerText !== '' ? $footerText : 'Alchemy by Techfusion Automata',
        ];
    }
}
