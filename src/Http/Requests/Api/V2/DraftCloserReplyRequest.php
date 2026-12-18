<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Services\CloserReplyDraftService;

class DraftCloserReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'platform' => ['required', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'slug' => ['nullable', 'string', 'max:255'],
            'handle' => ['nullable', 'string', 'max:255'],
            'participant_name' => ['nullable', 'string', 'max:255'],
            'profile_url' => ['nullable', 'string', 'max:500'],
            'thread_url' => ['nullable', 'string', 'max:500'],
            'account_key' => ['nullable', 'string', 'max:64'],
            'tweak' => ['nullable', 'string', Rule::in(CloserReplyDraftService::TWEAKS)],
            'offer_override' => ['nullable', 'string', 'max:120'],
            'create_lead_if_missing' => ['nullable', 'boolean'],
            'messages' => ['nullable', 'array', 'max:200'],
            'messages.*.direction' => ['required_with:messages', 'string', Rule::in(['inbound', 'outbound'])],
            'messages.*.body' => ['required_with:messages', 'string', 'max:10000'],
            'messages.*.sender_name' => ['nullable', 'string', 'max:255'],
            'messages.*.sender_handle' => ['nullable', 'string', 'max:255'],
            'messages.*.occurred_at' => ['nullable', 'date'],
            'messages.*.raw_timestamp' => ['nullable', 'string', 'max:120'],
            'messages.*.timestamp_precision' => ['nullable', 'string', Rule::in(['exact', 'parsed', 'estimated'])],
            'messages.*.message_index' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
