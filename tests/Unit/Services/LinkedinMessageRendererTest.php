<?php

use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\LinkedinMessageRenderer;

test('message renderer substitutes all recipient variables from person, organization, lead, and opener', function () {
    $renderer = new LinkedinMessageRenderer;

    $organization = Organization::create(['name' => 'Acme Robotics']);
    $person = Person::create([
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'title' => 'VP of Engineering',
        'organization_id' => $organization->id,
    ]);
    $lead = Lead::create([
        'title' => 'Acme Robotics - VP of Engineering',
        'person_id' => $person->id,
        'organization_id' => $organization->id,
    ]);
    $campaign = LinkedinCampaign::create(['name' => 'Renderer Test']);
    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_url' => 'https://www.linkedin.com/in/jane-doe',
        'personalized_opener' => 'Loved your keynote on autonomous pipelines.',
    ]);

    $template = LinkedinTemplate::create([
        'name' => 'Full Variable Note',
        'type' => LinkedinTemplate::TYPE_CONNECT_NOTE,
        'body' => 'Hi {{first_name}} ({{full_name}}, {{last_name}}), {{personalized_opener}} Great work as {{title}} at {{company}}.',
    ]);

    $rendered = $renderer->render($template, $recipient);

    expect($rendered)->toBe('Hi Jane (Jane Doe, Doe), Loved your keynote on autonomous pipelines. Great work as VP of Engineering at Acme Robotics.');
});

test('message renderer applies fallback syntax when variables are missing or empty', function () {
    $renderer = new LinkedinMessageRenderer;

    $person = Person::create([
        'first_name' => 'Alex',
        'last_name' => '',
    ]);
    $campaign = LinkedinCampaign::create(['name' => 'Fallback Test']);
    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $person->id,
        'linkedin_url' => 'https://www.linkedin.com/in/alex-smith',
        'personalized_opener' => null,
    ]);

    $template = LinkedinTemplate::create([
        'name' => 'Fallback Note',
        'type' => LinkedinTemplate::TYPE_DM,
        'body' => 'Hi {{first_name|there}}, saw what {{company|your team}} is building! {{personalized_opener|Would love to connect.}}',
    ]);

    $rendered = $renderer->render($template, $recipient);

    expect($rendered)->toBe('Hi Alex, saw what your team is building! Would love to connect.');
});

test('message renderer enforces 300-character limit on connect_note templates', function () {
    $renderer = new LinkedinMessageRenderer;

    $person = Person::create(['first_name' => 'Jordan', 'last_name' => 'Lee']);
    $campaign = LinkedinCampaign::create(['name' => 'Length Limit Test']);
    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $person->id,
        'linkedin_url' => 'https://www.linkedin.com/in/jordan-lee',
        'personalized_opener' => str_repeat('Extremely detailed personalized opener sentence. ', 8),
    ]);

    $connectTemplate = LinkedinTemplate::create([
        'name' => 'Long Connect Note',
        'type' => LinkedinTemplate::TYPE_CONNECT_NOTE,
        'body' => 'Hi {{first_name}}, {{personalized_opener}}',
    ]);

    $meta = $renderer->renderWithMetadata($connectTemplate, $recipient);

    expect($meta['truncated'])->toBeTrue()
        ->and($meta['max_length'])->toBe(300)
        ->and($meta['original_length'])->toBeGreaterThan(300)
        ->and(mb_strlen($meta['body'], 'UTF-8'))->toBeLessThanOrEqual(300)
        ->and($meta['body'])->toEndWith('...');

    // DM template with the same long text is not truncated under 8000 chars
    $dmTemplate = LinkedinTemplate::create([
        'name' => 'Long DM',
        'type' => LinkedinTemplate::TYPE_DM,
        'body' => 'Hi {{first_name}}, {{personalized_opener}}',
    ]);

    $dmMeta = $renderer->renderWithMetadata($dmTemplate, $recipient);

    expect($dmMeta['truncated'])->toBeFalse()
        ->and($dmMeta['max_length'])->toBe(8000)
        ->and(mb_strlen($dmMeta['body'], 'UTF-8'))->toBeGreaterThan(300);
});

