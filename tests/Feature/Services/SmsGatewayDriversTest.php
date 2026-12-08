<?php

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Services\ClickSendService;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\AndroidGatewayDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\ClickSendDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\CustomHttpDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TelnyxDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TwilioDriver;
use VentureDrake\LaravelCrm\Support\Sms\SmsSendResult;
use VentureDrake\LaravelCrm\Support\Sms\SmsVerifyResult;

function setSmsSetting(string $key, ?string $value): void
{
    app(SettingService::class)->set($key, $value);
    app(SettingService::class)->forgetCache();
}

test('sms result dtos serialize cleanly', function () {
    $sendOk = SmsSendResult::success('telnyx', 'msg-1', 'queued', ['segments' => 1]);
    expect($sendOk->ok)->toBeTrue();
    expect($sendOk->toArray())->toBe([
        'ok' => true,
        'provider' => 'telnyx',
        'message_id' => 'msg-1',
        'status' => 'queued',
        'error' => null,
        'meta' => ['segments' => 1],
    ]);

    $verifyFail = SmsVerifyResult::failure('twilio', 'Invalid credentials');
    expect($verifyFail->ok)->toBeFalse();
    expect($verifyFail->toArray()['error'])->toBe('Invalid credentials');
});

// ---------------------------------------------------------------------------
// AndroidGatewayDriver
// ---------------------------------------------------------------------------

test('android driver textbee sends and verifies successfully', function () {
    $driver = new AndroidGatewayDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeFalse();
    expect($driver->send('+15550001111', 'Hello')->ok)->toBeFalse();
    expect($driver->verify()->ok)->toBeFalse();

    setSmsSetting('sms_android_mode', 'textbee');
    setSmsSetting('sms_android_device_id', 'dev-42');
    setSmsSetting('sms_android_api_key', 'tb-secret-key');

    expect($driver->isConfigured())->toBeTrue();

    Http::fake([
        'https://api.textbee.dev/api/v1/gateway/devices/dev-42/send-sms' => function ($request) {
            expect($request->header('x-api-key'))->toBe(['tb-secret-key']);
            expect($request->data())->toBe([
                'recipients' => ['+15550001111'],
                'message' => 'Hello TextBee',
            ]);

            return Http::response([
                'data' => ['smsBatchId' => 'batch-999', 'status' => 'PENDING'],
            ], 201);
        },
        'https://api.textbee.dev/api/v1/gateway/devices/dev-42' => function ($request) {
            expect($request->header('x-api-key'))->toBe(['tb-secret-key']);

            return Http::response(['data' => ['_id' => 'dev-42', 'enabled' => true]], 200);
        },
    ]);

    $send = $driver->send('+15550001111', 'Hello TextBee');
    expect($send->ok)->toBeTrue();
    expect($send->provider)->toBe('android');
    expect($send->messageId)->toBe('batch-999');
    expect($send->status)->toBe('PENDING');

    $verify = $driver->verify();
    expect($verify->ok)->toBeTrue();
    expect($verify->provider)->toBe('android');
});

test('android driver textbee handles api errors', function () {
    setSmsSetting('sms_android_mode', 'textbee');
    setSmsSetting('sms_android_device_id', 'dev-42');
    setSmsSetting('sms_android_api_key', 'bad-key');

    Http::fake([
        'https://api.textbee.dev/api/v1/gateway/devices/dev-42/send-sms' => Http::response(['message' => 'Invalid API key'], 401),
        'https://api.textbee.dev/api/v1/gateway/devices/dev-42' => Http::response(['message' => 'Unauthorized'], 401),
    ]);

    $driver = new AndroidGatewayDriver(app(SettingService::class));

    $send = $driver->send('+15550001111', 'Hi');
    expect($send->ok)->toBeFalse();
    expect($send->error)->toBe('Invalid API key');

    $verify = $driver->verify();
    expect($verify->ok)->toBeFalse();
    expect($verify->error)->toBe('Unauthorized');
});

