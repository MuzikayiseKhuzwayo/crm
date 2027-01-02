<?php

use App\Models\User;
use Carbon\Carbon;
use VentureDrake\LaravelCrm\Models\Activity;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

afterEach(function () {
    Carbon::setTestNow();
});

test('enrollLeads resolves lead and person linkedin urls, skips non-personal urls, and deduplicates per team', function () {
    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Enrollment Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $otherCampaignSameTeam = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Existing Active Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $otherTeamCampaign = LinkedinCampaign::create([
        'team_id' => 2,
        'name' => 'Other Team Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    // Pre-existing active recipient on same team
    LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $otherCampaignSameTeam->id,
        'linkedin_url' => 'https://www.linkedin.com/in/already-enrolled/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
    ]);

    // Pre-existing recipient on DIFFERENT team (should NOT block team 1)
    LinkedinCampaignRecipient::create([
        'team_id' => 2,
        'linkedin_campaign_id' => $otherTeamCampaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/other-team-prospect/',
        'status' => LinkedinCampaignRecipient::STATUS_COMPLETED,
    ]);

    $leadDirect = Lead::create([
        'team_id' => 1,
        'title' => 'Direct URL Lead',
        'linkedin' => 'https://www.linkedin.com/in/Other-Team-Prospect/?utm_source=test',
    ]);

    $personWithUrl = Person::create([
        'team_id' => 1,
        'first_name' => 'Sarah',
        'last_name' => 'Connor',
        'linkedin' => 'linkedin.com/in/sarah-connor-99/',
    ]);
    $leadViaPerson = Lead::create([
        'team_id' => 1,
        'title' => 'Fallback Person URL Lead',
        'person_id' => $personWithUrl->id,
        'linkedin' => null,
    ]);

    $leadDuplicateExisting = Lead::create([
        'team_id' => 1,
        'title' => 'Duplicate Existing Lead',
        'linkedin' => 'https://za.linkedin.com/in/already-enrolled',
    ]);

    $leadDuplicateInBatch = Lead::create([
        'team_id' => 1,
        'title' => 'Duplicate Batch Lead',
        'linkedin' => 'https://www.linkedin.com/in/sarah-connor-99?trk=abc',
    ]);

    $leadCompanyPage = Lead::create([
        'team_id' => 1,
        'title' => 'Company Page Only',
        'linkedin' => 'https://www.linkedin.com/company/acme-corp/',
    ]);

    $leadNoUrl = Lead::create([
        'team_id' => 1,
        'title' => 'No URL Lead',
        'linkedin' => null,
    ]);

    $summary = $service->enrollLeads($campaign, collect([
        $leadDirect,
        $leadViaPerson,
        $leadDuplicateExisting,
        $leadDuplicateInBatch,
        $leadCompanyPage,
        $leadNoUrl,
    ]));

    expect($summary['enrolled'])->toBe(2)
        ->and($summary['skipped_no_url'])->toBe(2)
        ->and($summary['skipped_duplicate'])->toBe(2)
        ->and($campaign->fresh()->total_recipients)->toBe(2)
        ->and(collect($summary['recipients'])->pluck('normalized_linkedin_slug')->all())
        ->toEqualCanonicalizing(['other-team-prospect', 'sarah-connor-99']);
});

test('claimNextTask reclaims expired leases, claims atomically, renders payload, and completeTask logs CRM activity', function () {
    $now = Carbon::parse('2026-11-25 10:00:00', 'Africa/Johannesburg')->utc();
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $connectTemplate = LinkedinTemplate::create([
        'team_id' => 1,
        'name' => 'Connect Note',
        'type' => LinkedinTemplate::TYPE_CONNECT_NOTE,
        'body' => 'Hi {{first_name}}, saw you lead {{company|your team}}.',
    ]);

    $dmTemplate = LinkedinTemplate::create([
        'team_id' => 1,
        'name' => 'DM 1',
        'type' => LinkedinTemplate::TYPE_DM,
        'body' => 'Thanks for connecting {{first_name}}!',
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Founders Q4',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 180,
        'max_delay_seconds' => 240,
        'timezone' => 'Africa/Johannesburg',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'template_id' => $connectTemplate->id, 'delay_hours' => 0],
            ['step' => 2, 'action' => 'dm', 'template_id' => $dmTemplate->id, 'delay_hours' => 24],
        ],
    ]);

    $org = Organization::create(['team_id' => 1, 'name' => 'Hyperion Labs']);
    $person = Person::create([
        'team_id' => 1,
        'first_name' => 'Elena',
        'last_name' => 'Vance',
        'organization_id' => $org->id,
    ]);
    $lead = Lead::create([
        'team_id' => 1,
        'title' => 'Hyperion Labs - CTO',
        'person_id' => $person->id,
        'organization_id' => $org->id,
    ]);

    // Expired lease should be reclaimed and then claimed by worker-2
    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'linkedin_url' => 'https://www.linkedin.com/in/elena-vance',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'stale-token',
        'leased_at' => $now->copy()->subMinutes(10),
        'lease_expires_at' => $now->copy()->subMinutes(2),
        'worker_id' => 'dead-worker',
    ]);

    $task = $service->claimNextTask(1, 'worker-2', 300);

    expect($task)->not->toBeNull()
        ->and($task['recipient_external_id'])->toBe($recipient->external_id)
        ->and($task['lease_token'])->not->toBe('stale-token')
        ->and($task['action'])->toBe('connect')
        ->and($task['step'])->toBe(1)
        ->and($task['linkedin_url'])->toBe('https://www.linkedin.com/in/elena-vance')
        ->and($task['message_body'])->toBe('Hi Elena, saw you lead Hyperion Labs.')
        ->and($task['person_name'])->toBe('Elena Vance')
        ->and($task['company_name'])->toBe('Hyperion Labs');

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_LEASED)
        ->and($recipient->worker_id)->toBe('worker-2')
        ->and($campaign->fresh()->last_worker_heartbeat_at)->not->toBeNull();

    // Second worker cannot claim the already-leased recipient
    expect($service->claimNextTask(1, 'worker-3'))->toBeNull();

    // Wrong lease token is rejected
    expect(fn () => $service->completeTask($recipient, 'wrong-token', []))
        ->toThrow(RuntimeException::class);

    // Completing step 1 (connect) transitions to connect_sent and logs CRM Note + Activity
    $service->completeTask($recipient, $task['lease_token'], [
        'message_body' => $task['message_body'],
    ]);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT)
        ->and($recipient->current_step)->toBe(1)
        ->and($recipient->connect_sent_at)->not->toBeNull()
        ->and($recipient->lease_token)->toBeNull()
        ->and($campaign->fresh()->connects_sent_count)->toBe(1)
        ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_CONNECT_SENT)->count())->toBe(1)
        ->and(Note::where('noteable_id', $lead->id)->count())->toBe(1)
        ->and(Activity::where('timelineable_id', $lead->id)->count())->toBe(1);
});

test('failTask handles already_connected fast-forward, pending_invite, skip codes, and transient retries', function () {
    $now = Carbon::parse('2026-11-25 10:00:00', 'Africa/Johannesburg')->utc();
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Error Handling Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'timezone' => 'Africa/Johannesburg',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'Hello DM', 'delay_hours' => 0],
        ],
    ]);

    // 1. already_connected fast-forwards directly to first DM step
    $r1 = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/already-conn',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'tok-1',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($r1, 'tok-1', 'already_connected');
    $r1->refresh();

    expect($r1->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($r1->connected_at)->not->toBeNull()
        ->and($r1->current_step)->toBe(1)
        ->and($r1->next_action_at)->not->toBeNull();

    // Next claim should immediately yield step 2 (dm)
    $dmTask = $service->claimNextTask(1, 'worker-1');
    expect($dmTask)->not->toBeNull()
        ->and($dmTask['action'])->toBe('dm')
        ->and($dmTask['step'])->toBe(2);

    // Completing the final DM step marks recipient completed
    $service->completeTask($r1->fresh(), $dmTask['lease_token'], ['message_body' => 'Hello DM']);
    expect($r1->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_COMPLETED)
        ->and($r1->fresh()->completed_at)->not->toBeNull();

    // 2. pending_invite marks connect_sent
    $r2 = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/pending-inv',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'tok-2',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($r2, 'tok-2', 'pending_invite');
    expect($r2->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT);

    // 3. email_required / profile_unavailable / cannot_message mark skipped
    foreach (['email_required', 'profile_unavailable', 'cannot_message'] as $idx => $code) {
        $rSkip = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_url' => 'https://www.linkedin.com/in/skip-'.$idx,
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'lease_token' => 'tok-skip-'.$idx,
            'lease_expires_at' => $now->copy()->addMinutes(5),
        ]);

        $service->failTask($rSkip, 'tok-skip-'.$idx, $code, 'Reason '.$code);
        expect($rSkip->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
            ->and($rSkip->fresh()->last_error_code)->toBe($code);
    }

    // 3b. LinkedIn post-accept cannot_message retries with backoff before marking skipped
    $rPostAccept = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/post-accept-lag',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subHour(),
        'connected_at' => $now->copy()->subMinute(),
        'lease_token' => 'tok-lag-1',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($rPostAccept, 'tok-lag-1', 'cannot_message', 'Not a 1st-degree connection yet.');
    $rPostAccept->refresh();
    expect($rPostAccept->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($rPostAccept->attempt_count)->toBe(1)
        ->and($rPostAccept->next_action_at->isAfter($now))->toBeTrue();

    $rPostAccept->update(['status' => LinkedinCampaignRecipient::STATUS_LEASED, 'lease_token' => 'tok-lag-2']);
    $service->failTask($rPostAccept, 'tok-lag-2', 'cannot_message', 'Not a 1st-degree connection yet.');
    $rPostAccept->refresh();
    expect($rPostAccept->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($rPostAccept->attempt_count)->toBe(2);

    $rPostAccept->update(['status' => LinkedinCampaignRecipient::STATUS_LEASED, 'lease_token' => 'tok-lag-3']);
    $service->failTask($rPostAccept, 'tok-lag-3', 'cannot_message', 'Not a 1st-degree connection yet.');
    $rPostAccept->refresh();
    expect($rPostAccept->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($rPostAccept->last_error_code)->toBe('cannot_message');

    // 4. transient_dom_error retries twice with backoff, then marks failed on 3rd attempt
    $rTransient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/transient-user',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'tok-t1',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($rTransient, 'tok-t1', 'transient_dom_error', 'Button missing');
    $rTransient->refresh();
    expect($rTransient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($rTransient->attempt_count)->toBe(1)
        ->and($rTransient->next_action_at->isAfter($now))->toBeTrue();

    $rTransient->update(['status' => LinkedinCampaignRecipient::STATUS_LEASED, 'lease_token' => 'tok-t2']);
    $service->failTask($rTransient, 'tok-t2', 'transient_dom_error', 'Button missing again');
    $rTransient->refresh();
    expect($rTransient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($rTransient->attempt_count)->toBe(2);

    $rTransient->update(['status' => LinkedinCampaignRecipient::STATUS_LEASED, 'lease_token' => 'tok-t3']);
    $service->failTask($rTransient, 'tok-t3', 'transient_dom_error', 'Third failure');
    $rTransient->refresh();
    expect($rTransient->status)->toBe(LinkedinCampaignRecipient::STATUS_FAILED)
        ->and($rTransient->attempt_count)->toBe(3)
        ->and($campaign->fresh()->failed_count)->toBe(1);
});

test('failTask trips circuit breaker across all active campaigns for the team on rate_limited or captcha_detected', function (string $errorCode) {
    $now = Carbon::parse('2026-11-25 10:00:00', 'Africa/Johannesburg')->utc();
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign1 = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Team 1 Campaign A',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $campaign2 = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Team 1 Campaign B',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $otherTeamCampaign = LinkedinCampaign::create([
        'team_id' => 2,
        'name' => 'Team 2 Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign1->id,
        'linkedin_url' => 'https://www.linkedin.com/in/breaker-trigger',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'lease_token' => 'tok-cb',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($recipient, 'tok-cb', $errorCode, 'LinkedIn challenge triggered');

    expect($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($recipient->fresh()->lease_token)->toBeNull()
        ->and($campaign1->fresh()->status)->toBe(LinkedinCampaign::STATUS_CIRCUIT_BROKEN)
        ->and($campaign1->fresh()->circuit_broken_reason)->toBe($errorCode)
        ->and($campaign1->fresh()->circuit_broken_at)->not->toBeNull()
        ->and($campaign2->fresh()->status)->toBe(LinkedinCampaign::STATUS_CIRCUIT_BROKEN)
        ->and($campaign2->fresh()->circuit_broken_reason)->toBe($errorCode)
        ->and($otherTeamCampaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_ACTIVE)
        ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_CIRCUIT_BREAKER_TRIPPED)->count())->toBe(2);
})->with([
    'rate_limited',
    'captcha_detected',
    'auth_expired',
]);

test('syncInboxEvents promotes accepted connects and halts sequence while marking lead engaged on reply', function () {
    $now = Carbon::parse('2026-11-25 10:00:00', 'Africa/Johannesburg')->utc();
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Inbox Sync Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 60,
        'max_delay_seconds' => 120,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'Follow up DM', 'delay_hours' => 12],
        ],
    ]);

    $leadAccepted = Lead::create([
        'team_id' => 1,
        'title' => 'Accepted Prospect',
        'relay_status' => 'active',
    ]);

    $leadReplied = Lead::create([
        'team_id' => 1,
        'title' => 'Replied Prospect',
        'relay_status' => 'active',
    ]);

    $acceptedRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $leadAccepted->id,
        'linkedin_url' => 'https://www.linkedin.com/in/accepted-user/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDay(),
    ]);

    $repliedRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $leadReplied->id,
        'linkedin_url' => 'https://www.linkedin.com/in/replied-user/',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
        'next_action_at' => $now->copy()->addHours(24),
    ]);

    $result = $service->syncInboxEvents(
        1,
        ['accepted-user'],
        [
            [
                'slug' => 'replied-user',
                'snippet' => 'Yes, happy to jump on a quick call Thursday!',
                'replied_at' => $now->toIso8601String(),
            ],
        ]
    );

    expect($result)->toBe([
        'accepted' => 1,
        'replied' => 1,
        'outbound_synced' => 0,
        'comment_replies_unlocked' => 0,
    ]);

    $acceptedRecipient->refresh();
    expect($acceptedRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($acceptedRecipient->connected_at)->not->toBeNull()
        ->and($acceptedRecipient->next_action_at)->not->toBeNull()
        ->and($acceptedRecipient->next_action_at->greaterThanOrEqualTo($now->copy()->addHours(12)->addSeconds(60)))->toBeTrue();

    $repliedRecipient->refresh();
    expect($repliedRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
        ->and($repliedRecipient->replied_at)->not->toBeNull()
        ->and($repliedRecipient->next_action_at)->toBeNull()
        ->and($leadReplied->fresh()->relay_status)->toBe('engaged')
        ->and($campaign->fresh()->accepted_count)->toBe(1)
        ->and($campaign->fresh()->replied_count)->toBe(1);

    $replyNote = Note::where('noteable_id', $leadReplied->id)->first();
    $replyActivity = OutreachActivity::where('lead_id', $leadReplied->id)
        ->where('activity_type', OutreachActivity::TYPE_MESSAGE_RECEIVED)
        ->first();
    expect($replyNote)->not->toBeNull()
        ->and($replyNote->content)->toContain('Yes, happy to jump on a quick call Thursday!')
        ->and($replyActivity)->not->toBeNull()
        ->and(Activity::where('timelineable_id', $leadReplied->id)->where('recordable_id', $replyActivity->id)->count())->toBe(1);
});

