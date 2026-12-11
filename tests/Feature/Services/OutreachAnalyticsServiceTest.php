<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Services\OutreachAnalyticsService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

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

function createAnalyticsPipelineStages(?int $teamId = null): array
{
    $pipeline = Pipeline::create([
        'name' => 'Lead Sales Funnel',
        'model' => Lead::class,
        'team_id' => $teamId,
    ]);

    return [
        'cold' => PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Cold Prospect', 'order' => 1, 'team_id' => $teamId]),
        'engaged' => PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Engaged / Qualified', 'order' => 4, 'team_id' => $teamId]),
        'booked' => PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Call Scheduled', 'order' => 5, 'team_id' => $teamId]),
        'lost' => PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Closed Lost', 'order' => 8, 'team_id' => $teamId]),
    ];
}

test('handles zero-division edge cases cleanly when no outreach records exist', function () {
    $service = app(OutreachAnalyticsService::class);
    $result = $service->summary();

    expect($result['funnel'])->toBe([
        'enrolled' => 0,
        'contacted' => 0,
        'connected_or_opened' => 0,
        'replied' => 0,
        'positive_or_qualified' => 0,
        'meetings_booked' => 0,
    ]);

    expect($result['rates']['contact_rate_pct'])->toBe(0.0);
    expect($result['rates']['connection_or_open_rate_pct'])->toBe(0.0);
    expect($result['rates']['reply_rate_pct'])->toBe(0.0);
    expect($result['rates']['positive_reply_rate_pct'])->toBe(0.0);
    expect($result['rates']['booking_rate_of_contacted_pct'])->toBe(0.0);
    expect($result['rates']['booking_rate_of_replied_pct'])->toBe(0.0);
    expect($result['rates']['median_time_to_reply_hours'])->toBeNull();
    expect($result['rates']['median_time_to_reply_label'])->toBe('—');
    expect($result['by_campaign'])->toBe([]);
    expect(array_column($result['by_platform'], 'platform'))->toBe([
        'linkedin', 'skool', 'x', 'instagram', 'facebook', 'email',
    ]);
    expect($result['ai_engine']['reachable'])->toBeTrue();
    expect($result['ai_engine']['sovereign'])->toBeTrue();
    expect($result['ai_engine']['zero_leakage'])->toBeTrue();
    expect($result['ai_engine']['display_name'])->toBe('Qwen3-4B Local');
});

test('computes funnel totals, conversion rates, booking rates, and median time-to-reply from real recipient and lead fixtures', function () {
    $stages = createAnalyticsPipelineStages();
    $now = now();

    $campaign = LinkedinCampaign::create([
        'name' => 'Numida Executive LinkedIn',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    // 1. Queued (not contacted)
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/queued-1/',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    // 2. Contacted only (connect_sent)
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/sent-2/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'connect_sent_at' => $now->copy()->subHours(20),
    ]);

    // 3. Connected + replied negatively (Closed Lost -> NOT positive, NOT booked). Reply in 2h.
    $lostLead = Lead::create([
        'title' => 'Lost Co',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $stages['lost']->id,
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lostLead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/lost-3/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => $now->copy()->subHours(12),
        'connected_at' => $now->copy()->subHours(11),
        'replied_at' => $now->copy()->subHours(10),
    ]);

    // 4. Connected + replied positively (AI-qualified). Reply in 6h.
    $engagedLead = Lead::create([
        'title' => 'Engaged Co',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $stages['engaged']->id,
        'conversation_intelligence' => [
            'version' => 2,
            'sentiment' => 'positive',
            'sentiment_trajectory' => 'warming',
            'offer_interest' => 'explicit',
            'affordability_fit' => 'high',
            'qualified_for_offer' => true,
        ],
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $engagedLead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/engaged-4/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => $now->copy()->subHours(10),
        'connected_at' => $now->copy()->subHours(8),
        'replied_at' => $now->copy()->subHours(4),
    ]);

    // 5. Connected + replied + Meeting Booked (Call Scheduled). Reply in 10h.
    $bookedLead = Lead::create([
        'title' => 'Booked Co',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $stages['booked']->id,
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $bookedLead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/booked-5/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => $now->copy()->subHours(14),
        'connected_at' => $now->copy()->subHours(10),
        'replied_at' => $now->copy()->subHours(4),
    ]);

    $result = app(OutreachAnalyticsService::class)->summary();

    // Enrolled: 5, Contacted: 4, Connected: 3, Replied: 3, Positive: 2, Booked: 1
    expect($result['funnel'])->toBe([
        'enrolled' => 5,
        'contacted' => 4,
        'connected_or_opened' => 3,
        'replied' => 3,
        'positive_or_qualified' => 2,
        'meetings_booked' => 1,
    ]);

    expect($result['rates']['contact_rate_pct'])->toBe(80.0);
    expect($result['rates']['connection_or_open_rate_pct'])->toBe(75.0);
    expect($result['rates']['reply_rate_pct'])->toBe(75.0);
    expect($result['rates']['positive_reply_rate_pct'])->toBe(66.7);
    expect($result['rates']['booking_rate_of_contacted_pct'])->toBe(25.0);
    expect($result['rates']['booking_rate_of_replied_pct'])->toBe(33.3);
    // Reply durations: [2.0h, 6.0h, 10.0h] -> median 6.0h
    expect($result['rates']['median_time_to_reply_hours'])->toBe(6.0);
    expect($result['rates']['median_time_to_reply_label'])->toBe('6.0h');
    expect($result['by_campaign'])->toHaveCount(1);
    expect($result['by_campaign'][0]['name'])->toBe('Numida Executive LinkedIn');
});

