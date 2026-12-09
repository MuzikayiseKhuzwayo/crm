<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Jobs\SendSmsCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsCampaignRecipient;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TwilioWhatsAppDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\WhatsAppCloudDriver;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;

function setWhatsAppSetting(string $key, ?string $value): void
{
    app(SettingService::class)->set($key, $value);
    app(SettingService::class)->forgetCache();
}

test('WhatsAppCloudDriver sends free-form text, approved template messages, and verifies', function () {
    $driver = new WhatsAppCloudDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeFalse();

    setWhatsAppSetting('sms_whatsapp_cloud_phone_number_id', '10987654321');
    setWhatsAppSetting('sms_whatsapp_cloud_access_token', 'EAAG-test-token');

    expect($driver->isConfigured())->toBeTrue();

    Http::fake([
        'https://graph.facebook.com/v21.0/10987654321/messages' => function ($request) {
            expect($request->header('Authorization'))->toBe(['Bearer EAAG-test-token']);
            $data = $request->data();
            expect($data['messaging_product'])->toBe('whatsapp');
            expect($data['to'])->toBe('27821234567');

            if ($data['type'] === 'template') {
                expect($data['template']['name'])->toBe('outreach_intro');
                expect($data['template']['language']['code'])->toBe('en_US');
                expect($data['template']['components'][0]['parameters'][0]['text'])->toBe('Hello from template');

                return Http::response(['messages' => [['id' => 'wamid.tpl.1']]], 200);
            }

            expect($data['type'])->toBe('text');
            expect($data['text']['body'])->toBe('Hello WhatsApp');

            return Http::response(['messages' => [['id' => 'wamid.txt.1']]], 200);
        },
        'https://graph.facebook.com/v21.0/10987654321*' => Http::response([
            'verified_name' => 'Techfusion Automata',
            'display_phone_number' => '+27 82 123 4567',
            'quality_rating' => 'GREEN',
        ], 200),
    ]);

    $textResult = $driver->send('+27 82 123 4567', 'Hello WhatsApp');
    expect($textResult->ok)->toBeTrue();
    expect($textResult->provider)->toBe('whatsapp_cloud');
    expect($textResult->messageId)->toBe('wamid.txt.1');

    $templateResult = $driver->send('+27821234567', 'Hello from template', null, [
        'template_name' => 'outreach_intro',
        'template_language' => 'en_US',
    ]);
    expect($templateResult->ok)->toBeTrue();
    expect($templateResult->messageId)->toBe('wamid.tpl.1');

    $verify = $driver->verify();
    expect($verify->ok)->toBeTrue();
    expect($verify->meta['verified_name'])->toBe('Techfusion Automata');
});

test('TwilioWhatsAppDriver prefixes whatsapp addresses, supports ContentSid templates, and verifies', function () {
    setWhatsAppSetting('sms_twilio_account_sid', 'AC12345');
    setWhatsAppSetting('sms_twilio_auth_token', 'twilio-secret');
    setWhatsAppSetting('sms_twilio_whatsapp_default_from', '+14155238886');

    $driver = new TwilioWhatsAppDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeTrue();

    Http::fake([
        'https://api.twilio.com/2010-04-01/Accounts/AC12345/Messages.json' => function ($request) {
            $data = $request->data();
            expect($data['To'])->toBe('whatsapp:+27820001111');
            expect($data['From'])->toBe('whatsapp:+14155238886');

            if (isset($data['ContentSid'])) {
                expect($data['ContentSid'])->toBe('HX99999');

                return Http::response(['sid' => 'SM-wa-tpl', 'status' => 'queued'], 201);
            }

            expect($data['Body'])->toBe('Hi via Twilio WA');

            return Http::response(['sid' => 'SM-wa-txt', 'status' => 'queued'], 201);
        },
        'https://api.twilio.com/2010-04-01/Accounts/AC12345.json' => Http::response([
            'friendly_name' => 'Techfusion Twilio',
            'status' => 'active',
        ], 200),
    ]);

    $res = $driver->send('+27820001111', 'Hi via Twilio WA');
    expect($res->ok)->toBeTrue();
    expect($res->provider)->toBe('twilio_whatsapp');
    expect($res->messageId)->toBe('SM-wa-txt');

    $tplRes = $driver->send('whatsapp:+27820001111', 'Template body', null, ['content_sid' => 'HX99999']);
    expect($tplRes->ok)->toBeTrue();
    expect($tplRes->messageId)->toBe('SM-wa-tpl');

    expect($driver->verify()->ok)->toBeTrue();
});

test('SendSmsCampaignRecipient respects per-campaign WhatsApp driver override over global SMS driver', function () {
    setWhatsAppSetting('sms_driver', SmsManager::DRIVER_TWILIO);
    setWhatsAppSetting('sms_whatsapp_cloud_phone_number_id', '999888777');
    setWhatsAppSetting('sms_whatsapp_cloud_access_token', 'wa-token-xyz');

    Http::fake([
        'https://graph.facebook.com/v21.0/999888777/messages' => Http::response([
            'messages' => [['id' => 'wamid.campaign.1']],
        ], 200),
    ]);

    $person = Person::create(['first_name' => 'Lebo', 'last_name' => 'Mokoena']);
    $phone = Phone::create([
        'number' => '+27829998888',
        'type' => 'mobile',
        'primary' => true,
        'subscribed' => true,
        'phoneable_type' => Person::class,
        'phoneable_id' => $person->id,
    ]);

    $campaign = SmsCampaign::create([
        'name' => 'WhatsApp Follow-up',
        'body' => 'Hi {{first_name}}, checking in!',
        'driver' => SmsManager::DRIVER_WHATSAPP_CLOUD,
        'status' => 'sending',
    ]);

    $recipient = SmsCampaignRecipient::create([
        'sms_campaign_id' => $campaign->id,
        'phone_id' => $phone->id,
        'person_id' => $person->id,
        'number' => '+27829998888',
        'status' => 'pending',
    ]);

    (new SendSmsCampaignRecipient($recipient))->handle(app(SmsManager::class));

    $recipient->refresh();
    expect($recipient->status)->toBe('sent');
    expect($recipient->provider)->toBe(SmsManager::DRIVER_WHATSAPP_CLOUD);
    expect($recipient->provider_message_id)->toBe('wamid.campaign.1');
});
