<?php

use Carbon\Carbon;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;

afterEach(function () {
    Carbon::setTestNow();
});

function makeWaterfallCampaign(string $name, string $platform, int $priority = 10): LinkedinCampaign
{
    return LinkedinCampaign::create([
        'name' => $name,
        'platform' => $platform,
        'account_key' => 'techfusion_automata',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'priority' => $priority,
        'daily_dm_limit' => 25,
        'daily_connect_limit' => 25,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'sequence_steps' => [
            ['step' => 1, 'action' => $platform === LinkedinCampaign::PLATFORM_LINKEDIN ? 'connect' : 'dm', 'delay_hours' => 0, 'body' => 'Hi {{first_name}}'],
        ],
    ]);
}

it('rotates FB -> IG -> Email on cannot_message, records blocked channels, prevents re-enrollment, and creates one deduped Sales Nav task', function () {
    $fbCampaign = makeWaterfallCampaign('Property Meta Ads (Facebook)', LinkedinCampaign::PLATFORM_FACEBOOK);
    $igCampaign = makeWaterfallCampaign('Property Meta Ads (Instagram)', LinkedinCampaign::PLATFORM_INSTAGRAM);
    $emailCampaign = makeWaterfallCampaign('Property Speed-to-Lead (Email)', LinkedinCampaign::PLATFORM_EMAIL);

    $org = Organization::create([
        'name' => 'Alamo Costa del Sol Real Estate',
    ]);
    $person = Person::create([
        'first_name' => 'Alamo Costa del Sol',
        'last_name' => 'Team',
        'instagram' => 'https://www.instagram.com/alamocostadelsol/',
    ]);
    Email::create([
        'address' => 'contact@alamocostadelsol.com',
        'primary' => true,
        'type' => 'work',
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
    ]);
    $lead = Lead::create([
        'title' => 'Alamo Costa del Sol Real Estate - Founder / MD',
        'lead_status_id' => 1,
        'person_id' => $person->id,
        'organization_id' => $org->id,
        'facebook' => 'https://www.facebook.com/alamocostadelsol/',
        'user_owner_id' => 1,
    ]);

    $service = new LinkedinOutreachService;

    // 1. Facebook fails with page_messaging_disabled -> rotates to Instagram + creates Sales Nav task (no LinkedIn)
    $fbRecipient = $service->enrollLeads($fbCampaign, collect([$lead]))['recipients'][0];
    $fbTask = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion_automata', ['facebook']);
    expect($fbTask)->not->toBeNull();

    $service->failTask($fbRecipient->fresh(), $fbTask['lease_token'], 'page_messaging_disabled', 'Page does not accept messages.');

    $lead->refresh();
    expect($fbRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($lead->isChannelBlocked('facebook'))->toBeTrue()
        ->and($lead->isChannelBlocked('instagram'))->toBeFalse();

    $igRecipient = LinkedinCampaignRecipient::where('linkedin_campaign_id', $igCampaign->id)
        ->where('lead_id', $lead->id)
        ->first();
    expect($igRecipient)->not->toBeNull()
        ->and($igRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED);

    // 2. Instagram also fails with dm_disabled -> auto-enrolls generic email into Email campaign + updates same Sales Nav task (no duplicate)
    $igTask = $service->claimNextTask(null, 'ig-worker', 300, null, 'techfusion_automata', ['instagram']);
    expect($igTask)->not->toBeNull();

    $service->failTask($igRecipient->fresh(), $igTask['lease_token'], 'dm_disabled', 'Account restricts DMs.');

    $lead->refresh();
    expect($igRecipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_SKIPPED)
        ->and($lead->isChannelBlocked('instagram'))->toBeTrue();

    $emailRecipient = LinkedinCampaignRecipient::where('linkedin_campaign_id', $emailCampaign->id)
        ->where('lead_id', $lead->id)
        ->first();
    expect($emailRecipient)->not->toBeNull()
        ->and($emailRecipient->status)->toBe(LinkedinCampaignRecipient::STATUS_QUEUED)
        ->and($emailRecipient->profile_url)->toBe('contact@alamocostadelsol.com');

    $salesNavTasks = Task::where('taskable_id', $lead->id)
        ->where('name', 'like', LinkedinOutreachService::SALES_NAV_TASK_PREFIX.'%')
        ->get();

    expect($salesNavTasks)->toHaveCount(1)
        ->and($salesNavTasks->first()->description)->toContain('Facebook (page_messaging_disabled)')
        ->and($salesNavTasks->first()->description)->toContain('Instagram (dm_disabled)')
        ->and($salesNavTasks->first()->description)->toContain('contact@alamocostadelsol.com')
        ->and($salesNavTasks->first()->description)->toContain('https://www.linkedin.com/sales/search/people?keywords=');

    // 3. Re-enrolling the lead in another Facebook campaign is blocked automatically
    $secondFbCampaign = makeWaterfallCampaign('Second Facebook Campaign', LinkedinCampaign::PLATFORM_FACEBOOK);
    $reenroll = $service->enrollLeads($secondFbCampaign, collect([$lead]));
    expect($reenroll['enrolled'])->toBe(0)
        ->and($reenroll['skipped_blocked'])->toBe(1);
});

it('rotates to Email and creates a Sales Nav task after repeated transient send failures exhaust retries', function () {
    $igCampaign = makeWaterfallCampaign('Instagram Outreach', LinkedinCampaign::PLATFORM_INSTAGRAM);
    $emailCampaign = makeWaterfallCampaign('Email Fallback', LinkedinCampaign::PLATFORM_EMAIL);

    $person = Person::create(['first_name' => 'Agency', 'last_name' => 'Team']);
    Email::create([
        'address' => 'info@agency.example',
        'primary' => true,
        'type' => 'work',
        'emailable_type' => Person::class,
        'emailable_id' => $person->id,
    ]);
    $lead = Lead::create([
        'title' => 'Agency Lead',
        'lead_status_id' => 1,
        'person_id' => $person->id,
        'instagram' => 'https://www.instagram.com/agencyexample/',
        'user_owner_id' => 1,
    ]);

    $service = new LinkedinOutreachService;
    $recipient = $service->enrollLeads($igCampaign, collect([$lead]))['recipients'][0];

    for ($attempt = 1; $attempt <= LinkedinOutreachService::MAX_TRANSIENT_ATTEMPTS; $attempt++) {
        Carbon::setTestNow(now()->addHours($attempt));
        $task = $service->claimNextTask(null, 'ig-worker', 300, null, 'techfusion_automata', ['instagram']);
        expect($task)->not->toBeNull();
        $service->failTask($recipient->fresh(), $task['lease_token'], 'send_button_missing', 'Composer blocked by page settings');
    }

    $lead->refresh();
    expect($recipient->fresh()->status)->toBe(LinkedinCampaignRecipient::STATUS_FAILED)
        ->and($lead->isChannelBlocked('instagram'))->toBeTrue();

    expect(
        LinkedinCampaignRecipient::where('linkedin_campaign_id', $emailCampaign->id)
            ->where('lead_id', $lead->id)
            ->where('profile_url', 'info@agency.example')
            ->exists()
    )->toBeTrue();

    expect(
        Task::where('taskable_id', $lead->id)
            ->whereNull('completed_at')
            ->where('name', 'like', LinkedinOutreachService::SALES_NAV_TASK_PREFIX.'%')
            ->exists()
    )->toBeTrue();
});

it('auto-completes the Sales Nav task and enrolls the lead into LinkedIn when a LinkedIn profile is associated', function () {
    $fbCampaign = makeWaterfallCampaign('Facebook Outreach', LinkedinCampaign::PLATFORM_FACEBOOK);
    $linkedinCampaign = makeWaterfallCampaign('LinkedIn Founders', LinkedinCampaign::PLATFORM_LINKEDIN);

    $org = Organization::create(['name' => 'Marbella Estates']);
    $lead = Lead::create([
        'title' => 'Marbella Estates - Founder',
        'lead_status_id' => 1,
        'organization_id' => $org->id,
        'facebook' => 'https://www.facebook.com/marbellaestates/',
        'user_owner_id' => 1,
    ]);

    $service = new LinkedinOutreachService;
    $fbRecipient = $service->enrollLeads($fbCampaign, collect([$lead]))['recipients'][0];
    $fbTask = $service->claimNextTask(null, 'fb-worker', 300, null, 'techfusion_automata', ['facebook']);
    $service->failTask($fbRecipient->fresh(), $fbTask['lease_token'], 'cannot_message', 'Messaging disabled.');

    $task = Task::where('taskable_id', $lead->id)
        ->where('name', 'like', LinkedinOutreachService::SALES_NAV_TASK_PREFIX.'%')
        ->first();
    expect($task)->not->toBeNull()
        ->and($task->completed_at)->toBeNull()
        ->and($task->description)->toContain('No reachable fallback campaign/channel available');

    // Founder finds key person on Sales Nav and attaches LinkedIn URL
    $lead->update(['linkedin' => 'https://www.linkedin.com/in/carlos-marbella-founder/']);
    $resolved = $service->resolveSalesNavLookupIfReady($lead->fresh());

    expect($resolved)->toBeTrue()
        ->and($task->fresh()->completed_at)->not->toBeNull()
        ->and(
            LinkedinCampaignRecipient::where('linkedin_campaign_id', $linkedinCampaign->id)
                ->where('lead_id', $lead->id)
                ->where('status', LinkedinCampaignRecipient::STATUS_QUEUED)
                ->exists()
        )->toBeTrue();
});
