<?php

namespace VentureDrake\LaravelCrm\Services\Treg;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class TregClient
{
    private string $baseUrl;

    private string $token;

    private string $maxCostUsd;

    private int $timeout;

    public function __construct(
        ?string $baseUrl = null,
        ?string $token = null,
        ?string $maxCostUsd = null,
        ?int $timeout = null,
    ) {
        $this->baseUrl = rtrim((string) ($baseUrl ?? config('laravel-crm.treg.base_url', 'https://treg.to')), '/');
        $this->token = trim((string) ($token ?? config('laravel-crm.treg.token', '')));
        $this->maxCostUsd = (string) ($maxCostUsd ?? config('laravel-crm.treg.max_cost_usd', '0.02'));
        $this->timeout = (int) ($timeout ?? config('laravel-crm.treg.timeout', 25));
    }

    public function isConfigured(): bool
    {
        return $this->token !== '';
    }

    /**
     * Call a Treg catalog endpoint over HTTP with per-team attribution and spend cap.
     *
     * @param  array<string, mixed>  $payload
     * @return array{data: array<string, mixed>, call_id: ?string, cost_micro: int}
     */
    public function call(string $endpointId, string $method = 'POST', array $payload = [], ?int $teamId = null, ?string $maxCostUsd = null): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Treg API token is not configured. Set TREG_TOKEN in your environment.');
        }

        $url = $this->baseUrl.'/call/'.ltrim($endpointId, '/');
        $headers = [
            'X-Treg-Token' => $this->token,
            'X-Treg-Route-Max-Cost' => $maxCostUsd ?? $this->maxCostUsd,
            'X-Treg-Meta' => 'team=team_'.($teamId ?? 'default'),
        ];

        $request = Http::withHeaders($headers)
            ->acceptJson()
            ->timeout($this->timeout);

        $response = strtoupper($method) === 'GET'
            ? $request->get($url, $payload)
            : $request->asJson()->post($url, $payload);

        if (! $response->successful()) {
            $detail = $response->json('detail') ?: $response->json('error') ?: ('HTTP '.$response->status());
            throw new RuntimeException("Treg endpoint {$endpointId} failed: {$detail}");
        }

        $json = $response->json();

        return [
            'data' => is_array($json) ? $json : [],
            'call_id' => $response->header('X-Treg-Call-Id') ?: null,
            'cost_micro' => (int) ($response->header('X-Treg-Cost-Micro') ?: 0),
        ];
    }
}
