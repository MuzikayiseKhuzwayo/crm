<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\OutreachBrandVoiceService;

class CommentDraftingEngine
{
    /**
     * @var array<string, array{
     *     id: string,
     *     label: string,
     *     short_label: string,
     *     description: string,
     *     include_offer: bool,
     *     allow_link: bool,
     *     instruction: string
     * }>
     */
    public const MODES = [
        'authority' => [
            'id' => 'authority',
            'label' => 'Authority',
            'short_label' => 'Authority',
            'description' => 'Sharp first-principles practitioner insight. Zero pitch, zero summary.',
            'include_offer' => false,
            'allow_link' => false,
            'instruction' => 'Share one sharp, non-obvious practitioner insight, real-world trade-off, or lived operational observation directly triggered by the post. Speak as an equal peer in first person ("I" or "we" or direct observation). NEVER summarize the post or write a third-person commentary ("The post highlights..."). Do NOT mention any product, company, or URL.',
        ],
        'helpful' => [
            'id' => 'helpful',
            'label' => 'Helpful Peer',
            'short_label' => 'Helpful',
            'description' => 'Genuinely useful tactical answer with 2-3 approaches when relevant. Zero pitch.',
            'include_offer' => false,
            'allow_link' => false,
            'instruction' => 'Answer what the author actually asked or is struggling with in the most practical, generous peer-to-peer way possible. If they are asking for tools or approaches, share 2-3 concrete options or tactics honestly. Stay strictly on the post topic and do NOT pitch any product or drop any link.',
        ],
        'open_loop_hook' => [
            'id' => 'open_loop_hook',
            'label' => 'Open Loop',
            'short_label' => 'Open Loop',
            'description' => 'One specific observation + one low-friction question to earn a reply.',
            'include_offer' => false,
            'allow_link' => false,
            'instruction' => 'Drop one concrete, specific observation tied directly to the post (zero generic praise), then close with one crisp, low-friction question the author can answer in a single sentence. Do NOT pitch, mention any product, or include any URL.',
        ],
        'dm_bridge' => [
            'id' => 'dm_bridge',
            'label' => 'DM Bridge',
            'short_label' => 'DM Bridge',
            'description' => 'Concrete takeaway + natural, low-pressure bridge to continue in DM.',
            'include_offer' => true,
            'allow_link' => false,
            'instruction' => 'Acknowledge their specific situation in one concise sentence, give one immediately useful takeaway, and close with a relaxed, zero-pressure offer to share the exact breakdown or setup in DM if helpful. No hard sell, no links.',
        ],
        'soft_pivot' => [
            'id' => 'soft_pivot',
            'label' => 'Soft Pivot',
            'short_label' => 'Soft Pivot',
            'description' => 'Explain the root cause and briefly mention how you solved it (name only, no link).',
            'include_offer' => true,
            'allow_link' => false,
            'instruction' => 'Diagnose the underlying root cause of the bottleneck they described, explain the practical fix, and briefly mention in passing how you solved this exact issue (mentioning your product by name only if genuinely relevant, NEVER with a URL and NEVER sounding like an ad).',
        ],
        'direct_solution' => [
            'id' => 'direct_solution',
            'label' => 'Direct Solution',
            'short_label' => 'Direct Rec',
            'description' => 'Panoski play: answer first, list 2-3 options, name your tool without a link.',
            'include_offer' => true,
            'allow_link' => false,
            'instruction' => 'The author is actively looking for a tool, alternative, or solution. Answer their question genuinely first, compare or suggest 2-3 real approaches/options so the reply is unmistakably helpful, and mention your product by name ONLY (NO raw URL/link so it is never flagged as promo).',
        ],
        'contrarian' => [
            'id' => 'contrarian',
            'label' => 'Counter-Thesis',
            'short_label' => 'Contrarian',
            'description' => 'Constructive disagreement: challenge an overlooked assumption calmly.',
            'include_offer' => false,
            'allow_link' => false,
            'instruction' => 'Offer a calm, thoughtful counterpoint or overlooked second-order failure mode that challenges an assumption in the post. Be constructive and grounded in real experience, never combative or snarky. Do NOT pitch any product or include any link.',
        ],
        'question' => [
            'id' => 'question',
            'label' => 'Sharp Question',
            'short_label' => 'Question',
            'description' => 'High-leverage practitioner question about an edge case or constraint.',
            'include_offer' => false,
            'allow_link' => false,
            'instruction' => 'Ask a sharp, specific 1-2 sentence practitioner question about an edge case, hidden constraint, or trade-off implied by the post that makes the author genuinely want to reply with specifics. Do NOT pitch any product.',
        ],
    ];