test('android driver self hosted supports basic auth and health verify', function () {
    setSmsSetting('sms_android_mode', 'self_hosted');
    setSmsSetting('sms_android_base_url', 'https://sms.example.local/3rdparty/v1/');
    setSmsSetting('sms_android_username', 'gwuser');
    setSmsSetting('sms_android_password', 'gwpass');
    setSmsSetting('sms_android_default_from', '2');

    Http::fake([
        'https://sms.example.local/3rdparty/v1/message' => function ($request) {
            expect($request->header('Authorization')[0])->toStartWith('Basic ');
            expect($request->data())->toBe([
                'message' => 'Local hello',
                'phoneNumbers' => ['+15550002222'],
                'simNumber' => 2,
            ]);

            return Http::response(['id' => 'sh-101', 'state' => 'Pending'], 202);
        },
        'https://sms.example.local/3rdparty/v1/health' => Http::response(['status' => 'ok'], 200),
    ]);

    $driver = new AndroidGatewayDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeTrue();

    $send = $driver->send('+15550002222', 'Local hello');
    expect($send->ok)->toBeTrue();
    expect($send->messageId)->toBe('sh-101');
    expect($send->status)->toBe('Pending');

    expect($driver->verify()->ok)->toBeTrue();
});

test('android driver traccar mode sends and verifies with authorization header', function () {
    setSmsSetting('sms_android_mode', 'traccar');
    setSmsSetting('sms_android_base_url', 'https://traccar.example.local:8082');
    setSmsSetting('sms_android_api_key', 'traccar-token-123');

    Http::fake([
        'https://traccar.example.local:8082' => function ($request) {
            expect($request->header('Authorization'))->toBe(['traccar-token-123']);

            if ($request->method() === 'POST') {
                expect($request->data())->toBe([
                    'to' => '+15550003333',
                    'message' => 'Traccar alert',
                ]);

                return Http::response(['id' => 'tr-77'], 200);
            }

            return Http::response(['status' => 'ok'], 200);
        },
    ]);

    $driver = new AndroidGatewayDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeTrue();

    $send = $driver->send('+15550003333', 'Traccar alert');
    expect($send->ok)->toBeTrue();
    expect($send->messageId)->toBe('tr-77');
    expect($driver->verify()->ok)->toBeTrue();
});

// ---------------------------------------------------------------------------
// TelnyxDriver
// ---------------------------------------------------------------------------

test('telnyx driver sends and verifies successfully', function () {
    $driver = new TelnyxDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeFalse();
    expect($driver->send('+15550001234', 'Hi')->ok)->toBeFalse();
    expect($driver->verify()->ok)->toBeFalse();

    setSmsSetting('sms_telnyx_api_key', 'KEY_telnyx_123');
    setSmsSetting('sms_telnyx_default_from', '+15559990000');
    setSmsSetting('sms_telnyx_messaging_profile_id', 'prof-abc');

    expect($driver->isConfigured())->toBeTrue();

    Http::fake([
        'https://api.telnyx.com/v2/messages' => function ($request) {
            expect($request->header('Authorization'))->toBe(['Bearer KEY_telnyx_123']);
            expect($request->data())->toBe([
                'to' => '+15550001234',
                'text' => 'Hello Telnyx',
                'from' => '+15559990000',
                'messaging_profile_id' => 'prof-abc',
            ]);

            return Http::response([
                'data' => [
                    'id' => 'telnyx-msg-1',
                    'to' => [['phone_number' => '+15550001234', 'status' => 'queued']],
                ],
            ], 200);
        },
        'https://api.telnyx.com/v2/balance' => Http::response([
            'data' => ['balance' => '18.75', 'currency' => 'USD'],
        ], 200),
    ]);

    $send = $driver->send('+15550001234', 'Hello Telnyx');
    expect($send->ok)->toBeTrue();
    expect($send->provider)->toBe('telnyx');
    expect($send->messageId)->toBe('telnyx-msg-1');
    expect($send->status)->toBe('queued');

    $verify = $driver->verify();
    expect($verify->ok)->toBeTrue();
    expect($verify->balance)->toBe(18.75);
    expect($verify->meta['currency'])->toBe('USD');
});

test('telnyx driver handles api errors', function () {
    setSmsSetting('sms_telnyx_api_key', 'KEY_bad');
    setSmsSetting('sms_telnyx_default_from', '+15559990000');

    Http::fake([
        'https://api.telnyx.com/v2/messages' => Http::response([
            'errors' => [['detail' => 'Invalid destination number']],
        ], 422),
        'https://api.telnyx.com/v2/balance' => Http::response([
            'errors' => [['title' => 'Unauthorized']],
        ], 401),
    ]);

    $driver = new TelnyxDriver(app(SettingService::class));

    $send = $driver->send('not-a-number', 'Hello');
    expect($send->ok)->toBeFalse();
    expect($send->error)->toBe('Invalid destination number');

    $verify = $driver->verify();
    expect($verify->ok)->toBeFalse();
    expect($verify->error)->toBe('Unauthorized');
});

