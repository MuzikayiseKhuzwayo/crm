<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;

class StoreOutreachCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'account_key' => ['nullable', 'string', 'max:100'],
            'brand_persona' => ['nullable', 'string', 'max:100'],
            'community_url' => ['nullable', 'string', 'max:500'],
            'reply_booking_url' => ['nullable', 'string', 'max:500'],
            'reply_knowledge_snippet' => ['nullable', 'string', 'max:20000'],
            'asset_modal_eyebrow' => ['nullable', 'string', 'max:255'],
            'asset_modal_hook' => ['nullable', 'string', 'max:255'],
            'asset_modal_body' => ['nullable', 'string', 'max:5000'],
            'asset_modal_cta' => ['nullable', 'string', 'max:120'],
            'asset_modal_reassurance' => ['nullable', 'string', 'max:255'],
            'asset_modal_delay_seconds' => ['nullable', 'integer', 'min:0', 'max:600'],
            'blueprint_key' => ['nullable', 'string', Rule::in(array_keys(OutreachAssetBlueprintRegistry::all()))],
            'brand_kit_json' => ['nullable', 'array'],
            'brand_kit' => ['nullable', 'array'],
            'asset_blueprint_json' => ['nullable', 'array'],
            'asset_blueprint' => ['nullable', 'array'],
            'owner' => ['nullable'],
            'user_owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['nullable', 'string', Rule::in([
                LinkedinCampaign::STATUS_DRAFT,
                LinkedinCampaign::STATUS_ACTIVE,
                LinkedinCampaign::STATUS_PAUSED,
            ])],
            'priority' => ['nullable', 'integer', 'min:-1000', 'max:1000'],
            'warmup_enabled' => ['nullable', 'boolean'],
            'warmup_cap_percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'daily_connect_limit' => ['nullable', 'integer', 'min:0', 'max:200'],
            'daily_dm_limit' => ['nullable', 'integer', 'min:0', 'max:500'],
            'weekly_dm_limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'weekly_connect_limit' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'daily_follow_limit' => ['nullable', 'integer', 'min:0', 'max:500'],
            'daily_like_limit' => ['nullable', 'integer', 'min:0', 'max:500'],
            'daily_comment_limit' => ['nullable', 'integer', 'min:0', 'max:200'],
            'min_delay_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'max_delay_seconds' => ['nullable', 'integer', 'min:0', 'max:7200'],
            'active_days' => ['nullable', 'array'],
            'active_days.*' => ['integer', 'min:1', 'max:7'],
            'active_start_hour' => ['nullable', 'integer', 'min:0', 'max:23'],
            'active_end_hour' => ['nullable', 'integer', 'min:1', 'max:24'],
            'timezone' => ['nullable', 'string', 'max:100'],
            'sequence_steps' => ['nullable', 'array'],
            'find_or_create' => ['nullable', 'boolean'],
        ];
    }
}
