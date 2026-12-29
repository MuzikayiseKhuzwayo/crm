<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

afterEach(function () {
    Carbon::setTestNow();
});

test('completeTask persists LinkedIn ACoAA member URN and syncThreadTranscript matches by opaque member ID', function () {
    $now = Carbon::parse('2026-12-28 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $lead = Lead::create([
        'team_id' => 1,
        'title' => 'SAFRIPOL - Procurement Lead',
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Procurement LinkedIn',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 20,
        'daily_dm_limit' => 20,
        'weekly_connect_limit' => 80,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'Following up'],
            ['step' => 3, 'action' => 'follow_up', 'delay_hours' => 72, 'body' => 'Checking in'],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/shoma-jugernath-26a069114/',
        'normalized_linkedin_slug' => 'shoma-jugernath-26a069114',
        'profile_url' => 'https://www.linkedin.com/in/shoma-jugernath-26a069114/',
        'normalized_handle' => 'shoma-jugernath-26a069114',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connected_at' => $now->copy()->subDays(2),
        'lease_token' => 'lease-urn-1',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service = new LinkedinOutreachService;
    $service->completeTask($recipient, 'lease-urn-1', [
        'sent_text' => 'Following up on procurement automation.',
        'page_url' => 'https://www.linkedin.com/messaging/compose/?profileUrn=urn%3Ali%3Afsd_profile%3AACoAABx8JDIBW2KtlD5zoW2nYMWglFfxcHmtRYg&recipient=ACoAABx8JDIBW2KtlD5zoW2nYMWglFfxcHmtRYg',
    ]);

    $recipient->refresh();
    expect($recipient->platform_member_id)->toBe('acoaabx8jdibw2ktld5zow2nymwglffxchmtryg');

    $activityService = new OutreachActivityService;
    $syncResult = $activityService->syncThreadTranscript(
        1,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'techfusion_automata',
        [
            [
                'direction' => 'inbound',
                'body' => 'Sounds interesting, let us chat next week.',
                'occurred_at' => $now->copy()->addMinutes(5)->toIso8601String(),
            ],
        ],
        [
            'handle' => 'acoaabx8jdibw2ktld5zow2nymwglffxchmtryg',
            'thread_url' => 'https://www.linkedin.com/messaging/thread/2-ODI3ODM2N2ItYzhkMS00ZjBlLWEwMjctODkwODZjMDE2MTYxXzIwMA==/',
            'mode' => 'backfill',
        ]
    );

    expect($syncResult['unmatched'])->toBe(0)
        ->and($syncResult['created'])->toBe(1)
        ->and($syncResult['matched_lead_id'])->toBe($lead->id);
});

test('safety governor enforces hard per-account daily and weekly LinkedIn ceilings across campaigns', function () {
    $now = Carbon::parse('2026-12-28 10:00:00', 'Africa/Johannesburg');
    $governor = new LinkedinSafetyGovernor;

    $campA = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Campaign A',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 25,
        'weekly_connect_limit' => 80,
        'daily_dm_limit' => 30,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 6,
        'active_end_hour' => 21,
        'timezone' => 'Africa/Johannesburg',
    ]);

    $campB = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Campaign B',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 25,
        'weekly_connect_limit' => 80,
        'daily_dm_limit' => 30,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 6,
        'active_end_hour' => 21,
        'timezone' => 'Africa/Johannesburg',
    ]);

    // 15 connects on campA + 15 on campB = 30 account-wide connects today (each campaign is below its own 25 cap)
    for ($i = 0; $i < 15; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campA->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
            'occurred_at' => $now->copy()->subMinutes(10 + $i)->utc(),
        ]);
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campB->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
            'occurred_at' => $now->copy()->subMinutes(30 + $i)->utc(),
        ]);
    }

    $evalB = $governor->evaluate($campB, 'connect', $now);
    expect($evalB['allowed'])->toBeFalse()
        ->and($evalB['reason'])->toBe('account_daily_connect_limit_reached')
        ->and($evalB['remaining_today']['connect'])->toBe(0);
});

test('claimNextTask prioritizes warm connected leads at attempt_count=1 ahead of cold queued leads', function () {
    $now = Carbon::parse('2026-12-28 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Warm Priority Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 20,
        'daily_dm_limit' => 20,
        'weekly_connect_limit' => 80,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'DM 1'],
        ],
    ]);

    $coldQueued = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/cold-fresh/',
        'normalized_linkedin_slug' => 'cold-fresh',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'attempt_count' => 0,
        'next_action_at' => $now->copy()->subDays(5),
    ]);

    $warmRetry = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/warm-retry/',
        'normalized_linkedin_slug' => 'warm-retry',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'attempt_count' => 1,
        'connected_at' => $now->copy()->subDays(3),
        'next_action_at' => $now->copy()->subHours(25),
    ]);

    $service = new LinkedinOutreachService;
    $claimed = $service->claimNextTask(1, 'worker-warm-retry');

    expect($claimed)->not->toBeNull()
        ->and($claimed['recipient_external_id'])->toBe($warmRetry->external_id)
        ->and($claimed['action'])->toBe('dm');
});

