<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FailOutreachPostRequest extends FormRequest
{
    public const ERROR_CODES = [
        'operator_cancelled',
        'rate_limited',
        'captcha_detected',
        'account_suspended',
        'auth_expired',
        'transient_dom_error',
        'composer_not_found',
        'media_upload_failed',
        'invalid_target_url',
        'publish_failed',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lease_token' => ['required', 'string', 'max:255'],
            'error_code' => ['required', 'string', Rule::in(self::ERROR_CODES)],
            'error_message' => ['nullable', 'string'],
            'metadata' => ['nullable', 'array'],
        ];
    }
}
