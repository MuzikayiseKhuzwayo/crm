<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\ClassifyOutreachCandidatesJob;
use VentureDrake\LaravelCrm\Livewire\Channels\ChannelHub;
use VentureDrake\LaravelCrm\Livewire\Channels\DiscoveryTriageQueue;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\OutreachBrandVoice;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\CandidateClassificationService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function phase2ApiUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Phase 2 Discovery User',
        'email' => 'phase2-disc-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ], $attributes));
}

function phase2AuthHeaders(User $user): array
{
    $token = $user->createToken('phase2-worker')->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00', 'UTC'));
    config()->set('laravel-crm.teams', false);
    config()->set('laravel-crm.outreach_ai.provider', OutreachLlmClient::PROVIDER_LOCAL_OPENAI);
    config()->set('laravel-crm.outreach_ai.base_url', 'http://127.0.0.1:8080/v1');
    config()->set('laravel-crm.outreach_ai.model', 'Qwen3-4B-Instruct-2507-Q4_0');
    config()->set('laravel-crm.outreach_ai.discovery_keyword_fallback', false);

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

test('AC-04: CandidateClassificationService classifies Alchemy vs Dubstrata vs Ignore via LLM and fast-paths silent connections', function () {
    $alchemyVoice = OutreachBrandVoice::create([
        'brand_persona' => 'alchemy_b2b',
        'display_name' => 'Alchemy B2B Outbound',
        'positioning' => 'Direct, practical B2B outbound sales and deliverability engineering voice.',
    ]);

    $alchemy = ChannelIdentity::create([
        'external_id' => 'ci-p2-alchemy',
        'name' => 'Alchemy',
        'slug' => 'alchemy',
        'brand_voice_id' => $alchemyVoice->id,
        'metadata' => [
            'classification_context' => 'Outbound sales automation, B2B lead gen, email and LinkedIn warmup, CRM.',
        ],
    ]);

    $dubstrata = ChannelIdentity::create([
        'external_id' => 'ci-p2-dubstrata',
        'name' => 'Dubstrata',
        'slug' => 'dubstrata',
        'metadata' => [
            'classification_context' => 'Quantitative trading, algorithmic backtesting, institutional partners, Dubstrata Pty Ltd.',
        ],
    ]);

    $cAlchemy = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'vp-sales-saas',
        'display_name' => 'Jordan Blake',
        'headline' => 'VP of Sales at CloudScale',
        'company_name' => 'CloudScale',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'sample_messages' => [
            ['direction' => 'inbound', 'body' => 'We need better LinkedIn + email warmup for our 12 SDRs.', 'occurred_at' => '2026-12-18T14:00:00Z'],
        ],
    ]);

    $cDubstrata = OutreachContactCandidate::create([
        'platform' => 'email',
        'account_key' => 'muzi@dubstrata.com',
        'email' => 'elena@apexquant.io',
        'display_name' => 'Elena Vance',
        'headline' => 'Head of Quant Research',
        'company_name' => 'Apex Quant',
        'discovery_source' => OutreachContactCandidate::SOURCE_IMAP_INBOX,
        'sample_messages' => [
            ['direction' => 'inbound', 'subject' => 'Dubstrata backtesting', 'body' => 'Interested in evaluating your regime-switching backtest framework.', 'occurred_at' => '2026-12-18T15:00:00Z'],
        ],
    ]);

    $cIgnore = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'recruiter-blast',
        'display_name' => 'Chad Recruiter',
        'headline' => 'Technical Recruiter',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'sample_messages' => [
            ['direction' => 'inbound', 'body' => 'Are you open to a senior Java role in Ohio?', 'occurred_at' => '2026-12-18T16:00:00Z'],
        ],
    ]);

    // Silent connection: empty messages, empty headline, empty company -> deterministic fast-path (zero LLM)
    $cSilent = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'silent-conn',
        'display_name' => 'Sam Silent',
        'discovery_source' => OutreachContactCandidate::SOURCE_CONNECTIONS_LIST,
    ]);

    $llmPayload = json_encode([
        [
            'id' => $cAlchemy->id,
            'disposition' => 'lead',
            'venture_slug' => 'alchemy',
            'confidence' => 0.94,
            'summary' => 'VP Sales looking for LinkedIn and email warmup for 12 SDRs.',
            'reasoning' => 'Direct commercial need for Alchemy outbound and warmup engine.',
        ],
        [
            'id' => $cDubstrata->id,
            'disposition' => 'lead',
            'venture_slug' => 'dubstrata',
            'confidence' => 0.91,
            'summary' => 'Quant research head inquiring about Dubstrata backtesting framework.',
            'reasoning' => 'Matches Dubstrata institutional quantitative trading context.',
        ],
        [
            'id' => $cIgnore->id,
            'disposition' => 'ignore',
            'venture_slug' => null,
            'confidence' => 0.97,
            'summary' => 'Cold recruiter pitch for unrelated Java role.',
            'reasoning' => 'Recruiter noise unrelated to Alchemy or Dubstrata.',
        ],
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [
                ['message' => ['content' => $llmPayload]],
            ],
        ], 200),
    ]);

    $stats = app(CandidateClassificationService::class)->classifyPendingForTeam(null, 25);

    expect($stats)->toMatchArray([
        'processed' => 4,
        'deterministic' => 1,
        'llm' => 3,
        'fallback' => 0,
        'unclassified' => 0,
    ]);

    // Ensure the silent connection was never sent to the LLM prompt
    Http::assertSentCount(1);
    Http::assertSent(function ($request) use ($cSilent, $cAlchemy, $cDubstrata): bool {
        $body = json_encode($request->data());

        return str_contains($body, 'alchemy')
            && str_contains($body, 'dubstrata')
            && str_contains($body, 'Jordan Blake')
            && str_contains($body, 'Elena Vance')
            && ! str_contains($body, 'Sam Silent')
            && str_contains($body, (string) $cAlchemy->id)
            && str_contains($body, (string) $cDubstrata->id)
            && ! str_contains($body, '"id":'.$cSilent->id);
    });

    $cAlchemy->refresh();
    expect($cAlchemy->suggested_disposition)->toBe(OutreachContactCandidate::DISPOSITION_LEAD);
    expect($cAlchemy->suggested_channel_identity_id)->toBe($alchemy->id);
    expect($cAlchemy->ai_confidence)->toBe(0.94);
    expect($cAlchemy->classified_at)->not->toBeNull();
    expect($cAlchemy->metadata['classification_source'] ?? null)->toBe('llm');

    $cDubstrata->refresh();
    expect($cDubstrata->suggested_disposition)->toBe(OutreachContactCandidate::DISPOSITION_LEAD);
    expect($cDubstrata->suggested_channel_identity_id)->toBe($dubstrata->id);
    expect($cDubstrata->ai_confidence)->toBe(0.91);

    $cIgnore->refresh();
    expect($cIgnore->suggested_disposition)->toBe(OutreachContactCandidate::DISPOSITION_IGNORE);
    expect($cIgnore->suggested_channel_identity_id)->toBeNull();

    $cSilent->refresh();
    expect($cSilent->suggested_disposition)->toBe(OutreachContactCandidate::DISPOSITION_CONTACT);
    expect($cSilent->ai_confidence)->toBe(0.4);
    expect($cSilent->ai_summary)->toBe('Silent connection with no message history yet.');
    expect($cSilent->ai_reasoning)->toBe('No conversation context or headline available.');
    expect($cSilent->classified_at)->not->toBeNull();
    expect($cSilent->metadata['classification_source'] ?? null)->toBe('deterministic_silent');
});

