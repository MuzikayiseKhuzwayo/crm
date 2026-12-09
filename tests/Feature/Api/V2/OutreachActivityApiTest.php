<?php

use Carbon\Carbon;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Activities\ActivityFeed;
use VentureDrake\LaravelCrm\Livewire\OutreachActivities\OutreachActivityItem;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function oaApiUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Outreach Activity Rep',
        'email' => 'oa-api-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ], $attributes));
}

function oaApiHeaders(User $user): array
{
    $token = $user->createToken('outreach-worker')->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-04 10:00:00', 'UTC'));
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

test('POST outreach/activities/sync ingests full thread transcript, upgrades truncated snippets, and deduplicates idempotently', function () {
    $user = oaApiUser(['current_team_id' => 7]);
    $person = Person::create([
        'team_id' => 7,
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'linkedin' => 'https://www.linkedin.com/in/jane-doe',
    ]);
    $lead = Lead::create([
        'team_id' => 7,
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'title' => 'Jane Doe - Enterprise Deal',
        'linkedin' => 'https://www.linkedin.com/in/jane-doe',
    ]);
    $campaign = LinkedinCampaign::create([
        'team_id' => 7,
        'name' => 'Q4 Enterprise',
        'platform' => 'linkedin',
        'account_key' => 'main',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 24, 'message_template' => 'Follow up'],
        ],
    ]);
    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 7,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/jane-doe',
        'normalized_handle' => 'jane-doe',
        'linkedin_url' => 'https://www.linkedin.com/in/jane-doe',
        'normalized_linkedin_slug' => 'jane-doe',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'current_step' => 2,
    ]);

    // Seed a truncated inbox_sync snippet first
    $this->withHeaders(oaApiHeaders($user))
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'account_key' => 'main',
            'replies' => [
                [
                    'slug' => 'jane-doe',
                    'snippet' => 'Sounds great! Let us schedule a call next Tuesday',
                    'replied_at' => '2026-12-03T15:00:00Z',
                    'timestamp_precision' => 'estimated',
                ],
            ],
        ])
        ->assertOk();

    // Now sync full thread transcript with richer body + exact timestamps
    $syncResponse = $this->withHeaders(oaApiHeaders($user))
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'main',
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'jane-doe',
                    'thread_url' => 'https://www.linkedin.com/messaging/thread/2-abc/',
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Hey Jane, thanks for connecting! Would love to share our Q4 benchmark.',
                            'occurred_at' => '2026-12-03T14:15:00Z',
                            'timestamp_precision' => 'exact',
                            'sender_name' => 'Outreach Activity Rep',
                            'message_index' => 0,
                        ],
                        [
                            'direction' => 'inbound',
                            'body' => 'Sounds great! Let us schedule a call next Tuesday at 2pm EST to review the numbers.',
                            'occurred_at' => '2026-12-03T15:04:00Z',
                            'timestamp_precision' => 'exact',
                            'sender_name' => 'Jane Doe',
                            'sender_handle' => 'jane-doe',
                            'message_index' => 1,
                        ],
                    ],
                ],
            ],
            'events' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'jane-doe',
                    'activity_type' => 'connection_accepted',
                    'actor' => 'lead',
                    'occurred_at' => '2026-12-03T12:00:00Z',
                ],
            ],
        ])
        ->assertOk()
        ->json('data');

    expect($syncResponse['created'])->toBe(2) // outbound msg + connection_accepted
        ->and($syncResponse['upgraded'])->toBe(1) // inbound snippet upgraded in-place
        ->and($syncResponse['deduplicated'])->toBe(0)
        ->and($syncResponse['matched_leads'])->toBe(1);

    // Re-sending exact same payload is 100% idempotent
    $replay = $this->withHeaders(oaApiHeaders($user))
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'account_key' => 'main',
            'conversations' => [
                [
                    'recipient_external_id' => $recipient->external_id,
                    'handle' => 'jane-doe',
                    'messages' => [
                        [
                            'direction' => 'outbound',
                            'body' => 'Hey Jane, thanks for connecting! Would love to share our Q4 benchmark.',
                            'occurred_at' => '2026-12-03T14:15:00Z',
                            'timestamp_precision' => 'exact',
                        ],
                        [
                            'direction' => 'inbound',
                            'body' => 'Sounds great! Let us schedule a call next Tuesday at 2pm EST to review the numbers.',
                            'occurred_at' => '2026-12-03T15:04:00Z',
                            'timestamp_precision' => 'exact',
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk()
        ->json('data');

    expect($replay['created'])->toBe(0)
        ->and($replay['deduplicated'])->toBe(2);

    // Verify upgraded body, exact occurred_at, and polymorphic Activity causeable attribution
    $inbound = OutreachActivity::where('lead_id', $lead->id)
        ->where('activity_type', OutreachActivity::TYPE_MESSAGE_RECEIVED)
        ->firstOrFail();

    expect($inbound->body)->toContain('at 2pm EST to review the numbers.')
        ->and($inbound->occurred_at->toIso8601String())->toBe('2026-12-03T15:04:00+00:00')
        ->and($inbound->actor)->toBe(OutreachActivity::ACTOR_LEAD);

    $timelineRow = Activity::where('recordable_type', $inbound->getMorphClass())
        ->where('recordable_id', $inbound->id)
        ->firstOrFail();

    expect($timelineRow->causeable_type)->toBe($person->getMorphClass())
        ->and((int) $timelineRow->causeable_id)->toBe($person->id)
        ->and($timelineRow->created_at->toIso8601String())->toBe('2026-12-03T15:04:00+00:00');
});

test('syncInboxEvents captures post-reply inbound & outbound messages without double-counting replied_count and falls back to non-campaign Leads', function () {
    $user = oaApiUser(['current_team_id' => 9]);
    $lead = Lead::create([
        'team_id' => 9,
        'lead_status_id' => 1,
        'title' => 'Campaign Lead',
        'linkedin' => 'https://www.linkedin.com/in/campaign-lead',
    ]);
    $organicLead = Lead::create([
        'team_id' => 9,
        'lead_status_id' => 1,
        'title' => 'Organic X Lead',
        'x_handle' => 'https://x.com/organic_founder',
    ]);
    $campaign = LinkedinCampaign::create([
        'team_id' => 9,
        'name' => 'LI Sequence',
        'platform' => 'linkedin',
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'replied_count' => 1,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'message_template' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 24, 'message_template' => 'DM 1'],
        ],
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 9,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/campaign-lead',
        'normalized_handle' => 'campaign-lead',
        'linkedin_url' => 'https://www.linkedin.com/in/campaign-lead',
        'normalized_linkedin_slug' => 'campaign-lead',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'current_step' => 2,
    ]);

    // Post-reply 2nd message from lead + manual follow-up from user
    $this->withHeaders(oaApiHeaders($user))
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'linkedin',
            'replies' => [
                [
                    'slug' => 'campaign-lead',
                    'snippet' => 'Also can you send pricing before our call?',
                    'replied_at' => '2026-12-04T09:10:00Z',
                ],
            ],
            'outbound' => [
                [
                    'slug' => 'campaign-lead',
                    'snippet' => 'Just sent the pricing deck over!',
                    'sent_at' => '2026-12-04T09:20:00Z',
                ],
            ],
        ])
        ->assertOk();

    expect($campaign->fresh()->replied_count)->toBe(1)
        ->and(OutreachActivity::where('lead_id', $lead->id)->count())->toBe(2);

    // Fallback non-campaign X DM
    $this->withHeaders(oaApiHeaders($user))
        ->postJson('/crm/api/v2/outreach/inbox/sync', [
            'platform' => 'x',
            'replies' => [
                [
                    'slug' => 'organic_founder',
                    'snippet' => 'Saw your thread, super interesting!',
                    'replied_at' => '2026-12-04T09:30:00Z',
                ],
            ],
        ])
        ->assertOk();

    $organicActivity = OutreachActivity::where('lead_id', $organicLead->id)->first();
    expect($organicActivity)->not->toBeNull()
        ->and($organicActivity->platform)->toBe('x')
        ->and($organicActivity->actor)->toBe(OutreachActivity::ACTOR_LEAD)
        ->and($organicActivity->body)->toBe('Saw your thread, super interesting!');
});

