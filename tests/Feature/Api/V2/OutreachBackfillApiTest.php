<?php

use Carbon\Carbon;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\ProcessInboundOutreachReplyJob;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadShow;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachBackfillCursor;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\ChannelConnectorService;
use VentureDrake\LaravelCrm\Services\OutreachBackfillService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function bfApiUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Backfill Rep',
        'email' => 'bf-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ], $attributes));
}

function bfApiHeaders(User $user): array
{
    $token = $user->createToken('outreach-worker')->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
    config()->set('laravel-crm.teams', true);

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

test('POST outreach/backfill/seed scores priorities by stage, deal, and replied status and GET backfill/next claims highest priority first', function () {
    $user = bfApiUser(['current_team_id' => 11]);
    $headers = bfApiHeaders($user);

    $pipeline = Pipeline::create([
        'team_id' => 11,
        'name' => 'Outbound',
        'model' => Lead::class,
    ]);
    $callStage = PipelineStage::create([
        'team_id' => 11,
        'pipeline_id' => $pipeline->id,
        'name' => 'Call Scheduled',
        'order' => 4,
    ]);
    $newStage = PipelineStage::create([
        'team_id' => 11,
        'pipeline_id' => $pipeline->id,
        'name' => 'New Prospect',
        'order' => 1,
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 11,
        'name' => 'Q4 Outreach',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
        ],
    ]);

    // 1. Call Scheduled lead (priority 80)
    $callPerson = Person::create(['team_id' => 11, 'first_name' => 'Alice', 'last_name' => 'Call']);
    $callLead = Lead::create([
        'team_id' => 11,
        'person_id' => $callPerson->id,
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $callStage->id,
        'title' => 'Alice Call',
        'linkedin' => 'https://www.linkedin.com/in/alice-call',
    ]);

    // 2. Replied campaign recipient (priority 60)
    $repliedPerson = Person::create(['team_id' => 11, 'first_name' => 'Bob', 'last_name' => 'Replied']);
    $repliedLead = Lead::create([
        'team_id' => 11,
        'person_id' => $repliedPerson->id,
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $newStage->id,
        'title' => 'Bob Replied',
        'linkedin' => 'https://www.linkedin.com/in/bob-replied',
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 11,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $repliedLead->id,
        'person_id' => $repliedPerson->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/bob-replied',
        'normalized_handle' => 'bob-replied',
        'linkedin_url' => 'https://www.linkedin.com/in/bob-replied',
        'normalized_linkedin_slug' => 'bob-replied',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'current_step' => 1,
    ]);

    // 3. Contacted campaign recipient (priority 40)
    $contactedPerson = Person::create(['team_id' => 11, 'first_name' => 'Cara', 'last_name' => 'Contacted']);
    $contactedLead = Lead::create([
        'team_id' => 11,
        'person_id' => $contactedPerson->id,
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $newStage->id,
        'title' => 'Cara Contacted',
        'linkedin' => 'https://www.linkedin.com/in/cara-contacted',
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 11,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $contactedLead->id,
        'person_id' => $contactedPerson->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/cara-contacted',
        'normalized_handle' => 'cara-contacted',
        'linkedin_url' => 'https://www.linkedin.com/in/cara-contacted',
        'normalized_linkedin_slug' => 'cara-contacted',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'last_dm_sent_at' => now()->subDay(),
        'current_step' => 1,
    ]);

    // 4. Plain uncontacted lead (priority 20)
    $plainLead = Lead::create([
        'team_id' => 11,
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $newStage->id,
        'title' => 'Dave Plain',
        'linkedin' => 'https://www.linkedin.com/in/dave-plain',
    ]);

    // 5. Lead with active Deal (priority 80)
    $dealPerson = Person::create(['team_id' => 11, 'first_name' => 'Eve', 'last_name' => 'Deal']);
    $dealLead = Lead::create([
        'team_id' => 11,
        'person_id' => $dealPerson->id,
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $newStage->id,
        'title' => 'Eve Deal',
        'linkedin' => 'https://www.linkedin.com/in/eve-deal',
    ]);
    Deal::create([
        'team_id' => 11,
        'lead_id' => $dealLead->id,
        'person_id' => $dealPerson->id,
        'title' => 'Eve Enterprise Deal',
    ]);

    $seedRes = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/backfill/seed', [
            'platform' => 'linkedin',
            'account_key' => 'default',
        ])
        ->assertOk();

    expect($seedRes->json('data.seeded'))->toBe(5);

    $nextRes = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=default&limit=5')
        ->assertOk();

    $items = $nextRes->json('data');
    expect($items)->toHaveCount(5);

    // Priorities must be strictly descending: 80, 80, 60, 40, 20
    $priorities = array_column($items, 'priority');
    expect($priorities)->toBe([80, 80, 60, 40, 20]);

    $handles = array_column($items, 'handle');
    expect(array_slice($handles, 0, 2))->toEqualCanonicalizing(['alice-call', 'eve-deal']);
    expect($handles[2])->toBe('bob-replied');
    expect($handles[3])->toBe('cara-contacted');
    expect($handles[4])->toBe('dave-plain');

    // Verify required response keys on claimed item
    expect($items[0])->toHaveKeys([
        'cursor_id',
        'lead_id',
        'handle',
        'profile_url',
        'thread_url',
        'oldest_synced_at',
        'newest_synced_at',
    ]);

    // All 5 should now be in_progress and not re-claimed immediately
    expect(OutreachBackfillCursor::withoutGlobalScopes()->where('status', OutreachBackfillCursor::STATUS_IN_PROGRESS)->count())->toBe(5);

    $secondClaim = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=default&limit=5')
        ->assertOk();
    expect($secondClaim->json('data'))->toBe([]);
});

