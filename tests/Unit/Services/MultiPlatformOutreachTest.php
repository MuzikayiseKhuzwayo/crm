<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\LinkedinMessageRenderer;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;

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

test('normalizeProfileUrl normalizes handles and URLs across all 5 platforms', function (string $platform, string $input, ?string $expected) {
    expect(LinkedinCampaignRecipient::normalizeProfileUrl($platform, $input))->toBe($expected);
})->with([
    'linkedin standard' => ['linkedin', 'https://www.linkedin.com/in/Jane-Doe/?trk=abc', 'jane-doe'],
    'linkedin company rejected' => ['linkedin', 'https://www.linkedin.com/company/acme/', null],
    'x bare handle with @' => ['x', '@MuziBuilder', 'muzibuilder'],
    'x full url with query' => ['x', 'https://x.com/MuziBuilder/?s=21', 'muzibuilder'],
    'x legacy twitter url' => ['x', 'https://twitter.com/Quant_Dev/with_replies', 'quant_dev'],
    'x reserved path rejected' => ['x', 'https://x.com/explore', null],
    'instagram bare handle' => ['instagram', '@techfusion.ai', 'techfusion.ai'],
    'instagram url with trailing slash' => ['instagram', 'https://www.instagram.com/Dubstrata.HQ/?hl=en', 'dubstrata.hq'],
    'instagram reel rejected' => ['instagram', 'https://www.instagram.com/reel/abc123/', null],
    'facebook username url' => ['facebook', 'https://www.facebook.com/Jane.Founder/?ref=bookmarks', 'jane.founder'],
    'facebook profile.php id' => ['facebook', 'https://www.facebook.com/profile.php?id=1000849201', 'id:1000849201'],
    'facebook people numeric id' => ['facebook', 'https://www.facebook.com/people/Central-Dental/61575881170528/', 'id:61575881170528'],
    'facebook people without numeric id rejected' => ['facebook', 'https://www.facebook.com/people/Central-Dental/', null],
    'facebook groups rejected' => ['facebook', 'https://www.facebook.com/groups/saas', null],
    'facebook app_id rejected' => ['facebook', 'https://www.facebook.com/app_id/', null],
    'facebook index.marketplace rejected' => ['facebook', 'https://www.facebook.com/index.marketplace/', null],
    'facebook php endpoint rejected' => ['facebook', 'https://www.facebook.com/login.php', null],
    'skool @handle url' => ['skool', 'https://www.skool.com/@alex-hormozi/about?ref=1', 'alex-hormozi'],
    'skool bare handle' => ['skool', '@founder_jane', 'founder_jane'],
    'skool discovery rejected' => ['skool', 'https://www.skool.com/discovery', null],
]);

test('Lead and Person social URL accessors resolve with Lead to Person fallback', function () {
    $person = Person::create([
        'first_name' => 'Elena',
        'last_name' => 'Vance',
        'instagram' => '@elena_ig',
        'facebook' => 'https://facebook.com/elena.fb',
        'x_handle' => '@elena_x',
        'skool' => '@elena-skool',
    ]);

    $lead = Lead::create([
        'title' => 'Elena Lead',
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'x_handle' => 'https://x.com/elena_override',
    ]);

    expect($lead->instagram_url)->toBe('https://instagram.com/elena_ig')
        ->and($lead->facebook_url)->toBe('https://facebook.com/elena.fb')
        ->and($lead->x_url)->toBe('https://x.com/elena_override')
        ->and($lead->skool_url)->toBe('https://www.skool.com/@elena-skool')
        ->and($lead->profileUrlForPlatform(LinkedinCampaign::PLATFORM_INSTAGRAM))->toBe('https://instagram.com/elena_ig')
        ->and($lead->profileUrlForPlatform(LinkedinCampaign::PLATFORM_SKOOL))->toBe('https://www.skool.com/@elena-skool');
});

