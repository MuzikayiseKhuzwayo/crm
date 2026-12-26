<?php

namespace VentureDrake\LaravelCrm\Services;

use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\LinkedinTemplate;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\Person;

class LinkedinMessageRenderer
{
    public const CONNECT_NOTE_MAX_LENGTH = 300;

    public const DM_MAX_LENGTH = 8000;

    /**
     * Render a template for a recipient, returning the final message string
     * enforced against LinkedIn character limits.
     */
    public function render(LinkedinTemplate $template, LinkedinCampaignRecipient $recipient): string
    {
        return $this->renderWithMetadata($template, $recipient)['body'];
    }

    /**
     * Render a template for a recipient and return character-limit metadata.
     *
     * @return array{
     *     body: string,
     *     truncated: bool,
     *     original_length: int,
     *     max_length: int
     * }
     */
    public function renderWithMetadata(LinkedinTemplate $template, LinkedinCampaignRecipient $recipient, ?int $spintaxSeed = null): array
    {
        $variables = $this->extractVariables($recipient);
        $seed = $spintaxSeed ?? $this->seedForRecipient($recipient, (string) $template->id);

        return $this->renderBody((string) $template->body, $variables, $template->type, $seed);
    }

    /**
     * Render an arbitrary template body string against variables and optional type limit.
     *
     * @param  array<string, string|null>  $variables
     * @return array{
     *     body: string,
     *     truncated: bool,
     *     original_length: int,
     *     max_length: int
     * }
     */
    public function renderBody(string $body, array $variables, ?string $type = null, ?int $spintaxSeed = null): array
    {
        $rendered = $body;
        $maxPasses = 4;

        // Resolve innermost {{var|fallback}} tokens first so nested placeholders like
        // {{phase_1_url|{{asset_url}}}} never terminate early on the inner closing braces.
        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $replaced = false;
            $next = (string) preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_]+)(?:\|((?:(?!\{\{|\}\}).)*))?\s*\}\}/s',
                function (array $matches) use ($variables, &$replaced): string {
                    $replaced = true;
                    $key = $matches[1];
                    $fallback = isset($matches[2]) ? trim($matches[2]) : '';
                    $value = isset($variables[$key]) ? trim((string) $variables[$key]) : '';

                    return $value !== '' ? $value : $fallback;
                },
                $rendered
            );

            $rendered = $next;
            if (! $replaced || ! str_contains($rendered, '{{')) {
                break;
            }
        }

        $rendered = $this->applySpintax($rendered, $spintaxSeed);
        $rendered = $this->normalizeWhitespace($rendered);
        $maxLength = $this->maxLengthForType($type);
        $originalLength = mb_strlen($rendered, 'UTF-8');

        if ($originalLength > $maxLength) {
            return [
                'body' => $this->truncate($rendered, $maxLength),
                'truncated' => true,
                'original_length' => $originalLength,
                'max_length' => $maxLength,
            ];
        }

        return [
            'body' => $rendered,
            'truncated' => false,
            'original_length' => $originalLength,
            'max_length' => $maxLength,
        ];
    }

    /**
     * Resolve Spintax groups like `{Hey|Hi|Hello}` after variable substitution.
     * Leaves single-braced non-spintax tokens (without `|`) untouched, supports nested
     * groups safely with a bounded iteration cap, and produces deterministic output when
     * `$seed` is provided.
     */
    public function applySpintax(string $text, ?int $seed = null): string
    {
        if (! str_contains($text, '{') || ! str_contains($text, '|')) {
            return $text;
        }

        $groupIndex = 0;
        $maxPasses = 8;

        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $replaced = false;

            $text = (string) preg_replace_callback(
                '/\{([^{}]*\|[^{}]*)\}/',
                function (array $matches) use ($seed, &$groupIndex, &$replaced): string {
                    $replaced = true;
                    $options = explode('|', $matches[1]);
                    $count = count($options);

                    if ($seed !== null) {
                        $hash = crc32($seed.':'.$groupIndex.':'.$matches[1]);
                        $idx = (int) (sprintf('%u', $hash) % $count);
                    } else {
                        $idx = random_int(0, $count - 1);
                    }

                    $groupIndex++;

                    return $options[$idx];
                },
                $text
            );

            if (! $replaced) {
                break;
            }
        }

        return $text;
    }

    public function seedForRecipient(LinkedinCampaignRecipient $recipient, string $salt = ''): int
    {
        $key = ($recipient->external_id ?: (string) $recipient->id).':'.$salt;

        return (int) sprintf('%u', crc32($key));
    }

    /**
     * Extract personalization variables from the recipient's Lead, Person, Organization, and opener.
     *
     * @return array<string, string>
     */
    public function extractVariables(LinkedinCampaignRecipient $recipient): array
    {
        $recipient->loadMissing(['campaign', 'lead.organization', 'lead.person', 'person.organization']);

        $lead = $recipient->lead;
        $person = $recipient->person ?? $lead?->person;
        $organization = $lead?->organization ?? $person?->organization;

        $firstName = trim((string) ($person?->first_name ?? ''));
        $lastName = trim((string) ($person?->last_name ?? ''));
        $fullName = trim((string) ($person?->name ?? trim($firstName.' '.$lastName)));
        $company = trim((string) ($organization?->name ?? ''));
        $title = $this->resolveTitle($person, $lead, $organization);
        $personalizedOpener = trim((string) ($recipient->personalized_opener ?? ''));

        $meta = is_array($recipient->metadata) ? $recipient->metadata : [];

        $variables = [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'full_name' => $fullName,
            'company' => $company,
            'title' => $title,
            'personalized_opener' => $personalizedOpener,
            'opportunity_snippet' => trim((string) ($meta['opportunity_snippet'] ?? '')),
            'discovered_post_url' => trim((string) ($meta['discovered_post_url'] ?? $meta['latest_post_url'] ?? '')),
            'commented_post_url' => trim((string) ($meta['commented_post_url'] ?? $meta['discovered_post_url'] ?? '')),
            'comment_reply_snippet' => trim((string) ($meta['last_comment_reply_snippet'] ?? '')),
            'hn_username' => trim((string) ($meta['hn_username'] ?? '')),
            'hn_thread_title' => trim((string) ($meta['hn_thread_title'] ?? '')),
            'hn_thread_url' => trim((string) ($meta['hn_thread_url'] ?? $meta['discovered_post_url'] ?? '')),
            'hn_comment_url' => trim((string) ($meta['hn_comment_url'] ?? '')),
            'hn_post_type' => trim((string) ($meta['hn_post_type'] ?? '')),
            'post_context_opener' => trim((string) ($meta['post_context_opener'] ?? $personalizedOpener)),
        ];

        return array_merge(
            $this->extractStepOverrideVariables($recipient),
            $variables,
            $this->extractAssetVariables($lead, $recipient)
        );
    }

    /**
     * Expose per-recipient bespoke copy overrides from metadata.step_overrides
     * (e.g. step_1_subject, step_1_body, step_1_dm) without shadowing core identity or asset keys.
     *
     * @return array<string, string>
     */
    protected function extractStepOverrideVariables(LinkedinCampaignRecipient $recipient): array
    {
        $metadata = is_array($recipient->metadata) ? $recipient->metadata : [];
        $overrides = $metadata['step_overrides'] ?? null;

        if (! is_array($overrides)) {
            return [];
        }

        $vars = [];
        foreach ($overrides as $key => $value) {
            if (! is_string($key) || ! preg_match('/^[a-zA-Z0-9_]+$/', $key)) {
                continue;
            }
            if (! is_string($value)) {
                continue;
            }
            $trimmed = trim($value);
            if ($trimmed !== '') {
                $vars[$key] = $trimmed;
            }
        }

        return $vars;
    }

    /**
     * Resolve per-lead (with shared-engine fallback) OutreachAsset portal URLs for
     * {{asset_url}}, {{phase_0_url}}..{{phase_7_url}}, and {{pre_meeting_*_url}}.
     *
     * @return array<string, string>
     */
    protected function extractAssetVariables(?Lead $lead, LinkedinCampaignRecipient $recipient): array
    {
        $urls = ['asset_url' => ''];

        if (! $lead) {
            return $urls;
        }

        $engine = (string) ($recipient->metadata['engine'] ?? '');
        $leadAssets = OutreachAsset::query()
            ->where('lead_id', $lead->id)
            ->where('status', OutreachAsset::STATUS_READY)
            ->get()
            ->keyBy('phase_key');

        $sharedAssets = $engine !== ''
            ? OutreachAsset::query()
                ->whereNull('lead_id')
                ->where('engine', strtolower($engine))
                ->where('status', OutreachAsset::STATUS_READY)
                ->get()
                ->keyBy('phase_key')
            : collect();

        $allPhaseKeys = array_merge(
            array_keys(OutreachAsset::OUTREACH_PHASES),
            array_keys(OutreachAsset::PRE_MEETING_PHASES)
        );

        foreach ($allPhaseKeys as $phaseKey) {
            /** @var OutreachAsset|null $asset */
            $asset = $leadAssets->get($phaseKey) ?? $sharedAssets->get($phaseKey);
            if (! $asset) {
                continue;
            }
            $url = $this->decorateAssetUrl($asset->publicUrl(), $recipient);
            $urls[$phaseKey.'_url'] = $url;
            if (preg_match('/^(phase_\d+)_/', $phaseKey, $m)) {
                $urls[$m[1].'_url'] = $url;
            }
            if ($urls['asset_url'] === '' && $phaseKey === 'phase_0_assessment') {
                $urls['asset_url'] = $url;
            }
        }

        if ($urls['asset_url'] === '' && $leadAssets->isNotEmpty()) {
            $urls['asset_url'] = $this->decorateAssetUrl($leadAssets->first()->publicUrl(), $recipient);
        }

        return $urls;
    }

    protected function decorateAssetUrl(string $baseUrl, LinkedinCampaignRecipient $recipient): string
    {
        $campaign = $recipient->campaign;
        $platform = strtolower(trim((string) ($recipient->platform ?: $campaign?->effectivePlatform() ?: '')));

        $params = array_filter([
            'c' => $campaign?->external_id ?: ($recipient->linkedin_campaign_id ? (string) $recipient->linkedin_campaign_id : null),
            'r' => $recipient->external_id ?: null,
            'src' => $platform !== '' ? $platform : null,
        ], static fn ($v) => is_string($v) && trim($v) !== '');

        if (empty($params)) {
            return $baseUrl;
        }

        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl.$separator.http_build_query($params);
    }

    public function maxLengthForType(?string $type): int
    {
        return match ($type) {
            LinkedinTemplate::TYPE_CONNECT_NOTE, 'connect' => self::CONNECT_NOTE_MAX_LENGTH,
            default => self::DM_MAX_LENGTH,
        };
    }

    protected function resolveTitle(?Person $person, ?Lead $lead, ?Organization $organization): string
    {
        $personTitle = trim((string) ($person?->title ?? ''));
        if ($personTitle !== '') {
            return $personTitle;
        }

        $leadTitle = trim((string) ($lead?->title ?? ''));
        if ($leadTitle === '') {
            return '';
        }

        $orgName = trim((string) ($organization?->name ?? ''));
        if ($orgName !== '' && str_starts_with(mb_strtolower($leadTitle, 'UTF-8'), mb_strtolower($orgName, 'UTF-8').' - ')) {
            return trim(mb_substr($leadTitle, mb_strlen($orgName, 'UTF-8') + 3, null, 'UTF-8'));
        }

        return $leadTitle;
    }

    protected function normalizeWhitespace(string $text): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [$text];
        $cleaned = array_map(static function (string $line): string {
            $line = (string) preg_replace('/[ \t]{2,}/', ' ', $line);

            return trim($line);
        }, $lines);

        return trim(implode("\n", $cleaned));
    }

    protected function truncate(string $text, int $maxLength): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return $text;
        }

        if ($maxLength <= 3) {
            return mb_substr($text, 0, $maxLength, 'UTF-8');
        }

        $slice = mb_substr($text, 0, $maxLength - 3, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');

        if ($lastSpace !== false && $lastSpace > (int) (($maxLength - 3) * 0.6)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }

        return rtrim($slice, " \t\n\r\0\x0B.,;:").'...';
    }
}
