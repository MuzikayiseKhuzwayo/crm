<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;
use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Agent\TelegramBotService;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\Ai\VoiceDraftingEngine;

class OutreachReplyTriageService
{
    public const MODE_HITL = 'hitl';

    public const MODE_AUTONOMOUS = 'autonomous';

    public const SETTING_AUTONOMY_MODE_KEY = 'outreach_reply_autonomy_mode';

    protected const UNSUBSCRIBE_PATTERN = '/\b(unsubscribe|opt[\s-]?out|do not contact|don\'t contact|stop messaging|remove me|take me off|leave me alone|not interested.*remove)\b/i';

    protected const PRICING_LEGAL_PATTERN = '/\b(custom pricing|enterprise pricing|volume discount|discount|contract|nda|msa|sla|legal|terms of service|terms and conditions|gdpr|compliance|lawyer|attorney|procurement)\b/i';

    protected const ANGRY_SENTIMENT_PATTERN = '/\b(spam|spamming|scam|scammer|report you|reported|harass|harassment|block you|blocked|fuck|shit|bullshit|bs|annoying|stop emailing|stop spamming)\b/i';

    public function __construct(
        protected OutreachLlmClient $llmClient,
        protected TelegramBotService $telegram
    ) {}

    public function autonomyMode(): string
    {
        $override = $this->storedAutonomyModeOverride();
        if ($override !== null) {
            return $override;
        }

        $mode = strtolower(trim((string) config('laravel-crm.outreach_ai.reply_autonomy_mode', self::MODE_HITL)));

        return $mode === self::MODE_AUTONOMOUS ? self::MODE_AUTONOMOUS : self::MODE_HITL;
    }

    public function setAutonomyMode(string $mode, ?int $teamId = null): string
    {
        $normalized = strtolower(trim($mode)) === self::MODE_AUTONOMOUS
            ? self::MODE_AUTONOMOUS
            : self::MODE_HITL;

        if ($normalized === self::MODE_AUTONOMOUS) {
            $metrics = $this->approvalMetrics($teamId);
            if (! ($metrics['autonomy_unlocked'] ?? false)) {
                $target = number_format((float) ($metrics['unlock_threshold_percent'] ?? 95.0), 1);

                throw new RuntimeException("Autonomous mode is locked until unedited approval reaches {$target}%.");
            }
        }

        Cache::forever(self::SETTING_AUTONOMY_MODE_KEY, $normalized);

        try {
            $table = (new Setting)->getTable();
            if (Schema::hasTable($table)) {
                $rows = Setting::query()
                    ->withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('name', self::SETTING_AUTONOMY_MODE_KEY)
                    ->get();

                if ($rows->isEmpty()) {
                    Setting::withoutEvents(function () use ($normalized): void {
                        Setting::query()->create([
                            'name' => self::SETTING_AUTONOMY_MODE_KEY,
                            'value' => $normalized,
                            'global' => 1,
                        ]);
                    });
                } else {
                    Setting::withoutEvents(function () use ($rows, $normalized): void {
                        foreach ($rows as $row) {
                            $row->update(['value' => $normalized]);
                        }
                    });
                }
            }
        } catch (Throwable) {
            // Keep Cache override even if settings table is unavailable in unit tests.
        }

        return $normalized;
    }

    public function clearAutonomyModeOverride(): void
    {
        Cache::forget(self::SETTING_AUTONOMY_MODE_KEY);

        try {
            $table = (new Setting)->getTable();
            if (Schema::hasTable($table)) {
                Setting::withoutEvents(function (): void {
                    Setting::query()
                        ->withoutGlobalScope(BelongsToTeamsScope::class)
                        ->where('name', self::SETTING_AUTONOMY_MODE_KEY)
                        ->delete();
                });
            }
        } catch (Throwable) {
            // Ignore when settings table is unavailable.
        }
    }

    protected function storedAutonomyModeOverride(): ?string
    {
        $cached = Cache::get(self::SETTING_AUTONOMY_MODE_KEY);
        if (is_string($cached) && in_array(strtolower(trim($cached)), [self::MODE_HITL, self::MODE_AUTONOMOUS], true)) {
            return strtolower(trim($cached));
        }

        try {
            $table = (new Setting)->getTable();
            if (Schema::hasTable($table)) {
                $row = Setting::query()
                    ->withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('name', self::SETTING_AUTONOMY_MODE_KEY)
                    ->first();

                if ($row && is_string($row->value)) {
                    $val = strtolower(trim($row->value));
                    if (in_array($val, [self::MODE_HITL, self::MODE_AUTONOMOUS], true)) {
                        Cache::forever(self::SETTING_AUTONOMY_MODE_KEY, $val);

                        return $val;
                    }
                }
            }
        } catch (Throwable) {
            // Fallback cleanly to config when DB is not ready.
        }

        return null;
    }

