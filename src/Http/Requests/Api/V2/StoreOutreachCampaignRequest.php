<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;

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
            'owner' => ['nullable'],
            'user_owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['nullable', 'string', Rule::in([
                LinkedinCampaign::STATUS_DRAFT,
                LinkedinCampaign::STATUS_ACTIVE,
                LinkedinCampaign::STATUS_PAUSED,
            ])],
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
