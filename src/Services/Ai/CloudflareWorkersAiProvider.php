<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudflareWorkersAiProvider implements AiProviderInterface
{
    public function __construct(
        private ?string $accountId = null,
        private ?string $apiToken = null,
        private ?string $model = null,
        private ?string $fallbackModel = null,
        private ?int $timeout = null,
    ) {
        $this->accountId ??= (string) config('laravel-crm.alchemy_ai.cloudflare.account_id', '');
        $this->apiToken ??= (string) config('laravel-crm.alchemy_ai.cloudflare.api_token', '');
        $this->model ??= (string) config('laravel-crm.alchemy_ai.cloudflare.model', '@cf/meta/llama-3.3-70b-instruct-fp8-fast');
        $this->fallbackModel ??= (string) config('laravel-crm.alchemy_ai.cloudflare.fallback_model', '@cf/meta/llama-3.1-8b-instruct-fast');
        $this->timeout ??= (int) config('laravel-crm.alchemy_ai.cloudflare.timeout', 30);
    }

    public function isConfigured(): bool
    {
        return trim($this->accountId) !== '' && trim($this->apiToken) !== '';
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     * @return array{content: string, model: string, usage: array<string, mixed>}
     */
    public function chat(array $messages, array $options = []): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Cloudflare Workers AI is not configured. Set CLOUDFLARE_ACCOUNT_ID and CLOUDFLARE_AI_API_TOKEN.');
        }

        $primaryModel = (string) ($options['model'] ?? $this->model);
        $models = array_values(array_unique(array_filter([$primaryModel, $this->fallbackModel])));

        $lastError = null;

        foreach ($models as $candidateModel) {
            try {
                return $this->runModel($candidateModel, $messages, $options);
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        throw new RuntimeException(
            'Cloudflare Workers AI request failed: '.($lastError?->getMessage() ?? 'Unknown error'),
            0,
            $lastError
        );
    }

    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     * @return array{content: string, model: string, usage: array<string, mixed>}
     */
    protected function runModel(string $model, array $messages, array $options): array
    {
        $url = sprintf(
            'https://api.cloudflare.com/client/v4/accounts/%s/ai/run/%s',
            rawurlencode($this->accountId),
            ltrim($model, '/')
        );

        $payload = [
            'messages' => $messages,
        ];

        if (isset($options['max_tokens'])) {
            $payload['max_tokens'] = (int) $options['max_tokens'];
        }
        if (isset($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        }

        $response = Http::withToken($this->apiToken)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($url, $payload);

        if (! $response->successful()) {
            $errorMsg = $response->json('errors.0.message') ?: ('HTTP '.$response->status());
            throw new RuntimeException("Model {$model} returned error: {$errorMsg}");
        }

        $json = $response->json();

        if (! is_array($json) || ($json['success'] ?? false) !== true) {
            $errorMsg = is_array($json) ? ($json['errors'][0]['message'] ?? 'Invalid response payload') : 'Non-JSON response';
            throw new RuntimeException("Model {$model} failed: {$errorMsg}");
        }

        $result = $json['result'] ?? [];
        $content = $result['choices'][0]['message']['content']
            ?? $result['response']
            ?? '';

        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException("Model {$model} returned an empty response.");
        }

        return [
            'content' => trim($content),
            'model' => (string) ($result['model'] ?? $model),
            'usage' => is_array($result['usage'] ?? null) ? $result['usage'] : [],
        ];
    }
}
