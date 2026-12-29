<?php

use Carbon\Carbon;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\ChannelHealthOverviewService;
use VentureDrake\LaravelCrm\Services\SocialAccountHealthService;

test('evaluates healthy social account in advisory mode with non-round engagement metrics', function () {
    $now = Carbon::parse('2026-12-09 14:00:00');

    $campaign = LinkedinCampaign::create([
        'name' => 'IG Warm Outreach',
        'platform' => 'instagram',
        'account_key' => 'brand_ig',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'dms_sent_count' => 37,
        'replied_count' => 7, // 18.9% reply rate -> healthy engagement (25/25)
    ]);

    for ($i = 0; $i < 13; $i++) {
        LinkedinOutreachEvent::create([
            'linkedin_campaign_id' => $campaign->id,
            'platform' => 'instagram',
            'account_key' => 'brand_ig',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'occurred_at' => $now->copy()->subHours(2),
        ]);
    }

    $service = app(SocialAccountHealthService::class);
    $health = $service->evaluateAccount('instagram', 'brand_ig', null, $now);

    expect($health->score)->toBe(100)
        ->and($health->status)->toBe(SocialAccountHealth::STATUS_HEALTHY)
        ->and($health->mode)->toBe(SocialAccountHealth::MODE_ADVISORY)
        ->and($health->trust_score)->toBe(35)
        ->and($health->velocity_score)->toBe(25)
        ->and($health->engagement_score)->toBe(25)
        ->and($health->friction_score)->toBe(15)
        ->and($health->isProbationActive())->toBeFalse();

    $policy = $health->pacingPolicy();
    expect($policy['mode'])->toBe('advisory')
        ->and($policy['probation_active'])->toBeFalse()
        ->and($policy['delay_multiplier'])->toBe(1.0)
        ->and($policy['daily_cap_percent'])->toBe(100)
        ->and($policy['disable_backfill'])->toBeFalse();
});

test('account_suspended incident triggers 14-day probation with enforced safety pacing even in advisory mode', function () {
    $now = Carbon::parse('2026-12-09 14:00:00');
    Carbon::setTestNow($now);

    try {
        $campaign = LinkedinCampaign::create([
            'name' => 'IG Cold',
            'platform' => 'instagram',
            'account_key' => 'default',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'dms_sent_count' => 43,
            'replied_count' => 1, // 2.3% reply rate -> low engagement (7/25)
        ]);

        for ($i = 0; $i < 4; $i++) {
            LinkedinCampaignRecipient::create([
                'linkedin_campaign_id' => $campaign->id,
                'linkedin_url' => "https://www.instagram.com/user{$i}/",
                'status' => LinkedinCampaignRecipient::STATUS_FAILED,
                'last_error_code' => 'transient_dom_error',
                'updated_at' => $now->copy()->subHours(1),
            ]);
        }

        $service = app(SocialAccountHealthService::class);
        $health = $service->recordIncident('instagram', 'default', 'account_suspended', null, $now);

        expect($health->last_incident_code)->toBe('account_suspended')
            ->and($health->probation_until)->not->toBeNull()
            ->and((int) round($now->diffInDays($health->probation_until)))->toBe(14)
            ->and($health->isProbationActive($now))->toBeTrue()
            ->and($health->status)->toBeIn([SocialAccountHealth::STATUS_WARNING, SocialAccountHealth::STATUS_CRITICAL])
            ->and($health->score)->toBeLessThan(80);

        $payload = $service->toWorkerPayload($health);
        expect($payload['probation_active'])->toBeTrue()
            ->and($payload['pacing_policy']['delay_multiplier'])->toBe(2.0)
            ->and($payload['pacing_policy']['daily_cap_percent'])->toBe(40)
            ->and($payload['pacing_policy']['disable_backfill'])->toBeTrue()
            ->and($payload['pacing_policy']['min_delay_seconds'])->toBe(90);

        // Clearing probation restores non-probation advisory pacing
        $cleared = $service->clearProbation($health, $now);
        expect($cleared->isProbationActive($now))->toBeFalse()
            ->and($cleared->pacingPolicy()['disable_backfill'])->toBeFalse()
            ->and($cleared->pacingPolicy()['delay_multiplier'])->toBe(1.0);
    } finally {
        Carbon::setTestNow();
    }
});

