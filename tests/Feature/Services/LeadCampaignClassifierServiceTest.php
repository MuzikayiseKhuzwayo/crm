<?php

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Services\CandidateTriageService;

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
});

afterEach(function () {
    config()->set('laravel-crm.auto_enroll_leads_in_campaigns', false);
});

test('LeadObserver immediately classifies and enrolls new leads, never queueing fallen_off or standby leads', function () {
    $pipeline = Pipeline::create(['name' => 'Lead Pipeline', 'model' => Lead::class]);
    $coldStage = PipelineStage::create(['name' => 'Cold Prospect', 'pipeline_id' => $pipeline->id, 'order' => 1]);

    $dubstrata = LinkedinCampaign::create([
        'name' => 'Dubstrata V4 — B: Institutional Quant & ETF/Derivatives',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'template' => 'Hi']],
    ]);

    $techfusionIt = LinkedinCampaign::create([
        'name' => 'Techfusion Automata — C: Digital Transformation & IT',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'template' => 'Hi']],
    ]);

    $dentalFb = LinkedinCampaign::create([
        'name' => 'Techfusion - Dental Speed-to-Lead (Facebook)',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'dm', 'template' => 'Hi']],
    ]);

    $dentalSource = LeadSource::create(['name' => 'Techfusion - Dental Speed-to-Lead']);

    config()->set('laravel-crm.auto_enroll_leads_in_campaigns', true);

    // 1. Active cold quant lead -> Dubstrata, status = queued
    $activeQuant = Lead::create([
        'title' => 'Citadel - Senior Quantitative Researcher',
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $coldStage->id,
        'linkedin' => 'https://www.linkedin.com/in/active-quant/',
        'relay_status' => 'active',
    ]);

    $quantRec = LinkedinCampaignRecipient::where('lead_id', $activeQuant->id)->first();
    expect($quantRec)->not->toBeNull()
        ->and((int) $quantRec->linkedin_campaign_id)->toBe($dubstrata->id)
        ->and($quantRec->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($quantRec->next_action_at)->not->toBeNull();

    // 2. Fallen-off IT lead -> Techfusion IT, status = skipped (NEVER queued)
    $fallenOffIt = Lead::create([
        'title' => 'Acme Corp - Chief Technology Officer',
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $coldStage->id,
        'linkedin' => 'https://www.linkedin.com/in/fallen-off-cto/',
        'relay_status' => 'fallen_off',
    ]);

    $itRec = LinkedinCampaignRecipient::where('lead_id', $fallenOffIt->id)->first();
    expect($itRec)->not->toBeNull()
        ->and((int) $itRec->linkedin_campaign_id)->toBe($techfusionIt->id)
        ->and($itRec->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($itRec->next_action_at)->toBeNull()
        ->and($itRec->last_error_code)->toBe('fallen_off');

    // 3. Standby dental lead with no social handle -> Dental campaign, status = skipped (NEVER queued)
    $standbyDental = Lead::create([
        'title' => 'Smile Clinic - Principal Dentist',
        'lead_status_id' => 1,
        'lead_source_id' => $dentalSource->id,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $coldStage->id,
        'relay_status' => 'standby',
    ]);

    $dentalRec = LinkedinCampaignRecipient::where('lead_id', $standbyDental->id)->first();
    expect($dentalRec)->not->toBeNull()
        ->and((int) $dentalRec->linkedin_campaign_id)->toBe($dentalFb->id)
        ->and($dentalRec->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($dentalRec->next_action_at)->toBeNull()
        ->and($dentalRec->last_error_code)->toBe('relay_standby');

    // 4. Transitioning an active lead to fallen_off immediately pulls its queued recipient out of queue
    $activeQuant->update(['relay_status' => 'fallen_off']);
    $quantRec->refresh();
    expect($quantRec->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($quantRec->next_action_at)->toBeNull()
        ->and($quantRec->last_error_code)->toBe('fallen_off');
});

test('laravelcrm:assign-unassigned-leads classifies and enrolls all orphan leads without queueing fallen_off leads', function () {
    $pipeline = Pipeline::create(['name' => 'Lead Pipeline', 'model' => Lead::class]);
    $coldStage = PipelineStage::create(['name' => 'Cold Prospect', 'pipeline_id' => $pipeline->id, 'order' => 1]);

    $campaign = LinkedinCampaign::create([
        'name' => 'Techfusion Automata — D: Founders & Commercial Ops',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'template' => 'Hi']],
    ]);

    // Auto-enroll disabled during setup to simulate pre-existing orphan leads
    $fallenLead = Lead::create([
        'title' => 'Legacy Co - Commercial Director',
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $coldStage->id,
        'linkedin' => 'https://www.linkedin.com/in/legacy-fallen/',
        'relay_status' => 'fallen_off',
    ]);

    $activeLead = Lead::create([
        'title' => 'Growth Co - Managing Director',
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $coldStage->id,
        'linkedin' => 'https://www.linkedin.com/in/growth-active/',
        'relay_status' => 'active',
    ]);

    expect(LinkedinCampaignRecipient::count())->toBe(0);

    $this->artisan('laravelcrm:assign-unassigned-leads')
        ->expectsOutputToContain('queued=1, skipped(never messaged)=1, unmatched=0')
        ->assertExitCode(0);

    $fallenRec = LinkedinCampaignRecipient::where('lead_id', $fallenLead->id)->first();
    $activeRec = LinkedinCampaignRecipient::where('lead_id', $activeLead->id)->first();

    expect($fallenRec->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($fallenRec->next_action_at)->toBeNull()
        ->and((int) $fallenRec->linkedin_campaign_id)->toBe($campaign->id)
        ->and($activeRec->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($activeRec->next_action_at)->not->toBeNull();

    // Idempotent second run reports 0 unassigned
    $this->artisan('laravelcrm:assign-unassigned-leads')
        ->expectsOutputToContain('All active leads are already assigned')
        ->assertExitCode(0);
});

test('CandidateTriageService and LeadCampaignClassifierService never persist or queue synthetic name:/thread: pseudo-handles', function () {
    $pipeline = Pipeline::create(['name' => 'Lead Pipeline', 'model' => Lead::class]);
    $coldStage = PipelineStage::create(['name' => 'Cold Prospect', 'pipeline_id' => $pipeline->id, 'order' => 1]);

    $campaign = LinkedinCampaign::create([
        'name' => 'Techfusion - Creators & Skool (LinkedIn)',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'template' => 'Hi']],
    ]);

    config()->set('laravel-crm.auto_enroll_leads_in_campaigns', true);

    $candidate = OutreachContactCandidate::create([
        'external_id' => Uuid::uuid4()->toString(),
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'normalized_handle' => 'name:kudzi-chivige',
        'display_name' => 'Kudzi Chivige',
        'profile_url' => null,
        'discovery_source' => 'inbox_thread',
        'status' => 'pending',
    ]);

    $result = app(CandidateTriageService::class)->promoteToLead($candidate);

    expect($result['person']->linkedin)->toBeNull()
        ->and($result['lead']->linkedin)->toBeNull();

    $promotedRec = LinkedinCampaignRecipient::where('lead_id', $result['lead']->id)->first();
    expect($promotedRec)->not->toBeNull()
        ->and((int) $promotedRec->linkedin_campaign_id)->toBe($campaign->id)
        ->and($promotedRec->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($promotedRec->last_error_code)->toBe('missing_profile_url')
        ->and($promotedRec->next_action_at)->toBeNull()
        ->and($promotedRec->linkedin_url)->toBe('')
        ->and($promotedRec->profile_url)->toBeNull();

    // Direct Lead creation with a synthetic pseudo-handle is also never queued
    $syntheticLead = Lead::create([
        'title' => 'Synthetic Lead',
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $coldStage->id,
        'linkedin' => 'name:mohamed-talaat',
        'relay_status' => 'active',
    ]);

    $syntheticRec = LinkedinCampaignRecipient::where('lead_id', $syntheticLead->id)->first();
    expect($syntheticRec)->not->toBeNull()
        ->and($syntheticRec->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($syntheticRec->last_error_code)->toBe('missing_profile_url')
        ->and($syntheticRec->next_action_at)->toBeNull();
});