test('GET outreach/backfill/next reclaims stale in_progress leases older than 15 minutes and POST fail records error with backoff', function () {
    $user = bfApiUser(['current_team_id' => 12]);
    $headers = bfApiHeaders($user);

    $expired = OutreachBackfillCursor::create([
        'team_id' => 12,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'expired-lease',
        'priority' => OutreachBackfillCursor::PRIORITY_REPLIED,
        'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
        'claimed_at' => now()->subMinutes(16),
    ]);

    $fresh = OutreachBackfillCursor::create([
        'team_id' => 12,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'fresh-lease',
        'priority' => OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST,
        'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
        'claimed_at' => now()->subMinutes(5),
    ]);

    // Only the expired lease should be reclaimed and returned
    $res = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=default&limit=5')
        ->assertOk();

    expect($res->json('data'))->toHaveCount(1)
        ->and($res->json('data.0.cursor_id'))->toBe($expired->id)
        ->and($res->json('data.0.handle'))->toBe('expired-lease');

    // Fresh lease must remain untouched
    expect($fresh->fresh()->status)->toBe(OutreachBackfillCursor::STATUS_IN_PROGRESS);

    // Record failure with backoff
    $failRes = $this->withHeaders($headers)
        ->postJson("/crm/api/v2/outreach/backfill/{$expired->id}/fail", [
            'error' => 'Rate limited by LinkedIn',
        ])
        ->assertOk();

    expect($failRes->json('data.attempts'))->toBe(1)
        ->and($failRes->json('data.last_error'))->toBe('Rate limited by LinkedIn')
        ->and($failRes->json('data.status'))->toBe(OutreachBackfillCursor::STATUS_PENDING)
        ->and($failRes->json('data.next_retry_at'))->not->toBeNull();

    // Immediately claiming again must NOT return the backed-off cursor
    $blockedClaim = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=default&limit=5')
        ->assertOk();
    expect($blockedClaim->json('data'))->toBe([]);

    // After backoff elapses (5 minutes for attempt 1), cursor becomes claimable again
    Carbon::setTestNow(now()->addMinutes(6));
    $reclaimed = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=default&limit=5')
        ->assertOk();
    expect($reclaimed->json('data'))->toHaveCount(1)
        ->and($reclaimed->json('data.0.cursor_id'))->toBe($expired->id);
});

test('POST outreach/activities/sync with mode=backfill suppresses reply-triage jobs, applies sub-minute ordering, backdates Activity.created_at, and updates cursor', function () {
    Bus::fake([ProcessInboundOutreachReplyJob::class]);

    $user = bfApiUser(['current_team_id' => 13]);
    $headers = bfApiHeaders($user);

    $person = Person::create([
        'team_id' => 13,
        'first_name' => 'Numida',
        'last_name' => 'CTO',
        'linkedin' => 'https://www.linkedin.com/in/numida-cto',
    ]);
    $lead = Lead::create([
        'team_id' => 13,
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Numida CTO',
        'linkedin' => 'https://www.linkedin.com/in/numida-cto',
    ]);
    $campaign = LinkedinCampaign::create([
        'team_id' => 13,
        'name' => 'Enterprise AI',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
        ],
    ]);
    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 13,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/numida-cto',
        'normalized_handle' => 'numida-cto',
        'linkedin_url' => 'https://www.linkedin.com/in/numida-cto',
        'normalized_linkedin_slug' => 'numida-cto',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'current_step' => 1,
    ]);

    $cursor = OutreachBackfillCursor::create([
        'team_id' => 13,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'numida-cto',
        'priority' => OutreachBackfillCursor::PRIORITY_REPLIED,
        'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
        'claimed_at' => now()->subMinute(),
    ]);

    // Backfill pass 1 (reached_thread_start = false -> status returns to pending)
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'backfill',
            'backfill_cursor_id' => $cursor->id,
            'reached_thread_start' => false,
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'numida-cto',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/2-numida/',
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Hey, noticed Numida scaling credit ops across East Africa.',
                            'occurred_at' => '2026-11-20T14:15:00Z',
                            'timestamp_precision' => 'parsed',
                            'message_index' => 0,
                        ],
                        [
                            'direction' => 'inbound',
                            'body' => 'Yes! We are looking closely at automating underwriting.',
                            'occurred_at' => '2026-11-20T14:15:00Z',
                            'timestamp_precision' => 'parsed',
                            'sender_name' => 'Numida CTO',
                            'message_index' => 1,
                        ],
                        [
                            'direction' => 'inbound',
                            'body' => 'Looping in Chris and Brian on our engineering side.',
                            'occurred_at' => '2026-11-20T14:15:00Z',
                            'timestamp_precision' => 'parsed',
                            'sender_name' => 'Numida CTO',
                            'message_index' => 2,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    // mode=backfill MUST NOT dispatch reply triage jobs
    Bus::assertNotDispatched(ProcessInboundOutreachReplyJob::class);

    $activities = OutreachActivity::withoutGlobalScopes()
        ->where('lead_id', $lead->id)
        ->orderBy('occurred_at')
        ->orderBy('id')
        ->get();

    expect($activities)->toHaveCount(3);

    // Consecutive identical-minute messages get deterministic sub-minute ordering (+idx seconds)
    expect($activities[0]->occurred_at->toIso8601String())->toBe('2026-11-20T14:15:00+00:00')
        ->and($activities[1]->occurred_at->toIso8601String())->toBe('2026-11-20T14:15:01+00:00')
        ->and($activities[2]->occurred_at->toIso8601String())->toBe('2026-11-20T14:15:02+00:00');

    // Polymorphic Activity.created_at matches exact chronological occurred_at
    $timelineActivities = Activity::withoutGlobalScopes()
        ->where('timelineable_type', $lead->getMorphClass())
        ->where('timelineable_id', $lead->id)
        ->where('recordable_type', (new OutreachActivity)->getMorphClass())
        ->orderBy('created_at')
        ->get();

    expect($timelineActivities)->toHaveCount(3)
        ->and($timelineActivities[0]->created_at->toIso8601String())->toBe('2026-11-20T14:15:00+00:00')
        ->and($timelineActivities[1]->created_at->toIso8601String())->toBe('2026-11-20T14:15:01+00:00')
        ->and($timelineActivities[2]->created_at->toIso8601String())->toBe('2026-11-20T14:15:02+00:00');

    $cursor->refresh();
    expect($cursor->status)->toBe(OutreachBackfillCursor::STATUS_PENDING)
        ->and($cursor->claimed_at)->toBeNull()
        ->and($cursor->messages_synced_count)->toBe(3)
        ->and($cursor->oldest_synced_at->toIso8601String())->toBe('2026-11-20T14:15:00+00:00')
        ->and($cursor->newest_synced_at->toIso8601String())->toBe('2026-11-20T14:15:02+00:00')
        ->and($cursor->thread_url)->toBe('https://www.linkedin.com/messaging/thread/2-numida/')
        ->and($cursor->last_backfilled_at)->not->toBeNull();

    // Backfill pass 2 (reached_thread_start = true -> marks cursor complete)
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'backfill',
            'backfill_cursor_id' => $cursor->id,
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'numida-cto',
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Thanks for connecting!',
                            'occurred_at' => '2026-11-18T09:00:00Z',
                            'timestamp_precision' => 'exact',
                            'message_index' => 0,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    $cursor->refresh();
    expect($cursor->status)->toBe(OutreachBackfillCursor::STATUS_COMPLETE)
        ->and($cursor->messages_synced_count)->toBe(4)
        ->and($cursor->oldest_synced_at->toIso8601String())->toBe('2026-11-18T09:00:00+00:00')
        ->and($cursor->newest_synced_at->toIso8601String())->toBe('2026-11-20T14:15:02+00:00');

    // Live mode (default) on a brand-new inbound message DOES dispatch reply triage
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'live',
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'numida-cto',
                    'messages' => [
                        [
                            'direction' => 'inbound',
                            'body' => 'Can we jump on a call tomorrow at 3pm EAT?',
                            'occurred_at' => '2026-12-08T11:30:00Z',
                            'timestamp_precision' => 'exact',
                            'message_index' => 0,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    Bus::assertDispatched(ProcessInboundOutreachReplyJob::class, function (ProcessInboundOutreachReplyJob $job) use ($recipient): bool {
        return $job->recipientId === $recipient->id
            && str_contains($job->inboundText, 'jump on a call tomorrow');
    });
});

test('POST outreach/inbox/sync flips a complete backfill cursor to stale (priority 70) when newer activity arrives', function () {
    Bus::fake([ProcessInboundOutreachReplyJob::class]);

    $user = bfApiUser(['current_team_id' => 14]);
    $headers = bfApiHeaders($user);

    $person = Person::create([
        'team_id' => 14,
        'first_name' => 'Sam',
        'last_name' => 'Stale',
        'linkedin' => 'https://www.linkedin.com/in/sam-stale',
    ]);
    $lead = Lead::create([
        'team_id' => 14,
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Sam Stale',
        'linkedin' => 'https://www.linkedin.com/in/sam-stale',
    ]);
    $campaign = LinkedinCampaign::create([
        'team_id' => 14,
        'name' => 'Stale Test',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
        ],
    ]);
    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 14,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/sam-stale',
        'normalized_handle' => 'sam-stale',
        'linkedin_url' => 'https://www.linkedin.com/in/sam-stale',
        'normalized_linkedin_slug' => 'sam-stale',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'current_step' => 1,
    ]);

    $cursor = OutreachBackfillCursor::create([
        'team_id' => 14,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'sam-stale',
        'priority' => OutreachBackfillCursor::PRIORITY_REPLIED,
        'status' => OutreachBackfillCursor::STATUS_COMPLETE,
        'oldest_synced_at' => Carbon::parse('2026-12-01T10:00:00Z'),
        'newest_synced_at' => Carbon::parse('2026-12-05T10:00:00Z'),
    ]);

    // Older message should NOT flip cursor to stale
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'replies' => [
                [
                    'slug' => 'sam-stale',
                    'snippet' => 'Earlier message before newest_synced_at',
                    'replied_at' => '2026-12-04T09:00:00Z',
                    'timestamp_precision' => 'parsed',
                ],
            ],
        ])
        ->assertOk();

    expect($cursor->fresh()->status)->toBe(OutreachBackfillCursor::STATUS_COMPLETE)
        ->and($cursor->fresh()->priority)->toBe(OutreachBackfillCursor::PRIORITY_REPLIED);

    // Newer manual message MUST flip cursor to stale with priority 70
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'replies' => [
                [
                    'slug' => 'sam-stale',
                    'snippet' => 'Here is my teammate email: chris@numidatech.com',
                    'replied_at' => '2026-12-08T11:00:00Z',
                    'timestamp_precision' => 'parsed',
                ],
            ],
        ])
        ->assertOk();

    $cursor->refresh();
    expect($cursor->status)->toBe(OutreachBackfillCursor::STATUS_STALE)
        ->and($cursor->priority)->toBe(OutreachBackfillCursor::PRIORITY_STALE_INBOX);

    // Stale cursor is now immediately claimable via GET backfill/next
    $claimed = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=default&limit=5')
        ->assertOk();
    expect($claimed->json('data'))->toHaveCount(1)
        ->and($claimed->json('data.0.cursor_id'))->toBe($cursor->id);
});

