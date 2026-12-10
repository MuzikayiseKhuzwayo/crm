<?php

use Carbon\Carbon;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;

afterEach(function () {
    Carbon::setTestNow();
});

test('safety governor blocks non-active campaigns', function (string $status) {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-11-25 10:00:00', 'Africa/Johannesburg'); // Wednesday 10:00

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Status Check Campaign',
        'status' => $status,
        'timezone' => 'Africa/Johannesburg',
    ]);

    $result = $governor->evaluate($campaign, 'connect', $now);

    expect($result['allowed'])->toBeFalse()
        ->and($result['reason'])->toBe('campaign_'.$status)
        ->and($result['next_eligible_at'])->toBeNull();
})->with([
    LinkedinCampaign::STATUS_DRAFT,
    LinkedinCampaign::STATUS_PAUSED,
    LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
    LinkedinCampaign::STATUS_COMPLETED,
]);

test('safety governor allows active campaign within working hours and reports remaining quota', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-11-25 10:00:00', 'Africa/Johannesburg'); // Wednesday 10:00

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Active Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 10,
        'weekly_connect_limit' => 50,
        'daily_dm_limit' => 20,
        'active_days' => [1, 2, 3, 4, 5],
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
    ]);

    $result = $governor->evaluate($campaign, 'connect', $now);

    expect($result['allowed'])->toBeTrue()
        ->and($result['reason'])->toBeNull()
        ->and($result['remaining_today'])->toBe([
            'connect' => 10,
            'dm' => 20,
            'follow' => 30,
            'like_posts' => 60,
            'comment' => 15,
        ])
        ->and($result['next_eligible_at'])->toBeNull();
});

test('safety governor blocks outside working hours and on inactive days with next_eligible_at', function () {
    $governor = new LinkedinSafetyGovernor;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Business Hours Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'active_days' => [1, 2, 3, 4, 5],
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
    ]);

    // Wednesday 07:30 local -> next eligible is Wednesday 08:00 local
    $earlyMorning = Carbon::parse('2026-11-25 07:30:00', 'Africa/Johannesburg');
    $earlyResult = $governor->evaluate($campaign, 'connect', $earlyMorning);

    expect($earlyResult['allowed'])->toBeFalse()
        ->and($earlyResult['reason'])->toBe('outside_working_hours')
        ->and($earlyResult['next_eligible_at'])->toBeInstanceOf(Carbon::class)
        ->and($earlyResult['next_eligible_at']->copy()->setTimezone('Africa/Johannesburg')->format('Y-m-d H:i:s'))
        ->toBe('2026-11-25 08:00:00');

    // Friday 18:00 local (end hour is exclusive) -> next eligible is Monday 08:00 local
    $fridayEvening = Carbon::parse('2026-11-27 18:00:00', 'Africa/Johannesburg');
    $weekendResult = $governor->evaluate($campaign, 'dm', $fridayEvening);

    expect($weekendResult['allowed'])->toBeFalse()
        ->and($weekendResult['reason'])->toBe('outside_working_hours')
        ->and($weekendResult['next_eligible_at']->copy()->setTimezone('Africa/Johannesburg')->format('Y-m-d H:i:s'))
        ->toBe('2026-11-30 08:00:00');
});

test('safety governor enforces campaign-dependent daily connect caps so switching campaigns or platforms is never barred out', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-11-25 11:00:00', 'Africa/Johannesburg');

    $campaignA = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Campaign A',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 2,
        'weekly_connect_limit' => 50,
        'min_delay_seconds' => 0,
        'timezone' => 'Africa/Johannesburg',
    ]);

    $campaignB = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Campaign B',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 2,
        'weekly_connect_limit' => 50,
        'min_delay_seconds' => 0,
        'timezone' => 'Africa/Johannesburg',
    ]);

    $facebookCampaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Facebook Campaign',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 5,
        'weekly_connect_limit' => 50,
        'min_delay_seconds' => 0,
        'timezone' => 'Africa/Johannesburg',
    ]);

    // 2 connects on Campaign A => Campaign A hits its cap of 2, while Campaign B and Facebook remain completely open
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaignA->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'occurred_at' => $now->copy()->subHours(2)->utc(),
    ]);

    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaignA->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'occurred_at' => $now->copy()->subHour()->utc(),
    ]);

    $campaignAResult = $governor->evaluate($campaignA, 'connect', $now);
    $campaignBResult = $governor->evaluate($campaignB, 'connect', $now);
    $facebookResult = $governor->evaluate($facebookCampaign, 'connect', $now);

    expect($campaignAResult['allowed'])->toBeFalse()
        ->and($campaignAResult['reason'])->toBe('daily_connect_limit_reached')
        ->and($campaignAResult['sent_today']['connect'])->toBe(2)
        ->and($campaignAResult['remaining_today']['connect'])->toBe(0)
        ->and($campaignAResult['next_eligible_at']->copy()->setTimezone('Africa/Johannesburg')->format('Y-m-d H:i:s'))
        ->toBe('2026-11-26 08:00:00')
        ->and($campaignBResult['allowed'])->toBeTrue()
        ->and($campaignBResult['sent_today']['connect'])->toBe(0)
        ->and($campaignBResult['remaining_today']['connect'])->toBe(2)
        ->and($facebookResult['allowed'])->toBeTrue()
        ->and($facebookResult['sent_today']['connect'])->toBe(0)
        ->and($facebookResult['remaining_today']['connect'])->toBe(5);
});

