<?php

use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Settings\Integrations\Sms\SmsProviderConnect;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;

test('saving telnyx credentials encrypts secret at rest, masks preview, and verifies connection', function () {
    $this->actingAsUserWithPermissions(['view crm integrations', 'edit crm settings']);

    Http::fake([
        'https://api.telnyx.com/v2/balance' => Http::response([
            'data' => ['balance' => '42.50', 'currency' => 'USD'],
        ], 200),
    ]);

    Livewire::test(SmsProviderConnect::class)
        ->set('driver', SmsManager::DRIVER_TELNYX)
        ->set('telnyx_api_key_input', 'KEY01_SUPER_SECRET_9876')
        ->set('telnyx_default_from', '+15551112222')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('telnyx_api_key_input', null)
        ->assertSet('has_telnyx_api_key', true)
        ->assertSet('telnyx_api_key_mask', '••••••••9876')
        ->assertSet('verified', true)
        ->assertSet('balance', 42.5)
        ->assertSet('isConfigured', true);

    $rawStored = Setting::where('name', 'sms_telnyx_api_key')->value('value');
    expect($rawStored)->toStartWith(SettingService::ENCRYPTED_PREFIX);
    expect($rawStored)->not->toContain('KEY01_SUPER_SECRET_9876');

    $settings = app(SettingService::class);
    $settings->forgetCache();
    expect($settings->get('sms_telnyx_api_key'))->toBe('KEY01_SUPER_SECRET_9876');

    $manager = app(SmsManager::class);
    $manager->refresh();
    expect($manager->activeDriverKey())->toBe(SmsManager::DRIVER_TELNYX);
    expect($manager->isConfigured())->toBeTrue();
    expect($manager->defaultFrom())->toBe('+15551112222');
});

test('saving android textbee credentials verifies connection and keeps secret masked on reload', function () {
    $this->actingAsUserWithPermissions(['view crm integrations', 'edit crm settings']);

    Http::fake([
        'https://api.textbee.dev/api/v1/gateway/devices/dev-42' => Http::response([
            'data' => ['id' => 'dev-42', 'enabled' => true],
        ], 200),
    ]);

    Livewire::test(SmsProviderConnect::class)
        ->set('driver', SmsManager::DRIVER_ANDROID)
        ->set('android_mode', 'textbee')
        ->set('android_device_id', 'dev-42')
        ->set('android_api_key_input', 'tb_live_key_5555')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('android_api_key_input', null)
        ->assertSet('has_android_api_key', true)
        ->assertSet('android_api_key_mask', '••••••••5555')
        ->assertSet('verified', true);

    // Re-mounting should never hydrate the raw secret into the input property
    Livewire::test(SmsProviderConnect::class)
        ->assertSet('driver', SmsManager::DRIVER_ANDROID)
        ->assertSet('android_api_key_input', null)
        ->assertSet('has_android_api_key', true)
        ->assertSet('android_api_key_mask', '••••••••5555');
});

test('verifyConnection and sendTestSms return immediate success and error feedback', function () {
    $this->actingAsUserWithPermissions(['view crm integrations', 'edit crm settings']);

    $settings = app(SettingService::class);
    $settings->set('sms_driver', SmsManager::DRIVER_TELNYX);
    $settings->setEncrypted('sms_telnyx_api_key', 'KEY01_TEST_1234');
    $settings->set('sms_telnyx_default_from', '+15551112222');
    $settings->forgetCache();

    Http::fake([
        'https://api.telnyx.com/v2/balance' => Http::response([
            'data' => ['balance' => '18.25', 'currency' => 'USD'],
        ], 200),
        'https://api.telnyx.com/v2/messages' => Http::sequence()
            ->push(['data' => ['id' => 'msg_test_001', 'to' => [['status' => 'queued']]]], 200)
            ->push(['errors' => [['detail' => 'Invalid destination number']]], 422),
    ]);

    Livewire::test(SmsProviderConnect::class)
        ->call('verifyConnection')
        ->assertSet('verified', true)
        ->assertSet('balance', 18.25)
        ->set('test_to', '+15559998888')
        ->set('test_message', 'Hello from test suite')
        ->call('sendTestSms')
        ->assertSet('testResult.ok', true)
        ->assertSet('testResult.message_id', 'msg_test_001')
        ->set('test_to', 'invalid')
        ->call('sendTestSms')
        ->assertSet('testResult.ok', false)
        ->assertSet('testResult.message', 'Invalid destination number');
});

test('disconnect removes stored credentials and clears active sms provider', function () {
    $this->actingAsUserWithPermissions(['view crm integrations', 'edit crm settings']);

    $settings = app(SettingService::class);
    $settings->set('sms_driver', SmsManager::DRIVER_TWILIO);
    $settings->set('sms_twilio_account_sid', 'AC1234567890');
    $settings->setEncrypted('sms_twilio_auth_token', 'twilio_secret_4321');
    $settings->set('sms_twilio_default_from', '+15550001111');
    $settings->forgetCache();

    Livewire::test(SmsProviderConnect::class)
        ->assertSet('isConfigured', true)
        ->call('disconnect')
        ->assertSet('isConfigured', false)
        ->assertSet('verified', false)
        ->assertSet('has_twilio_auth_token', false);

    $manager = app(SmsManager::class);
    $manager->refresh();
    expect($manager->activeDriverKey())->toBeNull();
    expect($manager->isConfigured())->toBeFalse();
});

test('legacy clicksend integration route redirects to unified sms integration route', function () {
    $this->actingAsUserWithPermissions(['view crm integrations', 'edit crm settings']);

    $this->get(route('laravel-crm.integrations.clicksend'))
        ->assertRedirect(route('laravel-crm.integrations.sms'));
});

test('unauthorized user cannot save, verify, test-send, or disconnect sms provider', function () {
    $this->actingAsUserWithPermissions(['view crm integrations']);

    foreach (['save', 'verifyConnection', 'sendTestSms', 'disconnect'] as $action) {
        Livewire::test(SmsProviderConnect::class)
            ->call($action)
            ->assertForbidden();
    }
});
