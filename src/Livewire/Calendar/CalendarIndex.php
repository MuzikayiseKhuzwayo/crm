<?php

namespace VentureDrake\LaravelCrm\Livewire\Calendar;

use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mary\Traits\Toast;
use Ramsey\Uuid\Uuid;
use Throwable;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Meeting;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\CalendarMeetingClassifier;
use VentureDrake\LaravelCrm\Services\CalendarSyncService;
use VentureDrake\LaravelCrm\Services\MeetingLinkingService;
use VentureDrake\LaravelCrm\Services\PreCallSequenceService;
use VentureDrake\LaravelCrm\Services\SettingService;

class CalendarIndex extends Component
{
    use AuthorizesRequests;
    use Toast;

    public string $viewMode = 'month';

    public string $cursorDate = '';

    public string $timezone = 'Africa/Johannesburg';

    public bool $showIcs = true;

    public bool $showCaldav = true;

    public bool $showManualMeetings = true;

    public bool $showBookings = true;

    public bool $showTasks = true;

    public bool $showCompletedTasks = false;

    public bool $showInvoices = true;

    public string $search = '';

    public bool $showEventModal = false;

    public bool $showUncompleteForm = false;

    public string $uncompleteReason = '';

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $selectedEvent = null;

    public bool $showCreateModal = false;

    public string $newTitle = '';

    public string $newDate = '';

    public string $newStartTime = '10:00';

    public string $newEndTime = '10:30';

    public string $newLocation = '';

    public string $newDescription = '';

    public bool $showLinkPicker = false;

    public string $linkSearch = '';

    public string $createLinkSearch = '';

    public ?string $createLinkType = null;

    public ?int $createLinkId = null;

    public string $createLinkLabel = '';

    public bool $showWarmupModal = false;

    public ?int $warmupMeetingId = null;

    public string $warmupSubject = '';

    public string $warmupAttendeesText = '';

    public string $warmupMeetingUrl = '';

    public string $warmupContext = '';

    public bool $warmupUseLlm = false;

    /**
     * @var array<int, array{touch_key: string, scheduled_label: string, status: string, subject: string, body: string}>
     */
    #[Locked]
    public array $warmupPreviewTouchpoints = [];

    public function mount(SettingService $settings): void
    {
        $this->timezone = (string) ($settings->get(CalendarSyncService::TIMEZONE_SETTING_KEY)
            ?: config('laravel-crm.calendar_sync.default_timezone', 'Africa/Johannesburg'));

        $today = now($this->timezone);
        $this->cursorDate = $today->toDateString();
        $this->newDate = $today->toDateString();
    }

    public function setViewMode(string $mode): void
    {
        if (in_array($mode, ['month', 'week', 'agenda'], true)) {
            $this->viewMode = $mode;
        }
    }

    public function prevPeriod(): void
    {
        $cursor = Carbon::parse($this->cursorDate, $this->timezone);
        $this->cursorDate = match ($this->viewMode) {
            'week' => $cursor->subWeek()->toDateString(),
            'agenda' => $cursor->subDays(14)->toDateString(),
            default => $cursor->startOfMonth()->subMonth()->toDateString(),
        };
    }

    public function nextPeriod(): void
    {
        $cursor = Carbon::parse($this->cursorDate, $this->timezone);
        $this->cursorDate = match ($this->viewMode) {
            'week' => $cursor->addWeek()->toDateString(),
            'agenda' => $cursor->addDays(14)->toDateString(),
            default => $cursor->startOfMonth()->addMonth()->toDateString(),
        };
    }

    public function goToday(): void
    {
        $this->cursorDate = now($this->timezone)->toDateString();
    }

    public function focusDay(string $date): void
    {
        $this->cursorDate = Carbon::parse($date, $this->timezone)->toDateString();
        $this->viewMode = 'agenda';
    }

