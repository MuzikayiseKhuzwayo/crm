<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;
use VentureDrake\LaravelCrm\Services\SalesPlaybookService;

test('outbound instagram dm auto-completes open initial outreach task without spawning duplicate manual playbook tasks', function () {
    $user = $this->actingAsUser();

    $lead = Lead::create([
        'title' => 'Smile In A Day - Practice Owner',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $task = Task::create([
        'name' => 'LinkedIn Note: Angle A (Lead Velocity & Speed-to-Lead)',
        'description' => 'Initial playbook outreach note.',
        'taskable_type' => Lead::class,
        'taskable_id' => $lead->id,
        'due_at' => now()->subDays(4),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $customTask = Task::create([
        'name' => 'Prepare custom dental ROI deck',
        'description' => 'Manual bespoke task.',
        'taskable_type' => Lead::class,
        'taskable_id' => $lead->id,
        'due_at' => now()->subDay(),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $sentAt = Carbon::parse('2026-12-08 12:41:47');

    app(OutreachActivityService::class)->record([
        'lead' => $lead,
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'account_key' => 'techfusion_automata',
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'step' => 1,
        'body' => 'Hi Smile In A Day team — quick speed-to-lead breakdown.',
        'occurred_at' => $sentAt,
    ]);

    $task->refresh();
    $customTask->refresh();

    expect($task->completed_at)->not->toBeNull()
        ->and($task->completed_at->toDateTimeString())->toBe($sentAt->toDateTimeString())
        ->and($task->description)->toContain('[Auto-completed via Instagram message sent on 2026-12-08 12:41]')
        ->and($customTask->completed_at)->toBeNull();

    // Must not spawn duplicate Playbook Scenario 1 / Scenario 4 tasks on automated outreach
    expect(Task::where('taskable_id', $lead->id)->count())->toBe(2);
});

test('passive engagement activities do not auto-complete open outreach tasks', function () {
    $user = $this->actingAsUser();

    $lead = Lead::create([
        'title' => 'Apex Dental - Practice Owner',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $task = Task::create([
        'name' => 'LinkedIn Note: Angle A (Lead Velocity & Speed-to-Lead)',
        'description' => 'Initial playbook outreach note.',
        'taskable_type' => Lead::class,
        'taskable_id' => $lead->id,
        'due_at' => now()->subDays(2),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $service = app(OutreachActivityService::class);

    foreach ([OutreachActivity::TYPE_FOLLOW, OutreachActivity::TYPE_LIKE, OutreachActivity::TYPE_COMMENT] as $type) {
        $service->record([
            'lead' => $lead,
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'activity_type' => $type,
            'actor' => OutreachActivity::ACTOR_USER,
            'direction' => OutreachActivity::DIRECTION_OUTBOUND,
            'body' => 'Warmup '.$type,
            'occurred_at' => now(),
        ]);
    }

    expect($task->fresh()->completed_at)->toBeNull();
});

test('playbook scenario follow-up tasks require a subsequent outbound message_sent', function () {
    $user = $this->actingAsUser();

    $lead = Lead::create([
        'title' => 'Net Fusion Lab LLP - Commodity Trader',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $scenarioTask = Task::create([
        'name' => 'Playbook Scenario 1: Accept in Silence (Audit Paper)',
        'description' => 'Follow-up DM.',
        'taskable_type' => Lead::class,
        'taskable_id' => $lead->id,
        'due_at' => Carbon::parse('2026-11-25 14:25:13'),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);
    $scenarioTask->forceFill(['created_at' => Carbon::parse('2026-11-22 10:00:00')])->saveQuietly();

    $service = app(OutreachActivityService::class);

    // Older message before task creation should not satisfy follow-up task
    $service->record([
        'lead' => $lead,
        'platform' => OutreachActivity::PLATFORM_EMAIL,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'body' => 'Old email from before follow-up task.',
        'occurred_at' => Carbon::parse('2026-11-20 09:00:00'),
    ]);
    expect($scenarioTask->fresh()->completed_at)->toBeNull();

    // Connection sent alone should not satisfy Playbook Scenario 1 DM task
    $service->record([
        'lead' => $lead,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_CONNECTION_SENT,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'body' => 'Connection note.',
        'occurred_at' => Carbon::parse('2026-11-23 09:00:00'),
    ]);
    expect($scenarioTask->fresh()->completed_at)->toBeNull();

    // Subsequent outbound message_sent satisfies it
    $dmAt = Carbon::parse('2026-12-06 04:54:58');
    $service->record([
        'lead' => $lead,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'step' => 2,
        'body' => 'Following up with audit paper.',
        'occurred_at' => $dmAt,
    ]);

    expect($scenarioTask->fresh()->completed_at?->toDateTimeString())->toBe($dmAt->toDateTimeString());
});

test('sales playbook does not create initial outreach task when lead already has outbound outreach activity', function () {
    $user = $this->actingAsUser();

    $lead = Lead::create([
        'title' => 'Already Contacted Clinic - Practice Owner',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    OutreachActivity::create([
        'external_id' => (string) Str::uuid(),
        'lead_id' => $lead->id,
        'platform' => OutreachActivity::PLATFORM_EMAIL,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'body' => 'Already emailed.',
        'content_hash' => OutreachActivity::computeContentHash(OutreachActivity::TYPE_MESSAGE_SENT, 'Already emailed.', 'lead-'.$lead->id),
        'occurred_at' => now()->subDay(),
    ]);

    $created = app(SalesPlaybookService::class)->ensureInitialTaskForLead($lead);

    expect($created)->toBeNull()
        ->and(Task::where('taskable_id', $lead->id)->count())->toBe(0);
});

test('reconcile-outreach-tasks command previews in dry-run and completes historical satisfied tasks', function () {
    $user = $this->actingAsUser();

    $campaign = LinkedinCampaign::create([
        'name' => 'Dental Speed-to-Lead (Instagram)',
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'status' => LinkedinCampaign::STATUS_PAUSED,
        'sequence_steps' => [['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hi']],
        'user_owner_id' => $user->id,
        'user_created_id' => $user->id,
        'user_updated_id' => $user->id,
    ]);

    $contactedLead = Lead::create([
        'title' => 'Contacted Clinic - Owner',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $uncontactedLead = Lead::create([
        'title' => 'Uncontacted Clinic - Owner',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $contactedLead->id,
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'profile_url' => 'https://www.instagram.com/contactedclinic/',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 1,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $uncontactedLead->id,
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'profile_url' => 'https://www.instagram.com/uncontactedclinic/',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
    ]);

    $contactedTask = Task::create([
        'name' => 'LinkedIn Note: Angle A (Lead Velocity & Speed-to-Lead)',
        'description' => 'Initial note.',
        'taskable_type' => Lead::class,
        'taskable_id' => $contactedLead->id,
        'due_at' => now()->subDays(4),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $uncontactedTask = Task::create([
        'name' => 'LinkedIn Note: Angle A (Lead Velocity & Speed-to-Lead)',
        'description' => 'Initial note.',
        'taskable_type' => Lead::class,
        'taskable_id' => $uncontactedLead->id,
        'due_at' => now()->subDays(4),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    // Insert historical OutreachActivity directly (bypassing service) to simulate pre-fix records
    $sentAt = Carbon::parse('2026-12-08 13:00:00');
    OutreachActivity::create([
        'external_id' => (string) Str::uuid(),
        'lead_id' => $contactedLead->id,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'activity_type' => OutreachActivity::TYPE_MESSAGE_SENT,
        'actor' => OutreachActivity::ACTOR_USER,
        'direction' => OutreachActivity::DIRECTION_OUTBOUND,
        'step' => 1,
        'body' => 'Sent DM.',
        'content_hash' => OutreachActivity::computeContentHash(OutreachActivity::TYPE_MESSAGE_SENT, 'Sent DM.', 'lead-'.$contactedLead->id),
        'occurred_at' => $sentAt,
    ]);

    $this->artisan('laravelcrm:reconcile-outreach-tasks', [
        '--campaign' => $campaign->id,
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('Would complete 1 open outreach task(s) across 1 lead(s).')
        ->assertExitCode(0);

    expect($contactedTask->fresh()->completed_at)->toBeNull();

    $this->artisan('laravelcrm:reconcile-outreach-tasks', [
        '--campaign' => $campaign->id,
    ])
        ->expectsOutputToContain('Completed 1 open outreach task(s) across 1 lead(s).')
        ->assertExitCode(0);

    expect($contactedTask->fresh()->completed_at?->toDateTimeString())->toBe($sentAt->toDateTimeString())
        ->and($uncontactedTask->fresh()->completed_at)->toBeNull()
        ->and(Task::where('taskable_id', $contactedLead->id)->count())->toBe(1);
});

test('reconcile-outreach-tasks handles pre-activity contacted recipients and cleanup-stale flag', function () {
    $user = $this->actingAsUser();

    $campaign = LinkedinCampaign::create([
        'name' => 'Dubstrata LinkedIn',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi']],
        'user_owner_id' => $user->id,
        'user_created_id' => $user->id,
        'user_updated_id' => $user->id,
    ]);

    $repliedLead = Lead::create([
        'title' => 'Replied Hedge Fund - PM',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $fallenOffLead = Lead::create([
        'title' => 'Fallen Off Fund - PM',
        'relay_status' => 'fallen_off',
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $repliedLead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'profile_url' => 'https://www.linkedin.com/in/replied-pm/',
        'status' => LinkedinCampaignRecipient::STATUS_REPLIED,
        'current_step' => 1,
        'replied_at' => Carbon::parse('2026-12-07 09:30:00'),
    ]);

    $repliedInitialTask = Task::create([
        'name' => 'LinkedIn Note: Angle A (Crypto Prop / MMs)',
        'description' => 'Initial connect note.',
        'taskable_type' => Lead::class,
        'taskable_id' => $repliedLead->id,
        'due_at' => now()->subDays(5),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $repliedCustomTask = Task::create([
        'name' => 'Numida Follow-Up: Scope 14-Day Pilot',
        'description' => 'Bespoke deal follow-up.',
        'taskable_type' => Lead::class,
        'taskable_id' => $repliedLead->id,
        'due_at' => now()->addDays(10),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $fallenOffTask = Task::create([
        'name' => 'Playbook Scenario 1: Accept in Silence (Audit Paper)',
        'description' => 'Stale fallen_off task.',
        'taskable_type' => Lead::class,
        'taskable_id' => $fallenOffLead->id,
        'due_at' => now()->subDays(10),
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
    ]);

    $this->artisan('laravelcrm:reconcile-outreach-tasks', ['--cleanup-stale' => true])
        ->expectsOutputToContain('Completed 1 open outreach task(s) and soft-deleted 1 stale fallen_off/disqualified task(s) across 2 lead(s).')
        ->assertExitCode(0);

    expect($repliedInitialTask->fresh()->completed_at?->toDateTimeString())->toBe('2026-12-07 09:30:00')
        ->and($repliedCustomTask->fresh()->completed_at)->toBeNull()
        ->and(Task::withTrashed()->find($fallenOffTask->id)->trashed())->toBeTrue();
});

test('reconcile-outreach-tasks --cleanup-stale is registered on the daily schedule', function () {
    $schedule = app(Schedule::class);
    $events = collect($schedule->events());

    $event = $events->first(
        fn ($e) => str_contains((string) $e->command, 'laravelcrm:reconcile-outreach-tasks --cleanup-stale')
    );

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *');
});