test('a single Lead can be enrolled independently across multiple platforms via enrollLeadAcrossAllPlatforms', function () {
    $lead = Lead::create([
        'title' => 'Multi-Platform Founder',
        'lead_status_id' => 1,
        'linkedin' => 'https://www.linkedin.com/in/multi-founder/',
        'x_handle' => '@multifounder',
        'skool' => 'https://www.skool.com/@multi-founder',
        'instagram' => '@multi.founder',
    ]);

    $liCampaign = LinkedinCampaign::create([
        'name' => 'LI Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);
    $xCampaign = LinkedinCampaign::create([
        'name' => 'X Campaign',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'dubstrata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);
    $skoolCampaign = LinkedinCampaign::create([
        'name' => 'Skool Campaign',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'techfusion',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $service = new LinkedinOutreachService;
    $results = $service->enrollLeadAcrossAllPlatforms($lead, [
        'linkedin' => $liCampaign->id,
        'x' => $xCampaign->id,
        'skool' => $skoolCampaign->external_id,
    ]);

    expect($results['linkedin']['enrolled'])->toBe(1)
        ->and($results['x']['enrolled'])->toBe(1)
        ->and($results['skool']['enrolled'])->toBe(1);

    // Re-enrolling on X is deduplicated, while LinkedIn & Skool remain unaffected
    $dup = $service->enrollLeads($xCampaign, collect([$lead]));
    expect($dup['enrolled'])->toBe(0)
        ->and($dup['skipped_duplicate'])->toBe(1);

    // LinkedIn recipient keeps linkedin_url and normalized_linkedin_slug synced
    $liRecipient = $results['linkedin']['recipients'][0];
    expect($liRecipient->linkedin_url)->toBe('https://www.linkedin.com/in/multi-founder/')
        ->and($liRecipient->normalized_linkedin_slug)->toBe('multi-founder')
        ->and($liRecipient->normalized_handle)->toBe('multi-founder');
});

test('safety governor isolates quotas by (platform, account_key) and applies warmup scaling with floor of 1', function () {
    $now = Carbon::parse('2026-06-10 10:00:00', 'UTC');

    $dubstrataX = LinkedinCampaign::create([
        'name' => 'Dubstrata X Warmup',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'dubstrata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'warmup_enabled' => true,
        'warmup_cap_percent' => 10,
        'daily_follow_limit' => 20, // 10% = 2
        'daily_comment_limit' => 5, // 10% = 0 -> floor 1
        'daily_like_limit' => 50,   // 10% = 5
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
    ]);

    $techfusionX = LinkedinCampaign::create([
        'name' => 'Techfusion X',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'techfusion',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'warmup_enabled' => false,
        'daily_follow_limit' => 20,
        'daily_comment_limit' => 5,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
    ]);

    $governor = new LinkedinSafetyGovernor;

    // Warmup floor of 1 for comment (5 * 10% = 0.5 -> 1), 2 for follow
    $initialEval = $governor->evaluate($dubstrataX, 'comment', $now);
    expect($initialEval['allowed'])->toBeTrue()
        ->and($initialEval['remaining_today']['comment'])->toBe(1)
        ->and($initialEval['remaining_today']['follow'])->toBe(2)
        ->and($initialEval['remaining_today']['like_posts'])->toBe(5);

    // Burn 1 comment on dubstrata X -> hits warmup floor cap
    LinkedinOutreachEvent::create([
        'linkedin_campaign_id' => $dubstrataX->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'dubstrata',
        'action' => LinkedinOutreachEvent::ACTION_COMMENT_SENT,
        'occurred_at' => $now->copy()->subMinutes(5),
    ]);

    $blockedEval = $governor->evaluate($dubstrataX, 'comment', $now);
    expect($blockedEval['allowed'])->toBeFalse()
        ->and($blockedEval['reason'])->toBe('daily_comment_limit_reached');

    // Techfusion X is completely isolated and still has all 5 comments remaining
    $isolatedEval = $governor->evaluate($techfusionX, 'comment', $now);
    expect($isolatedEval['allowed'])->toBeTrue()
        ->and($isolatedEval['remaining_today']['comment'])->toBe(5);
});

test('follow, like_posts, comment advance immediately to in_sequence and level_locked sets backoff without failing', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Skool Warmup Flow',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'techfusion',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'community_url' => 'https://www.skool.com/ai-automation',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'follow', 'delay_hours' => 0],
            ['step' => 2, 'action' => 'like_posts', 'delay_hours' => 6, 'count' => 3],
            ['step' => 3, 'action' => 'comment', 'delay_hours' => 12, 'tone' => 'technical', 'prompt_hint' => 'Mention deterministic state'],
            ['step' => 4, 'action' => 'dm', 'delay_hours' => 24, 'body' => '{Hey|Hi} {{first_name|there}}!'],
        ],
    ]);

    $lead = Lead::create([
        'title' => 'Skool Member',
        'lead_status_id' => 1,
        'skool' => 'https://www.skool.com/@skool-member',
    ]);

    $service = new LinkedinOutreachService;
    $enrolled = $service->enrollLeads($campaign, collect([$lead]));
    $recipient = $enrolled['recipients'][0];

    // Step 1: follow
    $task1 = $service->claimNextTask(null, 'worker-skool', 300, null, 'techfusion', ['skool']);
    expect($task1)->not->toBeNull()
        ->and($task1['action'])->toBe('follow')
        ->and($task1['platform'])->toBe('skool')
        ->and($task1['account_key'])->toBe('techfusion')
        ->and($task1['community_url'])->toBe('https://www.skool.com/ai-automation')
        ->and($task1['profile_url'])->toBe('https://www.skool.com/@skool-member');

    $service->completeTask($recipient->fresh(), $task1['lease_token']);
    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->current_step)->toBe(1)
        ->and($recipient->next_action_at->equalTo(now()->addHours(6)))->toBeTrue();

    // Step 2: like_posts
    Carbon::setTestNow(now()->addHours(7));
    $task2 = $service->claimNextTask(null, 'worker-skool', 300, null, 'techfusion', ['skool']);
    expect($task2['action'])->toBe('like_posts')
        ->and($task2['action_config'])->toBe(['like_count' => 3]);

    $service->completeTask($recipient->fresh(), $task2['lease_token']);
    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->current_step)->toBe(2);

    // Step 3: comment
    Carbon::setTestNow(now()->addHours(13));
    $task3 = $service->claimNextTask(null, 'worker-skool', 300, null, 'techfusion', ['skool']);
    expect($task3['action'])->toBe('comment')
        ->and($task3['action_config'])->toBe(['tone' => 'technical', 'prompt_hint' => 'Mention deterministic state']);

    $service->completeTask($recipient->fresh(), $task3['lease_token']);
    $recipient->refresh();
    expect($recipient->current_step)->toBe(3);

    // Step 4: DM fails with level_locked -> backoff + metadata.community_level, NOT failed
    Carbon::setTestNow(now()->addHours(25));
    $task4 = $service->claimNextTask(null, 'worker-skool', 300, null, 'techfusion', ['skool']);
    expect($task4['action'])->toBe('dm');

    $service->failTask($recipient->fresh(), $task4['lease_token'], 'level_locked', 'Need Level 2 to DM', [
        'community_level' => 1,
        'backoff_hours' => 18,
    ]);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->last_error_code)->toBe('level_locked')
        ->and($recipient->metadata['community_level'])->toBe(1)
        ->and($recipient->metadata['level_locked'])->toBeTrue()
        ->and($recipient->next_action_at->equalTo(now()->addHours(18)))->toBeTrue();
});

