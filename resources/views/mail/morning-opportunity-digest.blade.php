@extends('laravel-crm::mail.layouts.alchemy', [
    'title' => 'Morning Opportunity Digest',
    'badge' => 'MORNING OPPORTUNITIES',
    'meta' => $localDateLabel.' · '.$timezone,
    'preheader' => $totalCount.' high-signal opportunities are ready for outreach this morning.',
    'brandKit' => $brandKit ?? [],
])

@section('content')
@php
    $primaryColor = (string) (($brandKit ?? [])['primary_color'] ?? '#0f172a');
    $accentColor = (string) (($brandKit ?? [])['accent_color'] ?? '#ff6b1a');
@endphp

<h1 style="margin:0 0 8px 0;font-size:20px;font-weight:700;color:#0f172a;letter-spacing:-0.02em;">
    Good morning, {{ $recipientName }}
</h1>
<p style="margin:0 0 20px 0;font-size:14px;color:#475569;">
    Your morning opportunity radar is ready for <strong style="color:#0f172a;">{{ $localDateLabel }}</strong>.
    We surfaced <strong class="tabular" style="color:#0f172a;">{{ $totalCount }}</strong> actionable
    {{ $totalCount === 1 ? 'opportunity' : 'opportunities' }} ranked by buying intent.
</p>

{{-- Executive KPI Strip --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:16px;">
    <tr>
        <td class="kpi-cell" width="33.33%" style="padding-right:6px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                <tr>
                    <td style="padding:12px 14px;">
                        <div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#475569;">Ready Queue</div>
                        <div class="tabular" style="font-size:22px;font-weight:700;color:#0f172a;margin-top:4px;">{{ $totalCount }}</div>
                    </td>
                </tr>
            </table>
        </td>
        <td class="kpi-cell" width="33.33%" style="padding:0 3px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;">
                <tr>
                    <td style="padding:12px 14px;">
                        <div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#166534;">High Intent (80+)</div>
                        <div class="tabular" style="font-size:22px;font-weight:700;color:#14532d;margin-top:4px;">{{ $highIntentCount }}</div>
                    </td>
                </tr>
            </table>
        </td>
        <td class="kpi-cell" width="33.33%" style="padding-left:6px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f0fdfa;border:1px solid #99f6e4;border-radius:8px;">
                <tr>
                    <td style="padding:12px 14px;">
                        <div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#115e59;">New (24h)</div>
                        <div class="tabular" style="font-size:22px;font-weight:700;color:#134e4a;margin-top:4px;">{{ $fresh24hCount }}</div>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

{{-- Channel Breakdown Pills --}}
@if (! empty($platformBreakdown))
<div style="margin-bottom:20px;">
    @foreach ($platformBreakdown as $platform => $count)
    <span style="display:inline-block;padding:4px 10px;margin:0 6px 6px 0;border-radius:9999px;background-color:#f1f5f9;border:1px solid #cbd5e1;font-size:11px;font-weight:600;color:#1e293b;">
        {{ ucfirst($platform) }} &middot; <span class="tabular">{{ $count }}</span>
    </span>
    @endforeach
</div>
@endif

{{-- Ranked Opportunities List --}}
<div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.08em;color:#475569;padding-bottom:8px;border-bottom:1px solid #e2e8f0;margin-bottom:12px;">
    Top Ranked Opportunities
</div>

@foreach ($opportunities as $opp)
@php
    $score = (int) $opp->intent_score;
    $scoreStyle = $score >= 80
        ? 'background-color:#f0fdf4;color:#166534;border:1px solid #bbf7d0;'
        : ($score >= 65
            ? 'background-color:#fffbeb;color:#92400e;border:1px solid #fde68a;'
            : 'background-color:#f1f5f9;color:#334155;border:1px solid #cbd5e1;');
    $authorDisplay = trim((string) ($opp->author_name ?: $opp->author_handle ?: 'Prospect'));
    $snippetPreview = \Illuminate\Support\Str::limit(trim((string) $opp->snippet), 220);
    $draftPreview = ! empty($opp->ai_draft) ? \Illuminate\Support\Str::limit(trim((string) $opp->ai_draft), 150) : null;
@endphp
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:12px;border:1px solid #e2e8f0;border-radius:8px;background-color:#ffffff;">
    <tr>
        <td style="padding:14px 16px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr>
                    <td style="text-align:left;vertical-align:middle;">
                        <span style="display:inline-block;padding:2px 8px;border-radius:9999px;font-size:10px;font-weight:700;letter-spacing:0.06em;text-transform:uppercase;background-color:#0f172a;color:#ffffff;">
                            {{ strtoupper((string) ($opp->platform ?: 'social')) }}
                        </span>
                        @if (! empty($opp->matched_keyword))
                        <span style="display:inline-block;padding:2px 8px;border-radius:9999px;font-size:10px;font-weight:600;background-color:#f1f5f9;color:#334155;margin-left:4px;">
                            {{ $opp->matched_keyword }}
                        </span>
                        @endif
                    </td>
                    <td style="text-align:right;vertical-align:middle;white-space:nowrap;">
                        <span class="tabular" style="display:inline-block;padding:2px 9px;border-radius:9999px;font-size:11px;font-weight:700;{{ $scoreStyle }}">
                            Intent {{ $score }}/100
                        </span>
                    </td>
                </tr>
            </table>

            <div style="font-size:14px;font-weight:700;color:#0f172a;margin-top:8px;">
                {{ $opp->title ?: $authorDisplay }}
            </div>
            @if ($opp->title)
            <div style="font-size:12px;color:#475569;margin-top:2px;">
                {{ $authorDisplay }}@if (! empty($opp->author_handle)) ({{ $opp->author_handle }})@endif
            </div>
            @endif

            <div style="margin-top:8px;padding:8px 12px;background-color:#f8fafc;border-left:3px solid {{ $accentColor }};border-radius:0 6px 6px 0;font-size:13px;color:#334155;line-height:1.5;">
                {{ $snippetPreview }}
            </div>

            @if ($draftPreview)
            <div style="margin-top:8px;padding:8px 12px;background-color:#f0fdfa;border:1px solid #ccfbf1;border-radius:6px;font-size:12px;color:#115e59;line-height:1.5;">
                <strong>Draft ready:</strong> {{ $draftPreview }}
            </div>
            @endif

            <div style="margin-top:10px;">
                @if (! empty($opp->source_url))
                <a href="{{ $opp->source_url }}" style="font-size:12px;font-weight:600;color:#0f766e;text-decoration:none;margin-right:14px;">
                    View source post &nearr;
                </a>
                @endif
                <a href="{{ $opportunitiesUrl }}" style="font-size:12px;font-weight:600;color:#0f172a;text-decoration:none;">
                    Engage in Alchemy &rarr;
                </a>
            </div>
        </td>
    </tr>
</table>
@endforeach

@if ($overflowCount > 0)
<p style="margin:0 0 20px 0;padding:10px 14px;background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;color:#475569;">
    + <strong class="tabular" style="color:#0f172a;">{{ $overflowCount }}</strong> more {{ $overflowCount === 1 ? 'opportunity' : 'opportunities' }} waiting in your Opportunities Hub.
</p>
@endif

{{-- Primary CTA --}}
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:22px;">
    <tr>
        <td align="center" style="border-radius:8px;background-color:{{ $primaryColor }};">
            <a href="{{ $opportunitiesUrl }}" style="display:inline-block;padding:11px 20px;font-size:13px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:8px;">
                Open Opportunities Hub
            </a>
        </td>
    </tr>
</table>
@endsection
