<?php

use VentureDrake\LaravelCrm\Contracts\SmsGatewayInterface;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\AndroidGatewayDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\ClickSendDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\CustomHttpDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TelnyxDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TwilioDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TwilioWhatsAppDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\WhatsAppCloudDriver;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;

test('sms manager returns null active driver when nothing is configured', function () {
    $manager = app(SmsManager::class);

    expect($manager->activeDriverKey())->toBeNull();
    expect($manager->isConfigured())->toBeFalse();
    expect($manager->defaultFrom())->toBeNull();

    expect(fn () => $manager->driver())->toThrow(InvalidArgumentException::class, 'No SMS gateway driver is configured.');

    $send = $manager->send('+15550001234', 'Hello');
    expect($send->ok)->toBeFalse();
    expect($send->error)->toContain('No SMS gateway driver');

    $verify = $manager->verify();
    expect($verify->ok)->toBeFalse();
    expect($verify->error)->toContain('No SMS gateway driver');
});

test('sms manager falls back to clicksend only when legacy clicksend settings exist and sms_driver is unset', function () {
    $settings = app(SettingService::class);
    $settings->set('clicksend_username', 'legacy-user');
    $settings->set('clicksend_api_key', 'legacy-key');
    $settings->forgetCache();

    $manager = app(SmsManager::class);

    expect($manager->activeDriverKey())->toBe(SmsManager::DRIVER_CLICKSEND);
    expect($manager->driver())->toBeInstanceOf(ClickSendDriver::class);
    expect($manager->isConfigured())->toBeTrue();
    expect(app(SmsGatewayInterface::class))->toBeInstanceOf(ClickSendDriver::class);
});

test('sms manager respects explicit sms_driver over legacy clicksend settings', function () {
    $settings = app(SettingService::class);
    $settings->set('clicksend_username', 'legacy-user');
    $settings->set('clicksend_api_key', 'legacy-key');
    $settings->set('sms_driver', 'telnyx');
    $settings->set('sms_telnyx_api_key', 'KEY_123');
    $settings->set('sms_telnyx_default_from', '+15551112222');
    $settings->forgetCache();

    $manager = app(SmsManager::class);

    expect($manager->activeDriverKey())->toBe(SmsManager::DRIVER_TELNYX);
    expect($manager->driver())->toBeInstanceOf(TelnyxDriver::class);
    expect($manager->defaultFrom())->toBe('+15551112222');
    expect(app(SmsGatewayInterface::class))->toBeInstanceOf(TelnyxDriver::class);
});

test('sms manager resolves all five drivers by name and rejects unknown drivers', function () {
    $manager = app(SmsManager::class);

    expect($manager->driver('android'))->toBeInstanceOf(AndroidGatewayDriver::class);
    expect($manager->driver('telnyx'))->toBeInstanceOf(TelnyxDriver::class);
    expect($manager->driver('twilio'))->toBeInstanceOf(TwilioDriver::class);
    expect($manager->driver('custom_http'))->toBeInstanceOf(CustomHttpDriver::class);
    expect($manager->driver('clicksend'))->toBeInstanceOf(ClickSendDriver::class);
    expect($manager->driver('whatsapp_cloud'))->toBeInstanceOf(WhatsAppCloudDriver::class);
    expect($manager->driver('twilio_whatsapp'))->toBeInstanceOf(TwilioWhatsAppDriver::class);

    expect(array_keys($manager->availableDrivers()))->toBe([
        'android',
        'telnyx',
        'twilio',
        'custom_http',
        'clicksend',
        'whatsapp_cloud',
        'twilio_whatsapp',
    ]);

    expect(fn () => $manager->driver('pigeon'))->toThrow(InvalidArgumentException::class, 'Unsupported SMS gateway driver [pigeon].');
});

test('sms manager refresh clears cached settings and driver instances', function () {
    $settings = app(SettingService::class);
    $settings->set('sms_driver', 'twilio');
    $settings->forgetCache();

    $manager = app(SmsManager::class);
    expect($manager->driver())->toBeInstanceOf(TwilioDriver::class);

    $settings->set('sms_driver', 'android');
    $manager->refresh();

    expect($manager->driver())->toBeInstanceOf(AndroidGatewayDriver::class);
});