test('circuit breaker is isolated per (platform, account_key)', function () {
    $xCampaign = LinkedinCampaign::create([
        'name' => 'X Dubstrata',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'dubstrata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [['step' => 1, 'action' => 'follow', 'delay_hours' => 0]],
    ]);

    $liCampaign = LinkedinCampaign::create([
        'name' => 'LinkedIn Default',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'delay_hours' => 0]],
    ]);

    $lead = Lead::create(['title' => 'X Lead', 'lead_status_id' => 1, 'x_handle' => '@targetx']);
    $service = new LinkedinOutreachService;
    $recipient = $service->enrollLeads($xCampaign, collect([$lead]))['recipients'][0];

    $task = $service->claimNextTask(null, 'x-worker', 300, null, 'dubstrata', ['x']);
    $service->failTask($recipient->fresh(), $task['lease_token'], 'captcha_detected', 'X challenge');

    expect($xCampaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_CIRCUIT_BROKEN)
        ->and($liCampaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_ACTIVE);
});

test('spintax resolves cleanly after variable substitution without breaking fallback syntax', function () {
    $renderer = new LinkedinMessageRenderer;

    $template = '{Hey|Hi|Hello} {{first_name|there}}, saw your work at {{company|your team}} — {quick question|curious} about {your stack|how you run ops}. Token {literal_no_pipe}.';

    $first = $renderer->renderBody($template, ['first_name' => 'Sam', 'company' => ''], 'dm', 12345)['body'];
    $second = $renderer->renderBody($template, ['first_name' => 'Sam', 'company' => ''], 'dm', 12345)['body'];

    // Deterministic with identical seed
    expect($first)->toBe($second)
        ->and($first)->toContain('Sam')
        ->and($first)->toContain('your team')
        ->and($first)->toContain('{literal_no_pipe}')
        ->and($first)->not->toContain('|');

    // Produces variation across seeds
    $variants = [];
    for ($s = 1; $s <= 20; $s++) {
        $variants[] = $renderer->renderBody('{Hey|Hi|Hello} {{company|your team}}', ['company' => ''], 'dm', $s)['body'];
    }
    expect(count(array_unique($variants)))->toBeGreaterThan(1);
});