test('CandidateClassificationService handles LLM outage gracefully without corrupting status and supports keyword fallback when enabled', function () {
    $dubstrata = ChannelIdentity::create([
        'external_id' => 'ci-p2-dub-fallback',
        'name' => 'Dubstrata',
        'slug' => 'dubstrata',
        'metadata' => [
            'classification_context' => 'Quantitative trading, algorithmic backtesting, institutional partners',
        ],
    ]);

    $candidate = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'quant-pm',
        'display_name' => 'Priya Quant',
        'headline' => 'Quantitative Trading Portfolio Manager',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'sample_messages' => [
            ['direction' => 'inbound', 'body' => 'Looking at algorithmic backtesting engines.', 'occurred_at' => '2026-12-18T12:00:00Z'],
        ],
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response(['error' => 'unavailable'], 503),
    ]);

    // Default: leaves classified_at = null so retry can classify later
    $first = app(CandidateClassificationService::class)->classifyBatch([$candidate]);
    expect($first['unclassified'])->toBe(1);
    expect($candidate->refresh()->classified_at)->toBeNull();
    expect($candidate->status)->toBe(OutreachContactCandidate::STATUS_PENDING_TRIAGE);

    // With explicit keyword fallback enabled
    config()->set('laravel-crm.outreach_ai.discovery_keyword_fallback', true);
    $second = app(CandidateClassificationService::class)->classifyBatch([$candidate]);
    expect($second['fallback'])->toBe(1);
    expect($candidate->refresh()->suggested_channel_identity_id)->toBe($dubstrata->id);
    expect($candidate->suggested_disposition)->toBe(OutreachContactCandidate::DISPOSITION_LEAD);
    expect($candidate->classified_at)->not->toBeNull();
    expect($candidate->metadata['classification_source'] ?? null)->toBe('keyword_fallback');
});