test('filters accurately by platform, campaign, and date range including email campaigns', function () {
    $now = now();

    $liCampaign = LinkedinCampaign::create([
        'name' => 'LinkedIn Q4',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $skoolCampaign = LinkedinCampaign::create([
        'name' => 'Skool Founders',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $emailCampaign = EmailCampaign::create([
        'name' => 'Outbound Email Wave 1',
        'subject' => 'Quick question',
        'status' => 'sent',
    ]);

    // Recent LinkedIn recipient (2 days ago)
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $liCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/recent-li/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => $now->copy()->subDays(2),
        'replied_at' => $now->copy()->subDay(),
    ]);

    // Old Skool recipient (45 days ago)
    $oldSkool = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $skoolCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'profile_url' => 'https://www.skool.com/@old-founder',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'connect_sent_at' => $now->copy()->subDays(45),
    ]);
    LinkedinCampaignRecipient::withoutEvents(function () use ($oldSkool, $now) {
        $oldSkool->timestamps = false;
        $oldSkool->created_at = $now->copy()->subDays(45);
        $oldSkool->updated_at = $now->copy()->subDays(45);
        $oldSkool->save();
    });

    // Recent Email recipient (sent & opened)
    EmailCampaignRecipient::create([
        'email_campaign_id' => $emailCampaign->id,
        'email_address' => 'ceo@numida.example.com',
        'status' => 'sent',
        'sent_at' => $now->copy()->subDays(3),
        'first_opened_at' => $now->copy()->subDays(2),
    ]);

    $service = app(OutreachAnalyticsService::class);

    // Filter by platform = skool
    $skoolOnly = $service->summary(['platform' => 'skool', 'range' => 'all']);
    expect($skoolOnly['funnel']['enrolled'])->toBe(1);
    expect($skoolOnly['funnel']['contacted'])->toBe(1);
    expect($skoolOnly['funnel']['replied'])->toBe(0);
    expect($skoolOnly['by_platform'])->toHaveCount(1);
    expect($skoolOnly['by_platform'][0]['platform'])->toBe('skool');

    // Filter by platform = email
    $emailOnly = $service->summary(['platform' => 'email', 'range' => 'all']);
    expect($emailOnly['funnel']['enrolled'])->toBe(1);
    expect($emailOnly['funnel']['contacted'])->toBe(1);
    expect($emailOnly['funnel']['connected_or_opened'])->toBe(1);
    expect($emailOnly['rates']['connection_or_open_rate_pct'])->toBe(100.0);

    // Filter by range = 7d (excludes 45-day-old Skool recipient, includes LinkedIn + Email)
    $last7d = $service->summary(['range' => '7d']);
    expect($last7d['funnel']['enrolled'])->toBe(2);
    expect($last7d['funnel']['replied'])->toBe(1);

    // Filter by specific campaign external_id
    $byCampaign = $service->summary(['campaign_id' => $liCampaign->external_id]);
    expect($byCampaign['funnel']['enrolled'])->toBe(1);
    expect($byCampaign['by_campaign'])->toHaveCount(1);
    expect($byCampaign['by_campaign'][0]['name'])->toBe('LinkedIn Q4');
});

