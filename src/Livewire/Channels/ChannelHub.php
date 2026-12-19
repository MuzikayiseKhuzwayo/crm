<?php

namespace VentureDrake\LaravelCrm\Livewire\Channels;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Jobs\ClassifyOutreachCandidatesJob;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\ChannelConnectorService;
use VentureDrake\LaravelCrm\Services\ChannelHealthPlaybookService;
use VentureDrake\LaravelCrm\Services\ChannelIdentityService;
use VentureDrake\LaravelCrm\Services\ChannelVerificationService;
use VentureDrake\LaravelCrm\Services\EmailCrossWarmupService;
use VentureDrake\LaravelCrm\Services\EmailHistoryBackfillService;
use VentureDrake\LaravelCrm\Services\SocialWarmupService;
use VentureDrake\LaravelCrm\Services\Treg\TregClient;

class ChannelHub extends Component
{
    use AuthorizesRequests;
    use Toast;

    #[Url(as: 'tab')]
    public string $activeTab = 'health';

    #[Url(as: 'identity')]
    public ?int $selectedIdentityId = null;

    public string $activityPlatform = 'all';

    public string $activityDirection = 'all';

    public string $activitySearch = '';

    /** @var array<int, string> */
    public array $socialProfileUrls = [];

    /** @var array<int, string> */
    public array $classificationContexts = [];

    public bool $showAddVentureForm = false;

    public string $newVentureName = '';

    public string $newVentureContext = '';

