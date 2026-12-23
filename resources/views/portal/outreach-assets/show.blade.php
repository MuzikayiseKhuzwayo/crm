@php
    $modal = is_array($modal ?? null)
        ? $modal
        : (new \VentureDrake\LaravelCrm\Services\OutreachAssetModalResolver)->resolve($asset, request());
    $theme = is_array($modal['theme'] ?? null)
        ? $modal['theme']
        : (new \VentureDrake\LaravelCrm\Services\OutreachAssetThemeResolver)->resolve($modal['campaign'] ?? null, $asset);
    $cssVars = is_array($theme['css_vars'] ?? null) ? $theme['css_vars'] : [];
    $isDark = (bool) ($theme['is_dark'] ?? true);
    $presetName = (string) ($theme['preset'] ?? 'obsidian');

    $bookingUrl = (string) ($modal['booking_url'] ?? '');
    $brandName = (string) ($modal['brand_name'] ?? $theme['brand_name'] ?? config('app.name', 'Alchemy'));
    $brandSubtitle = (string) ($modal['brand_subtitle'] ?? $theme['brand_subtitle'] ?? 'Executive Diagnostic Briefing');
    $brandFooterLeft = (string) ($modal['brand_footer_left'] ?? $theme['brand_footer_left'] ?? $brandName);
    $brandEmail = trim((string) ($modal['brand_email'] ?? $theme['brand_email'] ?? ''));
    $customLogoUrl = trim((string) ($modal['logo_url'] ?? $theme['logo_url'] ?? ''));
    $logoDataUri = (string) ($logoDataUri ?? '');
    $brandMonogram = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $brandName) ?: 'A', 0, 2));

    $isPreview = (bool) ($isPreview ?? false);
    $modalDelayMs = max(1000, ((int) ($modal['delay_seconds'] ?? 10)) * 1000);
    $attributionQuery = is_array($attributionQuery ?? null) ? $attributionQuery : [];
    $eventsUrl = $isPreview
        ? ''
        : (string) ($eventsUrl ?? route('laravel-crm.portal.outreach-assets.events', ['asset' => $asset->external_id]));

    $imageDownloadUrl = ! empty($imageUrl)
        ? $imageUrl.'?'.http_build_query(array_merge($attributionQuery, ['download' => '1']))
        : null;
    $pdfInlineUrl = $isPreview ? '' : $asset->pdfUrl().'?inline=1#view=FitH';
    $pdfDownloadUrl = $isPreview ? '' : $asset->pdfUrl().(! empty($attributionQuery) ? '?'.http_build_query($attributionQuery) : '');

    $blueprint = is_array($modal['blueprint'] ?? null) ? $modal['blueprint'] : null;
    $activePhaseCount = is_array($blueprint['active_phases'] ?? null) && count($blueprint['active_phases']) > 0
        ? count($blueprint['active_phases'])
        : 7;

    $isP0 = $asset->phase_number <= 1 || $asset->campaign_track === \VentureDrake\LaravelCrm\Models\OutreachAsset::TRACK_PRE_MEETING_WARMUP;
    $dateLabel = strtoupper(($asset->generated_at ?? now())->format('M Y'));
    if ($asset->campaign_track === \VentureDrake\LaravelCrm\Models\OutreachAsset::TRACK_PRE_MEETING_WARMUP) {
        $pillText = 'PRE-MEETING · '.strtoupper(str_replace('pre_meeting_', '', $asset->phase_key)).' · '.$dateLabel;
    } elseif ($activePhaseCount === 1) {
        $pillText = 'P0 DIAGNOSTIC · '.$dateLabel;
    } else {
        $pillText = 'STEP '.max(1, (int) $asset->phase_number).'/'.$activePhaseCount.' · '.($isP0 ? 'P0 DIAGNOSTIC' : 'VALUE ASSET').' · '.$dateLabel;
    }

    $companyName = is_array($asset->context_snapshot ?? null)
        ? trim((string) ($asset->context_snapshot['company'] ?? ''))
        : '';
    $eyebrow = 'BESPOKE DIAGNOSTIC BRIEFING'.($companyName !== '' ? ' · PREPARED FOR '.strtoupper($companyName) : '');
    $heroTitle = (string) ($content['headline'] ?? $asset->title);
    $heroIntro = (string) ($content['executive_summary'] ?? '');

    $modalCopy = [
        'eyebrow' => (string) ($modal['eyebrow'] ?? ''),
        'hook' => (string) ($modal['hook'] ?? ''),
        'body' => (string) ($modal['body'] ?? ''),
        'cta' => (string) ($modal['cta'] ?? 'Book 15-Min Live Walkthrough'),
        'reassurance' => (string) ($modal['reassurance'] ?? ''),
    ];
    $topbarCta = (string) ($modal['topbar_cta'] ?? $modalCopy['cta']);
    $resolvedOgTitle = $ogTitle ?? ($asset->title.' — '.$brandName);
    $resolvedOgDescription = $ogDescription ?? ('Bespoke diagnostic briefing prepared by '.$brandName.'.');
