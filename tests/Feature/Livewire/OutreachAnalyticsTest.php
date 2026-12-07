<?php

use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\OutreachAnalytics;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;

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

test('OutreachAnalytics Livewire component renders funnel, rates, campaign breakdown, and sovereign AI pill', function () {
    $pipeline = Pipeline::create(['name' => 'Lead Funnel', 'model' => Lead::class]);
    $bookedStage = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Call Booked', 'order' => 5]);

    $lead = Lead::create([
        'title' => 'Numida CEO',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $bookedStage->id,
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'Numida Boardroom Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/numida-ceo/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subHours(6),
        'connected_at' => now()->subHours(5),
        'replied_at' => now()->subHours(2),
    ]);

    Livewire::test(OutreachAnalytics::class)
        ->assertOk()
        ->assertSee('Outreach Performance & Conversion Analytics')
        ->assertSee('Qwen3-4B Local')
        ->assertSee('Zero-Leakage')
        ->assertSee('Numida Boardroom Campaign')
        ->assertSee('100.0%')
        ->call('setRange', '7d')
        ->assertSet('range', '7d')
        ->set('platform', 'skool')
        ->assertDontSee('Numida Boardroom Campaign')
        ->call('resetFilters')
        ->assertSet('range', 'all')
        ->assertSet('platform', '')
        ->assertSee('Numida Boardroom Campaign');
});

test('OutreachAnalytics renders cleanly in compact mode for LinkedinCampaignIndex embedding', function () {
    Livewire::test(OutreachAnalytics::class, ['compact' => true])
        ->assertOk()
        ->assertSee('Conversion & Booking Performance')
        ->assertSee('Qwen3-4B Local')
        ->assertSee('Full Analytics')
        ->assertDontSee('Performance by Campaign');
});
