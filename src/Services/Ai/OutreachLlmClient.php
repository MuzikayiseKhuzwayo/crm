<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachLlmClient
{
    public const PROVIDER_LOCAL_OPENAI = 'local_openai';

    public const PROVIDER_OPENAI = 'openai';

    public const PROVIDER_GEMINI = 'gemini';

    public const SETTING_PROVIDER_KEY = 'outreach_ai_provider';

    public const DEFAULT_LOCAL_BASE_URL = 'http://127.0.0.1:8080/v1';

    public const DEFAULT_LOCAL_MODEL = 'Qwen3-4B-Instruct-2507-Q4_0';

    public const DEFAULT_GEMINI_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    public const DEFAULT_GEMINI_MODEL = 'gemini-2.5-flash';

    public const HEALTH_CHECK_TIMEOUT_SECONDS = 2;

    public function provider(): string
    {
        $override = $this->storedProviderOverride();
        $raw = $override !== null
            ? $override
            : (string) config('laravel-crm.outreach_ai.provider', self::PROVIDER_LOCAL_OPENAI);

        return $this->normalizeProvider($raw);
    }

    public function setProvider(string $provider): string
    {
        $normalized = $this->normalizeProvider($provider);

        Cache::forever(self::SETTING_PROVIDER_KEY, $normalized);

        try {
            $table = (new Setting)->getTable();
            if (Schema::hasTable($table)) {
                $rows = Setting::query()
                    ->withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('name', self::SETTING_PROVIDER_KEY)
                    ->get();

                if ($rows->isEmpty()) {
                    Setting::withoutEvents(function () use ($normalized): void {
                        Setting::query()
                            ->withoutGlobalScope(BelongsToTeamsScope::class)
                            ->create([
                                'name' => self::SETTING_PROVIDER_KEY,
                                'value' => $normalized,
                                'global' => 1,
                            ]);
                    });
                } else {
                    foreach ($rows as $row) {
                        Setting::withoutEvents(function () use ($row, $normalized): void {
                            $row->value = $normalized;
                            $row->save();
                        });
                    }
                }
            }
        } catch (Throwable) {
            // Keep cache override when DB settings table is unavailable.
        }

        return $normalized;
    }

    public function clearProviderOverride(): void
    {
        Cache::forget(self::SETTING_PROVIDER_KEY);

        try {
            $table = (new Setting)->getTable();
            if (Schema::hasTable($table)) {
                Setting::withoutEvents(function (): void {
                    Setting::query()
                        ->withoutGlobalScope(BelongsToTeamsScope::class)
                        ->where('name', self::SETTING_PROVIDER_KEY)
                        ->delete();
                });
            }
        } catch (Throwable) {
            // Ignore when settings table is unavailable.
        }
    }

    protected function storedProviderOverride(): ?string
    {
        $cached = Cache::get(self::SETTING_PROVIDER_KEY);
        if (is_string($cached) && trim($cached) !== '') {
            return $this->normalizeProvider($cached);
        }

        try {
            $table = (new Setting)->getTable();
            if (Schema::hasTable($table)) {
                $row = Setting::query()
                    ->withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('name', self::SETTING_PROVIDER_KEY)
                    ->first();

                if ($row && is_string($row->value) && trim($row->value) !== '') {
                    $normalized = $this->normalizeProvider($row->value);
                    Cache::forever(self::SETTING_PROVIDER_KEY, $normalized);

                    return $normalized;
                }
            }
        } catch (Throwable) {
            // Fallback cleanly to config when DB is not ready.
        }

        return null;
    }

    protected function normalizeProvider(string $provider): string
    {
        $normalized = strtolower(trim($provider));

        if (in_array($normalized, ['local', 'internal', 'sovereign', 'qwen', self::PROVIDER_LOCAL_OPENAI], true)) {
            return self::PROVIDER_LOCAL_OPENAI;
        }

        if (in_array($normalized, ['google', 'cloud', self::PROVIDER_GEMINI], true)) {
            return self::PROVIDER_GEMINI;
        }

        return in_array($normalized, [self::PROVIDER_LOCAL_OPENAI, self::PROVIDER_OPENAI, self::PROVIDER_GEMINI], true)
            ? $normalized
            : self::PROVIDER_LOCAL_OPENAI;
    }

    public function model(): string
    {
        $provider = $this->provider();
        $configured = trim((string) (config('laravel-crm.outreach_ai.model') ?? ''));

        if ($provider === self::PROVIDER_GEMINI) {
            if ($configured !== '' && stripos($configured, 'gemini') !== false) {
                return $configured;
            }

            $geminiModel = trim((string) (
                config('laravel-crm.outreach_ai.gemini_model')
                ?? config('laravel-crm.agent.gemini_model')
                ?? ''
            ));

            return $geminiModel !== '' ? $geminiModel : self::DEFAULT_GEMINI_MODEL;
        }

        if ($provider === self::PROVIDER_OPENAI) {
            if ($configured !== '' && stripos($configured, 'qwen') === false && stripos($configured, 'gemini') === false) {
                return $configured;
            }

            return 'gpt-4o-mini';
        }

        if ($configured !== '' && stripos($configured, 'gemini') === false) {
            return $configured;
        }

        return self::DEFAULT_LOCAL_MODEL;
    }

    public function baseUrl(): string
    {
        $provider = $this->provider();
        $configured = trim((string) (config('laravel-crm.outreach_ai.base_url') ?? ''));

        if ($provider === self::PROVIDER_GEMINI) {
            if ($configured !== '' && stripos($configured, 'generativelanguage') !== false) {
                return rtrim($configured, '/');
            }

            return self::DEFAULT_GEMINI_BASE_URL;
        }

        if ($provider === self::PROVIDER_OPENAI) {
            if ($configured !== '' && ! $this->isLocalhostUrl($configured) && stripos($configured, 'generativelanguage') === false) {
                return rtrim($configured, '/');
            }

            return 'https://api.openai.com/v1';
        }

        if ($configured !== '' && stripos($configured, 'generativelanguage') === false) {
            return rtrim($configured, '/');
        }

        return self::DEFAULT_LOCAL_BASE_URL;
    }

    public function apiKey(): string
    {
        $explicit = trim((string) (config('laravel-crm.outreach_ai.api_key') ?? ''));

        if ($this->provider() === self::PROVIDER_GEMINI) {
            if ($explicit !== '') {
                return $explicit;
            }

            return trim((string) (
                config('laravel-crm.outreach_ai.gemini_api_key')
                ?? config('laravel-crm.agent.gemini_api_key')
                ?? ''
            ));
        }

        return $explicit;
    }

    public function isConfigured(): bool
    {
        $apiKey = $this->apiKey();

        if ($this->provider() === self::PROVIDER_LOCAL_OPENAI) {
            return $this->isLocalhostUrl($this->baseUrl()) || $apiKey !== '';
        }

        return $apiKey !== '';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function chatText(string $system, string $user, array $options = []): ?string
    {
        $timeout = max(2, (int) ($options['timeout_seconds'] ?? config('laravel-crm.outreach_ai.timeout_seconds', 15)));
        $temperature = (float) ($options['temperature'] ?? 0.5);
        $maxTokens = (int) ($options['max_tokens'] ?? 256);

        $raw = null;
        if ($this->isConfigured()) {
            try {
                $raw = match ($this->provider()) {
                    self::PROVIDER_GEMINI => $this->callGemini($system, $user, $temperature, $maxTokens, $timeout),
                    self::PROVIDER_OPENAI => $this->callOpenAiCompatible($system, $user, $temperature, $maxTokens, $timeout, true),
                    default => $this->callOpenAiCompatible($system, $user, $temperature, $maxTokens, $timeout, false),
                };
            } catch (Throwable) {
                $raw = null;
            }
        }

        if (! is_string($raw) || trim($raw) === '') {
            $raw = $this->callCloudflareFallback($system, $user, $temperature, $maxTokens);
        }

        if (! is_string($raw)) {
            return null;
        }

        $cleaned = $this->stripThinkBlocks($raw);

        return $cleaned !== '' ? $cleaned : null;
    }

    protected function callCloudflareFallback(string $system, string $user, float $temperature, int $maxTokens): ?string
    {
        try {
            $cf = new CloudflareWorkersAiProvider;
            if (! $cf->isConfigured()) {
                return null;
            }
            $result = $cf->chat(
                [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                [
                    'temperature' => $temperature,
                    'max_tokens' => $maxTokens,
                ]
            );

            return is_string($result['content'] ?? null) ? $result['content'] : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<mixed>|null
     */
    public function chatJson(string $system, string $user, array $options = []): ?array
    {
        $text = $this->chatText($system, $user, $options);

        if ($text === null) {
            return null;
        }

        return $this->extractJson($text);
    }

    /**
     * @return array{provider: string, model: string, reachable: bool, latency_ms: int|null}
     */
    public function healthCheck(): array
    {
        $provider = $this->provider();
        $model = $this->model();

        if ($provider !== self::PROVIDER_LOCAL_OPENAI) {
            return [
                'provider' => $provider,
                'model' => $model,
                'reachable' => $this->apiKey() !== '',
                'latency_ms' => null,
            ];
        }

        $baseUrl = $this->baseUrl();
        $rootUrl = $this->resolveRootUrl($baseUrl);
        $apiKey = $this->apiKey();
        $start = hrtime(true);

        try {
            $healthRequest = Http::timeout(self::HEALTH_CHECK_TIMEOUT_SECONDS);
            if ($apiKey !== '') {
                $healthRequest = $healthRequest->withToken($apiKey);
            }

            $healthResponse = $healthRequest->get("{$rootUrl}/health");
            $latencyMs = (int) round((hrtime(true) - $start) / 1_000_000);

            if (! $healthResponse->successful()) {
                return [
                    'provider' => $provider,
                    'model' => $model,
                    'reachable' => false,
                    'latency_ms' => $latencyMs,
                ];
            }

            $resolvedModel = $model;

            $healthModel = data_get($healthResponse->json(), 'llm_backend.model');
            if (is_string($healthModel) && trim($healthModel) !== '') {
                $resolvedModel = trim($healthModel);
            } else {
                try {
                    $modelsRequest = Http::timeout(self::HEALTH_CHECK_TIMEOUT_SECONDS);
                    if ($apiKey !== '') {
                        $modelsRequest = $modelsRequest->withToken($apiKey);
                    }

                    $modelsResponse = $modelsRequest->get("{$baseUrl}/models");
                    if ($modelsResponse->successful()) {
                        $liveModel = data_get($modelsResponse->json(), 'data.0.id');
                        if (is_string($liveModel) && trim($liveModel) !== '') {
                            $resolvedModel = trim($liveModel);
                        }
                    }
                } catch (Throwable) {
                    // Keep configured model when /v1/models lookup fails.
                }
            }

            return [
                'provider' => $provider,
                'model' => $resolvedModel,
                'reachable' => true,
                'latency_ms' => $latencyMs,
            ];
        } catch (Throwable) {
            return [
                'provider' => $provider,
                'model' => $model,
                'reachable' => false,
                'latency_ms' => null,
            ];
        }
    }

    protected function callOpenAiCompatible(
        string $system,
        string $user,
        float $temperature,
        int $maxTokens,
        int $timeout,
        bool $requireApiKey
    ): ?string {
        $apiKey = $this->apiKey();

        if ($requireApiKey && $apiKey === '') {
            return null;
        }

        $request = Http::timeout($timeout);

        if ($apiKey !== '') {
            $request = $request->withToken($apiKey);
        }

        $response = $request->post("{$this->baseUrl()}/chat/completions", [
            'model' => $this->model(),
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ]);

        if (! $response->successful()) {
            return null;
        }

        $content = data_get($response->json(), 'choices.0.message.content');

        return is_string($content) ? $content : null;
    }

    protected function callGemini(
        string $system,
        string $user,
        float $temperature,
        int $maxTokens,
        int $timeout
    ): ?string {
        $apiKey = $this->apiKey();

        if ($apiKey === '') {
            return null;
        }

        $url = "{$this->baseUrl()}/models/{$this->model()}:generateContent?key=".urlencode($apiKey);

        $response = Http::timeout($timeout)->post($url, [
            'systemInstruction' => [
                'parts' => [['text' => $system]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $user]],
                ],
            ],
            'generationConfig' => [
                'temperature' => $temperature,
                'maxOutputTokens' => $maxTokens,
            ],
        ]);

        if (! $response->successful()) {
            return null;
        }

        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');

        return is_string($text) ? $text : null;
    }

    protected function stripThinkBlocks(string $text): string
    {
        $stripped = (string) preg_replace('/<think>.*?<\/think>/is', '', $text);
        $stripped = (string) preg_replace('/<think>.*\z/is', '', $stripped);

        return trim($stripped);
    }

    /**
     * @return array<mixed>|null
     */
    protected function extractJson(string $text): ?array
    {
        $candidate = trim($text);

        if (preg_match('/```(?:json)?\s*(.*?)\s*```/is', $candidate, $matches) === 1) {
            $candidate = trim($matches[1]);
        }

        $decoded = json_decode($candidate, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        $firstBrace = strpos($candidate, '{');
        $firstBracket = strpos($candidate, '[');

        if ($firstBrace !== false && ($firstBracket === false || $firstBrace < $firstBracket)) {
            $lastBrace = strrpos($candidate, '}');
            if ($lastBrace !== false && $lastBrace > $firstBrace) {
                $decoded = json_decode(substr($candidate, $firstBrace, $lastBrace - $firstBrace + 1), true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    return $decoded;
                }
            }
        } elseif ($firstBracket !== false) {
            $lastBracket = strrpos($candidate, ']');
            if ($lastBracket !== false && $lastBracket > $firstBracket) {
                $decoded = json_decode(substr($candidate, $firstBracket, $lastBracket - $firstBracket + 1), true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    protected function isLocalhostUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = trim($host, '[]');

        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }

    protected function resolveRootUrl(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);

        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return rtrim(preg_replace('#/v1/?$#i', '', $baseUrl) ?: $baseUrl, '/');
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return "{$parts['scheme']}://{$parts['host']}{$port}";
    }
}
