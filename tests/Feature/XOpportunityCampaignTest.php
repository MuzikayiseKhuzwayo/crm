<?php

use Carbon\Carbon;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityCampaignEnrollmentService;
use VentureDrake\LaravelCrm\Services\SocialWarmupService;

function makeXOpportunityCampaign(array $overrides = []): LinkedinCampaign
{
    return LinkedinCampaign::withoutGlobalScopes()->create(array_merge(
        LinkedinCampaign::xOpportunityDefaults(),
        [
            'external_id' => (string) Str::uuid(),
            'name' => 'X High-Intent Needs',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'timezone' => 'UTC',
        ],
        $overrides
    ));
}

function makeXOpportunity(array $overrides = []): Opportunity
{
    $url = $overrides['source_url'] ?? 'https://x.com/alice_founder/status/1900000000000000001';

    return Opportunity::withoutGlobalScopes()->create(array_merge([
        'external_id' => (string) Str::uuid(),
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'x',
        'source_provider' => 'treg',
        'source_url' => $url,
        'source_hash' => Opportunity::hashFor($url),
        'author_name' => 'Alice Founder',
        'author_handle' => '@alice_founder',
        'author_url' => 'https://x.com/alice_founder',
        'title' => 'Looking for outbound CRM with warmup',
        'snippet' => 'Anyone recommend a multichannel outbound tool that handles warmup without getting accounts flagged?',
        'intent_score' => 84,
        'ai_draft' => 'We isolate sending domains and cap hourly replies first. Check https://example.com/spam for more.',
        'dm_draft' => 'Saw your post about outbound warmup — happy to share our exact pacing sheet.',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now()->subHours(2),
        'posted_at' => now()->subHours(3),
        'comment_count' => 12,
    ], $overrides));
}

it('gates X OpportunitySearch enrollment on intent >= 75, age <= 24h, replies <= 50, valid status URL, and 30d author dedupe', function () {
    $now = Carbon::parse('2026-12-25 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    $campaign = makeXOpportunityCampaign();
    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'name' => 'X Outbound Intent',
        'query' => 'outbound warmup',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'linkedin_campaign_id' => $campaign->id,
    ]);

    // Pre-existing author contacted 10 days ago on X -> must be deduped.
    LinkedinCampaignRecipient::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'profile_url' => 'https://x.com/already_hit',
        'normalized_handle' => 'already_hit',
        'linkedin_url' => '',
        'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
        'created_at' => $now->copy()->subDays(10),
    ]);

    $valid = makeXOpportunity([
        'source_url' => 'https://x.com/alice_founder/status/1001',
        'author_handle' => '@alice_founder',
        'author_url' => 'https://x.com/alice_founder',
        'intent_score' => 82,
        'posted_at' => $now->copy()->subHours(6),
        'comment_count' => 18,
    ]);
    $lowIntent = makeXOpportunity([
        'source_url' => 'https://x.com/low_intent/status/1002',
        'author_handle' => '@low_intent',
        'author_url' => 'https://x.com/low_intent',
        'intent_score' => 74,
        'posted_at' => $now->copy()->subHours(2),
        'comment_count' => 5,
    ]);
    $stale = makeXOpportunity([
        'source_url' => 'https://x.com/stale_post/status/1003',
        'author_handle' => '@stale_post',
        'author_url' => 'https://x.com/stale_post',
        'intent_score' => 91,
        'posted_at' => $now->copy()->subHours(25),
        'comment_count' => 4,
    ]);
    $crowded = makeXOpportunity([
        'source_url' => 'https://x.com/viral_thread/status/1004',
        'author_handle' => '@viral_thread',
        'author_url' => 'https://x.com/viral_thread',
        'intent_score' => 88,
        'posted_at' => $now->copy()->subHours(3),
        'comment_count' => 51,
    ]);
    $invalidUrl = makeXOpportunity([
        'source_url' => 'https://x.com/no_status_id',
        'author_handle' => '@no_status_id',
        'author_url' => 'https://x.com/no_status_id',
        'intent_score' => 90,
        'posted_at' => $now->copy()->subHours(1),
        'comment_count' => 2,
    ]);
    $recentDedupe = makeXOpportunity([
        'source_url' => 'https://x.com/already_hit/status/1005',
        'author_handle' => '@already_hit',
        'author_url' => 'https://x.com/already_hit',
        'intent_score' => 92,
        'posted_at' => $now->copy()->subHours(1),
        'comment_count' => 2,
    ]);

    $result = app(OpportunityCampaignEnrollmentService::class)->enrollFromSearch(
        $search,
        [$valid, $lowIntent, $stale, $crowded, $invalidUrl, $recentDedupe],
        $now
    );

    expect($result['enrolled'])->toBe(1)
        ->and($result['skipped_intent'])->toBe(1)
        ->and($result['skipped_stale'])->toBe(1)
        ->and($result['skipped_crowded'])->toBe(1)
        ->and($result['skipped_invalid_source'])->toBe(1)
        ->and($result['skipped_dedupe'])->toBe(1);

    $recipient = $result['recipients'][0]->fresh();
    expect($recipient->metadata['discovered_post_url'])->toBe('https://x.com/alice_founder/status/1001')
        ->and($recipient->metadata['opportunity_id'])->toBe($valid->id)
        ->and($recipient->metadata['comment_draft'])->not->toContain('https://');

    $valid->refresh();
    expect($valid->status)->toBe(Opportunity::STATUS_PROMOTED)
        ->and($valid->opportunity_search_id)->toBe($search->id)
        ->and($valid->lead_id)->not->toBeNull();

    Carbon::setTestNow();
});

