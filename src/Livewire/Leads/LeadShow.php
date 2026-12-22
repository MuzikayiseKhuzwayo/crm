<?php

namespace VentureDrake\LaravelCrm\Livewire\Leads;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\On;
use Livewire\Component;
use Mary\Traits\Toast;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\AccountRelayService;
use VentureDrake\LaravelCrm\Services\ConversationIntelligenceService;
use VentureDrake\LaravelCrm\Services\LeadHygieneService;
use VentureDrake\LaravelCrm\Services\OutreachBackfillService;
use VentureDrake\LaravelCrm\Services\SalesPlaybookService;

class LeadShow extends Component
{
    use AuthorizesRequests, Toast;

    public $lead;

    public $email;

    public $phone;

    public $address;

    public function mount(Lead $lead)
    {
        $this->lead = $lead;
        $this->email = $lead->getPrimaryEmail();
        $this->phone = $lead->getPrimaryPhone();
        $this->address = $lead->getPrimaryAddress();
    }

    #[On('task-completed')]
    #[On('task-updated')]
    #[On('lead-relay-updated')]
    #[On('pre-call-booking-armed')]
    public function onTaskCompleted(): void
    {
        $this->lead->refresh();
    }

    public function updateStage(int $stageId): void
    {
        $this->authorize('update', $this->lead);

        $stage = PipelineStage::find($stageId);
        if ($stage) {
            $this->lead->update([
                'pipeline_stage_id' => $stage->id,
                'pipeline_stage_order' => $stage->order,
                'pipeline_id' => $stage->pipeline_id,
            ]);

            $this->lead->refresh();
            $this->success("Lead stage updated to '{$stage->name}'");
        }
    }

    public function markConnected(): void
    {
        $connectedStage = $this->pipelineStages->first(function ($stage) {
            $name = strtolower(trim($stage->name ?? ''));

            return str_contains($name, 'connected / dm sent') || str_contains($name, 'dm sent') || $name === 'connected';
        }) ?? $this->pipelineStages->firstWhere('order', 3);

        if ($connectedStage) {
            $this->updateStage($connectedStage->id);
        }
    }

