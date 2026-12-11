<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;

class ClaimLinkedinTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'worker_id' => ['required', 'string', 'max:255'],
            'account_key' => ['nullable', 'string', 'max:64'],
            'platforms' => ['nullable', 'array'],
            'platforms.*' => ['string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'lease_seconds' => ['nullable', 'integer', 'min:60', 'max:1800'],
            'action_filter' => ['nullable', 'string', 'in:all,connect,follow,like_posts,comment,dm'],
        ];
    }
}