test('syncInboxEvents handles manual outbound DMs idempotently and advances stage and next_action_at', function () {
    $now = Carbon::parse('2026-11-27 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $pipeline = Pipeline::create([
        'name' => 'Lead Funnel',
        'model' => Lead::class,
        'default' => true,
        'order' => 1,
    ]);
    $stageCold = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Cold Prospect', 'order' => 1]);
    $stageConnectSent = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Connection Request Sent', 'order' => 2]);
    $stageConnectedDm = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Connected / DM Sent', 'order' => 3]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Manual Sync Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ['step' => 3, 'action' => 'dm', 'body' => 'DM 2', 'delay_hours' => 48],
        ],
    ]);

    $lead = Lead::create([
        'team_id' => 1,
        'title' => 'John Smith Lead',
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $stageConnectSent->id,
        'pipeline_stage_order' => 2,
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/john-smith/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDay(),
    ]);

    $sentAt = $now->copy()->subMinutes(15);

    // First sync with "You:" prefix records outbound message, advances step to 2, schedules step 3 (+48h), advances stage
    $first = $service->syncInboxEvents(1, [], [], [
        [
            'slug' => 'john-smith',
            'snippet' => 'You: Hey John, thanks for connecting! Check https://dubstrata.com/research',
            'sent_at' => $sentAt->toIso8601String(),
        ],
    ]);

    expect($first)->toBe([
        'accepted' => 0,
        'replied' => 0,
        'outbound_synced' => 1,
        'comment_replies_unlocked' => 0,
    ]);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->current_step)->toBe(2)
        ->and($recipient->connected_at)->not->toBeNull()
        ->and($recipient->last_dm_sent_at->equalTo($sentAt))->toBeTrue()
        ->and($recipient->next_action_at->equalTo($sentAt->copy()->addHours(48)))->toBeTrue()
        ->and($lead->fresh()->pipeline_stage_id)->toBe($stageConnectedDm->id)
        ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)->count())->toBe(1);

    // Second sync with same text (without "You:" and different URL/punctuation) is an idempotent no-op
    $second = $service->syncInboxEvents(1, [], [], [
        [
            'slug' => 'john-smith',
            'snippet' => 'hey john thanks for connecting check https://other.example/url',
            'sent_at' => $now->toIso8601String(),
        ],
    ]);

    expect($second)->toBe([
        'accepted' => 0,
        'replied' => 0,
        'outbound_synced' => 0,
        'comment_replies_unlocked' => 0,
    ])
        ->and($recipient->fresh()->current_step)->toBe(2)
        ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)->count())->toBe(1);
});

test('completeTask supports completed_step and prior_outbound_count jumps and logs idempotent message', function () {
    $now = Carbon::parse('2026-11-27 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Co-Pilot Jump Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ['step' => 3, 'action' => 'dm', 'body' => 'DM 2', 'delay_hours' => 24],
            ['step' => 4, 'action' => 'dm', 'body' => 'DM 3', 'delay_hours' => 72],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/jump-prospect/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connected_at' => $now->copy()->subHour(),
        'next_action_at' => $now->copy()->subMinute(),
    ]);

    $task = $service->claimNextTask(1, 'copilot-worker');
    expect($task['step'])->toBe(2)
        ->and($task['step_messages'])->toHaveCount(3);

    // Co-Pilot user selects DM 2 (step 3) with 1 prior outbound message
    $service->completeTask($recipient->fresh(), $task['lease_token'], [
        'sent_text' => 'Hey, floating this back up...',
        'completed_step' => 3,
        'prior_outbound_count' => 1,
    ]);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->current_step)->toBe(3)
        ->and($recipient->next_action_at->equalTo($now->copy()->addHours(72)))->toBeTrue()
        ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)->count())->toBe(1);

    // Later inbox sync reporting the exact same worker-sent DM is ignored (no double-advance)
    $sync = $service->syncInboxEvents(1, [], [], [
        ['slug' => 'jump-prospect', 'snippet' => 'You: Hey, floating this back up...'],
    ]);
    expect($sync['outbound_synced'])->toBe(0)
        ->and($recipient->fresh()->current_step)->toBe(3);
});

test('failTask reconciles step_already_sent without failing or burning DM quota', function () {
    $now = Carbon::parse('2026-11-27 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Reconcile Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ['step' => 3, 'action' => 'dm', 'body' => 'DM 2', 'delay_hours' => 24],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/reconcile-user/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'lease_token' => 'tok-reconcile',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask(
        $recipient,
        'tok-reconcile',
        'step_already_sent',
        'Skipped DM: prior intro already sent.',
        [
            'prior_outbound_count' => 1,
            'last_sender' => 'self',
            'last_outbound_snippet' => 'Hey John, thanks for connecting!',
        ]
    );

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->current_step)->toBe(2)
        ->and($recipient->last_error_code)->toBeNull()
        ->and($recipient->next_action_at->equalTo($now->copy()->addHours(24)))->toBeTrue()
        ->and($campaign->fresh()->failed_count)->toBe(0)
        ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_DM_SENT)->count())->toBe(0)
        ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_STEP_RECONCILED)->count())->toBe(1)
        ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)->count())->toBe(1);
});

test('claimNextTask prioritizes DMs over connects, skips stop-outreach stages, and enforces independent quotas', function () {
    $now = Carbon::parse('2026-11-27 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $pipeline = Pipeline::create([
        'name' => 'Lead Funnel',
        'model' => Lead::class,
        'default' => true,
        'order' => 1,
    ]);
    $stageCold = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Cold Prospect', 'order' => 1]);
    $stageQualified = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Engaged / Qualified', 'order' => 4]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Priority Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 1,
        'daily_dm_limit' => 10,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}}'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1 {{first_name}}', 'delay_hours' => 0],
        ],
    ]);

    // Exhaust daily connect quota (1/1 used today)
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'step' => 1,
        'occurred_at' => $now->copy()->subMinutes(10),
    ]);

    // Stop-outreach lead (Qualified) should never be claimed even though connected & due
    $qualifiedLead = Lead::create([
        'team_id' => 1,
        'title' => 'Qualified Lead',
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $stageQualified->id,
        'pipeline_stage_order' => 4,
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $qualifiedLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/qualified-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'next_action_at' => $now->copy()->subHours(2),
    ]);

    // Cold connect recipient (blocked by exhausted connect quota)
    $coldLead = Lead::create([
        'team_id' => 1,
        'title' => 'Cold Lead',
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $stageCold->id,
        'pipeline_stage_order' => 1,
    ]);
    LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $coldLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/cold-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'next_action_at' => $now->copy()->subHours(3),
    ]);

    // Connected DM recipient (should be claimed despite exhausted connect quota!)
    $dmRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/ready-dm/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'next_action_at' => $now->copy()->subMinute(),
    ]);

    $claimed = $service->claimNextTask(1, 'worker-priority');
    expect($claimed)->not->toBeNull()
        ->and($claimed['recipient_external_id'])->toBe($dmRecipient->external_id)
        ->and($claimed['action'])->toBe('dm')
        ->and($claimed['step'])->toBe(2)
        ->and($claimed['outbound_messages_count'])->toBe(0);

    // Next claim should return null (qualified lead skipped, cold connect blocked by connect quota)
    expect($service->claimNextTask(1, 'worker-priority'))->toBeNull();
});

test('failTask marks operator_skipped as skipped without requeuing', function () {
    $now = Carbon::parse('2026-12-01 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Operator Skip Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/operator-skip-user/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'lease_token' => 'tok-skip',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($recipient, 'tok-skip', 'operator_skipped', 'Skipped by operator in Co-Pilot mode.');

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($recipient->next_action_at)->toBeNull()
        ->and($recipient->last_error_code)->toBe('operator_skipped');
});

test('claimNextTask normalizes follow_up to dm and prioritizes fresh tasks ahead of retries', function () {
    $now = Carbon::parse('2026-12-01 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Retry Anti-Starvation Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'Follow up 1', 'delay_hours' => 72],
        ],
    ]);

    $retrying = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/retrying-user/',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
        'attempt_count' => 2,
        'next_action_at' => $now->copy()->subMinutes(10),
    ]);

    $freshQueued = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/fresh-queued-user/',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'attempt_count' => 0,
        'next_action_at' => $now->copy()->subMinute(),
    ]);

    // Fresh queued task must not be starved by retrying in_sequence task
    $first = $service->claimNextTask(1, 'worker-1');
    expect($first)->not->toBeNull()
        ->and($first['recipient_external_id'])->toBe($freshQueued->external_id)
        ->and($first['action'])->toBe('connect');

    // Retrying follow_up task is claimed next and normalized to action=dm
    $second = $service->claimNextTask(1, 'worker-1');
    expect($second)->not->toBeNull()
        ->and($second['recipient_external_id'])->toBe($retrying->external_id)
        ->and($second['action'])->toBe('dm')
        ->and($second['step'])->toBe(3);
});

test('completeTask does not skip step 3 when connect note appears as prior_outbound_count=1', function () {
    $now = Carbon::parse('2026-12-01 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Step Accuracy Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect note'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ['step' => 4, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 96],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/step-accuracy-user/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDay(),
        'connected_at' => $now->copy()->subHours(4),
        'lease_token' => 'tok-step2',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->completeTask($recipient, 'tok-step2', [
        'sent_text' => 'Thanks for connecting!',
        'completed_step' => 2,
        'prior_outbound_count' => 1,
    ]);

    $recipient->refresh();
    expect($recipient->current_step)->toBe(2)
        ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->next_action_at->equalTo($now->copy()->addHours(72)))->toBeTrue();
});

test('failTask marks closed_warm as replied/engaged and closed_cold as skipped/closed lost', function () {
    $now = Carbon::parse('2026-12-01 11:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $pipeline = Pipeline::create([
        'name' => 'Lead Funnel',
        'model' => Lead::class,
        'default' => true,
        'order' => 1,
    ]);
    $legacyLost = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Closed Lost', 'order' => 0]);
    $stageConnected = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Connected / DM Sent', 'order' => 3]);
    $stageEngaged = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Engaged / Qualified', 'order' => 4]);
    $stageLost = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Closed Lost', 'order' => 8]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Disposition Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
        ],
    ]);

    $warmLead = Lead::create([
        'team_id' => 1,
        'title' => 'Warm Lead',
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $stageConnected->id,
        'pipeline_stage_order' => 3,
    ]);
    $warmRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $warmLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/warm-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 2,
        'lease_token' => 'tok-warm',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $coldLead = Lead::create([
        'team_id' => 1,
        'title' => 'Cold Lead',
        'pipeline_id' => $pipeline->id,
        'pipeline_stage_id' => $stageConnected->id,
        'pipeline_stage_order' => 3,
    ]);
    $coldRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $coldLead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/cold-lead/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 2,
        'lease_token' => 'tok-cold',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($warmRecipient, 'tok-warm', 'closed_warm', 'Promised to get back next month.');
    $service->failTask($coldRecipient, 'tok-cold', 'closed_cold', 'Not interested.');

    $warmRecipient->refresh();
    $coldRecipient->refresh();

    expect($warmRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
        ->and($warmRecipient->next_action_at)->toBeNull()
        ->and($warmRecipient->last_error_code)->toBe('closed_warm')
        ->and($warmLead->fresh()->pipeline_stage_id)->toBe($stageEngaged->id)
        ->and($warmLead->fresh()->relay_status)->toBe('engaged')
        ->and($coldRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($coldRecipient->next_action_at)->toBeNull()
        ->and($coldRecipient->last_error_code)->toBe('closed_cold')
        ->and($coldLead->fresh()->pipeline_stage_id)->toBe($stageLost->id)
        ->and($coldLead->fresh()->pipeline_stage_id)->not->toBe($legacyLost->id);
});

