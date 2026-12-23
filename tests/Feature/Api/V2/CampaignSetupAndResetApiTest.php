<?php

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\OutreachAssetEvent;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Campaign Setup Test User',
        'email' => 'campaign-setup-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);

    $this->defaultToken = $this->user->createToken(
        'agent-default',
        ApiKeyScopes::buildAbilities(ApiKeyScopes::defaultScopes())
    )->plainTextToken;

    $this->enrollToken = $this->user->createToken(
        'agent-enroll',
        ApiKeyScopes::buildAbilities(array_merge(ApiKeyScopes::defaultScopes(), [ApiKeyScopes::OUTREACH_ENROLL]))
    )->plainTextToken;
});

it('supports full campaign specifics on create, update, and show including asset_preview_url', function () {
    $createRes = $this->withToken($this->enrollToken)
        ->postJson('/crm/api/v2/outreach/campaigns', [
            'name' => 'Skool Owners Q4',
            'platform' => LinkedinCampaign::PLATFORM_SKOOL,
            'priority' => 25,
            'reply_booking_url' => 'https://cal.com/alchemy/15min',
            'reply_knowledge_snippet' => 'We help Skool owners lift paid retention without founder moderation hours.',
            'asset_modal_eyebrow' => 'Before you film more reels',
            'asset_modal_hook' => 'Plug your Skool activation leaks first.',
            'asset_modal_body' => '15-minute live walkthrough, zero pitch deck.',
            'asset_modal_cta' => 'Book 15-Min Audit',
            'asset_modal_reassurance' => 'Keep the checklist either way.',
            'asset_modal_delay_seconds' => 12,
            'brand_kit_json' => ['preset' => 'paper', 'accent' => '#b45309'],
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
        ]);

    $createRes->assertStatus(201)
        ->assertJsonPath('data.priority', 25)
        ->assertJsonPath('data.reply_booking_url', 'https://cal.com/alchemy/15min')
        ->assertJsonPath('data.reply_knowledge_snippet', 'We help Skool owners lift paid retention without founder moderation hours.')
        ->assertJsonPath('data.asset_modal_eyebrow', 'Before you film more reels')
        ->assertJsonPath('data.asset_modal_delay_seconds', 12)
        ->assertJsonPath('data.brand_kit_json.preset', 'paper')
        ->assertJsonPath('data.blueprint_key', 'skool_community_owner');

    expect($createRes->json('data.asset_preview_url'))->toContain('/asset-preview');

    $campaignId = $createRes->json('data.id');

    $updateRes = $this->withToken($this->defaultToken)
        ->patchJson("/crm/api/v2/outreach/campaigns/{$campaignId}", [
            'priority' => 40,
            'reply_booking_url' => 'https://cal.com/alchemy/skool-audit',
            'asset_modal_cta' => 'Claim Community Audit',
            'brand_kit' => ['preset' => 'clean-saas', 'brand_name' => 'Techfusion'],
        ]);

    $updateRes->assertOk()
        ->assertJsonPath('data.priority', 40)
        ->assertJsonPath('data.reply_booking_url', 'https://cal.com/alchemy/skool-audit')
        ->assertJsonPath('data.asset_modal_cta', 'Claim Community Audit')
        ->assertJsonPath('data.brand_kit_json.preset', 'clean-saas')
        ->assertJsonPath('data.brand_kit_json.brand_name', 'Techfusion');

    $showRes = $this->withToken($this->defaultToken)
        ->getJson("/crm/api/v2/outreach/campaigns/{$campaignId}");

    $showRes->assertOk()
        ->assertJsonPath('data.priority', 40)
        ->assertJsonPath('data.blueprint_key', 'skool_community_owner');
    expect($showRes->json('data.asset_preview_url'))->toContain('/asset-preview');
});

