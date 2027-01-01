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
    expect($campaign->sequence_steps)->toHaveCount(7);
    expect($campaign->sequence_steps[0]['action'])->toBe('comment');
    expect($campaign->sequence_steps[0]['also_like'])->toBeTrue();
    expect($campaign->sequence_steps[1]['action'])->toBe('connect');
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

it('builds DM 0 + topic-matched DM 1 offer + coherent DM 2..4 follow-ups and never leaks connect_note_template into DM 0 or DM 1', function () {
    // Higher-priority unrelated peer (IT / ERP sidecar) — must NOT be copied for an inbound lead search
    LinkedinCampaign::withoutGlobalScopes()->create([
        'external_id' => 'peer-it-erp',
        'team_id' => 1,
        'name' => 'Techfusion - Digital Transformation & IT (LinkedIn)',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 564,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}, IT connect'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'Hi {{first_name}}, clear your cross-system ERP integration backlog in 14 days.'],
            ['step' => 3, 'action' => 'follow_up', 'delay_hours' => 72, 'body' => 'Hi {{first_name}}, here is one sidecar sync event in the ERP audit log.'],
            ['step' => 4, 'action' => 'follow_up', 'delay_hours' => 96, 'body' => 'Hi {{first_name}}, does this mean an 8-week InfoSec and ERP project?'],
            ['step' => 5, 'action' => 'follow_up', 'delay_hours' => 120, 'body' => 'Hi {{first_name}}, closing the loop on ERP integration backlog.'],
        ],
    ]);

    // Lower-priority topic-matched peer (Inbound Lead Response) — MUST be selected
    LinkedinCampaign::withoutGlobalScopes()->create([
        'external_id' => 'peer-inbound-speed',
        'team_id' => 1,
        'name' => 'Techfusion - Founder & Commercial Ops (LinkedIn)',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 226,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}, commercial ops connect'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'Hi {{first_name}}, if we could get every new enquiry answered in under 60 seconds — live in 14 days — worth a look?'],
            ['step' => 3, 'action' => 'follow_up', 'delay_hours' => 72, 'body' => 'Hi {{first_name}}, here is what an under-60-second reply to a new lead looks like without sounding like a chatbot.'],
            ['step' => 4, 'action' => 'follow_up', 'delay_hours' => 96, 'body' => 'Hi {{first_name}}, plugs straight into your existing web form and CRM with zero rebuild.'],
            ['step' => 5, 'action' => 'follow_up', 'delay_hours' => 120, 'body' => 'Hi {{first_name}}, closing the loop — who owns inbound lead conversion at {{company|your team}}?'],
        ],
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'external_id' => 'search-inbound-leads-seq',
        'team_id' => 1,
        'name' => 'Inbound Lead Searchers',
        'query' => 'how do you automate inbound lead response',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'min_intent_score' => 75,
        'max_post_age_days' => 7,
        'connect_note_template' => 'we build backend automation systems that let businesses run on autopilot + connecting to share ideas.',
        'is_active' => true,
    ]);

    $service = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $service->createCampaignForSearch($search, 1);

    expect($campaign->sequence_steps)->toHaveCount(7);
    expect($campaign->sequence_steps[2])->toMatchArray(['step' => 3, 'action' => 'dm', 'label' => 'DM 0', 'body' => '']);
    expect($campaign->sequence_steps[3]['label'])->toBe('DM 1');
    expect($campaign->sequence_steps[3]['body'])->toContain('under 60 seconds');
    expect($campaign->sequence_steps[4]['label'])->toBe('DM 2');
    expect($campaign->sequence_steps[4]['body'])->toContain('under-60-second reply');
    expect($campaign->sequence_steps[5]['label'])->toBe('DM 3');
    expect($campaign->sequence_steps[6]['label'])->toBe('DM 4');
    expect($campaign->sequence_steps[6]['body'])->toContain('inbound lead conversion');
    expect(json_encode($campaign->sequence_steps))->not->toContain('ERP');

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => 'opp-inbound-dm0-test',
        'team_id' => 1,
        'platform' => 'linkedin',
        'source_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:7600000000000000001/',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/feed/update/urn:li:activity:7600000000000000001/', 1),
        'author_name' => 'Avery Brooks',
        'author_url' => 'https://www.linkedin.com/in/avery-brooks/',
        'title' => 'Speed to lead automation',
        'snippet' => 'How do you automate inbound lead response?',
        'matched_keyword' => 'inbound lead response',
        'intent_score' => 86,
        'ai_draft' => 'Great question on speed-to-lead.',
        'dm_draft' => '',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now(),
    ]);

    $service->enrollOpportunitiesForSearch($search->fresh(), collect([$opp]));

    $recipient = LinkedinCampaignRecipient::withoutGlobalScopes()
        ->where('linkedin_campaign_id', $campaign->id)
        ->where('normalized_handle', 'avery-brooks')
        ->firstOrFail();

    // Connect note keeps the connect_note_template; DM 0 draft must NEVER contain it
    expect((string) ($recipient->metadata['connect_note'] ?? ''))->toContain('connecting to share ideas');
    expect((string) ($recipient->metadata['dm_draft'] ?? ''))->toContain('thanks for connecting');
    expect((string) ($recipient->metadata['dm_draft'] ?? ''))->not->toContain('connecting to share ideas');

    // Verify rendered step_messages via LinkedinOutreachService: DM 0 uses dm_draft, DM 1 uses the offer (never overridden by dm_draft)
    $outreach = app(LinkedinOutreachService::class);
    $method = new ReflectionMethod($outreach, 'buildStepMessages');
    $method->setAccessible(true);
    $stepMessages = $method->invoke($outreach, $campaign, $recipient, 0);

    expect($stepMessages)->toHaveCount(5);
    expect($stepMessages[0]['label'])->toBe('DM 0');
    expect($stepMessages[0]['step'])->toBe(3);
    expect($stepMessages[0]['body'])->toContain('thanks for connecting');
    expect($stepMessages[0]['body'])->not->toContain('connecting to share ideas');
    expect($stepMessages[1]['label'])->toBe('DM 1');
    expect($stepMessages[1]['step'])->toBe(4);
    expect($stepMessages[1]['body'])->toContain('under 60 seconds');
    expect($stepMessages[1]['body'])->not->toContain('thanks for connecting');
    expect($stepMessages[2]['label'])->toBe('DM 2');
    expect($stepMessages[3]['label'])->toBe('DM 3');
    expect($stepMessages[4]['label'])->toBe('DM 4');
});

