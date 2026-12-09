<?php

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\EmailCampaigns\EmailCampaignCreate;
use VentureDrake\LaravelCrm\Livewire\EmailCampaigns\EmailCampaignEdit;
use VentureDrake\LaravelCrm\Livewire\EmailCampaigns\EmailCampaignIndex;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Services\EmailCampaignService;

test('email campaign index displays 4-card telemetry strip, header actions, and circuit breaker alert', function () {
    $this->actingAsUserWithPermissions(['view crm email-campaigns', 'create crm email-campaigns']);

    // Mailbox 1: active, warmup day 3 (start 10 + 2*5 = 20 effective limit, sent 7 today)
    EmailAccount::create([
        'name' => 'Primary Outreach',
        'from_email' => 'sales@acme.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_test_1'],
        'daily_limit' => 100,
        'sent_today' => 7,
        'sent_today_date' => now()->toDateString(),
        'warmup_enabled' => true,
        'warmup_started_at' => now()->subDays(2),
        'warmup_start_limit' => 10,
        'warmup_daily_increment' => 5,
        'warmup_max_limit' => 50,
        'is_active' => true,
        'circuit_broken' => false,
    ]);

    // Mailbox 2: active, no warmup (daily_limit 40, sent 11 today)
    EmailAccount::create([
        'name' => 'Secondary Outreach',
        'from_email' => 'hello@globex.test',
        'driver' => 'smtp',
        'credentials' => ['host' => 'smtp.globex.test', 'port' => 587],
        'daily_limit' => 40,
        'sent_today' => 11,
        'sent_today_date' => now()->toDateString(),
        'warmup_enabled' => false,
        'is_active' => true,
        'circuit_broken' => false,
    ]);

    // Mailbox 3: circuit broken (excluded from active count & quota, triggers alert banner)
    EmailAccount::create([
        'name' => 'Tripped Mailbox',
        'from_email' => 'bounce@bad.test',
        'driver' => 'smtp',
        'credentials' => ['host' => 'smtp.bad.test', 'port' => 587],
        'daily_limit' => 50,
        'sent_today' => 5,
        'sent_today_date' => now()->toDateString(),
        'is_active' => true,
        'circuit_broken' => true,
        'circuit_broken_reason' => '535 5.7.8 Authentication failed',
        'circuit_broken_at' => now()->subMinutes(15),
    ]);

    // Domain health records: scores 90 and 78 => avg 84 (Healthy / badge-success)
    EmailDomainHealth::create([
        'domain' => 'acme.test',
        'score' => 90,
        'status' => EmailDomainHealth::STATUS_HEALTHY,
        'checked_at' => now(),
    ]);
    EmailDomainHealth::create([
        'domain' => 'globex.test',
        'score' => 78,
        'status' => EmailDomainHealth::STATUS_WARNING,
        'checked_at' => now(),
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Q4 Newsletter',
        'subject' => 'Q4 Updates',
        'body' => '<p>Hello</p>',
        'status' => 'sent',
        'total_recipients' => 4,
    ]);

    $person = Person::create(['first_name' => 'Alice', 'last_name' => 'Smith']);

    // 3 recipients sent within 30 days: 2 opened, 1 clicked => 66.7% open, 33.3% click
    EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'person_id' => $person->id,
        'address' => 'a@example.com',
        'status' => 'sent',
        'sent_at' => now()->subDays(2),
        'first_opened_at' => now()->subDays(2),
        'opens_count' => 1,
        'first_clicked_at' => now()->subDays(2),
        'clicks_count' => 1,
    ]);
    EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'person_id' => $person->id,
        'address' => 'b@example.com',
        'status' => 'sent',
        'sent_at' => now()->subDays(5),
        'first_opened_at' => now()->subDays(4),
        'opens_count' => 2,
    ]);
    EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'person_id' => $person->id,
        'address' => 'c@example.com',
        'status' => 'sent',
        'sent_at' => now()->subDays(10),
    ]);
    // 1 recipient sent 45 days ago (excluded from 30-day window)
    EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'person_id' => $person->id,
        'address' => 'old@example.com',
        'status' => 'sent',
        'sent_at' => now()->subDays(45),
        'first_opened_at' => now()->subDays(45),
        'opens_count' => 1,
    ]);

    Livewire::test(EmailCampaignIndex::class)
        ->assertViewHas('telemetry', function (array $telemetry) {
            return $telemetry['total_mailboxes'] === 3
                && $telemetry['active_mailboxes'] === 2
                && $telemetry['circuit_broken_count'] === 1
                && $telemetry['circuit_broken_reason'] === '535 5.7.8 Authentication failed'
                && $telemetry['avg_domain_health_score'] === 84
                && $telemetry['checked_domains_count'] === 2
                && $telemetry['domain_health_label'] === 'Healthy'
                && $telemetry['sent_today'] === 18
                && $telemetry['effective_daily_limit'] === 60
                && $telemetry['sent_30d'] === 3
                && $telemetry['open_rate_30d'] === 66.7
                && $telemetry['click_rate_30d'] === 33.3;
        })
        ->assertSee('Mailboxes & Health')
        ->assertSee(route('laravel-crm.email-accounts.index'))
        ->assertSee(route('laravel-crm.email-templates.index'))
        ->assertSee(route('laravel-crm.email-campaigns.create'))
        ->assertSee('18 / 60')
        ->assertSee('66.7% / 33.3%')
        ->assertSee('Circuit Breaker Tripped')
        ->assertSee('535 5.7.8 Authentication failed')
        ->assertDontSee('No sending mailboxes are connected yet');
});

