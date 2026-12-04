<?php

namespace VentureDrake\LaravelCrm\Http\Controllers\Portal;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\File;
use Throwable;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Services\Agent\TelegramBotService;

class OutreachAssetPortalController extends Controller
{
    public function show(OutreachAsset $asset)
    {
        if (! $asset->isReady()) {
            abort(404);
        }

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

        $logoFile = dirname(__DIR__, 4).'/resources/assets/techfusion_automata_logo.png';
        $logoDataUri = File::exists($logoFile)
            ? 'data:image/png;base64,'.base64_encode(File::get($logoFile))
            : '';

        return view('laravel-crm::portal.outreach-assets.show', [
            'asset' => $asset,
            'content' => $asset->content_json ?? [],
            'imageUrl' => $asset->imageUrl(),
            'hasPdfFile' => $this->resolveStorageFile($asset->pdf_path) !== null,
            'logoDataUri' => $logoDataUri,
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
