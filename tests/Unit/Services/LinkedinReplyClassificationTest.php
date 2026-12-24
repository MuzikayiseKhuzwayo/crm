<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\ClaimLinkedinTaskRequest;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachEvent;
use VentureDrake\LaravelCrm\Models\LinkedinOutreachMessage;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Services\LeadHygieneService;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\OutreachActivityService;

test('syncInboxEvents and failTask reply_detected ignore LinkedIn deleted-message placeholders', function () {
    $now = Carbon::parse('2026-12-22 12:08:31', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Reply Classification Guard',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Hi'],
                ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ],
        ]);

        $lead = Lead::create([
            'team_id' => 1,
            'title' => 'Gun Clawvuthinan',
            'linkedin' => 'https://www.linkedin.com/in/gun-clawvuthinan/',
        ]);
        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'linkedin_url' => 'https://www.linkedin.com/in/gun-clawvuthinan/',
            'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
            'current_step' => 2,
        ]);

        // 1. Inbox sync with "This message has been deleted." must not mark replied or log reply_received
        $service->syncInboxEvents(1, [], [
            [
                'slug' => 'gun-clawvuthinan',
                'snippet' => 'This message has been deleted.',
                'replied_at' => '2026-12-22T11:22:00Z',
            ],
        ]);

        expect($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
            ->and($campaign->fresh()->replied_count)->toBe(0)
            ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_REPLY_RECEIVED)->count())->toBe(0)
            ->and(OutreachActivity::where('lead_id', $lead->id)->where('direction', OutreachActivity::DIRECTION_INBOUND)->count())->toBe(0);

        // 2. failTask('reply_detected') with deleted placeholder must not mark replied
        $recipient->update([
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'lease_token' => 'tok-del',
            'lease_expires_at' => $now->copy()->addMinutes(5),
        ]);
        $service->failTask($recipient->fresh(), 'tok-del', 'reply_detected', 'This message has been deleted.', [
            'reply_snippet' => 'This message has been deleted.',
        ]);

        expect($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_IN_SEQUENCE)
            ->and($campaign->fresh()->replied_count)->toBe(0)
            ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_REPLY_RECEIVED)->count())->toBe(0);

        // 3. syncThreadTranscript ignores deleted-message placeholder bubbles
        app(OutreachActivityService::class)->syncThreadTranscript(1, 'linkedin', 'default', [
            ['direction' => 'inbound', 'body' => 'This message has been deleted.', 'occurred_at' => '2026-12-22T11:22:00Z'],
        ], [
            'recipient' => $recipient->fresh(),
            'campaign' => $campaign,
        ]);

        expect(OutreachActivity::where('lead_id', $lead->id)->where('direction', OutreachActivity::DIRECTION_INBOUND)->count())->toBe(0);
    } finally {
        Carbon::setTestNow();
    }
});

test('failTask set_stage logs skipped instead of reply_received and does not inflate replied_count', function () {
    $now = Carbon::parse('2026-12-22 05:26:03', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Stage Guard Campaign',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Hi'],
            ],
        ]);
        $lead = Lead::create([
            'team_id' => 1,
            'title' => 'eThekwini Municipality',
            'linkedin' => 'https://www.linkedin.com/in/bongumusa-zondo/',
        ]);
        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'linkedin_url' => 'https://www.linkedin.com/in/bongumusa-zondo/',
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'current_step' => 1,
            'lease_token' => 'tok-stage',
            'lease_expires_at' => $now->copy()->addMinutes(5),
        ]);

        $service->failTask($recipient, 'tok-stage', 'set_stage', 'Stage updated to "Call Scheduled" in Co-Pilot.', [
            'target_stage' => 'Call Scheduled',
        ]);

        expect($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
            ->and($campaign->fresh()->replied_count)->toBe(0)
            ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_REPLY_RECEIVED)->count())->toBe(0)
            ->and(LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_SKIPPED)->count())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

