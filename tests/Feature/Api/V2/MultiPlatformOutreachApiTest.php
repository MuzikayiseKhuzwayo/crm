<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function outreachApiUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Outreach API User',
        'email' => 'outreach-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ], $attributes));
}

function outreachApiHeaders(User $user): array
{
    $token = $user->createToken('outreach-worker')->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00', 'UTC'));

    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

afterEach(function () {
    Carbon::setTestNow();
});

test('/crm/api/v2/outreach/* filters by account_key and platforms while /linkedin/* stays backward compatible', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $liCampaign = LinkedinCampaign::create([
        'name' => 'Legacy LI',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi from LinkedIn'],
        ],
    ]);

    $xCampaign = LinkedinCampaign::create([
        'name' => 'Dubstrata X',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'dubstrata',
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'like_posts', 'count' => 3],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 12, 'body' => '{Hey|Hi} {{first_name|there}}'],
        ],
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $liCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/legacy-prospect/',
        'profile_url' => 'https://www.linkedin.com/in/legacy-prospect/',
        'normalized_linkedin_slug' => 'legacy-prospect',
        'normalized_handle' => 'legacy-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'next_action_at' => now()->subMinute(),
    ]);

    $xRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $xCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'linkedin_url' => '',
        'profile_url' => 'https://x.com/quant_founder',
        'normalized_handle' => 'quant_founder',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'next_action_at' => now()->subMinute(),
    ]);

    // Legacy /linkedin/status sees ONLY platform=linkedin, account_key=default
    $this->getJson('/crm/api/v2/linkedin/status?worker_id=legacy-ext', $headers)
        ->assertOk()
        ->assertJsonPath('data.active_campaigns_count', 1)
        ->assertJsonPath('data.active_campaigns.0.name', 'Legacy LI')
        ->assertJsonPath('data.due_tasks_count', 1);

    // New /outreach/status scoped to account_key=dubstrata & platforms=x,instagram
    $this->getJson('/crm/api/v2/outreach/status?worker_id=dubstrata-worker&account_key=dubstrata&platforms=x,instagram', $headers)
        ->assertOk()
        ->assertJsonPath('data.active_campaigns_count', 1)
        ->assertJsonPath('data.active_campaigns.0.platform', 'x')
        ->assertJsonPath('data.active_campaigns.0.account_key', 'dubstrata')
        ->assertJsonPath('data.due_tasks_count', 1);

    // New /outreach/tasks/claim returns platform, account_key, brand_persona, profile_url, action_config
    $claimResp = $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'dubstrata-worker',
        'account_key' => 'dubstrata',
        'platforms' => ['x'],
    ], $headers)->assertOk();

    $claimResp
        ->assertJsonPath('data.recipient_external_id', $xRecipient->external_id)
        ->assertJsonPath('data.platform', 'x')
        ->assertJsonPath('data.account_key', 'dubstrata')
        ->assertJsonPath('data.brand_persona', 'dubstrata')
        ->assertJsonPath('data.profile_url', 'https://x.com/quant_founder')
        ->assertJsonPath('data.action', 'like_posts')
        ->assertJsonPath('data.action_config.like_count', 3);

    $leaseToken = $claimResp->json('data.lease_token');

    // Complete like_posts via /outreach/tasks/{recipient}/complete
    $this->postJson("/crm/api/v2/outreach/tasks/{$xRecipient->external_id}/complete", [
        'lease_token' => $leaseToken,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.status', LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->assertJsonPath('data.current_step', 1);

    // Sync X reply via /outreach/inbox/sync
    $this->postJson('/crm/api/v2/outreach/inbox/sync', [
        'platform' => 'x',
        'account_key' => 'dubstrata',
        'replies' => [
            ['slug' => '@quant_founder', 'snippet' => 'Interesting point, let us chat'],
        ],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.replied', 1);

    expect($xRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED);
});

test('/crm/api/v2/outreach/circuit-breaker/reset scopes by platform and account_key', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $xBroken = LinkedinCampaign::create([
        'name' => 'X Broken',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'dubstrata',
        'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
        'circuit_broken_at' => now(),
        'circuit_broken_reason' => 'rate_limited',
    ]);

    $igBroken = LinkedinCampaign::create([
        'name' => 'IG Broken',
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'account_key' => 'techfusion',
        'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
        'circuit_broken_at' => now(),
        'circuit_broken_reason' => 'captcha_detected',
    ]);

    $this->postJson('/crm/api/v2/outreach/circuit-breaker/reset', [
        'platform' => 'x',
        'account_key' => 'dubstrata',
        'resume' => true,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.reset_count', 1);

    expect($xBroken->fresh()->status)->toBe(LinkedinCampaign::STATUS_ACTIVE)
        ->and($igBroken->fresh()->status)->toBe(LinkedinCampaign::STATUS_CIRCUIT_BROKEN);
});

test('/crm/api/v2/outreach/draft-comment uses mocked LLM provider and falls back deterministically when no API key is configured', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $person = Person::create(['first_name' => 'Marcus', 'last_name' => 'Lin']);
    $lead = Lead::create([
        'title' => 'Apex Quant - Head of Research',
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'x_handle' => '@marcuslin',
    ]);

    $dubstrataCampaign = LinkedinCampaign::create([
        'name' => 'Dubstrata X Comments',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'dubstrata',
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $dubstrataCampaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'linkedin_url' => '',
        'profile_url' => 'https://x.com/marcuslin',
        'normalized_handle' => 'marcuslin',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    // 1. Fallback when no API key is configured for cloud provider
    config()->set('laravel-crm.outreach_ai.provider', 'gemini');
    config()->set('laravel-crm.outreach_ai.api_key', '');
    config()->set('laravel-crm.outreach_ai.base_url', '');

    $fallbackResp = $this->postJson('/crm/api/v2/outreach/draft-comment', [
        'recipient_external_id' => $recipient->external_id,
        'platform' => 'x',
        'post_text' => 'Orderbook imbalance signals degrade fast during macro announcement volatility.',
        'post_author' => 'Marcus Lin',
        'post_url' => 'https://x.com/marcuslin/status/12345',
    ], $headers)->assertOk();

    $fallbackResp
        ->assertJsonPath('data.persona', 'dubstrata')
        ->assertJsonPath('data.source', 'fallback');

    $fallbackDraft = (string) $fallbackResp->json('data.draft');
    expect(mb_strlen($fallbackDraft, 'UTF-8'))->toBeGreaterThan(10)
        ->and(mb_strlen($fallbackDraft, 'UTF-8'))->toBeLessThanOrEqual(280);

    // 2. Live provider (Gemini) with Http::fake() and >280-char truncation enforcement
    config()->set('laravel-crm.outreach_ai.provider', 'gemini');
    config()->set('laravel-crm.outreach_ai.api_key', 'test-gemini-key');
    config()->set('laravel-crm.outreach_ai.model', 'gemini-2.5-flash');

    $longReply = str_repeat('Regime-conditioned microstructure calibration avoids chasing ephemeral quote flickers. ', 5);

    Http::fake([
        'generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => $longReply],
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    $liveResp = $this->postJson('/crm/api/v2/outreach/draft-comment', [
        'recipient_external_id' => $recipient->external_id,
        'platform' => 'x',
        'post_text' => 'Orderbook imbalance signals degrade fast during macro announcement volatility.',
        'post_author' => 'Marcus Lin',
    ], $headers)->assertOk();

    $liveResp
        ->assertJsonPath('data.persona', 'dubstrata')
        ->assertJsonPath('data.source', 'live');

    $liveDraft = (string) $liveResp->json('data.draft');
    expect(mb_strlen($liveDraft, 'UTF-8'))->toBeLessThanOrEqual(280)
        ->and($liveResp->json('data.draft_text'))->toBe($liveDraft)
        ->and($liveDraft)->toContain('Regime-conditioned');

    // 3. Extension-compatible /crm/api/v2/outreach/comments/draft alias
    $this->postJson('/crm/api/v2/outreach/comments/draft', [
        'recipient_external_id' => $recipient->external_id,
        'platform' => 'x',
        'post_text' => 'Orderbook imbalance signals degrade fast during macro announcement volatility.',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.draft_text', $liveDraft);

    // 4. Hacker News platform is accepted for Alchemy Companion HN comment drafting
    $this->postJson('/crm/api/v2/outreach/comments/draft', [
        'recipient_external_id' => $recipient->external_id,
        'platform' => 'hackernews',
        'post_text' => 'Show HN: Deterministic retry queues for multi-tenant webhook pipelines.',
        'post_url' => 'https://news.ycombinator.com/item?id=12345678',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.draft_text', $liveDraft);
});

test('account_key aliases (techfusion -> techfusion_automata), wildcard all, and available_account_keys discovery work on status and claim', function () {
    $user = User::create([
        'name' => 'Techfusion Operator',
        'email' => 'tf-alias-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
        'crm_access' => true,
    ]);
    $headers = [
        'Authorization' => 'Bearer '.$user->createToken('worker')->plainTextToken,
        'Accept' => 'application/json',
    ];

    $campaign = LinkedinCampaign::create([
        'name' => 'Techfusion - Property Meta Ads (Facebook)',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'account_key' => 'techfusion_automata',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 23,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
        ],
        'user_owner_id' => $user->id,
    ]);

    $lead = Lead::create([
        'title' => 'Portugal Realty',
        'facebook' => 'https://www.facebook.com/portugalrealtyestate/',
        'user_owner_id' => $user->id,
    ]);

    app(LinkedinOutreachService::class)->enrollLeads($campaign, collect([$lead]));

    // 1. Mismatched key ('default') reports available_account_keys and active_campaigns_other_accounts_count
    $this->getJson('/crm/api/v2/outreach/status?worker_id=w1&account_key=default&platforms=facebook', $headers)
        ->assertOk()
        ->assertJsonPath('data.active_campaigns_count', 0)
        ->assertJsonPath('data.active_campaigns_other_accounts_count', 1)
        ->assertJsonPath('data.available_account_keys.0', 'techfusion_automata');

    // 2. Alias ('techfusion') matches 'techfusion_automata' on status AND claim
    $this->getJson('/crm/api/v2/outreach/status?worker_id=w1&account_key=techfusion&platforms=facebook', $headers)
        ->assertOk()
        ->assertJsonPath('data.active_campaigns_count', 1)
        ->assertJsonPath('data.due_tasks_count', 1)
        ->assertJsonPath('data.active_campaigns_other_accounts_count', 0);

    // 3. Wildcard ('all') matches all accounts
    $this->getJson('/crm/api/v2/outreach/status?worker_id=w1&account_key=all&platforms=facebook', $headers)
        ->assertOk()
        ->assertJsonPath('data.active_campaigns_count', 1)
        ->assertJsonPath('data.due_tasks_count', 1);

    // 4. Claim with alias ('techfusion') successfully claims the recipient
    $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'w1',
        'account_key' => 'techfusion',
        'platforms' => ['facebook'],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.platform', 'facebook')
        ->assertJsonPath('data.account_key', 'techfusion_automata')
        ->assertJsonPath('data.action', 'dm');

    // 5. Sync inbox with alias ('techfusion') and wildcard ('all') resolves 'techfusion_automata' campaigns
    $this->postJson('/crm/api/v2/outreach/inbox/sync', [
        'platform' => 'facebook',
        'account_key' => 'techfusion',
        'replies' => [
            ['slug' => 'portugalrealtyestate', 'snippet' => 'Sounds good, tell us more'],
        ],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.replied', 1);

    // 6. Scheduled posts claim + circuit-breaker reset + ingest campaign listing also honor account_key aliases and wildcard 'all'
    $post = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'account_key' => 'techfusion_automata',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'body' => 'Scheduled post for techfusion_automata',
        'scheduled_at' => now()->subMinute(),
    ]);

    $this->postJson('/crm/api/v2/outreach/posts/claim', [
        'worker_id' => 'w1',
        'account_key' => 'techfusion',
        'platforms' => ['facebook'],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.post_id', $post->external_id)
        ->assertJsonPath('data.account_key', 'techfusion_automata');

    $this->getJson('/crm/api/v2/outreach/campaigns?account_key=techfusion', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $campaign->update([
        'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
        'circuit_broken_at' => now(),
        'circuit_broken_reason' => 'rate_limited',
    ]);

    $this->postJson('/crm/api/v2/outreach/circuit-breaker/reset', [
        'platform' => 'facebook',
        'account_key' => 'techfusion',
        'resume' => true,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.reset_count', 1);

    expect($campaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_ACTIVE);
});

test('/crm/api/v2/outreach/status isolates a circuit-broken platform so active platforms continue running', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $skoolCampaign = LinkedinCampaign::create([
        'name' => 'Techfusion Skool',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
        'circuit_broken_at' => now(),
        'circuit_broken_reason' => 'rate_limited',
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'body' => 'Hey {{first_name}}'],
        ],
    ]);

    $linkedinCampaign = LinkedinCampaign::create([
        'name' => 'Techfusion LinkedIn',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}}'],
        ],
    ]);

    $liRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $linkedinCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/active-li-prospect/',
        'profile_url' => 'https://www.linkedin.com/in/active-li-prospect/',
        'normalized_linkedin_slug' => 'active-li-prospect',
        'normalized_handle' => 'active-li-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'next_action_at' => now()->subMinute(),
    ]);

    // Multi-platform status should NOT trip global circuit_broken while LinkedIn is active
    $this->getJson('/crm/api/v2/outreach/status?worker_id=w1&account_key=techfusion&platforms=skool,linkedin', $headers)
        ->assertOk()
        ->assertJsonPath('data.circuit_broken', false)
        ->assertJsonPath('data.circuit_broken_reason', null)
        ->assertJsonPath('data.active_campaigns_count', 1)
        ->assertJsonPath('data.due_tasks_count', 1)
        ->assertJsonCount(1, 'data.circuit_broken_platforms')
        ->assertJsonPath('data.circuit_broken_platforms.0.platform', 'skool')
        ->assertJsonPath('data.circuit_broken_platforms.0.reason', 'rate_limited')
        ->assertJsonPath('data.circuit_broken_platforms.0.campaign_id', $skoolCampaign->external_id);

    // Scoped strictly to skool: circuit_broken MUST still be true
    $this->getJson('/crm/api/v2/outreach/status?worker_id=w1&account_key=techfusion&platforms=skool', $headers)
        ->assertOk()
        ->assertJsonPath('data.circuit_broken', true)
        ->assertJsonPath('data.circuit_broken_reason', 'rate_limited')
        ->assertJsonPath('data.active_campaigns_count', 0);

    // LinkedIn task claim still succeeds while Skool is circuit-broken
    $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'w1',
        'account_key' => 'techfusion',
        'platforms' => ['skool', 'linkedin'],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.recipient_external_id', $liRecipient->external_id)
        ->assertJsonPath('data.platform', 'linkedin');
});

test('/crm/api/v2/outreach/status and limits expose and update weekly_dm_limit for skool without capping linkedin', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $skoolCampaign = LinkedinCampaign::create([
        'name' => 'Skool Weekly Cap API',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_dm_limit' => 20,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'body' => 'Hey {{first_name}}'],
        ],
    ]);

    $linkedinCampaign = LinkedinCampaign::create([
        'name' => 'LinkedIn Uncapped Weekly DM',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_dm_limit' => 30,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'body' => 'Hi {{first_name}}'],
        ],
    ]);

    $this->getJson('/crm/api/v2/outreach/status?worker_id=w1&account_key=techfusion&platforms=skool', $headers)
        ->assertOk()
        ->assertJsonPath('data.limits.weekly_dm_limit', 8)
        ->assertJsonPath('data.remaining_today.dm', 8);

    $this->getJson('/crm/api/v2/outreach/status?worker_id=w1&account_key=techfusion&platforms=linkedin', $headers)
        ->assertOk()
        ->assertJsonPath('data.limits.weekly_dm_limit', null)
        ->assertJsonPath('data.remaining_today.dm', 30);

    $this->postJson('/crm/api/v2/outreach/limits', [
        'platform' => 'skool',
        'account_key' => 'techfusion',
        'weekly_dm_limit' => 10,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1)
        ->assertJsonPath('data.limits.weekly_dm_limit', 10)
        ->assertJsonPath('data.remaining_today.dm', 10);

    expect($skoolCampaign->fresh()->weekly_dm_limit)->toBe(10)
        ->and($linkedinCampaign->fresh()->weekly_dm_limit)->toBeNull();

    // Verify migration is idempotent and reversible
    $migration = require dirname(__DIR__, 4).'/database/updates/2026_12_05_000001_add_weekly_dm_limit_to_linkedin_campaigns_table.php';
    $migration->up();
    $migration->down();
    $migration->up();

    expect($skoolCampaign->fresh()->weekly_dm_limit)->toBe(8)
        ->and($linkedinCampaign->fresh()->weekly_dm_limit)->toBeNull();
});

test('skool comment warm-up gate pauses in awaiting_comment_reply and unlocks nested reply on inbox comment_replies sync', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    // 1. Provision Skool campaign via API -> gets 4-step warm-up sequence and default 8/wk DM cap
    $campRes = $this->postJson('/crm/api/v2/outreach/campaigns', [
        'name' => 'Skool Comment Warm-Up Funnel',
        'platform' => 'skool',
        'account_key' => 'techfusion_automata',
        'status' => 'active',
        'warmup_enabled' => false,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
    ], $headers)->assertCreated();

    $campaign = LinkedinCampaign::where('external_id', $campRes->json('data.id'))->firstOrFail();
    expect($campaign->weekly_dm_limit)->toBe(8)
        ->and($campaign->sequence_steps[0]['action'])->toBe('comment')
        ->and($campaign->sequence_steps[0]['wait_for_reply'])->toBeTrue()
        ->and($campaign->sequence_steps[1]['action'])->toBe('comment')
        ->and($campaign->sequence_steps[1]['reply_to_comment'])->toBeTrue()
        ->and($campaign->sequence_steps[2]['action'])->toBe('dm');

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'linkedin_url' => 'https://www.skool.com/@skool-founder',
        'profile_url' => 'https://www.skool.com/@skool-founder',
        'normalized_linkedin_slug' => 'skool-founder',
        'normalized_handle' => 'skool-founder',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'next_action_at' => now()->subMinute(),
    ]);

    // 2. Claim & complete Step 1 (comment with wait_for_reply: true)
    $claim1 = $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'w-skool',
        'account_key' => 'techfusion_automata',
        'platforms' => ['skool'],
    ], $headers)->assertOk();

    expect($claim1->json('data.action'))->toBe('comment')
        ->and($claim1->json('data.step'))->toBe(1)
        ->and($claim1->json('data.action_config.wait_for_reply'))->toBeTrue();

    $this->postJson("/crm/api/v2/outreach/tasks/{$recipient->external_id}/complete", [
        'lease_token' => $claim1->json('data.lease_token'),
        'action' => 'comment',
        'message_preview' => 'Curious how you handle retry storms in that setup?',
        'metadata' => ['post_url' => 'https://www.skool.com/ai-builders/retry-post'],
    ], $headers)->assertOk();

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY)
        ->and($recipient->next_action_at)->toBeNull();

    // 3. Cannot claim Step 2 while awaiting comment reply
    $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'w-skool',
        'account_key' => 'techfusion_automata',
        'platforms' => ['skool'],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data', null);

    // 4. Worker syncs Skool notification comment_replies -> unlocks recipient for Turn-2 nested reply
    $this->postJson('/crm/api/v2/outreach/inbox/sync', [
        'platform' => 'skool',
        'account_key' => 'techfusion_automata',
        'comment_replies' => [
            [
                'slug' => '@skool-founder',
                'snippet' => 'We use dead-letter queues but still see duplicate webhooks!',
                'post_url' => 'https://www.skool.com/ai-builders/retry-post',
            ],
        ],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.comment_replies_unlocked', 1);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->metadata['reply_target_handle'])->toBe('skool-founder')
        ->and($recipient->metadata['reply_post_url'])->toBe('https://www.skool.com/ai-builders/retry-post');

    // Fast-forward next_action_at to claim Step 2 nested reply
    $recipient->update(['next_action_at' => now()->subSecond()]);

    $claim2 = $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'w-skool',
        'account_key' => 'techfusion_automata',
        'platforms' => ['skool'],
    ], $headers)->assertOk();

    expect($claim2->json('data.action'))->toBe('comment')
        ->and($claim2->json('data.step'))->toBe(2)
        ->and($claim2->json('data.target_url'))->toBe('https://www.skool.com/ai-builders/retry-post')
        ->and($claim2->json('data.action_config.reply_to_comment'))->toBeTrue()
        ->and($claim2->json('data.action_config.reply_to_handle'))->toBe('skool-founder')
        ->and($claim2->json('data.action_config.reply_context_snippet'))->toBe('We use dead-letter queues but still see duplicate webhooks!');
});