test('syncInboxEvents ignores outbound echo snippets in replies while recording real prospect replies', function () {
    $now = Carbon::parse('2026-12-01 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Echo Guard Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}} — saw your quant work at {{company|your desk}}. Glad to connect.'],
            ['step' => 2, 'action' => 'dm', 'body' => 'Thanks for connecting, {{first_name}}. Checking in on systematic research.', 'delay_hours' => 4],
        ],
    ]);

    $personEcho = Person::create(['team_id' => 1, 'first_name' => 'Parth', 'last_name' => 'Ojha']);
    $echoRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $personEcho->id,
        'linkedin_url' => 'https://www.linkedin.com/in/parth-echo/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDay(),
        'connected_at' => $now->copy()->subHour(),
        'next_action_at' => $now,
    ]);

    LinkedinOutreachMessage::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_campaign_recipient_id' => $echoRecipient->id,
        'direction' => LinkedinOutreachMessage::DIRECTION_OUTBOUND,
        'step' => 0,
        'source' => LinkedinOutreachMessage::SOURCE_WORKER,
        'body_snippet' => 'Hi Parth — saw your quant work at your desk. Glad to connect.',
        'content_hash' => LinkedinOutreachMessage::computeContentHash('Hi Parth — saw your quant work at your desk. Glad to connect.'),
        'occurred_at' => $now->copy()->subDay(),
    ]);

    $personReal = Person::create(['team_id' => 1, 'first_name' => 'Elena', 'last_name' => 'Vance']);
    $realRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $personReal->id,
        'linkedin_url' => 'https://www.linkedin.com/in/elena-real/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDay(),
        'connected_at' => $now->copy()->subHour(),
        'next_action_at' => $now,
    ]);

    $counts = $service->syncInboxEvents(1, [], [
        [
            'slug' => 'parth-echo',
            'snippet' => 'Muzikayise Khuzwayo: Hi Parth — saw your quant work at your desk...',
            'replied_at' => $now->toIso8601String(),
        ],
        [
            'slug' => 'elena-real',
            'snippet' => 'Elena Vance: Sure, send over the 1-page PDF summary.',
            'replied_at' => $now->toIso8601String(),
        ],
    ]);

    $echoRecipient->refresh();
    $realRecipient->refresh();

    expect($counts['replied'])->toBe(1)
        ->and($echoRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($echoRecipient->replied_at)->toBeNull()
        ->and($realRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
        ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $echoRecipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_INBOUND)
            ->count())->toBe(0);
});

test('claimNextTask does not let >50 quota-blocked DM recipients starve queued connect tasks', function () {
    $now = Carbon::parse('2026-12-01 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'DM Quota Overflow Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 10,
        'daily_dm_limit' => 1,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
        ],
    ]);

    // Exhaust daily_dm_limit = 1
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
        'step' => 2,
        'occurred_at' => $now->copy()->subMinutes(5),
    ]);

    // Create 55 due DM recipients (exceeding the 50-row candidate window)
    for ($i = 1; $i <= 55; $i++) {
        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_url' => "https://www.linkedin.com/in/dm-blocked-{$i}/",
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'next_action_at' => $now->copy()->subMinutes(10),
        ]);
    }

    $queued = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/queued-connect-ready/',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'next_action_at' => $now->copy()->subMinute(),
    ]);

    $claimed = $service->claimNextTask(1, 'worker-1');
    expect($claimed)->not->toBeNull()
        ->and($claimed['recipient_external_id'])->toBe($queued->external_id)
        ->and($claimed['action'])->toBe('connect');
});

test('failTask pending_invite and syncInboxEvents accepted reset stale attempt_count and error fields', function () {
    $now = Carbon::parse('2026-12-01 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Reset Attempt Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/stale-attempt-user/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 0,
        'attempt_count' => 2,
        'last_error_code' => 'transient_dom_error',
        'last_error_message' => 'Timed out previously',
        'lease_token' => 'tok-pending',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($recipient, 'tok-pending', 'pending_invite', 'Connection invitation is already pending.');

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT)
        ->and($recipient->attempt_count)->toBe(0)
        ->and($recipient->last_error_code)->toBe('pending_invite');

    $service->syncInboxEvents(1, ['stale-attempt-user'], []);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($recipient->attempt_count)->toBe(0)
        ->and($recipient->last_error_code)->toBeNull()
        ->and($recipient->last_error_message)->toBeNull();
});

test('failTask reply_detected clears lease, marks replied, logs CRM note/activity, and engages lead', function () {
    $now = Carbon::parse('2026-12-02 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Reply Fail Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
        ],
    ]);

    $lead = Lead::create([
        'team_id' => 1,
        'title' => 'Reply Fail Lead',
        'relay_status' => 'active',
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/reply-fail-user/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 2,
        'lease_token' => 'tok-reply',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($recipient, 'tok-reply', 'reply_detected', 'Prospect already replied.', [
        'reply_snippet' => 'Thanks, let us speak next Tuesday.',
    ]);

    $recipient->refresh();
    expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
        ->and($recipient->lease_token)->toBeNull()
        ->and($recipient->replied_at)->not->toBeNull()
        ->and($recipient->next_action_at)->toBeNull()
        ->and($campaign->fresh()->replied_count)->toBe(1)
        ->and($lead->fresh()->relay_status)->toBe('engaged')
        ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('direction', LinkedinOutreachMessage::DIRECTION_INBOUND)
            ->count())->toBe(1)
        ->and(Note::where('noteable_id', $lead->id)->count())->toBe(1)
        ->and(Activity::where('timelineable_id', $lead->id)->count())->toBe(1);
});

test('completeTask clamps completed_step so current_step never regresses below the claimed step', function () {
    $now = Carbon::parse('2026-12-02 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'No Regression Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ['step' => 4, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 96],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/no-regress-user/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 3,
        'connect_sent_at' => $now->copy()->subDays(5),
        'connected_at' => $now->copy()->subDays(4),
        'last_dm_sent_at' => $now->copy()->subDays(3),
        'lease_token' => 'tok-step4',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->completeTask($recipient, 'tok-step4', [
        'sent_text' => 'Custom quick reply',
        'completed_step' => 2,
    ]);

    $recipient->refresh();
    expect($recipient->current_step)->toBe(4)
        ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_COMPLETED);
});

test('syncInboxEvents ignores truncated outbound previews of recorded messages or sent connect notes and clears stale error fields on reply', function () {
    $now = Carbon::parse('2026-12-02 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Truncated Outbound Guard Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}} — saw your quant work at {{company|your desk}}. Glad to connect on LinkedIn.'],
            ['step' => 2, 'action' => 'dm', 'body' => 'Thanks for connecting, {{first_name}}. Wanted to share our latest research note on microstructure.', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'Quick follow-up {{first_name}} on the 1-page PDF.', 'delay_hours' => 72],
        ],
    ]);

    $personConnectOnly = Person::create(['team_id' => 1, 'first_name' => 'Mustapha', 'last_name' => 'Azzouz']);
    $connectNoteRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $personConnectOnly->id,
        'linkedin_url' => 'https://www.linkedin.com/in/mustapha-connect-only/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDay(),
        'connected_at' => $now->copy()->subHours(5),
        'next_action_at' => $now->copy()->subHour(),
    ]);

    $personDm2 = Person::create(['team_id' => 1, 'first_name' => 'Kelvin', 'last_name' => 'Tan']);
    $dm2Recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $personDm2->id,
        'linkedin_url' => 'https://www.linkedin.com/in/kelvin-dm2/',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
        'connect_sent_at' => $now->copy()->subDays(3),
        'connected_at' => $now->copy()->subDays(2),
        'last_dm_sent_at' => $now->copy()->subDays(2),
        'next_action_at' => $now->copy()->addDay(),
        'attempt_count' => 1,
        'last_error_code' => 'transient_dom_error',
        'last_error_message' => 'Composer did not open earlier.',
    ]);

    LinkedinOutreachMessage::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_campaign_recipient_id' => $dm2Recipient->id,
        'direction' => LinkedinOutreachMessage::DIRECTION_OUTBOUND,
        'step' => 2,
        'source' => LinkedinOutreachMessage::SOURCE_WORKER,
        'body_snippet' => 'Thanks for connecting, Kelvin. Wanted to share our latest research note on microstructure.',
        'content_hash' => LinkedinOutreachMessage::computeContentHash('Thanks for connecting, Kelvin. Wanted to share our latest research note on microstructure.'),
        'occurred_at' => $now->copy()->subDays(2),
    ]);

    // Truncated inbox previews must NOT advance steps, while a real reply clears stale error fields
    $counts = $service->syncInboxEvents(
        1,
        [],
        [
            [
                'slug' => 'kelvin-dm2',
                'snippet' => 'Yes please send the PDF.',
                'replied_at' => $now->toIso8601String(),
            ],
        ],
        [
            [
                'slug' => 'mustapha-connect-only',
                'snippet' => 'You: Hi Mustapha — saw your quant work at your desk...',
                'sent_at' => $now->toIso8601String(),
            ],
            [
                'slug' => 'kelvin-dm2',
                'snippet' => 'You: Thanks for connecting, Kelvin. Wanted to share...',
                'sent_at' => $now->toIso8601String(),
            ],
        ]
    );

    $connectNoteRecipient->refresh();
    $dm2Recipient->refresh();

    expect($counts['outbound_synced'])->toBe(0)
        ->and($counts['replied'])->toBe(1)
        ->and($connectNoteRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($connectNoteRecipient->current_step)->toBe(1)
        ->and($dm2Recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
        ->and($dm2Recipient->attempt_count)->toBe(0)
        ->and($dm2Recipient->last_error_code)->toBeNull()
        ->and($dm2Recipient->last_error_message)->toBeNull();
});

test('claimNextTask skips stop-outreach stage leads beyond 50 rows without starving fresh queued leads', function () {
    $now = Carbon::parse('2026-12-02 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $pipeline = Pipeline::create([
        'name' => 'Lead Funnel',
        'model' => Lead::class,
        'default' => true,
        'order' => 1,
    ]);
    $stageQualified = PipelineStage::create(['pipeline_id' => $pipeline->id, 'name' => 'Engaged / Qualified', 'order' => 4]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Stop Stage Anti-Starvation Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'daily_connect_limit' => 20,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
        ],
    ]);

    for ($i = 1; $i <= 55; $i++) {
        $lead = Lead::create([
            'team_id' => 1,
            'title' => "Qualified Lead {$i}",
            'pipeline_id' => $pipeline->id,
            'pipeline_stage_id' => $stageQualified->id,
            'pipeline_stage_order' => 4,
        ]);

        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'linkedin_url' => "https://www.linkedin.com/in/stop-stage-{$i}/",
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'next_action_at' => $now->copy()->subMinutes(10),
        ]);
    }

    $eligible = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/eligible-after-55/',
        'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
        'current_step' => 0,
        'next_action_at' => $now->copy()->subMinute(),
    ]);

    $claimed = $service->claimNextTask(1, 'worker-1');
    expect($claimed)->not->toBeNull()
        ->and($claimed['recipient_external_id'])->toBe($eligible->external_id);

    expect(LinkedinCampaignRecipient::where('linkedin_campaign_id', $campaign->id)
        ->where('status', LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->where('last_error_code', 'stop_stage_reached')
        ->count())->toBe(55);
});

test('failTask step_already_sent subtracts Step 1 connect note from prior_outbound_count so Step 3 is not skipped', function () {
    $now = Carbon::parse('2026-12-02 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Step Already Sent Connect Note Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}}, glad to connect.'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/connect-note-plus-dm1/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDays(2),
        'connected_at' => $now->copy()->subDay(),
        'lease_token' => 'tok-step-already',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    // Thread has 2 outbound messages: Step 1 connect note + manually sent Step 2 DM 1.
    $service->failTask($recipient, 'tok-step-already', 'step_already_sent', 'DM 1 already sent', [
        'prior_outbound_count' => 2,
        'last_outbound_snippet' => 'DM 1',
    ]);

    $recipient->refresh();
    expect($recipient->current_step)->toBe(2)
        ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->completed_at)->toBeNull()
        ->and($recipient->next_action_at)->not->toBeNull();
});

