<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Livewire\Settings\SettingEdit;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;
use VentureDrake\LaravelCrm\Services\OutreachAssetGeneratorService;
use VentureDrake\LaravelCrm\Services\OutreachAssetModalResolver;
use VentureDrake\LaravelCrm\Services\OutreachAssetThemeResolver;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

test('brand kit resolution follows campaign > workspace > neutral fallback with zero leaked Techfusion defaults', function () {
    config(['app.name' => 'Northstar Community Labs']);
    $teamId = 42;

    $resolver = new OutreachAssetThemeResolver;

    // 1. Neutral workspace fallback (no WorkspaceProfile, no campaign brand_kit_json, no legacy brand_persona)
    $neutralCampaign = LinkedinCampaign::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => $teamId,
        'name' => 'Neutral Skool Outreach',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
    ]);

    $neutralTheme = $resolver->resolve($neutralCampaign);
    expect($neutralTheme['brand_name'])->toBe('Northstar Community Labs')
        ->and($neutralTheme['brand_name'])->not->toContain('Techfusion')
        ->and($neutralTheme['brand_subtitle'])->not->toContain('Techfusion')
        ->and($neutralTheme['brand_footer_left'])->not->toContain('Techfusion')
        ->and($neutralTheme['brand_email'])->not->toContain('techfusion');

    // 2. WorkspaceProfile Brand Kit stored in icp_structured_json['brand_kit'] overrides neutral fallback
    $profile = WorkspaceProfile::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => $teamId,
        'company_name' => 'Northstar Community Labs',
        'domain' => 'northstarlabs.co',
    ]);
    $profile->setOutreachBrandKit([
        'brand_name' => 'Northstar Growth Studio',
        'brand_subtitle' => 'Skool Retention Advisory',
        'brand_footer_left' => 'northstarlabs.co · Advisory Memo',
        'brand_email' => 'team@northstarlabs.co',
        'booking_url' => 'https://cal.com/northstar/15min',
        'logo_url' => 'https://northstarlabs.co/logo.png',
        'theme_preset' => OutreachAssetThemeResolver::PRESET_PAPER,
        'accent_color' => '#9a3412',
    ], save: true);

    $workspaceTheme = $resolver->resolve($neutralCampaign);
    expect($workspaceTheme['brand_name'])->toBe('Northstar Growth Studio')
        ->and($workspaceTheme['brand_subtitle'])->toBe('Skool Retention Advisory')
        ->and($workspaceTheme['brand_footer_left'])->toBe('northstarlabs.co · Advisory Memo')
        ->and($workspaceTheme['brand_email'])->toBe('team@northstarlabs.co')
        ->and($workspaceTheme['booking_url'])->toBe('https://cal.com/northstar/15min')
        ->and($workspaceTheme['logo_url'])->toBe('https://northstarlabs.co/logo.png')
        ->and($workspaceTheme['preset'])->toBe(OutreachAssetThemeResolver::PRESET_PAPER);

    // 3. Campaign-level brand_kit_json overrides WorkspaceProfile Brand Kit
    $neutralCampaign->update([
        'brand_kit_json' => [
            'brand_name' => 'Northstar Skool Accelerator',
            'theme_preset' => OutreachAssetThemeResolver::PRESET_MIDNIGHT,
            'accent_color' => '#38bdf8',
            'booking_url' => 'https://cal.com/northstar/skool-audit',
        ],
    ]);

    $campaignTheme = $resolver->resolve($neutralCampaign->fresh());
    expect($campaignTheme['brand_name'])->toBe('Northstar Skool Accelerator')
        ->and($campaignTheme['brand_subtitle'])->toBe('Skool Retention Advisory') // inherited from workspace
        ->and($campaignTheme['brand_email'])->toBe('team@northstarlabs.co') // inherited from workspace
        ->and($campaignTheme['booking_url'])->toBe('https://cal.com/northstar/skool-audit')
        ->and($campaignTheme['preset'])->toBe(OutreachAssetThemeResolver::PRESET_MIDNIGHT);
});

