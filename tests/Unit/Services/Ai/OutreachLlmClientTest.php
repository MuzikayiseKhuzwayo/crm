<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;

test('local_openai chatText calls localhost without requiring an API key and strips Qwen3 think blocks', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'timeout_seconds' => 10,
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [
                [
                    'message' => [
                        'content' => "<think>\nLet me reason carefully about this reply.\n</think>\n\n  Sharp systems insight on queue idempotency.  ",
                    ],
                ],
            ],
        ], 200),
    ]);

    $client = new OutreachLlmClient;
    $result = $client->chatText('You are a systems engineer.', 'Write a short comment.');

    expect($result)->toBe('Sharp systems insight on queue idempotency.');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'http://127.0.0.1:8080/v1/chat/completions'
            && ! $request->hasHeader('Authorization')
            && $request['model'] === 'Qwen3-4B-Instruct-2507-Q4_0'
            && $request['messages'][0]['role'] === 'system'
            && $request['messages'][1]['role'] === 'user';
    });
});

test('local_openai sends Authorization Bearer header only when an API key is configured', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => 'local-shared-secret',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'timeout_seconds' => 10,
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'Authenticated local reply.']]],
        ], 200),
    ]);

    $client = new OutreachLlmClient;
    expect($client->chatText('System', 'User'))->toBe('Authenticated local reply.');

    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer local-shared-secret'));
});

test('chatJson strips Qwen3 think blocks and markdown fences and parses strict JSON', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [
                [
                    'message' => [
                        'content' => "<think>Evaluate intent and confidence.</think>\n```json\n{\"intent\":\"INTERESTED\",\"confidence\":0.94,\"draft\":\"Happy to share a 10-minute walkthrough.\"}\n```",
                    ],
                ],
            ],
        ], 200),
    ]);

    $client = new OutreachLlmClient;
    $parsed = $client->chatJson('Classify intent as JSON.', 'Sounds great, let us talk next week.');

    expect($parsed)->toBe([
        'intent' => 'INTERESTED',
        'confidence' => 0.94,
        'draft' => 'Happy to share a 10-minute walkthrough.',
    ]);
});

test('chatJson returns null on malformed JSON or connection timeout', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '<think>hmm</think> not valid json at all']]]], 200)
            ->pushStatus(500)
            ->whenEmpty(fn () => throw new ConnectionException('Connection timed out')),
    ]);

    $client = new OutreachLlmClient;

    expect($client->chatJson('Sys', 'User 1'))->toBeNull()
        ->and($client->chatJson('Sys', 'User 2'))->toBeNull()
        ->and($client->chatJson('Sys', 'User 3'))->toBeNull();
});

test('openai and gemini providers work as optional fallbacks and require an API key', function () {
    Http::fake([
        'https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'OpenAI fallback response.']]],
        ], 200),
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Gemini fallback response.']]]]],
        ], 200),
    ]);

    $client = new OutreachLlmClient;

    // Missing key returns null without HTTP call
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'openai',
        'api_key' => '',
        'model' => 'gpt-4o-mini',
        'base_url' => '',
    ]);
    expect($client->chatText('Sys', 'User'))->toBeNull();

    // OpenAI with key succeeds
    config()->set('laravel-crm.outreach_ai.api_key', 'sk-test-openai');
    expect($client->chatText('Sys', 'User'))->toBe('OpenAI fallback response.');

    // Gemini with key succeeds
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'gemini',
        'api_key' => 'test-gemini-key',
        'model' => 'gemini-2.5-flash',
        'base_url' => '',
    ]);
    expect($client->chatText('Sys', 'User'))->toBe('Gemini fallback response.');
});

test('healthCheck probes /health and /v1/models and reports live model and latency', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
    ]);

    Http::fake([
        'http://127.0.0.1:8080/health' => Http::response(['status' => 'ok'], 200),
        'http://127.0.0.1:8080/v1/models' => Http::response([
            'data' => [
                ['id' => 'Qwen3-4B-Instruct-2507-Q4_0.gguf'],
            ],
        ], 200),
    ]);

    $client = new OutreachLlmClient;
    $health = $client->healthCheck();

    expect($health['provider'])->toBe('local_openai')
        ->and($health['model'])->toBe('Qwen3-4B-Instruct-2507-Q4_0.gguf')
        ->and($health['reachable'])->toBeTrue()
        ->and($health['latency_ms'])->toBeInt()
        ->and($health['latency_ms'])->toBeGreaterThanOrEqual(0);
});

test('healthCheck prefers active llm_backend.model from /health over /v1/models data.0.id', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
    ]);

    Http::fake([
        'http://127.0.0.1:8080/health' => Http::response([
            'status' => 'healthy',
            'llm_backend' => [
                'status' => 'up',
                'model' => 'Qwen/Qwen3-4B-Instruct-2507-Q4_0 (AMX)',
                'staged_model' => 'Qwen/Qwen3.5-4B-Q4_0',
            ],
        ], 200),
        'http://127.0.0.1:8080/v1/models' => Http::response([
            'data' => [
                ['id' => 'qwen3.5-4b'],
                ['id' => 'qwen3-4b-instruct-2507'],
            ],
        ], 200),
    ]);

    $client = new OutreachLlmClient;
    $health = $client->healthCheck();

    expect($health['provider'])->toBe('local_openai')
        ->and($health['model'])->toBe('Qwen/Qwen3-4B-Instruct-2507-Q4_0 (AMX)')
        ->and($health['reachable'])->toBeTrue()
        ->and($health['latency_ms'])->toBeInt();
});

test('healthCheck reports unreachable when local server times out or refuses connection', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
    ]);

    Http::fake([
        'http://127.0.0.1:8080/health' => fn () => throw new ConnectionException('Connection refused'),
    ]);

    $client = new OutreachLlmClient;
    $health = $client->healthCheck();

    expect($health)->toBe([
        'provider' => 'local_openai',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'reachable' => false,
        'latency_ms' => null,
    ]);
});

test('setProvider switches cleanly between Gemini mode and Internal AI mode with provider-aware model and endpoint', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'gemini_api_key' => 'test-gemini-key',
        'gemini_model' => 'gemini-2.5-flash',
    ]);

    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Gemini live reply.']]]]],
        ], 200),
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'Internal Qwen live reply.']]],
        ], 200),
    ]);

    $client = new OutreachLlmClient;
    $client->clearProviderOverride();

    // Switch to Gemini mode
    expect($client->setProvider('gemini'))->toBe('gemini')
        ->and($client->provider())->toBe('gemini')
        ->and($client->model())->toBe('gemini-2.5-flash')
        ->and($client->baseUrl())->toBe('https://generativelanguage.googleapis.com/v1beta')
        ->and($client->chatText('Sys', 'Hello'))->toBe('Gemini live reply.');

    // Switch back to Internal AI mode
    expect($client->setProvider('internal'))->toBe('local_openai')
        ->and($client->provider())->toBe('local_openai')
        ->and($client->model())->toBe('Qwen3-4B-Instruct-2507-Q4_0')
        ->and($client->baseUrl())->toBe('http://127.0.0.1:8080/v1')
        ->and($client->chatText('Sys', 'Hello'))->toBe('Internal Qwen live reply.');

    $client->clearProviderOverride();
});
