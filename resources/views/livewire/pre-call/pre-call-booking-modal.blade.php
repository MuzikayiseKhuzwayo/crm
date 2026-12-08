<div data-slot="pre-call-booking-root">
    {{-- INLINE ACTIVE/HISTORICAL PRE-CALL BOOKINGS PANEL (LeadShow) --}}
    @if($showBookingsPanel && $bookings->isNotEmpty())
        <div class="mb-5 rounded-xl border border-base-300 bg-base-100 overflow-hidden" data-slot="pre-call-bookings-panel">
            <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-b border-base-200">
                <div class="flex items-center gap-2">
                    <x-mary-icon name="o-calendar-days" class="w-4 h-4 text-primary shrink-0" />
                    <h3 class="text-sm font-semibold text-base-content">Pre-Call Show-Up Comms</h3>
                    <span class="badge badge-sm badge-ghost tabular-nums">{{ $bookings->count() }}</span>
                </div>
                <button
                    type="button"
                    wire:click="openModal({{ $leadId }})"
                    aria-label="Book another call and arm pre-call comms"
                    class="btn btn-xs btn-outline border-base-300"
                >
                    + New Booking
                </button>
            </div>

            <div class="divide-y divide-base-200">
                @foreach($bookings as $booking)
                    @php
                        $bookingBadge = match ($booking->status) {
                            'armed' => 'bg-sky-700 text-white border-sky-700',
                            'rescheduled' => 'bg-indigo-700 text-white border-indigo-700',
                            'completed' => 'bg-emerald-700 text-white border-emerald-700',
                            'cancelled' => 'bg-amber-700 text-white border-amber-700',
                            default => 'bg-slate-600 text-white border-slate-600',
                        };
                        $localMeeting = $booking->meeting_at?->copy()->setTimezone($booking->prospect_timezone ?: 'UTC');
                    @endphp
                    <div class="p-4 space-y-3" data-slot="pre-call-booking-card">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="badge badge-sm {{ $bookingBadge }}">{{ ucfirst($booking->status) }}</span>
                                    <span class="text-sm font-semibold text-base-content tabular-nums">
                                        {{ $localMeeting?->format('D, M j Y · H:i') }} ({{ $booking->prospect_timezone }})
                                    </span>
                                </div>
                                <div class="text-xs text-base-content/75 flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <span>Attendees: {{ implode(', ', $booking->attendee_emails ?? []) }}</span>
                                    @if($booking->meeting_url)
                                        <a href="{{ $booking->meeting_url }}" target="_blank" rel="noopener noreferrer" class="link link-primary">
                                            Join Link
                                        </a>
                                    @endif
                                    @if($booking->briefing_url)
                                        <a href="{{ $booking->briefing_url }}" target="_blank" rel="noopener noreferrer" class="link link-hover">
                                            Briefing VSL
                                        </a>
                                    @endif
                                </div>
                            </div>

                            @if(in_array($booking->status, ['armed', 'rescheduled'], true))
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        wire:click="startReschedule({{ $booking->id }})"
                                        aria-label="Reschedule Pre-Call Booking #{{ $booking->id }}"
                                        class="btn btn-xs btn-outline border-base-300"
                                    >
                                        Reschedule
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="cancelBooking({{ $booking->id }})"
                                        aria-label="Cancel Pre-Call Booking #{{ $booking->id }}"
                                        data-agent-confirm="Cancels all remaining pending pre-call emails for booking #{{ $booking->id }}"
                                        class="btn btn-xs btn-outline border-red-700 text-red-700 hover:bg-red-700 hover:text-white [[data-theme=dark]_&]:border-red-400 [[data-theme=dark]_&]:text-red-300"
                                    >
                                        Cancel
                                    </button>
                                </div>
                            @endif
                        </div>

                        @if($reschedulingBookingId === $booking->id)
                            <div class="rounded-lg border border-base-300 bg-base-200/40 p-3 space-y-3">
                                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                                    <div>
                                        <label for="reschedule-at-{{ $booking->id }}" class="block text-xs font-medium text-base-content/80 mb-1">
                                            New meeting date &amp; time
                                        </label>
                                        <input
                                            id="reschedule-at-{{ $booking->id }}"
                                            type="datetime-local"
                                            wire:model="rescheduleMeetingAtLocal"
                                            class="input input-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 input-sm w-full"
                                        />
                                    </div>
                                    <div>
                                        <label for="reschedule-tz-{{ $booking->id }}" class="block text-xs font-medium text-base-content/80 mb-1">
                                            Prospect timezone
                                        </label>
                                        <select
                                            id="reschedule-tz-{{ $booking->id }}"
                                            wire:model="rescheduleTimezone"
                                            class="select select-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 select-sm w-full"
                                        >
                                            @foreach($timezoneOptions as $tz)
                                                <option value="{{ $tz['id'] }}">{{ $tz['name'] }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label for="reschedule-url-{{ $booking->id }}" class="block text-xs font-medium text-base-content/80 mb-1">
                                            Meeting URL
                                        </label>
                                        <input
                                            id="reschedule-url-{{ $booking->id }}"
                                            type="url"
                                            wire:model="rescheduleMeetingUrl"
                                            class="input input-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 input-sm w-full"
                                        />
                                    </div>
                                </div>
                                <div class="flex items-center gap-2">
                                    <button type="button" wire:click="confirmReschedule" class="btn btn-xs btn-primary text-white">
                                        Save &amp; Recalculate
                                    </button>
                                    <button type="button" wire:click="cancelReschedule" class="btn btn-xs btn-ghost">
                                        Close
                                    </button>
                                </div>
                            </div>
                        @endif

                        {{-- 4-Touchpoint Status Strip --}}
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2">
                            @foreach($booking->touchpoints as $tp)
                                @php
                                    $tpStatusLabel = match ($tp->status) {
                                        'pending' => 'Scheduled',
                                        'processing' => 'Sending',
                                        'sent' => 'Sent',
                                        'skipped' => 'Skipped',
                                        'cancelled' => 'Cancelled',
                                        'failed' => 'Failed',
                                        default => ucfirst($tp->status),
                                    };
                                    $tpBadgeClass = match ($tp->status) {
                                        'sent' => 'bg-emerald-700 text-white border-emerald-700',
                                        'pending', 'processing' => 'bg-sky-700 text-white border-sky-700',
                                        'skipped' => 'bg-slate-600 text-white border-slate-600',
                                        'cancelled' => 'bg-amber-700 text-white border-amber-700',
                                        'failed' => 'bg-red-700 text-white border-red-700',
                                        default => 'bg-slate-600 text-white border-slate-600',
                                    };
                                    $tpTime = $tp->sent_at
                                        ? $tp->sent_at->copy()->setTimezone($booking->prospect_timezone ?: 'UTC')->format('M j · H:i')
                                        : ($tp->scheduled_for
                                            ? $tp->scheduled_for->copy()->setTimezone($booking->prospect_timezone ?: 'UTC')->format('M j · H:i')
                                            : null);
                                @endphp
                                <div class="rounded-lg border border-base-200 bg-base-200/30 p-2.5 space-y-1">
                                    <div class="flex items-center justify-between gap-1">
                                        <span class="text-xs font-semibold text-base-content">{{ $tp->touchLabel() }}</span>
                                        <span class="badge badge-xs whitespace-nowrap shrink-0 {{ $tpBadgeClass }}">{{ $tpStatusLabel }}</span>
                                    </div>
                                    <div class="text-[11px] text-base-content/75 tabular-nums">
                                        @if($tpTime)
                                            {{ $tpTime }} ({{ $booking->prospect_timezone }})
                                        @elseif($tp->skip_reason)
                                            {{ str_replace('_', ' ', $tp->skip_reason) }}
                                        @else
                                            —
                                        @endif
                                    </div>
                                    @if($tp->error_message)
                                        <div class="text-[11px] text-error truncate" title="{{ $tp->error_message }}">
                                            {{ $tp->error_message }}
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- BOOK CALL & ARM COMMS MODAL --}}
    <x-mary-modal wire:model="modalOpen" title="Book Call & Arm Pre-Call Comms" subtitle="Moves Lead to Call Scheduled, halts cold outreach, and schedules the 4-touch show-up sequence" box-class="max-w-4xl">
        <div class="space-y-4">
            @if($lead)
                <div class="rounded-lg border border-base-300 bg-base-200/40 px-3 py-2 text-xs text-base-content/85 flex flex-wrap items-center justify-between gap-2">
                    <span>
                        <strong class="text-base-content">Lead:</strong> {{ $lead->title }}
                        @if($lead->organization)
                            · {{ $lead->organization->name }}
                        @endif
                    </span>
                    <span class="badge badge-xs badge-outline whitespace-nowrap shrink-0">Single-Thread RFC-5322 Sequence</span>
                </div>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div class="md:col-span-2">
                    <label for="precall-attendee-emails" class="block text-xs font-medium text-base-content/80 mb-1">
                        Attendee emails (comma or newline separated — include teammates like CFO/CTO)
                    </label>
                    <input
                        id="precall-attendee-emails"
                        type="text"
                        wire:model.live.debounce.400ms="attendeeEmailsText"
                        placeholder="founder@company.com, cto@company.com"
                        aria-invalid="{{ $errors->has('attendeeEmailsText') ? 'true' : 'false' }}"
                        class="input input-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 input-sm w-full {{ $errors->has('attendeeEmailsText') ? 'input-error' : '' }}"
                    />
                    @error('attendeeEmailsText')
                        <p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="precall-meeting-at" class="block text-xs font-medium text-base-content/80 mb-1">
                        Meeting date &amp; time (in prospect timezone)
                    </label>
                    <input
                        id="precall-meeting-at"
                        type="datetime-local"
                        wire:model.live="meetingAtLocal"
                        aria-invalid="{{ $errors->has('meetingAtLocal') ? 'true' : 'false' }}"
                        class="input input-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 input-sm w-full tabular-nums {{ $errors->has('meetingAtLocal') ? 'input-error' : '' }}"
                    />
                    @error('meetingAtLocal')
                        <p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="precall-timezone" class="block text-xs font-medium text-base-content/80 mb-1">
                        Prospect timezone
                    </label>
                    <select
                        id="precall-timezone"
                        wire:model.live="prospectTimezone"
                        class="select select-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 select-sm w-full"
                    >
                        @foreach($timezoneOptions as $tz)
                            <option value="{{ $tz['id'] }}">{{ $tz['name'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="precall-meeting-url" class="block text-xs font-medium text-base-content/80 mb-1">
                        Meeting URL (Google Meet / Zoom / Calendly)
                    </label>
                    <input
                        id="precall-meeting-url"
                        type="url"
                        wire:model.live.debounce.400ms="meetingUrl"
                        placeholder="https://meet.google.com/xxx-yyyy-zzz"
                        aria-invalid="{{ $errors->has('meetingUrl') ? 'true' : 'false' }}"
                        class="input input-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 input-sm w-full {{ $errors->has('meetingUrl') ? 'input-error' : '' }}"
                    />
                    @error('meetingUrl')
                        <p class="mt-1 text-xs text-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="precall-briefing-url" class="block text-xs font-medium text-base-content/80 mb-1">
                        Private Briefing VSL URL
                    </label>
                    <input
                        id="precall-briefing-url"
                        type="url"
                        wire:model.live.debounce.400ms="briefingUrl"
                        class="input input-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 input-sm w-full"
                    />
                </div>

                <div class="md:col-span-2">
                    <label for="precall-context" class="block text-xs font-medium text-base-content/80 mb-1">
                        Prospect context (who they are, bottleneck, target ICP / vertical)
                    </label>
                    <textarea
                        id="precall-context"
                        rows="2"
                        wire:model.live.debounce.500ms="prospectContext"
                        placeholder="e.g. Launching a new B2B vertical across East Africa and exploring owned agentic lead gen"
                        class="textarea textarea-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 textarea-sm w-full text-sm"
                    ></textarea>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                <div class="flex flex-wrap items-center gap-4">
                    <label class="inline-flex items-center gap-2 text-xs text-base-content cursor-pointer">
                        <input type="checkbox" wire:model.live="attachPdf" class="checkbox checkbox-xs" />
                        <span>Attach Service Offering PDF (if configured)</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs text-base-content cursor-pointer">
                        <input type="checkbox" wire:model.live="useLlmPolish" class="checkbox checkbox-xs" />
                        <span>Polish 1-line context via Qwen3-4B</span>
                    </label>
                </div>
                <button type="button" wire:click="refreshPreview" class="btn btn-xs btn-ghost">
                    Regenerate preview
                </button>
            </div>

            {{-- LIVE 4-TOUCHPOINT PREVIEW & EDITABLE COPY --}}
            @if(! empty($touchpointDrafts))
                <div class="space-y-3 pt-2 border-t border-base-200" data-slot="pre-call-touchpoint-preview">
                    <div class="flex items-center justify-between">
                        <h4 class="text-xs font-semibold uppercase tracking-wide text-base-content/75">
                            4-Touchpoint Sequence Preview (Editable before arming)
                        </h4>
                    </div>

                    <div class="space-y-3 max-h-[38vh] overflow-y-auto pr-1">
                        @foreach($touchpointDrafts as $key => $draft)
                            @php
                                $label = match ($key) {
                                    't_minus_7d' => 'Touch 0 · T-7d Anchor',
                                    't_minus_24h' => 'Touch 1 · T-24h VSL Briefing',
                                    't_day_of_morning' => 'Touch 2 · Day-Of Morning Check-In',
                                    't_minus_15m' => 'Touch 3 · T-15m Direct Link',
                                    default => $key,
                                };
                                $isSkipped = ($draft['status'] ?? '') === 'skipped';
                            @endphp
                            <div class="rounded-lg border border-base-300 {{ $isSkipped ? 'bg-base-200/40' : 'bg-base-100' }} p-3 space-y-2">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-xs font-semibold text-base-content">{{ $label }}</span>
                                        <span class="badge badge-xs whitespace-nowrap shrink-0 {{ $isSkipped ? 'bg-slate-600 text-white border-slate-600' : 'bg-sky-700 text-white border-sky-700' }}">
                                            {{ $isSkipped ? 'Skipped' : 'Scheduled' }}
                                        </span>
                                        @if(! $isSkipped)
                                            <span class="badge badge-xs badge-outline whitespace-nowrap shrink-0">
                                                {{ ! empty($draft['is_reply']) ? 'In-Thread Reply' : 'Thread Starter' }}
                                            </span>
                                        @endif
                                    </div>
                                    <div class="text-[11px] text-base-content/75 tabular-nums">
                                        @if($isSkipped)
                                            Reason: {{ str_replace('_', ' ', (string) ($draft['skip_reason'] ?? '')) }}
                                        @else
                                            {{ $draft['scheduled_local'] }} ({{ $prospectTimezone }}) · {{ $draft['scheduled_utc'] }}
                                        @endif
                                    </div>
                                </div>

                                @if(! $isSkipped)
                                    <div>
                                        <label for="tp-subject-{{ $key }}" class="sr-only">{{ $label }} subject</label>
                                        <input
                                            id="tp-subject-{{ $key }}"
                                            type="text"
                                            wire:model.defer="touchpointDrafts.{{ $key }}.subject"
                                            class="input input-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 input-xs w-full font-medium"
                                        />
                                    </div>
                                    <div>
                                        <label for="tp-body-{{ $key }}" class="sr-only">{{ $label }} body</label>
                                        <textarea
                                            id="tp-body-{{ $key }}"
                                            rows="4"
                                            wire:model.defer="touchpointDrafts.{{ $key }}.body"
                                            class="textarea textarea-bordered border-slate-500 [[data-theme=dark]_&]:border-slate-400 textarea-xs w-full font-mono text-xs leading-relaxed"
                                        ></textarea>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <x-slot:actions>
            <button type="button" wire:click="closeModal" class="btn btn-sm btn-ghost">
                Cancel
            </button>
            <button
                type="button"
                wire:click="armSequence"
                wire:loading.attr="disabled"
                class="btn btn-sm bg-emerald-700 text-white border-emerald-700 hover:bg-emerald-800"
            >
                Arm Pre-Call Comms
            </button>
        </x-slot:actions>
    </x-mary-modal>
</div>
