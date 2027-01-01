<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityCampaignEnrollmentService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

it('turns a saved opportunity search into a priority 3-step LinkedIn campaign and enrolls only qualifying personal profiles', function () {
    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'Cold Email Deliverability Buyers',
        'query' => 'cold email deliverability help',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
        'schedule' => OpportunitySearch::SCHEDULE_MANUAL,
        'connect_note_template' => 'we built an internal warmup + deliverability stack and would love to compare notes.',
    ]);

    $service = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $service->createCampaignForSearch($search);

    expect($campaign->priority)->toBe(10);
    expect($campaign->status)->toBe(LinkedinCampaign::STATUS_ACTIVE);
    expect($campaign->platform)->toBe(LinkedinCampaign::PLATFORM_LINKEDIN);
    expect($campaign->sequence_steps)->toHaveCount(7);
    expect($campaign->sequence_steps[0]['action'])->toBe('comment');
    expect($campaign->sequence_steps[0]['wait_for_reply'])->toBeFalse();
    expect($campaign->sequence_steps[1]['action'])->toBe('connect');
    expect($campaign->sequence_steps[1]['fallback_to_follow'])->toBeTrue();
    expect($campaign->sequence_steps[2]['action'])->toBe('dm');
    expect($campaign->sequence_steps[2]['label'])->toBe('DM 0');
    expect($campaign->sequence_steps[3]['action'])->toBe('dm');
    expect($campaign->sequence_steps[3]['label'])->toBe('DM 1');
    expect($campaign->sequence_steps[4]['action'])->toBe('follow_up');
    expect($campaign->sequence_steps[4]['label'])->toBe('DM 2');
    expect($campaign->sequence_steps[5]['action'])->toBe('follow_up');
    expect($campaign->sequence_steps[5]['label'])->toBe('DM 3');
    expect($campaign->sequence_steps[6]['action'])->toBe('follow_up');
    expect($campaign->sequence_steps[6]['label'])->toBe('DM 4');

    $search->refresh();
    expect($search->linkedin_campaign_id)->toBe($campaign->id);
    expect($search->schedule)->toBe(OpportunitySearch::SCHEDULE_DAILY);

    // 1. Qualifying LinkedIn opportunity
    $qualifying = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-qualifying',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/posts/jane-founder_cold-email-deliverability-activity-12345',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/jane-founder_cold-email-deliverability-activity-12345', 1),
        'author_name' => 'Jane Founder',
        'author_url' => 'https://www.linkedin.com/in/jane-founder/',
        'title' => 'Our cold email open rates dropped below 20% this week',
        'snippet' => 'Looking for a reliable warmup and DNS guard setup before Q2.',
        'matched_keyword' => 'cold email deliverability',
        'intent_score' => 88,
        'ai_draft' => 'Check SPF/DKIM alignment and throttle new mailboxes to 15/day for 14 days.',
        'dm_draft' => 'Hey Jane, glad we connected — happy to share the deliverability checklist we used.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDays(2),
        'discovered_at' => now()->subHours(2),
    ]);

    // 2. Sub-threshold intent score (68 < 75)
    $lowIntent = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-low',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/posts/bob-low_activity-2',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/bob-low_activity-2', 1),
        'author_name' => 'Bob Low',
        'author_url' => 'https://www.linkedin.com/in/bob-low/',
        'snippet' => 'General email marketing thought.',
        'intent_score' => 68,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDay(),
        'discovered_at' => now(),
    ]);

    // 3. Stale post (> 7 days)
    $stale = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-stale',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/posts/old-post_activity-3',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/old-post_activity-3', 1),
        'author_name' => 'Old Poster',
        'author_url' => 'https://www.linkedin.com/in/old-poster/',
        'snippet' => 'Need deliverability help urgently.',
        'intent_score' => 95,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDays(12),
        'discovered_at' => now(),
    ]);

    // 4. Company page (no personal /in/ profile)
    $companyPage = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-company',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/company/acme-corp/posts/4',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/company/acme-corp/posts/4', 1),
        'author_name' => 'Acme Corp',
        'author_url' => 'https://www.linkedin.com/company/acme-corp/',
        'snippet' => 'We are hiring a deliverability lead.',
        'intent_score' => 91,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDay(),
        'discovered_at' => now(),
    ]);

    // 5. Non-LinkedIn post
    $reddit = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-reddit-1',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'reddit',
        'source_provider' => 'serper',
        'source_url' => 'https://www.reddit.com/r/SaaS/comments/xyz123/',
        'source_hash' => Opportunity::hashFor('https://www.reddit.com/r/SaaS/comments/xyz123/', 1),
        'author_name' => 'u/founder',
        'snippet' => 'Need email deliverability help.',
        'intent_score' => 90,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subDay(),
        'discovered_at' => now(),
    ]);

    $summary = $service->enrollOpportunitiesForSearch(
        $search,
        collect([$qualifying, $lowIntent, $stale, $companyPage, $reddit])
    );

    expect($summary['enrolled'])->toBe(1);
    expect($summary['skipped_ineligible'])->toBe(3);
    expect($summary['skipped_no_profile'])->toBe(1);
    expect($summary['skipped_duplicate'])->toBe(0);

    $recipient = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->first();

    expect($recipient)->not->toBeNull();
    expect($recipient->normalized_handle)->toBe('jane-founder');
    expect($recipient->metadata['source'])->toBe('opportunity');
    expect($recipient->metadata['opportunity_id'])->toBe($qualifying->id);
    expect($recipient->metadata['latest_post_url'])->toBe($qualifying->source_url);
    expect($recipient->metadata['comment_draft'])->toBe($qualifying->ai_draft);
    expect($recipient->metadata['dm_draft'])->toBe($qualifying->dm_draft);
    expect($recipient->metadata['connect_note'])->toStartWith('Hi Jane, just commented on your post about');
    expect($recipient->metadata['connect_note'])->toContain('internal warmup + deliverability stack');
    expect(mb_strlen($recipient->metadata['connect_note'], 'UTF-8'))->toBeLessThanOrEqual(295);

    // Duplicate author on a second post is NOT double-enrolled, and logs a Note on the Lead.
    $secondPost = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-dup',
        'team_id' => 1,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/posts/jane-founder_second-post-activity-999',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/jane-founder_second-post-activity-999', 1),
        'author_name' => 'Jane Founder',
        'author_url' => 'https://www.linkedin.com/in/jane-founder/',
        'snippet' => 'Still struggling with SPF/DKIM alignment.',
        'intent_score' => 84,
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(4),
        'discovered_at' => now(),
    ]);

    $dupSummary = $service->enrollOpportunitiesForSearch($search, collect([$secondPost]));
    expect($dupSummary['enrolled'])->toBe(0);
    expect($dupSummary['skipped_duplicate'])->toBe(1);
    expect(LinkedinCampaignRecipient::withoutGlobalScopes()->where('linkedin_campaign_id', $campaign->id)->count())->toBe(1);

    $lead = Lead::withoutGlobalScopes()->find($recipient->lead_id);
    expect($lead->notes()->count())->toBeGreaterThanOrEqual(1);
});