test('/crm/api/v2/outreach/status exposes per-campaign and per-platform telemetry and isolates LinkedIn caps from Facebook and switched campaigns', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $liExhausted = LinkedinCampaign::create([
        'name' => 'LinkedIn Campaign A',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 2,
        'weekly_connect_limit' => 50,
        'daily_dm_limit' => 20,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi from LI A'],
        ],
    ]);

    $fbCampaign = LinkedinCampaign::create([
        'name' => 'Facebook Campaign B',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 15,
        'weekly_connect_limit' => 80,
        'daily_dm_limit' => 30,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi from FB'],
        ],
    ]);

    // Exhaust LinkedIn Campaign A's daily connect cap (2/2)
    for ($i = 0; $i < 2; $i++) {
        LinkedinOutreachEvent::create([
            'linkedin_campaign_id' => $liExhausted->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'default',
            'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
            'occurred_at' => now()->subMinutes(10 + $i),
        ]);
    }

    $fbRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $fbCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'linkedin_url' => '',
        'profile_url' => 'https://www.facebook.com/jane.fb',
        'normalized_handle' => 'jane.fb',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'next_action_at' => now()->subMinute(),
    ]);

    // Status across LinkedIn + Facebook shows LinkedIn connect exhausted (2 sent, 0 left) while Facebook has 15 left and is allowed
    $statusResp = $this->getJson('/crm/api/v2/outreach/status?worker_id=w-multi&account_key=default&platforms=linkedin,facebook&action_filter=connect', $headers)
        ->assertOk();

    $statusResp
        ->assertJsonPath('data.next_eligible_at', null)
        ->assertJsonPath('data.platform_telemetry.linkedin.sent_today.connect', 2)
        ->assertJsonPath('data.platform_telemetry.linkedin.remaining_today.connect', 0)
        ->assertJsonPath('data.platform_telemetry.linkedin.allowed', false)
        ->assertJsonPath('data.platform_telemetry.linkedin.blocked_reason', 'daily_connect_limit_reached')
        ->assertJsonPath('data.platform_telemetry.facebook.sent_today.connect', 0)
        ->assertJsonPath('data.platform_telemetry.facebook.remaining_today.connect', 15)
        ->assertJsonPath('data.platform_telemetry.facebook.due_tasks_count', 1)
        ->assertJsonPath('data.platform_telemetry.facebook.allowed', true);

    // Claiming connect across both platforms succeeds with the Facebook recipient even though LinkedIn is capped
    $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'w-multi',
        'account_key' => 'default',
        'platforms' => ['linkedin', 'facebook'],
        'action_filter' => 'connect',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.recipient_external_id', $fbRecipient->external_id)
        ->assertJsonPath('data.platform', 'facebook');

    // Updating limits with platforms=['facebook'] only updates Facebook, leaving LinkedIn untouched
    $this->postJson('/crm/api/v2/outreach/limits', [
        'platforms' => ['facebook'],
        'daily_connect_limit' => 25,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1);

    expect($fbCampaign->fresh()->daily_connect_limit)->toBe(25)
        ->and($liExhausted->fresh()->daily_connect_limit)->toBe(2);
});

