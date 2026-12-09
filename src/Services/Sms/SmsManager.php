<?php

namespace VentureDrake\LaravelCrm\Services\Sms;

use InvalidArgumentException;
use VentureDrake\LaravelCrm\Contracts\SmsGatewayInterface;
use VentureDrake\LaravelCrm\Services\ClickSendService;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\AndroidGatewayDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\ClickSendDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\CustomHttpDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TelnyxDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TwilioDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\TwilioWhatsAppDriver;
use VentureDrake\LaravelCrm\Services\Sms\Drivers\WhatsAppCloudDriver;
use VentureDrake\LaravelCrm\Support\Sms\SmsSendResult;
use VentureDrake\LaravelCrm\Support\Sms\SmsVerifyResult;

class SmsManager
{
    public const DRIVER_ANDROID = 'android';

    public const DRIVER_TELNYX = 'telnyx';

    public const DRIVER_TWILIO = 'twilio';

    public const DRIVER_CUSTOM_HTTP = 'custom_http';

    public const DRIVER_CLICKSEND = 'clicksend';

    public const DRIVER_WHATSAPP_CLOUD = 'whatsapp_cloud';

    public const DRIVER_TWILIO_WHATSAPP = 'twilio_whatsapp';

    /**
     * @var array<string, SmsGatewayInterface>
     */
    private array $drivers = [];

    public function __construct(
        private SettingService $settingService,
        private ClickSendService $clickSendService,
    ) {}

    /**
     * @return array<string, string>
     */
    public function availableDrivers(): array
    {
        return [
            self::DRIVER_ANDROID => 'Android SMS Gateway',
            self::DRIVER_TELNYX => 'Telnyx',
            self::DRIVER_TWILIO => 'Twilio',
            self::DRIVER_CUSTOM_HTTP => 'Custom HTTP Webhook',
            self::DRIVER_CLICKSEND => 'ClickSend',
            self::DRIVER_WHATSAPP_CLOUD => 'WhatsApp Cloud API (Meta)',
            self::DRIVER_TWILIO_WHATSAPP => 'Twilio WhatsApp',
        ];
    }

    /**
     * Resolve the active driver key from settings.
     *
     * Falls back to ClickSend only when sms_driver is unset and legacy
     * ClickSend credentials exist.
     */
    public function activeDriverKey(): ?string
    {
        $configured = strtolower(trim((string) ($this->settingService->get('sms_driver') ?? '')));

        if ($configured !== '') {
            return $configured;
        }

        if ($this->clickSendService->isConfigured()) {
            return self::DRIVER_CLICKSEND;
        }

        return null;
    }

    public function driver(?string $name = null): SmsGatewayInterface
    {
        $key = $name !== null && trim($name) !== ''
            ? strtolower(trim($name))
            : $this->activeDriverKey();

        if ($key === null) {
            throw new InvalidArgumentException('No SMS gateway driver is configured.');
        }

        return $this->drivers[$key] ??= $this->createDriver($key);
    }

    public function isConfigured(?string $name = null): bool
    {
        try {
            return $this->driver($name)->isConfigured();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function defaultFrom(?string $name = null): ?string
    {
        try {
            return $this->driver($name)->defaultFrom();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function send(
        string $to,
        string $body,
        ?string $from = null,
        array $options = [],
        ?string $driver = null,
    ): SmsSendResult {
        try {
            $gateway = $this->driver($driver);
        } catch (InvalidArgumentException $e) {
            return SmsSendResult::failure($driver ?: 'none', $e->getMessage());
        }

        return $gateway->send($to, $body, $from, $options);
    }

    public function verify(?string $driver = null): SmsVerifyResult
    {
        try {
            $gateway = $this->driver($driver);
        } catch (InvalidArgumentException $e) {
            return SmsVerifyResult::failure($driver ?: 'none', $e->getMessage());
        }

        return $gateway->verify();
    }

    public function refresh(): void
    {
        $this->settingService->forgetCache();
        $this->drivers = [];
    }

    private function createDriver(string $key): SmsGatewayInterface
    {
        return match ($key) {
            self::DRIVER_ANDROID => new AndroidGatewayDriver($this->settingService),
            self::DRIVER_TELNYX => new TelnyxDriver($this->settingService),
            self::DRIVER_TWILIO => new TwilioDriver($this->settingService),
            self::DRIVER_CUSTOM_HTTP => new CustomHttpDriver($this->settingService),
            self::DRIVER_CLICKSEND => new ClickSendDriver($this->clickSendService),
            self::DRIVER_WHATSAPP_CLOUD => new WhatsAppCloudDriver($this->settingService),
            self::DRIVER_TWILIO_WHATSAPP => new TwilioWhatsAppDriver($this->settingService),
            default => throw new InvalidArgumentException("Unsupported SMS gateway driver [{$key}]."),
        };
    }
}