    public function confidenceThreshold(): float
    {
        $threshold = (float) config('laravel-crm.outreach_ai.reply_confidence_threshold', 0.88);

        return max(0.0, min(1.0, $threshold));
    }

    public function autonomyUnlockRate(): float
    {
        $rate = (float) config('laravel-crm.outreach_ai.reply_autonomy_unlock_rate', 0.95);

        return max(0.0, min(1.0, $rate));
    }

    public function isSubstantiveInboundText(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        // Reject UI separator dots ("·", "•") and punctuation-only artifacts before LLM triage or Telegram alerts.
        return preg_match('/[\p{L}\p{N}\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $trimmed) === 1;
    }

    /**
     * Skip LLM triage and Telegram alerts when the inbound message is stale
     * or the operator has already sent a newer outbound reply on the same thread.
     */
    public function shouldSkipInboundReply(
        LinkedinCampaignRecipient $recipient,
        ?string $inboundOccurredAt = null
    ): bool {
        if ($inboundOccurredAt === null || trim($inboundOccurredAt) === '') {
            return false;
        }

        try {
            $inboundAt = Carbon::parse($inboundOccurredAt);
        } catch (Throwable) {
            return false;
        }

        $maxAgeHours = (int) config('laravel-crm.outreach_ai.reply_max_age_hours', 24);
        if ($maxAgeHours > 0 && $inboundAt->lt(now()->subHours($maxAgeHours))) {
            return true;
        }

        if ($recipient->last_dm_sent_at !== null && $recipient->last_dm_sent_at->gt($inboundAt)) {
            return true;
        }

        $platform = strtolower((string) ($recipient->platform ?: LinkedinCampaign::PLATFORM_LINKEDIN));

        $hasNewerActivity = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('platform', $platform)
            ->where('direction', OutreachActivity::DIRECTION_OUTBOUND)
            ->where('activity_type', OutreachActivity::TYPE_MESSAGE_SENT)
            ->where('occurred_at', '>', $inboundAt)
            ->where(function ($q) use ($recipient): void {
                $q->where('linkedin_campaign_recipient_id', $recipient->id);
                if ($recipient->lead_id !== null) {
                    $q->orWhere('lead_id', $recipient->lead_id);
                }
            })
            ->exists();

        if ($hasNewerActivity) {
            return true;
        }

        return LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_OUTBOUND)
            ->where('occurred_at', '>', $inboundAt)
            ->exists();
    }

