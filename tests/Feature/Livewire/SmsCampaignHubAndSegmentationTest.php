<?php

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\MaterialiseSmsCampaignRecipients;
use VentureDrake\LaravelCrm\Livewire\SmsCampaigns\SmsCampaignCreate;
use VentureDrake\LaravelCrm\Livewire\SmsCampaigns\SmsCampaignEdit;
use VentureDrake\LaravelCrm\Livewire\SmsCampaigns\SmsCampaignIndex;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsCampaignRecipient;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;
use VentureDrake\LaravelCrm\Services\SmsCampaignService;

test('sms campaign index displays 4-card telemetry bar and active provider from SmsManager', function () {
    $this->actingAsUserWithPermissions(['view crm sms-campaigns', 'edit crm settings']);

    $settings = app(SettingService::class);
    $settings->set('sms_driver', SmsManager::DRIVER_TELNYX);
    $settings->setEncrypted('sms_telnyx_api_key', 'KEY_TELEMETRY_1234');
    $settings->set('sms_telnyx_default_from', '+15551112222');
    $settings->forgetCache();

    $campaign = SmsCampaign::create([
        'name' => 'Spring Promo',
        'body' => 'Save 20% today!',
        'status' => 'sent',
        'total_recipients' => 100,
        'sent_count' => 80,
        'delivered_count' => 76,
        'failed_count' => 4,
        'unsubscribes_count' => 3,
    ]);

    $person = Person::create(['first_name' => 'Alice', 'last_name' => 'Smith']);
    $phone1 = Phone::create(['number' => '+15550001001', 'phoneable_type' => Person::class, 'phoneable_id' => $person->id, 'subscribed' => true]);
    $phone2 = Phone::create(['number' => '+15550001002', 'phoneable_type' => Person::class, 'phoneable_id' => $person->id, 'subscribed' => true]);
    $phone3 = Phone::create(['number' => '+15550001003', 'phoneable_type' => Person::class, 'phoneable_id' => $person->id, 'subscribed' => true]);

    // 2 sent today, 1 sent yesterday
    SmsCampaignRecipient::create([
        'external_id' => Str::uuid()->toString(),
        'sms_campaign_id' => $campaign->id,
        'phone_id' => $phone1->id,
        'person_id' => $person->id,
        'tracking_token' => Str::random(40),
        'status' => 'sent',
        'sent_at' => now(),
    ]);
    SmsCampaignRecipient::create([
        'external_id' => Str::uuid()->toString(),
        'sms_campaign_id' => $campaign->id,
        'phone_id' => $phone2->id,
        'person_id' => $person->id,
        'tracking_token' => Str::random(40),
        'status' => 'delivered',
        'sent_at' => now(),
    ]);
    SmsCampaignRecipient::create([
        'external_id' => Str::uuid()->toString(),
        'sms_campaign_id' => $campaign->id,
        'phone_id' => $phone3->id,
        'person_id' => $person->id,
        'tracking_token' => Str::random(40),
        'status' => 'sent',
        'sent_at' => now()->subDay(),
    ]);

    Livewire::test(SmsCampaignIndex::class)
        ->assertViewHas('smsConfigured', true)
        ->assertViewHas('telemetry', function (array $telemetry) {
            return $telemetry['active_driver'] === SmsManager::DRIVER_TELNYX
                && $telemetry['active_provider_label'] === 'Telnyx'
                && $telemetry['sms_configured'] === true
                && $telemetry['sent_today'] === 2
                && $telemetry['delivery_rate'] === 95.0
                && $telemetry['opt_outs'] === 3;
        })
        ->assertSee('Telnyx')
        ->assertSee('95.0%')
        ->assertSee(route('laravel-crm.integrations.sms'));
});

test('sms campaign index shows unconfigured warning pointing to unified sms provider route', function () {
    $this->actingAsUserWithPermissions(['view crm sms-campaigns', 'edit crm settings']);

    Livewire::test(SmsCampaignIndex::class)
        ->assertViewHas('smsConfigured', false)
        ->assertSee(route('laravel-crm.integrations.sms'))
        ->assertSee('Not configured');
});

