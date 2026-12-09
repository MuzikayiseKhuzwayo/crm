<?php

namespace VentureDrake\LaravelCrm\Livewire\SmsCampaigns;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\LeadSource;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsTemplate;
use VentureDrake\LaravelCrm\Services\Sms\SmsManager;
use VentureDrake\LaravelCrm\Services\SmsCampaignService;
use VentureDrake\LaravelCrm\Sms\SmsCampaignMessage;

class SmsCampaignEdit extends Component
{
    use AuthorizesRequests;
    use Toast;

    public SmsCampaign $campaign;

    public ?string $name = null;

    public ?int $sms_template_id = null;

    public ?string $from = null;

    public ?string $driver = null;

    public ?string $body = null;

    public string $audience_mode = 'all';

    /** @var array<int, int|string> */
    public array $label_ids = [];

    /** @var array<int, int|string> */
    public array $lead_source_ids = [];

    /** @var array<int, int|string> */
    public array $organization_ids = [];

    public bool $showPreview = false;

    public string $previewText = '';

    public function mount(SmsCampaign $campaign): void
    {
        if (! $campaign->isEditable()) {
            $this->error(ucfirst(__('laravel-crm::lang.sms_campaign')).' '.__('laravel-crm::lang.not_editable'), redirectTo: route('laravel-crm.sms-campaigns.show', $campaign));

            return;
        }

        $this->campaign = $campaign;
        $this->name = $campaign->name;
        $this->sms_template_id = $campaign->sms_template_id;
        $this->from = $campaign->from;
        $this->driver = $campaign->driver;
        $this->body = $campaign->body;

        $filters = is_array($campaign->audience_filters) ? $campaign->audience_filters : null;
        if ($filters !== null) {
            $this->label_ids = array_values(array_map('intval', $filters['label_ids'] ?? []));
            $this->lead_source_ids = array_values(array_map('intval', $filters['lead_source_ids'] ?? []));
            $this->organization_ids = array_values(array_map('intval', $filters['organization_ids'] ?? []));
            $this->audience_mode = ($this->label_ids !== [] || $this->lead_source_ids !== [] || $this->organization_ids !== [])
                ? 'filtered'
                : 'all';
        }
    }

    protected function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'from' => 'nullable|string|max:32',
            'driver' => 'nullable|string|in:android,telnyx,twilio,custom_http,clicksend,whatsapp_cloud,twilio_whatsapp',
            'body' => 'required|string|max:1530',
            'audience_mode' => 'required|in:all,filtered',
            'label_ids' => 'array',
            'lead_source_ids' => 'array',
            'organization_ids' => 'array',
        ];
    }

    public function templates()
    {
        return SmsTemplate::orderBy('is_system', 'desc')->orderBy('name')->get();
    }

    public function updatedSmsTemplateId($value): void
    {
        if (! $value) {
            return;
        }

        $template = SmsTemplate::find($value);

        if ($template) {
            $this->body = $template->body;
        }
    }

    public function save(SmsCampaignService $service)
    {
        $this->authorize('update', $this->campaign);

        $this->validate();

        $service->update([
            'name' => $this->name,
            'from' => $this->from,
            'driver' => $this->driver ?: null,
            'body' => $this->body,
            'sms_template_id' => $this->sms_template_id,
            'audience_filters' => $this->buildAudienceFilters(),
        ], $this->campaign);

        $this->success(
            ucfirst(__('laravel-crm::lang.campaign_stored')),
            redirectTo: route('laravel-crm.sms-campaigns.show', $this->campaign)
        );
    }

    public function openPreview(): void
    {
        $this->previewText = SmsCampaignMessage::renderPreview($this->body ?? '');
        $this->showPreview = true;
    }

    public function getSegmentCountProperty(): int
    {
        return SmsCampaignMessage::segmentCount($this->body ?? '');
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
            'organization_ids' => $this->organization_ids,
        ];
    }

    public function render(SmsCampaignService $service, SmsManager $smsManager)
    {
        $driverOptions = collect($smsManager->availableDrivers())
            ->map(fn (string $label, string $key): array => ['id' => $key, 'name' => $label])
            ->values()
            ->all();

        return view('laravel-crm::livewire.sms-campaigns.sms-campaign-edit', [
            'templates' => $this->templates(),
            'driverOptions' => $driverOptions,
            'placeholders' => SmsCampaignMessage::availablePlaceholders(),
            'labels' => Label::orderBy('name')->get()->map(fn (Label $l) => ['id' => $l->id, 'name' => $l->name])->values()->all(),
            'leadSources' => LeadSource::orderBy('name')->get()->map(fn (LeadSource $s) => ['id' => $s->id, 'name' => $s->name])->values()->all(),
            'organizations' => Organization::all()->map(fn (Organization $o) => ['id' => $o->id, 'name' => $o->name])->sortBy('name')->values()->all(),
            'matchedRecipientsCount' => $service->countMatchingRecipients($this->buildAudienceFilters()),
        ]);
    }
}
