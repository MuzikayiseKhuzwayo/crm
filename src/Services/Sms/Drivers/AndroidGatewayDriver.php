<?php

namespace VentureDrake\LaravelCrm\Services\Sms\Drivers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;
use VentureDrake\LaravelCrm\Contracts\SmsGatewayInterface;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Support\Sms\SmsSendResult;
use VentureDrake\LaravelCrm\Support\Sms\SmsVerifyResult;

class AndroidGatewayDriver implements SmsGatewayInterface
{
    public const MODE_TEXTBEE = 'textbee';

    public const MODE_SELF_HOSTED = 'self_hosted';

    public const MODE_TRACCAR = 'traccar';

    private const DEFAULT_TEXTBEE_BASE_URL = 'https://api.textbee.dev';

    public function __construct(private SettingService $settingService) {}

    public function key(): string
    {
        return 'android';
    }

    public function label(): string
    {
        return 'Android SMS Gateway';
    }

    public function mode(): string
    {
        $mode = strtolower(trim((string) ($this->settingService->get('sms_android_mode') ?? '')));

        return in_array($mode, [self::MODE_TEXTBEE, self::MODE_SELF_HOSTED, self::MODE_TRACCAR], true)
            ? $mode
            : self::MODE_TEXTBEE;
    }

    public function baseUrl(): ?string
    {
        $url = trim((string) ($this->settingService->get('sms_android_base_url') ?? ''));

        if ($url === '' && $this->mode() === self::MODE_TEXTBEE) {
            return self::DEFAULT_TEXTBEE_BASE_URL;
        }

        return $url !== '' ? rtrim($url, '/') : null;
    }

    public function deviceId(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_android_device_id') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function apiKey(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_android_api_key') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function username(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_android_username') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function password(): ?string
    {
        $value = (string) ($this->settingService->get('sms_android_password') ?? '');

        return $value !== '' ? $value : null;
    }

    public function defaultFrom(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_android_default_from') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function isConfigured(): bool
    {
        return match ($this->mode()) {
            self::MODE_TEXTBEE => $this->baseUrl() !== null && $this->deviceId() !== null && $this->apiKey() !== null,
            self::MODE_TRACCAR => $this->baseUrl() !== null && $this->apiKey() !== null,
            self::MODE_SELF_HOSTED => $this->baseUrl() !== null && (
                $this->apiKey() !== null || ($this->username() !== null && $this->password() !== null)
            ),
        };
    }

    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult
    {
        if (! $this->isConfigured()) {
            return SmsSendResult::failure($this->key(), 'Android SMS Gateway is not configured');
        }

        $mode = $this->mode();
        $baseUrl = (string) $this->baseUrl();
        $sender = $from !== null && trim($from) !== '' ? trim($from) : $this->defaultFrom();

        try {
            $response = match ($mode) {
                self::MODE_TEXTBEE => $this->requestForMode($mode)->post(
                    $baseUrl.'/api/v1/gateway/devices/'.rawurlencode((string) $this->deviceId()).'/send-sms',
                    [
                        'recipients' => [$to],
                        'message' => $body,
                    ],
                ),
                self::MODE_TRACCAR => $this->requestForMode($mode)->post($baseUrl, [
                    'to' => $to,
                    'message' => $body,
                ]),
                self::MODE_SELF_HOSTED => $this->requestForMode($mode)->post(
                    $baseUrl.'/message',
                    array_filter([
                        'message' => $body,
                        'phoneNumbers' => [$to],
                        'simNumber' => ($sender !== null && ctype_digit($sender)) ? (int) $sender : null,
                    ], fn ($value) => $value !== null),
                ),
            };
        } catch (Throwable $e) {
            return SmsSendResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsSendResult::failure($this->key(), $this->extractError($response));
        }

        $messageId = $this->extractMessageId($response);
        $status = $response->json('data.status') ?? $response->json('status') ?? $response->json('state') ?? 'queued';

        return SmsSendResult::success(
            provider: $this->key(),
            messageId: $messageId,
            status: is_scalar($status) ? (string) $status : 'queued',
            meta: ['mode' => $mode],
        );
    }

    public function verify(): SmsVerifyResult
    {
        if (! $this->isConfigured()) {
            return SmsVerifyResult::failure($this->key(), 'Android SMS Gateway is not configured');
        }

        $mode = $this->mode();
        $baseUrl = (string) $this->baseUrl();

        try {
            $response = match ($mode) {
                self::MODE_TEXTBEE => $this->requestForMode($mode)->get(
                    $baseUrl.'/api/v1/gateway/devices/'.rawurlencode((string) $this->deviceId())
                ),
                self::MODE_TRACCAR => $this->requestForMode($mode)->get($baseUrl),
                self::MODE_SELF_HOSTED => $this->requestForMode($mode)->get($baseUrl.'/health'),
            };
        } catch (Throwable $e) {
            return SmsVerifyResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsVerifyResult::failure($this->key(), $this->extractError($response));
        }

        return SmsVerifyResult::success(
            provider: $this->key(),
            message: 'Android SMS Gateway verified',
            meta: ['mode' => $mode],
        );
    }

    private function requestForMode(string $mode): PendingRequest
    {
        $request = Http::acceptJson()->asJson()->timeout(15);

        if ($mode === self::MODE_TEXTBEE) {
            return $request->withHeaders([
                'x-api-key' => (string) $this->apiKey(),
            ]);
        }

        if ($mode === self::MODE_TRACCAR) {
            return $request->withHeaders([
                'Authorization' => (string) $this->apiKey(),
            ]);
        }

        if ($this->username() !== null && $this->password() !== null) {
            return $request->withBasicAuth((string) $this->username(), (string) $this->password());
        }

        return $request->withToken((string) $this->apiKey());
    }

    private function extractMessageId(Response $response): ?string
    {
        foreach (['data.smsBatchId', 'data._id', 'data.id', 'smsBatchId', 'id', 'message_id', 'messageId'] as $path) {
            $value = $response->json($path);
            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    private function extractError(Response $response): string
    {
        foreach (['message', 'error', 'data.message', 'detail'] as $path) {
            $value = $response->json($path);
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return 'HTTP '.$response->status();
    }
}
