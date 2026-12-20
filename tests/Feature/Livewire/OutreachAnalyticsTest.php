<?php

use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\OutreachAnalytics;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\OutreachReplyTriageService;

beforeEach(function () {
    app(OutreachLlmClient::class)->clearProviderOverride();
    app(OutreachReplyTriageService::class)->clearAutonomyModeOverride();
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

test('OutreachAnalytics Livewire component renders funnel, rates, campaign breakdown, and abstracts AI model details', function () {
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
        ->assertDontSee('Qwen3-4B')
        ->assertDontSee('Internal AI')
        ->assertDontSee('Gemini')
        ->assertDontSee('Zero-Leakage')
        ->assertSee('Numida Boardroom Campaign')
        ->assertSee('100.0%')
        ->call('setRange', '7d')
        ->assertSet('range', '7d')
        ->set('search', 'Nonexistent')
        ->assertDontSee('Numida Boardroom Campaign')
        ->set('search', 'Numida')
        ->assertSee('Numida Boardroom Campaign')
        ->set('platform', 'skool')
        ->assertDontSee('Numida Boardroom Campaign')
        ->call('resetFilters')
        ->assertSet('range', 'all')
        ->assertSet('platform', '')
        ->assertSet('search', '')
        ->assertSee('Numida Boardroom Campaign');
});

test('OutreachAnalytics renders cleanly in compact mode with search, filters, collapsible funnel, and no AI model details', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Executive Pipeline Wave',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/exec-wave-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subHours(4),
        'connected_at' => now()->subHours(3),
        'replied_at' => now()->subHour(),
    ]);

    Livewire::test(OutreachAnalytics::class, ['compact' => true])
        ->assertOk()
        ->assertSee('Conversion & Booking Performance')
        ->assertDontSee('Qwen3-4B')
        ->assertDontSee('Internal AI')
        ->assertDontSee('Gemini')
        ->assertDontSee('Zero-Leakage')
        ->assertSee('Full Analytics')
        ->assertSee('Funnel')
        ->assertDontSee('End-to-End Conversion Funnel')
        ->assertDontSee('Performance by Campaign')
        ->call('toggleFunnel')
        ->assertSet('showFunnel', true)
        ->assertSee('End-to-End Conversion Funnel')
        ->assertSee('Hide Funnel')
        ->set('search', 'Executive')
        ->assertSee('100.0%')
        ->set('search', 'OtherCampaign')
        ->assertSee('0.0%')
        ->call('resetFilters')
        ->assertSet('search', '')
        ->assertSee('100.0%');
});

