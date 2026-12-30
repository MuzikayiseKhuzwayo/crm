<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;

class HackerNewsOpportunityCampaignService
{
    public const DEFAULT_CAMPAIGN_PRIORITY = 10;

    public const MAX_CONNECT_NOTE_CHARS = 295;

    public function __construct(
        private ?OpportunityDiscoveryService $discoveryService = null,
        private ?HnAuthorEnrichmentService $enrichmentService = null,
        private ?LinkedinOutreachService $outreachService = null,
    ) {}

    /**
     * Provision (or return existing) primary Email sequence campaign for an HN OpportunitySearch
     * and bind it into target_campaign_ids['email'] + linkedin_campaign_id.
     */
    public function createCampaignForSearch(
        OpportunitySearch $search,
        ?int $userId = null,
        bool $activate = true
    ): LinkedinCampaign {
        $existingTargets = $search->resolvedTargetCampaignIds();
        $primaryId = $existingTargets[LinkedinCampaign::PLATFORM_EMAIL] ?? $search->linkedin_campaign_id;

        if ($primaryId !== null) {
            $existing = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)->find($primaryId);
            if ($existing !== null) {
                return $existing;
            }
        }

        $ownerId = $userId ?? $search->user_created_id;
        $campaignName = mb_substr('HN Opportunity: '.trim($search->name ?: $search->query), 0, 190);
        $templateTail = trim((string) ($search->connect_note_template ?? ''))
            ?: 'thought a quick direct note might be more useful than cluttering the thread. Happy to share what worked on our side if helpful.';

