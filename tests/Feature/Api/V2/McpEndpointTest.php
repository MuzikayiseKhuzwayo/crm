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
        ->not->toContain('alchemy_push_leads', 'alchemy_list_campaigns', 'alchemy_update_campaign', 'alchemy_draft_comment');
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
