<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachBrandVoice;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachBrandVoiceService
{
    public const MAX_GOLD_EXAMPLES = 10;

    /**
     * @return array<int, string>
     */
    public function availablePersonas(): array
    {
        return [
            LinkedinCampaign::PERSONA_DUBSTRATA,
            LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        ];
    }

    /**
     * Return all available voice profiles for a workspace (custom DB profiles + Techfusion default).
     *
     * @return array<int, array{id: string, name: string, is_custom: bool}>
     */
    public function listProfilesForWorkspace(?int $teamId = null): array
    {
        $items = [
            LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA => [
                'id' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
                'name' => 'Techfusion Automata',
                'is_custom' => false,
            ],
        ];

        if ($this->tableExists()) {
            $query = OutreachBrandVoice::withoutGlobalScope(BelongsToTeamsScope::class);
            if ($teamId === null) {
                $query->whereNull('team_id');
            } else {
                $query->where('team_id', $teamId);
            }

            foreach ($query->orderByDesc('updated_at')->get() as $record) {
                $key = (string) $record->brand_persona;
                $items[$key] = [
                    'id' => $key,
                    'name' => trim((string) ($record->display_name ?: Str::headline($key))),
                    'is_custom' => ! in_array($key, $this->availablePersonas(), true),
                ];
            }
        }

        return array_values($items);
    }

    /**
     * Delete a workspace brand voice profile record.
     */
    public function deleteProfile(string $brandPersona, ?int $teamId = null): bool
    {
        $record = $this->findRecord($this->normalizePersona($brandPersona), $teamId);
        if (! $record) {
            return false;
        }

        return (bool) $record->delete();
    }

    /**
     * Resolve the active voice profile for comment/content generation.
     * Priority: explicit persona -> workspace's latest customised Voice DNA -> WorkspaceProfile fallback -> default.
     *
     * @return array<string, mixed>
     */
    public function getActiveProfile(?int $teamId = null, ?string $preferredPersona = null, ?WorkspaceProfile $workspaceProfile = null): array
    {
        if ($preferredPersona !== null && trim($preferredPersona) !== '') {
            return $this->getProfile($preferredPersona, $teamId);
        }

        if ($this->tableExists()) {
            $query = OutreachBrandVoice::withoutGlobalScope(BelongsToTeamsScope::class);
            if ($teamId === null) {
                $query->whereNull('team_id');
            } else {
                $query->where('team_id', $teamId);
            }

            $latest = $query->orderByDesc('updated_at')->first();
            if ($latest) {
                return $this->getProfile((string) $latest->brand_persona, $teamId);
            }
        }

        if ($workspaceProfile && trim((string) ($workspaceProfile->company_name ?? '')) !== '') {
            $base = $this->defaultCustomProfile('workspace_default', (string) $workspaceProfile->company_name);
            if (! empty($workspaceProfile->business_summary)) {
                $base['positioning'] = trim((string) $workspaceProfile->business_summary);
            }

            return array_merge($base, [
                'is_customized' => false,
                'updated_at' => null,
            ]);
        }

        return $this->getProfile(LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA, $teamId);
    }

    /**
     * Return the active brand voice profile (DB override merged over canonical defaults).
     *
     * @return array<string, mixed>
     */
    public function getProfile(string $brandPersona, ?int $teamId = null): array
    {
        $persona = $this->normalizePersona($brandPersona);
        $defaults = in_array($persona, $this->availablePersonas(), true)
            ? $this->defaultProfile($persona)
            : $this->defaultCustomProfile($persona, Str::headline(str_replace('_', ' ', $persona)));

        $record = $this->findRecord($persona, $teamId);
        if (! $record) {
            return array_merge($defaults, [
                'is_customized' => false,
                'updated_at' => null,
            ]);
        }

        return [
            'brand_persona' => $persona,
            'display_name' => trim((string) ($record->display_name ?: $defaults['display_name'])),
            'positioning' => trim((string) ($record->positioning ?: $defaults['positioning'])),
            'voice_rules' => trim((string) ($record->voice_rules ?: $defaults['voice_rules'])),
            'banned_phrases' => $this->normalizeStringList($record->banned_phrases ?? $defaults['banned_phrases']),
            'ip_shield_terms' => $this->normalizeStringList($record->ip_shield_terms ?? $defaults['ip_shield_terms']),
            'gold_examples' => $this->normalizeStringList($record->gold_examples ?? $defaults['gold_examples']),
            'platform_guidelines' => array_merge(
                $defaults['platform_guidelines'],
                is_array($record->platform_guidelines) ? $record->platform_guidelines : []
            ),
            'is_customized' => true,
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultCustomProfile(string $brandPersona, string $displayName): array
    {
        return [
            'brand_persona' => $brandPersona,
            'display_name' => $displayName !== '' ? $displayName : 'Workspace Voice',
            'positioning' => '',
            'voice_rules' => implode("\n", [
                '- First-person practitioner voice ("I" / "we"), conversational, direct, and grounded in lived experience.',
                '- Short, crisp sentences. Zero corporate buzzwords, zero em-dashes, zero emojis, zero engagement bait.',
                '- Add one fresh insight, concrete example, or sharp question instead of restating the original post.',
            ]),
            'banned_phrases' => [
                'synergy',
                'game-changer',
                'paradigm',
                'cutting-edge',
                'seamless',
                'revolutionary',
                'delve',
                'unlock',
                'elevate',
                'common pain points',
                'streamline the workflow',
            ],
            'ip_shield_terms' => [],
            'gold_examples' => [],
            'platform_guidelines' => [
                LinkedinCampaign::PLATFORM_LINKEDIN => 'Concise peer conversation. Lead with a concrete observation or trade-off. Zero corporate fluff.',
                LinkedinCampaign::PLATFORM_X => 'Punchy, high-signal, under 280 chars. No hashtags or links in root replies.',
                LinkedinCampaign::PLATFORM_SKOOL => 'Helpful builder peer inside a private community. Answer directly and stay on topic.',
                LinkedinCampaign::PLATFORM_INSTAGRAM => 'Warm, natural, human tone. Zero B2B jargon.',
                LinkedinCampaign::PLATFORM_FACEBOOK => 'Conversational and practical. Zero boilerplate link blocks.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveProfile(string $brandPersona, array $data, ?int $teamId = null): array
    {
        $persona = $this->normalizePersona($brandPersona);
        $defaults = in_array($persona, $this->availablePersonas(), true)
            ? $this->defaultProfile($persona)
            : $this->defaultCustomProfile($persona, (string) ($data['display_name'] ?? Str::headline(str_replace('_', ' ', $persona))));

        if (! $this->tableExists()) {
            return array_merge($defaults, $data, ['brand_persona' => $persona, 'is_customized' => false]);
        }

        $record = $this->findRecord($persona, $teamId);

        $payload = [
            'team_id' => $teamId,
            'brand_persona' => $persona,
            'display_name' => trim((string) ($data['display_name'] ?? $defaults['display_name'])) ?: $defaults['display_name'],
            'positioning' => trim((string) ($data['positioning'] ?? $defaults['positioning'])),
            'voice_rules' => trim((string) ($data['voice_rules'] ?? $defaults['voice_rules'])),
            'banned_phrases' => $this->normalizeStringList($data['banned_phrases'] ?? $defaults['banned_phrases']),
            'ip_shield_terms' => $this->normalizeStringList($data['ip_shield_terms'] ?? $defaults['ip_shield_terms']),
            'gold_examples' => array_slice(
                $this->normalizeStringList($data['gold_examples'] ?? $defaults['gold_examples']),
                0,
                self::MAX_GOLD_EXAMPLES
            ),
            'platform_guidelines' => array_merge(
                $defaults['platform_guidelines'],
                is_array($data['platform_guidelines'] ?? null) ? $data['platform_guidelines'] : []
            ),
        ];

        if ($record) {
            $record->forceFill($payload)->save();
        } else {
            OutreachBrandVoice::withoutGlobalScope(BelongsToTeamsScope::class)->create($payload);
        }

        return $this->getProfile($persona, $teamId);
    }

    /**
     * @return array<string, mixed>
     */
    public function resetProfile(string $brandPersona, ?int $teamId = null): array
    {
        $persona = $this->normalizePersona($brandPersona);

        if ($this->tableExists()) {
            $query = OutreachBrandVoice::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('brand_persona', $persona);

            if ($teamId === null) {
                $query->whereNull('team_id');
            } else {
                $query->where('team_id', $teamId);
            }

            $query->forceDelete();
        }

        return $this->getProfile($persona, $teamId);
    }

    /**
     * Append a real, approved post to the brand's gold examples (feedback loop).
     *
     * @return array<string, mixed>
     */
    public function addGoldExample(string $brandPersona, string $example, ?int $teamId = null): array
    {
        $clean = trim($example);
        $profile = $this->getProfile($brandPersona, $teamId);

        if ($clean === '') {
            return $profile;
        }

        $examples = $profile['gold_examples'] ?? [];
        array_unshift($examples, $clean);
        $profile['gold_examples'] = array_slice(array_values(array_unique($examples)), 0, self::MAX_GOLD_EXAMPLES);

        return $this->saveProfile($brandPersona, $profile, $teamId);
    }

    /**
     * Lint generated copy against the brand's IP-shield terms, banned phrases, and orthography/platform rules.
     *
     * @param  array<string, mixed>  $profile
     * @return array{passed: bool, violations: array<int, string>, warnings: array<int, string>}
     */
    public function lintCopy(string $text, array $profile, string $platform = 'linkedin'): array
    {
        $violations = [];
        $warnings = [];
        $lower = mb_strtolower($text, 'UTF-8');

        foreach ($profile['ip_shield_terms'] ?? [] as $term) {
            $term = trim((string) $term);
            if ($term !== '' && mb_stripos($text, $term, 0, 'UTF-8') !== false) {
                $violations[] = "IP-shield term detected: \"{$term}\"";
            }
        }

        foreach ($profile['banned_phrases'] ?? [] as $phrase) {
            $phrase = trim((string) $phrase);
            if ($phrase !== '' && mb_stripos($text, $phrase, 0, 'UTF-8') !== false) {
                $violations[] = "Banned phrase detected: \"{$phrase}\"";
            }
        }

        if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text) === 1) {
            $violations[] = 'Emoji detected (strictly prohibited by brand voice).';
        }

        if (($profile['brand_persona'] ?? '') === LinkedinCampaign::PERSONA_DUBSTRATA && str_contains($text, '!')) {
            $violations[] = 'Exclamation mark detected (Dubstrata voice requires zero exclamation marks).';
        }

        if (($profile['brand_persona'] ?? '') === LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA) {
            if (preg_match('/(\*\*|###)/', $text) === 1) {
                $warnings[] = 'Raw Markdown formatting detected (strip ** and ### before publishing).';
            }

            if ($platform === LinkedinCampaign::PLATFORM_X && preg_match('#https?://#i', $text) === 1) {
                $violations[] = 'External URL in root X post (place links only in the final thread reply).';
            }
        }

        $usSpellings = [
            'optimize' => 'optimise',
            'optimizing' => 'optimising',
            'behavior' => 'behaviour',
            'analyze' => 'analyse',
            'analyzing' => 'analysing',
            'modeling' => 'modelling',
            'centralized' => 'centralised',
            'penalize' => 'penalise',
            'penalizes' => 'penalises',
            'skeptical' => 'sceptical',
        ];

        foreach ($usSpellings as $us => $uk) {
            if (preg_match('/\b'.preg_quote($us, '/').'\b/i', $lower) === 1) {
                $warnings[] = "American spelling \"{$us}\" detected (prefer British English \"{$uk}\").";
            }
        }

        return [
            'passed' => count($violations) === 0,
            'violations' => array_values(array_unique($violations)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Canonical pre-seeded brand voice profiles grounded in local project sales motions,
     * marketing skills, IP-shield standards, and empirical content telemetry.
     *
     * @return array<string, mixed>
     */
    public function defaultProfile(string $brandPersona): array
    {
        $persona = $this->normalizePersona($brandPersona);

        if ($persona === LinkedinCampaign::PERSONA_DUBSTRATA) {
            return [
                'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
                'display_name' => 'Dubstrata',
                'positioning' => implode("\n", [
                    'Dubstrata builds on-chain prediction-market microstructure and point-in-time causal feature streams for institutional systematic quants, rates/macro/futures PMs, crypto prop desks, options/vol traders, and DeFi/quant platform builders.',
                    'Core thesis: Traditional futures and perp orderbooks are anonymous, while headline Polymarket volume mixes directional conviction with flat market-making churn, CTF merge-arb, NegRisk router conversions, and Sybil wash trading. Dubstrata separates open directional carry stock from $0-inventory plumbing and benchmarks binary event strikes against live options volatility (e.g. Deribit DVOL) to turn noisy prediction books into an independently verifiable upstream leading-indicator thermometer.',
                    'Verified proof & offers: Live Polygon microstructure audits with unmasked 42-char addresses and 66-char condition_ids (e.g. Nov 28-30 FOMC Carry & Month-End BTC Binary Gamma: $845.4K open FOMC carry stock vs. $676.5K flat plumbing; BTC $57.5K binary 67.0c peak vs. 69.2% Deribit DVOL fair 1-touch before -55.5pp collapse to 11.5c; conditional Granger-Wald F = 3.72, p = 0.0259 disclosed alongside Sun 23:00Z CME open confounder).',
                    'Verified assets: https://dubstrata.com, self-serve dubstrata-quant-eval-kit (25,920 5m PIT bars, zero-lookahead walk-forward notebook), and 14-Day Mutual Evaluation Gate for qualified desks.',
                    'IP-Shield doctrine: Signal Competence, Never Transfer Capability — Verify the Output, Shield the Engine. Zero internal file paths, table names, Redis keys, proprietary constants, or retired legacy backtest stats.',
                ]),
                'voice_rules' => implode("\n", [
                    '- Uncompromising first-person builder voice ("I") and peer researcher to peer practitioner tone.',
                    '- Strict British / South African English (optimise, behaviour, programme, analyse, modelling, sceptical).',
                    '- Child-level mechanical clarity: translate quant and systems mechanics into tangible physical actions (stock vs. flow, plumbing vs. conviction, gates, thermometers).',
                    '- Respect causal humility: explicitly disclose confounders (scheduled opens, liquidity asymmetry, autocorrelation / AR(1) nulls) rather than overclaiming causation.',
                    '- Short paragraphs (1-2 sentences max), calm declarative certainty, zero emojis, zero exclamation marks, zero engagement bait.',
                    '- Max 1-2 bolded metrics or rules per LinkedIn/Skool post; zero raw markdown on X.',
                    '- Deterministic, low-friction CTA anchored only to verified assets (https://dubstrata.com or dubstrata-quant-eval-kit).',
                ]),
                'banned_phrases' => [
                    'synergy',
                    'game-changer',
                    'paradigm',
                    'cutting-edge',
                    'seamless',
                    'revolutionary',
                    'Like & Retweet',
                    'Like and Retweet',
                    'Like and share',
                    'Thoughts?',
                    'Agree?',
                    'DM me',
                    'Hope you are having a great week',
                    'Sortino 1.71',
                    '2.34% Alpha',
                    "Jensen's Alpha of 2.34%",
                ],
                'ip_shield_terms' => [
                    'core/',
                    'scripts/export_',
                    'scripts/causal_',
                    'online_feature_engine',
                    'proprietary_consensus_engine',
                    'tensor_builder',
                    'deliverable_styles',
                    'forecast_horizon_attributions',
                    'document_provenance_ledger',
                    'anomalous_orderbook_snapshots',
                    'pm:*:live',
                    'dubstrata-prod-migrated',
                    'SUPABASE',
                    'DUB-ENG-',
                    'LEAD-2026-',
                    'Workstream',
                    'Phase 2 cutover',
                    'remediated',
                    'retracted',
                    'following an independent audit',
                    'filter_cross_venue_box_arb_fills',
                    'siphon_q2_prediction_markets',
                    '[-20s, 0s]',
                    '4.5/25.0',
                    'K = 1,332',
                    'd* = 0.42',
                ],
                'gold_examples' => [
                    "Most desks discard prediction-market feeds because headline volume mixes directional conviction with flat market-making churn and merge-arb plumbing.\n\nI audited 48 hours of live Polygon FOMC books at the wallet level to separate the two.\n\nFour directional accounts held \$845.4K in open +25 bps carry into the Dec 9 decision, while \$676.5K in the same wave was flat market-making turnover carrying \$0 of open risk.\n\nHeadline volume treats both dollars as identical. A risk desk cannot.\n\nWhen you strip out flat inventory churn, on-chain prediction markets stop looking like retail noise and start behaving like an upstream event-risk thermometer.\n\nThe full 2-page microstructure note with unmasked Polygon addresses and condition IDs is live at https://dubstrata.com.",
                    "Exchange orderbooks are anonymous. You see size sweeping the book, never who is carrying directional risk versus running flat market-making inventory.\n\nOver the month-end window, Polymarket's BTC dip binary peaked at 67.0c while live 30-day Deribit DVOL (55.89%) implied 69.2% fair one-touch odds.\n\nBinary gamma was 2.2pp cheaper on-chain than in options before spot recovery and month-end theta crushed the contract -55.5pp to 11.5c.\n\nWe still treat prediction-market consensus as a fast-repricing informational thermometer rather than physical spot causation, always controlling for the Sunday 23:00Z CME open and liquidity asymmetry.\n\nIf your team runs systematic macro or crypto models, inspect the 90-day 5m point-in-time evaluation kit at https://dubstrata.com.",
                ],
                'platform_guidelines' => [
                    LinkedinCampaign::PLATFORM_LINKEDIN => 'Institutional peer breakdown (120-260 words). Open with a sharp conventional-wisdom fallacy or builder observation, present concrete verifiable mechanics, state causal humility, end with a calm invitation to inspect https://dubstrata.com or dubstrata-quant-eval-kit. Zero emojis, zero exclamation marks, max 2-3 technical hashtags only if helpful.',
                    LinkedinCampaign::PLATFORM_X => 'Sharp technical thread (root tweet <= 260 chars + 2-4 crisp follow-up thread_items). Zero emojis, zero exclamation marks, zero raw markdown. Lead with the mechanical paradox and verifiable figure.',
                    LinkedinCampaign::PLATFORM_SKOOL => 'Peer researcher breakdown with a concise technical title (<= 90 chars). Focus on verifiable methodology, statistical rigor, and a grounded technical question for builders.',
                    LinkedinCampaign::PLATFORM_INSTAGRAM => 'Concise editorial caption (80-150 words) built around one mechanical contrast and one verifiable metric. Zero emojis, zero hype.',
                    LinkedinCampaign::PLATFORM_FACEBOOK => 'Clear 3-paragraph analytical narrative (100-180 words) grounded in verifiable market mechanics. Zero boilerplate blocks.',
                ],
            ];
        }

        return [
            'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
            'display_name' => 'Techfusion Automata',
            'positioning' => implode("\n", [
                'Techfusion Automata / Techfusion Alchemy (https://techfusion-alchemy.xyz) builds custom, deterministic AI and backend workflow automation pipelines for high-growth SMEs and operations teams across South Africa (Cape Town & Johannesburg) and globally.',
                'Core capabilities: Autonomous Sales Lead Pipelines (sub-60s WhatsApp/email speed-to-lead, CRM sync), Vision OMS & Document AI Parsing (multi-page PDF purchase order and invoice table extraction with Pydantic JSON validation & relational SKU reconciliation), and Mission-Critical Integration Infrastructure (self-hosted n8n, Python/FastAPI, Supabase PostgreSQL, Redis, SHA-256 idempotency keys, exponential backoff retries, Dead-Letter Queues, and POPIA zero-AI-training compliance).',
                'Engagement models: (1) 5-Day Pilot Sprint — fixed-scope 5-business-day delivery of 1 production workflow with deterministic JSON schemas, DLQ alerting, mutual NDA, and 14-day bugfix warranty; (2) Core Pipeline Build (30-day warranty); (3) Fractional Automation Lead (capped at 3 concurrent clients).',
                'Verified proof: 2026 Global Dental Lead Response Benchmark (179 practices across 26 countries: 97.5% missed the 15-minute window, 0% instant auto-responder); Henry Cumines / UCS Global (autonomous email-to-PO n8n + LLM + SKU verification cut supplier PO reconciliation from up to 3 business days to minutes); AI Sports Sweden / Levatus i Norden AB (automated email-to-QuickBooks invoicing & CV analytics); free ROI Calculator at https://techfusion-alchemy.xyz/calculator.',
            ]),
            'voice_rules' => implode("\n", [
                '- Pragmatic first-person systems and operational automation engineer voice — zero corporate fluff, zero AI hype.',
                '- Strict British / South African English (optimise, behaviour, modelling, centralised, analyse, programme, realise, fulfil, sceptical, penalises).',
                '- Strip all raw Markdown characters (**, ###, *) from social post copy.',
                '- Lead in the first 5 words with hard ZAR (R) or USD ($) operational cost + concrete latency or volume numbers.',
                '- Use proven high-performing hook archetypes: (1) Contrast "X vs. Y" frames, (2) Pain-point / anti-hype truth hooks, (3) Specific operator economics.',
                '- Name concrete production primitives: self-hosted n8n, Supabase PostgreSQL, Pydantic JSON validation, Dead-Letter Queues (DLQ), Row-Level Security (RLS), POPIA zero-training pipelines, WhatsApp Cloud API webhooks.',
                '- Never write generic AI history trivia ("How X Built Y"), never use nameless "Nordic real estate" openers, never use emojis or engagement bait ("Like and share if you agree").',
                '- Dogfooding CTA: end with a binary operator question + keyword trigger (e.g. Comment or reply "DLQ", "SCHEMA", "INTAKE", or "SPRINT") instead of dropping cold boilerplate link blocks.',
            ]),
            'banned_phrases' => [
                'synergy',
                'game-changer',
                'paradigm',
                'cutting-edge',
                'seamless',
                'revolutionary',
                'Like and share if you agree',
                'Like & Retweet',
                'HOW THEY BUILT IT',
                'Nordic real estate',
                'Dear service executive',
                'In today\'s fast-paced world',
                'Unlock the power of AI',
            ],
            'ip_shield_terms' => [
                'SUPABASE_SERVICE_ROLE_KEY',
                'api_key=',
                'Bearer ',
            ],
            'gold_examples' => [
                "7:00 PM missed web form vs. 38-second WhatsApp booking.\n\nEvery after-hours enquiry left sitting in an inbox until 8:00 AM tomorrow is R28,000 a month walking straight to the practice down the road.\n\nIn our 2026 benchmark of 179 independent dental practices running paid ads across 26 countries, 97.5% missed the 15-minute response window and 0% had an instant WhatsApp or SMS auto-responder.\n\nFixing this does not require hiring night-shift admin staff. It takes one deterministic self-hosted n8n webhook, a Supabase PostgreSQL ledger with SHA-256 idempotency, and WhatsApp Cloud API routing with a Dead-Letter Queue so zero leads drop silently.\n\nAre your after-hours leads waiting until morning, or getting booked inside 60 seconds? Comment INTAKE and I will send you the exact production architecture.",
                "The R18,000/month lie of hiring more admin staff to fix broken operations.\n\nWhen supplier purchase orders arrive as multi-page PDFs and a team re-keys line items by hand, adding headcount just scales the copy-paste errors.\n\nWe replaced a 3-day manual email-to-PO reconciliation bottleneck with a deterministic n8n + Vision LLM + Pydantic schema validation pipeline tied directly to relational SKU checks and Dead-Letter Queue alerts.\n\nReconciliation dropped from up to 3 business days to minutes, with zero silent failures and full POPIA zero-training governance.\n\nWhich manual PDF or spreadsheet handoff is still costing your ops team hours every week? Comment DLQ for the 5-Day Pilot Sprint blueprint.",
            ],
            'platform_guidelines' => [
                LinkedinCampaign::PLATFORM_LINKEDIN => 'Pragmatic operator breakdown (110-220 words). Lead with hard ZAR/USD cost + latency/volume contrast, name real production primitives (self-hosted n8n, Supabase PostgreSQL, Pydantic validation, DLQ, POPIA), end with a binary operator question + keyword trigger (DLQ / SCHEMA / INTAKE / SPRINT). Zero emojis, zero raw markdown.',
                LinkedinCampaign::PLATFORM_X => 'High-conviction single tweet or 3-4 tweet thread. NEVER include any external URL (https://...) in the root tweet body — use a reply keyword trigger ("Reply SCHEMA or DLQ") in the root tweet and place https://techfusion-alchemy.xyz only in the final thread_items reply. Zero emojis, zero raw markdown.',
                LinkedinCampaign::PLATFORM_SKOOL => 'Builder-to-builder architecture teardown with a concrete title (<= 90 chars). Focus on failure modes, DLQ recovery, idempotency, and measurable operational ROI.',
                LinkedinCampaign::PLATFORM_INSTAGRAM => 'Punchy 9:16 Reel/Carousel caption (70-130 words) opening with hard ZAR/USD cost + latency contrast in the first 5 words, ending with a keyword DM/comment trigger (INTAKE / SCHEMA / SPRINT). Zero emojis, zero raw markdown.',
                LinkedinCampaign::PLATFORM_FACEBOOK => 'Unique, conversational 3-paragraph operational story (90-160 words) ending with a binary operator question + keyword trigger. Never repeat boilerplate link blocks or drop raw links in the main caption.',
            ],
        ];
    }

    public function normalizePersona(?string $brandPersona): string
    {
        $normalized = strtolower(trim((string) ($brandPersona ?? '')));

        if ($normalized === LinkedinCampaign::PERSONA_DUBSTRATA || str_contains($normalized, 'dubstrata')) {
            return LinkedinCampaign::PERSONA_DUBSTRATA;
        }

        if ($normalized === LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA || str_contains($normalized, 'techfusion')) {
            return LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA;
        }

        if ($normalized !== '') {
            $slug = Str::slug($normalized, '_');
            if ($slug !== '') {
                return mb_substr($slug, 0, 64, 'UTF-8');
            }
        }

        return LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA;
    }

    protected function findRecord(string $persona, ?int $teamId): ?OutreachBrandVoice
    {
        if (! $this->tableExists()) {
            return null;
        }

        $query = OutreachBrandVoice::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('brand_persona', $persona);

        if ($teamId === null) {
            $query->whereNull('team_id');
        } else {
            $query->where('team_id', $teamId);
        }

        return $query->first();
    }

    protected function tableExists(): bool
    {
        return Schema::hasTable((new OutreachBrandVoice)->getTable());
    }

    /**
     * @return array<int, string>
     */
    protected function normalizeStringList(mixed $items): array
    {
        if (is_string($items)) {
            $items = preg_split('/\r\n|\r|\n/', $items) ?: [];
        }

        if (! is_array($items)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(fn ($v) => trim((string) $v), $items),
            fn (string $v) => $v !== ''
        )));
    }
}