test('outreach status endpoint exposes platform_health and fail endpoint accepts account_suspended', function () {
    $user = $this->actingAsUserWithPermissions(['view crm leads', 'edit crm leads']);

    $campaign = LinkedinCampaign::create([
        'name' => 'IG Status Health Test',
        'platform' => 'instagram',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $statusResp = $this->getJson('/crm/api/v2/outreach/status?platforms=instagram&account_key=default');
    $statusResp->assertOk()
        ->assertJsonPath('data.platform_health.instagram.platform', 'instagram')
        ->assertJsonPath('data.platform_health.instagram.mode', 'advisory')
        ->assertJsonPath('data.platform_health.instagram.probation_active', false);

    $recipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.instagram.com/prospect.one/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'lease-ig-susp-1',
        'leased_at' => now(),
        'lease_expires_at' => now()->addMinutes(5),
    ]);

    $failResp = $this->postJson("/crm/api/v2/outreach/tasks/{$recipient->external_id}/fail", [
        'lease_token' => 'lease-ig-susp-1',
        'error_code' => 'account_suspended',
        'error_message' => 'Instagram account suspension page detected.',
    ]);

    $failResp->assertOk()
        ->assertJsonPath('data.circuit_broken', true)
        ->assertJsonPath('data.circuit_broken_reason', 'account_suspended');

    $afterResp = $this->getJson('/crm/api/v2/outreach/status?platforms=instagram&account_key=default');
    $afterResp->assertOk()
        ->assertJsonPath('data.platform_health.instagram.probation_active', true)
        ->assertJsonPath('data.platform_health.instagram.pacing_policy.disable_backfill', true);
});

test('channel health overview service unifies email and social snapshots sorted worst-score-first', function () {
    EmailDomainHealth::create([
        'domain' => 'healthy.test',
        'score' => 95,
        'status' => EmailDomainHealth::STATUS_HEALTHY,
        'checked_at' => now(),
    ]);

    SocialAccountHealth::create([
        'platform' => 'instagram',
        'account_key' => 'main_ig',
        'score' => 41,
        'status' => SocialAccountHealth::STATUS_CRITICAL,
        'mode' => SocialAccountHealth::MODE_ADVISORY,
        'probation_until' => now()->addDays(10),
        'checked_at' => now(),
    ]);

    $overview = app(ChannelHealthOverviewService::class);
    $snapshots = $overview->snapshots();
    $summary = $overview->summary();

    expect($snapshots)->toHaveCount(2)
        ->and($snapshots[0]['channel'])->toBe('instagram')
        ->and($snapshots[0]['score'])->toBe(41)
        ->and($snapshots[1]['channel'])->toBe('email')
        ->and($snapshots[1]['score'])->toBe(95)
        ->and($summary)->toMatchArray([
            'total' => 2,
            'healthy' => 1,
            'warning' => 0,
            'critical' => 1,
            'probation' => 1,
        ]);
});

test('evaluateAccount recovers probation from historical circuit_breaker_tripped events after campaign reset and respects clearProbation', function () {
    $now = Carbon::parse('2026-12-10 04:00:00');
    $incidentAt = $now->copy()->subHours(14);

    // Campaign already reset (circuit_broken_at = null, status = active) before SocialAccountHealth row exists
    $campaign = LinkedinCampaign::create([
        'name' => 'IG Dental',
        'platform' => 'instagram',
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'circuit_broken_at' => null,
        'circuit_broken_reason' => null,
    ]);

    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => 'instagram',
        'account_key' => 'techfusion_automata',
        'action' => LinkedinOutreachEvent::ACTION_CIRCUIT_BREAKER_TRIPPED,
        'payload' => [
            'reason' => 'captcha_detected',
            'message' => 'Instagram security challenge detected (https://www.instagram.com/accounts/suspended/).',
        ],
        'occurred_at' => $incidentAt,
    ]);

    $service = app(SocialAccountHealthService::class);
    $health = $service->evaluateAccount('instagram', 'techfusion_automata', null, $now);

    expect($health->last_incident_code)->toBe('captcha_detected')
        ->and($health->last_incident_at?->equalTo($incidentAt))->toBeTrue()
        ->and($health->probation_until?->equalTo($incidentAt->copy()->addDays(14)))->toBeTrue()
        ->and($health->status)->toBe(SocialAccountHealth::STATUS_WARNING)
        ->and($health->pacingPolicy()['probation_active'])->toBeTrue()
        ->and($health->pacingPolicy()['daily_cap_percent'])->toBe(40)
        ->and($health->pacingPolicy()['disable_backfill'])->toBeTrue();

    // Operator explicitly clears probation -> subsequent evaluateAccount must NOT re-arm it for the same incident
    $cleared = $service->clearProbation($health, $now);
    $rechecked = $service->evaluateAccount('instagram', 'techfusion_automata', null, $now->copy()->addMinutes(5));

    expect($cleared->probation_until)->toBeNull()
        ->and($rechecked->probation_until)->toBeNull()
        ->and($rechecked->pacingPolicy()['probation_active'])->toBeFalse();
});
