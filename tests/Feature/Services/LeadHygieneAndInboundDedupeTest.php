<?php

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadIndex;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadShow;
use VentureDrake\LaravelCrm\Models\AlertDigestItem;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\CloserReplyDraftService;
use VentureDrake\LaravelCrm\Services\LeadHygieneService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function hygieneTestUser(int $teamId = 1): User
{
    return User::create([
        'name' => 'Hygiene Tester',
        'email' => 'hygiene-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => $teamId,
        'team_ids' => json_encode([$teamId]),
    ]);
}

beforeEach(function () {
    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    config()->set('laravel-crm.outreach_ai', [
        'provider' => 'local_openai',
        'api_key' => '',
        'model' => 'Qwen3-4B-Instruct-2507-Q4_0',
        'base_url' => 'http://127.0.0.1:8080/v1',
        'timeout_seconds' => 5,
    ]);

    Http::fake([
        '*' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'draft' => 'Thanks for reaching out — what are you looking to solve right now?',
                        'closer_stage' => 'C',
                        'tactic_used' => 'Clarify',
                        'rationale' => 'Clarify goal before pitching.',
                        'next_closing_move' => 'Identify main bottleneck.',
                    ]),
                ],
            ]],
        ], 200),
    ]);
});

test('CloserReplyDraftService blocks auto-creating opaque LinkedIn URN lead even when profile_url is an ACoAA URL and logs hygiene alert', function () {
    $user = hygieneTestUser();
    $service = app(CloserReplyDraftService::class);

    $urn = 'acoaagkece0b9__g-ihxp5o9vccpv9wl6h27kpg';

    $result = $service->draftReply([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'slug' => $urn,
        'handle' => $urn,
        'profile_url' => 'https://www.linkedin.com/in/ACoAAGKEcE0B9__G-ihxP5o9VCcpv9wL6h27kPg/',
        'participant_name' => '',
        'thread_url' => 'https://www.linkedin.com/messaging/thread/2-xyz123/',
        'create_lead_if_missing' => true,
        'messages' => [
            ['direction' => 'inbound', 'body' => 'Hey, saw your post!'],
        ],
    ], 1, $user->id);

    expect($result['lead_id'])->toBeNull()
        ->and($result['lead_created'])->toBeFalse()
        ->and($result['hygiene_warning'])->toContain($urn);

    expect(Lead::where('title', 'like', '%'.$urn.'%')->count())->toBe(0);

    $alert = AlertDigestItem::withoutGlobalScopes()
        ->where('user_id', $user->id)
        ->where('category', 'data_hygiene')
        ->first();

    expect($alert)->not->toBeNull()
        ->and($alert->dedupe_key)->toBe('hygiene:opaque_urn:linkedin:'.$urn);
});

test('CloserReplyDraftService resolves existing lead via thread_url and remembers opaque LinkedIn URN alias for future syncs', function () {
    $user = hygieneTestUser();
    $person = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Sarah',
        'last_name' => 'Connor',
        'linkedin' => 'https://www.linkedin.com/in/sarah-connor/',
    ]);
    $lead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Sarah Connor - Cyberdyne',
        'person_id' => $person->id,
        'lead_status_id' => 1,
        'linkedin' => 'https://www.linkedin.com/in/sarah-connor/',
    ]);

    $threadUrl = 'https://www.linkedin.com/messaging/thread/2-sarah-thread-001/';
    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'sarah-outbound-1'),
        'team_id' => 1,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'thread_url' => $threadUrl,
        'body' => 'Hey Sarah, quick question.',
        'occurred_at' => now()->subHour(),
    ]);

    $urn = 'acoaagkece0b9__g-ihxp5o9vccpv9wl6h27kpg';
    $service = app(CloserReplyDraftService::class);

    // First sync matches via thread_url and records URN alias on the existing lead
    $first = $service->draftReply([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'slug' => $urn,
        'handle' => $urn,
        'participant_name' => '',
        'thread_url' => $threadUrl,
        'create_lead_if_missing' => true,
        'messages' => [
            ['direction' => 'inbound', 'body' => 'Happy to chat!'],
        ],
    ], 1, $user->id);

    expect($first['lead_id'])->toBe($lead->id)
        ->and($first['lead_created'])->toBeFalse()
        ->and($first['hygiene_warning'])->toBeNull();

    $lead->refresh();
    expect($lead->channel_reachability['linkedin']['urn_aliases'] ?? [])->toContain($urn);

    // Second sync with ONLY the opaque URN (no thread_url, no participant_name) resolves deterministically
    $second = $service->draftReply([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'slug' => $urn,
        'handle' => $urn,
        'participant_name' => '',
        'thread_url' => '',
        'create_lead_if_missing' => true,
        'messages' => [
            ['direction' => 'inbound', 'body' => 'Following up here.'],
        ],
    ], 1, $user->id);

    expect($second['lead_id'])->toBe($lead->id)
        ->and($second['lead_created'])->toBeFalse();
});