it('falls back to a search-context-anchored 4-step offer sequence when no peer campaign matches and repairs polluted recipients via syncCampaignSequenceForSearch', function () {
    // Only an unrelated IT/ERP peer exists
    LinkedinCampaign::withoutGlobalScopes()->create([
        'external_id' => 'peer-only-erp',
        'team_id' => 1,
        'name' => 'Techfusion - Digital Transformation & IT (LinkedIn)',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 564,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'ERP integration backlog offer'],
            ['step' => 3, 'action' => 'follow_up', 'delay_hours' => 72, 'body' => 'ERP sidecar audit log'],
            ['step' => 4, 'action' => 'follow_up', 'delay_hours' => 96, 'body' => 'InfoSec ERP project'],
        ],
    ]);

    $search = OpportunitySearch::withoutGlobalScopes()->create([
        'external_id' => 'search-podcast-booking',
        'team_id' => 1,
        'name' => 'Podcast Guest Booking Ops',
        'query' => 'automate podcast guest scheduling',
        'offer_context' => 'podcast guest scheduling and show-notes workflows',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'connect_note_template' => 'connecting to share ideas.',
        'is_active' => true,
    ]);

    $service = app(OpportunityCampaignEnrollmentService::class);
    $campaign = $service->createCampaignForSearch($search, 1);

    expect($campaign->sequence_steps)->toHaveCount(7);
    expect($campaign->sequence_steps[3]['label'])->toBe('DM 1');
    expect($campaign->sequence_steps[3]['body'])->toContain('podcast guest scheduling');
    expect($campaign->sequence_steps[4]['body'])->toContain('podcast guest scheduling');
    expect(json_encode($campaign->sequence_steps))->not->toContain('ERP');

    // Simulate a legacy polluted recipient (step 2, not yet sent DM 0) and a step-3 recipient (already sent DM 0)
    $preDmRecipient = LinkedinCampaignRecipient::withoutGlobalScopes()->create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/polluted-lead/',
        'normalized_handle' => 'polluted-lead',
        'display_name' => 'Sam Carter',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 2,
        'metadata' => [
            'dm_draft' => 'Hi Sam, thanks for connecting — enjoyed your take on podcast. connecting to share ideas.',
        ],
    ]);

    $postDm0Recipient = LinkedinCampaignRecipient::withoutGlobalScopes()->create([
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/already-dm0/',
        'normalized_handle' => 'already-dm0',
        'display_name' => 'Jordan Lee',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 3,
        'metadata' => [
            'dm_draft' => 'Hi Jordan, thanks for connecting — connecting to share ideas.',
        ],
    ]);

    $sync = $service->syncCampaignSequenceForSearch($search->fresh(), true);

    expect($sync['updated_campaign'])->toBeTrue();
    expect($sync['scrubbed_recipients'])->toBe(1);
    expect((string) ($preDmRecipient->fresh()->metadata['dm_draft'] ?? ''))->not->toContain('connecting to share ideas');
    expect((string) ($preDmRecipient->fresh()->metadata['dm_draft'] ?? ''))->toContain('thanks for connecting');
    // Step 3 recipient already sent DM 0; left untouched so next step is Step 4 (DM 1 offer)
    expect((string) ($postDm0Recipient->fresh()->metadata['dm_draft'] ?? ''))->toContain('connecting to share ideas');
});
