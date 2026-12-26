<?php

use Illuminate\Support\Carbon;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityCampaignEnrollmentService;

it('creates an Instagram opportunity campaign with locked defaults, resolves target handles, and enrolls both Type A commenters and Type B post authors', function () {
    $profile = WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => 'wp-ig-1',
        'team_id' => 1,
        'company_name' => 'Techfusion Alchemy',
        'icp_structured_json' => [
            'instagram_target_handles' => ['@workspace_creator'],
        ],
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'IG SaaS Founders',
        'query' => 'outbound automation',
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'target_handles' => ['@niche_creator', 'https://www.instagram.com/competitor_hq/'],
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
        'schedule' => OpportunitySearch::SCHEDULE_MANUAL,
        'connect_note_template' => 'happy to send over our playbook.',
    ]);

    expect($search->isInstagram())->toBeTrue();
    expect($search->resolvedTargetHandles($profile))->toBe(['niche_creator', 'competitor_hq']);

    // Search without per-search target_handles falls back to WorkspaceProfile handles
    $fallbackSearch = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'IG Workspace Fallback',
        'query' => 'agency leads',
        'platform' => 'ig',
    ]);
    expect($fallbackSearch->isInstagram())->toBeTrue();
    expect($fallbackSearch->resolvedTargetHandles($profile))->toBe(['workspace_creator']);

    $enrollService = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $enrollService->createCampaignForSearch($search);

    expect($campaign->platform)->toBe(LinkedinCampaign::PLATFORM_INSTAGRAM);
    expect($campaign->priority)->toBe(10);
    expect($campaign->daily_comment_limit)->toBe(LinkedinCampaign::DEFAULT_INSTAGRAM_DAILY_COMMENT_LIMIT);
    expect($campaign->daily_follow_limit)->toBe(LinkedinCampaign::DEFAULT_INSTAGRAM_DAILY_FOLLOW_LIMIT);
    expect($campaign->daily_dm_limit)->toBe(LinkedinCampaign::DEFAULT_INSTAGRAM_DAILY_DM_LIMIT);
    expect($campaign->sequence_steps)->toHaveCount(3);
    expect($campaign->sequence_steps[0]['action'])->toBe('comment');
    expect($campaign->sequence_steps[1]['action'])->toBe('follow');
    expect($campaign->sequence_steps[2]['action'])->toBe('dm');
    expect($campaign->sequence_steps[2]['delay_hours'])->toBe(2);
    expect($campaign->sequence_steps[2]['pre_dm_warmup'])->toBeFalse();

    // Type A: Commenter under a target creator's post
    $typeA = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-ig-type-a',
        'team_id' => 1,
        'platform' => 'instagram',
        'source_provider' => 'treg',
        'source_url' => 'https://www.instagram.com/p/C8abc123/#comment-9988',
        'source_hash' => Opportunity::hashFor('https://www.instagram.com/p/C8abc123/#comment-9988', 1),
        'author_name' => 'Maya Buyer',
        'author_handle' => '@maya_buyer',
        'author_url' => 'https://www.instagram.com/maya_buyer/',
        'title' => 'Which tool do you use for automated DMs? (comment on @niche_creator)',
        'snippet' => 'Comment: Which tool do you use for automated DMs without getting blocked?',
        'intent_score' => 91,
        'ai_draft' => 'Great question — rolling hourly caps + warmup stages keep IG accounts clean.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(3),
        'discovered_at' => now(),
        'metadata' => [
            'parent_post_url' => 'https://www.instagram.com/p/C8abc123/',
            'comment_id' => '9988',
            'comment_text' => 'Which tool do you use for automated DMs without getting blocked?',
            'parent_post_author' => '@niche_creator',
            'source_mode' => 'target_handles',
        ],
    ]);

    // Type B: Direct post/reel author
    $typeB = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-ig-type-b',
        'team_id' => 1,
        'platform' => 'instagram',
        'source_provider' => 'serper',
        'source_url' => 'https://www.instagram.com/reel/D9xyz789/',
        'source_hash' => Opportunity::hashFor('https://www.instagram.com/reel/D9xyz789/', 1),
        'author_name' => 'Liam Creator',
        'author_handle' => '@liam_creator',
        'author_url' => 'https://www.instagram.com/liam_creator/',
        'title' => 'Trying to scale Instagram outreach for our agency',
        'snippet' => 'Anyone have a reliable Instagram outreach workflow?',
        'intent_score' => 86,
        'ai_draft' => 'Love this breakdown — pacing hourly actions was the biggest unlock for us.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(5),
        'discovered_at' => now(),
    ]);

    $summary = $enrollService->enrollOpportunitiesForSearch($search, collect([$typeA, $typeB]));
    expect($summary['enrolled'])->toBe(2);

    $recipientA = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->where('normalized_handle', 'maya_buyer')
        ->firstOrFail();

    expect($recipientA->metadata['comment_mode'])->toBe('reply_to_comment');
    expect($recipientA->metadata['reply_post_url'])->toBe('https://www.instagram.com/p/C8abc123/');
    expect($recipientA->metadata['reply_target_handle'])->toBe('maya_buyer');
    expect($recipientA->metadata['pre_dm_warmup'])->toBeFalse();
    expect($recipientA->metadata['dm_draft'])->toContain('@niche_creator');
    expect($recipientA->metadata['dm_draft'])->toContain('happy to send over our playbook.');

    $recipientB = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->where('normalized_handle', 'liam_creator')
        ->firstOrFail();

    expect($recipientB->metadata['comment_mode'])->toBe('post_comment');
    expect($recipientB->metadata['latest_post_url'])->toBe('https://www.instagram.com/reel/D9xyz789/');
    expect($recipientB->metadata['pre_dm_warmup'])->toBeFalse();
    expect($recipientB->metadata['dm_draft'])->toContain('just commented on your post about');

    $leadA = Lead::withoutGlobalScopes()->find($recipientA->lead_id);
    expect($leadA?->instagram)->toBe('https://www.instagram.com/maya_buyer/');
});