// ---------------------------------------------------------------------------
// TwilioDriver
// ---------------------------------------------------------------------------

test('twilio driver sends and verifies successfully', function () {
    $driver = new TwilioDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeFalse();
    expect($driver->send('+15550001234', 'Hi')->ok)->toBeFalse();
    expect($driver->verify()->ok)->toBeFalse();

    setSmsSetting('sms_twilio_account_sid', 'AC1234567890');
    setSmsSetting('sms_twilio_auth_token', 'twilio-secret');
    setSmsSetting('sms_twilio_default_from', '+15558887777');

    expect($driver->isConfigured())->toBeTrue();

    Http::fake([
        'https://api.twilio.com/2010-04-01/Accounts/AC1234567890/Messages.json' => function ($request) {
            expect($request->header('Authorization')[0])->toStartWith('Basic ');
            expect($request->isForm())->toBeTrue();
            expect($request->data())->toBe([
                'To' => '+15550001234',
                'Body' => 'Hello Twilio',
                'From' => '+15558887777',
            ]);

            return Http::response([
                'sid' => 'SM999999',
                'status' => 'queued',
            ], 201);
        },
        'https://api.twilio.com/2010-04-01/Accounts/AC1234567890.json' => Http::response([
            'sid' => 'AC1234567890',
            'friendly_name' => 'CRM Prod',
            'status' => 'active',
        ], 200),
    ]);

    $send = $driver->send('+15550001234', 'Hello Twilio');
    expect($send->ok)->toBeTrue();
    expect($send->provider)->toBe('twilio');
    expect($send->messageId)->toBe('SM999999');
    expect($send->status)->toBe('queued');

    $verify = $driver->verify();
    expect($verify->ok)->toBeTrue();
    expect($verify->meta['friendly_name'])->toBe('CRM Prod');
});

test('twilio driver handles missing sender and api errors', function () {
    setSmsSetting('sms_twilio_account_sid', 'AC1234567890');
    setSmsSetting('sms_twilio_auth_token', 'bad-token');

    $driver = new TwilioDriver(app(SettingService::class));

    $noSender = $driver->send('+15550001234', 'Hi');
    expect($noSender->ok)->toBeFalse();
    expect($noSender->error)->toContain('From number');

    Http::fake([
        'https://api.twilio.com/2010-04-01/Accounts/AC1234567890/Messages.json' => Http::response([
            'message' => 'Authenticate',
        ], 401),
        'https://api.twilio.com/2010-04-01/Accounts/AC1234567890.json' => Http::response([
            'message' => 'Authentication Error',
        ], 401),
    ]);

    $send = $driver->send('+15550001234', 'Hi', '+15558887777');
    expect($send->ok)->toBeFalse();
    expect($send->error)->toBe('Authenticate');

    $verify = $driver->verify();
    expect($verify->ok)->toBeFalse();
    expect($verify->error)->toBe('Authentication Error');
});

// ---------------------------------------------------------------------------
// CustomHttpDriver
// ---------------------------------------------------------------------------

test('custom http driver renders template safely, sends headers, and extracts dot path message id', function () {
    $driver = new CustomHttpDriver(app(SettingService::class));
    expect($driver->isConfigured())->toBeFalse();
    expect($driver->send('+15550001234', 'Hi')->ok)->toBeFalse();
    expect($driver->verify()->ok)->toBeFalse();

    setSmsSetting('sms_custom_http_url', 'https://hooks.example.com/sms/dispatch');
    setSmsSetting('sms_custom_http_headers', json_encode(['X-Gateway-Token' => 'secret-99']));
    setSmsSetting('sms_custom_http_payload_template', json_encode([
        'recipient' => '{{to}}',
        'content' => ['text' => '{{body}}', 'sender' => '{{from}}'],
    ]));
    setSmsSetting('sms_custom_http_message_id_path', 'data.dispatch.id');
    setSmsSetting('sms_custom_http_verify_url', 'https://hooks.example.com/sms/health');
    setSmsSetting('sms_custom_http_default_from', 'AcmeCRM');

    $multilineBody = "Line 1 with \"quotes\"\nReply STOP to opt out";

    Http::fake([
        'https://hooks.example.com/sms/dispatch' => function ($request) use ($multilineBody) {
            expect($request->header('X-Gateway-Token'))->toBe(['secret-99']);
            expect($request->data())->toBe([
                'recipient' => '+15550001234',
                'content' => [
                    'text' => $multilineBody,
                    'sender' => 'AcmeCRM',
                ],
            ]);

            return Http::response([
                'data' => ['dispatch' => ['id' => 'wh-777']],
            ], 200);
        },
        'https://hooks.example.com/sms/health' => Http::response(['ok' => true], 200),
    ]);

    $send = $driver->send('+15550001234', $multilineBody);
    expect($send->ok)->toBeTrue();
    expect($send->provider)->toBe('custom_http');
    expect($send->messageId)->toBe('wh-777');

    expect($driver->verify()->ok)->toBeTrue();
});

