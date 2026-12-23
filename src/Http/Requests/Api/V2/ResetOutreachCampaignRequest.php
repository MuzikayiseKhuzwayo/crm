<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Services\OutreachAssetBlueprintRegistry;

class ResetOutreachCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'scope' => ['required', 'string', Rule::in(['config', 'assets', 'recipients', 'all'])],
            'blueprint_key' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(OutreachAssetBlueprintRegistry::all()))],
            'dry_run' => ['sometimes', 'boolean'],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