test('OutreachAnalytics renders Graduated Autonomy progress and supports approve, edit-approve, escalate, and discard actions', function () {
    $this->actingAsUserWithPermissions(['view crm linkedin-campaigns', 'edit crm linkedin-campaigns']);

    $person = Person::create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);
    $lead = Lead::create([
        'title' => 'Acme Fintech - Head of Ops',
        'person_id' => $person->id,
        'lead_status_id' => 1,
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'Fintech Sovereign AI',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/kofi-mensah/',
        'profile_url' => 'https://www.linkedin.com/in/kofi-mensah/',
        'normalized_handle' => 'kofi-mensah',
        'normalized_linkedin_slug' => 'kofi-mensah',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'replied_at' => now(),
    ]);

    $draftApprove = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'inbound_message_hash' => hash('sha256', 'livewire-approve'),
        'inbound_text' => 'Interested! Send over a booking link.',
        'intent' => OutreachReplyDraft::INTENT_INTERESTED,
        'confidence' => 0.96,
        'draft_text' => 'Great Kofi — grab a 15-min slot here: https://cal.com/techfusion/15min',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    $draftEdit = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'inbound_message_hash' => hash('sha256', 'livewire-edit'),
        'inbound_text' => 'Does it deploy on our own cloud?',
        'intent' => OutreachReplyDraft::INTENT_QUESTION,
        'confidence' => 0.91,
        'draft_text' => 'Yes, deploys on your VPC.',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    $draftEscalate = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'inbound_message_hash' => hash('sha256', 'livewire-escalate'),
        'inbound_text' => 'We need custom enterprise SLA terms.',
        'intent' => OutreachReplyDraft::INTENT_QUESTION,
        'confidence' => 0.89,
        'draft_text' => 'Happy to loop in our founder.',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    $draftDiscard = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'inbound_message_hash' => hash('sha256', 'livewire-discard'),
        'inbound_text' => 'Thanks, out of office until Friday.',
        'intent' => OutreachReplyDraft::INTENT_OOO,
        'confidence' => 0.93,
        'draft_text' => 'Enjoy your time off!',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    Livewire::test(OutreachAnalytics::class)
        ->assertOk()
        ->assertSee('Graduated Autonomy & Reply Queue')
        ->assertSee('95.0%')
        ->assertSee('Interested! Send over a booking link.')
        ->call('approveReplyDraft', $draftApprove->id)
        ->set("draftEdits.{$draftEdit->id}", 'Yes Kofi — runs 100% on your own AWS/GCP VPC.')
        ->call('approveReplyDraft', $draftEdit->id)
        ->call('escalateReplyDraft', $draftEscalate->id)
        ->call('discardReplyDraft', $draftDiscard->id);

    expect($draftApprove->fresh()->status)->toBe(OutreachReplyDraft::STATUS_APPROVED)
        ->and($draftEdit->fresh()->status)->toBe(OutreachReplyDraft::STATUS_EDITED_APPROVED)
        ->and($draftEdit->fresh()->draft_text)->toBe('Yes Kofi — runs 100% on your own AWS/GCP VPC.')
        ->and($draftEscalate->fresh()->status)->toBe(OutreachReplyDraft::STATUS_ESCALATED)
        ->and($draftDiscard->fresh()->status)->toBe(OutreachReplyDraft::STATUS_DISCARDED);
});

test('OutreachAnalytics builds daily trend, campaign comparison, step attribution charts and filters by campaign status', function () {
    $activeCampaign = LinkedinCampaign::create([
        'name' => 'Active Ops Wave',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $pausedCampaign = LinkedinCampaign::create([
        'name' => 'Paused Quant Wave',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_PAUSED,
    ]);

    $r1 = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $activeCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/active-lead-1/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'connect_sent_at' => now()->subDays(2),
        'connected_at' => now()->subDay(),
        'last_dm_sent_at' => now()->subHours(8),
        'replied_at' => now()->subHours(2),
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $pausedCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/paused-lead-1/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'connect_sent_at' => now()->subDays(3),
    ]);

    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $activeCampaign->id,
        'linkedin_campaign_recipient_id' => $r1->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'step' => 1,
        'occurred_at' => now()->subDays(2),
    ]);
    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $activeCampaign->id,
        'linkedin_campaign_recipient_id' => $r1->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'action' => LinkedinOutreachEvent::ACTION_ACCEPTED,
        'step' => 1,
        'occurred_at' => now()->subDay(),
    ]);
    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $activeCampaign->id,
        'linkedin_campaign_recipient_id' => $r1->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'step' => 2,
        'occurred_at' => now()->subHours(8),
    ]);
    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $activeCampaign->id,
        'linkedin_campaign_recipient_id' => $r1->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
        'step' => 2,
        'occurred_at' => now()->subHours(2),
    ]);

    $component = Livewire::test(OutreachAnalytics::class)
        ->assertOk()
        ->assertSee('Daily Outreach Trend')
        ->assertSee('Campaign Conversion Comparison')
        ->assertSee('Sequence Step Attribution')
        ->assertSee('Active Ops Wave')
        ->assertSee('Paused Quant Wave');

    expect($component->get('dailyTrendChart.type'))->toBe('line')
        ->and(array_sum($component->get('dailyTrendChart.data.datasets.0.data')))->toBe(1)
        ->and(array_sum($component->get('dailyTrendChart.data.datasets.3.data')))->toBe(1)
        ->and($component->get('campaignComparisonChart.options.indexAxis'))->toBe('y')
        ->and($component->get('campaignComparisonChart.data.labels'))->toContain('Active Ops Wave')
        ->and($component->get('stepAttributionChart.data.labels'))->toBe(['Step 1 (Connect)', 'Step 2'])
        ->and($component->get('stepAttributionChart.data.datasets.1.data'))->toBe([0, 1]);

    $component
        ->call('setCampaignStatus', LinkedinCampaign::STATUS_ACTIVE)
        ->assertSet('campaignStatus', LinkedinCampaign::STATUS_ACTIVE)
        ->assertSee('Active Ops Wave')
        ->assertDontSee('Paused Quant Wave')
        ->call('resetFilters')
        ->assertSet('campaignStatus', '')
        ->assertSee('Paused Quant Wave');
});

