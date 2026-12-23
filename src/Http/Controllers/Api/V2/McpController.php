<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\DraftOutreachCommentRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\IngestOutreachLeadsRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\ResetOutreachCampaignRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\SetupOutreachCampaignRequest;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\UpdateOutreachCampaignRequest;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

class McpController extends ApiController
{
    public const PROTOCOL_VERSION = '2024-11-05';

    public function info(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'server' => 'alchemy-crm',
            'version' => '1.3.0',
            'protocolVersion' => self::PROTOCOL_VERSION,
            'transport' => 'streamable-http-jsonrpc',
            'endpoint' => $request->url(),
            'granted_scopes' => ApiKeyScopes::grantedScopesForUser($user),
            'tools' => array_map(
                static fn (array $t): string => $t['name'],
                $this->visibleToolsFor($user)
            ),
        ]);
    }

    public function handle(Request $request): JsonResponse
    {
        $id = $request->input('id');
        $method = (string) $request->input('method', '');
        $params = is_array($request->input('params')) ? $request->input('params') : [];

        if ($method === 'initialize') {
            return $this->jsonRpcResult($id, [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => [
                    'tools' => (object) [],
                ],
                'serverInfo' => [
                    'name' => 'alchemy-crm',
                    'version' => '1.3.0',
                ],
            ]);
        }

        if ($method === 'notifications/initialized' || $method === 'ping') {
            return $this->jsonRpcResult($id, (object) []);
        }

        if ($method === 'tools/list') {
            return $this->jsonRpcResult($id, [
                'tools' => $this->visibleToolsFor($request->user()),
            ]);
        }

        if ($method === 'tools/call') {
            $toolName = (string) ($params['name'] ?? '');
            $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

            return $this->dispatchTool($request, $id, $toolName, $arguments);
        }

        return $this->jsonRpcError($id, -32601, "Unsupported MCP method: {$method}");
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function visibleToolsFor($user): array
    {
        $catalog = [
            [
                'scope' => null,
                'name' => 'alchemy_whoami',
                'description' => 'Return the authenticated user, pinned workspace/team, and granted API scopes.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'scope' => ApiKeyScopes::CRM_READ,
                'name' => 'alchemy_list_leads',
                'description' => 'List CRM leads in the active workspace with optional pagination.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'per_page' => ['type' => 'integer'],
                        'page' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::CRM_READ,
                'name' => 'alchemy_list_deals',
                'description' => 'List CRM deals in the active workspace with optional pagination.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'per_page' => ['type' => 'integer'],
                        'page' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::CRM_READ,
                'name' => 'alchemy_list_tasks',
                'description' => 'List CRM tasks in the active workspace with optional pagination.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'per_page' => ['type' => 'integer'],
                        'page' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::OUTREACH_READ,
                'name' => 'alchemy_list_campaigns',
                'description' => 'List multichannel outreach campaigns (LinkedIn, Email, Instagram, Facebook, X, Skool), including schedule hours and limits.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'platform' => ['type' => 'string'],
                        'status' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::CRM_WRITE,
                'name' => 'alchemy_update_campaign',
                'description' => 'Update an existing outreach campaign (schedule window, limits, priority, status, reply grounding, asset modal copy, brand_kit_json, asset_blueprint_json, blueprint_key, or sequence_steps).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['campaign_id'],
                    'properties' => [
                        'campaign_id' => ['type' => 'string', 'description' => 'Campaign external_id UUID (from alchemy_list_campaigns).'],
                        'name' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'paused']],
                        'priority' => ['type' => 'integer'],
                        'blueprint_key' => ['type' => 'string', 'enum' => ['skool_community_owner', 'b2b_diagnostic', 'saas_growth_audit', 'custom']],
                        'brand_kit_json' => ['type' => 'object'],
                        'asset_blueprint_json' => ['type' => 'object'],
                        'reply_booking_url' => ['type' => 'string'],
                        'reply_knowledge_snippet' => ['type' => 'string'],
                        'asset_modal_eyebrow' => ['type' => 'string'],
                        'asset_modal_hook' => ['type' => 'string'],
                        'asset_modal_body' => ['type' => 'string'],
                        'asset_modal_cta' => ['type' => 'string'],
                        'asset_modal_reassurance' => ['type' => 'string'],
                        'asset_modal_delay_seconds' => ['type' => 'integer'],
                        'active_start_hour' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 23],
                        'active_end_hour' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 24],
                        'active_days' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'timezone' => ['type' => 'string'],
                        'daily_connect_limit' => ['type' => 'integer'],
                        'daily_dm_limit' => ['type' => 'integer'],
                        'weekly_connect_limit' => ['type' => 'integer'],
                        'weekly_dm_limit' => ['type' => 'integer'],
                        'warmup_enabled' => ['type' => 'boolean'],
                        'warmup_cap_percent' => ['type' => 'integer'],
                        'min_delay_seconds' => ['type' => 'integer'],
                        'max_delay_seconds' => ['type' => 'integer'],
                        'sequence_steps' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::CRM_WRITE,
                'name' => 'alchemy_setup_campaign',
                'description' => 'Declaratively configure campaign specifics (hydrate from a blueprint_key like skool_community_owner/b2b_diagnostic/saas_growth_audit/custom, set brand_kit_json, asset_blueprint_json, reply grounding, asset modal, sequence_steps, schedule, and priority). Supports dry_run=true.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['campaign_id'],
                    'properties' => [
                        'campaign_id' => ['type' => 'string', 'description' => 'Campaign external_id UUID (from alchemy_list_campaigns).'],
                        'blueprint_key' => ['type' => 'string', 'enum' => ['skool_community_owner', 'b2b_diagnostic', 'saas_growth_audit', 'custom']],
                        'brand_kit_json' => ['type' => 'object'],
                        'brand_kit' => ['type' => 'object'],
                        'asset_blueprint_json' => ['type' => 'object'],
                        'asset_blueprint' => ['type' => 'object'],
                        'reply_booking_url' => ['type' => 'string'],
                        'reply_knowledge_snippet' => ['type' => 'string'],
                        'asset_modal_eyebrow' => ['type' => 'string'],
                        'asset_modal_hook' => ['type' => 'string'],
                        'asset_modal_body' => ['type' => 'string'],
                        'asset_modal_cta' => ['type' => 'string'],
                        'asset_modal_reassurance' => ['type' => 'string'],
                        'asset_modal_delay_seconds' => ['type' => 'integer'],
                        'priority' => ['type' => 'integer'],
                        'sequence_steps' => ['type' => 'array', 'items' => ['type' => 'object']],
                        'include_sequence' => ['type' => 'boolean', 'description' => 'When true with blueprint_key (and sequence_steps omitted), populates a blueprint-matched starter sequence referencing {{asset_url}}. Defaults to false.'],
                        'dry_run' => ['type' => 'boolean'],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::CRM_WRITE,
                'name' => 'alchemy_reset_campaign',
                'description' => 'Safely reset campaign specifics (config), mark assets for regeneration (assets), or requeue failed/stalled recipients while preserving sent history (recipients/all requires outreach:enroll or ops:admin and confirm=true when dry_run is false).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['campaign_id', 'scope'],
                    'properties' => [
                        'campaign_id' => ['type' => 'string', 'description' => 'Campaign external_id UUID (from alchemy_list_campaigns).'],
                        'scope' => ['type' => 'string', 'enum' => ['config', 'assets', 'recipients', 'all']],
                        'blueprint_key' => ['type' => 'string', 'enum' => ['skool_community_owner', 'b2b_diagnostic', 'saas_growth_audit', 'custom']],
                        'dry_run' => ['type' => 'boolean'],
                        'confirm' => ['type' => 'boolean'],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::OUTREACH_READ,
                'name' => 'alchemy_outreach_analytics',
                'description' => 'Fetch multichannel outreach performance analytics for the workspace.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'scope' => ApiKeyScopes::OUTREACH_READ,
                'name' => 'alchemy_outreach_status',
                'description' => 'Check outreach worker status, queue health, and safety governor limits.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'platform' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::OUTREACH_READ,
                'name' => 'alchemy_list_reply_drafts',
                'description' => 'List pending AI-generated inbound reply drafts awaiting review.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'scope' => ApiKeyScopes::OUTREACH_INGEST,
                'name' => 'alchemy_push_leads',
                'description' => 'Idempotently upsert one or more leads into Alchemy CRM (campaign enrollment requires outreach:enroll).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['leads'],
                    'properties' => [
                        'leads' => ['type' => 'array', 'items' => ['type' => 'object']],
                    ],
                ],
            ],
            [
                'scope' => ApiKeyScopes::OUTREACH_DRAFT,
                'name' => 'alchemy_draft_comment',
                'description' => 'Draft a social comment using Alchemy outreach playbooks for a given post.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['platform', 'post_text'],
                    'properties' => [
                        'platform' => ['type' => 'string'],
                        'post_text' => ['type' => 'string'],
                        'author_name' => ['type' => 'string'],
                        'mode' => ['type' => 'string'],
                    ],
                ],
            ],
        ];

        $visible = [];
        foreach ($catalog as $tool) {
            if ($tool['scope'] === null || ApiKeyScopes::tokenAllows($user, $tool['scope'])) {
                $visible[] = [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'inputSchema' => $tool['inputSchema'],
                ];
            }
        }

        return $visible;
    }

    protected function dispatchTool(Request $request, mixed $id, string $toolName, array $arguments): JsonResponse
    {
        $user = $request->user();

        $scopeMap = [
            'alchemy_whoami' => null,
            'alchemy_list_leads' => ApiKeyScopes::CRM_READ,
            'alchemy_list_deals' => ApiKeyScopes::CRM_READ,
            'alchemy_list_tasks' => ApiKeyScopes::CRM_READ,
            'alchemy_list_campaigns' => ApiKeyScopes::OUTREACH_READ,
            'alchemy_update_campaign' => ApiKeyScopes::CRM_WRITE,
            'alchemy_setup_campaign' => ApiKeyScopes::CRM_WRITE,
            'alchemy_reset_campaign' => ApiKeyScopes::CRM_WRITE,
            'alchemy_outreach_analytics' => ApiKeyScopes::OUTREACH_READ,
            'alchemy_outreach_status' => ApiKeyScopes::OUTREACH_READ,
            'alchemy_list_reply_drafts' => ApiKeyScopes::OUTREACH_READ,
            'alchemy_push_leads' => ApiKeyScopes::OUTREACH_INGEST,
            'alchemy_draft_comment' => ApiKeyScopes::OUTREACH_DRAFT,
        ];

        if (! array_key_exists($toolName, $scopeMap)) {
            return $this->jsonRpcError($id, -32602, "Unknown tool: {$toolName}");
        }

        $requiredScope = $scopeMap[$toolName];
        if ($requiredScope !== null && ! ApiKeyScopes::tokenAllows($user, $requiredScope)) {
            return $this->jsonRpcError($id, -32003, "Missing required API scope: {$requiredScope}.", [
                'required_scope' => $requiredScope,
                'granted_scopes' => ApiKeyScopes::grantedScopesForUser($user),
            ]);
        }

        $response = match ($toolName) {
            'alchemy_whoami' => app(AuthController::class)->me($request),
            'alchemy_list_leads' => app(LeadController::class)->index($this->subRequest($request, 'GET', $arguments)),
            'alchemy_list_deals' => app(DealController::class)->index($this->subRequest($request, 'GET', $arguments)),
            'alchemy_list_tasks' => app(TaskController::class)->index($this->subRequest($request, 'GET', $arguments)),
            'alchemy_list_campaigns' => app(OutreachIngestController::class)->listCampaigns($this->subRequest($request, 'GET', $arguments)),
            'alchemy_update_campaign' => $this->callUpdateCampaign($request, $arguments),
            'alchemy_setup_campaign' => $this->callSetupCampaign($request, $arguments),
            'alchemy_reset_campaign' => $this->callResetCampaign($request, $arguments),
            'alchemy_outreach_analytics' => app(OutreachAnalyticsController::class)->index($this->subRequest($request, 'GET', $arguments)),
            'alchemy_outreach_status' => app(LinkedinOutreachController::class)->status($this->subRequest($request, 'GET', $arguments)),
            'alchemy_list_reply_drafts' => app(OutreachReplyDraftController::class)->index($this->subRequest($request, 'GET', $arguments)),
            'alchemy_push_leads' => $this->callIngest($request, $arguments),
            'alchemy_draft_comment' => $this->callDraftComment($request, $arguments),
        };

        $payload = json_decode((string) $response->getContent(), true);
        if ($response->getStatusCode() >= 400) {
            return $this->jsonRpcError(
                $id,
                -32003,
                (string) ($payload['message'] ?? 'Tool call failed.'),
                is_array($payload) ? $payload : []
            );
        }

        return $this->jsonRpcResult($id, [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                ],
            ],
            'structuredContent' => $payload,
        ]);
    }

    protected function callIngest(Request $request, array $arguments): JsonResponse
    {
        $sub = IngestOutreachLeadsRequest::createFrom(
            $this->subRequest($request, 'POST', $arguments)
        );
        $sub->setContainer(app())->setRedirector(app('redirect'));
        $sub->validateResolved();

        return app(OutreachIngestController::class)->ingest($sub);
    }

    protected function callDraftComment(Request $request, array $arguments): JsonResponse
    {
        $sub = DraftOutreachCommentRequest::createFrom(
            $this->subRequest($request, 'POST', $arguments)
        );
        $sub->setContainer(app())->setRedirector(app('redirect'));
        $sub->validateResolved();

        return app(LinkedinOutreachController::class)->draftComment($sub);
    }

    protected function callUpdateCampaign(Request $request, array $arguments): JsonResponse
    {
        $campaignId = trim((string) ($arguments['campaign_id'] ?? $arguments['id'] ?? ''));
        if ($campaignId === '') {
            return response()->json(['message' => 'campaign_id is required.'], 422);
        }

        unset($arguments['campaign_id'], $arguments['id']);

        $sub = UpdateOutreachCampaignRequest::createFrom(
            $this->subRequest($request, 'PATCH', $arguments)
        );
        $sub->setContainer(app())->setRedirector(app('redirect'));
        $sub->validateResolved();

        return app(OutreachIngestController::class)->updateCampaign($sub, $campaignId);
    }

    protected function callSetupCampaign(Request $request, array $arguments): JsonResponse
    {
        $campaignId = trim((string) ($arguments['campaign_id'] ?? $arguments['id'] ?? ''));
        if ($campaignId === '') {
            return response()->json(['message' => 'campaign_id is required.'], 422);
        }

        unset($arguments['campaign_id'], $arguments['id']);

        try {
            $sub = SetupOutreachCampaignRequest::createFrom(
                $this->subRequest($request, 'POST', $arguments)
            );
            $sub->setContainer(app())->setRedirector(app('redirect'));
            $sub->validateResolved();
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return app(OutreachIngestController::class)->setupCampaign($sub, $campaignId);
    }

    protected function callResetCampaign(Request $request, array $arguments): JsonResponse
    {
        $campaignId = trim((string) ($arguments['campaign_id'] ?? $arguments['id'] ?? ''));
        if ($campaignId === '') {
            return response()->json(['message' => 'campaign_id is required.'], 422);
        }

        unset($arguments['campaign_id'], $arguments['id']);

        try {
            $sub = ResetOutreachCampaignRequest::createFrom(
                $this->subRequest($request, 'POST', $arguments)
            );
            $sub->setContainer(app())->setRedirector(app('redirect'));
            $sub->validateResolved();
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return app(OutreachIngestController::class)->resetCampaign($sub, $campaignId);
    }

    protected function subRequest(Request $original, string $method, array $params): Request
    {
        $sub = Request::create('/crm/api/v2/mcp', $method, $params);
        $sub->setUserResolver($original->getUserResolver());
        $sub->headers->set('Accept', 'application/json');

        return $sub;
    }

    protected function jsonRpcResult(mixed $id, mixed $result): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    protected function jsonRpcError(mixed $id, int $code, string $message, array $data = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== []) {
            $error['data'] = $data;
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => $error,
        ]);
    }
}