test('WCAG 2.1 contrast clamping guarantees >= 4.5:1 across all 4 presets with extreme and mid-tone accents', function () {
    $cases = [
        [OutreachAssetThemeResolver::PRESET_PAPER, '#ffff00'],       // neon yellow on warm light paper
        [OutreachAssetThemeResolver::PRESET_PAPER, '#fef9c3'],       // near-white cream on light paper
        [OutreachAssetThemeResolver::PRESET_OBSIDIAN, '#111111'],    // near-black on dark obsidian
        [OutreachAssetThemeResolver::PRESET_OBSIDIAN, '#1e293b'],    // dark slate on dark obsidian
        [OutreachAssetThemeResolver::PRESET_CLEAN_SAAS, '#e2e8f0'],  // pale slate on light clean-saas
        [OutreachAssetThemeResolver::PRESET_CLEAN_SAAS, '#777777'],  // mid-tone crossover grey
        [OutreachAssetThemeResolver::PRESET_MIDNIGHT, '#0f172a'],    // deep navy on dark midnight
        [OutreachAssetThemeResolver::PRESET_MIDNIGHT, '#777777'],    // mid-tone crossover grey on dark
    ];

    foreach ($cases as [$presetKey, $rawAccent]) {
        $preset = OutreachAssetThemeResolver::PRESETS[$presetKey];
        $clamped = OutreachAssetThemeResolver::clampAccentAndInk(
            $rawAccent,
            $preset['bg'],
            $preset['surface'],
            $preset['is_dark']
        );

        $bgRatio = OutreachAssetThemeResolver::contrastRatio($clamped['accent'], $preset['bg']);
        $surfaceRatio = OutreachAssetThemeResolver::contrastRatio($clamped['accent'], $preset['surface']);
        $buttonRatio = OutreachAssetThemeResolver::contrastRatio($clamped['accent'], $clamped['accent_ink']);

        expect($bgRatio)->toBeGreaterThanOrEqual(4.5)
            ->and($surfaceRatio)->toBeGreaterThanOrEqual(4.5)
            ->and($buttonRatio)->toBeGreaterThanOrEqual(4.5)
            ->and($clamped['accent_ink'])->toBeIn(['#ffffff', '#0a0b0e']);
    }
});

test('skool_community_owner blueprint generates lean 1-phase track with Skool KPIs and vertical framing', function () {
    $org = Organization::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Creator Scaling Club',
        'description' => 'Website: https://www.skool.com/creator-scaling-club',
    ]);

    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Creator Scaling Club — Founder',
        'organization_id' => $org->id,
        'lead_status_id' => 1,
    ]);

    $campaign = LinkedinCampaign::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Skool Community Owners Q2',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'brand_kit_json' => [
            'brand_name' => 'Community Craft Studio',
            'brand_subtitle' => 'Member Retention Architecture',
            'brand_email' => 'ops@communitycraft.io',
            'theme_preset' => OutreachAssetThemeResolver::PRESET_PAPER,
            'accent_color' => '#ffff00', // deliberately extreme light accent -> must clamp cleanly
        ],
        'asset_blueprint_json' => [
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
        ],
    ]);

    $generator = new OutreachAssetGeneratorService;
    $assets = $generator->generateTrackForLead($lead, OutreachAsset::TRACK_OUTREACH_7_PHASE, [
        'campaign' => $campaign,
        'probe_website' => false,
    ]);

    // Lean 1-phase blueprint should generate ONLY 1 asset (p0_diagnostic -> phase_0_assessment), not all 8!
    expect($assets)->toHaveCount(1);

    $asset = $assets[0];
    expect($asset->status)->toBe(OutreachAsset::STATUS_READY)
        ->and($asset->phase_key)->toBe('phase_0_assessment')
        ->and($asset->content_json['blueprint_key'] ?? null)->toBe(OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER)
        ->and($asset->content_json['kpi_labels'] ?? [])->toContain('Member Activation', 'Free-to-Paid Conversion', 'Monthly Churn Risk', 'DM / Leaderboard Loop')
        ->and($asset->rendered_html)->toContain('Member Activation')
        ->and($asset->rendered_html)->toContain('Free-to-Paid Conversion')
        ->and($asset->rendered_html)->toContain('Monthly Churn Risk')
        ->and($asset->rendered_html)->not->toContain('Techfusion Automata');

    // Portal HTML renders with Paper preset tokens, clamped accent, custom brand name, and zero Techfusion strings
    $portalRes = $this->get('/p/assets/'.$asset->external_id.'?c='.$campaign->external_id);
    $portalRes->assertOk()
        ->assertSee('data-theme-preset="paper"', false)
        ->assertSee('--bg: #faf8f5;', false)
        ->assertSee('--surface: #ffffff;', false)
        ->assertSee('Community Craft Studio')
        ->assertSee('Member Retention Architecture')
        ->assertSee('Book 15-Min Community Audit')
        ->assertDontSee('Techfusion Automata')
        ->assertDontSee('techfusion-ventures.xyz');

    // Verify modal resolver returns theme with >= 4.5:1 contrast
    $resolvedModal = (new OutreachAssetModalResolver)->resolve($asset, null, $campaign);
    expect($resolvedModal['theme']['preset'])->toBe('paper')
        ->and($resolvedModal['theme']['contrast_on_surface'])->toBeGreaterThanOrEqual(4.5)
        ->and($resolvedModal['theme']['contrast_on_button'])->toBeGreaterThanOrEqual(4.5);
});