test('safety governor enforces team-wide weekly connect cap and daily dm cap', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-11-25 11:00:00', 'Africa/Johannesburg');

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Weekly Cap Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 10,
        'weekly_connect_limit' => 3,
        'daily_dm_limit' => 1,
        'min_delay_seconds' => 0,
        'timezone' => 'Africa/Johannesburg',
    ]);

    // 3 connects over the past 5 days (none today) -> weekly cap reached
    foreach ([5, 3, 1] as $daysAgo) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
            'occurred_at' => $now->copy()->subDays($daysAgo)->utc(),
        ]);
    }

    $weeklyResult = $governor->evaluate($campaign, 'connect', $now);

    expect($weeklyResult['allowed'])->toBeFalse()
        ->and($weeklyResult['reason'])->toBe('weekly_connect_limit_reached')
        ->and($weeklyResult['remaining_today']['connect'])->toBe(0)
        ->and($weeklyResult['next_eligible_at'])->toBeInstanceOf(Carbon::class);

    // DM is still allowed until daily DM cap is hit
    expect($governor->evaluate($campaign, 'dm', $now)['allowed'])->toBeTrue();

    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'occurred_at' => $now->copy()->subMinutes(30)->utc(),
    ]);

    $dmResult = $governor->evaluate($campaign, 'dm', $now);

    expect($dmResult['allowed'])->toBeFalse()
        ->and($dmResult['reason'])->toBe('daily_dm_limit_reached')
        ->and($dmResult['remaining_today']['dm'])->toBe(0);
});

test('safety governor enforces min_delay_seconds cooldown since last outbound event', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-11-25 11:00:00', 'Africa/Johannesburg');

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Cooldown Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 180,
        'timezone' => 'Africa/Johannesburg',
    ]);

    // Inbound reply 10 seconds ago does NOT trigger send cooldown
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'action' => LinkedinOutreachEvent::ACTION_REPLY_RECEIVED,
        'occurred_at' => $now->copy()->subSeconds(10)->utc(),
    ]);

    expect($governor->evaluate($campaign, 'dm', $now)['allowed'])->toBeTrue();

    // Outbound DM 60 seconds ago triggers 180s cooldown -> 120s remaining
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'occurred_at' => $now->copy()->subSeconds(60)->utc(),
    ]);

    $cooldownResult = $governor->evaluate($campaign, 'connect', $now);

    expect($cooldownResult['allowed'])->toBeFalse()
        ->and($cooldownResult['reason'])->toBe('cooldown_active')
        ->and($cooldownResult['next_eligible_at']->equalTo($now->copy()->addSeconds(120)->utc()))->toBeTrue();

    // After 181 seconds, cooldown has elapsed
    $afterCooldown = $governor->evaluate($campaign, 'connect', $now->copy()->addSeconds(121));
    expect($afterCooldown['allowed'])->toBeTrue();
});

test('safety governor weekly cap next_eligible_at skips excess connects so evaluated time is actually eligible', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-12-03 12:00:00', 'Africa/Johannesburg');

    // Campaign has weekly limit 2, while another campaign already sent 5 connects in the past 7 days
    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Lower Weekly Cap Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 15,
        'weekly_connect_limit' => 2,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
    ]);

    foreach ([6, 5, 4, 2, 1] as $daysAgo) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
            'occurred_at' => $now->copy()->subDays($daysAgo)->utc(),
        ]);
    }

    $blocked = $governor->evaluate($campaign, 'connect', $now);

    expect($blocked['allowed'])->toBeFalse()
        ->and($blocked['reason'])->toBe('weekly_connect_limit_reached')
        ->and($blocked['next_eligible_at'])->not->toBeNull();

    // At the returned next_eligible_at, enough connects (4 of 5) have expired to leave 1 < 2 remaining
    $atNextEligible = $governor->evaluate($campaign, 'connect', $blocked['next_eligible_at']);
    expect($atNextEligible['allowed'])->toBeTrue()
        ->and($atNextEligible['remaining_today']['connect'])->toBe(1);
});

