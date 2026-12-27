<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Task;

class MeetingPerformanceService
{
    public function __construct(
        protected MeetingArtifactNormalizerService $normalizer
    ) {}

    /**
     * Pre-meeting prep: creates or updates a MeetingOutcome with a 1-line success criterion
     * and builds a structured C.L.O.S.E.R. prep dossier from linked Lead/Deal/PreCallBooking context.
     *
     * @param  array<string, mixed>  $data
     */
    public function prepareMeeting(array $data): MeetingOutcome
    {
        $meeting = ! empty($data['meeting_id']) ? Meeting::query()->find($data['meeting_id']) : null;
        $booking = ! empty($data['pre_call_booking_id']) ? PreCallBooking::query()->with('touchpoints')->find($data['pre_call_booking_id']) : null;
        $lead = ! empty($data['lead_id']) ? Lead::query()->with(['person', 'organization'])->find($data['lead_id']) : ($booking?->lead);
        $deal = ! empty($data['deal_id']) ? Deal::query()->find($data['deal_id']) : null;

        $mode = (string) ($data['mode'] ?? MeetingOutcome::MODE_EXTERNAL_REVENUE);
        $meetingAt = ! empty($data['meeting_at'])
            ? Carbon::parse((string) $data['meeting_at'])
            : ($booking?->meeting_at ?? $meeting?->start_at ?? now());

        $title = trim((string) ($data['title'] ?? $booking?->subject ?? $meeting?->name ?? $lead?->title ?? 'Scheduled Meeting'));
        $successCriterion = trim((string) ($data['success_criterion'] ?? ''));

        $prepBrief = $this->buildPrepBrief(
            mode: $mode,
            successCriterion: $successCriterion,
            lead: $lead,
            deal: $deal,
            booking: $booking,
            customContext: isset($data['prospect_context']) ? (string) $data['prospect_context'] : null,
        );

        $attributes = [
            'team_id' => $data['team_id'] ?? $booking?->team_id ?? $lead?->team_id ?? $meeting?->team_id,
            'pre_call_booking_id' => $booking?->id,
            'lead_id' => $lead?->id,
            'deal_id' => $deal?->id,
            'user_owner_id' => $data['user_owner_id'] ?? $booking?->user_owner_id ?? $meeting?->user_owner_id,
            'mode' => $mode,
            'series_key' => $data['series_key'] ?? null,
            'decision_topic_key' => $data['decision_topic_key'] ?? null,
            'title' => $title,
            'meeting_at' => $meetingAt,
            'success_criterion' => $successCriterion !== '' ? $successCriterion : null,
            'prepared_at' => $successCriterion !== '' ? now() : null,
            'prep_brief' => $prepBrief,
            'user_updated_id' => $data['user_id'] ?? null,
        ];

        if ($meeting) {
            return MeetingOutcome::query()->updateOrCreate(
                ['meeting_id' => $meeting->id],
                array_merge($attributes, ['user_created_id' => $data['user_id'] ?? null])
            );
        }

        if ($booking) {
            return MeetingOutcome::query()->updateOrCreate(
                ['pre_call_booking_id' => $booking->id],
                array_merge($attributes, ['user_created_id' => $data['user_id'] ?? null])
            );
        }

        return MeetingOutcome::query()->create(array_merge($attributes, [
            'user_created_id' => $data['user_id'] ?? null,
        ]));
    }