test('live campaign sample preview route renders unsaved themed Skool asset with 200 and zero hardcoded Techfusion strings', function () {
    $user = User::create([
        'name' => 'Community Founder',
        'email' => 'preview-'.uniqid().'@communitycraft.io',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);

    $campaign = LinkedinCampaign::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Skool Owners Preview Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'user_owner_id' => $user->id,
        'brand_kit_json' => [
            'brand_name' => 'GuildOps Advisory',
            'brand_subtitle' => 'Community Growth Diagnostics',
            'brand_footer_left' => 'guildops.co · Private Briefing',
            'brand_email' => 'hello@guildops.co',
            'theme_preset' => OutreachAssetThemeResolver::PRESET_CLEAN_SAAS,
            'accent_color' => '#2563eb',
            'booking_url' => 'https://cal.com/guildops/audit',
        ],
        'asset_blueprint_json' => [
            'blueprint_key' => OutreachAssetBlueprintRegistry::BLUEPRINT_SKOOL_COMMUNITY_OWNER,
        ],
    ]);

    $beforeCount = OutreachAsset::count();

    $response = $this->actingAs($user)
        ->get(route('laravel-crm.outreach.campaigns.asset-preview', $campaign));

    $response->assertOk()
        ->assertSee('Live Sample Preview')
        ->assertSee('Preview Popup Modal')
        ->assertSee('id="preview-popup-modal-btn"', false)
        ->assertSee("openModal('preview_button')", false)
        ->assertSee('if (isPreview || !eventsUrl) return;', false)
        ->assertSee("triggerAutoModal('exit_intent')", false)
        ->assertSee('data-theme-preset="clean-saas"', false)
        ->assertSee('--bg: #f8fafc;', false)
        ->assertSee('GuildOps Advisory')
        ->assertSee('Community Growth Diagnostics')
        ->assertSee('Apex Creator Academy (Skool)')
        ->assertSee('Member Activation')
        ->assertSee('https://cal.com/guildops/audit')
        ->assertDontSee('Techfusion Automata')
        ->assertDontSee('techfusion-ventures.xyz');

    // Modal timer must NOT be suppressed by an `if (!isPreview)` guard around setTimeout
    $html = $response->getContent();
    expect($html)->not->toMatch('/if\s*\(\s*!isPreview\s*\)\s*\{\s*try\s*\{\s*if\s*\(\s*!sessionStorage\.getItem\(storageKey\)/s');

    // Preview must not persist a fake asset row in the database
    expect(OutreachAsset::count())->toBe($beforeCount);
});

