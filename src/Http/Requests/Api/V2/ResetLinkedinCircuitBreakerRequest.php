<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;

class ResetLinkedinCircuitBreakerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'resume' => ['nullable', 'boolean'],
            'campaign_id' => ['nullable', 'string', 'uuid'],
            'platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'account_key' => ['nullable', 'string', 'max:64'],
        ];
    }
}
