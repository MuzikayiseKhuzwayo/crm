<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\Http;
use Throwable;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachAssetGeneratorService
{
    public const FORBIDDEN_PHRASES = [
        'for free',
        'free giveaway',
        'zero strings attached',
        'i care',
    ];

    public function __construct(
        private ?LeadContextCollector $contextCollector = null,
        private ?OutreachAssetBlueprintRegistry $blueprintRegistry = null,
        private ?OutreachAssetThemeResolver $themeResolver = null
    ) {
        $this->contextCollector = $contextCollector ?? new LeadContextCollector;
        $this->blueprintRegistry = $blueprintRegistry ?? new OutreachAssetBlueprintRegistry;
        $this->themeResolver = $themeResolver ?? new OutreachAssetThemeResolver;
    }

    /**
     * Generate (or regenerate) a single phase asset for a Lead using the resolved
     * Campaign Asset Blueprint and Workspace/Campaign Brand Kit.
     *
     * @param  array<string, mixed>  $options
     */
    public function generateForLead(
        Lead $lead,
        string $track,
        string $phaseKey,
        array $options = []
    ): OutreachAsset {
        $phaseMeta = OutreachAsset::phaseMeta($track, $phaseKey);
        if (! $phaseMeta) {
            throw new \InvalidArgumentException("Unknown phase_key '{$phaseKey}' for track '{$track}'.");
        }

        $campaign = $this->resolveCampaignFromOptions($options);
        $blueprintOverride = is_array($options['blueprint'] ?? null) ? $options['blueprint'] : null;
        $blueprint = $this->blueprintRegistry->resolveForCampaign($campaign, $blueprintOverride);
        $theme = $this->themeResolver->resolve($campaign, null, null, $blueprint);

        $engine = (string) ($options['engine'] ?? $this->contextCollector->inferEngine($lead));
        $brandPersona = trim((string) ($options['brand_persona'] ?? $campaign?->brand_persona ?? ''));
        $probeWebsite = (bool) ($options['probe_website'] ?? true);
        $force = (bool) ($options['force'] ?? false);

        $existing = OutreachAsset::query()
            ->where('lead_id', $lead->id)
            ->where('campaign_track', $track)
            ->where('phase_key', $phaseKey)
            ->first();

        if ($existing && $existing->isReady() && ! $force) {
            return $existing;
        }

        $context = $this->contextCollector->collect($lead, $probeWebsite);
        $company = $context['company'] ?: ($lead->title ?: 'Prospect');
        $effectiveLabel = ($blueprint !== null && $phaseKey === 'phase_0_assessment' && ! empty($blueprint['name']))
            ? (string) $blueprint['name']
            : (string) $phaseMeta['label'];
        $title = "{$company} — {$effectiveLabel}";

        $asset = $existing ?? new OutreachAsset([
            'team_id' => $lead->team_id ?? $campaign?->team_id,
            'lead_id' => $lead->id,
            'linkedin_campaign_id' => $campaign?->id ?? ($options['campaign_id'] ?? null),
            'engine' => $engine,
            'campaign_track' => $track,
            'phase_key' => $phaseKey,
            'phase_number' => (int) $phaseMeta['number'],
            'user_owner_id' => $lead->user_owner_id,
            'user_created_id' => $options['user_id'] ?? $lead->user_owner_id,
        ]);

        if ($campaign && ! $asset->linkedin_campaign_id) {
            $asset->linkedin_campaign_id = $campaign->id;
        }

        $asset->title = $title;
        $asset->engine = $engine;
        $asset->brand_persona = $brandPersona;
        $asset->status = OutreachAsset::STATUS_GENERATING;
        $asset->context_snapshot = $context;
        $asset->save();

        try {
            [$content, $source] = $this->buildStructuredContent(
                $context,
                $engine,
                $track,
                $phaseKey,
                $phaseMeta,
                $brandPersona,
                $blueprint,
                $theme
            );
            $content = $this->applyGuardrailsToContent($content, $blueprint);
            unset($content['image_path']);

            if ($blueprint !== null) {
                $content['blueprint_key'] = $blueprint['key'];
                if (! empty($blueprint['kpi_labels']) && empty($content['kpi_labels'])) {
                    $content['kpi_labels'] = $blueprint['kpi_labels'];
                }
            }

            $asset->content_json = $content;
            $asset->source = $source;
            $asset->rendered_html = $this->renderHtml($asset, $content);
            $asset->status = OutreachAsset::STATUS_READY;
            $asset->generated_at = now();
            $asset->last_error = null;
            $asset->save();
        } catch (Throwable $e) {
            $asset->status = OutreachAsset::STATUS_FAILED;
            $asset->last_error = $e->getMessage();
            $asset->save();
        }

        return $asset;
    }

    /**
     * Generate active phases in a track. When a campaign blueprint specifies active_phases
     * (e.g. ['p0_diagnostic'] or a lean mini-pack), only those phases are generated.
     *
     * @param  array<string, mixed>  $options
     * @return array<int, OutreachAsset>
     */
    public function generateTrackForLead(Lead $lead, string $track, array $options = []): array
    {
        $campaign = $this->resolveCampaignFromOptions($options);
        $blueprintOverride = is_array($options['blueprint'] ?? null) ? $options['blueprint'] : null;
        $blueprint = $this->blueprintRegistry->resolveForCampaign($campaign, $blueprintOverride);

        $phaseKeys = $blueprint !== null
            ? $this->blueprintRegistry->resolvePhaseKeys($blueprint, $track)
            : array_keys(OutreachAsset::phaseCatalogForTrack($track));

        $generated = [];
        $probeOnce = (bool) ($options['probe_website'] ?? true);

        foreach ($phaseKeys as $idx => $phaseKey) {
            $stepOptions = array_merge($options, [
                'campaign' => $campaign,
                'blueprint' => $blueprint,
                'probe_website' => $idx === 0 ? $probeOnce : false,
            ]);
            $generated[] = $this->generateForLead($lead, $track, $phaseKey, $stepOptions);
        }

        return $generated;
    }

    /**
     * Build a realistic unsaved sample OutreachAsset in memory for live pre-launch previewing
     * using the campaign's current Brand Kit and Asset Blueprint.
     *
     * @param  array<string, mixed>|null  $blueprintOverride
     */
    public function buildSampleAssetForCampaign(
        LinkedinCampaign $campaign,
        ?array $blueprintOverride = null
    ): OutreachAsset {
        $blueprint = $this->blueprintRegistry->resolveForCampaign($campaign, $blueprintOverride)
            ?? OutreachAssetBlueprintRegistry::all()[OutreachAssetBlueprintRegistry::BLUEPRINT_B2B_DIAGNOSTIC];

        $theme = $this->themeResolver->resolve($campaign, null, null, $blueprint);
        $sampleCtx = is_array($blueprint['sample_context'] ?? null) ? $blueprint['sample_context'] : [];

        $context = [
            'company' => (string) ($sampleCtx['company'] ?? 'Apex Sample Company'),
            'domain' => (string) ($sampleCtx['domain'] ?? 'example.com'),
            'contact_name' => (string) ($sampleCtx['contact_name'] ?? 'Alex Morgan'),
            'notes' => (string) ($sampleCtx['notes'] ?? ''),
        ];

        $track = OutreachAsset::TRACK_OUTREACH_7_PHASE;
        $phaseKey = $this->blueprintRegistry->resolvePhaseKeys($blueprint, $track)[0] ?? 'phase_0_assessment';
        $phaseMeta = OutreachAsset::phaseMeta($track, $phaseKey) ?? OutreachAsset::OUTREACH_PHASES['phase_0_assessment'];

        $content = $this->deterministicFallback($context, 'general', $track, $phaseKey, $phaseMeta, $blueprint, $theme);
        $content = $this->applyGuardrailsToContent($content, $blueprint);
        $content['blueprint_key'] = $blueprint['key'];
        if (! empty($blueprint['kpi_labels'])) {
            $content['kpi_labels'] = $blueprint['kpi_labels'];
        }

        $asset = new OutreachAsset([
            'external_id' => 'preview-'.($campaign->external_id ?: (string) $campaign->id),
            'team_id' => $campaign->team_id,
            'linkedin_campaign_id' => $campaign->id,
            'engine' => 'general',
            'campaign_track' => $track,
            'phase_key' => $phaseKey,
            'phase_number' => (int) ($phaseMeta['number'] ?? 0),
            'title' => $context['company'].' — '.($blueprint['name'] ?? $phaseMeta['label']),
            'slug' => 'sample-preview',
            'status' => OutreachAsset::STATUS_READY,
            'source' => OutreachAsset::SOURCE_FALLBACK,
            'brand_persona' => (string) ($campaign->brand_persona ?? ''),
            'context_snapshot' => $context,
            'content_json' => $content,
            'generated_at' => now(),
        ]);

        $asset->rendered_html = $this->renderHtml($asset, $content);

        return $asset;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @param  array<string, mixed>|null  $blueprint
     * @param  array<string, mixed>  $theme
     * @return array{0: array<string, mixed>, 1: string}
     */
    protected function buildStructuredContent(
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        string $brandPersona,
        ?array $blueprint = null,
        array $theme = []
    ): array {
        $provider = strtolower((string) config('laravel-crm.outreach_ai.provider', 'gemini'));
        $apiKey = trim((string) (config('laravel-crm.outreach_ai.api_key') ?: config('laravel-crm.agent.gemini_api_key') ?: ''));

        if ($apiKey !== '') {
            try {
                $aiContent = $provider === 'openai'
                    ? $this->callOpenAi($apiKey, $context, $engine, $track, $phaseKey, $phaseMeta, $brandPersona, $blueprint, $theme)
                    : $this->callGemini($apiKey, $context, $engine, $track, $phaseKey, $phaseMeta, $brandPersona, $blueprint, $theme);

                if (is_array($aiContent) && ! empty($aiContent['sections'])) {
                    return [$aiContent, OutreachAsset::SOURCE_AI_GENERATED];
                }
            } catch (Throwable) {
                // Fall back deterministically when external LLM provider is unavailable.
            }
        }

        return [
            $this->deterministicFallback($context, $engine, $track, $phaseKey, $phaseMeta, $blueprint, $theme),
            OutreachAsset::SOURCE_FALLBACK,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @param  array<string, mixed>|null  $blueprint
     * @param  array<string, mixed>  $theme
     * @return array<string, mixed>|null
     */
    protected function callGemini(
        string $apiKey,
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        string $brandPersona,
        ?array $blueprint = null,
        array $theme = []
    ): ?array {
        $model = trim((string) (config('laravel-crm.outreach_ai.model') ?: 'gemini-2.5-flash'));
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

        $resp = Http::timeout(25)->post($url, [
            'systemInstruction' => [
                'parts' => [['text' => $this->systemPrompt($brandPersona, $blueprint, $theme)]],
            ],
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $this->userPrompt($context, $engine, $track, $phaseKey, $phaseMeta, $blueprint)]],
            ]],
            'generationConfig' => [
                'temperature' => 0.3,
                'responseMimeType' => 'application/json',
            ],
        ]);

        if (! $resp->successful()) {
            return null;
        }

        $raw = (string) ($resp->json('candidates.0.content.parts.0.text') ?? '');

        return $this->decodeJsonObject($raw);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @param  array<string, mixed>|null  $blueprint
     * @param  array<string, mixed>  $theme
     * @return array<string, mixed>|null
     */
    protected function callOpenAi(
        string $apiKey,
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        string $brandPersona,
        ?array $blueprint = null,
        array $theme = []
    ): ?array {
        $model = trim((string) (config('laravel-crm.outreach_ai.model') ?: 'gpt-4o-mini'));

        $resp = Http::timeout(25)
            ->withToken($apiKey)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.3,
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt($brandPersona, $blueprint, $theme)],
                    ['role' => 'user', 'content' => $this->userPrompt($context, $engine, $track, $phaseKey, $phaseMeta, $blueprint)],
                ],
            ]);

        if (! $resp->successful()) {
            return null;
        }

        $raw = (string) ($resp->json('choices.0.message.content') ?? '');

        return $this->decodeJsonObject($raw);
    }

    /**
     * @param  array<string, mixed>|null  $blueprint
     * @param  array<string, mixed>  $theme
     */
    protected function systemPrompt(string $brandPersona, ?array $blueprint = null, array $theme = []): string
    {
        $brandName = trim((string) ($theme['brand_name'] ?? '')) ?: 'the sender organisation';
        $targetLabel = trim((string) ($blueprint['target_business_label'] ?? '')) ?: 'executive prospect';
        $offerAngle = trim((string) ($blueprint['offer_angle'] ?? ''));
        $banned = array_values(array_unique(array_merge(
            self::FORBIDDEN_PHRASES,
            is_array($blueprint['banned_phrases'] ?? null) ? $blueprint['banned_phrases'] : []
        )));

        $prompt = "You are a senior strategist and systems advisor at {$brandName}. "
            ."Prepare a crisp, executive Bespoke Diagnostic Briefing tailored specifically for a {$targetLabel} as strict JSON matching this exact schema: "
            .'{"headline": string, "executive_summary": string, "sections": [{"tag": "P0-1"|"P0-2"|"P0-3", "title": string, "leak": string, "fix": string, "quote": string|null}], "guarantee_note": string, "next_step_cta": string}. '
            .'Provide exactly 3 sections (P0-1, P0-2, P0-3). Include a concise ready-to-paste template inside "quote" on section 1 (optional on sections 2-3). ';

        if ($offerAngle !== '') {
            $prompt .= "Positioning angle: {$offerAngle} ";
        }

        if ($brandPersona !== '') {
            $prompt .= "Voice persona: {$brandPersona}. ";
        }

        $prompt .= 'HARD RULES: Never use any of these banned phrases: "'.implode('", "', $banned).'". '
            .'Never fabricate metrics not present in the provided lead context.';

        return $prompt;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @param  array<string, mixed>|null  $blueprint
     */
    protected function userPrompt(
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        ?array $blueprint = null
    ): string {
        $payload = [
            'engine' => $engine,
            'campaign_track' => $track,
            'phase_key' => $phaseKey,
            'phase_label' => $phaseMeta['label'],
            'phase_objective' => $phaseMeta['objective'],
            'lead_context' => $context,
        ];

        if ($blueprint !== null) {
            $payload['blueprint'] = [
                'key' => $blueprint['key'] ?? 'custom',
                'target_business_label' => $blueprint['target_business_label'] ?? null,
                'kpi_labels' => $blueprint['kpi_labels'] ?? [],
                'section_focus' => $blueprint['section_focus'] ?? [],
                'offer_angle' => $blueprint['offer_angle'] ?? null,
                'proof_points' => $blueprint['proof_points'] ?? [],
                'banned_phrases' => $blueprint['banned_phrases'] ?? [],
            ];
        }

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @param  array<string, mixed>|null  $blueprint
     * @param  array<string, mixed>  $theme
     * @return array<string, mixed>
     */
    protected function deterministicFallback(
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        ?array $blueprint = null,
        array $theme = []
    ): array {
        $company = $context['company'] ?: 'your organisation';
        $domain = $context['domain'] ?: 'your primary domain';
        $brandEmail = trim((string) ($theme['brand_email'] ?? ''));
        $brandName = trim((string) ($theme['brand_name'] ?? '')) ?: 'our team';

        $contactCta = $brandEmail !== ''
            ? "Reply directly or email {$brandEmail} to walk through the top 2 priorities in 15 minutes."
            : "Reply directly or use the booking button above to walk through the top 2 priorities with {$brandName} in 15 minutes.";

        if ($blueprint !== null && ($blueprint['key'] ?? '') === OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER) {
            return [
                'headline' => "{$blueprint['name']} — {$company}",
                'executive_summary' => "Three high-leverage Skool community retention and conversion upgrades {$company} can deploy this week to lift Member Activation, Free-to-Paid Conversion, and Monthly Churn Risk without adding founder moderation hours:",
                'kpi_labels' => $blueprint['kpi_labels'] ?? [],
                'sections' => [
                    [
                        'tag' => 'P0-1',
                        'title' => 'Automate the First-48-Hour Member Activation & Welcome DM Loop',
                        'leak' => "New members joining {$company} ({$domain}) often browse passively and stall before posting their first intro or completing Module 1, depressing 7-day Member Activation.",
                        'fix' => 'Trigger a concise Day-0 welcome DM paired with a single pinned Start-Here action that earns their first leaderboard point within 10 minutes:',
                        'quote' => "\"Welcome to {$company}! Drop a 2-line intro under the Start Here thread with your #1 goal for the next 30 days — I'll point you to the exact classroom lesson to start with.\"",
                    ],
                    [
                        'tag' => 'P0-2',
                        'title' => 'Remove Friction in the Free-to-Paid Conversion & Classroom Upgrade Path',
                        'leak' => 'High-intent members consume classroom resources without a structured upgrade bridge or DM check-in at Level 2–3, leaving Free-to-Paid Conversion well below benchmark.',
                        'fix' => 'Anchor one unlocked quick-win resource directly to a paid-tier implementation sprint and trigger a contextual DM / Leaderboard Loop invitation when a member hits Level 2 engagement.',
                        'quote' => null,
                    ],
                    [
                        'tag' => 'P0-3',
                        'title' => 'Install an Early-Warning Monthly Churn Risk & Inactivity Check-In Cadence',
                        'leak' => 'Paid members rarely announce when they disengage — by the time Monthly Churn Risk shows up on renewal day, the member has been silent for 2–3 weeks.',
                        'fix' => 'Run a weekly 14-day inactivity check-in and leaderboard momentum digest that re-engages quiet paid members with a 1-question progress prompt before billing renews.',
                        'quote' => null,
                    ],
                ],
                'guarantee_note' => (string) ($blueprint['offer_angle'] ?? 'Structured Skool activation and retention architecture deployed alongside your existing community workflows.'),
                'next_step_cta' => $contactCta,
            ];
        }

        if ($blueprint !== null && ($blueprint['key'] ?? '') === OutreachAssetBlueprintRegistry::BLUEPRINT_SAAS_GROWTH_AUDIT) {
            return [
                'headline' => "{$blueprint['name']} — {$company}",
                'executive_summary' => "Three targeted conversion upgrades {$company} can implement immediately to improve Signup-to-Demo Rate, Trial Activation Velocity, and Demo Show-Up Rate:",
                'kpi_labels' => $blueprint['kpi_labels'] ?? [],
                'sections' => [
                    [
                        'tag' => 'P0-1',
                        'title' => 'Eliminate Signup-to-Demo Routing Lag With Instant Qualification',
                        'leak' => "High-intent trial signups on {$domain} wait hours for manual SDR outreach, letting evaluation momentum cool before a live demo is booked.",
                        'fix' => 'Route qualified signups directly to an instant calendar slot with an automated context acknowledgement inside 60 seconds:',
                        'quote' => "\"Saw your team just spun up a workspace at {$company}. Here is a direct 15-minute working session link to map your exact setup live: [Booking Link].\"",
                    ],
                    [
                        'tag' => 'P0-2',
                        'title' => 'Trigger Behavior-Based Trial Activation Nudges in the First 72 Hours',
                        'leak' => 'Accounts that stall before reaching their first core workflow milestone churn out of trial without ever surfacing a blocker to your team.',
                        'fix' => 'Pair product activation milestones with concise, non-generic check-in messages that unblock setup and lift Trial Activation Velocity.',
                        'quote' => null,
                    ],
                    [
                        'tag' => 'P0-3',
                        'title' => 'Deploy a Pre-Call Warmup & Automated No-Show Recovery Loop',
                        'leak' => 'Booked demos frequently no-show or arrive cold without agreed evaluation criteria, dragging down Demo Show-Up Rate and Pipeline Attribution clarity.',
                        'fix' => 'Send a 60-second pre-call prep briefing 24 hours before the call and trigger an instant 2-click reschedule flow for missed slots.',
                        'quote' => null,
                    ],
                ],
                'guarantee_note' => (string) ($blueprint['offer_angle'] ?? 'Layered over your existing product funnel with zero engineering rewrite.'),
                'next_step_cta' => $contactCta,
            ];
        }

        if ($blueprint !== null) {
            $focus = is_array($blueprint['section_focus'] ?? null) ? array_values($blueprint['section_focus']) : [];
            $kpis = is_array($blueprint['kpi_labels'] ?? null) ? array_values($blueprint['kpi_labels']) : [];
            $proofs = is_array($blueprint['proof_points'] ?? null) ? array_values($blueprint['proof_points']) : [];
            $targetLabel = (string) ($blueprint['target_business_label'] ?? 'your team');
            $kpiSummary = $kpis !== [] ? implode(', ', $kpis) : 'conversion, response speed, and retention';

            return [
                'headline' => "{$blueprint['name']} — {$company}",
                'executive_summary' => "Three high-leverage operational priorities tailored for {$company} ({$targetLabel}) focused on {$kpiSummary}:",
                'kpi_labels' => $kpis,
                'sections' => [
                    [
                        'tag' => 'P0-1',
                        'title' => (string) ($focus[0] ?? 'Close the Primary Acquisition & Speed-to-Lead Bottleneck'),
                        'leak' => "Manual handoffs on {$domain} create avoidable response delays that erode buyer intent before your team engages.",
                        'fix' => (string) ($proofs[0] ?? 'Deploy an instant multi-channel acknowledgement with direct calendar routing inside 60 seconds.'),
                        'quote' => "\"Thank you for reaching out to {$company}. We are reviewing your request now — grab the earliest 15-minute slot directly here: [Booking Link].\"",
                    ],
                    [
                        'tag' => 'P0-2',
                        'title' => (string) ($focus[1] ?? 'Audit Conversion, Deliverability & Attribution Hygiene'),
                        'leak' => "Unmonitored funnel drop-offs and unverified DNS/tracking signals on {$domain} hide where qualified prospects stall.",
                        'fix' => (string) ($proofs[1] ?? 'Verify end-to-end inbox deliverability, tracking attribution, and form-to-CRM routing with a live test enquiry.'),
                        'quote' => null,
                    ],
                    [
                        'tag' => 'P0-3',
                        'title' => (string) ($focus[2] ?? 'Automate Multi-Touch Recovery & Retention Follow-Up'),
                        'leak' => 'Warm prospects who get distracted after Touch 1 rarely receive structured follow-up, leaking recoverable pipeline every week.',
                        'fix' => (string) ($proofs[2] ?? 'Route unbooked enquiries into a concise Day 0 / Day 3 / Day 7 recovery sequence that hands warm replies directly to your team.'),
                        'quote' => null,
                    ],
                ],
                'guarantee_note' => (string) ($blueprint['offer_angle'] ?? 'Practical systems architecture deployed cleanly alongside your existing tools.'),
                'next_step_cta' => $contactCta,
            ];
        }

        $guarantee = match ($engine) {
            'dental' => 'Written performance guarantee: at least +10% booked consultations and qualified leads within 30 days or 100% of your money back.',
            'property' => 'Sub-60-second multi-language WhatsApp & web-form triage deployed alongside your existing CRM without disrupting live Meta ad campaigns.',
            default => 'Written 90-day relative-multiple guarantee: if our systems do not 2x your locked baseline qualified booking or capture rate after 90 days, you receive 100% of your money back.',
        };

        $cta = $track === OutreachAsset::TRACK_PRE_MEETING_WARMUP
            ? 'Bring your trailing 60-day monthly lead volume and average client value to our working session so we can lock your baseline live.'
            : $contactCta;

        return [
            'headline' => "{$phaseMeta['label']} — {$company}",
            'executive_summary' => "Three high-leverage operational fixes {$company} can deploy immediately without changing ad spend or replacing existing software:",
            'sections' => [
                [
                    'tag' => 'P0-1',
                    'title' => 'Turn On a 30-Second Multi-Channel Auto-Acknowledgement With Direct Booking / WhatsApp Routing (3 min)',
                    'leak' => "Manual lead triage outside office hours leaves warm prospects waiting hours on {$domain}, allowing competitors to capture high-intent buyers first.",
                    'fix' => 'Configure an instant auto-reply on your primary enquiry inbox and Meta Lead Forms that confirms receipt in under 30 seconds and drops a direct booking or WhatsApp link:',
                    'quote' => "\"Thank you for reaching out to {$company}. A specialist is reviewing your request and will reply personally shortly. To lock the earliest slot right now, use our direct link here: [Booking / WhatsApp Link].\"",
                ],
                [
                    'tag' => 'P0-2',
                    'title' => 'Run a 2-Minute Inbox Deliverability, DNS & Attribution Check (2 min)',
                    'leak' => "Unverified DMARC/SPF records or unmonitored shared aliases on {$domain} silently route automated replies to spam and break conversion feedback loops.",
                    'fix' => 'Send a live test enquiry from an external Gmail account through every web form and active ad CTA, confirming mobile advisor alert delivery and GA4 / Meta Pixel event firing.',
                    'quote' => null,
                ],
                [
                    'tag' => 'P0-3',
                    'title' => 'Deploy a Deterministic Day 0 / Day 3 / Day 7 Recovery Cadence (5 min)',
                    'leak' => '60-70% of paid-ad enquiries get distracted before booking a consultation or viewing, and almost no team follows up consistently past Touch 1.',
                    'fix' => 'Route every unbooked enquiry into an automated 7-day multi-channel follow-up sequence that answers core FAQs, captures budget/timeline intent, and hands warm replies straight to your team.',
                    'quote' => null,
                ],
            ],
            'guarantee_note' => $guarantee,
            'next_step_cta' => $cta,
        ];
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>|null  $blueprint
     * @return array<string, mixed>
     */
    protected function applyGuardrailsToContent(array $content, ?array $blueprint = null): array
    {
        $extraBanned = is_array($blueprint['banned_phrases'] ?? null) ? $blueprint['banned_phrases'] : [];

        $sanitize = function (string $text) use ($extraBanned): string {
            $text = preg_replace('/\bfor free\b/i', 'at no charge', $text) ?? $text;
            $text = preg_replace('/\bfree giveaway\b/i', 'briefing pack', $text) ?? $text;
            $text = preg_replace('/\bzero strings attached\b/i', 'with no obligation', $text) ?? $text;
            $text = preg_replace('/\bfeel free to\b/i', 'reach out anytime to', $text) ?? $text;
            $text = preg_replace('/\bI care\b/i', 'we focus on execution', $text) ?? $text;

            foreach ($extraBanned as $phrase) {
                $cleanPhrase = trim((string) $phrase);
                if ($cleanPhrase === '' || in_array(strtolower($cleanPhrase), self::FORBIDDEN_PHRASES, true)) {
                    continue;
                }
                $pattern = '/\b'.preg_quote($cleanPhrase, '/').'\b/i';
                $text = preg_replace($pattern, '', $text) ?? $text;
            }

            $text = preg_replace('/\s{2,}/', ' ', $text) ?? $text;

            return trim($text);
        };

        $walk = function (mixed $node) use (&$walk, $sanitize): mixed {
            if (is_string($node)) {
                return $sanitize($node);
            }
            if (is_array($node)) {
                $out = [];
                foreach ($node as $k => $v) {
                    $out[$k] = $walk($v);
                }

                return $out;
            }

            return $node;
        };

        return $walk($content);
    }

    /**
     * Render structured sections into themed Diagnostic Briefing HTML.
     *
     * @param  array<string, mixed>  $content
     */
    public function renderHtml(OutreachAsset $asset, array $content): string
    {
        $e = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $inline = function (string $s) use ($e): string {
            $escaped = $e($s);

            return (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $escaped);
        };

        $isP0 = $asset->phase_number <= 1 || $asset->campaign_track === OutreachAsset::TRACK_PRE_MEETING_WARMUP;
        $badgeCls = $isP0 ? 'sec-badge p0' : 'sec-badge';

        $kpiHtml = '';
        $kpiLabels = is_array($content['kpi_labels'] ?? null) ? $content['kpi_labels'] : [];
        if ($kpiLabels !== []) {
            $chips = '';
            foreach (array_slice($kpiLabels, 0, 6) as $kpi) {
                $label = trim((string) $kpi);
                if ($label !== '') {
                    $chips .= '<span class="kpi-chip">'.$e($label).'</span>';
                }
            }
            if ($chips !== '') {
                $kpiHtml = '<div class="kpi-strip" aria-label="Focus KPIs">'.$chips.'</div>';
            }
        }

        $cardsHtml = '';
        $sections = is_array($content['sections'] ?? null) ? $content['sections'] : [];

        foreach ($sections as $idx => $sec) {
            if (! is_array($sec)) {
                continue;
            }
            $tag = (string) ($sec['tag'] ?? ($isP0 ? 'P0-'.($idx + 1) : sprintf('%02d', $idx + 1)));
            $title = (string) ($sec['title'] ?? 'Priority Item');
            $leak = trim((string) ($sec['leak'] ?? ''));
            $fix = trim((string) ($sec['fix'] ?? ''));
            $quote = trim((string) ($sec['quote'] ?? ''));

            $body = '';
            if ($leak !== '') {
                $body .= '<div class="bul-row"><span class="bul-mark">&rsaquo;</span><div class="chk-text"><strong>The leak:</strong> '.$inline($leak).'</div></div>';
            }
            if ($fix !== '') {
                $body .= '<div class="bul-row"><span class="bul-mark">&rsaquo;</span><div class="chk-text"><strong>The fix:</strong> '.$inline($fix).'</div></div>';
            }
            if ($quote !== '') {
                $body .= '<div class="quote-box">'.$inline($quote).'</div>';
            }

            $cardsHtml .= '<div class="sec-card">'
                .'<div class="sec-head">'
                .'<span class="'.$badgeCls.'">'.$e($tag).'</span>'
                .'<h2 class="sec-title">'.$inline($title).'</h2>'
                .'</div>'
                .'<div class="sec-body">'.$body.'</div>'
                .'</div>';
        }

        if ($cardsHtml === '') {
            $findings = is_array($content['key_findings'] ?? null) ? $content['key_findings'] : [];
            $actions = is_array($content['action_checklist'] ?? null) ? $content['action_checklist'] : [];
            $rows = '';
            foreach ($findings as $f) {
                $rows .= '<div class="bul-row"><span class="bul-mark">&rsaquo;</span><div class="chk-text">'.$inline((string) $f).'</div></div>';
            }
            $actRows = '';
            foreach ($actions as $a) {
                $actRows .= '<div class="bul-row"><span class="bul-mark">&rsaquo;</span><div class="chk-text">'.$inline((string) $a).'</div></div>';
            }
            if ($rows !== '') {
                $cardsHtml .= '<div class="sec-card"><div class="sec-head"><span class="'.$badgeCls.'">P0-1</span><h2 class="sec-title">Verified Diagnostic Findings</h2></div><div class="sec-body">'.$rows.'</div></div>';
            }
            if ($actRows !== '') {
                $cardsHtml .= '<div class="sec-card"><div class="sec-head"><span class="'.$badgeCls.'">P0-2</span><h2 class="sec-title">Immediate Action Order</h2></div><div class="sec-body">'.$actRows.'</div></div>';
            }
        }

        $guarantee = trim((string) ($content['guarantee_note'] ?? ''));
        if ($guarantee !== '') {
            $cardsHtml .= '<div class="sec-card"><div class="sec-head"><span class="sec-badge">SLA</span><h2 class="sec-title">Execution &amp; Value Framing</h2></div><div class="sec-body"><p class="sec-para">'.$inline($guarantee).'</p></div></div>';
        }

        return $kpiHtml.'<div class="sections">'.$cardsHtml.'</div>';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function resolveCampaignFromOptions(array $options): ?LinkedinCampaign
    {
        if (($options['campaign'] ?? null) instanceof LinkedinCampaign) {
            return $options['campaign'];
        }

        $campaignId = $options['campaign_id'] ?? null;
        if ($campaignId === null || $campaignId === '') {
            return null;
        }

        try {
            $query = LinkedinCampaign::query()->withoutGlobalScope(BelongsToTeamsScope::class);
            if (is_numeric($campaignId)) {
                return $query->where('id', (int) $campaignId)->first();
            }

            return $query->where('external_id', (string) $campaignId)->first();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function decodeJsonObject(string $raw): ?array
    {
        $trimmed = trim($raw);
        $trimmed = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $trimmed) ?? $trimmed;
        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }
}
