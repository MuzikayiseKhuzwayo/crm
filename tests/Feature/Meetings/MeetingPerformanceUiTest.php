<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Meetings\MeetingPerformanceIndex;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function makeMeetingUiActor(int $teamId = 1, string $name = 'Muzikayise Khuzwayo'): User
{
    return User::create([
        'name' => $name,
        'email' => 'mp-ui-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
        'current_team_id' => $teamId,
        'team_ids' => json_encode([$teamId]),
    ]);
}

test('MeetingPerformanceIndex renders KPI strip, >55% host talk flag, and live hard trigger alert banners', function () {
    config()->set('laravel-crm.teams', true);
    $user = makeMeetingUiActor(1);
    Gate::before(fn () => true);
    $this->actingAs($user);

    // 3 internal_ops sessions in weekly-ops with 2 consecutive misses + <70% verified HIT => SUNSET_SERIES + CONSECUTIVE_MISSES + RE_LITIGATION
    MeetingOutcome::create([
        'team_id' => 1,
        'mode' => MeetingOutcome::MODE_INTERNAL_OPS,
        'series_key' => 'weekly-ops',
        'decision_topic_key' => 'pricing-v2',
        'title' => 'Weekly Ops #1',
        'meeting_at' => now()->subDays(12),
        'duration_minutes' => 60,
        'attendee_count' => 2,
        'person_hours' => 2.0,
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_VERIFIED,
        'artifact_type' => MeetingOutcome::ARTIFACT_DECISION,
        'artifact_summary' => 'Approved Q1 roadmap',
        'host_talk_share_pct' => 62.0,
        'external_talk_share_pct' => 38.0,
    ]);

    MeetingOutcome::create([
        'team_id' => 1,
        'mode' => MeetingOutcome::MODE_INTERNAL_OPS,
        'series_key' => 'weekly-ops',
        'decision_topic_key' => 'pricing-v2',
        'title' => 'Weekly Ops #2',
        'meeting_at' => now()->subDays(5),
        'duration_minutes' => 30,
        'attendee_count' => 2,
        'person_hours' => 1.0,
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_MISS,
        'defect_code' => MeetingOutcome::DEFECT_STATUS_THEATER,
        'host_talk_share_pct' => 68.0,
        'external_talk_share_pct' => 32.0,
    ]);

    MeetingOutcome::create([
        'team_id' => 1,
        'mode' => MeetingOutcome::MODE_INTERNAL_OPS,
        'series_key' => 'weekly-ops',
        'title' => 'Weekly Ops #3',
        'meeting_at' => now()->subDays(2),
        'duration_minutes' => 30,
        'attendee_count' => 2,
        'person_hours' => 1.0,
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_MISS,
        'defect_code' => MeetingOutcome::DEFECT_ZOMBIE_RECURRING,
        'host_talk_share_pct' => 70.0,
        'external_talk_share_pct' => 30.0,
    ]);

    // External revenue False HIT (>20% => EXTERNAL_FALSE_HIT_SPIKE)
    MeetingOutcome::create([
        'team_id' => 1,
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'title' => 'Acme Discovery Call',
        'meeting_at' => now()->subDays(10),
        'duration_minutes' => 30,
        'attendee_count' => 2,
        'person_hours' => 1.0,
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_FALSE_HIT,
        'artifact_type' => MeetingOutcome::ARTIFACT_NEXT_MEETING,
        'artifact_summary' => 'Verbal next step',
        'defect_code' => MeetingOutcome::DEFECT_HOLLOW_CLOSE,
        'host_talk_share_pct' => 60.0,
        'external_talk_share_pct' => 40.0,
    ]);

    // 4 no-shows so 4 held / 8 total = 50% < 60% => LOW_SHOW_RATE
    for ($i = 1; $i <= 4; $i++) {
        MeetingOutcome::create([
            'team_id' => 1,
            'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
            'title' => "No-Show #{$i}",
            'meeting_at' => now()->subDays($i),
            'attendance_status' => MeetingOutcome::ATTENDANCE_NO_SHOW_EXTERNAL,
        ]);
    }

    Livewire::test(MeetingPerformanceIndex::class)
        ->assertStatus(200)
        ->assertSee('Meetings & Performance')
        ->assertSee('50.0%')
        ->assertSee('> 55% Alert')
        ->assertSee('SUNSET_SERIES')
        ->assertSee('CONSECUTIVE_MISSES')
        ->assertSee('EXTERNAL_FALSE_HIT_SPIKE')
        ->assertSee('LOW_SHOW_RATE')
        ->assertSee('RE_LITIGATION');
});

