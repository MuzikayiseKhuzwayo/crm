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
            'accepted_names' => ['nullable', 'array'],
            'accepted_names.*' => ['string', 'max:255'],
            'replies' => ['nullable', 'array'],
            'replies.*.slug' => ['required_without:replies.*.participant_name', 'nullable', 'string', 'max:255'],
            'replies.*.participant_name' => ['nullable', 'string', 'max:255'],
            'replies.*.snippet' => ['nullable', 'string'],
            'replies.*.replied_at' => ['nullable', 'date'],
            'replies.*.timestamp_precision' => ['nullable', 'string', 'in:exact,parsed,estimated'],
            'outbound' => ['nullable', 'array'],
            'outbound.*.slug' => ['required_without:outbound.*.participant_name', 'nullable', 'string', 'max:255'],
            'outbound.*.participant_name' => ['nullable', 'string', 'max:255'],
            'outbound.*.snippet' => ['required', 'string'],
            'outbound.*.sent_at' => ['nullable', 'date'],
            'outbound.*.timestamp_precision' => ['nullable', 'string', 'in:exact,parsed,estimated'],
            'comment_replies' => ['nullable', 'array'],
            'comment_replies.*.slug' => ['required', 'string', 'max:255'],
            'comment_replies.*.snippet' => ['nullable', 'string'],
            'comment_replies.*.post_url' => ['nullable', 'string', 'max:500'],
            'comment_replies.*.replied_at' => ['nullable', 'date'],
            'comment_replies.*.timestamp_precision' => ['nullable', 'string', 'in:exact,parsed,estimated'],
        ];
    }
}
