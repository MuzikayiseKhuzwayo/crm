<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\Traits\HasSequenceAndSafetyForm;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;

class LinkedinCampaignCreate extends Component
{
    use AuthorizesRequests;
    use HasSequenceAndSafetyForm;
    use Toast;

    public function mount(): void
    {
        $this->timezone = (string) (config('laravel-crm.timezone', 'Africa/Johannesburg') ?: 'Africa/Johannesburg');
        $this->initDefaultSequenceSteps();
    }

    protected function rules(): array
    {
        return array_merge(
            $this->safetyValidationRules(),
            $this->sequenceValidationRules(),
            [
                'status' => 'required|in:'.implode(',', [
                    LinkedinCampaign::STATUS_DRAFT,
                    LinkedinCampaign::STATUS_ACTIVE,
                ]),
            ]
        );
    }

    public function save()
    {
        $this->authorize('create', LinkedinCampaign::class);

        $this->validate();

        $accountKey = trim($this->account_key) ?: 'default';
        if (strtolower((string) $this->platform) === 'linkedin') {
            $linkedinUsage = app(\VentureDrake\LaravelCrm\Services\PlanEntitlementService::class)
                ->canUseLinkedinAccountKey($accountKey);

            if (! $linkedinUsage['allowed']) {
                $this->error((string) $linkedinUsage['reason']);

                return;
            }
        }

        $campaign = LinkedinCampaign::create([
            'name' => $this->name,
            'platform' => $this->platform,
            'account_key' => $accountKey,
            'email_account_id' => $this->rotation_enabled ? null : $this->email_account_id,
            'rotation_enabled' => $this->rotation_enabled,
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
            'status' => $this->status,
            'sequence_steps' => $this->normalizedSequenceSteps(),
            'daily_connect_limit' => $this->daily_connect_limit,
            'daily_dm_limit' => $this->daily_dm_limit,
            'weekly_dm_limit' => $this->weekly_dm_limit ?? ($this->platform === LinkedinCampaign::PLATFORM_SKOOL ? LinkedinCampaign::DEFAULT_SKOOL_WEEKLY_DM_LIMIT : null),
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
            'user_owner_id' => auth()->id(),
        ]);

        $this->success(
            ucfirst(__('laravel-crm::lang.linkedin_campaign')).' '.__('laravel-crm::lang.created'),
            redirectTo: route('laravel-crm.linkedin-campaigns.show', $campaign)
        );
    }

    public function render()
    {
        return view('laravel-crm::livewire.linkedin-campaigns.linkedin-campaign-create', [
            'templates' => $this->templates(),
            'actionOptions' => $this->stepActionOptions(),
            'platformOptions' => $this->platformOptions(),
            'emailAccounts' => $this->emailAccounts(),
            'brandPersonaOptions' => $this->brandPersonaOptions(),
            'assetBlueprintOptions' => $this->assetBlueprintOptions(),
            'themePresetOptions' => $this->themePresetOptions(),
            'weekdays' => $this->weekdayOptions(),
            'timezones' => $this->timezoneOptions(),
        ]);
    }
}
