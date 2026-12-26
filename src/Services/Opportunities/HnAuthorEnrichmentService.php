<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Services\ContactIdentityResolver;

class HnAuthorEnrichmentService
{
    public const CACHE_TTL_DAYS = 7;

    public const HTTP_TIMEOUT_SECONDS = 4;

    public const MAX_LANDING_PAGE_BYTES = 153600;

    /** @var array<int, string> */
    protected const EXCLUDED_SITE_HOSTS = [
        'news.ycombinator.com',
        'ycombinator.com',
        'github.com',
        'gist.github.com',
        'linkedin.com',
        'x.com',
        'twitter.com',
        'mobile.twitter.com',
        'youtube.com',
        'youtu.be',
        'reddit.com',
        'medium.com',
        'substack.com',
        'arxiv.org',
        'wikipedia.org',
        'en.wikipedia.org',
        'nytimes.com',
        'wsj.com',
        'bloomberg.com',
        'techcrunch.com',
        'theverge.com',
        'arstechnica.com',
        'bbc.com',
        'reuters.com',
        'bloomberg.com',
        'forbes.com',
        'archive.ph',
        'archive.is',
        'web.archive.org',
        'docs.google.com',
        'drive.google.com',
        't.co',
        'bit.ly',
    ];

    /** @var array<int, string> */
    protected const EXCLUDED_X_HANDLES = [
        'home', 'explore', 'search', 'notifications', 'messages', 'i', 'intent', 'share', 'hashtag', 'status', 'settings', 'login', 'signup',
    ];

    /** @var array<int, string> */
    protected const EXCLUDED_GITHUB_OWNERS = [
        'features', 'explore', 'topics', 'trending', 'collections', 'events', 'sponsors', 'pricing', 'login', 'signup', 'join', 'about', 'apps', 'marketplace', 'issues', 'pulls', 'notifications', 'settings', 'orgs', 'search',
    ];

    /** @var callable|null */
    private $dnsResolver;

    public function __construct(
        private ?ContactIdentityResolver $identityResolver = null,
        ?callable $dnsResolver = null,
    ) {
        $this->dnsResolver = $dnsResolver;
    }

    /**
     * Enrich an HN Opportunity's author via Tier 0 (HN Algolia bio + story URL),
     * Tier 1 (bounded 1-hop GitHub REST API + SSRF-safe landing page fetch),
     * and Tier 2 (ContactIdentityResolver CRM deduplication).
     *
     * @return array{
     *     username: string,
     *     display_name: ?string,
     *     company: ?string,
     *     email: ?string,
     *     linkedin_url: ?string,
     *     x_url: ?string,
     *     github_url: ?string,
     *     website_url: ?string,
     *     bio_excerpt: ?string,
     *     sources: array<int, string>,
     *     matched_lead_id: ?int,
     *     matched_person_id: ?int,
     *     matched_by: ?string,
     *     enriched_at: string
     * }
     */
    public function enrichOpportunity(Opportunity $opportunity, bool $forceRefresh = false): array
    {
        $username = $this->normalizeHnUsername((string) ($opportunity->author_handle ?: $opportunity->author_name ?: ''));
        $meta = is_array($opportunity->metadata) ? $opportunity->metadata : [];
        $storyUrl = trim((string) ($meta['external_url'] ?? $meta['story_url'] ?? ''));

        $payload = $this->enrichAuthor(
            $username,
            $storyUrl !== '' ? $storyUrl : null,
            $opportunity->team_id ? (int) $opportunity->team_id : null,
            $forceRefresh
        );

        $updates = [
            'author_enrichment_json' => $payload,
            'author_enriched_at' => now(),
        ];

        if ($opportunity->lead_id === null && ! empty($payload['matched_lead_id'])) {
            $updates['lead_id'] = (int) $payload['matched_lead_id'];
        }

        $opportunity->update($updates);

        return $payload;
    }

