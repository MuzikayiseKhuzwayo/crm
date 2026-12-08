<?php

namespace VentureDrake\LaravelCrm\Livewire\EmailCampaigns;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Mail\EmailCampaignMessage;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailCampaign;
use VentureDrake\LaravelCrm\Models\EmailTemplate;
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

    public function render()
    {
        return view('laravel-crm::livewire.email-campaigns.email-campaign-edit', [
            'templates' => $this->templates(),
            'emailAccounts' => $this->emailAccounts(),
            'placeholders' => EmailCampaignMessage::availablePlaceholders(),
        ]);
    }
}
