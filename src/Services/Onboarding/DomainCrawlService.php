<?php

namespace VentureDrake\LaravelCrm\Services\Onboarding;

use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\EmailDomainHealthService;

class DomainCrawlService
{
    /**
     * Normalize a user-supplied domain or URL to a clean bare hostname.
     */
    public function normalizeDomain(string $input): string
    {
        $trimmed = trim(strtolower($input));
        $trimmed = preg_replace('#^https?://#', '', $trimmed) ?? $trimmed;
        $trimmed = explode('/', $trimmed)[0];
        $trimmed = explode('?', $trimmed)[0];
        $trimmed = preg_replace('/^www\./', '', $trimmed) ?? $trimmed;

        return trim($trimmed, ". \t\n\r\0\x0B");
    }

    public function crawlAndEnrich(WorkspaceProfile $profile, string $rawDomain): WorkspaceProfile
    {
        $domain = $this->normalizeDomain($rawDomain);

        if ($domain === '' || ! $this->isPublicDomain($domain)) {
            $profile->update([
                'domain' => $domain ?: $rawDomain,
                'crawl_status' => 'failed',
            ]);

            return $profile->fresh();
        }

        $profile->update([
            'domain' => $domain,
            'crawl_status' => 'processing',
        ]);

        $paths = ['', '/about', '/services', '/pricing', '/solutions'];
        $crawledPages = [];
        $extractedColors = [];
        $logoUrl = null;
        $siteName = null;

        foreach ($paths as $path) {
            $url = "https://{$domain}{$path}";

            try {
                $response = Http::withHeaders([
                    'User-Agent' => 'AlchemyBot/1.0 (+https://techfusion-alchemy.xyz)',
                    'Accept' => 'text/html,application/xhtml+xml',
                ])->timeout(8)->get($url);

                if (! $response->successful()) {
                    continue;
                }

                $html = $response->body();
                if (trim($html) === '') {
                    continue;
                }

                $title = $this->extractTag($html, 'title');
                $metaDesc = $this->extractMeta($html, 'description') ?? $this->extractMeta($html, 'og:description');
                $siteName ??= $this->extractMeta($html, 'og:site_name') ?: $this->inferCompanyFromTitle($title, $domain);
                $logoUrl ??= $this->extractLogoUrl($html, "https://{$domain}");

                $themeColor = $this->extractMeta($html, 'theme-color');
                if ($themeColor && preg_match('/^#[0-9a-fA-F]{6}$/', trim($themeColor))) {
                    array_unshift($extractedColors, strtolower(trim($themeColor)));
                }

                foreach ($this->extractHexColors($html) as $hex) {
                    $extractedColors[] = $hex;
                }

                $crawledPages[] = [
                    'url' => $url,
                    'title' => $title,
                    'description' => $metaDesc,
                    'excerpt' => mb_substr($this->stripHtmlToText($html), 0, 1200),
                ];
            } catch (\Throwable) {
                continue;
            }
        }

        $uniqueColors = array_values(array_unique(array_filter($extractedColors, fn ($c) => ! in_array($c, ['#ffffff', '#000000', '#f8fafc', '#f1f5f9', '#e2e8f0'], true))));
        $existingBrand = is_array($profile->brand_kit_json) ? $profile->brand_kit_json : [];
        $brandKit = array_merge($existingBrand, [
            'brand_name' => $siteName ?: ucfirst(explode('.', $domain)[0]),
            'logo_url' => $logoUrl ?: ($existingBrand['logo_url'] ?? null),
            'primary_color' => $uniqueColors[0] ?? ($existingBrand['primary_color'] ?? WorkspaceProfile::BRAND_PRESETS[WorkspaceProfile::PRESET_OBSIDIAN]['primary_color']),
            'accent_color' => $uniqueColors[1] ?? ($existingBrand['accent_color'] ?? WorkspaceProfile::BRAND_PRESETS[WorkspaceProfile::PRESET_OBSIDIAN]['accent_color']),
            'theme_preset' => $existingBrand['theme_preset'] ?? WorkspaceProfile::PRESET_OBSIDIAN,
            'footer_text' => ($siteName ?: $domain).' · '.$domain,
        ]);

        $dnsAudit = $this->auditDomainDns($domain, $profile->team_id);
        $aiSummary = $this->summarizeWithAi($domain, $crawledPages);

        $profile->update([
            'domain' => $domain,
            'company_name' => $aiSummary['company_name'] ?: ($siteName ?: ucfirst(explode('.', $domain)[0])),
            'business_summary' => $aiSummary['business_summary'],
            'value_proposition' => $aiSummary['value_proposition'],
            'crawl_pages_json' => $crawledPages,
            'dns_audit_json' => $dnsAudit,
            'brand_kit_json' => $brandKit,
            'crawl_status' => 'completed',
        ]);

        return $profile->fresh();
    }

