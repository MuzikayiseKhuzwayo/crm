<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\Traits\HasSequenceAndSafetyForm;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;

class LinkedinCampaignCreate extends Component
{
    use AuthorizesRequests;
    use HasSequenceAndSafetyForm;
    use Toast;

    public int $step = 1;

    public bool $sequenceCustomized = false;

    public string $appliedBlueprintSequenceKey = '';

    public function mount(): void
    {
        $this->timezone = (string) (config('laravel-crm.timezone', 'Africa/Johannesburg') ?: 'Africa/Johannesburg');
        $this->initDefaultSequenceSteps();
    }

    public function updatedSequenceSteps(): void
    {
        $this->sequenceCustomized = true;
    }

    public function addStep(string $action = 'follow_up'): void
    {
        $this->sequenceCustomized = true;
        $nextNumber = count($this->sequence_steps) + 1;

        if ($nextNumber === 1 && $action === 'follow_up') {
            $action = match ($this->platform) {
                LinkedinCampaign::PLATFORM_EMAIL => 'send_email',
                LinkedinCampaign::PLATFORM_LINKEDIN => 'connect',
                default => 'follow',
            };
        }

        $defaultDelay = match ($action) {
            'connect', 'follow', 'send_email' => $nextNumber === 1 ? 0 : 72,
            'like_posts', 'comment' => $nextNumber === 1 ? 0 : 12,
            'dm' => 4,
            default => 72,
        };

        $this->sequence_steps[] = [
            'step' => $nextNumber,
            'action' => $action,
            'delay_hours' => $defaultDelay,
            'template_id' => null,
            'subject' => '',
            'body' => '',
            'count' => $action === 'like_posts' ? 3 : null,
            'tone' => null,
            'prompt_hint' => null,
        ];
    }

    public function removeStep(int $index): void
    {
        if (! isset($this->sequence_steps[$index])) {
            return;
        }

        $this->sequenceCustomized = true;
        unset($this->sequence_steps[$index]);
        $this->reindexSequenceSteps();
    }

    public function moveStepUp(int $index): void
    {
        if ($index <= 0 || ! isset($this->sequence_steps[$index])) {
            return;
        }

        $this->sequenceCustomized = true;
        [$this->sequence_steps[$index - 1], $this->sequence_steps[$index]] = [
            $this->sequence_steps[$index],
            $this->sequence_steps[$index - 1],
        ];
        $this->reindexSequenceSteps();
    }

    public function moveStepDown(int $index): void
    {
        if (! isset($this->sequence_steps[$index]) || ! isset($this->sequence_steps[$index + 1])) {
            return;
        }

        $this->sequenceCustomized = true;
        [$this->sequence_steps[$index], $this->sequence_steps[$index + 1]] = [
            $this->sequence_steps[$index + 1],
            $this->sequence_steps[$index],
        ];
        $this->reindexSequenceSteps();
    }

    public function nextStep(): void
    {
        $this->validate($this->rulesForStep($this->step));

        $previousStep = $this->step;
        $this->step = min(4, $this->step + 1);

        if ($previousStep === 2 && $this->step === 3) {
            $blueprintKey = trim($this->asset_blueprint_key);
            $signature = $blueprintKey.':'.$this->platform;
            if ($blueprintKey !== '' && ! $this->sequenceCustomized && $this->appliedBlueprintSequenceKey !== $signature) {
                $this->loadBlueprintStarterSequence(silent: true);
            }
        }
    }

    public function previousStep(): void
    {
        $this->step = max(1, $this->step - 1);
    }

    public function goToStep(int $targetStep): void
    {
        $target = max(1, min(4, $targetStep));
        if ($target <= $this->step) {
            $this->step = $target;

            return;
        }

        while ($this->step < $target) {
            $this->nextStep();
        }
    }