test('syncInboxEvents attributes connect note snippets to step 1 instead of advancing to DM step 2', function () {
    $now = Carbon::parse('2026-12-28 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $lead = Lead::create(['team_id' => 1, 'title' => 'Connect Note Attribution Lead']);
    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Attribution Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'Intro DM'],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/shoma-note-test/',
        'normalized_linkedin_slug' => 'shoma-note-test',
        'normalized_handle' => 'shoma-note-test',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connected_at' => $now->copy()->subHours(6),
    ]);

    $service = new LinkedinOutreachService;
    $service->syncInboxEvents(
        1,
        [],
        [],
        [
            [
                'slug' => 'shoma-note-test',
                'snippet' => 'Hi Shoma — saw your procurement leadership at SAFRIPOL. Glad to connect.',
                'sent_at' => $now->copy()->subHours(8)->toIso8601String(),
            ],
        ],
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'techfusion_automata'
    );

    $recipient->refresh();
    expect($recipient->current_step)->toBe(1)
        ->and($recipient->last_dm_sent_at)->toBeNull()
        ->and(
            OutreachActivity::where('linkedin_campaign_recipient_id', $recipient->id)
                ->where('activity_type', OutreachActivity::TYPE_CONNECTION_SENT)
                ->exists()
        )->toBeTrue();
});

test('Reddit JSON polling honors cached exponential backoff_until without hammering Reddit on 403', function () {
    $now = Carbon::parse('2026-12-28 08:00:00', 'UTC');
    Carbon::setTestNow($now);
    Cache::flush();

    Http::fake([
        'https://www.reddit.com/*' => Http::response('Blocked', 403),
    ]);

    $opp = Opportunity::create([
        'external_id' => 'opp-reddit-backoff-1',
        'team_id' => 1,
        'platform' => 'reddit',
        'source_url' => 'https://www.reddit.com/r/automation/comments/abc123/test_post/',
        'source_hash' => hash('sha256', 'https://www.reddit.com/r/automation/comments/abc123/test_post/'),
        'snippet' => 'Looking for automation help.',
        'status' => 'commented',
    ]);

    $tracker = new OpportunityReplyTrackerService;
    $tracker->checkOpportunityReplies($opp);
    $tracker->checkOpportunityReplies($opp);

    // Second call must short-circuit via cached backoff_until instead of issuing a second HTTP request
    Http::assertSentCount(1);

    $telemetry = OpportunityReplyTrackerService::redditPollTelemetry(1);
    expect($telemetry)->not->toBeNull()
        ->and($telemetry['status'])->toBe(403)
        ->and($telemetry['retry_after_seconds'])->toBeGreaterThanOrEqual(120);
});

test('claimNextTask keeps recent queued retries (<72h) behind fresh leads but ages overdue queued retries (>72h) back into priority 0', function () {
    $now = Carbon::parse('2026-12-29 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Cold Retry Aging Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 20,
        'daily_dm_limit' => 20,
        'weekly_connect_limit' => 80,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Connect'],
        ],
    ]);

    $recentRetry = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/recent-cold-retry/',
        'normalized_linkedin_slug' => 'recent-cold-retry',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'attempt_count' => 1,
        'last_error_code' => 'transient_dom_error',
        'next_action_at' => $now->copy()->subHours(12),
    ]);

    $freshLead = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/fresh-cold-lead/',
        'normalized_linkedin_slug' => 'fresh-cold-lead',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'attempt_count' => 0,
        'next_action_at' => $now->copy()->subHours(2),
    ]);

    $agedRetry = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/aged-cold-retry/',
        'normalized_linkedin_slug' => 'aged-cold-retry',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'attempt_count' => 1,
        'last_error_code' => 'lease_expired',
        'next_action_at' => $now->copy()->subHours(73),
    ]);

    $service = new LinkedinOutreachService;

    // 1st claim: aged >72h retry has priority 0 and earliest next_action_at (-73h), so it is no longer starved.
    $first = $service->claimNextTask(1, 'worker-aging-1');
    expect($first)->not->toBeNull()
        ->and($first['recipient_external_id'])->toBe($agedRetry->external_id);

    // 2nd claim: fresh lead (attempt_count=0) still beats recent (<72h) retry even though recent retry has earlier next_action_at (-12h vs -2h).
    $second = $service->claimNextTask(1, 'worker-aging-2');
    expect($second)->not->toBeNull()
        ->and($second['recipient_external_id'])->toBe($freshLead->external_id);

    // 3rd claim: recent retry is claimed once fresh queue is drained.
    $third = $service->claimNextTask(1, 'worker-aging-3');
    expect($third)->not->toBeNull()
        ->and($third['recipient_external_id'])->toBe($recentRetry->external_id);
});

test('claimNextTask rotates from high-priority campaign after 10 daily worker sends so peer campaign warm retries drain', function () {
    $now = Carbon::parse('2026-12-29 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $highPriority = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'High Priority Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 405,
        'daily_connect_limit' => 30,
        'daily_dm_limit' => 30,
        'weekly_connect_limit' => 80,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'DM 1'],
        ],
    ]);

    $peerCampaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Peer Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 106,
        'daily_connect_limit' => 30,
        'daily_dm_limit' => 30,
        'weekly_connect_limit' => 80,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'DM 1'],
        ],
    ]);

    for ($i = 0; $i < 10; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $highPriority->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
            'payload' => ['mode' => 'copilot'],
            'occurred_at' => $now->copy()->subMinutes(5 + $i),
        ]);
    }

    LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $highPriority->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/high-prio-fresh/',
        'normalized_linkedin_slug' => 'high-prio-fresh',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'attempt_count' => 0,
        'next_action_at' => $now->copy()->subDays(5),
    ]);

    $peerWarmRetry = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $peerCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/peer-warm-retry/',
        'normalized_linkedin_slug' => 'peer-warm-retry',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'attempt_count' => 1,
        'connected_at' => $now->copy()->subDays(4),
        'next_action_at' => $now->copy()->subDays(2),
    ]);

    $service = new LinkedinOutreachService;
    $claimed = $service->claimNextTask(1, 'worker-burst-rotation');

    expect($claimed)->not->toBeNull()
        ->and($claimed['recipient_external_id'])->toBe($peerWarmRetry->external_id)
        ->and($claimed['campaign_id'])->toBe($peerCampaign->external_id);
});
