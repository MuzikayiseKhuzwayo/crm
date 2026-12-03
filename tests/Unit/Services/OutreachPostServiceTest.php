<?php

use Carbon\Carbon;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;
use VentureDrake\LaravelCrm\Services\OutreachPostService;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

test('claimNextPost atomically leases due posts, skips future/draft posts, and filters by platform and account_key', function () {
    $service = new OutreachPostService;

    // Draft (should not claim)
    OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'body' => 'Draft post',
        'status' => OutreachPost::STATUS_DRAFT,
        'scheduled_at' => now()->subMinute(),
    ]);

    // Future scheduled (should not claim)
    OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'body' => 'Future post',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->addHour(),
    ]);

    // Due Skool post for dubstrata
    $skoolPost = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'dubstrata',
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'target_url' => 'https://www.skool.com/dubstrata-ai',
        'title' => 'AI Automation Playbook',
        'body' => 'Full breakdown inside.',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinutes(5),
    ]);

    // Due X thread for techfusion
    $xPost = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'techfusion',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'body' => 'Thread 1/2: Why multi-agent workflows win.',
        'thread_items' => ['Thread 2/2: Deterministic leases prevent duplicates.'],
        'media_urls' => ['https://cdn.example.com/chart.png'],
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinutes(2),
    ]);

    // Claim filtered to techfusion + x
    $claimedX = $service->claimNextPost(null, 'worker-1', 300, 'techfusion', ['x']);
    expect($claimedX)->not->toBeNull();
    expect($claimedX['post_id'])->toBe($xPost->external_id);
    expect($claimedX['platform'])->toBe('x');
    expect($claimedX['thread_items'])->toBe(['Thread 2/2: Deterministic leases prevent duplicates.']);
    expect($claimedX['media_urls'])->toBe(['https://cdn.example.com/chart.png']);
    expect($claimedX['lease_token'])->not->toBeEmpty();

    // Second claim for techfusion + x returns null (already leased)
    expect($service->claimNextPost(null, 'worker-2', 300, 'techfusion', ['x']))->toBeNull();

    // Claim for dubstrata returns Skool post
    $claimedSkool = $service->claimNextPost(null, 'worker-1', 300, 'dubstrata');
    expect($claimedSkool)->not->toBeNull();
    expect($claimedSkool['post_id'])->toBe($skoolPost->external_id);
    expect($claimedSkool['title'])->toBe('AI Automation Playbook');
    expect($claimedSkool['target_url'])->toBe('https://www.skool.com/dubstrata-ai');
});

test('reclaimExpiredLeases returns expired leased posts back to scheduled so another worker can claim', function () {
    $service = new OutreachPostService;

    $post = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'body' => 'Leased post that timed out',
        'status' => OutreachPost::STATUS_LEASED,
        'scheduled_at' => now()->subMinutes(30),
        'lease_token' => 'stale-token-123',
        'leased_at' => now()->subMinutes(15),
        'lease_expires_at' => now()->subMinutes(5),
        'worker_id' => 'dead-worker',
    ]);

    $claimed = $service->claimNextPost(null, 'fresh-worker', 300);

    expect($claimed)->not->toBeNull();
    expect($claimed['post_id'])->toBe($post->external_id);
    expect($claimed['lease_token'])->not->toBe('stale-token-123');

    $post->refresh();
    expect($post->status)->toBe(OutreachPost::STATUS_LEASED);
    expect($post->worker_id)->toBe('fresh-worker');
});