    public function openEvent(string $kind, int $id): void
    {
        $this->showUncompleteForm = false;
        $this->uncompleteReason = '';
        $this->resetValidation('uncompleteReason');

        $events = $this->collectEvents();
        foreach ($events as $event) {
            if ($event['kind'] === $kind && (int) $event['record_id'] === $id) {
                $this->selectedEvent = $event;
                $this->showEventModal = true;

                return;
            }
        }
    }

    public function closeEventModal(): void
    {
        $this->showEventModal = false;
        $this->showUncompleteForm = false;
        $this->uncompleteReason = '';
        $this->showLinkPicker = false;
        $this->linkSearch = '';
        $this->resetValidation('uncompleteReason');
        $this->selectedEvent = null;
    }

    public function openLinkPicker(): void
    {
        if (! $this->selectedEvent || ($this->selectedEvent['kind'] ?? '') !== 'meeting') {
            return;
        }

        $meeting = Meeting::find((int) $this->selectedEvent['record_id']);
        if (! $meeting) {
            $this->error('Meeting not found.');

            return;
        }

        $this->authorize('update', $meeting);
        $this->linkSearch = '';
        $this->showLinkPicker = true;
    }

    public function cancelLinkPicker(): void
    {
        $this->showLinkPicker = false;
        $this->linkSearch = '';
    }

    public function linkSelectedMeeting(string $targetType, int $targetId, MeetingLinkingService $linking): void
    {
        if (! $this->selectedEvent || ($this->selectedEvent['kind'] ?? '') !== 'meeting') {
            return;
        }

        $meeting = Meeting::find((int) $this->selectedEvent['record_id']);
        if (! $meeting) {
            $this->error('Meeting not found.');

            return;
        }

        $this->authorize('update', $meeting);

        $updated = $linking->linkMeeting($meeting, $targetType, $targetId, auth()->id());
        $summary = $linking->resolveLinkSummary($updated->meetingable);

        $this->selectedEvent['linked_label'] = $summary['label'];
        $this->selectedEvent['linked_url'] = $summary['url'];
        $this->selectedEvent['linked_type'] = $summary['type'];
        $this->selectedEvent['linked_id'] = $summary['id'];
        $this->showLinkPicker = false;
        $this->linkSearch = '';

        $this->success('Meeting linked to '.($summary['label'] ?? 'CRM record').'.');
    }

    public function unlinkSelectedMeeting(MeetingLinkingService $linking): void
    {
        if (! $this->selectedEvent || ($this->selectedEvent['kind'] ?? '') !== 'meeting') {
            return;
        }

        $meeting = Meeting::find((int) $this->selectedEvent['record_id']);
        if (! $meeting) {
            $this->error('Meeting not found.');

            return;
        }

        $this->authorize('update', $meeting);

        $linking->unlinkMeeting($meeting, auth()->id());

        $this->selectedEvent['linked_label'] = null;
        $this->selectedEvent['linked_url'] = null;
        $this->selectedEvent['linked_type'] = null;
        $this->selectedEvent['linked_id'] = null;
        $this->showLinkPicker = false;
        $this->linkSearch = '';

        $this->info('Meeting unlinked from CRM record.');
    }

    public function selectCreateMeetingLink(string $targetType, int $targetId, string $label): void
    {
        $this->createLinkType = $targetType;
        $this->createLinkId = $targetId;
        $this->createLinkLabel = $label;
        $this->createLinkSearch = '';
    }

    public function clearCreateMeetingLink(): void
    {
        $this->createLinkType = null;
        $this->createLinkId = null;
        $this->createLinkLabel = '';
        $this->createLinkSearch = '';
    }

    public function openCreateModal(?string $date = null): void
    {
        $this->resetValidation();
        $this->newTitle = '';
        $this->newDate = $date ? Carbon::parse($date, $this->timezone)->toDateString() : $this->cursorDate;
        $this->newStartTime = '10:00';
        $this->newEndTime = '10:30';
        $this->newLocation = '';
        $this->newDescription = '';
        $this->clearCreateMeetingLink();
        $this->showCreateModal = true;
    }