test('safety governor enforces default rolling-7-day weekly DM cap of 8 for skool and computes eligible expiry time', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-12-05 12:00:00', 'Africa/Johannesburg');

    $skoolCampaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Skool Warm DM Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'skool-main',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_dm_limit' => 20,
        'weekly_dm_limit' => null, // Should fall back to DEFAULT_SKOOL_WEEKLY_DM_LIMIT (8)
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
    ]);

    expect($skoolCampaign->effectiveWeeklyDmLimit())->toBe(8);

    // 7 DMs sent in the past 6 days -> 1 remaining
    foreach ([6, 5, 4, 3, 2, 1, 1] as $idx => $daysAgo) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $skoolCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_SKOOL,
            'account_key' => 'skool-main',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'occurred_at' => $now->copy()->subDays($daysAgo)->subMinutes($idx + 10)->utc(),
        ]);
    }

    $beforeCap = $governor->evaluate($skoolCampaign, 'dm', $now);
    expect($beforeCap['allowed'])->toBeTrue()
        ->and($beforeCap['remaining_today']['dm'])->toBe(1);

    // 8th DM hits Skool rolling weekly cap
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $skoolCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'skool-main',
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'occurred_at' => $now->copy()->subMinutes(5)->utc(),
    ]);

    $blocked = $governor->evaluate($skoolCampaign, 'dm', $now);
    expect($blocked['allowed'])->toBeFalse()
        ->and($blocked['reason'])->toBe('weekly_dm_limit_reached')
        ->and($blocked['remaining_today']['dm'])->toBe(0)
        ->and($blocked['next_eligible_at'])->not->toBeNull();

    // Comments on the same Skool campaign remain allowed even when DM cap is reached
    $commentAllowed = $governor->evaluate($skoolCampaign, 'comment', $now);
    expect($commentAllowed['allowed'])->toBeTrue();

    // At next_eligible_at, the oldest DM has rolled off the 7-day window
    $atNextEligible = $governor->evaluate($skoolCampaign, 'dm', $blocked['next_eligible_at']);
    expect($atNextEligible['allowed'])->toBeTrue()
        ->and($atNextEligible['remaining_today']['dm'])->toBe(1);
});

test('safety governor leaves non-skool platforms uncapped weekly when weekly_dm_limit is null', function (string $platform) {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-12-05 12:00:00', 'Africa/Johannesburg');

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => ucfirst($platform).' Outreach',
        'platform' => $platform,
        'account_key' => 'acct-1',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_dm_limit' => 25,
        'weekly_dm_limit' => null,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
    ]);

    expect($campaign->effectiveWeeklyDmLimit())->toBeNull();

    // 12 DMs sent over the past 3 days (above Skool's cap of 8)
    for ($i = 0; $i < 12; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => $platform,
            'account_key' => 'acct-1',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'occurred_at' => $now->copy()->subDays(1)->subMinutes($i * 5)->utc(),
        ]);
    }

    $result = $governor->evaluate($campaign, 'dm', $now);
    expect($result['allowed'])->toBeTrue()
        ->and($result['remaining_today']['dm'])->toBe(25);
})->with([
    LinkedinCampaign::PLATFORM_LINKEDIN,
    LinkedinCampaign::PLATFORM_X,
    LinkedinCampaign::PLATFORM_INSTAGRAM,
    LinkedinCampaign::PLATFORM_FACEBOOK,
]);

test('safety governor honors explicit custom weekly_dm_limit override on skool', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-12-05 12:00:00', 'Africa/Johannesburg');

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Skool Custom 10 Cap',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'skool-custom',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_dm_limit' => 20,
        'weekly_dm_limit' => 10,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
    ]);

    for ($i = 0; $i < 9; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_SKOOL,
            'account_key' => 'skool-custom',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'occurred_at' => $now->copy()->subDays(1)->subMinutes($i * 5)->utc(),
        ]);
    }

    $result = $governor->evaluate($campaign, 'dm', $now);
    expect($result['allowed'])->toBeTrue()
        ->and($result['remaining_today']['dm'])->toBe(1);
});

