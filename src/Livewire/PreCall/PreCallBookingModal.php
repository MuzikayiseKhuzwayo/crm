<?php

namespace VentureDrake\LaravelCrm\Livewire\PreCall;

use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\PreCallBooking;
use VentureDrake\LaravelCrm\Models\PreCallTouchpoint;
use VentureDrake\LaravelCrm\Services\PreCallSequenceService;

class PreCallBookingModal extends Component
{
    use AuthorizesRequests;
    use Toast;

    public ?int $leadId = null;

    public bool $showBookingsPanel = true;

    public bool $modalOpen = false;

    public string $attendeeEmailsText = '';

    public string $meetingAtLocal = '';

    public string $prospectTimezone = 'Africa/Johannesburg';

    public string $meetingUrl = '';

    public string $briefingUrl = PreCallBooking::DEFAULT_BRIEFING_URL;

    public string $prospectContext = '';

    public bool $attachPdf = true;

    public bool $useLlmPolish = false;

    /** @var array<string, array{subject: string, body: string, status: string, skip_reason: ?string, is_reply: bool, scheduled_local: ?string, scheduled_utc: ?string}> */
    public array $touchpointDrafts = [];

    public ?int $reschedulingBookingId = null;

    public string $rescheduleMeetingAtLocal = '';

    public string $rescheduleTimezone = 'Africa/Johannesburg';

    public string $rescheduleMeetingUrl = '';

    public function mount(?Lead $lead = null, bool $showBookingsPanel = true): void
    {
        $this->showBookingsPanel = $showBookingsPanel;
        $this->prospectTimezone = (string) config('laravel-crm.pre_call.default_timezone', 'Africa/Johannesburg');
        $this->briefingUrl = (string) config('laravel-crm.pre_call.default_briefing_url', PreCallBooking::DEFAULT_BRIEFING_URL);

        if ($lead && $lead->exists) {
            $this->leadId = $lead->id;
            $this->hydrateFormFromLead($lead);
        }
    }

    #[On('open-pre-call-booking-modal')]
    public function openModal(?int $leadId = null, ?string $prefillContext = null, ?string $prefillEmail = null): void
    {
        if ($leadId !== null) {
            $this->leadId = $leadId;
        }

        $lead = $this->resolvedLead();
        if (! $lead) {
            $this->error('Unable to open Pre-Call Comms modal: lead not found.');

            return;
        }

        $this->hydrateFormFromLead($lead, $prefillContext, $prefillEmail);
        $this->refreshPreview();
        $this->modalOpen = true;
    }

    public function closeModal(): void
    {
        $this->modalOpen = false;
    }

    public function updated(string $property): void
    {
        if (in_array($property, [
            'attendeeEmailsText',
            'meetingAtLocal',
            'prospectTimezone',
            'meetingUrl',
            'briefingUrl',
            'prospectContext',
            'attachPdf',
            'useLlmPolish',
        ], true)) {
            $this->refreshPreview();
        }
    }

    public function refreshPreview(): void
    {
        $lead = $this->resolvedLead();
        if (! $lead || trim($this->meetingAtLocal) === '') {
            return;
        }

        $this->authorize('view', $lead);

        try {
            $service = app(PreCallSequenceService::class);
            $preview = $service->previewTouchpoints($lead, [
                'attendee_emails' => $service->normalizeEmails($this->attendeeEmailsText),
                'meeting_at' => $this->meetingAtLocal,
                'prospect_timezone' => $this->prospectTimezone,
                'meeting_url' => $this->meetingUrl ?: 'https://meet.google.com/pending-link',
                'briefing_url' => $this->briefingUrl ?: PreCallBooking::DEFAULT_BRIEFING_URL,
                'prospect_context' => $this->prospectContext,
                'attach_service_offering_pdf' => $this->attachPdf,
                'use_llm_polish' => $this->useLlmPolish,
            ]);

            $drafts = [];
            foreach ($preview['touchpoints'] as $key => $tp) {
                $scheduledUtc = $tp['scheduled_for'] ?? null;
                $drafts[$key] = [
                    'subject' => (string) $tp['subject'],
                    'body' => (string) $tp['body'],
                    'status' => (string) $tp['status'],
                    'skip_reason' => $tp['skip_reason'],
                    'is_reply' => (bool) $tp['is_reply'],
                    'scheduled_local' => $scheduledUtc
                        ? $scheduledUtc->copy()->setTimezone($this->prospectTimezone)->format('D, M j · H:i')
                        : null,
                    'scheduled_utc' => $scheduledUtc
                        ? $scheduledUtc->copy()->utc()->format('Y-m-d H:i \U\T\C')
                        : null,
                ];
            }

            $this->touchpointDrafts = $drafts;
        } catch (\Throwable) {
            // Keep prior preview while user is mid-edit on date/time input.
        }
    }