test('LeadShow Deep Sync Thread button creates or bumps cursor to priority 100 pending', function () {
    config()->set('laravel-crm.teams', false);

    $user = bfApiUser();
    $this->actingAs($user);

    Gate::before(fn () => true);

    $lead = Lead::create([
        'lead_status_id' => 1,
        'title' => 'Deep Sync Lead',
        'linkedin' => 'https://www.linkedin.com/in/deep-sync-lead',
    ]);

    // Existing complete cursor at priority 40
    $existing = OutreachBackfillCursor::create([
        'team_id' => null,
        'lead_id' => $lead->id,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'deep-sync-lead',
        'priority' => OutreachBackfillCursor::PRIORITY_CONTACTED,
        'status' => OutreachBackfillCursor::STATUS_COMPLETE,
    ]);

    Livewire::test(LeadShow::class, ['lead' => $lead])
        ->assertSee('Deep Sync Thread')
        ->call('requestDeepSync')
        ->assertHasNoErrors();

    $existing->refresh();
    expect($existing->priority)->toBe(OutreachBackfillCursor::PRIORITY_MANUAL_REQUEST)
        ->and($existing->status)->toBe(OutreachBackfillCursor::STATUS_PENDING);
});

test('POST outreach/activities/sync accepts empty messages in backfill mode to mark empty threads complete and still rejects empty messages in live mode', function () {
    $user = bfApiUser(['current_team_id' => 17]);
    $headers = bfApiHeaders($user);

    $lead = Lead::create([
        'team_id' => 17,
        'lead_status_id' => 1,
        'title' => 'Empty IG Thread',
        'instagram' => 'https://www.instagram.com/empty.ig.clinic/',
    ]);

    $cursor = OutreachBackfillCursor::create([
        'team_id' => 17,
        'lead_id' => $lead->id,
        'platform' => 'instagram',
        'account_key' => 'techfusion_automata',
        'normalized_handle' => 'empty.ig.clinic',
        'priority' => OutreachBackfillCursor::PRIORITY_CONTACTED,
        'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
        'claimed_at' => now()->subMinute(),
    ]);

    // Empty conversation messages in backfill mode with reached_thread_start=true completes the cursor cleanly
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'instagram',
            'account_key' => 'techfusion_automata',
            'mode' => 'backfill',
            'backfill_cursor_id' => $cursor->id,
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'platform' => 'instagram',
                    'account_key' => 'techfusion_automata',
                    'handle' => 'empty.ig.clinic',
                    'backfill_cursor_id' => $cursor->id,
                    'reached_thread_start' => true,
                    'messages' => [],
                ],
            ],
        ])
        ->assertOk();

    $cursor->refresh();
    expect($cursor->status)->toBe(OutreachBackfillCursor::STATUS_COMPLETE)
        ->and($cursor->claimed_at)->toBeNull()
        ->and($cursor->last_backfilled_at)->not->toBeNull();

    // Omitted conversations with backfill_cursor_id + reached_thread_start=true also completes cursor cleanly
    $cursorTwo = OutreachBackfillCursor::create([
        'team_id' => 17,
        'lead_id' => null,
        'platform' => 'instagram',
        'account_key' => 'techfusion_automata',
        'normalized_handle' => 'unmatched.ig.clinic',
        'priority' => OutreachBackfillCursor::PRIORITY_INBOX_DISCOVERED,
        'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
        'claimed_at' => now()->subMinute(),
    ]);

    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'instagram',
            'account_key' => 'techfusion_automata',
            'mode' => 'backfill',
            'backfill_cursor_id' => $cursorTwo->id,
            'reached_thread_start' => true,
        ])
        ->assertOk();

    $cursorTwo->refresh();
    expect($cursorTwo->status)->toBe(OutreachBackfillCursor::STATUS_COMPLETE)
        ->and($cursorTwo->claimed_at)->toBeNull();

    // Live mode still requires at least 1 message
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'instagram',
            'account_key' => 'techfusion_automata',
            'mode' => 'live',
            'conversations' => [
                [
                    'handle' => 'empty.ig.clinic',
                    'messages' => [],
                ],
            ],
        ])
        ->assertUnprocessable();
});

