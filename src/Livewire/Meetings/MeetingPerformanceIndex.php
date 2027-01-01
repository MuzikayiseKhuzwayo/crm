<?php

namespace VentureDrake\LaravelCrm\Livewire\Meetings;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Services\MeetingLinkingService;
use VentureDrake\LaravelCrm\Services\MeetingPerformanceService;

class MeetingPerformanceIndex extends Component
{
    use AuthorizesRequests;
    use Toast;

    public const IMPORT_PROVIDERS = [
        MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI => 'Google Meet (Gemini Notes)',
        MeetingOutcome::PROVIDER_FIREFLIES => 'Fireflies.ai',
        MeetingOutcome::PROVIDER_FATHOM => 'Fathom',
        MeetingOutcome::PROVIDER_MANUAL => 'Manual Transcript / Notes',
    ];

    public const DEFECT_LABELS = [
        MeetingOutcome::DEFECT_STATUS_THEATER => 'Status Theater (no decision needed)',
        MeetingOutcome::DEFECT_MISSING_DECISION_MAKER => 'Missing Decision Maker',
        MeetingOutcome::DEFECT_UNPREPARED_SCOPE => 'Unprepared Scope / Missing Pre-Read',
        MeetingOutcome::DEFECT_ORPHAN_ACTION => 'Orphan Action ([Unassigned] owner)',
        MeetingOutcome::DEFECT_HOLLOW_CLOSE => 'Hollow Close (no BAMFAM / stalled)',
        MeetingOutcome::DEFECT_RE_LITIGATED => 'Re-Litigated Decision',
        MeetingOutcome::DEFECT_ZOMBIE_RECURRING => 'Zombie Recurring Series',
    ];

    public const ARTIFACT_LABELS = [
        MeetingOutcome::ARTIFACT_DECISION => 'Decision Logged',
        MeetingOutcome::ARTIFACT_TASK => 'Owned Action / Task',
        MeetingOutcome::ARTIFACT_DEAL_STAGE => 'Deal Stage Advanced',
        MeetingOutcome::ARTIFACT_NEXT_MEETING => 'Next Meeting Locked (BAMFAM)',
        MeetingOutcome::ARTIFACT_DISQUALIFIED => 'Cleanly Disqualified',
    ];

    public string $activeTab = 'audits';

    public int $windowDays = 30;

    public string $modeFilter = '';

    public string $seriesFilter = '';

    public string $search = '';

    /**
     * @var array<int, string>
     */
    public array $auditDefectCodes = [];

    // Prep Drawer state
    public bool $showPrepDrawer = false;

    public ?int $prepOutcomeId = null;

    public ?int $prepMeetingId = null;

    public ?int $prepBookingId = null;

    public ?int $prepLeadId = null;

    public string $prepTitle = '';

    public string $prepMeetingAt = '';

    public string $prepMode = MeetingOutcome::MODE_EXTERNAL_REVENUE;

    public string $prepSeriesKey = '';

    public string $prepSuccessCriterion = '';

    public string $prepProspectContext = '';

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $prepBrief = null;

    // Drill-Down Slide-Over state
    public bool $showDrillDownDrawer = false;

    public ?int $selectedOutcomeId = null;

    public bool $showDrillDownLinkPicker = false;

    public string $drillDownLinkSearch = '';

    // Evidence-Gated Close Modal state
    public bool $showCloseModal = false;

    public ?int $closeOutcomeId = null;

    public string $closeAttendanceStatus = MeetingOutcome::ATTENDANCE_HELD;

    public string $closeOutcomeStatus = MeetingOutcome::OUTCOME_HIT;

    public string $closeArtifactType = MeetingOutcome::ARTIFACT_DECISION;

    public string $closeArtifactSummary = '';

    public string $closeDefectCode = '';

    public string $closeDecisionTopicKey = '';

    // Manual Paste / Import Transcript Modal state
    public bool $showImportModal = false;

    public ?int $importOutcomeId = null;

    public string $importProvider = MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI;

    public string $importTitle = '';

    public string $importHostName = '';

    public string $importMode = MeetingOutcome::MODE_EXTERNAL_REVENUE;

    public string $importSeriesKey = '';

    public string $importRawTranscript = '';

    public bool $importCreateTasks = false;