test('email campaign index shows info banner when no mailboxes are connected', function () {
    $this->actingAsUserWithPermissions(['view crm email-campaigns']);

    Livewire::test(EmailCampaignIndex::class)
        ->assertViewHas('telemetry', function (array $telemetry) {
            return $telemetry['total_mailboxes'] === 0
                && $telemetry['active_mailboxes'] === 0
                && $telemetry['avg_domain_health_score'] === null
                && $telemetry['sent_today'] === 0
                && $telemetry['effective_daily_limit'] === 0;
        })
        ->assertSee('No sending mailboxes are connected yet')
        ->assertSee('Connect Mailbox')
        ->assertDontSee('Circuit Breaker Tripped');
});

test('email campaign service materialises recipients with label, lead source, pipeline stage, organization, and combined filters', function () {
    $vipLabel = Label::create(['external_id' => Str::uuid()->toString(), 'name' => 'VIP', 'hex' => 'ff0000']);
    $coldLabel = Label::create(['external_id' => Str::uuid()->toString(), 'name' => 'Cold', 'hex' => '0000ff']);

    $linkedinSource = LeadSource::create(['external_id' => Str::uuid()->toString(), 'name' => 'LinkedIn']);
    $referralSource = LeadSource::create(['external_id' => Str::uuid()->toString(), 'name' => 'Referral']);

    $pipeline = Pipeline::create(['name' => 'Sales', 'model' => Lead::class]);
    $qualifiedStage = PipelineStage::create(['name' => 'Qualified', 'pipeline_id' => $pipeline->id, 'order' => 1]);
    $proposalStage = PipelineStage::create(['name' => 'Proposal', 'pipeline_id' => $pipeline->id, 'order' => 2]);

    $acmeOrg = Organization::create(['name' => 'Acme Corp']);
    $globexOrg = Organization::create(['name' => 'Globex Inc']);

    // Person 1: VIP + Acme + LinkedIn + Qualified lead stage (subscribed)
    $p1 = Person::create(['first_name' => 'Alice', 'organization_id' => $acmeOrg->id]);
    $p1->labels()->attach($vipLabel->id);
    Lead::create([
        'title' => 'Acme Lead',
        'person_id' => $p1->id,
        'organization_id' => $acmeOrg->id,
        'lead_source_id' => $linkedinSource->id,
        'pipeline_stage_id' => $qualifiedStage->id,
    ]);
    Email::create(['address' => 'alice@acme.test', 'emailable_type' => Person::class, 'emailable_id' => $p1->id, 'subscribed' => true]);

    // Person 2: VIP + Globex + Referral + Proposal deal stage (subscribed)
    $p2 = Person::create(['first_name' => 'Bob', 'organization_id' => $globexOrg->id]);
    $p2->labels()->attach($vipLabel->id);
    Lead::create([
        'title' => 'Globex Lead',
        'person_id' => $p2->id,
        'organization_id' => $globexOrg->id,
        'lead_source_id' => $referralSource->id,
    ]);
    Deal::create([
        'title' => 'Globex Deal',
        'person_id' => $p2->id,
        'organization_id' => $globexOrg->id,
        'pipeline_stage_id' => $proposalStage->id,
    ]);
    Email::create(['address' => 'bob@globex.test', 'emailable_type' => Person::class, 'emailable_id' => $p2->id, 'subscribed' => true]);

    // Person 3: Cold + Acme + LinkedIn + Qualified stage (unsubscribed — must always be excluded)
    $p3 = Person::create(['first_name' => 'Charlie', 'organization_id' => $acmeOrg->id]);
    $p3->labels()->attach($coldLabel->id);
    Lead::create([
        'title' => 'Charlie Lead',
        'person_id' => $p3->id,
        'organization_id' => $acmeOrg->id,
        'lead_source_id' => $linkedinSource->id,
        'pipeline_stage_id' => $qualifiedStage->id,
    ]);
    Email::create(['address' => 'charlie@acme.test', 'emailable_type' => Person::class, 'emailable_id' => $p3->id, 'subscribed' => false]);

    // Person 4: Cold + Globex + LinkedIn + Proposal lead stage (subscribed)
    $p4 = Person::create(['first_name' => 'Dana', 'organization_id' => $globexOrg->id]);
    $p4->labels()->attach($coldLabel->id);
    Lead::create([
        'title' => 'Dana Lead',
        'person_id' => $p4->id,
        'organization_id' => $globexOrg->id,
        'lead_source_id' => $linkedinSource->id,
        'pipeline_stage_id' => $proposalStage->id,
    ]);
    Email::create(['address' => 'dana@globex.test', 'emailable_type' => Person::class, 'emailable_id' => $p4->id, 'subscribed' => true]);

    $service = app(EmailCampaignService::class);

    // 1. Default all subscribed (p1, p2, p4)
    $allCampaign = $service->create(['name' => 'All', 'subject' => 'Hi', 'body' => '<p>Hi</p>']);
    expect($service->countMatchingRecipients(null))->toBe(3);
    expect($service->materialiseRecipients($allCampaign))->toBe(3);

    // 2. Filter by VIP label (p1, p2)
    $labelCampaign = $service->create([
        'name' => 'VIP Only',
        'subject' => 'VIP',
        'body' => '<p>VIP</p>',
        'audience_filters' => ['mode' => 'filtered', 'label_ids' => [$vipLabel->id]],
    ]);
    expect($service->countMatchingRecipients($labelCampaign->audience_filters))->toBe(2);
    expect($service->materialiseRecipients($labelCampaign))->toBe(2);
    expect($labelCampaign->recipients()->pluck('person_id')->sort()->values()->all())
        ->toBe([$p1->id, $p2->id]);

    // 3. Filter by LinkedIn lead source (p1, p4 — p3 unsubscribed)
    $sourceCampaign = $service->create([
        'name' => 'LinkedIn Leads',
        'subject' => 'LinkedIn',
        'body' => '<p>LinkedIn</p>',
        'audience_filters' => ['mode' => 'filtered', 'lead_source_ids' => [$linkedinSource->id]],
    ]);
    expect($service->materialiseRecipients($sourceCampaign))->toBe(2);
    expect($sourceCampaign->recipients()->pluck('person_id')->sort()->values()->all())
        ->toBe([$p1->id, $p4->id]);

    // 4. Filter by Proposal pipeline stage (p2 via Deal, p4 via Lead)
    $stageCampaign = $service->create([
        'name' => 'Proposal Stage',
        'subject' => 'Proposal',
        'body' => '<p>Proposal</p>',
        'audience_filters' => ['mode' => 'filtered', 'pipeline_stage_ids' => [$proposalStage->id]],
    ]);
    expect($service->countMatchingRecipients($stageCampaign->audience_filters))->toBe(2);
    expect($service->materialiseRecipients($stageCampaign))->toBe(2);
    expect($stageCampaign->recipients()->pluck('person_id')->sort()->values()->all())
        ->toBe([$p2->id, $p4->id]);

    // 5. Filter by Globex organization (p2, p4)
    $orgCampaign = $service->create([
        'name' => 'Globex Org',
        'subject' => 'Globex',
        'body' => '<p>Globex</p>',
        'audience_filters' => ['mode' => 'filtered', 'organization_ids' => [$globexOrg->id]],
    ]);
    expect($service->materialiseRecipients($orgCampaign))->toBe(2);
    expect($orgCampaign->recipients()->pluck('person_id')->sort()->values()->all())
        ->toBe([$p2->id, $p4->id]);

    // 6. Combined filter: VIP label AND Qualified pipeline stage (only p1)
    $combinedCampaign = $service->create([
        'name' => 'VIP Qualified',
        'subject' => 'VIP Qualified',
        'body' => '<p>VIP Qualified</p>',
        'audience_filters' => [
            'mode' => 'filtered',
            'label_ids' => [$vipLabel->id],
            'pipeline_stage_ids' => [$qualifiedStage->id],
        ],
    ]);
    expect($service->countMatchingRecipients($combinedCampaign->audience_filters))->toBe(1);
    expect($service->materialiseRecipients($combinedCampaign))->toBe(1);
    expect($combinedCampaign->recipients()->pluck('person_id')->all())->toBe([$p1->id]);
});

