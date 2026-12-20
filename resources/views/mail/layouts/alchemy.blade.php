@php
    $kit = is_array($brandKit ?? null) ? $brandKit : [];
    $brandName = (string) ($kit['brand_name'] ?? config('app.name', 'Alchemy'));
    $primaryColor = (string) ($kit['primary_color'] ?? '#0f172a');
    $accentColor = (string) ($kit['accent_color'] ?? '#ff6b1a');
    $surfaceColor = (string) ($kit['surface_color'] ?? '#f8fafc');
    $textColor = (string) ($kit['text_color'] ?? '#0f172a');
    $footerText = (string) ($kit['footer_text'] ?? 'Alchemy by Techfusion Automata');
    $appUrl = rtrim((string) config('app.url', ''), '/');
    $logoUrl = ! empty($kit['logo_url'])
        ? (string) $kit['logo_url']
        : ($appUrl !== '' && str_starts_with($appUrl, 'https://') ? $appUrl.'/alchemy-logo.png' : null);
    $monogram = strtoupper(mb_substr(trim($brandName), 0, 1)) ?: 'A';
    $badgeText = (string) ($badge ?? 'NOTIFICATION');
    $metaLine = $meta ?? null;
    $preheaderText = (string) ($preheader ?? '');
    $settingsUrl = $appUrl !== ''
        ? $appUrl.'/'.ltrim((string) config('laravel-crm.route_prefix', 'crm'), '/').'/settings'
        : null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $title ?? $brandName }}</title>
    <style>
        body {
            margin: 0;
            padding: 0;
            background-color: #f1f5f9;
            color: {{ $textColor }};
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        a {
            color: #0f766e;
            text-decoration: none;
        }
        .tabular {
            font-variant-numeric: tabular-nums;
        }
        @media only screen and (max-width: 640px) {
            .email-container {
                width: 100% !important;
                border-radius: 0 !important;
            }
            .email-pad {
                padding-left: 20px !important;
                padding-right: 20px !important;
            }
            .kpi-cell {
                display: block !important;
                width: 100% !important;
                padding-bottom: 10px !important;
            }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f1f5f9;color:{{ $textColor }};font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
@if ($preheaderText !== '')
<div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">
    {{ $preheaderText }}
</div>
@endif

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f1f5f9;width:100%;">
    <tr>
        <td align="center" style="padding:28px 14px;">
            <table role="presentation" class="email-container" width="620" cellpadding="0" cellspacing="0" border="0" style="width:620px;max-width:620px;background-color:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;">
                {{-- Top Accent Hairline --}}
                <tr>
                    <td style="height:4px;line-height:4px;font-size:4px;background-color:{{ $accentColor }};">&nbsp;</td>
                </tr>

                {{-- Branded Obsidian Header --}}
                <tr>
                    <td class="email-pad" style="background-color:{{ $primaryColor }};padding:22px 28px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td valign="middle" style="text-align:left;">
                                    <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                        <tr>
                                            @if ($logoUrl)
                                            <td valign="middle" style="padding-right:12px;">
                                                <img src="{{ $logoUrl }}" alt="{{ $brandName }}" width="32" height="32" style="display:block;width:32px;height:32px;border-radius:8px;border:0;outline:none;">
                                            </td>
                                            @else
                                            <td valign="middle" style="padding-right:12px;">
                                                <div style="width:32px;height:32px;line-height:32px;text-align:center;border-radius:8px;background-color:{{ $accentColor }};color:#ffffff;font-size:15px;font-weight:800;">
                                                    {{ $monogram }}
                                                </div>
                                            </td>
                                            @endif
                                            <td valign="middle">
                                                <div style="font-size:17px;font-weight:700;letter-spacing:-0.01em;color:#ffffff;line-height:1.2;">
                                                    {{ $brandName }}
                                                </div>
                                                <div style="font-size:10px;font-weight:600;letter-spacing:0.12em;text-transform:uppercase;color:#94a3b8;margin-top:2px;">
                                                    TECHFUSION AUTOMATA
                                                </div>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                                <td valign="middle" style="text-align:right;">
                                    <span style="display:inline-block;padding:4px 10px;border-radius:9999px;background-color:#1e293b;border:1px solid #334155;color:#f8fafc;font-size:10px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;">
                                        {{ $badgeText }}
                                    </span>
                                    @if (! empty($metaLine))
                                    <div style="font-size:11px;color:#cbd5e1;margin-top:6px;">
                                        {{ $metaLine }}
                                    </div>
                                    @endif
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                {{-- Main Content --}}
                <tr>
                    <td class="email-pad" style="padding:28px 28px 24px 28px;background-color:#ffffff;color:{{ $textColor }};font-size:14px;line-height:1.6;">
                        @yield('content')
                    </td>
                </tr>

                {{-- Branded Footer --}}
                <tr>
                    <td class="email-pad" style="padding:18px 28px;background-color:{{ $surfaceColor }};border-top:1px solid #e2e8f0;color:#475569;font-size:12px;line-height:1.5;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td style="text-align:left;color:#475569;">
                                    &copy; {{ date('Y') }} {{ $footerText }}. All rights reserved.
                                </td>
                                @if ($settingsUrl)
                                <td style="text-align:right;">
                                    <a href="{{ $settingsUrl }}" style="color:#0f766e;font-weight:600;text-decoration:none;">Workspace Settings</a>
                                </td>
                                @endif
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