test('MeetingPerformanceIndex supports 1-click lag verification and Flip to False HIT with defect validation', function () {
    config()->set('laravel-crm.teams', true);
    $user = makeMeetingUiActor(1);
    Gate::before(fn () => true);
    $this->actingAs($user);

    $auditVerify = MeetingOutcome::create([
        'team_id' => 1,
        'title' => 'Verified Enterprise Close',
        'meeting_at' => now()->subDays(9),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_PENDING,
        'artifact_type' => MeetingOutcome::ARTIFACT_DEAL_STAGE,
        'artifact_summary' => 'Contract signed in DocuSign',
    ]);

    $auditFlip = MeetingOutcome::create([
        'team_id' => 1,
        'title' => 'Stalled Discovery Call',
        'meeting_at' => now()->subDays(11),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_PENDING,
        'artifact_type' => MeetingOutcome::ARTIFACT_NEXT_MEETING,
        'artifact_summary' => 'Prospect said they would email dates',
    ]);

    $component = Livewire::test(MeetingPerformanceIndex::class)
        ->assertSee('Verified Enterprise Close')
        ->assertSee('Stalled Discovery Call')
        ->call('verifyLag', $auditVerify->id);

    expect($auditVerify->fresh()->lag_status)->toBe(MeetingOutcome::LAG_VERIFIED)
        ->and($auditVerify->fresh()->lag_audited_at)->not->toBeNull();

    // Attempting flip without defect code triggers validation error
    $component
        ->call('flipToFalseHit', $auditFlip->id)
        ->assertHasErrors(["auditDefectCodes.{$auditFlip->id}"]);

    expect($auditFlip->fresh()->lag_status)->toBe(MeetingOutcome::LAG_PENDING);

    // Selecting defect code flips cleanly to false_hit
    $component
        ->set("auditDefectCodes.{$auditFlip->id}", MeetingOutcome::DEFECT_HOLLOW_CLOSE)
        ->call('flipToFalseHit', $auditFlip->id)
        ->assertHasNoErrors();

    expect($auditFlip->fresh()->lag_status)->toBe(MeetingOutcome::LAG_FALSE_HIT)
        ->and($auditFlip->fresh()->defect_code)->toBe(MeetingOutcome::DEFECT_HOLLOW_CLOSE);
});

test('MeetingPerformanceIndex generates and updates C.L.O.S.E.R. prep briefs for armed PreCallBookings and upcoming Meetings', function () {
    config()->set('laravel-crm.teams', true);
    $user = makeMeetingUiActor(1);
    Gate::before(fn () => true);
    $this->actingAs($user);

    $org = Organization::create(['team_id' => 1, 'name' => 'Numida', 'user_owner_id' => $user->id]);
    $person = Person::create(['team_id' => 1, 'first_name' => 'Lakshaya', 'last_name' => 'Soin', 'organization_id' => $org->id, 'user_owner_id' => $user->id]);
    $lead = Lead::create(['team_id' => 1, 'title' => 'Numida Pilot', 'person_id' => $person->id, 'organization_id' => $org->id, 'user_owner_id' => $user->id]);

    $booking = PreCallBooking::create([
        'team_id' => 1,
        'lead_id' => $lead->id,
        'person_id' => $person->id,
        'attendee_emails' => ['lakshaya@numida.com'],
        'meeting_at' => now()->addDays(2),
        'meeting_url' => 'https://meet.google.com/num-ida-123',
        'prospect_context' => 'Evaluating agentic outbound across East Africa.',
        'subject' => 'Numida Discovery Call',
        'status' => PreCallBooking::STATUS_ARMED,
        'user_owner_id' => $user->id,
    ]);

    $meeting = Meeting::create([
        'team_id' => 1,
        'name' => 'Internal Architecture Review',
        'start_at' => now()->addDays(3),
        'finish_at' => now()->addDays(3)->addMinutes(45),
        'user_owner_id' => $user->id,
    ]);

    Livewire::test(MeetingPerformanceIndex::class)
        ->call('setTab', 'upcoming')
        ->assertSee('Numida Discovery Call')
        ->assertSee('Internal Architecture Review')
        ->call('openPrepDrawer', 'booking', $booking->id)
        ->assertSet('showPrepDrawer', true)
        ->assertSee('7-Block C.L.O.S.E.R. Checklist')
        ->assertSee('40%')
        ->assertSee('Numida')
        ->set('prepSuccessCriterion', 'Lock pilot scope and January kickoff date')
        ->set('prepSeriesKey', 'numida-pilot')
        ->call('savePrepBrief')
        ->assertHasNoErrors()
        ->assertSee('Lock pilot scope and January kickoff date');

    // Confirm idempotent upsert (only 1 MeetingOutcome for this PreCallBooking)
    $outcomes = MeetingOutcome::query()->where('pre_call_booking_id', $booking->id)->get();
    expect($outcomes)->toHaveCount(1)
        ->and($outcomes->first()->success_criterion)->toBe('Lock pilot scope and January kickoff date')
        ->and($outcomes->first()->prepared_at)->not->toBeNull();
});