test('POST outreach/backfill/seed isolates leads enrolled in other account_key campaigns, claimNext returns person_name and prioritizes attempts=0, and backfill sync does not link foreign account recipients', function () {
    $user = bfApiUser(['current_team_id' => 18]);
    $headers = bfApiHeaders($user);

    $defaultCampaign = LinkedinCampaign::create([
        'team_id' => 18,
        'name' => 'Dubstrata Default',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_PAUSED,
    ]);
    $tfCampaign = LinkedinCampaign::create([
        'team_id' => 18,
        'name' => 'Techfusion LinkedIn',
        'platform' => 'linkedin',
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $foreignPerson = Person::create(['team_id' => 18, 'first_name' => 'Siddharth', 'last_name' => 'Jain']);
    $foreignLead = Lead::create([
        'team_id' => 18,
        'person_id' => $foreignPerson->id,
        'lead_status_id' => 1,
        'title' => 'Siddharth Jain',
        'linkedin' => 'https://www.linkedin.com/in/siddharthjainmarkets',
    ]);
    $foreignRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 18,
        'linkedin_campaign_id' => $defaultCampaign->id,
        'lead_id' => $foreignLead->id,
        'person_id' => $foreignPerson->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/siddharthjainmarkets',
        'normalized_handle' => 'siddharthjainmarkets',
        'linkedin_url' => 'https://www.linkedin.com/in/siddharthjainmarkets',
        'normalized_linkedin_slug' => 'siddharthjainmarkets',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'current_step' => 1,
    ]);

    $tfPerson = Person::create(['team_id' => 18, 'first_name' => 'Tibor', 'last_name' => 'Komoroczy']);
    $tfLead = Lead::create([
        'team_id' => 18,
        'person_id' => $tfPerson->id,
        'lead_status_id' => 1,
        'title' => 'Tibor Komoroczy',
        'linkedin' => 'https://www.linkedin.com/in/tibor-komoroczy-tkinc',
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 18,
        'linkedin_campaign_id' => $tfCampaign->id,
        'lead_id' => $tfLead->id,
        'person_id' => $tfPerson->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/tibor-komoroczy-tkinc',
        'normalized_handle' => 'tibor-komoroczy-tkinc',
        'linkedin_url' => 'https://www.linkedin.com/in/tibor-komoroczy-tkinc',
        'normalized_linkedin_slug' => 'tibor-komoroczy-tkinc',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 1,
    ]);

    $seedRes = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/backfill/seed', [
            'platform' => 'linkedin',
            'account_key' => 'techfusion_automata',
        ])
        ->assertOk();

    expect($seedRes->json('data.seeded'))->toBe(1);
    expect(
        OutreachBackfillCursor::withoutGlobalScopes()
            ->where('team_id', 18)
            ->where('account_key', 'techfusion_automata')
            ->where('normalized_handle', 'siddharthjainmarkets')
            ->exists()
    )->toBeFalse();

    // Also add a failed retry cursor at same priority; fresh attempts=0 cursor must claim first
    OutreachBackfillCursor::create([
        'team_id' => 18,
        'platform' => 'linkedin',
        'account_key' => 'techfusion_automata',
        'normalized_handle' => 'retried-lead',
        'priority' => OutreachBackfillCursor::PRIORITY_CONTACTED,
        'status' => OutreachBackfillCursor::STATUS_PENDING,
        'attempts' => 2,
        'next_retry_at' => now()->subMinute(),
    ]);

    $claimRes = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=techfusion_automata&limit=1')
        ->assertOk();

    expect($claimRes->json('data'))->toHaveCount(1)
        ->and($claimRes->json('data.0.handle'))->toBe('tibor-komoroczy-tkinc')
        ->and($claimRes->json('data.0.person_name'))->toBe('Tibor Komoroczy');

    // Backfill sync under techfusion_automata must not link foreignRecipient from defaultCampaign
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'techfusion_automata',
            'mode' => 'backfill',
            'conversations' => [
                [
                    'platform' => 'linkedin',
                    'account_key' => 'techfusion_automata',
                    'handle' => 'siddharthjainmarkets',
                    'messages' => [
                        [
                            'direction' => 'inbound',
                            'body' => 'Reading the papers now.',
                            'occurred_at' => '2026-12-08T10:00:00Z',
                            'timestamp_precision' => 'exact',
                            'sender_name' => 'Siddharth Jain',
                            'message_index' => 0,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    $syncedActivity = OutreachActivity::withoutGlobalScopes()
        ->where('team_id', 18)
        ->where('lead_id', $foreignLead->id)
        ->first();

    expect($syncedActivity)->not->toBeNull()
        ->and($syncedActivity->linkedin_campaign_recipient_id)->toBeNull()
        ->and($syncedActivity->linkedin_campaign_id)->toBeNull();
    expect($foreignRecipient->messages()->count())->toBe(0);
});

test('OutreachBackfillService::claimNext reclaims stale leases outside the transaction and retries deadlocks up to 3 attempts', function () {
    $stale = OutreachBackfillCursor::create([
        'team_id' => 18,
        'platform' => 'linkedin',
        'account_key' => 'techfusion_automata',
        'normalized_handle' => 'stale-deadlock-lead',
        'priority' => OutreachBackfillCursor::PRIORITY_CONTACTED,
        'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
        'claimed_at' => now()->subMinutes(20),
    ]);

    $manager = Mockery::mock(DatabaseManager::class, [app(), app('db.factory')])->makePartial();
    $manager->shouldReceive('transaction')
        ->once()
        ->withArgs(fn ($callback, int $attempts = 1): bool => is_callable($callback) && $attempts === 3)
        ->andReturnUsing(fn (callable $callback) => $callback());
    DB::swap($manager);

    $claimed = app(OutreachBackfillService::class)
        ->claimNext(18, 'linkedin', 'techfusion_automata', 1);

    expect($claimed)->toHaveCount(1)
        ->and($claimed->first()->id)->toBe($stale->id)
        ->and($claimed->first()->status)->toBe(OutreachBackfillCursor::STATUS_IN_PROGRESS);
});

test('POST outreach/activities/sync in backfill mode without backfill_cursor_id does not create orphan cursors for unmatched handles', function () {
    $user = bfApiUser(['current_team_id' => 19]);
    $headers = bfApiHeaders($user);

    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'techfusion_automata',
            'mode' => 'backfill',
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'platform' => 'linkedin',
                    'account_key' => 'techfusion_automata',
                    'handle' => 'acoaaaswbakbeatlywdd8xrnnxzcngevb0ila9k',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/new/?recipientUrns=List%28ACoAAASwBakB%29',
                    'reached_thread_start' => true,
                    'messages' => [],
                ],
            ],
        ])
        ->assertOk();

    expect(OutreachBackfillCursor::withoutGlobalScopes()
        ->where('team_id', 19)
        ->where('normalized_handle', 'acoaaaswbakbeatlywdd8xrnnxzcngevb0ila9k')
        ->exists())->toBeFalse();
});