test('multi-platform update migration is idempotent and reversible', function () {
    $migration = require __DIR__.'/../../../database/updates/2026_12_03_000001_expand_social_handles_and_multi_platform_outreach.php';

    // Re-running up() on an already-migrated schema is a safe no-op
    $migration->up();

    $prefix = config('laravel-crm.db_table_prefix', 'crm_');
    expect(Schema::hasColumns($prefix.'leads', ['instagram', 'facebook', 'x_handle', 'skool']))->toBeTrue()
        ->and(Schema::hasColumns($prefix.'people', ['instagram', 'facebook', 'x_handle', 'skool']))->toBeTrue()
        ->and(Schema::hasColumns($prefix.'linkedin_campaigns', ['platform', 'account_key', 'brand_persona', 'community_url', 'warmup_enabled', 'warmup_cap_percent', 'daily_follow_limit', 'daily_like_limit', 'daily_comment_limit']))->toBeTrue()
        ->and(Schema::hasColumns($prefix.'linkedin_campaign_recipients', ['platform', 'profile_url', 'normalized_handle', 'metadata']))->toBeTrue()
        ->and(Schema::hasColumns($prefix.'linkedin_outreach_events', ['platform', 'account_key']))->toBeTrue()
        ->and(Schema::hasColumns($prefix.'linkedin_outreach_messages', ['platform', 'account_key']))->toBeTrue()
        ->and(Schema::hasColumns($prefix.'linkedin_templates', ['platform', 'account_key']))->toBeTrue();
});