    /**
     * Triage a new inbound prospect reply, apply deterministic guardrails, persist an
     * OutreachReplyDraft idempotently, and route through Graduated Autonomy.
     */
    public function triageInboundReply(
        LinkedinCampaignRecipient $recipient,
        string $inboundText,
        ?string $inboundMessageHash = null
    ): OutreachReplyDraft {
        $cleanText = trim($inboundText);
        $hash = $inboundMessageHash ?: LinkedinOutreachMessage::computeContentHash($cleanText);

        $existing = OutreachReplyDraft::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('recipient_id', $recipient->id)
            ->where('inbound_message_hash', $hash)
            ->first();

        if ($existing) {
            return $existing;
        }

        $recipient->loadMissing(['campaign', 'lead.person', 'lead.organization', 'person']);
        $campaign = $recipient->campaign;
        $platform = strtolower((string) ($recipient->platform ?: $campaign?->effectivePlatform() ?: LinkedinCampaign::PLATFORM_LINKEDIN));

        $llmResult = $this->classifyAndDraft($recipient, $campaign, $cleanText);

        $intent = $this->normalizeIntent((string) ($llmResult['intent'] ?? OutreachReplyDraft::INTENT_QUESTION));
        $confidence = $this->normalizeConfidence($llmResult['confidence'] ?? 0.0);
        $requiresEscalation = (bool) ($llmResult['requires_escalation'] ?? false);
        $escalationReason = isset($llmResult['escalation_reason']) && is_string($llmResult['escalation_reason'])
            ? trim($llmResult['escalation_reason'])
            : null;
        $draftText = isset($llmResult['draft_text']) && is_string($llmResult['draft_text'])
            ? trim($llmResult['draft_text'])
            : null;

        if ($llmResult === null) {
            $requiresEscalation = true;
            $escalationReason = $escalationReason ?: 'llm_unavailable';
            $confidence = 0.0;
        }

        // Hard deterministic guardrail 1: UNSUBSCRIBE -> immediate suppression, zero reply drafted.
        if ($intent === OutreachReplyDraft::INTENT_UNSUBSCRIBE || preg_match(self::UNSUBSCRIBE_PATTERN, $cleanText) === 1) {
            $intent = OutreachReplyDraft::INTENT_UNSUBSCRIBE;
            $draftText = null;
            $requiresEscalation = false;
            $escalationReason = null;

            return DB::transaction(function () use ($recipient, $campaign, $platform, $hash, $cleanText, $confidence): OutreachReplyDraft {
                $draft = OutreachReplyDraft::create([
                    'team_id' => $recipient->team_id ?? $campaign?->team_id,
                    'recipient_id' => $recipient->id,
                    'campaign_id' => $recipient->linkedin_campaign_id,
                    'lead_id' => $recipient->lead_id,
                    'platform' => $platform,
                    'inbound_message_hash' => $hash,
                    'inbound_text' => $cleanText,
                    'intent' => OutreachReplyDraft::INTENT_UNSUBSCRIBE,
                    'confidence' => $confidence,
                    'requires_escalation' => false,
                    'escalation_reason' => null,
                    'draft_text' => null,
                    'status' => OutreachReplyDraft::STATUS_DISCARDED,
                    'approval_outcome' => OutreachReplyDraft::STATUS_DISCARDED,
                    'model_used' => $this->llmClient->model(),
                    'metadata' => ['suppressed' => true],
                ]);

                $this->suppressUnsubscribedRecipient($recipient, $campaign, $platform);

                return $draft;
            });
        }

        // Hard deterministic guardrail 2: pricing/legal, angry sentiment, or low confidence forces escalation.
        $threshold = $this->confidenceThreshold();
        if (preg_match(self::PRICING_LEGAL_PATTERN, $cleanText) === 1) {
            $requiresEscalation = true;
            $escalationReason = $escalationReason ?: 'custom_pricing_or_legal';
        } elseif (preg_match(self::ANGRY_SENTIMENT_PATTERN, $cleanText) === 1) {
            $requiresEscalation = true;
            $escalationReason = $escalationReason ?: 'angry_sentiment';
        } elseif ($confidence < $threshold) {
            $requiresEscalation = true;
            $escalationReason = $escalationReason ?: 'low_confidence';
        }

        $teamId = $recipient->team_id ?? $campaign?->team_id;
        $mode = $this->autonomyMode();
        $autonomyUnlocked = $mode === self::MODE_AUTONOMOUS
            && (bool) ($this->approvalMetrics($teamId)['autonomy_unlocked'] ?? false);

        $canAutoQueue = $autonomyUnlocked
            && ! $requiresEscalation
            && $confidence >= $threshold
            && in_array($intent, OutreachReplyDraft::SAFE_AUTONOMOUS_INTENTS, true)
            && $draftText !== null
            && $draftText !== '';

        $status = $canAutoQueue
            ? OutreachReplyDraft::STATUS_AUTO_QUEUED
            : ($requiresEscalation ? OutreachReplyDraft::STATUS_ESCALATED : OutreachReplyDraft::STATUS_PENDING_HITL);

        $approvalOutcome = match ($status) {
            OutreachReplyDraft::STATUS_AUTO_QUEUED => OutreachReplyDraft::STATUS_AUTO_QUEUED,
            OutreachReplyDraft::STATUS_ESCALATED => OutreachReplyDraft::STATUS_ESCALATED,
            default => null,
        };

        $draft = OutreachReplyDraft::create([
            'team_id' => $recipient->team_id ?? $campaign?->team_id,
            'recipient_id' => $recipient->id,
            'campaign_id' => $recipient->linkedin_campaign_id,
            'lead_id' => $recipient->lead_id,
            'platform' => $platform,
            'inbound_message_hash' => $hash,
            'inbound_text' => $cleanText,
            'intent' => $intent,
            'confidence' => $confidence,
            'requires_escalation' => $requiresEscalation,
            'escalation_reason' => $escalationReason,
            'draft_text' => $draftText !== '' ? $draftText : null,
            'status' => $status,
            'approval_outcome' => $approvalOutcome,
            'model_used' => $this->llmClient->model(),
            'approved_at' => $canAutoQueue ? now() : null,
        ]);

        $recipientMeta = is_array($recipient->metadata) ? $recipient->metadata : [];
        $recipientMeta['reply_intent'] = $intent;
        $recipientMeta['reply_confidence'] = $confidence;
        $recipientMeta['triaged_at'] = now()->toIso8601String();
        if (in_array($intent, [OutreachReplyDraft::INTENT_POLITE_REPLY, OutreachReplyDraft::INTENT_NOT_INTERESTED, OutreachReplyDraft::INTENT_OOO], true)) {
            $recipientMeta['sentiment'] = $intent === OutreachReplyDraft::INTENT_NOT_INTERESTED ? 'negative' : 'polite_pass';
            $recipientMeta['qualified_for_offer'] = false;
        }
        $recipient->forceFill(['metadata' => $recipientMeta])->saveQuietly();

        if ($recipient->lead_id) {
            ConversationIntelligenceService::dispatchDebounced((int) $recipient->lead_id);
        }

        if ($canAutoQueue) {
            $this->queueDraftOnRecipient($draft, $recipient);
            $this->sendTelegramFyi($draft, $recipient);
        } else {
            $this->sendTelegramApprovalCard($draft, $recipient);
        }

        return $draft;
    }

