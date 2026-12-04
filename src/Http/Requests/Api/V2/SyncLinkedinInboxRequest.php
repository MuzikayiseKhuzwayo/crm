<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;

class SyncLinkedinInboxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'account_key' => ['nullable', 'string', 'max:64'],
            'accepted_slugs' => ['nullable', 'array'],
            'accepted_slugs.*' => ['string', 'max:255'],
            'replies' => ['nullable', 'array'],
            'replies.*.slug' => ['required', 'string', 'max:255'],
            'replies.*.snippet' => ['nullable', 'string'],
            'replies.*.replied_at' => ['nullable', 'date'],
            'replies.*.timestamp_precision' => ['nullable', 'string', 'in:exact,parsed,estimated'],
            'outbound' => ['nullable', 'array'],
            'outbound.*.slug' => ['required', 'string', 'max:255'],
            'outbound.*.snippet' => ['required', 'string'],
            'outbound.*.sent_at' => ['nullable', 'date'],
            'outbound.*.timestamp_precision' => ['nullable', 'string', 'in:exact,parsed,estimated'],
        ];
    }
}
