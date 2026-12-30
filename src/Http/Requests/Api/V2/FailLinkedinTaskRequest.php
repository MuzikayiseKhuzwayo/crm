<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FailLinkedinTaskRequest extends FormRequest
{
    public const ERROR_CODES = [
        'already_connected',
        'pending_invite',
        'step_already_sent',
        'operator_skipped',
        'set_stage',
        'closed_warm',
        'closed_cold',
        'operator_cancelled',
        'reply_detected',
        'email_required',
        'profile_unavailable',
        'cannot_message',
        'facebook_page_detected',
        'thread_messages_missing',
        'connection_removed',
        'rate_limited',
        'captcha_detected',
        'account_suspended',
        'auth_expired',
        'level_locked',
        'group_join_pending',
        'comments_locked',
        'post_unavailable',
        'privacy_restricted',
        'connect_unavailable',
        'transient_dom_error',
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