it('executes comment -> follow (15-45m) -> dm (4-24h) with focal post_url and accelerates DM on tweet comment reply', function () {
    $now = Carbon::parse('2026-12-25 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    $campaign = makeXOpportunityCampaign([
        'sequence_steps' => [
            ['step' => 1, 'action' => 'comment', 'delay_hours' => 0],
            ['step' => 2, 'action' => 'follow', 'delay_minutes_min' => 15, 'delay_minutes_max' => 45],
            [
                'step' => 3,
                'action' => 'dm',
                'delay_hours_min' => 4,
                'delay_hours_max' => 24,
                'body' => 'Re: {{opportunity_snippet}} | Reply: {{comment_reply_snippet}}',
            ],
        ],
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'name' => 'X Peak Need',
        'query' => 'warmup',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'linkedin_campaign_id' => $campaign->id,
    ]);

    $opp = makeXOpportunity([
        'source_url' => 'https://x.com/bob_builder/status/2001',
        'author_handle' => '@bob_builder',
        'author_url' => 'https://x.com/bob_builder',
        'posted_at' => $now->copy()->subHours(2),
    ]);

    $enrolled = app(OpportunityCampaignEnrollmentService::class)->enrollFromSearch($search, [$opp], $now);
    $recipient = $enrolled['recipients'][0];

    $outreach = app(LinkedinOutreachService::class);

    // Step 1: comment claims with post_url set to focal tweet & URL stripped from reply copy.
    $task1 = $outreach->claimNextTask(null, 'worker-1', 300, null, null, ['x']);
    expect($task1)->not->toBeNull()
        ->and($task1['action'])->toBe('comment')
        ->and($task1['post_url'])->toBe('https://x.com/bob_builder/status/2001')
        ->and($task1['target_url'])->toBe('https://x.com/bob_builder/status/2001')
        ->and($task1['message_body'])->not->toContain('https://');

    $outreach->completeTask($recipient->fresh(), $task1['lease_token'], [
        'sent_text' => $task1['message_body'],
        'metadata' => ['post_url' => 'https://x.com/bob_builder/status/2001'],
    ]);

    $recipient->refresh();
    $followDelayMinutes = $now->diffInMinutes($recipient->next_action_at, false);
    expect($recipient->current_step)->toBe(1)
        ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($followDelayMinutes)->toBeGreaterThanOrEqual(15)
        ->and($followDelayMinutes)->toBeLessThanOrEqual(45);

    // Advance clock to Step 2 (follow).
    $followTime = $recipient->next_action_at->copy()->addMinute();
    Carbon::setTestNow($followTime);
    $task2 = $outreach->claimNextTask(null, 'worker-1', 300, null, null, ['x']);
    expect($task2)->not->toBeNull()
        ->and($task2['action'])->toBe('follow')
        ->and($task2['post_url'])->toBeNull();

    $outreach->completeTask($recipient->fresh(), $task2['lease_token'], ['sent_text' => 'Followed on X']);

    $recipient->refresh();
    $dmDelayHours = $followTime->diffInHours($recipient->next_action_at, false);
    expect($recipient->current_step)->toBe(2)
        ->and($dmDelayHours)->toBeGreaterThanOrEqual(4)
        ->and($dmDelayHours)->toBeLessThanOrEqual(24);

    // Author replies to our tweet comment 20m later -> accelerates Step 3 DM immediately.
    $replyTime = $followTime->copy()->addMinutes(20);
    Carbon::setTestNow($replyTime);
    $sync = $outreach->syncInboxEvents(
        teamId: null,
        acceptedSlugs: [],
        replies: [],
        outbound: [],
        platform: LinkedinCampaign::PLATFORM_X,
        commentReplies: [[
            'slug' => 'bob_builder',
            'snippet' => 'Appreciate that — what hourly cap do you use?',
            'post_url' => 'https://x.com/bob_builder/status/2001',
            'replied_at' => $replyTime->toIso8601String(),
        ]]
    );

    expect($sync['comment_replies_unlocked'])->toBe(1);
    $recipient->refresh();
    expect($recipient->next_action_at->lte($replyTime))->toBeTrue();

    // Advance past min_delay_seconds (240s) and claim accelerated Step 3 DM.
    Carbon::setTestNow($replyTime->copy()->addSeconds(300));
    $task3 = $outreach->claimNextTask(null, 'worker-1', 300, null, null, ['x']);
    expect($task3)->not->toBeNull()
        ->and($task3['action'])->toBe('dm')
        ->and($task3['message_body'])->toContain('Appreciate that — what hourly cap do you use?');

    Carbon::setTestNow();
});

