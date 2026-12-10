<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\OutreachCommentDrafter;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function selfHostedAiTestUser(): User
{
    return User::create([
        'name' => 'Sovereign AI Operator',
        'email' => 'sovereign-ai-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);
}

beforeEach(function () {
    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

test('POST /crm/api/v2/outreach/draft-comment uses local_openai without API key and strips Qwen3 think blocks', function () {
    $user = selfHostedAiTestUser();
    $token = $user->createToken('outreach-worker')->plainTextToken;
    $headers = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];

    $person = Person::create(['first_name' => 'Nadia', 'last_name' => 'Okafor']);
    $lead = Lead::create([
        'title' => 'Numida Ops - VP Operations',
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'linkedin' => 'https://www.linkedin.com/in/nadia-okafor/',
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'Techfusion LinkedIn Warmup',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/nadia-okafor/',
        'profile_url' => 'https://www.linkedin.com/in/nadia-okafor/',
        'normalized_linkedin_slug' => 'nadia-okafor',
        'normalized_handle' => 'nadia-okafor',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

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
                        'content' => "<think>Draft a crisp non-salesy technical reply.</think>\nDeterministic retry queues prevent silent double-billing when webhook delivery spikes.",
                    ],
                ],
            ],
        ], 200),
    ]);

    $resp = $this->postJson('/crm/api/v2/outreach/draft-comment', [
        'recipient_external_id' => $recipient->external_id,
        'platform' => 'linkedin',
        'post_text' => 'Scaling webhook ingestion across 10k SMEs without losing idempotency.',
        'post_author' => 'Nadia Okafor',
    ], $headers)->assertOk();

    $resp->assertJsonPath('data.source', 'live')
        ->assertJsonPath('data.persona', 'techfusion_automata')
        ->assertJsonPath('data.draft', 'Deterministic retry queues prevent silent double-billing when webhook delivery spikes.');
});

test('POST /crm/api/v2/outreach/draft-comment falls back deterministically when local_openai times out', function () {
    $user = selfHostedAiTestUser();
    $token = $user->createToken('outreach-worker')->plainTextToken;
    $headers = [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];

    $campaign = LinkedinCampaign::create([
        'name' => 'Techfusion Timeout Test',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/timeout-lead/',
        'profile_url' => 'https://www.linkedin.com/in/timeout-lead/',
        'normalized_linkedin_slug' => 'timeout-lead',
        'normalized_handle' => 'timeout-lead',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'timeout_seconds' => 5,
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => fn () => throw new ConnectionException('Operation timed out'),
    ]);

    $resp = $this->postJson('/crm/api/v2/outreach/draft-comment', [
        'recipient_external_id' => $recipient->external_id,
        'platform' => 'linkedin',
        'post_text' => 'Automating credit underwriting workflows reliably.',
    ], $headers)->assertOk();

    $resp->assertJsonPath('data.source', 'fallback')
        ->assertJsonPath('data.persona', 'techfusion_automata');

    expect(mb_strlen((string) $resp->json('data.draft'), 'UTF-8'))->toBeGreaterThan(10);
});

test('GET /crm/api/v2/system/health exposes reachable self_hosted_ai telemetry', function () {
    $user = selfHostedAiTestUser();

    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
    ]);

    Http::fake([
        'http://127.0.0.1:8080/health' => Http::response(['status' => 'ok'], 200),
        'http://127.0.0.1:8080/v1/models' => Http::response([
            'data' => [['id' => 'Qwen3-4B-Instruct-2507-Q4_0']],
        ], 200),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/crm/api/v2/system/health')
        ->assertOk()
        ->assertJsonStructure([
            'status',
            'timestamp',
            'alerts_count',
            'alerts',
            'self_hosted_ai' => ['provider', 'model', 'reachable', 'latency_ms'],
        ])
        ->assertJsonPath('self_hosted_ai.provider', 'local_openai')
        ->assertJsonPath('self_hosted_ai.model', 'Qwen3-4B-Instruct-2507-Q4_0')
        ->assertJsonPath('self_hosted_ai.reachable', true);

    expect($response->json('self_hosted_ai.latency_ms'))->toBeInt();
});

test('GET /crm/api/v2/system/health prefers llm_backend.model from /health when present', function () {
    $user = selfHostedAiTestUser();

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
            ],
        ], 200),
        'http://127.0.0.1:8080/v1/models' => Http::response([
            'data' => [['id' => 'qwen3.5-4b']],
        ], 200),
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/crm/api/v2/system/health')
        ->assertOk()
        ->assertJsonPath('self_hosted_ai.provider', 'local_openai')
        ->assertJsonPath('self_hosted_ai.model', 'Qwen/Qwen3-4B-Instruct-2507-Q4_0 (AMX)')
        ->assertJsonPath('self_hosted_ai.reachable', true);
});

test('GET /crm/api/v2/system/health reports unreachable self_hosted_ai when local LLM is down', function () {
    $user = selfHostedAiTestUser();

    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
    ]);

    Http::fake([
        'http://127.0.0.1:8080/health' => fn () => throw new ConnectionException('Connection refused'),
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/crm/api/v2/system/health')
        ->assertOk()
        ->assertJsonPath('self_hosted_ai', [
            'provider' => 'local_openai',
            'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
            'reachable' => false,
            'latency_ms' => null,
        ]);
});

test('OutreachCommentDrafter allows >=60s timeout for queued local_openai requests and varies IG/FB fallback across posts', function () {
    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'timeout_seconds' => 30,
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'IG Warmup Timeout Guard',
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'linkedin_url' => '',
        'profile_url' => 'https://www.instagram.com/brightsmile/',
        'normalized_handle' => 'brightsmile',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    $capturedOptions = null;
    $mockClient = Mockery::mock(OutreachLlmClient::class);
    $mockClient->shouldReceive('isConfigured')->andReturn(true);
    $mockClient->shouldReceive('chatText')
        ->once()
        ->andReturnUsing(function (string $system, string $user, array $options) use (&$capturedOptions): ?string {
            $capturedOptions = $options;

            return 'Love seeing those smile transformations!';
        });

    $drafter = new OutreachCommentDrafter($mockClient);
    $live = $drafter->draft($recipient, 'instagram', 'Full arch smiles in 24h', 'Bright Smile', 'https://www.instagram.com/p/abc1/');

    expect($live['source'])->toBe('live')
        ->and($capturedOptions['timeout_seconds'])->toBeGreaterThanOrEqual(60)
        ->and($capturedOptions['max_tokens'])->toBeLessThanOrEqual(80);

    // When local_openai fails across distinct posts, fallback should vary rather than repeat one string.
    $failingClient = Mockery::mock(OutreachLlmClient::class);
    $failingClient->shouldReceive('isConfigured')->andReturn(false);
    $fallbackDrafter = new OutreachCommentDrafter($failingClient);

    $drafts = collect([
        ['url' => 'https://www.instagram.com/p/post-1/', 'text' => 'Dental implants in 24h!'],
        ['url' => 'https://www.instagram.com/p/post-2/', 'text' => 'Happy Friday from the clinic!'],
        ['url' => 'https://www.instagram.com/p/post-3/', 'text' => 'Free whitening consultation this week.'],
        ['url' => 'https://www.instagram.com/p/post-4/', 'text' => 'Meet Dr Smith our lead prosthodontist.'],
    ])->map(fn (array $p) => $fallbackDrafter->draft($recipient, 'instagram', $p['text'], 'Bright Smile', $p['url'])['draft']);

    expect($drafts->unique()->count())->toBeGreaterThan(1);
});
