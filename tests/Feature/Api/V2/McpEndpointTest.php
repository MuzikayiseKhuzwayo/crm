<?php

use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'MCP Test User',
        'email' => 'mcp-test-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);
});

it('handles MCP initialize and filters tools/list by API key scopes', function () {
    $readOnlyToken = $this->user->createToken(
        'mcp-read-only',
        ApiKeyScopes::buildAbilities([ApiKeyScopes::CRM_READ])
    );

    $this->withToken($readOnlyToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ])
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'alchemy-crm');

    $listRes = $this->withToken($readOnlyToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
        ])
        ->assertOk();

    $toolNames = collect($listRes->json('result.tools'))->pluck('name')->all();
    expect($toolNames)->toContain('alchemy_whoami', 'alchemy_list_leads', 'alchemy_list_deals', 'alchemy_list_tasks')
        ->not->toContain(
            'alchemy_push_leads',
            'alchemy_list_campaigns',
            'alchemy_update_campaign',
            'alchemy_draft_comment',
            'alchemy_list_meeting_outcomes',
            'alchemy_meeting_report',
            'alchemy_meeting_prep',
            'alchemy_ingest_meeting_artifact',
            'alchemy_close_meeting_outcome'
        );
});

it('serves MCP server metadata on GET and responds to ping', function () {
    $token = $this->user->createToken(
        'mcp-default',
        ApiKeyScopes::buildAbilities(ApiKeyScopes::defaultScopes())
    );

    $this->withToken($token->plainTextToken)
        ->getJson('/crm/api/v2/mcp')
        ->assertOk()
        ->assertJsonPath('server', 'alchemy-crm')
        ->assertJsonPath('transport', 'streamable-http-jsonrpc');

    $this->withToken($token->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 99,
            'method' => 'ping',
        ])
        ->assertOk()
        ->assertJsonPath('id', 99);
});

it('executes allowed MCP tools and denies out-of-scope calls with -32003', function () {
    $readOnlyToken = $this->user->createToken(
        'mcp-read-only',
        ApiKeyScopes::buildAbilities([ApiKeyScopes::CRM_READ])
    );

    // Allowed: alchemy_whoami
    $this->withToken($readOnlyToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'alchemy_whoami', 'arguments' => []],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.user.email', $this->user->email);

    // Denied: alchemy_push_leads without outreach:ingest
    $this->withToken($readOnlyToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_push_leads',
                'arguments' => ['leads' => [['full_name' => 'Blocked Lead']]],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', -32003)
        ->assertJsonPath('error.data.required_scope', ApiKeyScopes::OUTREACH_INGEST);
});

it('updates campaign schedule via alchemy_update_campaign MCP tool when crm:write is granted', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'MCP Schedule Campaign',
        'platform' => 'linkedin',
        'status' => 'active',
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    $defaultToken = $this->user->createToken(
        'mcp-default',
        ApiKeyScopes::buildAbilities(ApiKeyScopes::defaultScopes())
    );

    $this->withToken($defaultToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 10,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_update_campaign',
                'arguments' => [
                    'campaign_id' => $campaign->external_id,
                    'active_start_hour' => 6,
                    'active_end_hour' => 21,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.data.active_start_hour', 6)
        ->assertJsonPath('result.structuredContent.data.active_end_hour', 21);

    expect($campaign->fresh()->active_start_hour)->toBe(6)
        ->and($campaign->fresh()->active_end_hour)->toBe(21);
});

it('filters meeting lifecycle MCP tools by outreach:read vs outreach:draft scopes', function () {
    $readOnlyOutreachToken = $this->user->createToken(
        'mcp-outreach-read',
        ApiKeyScopes::buildAbilities([ApiKeyScopes::OUTREACH_READ])
    );

    $readList = $this->withToken($readOnlyOutreachToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 20,
            'method' => 'tools/list',
        ])
        ->assertOk();

    $readToolNames = collect($readList->json('result.tools'))->pluck('name')->all();
    expect($readToolNames)
        ->toContain('alchemy_list_meeting_outcomes', 'alchemy_meeting_report')
        ->not->toContain('alchemy_meeting_prep', 'alchemy_ingest_meeting_artifact', 'alchemy_close_meeting_outcome');

    // Denied: alchemy_meeting_prep without outreach:draft
    $this->withToken($readOnlyOutreachToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 21,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_meeting_prep',
                'arguments' => ['success_criterion' => 'Blocked without draft scope'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', -32003)
        ->assertJsonPath('error.data.required_scope', ApiKeyScopes::OUTREACH_DRAFT);
});

it('executes all 5 meeting lifecycle MCP tools end-to-end with default agent scopes', function () {
    $defaultToken = $this->user->createToken(
        'mcp-default-meetings',
        ApiKeyScopes::buildAbilities(ApiKeyScopes::defaultScopes())
    );

    $fullList = $this->withToken($defaultToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 22,
            'method' => 'tools/list',
        ])
        ->assertOk();

    $fullToolNames = collect($fullList->json('result.tools'))->pluck('name')->all();
    expect($fullToolNames)->toContain(
        'alchemy_list_meeting_outcomes',
        'alchemy_meeting_report',
        'alchemy_meeting_prep',
        'alchemy_ingest_meeting_artifact',
        'alchemy_close_meeting_outcome'
    );

    // 1. alchemy_meeting_prep
    $prepRes = $this->withToken($defaultToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 23,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_meeting_prep',
                'arguments' => [
                    'mode' => 'external_revenue',
                    'series_key' => 'mcp-acme-pilot',
                    'title' => 'Acme Discovery',
                    'success_criterion' => 'Lock 30-day pilot scope and book kickoff',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.data.series_key', 'mcp-acme-pilot')
        ->assertJsonPath('result.structuredContent.data.success_criterion', 'Lock 30-day pilot scope and book kickoff');

    $outcomeId = $prepRes->json('result.structuredContent.data.id');
    expect($outcomeId)->toBeInt();

    // 2. alchemy_ingest_meeting_artifact
    $this->withToken($defaultToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 24,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_ingest_meeting_artifact',
                'arguments' => [
                    'provider' => 'manual',
                    'meeting_outcome_id' => $outcomeId,
                    'host_name' => 'MCP Test User',
                    'raw_transcript' => "MCP Test User: Welcome to the call.\nProspect Alex: We want to run the 30-day pilot and start Monday.\n",
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.data.id', $outcomeId)
        ->assertJsonPath('result.structuredContent.data.source_provider', 'manual');

    // 3. alchemy_close_meeting_outcome
    $this->withToken($defaultToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 25,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_close_meeting_outcome',
                'arguments' => [
                    'outcome_id' => (string) $outcomeId,
                    'outcome_status' => 'hit',
                    'artifact_type' => 'next_meeting',
                    'artifact_summary' => 'Kickoff call booked for Monday 10:00 UTC',
                    'closer_score' => 6,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.data.outcome_status', 'hit')
        ->assertJsonPath('result.structuredContent.data.lag_status', 'pending_7d')
        ->assertJsonPath('result.structuredContent.data.closer_score', 6);

    // 4. alchemy_list_meeting_outcomes
    $this->withToken($defaultToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 26,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_list_meeting_outcomes',
                'arguments' => ['series_key' => 'mcp-acme-pilot'],
            ],
        ])
        ->assertOk()
        ->assertJsonCount(1, 'result.structuredContent.data')
        ->assertJsonPath('result.structuredContent.data.0.id', $outcomeId);

    // 5. alchemy_meeting_report
    $this->withToken($defaultToken->plainTextToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 27,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_meeting_report',
                'arguments' => ['days' => 30],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.data.window_days', 30);
});
