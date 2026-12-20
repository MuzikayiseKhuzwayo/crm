<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Mail\DailyAlertDigestMail;
use VentureDrake\LaravelCrm\Mail\MorningOpportunityDigestMail;
use VentureDrake\LaravelCrm\Models\AlertDigestItem;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\AlertDigestService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityDigestService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function makeDigestUser(string $email, string $name = 'Digest User', ?int $teamId = null): User
{
    $attrs = [
        'name' => $name,
        'email' => $email,
        'password' => bcrypt('secret'),
    ];

    if ($teamId !== null) {
        $attrs['current_team_id'] = $teamId;
    }

    return User::create($attrs);
}

test('alert digest deduplicates flapping alerts and sends one aggregated themed email once per local day', function () {
    Mail::fake();

    $user = makeDigestUser('ops@alchemy.test', 'Ops Lead');
    Setting::create([
        'user_id' => $user->id,
        'name' => 'timezone',
        'value' => 'Africa/Johannesburg',
    ]);

    $service = app(AlertDigestService::class);

    // Flapping monitor recorded 3 times -> collapses into 1 row with occurrences = 3
    for ($i = 0; $i < 3; $i++) {
        $service->recordAlert(
            userId: $user->id,
            category: AlertDigestItem::CATEGORY_MONITOR,
            severity: AlertDigestItem::SEVERITY_CRITICAL,
            title: 'Monitor DOWN: Production API',
            summary: 'https://api.alchemy.test is reporting DOWN · HTTP 503',
            actionUrl: 'https://engine.techfusion-alchemy.xyz/crm/monitors/1',
            actionLabel: 'Inspect monitor',
            dedupeKey: 'monitor:1:down'
        );
    }

    $service->recordAlert(
        userId: $user->id,
        category: AlertDigestItem::CATEGORY_TASK,
        severity: AlertDigestItem::SEVERITY_INFO,
        title: 'Task due: Follow up with enterprise lead',
        summary: 'Send architecture deck before Friday.',
        actionUrl: 'https://engine.techfusion-alchemy.xyz/crm/tasks/42',
        actionLabel: 'View task',
        dedupeKey: 'task-reminder:42'
    );

    expect(AlertDigestItem::withoutGlobalScopes()->where('user_id', $user->id)->count())->toBe(2);
    expect(AlertDigestItem::withoutGlobalScopes()->where('dedupe_key', 'monitor:1:down')->value('occurrences'))->toBe(3);

    // 05:00 UTC = 07:00 SAST (before 08:00 send hour) -> should NOT send
    $early = $service->dispatchDueDigests(Carbon::create(2026, 12, 19, 5, 0, 0, 'UTC'));
    expect($early['sent'])->toBe(0);
    Mail::assertNothingSent();

    // 06:00 UTC = 08:00 SAST (inside send window) -> sends ONE aggregated email
    $due = $service->dispatchDueDigests(Carbon::create(2026, 12, 19, 6, 0, 0, 'UTC'));
    expect($due['sent'])->toBe(1);
    expect($due['alerts_digested'])->toBe(2);

    Mail::assertSent(DailyAlertDigestMail::class, 1);
    Mail::assertSent(DailyAlertDigestMail::class, function (DailyAlertDigestMail $mail) use ($user) {
        $html = $mail->render();

        return $mail->hasTo($user->email)
            && str_contains($html, 'DAILY ALERTS')
            && str_contains($html, 'Monitor DOWN: Production API')
            && str_contains($html, '&times;3')
            && str_contains($html, 'Task due: Follow up with enterprise lead')
            && str_contains($html, 'Africa/Johannesburg')
            && str_contains($html, '#0f172a');
    });

    // All items marked digested
    expect(AlertDigestItem::withoutGlobalScopes()->where('user_id', $user->id)->whereNull('digested_at')->count())->toBe(0);

    // Another alert arrives later the same day at 07:00 UTC (09:00 SAST) -> should NOT send a second digest today
    $service->recordAlert(
        userId: $user->id,
        category: AlertDigestItem::CATEGORY_TASK,
        severity: AlertDigestItem::SEVERITY_INFO,
        title: 'Task due: Afternoon check-in',
        dedupeKey: 'task-reminder:99'
    );
    $sameDay = $service->dispatchDueDigests(Carbon::create(2026, 12, 19, 7, 0, 0, 'UTC'));
    expect($sameDay['sent'])->toBe(0);
    Mail::assertSent(DailyAlertDigestMail::class, 1);
});

test('reminders command queues alerts for daily digest instead of sending individual emails', function () {
    Notification::fake();
    Mail::fake();

    config()->set('laravel-crm.digests.alerts_enabled', true);
    config()->set('laravel-crm.digests.aggregate_reminders', true);
    config()->set('laravel-crm.timezone', 'UTC');

    Setting::create([
        'name' => 'timezone',
        'value' => 'UTC',
    ]);

    $user = makeDigestUser('tasks@alchemy.test', 'Task Owner');

    $task = Task::create([
        'name' => 'Send proposal to Acme',
        'description' => 'Include pricing tiers',
        'due_at' => Carbon::now('UTC')->addMinutes(5)->format('Y-m-d H:i:s'),
        'reminder_email' => 0,
        'user_owner_id' => $user->id,
        'user_assigned_id' => $user->id,
        'user_created_id' => $user->id,
        'taskable_type' => User::class,
        'taskable_id' => $user->id,
    ]);

    Artisan::call('laravelcrm:reminders');

    Notification::assertNothingSent();
    Mail::assertNothingSent();

    $task->refresh();
    expect((int) $task->reminder_email)->toBe(1);

    $queued = AlertDigestItem::withoutGlobalScopes()
        ->where('user_id', $user->id)
        ->where('dedupe_key', 'task-reminder:'.$task->id)
        ->first();

    expect($queued)->not->toBeNull();
    expect($queued->category)->toBe(AlertDigestItem::CATEGORY_TASK);
    expect($queued->title)->toContain('Send proposal to Acme');
});

