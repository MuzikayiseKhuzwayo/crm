<?php

namespace VentureDrake\LaravelCrm\Services;

use Throwable;
use VentureDrake\LaravelCrm\Contracts\OutreachCommentDrafterInterface;
use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\Ai\VoiceDraftingEngine;

class OutreachCommentDrafter implements OutreachCommentDrafterInterface
{
    public const MAX_COMMENT_LENGTH = 280;

    protected OutreachLlmClient $llmClient;

    public function __construct(?OutreachLlmClient $llmClient = null)
    {
        $this->llmClient = $llmClient ?? new OutreachLlmClient;
    }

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

        // Prefer unified VoiceDraftingEngine (headless, variants=1, recency-cooldown + profanity-safe) when configured.
        try {
            $voiceResult = app(VoiceDraftingEngine::class)->draft([
                'surface' => AiGenerationLog::SURFACE_CAMPAIGN_COMMENT,
                'platform' => $leadContext['platform'],
                'team_id' => $recipient->team_id ? (int) $recipient->team_id : ($campaign?->team_id ? (int) $campaign->team_id : null),
                'user_id' => $campaign?->user_owner_id ? (int) $campaign->user_owner_id : null,
                'account_key' => $campaign?->effectiveAccountKey(),
                'target_type' => LinkedinCampaignRecipient::class,
                'target_id' => (int) $recipient->id,
                'post_text' => $postText,
                'post_author' => $leadContext['author'] !== '' ? $leadContext['author'] : null,
                'post_url' => $leadContext['post_url'] !== '' ? $leadContext['post_url'] : null,
                'variants' => 1,
                'headless' => true,
                'max_chars' => in_array($leadContext['platform'], [LinkedinCampaign::PLATFORM_INSTAGRAM, LinkedinCampaign::PLATFORM_FACEBOOK], true) ? 140 : self::MAX_COMMENT_LENGTH,
            ]);

            if (($voiceResult['model'] ?? '') !== 'deterministic-fallback' && trim((string) ($voiceResult['draft'] ?? '')) !== '') {
                return [
                    'draft' => $this->enforceLimit($voiceResult['draft']),
                    'persona' => $persona,
                    'source' => 'live',
                ];
            }
        } catch (Throwable) {
            // Fall through to legacy OutreachLlmClient or deterministic fallback.
        }

        if ($this->llmClient->isConfigured()) {
            try {
                $isReplyBridge = str_contains($postText, '[Reply to @');
                $isShortSocialPlatform = in_array(
                    $leadContext['platform'],
                    [LinkedinCampaign::PLATFORM_INSTAGRAM, LinkedinCampaign::PLATFORM_FACEBOOK],
                    true
                );
                $liveDraft = $this->llmClient->chatText(
                    $this->buildSystemPrompt($persona, $leadContext['platform'], $isReplyBridge),
                    $this->buildUserPrompt($postText, $leadContext),
                    [
                        'temperature' => 0.5,
                        'max_tokens' => $isShortSocialPlatform ? 80 : 120,
                        'timeout_seconds' => max(60, (int) config('laravel-crm.outreach_ai.timeout_seconds', 30)),
                    ]
                );

                if ($liveDraft !== null && trim($liveDraft) !== '') {
                    return [
                        'draft' => $this->enforceLimit($liveDraft),
                        'persona' => $persona,
                        'source' => 'live',
                    ];
                }
            } catch (Throwable) {
                // Fall back deterministically when LLM provider is unavailable.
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

        if (in_array($platform, [LinkedinCampaign::PLATFORM_INSTAGRAM, LinkedinCampaign::PLATFORM_FACEBOOK], true)) {
            $platformName = $platform === LinkedinCampaign::PLATFORM_FACEBOOK ? 'Facebook' : 'Instagram';

            return "You are a friendly, genuine human commenting on a local business or creator {$platformName} post. "
                .'Write 1 short, warm, natural comment (strictly <= 140 characters, no pitch, no links, no hashtags, no B2B jargon) '
                .'that directly acknowledges the post topic with appropriate tone (respectful on memorial/community posts, upbeat on promotional or fun posts).';
        }

        if ($platform === 'hackernews') {
            return 'You are a pragmatic engineer commenting on Hacker News. '
                .'Write a concise, non-salesy, first-hand technical comment (strictly <= 280 characters, no hype, no hashtags, no emojis, no pitch, no links) '
                .'that adds a concrete architectural, operational, or measurement insight directly relevant to the thread.';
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
    protected function deterministicFallback(string $persona, string $postText, array $leadContext): string
    {
        if (in_array($leadContext['platform'] ?? '', [LinkedinCampaign::PLATFORM_INSTAGRAM, LinkedinCampaign::PLATFORM_FACEBOOK], true)) {
            $variants = [
                'Really appreciate you sharing this — great post!',
                'Thanks for sharing this update with everyone!',
                'Love seeing what your team has been sharing lately.',
                'Great update — appreciate you posting this!',
            ];
            $seed = ($leadContext['post_url'] ?? '').'|'.$postText;
            $index = abs(crc32($seed)) % count($variants);

            return $variants[$index];
        }

        $topic = $this->extractTopicPhrase($postText);

        if (($leadContext['platform'] ?? '') === 'hackernews') {
            return $topic !== ''
                ? "Interesting trade-off on {$topic}. In practice, making failure modes observable and idempotent up front usually saves far more time than optimizing the happy path."
                : 'Interesting trade-off. Making failure modes observable and idempotent up front usually saves far more time in production than optimizing the happy path.';
        }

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