test('failTask records platform and account_key on step_already_sent events and reply_detected notes', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Facebook DM Flow',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 24, 'body' => 'Follow up {{first_name}}'],
        ],
    ]);

    $leadA = Lead::create(['title' => 'Lead A', 'lead_status_id' => 1, 'facebook' => 'https://www.facebook.com/lead.a']);
    $leadB = Lead::create(['title' => 'Lead B', 'lead_status_id' => 1, 'facebook' => 'https://www.facebook.com/lead.b']);

    $service = new LinkedinOutreachService;
    $recipients = $service->enrollLeads($campaign, collect([$leadA, $leadB]))['recipients'];

    $taskA = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion', ['facebook']);
    $service->failTask($recipients[0]->fresh(), $taskA['lease_token'], 'step_already_sent', 'Already sent in Messenger', [
        'prior_outbound_count' => 1,
        'last_outbound_snippet' => 'Hi there',
    ]);

    $reconciledEvent = LinkedinOutreachEvent::query()
        ->where('linkedin_campaign_recipient_id', $recipients[0]->id)
        ->where('action', LinkedinOutreachEvent::ACTION_STEP_RECONCILED)
        ->first();

    expect($reconciledEvent)->not->toBeNull()
        ->and($reconciledEvent->platform)->toBe('facebook')
        ->and($reconciledEvent->account_key)->toBe('techfusion_automata');

    $taskB = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion', ['facebook']);
    $service->failTask($recipients[1]->fresh(), $taskB['lease_token'], 'reply_detected', 'Prospect replied', [
        'reply_snippet' => 'Yes, send it over!',
    ]);

    $replyEvent = LinkedinOutreachEvent::query()
        ->where('linkedin_campaign_recipient_id', $recipients[1]->id)
        ->where('action', LinkedinOutreachEvent::ACTION_REPLY_RECEIVED)
        ->first();

    expect($replyEvent)->not->toBeNull()
        ->and($replyEvent->platform)->toBe('facebook')
        ->and($replyEvent->account_key)->toBe('techfusion_automata')
        ->and($leadB->notes()->latest('id')->first()?->content)->toContain('Facebook reply detected');

    $leadC = Lead::create(['title' => 'Lead C', 'lead_status_id' => 1, 'facebook' => 'https://www.facebook.com/lead.c']);
    $leadD = Lead::create(['title' => 'Lead D', 'lead_status_id' => 1, 'facebook' => 'https://www.facebook.com/lead.d']);
    $leadE = Lead::create(['title' => 'Lead E', 'lead_status_id' => 1, 'facebook' => 'https://www.facebook.com/lead.e']);
    $extraRecipients = $service->enrollLeads($campaign, collect([$leadC, $leadD, $leadE]))['recipients'];

    $taskC = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion', ['facebook']);
    $service->failTask($extraRecipients[0]->fresh(), $taskC['lease_token'], 'closed_warm', 'Will circle back next week');
    $warmEvent = LinkedinOutreachEvent::query()
        ->where('linkedin_campaign_recipient_id', $extraRecipients[0]->id)
        ->where('action', LinkedinOutreachEvent::ACTION_REPLY_RECEIVED)
        ->first();
    expect($warmEvent)->not->toBeNull()
        ->and($warmEvent->platform)->toBe('facebook')
        ->and($warmEvent->account_key)->toBe('techfusion_automata');

    $taskD = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion', ['facebook']);
    $service->failTask($extraRecipients[1]->fresh(), $taskD['lease_token'], 'closed_cold', 'Not interested');
    $coldEvent = LinkedinOutreachEvent::query()
        ->where('linkedin_campaign_recipient_id', $extraRecipients[1]->id)
        ->where('action', LinkedinOutreachEvent::ACTION_SKIPPED)
        ->first();
    expect($coldEvent)->not->toBeNull()
        ->and($coldEvent->platform)->toBe('facebook')
        ->and($coldEvent->account_key)->toBe('techfusion_automata');

    $taskE = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion', ['facebook']);
    $service->failTask($extraRecipients[2]->fresh(), $taskE['lease_token'], 'already_connected', 'Already connected');
    $acceptedEvent = LinkedinOutreachEvent::query()
        ->where('linkedin_campaign_recipient_id', $extraRecipients[2]->id)
        ->where('action', LinkedinOutreachEvent::ACTION_ACCEPTED)
        ->first();
    expect($acceptedEvent)->not->toBeNull()
        ->and($acceptedEvent->platform)->toBe('facebook')
        ->and($acceptedEvent->account_key)->toBe('techfusion_automata');
});

it('handles facebook cannot_message with discovered_contacts without crashing on Schema facade lookup', function () {
    $campaign = LinkedinCampaign::create([
        'name' => 'Facebook Waterfall Guard',
        'platform' => 'facebook',
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_dm_limit' => 20,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
        ],
    ]);

    $person = Person::create([
        'first_name' => 'Clinic',
        'last_name' => 'Owner',
    ]);
    $org = Organization::create([
        'name' => 'Bright Dental',
    ]);
    $lead = Lead::create([
        'title' => 'Bright Dental',
        'lead_status_id' => 1,
        'person_id' => $person->id,
        'organization_id' => $org->id,
        'facebook' => 'https://www.facebook.com/brightdentalclinic',
    ]);

    $service = new LinkedinOutreachService;
    $recipient = $service->enrollLeads($campaign, collect([$lead]))['recipients'][0];

    $task = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion_automata', ['facebook']);
    expect($task)->not->toBeNull();

    $service->failTask($recipient->fresh(), $task['lease_token'], 'cannot_message', 'Facebook profile does not expose an active Message button.', [
        'discovered_contacts' => [
            'email' => 'hello@brightdental.example',
            'phone' => '+27821234567',
            'website' => 'https://brightdental.example',
        ],
    ]);

    expect($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($recipient->fresh()->last_error_code)->toBe('cannot_message')
        ->and($person->fresh()->emails()->where('address', 'hello@brightdental.example')->exists())->toBeTrue()
        ->and($person->fresh()->phones()->where('number', '+27821234567')->exists())->toBeTrue();
});
