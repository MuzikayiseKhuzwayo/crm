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

class TwilioWhatsAppDriver implements SmsGatewayInterface
{
    private const BASE_URL = 'https://api.twilio.com/2010-04-01';

    public function __construct(private SettingService $settingService) {}

    public function key(): string
    {
        return 'twilio_whatsapp';
    }

    public function label(): string
    {
        return 'Twilio WhatsApp';
    }

    public function accountSid(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_whatsapp_account_sid')
            ?? $this->settingService->get('sms_twilio_account_sid')
            ?? ''));

        return $value !== '' ? $value : null;
    }

    public function authToken(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_whatsapp_auth_token')
            ?? $this->settingService->get('sms_twilio_auth_token')
            ?? ''));

        return $value !== '' ? $value : null;
    }

    public function defaultFrom(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_whatsapp_default_from') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function contentSid(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_twilio_whatsapp_content_sid') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function isConfigured(): bool
    {
        return $this->accountSid() !== null
            && $this->authToken() !== null
            && $this->defaultFrom() !== null;
    }

    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult
    {
        if (! $this->isConfigured()) {
            return SmsSendResult::failure($this->key(), 'Twilio WhatsApp credentials not configured');
        }

        $sender = $from !== null && trim($from) !== '' ? trim($from) : $this->defaultFrom();
        if ($sender === null) {
            return SmsSendResult::failure($this->key(), 'Twilio WhatsApp requires a WhatsApp-enabled From number');
        }

        $payload = [
            'To' => $this->formatWhatsAppAddress($to),
            'From' => $this->formatWhatsAppAddress($sender),
        ];

        $contentSid = trim((string) ($options['content_sid'] ?? $this->contentSid() ?? ''));
        if ($contentSid !== '') {
            $payload['ContentSid'] = $contentSid;
            $variables = is_array($options['content_variables'] ?? null)
                ? $options['content_variables']
                : ['1' => $body];
            $payload['ContentVariables'] = json_encode($variables);
        } else {
            $payload['Body'] = $body;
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
            return SmsVerifyResult::failure($this->key(), 'Twilio WhatsApp credentials not configured');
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
            message: 'Twilio WhatsApp credentials verified',
            meta: array_filter([
                'friendly_name' => $response->json('friendly_name'),
                'status' => $response->json('status'),
            ]),
        );
    }

    private function formatWhatsAppAddress(string $number): string
    {
        $trimmed = trim($number);
        if (str_starts_with(strtolower($trimmed), 'whatsapp:')) {
            return 'whatsapp:'.ltrim(substr($trimmed, 9));
        }

        return 'whatsapp:'.$trimmed;
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->withBasicAuth((string) $this->accountSid(), (string) $this->authToken())
            ->timeout(15);
    }

    private function extractError(Response $response): string
    {
        $message = $response->json('message') ?? $response->body();

        return is_scalar($message) && trim((string) $message) !== ''
            ? trim((string) $message)
            : 'Twilio WhatsApp HTTP '.$response->status();
    }
}
