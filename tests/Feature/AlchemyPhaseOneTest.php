<?php

use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\AlchemyAi\ChatIndex;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Ai\AlchemyAiContextBuilder;
use VentureDrake\LaravelCrm\Services\Ai\CloudflareWorkersAiProvider;

it('disables upstream VentureDrake update notifications and public chat by default', function () {
    expect(config('laravel-crm.update_notifications'))->toBeFalse()
        ->and(config('laravel-crm.public_chat_enabled'))->toBeFalse();
});

it('resolves CloudflareWorkersAiProvider from AiProviderInterface and handles chat + fallback', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_test_123');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_test_456');
    config()->set('laravel-crm.alchemy_ai.cloudflare.model', '@cf/meta/llama-3.3-70b-instruct-fp8-fast');
    config()->set('laravel-crm.alchemy_ai.cloudflare.fallback_model', '@cf/meta/llama-3.1-8b-instruct-fast');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_test_123/ai/run/@cf/meta/llama-3.3-70b-instruct-fp8-fast' => Http::response([
            'success' => false,
            'errors' => [['message' => 'Model overloaded']],
        ], 503),
        'https://api.cloudflare.com/client/v4/accounts/acc_test_123/ai/run/@cf/meta/llama-3.1-8b-instruct-fast' => Http::response([
            'success' => true,
            'result' => [
                'model' => '@cf/meta/llama-3.1-8b-fast-v2',
                'choices' => [
                    ['message' => ['role' => 'assistant', 'content' => 'Fallback reply from Alchemy AI']],
                ],
                'usage' => ['neurons' => 0.42],
            ],
        ], 200),
    ]);

    $provider = app(AiProviderInterface::class);
    expect($provider)->toBeInstanceOf(CloudflareWorkersAiProvider::class)
        ->and($provider->isConfigured())->toBeTrue();

    $reply = $provider->chat([
        ['role' => 'user', 'content' => 'Audit my outreach'],
    ]);

    expect($reply['content'])->toBe('Fallback reply from Alchemy AI')
        ->and($reply['model'])->toBe('@cf/meta/llama-3.1-8b-fast-v2');
});

it('throws an explicit error when Cloudflare Workers AI credentials are missing', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', '');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', '');

    $provider = app(AiProviderInterface::class);

    expect($provider->isConfigured())->toBeFalse()
        ->and(fn () => $provider->chat([['role' => 'user', 'content' => 'Hello']]))
        ->toThrow(RuntimeException::class, 'not configured');
});

it('renders Alchemy AI Livewire component, sends a grounded prompt, and clears thread', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_live_test');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_live_test');
    config()->set('laravel-crm.alchemy_ai.cloudflare.model', '@cf/meta/llama-3.1-8b-instruct-fast');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_live_test/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'response' => 'Here is your 3-touch LinkedIn sequence.',
            ],
        ], 200),
    ]);

    $context = app(AlchemyAiContextBuilder::class)->buildSystemPrompt();
    expect($context)->toContain('Alchemy AI');

    Livewire::test(ChatIndex::class)
        ->assertSee('Alchemy AI')
        ->set('prompt', 'Draft a LinkedIn outreach opener')
        ->call('send')
        ->assertSee('Here is your 3-touch LinkedIn sequence.')
        ->assertSet('errorMessage', null)
        ->call('clearThread')
        ->assertSet('messages', []);
});
