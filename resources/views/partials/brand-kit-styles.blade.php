@php
    $brandKit = null;
    try {
        $profileTable = config('laravel-crm.db_table_prefix', 'crm_').'workspace_profiles';
        if (\Illuminate\Support\Facades\Schema::hasTable($profileTable)) {
            $profile = \VentureDrake\LaravelCrm\Models\WorkspaceProfile::query()->first();
            if ($profile) {
                $brandKit = $profile->resolvedBrandKit();
            }
        }
    } catch (\Throwable) {
        $brandKit = null;
    }

    $brandKit ??= [
        'brand_name' => config('app.name', 'Alchemy'),
        'logo_url' => null,
        'primary_color' => '#0f172a',
        'accent_color' => '#ff6b1a',
        'surface_color' => '#f8fafc',
        'text_color' => '#0f172a',
        'footer_text' => 'Alchemy by Techfusion Automata',
    ];
@endphp
<style>
    :root {
        --alchemy-brand-primary: {{ $brandKit['primary_color'] }};
        --alchemy-brand-accent: {{ $brandKit['accent_color'] }};
        --alchemy-brand-surface: {{ $brandKit['surface_color'] }};
        --alchemy-brand-text: {{ $brandKit['text_color'] }};
    }
    .alchemy-brand-bar {
        border-bottom: 3px solid {{ $brandKit['accent_color'] }};
        padding-bottom: 8px;
        margin-bottom: 14px;
    }
    .alchemy-brand-accent {
        color: {{ $brandKit['accent_color'] }};
    }
    .container-document h1,
    .alchemy-themed-doc h1 {
        color: {{ $brandKit['primary_color'] }};
    }
    .container-document h2,
    .alchemy-themed-doc h2 {
        color: {{ $brandKit['primary_color'] }};
        border-bottom-color: {{ $brandKit['accent_color'] }};
    }
    .alchemy-themed-doc .brand {
        color: {{ $brandKit['accent_color'] }};
    }
    .container-document thead th,
    .container-document .table-items th {
        border-bottom: 2px solid {{ $brandKit['primary_color'] }};
        color: {{ $brandKit['primary_color'] }};
    }
    .alchemy-brand-footer {
        margin-top: 20px;
        font-size: 10px;
        color: #64748b;
        border-top: 1px solid #e2e8f0;
        padding-top: 8px;
    }
</style>
