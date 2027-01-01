<div class="crm-content">
    <style>
        .alchemy-cal-grid-7 {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
        }
        .alchemy-cal-week-7 {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: 0.75rem;
        }
        @media (min-width: 768px) {
            .alchemy-cal-week-7 {
                grid-template-columns: repeat(7, minmax(0, 1fr));
            }
        }
        .alchemy-cal-agenda-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: 0.75rem;
        }
        @media (min-width: 768px) {
            .alchemy-cal-agenda-row {
                grid-template-columns: 11.5rem minmax(0, 1fr);
                gap: 1.25rem;
                align-items: start;
            }
        }
        .alchemy-cal-agenda-card {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
            min-width: 0;
            width: 100%;
        }
        @media (min-width: 640px) {
            .alchemy-cal-agenda-card {
                flex-direction: row;
                align-items: center;
                justify-content: space-between;
                gap: 1rem;
            }
        }
        .alchemy-cal-wrap {
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        .alchemy-cal-dot {
            display: inline-block;
            width: 0.5rem;
            height: 0.5rem;
            border-radius: 9999px;
            flex-shrink: 0;
        }
        .alchemy-cal-dot-info { background-color: oklch(0.68 0.16 235); }
        .alchemy-cal-dot-secondary { background-color: oklch(0.65 0.20 305); }
        .alchemy-cal-dot-primary { background-color: oklch(0.65 0.18 165); }
        .alchemy-cal-dot-accent { background-color: oklch(0.70 0.16 195); }
        .alchemy-cal-dot-warning { background-color: oklch(0.78 0.16 80); }
        .alchemy-cal-dot-success { background-color: oklch(0.65 0.17 150); }
        .alchemy-cal-dot-error { background-color: oklch(0.64 0.22 25); }
    </style>
    <x-mary-header title="Calendar" subtitle="Unified schedule across connected Google/ICS calendars, email mailboxes, bookings, tasks, and invoices" class="mb-4" progress-indicator>
        <x-slot:actions>
            <x-mary-button
                label="Connect Calendar"
                icon="o-link"
                link="{{ route('laravel-crm.integrations.calendar') }}"
                class="btn-outline btn-sm"
            />
            <x-mary-button
                label="Sync Now"
                icon="o-arrow-path"
                wire:click="syncCalendars"
                spinner="syncCalendars"
                class="btn-outline btn-sm"
            />
            <x-mary-button
                label="New Meeting"
                icon="o-plus"
                wire:click="openCreateModal"
                class="btn-primary text-white btn-sm"
            />
        </x-slot:actions>
    </x-mary-header>

    {{-- Pinned Controls Bar --}}
    <div data-slot="controls" class="rounded-xl border border-base-300 bg-base-100 p-3 mb-4 grid gap-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <div class="join">
                    <button type="button" wire:click="prevPeriod" aria-label="Previous period" class="btn btn-sm btn-outline join-item">
                        <x-mary-icon name="o-chevron-left" class="w-4 h-4" />
                    </button>
                    <button type="button" wire:click="goToday" class="btn btn-sm btn-outline join-item">Today</button>
                    <button type="button" wire:click="nextPeriod" aria-label="Next period" class="btn btn-sm btn-outline join-item">
                        <x-mary-icon name="o-chevron-right" class="w-4 h-4" />
                    </button>
                </div>
                <h2 class="text-base font-semibold tabular-nums ml-1">{{ $rangeLabel }}</h2>
                <span class="badge badge-ghost badge-sm tabular-nums">{{ count($events) }} items</span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <input
                    type="search"
                    wire:model.live.debounce.250ms="search"
                    placeholder="Filter events..."
                    aria-label="Filter calendar events"
                    class="input input-bordered input-sm w-44"
                />

                <div role="group" aria-label="Calendar view mode" class="join">
                    <button
                        type="button"
                        wire:click="setViewMode('month')"
                        class="btn btn-sm join-item {{ $viewMode === 'month' ? 'btn-primary text-white' : 'btn-outline' }}"
                    >Month</button>
                    <button
                        type="button"
                        wire:click="setViewMode('week')"
                        class="btn btn-sm join-item {{ $viewMode === 'week' ? 'btn-primary text-white' : 'btn-outline' }}"
                    >Week</button>
                    <button
                        type="button"
                        wire:click="setViewMode('agenda')"
                        class="btn btn-sm join-item {{ $viewMode === 'agenda' ? 'btn-primary text-white' : 'btn-outline' }}"
                    >Agenda</button>
                </div>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 pt-2 border-t border-base-300 text-xs">
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                <input type="checkbox" wire:model.live="showIcs" class="checkbox checkbox-xs checkbox-primary" />
                <span class="alchemy-cal-dot alchemy-cal-dot-info"></span>
                <span>Google &amp; ICS</span>
            </label>
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                <input type="checkbox" wire:model.live="showCaldav" class="checkbox checkbox-xs checkbox-primary" />
                <span class="alchemy-cal-dot alchemy-cal-dot-secondary"></span>
                <span>Email CalDAV</span>
            </label>
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                <input type="checkbox" wire:model.live="showManualMeetings" class="checkbox checkbox-xs checkbox-primary" />
                <span class="alchemy-cal-dot alchemy-cal-dot-primary"></span>
                <span>CRM Meetings</span>
            </label>
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                <input type="checkbox" wire:model.live="showBookings" class="checkbox checkbox-xs checkbox-primary" />
                <span class="alchemy-cal-dot alchemy-cal-dot-accent"></span>
                <span>Pre-Call Bookings</span>
            </label>
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                <input type="checkbox" wire:model.live="showTasks" class="checkbox checkbox-xs checkbox-primary" />
                <span class="alchemy-cal-dot alchemy-cal-dot-warning"></span>
                <span>Tasks</span>
            </label>
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                <input type="checkbox" wire:model.live="showCompletedTasks" class="checkbox checkbox-xs checkbox-primary" />
                <span class="alchemy-cal-dot alchemy-cal-dot-success"></span>
                <span>Completed Tasks</span>
            </label>
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
                <input type="checkbox" wire:model.live="showInvoices" class="checkbox checkbox-xs checkbox-primary" />
                <span class="alchemy-cal-dot alchemy-cal-dot-error"></span>
                <span>Invoices Due</span>
            </label>
            <span class="ml-auto opacity-65 tabular-nums">Timezone: {{ $timezone }}</span>
        </div>
    </div>

    {{-- Pre-Call Warmup Queue Bar --}}
    @if(! empty($warmupQueue))
        <div class="rounded-xl border border-warning/40 bg-warning/10 p-3 mb-4 flex flex-wrap items-center justify-between gap-3">
            <div class="text-xs leading-relaxed">
                <strong class="font-semibold">{{ count($warmupQueue) }} upcoming confirmed call{{ count($warmupQueue) === 1 ? '' : 's' }}</strong> ready for Pre-Call Warmups
                <span class="opacity-75">· Review context &amp; arm in 1 click, or enable auto-arm in <a href="{{ route('laravel-crm.integrations.calendar') }}" class="link link-primary">Calendar Filter Settings</a>.</span>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach(array_slice($warmupQueue, 0, 4) as $qEvent)
                    <button
                        type="button"
                        wire:click="openWarmupModal({{ $qEvent['record_id'] }})"
                        aria-label="Arm pre-call warmup for {{ $qEvent['title'] }}"
                        class="btn btn-xs btn-outline"
                    >
                        {{ \Illuminate\Support\Str::limit($qEvent['title'], 28) }}
                    </button>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Month View --}}
    @if($viewMode === 'month')
        <div class="rounded-xl border border-base-300 bg-base-100 overflow-x-auto">
            <div class="min-w-[760px]">
                <div class="alchemy-cal-grid-7 border-b border-base-300 bg-base-200/50 text-xs font-medium text-base-content/75">
                    @foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekdayHeader)
                        <div class="px-2.5 py-2 border-r last:border-r-0 border-base-300">{{ $weekdayHeader }}</div>
                    @endforeach
                </div>
                <div class="alchemy-cal-grid-7">
                    @foreach($days as $day)
                        <div class="min-h-32 p-2 border-r border-b border-base-300 flex flex-col gap-1 min-w-0 {{ $day['is_current_month'] ? 'bg-base-100' : 'bg-base-200/35 opacity-70' }}">
                            <div class="flex items-center justify-between gap-1">
                                <button
                                    type="button"
                                    wire:click="focusDay('{{ $day['date'] }}')"
                                    aria-label="View agenda for {{ $day['date'] }}"
                                    class="text-xs font-medium tabular-nums px-1.5 py-0.5 rounded-md {{ $day['is_today'] ? 'bg-primary text-primary-content' : 'hover:bg-base-200' }}"
                                >
                                    {{ $day['day_number'] }}
                                </button>
                                <button
                                    type="button"
                                    wire:click="openCreateModal('{{ $day['date'] }}')"
                                    aria-label="Add meeting on {{ $day['date'] }}"
                                    class="btn btn-ghost btn-xs px-1 opacity-40 hover:opacity-100"
                                    title="Add meeting"
                                >+</button>
                            </div>

                            <div class="flex flex-col gap-1 min-w-0">
                                @foreach(array_slice($day['events'], 0, 4) as $event)
                                    @php $dotMod = str_replace('badge-', 'alchemy-cal-dot-', $event['badge_class']); @endphp
                                    <button
                                        type="button"
                                        wire:click="openEvent('{{ $event['kind'] }}', {{ $event['record_id'] }})"
                                        aria-label="Inspect {{ $event['source_label'] }} {{ $event['title'] }} at {{ $event['time_label'] }}"
                                        class="w-full min-w-0 text-left px-1.5 py-1 rounded-md border {{ ($event['task_status'] ?? '') === 'uncompleted' ? 'border-error/40 bg-error/5 hover:bg-error/10' : 'border-base-300 bg-base-200/60 hover:bg-base-200' }} text-xs leading-tight flex items-center gap-1.5 transition-colors"
                                    >
                                        <span class="alchemy-cal-dot {{ $dotMod }}"></span>
                                        <span class="tabular-nums opacity-70 shrink-0">{{ $event['short_time'] ?? '' }}</span>
                                        <span class="truncate font-medium {{ ($event['task_status'] ?? '') === 'completed' ? 'line-through opacity-70' : '' }}">{{ $event['title'] }}</span>
                                    </button>
                                @endforeach

                                @if(count($day['events']) > 4)
                                    <button
                                        type="button"
                                        wire:click="focusDay('{{ $day['date'] }}')"
                                        class="text-[11px] font-medium text-primary hover:underline text-left px-1 tabular-nums"
                                    >
                                        +{{ count($day['events']) - 4 }} more
                                    </button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @elseif($viewMode === 'week')
        {{-- Week View --}}
        <div class="alchemy-cal-week-7">
            @foreach($days as $day)
                <div class="rounded-xl border border-base-300 bg-base-100 p-3 flex flex-col gap-2 min-h-72 min-w-0">
                    <div class="flex items-center justify-between pb-2 border-b border-base-300">
                        <div>
                            <div class="text-xs opacity-70">{{ $day['weekday'] }}</div>
                            <div class="text-sm font-semibold tabular-nums {{ $day['is_today'] ? 'text-primary' : '' }}">
                                {{ $day['month_short'] }} {{ $day['day_number'] }}
                            </div>
                        </div>
                        <button
                            type="button"
                            wire:click="openCreateModal('{{ $day['date'] }}')"
                            aria-label="Add meeting on {{ $day['date'] }}"
                            class="btn btn-ghost btn-xs"
                        >+</button>
                    </div>

                    @if(empty($day['events']))
                        <div class="text-xs opacity-50 py-4 text-center">No events</div>
                    @else
                        <div class="flex flex-col gap-2">
                            @foreach($day['events'] as $event)
                                <button
                                    type="button"
                                    wire:click="openEvent('{{ $event['kind'] }}', {{ $event['record_id'] }})"
                                    aria-label="Inspect {{ $event['source_label'] }} {{ $event['title'] }} at {{ $event['time_label'] }}"
                                    class="w-full text-left p-2 rounded-lg border border-base-300 bg-base-200/50 hover:bg-base-200 grid gap-1 transition-colors"
                                >
                                    <div class="flex items-center justify-between gap-1 text-[11px]">
                                        <span class="tabular-nums opacity-75">{{ $event['time_label'] }}</span>
                                        <span class="badge badge-xs {{ $event['badge_class'] }}">{{ $event['source_label'] }}</span>
                                    </div>
                                    <div class="text-xs font-medium leading-snug alchemy-cal-wrap {{ ($event['task_status'] ?? '') === 'completed' ? 'line-through opacity-70' : '' }}">{{ $event['title'] }}</div>
                                    @if(($event['task_status'] ?? '') === 'uncompleted' && ! empty($event['uncompleted_reason']))
                                        <div class="text-[11px] text-error alchemy-cal-wrap">Uncompleted: {{ \Illuminate\Support\Str::limit($event['uncompleted_reason'], 70) }}</div>
                                    @endif
                                    @if($event['meeting_url'])
                                        <div class="text-[11px] text-primary truncate">Video link attached</div>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @else
        {{-- Agenda View --}}
        <div class="rounded-xl border border-base-300 bg-base-100 divide-y divide-base-300">
            @php $groupedDays = array_filter($days, fn ($d) => ! empty($d['events'])); @endphp
            @if(empty($groupedDays))
                <div class="p-8 text-center text-sm opacity-75">
                    No events scheduled in this 30-day window.
                </div>
            @else
                @foreach($groupedDays as $day)
                    <div class="p-4 alchemy-cal-agenda-row" data-slot="calendar-agenda-day">
                        <div class="min-w-0">
                            <div class="text-sm font-semibold tabular-nums {{ $day['is_today'] ? 'text-primary' : '' }}">
                                {{ $day['weekday'] }}, {{ $day['month_short'] }} {{ $day['day_number'] }}
                                @if($day['is_today'])
                                    <span class="badge badge-primary badge-xs ml-1 text-white">Today</span>
                                @endif
                            </div>
                            <div class="text-xs opacity-65 tabular-nums">{{ count($day['events']) }} item(s)</div>
                        </div>
                        <div class="min-w-0 grid gap-2.5" data-slot="calendar-agenda-events">
                            @foreach($day['events'] as $event)
                                <div class="p-3.5 rounded-lg border border-base-300 bg-base-200/40 alchemy-cal-agenda-card" data-slot="calendar-agenda-card">
                                    <button
                                        type="button"
                                        wire:click="openEvent('{{ $event['kind'] }}', {{ $event['record_id'] }})"
                                        aria-label="Inspect {{ $event['source_label'] }} {{ $event['title'] }} at {{ $event['time_label'] }}"
                                        class="text-left min-w-0 flex-1 grid gap-1 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary rounded-sm"
                                    >
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0">
                                            <span class="text-xs font-mono tabular-nums opacity-80 shrink-0">{{ $event['time_label'] }}</span>
                                            <span class="badge badge-xs shrink-0 {{ $event['badge_class'] }}">{{ $event['source_label'] }}</span>
                                            @if($event['account_label'])
                                                <span class="text-xs opacity-65 alchemy-cal-wrap">{{ $event['account_label'] }}</span>
                                            @endif
                                        </div>
                                        <div class="text-sm font-medium leading-snug alchemy-cal-wrap {{ ($event['task_status'] ?? '') === 'completed' ? 'line-through opacity-70' : '' }}">{{ $event['title'] }}</div>
                                        @if(($event['task_status'] ?? '') === 'uncompleted' && ! empty($event['uncompleted_reason']))
                                            <div class="text-xs text-error leading-relaxed alchemy-cal-wrap">
                                                <span class="font-medium">Uncompleted reason:</span> {{ $event['uncompleted_reason'] }}
                                            </div>
                                        @endif
                                        @if($event['linked_label'])
                                            <div class="text-xs opacity-75 leading-relaxed alchemy-cal-wrap">{{ $event['linked_label'] }}</div>
                                        @endif
                                    </button>
                                    @if($event['meeting_url'] || $event['linked_url'])
                                        <div class="flex flex-wrap items-center gap-2 shrink-0 sm:self-center">
                                            @if($event['meeting_url'])
                                                <a
                                                    href="{{ $event['meeting_url'] }}"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    aria-label="Join {{ $event['title'] }}"
                                                    class="btn btn-primary btn-xs text-white"
                                                >Join</a>
                                            @endif
                                            @if($event['linked_url'])
                                                <a
                                                    href="{{ $event['linked_url'] }}"
                                                    aria-label="Open record for {{ $event['title'] }}"
                                                    class="btn btn-outline btn-xs"
                                                >Open Record</a>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            @endif
        </div>
    @endif

    {{-- Event Detail Modal --}}
    <x-mary-modal wire:model="showEventModal" title="{{ $selectedEvent['title'] ?? 'Event Details' }}" class="backdrop-blur-xs">
        @if($selectedEvent)
            <div class="grid gap-3 text-sm">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="badge badge-sm {{ $selectedEvent['badge_class'] }}">{{ $selectedEvent['source_label'] }}</span>
                    @if($selectedEvent['account_label'])
                        <span class="badge badge-sm badge-outline">{{ $selectedEvent['account_label'] }}</span>
                    @endif
                    @if(! empty($selectedEvent['video_platform']))
                        <span class="badge badge-sm badge-outline">{{ $selectedEvent['video_platform'] }}</span>
                    @endif
                    @if(($selectedEvent['kind'] ?? '') === 'meeting' && ! empty($selectedEvent['warmup_status']))
                        @if($selectedEvent['warmup_status'] === 'warmup_armed')
                            <span class="badge badge-sm badge-success text-white">Warmup Armed</span>
                        @elseif($selectedEvent['warmup_status'] === 'warmup_eligible')
                            <span class="badge badge-sm badge-warning">Warmup Ready</span>
                        @else
                            <span class="badge badge-sm badge-ghost">Non-Call Event</span>
                        @endif
                    @endif
                    <span class="text-xs opacity-75 tabular-nums">{{ $selectedEvent['date'] }} &middot; {{ $selectedEvent['time_label'] }} ({{ $timezone }})</span>
                </div>

                @if(! empty($selectedEvent['warmup_reason']))
                    <div class="text-xs opacity-75">
                        <strong>Pre-call filter:</strong> {{ $selectedEvent['warmup_reason'] }}
                    </div>
                @endif

                @if($selectedEvent['location'])
                    <div>
                        <div class="text-xs opacity-65">Location</div>
                        <div class="font-medium break-all">{{ $selectedEvent['location'] }}</div>
                    </div>
                @endif

                @if(($selectedEvent['kind'] ?? '') === 'meeting')
                    <div class="rounded-lg border border-base-300 bg-base-200/35 p-3 grid gap-2" data-slot="meeting-crm-link">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="text-xs opacity-65">Linked CRM Record</div>
                                @if($selectedEvent['linked_label'] && $selectedEvent['linked_url'])
                                    <a href="{{ $selectedEvent['linked_url'] }}" class="link link-primary font-medium break-words">{{ $selectedEvent['linked_label'] }}</a>
                                @else
                                    <div class="text-xs opacity-65">Not linked to a Lead or Contact yet</div>
                                @endif
                            </div>
                            <div class="flex items-center gap-1.5 shrink-0">
                                @if(! $showLinkPicker)
                                    <button
                                        type="button"
                                        wire:click="openLinkPicker"
                                        class="btn btn-outline btn-xs"
                                    >{{ $selectedEvent['linked_label'] ? 'Change' : 'Link Lead / Contact' }}</button>
                                    @if($selectedEvent['linked_label'])
                                        <button
                                            type="button"
                                            wire:click="unlinkSelectedMeeting"
                                            class="btn btn-ghost btn-xs text-error"
                                        >Unlink</button>
                                    @endif
                                @else
                                    <button
                                        type="button"
                                        wire:click="cancelLinkPicker"
                                        class="btn btn-ghost btn-xs"
                                    >Cancel</button>
                                @endif
                            </div>
                        </div>

                        @if($showLinkPicker)
                            <div class="grid gap-2 pt-1 border-t border-base-300" data-slot="meeting-link-picker">
                                <label class="sr-only" for="meeting-link-search-input">Search leads or contacts</label>
                                <input
                                    id="meeting-link-search-input"
                                    type="search"
                                    wire:model.live.debounce.250ms="linkSearch"
                                    placeholder="Search leads or contacts by name, company, or email..."
                                    class="input input-bordered input-sm w-full"
                                    autofocus
                                />
                                <div class="grid gap-1 max-h-48 overflow-y-auto">
                                    @forelse($linkCandidates as $candidate)
                                        <button
                                            type="button"
                                            wire:click="linkSelectedMeeting('{{ $candidate['type'] }}', {{ $candidate['id'] }})"
                                            class="w-full text-left px-2.5 py-2 rounded-md border border-base-300 bg-base-100 hover:bg-base-200 transition-colors flex items-center justify-between gap-2"
                                        >
                                            <div class="min-w-0">
                                                <div class="flex items-center gap-1.5 min-w-0">
                                                    <span class="badge badge-xs {{ $candidate['type'] === 'lead' ? 'badge-primary' : 'badge-secondary' }} shrink-0">
                                                        {{ $candidate['type'] === 'lead' ? 'Lead' : 'Contact' }}
                                                    </span>
                                                    <span class="text-xs font-medium truncate">{{ $candidate['label'] }}</span>
                                                    @if($candidate['suggested'])
                                                        <span class="badge badge-xs badge-outline badge-success shrink-0">Suggested</span>
                                                    @endif
                                                </div>
                                                @if($candidate['subtitle'] !== '')
                                                    <div class="text-[11px] opacity-65 truncate mt-0.5">{{ $candidate['subtitle'] }}</div>
                                                @endif
                                            </div>
                                            <span class="text-[11px] text-primary font-medium shrink-0">Select</span>
                                        </button>
                                    @empty
                                        <div class="text-xs opacity-65 py-2 text-center">No matching leads or contacts found.</div>
                                    @endforelse
                                </div>
                            </div>
                        @endif
                    </div>
                @elseif($selectedEvent['linked_label'] && $selectedEvent['linked_url'])
                    <div>
                        <div class="text-xs opacity-65">Linked CRM Record</div>
                        <a href="{{ $selectedEvent['linked_url'] }}" class="link link-primary font-medium">{{ $selectedEvent['linked_label'] }}</a>
                    </div>
                @endif

                @if(! empty($selectedEvent['attendees']))
                    <div>
                        <div class="text-xs opacity-65 mb-1">Attendees</div>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach($selectedEvent['attendees'] as $attendee)
                                <span class="badge badge-outline badge-sm">
                                    {{ is_array($attendee) ? ($attendee['email'] ?? $attendee['name'] ?? json_encode($attendee)) : $attendee }}
                                </span>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if($selectedEvent['description'])
                    <div>
                        <div class="text-xs opacity-65 mb-1">Notes / Description</div>
                        <div class="rounded-lg border border-base-300 bg-base-200/40 p-3 text-xs whitespace-pre-line max-h-48 overflow-y-auto">{{ $selectedEvent['description'] }}</div>
                    </div>
                @endif

                @if(($selectedEvent['kind'] ?? '') === 'task' && ($selectedEvent['task_status'] ?? '') === 'uncompleted')
                    <div class="rounded-lg border border-error/40 bg-error/10 p-3 grid gap-1 text-xs" data-slot="task-uncompleted-reason">
                        <div class="font-semibold text-error">
                            Marked uncompleted{{ ! empty($selectedEvent['uncompleted_at_label']) ? ' · '.$selectedEvent['uncompleted_at_label'] : '' }}
                        </div>
                        @if(! empty($selectedEvent['uncompleted_reason']))
                            <div class="whitespace-pre-line text-base-content">{{ $selectedEvent['uncompleted_reason'] }}</div>
                        @endif
                    </div>
                @endif

                @if(($selectedEvent['kind'] ?? '') === 'task' && $showUncompleteForm)
                    <form wire:submit="markSelectedUncompleted" class="rounded-lg border border-base-300 bg-base-200/40 p-3 grid gap-3" data-slot="task-uncomplete-form">
                        <x-mary-textarea
                            wire:model="uncompleteReason"
                            label="Reason task was not completed"
                            placeholder="Explain why this task was not completed (e.g. waiting on client reply, rescheduled, blocked)..."
                            rows="3"
                            required
                        />
                        <div class="flex justify-end gap-2">
                            <x-mary-button
                                type="button"
                                label="Cancel"
                                wire:click="cancelUncompleteForm"
                                class="btn-outline btn-sm"
                            />
                            <x-mary-button
                                type="submit"
                                label="Confirm Uncompleted"
                                spinner="markSelectedUncompleted"
                                class="btn-error btn-sm text-white"
                            />
                        </div>
                    </form>
                @endif
            </div>

            <x-slot:actions>
                @if(($selectedEvent['kind'] ?? '') === 'meeting' && ($selectedEvent['warmup_status'] ?? '') !== 'warmup_armed')
                    <x-mary-button
                        label="Arm Pre-Call Warmup"
                        icon="o-paper-airplane"
                        wire:click="openWarmupModal({{ $selectedEvent['record_id'] }})"
                        class="btn-warning btn-sm"
                    />
                @endif
                @if($selectedEvent['meeting_url'])
                    <a href="{{ $selectedEvent['meeting_url'] }}" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm text-white">Join Meeting</a>
                @endif
                @if($selectedEvent['kind'] === 'task' && ! $showUncompleteForm)
                    <x-mary-button
                        label="{{ ($selectedEvent['task_status'] ?? '') === 'uncompleted' ? 'Edit Uncompleted Reason' : 'Mark Uncompleted' }}"
                        wire:click="openUncompleteForm"
                        class="btn-error btn-outline btn-sm"
                    />
                    @if(($selectedEvent['task_status'] ?? 'open') !== 'completed')
                        <x-mary-button label="Mark Complete" wire:click="completeSelected" class="btn-success btn-sm text-white" spinner="completeSelected" />
                    @endif
                @endif
                <x-mary-button label="Close" wire:click="closeEventModal" class="btn-outline btn-sm" />
            </x-slot:actions>
        @endif
    </x-mary-modal>

    {{-- Quick Create Meeting Modal --}}
    <x-mary-modal wire:model="showCreateModal" title="Schedule CRM Meeting" class="backdrop-blur-xs">
        <form wire:submit="createMeeting" class="grid gap-4">
            <x-mary-input wire:model="newTitle" label="Meeting Title" placeholder="e.g. Discovery call with Valle" required />
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <x-mary-input wire:model="newDate" type="date" label="Date" required />
                <x-mary-input wire:model="newStartTime" type="time" label="Start" required />
                <x-mary-input wire:model="newEndTime" type="time" label="End" required />
            </div>
            <x-mary-input wire:model="newLocation" label="Location or Video Link" placeholder="https://meet.google.com/..." />
            <div class="grid gap-1.5" data-slot="create-meeting-link-picker">
                <label class="text-xs font-medium" for="create-meeting-link-search">Link to Lead / Contact (optional)</label>
                @if($createLinkId)
                    <div class="flex items-center justify-between gap-2 rounded-lg border border-base-300 bg-base-200/40 px-3 py-2 text-xs">
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="badge badge-xs {{ $createLinkType === 'lead' ? 'badge-primary' : 'badge-secondary' }}">
                                {{ $createLinkType === 'lead' ? 'Lead' : 'Contact' }}
                            </span>
                            <span class="font-medium truncate">{{ $createLinkLabel }}</span>
                        </div>
                        <button type="button" wire:click="clearCreateMeetingLink" class="btn btn-ghost btn-xs text-error">Remove</button>
                    </div>
                @else
                    <input
                        id="create-meeting-link-search"
                        type="search"
                        wire:model.live.debounce.250ms="createLinkSearch"
                        placeholder="Search leads or contacts by name, company, or email..."
                        class="input input-bordered input-sm w-full"
                    />
                    @if(! empty($createLinkCandidates))
                        <div class="grid gap-1 max-h-40 overflow-y-auto rounded-lg border border-base-300 bg-base-200/30 p-1.5">
                            @foreach($createLinkCandidates as $candidate)
                                <button
                                    type="button"
                                    wire:click="selectCreateMeetingLink('{{ $candidate['type'] }}', {{ $candidate['id'] }}, {{ \Illuminate\Support\Js::from($candidate['label']) }})"
                                    class="w-full text-left px-2.5 py-1.5 rounded-md bg-base-100 hover:bg-base-200 transition-colors flex items-center justify-between gap-2"
                                >
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-1.5">
                                            <span class="badge badge-xs {{ $candidate['type'] === 'lead' ? 'badge-primary' : 'badge-secondary' }}">
                                                {{ $candidate['type'] === 'lead' ? 'Lead' : 'Contact' }}
                                            </span>
                                            <span class="text-xs font-medium truncate">{{ $candidate['label'] }}</span>
                                        </div>
                                        @if($candidate['subtitle'] !== '')
                                            <div class="text-[11px] opacity-65 truncate">{{ $candidate['subtitle'] }}</div>
                                        @endif
                                    </div>
                                    <span class="text-[11px] text-primary font-medium shrink-0">Link</span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>
            <x-mary-textarea wire:model="newDescription" label="Notes" rows="3" placeholder="Agenda or meeting notes..." />
            <div class="flex justify-end gap-2 pt-2">
                <x-mary-button label="Cancel" wire:click="$set('showCreateModal', false)" class="btn-outline btn-sm" />
                <x-mary-button label="Save Meeting" type="submit" spinner="createMeeting" class="btn-primary text-white btn-sm" />
            </div>
        </form>
    </x-mary-modal>

    {{-- Arm Pre-Call Warmup Modal --}}
    <x-mary-modal wire:model="showWarmupModal" title="Arm Pre-Call Warmup Sequence" box-class="max-w-3xl" class="backdrop-blur-xs">
        <form wire:submit="armWarmupFromCalendar" class="grid gap-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <x-mary-input wire:model="warmupSubject" label="Email Subject" required />
                <x-mary-input wire:model="warmupAttendeesText" label="External Attendee Email(s)" placeholder="name@company.com" required />
            </div>
            <x-mary-input wire:model="warmupMeetingUrl" label="Meeting Link or Location (Meet, Teams, Zoom, Phone, etc.)" placeholder="https://meet.google.com/... or https://teams.microsoft.com/..." />
            <x-mary-textarea wire:model="warmupContext" label="Meeting Context (auto-filled from title, agenda & attendees)" rows="3" />
            <div class="flex flex-wrap items-center justify-between gap-2">
                <x-mary-checkbox wire:model="warmupUseLlm" label="Use AI to polish context line" />
                <x-mary-button label="Refresh Draft Preview" type="button" wire:click="refreshWarmupPreview" spinner="refreshWarmupPreview" class="btn-outline btn-xs" />
            </div>

            @if(! empty($warmupPreviewTouchpoints))
                <div class="grid gap-2 max-h-56 overflow-y-auto rounded-lg border border-base-300 bg-base-200/40 p-3">
                    <div class="text-xs font-semibold opacity-75">4-Touchpoint Sequence Preview</div>
                    @foreach($warmupPreviewTouchpoints as $tp)
                        <div class="rounded-md border border-base-300 bg-base-100 p-2.5 text-xs grid gap-1">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold uppercase">{{ $tp['touch_key'] }}</span>
                                <span class="tabular-nums opacity-75">{{ $tp['scheduled_label'] }} ({{ $tp['status'] }})</span>
                            </div>
                            <div class="font-medium">{{ $tp['subject'] }}</div>
                            <div class="opacity-75 whitespace-pre-line line-clamp-3">{{ $tp['body'] }}</div>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="flex justify-end gap-2 pt-2">
                <x-mary-button label="Cancel" type="button" wire:click="$set('showWarmupModal', false)" class="btn-outline btn-sm" />
                <x-mary-button label="Confirm & Arm Warmup" type="submit" spinner="armWarmupFromCalendar" class="btn-primary text-white btn-sm" />
            </div>
        </form>
    </x-mary-modal>
</div>
