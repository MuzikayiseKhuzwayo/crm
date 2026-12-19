<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Ai\CloudflareWorkersAiProvider;
use VentureDrake\LaravelCrm\Services\Ai\CommentDraftingEngine;
use VentureDrake\LaravelCrm\Services\Ai\OpenRouterAiProvider;

it('fails over from Cloudflare Workers AI to OpenRouter when Cloudflare returns 429 quota exceeded', function () {
    config()->set('laravel-crm.alchemy_ai.provider', 'cloudflare');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_quota');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_quota');
    config()->set('laravel-crm.alchemy_ai.cloudflare.model', '@cf/meta/llama-3.3-70b-instruct-fp8-fast');
    config()->set('laravel-crm.alchemy_ai.cloudflare.fallback_model', '@cf/meta/llama-3.1-8b-instruct-fast');
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', 'sk-or-test-key');
    config()->set('laravel-crm.alchemy_ai.openrouter.model', 'openrouter/free');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_quota/ai/run/*' => Http::response([
            'success' => false,
            'errors' => [[
                'code' => 4006,
                'message' => 'AiError: you have used up your daily free allocation of 10,000 neurons',
            ]],
        ], 429),
        'https://openrouter.ai/api/v1/chat/completions' => Http::response([
            'model' => 'nvidia/nemotron-3.5-lightning:free',
            'choices' => [[
                'message' => [
                    'content' => "<think>drafting carefully</think>\nWe hit the same cold email warmup ceiling and fixed it by isolating sending domains.",
                ],
            ]],
            'usage' => ['total_tokens' => 48],
        ], 200),
    ]);

    $provider = app(AiProviderInterface::class);
    expect($provider)->toBeInstanceOf(CloudflareWorkersAiProvider::class)
        ->and($provider->isConfigured())->toBeTrue();

    $result = $provider->chat([
        ['role' => 'system', 'content' => 'Write a concise peer comment.'],
        ['role' => 'user', 'content' => 'Our warmup domains keep hitting spam.'],
    ], ['max_tokens' => 200, 'temperature' => 0.5]);

    expect($result['model'])->toBe('nvidia/nemotron-3.5-lightning:free')
        ->and($result['content'])->toBe('We hit the same cold email warmup ceiling and fixed it by isolating sending domains.')
        ->and($result['usage'])->toBe(['total_tokens' => 48]);

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://openrouter.ai/api/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer sk-or-test-key')
            && $request['model'] === 'openrouter/free'
            && ($request['reasoning']['effort'] ?? null) === 'none'
            && ($request['reasoning']['exclude'] ?? null) === true;
    });
});

it('uses OpenRouter vision model and ignores Cloudflare @cf model names on multimodal failover', function () {
    config()->set('laravel-crm.alchemy_ai.provider', 'cloudflare');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_vis');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_vis');
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', 'sk-or-vis-key');
    config()->set('laravel-crm.alchemy_ai.openrouter.vision_model', 'nvidia/nemotron-3.5-super-vl:free');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_vis/ai/run/*' => Http::response([
            'success' => false,
            'errors' => [['code' => 4006, 'message' => 'Daily free allocation exhausted']],
        ], 429),
        'https://openrouter.ai/api/v1/chat/completions' => Http::response([
            'model' => 'nvidia/nemotron-3.5-super-vl:free',
            'choices' => [[
                'message' => [
                    'content' => 'That Q4 reply-rate chart usually dips when sequences run stale copy past day 14.',
                ],
            ]],
        ], 200),
    ]);

    $engine = app(CommentDraftingEngine::class);
    $result = $engine->draftComment([
        'platform' => 'linkedin',
        'post_text' => 'Q4 pipeline chart attached.',
        'images' => [[
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            'mime_type' => 'image/png',
        ]],
        'mode' => 'authority',
        'size' => 'medium',
    ]);

    expect($result['model'])->toBe('nvidia/nemotron-3.5-super-vl:free')
        ->and($result['draft'])->toContain('Q4 reply-rate chart');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://openrouter.ai/api/v1/chat/completions'
            && $request['model'] === 'nvidia/nemotron-3.5-super-vl:free';
    });
});

it('falls through OpenRouter candidate models when the first free model returns 429', function () {
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', 'sk-or-chain-key');
    config()->set('laravel-crm.alchemy_ai.openrouter.model', 'openrouter/free');
    config()->set('laravel-crm.alchemy_ai.openrouter.fallback_models', 'nvidia/nemotron-3.5-lightning:free,nvidia/nemotron-3.5-super-vl:free');

    Http::fake([
        'https://openrouter.ai/api/v1/chat/completions' => Http::sequence()
            ->push(['error' => ['message' => 'Rate limited']], 429)
            ->push([
                'model' => 'nvidia/nemotron-3.5-lightning:free',
                'choices' => [['message' => ['content' => 'Fallback model answered cleanly.']]],
            ], 200),
    ]);

    $provider = new OpenRouterAiProvider;
    $result = $provider->chat([
        ['role' => 'user', 'content' => 'Test fallback chain.'],
    ]);

    expect($result['model'])->toBe('nvidia/nemotron-3.5-lightning:free')
        ->and($result['content'])->toBe('Fallback model answered cleanly.');
});

it('falls back gracefully to text-only drafting when multimodal vision endpoints return 503', function () {
    config()->set('laravel-crm.alchemy_ai.provider', 'cloudflare');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_vis503');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_vis503');
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', 'sk-or-vis503-key');
    config()->set('laravel-crm.alchemy_ai.openrouter.model', 'openrouter/free');
    config()->set('laravel-crm.alchemy_ai.openrouter.vision_model', 'nvidia/nemotron-3.5-super-vl:free');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_vis503/ai/run/*' => Http::response([
            'success' => false,
            'errors' => [['code' => 4006, 'message' => 'Daily free allocation exhausted']],
        ], 429),
        'https://openrouter.ai/api/v1/chat/completions' => function (Request $request) {
            $userContent = $request['messages'][1]['content'] ?? '';
            if (is_array($userContent)) {
                return Http::response(['error' => ['message' => 'Vision provider unavailable']], 503);
            }

            return Http::response([
                'model' => 'nvidia/nemotron-3-ultra-550b-a55b:free',
                'choices' => [['message' => ['content' => 'We saw the exact same week-2 reply dip until we split follow-ups by engagement tier.']]],
            ], 200);
        },
    ]);

    $engine = app(CommentDraftingEngine::class);
    $result = $engine->draftComment([
        'platform' => 'linkedin',
        'post_text' => 'Here is our Q4 pipeline velocity chart showing reply rates dipping after week 2.',
        'images' => [[
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            'mime_type' => 'image/png',
        ]],
        'mode' => 'authority',
        'size' => 'medium',
    ]);

    expect($result['model'])->toBe('nvidia/nemotron-3-ultra-550b-a55b:free')
        ->and($result['images_used'])->toBe(0)
        ->and($result['draft'])->toContain('week-2 reply dip');
});

it('falls back to text-only drafting using post_url topic hint when an image-only post hits vision 503', function () {
    config()->set('laravel-crm.alchemy_ai.provider', 'cloudflare');
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_imgonly');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_imgonly');
    config()->set('laravel-crm.alchemy_ai.openrouter.api_key', 'sk-or-imgonly-key');
    config()->set('laravel-crm.alchemy_ai.openrouter.model', 'openrouter/free');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_imgonly/ai/run/*' => Http::response([
            'success' => false,
            'errors' => [['code' => 4006, 'message' => 'Daily free allocation exhausted']],
        ], 429),
        'https://openrouter.ai/api/v1/chat/completions' => function (Request $request) {
            $userContent = $request['messages'][1]['content'] ?? '';
            if (is_array($userContent)) {
                return Http::response(['error' => ['message' => 'Vision provider unavailable']], 503);
            }

            return Http::response([
                'model' => 'nvidia/nemotron-3.5-lightning:free',
                'choices' => [['message' => ['content' => 'For Gmail integrations, OAuth token refresh handling is usually where workflows silently break after 7 days.']]],
            ], 200);
        },
    ]);

    $engine = app(CommentDraftingEngine::class);
    $result = $engine->draftComment([
        'platform' => 'skool',
        'post_text' => '',
        'post_url' => 'https://www.skool.com/learn-ai/gmail-integration-2',
        'images' => [[
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            'mime_type' => 'image/png',
            'alt' => 'Gmail OAuth node setup screenshot',
        ]],
        'mode' => 'authority',
        'size' => 'medium',
    ]);

    expect($result['model'])->toBe('nvidia/nemotron-3.5-lightning:free')
        ->and($result['images_used'])->toBe(0)
        ->and($result['draft'])->toContain('Gmail integrations');
});
