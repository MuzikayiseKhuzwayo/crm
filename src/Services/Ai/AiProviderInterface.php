<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

interface AiProviderInterface
{
    public function isConfigured(): bool;

    /**
     * Send a chat completion request to the configured AI provider.
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     * @return array{content: string, model: string, usage: array<string, mixed>}
     */
    public function chat(array $messages, array $options = []): array;
}
