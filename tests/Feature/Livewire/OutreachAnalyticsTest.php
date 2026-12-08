<?php

use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\OutreachAnalytics;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachReplyDraft;
use VentureDrake\LaravelCrm\Models\Person;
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