    public function createStageTask(string $type): void
    {
        $this->authorize('update', $this->lead);

        $playbookService = app(SalesPlaybookService::class);
        $brand = $playbookService->detectBrand($this->lead);
        $isTechfusion = ($brand === SalesPlaybookService::BRAND_TECHFUSION);

        // Map short alias to template key depending on brand
        $templateKey = match ($type) {
            'connection_request', 'connect' => $playbookService->detectRecommendedAngle($this->lead),
            'angle_a' => $isTechfusion ? 'tfa_connection_angle_a' : 'connection_angle_a',
            'angle_b' => $isTechfusion ? 'tfa_connection_angle_b' : 'connection_angle_b',
            'angle_c' => $isTechfusion ? 'tfa_connection_angle_c' : 'connection_angle_c',
            'angle_d' => 'tfa_connection_angle_d',
            'intro_dm', 'scenario_1' => $isTechfusion ? 'tfa_scenario_1' : 'scenario_1',
            'scenario_2', 'offer_kit' => $isTechfusion ? 'tfa_scenario_2' : 'scenario_2',
            'scenario_3', 'send_kit' => $isTechfusion ? 'tfa_scenario_3' : 'scenario_3',
            'scenario_4', 'follow_up', 'nudge' => $isTechfusion ? 'tfa_scenario_4' : 'scenario_4',
            'scenario_5', 'disconnect' => $isTechfusion ? 'tfa_scenario_5' : 'scenario_5',
            'schedule_call', 'call', 'call_transition' => $isTechfusion ? 'tfa_call_transition' : 'call_transition',
            'scenario_3_1', 'eval_review', 'post_eval' => $isTechfusion ? 'tfa_scenario_3_1' : 'scenario_3_1',
            'technical_sync', 'debrief', 'architecture_session' => $isTechfusion ? 'tfa_architecture_session' : 'technical_sync_debrief',
            'sandbox_sow', 'sow', 'pilot_sow' => $isTechfusion ? 'tfa_pilot_sow' : 'sandbox_sow',
            'cro', 'cro_clearance', 'sprint_handover' => $isTechfusion ? 'tfa_sprint_handover' : 'cro_clearance',
            'production_contract', 'contract', 'core_conversion' => $isTechfusion ? 'tfa_core_conversion' : 'production_contract',
            'onboarding', 'onboarding_production' => $isTechfusion ? 'tfa_sprint_handover' : 'onboarding_production',
            default => $type,
        };

        $templates = $playbookService->getTemplates();

        if (isset($templates[$templateKey])) {
            $task = $playbookService->createPlaybookTask($this->lead, $templateKey);
            $this->lead->refresh();
            $this->success("Playbook Task '{$task->name}' created with pre-filled lead details!");
            $this->dispatch('select-activity-tab', tab: 'tasks');
            $this->dispatch('task-added');
            $this->dispatch('activity-logged');

            return;
        }

        // Fallback for legacy custom stage tasks
        $taskConfigs = [
            'conduct_call' => [
                'name' => 'Conduct Discovery Meeting',
                'description' => 'Host discovery call, take call notes, and validate budget & requirements.',
                'due_in_days' => 2,
            ],
            'send_proposal' => [
                'name' => 'Prepare & Send Formal Proposal / Quote',
                'description' => 'Draft proposal or quote and send to decision maker.',
                'due_in_days' => 2,
            ],
        ];

        if (isset($taskConfigs[$type])) {
            $config = $taskConfigs[$type];
            $task = Task::create([
                'external_id' => Uuid::uuid4()->toString(),
                'name' => $config['name'],
                'description' => $config['description'],
                'taskable_type' => get_class($this->lead),
                'taskable_id' => $this->lead->id,
                'due_at' => now()->addDays($config['due_in_days']),
                'user_owner_id' => auth()->id() ?: ($this->lead->user_owner_id ?: 1),
                'user_assigned_id' => auth()->id() ?: ($this->lead->user_assigned_id ?: 1),
            ]);

            $this->lead->activities()->create([
                'causeable_type' => auth()->user() ? auth()->user()->getMorphClass() : (auth()->id() ? (config('auth.providers.users.model') ?? (class_exists('VentureDrake\LaravelCrm\Tests\Stubs\User') ? 'VentureDrake\LaravelCrm\Tests\Stubs\User' : 'App\Models\User')) : null),
                'causeable_id' => auth()->id(),
                'timelineable_type' => $this->lead->getMorphClass(),
                'timelineable_id' => $this->lead->id,
                'recordable_type' => $task->getMorphClass(),
                'recordable_id' => $task->id,
            ]);

            $this->success("Task '{$config['name']}' created!");
            $this->dispatch('select-activity-tab', tab: 'tasks');
            $this->dispatch('task-added');
            $this->dispatch('activity-logged');
        }
    }

    public function getPlaybookProperty(): array
    {
        $playbookService = app(SalesPlaybookService::class);
        $brand = $playbookService->detectBrand($this->lead);
        $isTechfusion = ($brand === SalesPlaybookService::BRAND_TECHFUSION);

        $recommendedAngle = $playbookService->detectRecommendedAngle($this->lead);
        $templates = $playbookService->getTemplatesForBrand($brand);

        $rendered = [];
        foreach ($templates as $key => $tmpl) {
            $rendered[$key] = array_merge(
                $playbookService->renderTemplate($key, $this->lead),
                ['is_recommended' => ($key === $recommendedAngle)]
            );
        }

        return [
            'brand' => $brand,
            'brand_label' => $isTechfusion ? 'Techfusion Automata' : 'Dubstrata',
            'id' => $playbookService->getPlaybookId($brand),
            'name' => $playbookService->getPlaybookName($brand),
            'target_audience' => $playbookService->getTargetAudience($brand),
            'guiding_principle' => $playbookService->getGuidingPrinciple($brand),
            'recommended_angle' => $recommendedAngle,
            'templates' => $rendered,
        ];
    }