    public function createMeeting(MeetingLinkingService $linking): void
    {
        $this->authorize('create', Meeting::class);

        $this->validate([
            'newTitle' => 'required|string|max:255',
            'newDate' => 'required|date',
            'newStartTime' => 'required|date_format:H:i',
            'newEndTime' => 'required|date_format:H:i',
            'newLocation' => 'nullable|string|max:500',
            'newDescription' => 'nullable|string|max:5000',
        ]);

        $start = Carbon::parse($this->newDate.' '.$this->newStartTime, $this->timezone)->utc();
        $finish = Carbon::parse($this->newDate.' '.$this->newEndTime, $this->timezone)->utc();
        if ($finish->lessThanOrEqualTo($start)) {
            $finish = $start->copy()->addMinutes(30);
        }

        $location = trim($this->newLocation);
        $meetingUrl = preg_match('#^https?://#i', $location) ? $location : null;

        $meeting = Meeting::create([
            'external_id' => Uuid::uuid4()->toString(),
            'name' => trim($this->newTitle),
            'description' => trim($this->newDescription) !== '' ? trim($this->newDescription) : null,
            'location' => $location !== '' ? $location : null,
            'meeting_url' => $meetingUrl,
            'start_at' => $start,
            'finish_at' => $finish,
            'user_owner_id' => auth()->id(),
            'user_assigned_id' => auth()->id(),
            'user_created_id' => auth()->id(),
        ]);

        if ($this->createLinkType && $this->createLinkId) {
            $linking->linkMeeting($meeting, $this->createLinkType, $this->createLinkId, auth()->id());
        }

        $this->clearCreateMeetingLink();
        $this->showCreateModal = false;
        $this->success('Meeting added to your calendar.');
    }

    public function openWarmupModal(int $meetingId, PreCallSequenceService $preCall, CalendarMeetingClassifier $classifier): void
    {
        $meeting = Meeting::with('meetingable')->find($meetingId);
        if (! $meeting) {
            $this->error('Meeting not found.');

            return;
        }

        $prefill = $preCall->buildPrefillFromMeeting($meeting, $this->timezone);
        $filterCfg = $classifier->filterConfig($meeting->team_id ? (int) $meeting->team_id : null);

        $this->warmupMeetingId = $meeting->id;
        $this->warmupSubject = (string) ($prefill['subject'] ?? '');
        $this->warmupAttendeesText = implode(', ', $prefill['attendee_emails'] ?? []);
        $this->warmupMeetingUrl = (string) ($prefill['meeting_url'] ?? '');
        $this->warmupContext = (string) ($prefill['prospect_context'] ?? '');
        $this->warmupUseLlm = (bool) ($filterCfg['use_llm_polish'] ?? false);

        $this->showEventModal = false;
        $this->refreshWarmupPreview($preCall);
        $this->showWarmupModal = true;
    }

    public function refreshWarmupPreview(PreCallSequenceService $preCall): void
    {
        if (! $this->warmupMeetingId) {
            return;
        }

        $meeting = Meeting::with('meetingable')->find($this->warmupMeetingId);
        if (! $meeting) {
            return;
        }

        $previewLead = $meeting->meetingable instanceof Lead
            ? $meeting->meetingable
            : new Lead(['title' => $meeting->name ?: 'Meeting']);

        $preview = $preCall->previewTouchpoints($previewLead, [
            'subject' => $this->warmupSubject,
            'attendee_emails' => $preCall->normalizeEmails($this->warmupAttendeesText),
            'meeting_at' => $meeting->start_at?->copy()->setTimezone($this->timezone)->format('Y-m-d\TH:i') ?? now($this->timezone)->addDay()->format('Y-m-d\TH:i'),
            'prospect_timezone' => $this->timezone,
            'meeting_url' => $this->warmupMeetingUrl ?: ($meeting->location ?: 'Confirmed Calendar Invite'),
            'prospect_context' => $this->warmupContext,
            'use_llm_polish' => $this->warmupUseLlm,
        ]);

        $this->warmupPreviewTouchpoints = array_values(array_map(fn (array $tp) => [
            'touch_key' => (string) $tp['touch_key'],
            'scheduled_label' => $tp['scheduled_for']
                ? $tp['scheduled_for']->copy()->setTimezone($this->timezone)->format('D M j, H:i')
                : ($tp['skip_reason'] ?? 'Skipped'),
            'status' => (string) $tp['status'],
            'subject' => (string) $tp['subject'],
            'body' => (string) $tp['body'],
        ], $preview['touchpoints'] ?? []));
    }