    public function loadBlueprintStarterSequence(bool $silent = false): void
    {
        $blueprintKey = trim($this->asset_blueprint_key) !== ''
            ? trim($this->asset_blueprint_key)
            : OutreachAssetBlueprintRegistry::BLUEPRINT_CUSTOM;

        $starter = OutreachAssetBlueprintRegistry::starterSequenceFor($blueprintKey, $this->platform);

        $this->sequence_steps = array_values(array_map(static function (array $step, int $idx): array {
            return [
                'step' => $idx + 1,
                'action' => (string) ($step['action'] ?? ($idx === 0 ? 'connect' : 'dm')),
                'delay_hours' => (int) ($step['delay_hours'] ?? ($idx === 0 ? 0 : 24)),
                'template_id' => ! empty($step['template_id']) ? (int) $step['template_id'] : null,
                'subject' => (string) ($step['subject'] ?? ''),
                'body' => (string) ($step['body'] ?? ''),
                'count' => isset($step['count']) ? (int) $step['count'] : null,
                'tone' => isset($step['tone']) ? (string) $step['tone'] : null,
                'prompt_hint' => isset($step['prompt_hint']) ? (string) $step['prompt_hint'] : null,
            ];
        }, $starter, array_keys($starter)));

        $this->appliedBlueprintSequenceKey = trim($this->asset_blueprint_key).':'.$this->platform;
        $this->sequenceCustomized = false;

        if (! $silent) {
            $this->success('Loaded starter sequence for '.($this->asset_blueprint_key ?: 'custom').' ('.strtoupper($this->platform).').');
        }
    }

    public function getDraftPreviewUrlProperty(): string
    {
        $query = array_filter([
            'blueprint' => trim($this->asset_blueprint_key),
            'preset' => trim($this->brand_kit_theme_preset),
            'accent' => trim($this->brand_kit_accent_color),
            'brand_name' => trim($this->brand_kit_brand_name),
            'brand_subtitle' => trim($this->brand_kit_brand_subtitle),
            'brand_email' => trim($this->brand_kit_brand_email),
            'brand_footer_left' => trim($this->brand_kit_brand_footer_left),
            'logo_url' => trim($this->brand_kit_logo_url),
            'booking_url' => trim($this->reply_booking_url),
            'modal_eyebrow' => trim($this->asset_modal_eyebrow),
            'modal_hook' => trim($this->asset_modal_hook),
            'modal_body' => trim($this->asset_modal_body),
            'modal_cta' => trim($this->asset_modal_cta),
            'modal_reassurance' => trim($this->asset_modal_reassurance),
            'delay_seconds' => $this->asset_modal_delay_seconds !== null && $this->asset_modal_delay_seconds > 0
                ? (string) (int) $this->asset_modal_delay_seconds
                : '',
        ], static fn (string $v): bool => $v !== '');

        return route('laravel-crm.outreach.asset-preview.draft', $query);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rulesForStep(int $step): array
    {
        $all = $this->rules();

        return match ($step) {
            1 => array_intersect_key($all, array_flip([
                'name',
                'platform',
                'account_key',
                'email_account_id',
                'rotation_enabled',
                'brand_persona',
                'community_url',
                'status',
            ])),
            2 => array_intersect_key($all, array_flip([
                'asset_blueprint_key',
                'asset_target_business_label',
                'asset_kpi_labels',
                'asset_offer_angle',
                'brand_kit_theme_preset',
                'brand_kit_accent_color',
                'brand_kit_brand_name',
                'brand_kit_brand_subtitle',
                'brand_kit_brand_footer_left',
                'brand_kit_brand_email',
                'brand_kit_logo_url',
                'reply_booking_url',
                'reply_knowledge_snippet',
                'asset_modal_eyebrow',
                'asset_modal_hook',
                'asset_modal_body',
                'asset_modal_cta',
                'asset_modal_reassurance',
                'asset_modal_delay_seconds',
            ])),
            3 => $this->sequenceValidationRules(),
            default => $all,
        };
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
            'draftPreviewUrl' => $this->draftPreviewUrl,
        ]);
    }
}