    /**
     * Provider-agnostic post-meeting artifact ingestion (Google Meet Gemini, Fireflies, Fathom, Otter,
     * Granola, Read.ai, Zoom, Teams, Email-Forward, or Manual).
     *
     * @param  array<string, mixed>  $payload
     * @return array{outcome: MeetingOutcome, canonical: array<string, mixed>, diagnostics: array<string, mixed>, tasks_created: int}
     */
    public function ingestArtifact(string $provider, array $payload, ?MeetingOutcome $existing = null): array
    {
        if (! in_array($provider, MeetingOutcome::PROVIDERS, true)) {
            throw ValidationException::withMessages([
                'provider' => ["Unsupported meeting artifact provider [{$provider}]."],
            ]);
        }

        $hostName = trim((string) ($payload['host_name'] ?? $payload['host'] ?? ''));
        $canonical = $this->normalizer->normalize($provider, $payload, $hostName);
        $diagnostics = $this->normalizer->diagnoseSignals($canonical);

        $outcome = $existing;
        if (! $outcome && ! empty($payload['meeting_outcome_id'])) {
            $outcome = MeetingOutcome::query()->find($payload['meeting_outcome_id']);
        }
        if (! $outcome && ! empty($payload['meeting_id'])) {
            $outcome = MeetingOutcome::query()->where('meeting_id', $payload['meeting_id'])->first();
        }
        if (! $outcome && ! empty($canonical['external_doc_id'])) {
            $outcomeQuery = MeetingOutcome::withoutGlobalScopes()
                ->where('source_provider', $provider)
                ->where('external_doc_id', $canonical['external_doc_id']);

            if (array_key_exists('team_id', $payload) && $payload['team_id'] !== null) {
                $outcomeQuery->where('team_id', $payload['team_id']);
            }

            $outcome = $outcomeQuery->first();
        }

        $attendeeCount = (int) ($payload['attendee_count'] ?? max(count($canonical['speakers']), 2));
        $durationMinutes = isset($payload['duration_minutes'])
            ? (float) $payload['duration_minutes']
            : ($canonical['duration_minutes'] !== null ? (float) $canonical['duration_minutes'] : null);

        $attendanceStatus = (string) ($payload['attendance_status']
            ?? ($diagnostics['likely_no_show'] ? MeetingOutcome::ATTENDANCE_NO_SHOW_EXTERNAL : MeetingOutcome::ATTENDANCE_HELD));

        $personHours = ($attendanceStatus === MeetingOutcome::ATTENDANCE_HELD && $durationMinutes !== null)
            ? round(($durationMinutes / 60.0) * $attendeeCount, 2)
            : 0.0;

        $updateData = [
            'team_id' => $payload['team_id'] ?? $outcome?->team_id,
            'meeting_id' => $payload['meeting_id'] ?? $outcome?->meeting_id,
            'pre_call_booking_id' => $payload['pre_call_booking_id'] ?? $outcome?->pre_call_booking_id,
            'lead_id' => $payload['lead_id'] ?? $outcome?->lead_id,
            'deal_id' => $payload['deal_id'] ?? $outcome?->deal_id,
            'user_owner_id' => $payload['user_owner_id'] ?? $outcome?->user_owner_id,
            'mode' => $payload['mode'] ?? $outcome?->mode ?? MeetingOutcome::MODE_EXTERNAL_REVENUE,
            'series_key' => $payload['series_key'] ?? $outcome?->series_key,
            'decision_topic_key' => $payload['decision_topic_key'] ?? $outcome?->decision_topic_key,
            'title' => $outcome?->title ?: ($canonical['title'] ?? 'Imported Meeting'),
            'meeting_at' => $outcome?->meeting_at ?? Carbon::parse($canonical['meeting_at']),
            'duration_minutes' => $durationMinutes,
            'attendee_count' => $attendeeCount,
            'person_hours' => $personHours,
            'attendance_status' => $attendanceStatus,
            'source_provider' => $provider,
            'external_doc_id' => $canonical['external_doc_id'],
            'external_doc_url' => $canonical['external_doc_url'],
            'host_talk_share_pct' => $canonical['host_talk_share_pct'],
            'external_talk_share_pct' => $canonical['external_talk_share_pct'],
            'orphan_action_count' => $canonical['orphan_action_count'],
            'canonical_artifact' => $canonical,
            'closer_score' => $payload['closer_score'] ?? $outcome?->closer_score,
            'closer_breakdown' => $payload['closer_breakdown'] ?? $outcome?->closer_breakdown,
            'user_updated_id' => $payload['user_id'] ?? null,
        ];

        if ($outcome) {
            $outcome->fill($updateData);
            $outcome->save();
        } else {
            $outcome = MeetingOutcome::query()->create(array_merge($updateData, [
                'success_criterion' => $payload['success_criterion'] ?? null,
                'user_created_id' => $payload['user_id'] ?? null,
            ]));
        }

        // Optionally spawn CRM Task records for non-orphan extracted actions
        $tasksCreated = 0;
        if (! empty($payload['create_tasks']) && $attendanceStatus === MeetingOutcome::ATTENDANCE_HELD) {
            foreach ((array) $canonical['extracted_actions'] as $action) {
                if (! empty($action['is_orphan']) || empty($action['text'])) {
                    continue;
                }
                Task::query()->create([
                    'name' => mb_substr('['.$action['owner'].'] '.$action['text'], 0, 255),
                    'description' => $action['text'],
                    'taskable_type' => MeetingOutcome::class,
                    'taskable_id' => $outcome->id,
                    'team_id' => $outcome->team_id,
                    'user_owner_id' => $outcome->user_owner_id,
                    'user_assigned_id' => $outcome->user_owner_id,
                    'due_at' => ! empty($action['due_date']) ? Carbon::parse((string) $action['due_date']) : now()->addDays(7),
                ]);
                $tasksCreated++;
            }
        }

        return [
            'outcome' => $outcome->fresh(),
            'canonical' => $canonical,
            'diagnostics' => $diagnostics,
            'tasks_created' => $tasksCreated,
        ];
    }

