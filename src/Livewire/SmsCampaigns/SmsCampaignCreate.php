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

class SmsCampaignCreate extends Component
{
    use AuthorizesRequests;
    use Toast;

    public ?string $name = null;

    public ?int $sms_template_id = null;

    public ?string $from = null;

    public ?string $driver = null;

    public ?string $body = null;

    public string $send_mode = 'now';

    public ?string $scheduled_at = null;

    public string $audience_mode = 'all';

    /** @var array<int, int|string> */
    public array $label_ids = [];

    /** @var array<int, int|string> */
    public array $lead_source_ids = [];

    /** @var array<int, int|string> */
    public array $organization_ids = [];

    public bool $showPreview = false;

    public string $previewText = '';

    public function mount(SmsManager $smsManager): void
    {
        $this->from = $smsManager->defaultFrom();
    }

    protected function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'from' => 'nullable|string|max:32',
            'driver' => 'nullable|string|in:android,telnyx,twilio,custom_http,clicksend,whatsapp_cloud,twilio_whatsapp',
            'body' => 'required|string|max:1530',
            'send_mode' => 'required|in:now,schedule',
            'scheduled_at' => 'required_if:send_mode,schedule|nullable|date|after:now',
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
        $this->authorize('create', SmsCampaign::class);

        $smsAccess = app(\VentureDrake\LaravelCrm\Services\PlanEntitlementService::class)->canUseSmsWhatsapp();
        if (! $smsAccess['allowed']) {
            $this->error((string) $smsAccess['reason']);

            return;
        }

        $this->validate();

        $campaign = $service->create([
            'name' => $this->name,
            'from' => $this->from,
            'driver' => $this->driver ?: null,
            'body' => $this->body,
            'sms_template_id' => $this->sms_template_id,
            'audience_filters' => $this->buildAudienceFilters(),
        ]);

        $service->schedule($campaign, $this->send_mode === 'schedule' ? $this->scheduled_at : null);

        $this->success(
            ucfirst(__('laravel-crm::lang.campaign_stored')),
            redirectTo: route('laravel-crm.sms-campaigns.show', $campaign)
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

        return view('laravel-crm::livewire.sms-campaigns.sms-campaign-create', [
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
