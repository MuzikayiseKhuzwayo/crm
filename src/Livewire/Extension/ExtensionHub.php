<?php

namespace VentureDrake\LaravelCrm\Livewire\Extension;

use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachActivity;

class ExtensionHub extends Component
{
    use Toast;

    public ?string $generatedToken = null;

    public function generateToken(): void
    {
        $user = auth()->user();
        if (! $user || ! method_exists($user, 'createToken')) {
            $this->error('API tokens are not enabled on this user model.');

            return;
        }

        $token = $user->createToken('Alchemy Companion Extension · '.now()->format('Y-m-d H:i'));
        $this->generatedToken = $token->plainTextToken;
        $this->success('New Alchemy Companion API token generated. Copy it now — it is shown once.');
    }

    public function render()
    {
        $lastHeartbeat = null;
        $totalActivities = 0;
        $commentTouchpoints = 0;

        try {
            if (Schema::hasTable((new LinkedinCampaign)->getTable())) {
                $lastHeartbeat = LinkedinCampaign::query()->max('last_worker_heartbeat_at');
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new OutreachActivity)->getTable())) {
                $totalActivities = OutreachActivity::query()->count();
                $commentTouchpoints = OutreachActivity::query()
                    ->where('activity_type', OutreachActivity::TYPE_COMMENT)
                    ->count();
            }
        } catch (\Throwable) {
        }

        $zipPath = __DIR__.'/../../../resources/downloads/alchemy-companion.zip';
        $zipExists = file_exists($zipPath);
        $zipSizeKb = $zipExists ? round(filesize($zipPath) / 1024, 1) : 0;

        return view('laravel-crm::livewire.extension.extension-hub', [
            'apiBaseUrl' => rtrim((string) config('app.url'), '/').'/'.ltrim((string) config('laravel-crm.route_prefix', 'crm'), '/').'/api/v2',
            'lastHeartbeat' => $lastHeartbeat,
            'totalActivities' => $totalActivities,
            'commentTouchpoints' => $commentTouchpoints,
            'zipExists' => $zipExists,
            'zipSizeKb' => $zipSizeKb,
            'extensionVersion' => '3.0.0',
        ]);
    }
}
