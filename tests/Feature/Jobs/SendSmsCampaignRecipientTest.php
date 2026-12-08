<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Jobs\SendSmsCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsCampaignRecipient;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;

function makeSmsRecipient(bool $subscribed = true, ?string $campaignFrom = null): SmsCampaignRecipient
{
    $person = Person::create([
        'first_name' => 'Jane',
        'last_name' => 'Doe',
    ]);

    $phone = Phone::create([
        'number' => '+15551234567',
        'type' => 'mobile',
        'primary' => true,
        'subscribed' => $subscribed,
        'phoneable_type' => Person::class,
        'phoneable_id' => $person->id,
    ]);

    $campaign = SmsCampaign::create([
        'name' => 'Launch Update',
        'body' => 'Hi {first_name}, welcome!',
        'from' => $campaignFrom,
        'status' => 'sending',
        'total_recipients' => 1,
    ]);

    return SmsCampaignRecipient::create([
        'sms_campaign_id' => $campaign->id,
        'phone_id' => $phone->id,
        'person_id' => $person->id,
        'tracking_token' => 'track-'.bin2hex(random_bytes(8)),
        'status' => 'pending',
    ]);
}

test('job sends via configured telnyx driver and records provider columns without clicksend_message_id', function () {
    $settings = app(SettingService::class);
    $settings->set('sms_driver', 'telnyx');
    $settings->set('sms_telnyx_api_key', 'KEY_telnyx_job');
    $settings->set('sms_telnyx_default_from', '+15550009999');
    $settings->forgetCache();

    Http::fake([
        'https://api.telnyx.com/v2/messages' => Http::response([
            'data' => [
                'id' => 'telnyx-job-msg-42',
                'to' => [['status' => 'queued']],
            ],
        ], 200),
    ]);

    $recipient = makeSmsRecipient();

    (new SendSmsCampaignRecipient($recipient))->handle(app(SmsManager::class));

    $fresh = $recipient->fresh();
    expect($fresh->status)->toBe('sent');
    expect($fresh->sent_at)->not->toBeNull();
    expect($fresh->provider)->toBe('telnyx');
    expect($fresh->provider_message_id)->toBe('telnyx-job-msg-42');
    expect($fresh->clicksend_message_id)->toBeNull();
    expect($fresh->campaign->fresh()->sent_count)->toBe(1);
});

test('job sends via legacy clicksend fallback and populates both provider_message_id and clicksend_message_id', function () {
    $settings = app(SettingService::class);
    $settings->set('clicksend_username', 'legacy-user');
    $settings->set('clicksend_api_key', 'legacy-key');
    $settings->set('clicksend_default_from', 'LegacyCRM');
    $settings->forgetCache();

    Http::fake([
        'rest.clicksend.com/v3/sms/send' => Http::response([
            'data' => ['messages' => [['status' => 'SUCCESS', 'message_id' => 'cs-legacy-7']]],
        ], 200),
    ]);

    $recipient = makeSmsRecipient();

    (new SendSmsCampaignRecipient($recipient))->handle(app(SmsManager::class));

    $fresh = $recipient->fresh();
    expect($fresh->status)->toBe('sent');
    expect($fresh->provider)->toBe('clicksend');
    expect($fresh->provider_message_id)->toBe('cs-legacy-7');
    expect($fresh->clicksend_message_id)->toBe('cs-legacy-7');
    expect($fresh->campaign->fresh()->sent_count)->toBe(1);
});

test('job marks recipient failed and records provider on gateway error', function () {
    $settings = app(SettingService::class);
    $settings->set('sms_driver', 'twilio');
    $settings->set('sms_twilio_account_sid', 'AC111');
    $settings->set('sms_twilio_auth_token', 'tok-bad');
    $settings->set('sms_twilio_default_from', '+15550008888');
    $settings->forgetCache();

    Http::fake([
        'https://api.twilio.com/2010-04-01/Accounts/AC111/Messages.json' => Http::response([
            'message' => 'Invalid To Phone Number',
        ], 400),
    ]);

    $recipient = makeSmsRecipient();

    (new SendSmsCampaignRecipient($recipient))->handle(app(SmsManager::class));

    $fresh = $recipient->fresh();
    expect($fresh->status)->toBe('failed');
    expect($fresh->provider)->toBe('twilio');
    expect($fresh->provider_message_id)->toBeNull();
    expect($fresh->error)->toBe('Invalid To Phone Number');
    expect($fresh->campaign->fresh()->failed_count)->toBe(1);
});

test('job skips unsubscribed phone without making http requests', function () {
    Http::fake();

    $recipient = makeSmsRecipient(subscribed: false);

    (new SendSmsCampaignRecipient($recipient))->handle(app(SmsManager::class));

    $fresh = $recipient->fresh();
    expect($fresh->status)->toBe('skipped');
    expect($fresh->error)->toContain('unsubscribed');
    Http::assertNothingSent();
});
