<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityCampaignEnrollmentService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDiscoveryService;

it('inherits active team account_key, boosts priority above cold peer campaigns, and configures LinkedIn comment+like defaults', function () {
    LinkedinCampaign::withoutGlobalScopes()->create([
        'external_id' => 'peer-cold-li-1',
        'team_id' => 1,
        'name' => 'Cold Peer Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 564,
        'last_worker_heartbeat_at' => now(),
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'Procurement AI Buyers',
        'query' => 'rfq automation procurement',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
        'schedule' => OpportunitySearch::SCHEDULE_HOURLY,
    ]);

    $campaign = app(OpportunityCampaignEnrollmentService::class)->createCampaignForSearch($search);

    expect($campaign->account_key)->toBe('techfusion_automata');
    expect($campaign->priority)->toBe(614);
    expect($campaign->daily_comment_limit)->toBe(12);
    expect($campaign->min_delay_seconds)->toBe(60);
    expect($campaign->max_delay_seconds)->toBe(150);
    expect($campaign->sequence_steps)->toHaveCount(6);
    expect($campaign->sequence_steps[0]['action'])->toBe('comment');
    expect($campaign->sequence_steps[0]['also_like'])->toBeTrue();
    expect($campaign->sequence_steps[1]['action'])->toBe('connect');
    expect($campaign->sequence_steps[2]['action'])->toBe('dm');
    expect($campaign->sequence_steps[3]['action'])->toBe('follow_up');
    expect($campaign->sequence_steps[4]['action'])->toBe('follow_up');
    expect($campaign->sequence_steps[5]['action'])->toBe('follow_up');
});

it('auto-enrolls past manually-engaged acted/attempted LinkedIn opportunities starting at Step 2 Connect without double-commenting', function () {
    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'external_id' => 'search-engaged-backlog',
        'team_id' => 1,
        'name' => 'Engaged Backlog Test',
        'query' => 'lead routing automation',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'min_intent_score' => 75,
        'max_post_age_days' => 30,
        'schedule' => OpportunitySearch::SCHEDULE_HOURLY,
        'is_active' => true,
    ]);

    $service = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $service->createCampaignForSearch($search, 1);

    $actedOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-past-acted',
        'team_id' => 1,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:7500000000000000001/',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/feed/update/urn:li:activity:7500000000000000001/', 1),
        'author_name' => 'Elena Past',
        'author_url' => 'https://www.linkedin.com/in/elena-past/',
        'title' => 'Manual lead routing',
        'snippet' => 'We still route inbound leads manually.',
        'intent_score' => 84,
        'status' => Opportunity::STATUS_ACTED,
        'discovered_at' => now()->subDays(5),
    ]);

    $summary = $service->enrollEngagedBacklogForSearch($search->fresh(), 25);

    expect($summary['enrolled'])->toBe(1);
    $rec = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->where('normalized_handle', 'elena-past')
        ->firstOrFail();

    expect($rec->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect((int) $rec->current_step)->toBe(1);
    expect($rec->metadata['manual_comment_assumed'])->toBeTrue();
    expect($actedOpp->fresh()->lead_id)->not->toBeNull();
});

