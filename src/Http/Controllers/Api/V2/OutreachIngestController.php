<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\IngestOutreachLeadsRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\ResetOutreachCampaignRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\SetupOutreachCampaignRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\StoreOutreachCampaignRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\UpdateOutreachCampaignRequest;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\NumberGeneratorService;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;
use VentureDrake\LaravelCrm\Services\SalesPlaybookService;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

class OutreachIngestController extends ApiController
{
    public function __construct(
        private LinkedinOutreachService $outreachService,
        private ?SalesPlaybookService $playbookService = null
    ) {}

    public function metadata(Request $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);

        $owners = DB::table('users')
            ->select(['id', 'name', 'email'])
            ->orderBy('id')
            ->get()
            ->map(fn (object $u): array => [
                'id' => (int) $u->id,
                'name' => $u->name,
                'email' => $u->email,
            ])
            ->values()
            ->all();

        $leadPipeline = Pipeline::where('model', Lead::class)->first();
        $stages = $leadPipeline
            ? $leadPipeline->pipelineStages()
                ->orderBy('order')
                ->get()
                ->map(fn (PipelineStage $s): array => [
                    'id' => $s->external_id,
                    'name' => $s->name,
                    'order' => (int) $s->order,
                ])
                ->values()
                ->all()
            : [];

        $sources = LeadSource::query()
            ->orderBy('name')
            ->get()
            ->map(fn (LeadSource $src): array => [
                'id' => $src->external_id,
                'name' => $src->name,
            ])
            ->values()
            ->all();

        $labels = Label::query()
            ->orderBy('name')
            ->get()
            ->map(fn (Label $label): array => [
                'id' => $label->external_id,
                'name' => $label->name,
            ])
            ->values()
            ->all();