test('sms campaign service materialises recipients with label, lead source, organization, and combined filters', function () {
    $vipLabel = Label::create(['external_id' => Str::uuid()->toString(), 'name' => 'VIP', 'hex' => 'ff0000']);
    $coldLabel = Label::create(['external_id' => Str::uuid()->toString(), 'name' => 'Cold', 'hex' => '0000ff']);

    $linkedinSource = LeadSource::create(['external_id' => Str::uuid()->toString(), 'name' => 'LinkedIn']);
    $referralSource = LeadSource::create(['external_id' => Str::uuid()->toString(), 'name' => 'Referral']);

    $acmeOrg = Organization::create(['name' => 'Acme Corp']);
    $globexOrg = Organization::create(['name' => 'Globex Inc']);

    // Person 1: VIP + Acme + LinkedIn (subscribed)
    $p1 = Person::create(['first_name' => 'Alice', 'organization_id' => $acmeOrg->id]);
    $p1->labels()->attach($vipLabel->id);
    Lead::create(['title' => 'Acme Lead', 'person_id' => $p1->id, 'organization_id' => $acmeOrg->id, 'lead_source_id' => $linkedinSource->id]);
    Phone::create(['number' => '+15550000001', 'phoneable_type' => Person::class, 'phoneable_id' => $p1->id, 'subscribed' => true]);

    // Person 2: VIP + Globex + Referral (subscribed)
    $p2 = Person::create(['first_name' => 'Bob', 'organization_id' => $globexOrg->id]);
    $p2->labels()->attach($vipLabel->id);
    Lead::create(['title' => 'Globex Lead', 'person_id' => $p2->id, 'organization_id' => $globexOrg->id, 'lead_source_id' => $referralSource->id]);
    Phone::create(['number' => '+15550000002', 'phoneable_type' => Person::class, 'phoneable_id' => $p2->id, 'subscribed' => true]);

    // Person 3: Cold + Acme + LinkedIn (unsubscribed — must always be excluded)
    $p3 = Person::create(['first_name' => 'Charlie', 'organization_id' => $acmeOrg->id]);
    $p3->labels()->attach($coldLabel->id);
    Lead::create(['title' => 'Cold Lead', 'person_id' => $p3->id, 'organization_id' => $acmeOrg->id, 'lead_source_id' => $linkedinSource->id]);
    Phone::create(['number' => '+15550000003', 'phoneable_type' => Person::class, 'phoneable_id' => $p3->id, 'subscribed' => false]);

    // Person 4: Cold + Globex + LinkedIn (subscribed)
    $p4 = Person::create(['first_name' => 'Dana', 'organization_id' => $globexOrg->id]);
    $p4->labels()->attach($coldLabel->id);
    Lead::create(['title' => 'Dana Lead', 'person_id' => $p4->id, 'organization_id' => $globexOrg->id, 'lead_source_id' => $linkedinSource->id]);
    Phone::create(['number' => '+15550000004', 'phoneable_type' => Person::class, 'phoneable_id' => $p4->id, 'subscribed' => true]);

    $service = app(SmsCampaignService::class);

    // 1. All subscribed (p1, p2, p4)
    $allCampaign = $service->create(['name' => 'All', 'body' => 'Hi']);
    expect($service->countMatchingRecipients(null))->toBe(3);
    expect($service->materialiseRecipients($allCampaign))->toBe(3);

    // 2. Filter by VIP label (p1, p2)
    $labelCampaign = $service->create([
        'name' => 'VIP Only',
        'body' => 'Hi VIP',
        'audience_filters' => ['mode' => 'filtered', 'label_ids' => [$vipLabel->id]],
    ]);
    expect($service->countMatchingRecipients($labelCampaign->audience_filters))->toBe(2);
    expect($service->materialiseRecipients($labelCampaign))->toBe(2);
    expect($labelCampaign->recipients()->pluck('person_id')->sort()->values()->all())
        ->toBe([$p1->id, $p2->id]);

    // 3. Filter by LinkedIn lead source (p1, p4 — p3 is unsubscribed)
    $sourceCampaign = $service->create([
        'name' => 'LinkedIn Leads',
        'body' => 'Hi LinkedIn',
        'audience_filters' => ['mode' => 'filtered', 'lead_source_ids' => [$linkedinSource->id]],
    ]);
    expect($service->materialiseRecipients($sourceCampaign))->toBe(2);
    expect($sourceCampaign->recipients()->pluck('person_id')->sort()->values()->all())
        ->toBe([$p1->id, $p4->id]);

    // 4. Filter by Globex organization (p2, p4)
    $orgCampaign = $service->create([
        'name' => 'Globex Org',
        'body' => 'Hi Globex',
        'audience_filters' => ['mode' => 'filtered', 'organization_ids' => [$globexOrg->id]],
    ]);
    expect($service->materialiseRecipients($orgCampaign))->toBe(2);
    expect($orgCampaign->recipients()->pluck('person_id')->sort()->values()->all())
        ->toBe([$p2->id, $p4->id]);

    // 5. Combined filter: VIP label AND Acme organization (only p1)
    $combinedCampaign = $service->create([
        'name' => 'VIP at Acme',
        'body' => 'Hi VIP Acme',
        'audience_filters' => [
            'mode' => 'filtered',
            'label_ids' => [$vipLabel->id],
            'organization_ids' => [$acmeOrg->id],
        ],
    ]);
    expect($service->countMatchingRecipients($combinedCampaign->audience_filters))->toBe(1);
    expect($service->materialiseRecipients($combinedCampaign))->toBe(1);
    expect($combinedCampaign->recipients()->pluck('person_id')->all())->toBe([$p1->id]);
});

