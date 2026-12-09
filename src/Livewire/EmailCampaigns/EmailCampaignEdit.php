<?php

namespace VentureDrake\LaravelCrm\Livewire\EmailCampaigns;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Mail\EmailCampaignMessage;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailTemplate;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Services\EmailCampaignService;

class EmailCampaignEdit extends Component
{
    use AuthorizesRequests, Toast;

    public EmailCampaign $campaign;

    public ?string $name = null;

    public ?int $email_template_id = null;

    public ?int $email_account_id = null;

    public bool $rotation_enabled = false;

    public ?string $subject = null;

    public ?string $preview_text = null;

    public ?string $body = null;

    public string $audience_mode = 'all';

    /** @var array<int, int|string> */
    public array $label_ids = [];

    /** @var array<int, int|string> */
    public array $lead_source_ids = [];

    /** @var array<int, int|string> */
    public array $pipeline_stage_ids = [];

    /** @var array<int, int|string> */
    public array $organization_ids = [];

    /** @var array<int, int|string> */
    public array $outreach_campaign_ids = [];

    public bool $showPreview = false;

    public string $previewHtml = '';

    public function mount(EmailCampaign $campaign): void
    {
        if (! $campaign->isEditable()) {
            $this->error(ucfirst(__('laravel-crm::lang.email_campaign')).' '.__('laravel-crm::lang.not_editable'), redirectTo: route('laravel-crm.email-campaigns.show', $campaign));

            return;
        }

        $this->campaign = $campaign;
        $this->name = $campaign->name;
        $this->email_template_id = $campaign->email_template_id;
        $this->email_account_id = $campaign->email_account_id;
        $this->rotation_enabled = (bool) $campaign->rotation_enabled;
        $this->subject = $campaign->subject;
        $this->preview_text = $campaign->preview_text;
        $this->body = $campaign->body;

        $filters = is_array($campaign->audience_filters) ? $campaign->audience_filters : null;
        if ($filters !== null) {
            $this->label_ids = array_values(array_map('intval', $filters['label_ids'] ?? []));
            $this->lead_source_ids = array_values(array_map('intval', $filters['lead_source_ids'] ?? []));
            $this->pipeline_stage_ids = array_values(array_map('intval', $filters['pipeline_stage_ids'] ?? []));
            $this->organization_ids = array_values(array_map('intval', $filters['organization_ids'] ?? []));
            $this->outreach_campaign_ids = array_values(array_map('intval', $filters['outreach_campaign_ids'] ?? []));
            $this->audience_mode = (
                $this->label_ids !== []
                || $this->lead_source_ids !== []
                || $this->pipeline_stage_ids !== []
                || $this->organization_ids !== []
                || $this->outreach_campaign_ids !== []
            ) ? 'filtered' : 'all';
        }
    }

    protected function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'subject' => 'required|string|max:255',
            'preview_text' => 'nullable|string|max:255',
            'body' => 'required|string',
            'email_account_id' => 'nullable|integer',
            'rotation_enabled' => 'boolean',
            'audience_mode' => 'required|in:all,filtered',
            'label_ids' => 'array',
            'lead_source_ids' => 'array',
            'pipeline_stage_ids' => 'array',
            'organization_ids' => 'array',
            'outreach_campaign_ids' => 'array',
        ];
    }

    public function templates()
    {
        return EmailTemplate::orderBy('is_system', 'desc')->orderBy('name')->get();
    }

    public function emailAccounts()
    {
        return EmailAccount::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (EmailAccount $account) => [
                'id' => $account->id,
                'name' => $account->name.' ('.$account->from_email.' · '.$account->driverLabel().')',
            ])
            ->all();
    }

    public function updatedEmailTemplateId($value): void
    {
        if (! $value) {
            return;
        }

        $template = EmailTemplate::find($value);

        if ($template) {
            $this->subject = $template->subject;
            $this->preview_text = $template->preview_text;
            $this->body = $template->body;
        }
    }

    public function save(EmailCampaignService $service)
    {
        $this->authorize('update', $this->campaign);

        $this->validate();

        $service->update([
            'name' => $this->name,
            'subject' => $this->subject,
            'preview_text' => $this->preview_text,
            'body' => $this->body,
            'email_template_id' => $this->email_template_id,
            'email_account_id' => $this->rotation_enabled ? null : $this->email_account_id,
            'rotation_enabled' => $this->rotation_enabled,
            'audience_filters' => $this->buildAudienceFilters(),
        ], $this->campaign);

        $this->success(
            ucfirst(__('laravel-crm::lang.campaign_stored')),
            redirectTo: route('laravel-crm.email-campaigns.show', $this->campaign)
        );
    }

    public function openPreview(): void
    {
        $this->previewHtml = EmailCampaignMessage::renderPreview(
            $this->body ?? '',
            $this->preview_text ?? '',
            $this->campaign->team_id
        );
        $this->showPreview = true;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function buildAudienceFilters(): ?array
    {
        if ($this->audience_mode !== 'filtered') {
            return null;
        }

        return [
            'mode' => 'filtered',
            'label_ids' => $this->label_ids,
            'lead_source_ids' => $this->lead_source_ids,
            'pipeline_stage_ids' => $this->pipeline_stage_ids,
            'organization_ids' => $this->organization_ids,
            'outreach_campaign_ids' => $this->outreach_campaign_ids,
        ];
    }

    public function render()
    {
        return view('laravel-crm::livewire.email-campaigns.email-campaign-edit', [
            'templates' => $this->templates(),
            'emailAccounts' => $this->emailAccounts(),
            'placeholders' => EmailCampaignMessage::availablePlaceholders(),
            'labels' => Label::orderBy('name')->get()->map(fn (Label $l) => ['id' => $l->id, 'name' => $l->name])->values()->all(),
            'leadSources' => LeadSource::orderBy('name')->get()->map(fn (LeadSource $s) => ['id' => $s->id, 'name' => $s->name])->values()->all(),
            'pipelineStages' => PipelineStage::with('pipeline')->orderBy('pipeline_id')->orderBy('order')->get()->map(fn (PipelineStage $ps) => [
                'id' => $ps->id,
                'name' => ($ps->pipeline ? $ps->pipeline->name.' · ' : '').$ps->name,
            ])->values()->all(),
            'organizations' => Organization::all()->map(fn (Organization $o) => ['id' => $o->id, 'name' => $o->name])->sortBy('name')->values()->all(),
            'outreachCampaigns' => LinkedinCampaign::orderBy('name')->get()->map(fn (LinkedinCampaign $c) => [
                'id' => $c->id,
                'name' => $c->name.' ('.ucfirst($c->effectivePlatform()).')',
            ])->values()->all(),
            'matchedRecipientsCount' => app(EmailCampaignService::class)->countMatchingRecipients($this->buildAudienceFilters()),
        ]);
    }
}