    /**
     * Approve a reply draft (unedited or edited) and queue it for outbound execution by the worker.
     */
    public function approveDraft(OutreachReplyDraft $draft, ?string $editedText = null): OutreachReplyDraft
    {
        $recipient = $draft->recipient()->withoutGlobalScope(BelongsToTeamsScope::class)->first();

        $trimmedEdit = $editedText !== null ? trim($editedText) : null;
        $isEdited = $trimmedEdit !== null
            && $trimmedEdit !== ''
            && $trimmedEdit !== trim((string) $draft->draft_text);

        $finalText = $isEdited ? $trimmedEdit : trim((string) $draft->draft_text);
        $newStatus = $isEdited
            ? OutreachReplyDraft::STATUS_EDITED_APPROVED
            : OutreachReplyDraft::STATUS_APPROVED;

        $draft->update([
            'draft_text' => $finalText,
            'status' => $newStatus,
            'approval_outcome' => $newStatus,
            'requires_escalation' => false,
            'approved_at' => now(),
        ]);

        if ($recipient && $finalText !== '') {
            $this->queueDraftOnRecipient($draft, $recipient);
        }

        return $draft->fresh();
    }

    /**
     * Escalate a reply draft to human takeover and clear any pending auto-send queue marker.
     */
    public function escalateDraft(OutreachReplyDraft $draft, ?string $reason = null): OutreachReplyDraft
    {
        $draft->update([
            'status' => OutreachReplyDraft::STATUS_ESCALATED,
            'approval_outcome' => OutreachReplyDraft::STATUS_ESCALATED,
            'requires_escalation' => true,
            'escalation_reason' => $reason ?: ($draft->escalation_reason ?: 'human_escalated'),
        ]);

        $recipient = $draft->recipient()->withoutGlobalScope(BelongsToTeamsScope::class)->first();
        if ($recipient) {
            $this->clearQueuedDraftFromRecipient($draft, $recipient);
        }

        return $draft->fresh();
    }

    /**
     * Discard a reply draft without sending.
     */
    public function discardDraft(OutreachReplyDraft $draft): OutreachReplyDraft
    {
        $draft->update([
            'status' => OutreachReplyDraft::STATUS_DISCARDED,
            'approval_outcome' => OutreachReplyDraft::STATUS_DISCARDED,
        ]);

        $recipient = $draft->recipient()->withoutGlobalScope(BelongsToTeamsScope::class)->first();
        if ($recipient) {
            $this->clearQueuedDraftFromRecipient($draft, $recipient);
        }

        return $draft->fresh();
    }

    /**
     * Handle Telegram inline button callbacks for reply drafts:
     * reply_draft:approve:{id}, reply_draft:escalate:{id}, reply_draft:discard:{id}.
     *
     * @return array{handled: bool, toast: string, draft: ?OutreachReplyDraft}|null
     */
    public function handleTelegramCallback(string $data, string|int $chatId, ?int $messageId = null): ?array
    {
        if (! preg_match('/^reply_draft:(approve|escalate|discard):(\d+)$/', trim($data), $matches)) {
            return null;
        }

        $action = $matches[1];
        $draftId = (int) $matches[2];

        $draft = OutreachReplyDraft::withoutGlobalScope(BelongsToTeamsScope::class)->find($draftId);
        if (! $draft) {
            return [
                'handled' => true,
                'toast' => 'Reply draft not found.',
                'draft' => null,
            ];
        }

        $recipient = $draft->recipient()->withoutGlobalScope(BelongsToTeamsScope::class)->first();

        [$updated, $badge, $toast] = match ($action) {
            'approve' => [$this->approveDraft($draft), '✅ Approved & Queued for Worker', 'Approved & queued for sending'],
            'escalate' => [$this->escalateDraft($draft, 'telegram_escalated'), '🚨 Escalated to Human', 'Escalated for human takeover'],
            'discard' => [$this->discardDraft($draft), '🗑 Discarded', 'Reply draft discarded'],
        };

        $cardText = $this->formatTelegramCard($updated, $recipient, $badge);

        if ($messageId) {
            $edited = $this->telegram->editMessageText($chatId, $messageId, $cardText, ['inline_keyboard' => []]);
            if (! $edited) {
                $this->telegram->sendMessage($chatId, $cardText);
            }
        } else {
            $this->telegram->sendMessage($chatId, $cardText);
        }

        return [
            'handled' => true,
            'toast' => $toast,
            'draft' => $updated,
        ];
    }