it('configures campaign declaratively via setup endpoint with dry_run and live blueprint hydration', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Setup Target Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'status' => LinkedinCampaign::STATUS_DRAFT,
        'priority' => 0,
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    $dryRes = $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/setup", [
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
            'brand_kit' => ['brand_name' => 'Alchemy Skool Lab'],
            'reply_booking_url' => 'https://cal.com/alchemy/skool',
            'priority' => 15,
            'dry_run' => true,
        ]);

    $dryRes->assertOk()
        ->assertJsonPath('dry_run', true)
        ->assertJsonPath('blueprint_applied', 'skool_community_owner')
        ->assertJsonPath('preview_campaign.priority', 15)
        ->assertJsonPath('preview_campaign.brand_kit_json.preset', 'paper')
        ->assertJsonPath('preview_campaign.brand_kit_json.brand_name', 'Alchemy Skool Lab')
        ->assertJsonPath('preview_campaign.reply_booking_url', 'https://cal.com/alchemy/skool');

    expect($dryRes->json('changes'))->toHaveKeys(['asset_blueprint_json', 'brand_kit_json', 'reply_booking_url', 'priority']);
    expect($dryRes->json('asset_preview_url'))->toContain('/asset-preview');

    // Verify DB was NOT mutated on dry_run
    $campaign->refresh();
    expect($campaign->priority)->toBe(0)
        ->and($campaign->asset_blueprint_json)->toBeNull()
        ->and($campaign->reply_booking_url)->toBeNull();

    // Live apply
    $liveRes = $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/setup", [
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
            'brand_kit' => ['brand_name' => 'Alchemy Skool Lab'],
            'asset_modal_cta' => 'Book Custom Skool Audit',
            'reply_booking_url' => 'https://cal.com/alchemy/skool',
            'priority' => 15,
        ]);

    $liveRes->assertOk()
        ->assertJsonPath('blueprint_applied', 'skool_community_owner')
        ->assertJsonPath('data.priority', 15)
        ->assertJsonPath('data.brand_kit_json.preset', 'paper')
        ->assertJsonPath('data.brand_kit_json.brand_name', 'Alchemy Skool Lab')
        ->assertJsonPath('data.asset_modal_cta', 'Book Custom Skool Audit')
        ->assertJsonPath('data.asset_modal_eyebrow', 'Wait — before you film another batch of traffic content');

    expect($liveRes->json('asset_preview_url'))->toContain('/asset-preview');

    $campaign->refresh();
    expect($campaign->priority)->toBe(15)
        ->and($campaign->asset_blueprint_json['blueprint_key'] ?? null)->toBe('skool_community_owner')
        ->and($campaign->asset_modal_cta)->toBe('Book Custom Skool Audit');
});

it('resets campaign config and marks assets for regeneration while preserving asset event analytics', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Preserve Me Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'reply_booking_url' => 'https://cal.com/old',
        'reply_knowledge_snippet' => 'Old snippet',
        'asset_modal_cta' => 'Old CTA',
        'brand_kit_json' => ['preset' => 'midnight'],
        'asset_blueprint_json' => ['blueprint_key' => 'b2b_diagnostic'],
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    $asset = OutreachAsset::create([
        'linkedin_campaign_id' => $campaign->id,
        'phase_key' => 'phase_0_assessment',
        'phase_number' => 0,
        'title' => 'Diagnostic Brief',
        'status' => OutreachAsset::STATUS_READY,
        'rendered_html' => '<html><body>Rendered</body></html>',
        'view_count' => 7,
        'generated_at' => now(),
    ]);

    OutreachAssetEvent::create([
        'outreach_asset_id' => $asset->id,
        'event_type' => 'view',
        'occurred_at' => now(),
    ]);

    // 1. Reset config to clean defaults
    $configRes = $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/reset", [
            'scope' => 'config',
        ]);

    $configRes->assertOk()
        ->assertJsonPath('scope', 'config')
        ->assertJsonPath('data.name', 'Preserve Me Campaign')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.reply_booking_url', null)
        ->assertJsonPath('data.brand_kit_json', null)
        ->assertJsonPath('data.asset_blueprint_json', null);

    // 2. Reset config to a specific blueprint
    $blueprintRes = $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/reset", [
            'scope' => 'config',
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SAAS_GROWTH_AUDIT,
        ]);

    $blueprintRes->assertOk()
        ->assertJsonPath('blueprint_applied', 'saas_growth_audit')
        ->assertJsonPath('data.brand_kit_json.preset', 'clean-saas')
        ->assertJsonPath('data.blueprint_key', 'saas_growth_audit');

    // 3. Reset assets
    $assetsRes = $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/reset", [
            'scope' => 'assets',
        ]);

    $assetsRes->assertOk()
        ->assertJsonPath('scope', 'assets')
        ->assertJsonPath('assets_marked_for_regeneration', 1);

    $asset->refresh();
    expect($asset->status)->toBe(OutreachAsset::STATUS_PENDING)
        ->and($asset->rendered_html)->toBeNull()
        ->and($asset->view_count)->toBe(7)
        ->and(OutreachAssetEvent::where('outreach_asset_id', $asset->id)->count())->toBe(1);
});

