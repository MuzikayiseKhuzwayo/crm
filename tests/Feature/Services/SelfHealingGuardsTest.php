<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Jobs\SendSmsCampaignRecipient;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsCampaignRecipient;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\EmailAccountSelectorService;
use VentureDrake\LaravelCrm\Services\LinkedinSafetyGovernor;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;
use VentureDrake\LaravelCrm\Services\Sms\SmsSafetyGovernor;

beforeEach(function () {
    Cache::flush();
});

test('LinkedinSafetyGovernor hard-enforces Social Warmup Stage 1 DM block and 25% cap even when healthy', function () {
    $now = Carbon::parse('2026-12-10 10:00:00', 'UTC');

    SocialAccountHealth::create([
        'platform' => 'instagram',
        'account_key' => 'warmup_ig',
        'score' => 92,
        'status' => SocialAccountHealth::STATUS_HEALTHY,
        'mode' => SocialAccountHealth::MODE_ADVISORY,
        'warmup_enabled' => true,
        'warmup_stage' => 1,
        'warmup_started_at' => $now,
    ]);

    $campaign = LinkedinCampaign::create([
        'name' => 'IG Warmup Test',
        'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
        'account_key' => 'warmup_ig',
        'status' => LinkedinCampaign::STATUS_ACTIVE,
        'active_days' => [1, 2, 3, 4, 5, 6, 7],
        'active_start_hour' => 0,
        'active_end_hour' => 24,
        'timezone' => 'UTC',
        'daily_dm_limit' => 20,
        'daily_like_limit' => 40,
        'sequence_steps' => [['step' => 1, 'action' => 'dm', 'delay_hours' => 0]],
    ]);

    $governor = app(LinkedinSafetyGovernor::class);
    $eval = $governor->evaluateAllActions($campaign, ['dm', 'like_posts'], $now);

    expect($eval['dm']['allowed'])->toBeFalse();
    expect($eval['dm']['reason'])->toBe('warmup_stage_blocks_dm');
    expect($eval['like_posts']['allowed'])->toBeTrue();
    expect($eval['like_posts']['remaining_today']['like_posts'])->toBe(10); // 25% of 40
});

test('LinkedinSafetyGovernor::evaluatePostCap blocks scheduled posts during social probation or critical health', function () {
    $now = Carbon::parse('2026-12-10 10:00:00', 'UTC');

    SocialAccountHealth::create([
        'platform' => 'linkedin',
        'account_key' => 'probation_li',
        'score' => 55,
        'status' => SocialAccountHealth::STATUS_WARNING,
        'probation_until' => $now->copy()->addDays(5),
    ]);

    $governor = app(LinkedinSafetyGovernor::class);
    $res = $governor->evaluatePostCap(null, 'linkedin', 'probation_li', $now);

    expect($res['allowed'])->toBeFalse();
    expect($res['reason'])->toBe('social_health_probation');
});

test('SmsSafetyGovernor trips circuit breaker after threshold and SendSmsCampaignRecipient defers sends', function () {
    $settings = app(SettingService::class);
    $settings->set('sms_circuit_breaker_threshold', '2');
    $settings->set('sms_driver', SmsManager::DRIVER_WHATSAPP_CLOUD);
    $settings->set('sms_whatsapp_cloud_phone_number_id', '123456');
    $settings->set('sms_whatsapp_cloud_access_token', 'token-abc');
    $settings->forgetCache();

    $governor = app(SmsSafetyGovernor::class);
    expect($governor->recordFailure('whatsapp_cloud', 'HTTP 429'))->toBeFalse();
    expect($governor->recordFailure('whatsapp_cloud', 'HTTP 429'))->toBeTrue();

    $guard = $governor->canSend('whatsapp_cloud');
    expect($guard['allowed'])->toBeFalse();
    expect($guard['reason'])->toBe('sms_circuit_breaker_open');

    Http::fake(); // Must NOT be called when circuit breaker is open

    $person = Person::create(['first_name' => 'Thabo', 'last_name' => 'Test']);
    $phone = Phone::create([
        'number' => '+27820001234',
        'type' => 'mobile',
        'primary' => true,
        'subscribed' => true,
        'phoneable_type' => Person::class,
        'phoneable_id' => $person->id,
    ]);
    $campaign = SmsCampaign::create([
        'name' => 'Guarded WA',
        'body' => 'Hello',
        'driver' => SmsManager::DRIVER_WHATSAPP_CLOUD,
        'status' => 'sending',
    ]);
    $recipient = SmsCampaignRecipient::create([
        'sms_campaign_id' => $campaign->id,
        'phone_id' => $phone->id,
        'person_id' => $person->id,
        'number' => '+27820001234',
        'status' => 'pending',
    ]);

    (new SendSmsCampaignRecipient($recipient))->handle(app(SmsManager::class), $governor);

    expect($recipient->fresh()->status)->toBe('pending');
    expect($recipient->fresh()->error)->toContain('circuit breaker open');
    Http::assertNothingSent();
});

test('EmailAccountSelectorService skips accounts with critical EmailDomainHealth and rotates to healthy domain', function () {
    $brokenAccount = EmailAccount::create([
        'name' => 'Broken Domain Inbox',
        'from_email' => 'ops@broken-dns.example',
        'driver' => 'resend',
        'daily_limit' => 50,
        'is_active' => true,
    ]);
    $healthyAccount = EmailAccount::create([
        'name' => 'Healthy Domain Inbox',
        'from_email' => 'ops@healthy-dns.example',
        'driver' => 'resend',
        'daily_limit' => 50,
        'is_active' => true,
    ]);

    EmailDomainHealth::create([
        'domain' => 'broken-dns.example',
        'score' => 25,
        'status' => EmailDomainHealth::STATUS_CRITICAL,
    ]);
    EmailDomainHealth::create([
        'domain' => 'healthy-dns.example',
        'score' => 100,
        'status' => EmailDomainHealth::STATUS_HEALTHY,
    ]);

    $campaign = EmailCampaign::create([
        'name' => 'DNS Guarded Campaign',
        'subject' => 'Hello',
        'body' => '<p>Hi</p>',
        'rotation_enabled' => true,
        'status' => 'sending',
    ]);

    $selected = app(EmailAccountSelectorService::class)->selectForCampaign($campaign);
    expect($selected)->not->toBeNull();
    expect($selected->id)->toBe($healthyAccount->id);
});