test('MeetingPerformanceIndex filters call history, enforces Evidence Gate, highlights orphan actions, and imports transcripts', function () {
    config()->set('laravel-crm.teams', true);
    $user = makeMeetingUiActor(1, 'Muzikayise Khuzwayo');
    Gate::before(fn () => true);
    $this->actingAs($user);

    $externalOutcome = MeetingOutcome::create([
        'team_id' => 1,
        'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
        'series_key' => 'enterprise-discovery',
        'title' => 'Yonatech Partnership Sync',
        'meeting_at' => now()->subDay(),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'host_talk_share_pct' => 42.5,
        'external_talk_share_pct' => 57.5,
        'orphan_action_count' => 1,
        'canonical_artifact' => [
            'summary' => 'Aligned on six-figure automation partnership.',
            'extracted_decisions' => ['Form strategic partnership for six-figure deals'],
            'extracted_actions' => [
                ['owner' => 'Yonatech', 'text' => 'Send client docs tonight', 'is_orphan' => false],
                ['owner' => 'Unassigned', 'text' => 'Schedule Tuesday kickoff with Keon', 'is_orphan' => true],
            ],
            'speakers' => [
                ['name' => 'Muzikayise Khuzwayo', 'word_share_pct' => 42.5, 'is_host' => true],
                ['name' => 'Yonatech', 'word_share_pct' => 57.5, 'is_host' => false],
            ],
        ],
    ]);

    MeetingOutcome::create([
        'team_id' => 1,
        'mode' => MeetingOutcome::MODE_INTERNAL_OPS,
        'series_key' => 'weekly-ops',
        'title' => 'Weekly Engineering Ops',
        'meeting_at' => now()->subDays(2),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
    ]);

    $component = Livewire::test(MeetingPerformanceIndex::class)
        ->call('setTab', 'history')
        ->assertSee('Yonatech Partnership Sync')
        ->assertSee('Weekly Engineering Ops')
        ->set('modeFilter', MeetingOutcome::MODE_INTERNAL_OPS)
        ->assertSee('Weekly Engineering Ops')
        ->assertDontSee('Yonatech Partnership Sync')
        ->set('modeFilter', '')
        ->set('seriesFilter', 'enterprise-discovery')
        ->assertSee('Yonatech Partnership Sync')
        ->assertDontSee('Weekly Engineering Ops')
        ->call('openDrillDown', $externalOutcome->id)
        ->assertSet('showDrillDownDrawer', true)
        ->assertSee('Form strategic partnership for six-figure deals')
        ->assertSee('[Unassigned]')
        ->assertSee('Schedule Tuesday kickoff with Keon');

    // Evidence Gate: HIT without artifact_summary must fail
    $component
        ->call('openCloseModal', $externalOutcome->id)
        ->set('closeAttendanceStatus', MeetingOutcome::ATTENDANCE_HELD)
        ->set('closeOutcomeStatus', MeetingOutcome::OUTCOME_HIT)
        ->set('closeArtifactType', MeetingOutcome::ARTIFACT_DECISION)
        ->set('closeArtifactSummary', '')
        ->call('submitCloseOutcome')
        ->assertHasErrors(['closeArtifactSummary']);

    expect($externalOutcome->fresh()->outcome_status)->toBeNull();

    // Evidence Gate: MISS without defect_code must fail
    $component
        ->set('closeOutcomeStatus', MeetingOutcome::OUTCOME_MISS)
        ->set('closeDefectCode', '')
        ->call('submitCloseOutcome')
        ->assertHasErrors(['closeDefectCode']);

    // Valid HIT passes Evidence Gate
    $component
        ->set('closeOutcomeStatus', MeetingOutcome::OUTCOME_HIT)
        ->set('closeArtifactType', MeetingOutcome::ARTIFACT_DECISION)
        ->set('closeArtifactSummary', 'Signed partnership MOU and booked Tuesday kickoff')
        ->call('submitCloseOutcome')
        ->assertHasNoErrors()
        ->assertSet('showCloseModal', false);

    expect($externalOutcome->fresh()->outcome_status)->toBe(MeetingOutcome::OUTCOME_HIT)
        ->and($externalOutcome->fresh()->lag_status)->toBe(MeetingOutcome::LAG_PENDING);

    // Manual Paste / Import Transcript modal (Fireflies)
    $transcript = "00:01 Muzikayise Khuzwayo: Welcome everyone, what is your primary bottleneck?\n00:05 Client Lead: We lose four hours every day manually reconciling dispatch logs and invoices across three depots.";

    $component
        ->call('openImportModal')
        ->set('importProvider', MeetingOutcome::PROVIDER_FIREFLIES)
        ->set('importTitle', 'Depot Automation Discovery')
        ->set('importHostName', 'Muzikayise Khuzwayo')
        ->set('importMode', MeetingOutcome::MODE_EXTERNAL_REVENUE)
        ->set('importRawTranscript', $transcript)
        ->call('submitImportTranscript')
        ->assertHasNoErrors()
        ->assertSet('showImportModal', false)
        ->assertSet('showDrillDownDrawer', true);

    expect(MeetingOutcome::query()->where('title', 'Depot Automation Discovery')->where('source_provider', 'fireflies')->exists())->toBeTrue();
});