it('handles X cannot_message non-blockingly without blocking X on the Lead while still waterfalling to LinkedIn', function () {
    $now = Carbon::parse('2026-12-25 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    $xCampaign = makeXOpportunityCampaign();
    $linkedinCampaign = LinkedinCampaign::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'name' => 'LinkedIn Fallback',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0],
        ],
    ]);

    $lead = Lead::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'title' => 'Closed-DM Founder',
        'x_handle' => 'closed_inbox_user',
        'linkedin' => 'https://www.linkedin.com/in/closed-inbox-user',
    ]);

    $recipient = LinkedinCampaignRecipient::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'linkedin_campaign_id' => $xCampaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'profile_url' => 'https://x.com/closed_inbox_user',
        'normalized_handle' => 'closed_inbox_user',
        'linkedin_url' => '',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2, // comment + follow already done
        'next_action_at' => $now->copy()->subMinute(),
    ]);

    $outreach = app(LinkedinOutreachService::class);
    $task = $outreach->claimNextTask(null, 'worker-1', 300, null, null, ['x']);
    expect($task)->not->toBeNull()->and($task['action'])->toBe('dm');

    $outreach->failTask(
        $recipient->fresh(),
        $task['lease_token'],
        'cannot_message',
        'X user has a closed inbox and cannot be messaged.'
    );

    $recipient->refresh();
    $lead->refresh();
    $xCampaign->refresh();

    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_COMPLETED)
        ->and($recipient->last_error_code)->toBe('dm_closed_non_mutual')
        ->and($recipient->metadata['x_dm_closed'] ?? false)->toBeTrue()
        ->and($xCampaign->dms_sent_count)->toBe(0)
        ->and($lead->isChannelBlocked(LinkedinCampaign::PLATFORM_X))->toBeFalse();

    $waterfalled = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $linkedinCampaign->id)
        ->where('lead_id', $lead->id)
        ->first();
    expect($waterfalled)->not->toBeNull()
        ->and($waterfalled->platform)->toBe(LinkedinCampaign::PLATFORM_LINKEDIN);

    Carbon::setTestNow();
});

it('enforces X 3/hour comment burst cap and SocialWarmupService Stage 1 engagement-only gating', function () {
    $now = Carbon::parse('2026-12-25 14:00:00', 'UTC');
    Carbon::setTestNow($now);

    $campaign = makeXOpportunityCampaign(['min_delay_seconds' => 0]);
    $governor = app(LinkedinSafetyGovernor::class);

    // Log 3 X comments within the last 40 minutes.
    for ($i = 1; $i <= 3; $i++) {
        LinkedinOutreachEvent::withoutGlobalScopes()->create([
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_X,
            'account_key' => $campaign->effectiveAccountKey(),
            'action' => LinkedinOutreachEvent::ACTION_COMMENT_SENT,
            'step' => 1,
            'occurred_at' => $now->copy()->subMinutes(40 - ($i * 10)),
        ]);
    }

    $eval = $governor->evaluateAllActions($campaign, ['comment', 'follow', 'dm'], $now);
    expect($eval['comment']['allowed'])->toBeFalse()
        ->and($eval['comment']['reason'])->toBe('hourly_comment_limit_reached')
        ->and($eval['follow']['allowed'])->toBeTrue()
        ->and($eval['dm']['allowed'])->toBeTrue();

    // Enable Stage 1 Warmup on X -> comment & follow allowed (after hourly window), dm blocked.
    SocialAccountHealth::withoutGlobalScopes()->create([
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => $campaign->effectiveAccountKey(),
        'score' => 95,
        'status' => SocialAccountHealth::STATUS_HEALTHY,
        'mode' => SocialAccountHealth::MODE_ENFORCED,
        'warmup_enabled' => true,
        'warmup_stage' => SocialWarmupService::STAGE_ENGAGEMENT_ONLY,
        'warmup_started_at' => $now->copy()->subDay(),
        'checked_at' => $now,
    ]);

    $nextDay = $now->copy()->addDay();
    $stage1Eval = $governor->evaluateAllActions($campaign, ['comment', 'follow', 'dm'], $nextDay);
    expect($stage1Eval['comment']['allowed'])->toBeTrue()
        ->and($stage1Eval['follow']['allowed'])->toBeTrue()
        ->and($stage1Eval['dm']['allowed'])->toBeFalse()
        ->and($stage1Eval['dm']['reason'])->toBe('warmup_stage_blocks_dm');

    Carbon::setTestNow();
});
