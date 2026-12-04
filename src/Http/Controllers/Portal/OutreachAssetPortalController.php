<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Portal;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Services\Agent\TelegramBotService;

class OutreachAssetPortalController extends Controller
{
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

        if (! $this->isLinkPreviewCrawler($request)) {
            $isFirstView = $asset->first_viewed_at === null;
            $asset->increment('view_count');
            $asset->forceFill([
                'first_viewed_at' => $asset->first_viewed_at ?? now(),
                'last_viewed_at' => now(),
            ])->saveQuietly();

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
        $logoDataUri = File::exists($logoFile)
            ? 'data:image/png;base64,'.base64_encode(File::get($logoFile))
            : '';

        $content = $asset->content_json ?? [];
        $canonicalUrl = $request->url();
        $brandLogoUrl = route('laravel-crm.portal.outreach-assets.brand-logo');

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

        $ogTitle = trim((string) ($content['headline'] ?? $asset->title)).' — Techfusion Automata';
        $rawSummary = trim(strip_tags((string) ($content['executive_summary'] ?? '')));
        $ogDescription = $rawSummary !== ''
            ? Str::limit(preg_replace('/\s+/', ' ', $rawSummary) ?? $rawSummary, 190, '...')
            : 'Bespoke diagnostic briefing prepared by Techfusion Automata.';

        return view('laravel-crm::portal.outreach-assets.show', [
            'asset' => $asset,
            'content' => $content,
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

    public function image(OutreachAsset $asset)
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

        return response()->file($fullPath, [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function pdf(OutreachAsset $asset)
    {
        if (! $asset->isReady()) {
            abort(404);
        }

        $asset->increment('download_count');

        $fullPdf = $this->resolveStorageFile($asset->pdf_path);
        if ($fullPdf) {
            $filename = ($asset->slug ?: 'briefing').'.pdf';

            return response()->file($fullPdf, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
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

        $pdf = Pdf::loadView('laravel-crm::portal.outreach-assets.pdf', [
            'asset' => $asset,
            'content' => $asset->content_json ?? [],
            'imageDataUri' => $imageDataUri,
        ]);

        return $pdf->stream(($asset->slug ?: 'briefing').'.pdf');
    }

    protected function brandLogoPath(): string
    {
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