test('custom http driver fails closed on invalid json config and http errors', function () {
    setSmsSetting('sms_custom_http_url', 'https://hooks.example.com/sms');
    setSmsSetting('sms_custom_http_headers', '{invalid-json');

    $driver = new CustomHttpDriver(app(SettingService::class));

    expect($driver->send('+15550001234', 'Hi')->error)->toContain('headers JSON');
    expect($driver->verify()->error)->toContain('headers JSON');

    setSmsSetting('sms_custom_http_headers', '{}');
    setSmsSetting('sms_custom_http_payload_template', '{bad-template');
    expect($driver->send('+15550001234', 'Hi')->error)->toContain('payload template JSON');

    setSmsSetting('sms_custom_http_payload_template', null);
    Http::fake([
        'https://hooks.example.com/sms' => Http::response(['error' => 'Gateway down'], 503),
    ]);

    $send = $driver->send('+15550001234', 'Hi');
    expect($send->ok)->toBeFalse();
    expect($send->error)->toBe('Gateway down');

    $verify = $driver->verify();
    expect($verify->ok)->toBeFalse();
    expect($verify->error)->toBe('Gateway down');
});

// ---------------------------------------------------------------------------
// ClickSendDriver
// ---------------------------------------------------------------------------

test('clicksend driver adapts existing ClickSendService for send and verify', function () {
    $driver = new ClickSendDriver(app(ClickSendService::class));
    expect($driver->isConfigured())->toBeFalse();

    setSmsSetting('clicksend_username', 'cs-user');
    setSmsSetting('clicksend_api_key', 'cs-key');
    setSmsSetting('clicksend_default_from', 'CSBrand');

    expect($driver->isConfigured())->toBeTrue();
    expect($driver->defaultFrom())->toBe('CSBrand');

    Http::fake([
        'rest.clicksend.com/v3/sms/send' => function ($request) {
            expect($request->data()['messages'][0]['custom_string'])->toBe('tok-123');

            return Http::response([
                'data' => ['messages' => [['status' => 'SUCCESS', 'message_id' => 'cs-msg-1']]],
            ], 200);
        },
        'rest.clicksend.com/v3/account' => Http::response([
            'data' => ['balance' => '12.34'],
        ], 200),
    ]);

    $send = $driver->send('+15550001234', 'Hello ClickSend', null, ['custom_string' => 'tok-123']);
    expect($send->ok)->toBeTrue();
    expect($send->provider)->toBe('clicksend');
    expect($send->messageId)->toBe('cs-msg-1');
    expect($send->status)->toBe('SUCCESS');

    $verify = $driver->verify();
    expect($verify->ok)->toBeTrue();
    expect($verify->provider)->toBe('clicksend');
    expect($verify->balance)->toBe(12.34);
});

test('clicksend driver maps api errors', function () {
    setSmsSetting('clicksend_username', 'cs-user');
    setSmsSetting('clicksend_api_key', 'cs-key');

    Http::fake([
        'rest.clicksend.com/v3/sms/send' => Http::response(['response_msg' => 'Insufficient credit'], 402),
        'rest.clicksend.com/v3/account' => Http::response(['response_msg' => 'Unauthorized'], 401),
    ]);

    $driver = new ClickSendDriver(app(ClickSendService::class));

    $send = $driver->send('+15550001234', 'Hello');
    expect($send->ok)->toBeFalse();
    expect($send->error)->toBe('Insufficient credit');

    $verify = $driver->verify();
    expect($verify->ok)->toBeFalse();
    expect($verify->error)->toBe('Unauthorized');
});
