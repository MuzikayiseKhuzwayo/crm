<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\Http;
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
     * Generate (or regenerate) a single phase asset for a Lead using the exact
     * Techfusion Automata Bespoke Diagnostic Briefing card system.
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
            // AI-generated briefings render natively in the exact Techfusion Bespoke Diagnostic Briefing
            // HTML/CSS card template (matching render_asset_image.py) rather than AI-drawn raster graphics.
            unset($content['image_path']);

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

                if (is_array($aiContent) && ! empty($aiContent['sections'])) {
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
            .'Generate a crisp, institutional Techfusion Automata Bespoke Diagnostic Briefing as strict JSON matching this exact schema: '
            .'{"headline": string, "executive_summary": string, "sections": [{"tag": "P0-1"|"P0-2"|"P0-3", "title": string, "leak": string, "fix": string, "quote": string|null}], "guarantee_note": string, "next_step_cta": string}. '
            .'Provide exactly 3 sections (P0-1, P0-2, P0-3). Include a concise ready-to-paste template inside "quote" on section 1 (optional on sections 2-3). '
            .'HARD RULES: Never use the words "free", "for free", "free giveaway", "zero strings attached", or "I care". '
            .'Never fabricate metrics not present in the provided lead context.';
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
        $domain = $context['domain'] ?: 'your primary domain';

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
     * Render structured sections into the exact Techfusion Automata Bespoke Diagnostic Briefing HTML
     * matching assessments/followups/render_asset_image.py.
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
            // Backward-compatible fallback for older key_findings / action_checklist JSON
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
            $cardsHtml .= '<div class="sec-card"><div class="sec-head"><span class="sec-badge">SLA</span><h2 class="sec-title">Performance Guarantee</h2></div><div class="sec-body"><p class="sec-para">'.$inline($guarantee).'</p></div></div>';
        }

        return '<div class="sections">'.$cardsHtml.'</div>';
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
