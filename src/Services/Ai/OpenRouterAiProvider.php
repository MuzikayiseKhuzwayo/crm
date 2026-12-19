<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenRouterAiProvider implements AiProviderInterface
{
    public const DEFAULT_BASE_URL = 'https://openrouter.ai/api/v1';

    public const DEFAULT_MODEL = 'openrouter/free';

    public const DEFAULT_VISION_MODEL = 'nvidia/nemotron-3.5-super-vl:free';

    /**
     * @var array<int, string>
     */
    public const DEFAULT_FALLBACK_MODELS = [
        'nvidia/nemotron-3.5-lightning:free',
        'nvidia/nemotron-3.5-super-vl:free',
        'google/gemma-4-26b-a4b-it:free',
    ];

    /**
     * @var array<int, string>
     */
    private array $fallbackModels;

    public function __construct(
        private ?string $apiKey = null,
        private ?string $baseUrl = null,
        private ?string $model = null,
        private ?string $visionModel = null,
        ?array $fallbackModels = null,
        private ?int $timeout = null,
        private ?string $siteUrl = null,
        private ?string $appName = null,
    ) {
        $this->apiKey ??= (string) config('laravel-crm.alchemy_ai.openrouter.api_key', '');
        $this->baseUrl ??= rtrim((string) config('laravel-crm.alchemy_ai.openrouter.base_url', self::DEFAULT_BASE_URL), '/');
        $this->model ??= (string) config('laravel-crm.alchemy_ai.openrouter.model', self::DEFAULT_MODEL);
        $this->visionModel ??= (string) config('laravel-crm.alchemy_ai.openrouter.vision_model', self::DEFAULT_VISION_MODEL);
        $this->timeout ??= (int) config('laravel-crm.alchemy_ai.openrouter.timeout', 30);
        $this->siteUrl ??= (string) config('laravel-crm.alchemy_ai.openrouter.site_url', config('app.url', 'https://engine.techfusion-alchemy.xyz'));
        $this->appName ??= (string) config('laravel-crm.alchemy_ai.openrouter.app_name', config('app.name', 'Alchemy'));

        if ($fallbackModels !== null) {
            $this->fallbackModels = array_values(array_filter(array_map('trim', $fallbackModels)));
        } else {
            $configuredFallbacks = config('laravel-crm.alchemy_ai.openrouter.fallback_models', self::DEFAULT_FALLBACK_MODELS);
            if (is_string($configuredFallbacks)) {
                $configuredFallbacks = explode(',', $configuredFallbacks);
            }
            $this->fallbackModels = is_array($configuredFallbacks)
                ? array_values(array_filter(array_map(fn ($m) => trim((string) $m), $configuredFallbacks)))
                : self::DEFAULT_FALLBACK_MODELS;
        }
    }

    public function isConfigured(): bool
    {
        return trim($this->apiKey) !== '';
    }

    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<string, mixed>  $options
     * @return array{content: string, model: string, usage: array<string, mixed>}
     */
    public function chat(array $messages, array $options = []): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('OpenRouter AI is not configured. Set OPENROUTER_API_KEY.');
        }

        $models = $this->resolveCandidateModels($messages, $options);
        $lastError = null;

        foreach ($models as $candidateModel) {
            try {
                return $this->runModel($candidateModel, $messages, $options);
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        throw new RuntimeException(
            'OpenRouter AI request failed: '.($lastError?->getMessage() ?? 'Unknown error'),
            0,
            $lastError
        );
    }

    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<string, mixed>  $options
     * @return array<int, string>
     */
    protected function resolveCandidateModels(array $messages, array $options): array
    {
        $requested = isset($options['model']) ? trim((string) $options['model']) : '';
        // Ignore Cloudflare Workers AI model identifiers when failing over to OpenRouter.
        if (str_starts_with($requested, '@cf/') || str_starts_with($requested, '@hf/')) {
            $requested = '';
        }

        if ($this->hasImageContent($messages)) {
            return array_values(array_unique(array_filter([
                $requested !== '' ? $requested : $this->visionModel,
                self::DEFAULT_MODEL,
                'google/gemma-4-26b-a4b-it:free',
            ])));
        }

        return array_values(array_unique(array_filter(array_merge(
            [$requested !== '' ? $requested : $this->model],
            $this->fallbackModels
        ))));
    }

    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     */
    protected function hasImageContent(array $messages): bool
    {
        foreach ($messages as $message) {
            if (! is_array($message['content'] ?? null)) {
                continue;
            }
            foreach ($message['content'] as $part) {
                if (is_array($part) && ($part['type'] ?? null) === 'image_url') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<string, mixed>  $options
     * @return array{content: string, model: string, usage: array<string, mixed>}
     */
    protected function runModel(string $model, array $messages, array $options): array
    {
        $url = $this->baseUrl.'/chat/completions';

        $payload = [
            'model' => $model,
            'messages' => $messages,
            // Prevent reasoning-capable free models (e.g. Nemotron) from spending low max_tokens on hidden reasoning.
            'reasoning' => [
                'effort' => 'none',
                'exclude' => true,
            ],
        ];

        if (isset($options['max_tokens'])) {
            $payload['max_tokens'] = (int) $options['max_tokens'];
        }
        if (isset($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        }

        $headers = array_filter([
            'HTTP-Referer' => trim((string) $this->siteUrl),
            'X-Title' => trim((string) $this->appName),
        ]);

        $response = Http::withToken($this->apiKey)
            ->withHeaders($headers)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($url, $payload);

        if (! $response->successful()) {
            $errorMsg = $response->json('error.message') ?: ('HTTP '.$response->status());
            throw new RuntimeException("OpenRouter model {$model} returned error: {$errorMsg}");
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException("OpenRouter model {$model} returned non-JSON response.");
        }

        if (isset($json['error'])) {
            $errorMsg = is_array($json['error']) ? ($json['error']['message'] ?? 'Unknown error') : (string) $json['error'];
            throw new RuntimeException("OpenRouter model {$model} failed: {$errorMsg}");
        }

        $rawContent = $json['choices'][0]['message']['content'] ?? '';
        if (is_array($rawContent)) {
            $rawContent = implode("\n", array_filter(array_map(
                fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part,
                $rawContent
            )));
        }

        $content = $this->stripThinkBlocks((string) $rawContent);
        if ($content === '') {
            throw new RuntimeException("OpenRouter model {$model} returned an empty response.");
        }

        return [
            'content' => $content,
            'model' => (string) ($json['model'] ?? $model),
            'usage' => is_array($json['usage'] ?? null) ? $json['usage'] : [],
        ];
    }

    protected function stripThinkBlocks(string $text): string
    {
        $stripped = (string) preg_replace('/<think>.*?<\/think>/is', '', $text);

        return trim($stripped);
    }
}