test('morning opportunity digest sends in each recipient timezone and renders themed opportunity cards', function () {
    Mail::fake();

    $sastUser = makeDigestUser('muzi@alchemy.test', 'Muzi', 101);
    $nyUser = makeDigestUser('alex@alchemy.test', 'Alex', 102);

    Setting::create(['user_id' => $sastUser->id, 'name' => 'timezone', 'value' => 'Africa/Johannesburg']);
    Setting::create(['user_id' => $nyUser->id, 'name' => 'timezone', 'value' => 'America/New_York']);

    WorkspaceProfile::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 101,
        'user_id' => $sastUser->id,
        'company_name' => 'Alchemy Studio',
        'brand_kit_json' => [
            'theme_preset' => WorkspaceProfile::PRESET_OBSIDIAN,
            'brand_name' => 'Alchemy Studio',
            'primary_color' => '#0f172a',
            'accent_color' => '#ff6b1a',
        ],
    ]);

    Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 101,
        'user_id' => $sastUser->id,
        'platform' => 'linkedin',
        'source_url' => 'https://linkedin.com/posts/high-intent-1',
        'source_hash' => Opportunity::hashFor('https://linkedin.com/posts/high-intent-1', 101),
        'author_name' => 'Sarah Connor',
        'author_handle' => '@sarahc',
        'title' => 'Looking for multichannel outreach automation with warmup',
        'snippet' => 'Our SDR team is getting hit by spam filters. Anyone recommend an engine with native DNS guard and warmup?',
        'matched_keyword' => 'outreach automation',
        'intent_score' => 92,
        'ai_draft' => 'We built Alchemy specifically for native warmup and DNS guardrails — happy to share our deliverability checklist.',
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => Carbon::create(2026, 12, 19, 4, 0, 0, 'UTC'),
    ]);

    // Dismissed opportunity should be excluded
    Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 101,
        'user_id' => $sastUser->id,
        'platform' => 'reddit',
        'source_url' => 'https://reddit.com/r/saas/dismissed-1',
        'source_hash' => Opportunity::hashFor('https://reddit.com/r/saas/dismissed-1', 101),
        'author_name' => 'Ignored User',
        'snippet' => 'Already dismissed post',
        'intent_score' => 88,
        'status' => Opportunity::STATUS_DISMISSED,
        'discovered_at' => Carbon::create(2026, 12, 19, 4, 0, 0, 'UTC'),
    ]);

    Opportunity::withoutGlobalScopes()->create([
        'external_id' => (string) Str::uuid(),
        'team_id' => 102,
        'user_id' => $nyUser->id,
        'platform' => 'x',
        'source_url' => 'https://x.com/founder/status/123',
        'source_hash' => Opportunity::hashFor('https://x.com/founder/status/123', 102),
        'author_name' => 'NY Founder',
        'snippet' => 'Need a CRM with automated LinkedIn + email sequences.',
        'intent_score' => 84,
        'status' => Opportunity::STATUS_NEW,
        'discovered_at' => Carbon::create(2026, 12, 19, 10, 0, 0, 'UTC'),
    ]);

    $service = app(OpportunityDigestService::class);

    // 06:30 UTC = 08:30 SAST (morning for Muzi), 01:30 EST (middle of night for Alex)
    $sastMorning = $service->dispatchDueDigests(Carbon::create(2026, 12, 19, 6, 30, 0, 'UTC'));
    expect($sastMorning['sent'])->toBe(1);

    Mail::assertSent(MorningOpportunityDigestMail::class, 1);
    Mail::assertSent(MorningOpportunityDigestMail::class, function (MorningOpportunityDigestMail $mail) use ($sastUser) {
        $html = $mail->render();

        return $mail->hasTo($sastUser->email)
            && str_contains($html, 'MORNING OPPORTUNITIES')
            && str_contains($html, 'Good morning, Muzi')
            && str_contains($html, 'Alchemy Studio')
            && str_contains($html, 'Intent 92/100')
            && str_contains($html, 'Draft ready:')
            && ! str_contains($html, 'Already dismissed post');
    });

    // 13:30 UTC = 15:30 SAST (already sent for Muzi), 08:30 EST (morning for Alex!)
    $nyMorning = $service->dispatchDueDigests(Carbon::create(2026, 12, 19, 13, 30, 0, 'UTC'));
    expect($nyMorning['sent'])->toBe(1);

    Mail::assertSent(MorningOpportunityDigestMail::class, 2);
    Mail::assertSent(MorningOpportunityDigestMail::class, function (MorningOpportunityDigestMail $mail) use ($nyUser) {
        $html = $mail->render();

        return $mail->hasTo($nyUser->email)
            && str_contains($html, 'Good morning, Alex')
            && str_contains($html, 'America/New_York')
            && str_contains($html, 'Intent 84/100');
    });

    // Re-running at 14:00 UTC (09:00 EST) must NOT duplicate Alex's morning email
    $repeat = $service->dispatchDueDigests(Carbon::create(2026, 12, 19, 14, 0, 0, 'UTC'));
    expect($repeat['sent'])->toBe(0);
    Mail::assertSent(MorningOpportunityDigestMail::class, 2);
});
