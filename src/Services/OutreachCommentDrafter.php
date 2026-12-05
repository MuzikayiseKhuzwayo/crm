<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\Http;
use Throwable;
use VentureDrake\LaravelCrm\Contracts\OutreachCommentDrafterInterface;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachCommentDrafter implements OutreachCommentDrafterInterface
{
    public const MAX_COMMENT_LENGTH = 280;

    public function draft(
        LinkedinCampaignRecipient $recipient,
        string $platform,
        string $postText,
        ?string $postAuthor = null,
        ?string $postUrl = null
    ): array {
        $campaign = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->find($recipient->linkedin_campaign_id);

        $persona = $this->resolvePersona($campaign?->brand_persona);
        $recipient->loadMissing(['lead.organization', 'lead.person', 'person.organization']);

        $person = $recipient->person ?? $recipient->lead?->person;
        $organization = $recipient->lead?->organization ?? $person?->organization;

        $leadContext = [
            'author' => trim((string) ($postAuthor ?: $person?->name ?: '')),
            'company' => trim((string) ($organization?->name ?? '')),
            'title' => trim((string) ($person?->title ?? $recipient->lead?->title ?? '')),
            'platform' => strtolower(trim($platform ?: ($campaign?->effectivePlatform() ?? LinkedinCampaign::PLATFORM_LINKEDIN))),
            'post_url' => trim((string) ($postUrl ?? '')),
        ];

        $provider = strtolower((string) config('laravel-crm.outreach_ai.provider', 'gemini'));
        $apiKey = trim((string) (config('laravel-crm.outreach_ai.api_key') ?? ''));

        if ($apiKey !== '') {
            try {
                $liveDraft = $provider === 'openai'
                    ? $this->callOpenAi($apiKey, $persona, $postText, $leadContext)
                    : $this->callGemini($apiKey, $persona, $postText, $leadContext);

                if ($liveDraft !== null && trim($liveDraft) !== '') {
                    return [
                        'draft' => $this->enforceLimit($liveDraft),
                        'persona' => $persona,
                        'source' => 'live',
                    ];
                }
            } catch (Throwable) {
                // Fall back deterministically when external LLM provider is unavailable.
            }
        }

        return [
            'draft' => $this->enforceLimit($this->deterministicFallback($persona, $postText, $leadContext)),
            'persona' => $persona,
            'source' => 'fallback',
        ];
    }

    protected function resolvePersona(?string $brandPersona): string
    {
        $normalized = strtolower(trim((string) ($brandPersona ?? '')));

        if ($normalized === LinkedinCampaign::PERSONA_DUBSTRATA || str_contains($normalized, 'dubstrata')) {
            return LinkedinCampaign::PERSONA_DUBSTRATA;
        }

        if ($normalized === LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA || str_contains($normalized, 'techfusion')) {
            return LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA;
        }

        return $normalized !== '' ? $normalized : LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA;
    }

    /**
     * @param  array<string, string>  $leadContext
     */
    protected function buildSystemPrompt(string $persona, string $platform = '', bool $isReplyBridge = false): string
    {
        if ($platform === LinkedinCampaign::PLATFORM_SKOOL) {
            if ($isReplyBridge) {
                return 'You are a helpful peer inside a Skool builder community. '
                    .'Write a warm Turn-2 reply to someone who just replied to your comment (strictly <= 280 characters, no hashtags, no emojis, no links). '
                    .'Acknowledge their point in 1 sentence, add 1 concrete takeaway, and offer a relaxed, low-pressure bridge to continue in chat if useful.';
            }

            return 'You are a helpful peer inside a Skool builder community. '
                .'Write a concise Turn-1 open-loop comment (strictly <= 280 characters, no hashtags, no emojis, no pitch, no links). '
                .'Lead with 1 specific, practical observation tied directly to the post and end with 1 low-friction question that invites a quick reply.';
        }

        if ($persona === LinkedinCampaign::PERSONA_DUBSTRATA) {
            return 'You are a senior quantitative researcher and market-microstructure engineer at Dubstrata. '
                .'Write a single concise, non-salesy, high-signal technical comment (strictly <= 280 characters, no hashtags, no emojis, no pitch, no links) '
                .'that adds a sharp empirical or systems insight directly relevant to the post.';
        }

        return 'You are a pragmatic systems and business-automation engineer at Techfusion Automata. '
            .'Write a single concise, non-salesy, high-signal technical comment (strictly <= 280 characters, no hashtags, no emojis, no pitch, no links) '
            .'that adds a concrete workflow, reliability, or architecture insight directly relevant to the post.';
    }

    /**
     * @param  array<string, string>  $leadContext
     */
    protected function buildUserPrompt(string $postText, array $leadContext): string
    {
        $parts = [
            'Platform: '.$leadContext['platform'],
        ];

        if ($leadContext['author'] !== '') {
            $parts[] = 'Author: '.$leadContext['author'];
        }
        if ($leadContext['company'] !== '') {
            $parts[] = 'Company: '.$leadContext['company'];
        }
        if ($leadContext['title'] !== '') {
            $parts[] = 'Role: '.$leadContext['title'];
        }

        $parts[] = 'Post: '.mb_substr(trim($postText), 0, 1500, 'UTF-8');
        $parts[] = 'Reply with only the comment text (<= 280 chars).';

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, string>  $leadContext
     */
    protected function callGemini(string $apiKey, string $persona, string $postText, array $leadContext): ?string
    {
        $model = (string) config('laravel-crm.outreach_ai.model', 'gemini-2.5-flash');
        $baseUrl = rtrim((string) (config('laravel-crm.outreach_ai.base_url') ?: 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $timeout = max(3, (int) config('laravel-crm.outreach_ai.timeout_seconds', 15));

        $url = "{$baseUrl}/models/{$model}:generateContent?key=".urlencode($apiKey);

        $isReplyBridge = str_contains($postText, '[Reply to @');
        $response = Http::timeout($timeout)->post($url, [
            'systemInstruction' => [
                'parts' => [['text' => $this->buildSystemPrompt($persona, $leadContext['platform'] ?? '', $isReplyBridge)]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $this->buildUserPrompt($postText, $leadContext)]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.5,
                'maxOutputTokens' => 120,
            ],
        ]);

        if (! $response->successful()) {
            return null;
        }

        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');

        return is_string($text) ? trim($text) : null;
    }

    /**
     * @param  array<string, string>  $leadContext
     */
    protected function callOpenAi(string $apiKey, string $persona, string $postText, array $leadContext): ?string
    {
        $model = (string) config('laravel-crm.outreach_ai.model', 'gpt-4o-mini');
        $baseUrl = rtrim((string) (config('laravel-crm.outreach_ai.base_url') ?: 'https://api.openai.com/v1'), '/');
        $timeout = max(3, (int) config('laravel-crm.outreach_ai.timeout_seconds', 15));
        $isReplyBridge = str_contains($postText, '[Reply to @');

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->post("{$baseUrl}/chat/completions", [
                'model' => $model,
                'temperature' => 0.5,
                'max_tokens' => 120,
                'messages' => [
                    ['role' => 'system', 'content' => $this->buildSystemPrompt($persona, $leadContext['platform'] ?? '', $isReplyBridge)],
                    ['role' => 'user', 'content' => $this->buildUserPrompt($postText, $leadContext)],
                ],
            ]);

        if (! $response->successful()) {
            return null;
        }

        $text = data_get($response->json(), 'choices.0.message.content');

        return is_string($text) ? trim($text) : null;
    }

    /**
     * @param  array<string, string>  $leadContext
     */
    protected function deterministicFallback(string $persona, string $postText, array $leadContext): string
    {
        $topic = $this->extractTopicPhrase($postText);

        if ($persona === LinkedinCampaign::PERSONA_DUBSTRATA) {
            return $topic !== ''
                ? "Sharp observation on {$topic}. Separating structural signal from regime noise before acting is usually where the edge compounds."
                : 'Sharp breakdown. Separating structural signal from short-horizon noise before scaling execution is usually where the real edge holds up.';
        }

        return $topic !== ''
            ? "Solid point on {$topic}. The biggest lever we see in production is keeping the handoff deterministic and observable before adding more automation."
            : 'Solid point. The biggest lever in production workflows is keeping state transitions deterministic and observable before layering more automation.';
    }

    protected function extractTopicPhrase(string $postText): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', strip_tags($postText)));
        $clean = trim((string) preg_replace('#https?://\S+#i', '', $clean));

        if ($clean === '') {
            return '';
        }

        $words = preg_split('/\s+/', $clean) ?: [];
        $slice = array_slice($words, 0, 6);
        $phrase = rtrim(implode(' ', $slice), " \t\n\r\0\x0B.,;:!?\"'");

        return mb_strlen($phrase, 'UTF-8') >= 4 ? mb_substr($phrase, 0, 60, 'UTF-8') : '';
    }

    protected function enforceLimit(string $text): string
    {
        $normalized = trim((string) preg_replace('/\s+/', ' ', trim($text, " \t\n\r\0\x0B\"'")));

        if (mb_strlen($normalized, 'UTF-8') <= self::MAX_COMMENT_LENGTH) {
            return $normalized;
        }

        $slice = mb_substr($normalized, 0, self::MAX_COMMENT_LENGTH - 3, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');

        if ($lastSpace !== false && $lastSpace > (int) ((self::MAX_COMMENT_LENGTH - 3) * 0.6)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }

        return rtrim($slice, " \t\n\r\0\x0B.,;:").'...';
    }
}
