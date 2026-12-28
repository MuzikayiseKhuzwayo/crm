<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachActivity;

class SyncOutreachActivitiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isBackfillMode = strtolower((string) $this->input('mode', 'live')) === 'backfill';

        return [
            'platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'account_key' => ['nullable', 'string', 'max:64'],
            'mode' => ['nullable', 'string', Rule::in(['live', 'backfill'])],
            'backfill_cursor_id' => ['nullable', 'integer'],
            'reached_thread_start' => ['nullable', 'boolean'],
            'conversations' => ['nullable', 'array', 'max:100'],
            'conversations.*.recipient_external_id' => ['nullable', 'string', 'max:255'],
            'conversations.*.handle' => ['nullable', 'string', 'max:512'],
            'conversations.*.member_urn' => ['nullable', 'string', 'max:255'],
            'conversations.*.participant_name' => ['nullable', 'string', 'max:255'],
            'conversations.*.platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'conversations.*.account_key' => ['nullable', 'string', 'max:64'],
            'conversations.*.thread_url' => ['nullable', 'string', 'max:2048'],
            'conversations.*.backfill_cursor_id' => ['nullable', 'integer'],
            'conversations.*.reached_thread_start' => ['nullable', 'boolean'],
            'conversations.*.messages' => $isBackfillMode
                ? ['present', 'array', 'max:200']
                : ['required', 'array', 'min:1', 'max:200'],
            'conversations.*.messages.*.direction' => ['required', 'string', Rule::in(['outbound', 'inbound'])],
            'conversations.*.messages.*.body' => ['required', 'string', 'max:10000'],
            'conversations.*.messages.*.occurred_at' => ['nullable', 'date'],
            'conversations.*.messages.*.raw_timestamp' => ['nullable', 'string', 'max:128'],
            'conversations.*.messages.*.timestamp_precision' => ['nullable', 'string', Rule::in(['exact', 'parsed', 'estimated'])],
            'conversations.*.messages.*.sender_name' => ['nullable', 'string', 'max:255'],
            'conversations.*.messages.*.sender_handle' => ['nullable', 'string', 'max:255'],
            'conversations.*.messages.*.message_index' => ['nullable', 'integer', 'min:0'],
            'events' => ['nullable', 'array', 'max:200'],
            'events.*.recipient_external_id' => ['nullable', 'string', 'max:255'],
            'events.*.handle' => ['nullable', 'string', 'max:512'],
            'events.*.platform' => ['nullable', 'string', Rule::in(LinkedinCampaign::PLATFORMS)],
            'events.*.account_key' => ['nullable', 'string', 'max:64'],
            'events.*.activity_type' => ['required', 'string', Rule::in(OutreachActivity::ACTIVITY_TYPES)],
            'events.*.actor' => ['nullable', 'string', Rule::in([
                OutreachActivity::ACTOR_USER,
                OutreachActivity::ACTOR_LEAD,
                OutreachActivity::ACTOR_SYSTEM,
            ])],
            'events.*.direction' => ['nullable', 'string', Rule::in(['outbound', 'inbound'])],
            'events.*.body' => ['nullable', 'string', 'max:10000'],
            'events.*.sender_name' => ['nullable', 'string', 'max:255'],
            'events.*.sender_handle' => ['nullable', 'string', 'max:255'],
            'events.*.thread_url' => ['nullable', 'string', 'max:2048'],
            'events.*.occurred_at' => ['nullable', 'date'],
            'events.*.metadata' => ['nullable', 'array'],
        ];
    }
}
