<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Contracts\AiProviderInterface;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Agent\TelegramBotService;

class RedditWarmHandoffService
{
    public function __construct(
        private ?RedditGuardrailService $guardrail = null,
        private ?AiProviderInterface $ai = null,
        private ?TelegramBotService $telegram = null,
    ) {}

    /**
     * Auto-promote a warm Reddit replier into a CRM Lead, attribute to the linked campaign,
     * pre-draft both a public in-thread reply and a 1:1 DM opener, and fire a Telegram alert.
     *
     * @return array{lead: ?Lead, reply_followup_draft: string, dm_opener_draft: string, telegram_sent: bool}
     */
    public function handleWarmReply(
        Opportunity $opportunity,
        string $replyAuthor,
        string $replySnippet,
        Carbon $repliedAt
    ): array {
        $guardrail = $this->guardrail ?? app(RedditGuardrailService::class);
        $username = $guardrail->normalizeRedditUsername($replyAuthor);
        $handleLabel = $username !== null ? 'u/'.$username : trim($replyAuthor);
        $profileUrl = $username !== null ? $guardrail->buildRedditProfileUrl($username) : null;
        $subreddit = $opportunity->resolvedSubreddit();
        $subLabel = $subreddit !== null ? 'r/'.$subreddit : 'Reddit';

        $hadLeadBefore = $opportunity->lead_id !== null;
        $lead = $this->resolveOrCreateRedditLead($opportunity, $handleLabel, $profileUrl, $subLabel, $replySnippet);

        $drafts = $this->generateHandoffDrafts($opportunity, $handleLabel, $subLabel, $replySnippet);

        $updates = [
            'reply_followup_draft' => $drafts['reply_followup_draft'],
            'dm_draft' => $drafts['dm_opener_draft'],
        ];

        if ($lead !== null) {
            $updates['lead_id'] = $lead->id;
            if (! in_array($opportunity->status, [Opportunity::STATUS_PROMOTED, Opportunity::STATUS_DISMISSED], true)) {
                $updates['status'] = Opportunity::STATUS_PROMOTED;
                $updates['stage_reason'] = Opportunity::REASON_AUTO_PROMOTED_CONVERSATION;
                $updates['auto_promoted_at'] = $opportunity->auto_promoted_at ?? now();
            }
        }

        $opportunity->update($updates);

        $campaign = $this->resolveLinkedCampaign($opportunity);
        if ($campaign !== null && ! $hadLeadBefore) {
            $campaign->increment('replied_count');
        }

        $telegramSent = $this->sendHotReplyTelegramAlert(
            $opportunity,
            $campaign,
            $handleLabel,
            $subLabel,
            $replySnippet,
            $repliedAt
        );

        return [
            'lead' => $lead,
            'reply_followup_draft' => $drafts['reply_followup_draft'],
            'dm_opener_draft' => $drafts['dm_opener_draft'],
            'telegram_sent' => $telegramSent,
        ];
    }

