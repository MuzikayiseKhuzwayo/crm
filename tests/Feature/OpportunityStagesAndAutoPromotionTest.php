<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

it('supports Attempted, Pending Access (FB group join), Confirm Engaged, and Comments Locked dismiss stages without premature warmup', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    $fbOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'facebook',
        'source_provider' => 'serper',
        'source_url' => 'https://www.facebook.com/groups/saasfounders/posts/1001',
        'source_hash' => Opportunity::hashFor('https://www.facebook.com/groups/saasfounders/posts/1001'),
        'author_name' => 'Maya Lin',
        'title' => 'Need recommendations for outbound CRM',
        'snippet' => 'Looking for a tool that handles warmup and CRM in one place.',
        'intent_score' => 86,
        'ai_draft' => 'We solved this by isolating sending domains first.',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now()->subHour(),
    ]);

    $lockedOpp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'facebook',
        'source_provider' => 'serper',
        'source_url' => 'https://www.facebook.com/groups/saasfounders/posts/1002',
        'source_hash' => Opportunity::hashFor('https://www.facebook.com/groups/saasfounders/posts/1002'),
        'author_name' => 'Locked Poster',
        'title' => 'Old thread with comments off',
        'snippet' => 'Comments disabled by admin.',
        'intent_score' => 72,
        'ai_draft' => 'Draft reply.',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => now()->subHours(2),
    ]);

    // 1. Clicking Copy & Open / Engage via Extension moves to Attempted (NOT Engaged, no warmup logged)
    Livewire::test(OpportunitiesIndex::class)
        ->assertSee('New (2)')
        ->assertSee('Attempted (0)')
        ->assertSee('Pending Access (0)')
        ->call('markAttempted', $fbOpp->id)
        ->assertSee('New (1)')
        ->assertSee('Attempted (1)');

    $fbOpp->refresh();
    expect($fbOpp->status)->toBe(Opportunity::STATUS_ATTEMPTED)
        ->and($fbOpp->attempted_at)->not->toBeNull()
        ->and($fbOpp->acted_at)->toBeNull();

    // No warmup should have been logged yet
    expect(SocialAccountHealth::withoutGlobalScopes()->where('platform', 'facebook')->count())->toBe(0);

    // 2. Discover user isn't in the Facebook group -> move to Pending Access (group_join_pending)
    Livewire::test(OpportunitiesIndex::class)
        ->set('statusFilter', Opportunity::STATUS_ATTEMPTED)
        ->assertSee('Maya Lin')
        ->call('markPendingAccess', $fbOpp->id, Opportunity::REASON_GROUP_JOIN_PENDING)
        ->set('statusFilter', Opportunity::STATUS_PENDING_ACCESS)
        ->assertSee('Pending Access (1)')
        ->assertSee('Maya Lin')
        ->assertSee('Group Join Pending');

    $fbOpp->refresh();
    expect($fbOpp->status)->toBe(Opportunity::STATUS_PENDING_ACCESS)
        ->and($fbOpp->stage_reason)->toBe(Opportunity::REASON_GROUP_JOIN_PENDING);

    // 3. Once approved in FB group -> Confirm Engaged logs warmup and clears stage_reason
    Livewire::test(OpportunitiesIndex::class)
        ->set('statusFilter', Opportunity::STATUS_PENDING_ACCESS)
        ->call('markActed', $fbOpp->id)
        ->set('statusFilter', Opportunity::STATUS_ACTED)
        ->assertSee('Engaged (1)')
        ->assertSee('Maya Lin');

    $fbOpp->refresh();
    expect($fbOpp->status)->toBe(Opportunity::STATUS_ACTED)
        ->and($fbOpp->acted_at)->not->toBeNull()
        ->and($fbOpp->stage_reason)->toBeNull()
        ->and($fbOpp->verified_at)->not->toBeNull();

    // Re-opening link from Engaged must NOT downgrade status back to Attempted
    Livewire::test(OpportunitiesIndex::class)
        ->call('markAttempted', $fbOpp->id);
    expect($fbOpp->fresh()->status)->toBe(Opportunity::STATUS_ACTED);

    // 4. Dismissing a locked post records structured stage_reason
    Livewire::test(OpportunitiesIndex::class)
        ->call('dismiss', $lockedOpp->id, Opportunity::REASON_COMMENTS_LOCKED);

    $lockedOpp->refresh();
    expect($lockedOpp->status)->toBe(Opportunity::STATUS_DISMISSED)
        ->and($lockedOpp->stage_reason)->toBe(Opportunity::REASON_COMMENTS_LOCKED);
});