    public function armSequence(): void
    {
        $this->validate([
            'attendeeEmailsText' => ['required', 'string'],
            'meetingAtLocal' => ['required', 'date'],
            'prospectTimezone' => ['required', 'string', 'timezone'],
            'meetingUrl' => ['required', 'url', 'max:2048'],
            'briefingUrl' => ['nullable', 'url', 'max:2048'],
            'prospectContext' => ['nullable', 'string', 'max:4000'],
        ]);

        $lead = $this->resolvedLead();
        if (! $lead) {
            $this->error('Lead not found.');

            return;
        }

        $this->authorize('update', $lead);

        $service = app(PreCallSequenceService::class);
        $emails = $service->normalizeEmails($this->attendeeEmailsText);
        if ($emails === []) {
            $this->addError('attendeeEmailsText', 'Enter at least one valid email address.');

            return;
        }

        $overrides = [];
        foreach ($this->touchpointDrafts as $key => $draft) {
            $overrides[$key] = [
                'subject' => $draft['subject'] ?? '',
                'body' => $draft['body'] ?? '',
            ];
        }

        $booking = $service->bookCall($lead, [
            'attendee_emails' => $emails,
            'meeting_at' => $this->meetingAtLocal,
            'prospect_timezone' => $this->prospectTimezone,
            'meeting_url' => $this->meetingUrl,
            'briefing_url' => $this->briefingUrl ?: PreCallBooking::DEFAULT_BRIEFING_URL,
            'prospect_context' => $this->prospectContext,
            'attach_service_offering_pdf' => $this->attachPdf,
            'use_llm_polish' => false,
            'touchpoint_overrides' => $overrides,
        ]);

        $armedCount = $booking->touchpoints->where('status', PreCallTouchpoint::STATUS_PENDING)->count();
        $this->modalOpen = false;
        $this->success("Call booked & {$armedCount} pre-call touchpoints armed. Lead moved to Call Scheduled and cold outreach halted.");
        $this->dispatch('pre-call-booking-armed', bookingId: $booking->id);
        $this->dispatch('task-updated');
        $this->dispatch('activity-logged');
    }

    public function startReschedule(int $bookingId): void
    {
        $booking = PreCallBooking::find($bookingId);
        if (! $booking) {
            return;
        }

        $this->reschedulingBookingId = $booking->id;
        $this->rescheduleTimezone = $booking->prospect_timezone ?: 'Africa/Johannesburg';
        $this->rescheduleMeetingAtLocal = $booking->meeting_at
            ->copy()
            ->setTimezone($this->rescheduleTimezone)
            ->format('Y-m-d\TH:i');
        $this->rescheduleMeetingUrl = $booking->meeting_url;
    }

    public function cancelReschedule(): void
    {
        $this->reschedulingBookingId = null;
    }

    public function confirmReschedule(): void
    {
        $this->validate([
            'rescheduleMeetingAtLocal' => ['required', 'date'],
            'rescheduleTimezone' => ['required', 'string', 'timezone'],
            'rescheduleMeetingUrl' => ['required', 'url', 'max:2048'],
        ]);

        $booking = PreCallBooking::with('lead')->find($this->reschedulingBookingId);
        if (! $booking) {
            $this->reschedulingBookingId = null;

            return;
        }

        if ($booking->lead) {
            $this->authorize('update', $booking->lead);
        }

        app(PreCallSequenceService::class)->rescheduleBooking($booking, [
            'meeting_at' => $this->rescheduleMeetingAtLocal,
            'prospect_timezone' => $this->rescheduleTimezone,
            'meeting_url' => $this->rescheduleMeetingUrl,
        ]);

        $this->reschedulingBookingId = null;
        $this->success('Booking rescheduled and all pending touchpoints recalculated.');
        $this->dispatch('activity-logged');
    }