    public function mount(): void
    {
        $this->importHostName = (string) (auth()->user()?->name ?? '');
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['audits', 'upcoming', 'history'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function verifyLag(int $outcomeId, MeetingPerformanceService $service): void
    {
        $this->authorize('create', Meeting::class);
        $outcome = $this->findTeamOutcomeOrFail($outcomeId);

        $service->auditLag($outcome, MeetingOutcome::LAG_VERIFIED, null, auth()->id());

        unset($this->auditDefectCodes[$outcomeId]);
        $this->success('7-day lag audit verified.');
    }

    public function flipToFalseHit(int $outcomeId, MeetingPerformanceService $service): void
    {
        $this->authorize('create', Meeting::class);
        $this->resetValidation("auditDefectCodes.{$outcomeId}");
        $outcome = $this->findTeamOutcomeOrFail($outcomeId);
        $defectCode = trim((string) ($this->auditDefectCodes[$outcomeId] ?? ''));

        if (! in_array($defectCode, MeetingOutcome::DEFECT_CODES, true)) {
            $this->addError("auditDefectCodes.{$outcomeId}", 'Select a defect code before flipping to False HIT.');

            return;
        }

        $service->auditLag($outcome, MeetingOutcome::LAG_FALSE_HIT, $defectCode, auth()->id());

        unset($this->auditDefectCodes[$outcomeId]);
        $this->warning('Outcome flipped to False HIT and defect logged.');
    }

    public function openPrepDrawer(string $sourceKind, int $sourceId, MeetingPerformanceService $service): void
    {
        $this->authorize('create', Meeting::class);
        $this->resetValidation();
        $teamId = $this->resolveTeamId();

        if ($sourceKind === 'booking') {
            $booking = PreCallBooking::query()
                ->with(['lead.person', 'lead.organization', 'touchpoints'])
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->findOrFail($sourceId);

            $existing = MeetingOutcome::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->where('pre_call_booking_id', $booking->id)
                ->first();

            $outcome = $existing ?: $service->prepareMeeting([
                'team_id' => $teamId ?? $booking->team_id,
                'pre_call_booking_id' => $booking->id,
                'lead_id' => $booking->lead_id,
                'user_owner_id' => $booking->user_owner_id ?? auth()->id(),
                'user_id' => auth()->id(),
                'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
                'title' => $booking->subject ?: ($booking->lead?->title ?: 'Booked Call'),
                'meeting_at' => $booking->meeting_at?->toIso8601String(),
                'prospect_context' => $booking->prospect_context,
            ]);

            $this->hydratePrepDrawer($outcome);
            $this->showPrepDrawer = true;

            return;
        }

        $meeting = Meeting::query()
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->findOrFail($sourceId);

        $existing = MeetingOutcome::query()
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->where('meeting_id', $meeting->id)
            ->first();

        $outcome = $existing ?: $service->prepareMeeting([
            'team_id' => $teamId ?? $meeting->team_id,
            'meeting_id' => $meeting->id,
            'lead_id' => $meeting->meetingable_type === Lead::class ? $meeting->meetingable_id : null,
            'user_owner_id' => $meeting->user_owner_id ?? auth()->id(),
            'user_id' => auth()->id(),
            'mode' => MeetingOutcome::MODE_EXTERNAL_REVENUE,
            'title' => $meeting->name ?: 'Scheduled Meeting',
            'meeting_at' => $meeting->start_at?->toIso8601String(),
            'prospect_context' => $meeting->description,
        ]);

        $this->hydratePrepDrawer($outcome);
        $this->showPrepDrawer = true;
    }

    public function savePrepBrief(MeetingPerformanceService $service): void
    {
        $this->authorize('create', Meeting::class);
        $this->validate([
            'prepTitle' => ['required', 'string', 'max:255'],
            'prepMode' => ['required', 'in:'.implode(',', MeetingOutcome::MODES)],
            'prepSuccessCriterion' => ['required', 'string', 'min:5', 'max:500'],
            'prepSeriesKey' => ['nullable', 'string', 'max:120'],
            'prepProspectContext' => ['nullable', 'string', 'max:4000'],
        ]);

        $teamId = $this->resolveTeamId();

        $outcome = $service->prepareMeeting([
            'team_id' => $teamId,
            'meeting_id' => $this->prepMeetingId,
            'pre_call_booking_id' => $this->prepBookingId,
            'lead_id' => $this->prepLeadId,
            'user_owner_id' => auth()->id(),
            'user_id' => auth()->id(),
            'mode' => $this->prepMode,
            'series_key' => trim($this->prepSeriesKey) !== '' ? trim($this->prepSeriesKey) : null,
            'title' => trim($this->prepTitle),
            'meeting_at' => $this->prepMeetingAt !== '' ? $this->prepMeetingAt : null,
            'success_criterion' => trim($this->prepSuccessCriterion),
            'prospect_context' => trim($this->prepProspectContext) !== '' ? trim($this->prepProspectContext) : null,
        ]);

        $this->hydratePrepDrawer($outcome);
        $this->success('C.L.O.S.E.R. prep brief saved.');
    }

    public function closePrepDrawer(): void
    {
        $this->showPrepDrawer = false;
    }

    public function openDrillDown(int $outcomeId): void
    {
        $outcome = $this->findTeamOutcomeOrFail($outcomeId);
        $this->selectedOutcomeId = $outcome->id;
        $this->showDrillDownLinkPicker = false;
        $this->drillDownLinkSearch = '';
        $this->showDrillDownDrawer = true;
    }

    public function closeDrillDown(): void
    {
        $this->showDrillDownDrawer = false;
        $this->showDrillDownLinkPicker = false;
        $this->drillDownLinkSearch = '';
        $this->selectedOutcomeId = null;
    }

    public function openDrillDownLinkPicker(): void
    {
        if (! $this->selectedOutcomeId) {
            return;
        }

        $outcome = $this->findTeamOutcomeOrFail($this->selectedOutcomeId);
        if ($outcome->meeting) {
            $this->authorize('update', $outcome->meeting);
        } else {
            $this->authorize('create', Meeting::class);
        }

        $this->drillDownLinkSearch = '';
        $this->showDrillDownLinkPicker = true;
    }

    public function cancelDrillDownLinkPicker(): void
    {
        $this->showDrillDownLinkPicker = false;
        $this->drillDownLinkSearch = '';
    }

    public function linkSelectedOutcome(string $targetType, int $targetId, MeetingLinkingService $linking): void
    {
        if (! $this->selectedOutcomeId) {
            return;
        }

        $outcome = $this->findTeamOutcomeOrFail($this->selectedOutcomeId);
        $teamId = $this->resolveTeamId();

        if ($outcome->meeting) {
            $this->authorize('update', $outcome->meeting);
            $updated = $linking->linkMeeting($outcome->meeting, $targetType, $targetId, auth()->id());
            $summary = $linking->resolveLinkSummary($updated->meetingable);
            $this->showDrillDownLinkPicker = false;
            $this->drillDownLinkSearch = '';
            $this->success('Meeting linked to '.($summary['label'] ?? 'CRM record').'.');

            return;
        }

        $this->authorize('create', Meeting::class);
        $resolvedLeadId = null;
        $label = 'CRM record';

        if ($targetType === MeetingLinkingService::TYPE_LEAD) {
            $lead = Lead::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->findOrFail($targetId);
            $resolvedLeadId = (int) $lead->id;
            $label = 'Lead: '.($lead->title ?: '#'.$lead->id);
        } else {
            $person = Person::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->findOrFail($targetId);
            $lead = Lead::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->where('person_id', $person->id)
                ->orderByDesc('updated_at')
                ->first();
            $resolvedLeadId = $lead ? (int) $lead->id : null;
            $label = $lead
                ? 'Lead: '.($lead->title ?: '#'.$lead->id)
                : 'Contact: '.($person->name ?: '#'.$person->id);
        }

        $outcome->forceFill(['lead_id' => $resolvedLeadId])->save();
        $this->showDrillDownLinkPicker = false;
        $this->drillDownLinkSearch = '';
        $this->success('Meeting outcome linked to '.$label.'.');
    }

    public function unlinkSelectedOutcome(MeetingLinkingService $linking): void
    {
        if (! $this->selectedOutcomeId) {
            return;
        }

        $outcome = $this->findTeamOutcomeOrFail($this->selectedOutcomeId);

        if ($outcome->meeting) {
            $this->authorize('update', $outcome->meeting);
            $linking->unlinkMeeting($outcome->meeting, auth()->id());
        } else {
            $this->authorize('create', Meeting::class);
            $outcome->forceFill(['lead_id' => null])->save();
        }

        $this->showDrillDownLinkPicker = false;
        $this->drillDownLinkSearch = '';
        $this->info('Meeting unlinked from CRM record.');
    }

    public function openCloseModal(int $outcomeId): void
    {
        $this->resetValidation();
        $outcome = $this->findTeamOutcomeOrFail($outcomeId);

        $this->closeOutcomeId = $outcome->id;
        $this->closeAttendanceStatus = $outcome->attendance_status ?: MeetingOutcome::ATTENDANCE_HELD;
        $this->closeOutcomeStatus = $outcome->outcome_status ?: MeetingOutcome::OUTCOME_HIT;
        $this->closeArtifactType = $outcome->artifact_type ?: MeetingOutcome::ARTIFACT_DECISION;
        $this->closeArtifactSummary = (string) ($outcome->artifact_summary ?? '');
        $this->closeDefectCode = (string) ($outcome->defect_code ?? '');
        $this->closeDecisionTopicKey = (string) ($outcome->decision_topic_key ?? '');
        $this->showCloseModal = true;
    }

    public function submitCloseOutcome(MeetingPerformanceService $service): void
    {
        $this->authorize('create', Meeting::class);
        $this->resetValidation();

        if (! $this->closeOutcomeId) {
            return;
        }

        $outcome = $this->findTeamOutcomeOrFail($this->closeOutcomeId);

        try {
            $service->recordOutcome($outcome, [
                'attendance_status' => $this->closeAttendanceStatus,
                'outcome_status' => $this->closeAttendanceStatus === MeetingOutcome::ATTENDANCE_HELD ? $this->closeOutcomeStatus : null,
                'artifact_type' => $this->closeOutcomeStatus === MeetingOutcome::OUTCOME_HIT ? $this->closeArtifactType : null,
                'artifact_summary' => $this->closeOutcomeStatus === MeetingOutcome::OUTCOME_HIT ? $this->closeArtifactSummary : null,
                'defect_code' => $this->closeOutcomeStatus === MeetingOutcome::OUTCOME_MISS ? $this->closeDefectCode : null,
                'decision_topic_key' => trim($this->closeDecisionTopicKey) !== '' ? trim($this->closeDecisionTopicKey) : null,
                'user_id' => auth()->id(),
            ]);
        } catch (ValidationException $e) {
            $fieldMap = [
                'attendance_status' => 'closeAttendanceStatus',
                'outcome_status' => 'closeOutcomeStatus',
                'artifact_type' => 'closeArtifactType',
                'artifact_summary' => 'closeArtifactSummary',
                'defect_code' => 'closeDefectCode',
            ];

            foreach ($e->errors() as $key => $messages) {
                $target = $fieldMap[$key] ?? $key;
                foreach ($messages as $message) {
                    $this->addError($target, $message);
                }
            }

            return;
        }

        $this->showCloseModal = false;
        $this->success('Meeting outcome recorded.');
    }

    public function openImportModal(?int $outcomeId = null): void
    {
        $this->resetValidation();
        $this->importOutcomeId = null;
        $this->importProvider = MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI;
        $this->importTitle = '';
        $this->importHostName = (string) (auth()->user()?->name ?? '');
        $this->importMode = MeetingOutcome::MODE_EXTERNAL_REVENUE;
        $this->importSeriesKey = '';
        $this->importRawTranscript = '';
        $this->importCreateTasks = false;

        if ($outcomeId !== null) {
            $outcome = $this->findTeamOutcomeOrFail($outcomeId);
            $this->importOutcomeId = $outcome->id;
            $this->importTitle = (string) ($outcome->title ?? '');
            $this->importMode = $outcome->mode ?: MeetingOutcome::MODE_EXTERNAL_REVENUE;
            $this->importSeriesKey = (string) ($outcome->series_key ?? '');
        }

        $this->showImportModal = true;
    }

    public function submitImportTranscript(MeetingPerformanceService $service): void
    {
        $this->authorize('create', Meeting::class);
        $this->validate([
            'importProvider' => ['required', 'in:'.implode(',', array_keys(self::IMPORT_PROVIDERS))],
            'importMode' => ['required', 'in:'.implode(',', MeetingOutcome::MODES)],
            'importRawTranscript' => ['required', 'string', 'min:10'],
            'importTitle' => ['nullable', 'string', 'max:255'],
            'importHostName' => ['nullable', 'string', 'max:120'],
            'importSeriesKey' => ['nullable', 'string', 'max:120'],
        ]);

        $teamId = $this->resolveTeamId();
        $existing = $this->importOutcomeId ? $this->findTeamOutcomeOrFail($this->importOutcomeId) : null;

        $payload = [
            'team_id' => $teamId,
            'user_owner_id' => auth()->id(),
            'user_id' => auth()->id(),
            'mode' => $this->importMode,
            'series_key' => trim($this->importSeriesKey) !== '' ? trim($this->importSeriesKey) : null,
            'title' => trim($this->importTitle) !== '' ? trim($this->importTitle) : null,
            'host_name' => trim($this->importHostName),
            'create_tasks' => $this->importCreateTasks,
        ];

        if ($this->importProvider === MeetingOutcome::PROVIDER_GOOGLE_MEET_GEMINI) {
            $payload['raw_markdown'] = $this->importRawTranscript;
        } else {
            $payload['raw_transcript'] = $this->importRawTranscript;
        }

        $result = $service->ingestArtifact($this->importProvider, $payload, $existing);

        $this->showImportModal = false;
        $this->activeTab = 'history';
        $this->selectedOutcomeId = $result['outcome']->id;
        $this->showDrillDownDrawer = true;

        $this->success('Transcript imported and analyzed.');
    }

    protected function hydratePrepDrawer(MeetingOutcome $outcome): void
    {
        $this->prepOutcomeId = $outcome->id;
        $this->prepMeetingId = $outcome->meeting_id;
        $this->prepBookingId = $outcome->pre_call_booking_id;
        $this->prepLeadId = $outcome->lead_id;
        $this->prepTitle = (string) ($outcome->title ?? '');
        $this->prepMeetingAt = $outcome->meeting_at?->toIso8601String() ?? '';
        $this->prepMode = $outcome->mode ?: MeetingOutcome::MODE_EXTERNAL_REVENUE;
        $this->prepSeriesKey = (string) ($outcome->series_key ?? '');
        $this->prepSuccessCriterion = (string) ($outcome->success_criterion ?? '');
        $this->prepProspectContext = (string) ($outcome->prep_brief['context'] ?? '');
        $this->prepBrief = is_array($outcome->prep_brief) ? $outcome->prep_brief : null;
    }

    protected function resolveTeamId(): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $user = auth()->user();
        if (! $user) {
            return null;
        }

        $teamId = $user->currentTeam?->id ?? $user->current_team_id ?? null;

        return $teamId ? (int) $teamId : null;
    }

    protected function findTeamOutcomeOrFail(int $outcomeId): MeetingOutcome
    {
        $teamId = $this->resolveTeamId();

        return MeetingOutcome::query()
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->findOrFail($outcomeId);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function buildUpcomingItems(?int $teamId): Collection
    {
        $now = now()->subHours(2);

        $bookings = PreCallBooking::query()
            ->with(['lead.person', 'lead.organization', 'touchpoints'])
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->whereIn('status', PreCallBooking::DISPATCHABLE_STATUSES)
            ->where('meeting_at', '>=', $now)
            ->orderBy('meeting_at')
            ->limit(40)
            ->get();

        $meetings = Meeting::query()
            ->with('outcome')
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->where('start_at', '>=', $now)
            ->orderBy('start_at')
            ->limit(40)
            ->get();

        $bookingOutcomes = $bookings->isNotEmpty()
            ? MeetingOutcome::query()
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->whereIn('pre_call_booking_id', $bookings->pluck('id'))
                ->get()
                ->keyBy('pre_call_booking_id')
            : collect();

        $rows = collect();

        foreach ($bookings as $booking) {
            $outcome = $bookingOutcomes->get($booking->id);
            $sentTouches = $booking->touchpoints->where('status', 'sent')->count();
            $totalTouches = $booking->touchpoints->count();

            $rows->push([
                'source_kind' => 'booking',
                'source_id' => $booking->id,
                'title' => $booking->subject ?: ($booking->lead?->title ?: 'Pre-Call Booking #'.$booking->id),
                'meeting_at' => $booking->meeting_at,
                'badge_label' => 'Armed Pre-Call',
                'context_line' => $booking->prospect_context ?: ($booking->lead?->organization?->name ?? ''),
                'meeting_url' => $booking->meeting_url,
                'touchpoints_label' => $totalTouches > 0 ? "{$sentTouches}/{$totalTouches} touches sent" : 'Armed',
                'is_prepared' => $outcome?->prepared_at !== null,
                'has_brief' => ! empty($outcome?->prep_brief),
                'success_criterion' => $outcome?->success_criterion,
            ]);
        }

        foreach ($meetings as $meeting) {
            $outcome = $meeting->outcome;

            $rows->push([
                'source_kind' => 'meeting',
                'source_id' => $meeting->id,
                'title' => $meeting->name ?: 'Meeting #'.$meeting->id,
                'meeting_at' => $meeting->start_at,
                'badge_label' => $meeting->calendar_source ? 'Synced Calendar' : 'CRM Meeting',
                'context_line' => $meeting->description ? mb_substr(trim((string) $meeting->description), 0, 140) : '',
                'meeting_url' => $meeting->meeting_url,
                'touchpoints_label' => null,
                'is_prepared' => $outcome?->prepared_at !== null,
                'has_brief' => ! empty($outcome?->prep_brief),
                'success_criterion' => $outcome?->success_criterion,
            ]);
        }

        return $rows->sortBy(fn (array $row) => $row['meeting_at'] instanceof Carbon ? $row['meeting_at']->timestamp : PHP_INT_MAX)->values();
    }

    public function render(MeetingPerformanceService $service, MeetingLinkingService $linking)
    {
        $teamId = $this->resolveTeamId();
        $windowDays = in_array($this->windowDays, [7, 14, 30, 90], true) ? $this->windowDays : 30;

        $report = $service->weeklyReport($teamId, $windowDays);
        $pendingAudits = $service->pendingLagAudits($teamId, 7);
        $upcomingItems = $this->buildUpcomingItems($teamId);

        $availableSeries = MeetingOutcome::query()
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->whereNotNull('series_key')
            ->where('series_key', '!=', '')
            ->distinct()
            ->orderBy('series_key')
            ->pluck('series_key')
            ->all();

        $historyQuery = MeetingOutcome::query()
            ->with(['lead.organization', 'meeting'])
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
            ->when($this->modeFilter !== '' && in_array($this->modeFilter, MeetingOutcome::MODES, true), fn ($q) => $q->where('mode', $this->modeFilter))
            ->when($this->seriesFilter !== '', fn ($q) => $q->where('series_key', $this->seriesFilter))
            ->when(trim($this->search) !== '', function ($q) {
                $needle = '%'.trim($this->search).'%';
                $q->where(function ($sub) use ($needle) {
                    $sub->where('title', 'like', $needle)
                        ->orWhere('series_key', 'like', $needle)
                        ->orWhere('success_criterion', 'like', $needle)
                        ->orWhere('artifact_summary', 'like', $needle);
                });
            })
            ->orderByDesc('meeting_at')
            ->orderByDesc('id');

        $historyOutcomes = $historyQuery->limit(100)->get();

        $selectedOutcome = $this->selectedOutcomeId
            ? MeetingOutcome::query()
                ->with(['lead.person', 'lead.organization', 'meeting.meetingable', 'preCallBooking'])
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->find($this->selectedOutcomeId)
            : null;

        $selectedOutcomeLink = $selectedOutcome
            ? $linking->resolveLinkSummary($selectedOutcome->meeting?->meetingable ?? $selectedOutcome->lead)
            : ['type' => null, 'id' => null, 'label' => null, 'url' => null];

        $drillDownLinkCandidates = [];
        if ($this->showDrillDownDrawer && $this->showDrillDownLinkPicker && $selectedOutcome) {
            $drillDownLinkCandidates = $linking->searchCandidates(
                $this->drillDownLinkSearch,
                $selectedOutcome->meeting,
                $teamId,
                8
            );
        }

        return view('laravel-crm::livewire.meetings.meeting-performance-index', [
            'report' => $report,
            'pendingAudits' => $pendingAudits,
            'upcomingItems' => $upcomingItems,
            'historyOutcomes' => $historyOutcomes,
            'availableSeries' => $availableSeries,
            'selectedOutcome' => $selectedOutcome,
            'selectedOutcomeLink' => $selectedOutcomeLink,
            'drillDownLinkCandidates' => $drillDownLinkCandidates,
            'defectLabels' => self::DEFECT_LABELS,
            'artifactLabels' => self::ARTIFACT_LABELS,
            'importProviders' => self::IMPORT_PROVIDERS,
        ])->layout('laravel-crm::layouts.app', ['title' => 'Meetings & Performance']);
    }
}