test('GET outreach/activities filters by lead, platform, actor and enforces team isolation', function () {
    $teamAUser = oaApiUser(['current_team_id' => 11]);
    $teamBUser = oaApiUser(['current_team_id' => 12]);

    $leadA = Lead::create([
        'team_id' => 11,
        'lead_status_id' => 1,
        'title' => 'Team A Lead',
        'linkedin' => 'https://www.linkedin.com/in/team-a-lead',
    ]);
    $leadB = Lead::create([
        'team_id' => 12,
        'lead_status_id' => 1,
        'title' => 'Team B Lead',
        'linkedin' => 'https://www.linkedin.com/in/team-b-lead',
    ]);

    $this->withHeaders(oaApiHeaders($teamAUser))
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'conversations' => [[
                'handle' => 'team-a-lead',
                'messages' => [[
                    'direction' => 'inbound',
                    'body' => 'Team A reply',
                    'occurred_at' => '2026-12-04T08:00:00Z',
                ]],
            ]],
        ])
        ->assertOk();

    $this->withHeaders(oaApiHeaders($teamBUser))
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'conversations' => [[
                'handle' => 'team-b-lead',
                'messages' => [[
                    'direction' => 'inbound',
                    'body' => 'Team B reply',
                    'occurred_at' => '2026-12-04T08:05:00Z',
                ]],
            ]],
        ])
        ->assertOk();

    $resA = $this->withHeaders(oaApiHeaders($teamAUser))
        ->getJson('/crm/api/v2/outreach/activities?actor=lead&platform=linkedin')
        ->assertOk()
        ->json('data');

    expect($resA)->toHaveCount(1)
        ->and($resA[0]['lead_id'])->toBe($leadA->id)
        ->and($resA[0]['body'])->toBe('Team A reply');
});