test('mode=backfill marks active recipient replied on post-outreach inbound reply, prevents duplicate team_id cursors when teams=false, and prioritizes pending cursor on active outbound inbox sync', function () {
    config()->set('laravel-crm.teams', false);
    Bus::fake([ProcessInboundOutreachReplyJob::class]);

    $user = bfApiUser(['current_team_id' => 4]);
    $headers = bfApiHeaders($user);

    $person = Person::create([
        'team_id' => 4,
        'first_name' => 'Benedict',
        'last_name' => 'Nyambu',
        'linkedin' => 'https://www.linkedin.com/in/benedict-nyambu-',
    ]);
    $lead = Lead::create([
        'team_id' => 4,
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Truckiah - Ops',
        'linkedin' => 'https://www.linkedin.com/in/benedict-nyambu-',
    ]);
    $campaign = LinkedinCampaign::create([
        'team_id' => null,
        'name' => 'Techfusion Ops',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'DM 1'],
            ['step' => 3, 'action' => 'follow_up', 'delay_hours' => 72, 'body' => 'DM 2'],
            ['step' => 4, 'action' => 'follow_up', 'delay_hours' => 96, 'body' => 'DM 3'],
        ],
    ]);
    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => null,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/benedict-nyambu-',
        'normalized_handle' => 'benedict-nyambu-',
        'linkedin_url' => 'https://www.linkedin.com/in/benedict-nyambu-',
        'normalized_linkedin_slug' => 'benedict-nyambu-',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 3,
        'connect_sent_at' => Carbon::parse('2026-12-05T10:00:00Z'),
        'connected_at' => Carbon::parse('2026-12-06T10:00:00Z'),
        'last_dm_sent_at' => Carbon::parse('2026-12-07T10:00:00Z'),
        'next_action_at' => Carbon::parse('2026-12-12T10:00:00Z'),
    ]);

    $cursor = OutreachBackfillCursor::create([
        'team_id' => null,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'benedict-nyambu-',
        'priority' => OutreachBackfillCursor::PRIORITY_CONTACTED,
        'status' => OutreachBackfillCursor::STATUS_PENDING,
    ]);

    // 1. Manual outbound reply synced via inbox/sync prioritizes the pending cursor to priority 70
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'outbound' => [
                [
                    'slug' => 'benedict-nyambu-',
                    'snippet' => 'So when you said you are not the target market, do you mean no customers?',
                    'sent_at' => '2026-12-08T09:00:00Z',
                    'timestamp_precision' => 'parsed',
                ],
            ],
        ])
        ->assertOk();

    $cursor->refresh();
    expect($cursor->status)->toBe(OutreachBackfillCursor::STATUS_PENDING)
        ->and($cursor->priority)->toBe(OutreachBackfillCursor::PRIORITY_STALE_INBOX);

    // 2. Claiming backfill returns cursor 1 and mode=backfill marks recipient replied without creating a duplicate cursor
    $claimed = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=default&limit=1')
        ->assertOk();
    expect($claimed->json('data.0.cursor_id'))->toBe($cursor->id);

    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'backfill',
            'backfill_cursor_id' => $cursor->id,
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'benedict-nyambu-',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/benedict/',
                    'messages' => [
                        [
                            'direction' => 'inbound',
                            'body' => 'Actually I am not the target market, headed into farming.',
                            'occurred_at' => '2026-12-08T08:30:00Z',
                            'timestamp_precision' => 'parsed',
                            'sender_name' => 'Benedict Nyambu',
                            'message_index' => 0,
                        ],
                        [
                            'direction' => 'outbound',
                            'body' => 'So when you said you are not the target market, do you mean no customers?',
                            'occurred_at' => '2026-12-08T09:00:00Z',
                            'timestamp_precision' => 'parsed',
                            'message_index' => 1,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    // Still suppresses reply-triage jobs during backfill, but stops automated outreach!
    Bus::assertNotDispatched(ProcessInboundOutreachReplyJob::class);

    $recipient->refresh();
    $campaign->refresh();
    $cursor->refresh();

    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
        ->and($recipient->next_action_at)->toBeNull()
        ->and($recipient->replied_at?->toIso8601String())->toBe('2026-12-08T08:30:00+00:00')
        ->and((int) $campaign->replied_count)->toBe(1)
        ->and($cursor->status)->toBe(OutreachBackfillCursor::STATUS_COMPLETE)
        ->and(OutreachBackfillCursor::withoutGlobalScopes()->where('normalized_handle', 'benedict-nyambu-')->count())->toBe(1);
});

