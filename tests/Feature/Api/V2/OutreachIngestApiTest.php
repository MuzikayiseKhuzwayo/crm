<?php

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function ingestApiUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Techfusion Automata',
        'email' => 'techfusion-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ], $attributes));
}

function ingestApiHeaders(User $user): array
{
    $token = $user->createToken('connector')->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

function seedLeadPipelineStages(): Pipeline
{
    $pipeline = Pipeline::create([
        'external_id' => Uuid::uuid4()->toString(),
        'name' => 'Lead Sales Funnel',
        'model' => Lead::class,
        'default' => true,
        'order' => 1,
    ]);

    $names = [
        1 => 'Cold Prospect',
        2 => 'Connection Request Sent',
        3 => 'Connected / DM Sent',
        4 => 'Engaged / Qualified',
        5 => 'Call Scheduled',
        6 => 'Proposal Sent',
        7 => 'Closed Won',
        8 => 'Closed Lost',
    ];

    foreach ($names as $order => $name) {
        PipelineStage::create([
            'external_id' => Uuid::uuid4()->toString(),
            'pipeline_id' => $pipeline->id,
            'name' => $name,
            'order' => $order,
        ]);
    }

    return $pipeline;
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

test('metadata and idempotent campaign provisioning work for Techfusion Automata owner', function () {
    $admin = ingestApiUser(['name' => 'Muzikayise Khuzwayo']);
    $tfOwner = ingestApiUser(['name' => 'Techfusion Automata']);
    seedLeadPipelineStages();

    $headers = ingestApiHeaders($admin);

    $meta = $this->withHeaders($headers)->getJson('/crm/api/v2/outreach/metadata');
    $meta->assertOk()
        ->assertJsonPath('data.owners.1.name', 'Techfusion Automata')
        ->assertJsonCount(8, 'data.pipeline_stages');

    $payload = [
        'name' => 'Techfusion - Creators (LinkedIn)',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'owner' => 'Techfusion Automata',
        'status' => LinkedinCampaign::STATUS_DRAFT,
    ];

    $first = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/campaigns', $payload);
    $first->assertStatus(201)
        ->assertJsonPath('meta.created', true)
        ->assertJsonPath('data.user_owner_id', $tfOwner->id)
        ->assertJsonPath('data.brand_persona', LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA);

    $second = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/campaigns', $payload);
    $second->assertOk()
        ->assertJsonPath('meta.created', false)
        ->assertJsonPath('data.id', $first->json('data.id'));

    $list = $this->withHeaders($headers)->getJson('/crm/api/v2/outreach/campaigns?brand_persona=techfusion_automata&platform=linkedin');
    $list->assertOk()->assertJsonCount(1, 'data');
});

test('multi-platform ingest upserts all leads, tracks pipeline stages, suppresses terminal stages, and enrolls idempotently', function () {
    $admin = ingestApiUser(['name' => 'Muzikayise Khuzwayo']);
    $tfOwner = ingestApiUser(['name' => 'Techfusion Automata']);
    seedLeadPipelineStages();

    $headers = ingestApiHeaders($admin);

    $liCampaign = LinkedinCampaign::create([
        'name' => 'Techfusion - Creators (LinkedIn)',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'user_owner_id' => $tfOwner->id,
    ]);

    $skoolCampaign = LinkedinCampaign::create([
        'name' => 'Techfusion - Creators (Skool)',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'user_owner_id' => $tfOwner->id,
    ]);

    $fbCampaign = LinkedinCampaign::create([
        'name' => 'Techfusion - Property (Facebook)',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'user_owner_id' => $tfOwner->id,
    ]);

    $res = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/ingest', [
        'owner' => 'Techfusion Automata',
        'default_source' => 'Techfusion Master List',
        'suppress_terminal_stages' => true,
        'leads' => [
            [
                'client_ref' => 'creator-1',
                'full_name' => 'Faith Mariah',
                'company' => 'Radical Transformation Project LLC',
                'email' => 'info@faithmariah.com',
                'linkedin' => 'https://www.linkedin.com/in/faith-mariah/',
                'skool' => 'https://www.skool.com/@faithmariah',
                'pipeline_stage' => 'Connected / DM Sent',
                'labels' => ['Engine: Creators'],
                'personalized_opener' => 'Spotted 0 upcoming events on live.faithmariah.com.',
                'campaigns' => [
                    'linkedin' => $liCampaign->external_id,
                    'skool' => $skoolCampaign->external_id,
                ],
            ],
            [
                'client_ref' => 'property-1',
                'company' => 'Portugal Realty',
                'website' => 'https://www.portugal-realty.com',
                'email' => 'info@portugal-realty.com',
                'phone' => '+351262980576',
                'facebook' => 'https://www.facebook.com/portugalrealtyestate/',
                'pipeline_stage' => 'Cold Prospect',
                'labels' => ['Engine: Property', 'Tier 1'],
                'personalized_opener' => 'Saw your 17 active Portugal Meta ads.',
                'campaigns' => [
                    'linkedin' => $liCampaign->external_id,
                    'facebook' => $fbCampaign->external_id,
                ],
            ],
            [
                'client_ref' => 'creator-booked',
                'full_name' => 'Jennifer Woods Peterka',
                'company' => 'JWP Coaching',
                'linkedin' => 'https://www.linkedin.com/in/jennifer-woods-peterka/',
                'pipeline_stage' => 'Call Scheduled',
                'campaigns' => [
                    'linkedin' => $liCampaign->external_id,
                ],
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('data.summary.processed', 3)
        ->assertJsonPath('data.summary.leads_created', 3)
        ->assertJsonPath('data.summary.enrolled_by_platform.linkedin', 1)
        ->assertJsonPath('data.summary.enrolled_by_platform.skool', 1)
        ->assertJsonPath('data.summary.enrolled_by_platform.facebook', 1)
        ->assertJsonPath('data.summary.skipped_no_url', 1)
        ->assertJsonPath('data.summary.suppressed', 1)
        ->assertJsonPath('data.results.0.pipeline_stage', 'Connected / DM Sent')
        ->assertJsonPath('data.results.1.enrollments.linkedin.status', 'skipped_no_url')
        ->assertJsonPath('data.results.1.enrollments.facebook.status', 'enrolled')
        ->assertJsonPath('data.results.2.pipeline_stage', 'Call Scheduled')
        ->assertJsonPath('data.results.2.enrollments._suppressed', true);

    expect(Lead::where('user_owner_id', $tfOwner->id)->count())->toBe(3);
    expect(Organization::count())->toBe(3);
    expect(Person::count())->toBe(3);

    $faithRecipient = LinkedinCampaignRecipient::where('linkedin_campaign_id', $liCampaign->id)->first();
    expect($faithRecipient)->not->toBeNull();
    expect($faithRecipient->personalized_opener)->toBe('Spotted 0 upcoming events on live.faithmariah.com.');

    // Re-ingest Portugal Realty AFTER enrichment discovers a LinkedIn profile
    $propertyLeadUuid = $res->json('data.results.1.lead_id');
    $res2 = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/ingest', [
        'owner' => 'Techfusion Automata',
        'leads' => [
            [
                'client_ref' => 'property-1',
                'crm_lead_id' => $propertyLeadUuid,
                'company' => 'Portugal Realty',
                'email' => 'info@portugal-realty.com',
                'linkedin' => 'https://www.linkedin.com/in/portugal-realty-founder/',
                'facebook' => 'https://www.facebook.com/portugalrealtyestate/',
                'pipeline_stage' => 'Cold Prospect',
                'campaigns' => [
                    'linkedin' => $liCampaign->external_id,
                    'facebook' => $fbCampaign->external_id,
                ],
            ],
        ],
    ]);

    $res2->assertOk()
        ->assertJsonPath('data.summary.leads_created', 0)
        ->assertJsonPath('data.summary.leads_updated', 1)
        ->assertJsonPath('data.summary.enrolled_by_platform.linkedin', 1)
        ->assertJsonPath('data.summary.skipped_duplicate', 1)
        ->assertJsonPath('data.results.0.enrollments.linkedin.status', 'enrolled')
        ->assertJsonPath('data.results.0.enrollments.facebook.status', 'duplicate');

    expect(Lead::where('user_owner_id', $tfOwner->id)->count())->toBe(3);
});

test('ingest sanitizes overlong CSS-polluted social URLs without crashing or enrolling garbage handles', function () {
    $admin = ingestApiUser(['name' => 'Muzikayise Khuzwayo']);
    $tfOwner = ingestApiUser(['name' => 'Techfusion Automata']);
    seedLeadPipelineStages();

    $headers = ingestApiHeaders($admin);

    $fbCampaign = LinkedinCampaign::create([
        'name' => 'Techfusion - Dental (Facebook)',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'user_owner_id' => $tfOwner->id,
    ]);

    $dirtyCssFacebook = 'https://www.facebook.com/before{content:/';

    $res = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/ingest', [
        'owner' => 'Techfusion Automata',
        'leads' => [
            [
                'client_ref' => 'dirty-1',
                'full_name' => 'Joshua Millsaps',
                'company' => 'Hickory Dentistry',
                'instagram' => 'https://www.instagram.com/dr.joshuamillsaps/',
                'facebook' => $dirtyCssFacebook,
                'linkedin' => 'https://www.linkedin.com/in/before/',
                'campaigns' => [
                    'facebook' => $fbCampaign->external_id,
                ],
            ],
        ],
    ]);

    $res->assertOk()
        ->assertJsonPath('data.summary.processed', 1)
        ->assertJsonPath('data.summary.leads_created', 1)
        ->assertJsonPath('data.summary.skipped_no_url', 1)
        ->assertJsonPath('data.results.0.enrollments.facebook.status', 'skipped_no_url');

    $person = Person::where('first_name', 'Joshua')->firstOrFail();
    expect($person->facebook)->toBeNull()
        ->and($person->linkedin)->toBeNull()
        ->and($person->instagram)->toBe('https://www.instagram.com/dr.joshuamillsaps/');
    expect(LinkedinCampaignRecipient::count())->toBe(0);
});