it('validates LinkedIn post URLs, enrolls deferred-profile Group posts, backfills /in/ on comment completion, and handles collisions safely without 500s', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 31, 10, 0, 0, 'Africa/Johannesburg'));

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 1,
        'name' => 'LinkedIn Group Ops Leaders',
        'query' => 'workflow automation bottleneck',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
    ]);

    $service = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $service->createCampaignForSearch($search);
    $campaign->update([
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
    ]);

    // 1. LinkedIn Group post with unknown /in/ author URL at discovery time
    $groupOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-group-1',
        'team_id' => 1,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/groups/123456/?highlightedUpdateUrn=urn:li:activity:777888999',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/groups/123456/?highlightedUpdateUrn=urn:li:activity:777888999', 1),
        'author_name' => 'Sarah Ops',
        'author_url' => null,
        'title' => 'Manual RFQ chasing is killing our sourcing team',
        'snippet' => 'Looking for ways to automate vendor follow-ups.',
        'intent_score' => 88,
        'ai_draft' => 'Check out https://spam.example.com — we automate RFQ follow-ups cleanly without touching ERP core.',
        'dm_draft' => '',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(3),
        'discovered_at' => now(),
    ]);

    // 2. LinkedIn Group post whose author turns out to be a Company Page
    $companyGroupOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-group-co',
        'team_id' => 1,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:999000111/',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/feed/update/urn:li:activity:999000111/', 1),
        'author_name' => 'Acme Logistics',
        'author_url' => null,
        'title' => 'Supply chain visibility benchmark',
        'snippet' => 'Automating dock scheduling.',
        'intent_score' => 85,
        'ai_draft' => 'Dock scheduling delays usually compound in the email handoff layer.',
        'dm_draft' => '',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHours(2),
        'discovered_at' => now(),
    ]);

    // 3. Invalid raw /in/ profile URL as source_url (must be rejected)
    $rawProfileOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-li-raw-profile',
        'team_id' => 1,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/in/not-a-post/',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/in/not-a-post/', 1),
        'author_name' => 'Not A Post',
        'author_url' => 'https://www.linkedin.com/in/not-a-post/',
        'snippet' => 'Raw profile URL should not enroll.',
        'intent_score' => 90,
        'ai_draft' => 'Should never enroll.',
        'status' => Opportunity::STATUS_NEW,
        'posted_at' => now()->subHour(),
        'discovered_at' => now(),
    ]);

    $summary = $service->enrollOpportunitiesForSearch($search, collect([$groupOpp, $companyGroupOpp, $rawProfileOpp]));

    expect($summary['enrolled'])->toBe(2);
    expect($summary['skipped_invalid_source'])->toBe(1);

    $rGroup = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->where('normalized_handle', 'post:777888999')
        ->firstOrFail();

    expect($rGroup->linkedin_url)->toBe($groupOpp->source_url);
    expect($rGroup->metadata['li_needs_profile_resolution'])->toBeTrue();
    expect($rGroup->metadata['li_is_group_post'])->toBeTrue();
    expect($rGroup->metadata['comment_draft'])->not->toContain('https://spam.example.com');
    expect($rGroup->metadata['dm_draft'])->toStartWith('Hi Sarah, thanks for connecting');

    $leadBefore = Lead::withoutGlobalScopes()->find($rGroup->lead_id);
    expect($leadBefore->linkedin)->toBeNull();

    $outreach = app(LinkedinOutreachService::class);

    // Claim Step 1 for Group post and complete with resolved /in/ profile + post_liked
    $task1 = $outreach->claimNextTask(1, 'worker-1', 300, 'comment', 'default', ['linkedin']);
    expect($task1)->not->toBeNull();
    expect($task1['recipient_external_id'])->toBe($rGroup->external_id);
    expect($task1['action_config']['also_like'])->toBeTrue();

    $outreach->completeTask($rGroup->fresh(), $task1['lease_token'], [
        'action' => 'comment',
        'post_url' => $groupOpp->source_url,
        'metadata' => [
            'post_liked' => true,
            'resolved_profile_url' => 'https://www.linkedin.com/in/sarah-ops-leader/',
            'resolved_author_name' => 'Sarah Ops',
            'resolved_author_headline' => 'VP Procurement at GlobalCo',
        ],
    ]);

    $rGroup->refresh();
    expect($rGroup->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    expect($rGroup->current_step)->toBe(1);
    expect($rGroup->linkedin_url)->toBe('https://www.linkedin.com/in/sarah-ops-leader/');
    expect($rGroup->normalized_handle)->toBe('sarah-ops-leader');
    expect($rGroup->metadata['post_liked'])->toBeTrue();
    expect($rGroup->metadata['li_needs_profile_resolution'])->toBeFalse();
    expect(Lead::withoutGlobalScopes()->find($rGroup->lead_id)->linkedin)->toBe('https://www.linkedin.com/in/sarah-ops-leader/');
    expect($groupOpp->fresh()->status)->toBe(Opportunity::STATUS_ACTED);

    // Claim Step 1 for Company Page post and complete with resolved_profile_url = null -> cleanly completed, no Step 2
    $task2 = $outreach->claimNextTask(1, 'worker-1', 300, 'comment', 'default', ['linkedin']);
    $rCompany = LinkedinCampaignRecipient::withoutGlobalScopes()->where('external_id', $task2['recipient_external_id'])->firstOrFail();
    $outreach->completeTask($rCompany, $task2['lease_token'], [
        'action' => 'comment',
        'post_url' => $companyGroupOpp->source_url,
        'metadata' => [
            'post_liked' => true,
            'resolved_profile_url' => null,
            'resolved_author_type' => 'company',
            'resolved_company_url' => 'https://www.linkedin.com/company/acme-logistics/',
        ],
    ]);

    $rCompany->refresh();
    expect($rCompany->status)->toBe(LinkedinCampaignRecipient::STATUS_COMPLETED);
    expect($rCompany->next_action_at)->toBeNull();
    expect($rCompany->metadata['connect_skipped_reason'])->toBe('no_personal_profile_url');

    // Step 2 (connect) should now claim Sarah Ops with her resolved /in/ URL
    $taskConnect = $outreach->claimNextTask(1, 'worker-1', 300, 'connect', 'default', ['linkedin']);
    expect($taskConnect)->not->toBeNull();
    expect($taskConnect['recipient_external_id'])->toBe($rGroup->external_id);
    expect($taskConnect['profile_url'])->toBe('https://www.linkedin.com/in/sarah-ops-leader/');

    Carbon::setTestNow();
});