test('GET outreach/backfill/next expands account_key=all and aliases across all account buckets and sync preserves concrete account_key', function () {
    Bus::fake([ProcessInboundOutreachReplyJob::class]);

    $user = bfApiUser(['current_team_id' => 14]);
    $headers = bfApiHeaders($user);

    $campaign = LinkedinCampaign::create([
        'team_id' => 14,
        'name' => 'Techfusion LinkedIn',
        'platform' => 'linkedin',
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
        ],
    ]);

    $lead = Lead::create([
        'team_id' => 14,
        'lead_status_id' => 1,
        'title' => 'Techfusion Prospect',
        'linkedin' => 'https://www.linkedin.com/in/techfusion-prospect',
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 14,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/techfusion-prospect',
        'normalized_handle' => 'techfusion-prospect',
        'linkedin_url' => 'https://www.linkedin.com/in/techfusion-prospect',
        'normalized_linkedin_slug' => 'techfusion-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 1,
    ]);

    $defaultCursor = OutreachBackfillCursor::create([
        'team_id' => 14,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'default-stale-cursor',
        'priority' => OutreachBackfillCursor::PRIORITY_CONTACTED,
        'status' => OutreachBackfillCursor::STATUS_IN_PROGRESS,
        'claimed_at' => now()->subMinutes(20),
    ]);

    $tfCursor = OutreachBackfillCursor::create([
        'team_id' => 14,
        'lead_id' => $lead->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'platform' => 'linkedin',
        'account_key' => 'techfusion_automata',
        'normalized_handle' => 'techfusion-prospect',
        'priority' => OutreachBackfillCursor::PRIORITY_REPLIED,
        'status' => OutreachBackfillCursor::STATUS_PENDING,
    ]);

    // Alias 'techfusion' should claim 'techfusion_automata'
    $aliasRes = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=techfusion&limit=1')
        ->assertOk();
    expect($aliasRes->json('data'))->toHaveCount(1)
        ->and($aliasRes->json('data.0.cursor_id'))->toBe($tfCursor->id)
        ->and($aliasRes->json('data.0.account_key'))->toBe('techfusion_automata');

    // Wildcard 'all' should reclaim stale 'default' cursor across buckets
    $allRes = $this->withHeaders($headers)
        ->getJson('/crm/api/v2/outreach/backfill/next?platform=linkedin&account_key=all&limit=5')
        ->assertOk();
    expect($allRes->json('data'))->toHaveCount(1)
        ->and($allRes->json('data.0.cursor_id'))->toBe($defaultCursor->id);

    // Syncing with account_key=all must match the recipient and never store account_key='all'
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'all',
            'mode' => 'backfill',
            'backfill_cursor_id' => $tfCursor->id,
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'handle' => 'techfusion-prospect',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/tf-1/',
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Following up on our workflow audit.',
                            'occurred_at' => '2026-12-08T10:00:00Z',
                            'timestamp_precision' => 'parsed',
                            'message_index' => 0,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    $tfCursor->refresh();
    $activity = OutreachActivity::withoutGlobalScopes()
        ->where('lead_id', $lead->id)
        ->first();

    expect($tfCursor->status)->toBe(OutreachBackfillCursor::STATUS_COMPLETE)
        ->and($tfCursor->account_key)->toBe('techfusion_automata')
        ->and($activity)->not->toBeNull()
        ->and($activity?->account_key)->toBe('techfusion_automata');
});

test('POST outreach/backfill/seed excludes un-connected fallen_off/disqualified leads and does not promote unaccepted connect_sent leads to contacted priority', function () {
    $user = bfApiUser(['current_team_id' => 21]);
    $headers = bfApiHeaders($user);

    $pipeline = Pipeline::create([
        'team_id' => 21,
        'name' => 'Outbound',
        'model' => Lead::class,
    ]);
    $connReqStage = PipelineStage::create([
        'team_id' => 21,
        'pipeline_id' => $pipeline->id,
        'name' => 'Connection Request Sent',
        'order' => 2,
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 21,
        'name' => 'LinkedIn Outreach',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'message_template' => 'DM'],
        ],
    ]);

    // 1. Fallen off lead with connect_sent_at only (never connected) -> MUST NOT be seeded
    $fallenLead = Lead::create([
        'team_id' => 21,
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $connReqStage->id,
        'title' => 'Fallen Off Unconnected',
        'linkedin' => 'https://www.linkedin.com/in/fallen-unconnected',
        'relay_status' => 'fallen_off',
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 21,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $fallenLead->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/fallen-unconnected',
        'normalized_handle' => 'fallen-unconnected',
        'linkedin_url' => 'https://www.linkedin.com/in/fallen-unconnected',
        'normalized_linkedin_slug' => 'fallen-unconnected',
        'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
        'last_error_code' => 'fallen_off',
        'connect_sent_at' => now()->subDays(10),
        'connected_at' => null,
        'current_step' => 1,
    ]);

    // 2. Fallen off lead WITH prior DM/connection -> STILL seeded so historical thread can backfill
    $fallenConnectedLead = Lead::create([
        'team_id' => 21,
        'lead_status_id' => 1,
        'title' => 'Fallen Off Connected',
        'linkedin' => 'https://www.linkedin.com/in/fallen-connected',
        'relay_status' => 'fallen_off',
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 21,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $fallenConnectedLead->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/fallen-connected',
        'normalized_handle' => 'fallen-connected',
        'linkedin_url' => 'https://www.linkedin.com/in/fallen-connected',
        'normalized_linkedin_slug' => 'fallen-connected',
        'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
        'last_error_code' => 'fallen_off',
        'connect_sent_at' => now()->subDays(10),
        'connected_at' => now()->subDays(9),
        'last_dm_sent_at' => now()->subDays(8),
        'current_step' => 2,
    ]);

    // 3. Active connect_sent (not yet accepted) -> seeded at priority 20 (INBOX_DISCOVERED), NOT 40
    $pendingInviteLead = Lead::create([
        'team_id' => 21,
        'lead_status_id' => 1,
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $connReqStage->id,
        'title' => 'Pending Invite Lead',
        'linkedin' => 'https://www.linkedin.com/in/pending-invite-lead',
        'relay_status' => 'active',
    ]);
    $pendingRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 21,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $pendingInviteLead->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/pending-invite-lead',
        'normalized_handle' => 'pending-invite-lead',
        'linkedin_url' => 'https://www.linkedin.com/in/pending-invite-lead',
        'normalized_linkedin_slug' => 'pending-invite-lead',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'connect_sent_at' => now()->subDay(),
        'connected_at' => null,
        'current_step' => 1,
    ]);

    $seedRes = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/backfill/seed', [
            'platform' => 'linkedin',
            'account_key' => 'default',
        ])
        ->assertOk();

    expect($seedRes->json('data.seeded'))->toBe(2)
        ->and(OutreachBackfillCursor::withoutGlobalScopes()->where('normalized_handle', 'fallen-unconnected')->exists())->toBeFalse();

    $pendingCursor = OutreachBackfillCursor::withoutGlobalScopes()->where('normalized_handle', 'pending-invite-lead')->first();
    expect($pendingCursor)->not->toBeNull()
        ->and($pendingCursor->priority)->toBe(OutreachBackfillCursor::PRIORITY_INBOX_DISCOVERED);

    // When pendingRecipient accepts via inbox sync, cursor priority promotes to PRIORITY_CONTACTED (40)
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'accepted_slugs' => ['pending-invite-lead'],
        ])
        ->assertOk();

    expect($pendingCursor->fresh()->priority)->toBe(OutreachBackfillCursor::PRIORITY_CONTACTED);

    // When an unstarted queued lead falls off, LeadObserver prunes its pending unstarted cursor
    $prunedLead = Lead::create([
        'team_id' => 21,
        'lead_status_id' => 1,
        'title' => 'Will Fall Off',
        'linkedin' => 'https://www.linkedin.com/in/will-fall-off',
        'relay_status' => 'active',
    ]);
    OutreachBackfillCursor::create([
        'team_id' => 21,
        'lead_id' => $prunedLead->id,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'will-fall-off',
        'priority' => OutreachBackfillCursor::PRIORITY_INBOX_DISCOVERED,
        'status' => OutreachBackfillCursor::STATUS_PENDING,
    ]);

    $prunedLead->update(['relay_status' => 'fallen_off']);
    expect(OutreachBackfillCursor::withoutGlobalScopes()->where('lead_id', $prunedLead->id)->exists())->toBeFalse();
});

