<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Services\Treg\TregClient;

/**
 * On-demand internal research service to identify human decision makers (Founder, Owner, CEO,
 * Managing Director) behind a Facebook Business Page or company record so outreach targets
 * real buyers rather than a Page inbox managed by a receptionist/intern.
 */
class DecisionMakerResearchService
{
    /** @var array<int, string> */
    private const EXECUTIVE_TITLES = [
        'founder',
        'co-founder',
        'cofounder',
        'owner',
        'ceo',
        'chief executive',
        'managing director',
        'president',
        'principal',
        'partner',
        'director',
    ];

    public function __construct(
        private ?TregClient $treg = null,
    ) {}

    /**
     * Research candidate human decision makers for a business/page name and optional website/location.
     *
     * @return array{
     *     query: string,
     *     provider: ?string,
     *     candidates: array<int, array{
     *         name: string,
     *         title: ?string,
     *         linkedin_url: string,
     *         snippet: string,
     *         confidence: int,
     *         source_provider: string
     *     }>
     * }
     */
    public function findDecisionMakers(
        string $businessName,
        ?string $websiteUrl = null,
        ?string $location = null,
        ?int $teamId = null,
        int $limit = 5
    ): array {
        $cleanName = trim((string) preg_replace('/\s+/', ' ', $businessName));
        if ($cleanName === '') {
            return ['query' => '', 'provider' => null, 'candidates' => []];
        }

        $domain = $this->extractCleanDomain($websiteUrl);
        $queryParts = [
            'site:linkedin.com/in',
            '("Founder" OR "Co-Founder" OR "Owner" OR "CEO" OR "Managing Director")',
            '"'.str_replace('"', '', $cleanName).'"',
        ];
        if ($location !== null && trim($location) !== '') {
            $queryParts[] = '"'.str_replace('"', '', trim($location)).'"';
        }
        $query = implode(' ', $queryParts);

        $rawResults = [];
        $provider = null;

        $serperKey = trim((string) config('laravel-crm.opportunities.serper_api_key', ''));
        if ($serperKey !== '') {
            try {
                $response = Http::timeout(12)
                    ->withHeaders(['X-API-KEY' => $serperKey, 'Content-Type' => 'application/json'])
                    ->post('https://google.serper.dev/search', [
                        'q' => $query,
                        'num' => min(10, max(5, $limit * 2)),
                    ]);

                if ($response->successful()) {
                    $organic = $response->json('organic', []);
                    if (is_array($organic)) {
                        $rawResults = $organic;
                        $provider = 'serper';
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('DecisionMakerResearchService Serper lookup failed.', [
                    'business_name' => $cleanName,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($rawResults === []) {
            $treg = $this->treg ?? app(TregClient::class);
            if ($treg->isConfigured()) {
                try {
                    $tregRes = $treg->call('treg.google.serp.organic', [
                        'q' => $query,
                        'num' => min(10, max(5, $limit * 2)),
                    ], $teamId);
                    $organic = $tregRes['output']['results'] ?? $tregRes['output']['organic'] ?? [];
                    if (is_array($organic) && $organic !== []) {
                        $rawResults = $organic;
                        $provider = 'treg';
                    }
                } catch (\Throwable $e) {
                    Log::warning('DecisionMakerResearchService Treg SERP lookup failed.', [
                        'business_name' => $cleanName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $seenUrls = [];
        $candidates = [];
        $nameLower = mb_strtolower($cleanName, 'UTF-8');

        foreach ($rawResults as $row) {
            if (! is_array($row)) {
                continue;
            }
            $link = trim((string) ($row['link'] ?? $row['url'] ?? ''));
            $normalizedUrl = $this->normalizeLinkedinProfileUrl($link);
            if ($normalizedUrl === null || isset($seenUrls[$normalizedUrl])) {
                continue;
            }
            $seenUrls[$normalizedUrl] = true;

            $rawTitle = trim((string) ($row['title'] ?? ''));
            $snippet = trim((string) ($row['snippet'] ?? $row['description'] ?? ''));
            [$personName, $roleTitle] = $this->parseLinkedinResultTitle($rawTitle);

            if ($personName === '') {
                continue;
            }

            $haystack = mb_strtolower($rawTitle.' '.$snippet, 'UTF-8');
            $confidence = 40;

            if (str_contains($haystack, $nameLower)) {
                $confidence += 25;
            }
            if ($domain !== null && str_contains($haystack, $domain)) {
                $confidence += 15;
            }
            foreach (self::EXECUTIVE_TITLES as $execTitle) {
                if (str_contains($haystack, $execTitle)) {
                    $confidence += 20;
                    break;
                }
            }

            $candidates[] = [
                'name' => $personName,
                'title' => $roleTitle,
                'linkedin_url' => $normalizedUrl,
                'snippet' => mb_substr($snippet, 0, 280, 'UTF-8'),
                'confidence' => max(1, min(100, $confidence)),
                'source_provider' => $provider ?? 'serper',
            ];
        }

        usort($candidates, static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);

        return [
            'query' => $query,
            'provider' => $provider,
            'candidates' => array_slice($candidates, 0, max(1, $limit)),
        ];
    }

    /**
     * Convenience wrapper to research decision makers for an existing CRM Lead (e.g. a skipped Facebook Page).
     *
     * @return array{
     *     query: string,
     *     provider: ?string,
     *     candidates: array<int, array{
     *         name: string,
     *         title: ?string,
     *         linkedin_url: string,
     *         snippet: string,
     *         confidence: int,
     *         source_provider: string
     *     }>
     * }
     */
    public function findForLead(Lead $lead, ?string $pageNameOverride = null, ?string $websiteOverride = null, int $limit = 5): array
    {
        $businessName = trim((string) (
            $pageNameOverride
            ?: $lead->organisation?->name
            ?: $lead->title
            ?: $lead->person?->name
            ?: ''
        ));

        $website = $websiteOverride ?: $lead->organisation?->website_url;

        return $this->findDecisionMakers($businessName, $website, null, $lead->team_id, $limit);
    }

    /**
     * Promote a human-verified decision-maker candidate into a personal Lead ready for LinkedIn outreach.
     *
     * @param  array{name: string, title?: ?string, linkedin_url: string, snippet?: ?string}  $candidate
     */
    public function promoteCandidateToLead(array $candidate, Lead $sourceLead): Lead
    {
        $fullName = trim($candidate['name']);
        $parts = preg_split('/\s+/', $fullName, 2) ?: [$fullName];
        $firstName = $parts[0] ?? $fullName;
        $lastName = $parts[1] ?? null;

        $person = Person::create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $sourceLead->team_id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'title' => $candidate['title'] ?? null,
            'linkedin' => $candidate['linkedin_url'],
            'organisation_id' => $sourceLead->organisation_id,
            'user_owner_id' => $sourceLead->user_owner_id,
            'user_created_id' => $sourceLead->user_created_id,
        ]);

        return Lead::create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $sourceLead->team_id,
            'person_id' => $person->id,
            'organisation_id' => $sourceLead->organisation_id,
            'title' => trim($fullName.(! empty($candidate['title']) ? ' — '.$candidate['title'] : '')),
            'description' => 'Decision maker researched from '.$sourceLead->title.'. '.($candidate['snippet'] ?? ''),
            'user_owner_id' => $sourceLead->user_owner_id,
            'user_created_id' => $sourceLead->user_created_id,
        ]);
    }

    protected function normalizeLinkedinProfileUrl(string $url): ?string
    {
        if (preg_match('~https?://(?:[a-z0-9-]+\.)?linkedin\.com/in/([A-Za-z0-9\-_%]+)~i', $url, $m) !== 1) {
            return null;
        }

        return 'https://www.linkedin.com/in/'.trim($m[1], '/').'/';
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    protected function parseLinkedinResultTitle(string $rawTitle): array
    {
        $clean = trim((string) preg_replace('/\s*[\|\-–—]\s*LinkedIn.*$/i', '', $rawTitle));
        if ($clean === '') {
            return ['', null];
        }

        $segments = preg_split('/\s+[\-–—|]\s+/', $clean, 2);
        $name = trim((string) ($segments[0] ?? ''));
        $role = isset($segments[1]) ? trim((string) $segments[1]) : null;

        return [$name, $role !== '' ? $role : null];
    }

    protected function extractCleanDomain(?string $url): ?string
    {
        if (! $url || trim($url) === '') {
            return null;
        }
        $candidate = str_starts_with(strtolower(trim($url)), 'http') ? trim($url) : 'https://'.trim($url);
        $host = strtolower((string) parse_url($candidate, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host) ?? $host;

        return $host !== '' ? $host : null;
    }
}
