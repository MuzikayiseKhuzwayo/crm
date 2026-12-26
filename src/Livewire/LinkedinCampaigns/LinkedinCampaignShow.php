<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Jobs\GenerateOutreachAssetJob;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\Traits\GeneratesExtensionApiToken;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\Traits\HasSequenceAndSafetyForm;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\LinkedinMessageRenderer;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;
use VentureDrake\LaravelCrm\Services\Opportunities\OpportunityReplyTrackerService;
use VentureDrake\LaravelCrm\Services\Opportunities\RedditGuardrailService;
use VentureDrake\LaravelCrm\Services\Opportunities\RedditWarmHandoffService;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;
use VentureDrake\LaravelCrm\Services\OutreachAssetReadinessService;

class LinkedinCampaignShow extends Component
{
    use AuthorizesRequests;
    use GeneratesExtensionApiToken;
    use HasSequenceAndSafetyForm;
    use Toast;
    use WithPagination;

    public LinkedinCampaign $campaign;

    #[Url]
    public string $activeTab = 'recipients';

    #[Url]
    public string $recipientStatus = '';

    #[Url]
    public string $recipientSearch = '';

    // Inline personalized opener editing
    public ?int $editingRecipientId = null;

    public string $editingOpener = '';

    // Message preview modal
    public bool $showMessagePreviewModal = false;

    public string $previewRecipientName = '';

    public string $previewStepLabel = '';

    public string $previewRenderedBody = '';

    public bool $previewTruncated = false;

    public int $previewMaxLength = 300;

    // Bulk Enroll Leads modal
    public bool $showEnrollModal = false;

    public ?int $enrollLeadSourceId = null;

    public ?int $enrollLabelId = null;

    public string $enrollRelayStatus = '';

    public string $enrollSearch = '';

    // Reddit HITL Copilot state
    /** @var array<int, string> */
    public array $redditDrafts = [];

    /** @var array<int, string> */
    public array $redditCommentUrls = [];

    public function mount(LinkedinCampaign $campaign, LinkedinOutreachService $outreachService): void
    {
        $outreachService->reclaimTeamExpiredLeases($campaign->team_id);
        $this->campaign = $campaign;
        $this->fillFormFromCampaign($campaign);

        if ($campaign->isHitlOnlyPlatform() && $this->activeTab === 'recipients') {
            $this->activeTab = 'copilot';
        }
    }

    public function updatedRecipientStatus(): void
    {
        $this->resetPage();
    }

    public function updatedRecipientSearch(): void
    {
        $this->resetPage();
    }

    public function recipientStatuses(): array
    {
        return [
            ['id' => LinkedinCampaignRecipient::STATUS_QUEUED, 'name' => 'Queued'],
            ['id' => LinkedinCampaignRecipient::STATUS_LEASED, 'name' => 'Leased'],
            ['id' => LinkedinCampaignRecipient::STATUS_CONNECT_SENT, 'name' => 'Connect Sent'],
            ['id' => LinkedinCampaignRecipient::STATUS_CONNECTED, 'name' => 'Connected'],
            ['id' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE, 'name' => 'In Sequence'],
            ['id' => LinkedinCampaignRecipient::STATUS_REPLIED, 'name' => 'Replied'],
            ['id' => LinkedinCampaignRecipient::STATUS_COMPLETED, 'name' => 'Completed'],
            ['id' => LinkedinCampaignRecipient::STATUS_SKIPPED, 'name' => 'Skipped'],
            ['id' => LinkedinCampaignRecipient::STATUS_FAILED, 'name' => 'Failed'],
        ];
    }

    public function relayStatusOptions(): array
    {
        return [
            ['id' => 'active', 'name' => 'Relay Active'],
            ['id' => 'standby', 'name' => 'Standby'],
            ['id' => 'engaged', 'name' => 'Engaged'],
            ['id' => 'fallen_off', 'name' => 'Fallen Off'],
            ['id' => 'disqualified', 'name' => 'Disqualified'],
        ];
    }

    public function recipients(): LengthAwarePaginator
    {
        return $this->campaign->recipients()
            ->with(['lead.organization', 'lead.person', 'person.organization'])
            ->when($this->recipientStatus !== '', fn (Builder $q) => $q->where('status', $this->recipientStatus))
            ->when($this->recipientSearch !== '', function (Builder $q) {
                $term = "%{$this->recipientSearch}%";
                $q->where(function (Builder $sub) use ($term) {
                    $sub->where('linkedin_url', 'like', $term)
                        ->orWhere('normalized_linkedin_slug', 'like', $term)
                        ->orWhere('profile_url', 'like', $term)
                        ->orWhere('normalized_handle', 'like', $term)
                        ->orWhere('personalized_opener', 'like', $term)
                        ->orWhereHas('lead', fn (Builder $lq) => $lq->where('title', 'like', $term));
                });
            })
            ->orderByDesc('id')
            ->paginate(25);
    }

