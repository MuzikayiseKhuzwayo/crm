<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $identity->name }} — Verified Channel Reputation</title>
    <style>
        :root {
            color-scheme: light dark;
            --bg: light-dark(oklch(0.985 0.004 250), oklch(0.16 0.01 250));
            --surface: light-dark(oklch(1 0 0), oklch(0.21 0.012 250));
            --border: light-dark(oklch(0.89 0.008 250), oklch(0.32 0.015 250));
            --text: light-dark(oklch(0.2 0.015 250), oklch(0.95 0.008 250));
            --muted: light-dark(oklch(0.48 0.015 250), oklch(0.72 0.012 250));
            --accent: light-dark(oklch(0.52 0.16 250), oklch(0.7 0.14 250));
            --ok: light-dark(oklch(0.48 0.15 150), oklch(0.72 0.15 150));
            --warn: light-dark(oklch(0.55 0.16 75), oklch(0.78 0.14 75));
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 2rem 1rem;
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
        }
        .card {
            max-width: 680px;
            margin: 0 auto;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 1.5rem;
        }
        .header {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid var(--border);
        }
        .score {
            font-size: 1.75rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            color: var(--ok);
        }
        .pill {
            display: inline-block;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            padding: 0.2rem 0.55rem;
            border-radius: 999px;
            border: 1px solid var(--border);
            color: var(--text);
        }
        .section { margin-top: 1.25rem; }
        .section h2 { font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); margin: 0 0 0.5rem; }
        .row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.5rem 0;
            border-bottom: 1px solid var(--border);
            font-size: 0.9rem;
        }
        .row:last-child { border-bottom: 0; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.8rem; color: var(--muted); word-break: break-all; }
        .footer {
            margin-top: 1.25rem;
            padding-top: 1rem;
            border-top: 1px solid var(--border);
            font-size: 0.8rem;
            color: var(--muted);
        }
        a { color: var(--accent); text-decoration: none; }
        a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <main class="card">
        <div class="header">
            <div>
                <h1 style="margin:0;font-size:1.35rem;">{{ $identity->name }}</h1>
                <div class="mono" style="margin-top:0.25rem;">{{ $identity->slug }} · {{ strtoupper($identity->reputation_tier) }}</div>
            </div>
            <div style="text-align:right;">
                <div class="score">{{ $manifest['payload']['identity']['composite_score'] }}/100</div>
                <span class="pill">{{ $manifest['payload']['identity']['status'] }}</span>
            </div>
        </div>

        <section class="section">
            <h2>Verified Email Domains ({{ count($manifest['payload']['verified_domains']) }})</h2>
            @forelse($manifest['payload']['verified_domains'] as $d)
                <div class="row">
                    <span class="mono" style="color:var(--text);">{{ $d['domain'] }}</span>
                    <span class="mono">SPF: {{ $d['spf'] }} · DKIM: {{ $d['dkim'] }} · DMARC: {{ $d['dmarc'] }} · {{ $d['score'] }}/100</span>
                </div>
            @empty
                <p style="color:var(--muted);font-size:0.875rem;">No public domains listed.</p>
            @endforelse
        </section>

        <section class="section">
            <h2>Active Social Channels ({{ count($manifest['payload']['active_channels']) }})</h2>
            @forelse($manifest['payload']['active_channels'] as $c)
                <div class="row">
                    <span><strong>{{ strtoupper($c['platform']) }}</strong> <span class="mono">{{ $c['handle'] }}</span></span>
                    <span class="pill">{{ $c['status'] }} · {{ $c['score'] }}/100</span>
                </div>
            @empty
                <p style="color:var(--muted);font-size:0.875rem;">No active social channels listed.</p>
            @endforelse
        </section>

        <div class="footer">
            <div>Signed ({{ $manifest['signature']['algorithm'] }}): <span class="mono">{{ $manifest['signature']['value'] }}</span></div>
            <div style="margin-top:0.35rem;">Issued {{ $manifest['payload']['issued_at'] }} · <a href="{{ $jsonUrl }}">View Signed JSON Manifest</a></div>
        </div>
    </main>
</body>
</html>