test('workspace brand kit settings UI saves and loads via WorkspaceProfile and is inherited by campaigns without overrides', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Setting::query()->delete();
    Setting::create(['name' => 'team', 'value' => 'Studio North']);
    app('laravel-crm.settings')->forgetCache();

    Livewire::test(SettingEdit::class)
        ->assertSee('Workspace Brand Kit (Default Sales Asset Theme)')
        ->assertSee('All campaigns inherit this Brand Kit automatically unless overridden per campaign.')
        ->set('organizationName', 'Studio North')
        ->set('timezone', 'UTC')
        ->set('dateFormat', 'M j, Y')
        ->set('timeFormat', 'H:i')
        ->set('brandKitBrandName', 'Studio North Advisory')
        ->set('brandKitBrandSubtitle', 'Retention & Growth Diagnostics')
        ->set('brandKitBrandEmail', 'ops@studionorth.co')
        ->set('brandKitBrandFooterLeft', 'studionorth.co · Private Briefing')
        ->set('brandKitBookingUrl', 'https://cal.com/studionorth/15min')
        ->set('brandKitLogoUrl', 'https://studionorth.co/logo.png')
        ->set('brandKitThemePreset', OutreachAssetThemeResolver::PRESET_PAPER)
        ->set('brandKitAccentColor', '#b45309')
        ->call('save')
        ->assertHasNoErrors();

    $profile = WorkspaceProfile::forCurrentWorkspace()->fresh();
    $kit = $profile->getOutreachBrandKit();

    expect($kit['brand_name'])->toBe('Studio North Advisory')
        ->and($kit['brand_subtitle'])->toBe('Retention & Growth Diagnostics')
        ->and($kit['brand_email'])->toBe('ops@studionorth.co')
        ->and($kit['brand_footer_left'])->toBe('studionorth.co · Private Briefing')
        ->and($kit['booking_url'])->toBe('https://cal.com/studionorth/15min')
        ->and($kit['logo_url'])->toBe('https://studionorth.co/logo.png')
        ->and($kit['theme_preset'])->toBe(OutreachAssetThemeResolver::PRESET_PAPER)
        ->and($kit['accent_color'])->toBe('#b45309');

    // Re-mounting SettingEdit reloads the persisted Workspace Brand Kit values
    Livewire::test(SettingEdit::class)
        ->assertSet('brandKitBrandName', 'Studio North Advisory')
        ->assertSet('brandKitBrandSubtitle', 'Retention & Growth Diagnostics')
        ->assertSet('brandKitBrandEmail', 'ops@studionorth.co')
        ->assertSet('brandKitBrandFooterLeft', 'studionorth.co · Private Briefing')
        ->assertSet('brandKitBookingUrl', 'https://cal.com/studionorth/15min')
        ->assertSet('brandKitLogoUrl', 'https://studionorth.co/logo.png')
        ->assertSet('brandKitThemePreset', OutreachAssetThemeResolver::PRESET_PAPER)
        ->assertSet('brandKitAccentColor', '#b45309');

    // A campaign with no brand_kit_json overrides inherits the Workspace Brand Kit
    $campaign = LinkedinCampaign::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => $profile->team_id,
        'name' => 'Inherited Brand Kit Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
    ]);

    $resolved = (new OutreachAssetThemeResolver)->resolve($campaign);
    expect($resolved['brand_name'])->toBe('Studio North Advisory')
        ->and($resolved['brand_subtitle'])->toBe('Retention & Growth Diagnostics')
        ->and($resolved['brand_email'])->toBe('ops@studionorth.co')
        ->and($resolved['brand_footer_left'])->toBe('studionorth.co · Private Briefing')
        ->and($resolved['booking_url'])->toBe('https://cal.com/studionorth/15min')
        ->and($resolved['logo_url'])->toBe('https://studionorth.co/logo.png')
        ->and($resolved['preset'])->toBe(OutreachAssetThemeResolver::PRESET_PAPER);
});