test('failTask circuit breaker preserves connected/in_sequence status via resolveReclaimStatus', function () {
    $now = Carbon::parse('2026-12-02 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Circuit Breaker DM Status Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
        ],
    ]);

    $dmRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/cb-in-sequence/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 2,
        'connect_sent_at' => $now->copy()->subDays(3),
        'connected_at' => $now->copy()->subDays(2),
        'last_dm_sent_at' => $now->copy()->subDay(),
        'lease_token' => 'tok-cb-dm',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->failTask($dmRecipient, 'tok-cb-dm', 'rate_limited', 'Rate limit warning detected.');

    $dmRecipient->refresh();
    expect($dmRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($dmRecipient->lease_token)->toBeNull()
        ->and($dmRecipient->last_error_code)->toBe('rate_limited')
        ->and($campaign->fresh()->status)->toBe(LinkedinCampaign::STATUS_CIRCUIT_BROKEN);
});

test('syncInboxEvents outbound sync clears stale lease, attempt_count, and error fields', function () {
    $now = Carbon::parse('2026-12-03 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Outbound Reset Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_url' => 'https://www.linkedin.com/in/manual-outbound-reset/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDays(2),
        'connected_at' => $now->copy()->subDay(),
        'lease_token' => 'tok-stale-outbound',
        'leased_at' => $now->copy()->subMinutes(2),
        'lease_expires_at' => $now->copy()->addMinutes(3),
        'worker_id' => 'worker-1',
        'attempt_count' => 2,
        'last_error_code' => 'transient_dom_error',
        'last_error_message' => 'Previous DOM failure.',
    ]);

    $counts = $service->syncInboxEvents(1, [], [], [
        [
            'slug' => 'manual-outbound-reset',
            'snippet' => 'You: Thanks for connecting — quick manual follow-up.',
            'sent_at' => $now->toIso8601String(),
        ],
    ]);

    $recipient->refresh();

    expect($counts['outbound_synced'])->toBe(1)
        ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($recipient->current_step)->toBe(2)
        ->and($recipient->lease_token)->toBeNull()
        ->and($recipient->leased_at)->toBeNull()
        ->and($recipient->lease_expires_at)->toBeNull()
        ->and($recipient->worker_id)->toBeNull()
        ->and($recipient->attempt_count)->toBe(0)
        ->and($recipient->last_error_code)->toBeNull()
        ->and($recipient->last_error_message)->toBeNull();
});

test('completeTask honors prior_outbound_count alongside completed_step when thread has prior manual DMs', function () {
    $now = Carbon::parse('2026-12-04 11:50:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $xCampaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'X Prior Outbound Campaign',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ['step' => 2, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 72],
            ['step' => 4, 'action' => 'follow_up', 'body' => 'DM 4', 'delay_hours' => 96],
        ],
    ]);

    $xRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $xCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'linkedin_url' => '',
        'profile_url' => 'https://x.com/lukerangewalker',
        'normalized_handle' => 'lukerangewalker',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 0,
        'lease_token' => 'tok-x-prior',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    // Worker sends a quick-reply (completed_step=1) after detecting 2 prior manual outbound DMs.
    $service->completeTask($xRecipient, 'tok-x-prior', [
        'sent_text' => 'Sharing the Pixel, Attribution & UTM Kit...',
        'completed_step' => 1,
        'prior_outbound_count' => 2,
    ]);

    $xRecipient->refresh();
    expect($xRecipient->current_step)->toBe(3)
        ->and($xRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($xRecipient->next_action_at->equalTo($now->copy()->addHours(96)))->toBeTrue()
        ->and(LinkedinOutreachEvent::where('linkedin_campaign_recipient_id', $xRecipient->id)
            ->where('action', LinkedinOutreachEvent::ACTION_DM_SENT)
            ->value('step'))->toBe(3);

    // LinkedIn recipient with a Step 1 connect note + 1 prior manual DM (prior_outbound_count=2)
    // must advance to Step 3 (DM 2), not Step 2 or Step 4.
    $liCampaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'LI Prior Outbound Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ['step' => 4, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 96],
        ],
    ]);

    $liRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $liCampaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/li-prior-outbound/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDays(2),
        'connected_at' => $now->copy()->subDay(),
        'lease_token' => 'tok-li-prior',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->completeTask($liRecipient, 'tok-li-prior', [
        'sent_text' => 'Custom DM sent after 1 manual DM',
        'completed_step' => 2,
        'prior_outbound_count' => 2,
    ]);

    $liRecipient->refresh();
    expect($liRecipient->current_step)->toBe(3)
        ->and($liRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
        ->and($liRecipient->next_action_at->equalTo($now->copy()->addHours(96)))->toBeTrue();
});

test('completeTask attributes pre-send thread_messages to their chronological steps rather than post-completion current_step', function () {
    $now = Carbon::parse('2026-12-04 13:33:43', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $lead = Lead::create([
        'team_id' => 1,
        'title' => 'Salha X Lead',
        'x_handle' => 'https://x.com/sociallyaziz',
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'X Step Attribution Campaign',
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ['step' => 2, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 72],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_X,
        'linkedin_url' => '',
        'profile_url' => 'https://x.com/sociallyaziz',
        'normalized_handle' => 'sociallyaziz',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 0,
        'lease_token' => 'tok-x-thread-steps',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $service->completeTask($recipient, 'tok-x-thread-steps', [
        'sent_text' => 'Sending over the 10-Minute Quick-Fix & Leak Checklist...',
        'completed_step' => 2,
        'prior_outbound_count' => 1,
        'thread_url' => 'https://x.com/sociallyaziz',
        'thread_messages' => [
            [
                'direction' => 'outbound',
                'body' => 'Hey Salha — pointed a research agent at sociallyaziz.com...',
                'occurred_at' => '2026-12-04T13:32:33Z',
                'timestamp_precision' => 'estimated',
            ],
        ],
    ]);

    $priorMsg = LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)
        ->where('source', LinkedinOutreachMessage::SOURCE_THREAD_RECONCILE)
        ->firstOrFail();
    $workerMsg = LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)
        ->where('source', LinkedinOutreachMessage::SOURCE_WORKER)
        ->firstOrFail();

    expect($priorMsg->step)->toBe(1)
        ->and($workerMsg->step)->toBe(2)
        ->and(OutreachActivity::where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('source', OutreachActivity::SOURCE_THREAD_SCRAPE)
            ->value('step'))->toBe(1);
});

test('syncInboxEvents ignores comment_replies with empty or unparseable slugs', function () {
    $now = Carbon::parse('2026-12-05 06:10:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Skool Warmup Guard',
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'comment', 'wait_for_reply' => true, 'delay_hours' => 0],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'DM'],
        ],
    ]);

    $nullHandleRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'linkedin_url' => '',
        'profile_url' => 'https://www.skool.com/@valid-user',
        'normalized_handle' => null,
        'status' => LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY,
        'current_step' => 1,
    ]);

    $result = $service->syncInboxEvents(
        1,
        [],
        [],
        [],
        LinkedinCampaign::PLATFORM_SKOOL,
        'techfusion_automata',
        [
            ['slug' => '   ', 'snippet' => 'Empty slug'],
            ['slug' => 'https://www.skool.com/', 'snippet' => 'Root URL'],
        ]
    );

    expect($result['comment_replies_unlocked'])->toBe(0)
        ->and($nullHandleRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY);
});

test('completeTask derives prior_outbound_count from historical thread_messages when worker reports 0 and preserves historical parsed timestamps', function () {
    $now = Carbon::parse('2026-12-06 04:50:37', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $lead = Lead::create([
        'team_id' => 1,
        'title' => 'Juan Cisneros Fund',
        'linkedin' => 'https://www.linkedin.com/in/juan-david-velasquez-moreno/',
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Dubstrata Historical Thread Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 0,
        'max_delay_seconds' => 0,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
            ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ['step' => 4, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 96],
            ['step' => 5, 'action' => 'follow_up', 'body' => 'DM 4', 'delay_hours' => 120],
            ['step' => 6, 'action' => 'follow_up', 'body' => 'DM 5', 'delay_hours' => 120],
            ['step' => 7, 'action' => 'follow_up', 'body' => 'DM 6', 'delay_hours' => 168],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/juan-david-velasquez-moreno/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDays(11),
        'connected_at' => $now->copy()->subDays(11),
        'lease_token' => 'tok-late-history',
        'lease_expires_at' => $now->copy()->addMinutes(5),
    ]);

    $historicalNov11Body = 'Great speaking with you yesterday, Juan. Sending DUBSTRATA_PORTAL_MATH_AND_MACRO_BRIEF.pdf now.';

    $service->completeTask($recipient, 'tok-late-history', [
        'sent_text' => $historicalNov11Body,
        'completed_step' => 2,
        'prior_outbound_count' => 0,
        'message_verified' => true,
        'thread_messages' => [
            [
                'direction' => 'outbound',
                'body' => 'Outbound 1',
                'occurred_at' => '2026-11-07T11:31:00Z',
                'timestamp_precision' => 'parsed',
            ],
            [
                'direction' => 'outbound',
                'body' => 'Outbound 2',
                'occurred_at' => '2026-11-07T17:21:00Z',
                'timestamp_precision' => 'parsed',
            ],
            [
                'direction' => 'outbound',
                'body' => 'Outbound 3',
                'occurred_at' => '2026-11-07T18:03:00Z',
                'timestamp_precision' => 'parsed',
            ],
            [
                'direction' => 'outbound',
                'body' => 'Outbound 4',
                'occurred_at' => '2026-11-08T06:49:00Z',
                'timestamp_precision' => 'parsed',
            ],
            [
                'direction' => 'outbound',
                'body' => 'Outbound 5',
                'occurred_at' => '2026-11-10T16:23:00Z',
                'timestamp_precision' => 'parsed',
            ],
            [
                'direction' => 'outbound',
                'body' => $historicalNov11Body,
                'occurred_at' => '2026-11-11T07:46:00Z',
                'timestamp_precision' => 'parsed',
            ],
        ],
    ]);

    $recipient->refresh();
    $nov11Activity = OutreachActivity::where('linkedin_campaign_recipient_id', $recipient->id)
        ->where('body', $historicalNov11Body)
        ->firstOrFail();

    expect($recipient->current_step)->toBe(7)
        ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_COMPLETED)
        ->and($nov11Activity->occurred_at->toIso8601String())->toBe('2026-11-11T07:46:00+00:00');
});

test('reclaimAllExpiredLeases reclaims stale expired leases across teams without touching active leases', function () {
    $now = Carbon::parse('2026-12-07 16:00:00', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Lease Cleanup Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
            ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
        ],
    ]);

    $staleConnected = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/stale-connected/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subHours(4),
        'connected_at' => $now->copy()->subHours(3),
        'lease_token' => 'stale-tok-1',
        'leased_at' => $now->copy()->subMinutes(90),
        'lease_expires_at' => $now->copy()->subMinutes(85),
        'worker_id' => 'worker-1',
    ]);

    $activeLease = LinkedinCampaignRecipient::create([
        'team_id' => 2,
        'linkedin_campaign_id' => $campaign->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'linkedin_url' => 'https://www.linkedin.com/in/active-lease/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 0,
        'lease_token' => 'active-tok-2',
        'leased_at' => $now->copy()->subMinute(),
        'lease_expires_at' => $now->copy()->addMinutes(4),
        'worker_id' => 'worker-2',
    ]);

    $reclaimed = $service->reclaimAllExpiredLeases($now);

    $staleConnected->refresh();
    $activeLease->refresh();

    expect($reclaimed)->toBe(1)
        ->and($staleConnected->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($staleConnected->lease_token)->toBeNull()
        ->and($staleConnected->lease_expires_at)->toBeNull()
        ->and($staleConnected->worker_id)->toBeNull()
        ->and($activeLease->status)->toBe(LinkedinCampaignRecipient::STATUS_LEASED)
        ->and($activeLease->lease_token)->toBe('active-tok-2');
});

test('syncInboxEvents ignores connect notes even after template edits and clamps future timestamps to now', function () {
    $now = Carbon::parse('2026-12-08 05:25:30', 'UTC');
    Carbon::setTestNow($now);

    $service = new LinkedinOutreachService;

    // Campaign step 1 copy was edited after the connect note was originally sent
    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Edited Template Campaign',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'min_delay_seconds' => 30,
        'max_delay_seconds' => 30,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}} — saw you work at {{company|your desk}}. Glad to connect.'],
            ['step' => 2, 'action' => 'dm', 'body' => 'Thanks for connecting, {{first_name}}.', 'delay_hours' => 4],
        ],
    ]);

    $personConnect = Person::create(['team_id' => 1, 'first_name' => 'Adriano', 'last_name' => 'Beqiri']);
    $connectRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $personConnect->id,
        'linkedin_url' => 'https://www.linkedin.com/in/adriano-edited-note/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDays(10),
    ]);

    // Original connect_sent event recorded the old template text (and no LinkedinOutreachMessage row exists)
    LinkedinOutreachEvent::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_campaign_recipient_id' => $connectRecipient->id,
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'default',
        'action' => LinkedinOutreachEvent::ACTION_CONNECT_SENT,
        'step' => 1,
        'payload' => [
            'sent_text' => 'Hi Adriano — saw your quant work at Markt. Glad to connect.',
            'message_body' => 'Hi Adriano — saw your quant work at Markt. Glad to connect.',
        ],
        'occurred_at' => $now->copy()->subDays(10),
    ]);

    $personManual = Person::create(['team_id' => 1, 'first_name' => 'Sam', 'last_name' => 'Lee']);
    $manualRecipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $personManual->id,
        'linkedin_url' => 'https://www.linkedin.com/in/sam-future-ts/',
        'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
        'current_step' => 1,
        'connect_sent_at' => $now->copy()->subDays(2),
        'connected_at' => $now->copy()->subHours(5),
    ]);

    $counts = $service->syncInboxEvents(
        1,
        ['adriano-edited-note'],
        [],
        [
            [
                'slug' => 'adriano-edited-note',
                'snippet' => 'Hi Adriano — saw your quant work at Markt. Glad to connect.',
                'sent_at' => $now->copy()->addHours(11)->toIso8601String(),
            ],
            [
                'slug' => 'sam-future-ts',
                'snippet' => 'Manual DM sent earlier today outside worker.',
                'sent_at' => $now->copy()->addHours(11)->toIso8601String(),
            ],
        ]
    );

    $connectRecipient->refresh();
    $manualRecipient->refresh();

    expect($counts['accepted'])->toBe(1)
        ->and($counts['outbound_synced'])->toBe(1)
        ->and($connectRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
        ->and($connectRecipient->current_step)->toBe(1)
        ->and($connectRecipient->last_dm_sent_at)->toBeNull()
        ->and($manualRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_COMPLETED)
        ->and($manualRecipient->last_dm_sent_at->equalTo($now))->toBeTrue();

    $futureEvents = LinkedinOutreachEvent::withoutGlobalScope(BelongsToTeamsScope::class)
        ->where('occurred_at', '>', $now)
        ->count();
    expect($futureEvents)->toBe(0);
});

