<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachAsset;

class OutreachAssetGeneratorService
{
    public const FORBIDDEN_PHRASES = [
        'for free',
        'free giveaway',
        'zero strings attached',
        'i care',
    ];

    public function __construct(private ?LeadContextCollector $contextCollector = null)
    {
        $this->contextCollector = $contextCollector ?? new LeadContextCollector;
    }

    /**
     * Generate (or regenerate) a single phase asset for a Lead.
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

        $engine = (string) ($options['engine'] ?? $this->contextCollector->inferEngine($lead));
        $brandPersona = (string) ($options['brand_persona'] ?? LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA);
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
        $title = "{$company} — {$phaseMeta['label']}";

        $asset = $existing ?? new OutreachAsset([
            'team_id' => $lead->team_id,
            'lead_id' => $lead->id,
            'linkedin_campaign_id' => $options['campaign_id'] ?? null,
            'engine' => $engine,
            'campaign_track' => $track,
            'phase_key' => $phaseKey,
            'phase_number' => (int) $phaseMeta['number'],
            'user_owner_id' => $lead->user_owner_id,
            'user_created_id' => $options['user_id'] ?? $lead->user_owner_id,
        ]);

        $asset->title = $title;
        $asset->engine = $engine;
        $asset->brand_persona = $brandPersona;
        $asset->status = OutreachAsset::STATUS_GENERATING;
        $asset->context_snapshot = $context;
        $asset->save();

        try {
            [$content, $source] = $this->buildStructuredContent($context, $engine, $track, $phaseKey, $phaseMeta, $brandPersona);
            $content = $this->applyGuardrailsToContent($content);

            $generateVisual = (bool) ($options['generate_visual'] ?? true);
            if ($generateVisual) {
                $imagePath = $this->generateBrandedVisual($asset, $content, $context, $engine, $phaseMeta, $brandPersona);
                if ($imagePath !== null) {
                    $content['image_path'] = $imagePath;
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
     * Generate all phases in a track (e.g. full 7-phase outreach pack or 5-touch pre-meeting warmup pack).
     *
     * @param  array<string, mixed>  $options
     * @return array<int, OutreachAsset>
     */
    public function generateTrackForLead(Lead $lead, string $track, array $options = []): array
    {
        $catalog = OutreachAsset::phaseCatalogForTrack($track);
        $generated = [];

        // Probe website once on the first phase, reuse CRM context on subsequent phases.
        $probeOnce = (bool) ($options['probe_website'] ?? true);
        foreach (array_keys($catalog) as $idx => $phaseKey) {
            $stepOptions = array_merge($options, [
                'probe_website' => $idx === 0 ? $probeOnce : false,
            ]);
            $generated[] = $this->generateForLead($lead, $track, $phaseKey, $stepOptions);
        }

        return $generated;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @return array{0: array<string, mixed>, 1: string}
     */
    protected function buildStructuredContent(
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        string $brandPersona
    ): array {
        $provider = strtolower((string) config('laravel-crm.outreach_ai.provider', 'gemini'));
        $apiKey = trim((string) (config('laravel-crm.outreach_ai.api_key') ?: config('laravel-crm.agent.gemini_api_key') ?: ''));

        if ($apiKey !== '') {
            try {
                $aiContent = $provider === 'openai'
                    ? $this->callOpenAi($apiKey, $context, $engine, $track, $phaseKey, $phaseMeta, $brandPersona)
                    : $this->callGemini($apiKey, $context, $engine, $track, $phaseKey, $phaseMeta, $brandPersona);

                if (is_array($aiContent) && ! empty($aiContent['executive_summary'])) {
                    return [$aiContent, OutreachAsset::SOURCE_AI_GENERATED];
                }
            } catch (Throwable) {
                // Fall back deterministically when external LLM provider is unavailable.
            }
        }

        return [$this->deterministicFallback($context, $engine, $track, $phaseKey, $phaseMeta), OutreachAsset::SOURCE_FALLBACK];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @return array<string, mixed>|null
     */
    protected function callGemini(
        string $apiKey,
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        string $brandPersona
    ): ?array {
        $model = trim((string) (config('laravel-crm.outreach_ai.model') ?: 'gemini-2.5-flash'));
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

        $resp = Http::timeout(25)->post($url, [
            'systemInstruction' => [
                'parts' => [['text' => $this->systemPrompt($brandPersona)]],
            ],
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $this->userPrompt($context, $engine, $track, $phaseKey, $phaseMeta)]],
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
     * @return array<string, mixed>|null
     */
    protected function callOpenAi(
        string $apiKey,
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta,
        string $brandPersona
    ): ?array {
        $model = trim((string) (config('laravel-crm.outreach_ai.model') ?: 'gpt-4o-mini'));

        $resp = Http::timeout(25)
            ->withToken($apiKey)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.3,
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt($brandPersona)],
                    ['role' => 'user', 'content' => $this->userPrompt($context, $engine, $track, $phaseKey, $phaseMeta)],
                ],
            ]);