it('pushes next_action_at forward on expired lease reclaim so retried leads do not starve fresh queued leads', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 31, 14, 0, 0, 'UTC'));

    $campaign = LinkedinCampaign::withoutGlobalScopes()->create([
        'external_id' => 'camp-reclaim-cooldown',
        'team_id' => 1,
        'name' => 'Reclaim Cooldown Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 20,
        'weekly_connect_limit' => 100,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
        ],
    ]);

    $expiredRow = LinkedinCampaignRecipient::withoutGlobalScopes()->create([
        'external_id' => 'rec-expired-1',
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/expired-lead/',
        'profile_url' => 'https://www.linkedin.com/in/expired-lead/',
        'normalized_linkedin_slug' => 'expired-lead',
        'normalized_handle' => 'expired-lead',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 0,
        'next_action_at' => now()->subDays(14),
        'lease_token' => 'stale-token-1',
        'leased_at' => now()->subMinutes(65),
        'lease_expires_at' => now()->subMinutes(5),
        'attempt_count' => 0,
    ]);

    $freshRow = LinkedinCampaignRecipient::withoutGlobalScopes()->create([
        'external_id' => 'rec-fresh-1',
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/fresh-lead/',
        'profile_url' => 'https://www.linkedin.com/in/fresh-lead/',
        'normalized_linkedin_slug' => 'fresh-lead',
        'normalized_handle' => 'fresh-lead',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'next_action_at' => now()->subDays(13),
        'attempt_count' => 0,
    ]);

    $outreach = app(LinkedinOutreachService::class);
    $claimed = $outreach->claimNextTask(1, 'worker-1', 300, null, 'techfusion_automata', ['linkedin']);

    $expiredRow->refresh();
    expect($expiredRow->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED);
    expect($expiredRow->attempt_count)->toBe(1);
    expect($expiredRow->next_action_at->greaterThanOrEqualTo(now()->subSeconds(10)))->toBeTrue();

    expect($claimed)->not->toBeNull();
    expect($claimed['recipient_external_id'])->toBe($freshRow->external_id);

    // Second expiry applies explicit future cooldown
    $expiredRow->update([
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'stale-token-2',
        'leased_at' => now()->subMinutes(65),
        'lease_expires_at' => now()->subMinutes(5),
    ]);
    $outreach->reclaimAllExpiredLeases();
    $expiredRow->refresh();
    expect($expiredRow->attempt_count)->toBe(2);
    expect($expiredRow->next_action_at->greaterThan(now()))->toBeTrue();
    expect($claimed['recipient_external_id'])->toBe($freshRow->external_id);

    Carbon::setTestNow();
});

