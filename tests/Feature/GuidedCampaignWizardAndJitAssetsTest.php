<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\GenerateOutreachAssetJob;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\LinkedinCampaignCreate;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\LinkedinCampaignShow;
use VentureDrake\LaravelCrm\Livewire\Settings\SettingEdit;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;
use VentureDrake\LaravelCrm\Services\OutreachAssetReadinessService;
use VentureDrake\LaravelCrm\Services\OutreachAssetThemeResolver;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00', 'UTC'));

    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

afterEach(function () {
    Carbon::setTestNow();
});

test('AC-01: stateless draft preview renders themed asset with zero DB writes, preview popup button, and WCAG contrast', function () {
    $user = User::create([
        'name' => 'Wizard Tester',
        'email' => 'draft-preview-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);

    $campaignsBefore = LinkedinCampaign::count();
    $assetsBefore = OutreachAsset::count();

    $url = route('laravel-crm.outreach.asset-preview.draft', [
        'blueprint' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
        'preset' => OutreachAssetThemeResolver::PRESET_PAPER,
        'accent' => '#ffff00',
        'brand_name' => 'Acme Growth',
        'brand_subtitle' => 'Skool Retention Lab',
        'booking_url' => 'https://cal.com/acme-growth/15min',
        'modal_cta' => 'Book Acme Skool Audit',
    ]);

    $response = $this->actingAs($user)->get($url);

    $response->assertOk()
        ->assertSee('Acme Growth')
        ->assertSee('Skool Retention Lab')
        ->assertSee('Preview Popup Modal')
        ->assertSee('id="preview-popup-modal-btn"', false)
        ->assertSee('Book Acme Skool Audit')
        ->assertSee('https://cal.com/acme-growth/15min')
        ->assertSee('data-theme-preset="paper"', false)
        ->assertSee('if (isPreview || !eventsUrl) return;', false);

    // Zero DB rows created for campaigns or assets
    expect(LinkedinCampaign::count())->toBe($campaignsBefore)
        ->and(OutreachAsset::count())->toBe($assetsBefore);

    // Extract rendered --accent and --accent-ink CSS variables and verify >= 4.5:1 WCAG contrast on Paper bg/surface
    $html = $response->getContent();
    preg_match('/--accent:\s*(#[0-9a-fA-F]{6});/', $html, $accentMatch);
    preg_match('/--accent-ink:\s*(#[0-9a-fA-F]{6});/', $html, $inkMatch);

    expect($accentMatch[1] ?? null)->not->toBeNull()
        ->and($accentMatch[1])->not->toBe('#ffff00')
        ->and($inkMatch[1] ?? null)->not->toBeNull();

    $paper = OutreachAssetThemeResolver::PRESETS[OutreachAssetThemeResolver::PRESET_PAPER];
    expect(OutreachAssetThemeResolver::contrastRatio($accentMatch[1], $paper['bg']))->toBeGreaterThanOrEqual(4.5)
        ->and(OutreachAssetThemeResolver::contrastRatio($accentMatch[1], $paper['surface']))->toBeGreaterThanOrEqual(4.5)
        ->and(OutreachAssetThemeResolver::contrastRatio($accentMatch[1], $inkMatch[1]))->toBeGreaterThanOrEqual(4.5);

    // Workspace Brand Kit settings view includes Preview Brand Kit Asset link to draft preview route
    Gate::before(fn () => true);
    $this->actingAs($user);
    Livewire::test(SettingEdit::class)
        ->assertSee('Preview Brand Kit Asset')
        ->assertSee('/crm/outreach/asset-preview/draft', false);
});

test('AC-02: 4-step guided campaign setup wizard transitions, loads blueprint starter sequence, and saves campaign', function () {
    $user = User::create([
        'name' => 'Campaign Creator',
        'email' => 'wizard-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);
    $this->actingAs($user);

    // Step 1 validation blocks advancing without name
    Livewire::test(LinkedinCampaignCreate::class)
        ->assertSet('step', 1)
        ->call('nextStep')
        ->assertHasErrors(['name'])
        ->assertSet('step', 1);

    // Full 4-step guided flow
    Livewire::test(LinkedinCampaignCreate::class)
        ->set('name', 'Skool Founders Guided Q3')
        ->set('platform', LinkedinCampaign::PLATFORM_SKOOL)
        ->set('account_key', 'skool-main')
        ->set('community_url', 'https://www.skool.com/creator-lab')
        ->set('status', LinkedinCampaign::STATUS_DRAFT)
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('step', 2)
        ->set('asset_blueprint_key', OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER)
        ->set('brand_kit_theme_preset', OutreachAssetThemeResolver::PRESET_PAPER)
        ->set('brand_kit_accent_color', '#b45309')
        ->set('brand_kit_brand_name', 'Acme Community Studio')
        ->set('reply_booking_url', 'https://cal.com/acme/skool-audit')
        ->set('asset_modal_cta', 'Book 15-Min Skool Audit')
        ->assertSee('Open Full Preview in New Tab')
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('step', 3)
        // Advancing from Step 2 -> Step 3 auto-loads the blueprint starter sequence for Skool
        ->assertSet('sequence_steps.0.action', 'dm')
        ->call('previousStep')
        ->assertSet('step', 2)
        ->call('nextStep')
        ->assertSet('step', 3)
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('step', 4)
        ->set('daily_dm_limit', 20)
        ->set('min_delay_seconds', 120)
        ->set('max_delay_seconds', 300)
        ->call('save')
        ->assertHasNoErrors();

    $campaign = LinkedinCampaign::where('name', 'Skool Founders Guided Q3')->first();
    expect($campaign)->not->toBeNull()
        ->and($campaign->platform)->toBe(LinkedinCampaign::PLATFORM_SKOOL)
        ->and($campaign->community_url)->toBe('https://www.skool.com/creator-lab')
        ->and($campaign->brand_kit_json['theme_preset'] ?? null)->toBe(OutreachAssetThemeResolver::PRESET_PAPER)
        ->and($campaign->brand_kit_json['brand_name'] ?? null)->toBe('Acme Community Studio')
        ->and($campaign->asset_blueprint_json['blueprint_key'] ?? null)->toBe(OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER)
        ->and($campaign->sequence_steps)->toHaveCount(3)
        ->and($campaign->sequence_steps[0]['body'])->toContain('{{asset_url}}')
        ->and($campaign->daily_dm_limit)->toBe(20);
});

test('AC-03: fail-closed JIT asset engine defers missing assets, dispatches when ready, and fails closed after 3 deferrals', function () {
    Queue::fake();

    $user = User::create([
        'name' => 'Outreach Worker',
        'email' => 'jit-worker-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);
    $token = $user->createToken('chrome-extension')->plainTextToken;
    $headers = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];

    $org = Organization::create([
        'external_id' => (string) Str::uuid(),
        'name' => 'Creator Guild Co',
    ]);
    $person = Person::create([
        'external_id' => (string) Str::uuid(),
        'first_name' => 'Jordan',
        'last_name' => 'Blake',
        'organization_id' => $org->id,
    ]);
    $lead = Lead::create([
        'external_id' => (string) Str::uuid(),
        'title' => 'Creator Guild Co — Jordan',
        'person_id' => $person->id,
        'organization_id' => $org->id,
        'lead_status_id' => 1,
    ]);

    $campaign = LinkedinCampaign::create([
        'external_id' => (string) Str::uuid(),
        'name' => 'Skool JIT Asset Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 15,
        'daily_dm_limit' => 30,
        'weekly_connect_limit' => 80,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'asset_blueprint_json' => [
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
        ],
        'sequence_steps' => [
            [
                'step' => 1,
                'action' => 'dm',
                'delay_hours' => 0,
                'body' => 'Hey {{first_name}} — built this audit for {{company}}: {{asset_url}}',
            ],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'profile_url' => 'https://www.skool.com/@jordanblake',
        'normalized_handle' => 'jordanblake',
        'linkedin_url' => '',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'next_action_at' => now()->subMinute(),
    ]);

    // 1. First claim attempt with missing asset -> defers by ~60s, dispatches GenerateOutreachAssetJob, returns null task
    $res1 = $this->withHeaders($headers)->postJson('/crm/api/v2/linkedin/tasks/claim', [
        'worker_id' => 'ext-jit-1',
        'platforms' => ['skool'],
    ]);

    $res1->assertOk()->assertJsonPath('data', null);
    Queue::assertPushed(GenerateOutreachAssetJob::class, function (GenerateOutreachAssetJob $job) use ($lead, $campaign): bool {
        return $job->leadId === $lead->id
            && $job->phaseKey === 'phase_0_assessment'
            && ($job->options['campaign_id'] ?? null) === $campaign->id;
    });

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($recipient->attempt_count)->toBe(0)
        ->and($recipient->metadata['jit_asset_deferrals'] ?? null)->toBe(1)
        ->and($recipient->next_action_at->greaterThan(now()->addSeconds(50)))->toBeTrue();

    // 2. Once asset is READY, claim dispatches the DM with decorated ?r= asset URL
    $asset = OutreachAsset::create([
        'lead_id' => $lead->id,
        'linkedin_campaign_id' => $campaign->id,
        'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
        'phase_key' => 'phase_0_assessment',
        'phase_number' => 0,
        'title' => 'Creator Guild Co — Audit',
        'slug' => 'creator-guild-audit',
        'status' => OutreachAsset::STATUS_READY,
        'source' => OutreachAsset::SOURCE_FALLBACK,
        'generated_at' => now(),
    ]);

    Carbon::setTestNow(now()->addSeconds(65));

    $res2 = $this->withHeaders($headers)->postJson('/crm/api/v2/linkedin/tasks/claim', [
        'worker_id' => 'ext-jit-1',
        'platforms' => ['skool'],
    ]);

    $res2->assertOk()
        ->assertJsonPath('data.recipient_external_id', $recipient->external_id)
        ->assertJsonPath('data.action', 'dm');

    $body = (string) $res2->json('data.message_body');
    expect($body)->toContain($asset->external_id)
        ->and($body)->toContain('r='.$recipient->external_id)
        ->and($body)->not->toContain('{{asset_url}}');

    // 3. Second recipient with no ready asset fails closed after 3 deferrals and NEVER sends a broken link
    $lead2 = Lead::create([
        'external_id' => (string) Str::uuid(),
        'title' => 'Broken Asset Lead',
        'lead_status_id' => 1,
    ]);
    $recipient2 = LinkedinCampaignRecipient::create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead2->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'profile_url' => 'https://www.skool.com/@brokenlead',
        'normalized_handle' => 'brokenlead',
        'linkedin_url' => '',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'next_action_at' => now()->subMinute(),
    ]);

    $service = new OutreachAssetReadinessService;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $result = $service->ensureReadyOrDefer($recipient2->fresh(), $campaign, $campaign->sequence_steps[0]);
        expect($result['ready'])->toBeFalse()
            ->and($result['action'])->toBe('deferred');
    }

    // 4th check (deferrals === 3) -> fails closed!
    $finalResult = $service->ensureReadyOrDefer($recipient2->fresh(), $campaign, $campaign->sequence_steps[0]);
    expect($finalResult['ready'])->toBeFalse()
        ->and($finalResult['action'])->toBe('failed')
        ->and($finalResult['reason'])->toBe(OutreachAssetReadinessService::ERROR_CODE_ASSET_GENERATION_FAILED);

    $recipient2->refresh();
    expect($recipient2->status)->toBe(LinkedinCampaignRecipient::STATUS_FAILED)
        ->and($recipient2->last_error_code)->toBe(OutreachAssetReadinessService::ERROR_CODE_ASSET_GENERATION_FAILED)
        ->and($recipient2->next_action_at)->toBeNull();
});

test('AC-04: LinkedinCampaignShow asset readiness bar, generateMissingAssets, and retryFailedAssets work cleanly', function () {
    Queue::fake();

    $user = User::create([
        'name' => 'Campaign Operator',
        'email' => 'qa-controls-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);
    $this->actingAs($user);

    $campaign = LinkedinCampaign::create([
        'external_id' => (string) Str::uuid(),
        'name' => 'Pre-Launch Asset QA Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'status' => LinkedinCampaign::STATUS_DRAFT,
        'asset_blueprint_json' => [
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
        ],
    ]);

    $leadReady = Lead::create(['external_id' => (string) Str::uuid(), 'title' => 'Ready Lead', 'lead_status_id' => 1]);
    $leadMissing = Lead::create(['external_id' => (string) Str::uuid(), 'title' => 'Missing Lead', 'lead_status_id' => 1]);
    $leadFailed = Lead::create(['external_id' => (string) Str::uuid(), 'title' => 'Failed Lead', 'lead_status_id' => 1]);

    OutreachAsset::create([
        'lead_id' => $leadReady->id,
        'linkedin_campaign_id' => $campaign->id,
        'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
        'phase_key' => 'phase_0_assessment',
        'phase_number' => 0,
        'title' => 'Ready Asset',
        'slug' => 'ready-asset',
        'status' => OutreachAsset::STATUS_READY,
        'generated_at' => now(),
    ]);

    OutreachAsset::create([
        'lead_id' => $leadFailed->id,
        'linkedin_campaign_id' => $campaign->id,
        'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
        'phase_key' => 'phase_0_assessment',
        'phase_number' => 0,
        'title' => 'Failed Asset',
        'slug' => 'failed-asset',
        'status' => OutreachAsset::STATUS_FAILED,
        'last_error' => 'LLM timeout',
    ]);

    LinkedinCampaignRecipient::create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $leadReady->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'profile_url' => 'https://www.skool.com/@ready',
        'normalized_handle' => 'ready',
        'linkedin_url' => '',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    LinkedinCampaignRecipient::create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $leadMissing->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'profile_url' => 'https://www.skool.com/@missing',
        'normalized_handle' => 'missing',
        'linkedin_url' => '',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    $failedRecipient = LinkedinCampaignRecipient::create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $leadFailed->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'profile_url' => 'https://www.skool.com/@failed',
        'normalized_handle' => 'failed',
        'linkedin_url' => '',
        'status' => LinkedinCampaignRecipient::STATUS_FAILED,
        'last_error_code' => OutreachAssetReadinessService::ERROR_CODE_ASSET_GENERATION_FAILED,
        'last_error_message' => 'Failed after 3 deferrals',
        'metadata' => ['jit_asset_deferrals' => 3],
    ]);

    Livewire::test(LinkedinCampaignShow::class, ['campaign' => $campaign])
        ->assertSee('Sales Assets Readiness')
        ->assertSee('Ready: 1')
        ->assertSee('Failed: 1')
        ->assertSee('Missing: 1')
        ->assertSee('Generate Missing Assets')
        ->assertSee('Retry Failed Assets')
        ->call('generateMissingAssets');

    // Dispatched for missing + failed (not for ready)
    Queue::assertPushed(GenerateOutreachAssetJob::class, fn (GenerateOutreachAssetJob $j) => $j->leadId === $leadMissing->id && $j->phaseKey === 'phase_0_assessment');
    Queue::assertNotPushed(GenerateOutreachAssetJob::class, fn (GenerateOutreachAssetJob $j) => $j->leadId === $leadReady->id);

    // Retry failed assets resets failed recipient and forces regeneration
    Queue::fake();

    Livewire::test(LinkedinCampaignShow::class, ['campaign' => $campaign])
        ->call('retryFailedAssets');

    $failedRecipient->refresh();
    expect($failedRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($failedRecipient->last_error_code)->toBeNull()
        ->and($failedRecipient->last_error_message)->toBeNull()
        ->and($failedRecipient->metadata['jit_asset_deferrals'] ?? null)->toBeNull()
        ->and($failedRecipient->next_action_at)->not->toBeNull();

    Queue::assertPushed(GenerateOutreachAssetJob::class, function (GenerateOutreachAssetJob $job) use ($leadFailed, $campaign): bool {
        return $job->leadId === $leadFailed->id
            && $job->phaseKey === 'phase_0_assessment'
            && ($job->options['campaign_id'] ?? null) === $campaign->id
            && ($job->options['force'] ?? false) === true;
    });
});
