<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function outreachAnalyticsApiUser(array $teamIds = [1], ?int $currentTeamId = 1): User
{
    return User::create([
        'name' => 'Analytics Operator',
        'email' => 'outreach-analytics-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => $currentTeamId,
        'team_ids' => json_encode($teamIds),
    ]);
}

beforeEach(function () {
    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'timeout_seconds' => 10,
    ]);

    Http::fake([
        'http://127.0.0.1:8080/health' => Http::response(['status' => 'ok'], 200),
        'http://127.0.0.1:8080/v1/models' => Http::response([
            'data' => [['id' => 'Qwen3-4B-Instruct-2507-Q4_0']],
        ], 200),
    ]);
});

afterEach(function () {
    config()->set('laravel-crm.teams', false);
});

test('GET /crm/api/v2/outreach/analytics rejects unauthenticated requests', function () {
    $this->getJson('/crm/api/v2/outreach/analytics')->assertStatus(401);
});

test('GET /crm/api/v2/outreach/analytics returns 401 JSON without Accept header instead of 500 Route [login] not defined', function () {
    $this->withHeaders(['Accept' => '*/*'])
        ->get('/crm/api/v2/outreach/analytics')
        ->assertStatus(401)
        ->assertJsonStructure(['message']);
});

test('GET /crm/api/v2/outreach/analytics returns team-scoped funnel, rates, breakdowns, and AI telemetry', function () {
    config()->set('laravel-crm.teams', true);

    $userA = outreachAnalyticsApiUser([1], 1);
    $token = $userA->createToken('analytics-reader')->plainTextToken;

    $pipeline = Pipeline::create([
        'name' => 'Lead Funnel',
        'model' => Lead::class,
        'team_id' => 1,
    ]);
    $bookedStage = PipelineStage::create([
        'pipeline_id' => $pipeline->id,
        'name' => 'Call Scheduled',
        'order' => 5,
        'team_id' => 1,
    ]);

    $leadBooked = Lead::create([
        'title' => 'Numida CTO',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $bookedStage->id,
        'team_id' => 1,
    ]);

    $campA = LinkedinCampaign::create([
        'name' => 'Team A LinkedIn',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'team_id' => 1,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campA->id,
        'lead_id' => $leadBooked->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/numida-cto/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subHours(8),
        'connected_at' => now()->subHours(6),
        'replied_at' => now()->subHours(4),
        'team_id' => 1,
    ]);

    // Team B noise that must never leak
    $campB = LinkedinCampaign::create([
        'name' => 'Team B Hidden',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'team_id' => 2,
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campB->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/team-b-hidden/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subHours(5),
        'replied_at' => now()->subHours(2),
        'team_id' => 2,
    ]);

    $response = $this->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
        'X-Team-ID' => '1',
    ])->getJson('/crm/api/v2/outreach/analytics?range=30d&platform=linkedin');

    $response->assertOk()
        ->assertJsonPath('data.filters.range', '30d')
        ->assertJsonPath('data.filters.platform', 'linkedin')
        ->assertJsonPath('data.funnel.enrolled', 1)
        ->assertJsonPath('data.funnel.contacted', 1)
        ->assertJsonPath('data.funnel.replied', 1)
        ->assertJsonPath('data.funnel.meetings_booked', 1)
        ->assertJsonPath('data.rates.reply_rate_pct', 100)
        ->assertJsonPath('data.rates.booking_rate_of_contacted_pct', 100)
        ->assertJsonPath('data.rates.booking_rate_of_replied_pct', 100)
        ->assertJsonPath('data.rates.median_time_to_reply_hours', 4)
        ->assertJsonPath('data.ai_engine.reachable', true)
        ->assertJsonPath('data.ai_engine.sovereign', true)
        ->assertJsonPath('data.ai_engine.zero_leakage', true);

    expect($response->json('data.by_campaign'))->toHaveCount(1);
    expect($response->json('data.by_campaign.0.name'))->toBe('Team A LinkedIn');
});