    /**
     * @var array<string, array{id: string, label: string, instruction: string, max_sentences: int}>
     */
    public const SIZES = [
        'micro' => [
            'id' => 'micro',
            'label' => 'Micro (1 line)',
            'instruction' => 'Write exactly 1 punchy sentence under 20 words.',
            'max_sentences' => 1,
        ],
        'medium' => [
            'id' => 'medium',
            'label' => 'Medium (2-3 lines)',
            'instruction' => 'Write 2-3 crisp, conversational sentences with one concrete takeaway.',
            'max_sentences' => 3,
        ],
        'deep' => [
            'id' => 'deep',
            'label' => 'Deep (Mini-playbook)',
            'instruction' => 'Write 4-6 concise lines structured with a sharp opener, concrete substance/options, and an optional closing prompt.',
            'max_sentences' => 6,
        ],
    ];

    public const DEFAULT_BANNED_OPENERS = [
        'Great post',
        'I completely agree',
        'Thanks for sharing',
        'Spot on',
        'This is so true',
        'Love this',
        'Couldn\'t agree more',
        'Well said',
        'Such a great insight',
        'Totally agree',
        'In this image',
        'In the image',
        'In this screenshot',
        'In the screenshot',
        'Looking at the image',
        'Looking at your screenshot',
        'Looking at your chart',
        'Based on the image',
        'Based on the screenshot',
        'Based on the chart',
    ];

    public const DEFAULT_BANNED_WORDS = [
        'delve',
        'delving',
        'testament',
        'tapestry',
        'game-changer',
        'game changer',
        'unlock',
        'unleash',
        'elevate',
        'synergy',
        'paradigm',
        'realm',
        'foster',
        'beacon',
        'supercharge',
        'revolutionize',
        'flawlessly',
        'streamline the workflow',
        'common pain points',
    ];

    public function __construct(
        private ?AiProviderInterface $ai = null,
        private ?OutreachBrandVoiceService $voiceService = null,
    ) {}

    /**
     * @return array<int, array{id: string, label: string, short_label: string, description: string}>
     */
    public static function modeOptions(): array
    {
        return array_values(array_map(
            fn (array $m): array => [
                'id' => $m['id'],
                'label' => $m['label'],
                'short_label' => $m['short_label'],
                'description' => $m['description'],
            ],
            self::MODES
        ));
    }

    /**
     * @return array<int, array{id: string, label: string}>
     */
    public static function sizeOptions(): array
    {
        return array_values(array_map(
            fn (array $s): array => [
                'id' => $s['id'],
                'label' => $s['label'],
            ],
            self::SIZES
        ));
    }

