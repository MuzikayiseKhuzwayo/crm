<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\Opportunities\DecisionMakerResearchService;

it('skips and removes a Facebook recipient when companion reports facebook_page_detected and ingests page contacts', function () {
    $person = Person::create([
        'external_id' => (string) Str::uuid(),
        'first_name' => 'Acme',
        'last_name' => 'Studio',
        'facebook' => 'https://www.facebook.com/acmestudio',
    ]);

    $lead = Lead::create([
        'external_id' => (string) Str::uuid(),
        'person_id' => $person->id,
        'title' => 'Acme Studio',
    ]);

    $campaign = LinkedinCampaign::create([
        'external_id' => (string) Str::uuid(),
        'name' => 'FB Page Guard Campaign',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hey there!'],
        ],
    ]);

    $leaseToken = 'lease_fb_page_1';
    $recipient = LinkedinCampaignRecipient::create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'linkedin_url' => 'https://www.facebook.com/acmestudio',
        'linkedin_slug' => 'acmestudio',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 0,
        'lease_token' => $leaseToken,
        'leased_at' => now(),
        'lease_expires_at' => now()->addMinutes(10),
    ]);

    app(LinkedinOutreachService::class)->failTask(
        $recipient,
        $leaseToken,
        'facebook_page_detected',
        'Facebook Business Page detected (Acme Studio · Marketing Agency); skipping DM outreach.',
        [
            'is_facebook_page' => true,
            'page_name' => 'Acme Studio',
            'page_category' => 'Marketing Agency',
            'page_url' => 'https://www.facebook.com/acmestudio',
            'discovered_contacts' => [
                'website' => 'https://acmestudio.io',
                'email' => 'hello@acmestudio.io',
            ],
        ]
    );

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($recipient->last_error_code)->toBe('facebook_page_detected')
        ->and($recipient->next_action_at)->toBeNull()
        ->and($recipient->metadata['is_facebook_page'] ?? false)->toBeTrue()
        ->and($recipient->metadata['page_name'] ?? null)->toBe('Acme Studio');
});

it('aborts and removes a Facebook recipient when follow-up DM thread has missing/deleted messages', function () {
    $person = Person::create([
        'external_id' => (string) Str::uuid(),
        'first_name' => 'Jordan',
        'last_name' => 'Page',
        'facebook' => 'https://www.facebook.com/jordanpage',
    ]);

    $lead = Lead::create([
        'external_id' => (string) Str::uuid(),
        'person_id' => $person->id,
        'title' => 'Jordan Page',
    ]);

    $campaign = LinkedinCampaign::create([
        'external_id' => (string) Str::uuid(),
        'name' => 'FB Followup Guard Campaign',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'DM 1'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 24, 'body' => 'DM 2'],
            ['step' => 3, 'action' => 'dm', 'delay_hours' => 48, 'body' => 'DM 3'],
        ],
    ]);

    $leaseToken = 'lease_fb_missing_3';
    $recipient = LinkedinCampaignRecipient::create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'linkedin_url' => 'https://www.facebook.com/jordanpage',
        'linkedin_slug' => 'jordanpage',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 2,
        'lease_token' => $leaseToken,
        'leased_at' => now(),
        'lease_expires_at' => now()->addMinutes(10),
    ]);

    app(LinkedinOutreachService::class)->failTask(
        $recipient,
        $leaseToken,
        'thread_messages_missing',
        'Expected prior outbound messages for step 3, but Messenger thread is empty.',
        [
            'expected_prior_outbound' => 2,
            'attempted_step' => 3,
        ]
    );

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($recipient->last_error_code)->toBe('thread_messages_missing')
        ->and($recipient->next_action_at)->toBeNull()
        ->and($recipient->metadata['thread_messages_missing'] ?? false)->toBeTrue()
        ->and($recipient->metadata['missing_at_step'] ?? null)->toBe(3);
});

it('researches ranked human decision makers via Serper and promotes a verified candidate to a personal Lead', function () {
    config()->set('laravel-crm.opportunities.serper_api_key', 'serper_dm_test');

    Http::fake([
        'google.serper.dev/*' => Http::response([
            'organic' => [
                [
                    'title' => 'Acme Studio | LinkedIn',
                    'link' => 'https://www.linkedin.com/company/acme-studio/',
                    'snippet' => 'Company page for Acme Studio.',
                ],
                [
                    'title' => 'Elena Vance - Founder & CEO - Acme Studio | LinkedIn',
                    'link' => 'https://www.linkedin.com/in/elena-vance-acme',
                    'snippet' => 'Founder & CEO at Acme Studio (acmestudio.io). Scaling B2B creative systems.',
                ],
                [
                    'title' => 'Sam Intern - Social Media Coordinator - Acme Studio | LinkedIn',
                    'link' => 'https://www.linkedin.com/in/sam-intern',
                    'snippet' => 'Managing daily posts for Acme Studio.',
                ],
            ],
        ], 200),
    ]);

    $service = app(DecisionMakerResearchService::class);
    $result = $service->findDecisionMakers('Acme Studio', 'https://acmestudio.io');

    expect($result['provider'])->toBe('serper')
        ->and($result['candidates'])->toHaveCount(2)
        ->and($result['candidates'][0]['name'])->toBe('Elena Vance')
        ->and($result['candidates'][0]['linkedin_url'])->toBe('https://www.linkedin.com/in/elena-vance-acme/')
        ->and($result['candidates'][0]['confidence'])->toBeGreaterThan($result['candidates'][1]['confidence']);

    $sourceLead = Lead::create([
        'external_id' => (string) Str::uuid(),
        'title' => 'Acme Studio (Facebook Page)',
    ]);

    $promoted = $service->promoteCandidateToLead($result['candidates'][0], $sourceLead);
    expect($promoted->person->first_name)->toBe('Elena')
        ->and($promoted->person->last_name)->toBe('Vance')
        ->and($promoted->person->linkedin)->toBe('https://www.linkedin.com/in/elena-vance-acme/');
});
