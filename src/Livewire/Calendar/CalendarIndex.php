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
use VentureDrake\LaravelCrm\Services\CalendarSyncService;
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

    public bool $showInvoices = true;

    public string $search = '';

    public bool $showEventModal = false;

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
        $this->selectedEvent = null;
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
        $this->showCreateModal = true;
    }

    public function createMeeting(): void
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

        Meeting::create([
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

        $this->showCreateModal = false;
        $this->success('Meeting added to your calendar.');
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
                $task->update(['completed_at' => now()]);
                $this->closeEventModal();
                $this->success('Task marked complete.');
            }
        }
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
                    'source_label' => $sourceLabel,
                    'account_label' => (string) ($meeting->calendar_account ?: ''),
                    'badge_class' => $badgeClass,
                    'location' => (string) ($meeting->location ?: ''),
                    'meeting_url' => (string) ($meeting->meeting_url ?: ''),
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
                    'title' => (string) ($booking->meeting_title ?: 'Booked Call'),
                    'date' => $startLocal->toDateString(),
                    'short_time' => $startLocal->format('H:i'),
                    'time_label' => $startLocal->format('H:i'),
                    'sort_key' => $startLocal->format('Y-m-d H:i:s'),
                    'source_label' => 'Pre-Call Booking',
                    'account_label' => ucfirst((string) $booking->status),
                    'badge_class' => 'badge-accent',
                    'location' => '',
                    'meeting_url' => (string) ($booking->meeting_link ?: $booking->briefing_url ?: ''),
                    'attendees' => is_array($booking->attendee_emails) ? $booking->attendee_emails : [],
                    'description' => 'Booked call (status: '.ucfirst((string) $booking->status).')',
                    'linked_label' => $linked['label'],
                    'linked_url' => $linked['url'],
                ];
            }
        }

        // 3. Open Tasks with Due Dates
        if ($this->showTasks) {
            $tasks = Task::query()
                ->with('taskable')
                ->whereNull('completed_at')
                ->whereNotNull('due_at')
                ->whereBetween('due_at', [$rangeStartUtc, $rangeEndUtc])
                ->orderBy('due_at')
                ->limit(200)
                ->get();

            foreach ($tasks as $task) {
                $dueLocal = $task->due_at->copy()->timezone($this->timezone);
                $linked = $this->resolveEntityLink($task->taskable);

                $events[] = [
                    'uid' => 'task-'.$task->id,
                    'kind' => 'task',
                    'record_id' => (int) $task->id,
                    'title' => (string) ($task->name ?: 'Task'),
                    'date' => $dueLocal->toDateString(),
                    'short_time' => 'Due',
                    'time_label' => 'Due '.$dueLocal->format('H:i'),
                    'sort_key' => $dueLocal->format('Y-m-d H:i:s'),
                    'source_label' => 'Task',
                    'account_label' => '',
                    'badge_class' => 'badge-warning',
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

    public function render(CalendarSyncService $calendarSync)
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

        return view('laravel-crm::livewire.calendar.calendar-index', [
            'days' => $days,
            'events' => $events,
            'eventsByDate' => $eventsByDate,
            'rangeLabel' => $rangeLabel,
            'connectedFeedCount' => $connectedFeedCount,
        ])->layout('laravel-crm::layouts.app', ['title' => 'Calendar']);
    }
}