    /**
     * Draft a human-sounding public comment or reply grounded in the workspace's Voice DNA,
     * the 9 Principles of Effective Commenting, and the selected engagement mode.
     *
     * @param  array<string, mixed>  $params
     * @return array{draft: string, mode: string, size: string, model: string, images_used: int, voice_persona: ?string}
     */
    public function draftComment(array $params): array
    {
        $platform = strtolower(trim((string) ($params['platform'] ?? 'linkedin'))) ?: 'linkedin';
        $modeId = array_key_exists((string) ($params['mode'] ?? ''), self::MODES)
            ? (string) $params['mode']
            : 'authority';
        $sizeId = array_key_exists((string) ($params['size'] ?? ''), self::SIZES)
            ? (string) $params['size']
            : 'medium';

        $mode = self::MODES[$modeId];
        $size = self::SIZES[$sizeId];

        $postText = trim((string) ($params['post_text'] ?? ''));
        $customInstruction = trim((string) ($params['custom_instruction'] ?? ''));
        $images = is_array($params['images'] ?? null) ? $params['images'] : [];
        $topComments = is_array($params['top_comments'] ?? null)
            ? array_values(array_filter(array_map('strval', $params['top_comments'])))
            : [];

        if ($postText === '' && $customInstruction === '' && count($images) === 0) {
            $postText = ! empty($params['post_url'])
                ? 'Post at '.$params['post_url']
                : 'General industry post on '.$platform;
        }

        $teamId = isset($params['team_id']) ? (int) $params['team_id'] : $this->resolveTeamId();
        $workspaceProfile = ($params['workspace_profile'] ?? null) instanceof WorkspaceProfile
            ? $params['workspace_profile']
            : $this->resolveWorkspaceProfile($teamId);

        $crmVoice = $this->resolveCrmVoice($teamId, $params['brand_persona'] ?? null, $workspaceProfile);
        $requestVoice = is_array($params['voice_profile'] ?? null) ? $params['voice_profile'] : [];
        $guardrails = $this->mergeGuardrails($crmVoice, is_array($params['guardrails'] ?? null) ? $params['guardrails'] : [], $size);

        $systemPrompt = $this->buildSystemPrompt(
            $platform,
            $mode,
            $size,
            $crmVoice,
            $requestVoice,
            $workspaceProfile,
            $guardrails,
            trim((string) ($params['mode_instruction'] ?? '')),
            count($images),
            trim((string) ($params['subforum_or_topic'] ?? ''))
        );

        $userParts = [
            ! empty($params['subforum_or_topic']) ? 'Community / Topic: '.$params['subforum_or_topic'] : null,
            ! empty($params['post_author']) ? 'Post Author: '.$params['post_author'] : null,
            $postText !== '' ? "ORIGINAL POST:\n".mb_substr($postText, 0, 4000, 'UTF-8') : 'ORIGINAL POST: (See attached post image(s) below)',
            count($topComments) > 0
                ? "EXISTING TOP COMMENTS (do not repeat what others already said):\n- ".implode("\n- ", array_slice($topComments, 0, 4))
                : null,
            $customInstruction !== ''
                ? "SPECIFIC ANGLE / USER DIRECTION:\n".$customInstruction
                : ($platform === 'facebook'
                    ? "SPECIFIC ANGLE:\nAnchor your comment directly to the concrete business outcome or result highlighted in their post with one sharp observation or practical question. Zero generic praise ('Great post!', 'Love this!') and zero sales pitch."
                    : null),
            'Write ONLY the final comment text now. Speak directly in first person, never summarize the post in third person.',
        ];
        $userText = implode("\n\n", array_filter($userParts));

        $ai = $this->ai ?? app(AiProviderInterface::class);
        $fallback = $this->deterministicFallback($modeId, $platform, $postText);

        if (! $ai->isConfigured()) {
            return [
                'draft' => $this->sanitizeOutput($fallback, $guardrails, $platform),
                'mode' => $modeId,
                'size' => $sizeId,
                'model' => 'deterministic-fallback',
                'images_used' => count($images),
                'voice_persona' => $crmVoice['brand_persona'] ?? null,
            ];
        }

        $userContent = $userText;
        $chatOptions = [
            'max_tokens' => $sizeId === 'deep' ? 420 : 280,
            'temperature' => 0.55,
        ];

        if (count($images) > 0) {
            $blocks = [['type' => 'text', 'text' => $userText]];
            foreach (array_slice($images, 0, 3) as $img) {
                $blocks[] = [
                    'type' => 'image_url',
                    'image_url' => [
                        'url' => 'data:'.$img['mime_type'].';base64,'.$img['data'],
                    ],
                ];
            }
            $userContent = $blocks;
            $chatOptions['model'] = (string) config(
                'laravel-crm.alchemy_ai.cloudflare.vision_model',
                '@cf/meta/llama-4-scout-17b-16e-instruct'
            );
        }

        try {
            $reply = $ai->chat([
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userContent],
            ], $chatOptions);

            $raw = trim((string) ($reply['content'] ?? ''));
            $sanitized = $raw !== '' ? $this->sanitizeOutput($raw, $guardrails, $platform) : $fallback;

            return [
                'draft' => $sanitized !== '' ? $sanitized : $fallback,
                'mode' => $modeId,
                'size' => $sizeId,
                'model' => (string) ($reply['model'] ?? 'live'),
                'images_used' => count($images),
                'voice_persona' => $crmVoice['brand_persona'] ?? null,
            ];
        } catch (\Throwable $e) {
            if (count($images) > 0) {
                Log::warning('CommentDraftingEngine::draftComment multimodal request failed; retrying text-only.', [
                    'platform' => $platform,
                    'mode' => $modeId,
                    'error' => $e->getMessage(),
                ]);

                $retryUserText = $userText;
                if ($postText === '') {
                    $altTexts = array_values(array_filter(array_map(
                        fn ($img) => is_array($img) ? trim((string) ($img['alt'] ?? '')) : '',
                        $images
                    )));
                    $urlHint = trim((string) ($params['post_url'] ?? ''));
                    $slugHint = '';
                    if ($urlHint !== '') {
                        $path = trim((string) parse_url($urlHint, PHP_URL_PATH), '/');
                        $slugHint = str_replace(['-', '_'], ' ', $path);
                    }
                    $fallbackContext = implode("\n", array_filter([
                        count($altTexts) > 0 ? 'Image alt text: '.implode(' | ', $altTexts) : null,
                        $slugHint !== '' ? 'Post URL topic hint: '.$slugHint : null,
                    ]));
                    if ($fallbackContext !== '') {
                        $retryUserText = str_replace(
                            'ORIGINAL POST: (See attached post image(s) below)',
                            "ORIGINAL POST:\n".$fallbackContext,
                            $userText
                        );
                    }
                }

                try {
                    unset($chatOptions['model']);
                    $reply = $ai->chat([
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $retryUserText],
                    ], $chatOptions);

                    $raw = trim((string) ($reply['content'] ?? ''));
                    $sanitized = $raw !== '' ? $this->sanitizeOutput($raw, $guardrails, $platform) : $fallback;

                    return [
                        'draft' => $sanitized !== '' ? $sanitized : $fallback,
                        'mode' => $modeId,
                        'size' => $sizeId,
                        'model' => (string) ($reply['model'] ?? 'live'),
                        'images_used' => 0,
                        'voice_persona' => $crmVoice['brand_persona'] ?? null,
                    ];
                } catch (\Throwable $retryError) {
                    $e = $retryError;
                }
            }

