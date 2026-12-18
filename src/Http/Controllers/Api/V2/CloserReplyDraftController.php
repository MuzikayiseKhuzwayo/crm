<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use VentureDrake\LaravelCrm\Http\Requests\Api\V2\DraftCloserReplyRequest;
use VentureDrake\LaravelCrm\Services\CloserReplyDraftService;

class CloserReplyDraftController extends ApiController
{
    public function draft(
        DraftCloserReplyRequest $request,
        CloserReplyDraftService $closerService
    ): JsonResponse {
        $payload = $closerService->draftReply(
            $request->validated(),
            $this->resolveTeamId($request),
            $request->user()?->id
        );

        return response()->json([
            'data' => $payload,
        ]);
    }
}
