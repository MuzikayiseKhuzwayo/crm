<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;

class OutreachPostBulkDrafterService
{
    public const MAX_BATCH_COUNT = 10;

    protected OutreachLlmClient $llmClient;

    protected OutreachBrandVoiceService $brandVoiceService;

    public function __construct(
        ?OutreachLlmClient $llmClient = null,
        ?OutreachBrandVoiceService $brandVoiceService = null
    ) {
        $this->llmClient = $llmClient ?? new OutreachLlmClient;
        $this->brandVoiceService = $brandVoiceService ?? new OutreachBrandVoiceService;
    }

    /**
     * Mine recent inbound conversations and approved operator replies for a brand persona,
     * stripping all prospect PII before anything is passed to an LLM.
     *
     * @param  array<int, string>|null  $intents
     * @return array{
     *   signals: array<int, array{source: string, intent: string, platform: string, text: string, occurred_at: string|null}>,
     *   approved_voice_samples: array<int, string>,
     *   counts: array{reply_drafts: int, inbound_messages: int, voice_samples: int}
     * }
     */
    public function gatherConversationSignals(
        string $brandPersona,
        int $days = 30,
        ?array $intents = null,
        int $limit = 25,
        ?int $teamId = null
    ): array {
        $persona = $this->brandVoiceService->normalizePersona($brandPersona);
        $days = max(1, min(365, $days));
        $limit = max(1, min(60, $limit));
        $since = now()->subDays($days);

        $activeIntents = $intents && count($intents) > 0
            ? array_values(array_intersect($intents, OutreachReplyDraft::INTENTS))
            : [
                OutreachReplyDraft::INTENT_QUESTION,
                OutreachReplyDraft::INTENT_OBJECTION,
                OutreachReplyDraft::INTENT_INTERESTED,
                OutreachReplyDraft::INTENT_REFERRAL,
            ];

        $signals = [];
        $approvedVoiceSamples = [];
        $replyDraftCount = 0;
        $inboundMessageCount = 0;

        $campaignIds = $this->campaignIdsForPersona($persona, $teamId);

        if (Schema::hasTable((new OutreachReplyDraft)->getTable())) {
            $draftQuery = OutreachReplyDraft::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with(['lead.person', 'lead.organization', 'recipient.person.organization'])
                ->where('created_at', '>=', $since)
                ->orderByDesc('created_at');

            $this->applyTeamScope($draftQuery, $teamId);

            if (count($campaignIds) > 0) {
                $draftQuery->whereIn('campaign_id', $campaignIds);
            }

            if (count($activeIntents) > 0) {
                $draftQuery->whereIn('intent', $activeIntents);
            }

            $replyDrafts = $draftQuery->limit($limit)->get();

            foreach ($replyDrafts as $draft) {
                $namesToScrub = $this->collectEntityNames(
                    $draft->lead?->person?->name ?? $draft->recipient?->person?->name,
                    $draft->lead?->organization?->name ?? $draft->recipient?->person?->organization?->name
                );

                $cleanInbound = $this->anonymizeSnippet((string) $draft->inbound_text, $namesToScrub);
                if ($cleanInbound !== '') {
                    $signals[] = [
                        'source' => 'reply_draft',
                        'intent' => (string) ($draft->intent ?: 'QUESTION'),
                        'platform' => (string) ($draft->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN),
                        'text' => $cleanInbound,
                        'occurred_at' => $draft->created_at?->toIso8601String(),
                    ];
                    $replyDraftCount++;
                }

                if (
                    in_array($draft->status, [
                        OutreachReplyDraft::STATUS_APPROVED,
                        OutreachReplyDraft::STATUS_EDITED_APPROVED,
                        OutreachReplyDraft::STATUS_SENT,
                    ], true)
                    && count($approvedVoiceSamples) < 5
                ) {
                    $cleanReply = $this->anonymizeSnippet((string) $draft->draft_text, $namesToScrub);
                    if ($cleanReply !== '') {
                        $approvedVoiceSamples[] = $cleanReply;
                    }
                }
            }
        }

        if (Schema::hasTable((new LinkedinOutreachMessage)->getTable()) && count($signals) < $limit) {
            $remaining = $limit - count($signals);
            $msgQuery = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with(['recipient.lead.person', 'recipient.lead.organization', 'recipient.person.organization'])
                ->where('direction', LinkedinOutreachMessage::DIRECTION_INBOUND)
                ->where(function ($q) use ($since): void {
                    $q->where('occurred_at', '>=', $since)
                        ->orWhere(function ($sub) use ($since): void {
                            $sub->whereNull('occurred_at')->where('created_at', '>=', $since);
                        });
                })
                ->orderByDesc('occurred_at')
                ->orderByDesc('id');

            $this->applyTeamScope($msgQuery, $teamId);

            if (count($campaignIds) > 0) {
                $msgQuery->whereIn('linkedin_campaign_id', $campaignIds);
            }

            $messages = $msgQuery->limit($remaining)->get();
            $seenHashes = [];

            foreach ($signals as $existing) {
                $seenHashes[LinkedinOutreachMessage::computeContentHash($existing['text'])] = true;
            }

            foreach ($messages as $message) {
                $namesToScrub = $this->collectEntityNames(
                    $message->recipient?->lead?->person?->name ?? $message->recipient?->person?->name,
                    $message->recipient?->lead?->organization?->name ?? $message->recipient?->person?->organization?->name
                );

                $cleanBody = $this->anonymizeSnippet((string) ($message->body_snippet ?? $message->body ?? ''), $namesToScrub);
                if ($cleanBody === '') {
                    continue;
                }

                $hash = LinkedinOutreachMessage::computeContentHash($cleanBody);
                if (isset($seenHashes[$hash])) {
                    continue;
                }
                $seenHashes[$hash] = true;

                $signals[] = [
                    'source' => 'inbound_message',
                    'intent' => 'CONVERSATION',
                    'platform' => (string) ($message->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN),
                    'text' => $cleanBody,
                    'occurred_at' => ($message->occurred_at ?? $message->created_at)?->toIso8601String(),
                ];
                $inboundMessageCount++;
            }
        }

        return [
            'signals' => $signals,
            'approved_voice_samples' => array_values(array_unique($approvedVoiceSamples)),
            'counts' => [
                'reply_drafts' => $replyDraftCount,
                'inbound_messages' => $inboundMessageCount,
                'voice_samples' => count(array_unique($approvedVoiceSamples)),
            ],
        ];
    }

