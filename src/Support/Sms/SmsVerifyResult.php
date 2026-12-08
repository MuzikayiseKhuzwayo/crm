<?php

namespace VentureDrake\LaravelCrm\Support\Sms;

final readonly class SmsVerifyResult
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public bool $ok,
        public string $provider,
        public ?string $message = null,
        public ?float $balance = null,
        public ?string $error = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function success(
        string $provider,
        ?string $message = null,
        ?float $balance = null,
        array $meta = [],
    ): self {
        return new self(
            ok: true,
            provider: $provider,
            message: $message,
            balance: $balance,
            error: null,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failure(
        string $provider,
        string $error,
        array $meta = [],
    ): self {
        return new self(
            ok: false,
            provider: $provider,
            message: null,
            balance: null,
            error: $error,
            meta: $meta,
        );
    }

    /**
     * @return array{ok: bool, provider: string, message: ?string, balance: ?float, error: ?string, meta: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'provider' => $this->provider,
            'message' => $this->message,
            'balance' => $this->balance,
            'error' => $this->error,
            'meta' => $this->meta,
        ];
    }
}
