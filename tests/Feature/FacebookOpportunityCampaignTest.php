<?php

use Illuminate\Support\Carbon;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\FailLinkedinTaskRequest;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityCampaignEnrollmentService;

it('creates a conversation-first Facebook opportunity campaign with locked safety defaults and enrolls personal + group-scoped authors while excluding Pages', function () {
    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'Facebook Agency Founders',
        'query' => 'looking for outbound crm',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
        'schedule' => OpportunitySearch::SCHEDULE_MANUAL,
        'connect_note_template' => 'happy to share the exact workflow we built.',
    ]);

    expect($search->isFacebook())->toBeTrue();

    $service = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $service->createCampaignForSearch($search);

    expect($campaign->platform)->toBe(LinkedinCampaign::PLATFORM_FACEBOOK);
    expect($campaign->priority)->toBe(10);
    expect($campaign->daily_comment_limit)->toBe(20);
    expect($campaign->daily_dm_limit)->toBe(10);
    expect($campaign->weekly_dm_limit)->toBe(45);
    expect($campaign->effectiveWeeklyDmLimit())->toBe(45);
    expect($campaign->daily_connect_limit)->toBe(10);
    expect($campaign->weekly_connect_limit)->toBe(45);
    expect($campaign->daily_follow_limit)->toBe(15);
    expect($campaign->min_delay_seconds)->toBe(240);
    expect($campaign->max_delay_seconds)->toBe(480);

    expect($campaign->sequence_steps)->toHaveCount(3);
    expect($campaign->sequence_steps[0]['action'])->toBe('comment');
    expect($campaign->sequence_steps[1]['action'])->toBe('dm');
    expect($campaign->sequence_steps[1]['delay_hours'])->toBe(2);
    expect($campaign->sequence_steps[1]['pre_dm_warmup'])->toBeFalse();
    expect($campaign->sequence_steps[2]['action'])->toBe('connect');
    expect($campaign->sequence_steps[2]['delay_hours'])->toBe(24);
    expect($campaign->sequence_steps[2]['fallback_to_follow'])->toBeTrue();

    // 1. Personal profile public post
    $personalOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-fb-personal',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'facebook',
        'source_provider' => 'treg',
        'source_url' => 'https://www.facebook.com/sarah.founder/posts/pfbid0123456789',
        'source_hash' => Opportunity::hashFor('https://www.facebook.com/sarah.founder/posts/pfbid0123456789', 1),
        'author_name' => 'Sarah Founder',
        'author_url' => 'https://www.facebook.com/sarah.founder',
        'title' => 'Anyone recommend a good outbound CRM?',
        'snippet' => 'Looking for a CRM that handles email + social outreach.',
        'matched_keyword' => 'outbound crm',
        'intent_score' => 86,
        'ai_draft' => 'We run a multi-channel stack with warmup + CRM tracking — happy to share.',
        'dm_draft' => '',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDay(),
        'discovered_at' => now(),
    ]);

    // 2. Group-scoped personal author (/groups/<id>/user/<uid>/)
    $groupOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-fb-group-user',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'facebook',
        'source_provider' => 'treg',
        'source_url' => 'https://www.facebook.com/groups/987654321/posts/1122334455/',
        'source_hash' => Opportunity::hashFor('https://www.facebook.com/groups/987654321/posts/1122334455/', 1),
        'author_name' => 'Mike GroupMember',
        'author_url' => 'https://www.facebook.com/groups/987654321/user/1000555666777/',
        'title' => 'Best cold outreach stack for small agencies?',
        'snippet' => 'Need recommendations for Facebook + LinkedIn outreach.',
        'matched_keyword' => 'outbound crm',
        'intent_score' => 84,
        'ai_draft' => 'Start with 3-stage warmup before sending any cold DMs.',
        'dm_draft' => 'Hey Mike, dropped a quick comment in the group — happy to share our checklist.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(8),
        'discovered_at' => now(),
    ]);

    // 3. Facebook Page (excluded by default)
    $pageOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-fb-page',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'facebook',
        'source_provider' => 'treg',
        'source_url' => 'https://www.facebook.com/pages/AcmeAgency/posts/998877',
        'source_hash' => Opportunity::hashFor('https://www.facebook.com/pages/AcmeAgency/posts/998877', 1),
        'author_name' => 'Acme Agency',
        'author_url' => 'https://www.facebook.com/pages/AcmeAgency/123456',
        'title' => 'Hiring a CRM manager',
        'snippet' => 'Check out our agency page.',
        'intent_score' => 90,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(5),
        'discovered_at' => now(),
    ]);

    $summary = $service->enrollOpportunitiesForSearch($search, collect([$personalOpp, $groupOpp, $pageOpp]));

    expect($summary['enrolled'])->toBe(2);
    expect($summary['skipped_no_profile'])->toBe(1);

    $recipients = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->orderBy('id')
        ->get();

    expect($recipients)->toHaveCount(2);
    expect($recipients[0]->normalized_handle)->toBe('sarah.founder');
    expect($recipients[0]->metadata['pre_dm_warmup'])->toBeFalse();
    expect($recipients[0]->metadata['dm_draft'])->toContain('Hey Sarah, just commented on your post about');
    expect($recipients[0]->metadata['dm_draft'])->toContain('happy to share the exact workflow we built.');

    expect($recipients[1]->normalized_handle)->toBe('id:1000555666777');
    expect($recipients[1]->metadata['fb_is_group_post'])->toBeTrue();
    expect($recipients[1]->metadata['fb_group_url'])->toBe('https://www.facebook.com/groups/987654321/');
    expect($recipients[1]->metadata['fb_needs_profile_resolution'])->toBeTrue();
});