test('POST /api/v2/outreach/discovery/ingest dispatches ClassifyOutreachCandidatesJob when candidates are created or updated', function () {
    Queue::fake();
    config()->set('laravel-crm.teams', true);

    $user = phase2ApiUser(['current_team_id' => 88]);

    $this->withHeaders(phase2AuthHeaders($user))
        ->postJson('/crm/api/v2/outreach/discovery/ingest', [
            'platform' => 'linkedin',
            'account_key' => 'muzi-li',
            'discovery_source' => 'inbox_thread',
            'contacts' => [
                [
                    'handle' => 'alex-founder',
                    'display_name' => 'Alex Founder',
                    'headline' => 'Founder at SaaSCo',
                    'sample_messages' => [
                        ['direction' => 'inbound', 'body' => 'Interested in Alchemy outbound.', 'occurred_at' => '2026-12-18T15:00:00Z'],
                    ],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.created', 1);

    Queue::assertPushed(ClassifyOutreachCandidatesJob::class, function (ClassifyOutreachCandidatesJob $job): bool {
        return $job->teamId === 88;
    });
});

test('DiscoveryTriageQueue renders, filters, promotes with venture override, saves contact, ignores, and bulk approves high-confidence rows', function () {
    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
        'view crm settings',
        'edit crm settings',
        'create crm leads',
        'create crm people',
    ]);

    $alchemy = ChannelIdentity::create([
        'external_id' => 'ci-ui-alchemy',
        'name' => 'Alchemy',
        'slug' => 'alchemy',
    ]);
    $dubstrata = ChannelIdentity::create([
        'external_id' => 'ci-ui-dubstrata',
        'name' => 'Dubstrata',
        'slug' => 'dubstrata',
    ]);

    $highLead = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'jane-vp',
        'display_name' => 'Jane Doe',
        'headline' => 'VP Growth at RevOps Inc',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'suggested_disposition' => OutreachContactCandidate::DISPOSITION_LEAD,
        'suggested_channel_identity_id' => $alchemy->id,
        'ai_confidence' => 0.93,
        'ai_summary' => 'Asked for an Alchemy pilot quote.',
        'classified_at' => now(),
        'sample_messages' => [
            ['direction' => 'inbound', 'body' => 'Can you send pricing for 5 seats?', 'occurred_at' => '2026-12-18T10:00:00Z'],
        ],
    ]);

    $midContact = OutreachContactCandidate::create([
        'platform' => 'email',
        'account_key' => 'muzi@dubstrata.com',
        'email' => 'mentor@advisor.io',
        'display_name' => 'David Mentor',
        'headline' => 'Quant Advisor',
        'discovery_source' => OutreachContactCandidate::SOURCE_IMAP_INBOX,
        'suggested_disposition' => OutreachContactCandidate::DISPOSITION_CONTACT,
        'suggested_channel_identity_id' => $dubstrata->id,
        'ai_confidence' => 0.72,
        'ai_summary' => 'Warm quant advisor catching up.',
        'classified_at' => now(),
    ]);

    $bulkLead = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'bulk-quant',
        'display_name' => 'Elena Quant',
        'headline' => 'Head of Quant at Apex',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'suggested_disposition' => OutreachContactCandidate::DISPOSITION_LEAD,
        'suggested_channel_identity_id' => $dubstrata->id,
        'ai_confidence' => 0.91,
        'ai_summary' => 'Wants Dubstrata backtesting demo.',
        'classified_at' => now(),
    ]);

    $noiseCandidate = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'normalized_handle' => 'spam-guy',
        'display_name' => 'Spam Vendor',
        'headline' => 'Lead Gen Agency',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'suggested_disposition' => OutreachContactCandidate::DISPOSITION_IGNORE,
        'ai_confidence' => 0.96,
        'ai_summary' => 'Cold vendor pitch.',
        'classified_at' => now(),
    ]);

    $this->get(route('laravel-crm.channels.discovery'))->assertOk();

    // Filter by venture, disposition, platform, search, and toggle preview
    Livewire::test(DiscoveryTriageQueue::class)
        ->assertSee('Jane Doe')
        ->assertSee('David Mentor')
        ->set('ventureFilter', (string) $dubstrata->id)
        ->assertSee('David Mentor')
        ->assertDontSee('Jane Doe')
        ->set('ventureFilter', 'all')
        ->set('platformFilter', 'email')
        ->assertSee('David Mentor')
        ->assertDontSee('Jane Doe')
        ->set('platformFilter', 'all')
        ->set('dispositionFilter', 'ignore')
        ->assertSee('Spam Vendor')
        ->assertDontSee('Jane Doe')
        ->set('dispositionFilter', 'all')
        ->call('toggleExpand', $highLead->id)
        ->assertSee('Can you send pricing for 5 seats?')
        // Override Jane Doe's venture from Alchemy -> Dubstrata before promoting
        ->set("ventureOverrides.{$highLead->id}", (string) $dubstrata->id)
        ->call('promoteToLead', $highLead->id)
        ->call('saveAsContact', $midContact->id)
        ->call('ignoreCandidate', $noiseCandidate->id);

    $highLead->refresh();
    expect($highLead->status)->toBe(OutreachContactCandidate::STATUS_PROMOTED_LEAD);
    expect($highLead->suggested_channel_identity_id)->toBe($dubstrata->id);
    $promotedLead = Lead::withoutGlobalScopes()->find($highLead->promoted_lead_id);
    expect($promotedLead)->not->toBeNull();
    expect($promotedLead->labels()->where('name', 'Dubstrata')->exists())->toBeTrue();

    expect($midContact->refresh()->status)->toBe(OutreachContactCandidate::STATUS_SAVED_CONTACT);
    expect($noiseCandidate->refresh()->status)->toBe(OutreachContactCandidate::STATUS_IGNORED);

    // Bulk approve high-confidence promotes remaining >= 0.85 lead (Elena Quant)
    Livewire::test(DiscoveryTriageQueue::class)
        ->call('bulkApproveHighConfidence');

    expect($bulkLead->refresh()->status)->toBe(OutreachContactCandidate::STATUS_PROMOTED_LEAD);
    expect(Person::withoutGlobalScopes()->count())->toBe(3);
});

