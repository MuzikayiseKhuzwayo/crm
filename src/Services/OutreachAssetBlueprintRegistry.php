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

    /**
     * Build a concise, blueprint- and platform-matched starter sequence referencing {{asset_url}}
     * (matching the lean p0_diagnostic blueprint rather than legacy 7-phase links).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function starterSequenceFor(string $blueprintKey, string $platform): array
    {
        $cleanBlueprint = strtolower(trim($blueprintKey));
        if (! array_key_exists($cleanBlueprint, self::all())) {
            $cleanBlueprint = self::BLUEPRINT_CUSTOM;
        }

        $cleanPlatform = strtolower(trim($platform));

        return match ($cleanBlueprint) {
            self::BLUEPRINT_SKOOL_COMMUNITY_OWNER => self::skoolOwnerSequenceFor($cleanPlatform),
            self::BLUEPRINT_B2B_DIAGNOSTIC => self::b2bDiagnosticSequenceFor($cleanPlatform),
            self::BLUEPRINT_SAAS_GROWTH_AUDIT => self::saasGrowthSequenceFor($cleanPlatform),
            default => self::customSequenceFor($cleanPlatform),
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function skoolOwnerSequenceFor(string $platform): array
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_EMAIL => [
                [
                    'step' => 1,
                    'action' => 'send_email',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'subject' => 'Quick member activation & churn audit for {{company}}',
                    'body' => "Hi {{first_name}},\n\nI put together a short 1-page Skool member activation & retention diagnostic for {{company}} covering first-48-hour onboarding, free-to-paid classroom conversion, and 14-day churn-risk triggers:\n\n{{asset_url}}\n\nNo pitch deck — figured the retention checklist would be useful either way. Worth a 10-minute look this week?",
                ],
                [
                    'step' => 2,
                    'action' => 'send_email',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'subject' => 'Re: Quick member activation & churn audit for {{company}}',
                    'body' => "Hi {{first_name}},\n\nBumping this up in case the {{company}} Skool diagnostic got buried: {{asset_url}}\n\nThe biggest lever we keep seeing for community owners is pairing a Day-0 welcome DM with leaderboard level-up prompts so free members actually hit their first win before upgrading. Open to walking through your flow for 15 minutes?",
                ],
                [
                    'step' => 3,
                    'action' => 'send_email',
                    'delay_hours' => 144,
                    'template_id' => null,
                    'subject' => 'Should I close the loop on {{company}}?',
                    'body' => "Hi {{first_name}},\n\nLast note from me — the {{company}} Skool activation & churn-prevention breakdown will stay live here if you want to share it with your team later: {{asset_url}}\n\nIf improving free-to-paid conversion or trimming monthly churn is on your radar this quarter, reply here and I'll send a couple times.",
                ],
            ],
            LinkedinCampaign::PLATFORM_INSTAGRAM => [
                [
                    'step' => 1,
                    'action' => 'follow',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => '',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 24,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — saw your Skool community {{company}} and mapped out a quick 1-page breakdown on member activation, free-to-paid classroom conversion, and churn prevention: {{asset_url}} — figured it might be useful.',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}}, did you get a chance to glance at the {{company}} Skool retention notes? Happy to share the exact Day-0 welcome DM + 14-day churn-check loop we use if helpful.',
                ],
            ],
            LinkedinCampaign::PLATFORM_SKOOL => [
                [
                    'step' => 1,
                    'action' => 'dm',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — put together a quick 1-page Skool member activation, free-to-paid conversion, and churn-prevention audit for {{company}}: {{asset_url}} — curious which of the 3 leaks feels closest to what you are seeing right now?',
                ],
                [
                    'step' => 2,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — bumping the {{company}} retention audit in case chat buried it: {{asset_url}} — happy to walk through the Day-0 onboarding DM and 14-day inactivity check-in flow on a quick 15-min screen share.',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 168,
                    'template_id' => null,
                    'body' => 'Last ping {{first_name}} — keeping the {{company}} Skool retention checklist live at {{asset_url}} whenever you want it. Ping me if member activation or monthly churn becomes a priority.',
                ],
            ],
            default => [
                [
                    'step' => 1,
                    'action' => 'connect',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hi {{first_name}}, {{personalized_opener}} — love what you are building with {{company}}. Would love to connect.',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 4,
                    'template_id' => null,
                    'body' => 'Thanks for connecting, {{first_name}}. I put together a concise 1-page Skool member activation, free-to-paid conversion, and churn-prevention audit for {{company}}: {{asset_url}} — curious which part is the biggest bottleneck right now?',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Quick bump {{first_name}} — the {{company}} Skool retention notes are here: {{asset_url}}. Happy to spend 15 mins mapping your welcome DM + churn-prevention loop live if useful.',
                ],
            ],
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function b2bDiagnosticSequenceFor(string $platform): array
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_EMAIL => [
                [
                    'step' => 1,
                    'action' => 'send_email',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'subject' => 'Quick speed-to-lead & pipeline diagnostic for {{company}}',
                    'body' => "Hi {{first_name}},\n\nI put together a 1-page outbound & speed-to-lead diagnostic for {{company}} covering inbound triage SLA, deliverability hygiene, and unbooked lead recovery:\n\n{{asset_url}}\n\nNo pitch deck — feel free to keep the fix order either way. Worth a 15-minute walkthrough?",
                ],
                [
                    'step' => 2,
                    'action' => 'send_email',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'subject' => 'Re: Quick speed-to-lead & pipeline diagnostic for {{company}}',
                    'body' => "Hi {{first_name}},\n\nBumping the {{company}} pipeline diagnostic in case it slipped past: {{asset_url}}\n\nHappy to inspect the top 2 live leaks together on a quick screen share and leave you with the exact implementation sequence.",
                ],
                [
                    'step' => 3,
                    'action' => 'send_email',
                    'delay_hours' => 144,
                    'template_id' => null,
                    'subject' => 'Leaving the {{company}} diagnostic live',
                    'body' => "Hi {{first_name}},\n\nLast note from me — the {{company}} briefing stays live at {{asset_url}} whenever speed-to-lead or follow-up recovery moves up the priority list.",
                ],
            ],
            LinkedinCampaign::PLATFORM_INSTAGRAM => [
                [
                    'step' => 1,
                    'action' => 'follow',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => '',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 24,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — put together a quick 1-page speed-to-lead & follow-up recovery diagnostic for {{company}}: {{asset_url}} — figured it might be useful.',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}}, did you get a chance to check the {{company}} diagnostic? Happy to walk through the top 2 pipeline fixes in 15 mins if helpful.',
                ],
            ],
            LinkedinCampaign::PLATFORM_SKOOL => [
                [
                    'step' => 1,
                    'action' => 'dm',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — mapped out a 1-page speed-to-lead & follow-up diagnostic for {{company}}: {{asset_url}} — curious which leak is costing the most deals right now?',
                ],
                [
                    'step' => 2,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Quick bump {{first_name}} — keeping the {{company}} pipeline notes live here: {{asset_url}}. Open to a 15-min walkthrough this week?',
                ],
            ],
            default => [
                [
                    'step' => 1,
                    'action' => 'connect',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hi {{first_name}}, {{personalized_opener}} — would love to connect.',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 4,
                    'template_id' => null,
                    'body' => 'Thanks for connecting, {{first_name}}. I built a concise 1-page speed-to-lead and follow-up recovery diagnostic for {{company}}: {{asset_url}} — curious how you are handling unbooked inbound leads right now?',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Bumping this up, {{first_name}} — the {{company}} diagnostic is at {{asset_url}}. Happy to walk through the top 2 fixes in 15 mins if useful.',
                ],
            ],
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function saasGrowthSequenceFor(string $platform): array
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_EMAIL => [
                [
                    'step' => 1,
                    'action' => 'send_email',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'subject' => 'Signup-to-demo conversion audit for {{company}}',
                    'body' => "Hi {{first_name}},\n\nI put together a 1-page SaaS conversion diagnostic for {{company}} focused on signup-to-demo handoff, Day-7 trial activation, and demo no-show recovery:\n\n{{asset_url}}\n\nNo pitch deck — keep the teardown either way. Worth a 15-minute screen share this week?",
                ],
                [
                    'step' => 2,
                    'action' => 'send_email',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'subject' => 'Re: Signup-to-demo conversion audit for {{company}}',
                    'body' => "Hi {{first_name}},\n\nQuick bump on the {{company}} demo conversion teardown: {{asset_url}}\n\nHappy to review your signup-to-calendar routing and pre-call warmup live in 15 minutes.",
                ],
                [
                    'step' => 3,
                    'action' => 'send_email',
                    'delay_hours' => 144,
                    'template_id' => null,
                    'subject' => 'Keeping the {{company}} teardown live',
                    'body' => "Hi {{first_name}},\n\nLast ping — the {{company}} SaaS conversion audit stays live at {{asset_url}} if trial activation or demo show-up rate comes up this quarter.",
                ],
            ],
            LinkedinCampaign::PLATFORM_INSTAGRAM => [
                [
                    'step' => 1,
                    'action' => 'follow',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => '',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 24,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — put together a quick 1-page signup-to-demo & trial activation audit for {{company}}: {{asset_url}} — figured it might be helpful.',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}}, did you get a look at the {{company}} conversion teardown? Happy to share the pre-call warmup loop we use to cut demo no-shows.',
                ],
            ],
            LinkedinCampaign::PLATFORM_SKOOL => [
                [
                    'step' => 1,
                    'action' => 'dm',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — built a 1-page signup-to-demo & trial activation audit for {{company}}: {{asset_url}} — curious where most trial signups drop off right now?',
                ],
                [
                    'step' => 2,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Quick bump {{first_name}} — {{company}} conversion teardown is live at {{asset_url}}. Open to a 15-min review?',
                ],
            ],
            default => [
                [
                    'step' => 1,
                    'action' => 'connect',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hi {{first_name}}, {{personalized_opener}} — following what you are shipping at {{company}}. Would love to connect.',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 4,
                    'template_id' => null,
                    'body' => 'Thanks for connecting, {{first_name}}. I put together a quick 1-page signup-to-demo & trial activation teardown for {{company}}: {{asset_url}} — curious how your demo show-up rate has been trending?',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Quick bump {{first_name}} — the {{company}} conversion notes are here: {{asset_url}}. Happy to spend 15 mins reviewing your demo handoff live if useful.',
                ],
            ],
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function customSequenceFor(string $platform): array
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_EMAIL => [
                [
                    'step' => 1,
                    'action' => 'send_email',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'subject' => 'Quick diagnostic briefing for {{company}}',
                    'body' => "Hi {{first_name}},\n\nI put together a concise 1-page diagnostic briefing for {{company}}:\n\n{{asset_url}}\n\nNo pitch deck — keep the notes either way. Worth a 15-minute walkthrough this week?",
                ],
                [
                    'step' => 2,
                    'action' => 'send_email',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'subject' => 'Re: Quick diagnostic briefing for {{company}}',
                    'body' => "Hi {{first_name}},\n\nBumping the {{company}} briefing in case it got buried: {{asset_url}}\n\nHappy to walk through the highest-leverage fix order in 15 minutes.",
                ],
            ],
            LinkedinCampaign::PLATFORM_INSTAGRAM => [
                [
                    'step' => 1,
                    'action' => 'follow',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => '',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 24,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — put together a quick 1-page diagnostic briefing for {{company}}: {{asset_url}} — figured it might be useful.',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Quick bump {{first_name}} — did you get a chance to check the {{company}} briefing? Happy to walk through it live if helpful.',
                ],
            ],
            LinkedinCampaign::PLATFORM_SKOOL => [
                [
                    'step' => 1,
                    'action' => 'dm',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hey {{first_name}} — put together a concise 1-page diagnostic briefing for {{company}}: {{asset_url}} — curious what stands out most?',
                ],
                [
                    'step' => 2,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Quick bump {{first_name}} — keeping the {{company}} briefing live at {{asset_url}} if you want to review it together.',
                ],
            ],
            default => [
                [
                    'step' => 1,
                    'action' => 'connect',
                    'delay_hours' => 0,
                    'template_id' => null,
                    'body' => 'Hi {{first_name}}, {{personalized_opener}} — would love to connect.',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 4,
                    'template_id' => null,
                    'body' => 'Thanks for connecting, {{first_name}}. I put together a quick 1-page diagnostic briefing for {{company}}: {{asset_url}} — curious what you think?',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'template_id' => null,
                    'body' => 'Quick bump {{first_name}} — the {{company}} briefing is here: {{asset_url}}. Happy to spend 15 mins walking through it live if useful.',
                ],
            ],
        };
    }
}
