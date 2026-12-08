<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Api\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use VentureDrake\LaravelCrm\Jobs\GenerateOutreachAssetJob;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Services\OutreachAssetGeneratorService;

class OutreachAssetController extends ApiController
{
    public function __construct(private OutreachAssetGeneratorService $generator) {}

    public function catalog(): JsonResponse
    {
        return response()->json([
            'data' => [
                'tracks' => OutreachAsset::TRACKS,
                'outreach_7_phase' => OutreachAsset::OUTREACH_PHASES,
                'pre_meeting_warmup' => OutreachAsset::PRE_MEETING_PHASES,
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = OutreachAsset::query()->orderBy('campaign_track')->orderBy('phase_number')->orderByDesc('id');

        if ($request->filled('lead_id')) {
            $lead = Lead::where('external_id', $request->query('lead_id'))->first();
            if (! $lead) {
                return response()->json(['data' => []]);
            }
            $query->where('lead_id', $lead->id);
        } elseif ($request->boolean('shared_only')) {
            $query->whereNull('lead_id');
        }

        if ($request->filled('engine')) {
            $query->where('engine', strtolower(trim((string) $request->query('engine'))));
        }
        if ($request->filled('campaign_track')) {
            $query->where('campaign_track', trim((string) $request->query('campaign_track')));
        }
        if ($request->filled('phase_key')) {
            $query->where('phase_key', trim((string) $request->query('phase_key')));
        }
        if ($request->filled('status')) {
            $query->where('status', trim((string) $request->query('status')));
        }

        $assets = $query->limit(200)->get();

        return response()->json([
            'data' => $assets->map(fn (OutreachAsset $a): array => $this->formatAsset($a))->values()->all(),
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lead_id' => ['required', 'string', 'uuid'],
            'campaign_id' => ['nullable', 'string', 'max:64'],
            'campaign_track' => ['nullable', 'string', Rule::in(OutreachAsset::TRACKS)],
            'phase_key' => ['nullable', 'string', 'max:60'],
            'engine' => ['nullable', 'string', 'max:50'],
            'brand_persona' => ['nullable', 'string', 'max:60'],
            'probe_website' => ['nullable', 'boolean'],
            'force' => ['nullable', 'boolean'],
            'sync' => ['nullable', 'boolean'],
        ]);

        $lead = Lead::where('external_id', $validated['lead_id'])->first();
        if (! $lead) {
            return response()->json(['message' => 'Lead not found.'], 404);
        }

        $track = (string) ($validated['campaign_track'] ?? OutreachAsset::TRACK_OUTREACH_7_PHASE);
        $phaseKey = $validated['phase_key'] ?? null;

        if ($phaseKey !== null && OutreachAsset::phaseMeta($track, $phaseKey) === null) {
            return response()->json(['message' => "Invalid phase_key '{$phaseKey}' for track '{$track}'."], 422);
        }

        $campaign = ! empty($validated['campaign_id'])
            ? $this->resolveCampaignByIdentifier((string) $validated['campaign_id'])
            : null;

        $options = [
            'campaign_id' => $campaign?->id,
            'engine' => $validated['engine'] ?? null,
            'brand_persona' => $validated['brand_persona'] ?? $campaign?->brand_persona ?? LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
            'probe_website' => (bool) ($validated['probe_website'] ?? true),
            'force' => (bool) ($validated['force'] ?? false),
            'user_id' => $request->user()?->id,
        ];

        $runSync = (bool) ($validated['sync'] ?? true);

        if (! $runSync) {
            GenerateOutreachAssetJob::dispatch($lead->id, $track, $phaseKey, $options);

            return response()->json([
                'data' => [
                    'queued' => true,
                    'lead_id' => $lead->external_id,
                    'campaign_track' => $track,
                    'phase_key' => $phaseKey,
                ],
            ], 202);
        }

        $assets = $phaseKey !== null
            ? [$this->generator->generateForLead($lead, $track, $phaseKey, $options)]
            : $this->generator->generateTrackForLead($lead, $track, $options);

        return response()->json([
            'data' => array_map(fn (OutreachAsset $a): array => $this->formatAsset($a), $assets),
        ], 201);
    }

    public function upload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lead_id' => ['nullable', 'string', 'uuid'],
            'campaign_id' => ['nullable', 'string', 'max:64'],
            'engine' => ['required', 'string', 'max:50'],
            'campaign_track' => ['nullable', 'string', Rule::in(OutreachAsset::TRACKS)],
            'phase_key' => ['required', 'string', 'max:60'],
            'title' => ['required', 'string', 'max:255'],
            'brand_persona' => ['nullable', 'string', 'max:60'],
            'rendered_html' => ['nullable', 'string'],
            'content_json' => ['nullable', 'array'],
            'pdf_base64' => ['nullable', 'string'],
            'image_base64' => ['nullable', 'string'],
            'image_filename' => ['nullable', 'string', 'max:255'],
            'filename' => ['nullable', 'string', 'max:255'],
        ]);

        $track = (string) ($validated['campaign_track'] ?? OutreachAsset::TRACK_OUTREACH_7_PHASE);
        $phaseMeta = OutreachAsset::phaseMeta($track, $validated['phase_key']);
        if (! $phaseMeta) {
            return response()->json(['message' => "Invalid phase_key '{$validated['phase_key']}' for track '{$track}'."], 422);
        }

        $lead = null;
        if (! empty($validated['lead_id'])) {
            $lead = Lead::where('external_id', $validated['lead_id'])->first();
            if (! $lead) {
                return response()->json(['message' => 'Lead not found.'], 404);
            }
        }

        $pdfRelativePath = null;
        if (! empty($validated['pdf_base64'])) {
            $binary = base64_decode($validated['pdf_base64'], true);
            if ($binary === false) {
                return response()->json(['message' => 'Invalid base64 payload for pdf_base64.'], 422);
            }
            $dir = storage_path('app/outreach-assets/'.strtolower($validated['engine']));
            File::ensureDirectoryExists($dir);
            $safeName = Str::slug(pathinfo((string) ($validated['filename'] ?? $validated['title']), PATHINFO_FILENAME)).'-'.Str::random(6).'.pdf';
            File::put($dir.'/'.$safeName, $binary);
            $pdfRelativePath = 'outreach-assets/'.strtolower($validated['engine']).'/'.$safeName;
        }

        $imageRelativePath = null;
        if (! empty($validated['image_base64'])) {
            $imgBinary = base64_decode($validated['image_base64'], true);
            if ($imgBinary === false) {
                return response()->json(['message' => 'Invalid base64 payload for image_base64.'], 422);
            }
            $dir = storage_path('app/outreach-assets/'.strtolower($validated['engine']));
            File::ensureDirectoryExists($dir);
            $imgExt = strtolower(pathinfo((string) ($validated['image_filename'] ?? 'asset.png'), PATHINFO_EXTENSION)) ?: 'png';
            if (! in_array($imgExt, ['png', 'jpg', 'jpeg', 'webp'], true)) {
                $imgExt = 'png';
            }
            $safeImg = Str::slug(pathinfo((string) ($validated['image_filename'] ?? $validated['title']), PATHINFO_FILENAME)).'-'.Str::random(6).'.'.$imgExt;
            File::put($dir.'/'.$safeImg, $imgBinary);
            $imageRelativePath = 'outreach-assets/'.strtolower($validated['engine']).'/'.$safeImg;
        }

        $matchQuery = OutreachAsset::query()
            ->where('campaign_track', $track)
            ->where('phase_key', $validated['phase_key']);
        if ($lead) {
            $matchQuery->where('lead_id', $lead->id);
        } else {
            $matchQuery->whereNull('lead_id')->where('engine', strtolower($validated['engine']));
        }

        $campaign = ! empty($validated['campaign_id'])
            ? $this->resolveCampaignByIdentifier((string) $validated['campaign_id'])
            : null;

        $asset = $matchQuery->first() ?? new OutreachAsset([
            'team_id' => $lead?->team_id ?? $campaign?->team_id,
            'lead_id' => $lead?->id,
            'linkedin_campaign_id' => $campaign?->id,
            'engine' => strtolower($validated['engine']),
            'campaign_track' => $track,
            'phase_key' => $validated['phase_key'],
            'phase_number' => (int) $phaseMeta['number'],
            'user_owner_id' => $lead?->user_owner_id ?? $request->user()?->id,
            'user_created_id' => $request->user()?->id,
        ]);

        if ($campaign && ! $asset->linkedin_campaign_id) {
            $asset->linkedin_campaign_id = $campaign->id;
        }

        $asset->title = $validated['title'];
        $asset->brand_persona = $validated['brand_persona'] ?? LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA;
        $asset->source = OutreachAsset::SOURCE_UPLOADED;
        $asset->status = OutreachAsset::STATUS_READY;
        $contentJson = is_array($asset->content_json) ? $asset->content_json : [];
        if (isset($validated['content_json'])) {
            $contentJson = array_merge($contentJson, $validated['content_json']);
        }
        if ($imageRelativePath !== null) {
            $contentJson['image_path'] = $imageRelativePath;
        }
        if (! empty($contentJson)) {
            $asset->content_json = $contentJson;
        }
        if (isset($validated['rendered_html'])) {
            $asset->rendered_html = $validated['rendered_html'];
        }
        if ($pdfRelativePath !== null) {
            $asset->pdf_path = $pdfRelativePath;
        }
        $asset->generated_at = now();
        $asset->save();

        return response()->json([
            'data' => $this->formatAsset($asset),
        ], 201);
    }

    protected function resolveCampaignByIdentifier(string $identifier): ?LinkedinCampaign
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            return LinkedinCampaign::query()->where('id', (int) $trimmed)->first();
        }

        return LinkedinCampaign::query()->where('external_id', $trimmed)->first();
    }

    protected function formatAsset(OutreachAsset $asset): array
    {
        return [
            'id' => $asset->external_id,
            'lead_id' => $asset->lead?->external_id,
            'engine' => $asset->engine,
            'campaign_track' => $asset->campaign_track,
            'phase_key' => $asset->phase_key,
            'phase_number' => $asset->phase_number,
            'title' => $asset->title,
            'status' => $asset->status,
            'source' => $asset->source,
            'public_url' => $asset->publicUrl(),
            'image_url' => $asset->imageUrl(),
            'pdf_url' => $asset->pdfUrl(),
            'view_count' => $asset->view_count,
            'download_count' => $asset->download_count,
            'generated_at' => $asset->generated_at?->toIso8601String(),
        ];
    }
}
