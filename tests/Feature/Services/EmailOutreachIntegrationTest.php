<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\SendEmailCampaignRecipient;
use VentureDrake\LaravelCrm\Livewire\EmailCampaigns\EmailCampaignCreate;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\LinkedinCampaignCreate;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\EmailCampaignService;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;
use VentureDrake\LaravelCrm\Services\OutreachEmailSequenceDispatcher;

beforeEach(function () {
    Cache::flush();
});

test('email campaign service filters audience by outreach_campaign_ids', function () {
    $personIn = Person::create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $emailIn = Email::create([
        'address' => 'ada@example.com',
        'primary' => true,
        'subscribed' => true,
        'emailable_type' => Person::class,
        'emailable_id' => $personIn->id,
    ]);
    $leadIn = Lead::create([
        'title' => 'Ada Lead',
        'person_id' => $personIn->id,
        'linkedin' => 'https://www.linkedin.com/in/ada-lovelace',
    ]);

    $personOut = Person::create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    Email::create([
        'address' => 'grace@example.com',
        'primary' => true,
        'subscribed' => true,
        'emailable_type' => Person::class,
        'emailable_id' => $personOut->id,
    ]);

    $outreachCampaign = LinkedinCampaign::create([
        'name' => 'LinkedIn Founders',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'delay_hours' => 0]],
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $outreachCampaign->id,
        'lead_id' => $leadIn->id,
        'person_id' => $personIn->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'profile_url' => 'https://www.linkedin.com/in/ada-lovelace',
        'normalized_handle' => 'ada-lovelace',
        'linkedin_url' => 'https://www.linkedin.com/in/ada-lovelace',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    $service = app(EmailCampaignService::class);
    $filters = ['mode' => 'filtered', 'outreach_campaign_ids' => [$outreachCampaign->id]];

    expect($service->countMatchingRecipients($filters))->toBe(1);

    $matched = $service->eligibleEmailsQuery($filters)->pluck('id')->all();
    expect($matched)->toBe([$emailIn->id]);
});

test('SendEmailCampaignRecipient immediately logs an outbound email OutreachActivity', function () {
    Mail::fake();

    $person = Person::create(['first_name' => 'Alan', 'last_name' => 'Turing']);
    $email = Email::create([
        'address' => 'alan@example.com',
        'primary' => true,
        'subscribed' => true,
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
    ]);
    $lead = Lead::create([
        'title' => 'Alan Lead',
        'person_id' => $person->id,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'Q4 Launch',
        'subject' => 'Quick hello',
        'body' => '<p>Hello Alan</p>',
        'status' => 'sending',
    ]);

    $recipient = EmailCampaignRecipient::create([
        'email_campaign_id' => $campaign->id,
        'email_id' => $email->id,
        'person_id' => $person->id,
        'address' => 'alan@example.com',
        'status' => 'pending',
    ]);

    (new SendEmailCampaignRecipient($recipient))->handle();

    expect($recipient->fresh()->status)->toBe('sent');

    $activity = OutreachActivity::where('lead_id', $lead->id)
        ->where('platform', OutreachActivity::PLATFORM_EMAIL)
        ->first();

    expect($activity)->not->toBeNull();
    expect($activity->direction)->toBe(OutreachActivity::DIRECTION_OUTBOUND);
    expect($activity->source)->toBe('email_campaign');
    expect($activity->sender_handle)->toBe('alan@example.com');
});