    public function armWarmupFromCalendar(PreCallSequenceService $preCall): void
    {
        $this->authorize('create', Lead::class);

        $this->validate([
            'warmupMeetingId' => 'required|integer',
            'warmupSubject' => 'required|string|max:255',
            'warmupAttendeesText' => 'required|string|max:1000',
            'warmupMeetingUrl' => 'nullable|string|max:2048',
            'warmupContext' => 'nullable|string|max:4000',
        ]);

        $meeting = Meeting::with('meetingable')->find($this->warmupMeetingId);
        if (! $meeting) {
            $this->error('Meeting not found.');

            return;
        }

        try {
            $booking = $preCall->bookCallFromMeeting($meeting, [
                'subject' => trim($this->warmupSubject),
                'attendee_emails' => $preCall->normalizeEmails($this->warmupAttendeesText),
                'meeting_url' => trim($this->warmupMeetingUrl),
                'prospect_context' => trim($this->warmupContext),
                'prospect_timezone' => $this->timezone,
                'use_llm_polish' => $this->warmupUseLlm,
                'user_id' => auth()->id(),
            ]);

            $this->showWarmupModal = false;
            $this->warmupMeetingId = null;
            $this->warmupPreviewTouchpoints = [];
            $this->success(sprintf('Pre-call warmup armed (#%d) with meeting context.', $booking->id));
        } catch (Throwable $e) {
            $this->error('Could not arm pre-call warmup: '.$e->getMessage());
        }
    }

    public function completeSelected(): void
    {
        if (! $this->selectedEvent) {
            return;
        }

        $kind = $this->selectedEvent['kind'] ?? '';
        $id = (int) ($this->selectedEvent['record_id'] ?? 0);

        if ($kind === 'task' && $id > 0) {
            $task = Task::find($id);
            if ($task) {
                $this->authorize('update', $task);
                $task->update([
                    'completed_at' => now(),
                    'uncompleted_at' => null,
                    'uncompleted_reason' => null,
                ]);
                $this->closeEventModal();
                $this->success('Task marked complete.');
            }
        }
    }

    public function openUncompleteForm(): void
    {
        if (! $this->selectedEvent || ($this->selectedEvent['kind'] ?? '') !== 'task') {
            return;
        }

        $this->resetValidation('uncompleteReason');
        $this->uncompleteReason = (string) ($this->selectedEvent['uncompleted_reason'] ?? '');
        $this->showUncompleteForm = true;
    }

    public function cancelUncompleteForm(): void
    {
        $this->showUncompleteForm = false;
        $this->uncompleteReason = '';
        $this->resetValidation('uncompleteReason');
    }

    public function markSelectedUncompleted(): void
    {
        if (! $this->selectedEvent || ($this->selectedEvent['kind'] ?? '') !== 'task') {
            return;
        }

        $this->validate([
            'uncompleteReason' => 'required|string|min:3|max:1000',
        ], [
            'uncompleteReason.required' => 'Please enter a reason explaining why this task is uncompleted.',
            'uncompleteReason.min' => 'Please provide a brief reason (at least 3 characters).',
        ]);

        $id = (int) ($this->selectedEvent['record_id'] ?? 0);
        if ($id <= 0) {
            return;
        }

        $task = Task::find($id);
        if (! $task) {
            $this->error('Task not found.');

            return;
        }

        $this->authorize('update', $task);
        $task->update([
            'completed_at' => null,
            'uncompleted_at' => now(),
            'uncompleted_reason' => trim($this->uncompleteReason),
        ]);

        $this->closeEventModal();
        $this->success('Task marked uncompleted.');
    }