    public function delete($id)
    {
        if ($lead = Lead::find($id)) {
            $this->authorize('delete', $lead);

            $lead->delete();

            $this->success(ucfirst(trans('laravel-crm::lang.lead_deleted')), redirectTo: route('laravel-crm.leads.index'));
        }
    }

    public function getPipelineStagesProperty()
    {
        $pipeline = $this->lead->pipeline ?: Pipeline::where('model', get_class(new Lead))->first();

        if ($pipeline) {
            return $pipeline->pipelineStages()->orderBy('order', 'asc')->get();
        }

        return PipelineStage::orderBy('order', 'asc')->get();
    }

    public function getCompanyOutreachProperty(): ?array
    {
        return $this->lead->organization?->outreachSummary($this->lead->id);
    }

    public function markCompanyDisqualified(): void
    {
        if ($this->lead->organization) {
            $this->lead->organization->markDisqualified();
            $this->lead->organization->refresh();
            $this->lead->refresh();
            $this->success("Company '{$this->lead->organization->name}' marked as Do Not Contact / Disqualified.");
        }
    }

    public function clearCompanyDisqualified(): void
    {
        if ($this->lead->organization) {
            $this->lead->organization->clearDisqualified();
            $this->lead->organization->refresh();
            $this->lead->refresh();
            $this->success("Company '{$this->lead->organization->name}' disqualification cleared.");
        }
    }

    public function initializeRelayQueue(): void
    {
        $this->authorize('update', $this->lead);

        if ($this->lead->organization) {
            try {
                app(AccountRelayService::class)->initializeOrganizationBasket($this->lead->organization);
                $this->lead->refresh();
                $this->success("Account Relay Basket initialized for {$this->lead->organization->name}.");
            } catch (\Throwable $e) {
                Log::error('initializeRelayQueue failed: '.$e->getMessage());
                $this->error('Could not initialize relay basket: '.$e->getMessage().'. Please ensure migrations have run (`php artisan migrate`).');
            }
        }
    }

    public function rotateRelay(string $reason = 'unresponsive'): void
    {
        $this->authorize('update', $this->lead);

        if (! $this->lead->organization) {
            return;
        }

        try {
            $relayService = app(AccountRelayService::class);
            $nextLead = $relayService->rotateToNext($this->lead, $reason);

            $this->lead->refresh();

            if ($nextLead) {
                $this->success("Relay passed to {$nextLead->title}!");
                $this->redirect(route('laravel-crm.leads.show', $nextLead));
            } else {
                $this->warning("Account queue exhausted. No more standby leads for {$this->lead->organization->name}.");
            }
        } catch (\Throwable $e) {
            Log::error('rotateRelay failed: '.$e->getMessage());
            $this->error('Could not rotate relay: '.$e->getMessage().'. Please ensure migrations have run (`php artisan migrate`).');
        }
    }

    public function activateFromStandby(): void
    {
        $this->authorize('update', $this->lead);

        try {
            $relayService = app(AccountRelayService::class);
            $relayService->activateStandbyLead($this->lead);

            $this->lead->refresh();
            $this->dispatch('task-updated');
            $this->dispatch('lead-relay-updated');

            $companyName = $this->lead->organization?->name ?? 'this account';
            $this->success("Lead activated from standby! Both {$this->lead->title} and any active colleagues at {$companyName} are now active.");
        } catch (\Throwable $e) {
            Log::error('activateFromStandby failed: '.$e->getMessage());
            $this->error('Could not activate lead from standby: '.$e->getMessage());
        }
    }

