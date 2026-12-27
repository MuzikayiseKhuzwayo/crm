<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use VentureDrake\LaravelCrm\Services\MeetingInboundEmailService;

class MeetingInboundEmailController extends Controller
{
    public function __construct(
        protected MeetingInboundEmailService $inboundEmailService,
    ) {}

    public function ingest(Request $request): JsonResponse
    {
        if (! $this->isAuthorized($request)) {
            return response()->json([
                'error' => 'Unauthorized inbound meeting email request.',
            ], 401);
        }

        $validated = $request->validate([
            'recipient' => ['required', 'string', 'max:320'],
            'from' => ['required', 'string', 'max:320'],
            'subject' => ['nullable', 'string', 'max:500'],
            'text' => ['nullable', 'string'],
            'markdown' => ['nullable', 'string'],
            'html' => ['nullable', 'string'],
            'message_id' => ['nullable', 'string', 'max:500'],
            'received_at' => ['nullable', 'date'],
            'to' => ['nullable', 'array'],
            'to.*' => ['string', 'max:320'],
            'cc' => ['nullable', 'array'],
            'cc.*' => ['string', 'max:320'],
            'reply_to' => ['nullable', 'string', 'max:320'],
            'attendee_emails' => ['nullable', 'array'],
            'attendee_emails.*' => ['string', 'max:320'],
            'external_doc_url' => ['nullable', 'url', 'max:2048'],
            'create_tasks' => ['nullable', 'boolean'],
        ]);

        $hasBody = trim((string) ($validated['markdown'] ?? '')) !== ''
            || trim((string) ($validated['text'] ?? '')) !== ''
            || trim((string) ($validated['html'] ?? '')) !== '';

        if (! $hasBody) {
            return response()->json([
                'error' => 'Email body (markdown, text, or html) is required.',
            ], 422);
        }

        $resolved = $this->inboundEmailService->resolveTeamByRecipient((string) $validated['recipient']);
        if ($resolved === null) {
            return response()->json([
                'error' => 'Unknown or rotated meeting ingest recipient.',
            ], 404);
        }

        $result = $this->inboundEmailService->ingestInboundEmail($resolved['team_id'], $validated);

        return response()->json([
            'ok' => true,
            'duplicate' => $result['duplicate'],
            'detected_provider' => $result['detected_provider'],
            'matched_booking_id' => $result['matched_booking_id'],
            'matched_lead_id' => $result['matched_lead_id'],
            'tasks_created' => $result['tasks_created'],
            'diagnostics' => $result['diagnostics'],
            'data' => $result['outcome']->toApiArray(),
        ], $result['duplicate'] ? 200 : 201);
    }

    /**
     * Verify shared Worker-to-Alchemy secret via HMAC-SHA256 signature and/or Bearer token.
     *
     * Rules:
     * - Fail closed if LARAVEL_CRM_MEETING_INGEST_SECRET is unset.
     * - If X-Alchemy-Signature is present, X-Alchemy-Timestamp MUST be within the replay window
     *   and HMAC-SHA256("{timestamp}.{rawBody}", secret) MUST match constant-time.
     * - If Authorization: Bearer is present, it MUST match secret constant-time.
     * - At least one of valid HMAC or valid Bearer MUST be present.
     */
    protected function isAuthorized(Request $request): bool
    {
        $configuredSecret = (string) config('laravel-crm.meeting_ingest.secret', '');
        if ($configuredSecret === '') {
            return false;
        }

        $bearer = (string) ($request->bearerToken() ?? '');
        $signatureHeader = trim((string) $request->header('X-Alchemy-Signature', ''));
        $timestampHeader = trim((string) $request->header('X-Alchemy-Timestamp', ''));

        if ($bearer === '' && $signatureHeader === '') {
            return false;
        }

        if ($bearer !== '' && ! hash_equals($configuredSecret, $bearer)) {
            return false;
        }

        if ($signatureHeader !== '') {
            if ($timestampHeader === '' || ! ctype_digit($timestampHeader)) {
                return false;
            }

            $window = max(30, (int) config('laravel-crm.meeting_ingest.hmac_window_seconds', 300));
            $ts = (int) $timestampHeader;
            if (abs(time() - $ts) > $window) {
                return false;
            }

            $providedHex = str_starts_with($signatureHeader, 'sha256=')
                ? substr($signatureHeader, 7)
                : $signatureHeader;

            if ($providedHex === '') {
                return false;
            }

            $expectedHex = hash_hmac('sha256', $timestampHeader.'.'.$request->getContent(), $configuredSecret);
            if (! hash_equals($expectedHex, mb_strtolower($providedHex))) {
                return false;
            }
        }

        return true;
    }
}