            Log::warning('CommentDraftingEngine::draftComment fell back to deterministic template.', [
                'platform' => $platform,
                'mode' => $modeId,
                'error' => $e->getMessage(),
            ]);

            return [
                'draft' => $this->sanitizeOutput($fallback, $guardrails, $platform),
                'mode' => $modeId,
                'size' => $sizeId,
                'model' => 'deterministic-fallback',
                'images_used' => 0,
                'voice_persona' => $crmVoice['brand_persona'] ?? null,
            ];
        }
    }

    /**
     * Draft a short, conversational 1:1 DM follow-up (Filip Panoski high-intent template,
     * platform-agnostic and adapted to the workspace's Voice DNA).
     *
     * @param  array<string, mixed>  $params
     * @return array{draft: string, model: string}
     */
    public function draftPairedDm(array $params): array
    {
        $platform = strtolower(trim((string) ($params['platform'] ?? 'reddit'))) ?: 'reddit';
        $authorName = trim((string) ($params['post_author'] ?? ''));
        $postText = trim((string) ($params['post_text'] ?? ''));
        $customInstruction = trim((string) ($params['custom_instruction'] ?? ''));

        $teamId = isset($params['team_id']) ? (int) $params['team_id'] : $this->resolveTeamId();
        $workspaceProfile = ($params['workspace_profile'] ?? null) instanceof WorkspaceProfile
            ? $params['workspace_profile']
            : $this->resolveWorkspaceProfile($teamId);
        $crmVoice = $this->resolveCrmVoice($teamId, $params['brand_persona'] ?? null, $workspaceProfile);

        $productName = trim((string) ($workspaceProfile?->company_name ?: ($crmVoice['display_name'] ?? 'our tool')));
        $productSummary = trim((string) ($workspaceProfile?->business_summary ?: ($crmVoice['positioning'] ?? '')));

        $firstName = $authorName !== '' ? (preg_split('/\s+/', ltrim($authorName, 'u/@'))[0] ?? '') : '';
        $greeting = $firstName !== '' ? "Hey {$firstName}," : 'Hey,';
        $fallback = "{$greeting} saw your post and sounds like you're dealing with the exact bottleneck we built {$productName} to fix. Want to try it out?";

        $ai = $this->ai ?? app(AiProviderInterface::class);
        if (! $ai->isConfigured()) {
            return ['draft' => $fallback, 'model' => 'deterministic-fallback'];
        }

        $voiceSamples = array_slice((array) ($crmVoice['gold_examples'] ?? []), 0, 2);
        $system = implode("\n", array_filter([
            "You are drafting a short, casual 1:1 DM on {$platform} to someone who just posted a high-intent question or problem.",
            'Follow this proven conversational structure: "Hey [name if natural], saw you\'re [concise summary of their specific problem]. I built/run [product/approach] that [ties directly to their problem]. Want to try it out?"',
            'Strict rules: 2-3 short sentences max, under 45 words. Sound like a real human founder texting a peer. Zero corporate jargon, zero links, zero emojis, zero exclamation spam, zero pitch decks.',
            $productSummary !== '' ? "Our product context: {$productName} — ".mb_substr($productSummary, 0, 400, 'UTF-8') : "Our product: {$productName}",
            count($voiceSamples) > 0 ? "Tone/cadence reference only:\n- ".implode("\n- ", array_map(fn ($s) => mb_substr((string) $s, 0, 220, 'UTF-8'), $voiceSamples)) : null,
            'Output ONLY the DM text with no quotes or preamble.',
        ]));

        $user = implode("\n\n", array_filter([
            $authorName !== '' ? "Recipient: {$authorName}" : null,
            "Their post:\n".mb_substr($postText, 0, 1200, 'UTF-8'),
            $customInstruction !== '' ? "Extra direction: {$customInstruction}" : null,
        ]));

        try {
            $reply = $ai->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ], ['max_tokens' => 140, 'temperature' => 0.45]);

            $clean = $this->sanitizeOutput(trim((string) ($reply['content'] ?? '')), [
                'no_hashtags' => true,
                'no_emojis' => true,
                'no_em_dashes' => true,
                'lowercase_only_on_x' => false,
                'banned_openers' => self::DEFAULT_BANNED_OPENERS,
            ], $platform);

            return [
                'draft' => $clean !== '' ? $clean : $fallback,
                'model' => (string) ($reply['model'] ?? 'live'),
            ];
        } catch (\Throwable $e) {
            Log::warning('CommentDraftingEngine::draftPairedDm fell back to deterministic template.', [
                'platform' => $platform,
                'error' => $e->getMessage(),
            ]);

            return ['draft' => $fallback, 'model' => 'deterministic-fallback'];
        }
    }

    /**
     * Deterministically strip robotic openers, book-report lead-ins, markdown bolding,
     * and forbidden formatting from any generated reply.
     *
     * @param  array<string, mixed>  $guardrails
     */
    public function sanitizeOutput(string $rawReply, array $guardrails, string $platform): string
    {
        $reply = trim($rawReply);

        if (
            (str_starts_with($reply, '"') && str_ends_with($reply, '"')) ||
            (str_starts_with($reply, "'") && str_ends_with($reply, "'"))
        ) {
            $reply = trim(mb_substr($reply, 1, mb_strlen($reply, 'UTF-8') - 2, 'UTF-8'));
        }

        // Strip markdown bold/heading markers
        $reply = (string) preg_replace('/\*\*(.*?)\*\*/', '$1', $reply);
        $reply = (string) preg_replace('/^#{1,4}\s+/m', '', $reply);

        $bannedOpeners = array_values(array_unique(array_merge(
            self::DEFAULT_BANNED_OPENERS,
            is_array($guardrails['banned_openers'] ?? null) ? $guardrails['banned_openers'] : []
        )));

        foreach ($bannedOpeners as $opener) {
            $opener = trim((string) $opener);
            if ($opener === '') {
                continue;
            }
            $pattern = '/^'.preg_quote($opener, '/').'[,!.:;\-\s]+/iu';
            if (preg_match($pattern, $reply) === 1) {
                $stripped = trim((string) preg_replace($pattern, '', $reply, 1));
                if ($stripped !== '') {
                    $reply = $stripped;
                    if (! ($platform === 'x' && ($guardrails['lowercase_only_on_x'] ?? false) === true)) {
                        $reply = mb_strtoupper(mb_substr($reply, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($reply, 1, null, 'UTF-8');
                    }
                }
            }
        }

        if (($guardrails['no_hashtags'] ?? true) === true) {
            $reply = trim((string) preg_replace('/#[a-zA-Z0-9_]+/', '', $reply));
        }

        if (($guardrails['no_emojis'] ?? true) === true) {
            $reply = trim((string) preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $reply));
        }

        if (($guardrails['no_em_dashes'] ?? true) === true) {
            $reply = (string) preg_replace('/\s*[—–]\s*/u', ', ', $reply);
            $reply = (string) preg_replace('/\s+--\s+/', ', ', $reply);
        }

        if ($platform === 'x' && ($guardrails['lowercase_only_on_x'] ?? false) === true) {
            $reply = mb_strtolower($reply, 'UTF-8');
        }

        return trim((string) preg_replace('/[^\S\r\n]{2,}/', ' ', $reply));
    }

    /**
     * @param  array<string, mixed>  $mode
     * @param  array<string, mixed>  $size
     * @param  array<string, mixed>  $crmVoice
     * @param  array<string, mixed>  $requestVoice
     * @param  array<string, mixed>  $guardrails
     */
    protected function buildSystemPrompt(
        string $platform,
        array $mode,
        array $size,
        array $crmVoice,
        array $requestVoice,
        ?WorkspaceProfile $workspaceProfile,
        array $guardrails,
        string $modeInstructionOverride,
        int $imageCount,
        string $subforumOrTopic
    ): string {
        $voiceName = trim((string) ($requestVoice['name'] ?? ($crmVoice['display_name'] ?? '')));
        $voiceRole = trim((string) ($requestVoice['role'] ?? ''));
        $voiceTone = trim((string) ($requestVoice['tone'] ?? ($crmVoice['voice_rules'] ?? '')));

        $voiceSamples = [];
        if (! empty($requestVoice['voice_samples']) && is_array($requestVoice['voice_samples'])) {
            $voiceSamples = array_values(array_filter(array_map('strval', $requestVoice['voice_samples'])));
        } elseif (! empty($crmVoice['gold_examples']) && is_array($crmVoice['gold_examples'])) {
            $voiceSamples = array_values(array_filter(array_map('strval', $crmVoice['gold_examples'])));
        }
        $voiceSamples = array_slice(
            array_map(fn (string $s): string => mb_substr(trim($s), 0, 420, 'UTF-8'), $voiceSamples),
            0,
            4
        );

        $platformRule = match ($platform) {
            'x', 'twitter' => 'Platform: X (Twitter). Keep it punchy, high-signal, and under 280 characters unless nuance truly needs 2-3 short lines.',
            'reddit' => 'Platform: Reddit'.($subforumOrTopic !== '' ? " ({$subforumOrTopic})" : '').'. Redditors instantly flag marketing speak and AI fluff. Be candid, grounded, specific, and direct. Never drop promotional links.',
            'skool' => 'Platform: Skool'.($subforumOrTopic !== '' ? " ({$subforumOrTopic})" : '').'. Write like a generous, practical founder peer inside a private community. Stay 100% on the post topic.',
            'hackernews', 'hn' => 'Platform: Hacker News. Be technical, skeptical of hype, concise, and grounded in first-hand engineering reality.',
            'facebook', 'instagram' => 'Platform: '.ucfirst($platform).'. Sound like a warm, real human peer, never corporate B2B jargon.',
            default => 'Platform: LinkedIn. Sound like a senior practitioner talking to a peer in a hallway conversation, NEVER a corporate press release or essay.',
        };

        $rules = [];
        if (($guardrails['no_hashtags'] ?? true) === true) {
            $rules[] = 'Never use hashtags (#).';
        }
        if (($guardrails['no_emojis'] ?? true) === true) {
            $rules[] = 'Never use emojis.';
        }
        if (($guardrails['no_em_dashes'] ?? true) === true) {
            $rules[] = 'Never use em-dashes or en-dashes. Use commas or periods instead.';
        }
        if (($guardrails['lowercase_only_on_x'] ?? false) === true && in_array($platform, ['x', 'twitter'], true)) {
            $rules[] = 'Write in casual lowercase only.';
        }
        if (! empty($guardrails['max_sentences'])) {
            $rules[] = 'Keep the entire reply to at most '.(int) $guardrails['max_sentences'].' sentences.';
        }
        if (! empty($guardrails['banned_openers'])) {
            $rules[] = 'NEVER start with: '.implode(', ', array_slice($guardrails['banned_openers'], 0, 20)).'.';
        }
        if (! empty($guardrails['banned_words'])) {
            $rules[] = 'NEVER use these words/phrases: '.implode(', ', array_slice($guardrails['banned_words'], 0, 30)).'.';
        }

        $offerContext = trim(implode(' ', array_filter([
            trim((string) ($requestVoice['offer_context'] ?? '')),
            $workspaceProfile?->company_name ? $workspaceProfile->company_name.' — '.($workspaceProfile->business_summary ?? '') : '',
            trim((string) ($crmVoice['positioning'] ?? '')),
        ])));

        $businessBlock = $mode['include_offer']
            ? ($offerContext !== '' ? 'OFFER CONTEXT (use naturally ONLY if directly relevant; name product only without raw links): '.mb_substr($offerContext, 0, 600, 'UTF-8') : null)
            : 'STRICT NON-PROMOTION RULE: Do NOT mention your company, product, or any URL. Focus 100% on pure peer insight so people inspect your profile out of curiosity.';

        $visionBlock = $imageCount > 0
            ? "VISUAL GROUNDING ({$imageCount} ATTACHED IMAGE(S)): Read text, charts, numbers, or screenshots inside the attached image(s) as primary post content. Respond straight to the substance. NEVER open with robotic vision tells (\"In this image\", \"Looking at your screenshot\", \"Based on the chart\")."
            : null;

        $effectiveModeInstruction = $modeInstructionOverride !== '' ? $modeInstructionOverride : $mode['instruction'];

        return implode("\n", array_filter([
            "You are drafting a distinctive, human-sounding public comment on {$platform}.",
            'PRINCIPLES OF EFFECTIVE COMMENTING (MANDATORY):',
            '1. ORIGINALITY & SUBSTANCE: Add a fresh angle, lived trade-off, concrete example, or sharp question that is NOT already stated in the post. Never paraphrase or summarize the post back to the author.',
            '2. ZERO BOOK-REPORT VOICE: Write directly in first person ("I", "we", or direct peer-to-peer). NEVER write third-person commentary like "The post highlights...", "This highlights...", "Mapping X is crucial...", or "Identifying and addressing these delays can significantly streamline...".',
            '3. BREVITY & HUMAN PERSONALITY: Cut every filler word. Sound like a real practitioner talking to a peer, never a formulaic LinkedIn bot.',
            '4. STRICT TOPIC LOCK: Stay 100% on the exact topic of the ORIGINAL POST. Never force unrelated jargon from voice samples onto a post about a different subject.',
            "ENGAGEMENT MODE ({$mode['label']}): {$effectiveModeInstruction}",
            "LENGTH: {$size['instruction']}",
            $voiceName !== '' || $voiceRole !== ''
                ? 'VOICE PERSONA: '.trim($voiceName.($voiceRole !== '' ? " ({$voiceRole})" : ''))
                : null,
            $voiceTone !== '' ? 'TONE & VOICE RULES: '.mb_substr($voiceTone, 0, 800, 'UTF-8') : null,
            count($voiceSamples) > 0
                ? "MY WRITING VOICE SAMPLES (CLONE RHYTHM & CADENCE ONLY, NEVER COPY THEIR TOPIC):\n- ".implode("\n- ", $voiceSamples)
                : null,
            $businessBlock,
            $visionBlock,
            $platformRule,
            ! empty($rules) ? 'STRICT CONSTRAINTS: '.implode(' ', $rules) : null,
            'Output ONLY the final comment text with no quotes, no preamble, and no markdown bolding.',
        ]));
    }

    /**
     * @param  array<string, mixed>  $crmVoice
     * @param  array<string, mixed>  $requestGuardrails
     * @param  array<string, mixed>  $size
     * @return array<string, mixed>
     */
    protected function mergeGuardrails(array $crmVoice, array $requestGuardrails, array $size): array
    {
        $crmBanned = is_array($crmVoice['banned_phrases'] ?? null) ? $crmVoice['banned_phrases'] : [];
        $reqBannedWords = is_array($requestGuardrails['banned_words'] ?? null) ? $requestGuardrails['banned_words'] : [];
        $reqBannedOpeners = is_array($requestGuardrails['banned_openers'] ?? null) ? $requestGuardrails['banned_openers'] : [];

        return [
            'no_hashtags' => (bool) ($requestGuardrails['no_hashtags'] ?? true),
            'no_emojis' => (bool) ($requestGuardrails['no_emojis'] ?? true),
            'no_em_dashes' => (bool) ($requestGuardrails['no_em_dashes'] ?? true),
            'lowercase_only_on_x' => (bool) ($requestGuardrails['lowercase_only_on_x'] ?? false),
            'max_sentences' => (int) ($requestGuardrails['max_sentences'] ?? $size['max_sentences']),
            'banned_openers' => array_values(array_unique(array_merge($reqBannedOpeners, self::DEFAULT_BANNED_OPENERS))),
            'banned_words' => array_values(array_unique(array_merge($reqBannedWords, $crmBanned, self::DEFAULT_BANNED_WORDS))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolveCrmVoice(?int $teamId, mixed $brandPersona, ?WorkspaceProfile $workspaceProfile): array
    {
        $service = $this->voiceService ?? app(OutreachBrandVoiceService::class);
        $preferred = is_string($brandPersona) && trim($brandPersona) !== '' ? trim($brandPersona) : null;

        return $service->getActiveProfile($teamId, $preferred, $workspaceProfile);
    }

    protected function resolveTeamId(): ?int
    {
        $user = auth()->user();
        $teamId = $user?->currentTeam?->id ?? $user?->current_team_id ?? null;

        return $teamId !== null ? (int) $teamId : null;
    }

    protected function resolveWorkspaceProfile(?int $teamId): ?WorkspaceProfile
    {
        if (! Schema::hasTable((new WorkspaceProfile)->getTable())) {
            return null;
        }

        return WorkspaceProfile::forCurrentWorkspace($teamId);
    }

    protected function deterministicFallback(string $modeId, string $platform, string $postText): string
    {
        return match ($modeId) {
            'contrarian' => 'The catch I keep seeing is that fixing the visible bottleneck first often hides the real handoff failure two steps upstream.',
            'question' => 'Curious where this actually breaks first for your team once volume doubles, is it intake speed or handoff ownership?',
            'open_loop_hook' => 'Most teams only spot this delay once deals stall for 24 hours. Are you tracking handoff time between stages yet?',
            'dm_bridge' => 'We hit that exact handoff lag last quarter and cut it down with a simple intake rule. Happy to send over the breakdown in DM if useful.',
            'helpful' => 'Two things that usually unblock this fast: cap the time any new lead can sit unowned at 15 minutes, and log every handoff in one place instead of inbox threads.',
            default => in_array($platform, ['facebook', 'instagram'], true)
                ? 'Appreciate you sharing this, super clear breakdown.'
                : 'The real drag usually is not the tools, it is the silent handoff gap where nobody owns the next step.',
        };
    }
}
