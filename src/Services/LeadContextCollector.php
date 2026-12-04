<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Facades\Http;
use Throwable;
use VentureDrake\LaravelCrm\Models\Lead;

class LeadContextCollector
{
    /**
     * Collect structured CRM context plus optional fast, deterministic OSINT signals
     * (DNS MX/SPF/DMARC + lightweight HTML pixel/form inspection) for a Lead.
     *
     * @return array<string, mixed>
     */
    public function collect(Lead $lead, bool $probeWebsite = true): array
    {
        $lead->loadMissing(['person.emails', 'person.phones', 'organization', 'leadSource', 'pipelineStage', 'labels']);

        $person = $lead->person;
        $org = $lead->organization;

        $website = $this->extractWebsite($lead, $org?->description);
        $domain = $this->extractDomain($website);

        $context = [
            'lead_external_id' => $lead->external_id,
            'lead_title' => (string) ($lead->title ?? ''),
            'lead_description' => (string) ($lead->description ?? ''),
            'pipeline_stage' => (string) ($lead->pipelineStage?->name ?? 'Cold Prospect'),
            'lead_source' => (string) ($lead->leadSource?->name ?? ''),
            'labels' => $lead->labels->pluck('name')->values()->all(),
            'person_name' => trim((string) (($person?->first_name ?? '').' '.($person?->last_name ?? ''))),
            'first_name' => trim((string) ($person?->first_name ?? '')),
            'role' => trim((string) ($person?->title ?? '')),
            'company' => trim((string) ($org?->name ?? $lead->title ?? '')),
            'email' => (string) ($person?->emails->first()?->address ?? ''),
            'phone' => (string) ($person?->phones->first()?->number ?? ''),
            'website' => $website,
            'domain' => $domain,
            'socials' => array_filter([
                'linkedin' => $lead->linkedin_url,
                'skool' => $lead->skool_url,
                'instagram' => $lead->instagram_url,
                'facebook' => $lead->facebook_url,
                'x' => $lead->x_url,
            ]),
            'osint' => null,
        ];

        if ($probeWebsite && $website !== '') {
            $context['osint'] = $this->probeSiteAndDns($website, $domain);
        }

        return $context;
    }

    public function inferEngine(Lead $lead): string
    {
        $haystack = strtolower(trim(
            ($lead->leadSource?->name ?? '').' '.
            ($lead->description ?? '').' '.
            $lead->labels->pluck('name')->implode(' ')
        ));

        if (str_contains($haystack, 'dental') || str_contains($haystack, 'dentist') || str_contains($haystack, 'clinic')) {
            return 'dental';
        }
        if (str_contains($haystack, 'property') || str_contains($haystack, 'real estate') || str_contains($haystack, 'agency')) {
            return 'property';
        }
        if (str_contains($haystack, 'creator') || str_contains($haystack, 'skool')) {
            return 'creators';
        }

        return 'general';
    }

    protected function extractWebsite(Lead $lead, ?string $orgDescription): string
    {
        $sources = [(string) $orgDescription, (string) ($lead->description ?? '')];
        foreach ($sources as $text) {
            if (preg_match('#Website:\s*(https?://[^\s|]+)#i', $text, $m)) {
                return trim($m[1]);
            }
            if (preg_match('#(https?://(?!(?:www\.)?(?:linkedin|facebook|instagram|skool|x|twitter)\.com)[^\s|<>"]+)#i', $text, $m)) {
                return rtrim(trim($m[1]), '.,;)');
            }
        }

        return '';
    }

    protected function extractDomain(string $website): string
    {
        if ($website === '') {
            return '';
        }
        $host = parse_url($website, PHP_URL_HOST);

        return is_string($host) ? strtolower(preg_replace('/^www\./i', '', $host)) : '';
    }

    /**
     * @return array<string, mixed>
     */
    protected function probeSiteAndDns(string $website, string $domain): array
    {
        $signals = [
            'http_status' => null,
            'page_title' => null,
            'has_ga4' => false,
            'has_gtm' => false,
            'has_meta_pixel' => false,
            'has_whatsapp_link' => false,
            'has_booking_link' => false,
            'dns_has_mx' => null,
            'dns_has_spf' => null,
            'dns_has_dmarc' => null,
        ];

        try {
            $resp = Http::timeout(5)
                ->withHeaders(['User-Agent' => 'TechfusionAutomataAudit/1.0'])
                ->get($website);
            $signals['http_status'] = $resp->status();
            $body = substr($resp->body(), 0, 200_000);

            if (preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m)) {
                $signals['page_title'] = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'));
            }
            $signals['has_ga4'] = (bool) preg_match('/G-[A-Z0-9]{6,}|gtag\(/i', $body);
            $signals['has_gtm'] = (bool) preg_match('/GTM-[A-Z0-9]{4,}/i', $body);
            $signals['has_meta_pixel'] = (bool) preg_match('/fbq\(|connect\.facebook\.net/i', $body);
            $signals['has_whatsapp_link'] = (bool) preg_match('/wa\.me|api\.whatsapp\.com/i', $body);
            $signals['has_booking_link'] = (bool) preg_match('/calendly\.com|cal\.com|acuityscheduling|book-online/i', $body);
        } catch (Throwable) {
            // Non-fatal: keep partial signals when target site blocks or times out.
        }

        if ($domain !== '' && function_exists('dns_get_record')) {
            try {
                $mx = @dns_get_record($domain, DNS_MX);
                $signals['dns_has_mx'] = is_array($mx) && count($mx) > 0;

                $txt = @dns_get_record($domain, DNS_TXT);
                $txtStrings = is_array($txt) ? array_map(fn ($r) => (string) ($r['txt'] ?? ''), $txt) : [];
                $signals['dns_has_spf'] = collect($txtStrings)->contains(fn ($t) => str_contains(strtolower($t), 'v=spf1'));

                $dmarc = @dns_get_record('_dmarc.'.$domain, DNS_TXT);
                $dmarcStrings = is_array($dmarc) ? array_map(fn ($r) => (string) ($r['txt'] ?? ''), $dmarc) : [];
                $signals['dns_has_dmarc'] = collect($dmarcStrings)->contains(fn ($t) => str_contains(strtolower($t), 'v=dmarc1'));
            } catch (Throwable) {
                // Non-fatal DNS lookup failure.
            }
        }

        return $signals;
    }
}
