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

        return view('laravel-crm::portal.outreach-assets.show', [
            'asset' => $asset,
            'content' => $asset->content_json ?? [],
        ]);
    }

    public function pdf(OutreachAsset $asset)
    {
        if (! $asset->isReady()) {
            abort(404);
        }

        $asset->increment('download_count');

        if ($asset->pdf_path) {
            $fullPath = str_starts_with($asset->pdf_path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $asset->pdf_path)
                ? $asset->pdf_path
                : storage_path('app/'.ltrim($asset->pdf_path, '/'));

            if (File::exists($fullPath)) {
                $filename = ($asset->slug ?: 'briefing').'.pdf';

                return response()->file($fullPath, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="'.$filename.'"',
                ]);
            }
        }

        $pdf = Pdf::loadView('laravel-crm::portal.outreach-assets.pdf', [
            'asset' => $asset,
            'content' => $asset->content_json ?? [],
        ]);

        return $pdf->stream(($asset->slug ?: 'briefing').'.pdf');
    }
}
