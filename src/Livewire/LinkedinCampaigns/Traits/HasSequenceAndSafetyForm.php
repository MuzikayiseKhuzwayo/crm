<?php

namespace VentureDrake\LaravelCrm\Livewire\LinkedinCampaigns\Traits;

use DateTimeZone;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;
use VentureDrake\LaravelCrm\Services\OutreachAssetThemeResolver;

trait HasSequenceAndSafetyForm
{
    public string $name = '';

    public string $platform = LinkedinCampaign::PLATFORM_LINKEDIN;

    public string $account_key = 'default';

    public ?int $email_account_id = null;

    public bool $rotation_enabled = false;

    public string $brand_persona = '';

    public string $community_url = '';

    public string $reply_booking_url = '';

    public string $reply_knowledge_snippet = '';

    public string $asset_modal_eyebrow = '';

    public string $asset_modal_hook = '';

    public string $asset_modal_body = '';

    public string $asset_modal_cta = '';

    public string $asset_modal_reassurance = '';

    public ?int $asset_modal_delay_seconds = null;

    // Campaign Asset Blueprint & Brand Kit overrides
    public string $asset_blueprint_key = '';

    public string $asset_target_business_label = '';

    public string $asset_kpi_labels = '';

    public string $asset_offer_angle = '';

    public string $brand_kit_theme_preset = '';

    public string $brand_kit_accent_color = '';

    public string $brand_kit_brand_name = '';

    public string $brand_kit_brand_subtitle = '';

    public string $brand_kit_brand_footer_left = '';

    public string $brand_kit_brand_email = '';

    public string $brand_kit_logo_url = '';

    public bool $warmup_enabled = false;

    public int $warmup_cap_percent = 40;

    public string $status = LinkedinCampaign::STATUS_DRAFT;

    /** @var array<int, array<string, mixed>> */
    public array $sequence_steps = [];

    public int $daily_connect_limit = 15;

    public int $daily_dm_limit = 30;

    public ?int $weekly_dm_limit = null;

    public int $weekly_connect_limit = 80;

    public int $daily_follow_limit = 30;

    public int $daily_like_limit = 60;

    public int $daily_comment_limit = 15;

    public int $min_delay_seconds = 180;

    public int $max_delay_seconds = 420;

    /** @var array<int, int|string> */
    public array $active_days = [1, 2, 3, 4, 5];

    public int $active_start_hour = 8;

    public int $active_end_hour = 18;

    public string $timezone = 'Africa/Johannesburg';

    protected function initDefaultSequenceSteps(): void
    {
        $this->sequence_steps = [
            [
                'step' => 1,
                'action' => 'connect',
                'delay_hours' => 0,
                'template_id' => null,
                'body' => 'Hi {{first_name}}, {{personalized_opener}} Would love to connect!',
            ],
            [
                'step' => 2,
                'action' => 'dm',
                'delay_hours' => 4,
                'template_id' => null,
                'body' => 'Thanks for connecting, {{first_name}}! Curious how you are handling outreach at {{company}} right now?',
            ],
            [
                'step' => 3,
                'action' => 'follow_up',
                'delay_hours' => 72,
                'template_id' => null,
                'body' => 'Just bumping this to the top of your inbox, {{first_name}} — happy to share a quick 2-minute walkthrough if helpful.',
            ],
        ];
    }