it('executes comment -> connect immediately without waiting for reply, falls back to follow on email_required, and fast-forwards already_connected to dm', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 23, 10, 0, 0, 'Africa/Johannesburg'));

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'Outbound Agencies',
        'query' => 'agency outbound pipeline',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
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

    $opp1 = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-flow-1',
        'team_id' => 1,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/posts/alex-agency_pipeline-activity-111',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/alex-agency_pipeline-activity-111', 1),
        'author_name' => 'Alex Agency',
        'author_url' => 'https://www.linkedin.com/in/alex-agency/',
        'title' => 'Scaling agency outbound without burning domains',
        'snippet' => 'Any tips on multi-channel warmup?',
        'intent_score' => 90,
        'ai_draft' => 'Great question — separate sending domains per client and cap daily volume.',
        'dm_draft' => 'Hey Alex, saw you are scaling agency outbound — happy to share our playbook.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(6),
        'discovered_at' => now(),
    ]);

    $opp2 = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-flow-2',
        'team_id' => 1,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/posts/sam-connected_pipeline-activity-222',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/sam-connected_pipeline-activity-222', 1),
        'author_name' => 'Sam Connected',
        'author_url' => 'https://www.linkedin.com/in/sam-connected/',
        'title' => 'Looking for LinkedIn automation alternatives',
        'snippet' => 'Our current tool got flagged.',
        'intent_score' => 89,
        'ai_draft' => 'Safety governors and human jitter make a massive difference.',
        'dm_draft' => 'Hey Sam, saw your post on LinkedIn tools — happy to show you how we do safety governors.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(5),
        'discovered_at' => now(),
    ]);

    $enrollService->enrollOpportunitiesForSearch($search, collect([$opp1, $opp2]));

    $outreach = app(LinkedinOutreachService::class);

    // --- Flow 1: comment -> connect -> email_required -> fallback to follow -> completed ---
    $task1 = $outreach->claimNextTask(1, 'worker-1', 300, null, 'default', ['linkedin']);
    expect($task1)->not->toBeNull();
    expect($task1['action'])->toBe('comment');
    expect($task1['target_url'])->toBe($opp1->source_url);
    expect($task1['message_body'])->toBe($opp1->ai_draft);

    $r1 = LinkedinCampaignRecipient::withoutGlobalScopes()->where('external_id', $task1['recipient_external_id'])->firstOrFail();
    $outreach->completeTask($r1, $task1['lease_token'], ['action' => 'comment', 'post_url' => $opp1->source_url]);

    $r1->refresh();
    expect($r1->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect($r1->current_step)->toBe(1);

    // Lease Step 2 (connect) immediately — must deliver post-context connect_note
    $task2 = $outreach->claimNextTask(1, 'worker-1', 300, 'connect', 'default', ['linkedin']);
    expect($task2)->not->toBeNull();
    expect($task2['recipient_external_id'])->toBe($r1->external_id);
    expect($task2['action'])->toBe('connect');
    expect($task2['message_body'])->toStartWith('Hi Alex, just commented on your post about');
    expect($task2['action_config']['fallback_to_follow'])->toBeTrue();

    // Simulate LinkedIn email_required block -> must fall back to follow instead of skipping
    $outreach->failTask($r1->fresh(), $task2['lease_token'], 'email_required', 'LinkedIn requires email to connect');

    $r1->refresh();
    expect($r1->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect($r1->metadata['fallback_action'])->toBe('follow');

    $task2Follow = $outreach->claimNextTask(1, 'worker-1', 300, 'follow', 'default', ['linkedin']);
    expect($task2Follow)->not->toBeNull();
    expect($task2Follow['recipient_external_id'])->toBe($r1->external_id);
    expect($task2Follow['action'])->toBe('follow');

    $outreach->completeTask($r1->fresh(), $task2Follow['lease_token'], ['action' => 'follow']);
    $r1->refresh();
    expect($r1->status)->toBe(LinkedinCampaignRecipient::STATUS_COMPLETED);
    expect($r1->metadata['followed_via_fallback'])->toBeTrue();

    // --- Flow 2: comment -> connect -> already_connected -> fast-forward to Step 3 DM ---
    $task3 = $outreach->claimNextTask(1, 'worker-1', 300, 'comment', 'default', ['linkedin']);
    expect($task3)->not->toBeNull();
    $r2 = LinkedinCampaignRecipient::withoutGlobalScopes()->where('external_id', $task3['recipient_external_id'])->firstOrFail();
    $outreach->completeTask($r2, $task3['lease_token'], ['action' => 'comment', 'post_url' => $opp2->source_url]);

    $task4 = $outreach->claimNextTask(1, 'worker-1', 300, 'connect', 'default', ['linkedin']);
    expect($task4)->not->toBeNull();
    $outreach->failTask($r2->fresh(), $task4['lease_token'], 'already_connected', 'Already 1st degree');

    $r2->refresh();
    expect($r2->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED);
    expect($r2->current_step)->toBe(2);

    // Advance 2 hours for Step 3 DM delay
    Carbon::setTestNow(now()->addHours(3));
    $task5 = $outreach->claimNextTask(1, 'worker-1', 300, 'dm', 'default', ['linkedin']);
    expect($task5)->not->toBeNull();
    expect($task5['recipient_external_id'])->toBe($r2->external_id);
    expect($task5['action'])->toBe('dm');
    expect($task5['message_body'])->toBe($opp2->dm_draft);

    Carbon::setTestNow();
});

