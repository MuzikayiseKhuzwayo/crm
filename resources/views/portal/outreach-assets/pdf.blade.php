@php
    $modal = is_array($modal ?? null)
        ? $modal
        : (new \VentureDrake\LaravelCrm\Services\OutreachAssetModalResolver)->resolve($asset, request());
    $theme = is_array($modal['theme'] ?? null)
        ? $modal['theme']
        : (new \VentureDrake\LaravelCrm\Services\OutreachAssetThemeResolver)->resolve($modal['campaign'] ?? null, $asset);
    $cssVars = is_array($theme['css_vars'] ?? null) ? $theme['css_vars'] : [];

    $bg = $cssVars['--bg'] ?? '#ffffff';
    $surface = $cssVars['--surface'] ?? '#ffffff';
    $surfaceElevated = $cssVars['--surface-elevated'] ?? '#f8fafc';
    $border = $cssVars['--border'] ?? '#e2e8f0';
    $text = $cssVars['--text'] ?? '#0f172a';
    $textMuted = $cssVars['--text-muted'] ?? '#475569';
    $accent = $cssVars['--accent'] ?? '#1d4ed8';
    $accentInk = $cssVars['--accent-ink'] ?? '#ffffff';

    $brandName = (string) ($modal['brand_name'] ?? $theme['brand_name'] ?? config('app.name', 'Alchemy'));
    $brandSubtitle = (string) ($modal['brand_subtitle'] ?? $theme['brand_subtitle'] ?? 'Executive Diagnostic Briefing');
    $footerText = (string) ($modal['brand_footer_left'] ?? $theme['brand_footer_left'] ?? $brandName);
    $brandEmail = trim((string) ($modal['brand_email'] ?? $theme['brand_email'] ?? ''));
@endphp
<!DOCTYPE html>
<html lang="en" data-theme-preset="{{ $theme['preset'] ?? 'obsidian' }}">
<head>
    <meta charset="utf-8">
    <title>{{ $asset->title }} — {{ $brandName }}</title>
    <style>
        :root {
            --bg: {{ $bg }};
            --surface: {{ $surface }};
            --surface-elevated: {{ $surfaceElevated }};
            --border: {{ $border }};
            --text: {{ $text }};
            --text-muted: {{ $textMuted }};
            --accent: {{ $accent }};
            --accent-ink: {{ $accentInk }};
        }
        @page { margin: 20px; }
        body {
            font-family: DejaVu Sans, sans-serif;
            background-color: {{ $bg }};
            color: {{ $text }};
            font-size: 11.5px;
            line-height: 1.55;
            margin: 0;
            padding: 16px;
        }
        .brand-bar {
            border-bottom: 2px solid {{ $accent }};
            padding-bottom: 10px;
            margin-bottom: 16px;
        }
        .brand {
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: {{ $accent }};
        }
        .brand-sub {
            font-size: 9.5px;
            color: {{ $textMuted }};
            margin-top: 2px;
        }
        .visual-img { width: 100%; height: auto; display: block; border-radius: 6px; }
        h1 { font-size: 19px; margin: 6px 0 8px; color: {{ $text }}; }
        .intro { font-size: 11.5px; color: {{ $textMuted }}; margin: 0 0 14px; }
        .kpi-strip { margin: 0 0 12px; }
        .kpi-chip {
            display: inline-block;
            font-size: 9.5px;
            font-weight: bold;
            padding: 3px 8px;
            margin: 0 6px 6px 0;
            border-radius: 4px;
            background-color: {{ $surfaceElevated }};
            border: 1px solid {{ $border }};
            color: {{ $accent }};
        }
        .sec-card {
            background-color: {{ $surface }};
            border: 1px solid {{ $border }};
            border-radius: 6px;
            padding: 12px 14px;
            margin-bottom: 12px;
        }
        .sec-head {
            border-bottom: 1px solid {{ $border }};
            padding-bottom: 6px;
            margin-bottom: 8px;
        }
        .sec-badge {
            display: inline-block;
            font-size: 9.5px;
            font-weight: bold;
            padding: 2px 6px;
            border-radius: 3px;
            background-color: {{ $accent }};
            color: {{ $accentInk }};
            margin-right: 6px;
        }
        .sec-title {
            display: inline;
            font-size: 13px;
            font-weight: bold;
            color: {{ $text }};
            margin: 0;
        }
        .bul-row { margin-bottom: 6px; color: {{ $text }}; }
        .bul-mark { color: {{ $accent }}; font-weight: bold; margin-right: 4px; }
        .sec-para { color: {{ $textMuted }}; margin: 0; }
        .quote-box {
            background-color: {{ $surfaceElevated }};
            border: 1px solid {{ $border }};
            border-left: 3px solid {{ $accent }};
            padding: 8px 10px;
            margin-top: 6px;
            font-style: italic;
            color: {{ $text }};
        }
        .footer {
            margin-top: 18px;
            font-size: 9.5px;
            color: {{ $textMuted }};
            border-top: 1px solid {{ $border }};
            padding-top: 8px;
        }
    </style>
</head>
<body class="alchemy-themed-doc">
    @if(!empty($imageDataUri))
        <img class="visual-img" src="{{ $imageDataUri }}" alt="{{ $asset->title }}">
    @else
        <div class="brand-bar">
            <div class="brand">{{ $brandName }} &middot; {{ str_replace('_', ' ', $asset->phase_key) }}</div>
            <div class="brand-sub">{{ $brandSubtitle }}</div>
        </div>
        <h1>{{ $content['headline'] ?? $asset->title }}</h1>
        @if(!empty($content['executive_summary']))
            <p class="intro">{{ $content['executive_summary'] }}</p>
        @endif
        @if(!empty($asset->rendered_html))
            {!! $asset->rendered_html !!}
        @endif
        <div class="footer">
            {{ $footerText }}@if($brandEmail !== '') &middot; {{ $brandEmail }}@endif
        </div>
    @endif
</body>
</html>