it('handles Instagram private account +48h -> +72h gating, public no-message-button short-circuit, pending_invite park, and business_or_creator priority', function () {
    $now = Carbon::create(2026, 12, 23, 10, 0, 0, 'Africa/Johannesburg');
    Carbon::setTestNow($now);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'IG Gating Test',
        'query' => 'lead gen',
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
    ]);

    $enrollService = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $enrollService->createCampaignForSearch($search);
    $campaign->update([
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
    ]);

    $makeOpp = function (string $id, string $handle, string $postUrl) {
        return Opportunity::withoutGlobalScopes()->create([
            'external_id' => $id,
            'team_id' => 1,
            'platform' => 'instagram',
            'source_url' => $postUrl,
            'source_hash' => Opportunity::hashFor($postUrl, 1),
            'author_name' => ucfirst($handle),
            'author_handle' => '@'.$handle,
            'author_url' => "https://www.instagram.com/{$handle}/",
            'snippet' => 'Looking for outreach automation help.',
            'intent_score' => 90,
            'ai_draft' => 'Happy to share notes!',
            'dm_draft' => 'Hey, just replied to your comment!',
            'status' => Opportunity::STATUS_NEW,
            'posted_at' => now()->subHours(2),
            'discovered_at' => now(),
        ]);
    };

    $enrollService->enrollOpportunitiesForSearch($search, collect([
        $makeOpp('opp-priv', 'priv_user', 'https://www.instagram.com/p/Priv1/#comment-1'),
        $makeOpp('opp-pub-nomg', 'pub_nomsg', 'https://www.instagram.com/p/Pub1/#comment-2'),
        $makeOpp('opp-invite', 'inv_user', 'https://www.instagram.com/p/Inv1/#comment-3'),
    ]));

    $outreach = app(LinkedinOutreachService::class);

    // 1. Private account: Step 1 comment -> Step 2 follow (private_account: true, follow_state: requested) -> +48h wait -> +72h retry -> clean skip
    $privTask1 = $outreach->claimNextTask(1, 'w1', 300, 'comment', 'default', ['instagram']);
    expect($privTask1['action_config']['reply_to_comment'])->toBeTrue();
    expect($privTask1['action_config']['reply_to_handle'])->toBe('priv_user');
    $rPriv = LinkedinCampaignRecipient::withoutGlobalScopes()->where('external_id', $privTask1['recipient_external_id'])->firstOrFail();
    $outreach->completeTask($rPriv, $privTask1['lease_token'], ['action' => 'comment']);

    $privTask2 = $outreach->claimNextTask(1, 'w1', 300, 'follow', 'default', ['instagram']);
    $outreach->completeTask($rPriv->fresh(), $privTask2['lease_token'], [
        'action' => 'follow',
        'metadata' => [
            'follow_state' => 'requested',
            'private_account' => true,
            'account_type' => 'personal',
            'has_message_button' => false,
        ],
    ]);

    $rPriv->refresh();
    expect($rPriv->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect($rPriv->metadata['ig_private_account'])->toBeTrue();
    expect((int) round($rPriv->next_action_at->diffInHours($now, true)))->toBe(48);

    // Fast-forward 48h -> DM fails cannot_message -> schedules +72h final check
    Carbon::setTestNow($now->copy()->addHours(49));
    $privTask3a = $outreach->claimNextTask(1, 'w1', 300, 'dm', 'default', ['instagram']);
    expect($privTask3a['recipient_external_id'])->toBe($rPriv->external_id);
    expect($privTask3a['action_config']['pre_dm_warmup'])->toBeFalse();
    $outreach->failTask($rPriv->fresh(), $privTask3a['lease_token'], 'cannot_message', 'Private account still restricted');

    $rPriv->refresh();
    expect($rPriv->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect($rPriv->metadata['ig_private_follow_checks'])->toBe(1);
    expect((int) round($rPriv->next_action_at->diffInHours(now(), true)))->toBe(72);

    // Fast-forward another 73h -> second cannot_message -> closes cleanly as non-failure skipped (private_follow_pending)
    Carbon::setTestNow(now()->copy()->addHours(73));
    $privTask3b = $outreach->claimNextTask(1, 'w1', 300, 'dm', 'default', ['instagram']);
    $outreach->failTask($rPriv->fresh(), $privTask3b['lease_token'], 'cannot_message', 'Still private');

    $rPriv->refresh();
    expect($rPriv->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED);
    expect($rPriv->last_error_code)->toBe('private_follow_pending');
    expect($rPriv->next_action_at)->toBeNull();

    // 2. Public personal account with has_message_button = false at Step 2 -> short-circuits Step 3 DM immediately
    $pubTask1 = $outreach->claimNextTask(1, 'w1', 300, 'comment', 'default', ['instagram']);
    $rPub = LinkedinCampaignRecipient::withoutGlobalScopes()->where('external_id', $pubTask1['recipient_external_id'])->firstOrFail();
    $outreach->completeTask($rPub, $pubTask1['lease_token'], ['action' => 'comment']);

    $pubTask2 = $outreach->claimNextTask(1, 'w1', 300, 'follow', 'default', ['instagram']);
    $outreach->completeTask($rPub->fresh(), $pubTask2['lease_token'], [
        'action' => 'follow',
        'metadata' => [
            'follow_state' => 'following',
            'private_account' => false,
            'account_type' => 'personal',
            'has_message_button' => false,
            'bio_email' => 'pub@example.com',
        ],
    ]);

    $rPub->refresh();
    expect($rPub->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED);
    expect($rPub->last_error_code)->toBe('cannot_message_non_follower');
    expect($rPub->metadata['ig_has_message_button'])->toBeFalse();

    // 3. pending_invite on DM -> parks passively with next_action_at = null
    $invTask1 = $outreach->claimNextTask(1, 'w1', 300, 'comment', 'default', ['instagram']);
    $rInv = LinkedinCampaignRecipient::withoutGlobalScopes()->where('external_id', $invTask1['recipient_external_id'])->firstOrFail();
    $outreach->completeTask($rInv, $invTask1['lease_token'], ['action' => 'comment']);

    $invTask2 = $outreach->claimNextTask(1, 'w1', 300, 'follow', 'default', ['instagram']);
    $outreach->completeTask($rInv->fresh(), $invTask2['lease_token'], [
        'action' => 'follow',
        'metadata' => [
            'follow_state' => 'following',
            'private_account' => false,
            'account_type' => 'business_or_creator',
            'has_message_button' => true,
        ],
    ]);

    Carbon::setTestNow(now()->copy()->addHours(3));
    $invTask3 = $outreach->claimNextTask(1, 'w1', 300, 'dm', 'default', ['instagram']);
    $outreach->failTask($rInv->fresh(), $invTask3['lease_token'], 'pending_invite', 'You can send 1 message invite until they accept.');

    $rInv->refresh();
    expect($rInv->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT);
    expect($rInv->next_action_at)->toBeNull();
    expect($rInv->metadata['ig_waiting_invite_accept'])->toBeTrue();

    Carbon::setTestNow();
});