test('LeadHygieneService flags bad-name URN duplicates and merges them cleanly with full reparenting', function () {
    $user = hygieneTestUser();
    $urn = 'acoaagkece0b9__g-ihxp5o9vccpv9wl6h27kpg';
    $threadUrl = 'https://www.linkedin.com/messaging/thread/2-dup-thread-99/';

    $realPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Marcus',
        'last_name' => 'Vance',
        'linkedin' => 'https://www.linkedin.com/in/marcus-vance/',
    ]);
    $realLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Marcus Vance - Northstar',
        'person_id' => $realPerson->id,
        'lead_status_id' => 1,
        'linkedin' => 'https://www.linkedin.com/in/marcus-vance/',
    ]);

    $badPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Inbound',
        'last_name' => 'Prospect',
        'linkedin' => 'https://www.linkedin.com/in/'.$urn.'/',
    ]);
    $badLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => $urn.' (Linkedin Inbound)',
        'person_id' => $badPerson->id,
        'lead_status_id' => 1,
        'linkedin' => 'https://www.linkedin.com/in/'.$urn.'/',
    ]);

    // Shared thread URL links the two leads
    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'shared-hash-1'),
        'team_id' => 1,
        'lead_id' => $realLead->id,
        'person_id' => $realPerson->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'thread_url' => $threadUrl,
        'body' => 'Outbound opener',
        'occurred_at' => now()->subHours(2),
    ]);
    OutreachActivity::create([
        'external_id' => Uuid::uuid4()->toString(),
        'content_hash' => hash('sha256', 'dup-unique-inbound-2'),
        'team_id' => 1,
        'lead_id' => $badLead->id,
        'person_id' => $badPerson->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'thread_url' => $threadUrl,
        'body' => 'Inbound reply on duplicate',
        'occurred_at' => now()->subHour(),
    ]);

    Note::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'content' => 'Note captured on duplicate lead',
        'noteable_type' => $badLead->getMorphClass(),
        'noteable_id' => $badLead->id,
        'user_created_id' => $user->id,
    ]);
    Task::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Follow up with Marcus',
        'taskable_type' => $badLead->getMorphClass(),
        'taskable_id' => $badLead->id,
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $campaign = LinkedinCampaign::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'name' => 'Inbound Followup',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);
    LinkedinCampaignRecipient::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $badLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/'.$urn.'/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
    ]);

    $hygiene = app(LeadHygieneService::class);
    $report = $hygiene->inspectLead($badLead);

    expect($report['flagged'])->toBeTrue();
    $issueCodes = array_column($report['issues'], 'code');
    expect($issueCodes)->toContain(LeadHygieneService::ISSUE_OPAQUE_URN_TITLE)
        ->toContain(LeadHygieneService::ISSUE_OPAQUE_URN_HANDLE)
        ->toContain(LeadHygieneService::ISSUE_PLACEHOLDER_NAME)
        ->toContain(LeadHygieneService::ISSUE_POSSIBLE_DUPLICATE);
    expect($report['duplicate_candidates'][0]['lead_id'])->toBe($realLead->id);

    // Dry-run CLI reports the flagged lead without mutating it
    $this->artisan('laravelcrm:audit-lead-hygiene', ['--team' => 1, '--json' => true])
        ->assertSuccessful()
        ->expectsOutputToContain($urn);

    // Merge duplicate into surviving lead
    $stats = $hygiene->mergeLeadInto($badLead, $realLead, $user->id);

    expect($stats['outreach_activities_moved'])->toBe(1)
        ->and($stats['campaign_recipients_moved'])->toBe(1)
        ->and($stats['notes_moved'])->toBe(1)
        ->and($stats['tasks_moved'])->toBe(1)
        ->and($stats['urn_aliases_saved'])->toContain($urn);

    expect(Lead::find($badLead->id))->toBeNull();
    expect(Person::find($badPerson->id))->toBeNull();
    expect(OutreachActivity::where('lead_id', $realLead->id)->count())->toBe(2);
    expect(Note::where('noteable_id', $realLead->id)->count())->toBe(1);
    expect(Task::where('taskable_id', $realLead->id)->count())->toBe(1);
    expect(LinkedinCampaignRecipient::where('lead_id', $realLead->id)->count())->toBe(1);

    $realLead->refresh();
    expect($realLead->channel_reachability['linkedin']['urn_aliases'] ?? [])->toContain($urn);
});

test('LeadShow displays hygiene warning banner and merges duplicate via 1-click Livewire action', function () {
    $user = hygieneTestUser();
    $this->actingAs($user);
    Gate::before(fn () => true);

    $urn = 'acoaagkece0b9__g-ihxp5o9vccpv9wl6h27kpg';

    $targetPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Elena',
        'last_name' => 'Rostova',
        'linkedin' => 'https://www.linkedin.com/in/elena-rostova/',
    ]);
    $targetLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => 'Elena Rostova - Meridian',
        'person_id' => $targetPerson->id,
        'lead_status_id' => 1,
        'linkedin' => 'https://www.linkedin.com/in/elena-rostova/',
    ]);

    $dupPerson = Person::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'first_name' => 'Elena',
        'last_name' => 'Rostova',
    ]);
    $dupLead = Lead::create([
        'external_id' => Uuid::uuid4()->toString(),
        'team_id' => 1,
        'title' => $urn.' (Linkedin Inbound)',
        'person_id' => $dupPerson->id,
        'lead_status_id' => 1,
    ]);

    Livewire::test(LeadShow::class, ['lead' => $dupLead])
        ->assertSee('Lead Hygiene Flag')
        ->assertSee('Bad Name (LinkedIn URN)')
        ->assertSee('Possible Duplicate')
        ->assertSee('Merge into #'.$targetLead->id)
        ->call('mergeInto', $targetLead->id)
        ->assertRedirect(route('laravel-crm.leads.show', $targetLead));

    expect(Lead::find($dupLead->id))->toBeNull();

    Livewire::test(LeadIndex::class)
        ->assertDontSee($urn);
});