test('ingest rejects social URLs longer than 255 characters with HTTP 422', function () {
    $admin = ingestApiUser(['name' => 'Muzikayise Khuzwayo']);
    $headers = ingestApiHeaders($admin);

    $overlongFacebookUrl = 'https://www.facebook.com/'.str_repeat('a', 240);

    $res = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/ingest', [
        'leads' => [
            [
                'company' => 'Overlong Clinic',
                'facebook' => $overlongFacebookUrl,
            ],
        ],
    ]);

    $res->assertStatus(422)
        ->assertJsonValidationErrors(['leads.0.facebook']);
});

test('ingest truncates synthesized person first_name and lead title to 255 characters', function () {
    $admin = ingestApiUser(['name' => 'Muzikayise Khuzwayo']);
    $headers = ingestApiHeaders($admin);

    $longCompany = str_repeat('C', 253);
    $longRole = str_repeat('R', 50);

    $res = $this->withHeaders($headers)->postJson('/crm/api/v2/outreach/ingest', [
        'leads' => [
            [
                'company' => $longCompany,
                'role' => $longRole,
            ],
        ],
    ]);

    $res->assertOk()->assertJsonPath('data.summary.leads_created', 1);

    $person = Person::latest('id')->firstOrFail();
    $lead = Lead::latest('id')->firstOrFail();

    expect(mb_strlen((string) $person->first_name, 'UTF-8'))->toBe(255)
        ->and(mb_strlen((string) $lead->title, 'UTF-8'))->toBe(255);
});

