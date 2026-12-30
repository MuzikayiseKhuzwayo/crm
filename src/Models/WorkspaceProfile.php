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

    public const PRESET_CLEAN_SAAS = 'clean-saas';

    public const PRESET_MIDNIGHT = 'midnight';

    /** @var array<int, string> */
    public const OUTREACH_BRAND_KIT_KEYS = [
        'brand_name',
        'brand_subtitle',
        'brand_footer_left',
        'brand_email',
        'booking_url',
        'logo_url',
        'theme_preset',
        'accent_color',
    ];

    /** @var array<int, string> */
    public const DISCOVERY_PLATFORMS = [
        'linkedin',
        'facebook',
        'x',
        'hackernews',
        'instagram',
        'reddit',
    ];

    /** @var array<string, int> */
    public const DEFAULT_DISCOVERY_WEIGHTS = [
        'linkedin' => 25,
        'facebook' => 20,
        'x' => 20,
        'hackernews' => 15,
        'instagram' => 10,
        'reddit' => 10,
    ];

    /** @var array<string, array{label: string, weights: array<string, int>}> */
    public const DISCOVERY_WEIGHT_PRESETS = [
        'balanced' => [
            'label' => 'Balanced Coverage',
            'weights' => self::DEFAULT_DISCOVERY_WEIGHTS,
        ],
        'b2b_focus' => [
            'label' => 'B2B Focus',
            'weights' => [
                'linkedin' => 35,
                'x' => 25,
                'hackernews' => 20,
                'facebook' => 10,
                'instagram' => 5,
                'reddit' => 5,
            ],
        ],
        'social_first' => [
            'label' => 'Social First',
            'weights' => [
                'facebook' => 30,
                'linkedin' => 25,
                'instagram' => 20,
                'x' => 15,
                'reddit' => 5,
                'hackernews' => 5,
            ],
        ],
    ];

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

    /**
     * Return the Workspace-level Outreach Brand Kit stored in icp_structured_json['brand_kit']
     * (with clean fallbacks to brand_kit_json and company_name/domain when present).
     *
     * @return array<string, ?string>
     */
    public function getOutreachBrandKit(): array
    {
        $icp = is_array($this->icp_structured_json) ? $this->icp_structured_json : [];
        $stored = is_array($icp['brand_kit'] ?? null) ? $icp['brand_kit'] : [];
        $legacy = is_array($this->brand_kit_json) ? $this->brand_kit_json : [];

        $pick = static function (array $candidates): ?string {
            foreach ($candidates as $candidate) {
                $trimmed = trim((string) ($candidate ?? ''));
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }

            return null;
        };

        $brandName = $pick([$stored['brand_name'] ?? null, $legacy['brand_name'] ?? null, $this->company_name]);
        $footerLeft = $pick([
            $stored['brand_footer_left'] ?? null,
            $legacy['footer_text'] ?? null,
            ($brandName !== null && trim((string) $this->domain) !== '') ? "{$brandName} · ".trim((string) $this->domain) : null,
        ]);

        return [
            'brand_name' => $brandName,
            'brand_subtitle' => $pick([$stored['brand_subtitle'] ?? null]),
            'brand_footer_left' => $footerLeft,
            'brand_email' => $pick([$stored['brand_email'] ?? null]),
            'booking_url' => $pick([$stored['booking_url'] ?? null]),
            'logo_url' => $pick([$stored['logo_url'] ?? null, $legacy['logo_url'] ?? null]),
            'theme_preset' => $pick([$stored['theme_preset'] ?? null, $legacy['theme_preset'] ?? null]),
            'accent_color' => $pick([$stored['accent_color'] ?? null, $legacy['accent_color'] ?? null]),
        ];
    }

    /**
     * Store Workspace-level Outreach Brand Kit fields inside icp_structured_json['brand_kit'].
     *
     * @param  array<string, mixed>  $attributes
     */
    public function setOutreachBrandKit(array $attributes, bool $save = false): self
    {
        $icp = is_array($this->icp_structured_json) ? $this->icp_structured_json : [];
        $existing = is_array($icp['brand_kit'] ?? null) ? $icp['brand_kit'] : [];

        foreach (self::OUTREACH_BRAND_KIT_KEYS as $key) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }
            $val = trim((string) ($attributes[$key] ?? ''));
            if ($val === '') {
                unset($existing[$key]);
            } else {
                $existing[$key] = $val;
            }
        }

        if ($existing === []) {
            unset($icp['brand_kit']);
        } else {
            $icp['brand_kit'] = $existing;
        }

        $this->icp_structured_json = $icp;

        if ($save) {
            $this->save();
        }

        return $this;
    }

    /**
     * Return sanitized per-platform discovery weights (0-100) with balanced defaults.
     *
     * @return array<string, int>
     */
    public function resolvedPlatformWeights(): array
    {
        $icp = is_array($this->icp_structured_json) ? $this->icp_structured_json : [];
        $raw = $icp['platform_weights'] ?? null;

        if (! is_array($raw) || $raw === []) {
            return self::DEFAULT_DISCOVERY_WEIGHTS;
        }

        $weights = [];
        $total = 0;

        foreach (self::DISCOVERY_PLATFORMS as $platform) {
            $val = array_key_exists($platform, $raw)
                ? max(0, min(100, (int) $raw[$platform]))
                : (self::DEFAULT_DISCOVERY_WEIGHTS[$platform] ?? 0);
            $weights[$platform] = $val;
            $total += $val;
        }

        return $total > 0 ? $weights : self::DEFAULT_DISCOVERY_WEIGHTS;
    }

    /**
     * Allocate a deterministic per-scan candidate cap for every platform using largest-remainder
     * rounding, guaranteeing >= 1 slot per active platform whenever budget permits.
     *
     * @return array<string, int>
     */
    public function resolvedPlatformCaps(int $totalBudget = 15): array
    {
        $budget = max(1, $totalBudget);
        $weights = $this->resolvedPlatformWeights();
        $active = array_filter($weights, static fn (int $w): bool => $w > 0);

        $caps = array_fill_keys(self::DISCOVERY_PLATFORMS, 0);
        if ($active === []) {
            return $caps;
        }

        $activeCount = count($active);
        if ($budget < $activeCount) {
            $ordered = $this->resolvedPlatformOrder();
            foreach (array_slice($ordered, 0, $budget) as $platform) {
                $caps[$platform] = 1;
            }

            return $caps;
        }

        foreach (array_keys($active) as $platform) {
            $caps[$platform] = 1;
        }

        $remaining = $budget - $activeCount;
        if ($remaining === 0) {
            return $caps;
        }

        $weightSum = array_sum($active);
        $remainders = [];
        $allocated = 0;

        foreach ($active as $platform => $weight) {
            $exact = ($remaining * $weight) / $weightSum;
            $floor = (int) floor($exact);
            $caps[$platform] += $floor;
            $allocated += $floor;
            $remainders[$platform] = $exact - $floor;
        }

        $leftover = $remaining - $allocated;
        if ($leftover > 0) {
            $orderIndex = array_flip(self::DISCOVERY_PLATFORMS);
            $keys = array_keys($active);
            usort($keys, static function (string $a, string $b) use ($remainders, $active, $orderIndex): int {
                $remCmp = $remainders[$b] <=> $remainders[$a];
                if ($remCmp !== 0) {
                    return $remCmp;
                }
                $weightCmp = $active[$b] <=> $active[$a];
                if ($weightCmp !== 0) {
                    return $weightCmp;
                }

                return $orderIndex[$a] <=> $orderIndex[$b];
            });

            foreach (array_slice($keys, 0, $leftover) as $platform) {
                $caps[$platform]++;
            }
        }

        return $caps;
    }

    /**
     * Return active discovery platforms (weight > 0) ordered by descending workspace weight.
     *
     * @return array<int, string>
     */
    public function resolvedPlatformOrder(): array
    {
        $weights = $this->resolvedPlatformWeights();
        $active = array_filter($weights, static fn (int $w): bool => $w > 0);
        $orderIndex = array_flip(self::DISCOVERY_PLATFORMS);
        $platforms = array_keys($active);

        usort($platforms, static function (string $a, string $b) use ($active, $orderIndex): int {
            $cmp = $active[$b] <=> $active[$a];

            return $cmp !== 0 ? $cmp : ($orderIndex[$a] <=> $orderIndex[$b]);
        });

        return $platforms;
    }

    /**
     * Return cleaned, deduplicated ICP search keywords for this workspace.
     *
     * @return array<int, string>
     */
    public function resolvedSearchKeywords(): array
    {
        $icp = is_array($this->icp_structured_json) ? $this->icp_structured_json : [];
        $raw = (array) ($icp['search_keywords'] ?? []);
        $seen = [];
        $clean = [];

        foreach ($raw as $kw) {
            $trimmed = trim((string) preg_replace('/\s+/', ' ', (string) $kw));
            if ($trimmed === '') {
                continue;
            }
            $key = mb_strtolower($trimmed, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = mb_substr($trimmed, 0, 120);
            if (count($clean) >= 15) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Sanitize and deduplicate a list of Instagram handles (from array or comma/newline string).
     *
     * @param  array<int, mixed>|string  $raw
     * @return array<int, string>
     */
    public static function sanitizeInstagramHandles(array|string $raw, int $max = 15): array
    {
        $items = is_string($raw)
            ? (preg_split('/[\r\n,\s]+/', $raw) ?: [])
            : $raw;

        $seen = [];
        $clean = [];

        foreach ($items as $item) {
            $val = trim((string) $item);
            if ($val === '') {
                continue;
            }

            // Strip instagram.com URL wrapper if pasted directly.
            if (preg_match('#(?:https?://)?(?:www\.)?instagram\.com/([^/?\#]+)#i', $val, $m) === 1) {
                $val = $m[1];
            }

            $val = strtolower(trim(ltrim($val, '@/'), '/'));
            if ($val === '' || in_array($val, ['p', 'reel', 'reels', 'stories', 'explore'], true)) {
                continue;
            }

            if (preg_match('/^[a-z0-9._]{1,30}$/', $val) !== 1) {
                continue;
            }

            if (isset($seen[$val])) {
                continue;
            }

            $seen[$val] = true;
            $clean[] = $val;

            if (count($clean) >= $max) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Return cleaned, deduplicated target Instagram creator/competitor handles for 2-hop comment mining.
     *
     * @return array<int, string>
     */
    public function resolvedInstagramTargetHandles(): array
    {
        $icp = is_array($this->icp_structured_json) ? $this->icp_structured_json : [];
        $raw = $icp['instagram_target_handles'] ?? [];

        return self::sanitizeInstagramHandles(is_array($raw) || is_string($raw) ? $raw : []);
    }

    /**
     * Build a structured single-offer + ICP brief for semantic opportunity matching and drafting.
     */
    public function resolvedOfferBrief(?string $searchOfferContext = null): string
    {
        $icp = is_array($this->icp_structured_json) ? $this->icp_structured_json : [];
        $lines = [];

        $company = trim((string) ($this->company_name ?? ''));
        $summary = trim((string) ($this->business_summary ?? ''));
        if ($company !== '' || $summary !== '') {
            $lines[] = 'Company & Core Offer: '.trim($company.($company !== '' && $summary !== '' ? ' — ' : '').$summary);
        }

        $formatField = static function (mixed $value): string {
            if (is_array($value)) {
                $parts = array_values(array_filter(array_map(
                    static fn ($item): string => is_scalar($item) ? trim((string) $item) : '',
                    $value
                ), static fn (string $v): bool => $v !== ''));

                return implode(', ', array_slice($parts, 0, 12));
            }

            return is_scalar($value) ? trim((string) $value) : '';
        };

        $fieldMap = [
            'Offer / Product' => ['offer', 'product', 'product_description', 'value_proposition', 'core_offer'],
            'Target Audience / ICP' => ['target_audience', 'icp_summary', 'ideal_customer', 'target_personas', 'target_titles'],
            'Pain Points Solved' => ['pain_points', 'problems_solved', 'buyer_pains'],
            'Target Industries' => ['industries', 'target_industries', 'verticals'],
        ];

        foreach ($fieldMap as $label => $keys) {
            foreach ($keys as $key) {
                $formatted = $formatField($icp[$key] ?? null);
                if ($formatted !== '') {
                    $lines[] = "{$label}: {$formatted}";
                    break;
                }
            }
        }

        $keywords = $this->resolvedSearchKeywords();
        if ($keywords !== []) {
            $lines[] = 'Offer Keywords: '.implode(', ', array_slice($keywords, 0, 10));
        }

        $override = trim((string) ($searchOfferContext ?? ''));
        if ($override !== '') {
            $lines[] = 'Search Offer Focus: '.$override;
        }

        return implode("\n", $lines);
    }
}