    public function toggleStatus(): void
    {
        $this->authorize('update', $this->campaign);

        if ($this->campaign->isCircuitBroken()) {
            $this->warning('Reset the circuit breaker before activating this campaign.');

            return;
        }

        $newStatus = $this->campaign->isActive()
            ? LinkedinCampaign::STATUS_PAUSED
            : LinkedinCampaign::STATUS_ACTIVE;

        $this->campaign->update(['status' => $newStatus]);
        $this->campaign->refresh();
        $this->status = $this->campaign->status;

        $this->success(
            $newStatus === LinkedinCampaign::STATUS_ACTIVE
                ? 'Campaign activated.'
                : 'Campaign paused.'
        );
    }

    public function resetCircuitBreaker(bool $resume = true): void
    {
        $this->authorize('update', $this->campaign);

        $this->campaign = app(LinkedinOutreachService::class)
            ->resetCampaignCircuitBreaker($this->campaign, $resume);
        $this->status = $this->campaign->status;

        $this->success($resume ? 'Circuit breaker reset and campaign resumed.' : 'Circuit breaker reset (campaign paused).');
    }

    public function saveSequence(): void
    {
        $this->authorize('update', $this->campaign);

        $this->validate($this->sequenceValidationRules());

        $this->campaign->update([
            'sequence_steps' => $this->normalizedSequenceSteps(),
        ]);

        $this->campaign->refresh();
        $this->fillFormFromCampaign($this->campaign);

        $this->success('Sequence steps saved.');
    }

    public function saveSettings(): void
    {
        $this->authorize('update', $this->campaign);

        $this->validate($this->safetyValidationRules());

        $this->campaign->update([
            'name' => $this->name,
            'platform' => $this->platform,
            'account_key' => trim($this->account_key) ?: 'default',
            'brand_persona' => trim($this->brand_persona) !== '' ? trim($this->brand_persona) : null,
            'community_url' => trim($this->community_url) !== '' ? trim($this->community_url) : null,
            'reply_booking_url' => trim($this->reply_booking_url) !== '' ? trim($this->reply_booking_url) : null,
            'reply_knowledge_snippet' => trim($this->reply_knowledge_snippet) !== '' ? trim($this->reply_knowledge_snippet) : null,
            'asset_modal_eyebrow' => trim($this->asset_modal_eyebrow) !== '' ? trim($this->asset_modal_eyebrow) : null,
            'asset_modal_hook' => trim($this->asset_modal_hook) !== '' ? trim($this->asset_modal_hook) : null,
            'asset_modal_body' => trim($this->asset_modal_body) !== '' ? trim($this->asset_modal_body) : null,
            'asset_modal_cta' => trim($this->asset_modal_cta) !== '' ? trim($this->asset_modal_cta) : null,
            'asset_modal_reassurance' => trim($this->asset_modal_reassurance) !== '' ? trim($this->asset_modal_reassurance) : null,
            'asset_modal_delay_seconds' => $this->asset_modal_delay_seconds !== null && $this->asset_modal_delay_seconds > 0 ? (int) $this->asset_modal_delay_seconds : null,
            'brand_kit_json' => $this->normalizedBrandKitJson(),
            'asset_blueprint_json' => $this->normalizedAssetBlueprintJson(),
            'warmup_enabled' => $this->warmup_enabled,
            'warmup_cap_percent' => $this->warmup_cap_percent,
            'daily_connect_limit' => $this->daily_connect_limit,
            'daily_dm_limit' => $this->daily_dm_limit,
            'weekly_dm_limit' => $this->weekly_dm_limit,
            'weekly_connect_limit' => $this->weekly_connect_limit,
            'daily_follow_limit' => $this->daily_follow_limit,
            'daily_like_limit' => $this->daily_like_limit,
            'daily_comment_limit' => $this->daily_comment_limit,
            'min_delay_seconds' => $this->min_delay_seconds,
            'max_delay_seconds' => $this->max_delay_seconds,
            'active_days' => array_values(array_unique(array_map('intval', $this->active_days))),
            'active_start_hour' => $this->active_start_hour,
            'active_end_hour' => $this->active_end_hour,
            'timezone' => $this->timezone,
        ]);

        $this->campaign->refresh();

        $this->success('Safety caps and schedule updated.');
    }

    // --- Inline Opener Editing ---