test('ChannelConnectorService::enqueueSocialSync re-queues complete and failed cursors with next_retry_at and reset attempts', function () {
    $complete = OutreachBackfillCursor::create([
        'team_id' => null,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'complete-lead',
        'status' => OutreachBackfillCursor::STATUS_COMPLETE,
        'attempts' => 1,
    ]);
    $failed = OutreachBackfillCursor::create([
        'team_id' => null,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'failed-lead',
        'status' => OutreachBackfillCursor::STATUS_FAILED,
        'attempts' => 5,
        'last_error' => 'Timeout',
    ]);

    $social = SocialAccountHealth::create([
        'platform' => 'linkedin',
        'account_key' => 'default',
        'score' => 95,
        'status' => 'healthy',
    ]);

    $res = app(ChannelConnectorService::class)->enqueueSocialSync($social);

    expect($res['ok'])->toBeTrue()
        ->and($res['queued'])->toBe(2)
        ->and($complete->fresh()->status)->toBe(OutreachBackfillCursor::STATUS_PENDING)
        ->and($complete->fresh()->attempts)->toBe(0)
        ->and($failed->fresh()->status)->toBe(OutreachBackfillCursor::STATUS_PENDING)
        ->and($failed->fresh()->attempts)->toBe(0)
        ->and($failed->fresh()->last_error)->toBeNull()
        ->and($failed->fresh()->next_retry_at)->not->toBeNull();
});

test('backfill does not label estimated messages with now() and upgrades them when parsed timestamps arrive', function () {
    Bus::fake([ProcessInboundOutreachReplyJob::class]);

    $user = bfApiUser(['current_team_id' => 14]);
    $headers = bfApiHeaders($user);

    $person = Person::create([
        'team_id' => 14,
        'first_name' => 'Hist',
        'last_name' => 'Anchor',
        'linkedin' => 'https://www.linkedin.com/in/hist-anchor',
    ]);
    $lead = Lead::create([
        'team_id' => 14,
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Hist Anchor',
        'linkedin' => 'https://www.linkedin.com/in/hist-anchor',
    ]);
    $campaign = LinkedinCampaign::create([
        'team_id' => 14,
        'name' => 'Hist Anchor Campaign',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
        ],
    ]);
    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 14,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/hist-anchor',
        'normalized_handle' => 'hist-anchor',
        'linkedin_url' => 'https://www.linkedin.com/in/hist-anchor',
        'normalized_linkedin_slug' => 'hist-anchor',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
        'connect_sent_at' => Carbon::parse('2026-11-18T09:00:00Z'),
        'connected_at' => Carbon::parse('2026-11-19T10:00:00Z'),
        'last_dm_sent_at' => Carbon::parse('2026-11-20T11:00:00Z'),
    ]);

    $cursor = OutreachBackfillCursor::create([
        'team_id' => 14,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'hist-anchor',
        'status' => OutreachBackfillCursor::STATUS_PENDING,
    ]);

    // First backfill has estimated timestamp (e.g. scraper fell back to now()) + non-canonical /messaging/thread/new/ URL
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'backfill',
            'backfill_cursor_id' => $cursor->id,
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'hist-anchor',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/new/?recipientUrns=List%28ACoAA1234567890%29',
                    'reached_thread_start' => true,
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Historical outbound DM from November.',
                            'occurred_at' => now()->toIso8601String(),
                            'timestamp_precision' => 'estimated',
                            'message_index' => 0,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    $activity = OutreachActivity::withoutGlobalScopes()
        ->where('linkedin_campaign_recipient_id', $recipient->id)
        ->firstOrFail();

    expect($activity->occurred_at->toIso8601String())->toBe('2026-11-20T11:00:00+00:00')
        ->and($activity->thread_url)->toBeNull()
        ->and($cursor->fresh()->thread_url)->toBeNull()
        ->and($cursor->fresh()->oldest_synced_at)->toBeNull()
        ->and($cursor->fresh()->newest_synced_at)->toBeNull();

    // Second backfill with parsed timestamp + canonical thread_url upgrades occurred_at and stores thread_url
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'backfill',
            'backfill_cursor_id' => $cursor->id,
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'hist-anchor',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/2-canonical-hist-anchor/',
                    'reached_thread_start' => true,
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Historical outbound DM from November.',
                            'occurred_at' => '2026-11-20T11:05:00Z',
                            'timestamp_precision' => 'parsed',
                            'message_index' => 0,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    expect($activity->fresh()->occurred_at->toIso8601String())->toBe('2026-11-20T11:05:00+00:00')
        ->and($activity->fresh()->thread_url)->toBe('https://www.linkedin.com/messaging/thread/2-canonical-hist-anchor/')
        ->and($cursor->fresh()->thread_url)->toBe('https://www.linkedin.com/messaging/thread/2-canonical-hist-anchor/')
        ->and($cursor->fresh()->oldest_synced_at->toIso8601String())->toBe('2026-11-20T11:05:00+00:00');
});