test('safety governor ignores future-dated events so stale inbox sync timestamps cannot wedge cooldown', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-12-08 05:30:00', 'UTC');

    $pausedCampaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Paused Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_PAUSED,
        'min_delay_seconds' => 30,
        'timezone' => 'Africa/Johannesburg',
    ]);

    $activeCampaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Active Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 50,
        'daily_dm_limit' => 30,
        'min_delay_seconds' => 30,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 6,
        'active_end_hour' => 20,
        'timezone' => 'Africa/Johannesburg',
    ]);

    // Future-dated event on a paused campaign sharing (platform, account_key) must not lock cooldown
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $pausedCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'occurred_at' => $now->copy()->addHours(11),
    ]);

    $connectEval = $governor->evaluate($activeCampaign, 'connect', $now);
    $dmEval = $governor->evaluate($activeCampaign, 'dm', $now);

    expect($connectEval['allowed'])->toBeTrue()
        ->and($connectEval['reason'])->toBeNull()
        ->and($dmEval['allowed'])->toBeTrue()
        ->and($dmEval['reason'])->toBeNull()
        ->and($dmEval['remaining_today']['dm'])->toBe(30);
});

test('evaluateAllActions matches single-action evaluate results across all actions in one batched pass', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-11-25 11:00:00', 'Africa/Johannesburg');

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Batched Eval Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 2,
        'weekly_connect_limit' => 50,
        'daily_dm_limit' => 5,
        'daily_follow_limit' => 10,
        'daily_like_limit' => 20,
        'daily_comment_limit' => 4,
        'min_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5],
        'active_start_hour' => 8,
        'active_end_hour' => 18,
        'timezone' => 'Africa/Johannesburg',
    ]);

    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'occurred_at' => $now->copy()->subMinutes(10)->utc(),
    ]);
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'occurred_at' => $now->copy()->subMinutes(5)->utc(),
    ]);
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'occurred_at' => $now->copy()->subMinutes(3)->utc(),
    ]);

    $actions = ['connect', 'dm', 'follow', 'like_posts', 'comment'];
    $batched = $governor->evaluateAllActions($campaign, $actions, $now);

    foreach ($actions as $action) {
        $single = $governor->evaluate($campaign, $action, $now);
        expect($batched[$action]['allowed'])->toBe($single['allowed'])
            ->and($batched[$action]['reason'])->toBe($single['reason'])
            ->and($batched[$action]['remaining_today'])->toBe($single['remaining_today'])
            ->and($batched[$action]['next_eligible_at']?->toIso8601String())
            ->toBe($single['next_eligible_at']?->toIso8601String());
    }

    expect($batched['connect']['allowed'])->toBeFalse()
        ->and($batched['connect']['reason'])->toBe('daily_connect_limit_reached')
        ->and($batched['dm']['allowed'])->toBeTrue()
        ->and($batched['dm']['remaining_today']['dm'])->toBe(4);
});

test('safety governor enforces social account health probation daily cap percent and min delay floor', function () {
    $governor = new LinkedinSafetyGovernor;
    $now = Carbon::parse('2026-12-10 10:00:00', 'Africa/Johannesburg'); // Thursday 10:00

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'IG Probation Enforcement',
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'warmup_enabled' => true,
        'warmup_cap_percent' => 40,
        'daily_dm_limit' => 56, // effective warmup = 22; probation 40% => floor(22 * 0.4) = 8
        'min_delay_seconds' => 30, // IG probation floor = 90s
        'active_days' => [1, 2, 3, 4, 5],
        'active_start_hour' => 6,
        'active_end_hour' => 20,
        'timezone' => 'Africa/Johannesburg',
    ]);

    SocialAccountHealth::create([
        'team_id' => 1,
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'account_key' => 'techfusion_automata',
        'score' => 63,
        'status' => SocialAccountHealth::STATUS_WARNING,
        'mode' => SocialAccountHealth::MODE_ADVISORY,
        'probation_until' => $now->copy()->addDays(10)->utc(),
        'checked_at' => $now->copy()->utc(),
    ]);

    // Recent DM 45s ago: exceeds campaign's 30s delay, but blocked by IG probation's 90s min_delay floor
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'account_key' => 'techfusion_automata',
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'occurred_at' => $now->copy()->subSeconds(45)->utc(),
    ]);

    $cooldownEval = $governor->evaluate($campaign, 'dm', $now);

    expect($cooldownEval['allowed'])->toBeFalse()
        ->and($cooldownEval['reason'])->toBe('cooldown_active')
        ->and($cooldownEval['remaining_today']['dm'])->toBe(7); // 8 daily probation cap - 1 sent = 7

    // Once 7 more DMs are sent (8 total), probation daily cap blocks further sends
    for ($i = 0; $i < 7; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'occurred_at' => $now->copy()->subMinutes(10 + $i)->utc(),
        ]);
    }

    $cappedEval = $governor->evaluate($campaign, 'dm', $now);

    expect($cappedEval['allowed'])->toBeFalse()
        ->and($cappedEval['reason'])->toBe('daily_dm_limit_reached')
        ->and($cappedEval['remaining_today']['dm'])->toBe(0);
});
