<?php

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Extension\ExtensionHub;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Scoped API User',
        'email' => 'scoped-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => 101,
        'team_ids' => json_encode([101, 202]),
    ]);
});

it('returns enriched workspace and token scope metadata from auth/me', function () {
    $abilities = ApiKeyScopes::buildAbilities(
        [ApiKeyScopes::CRM_READ, ApiKeyScopes::OUTREACH_INGEST],
        null
    );
    $token = $this->user->createToken('agent-test', $abilities);

    $this->withToken($token->plainTextToken)
        ->getJson('/crm/api/v2/auth/me')
        ->assertOk()
        ->assertJsonPath('user.email', $this->user->email)
        ->assertJsonPath('token.name', 'agent-test')
        ->assertJsonPath('token.scopes', [ApiKeyScopes::CRM_READ, ApiKeyScopes::OUTREACH_INGEST])
        ->assertJsonPath('api_version', 'v2');
});

it('enforces granular API scopes server-side across CRM and outreach endpoints', function () {
    $defaultAbilities = ApiKeyScopes::buildAbilities(ApiKeyScopes::defaultScopes());
    $token = $this->user->createToken('safe-agent', $defaultAbilities);

    $lead = Lead::create([
        'external_id' => (string) Str::uuid(),
        'title' => 'Scoped Key Lead',
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    // Allowed by default agent preset: crm:read
    $this->withToken($token->plainTextToken)
        ->getJson('/crm/api/v2/leads')
        ->assertOk();

    // Blocked by default agent preset: crm:delete
    $this->withToken($token->plainTextToken)
        ->deleteJson('/crm/api/v2/leads/'.$lead->external_id)
        ->assertStatus(403)
        ->assertJsonPath('required_scope', ApiKeyScopes::CRM_DELETE);

    // Blocked by default agent preset: ops:admin
    $this->withToken($token->plainTextToken)
        ->postJson('/crm/api/v2/automations/sync-lead-stages')
        ->assertStatus(403)
        ->assertJsonPath('required_scope', ApiKeyScopes::OPS_ADMIN);

    // Blocked by default agent preset: outreach:enroll on storeCampaign
    $this->withToken($token->plainTextToken)
        ->postJson('/crm/api/v2/outreach/campaigns', [
            'name' => 'Blocked Campaign',
            'platform' => 'linkedin',
        ])
        ->assertStatus(403)
        ->assertJsonPath('required_scope', ApiKeyScopes::OUTREACH_ENROLL);
});

it('blocks campaign enrollment during outreach/ingest unless outreach:enroll scope is granted', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Test Property Campaign',
        'platform' => 'linkedin',
        'status' => 'active',
        'user_owner_id' => $this->user->id,
        'user_created_id' => $this->user->id,
    ]);

    $ingestOnlyToken = $this->user->createToken(
        'ingest-only',
        ApiKeyScopes::buildAbilities([ApiKeyScopes::OUTREACH_INGEST])
    );

    // Upsert without campaign enrollment succeeds
    $this->withToken($ingestOnlyToken->plainTextToken)
        ->postJson('/crm/api/v2/outreach/ingest', [
            'leads' => [
                [
                    'full_name' => 'Jane Prospect',
                    'company' => 'Acme Realty',
                    'linkedin' => 'https://www.linkedin.com/in/jane-prospect/',
                ],
            ],
        ])
        ->assertOk();

    // Upsert WITH campaign enrollment fails closed (403)
    $this->withToken($ingestOnlyToken->plainTextToken)
        ->postJson('/crm/api/v2/outreach/ingest', [
            'leads' => [
                [
                    'full_name' => 'Jane Prospect',
                    'company' => 'Acme Realty',
                    'linkedin' => 'https://www.linkedin.com/in/jane-prospect/',
                    'campaigns' => [
                        'linkedin' => $campaign->external_id,
                    ],
                ],
            ],
        ])
        ->assertStatus(403)
        ->assertJsonPath('required_scope', ApiKeyScopes::OUTREACH_ENROLL);
});

it('keeps legacy wildcard tokens backwards-compatible', function () {
    $legacyToken = $this->user->createToken('legacy-extension', ['*']);

    $this->withToken($legacyToken->plainTextToken)
        ->getJson('/crm/api/v2/leads')
        ->assertOk();

    $this->withToken($legacyToken->plainTextToken)
        ->getJson('/crm/api/v2/outreach/campaigns')
        ->assertOk();
});

it('rejects cross-workspace X-Team-ID header when token is pinned to a team', function () {
    $pinnedToken = $this->user->createToken(
        'team-pinned',
        ApiKeyScopes::buildAbilities([ApiKeyScopes::CRM_READ], 101)
    );

    $this->withToken($pinnedToken->plainTextToken)
        ->withHeader('X-Team-ID', '202')
        ->getJson('/crm/api/v2/leads')
        ->assertStatus(403)
        ->assertJsonPath('message', 'This API key is scoped to a different workspace.');
});

it('allows generating scoped keys and revoking them via ExtensionHub Livewire component', function () {
    $this->actingAs($this->user);

    $component = Livewire::test(ExtensionHub::class)
        ->call('applyPreset', ApiKeyScopes::PRESET_READ_ONLY)
        ->set('tokenName', 'my-agent-cli')
        ->call('generateToken')
        ->assertSet('tokenName', '');

    $plainText = $component->get('generatedToken');
    expect($plainText)->not->toBeNull();

    $tokenRow = $this->user->tokens()->where('name', 'my-agent-cli')->first();
    expect($tokenRow)->not->toBeNull();
    expect(ApiKeyScopes::extractScopes($tokenRow->abilities))->toBe([
        ApiKeyScopes::CRM_READ,
        ApiKeyScopes::OUTREACH_READ,
    ]);

    // Revoke via Livewire component
    $component->call('revokeToken', $tokenRow->id);

    expect($this->user->tokens()->whereKey($tokenRow->id)->exists())->toBeFalse();
});

it('approves localhost CLI browser callback in one click and rejects non-localhost redirects', function () {
    $this->actingAs($this->user);

    // Reject external open-redirect callback URL
    expect(ExtensionHub::isAllowedCliCallback('https://evil.example/callback'))->toBeFalse();
    expect(ExtensionHub::isAllowedCliCallback('http://127.0.0.1:80/callback'))->toBeFalse();
    expect(ExtensionHub::isAllowedCliCallback('http://127.0.0.1:49152/callback'))->toBeTrue();
    expect(ExtensionHub::isAllowedCliCallback('http://localhost:49152/callback'))->toBeTrue();

    $component = Livewire::withQueryParams([
        'cli_callback' => 'http://127.0.0.1:49152/callback',
        'cli_state' => 'state_abc12345',
        'cli_client' => 'antigravity',
    ])->test(ExtensionHub::class);

    expect($component->get('cliCallback'))->toBe('http://127.0.0.1:49152/callback');
    expect($component->get('cliState'))->toBe('state_abc12345');

    $component->call('approveCliLogin');

    $redirectUrl = $component->effects['redirect'] ?? '';
    expect($redirectUrl)->toStartWith('http://127.0.0.1:49152/callback?');
    expect($redirectUrl)->toContain('state=state_abc12345');
    expect($redirectUrl)->toContain('token=');
});
