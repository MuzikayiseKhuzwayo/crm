<?php

namespace VentureDrake\LaravelCrm\Services;

use VentureDrake\LaravelCrm\Jobs\GenerateOutreachAssetJob;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachAssetReadinessService
{
    public const MAX_JIT_DEFERRALS = 3;

    public const DEFER_SECONDS = 60;

    public const ERROR_CODE_ASSET_GENERATION_FAILED = 'asset_generation_failed';

    public function __construct(
        private ?OutreachAssetBlueprintRegistry $blueprintRegistry = null
    ) {
        $this->blueprintRegistry = $blueprintRegistry ?? new OutreachAssetBlueprintRegistry;
    }

    /**
     * Detect required OutreachAsset phase keys referenced by placeholders in a message template.
     * Supports {{asset_url}}, {{phase_0_url}}..{{phase_7_url}}, {{phase_*_url}}, and {{pre_meeting_*_url}}.
     *
     * @return array<int, string>
     */
    public function requiredPhaseKeysForTemplate(string $template, ?LinkedinCampaign $campaign = null): array
    {
        if (trim($template) === '' || ! str_contains($template, '{{')) {
            return [];
        }

        if (! preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)(?:\|[^}]*)?\s*\}\}/', $template, $matches)) {
            return [];
        }

        $shortPhaseMap = [];
        foreach (array_keys(OutreachAsset::OUTREACH_PHASES) as $phaseKey) {
            if (preg_match('/^(phase_\d+)_/', $phaseKey, $m)) {
                $shortPhaseMap[$m[1].'_url'] = $phaseKey;
            }
            $shortPhaseMap[$phaseKey.'_url'] = $phaseKey;
        }
        foreach (array_keys(OutreachAsset::PRE_MEETING_PHASES) as $phaseKey) {
            $shortPhaseMap[$phaseKey.'_url'] = $phaseKey;
        }

        $primaryPhaseKey = $this->primaryPhaseKeyForCampaign($campaign);
        $required = [];

        foreach ($matches[1] as $rawToken) {
            $token = strtolower(trim($rawToken));

            if ($token === 'asset_url') {
                if (! in_array($primaryPhaseKey, $required, true)) {
                    $required[] = $primaryPhaseKey;
                }

                continue;
            }

            if (isset($shortPhaseMap[$token])) {
                $phaseKey = $shortPhaseMap[$token];
                if (! in_array($phaseKey, $required, true)) {
                    $required[] = $phaseKey;
                }
            }
        }

        return $required;
    }

    /**
     * Inspect a sequence step (inline body, subject, or linked LinkedinTemplate) and return
     * all OutreachAsset phase keys required before this step may be dispatched.
     *
     * @param  array<string, mixed>  $step
     * @return array<int, string>
     */
    public function requiredPhaseKeysForStep(array $step, ?LinkedinCampaign $campaign = null): array
    {
        $parts = [];

        $subject = trim((string) ($step['subject'] ?? ''));
        if ($subject !== '') {
            $parts[] = $subject;
        }

        $body = trim((string) ($step['body'] ?? ''));
        if ($body !== '') {
            $parts[] = $body;
        } elseif (! empty($step['template_id'])) {
            $template = LinkedinTemplate::withoutGlobalScope(BelongsToTeamsScope::class)
                ->find((int) $step['template_id']);
            if ($template && trim((string) $template->body) !== '') {
                $parts[] = (string) $template->body;
            }
        }

        if ($parts === []) {
            return [];
        }

        return $this->requiredPhaseKeysForTemplate(implode("\n", $parts), $campaign);
    }

    /**
     * Fail-closed JIT readiness check for a recipient about to execute a sequence step.
     *
     * - Returns ready=true immediately when the step does not reference any asset placeholder
     *   or when all required assets are already STATUS_READY.
     * - When missing/generating and deferrals < MAX_JIT_DEFERRALS, dispatches GenerateOutreachAssetJob
     *   for any non-generating phases and defers next_action_at by 60s without incrementing attempt_count.
     * - When deferrals >= MAX_JIT_DEFERRALS (or after retries fail), fails closed with
     *   last_error_code = 'asset_generation_failed' so a broken/empty link is never sent.
     *
     * @param  array<string, mixed>  $step
     * @return array{ready: bool, action: 'ready'|'deferred'|'failed', reason: ?string, dispatched: int}
     */
    public function ensureReadyOrDefer(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        array $step
    ): array {
        $requiredPhases = $this->requiredPhaseKeysForStep($step, $campaign);

        if ($requiredPhases === []) {
            return [
                'ready' => true,
                'action' => 'ready',
                'reason' => null,
                'dispatched' => 0,
            ];
        }

        $leadId = $recipient->lead_id ? (int) $recipient->lead_id : null;
        $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];

        if ($leadId === null) {
            return $this->failClosed(
                $recipient,
                $campaign,
                $metadata,
                0,
                $requiredPhases,
                'Recipient has no linked lead for personalized sales asset generation.'
            );
        }

        $existingAssets = OutreachAsset::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('lead_id', $leadId)
            ->whereIn('phase_key', $requiredPhases)
            ->get()
            ->keyBy('phase_key');

        $unreadyPhases = [];
        foreach ($requiredPhases as $phaseKey) {
            /** @var OutreachAsset|null $asset */
            $asset = $existingAssets->get($phaseKey);
            if (! $asset || ! $asset->isReady()) {
                $unreadyPhases[] = $phaseKey;
            }
        }

        if ($unreadyPhases === []) {
            return [
                'ready' => true,
                'action' => 'ready',
                'reason' => null,
                'dispatched' => 0,
            ];
        }

        $deferrals = max(0, (int) ($metadata['jit_asset_deferrals'] ?? 0));

        if ($deferrals >= self::MAX_JIT_DEFERRALS) {
            return $this->failClosed(
                $recipient,
                $campaign,
                $metadata,
                $deferrals,
                $unreadyPhases,
                'Required personalized sales asset was not ready after '.$deferrals.' JIT deferral(s).'
            );
        }

        $dispatched = 0;
        foreach ($unreadyPhases as $phaseKey) {
            /** @var OutreachAsset|null $asset */
            $asset = $existingAssets->get($phaseKey);
            $status = $asset?->status;

            if (in_array($status, [OutreachAsset::STATUS_GENERATING, OutreachAsset::STATUS_PENDING], true)) {
                continue;
            }

            $track = array_key_exists($phaseKey, OutreachAsset::PRE_MEETING_PHASES)
                ? OutreachAsset::TRACK_PRE_MEETING_WARMUP
                : OutreachAsset::TRACK_OUTREACH_7_PHASE;

            GenerateOutreachAssetJob::dispatch(
                $leadId,
                $track,
                $phaseKey,
                [
                    'campaign_id' => $campaign->id,
                    'brand_persona' => (string) ($campaign->brand_persona ?? ''),
                    'force' => $status === OutreachAsset::STATUS_FAILED,
                ]
            );
            $dispatched++;
        }

        $newDeferrals = $deferrals + 1;
        $recipient->update([
            'next_action_at' => now()->addSeconds(self::DEFER_SECONDS),
            'metadata' => array_merge($metadata, [
                'jit_asset_deferrals' => $newDeferrals,
                'jit_asset_last_deferred_at' => now()->toIso8601String(),
                'jit_asset_missing_phases' => $unreadyPhases,
            ]),
        ]);

        return [
            'ready' => false,
            'action' => 'deferred',
            'reason' => 'asset_generating',
            'dispatched' => $dispatched,
        ];
    }

    public function primaryPhaseKeyForCampaign(?LinkedinCampaign $campaign): string
    {
        if ($campaign !== null) {
            $blueprint = $this->blueprintRegistry->resolveForCampaign($campaign);
            if ($blueprint !== null) {
                $phases = $this->blueprintRegistry->resolvePhaseKeys($blueprint, OutreachAsset::TRACK_OUTREACH_7_PHASE);
                if ($phases !== []) {
                    return $phases[0];
                }
            }
        }

        return 'phase_0_assessment';
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int, string>  $unreadyPhases
     * @return array{ready: false, action: 'failed', reason: string, dispatched: int}
     */
    protected function failClosed(
        LinkedinCampaignRecipient $recipient,
        LinkedinCampaign $campaign,
        array $metadata,
        int $deferrals,
        array $unreadyPhases,
        string $message
    ): array {
        $recipient->update([
            'status' => LinkedinCampaignRecipient::STATUS_FAILED,
            'next_action_at' => null,
            'last_error_code' => self::ERROR_CODE_ASSET_GENERATION_FAILED,
            'last_error_message' => $message,
            'metadata' => array_merge($metadata, [
                'jit_asset_deferrals' => $deferrals,
                'jit_asset_failed_at' => now()->toIso8601String(),
                'jit_asset_missing_phases' => $unreadyPhases,
            ]),
        ]);

        $campaign->increment('failed_count');

        return [
            'ready' => false,
            'action' => 'failed',
            'reason' => self::ERROR_CODE_ASSET_GENERATION_FAILED,
            'dispatched' => 0,
        ];
    }
}