    public function cancelBooking(int $bookingId): void
    {
        $booking = PreCallBooking::with('lead')->find($bookingId);
        if (! $booking) {
            return;
        }

        if ($booking->lead) {
            $this->authorize('update', $booking->lead);
        }

        app(PreCallSequenceService::class)->cancelBooking($booking, 'Cancelled from CRM UI');
        $this->success('Pre-call booking cancelled and all pending emails stopped.');
        $this->dispatch('activity-logged');
    }

    /**
     * @return Collection<int, PreCallBooking>
     */
    public function getBookingsProperty(): Collection
    {
        if (! $this->leadId) {
            return collect();
        }

        return PreCallBooking::query()
            ->where('lead_id', $this->leadId)
            ->with('touchpoints')
            ->orderByDesc('meeting_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function getTimezoneOptionsProperty(): array
    {
        return [
            ['id' => 'Africa/Johannesburg', 'name' => 'Africa/Johannesburg (SAST)'],
            ['id' => 'Asia/Muscat', 'name' => 'Asia/Muscat (Oman / GST)'],
            ['id' => 'Asia/Dubai', 'name' => 'Asia/Dubai (GST)'],
            ['id' => 'Africa/Nairobi', 'name' => 'Africa/Nairobi (EAT)'],
            ['id' => 'Africa/Lagos', 'name' => 'Africa/Lagos (WAT)'],
            ['id' => 'Europe/London', 'name' => 'Europe/London (GMT/BST)'],
            ['id' => 'Europe/Stockholm', 'name' => 'Europe/Stockholm (CET/CEST)'],
            ['id' => 'America/New_York', 'name' => 'America/New_York (ET)'],
            ['id' => 'America/Chicago', 'name' => 'America/Chicago (CT)'],
            ['id' => 'America/Los_Angeles', 'name' => 'America/Los_Angeles (PT)'],
            ['id' => 'UTC', 'name' => 'UTC'],
        ];
    }

    protected function resolvedLead(): ?Lead
    {
        if (! $this->leadId) {
            return null;
        }

        return Lead::with(['person', 'organization'])->find($this->leadId);
    }

    protected function hydrateFormFromLead(Lead $lead, ?string $prefillContext = null, ?string $prefillEmail = null): void
    {
        $emails = [];
        if ($prefillEmail && trim($prefillEmail) !== '') {
            $emails[] = trim($prefillEmail);
        }

        $primaryEmail = $lead->getPrimaryEmail();
        if ($primaryEmail && ! empty($primaryEmail->address)) {
            $emails[] = trim((string) $primaryEmail->address);
        }

        $this->attendeeEmailsText = implode(', ', array_values(array_unique($emails)));
        $this->prospectTimezone = (string) config('laravel-crm.pre_call.default_timezone', 'Africa/Johannesburg');
        $this->meetingAtLocal = Carbon::now($this->prospectTimezone)
            ->addDays(2)
            ->setTime(14, 0)
            ->format('Y-m-d\TH:i');
        $this->briefingUrl = (string) config('laravel-crm.pre_call.default_briefing_url', PreCallBooking::DEFAULT_BRIEFING_URL);
        $this->prospectContext = $prefillContext !== null
            ? trim($prefillContext)
            : trim((string) ($lead->description ?? ''));
        $this->attachPdf = true;
    }

    public function render()
    {
        return view('laravel-crm::livewire.pre-call.pre-call-booking-modal', [
            'lead' => $this->resolvedLead(),
            'bookings' => $this->bookings,
            'timezoneOptions' => $this->timezoneOptions,
        ]);
    }
}