test('LinkedinSafetyGovernor enforces per-(platform, account_key) daily post cap and circuit breaker', function () {
    $governor = new LinkedinSafetyGovernor;
    $service = new OutreachPostService($governor);

    config()->set('laravel-crm.outreach_posts.daily_limits.linkedin', 2);

    // 2 published posts today for (linkedin, dubstrata)
    for ($i = 1; $i <= 2; $i++) {
        OutreachPost::create([
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'dubstrata',
            'body' => "Published #{$i}",
            'status' => OutreachPost::STATUS_PUBLISHED,
            'published_at' => now()->subMinutes(10 * $i),
        ]);
    }

    // Pending scheduled post for (linkedin, dubstrata) should be blocked by cap
    $blockedPost = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'body' => 'Third post today',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinute(),
    ]);

    $eval = $governor->evaluatePostCap(null, 'linkedin', 'dubstrata');
    expect($eval['allowed'])->toBeFalse();
    expect($eval['reason'])->toBe('daily_post_limit_reached');
    expect($eval['remaining_today'])->toBe(0);
    expect($eval['next_eligible_at'])->not->toBeNull();

    // Another account_key ('techfusion') on the same platform is still allowed
    $allowedPost = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion',
        'body' => 'Techfusion post #1',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinute(),
    ]);

    $claimed = $service->claimNextPost(null, 'worker-1');
    expect($claimed)->not->toBeNull();
    expect($claimed['post_id'])->toBe($allowedPost->external_id);

    // Circuit breaker on (x, techfusion) blocks X posts for techfusion
    LinkedinCampaign::create([
        'name' => 'Broken X Campaign',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'techfusion',
        'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
        'circuit_broken_at' => now()->subMinutes(5),
        'circuit_broken_reason' => 'rate_limited',
    ]);

    $cbEval = $governor->evaluatePostCap(null, 'x', 'techfusion');
    expect($cbEval['allowed'])->toBeFalse();
    expect($cbEval['reason'])->toBe('circuit_breaker_open');

    // Clean assertion on blocked post remaining scheduled
    expect($blockedPost->fresh()->status)->toBe(OutreachPost::STATUS_SCHEDULED);
});

test('completePost and failPost enforce lease tokens, transient backoff, cancel release, and circuit breaker tripping', function () {
    $service = new OutreachPostService;

    $post = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'body' => 'Test lifecycle post',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinute(),
    ]);

    $claimed = $service->claimNextPost(null, 'worker-1');
    $post->refresh();

    // Bad lease token throws
    expect(fn () => $service->completePost($post, 'wrong-token', 'https://linkedin.com/posts/1'))
        ->toThrow(RuntimeException::class, 'invalid_lease_token');

    // Operator cancel returns to scheduled without incrementing attempt_count
    $cancelled = $service->failPost($post, $claimed['lease_token'], 'operator_cancelled', 'Cancelled in Co-Pilot');
    expect($cancelled->status)->toBe(OutreachPost::STATUS_SCHEDULED);
    expect($cancelled->attempt_count)->toBe(0);
    expect($cancelled->lease_token)->toBeNull();

    // Transient DOM error increments attempt_count and reschedules with backoff
    $claimed2 = $service->claimNextPost(null, 'worker-1');
    $retried = $service->failPost($post->fresh(), $claimed2['lease_token'], 'transient_dom_error', 'Modal slow');
    expect($retried->status)->toBe(OutreachPost::STATUS_SCHEDULED);
    expect($retried->attempt_count)->toBe(1);
    expect($retried->scheduled_at->isAfter(now()))->toBeTrue();

    // Advance past backoff and complete
    Carbon::setTestNow(now()->addMinutes(10));
    $claimed3 = $service->claimNextPost(null, 'worker-1');
    $published = $service->completePost($post->fresh(), $claimed3['lease_token'], 'https://www.linkedin.com/feed/update/urn:li:activity:999');
    expect($published->status)->toBe(OutreachPost::STATUS_PUBLISHED);
    expect($published->published_url)->toBe('https://www.linkedin.com/feed/update/urn:li:activity:999');
    expect($published->published_at)->not->toBeNull();
    expect($published->lease_token)->toBeNull();

    // Circuit breaker error on a new post trips active campaign for same (platform, account_key)
    $activeCampaign = LinkedinCampaign::create([
        'name' => 'Active LI Dubstrata',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $cbPost = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'body' => 'Rate limited post',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinute(),
    ]);

    $claimed4 = $service->claimNextPost(null, 'worker-1');
    $failed = $service->failPost($cbPost->fresh(), $claimed4['lease_token'], 'rate_limited', '429 Too Many Requests');
    expect($failed->status)->toBe(OutreachPost::STATUS_FAILED);
    expect($activeCampaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_CIRCUIT_BROKEN);
    expect($activeCampaign->fresh()->circuit_broken_reason)->toBe('rate_limited');
});
