<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Jobs\ClassifyOutreachCandidatesJob;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\CandidateClassificationService;
use VentureDrake\LaravelCrm\Services\CandidateTriageService;
use VentureDrake\LaravelCrm\Services\SocialAccountHealthService;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00', 'UTC'));
    config()->set('laravel-crm.teams', false);
    config()->set('laravel-crm.outreach_ai.provider', OutreachLlmClient::PROVIDER_LOCAL_OPENAI);
    config()->set('laravel-crm.outreach_ai.base_url', 'http://127.0.0.1:8080/v1');
    config()->set('laravel-crm.outreach_ai.model', 'Qwen3-4B-Instruct-2507-Q4_0');
    config()->set('laravel-crm.discovery.auto_sweep_on_onboarding', true);
    config()->set('laravel-crm.discovery.auto_promote_leads', true);
    config()->set('laravel-crm.discovery.auto_promote_min_confidence', 0.75);
    config()->set('laravel-crm.discovery.auto_ignore_noise', true);
    config()->set('laravel-crm.discovery.auto_ignore_min_confidence', 0.85);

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

test('Zero-Touch: first SocialAccountHealth creation automatically signals discovery_sweep_requested_at', function () {
    $service = app(SocialAccountHealthService::class);

    $health = $service->evaluateAccount('instagram', 'creator-handle', null);

    expect($health->discovery_sweep_requested_at)->not->toBeNull();
    expect($health->discovery_sweep_requested_at->toIso8601String())->toBe('2026-12-20T09:00:00+00:00');

    // Subsequent evaluations do not overwrite an existing sweep timestamp.
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
    $refreshed = $service->evaluateAccount('instagram', 'creator-handle', null);
    expect($refreshed->discovery_sweep_requested_at->toIso8601String())->toBe('2026-12-20T09:00:00+00:00');

    // Config flag disables auto-sweep signal on new accounts.
    config()->set('laravel-crm.discovery.auto_sweep_on_onboarding', false);
    $disabledHealth = $service->evaluateAccount('facebook', 'no-auto-sweep', null);
    expect($disabledHealth->discovery_sweep_requested_at)->toBeNull();
});

test('Zero-Touch: ClassifyOutreachCandidatesJob auto-promotes high-confidence leads, seeds Pass 2 backfill cursor, and auto-ignores noise', function () {
    $venture = ChannelIdentity::create([
        'external_id' => 'ci-zt-alchemy',
        'name' => 'Alchemy',
        'slug' => 'alchemy',
        'metadata' => ['classification_context' => 'B2B outbound sales automation'],
    ]);

    $leadCandidate = OutreachContactCandidate::create([
        'platform' => 'instagram',
        'account_key' => 'founder-ig',
        'normalized_handle' => 'warm-founder',
        'display_name' => 'Alex Rivera',
        'company_name' => 'ScaleOps',
        'profile_url' => 'https://www.instagram.com/warm-founder/',
        'thread_url' => 'https://www.instagram.com/direct/t/12345/',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'sample_messages' => [
            ['direction' => 'inbound', 'body' => 'Hey, can you send pricing for your outbound automation?', 'occurred_at' => '2026-12-19T12:00:00Z'],
        ],
    ]);

    $noiseCandidate = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'founder-li',
        'normalized_handle' => 'spam-recruiter',
        'display_name' => 'Spam Recruiter',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'sample_messages' => [
            ['direction' => 'inbound', 'body' => 'Are you open to a new W2 contract role?', 'occurred_at' => '2026-12-19T12:05:00Z'],
        ],
    ]);

    $silentCandidate = OutreachContactCandidate::create([
        'platform' => 'linkedin',
        'account_key' => 'founder-li',
        'normalized_handle' => 'silent-conn',
        'display_name' => 'Silent Connection',
        'discovery_source' => OutreachContactCandidate::SOURCE_CONNECTIONS_LIST,
        'sample_messages' => [],
    ]);

    $llmPayload = json_encode([
        'items' => [
            [
                'id' => $leadCandidate->id,
                'disposition' => 'lead',
                'venture_slug' => 'alchemy',
                'confidence' => 0.92,
                'summary' => 'Asked for outbound automation pricing.',
                'reasoning' => 'Direct buying intent.',
            ],
            [
                'id' => $noiseCandidate->id,
                'disposition' => 'ignore',
                'venture_slug' => null,
                'confidence' => 0.94,
                'summary' => 'Recruiter spam.',
                'reasoning' => 'Unrelated job pitch.',
            ],
        ],
    ]);

    Http::fake([
        'http://127.0.0.1:8080/v1/chat/completions' => Http::response([
            'choices' => [
                ['message' => ['content' => $llmPayload]],
            ],
        ], 200),
    ]);

    $job = new ClassifyOutreachCandidatesJob(null);
    $job->handle(app(CandidateClassificationService::class), app(CandidateTriageService::class));

    $leadCandidate->refresh();
    $noiseCandidate->refresh();
    $silentCandidate->refresh();

    // 1. High-confidence lead was auto-promoted to Lead + Person + Pass 2 cursor
    expect($leadCandidate->status)->toBe(OutreachContactCandidate::STATUS_PROMOTED_LEAD);
    expect($leadCandidate->promoted_lead_id)->not->toBeNull();
    expect($leadCandidate->person_id)->not->toBeNull();
    expect(Lead::find($leadCandidate->promoted_lead_id))->not->toBeNull();
    expect(Person::find($leadCandidate->person_id))->not->toBeNull();

    $cursor = OutreachBackfillCursor::where('lead_id', $leadCandidate->promoted_lead_id)
        ->where('platform', 'instagram')
        ->first();
    expect($cursor)->not->toBeNull();
    expect($cursor->status)->toBe(OutreachBackfillCursor::STATUS_PENDING);

    // 2. High-confidence noise was auto-ignored
    expect($noiseCandidate->status)->toBe(OutreachContactCandidate::STATUS_IGNORED);

    // 3. Silent connection (0.40 confidence) stays in pending_triage for optional human review
    expect($silentCandidate->status)->toBe(OutreachContactCandidate::STATUS_PENDING_TRIAGE);
});

test('Zero-Touch: autoTriageClassified respects disabled config flags', function () {
    config()->set('laravel-crm.discovery.auto_promote_leads', false);
    config()->set('laravel-crm.discovery.auto_ignore_noise', false);

    $candidate = OutreachContactCandidate::create([
        'platform' => 'x',
        'account_key' => 'founder-x',
        'normalized_handle' => 'manual-only',
        'display_name' => 'Manual Review Prospect',
        'discovery_source' => OutreachContactCandidate::SOURCE_INBOX_THREAD,
        'suggested_disposition' => OutreachContactCandidate::DISPOSITION_LEAD,
        'ai_confidence' => 0.99,
        'classified_at' => now(),
    ]);

    $stats = app(CandidateTriageService::class)->autoTriageClassified(null);

    expect($stats)->toBe(['promoted' => 0, 'ignored' => 0, 'kept_pending' => 0]);
    expect($candidate->fresh()->status)->toBe(OutreachContactCandidate::STATUS_PENDING_TRIAGE);
});