test('OutreachBackfillService::markSynced prevents colliding thread_url across different handles and toClaimArray hides non-canonical URLs', function () {
    $cursorA = OutreachBackfillCursor::create([
        'team_id' => null,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'person-a',
        'thread_url' => 'https://www.linkedin.com/messaging/thread/2-shared-thread/',
        'status' => OutreachBackfillCursor::STATUS_COMPLETE,
    ]);
    $cursorB = OutreachBackfillCursor::create([
        'team_id' => null,
        'platform' => 'linkedin',
        'account_key' => 'default',
        'normalized_handle' => 'person-b',
        'thread_url' => 'https://www.linkedin.com/in/person-b/',
        'status' => OutreachBackfillCursor::STATUS_PENDING,
    ]);

    expect($cursorB->toClaimArray()['thread_url'])->toBeNull();

    app(OutreachBackfillService::class)->markSynced(
        null,
        'linkedin',
        'default',
        'person-b',
        $cursorB->id,
        Carbon::parse('2026-11-25T10:00:00Z'),
        Carbon::parse('2026-11-25T10:00:00Z'),
        1,
        true,
        ['thread_url' => 'https://www.linkedin.com/messaging/thread/2-shared-thread/']
    );

    expect($cursorB->fresh()->thread_url)->toBeNull();
});

test('LinkedIn Sales Navigator inbox thread URLs and lead URLs are accepted for backfill and response tracking', function () {
    expect(OutreachBackfillCursor::isValidThreadUrl('linkedin', 'https://www.linkedin.com/sales/inbox/2-sales-thread-abc123/'))->toBeTrue()
        ->and(OutreachBackfillCursor::isValidThreadUrl('linkedin', 'https://www.linkedin.com/sales/inbox/'))->toBeFalse()
        ->and(OutreachBackfillCursor::isValidThreadUrl('linkedin', 'https://www.linkedin.com/sales/inbox/compose'))->toBeFalse()
        ->and(LinkedinCampaignRecipient::normalizeLinkedinUrl('https://www.linkedin.com/sales/lead/ACwAAAB12345,NAME_SEARCH,xyz'))->toBe('acwaaab12345')
        ->and(LinkedinCampaignRecipient::normalizeLinkedinUrl('/sales/people/ACwAAAB67890,OUT_OF_NETWORK,abc'))->toBe('acwaaab67890');

    Bus::fake([ProcessInboundOutreachReplyJob::class]);

    $user = bfApiUser(['current_team_id' => 11]);
    $headers = bfApiHeaders($user);

    $person = Person::create(['team_id' => 11, 'first_name' => 'Elena', 'last_name' => 'Vance']);
    $lead = Lead::create([
        'team_id' => 11,
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Elena Vance',
        'linkedin' => 'https://www.linkedin.com/in/elena-vance',
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 11,
        'name' => 'Sales Nav Tracking',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 11,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/elena-vance',
        'normalized_handle' => 'elena-vance',
        'linkedin_url' => 'https://www.linkedin.com/in/elena-vance',
        'normalized_linkedin_slug' => 'elena-vance',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'connect_sent_at' => Carbon::parse('2026-12-07T08:00:00Z'),
        'current_step' => 1,
    ]);

    $salesThreadUrl = 'https://www.linkedin.com/sales/inbox/2-sales-nav-elena-001/';

    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'backfill',
            'reached_thread_start' => true,
            'conversations' => [
                [
                    'handle' => 'elena-vance',
                    'person_name' => 'Elena Vance',
                    'thread_url' => $salesThreadUrl,
                    'reached_thread_start' => true,
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Saw your post on Sales Navigator — quick question.',
                            'occurred_at' => '2026-12-07T09:00:00Z',
                            'timestamp_precision' => 'parsed',
                            'message_index' => 0,
                        ],
                        [
                            'direction' => 'inbound',
                            'body' => 'Sure, happy to chat Thursday afternoon.',
                            'occurred_at' => '2026-12-07T14:30:00Z',
                            'timestamp_precision' => 'parsed',
                            'message_index' => 1,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    $cursor = OutreachBackfillCursor::withoutGlobalScopes()
        ->where('normalized_handle', 'elena-vance')
        ->firstOrFail();

    expect($cursor->thread_url)->toBe($salesThreadUrl)
        ->and($cursor->toClaimArray()['thread_url'])->toBe($salesThreadUrl)
        ->and($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED);

    Bus::assertNotDispatched(ProcessInboundOutreachReplyJob::class);

    // Live sync of a new Sales Navigator reply dispatches inbound reply triage
    $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'default',
            'mode' => 'live',
            'conversations' => [
                [
                    'handle' => 'elena-vance',
                    'person_name' => 'Elena Vance',
                    'thread_url' => $salesThreadUrl,
                    'messages' => [
                        [
                            'direction' => 'inbound',
                            'body' => 'Does 3pm UTC work for a quick call?',
                            'occurred_at' => '2026-12-08T11:55:00Z',
                            'timestamp_precision' => 'exact',
                            'message_index' => 2,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk();

    Bus::assertDispatched(ProcessInboundOutreachReplyJob::class);
});

test('OutreachBackfillService::seed skips synthetic name: and thread: placeholder handles', function () {
    $campaign = LinkedinCampaign::create([
        'team_id' => 11,
        'name' => 'Backfill Guard Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi'],
        ],
    ]);

    $lead = Lead::create([
        'team_id' => 11,
        'lead_status_id' => 1,
        'title' => 'Synthetic Placeholder Lead',
        'linkedin' => 'name:akshay-rana',
    ]);

    LinkedinCampaignRecipient::create([
        'team_id' => 11,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'name:akshay-rana',
        'profile_url' => 'name:akshay-rana',
        'normalized_linkedin_slug' => 'akshay-rana',
        'normalized_handle' => 'akshay-rana',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'connected_at' => now()->subDay(),
    ]);

    $summary = app(OutreachBackfillService::class)->seed(11, 'linkedin', 'techfusion_automata');

    expect($summary['seeded'])->toBe(0)
        ->and(OutreachBackfillCursor::withoutGlobalScopes()->where('team_id', 11)->count())->toBe(0);
});