    /**
     * Compute live Graduated Autonomy approval rate metrics toward the 95% unlock gate.
     *
     * Formula: approved / (approved + edited_approved + escalated)
     * Uses persistent `approval_outcome` so sent drafts remain counted accurately.
     *
     * @return array<string, mixed>
     */
    public function approvalMetrics(?int $teamId = null): array
    {
        $query = OutreachReplyDraft::withoutGlobalScope(BelongsToTeamsScope::class);
        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $rows = $query->get(['status', 'approval_outcome']);

        $approved = 0;
        $editedApproved = 0;
        $escalated = 0;
        $autoQueued = 0;
        $pendingHitl = 0;
        $sent = 0;
        $discarded = 0;

        foreach ($rows as $row) {
            $outcome = $row->approval_outcome ?: $row->status;

            if ($outcome === OutreachReplyDraft::STATUS_APPROVED) {
                $approved++;
            } elseif ($outcome === OutreachReplyDraft::STATUS_EDITED_APPROVED) {
                $editedApproved++;
            } elseif ($outcome === OutreachReplyDraft::STATUS_ESCALATED) {
                $escalated++;
            } elseif ($outcome === OutreachReplyDraft::STATUS_AUTO_QUEUED) {
                $autoQueued++;
            }

            if ($row->status === OutreachReplyDraft::STATUS_PENDING_HITL) {
                $pendingHitl++;
            } elseif ($row->status === OutreachReplyDraft::STATUS_SENT) {
                $sent++;
            } elseif ($row->status === OutreachReplyDraft::STATUS_DISCARDED) {
                $discarded++;
            }
        }

        $denominator = $approved + $editedApproved + $escalated;
        $ratio = $denominator > 0 ? ($approved / $denominator) : 0.0;
        $unlockRate = $this->autonomyUnlockRate();

        return [
            'autonomy_mode' => $this->autonomyMode(),
            'approved_count' => $approved,
            'edited_approved_count' => $editedApproved,
            'escalated_count' => $escalated,
            'auto_queued_count' => $autoQueued,
            'pending_hitl_count' => $pendingHitl,
            'sent_count' => $sent,
            'discarded_count' => $discarded,
            'reviewed_total' => $denominator,
            'unedited_approval_ratio' => round($ratio, 4),
            'unedited_approval_rate' => round($ratio * 100, 1),
            'unlock_threshold_percent' => round($unlockRate * 100, 1),
            'autonomy_unlocked' => $denominator > 0 && $ratio >= $unlockRate,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function classifyAndDraft(
        LinkedinCampaignRecipient $recipient,
        ?LinkedinCampaign $campaign,
        string $inboundText
    ): ?array {
        $prospectName = trim((string) ($recipient->person?->name ?? $recipient->lead?->person?->name ?? $recipient->resolvedNormalizedHandle() ?? 'Prospect'));
        $leadTitle = trim((string) ($recipient->lead?->title ?? ''));
        $leadDescription = trim((string) ($recipient->lead?->description ?? ''));
        $companyName = trim((string) ($recipient->lead?->organization?->name ?? ''));

        $threadHistory = '';
        if ($recipient->lead_id) {
            $recentActivities = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('lead_id', $recipient->lead_id)
                ->whereNotNull('body')
                ->where('body', '!=', '')
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->reverse()
                ->values();

            if ($recentActivities->isNotEmpty()) {
                $threadHistory = $recentActivities
                    ->map(function (OutreachActivity $activity): string {
                        $who = $activity->direction === OutreachActivity::DIRECTION_OUTBOUND ? 'You' : 'Prospect';
                        $platform = $activity->platformLabel();

                        return "[{$platform}] {$who}: ".trim((string) $activity->body);
                    })
                    ->implode("\n");
            }
        }

        if ($threadHistory === '') {
            $threadHistory = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('linkedin_campaign_recipient_id', $recipient->id)
                ->orderBy('occurred_at', 'desc')
                ->limit(10)
                ->get()
                ->reverse()
                ->map(function (LinkedinOutreachMessage $msg): string {
                    $who = $msg->direction === LinkedinOutreachMessage::DIRECTION_OUTBOUND ? 'You' : 'Prospect';

                    return "{$who}: ".trim((string) $msg->body_snippet);
                })
                ->implode("\n");
        }

        $intel = is_array($recipient->lead?->conversation_intelligence)
            ? $recipient->lead->conversation_intelligence
            : [];
        $summaryBullets = array_values(array_filter(is_array($intel['summary_bullets'] ?? null) ? $intel['summary_bullets'] : [], 'is_string'));
        $painPoints = array_values(array_filter(is_array($intel['pain_points'] ?? null) ? $intel['pain_points'] : [], 'is_string'));
        $objections = array_values(array_filter(is_array($intel['objections'] ?? null) ? $intel['objections'] : [], 'is_string'));
        $committedNextStep = is_string($intel['committed_next_step'] ?? null) ? trim($intel['committed_next_step']) : '';

        [$bookingUrl, $knowledgeSnippet] = $this->resolveReplyGrounding(
            $campaign,
            $recipient->team_id ?? $campaign?->team_id
        );

        $system = <<<'PROMPT'
You are a B2B outbound sales reply triage & drafting assistant.
Classify the prospect's latest reply into EXACTLY ONE intent enum:
- INTERESTED: explicitly wants to talk, see a demo, evaluate our specific service, or book a call
- QUESTION: asks a factual question about the product, deployment, or process
- OBJECTION: raises pushback (timing, budget, existing team/tool, skepticism)
- REFERRAL: points to another colleague or decision maker
- POLITE_REPLY: polite acknowledgement or networking pleasantry ("thanks for connecting", "interesting", "will keep in mind", "good luck") with no concrete interest in buying/evaluating our service
- NOT_INTERESTED: polite or direct decline ("not a fit", "no thanks", "not looking right now") without requesting full opt-out
- OOO: out of office / vacation / travel auto-reply
- UNSUBSCRIBE: asks to stop messaging, opt out, or be removed

Rules:
- If UNSUBSCRIBE, set draft_text to null and requires_escalation to false.
- Set requires_escalation=true if the prospect asks for custom pricing, discounts, legal/NDA/contract terms, shows anger/hostility, or if you are not highly confident.
- Keep draft_text concise (1-3 short sentences), natural, human, and grounded ONLY in the approved knowledge snippet and booking link provided.
- Return STRICT JSON ONLY with keys: intent, confidence (0.0-1.0), requires_escalation (bool), escalation_reason (string|null), draft_text (string|null).
PROMPT;

        $userParts = [
            "Prospect: {$prospectName}",
            $leadTitle !== '' ? "Lead/Role: {$leadTitle}" : null,
            $companyName !== '' ? "Company: {$companyName}" : null,
            $leadDescription !== '' ? "Context: {$leadDescription}" : null,
            $summaryBullets !== [] ? "Conversation Summary:\n- ".implode("\n- ", $summaryBullets) : null,
            $painPoints !== [] ? "Known Pain Points:\n- ".implode("\n- ", $painPoints) : null,
            $objections !== [] ? "Known Objections:\n- ".implode("\n- ", $objections) : null,
            $committedNextStep !== '' ? "Committed Next Step: {$committedNextStep}" : null,
            $campaign ? "Campaign: {$campaign->name} ({$campaign->effectivePlatform()})" : null,
            $knowledgeSnippet !== '' ? "Approved Offer/FAQ Knowledge:\n{$knowledgeSnippet}" : null,
            $bookingUrl !== '' ? "Booking Link: {$bookingUrl}" : null,
            $threadHistory !== '' ? "Recent Thread History:\n{$threadHistory}" : null,
            "Latest Prospect Reply:\n{$inboundText}",
        ];

        $userPrompt = implode("\n\n", array_filter($userParts));

        $classified = $this->llmClient->chatJson($system, $userPrompt, [
            'temperature' => 0.2,
            'max_tokens' => 400,
            'timeout_seconds' => max(120, (int) config('laravel-crm.outreach_ai.timeout_seconds', 120)),
        ]);

        if (is_array($classified)) {
            $intent = strtoupper(trim((string) ($classified['intent'] ?? '')));
            $shouldDraftVoice = ! in_array($intent, [OutreachReplyDraft::INTENT_UNSUBSCRIBE, OutreachReplyDraft::INTENT_OOO], true)
                && empty($classified['requires_escalation']);

            if ($shouldDraftVoice) {
                try {
                    $voiceDraft = app(VoiceDraftingEngine::class)->draft([
                        'surface' => AiGenerationLog::SURFACE_INBOUND_REPLY,
                        'platform' => strtolower((string) ($recipient->platform ?: $campaign?->effectivePlatform() ?: LinkedinCampaign::PLATFORM_LINKEDIN)),
                        'team_id' => $recipient->team_id ? (int) $recipient->team_id : ($campaign?->team_id ? (int) $campaign->team_id : null),
                        'user_id' => $campaign?->user_owner_id ? (int) $campaign->user_owner_id : null,
                        'account_key' => $campaign?->effectiveAccountKey(),
                        'target_type' => LinkedinCampaignRecipient::class,
                        'target_id' => (int) $recipient->id,
                        'post_author' => $prospectName,
                        'post_text' => $inboundText,
                        'thread_context' => $threadHistory !== '' ? $threadHistory : null,
                        'include_offer' => $knowledgeSnippet !== '' || $bookingUrl !== '',
                        'offer_context' => trim(implode("\n", array_filter([
                            $knowledgeSnippet !== '' ? $knowledgeSnippet : null,
                            $bookingUrl !== '' ? "Booking link (use only if they asked to book): {$bookingUrl}" : null,
                        ]))),
                        'custom_instruction' => "Prospect intent: {$intent}. Reply naturally in 1-3 short spoken sentences.",
                        'variants' => 1,
                    ]);

                    if (($voiceDraft['model'] ?? '') !== 'deterministic-fallback' && trim((string) ($voiceDraft['draft'] ?? '')) !== '') {
                        $classified['draft_text'] = $voiceDraft['draft'];
                    }
                } catch (Throwable) {
                    // Keep classifier draft_text when writing provider is unavailable.
                }
            }
        }

        return $classified;
    }

    /**
     * Resolve owner/campaign-dependent booking URL and offer/FAQ knowledge snippet:
     * 1) Campaign fields, 2) Team-scoped CRM Setting, 3) config/env fallback.
     *
     * @return array{0: string, 1: string}
     */
    protected function resolveReplyGrounding(?LinkedinCampaign $campaign, ?int $teamId): array
    {
        $bookingUrl = trim((string) ($campaign?->reply_booking_url ?? ''));
        $knowledgeSnippet = trim((string) ($campaign?->reply_knowledge_snippet ?? ''));

        if ($bookingUrl === '' || $knowledgeSnippet === '') {
            $settingQuery = Setting::withoutGlobalScope(BelongsToTeamsScope::class)
                ->whereIn('name', ['outreach_reply_booking_url', 'outreach_reply_knowledge_snippet']);

            if ($teamId !== null) {
                $settingQuery->where(function ($q) use ($teamId): void {
                    $q->where('team_id', $teamId)->orWhereNull('team_id');
                })->orderByRaw('CASE WHEN team_id IS NULL THEN 1 ELSE 0 END');
            }

            $settings = $settingQuery->get();

            if ($bookingUrl === '') {
                $bookingUrl = trim((string) ($settings->firstWhere('name', 'outreach_reply_booking_url')?->value ?? ''));
            }
            if ($knowledgeSnippet === '') {
                $knowledgeSnippet = trim((string) ($settings->firstWhere('name', 'outreach_reply_knowledge_snippet')?->value ?? ''));
            }
        }

        if ($bookingUrl === '') {
            $bookingUrl = trim((string) config('laravel-crm.outreach_ai.reply_booking_url', ''));
        }
        if ($knowledgeSnippet === '') {
            $knowledgeSnippet = trim((string) config('laravel-crm.outreach_ai.reply_knowledge_snippet', ''));
        }

        return [$bookingUrl, $knowledgeSnippet];
    }

    protected function normalizeIntent(string $raw): string
    {
        $upper = strtoupper(trim($raw));

        return in_array($upper, OutreachReplyDraft::INTENTS, true)
            ? $upper
            : OutreachReplyDraft::INTENT_QUESTION;
    }

    protected function normalizeConfidence(mixed $raw): float
    {
        if (! is_numeric($raw)) {
            return 0.0;
        }

        $value = (float) $raw;
        if ($value > 1.0 && $value <= 100.0) {
            $value /= 100.0;
        }

        return round(max(0.0, min(1.0, $value)), 4);
    }

    protected function suppressUnsubscribedRecipient(
        LinkedinCampaignRecipient $recipient,
        ?LinkedinCampaign $campaign,
        string $platform
    ): void {
        $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
        unset($metadata['pending_reply_draft_id'], $metadata['pending_reply_text']);
        $metadata['unsubscribed_at'] = now()->toIso8601String();
        $metadata['reply_intent'] = OutreachReplyDraft::INTENT_UNSUBSCRIBE;
        $metadata['sentiment'] = 'negative';
        $metadata['qualified_for_offer'] = false;

        $recipient->update([
            'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
            'next_action_at' => null,
            'lease_token' => null,
            'leased_at' => null,
            'lease_expires_at' => null,
            'worker_id' => null,
            'last_error_code' => 'unsubscribed',
            'last_error_message' => 'Prospect requested unsubscribe / do not contact.',
            'metadata' => $metadata,
        ]);

        if ($recipient->lead) {
            $recipient->lead->update([
                'relay_status' => 'disqualified',
            ]);
        }

        LinkedinOutreachEvent::create([
            'team_id' => $recipient->team_id ?? $campaign?->team_id,
            'linkedin_campaign_id' => $recipient->linkedin_campaign_id,
            'linkedin_campaign_recipient_id' => $recipient->id,
            'platform' => $platform,
            'account_key' => $campaign?->effectiveAccountKey() ?? 'default',
            'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
            'step' => (int) $recipient->current_step,
            'payload' => ['error_code' => 'unsubscribed'],
            'occurred_at' => now(),
        ]);
    }

    protected function queueDraftOnRecipient(OutreachReplyDraft $draft, LinkedinCampaignRecipient $recipient): void
    {
        $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
        $metadata['pending_reply_draft_id'] = $draft->id;
        $metadata['pending_reply_text'] = $draft->draft_text;

        $recipient->update([
            'metadata' => $metadata,
        ]);
    }

    protected function clearQueuedDraftFromRecipient(OutreachReplyDraft $draft, LinkedinCampaignRecipient $recipient): void
    {
        $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
        if (($metadata['pending_reply_draft_id'] ?? null) === $draft->id) {
            unset($metadata['pending_reply_draft_id'], $metadata['pending_reply_text']);
            $recipient->update([
                'metadata' => $metadata,
            ]);
        }
    }

    protected function sendTelegramApprovalCard(OutreachReplyDraft $draft, LinkedinCampaignRecipient $recipient): void
    {
        $header = $draft->requires_escalation
            ? '🚨 *Reply Needs Human Review (Escalated)*'
            : '💬 *New Prospect Reply — Approval Needed*';

        $text = $this->formatTelegramCard($draft, $recipient, $header);

        $replyMarkup = [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Approve & Queue', 'callback_data' => "reply_draft:approve:{$draft->id}"],
                    ['text' => '🚨 Escalate to Human', 'callback_data' => "reply_draft:escalate:{$draft->id}"],
                    ['text' => '🗑 Discard', 'callback_data' => "reply_draft:discard:{$draft->id}"],
                ],
            ],
        ];

        $this->telegram->sendAlertToAdmin($text, $replyMarkup);
    }

