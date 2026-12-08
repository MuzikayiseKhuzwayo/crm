<?php

namespace VentureDrake\LaravelCrm\Services\Sms\Drivers;

use Throwable;
use VentureDrake\LaravelCrm\Contracts\SmsGatewayInterface;
use VentureDrake\LaravelCrm\Services\ClickSendService;
use VentureDrake\LaravelCrm\Support\Sms\SmsSendResult;
use VentureDrake\LaravelCrm\Support\Sms\SmsVerifyResult;

class ClickSendDriver implements SmsGatewayInterface
{
    public function __construct(private ClickSendService $clickSendService) {}

    public function key(): string
    {
        return 'clicksend';
    }

    public function label(): string
    {
        return 'ClickSend';
    }

    public function isConfigured(): bool
    {
        return $this->clickSendService->isConfigured();
    }

    public function defaultFrom(): ?string
    {
        return $this->clickSendService->defaultFrom();
    }

    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult
    {
        $customString = isset($options['custom_string']) && is_scalar($options['custom_string'])
            ? (string) $options['custom_string']
            : null;

        try {
            $result = $this->clickSendService->sendSms($to, $body, $from, $customString);
        } catch (Throwable $e) {
            return SmsSendResult::failure($this->key(), $e->getMessage());
        }

        if ($result['ok']) {
            return SmsSendResult::success(
                provider: $this->key(),
                messageId: $result['message_id'] !== null ? (string) $result['message_id'] : null,
                status: $result['status'] !== null ? (string) $result['status'] : null,
            );
        }

        return SmsSendResult::failure(
            provider: $this->key(),
            error: (string) ($result['error'] ?? 'Unknown ClickSend error'),
            messageId: isset($result['message_id']) && $result['message_id'] !== null ? (string) $result['message_id'] : null,
            status: isset($result['status']) && $result['status'] !== null ? (string) $result['status'] : null,
        );
    }

    public function verify(): SmsVerifyResult
    {
        $result = $this->clickSendService->verifyCredentials();

        if ($result['ok']) {
            return SmsVerifyResult::success(
                provider: $this->key(),
                message: 'ClickSend credentials verified',
                balance: $result['balance'],
            );
        }

        return SmsVerifyResult::failure(
            provider: $this->key(),
            error: (string) ($result['error'] ?? 'ClickSend verification failed'),
        );
    }
}