    /**
     * Evidence-Gated Close: enforces concrete artifact on HIT and defect code on MISS.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordOutcome(MeetingOutcome $outcome, array $data): MeetingOutcome
    {
        $attendance = (string) ($data['attendance_status'] ?? $outcome->attendance_status);
        if (! in_array($attendance, MeetingOutcome::ATTENDANCE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'attendance_status' => ['Invalid attendance status.'],
            ]);
        }

        $outcomeStatus = isset($data['outcome_status']) ? (string) $data['outcome_status'] : null;
        $artifactType = isset($data['artifact_type']) ? (string) $data['artifact_type'] : null;
        $artifactSummary = isset($data['artifact_summary']) ? trim((string) $data['artifact_summary']) : null;
        $defectCode = isset($data['defect_code']) ? (string) $data['defect_code'] : null;

        if ($attendance === MeetingOutcome::ATTENDANCE_HELD) {
            if (! in_array($outcomeStatus, MeetingOutcome::OUTCOME_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'outcome_status' => ['Held meetings require outcome_status of hit or miss.'],
                ]);
            }

            if ($outcomeStatus === MeetingOutcome::OUTCOME_HIT) {
                if (! in_array($artifactType, MeetingOutcome::ARTIFACT_TYPES, true) || $artifactSummary === null || $artifactSummary === '') {
                    throw ValidationException::withMessages([
                        'artifact_summary' => ['Evidence Gate: cannot record HIT without a valid artifact_type and non-empty artifact_summary.'],
                    ]);
                }
            }

            if ($outcomeStatus === MeetingOutcome::OUTCOME_MISS) {
                if (! in_array($defectCode, MeetingOutcome::DEFECT_CODES, true)) {
                    throw ValidationException::withMessages([
                        'defect_code' => ['MISS requires a valid closed-taxonomy defect_code.'],
                    ]);
                }
            }
        } else {
            $outcomeStatus = null;
            $artifactType = null;
            $artifactSummary = null;
        }

        $outcome->fill([
            'attendance_status' => $attendance,
            'outcome_status' => $outcomeStatus,
            'lag_status' => $outcomeStatus === MeetingOutcome::OUTCOME_HIT ? MeetingOutcome::LAG_PENDING : MeetingOutcome::LAG_NA,
            'artifact_type' => $artifactType,
            'artifact_summary' => $artifactSummary,
            'defect_code' => $defectCode,
            'next_meeting_id' => $data['next_meeting_id'] ?? $outcome->next_meeting_id,
            'deal_id' => $data['deal_id'] ?? $outcome->deal_id,
            'decision_topic_key' => $data['decision_topic_key'] ?? $outcome->decision_topic_key,
            'closer_score' => array_key_exists('closer_score', $data) ? $data['closer_score'] : $outcome->closer_score,
            'closer_breakdown' => array_key_exists('closer_breakdown', $data) ? $data['closer_breakdown'] : $outcome->closer_breakdown,
            'user_updated_id' => $data['user_id'] ?? $outcome->user_updated_id,
        ]);
        $outcome->save();

        return $outcome->fresh();
    }

    /**
     * 7-Day Lag Audit: verify a HIT or flip it to FALSE HIT with a defect code.
     */
    public function auditLag(MeetingOutcome $outcome, string $status, ?string $defectCode = null, ?int $userId = null): MeetingOutcome
    {
        if (! in_array($status, [MeetingOutcome::LAG_VERIFIED, MeetingOutcome::LAG_FALSE_HIT], true)) {
            throw ValidationException::withMessages([
                'status' => ['Lag audit status must be verified or false_hit.'],
            ]);
        }

        if ($outcome->outcome_status !== MeetingOutcome::OUTCOME_HIT) {
            throw ValidationException::withMessages([
                'outcome_status' => ['Only HIT meetings can be lag-audited.'],
            ]);
        }

        if ($status === MeetingOutcome::LAG_FALSE_HIT && ! in_array($defectCode, MeetingOutcome::DEFECT_CODES, true)) {
            throw ValidationException::withMessages([
                'defect_code' => ['Flipping a HIT to false_hit requires a valid defect_code.'],
            ]);
        }

        $outcome->lag_status = $status;
        $outcome->lag_audited_at = now();
        if ($status === MeetingOutcome::LAG_FALSE_HIT) {
            $outcome->defect_code = $defectCode;
            $outcome->false_hit_at = now();
        }
        if ($userId !== null) {
            $outcome->user_updated_id = $userId;
        }
        $outcome->save();

        return $outcome->fresh();
    }

