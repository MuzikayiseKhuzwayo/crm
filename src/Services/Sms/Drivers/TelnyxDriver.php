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

class TelnyxDriver implements SmsGatewayInterface
{
    private const BASE_URL = 'https://api.telnyx.com/v2';

    public function __construct(private SettingService $settingService) {}

    public function key(): string
    {
        return 'telnyx';
    }

    public function label(): string
    {
        return 'Telnyx';
    }

    public function apiKey(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_telnyx_api_key') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function messagingProfileId(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_telnyx_messaging_profile_id') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function defaultFrom(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_telnyx_default_from') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== null
            && ($this->defaultFrom() !== null || $this->messagingProfileId() !== null);
    }

    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult
    {
        if ($this->apiKey() === null) {
            return SmsSendResult::failure($this->key(), 'Telnyx credentials not configured');
        }

        $sender = $from !== null && trim($from) !== '' ? trim($from) : $this->defaultFrom();
        $profileId = $this->messagingProfileId();

        if ($sender === null && $profileId === null) {
            return SmsSendResult::failure($this->key(), 'Telnyx requires a From number or Messaging Profile ID');
        }

        $payload = [
            'to' => $to,
            'text' => $body,
        ];

        if ($sender !== null) {
            $payload['from'] = $sender;
        }

        if ($profileId !== null) {
            $payload['messaging_profile_id'] = $profileId;
        }

        try {
            $response = $this->request()->post(self::BASE_URL.'/messages', $payload);
        } catch (Throwable $e) {
            return SmsSendResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsSendResult::failure($this->key(), $this->extractError($response));
        }

        $messageId = $response->json('data.id');
        $status = $response->json('data.to.0.status') ?? 'queued';

        return SmsSendResult::success(
            provider: $this->key(),
            messageId: is_scalar($messageId) ? (string) $messageId : null,
            status: is_scalar($status) ? (string) $status : 'queued',
        );
    }

    public function verify(): SmsVerifyResult
    {
        if ($this->apiKey() === null) {
            return SmsVerifyResult::failure($this->key(), 'Telnyx credentials not configured');
        }

        try {
            $response = $this->request()->get(self::BASE_URL.'/balance');
        } catch (Throwable $e) {
            return SmsVerifyResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsVerifyResult::failure($this->key(), $this->extractError($response));
        }

        $rawBalance = $response->json('data.balance');
        $balance = is_numeric($rawBalance) ? (float) $rawBalance : null;
        $currency = $response->json('data.currency');

        return SmsVerifyResult::success(
            provider: $this->key(),
            message: 'Telnyx credentials verified',
            balance: $balance,
            meta: array_filter(['currency' => is_string($currency) ? $currency : null]),
        );
    }

    private function request(): PendingRequest
    {
        return Http::withToken((string) $this->apiKey())
            ->acceptJson()
            ->asJson()
            ->timeout(15);
    }

    private function extractError(Response $response): string
    {
        $detail = $response->json('errors.0.detail');
        if (is_string($detail) && trim($detail) !== '') {
            return $detail;
        }

        $title = $response->json('errors.0.title');
        if (is_string($title) && trim($title) !== '') {
            return $title;
        }

        return 'HTTP '.$response->status();
    }
}