it('auto-promotes engaged opportunities that match an existing CRM Lead while enforcing tenant isolation', function () {
    $teamA = 41;
    $teamB = 42;

    $personA = Person::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $teamA,
        'first_name' => 'Elena',
        'last_name' => 'Rostova',
        'linkedin_url' => 'https://www.linkedin.com/in/elena-rostova/',
    ]);

    $leadA = Lead::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $teamA,
        'person_id' => $personA->id,
        'title' => 'Elena Rostova — Outbound Deal',
    ]);

    $oppA = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $teamA,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/posts/elena-rostova-123',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/elena-rostova-123', $teamA),
        'author_name' => 'Elena Rostova',
        'author_url' => 'https://www.linkedin.com/in/elena-rostova',
        'title' => 'Scaling outbound safely',
        'snippet' => 'Anyone using warmup + CRM together?',
        'intent_score' => 82,
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subHours(2),
        'discovered_at' => now()->subHours(4),
    ]);

    // Same author in a different team (teamB) with NO Lead in teamB must NOT be promoted by teamA's Lead
    $oppB = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $teamB,
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/posts/elena-rostova-123',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/elena-rostova-123', $teamB),
        'author_name' => 'Elena Rostova',
        'author_url' => 'https://www.linkedin.com/in/elena-rostova',
        'title' => 'Scaling outbound safely',
        'snippet' => 'Anyone using warmup + CRM together?',
        'intent_score' => 82,
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subHours(2),
        'discovered_at' => now()->subHours(4),
    ]);

    $this->artisan('laravelcrm:reconcile-opportunities', ['--team' => $teamA])
        ->assertExitCode(0);

    $oppA->refresh();
    expect($oppA->status)->toBe(Opportunity::STATUS_PROMOTED)
        ->and($oppA->lead_id)->toBe($leadA->id)
        ->and($oppA->relationship_stage)->toBe(Opportunity::RELATIONSHIP_LEAD)
        ->and($oppA->stage_reason)->toBe(Opportunity::REASON_AUTO_PROMOTED_LEAD)
        ->and($oppA->auto_promoted_at)->not->toBeNull()
        ->and($oppA->verified_at)->not->toBeNull();

    $this->artisan('laravelcrm:reconcile-opportunities', ['--team' => $teamB])
        ->assertExitCode(0);

    $oppB->refresh();
    expect($oppB->status)->toBe(Opportunity::STATUS_ACTED)
        ->and($oppB->lead_id)->toBeNull()
        ->and($oppB->verified_at)->not->toBeNull();
});

it('auto-creates a Lead and promotes an engaged opportunity when an active DM conversation is detected via reconciliation or event hook', function () {
    $teamId = 55;

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $teamId,
        'type' => Opportunity::TYPE_HIGH_INTENT_DM,
        'platform' => 'facebook',
        'source_provider' => 'serper',
        'source_url' => 'https://www.facebook.com/groups/agencyowners/posts/555',
        'source_hash' => Opportunity::hashFor('https://www.facebook.com/groups/agencyowners/posts/555', $teamId),
        'author_name' => 'Marcus Vance',
        'author_url' => 'https://www.facebook.com/marcus.vance',
        'title' => 'Looking for client acquisition stack',
        'snippet' => 'Need a reliable multichannel outreach engine.',
        'intent_score' => 89,
        'status' => Opportunity::STATUS_ACTED,
        'acted_at' => now()->subHour(),
        'discovered_at' => now()->subHours(3),
    ]);

    $person = Person::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => $teamId,
        'first_name' => 'Marcus',
        'last_name' => 'Vance',
        'facebook_url' => 'https://www.facebook.com/marcus.vance',
    ]);

    // Recording an inbound DM conversation via OutreachActivityService triggers real-time auto-promotion
    app(OutreachActivityService::class)->record([
        'team_id' => $teamId,
        'person' => $person,
        'platform' => 'facebook',
        'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
        'actor' => OutreachActivity::ACTOR_LEAD,
        'direction' => OutreachActivity::DIRECTION_INBOUND,
        'sender_name' => 'Marcus Vance',
        'body' => 'Hey, saw your comment in the group — can you send details?',
        'source' => OutreachActivity::SOURCE_INBOX_SYNC,
        'metadata' => [
            'profile_url' => 'https://www.facebook.com/marcus.vance',
        ],
    ]);

    $opp->refresh();
    expect($opp->status)->toBe(Opportunity::STATUS_PROMOTED)
        ->and($opp->lead_id)->not->toBeNull()
        ->and($opp->relationship_stage)->toBe(Opportunity::RELATIONSHIP_LEAD)
        ->and($opp->stage_reason)->toBe(Opportunity::REASON_AUTO_PROMOTED_CONVERSATION)
        ->and($opp->auto_promoted_at)->not->toBeNull();

    $createdLead = Lead::withoutGlobalScopes()->find($opp->lead_id);
    expect($createdLead)->not->toBeNull()
        ->and($createdLead->team_id)->toBe($teamId)
        ->and($createdLead->person_id)->toBe($person->id)
        ->and($createdLead->title)->toContain('Marcus Vance');
});

it('auto-promotes immediately on Confirm Engaged if author already exists as a Lead and schedules hourly reconciliation', function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    $person = Person::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'first_name' => 'Devon',
        'last_name' => 'Kerr',
        'linkedin_url' => 'https://www.linkedin.com/in/devon-kerr',
    ]);

    $lead = Lead::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'person_id' => $person->id,
        'title' => 'Devon Kerr — Inbound Demo',
    ]);

    $opp = Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'type' => Opportunity::TYPE_COMMENT_POST,
        'platform' => 'linkedin',
        'source_provider' => 'serper',
        'source_url' => 'https://www.linkedin.com/posts/devon-kerr-99',
        'source_hash' => Opportunity::hashFor('https://www.linkedin.com/posts/devon-kerr-99'),
        'author_name' => 'Devon Kerr',
        'author_url' => 'https://www.linkedin.com/in/devon-kerr',
        'title' => 'Deliverability checklist',
        'snippet' => 'What tools do you recommend?',
        'intent_score' => 84,
        'status' => Opportunity::STATUS_ATTEMPTED,
        'attempted_at' => now()->subMinutes(5),
        'discovered_at' => now()->subHour(),
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->call('markActed', $opp->id);

    $opp->refresh();
    expect($opp->status)->toBe(Opportunity::STATUS_PROMOTED)
        ->and($opp->lead_id)->toBe($lead->id)
        ->and($opp->stage_reason)->toBe(Opportunity::REASON_AUTO_PROMOTED_LEAD);

    $schedule = app(Schedule::class);
    $event = collect($schedule->events())->first(
        fn ($e) => ($e->description ?? '') === 'laravelCrmReconcileOpportunities'
    );

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *');
});