test('enforces strict team isolation across social and email outreach analytics', function () {
    config()->set('laravel-crm.teams', true);

    $userA = User::create([
        'name' => 'Team A Operator',
        'email' => 'team-a-analytics-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
        'crm_access' => true,
        'current_team_id' => 1,
        'team_ids' => json_encode([1]),
    ]);

    // Seed Team 1 and Team 2 campaigns
    $campA = LinkedinCampaign::create([
        'name' => 'Team A Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'team_id' => 1,
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campA->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/team-a-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subHours(5),
        'replied_at' => now()->subHours(2),
        'team_id' => 1,
    ]);

    $campB = LinkedinCampaign::create([
        'name' => 'Team B Secret Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'team_id' => 2,
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campB->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/team-b-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subHours(5),
        'replied_at' => now()->subHours(1),
        'team_id' => 2,
    ]);

    $emailB = EmailCampaign::create([
        'name' => 'Team B Email',
        'subject' => 'Secret',
        'status' => 'sent',
        'team_id' => 2,
    ]);
    EmailCampaignRecipient::create([
        'email_campaign_id' => $emailB->id,
        'email_address' => 'secret@teamb.example.com',
        'status' => 'sent',
        'sent_at' => now()->subHour(),
    ]);

    $this->actingAs($userA);

    $result = app(OutreachAnalyticsService::class)->summary();

    expect($result['funnel']['enrolled'])->toBe(1);
    expect($result['funnel']['replied'])->toBe(1);
    expect($result['by_campaign'])->toHaveCount(1);
    expect($result['by_campaign'][0]['name'])->toBe('Team A Campaign');
});

test('never inflates positive_or_qualified above replied or counts polite passes and non-replied Engaged leads as qualified', function () {
    $stages = createAnalyticsPipelineStages();
    $campaign = LinkedinCampaign::create([
        'name' => 'Strict Qualification Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'dm', 'template' => 'Hi']],
    ]);

    // 1. Non-replied fallen_off lead sitting in Engaged / Qualified -> must NOT be counted as positive_or_qualified
    $nonRepliedEngaged = Lead::create([
        'title' => 'Fallen Off Co',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $stages['engaged']->id,
        'relay_status' => 'fallen_off',
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $nonRepliedEngaged->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/fallen-off-1/',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'connect_sent_at' => now()->subDays(2),
        'connected_at' => now()->subDay(),
        'replied_at' => null,
    ]);

    // 2. Replied politely with relay_status=engaged + AI polite_pass -> must NOT be counted as positive_or_qualified
    $politeLead = Lead::create([
        'title' => 'Polite Pass Co',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $stages['engaged']->id,
        'relay_status' => 'engaged',
        'conversation_intelligence' => [
            'version' => 2,
            'sentiment' => 'polite_pass',
            'sentiment_trajectory' => 'initial',
            'offer_interest' => 'polite_only',
            'affordability_fit' => 'medium',
            'qualified_for_offer' => false,
        ],
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $politeLead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/polite-2/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subDays(2),
        'connected_at' => now()->subDay(),
        'replied_at' => now()->subHours(5),
    ]);

    // 3. Replied + AI qualified_for_offer=true -> MUST be counted as positive_or_qualified
    $trueBuyerLead = Lead::create([
        'title' => 'True Buyer Co',
        'lead_status_id' => 1,
        'pipeline_stage_id' => $stages['engaged']->id,
        'relay_status' => 'engaged',
        'conversation_intelligence' => [
            'version' => 2,
            'sentiment' => 'positive',
            'sentiment_trajectory' => 'warming',
            'offer_interest' => 'explicit',
            'affordability_fit' => 'high',
            'qualified_for_offer' => true,
        ],
    ]);
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $trueBuyerLead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/true-buyer-3/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subDays(2),
        'connected_at' => now()->subDay(),
        'replied_at' => now()->subHours(2),
    ]);

    $result = app(OutreachAnalyticsService::class)->summary(['include_ai_health' => false, 'include_charts' => false]);

    expect($result['funnel']['replied'])->toBe(2)
        ->and($result['funnel']['positive_or_qualified'])->toBe(1)
        ->and($result['rates']['positive_reply_rate_pct'])->toBe(50.0);
});