test('failTask reply_detected stamps historical inbound thread timestamp instead of now and flags Conversation List as placeholder name', function () {
    $now = Carbon::parse('2026-12-22 05:14:04', 'UTC');
    Carbon::setTestNow($now);

    try {
        $service = new LinkedinOutreachService;
        $campaign = LinkedinCampaign::create([
            'team_id' => 1,
            'name' => 'Timestamp Accuracy Campaign',
            'status' => LinkedinCampaign::STATUS_ACTIVE,
            'sequence_steps' => [
                ['step' => 1, 'action' => 'connect', 'body' => 'Hi'],
                ['step' => 2, 'action' => 'dm', 'body' => 'DM 1', 'delay_hours' => 0],
            ],
        ]);
        $lead = Lead::create([
            'team_id' => 1,
            'title' => 'Haymee Perez Cogle',
            'linkedin' => 'https://www.linkedin.com/in/haymee-perez/',
        ]);
        $recipient = LinkedinCampaignRecipient::create([
            'team_id' => 1,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'linkedin_url' => 'https://www.linkedin.com/in/haymee-perez/',
            'status' => LinkedinCampaignRecipient::STATUS_LEASED,
            'current_step' => 2,
            'lease_token' => 'tok-hist',
            'lease_expires_at' => $now->copy()->addMinutes(5),
        ]);

        $service->failTask($recipient, 'tok-hist', 'reply_detected', 'Prospect already replied.', [
            'reply_snippet' => 'Happy to connect Muzikayise!',
            'thread_messages' => [
                ['direction' => 'outbound', 'body' => 'Hi Haymee', 'occurred_at' => '2026-12-11T09:17:00Z'],
                ['direction' => 'inbound', 'body' => 'Happy to connect Muzikayise!', 'occurred_at' => '2026-12-11T09:17:00Z'],
            ],
        ]);

        $event = LinkedinOutreachEvent::where('action', LinkedinOutreachEvent::ACTION_REPLY_RECEIVED)->first();
        expect($event)->not->toBeNull()
            ->and($event->occurred_at->toDateString())->toBe('2026-12-11')
            ->and($recipient->fresh()->replied_at->toDateString())->toBe('2026-12-11');

        expect(LeadHygieneService::isPlaceholderInboundName('Conversation List (Linkedin Inbound)'))->toBeTrue()
            ->and(LeadHygieneService::isPlaceholderInboundName('Conversation List'))->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

it('ignores outbound deleted-message placeholders in thread transcript and inbox sync', function () {
    $service = app(LinkedinOutreachService::class);
    $activityService = app(OutreachActivityService::class);
    $lead = Lead::create([
        'team_id' => 1,
        'title' => 'Gun Clawvuthinan',
        'linkedin' => 'https://www.linkedin.com/in/gun-clawvuthinan/',
    ]);

    $campaign = LinkedinCampaign::create([
        'team_id' => 1,
        'name' => 'Outbound Placeholder Test',
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'sequence_steps' => [
            ['step' => 1, 'action' => 'connect', 'delay_hours' => 0, 'body' => 'Hi'],
            ['step' => 2, 'action' => 'dm', 'delay_hours' => 4, 'body' => 'Hello'],
        ],
    ]);

    $recipient = LinkedinCampaignRecipient::create([
        'team_id' => 1,
        'linkedin_campaign_id' => $campaign->id,
        'lead_id' => $lead->id,
        'linkedin_url' => 'https://www.linkedin.com/in/gun-clawvuthinan/',
        'normalized_linkedin_slug' => 'gun-clawvuthinan',
        'normalized_handle' => 'gun-clawvuthinan',
        'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
        'current_step' => 2,
    ]);

    $activityService->syncThreadTranscript(
        $campaign->team_id,
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'techfusion_automata',
        [
            ['direction' => 'outbound', 'body' => 'This message has been deleted.', 'occurred_at' => '2026-12-22T11:22:00Z'],
            ['direction' => 'outbound', 'body' => 'You unsent a message', 'occurred_at' => '2026-12-22T11:23:00Z'],
        ],
        ['recipient' => $recipient, 'campaign' => $campaign]
    );

    $service->syncInboxEvents(
        $campaign->team_id,
        [],
        [],
        [
            ['slug' => 'gun-clawvuthinan', 'snippet' => 'You: This message has been deleted.', 'sent_at' => '2026-12-22T11:24:00Z'],
        ],
        LinkedinCampaign::PLATFORM_LINKEDIN,
        'techfusion_automata'
    );

    expect(LinkedinOutreachMessage::where('linkedin_campaign_recipient_id', $recipient->id)->count())->toBe(0)
        ->and(OutreachActivity::where('linkedin_campaign_recipient_id', $recipient->id)->count())->toBe(0);
});

it('accepts up to 3600s Co-Pilot lease_seconds in ClaimLinkedinTaskRequest', function () {
    $rules = (new ClaimLinkedinTaskRequest)->rules();

    expect(Validator::make([
        'worker_id' => 'worker-copilot',
        'lease_seconds' => 3600,
    ], $rules)->passes())->toBeTrue();

    expect(Validator::make([
        'worker_id' => 'worker-copilot',
        'lease_seconds' => 3601,
    ], $rules)->fails())->toBeTrue();
});