    protected function fillFormFromCampaign(LinkedinCampaign $campaign): void
    {
        $this->name = (string) $campaign->name;
        $this->platform = $campaign->effectivePlatform();
        $this->account_key = $campaign->effectiveAccountKey();
        $this->email_account_id = $campaign->email_account_id ? (int) $campaign->email_account_id : null;
        $this->rotation_enabled = (bool) $campaign->rotation_enabled;
        $this->brand_persona = (string) ($campaign->brand_persona ?? '');
        $this->community_url = (string) ($campaign->community_url ?? '');
        $this->reply_booking_url = (string) ($campaign->reply_booking_url ?? '');
        $this->reply_knowledge_snippet = (string) ($campaign->reply_knowledge_snippet ?? '');
        $this->asset_modal_eyebrow = (string) ($campaign->asset_modal_eyebrow ?? '');
        $this->asset_modal_hook = (string) ($campaign->asset_modal_hook ?? '');
        $this->asset_modal_body = (string) ($campaign->asset_modal_body ?? '');
        $this->asset_modal_cta = (string) ($campaign->asset_modal_cta ?? '');
        $this->asset_modal_reassurance = (string) ($campaign->asset_modal_reassurance ?? '');
        $this->asset_modal_delay_seconds = $campaign->asset_modal_delay_seconds !== null ? (int) $campaign->asset_modal_delay_seconds : null;

        $blueprint = is_array($campaign->asset_blueprint_json) ? $campaign->asset_blueprint_json : [];
        $this->asset_blueprint_key = (string) ($blueprint['blueprint_key'] ?? $blueprint['key'] ?? '');
        $this->asset_target_business_label = (string) ($blueprint['target_business_label'] ?? '');
        $this->asset_kpi_labels = is_array($blueprint['kpi_labels'] ?? null)
            ? implode(', ', array_filter(array_map('strval', $blueprint['kpi_labels'])))
            : '';
        $this->asset_offer_angle = (string) ($blueprint['offer_angle'] ?? '');

        $brandKit = is_array($campaign->brand_kit_json) ? $campaign->brand_kit_json : [];
        $this->brand_kit_theme_preset = (string) ($brandKit['theme_preset'] ?? '');
        $this->brand_kit_accent_color = (string) ($brandKit['accent_color'] ?? '');
        $this->brand_kit_brand_name = (string) ($brandKit['brand_name'] ?? '');
        $this->brand_kit_brand_subtitle = (string) ($brandKit['brand_subtitle'] ?? '');
        $this->brand_kit_brand_footer_left = (string) ($brandKit['brand_footer_left'] ?? '');
        $this->brand_kit_brand_email = (string) ($brandKit['brand_email'] ?? '');
        $this->brand_kit_logo_url = (string) ($brandKit['logo_url'] ?? '');

        $this->warmup_enabled = (bool) $campaign->warmup_enabled;
        $this->warmup_cap_percent = (int) ($campaign->warmup_cap_percent ?: 40);
        $this->status = (string) $campaign->status;
        $this->daily_connect_limit = (int) $campaign->daily_connect_limit;
        $this->daily_dm_limit = (int) $campaign->daily_dm_limit;
        $this->weekly_dm_limit = $campaign->weekly_dm_limit !== null ? (int) $campaign->weekly_dm_limit : null;
        $this->weekly_connect_limit = (int) $campaign->weekly_connect_limit;
        $this->daily_follow_limit = (int) ($campaign->daily_follow_limit ?? 30);
        $this->daily_like_limit = (int) ($campaign->daily_like_limit ?? 60);
        $this->daily_comment_limit = (int) ($campaign->daily_comment_limit ?? 15);
        $this->min_delay_seconds = (int) $campaign->min_delay_seconds;
        $this->max_delay_seconds = (int) $campaign->max_delay_seconds;
        $this->active_days = array_values(array_map('intval', is_array($campaign->active_days) ? $campaign->active_days : [1, 2, 3, 4, 5]));
        $this->active_start_hour = (int) $campaign->active_start_hour;
        $this->active_end_hour = (int) $campaign->active_end_hour;
        $this->timezone = (string) ($campaign->timezone ?: 'Africa/Johannesburg');

        $steps = is_array($campaign->sequence_steps) ? $campaign->sequence_steps : [];
        if (empty($steps)) {
            $this->sequence_steps = [];
        } else {
            usort($steps, static fn (array $a, array $b): int => ((int) ($a['step'] ?? 0)) <=> ((int) ($b['step'] ?? 0)));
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
            }, $steps, array_keys($steps)));
        }
    }

    public function addStep(string $action = 'follow_up'): void
    {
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

        unset($this->sequence_steps[$index]);
        $this->reindexSequenceSteps();
    }

    public function moveStepUp(int $index): void
    {
        if ($index <= 0 || ! isset($this->sequence_steps[$index])) {
            return;
        }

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

        [$this->sequence_steps[$index], $this->sequence_steps[$index + 1]] = [
            $this->sequence_steps[$index + 1],
            $this->sequence_steps[$index],
        ];

        $this->reindexSequenceSteps();
    }

    protected function reindexSequenceSteps(): void
    {
        $this->sequence_steps = array_values($this->sequence_steps);

        foreach ($this->sequence_steps as $i => &$step) {
            $step['step'] = $i + 1;
        }
        unset($step);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function normalizedSequenceSteps(): array
    {
        $normalized = [];

        foreach (array_values($this->sequence_steps) as $i => $step) {
            $templateId = isset($step['template_id']) && $step['template_id'] !== '' && $step['template_id'] !== null
                ? (int) $step['template_id']
                : null;

            $item = [
                'step' => $i + 1,
                'action' => (string) ($step['action'] ?? 'connect'),
                'delay_hours' => max(0, (int) ($step['delay_hours'] ?? 0)),
            ];

            if ($templateId !== null) {
                $item['template_id'] = $templateId;
            }

            $body = trim((string) ($step['body'] ?? ''));
            if ($body !== '') {
                $item['body'] = $body;
            }

            if ($item['action'] === 'send_email') {
                $subject = trim((string) ($step['subject'] ?? ''));
                if ($subject !== '') {
                    $item['subject'] = $subject;
                }
            }

            if ($item['action'] === 'like_posts' && ! empty($step['count'])) {
                $item['count'] = max(1, (int) $step['count']);
            }

            if ($item['action'] === 'comment') {
                if (! empty($step['tone'])) {
                    $item['tone'] = trim((string) $step['tone']);
                }
                if (! empty($step['prompt_hint'])) {
                    $item['prompt_hint'] = trim((string) $step['prompt_hint']);
                }
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    protected function sequenceValidationRules(): array
    {
        return [
            'sequence_steps' => 'required|array|min:1',
            'sequence_steps.*.action' => 'required|in:connect,follow,like_posts,comment,dm,follow_up,send_email',
            'sequence_steps.*.delay_hours' => 'required|integer|min:0|max:2160',
            'sequence_steps.*.template_id' => 'nullable|integer',
            'sequence_steps.*.subject' => 'nullable|string|max:255',
            'sequence_steps.*.body' => 'nullable|string|max:8000',
            'sequence_steps.*.count' => 'nullable|integer|min:1|max:20',
            'sequence_steps.*.tone' => 'nullable|string|max:64',
            'sequence_steps.*.prompt_hint' => 'nullable|string|max:500',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function safetyValidationRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'platform' => 'required|in:'.implode(',', LinkedinCampaign::PLATFORMS),
            'account_key' => 'required|string|max:64',
            'email_account_id' => 'nullable|integer',
            'rotation_enabled' => 'boolean',
            'brand_persona' => 'nullable|string|max:64',
            'community_url' => 'nullable|string|max:255',
            'reply_booking_url' => 'nullable|url|max:500',
            'reply_knowledge_snippet' => 'nullable|string|max:4000',
            'asset_modal_eyebrow' => 'nullable|string|max:255',
            'asset_modal_hook' => 'nullable|string|max:255',
            'asset_modal_body' => 'nullable|string|max:2000',
            'asset_modal_cta' => 'nullable|string|max:120',
            'asset_modal_reassurance' => 'nullable|string|max:255',
            'asset_modal_delay_seconds' => 'nullable|integer|min:1|max:120',
            'asset_blueprint_key' => 'nullable|string|max:64',
            'asset_target_business_label' => 'nullable|string|max:120',
            'asset_kpi_labels' => 'nullable|string|max:500',
            'asset_offer_angle' => 'nullable|string|max:1000',
            'brand_kit_theme_preset' => 'nullable|string|in:,obsidian,paper,clean-saas,midnight',
            'brand_kit_accent_color' => ['nullable', 'string', 'max:16', 'regex:/^(#?[0-9a-fA-F]{3}|#?[0-9a-fA-F]{6})?$/'],
            'brand_kit_brand_name' => 'nullable|string|max:120',
            'brand_kit_brand_subtitle' => 'nullable|string|max:160',
            'brand_kit_brand_footer_left' => 'nullable|string|max:200',
            'brand_kit_brand_email' => 'nullable|email|max:160',
            'brand_kit_logo_url' => 'nullable|url|max:500',
            'warmup_enabled' => 'boolean',
            'warmup_cap_percent' => 'required|integer|min:1|max:100',
            'daily_connect_limit' => 'required|integer|min:1|max:100',
            'daily_dm_limit' => 'required|integer|min:1|max:200',
            'weekly_dm_limit' => 'nullable|integer|min:1|max:500',
            'weekly_connect_limit' => 'required|integer|min:1|max:500',
            'daily_follow_limit' => 'required|integer|min:1|max:500',
            'daily_like_limit' => 'required|integer|min:1|max:1000',
            'daily_comment_limit' => 'required|integer|min:1|max:200',
            'min_delay_seconds' => 'required|integer|min:10|max:3600',
            'max_delay_seconds' => 'required|integer|gte:min_delay_seconds|max:7200',
            'active_days' => 'required|array|min:1',
            'active_days.*' => 'integer|between:1,7',
            'active_start_hour' => 'required|integer|between:0,23',
            'active_end_hour' => 'required|integer|gt:active_start_hour|max:24',
            'timezone' => 'required|timezone',
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function stepActionOptions(): array
    {
        return [
            ['id' => 'connect', 'name' => 'Send Connection / Friend Request'],
            ['id' => 'follow', 'name' => 'Follow Profile'],
            ['id' => 'like_posts', 'name' => 'Like Recent Posts'],
            ['id' => 'comment', 'name' => 'Post AI Comment'],
            ['id' => 'dm', 'name' => 'Send Direct Message (DM)'],
            ['id' => 'follow_up', 'name' => 'Send Follow-up Message'],
            ['id' => 'send_email', 'name' => 'Send Email (Server-side)'],
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function platformOptions(): array
    {
        return [
            ['id' => LinkedinCampaign::PLATFORM_LINKEDIN, 'name' => 'LinkedIn'],
            ['id' => LinkedinCampaign::PLATFORM_EMAIL, 'name' => 'Email (Cold Outreach Sequence)'],
            ['id' => LinkedinCampaign::PLATFORM_SKOOL, 'name' => 'Skool'],
            ['id' => LinkedinCampaign::PLATFORM_X, 'name' => 'X (Twitter)'],
            ['id' => LinkedinCampaign::PLATFORM_INSTAGRAM, 'name' => 'Instagram'],
            ['id' => LinkedinCampaign::PLATFORM_FACEBOOK, 'name' => 'Facebook'],
            ['id' => LinkedinCampaign::PLATFORM_REDDIT, 'name' => 'Reddit (HITL Copilot)'],
        ];
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    public function emailAccounts(): array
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

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function brandPersonaOptions(): array
    {
        return [
            ['id' => '', 'name' => 'Default (Auto)'],
            ['id' => LinkedinCampaign::PERSONA_DUBSTRATA, 'name' => 'Dubstrata (Quant / Market Microstructure)'],
            ['id' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA, 'name' => 'Techfusion Automata (Systems & Automation)'],
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function assetBlueprintOptions(): array
    {
        return OutreachAssetBlueprintRegistry::options();
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function themePresetOptions(): array
    {
        return OutreachAssetThemeResolver::presetOptions();
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function normalizedBrandKitJson(): ?array
    {
        $kit = array_filter([
            'theme_preset' => trim($this->brand_kit_theme_preset),
            'accent_color' => trim($this->brand_kit_accent_color) !== ''
                ? OutreachAssetThemeResolver::normalizeHex($this->brand_kit_accent_color, '')
                : '',
            'brand_name' => trim($this->brand_kit_brand_name),
            'brand_subtitle' => trim($this->brand_kit_brand_subtitle),
            'brand_footer_left' => trim($this->brand_kit_brand_footer_left),
            'brand_email' => trim($this->brand_kit_brand_email),
            'logo_url' => trim($this->brand_kit_logo_url),
        ], static fn (string $v): bool => $v !== '');

        return $kit !== [] ? $kit : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function normalizedAssetBlueprintJson(): ?array
    {
        $key = trim($this->asset_blueprint_key);
        $targetLabel = trim($this->asset_target_business_label);
        $offerAngle = trim($this->asset_offer_angle);
        $kpis = array_values(array_filter(
            array_map('trim', explode(',', $this->asset_kpi_labels)),
            static fn (string $k): bool => $k !== ''
        ));

        if ($key === '' && $targetLabel === '' && $offerAngle === '' && $kpis === []) {
            return null;
        }

        $blueprint = [
            'blueprint_key' => $key !== '' ? $key : OutreachAssetBlueprintRegistry::BLUEPRINT_CUSTOM,
        ];

        if ($targetLabel !== '') {
            $blueprint['target_business_label'] = $targetLabel;
        }
        if ($kpis !== []) {
            $blueprint['kpi_labels'] = $kpis;
        }
        if ($offerAngle !== '') {
            $blueprint['offer_angle'] = $offerAngle;
        }

        return $blueprint;
    }

    /**
     * @return array<int, array{id: int, label: string}>
     */
    public function weekdayOptions(): array
    {
        return [
            ['id' => 1, 'label' => 'Mon'],
            ['id' => 2, 'label' => 'Tue'],
            ['id' => 3, 'label' => 'Wed'],
            ['id' => 4, 'label' => 'Thu'],
            ['id' => 5, 'label' => 'Fri'],
            ['id' => 6, 'label' => 'Sat'],
            ['id' => 7, 'label' => 'Sun'],
        ];
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function timezoneOptions(): array
    {
        $common = [
            'Africa/Johannesburg',
            'UTC',
            'Europe/London',
            'Europe/Berlin',
            'America/New_York',
            'America/Chicago',
            'America/Denver',
            'America/Los_Angeles',
            'Asia/Dubai',
            'Asia/Singapore',
            'Australia/Sydney',
        ];

        if ($this->timezone && ! in_array($this->timezone, $common, true) && in_array($this->timezone, DateTimeZone::listIdentifiers(), true)) {
            array_unshift($common, $this->timezone);
        }

        return array_map(static fn (string $tz): array => ['id' => $tz, 'name' => $tz], $common);
    }

    public function templates()
    {
        return LinkedinTemplate::orderBy('type')->orderBy('name')->get();
    }
}