it('enforces Instagram rolling hourly per-action and combined caps across all campaigns for the same account', function () {
    $now = Carbon::create(2026, 12, 23, 12, 0, 0, 'Africa/Johannesburg');
    Carbon::setTestNow($now);

    $campaign = LinkedinCampaign::withoutGlobalScopes()->create(array_merge(
        LinkedinCampaign::instagramOpportunityDefaults(),
        [
            'external_id' => 'ig-hourly-camp-1',
            'team_id' => 1,
            'name' => 'IG Hourly Test',
            'account_key' => 'ig_main',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
        ]
    ));

    $governor = app(LinkedinSafetyGovernor::class);

    // Seed 6 comments in the last 30 minutes -> hits DEFAULT_INSTAGRAM_HOURLY_COMMENT_LIMIT (6)
    for ($i = 0; $i < LinkedinCampaign::DEFAULT_INSTAGRAM_HOURLY_COMMENT_LIMIT; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'account_key' => 'ig_main',
            'action' => LinkedinOutreachEvent::ACTION_COMMENT_SENT,
            'step' => 1,
            'occurred_at' => $now->copy()->utc()->subMinutes(30 - $i),
        ]);
    }

    $commentEval = $governor->evaluate($campaign, 'comment', $now);
    expect($commentEval['allowed'])->toBeFalse();
    expect($commentEval['reason'])->toBe('hourly_comment_limit_reached');

    // Follow is still allowed (0/8 hourly, 6/16 total)
    expect($governor->evaluate($campaign, 'follow', $now)['allowed'])->toBeTrue();

    // Seed 8 follows + 2 DMs -> 6 + 8 + 2 = 16 total actions in the rolling hour -> hits combined cap (16)
    for ($i = 0; $i < LinkedinCampaign::DEFAULT_INSTAGRAM_HOURLY_FOLLOW_LIMIT; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'account_key' => 'ig_main',
            'action' => LinkedinOutreachEvent::ACTION_FOLLOW_SENT,
            'step' => 2,
            'occurred_at' => $now->copy()->utc()->subMinutes(20 - $i),
        ]);
    }
    for ($i = 0; $i < 2; $i++) {
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'account_key' => 'ig_main',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'step' => 3,
            'occurred_at' => $now->copy()->utc()->subMinutes(10 - $i),
        ]);
    }

    // Even though DMs are only 2/6, combined total is 16/16 -> blocked by hourly_instagram_total_limit_reached
    $dmEval = $governor->evaluate($campaign, 'dm', $now);
    expect($dmEval['allowed'])->toBeFalse();
    expect($dmEval['reason'])->toBe('hourly_instagram_total_limit_reached');

    Carbon::setTestNow();
});