it('strips Flagship Web sender bullet prefix so thread_reconcile deduplicates connect notes', function () {
    expect(LinkedinOutreachMessage::stripSenderPrefix('Muzikayise Khuzwayo • Hi Deogratius — great to connect.'))
        ->toBe('Hi Deogratius — great to connect.')
        ->and(LinkedinOutreachMessage::stripSenderPrefix('You: Hi Deogratius — great to connect.'))
        ->toBe('Hi Deogratius — great to connect.')
        ->and(LinkedinOutreachMessage::stripSenderPrefix('• Bullet item should stay intact'))
        ->toBe('• Bullet item should stay intact');

    $service = new LinkedinOutreachService;
    $now = now()->startOfMinute();

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Bullet Prefix Dedup Campaign',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}} — great to connect.'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Thanks for connecting, {{first_name}}.'],
        ],
    ]);

    $person = Person::create(['team_id' => 1, 'first_name' => 'Deogratius', 'last_name' => 'Lazari']);
    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'person_id' => $person->id,
        'linkedin_url' => 'https://www.linkedin.com/in/deolazari/',
        'status' => LinkedinCampaignRecipient::STATUS_LEASED,
        'current_step' => 1,
        'lease_token' => 'lease-bullet-dedup',
        'leased_at' => $now,
        'lease_expires_at' => $now->copy()->addMinutes(5),
        'connect_sent_at' => $now->copy()->subMinutes(15),
        'connected_at' => $now->copy()->subMinutes(2),
    ]);

    LinkedinOutreachMessage::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'linkedin_campaign_recipient_id' => $recipient->id,
        'direction' => LinkedinOutreachMessage::DIRECTION_OUTBOUND,
        'step' => 0,
        'source' => LinkedinOutreachMessage::SOURCE_WORKER,
        'body_snippet' => 'Hi Deogratius — great to connect.',
        'content_hash' => LinkedinOutreachMessage::computeContentHash('Hi Deogratius — great to connect.'),
        'occurred_at' => $now->copy()->subMinutes(15),
    ]);

    $service->completeTask($recipient, 'lease-bullet-dedup', [
        'sent_text' => 'Thanks for connecting, Deogratius.',
        'completed_step' => 2,
        'prior_outbound_count' => 1,
        'thread_messages' => [
            [
                'direction' => 'outbound',
                'body' => 'Muzikayise Khuzwayo • Hi Deogratius — great to connect.',
                'occurred_at' => $now->copy()->subMinutes(15)->toIso8601String(),
                'timestamp_precision' => 'estimated',
            ],
        ],
    ]);

    $step0Messages = LinkedinOutreachMessage::withoutGlobalScope(BelongsToTeamsScope::class)
        ->where('linkedin_campaign_recipient_id', $recipient->id)
        ->where('step', 0)
        ->count();

    expect($step0Messages)->toBe(1);
});

it('attaches per-campaign identity and effective settings to every claimed task across multiple campaigns', function (): void {
    $now = Carbon::parse('2026-12-08 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $linkedinCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Dental LinkedIn Warmup',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'warmup_enabled' => true,
            'warmup_cap_percent' => 40,
            'daily_connect_limit' => 15,
            'weekly_connect_limit' => 80,
            'daily_dm_limit' => 30,
            'min_delay_seconds' => 180,
            'max_delay_seconds' => 300,
            'active_days' => [1, 2, 3, 4, 5],
            'active_start_hour' => 8,
            'active_end_hour' => 18,
            'timezone' => 'Africa/Johannesburg',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
            ],
        ]);

        $facebookCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Dental Facebook Full Speed',
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'warmup_enabled' => false,
            'daily_connect_limit' => 50,
            'weekly_connect_limit' => 250,
            'daily_dm_limit' => 80,
            'min_delay_seconds' => 45,
            'max_delay_seconds' => 90,
            'active_days' => [1, 2, 3, 4, 5],
            'active_start_hour' => 8,
            'active_end_hour' => 18,
            'timezone' => 'Africa/Johannesburg',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hey {{first_name}}'],
            ],
        ]);

        $p1 = Person::create(['team_id' => 1, 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
        $p2 = Person::create(['team_id' => 1, 'first_name' => 'Grace', 'last_name' => 'Hopper']);

        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $linkedinCampaign->id,
            'person_id' => $p1->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'profile_url' => 'https://www.linkedin.com/in/ada-lovelace/',
            'linkedin_url' => 'https://www.linkedin.com/in/ada-lovelace/',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'next_action_at' => $now->copy()->subMinutes(10),
        ]);

        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $facebookCampaign->id,
            'person_id' => $p2->id,
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'profile_url' => 'https://www.facebook.com/grace.hopper',
            'linkedin_url' => '',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'next_action_at' => $now->copy()->subMinutes(5),
        ]);

        $firstTask = $service->claimNextTask(1, 'worker-multi', 300, null, 'techfusion_automata', ['linkedin', 'facebook']);
        $secondTask = $service->claimNextTask(1, 'worker-multi', 300, null, 'techfusion_automata', ['linkedin', 'facebook']);

        expect($firstTask)->not->toBeNull()
            ->and($firstTask['campaign_id'])->toBe($linkedinCampaign->external_id)
            ->and($firstTask['campaign_name'])->toBe('Dental LinkedIn Warmup')
            ->and($firstTask['campaign_settings']['daily_connect_limit'])->toBe(6)
            ->and($firstTask['campaign_settings']['weekly_connect_limit'])->toBe(32)
            ->and($firstTask['campaign_settings']['daily_dm_limit'])->toBe(12)
            ->and($firstTask['campaign_settings']['min_delay_seconds'])->toBe(180)
            ->and($firstTask['campaign_settings']['max_delay_seconds'])->toBe(300)
            ->and($firstTask['campaign_settings']['warmup_enabled'])->toBeTrue();

        expect($secondTask)->not->toBeNull()
            ->and($secondTask['campaign_id'])->toBe($facebookCampaign->external_id)
            ->and($secondTask['campaign_name'])->toBe('Dental Facebook Full Speed')
            ->and($secondTask['campaign_settings']['daily_connect_limit'])->toBe(50)
            ->and($secondTask['campaign_settings']['weekly_connect_limit'])->toBe(250)
            ->and($secondTask['campaign_settings']['daily_dm_limit'])->toBe(80)
            ->and($secondTask['campaign_settings']['min_delay_seconds'])->toBe(45)
            ->and($secondTask['campaign_settings']['max_delay_seconds'])->toBe(90)
            ->and($secondTask['campaign_settings']['warmup_enabled'])->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask rotates fairly across platforms so >50 older queued leads on one platform never starve another', function () {
    $now = Carbon::parse('2026-12-08 14:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $facebookCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Dental Facebook Backlog',
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_dm_limit' => 50,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
            ],
        ]);

        $instagramCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Dental Instagram Backlog',
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_dm_limit' => 50,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'dm', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
            ],
        ]);

        $linkedinCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Dental LinkedIn Starved',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_connect_limit' => 20,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
            ],
        ]);

        // Seed 60 older Facebook leads and 60 older Instagram leads (exceeding the 50-row query limit).
        for ($i = 1; $i <= 60; $i++) {
            LinkedinCampaignRecipient::create([
                'team_id' => 1,
                'linkedin_campaign_id' => $facebookCampaign->id,
                'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
                'profile_url' => "https://www.facebook.com/dental.clinic.{$i}",
                'linkedin_url' => '',
                'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
                'current_step' => 0,
                'next_action_at' => $now->copy()->subHours(2),
            ]);
            LinkedinCampaignRecipient::create([
                'team_id' => 1,
                'linkedin_campaign_id' => $instagramCampaign->id,
                'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
                'profile_url' => "https://www.instagram.com/dental_clinic_{$i}/",
                'linkedin_url' => '',
                'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
                'current_step' => 0,
                'next_action_at' => $now->copy()->subHours(2),
            ]);
        }

        // Seed newer LinkedIn leads that previously starved behind the 120 older FB/IG rows.
        for ($i = 1; $i <= 2; $i++) {
            LinkedinCampaignRecipient::create([
                'team_id' => 1,
                'linkedin_campaign_id' => $linkedinCampaign->id,
                'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
                'profile_url' => "https://www.linkedin.com/in/dental-owner-{$i}/",
                'linkedin_url' => "https://www.linkedin.com/in/dental-owner-{$i}/",
                'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
                'current_step' => 0,
                'next_action_at' => $now->copy()->subHour(),
            ]);
        }

        // Simulate recent Facebook & Instagram activity today while LinkedIn has none yet.
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $facebookCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_SKIPPED,
            'step' => 1,
            'occurred_at' => $now->copy()->subMinute(),
        ]);
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $instagramCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'step' => 1,
            'occurred_at' => $now->copy()->subMinutes(3),
        ]);

        // 1st claim: untouched LinkedIn goes first.
        $first = $service->claimNextTask(1, 'worker-multi', 300, null, 'techfusion_automata', ['linkedin', 'facebook', 'instagram']);
        // 2nd claim: least-recently-active Instagram (-3m) goes next.
        $second = $service->claimNextTask(1, 'worker-multi', 300, null, 'techfusion_automata', ['linkedin', 'facebook', 'instagram']);
        // 3rd claim: Facebook (-1m) goes before LinkedIn (0m / active lease).
        $third = $service->claimNextTask(1, 'worker-multi', 300, null, 'techfusion_automata', ['linkedin', 'facebook', 'instagram']);

        expect($first)->not->toBeNull()->and($first['platform'])->toBe('linkedin')
            ->and($second)->not->toBeNull()->and($second['platform'])->toBe('instagram')
            ->and($third)->not->toBeNull()->and($third['platform'])->toBe('facebook');
    } finally {
        Carbon::setTestNow();
    }
});

