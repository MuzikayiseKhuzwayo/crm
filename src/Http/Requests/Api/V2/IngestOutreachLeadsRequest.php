<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;

class IngestOutreachLeadsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'owner' => ['nullable'],
            'user_owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'default_source' => ['nullable', 'string', 'max:255'],
            'default_stage' => ['nullable', 'string', 'max:255'],
            'suppress_terminal_stages' => ['nullable', 'boolean'],
            'leads' => ['required', 'array', 'min:1', 'max:100'],
            'leads.*.client_ref' => ['nullable', 'string', 'max:255'],
            'leads.*.crm_lead_id' => ['nullable', 'string', 'uuid'],
            'leads.*.title' => ['nullable', 'string', 'max:255'],
            'leads.*.description' => ['nullable', 'string'],
            'leads.*.amount' => ['nullable', 'numeric', 'min:0'],
            'leads.*.currency' => ['nullable', 'string', 'size:3'],
            'leads.*.owner' => ['nullable'],
            'leads.*.user_owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'leads.*.company' => ['nullable', 'string', 'max:255'],
            'leads.*.website' => ['nullable', 'string', 'max:500'],
            'leads.*.first_name' => ['nullable', 'string', 'max:255'],
            'leads.*.last_name' => ['nullable', 'string', 'max:255'],
            'leads.*.full_name' => ['nullable', 'string', 'max:255'],
            'leads.*.role' => ['nullable', 'string', 'max:255'],
            'leads.*.email' => ['nullable', 'string', 'max:255'],
            'leads.*.phone' => ['nullable', 'string', 'max:100'],
            'leads.*.linkedin' => ['nullable', 'string', 'max:255'],
            'leads.*.skool' => ['nullable', 'string', 'max:255'],
            'leads.*.instagram' => ['nullable', 'string', 'max:255'],
            'leads.*.facebook' => ['nullable', 'string', 'max:255'],
            'leads.*.x_handle' => ['nullable', 'string', 'max:255'],
            'leads.*.lead_source' => ['nullable', 'string', 'max:255'],
            'leads.*.pipeline_stage' => ['nullable', 'string', 'max:255'],
            'leads.*.pipeline_stage_id' => ['nullable', 'string', 'uuid'],
            'leads.*.labels' => ['nullable', 'array'],
            'leads.*.labels.*' => ['string', 'max:255'],
            'leads.*.personalized_opener' => ['nullable', 'string', 'max:1000'],
            'leads.*.suppress_outreach' => ['nullable', 'boolean'],
            'leads.*.campaigns' => ['nullable', 'array'],
            'leads.*.campaigns.*' => ['nullable', 'string', 'max:255'],
            'leads.*.metadata' => ['nullable', 'array'],
        ];
    }
}