    /**
     * @return Collection<int, MeetingOutcome>
     */
    public function pendingLagAudits(?int $teamId = null, int $minDays = 7): Collection
    {
        $cutoff = now()->subDays($minDays);

        return MeetingOutcome::query()
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->where('outcome_status', MeetingOutcome::OUTCOME_HIT)
            ->where('lag_status', MeetingOutcome::LAG_PENDING)
            ->where('meeting_at', '<=', $cutoff)
            ->orderBy('meeting_at')
            ->get();
    }

    /**
     * Weekly 5-Minute Review Report: scorecards, talk-share correlation, and Hard Trigger alerts.
     *
     * @return array<string, mixed>
     */
    public function weeklyReport(?int $teamId = null, int $days = 30): array
    {
        $since = now()->subDays($days);
        $records = MeetingOutcome::query()
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->where('meeting_at', '>=', $since)
            ->orderBy('meeting_at')
            ->get();

        $held = $records->where('attendance_status', MeetingOutcome::ATTENDANCE_HELD)->values();
        $noShows = $records->whereIn('attendance_status', [
            MeetingOutcome::ATTENDANCE_NO_SHOW_EXTERNAL,
            MeetingOutcome::ATTENDANCE_NO_SHOW_HOST,
        ])->values();

        $showDenom = $held->count() + $noShows->count();
        $showRate = $showDenom > 0 ? round(($held->count() / $showDenom) * 100, 1) : 0.0;

        $hits = $held->where('outcome_status', MeetingOutcome::OUTCOME_HIT)->values();
        $falseHits = $hits->where('lag_status', MeetingOutcome::LAG_FALSE_HIT)->values();
        $verifiedHits = $hits->count() - $falseHits->count();

        $verifiedHitRate = $held->count() > 0 ? round(($verifiedHits / $held->count()) * 100, 1) : 0.0;
        $falseHitRate = $hits->count() > 0 ? round(($falseHits->count() / $hits->count()) * 100, 1) : 0.0;
        $totalPersonHours = round((float) $held->sum('person_hours'), 2);
        $costPerOutcome = $verifiedHits > 0 ? round($totalPersonHours / $verifiedHits, 2) : null;

        $talkSamples = $held->filter(fn (MeetingOutcome $m): bool => $m->host_talk_share_pct !== null);
        $avgHostTalk = $talkSamples->isNotEmpty() ? round((float) $talkSamples->avg('host_talk_share_pct'), 1) : null;

        $triggers = [];

        // 1. Recurring Internal Series Sunset Trigger (<70% over >=3 sessions OR 2 consecutive MISSes)
        $internalSeries = $held
            ->where('mode', MeetingOutcome::MODE_INTERNAL_OPS)
            ->filter(fn (MeetingOutcome $m): bool => ! empty($m->series_key))
            ->groupBy('series_key');

        foreach ($internalSeries as $seriesKey => $items) {
            $count = $items->count();
            $vh = $items->filter(fn (MeetingOutcome $m): bool => $m->outcome_status === MeetingOutcome::OUTCOME_HIT
                && $m->lag_status !== MeetingOutcome::LAG_FALSE_HIT)->count();
            $rate = round(($vh / $count) * 100, 1);

            if ($count >= 3 && $rate < 70.0) {
                $triggers[] = [
                    'code' => 'SUNSET_SERIES',
                    'series_key' => $seriesKey,
                    'message' => "Sunset recurring series `{$seriesKey}`: {$rate}% Verified HIT across {$count} sessions (< 70%).",
                ];
            }

            $lastTwo = $items->slice(-2);
            if ($lastTwo->count() === 2 && $lastTwo->every(fn (MeetingOutcome $m): bool => $m->outcome_status === MeetingOutcome::OUTCOME_MISS)) {
                $triggers[] = [
                    'code' => 'CONSECUTIVE_MISSES',
                    'series_key' => $seriesKey,
                    'message' => "Series `{$seriesKey}` logged 2 consecutive MISSes — redesign or cancel.",
                ];
            }
        }

        // 2. External False HIT Spike (>20%)
        $extHeld = $held->where('mode', MeetingOutcome::MODE_EXTERNAL_REVENUE)->values();
        $extHits = $extHeld->where('outcome_status', MeetingOutcome::OUTCOME_HIT)->values();
        $extFalseHits = $extHits->where('lag_status', MeetingOutcome::LAG_FALSE_HIT)->values();
        if ($extHits->isNotEmpty() && (($extFalseHits->count() / $extHits->count()) * 100) > 20.0) {
            $pct = round(($extFalseHits->count() / $extHits->count()) * 100, 1);
            $triggers[] = [
                'code' => 'EXTERNAL_FALSE_HIT_SPIKE',
                'message' => "External False HIT rate is {$pct}% (> 20%) — audit hollow closes and BAMFAM discipline.",
            ];
        }

        // 3. Low Show Rate (<60% with >=5 scheduled)
        if ($showDenom >= 5 && $showRate < 60.0) {
            $triggers[] = [
                'code' => 'LOW_SHOW_RATE',
                'message' => "Show rate dropped to {$showRate}% (< 60%) — audit PreCallBooking touchpoints.",
            ];
        }

        // 4. Re-Litigation Trigger
        $topicCounts = $held
            ->filter(fn (MeetingOutcome $m): bool => ! empty($m->decision_topic_key))
            ->countBy('decision_topic_key');
        foreach ($topicCounts as $topic => $count) {
            if ($count > 1) {
                $triggers[] = [
                    'code' => 'RE_LITIGATION',
                    'decision_topic_key' => $topic,
                    'message' => "Decision topic `{$topic}` was re-litigated {$count} times.",
                ];
            }
        }

        // Host scorecards
        $hostScorecards = $held->groupBy('user_owner_id')->map(function (Collection $items, $ownerId) {
            $hCount = $items->count();
            $vh = $items->filter(fn (MeetingOutcome $m): bool => $m->outcome_status === MeetingOutcome::OUTCOME_HIT
                && $m->lag_status !== MeetingOutcome::LAG_FALSE_HIT)->count();
            $prepared = $items->filter(fn (MeetingOutcome $m): bool => $m->prepared_at !== null)->count();
            $talkItems = $items->filter(fn (MeetingOutcome $m): bool => $m->host_talk_share_pct !== null);

            return [
                'user_owner_id' => $ownerId === '' ? null : (int) $ownerId,
                'held_count' => $hCount,
                'verified_hit_rate_pct' => $hCount > 0 ? round(($vh / $hCount) * 100, 1) : 0.0,
                'pre_meeting_readiness_pct' => $hCount > 0 ? round(($prepared / $hCount) * 100, 1) : 0.0,
                'avg_host_talk_share_pct' => $talkItems->isNotEmpty() ? round((float) $talkItems->avg('host_talk_share_pct'), 1) : null,
            ];
        })->values()->all();

        $topDefects = $records
            ->filter(fn (MeetingOutcome $m): bool => ! empty($m->defect_code))
            ->countBy('defect_code')
            ->sortDesc()
            ->all();

        return [
            'window_days' => $days,
            'totals' => [
                'scheduled_count' => $records->count(),
                'held_count' => $held->count(),
                'no_show_count' => $noShows->count(),
                'hit_count' => $hits->count(),
                'verified_hit_count' => $verifiedHits,
                'false_hit_count' => $falseHits->count(),
                'total_person_hours' => $totalPersonHours,
                'pending_lag_audits' => $this->pendingLagAudits($teamId)->count(),
            ],
            'metrics' => [
                'show_rate_pct' => $showRate,
                'verified_hit_rate_pct' => $verifiedHitRate,
                'false_hit_rate_pct' => $falseHitRate,
                'cost_per_outcome_hours' => $costPerOutcome,
                'avg_host_talk_share_pct' => $avgHostTalk,
            ],
            'hard_triggers' => $triggers,
            'top_defects' => $topDefects,
            'host_scorecards' => $hostScorecards,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildPrepBrief(
        string $mode,
        string $successCriterion,
        ?Lead $lead,
        ?Deal $deal,
        ?PreCallBooking $booking,
        ?string $customContext
    ): array {
        $context = trim((string) ($customContext ?: $booking?->prospect_context ?: $lead?->description ?: ''));

        $brief = [
            'mode' => $mode,
            'success_criterion' => $successCriterion !== '' ? $successCriterion : 'Define 1-line binary success criterion before call starts.',
            'prospect' => [
                'lead_id' => $lead?->id,
                'lead_title' => $lead?->title,
                'person' => $lead?->person?->name,
                'organization' => $lead?->organization?->name,
                'deal_id' => $deal?->id,
                'deal_title' => $deal?->title,
            ],
            'context' => $context !== '' ? $context : null,
            'pre_call_readiness' => [
                'booking_id' => $booking?->id,
                'booking_status' => $booking?->status,
                'meeting_url' => $booking?->meeting_url,
                'briefing_url' => $booking?->briefing_url,
                'touchpoints_sent' => $booking ? $booking->touchpoints->where('status', 'sent')->count() : 0,
            ],
        ];

        if ($mode === MeetingOutcome::MODE_EXTERNAL_REVENUE) {
            $brief['closer_checklist'] = [
                'target_host_talk_share_max_pct' => 40,
                'blocks' => [
                    'open_ppp' => 'Proof, Promise, Plan + "Sound fair?" in first 20s.',
                    'clarify' => 'Repeat their context/goals back; ask why now?',
                    'label' => 'Define the exact gap between current and desired state.',
                    'overview_zombies' => 'Surface budget, decision-maker authority, and profit-split zombies early.',
                    'sell_vacation' => '3 simple pillars under 2 minutes; state price cleanly and shut up.',
                    'explain_aaa' => 'Run AAA Loop (Acknowledge -> Associate -> Ask) on objections.',
                    'reinforce_bamfam' => 'Lock next calendar invite on the call (BAMFAM) or cleanly disqualify.',
                ],
            ];
        } else {
            $brief['internal_ops_checklist'] = [
                'pre_read_gate' => 'Cancel 2h prior if 3-line async pre-read or success criterion is missing.',
                'close_gate' => 'Last 60s: log 1 Decision or [1 Single Owner + 1 Due Date] action — ban [Unassigned] items.',
            ];
        }

        return $brief;
    }
}