it('parks group_join_pending for 24h without tripping circuit breaker, syncs Opportunity to pending_access, resolves profile URL on comment, and falls through DM privacy block to connect', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 24, 10, 0, 0, 'Africa/Johannesburg'));

    expect(FailLinkedinTaskRequest::ERROR_CODES)->toContain('group_join_pending', 'comments_locked', 'privacy_restricted', 'connect_unavailable');

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'FB Group Leads',
        'query' => 'agency pipeline',
        'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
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

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-fb-flow',
        'team_id' => 1,
        'platform' => 'facebook',
        'source_url' => 'https://www.facebook.com/groups/555111/posts/777888/',
        'source_hash' => Opportunity::hashFor('https://www.facebook.com/groups/555111/posts/777888/', 1),
        'author_name' => 'Chris Member',
        'author_url' => 'https://www.facebook.com/groups/555111/user/1000999888/',
        'title' => 'Need Facebook outreach help',
        'snippet' => 'Any tools that respect Messenger limits?',
        'intent_score' => 88,
        'ai_draft' => 'Use comment-first engagement before sending Messenger requests.',
        'dm_draft' => 'Hey Chris, saw your group post — happy to share our Messenger limits setup.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(3),
        'discovered_at' => now(),
    ]);

    $enrollService->enrollOpportunitiesForSearch($search, collect([$opp]));
    $outreach = app(LinkedinOutreachService::class);

    // Step 1 claimed: hits group_join_pending gate
    $task1 = $outreach->claimNextTask(1, 'worker-fb', 300, null, 'default', ['facebook']);
    expect($task1)->not->toBeNull();
    expect($task1['action'])->toBe('comment');
    expect($task1['target_url'])->toBe($opp->source_url);

    $recipient = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('external_id', $task1['recipient_external_id'])
        ->firstOrFail();

    $outreach->failTask($recipient, $task1['lease_token'], 'group_join_pending', 'Join group required', [
        'group_url' => 'https://www.facebook.com/groups/555111/',
    ]);

    $campaign->refresh();
    $recipient->refresh();
    $opp->refresh();

    expect($campaign->status)->toBe(LinkedinCampaign::STATUS_ACTIVE);
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED);
    expect($recipient->last_error_code)->toBe('group_join_pending');
    expect($recipient->next_action_at->greaterThan(now()->addHours(23)))->toBeTrue();
    expect($opp->status)->toBe(Opportunity::STATUS_PENDING_ACCESS);
    expect($opp->stage_reason)->toBe(Opportunity::REASON_GROUP_JOIN_PENDING);

    // 25 hours later: user joined group, Step 1 retries and succeeds with resolved personal profile URL
    Carbon::setTestNow(now()->addHours(25));
    $task1Retry = $outreach->claimNextTask(1, 'worker-fb', 300, 'comment', 'default', ['facebook']);
    expect($task1Retry)->not->toBeNull();

    $outreach->completeTask($recipient->fresh(), $task1Retry['lease_token'], [
        'action' => 'comment',
        'post_url' => $opp->source_url,
        'resolved_profile_url' => 'https://www.facebook.com/chris.member',
    ]);

    $recipient->refresh();
    $lead = Lead::withoutGlobalScopes()->find($recipient->lead_id);
    expect($recipient->profile_url)->toBe('https://www.facebook.com/chris.member');
    expect($lead->facebook)->toBe('https://www.facebook.com/chris.member');
    expect($recipient->current_step)->toBe(1);

    // 3 hours later: Step 2 DM claimed, hits privacy_restricted -> must fall through immediately to Step 3 connect
    Carbon::setTestNow(now()->addHours(3));
    $task2Dm = $outreach->claimNextTask(1, 'worker-fb', 300, 'dm', 'default', ['facebook']);
    expect($task2Dm)->not->toBeNull();
    expect($task2Dm['action'])->toBe('dm');
    expect($task2Dm['profile_url'])->toBe('https://www.facebook.com/chris.member');

    $outreach->failTask($recipient->fresh(), $task2Dm['lease_token'], 'privacy_restricted', 'Only friends can message');

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect($recipient->current_step)->toBe(2);
    expect($recipient->metadata['fb_dm_blocked_fallback_to_connect'])->toBeTrue();

    $task3Connect = $outreach->claimNextTask(1, 'worker-fb', 300, 'connect', 'default', ['facebook']);
    expect($task3Connect)->not->toBeNull();
    expect($task3Connect['action'])->toBe('connect');
    expect($task3Connect['action_config']['fallback_to_follow'])->toBeTrue();

    Carbon::setTestNow();
});
