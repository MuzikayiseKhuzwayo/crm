<?php

namespace VentureDrake\LaravelCrm\Services\Sms\Drivers;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Throwable;
use VentureDrake\LaravelCrm\Contracts\SmsGatewayInterface;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Support\Sms\SmsSendResult;
use VentureDrake\LaravelCrm\Support\Sms\SmsVerifyResult;

class CustomHttpDriver implements SmsGatewayInterface
{
    public function __construct(private SettingService $settingService) {}

    public function key(): string
    {
        return 'custom_http';
    }

    public function label(): string
    {
        return 'Custom HTTP Webhook';
    }

    public function endpointUrl(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_custom_http_url') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function method(): string
    {
        $method = strtoupper(trim((string) ($this->settingService->get('sms_custom_http_method') ?? 'POST')));

        return in_array($method, ['POST', 'PUT', 'PATCH'], true) ? $method : 'POST';
    }

    public function headersJson(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_custom_http_headers') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function payloadTemplateJson(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_custom_http_payload_template') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function messageIdPath(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_custom_http_message_id_path') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function verifyUrl(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_custom_http_verify_url') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function defaultFrom(): ?string
    {
        $value = trim((string) ($this->settingService->get('sms_custom_http_default_from') ?? ''));

        return $value !== '' ? $value : null;
    }

    public function isConfigured(): bool
    {
        return $this->endpointUrl() !== null;
    }

    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult
    {
        if (! $this->isConfigured()) {
            return SmsSendResult::failure($this->key(), 'Custom HTTP SMS gateway is not configured');
        }

        [$headers, $headersError] = $this->parseHeaders();
        if ($headersError !== null) {
            return SmsSendResult::failure($this->key(), $headersError);
        }

        $sender = $from !== null && trim($from) !== '' ? trim($from) : ($this->defaultFrom() ?? '');

        [$payload, $payloadError] = $this->buildPayload([
            '{{to}}' => $to,
            '{{body}}' => $body,
            '{{from}}' => $sender,
        ]);
        if ($payloadError !== null) {
            return SmsSendResult::failure($this->key(), $payloadError);
        }

        try {
            $request = Http::acceptJson()
                ->asJson()
                ->withHeaders($headers)
                ->timeout(15);

            $response = $request->send($this->method(), (string) $this->endpointUrl(), [
                'json' => $payload,
            ]);
        } catch (Throwable $e) {
            return SmsSendResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsSendResult::failure($this->key(), $this->extractError($response));
        }

        $messageId = $this->extractMessageId($response);

        return SmsSendResult::success(
            provider: $this->key(),
            messageId: $messageId,
            status: 'sent',
        );
    }

    public function verify(): SmsVerifyResult
    {
        if (! $this->isConfigured()) {
            return SmsVerifyResult::failure($this->key(), 'Custom HTTP SMS gateway is not configured');
        }

        [$headers, $headersError] = $this->parseHeaders();
        if ($headersError !== null) {
            return SmsVerifyResult::failure($this->key(), $headersError);
        }

        [, $payloadError] = $this->buildPayload([
            '{{to}}' => '+15550000000',
            '{{body}}' => 'test',
            '{{from}}' => $this->defaultFrom() ?? '',
        ]);
        if ($payloadError !== null) {
            return SmsVerifyResult::failure($this->key(), $payloadError);
        }

        $targetUrl = $this->verifyUrl() ?? (string) $this->endpointUrl();

        try {
            $response = Http::acceptJson()
                ->withHeaders($headers)
                ->timeout(15)
                ->get($targetUrl);
        } catch (Throwable $e) {
            return SmsVerifyResult::failure($this->key(), $e->getMessage());
        }

        if (! $response->successful()) {
            return SmsVerifyResult::failure($this->key(), $this->extractError($response));
        }

        return SmsVerifyResult::success(
            provider: $this->key(),
            message: 'Custom HTTP gateway verified',
        );
    }

    /**
     * @return array{0: array<string, string>, 1: ?string}
     */
    private function parseHeaders(): array
    {
        $raw = $this->headersJson();
        if ($raw === null) {
            return [[], null];
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return [[], 'Invalid Custom HTTP headers JSON'];
        }

        $headers = [];
        foreach ($decoded as $key => $value) {
            if (! is_string($key) || ! is_scalar($value)) {
                return [[], 'Custom HTTP headers JSON must map header names to string values'];
            }
            $headers[$key] = (string) $value;
        }

        return [$headers, null];
    }

    /**
     * @param  array<string, string>  $replacements
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private function buildPayload(array $replacements): array
    {
        $rawTemplate = $this->payloadTemplateJson();

        if ($rawTemplate === null) {
            return [[
                'to' => $replacements['{{to}}'],
                'body' => $replacements['{{body}}'],
                'from' => $replacements['{{from}}'],
            ], null];
        }

        $decoded = json_decode($rawTemplate, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return [[], 'Invalid Custom HTTP payload template JSON'];
        }

        return [$this->substituteRecursive($decoded, $replacements), null];
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, string>  $replacements
     * @return array<mixed>
     */
    private function substituteRecursive(array $node, array $replacements): array
    {
        $result = [];

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $result[$key] = $this->substituteRecursive($value, $replacements);
            } elseif (is_string($value)) {
                $result[$key] = str_replace(array_keys($replacements), array_values($replacements), $value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function extractMessageId(Response $response): ?string
    {
        $path = $this->messageIdPath();
        if ($path === null) {
            return null;
        }

        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }

        $value = Arr::get($json, $path);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    private function extractError(Response $response): string
    {
        foreach (['error', 'message', 'detail'] as $path) {
            $value = $response->json($path);
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return 'HTTP '.$response->status();
    }
}
