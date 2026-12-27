<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Integrations\MeetingNotes;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\MeetingOutcome;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\MeetingInboundEmailService;

class MeetingNotesConnect extends Component
{
    use AuthorizesRequests;
    use Toast;

    #[Locked]
    public string $ingestEmail = '';

    #[Locked]
    public ?string $rotatedAt = null;

    /**
     * @var array<string, array<string, mixed>>
     */
    #[Locked]
    public array $setupGuides = [];

    #[Locked]
    public int $ingestedCount = 0;

    #[Locked]
    public ?string $lastIngestedAt = null;

    #[Locked]
    public ?string $statusMessage = null;

    public string $activeGuide = 'gmail';

    public function mount(MeetingInboundEmailService $inboundEmailService): void
    {
        $this->authorize('viewAny', Setting::class);

        $this->refreshConfig($inboundEmailService);
    }

    public function rotateAddress(MeetingInboundEmailService $inboundEmailService): void
    {
        $this->authorize('update', Setting::class);

        $config = $inboundEmailService->rotateTeamToken($this->currentTeamId());
        $this->ingestEmail = $config['ingest_email'];
        $this->rotatedAt = $config['rotated_at'];
        $this->setupGuides = $config['setup_guides'];
        $this->statusMessage = 'Ingest address rotated. Update any existing Gmail, Outlook, or notetaker forwarding rules with the new address.';
        $this->success('Meeting notes ingest address rotated.');
    }

    public function selectGuide(string $guide): void
    {
        if (array_key_exists($guide, $this->setupGuides)) {
            $this->activeGuide = $guide;
        }
    }

    protected function refreshConfig(MeetingInboundEmailService $inboundEmailService): void
    {
        $teamId = $this->currentTeamId();
        $config = $inboundEmailService->getOrCreateTeamConfig($teamId);

        $this->ingestEmail = $config['ingest_email'];
        $this->rotatedAt = $config['rotated_at'];
        $this->setupGuides = $config['setup_guides'];

        $query = MeetingOutcome::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('source_provider', MeetingOutcome::PROVIDER_EMAIL_FORWARD);

        if ($teamId !== null) {
            $query->where('team_id', $teamId);
        }

        $this->ingestedCount = (int) (clone $query)->count();
        $latest = (clone $query)->orderByDesc('created_at')->first();
        $this->lastIngestedAt = $latest?->created_at?->diffForHumans();
    }

    protected function currentTeamId(): ?int
    {
        if (! config('laravel-crm.teams')) {
            return null;
        }

        $user = auth()->user();
        if (! $user) {
            return null;
        }

        $teamId = $user->currentTeam->id ?? $user->current_team_id ?? $user->current_crm_team_id ?? null;

        return $teamId !== null ? (int) $teamId : null;
    }

    public function render()
    {
        return view('laravel-crm::livewire.settings.integrations.meeting-notes.meeting-notes-connect')
            ->layout('laravel-crm::layouts.app');
    }
}