test('ChannelHub edits venture classification_context, creates a new venture identity, opens discovery tab, and triggers 1-click sweep', function () {
    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
        'view crm settings',
        'edit crm settings',
    ]);

    $alchemy = ChannelIdentity::create([
        'external_id' => 'ci-hub-alchemy',
        'name' => 'Alchemy',
        'slug' => 'alchemy',
    ]);

    $social = SocialAccountHealth::create([
        'external_id' => 'sah-hub-1',
        'channel_identity_id' => $alchemy->id,
        'platform' => 'linkedin',
        'account_key' => 'muzi-li',
        'score' => 95,
        'status' => 'healthy',
    ]);

    Livewire::test(ChannelHub::class)
        ->assertSee('Touchpoint Discovery')
        ->call('startTouchpointSweep')
        ->call('setTab', 'discovery')
        ->assertSet('activeTab', 'discovery')
        ->call('setTab', 'identity')
        ->set("classificationContexts.{$alchemy->id}", 'B2B outbound sales, email/LinkedIn warmup, CRM')
        ->call('saveClassificationContext', $alchemy->id)
        ->call('toggleAddVentureForm')
        ->assertSet('showAddVentureForm', true)
        ->set('newVentureName', 'Dubstrata')
        ->set('newVentureContext', 'Quantitative trading and institutional backtesting')
        ->call('createVentureIdentity')
        ->assertSet('showAddVentureForm', false);

    expect($social->refresh()->discovery_sweep_requested_at)->not->toBeNull();
    expect($alchemy->refresh()->metadata['classification_context'] ?? null)
        ->toBe('B2B outbound sales, email/LinkedIn warmup, CRM');

    $dubstrata = ChannelIdentity::withoutGlobalScopes()->where('slug', 'dubstrata')->first();
    expect($dubstrata)->not->toBeNull();
    expect($dubstrata->name)->toBe('Dubstrata');
    expect($dubstrata->metadata['classification_context'] ?? null)
        ->toBe('Quantitative trading and institutional backtesting');
});
