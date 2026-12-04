<?php

use Illuminate\Support\Facades\Queue;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Jobs\GenerateOutreachAssetJob;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\LinkedinMessageRenderer;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function assetApiUser(): User
{
    return User::create([
        'name' => 'Techfusion Alchemy',
        'email' => 'assets-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);
}

function assetApiHeaders(User $user): array
{
    return [
        'Authorization' => 'Bearer '.$user->createToken('asset-test')->plainTextToken,
        'Accept' => 'application/json',
    ];
}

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

test('asset catalog exposes all 8 outreach phases and 5 pre-meeting warmup touches', function () {
    $user = assetApiUser();
    $res = $this->withHeaders(assetApiHeaders($user))->getJson('/crm/api/v2/outreach/assets/catalog');

    $res->assertOk()
        ->assertJsonCount(8, 'data.outreach_7_phase')
        ->assertJsonCount(5, 'data.pre_meeting_warmup');
});

test('generating full 7-phase outreach and pre-meeting warmup tracks works with portal tracking and merge variables', function () {
    $user = assetApiUser();
    $headers = assetApiHeaders($user);

    $org = Organization::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Portugal Realty',
        'description' => 'Website: https://www.portugal-realty.com',
        'user_owner_id' => $user->id,
    ]);

    $person = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'first_name' => 'Carlos',
        'last_name' => 'Silva',
        'organization_id' => $org->id,
        'user_owner_id' => $user->id,
    ]);

    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'title' => 'Portugal Realty - Founder',
        'description' => 'Engine: Property Meta Ads | Hub: Portugal | Active Ads: 17',
        'person_id' => $person->id,
        'organization_id' => $org->id,
        'lead_status_id' => 1,
        'user_owner_id' => $user->id,
    ]);

    // 1. Generate full 7-phase outreach track synchronously (without live HTTP probe in tests)
    $gen7 = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/assets/generate', [
        'lead_id' => $lead->external_id,
        'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
        'probe_website' => false,
        'sync' => true,
    ]);

    $gen7->assertStatus(201)->assertJsonCount(8, 'data');

    // 2. Generate full 5-touch pre-meeting warmup track synchronously
    $genPre = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/assets/generate', [
        'lead_id' => $lead->external_id,
        'campaign_track' => OutreachAsset::TRACK_PRE_MEETING_WARMUP,
        'probe_website' => false,
        'sync' => true,
    ]);

    $genPre->assertStatus(201)->assertJsonCount(5, 'data');

    // 3. Upload a shared dental asset (lead_id = null) with a themed PNG image
    $tinyPng = base64_encode("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x02\x00\x00\x00\x90wS\xde");
    $upload = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/assets/upload', [
        'engine' => 'dental',
        'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
        'phase_key' => 'phase_1_quick_fix',
        'title' => '10-Minute Dental After-Hours Fix Sheet',
        'rendered_html' => '<h1>10-Minute Fix Sheet</h1><p>3 immediate fixes.</p>',
        'image_base64' => $tinyPng,
        'image_filename' => '01_10min_after_hours_fix_sheet.png',
    ]);
    $upload->assertStatus(201)
        ->assertJsonPath('data.source', OutreachAsset::SOURCE_UPLOADED);
    expect($upload->json('data.image_url'))->toContain('/p/assets/'.$upload->json('data.id').'/image');

    $imgResp = $this->get('/p/assets/'.$upload->json('data.id').'/image');
    $imgResp->assertOk()->assertHeader('Content-Type', 'image/png');

    // 4. Public portal view increments view_count and renders branded HTML + 10s Calendly booking modal + visual image
    $phase0Uuid = $gen7->json('data.0.id');
    expect($gen7->json('data.0.image_url'))->toContain('/p/assets/'.$phase0Uuid.'/image');
    $this->get('/p/assets/'.$phase0Uuid.'/image')->assertOk();

    $portal = $this->get('/p/assets/'.$phase0Uuid);
    $portal->assertOk()
        ->assertSee('Portugal Realty')
        ->assertSee('/p/assets/'.$phase0Uuid.'/image')
        ->assertSee('id="tf-booking-modal"', false)
        ->assertSee('https://calendly.com/khuzwayomuzikayise/automated-growth-systems-consultation-30-minutes');

    $asset = OutreachAsset::where('external_id', $phase0Uuid)->first();
    expect($asset->view_count)->toBe(1);
    expect($asset->first_viewed_at)->not->toBeNull();

    // 5. Async queue dispatch returns 202 and pushes GenerateOutreachAssetJob
    Queue::fake();
    $async = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/assets/generate', [
        'lead_id' => $lead->external_id,
        'campaign_track' => OutreachAsset::TRACK_PRE_MEETING_WARMUP,
        'phase_key' => 'pre_meeting_t7d',
        'sync' => false,
    ]);
    $async->assertStatus(202)->assertJsonPath('data.queued', true);
    Queue::assertPushed(GenerateOutreachAssetJob::class);

    // 6. LinkedinMessageRenderer resolves {{asset_url}}, {{phase_0_url}}, and {{pre_meeting_t7d_url}}
    $campaign = LinkedinCampaign::create([
        'name' => 'Property LinkedIn',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'user_owner_id' => $user->id,
    ]);
    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/carlos-silva/',
        'metadata' => ['engine' => 'property'],
    ]);

    $renderer = new LinkedinMessageRenderer;
    $rendered = $renderer->renderBody(
        'Briefing: {{asset_url}} | Prep: {{pre_meeting_t7d_url}}',
        $renderer->extractVariables($recipient)
    );

    expect($rendered['body'])->toContain('/p/assets/'.$phase0Uuid);
    expect($rendered['body'])->toContain('/p/assets/'.$genPre->json('data.0.id'));
});