test('MeetingPerformanceIndex enforces strict BelongsToTeams multi-tenant isolation across queries and mutations', function () {
    config()->set('laravel-crm.teams', true);
    $team1User = makeMeetingUiActor(1, 'Team One Host');
    Gate::before(fn () => true);

    $team1Outcome = MeetingOutcome::create([
        'team_id' => 1,
        'title' => 'Team 1 Pending Audit',
        'meeting_at' => now()->subDays(9),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_PENDING,
        'artifact_type' => MeetingOutcome::ARTIFACT_DECISION,
        'artifact_summary' => 'Team 1 artifact',
    ]);

    $team2Outcome = MeetingOutcome::create([
        'team_id' => 2,
        'title' => 'Team 2 Secret Audit',
        'meeting_at' => now()->subDays(9),
        'attendance_status' => MeetingOutcome::ATTENDANCE_HELD,
        'outcome_status' => MeetingOutcome::OUTCOME_HIT,
        'lag_status' => MeetingOutcome::LAG_PENDING,
        'artifact_type' => MeetingOutcome::ARTIFACT_DECISION,
        'artifact_summary' => 'Team 2 confidential artifact',
    ]);

    $team2Lead = Lead::create([
        'team_id' => 2,
        'title' => 'Team 2 Secret Lead',
    ]);

    PreCallBooking::create([
        'team_id' => 2,
        'lead_id' => $team2Lead->id,
        'attendee_emails' => ['secret@team2.example'],
        'meeting_at' => now()->addDays(2),
        'meeting_url' => 'https://meet.google.com/team2-secret',
        'subject' => 'Team 2 Confidential Booking',
        'status' => PreCallBooking::STATUS_ARMED,
    ]);

    $this->actingAs($team1User);

    $this->get(route('laravel-crm.meetings.performance'))
        ->assertOk()
        ->assertSee('Meetings & Performance')
        ->assertSee('Team 1 Pending Audit')
        ->assertDontSee('Team 2 Secret Audit');

    Livewire::test(MeetingPerformanceIndex::class)
        ->assertSee('Team 1 Pending Audit')
        ->assertDontSee('Team 2 Secret Audit')
        ->call('setTab', 'upcoming')
        ->assertDontSee('Team 2 Confidential Booking')
        ->call('setTab', 'history')
        ->assertSee('Team 1 Pending Audit')
        ->assertDontSee('Team 2 Secret Audit');

    // Cross-team mutation must fail closed with ModelNotFoundException
    expect(fn () => Livewire::test(MeetingPerformanceIndex::class)->call('verifyLag', $team2Outcome->id))
        ->toThrow(ModelNotFoundException::class);

    expect($team2Outcome->fresh()->lag_status)->toBe(MeetingOutcome::LAG_PENDING)
        ->and($team1Outcome->fresh()->lag_status)->toBe(MeetingOutcome::LAG_PENDING);
});