        if (! $resp->successful()) {
            return null;
        }

        $raw = (string) ($resp->json('choices.0.message.content') ?? '');

        return $this->decodeJsonObject($raw);
    }

    protected function systemPrompt(string $brandPersona): string
    {
        return "You are a senior systems architect at Techfusion Automata (Pty) Ltd (persona: {$brandPersona}). "
            .'Generate concise, diagnostic-led, peer-level B2B briefing content as strict JSON with keys: '
            .'"headline" (string), "executive_summary" (string), "key_findings" (array of 3-5 short strings), '
            .'"action_checklist" (array of 3-5 concrete steps), "guarantee_note" (string), and "next_step_cta" (string). '
            .'HARD RULES: Never use the words "free", "for free", "free giveaway", "zero strings attached", or "I care". '
            .'Never fabricate metrics not present in the provided lead context. Anchor guarantees strictly to a verifiable baseline multiple.';
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     */
    protected function userPrompt(array $context, string $engine, string $track, string $phaseKey, array $phaseMeta): string
    {
        return json_encode([
            'engine' => $engine,
            'campaign_track' => $track,
            'phase_key' => $phaseKey,
            'phase_label' => $phaseMeta['label'],
            'phase_objective' => $phaseMeta['objective'],
            'lead_context' => $context,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     * @return array<string, mixed>
     */
    protected function deterministicFallback(
        array $context,
        string $engine,
        string $track,
        string $phaseKey,
        array $phaseMeta
    ): array {
        $company = $context['company'] ?: 'your organisation';
        $osint = is_array($context['osint'] ?? null) ? $context['osint'] : [];

        $findings = [];
        if (! empty($context['lead_description'])) {
            $findings[] = 'Verified baseline context: '.mb_substr((string) $context['lead_description'], 0, 220);
        }
        if (array_key_exists('has_meta_pixel', $osint) && $osint['has_meta_pixel'] === false) {
            $findings[] = 'No Meta Pixel detected on the primary landing page — paid retargeting and conversion feedback loops are uninstrumented.';
        }
        if (array_key_exists('has_ga4', $osint) && $osint['has_ga4'] === false) {
            $findings[] = 'No GA4 / GTM telemetry tag detected on the main site, leaving funnel drop-offs unmeasured.';
        }
        if (array_key_exists('dns_has_dmarc', $osint) && $osint['dns_has_dmarc'] === false) {
            $findings[] = 'Missing DMARC DNS record on '.($context['domain'] ?: 'primary domain').' increases spam-folder risk on automated follow-ups.';
        }
        if (count($findings) < 3) {
            $findings[] = 'Manual lead triage outside business hours creates response-time leakage on high-intent enquiries.';
            $findings[] = 'Multi-step follow-up sequences beyond Day 1 are typically unautomated, leaving 60-70% of warm prospects unworked.';
        }

        $guarantee = match ($engine) {
            'dental' => 'Written performance guarantee: at least +10% booked consultations and qualified leads within 30 days or 100% of your money back.',
            'property' => 'Sub-60-second multi-language WhatsApp & web-form triage deployed alongside your existing CRM without disrupting live Meta ad campaigns.',
            default => 'Written 90-day relative-multiple guarantee: if our systems do not 2x your locked baseline qualified booking or capture rate after 90 days, you receive 100% of your money back.',
        };

        $cta = $track === OutreachAsset::TRACK_PRE_MEETING_WARMUP
            ? 'Bring your trailing 60-day monthly lead volume and average client value to our working session so we can lock your baseline live.'
            : 'Reply directly or email muzikhuzwayo@techfusion-ventures.xyz to walk through the top 2 priorities in 15 minutes.';

        return [
            'headline' => "{$phaseMeta['label']} — {$company}",
            'executive_summary' => "Prepared for {$company} ({$engine} motion — {$phaseMeta['label']}). {$phaseMeta['objective']}",
            'key_findings' => array_slice($findings, 0, 5),
            'action_checklist' => [
                'Verify instant (< 60s) acknowledgement and direct booking/WhatsApp routing on all paid and organic entry points.',
                'Instrument DNS (SPF/DKIM/DMARC) and conversion pixels (GA4 + Meta CAPI) so every enquiry is attributed end-to-end.',
                'Deploy a deterministic 7-day multi-channel recovery cadence so warm prospects never stall after Touch 1.',
            ],
            'guarantee_note' => $guarantee,
            'next_step_cta' => $cta,
        ];
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function applyGuardrailsToContent(array $content): array
    {
        $sanitize = function (string $text): string {
            $text = preg_replace('/\bfor free\b/i', 'at no charge', $text) ?? $text;
            $text = preg_replace('/\bfree giveaway\b/i', 'briefing pack', $text) ?? $text;
            $text = preg_replace('/\bzero strings attached\b/i', 'with no obligation', $text) ?? $text;
            $text = preg_replace('/\bfeel free to\b/i', 'reach out anytime to', $text) ?? $text;
            $text = preg_replace('/\bfree\b/i', 'complimentary', $text) ?? $text;
            $text = preg_replace('/\bI care\b/i', 'we focus on execution', $text) ?? $text;

            return trim($text);
        };

        foreach ($content as $k => $v) {
            if (is_string($v)) {
                $content[$k] = $sanitize($v);
            } elseif (is_array($v)) {
                $content[$k] = array_map(fn ($item) => is_string($item) ? $sanitize($item) : $item, $v);
            }
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $content
     */
    public function renderHtml(OutreachAsset $asset, array $content): string
    {
        $e = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $findingsHtml = '';
        foreach (($content['key_findings'] ?? []) as $item) {
            $findingsHtml .= '<li>'.$e((string) $item).'</li>';
        }
        $checklistHtml = '';
        foreach (($content['action_checklist'] ?? []) as $item) {
            $checklistHtml .= '<li>'.$e((string) $item).'</li>';
        }

        return '<article class="tf-asset">'
            .'<h1>'.$e((string) ($content['headline'] ?? $asset->title)).'</h1>'
            .'<p class="summary">'.$e((string) ($content['executive_summary'] ?? '')).'</p>'
            .'<h2>Verified Findings</h2><ul>'.$findingsHtml.'</ul>'
            .'<h2>Immediate Action Checklist</h2><ol>'.$checklistHtml.'</ol>'
            .'<div class="guarantee"><strong>Performance Guarantee:</strong> '.$e((string) ($content['guarantee_note'] ?? '')).'</div>'
            .'<p class="cta">'.$e((string) ($content['next_step_cta'] ?? '')).'</p>'
            .'</article>';
    }

    /**
     * Generate a branded Techfusion Automata executive visual (Gemini PNG primary, branded SVG fallback)
     * so every AI-generated asset renders with visual branding matching local themed assets.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     */
    protected function generateBrandedVisual(
        OutreachAsset $asset,
        array $content,
        array $context,
        string $engine,
        array $phaseMeta,
        string $brandPersona
    ): ?string {
        $dir = storage_path('app/outreach-assets/'.strtolower($engine));
        File::ensureDirectoryExists($dir);

        $slugBase = Str::slug(Str::limit(($context['company'] ?: 'prospect').'-'.$asset->phase_key, 70, ''));
        $apiKey = trim((string) (config('laravel-crm.outreach_ai.api_key') ?: config('laravel-crm.agent.gemini_api_key') ?: ''));

        if ($apiKey !== '') {
            try {
                $pngBytes = $this->callGeminiImage($apiKey, $content, $context, $engine, $phaseMeta, $brandPersona);
                if ($pngBytes !== null && strlen($pngBytes) > 1000) {
                    $filename = $slugBase.'-'.Str::random(6).'.png';
                    File::put($dir.'/'.$filename, $pngBytes);

                    return 'outreach-assets/'.strtolower($engine).'/'.$filename;
                }
            } catch (Throwable) {
                // Fall back to deterministic branded SVG visual.
            }
        }

        $svg = $this->buildBrandedSvgCard($content, $context, $engine, $phaseMeta);
        $filename = $slugBase.'-'.Str::random(6).'.svg';
        File::put($dir.'/'.$filename, $svg);

        return 'outreach-assets/'.strtolower($engine).'/'.$filename;
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     */
    protected function callGeminiImage(
        string $apiKey,
        array $content,
        array $context,
        string $engine,
        array $phaseMeta,
        string $brandPersona
    ): ?string {
        $imageModel = trim((string) (config('laravel-crm.outreach_ai.image_model') ?: 'gemini-2.5-flash-image'));
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$imageModel}:generateContent?key={$apiKey}";

        $company = $context['company'] ?: 'Prospect';
        $findings = array_slice((array) ($content['key_findings'] ?? []), 0, 3);
        $actions = array_slice((array) ($content['action_checklist'] ?? []), 0, 3);

        $prompt = "Design a crisp, high-contrast executive one-page infographic briefing card (16:10 landscape, dark obsidian #090D16 background, slate #121A2B elevated cards with subtle 1px #1F2D46 borders, electric teal #05B3A9 accents, crisp white sans-serif typography, institutional Techfusion Automata (Pty) Ltd header badge).\n"
            ."Include ONLY this exact legible text, cleanly laid out in structured cards with zero spelling errors and no watermarks:\n"
            ."HEADER: TECHFUSION AUTOMATA | EXECUTIVE BRIEFING ({$engine})\n"
            ."TITLE: {$phaseMeta['label']} — {$company}\n"
            .'SUBTITLE: '.Str::limit((string) ($content['executive_summary'] ?? ''), 140)."\n"
            ."LEFT COLUMN (VERIFIED FINDINGS):\n- ".implode("\n- ", array_map(fn ($f) => Str::limit((string) $f, 95), $findings))."\n"
            ."RIGHT COLUMN (IMMEDIATE ACTION PLAN):\n1. ".implode("\n2. ", array_map(fn ($a) => Str::limit((string) $a, 95), $actions))."\n"
            .'FOOTER GUARANTEE BAR: '.Str::limit((string) ($content['guarantee_note'] ?? ''), 120);

        $resp = Http::timeout(45)->post($url, [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $prompt]],
            ]],
            'generationConfig' => [
                'responseModalities' => ['IMAGE'],
            ],
        ]);

        if (! $resp->successful()) {
            return null;
        }

        $parts = $resp->json('candidates.0.content.parts') ?? [];
        foreach ($parts as $part) {
            $b64 = $part['inlineData']['data'] ?? $part['inline_data']['data'] ?? null;
            if (is_string($b64) && $b64 !== '') {
                $decoded = base64_decode($b64, true);
                if ($decoded !== false) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    /**
     * Deterministic branded Techfusion Automata obsidian-and-teal SVG executive card fallback.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $phaseMeta
     */
    protected function buildBrandedSvgCard(array $content, array $context, string $engine, array $phaseMeta): string
    {
        $esc = fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $company = Str::limit((string) ($context['company'] ?: 'Prospect'), 58);
        $phaseLabel = Str::limit((string) ($phaseMeta['label'] ?? 'Executive Briefing'), 64);
        $summary = Str::limit((string) ($content['executive_summary'] ?? ''), 135);
        $guarantee = Str::limit((string) ($content['guarantee_note'] ?? ''), 125);

        $findings = array_slice((array) ($content['key_findings'] ?? []), 0, 3);
        $actions = array_slice((array) ($content['action_checklist'] ?? []), 0, 3);

        $findingNodes = '';
        foreach ($findings as $i => $f) {
            $y = 310 + ($i * 92);
            $lines = explode("\n", wordwrap(Str::limit((string) $f, 115), 48, "\n"));
            $t1 = $esc($lines[0] ?? '');
            $t2 = $esc($lines[1] ?? '');
            $findingNodes .= '<rect x="64" y="'.($y - 26).'" width="510" height="76" rx="10" fill="#131C2E" stroke="#22324F" stroke-width="1"/>'
                .'<circle cx="90" cy="'.($y + 4).'" r="10" fill="#05B3A9"/>'
                .'<text x="90" y="'.($y + 8).'" text-anchor="middle" fill="#09101A" font-size="11" font-weight="700">'.($i + 1).'</text>'
                .'<text x="112" y="'.$y.'" fill="#F1F5F9" font-size="14" font-weight="600">'.$t1.'</text>'
                .'<text x="112" y="'.($y + 22).'" fill="#94A3B8" font-size="13">'.$t2.'</text>';
        }

        $actionNodes = '';
        foreach ($actions as $i => $a) {
            $y = 310 + ($i * 92);
            $lines = explode("\n", wordwrap(Str::limit((string) $a, 115), 48, "\n"));
            $t1 = $esc($lines[0] ?? '');
            $t2 = $esc($lines[1] ?? '');
            $actionNodes .= '<rect x="626" y="'.($y - 26).'" width="510" height="76" rx="10" fill="#131C2E" stroke="#22324F" stroke-width="1"/>'
                .'<rect x="646" y="'.($y - 6).'" width="22" height="22" rx="6" fill="#0E3B3A" stroke="#05B3A9" stroke-width="1"/>'
                .'<text x="657" y="'.($y + 9).'" text-anchor="middle" fill="#5EEAD4" font-size="11" font-weight="700">'.($i + 1).'</text>'
                .'<text x="682" y="'.$y.'" fill="#F1F5F9" font-size="14" font-weight="600">'.$t1.'</text>'
                .'<text x="682" y="'.($y + 22).'" fill="#94A3B8" font-size="13">'.$t2.'</text>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="760" viewBox="0 0 1200 760">'
            .'<defs><linearGradient id="accent" x1="0" y1="0" x2="1" y2="0"><stop offset="0%" stop-color="#05B3A9"/><stop offset="100%" stop-color="#38BDF8"/></linearGradient></defs>'
            .'<rect width="1200" height="760" fill="#090D16"/>'
            .'<rect x="0" y="0" width="1200" height="6" fill="url(#accent)"/>'
            .'<rect x="64" y="42" width="290" height="30" rx="15" fill="#0D2A2E" stroke="#05B3A9" stroke-width="1"/>'
            .'<text x="209" y="61" text-anchor="middle" fill="#5EEAD4" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="12" font-weight="700" letter-spacing="1.4">TECHFUSION AUTOMATA · '.strtoupper($esc($engine)).'</text>'
            .'<text x="64" y="122" fill="#F8FAFC" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="30" font-weight="700">'.$esc($phaseLabel).'</text>'
            .'<text x="64" y="158" fill="#5EEAD4" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="20" font-weight="600">Prepared for '.$esc($company).'</text>'
            .'<text x="64" y="192" fill="#94A3B8" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="14">'.$esc($summary).'</text>'
            .'<line x1="64" y1="220" x2="1136" y2="220" stroke="#1E293B" stroke-width="1"/>'
            .'<text x="64" y="260" fill="#5EEAD4" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="13" font-weight="700" letter-spacing="1.2">VERIFIED FINDINGS</text>'
            .'<text x="626" y="260" fill="#5EEAD4" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="13" font-weight="700" letter-spacing="1.2">IMMEDIATE ACTION PLAN</text>'
            .$findingNodes
            .$actionNodes
            .'<rect x="64" y="600" width="1072" height="74" rx="12" fill="#0D2026" stroke="#05B3A9" stroke-width="1"/>'
            .'<text x="88" y="628" fill="#5EEAD4" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="12" font-weight="700" letter-spacing="1">WRITTEN PERFORMANCE GUARANTEE</text>'
            .'<text x="88" y="654" fill="#F1F5F9" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="14" font-weight="600">'.$esc($guarantee).'</text>'
            .'<text x="64" y="722" fill="#64748B" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="12">Techfusion Automata (Pty) Ltd · muzikhuzwayo@techfusion-ventures.xyz</text>'
            .'<text x="1136" y="722" text-anchor="end" fill="#64748B" font-family="Inter,Segoe UI,Arial,sans-serif" font-size="12">crm.techfusion-alchemy.xyz</text>'
            .'</svg>';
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