@endphp
<!DOCTYPE html>
<html lang="en" data-theme-preset="{{ $presetName }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $resolvedOgTitle }}</title>
    <meta name="description" content="{{ $resolvedOgDescription }}">
    <link rel="canonical" href="{{ $canonicalUrl ?? $asset->publicUrl() }}">

    {{-- Browser tab logo / favicon --}}
    @php($faviconHref = $customLogoUrl !== '' ? $customLogoUrl : ($brandLogoUrl ?? '/p/assets/brand-logo.png'))
    <link rel="icon" type="image/png" href="{{ $faviconHref }}">
    <link rel="shortcut icon" type="image/png" href="{{ $faviconHref }}">
    <link rel="apple-touch-icon" href="{{ $faviconHref }}">
    <meta name="theme-color" content="{{ $cssVars['--bg'] ?? '#0a0b0e' }}">

    {{-- Open Graph (Facebook, Instagram, LinkedIn, WhatsApp) --}}
    <meta property="og:type" content="article">
    <meta property="og:site_name" content="{{ $brandName }}">
    <meta property="og:url" content="{{ $canonicalUrl ?? $asset->publicUrl() }}">
    <meta property="og:title" content="{{ $resolvedOgTitle }}">
    <meta property="og:description" content="{{ $resolvedOgDescription }}">
    @if(!empty($ogImageUrl))
        <meta property="og:image" content="{{ $ogImageUrl }}">
        <meta property="og:image:secure_url" content="{{ $ogImageUrl }}">
        <meta property="og:image:type" content="{{ $ogImageMime ?? 'image/png' }}">
        @if(!empty($ogImageWidth) && !empty($ogImageHeight))
            <meta property="og:image:width" content="{{ $ogImageWidth }}">
            <meta property="og:image:height" content="{{ $ogImageHeight }}">
        @endif
        <meta property="og:image:alt" content="{{ $asset->title }}">
    @endif

    {{-- X / Twitter Card --}}
    <meta name="twitter:card" content="{{ $twitterCard ?? 'summary_large_image' }}">
    <meta name="twitter:title" content="{{ $resolvedOgTitle }}">
    <meta name="twitter:description" content="{{ $resolvedOgDescription }}">
    @if(!empty($ogImageUrl))
        <meta name="twitter:image" content="{{ $ogImageUrl }}">
        <meta name="twitter:image:alt" content="{{ $asset->title }}">
    @endif
    <style>
        :root {
            color-scheme: {{ $isDark ? 'dark' : 'light' }};
            --bg: {{ $cssVars['--bg'] ?? '#0a0b0e' }};
            --surface: {{ $cssVars['--surface'] ?? '#111318' }};
            --surface-elevated: {{ $cssVars['--surface-elevated'] ?? '#1a1d24' }};
            --border: {{ $cssVars['--border'] ?? '#232732' }};
            --text: {{ $cssVars['--text'] ?? '#f4f4f5' }};
            --text-muted: {{ $cssVars['--text-muted'] ?? '#a1a1aa' }};
            --accent: {{ $cssVars['--accent'] ?? '#e4e4e7' }};
            --accent-ink: {{ $cssVars['--accent-ink'] ?? '#0a0b0e' }};
            --accent-soft: {{ $cssVars['--accent-soft'] ?? 'rgba(228, 228, 231, 0.14)' }};
            --accent-border: {{ $cssVars['--accent-border'] ?? 'rgba(228, 228, 231, 0.36)' }};
            --p0-bg: {{ $cssVars['--p0-bg'] ?? 'rgba(239, 68, 68, 0.12)' }};
            --p0-text: {{ $cssVars['--p0-text'] ?? '#fca5a5' }};
            --p0-border: {{ $cssVars['--p0-border'] ?? 'rgba(239, 68, 68, 0.38)' }};
            --backdrop: {{ $cssVars['--backdrop'] ?? 'rgba(5, 6, 10, 0.78)' }};
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            background: var(--bg);
            color: var(--text);
            font-family: 'Segoe UI', Inter, -apple-system, BlinkMacSystemFont, sans-serif;
            -webkit-font-smoothing: antialiased;
            font-variant-numeric: tabular-nums;
            min-height: 100vh;
        }
        body {
            background-color: var(--bg);
            @if($isDark)
            background-image:
                radial-gradient(ellipse 70% 35% at 88% 0%, var(--accent-soft), transparent 65%),
                linear-gradient(rgba(255, 255, 255, 0.024) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255, 255, 255, 0.024) 1px, transparent 1px);
            background-size: 100% 100%, 36px 36px, 36px 36px;
            @else
            background-image: radial-gradient(ellipse 70% 30% at 88% 0%, var(--accent-soft), transparent 65%);
            @endif
            padding: 36px 20px 56px;
        }
        .preview-banner {
            max-width: 1080px;
            margin: 0 auto 20px;
            padding: 10px 16px;
            border-radius: 8px;
            border: 1px solid var(--accent-border);
            background: var(--accent-soft);
            color: var(--text);
            font-size: 12.5px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .preview-banner strong { color: var(--accent); }
        .canvas {
            max-width: 1080px;
            margin: 0 auto;
        }

        /* Brand Bar */
        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            padding-bottom: 22px;
            border-bottom: 1px solid var(--border);
            margin-bottom: 28px;
        }
        .brand-lockup {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .brand-logo {
            width: 40px;
            height: 40px;
            object-fit: contain;
            border-radius: 8px;
        }
        .brand-monogram {
            width: 40px;
            height: 40px;
            border-radius: 8px;
            background: var(--accent);
            color: var(--accent-ink);
            font-size: 14px;
            font-weight: 800;
            letter-spacing: 0.06em;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .brand-name {
            font-size: 15px;
            font-weight: 700;
            letter-spacing: 0.14em;
            color: var(--text);
            text-transform: uppercase;
            line-height: 1.2;
        }
        .brand-sub {
            font-size: 11px;
            letter-spacing: 0.12em;
            color: var(--text-muted);
            text-transform: uppercase;
            margin-top: 3px;
        }
        .topbar-right {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .top-pill {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: var(--text);
            background: var(--surface-elevated);
            border: 1px solid var(--border);
            padding: 7px 13px;
            border-radius: 6px;
            white-space: nowrap;
        }
        .top-pill.p0 {
            color: var(--p0-text);
            background: var(--p0-bg);
            border-color: var(--p0-border);
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 36px;
            padding: 0 15px;
            border-radius: 6px;
            border: 1px solid var(--border);
            background: var(--surface-elevated);
            color: var(--text);
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn:hover { border-color: var(--accent); }
        .btn:focus-visible, .modal-close:focus-visible {
            outline: 2px solid var(--accent);
            outline-offset: 2px;
        }
        .btn-solid {
            background: var(--accent);
            border-color: var(--accent);
            color: var(--accent-ink);
        }
        .btn-solid:hover { opacity: 0.92; }

        /* Hero Header */
        .hero { margin-bottom: 24px; }
        .eyebrow {
            font-size: 11.5px;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--accent);
            margin-bottom: 10px;
        }
        .hero-title {
            font-size: 30px;
            font-weight: 700;
            line-height: 1.2;
            letter-spacing: -0.02em;
            color: var(--text);
            margin-bottom: 12px;
        }
        .hero-intro {
            font-size: 15px;
            line-height: 1.58;
            color: var(--text-muted);
        }

        /* Blueprint KPI Strip */
        .kpi-strip {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 18px;
        }
        .kpi-chip {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 11.5px;
            font-weight: 600;
            letter-spacing: 0.04em;
            padding: 5px 11px;
            border-radius: 999px;
            background: var(--surface);
            border: 1px solid var(--accent-border);
            color: var(--accent);
        }

        /* Section Cards */
        .sections {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }
        .sec-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 20px 24px;
        }
        .sec-head {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
            padding-bottom: 11px;
            border-bottom: 1px solid var(--border);
        }
        .sec-badge {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 11.5px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 4px 9px;
            border-radius: 5px;
            background: var(--surface-elevated);
            color: var(--text);
            border: 1px solid var(--border);
            flex-shrink: 0;
        }
        .sec-badge.p0 {
            background: var(--p0-bg);
            color: var(--p0-text);
            border-color: var(--p0-border);
        }
        .sec-title {
            font-size: 17.5px;
            font-weight: 600;
            color: var(--text);
            line-height: 1.3;
            letter-spacing: -0.01em;
        }
        .sec-body {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .sec-para {
            font-size: 14px;
            line-height: 1.55;
            color: var(--text-muted);
        }
        .bul-row {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            font-size: 14.5px;
            line-height: 1.52;
            color: var(--text);
        }
        .bul-mark {
            color: var(--accent);
            font-weight: 700;
            font-size: 16px;
            line-height: 1.35;
            flex-shrink: 0;
            width: 14px;
            text-align: center;
        }
        .chk-text strong { color: var(--text); font-weight: 600; }
        .quote-box {
            background: var(--surface-elevated);
            border: 1px solid var(--border);
            border-left: 3px solid var(--accent);
            border-radius: 6px;
            padding: 12px 16px;
            font-size: 14px;
            font-style: italic;
            line-height: 1.55;
            color: var(--text);
        }
        code {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 12.4px;
            color: var(--text);
            background: var(--surface-elevated);
            border: 1px solid var(--border);
            padding: 1px 6px;
            border-radius: 4px;
        }
        .visual-frame {
            border-radius: 10px;
            overflow: hidden;
            border: 1px solid var(--border);
            background: var(--bg);
        }
        .visual-frame img {
            display: block;
            width: 100%;
            height: auto;
        }
        .pdf-frame {
            width: 100%;
            height: 82vh;
            min-height: 640px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #ffffff;
        }
        details.text-companion {
            margin-top: 18px;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 14px 18px;
            background: var(--surface);
        }
        details.text-companion summary {
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-muted);
        }

        /* Conversion Booking Modal */
        dialog.booking-modal {
            width: min(540px, calc(100vw - 32px));
            padding: 0;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--surface);
            color: var(--text);
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.36);
            margin: auto;
        }
        dialog.booking-modal::backdrop {
            background: var(--backdrop);
            backdrop-filter: blur(4px);
        }
        .modal-inner {
            padding: 28px 28px 24px;
            position: relative;
        }
        .modal-close {
            position: absolute;
            top: 16px;
            right: 16px;
            width: 32px;
            height: 32px;
            border-radius: 6px;
            border: 1px solid var(--border);
            background: transparent;
            color: var(--text-muted);
            font-size: 18px;
            line-height: 1;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .modal-close:hover { color: var(--text); border-color: var(--accent); }
        .modal-eyebrow {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: var(--accent);
            margin-bottom: 10px;
        }
        .modal-hook {
            font-size: 22px;
            font-weight: 700;
            line-height: 1.24;
            color: var(--text);
            margin: 0 0 12px;
            padding-right: 28px;
        }
        .modal-body {
            font-size: 14.5px;
            line-height: 1.58;
            color: var(--text-muted);
            margin: 0 0 22px;
        }
        .modal-cta {
            width: 100%;
            height: 44px;
            font-size: 15px;
            border-radius: 8px;
        }
        .modal-reassurance {
            margin-top: 12px;
            font-size: 12px;
            color: var(--text-muted);
            text-align: center;
        }
        .modal-footer {
            margin-top: 20px;
            padding-top: 14px;
            border-top: 1px solid var(--border);
            font-size: 12px;
            color: var(--text-muted);
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        .modal-footer a {
            color: var(--accent);
            text-decoration: none;
        }
        .modal-footer a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    @if($isPreview)
        <div class="preview-banner" role="status">
            <span><strong>Live Sample Preview</strong> — Unsaved sample generated with preset <code>{{ $presetName }}</code> &amp; blueprint <code>{{ $blueprint['key'] ?? 'default' }}</code>.</span>
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <span>Accent <code>{{ $theme['accent_color'] ?? '' }}</code> · Contrast {{ $theme['contrast_on_surface'] ?? '' }}:1</span>
                <button type="button" class="btn btn-solid" id="preview-popup-modal-btn" style="height: 30px; padding: 0 12px; font-size: 12px;">Preview Popup Modal</button>
            </div>
        </div>
    @endif

    <main class="canvas">
        @if(!empty($imageUrl))
            <div class="topbar" style="padding-bottom: 14px; margin-bottom: 16px; justify-content: flex-end;">
                <div class="topbar-right">
                    <button type="button" class="btn btn-solid" id="open-booking-modal">{{ $topbarCta }}</button>
                    <a class="btn" id="download-png-btn" href="{{ $imageDownloadUrl }}" download="{{ ($asset->slug ?: 'asset').'.png' }}">Download PNG</a>
                </div>
            </div>
            <div class="visual-frame">
                <img src="{{ $imageUrl }}" alt="{{ $asset->title }}" loading="eager">
            </div>
            @if(!empty($asset->rendered_html))
                <details class="text-companion" id="text-companion-details">
                    <summary>View copy-paste text version</summary>
                    <div style="margin-top: 14px;">{!! $asset->rendered_html !!}</div>
                </details>
            @endif
        @elseif(!empty($hasPdfFile))
            <div class="topbar" style="padding-bottom: 14px; margin-bottom: 16px;">
                <div class="brand-lockup">
                    @if($customLogoUrl !== '')
                        <img src="{{ $customLogoUrl }}" alt="{{ $brandName }}" class="brand-logo" />
                    @elseif($logoDataUri !== '')
                        <img src="{{ $logoDataUri }}" alt="{{ $brandName }}" class="brand-logo" />
                    @else
                        <span class="brand-monogram" aria-hidden="true">{{ $brandMonogram }}</span>
                    @endif
                    <div>
                        <div class="brand-name">{{ $asset->title }}</div>
                        <div class="brand-sub">{{ $brandName }} &middot; Executive Assessment PDF</div>
                    </div>
                </div>
                <div class="topbar-right">
                    <button type="button" class="btn btn-solid" id="open-booking-modal">{{ $topbarCta }}</button>
                    <a class="btn" id="download-pdf-btn" href="{{ $pdfDownloadUrl }}" download="{{ ($asset->slug ?: 'briefing').'.pdf' }}">Download PDF</a>
                </div>
            </div>
            <iframe class="pdf-frame" src="{{ $pdfInlineUrl }}" title="{{ $asset->title }}"></iframe>
        @else
            <header class="topbar">
                <div class="brand-lockup">
                    @if($customLogoUrl !== '')
                        <img src="{{ $customLogoUrl }}" alt="{{ $brandName }}" class="brand-logo" />
                    @elseif($logoDataUri !== '')
                        <img src="{{ $logoDataUri }}" alt="{{ $brandName }}" class="brand-logo" />
                    @else
                        <span class="brand-monogram" aria-hidden="true">{{ $brandMonogram }}</span>
                    @endif
                    <div>
                        <div class="brand-name">{{ $brandName }}</div>
                        <div class="brand-sub">{{ $brandSubtitle }}</div>
                    </div>
                </div>
                <div class="topbar-right">
                    <span class="top-pill {{ $isP0 ? 'p0' : '' }}">{{ $pillText }}</span>
                    <button type="button" class="btn btn-solid" id="open-booking-modal">{{ $topbarCta }}</button>
                </div>
            </header>

            <section class="hero">
                <div class="eyebrow">{{ $eyebrow }}</div>
                <h1 class="hero-title">{{ $heroTitle }}</h1>
                @if($heroIntro !== '')
                    <p class="hero-intro">{{ $heroIntro }}</p>
                @endif
            </section>

            @if(!empty($asset->rendered_html))
                {!! $asset->rendered_html !!}
            @endif
        @endif
    </main>

    <dialog id="tf-booking-modal" class="booking-modal" aria-labelledby="tf-booking-title">
        <div class="modal-inner">
            <button type="button" class="modal-close" id="close-booking-modal" aria-label="Close booking dialog">&times;</button>
            <div class="modal-eyebrow">{{ $modalCopy['eyebrow'] }}</div>
            <h2 class="modal-hook" id="tf-booking-title">{{ $modalCopy['hook'] }}</h2>
            <p class="modal-body">{{ $modalCopy['body'] }}</p>

            <a class="btn btn-solid modal-cta" id="tf-modal-cta" href="{{ $bookingUrl }}" target="_blank" rel="noopener noreferrer">
                {{ $modalCopy['cta'] }} &rarr;
            </a>
            <div class="modal-reassurance">{{ $modalCopy['reassurance'] }}</div>

            <div class="modal-footer">
                <span>{{ $brandFooterLeft }}</span>
                @if($brandEmail !== '')
                    <span><a id="tf-modal-email" href="mailto:{{ $brandEmail }}">{{ $brandEmail }}</a></span>
                @endif
            </div>
        </div>
    </dialog>

    <script>
        (function () {
            var eventsUrl = @json($eventsUrl);
            var isPreview = @json($isPreview);
            var attribution = @json($attributionQuery);
            var delayMs = {{ (int) $modalDelayMs }};
            var storageKey = 'tf_booking_modal_shown_{{ $asset->external_id }}';
            var visitorKey = 'tf_asset_visitor_id';

            var getVisitorId = function () {
                try {
                    var existing = localStorage.getItem(visitorKey);
                    if (existing) return existing;
                    var generated = 'v_' + Math.random().toString(36).slice(2) + Date.now().toString(36);
                    localStorage.setItem(visitorKey, generated);
                    return generated;
                } catch (e) {
                    return 'v_' + Date.now().toString(36);
                }
            };

            var visitorId = getVisitorId();

            var track = function (eventType, eventValue, metadata) {
                if (isPreview || !eventsUrl) return;
                try {
                    var payload = {
                        event_type: eventType,
                        event_value: typeof eventValue === 'number' ? Math.round(eventValue) : null,
                        visitor_id: visitorId,
                        referrer: document.referrer || null,
                        metadata: metadata || null
                    };
                    if (attribution && typeof attribution === 'object') {
                        for (var k in attribution) {
                            if (Object.prototype.hasOwnProperty.call(attribution, k)) {
                                payload[k] = attribution[k];
                            }
                        }
                    }
                    var body = JSON.stringify(payload);
                    if (navigator.sendBeacon) {
                        var blob = new Blob([body], { type: 'application/json' });
                        navigator.sendBeacon(eventsUrl, blob);
                    } else if (window.fetch) {
                        fetch(eventsUrl, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: body,
                            keepalive: true
                        }).catch(function () {});
                    }
                } catch (e) {}
            };

            var dialog = document.getElementById('tf-booking-modal');
            var openBtn = document.getElementById('open-booking-modal');
            var previewModalBtn = document.getElementById('preview-popup-modal-btn');
            var closeBtn = document.getElementById('close-booking-modal');
            var ctaLink = document.getElementById('tf-modal-cta');
            var emailLink = document.getElementById('tf-modal-email');
            var detailsEl = document.getElementById('text-companion-details');

            if (dialog && typeof dialog.showModal === 'function') {
                var openModal = function (trigger) {
                    if (!dialog.open) {
                        dialog.showModal();
                        track('modal_shown', null, { trigger: trigger || 'manual' });
                    }
                };

                if (openBtn) {
                    openBtn.addEventListener('click', function () {
                        openModal('manual');
                    });
                }
                if (previewModalBtn) {
                    previewModalBtn.addEventListener('click', function () {
                        openModal('preview_button');
                    });
                }
                if (closeBtn) {
                    closeBtn.addEventListener('click', function () {
                        dialog.close();
                        track('modal_dismissed', null, { method: 'close_button' });
                    });
                }
                dialog.addEventListener('cancel', function () {
                    track('modal_dismissed', null, { method: 'escape' });
                });
                dialog.addEventListener('click', function (e) {
                    var rect = dialog.getBoundingClientRect();
                    var inDialog = e.clientX >= rect.left && e.clientX <= rect.right && e.clientY >= rect.top && e.clientY <= rect.bottom;
                    if (!inDialog) {
                        dialog.close();
                        track('modal_dismissed', null, { method: 'backdrop' });
                    }
                });

                var autoModalTriggered = false;
                var triggerAutoModal = function (trigger) {
                    if (autoModalTriggered || dialog.open) return;
                    autoModalTriggered = true;
                    if (!isPreview) {
                        try { sessionStorage.setItem(storageKey, '1'); } catch (e) {}
                    }
                    openModal(trigger);
                };

                var alreadyShown = false;
                if (!isPreview) {
                    try {
                        alreadyShown = Boolean(sessionStorage.getItem(storageKey));
                    } catch (e) {}
                }

                if (!alreadyShown) {
                    setTimeout(function () {
                        triggerAutoModal('auto');
                    }, delayMs);

                    document.addEventListener('mouseleave', function (e) {
                        if (e.clientY <= 0) {
                            triggerAutoModal('exit_intent');
                        }
                    });
                }
            }

            if (ctaLink) {
                ctaLink.addEventListener('click', function () {
                    track('cta_click', null, { placement: 'modal', booking_url: ctaLink.href });
                });
            }
            if (emailLink) {
                emailLink.addEventListener('click', function () {
                    track('email_click', null, { placement: 'modal' });
                });
            }
            if (detailsEl) {
                detailsEl.addEventListener('toggle', function () {
                    if (detailsEl.open) {
                        track('expand_text', null, null);
                    }
                });
            }

            if (!isPreview) {
                var firedScroll = {};
                var checkScroll = function () {
                    var doc = document.documentElement;
                    var scrollable = Math.max(1, doc.scrollHeight - window.innerHeight);
                    var pct = Math.min(100, Math.round((window.scrollY / scrollable) * 100));
                    [25, 50, 75, 100].forEach(function (milestone) {
                        if (pct >= milestone && !firedScroll[milestone]) {
                            firedScroll[milestone] = true;
                            track('scroll', milestone, null);
                        }
                    });
                };
                window.addEventListener('scroll', checkScroll, { passive: true });

                var copyTracked = false;
                document.addEventListener('copy', function () {
                    if (!copyTracked) {
                        copyTracked = true;
                        track('copy_text', null, null);
                    }
                });
                window.addEventListener('beforeprint', function () {
                    track('print_save', null, { method: 'print' });
                });
                document.addEventListener('keydown', function (e) {
                    if ((e.ctrlKey || e.metaKey) && String(e.key || '').toLowerCase() === 's') {
                        track('print_save', null, { method: 'save_shortcut' });
                    }
                });

                var visibleStart = document.visibilityState === 'hidden' ? null : Date.now();
                var accumulatedMs = 0;
                var lastReportedSec = 0;
                var flushDwell = function () {
                    if (visibleStart !== null) {
                        accumulatedMs += Math.max(0, Date.now() - visibleStart);
                        visibleStart = null;
                    }
                    var totalSec = Math.round(accumulatedMs / 1000);
                    if (totalSec > lastReportedSec && totalSec >= 2) {
                        lastReportedSec = totalSec;
                        track('dwell', totalSec, null);
                    }
                };
                document.addEventListener('visibilitychange', function () {
                    if (document.visibilityState === 'hidden') {
                        flushDwell();
                    } else {
                        visibleStart = Date.now();
                    }
                });
                window.addEventListener('pagehide', flushDwell);
            }
        })();
    </script>
</body>
</html>
