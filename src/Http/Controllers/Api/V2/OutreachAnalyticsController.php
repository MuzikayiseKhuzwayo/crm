<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use VentureDrake\LaravelCrm\Services\OutreachAnalyticsService;

class OutreachAnalyticsController extends ApiController
{
    public function index(Request $request, OutreachAnalyticsService $analytics): JsonResponse
    {
        $summary = $analytics->summary([
            'range' => $request->query('range'),
            'platform' => $request->query('platform'),
            'campaign_id' => $request->query('campaign_id') ?? $request->query('campaign'),
            'include_ai_health' => $request->boolean('include_ai_health', true),
        ]);

        return response()->json([
            'data' => $summary,
        ]);
    }
}