        $campaignsQuery = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class);
        if ($teamId !== null) {
            $campaignsQuery->where('team_id', $teamId);
        }

        $campaigns = $campaignsQuery
            ->orderBy('id')
            ->get()
            ->map(fn (LinkedinCampaign $c): array => $this->formatCampaign($c))
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'team_id' => $teamId,
                'owners' => $owners,
                'pipeline_stages' => $stages,
                'lead_sources' => $sources,
                'labels' => $labels,
                'campaigns' => $campaigns,
                'platforms' => LinkedinCampaign::PLATFORMS,
                'personas' => [
                    LinkedinCampaign::PERSONA_DUBSTRATA,
                    LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
                ],
            ],
        ]);
    }

    public function listCampaigns(Request $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);

        $query = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class);
        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        if ($request->filled('platform')) {
            $query->where('platform', strtolower(trim((string) $request->query('platform'))));
        }
        if ($request->filled('brand_persona')) {
            $query->where('brand_persona', trim((string) $request->query('brand_persona')));
        }
        if ($request->filled('account_key')) {
            $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter((string) $request->query('account_key'));
            if ($expandedAccountKeys !== null) {
                $query->whereIn('account_key', $expandedAccountKeys);
            }
        }
        if ($request->filled('status')) {
            $query->where('status', strtolower(trim((string) $request->query('status'))));
        }
        if ($request->filled('user_owner_id')) {
            $query->where('user_owner_id', (int) $request->query('user_owner_id'));
        } elseif ($request->filled('owner')) {
            $ownerId = $this->resolveOwnerId($request->query('owner'), null);
            if ($ownerId !== null) {
                $query->where('user_owner_id', $ownerId);
            }
        }

        $campaigns = $query->orderBy('id')->get();

        return response()->json([
            'data' => $campaigns->map(fn (LinkedinCampaign $c): array => $this->formatCampaign($c))->values()->all(),
        ]);
    }

    public function showCampaign(Request $request, string $campaign): JsonResponse
    {
        $model = $this->findScopedCampaign($request, $campaign);
        if (! $model) {
            return response()->json(['message' => 'Campaign not found.'], 404);
        }

        return response()->json([
            'data' => $this->formatCampaign($model),
        ]);
    }

    public function updateCampaign(UpdateOutreachCampaignRequest $request, string $campaign): JsonResponse
    {
        $model = $this->findScopedCampaign($request, $campaign);
        if (! $model) {
            return response()->json(['message' => 'Campaign not found.'], 404);
        }

        $validated = $request->validated();

        $effectiveStart = array_key_exists('active_start_hour', $validated)
            ? (int) $validated['active_start_hour']
            : (int) ($model->active_start_hour ?? 8);
        $effectiveEnd = array_key_exists('active_end_hour', $validated)
            ? (int) $validated['active_end_hour']
            : (int) ($model->active_end_hour ?? 18);

        if ($effectiveEnd <= $effectiveStart) {
            return response()->json([
                'message' => 'active_end_hour must be greater than active_start_hour.',
                'errors' => [
                    'active_end_hour' => ['active_end_hour must be greater than active_start_hour.'],
                ],
            ], 422);
        }

        $effectiveMinDelay = array_key_exists('min_delay_seconds', $validated)
            ? (int) $validated['min_delay_seconds']
            : (int) ($model->min_delay_seconds ?? 180);
        $effectiveMaxDelay = array_key_exists('max_delay_seconds', $validated)
            ? (int) $validated['max_delay_seconds']
            : (int) ($model->max_delay_seconds ?? 420);

        if ($effectiveMaxDelay < $effectiveMinDelay) {
            return response()->json([
                'message' => 'max_delay_seconds must be greater than or equal to min_delay_seconds.',
                'errors' => [
                    'max_delay_seconds' => ['max_delay_seconds must be greater than or equal to min_delay_seconds.'],
                ],
            ], 422);
        }

        $updatable = [
            'name',
            'account_key',
            'brand_persona',
            'community_url',
            'reply_booking_url',
            'reply_knowledge_snippet',
            'asset_modal_eyebrow',
            'asset_modal_hook',
            'asset_modal_body',
            'asset_modal_cta',
            'asset_modal_reassurance',
            'asset_modal_delay_seconds',
            'brand_kit_json',
            'asset_blueprint_json',
            'status',
            'priority',
            'warmup_enabled',
            'warmup_cap_percent',
            'daily_connect_limit',
            'daily_dm_limit',
            'weekly_dm_limit',
            'weekly_connect_limit',
            'daily_follow_limit',
            'daily_like_limit',
            'daily_comment_limit',
            'min_delay_seconds',
            'max_delay_seconds',
            'active_days',
            'active_start_hour',
            'active_end_hour',
            'timezone',
            'sequence_steps',
        ];

        $updates = $this->extractCampaignSpecificUpdates($validated, $model);
        foreach ($updatable as $field) {
            if (array_key_exists($field, $validated) && ! array_key_exists($field, $updates)) {
                $updates[$field] = $validated[$field];
            }
        }

        if (array_key_exists('name', $updates) && is_string($updates['name'])) {
            $updates['name'] = trim($updates['name']);
        }
        if (array_key_exists('account_key', $updates) && is_string($updates['account_key'])) {
            $updates['account_key'] = trim($updates['account_key']) ?: 'default';
        }
        if (array_key_exists('user_owner_id', $validated) || array_key_exists('owner', $validated)) {
            $resolvedOwner = $this->resolveOwnerId(
                $validated['user_owner_id'] ?? $validated['owner'] ?? null,
                $model->user_owner_id
            );
            if ($resolvedOwner !== null) {
                $updates['user_owner_id'] = $resolvedOwner;
            }
        }

        if ($updates !== []) {
            $updates['user_updated_id'] = (int) ($request->user()?->id ?? $model->user_updated_id ?? 1);
            $model->fill($updates);
            $model->save();
        }

        return response()->json([
            'data' => $this->formatCampaign($model->fresh()),
        ]);
    }

    public function setupCampaign(SetupOutreachCampaignRequest $request, string $campaign): JsonResponse
    {
        $model = $this->findScopedCampaign($request, $campaign);
        if (! $model) {
            return response()->json(['message' => 'Campaign not found.'], 404);
        }

        $validated = $request->validated();

        $effectiveStart = array_key_exists('active_start_hour', $validated)
            ? (int) $validated['active_start_hour']
            : (int) ($model->active_start_hour ?? 8);
        $effectiveEnd = array_key_exists('active_end_hour', $validated)
            ? (int) $validated['active_end_hour']
            : (int) ($model->active_end_hour ?? 18);

        if ($effectiveEnd <= $effectiveStart) {
            return response()->json([
                'message' => 'active_end_hour must be greater than active_start_hour.',
                'errors' => [
                    'active_end_hour' => ['active_end_hour must be greater than active_start_hour.'],
                ],
            ], 422);
        }

        $effectiveMinDelay = array_key_exists('min_delay_seconds', $validated)
            ? (int) $validated['min_delay_seconds']
            : (int) ($model->min_delay_seconds ?? 180);
        $effectiveMaxDelay = array_key_exists('max_delay_seconds', $validated)
            ? (int) $validated['max_delay_seconds']
            : (int) ($model->max_delay_seconds ?? 420);

        if ($effectiveMaxDelay < $effectiveMinDelay) {
            return response()->json([
                'message' => 'max_delay_seconds must be greater than or equal to min_delay_seconds.',
                'errors' => [
                    'max_delay_seconds' => ['max_delay_seconds must be greater than or equal to min_delay_seconds.'],
                ],
            ], 422);
        }

        $blueprintKey = isset($validated['blueprint_key']) && trim((string) $validated['blueprint_key']) !== ''
            ? strtolower(trim((string) $validated['blueprint_key']))
            : null;

        $updates = $this->extractCampaignSpecificUpdates($validated, $model, hydrateBlueprintDefaults: true);

        $passthrough = [
            'name',
            'account_key',
            'brand_persona',
            'community_url',
            'reply_booking_url',
            'reply_knowledge_snippet',
            'asset_modal_eyebrow',
            'asset_modal_hook',
            'asset_modal_body',
            'asset_modal_cta',
            'asset_modal_reassurance',
            'asset_modal_delay_seconds',
            'status',
            'priority',
            'warmup_enabled',
            'warmup_cap_percent',
            'daily_connect_limit',
            'daily_dm_limit',
            'weekly_dm_limit',
            'weekly_connect_limit',
            'daily_follow_limit',
            'daily_like_limit',
            'daily_comment_limit',
            'min_delay_seconds',
            'max_delay_seconds',
            'active_days',
            'active_start_hour',
            'active_end_hour',
            'timezone',
            'sequence_steps',
        ];

        foreach ($passthrough as $field) {
            if (array_key_exists($field, $validated) && ! array_key_exists($field, $updates)) {
                $updates[$field] = $validated[$field];
            }
        }

        $includeSequence = (bool) ($validated['include_sequence'] ?? false);
        if ($includeSequence && $blueprintKey !== null && ! array_key_exists('sequence_steps', $validated)) {
            $starterSequence = OutreachAssetBlueprintRegistry::starterSequenceFor(
                $blueprintKey,
                $model->effectivePlatform()
            );
            if ($starterSequence !== []) {
                $updates['sequence_steps'] = $starterSequence;
            }
        }

        if (array_key_exists('name', $updates) && is_string($updates['name'])) {
            $updates['name'] = trim($updates['name']);
        }
        if (array_key_exists('account_key', $updates) && is_string($updates['account_key'])) {
            $updates['account_key'] = trim($updates['account_key']) ?: 'default';
        }
        if (array_key_exists('user_owner_id', $validated) || array_key_exists('owner', $validated)) {
            $resolvedOwner = $this->resolveOwnerId(
                $validated['user_owner_id'] ?? $validated['owner'] ?? null,
                $model->user_owner_id
            );
            if ($resolvedOwner !== null) {
                $updates['user_owner_id'] = $resolvedOwner;
            }
        }

        $changes = $this->computeCampaignDiff($model, $updates);
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        if ($dryRun) {
            $preview = clone $model;
            $preview->fill($updates);

            return response()->json([
                'dry_run' => true,
                'blueprint_applied' => $blueprintKey,
                'changes' => $changes,
                'preview_campaign' => $this->formatCampaign($preview),
                'asset_preview_url' => $this->campaignAssetPreviewUrl($model),
            ]);
        }

        if ($updates !== []) {
            $updates['user_updated_id'] = (int) ($request->user()?->id ?? $model->user_updated_id ?? 1);
            $model->fill($updates);
            $model->save();
        }

        $fresh = $model->fresh();

        return response()->json([
            'data' => $this->formatCampaign($fresh),
            'blueprint_applied' => $blueprintKey,
            'changes' => $changes,
            'asset_preview_url' => $this->campaignAssetPreviewUrl($fresh),
        ]);
    }

    public function resetCampaign(ResetOutreachCampaignRequest $request, string $campaign): JsonResponse
    {
        $model = $this->findScopedCampaign($request, $campaign);
        if (! $model) {
            return response()->json(['message' => 'Campaign not found.'], 404);
        }

        $validated = $request->validated();
        $scope = (string) $validated['scope'];
        $dryRun = (bool) ($validated['dry_run'] ?? false);
        $confirm = (bool) ($validated['confirm'] ?? false);
        $blueprintKey = isset($validated['blueprint_key']) && trim((string) $validated['blueprint_key']) !== ''
            ? strtolower(trim((string) $validated['blueprint_key']))
            : null;

        $includesConfig = in_array($scope, ['config', 'all'], true);
        $includesAssets = in_array($scope, ['assets', 'all'], true);
        $includesRecipients = in_array($scope, ['recipients', 'all'], true);

        $user = $request->user();

        if ($includesRecipients) {
            $hasElevated = ApiKeyScopes::tokenAllows($user, ApiKeyScopes::OUTREACH_ENROLL)
                || ApiKeyScopes::tokenAllows($user, ApiKeyScopes::OPS_ADMIN);

            if (! $hasElevated) {
                return response()->json([
                    'message' => 'Missing required API scope: '.ApiKeyScopes::OUTREACH_ENROLL.'. Resetting campaign recipients requires outreach:enroll or ops:admin.',
                    'required_scope' => ApiKeyScopes::OUTREACH_ENROLL,
                    'granted_scopes' => ApiKeyScopes::grantedScopesForUser($user),
                ], 403);
            }
        }

        if (($includesConfig || $includesAssets) && ! ApiKeyScopes::tokenAllows($user, ApiKeyScopes::CRM_WRITE)) {
            return response()->json([
                'message' => 'Missing required API scope: '.ApiKeyScopes::CRM_WRITE.'.',
                'required_scope' => ApiKeyScopes::CRM_WRITE,
                'granted_scopes' => ApiKeyScopes::grantedScopesForUser($user),
            ], 403);
        }

        if ($includesRecipients && ! $dryRun && ! $confirm) {
            return response()->json([
                'message' => 'Pass confirm=true to reset campaign recipients',
                'errors' => [
                    'confirm' => ['Pass confirm=true to reset campaign recipients'],
                ],
            ], 422);
        }

        $configUpdates = [];
        $configChanges = [];
        if ($includesConfig) {
            $configUpdates = [
                'reply_booking_url' => null,
                'reply_knowledge_snippet' => null,
                'asset_modal_eyebrow' => null,
                'asset_modal_hook' => null,
                'asset_modal_body' => null,
                'asset_modal_cta' => null,
                'asset_modal_reassurance' => null,
                'asset_modal_delay_seconds' => null,
                'brand_kit_json' => null,
                'asset_blueprint_json' => null,
            ];

            if ($blueprintKey !== null) {
                $hydrated = $this->hydrateBlueprintPayload($blueprintKey);
                $configUpdates = array_merge($configUpdates, $hydrated);
            }

            $configChanges = $this->computeCampaignDiff($model, $configUpdates);
        }

        $teamId = $this->resolveTeamId($request);
        $assetsMarkedCount = 0;
        if ($includesAssets) {
            $assetsQuery = OutreachAsset::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('linkedin_campaign_id', $model->id);
            if ($teamId !== null) {
                $assetsQuery->where('team_id', $teamId);
            }

            $assetsMarkedCount = (clone $assetsQuery)->count();

            if (! $dryRun && $assetsMarkedCount > 0) {
                $assetsQuery->update([
                    'status' => OutreachAsset::STATUS_PENDING,
                    'rendered_html' => null,
                    'pdf_path' => null,
                    'last_error' => null,
                    'generated_at' => null,
                    'user_updated_id' => (int) ($request->user()?->id ?? $model->user_updated_id ?? 1),
                ]);
            }
        }

        $recipientsResetCount = 0;
        $recipientsPreservedSentCount = 0;
        if ($includesRecipients) {
            $allRecipientsQuery = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('linkedin_campaign_id', $model->id);

            $resettableQuery = (clone $allRecipientsQuery)
                ->whereIn('status', [
                    LinkedinCampaignRecipient::STATUS_FAILED,
                    LinkedinCampaignRecipient::STATUS_LEASED,
                    LinkedinCampaignRecipient::STATUS_QUEUED,
                    LinkedinCampaignRecipient::STATUS_SKIPPED,
                    'pending',
                    'error',
                ])
                ->whereNull('connect_sent_at')
                ->whereNull('last_dm_sent_at')
                ->whereNull('replied_at')
                ->whereNull('completed_at');

            $totalRecipients = (clone $allRecipientsQuery)->count();
            $recipientsResetCount = (clone $resettableQuery)->count();
            $recipientsPreservedSentCount = max(0, $totalRecipients - $recipientsResetCount);

            if (! $dryRun && $recipientsResetCount > 0) {
                $resettableQuery->update([
                    'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
                    'current_step' => 0,
                    'attempt_count' => 0,
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'lease_token' => null,
                    'leased_at' => null,
                    'lease_expires_at' => null,
                    'worker_id' => null,
                    'next_action_at' => null,
                ]);

                $remainingFailed = (clone $allRecipientsQuery)
                    ->where('status', LinkedinCampaignRecipient::STATUS_FAILED)
                    ->count();
                $model->failed_count = $remainingFailed;
                $model->save();
            }
        }

        if ($dryRun) {
            $preview = clone $model;
            if ($configUpdates !== []) {
                $preview->fill($configUpdates);
            }

            return response()->json([
                'dry_run' => true,
                'scope' => $scope,
                'blueprint_applied' => $blueprintKey,
                'changes' => $configChanges,
                'assets_marked_for_regeneration' => $assetsMarkedCount,
                'recipients_reset' => $recipientsResetCount,
                'recipients_preserved_sent' => $recipientsPreservedSentCount,
                'preview_campaign' => $this->formatCampaign($preview),
            ]);
        }

        if ($configUpdates !== []) {
            $configUpdates['user_updated_id'] = (int) ($request->user()?->id ?? $model->user_updated_id ?? 1);
            $model->fill($configUpdates);
            $model->save();
        }

        return response()->json([
            'dry_run' => false,
            'scope' => $scope,
            'blueprint_applied' => $blueprintKey,
            'changes' => $configChanges,
            'assets_marked_for_regeneration' => $assetsMarkedCount,
            'recipients_reset' => $recipientsResetCount,
            'recipients_preserved_sent' => $recipientsPreservedSentCount,
            'data' => $this->formatCampaign($model->fresh()),
        ]);
    }

    protected function findScopedCampaign(Request $request, string $identifier): ?LinkedinCampaign
    {
        $teamId = $this->resolveTeamId($request);
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        $query = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class);
        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $query->where(function ($q) use ($identifier) {
            $q->where('external_id', $identifier);
            if (ctype_digit($identifier)) {
                $q->orWhere('id', (int) $identifier);
            }
        });

        return $query->first();
    }

    public function storeCampaign(StoreOutreachCampaignRequest $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validated();

        $requestsEnrollment = collect($validated['leads'] ?? [])->contains(function (array $item): bool {
            if ((bool) ($item['suppress_outreach'] ?? false)) {
                return false;
            }

            return ! empty($item['campaigns']) && is_array($item['campaigns']);
        });

        if ($requestsEnrollment && ! ApiKeyScopes::tokenAllows($request->user(), ApiKeyScopes::OUTREACH_ENROLL)) {
            return response()->json([
                'message' => 'Missing required API scope: '.ApiKeyScopes::OUTREACH_ENROLL.'. Remove campaign enrollments or mint a key with outreach:enroll enabled.',
                'required_scope' => ApiKeyScopes::OUTREACH_ENROLL,
                'granted_scopes' => ApiKeyScopes::grantedScopesForUser($request->user()),
            ], 403);
        }

        $platform = strtolower(trim((string) ($validated['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN)));
        $accountKey = trim((string) ($validated['account_key'] ?? 'default')) ?: 'default';
        $name = trim((string) $validated['name']);
        $findOrCreate = (bool) ($validated['find_or_create'] ?? true);

        $ownerId = $this->resolveOwnerId(
            $validated['user_owner_id'] ?? $validated['owner'] ?? null,
            (int) ($request->user()?->id ?? 1)
        );

        if ($findOrCreate) {
            $existingQuery = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('name', $name)
                ->where('platform', $platform)
                ->where('account_key', $accountKey);

            if ($teamId !== null) {
                $existingQuery->where('team_id', $teamId);
            }

            $existing = $existingQuery->first();
            if ($existing) {
                return response()->json([
                    'data' => $this->formatCampaign($existing),
                    'meta' => ['created' => false],
                ], 200);
            }
        }

        $defaultSteps = $this->defaultSequenceStepsForPlatform($platform);
        $specifics = $this->extractCampaignSpecificUpdates($validated, null, hydrateBlueprintDefaults: true);

        $campaign = LinkedinCampaign::create(array_merge([
            'team_id' => $teamId,
            'name' => $name,
            'platform' => $platform,
            'account_key' => $accountKey,
            'brand_persona' => $validated['brand_persona'] ?? null,
            'community_url' => $validated['community_url'] ?? null,
            'reply_booking_url' => $validated['reply_booking_url'] ?? null,
            'reply_knowledge_snippet' => $validated['reply_knowledge_snippet'] ?? null,
            'asset_modal_eyebrow' => $validated['asset_modal_eyebrow'] ?? null,
            'asset_modal_hook' => $validated['asset_modal_hook'] ?? null,
            'asset_modal_body' => $validated['asset_modal_body'] ?? null,
            'asset_modal_cta' => $validated['asset_modal_cta'] ?? null,
            'asset_modal_reassurance' => $validated['asset_modal_reassurance'] ?? null,
            'asset_modal_delay_seconds' => $validated['asset_modal_delay_seconds'] ?? null,
            'brand_kit_json' => null,
            'asset_blueprint_json' => null,
            'status' => $validated['status'] ?? LinkedinCampaign::STATUS_DRAFT,
            'priority' => (int) ($validated['priority'] ?? 0),
            'warmup_enabled' => (bool) ($validated['warmup_enabled'] ?? true),
            'warmup_cap_percent' => (int) ($validated['warmup_cap_percent'] ?? 40),
            'daily_connect_limit' => (int) ($validated['daily_connect_limit'] ?? 15),
            'daily_dm_limit' => (int) ($validated['daily_dm_limit'] ?? 30),
            'weekly_dm_limit' => array_key_exists('weekly_dm_limit', $validated)
                ? ($validated['weekly_dm_limit'] !== null ? (int) $validated['weekly_dm_limit'] : null)
                : ($platform === LinkedinCampaign::PLATFORM_SKOOL ? LinkedinCampaign::DEFAULT_SKOOL_WEEKLY_DM_LIMIT : null),
            'weekly_connect_limit' => (int) ($validated['weekly_connect_limit'] ?? 80),
            'daily_follow_limit' => (int) ($validated['daily_follow_limit'] ?? 30),
            'daily_like_limit' => (int) ($validated['daily_like_limit'] ?? 60),
            'daily_comment_limit' => (int) ($validated['daily_comment_limit'] ?? 15),
            'min_delay_seconds' => (int) ($validated['min_delay_seconds'] ?? 180),
            'max_delay_seconds' => (int) ($validated['max_delay_seconds'] ?? 420),
            'active_days' => $validated['active_days'] ?? [1, 2, 3, 4, 5],
            'active_start_hour' => (int) ($validated['active_start_hour'] ?? 8),
            'active_end_hour' => (int) ($validated['active_end_hour'] ?? 18),
            'timezone' => $validated['timezone'] ?? 'Africa/Johannesburg',
            'sequence_steps' => $validated['sequence_steps'] ?? $defaultSteps,
            'user_owner_id' => $ownerId,
            'user_created_id' => (int) ($request->user()?->id ?? $ownerId),
        ], $specifics));

        return response()->json([
            'data' => $this->formatCampaign($campaign),
            'meta' => ['created' => true],
        ], 201);
    }

    public function ingest(IngestOutreachLeadsRequest $request): JsonResponse
    {
        $teamId = $this->resolveTeamId($request);
        $validated = $request->validated();

        $requestsEnrollment = collect($validated['leads'] ?? [])->contains(function (array $item): bool {
            if ((bool) ($item['suppress_outreach'] ?? false)) {
                return false;
            }

            return ! empty($item['campaigns']) && is_array($item['campaigns']);
        });

        if ($requestsEnrollment && ! ApiKeyScopes::tokenAllows($request->user(), ApiKeyScopes::OUTREACH_ENROLL)) {
            return response()->json([
                'message' => 'Missing required API scope: '.ApiKeyScopes::OUTREACH_ENROLL.'. Remove campaign enrollments or mint a key with outreach:enroll enabled.',
                'required_scope' => ApiKeyScopes::OUTREACH_ENROLL,
                'granted_scopes' => ApiKeyScopes::grantedScopesForUser($request->user()),
            ], 403);
        }

        $authUserId = (int) ($request->user()?->id ?? 1);
        $defaultOwnerId = $this->resolveOwnerId(
            $validated['user_owner_id'] ?? $validated['owner'] ?? null,
            $authUserId
        );

        if ($defaultOwnerId === null) {
            return response()->json([
                'message' => 'Requested default owner could not be resolved.',
            ], 422);
        }

        $defaultSource = trim((string) ($validated['default_source'] ?? ''));
        $defaultStageName = trim((string) ($validated['default_stage'] ?? ''));
        $suppressTerminal = (bool) ($validated['suppress_terminal_stages'] ?? true);

        $pipeline = Pipeline::where('model', Lead::class)->first();
        $allStages = $pipeline
            ? $pipeline->pipelineStages()->orderBy('order')->get()
            : collect();
        $firstStage = $allStages->first();

        $summary = [
            'processed' => 0,
            'leads_created' => 0,
            'leads_updated' => 0,
            'people_created' => 0,
            'organizations_created' => 0,
            'tasks_created' => 0,
            'enrolled_by_platform' => [],
            'skipped_no_url' => 0,
            'skipped_duplicate' => 0,
            'suppressed' => 0,
        ];
        $results = [];

        foreach ($validated['leads'] as $item) {
            $summary['processed']++;

            $rowOwnerId = isset($item['user_owner_id']) || isset($item['owner'])
                ? ($this->resolveOwnerId($item['user_owner_id'] ?? $item['owner'], $defaultOwnerId) ?? $defaultOwnerId)
                : $defaultOwnerId;

            $rowResult = DB::transaction(function () use (
                $item,
                $teamId,
                $authUserId,
                $rowOwnerId,
                $defaultSource,
                $defaultStageName,
                $suppressTerminal,
                $pipeline,
                $allStages,
                $firstStage,
                &$summary
            ): array {
                $companyName = $this->cleanString($item['company'] ?? null);
                $website = $this->cleanString($item['website'] ?? null);
                $role = $this->cleanString($item['role'] ?? null);
                $email = $this->cleanString($item['email'] ?? null);
                $phone = $this->cleanString($item['phone'] ?? null);

                $socials = [
                    'linkedin' => $this->sanitizeSocialUrl($item['linkedin'] ?? null, 'linkedin'),
                    'skool' => $this->sanitizeSocialUrl($item['skool'] ?? null, 'skool'),
                    'instagram' => $this->sanitizeSocialUrl($item['instagram'] ?? null, 'instagram'),
                    'facebook' => $this->sanitizeSocialUrl($item['facebook'] ?? null, 'facebook'),
                    'x_handle' => $this->sanitizeSocialUrl($item['x_handle'] ?? null, 'x'),
                ];

                [$firstName, $lastName] = $this->resolvePersonName(
                    $item['first_name'] ?? null,
                    $item['last_name'] ?? null,
                    $item['full_name'] ?? null,
                    $companyName
                );

                // 1. Organization upsert
                $organization = null;
                if ($companyName !== null) {
                    $organization = Organization::query()
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($companyName, 'UTF-8')])
                        ->first();

                    if (! $organization) {
                        $organization = Organization::create([
                            'external_id' => Uuid::uuid4()->toString(),
                            'name' => $companyName,
                            'description' => $website ? "Website: {$website}" : null,
                            'user_owner_id' => $rowOwnerId,
                            'user_created_id' => $authUserId,
                        ]);
                        $summary['organizations_created']++;
                    } elseif ($website && ! $organization->description) {
                        $organization->description = "Website: {$website}";
                        $organization->saveQuietly();
                    }
                }

                // 2. Person upsert (match by social handle, email, or name+org)
                $person = $this->findExistingPerson($socials, $email, $firstName, $lastName, $organization?->id);
                if (! $person) {
                    $person = Person::create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'title' => $role,
                        'organization_id' => $organization?->id,
                        'linkedin' => $socials['linkedin'],
                        'skool' => $socials['skool'],
                        'instagram' => $socials['instagram'],
                        'facebook' => $socials['facebook'],
                        'x_handle' => $socials['x_handle'],
                        'user_owner_id' => $rowOwnerId,
                        'user_created_id' => $authUserId,
                    ]);
                    $summary['people_created']++;
                } else {
                    $personDirty = false;
                    foreach ($socials as $field => $val) {
                        if ($val !== null && empty($person->{$field})) {
                            $person->{$field} = $val;
                            $personDirty = true;
                        }
                    }
                    if ($role && ! $person->title) {
                        $person->title = $role;
                        $personDirty = true;
                    }
                    if ($organization && ! $person->organization_id) {
                        $person->organization_id = $organization->id;
                        $personDirty = true;
                    }
                    if ($personDirty) {
                        $person->saveQuietly();
                    }
                }

                // 3. Attach Email & Phone if missing
                if ($email !== null) {
                    $normalizedEmail = strtolower($email);
                    $hasEmail = $person->emails()->get()->contains(
                        fn ($e): bool => strtolower((string) $e->address) === $normalizedEmail
                    );
                    if (! $hasEmail) {
                        $person->emails()->create([
                            'external_id' => Uuid::uuid4()->toString(),
                            'address' => $normalizedEmail,
                            'type' => 'work',
                            'primary' => $person->emails()->count() === 0 ? 1 : 0,
                        ]);
                    }
                }

                if ($phone !== null) {
                    $hasPhone = $person->phones()->get()->contains(
                        fn ($p): bool => trim((string) $p->number) === $phone
                    );
                    if (! $hasPhone) {
                        $person->phones()->create([
                            'external_id' => Uuid::uuid4()->toString(),
                            'number' => $phone,
                            'type' => 'mobile',
                            'primary' => $person->phones()->count() === 0 ? 1 : 0,
                        ]);
                    }
                }

                // 4. Resolve LeadSource, PipelineStage, Labels
                $sourceName = $this->cleanString($item['lead_source'] ?? null) ?? ($defaultSource !== '' ? $defaultSource : null);
                $leadSource = $sourceName
                    ? LeadSource::firstOrCreate(
                        ['name' => $sourceName],
                        ['external_id' => Uuid::uuid4()->toString()]
                    )
                    : null;

                $stage = $this->resolvePipelineStage(
                    $allStages,
                    $item['pipeline_stage_id'] ?? null,
                    $item['pipeline_stage'] ?? ($defaultStageName !== '' ? $defaultStageName : null),
                    $firstStage
                );

                $displayName = trim($firstName.' '.($lastName ?? ''));
                $leadTitle = mb_substr(
                    $this->cleanString($item['title'] ?? null)
                        ?? ($companyName && $role ? "{$companyName} - {$role}"
                            : ($companyName ? "{$companyName} - {$displayName}" : "{$displayName} - Lead")),
                    0,
                    255,
                    'UTF-8'
                );

                $description = $this->cleanString($item['description'] ?? null);

                // 5. Lead upsert
                $lead = $this->findExistingLead(
                    $item['crm_lead_id'] ?? null,
                    $person->id,
                    $organization?->id,
                    $leadTitle,
                    $rowOwnerId
                );

                $leadAction = 'updated';
                if (! $lead) {
                    $lead = Lead::create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'person_id' => $person->id,
                        'organization_id' => $organization?->id,
                        'title' => $leadTitle,
                        'description' => $description,
                        'amount' => isset($item['amount']) ? (int) round(((float) $item['amount']) * 100) : null,
                        'currency' => $item['currency'] ?? config('laravel-crm.currency', 'USD'),
                        'lead_source_id' => $leadSource?->id,
                        'lead_status_id' => 1,
                        'user_owner_id' => $rowOwnerId,
                        'user_assigned_id' => $rowOwnerId,
                        'user_created_id' => $authUserId,
                        'linkedin' => $socials['linkedin'],
                        'skool' => $socials['skool'],
                        'instagram' => $socials['instagram'],
                        'facebook' => $socials['facebook'],
                        'x_handle' => $socials['x_handle'],
                        'pipeline_id' => $pipeline?->id,
                        'pipeline_stage_id' => $stage?->id,
                    ]);
                    $leadAction = 'created';
                    $summary['leads_created']++;
                } else {
                    foreach ($socials as $field => $val) {
                        if ($val !== null && empty($lead->{$field})) {
                            $lead->{$field} = $val;
                        }
                    }
                    if ($description !== null && ! $lead->description) {
                        $lead->description = $description;
                    }
                    if ($leadSource && ! $lead->lead_source_id) {
                        $lead->lead_source_id = $leadSource->id;
                    }
                    if ($stage && (isset($item['pipeline_stage']) || isset($item['pipeline_stage_id']))) {
                        $lead->pipeline_id = $pipeline?->id ?? $lead->pipeline_id;
                        $lead->pipeline_stage_id = $stage->id;
                    }
                    $lead->user_owner_id = $rowOwnerId;
                    $lead->user_assigned_id = $rowOwnerId;
                    $lead->saveQuietly();
                    $summary['leads_updated']++;
                }

                // Sync labels by name or external_id
                if (! empty($item['labels']) && is_array($item['labels'])) {
                    $labelIds = [];
                    foreach ($item['labels'] as $labelSpec) {
                        $labelName = $this->cleanString($labelSpec);
                        if ($labelName === null) {
                            continue;
                        }
                        $label = Label::where('external_id', $labelName)->first()
                            ?? Label::firstOrCreate(
                                ['name' => $labelName],
                                ['external_id' => Uuid::uuid4()->toString(), 'hex' => '05b3a9']
                            );
                        $labelIds[] = $label->id;
                    }
                    if (! empty($labelIds)) {
                        $lead->labels()->syncWithoutDetaching($labelIds);
                    }
                }

                // 6. Multi-platform campaign enrollment (runs before initial task mandate so enrolled leads skip duplicate connection tasks)
                $isSuppressed = (bool) ($item['suppress_outreach'] ?? false)
                    || ($suppressTerminal && $this->isTerminalStage($stage?->name));

                $enrollments = [];
                $campaignsMap = is_array($item['campaigns'] ?? null) ? $item['campaigns'] : [];

                if ($isSuppressed && ! empty($campaignsMap)) {
                    $summary['suppressed']++;
                    $enrollments = [
                        '_suppressed' => true,
                        '_reason' => $stage?->name ? "Stage '{$stage->name}' suppressed" : 'Marked suppress_outreach',
                    ];
                } elseif (! empty($campaignsMap)) {
                    $opener = $this->cleanString($item['personalized_opener'] ?? null);
                    $metadata = is_array($item['metadata'] ?? null) ? $item['metadata'] : null;

                    foreach ($campaignsMap as $platform => $campaignIdentifier) {
                        $platformKey = strtolower(trim((string) $platform));
                        $identifier = $this->cleanString($campaignIdentifier);
                        if ($identifier === null) {
                            continue;
                        }

                        $campaignQuery = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class);
                        if ($teamId !== null) {
                            $campaignQuery->where('team_id', $teamId);
                        }
                        $campaign = $campaignQuery
                            ->where(function ($q) use ($identifier): void {
                                $q->where('external_id', $identifier)->orWhere('name', $identifier);
                            })
                            ->where('platform', $platformKey)
                            ->first();

                        if (! $campaign) {
                            $enrollments[$platformKey] = ['status' => 'campaign_not_found', 'campaign' => $identifier];

                            continue;
                        }

                        $res = $this->outreachService->enrollLeads($campaign, collect([$lead]));
                        $recipientId = null;

                        if ($res['enrolled'] > 0 && ! empty($res['recipients'][0])) {
                            /** @var LinkedinCampaignRecipient $recipient */
                            $recipient = $res['recipients'][0];
                            $recipientId = $recipient->external_id;
                            $recipientDirty = false;
                            if ($opener !== null) {
                                $recipient->personalized_opener = $opener;
                                $recipientDirty = true;
                            }
                            if ($metadata !== null) {
                                $recipient->metadata = array_merge($recipient->metadata ?? [], $metadata);
                                $recipientDirty = true;
                            }
                            if ($recipientDirty) {
                                $recipient->saveQuietly();
                            }

                            $summary['enrolled_by_platform'][$platformKey] = ($summary['enrolled_by_platform'][$platformKey] ?? 0) + 1;
                            $enrollments[$platformKey] = [
                                'status' => 'enrolled',
                                'campaign_id' => $campaign->external_id,
                                'recipient_id' => $recipientId,
                            ];
                        } elseif ($res['skipped_duplicate'] > 0) {
                            $summary['skipped_duplicate']++;
                            $enrollments[$platformKey] = [
                                'status' => 'duplicate',
                                'campaign_id' => $campaign->external_id,
                            ];
                        } else {
                            $summary['skipped_no_url']++;
                            $enrollments[$platformKey] = [
                                'status' => 'skipped_no_url',
                                'campaign_id' => $campaign->external_id,
                            ];
                        }
                    }
                }

                // 7. Mandate / backfill initial playbook task for active non-suppressed, non-enrolled leads
                $initialTask = null;
                if (! $isSuppressed) {
                    $playbookService = $this->playbookService ?? app(SalesPlaybookService::class);
                    $initialTask = $playbookService->ensureInitialTaskForLead($lead);
                    if ($initialTask) {
                        $summary['tasks_created']++;
                    }
                }

                return [
                    'client_ref' => $item['client_ref'] ?? null,
                    'action' => $leadAction,
                    'lead_id' => $lead->external_id,
                    'person_id' => $person->external_id,
                    'organization_id' => $organization?->external_id,
                    'owner_id' => $rowOwnerId,
                    'pipeline_stage' => $stage?->name,
                    'task_id' => $initialTask?->external_id,
                    'task_name' => $initialTask?->name,
                    'enrollments' => $enrollments,
                ];
            });

            $results[] = $rowResult;
        }

        if ($summary['leads_created'] > 0) {
            NumberGeneratorService::reset(Lead::class);
        }

        return response()->json([
            'data' => [
                'summary' => $summary,
                'results' => $results,
            ],
        ]);
    }

    protected function resolveTeamId(Request $request): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $teamId = $request->user()?->currentTeam?->id;

        return $teamId !== null ? (int) $teamId : null;
    }

    protected function resolveOwnerId(mixed $identifier, ?int $fallback): ?int
    {
        if ($identifier === null || $identifier === '') {
            return $fallback;
        }

        if (is_numeric($identifier)) {
            $found = DB::table('users')->where('id', (int) $identifier)->value('id');

            return $found !== null ? (int) $found : null;
        }

        $needle = mb_strtolower(trim((string) $identifier), 'UTF-8');
        $found = DB::table('users')
            ->whereRaw('LOWER(name) = ?', [$needle])
            ->orWhereRaw('LOWER(email) = ?', [$needle])
            ->value('id');

        return $found !== null ? (int) $found : null;
    }

    protected function resolvePersonName(?string $firstName, ?string $lastName, ?string $fullName, ?string $companyName): array
    {
        $first = $this->cleanString($firstName);
        $last = $this->cleanString($lastName);
        $full = $this->cleanString($fullName);

        if ($first === null && $full !== null) {
            $parts = preg_split('/\s+/', $full, 2) ?: [];
            $first = $parts[0] ?? null;
            $last = $last ?? ($parts[1] ?? null);
        }

        if ($first === null) {
            $first = $companyName ? mb_substr("{$companyName} Team", 0, 255, 'UTF-8') : 'Prospect';
        }

        return [$first, $last];
    }

    /**
     * @param  array<string, string|null>  $socials
     */
    protected function findExistingPerson(array $socials, ?string $email, string $firstName, ?string $lastName, ?int $organizationId): ?Person
    {
        foreach ($socials as $field => $val) {
            if ($val === null) {
                continue;
            }
            $found = Person::where($field, $val)->first();
            if ($found) {
                return $found;
            }
        }

        if ($email !== null) {
            $normalizedEmail = strtolower($email);
            $matched = Person::with('emails')->get()->first(function (Person $p) use ($normalizedEmail): bool {
                return $p->emails->contains(fn ($e): bool => strtolower((string) $e->address) === $normalizedEmail);
            });
            if ($matched) {
                return $matched;
            }
        }

        if ($organizationId !== null) {
            return Person::where('organization_id', $organizationId)
                ->get()
                ->first(function (Person $p) use ($firstName, $lastName): bool {
                    return mb_strtolower((string) $p->first_name, 'UTF-8') === mb_strtolower($firstName, 'UTF-8')
                        && mb_strtolower((string) ($p->last_name ?? ''), 'UTF-8') === mb_strtolower((string) ($lastName ?? ''), 'UTF-8');
                });
        }

        return null;
    }

    protected function findExistingLead(?string $crmLeadId, int $personId, ?int $organizationId, string $title, int $ownerId): ?Lead
    {
        if ($crmLeadId) {
            $byUuid = Lead::where('external_id', $crmLeadId)->first();
            if ($byUuid) {
                return $byUuid;
            }
        }

        $byPerson = Lead::where('person_id', $personId)
            ->where('user_owner_id', $ownerId)
            ->first();
        if ($byPerson) {
            return $byPerson;
        }

        if ($organizationId !== null) {
            return Lead::where('organization_id', $organizationId)
                ->where('user_owner_id', $ownerId)
                ->where('title', $title)
                ->first();
        }

        return null;
    }

    protected function resolvePipelineStage($stages, ?string $stageUuid, ?string $stageName, ?PipelineStage $fallback): ?PipelineStage
    {
        if ($stageUuid) {
            $byId = $stages->firstWhere('external_id', $stageUuid);
            if ($byId) {
                return $byId;
            }
        }

        if ($stageName) {
            $needle = mb_strtolower(trim($stageName), 'UTF-8');
            $exact = $stages->first(fn (PipelineStage $s): bool => mb_strtolower($s->name, 'UTF-8') === $needle);
            if ($exact) {
                return $exact;
            }
            $contains = $stages->first(fn (PipelineStage $s): bool => str_contains(mb_strtolower($s->name, 'UTF-8'), $needle));
            if ($contains) {
                return $contains;
            }
        }

        return $fallback;
    }

    protected function isTerminalStage(?string $stageName): bool
    {
        if (! $stageName) {
            return false;
        }

        $lower = mb_strtolower($stageName, 'UTF-8');
        foreach (LinkedinOutreachService::STOP_OUTREACH_STAGE_KEYWORDS as $keyword) {
            if (str_contains($lower, $keyword)) {
                return true;
            }
        }

        return false;
    }

    protected function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    protected function sanitizeSocialUrl(mixed $value, string $platform): ?string
    {
        $cleaned = $this->cleanString($value);
        if ($cleaned === null) {
            return null;
        }

        if (preg_match('/[\s{}\<\>"\'\\\\;`\x00-\x1F\x7F]/u', $cleaned)) {
            return null;
        }

        if (LinkedinCampaignRecipient::normalizeProfileUrl($platform, $cleaned) === null) {
            return null;
        }

        if (mb_strlen($cleaned, 'UTF-8') > 255) {
            $withoutQuery = preg_replace('/[?#].*$/', '', $cleaned);
            $cleaned = is_string($withoutQuery) ? trim($withoutQuery) : $cleaned;

            if ($cleaned === '' || mb_strlen($cleaned, 'UTF-8') > 255) {
                return null;
            }
        }

        return $cleaned;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function extractCampaignSpecificUpdates(
        array $validated,
        ?LinkedinCampaign $existing = null,
        bool $hydrateBlueprintDefaults = false
    ): array {
        $updates = [];

        $blueprintKey = isset($validated['blueprint_key']) && trim((string) $validated['blueprint_key']) !== ''
            ? strtolower(trim((string) $validated['blueprint_key']))
            : null;

        if ($blueprintKey !== null) {
            $hydrated = $this->hydrateBlueprintPayload($blueprintKey);
            if ($hydrateBlueprintDefaults) {
                $updates = array_merge($updates, $hydrated);
            } else {
                $updates['asset_blueprint_json'] = $hydrated['asset_blueprint_json'];
                if ($existing === null || empty($existing->brand_kit_json)) {
                    $updates['brand_kit_json'] = $hydrated['brand_kit_json'];
                }
            }
        }

        $hasBrandKit = array_key_exists('brand_kit_json', $validated) || array_key_exists('brand_kit', $validated);
        if ($hasBrandKit) {
            $rawBrandKit = array_key_exists('brand_kit_json', $validated)
                ? $validated['brand_kit_json']
                : $validated['brand_kit'];

            if (is_array($rawBrandKit)) {
                $baseBrandKit = is_array($updates['brand_kit_json'] ?? null) ? $updates['brand_kit_json'] : [];
                $updates['brand_kit_json'] = array_merge($baseBrandKit, $rawBrandKit);
            } else {
                $updates['brand_kit_json'] = null;
            }
        }

        $hasAssetBlueprint = array_key_exists('asset_blueprint_json', $validated) || array_key_exists('asset_blueprint', $validated);
        if ($hasAssetBlueprint) {
            $rawBlueprint = array_key_exists('asset_blueprint_json', $validated)
                ? $validated['asset_blueprint_json']
                : $validated['asset_blueprint'];

            if (is_array($rawBlueprint)) {
                $baseBlueprint = is_array($updates['asset_blueprint_json'] ?? null) ? $updates['asset_blueprint_json'] : [];
                $updates['asset_blueprint_json'] = array_merge($baseBlueprint, $rawBlueprint);
                if ($blueprintKey !== null && empty($updates['asset_blueprint_json']['blueprint_key'])) {
                    $updates['asset_blueprint_json']['blueprint_key'] = $blueprintKey;
                    $updates['asset_blueprint_json']['key'] = $blueprintKey;
                }
            } else {
                $updates['asset_blueprint_json'] = null;
            }
        }

        $modalFields = [
            'asset_modal_eyebrow',
            'asset_modal_hook',
            'asset_modal_body',
            'asset_modal_cta',
            'asset_modal_reassurance',
            'asset_modal_delay_seconds',
            'reply_booking_url',
            'reply_knowledge_snippet',
        ];
        foreach ($modalFields as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = $validated[$field];
            }
        }

        return $updates;
    }

    /**
     * @return array<string, mixed>
     */
    protected function hydrateBlueprintPayload(string $blueprintKey): array
    {
        $blueprint = OutreachAssetBlueprintRegistry::get($blueprintKey);
        if ($blueprint === null) {
            return [];
        }

        $modalDefaults = is_array($blueprint['modal_defaults'] ?? null) ? $blueprint['modal_defaults'] : [];

        return [
            'asset_blueprint_json' => array_merge($blueprint, [
                'blueprint_key' => $blueprint['key'],
            ]),
            'brand_kit_json' => [
                'preset' => $blueprint['recommended_preset'] ?? 'obsidian',
            ],
            'asset_modal_eyebrow' => $modalDefaults['eyebrow'] ?? null,
            'asset_modal_hook' => $modalDefaults['hook'] ?? null,
            'asset_modal_body' => $modalDefaults['body'] ?? null,
            'asset_modal_cta' => $modalDefaults['cta'] ?? null,
            'asset_modal_reassurance' => $modalDefaults['reassurance'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $updates
     * @return array<string, array{from: mixed, to: mixed}>
     */
    protected function computeCampaignDiff(LinkedinCampaign $model, array $updates): array
    {
        $changes = [];
        foreach ($updates as $key => $newValue) {
            $oldValue = $model->getAttribute($key);
            if ($oldValue !== $newValue) {
                $changes[$key] = [
                    'from' => $oldValue,
                    'to' => $newValue,
                ];
            }
        }

        return $changes;
    }

    protected function campaignAssetPreviewUrl(LinkedinCampaign $campaign): string
    {
        try {
            return route('laravel-crm.outreach.campaigns.asset-preview', $campaign);
        } catch (\Throwable) {
            $base = rtrim((string) config('app.url', ''), '/');
            $prefix = trim((string) config('laravel-crm.route_prefix', 'crm'), '/');

            return $base.($prefix !== '' ? '/'.$prefix : '').'/outreach/campaigns/'.$campaign->id.'/asset-preview';
        }
    }

    protected function formatCampaign(LinkedinCampaign $campaign): array
    {
        $blueprintJson = is_array($campaign->asset_blueprint_json) ? $campaign->asset_blueprint_json : null;
        $blueprintKey = is_array($blueprintJson)
            ? ($blueprintJson['blueprint_key'] ?? $blueprintJson['key'] ?? null)
            : null;

        return [
            'id' => $campaign->external_id,
            'name' => $campaign->name,
            'platform' => $campaign->effectivePlatform(),
            'account_key' => $campaign->effectiveAccountKey(),
            'brand_persona' => $campaign->brand_persona,
            'community_url' => $campaign->community_url,
            'reply_booking_url' => $campaign->reply_booking_url,
            'reply_knowledge_snippet' => $campaign->reply_knowledge_snippet,
            'asset_modal_eyebrow' => $campaign->asset_modal_eyebrow,
            'asset_modal_hook' => $campaign->asset_modal_hook,
            'asset_modal_body' => $campaign->asset_modal_body,
            'asset_modal_cta' => $campaign->asset_modal_cta,
            'asset_modal_reassurance' => $campaign->asset_modal_reassurance,
            'asset_modal_delay_seconds' => $campaign->asset_modal_delay_seconds !== null ? (int) $campaign->asset_modal_delay_seconds : null,
            'brand_kit_json' => is_array($campaign->brand_kit_json) ? $campaign->brand_kit_json : null,
            'asset_blueprint_json' => $blueprintJson,
            'blueprint_key' => $blueprintKey,
            'asset_preview_url' => $this->campaignAssetPreviewUrl($campaign),
            'status' => $campaign->status,
            'priority' => (int) ($campaign->priority ?? 0),
            'user_owner_id' => $campaign->user_owner_id,
            'active_start_hour' => (int) ($campaign->active_start_hour ?? 8),
            'active_end_hour' => (int) ($campaign->active_end_hour ?? 18),
            'active_days' => $campaign->active_days ?? [1, 2, 3, 4, 5],
            'timezone' => $campaign->timezone ?? 'Africa/Johannesburg',
            'warmup_enabled' => (bool) $campaign->warmup_enabled,
            'warmup_cap_percent' => (int) ($campaign->warmup_cap_percent ?? 40),
            'daily_connect_limit' => (int) ($campaign->daily_connect_limit ?? 15),
            'daily_dm_limit' => (int) ($campaign->daily_dm_limit ?? 30),
            'weekly_connect_limit' => (int) ($campaign->weekly_connect_limit ?? 80),
            'weekly_dm_limit' => $campaign->effectiveWeeklyDmLimit(),
            'min_delay_seconds' => (int) ($campaign->min_delay_seconds ?? 180),
            'max_delay_seconds' => (int) ($campaign->max_delay_seconds ?? 420),
            'sequence_steps' => is_array($campaign->sequence_steps) ? $campaign->sequence_steps : [],
            'total_recipients' => (int) $campaign->total_recipients,
            'connects_sent_count' => (int) $campaign->connects_sent_count,
            'accepted_count' => (int) $campaign->accepted_count,
            'dms_sent_count' => (int) $campaign->dms_sent_count,
            'replied_count' => (int) $campaign->replied_count,
            'failed_count' => (int) $campaign->failed_count,
        ];
    }

    protected function defaultSequenceStepsForPlatform(string $platform): array
    {
        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            return [
                [
                    'step' => 1,
                    'action' => 'connect',
                    'delay_hours' => 0,
                    'body' => 'Hi {{first_name}}, {{personalized_opener}} Would love to connect.',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 4,
                    'body' => 'Thanks for connecting, {{first_name}}! {{personalized_opener}} Happy to share the quick breakdown we put together for {{company}}.',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'body' => 'Floating this back up, {{first_name}} — happy to send over the 2-minute summary if useful.',
                ],
            ];
        }

        if ($platform === LinkedinCampaign::PLATFORM_SKOOL) {
            return [
                [
                    'step' => 1,
                    'action' => 'comment',
                    'delay_hours' => 0,
                    'wait_for_reply' => true,
                    'tone' => 'open_loop_hook',
                    'body' => '',
                ],
                [
                    'step' => 2,
                    'action' => 'comment',
                    'delay_hours' => 1,
                    'reply_to_comment' => true,
                    'tone' => 'dm_bridge',
                    'body' => '',
                ],
                [
                    'step' => 3,
                    'action' => 'dm',
                    'delay_hours' => 4,
                    'body' => 'Hey {{first_name}}, enjoyed our back-and-forth in the comments! {{personalized_opener}} Happy to drop the breakdown here if useful.',
                ],
                [
                    'step' => 4,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'body' => 'Just floating this back up, {{first_name}} — let me know if you want the quick summary.',
                ],
            ];
        }

        if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK) {
            return [
                [
                    'step' => 1,
                    'action' => 'comment',
                    'delay_hours' => 0,
                    'tone' => 'authority',
                    'body' => '',
                ],
                [
                    'step' => 2,
                    'action' => 'dm',
                    'delay_hours' => 24,
                    'body' => 'Hey {{first_name}}, just left a quick note on your recent post — {{personalized_opener}} Happy to share the short breakdown we put together for {{company}} if useful.',
                ],
                [
                    'step' => 3,
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'body' => 'Floating this back up, {{first_name}} — let me know if you want the 2-minute summary.',
                ],
            ];
        }

        return [
            [
                'step' => 1,
                'action' => 'dm',
                'delay_hours' => 0,
                'body' => 'Hey {{first_name}}, {{personalized_opener}} Happy to send over the quick breakdown we put together for {{company}}.',
            ],
            [
                'step' => 2,
                'action' => 'follow_up',
                'delay_hours' => 72,
                'body' => 'Just bumping this up, {{first_name}} — let me know if you want the quick summary.',
            ],
        ];
    }
}
