<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $asset->title }}</title>
    <style>
        @page { margin: 16px; }
        body { font-family: DejaVu Sans, sans-serif; color: #1e293b; font-size: 12px; line-height: 1.55; margin: 12px; }
        .brand { font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #ff6b1a; }
        .visual-img { width: 100%; height: auto; display: block; border-radius: 6px; }
        h1 { font-size: 20px; margin: 8px 0 12px; color: #0f172a; }
        h2 { font-size: 14px; margin: 20px 0 8px; color: #0f172a; border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; }
        ul, ol { margin: 0 0 12px; padding-left: 18px; }
        li { margin-bottom: 6px; }
        .footer { margin-top: 20px; font-size: 10px; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 8px; }
    </style>
    @include('laravel-crm::partials.brand-kit-styles')
</head>
<body class="alchemy-themed-doc">
    @php
        $resolvedKit = null;
        try {
            $profileTable = config('laravel-crm.db_table_prefix', 'crm_').'workspace_profiles';
            if (\Illuminate\Support\Facades\Schema::hasTable($profileTable)) {
                $profile = \VentureDrake\LaravelCrm\Models\WorkspaceProfile::query()->first();
                $resolvedKit = $profile?->resolvedBrandKit();
            }
        } catch (\Throwable) {
            $resolvedKit = null;
        }
        $brandName = $resolvedKit['brand_name'] ?? 'Alchemy by Techfusion Automata';
        $footerText = $resolvedKit['footer_text'] ?? 'Alchemy by Techfusion Automata';
    @endphp
    @if(!empty($imageDataUri))
        <img class="visual-img" src="{{ $imageDataUri }}" alt="{{ $asset->title }}">
    @else
        <div class="alchemy-brand-bar">
            <div class="brand">{{ $brandName }} &middot; {{ str_replace('_', ' ', $asset->phase_key) }}</div>
        </div>
        @if(!empty($asset->rendered_html))
            {!! $asset->rendered_html !!}
        @else
            <h1>{{ $content['headline'] ?? $asset->title }}</h1>
            <p>{{ $content['executive_summary'] ?? '' }}</p>
        @endif
        <div class="footer alchemy-brand-footer">{{ $footerText }}</div>
    @endif
</body>
</html>
