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

class TwilioDriver implements SmsGatewayInterface
{
    private const BASE_URL = 'https://api.twilio.com/2010-04-01';

    public function __construct(private SettingService $settingService) {}

    public function key(): string
    {
        return 'twilio';
    }

    public function label(): string
    {
        return 'Twilio';
    }

    public function accountSid(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_account_sid') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function authToken(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_auth_token') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function defaultFrom(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_default_from') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function messagingServiceSid(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_messaging_service_sid') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function isConfigured(): bool
    {
        return $this->accountSid() !== null && $this->authToken() !== null;
    }

    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult
    {
        if (! $this->isConfigured()) {
            return SmsSendResult::failure($this->key(), 'Twilio credentials not configured');
        }

        $sender = $from !== null && trim($from) !== '' ? trim($from) : $this->defaultFrom();
        $messagingServiceSid = $this->messagingServiceSid();

        if ($sender === null && $messagingServiceSid === null) {
            return SmsSendResult::failure($this->key(), 'Twilio requires a From number or Messaging Service SID');
        }

        $payload = [
            'To' => $to,
            'Body' => $body,
        ];

        if ($sender !== null) {
            $payload['From'] = $sender;
        } else {
            $payload['MessagingServiceSid'] = $messagingServiceSid;
        }

        $accountSid = rawurlencode((string) $this->accountSid());

        try {
            $response = $this->request()
                ->asForm()
                ->post(self::BASE_URL.'/Accounts/'.$accountSid.'/Messages.json', $payload);
        } catch (Throwable $e) {
            return SmsSendResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsSendResult::failure($this->key(), $this->extractError($response));
        }

        $sid = $response->json('sid');
        $status = $response->json('status') ?? 'queued';

        return SmsSendResult::success(
            provider: $this->key(),
            messageId: is_scalar($sid) ? (string) $sid : null,
            status: is_scalar($status) ? (string) $status : 'queued',
        );
    }

    public function verify(): SmsVerifyResult
    {
        if (! $this->isConfigured()) {
            return SmsVerifyResult::failure($this->key(), 'Twilio credentials not configured');
        }

        $accountSid = rawurlencode((string) $this->accountSid());

        try {
            $response = $this->request()->get(self::BASE_URL.'/Accounts/'.$accountSid.'.json');
        } catch (Throwable $e) {
            return SmsVerifyResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsVerifyResult::failure($this->key(), $this->extractError($response));
        }

        return SmsVerifyResult::success(
            provider: $this->key(),
            message: 'Twilio credentials verified',
            meta: array_filter([
                'friendly_name' => $response->json('friendly_name'),
                'status' => $response->json('status'),
            ]),
        );
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth((string) $this->accountSid(), (string) $this->authToken())
            ->acceptJson()
            ->timeout(15);
    }

    private function extractError(Response $response): string
    {
        $message = $response->json('message');
        if (is_string($message) && trim($message) !== '') {
            return $message;
        }

        return 'HTTP '.$response->status();
    }
}