test('OutreachAnalytics enforces authorization on setAutonomyMode, enforces 95% unlock gate, and rejects empty drafts', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Guardrail Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/guardrail-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'replied_at' => now(),
    ]);

    $pendingDraft = OutreachReplyDraft::create([
        'recipient_id' => $recipient->id,
        'campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'inbound_message_hash' => hash('sha256', 'empty-draft-check'),
        'inbound_text' => 'Tell me more.',
        'intent' => OutreachReplyDraft::INTENT_QUESTION,
        'confidence' => 0.92,
        'draft_text' => 'Happy to share details.',
        'status' => OutreachReplyDraft::STATUS_PENDING_HITL,
    ]);

    // View-only user cannot switch autonomy mode.
    $this->actingAsUserWithPermissions(['view crm linkedin-campaigns']);

    Livewire::test(OutreachAnalytics::class)
        ->call('setAutonomyMode', OutreachReplyTriageService::MODE_AUTONOMOUS)
        ->assertForbidden();

    // User with edit permission cannot unlock autonomous below 95%, and cannot approve empty draft.
    $this->actingAsUserWithPermissions(['view crm linkedin-campaigns', 'edit crm linkedin-campaigns']);

    Livewire::test(OutreachAnalytics::class)
        ->call('setAutonomyMode', OutreachReplyTriageService::MODE_AUTONOMOUS)
        ->assertOk()
        ->set("draftEdits.{$pendingDraft->id}", '   ')
        ->call('approveReplyDraft', $pendingDraft->id)
        ->assertHasErrors("draftEdits.{$pendingDraft->id}");

    expect(app(OutreachReplyTriageService::class)->autonomyMode())->toBe(OutreachReplyTriageService::MODE_HITL)
        ->and($pendingDraft->fresh()->status)->toBe(OutreachReplyDraft::STATUS_PENDING_HITL);

    // Approve pending draft cleanly so unedited approval reaches 100% (>= 95%), unlocking autonomous mode toggle.
    Livewire::test(OutreachAnalytics::class)
        ->set("draftEdits.{$pendingDraft->id}", 'Happy to share details.')
        ->call('approveReplyDraft', $pendingDraft->id)
        ->assertHasNoErrors()
        ->call('setAutonomyMode', OutreachReplyTriageService::MODE_AUTONOMOUS)
        ->assertOk();

    expect(app(OutreachReplyTriageService::class)->autonomyMode())->toBe(OutreachReplyTriageService::MODE_AUTONOMOUS);

    Livewire::test(OutreachAnalytics::class)
        ->call('setAutonomyMode', OutreachReplyTriageService::MODE_HITL)
        ->assertOk();

    expect(app(OutreachReplyTriageService::class)->autonomyMode())->toBe(OutreachReplyTriageService::MODE_HITL);
});