    public function activateAllCompanyStandby(): void
    {
        $this->authorize('update', $this->lead);

        if (! $this->lead->organization) {
            return;
        }

        try {
            $relayService = app(AccountRelayService::class);
            $count = $relayService->bulkActivateStandbyLeads(organizationId: $this->lead->organization_id);

            $this->lead->refresh();
            $this->dispatch('task-updated');
            $this->dispatch('lead-relay-updated');

            if ($count > 0) {
                $this->success("Released {$count} standby lead(s) at {$this->lead->organization->name} into active outreach!");
            } else {
                $this->info("No standby leads remaining at {$this->lead->organization->name}.");
            }
        } catch (\Throwable $e) {
            Log::error('activateAllCompanyStandby failed: '.$e->getMessage());
            $this->error('Could not activate company standby leads: '.$e->getMessage());
        }
    }

    public function requestDeepSync(): void
    {
        $this->authorize('update', $this->lead);

        $cursor = app(OutreachBackfillService::class)->requestManualDeepSync($this->lead);

        if (! $cursor) {
            $this->warning('No social profile handle found on this lead to deep sync.');

            return;
        }

        $this->success("Deep thread sync queued at highest priority for @{$cursor->normalized_handle}.");
    }

    public function reanalyzeConversation(): void
    {
        $this->authorize('update', $this->lead);

        $result = app(ConversationIntelligenceService::class)->analyzeLead($this->lead);
        $this->lead->refresh();
        $this->email = $this->lead->getPrimaryEmail();
        $this->phone = $this->lead->getPrimaryPhone();
        $this->dispatch('activity-logged');

        $count = (int) ($result['messages_analyzed'] ?? 0);
        if ($count === 0) {
            $this->info('No outreach messages found yet to analyze for this lead.');

            return;
        }

        $suffix = ($result['llm_status'] ?? '') === 'ok'
            ? 'AI summary and entities updated.'
            : 'Deterministic emails/phones extracted (local LLM offline).';

        $this->success("Analyzed {$count} chronological message(s). {$suffix}");
    }

    public function addExtractedStakeholder(int $index): void
    {
        $this->authorize('update', $this->lead);

        $intel = is_array($this->lead->conversation_intelligence) ? $this->lead->conversation_intelligence : [];
        $stakeholder = $intel['stakeholders'][$index] ?? null;

        if (! is_array($stakeholder)) {
            $this->warning('Stakeholder suggestion not found.');

            return;
        }

        $person = app(ConversationIntelligenceService::class)->addStakeholderToCrm(
            $this->lead,
            $stakeholder,
            auth()->id()
        );

        $this->lead->refresh();
        $this->dispatch('activity-logged');
        $this->success("Added {$person->name} to CRM contacts.");
    }

    public function getConversationIntelligenceProperty(): array
    {
        return is_array($this->lead->conversation_intelligence)
            ? $this->lead->conversation_intelligence
            : [];
    }

    public function getHygieneReportProperty(): array
    {
        return app(LeadHygieneService::class)->inspectLead($this->lead);
    }

    public function mergeInto(int $targetLeadId)
    {
        $this->authorize('update', $this->lead);
        $this->authorize('delete', $this->lead);

        $target = Lead::find($targetLeadId);
        if (! $target) {
            $this->warning('Target lead not found.');

            return null;
        }

        $this->authorize('update', $target);

        try {
            $stats = app(LeadHygieneService::class)->mergeLeadInto($this->lead, $target, auth()->id());
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return null;
        }

        $this->success(sprintf(
            'Merged into "%s" (%d outreach message(s), %d note(s), %d task(s) moved).',
            $target->title,
            $stats['outreach_activities_moved'],
            $stats['notes_moved'],
            $stats['tasks_moved']
        ));

        return $this->redirect(route('laravel-crm.leads.show', $target));
    }

    public function render()
    {
        return view('laravel-crm::livewire.leads.lead-show');
    }
}