test('email campaign create and edit forms preview live matched count and persist audience filters', function () {
    $this->actingAsUserWithPermissions(['view crm email-campaigns', 'create crm email-campaigns', 'edit crm email-campaigns']);

    $vipLabel = Label::create(['external_id' => Str::uuid()->toString(), 'name' => 'VIP', 'hex' => 'ff0000']);
    $pipeline = Pipeline::create(['name' => 'Leads', 'model' => Lead::class]);
    $hotStage = PipelineStage::create(['name' => 'Hot', 'pipeline_id' => $pipeline->id, 'order' => 1]);

    $p1 = Person::create(['first_name' => 'Alice']);
    $p1->labels()->attach($vipLabel->id);
    Lead::create(['title' => 'Hot Lead', 'person_id' => $p1->id, 'pipeline_stage_id' => $hotStage->id]);
    Email::create(['address' => 'alice@example.test', 'emailable_type' => Person::class, 'emailable_id' => $p1->id, 'subscribed' => true]);

    $p2 = Person::create(['first_name' => 'Bob']);
    Email::create(['address' => 'bob@example.test', 'emailable_type' => Person::class, 'emailable_id' => $p2->id, 'subscribed' => true]);

    Livewire::test(EmailCampaignCreate::class)
        ->assertViewHas('matchedRecipientsCount', 2)
        ->set('audience_mode', 'filtered')
        ->set('pipeline_stage_ids', [$hotStage->id])
        ->assertViewHas('matchedRecipientsCount', 1)
        ->set('name', 'Segmented Email Launch')
        ->set('subject', 'Early Access')
        ->set('body', '<p>Welcome!</p>')
        ->call('save')
        ->assertHasNoErrors();

    $created = EmailCampaign::where('name', 'Segmented Email Launch')->firstOrFail();
    expect($created->audience_filters)->toBe([
        'label_ids' => [],
        'lead_source_ids' => [],
        'pipeline_stage_ids' => [$hotStage->id],
        'organization_ids' => [],
        'outreach_campaign_ids' => [],
    ]);
    expect($created->total_recipients)->toBe(1);
    expect($created->recipients()->pluck('person_id')->all())->toBe([$p1->id]);

    // Reset to draft so we can test EmailCampaignEdit hydration & update
    $created->update(['status' => 'draft']);

    Livewire::test(EmailCampaignEdit::class, ['campaign' => $created])
        ->assertSet('audience_mode', 'filtered')
        ->assertSet('pipeline_stage_ids', [$hotStage->id])
        ->assertViewHas('matchedRecipientsCount', 1)
        ->set('audience_mode', 'all')
        ->assertViewHas('matchedRecipientsCount', 2)
        ->call('save')
        ->assertHasNoErrors();

    expect($created->fresh()->audience_filters)->toBeNull();
});
