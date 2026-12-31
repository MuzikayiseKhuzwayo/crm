<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;
use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Models\VoiceExemplar;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class VoiceDraftingEngine
{
    /**
     * Structural AI-slop cliché detector (tiny high-precision lint, NOT a 100-word whack-a-mole list).
     */
    public const CLICHE_REGEX = '/(\bi[\'\x{2019}]?ve been (?:there|in (?:your|similar) shoes|in situations where)\b|\bgame[- ]changer\b|\bwhat approaches have you considered\b|\bi[\'\x{2019}]?m intrigued by your approach\b|\bi[\'\x{2019}]?m impressed by your resourcefulness\b|\bdelv(?:e|ing)\b|\btapestry\b|\bcommon pain points\b|\bstreamline (?:your|the) workflow\b)/iu';

    public const HEADLESS_PROFANITY_REGEX = '/\b(fuck(?:ing|ed|s)?|shit(?:ty|ting)?|bullshit|bitch(?:es)?|asshole|damn(?:it)?|crap)\b/i';

    public function __construct(
        private ?AiProviderInterface $ai = null,
        private ?VoiceExemplarService $exemplarService = null,
        private ?MoveAndShapeSampler $sampler = null,
        private ?OpenRouterAiProvider $openRouter = null,
    ) {}

    /**
     * Unified human-voice drafting across Opportunities, Inline Copilot, Campaign Comments, and Reply Triage.
     *
     * @param  array{
     *     surface: string,
     *     platform?: string,
     *     team_id?: ?int,
     *     user_id?: ?int,
     *     account_key?: ?string,
     *     target_type?: ?string,
     *     target_id?: ?int,
     *     post_text?: string,
     *     post_author?: ?string,
     *     post_url?: ?string,
     *     subforum_or_topic?: ?string,
     *     top_comments?: array<int, string>,
     *     thread_context?: ?string,
     *     post_tone?: ?string,
     *     offer_context?: ?string,
     *     include_offer?: bool,
     *     custom_instruction?: ?string,
     *     variants?: int,
     *     headless?: bool,
     *     max_chars?: ?int,
     *     images?: array<int, array{data: string, mime_type: string}>,
     *     exclude_moves?: array<int, string>,
     * }  $params
     * @return array{
     *     draft: string,
     *     options: array<int, array{text: string, move_id: string, label: string}>,
     *     generation_log_id: ?int,
     *     move_id: string,
     *     model: string,
     *     exemplar_ids: array<int, int>
     * }
     */
    public function draft(array $params): array
    {
        $surface = (string) ($params['surface'] ?? AiGenerationLog::SURFACE_OPPORTUNITY_COMMENT);
        $platform = strtolower(trim((string) ($params['platform'] ?? 'linkedin'))) ?: 'linkedin';
        $teamId = array_key_exists('team_id', $params)
            ? ($params['team_id'] !== null ? (int) $params['team_id'] : null)
            : $this->resolveTeamId();
        $userId = array_key_exists('user_id', $params)
            ? ($params['user_id'] !== null ? (int) $params['user_id'] : null)
            : (auth()->id() ? (int) auth()->id() : null);
        $accountKey = isset($params['account_key']) ? trim((string) $params['account_key']) : null;
        $variants = ((int) ($params['variants'] ?? 3)) === 1 ? 1 : 3;
        $headless = (bool) ($params['headless'] ?? ($surface === AiGenerationLog::SURFACE_CAMPAIGN_COMMENT));
        $postTone = isset($params['post_tone']) ? (string) $params['post_tone'] : null;

        $bucket = in_array($surface, [
            AiGenerationLog::SURFACE_OPPORTUNITY_DM,
            AiGenerationLog::SURFACE_INBOUND_REPLY,
        ], true) ? VoiceExemplar::BUCKET_DIRECT : VoiceExemplar::BUCKET_PUBLIC;

        $sampler = $this->sampler ?? app(MoveAndShapeSampler::class);
        $exemplarService = $this->exemplarService ?? app(VoiceExemplarService::class);

        $sample = $sampler->sample(
            $teamId,
            $userId,
            $platform,
            $variants,
            $postTone,
            $accountKey,
            is_array($params['exclude_moves'] ?? null) ? $params['exclude_moves'] : []
        );
        $slots = $sample['slots'];
        $exemplars = $exemplarService->resolveForDraft($teamId, $userId, $bucket, 3, $sample['recent_exemplar_ids']);
        $exemplarIds = array_values(array_filter(array_map(fn (array $e) => $e['id'], $exemplars), fn ($id) => $id !== null));

        $result = $this->generateWithProvider($params, $surface, $platform, $bucket, $slots, $exemplars, $variants, $headless);

        // Headless single-variant safety: if cliché/opener lint trips, resample once with a different move.
        if (
            $headless
            && $variants === 1
            && ! empty($result['options'][0]['text'])
            && ! $this->passesNoveltyLint($result['options'][0]['text'], $surface, $sample['recent_openers'])
        ) {
            $firstMove = $slots[0]['id'] ?? '';
            $retrySample = $sampler->sample($teamId, $userId, $platform, 1, $postTone, $accountKey, array_filter([$firstMove]));
            if (! empty($retrySample['slots'])) {
                $retryResult = $this->generateWithProvider(
                    $params,
                    $surface,
                    $platform,
                    $bucket,
                    $retrySample['slots'],
                    $exemplars,
                    1,
                    true
                );
                if (! empty($retryResult['options'][0]['text'])) {
                    $slots = $retrySample['slots'];
                    $result = $retryResult;
                }
            }
        }

        $options = $result['options'];
        $primaryText = $options[0]['text'] ?? '';
        $primaryMove = $options[0]['move_id'] ?? ($slots[0]['id'] ?? 'blunt_take');

        $logId = $this->persistGenerationLog([
            'team_id' => $teamId,
            'user_id' => $userId,
            'surface' => $surface,
            'platform' => $platform,
            'account_key' => $accountKey,
            'target_type' => $params['target_type'] ?? null,
            'target_id' => isset($params['target_id']) ? (int) $params['target_id'] : null,
            'model' => $result['model'],
            'post_tone' => $postTone,
            'move_id' => $primaryMove,
            'shape_id' => $variants === 3 ? '3_pack' : 'single',
            'exemplar_ids_json' => $exemplarIds,
            'options_json' => $options,
            'selected_option_index' => 0,
            'raw_draft' => $primaryText,
            'outcome' => AiGenerationLog::OUTCOME_PENDING,
        ]);

        return [
            'draft' => $primaryText,
            'options' => $options,
            'generation_log_id' => $logId,
            'move_id' => $primaryMove,
            'model' => $result['model'],
            'exemplar_ids' => $exemplarIds,
        ];
    }

    /**
     * Record the user's real outcome / edited final text and auto-promote high-signal rewrites.
     */
    public function recordOutcome(
        int $logId,
        string $outcome,
        ?string $finalSentText = null,
        ?int $selectedOptionIndex = null
    ): ?AiGenerationLog {
        $table = (new AiGenerationLog)->getTable();
        if (! Schema::hasTable($table)) {
            return null;
        }

        $log = AiGenerationLog::withoutGlobalScope(BelongsToTeamsScope::class)->find($logId);
        if (! $log) {
            return null;
        }

        $baseline = $log->raw_draft;
        if ($selectedOptionIndex !== null && is_array($log->options_json) && isset($log->options_json[$selectedOptionIndex]['text'])) {
            $baseline = (string) $log->options_json[$selectedOptionIndex]['text'];
        }

        $editDistance = null;
        $resolvedOutcome = $outcome;
        if ($finalSentText !== null && trim($finalSentText) !== '') {
            $editDistance = AiGenerationLog::computeNormalizedEditDistance($baseline, $finalSentText);
            if ($outcome === AiGenerationLog::OUTCOME_SENT_UNEDITED && $editDistance >= 0.15) {
                $resolvedOutcome = AiGenerationLog::OUTCOME_SENT_EDITED;
            } elseif ($outcome === AiGenerationLog::OUTCOME_SENT_EDITED && $editDistance < 0.05) {
                $resolvedOutcome = AiGenerationLog::OUTCOME_SENT_UNEDITED;
            }
        }

        $log->update([
            'selected_option_index' => $selectedOptionIndex ?? $log->selected_option_index,
            'final_sent_text' => $finalSentText !== null ? trim($finalSentText) : $log->final_sent_text,
            'edit_distance' => $editDistance ?? $log->edit_distance,
            'outcome' => $resolvedOutcome,
            'acted_at' => now(),
        ]);

        if ($resolvedOutcome === AiGenerationLog::OUTCOME_SENT_EDITED) {
            ($this->exemplarService ?? app(VoiceExemplarService::class))->maybePromoteEditedSend($log->fresh());
        }

        return $log->fresh();
    }

    /**
     * @param  array<int, string>  $recentOpeners
     */
    public function passesNoveltyLint(string $text, string $surface, array $recentOpeners = []): bool
    {
        if ($surface === AiGenerationLog::SURFACE_INBOUND_REPLY) {
            return true;
        }
        if (preg_match(self::CLICHE_REGEX, $text) === 1) {
            return false;
        }
        $opener = MoveAndShapeSampler::extractOpener($text);
        if ($opener !== '' && in_array($opener, $recentOpeners, true)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<int, array{id: string, label: string, asks_question: bool, order: int, instruction: string}>  $slots
     * @param  array<int, array{id: ?int, body: string, origin: string}>  $exemplars
     * @return array{options: array<int, array{text: string, move_id: string, label: string}>, model: string}
     */
    protected function generateWithProvider(
        array $params,
        string $surface,
        string $platform,
        string $bucket,
        array $slots,
        array $exemplars,
        int $variants,
        bool $headless
    ): array {
        [$provider, $chatOptions] = $this->resolveWritingProvider($params);

        if (! $provider || ! $provider->isConfigured()) {
            return [
                'options' => $this->deterministicFallbackOptions($slots, $platform),
                'model' => 'deterministic-fallback',
            ];
        }

        $systemPrompt = $this->buildSystemPrompt($surface, $platform, $bucket, $exemplars, $variants, $headless, $params);
        $userText = $this->buildUserPrompt($params, $surface, $platform, $slots, $variants);

        $userContent = $userText;
        $images = is_array($params['images'] ?? null) ? $params['images'] : [];
        if (count($images) > 0) {
            $blocks = [['type' => 'text', 'text' => $userText]];
            foreach (array_slice($images, 0, 3) as $img) {
                $blocks[] = [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:'.$img['mime_type'].';base64,'.$img['data']],
                ];
            }
            $userContent = $blocks;
        }

        try {
            $reply = $provider->chat([
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userContent],
            ], $chatOptions);

            $raw = trim((string) ($reply['content'] ?? ''));
            $model = (string) ($reply['model'] ?? ($chatOptions['model'] ?? 'unknown'));
            $parsedOptions = $this->parseOptions($raw, $slots, $variants, $headless, $params['max_chars'] ?? null);

            if ($parsedOptions !== []) {
                return ['options' => $parsedOptions, 'model' => $model];
            }
        } catch (Throwable $e) {
            Log::warning('VoiceDraftingEngine generation failed; using fallback.', [
                'surface' => $surface,
                'platform' => $platform,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'options' => $this->deterministicFallbackOptions($slots, $platform),
            'model' => 'deterministic-fallback',
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: ?AiProviderInterface, 1: array<string, mixed>}
     */
    protected function resolveWritingProvider(array $params): array
    {
        $chatOptions = [
            'temperature' => 0.85,
            'max_tokens' => ((int) ($params['variants'] ?? 3)) === 1 ? 220 : 480,
        ];

        // If a provider was explicitly injected (e.g., unit tests or custom binding), respect it first.
        if ($this->ai !== null) {
            return [$this->ai, $chatOptions];
        }

        // Prefer OpenRouter frontier writing model when configured (unless images require vision routing).
        $writingModel = trim((string) config('laravel-crm.alchemy_ai.writing_model', 'openai/gpt-4.1-mini'));
        $openRouter = $this->openRouter ?? new OpenRouterAiProvider;
        if ($writingModel !== '' && $openRouter->isConfigured()) {
            if (empty($params['images'])) {
                $chatOptions['model'] = $writingModel;
            }

            return [$openRouter, $chatOptions];
        }

        return [app(AiProviderInterface::class), $chatOptions];
    }

    /**
     * @param  array<int, array{id: ?int, body: string, origin: string}>  $exemplars
     * @param  array<string, mixed>  $params
     */
    protected function buildSystemPrompt(
        string $surface,
        string $platform,
        string $bucket,
        array $exemplars,
        int $variants,
        bool $headless,
        array $params
    ): string {
        $sampleLines = array_map(fn (array $e): string => '- '.$e['body'], $exemplars);
        $targetLabel = $bucket === VoiceExemplar::BUCKET_DIRECT ? '1-to-1 direct messages' : 'social media comments';

        $lines = [
            "You ghostwrite {$targetLabel} for a real human. Match the natural spoken rhythm, sentence length, directness, and register of the user's real samples below.",
            'PRINCIPLES OF EFFECTIVE COMMENTING:',
            '- ZERO BOOK-REPORT VOICE: never summarize the post in third person or write corporate LinkedIn polish, bumper-sticker slogans, "Think of X like Y" formulas, or fake empathy ("I\'ve been in your shoes").',
            '- Never exaggerate slang or force catchphrases that are not earned; let the natural cadence of the samples guide you.',
            '- Borrow ONLY cadence and voice from the samples. NEVER reuse their specific topics, names, companies, or stories, and NEVER invent personal anecdotes.',
            '- Never include hashtags, raw URLs, markdown bold, or em-dashes.',
        ];

        if ($headless) {
            $lines[] = '- Keep language platform-safe for unattended posting: direct and human, but avoid profanity or personal attacks.';
        } else {
            $lines[] = '- Any bluntness or edge targets ideas, broken workflows, or tools — never personal harassment against the author.';
        }

        if (! empty($params['include_offer']) && ! empty($params['offer_context'])) {
            $lines[] = '- Only mention what the user builds if directly relevant to the post/message, in plain human language (zero ad copy).';
            $lines[] = 'USER OFFER CONTEXT (facts only): '.mb_substr(trim((string) $params['offer_context']), 0, 500, 'UTF-8');
        } else {
            $lines[] = '- STRICT NON-PROMOTION RULE: zero sales pitch and zero product mention.';
        }

        $voiceProfile = is_array($params['voice_profile'] ?? null) ? $params['voice_profile'] : [];
        if (! empty($voiceProfile['tone'])) {
            $lines[] = 'Voice tone preference: '.trim((string) $voiceProfile['tone']);
        }
        if (! empty($voiceProfile['voice_samples']) && is_array($voiceProfile['voice_samples'])) {
            foreach (array_slice($voiceProfile['voice_samples'], 0, 3) as $vs) {
                $vsTrim = trim((string) $vs);
                if ($vsTrim !== '') {
                    $sampleLines[] = '- '.$vsTrim;
                }
            }
        }

        $brandVoice = is_array($params['brand_voice_profile'] ?? null) ? $params['brand_voice_profile'] : [];
        if (! empty($brandVoice['gold_examples']) && is_array($brandVoice['gold_examples'])) {
            foreach (array_slice($brandVoice['gold_examples'], 0, 3) as $ge) {
                $geTrim = trim((string) $ge);
                if ($geTrim !== '') {
                    $sampleLines[] = '- '.$geTrim;
                }
            }
        }

        $guardrails = is_array($params['guardrails'] ?? null) ? $params['guardrails'] : [];
        if (! empty($guardrails['banned_openers']) && is_array($guardrails['banned_openers'])) {
            $lines[] = 'Banned openers (never start with): '.implode(', ', array_slice($guardrails['banned_openers'], 0, 15));
        }
        if (! empty($guardrails['banned_words']) && is_array($guardrails['banned_words'])) {
            $lines[] = 'Banned words (never use): '.implode(', ', array_slice($guardrails['banned_words'], 0, 20));
        }
        if (! empty($guardrails['lowercase_only_on_x']) && in_array($platform, ['x', 'twitter'], true)) {
            $lines[] = '- Platform style on X: write in casual lowercase only.';
        }

        if ($variants === 3) {
            $lines[] = '- Return ONLY valid JSON: {"options": ["reply 1", "reply 2", "reply 3"]} with NO markdown fences, NO labels, and NO extra keys.';
            $lines[] = '- All 3 replies MUST take completely different angles, start with different opening words, and vary in rhythm.';
        } else {
            $lines[] = '- Return ONLY the final reply text with no quotes, labels, or explanation.';
        }

        $lines[] = '';
        $lines[] = '<voice_rhythm_only>';
        $lines[] = implode("\n", $sampleLines);
        $lines[] = '</voice_rhythm_only>';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<int, array{id: string, label: string, asks_question: bool, order: int, instruction: string}>  $slots
     */
    protected function buildUserPrompt(array $params, string $surface, string $platform, array $slots, int $variants): string
    {
        $parts = ["Platform: {$platform}"];

        if (! empty($params['subforum_or_topic'])) {
            $parts[] = 'Community / Topic: '.trim((string) $params['subforum_or_topic']);
        }
        if (! empty($params['post_author'])) {
            $parts[] = 'Author: '.trim((string) $params['post_author']);
        }
        if (! empty($params['thread_context'])) {
            $parts[] = "Conversation Thread:\n".mb_substr(trim((string) $params['thread_context']), 0, 1500, 'UTF-8');
        }
        if (! empty($params['post_text'])) {
            $parts[] = "Post / Message:\n".mb_substr(trim((string) $params['post_text']), 0, 1500, 'UTF-8');
        }
        if (! empty($params['top_comments']) && is_array($params['top_comments'])) {
            $parts[] = "Existing comments (do not repeat):\n- ".implode("\n- ", array_slice($params['top_comments'], 0, 4));
        }
        if (! empty($params['custom_instruction'])) {
            $parts[] = 'Specific user direction: '.trim((string) $params['custom_instruction']);
        }

        if ($variants === 3) {
            $slotLines = [];
            foreach ($slots as $i => $slot) {
                $slotLines[] = ($i + 1).') '.$slot['instruction'];
            }
            $parts[] = "Write 3 genuinely different ways this person would reply:\n".implode("\n", $slotLines);
        } else {
            $slot = $slots[0] ?? ['instruction' => 'Write 1 natural spoken reply (1-2 sentences).'];
            $parts[] = 'Approach: '.$slot['instruction'];
            if (! empty($params['max_chars'])) {
                $parts[] = 'Strictly under '.(int) $params['max_chars'].' characters.';
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param  array<int, array{id: string, label: string, asks_question: bool, order: int, instruction: string}>  $slots
     * @return array<int, array{text: string, move_id: string, label: string}>
     */
    protected function parseOptions(string $raw, array $slots, int $variants, bool $headless, ?int $maxChars): array
    {
        $clean = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $raw));
        $texts = [];

        if ($variants === 3) {
            $decoded = json_decode($clean, true);
            if (is_array($decoded) && is_array($decoded['options'] ?? null)) {
                foreach ($decoded['options'] as $item) {
                    $t = is_array($item) ? (string) ($item['text'] ?? '') : (string) $item;
                    $t = $this->cleanDraftText($t, $headless, $maxChars);
                    if ($t !== '') {
                        $texts[] = $t;
                    }
                }
            } elseif (str_contains($clean, '===')) {
                foreach (explode('===', $clean) as $part) {
                    $t = $this->cleanDraftText($part, $headless, $maxChars);
                    if ($t !== '') {
                        $texts[] = $t;
                    }
                }
            } elseif ($clean !== '') {
                $t = $this->cleanDraftText($clean, $headless, $maxChars);
                if ($t !== '') {
                    $texts[] = $t;
                }
            }
        } else {
            $decoded = json_decode($clean, true);
            $single = is_array($decoded) && isset($decoded['options'][0])
                ? (is_array($decoded['options'][0]) ? (string) ($decoded['options'][0]['text'] ?? '') : (string) $decoded['options'][0])
                : $clean;
            $t = $this->cleanDraftText($single, $headless, $maxChars);
            if ($t !== '') {
                $texts[] = $t;
            }
        }

        $options = [];
        foreach (array_slice($texts, 0, $variants) as $idx => $txt) {
            $slot = $slots[$idx] ?? $slots[0] ?? ['id' => 'blunt_take', 'label' => 'Direct Take'];
            $options[] = [
                'text' => $txt,
                'move_id' => (string) $slot['id'],
                'label' => (string) $slot['label'],
            ];
        }

        return $options;
    }

    protected function cleanDraftText(string $text, bool $headless, ?int $maxChars): string
    {
        $clean = trim(trim($text), "\"'");
        // Strip AI-slop praise openers, markdown emphasis, em-dashes, hashtags, and decorative emojis.
        $clean = (string) preg_replace('/^(?:great post|love this|awesome post|spot on|well said)[!.,:\s-]+/iu', '', $clean);
        $clean = str_replace(['**', '__', '—', '–'], ['', '', ', ', ', '], $clean);
        $clean = (string) preg_replace('/(?<!\S)#[A-Za-z0-9_]+/u', '', $clean);
        $clean = (string) preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]+/u', '', $clean);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        if ($headless) {
            $clean = trim((string) preg_replace(self::HEADLESS_PROFANITY_REGEX, 'stuff', $clean));
        }

        if ($maxChars !== null && $maxChars > 20 && mb_strlen($clean, 'UTF-8') > $maxChars) {
            $slice = mb_substr($clean, 0, $maxChars - 3, 'UTF-8');
            $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
            if ($lastSpace !== false && $lastSpace > (int) (($maxChars - 3) * 0.6)) {
                $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
            }
            $clean = rtrim($slice, " \t\n\r\0\x0B.,;:").'...';
        }

        return $clean;
    }

    /**
     * @param  array<int, array{id: string, label: string}>  $slots
     * @return array<int, array{text: string, move_id: string, label: string}>
     */
    protected function deterministicFallbackOptions(array $slots, string $platform): array
    {
        $fallbacks = [
            'Most teams keep stacking tools when the real bottleneck is one messy handoff nobody owns.',
            'Honest take — half the time cutting one manual step beats buying another dashboard.',
            'Curious what part of that flow actually breaks first when volume spikes?',
        ];

        $out = [];
        foreach ($slots as $idx => $slot) {
            $out[] = [
                'text' => $fallbacks[$idx % count($fallbacks)],
                'move_id' => (string) $slot['id'],
                'label' => (string) $slot['label'],
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function persistGenerationLog(array $attributes): ?int
    {
        $table = (new AiGenerationLog)->getTable();
        if (! Schema::hasTable($table)) {
            return null;
        }

        try {
            $log = AiGenerationLog::withoutGlobalScope(BelongsToTeamsScope::class)->create($attributes);

            return (int) $log->id;
        } catch (Throwable) {
            return null;
        }
    }

    protected function resolveTeamId(): ?int
    {
        $user = auth()->user();
        if ($user && ! empty($user->current_team_id)) {
            return (int) $user->current_team_id;
        }

        return null;
    }
}