test('POST /crm/api/v2/outreach/limits clamps max_delay_seconds upward when min_delay_seconds exceeds it', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $campaign = LinkedinCampaign::create([
        'name' => 'Delay Clamp Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 30,
        'daily_dm_limit' => 30,
        'min_delay_seconds' => 20,
        'max_delay_seconds' => 70,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
    ]);

    $this->postJson('/crm/api/v2/outreach/limits', [
        'campaign_id' => $campaign->external_id,
        'min_delay_seconds' => 180,
    ], $headers)->assertOk();

    $fresh = $campaign->fresh();
    expect($fresh->min_delay_seconds)->toBe(180)
        ->and($fresh->max_delay_seconds)->toBe(180);
});

test('platform fairness counts recent transient retry failures so failing platforms do not starve healthy platforms', function () {
    $user = outreachApiUser();
    $headers = outreachApiHeaders($user);

    $xCampaign = LinkedinCampaign::create([
        'name' => 'Failing X Campaign',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 0,
        'daily_dm_limit' => 30,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hi on X'],
        ],
    ]);

    $liCampaign = LinkedinCampaign::create([
        'name' => 'Healthy LinkedIn Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 400,
        'daily_connect_limit' => 30,
        'daily_dm_limit' => 30,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi on LI'],
        ],
    ]);

    // LinkedIn had a send 10 minutes ago; X had an older event 6 hours ago.
    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $liCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'occurred_at' => now()->subMinutes(10),
    ]);
    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $xCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_FAILED,
        'occurred_at' => now()->subHours(6),
    ]);

    // X just had a transient retry failure 1 minute ago (attempt_count = 1, no event row emitted).
    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $xCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'linkedin_url' => '',
        'profile_url' => 'https://x.com/failing_lead',
        'normalized_handle' => 'failing_lead',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'attempt_count' => 1,
        'last_error_code' => 'transient_dom_error',
        'next_action_at' => now()->subMinute(),
        'updated_at' => now()->subMinute(),
    ]);

    $liRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $liCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/healthy-lead',
        'profile_url' => 'https://www.linkedin.com/in/healthy-lead',
        'normalized_linkedin_slug' => 'healthy-lead',
        'normalized_handle' => 'healthy-lead',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'attempt_count' => 0,
        'next_action_at' => now()->subMinute(),
    ]);

    // Because X's transient failure is more recent than LinkedIn's last send, LinkedIn wins the claim.
    $this->postJson('/crm/api/v2/outreach/tasks/claim', [
        'worker_id' => 'w-fairness',
        'account_key' => 'default',
        'platforms' => ['linkedin', 'x'],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.platform', 'linkedin')
        ->assertJsonPath('data.recipient_external_id', $liRecipient->external_id);
});