    protected function isPublicDomain(string $domain): bool
    {
        if (in_array($domain, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($domain, '.local') || str_ends_with($domain, '.internal')) {
            return false;
        }

        return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $domain) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    protected function auditDomainDns(string $domain, ?int $teamId): array
    {
        try {
            if (class_exists(EmailDomainHealthService::class)) {
                $health = app(EmailDomainHealthService::class)->checkDomain($domain, $teamId);

                return [
                    'domain' => $health->domain,
                    'status' => $health->status,
                    'score' => (int) $health->score,
                    'spf' => $health->spf_status,
                    'dkim' => $health->dkim_status,
                    'dmarc' => $health->dmarc_status,
                    'mx' => $health->mx_status,
                ];
            }
        } catch (\Throwable) {
            // Fall through to lightweight summary when DNS resolver is unavailable in sandboxed tests.
        }

        return [
            'domain' => $domain,
            'status' => 'pending',
            'score' => 0,
            'spf' => 'unknown',
            'dkim' => 'unknown',
            'dmarc' => 'unknown',
            'mx' => 'unknown',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $pages
     * @return array{company_name: string, business_summary: string, value_proposition: string}
     */
    protected function summarizeWithAi(string $domain, array $pages): array
    {
        $fallbackName = ucfirst(explode('.', $domain)[0]);
        $fallbackDesc = $pages[0]['description'] ?? ($pages[0]['excerpt'] ?? "Business operating at {$domain}.");

        $fallback = [
            'company_name' => $fallbackName,
            'business_summary' => mb_substr(trim((string) $fallbackDesc), 0, 500),
            'value_proposition' => mb_substr(trim((string) ($pages[0]['title'] ?? "Solutions delivered via {$domain}")), 0, 240),
        ];

        $provider = app(AiProviderInterface::class);
        if (! $provider->isConfigured() || count($pages) === 0) {
            return $fallback;
        }

        $corpus = collect($pages)->map(fn ($p) => "URL: {$p['url']}\nTitle: {$p['title']}\nDesc: {$p['description']}\nText: {$p['excerpt']}")->implode("\n---\n");

        try {
            $reply = $provider->chat([
                [
                    'role' => 'system',
                    'content' => 'Return ONLY valid JSON with keys "company_name", "business_summary" (2-3 sentences), and "value_proposition" (1 crisp sentence). No markdown fences.',
                ],
                [
                    'role' => 'user',
                    'content' => "Analyze this business website ({$domain}):\n\n".mb_substr($corpus, 0, 4500),
                ],
            ], ['max_tokens' => 400, 'temperature' => 0.2]);

            $decoded = $this->decodeJson($reply['content']);
            if (is_array($decoded) && ! empty($decoded['business_summary'])) {
                return [
                    'company_name' => trim((string) ($decoded['company_name'] ?? $fallbackName)),
                    'business_summary' => trim((string) $decoded['business_summary']),
                    'value_proposition' => trim((string) ($decoded['value_proposition'] ?? $fallback['value_proposition'])),
                ];
            }
        } catch (\Throwable) {
            // Fall back cleanly to scraped metadata.
        }

        return $fallback;
    }

    protected function extractTag(string $html, string $tag): ?string
    {
        if (preg_match('/<'.$tag.'[^>]*>(.*?)<\/'.$tag.'>/is', $html, $m)) {
            return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return null;
    }

    protected function extractMeta(string $html, string $name): ?string
    {
        $quoted = preg_quote($name, '/');
        if (preg_match('/<meta[^>]+(?:name|property)=["\']'.$quoted.'["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)
            || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:name|property)=["\']'.$quoted.'["\']/i', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return null;
    }

    protected function extractLogoUrl(string $html, string $baseUrl): ?string
    {
        $candidate = $this->extractMeta($html, 'og:image');
        if (! $candidate && preg_match('/<link[^>]+rel=["\'][^"\']*icon[^"\']*["\'][^>]+href=["\']([^"\']+)["\']/i', $html, $m)) {
            $candidate = trim($m[1]);
        }

        if (! $candidate) {
            return null;
        }

        if (str_starts_with($candidate, 'http://') || str_starts_with($candidate, 'https://')) {
            return $candidate;
        }

        return rtrim($baseUrl, '/').'/'.ltrim($candidate, '/');
    }

    /**
     * @return array<int, string>
     */
    protected function extractHexColors(string $html): array
    {
        preg_match_all('/#([0-9a-fA-F]{6})\b/', $html, $matches);

        return array_slice(array_values(array_unique(array_map(fn ($h) => '#'.strtolower($h), $matches[1] ?? []))), 0, 8);
    }

    protected function stripHtmlToText(string $html): string
    {
        $clean = preg_replace('#<(script|style|noscript|svg)[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($clean), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    protected function inferCompanyFromTitle(?string $title, string $domain): string
    {
        if ($title) {
            $parts = preg_split('/\s*[\|\-–—:]\s*/', $title);
            if (! empty($parts[0]) && mb_strlen($parts[0]) <= 50) {
                return trim($parts[0]);
            }
        }

        return ucfirst(explode('.', $domain)[0]);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function decodeJson(string $raw): ?array
    {
        $clean = trim($raw);
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $clean) ?? $clean;
        $decoded = json_decode($clean, true);

        return is_array($decoded) ? $decoded : null;
    }
}