    public function startEditingOpener(int $recipientId): void
    {
        $recipient = $this->campaign->recipients()->find($recipientId);

        if (! $recipient) {
            return;
        }

        $this->editingRecipientId = $recipient->id;
        $this->editingOpener = (string) ($recipient->personalized_opener ?? '');
    }

    public function cancelEditingOpener(): void
    {
        $this->editingRecipientId = null;
        $this->editingOpener = '';
    }

    public function saveOpener(): void
    {
        $this->authorize('update', $this->campaign);

        if (! $this->editingRecipientId) {
            return;
        }

        $recipient = $this->campaign->recipients()->find($this->editingRecipientId);

        if (! $recipient) {
            $this->cancelEditingOpener();

            return;
        }

        $recipient->update([
            'personalized_opener' => trim($this->editingOpener) !== '' ? trim($this->editingOpener) : null,
        ]);

        $this->cancelEditingOpener();
        $this->success('Personalized opener updated.');
    }

    // --- Recipient Actions (Preview / Skip / Retry) ---

    public function openMessagePreview(int $recipientId, LinkedinMessageRenderer $renderer): void
    {
        $recipient = $this->campaign->recipients()
            ->with(['lead.organization', 'lead.person', 'person.organization'])
            ->find($recipientId);

        if (! $recipient) {
            return;
        }

        $steps = is_array($this->campaign->sequence_steps) ? $this->campaign->sequence_steps : [];
        usort($steps, static fn (array $a, array $b): int => ((int) ($a['step'] ?? 0)) <=> ((int) ($b['step'] ?? 0)));

        $targetStep = null;
        foreach ($steps as $step) {
            if ((int) ($step['step'] ?? 0) > (int) $recipient->current_step) {
                $targetStep = $step;
                break;
            }
        }
        $targetStep ??= $steps[0] ?? null;

        $person = $recipient->person ?? $recipient->lead?->person;
        $this->previewRecipientName = trim((string) ($person?->name ?? $recipient->lead?->title ?? $recipient->normalized_linkedin_slug));

        if (! $targetStep) {
            $this->previewStepLabel = 'No sequence steps configured';
            $this->previewRenderedBody = '';
            $this->previewTruncated = false;
            $this->previewMaxLength = 300;
            $this->showMessagePreviewModal = true;

            return;
        }

        $stepNum = (int) ($targetStep['step'] ?? 1);
        $action = (string) ($targetStep['action'] ?? 'connect');
        $this->previewStepLabel = "Step {$stepNum} (".ucfirst(str_replace('_', ' ', $action)).')';

        $templateId = $targetStep['template_id'] ?? null;
        $template = $templateId ? LinkedinTemplate::find($templateId) : null;

        if ($template) {
            $meta = $renderer->renderWithMetadata($template, $recipient);
        } else {
            $type = $action === 'connect' ? LinkedinTemplate::TYPE_CONNECT_NOTE : LinkedinTemplate::TYPE_DM;
            $meta = $renderer->renderBody(
                (string) ($targetStep['body'] ?? ''),
                $renderer->extractVariables($recipient),
                $type
            );
        }

        $this->previewRenderedBody = $meta['body'];
        $this->previewTruncated = $meta['truncated'];
        $this->previewMaxLength = $meta['max_length'];
        $this->showMessagePreviewModal = true;
    }

    public function skipRecipient(int $recipientId): void
    {
        $this->authorize('update', $this->campaign);

        $recipient = $this->campaign->recipients()->find($recipientId);

        if (! $recipient) {
            return;
        }

        $recipient->update([
            'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
            'next_action_at' => null,
            'lease_token' => null,
            'leased_at' => null,
            'lease_expires_at' => null,
            'worker_id' => null,
        ]);

        $this->success('Recipient skipped.');
    }

    public function retryRecipient(int $recipientId): void
    {
        $this->authorize('update', $this->campaign);

        $recipient = $this->campaign->recipients()->find($recipientId);

        if (! $recipient) {
            return;
        }

        $retryStatus = $recipient->last_dm_sent_at !== null
            ? LinkedinCampaignRecipient::STATUS_IN_SEQUENCE
            : ($recipient->connected_at !== null
                ? LinkedinCampaignRecipient::STATUS_CONNECTED
                : LinkedinCampaignRecipient::STATUS_QUEUED);

        $recipient->update([
            'status' => $retryStatus,
            'attempt_count' => 0,
            'next_action_at' => now(),
            'last_error_code' => null,
            'last_error_message' => null,
            'lease_token' => null,
            'leased_at' => null,
            'lease_expires_at' => null,
            'worker_id' => null,
        ]);

        $this->success('Recipient re-queued for retry.');
    }