        $campaign = LinkedinCampaign::create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $search->team_id,
            'name' => $campaignName,
            'platform' => LinkedinCampaign::PLATFORM_EMAIL,
            'account_key' => 'default',
            'status' => $activate ? LinkedinCampaign::STATUS_ACTIVE : LinkedinCampaign::STATUS_DRAFT,
            'priority' => self::DEFAULT_CAMPAIGN_PRIORITY,
            'sequence_steps' => [
                [
                    'step' => 1,
                    'action' => 'send_email',
                    'delay_hours' => 0,
                    'subject' => 'Re: {{hn_thread_title|your Hacker News thread}}',
                    'body' => "Hi {{first_name|there}},\n\n{{post_context_opener}} {$templateTail}",
                ],
            ],
            'user_owner_id' => $ownerId,
            'user_created_id' => $ownerId,
            'user_updated_id' => $ownerId,
        ]);

        $targets = $existingTargets;
        $targets[LinkedinCampaign::PLATFORM_EMAIL] = $campaign->id;

        $nextSchedule = $search->schedule === OpportunitySearch::SCHEDULE_MANUAL
            ? OpportunitySearch::SCHEDULE_DAILY
            : $search->schedule;

        $search->update([
            'linkedin_campaign_id' => $campaign->id,
            'target_campaign_ids' => $targets,
            'channel_priority' => $search->resolvedChannelPriority(),
            'schedule' => $nextSchedule,
        ]);

        return $campaign;
    }

    /**
     * Bind or clear a channel-specific fallback campaign (email, linkedin, x) on an HN OpportunitySearch.
     */
    public function bindFallbackCampaign(OpportunitySearch $search, string $channel, ?int $campaignId): OpportunitySearch
    {
        $channelKey = strtolower(trim($channel));
        if (! in_array($channelKey, OpportunitySearch::DEFAULT_HN_CHANNEL_PRIORITY, true)) {
            return $search;
        }

        $targets = $search->resolvedTargetCampaignIds();
        if ($campaignId !== null && $campaignId > 0) {
            $targets[$channelKey] = $campaignId;
        } else {
            unset($targets[$channelKey]);
        }

        $updates = ['target_campaign_ids' => $targets !== [] ? $targets : null];
        if ($channelKey === LinkedinCampaign::PLATFORM_EMAIL && $campaignId !== null && $campaignId > 0) {
            $updates['linkedin_campaign_id'] = $campaignId;
        }

        $search->update($updates);

        return $search->fresh();
    }

    /**
     * Run HN-only Algolia discovery for a Saved Opportunity Search, enrich qualifying authors,
     * and enroll immediately only when hn_trigger_mode === 'on_discovery'.
     *
     * @return array{discovered: int, enriched: int, enrolled: int, skipped_no_channel: int, skipped_duplicate: int, skipped_ineligible: int}
     */
    public function runSearch(
        OpportunitySearch $search,
        WorkspaceProfile $profile,
        int $maxPerSource = 5,
        ?CarbonInterface $now = null
    ): array {
        $timestamp = $now ? Carbon::instance($now) : now();
        $discovery = $this->discoveryService ?? app(OpportunityDiscoveryService::class);
        $enrichment = $this->enrichmentService ?? app(HnAuthorEnrichmentService::class);

        $discovered = $discovery->withSearchOptions([
            'only_platform' => OpportunitySearch::PLATFORM_HACKERNEWS,
            'hn_algolia_only' => true,
            'hn_types' => $search->resolvedHnTypes(),
            'max_post_age_days' => (int) ($search->max_post_age_days ?: OpportunitySearch::DEFAULT_MAX_POST_AGE_DAYS),
            'offer_context' => $search->offer_context,
        ])->discoverForWorkspace($profile, $search->query, $maxPerSource);

        $enrichedCount = 0;
        $enrolledCount = 0;
        $skippedNoChannel = 0;
        $skippedDuplicate = 0;
        $skippedIneligible = 0;

        $minIntent = $search->effectiveMinIntentScore();
        $maxAgeDays = max(0, (int) ($search->max_post_age_days ?: OpportunitySearch::DEFAULT_MAX_POST_AGE_DAYS));
        $recencyCutoff = $maxAgeDays > 0 ? $timestamp->copy()->subDays($maxAgeDays) : null;
        $triggerMode = $search->resolvedHnTriggerMode();

        foreach ($discovered as $opp) {
            if (! $opp instanceof Opportunity) {
                continue;
            }

            if ($opp->opportunity_search_id === null) {
                $opp->update(['opportunity_search_id' => $search->id]);
            }

            if (! $this->isQualifyingOpportunity($opp, $minIntent, $recencyCutoff)) {
                $skippedIneligible++;

                continue;
            }

            if ($opp->author_enriched_at === null) {
                $enrichment->enrichOpportunity($opp);
                $opp->refresh();
                $enrichedCount++;
            }

            if ($triggerMode === OpportunitySearch::HN_TRIGGER_ON_DISCOVERY && $search->isLinkedToCampaign()) {
                $res = $this->enrollOpportunity($opp, $search, OpportunitySearch::HN_TRIGGER_ON_DISCOVERY, $timestamp);
                match ($res['status']) {
                    'enrolled' => $enrolledCount++,
                    'duplicate' => $skippedDuplicate++,
                    'no_channel' => $skippedNoChannel++,
                    default => $skippedIneligible++,
                };
            }
        }

        $search->update([
            'last_run_at' => $timestamp,
            'last_discovered_count' => $discovered->count(),
            'last_enrolled_count' => $enrolledCount,
        ]);

        return [
            'discovered' => $discovered->count(),
            'enriched' => $enrichedCount,
            'enrolled' => $enrolledCount,
            'skipped_no_channel' => $skippedNoChannel,
            'skipped_duplicate' => $skippedDuplicate,
            'skipped_ineligible' => $skippedIneligible,
        ];
    }

    /**
     * Trigger hook invoked when an operator posts an HN comment / saves a comment permalink.
     *
     * @return array{status: string, channel: ?string, recipient_id: ?int, lead_id: ?int}
     */
    public function handleCommentActed(Opportunity $opportunity, ?CarbonInterface $now = null): array
    {
        if (strtolower((string) $opportunity->platform) !== OpportunitySearch::PLATFORM_HACKERNEWS) {
            return ['status' => 'ineligible', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opportunity->lead_id];
        }

        $search = $opportunity->opportunity_search_id
            ? OpportunitySearch::withoutGlobalScopes()->find($opportunity->opportunity_search_id)
            : null;

        if ($search === null || ! $search->isLinkedToCampaign()) {
            return ['status' => 'unlinked', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opportunity->lead_id];
        }

        if (! in_array($search->resolvedHnTriggerMode(), [
            OpportunitySearch::HN_TRIGGER_AFTER_COMMENT,
            OpportunitySearch::HN_TRIGGER_ON_DISCOVERY,
        ], true)) {
            return ['status' => 'deferred_until_reply', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opportunity->lead_id];
        }

        return $this->enrollOpportunity($opportunity, $search, OpportunitySearch::HN_TRIGGER_AFTER_COMMENT, $now);
    }

    /**
     * Trigger hook invoked by OpportunityReplyTrackerService when an HN author replies to our comment.
     *
     * @return array{status: string, channel: ?string, recipient_id: ?int, lead_id: ?int}
     */
    public function handleDetectedReply(Opportunity $opportunity, ?CarbonInterface $now = null): array
    {
        if (strtolower((string) $opportunity->platform) !== OpportunitySearch::PLATFORM_HACKERNEWS) {
            return ['status' => 'ineligible', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opportunity->lead_id];
        }

        $search = $opportunity->opportunity_search_id
            ? OpportunitySearch::withoutGlobalScopes()->find($opportunity->opportunity_search_id)
            : null;

        if ($search === null || ! $search->isLinkedToCampaign()) {
            return ['status' => 'unlinked', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opportunity->lead_id];
        }

        return $this->enrollOpportunity($opportunity, $search, OpportunitySearch::HN_TRIGGER_AFTER_REPLY, $now);
    }

    /**
     * Enroll a qualifying HN Opportunity into the FIRST reachable, non-duplicate campaign
     * in the search's channel_priority waterfall (default: email -> linkedin -> x).
     *
     * @return array{status: string, channel: ?string, recipient_id: ?int, lead_id: ?int}
     */
    public function enrollOpportunity(
        Opportunity $opp,
        ?OpportunitySearch $search = null,
        string $triggerEvent = OpportunitySearch::HN_TRIGGER_AFTER_COMMENT,
        ?CarbonInterface $now = null
    ): array {
        $timestamp = $now ? Carbon::instance($now) : now();

        if (strtolower((string) $opp->platform) !== OpportunitySearch::PLATFORM_HACKERNEWS) {
            return ['status' => 'ineligible', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opp->lead_id];
        }

        if ($opp->cross_channel_enrolled_at !== null) {
            return ['status' => 'already_enrolled', 'channel' => $opp->cross_channel_platform, 'recipient_id' => null, 'lead_id' => $opp->lead_id];
        }

        $search ??= $opp->opportunity_search_id
            ? OpportunitySearch::withoutGlobalScopes()->find($opp->opportunity_search_id)
            : null;

        if ($search === null || ! $search->isLinkedToCampaign()) {
            return ['status' => 'unlinked', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opp->lead_id];
        }

        // Enforce trigger gate
        $triggerMode = $search->resolvedHnTriggerMode();
        if ($triggerMode === OpportunitySearch::HN_TRIGGER_AFTER_COMMENT && $triggerEvent === OpportunitySearch::HN_TRIGGER_ON_DISCOVERY && $opp->acted_at === null && empty($opp->comment_url)) {
            return ['status' => 'awaiting_comment', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opp->lead_id];
        }
        if ($triggerMode === OpportunitySearch::HN_TRIGGER_AFTER_REPLY && $triggerEvent !== OpportunitySearch::HN_TRIGGER_AFTER_REPLY && (int) $opp->comment_reply_count <= 0) {
            return ['status' => 'awaiting_reply', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opp->lead_id];
        }

        $minIntent = $search->effectiveMinIntentScore();
        $maxAgeDays = max(0, (int) ($search->max_post_age_days ?: OpportunitySearch::DEFAULT_MAX_POST_AGE_DAYS));
        $recencyCutoff = $maxAgeDays > 0 ? $timestamp->copy()->subDays($maxAgeDays) : null;

        if (! $this->isQualifyingOpportunity($opp, $minIntent, $recencyCutoff)) {
            return ['status' => 'ineligible', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opp->lead_id];
        }

        $enrichment = $this->enrichmentService ?? app(HnAuthorEnrichmentService::class);
        $profile = is_array($opp->author_enrichment_json) && $opp->author_enrichment_json !== []
            ? $opp->author_enrichment_json
            : $enrichment->enrichOpportunity($opp);

        $opp->refresh();

        $targetMap = $this->resolveCampaignMap($search);
        $priority = $search->resolvedChannelPriority();

        // Check if at least one bound channel is reachable before creating a Lead
        $reachableChannels = [];
        foreach ($priority as $channel) {
            if (! isset($targetMap[$channel])) {
                continue;
            }
            if ($this->channelValueFromEnrichment($profile, $channel) !== null) {
                $reachableChannels[] = $channel;
            }
        }

        if ($reachableChannels === []) {
            return ['status' => 'no_channel', 'channel' => null, 'recipient_id' => null, 'lead_id' => $opp->lead_id];
        }

        $lead = $this->resolveOrCreateLead($opp, $search, $profile);
        $outreach = $this->outreachService ?? app(LinkedinOutreachService::class);
        $sawDuplicate = false;

        foreach ($reachableChannels as $channel) {
            $campaign = $targetMap[$channel];
            $result = $outreach->enrollLeads($campaign, collect([$lead]));

            if (($result['skipped_duplicate'] ?? 0) > 0) {
                $this->logDuplicateNote($lead, $opp, $search, $channel);
                if ($opp->lead_id === null) {
                    $opp->update(['lead_id' => $lead->id]);
                }
                $sawDuplicate = true;

                // Stop on duplicate so we don't hit an already-active prospect on a second channel.
                return ['status' => 'duplicate', 'channel' => $channel, 'recipient_id' => null, 'lead_id' => $lead->id];
            }

            $recipient = $result['recipients'][0] ?? null;
            if (! $recipient instanceof LinkedinCampaignRecipient) {
                continue;
            }

            $opener = $this->buildPostContextOpener($opp, $triggerEvent);
            $meta = is_array($opp->metadata) ? $opp->metadata : [];
            $existingMeta = is_array($recipient->metadata) ? $recipient->metadata : [];

            $recipientMeta = array_merge($existingMeta, [
                'source' => 'opportunity_hn',
                'opportunity_id' => $opp->id,
                'opportunity_search_id' => $search->id,
                'hn_username' => trim((string) ($opp->author_handle ?: $opp->author_name ?: '')),
                'hn_thread_title' => trim((string) ($opp->title ?? '')),
                'hn_thread_url' => trim((string) ($opp->source_url ?? '')),
                'hn_comment_url' => trim((string) ($opp->comment_url ?? '')),
                'hn_post_type' => (string) ($meta['hn_post_type'] ?? $this->inferPostTypeFromTitle((string) ($opp->title ?? ''))),
                'hn_trigger_mode' => $triggerEvent,
                'post_context_opener' => $opener,
                'discovered_post_url' => trim((string) ($opp->source_url ?? '')),
                'commented_post_url' => trim((string) ($opp->comment_url ?: $opp->source_url ?: '')),
                'opportunity_snippet' => Str::limit(trim((string) ($opp->snippet ?? '')), 300, ''),
                'opportunity_intent_score' => (int) $opp->intent_score,
            ]);

            if ($channel === LinkedinCampaign::PLATFORM_LINKEDIN) {
                $tail = trim((string) ($search->connect_note_template ?? ''))
                    ?: 'would love to connect and compare notes directly.';
                $recipientMeta['connect_note'] = $this->clampToWordBoundary(trim($opener.' '.$tail), self::MAX_CONNECT_NOTE_CHARS);
            }

            $recipient->update([
                'personalized_opener' => $opener,
                'metadata' => $recipientMeta,
            ]);

            $opp->update([
                'lead_id' => $lead->id,
                'cross_channel_enrolled_at' => $timestamp,
                'cross_channel_platform' => $channel,
            ]);

            return [
                'status' => 'enrolled',
                'channel' => $channel,
                'recipient_id' => $recipient->id,
                'lead_id' => $lead->id,
            ];
        }

        return [
            'status' => $sawDuplicate ? 'duplicate' : 'no_channel',
            'channel' => null,
            'recipient_id' => null,
            'lead_id' => $lead->id,
        ];
    }

    /**
     * Truthful provenance opener guardrail:
     * - Never claims you commented if enrolled via on_discovery without an acted comment.
     * - Never mentions scraping HN bio/GitHub.
     */
    public function buildPostContextOpener(Opportunity $opp, string $triggerEvent): string
    {
        $topic = $this->extractTopic($opp);
        $meta = is_array($opp->metadata) ? $opp->metadata : [];
        $postType = (string) ($meta['hn_post_type'] ?? $this->inferPostTypeFromTitle((string) ($opp->title ?? '')));
        $typeLabel = match ($postType) {
            'show_hn' => 'Show HN',
            'launch_hn' => 'Launch HN',
            'ask_hn' => 'Ask HN',
            default => 'HN',
        };

        $hasActedComment = $triggerEvent === OpportunitySearch::HN_TRIGGER_AFTER_COMMENT
            || $triggerEvent === OpportunitySearch::HN_TRIGGER_AFTER_REPLY
            || $opp->acted_at !== null
            || ! empty($opp->comment_url);

        if ($triggerEvent === OpportunitySearch::HN_TRIGGER_AFTER_REPLY || (int) $opp->comment_reply_count > 0) {
            return $topic !== ''
                ? "Thanks for replying on your {$typeLabel} thread about {$topic} —"
                : "Thanks for replying on your {$typeLabel} thread —";
        }

        if ($hasActedComment) {
            return $topic !== ''
                ? "Just replied on your {$typeLabel} thread about {$topic} —"
                : "Just replied on your {$typeLabel} thread —";
        }

        return $topic !== ''
            ? "Saw your {$typeLabel} post about {$topic} —"
            : "Saw your recent {$typeLabel} post —";
    }

    protected function isQualifyingOpportunity(Opportunity $opp, int $minIntent, ?Carbon $recencyCutoff): bool
    {
        if (in_array($opp->status, [Opportunity::STATUS_DEAD, Opportunity::STATUS_DISMISSED], true)) {
            return false;
        }

        if ((int) $opp->intent_score < $minIntent) {
            return false;
        }

        $postedAt = $opp->effectivePostedAt();
        if ($recencyCutoff !== null && $postedAt !== null && $postedAt->lt($recencyCutoff)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, LinkedinCampaign>
     */
    protected function resolveCampaignMap(OpportunitySearch $search): array
    {
        $idsByChannel = $search->resolvedTargetCampaignIds();

        if ($search->linkedin_campaign_id !== null) {
            $primary = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)->find($search->linkedin_campaign_id);
            if ($primary !== null) {
                $pPlatform = $primary->effectivePlatform();
                if (! isset($idsByChannel[$pPlatform])) {
                    $idsByChannel[$pPlatform] = $primary->id;
                }
            }
        }

        if ($idsByChannel === []) {
            return [];
        }

        $campaigns = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->whereIn('id', array_values($idsByChannel))
            ->get()
            ->keyBy('id');

        $resolved = [];
        foreach ($idsByChannel as $channel => $id) {
            $camp = $campaigns->get($id);
            if ($camp instanceof LinkedinCampaign && $camp->effectivePlatform() === $channel) {
                $resolved[$channel] = $camp;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    protected function channelValueFromEnrichment(array $profile, string $channel): ?string
    {
        return match ($channel) {
            LinkedinCampaign::PLATFORM_EMAIL => ! empty($profile['email']) ? (string) $profile['email'] : null,
            LinkedinCampaign::PLATFORM_LINKEDIN => ! empty($profile['linkedin_url']) ? (string) $profile['linkedin_url'] : null,
            LinkedinCampaign::PLATFORM_X => ! empty($profile['x_url']) ? (string) $profile['x_url'] : null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    protected function resolveOrCreateLead(Opportunity $opp, OpportunitySearch $search, array $profile): Lead
    {
        $lead = null;

        if ($opp->lead_id !== null) {
            $lead = Lead::withoutGlobalScopes()->find($opp->lead_id);
        }

        if ($lead === null && ! empty($profile['matched_lead_id'])) {
            $lead = Lead::withoutGlobalScopes()->find((int) $profile['matched_lead_id']);
        }

        $person = null;
        if ($lead !== null && $lead->person_id !== null) {
            $person = Person::withoutGlobalScopes()->find($lead->person_id);
        } elseif (! empty($profile['matched_person_id'])) {
            $person = Person::withoutGlobalScopes()->find((int) $profile['matched_person_id']);
        }

        $displayName = trim((string) ($profile['display_name'] ?? ''));
        $hnHandle = trim((string) ($opp->author_handle ?: $opp->author_name ?: 'HN Builder'));
        [$firstName, $lastName] = $this->splitName($displayName !== '' ? $displayName : $hnHandle);

        if ($person === null) {
            $person = Person::create([
                'external_id' => (string) Str::uuid(),
                'team_id' => $search->team_id,
                'first_name' => $firstName !== '' ? $firstName : $hnHandle,
                'last_name' => $lastName !== '' ? $lastName : null,
                'user_owner_id' => $search->user_created_id,
                'user_created_id' => $search->user_created_id,
            ]);
        }

        if (! empty($profile['email'])) {
            $emailAddr = strtolower(trim((string) $profile['email']));
            $hasEmail = Email::withoutGlobalScopes()
                ->where('emailable_type', Person::class)
                ->where('emailable_id', $person->id)
                ->whereRaw('LOWER(TRIM(address)) = ?', [$emailAddr])
                ->exists();

            if (! $hasEmail) {
                Email::create([
                    'external_id' => (string) Str::uuid(),
                    'team_id' => $search->team_id,
                    'address' => $emailAddr,
                    'primary' => true,
                    'subscribed' => true,
                    'emailable_type' => Person::class,
                    'emailable_id' => $person->id,
                ]);
            }
        }

        if ($lead === null) {
            $lead = Lead::create([
                'external_id' => (string) Str::uuid(),
                'team_id' => $search->team_id,
                'person_id' => $person->id,
                'linkedin' => ! empty($profile['linkedin_url']) ? (string) $profile['linkedin_url'] : null,
                'x_handle' => ! empty($profile['x_url']) ? (string) $profile['x_url'] : null,
                'title' => mb_substr(($displayName !== '' ? $displayName : $hnHandle).' — '.($opp->title ?: 'Hacker News Opportunity'), 0, 250),
                'description' => trim(implode("\n", array_filter([
                    "Opportunity Search (HN): {$search->name} ({$search->query})",
                    "HN Thread: {$opp->source_url}",
                    "HN Author: {$hnHandle} (https://news.ycombinator.com/user?id={$hnHandle})",
                    ! empty($profile['github_url']) ? "GitHub: {$profile['github_url']}" : null,
                    ! empty($profile['website_url']) ? "Website: {$profile['website_url']}" : null,
                    "Intent ({$opp->intent_score}/100): {$opp->intent_reason}",
                ]))),
                'user_owner_id' => $search->user_created_id,
                'user_created_id' => $search->user_created_id,
            ]);
        } else {
            $leadUpdates = [];
            if ($lead->person_id === null) {
                $leadUpdates['person_id'] = $person->id;
            }
            if (empty($lead->linkedin) && ! empty($profile['linkedin_url'])) {
                $leadUpdates['linkedin'] = (string) $profile['linkedin_url'];
            }
            if (empty($lead->x_handle) && ! empty($profile['x_url'])) {
                $leadUpdates['x_handle'] = (string) $profile['x_url'];
            }
            if ($leadUpdates !== []) {
                $lead->update($leadUpdates);
            }
        }

        return $lead->fresh(['person.emails']);
    }

    protected function logDuplicateNote(Lead $lead, Opportunity $opp, OpportunitySearch $search, string $channel): void
    {
        try {
            $content = sprintf(
                '[HN Opportunity Search: %s] New HN thread (%d/100) matched existing %s prospect: %s — %s',
                $search->name,
                (int) $opp->intent_score,
                strtoupper($channel),
                $opp->source_url,
                Str::limit(trim((string) ($opp->title ?: $opp->snippet)), 160)
            );

            $note = new Note([
                'external_id' => (string) Str::uuid(),
                'team_id' => $lead->team_id ?? $search->team_id,
                'content' => $content,
                'user_created_id' => $search->user_created_id,
            ]);

            $lead->notes()->save($note);
        } catch (\Throwable) {
            // Non-blocking audit note.
        }
    }

    protected function extractTopic(Opportunity $opp): string
    {
        $raw = trim((string) ($opp->title ?: $opp->snippet ?: $opp->matched_keyword ?: ''));
        if ($raw === '') {
            return '';
        }

        $clean = (string) preg_replace('/^(Ask HN|Show HN|Launch HN):\s*/i', '', $raw);
        $clean = (string) preg_replace('#https?://\S+#i', '', $clean);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean), " \t\n\r\0\x0B\"'.,;:!?-");

        if ($clean === '') {
            return '';
        }

        return $this->clampToWordBoundary($clean, 70, false);
    }

    protected function inferPostTypeFromTitle(string $title): string
    {
        if (preg_match('/^Launch HN:/i', $title) === 1) {
            return 'launch_hn';
        }
        if (preg_match('/^Show HN:/i', $title) === 1) {
            return 'show_hn';
        }
        if (preg_match('/^Ask HN:/i', $title) === 1) {
            return 'ask_hn';
        }

        return 'story';
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitName(string $fullName): array
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $fullName));
        if ($clean === '') {
            return ['', ''];
        }

        $parts = explode(' ', $clean, 2);

        return [
            mb_substr($parts[0], 0, 100),
            isset($parts[1]) ? mb_substr(trim($parts[1]), 0, 100) : '',
        ];
    }

    protected function clampToWordBoundary(string $text, int $limit, bool $appendEllipsis = true): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }

        $budget = $appendEllipsis ? max(1, $limit - 1) : $limit;
        $slice = mb_substr($text, 0, $budget, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace > (int) floor($budget * 0.5)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }

        $slice = rtrim($slice, " \t\n\r\0\x0B.,;:-");

        return $appendEllipsis ? $slice.'…' : $slice;
    }
}
