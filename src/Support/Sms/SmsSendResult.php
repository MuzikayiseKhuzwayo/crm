<?php

namespace VentureDrake\LaravelCrm\Support\Sms;

final readonly class SmsSendResult
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public bool $ok,
        public string $provider,
        public ?string $messageId = null,
        public ?string $status = null,
        public ?string $error = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function success(
        string $provider,
        ?string $messageId = null,
        ?string $status = null,
        array $meta = [],
    ): self {
        return new self(
            ok: true,
            provider: $provider,
            messageId: $messageId,
            status: $status,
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
        ?string $messageId = null,
        ?string $status = null,
        array $meta = [],
    ): self {
        return new self(
            ok: false,
            provider: $provider,
            messageId: $messageId,
            status: $status,
            error: $error,
            meta: $meta,
        );
    }

    /**
     * @return array{ok: bool, provider: string, message_id: ?string, status: ?string, error: ?string, meta: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'provider' => $this->provider,
            'message_id' => $this->messageId,
            'status' => $this->status,
            'error' => $this->error,
            'meta' => $this->meta,
        ];
    }
}