    public function syncCalendars(CalendarSyncService $calendarSync): void
    {
        $this->authorize('create', Meeting::class);

        try {
            $teamId = config('laravel-crm.teams') ? (auth()->user()?->currentTeam?->id ?: null) : null;
            $stats = $calendarSync->sync([
                'team_id' => $teamId ? (int) $teamId : null,
                'owner_id' => auth()->id(),
                'days_back' => 7,
                'days_ahead' => 60,
                'timezone' => $this->timezone,
            ]);

            if (! empty($stats['errors'])) {
                $this->error('Sync finished with warnings: '.implode(' | ', array_slice($stats['errors'], 0, 2)));
            } else {
                $this->success(sprintf(
                    'Calendar synced: %d fetched (%d created, %d updated, %d linked).',
                    $stats['fetched'],
                    $stats['created'],
                    $stats['updated'],
                    $stats['linked']
                ));
            }
        } catch (Throwable $e) {
            $this->error('Calendar sync failed: '.$e->getMessage());
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function visibleRange(): array
    {
        $cursor = Carbon::parse($this->cursorDate ?: now($this->timezone)->toDateString(), $this->timezone);

        return match ($this->viewMode) {
            'week' => [
                $cursor->copy()->startOfWeek(Carbon::MONDAY)->startOfDay(),
                $cursor->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay(),
            ],
            'agenda' => [
                $cursor->copy()->startOfDay(),
                $cursor->copy()->addDays(29)->endOfDay(),
            ],
            default => [
                $cursor->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY)->startOfDay(),
                $cursor->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY)->endOfDay(),
            ],
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function collectEvents(): array
    {
        [$rangeStart, $rangeEnd] = $this->visibleRange();
        $rangeStartUtc = $rangeStart->copy()->utc();
        $rangeEndUtc = $rangeEnd->copy()->utc();
        $needle = mb_strtolower(trim($this->search));

        $events = [];

        // 1. Meetings (Google/ICS, Email CalDAV, Manual CRM)
        if ($this->showIcs || $this->showCaldav || $this->showManualMeetings) {
            $classifier = app(CalendarMeetingClassifier::class);
            $teamId = config('laravel-crm.teams') ? (auth()->user()?->currentTeam?->id ?: null) : null;
            $ownEmails = $classifier->workspaceOwnEmails($teamId ? (int) $teamId : null);
            $filterCfg = $classifier->filterConfig($teamId ? (int) $teamId : null);

            $meetings = Meeting::query()
                ->with('meetingable')
                ->whereNotNull('start_at')
                ->whereBetween('start_at', [$rangeStartUtc, $rangeEndUtc])
                ->orderBy('start_at')
                ->limit(500)
                ->get();

            foreach ($meetings as $meeting) {
                $source = (string) ($meeting->calendar_source ?? '');
                $isCaldav = $source === 'caldav';
                $isIcs = in_array($source, ['google_ics', 'icloud_ics', 'outlook_ics', 'ics'], true);
                $isManual = ! $isCaldav && ! $isIcs;

                if ($isIcs && ! $this->showIcs) {
                    continue;
                }
                if ($isCaldav && ! $this->showCaldav) {
                    continue;
                }
                if ($isManual && ! $this->showManualMeetings) {
                    continue;
                }

                $startLocal = $meeting->start_at->copy()->timezone($this->timezone);
                $endLocal = $meeting->finish_at?->copy()->timezone($this->timezone);
                $classification = $classifier->classify($meeting, $ownEmails, $filterCfg);

                $sourceLabel = match ($source) {
                    'google_ics' => 'Google Calendar',
                    'icloud_ics' => 'Apple iCloud',
                    'outlook_ics' => 'Outlook',
                    'ics' => 'ICS Feed',
                    'caldav' => 'Email CalDAV',
                    default => 'CRM Meeting',
                };

                $badgeClass = match (true) {
                    $isIcs => 'badge-info',
                    $isCaldav => 'badge-secondary',
                    default => 'badge-primary',
                };

                $linked = $this->resolveEntityLink($meeting->meetingable);

                $events[] = [
                    'uid' => 'meeting-'.$meeting->id,
                    'kind' => 'meeting',
                    'record_id' => (int) $meeting->id,
                    'title' => (string) ($meeting->name ?: 'Untitled meeting'),
                    'date' => $startLocal->toDateString(),
                    'short_time' => $startLocal->format('H:i'),
                    'time_label' => $endLocal
                        ? $startLocal->format('H:i').' – '.$endLocal->format('H:i')
                        : $startLocal->format('H:i'),
                    'sort_key' => $startLocal->format('Y-m-d H:i:s'),
                    'is_upcoming' => $meeting->start_at->greaterThan(now()->utc()),
                    'source_label' => $sourceLabel,
                    'account_label' => (string) ($meeting->calendar_account ?: ''),
                    'badge_class' => $badgeClass,
                    'location' => (string) ($meeting->location ?: ''),
                    'meeting_url' => (string) ($classification['meeting_url'] ?: $meeting->meeting_url ?: ''),
                    'video_platform' => $classification['platform'],
                    'warmup_status' => $classification['status'],
                    'warmup_reason' => $classification['reason'],
                    'warmup_booking_id' => $classification['booking_id'],
                    'attendees' => is_array($meeting->attendees) ? $meeting->attendees : [],
                    'description' => (string) ($meeting->description ?: ''),
                    'linked_label' => $linked['label'],
                    'linked_url' => $linked['url'],
                ];
            }
        }

        // 2. Pre-Call Bookings
        if ($this->showBookings && Schema::hasTable((new PreCallBooking)->getTable())) {
            $bookings = PreCallBooking::query()
                ->with(['lead', 'person'])
                ->whereNotNull('meeting_at')
                ->where('status', '!=', PreCallBooking::STATUS_CANCELLED)
                ->whereBetween('meeting_at', [$rangeStartUtc, $rangeEndUtc])
                ->orderBy('meeting_at')
                ->limit(200)
                ->get();

            foreach ($bookings as $booking) {
                $startLocal = $booking->meeting_at->copy()->timezone($this->timezone);
                $linked = $this->resolveEntityLink($booking->lead ?: $booking->person);

                $events[] = [
                    'uid' => 'booking-'.$booking->id,
                    'kind' => 'booking',
                    'record_id' => (int) $booking->id,
                    'title' => (string) ($booking->subject ?: 'Booked Call'),
                    'date' => $startLocal->toDateString(),
                    'short_time' => $startLocal->format('H:i'),
                    'time_label' => $startLocal->format('H:i'),
                    'sort_key' => $startLocal->format('Y-m-d H:i:s'),
                    'source_label' => 'Pre-Call Booking',
                    'account_label' => ucfirst((string) $booking->status),
                    'badge_class' => 'badge-accent',
                    'location' => '',
                    'meeting_url' => (string) ($booking->meeting_url ?: $booking->briefing_url ?: ''),
                    'attendees' => is_array($booking->attendee_emails) ? $booking->attendee_emails : [],
                    'description' => 'Booked call (status: '.ucfirst((string) $booking->status).')',
                    'linked_label' => $linked['label'],
                    'linked_url' => $linked['url'],
                ];
            }
        }

        // 3. User-Created Tasks with Due Dates (exclude outreach/playbook template tasks)
        if ($this->showTasks) {
            $tasksQuery = Task::query()
                ->with('taskable')
                ->excludingOutreachTemplates()
                ->whereNotNull('due_at')
                ->whereBetween('due_at', [$rangeStartUtc, $rangeEndUtc])
                ->orderBy('due_at')
                ->limit(200);

            if (! $this->showCompletedTasks) {
                $tasksQuery->whereNull('completed_at');
            }

            $tasks = $tasksQuery->get();

            foreach ($tasks as $task) {
                $dueLocal = $task->due_at->copy()->timezone($this->timezone);
                $linked = $this->resolveEntityLink($task->taskable);

                $isCompleted = $task->completed_at !== null;
                $isUncompleted = ! $isCompleted && $task->uncompleted_at !== null;
                $taskStatus = $isCompleted ? 'completed' : ($isUncompleted ? 'uncompleted' : 'open');

                $badgeClass = match ($taskStatus) {
                    'completed' => 'badge-success',
                    'uncompleted' => 'badge-error',
                    default => 'badge-warning',
                };

                $events[] = [
                    'uid' => 'task-'.$task->id,
                    'kind' => 'task',
                    'record_id' => (int) $task->id,
                    'title' => (string) ($task->name ?: 'Task'),
                    'date' => $dueLocal->toDateString(),
                    'short_time' => $isCompleted ? 'Done' : ($isUncompleted ? 'Uncomp' : 'Due'),
                    'time_label' => 'Due '.$dueLocal->format('H:i'),
                    'sort_key' => $dueLocal->format('Y-m-d H:i:s'),
                    'source_label' => 'Task',
                    'account_label' => $isCompleted ? 'Completed' : ($isUncompleted ? 'Uncompleted' : ''),
                    'badge_class' => $badgeClass,
                    'task_status' => $taskStatus,
                    'completed_at_label' => $task->completed_at?->copy()->timezone($this->timezone)->format('M j, Y H:i'),
                    'uncompleted_at_label' => $task->uncompleted_at?->copy()->timezone($this->timezone)->format('M j, Y H:i'),
                    'uncompleted_reason' => (string) ($task->uncompleted_reason ?: ''),
                    'location' => '',
                    'meeting_url' => '',
                    'attendees' => [],
                    'description' => (string) ($task->description ?: ''),
                    'linked_label' => $linked['label'],
                    'linked_url' => $linked['url'],
                ];
            }
        }

        // 4. Unpaid Invoices Due
        if ($this->showInvoices) {
            $invoices = Invoice::query()
                ->with(['person', 'organization'])
                ->whereNotNull('due_date')
                ->where('amount_due', '>', 0)
                ->whereDate('due_date', '>=', $rangeStart->toDateString())
                ->whereDate('due_date', '<=', $rangeEnd->toDateString())
                ->orderBy('due_date')
                ->limit(200)
                ->get();

            foreach ($invoices as $invoice) {
                $dueDate = Carbon::parse($invoice->due_date, $this->timezone);
                $amountFormatted = number_format(((int) $invoice->amount_due) / 100, 2);

                $events[] = [
                    'uid' => 'invoice-'.$invoice->id,
                    'kind' => 'invoice',
                    'record_id' => (int) $invoice->id,
                    'title' => sprintf('%s (%s %s due)', $invoice->invoice_id ?: 'Invoice #'.$invoice->id, $invoice->currency ?: 'USD', $amountFormatted),
                    'date' => $dueDate->toDateString(),
                    'short_time' => 'Inv',
                    'time_label' => 'Due date',
                    'sort_key' => $dueDate->format('Y-m-d').' 08:00:00',
                    'source_label' => 'Invoice Due',
                    'account_label' => (string) ($invoice->reference ?: ''),
                    'badge_class' => 'badge-error',
                    'location' => '',
                    'meeting_url' => '',
                    'attendees' => [],
                    'description' => (string) ($invoice->terms ?: ''),
                    'linked_label' => $invoice->invoice_id ?: 'Invoice #'.$invoice->id,
                    'linked_url' => route('laravel-crm.invoices.show', $invoice),
                ];
            }
        }

        if ($needle !== '') {
            $events = array_values(array_filter($events, function (array $event) use ($needle) {
                $haystack = mb_strtolower(
                    $event['title'].' '.$event['source_label'].' '.$event['account_label'].' '.$event['description'].' '.($event['linked_label'] ?? '')
                );

                return str_contains($haystack, $needle);
            }));
        }

        usort($events, fn (array $a, array $b) => strcmp($a['sort_key'], $b['sort_key']));

        return $events;
    }

    /**
     * @return array{label: ?string, url: ?string}
     */
    protected function resolveEntityLink(mixed $entity): array
    {
        if ($entity instanceof Lead) {
            return [
                'label' => 'Lead: '.($entity->title ?: '#'.$entity->id),
                'url' => route('laravel-crm.leads.show', $entity),
            ];
        }
        if ($entity instanceof Deal) {
            return [
                'label' => 'Deal: '.($entity->title ?: '#'.$entity->id),
                'url' => route('laravel-crm.deals.show', $entity),
            ];
        }
        if ($entity instanceof Person) {
            return [
                'label' => 'Contact: '.($entity->name ?: '#'.$entity->id),
                'url' => route('laravel-crm.people.show', $entity),
            ];
        }
        if ($entity instanceof Organization) {
            return [
                'label' => 'Company: '.($entity->name ?: '#'.$entity->id),
                'url' => route('laravel-crm.organizations.show', $entity),
            ];
        }

        return ['label' => null, 'url' => null];
    }

    public function render(CalendarSyncService $calendarSync, MeetingLinkingService $linking)
    {
        [$rangeStart, $rangeEnd] = $this->visibleRange();
        $cursor = Carbon::parse($this->cursorDate ?: now($this->timezone)->toDateString(), $this->timezone);
        $todayStr = now($this->timezone)->toDateString();

        $events = $this->collectEvents();
        $eventsByDate = [];
        foreach ($events as $event) {
            $eventsByDate[$event['date']][] = $event;
        }

        $days = [];
        $iter = $rangeStart->copy();
        while ($iter->lessThanOrEqualTo($rangeEnd)) {
            $dateStr = $iter->toDateString();
            $days[] = [
                'date' => $dateStr,
                'day_number' => $iter->day,
                'weekday' => $iter->format('D'),
                'month_short' => $iter->format('M'),
                'is_today' => $dateStr === $todayStr,
                'is_current_month' => $iter->month === $cursor->month,
                'events' => $eventsByDate[$dateStr] ?? [],
            ];
            $iter->addDay();
        }

        $rangeLabel = match ($this->viewMode) {
            'week' => $rangeStart->format('M j').' – '.$rangeEnd->format('M j, Y'),
            'agenda' => $rangeStart->format('M j').' – '.$rangeEnd->format('M j, Y'),
            default => $cursor->format('F Y'),
        };

        $teamId = config('laravel-crm.teams') ? (auth()->user()?->currentTeam?->id ?: null) : null;
        $connectedFeedCount = count($calendarSync->storedTeamFeeds($teamId ? (int) $teamId : null));

        $warmupQueue = array_values(array_filter(
            $events,
            fn (array $e) => ($e['kind'] ?? '') === 'meeting'
                && ! empty($e['is_upcoming'])
                && ($e['warmup_status'] ?? '') === 'warmup_eligible'
        ));

        $linkCandidates = [];
        if ($this->showEventModal && $this->showLinkPicker && ($this->selectedEvent['kind'] ?? '') === 'meeting') {
            $selectedMeeting = Meeting::find((int) $this->selectedEvent['record_id']);
            if ($selectedMeeting) {
                $linkCandidates = $linking->searchCandidates(
                    $this->linkSearch,
                    $selectedMeeting,
                    $teamId ? (int) $teamId : null,
                    8
                );
            }
        }

        $createLinkCandidates = [];
        if ($this->showCreateModal && ! $this->createLinkId && trim($this->createLinkSearch) !== '') {
            $createLinkCandidates = $linking->searchCandidates(
                $this->createLinkSearch,
                null,
                $teamId ? (int) $teamId : null,
                6
            );
        }

        return view('laravel-crm::livewire.calendar.calendar-index', [
            'days' => $days,
            'events' => $events,
            'eventsByDate' => $eventsByDate,
            'rangeLabel' => $rangeLabel,
            'connectedFeedCount' => $connectedFeedCount,
            'warmupQueue' => $warmupQueue,
            'linkCandidates' => $linkCandidates,
            'createLinkCandidates' => $createLinkCandidates,
        ])->layout('laravel-crm::layouts.app', ['title' => 'Calendar']);
    }
}
