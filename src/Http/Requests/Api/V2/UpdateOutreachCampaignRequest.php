<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;

class UpdateOutreachCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'account_key' => ['sometimes', 'nullable', 'string', 'max:100'],
            'brand_persona' => ['sometimes', 'nullable', 'string', 'max:100'],
            'community_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'owner' => ['sometimes', 'nullable'],
            'user_owner_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'status' => ['sometimes', 'string', Rule::in([
                LinkedinCampaign::STATUS_DRAFT,
                LinkedinCampaign::STATUS_ACTIVE,
                LinkedinCampaign::STATUS_PAUSED,
            ])],
            'warmup_enabled' => ['sometimes', 'boolean'],
            'warmup_cap_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'daily_connect_limit' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'daily_dm_limit' => ['sometimes', 'integer', 'min:0', 'max:500'],
            'weekly_dm_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'weekly_connect_limit' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'daily_follow_limit' => ['sometimes', 'integer', 'min:0', 'max:500'],
            'daily_like_limit' => ['sometimes', 'integer', 'min:0', 'max:500'],
            'daily_comment_limit' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'min_delay_seconds' => ['sometimes', 'integer', 'min:0', 'max:3600'],
            'max_delay_seconds' => ['sometimes', 'integer', 'min:0', 'max:7200'],
            'active_days' => ['sometimes', 'array'],
            'active_days.*' => ['integer', 'min:1', 'max:7'],
            'active_start_hour' => ['sometimes', 'integer', 'min:0', 'max:23'],
            'active_end_hour' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'timezone' => ['sometimes', 'string', 'max:100'],
            'sequence_steps' => ['sometimes', 'array'],
        ];
    }
}