test('message renderer resolves nested fallback placeholders cleanly', function () {
    $renderer = new LinkedinMessageRenderer;

    $withPrimary = $renderer->renderBody(
        'Checklist: {{phase_1_url|{{asset_url}}}}.',
        [
            'phase_1_url' => 'https://crm.example.test/p/assets/phase-1',
            'asset_url' => 'https://crm.example.test/p/assets/phase-0',
        ],
        LinkedinTemplate::TYPE_DM
    );

    expect($withPrimary['body'])->toBe('Checklist: https://crm.example.test/p/assets/phase-1.');

    $withFallback = $renderer->renderBody(
        'Checklist: {{phase_1_url|{{asset_url}}}}.',
        [
            'phase_1_url' => '',
            'asset_url' => 'https://crm.example.test/p/assets/phase-0',
        ],
        LinkedinTemplate::TYPE_DM
    );

    expect($withFallback['body'])->toBe('Checklist: https://crm.example.test/p/assets/phase-0.');

    $withBothEmpty = $renderer->renderBody(
        'Checklist: {{phase_1_url|{{asset_url|https://crm.example.test/fallback}}}}.',
        [
            'phase_1_url' => '',
            'asset_url' => '',
        ],
        LinkedinTemplate::TYPE_DM
    );

    expect($withBothEmpty['body'])->toBe('Checklist: https://crm.example.test/fallback.');
});

test('message renderer exposes per-recipient step_overrides without shadowing core identity variables', function () {
    $renderer = new LinkedinMessageRenderer;

    $organization = Organization::create(['name' => 'Midwifery Wisdom Collective']);
    $person = Person::create([
        'first_name' => 'Augustine',
        'last_name' => 'Colebrook',
        'organization_id' => $organization->id,
    ]);
    $lead = Lead::create([
        'title' => 'Midwifery Wisdom Collective - Founder',
        'person_id' => $person->id,
        'organization_id' => $organization->id,
    ]);
    $campaign = LinkedinCampaign::create(['name' => 'Override Test', 'platform' => LinkedinCampaign::PLATFORM_EMAIL]);
    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_EMAIL,
        'profile_url' => 'amy@midwiferywisdom.com',
        'normalized_handle' => 'amy@midwiferywisdom.com',
        'linkedin_url' => 'amy@midwiferywisdom.com',
        'metadata' => [
            'step_overrides' => [
                'first_name' => 'ShouldNotShadow',
                'step_1_subject' => '10-minute fix sheet for Midwifery Wisdom',
                'step_1_body' => 'Hi {{first_name}}, bespoke step 1 copy for {{company}}.',
                'step_1_dm' => 'Hey {{first_name}} — bespoke DM copy.',
            ],
        ],
    ]);

    $vars = $renderer->extractVariables($recipient);

    expect($vars['first_name'])->toBe('Augustine')
        ->and($vars['step_1_subject'])->toBe('10-minute fix sheet for Midwifery Wisdom')
        ->and($vars['step_1_dm'])->toBe('Hey {{first_name}} — bespoke DM copy.');

    $renderedSubject = $renderer->renderBody('{{step_1_subject|Fallback Subject}}', $vars);
    $renderedBody = $renderer->renderBody('{{step_1_body|Generic fallback for {{company}}}}', $vars);
    $renderedMissingStep = $renderer->renderBody('{{step_2_dm|Generic step 2 for {{first_name}}}}', $vars);

    expect($renderedSubject['body'])->toBe('10-minute fix sheet for Midwifery Wisdom')
        ->and($renderedBody['body'])->toBe('Hi Augustine, bespoke step 1 copy for Midwifery Wisdom Collective.')
        ->and($renderedMissingStep['body'])->toBe('Generic step 2 for Augustine');
});
