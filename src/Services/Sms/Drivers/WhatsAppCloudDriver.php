<?php

namespace VentureDrake\LaravelCrm\Services\Sms\Drivers;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;
use VentureDrake\LaravelCrm\Contracts\SmsGatewayInterface;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Support\Sms\SmsSendResult;
use VentureDrake\LaravelCrm\Support\Sms\SmsVerifyResult;

class WhatsAppCloudDriver implements SmsGatewayInterface
{
    private const GRAPH_BASE_URL = 'https://graph.facebook.com/v21.0';

    public function __construct(private SettingService $settingService) {}

    public function key(): string
    {
        return 'whatsapp_cloud';
    }

    public function label(): string
    {
        return 'WhatsApp Cloud API (Meta)';
    }

    public function phoneNumberId(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_whatsapp_cloud_phone_number_id') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function accessToken(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_whatsapp_cloud_access_token') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function defaultTemplateName(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_whatsapp_cloud_template_name') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function defaultTemplateLanguage(): string
    {
        $value = trim((string) ($this->settingService->get('sms_whatsapp_cloud_template_language') ?? ''));

        return $value !== '' ? $value : 'en_US';
    }

    public function defaultFrom(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_whatsapp_cloud_default_from') ?? ''));

        return $value !== '' ? $value : $this->phoneNumberId();
    }

    public function isConfigured(): bool
    {
        return $this->phoneNumberId() !== null && $this->accessToken() !== null;
    }

    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult
    {
        if (! $this->isConfigured()) {
            return SmsSendResult::failure($this->key(), 'WhatsApp Cloud API credentials not configured');
        }

        $normalizedTo = preg_replace('/\D+/', '', $to) ?: '';
        if ($normalizedTo === '') {
            return SmsSendResult::failure($this->key(), 'Invalid recipient phone number');
        }

        $templateName = trim((string) ($options['template_name'] ?? $this->defaultTemplateName() ?? ''));
        $templateLang = trim((string) ($options['template_language'] ?? $this->defaultTemplateLanguage()));

        if ($templateName !== '') {
            $parameters = is_array($options['template_parameters'] ?? null)
                ? array_values($options['template_parameters'])
                : [$body];

            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $normalizedTo,
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => ['code' => $templateLang ?: 'en_US'],
                    'components' => [
                        [
                            'type' => 'body',
                            'parameters' => array_map(
                                static fn ($value): array => ['type' => 'text', 'text' => (string) $value],
                                $parameters
                            ),
                        ],
                    ],
                ],
            ];
        } else {
            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $normalizedTo,
                'type' => 'text',
                'text' => [
                    'preview_url' => (bool) ($options['preview_url'] ?? true),
                    'body' => $body,
                ],
            ];
        }

        $phoneNumberId = rawurlencode((string) $this->phoneNumberId());

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken((string) $this->accessToken())
                ->timeout(15)
                ->post(self::GRAPH_BASE_URL.'/'.$phoneNumberId.'/messages', $payload);
        } catch (Throwable $e) {
            return SmsSendResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsSendResult::failure($this->key(), $this->extractError($response));
        }

        $messageId = $response->json('messages.0.id');

        return SmsSendResult::success(
            provider: $this->key(),
            messageId: is_scalar($messageId) ? (string) $messageId : null,
            status: 'sent',
        );
    }

    public function verify(): SmsVerifyResult
    {
        if (! $this->isConfigured()) {
            return SmsVerifyResult::failure($this->key(), 'WhatsApp Cloud API credentials not configured');
        }

        $phoneNumberId = rawurlencode((string) $this->phoneNumberId());

        try {
            $response = Http::acceptJson()
                ->withToken((string) $this->accessToken())
                ->timeout(15)
                ->get(self::GRAPH_BASE_URL.'/'.$phoneNumberId, [
                    'fields' => 'verified_name,display_phone_number,quality_rating',
                ]);
        } catch (Throwable $e) {
            return SmsVerifyResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsVerifyResult::failure($this->key(), $this->extractError($response));
        }

        return SmsVerifyResult::success(
            provider: $this->key(),
            message: 'WhatsApp Cloud API verified',
            meta: array_filter([
                'verified_name' => $response->json('verified_name'),
                'display_phone_number' => $response->json('display_phone_number'),
                'quality_rating' => $response->json('quality_rating'),
            ]),
        );
    }

    private function extractError(Response $response): string
    {
        $error = $response->json('error.message')
            ?? $response->json('message')
            ?? $response->body();

        return is_scalar($error) && trim((string) $error) !== ''
            ? trim((string) $error)
            : 'WhatsApp Cloud API HTTP '.$response->status();
    }
}
