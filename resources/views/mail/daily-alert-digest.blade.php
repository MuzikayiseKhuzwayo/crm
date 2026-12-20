@extends('laravel-crm::mail.layouts.alchemy', [
    'title' => 'Daily Alerts Digest',
    'badge' => 'DAILY ALERTS',
    'meta' => $localDateLabel.' · '.$timezone,
    'preheader' => $totalAlertCount.' aggregated workspace alerts ready for your review.',
    'brandKit' => $brandKit ?? [],
])

@section('content')
@php
    $accentColor = (string) (($brandKit ?? [])['accent_color'] ?? '#ff6b1a');
    $primaryColor = (string) (($brandKit ?? [])['primary_color'] ?? '#0f172a');
@endphp

<h1 style="margin:0 0 8px 0;font-size:20px;font-weight:700;color:#0f172a;letter-spacing:-0.02em;">
    Hi {{ $recipientName }}, here is your daily alerts summary
</h1>
<p style="margin:0 0 20px 0;font-size:14px;color:#475569;">
    Instead of interrupting you with individual emails, Alchemy grouped
    <strong style="color:#0f172a;">{{ $totalAlertCount }} {{ $totalAlertCount === 1 ? 'alert' : 'alerts' }}</strong>
    into one scannable digest for <strong style="color:#0f172a;">{{ $localDateLabel }}</strong>.
</p>

{{-- KPI Summary Strip --}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:22px;">
    <tr>
        <td class="kpi-cell" width="33.33%" style="padding-right:6px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                <tr>
                    <td style="padding:12px 14px;">
                        <div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#475569;">Total Alerts</div>
                        <div class="tabular" style="font-size:22px;font-weight:700;color:#0f172a;margin-top:4px;">{{ $totalAlertCount }}</div>
                    </td>
                </tr>
            </table>
        </td>
        <td class="kpi-cell" width="33.33%" style="padding:0 3px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:{{ $criticalCount > 0 ? '#fef2f2' : '#f8fafc' }};border:1px solid {{ $criticalCount > 0 ? '#fecaca' : '#e2e8f0' }};border-radius:8px;">
                <tr>
                    <td style="padding:12px 14px;">
                        <div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:{{ $criticalCount > 0 ? '#b91c1c' : '#475569' }};">Critical</div>
                        <div class="tabular" style="font-size:22px;font-weight:700;color:{{ $criticalCount > 0 ? '#991b1b' : '#0f172a' }};margin-top:4px;">{{ $criticalCount }}</div>
                    </td>
                </tr>
            </table>
        </td>
        <td class="kpi-cell" width="33.33%" style="padding-left:6px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:{{ $warningCount > 0 ? '#fffbeb' : '#f8fafc' }};border:1px solid {{ $warningCount > 0 ? '#fde68a' : '#e2e8f0' }};border-radius:8px;">
                <tr>
                    <td style="padding:12px 14px;">
                        <div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:{{ $warningCount > 0 ? '#92400e' : '#475569' }};">Warnings</div>
                        <div class="tabular" style="font-size:22px;font-weight:700;color:{{ $warningCount > 0 ? '#78350f' : '#0f172a' }};margin-top:4px;">{{ $warningCount }}</div>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

{{-- Grouped Alert Sections --}}
@foreach ($groupedItems as $groupTitle => $groupCollection)
<div style="margin-bottom:20px;">
    <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.08em;color:#475569;padding-bottom:8px;border-bottom:1px solid #e2e8f0;margin-bottom:12px;">
        {{ $groupTitle }} ({{ $groupCollection->count() }})
    </div>

    @foreach ($groupCollection as $item)
    @php
        $badgeStyle = match ($item->severity) {
            'critical' => 'background-color:#fef2f2;color:#b91c1c;border:1px solid #fecaca;',
            'warning' => 'background-color:#fffbeb;color:#92400e;border:1px solid #fde68a;',
            'success' => 'background-color:#f0fdf4;color:#166534;border:1px solid #bbf7d0;',
            default => 'background-color:#f0fdfa;color:#115e59;border:1px solid #99f6e4;',
        };
        $severityLabel = match ($item->severity) {
            'critical' => 'CRITICAL',
            'warning' => 'WARNING',
            'success' => 'RECOVERED',
            default => 'INFO',
        };
        $timeFormatted = $item->occurred_at
            ? $item->occurred_at->copy()->setTimezone($timezone)->format('M j, g:i A')
            : null;
    @endphp
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:10px;border:1px solid #e2e8f0;border-radius:8px;background-color:#ffffff;">
        <tr>
            <td style="padding:12px 14px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                    <tr>
                        <td style="text-align:left;vertical-align:middle;">
                            <span style="display:inline-block;padding:2px 8px;border-radius:9999px;font-size:10px;font-weight:700;letter-spacing:0.06em;{{ $badgeStyle }}">
                                {{ $severityLabel }}
                            </span>
                            <span style="display:inline-block;padding:2px 8px;border-radius:9999px;font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.04em;background-color:#f1f5f9;color:#334155;margin-left:4px;">
                                {{ strtoupper($item->category) }}
                            </span>
                            @if ($item->occurrences > 1)
                            <span class="tabular" style="display:inline-block;padding:2px 7px;border-radius:9999px;font-size:10px;font-weight:700;background-color:#0f172a;color:#ffffff;margin-left:4px;">
                                &times;{{ $item->occurrences }}
                            </span>
                            @endif
                        </td>
                        @if ($timeFormatted)
                        <td style="text-align:right;vertical-align:middle;font-size:11px;color:#475569;white-space:nowrap;">
                            {{ $timeFormatted }}
                        </td>
                        @endif
                    </tr>
                </table>

                <div style="font-size:14px;font-weight:600;color:#0f172a;margin-top:8px;">
                    {{ $item->title }}
                </div>

                @if (! empty($item->summary))
                <div style="font-size:13px;color:#475569;margin-top:4px;line-height:1.5;">
                    {{ $item->summary }}
                </div>
                @endif

                @if (! empty($item->action_url))
                <div style="margin-top:8px;">
                    <a href="{{ $item->action_url }}" style="font-size:12px;font-weight:600;color:#0f766e;text-decoration:none;">
                        {{ $item->action_label ?: 'Inspect details' }} &rarr;
                    </a>
                </div>
                @endif
            </td>
        </tr>
    </table>
    @endforeach
</div>
@endforeach

@if ($overflowCount > 0)
<p style="margin:0 0 20px 0;padding:10px 14px;background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;color:#475569;">
    + <strong class="tabular" style="color:#0f172a;">{{ $overflowCount }}</strong> additional {{ $overflowCount === 1 ? 'alert' : 'alerts' }} archived in your workspace.
</p>
@endif

{{-- Primary CTA --}}
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:22px;">
    <tr>
        <td align="center" style="border-radius:8px;background-color:{{ $primaryColor }};">
            <a href="{{ $dashboardUrl }}" style="display:inline-block;padding:11px 20px;font-size:13px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:8px;">
                Open Alchemy Workspace
            </a>
        </td>
    </tr>
</table>
@endsection
