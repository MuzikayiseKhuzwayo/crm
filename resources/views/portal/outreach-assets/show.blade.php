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
            --border: oklch(28% 0.016 250);
            --text: oklch(95% 0.008 250);
            --muted: oklch(68% 0.012 250);
            --accent: oklch(72% 0.14 185);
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
            height: 36px;
            padding: 0 16px;
            border-radius: 8px;
            border: 1px solid var(--accent);
            color: var(--accent);
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
        }
        .btn-solid {
            background: var(--accent);
            color: oklch(14% 0.015 250);
        }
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
        .footer {
            margin-top: 24px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
            font-size: 13px;
            color: var(--muted);
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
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
                @if(!empty($imageUrl))
                    <a class="btn" href="{{ $imageUrl }}" download="{{ ($asset->slug ?: 'asset').'.png' }}">Download PNG</a>
                @endif
                <a class="btn btn-solid" href="{{ $asset->pdfUrl() }}">Download PDF</a>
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

        <footer class="footer">
            <span>Prepared by Techfusion Automata (Pty) Ltd</span>
            <span>Direct reply: <a href="mailto:muzikhuzwayo@techfusion-ventures.xyz" style="color: var(--accent);">muzikhuzwayo@techfusion-ventures.xyz</a></span>
        </footer>
    </main>
</body>
</html>