    public function mount(ChannelIdentityService $identityService): void
    {
        $teamId = $this->currentTeamId();
        $hasAny = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->exists();

        if (! $hasAny) {
            $identityService->syncAndScoreAll($teamId);
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['health', 'discovery', 'accounts', 'warmup', 'activity', 'identity'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function toggleAddVentureForm(): void
    {
        $this->showAddVentureForm = ! $this->showAddVentureForm;
    }

    public function saveClassificationContext(int $identityId): void
    {
        $identity = ChannelIdentity::findOrFail($identityId);
        $this->authorize('update', $identity);

        $context = trim((string) ($this->classificationContexts[$identityId] ?? ''));
        $metadata = is_array($identity->metadata) ? $identity->metadata : [];

        if ($context !== '') {
            $metadata['classification_context'] = mb_substr($context, 0, 1000, 'UTF-8');
        } else {
            unset($metadata['classification_context']);
        }

        $identity->update([
            'metadata' => $metadata !== [] ? $metadata : null,
        ]);

        $this->classificationContexts[$identityId] = $metadata['classification_context'] ?? '';
        $this->success("Saved AI classification context for {$identity->name}.");
    }

    public function createVentureIdentity(): void
    {
        $this->authorize('create', ChannelIdentity::class);

        $validated = $this->validate([
            'newVentureName' => ['required', 'string', 'max:120'],
            'newVentureContext' => ['nullable', 'string', 'max:1000'],
        ]);

        $teamId = $this->currentTeamId();
        $name = trim((string) $validated['newVentureName']);
        $slug = ChannelIdentity::normalizeSlug($name);
        $context = trim((string) ($validated['newVentureContext'] ?? ''));

        $existing = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->where('slug', $slug)
            ->first();

        if ($existing) {
            $metadata = is_array($existing->metadata) ? $existing->metadata : [];
            if ($context !== '') {
                $metadata['classification_context'] = $context;
            }
            $existing->update([
                'name' => $name,
                'metadata' => $metadata !== [] ? $metadata : null,
            ]);
            $this->classificationContexts[$existing->id] = $metadata['classification_context'] ?? '';
            $this->success("Updated venture identity {$existing->name}.");
        } else {
            $created = ChannelIdentity::create([
                'external_id' => (string) Str::uuid(),
                'team_id' => $teamId,
                'name' => $name,
                'slug' => $slug,
                'metadata' => $context !== '' ? ['classification_context' => $context] : null,
            ]);
            $this->classificationContexts[$created->id] = $context;
            $this->success("Created venture identity {$created->name}.");
        }

        $this->newVentureName = '';
        $this->newVentureContext = '';
        $this->showAddVentureForm = false;
    }

    public function startTouchpointSweep(EmailHistoryBackfillService $emailBackfillService): void
    {
        $this->authorize('create', EmailAccount::class);

        $teamId = $this->currentTeamId();
        $now = now();

        $signaled = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->update(['discovery_sweep_requested_at' => $now]);

        $emailSummary = $emailBackfillService->backfill([
            'team_id' => $teamId,
            'since' => '90d',
            'limit' => 200,
            'discover_unmatched' => true,
        ]);

        if (($emailSummary['discovered'] ?? 0) > 0) {
            ClassifyOutreachCandidatesJob::dispatch($teamId);
        }

        $this->success(sprintf(
            'Touchpoint sweep started: %d social account(s) signaled, %d email contact(s) discovered.',
            $signaled,
            (int) ($emailSummary['discovered'] ?? 0)
        ));
    }

    public function selectIdentity(?int $identityId): void
    {
        $this->selectedIdentityId = $identityId;
    }

    public function refreshIdentities(ChannelIdentityService $identityService): void
    {
        $this->authorize('viewAny', EmailAccount::class);

        $identities = $identityService->syncAndScoreAll($this->currentTeamId());
        $this->success("Refreshed {$identities->count()} channel identities and composite reputation scores.");
    }

    public function syncEmailConnector(int $emailAccountId, ChannelConnectorService $connectorService): void
    {
        $this->authorize('create', EmailAccount::class);

        $account = EmailAccount::findOrFail($emailAccountId);
        $result = $connectorService->syncEmailAccount($account);

        if ($result['ok']) {
            $this->success($result['message']);
        } else {
            $this->warning($result['message']);
        }
    }

    public function syncSocialConnector(int $socialHealthId, ChannelConnectorService $connectorService): void
    {
        $this->authorize('create', EmailAccount::class);

        $social = SocialAccountHealth::findOrFail($socialHealthId);
        $result = $connectorService->enqueueSocialSync($social);
        $this->success($result['message']);
    }

    public function verifySocialChannel(int $socialHealthId, ChannelVerificationService $verificationService, bool $force = false): void
    {
        $this->authorize('create', EmailAccount::class);

        $social = SocialAccountHealth::findOrFail($socialHealthId);
        $input = isset($this->socialProfileUrls[$socialHealthId]) && trim((string) $this->socialProfileUrls[$socialHealthId]) !== ''
            ? trim((string) $this->socialProfileUrls[$socialHealthId])
            : null;

        $result = $verificationService->verifyAndAuditSocialAccount($social, $input, $force);

        if ($result['ok']) {
            $this->success($result['message']);
        } else {
            $this->warning($result['message']);
        }
    }

    public function toggleCrossWarmup(int $emailAccountId): void
    {
        $this->authorize('create', EmailAccount::class);

        $account = EmailAccount::findOrFail($emailAccountId);
        $next = ! (bool) $account->cross_warmup_enabled;
        $account->update(['cross_warmup_enabled' => $next]);

        $this->success($next
            ? "Enabled cross-inbox warmup for {$account->from_email}."
            : "Paused cross-inbox warmup for {$account->from_email}.");
    }

    public function runCrossWarmupNow(EmailCrossWarmupService $service): void
    {
        $this->authorize('create', EmailAccount::class);

        $summary = $service->runCycle($this->currentTeamId());
        $this->success(sprintf(
            'Cross-inbox warmup cycle: %d sent, %d replies, %d skipped, %d failed.',
            $summary['sent'],
            $summary['replies_sent'],
            $summary['skipped'],
            $summary['failed'],
        ));
    }

    public function toggleSocialWarmup(int $socialHealthId): void
    {
        $this->authorize('create', EmailAccount::class);

        $social = SocialAccountHealth::findOrFail($socialHealthId);
        $next = ! (bool) $social->warmup_enabled;

        $social->update([
            'warmup_enabled' => $next,
            'warmup_started_at' => $next ? ($social->warmup_started_at ?? now()) : $social->warmup_started_at,
            'warmup_stage' => $next ? max(1, (int) ($social->warmup_stage ?: 1)) : (int) ($social->warmup_stage ?: 1),
        ]);

        $this->success($next
            ? "Enabled social warmup (Stage {$social->fresh()->warmup_stage}) for {$social->platform} / {$social->account_key}."
            : "Disabled social warmup for {$social->platform} / {$social->account_key}.");
    }

    public function toggleSocialEnforcementMode(int $socialHealthId): void
    {
        $this->authorize('create', EmailAccount::class);

        $social = SocialAccountHealth::findOrFail($socialHealthId);
        $nextMode = $social->mode === SocialAccountHealth::MODE_ENFORCED
            ? SocialAccountHealth::MODE_ADVISORY
            : SocialAccountHealth::MODE_ENFORCED;

        $social->update(['mode' => $nextMode]);
        $this->success("Updated {$social->platform} / {$social->account_key} pacing mode to {$nextMode}.");
    }

    public function runWarmupTickNow(SocialWarmupService $warmupService, ChannelIdentityService $identityService): void
    {
        $this->authorize('create', EmailAccount::class);

        $summary = $warmupService->tickAll($this->currentTeamId());
        $identityService->syncAndScoreAll($this->currentTeamId());

        $this->success(sprintf(
            'Warmup tick complete: %d social accounts checked, %d advanced.',
            $summary['checked'],
            $summary['advanced'],
        ));
    }

    public function togglePublicProof(int $identityId): void
    {
        $identity = ChannelIdentity::findOrFail($identityId);
        $this->authorize('update', $identity);

        $next = ! (bool) $identity->public_proof_enabled;
        if ($next) {
            $identity->ensureSigningSecret();
        }
        $identity->update(['public_proof_enabled' => $next]);

        $this->success($next
            ? "Public verifiable proof enabled for {$identity->name}."
            : "Public verifiable proof disabled for {$identity->name}.");
    }

    public function rotateProofSecret(int $identityId): void
    {
        $identity = ChannelIdentity::findOrFail($identityId);
        $this->authorize('update', $identity);

        $identity->rotateSigningSecret();
        $this->success("Rotated HMAC-SHA256 signing secret for {$identity->name}.");
    }

    protected function currentTeamId(): ?int
    {
        $user = auth()->user();

        if ($user && isset($user->current_team_id) && $user->current_team_id) {
            return (int) $user->current_team_id;
        }

        return null;
    }

    /**
     * @return Collection<int, OutreachActivity>
     */
    protected function recentActivities(?int $teamId): Collection
    {
        $query = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with(['lead', 'person'])
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'));

        if ($this->activityPlatform !== 'all') {
            $query->where('platform', $this->activityPlatform);
        }

        if ($this->activityDirection !== 'all') {
            $query->where('direction', $this->activityDirection);
        }

        if ($this->selectedIdentityId !== null) {
            $emailKeys = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('channel_identity_id', $this->selectedIdentityId)
                ->pluck('from_email')
                ->all();
            $socialKeys = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('channel_identity_id', $this->selectedIdentityId)
                ->pluck('account_key')
                ->all();
            $keys = array_values(array_unique(array_merge($emailKeys, $socialKeys)));
            if ($keys !== []) {
                $query->whereIn('account_key', $keys);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (trim($this->activitySearch) !== '') {
            $needle = '%'.trim($this->activitySearch).'%';
            $query->where(function ($q) use ($needle) {
                $q->where('body', 'like', $needle)
                    ->orWhere('sender_handle', 'like', $needle)
                    ->orWhere('account_key', 'like', $needle);
            });
        }

        return $query->orderByDesc('occurred_at')->orderByDesc('id')->limit(50)->get();
    }

    public function render(
        ChannelConnectorService $connectorService,
        ChannelHealthPlaybookService $playbookService
    ) {
        $teamId = $this->currentTeamId();

        $identities = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->withCount(['emailAccounts', 'emailDomainHealths', 'socialAccountHealths'])
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->orderByDesc('composite_score')
            ->orderBy('name')
            ->get();

        $connectors = $connectorService->connectorSnapshot($teamId, $this->selectedIdentityId);

        $domains = EmailDomainHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($this->selectedIdentityId !== null, fn ($q) => $q->where('channel_identity_id', $this->selectedIdentityId))
            ->orderBy('score')
            ->get();

        $socials = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($this->selectedIdentityId !== null, fn ($q) => $q->where('channel_identity_id', $this->selectedIdentityId))
            ->orderBy('score')
            ->get();

        $dnsSnippetsByDomain = [];
        foreach ($domains as $domain) {
            $snippets = $playbookService->dnsRemediationSnippets($domain);
            if ($snippets !== []) {
                $dnsSnippetsByDomain[$domain->id] = ['domain' => $domain, 'snippets' => $snippets];
            }
        }

        $socialPlaybooks = [];
        $warmupService = app(SocialWarmupService::class);
        foreach ($socials as $social) {
            if (! array_key_exists($social->id, $this->socialProfileUrls)) {
                $this->socialProfileUrls[$social->id] = (string) ($social->profile_url ?: '');
            }
            $socialPlaybooks[$social->id] = [
                'social' => $social,
                'stage_policy' => SocialWarmupService::stagePolicy((int) ($social->warmup_stage ?: 1)),
                'warmup_progress' => $warmupService->warmupProgress($social),
                'verification' => is_array($social->details['verification'] ?? null) ? $social->details['verification'] : null,
                'items' => $playbookService->socialPlaybook($social),
            ];
        }

        $warmupLogs = ChannelWarmupLog::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        foreach ($identities as $identity) {
            if (! array_key_exists($identity->id, $this->classificationContexts)) {
                $meta = is_array($identity->metadata) ? $identity->metadata : [];
                $this->classificationContexts[$identity->id] = is_string($meta['classification_context'] ?? null)
                    ? $meta['classification_context']
                    : '';
            }
        }

        $discoveryBase = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'));

        $discoveryRaw = (clone $discoveryBase)
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status')
            ->all();

        $lastSweepRequestedAt = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->whereNotNull('discovery_sweep_requested_at')
            ->max('discovery_sweep_requested_at');

        $discoverySummary = [
            'pending_triage' => (int) ($discoveryRaw[OutreachContactCandidate::STATUS_PENDING_TRIAGE] ?? 0),
            'promoted_lead' => (int) ($discoveryRaw[OutreachContactCandidate::STATUS_PROMOTED_LEAD] ?? 0),
            'saved_contact' => (int) ($discoveryRaw[OutreachContactCandidate::STATUS_SAVED_CONTACT] ?? 0),
            'ignored' => (int) ($discoveryRaw[OutreachContactCandidate::STATUS_IGNORED] ?? 0),
            'last_sweep_requested_at' => $lastSweepRequestedAt,
        ];

        return view('laravel-crm::livewire.channels.channel-hub', [
            'identities' => $identities,
            'connectors' => $connectors,
            'dnsSnippetsByDomain' => $dnsSnippetsByDomain,
            'socialPlaybooks' => $socialPlaybooks,
            'warmupLogs' => $warmupLogs,
            'discoverySummary' => $discoverySummary,
            'tregConfigured' => app(TregClient::class)->isConfigured(),
            'emailWarmupSeedPoolCount' => count((array) config('laravel-crm.email_warmup_seed_pool', [])),
            'activities' => $this->activeTab === 'activity' ? $this->recentActivities($teamId) : collect(),
        ]);
    }
}