test('ActivityFeed Outreach tab and OutreachActivityItem render outreach activities cleanly', function () {
    $user = oaApiUser(['current_team_id' => 15]);
    $this->actingAs($user);

    $lead = Lead::create([
        'team_id' => 15,
        'lead_status_id' => 1,
        'title' => 'UI Lead',
        'linkedin' => 'https://www.linkedin.com/in/ui-lead',
    ]);

    $this->withHeaders(oaApiHeaders($user))
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'conversations' => [[
                'handle' => 'ui-lead',
                'messages' => [[
                    'direction' => 'inbound',
                    'body' => 'Happy to chat tomorrow afternoon!',
                    'sender_name' => 'Sarah Connor',
                    'occurred_at' => '2026-12-04T09:45:00Z',
                ]],
            ]],
        ])
        ->assertOk();

    $oa = OutreachActivity::where('lead_id', $lead->id)->firstOrFail();

    Livewire::test(OutreachActivityItem::class, ['outreachactivity' => $oa])
        ->assertSee('Lead (Inbound)')
        ->assertSee('LinkedIn')
        ->assertSee('Reply Received')
        ->assertSee('Happy to chat tomorrow afternoon!');

    Livewire::test(ActivityFeed::class)
        ->set('tab', 'outreach')
        ->assertSee('Outreach')
        ->assertSee('Sarah Connor replied on LinkedIn');
});

test('activities/sync ignores LinkedIn footer boilerplate and separator-only junk messages during backfill', function () {
    $user = oaApiUser(['current_team_id' => 16]);

    $lead = Lead::create([
        'team_id' => 16,
        'lead_status_id' => 1,
        'title' => 'Boilerplate Guard Lead',
        'linkedin' => 'https://www.linkedin.com/in/boilerplate-guard-lead',
    ]);

    $res = $this->withHeaders(oaApiHeaders($user))
        ->postJson('/crm/api/v2/outreach/activities/sync', [
            'platform' => 'linkedin',
            'mode' => 'backfill',
            'conversations' => [[
                'handle' => 'boilerplate-guard-lead',
                'messages' => [
                    [
                        'direction' => 'outbound',
                        'body' => "Questions?\nVisit our Help Center.",
                        'occurred_at' => '2026-12-09T08:00:00Z',
                    ],
                    [
                        'direction' => 'outbound',
                        'body' => "Manage your account and privacy\nGo to your Settings.",
                        'occurred_at' => '2026-12-09T08:00:01Z',
                    ],
                    [
                        'direction' => 'outbound',
                        'body' => "Recommendation transparency\nLearn more about Recommended Content.",
                        'occurred_at' => '2026-12-09T08:00:02Z',
                    ],
                    [
                        'direction' => 'inbound',
                        'body' => '·',
                        'occurred_at' => '2026-12-09T08:00:03Z',
                    ],
                    [
                        'direction' => 'inbound',
                        'body' => 'Thanks, please send the details.',
                        'occurred_at' => '2026-12-09T08:01:00Z',
                    ],
                ],
            ]],
        ])
        ->assertOk();

    expect($res->json('data.created'))->toBe(1)
        ->and(OutreachActivity::where('lead_id', $lead->id)->pluck('body')->all())
        ->toBe(['Thanks, please send the details.']);
});
