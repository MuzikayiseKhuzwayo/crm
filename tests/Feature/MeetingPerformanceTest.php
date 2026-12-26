<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\MeetingPerformanceService;

function makeMeetingApiActor(): array
{
    $user = \VentureDrake\LaravelCrm\Tests\Stubs\User::create([
        'name' => 'Muzikayise Khuzwayo',
        'email' => 'meeting-op-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => 1,
        'team_ids' => json_encode([1]),
    ]);

    $token = $user->createToken('meeting-perf-test')->plainTextToken;

    return [$user, ['Authorization' => "Bearer {$token}"]];
}

function sampleGeminiMarkdown(): string
{
    return <<<'MD'
Dec 24, 2026

## **Meeting Dec 24, 2026 at 13:31 SAST**

### **Summary**

Strategic partnership alignment combining web development, ads, and automation for high-ticket clients.

### **Decisions**

* **Partnership For High-Ticket Deals** Participants agreed to form a strategic partnership for six-figure clients.

### **Next steps**

- [ ] \[Yonatech\] Send the business context and documents to Muzikayise Khuzwayo.
- [ ] \[Muzikayise Khuzwayo\] Provide automation assessment after receiving context.
- [ ] \[Unassigned\] Schedule a partnership meeting with Keon for Tuesday the 29th.

## **Meeting Dec 24, 2026 at 13:31 SAST \- Transcript**

### **00:01:00** {#00:01:00}

**Muzikayise Khuzwayo:** Thanks for jumping on today, let us align on scope and next steps.

**Yonatech:** Sounds great, we have a large transport subcontractor currently doing everything manually on paper and we want to automate their analytics and onboarding.

### **00:20:00** {#00:20:00}

**Yonatech:** I will send over the full docs tonight so you can review before Tuesday.

**Muzikayise Khuzwayo:** Perfect, let us lock Tuesday on the calendar.
MD;
}