    public function removeRecipient(int $recipientId): void
    {
        $this->authorize('update', $this->campaign);

        $recipient = $this->campaign->recipients()->find($recipientId);

        if (! $recipient) {
            return;
        }

        DB::transaction(function () use ($recipient): void {
            if ($this->editingRecipientId === $recipient->id) {
                $this->cancelEditingOpener();
            }

            $recipient->delete();

            $this->campaign->forceFill([
                'total_recipients' => $this->campaign->recipients()->count(),
            ])->save();
        });

        $this->campaign->refresh();
        $this->success('Lead removed from campaign.');
    }

    // --- Bulk Enroll Leads Modal ---

    public function openEnrollModal(): void
    {
        $this->showEnrollModal = true;
    }

    /**
     * Query leads matching current bulk-enroll filters that have a non-empty profile handle/URL
     * for the campaign's platform on either crm_leads or related crm_people.
     *
     * @return Collection<int, Lead>
     */
    protected function filteredEnrollableLeads(): Collection
    {
        $platform = $this->campaign->effectivePlatform();
        $columns = $this->socialColumnsForPlatform($platform);

        return Lead::query()
            ->with(['person', 'organization', 'leadSource', 'labels'])
            ->where(function (Builder $q) use ($columns) {
                $q->where(function (Builder $lq) use ($columns) {
                    foreach ($columns as $idx => $col) {
                        $method = $idx === 0 ? 'where' : 'orWhere';
                        $lq->{$method}(function (Builder $c) use ($col) {
                            $c->whereNotNull($col)->where($col, '!=', '');
                        });
                    }
                })->orWhereHas('person', function (Builder $pq) use ($columns) {
                    $pq->where(function (Builder $inner) use ($columns) {
                        foreach ($columns as $idx => $col) {
                            $method = $idx === 0 ? 'where' : 'orWhere';
                            $inner->{$method}(function (Builder $c) use ($col) {
                                $c->whereNotNull($col)->where($col, '!=', '');
                            });
                        }
                    });
                });
            })
            ->when($this->enrollLeadSourceId, fn (Builder $q) => $q->where('lead_source_id', $this->enrollLeadSourceId))
            ->when($this->enrollLabelId, fn (Builder $q) => $q->whereHas('labels', fn (Builder $lq) => $lq->where($lq->getModel()->getTable().'.id', $this->enrollLabelId)))
            ->when($this->enrollRelayStatus !== '', fn (Builder $q) => $q->where('relay_status', $this->enrollRelayStatus))
            ->when(trim($this->enrollSearch) !== '', function (Builder $q) use ($columns) {
                $term = '%'.trim($this->enrollSearch).'%';
                $q->where(function (Builder $sq) use ($term, $columns) {
                    $sq->where('title', 'like', $term)
                        ->orWhereHas('organization', fn (Builder $oq) => $oq->where('name', 'like', $term));
                    foreach ($columns as $col) {
                        $sq->orWhere($col, 'like', $term)
                            ->orWhereHas('person', fn (Builder $pq) => $pq->where($col, 'like', $term));
                    }
                });
            })
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array<int, string>
     */
    protected function socialColumnsForPlatform(string $platform): array
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_INSTAGRAM => ['instagram'],
            LinkedinCampaign::PLATFORM_FACEBOOK => ['facebook'],
            LinkedinCampaign::PLATFORM_X => ['x_handle', 'twitter'],
            LinkedinCampaign::PLATFORM_SKOOL => ['skool'],
            default => ['linkedin'],
        };
    }

    /**
     * Preview breakdown for the Bulk Enroll Leads modal.
     *
     * @return array{
     *     total_matched: int,
     *     enrollable_count: int,
     *     invalid_url_count: int,
     *     duplicate_count: int,
     *     sample_leads: array<int, array{id: int, title: string, linkedin_url: ?string, profile_url: ?string, status: string}>
     * }
     */
    public function getEnrollmentPreviewProperty(): array
    {
        $platform = $this->campaign->effectivePlatform();
        $leads = $this->filteredEnrollableLeads();

        $blockingStatuses = array_merge(
            LinkedinCampaignRecipient::ACTIVE_STATUSES,
            [
                LinkedinCampaignRecipient::STATUS_COMPLETED,
                LinkedinCampaignRecipient::STATUS_REPLIED,
            ]
        );

        $existingQuery = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('platform', $platform)
            ->whereIn('status', $blockingStatuses);

        if ($this->campaign->team_id === null) {
            $existingQuery->whereNull('team_id');
        } else {
            $existingQuery->where('team_id', $this->campaign->team_id);
        }

        $existingHandles = [];
        foreach ($existingQuery->get(['normalized_handle', 'normalized_linkedin_slug']) as $row) {
            if ($row->normalized_handle) {
                $existingHandles[$row->normalized_handle] = true;
            }
            if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $row->normalized_linkedin_slug) {
                $existingHandles[$row->normalized_linkedin_slug] = true;
            }
        }

        $seenHandles = [];

        $enrollable = 0;
        $invalidUrl = 0;
        $duplicate = 0;
        $samples = [];

        foreach ($leads as $lead) {
            $url = $lead->profileUrlForPlatform($platform);
            $handle = $url ? LinkedinCampaignRecipient::normalizeProfileUrl($platform, $url) : null;

            if (! $handle) {
                $invalidUrl++;
                $rowStatus = 'invalid_url';
            } elseif (isset($existingHandles[$handle]) || isset($seenHandles[$handle])) {
                $duplicate++;
                $rowStatus = 'duplicate';
            } else {
                $enrollable++;
                $seenHandles[$handle] = true;
                $rowStatus = 'ready';
            }

            if (count($samples) < 8) {
                $samples[] = [
                    'id' => $lead->id,
                    'title' => (string) ($lead->title ?: $lead->person?->name ?: "Lead #{$lead->id}"),
                    'linkedin_url' => $url,
                    'profile_url' => $url,
                    'status' => $rowStatus,
                ];
            }
        }

        return [
            'total_matched' => $leads->count(),
            'enrollable_count' => $enrollable,
            'invalid_url_count' => $invalidUrl,
            'duplicate_count' => $duplicate,
            'sample_leads' => $samples,
        ];
    }

    public function enrollFilteredLeads(LinkedinOutreachService $outreachService): void
    {
        $this->authorize('update', $this->campaign);

        $leads = $this->filteredEnrollableLeads();
        $result = $outreachService->enrollLeads($this->campaign, $leads);

        $this->campaign->refresh();
        $this->showEnrollModal = false;
        $this->resetPage();

        if ($result['enrolled'] > 0) {
            $summary = "Enrolled {$result['enrolled']} lead(s)";
            $skippedParts = [];
            if ($result['skipped_duplicate'] > 0) {
                $skippedParts[] = "{$result['skipped_duplicate']} duplicate(s)";
            }
            if ($result['skipped_no_url'] > 0) {
                $skippedParts[] = "{$result['skipped_no_url']} invalid URL(s)";
            }
            if (! empty($skippedParts)) {
                $summary .= ' (skipped '.implode(', ', $skippedParts).')';
            }
            $this->success($summary.'.');
        } else {
            $this->warning("No new leads enrolled ({$result['skipped_duplicate']} duplicate(s), {$result['skipped_no_url']} invalid URL(s)).");
        }
    }

    // --- Pre-Launch Sales Assets Readiness & QA Controls ---

    /**
     * @return array<int, string>
     */
    protected function campaignActiveAssetPhases(): array
    {
        $registry = app(OutreachAssetBlueprintRegistry::class);
        $blueprint = $registry->resolveForCampaign($this->campaign);

        if ($blueprint !== null) {
            $phases = $registry->resolvePhaseKeys($blueprint, OutreachAsset::TRACK_OUTREACH_7_PHASE);
            if ($phases !== []) {
                return $phases;
            }
        }

        return ['phase_0_assessment'];
    }

    /**
     * @return array{
     *     total_leads: int,
     *     ready: int,
     *     generating: int,
     *     failed: int,
     *     missing: int,
     *     failed_recipients: int,
     *     primary_phase_key: string,
     *     active_phases: array<int, string>
     * }
     */
    public function getAssetReadinessSummaryProperty(): array
    {
        $activePhases = $this->campaignActiveAssetPhases();
        $primaryPhase = $activePhases[0] ?? 'phase_0_assessment';

        $leadIds = $this->campaign->recipients()
            ->whereNotNull('lead_id')
            ->pluck('lead_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();

        $ready = 0;
        $generating = 0;
        $failed = 0;
        $missing = 0;

        if ($leadIds->isNotEmpty()) {
            $assetsByLead = OutreachAsset::withoutGlobalScope(BelongsToTeamsScope::class)
                ->whereIn('lead_id', $leadIds->all())
                ->where('phase_key', $primaryPhase)
                ->get(['lead_id', 'status'])
                ->keyBy('lead_id');

            foreach ($leadIds as $leadId) {
                /** @var OutreachAsset|null $asset */
                $asset = $assetsByLead->get($leadId);
                if (! $asset) {
                    $missing++;
                } elseif ($asset->status === OutreachAsset::STATUS_READY) {
                    $ready++;
                } elseif (in_array($asset->status, [OutreachAsset::STATUS_GENERATING, OutreachAsset::STATUS_PENDING], true)) {
                    $generating++;
                } elseif ($asset->status === OutreachAsset::STATUS_FAILED) {
                    $failed++;
                } else {
                    $missing++;
                }
            }
        }

        $failedRecipients = $this->campaign->recipients()
            ->where('last_error_code', OutreachAssetReadinessService::ERROR_CODE_ASSET_GENERATION_FAILED)
            ->count();

        return [
            'total_leads' => $leadIds->count(),
            'ready' => $ready,
            'generating' => $generating,
            'failed' => $failed,
            'missing' => $missing,
            'failed_recipients' => $failedRecipients,
            'primary_phase_key' => $primaryPhase,
            'active_phases' => $activePhases,
        ];
    }

    public function generateMissingAssets(): void
    {
        $this->authorize('update', $this->campaign);

        $activePhases = $this->campaignActiveAssetPhases();
        $leadIds = $this->campaign->recipients()
            ->whereNotNull('lead_id')
            ->pluck('lead_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($leadIds->isEmpty()) {
            $this->info('No enrolled leads with linked CRM records found.');

            return;
        }

        $existing = OutreachAsset::withoutGlobalScope(BelongsToTeamsScope::class)
            ->whereIn('lead_id', $leadIds->all())
            ->whereIn('phase_key', $activePhases)
            ->get(['lead_id', 'phase_key', 'status']);

        $existingByKey = [];
        foreach ($existing as $row) {
            $existingByKey[$row->lead_id.':'.$row->phase_key] = $row->status;
        }

        $dispatched = 0;
        foreach ($leadIds as $leadId) {
            foreach ($activePhases as $phaseKey) {
                $status = $existingByKey[$leadId.':'.$phaseKey] ?? null;
                if (in_array($status, [OutreachAsset::STATUS_READY, OutreachAsset::STATUS_GENERATING, OutreachAsset::STATUS_PENDING], true)) {
                    continue;
                }

                GenerateOutreachAssetJob::dispatch(
                    $leadId,
                    OutreachAsset::TRACK_OUTREACH_7_PHASE,
                    $phaseKey,
                    [
                        'campaign_id' => $this->campaign->id,
                        'brand_persona' => (string) ($this->campaign->brand_persona ?? ''),
                        'force' => $status === OutreachAsset::STATUS_FAILED,
                    ]
                );
                $dispatched++;
            }
        }

        if ($dispatched > 0) {
            $this->success("Queued {$dispatched} missing sales asset generation job(s).");
        } else {
            $this->info('All enrolled leads already have ready or generating sales assets.');
        }
    }

    public function retryFailedAssets(): void
    {
        $this->authorize('update', $this->campaign);

        $activePhases = $this->campaignActiveAssetPhases();

        $failedRecipients = $this->campaign->recipients()
            ->where('last_error_code', OutreachAssetReadinessService::ERROR_CODE_ASSET_GENERATION_FAILED)
            ->get();

        $affectedLeadIds = [];
        $resetCount = 0;

        foreach ($failedRecipients as $recipient) {
            $retryStatus = $recipient->last_dm_sent_at !== null
                ? LinkedinCampaignRecipient::STATUS_IN_SEQUENCE
                : ($recipient->connected_at !== null
                    ? LinkedinCampaignRecipient::STATUS_CONNECTED
                    : LinkedinCampaignRecipient::STATUS_QUEUED);

            $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
            unset(
                $metadata['jit_asset_deferrals'],
                $metadata['jit_asset_failed_at'],
                $metadata['jit_asset_last_deferred_at'],
                $metadata['jit_asset_missing_phases']
            );

            $recipient->update([
                'status' => $retryStatus,
                'attempt_count' => 0,
                'next_action_at' => now(),
                'last_error_code' => null,
                'last_error_message' => null,
                'lease_token' => null,
                'leased_at' => null,
                'lease_expires_at' => null,
                'worker_id' => null,
                'metadata' => $metadata !== [] ? $metadata : null,
            ]);

            if ($recipient->lead_id) {
                $affectedLeadIds[(int) $recipient->lead_id] = true;
            }
            $resetCount++;
        }

        $enrolledLeadIds = $this->campaign->recipients()
            ->whereNotNull('lead_id')
            ->pluck('lead_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        if ($enrolledLeadIds !== []) {
            $failedAssetLeadIds = OutreachAsset::withoutGlobalScope(BelongsToTeamsScope::class)
                ->whereIn('lead_id', $enrolledLeadIds)
                ->whereIn('phase_key', $activePhases)
                ->where('status', OutreachAsset::STATUS_FAILED)
                ->pluck('lead_id')
                ->all();

            foreach ($failedAssetLeadIds as $leadId) {
                $affectedLeadIds[(int) $leadId] = true;
            }
        }

        $dispatched = 0;
        foreach (array_keys($affectedLeadIds) as $leadId) {
            foreach ($activePhases as $phaseKey) {
                GenerateOutreachAssetJob::dispatch(
                    (int) $leadId,
                    OutreachAsset::TRACK_OUTREACH_7_PHASE,
                    $phaseKey,
                    [
                        'campaign_id' => $this->campaign->id,
                        'brand_persona' => (string) ($this->campaign->brand_persona ?? ''),
                        'force' => true,
                    ]
                );
                $dispatched++;
            }
        }

        if ($dispatched > 0 || $resetCount > 0) {
            $this->success("Reset {$resetCount} failed recipient(s) and queued {$dispatched} asset regeneration job(s).");
        } else {
            $this->info('No failed assets or asset-blocked recipients found.');
        }
    }

    /**
     * @return Collection<int, int>
     */
    protected function redditSearchIds(): Collection
    {
        return OpportunitySearch::withoutGlobalScopes()
            ->where('linkedin_campaign_id', $this->campaign->id)
            ->pluck('id');
    }

    /**
     * @return array<string, mixed>
     */
    protected function redditMetrics(): array
    {
        $searchIds = $this->redditSearchIds();
        $baseQuery = Opportunity::withoutGlobalScopes()
            ->where('platform', LinkedinCampaign::PLATFORM_REDDIT)
            ->when($this->campaign->team_id !== null, fn (Builder $q) => $q->where('team_id', $this->campaign->team_id))
            ->when(
                $searchIds->isNotEmpty(),
                fn (Builder $q) => $q->whereIn('opportunity_search_id', $searchIds),
                fn (Builder $q) => $q->whereRaw('1 = 0')
            );

        $guardrail = app(RedditGuardrailService::class);

        return [
            'discovered' => (clone $baseQuery)->whereNotIn('status', [Opportunity::STATUS_DEAD, Opportunity::STATUS_DISMISSED])->count(),
            'queued' => (clone $baseQuery)->where('status', Opportunity::STATUS_NEW)->count(),
            'commented' => (clone $baseQuery)->whereIn('status', [Opportunity::STATUS_ACTED, Opportunity::STATUS_PROMOTED])->count(),
            'replies' => (clone $baseQuery)->where('comment_reply_count', '>', 0)->count(),
            'dms_sent' => (clone $baseQuery)->whereNotNull('dm_sent_at')->count(),
            'removed_warnings' => (clone $baseQuery)->whereNotNull('comment_removed_at')->count(),
            'pacing' => $guardrail->dailyPacingStatus($this->campaign),
            'poll_telemetry' => OpportunityReplyTrackerService::redditPollTelemetry($this->campaign->team_id),
        ];
    }

    /**
     * @return Collection<int, Opportunity>
     */
    protected function redditQueueOpportunities(): Collection
    {
        $searchIds = $this->redditSearchIds();
        if ($searchIds->isEmpty()) {
            return collect();
        }

        $items = Opportunity::withoutGlobalScopes()
            ->where('platform', LinkedinCampaign::PLATFORM_REDDIT)
            ->whereIn('opportunity_search_id', $searchIds)
            ->where('status', Opportunity::STATUS_NEW)
            ->orderByDesc('intent_score')
            ->orderByDesc('posted_at')
            ->limit(40)
            ->get();

        foreach ($items as $opp) {
            if (! array_key_exists($opp->id, $this->redditDrafts)) {
                $this->redditDrafts[$opp->id] = (string) ($opp->ai_draft ?? '');
            }
            if (! array_key_exists($opp->id, $this->redditCommentUrls)) {
                $this->redditCommentUrls[$opp->id] = (string) ($opp->comment_url ?? '');
            }
        }

        return $items;
    }

    /**
     * @return Collection<int, Opportunity>
     */
    protected function redditWarmHandoffs(): Collection
    {
        $searchIds = $this->redditSearchIds();
        if ($searchIds->isEmpty()) {
            return collect();
        }

        return Opportunity::withoutGlobalScopes()
            ->with('lead')
            ->where('platform', LinkedinCampaign::PLATFORM_REDDIT)
            ->whereIn('opportunity_search_id', $searchIds)
            ->where(function (Builder $q) {
                $q->where('comment_reply_count', '>', 0)
                    ->orWhere('status', Opportunity::STATUS_PROMOTED);
            })
            ->orderByDesc('last_reply_at')
            ->orderByDesc('updated_at')
            ->limit(40)
            ->get();
    }

    public function markRedditCommented(int $opportunityId): void
    {
        $this->authorize('update', $this->campaign);

        $opp = Opportunity::withoutGlobalScopes()->findOrFail($opportunityId);
        $draft = trim((string) ($this->redditDrafts[$opportunityId] ?? $opp->ai_draft ?? ''));
        $commentUrl = trim((string) ($this->redditCommentUrls[$opportunityId] ?? $opp->comment_url ?? ''));

        if ($commentUrl !== '' && ! filter_var($commentUrl, FILTER_VALIDATE_URL)) {
            $this->warning('Enter a valid Reddit comment permalink URL (https://...) or leave blank for auto-matching via u/handle.');

            return;
        }

        $opp->update([
            'ai_draft' => $draft !== '' ? $draft : $opp->ai_draft,
            'comment_url' => $commentUrl !== '' ? $commentUrl : $opp->comment_url,
            'status' => Opportunity::STATUS_ACTED,
            'acted_at' => $opp->acted_at ?? now(),
        ]);

        if ($commentUrl !== '') {
            app(OpportunityReplyTrackerService::class)->checkOpportunityReplies($opp->fresh());
        }

        $this->success('Marked commented! Reply tracker will watch for warm replies.');
    }

    public function markRedditDmSent(int $opportunityId): void
    {
        $this->authorize('update', $this->campaign);

        $opp = Opportunity::withoutGlobalScopes()->findOrFail($opportunityId);
        app(RedditWarmHandoffService::class)->markDmSent($opp);
        $this->campaign->refresh();

        $this->success('1:1 Reddit DM logged to CRM activity.');
    }

    public function pollRedditRepliesNow(): void
    {
        $this->authorize('update', $this->campaign);

        $searchIds = $this->redditSearchIds();
        if ($searchIds->isEmpty()) {
            $this->info('Link a Reddit Opportunity Search to this campaign first.');

            return;
        }

        $tracker = app(OpportunityReplyTrackerService::class);
        $acted = Opportunity::withoutGlobalScopes()
            ->where('platform', LinkedinCampaign::PLATFORM_REDDIT)
            ->whereIn('opportunity_search_id', $searchIds)
            ->whereIn('status', [Opportunity::STATUS_ACTED, Opportunity::STATUS_PROMOTED])
            ->orderBy('reply_checked_at')
            ->limit(25)
            ->get();

        $newReplies = 0;
        $removed = 0;
        foreach ($acted as $opp) {
            $res = $tracker->checkOpportunityReplies($opp);
            $newReplies += (int) ($res['new_replies'] ?? 0);
            if (! empty($res['comment_removed'])) {
                $removed++;
            }
        }

        $this->campaign->refresh();
        $msg = "Checked {$acted->count()} commented thread(s): {$newReplies} new warm reply(s)";
        if ($removed > 0) {
            $msg .= ", {$removed} mod removal warning(s)";
        }
        $this->success($msg.'.');
    }

    public function render()
    {
        $isRedditHitl = $this->campaign->isHitlOnlyPlatform();
        $guardrail = $isRedditHitl ? app(RedditGuardrailService::class) : null;

        return view('laravel-crm::livewire.linkedin-campaigns.linkedin-campaign-show', [
            'isRedditHitl' => $isRedditHitl,
            'redditMetrics' => $isRedditHitl ? $this->redditMetrics() : null,
            'redditQueue' => $isRedditHitl ? $this->redditQueueOpportunities() : collect(),
            'redditWarmHandoffs' => $isRedditHitl ? $this->redditWarmHandoffs() : collect(),
            'redditGuardrail' => $guardrail,
            'recipients' => $isRedditHitl ? collect() : $this->recipients(),
            'recipientStatuses' => $this->recipientStatuses(),
            'templates' => $this->templates(),
            'actionOptions' => $this->stepActionOptions(),
            'platformOptions' => $this->platformOptions(),
            'brandPersonaOptions' => $this->brandPersonaOptions(),
            'assetBlueprintOptions' => $this->assetBlueprintOptions(),
            'themePresetOptions' => $this->themePresetOptions(),
            'weekdays' => $this->weekdayOptions(),
            'timezones' => $this->timezoneOptions(),
            'leadSources' => LeadSource::orderBy('name')->get(['id', 'name']),
            'labels' => Label::orderBy('name')->get(['id', 'name']),
            'relayStatuses' => $this->relayStatusOptions(),
            'enrollmentPreview' => $this->showEnrollModal ? $this->enrollmentPreview : null,
            'assetReadiness' => $this->assetReadinessSummary,
        ]);
    }
}
