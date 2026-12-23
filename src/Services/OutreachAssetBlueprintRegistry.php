<?php

namespace VentureDrake\LaravelCrm\Services;

use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachAsset;

class OutreachAssetBlueprintRegistry
{
    public const BLUEPRINT_SKOOL_COMMUNITY_OWNER = 'skool_community_owner';

    public const BLUEPRINT_B2B_DIAGNOSTIC = 'b2b_diagnostic';

    public const BLUEPRINT_SAAS_GROWTH_AUDIT = 'saas_growth_audit';

    public const BLUEPRINT_CUSTOM = 'custom';

    /**
     * Alias mapping so shorthand phase identifiers (e.g. p0_diagnostic) resolve cleanly
     * against OutreachAsset::OUTREACH_PHASES.
     *
     * @var array<string, string>
     */
    public const PHASE_ALIASES = [
        'p0_diagnostic' => 'phase_0_assessment',
        'p1_quick_fix' => 'phase_1_quick_fix',
        'p2_benchmark' => 'phase_2_attribution_benchmark',
        'p3_blueprint' => 'phase_3_intake_blueprint',
        'p4_recovery' => 'phase_4_recovery_sequence',
        'p5_roi' => 'phase_5_roi_multiplication',
        'p6_demo' => 'phase_6_copilot_demo',
        'p7_reaudit' => 'phase_7_90_day_reaudit',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            self::BLUEPRINT_SKOOL_COMMUNITY_OWNER => [
                'key' => self::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
                'name' => 'Skool / Community Owner Growth & Retention Audit',
                'target_business_label' => 'Skool Community Owner',
                'recommended_preset' => OutreachAssetThemeResolver::PRESET_PAPER,
                'active_phases' => ['p0_diagnostic'],
                'kpi_labels' => [
                    'Member Activation',
                    'Free-to-Paid Conversion',
                    'Monthly Churn Risk',
                    'DM / Leaderboard Loop',
                ],
                'section_focus' => [
                    'First-48-Hour Member Activation & Welcome DM Loop',
                    'Free-to-Paid Classroom Conversion & Upgrade Friction',
                    'Monthly Churn Risk, Leaderboard Momentum & Re-Engagement',
                ],
                'offer_angle' => 'Plug-and-play Skool member activation, DM onboarding, and churn-prevention automation that increases paid member retention without adding founder moderation hours.',
                'proof_points' => [
                    'Structured Day-0 welcome DM + pinned start-here action lifts first-week member activation',
                    'Leaderboard level-up triggers turn passive lurkers into active paid-tier advocates',
                    'Automated 14-day inactivity check-ins catch churn risk before renewal billing',
                ],
                'banned_phrases' => [
                    'for free',
                    'free giveaway',
                    'zero strings attached',
                    'i care',
                ],
                'modal_defaults' => [
                    'eyebrow' => 'Wait — before you film another batch of traffic content',
                    'hook' => 'Don\'t pour more leads into a leaky Skool community — fix activation & retention first.',
                    'body' => 'Most Skool community owners spend hours chasing top-of-funnel reach while 60%+ of new members never complete their first classroom action or upgrade from the free tier. Take 15 minutes on a live screen share — no pitch deck. We\'ll map your member activation flow, leaderboard triggers, and DM upgrade loop and hand you the exact retention checklist either way.',
                    'cta' => 'Book 15-Min Community Audit',
                    'reassurance' => 'Zero pitch deck · Keep the Skool retention playbook either way · Built for community owners',
                ],
                'sample_context' => [
                    'company' => 'Apex Creator Academy (Skool)',
                    'domain' => 'skool.com/apex-creator-academy',
                    'contact_name' => 'Jordan Blake',
                    'notes' => '1,450 free Skool members, 118 paid members ($97/mo), ~9.2% monthly churn, manual welcome DMs.',
                ],
            ],
            self::BLUEPRINT_B2B_DIAGNOSTIC => [
                'key' => self::BLUEPRINT_B2B_DIAGNOSTIC,
                'name' => 'B2B Outbound & Pipeline Diagnostic',
                'target_business_label' => 'B2B Revenue & Operations Team',
                'recommended_preset' => OutreachAssetThemeResolver::PRESET_OBSIDIAN,
                'active_phases' => ['p0_diagnostic'],
                'kpi_labels' => [
                    'Speed-to-Lead SLA',
                    'Inbox Deliverability',
                    'Qualified Meeting Rate',
                    'Follow-Up Recovery',
                ],
                'section_focus' => [
                    'Sub-60-Second Inbound Triage & Calendar Routing',
                    'DNS / DMARC Deliverability & Attribution Hygiene',
                    'Deterministic Multi-Touch Unbooked Lead Recovery',
                ],
                'offer_angle' => 'Zero-disruption outbound and speed-to-lead systems architecture that plugs directly into your existing CRM.',
                'proof_points' => [
                    'Sub-60s acknowledgement captures high-intent buyers before competitors respond',
                    'Verified SPF/DKIM/DMARC alignment protects primary domain deliverability',
                    'Automated Day 0/3/7 follow-up recovers stalled pipeline without manual SDR chasing',
                ],
                'banned_phrases' => [
                    'for free',
                    'free giveaway',
                    'zero strings attached',
                    'i care',
                ],
                'modal_defaults' => [
                    'eyebrow' => 'Wait — before you scale another outbound campaign',
                    'hook' => 'Don\'t buy more traffic — plug the speed-to-lead and follow-up leaks first.',
                    'body' => 'Most B2B teams pour budget into new acquisition while verifiable leaks in response time, deliverability, and follow-up quietly drain warm buyers every week. Take 15 minutes on a live screen share — no slide deck. We\'ll inspect your top 2 live leaks and hand you the exact fix order either way.',
                    'cta' => 'Book 15-Min Pipeline Walkthrough',
                    'reassurance' => 'Zero pitch deck · Keep the diagnostic notes either way · Plugs into your existing CRM',
                ],
                'sample_context' => [
                    'company' => 'Northstar Industrial Partners',
                    'domain' => 'northstarpartners.io',
                    'contact_name' => 'Elena Vance',
                    'notes' => 'B2B advisory team running outbound LinkedIn & email; 14-hour median inbound reply time.',
                ],
            ],
            self::BLUEPRINT_SAAS_GROWTH_AUDIT => [
                'key' => self::BLUEPRINT_SAAS_GROWTH_AUDIT,
                'name' => 'SaaS Acquisition & Demo Conversion Audit',
                'target_business_label' => 'B2B SaaS Growth Team',
                'recommended_preset' => OutreachAssetThemeResolver::PRESET_CLEAN_SAAS,
                'active_phases' => ['p0_diagnostic'],
                'kpi_labels' => [
                    'Signup-to-Demo Rate',
                    'Demo Show-Up Rate',
                    'Trial Activation Velocity',
                    'Pipeline Attribution',
                ],
                'section_focus' => [
                    'Instant Demo Qualification & AE Calendar Routing',
                    'Trial-to-Paid Activation Triggers & Product Signals',
                    'Pre-Call Warmup & No-Show Recovery Sequence',
                ],
                'offer_angle' => 'Automated demo qualification, pre-call warmup, and trial activation loops layered cleanly over your existing product funnel.',
                'proof_points' => [
                    'Instant enrichment + calendar routing removes multi-day demo scheduling lag',
                    'Behavioral trial nudges lift Day-7 product activation',
                    'Structured pre-call warmup cuts demo no-shows without adding AE admin',
                ],
                'banned_phrases' => [
                    'for free',
                    'free giveaway',
                    'zero strings attached',
                    'i care',
                ],
                'modal_defaults' => [
                    'eyebrow' => 'Wait — before you raise paid acquisition spend',
                    'hook' => 'Fix signup-to-demo drop-off before buying another click.',
                    'body' => 'Most SaaS teams lose qualified buyers between trial signup, demo booking, and first live call. Take 15 minutes on a screen share — no generic pitch. We\'ll review your signup-to-demo handoff live and hand you the exact conversion fix order either way.',
                    'cta' => 'Book 15-Min Conversion Review',
                    'reassurance' => 'Zero pitch deck · Keep the conversion teardown either way · Zero engineering rewrite',
                ],
                'sample_context' => [
                    'company' => 'MetricFlow Cloud',
                    'domain' => 'metricflow.app',
                    'contact_name' => 'Marcus Chen',
                    'notes' => 'Series A B2B SaaS ($18k ACV), 420 monthly trial signups, 28% demo no-show rate.',
                ],
            ],
            self::BLUEPRINT_CUSTOM => [
                'key' => self::BLUEPRINT_CUSTOM,
                'name' => 'Custom Business Blueprint',
                'target_business_label' => 'Target Business',
                'recommended_preset' => OutreachAssetThemeResolver::PRESET_OBSIDIAN,
                'active_phases' => ['p0_diagnostic'],
                'kpi_labels' => [
                    'Lead Conversion',
                    'Response Velocity',
                    'Client Retention',
                    'Pipeline Efficiency',
                ],
                'section_focus' => [
                    'Primary Acquisition & Intake Bottleneck',
                    'Conversion & Onboarding Friction Audit',
                    'Automated Follow-Up & Retention Loop',
                ],
                'offer_angle' => 'Tailored operational diagnostic and practical implementation roadmap built around your business model.',
                'proof_points' => [],
                'banned_phrases' => [
                    'for free',
                    'free giveaway',
                    'zero strings attached',
                    'i care',
                ],
                'modal_defaults' => [
                    'eyebrow' => 'Wait — before you rebuild your growth stack',
                    'hook' => 'Fix the highest-leverage conversion leak first.',
                    'body' => 'Take 15 minutes on a focused screen share — no slide deck. We\'ll walk through the findings in this briefing together and hand you the exact implementation order either way.',
                    'cta' => 'Book 15-Min Walkthrough',
                    'reassurance' => 'Zero pitch deck · Keep the diagnostic notes either way',
                ],
                'sample_context' => [
                    'company' => 'Meridian Advisory Group',
                    'domain' => 'meridianadvisory.co',
                    'contact_name' => 'Alex Rivera',
                    'notes' => 'High-ticket B2B service firm evaluating intake speed and client retention loops.',
                ],
            ],
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public static function options(): array
    {
        $options = [
            ['id' => '', 'name' => 'Default (Full 7-Phase Catalog)'],
        ];

        foreach (self::all() as $key => $blueprint) {
            $options[] = ['id' => $key, 'name' => $blueprint['name']];
        }

        return $options;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $key): ?array
    {
        $clean = strtolower(trim($key));

        return self::all()[$clean] ?? null;
    }

    /**
     * Resolve the effective blueprint for a campaign (merging built-in defaults with
     * campaign-level overrides in asset_blueprint_json). Returns null when no blueprint is configured.
     *
     * @param  array<string, mixed>|null  $override
     * @return array<string, mixed>|null
     */
    public function resolveForCampaign(?LinkedinCampaign $campaign = null, ?array $override = null): ?array
    {
        $raw = $override ?? (is_array($campaign?->asset_blueprint_json) ? $campaign->asset_blueprint_json : null);
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $key = strtolower(trim((string) ($raw['blueprint_key'] ?? $raw['key'] ?? '')));
        if ($key === '') {
            // Allow ad-hoc custom blueprint config even if key wasn't explicitly set
            $hasCustomFields = ! empty($raw['target_business_label'])
                || ! empty($raw['active_phases'])
                || ! empty($raw['kpi_labels'])
                || ! empty($raw['section_focus'])
                || ! empty($raw['offer_angle']);

            if (! $hasCustomFields) {
                return null;
            }

            $key = self::BLUEPRINT_CUSTOM;
        }

        $base = self::get($key) ?? self::all()[self::BLUEPRINT_CUSTOM];
        $merged = $base;
        $merged['key'] = $base['key'];

        foreach (['name', 'target_business_label', 'offer_angle', 'recommended_preset'] as $stringField) {
            if (isset($raw[$stringField]) && trim((string) $raw[$stringField]) !== '') {
                $merged[$stringField] = trim((string) $raw[$stringField]);
            }
        }

        foreach (['active_phases', 'kpi_labels', 'section_focus', 'proof_points', 'banned_phrases'] as $listField) {
            if (isset($raw[$listField]) && is_array($raw[$listField])) {
                $cleaned = array_values(array_filter(
                    array_map(static fn ($item): string => trim((string) $item), $raw[$listField]),
                    static fn (string $item): bool => $item !== ''
                ));
                if ($cleaned !== []) {
                    $merged[$listField] = $cleaned;
                }
            }
        }

        if (isset($raw['modal_defaults']) && is_array($raw['modal_defaults'])) {
            $merged['modal_defaults'] = array_merge($base['modal_defaults'], array_filter(
                $raw['modal_defaults'],
                static fn ($v): bool => is_string($v) && trim($v) !== ''
            ));
        }

        return $merged;
    }

    /**
     * Map blueprint active_phases (including aliases like 'p0_diagnostic') to valid phase keys
     * in OutreachAsset::phaseCatalogForTrack($track).
     *
     * @param  array<string, mixed>  $blueprint
     * @return array<int, string>
     */
    public function resolvePhaseKeys(array $blueprint, string $track = OutreachAsset::TRACK_OUTREACH_7_PHASE): array
    {
        $catalog = OutreachAsset::phaseCatalogForTrack($track);
        $rawPhases = is_array($blueprint['active_phases'] ?? null) ? $blueprint['active_phases'] : [];

        $resolved = [];
        foreach ($rawPhases as $phase) {
            $clean = strtolower(trim((string) $phase));
            if ($clean === '') {
                continue;
            }
            $mapped = self::PHASE_ALIASES[$clean] ?? $clean;
            if (array_key_exists($mapped, $catalog) && ! in_array($mapped, $resolved, true)) {
                $resolved[] = $mapped;
            }
        }

        if ($resolved === []) {
            $firstKey = array_key_first($catalog);

            return $firstKey !== null ? [$firstKey] : [];
        }

        return $resolved;
    }
}