    /**
     * Generate a batch of brand-voice-locked content drafts from real CRM conversations.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function generateDraftBatch(array $options, ?int $teamId = null): array
    {
        $persona = $this->brandVoiceService->normalizePersona($options['brand_persona'] ?? null);
        $profile = $this->brandVoiceService->getProfile($persona, $teamId);

        $platforms = array_values(array_unique(array_filter(
            array_map(fn ($p) => strtolower(trim((string) $p)), (array) ($options['platforms'] ?? [LinkedinCampaign::PLATFORM_LINKEDIN])),
            fn (string $p) => in_array($p, LinkedinCampaign::PLATFORMS, true)
        )));
        if (count($platforms) === 0) {
            $platforms = [LinkedinCampaign::PLATFORM_LINKEDIN];
        }

        $count = max(1, min(self::MAX_BATCH_COUNT, (int) ($options['count'] ?? 4)));
        $days = max(1, min(365, (int) ($options['days'] ?? 30)));
        $intents = is_array($options['intents'] ?? null) ? $options['intents'] : null;
        $topicHint = trim((string) ($options['topic_hint'] ?? ''));

        $context = $this->gatherConversationSignals($persona, $days, $intents, 25, $teamId);
        $signals = $context['signals'];
        $voiceSamples = $context['approved_voice_samples'];

        $drafts = [];
        $source = 'fallback';

        if ($this->llmClient->isConfigured()) {
            try {
                $systemPrompt = $this->buildSystemPrompt($profile, $platforms, $voiceSamples);
                $userPrompt = $this->buildUserPrompt($signals, $platforms, $count, $topicHint);

                $parsed = $this->llmClient->chatJson($systemPrompt, $userPrompt, [
                    'temperature' => 0.65,
                    'max_tokens' => min(3600, 500 * $count),
                    'timeout_seconds' => max(30, (int) config('laravel-crm.outreach_ai.timeout_seconds', 30)),
                ]);

                $items = is_array($parsed['posts'] ?? null)
                    ? $parsed['posts']
                    : (array_is_list($parsed ?? []) ? $parsed : []);

                if (is_array($items) && count($items) > 0) {
                    foreach (array_slice($items, 0, $count) as $index => $item) {
                        if (! is_array($item)) {
                            continue;
                        }

                        $body = trim((string) ($item['body'] ?? ''));
                        if ($body === '') {
                            continue;
                        }

                        $platform = strtolower(trim((string) ($item['platform'] ?? '')));
                        if (! in_array($platform, $platforms, true)) {
                            $platform = $platforms[$index % count($platforms)];
                        }

                        $threadItems = $platform === LinkedinCampaign::PLATFORM_X && is_array($item['thread_items'] ?? null)
                            ? array_values(array_filter(
                                array_map(fn ($t) => trim((string) $t), $item['thread_items']),
                                fn (string $t) => $t !== ''
                            ))
                            : [];

                        $title = $platform === LinkedinCampaign::PLATFORM_SKOOL
                            ? (trim((string) ($item['title'] ?? '')) ?: null)
                            : null;

                        $drafts[] = $this->packageDraftItem(
                            $platform,
                            trim((string) ($item['angle'] ?? 'Conversation-derived angle')),
                            trim((string) ($item['source_signal'] ?? '')),
                            $title,
                            $body,
                            $threadItems,
                            $profile
                        );
                    }

                    if (count($drafts) > 0) {
                        $source = 'live';
                    }
                }
            } catch (Throwable) {
                // Fall back deterministically when LLM provider is unavailable.
            }
        }

        if (count($drafts) === 0) {
            $drafts = $this->buildDeterministicFallbackDrafts($profile, $signals, $platforms, $count, $topicHint);
            $source = 'fallback';
        }

        return [
            'source' => $source,
            'provider' => $this->llmClient->provider(),
            'model' => $this->llmClient->model(),
            'brand_persona' => $persona,
            'signals_used' => count($signals),
            'voice_samples_used' => count($voiceSamples),
            'counts' => $context['counts'],
            'drafts' => $drafts,
        ];
    }

    /**
     * Save selected drafts into crm_outreach_posts. Any draft with IP-shield or hard voice
     * violations is forced to status=draft so it cannot auto-publish without human review.
     *
     * @param  array<int, array<string, mixed>>  $drafts
     * @param  array<string, mixed>  $options
     * @return array{saved: int, forced_to_draft: int, posts: array<int, OutreachPost>}
     */
    public function saveDraftsToQueue(array $drafts, array $options, ?int $teamId = null): array
    {
        $persona = $this->brandVoiceService->normalizePersona($options['brand_persona'] ?? null);
        $profile = $this->brandVoiceService->getProfile($persona, $teamId);

        $accountKey = trim((string) ($options['account_key'] ?? 'default')) ?: 'default';
        $targetUrl = trim((string) ($options['target_url'] ?? '')) ?: null;
        $requestedStatus = ($options['status'] ?? OutreachPost::STATUS_DRAFT) === OutreachPost::STATUS_SCHEDULED
            ? OutreachPost::STATUS_SCHEDULED
            : OutreachPost::STATUS_DRAFT;

        $startAt = ! empty($options['start_at'])
            ? Carbon::parse($options['start_at'])->utc()
            : now()->utc()->addHours(2);
        $spacingHours = max(1, min(168, (int) ($options['spacing_hours'] ?? 24)));

        $savedPosts = [];
        $forcedToDraft = 0;
        $scheduleOffset = 0;

        foreach ($drafts as $draft) {
            if (! ($draft['selected'] ?? true)) {
                continue;
            }

            $body = trim((string) ($draft['body'] ?? ''));
            if ($body === '') {
                continue;
            }

            $platform = strtolower(trim((string) ($draft['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN)));
            if (! in_array($platform, LinkedinCampaign::PLATFORMS, true)) {
                $platform = LinkedinCampaign::PLATFORM_LINKEDIN;
            }

            $threadItems = $platform === LinkedinCampaign::PLATFORM_X && is_array($draft['thread_items'] ?? null)
                ? array_values(array_filter(
                    array_map(fn ($t) => trim((string) $t), $draft['thread_items']),
                    fn (string $t) => $t !== ''
                ))
                : [];

            $lint = $this->lintDraftPayload($body, $threadItems, $profile, $platform);
            $effectiveStatus = $requestedStatus;

            if ($requestedStatus === OutreachPost::STATUS_SCHEDULED && ! $lint['passed']) {
                $effectiveStatus = OutreachPost::STATUS_DRAFT;
                $forcedToDraft++;
            }

            $scheduledAt = $effectiveStatus === OutreachPost::STATUS_SCHEDULED
                ? $startAt->copy()->addHours($spacingHours * $scheduleOffset)
                : null;

            if ($effectiveStatus === OutreachPost::STATUS_SCHEDULED) {
                $scheduleOffset++;
            }

            $savedPosts[] = OutreachPost::create([
                'team_id' => $teamId,
                'platform' => $platform,
                'account_key' => $accountKey,
                'brand_persona' => $persona,
                'target_url' => in_array($platform, [LinkedinCampaign::PLATFORM_SKOOL, LinkedinCampaign::PLATFORM_FACEBOOK], true) ? $targetUrl : null,
                'title' => $platform === LinkedinCampaign::PLATFORM_SKOOL ? (trim((string) ($draft['title'] ?? '')) ?: null) : null,
                'body' => $body,
                'thread_items' => count($threadItems) > 0 ? $threadItems : null,
                'status' => $effectiveStatus,
                'scheduled_at' => $scheduledAt,
            ]);
        }

        return [
            'saved' => count($savedPosts),
            'forced_to_draft' => $forcedToDraft,
            'posts' => $savedPosts,
        ];
    }

    /**
     * Strip PII (emails, URLs, handles, phone numbers, and known prospect/company names).
     *
     * @param  array<int, string>  $entityNames
     */
    public function anonymizeSnippet(string $text, array $entityNames = []): string
    {
        $clean = trim(strip_tags($text));
        if ($clean === '') {
            return '';
        }

        $clean = (string) preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $clean);
        $clean = (string) preg_replace('#https?://\S+|www\.\S+#i', '[link]', $clean);
        $clean = (string) preg_replace('/(?<!\w)@[A-Za-z0-9_.-]+/', '[handle]', $clean);
        $clean = (string) preg_replace('/\+?\d[\d\s\-().]{7,}\d/', '[phone]', $clean);

        foreach ($entityNames as $name) {
            $name = trim($name);
            if (mb_strlen($name, 'UTF-8') < 3) {
                continue;
            }
            $clean = (string) preg_replace('/\b'.preg_quote($name, '/').'\b/iu', '[prospect]', $clean);
        }

        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        return mb_substr($clean, 0, 320, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<int, string>  $platforms
     * @param  array<int, string>  $voiceSamples
     */
    protected function buildSystemPrompt(array $profile, array $platforms, array $voiceSamples): string
    {
        $lines = [
            'You are the Principal Content Strategist & Technical Copywriter for '.$profile['display_name'].'.',
            'Your job is to turn real, anonymized CRM prospect conversations (questions, objections, buying signals) into high-conviction native social posts strictly locked to the brand voice below.',
            '',
            '=== BRAND POSITIONING & VERIFIED OFFERS ===',
            (string) $profile['positioning'],
            '',
            '=== NON-NEGOTIABLE VOICE & STYLE RULES ===',
            (string) $profile['voice_rules'],
            '',
            '=== PLATFORM GUIDELINES ===',
        ];

        foreach ($platforms as $platform) {
            $guide = $profile['platform_guidelines'][$platform] ?? '';
            if ($guide !== '') {
                $lines[] = strtoupper($platform).': '.$guide;
            }
        }

        if (count($profile['banned_phrases'] ?? []) > 0) {
            $lines[] = '';
            $lines[] = '=== BANNED PHRASES (NEVER USE) ===';
            $lines[] = implode(', ', $profile['banned_phrases']);
        }

        if (count($profile['ip_shield_terms'] ?? []) > 0) {
            $lines[] = '';
            $lines[] = '=== IP-SHIELD FORBIDDEN TERMS (ZERO TOLERANCE) ===';
            $lines[] = implode(', ', $profile['ip_shield_terms']);
        }

        if (count($profile['gold_examples'] ?? []) > 0) {
            $lines[] = '';
            $lines[] = '=== GOLD STANDARD VOICE EXAMPLES (MATCH THIS CADENCE & RIGOUR) ===';
            foreach (array_slice($profile['gold_examples'], 0, 3) as $i => $example) {
                $lines[] = 'Example '.($i + 1).':';
                $lines[] = $example;
                $lines[] = '---';
            }
        }

        if (count($voiceSamples) > 0) {
            $lines[] = '';
            $lines[] = '=== RECENT APPROVED OPERATOR REPLIES (LIVE VOICE ANCHORS) ===';
            foreach (array_slice($voiceSamples, 0, 4) as $sample) {
                $lines[] = '- '.$sample;
            }
        }

        $lines[] = '';
        $lines[] = '=== STRICT OUTPUT FORMAT (JSON ONLY) ===';
        $lines[] = 'Return valid JSON with a top-level "posts" array. Each item must have:';
        $lines[] = '- "platform": one of ['.implode(', ', $platforms).']';
        $lines[] = '- "angle": short 6-12 word description of the insight/angle';
        $lines[] = '- "source_signal": brief 1-sentence summary of the anonymized prospect pattern that inspired it';
        $lines[] = '- "title": concise title ONLY when platform is "skool" (otherwise null)';
        $lines[] = '- "body": the complete publication-ready post copy (for "x", the root tweet <= 260 chars)';
        $lines[] = '- "thread_items": array of 2-4 follow-up tweets ONLY when platform is "x" (otherwise [])';
        $lines[] = 'Never mention any prospect name, company name, or private DM details. Never invent unverified client metrics.';

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, array<string, mixed>>  $signals
     * @param  array<int, string>  $platforms
     */
    protected function buildUserPrompt(array $signals, array $platforms, int $count, string $topicHint): string
    {
        $lines = [
            "Generate exactly {$count} distinct native post drafts distributed across these platforms: ".implode(', ', $platforms).'.',
            'Each post must tackle a distinct angle, objection, or operational/technical tension.',
        ];

        if ($topicHint !== '') {
            $lines[] = 'Additional operator focus / campaign angle: '.$topicHint;
        }

        if (count($signals) > 0) {
            $lines[] = '';
            $lines[] = 'Anonymized CRM prospect conversation signals (mine these for real questions, objections, and market pain):';
            foreach (array_slice($signals, 0, 20) as $idx => $signal) {
                $num = $idx + 1;
                $lines[] = "{$num}. [{$signal['intent']} | {$signal['platform']}] {$signal['text']}";
            }
        } else {
            $lines[] = '';
            $lines[] = 'No recent inbound conversations were found in the selected window. Draw angles strictly from the verified offers, proof assets, and positioning in the brand profile'.($topicHint !== '' ? ' plus the operator focus above.' : '.');
        }

        $lines[] = '';
        $lines[] = 'Respond with JSON only: {"posts": [...]}';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<int, array<string, mixed>>  $signals
     * @param  array<int, string>  $platforms
     * @return array<int, array<string, mixed>>
     */
    protected function buildDeterministicFallbackDrafts(
        array $profile,
        array $signals,
        array $platforms,
        int $count,
        string $topicHint
    ): array {
        $persona = (string) $profile['brand_persona'];
        $templates = $persona === LinkedinCampaign::PERSONA_DUBSTRATA
            ? $this->dubstrataFallbackTemplates($signals, $topicHint)
            : $this->techfusionFallbackTemplates($signals, $topicHint);

        $drafts = [];
        for ($i = 0; $i < $count; $i++) {
            $platform = $platforms[$i % count($platforms)];
            $tpl = $templates[$i % count($templates)];

            $body = $tpl['body'];
            $threadItems = [];

            if ($platform === LinkedinCampaign::PLATFORM_X) {
                $body = $tpl['x_root'];
                $threadItems = $tpl['x_thread'];
            }

            $title = $platform === LinkedinCampaign::PLATFORM_SKOOL ? $tpl['title'] : null;

            $drafts[] = $this->packageDraftItem(
                $platform,
                $tpl['angle'],
                $tpl['source_signal'],
                $title,
                $body,
                $threadItems,
                $profile
            );
        }

        return $drafts;
    }

    /**
     * @param  array<int, array<string, mixed>>  $signals
     * @return array<int, array<string, mixed>>
     */
    protected function dubstrataFallbackTemplates(array $signals, string $topicHint): array
    {
        $firstSignal = $signals[0]['text'] ?? ($topicHint !== '' ? $topicHint : 'Prospects questioning whether raw prediction-market volume is too noisy for systematic desks.');
        $secondSignal = $signals[1]['text'] ?? ($topicHint !== '' ? $topicHint : 'Desks asking how on-chain binary strikes compare against live options volatility.');

        return [
            [
                'angle' => 'Separating directional carry stock from flat market-making plumbing',
                'source_signal' => mb_substr($firstSignal, 0, 140, 'UTF-8'),
                'title' => 'Stock vs. Flow: Why Headline Prediction-Market Volume Misleads Risk Desks',
                'body' => "Most desks discard prediction-market feeds because headline volume mixes directional conviction with flat market-making churn.\n\nI audited 48 hours of live Polygon FOMC books at the wallet level to separate the two.\n\nFour directional accounts held \$845.4K in open +25 bps carry, while \$676.5K in the same wave was flat merge-arb turnover carrying \$0 of open risk.\n\nHeadline volume treats both dollars as identical. A systematic desk cannot.\n\nInspect the unmasked Polygon addresses and 2-page microstructure note at https://dubstrata.com.",
                'x_root' => 'Most desks discard prediction-market feeds because headline volume mixes directional conviction with flat market-making churn. On Polygon, you can separate the two at the wallet level.',
                'x_thread' => [
                    'In a 48-hour audit of live FOMC books, four directional wallets held $845.4K in open +25 bps carry while $676.5K in the same wave was flat market-making turnover with $0 open risk.',
                    'Headline volume treats both flows as identical. Separating stock from plumbing turns noisy books into an upstream event-risk thermometer.',
                    'Full 2-page microstructure note with unmasked Polygon addresses and condition IDs: https://dubstrata.com',
                ],
            ],
            [
                'angle' => 'Benchmarking on-chain binary gamma against live Deribit DVOL',
                'source_signal' => mb_substr($secondSignal, 0, 140, 'UTF-8'),
                'title' => 'Benchmarking Polymarket BTC Binary Strikes Against Live Deribit DVOL',
                'body' => "Exchange orderbooks are anonymous. You see size sweeping the book, never who is carrying directional risk versus running flat market-making inventory.\n\nWhen we benchmarked Polymarket's month-end BTC dip binary (67.0c peak) against live 30-day Deribit DVOL (55.89%, implying 69.2% fair one-touch odds), on-chain binary gamma was 2.2pp cheaper than options before theta crushed it -55.5pp to 11.5c.\n\nWe frame prediction-market consensus strictly as a fast-repricing informational thermometer alongside scheduled market-open confounders, never as physical spot causation.\n\nInspect the self-serve 5-minute point-in-time evaluation kit at https://dubstrata.com.",
                'x_root' => 'Exchange orderbooks are anonymous. Benchmarking on-chain binary strikes against live 30-day Deribit DVOL separates rational repricing from genuine dislocations.',
                'x_thread' => [
                    'At its 67.0c peak, Polymarket priced the month-end BTC dip binary 2.2pp below live Deribit DVOL (55.89% -> 69.2% fair one-touch) before spot recovery and theta crushed it -55.5pp to 11.5c.',
                    'We disclose liquidity asymmetry and scheduled opens (such as Sunday 23:00Z CME open) upfront rather than overclaiming causation.',
                    'Inspect the 90-day 5m PIT evaluation kit at https://dubstrata.com',
                ],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $signals
     * @return array<int, array<string, mixed>>
     */
    protected function techfusionFallbackTemplates(array $signals, string $topicHint): array
    {
        $firstSignal = $signals[0]['text'] ?? ($topicHint !== '' ? $topicHint : 'Operators losing inbound leads after hours due to slow manual follow-up.');
        $secondSignal = $signals[1]['text'] ?? ($topicHint !== '' ? $topicHint : 'Ops teams spending days manually re-keying PDF purchase orders and invoices.');

        return [
            [
                'angle' => 'After-hours speed-to-lead leakage vs. deterministic WhatsApp intake',
                'source_signal' => mb_substr($firstSignal, 0, 140, 'UTF-8'),
                'title' => '7:00 PM Missed Web Forms vs. 38-Second Deterministic WhatsApp Intake',
                'body' => "7:00 PM missed web form vs. 38-second WhatsApp booking.\n\nEvery after-hours enquiry left waiting until 8:00 AM tomorrow is R28,000 a month walking straight to the competitor down the road.\n\nIn our 2026 benchmark of 179 independent practices running paid ads across 26 countries, 97.5% missed the 15-minute response window and 0% had an instant auto-responder.\n\nYou do not fix that by hiring night-shift admin staff. You fix it with self-hosted n8n, Supabase PostgreSQL with SHA-256 idempotency, WhatsApp Cloud API webhooks, and a Dead-Letter Queue so zero leads drop silently.\n\nAre your after-hours leads waiting until morning, or getting booked inside 60 seconds? Comment INTAKE and I will send the exact architecture blueprint.",
                'x_root' => '7:00 PM missed web form vs. 38-second WhatsApp booking. In our benchmark of 179 practices running paid ads, 97.5% missed the 15-minute response window. Reply INTAKE for the deterministic n8n + Supabase blueprint.',
                'x_thread' => [
                    'Hiring more admin staff does not solve after-hours response latency. Silent webhook drops and manual inbox triage quietly burn ad spend every evening.',
                    'The production fix is one self-hosted n8n workflow, Pydantic schema validation, Supabase PostgreSQL idempotency, and Dead-Letter Queue alerts under POPIA zero-training governance.',
                    'Explore our 5-Day Pilot Sprint or run the free Speed-to-Lead ROI Calculator at https://techfusion-alchemy.xyz/calculator',
                ],
            ],
            [
                'angle' => 'Replacing 3-day manual PDF purchase order entry with Vision LLM + DLQ',
                'source_signal' => mb_substr($secondSignal, 0, 140, 'UTF-8'),
                'title' => 'Cutting Supplier PO Reconciliation from 3 Business Days to Minutes',
                'body' => "The R18,000/month lie of hiring more admin staff to fix broken operations.\n\nWhen multi-page supplier PDFs arrive by email and your team re-keys line items into an ERP by hand, adding headcount just multiplies copy-paste errors.\n\nWe built a deterministic n8n + Vision LLM + Pydantic validation pipeline with relational SKU reconciliation and automated Dead-Letter Queue alerts. Supplier PO reconciliation dropped from up to 3 full business days down to minutes.\n\nWhich manual PDF or spreadsheet handoff is still costing your ops team hours every week? Comment DLQ for the 5-Day Pilot Sprint architecture.",
                'x_root' => 'The R18,000/month lie of hiring more admin staff to re-key PDF purchase orders. We cut supplier PO reconciliation from 3 business days to minutes with deterministic Pydantic validation. Reply DLQ for the blueprint.',
                'x_thread' => [
                    'Standard no-code zaps fail silently the moment a supplier changes a PDF table layout or sends a duplicate attachment.',
                    'Self-hosted n8n + Vision LLM extraction + strict Pydantic schema validation + Supabase Dead-Letter Queues catch malformed rows before they touch your ERP.',
                    'See the deterministic n8n DLQ architecture and 5-Day Pilot Sprint at https://techfusion-alchemy.xyz',
                ],
            ],
        ];
    }

    /**
     * @param  array<int, string>  $threadItems
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    protected function packageDraftItem(
        string $platform,
        string $angle,
        string $sourceSignal,
        ?string $title,
        string $body,
        array $threadItems,
        array $profile
    ): array {
        $lint = $this->lintDraftPayload($body, $threadItems, $profile, $platform);

        return [
            'uid' => (string) Str::uuid(),
            'selected' => true,
            'platform' => $platform,
            'angle' => $angle,
            'source_signal' => $sourceSignal,
            'title' => $title,
            'body' => $body,
            'thread_items' => $threadItems,
            'lint' => $lint,
        ];
    }

    /**
     * @param  array<int, string>  $threadItems
     * @param  array<string, mixed>  $profile
     * @return array{passed: bool, violations: array<int, string>, warnings: array<int, string>}
     */
    public function lintDraftPayload(string $body, array $threadItems, array $profile, string $platform): array
    {
        $rootLint = $this->brandVoiceService->lintCopy($body, $profile, $platform);
        $violations = $rootLint['violations'];
        $warnings = $rootLint['warnings'];

        foreach ($threadItems as $idx => $reply) {
            // Thread replies on X are allowed to include the final CTA URL, so pass 'linkedin' for URL check.
            $replyLint = $this->brandVoiceService->lintCopy($reply, $profile, LinkedinCampaign::PLATFORM_LINKEDIN);
            foreach ($replyLint['violations'] as $v) {
                $violations[] = 'Thread #'.($idx + 2).': '.$v;
            }
            foreach ($replyLint['warnings'] as $w) {
                $warnings[] = 'Thread #'.($idx + 2).': '.$w;
            }
        }

        return [
            'passed' => count($violations) === 0,
            'violations' => array_values(array_unique($violations)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * @return array<int, int>
     */
    protected function campaignIdsForPersona(string $persona, ?int $teamId): array
    {
        if (! Schema::hasTable((new LinkedinCampaign)->getTable())) {
            return [];
        }

        $query = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('brand_persona', $persona);

        $this->applyTeamScope($query, $teamId);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  Builder<Model>  $query
     */
    protected function applyTeamScope($query, ?int $teamId): void
    {
        if ($teamId === null) {
            $query->whereNull('team_id');
        } else {
            $query->where('team_id', $teamId);
        }
    }

    /**
     * @return array<int, string>
     */
    protected function collectEntityNames(?string $personName, ?string $orgName): array
    {
        $names = [];
        foreach ([$personName, $orgName] as $raw) {
            $clean = trim((string) ($raw ?? ''));
            if ($clean !== '') {
                $names[] = $clean;
                foreach (preg_split('/\s+/', $clean) ?: [] as $token) {
                    if (mb_strlen($token, 'UTF-8') >= 4) {
                        $names[] = $token;
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }
}