test('syncInboxEvents ignores automated practice greetings without halting follow-up sequence while real replies still mark replied', function () {
    $service = app(LinkedinOutreachService::class);
    $now = Carbon::parse('2026-12-08 14:30:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Dental Auto-Reply Test',
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'warmup_enabled' => false,
            'daily_connect_limit' => 50,
            'daily_dm_limit' => 50,
            'weekly_connect_limit' => 150,
            'working_hours_start' => '00:00',
            'working_hours_end' => '23:59',
            'timezone' => 'UTC',
        ]);

        $autoRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'profile_url' => 'https://www.facebook.com/leeorthotexas/',
            'linkedin_url' => 'https://www.facebook.com/leeorthotexas/',
            'normalized_handle' => 'leeorthotexas',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 1,
            'next_action_at' => $now->copy()->addDays(2),
        ]);

        $humanRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'profile_url' => 'https://www.facebook.com/shersmiles/',
            'linkedin_url' => 'https://www.facebook.com/shersmiles/',
            'normalized_handle' => 'shersmiles',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 1,
            'next_action_at' => $now->copy()->addDays(2),
        ]);

        $service->syncInboxEvents(
            1,
            [],
            [
                [
                    'slug' => 'leeorthotexas',
                    'snippet' => "Hi! Thanks for contacting us. We've received your message and appreciate you reaching out. Someone from our team will get back to you soon.",
                    'replied_at' => $now->toIso8601String(),
                ],
                [
                    'slug' => 'shersmiles',
                    'snippet' => 'Hey! Sure, send over the case study and let us know what times work Thursday.',
                    'replied_at' => $now->toIso8601String(),
                ],
            ],
            [],
            LinkedinCampaign::PLATFORM_FACEBOOK,
            'techfusion_automata'
        );

        $autoRecipient->refresh();
        $humanRecipient->refresh();
        $campaign->refresh();

        expect($autoRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
            ->and($autoRecipient->replied_at)->toBeNull()
            ->and($autoRecipient->next_action_at)->not->toBeNull()
            ->and($autoRecipient->metadata['last_automated_reply_snippet'] ?? null)->toContain('Thanks for contacting us')
            ->and($humanRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
            ->and($humanRecipient->replied_at)->not->toBeNull()
            ->and($campaign->replied_count)->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

test('syncInboxEvents ignores participant-name-only snippets and empty snippets on uncontacted queued recipients', function () {
    $service = app(LinkedinOutreachService::class);
    $now = Carbon::parse('2026-12-08 15:50:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Facebook Name Guard Test',
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'warmup_enabled' => false,
            'daily_connect_limit' => 50,
            'daily_dm_limit' => 50,
            'weekly_connect_limit' => 150,
            'working_hours_start' => '00:00',
            'working_hours_end' => '23:59',
            'timezone' => 'UTC',
        ]);

        $org = Organization::create([
            'team_id' => 1,
            'name' => 'Klinik Pergigian Dr Shal',
        ]);
        $person = Person::create([
            'team_id' => 1,
            'organization_id' => $org->id,
            'first_name' => 'Klinik Pergigian Dr Shal Team',
        ]);
        $lead = Lead::create([
            'team_id' => 1,
            'person_id' => $person->id,
            'organization_id' => $org->id,
            'title' => 'Klinik Pergigian Dr Shal - Practice Owner',
            'relay_status' => 'active',
        ]);

        $queuedRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'person_id' => $person->id,
            'platform' => LinkedinCampaign::PLATFORM_FACEBOOK,
            'profile_url' => 'https://www.facebook.com/828556283874126/',
            'linkedin_url' => '',
            'normalized_handle' => '828556283874126',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'next_action_at' => $now->copy()->subMinutes(10),
        ]);

        $counts = $service->syncInboxEvents(
            1,
            [],
            [
                [
                    'slug' => '828556283874126',
                    'participant_name' => 'Klinik Pergigian Dr Shal Dental Surgery',
                    'snippet' => 'Klinik Pergigian Dr Shal Dental Surgery',
                    'replied_at' => $now->toIso8601String(),
                ],
                [
                    'slug' => '828556283874126',
                    'snippet' => '',
                    'replied_at' => $now->toIso8601String(),
                ],
                [
                    'slug' => '828556283874126',
                    'snippet' => '·',
                    'replied_at' => $now->toIso8601String(),
                ],
                [
                    'slug' => '828556283874126',
                    'snippet' => '•',
                    'replied_at' => $now->toIso8601String(),
                ],
                [
                    'slug' => '828556283874126',
                    'snippet' => '...',
                    'replied_at' => $now->toIso8601String(),
                ],
            ],
            [],
            LinkedinCampaign::PLATFORM_FACEBOOK,
            'techfusion_automata'
        );

        $queuedRecipient->refresh();
        $campaign->refresh();

        expect($counts['replied'])->toBe(0)
            ->and($queuedRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
            ->and($queuedRecipient->replied_at)->toBeNull()
            ->and($campaign->replied_count)->toBe(0)
            ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $queuedRecipient->id)->count())->toBe(0);
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask exposes has_connect_note and completeTask honors explicit Co-Pilot selected_variant step without skipping', function () {
    $now = Carbon::parse('2026-12-10 09:30:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'CoPilot Step Parity Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_connect_limit' => 50,
            'daily_dm_limit' => 50,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 23,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect {{first_name}}', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'Audit briefing for {{first_name}}', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'Phase 1 fix sheet for {{first_name}}', 'delay_hours' => 72],
                ['step' => 4, 'action' => 'follow_up', 'body' => 'Phase 2 tracking guide for {{first_name}}', 'delay_hours' => 72],
            ],
        ]);

        // Already-connected recipient (connect_sent_at = null) with 1 prior casual DM in thread.
        $alreadyConnected = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/zak-copilot/',
            'normalized_linkedin_slug' => 'zak-copilot',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'connect_sent_at' => null,
            'connected_at' => $now->copy()->subDays(2),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        $claimed = $service->claimNextTask(1, 'worker-1', 300, null, 'techfusion_automata', ['linkedin']);
        expect($claimed)->not->toBeNull()
            ->and($claimed['has_connect_note'])->toBeFalse();

        // Operator explicitly picks DM 1 (CRM) (step 2) even though 1 prior casual outbound exists.
        $service->completeTask($alreadyConnected->fresh(), $claimed['lease_token'], [
            'sent_text' => 'Audit briefing for Zak',
            'completed_step' => 2,
            'prior_outbound_count' => 1,
            'selected_variant' => 'DM 1 (CRM)',
        ]);

        $alreadyConnected->refresh();
        expect($alreadyConnected->current_step)->toBe(2)
            ->and($alreadyConnected->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
            ->and(LinkedinOutreachEvent::where('linkedin_campaign_recipient_id', $alreadyConnected->id)
                ->where('action', LinkedinOutreachEvent::ACTION_DM_SENT)
                ->value('step'))->toBe(2)
            ->and(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $alreadyConnected->id)
                ->where('source', LinkedinOutreachMessage::SOURCE_WORKER)
                ->value('step'))->toBe(2);

        // Recipient who DID receive Step 1 connect note exposes has_connect_note=true.
        $withConnectNote = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/with-note/',
            'normalized_linkedin_slug' => 'with-note',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'connect_sent_at' => $now->copy()->subDays(3),
            'connected_at' => $now->copy()->subDay(),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        $claimedWithNote = $service->claimNextTask(1, 'worker-1', 300, null, 'techfusion_automata', ['linkedin']);
        expect($claimedWithNote)->not->toBeNull()
            ->and($claimedWithNote['recipient_external_id'])->toBe($withConnectNote->external_id)
            ->and($claimedWithNote['has_connect_note'])->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('syncThreadTranscript and completeTask correct misattributed outbound messages whose sender matches prospect', function () {
    $now = Carbon::parse('2026-12-10 11:17:27', 'UTC');
    Carbon::setTestNow($now);

    try {
        $ownerModel = config('auth.providers.users.model', User::class);
        $owner = $ownerModel::create([
            'name' => 'Muzi Khuzwayo',
            'email' => 'muzi-mokua-test@example.com',
            'password' => bcrypt('secret'),
        ]);

        $person = Person::create([
            'team_id' => 1,
            'first_name' => 'Mokua omae',
            'last_name' => 'Obare',
            'linkedin' => 'https://www.linkedin.com/in/mokua-omae-obare-b58b4a293',
        ]);

        $lead = Lead::create([
            'team_id' => 1,
            'person_id' => $person->id,
            'user_owner_id' => $owner->id,
            'title' => 'Open cipher - DEFI analyst',
            'linkedin' => 'https://www.linkedin.com/in/mokua-omae-obare-b58b4a293',
        ]);

        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'user_owner_id' => $owner->id,
            'name' => 'Mokua Defense Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'default',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
                ['step' => 4, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 96],
            ],
        ]);

        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'person_id' => $person->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/mokua-omae-obare-b58b4a293',
            'normalized_linkedin_slug' => 'mokua-omae-obare-b58b4a293',
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'current_step' => 1,
            'connect_sent_at' => $now->copy()->subDays(10),
            'connected_at' => $now->copy()->subDays(10),
            'lease_token' => 'tok-mokua-fix',
            'lease_expires_at' => $now->copy()->addMinutes(5),
        ]);

        $service = new LinkedinOutreachService;
        $service->completeTask($recipient, 'tok-mokua-fix', [
            'sent_text' => 'Following up with a quick note',
            'completed_step' => 2,
            // Inflated count from misattributed prospect messages in worker payload:
            'prior_outbound_count' => 4,
            'thread_messages' => [
                [
                    'direction' => 'outbound',
                    'sender_name' => 'Muzikayise Khuzwayo',
                    'sender_handle' => 'acoaacjs7okbbwbspo--0fb6azcxtzxxz7tdkei',
                    'body' => 'Hi Mokua — initial connect note.',
                    'occurred_at' => '2026-11-25T10:00:00Z',
                ],
                [
                    'direction' => 'outbound',
                    'sender_name' => 'Mokua omae Obare',
                    'sender_handle' => 'acoaaecuwfqbqkmthkmvmuedztncx_a1arom4hq',
                    'body' => 'yes i do BTC spot and futures',
                    'occurred_at' => '2026-11-26T10:00:00Z',
                ],
                [
                    'direction' => 'outbound',
                    'sender_name' => 'Mokua omae Obare',
                    'sender_handle' => 'acoaaecuwfqbqkmthkmvmuedztncx_a1arom4hq',
                    'body' => 'sounds interesting',
                    'occurred_at' => '2026-11-27T10:00:00Z',
                ],
            ],
        ]);

        $prospectActivity = OutreachActivity::where('lead_id', $lead->id)
            ->where('body', 'yes i do BTC spot and futures')
            ->firstOrFail();

        expect($prospectActivity->direction)->toBe(OutreachActivity::DIRECTION_INBOUND)
            ->and($prospectActivity->activity_type)->toBe(OutreachActivity::TYPE_MESSAGE_RECEIVED)
            ->and($prospectActivity->actor)->toBe(OutreachActivity::ACTOR_LEAD);

        $prospectLegacyMsg = LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)
            ->where('body_snippet', 'yes i do BTC spot and futures')
            ->firstOrFail();

        expect($prospectLegacyMsg->direction)->toBe(LinkedinOutreachMessage::DIRECTION_INBOUND);

        // Corrected prior outbound count = 1 (only connect note), so step stays at 2 rather than jumping to 4.
        $recipient->refresh();
        expect($recipient->current_step)->toBe(2)
            ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
            ->and($recipient->next_action_at)->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});

