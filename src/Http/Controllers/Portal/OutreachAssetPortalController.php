<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Portal;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\OutreachAssetEvent;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Agent\TelegramBotService;
use VentureDrake\LaravelCrm\Services\OutreachAssetGeneratorService;
use VentureDrake\LaravelCrm\Services\OutreachAssetModalResolver;

class OutreachAssetPortalController extends Controller
{
    public function __construct(
        private ?OutreachAssetModalResolver $modalResolver = null,
        private ?OutreachAssetGeneratorService $generator = null
    ) {
        $this->modalResolver = $modalResolver ?? new OutreachAssetModalResolver;
        $this->generator = $generator ?? new OutreachAssetGeneratorService;
    }

    public function brandLogo()
    {
        $logoFile = $this->brandLogoPath();
        if (! File::exists($logoFile)) {
            abort(404);
        }

        return response()->file($logoFile, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function show(Request $request, OutreachAsset $asset)
    {
        if (! $asset->isReady()) {
            abort(404);
        }

        $modal = $this->modalResolver->resolve($asset, $request);
        /** @var LinkedinCampaign|null $campaign */
        $campaign = $modal['campaign'];
        /** @var LinkedinCampaignRecipient|null $recipient */
        $recipient = $modal['recipient'];

        if (! $this->isLinkPreviewCrawler($request)) {
            $isFirstView = $asset->first_viewed_at === null;
            $asset->increment('view_count');
            $asset->forceFill([
                'first_viewed_at' => $asset->first_viewed_at ?? now(),
                'last_viewed_at' => now(),
            ])->saveQuietly();

            $this->recordAssetEvent(
                $asset,
                OutreachAssetEvent::EVENT_PAGE_VIEW,
                $request,
                $campaign,
                $recipient,
                null,
                null,
                [
                    'mode' => $asset->imagePath() !== null
                        ? 'image'
                        : ($this->resolveStorageFile($asset->pdf_path) !== null ? 'pdf' : 'briefing'),
                    'engine' => $modal['engine'],
                    'brand_persona' => $modal['brand_persona'],
                ]
            );

            if ($isFirstView && config('laravel-crm.agent.telegram_bot_token') && config('laravel-crm.agent.telegram_admin_chat_id')) {
                try {
                    $leadLabel = $asset->lead?->title ?: $asset->title;
                    (new TelegramBotService)->sendAlertToAdmin(
                        "Outreach Asset Opened: *{$asset->title}*\nLead: {$leadLabel}\nTrack: `{$asset->campaign_track}` / `{$asset->phase_key}`\nURL: {$asset->publicUrl()}"
                    );
                } catch (Throwable) {
                    // Never block public asset view if Telegram alert fails.
                }
            }
        }

        $logoFile = $this->brandLogoPath();
        $logoDataUri = (! empty($modal['theme']['is_legacy_persona']) && File::exists($logoFile))
            ? 'data:image/png;base64,'.base64_encode(File::get($logoFile))
            : '';

        $content = $asset->content_json ?? [];
        $canonicalUrl = $request->url();
        $brandLogoUrl = $modal['logo_url'] ?: route('laravel-crm.portal.outreach-assets.brand-logo');
        $eventsUrl = route('laravel-crm.portal.outreach-assets.events', ['asset' => $asset->external_id]);

        $fullImage = $this->resolveStorageFile($asset->imagePath());
        $imageExt = $fullImage ? strtolower(pathinfo($fullImage, PATHINFO_EXTENSION)) : '';
        $hasRasterAssetImage = $fullImage !== null && in_array($imageExt, ['png', 'jpg', 'jpeg', 'webp'], true);

        if ($hasRasterAssetImage) {
            $ogImageUrl = route('laravel-crm.portal.outreach-assets.image', ['asset' => $asset->external_id]);
            $ogImageMime = match ($imageExt) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                default => 'image/png',
            };
            $dims = @getimagesize($fullImage);
            $ogImageWidth = is_array($dims) ? (int) ($dims[0] ?? 0) : null;
            $ogImageHeight = is_array($dims) ? (int) ($dims[1] ?? 0) : null;
            $twitterCard = 'summary_large_image';
        } else {
            $ogImageUrl = $brandLogoUrl;
            $ogImageMime = 'image/png';
            $dims = File::exists($logoFile) ? @getimagesize($logoFile) : false;
            $ogImageWidth = is_array($dims) ? (int) ($dims[0] ?? 0) : null;
            $ogImageHeight = is_array($dims) ? (int) ($dims[1] ?? 0) : null;
            $twitterCard = 'summary';
        }

        $brandName = $modal['brand_name'];
        $ogTitle = trim((string) ($content['headline'] ?? $asset->title)).' — '.$brandName;
        $rawSummary = trim(strip_tags((string) ($content['executive_summary'] ?? '')));
        $ogDescription = $rawSummary !== ''
            ? Str::limit(preg_replace('/\s+/', ' ', $rawSummary) ?? $rawSummary, 190, '...')
            : "Bespoke diagnostic briefing prepared by {$brandName}.";

        $attributionQuery = array_filter([
            'c' => $campaign?->external_id ?: $request->query('c'),
            'r' => $recipient?->external_id ?: $request->query('r'),
            'src' => $request->query('src'),
            'utm_source' => $request->query('utm_source'),
            'utm_medium' => $request->query('utm_medium'),
            'utm_campaign' => $request->query('utm_campaign'),
        ], static fn ($v) => is_string($v) && trim($v) !== '');

        return view('laravel-crm::portal.outreach-assets.show', [
            'asset' => $asset,
            'content' => $content,
            'modal' => $modal,
            'eventsUrl' => $eventsUrl,
            'attributionQuery' => $attributionQuery,
            'imageUrl' => $asset->imageUrl(),
            'hasPdfFile' => $this->resolveStorageFile($asset->pdf_path) !== null,
            'logoDataUri' => $logoDataUri,
            'brandLogoUrl' => $brandLogoUrl,
            'canonicalUrl' => $canonicalUrl,
            'ogTitle' => $ogTitle,
            'ogDescription' => $ogDescription,
            'ogImageUrl' => $ogImageUrl,
            'ogImageMime' => $ogImageMime,
            'ogImageWidth' => $ogImageWidth ?: null,
            'ogImageHeight' => $ogImageHeight ?: null,
            'twitterCard' => $twitterCard,
        ]);
    }

    public function image(Request $request, OutreachAsset $asset)
    {
        if (! $asset->isReady()) {
            abort(404);
        }

        $fullPath = $this->resolveStorageFile($asset->imagePath());
        if (! $fullPath) {
            abort(404);
        }

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'image/png',
        };

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=86400',
        ];