test('campaigns show and patch update schedule hours and enforce crm:write scope', function () {
    $admin = ingestApiUser(['name' => 'Campaign Admin']);

    $campaign = LinkedinCampaign::create([
        'name' => 'Techfusion - Schedule Test (LinkedIn)',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
        'user_owner_id' => $admin->id,
        'user_created_id' => $admin->id,
    ]);

    $readOnlyToken = $admin->createToken(
        'read-only',
        ApiKeyScopes::buildAbilities([
            ApiKeyScopes::OUTREACH_READ,
        ])
    );

    $defaultAgentToken = $admin->createToken(
        'agent-default',
        ApiKeyScopes::buildAbilities(
            ApiKeyScopes::defaultScopes()
        )
    );

    // Show returns schedule fields
    $this->withToken($readOnlyToken->plainTextToken)
        ->getJson('/crm/api/v2/outreach/campaigns/'.$campaign->external_id)
        ->assertOk()
        ->assertJsonPath('data.active_start_hour', 8)
        ->assertJsonPath('data.active_end_hour', 18)
        ->assertJsonPath('data.timezone', 'Africa/Johannesburg');

    // Read-only key cannot PATCH campaign
    $this->withToken($readOnlyToken->plainTextToken)
        ->patchJson('/crm/api/v2/outreach/campaigns/'.$campaign->external_id, [
            'active_start_hour' => 6,
            'active_end_hour' => 21,
        ])
        ->assertStatus(403)
        ->assertJsonPath('required_scope', ApiKeyScopes::CRM_WRITE);

    app('auth')->forgetGuards();

    // Invalid window (end <= start) rejected with 422
    $this->withToken($defaultAgentToken->plainTextToken)
        ->patchJson('/crm/api/v2/outreach/campaigns/'.$campaign->external_id, [
            'active_start_hour' => 21,
            'active_end_hour' => 6,
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.active_end_hour.0', 'active_end_hour must be greater than active_start_hour.');

    // Default Agent Key updates schedule hours cleanly
    $this->withToken($defaultAgentToken->plainTextToken)
        ->patchJson('/crm/api/v2/outreach/campaigns/'.$campaign->external_id, [
            'active_start_hour' => 6,
            'active_end_hour' => 21,
            'daily_dm_limit' => 35,
        ])
        ->assertOk()
        ->assertJsonPath('data.active_start_hour', 6)
        ->assertJsonPath('data.active_end_hour', 21)
        ->assertJsonPath('data.daily_dm_limit', 35);

    expect($campaign->fresh()->active_start_hour)->toBe(6)
        ->and($campaign->fresh()->active_end_hour)->toBe(21)
        ->and($campaign->fresh()->daily_dm_limit)->toBe(35);
});