it('runs due scheduled OpportunitySearch entries during laravelcrm:discover-opportunities and auto-enrolls qualifying posts', function () {
    $profile = WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => 'wp-sched-opp-1',
        'team_id' => 42,
        'company_name' => 'Alchemy Test',
        'icp_structured_json' => [
            'search_keywords' => ['outbound automation'],
        ],
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 42,
        'name' => 'LinkedIn RevOps Buyers',
        'query' => 'revops outbound automation',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
        'schedule' => OpportunitySearch::SCHEDULE_DAILY,
        'is_active' => true,
        'last_run_at' => null,
    ]);

    $campaign = app(OpportunityCampaignEnrollmentService::class)->createCampaignForSearch($search);

    $fakeOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-sched-1',
        'team_id' => 42,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/posts/maya-revops_outbound-activity-777',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/maya-revops_outbound-activity-777', 42),
        'author_name' => 'Maya RevOps',
        'author_url' => 'https://www.linkedin.com/in/maya-revops/',
        'title' => 'Need help automating RevOps outbound across LinkedIn and email',
        'snippet' => 'Looking for a unified tool.',
        'intent_score' => 86,
        'ai_draft' => 'Unified pacing across LinkedIn + email prevents double-touching prospects.',
        'dm_draft' => 'Hey Maya, happy to walk through our RevOps outbound setup.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(8),
        'discovered_at' => now(),
    ]);

    $fakeDiscovery = new class($fakeOpp) extends OpportunityDiscoveryService
    {
        public function __construct(private Opportunity $opp) {}

        public function discoverForWorkspace(WorkspaceProfile $profile, ?string $customQuery = null, int $maxPerSource = 5): Collection
        {
            if ($customQuery === 'revops outbound automation') {
                return collect([$this->opp]);
            }

            return collect();
        }
    };

    app()->instance(OpportunityDiscoveryService::class, $fakeDiscovery);

    $this->artisan('laravelcrm:discover-opportunities', ['--team' => 42])
        ->assertExitCode(0);

    $search->refresh();
    expect($search->last_run_at)->not->toBeNull();
    expect($search->last_discovered_count)->toBe(1);
    expect($search->last_enrolled_count)->toBe(1);

    $recipient = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->where('normalized_handle', 'maya-revops')
        ->first();

    expect($recipient)->not->toBeNull();
    expect($recipient->metadata['opportunity_search_id'])->toBe($search->id);
});