test('meeting_outcomes migration runs cleanly down, up, and idempotently with configured prefix', function () {
    $migration = require dirname(__DIR__, 2).'/database/updates/2026_12_26_120000_create_meeting_outcomes_table.php';
    $prefix = config('laravel-crm.db_table_prefix');

    $migration->down();
    expect(Schema::hasTable($prefix.'meeting_outcomes'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable($prefix.'meeting_outcomes'))->toBeTrue();

    $migration->up();
    expect(Schema::hasTable($prefix.'meeting_outcomes'))->toBeTrue();
});

test('pre-meeting prep builds structured C.L.O.S.E.R. dossier from linked Lead and PreCallBooking', function () {
    [$user, $headers] = makeMeetingApiActor();

    $org = Organization::create(['name' => 'Numida', 'user_owner_id' => $user->id]);
    $person = Person::create(['first_name' => 'Lakshaya', 'last_name' => 'Soin', 'organization_id' => $org->id, 'user_owner_id' => $user->id]);
    $lead = Lead::create(['title' => 'Numida Outbound Pilot', 'person_id' => $person->id, 'organization_id' => $org->id, 'user_owner_id' => $user->id]);
    $booking = PreCallBooking::create([
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'attendee_emails' => ['lakshaya@numida.com'],
        'meeting_at' => now()->addDays(2),
        'meeting_url' => 'https://meet.google.com/abc-defg-hij',
        'prospect_context' => 'Exploring owned agentic outbound pilot across East Africa.',
        'subject' => 'Numida Outbound Pilot Discovery',
        'user_owner_id' => $user->id,
    ]);

    $response = $this->withHeaders($headers)->postJson('/crm/api/v2/meetings/prep', [
        'pre_call_booking_id' => $booking->id,
        'lead_id' => $lead->id,
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'series_key' => 'numida-pilot',
        'success_criterion' => 'Lock outbound sales pilot scope and January kickoff date',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.mode', 'external_revenue')
        ->assertJsonPath('data.series_key', 'numida-pilot')
        ->assertJsonPath('data.success_criterion', 'Lock outbound sales pilot scope and January kickoff date')
        ->assertJsonPath('data.prep_brief.closer_checklist.target_host_talk_share_max_pct', 40)
        ->assertJsonPath('data.prep_brief.prospect.organization', 'Numida')
        ->assertJsonPath('data.prep_brief.pre_call_readiness.booking_id', $booking->id);

    expect($response->json('data.prepared_at'))->not->toBeNull();
});

test('google_meet_gemini artifact ingestion computes talk-share, flags orphan actions, and spawns owned CRM tasks', function () {
    [$user, $headers] = makeMeetingApiActor();
    $meeting = Meeting::create([
        'name' => 'Yonatech Partnership Sync',
        'start_at' => Carbon::parse('2026-12-24 11:31:00', 'UTC'),
        'finish_at' => Carbon::parse('2026-12-24 11:51:00', 'UTC'),
        'user_owner_id' => $user->id,
    ]);

    $response = $this->withHeaders($headers)->postJson('/crm/api/v2/meetings/artifacts/google_meet_gemini', [
        'meeting_id' => $meeting->id,
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'series_key' => 'yonatech-partnership',
        'host_name' => 'Muzikayise Khuzwayo',
        'external_doc_id' => 'doc-yonatech-123',
        'raw_markdown' => sampleGeminiMarkdown(),
        'create_tasks' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.source_provider', 'google_meet_gemini')
        ->assertJsonPath('data.attendance_status', 'held')
        ->assertJsonPath('data.orphan_action_count', 1)
        ->assertJsonPath('tasks_created', 2)
        ->assertJsonPath('diagnostics.likely_no_show', false);

    $hostShare = (float) $response->json('data.host_talk_share_pct');
    $extShare = (float) $response->json('data.external_talk_share_pct');
    expect($hostShare)->toBeGreaterThan(20.0)
        ->and($hostShare)->toBeLessThan(50.0)
        ->and(round($hostShare + $extShare, 1))->toBe(100.0)
        ->and((float) $response->json('data.duration_minutes'))->toBe(20.0)
        ->and($meeting->fresh()->outcome)->toBeInstanceOf(MeetingOutcome::class)
        ->and(Task::query()->where('taskable_type', MeetingOutcome::class)->count())->toBe(2);
});

test('empty or host-only transcript auto-classifies as no_show_external and structured fireflies webhook normalizes cleanly', function () {
    [, $headers] = makeMeetingApiActor();

    // Empty Google Meet room -> auto no_show_external
    $noShow = $this->withHeaders($headers)->postJson('/crm/api/v2/meetings/artifacts/google_meet_gemini', [
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'host_name' => 'Muzikayise Khuzwayo',
        'title' => 'Missed Discovery Slot',
        'raw_markdown' => "## **Meeting Dec 23, 2026 at 16:32 SAST**\n\n### **Summary**\n\nA summary wasn't produced.",
    ]);

    $noShow->assertCreated()
        ->assertJsonPath('data.attendance_status', 'no_show_external')
        ->assertJsonPath('diagnostics.likely_no_show', true);

    // Structured Fireflies webhook payload
    $fireflies = $this->withHeaders($headers)->postJson('/crm/api/v2/meetings/artifacts/fireflies', [
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'host_name' => 'Muzikayise Khuzwayo',
        'title' => 'Fireflies Enterprise Call',
        'external_doc_id' => 'ff-999',
        'duration_minutes' => 30,
        'utterances' => [
            ['speaker' => 'Muzikayise Khuzwayo', 'text' => 'What is your biggest outbound bottleneck right now?'],
            ['speaker' => 'Client VP', 'text' => 'Our reps spend four hours daily on manual follow-ups and still miss warm inbound leads within fifteen minutes.'],
        ],
        'decisions' => ['Approved 30-day pilot'],
        'actions' => [
            ['owner' => 'Client VP', 'text' => 'Sign pilot SOW by Friday'],
            ['owner' => 'Unassigned', 'text' => 'Book kickoff call'],
        ],
    ]);

    $fireflies->assertCreated()
        ->assertJsonPath('data.source_provider', 'fireflies')
        ->assertJsonPath('data.attendance_status', 'held')
        ->assertJsonPath('data.orphan_action_count', 1);

    expect((float) $fireflies->json('data.host_talk_share_pct'))->toBeLessThan(40.0);
});

test('evidence gate blocks HIT without artifact and MISS without defect code, then 7-day lag audit flips FALSE HIT', function () {
    [, $headers] = makeMeetingApiActor();

    $outcome = MeetingOutcome::create([
        'title' => 'AI Consulting Discovery',
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'meeting_at' => now()->subDays(10),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
    ]);

    // Blocked: HIT without artifact
    $this->withHeaders($headers)->postJson("/crm/api/v2/meetings/outcomes/{$outcome->external_id}/close", [
        'attendance_status' => 'held',
        'outcome_status' => 'hit',
    ])->assertStatus(422);

    // Blocked: MISS without defect_code
    $this->withHeaders($headers)->postJson("/crm/api/v2/meetings/outcomes/{$outcome->external_id}/close", [
        'attendance_status' => 'held',
        'outcome_status' => 'miss',
    ])->assertStatus(422);

    // Allowed: HIT with concrete artifact -> arms pending_7d
    $this->withHeaders($headers)->postJson("/crm/api/v2/meetings/outcomes/{$outcome->external_id}/close", [
        'attendance_status' => 'held',
        'outcome_status' => 'hit',
        'artifact_type' => MeetingOutcome::ARTIFACT_NEXT_MEETING,
        'artifact_summary' => 'Next proposal call booked for Tuesday 10:00 AM',
        'closer_score' => 5,
    ])->assertOk()
        ->assertJsonPath('data.outcome_status', 'hit')
        ->assertJsonPath('data.lag_status', 'pending_7d')
        ->assertJsonPath('data.closer_score', 5);

    // Pending lag list surfaces it (10 days old >= 7)
    $this->withHeaders($headers)->getJson('/crm/api/v2/meetings/outcomes?pending_lag=1')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // Flip to FALSE HIT (prospect ghosted Tuesday call)
    $this->withHeaders($headers)->postJson("/crm/api/v2/meetings/outcomes/{$outcome->external_id}/audit-lag", [
        'status' => MeetingOutcome::LAG_FALSE_HIT,
        'defect_code' => MeetingOutcome::DEFECT_HOLLOW_CLOSE,
    ])->assertOk()
        ->assertJsonPath('data.lag_status', 'false_hit')
        ->assertJsonPath('data.defect_code', 'hollow_close');

    expect($outcome->fresh()->false_hit_at)->not->toBeNull();
});

test('weekly report computes show rate, verified HIT %, cost per outcome, and fires hard triggers', function () {
    [$user, $headers] = makeMeetingApiActor();

    // 3 internal_ops sessions in valle-ops: 1 HIT + 2 consecutive MISSes -> triggers SUNSET_SERIES + CONSECUTIVE_MISSES
    MeetingOutcome::create([
        'title' => 'Valle Sync 1',
        'mode' => MeetingOutcome::MODE_INTERNAL_OPS,
        'series_key' => 'valle-ops',
        'decision_topic_key' => 'vps-hosting',
        'meeting_at' => now()->subDays(5),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_VERIFIED,
        'artifact_type' => MeetingOutcome::ARTIFACT_DECISION,
        'artifact_summary' => 'Buy VPS',
        'person_hours' => 1.0,
        'user_owner_id' => $user->id,
    ]);
    MeetingOutcome::create([
        'title' => 'Valle Sync 2',
        'mode' => MeetingOutcome::MODE_INTERNAL_OPS,
        'series_key' => 'valle-ops',
        'decision_topic_key' => 'vps-hosting',
        'meeting_at' => now()->subDays(3),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_MISS,
        'defect_code' => MeetingOutcome::DEFECT_STATUS_THEATER,
        'person_hours' => 0.5,
        'user_owner_id' => $user->id,
    ]);
    MeetingOutcome::create([
        'title' => 'Valle Sync 3',
        'mode' => MeetingOutcome::MODE_INTERNAL_OPS,
        'series_key' => 'valle-ops',
        'meeting_at' => now()->subDays(1),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_MISS,
        'defect_code' => MeetingOutcome::DEFECT_UNPREPARED_SCOPE,
        'person_hours' => 0.5,
        'user_owner_id' => $user->id,
    ]);

    // 1 external FALSE HIT + 1 external no-show
    MeetingOutcome::create([
        'title' => 'External Ghosted',
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'meeting_at' => now()->subDays(8),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_FALSE_HIT,
        'defect_code' => MeetingOutcome::DEFECT_HOLLOW_CLOSE,
        'host_talk_share_pct' => 81.0,
        'person_hours' => 1.0,
        'user_owner_id' => $user->id,
    ]);
    MeetingOutcome::create([
        'title' => 'External No-Show',
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'meeting_at' => now()->subDays(2),
        'attendance_status' => MeetingOutcome::ATTENDANCE_NO_SHOW_EXTERNAL,
        'person_hours' => 0.0,
        'user_owner_id' => $user->id,
    ]);

    $response = $this->withHeaders($headers)->getJson('/crm/api/v2/meetings/performance/report?days=30');

    $response->assertOk()
        ->assertJsonPath('data.totals.held_count', 4)
        ->assertJsonPath('data.totals.no_show_count', 1)
        ->assertJsonPath('data.totals.verified_hit_count', 1)
        ->assertJsonPath('data.totals.false_hit_count', 1)
        ->assertJsonPath('data.metrics.show_rate_pct', 80)
        ->assertJsonPath('data.metrics.verified_hit_rate_pct', 25)
        ->assertJsonPath('data.metrics.false_hit_rate_pct', 50)
        ->assertJsonPath('data.metrics.cost_per_outcome_hours', 3);

    $triggerCodes = collect($response->json('data.hard_triggers'))->pluck('code')->all();
    expect($triggerCodes)->toContain('SUNSET_SERIES')
        ->and($triggerCodes)->toContain('CONSECUTIVE_MISSES')
        ->and($triggerCodes)->toContain('EXTERNAL_FALSE_HIT_SPIKE')
        ->and($triggerCodes)->toContain('RE_LITIGATION');
});
