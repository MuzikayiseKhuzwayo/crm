<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachEmailSequenceDispatcher
{
    public function __construct(
        private ?EmailAccountSelectorService $selector = null,
        private ?EmailAccountMailerService $mailerService = null,
        private ?EmailWarmupGovernor $governor = null,
        private ?LinkedinMessageRenderer $renderer = null,
        private ?OutreachActivityService $activityService = null,
        private ?OutreachAssetReadinessService $assetReadinessService = null,
    ) {
        $this->governor ??= app(EmailWarmupGovernor::class);
        $this->selector ??= app(EmailAccountSelectorService::class);
        $this->mailerService ??= app(EmailAccountMailerService::class);
        $this->renderer ??= app(LinkedinMessageRenderer::class);
        $this->activityService ??= app(OutreachActivityService::class);
        $this->assetReadinessService ??= app(OutreachAssetReadinessService::class);
    }

    /**
     * Dispatch due `send_email` steps across active outreach campaigns.
     *
     * @return array{campaigns_checked: int, sent: int, skipped: int, failed: int, deferred: int}
     */
    public function dispatchDue(?CarbonInterface $now = null, ?int $campaignId = null): array
    {
        $timestamp = $now ? Carbon::instance($now) : now();

        $summary = [
            'campaigns_checked' => 0,
            'sent' => 0,
            'skipped' => 0,
            'failed' => 0,
            'deferred' => 0,
        ];

        $campaigns = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->when($campaignId !== null, fn ($q) => $q->where('id', $campaignId))
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();

        foreach ($campaigns as $campaign) {
            if (! $this->campaignHasEmailStep($campaign)) {
                continue;
            }

            $summary['campaigns_checked']++;

            if (! $this->isWithinActiveWindow($campaign, $timestamp)) {
                continue;
            }

            $dailyCap = $campaign->effectiveLimit((int) ($campaign->daily_dm_limit ?: 30));
            $sentToday = $this->sentEmailStepsToday($campaign, $timestamp);
            $remaining = max(0, $dailyCap - $sentToday);

            if ($remaining === 0) {
                continue;
            }

            $prefix = config('laravel-crm.db_table_prefix', 'crm_');
            $tasksTable = $prefix.'tasks';
            $recipientsTable = $prefix.'linkedin_campaign_recipients';

            $recipients = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('linkedin_campaign_id', $campaign->id)
                ->whereIn('status', LinkedinCampaignRecipient::ACTIONABLE_STATUSES)
                ->where(function ($q) use ($timestamp) {
                    $q->whereNull('next_action_at')
                        ->orWhere('next_action_at', '<=', $timestamp);
                })
                ->orderByRaw(
                    "CASE WHEN EXISTS (
                        SELECT 1 FROM {$tasksTable} t
                        WHERE t.deleted_at IS NULL
                          AND t.completed_at IS NULL
                          AND t.due_at IS NOT NULL
                          AND t.due_at < ?
                          AND (
                              (t.taskable_type = ? AND {$recipientsTable}.lead_id IS NOT NULL AND t.taskable_id = {$recipientsTable}.lead_id)
                              OR (t.taskable_type = ? AND {$recipientsTable}.person_id IS NOT NULL AND t.taskable_id = {$recipientsTable}.person_id)
                          )
                    ) THEN 0 ELSE 1 END",
                    [$timestamp->toDateTimeString(), Lead::class, Person::class]
                )
                ->orderBy('next_action_at')
                ->orderBy('id')
                ->limit($remaining * 3)
                ->get();

            foreach ($recipients as $recipient) {
                if ($remaining <= 0) {
                    break;
                }

                $steps = is_array($campaign->sequence_steps) ? array_values($campaign->sequence_steps) : [];
                $stepIndex = max(0, (int) $recipient->current_step);
                $step = $steps[$stepIndex] ?? null;

                if (! is_array($step) || ($step['action'] ?? null) !== 'send_email') {
                    continue;
                }

                $outcome = $this->executeEmailStep($campaign, $recipient, $step, $stepIndex, $steps, $timestamp);
                $summary[$outcome]++;

                if ($outcome === 'sent') {
                    $remaining--;
                }
            }
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<int, array<string, mixed>>  $steps
     * @return 'sent'|'skipped'|'failed'|'deferred'
     */
    protected function executeEmailStep(
        LinkedinCampaign $campaign,
        LinkedinCampaignRecipient $recipient,
        array $step,
        int $stepIndex,
        array $steps,
        Carbon $now
    ): string {
        $toAddress = $this->resolveRecipientEmail($recipient);

        if ($toAddress === null) {
            $this->logEvent($campaign, $recipient, LinkedinOutreachEvent::ACTION_SKIPPED, $stepIndex + 1, $now, [
                'reason' => 'no_subscribed_email',
            ]);

            $this->advanceRecipient($campaign, $recipient, $stepIndex, $steps, $now, true);

            return 'skipped';
        }

        $assetReadiness = $this->assetReadinessService->ensureReadyOrDefer($recipient, $campaign, $step);
        if (! $assetReadiness['ready']) {
            return $assetReadiness['action'] === 'failed' ? 'failed' : 'deferred';
        }

        $variables = $this->renderer->extractVariables($recipient);
        $rawBody = $this->resolveStepBody($step);
        $rawSubject = trim((string) ($step['subject'] ?? '')) ?: $campaign->name;

        $renderedSubject = trim($this->renderer->renderBody($rawSubject, $variables)['body']) ?: $campaign->name;
        $renderedBody = trim($this->renderer->renderBody($rawBody, $variables)['body']);

        if ($renderedBody === '') {
            $this->logEvent($campaign, $recipient, LinkedinOutreachEvent::ACTION_SKIPPED, $stepIndex + 1, $now, [
                'reason' => 'empty_body',
            ]);

            $this->advanceRecipient($campaign, $recipient, $stepIndex, $steps, $now, true);

            return 'skipped';
        }

        $htmlBody = $this->formatHtmlBody($renderedBody);

        $rotationKey = 'crm:outreach_email_rotation:last_account:'.$campaign->id;
        $account = $this->selector->selectForConfig(
            $campaign->team_id ? (int) $campaign->team_id : null,
            $campaign->email_account_id ? (int) $campaign->email_account_id : null,
            (bool) $campaign->rotation_enabled,
            $rotationKey,
            $now
        );

        $hasExplicitConfig = $this->selector->hasExplicitConfig(
            $campaign->email_account_id ? (int) $campaign->email_account_id : null,
            (bool) $campaign->rotation_enabled
        );

        if (! $account && $hasExplicitConfig) {
            $recipient->update([
                'next_action_at' => $now->copy()->addHour(),
                'last_error' => 'Daily sending limit reached or no active email account available.',
            ]);

            return 'deferred';
        }

        try {
            if ($account) {
                $this->mailerService->sendRaw($account, $toAddress, $renderedSubject, $htmlBody, $renderedBody);
                $this->governor->recordSuccess($account);
            } else {
                Mail::html($htmlBody, function ($message) use ($toAddress, $renderedSubject) {
                    $message->to($toAddress)->subject($renderedSubject);
                });
            }
        } catch (Throwable $e) {
            if ($account) {
                $this->governor->recordFailure($account, $e->getMessage());
            }

            $attempts = ((int) $recipient->attempt_count) + 1;
            $updates = [
                'attempt_count' => $attempts,
                'last_error' => mb_substr($e->getMessage(), 0, 1000),
            ];

            if ($attempts >= LinkedinOutreachService::MAX_TRANSIENT_ATTEMPTS) {
                $updates['status'] = LinkedinCampaignRecipient::STATUS_FAILED;
                $updates['next_action_at'] = null;
                $campaign->increment('failed_count');
            } else {
                $updates['next_action_at'] = $now->copy()->addMinutes(30);
            }

            $recipient->update($updates);

            $this->logEvent($campaign, $recipient, LinkedinOutreachEvent::ACTION_FAILED, $stepIndex + 1, $now, [
                'to' => $toAddress,
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);

            return 'failed';
        }

        $this->recordOutboundActivity($campaign, $recipient, $account, $toAddress, $renderedSubject, $renderedBody, $stepIndex + 1, $now);

        $this->logEvent($campaign, $recipient, LinkedinOutreachEvent::ACTION_EMAIL_SENT, $stepIndex + 1, $now, [
            'to' => $toAddress,
            'subject' => $renderedSubject,
            'email_account_id' => $account?->id,
        ]);

        $campaign->increment('dms_sent_count');

        $this->advanceRecipient($campaign, $recipient, $stepIndex, $steps, $now, false);

        return 'sent';
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     */
    protected function advanceRecipient(
        LinkedinCampaign $campaign,
        LinkedinCampaignRecipient $recipient,
        int $stepIndex,
        array $steps,
        Carbon $now,
        bool $wasSkipped
    ): void {
        $nextIndex = $stepIndex + 1;
        $nextStep = $steps[$nextIndex] ?? null;

        if (is_array($nextStep)) {
            $delayHours = max(0, (int) ($nextStep['delay_hours'] ?? 24));
            $recipient->update([
                'current_step' => $nextIndex,
                'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                'last_dm_sent_at' => $wasSkipped ? $recipient->last_dm_sent_at : $now,
                'next_action_at' => $now->copy()->addHours($delayHours),
                'attempt_count' => 0,
                'last_error' => null,
            ]);

            return;
        }

        $finalStatus = ($wasSkipped && $stepIndex === 0)
            ? LinkedinCampaignRecipient::STATUS_SKIPPED
            : LinkedinCampaignRecipient::STATUS_COMPLETED;

        $recipient->update([
            'current_step' => $nextIndex,
            'status' => $finalStatus,
            'last_dm_sent_at' => $wasSkipped ? $recipient->last_dm_sent_at : $now,
            'completed_at' => $now,
            'next_action_at' => null,
            'attempt_count' => 0,
            'last_error' => null,
        ]);
    }

    protected function resolveRecipientEmail(LinkedinCampaignRecipient $recipient): ?string
    {
        if ($recipient->lead_id) {
            $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($recipient->lead_id);
            $email = $lead?->primarySubscribedEmailAddress();
            if ($email !== null) {
                return $email;
            }
        }

        if ($recipient->person_id) {
            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with('emails')
                ->find($recipient->person_id);

            $subscribed = $person?->emails
                ?->filter(fn ($e) => (bool) ($e->subscribed ?? true) && trim((string) $e->address) !== '')
                ->sortByDesc(fn ($e) => (int) ($e->primary ?? 0))
                ->first();

            if ($subscribed) {
                return trim((string) $subscribed->address);
            }
        }

        if ($recipient->platform === LinkedinCampaign::PLATFORM_EMAIL && $recipient->profile_url) {
            return LinkedinCampaignRecipient::normalizeEmailAddress((string) $recipient->profile_url);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $step
     */
    protected function resolveStepBody(array $step): string
    {
        $inline = trim((string) ($step['body'] ?? ''));
        if ($inline !== '') {
            return $inline;
        }

        if (! empty($step['template_id'])) {
            $template = LinkedinTemplate::withoutGlobalScope(BelongsToTeamsScope::class)
                ->find((int) $step['template_id']);

            if ($template && trim((string) $template->body) !== '') {
                return (string) $template->body;
            }
        }

        return '';
    }

    protected function formatHtmlBody(string $body): string
    {
        if (str_contains($body, '<p') || str_contains($body, '<br') || str_contains($body, '<div')) {
            return $body;
        }

        return nl2br(e($body), false);
    }

    protected function campaignHasEmailStep(LinkedinCampaign $campaign): bool
    {
        $steps = is_array($campaign->sequence_steps) ? $campaign->sequence_steps : [];
        foreach ($steps as $step) {
            if (is_array($step) && ($step['action'] ?? null) === 'send_email') {
                return true;
            }
        }

        return false;
    }

    protected function isWithinActiveWindow(LinkedinCampaign $campaign, Carbon $now): bool
    {
        $tz = (string) ($campaign->timezone ?: 'UTC');
        $local = $now->copy()->setTimezone($tz);

        $activeDays = is_array($campaign->active_days) && $campaign->active_days !== []
            ? array_map('intval', $campaign->active_days)
            : [1, 2, 3, 4, 5];

        if (! in_array($local->dayOfWeekIso, $activeDays, true)) {
            return false;
        }

        $startHour = (int) ($campaign->active_start_hour ?? 0);
        $endHour = (int) ($campaign->active_end_hour ?? 24);

        return $local->hour >= $startHour && $local->hour < $endHour;
    }

    protected function sentEmailStepsToday(LinkedinCampaign $campaign, Carbon $now): int
    {
        $tz = (string) ($campaign->timezone ?: 'UTC');
        $startOfDayUtc = $now->copy()->setTimezone($tz)->startOfDay()->setTimezone('UTC');

        return LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_id', $campaign->id)
            ->where('action', LinkedinOutreachEvent::ACTION_EMAIL_SENT)
            ->where('occurred_at', '>=', $startOfDayUtc)
            ->count();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function logEvent(
        LinkedinCampaign $campaign,
        LinkedinCampaignRecipient $recipient,
        string $action,
        int $step,
        Carbon $occurredAt,
        array $payload = []
    ): void {
        LinkedinOutreachEvent::create([
            'team_id' => $campaign->team_id,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_campaign_recipient_id' => $recipient->id,
            'platform' => LinkedinCampaign::PLATFORM_EMAIL,
            'account_key' => $campaign->effectiveAccountKey(),
            'action' => $action,
            'step' => $step,
            'payload' => $payload,
            'occurred_at' => $occurredAt,
        ]);
    }

    protected function recordOutboundActivity(
        LinkedinCampaign $campaign,
        LinkedinCampaignRecipient $recipient,
        ?EmailAccount $account,
        string $toAddress,
        string $subject,
        string $body,
        int $stepNumber,
        Carbon $now
    ): void {
        try {
            $this->activityService->record([
                'team_id' => $campaign->team_id,
                'campaign' => $campaign,
                'recipient' => $recipient,
                'platform' => OutreachActivity::PLATFORM_EMAIL,
                'account_key' => $account ? (string) $account->from_email : $campaign->effectiveAccountKey(),
                'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
                'actor' => OutreachActivity::ACTOR_USER,
                'direction' => OutreachActivity::DIRECTION_OUTBOUND,
                'step' => $stepNumber,
                'body' => $subject."\n\n".$body,
                'sender_name' => $account?->from_name ?: $account?->from_email,
                'sender_handle' => $toAddress,
                'source' => 'outreach_sequence',
                'occurred_at' => $now,
                'metadata' => array_filter([
                    'subject' => $subject,
                    'to' => $toAddress,
                    'email_account_id' => $account?->id,
                ], static fn ($v) => $v !== null),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to record outreach email sequence OutreachActivity', [
                'campaign_id' => $campaign->id,
                'recipient_id' => $recipient->id,
                'step' => $stepNumber,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
