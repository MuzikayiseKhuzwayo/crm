<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use Throwable;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class LeadCampaignClassifierService
{
    /** @var array<int, string> */
    protected const NON_QUEUEABLE_STAGES = [
        'replied',
        'nurture',
        'engaged',
        'qualified',
        'call scheduled',
        'call booked',
        'meeting',
        'demo',
        'proposal',
        'closed won',
        'closed lost',
        'lost',
        'disqualif',
        'not qualified',
        'not interested',
    ];

    /**
     * Ensure a Lead belongs to at least one outreach campaign.
     * Never queues fallen_off, disqualified, standby, already-progressed, or missing-handle leads —
     * they are enrolled as `skipped` with `next_action_at = null` so they are tracked without being messaged.
     */
    public function ensureLeadAssigned(Lead $lead, ?Collection $campaigns = null): ?LinkedinCampaignRecipient
    {
        if (! $this->tablesReady()) {
            return null;
        }

        $existing = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('lead_id', $lead->id)
            ->first();

        if ($existing) {
            if (in_array((string) $lead->relay_status, ['fallen_off', 'disqualified'], true)) {
                $this->suppressNonActiveRecipientsForLead($lead);
            }

            return $existing;
        }

        $lead->loadMissing(['leadSource', 'pipelineStage', 'organization', 'person']);

        $availableCampaigns = $campaigns ?? $this->loadCampaignsForTeam($lead->team_id);
        if ($availableCampaigns->isEmpty()) {
            return null;
        }

        $campaign = $this->classifyCampaign($lead, $availableCampaigns);
        if (! $campaign) {
            return null;
        }

        $platform = strtolower((string) ($campaign->effectivePlatform() ?: LinkedinCampaign::PLATFORM_LINKEDIN));
        $profileUrl = $this->resolveProfileUrlForPlatform($lead, $platform);
        $normalizedHandle = $profileUrl !== ''
            ? $this->normalizeHandleForPlatform($profileUrl, $platform)
            : null;

        [$status, $skipCode, $skipMessage] = $this->determineInitialStatus($lead, $profileUrl);

        $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)->create([
            'external_id' => Uuid::uuid4()->toString(),
            'team_id' => $lead->team_id ?? $campaign->team_id,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'person_id' => $lead->person_id,
            'platform' => $platform,
            'linkedin_url' => $platform === LinkedinCampaign::PLATFORM_LINKEDIN ? $profileUrl : ($lead->linkedin ?: ''),
            'profile_url' => $profileUrl !== '' ? $profileUrl : null,
            'normalized_linkedin_slug' => $platform === LinkedinCampaign::PLATFORM_LINKEDIN ? $normalizedHandle : null,
            'normalized_handle' => $normalizedHandle,
            'status' => $status,
            'current_step' => 0,
            'next_action_at' => $status === LinkedinCampaignRecipient::STATUS_QUEUED ? now() : null,
            'last_error_code' => $skipCode,
            'last_error_message' => $skipMessage,
            'metadata' => [
                'auto_assigned_at' => now()->toIso8601String(),
                'auto_assigned_reason' => $skipCode ?? 'active_cold_prospect',
            ],
        ]);

        try {
            $campaign->increment('total_recipients');
        } catch (Throwable) {
            // Non-fatal if counter column is unavailable.
        }

        return $recipient;
    }

    /**
     * Immediately pull any queued/in-sequence recipients for a fallen_off or disqualified lead
     * out of the outreach queue so they are never messaged.
     */
    public function suppressNonActiveRecipientsForLead(Lead $lead): int
    {
        if (! $this->tablesReady()) {
            return 0;
        }

        $relayStatus = strtolower(trim((string) ($lead->relay_status ?? '')));
        if (! in_array($relayStatus, ['fallen_off', 'disqualified'], true)) {
            return 0;
        }

        $message = $relayStatus === 'fallen_off'
            ? 'Lead is fallen_off; enrolled for tracking only and excluded from outreach queue.'
            : 'Lead is disqualified; enrolled for tracking only and excluded from outreach queue.';

        return LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('lead_id', $lead->id)
            ->whereIn('status', [
                LinkedinCampaignRecipient::STATUS_QUEUED,
                LinkedinCampaignRecipient::STATUS_CONNECT_SENT,
                LinkedinCampaignRecipient::STATUS_CONNECTED,
                LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                LinkedinCampaignRecipient::STATUS_AWAITING_COMMENT_REPLY,
            ])
            ->update([
                'status' => LinkedinCampaignRecipient::STATUS_SKIPPED,
                'next_action_at' => null,
                'lease_token' => null,
                'leased_at' => null,
                'lease_expires_at' => null,
                'worker_id' => null,
                'last_error_code' => $relayStatus,
                'last_error_message' => $message,
            ]);
    }

    /**
     * Deterministically classify a Lead into the best-matching campaign from the team's catalog.
     *
     * @param  Collection<int, LinkedinCampaign>  $campaigns
     */
    public function classifyCampaign(Lead $lead, Collection $campaigns): ?LinkedinCampaign
    {
        if ($campaigns->isEmpty()) {
            return null;
        }

        $source = strtolower(trim((string) ($lead->leadSource?->name ?? '')));
        $haystack = strtolower(trim(implode(' ', array_filter([
            $lead->title,
            $lead->organization?->name,
            $lead->person?->title,
            mb_substr((string) ($lead->description ?? ''), 0, 400),
        ]))));

        // 1. Source-specific multi-channel campaigns
        if (str_contains($source, 'dental')) {
            return $this->pickChannelCampaign($campaigns, 'dental', $lead, ['facebook', 'instagram', 'linkedin']);
        }

        if (str_contains($source, 'property')) {
            return $this->pickChannelCampaign($campaigns, 'property', $lead, ['facebook', 'instagram', 'linkedin']);
        }

        if (str_contains($source, 'creator') || str_contains($source, 'skool')) {
            return $this->pickChannelCampaign($campaigns, 'creators', $lead, ['skool', 'instagram', 'facebook', 'x', 'linkedin']);
        }

        if (str_contains($source, 'hyperstition') || str_contains($source, 'crypto') || str_contains($source, 'streamer')) {
            return $this->pickChannelCampaign($campaigns, 'hyperstition', $lead, ['x', 'linkedin']);
        }

        // 2. Dubstrata V4 (Quant / Institutional Finance / Crypto Prop / DeFi Infra)
        $isDubstrata = $this->matchesAny($haystack, [
            'quant', 'quantitative', 'systematic', 'hedge fund', 'prop desk', 'prop trading',
            'derivatives', 'etf', 'cta', 'futures', 'portfolio manager', 'asset management',
            'investment management', 'market maker', 'microstructure', 'defi', 'perps',
            'perpetual', 'crypto trading', 'algo trading', 'algorithmic trading', 'trading desk',
            'alpha research', 'trading firm', 'capital management', 'securities', 'fx trading',
            'commodity trader', 'commodities trading',
        ]) || str_contains($source, 'institutional');

        if ($isDubstrata) {
            if ($this->matchesAny($haystack, ['crypto', 'perp', 'defi', 'web3', 'blockchain', 'exchange', 'market maker', 'microstructure', 'prop desk', 'digital asset', 'binance', 'huobi', 'okx', 'bybit'])) {
                if ($c = $this->findCampaignByNameFragments($campaigns, ['dubstrata', 'crypto'])) {
                    return $c;
                }
            }

            if ($this->matchesAny($haystack, ['vault', 'protocol', 'quant platform', 'trading infra', 'quantitative developer', 'quant dev', 'execution engine', 'infra'])) {
                if ($c = $this->findCampaignByNameFragments($campaigns, ['dubstrata', 'infra'])) {
                    return $c;
                }
            }

            if ($this->matchesAny($haystack, ['systematic macro', 'macro', 'futures', 'cta', 'commodity', 'commodities', 'rates', 'fx'])) {
                if ($c = $this->findCampaignByNameFragments($campaigns, ['dubstrata', 'macro'])) {
                    return $c;
                }
            }

            if ($c = $this->findCampaignByNameFragments($campaigns, ['dubstrata', 'institutional'])) {
                return $c;
            }
        }

        // 3. Techfusion Automata (Enterprise B2B: Procurement, Ops, IT/Digital, Founders/Commercial)
        if ($this->matchesAny($haystack, ['procurement', 'sourcing', 'supply chain', 'purchasing', 'vendor', 'logistics', 'freight', 'inventory', 'buyer'])) {
            if ($c = $this->findCampaignByNameFragments($campaigns, ['techfusion automata', 'procurement'])) {
                return $c;
            }
        }

        if ($this->matchesAny($haystack, ['operations', 'workflow', 'process', 'manufacturing', 'plant', 'quality', 'q.c', 'production', 'coo', 'project manager', 'coordinator', 'general manager'])) {
            if ($c = $this->findCampaignByNameFragments($campaigns, ['techfusion automata', 'operations'])) {
                return $c;
            }
        }

        if ($this->matchesAny($haystack, ['digital transformation', 'information technology', 'chief technology', 'chief information', 'technology', 'head of it', 'it director', 'it manager', ' it ', 'cto', 'cio', 'software', 'engineering', 'full stack', 'php', 'developer', 'technical', 'devops', 'data', 'ai ', 'automation', 'cloud', 'cyber', 'infrastructure', 'systems', 'telecom'])) {
            if ($c = $this->findCampaignByNameFragments($campaigns, ['techfusion automata', 'digital transformation'])) {
                return $c;
            }
        }

        if ($c = $this->findCampaignByNameFragments($campaigns, ['techfusion automata', 'founders'])) {
            return $c;
        }

        // 4. Generic fallback: first campaign matching a platform the lead has, else first campaign
        foreach (['linkedin', 'facebook', 'instagram', 'x', 'skool'] as $platform) {
            if ($this->resolveProfileUrlForPlatform($lead, $platform) !== '') {
                $match = $campaigns->first(fn (LinkedinCampaign $c): bool => strtolower((string) $c->effectivePlatform()) === $platform);
                if ($match) {
                    return $match;
                }
            }
        }

        return $campaigns->first();
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    protected function determineInitialStatus(Lead $lead, string $profileUrl): array
    {
        $relayStatus = strtolower(trim((string) ($lead->relay_status ?? '')));
        if ($relayStatus === 'fallen_off') {
            return [
                LinkedinCampaignRecipient::STATUS_SKIPPED,
                'fallen_off',
                'Lead is fallen_off; enrolled for tracking only and excluded from outreach queue.',
            ];
        }

        if ($relayStatus === 'disqualified') {
            return [
                LinkedinCampaignRecipient::STATUS_SKIPPED,
                'disqualified',
                'Lead is disqualified; enrolled for tracking only and excluded from outreach queue.',
            ];
        }

        if ($relayStatus === 'standby') {
            return [
                LinkedinCampaignRecipient::STATUS_SKIPPED,
                'relay_standby',
                'Lead is on account relay standby; enrolled for tracking only until activated.',
            ];
        }

        if ($relayStatus === 'engaged') {
            return [
                LinkedinCampaignRecipient::STATUS_SKIPPED,
                'already_engaged',
                'Lead is already engaged; enrolled for tracking only without cold outreach.',
            ];
        }

        $stageName = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
        if ($stageName !== '') {
            foreach (self::NON_QUEUEABLE_STAGES as $needle) {
                if (str_contains($stageName, $needle)) {
                    return [
                        LinkedinCampaignRecipient::STATUS_SKIPPED,
                        'non_queueable_stage',
                        "Lead is in stage '{$lead->pipelineStage->name}'; enrolled for tracking only.",
                    ];
                }
            }
        }

        if ($profileUrl === '') {
            return [
                LinkedinCampaignRecipient::STATUS_SKIPPED,
                'missing_profile_url',
                'Lead has no social profile URL for this campaign platform; enrolled for tracking only.',
            ];
        }

        return [LinkedinCampaignRecipient::STATUS_QUEUED, null, null];
    }

    /**
     * @param  Collection<int, LinkedinCampaign>  $campaigns
     * @param  array<int, string>  $preferredPlatforms
     */
    protected function pickChannelCampaign(
        Collection $campaigns,
        string $nameFragment,
        Lead $lead,
        array $preferredPlatforms
    ): ?LinkedinCampaign {
        $matching = $campaigns->filter(
            fn (LinkedinCampaign $c): bool => str_contains(strtolower((string) $c->name), $nameFragment)
        );

        if ($matching->isEmpty()) {
            return null;
        }

        foreach ($preferredPlatforms as $platform) {
            if ($this->resolveProfileUrlForPlatform($lead, $platform) !== '') {
                $byPlatform = $matching->first(fn (LinkedinCampaign $c): bool => strtolower((string) $c->effectivePlatform()) === $platform);
                if ($byPlatform) {
                    return $byPlatform;
                }
            }
        }

        // Default to LinkedIn variant if present, else first matching campaign in the family.
        return $matching->first(fn (LinkedinCampaign $c): bool => strtolower((string) $c->effectivePlatform()) === LinkedinCampaign::PLATFORM_LINKEDIN)
            ?? $matching->first();
    }

    /**
     * @param  Collection<int, LinkedinCampaign>  $campaigns
     * @param  array<int, string>  $fragments
     */
    protected function findCampaignByNameFragments(Collection $campaigns, array $fragments): ?LinkedinCampaign
    {
        return $campaigns->first(function (LinkedinCampaign $c) use ($fragments): bool {
            $name = strtolower((string) $c->name);
            foreach ($fragments as $fragment) {
                if (! str_contains($name, $fragment)) {
                    return false;
                }
            }

            return true;
        });
    }

    protected function resolveProfileUrlForPlatform(Lead $lead, string $platform): string
    {
        $raw = match ($platform) {
            LinkedinCampaign::PLATFORM_LINKEDIN => $lead->linkedin,
            LinkedinCampaign::PLATFORM_INSTAGRAM => $lead->instagram,
            LinkedinCampaign::PLATFORM_FACEBOOK => $lead->facebook,
            LinkedinCampaign::PLATFORM_X => $lead->x_handle ?: $lead->twitter,
            LinkedinCampaign::PLATFORM_SKOOL => $lead->skool,
            default => $lead->linkedin,
        };

        $trimmed = trim((string) ($raw ?? ''));
        if ($trimmed === '' || preg_match('/^(?:name|thread|urn):/i', $trimmed) === 1) {
            return '';
        }

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && LinkedinCampaignRecipient::normalizeLinkedinUrl($trimmed) === null) {
            return '';
        }

        return $trimmed;
    }

    protected function normalizeHandleForPlatform(string $url, string $platform): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            if (preg_match('#linkedin\.com/in/([^/?\#]+)#i', $trimmed, $m) === 1) {
                return strtolower(urldecode(trim($m[1], '/')));
            }
        }

        $path = parse_url($trimmed, PHP_URL_PATH);
        if (is_string($path) && trim($path, '/') !== '') {
            $parts = explode('/', trim($path, '/'));

            return strtolower((string) end($parts));
        }

        return strtolower(ltrim($trimmed, '@'));
    }

    /**
     * @param  array<int, string>  $keywords
     */
    protected function matchesAny(string $haystack, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, LinkedinCampaign>
     */
    public function loadCampaignsForTeam(?int $teamId): Collection
    {
        $query = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->orderBy('id', 'asc');

        if ($teamId !== null) {
            $scoped = (clone $query)->where('team_id', $teamId)->get();
            if ($scoped->isNotEmpty()) {
                return $scoped;
            }

            return (clone $query)->whereNull('team_id')->get();
        }

        return $query->get();
    }

    protected function tablesReady(): bool
    {
        try {
            return Schema::hasTable((new LinkedinCampaign)->getTable())
                && Schema::hasTable((new LinkedinCampaignRecipient)->getTable());
        } catch (Throwable) {
            return false;
        }
    }
}