test('live syncThreadTranscript transitions active recipient to replied and claimNextTask skips recipients with recorded inbound replies', function () {
    $now = Carbon::parse('2026-12-10 12:50:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $ownerModel = config('auth.providers.users.model', User::class);
        $owner = $ownerModel::create([
            'name' => 'Muzi Khuzwayo',
            'email' => 'muzi-inbound-guard@example.com',
            'password' => bcrypt('secret'),
        ]);

        $person = Person::create([
            'team_id' => 1,
            'first_name' => 'Iryna',
            'last_name' => 'Shyrmer',
            'linkedin' => 'https://www.linkedin.com/in/iryna-shyrmer',
        ]);

        $lead = Lead::create([
            'team_id' => 1,
            'person_id' => $person->id,
            'user_owner_id' => $owner->id,
            'title' => 'Global Spirits - Procurement',
            'linkedin' => 'https://www.linkedin.com/in/iryna-shyrmer',
        ]);

        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'user_owner_id' => $owner->id,
            'name' => 'Inbound Reply Guard Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'default',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 23,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ],
        ]);

        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'person_id' => $person->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/iryna-shyrmer',
            'normalized_linkedin_slug' => 'iryna-shyrmer',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 2,
            'connect_sent_at' => $now->copy()->subDays(4),
            'connected_at' => $now->copy()->subDays(3),
            'last_dm_sent_at' => $now->copy()->subDays(3),
            'next_action_at' => $now->copy()->subHour(),
        ]);

        // Case 1: Live transcript sync with an earlier inbound reply followed by a manual outbound message
        app(OutreachActivityService::class)->syncThreadTranscript(
            1,
            LinkedinCampaign::PLATFORM_LINKEDIN,
            'default',
            [
                [
                    'direction' => 'outbound',
                    'sender_name' => 'Muzi Khuzwayo',
                    'body' => 'Hi Iryna — glad to connect.',
                    'occurred_at' => '2026-12-06T06:57:00Z',
                ],
                [
                    'direction' => 'inbound',
                    'sender_name' => 'Iryna Shyrmer',
                    'body' => 'Could you share your company presentation? Iryna@afromix.co.ke',
                    'occurred_at' => '2026-12-06T09:00:00Z',
                ],
                [
                    'direction' => 'outbound',
                    'sender_name' => 'Muzi Khuzwayo',
                    'body' => 'Great, I will send these docs over shortly.',
                    'occurred_at' => '2026-12-06T10:00:00Z',
                ],
            ],
            [
                'recipient' => $recipient,
                'campaign' => $campaign,
                'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
            ]
        );

        $recipient->refresh();
        $campaign->refresh();
        expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
            ->and($recipient->next_action_at)->toBeNull()
            ->and($recipient->replied_at?->toIso8601String())->toBe('2026-12-06T09:00:00+00:00')
            ->and((int) $campaign->replied_count)->toBe(1);

        // Case 2: Existing stale in_sequence recipient with a recorded inbound message is skipped on claimNextTask
        $stalePerson = Person::create([
            'team_id' => 1,
            'first_name' => 'Upendar',
            'last_name' => 'Unnam',
            'linkedin' => 'https://www.linkedin.com/in/upendar-unnam',
        ]);
        $staleLead = Lead::create([
            'team_id' => 1,
            'person_id' => $stalePerson->id,
            'user_owner_id' => $owner->id,
            'title' => 'Cloud CTC',
            'linkedin' => 'https://www.linkedin.com/in/upendar-unnam',
        ]);
        $staleRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $staleLead->id,
            'person_id' => $stalePerson->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/upendar-unnam',
            'normalized_linkedin_slug' => 'upendar-unnam',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 2,
            'connect_sent_at' => $now->copy()->subDays(4),
            'connected_at' => $now->copy()->subDays(4),
            'last_dm_sent_at' => $now->copy()->subDays(4),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        OutreachActivity::create([
            'external_id' => 'ext-upendar-inbound-test',
            'team_id' => 1,
            'lead_id' => $staleLead->id,
            'person_id' => $stalePerson->id,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_campaign_recipient_id' => $staleRecipient->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'default',
            'activity_type' => OutreachActivity::TYPE_MESSAGE_RECEIVED,
            'actor' => OutreachActivity::ACTOR_LEAD,
            'direction' => OutreachActivity::DIRECTION_INBOUND,
            'step' => 2,
            'body' => '0743253241 is my number, please call me.',
            'content_hash' => hash('sha256', '0743253241 is my number, please call me.'),
            'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
            'occurred_at' => $now->copy()->subDays(3),
        ]);

        $claimed = (new LinkedinOutreachService)->claimNextTask(1, 'worker-guard-test');
        expect($claimed)->toBeNull();

        $staleRecipient->refresh();
        $campaign->refresh();
        expect($staleRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_REPLIED)
            ->and($staleRecipient->next_action_at)->toBeNull()
            ->and((int) $campaign->replied_count)->toBe(2);
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask prioritizes due follow-ups (in_sequence) ahead of first DMs (connected) and new connects (queued)', function () {
    $now = Carbon::parse('2026-12-10 15:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Priority Ordering Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'default',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 23,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
            ],
        ]);

        $queued = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_url' => 'https://www.linkedin.com/in/queued-first',
            'normalized_linkedin_slug' => 'queued-first',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'next_action_at' => $now->copy()->subHours(5),
        ]);

        $connected = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_url' => 'https://www.linkedin.com/in/connected-dm1',
            'normalized_linkedin_slug' => 'connected-dm1',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'connect_sent_at' => $now->copy()->subDay(),
            'connected_at' => $now->copy()->subHours(5),
            'next_action_at' => $now->copy()->subHour(),
        ]);

        $followUp = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_url' => 'https://www.linkedin.com/in/followup-dm2',
            'normalized_linkedin_slug' => 'followup-dm2',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 2,
            'connect_sent_at' => $now->copy()->subDays(5),
            'connected_at' => $now->copy()->subDays(4),
            'last_dm_sent_at' => $now->copy()->subDays(3),
            'next_action_at' => $now->copy()->subMinutes(10),
        ]);

        $service = new LinkedinOutreachService;

        $first = $service->claimNextTask(1, 'w-1');
        $second = $service->claimNextTask(1, 'w-2');
        $third = $service->claimNextTask(1, 'w-3');

        expect($first['recipient_external_id'])->toBe($followUp->external_id)
            ->and($second['recipient_external_id'])->toBe($connected->external_id)
            ->and($third['recipient_external_id'])->toBe($queued->external_id);
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask and completeTask treat reconciled step-1 connect note as has_connect_note even when connect_sent_at is null', function () {
    $now = Carbon::parse('2026-12-12 06:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Reconciled Connect Note Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_connect_limit' => 50,
            'daily_dm_limit' => 50,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 23,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect {{first_name}}', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'Audit briefing for {{first_name}}', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'Phase 1 fix sheet for {{first_name}}', 'delay_hours' => 72],
            ],
        ]);

        // Step 1 found already_connected (connect_sent_at stays null), while thread_reconcile saved the prior connect note at step 1.
        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/oliver-polli/',
            'normalized_linkedin_slug' => 'oliver-polli',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'connect_sent_at' => null,
            'connected_at' => $now->copy()->subDays(2),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        LinkedinOutreachMessage::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'linkedin_campaign_recipient_id' => $recipient->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'direction' => LinkedinOutreachMessage::DIRECTION_OUTBOUND,
            'step' => 1,
            'source' => LinkedinOutreachMessage::SOURCE_THREAD_RECONCILE,
            'body_snippet' => 'Hey Oliver — mapped gaps in a full PDF I wanna send. Would love to connect!',
            'content_hash' => LinkedinOutreachMessage::computeContentHash('Hey Oliver — mapped gaps in a full PDF I wanna send. Would love to connect!'),
            'occurred_at' => $now->copy()->subDays(10),
        ]);

        $claimed = $service->claimNextTask(1, 'worker-1', 300, null, 'techfusion_automata', ['linkedin']);
        expect($claimed)->not->toBeNull()
            ->and($claimed['step'])->toBe(2)
            ->and($claimed['has_connect_note'])->toBeTrue()
            ->and($claimed['outbound_messages_count'])->toBe(1);

        $service->completeTask($recipient->fresh(), $claimed['lease_token'], [
            'sent_text' => 'Audit briefing for Oliver',
            'prior_outbound_count' => 1,
        ]);

        $recipient->refresh();
        expect($recipient->current_step)->toBe(2)
            ->and($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    } finally {
        Carbon::setTestNow();
    }
});

test('completeTask and failTask step_already_sent infer step-1 connect note from thread_messages when already_connected has no stored step-1 message', function () {
    $now = Carbon::parse('2026-12-12 06:30:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Thread Connect Note Inference Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_connect_limit' => 50,
            'daily_dm_limit' => 50,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 23,
            'timezone' => 'UTC',
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect {{first_name}}', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'Audit briefing for {{first_name}}', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'Phase 1 fix sheet for {{first_name}}', 'delay_hours' => 72],
            ],
        ]);

        // 1. Autopilot completeTask without stored step<=1 message: thread_messages[0] is the invite note.
        $rAutopilot = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/oliver-autopilot/',
            'normalized_linkedin_slug' => 'oliver-autopilot',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'connect_sent_at' => null,
            'connected_at' => $now->copy()->subDays(2),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        $claimed1 = $service->claimNextTask(1, 'worker-1', 300, null, 'techfusion_automata', ['linkedin']);
        expect($claimed1)->not->toBeNull()
            ->and($claimed1['step'])->toBe(2)
            ->and($claimed1['has_connect_note'])->toBeFalse();

        $service->completeTask($rAutopilot->fresh(), $claimed1['lease_token'], [
            'sent_text' => 'Audit briefing for Oliver',
            'prior_outbound_count' => 1,
            'message_verified' => true,
            'thread_messages' => [
                [
                    'direction' => 'outbound',
                    'body' => 'Hey Oliver — mapped gaps in a full PDF I wanna send. Would love to connect!',
                    'occurred_at' => $now->copy()->subDays(5)->toIso8601String(),
                ],
                [
                    'direction' => 'outbound',
                    'body' => 'Audit briefing for Oliver',
                    'occurred_at' => $now->toIso8601String(),
                ],
            ],
        ]);

        $rAutopilot->refresh();
        expect($rAutopilot->current_step)->toBe(2)
            ->and($rAutopilot->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);

        // 2. failTask step_already_sent with connect note + 1 prior DM -> reconciles to step 2 (not step 3).
        $rFail = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/victor-reconcile/',
            'normalized_linkedin_slug' => 'victor-reconcile',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'connect_sent_at' => null,
            'connected_at' => $now->copy()->subDays(2),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        $claimed2 = $service->claimNextTask(1, 'worker-1', 300, null, 'techfusion_automata', ['linkedin']);
        expect($claimed2['recipient_external_id'])->toBe($rFail->external_id);

        $service->failTask($rFail->fresh(), $claimed2['lease_token'], 'step_already_sent', 'Already sent DM 1', [
            'prior_outbound_count' => 2,
            'last_outbound_snippet' => 'Thanks for connecting, Victor — Audit briefing for Victor',
            'thread_messages' => [
                [
                    'direction' => 'outbound',
                    'body' => 'Hey Victor — mapped gaps in a full PDF I wanna send. Would love to connect!',
                    'occurred_at' => $now->copy()->subDays(5)->toIso8601String(),
                ],
                [
                    'direction' => 'outbound',
                    'body' => 'Thanks for connecting, Victor — Audit briefing for Victor',
                    'occurred_at' => $now->copy()->subDays(1)->toIso8601String(),
                ],
            ],
        ]);

        $rFail->refresh();
        expect($rFail->current_step)->toBe(2)
            ->and($rFail->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE);
    } finally {
        Carbon::setTestNow();
    }
});

test('reclaimExpiredLeases increments attempt_count, serves fresh leads first, and fails after max transient attempts', function () {
    $now = Carbon::parse('2026-12-16 10:00:00', 'Africa/Johannesburg')->utc();
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $connectTemplate = LinkedinTemplate::create([
            'team_id' => 1,
            'name' => 'Lease Connect',
            'type' => LinkedinTemplate::TYPE_CONNECT_NOTE,
            'body' => 'Hi {{first_name}}, would love to connect.',
        ]);

        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Stale Lease Protection',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'timezone' => 'Africa/Johannesburg',
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 23,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'template_id' => $connectTemplate->id, 'delay_hours' => 0],
            ],
        ]);

        $staleRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/stale-lease-lead/',
            'normalized_linkedin_slug' => 'stale-lease-lead',
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'current_step' => 0,
            'attempt_count' => 0,
            'next_action_at' => $now->copy()->subHours(2),
            'lease_token' => 'expired-tok-1',
            'leased_at' => $now->copy()->subMinutes(10),
            'lease_expires_at' => $now->copy()->subMinute(),
            'worker_id' => 'crashed-worker',
        ]);

        $freshRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/fresh-queued-lead/',
            'normalized_linkedin_slug' => 'fresh-queued-lead',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'attempt_count' => 0,
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        // Reclaiming the expired lease bumps attempt_count to 1, so the fresh lead is claimed first.
        $firstClaim = $service->claimNextTask(1, 'worker-2', 300, null, 'techfusion_automata', ['linkedin']);
        expect($firstClaim)->not->toBeNull()
            ->and($firstClaim['recipient_external_id'])->toBe($freshRecipient->external_id);

        $staleRecipient->refresh();
        expect($staleRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
            ->and($staleRecipient->attempt_count)->toBe(1)
            ->and($staleRecipient->last_error_code)->toBe('lease_expired')
            ->and($staleRecipient->lease_token)->toBeNull();

        // Simulate 2 more expired leases on the same poison recipient -> reaches MAX_TRANSIENT_ATTEMPTS (3) and fails.
        $staleRecipient->update([
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'attempt_count' => 2,
            'lease_token' => 'expired-tok-3',
            'leased_at' => $now->copy()->subMinutes(10),
            'lease_expires_at' => $now->copy()->subMinute(),
            'worker_id' => 'crashed-worker',
        ]);

        $reclaimed = $service->reclaimTeamExpiredLeases(1, $now);
        expect($reclaimed)->toBe(1);

        $staleRecipient->refresh();
        $campaign->refresh();
        expect($staleRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_FAILED)
            ->and($staleRecipient->attempt_count)->toBe(3)
            ->and($staleRecipient->next_action_at)->toBeNull()
            ->and($staleRecipient->last_error_code)->toBe('lease_expired')
            ->and($campaign->failed_count)->toBe(1);

        $failedEvent = LinkedinOutreachEvent::where('linkedin_campaign_recipient_id', $staleRecipient->id)
            ->where('action', LinkedinOutreachEvent::ACTION_FAILED)
            ->first();
        expect($failedEvent)->not->toBeNull()
            ->and($failedEvent->payload['error_code'] ?? null)->toBe('lease_expired');
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask prioritizes fresh queued leads ahead of retrying leads even when the retrying lead has an overdue task', function () {
    $now = Carbon::parse('2026-12-16 10:00:00', 'Africa/Johannesburg')->utc();
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $connectTemplate = LinkedinTemplate::create([
            'team_id' => 1,
            'name' => 'Fresh First Connect',
            'type' => LinkedinTemplate::TYPE_CONNECT_NOTE,
            'body' => 'Hi {{first_name}}, would love to connect.',
        ]);

        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Retry vs Fresh Ordering',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'timezone' => 'Africa/Johannesburg',
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 23,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'template_id' => $connectTemplate->id, 'delay_hours' => 0],
            ],
        ]);

        $retryingLead = Lead::create([
            'team_id' => 1,
            'title' => 'Retrying Overdue Lead',
            'linkedin' => 'https://www.linkedin.com/in/retrying-overdue-lead/',
        ]);

        Task::create([
            'team_id' => 1,
            'name' => 'Overdue follow-up',
            'taskable_type' => Lead::class,
            'taskable_id' => $retryingLead->id,
            'due_at' => $now->copy()->subDays(2),
        ]);

        $retryingRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $retryingLead->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/retrying-overdue-lead/',
            'normalized_linkedin_slug' => 'retrying-overdue-lead',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'attempt_count' => 1,
            'last_error_code' => 'transient_dom_error',
            'next_action_at' => $now->copy()->subHours(3),
        ]);

        $freshRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/fresh-lead-no-task/',
            'normalized_linkedin_slug' => 'fresh-lead-no-task',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'attempt_count' => 0,
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        $claimed = $service->claimNextTask(1, 'worker-1', 300, null, 'techfusion_automata', ['linkedin']);
        expect($claimed)->not->toBeNull()
            ->and($claimed['recipient_external_id'])->toBe($freshRecipient->external_id);
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask fairness ignores passive accepted and inbox_sync events so LinkedIn is not starved', function () {
    $now = Carbon::parse('2026-12-23 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;

        $linkedinCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'LinkedIn Active',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 6,
            'active_end_hour' => 21,
            'timezone' => 'Africa/Johannesburg',
            'min_delay_seconds' => 0,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect'],
                ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ],
        ]);

        $xCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'X Active',
            'platform' => LinkedinCampaign::PLATFORM_X,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 6,
            'active_end_hour' => 21,
            'timezone' => 'Africa/Johannesburg',
            'min_delay_seconds' => 0,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'dm', 'body' => 'X DM 1', 'delay_hours' => 0],
            ],
        ]);

        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $linkedinCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/due-li-prospect/',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'next_action_at' => $now->copy()->subHour(),
        ]);

        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $xCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_X,
            'linkedin_url' => '',
            'profile_url' => 'https://x.com/due_x_prospect',
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'next_action_at' => $now->copy()->subHour(),
        ]);

        // X had a real worker send 10m ago; LinkedIn only had passive accepted + inbox_sync DM 1m ago.
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $xCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_X,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'step' => 1,
            'payload' => ['mode' => 'autopilot'],
            'occurred_at' => $now->copy()->subMinutes(10),
        ]);
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $linkedinCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_ACCEPTED,
            'step' => 1,
            'occurred_at' => $now->copy()->subMinute(),
        ]);
        LinkedinOutreachEvent::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $linkedinCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'action' => LinkedinOutreachEvent::ACTION_DM_SENT,
            'step' => 2,
            'payload' => ['source' => 'inbox_sync'],
            'occurred_at' => $now->copy()->subMinute(),
        ]);

        $claimed = $service->claimNextTask(1, 'worker-fair', 300, null, 'techfusion_automata', ['linkedin', 'x']);
        expect($claimed)->not->toBeNull()
            ->and($claimed['platform'])->toBe('linkedin');
    } finally {
        Carbon::setTestNow();
    }
});

