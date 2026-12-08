<?php

namespace VentureDrake\LaravelCrm\Contracts;

use VentureDrake\LaravelCrm\Support\Sms\SmsSendResult;
use VentureDrake\LaravelCrm\Support\Sms\SmsVerifyResult;

interface SmsGatewayInterface
{
    public function key(): string;

    public function label(): string;

    public function isConfigured(): bool;

    public function defaultFrom(): ?string;

    /**
     * @param  array<string, mixed>  $options
     */
    public function send(string $to, string $body, ?string $from = null, array $options = []): SmsSendResult;

    public function verify(): SmsVerifyResult;
}
