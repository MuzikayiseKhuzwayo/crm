<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;

class DraftOutreachCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'recipient_external_id' => ['required', 'string', 'max:255'],
            'platform' => ['nullable', 'string', Rule::in(array_merge(LinkedinCampaign::PLATFORMS, ['hackernews']))],
            'post_text' => ['required', 'string', 'max:5000'],
            'post_author' => ['nullable', 'string', 'max:255'],
            'post_url' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