test('syncInboxEvents does not misclassify legacy or pre-acceptance connect notes as DM 1 on cold or comment-connect campaigns', function () {
    $now = Carbon::create(2027, 1, 2, 10, 0, 0, 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = app(LinkedinOutreachService::class);

        // 1. Cold campaign where connect template was later updated (so snippet won't match current step 1 template)
        $coldCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Techfusion - Digital Transformation & IT (LinkedIn)',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_dm_limit' => 25,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Hi {{first_name}} — saw you are driving digital transformation.', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'Hi {{first_name}}, If we could clear your integration backlog in 14 days — interested?', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'Hi {{first_name}}, here is one sidecar sync event in the audit log.', 'delay_hours' => 72],
            ],
        ]);

        $coldRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $coldCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/joao-connect-note/',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 1,
            'connected_at' => $now->copy()->subHours(2),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        // Legacy connect note timestamped 8 minutes BEFORE connected_at
        $service->syncInboxEvents(1, [], [], [[
            'slug' => 'joao-connect-note',
            'snippet' => 'Hi João — following your tech leadership at Alliance of Digital Finance. At Techfusion Automata, we help B2B teams automate operations.',
            'sent_at' => $now->copy()->subHours(2)->subMinutes(8)->toIso8601String(),
        ]]);

        $coldRecipient->refresh();
        expect((int) $coldRecipient->current_step)->toBe(1)
            ->and($coldRecipient->last_dm_sent_at)->toBeNull();

        $storedNote = LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $coldRecipient->id)->first();
        expect($storedNote)->not->toBeNull()
            ->and((int) $storedNote->step)->toBe(1);

        // Next claimed task MUST be Step 2 (DM 1 offer), NOT Step 3 (audit log follow-up)
        $claimed = $service->claimNextTask(1, 'worker-connect-guard');
        expect($claimed)->not->toBeNull()
            ->and((int) $claimed['step'])->toBe(2)
            ->and($claimed['message_body'])->toContain('If we could clear your integration backlog');

        // 2. Opportunity campaign (Step 1 comment -> Step 2 connect -> Step 3 DM 0 -> Step 4 DM 1)
        $oppCampaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Opportunity: Inbound Lead Searchers',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'account_key' => 'techfusion_automata',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'daily_dm_limit' => 25,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'comment', 'body' => '', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'connect', 'body' => '', 'delay_hours' => 0],
                ['step' => 3, 'action' => 'dm', 'label' => 'DM 0', 'body' => '', 'delay_hours' => 2],
                ['step' => 4, 'action' => 'dm', 'label' => 'DM 1', 'body' => 'Hi {{first_name}}, If we could get every new enquiry answered in under 60 seconds...', 'delay_hours' => 24],
            ],
        ]);

        $oppRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $oppCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/opp-connect-note/',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 2,
            'connected_at' => $now->copy()->subHour(),
            'next_action_at' => $now->copy()->subMinute(),
            'metadata' => [
                'dm_draft' => 'Hi Alex, thanks for connecting — enjoyed your post on inbound lead response.',
            ],
        ]);

        $service->syncInboxEvents(1, [], [], [[
            'slug' => 'opp-connect-note',
            'snippet' => 'Just commented on your post. We build backend automation systems and would love to connect.',
            'sent_at' => $now->copy()->subHour()->subMinutes(5)->toIso8601String(),
        ]]);

        $oppRecipient->refresh();
        expect((int) $oppRecipient->current_step)->toBe(2)
            ->and($oppRecipient->last_dm_sent_at)->toBeNull();

        // Truncated 80-char inbox preview whose connect phrase ("Happy to connect") is cut off
        // must still match metadata.connect_note even if timestamp is after connected_at + 5 min.
        $truncatedNoteRecipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $oppCampaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/truncated-connect-note/',
            'status' => LinkedinCampaignRecipient::STATUS_CONNECTED,
            'current_step' => 2,
            'connected_at' => $now->copy()->subHours(2),
            'next_action_at' => $now->copy()->subMinute(),
            'metadata' => [
                'connect_note' => 'Before I started testing my own proposals, I had never clocked how much time actually slips by finding each source. Happy to connect and share ideas.',
                'dm_draft' => 'Hi Sam, thanks for connecting — enjoyed your take on automating RFQ reviews.',
            ],
        ]);

        $service->syncInboxEvents(1, [], [], [[
            'slug' => 'truncated-connect-note',
            'snippet' => 'Before I started testing my own proposals, I had never clocked how much time actua',
            'sent_at' => $now->copy()->subMinutes(10)->toIso8601String(),
        ]]);

        $truncatedNoteRecipient->refresh();
        expect((int) $truncatedNoteRecipient->current_step)->toBe(2)
            ->and($truncatedNoteRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
            ->and($truncatedNoteRecipient->last_dm_sent_at)->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask includes all campaign DM steps in step_messages even when recipient is on step 3+', function () {
    $now = Carbon::create(2027, 1, 2, 11, 0, 0, 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = app(LinkedinOutreachService::class);
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Full Step Messages Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'label' => 'DM 1', 'body' => 'Offer DM 1', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'label' => 'DM 2', 'body' => 'Proof DM 2', 'delay_hours' => 72],
                ['step' => 4, 'action' => 'follow_up', 'label' => 'DM 3', 'body' => 'Objection DM 3', 'delay_hours' => 96],
            ],
        ]);

        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/step3-copilot/',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 2,
            'connected_at' => $now->copy()->subDays(4),
            'last_dm_sent_at' => $now->copy()->subDays(3),
            'next_action_at' => $now->copy()->subMinute(),
        ]);

        $claimed = $service->claimNextTask(1, 'copilot-worker');
        expect($claimed)->not->toBeNull()
            ->and((int) $claimed['step'])->toBe(3)
            ->and($claimed['dm_ordinal'])->toBe(2)
            ->and($claimed['step_messages'])->toHaveCount(3)
            ->and($claimed['step_messages'][0]['label'])->toBe('DM 1')
            ->and($claimed['step_messages'][1]['label'])->toBe('DM 2')
            ->and($claimed['step_messages'][2]['label'])->toBe('DM 3');
    } finally {
        Carbon::setTestNow();
    }
});

test('failTask pending_invite on multi-step comment+connect campaign advances current_step to connect step so acceptance proceeds to DM', function () {
    $now = Carbon::parse('2027-01-02 06:30:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = app(LinkedinOutreachService::class);
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Opportunity Comment+Connect Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'comment', 'body' => 'Nice post', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'connect', 'body' => 'Connect note', 'delay_hours' => 0],
                ['step' => 3, 'action' => 'dm', 'label' => 'DM 0', 'body' => '', 'delay_hours' => 2],
                ['step' => 4, 'action' => 'dm', 'label' => 'DM 1', 'body' => 'Pitch DM 1', 'delay_hours' => 24],
            ],
        ]);

        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/ronharmon1/',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 1,
            'next_action_at' => $now->copy()->subMinute(),
            'metadata' => ['dm_draft' => 'Hi Ron, thanks for connecting!'],
        ]);

        $claimed = $service->claimNextTask(1, 'worker-1');
        expect($claimed)->not->toBeNull()
            ->and($claimed['action'])->toBe('connect')
            ->and((int) $claimed['step'])->toBe(2)
            ->and($claimed['dm_ordinal'])->toBeNull();

        $service->failTask($recipient->fresh(), $claimed['lease_token'], 'pending_invite', 'Connection invitation is already pending.');

        $recipient->refresh();
        expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECT_SENT)
            ->and((int) $recipient->current_step)->toBe(2)
            ->and($recipient->next_action_at)->toBeNull();

        $sync = $service->syncInboxEvents(1, ['ronharmon1'], [], [], LinkedinCampaign::PLATFORM_LINKEDIN);
        expect($sync['accepted'])->toBe(1);

        $recipient->refresh();
        expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_CONNECTED)
            ->and((int) $recipient->current_step)->toBe(2)
            ->and($recipient->next_action_at->equalTo($now->copy()->addHours(2)))->toBeTrue();

        Carbon::setTestNow($now->copy()->addHours(3));
        $dmTask = $service->claimNextTask(1, 'worker-1');
        expect($dmTask)->not->toBeNull()
            ->and($dmTask['action'])->toBe('dm')
            ->and((int) $dmTask['step'])->toBe(3)
            ->and($dmTask['dm_ordinal'])->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

test('failTask step_already_sent never schedules next_action_at in the past when last_dm_sent_at is stale', function () {
    $now = Carbon::parse('2027-01-02 07:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = app(LinkedinOutreachService::class);
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Stale Reconcile Cooldown Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'min_delay_seconds' => 0,
            'max_delay_seconds' => 0,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Connect', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 4],
                ['step' => 3, 'action' => 'follow_up', 'body' => 'DM 2', 'delay_hours' => 72],
                ['step' => 4, 'action' => 'follow_up', 'body' => 'DM 3', 'delay_hours' => 96],
            ],
        ]);

        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/adam-wayland/',
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'current_step' => 2,
            'connected_at' => $now->copy()->subDays(15),
            'last_dm_sent_at' => $now->copy()->subDays(11),
            'lease_token' => 'tok-stale-reconcile',
            'lease_expires_at' => $now->copy()->addMinutes(5),
        ]);

        $service->failTask($recipient, 'tok-stale-reconcile', 'step_already_sent', 'Already sent DM 2', [
            'prior_outbound_count' => 3,
            'last_outbound_snippet' => 'DM 2 text',
            'thread_messages' => [
                ['direction' => 'outbound', 'body' => 'Would love to connect.', 'occurred_at' => $now->copy()->subDays(22)->toIso8601String()],
                ['direction' => 'outbound', 'body' => 'Thanks for connecting.', 'occurred_at' => $now->copy()->subDays(21)->toIso8601String()],
                ['direction' => 'outbound', 'body' => 'DM 2 text', 'occurred_at' => $now->copy()->subDays(18)->toIso8601String()],
            ],
        ]);

        $recipient->refresh();
        expect($recipient->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
            ->and((int) $recipient->current_step)->toBe(3)
            ->and($recipient->next_action_at->greaterThanOrEqualTo($now->copy()->addHours(96)))->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('claimNextTask emits dm_ordinal on DM steps even when an earlier DM step has an empty inline body', function () {
    $now = Carbon::parse('2027-01-02 08:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = app(LinkedinOutreachService::class);
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Empty DM 0 Ordinal Campaign',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'active_days' => [1, 2, 3, 4, 5, 6, 7],
            'active_start_hour' => 0,
            'active_end_hour' => 24,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'comment', 'body' => 'Nice post', 'delay_hours' => 0],
                ['step' => 2, 'action' => 'connect', 'body' => 'Connect', 'delay_hours' => 0],
                ['step' => 3, 'action' => 'dm', 'label' => 'DM 0', 'body' => '', 'delay_hours' => 2],
                ['step' => 4, 'action' => 'dm', 'label' => 'DM 1', 'body' => 'Pitch DM 1', 'delay_hours' => 24],
            ],
        ]);

        LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/no-dm-draft-lead/',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 3,
            'connected_at' => $now->copy()->subDays(2),
            'last_dm_sent_at' => $now->copy()->subDays(2),
            'next_action_at' => $now->copy()->subMinute(),
            'metadata' => [],
        ]);

        $claimed = $service->claimNextTask(1, 'worker-1');
        expect($claimed)->not->toBeNull()
            ->and((int) $claimed['step'])->toBe(4)
            ->and($claimed['dm_ordinal'])->toBe(2);
    } finally {
        Carbon::setTestNow();
    }
});