it('enforces fail-closed scope and confirm guards when resetting recipients and preserves sent history', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Recipient Safety Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'failed_count' => 1,
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    $failedRecipient = LinkedinCampaignRecipient::create([
        'external_id' => Uuid::uuid4()->toString(),
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/failed-prospect/',
        'status' => LinkedinCampaignRecipient::STATUS_FAILED,
        'attempt_count' => 3,
        'last_error_code' => 'timeout',
        'last_error_message' => 'Timed out waiting for selector',
    ]);

    $stalledRecipient = LinkedinCampaignRecipient::create([
        'external_id' => Uuid::uuid4()->toString(),
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/stalled-prospect/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'attempt_count' => 1,
        'worker_id' => 'worker-old',
        'leased_at' => now()->subHours(2),
    ]);

    $sentRecipient = LinkedinCampaignRecipient::create([
        'external_id' => Uuid::uuid4()->toString(),
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/replied-prospect/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subDays(3),
        'replied_at' => now()->subDay(),
    ]);

    // 1. Default key (lacks outreach:enroll) -> 403 with required_scope
    $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/reset", [
            'scope' => 'recipients',
            'confirm' => true,
        ])
        ->assertStatus(403)
        ->assertJsonPath('required_scope', ApiKeyScopes::OUTREACH_ENROLL);

    app('auth')->forgetGuards();

    // 2. Enroll key without confirm=true -> 422
    $this->withToken($this->enrollToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/reset", [
            'scope' => 'recipients',
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Pass confirm=true to reset campaign recipients');

    // 3. Dry-run without confirm succeeds and does not mutate DB
    $this->withToken($this->enrollToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/reset", [
            'scope' => 'recipients',
            'dry_run' => true,
        ])
        ->assertOk()
        ->assertJsonPath('dry_run', true)
        ->assertJsonPath('recipients_reset', 2)
        ->assertJsonPath('recipients_preserved_sent', 1);

    expect($failedRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_FAILED);

    // 4. Live reset with confirm=true requeues failed/stalled and preserves sent/replied
    $this->withToken($this->enrollToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/reset", [
            'scope' => 'recipients',
            'confirm' => true,
        ])
        ->assertOk()
        ->assertJsonPath('recipients_reset', 2)
        ->assertJsonPath('recipients_preserved_sent', 1);

    expect(LinkedinCampaignRecipient::where('linkedin_campaign_id', $campaign->id)->count())->toBe(3);

    $failedRecipient->refresh();
    expect($failedRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($failedRecipient->attempt_count)->toBe(0)
        ->and($failedRecipient->last_error_code)->toBeNull()
        ->and($failedRecipient->last_error_message)->toBeNull();

    $stalledRecipient->refresh();
    expect($stalledRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($stalledRecipient->worker_id)->toBeNull();

    $sentRecipient->refresh();
    expect($sentRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
        ->and($sentRecipient->replied_at)->not->toBeNull();
});

it('exposes and executes alchemy_setup_campaign and alchemy_reset_campaign via Hosted MCP', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'MCP Setup Reset Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'status' => LinkedinCampaign::STATUS_DRAFT,
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    $listRes = $this->withToken($this->defaultToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ])
        ->assertOk();

    $toolNames = collect($listRes->json('result.tools'))->pluck('name')->all();
    expect($toolNames)->toContain('alchemy_setup_campaign', 'alchemy_reset_campaign');

    // Setup via MCP
    $this->withToken($this->defaultToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_setup_campaign',
                'arguments' => [
                    'campaign_id' => $campaign->external_id,
                    'blueprint_key' => 'b2b_diagnostic',
                    'reply_booking_url' => 'https://cal.com/mcp-test',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.blueprint_applied', 'b2b_diagnostic')
        ->assertJsonPath('result.structuredContent.data.reply_booking_url', 'https://cal.com/mcp-test');

    // Reset recipients via MCP with default key -> JSON-RPC -32003 with required_scope
    $this->withToken($this->defaultToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_reset_campaign',
                'arguments' => [
                    'campaign_id' => $campaign->external_id,
                    'scope' => 'recipients',
                    'confirm' => true,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('error.code', -32003)
        ->assertJsonPath('error.data.required_scope', ApiKeyScopes::OUTREACH_ENROLL);

    // Reset config via MCP with default key -> succeeds
    $this->withToken($this->defaultToken)
        ->postJson('/crm/api/v2/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'alchemy_reset_campaign',
                'arguments' => [
                    'campaign_id' => $campaign->external_id,
                    'scope' => 'config',
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.scope', 'config')
        ->assertJsonPath('result.structuredContent.data.reply_booking_url', null);
});

it('populates blueprint-matched starter sequence on setup only when include_sequence is true', function () {
    $existingSteps = [
        [
            'step' => 1,
            'action' => 'dm',
            'delay_hours' => 0,
            'template_id' => null,
            'body' => 'Custom existing step that must not be overwritten by default.',
        ],
    ];

    $campaign = LinkedinCampaign::create([
        'name' => 'Skool Owners Sequence Test',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'status' => LinkedinCampaign::STATUS_DRAFT,
        'sequence_steps' => $existingSteps,
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    // 1. Default (include_sequence: false) leaves existing sequence_steps untouched
    $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/setup", [
            'blueprint_key' => 'skool_community_owner',
            'include_sequence' => false,
        ])
        ->assertOk();

    expect($campaign->fresh()->sequence_steps)->toBe($existingSteps);

    // 2. dry_run: true + include_sequence: true previews sequence_steps in changes diff without persisting
    $dryRes = $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/setup", [
            'blueprint_key' => 'skool_community_owner',
            'include_sequence' => true,
            'dry_run' => true,
        ])
        ->assertOk()
        ->assertJsonPath('dry_run', true);

    expect($dryRes->json('changes'))->toHaveKey('sequence_steps');
    $previewSteps = $dryRes->json('preview_campaign.sequence_steps');
    expect($previewSteps)->toBeArray()->not->toBeEmpty()
        ->and(json_encode($previewSteps))->toContain('{{asset_url}}')
        ->and(json_encode($previewSteps))->toContain('activation')
        ->and(json_encode($previewSteps))->not->toContain('{{phase_1_url}}');

    // Database still untouched after dry_run
    expect($campaign->fresh()->sequence_steps)->toBe($existingSteps);

    // 3. Live apply with include_sequence: true persists the lean Skool starter sequence
    $liveRes = $this->withToken($this->defaultToken)
        ->postJson("/crm/api/v2/outreach/campaigns/{$campaign->external_id}/setup", [
            'blueprint_key' => 'skool_community_owner',
            'include_sequence' => true,
        ])
        ->assertOk();

    $savedSteps = $campaign->fresh()->sequence_steps;
    expect($savedSteps)->toBeArray()->toHaveCount(3)
        ->and($savedSteps[0]['action'])->toBe('dm')
        ->and($savedSteps[0]['body'])->toContain('{{asset_url}}')
        ->and(strtolower($savedSteps[0]['body']))->toContain('churn')
        ->and($liveRes->json('changes'))->toHaveKey('sequence_steps');

    // 4. Verify starterSequenceFor covers all blueprints and core platforms with {{asset_url}}
    foreach (['skool_community_owner', 'b2b_diagnostic', 'saas_growth_audit'] as $bp) {
        foreach (['linkedin', 'email', 'instagram', 'skool'] as $platform) {
            $steps = \VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry::starterSequenceFor($bp, $platform);
            expect($steps)->toBeArray()->not->toBeEmpty()
                ->and(json_encode($steps))->toContain('{{asset_url}}')
                ->and(json_encode($steps))->not->toContain('{{phase_1_url}}');
        }
    }
});
