<?php

namespace VentureDrake\LaravelCrm\Livewire\Extension;

use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

class ExtensionHub extends Component
{
    use Toast;

    public ?string $generatedToken = null;

    public string $tokenName = '';

    public string $selectedPreset = ApiKeyScopes::PRESET_AGENT_DEFAULT;

    /** @var list<string> */
    public array $selectedScopes = [];

    public bool $showCustomScopes = false;

    public ?string $cliCallback = null;

    public ?string $cliState = null;

    public string $cliClient = 'alchemy-cli';

    public function mount(): void
    {
        $this->selectedScopes = ApiKeyScopes::defaultScopes();

        $rawCallback = trim((string) request()->query('cli_callback', ''));
        $rawState = trim((string) request()->query('cli_state', ''));
        $rawClient = trim((string) request()->query('cli_client', ''));

        if ($rawCallback !== '' && self::isAllowedCliCallback($rawCallback) && preg_match('/^[A-Za-z0-9_-]{8,128}$/', $rawState)) {
            $this->cliCallback = $rawCallback;
            $this->cliState = $rawState;
            $this->cliClient = $rawClient !== ''
                ? substr(preg_replace('/[^A-Za-z0-9._ -]/', '', $rawClient), 0, 48)
                : 'alchemy-cli';
            $this->tokenName = $this->cliClient.' · '.now()->format('Y-m-d H:i');
        }
    }

    public static function isAllowedCliCallback(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? 0);
        $path = (string) ($parts['path'] ?? '');

        if ($scheme !== 'http') {
            return false;
        }

        if (! in_array($host, ['127.0.0.1', 'localhost'], true)) {
            return false;
        }

        if ($port < 1024 || $port > 65535) {
            return false;
        }

        return $path === '/callback';
    }

    public function approveCliLogin()
    {
        if (! $this->cliCallback || ! $this->cliState || ! self::isAllowedCliCallback($this->cliCallback)) {
            $this->error('Invalid or missing CLI authorization callback.');

            return null;
        }

        $user = auth()->user();
        if (! $user || ! method_exists($user, 'createToken')) {
            $this->error('API tokens are not enabled on this user model.');

            return null;
        }

        abort_unless((bool) ($user->crm_access ?? false), 403);

        $scopes = ApiKeyScopes::normalizeScopes($this->selectedScopes);
        if ($scopes === []) {
            $this->error('Select at least one API scope before approving CLI access.');

            return null;
        }

        $name = trim($this->tokenName) !== ''
            ? trim($this->tokenName)
            : $this->cliClient.' · '.now()->format('Y-m-d H:i');

        $teamId = $user->currentTeam?->id ? (int) $user->currentTeam->id : null;
        $abilities = ApiKeyScopes::buildAbilities($scopes, $teamId);
        $token = $user->createToken($name, $abilities);

        $apiBaseUrl = rtrim((string) config('app.url'), '/').'/'.ltrim((string) config('laravel-crm.route_prefix', 'crm'), '/').'/api/v2';

        $query = http_build_query([
            'token' => $token->plainTextToken,
            'state' => $this->cliState,
            'base_url' => $apiBaseUrl,
        ]);

        return $this->redirect($this->cliCallback.'?'.$query, navigate: false);
    }

    public function applyPreset(string $presetKey): void
    {
        $presets = ApiKeyScopes::presets();
        if (! isset($presets[$presetKey])) {
            return;
        }

        $this->selectedPreset = $presetKey;
        $this->selectedScopes = $presets[$presetKey]['scopes'];
    }

    public function generateToken(): void
    {
        $user = auth()->user();
        if (! $user || ! method_exists($user, 'createToken')) {
            $this->error('API tokens are not enabled on this user model.');

            return;
        }

        $scopes = ApiKeyScopes::normalizeScopes($this->selectedScopes);
        if ($scopes === []) {
            $this->error('Select at least one API scope before generating a key.');

            return;
        }

        $defaultLabel = $this->selectedPreset === ApiKeyScopes::PRESET_EXTENSION_WORKER
            ? 'Alchemy Companion Extension · '.now()->format('Y-m-d H:i')
            : 'Alchemy Agent Key · '.now()->format('Y-m-d H:i');

        $name = trim($this->tokenName) !== '' ? trim($this->tokenName) : $defaultLabel;
        $teamId = $user->currentTeam?->id ? (int) $user->currentTeam->id : null;
        $abilities = ApiKeyScopes::buildAbilities($scopes, $teamId);

        $token = $user->createToken($name, $abilities);
        $this->generatedToken = $token->plainTextToken;
        $this->tokenName = '';
        $this->success('New scoped API key generated. Copy it now — it is shown once.');
    }

    public function revokeToken(int $tokenId): void
    {
        $user = auth()->user();
        if (! $user || ! method_exists($user, 'tokens')) {
            return;
        }

        abort_unless((bool) ($user->crm_access ?? false), 403);

        $deleted = $user->tokens()->whereKey($tokenId)->delete();

        if ($deleted > 0) {
            $this->success('API key revoked immediately.');
        } else {
            $this->warning('API key was already revoked or not found.');
        }
    }

    public function render()
    {
        $lastHeartbeat = null;
        $totalActivities = 0;
        $commentTouchpoints = 0;
        $activeTokens = collect();

        try {
            if (Schema::hasTable((new LinkedinCampaign)->getTable())) {
                $lastHeartbeat = LinkedinCampaign::query()->max('last_worker_heartbeat_at');
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new OutreachActivity)->getTable())) {
                $totalActivities = OutreachActivity::query()->count();
                $commentTouchpoints = OutreachActivity::query()
                    ->where('activity_type', OutreachActivity::TYPE_COMMENT)
                    ->count();
            }
        } catch (\Throwable) {
        }

        try {
            $user = auth()->user();
            if ($user && method_exists($user, 'tokens') && Schema::hasTable('personal_access_tokens')) {
                $activeTokens = $user->tokens()
                    ->latest('id')
                    ->get()
                    ->map(function ($token): array {
                        $abilities = is_array($token->abilities) ? $token->abilities : [];

                        return [
                            'id' => (int) $token->id,
                            'name' => (string) $token->name,
                            'scopes' => ApiKeyScopes::extractScopes($abilities),
                            'pinned_team_id' => ApiKeyScopes::extractTeamId($abilities),
                            'last_used_at' => $token->last_used_at?->diffForHumans(),
                            'created_at' => $token->created_at?->format('Y-m-d H:i'),
                        ];
                    });
            }
        } catch (\Throwable) {
        }

        $zipPath = __DIR__.'/../../../resources/downloads/alchemy-companion.zip';
        $zipExists = file_exists($zipPath);
        $zipSizeKb = $zipExists ? round(filesize($zipPath) / 1024, 1) : 0;

        return view('laravel-crm::livewire.extension.extension-hub', [
            'apiBaseUrl' => rtrim((string) config('app.url'), '/'),
            'lastHeartbeat' => $lastHeartbeat,
            'totalActivities' => $totalActivities,
            'commentTouchpoints' => $commentTouchpoints,
            'zipExists' => $zipExists,
            'zipSizeKb' => $zipSizeKb,
            'extensionVersion' => '3.0.0',
            'scopeDefinitions' => ApiKeyScopes::definitions(),
            'scopePresets' => ApiKeyScopes::presets(),
            'activeTokens' => $activeTokens,
            'currentTeamName' => auth()->user()?->currentTeam?->name,
        ]);
    }
}