    /**
     * Enrich an HN username with 7-day username caching for external HTTP hops,
     * then resolve against the team's CRM ContactIdentityResolver.
     *
     * @return array<string, mixed>
     */
    public function enrichAuthor(
        string $username,
        ?string $storyExternalUrl = null,
        ?int $teamId = null,
        bool $forceRefresh = false
    ): array {
        $cleanUsername = $this->normalizeHnUsername($username);
        if ($cleanUsername === '') {
            return $this->emptyPayload('');
        }

        $cacheKey = 'alchemy:hn_author_enrich:'.strtolower($cleanUsername);
        $base = ! $forceRefresh ? Cache::get($cacheKey) : null;

        if (! is_array($base)) {
            $base = $this->runExternalWaterfall($cleanUsername, $storyExternalUrl);
            Cache::put($cacheKey, $base, now()->addDays(self::CACHE_TTL_DAYS));
        } elseif ($storyExternalUrl !== null && trim($storyExternalUrl) !== '' && empty($base['email']) && empty($base['linkedin_url']) && empty($base['x_url'])) {
            // Merge story URL signals if cached profile had none.
            $storySignals = $this->extractSignalsFromText($storyExternalUrl);
            $base = $this->mergeSignals($base, $storySignals, 'hn_story_url');
        }

        // Tier 2: CRM ContactIdentityResolver match (team-scoped, never cached across teams).
        $match = $this->matchExistingCrmContact($base, $teamId);

        return array_merge($base, [
            'matched_lead_id' => $match['lead_id'] ?? null,
            'matched_person_id' => $match['person_id'] ?? null,
            'matched_by' => $match['matched_by'] ?? null,
            'enriched_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Extract reachable contact signals (de-obfuscated emails, LinkedIn, X, GitHub, website) from text/HTML.
     *
     * @return array{
     *     email: ?string,
     *     linkedin_url: ?string,
     *     x_url: ?string,
     *     github_url: ?string,
     *     website_url: ?string
     * }
     */
    public function extractSignalsFromText(string $raw): array
    {
        $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(strip_tags(str_replace(['<p>', '</p>', '<br>', '<br/>', '<br />'], "\n", $decoded)));

        $email = $this->extractEmail($decoded) ?? $this->extractEmail($plain);
        $linkedinUrl = $this->extractLinkedinUrl($decoded);
        $xUrl = $this->extractXUrl($decoded);
        $githubUrl = $this->extractGithubUrl($decoded);
        $websiteUrl = $this->extractWebsiteUrl($decoded);

        return [
            'email' => $email,
            'linkedin_url' => $linkedinUrl,
            'x_url' => $xUrl,
            'github_url' => $githubUrl,
            'website_url' => $websiteUrl,
        ];
    }

    /**
     * Validate that a URL is HTTP(S) and resolves strictly to a public IP (SSRF protection).
     */
    public function isSafePublicUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isPublicIp($host);
        }

        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function runExternalWaterfall(string $username, ?string $storyExternalUrl): array
    {
        $result = $this->emptyPayload($username);

        // Tier 0a: HN Algolia User API
        $aboutRaw = '';
        try {
            $res = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->withHeaders(['Accept' => 'application/json'])
                ->get('https://hn.algolia.com/api/v1/users/'.rawurlencode($username));

            if ($res->successful() && is_array($res->json())) {
                $aboutRaw = trim((string) ($res->json('about') ?? ''));
                if ($aboutRaw !== '') {
                    $result['bio_excerpt'] = mb_substr(trim(strip_tags(html_entity_decode($aboutRaw, ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, 280);
                    $bioSignals = $this->extractSignalsFromText($aboutRaw);
                    $result = $this->mergeSignals($result, $bioSignals, 'hn_bio');
                }
            }
        } catch (\Throwable) {
            // Non-blocking external lookup.
        }

        // Tier 0b: HN Story external URL (e.g. Show HN / Launch HN repo or product site)
        if ($storyExternalUrl !== null && trim($storyExternalUrl) !== '') {
            $storySignals = $this->extractSignalsFromText($storyExternalUrl);
            $result = $this->mergeSignals($result, $storySignals, 'hn_story_url');
        }

        // Tier 1a: Bounded 1-hop GitHub REST API (only if any primary outreach channel is still missing)
        if (! $this->hasAllPrimaryChannels($result) && ! empty($result['github_url'])) {
            $ghUser = $this->extractGithubUsername((string) $result['github_url']);
            if ($ghUser !== null) {
                $ghSignals = $this->fetchGithubProfile($ghUser);
                if ($ghSignals !== null) {
                    $result = $this->mergeSignals($result, $ghSignals, 'github_api');
                    if (empty($result['display_name']) && ! empty($ghSignals['display_name'])) {
                        $result['display_name'] = $ghSignals['display_name'];
                    }
                    if (empty($result['company']) && ! empty($ghSignals['company'])) {
                        $result['company'] = $ghSignals['company'];
                    }
                }
            }
        }

        // Tier 1b: Bounded 1-hop SSRF-safe landing page fetch (only if Email or LinkedIn or X is still missing)
        if (! $this->hasAllPrimaryChannels($result) && ! empty($result['website_url'])) {
            $siteSignals = $this->fetchLandingPageSignals((string) $result['website_url']);
            if ($siteSignals !== null) {
                $result = $this->mergeSignals($result, $siteSignals, 'website_hop');
                if (empty($result['display_name']) && ! empty($siteSignals['display_name'])) {
                    $result['display_name'] = $siteSignals['display_name'];
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchGithubProfile(string $githubUsername): ?array
    {
        try {
            $headers = [
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'AlchemyCRM/1.0 (+https://techfusion-alchemy.xyz)',
            ];
            $token = trim((string) config('laravel-crm.opportunities.github_token', env('GITHUB_TOKEN', '')));
            if ($token !== '') {
                $headers['Authorization'] = 'Bearer '.$token;
            }

            $res = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->withHeaders($headers)
                ->get('https://api.github.com/users/'.rawurlencode($githubUsername));

            if (! $res->successful() || ! is_array($res->json())) {
                return null;
            }

            $data = $res->json();
            $email = $this->sanitizeEmail((string) ($data['email'] ?? ''));
            $twitter = ltrim(trim((string) ($data['twitter_username'] ?? '')), '@');
            $xUrl = ($twitter !== '' && preg_match('/^[a-zA-Z0-9_]{1,15}$/', $twitter))
                ? 'https://x.com/'.strtolower($twitter)
                : null;

            $blogRaw = trim((string) ($data['blog'] ?? ''));
            if ($blogRaw !== '' && ! preg_match('#^https?://#i', $blogRaw)) {
                $blogRaw = 'https://'.$blogRaw;
            }
            $bioAndBlog = trim((string) ($data['bio'] ?? ''))."\n".$blogRaw;
            $parsed = $this->extractSignalsFromText($bioAndBlog);

            return [
                'display_name' => $this->cleanPersonName((string) ($data['name'] ?? '')),
                'company' => $this->cleanCompanyName((string) ($data['company'] ?? '')),
                'email' => $email ?? $parsed['email'],
                'linkedin_url' => $parsed['linkedin_url'],
                'x_url' => $xUrl ?? $parsed['x_url'],
                'github_url' => 'https://github.com/'.$githubUsername,
                'website_url' => $parsed['website_url'],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchLandingPageSignals(string $url): ?array
    {
        if (! $this->isSafePublicUrl($url)) {
            return null;
        }

        try {
            $res = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->withOptions(['allow_redirects' => ['max' => 2]])
                ->withHeaders([
                    'User-Agent' => 'AlchemyCRM/1.0 (+https://techfusion-alchemy.xyz)',
                    'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.5',
                ])
                ->get($url);

            if (! $res->successful()) {
                return null;
            }

            $body = substr((string) $res->body(), 0, self::MAX_LANDING_PAGE_BYTES);
            if ($body === '') {
                return null;
            }

            $signals = $this->extractSignalsFromText($body);

            $authorName = null;
            if (preg_match('/<meta[^>]+name=["\']author["\'][^>]+content=["\']([^"\']{2,80})["\']/i', $body, $m)) {
                $authorName = $this->cleanPersonName(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }

            $signals['display_name'] = $authorName;

            return $signals;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array{lead_id: ?int, person_id: ?int, matched_by: ?string}|null
     */
    protected function matchExistingCrmContact(array $base, ?int $teamId): ?array
    {
        $emails = ! empty($base['email']) ? [strtolower((string) $base['email'])] : [];
        $linkedinUrls = ! empty($base['linkedin_url']) ? [(string) $base['linkedin_url']] : [];
        $linkedinSlugs = [];
        $domains = [];

        $resolver = $this->identityResolver ?? app(ContactIdentityResolver::class);

        foreach ($linkedinUrls as $li) {
            $slug = $resolver->normalizeLinkedinSlug($li);
            if ($slug !== null) {
                $linkedinSlugs[] = $slug;
            }
        }

        foreach ($emails as $em) {
            $parts = explode('@', $em);
            if (count($parts) === 2 && ! in_array($parts[1], ContactIdentityResolver::FREEMAIL_DOMAINS, true)) {
                $domains[] = $parts[1];
            }
        }

        if ($emails === [] && $linkedinSlugs === [] && $domains === [] && empty($base['display_name'])) {
            return null;
        }

        try {
            $index = $resolver->buildIndex($teamId);
            $own = $resolver->workspaceOwnContext($teamId);

            return $resolver->resolveFromSignals([
                'emails' => $emails,
                'domains' => $domains,
                'linkedin_urls' => $linkedinUrls,
                'linkedin_slugs' => $linkedinSlugs,
                'candidate_names' => ! empty($base['display_name']) ? [(string) $base['display_name']] : [],
                'title' => '',
                'description' => '',
            ], $index, $own);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function extractEmail(string $text): ?string
    {
        if (preg_match('/mailto:([a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,})/i', $text, $m)) {
            $clean = $this->sanitizeEmail($m[1]);
            if ($clean !== null) {
                return $clean;
            }
        }

        if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $text, $matches)) {
            foreach ($matches[0] as $candidate) {
                $clean = $this->sanitizeEmail($candidate);
                if ($clean !== null) {
                    return $clean;
                }
            }
        }

        // De-obfuscate HN-style emails: "jane [at] acme [dot] com", "jane (at) acme.io", "jane at acme dot io"
        $normalized = preg_replace('/\s*(?:\[\s*at\s*\]|\(\s*at\s*\)|\s+at\s+)\s*/i', '@', $text) ?? $text;
        $normalized = preg_replace('/\s*(?:\[\s*dot\s*\]|\(\s*dot\s*\)|\s+dot\s+)\s*/i', '.', $normalized) ?? $normalized;

        if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $normalized, $obfMatches)) {
            foreach ($obfMatches[0] as $candidate) {
                $clean = $this->sanitizeEmail($candidate);
                if ($clean !== null) {
                    return $clean;
                }
            }
        }

        return null;
    }

    protected function sanitizeEmail(string $raw): ?string
    {
        $addr = strtolower(trim($raw, " \t\n\r\0\x0B.,;:)>]\"'"));
        if ($addr === '' || filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        foreach (ContactIdentityResolver::IGNORED_EMAIL_PREFIXES as $prefix) {
            if (str_starts_with($addr, $prefix)) {
                return null;
            }
        }

        if (str_ends_with($addr, '@users.noreply.github.com') || str_ends_with($addr, '@example.com')) {
            return null;
        }

        return $addr;
    }

    protected function extractLinkedinUrl(string $text): ?string
    {
        if (preg_match('#(?:https?://)?(?:www\.)?linkedin\.com/in/([a-zA-Z0-9\-_%]{3,100})#i', $text, $m)) {
            $slug = strtolower(trim($m[1], '/'));
            if ($slug !== '') {
                return 'https://www.linkedin.com/in/'.$slug;
            }
        }

        return null;
    }

    protected function extractXUrl(string $text): ?string
    {
        if (preg_match_all('#(?:https?://)?(?:www\.|mobile\.)?(?:x\.com|twitter\.com)/@?([a-zA-Z0-9_]{1,15})(?:/|\b)#i', $text, $matches)) {
            foreach ($matches[1] as $handle) {
                $lower = strtolower($handle);
                if (! in_array($lower, self::EXCLUDED_X_HANDLES, true)) {
                    return 'https://x.com/'.$lower;
                }
            }
        }

        return null;
    }

    protected function extractGithubUrl(string $text): ?string
    {
        if (preg_match_all('#(?:https?://)?(?:www\.)?github\.com/([a-zA-Z0-9\-]{1,39})(?:/|\b)#i', $text, $matches)) {
            foreach ($matches[1] as $owner) {
                $lower = strtolower($owner);
                if (! in_array($lower, self::EXCLUDED_GITHUB_OWNERS, true)) {
                    return 'https://github.com/'.$owner;
                }
            }
        }

        return null;
    }

    protected function extractGithubUsername(string $githubUrl): ?string
    {
        if (preg_match('#github\.com/([a-zA-Z0-9\-]{1,39})#i', $githubUrl, $m)) {
            $owner = $m[1];
            if (! in_array(strtolower($owner), self::EXCLUDED_GITHUB_OWNERS, true)) {
                return $owner;
            }
        }

        return null;
    }

    protected function extractWebsiteUrl(string $text): ?string
    {
        if (! preg_match_all('#https?://[^\s<>"\')]+#i', $text, $matches)) {
            return null;
        }

        foreach ($matches[0] as $rawUrl) {
            $clean = rtrim($rawUrl, '.,;)>]');
            $host = strtolower((string) (parse_url($clean, PHP_URL_HOST) ?? ''));
            $host = preg_replace('/^www\./', '', $host) ?? $host;
            if ($host === '' || in_array($host, self::EXCLUDED_SITE_HOSTS, true)) {
                continue;
            }
            if (preg_match('/\.(png|jpe?g|gif|svg|webp|pdf|zip|css|js)$/i', (string) (parse_url($clean, PHP_URL_PATH) ?? ''))) {
                continue;
            }

            return $clean;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    protected function mergeSignals(array $base, array $incoming, string $source): array
    {
        $added = false;
        foreach (['email', 'linkedin_url', 'x_url', 'github_url', 'website_url'] as $field) {
            if (empty($base[$field]) && ! empty($incoming[$field])) {
                $base[$field] = $incoming[$field];
                $added = true;
            }
        }

        if ($added && ! in_array($source, $base['sources'], true)) {
            $base['sources'][] = $source;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function hasAllPrimaryChannels(array $payload): bool
    {
        return ! empty($payload['email']) && ! empty($payload['linkedin_url']) && ! empty($payload['x_url']);
    }

    /**
     * @return array<int, string>
     */
    protected function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            $resolved = ($this->dnsResolver)($host);

            return is_array($resolved) ? array_values(array_filter($resolved, 'is_string')) : [];
        }

        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (! empty($rec['ipv6'])) {
                        $ips[] = (string) $rec['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    protected function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    protected function normalizeHnUsername(string $raw): string
    {
        $clean = ltrim(trim($raw), '@/');
        if (preg_match('/[?&]id=([a-zA-Z0-9_\-]+)/', $clean, $m)) {
            $clean = $m[1];
        }

        return preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $clean) ? $clean : '';
    }

    protected function cleanPersonName(string $raw): ?string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $raw));

        return $clean !== '' ? mb_substr($clean, 0, 120) : null;
    }

    protected function cleanCompanyName(string $raw): ?string
    {
        $clean = trim(ltrim($raw, '@'));

        return $clean !== '' ? mb_substr($clean, 0, 120) : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function emptyPayload(string $username): array
    {
        return [
            'username' => $username,
            'display_name' => null,
            'company' => null,
            'email' => null,
            'linkedin_url' => null,
            'x_url' => null,
            'github_url' => null,
            'website_url' => null,
            'bio_excerpt' => null,
            'sources' => [],
            'matched_lead_id' => null,
            'matched_person_id' => null,
            'matched_by' => null,
            'enriched_at' => now()->toIso8601String(),
        ];
    }
}
