@php
    $bookingUrl = config(
        'laravel-crm.outreach_assets.booking_url',
        'https://calendly.com/khuzwayomuzikayise/automated-growth-systems-consultation-30-minutes'
    );
    $engineKey = strtolower((string) ($asset->engine ?? 'general'));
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
    <title>{{ $asset->title }} — Techfusion Automata</title>
    <style>
        :root {
            color-scheme: dark;
            --bg: oklch(13% 0.012 250);
            --surface: oklch(17% 0.014 250);
            --surface-elevated: oklch(20% 0.016 250);
            --border: oklch(28% 0.016 250);
            --text: oklch(95% 0.008 250);
            --muted: oklch(70% 0.012 250);
            --accent: oklch(72% 0.14 185);
            --accent-ink: oklch(14% 0.015 250);
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 24px 16px 56px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.6;
        }
        .shell {
            max-width: 960px;
            margin: 0 auto;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 24px 28px;
        }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
            padding-bottom: 18px;
            margin-bottom: 22px;
            border-bottom: 1px solid var(--border);
        }
        .brand {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--accent);
        }
        .title {
            font-size: 19px;
            font-weight: 600;
            margin: 4px 0 0;
        }
        .actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 36px;
            padding: 0 16px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: transparent;
            color: var(--text);
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn:hover { border-color: var(--accent); color: var(--accent); }
        .btn:focus-visible, .modal-close:focus-visible {
            outline: 2px solid var(--accent);
            outline-offset: 2px;
        }
        .btn-solid {
            background: var(--accent);
            border-color: var(--accent);
            color: var(--accent-ink);
        }
        .btn-solid:hover { opacity: 0.92; color: var(--accent-ink); }
        .visual-frame {
            border-radius: 10px;
            overflow: hidden;
            border: 1px solid var(--border);
            background: oklch(10% 0.01 250);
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
            margin-top: 20px;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 14px 18px;
            background: var(--bg);
        }
        details.text-companion summary {
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            color: var(--muted);
        }
        h1 { font-size: 24px; line-height: 1.25; margin: 0 0 14px; }
        h2 { font-size: 17px; margin: 24px 0 10px; }
        p { margin: 0 0 14px; }
        ul, ol { margin: 0 0 16px; padding-left: 22px; }
        li { margin-bottom: 8px; }

        /* Conversion Booking Modal (<dialog> native APG keyboard/Escape/backdrop) */
        dialog.booking-modal {
            width: min(540px, calc(100vw - 32px));
            padding: 0;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: var(--surface-elevated);
            color: var(--text);
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.55);
        }
        dialog.booking-modal::backdrop {
            background: rgba(5, 8, 15, 0.72);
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
            border-radius: 8px;
            border: 1px solid var(--border);
            background: transparent;
            color: var(--muted);
            font-size: 18px;
            line-height: 1;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .modal-close:hover { color: var(--text); border-color: var(--accent); }
        .modal-eyebrow {
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.09em;
            text-transform: uppercase;
            color: var(--accent);
            margin-bottom: 10px;
        }
        .modal-hook {
            font-size: 23px;
            font-weight: 700;
            line-height: 1.22;
            margin: 0 0 12px;
            padding-right: 28px;
        }
        .modal-body {
            font-size: 14.5px;
            color: var(--muted);
            margin: 0 0 22px;
        }
        .modal-cta {
            width: 100%;
            height: 44px;
            font-size: 15px;
            border-radius: 10px;
        }
        .modal-reassurance {
            margin-top: 12px;
            font-size: 12.5px;
            color: var(--muted);
            text-align: center;
        }
        .modal-footer {
            margin-top: 20px;
            padding-top: 14px;
            border-top: 1px solid var(--border);
            font-size: 12.5px;
            color: var(--muted);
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
    <main class="shell">
        <header class="topbar">
            <div>
                <div class="brand">Techfusion Automata &middot; Executive Briefing</div>
                <div class="title">{{ $asset->title }}</div>
            </div>
            <div class="actions">
                <button type="button" class="btn btn-solid" id="open-booking-modal">Book Live Walkthrough</button>
                @if(!empty($imageUrl))
                    <a class="btn" href="{{ $imageUrl }}" download="{{ ($asset->slug ?: 'asset').'.png' }}">Download PNG</a>
                @endif
                <a class="btn" href="{{ $asset->pdfUrl() }}">Download PDF</a>
            </div>
        </header>

        @if(!empty($imageUrl))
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
            <iframe class="pdf-frame" src="{{ $asset->pdfUrl() }}#view=FitH" title="{{ $asset->title }}"></iframe>
        @elseif(!empty($asset->rendered_html))
            {!! $asset->rendered_html !!}
        @else
            <h1>{{ $content['headline'] ?? $asset->title }}</h1>
            <p>{{ $content['executive_summary'] ?? '' }}</p>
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
                <span>Prepared by Techfusion Automata (Pty) Ltd</span>
                <span>Direct reply: <a href="mailto:muzikhuzwayo@techfusion-ventures.xyz">muzikhuzwayo@techfusion-ventures.xyz</a></span>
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