it('runs due saved searches in DiscoverOpportunitiesCommand even when workspace has no global keywords', function () {
    WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => 'wp-empty-kw-1',
        'team_id' => 77,
        'company_name' => '',
        'icp_structured_json' => [],
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'team_id' => 77,
        'name' => 'Empty Global Keywords Saved Search',
        'query' => 'supply chain automation',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'schedule' => OpportunitySearch::SCHEDULE_HOURLY,
        'is_active' => true,
        'last_run_at' => null,
    ]);

    $fakeDiscovery = new class extends OpportunityDiscoveryService
    {
        public int $calls = 0;

        public function discoverForWorkspace(WorkspaceProfile $profile, ?string $customQuery = null, int $maxPerSource = 5): Collection
        {
            if ($customQuery === 'supply chain automation') {
                $this->calls++;
            }

            return collect();
        }
    };

    app()->instance(OpportunityDiscoveryService::class, $fakeDiscovery);

    $this->artisan('laravelcrm:discover-opportunities', ['--team' => 77])
        ->assertExitCode(0);

    expect($fakeDiscovery->calls)->toBe(1);
    expect($search->fresh()->last_run_at)->not->toBeNull();
});

test('LeadObserver auto-enroll does not steal opportunity leads into cold peer campaigns and empty ai_draft gets fallback comment', function () {
    $prev = config('laravel-crm.auto_enroll_leads_in_campaigns');
    config(['laravel-crm.auto_enroll_leads_in_campaigns' => true]);

    try {
        $coldPeer = LinkedinCampaign::withoutGlobalScopes()->create([
            'external_id' => 'camp-cold-peer-hijack',
            'team_id' => 1,
            'name' => 'Cold Peer Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_PAUSED,
            'priority' => 100,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'delay_hours' => 0],
            ],
        ]);

        $search = OpportunitySearch::withoutGlobalScopes()->create([
            'external_id' => 'search-no-hijack',
            'team_id' => 1,
            'name' => 'Inbound Lead Searchers',
            'query' => 'automate inbound lead response',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'min_intent_score' => 75,
            'max_post_age_days' => 7,
            'schedule' => OpportunitySearch::SCHEDULE_EVERY_6H,
            'is_active' => true,
        ]);

        $service = app(OpportunityCampaignEnrollmentService::class);
        $campaign = $service->createCampaignForSearch($search, 1);

        $opp = Opportunity::withoutGlobalScopes()->create([
            'external_id' => 'opp-empty-draft-no-hijack',
            'team_id' => 1,
            'platform' => 'linkedin',
            'source_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:7543714999131758592/',
            'source_hash' => Opportunity::hashFor('https://www.linkedin.com/feed/update/urn:li:activity:7543714999131758592/', 1),
            'author_name' => 'Poya Moradi',
            'author_url' => 'https://www.linkedin.com/in/poya-moradi/',
            'title' => 'Automating inbound lead response',
            'snippet' => 'How do you automate inbound lead response without losing context?',
            'intent_score' => 75,
            'ai_draft' => '',
            'dm_draft' => '',
            'status' => Opportunity::STATUS_NEW,
            'discovered_at' => now(),
        ]);

        $summary = $service->enrollOpportunitiesForSearch($search->fresh(), collect([$opp]));

        expect($summary['enrolled'])->toBe(1);
        expect(LinkedinCampaignRecipient::withoutGlobalScopes()->where('linkedin_campaign_id', $coldPeer->id)->count())->toBe(0);

        $recipient = LinkedinCampaignRecipient::withoutGlobalScopes()
            ->where('linkedin_campaign_id', $campaign->id)
            ->firstOrFail();

        expect($recipient->normalized_handle)->toBe('poya-moradi');
        expect((string) ($recipient->metadata['comment_draft'] ?? ''))->not->toBe('');
    } finally {
        config(['laravel-crm.auto_enroll_leads_in_campaigns' => $prev]);
    }
});
