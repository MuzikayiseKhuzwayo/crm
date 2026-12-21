<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\Traits;

use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

trait GeneratesExtensionApiToken
{
    public string $apiTokenName = 'alchemy-outreach-extension';

    public ?string $generatedPlainTextToken = null;

    public bool $showTokenModal = false;

    public function generateExtensionToken(): void
    {
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'createToken')) {
            $this->error('Sanctum personal access tokens are not enabled on the current user model. Use the CLI command below.');

            return;
        }

        $name = trim($this->apiTokenName) !== '' ? trim($this->apiTokenName) : 'alchemy-outreach-extension';
        $teamId = $user->currentTeam?->id ? (int) $user->currentTeam->id : null;
        $abilities = ApiKeyScopes::buildAbilities(
            ApiKeyScopes::presets()[ApiKeyScopes::PRESET_EXTENSION_WORKER]['scopes'],
            $teamId
        );
        $token = $user->createToken($name, $abilities);
        $this->generatedPlainTextToken = $token->plainTextToken;

        $this->success('Outreach extension API token generated. Copy it now — it will not be shown again.');
    }

    public function getApiEndpointUrlProperty(): string
    {
        $prefix = trim((string) config('laravel-crm.route_prefix', 'crm'), '/');

        return url('/'.$prefix.'/api/v2/outreach');
    }

    public function getCliTokenCommandProperty(): string
    {
        $email = auth()->user()?->email ?? 'you@example.com';
        $name = trim($this->apiTokenName) !== '' ? trim($this->apiTokenName) : 'alchemy-outreach-extension';

        return sprintf('php artisan laravel-crm:api-token %s --name="%s"', $email, $name);
    }
}
