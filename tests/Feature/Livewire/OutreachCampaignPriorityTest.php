<?php

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\LinkedinCampaignIndex;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\OutreachCampaignPriorityService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Priority Operator',
        'email' => 'priority_'.Str::random(6).'@example.com',
        'crm_access' => 1,
    ]);

    $this->actingAs($this->user);
});

it('ranks campaigns by overdue CRM tasks, ignores standby and completed tasks, and pushes priorities up', function () {
    $pausedHeavyCampaign = LinkedinCampaign::create([
        'name' => 'Paused Heavy Overdue',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_PAUSED,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    $activeLightCampaign = LinkedinCampaign::create([
        'name' => 'Active Light Overdue',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    $cleanCampaign = LinkedinCampaign::create([
        'name' => 'Clean Campaign',
        'platform' => LinkedinCampaign::PLATFORM_EMAIL,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 5,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'send_email', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    $leadA = Lead::create([
        'external_id' => Str::uuid()->toString(),
        'title' => 'Alpha Corp - CEO',
        'relay_status' => 'active',
        'linkedin' => 'https://www.linkedin.com/in/alpha-ceo',
    ]);

    $personB = Person::create([
        'external_id' => Str::uuid()->toString(),
        'first_name' => 'Beta',
        'last_name' => 'Founder',
        'linkedin' => 'https://www.linkedin.com/in/beta-founder',
    ]);

    $standbyLead = Lead::create([
        'external_id' => Str::uuid()->toString(),
        'title' => 'Standby Corp - VP',
        'relay_status' => 'standby',
        'linkedin' => 'https://www.linkedin.com/in/standby-vp',
    ]);

    $unenrolledLead = Lead::create([
        'external_id' => Str::uuid()->toString(),
        'title' => 'Unenrolled Corp - CTO',
        'relay_status' => 'active',
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $pausedHeavyCampaign->id,
        'lead_id' => $leadA->id,
        'linkedin_url' => 'https://www.linkedin.com/in/alpha-ceo',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $pausedHeavyCampaign->id,
        'person_id' => $personB->id,
        'linkedin_url' => 'https://www.linkedin.com/in/beta-founder',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $activeLightCampaign->id,
        'lead_id' => $standbyLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/standby-vp',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    $lightLead = Lead::create([
        'external_id' => Str::uuid()->toString(),
        'title' => 'Light Corp - COO',
        'relay_status' => 'active',
        'linkedin' => 'https://www.linkedin.com/in/light-coo',
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $activeLightCampaign->id,
        'lead_id' => $lightLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/light-coo',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    // 2 overdue tasks on leadA + 1 overdue task on personB = 3 overdue tasks for pausedHeavyCampaign
    Task::create([
        'name' => 'Follow up Alpha 1',
        'taskable_type' => Lead::class,
        'taskable_id' => $leadA->id,
        'due_at' => now()->subDays(10),
    ]);
    Task::create([
        'name' => 'Follow up Alpha 2',
        'taskable_type' => Lead::class,
        'taskable_id' => $leadA->id,
        'due_at' => now()->subDays(2),
    ]);
    Task::create([
        'name' => 'Follow up Beta',
        'taskable_type' => Person::class,
        'taskable_id' => $personB->id,
        'due_at' => now()->subDays(5),
    ]);

    // Completed & future tasks on leadA should NOT count
    Task::create([
        'name' => 'Completed Alpha',
        'taskable_type' => Lead::class,
        'taskable_id' => $leadA->id,
        'due_at' => now()->subDays(12),
        'completed_at' => now()->subDay(),
    ]);
    Task::create([
        'name' => 'Future Alpha',
        'taskable_type' => Lead::class,
        'taskable_id' => $leadA->id,
        'due_at' => now()->addDays(3),
    ]);

    // Standby lead overdue task should NOT count
    Task::create([
        'name' => 'Standby Overdue',
        'taskable_type' => Lead::class,
        'taskable_id' => $standbyLead->id,
        'due_at' => now()->subDays(20),
    ]);

    // 1 overdue task on lightLead
    Task::create([
        'name' => 'Follow up Light',
        'taskable_type' => Lead::class,
        'taskable_id' => $lightLead->id,
        'due_at' => now()->subDays(3),
    ]);

    // 1 overdue task on unenrolledLead
    Task::create([
        'name' => 'Unenrolled Overdue',
        'taskable_type' => Lead::class,
        'taskable_id' => $unenrolledLead->id,
        'due_at' => now()->subDays(4),
    ]);

    $service = app(OutreachCampaignPriorityService::class);

    $summary = $service->overdueBacklogSummary();
    expect($summary['total_overdue_tasks'])->toBe(5)
        ->and($summary['enrolled_overdue_tasks'])->toBe(4)
        ->and($summary['unenrolled_overdue_tasks'])->toBe(1)
        ->and($summary['campaigns_with_overdue'])->toBe(2);

    $nextUp = $service->nextUpCampaigns(5);
    expect($nextUp)->toHaveCount(3)
        ->and($nextUp[0]['campaign']->id)->toBe($pausedHeavyCampaign->id)
        ->and($nextUp[0]['overdue_tasks_count'])->toBe(3)
        ->and($nextUp[0]['recommended_action'])->toBe('activate')
        ->and($nextUp[1]['campaign']->id)->toBe($activeLightCampaign->id)
        ->and($nextUp[1]['overdue_tasks_count'])->toBe(1)
        ->and($nextUp[1]['recommended_action'])->toBe('boost');

    // Push up by overdue tasks
    $pushResult = $service->pushUpByOverdueTasks();
    expect($pushResult['prioritized_campaigns'])->toBe(2)
        ->and($pushResult['total_overdue_tasks_covered'])->toBe(4)
        ->and($pausedHeavyCampaign->fresh()->priority)->toBe(3)
        ->and($activeLightCampaign->fresh()->priority)->toBe(1)
        ->and($cleanCampaign->fresh()->priority)->toBe(0);
});

it('claims higher-priority campaigns and overdue-task recipients first in LinkedinOutreachService', function () {
    $lowPriorityCampaign = LinkedinCampaign::create([
        'name' => 'Normal Priority Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    $highPriorityCampaign = LinkedinCampaign::create([
        'name' => 'Pushed Up Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 50,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    // Older recipient in low-priority campaign
    $lowRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $lowPriorityCampaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/low-prio-first',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'created_at' => now()->subDays(5),
    ]);

    $nonOverdueLead = Lead::create([
        'external_id' => Str::uuid()->toString(),
        'title' => 'No Overdue Lead',
        'linkedin' => 'https://www.linkedin.com/in/high-prio-normal',
    ]);

    $overdueLead = Lead::create([
        'external_id' => Str::uuid()->toString(),
        'title' => 'Overdue Lead',
        'linkedin' => 'https://www.linkedin.com/in/high-prio-overdue',
    ]);

    Task::create([
        'name' => 'Overdue outreach follow-up',
        'taskable_type' => Lead::class,
        'taskable_id' => $overdueLead->id,
        'due_at' => now()->subDays(6),
    ]);

    $highNormalRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $highPriorityCampaign->id,
        'lead_id' => $nonOverdueLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/high-prio-normal',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'created_at' => now()->subDays(2),
    ]);

    $highOverdueRecipient = LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $highPriorityCampaign->id,
        'lead_id' => $overdueLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/high-prio-overdue',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'created_at' => now()->subHour(),
    ]);

    $service = app(LinkedinOutreachService::class);

    // 1st claim: high-priority campaign AND overdue recipient comes first
    $firstTask = $service->claimNextTask(null, 'worker-prio-1');
    expect($firstTask)->not->toBeNull()
        ->and($firstTask['recipient_external_id'])->toBe($highOverdueRecipient->external_id);

    // 2nd claim: remaining recipient in high-priority campaign beats older low-priority recipient
    $secondTask = $service->claimNextTask(null, 'worker-prio-2');
    expect($secondTask)->not->toBeNull()
        ->and($secondTask['recipient_external_id'])->toBe($highNormalRecipient->external_id);

    // 3rd claim: low-priority recipient
    $thirdTask = $service->claimNextTask(null, 'worker-prio-3');
    expect($thirdTask)->not->toBeNull()
        ->and($thirdTask['recipient_external_id'])->toBe($lowRecipient->external_id);
});

it('displays Tackle Next queue, pushes up by overdue tasks, boosts single campaigns, and filters overdue-only in LinkedinCampaignIndex', function () {
    $overdueCampaign = LinkedinCampaign::create([
        'name' => 'Backlog Blitz Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_PAUSED,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    $otherCampaign = LinkedinCampaign::create([
        'name' => 'Zero Overdue Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    $lead = Lead::create([
        'external_id' => Str::uuid()->toString(),
        'title' => 'Overdue Prospect',
        'relay_status' => 'active',
        'linkedin' => 'https://www.linkedin.com/in/overdue-prospect',
    ]);

    LinkedinCampaignRecipient::create([
        'linkedin_campaign_id' => $overdueCampaign->id,
        'lead_id' => $lead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/overdue-prospect',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
    ]);

    Task::create([
        'name' => 'Urgent overdue touch',
        'taskable_type' => Lead::class,
        'taskable_id' => $lead->id,
        'due_at' => now()->subDays(7),
    ]);

    $component = Livewire::test(LinkedinCampaignIndex::class)
        ->assertSee('Tackle Next')
        ->assertSee('Backlog Blitz Campaign')
        ->assertSee('1 overdue task')
        ->assertSee('Zero Overdue Campaign');

    // Filter to Overdue Only
    $component->set('onlyOverdue', true)
        ->assertSee('Backlog Blitz Campaign')
        ->assertDontSee('Zero Overdue Campaign');

    // Push up by overdue tasks
    $component->call('pushUpByOverdueTasks')
        ->assertSet('sortBy', ['column' => 'overdue_tasks_count', 'direction' => 'desc']);

    expect($overdueCampaign->fresh()->priority)->toBe(1)
        ->and($otherCampaign->fresh()->priority)->toBe(0);

    // Manual single-campaign boost
    $component->call('boostCampaign', $otherCampaign->id);
    expect($otherCampaign->fresh()->priority)->toBeGreaterThan($overdueCampaign->fresh()->priority);
});

it('ranks and pushes up campaigns by queue-native due recipients when zero overdue CRM tasks exist', function () {
    $coldQueueCampaign = LinkedinCampaign::create([
        'name' => 'Cold Connections Queue',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    $warmFollowUpCampaign = LinkedinCampaign::create([
        'name' => 'Warm Follow-Ups Queue',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 24, 'body' => 'Following up'],
        ],
    ]);

    $emptyCampaign = LinkedinCampaign::create([
        'name' => 'Empty Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => 4,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
        ],
    ]);

    // 3 cold queued recipients in coldQueueCampaign
    for ($i = 1; $i <= 3; $i++) {
        LinkedinCampaignRecipient::create([
            'linkedin_campaign_id' => $coldQueueCampaign->id,
            'linkedin_url' => "https://www.linkedin.com/in/cold-lead-{$i}",
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'next_action_at' => now()->subHour(),
        ]);
    }

    // 2 warm in_sequence recipients in warmFollowUpCampaign
    for ($i = 1; $i <= 2; $i++) {
        LinkedinCampaignRecipient::create([
            'linkedin_campaign_id' => $warmFollowUpCampaign->id,
            'linkedin_url' => "https://www.linkedin.com/in/warm-lead-{$i}",
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'next_action_at' => now()->subMinutes(30),
        ]);
    }

    $service = app(OutreachCampaignPriorityService::class);

    // nextUpCampaigns surfaces both campaigns even with 0 overdue tasks, ranking warm above cold (after boosted empty)
    $nextUp = $service->nextUpCampaigns(5);
    expect($nextUp)->toHaveCount(3)
        ->and($nextUp[0]['campaign']->id)->toBe($emptyCampaign->id)
        ->and($nextUp[1]['campaign']->id)->toBe($warmFollowUpCampaign->id)
        ->and($nextUp[1]['due_now_warm_count'])->toBe(2)
        ->and($nextUp[1]['due_now_total_count'])->toBe(2)
        ->and($nextUp[2]['campaign']->id)->toBe($coldQueueCampaign->id)
        ->and($nextUp[2]['due_now_warm_count'])->toBe(0)
        ->and($nextUp[2]['due_now_total_count'])->toBe(3);

    // pushUpByOverdueTasks falls back to queue readiness: warm = 2*5 + 2 = 12, cold = 0*5 + 3 = 3, empty = 0
    $pushResult = $service->pushUpByOverdueTasks();
    expect($pushResult['prioritized_campaigns'])->toBe(2)
        ->and($pushResult['total_overdue_tasks_covered'])->toBe(0)
        ->and($pushResult['total_due_recipients_covered'])->toBe(5)
        ->and($warmFollowUpCampaign->fresh()->priority)->toBe(12)
        ->and($coldQueueCampaign->fresh()->priority)->toBe(3)
        ->and($emptyCampaign->fresh()->priority)->toBe(0);
});