test('outreach email campaigns enroll leads by email, dispatch multi-step sequences, skip leads without email, and halt on inbound reply', function () {
    $now = Carbon::parse('2026-12-09 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    Http::fake([
        'https://api.resend.com/emails' => Http::response(['id' => 're_test_123'], 200),
    ]);

    $account = EmailAccount::create([
        'name' => 'Founder Inbox',
        'from_name' => 'Muzi',
        'from_email' => 'muzi@techfusion.example',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_live_secret'],
        'daily_limit' => 50,
        'is_active' => true,
        'is_default' => true,
    ]);

    $personWithEmail = Person::create(['first_name' => 'Nikola', 'last_name' => 'Tesla']);
    Email::create([
        'address' => 'nikola@tesla.example',
        'primary' => true,
        'subscribed' => true,
        'emailable_type' => Person::class,
        'emailable_id' => $personWithEmail->id,
    ]);
    $leadWithEmail = Lead::create([
        'title' => 'Tesla Motors',
        'person_id' => $personWithEmail->id,
    ]);

    $personNoEmail = Person::create(['first_name' => 'NoEmail', 'last_name' => 'Lead']);
    $leadNoEmail = Lead::create([
        'title' => 'No Email Lead',
        'person_id' => $personNoEmail->id,
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'Cold Email Sequence',
        'platform' => LinkedinCampaign::PLATFORM_EMAIL,
        'email_account_id' => $account->id,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'daily_dm_limit' => 25,
        'sequence_steps' => [
            [
                'step' => 1,
                'action' => 'send_email',
                'delay_hours' => 0,
                'subject' => 'Hey {{first_name}}',
                'body' => 'Hi {{first_name}}, quick note about your ops.',
            ],
            [
                'step' => 2,
                'action' => 'send_email',
                'delay_hours' => 48,
                'subject' => 'Following up, {{first_name}}',
                'body' => 'Just bumping this to the top of your inbox.',
            ],
        ],
    ]);

    $enrollResult = app(LinkedinOutreachService::class)->enrollLeads(
        $campaign,
        collect([$leadWithEmail, $leadNoEmail])
    );

    expect($enrollResult['enrolled'])->toBe(1);
    expect($enrollResult['skipped_no_url'])->toBe(1);

    $recipient = $enrollResult['recipients'][0];
    expect($recipient->normalized_handle)->toBe('nikola@tesla.example');

    $summary = app(OutreachEmailSequenceDispatcher::class)->dispatchDue($now, $campaign->id);

    expect($summary['sent'])->toBe(1);
    expect($summary['failed'])->toBe(0);

    $recipient->refresh();
    expect($recipient->current_step)->toBe(1);
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect($recipient->next_action_at->toDateTimeString())->toBe('2026-12-11 10:00:00');

    expect(LinkedinOutreachEvent::where('linkedin_campaign_recipient_id', $recipient->id)
        ->where('action', LinkedinOutreachEvent::ACTION_EMAIL_SENT)
        ->exists())->toBeTrue();

    expect(OutreachActivity::where('lead_id', $leadWithEmail->id)
        ->where('platform', OutreachActivity::PLATFORM_EMAIL)
        ->where('source', 'outreach_sequence')
        ->exists())->toBeTrue();

    // Inbound email reply should automatically stop the sequence
    app(OutreachActivityService::class)->record([
        'lead' => $leadWithEmail,
        'person' => $personWithEmail,
        'platform' => OutreachActivity::PLATFORM_EMAIL,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'body' => 'Interested! Let us chat Thursday.',
        'sender_handle' => 'nikola@tesla.example',
        'source' => 'imap_backfill',
        'occurred_at' => $now->copy()->addHours(2),
    ]);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED);
    expect($recipient->replied_at)->not->toBeNull();
    expect($recipient->next_action_at)->toBeNull();
    expect($campaign->fresh()->replied_count)->toBe(1);

    // Step 2 should NOT send now that the recipient has replied
    $laterSummary = app(OutreachEmailSequenceDispatcher::class)->dispatchDue($now->copy()->addHours(72), $campaign->id);
    expect($laterSummary['sent'])->toBe(0);

    Carbon::setTestNow();
});

test('EmailCampaignCreate and LinkedinCampaignCreate Livewire forms persist outreach_campaign_ids, send_email steps, and inbox rotation', function () {
    $this->actingAsUserWithPermissions([
        'create crm email-campaigns',
        'view crm email-campaigns',
        'create crm linkedin-campaigns',
        'view crm linkedin-campaigns',
    ]);

    $existingOutreach = LinkedinCampaign::create([
        'name' => 'Existing Social Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'delay_hours' => 0]],
    ]);

    Livewire::test(EmailCampaignCreate::class)
        ->set('name', 'Targeted Outreach Email Blast')
        ->set('subject', 'Follow up from LinkedIn')
        ->set('body', '<p>Hello there!</p>')
        ->set('audience_mode', 'filtered')
        ->set('outreach_campaign_ids', [$existingOutreach->id])
        ->call('save')
        ->assertHasNoErrors();

    $emailCampaign = EmailCampaign::where('name', 'Targeted Outreach Email Blast')->firstOrFail();
    expect($emailCampaign->audience_filters['outreach_campaign_ids'])->toBe([$existingOutreach->id]);

    Livewire::test(LinkedinCampaignCreate::class)
        ->set('name', 'Cold Email Sequence UI')
        ->set('platform', LinkedinCampaign::PLATFORM_EMAIL)
        ->set('rotation_enabled', true)
        ->set('sequence_steps', [[
            'step' => 1,
            'action' => 'send_email',
            'delay_hours' => 0,
            'template_id' => null,
            'subject' => 'Quick question for {{first_name}}',
            'body' => 'Hi {{first_name}}, would love to connect.',
        ]])
        ->call('save')
        ->assertHasNoErrors();

    $outreachEmailCampaign = LinkedinCampaign::where('name', 'Cold Email Sequence UI')->firstOrFail();
    expect($outreachEmailCampaign->platform)->toBe(LinkedinCampaign::PLATFORM_EMAIL);
    expect($outreachEmailCampaign->rotation_enabled)->toBeTrue();
    expect($outreachEmailCampaign->sequence_steps[0]['action'])->toBe('send_email');
    expect($outreachEmailCampaign->sequence_steps[0]['subject'])->toBe('Quick question for {{first_name}}');
});
