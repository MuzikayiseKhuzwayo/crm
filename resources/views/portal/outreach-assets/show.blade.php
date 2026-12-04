@php
    $bookingUrl = config(
        'laravel-crm.outreach_assets.booking_url',
        'https://calendly.com/muzikhuzwayo-techfusion-ventures/30min'
    );
    $engineKey = strtolower((string) ($asset->engine ?? 'general'));
    $logoDataUri = (string) ($logoDataUri ?? '');

    $isP0 = $asset->phase_number <= 1 || $asset->campaign_track === \VentureDrake\LaravelCrm\Models\OutreachAsset::TRACK_PRE_MEETING_WARMUP;
    $dateLabel = strtoupper(($asset->generated_at ?? now())->format('M Y'));
    $pillText = $asset->campaign_track === \VentureDrake\LaravelCrm\Models\OutreachAsset::TRACK_PRE_MEETING_WARMUP
        ? 'PRE-MEETING · '.strtoupper(str_replace('pre_meeting_', '', $asset->phase_key)).' · '.$dateLabel
        : 'STEP '.max(1, (int) $asset->phase_number).'/7 · '.($isP0 ? 'P0 DIAGNOSTIC' : 'VALUE ASSET').' · '.$dateLabel;

    $companyName = is_array($asset->context_snapshot ?? null)
        ? trim((string) ($asset->context_snapshot['company'] ?? ''))
        : '';
    $eyebrow = 'BESPOKE DIAGNOSTIC BRIEFING'.($companyName !== '' ? ' · PREPARED FOR '.strtoupper($companyName) : '');
    $heroTitle = (string) ($content['headline'] ?? $asset->title);
    $heroIntro = (string) ($content['executive_summary'] ?? '');

    $modalCopy = match ($engineKey) {
        'property' => [
            'eyebrow' => 'Before you spend another euro on Meta ads',
            'hook' => 'Stop buying more Meta clicks — and don\'t hire another advisor.',
            'body' => 'Most cross-border agencies pour budget into new campaigns while 60–95% of paid buyers quietly book with whichever competitor replies first on WhatsApp. Take 15 minutes on a live screen share — no slide deck, no generic pitch. We\'ll inspect your exact enquiry path live, hand you the 10-minute fix order your team can run today, and show how sub-60s multi-language triage plugs into your existing CRM.',
            'cta' => 'Pick a 15-Min Walkthrough Slot',
            'reassurance' => 'Zero pitch deck · Keep the architecture notes either way · Written performance guarantee if we build',
        ],
        'dental' => [
            'eyebrow' => 'Before you spend another dollar on patient ads',
            'hook' => 'Don\'t buy more patient ads — and don\'t replace your practice software.',
            'body' => '97.5% of paid-ad dental clinics miss the 15-minute response window while patients scroll to the next clinic. Take 15 minutes with us live — no slide deck. We\'ll test your after-hours enquiry path on screen, hand you the recovery playbook, and show how our sub-60s AI coordinator adds at least +10% booked consultations in 30 days (backed by a written 100% money-back guarantee).',
            'cta' => 'Pick a 15-Min Walkthrough Slot',
            'reassurance' => 'Zero front-desk disruption · Keep the fix sheet either way · +10% in 30 days written guarantee',
        ],
        default => [
            'eyebrow' => 'Before you build another funnel',
            'hook' => 'Don\'t build another funnel — and don\'t hire us yet.',
            'body' => 'Most operators spend months chasing new traffic while verifiable leaks in DNS, tracking, and follow-up quietly drain warm buyers every day. Take 15 minutes on a live screen share — no pitch deck. We\'ll verify your top 2 live leaks in real time, hand you the exact fix order, and show how our 90-day systems build is backed by a written 2× baseline money-back guarantee.',
            'cta' => 'Pick a 15-Min Walkthrough Slot',
            'reassurance' => 'Zero pitch deck · Keep the fix order either way · Written 90-day 2× baseline guarantee',
        ],
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $ogTitle ?? ($asset->title.' — Techfusion Automata') }}</title>
    <meta name="description" content="{{ $ogDescription ?? 'Bespoke diagnostic briefing prepared by Techfusion Automata.' }}">
    <link rel="canonical" href="{{ $canonicalUrl ?? $asset->publicUrl() }}">

    {{-- Browser tab logo / favicon --}}
    @php($faviconHref = $brandLogoUrl ?? '/p/assets/brand-logo.png')
    <link rel="icon" type="image/png" href="{{ $faviconHref }}">
    <link rel="shortcut icon" type="image/png" href="{{ $faviconHref }}">
    <link rel="apple-touch-icon" href="{{ $faviconHref }}">
    <meta name="theme-color" content="#0a0b0e">

    {{-- Open Graph (Facebook, Instagram, LinkedIn, WhatsApp) --}}
    <meta property="og:type" content="article">
    <meta property="og:site_name" content="Techfusion Automata">
    <meta property="og:url" content="{{ $canonicalUrl ?? $asset->publicUrl() }}">
    <meta property="og:title" content="{{ $ogTitle ?? ($asset->title.' — Techfusion Automata') }}">
    <meta property="og:description" content="{{ $ogDescription ?? 'Bespoke diagnostic briefing prepared by Techfusion Automata.' }}">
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
    <meta name="twitter:title" content="{{ $ogTitle ?? ($asset->title.' — Techfusion Automata') }}">
    <meta name="twitter:description" content="{{ $ogDescription ?? 'Bespoke diagnostic briefing prepared by Techfusion Automata.' }}">
    @if(!empty($ogImageUrl))
        <meta name="twitter:image" content="{{ $ogImageUrl }}">
        <meta name="twitter:image:alt" content="{{ $asset->title }}">
    @endif
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            background: #0a0b0e;
            color: #e4e4e7;
            font-family: 'Segoe UI', Inter, -apple-system, BlinkMacSystemFont, sans-serif;
            -webkit-font-smoothing: antialiased;
            font-variant-numeric: tabular-nums;
            min-height: 100vh;
        }
        body {
            background-color: #0a0b0e;
            background-image:
                radial-gradient(ellipse 70% 35% at 88% 0%, rgba(228, 228, 231, 0.075), transparent 65%),
                linear-gradient(rgba(255, 255, 255, 0.028) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255, 255, 255, 0.028) 1px, transparent 1px);
            background-size: 100% 100%, 36px 36px, 36px 36px;
            padding: 36px 20px 56px;
        }
        .canvas {
            max-width: 1080px;
            margin: 0 auto;
        }

        /* Exact render_asset_image.py Brand Bar */
        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            padding-bottom: 22px;
            border-bottom: 1px solid #222630;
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
            filter: drop-shadow(0 0 8px rgba(228, 228, 231, 0.18));
        }
        .brand-name {
            font-size: 15px;
            font-weight: 700;
            letter-spacing: 0.16em;
            color: #f4f4f5;
            text-transform: uppercase;
            line-height: 1.2;
        }
        .brand-sub {
            font-size: 11px;
            letter-spacing: 0.14em;
            color: #71717a;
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
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: #d4d4d8;
            background: rgba(228, 228, 231, 0.06);
            border: 1px solid #323746;
            padding: 7px 13px;
            border-radius: 6px;
            white-space: nowrap;
        }
        .top-pill.p0 {
            color: #fca5a5;
            background: rgba(239, 68, 68, 0.08);
            border-color: rgba(239, 68, 68, 0.35);
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 34px;
            padding: 0 14px;
            border-radius: 6px;
            border: 1px solid #323746;
            background: rgba(228, 228, 231, 0.04);
            color: #e4e4e7;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn:hover { border-color: #f4f4f5; color: #ffffff; }
        .btn:focus-visible, .modal-close:focus-visible {
            outline: 2px solid #f4f4f5;
            outline-offset: 2px;
        }
        .btn-solid {
            background: #f4f4f5;
            border-color: #f4f4f5;
            color: #0a0b0e;
        }
        .btn-solid:hover { background: #ffffff; color: #0a0b0e; }

        /* Hero Header */
        .hero { margin-bottom: 24px; }
        .eyebrow {
            font-size: 11.5px;
            font-weight: 600;
            letter-spacing: 0.16em;
            text-transform: uppercase;
            color: #a1a1aa;
            margin-bottom: 10px;
        }
        .hero-title {
            font-size: 30px;
            font-weight: 700;
            line-height: 1.2;
            letter-spacing: -0.02em;
            color: #ffffff;
            margin-bottom: 12px;
        }
        .hero-intro {
            font-size: 15px;
            line-height: 1.58;
            color: #b4b8c2;
        }

        /* Section Cards (Exact render_asset_image.py) */
        .sections {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }
        .sec-card {
            background: rgba(17, 19, 24, 0.92);
            border: 1px solid #232732;
            border-radius: 10px;
            padding: 20px 24px;
        }
        .sec-head {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
            padding-bottom: 11px;
            border-bottom: 1px solid #1d2029;
        }
        .sec-badge {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 11.5px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 4px 9px;
            border-radius: 5px;
            background: #1e222b;
            color: #e4e4e7;
            border: 1px solid #323746;
            flex-shrink: 0;
        }
        .sec-badge.p0 {
            background: rgba(239, 68, 68, 0.12);
            color: #fca5a5;
            border-color: rgba(239, 68, 68, 0.35);
        }
        .sec-title {
            font-size: 17.5px;
            font-weight: 600;
            color: #f4f4f5;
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
            color: #a1a1aa;
        }
        .bul-row {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            font-size: 14.5px;
            line-height: 1.52;
            color: #e4e4e7;
        }
        .bul-mark {
            color: #a1a1aa;
            font-weight: 700;
            font-size: 16px;
            line-height: 1.35;
            flex-shrink: 0;
            width: 14px;
            text-align: center;
        }
        .chk-text strong { color: #ffffff; font-weight: 600; }
        .quote-box {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid #232732;
            border-left: 3px solid #d4d4d8;
            border-radius: 6px;
            padding: 12px 16px;
            font-size: 14px;
            font-style: italic;
            line-height: 1.55;
            color: #d4d4d8;
        }
        code {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 12.4px;
            color: #e4e4e7;
            background: #171a21;
            border: 1px solid #2b303c;
            padding: 1px 6px;
            border-radius: 4px;
        }
        .visual-frame {
            border-radius: 10px;
            overflow: hidden;
            border: 1px solid #232732;
            background: #0a0b0e;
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
            border: 1px solid #232732;
            border-radius: 10px;
            background: #ffffff;
        }
        details.text-companion {
            margin-top: 18px;
            border: 1px solid #232732;
            border-radius: 10px;
            padding: 14px 18px;
            background: rgba(17, 19, 24, 0.92);
        }
        details.text-companion summary {
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            color: #a1a1aa;
        }

        /* Conversion Booking Modal (Exact Obsidian/Silver/Crimson Theme) */
        dialog.booking-modal {
            width: min(540px, calc(100vw - 32px));
            padding: 0;
            border: 1px solid #323746;
            border-radius: 12px;
            background: #111318;
            color: #e4e4e7;
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.72);
            margin: auto;
        }
        dialog.booking-modal::backdrop {
            background: rgba(5, 6, 10, 0.78);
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
            border: 1px solid #323746;
            background: transparent;
            color: #a1a1aa;
            font-size: 18px;
            line-height: 1;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .modal-close:hover { color: #ffffff; border-color: #f4f4f5; }
        .modal-eyebrow {
            font-family: 'Cascadia Code', Consolas, monospace;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: #fca5a5;
            margin-bottom: 10px;
        }
        .modal-hook {
            font-size: 22px;
            font-weight: 700;
            line-height: 1.24;
            color: #ffffff;
            margin: 0 0 12px;
            padding-right: 28px;
        }
        .modal-body {
            font-size: 14.5px;
            line-height: 1.58;
            color: #b4b8c2;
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
            color: #a1a1aa;
            text-align: center;
        }
        .modal-footer {
            margin-top: 20px;
            padding-top: 14px;
            border-top: 1px solid #222630;
            font-size: 12px;
            color: #71717a;
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        .modal-footer a {
            color: #e4e4e7;
            text-decoration: none;
        }
        .modal-footer a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <main class="canvas">
        @if(!empty($imageUrl))
            <div class="topbar" style="padding-bottom: 14px; margin-bottom: 16px; justify-content: flex-end;">
                <div class="topbar-right">
                    <button type="button" class="btn btn-solid" id="open-booking-modal">Book 30-Min Walkthrough</button>
                    <a class="btn" href="{{ $imageUrl }}" download="{{ ($asset->slug ?: 'asset').'.png' }}">Download PNG</a>
                </div>
            </div>
            <div class="visual-frame">
                <img src="{{ $imageUrl }}" alt="{{ $asset->title }}" loading="eager">
            </div>
            @if(!empty($asset->rendered_html))
                <details class="text-companion">
                    <summary>View copy-paste text version</summary>
                    <div style="margin-top: 14px;">{!! $asset->rendered_html !!}</div>
                </details>
            @endif
        @elseif(!empty($hasPdfFile))
            <div class="topbar" style="padding-bottom: 14px; margin-bottom: 16px;">
                <div class="brand-lockup">
                    @if($logoDataUri !== '')
                        <img src="{{ $logoDataUri }}" alt="Techfusion Automata" class="brand-logo" />
                    @endif
                    <div>
                        <div class="brand-name">{{ $asset->title }}</div>
                        <div class="brand-sub">Techfusion Automata &middot; Executive Assessment PDF</div>
                    </div>
                </div>
                <div class="topbar-right">
                    <button type="button" class="btn btn-solid" id="open-booking-modal">Book 30-Min Walkthrough</button>
                    <a class="btn" href="{{ $asset->pdfUrl() }}">Download PDF</a>
                </div>
            </div>
            <iframe class="pdf-frame" src="{{ $asset->pdfUrl() }}#view=FitH" title="{{ $asset->title }}"></iframe>
        @else
            <header class="topbar">
                <div class="brand-lockup">
                    @if($logoDataUri !== '')
                        <img src="{{ $logoDataUri }}" alt="Techfusion Automata" class="brand-logo" />
                    @endif
                    <div>
                        <div class="brand-name">Techfusion Automata</div>
                        <div class="brand-sub">AI Systems &amp; Automation Architecture</div>
                    </div>
                </div>
                <div class="topbar-right">
                    <span class="top-pill {{ $isP0 ? 'p0' : '' }}">{{ $pillText }}</span>
                    <button type="button" class="btn btn-solid" id="open-booking-modal">Book 30-Min Walkthrough</button>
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

            <a class="btn btn-solid modal-cta" href="{{ $bookingUrl }}" target="_blank" rel="noopener noreferrer">
                {{ $modalCopy['cta'] }} &rarr;
            </a>
            <div class="modal-reassurance">{{ $modalCopy['reassurance'] }}</div>

            <div class="modal-footer">
                <span>techfusion-ventures.xyz &middot; Techfusion Automata (Pty) Ltd</span>
                <span><a href="mailto:muzikhuzwayo@techfusion-ventures.xyz">muzikhuzwayo@techfusion-ventures.xyz</a></span>
            </div>
        </div>
    </dialog>

    <script>
        (function () {
            var dialog = document.getElementById('tf-booking-modal');
            var openBtn = document.getElementById('open-booking-modal');
            var closeBtn = document.getElementById('close-booking-modal');
            if (!dialog || typeof dialog.showModal !== 'function') return;

            var storageKey = 'tf_booking_modal_shown_{{ $asset->external_id }}';
            var openModal = function () {
                if (!dialog.open) {
                    dialog.showModal();
                }
            };

            if (openBtn) {
                openBtn.addEventListener('click', openModal);
            }
            if (closeBtn) {
                closeBtn.addEventListener('click', function () {
                    dialog.close();
                });
            }
            dialog.addEventListener('click', function (e) {
                var rect = dialog.getBoundingClientRect();
                var inDialog = e.clientX >= rect.left && e.clientX <= rect.right && e.clientY >= rect.top && e.clientY <= rect.bottom;
                if (!inDialog) {
                    dialog.close();
                }
            });

            if (!sessionStorage.getItem(storageKey)) {
                setTimeout(function () {
                    sessionStorage.setItem(storageKey, '1');
                    openModal();
                }, 10000);
            }
        })();
    </script>
</body>
</html>