it('lets users save a niche search and turn it into a LinkedIn campaign from OpportunitiesIndex', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Livewire::test(OpportunitiesIndex::class)
        ->set('showSavedSearchesPanel', true)
        ->set('newSearchName', 'SaaS Outbound Founders')
        ->set('newSearchQuery', 'looking for outbound crm')
        ->set('newSearchMinIntent', 78)
        ->set('newSearchMaxAgeDays', 5)
        ->set('newSearchConnectNote', 'happy to share our deliverability checklist.')
        ->call('saveOpportunitySearch')
        ->assertSee('SaaS Outbound Founders')
        ->assertSee('Turn into Campaign');

    $saved = OpportunitySearch::withoutGlobalScopes()->where('name', 'SaaS Outbound Founders')->first();
    expect($saved)->not->toBeNull();
    expect($saved->min_intent_score)->toBe(78);
    expect($saved->max_post_age_days)->toBe(5);
    expect($saved->linkedin_campaign_id)->toBeNull();

    Livewire::test(OpportunitiesIndex::class)
        ->set('showSavedSearchesPanel', true)
        ->call('turnSearchIntoCampaign', $saved->id)
        ->assertSee('Campaign: Opportunity: SaaS Outbound Founders');

    $saved->refresh();
    expect($saved->linkedin_campaign_id)->not->toBeNull();
});