        if ($request->boolean('download') && ! $this->isLinkPreviewCrawler($request)) {
            $asset->increment('download_count');
            $modal = $this->modalResolver->resolve($asset, $request);
            $this->recordAssetEvent(
                $asset,
                OutreachAssetEvent::EVENT_DOWNLOAD_PNG,
                $request,
                $modal['campaign'],
                $modal['recipient']
            );
            $filename = ($asset->slug ?: 'asset').'.'.$ext;
            $headers['Content-Disposition'] = 'attachment; filename="'.$filename.'"';
            $headers['Cache-Control'] = 'no-store, private';
        }

        return response()->file($fullPath, $headers);
    }

    public function pdf(Request $request, OutreachAsset $asset)
    {
        if (! $asset->isReady()) {
            abort(404);
        }

        $isInlinePreview = $request->boolean('inline');

        if (! $isInlinePreview && ! $this->isLinkPreviewCrawler($request)) {
            $asset->increment('download_count');
            $modal = $this->modalResolver->resolve($asset, $request);
            $this->recordAssetEvent(
                $asset,
                OutreachAssetEvent::EVENT_DOWNLOAD_PDF,
                $request,
                $modal['campaign'],
                $modal['recipient']
            );
        }

        $fullPdf = $this->resolveStorageFile($asset->pdf_path);
        if ($fullPdf) {
            $filename = ($asset->slug ?: 'briefing').'.pdf';
            $disposition = $isInlinePreview ? 'inline' : 'attachment';

            return response()->file($fullPdf, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            ]);
        }

        $imageDataUri = null;
        $fullImage = $this->resolveStorageFile($asset->imagePath());
        if ($fullImage) {
            $ext = strtolower(pathinfo($fullImage, PATHINFO_EXTENSION));
            if ($ext !== 'svg') {
                $mime = $ext === 'jpg' || $ext === 'jpeg' ? 'image/jpeg' : 'image/png';
                $imageDataUri = 'data:'.$mime.';base64,'.base64_encode(File::get($fullImage));
            }
        }

        $pdfModal = $this->modalResolver->resolve($asset, $request);

        $pdf = Pdf::loadView('laravel-crm::portal.outreach-assets.pdf', [
            'asset' => $asset,
            'content' => $asset->content_json ?? [],
            'modal' => $pdfModal,
            'imageDataUri' => $imageDataUri,
        ]);

        return $pdf->stream(($asset->slug ?: 'briefing').'.pdf');
    }

    /**
     * Render a realistic unsaved sample asset without persisting a campaign row so operators
     * can live-preview Brand Kit, Asset Blueprint, and Popup Modal settings during wizard setup
     * or inside Workspace Brand Kit settings.
     */
    public function draftPreview(Request $request)
    {
        $user = $request->user();
        $teamId = $user?->currentTeam?->id ?? $user?->team_id ?? null;

        $previewCampaign = new LinkedinCampaign([
            'external_id' => 'draft-preview',
            'team_id' => $teamId !== null ? (int) $teamId : null,
            'name' => 'Draft Campaign Preview',
        ]);

        [$previewCampaign, $blueprintOverride] = $this->applyPreviewQueryOverrides($previewCampaign, $request);

        return $this->renderSamplePreview($request, $previewCampaign, $blueprintOverride);
    }

    /**
     * Render a realistic unsaved sample asset using the campaign's current Brand Kit
     * and Asset Blueprint so operators can inspect the exact look & feel before enrolling leads.
     */
    public function campaignPreview(Request $request, LinkedinCampaign $linkedinCampaign)
    {
        $previewCampaign = clone $linkedinCampaign;
        [$previewCampaign, $blueprintOverride] = $this->applyPreviewQueryOverrides($previewCampaign, $request);

        return $this->renderSamplePreview($request, $previewCampaign, $blueprintOverride);
    }

    /**
     * Apply stateless query-parameter overrides onto an in-memory LinkedinCampaign clone.
     *
     * @return array{0: LinkedinCampaign, 1: array<string, mixed>|null}
     */
    protected function applyPreviewQueryOverrides(LinkedinCampaign $previewCampaign, Request $request): array
    {
        $brandKit = is_array($previewCampaign->brand_kit_json) ? $previewCampaign->brand_kit_json : [];
        foreach ([
            'preset' => 'theme_preset',
            'theme_preset' => 'theme_preset',
            'accent' => 'accent_color',
            'accent_color' => 'accent_color',
            'brand_name' => 'brand_name',
            'brand_subtitle' => 'brand_subtitle',
            'brand_footer_left' => 'brand_footer_left',
            'brand_email' => 'brand_email',
            'logo_url' => 'logo_url',
            'booking_url' => 'booking_url',
        ] as $queryKey => $kitKey) {
            $val = trim((string) $request->query($queryKey, ''));
            if ($val !== '') {
                $brandKit[$kitKey] = $val;
            }
        }
        if ($brandKit !== []) {
            $previewCampaign->brand_kit_json = $brandKit;
        }

        $bookingUrl = trim((string) $request->query('booking_url', ''));
        if ($bookingUrl !== '') {
            $previewCampaign->reply_booking_url = $bookingUrl;
        }

        foreach ([
            'modal_eyebrow' => 'asset_modal_eyebrow',
            'modal_hook' => 'asset_modal_hook',
            'modal_body' => 'asset_modal_body',
            'modal_cta' => 'asset_modal_cta',
            'modal_reassurance' => 'asset_modal_reassurance',
        ] as $queryKey => $attr) {
            $val = trim((string) $request->query($queryKey, ''));
            if ($val !== '') {
                $previewCampaign->{$attr} = $val;
            }
        }

        $delayParam = $request->query('delay_seconds');
        if ($delayParam !== null && is_numeric($delayParam) && (int) $delayParam > 0) {
            $previewCampaign->asset_modal_delay_seconds = max(1, min(120, (int) $delayParam));
        }

        $blueprintOverride = null;
        $blueprintKey = trim((string) $request->query('blueprint', ''));
        if ($blueprintKey !== '') {
            $blueprintOverride = array_merge(
                is_array($previewCampaign->asset_blueprint_json) ? $previewCampaign->asset_blueprint_json : [],
                ['blueprint_key' => $blueprintKey]
            );
            $previewCampaign->asset_blueprint_json = $blueprintOverride;
        }

        return [$previewCampaign, $blueprintOverride];
    }

    /**
     * @param  array<string, mixed>|null  $blueprintOverride
     */
    protected function renderSamplePreview(
        Request $request,
        LinkedinCampaign $previewCampaign,
        ?array $blueprintOverride = null
    ) {
        $sampleAsset = $this->generator->buildSampleAssetForCampaign($previewCampaign, $blueprintOverride);
        $modal = $this->modalResolver->resolve($sampleAsset, $request, $previewCampaign);
        $content = $sampleAsset->content_json ?? [];
        $brandName = $modal['brand_name'];

        $logoFile = $this->brandLogoPath();
        $logoDataUri = (! empty($modal['theme']['is_legacy_persona']) && File::exists($logoFile))
            ? 'data:image/png;base64,'.base64_encode(File::get($logoFile))
            : '';

        return view('laravel-crm::portal.outreach-assets.show', [
            'asset' => $sampleAsset,
            'content' => $content,
            'modal' => $modal,
            'isPreview' => true,
            'eventsUrl' => '',
            'attributionQuery' => [],
            'imageUrl' => null,
            'hasPdfFile' => false,
            'logoDataUri' => $logoDataUri,
            'brandLogoUrl' => $modal['logo_url'] ?: route('laravel-crm.portal.outreach-assets.brand-logo'),
            'canonicalUrl' => $request->url(),
            'ogTitle' => trim((string) ($content['headline'] ?? $sampleAsset->title)).' — '.$brandName,
            'ogDescription' => Str::limit(trim(strip_tags((string) ($content['executive_summary'] ?? ''))), 190, '...'),
            'ogImageUrl' => $modal['logo_url'] ?: route('laravel-crm.portal.outreach-assets.brand-logo'),
            'ogImageMime' => 'image/png',
            'ogImageWidth' => null,
            'ogImageHeight' => null,
            'twitterCard' => 'summary',
        ]);
    }

    public function trackEvent(Request $request, string $asset): Response
    {
        $assetModel = OutreachAsset::query()
            ->withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('external_id', $asset)
            ->first();

        if (! $assetModel || ! $assetModel->isReady() || $this->isLinkPreviewCrawler($request)) {
            return response()->noContent();
        }

        $asset = $assetModel;

        $payload = $request->json()->all();
        if (empty($payload)) {
            $decoded = json_decode((string) $request->getContent(), true);
            $payload = is_array($decoded) ? $decoded : $request->all();
        }

        $eventType = strtolower(trim((string) ($payload['event_type'] ?? '')));
        if (! in_array($eventType, OutreachAssetEvent::CLIENT_EVENTS, true)) {
            return response()->noContent(422);
        }

        $eventValue = isset($payload['event_value']) && is_numeric($payload['event_value'])
            ? max(0, min(86400, (int) $payload['event_value']))
            : null;

        $visitorId = is_string($payload['visitor_id'] ?? null)
            ? Str::limit(preg_replace('/[^a-zA-Z0-9_-]/', '', $payload['visitor_id']) ?? '', 64, '')
            : null;
        if ($visitorId === '') {
            $visitorId = null;
        }

        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : null;

        // Build a synthetic query bag from payload attribution keys so modalResolver
        // links client beacons to the same campaign/recipient as the initial page view.
        $attrRequest = Request::create($request->fullUrl(), 'GET', array_filter([
            'c' => $payload['c'] ?? $request->query('c'),
            'r' => $payload['r'] ?? $request->query('r'),
            'src' => $payload['src'] ?? $request->query('src'),
            'utm_source' => $payload['utm_source'] ?? $request->query('utm_source'),
            'utm_medium' => $payload['utm_medium'] ?? $request->query('utm_medium'),
            'utm_campaign' => $payload['utm_campaign'] ?? $request->query('utm_campaign'),
        ], static fn ($v) => is_string($v) && trim($v) !== ''));
        $attrRequest->headers->replace($request->headers->all());
        if (! empty($payload['referrer']) && is_string($payload['referrer'])) {
            $attrRequest->headers->set('referer', $payload['referrer']);
        }
        $attrRequest->server->set('REMOTE_ADDR', $request->ip());

        $modal = $this->modalResolver->resolve($asset, $attrRequest);

        $this->recordAssetEvent(
            $asset,
            $eventType,
            $attrRequest,
            $modal['campaign'],
            $modal['recipient'],
            $eventValue,
            $visitorId,
            $metadata
        );

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    protected function recordAssetEvent(
        OutreachAsset $asset,
        string $eventType,
        Request $request,
        ?LinkedinCampaign $campaign,
        ?LinkedinCampaignRecipient $recipient,
        ?int $eventValue = null,
        ?string $visitorId = null,
        ?array $metadata = null
    ): void {
        try {
            $table = (new OutreachAssetEvent)->getTable();
            if (! Schema::hasTable($table)) {
                return;
            }

            $referrer = Str::limit(trim((string) $request->headers->get('referer', '')), 500, '');
            $referrerHost = null;
            if ($referrer !== '') {
                $host = parse_url($referrer, PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $referrerHost = Str::limit(strtolower(preg_replace('/^www\./i', '', $host)), 190, '');
                }
            }

            $utmSource = $this->cleanParam($request->query('utm_source'), 100);
            $utmMedium = $this->cleanParam($request->query('utm_medium'), 100);
            $utmCampaign = $this->cleanParam($request->query('utm_campaign'), 120);
            $srcParam = $this->cleanParam($request->query('src'), 64);

            $source = $this->resolveSource($srcParam, $utmSource, $campaign, $referrerHost);
            $ua = Str::limit((string) $request->userAgent(), 500, '');
            $ip = (string) ($request->ip() ?? '');
            $ipHash = $ip !== ''
                ? hash('sha256', $ip.'|'.config('app.key', 'laravel-crm'))
                : null;

            $effectiveVisitorId = $visitorId ?: ($ipHash ? 'srv_'.substr($ipHash, 0, 24) : null);

            OutreachAssetEvent::query()->create([
                'team_id' => $asset->team_id ?? $campaign?->team_id,
                'outreach_asset_id' => $asset->id,
                'linkedin_campaign_id' => $campaign?->id ?? $asset->linkedin_campaign_id,
                'linkedin_campaign_recipient_id' => $recipient?->id,
                'lead_id' => $asset->lead_id ?? $recipient?->lead_id,
                'visitor_id' => $effectiveVisitorId,
                'event_type' => $eventType,
                'event_value' => $eventValue,
                'source' => $source,
                'utm_source' => $utmSource,
                'utm_medium' => $utmMedium,
                'utm_campaign' => $utmCampaign,
                'referrer' => $referrer !== '' ? $referrer : null,
                'referrer_host' => $referrerHost,
                'device_type' => $this->detectDeviceType($ua),
                'ip_hash' => $ipHash,
                'user_agent' => $ua !== '' ? $ua : null,
                'metadata' => $metadata,
                'occurred_at' => now(),
            ]);
        } catch (Throwable) {
            // Never block public asset delivery if telemetry write fails.
        }
    }

    protected function cleanParam(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? Str::limit($trimmed, $maxLength, '') : null;
    }

    protected function resolveSource(
        ?string $srcParam,
        ?string $utmSource,
        ?LinkedinCampaign $campaign,
        ?string $referrerHost
    ): string {
        $explicit = strtolower(trim((string) ($srcParam ?: $utmSource ?: '')));
        if ($explicit !== '') {
            return Str::limit($explicit, 64, '');
        }

        if ($referrerHost !== null) {
            foreach ([
                'linkedin.com' => 'linkedin',
                'lnkd.in' => 'linkedin',
                't.co' => 'x',
                'x.com' => 'x',
                'twitter.com' => 'x',
                'instagram.com' => 'instagram',
                'l.instagram.com' => 'instagram',
                'facebook.com' => 'facebook',
                'l.facebook.com' => 'facebook',
                'skool.com' => 'skool',
                'mail.google.com' => 'email',
                'outlook.live.com' => 'email',
            ] as $needle => $label) {
                if (str_contains($referrerHost, $needle)) {
                    return $label;
                }
            }
        }

        if ($campaign) {
            return $campaign->effectivePlatform();
        }

        return $referrerHost ? Str::limit($referrerHost, 64, '') : 'direct';
    }

    protected function detectDeviceType(string $userAgent): string
    {
        $ua = strtolower($userAgent);
        if ($ua === '') {
            return 'unknown';
        }
        if (str_contains($ua, 'ipad') || str_contains($ua, 'tablet')) {
            return 'tablet';
        }
        if (str_contains($ua, 'mobile') || str_contains($ua, 'iphone') || str_contains($ua, 'android')) {
            return 'mobile';
        }

        return 'desktop';
    }

    protected function brandLogoPath(): string
    {
        $alchemyLogo = dirname(__DIR__, 4).'/resources/assets/alchemy-logo.png';
        if (is_file($alchemyLogo)) {
            return $alchemyLogo;
        }

        return dirname(__DIR__, 4).'/resources/assets/techfusion_automata_logo.png';
    }

    protected function isLinkPreviewCrawler(Request $request): bool
    {
        $ua = strtolower((string) $request->userAgent());
        if ($ua === '') {
            return false;
        }

        foreach ([
            'twitterbot',
            'facebookexternalhit',
            'facebot',
            'instagram',
            'linkedinbot',
            'whatsapp',
            'slackbot',
            'telegrambot',
            'discordbot',
            'applebot',
            'pinterest',
            'embedly',
        ] as $needle) {
            if (str_contains($ua, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected function resolveStorageFile(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        $fullPath = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path)
            ? $path
            : storage_path('app/'.ltrim($path, '/'));

        return File::exists($fullPath) ? $fullPath : null;
    }
}
