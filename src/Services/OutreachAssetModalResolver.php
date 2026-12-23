<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Throwable;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachAssetModalResolver
{
    public const DEFAULT_DELAY_SECONDS = 10;

    public const DEFAULT_BOOKING_URL = 'https://calendly.com/muzikhuzwayo-techfusion-ventures/30min';

    public function __construct(
        private ?OutreachAssetThemeResolver $themeResolver = null,
        private ?OutreachAssetBlueprintRegistry $blueprintRegistry = null
    ) {
        $this->themeResolver = $themeResolver ?? new OutreachAssetThemeResolver;
        $this->blueprintRegistry = $blueprintRegistry ?? new OutreachAssetBlueprintRegistry;
    }

    /**
     * Resolve campaign, recipient, brand metadata, theme tokens, booking URL, and campaign-dependent
     * anti-selling modal configuration for an OutreachAsset portal view.
     *
     * @return array{
     *     campaign: ?LinkedinCampaign,
     *     recipient: ?LinkedinCampaignRecipient,
     *     engine: string,
     *     brand_persona: string,
     *     brand_name: string,
     *     brand_subtitle: string,
     *     brand_footer_left: string,
     *     brand_email: string,
     *     logo_url: ?string,
     *     booking_url: string,
     *     topbar_cta: string,
     *     delay_seconds: int,
     *     eyebrow: string,
     *     hook: string,
     *     body: string,
     *     cta: string,
     *     reassurance: string,
     *     theme: array<string, mixed>,
     *     blueprint: ?array<string, mixed>
     * }
     */
    public function resolve(OutreachAsset $asset, ?Request $request = null, ?LinkedinCampaign $campaignOverride = null): array
    {
        $recipient = $this->resolveRecipient($request);
        $campaign = $campaignOverride ?? $this->resolveCampaign($asset, $request, $recipient);

        $brandPersona = strtolower(trim((string) (
            $campaign?->brand_persona
            ?: $asset->brand_persona
            ?: ''
        )));

        $blueprint = $this->blueprintRegistry->resolveForCampaign($campaign);
        $engine = $this->resolveEngine($asset, $campaign, $recipient, $brandPersona);
        $theme = $this->themeResolver->resolve($campaign, $asset, null, $blueprint);

        $defaults = is_array($blueprint['modal_defaults'] ?? null)
            ? $blueprint['modal_defaults']
            : $this->defaultCopyForProfile($engine, $brandPersona);

        $contentModal = is_array($asset->content_json['modal'] ?? null) ? $asset->content_json['modal'] : [];

        $eyebrow = $this->firstNonEmpty([
            $campaign?->asset_modal_eyebrow,
            $contentModal['eyebrow'] ?? null,
            $defaults['eyebrow'],
        ]);

        $hook = $this->firstNonEmpty([
            $campaign?->asset_modal_hook,
            $contentModal['hook'] ?? null,
            $defaults['hook'],
        ]);

        $body = $this->firstNonEmpty([
            $campaign?->asset_modal_body,
            $contentModal['body'] ?? null,
            $defaults['body'],
        ]);

        $cta = $this->firstNonEmpty([
            $campaign?->asset_modal_cta,
            $contentModal['cta'] ?? null,
            $defaults['cta'],
        ]);

        $reassurance = $this->firstNonEmpty([
            $campaign?->asset_modal_reassurance,
            $contentModal['reassurance'] ?? null,
            $defaults['reassurance'],
        ]);

        $delaySeconds = $this->resolveDelaySeconds($campaign, $contentModal);
        $bookingUrl = $theme['booking_url'] !== '' ? $theme['booking_url'] : $this->resolveBookingUrl($asset, $campaign);

        return [
            'campaign' => $campaign,
            'recipient' => $recipient,
            'engine' => $engine,
            'brand_persona' => $brandPersona,
            'brand_name' => $theme['brand_name'],
            'brand_subtitle' => $theme['brand_subtitle'],
            'brand_footer_left' => $theme['brand_footer_left'],
            'brand_email' => $theme['brand_email'],
            'logo_url' => $theme['logo_url'],
            'booking_url' => $bookingUrl,
            'topbar_cta' => $cta,
            'delay_seconds' => $delaySeconds,
            'eyebrow' => $eyebrow,
            'hook' => $hook,
            'body' => $body,
            'cta' => $cta,
            'reassurance' => $reassurance,
            'theme' => $theme,
            'blueprint' => $blueprint,
        ];
    }

    protected function resolveRecipient(?Request $request): ?LinkedinCampaignRecipient
    {
        if (! $request) {
            return null;
        }

        $recipientParam = trim((string) $request->query('r', ''));
        if ($recipientParam === '') {
            return null;
        }

        try {
            return LinkedinCampaignRecipient::query()
                ->withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('external_id', $recipientParam)
                ->first();
        } catch (Throwable) {
            return null;
        }
    }

    protected function resolveCampaign(
        OutreachAsset $asset,
        ?Request $request,
        ?LinkedinCampaignRecipient $recipient
    ): ?LinkedinCampaign {
        if ($request) {
            $campaignParam = trim((string) $request->query('c', ''));
            if ($campaignParam !== '') {
                $found = $this->findCampaignByIdentifier($campaignParam);
                if ($found) {
                    return $found;
                }
            }
        }

        if ($recipient && $recipient->linkedin_campaign_id) {
            $found = $this->findCampaignById((int) $recipient->linkedin_campaign_id);
            if ($found) {
                return $found;
            }
        }

        if ($asset->linkedin_campaign_id) {
            $found = $this->findCampaignById((int) $asset->linkedin_campaign_id);
            if ($found) {
                return $found;
            }
        }

        if ($asset->lead_id) {
            try {
                $latestRecipient = LinkedinCampaignRecipient::query()
                    ->withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('lead_id', $asset->lead_id)
                    ->whereNotNull('linkedin_campaign_id')
                    ->latest('id')
                    ->first();

                if ($latestRecipient && $latestRecipient->linkedin_campaign_id) {
                    return $this->findCampaignById((int) $latestRecipient->linkedin_campaign_id);
                }
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    protected function findCampaignByIdentifier(string $identifier): ?LinkedinCampaign
    {
        try {
            $query = LinkedinCampaign::query()->withoutGlobalScope(BelongsToTeamsScope::class);

            if (ctype_digit($identifier)) {
                return $query->where('id', (int) $identifier)->first();
            }

            return $query->where('external_id', $identifier)->first();
        } catch (Throwable) {
            return null;
        }
    }

    protected function findCampaignById(int $id): ?LinkedinCampaign
    {
        try {
            return LinkedinCampaign::query()
                ->withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('id', $id)
                ->first();
        } catch (Throwable) {
            return null;
        }
    }

    protected function resolveEngine(
        OutreachAsset $asset,
        ?LinkedinCampaign $campaign,
        ?LinkedinCampaignRecipient $recipient,
        string $brandPersona
    ): string {
        if ($brandPersona === LinkedinCampaign::PERSONA_DUBSTRATA) {
            return 'dubstrata';
        }

        $recipientEngine = strtolower(trim((string) ($recipient?->metadata['engine'] ?? '')));
        if ($recipientEngine !== '' && $recipientEngine !== 'general') {
            return $recipientEngine;
        }

        $campaignHaystack = strtolower(trim((string) ($campaign?->name ?? '').' '.(string) ($campaign?->account_key ?? '')));
        if ($campaignHaystack !== '') {
            if (str_contains($campaignHaystack, 'dubstrata') || str_contains($campaignHaystack, 'quant')) {
                return 'dubstrata';
            }
            if (str_contains($campaignHaystack, 'dental') || str_contains($campaignHaystack, 'dentist') || str_contains($campaignHaystack, 'clinic')) {
                return 'dental';
            }
            if (str_contains($campaignHaystack, 'property') || str_contains($campaignHaystack, 'real estate') || str_contains($campaignHaystack, 'realty')) {
                return 'property';
            }
            if (str_contains($campaignHaystack, 'creator') || str_contains($campaignHaystack, 'skool')) {
                return 'creators';
            }
        }

        $assetEngine = strtolower(trim((string) ($asset->engine ?? 'general')));

        return $assetEngine !== '' ? $assetEngine : 'general';
    }

    protected function resolveBookingUrl(OutreachAsset $asset, ?LinkedinCampaign $campaign): string
    {
        $campaignUrl = trim((string) ($campaign?->reply_booking_url ?? ''));
        if ($campaignUrl !== '') {
            return $campaignUrl;
        }

        $assetUrl = trim((string) ($asset->content_json['booking_url'] ?? ''));
        if ($assetUrl !== '') {
            return $assetUrl;
        }

        $settingUrl = $this->settingBookingUrl($campaign?->team_id ?? $asset->team_id);
        if ($settingUrl !== '') {
            return $settingUrl;
        }

        return (string) config('laravel-crm.outreach_assets.booking_url', self::DEFAULT_BOOKING_URL);
    }

    protected function settingBookingUrl(?int $teamId): string
    {
        try {
            $table = (new Setting)->getTable();
            if (! Schema::hasTable($table)) {
                return '';
            }

            $query = Setting::query()
                ->withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('name', 'outreach_reply_booking_url');

            if ($teamId !== null) {
                $teamRow = (clone $query)->where('team_id', $teamId)->first();
                if ($teamRow && trim((string) $teamRow->value) !== '') {
                    return trim((string) $teamRow->value);
                }
            }

            $globalRow = $query->where('global', 1)->first() ?? $query->first();

            return $globalRow ? trim((string) $globalRow->value) : '';
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @param  array<string, mixed>  $contentModal
     */
    protected function resolveDelaySeconds(?LinkedinCampaign $campaign, array $contentModal): int
    {
        $raw = $campaign?->asset_modal_delay_seconds ?? ($contentModal['delay_seconds'] ?? null);
        if ($raw === null || $raw === '') {
            return self::DEFAULT_DELAY_SECONDS;
        }

        return max(1, min(120, (int) $raw));
    }

    /**
     * @return array{eyebrow: string, hook: string, body: string, cta: string, reassurance: string}
     */
    protected function defaultCopyForProfile(string $engine, string $brandPersona): array
    {
        if ($brandPersona === LinkedinCampaign::PERSONA_DUBSTRATA || $engine === 'dubstrata') {
            return [
                'eyebrow' => 'Hold on — before your research desk ingests raw prediction feeds',
                'hook' => 'Don\'t buy another raw data feed — and don\'t onboard a vendor yet.',
                'body' => 'Most systematic desks lose months cleaning Sybil clusters, wash-trade artifacts, and lookahead bias out of raw prediction orderbooks. Take 15 minutes on a technical screen share — no sales deck. We\'ll inspect one of your target event pipelines, walk through our bi-temporal zero-lookahead Parquet schema, and hand you the data-quality benchmark notes either way.',
                'cta' => 'Schedule 15-Min Technical Walkthrough',
                'reassurance' => 'Engineer-to-engineer · Zero sales deck · Keep the schema benchmark notes either way',
            ];
        }

        return match ($engine) {
            'property' => [
                'eyebrow' => 'Wait — before you spend another euro on Meta ads',
                'hook' => 'Stop buying more Meta clicks — and don\'t hire another advisor.',
                'body' => 'Most cross-border agencies pour budget into new campaigns while 60–95% of paid buyers quietly book with whichever competitor replies first on WhatsApp. Take 15 minutes on a live screen share — no slide deck, no generic pitch. We\'ll inspect your exact enquiry path live, hand you the 10-minute fix order your team can run today, and show how sub-60s multi-language triage plugs into your existing CRM.',
                'cta' => 'Book 15-Min Live Walkthrough',
                'reassurance' => 'Zero pitch deck · Keep the architecture notes either way · Written performance guarantee if we build',
            ],
            'dental' => [
                'eyebrow' => 'Wait — before you spend another dollar on patient ads',
                'hook' => 'Don\'t buy more patient ads — and don\'t replace your practice software.',
                'body' => '97.5% of paid-ad dental clinics miss the 15-minute response window while patients scroll to the next clinic. Take 15 minutes with us live — no slide deck. We\'ll test your after-hours enquiry path on screen, hand you the recovery playbook, and show how our sub-60s AI coordinator adds at least +10% booked consultations in 30 days (backed by a written 100% money-back guarantee).',
                'cta' => 'Book 15-Min Live Walkthrough',
                'reassurance' => 'Zero front-desk disruption · Keep the fix sheet either way · +10% in 30 days written guarantee',
            ],
            'creators' => [
                'eyebrow' => 'Wait — before you film another batch of content',
                'hook' => 'Don\'t post more content — and don\'t hire another setter yet.',
                'body' => 'Most high-ticket communities and creator offers bleed warm members in DMs and onboarding while chasing more top-of-funnel reach. Take 15 minutes on a live screen share — no pitch deck. We\'ll audit your member intake and DM handoff live, give you the exact 10-minute leak fix order, and show how automated triage plugs into your existing stack without losing your voice.',
                'cta' => 'Book 15-Min Live Walkthrough',
                'reassurance' => 'Zero pitch deck · Keep the audit notes either way · Plugs into your current tools',
            ],
            default => [
                'eyebrow' => 'Wait — before you build another funnel',
                'hook' => 'Don\'t build another funnel — and don\'t hire us yet.',
                'body' => 'Most operators spend months chasing new traffic while verifiable leaks in DNS, tracking, and follow-up quietly drain warm buyers every day. Take 15 minutes on a live screen share — no pitch deck. We\'ll verify your top 2 live leaks in real time, hand you the exact fix order, and show how our 90-day systems build is backed by a written 2× baseline money-back guarantee.',
                'cta' => 'Book 15-Min Live Walkthrough',
                'reassurance' => 'Zero pitch deck · Keep the fix order either way · Written 90-day 2× baseline guarantee',
            ],
        };
    }

    /**
     * @return array{name: string, subtitle: string, footer_left: string, email: string}
     */
    protected function brandMetaForPersona(string $brandPersona): array
    {
        if ($brandPersona === LinkedinCampaign::PERSONA_DUBSTRATA) {
            return [
                'name' => 'Dubstrata',
                'subtitle' => 'Institutional Quantitative Data Infrastructure',
                'footer_left' => 'dubstrata.com · Dubstrata Institutional Research',
                'email' => (string) config('laravel-crm.outreach_assets.dubstrata_email', 'research@dubstrata.com'),
            ];
        }

        return [
            'name' => 'Techfusion Automata',
            'subtitle' => 'AI Systems & Automation Architecture',
            'footer_left' => 'techfusion-ventures.xyz · Techfusion Automata (Pty) Ltd',
            'email' => (string) config('laravel-crm.outreach_assets.contact_email', 'muzikhuzwayo@techfusion-ventures.xyz'),
        ];
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $trimmed = trim((string) ($value ?? ''));
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }
}