    protected function sendTelegramFyi(OutreachReplyDraft $draft, LinkedinCampaignRecipient $recipient): void
    {
        $text = $this->formatTelegramCard($draft, $recipient, '⚡ *Autonomous Reply Auto-Queued (FYI)*');

        $this->telegram->sendAlertToAdmin($text);
    }

    protected function formatTelegramCard(
        OutreachReplyDraft $draft,
        ?LinkedinCampaignRecipient $recipient,
        string $header
    ): string {
        $prospect = $recipient?->person?->name
            ?? $recipient?->lead?->person?->name
            ?? $recipient?->resolvedNormalizedHandle()
            ?? "Recipient #{$draft->recipient_id}";
        $platform = strtoupper((string) $draft->platform);
        $confidencePct = round(((float) $draft->confidence) * 100, 1);

        $lines = [
            $header,
            "*Prospect:* {$prospect} ({$platform})",
            "*Intent:* `{$draft->intent}` ({$confidencePct}%)",
        ];

        if ($draft->escalation_reason) {
            $lines[] = "*Escalation:* `{$draft->escalation_reason}`";
        }

        $lines[] = "\n*Inbound:*\n> {$draft->inbound_text}";

        if ($draft->draft_text) {
            $lines[] = "\n*Drafted Reply:*\n{$draft->draft_text}";
        }

        return implode("\n", $lines);
    }
}