    /**
     * Record that the operator sent a 1:1 Reddit Chat/DM to the warm prospect.
     */
    public function markDmSent(Opportunity $opportunity, ?string $sentText = null): ?OutreachActivity
    {
        $now = now();
        $alreadySent = $opportunity->dm_sent_at !== null;

        $opportunity->update([
            'dm_sent_at' => $opportunity->dm_sent_at ?? $now,
        ]);

        $campaign = $this->resolveLinkedCampaign($opportunity);
        if ($campaign !== null && ! $alreadySent) {
            $campaign->increment('dms_sent_count');
        }

        if (! Schema::hasTable((new OutreachActivity)->getTable())) {
            return null;
        }

        $recipientHandle = trim((string) ($opportunity->last_reply_author ?: $opportunity->author_handle ?: 'u/redditor'));
        $body = trim((string) ($sentText ?: $opportunity->dm_draft ?: 'Sent 1:1 Reddit DM after warm thread reply.'));
        $contentHash = hash('sha256', implode('|', [
            'reddit_dm_sent',
            $opportunity->id,
            strtolower($recipientHandle),
            $body,
            $now->format('Y-m-d H:i'),
        ]));

        return OutreachActivity::withoutGlobalScopes()->create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $opportunity->team_id,
            'lead_id' => $opportunity->lead_id,
            'platform' => LinkedinCampaign::PLATFORM_REDDIT,
            'activity_type' => 'dm_sent',
            'actor' => 'operator',
            'direction' => 'outbound',
            'source' => 'reddit_hitl_handoff',
            'sender_name' => $recipientHandle,
            'sender_handle' => $recipientHandle,
            'thread_url' => $opportunity->comment_url ?: $opportunity->source_url,
            'body' => Str::limit($body, 2000, ''),
            'content_hash' => $contentHash,
            'metadata' => [
                'opportunity_id' => $opportunity->id,
                'campaign_id' => $campaign?->id,
                'subreddit' => $opportunity->resolvedSubreddit(),
            ],
            'occurred_at' => $now,
        ]);
    }

    protected function resolveOrCreateRedditLead(
        Opportunity $opportunity,
        string $handleLabel,
        ?string $profileUrl,
        string $subLabel,
        string $replySnippet
    ): ?Lead {
        if (! Schema::hasTable((new Lead)->getTable())) {
            return null;
        }

        if ($opportunity->lead_id !== null) {
            $existing = Lead::withoutGlobalScopes()->find($opportunity->lead_id);
            if ($existing !== null) {
                return $existing;
            }
        }

        if ($profileUrl !== null) {
            $existingByProfile = Lead::withoutGlobalScopes()
                ->when($opportunity->team_id !== null, fn ($q) => $q->where('team_id', $opportunity->team_id))
                ->where('description', 'like', '%'.$profileUrl.'%')
                ->first();

            if ($existingByProfile !== null) {
                return $existingByProfile;
            }
        }

        $person = null;
        if (Schema::hasTable((new Person)->getTable())) {
            $person = Person::create([
                'external_id' => (string) Str::uuid(),
                'team_id' => $opportunity->team_id,
                'first_name' => mb_substr($handleLabel, 0, 100),
                'user_owner_id' => $opportunity->user_id,
                'user_created_id' => $opportunity->user_id,
            ]);
        }

        return Lead::create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $opportunity->team_id,
            'person_id' => $person?->id,
            'title' => mb_substr("{$handleLabel} — {$subLabel} Warm Reply", 0, 250),
            'description' => trim(implode("\n", array_filter([
                "Reddit Prospect: {$handleLabel}",
                $profileUrl !== null ? "Reddit Profile: {$profileUrl}" : null,
                "Subreddit: {$subLabel}",
                "Thread: {$opportunity->source_url}",
                $opportunity->comment_url ? "Comment: {$opportunity->comment_url}" : null,
                "\nWarm Reply:\n".Str::limit(trim($replySnippet), 500),
            ]))),
            'user_owner_id' => $opportunity->user_id,
            'user_created_id' => $opportunity->user_id,
        ]);
    }

    /**
     * @return array{reply_followup_draft: string, dm_opener_draft: string}
     */
    protected function generateHandoffDrafts(
        Opportunity $opportunity,
        string $handleLabel,
        string $subLabel,
        string $replySnippet
    ): array {
        $topic = Str::limit(trim((string) ($opportunity->title ?: $opportunity->matched_keyword ?: 'the thread')), 80);
        $fallbackFollowup = "Good question — the main thing that moved the needle for us was fixing the root setup step by step before scaling volume. Happy to share the exact checklist/breakdown via DM if that would be useful.";
        $fallbackDm = "Hey {$handleLabel}, saw your reply on the {$subLabel} thread about \"{$topic}\". Happy to share the exact breakdown we used if you're still working through it — what part is giving you the most trouble right now?";

        $ai = $this->ai;
        if ($ai === null && app()->bound(AiProviderInterface::class)) {
            $ai = app(AiProviderInterface::class);
        }

        if ($ai === null) {
            return [
                'reply_followup_draft' => $fallbackFollowup,
                'dm_opener_draft' => $fallbackDm,
            ];
        }

        try {
            $prompt = "You are helping a founder respond to a warm Reddit reply in {$subLabel}.\n"
                ."Thread title: {$topic}\n"
                ."Our original comment: ".Str::limit((string) ($opportunity->ai_draft ?? ''), 400)."\n"
                ."Prospect ({$handleLabel}) replied: ".Str::limit($replySnippet, 400)."\n\n"
                ."Return strict JSON with two keys:\n"
                ."1. \"reply_followup_draft\": A candid, helpful 2-3 sentence public Reddit reply answering their point with ZERO URLs, ZERO product pitching, ending with a soft permission pivot (e.g. happy to DM the breakdown if helpful).\n"
                ."2. \"dm_opener_draft\": A short, human 2-sentence 1:1 Reddit Chat/DM opener referencing the {$subLabel} thread and asking one low-friction clarifying question.";

            $raw = trim((string) $ai->complete($prompt, [
                'temperature' => 0.4,
                'max_tokens' => 350,
            ]));

            if (preg_match('/\{.*\}/s', $raw, $m) === 1) {
                $decoded = json_decode($m[0], true);
                if (is_array($decoded)) {
                    $followup = trim((string) ($decoded['reply_followup_draft'] ?? ''));
                    $dm = trim((string) ($decoded['dm_opener_draft'] ?? ''));
                    if ($followup !== '' && $dm !== '') {
                        return [
                            'reply_followup_draft' => $followup,
                            'dm_opener_draft' => $dm,
                        ];
                    }
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly to deterministic drafts.
        }

        return [
            'reply_followup_draft' => $fallbackFollowup,
            'dm_opener_draft' => $fallbackDm,
        ];
    }

    protected function resolveLinkedCampaign(Opportunity $opportunity): ?LinkedinCampaign
    {
        $opportunity->loadMissing('opportunitySearch');
        $campaignId = $opportunity->opportunitySearch?->linkedin_campaign_id;
        if ($campaignId === null) {
            return null;
        }

        return LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)->find($campaignId);
    }

    protected function sendHotReplyTelegramAlert(
        Opportunity $opportunity,
        ?LinkedinCampaign $campaign,
        string $handleLabel,
        string $subLabel,
        string $replySnippet,
        Carbon $repliedAt
    ): bool {
        $token = trim((string) config('laravel-crm.agent.telegram_bot_token', ''));
        $adminChatId = trim((string) config('laravel-crm.agent.telegram_admin_chat_id', ''));
        if ($token === '' || $adminChatId === '') {
            return false;
        }

        try {
            $telegram = $this->telegram ?? app(TelegramBotService::class);
            $campaignLine = $campaign !== null ? "Campaign: {$campaign->name}\n" : '';
            $text = "Warm Reddit Reply ({$subLabel})\n"
                .$campaignLine
                ."From: {$handleLabel} ({$repliedAt->diffForHumans()})\n"
                .'Reply: "'.Str::limit(trim($replySnippet), 220)."\"\n"
                .'Thread: '.($opportunity->comment_url ?: $opportunity->source_url);

            return $telegram->sendAlertToAdmin($text);
        } catch (\Throwable) {
            return false;
        }
    }
}