test('sms campaign create and edit forms preview live matched count and persist audience filters', function () {
    Queue::fake();

    $this->actingAsUserWithPermissions(['view crm sms-campaigns', 'create crm sms-campaigns', 'edit crm sms-campaigns']);

    $vipLabel = Label::create(['external_id' => Str::uuid()->toString(), 'name' => 'VIP', 'hex' => 'ff0000']);
    $acmeOrg = Organization::create(['name' => 'Acme Corp']);

    $p1 = Person::create(['first_name' => 'Alice', 'organization_id' => $acmeOrg->id]);
    $p1->labels()->attach($vipLabel->id);
    Phone::create(['number' => '+15551110001', 'phoneable_type' => Person::class, 'phoneable_id' => $p1->id, 'subscribed' => true]);

    $p2 = Person::create(['first_name' => 'Bob']);
    Phone::create(['number' => '+15551110002', 'phoneable_type' => Person::class, 'phoneable_id' => $p2->id, 'subscribed' => true]);

    Livewire::test(SmsCampaignCreate::class)
        ->assertViewHas('matchedRecipientsCount', 2)
        ->set('audience_mode', 'filtered')
        ->set('label_ids', [$vipLabel->id])
        ->assertViewHas('matchedRecipientsCount', 1)
        ->set('name', 'Segmented Launch')
        ->set('body', 'VIP early access!')
        ->call('save')
        ->assertHasNoErrors();

    Queue::assertPushed(MaterialiseSmsCampaignRecipients::class);

    $created = SmsCampaign::where('name', 'Segmented Launch')->firstOrFail();
    expect($created->audience_filters)->toBe([
        'label_ids' => [$vipLabel->id],
        'lead_source_ids' => [],
        'organization_ids' => [],
    ]);

    // Reset to draft so we can test SmsCampaignEdit hydration & update
    $created->update(['status' => 'draft']);

    Livewire::test(SmsCampaignEdit::class, ['campaign' => $created])
        ->assertSet('audience_mode', 'filtered')
        ->assertSet('label_ids', [$vipLabel->id])
        ->assertViewHas('matchedRecipientsCount', 1)
        ->set('audience_mode', 'all')
        ->assertViewHas('matchedRecipientsCount', 2)
        ->call('save')
        ->assertHasNoErrors();

    expect($created->fresh()->audience_filters)->toBeNull();
});
