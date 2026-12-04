<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $asset->title }} — Techfusion Automata</title>
    <style>
        :root {
            color-scheme: light dark;
            --bg: light-dark(oklch(98.5% 0.004 240), oklch(15% 0.012 240));
            --surface: light-dark(oklch(100% 0 0), oklch(19% 0.014 240));
            --border: light-dark(oklch(89% 0.008 240), oklch(30% 0.016 240));
            --text: light-dark(oklch(20% 0.015 240), oklch(94% 0.008 240));
            --muted: light-dark(oklch(46% 0.015 240), oklch(70% 0.012 240));
            --accent: light-dark(oklch(55% 0.14 190), oklch(72% 0.14 190));
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 32px 16px 64px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.6;
        }
        .shell {
            max-width: 780px;
            margin: 0 auto;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 36px 40px;
        }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
            padding-bottom: 20px;
            margin-bottom: 24px;
            border-bottom: 1px solid var(--border);
        }
        .brand {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: var(--accent);
        }
        .meta {
            font-size: 13px;
            color: var(--muted);
            margin-top: 4px;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            height: 36px;
            padding: 0 16px;
            border-radius: 8px;
            border: 1px solid var(--accent);
            color: var(--accent);
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
        }
        h1 { font-size: 26px; line-height: 1.25; margin: 0 0 14px; }
        h2 { font-size: 17px; margin: 28px 0 10px; }
        p { margin: 0 0 14px; }
        ul, ol { margin: 0 0 16px; padding-left: 22px; }
        li { margin-bottom: 8px; }
        .guarantee {
            margin: 24px 0;
            padding: 16px 18px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: var(--bg);
            font-size: 14px;
        }
        .footer {
            margin-top: 32px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
            font-size: 13px;
            color: var(--muted);
        }
    </style>
</head>
<body>
    <main class="shell">
        <header class="topbar">
            <div>
                <div class="brand">Techfusion Automata &middot; Executive Briefing</div>
                <div class="meta">{{ str_replace('_', ' ', ucfirst($asset->campaign_track)) }} &middot; {{ str_replace('_', ' ', $asset->phase_key) }}</div>
            </div>
            <a class="btn" href="{{ $asset->pdfUrl() }}">Download PDF</a>
        </header>

        @if(!empty($asset->rendered_html))
            {!! $asset->rendered_html !!}
        @else
            <h1>{{ $content['headline'] ?? $asset->title }}</h1>
            <p>{{ $content['executive_summary'] ?? '' }}</p>
        @endif

        <footer class="footer">
            Prepared by Techfusion Automata (Pty) Ltd &middot; Questions: <a href="mailto:muzikhuzwayo@techfusion-ventures.xyz" style="color: inherit;">muzikhuzwayo@techfusion-ventures.xyz</a>
        </footer>
    </main>
</body>
</html>
