<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\OpportunitySearch;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Ai\VoiceDraftingEngine;
use VentureDrake\LaravelCrm\Services\LinkedinOutreachService;

class OpportunityCampaignEnrollmentService
{
    public const DEFAULT_CAMPAIGN_PRIORITY = 10;

    public const X_MAX_REPLY_CHARS = 280;

    public const LINKEDIN_CONNECT_NOTE_MAX_CHARS = 295;

    public function __construct(
        private ?OpportunityDiscoveryService $discoveryService = null,
        private ?LinkedinOutreachService $outreachService = null,
    ) {}

    /**
     * Turn a Saved Opportunity Search into a priority outreach campaign (LinkedIn or X)
     * or return the existing linked campaign.
     */
    public function createCampaignForSearch(
        OpportunitySearch $search,
        ?int $userId = null,
        ?string $accountKey = null,
        bool $activate = true
    ): LinkedinCampaign {
        $platform = $search->effectivePlatform();
        $resolvedAccountKey = $this->resolveAccountKey($search->team_id, $platform, $accountKey);
        $resolvedPriority = $this->resolveOpportunityCampaignPriority($search->team_id, $platform);

        if ($search->linkedin_campaign_id !== null) {
            $existing = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
                ->find($search->linkedin_campaign_id);
            if ($existing !== null) {
                $existingUpdates = [];
                if ($existing->account_key === 'default' && $resolvedAccountKey !== 'default') {
                    $existingUpdates['account_key'] = $resolvedAccountKey;
                }
                if ($resolvedPriority > self::DEFAULT_CAMPAIGN_PRIORITY && (int) $existing->priority < $resolvedPriority) {
                    $existingUpdates['priority'] = $resolvedPriority;
                }
                if ($existingUpdates !== []) {
                    $existing->update($existingUpdates);
                }

                return $existing;
            }
        }

        $ownerId = $userId ?? $search->user_created_id;
        $campaignName = mb_substr('Opportunity: '.trim($search->name ?: $search->query), 0, 190);

        $attributes = match ($platform) {
            LinkedinCampaign::PLATFORM_X => array_merge(LinkedinCampaign::xOpportunityDefaults(), [
                'external_id' => (string) Str::uuid(),
                'team_id' => $search->team_id,
                'name' => $campaignName,
                'account_key' => $resolvedAccountKey,
                'status' => $activate ? LinkedinCampaign::STATUS_ACTIVE : LinkedinCampaign::STATUS_DRAFT,
                'priority' => $resolvedPriority,
                'user_owner_id' => $ownerId,
                'user_created_id' => $ownerId,
                'user_updated_id' => $ownerId,
            ]),
            LinkedinCampaign::PLATFORM_INSTAGRAM => array_merge(LinkedinCampaign::instagramOpportunityDefaults(), [
                'external_id' => (string) Str::uuid(),
                'team_id' => $search->team_id,
                'name' => $campaignName,
                'account_key' => $resolvedAccountKey,
                'status' => $activate ? LinkedinCampaign::STATUS_ACTIVE : LinkedinCampaign::STATUS_DRAFT,
                'priority' => $resolvedPriority,
                'user_owner_id' => $ownerId,
                'user_created_id' => $ownerId,
                'user_updated_id' => $ownerId,
            ]),
            LinkedinCampaign::PLATFORM_FACEBOOK => array_merge(LinkedinCampaign::facebookOpportunityDefaults(), [
                'external_id' => (string) Str::uuid(),
                'team_id' => $search->team_id,
                'name' => $campaignName,
                'account_key' => $resolvedAccountKey,
                'status' => $activate ? LinkedinCampaign::STATUS_ACTIVE : LinkedinCampaign::STATUS_DRAFT,
                'priority' => $resolvedPriority,
                'user_owner_id' => $ownerId,
                'user_created_id' => $ownerId,
                'user_updated_id' => $ownerId,
            ]),
            default => [
                'external_id' => (string) Str::uuid(),
                'team_id' => $search->team_id,
                'name' => $campaignName,
                'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
                'account_key' => $resolvedAccountKey,
                'status' => $activate ? LinkedinCampaign::STATUS_ACTIVE : LinkedinCampaign::STATUS_DRAFT,
                'priority' => $resolvedPriority,
                'daily_comment_limit' => 12,
                'daily_connect_limit' => 10,
                'daily_dm_limit' => 15,
                'min_delay_seconds' => 60,
                'max_delay_seconds' => 150,
                'sequence_steps' => $this->buildLinkedinOpportunitySequenceSteps($search->team_id, $search),
                'user_owner_id' => $ownerId,
                'user_created_id' => $ownerId,
                'user_updated_id' => $ownerId,
            ],
        };

        $campaign = LinkedinCampaign::create($attributes);

        $nextSchedule = $search->schedule === OpportunitySearch::SCHEDULE_MANUAL
            ? OpportunitySearch::SCHEDULE_DAILY
            : $search->schedule;

        $search->update([
            'linkedin_campaign_id' => $campaign->id,
            'schedule' => $nextSchedule,
        ]);

        return $campaign;
    }

    /**
     * Run discovery for a Saved Opportunity Search and auto-enroll qualifying opportunities
     * into its linked campaign when linked.
     *
     * @return array{discovered: int, enrolled: int, summary: array<string, mixed>}
     */
    public function runSearch(
        OpportunitySearch $search,
        WorkspaceProfile $profile,
        int $maxPerSource = 5,
        ?CarbonInterface $now = null
    ): array {
        $timestamp = $now ? Carbon::instance($now) : now();
        $discovery = $this->discoveryService ?? app(OpportunityDiscoveryService::class);
        $searchOptions = [
            'only_platform' => $search->effectivePlatform(),
            'max_post_age_days' => (int) ($search->max_post_age_days ?: OpportunitySearch::DEFAULT_MAX_POST_AGE_DAYS),
            'offer_context' => $search->offer_context,
        ];
        if ($search->isInstagram()) {
            $handles = $search->resolvedTargetHandles($profile);
            if ($handles !== []) {
                $searchOptions['instagram_target_handles'] = $handles;
            }
        }
        $discovered = $discovery->withSearchOptions($searchOptions)->discoverForWorkspace($profile, $search->query, $maxPerSource);

        foreach ($discovered as $opp) {
            if ($opp instanceof Opportunity && $opp->opportunity_search_id === null) {
                $opp->update(['opportunity_search_id' => $search->id]);
            }
        }

        $summary = [
            'evaluated' => $discovered->count(),
            'enrolled' => 0,
        ];

        if ($search->isLinkedToCampaign()) {
            $summary = $this->enrollOpportunitiesForSearch($search, $discovered, $timestamp);
        } else {
            $search->update([
                'last_run_at' => $timestamp,
                'last_discovered_count' => $discovered->count(),
                'last_enrolled_count' => 0,
            ]);
        }

        return [
            'discovered' => $discovered->count(),
            'enrolled' => (int) ($summary['enrolled'] ?? 0),
            'summary' => $summary,
        ];
    }

    /**
     * Evaluate and enroll qualifying opportunities from a Saved Opportunity Search
     * into its linked outreach campaign (LinkedIn or X).
     *
     * @param  Collection<int, Opportunity>|array<int, Opportunity>  $opportunities
     * @return array{
     *     evaluated: int,
     *     enrolled: int,
     *     skipped_ineligible: int,
     *     skipped_no_profile: int,
     *     skipped_duplicate: int,
     *     skipped_platform: int,
     *     skipped_intent: int,
     *     skipped_stale: int,
     *     skipped_crowded: int,
     *     skipped_invalid_source: int,
     *     skipped_dedupe: int,
     *     skipped_blocked: int,
     *     recipients: array<int, LinkedinCampaignRecipient>
     * }
     */
    public function enrollOpportunitiesForSearch(
        OpportunitySearch $search,
        Collection|array $opportunities,
        ?CarbonInterface $now = null
    ): array {
        $timestamp = $now ? Carbon::instance($now) : now();
        $items = $opportunities instanceof Collection ? $opportunities : collect($opportunities);

        $summary = [
            'evaluated' => $items->count(),
            'enrolled' => 0,
            'skipped_ineligible' => 0,
            'skipped_no_profile' => 0,
            'skipped_duplicate' => 0,
            'skipped_platform' => 0,
            'skipped_intent' => 0,
            'skipped_stale' => 0,
            'skipped_crowded' => 0,
            'skipped_invalid_source' => 0,
            'skipped_dedupe' => 0,
            'skipped_blocked' => 0,
            'recipients' => [],
        ];

        $campaign = $search->linkedin_campaign_id
            ? LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)->find($search->linkedin_campaign_id)
            : null;

        if (! $campaign) {
            return $summary;
        }

        $platform = $campaign->effectivePlatform();
        $minIntent = $search->effectiveMinIntentScore();
        $maxAgeHours = $search->effectiveMaxPostAgeHours();
        $maxComments = $search->effectiveMaxCommentCount();
        $dedupeWindowDays = match ($platform) {
            LinkedinCampaign::PLATFORM_LINKEDIN => OpportunitySearch::DEFAULT_LINKEDIN_AUTHOR_DEDUPE_DAYS,
            LinkedinCampaign::PLATFORM_X => OpportunitySearch::DEFAULT_X_AUTHOR_DEDUPE_DAYS,
            LinkedinCampaign::PLATFORM_INSTAGRAM => OpportunitySearch::DEFAULT_INSTAGRAM_AUTHOR_DEDUPE_DAYS,
            LinkedinCampaign::PLATFORM_FACEBOOK => OpportunitySearch::DEFAULT_FACEBOOK_AUTHOR_DEDUPE_DAYS,
            default => 0,
        };

        $outreach = $this->outreachService ?? app(LinkedinOutreachService::class);
        $recentlyContactedHandles = $this->loadRecentContactedHandles($campaign->team_id, $platform, $dedupeWindowDays, $timestamp);
        $seenInBatch = [];

        foreach ($items as $opportunity) {
            if (! $opportunity instanceof Opportunity) {
                continue;
            }

            $oppPlatform = strtolower(trim((string) $opportunity->platform));
            if ($oppPlatform === 'twitter') {
                $oppPlatform = LinkedinCampaign::PLATFORM_X;
            } elseif ($oppPlatform === 'ig') {
                $oppPlatform = LinkedinCampaign::PLATFORM_INSTAGRAM;
            } elseif ($oppPlatform === 'fb') {
                $oppPlatform = LinkedinCampaign::PLATFORM_FACEBOOK;
            }

            if ($oppPlatform !== $platform) {
                $summary['skipped_platform']++;
                $summary['skipped_ineligible']++;

                continue;
            }

            if ((int) $opportunity->intent_score < $minIntent) {
                $summary['skipped_intent']++;
                $summary['skipped_ineligible']++;

                continue;
            }

            $postedAt = $opportunity->effectivePostedAt();
            if ($postedAt && $postedAt->diffInHours($timestamp, false) > $maxAgeHours) {
                $summary['skipped_stale']++;
                $summary['skipped_ineligible']++;

                continue;
            }

            if ($maxComments !== null && $opportunity->comment_count !== null && (int) $opportunity->comment_count > $maxComments) {
                $summary['skipped_crowded']++;
                $summary['skipped_ineligible']++;

                continue;
            }

            $sourceUrl = trim((string) $opportunity->source_url);
            if ($platform === LinkedinCampaign::PLATFORM_X && ! self::isValidXStatusUrl($sourceUrl)) {
                $summary['skipped_invalid_source']++;
                $summary['skipped_no_profile']++;

                continue;
            }
            if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && ! self::isValidInstagramPostUrl($sourceUrl)) {
                $summary['skipped_invalid_source']++;
                $summary['skipped_no_profile']++;

                continue;
            }
            if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK && ! self::isValidFacebookPostUrl($sourceUrl)) {
                $summary['skipped_invalid_source']++;
                $summary['skipped_no_profile']++;

                continue;
            }

            if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && ! self::isValidLinkedinPostUrl($sourceUrl)) {
                $summary['skipped_invalid_source']++;
                $summary['skipped_no_profile']++;

                continue;
            }

            $profileUrl = $this->resolveProfileUrl($opportunity, $platform);
            $linkedinDeferredProfile = false;
            if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
                $hasPersonalProfile = $profileUrl !== null && self::isPersonalLinkedinProfileUrl($profileUrl);
                $isCompanyAuthor = $profileUrl !== null && preg_match('~linkedin\.com/(?:company|school|showcase)/~i', $profileUrl) === 1;
                if (! $hasPersonalProfile) {
                    if ($isCompanyAuthor) {
                        $summary['skipped_invalid_source']++;
                        $summary['skipped_no_profile']++;

                        continue;
                    }
                    $linkedinDeferredProfile = true;
                    $profileUrl = $sourceUrl;
                }
            }
            if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK && (! $profileUrl || self::isFacebookPageOpportunity($opportunity, $profileUrl))) {
                $summary['skipped_invalid_source']++;
                $summary['skipped_no_profile']++;

                continue;
            }

            $normalizedHandle = $linkedinDeferredProfile
                ? self::buildLinkedinSyntheticHandle($sourceUrl)
                : ($profileUrl ? LinkedinCampaignRecipient::normalizeProfileUrl($platform, $profileUrl) : null);

            if (! $profileUrl || ! $normalizedHandle) {
                $summary['skipped_invalid_source']++;
                $summary['skipped_no_profile']++;

                continue;
            }

            if (isset($seenInBatch[$normalizedHandle]) || isset($recentlyContactedHandles[$normalizedHandle])) {
                $summary['skipped_dedupe']++;
                $summary['skipped_duplicate']++;
                $this->logDuplicateAuthorNote($campaign, $platform, $normalizedHandle, $opportunity);

                continue;
            }

            if ($linkedinDeferredProfile) {
                $lead = $this->resolveOrCreateLead($opportunity, $campaign, $platform, '', $normalizedHandle);
                if ($lead->isChannelBlocked($platform)) {
                    $summary['skipped_blocked']++;

                    continue;
                }
                $recipient = $this->enrollDeferredProfileOpportunity($campaign, $lead, $sourceUrl, $normalizedHandle, $timestamp);
                if ($recipient === null) {
                    $summary['skipped_dedupe']++;
                    $summary['skipped_duplicate']++;

                    continue;
                }
            } else {
                $lead = $this->resolveOrCreateLead($opportunity, $campaign, $platform, $profileUrl, $normalizedHandle);
                if ($lead->isChannelBlocked($platform)) {
                    $summary['skipped_blocked']++;

                    continue;
                }

                $enrollResult = $outreach->enrollLeads($campaign, collect([$lead]));
                if ($enrollResult['enrolled'] === 0 || empty($enrollResult['recipients'])) {
                    if (($enrollResult['skipped_blocked'] ?? 0) > 0) {
                        $summary['skipped_blocked']++;
                    } else {
                        $summary['skipped_dedupe']++;
                        $summary['skipped_duplicate']++;
                        $this->logDuplicateAuthorNote($campaign, $platform, $normalizedHandle, $opportunity);
                    }

                    continue;
                }

                /** @var LinkedinCampaignRecipient $recipient */
                $recipient = $enrollResult['recipients'][0];
            }
            $meta = is_array($recipient->metadata) ? $recipient->metadata : [];

            $commentDraft = $this->sanitizeCommentDraft((string) ($opportunity->ai_draft ?? ''), $platform);
            $dmDraft = trim((string) ($opportunity->dm_draft ?? ''));
            $connectNote = null;
            if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
                $connectNote = $this->generateAiConnectNoteForOpportunity($opportunity, $campaign, $search, $sourceUrl);
                if ($connectNote === '') {
                    $connectNote = $this->buildLinkedinConnectNote($opportunity, $search);
                }
            }

            $oppMeta = is_array($opportunity->metadata) ? $opportunity->metadata : [];
            $instagramMeta = [];
            $effectivePostUrl = $sourceUrl;

            if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM) {
                $parentPostUrl = trim((string) ($oppMeta['parent_post_url'] ?? ''));
                $isCommenterOpportunity = $parentPostUrl !== '' || str_contains($sourceUrl, '#comment-');
                $cleanPostUrl = $parentPostUrl !== ''
                    ? $parentPostUrl
                    : preg_replace('/#.*$/', '', $sourceUrl);
                $effectivePostUrl = trim((string) ($cleanPostUrl ?: $sourceUrl));

                $instagramMeta = array_filter([
                    'pre_dm_warmup' => false,
                    'comment_mode' => $isCommenterOpportunity ? 'reply_to_comment' : 'post_comment',
                    'reply_post_url' => $isCommenterOpportunity && $effectivePostUrl !== '' ? $effectivePostUrl : null,
                    'reply_target_handle' => $isCommenterOpportunity ? $normalizedHandle : null,
                    'opportunity_comment_id' => $oppMeta['comment_id'] ?? null,
                    'opportunity_comment_text' => isset($oppMeta['comment_text']) ? mb_substr(trim((string) $oppMeta['comment_text']), 0, 500) : null,
                    'parent_post_author' => $oppMeta['parent_post_author'] ?? null,
                ], static fn ($value) => $value !== null);

                if ($dmDraft === '') {
                    $dmDraft = $this->buildInstagramPostContextDm($opportunity, $search, $isCommenterOpportunity, $oppMeta);
                }
            } elseif ($platform === LinkedinCampaign::PLATFORM_FACEBOOK) {
                $isGroupPost = self::isFacebookGroupUrl($sourceUrl);
                $instagramMeta = array_filter([
                    'pre_dm_warmup' => false,
                    'fb_is_group_post' => $isGroupPost,
                    'fb_group_url' => $isGroupPost ? self::extractFacebookGroupUrl($sourceUrl) : null,
                    'fb_needs_profile_resolution' => self::isFacebookGroupUserUrl($profileUrl),
                ], static fn ($value) => $value !== null);

                if ($dmDraft === '') {
                    $dmDraft = $this->buildFacebookPostContextDm($opportunity, $search);
                }
            } elseif ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
                $isGroupPost = self::isLinkedinGroupUrl($sourceUrl);
                $instagramMeta = array_filter([
                    'li_is_group_post' => $isGroupPost,
                    'li_needs_profile_resolution' => $linkedinDeferredProfile,
                ], static fn ($value) => $value !== null);

                if ($commentDraft === '') {
                    $commentDraft = $this->generateAiCommentDraftForOpportunity($opportunity, $campaign, $search, $sourceUrl, $platform);
                }

                if ($commentDraft === '') {
                    $commentDraft = $this->buildLinkedinPostContextComment($opportunity, $search);
                }

                if ($dmDraft === '') {
                    $dmDraft = $this->buildLinkedinPostContextDm($opportunity, $search);
                }
            }

            $meta = array_merge($meta, array_filter([
                'source' => 'opportunity',
                'opportunity_id' => $opportunity->id,
                'opportunity_search_id' => $search->id,
                'discovered_post_url' => $sourceUrl !== '' ? $sourceUrl : null,
                'latest_post_url' => $effectivePostUrl !== '' ? $effectivePostUrl : null,
                'opportunity_snippet' => mb_substr(trim((string) $opportunity->snippet), 0, 500),
                'opportunity_intent_score' => (int) $opportunity->intent_score,
                'opportunity_posted_at' => $postedAt?->toIso8601String(),
                'comment_draft' => $commentDraft !== '' ? $commentDraft : null,
                'dm_draft' => $dmDraft !== '' ? $dmDraft : null,
                'connect_note' => $connectNote,
            ], static fn ($value) => $value !== null), $instagramMeta);

            $recipient->update([
                'metadata' => $meta,
                'next_action_at' => $timestamp,
            ]);

            $oppUpdates = [
                'lead_id' => $opportunity->lead_id ?: $lead->id,
                'opportunity_search_id' => $opportunity->opportunity_search_id ?: $search->id,
            ];
            if ($opportunity->status === Opportunity::STATUS_NEW) {
                $oppUpdates['status'] = Opportunity::STATUS_PROMOTED;
            }
            $opportunity->update($oppUpdates);

            $seenInBatch[$normalizedHandle] = true;
            $recentlyContactedHandles[$normalizedHandle] = true;
            $summary['enrolled']++;
            $summary['recipients'][] = $recipient;
        }

        $search->update([
            'last_run_at' => $timestamp,
            'last_discovered_count' => $items->count(),
            'last_enrolled_count' => $summary['enrolled'],
        ]);

        return $summary;
    }

    /**
     * Build the full 7-step LinkedIn opportunity sequence:
     * comment -> connect -> DM 0 (post-context warm bridge) -> DM 1 (offer) -> DM 2..4 (coherent follow-ups).
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildLinkedinOpportunitySequenceSteps(?int $teamId, ?OpportunitySearch $search = null): array
    {
        $steps = [
            [
                'step' => 1,
                'action' => 'comment',
                'delay_hours' => 0,
                'wait_for_reply' => false,
                'also_like' => true,
            ],
            [
                'step' => 2,
                'action' => 'connect',
                'delay_hours' => 0,
                'fallback_to_follow' => true,
            ],
            [
                'step' => 3,
                'action' => 'dm',
                'label' => 'DM 0',
                'delay_hours' => 2,
                'body' => '',
            ],
        ];

        $dmSequence = $this->resolvePeerLinkedinDmSequence($teamId, $search);
        if ($dmSequence === null) {
            $dmSequence = $this->buildFallbackLinkedinDmSequence($search);
        }

        $offerStep = $dmSequence['offer'];
        $steps[] = [
            'step' => 4,
            'action' => 'dm',
            'label' => 'DM 1',
            'delay_hours' => max(24, (int) ($offerStep['delay_hours'] ?? 24)),
            'body' => trim((string) ($offerStep['body'] ?? '')),
        ];

        $stepNum = 5;
        $dmLabelIndex = 2;
        foreach (array_slice($dmSequence['follow_ups'], 0, 3) as $fu) {
            $steps[] = [
                'step' => $stepNum++,
                'action' => 'follow_up',
                'label' => 'DM '.$dmLabelIndex++,
                'delay_hours' => max(24, (int) ($fu['delay_hours'] ?? 72)),
                'body' => trim((string) ($fu['body'] ?? '')),
            ];
        }

        return $steps;
    }

    /**
     * Resolve the best-matching peer LinkedIn campaign's full 4-step DM sequence (DM 1 offer + DM 2..4 follow-ups)
     * using topic overlap against the OpportunitySearch, excluding Opportunity:* campaigns.
     *
     * @return array{offer: array<string, mixed>, follow_ups: array<int, array<string, mixed>>}|null
     */
    protected function resolvePeerLinkedinDmSequence(?int $teamId, ?OpportunitySearch $search = null): ?array
    {
        $peers = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('platform', LinkedinCampaign::PLATFORM_LINKEDIN)
            ->whereIn('status', [LinkedinCampaign::STATUS_ACTIVE, LinkedinCampaign::STATUS_PAUSED])
            ->where('name', 'not like', 'Opportunity:%')
            ->when(
                $search && $search->linkedin_campaign_id,
                fn ($q) => $q->where('id', '!=', $search->linkedin_campaign_id)
            )
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $candidates = [];
        foreach ($peers as $peer) {
            $peerSteps = is_array($peer->sequence_steps) ? $peer->sequence_steps : [];
            $offerStep = null;
            $followUps = [];

            foreach ($peerSteps as $s) {
                if (! is_array($s)) {
                    continue;
                }
                $action = strtolower(trim((string) ($s['action'] ?? '')));
                $body = trim((string) ($s['body'] ?? ''));
                if ($body === '') {
                    continue;
                }
                if ($action === 'dm' && $offerStep === null) {
                    $offerStep = $s;
                } elseif ($action === 'follow_up') {
                    $followUps[] = $s;
                }
            }

            if ($offerStep !== null && count($followUps) >= 2) {
                $candidates[] = [
                    'peer' => $peer,
                    'offer' => $offerStep,
                    'follow_ups' => array_slice($followUps, 0, 3),
                ];
            }
        }

        if ($candidates === []) {
            return null;
        }

        if ($search === null) {
            return [
                'offer' => $candidates[0]['offer'],
                'follow_ups' => $candidates[0]['follow_ups'],
            ];
        }

        $searchTokens = $this->extractTopicTokens(implode(' ', array_filter([
            (string) ($search->name ?? ''),
            (string) ($search->query ?? ''),
            (string) ($search->offer_context ?? ''),
        ])));

        if ($searchTokens === []) {
            return null;
        }

        $bestCandidate = null;
        $bestScore = 0;

        foreach ($candidates as $candidate) {
            $nameTokens = $this->extractTopicTokens((string) ($candidate['peer']->name ?? ''));
            $bodyParts = [(string) ($candidate['offer']['body'] ?? '')];
            foreach ($candidate['follow_ups'] as $fu) {
                $bodyParts[] = (string) ($fu['body'] ?? '');
            }
            $bodyTokens = $this->extractTopicTokens(implode(' ', $bodyParts));

            $nameMatches = count(array_intersect($searchTokens, $nameTokens));
            $bodyMatches = count(array_intersect($searchTokens, $bodyTokens));
            $score = ($nameMatches * 3) + $bodyMatches;

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestCandidate = $candidate;
            }
        }

        if ($bestCandidate === null || $bestScore <= 0) {
            return null;
        }

        return [
            'offer' => $bestCandidate['offer'],
            'follow_ups' => $bestCandidate['follow_ups'],
        ];
    }

    /**
     * Build a coherent 4-step Proof-First fallback DM sequence (DM 1 offer + DM 2..4 follow-ups)
     * anchored to the OpportunitySearch topic/offer when no peer campaign matches.
     *
     * @return array{offer: array<string, mixed>, follow_ups: array<int, array<string, mixed>>}
     */
    protected function buildFallbackLinkedinDmSequence(?OpportunitySearch $search): array
    {
        $topic = $this->resolveSearchOfferTopic($search);

        return [
            'offer' => [
                'action' => 'dm',
                'delay_hours' => 24,
                'body' => "Hi {{first_name}}, if we could automate {$topic} for {{company|your team}} — live in 14 days, starting with a 5-day sandbox sprint before anything touches production — would you be open to seeing a 1-page breakdown of how it works?",
            ],
            'follow_ups' => [
                [
                    'action' => 'follow_up',
                    'delay_hours' => 72,
                    'body' => "Hi {{first_name}}, quick follow-up on {$topic} — happy to send over a concrete before/after workflow example showing how we automate the handoff end-to-end if it's useful.",
                ],
                [
                    'action' => 'follow_up',
                    'delay_hours' => 96,
                    'body' => "Hi {{first_name}}, quick note in case you're wondering about disruption on {$topic}: it plugs into your existing tools as a standalone layer so your team keeps full control with zero rebuilds. Worth a quick look?",
                ],
                [
                    'action' => 'follow_up',
                    'delay_hours' => 120,
                    'body' => "Hi {{first_name}}, closing the loop so I don't crowd your inbox. If someone else at {{company|your team}} owns {$topic}, happy to pass along a 90-second walkthrough instead.",
                ],
            ],
        ];
    }

    /**
     * Sync an existing LinkedIn OpportunitySearch's linked campaign sequence to the 7-step DM 0..DM 4 structure,
     * and optionally scrub polluted connect_note_template text from unsent recipients' dm_draft metadata.
     *
     * @return array{updated_campaign: bool, scrubbed_recipients: int}
     */
    public function syncCampaignSequenceForSearch(OpportunitySearch $search, bool $scrubPollutedDmDrafts = false): array
    {
        $result = ['updated_campaign' => false, 'scrubbed_recipients' => 0];

        if ($search->effectivePlatform() !== LinkedinCampaign::PLATFORM_LINKEDIN || ! $search->linkedin_campaign_id) {
            return $result;
        }

        $campaign = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)->find($search->linkedin_campaign_id);
        if (! $campaign) {
            return $result;
        }

        $campaign->update([
            'sequence_steps' => $this->buildLinkedinOpportunitySequenceSteps($search->team_id, $search),
        ]);
        $result['updated_campaign'] = true;

        if (! $scrubPollutedDmDrafts) {
            return $result;
        }

        $connectTemplate = trim((string) ($search->connect_note_template ?? ''));
        $recipients = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_id', $campaign->id)
            ->where('current_step', '<', 3)
            ->whereNotIn('status', [
                LinkedinCampaignRecipient::STATUS_REPLIED,
                LinkedinCampaignRecipient::STATUS_COMPLETED,
                LinkedinCampaignRecipient::STATUS_SKIPPED,
            ])
            ->get();

        foreach ($recipients as $recipient) {
            $meta = is_array($recipient->metadata) ? $recipient->metadata : [];
            $existingDraft = trim((string) ($meta['dm_draft'] ?? ''));
            if ($existingDraft === '') {
                continue;
            }

            $isPolluted = ($connectTemplate !== '' && stripos($existingDraft, $connectTemplate) !== false)
                || stripos($existingDraft, 'connecting to share ideas') !== false;

            if (! $isPolluted) {
                continue;
            }

            $opportunity = ! empty($meta['opportunity_id'])
                ? Opportunity::withoutGlobalScope(BelongsToTeamsScope::class)->find((int) $meta['opportunity_id'])
                : null;

            if ($opportunity instanceof Opportunity) {
                $cleanDraft = $this->buildLinkedinPostContextDm($opportunity, $search);
            } else {
                $firstName = trim((string) (preg_split('/\s+/', trim((string) ($recipient->display_name ?? '')), 2)[0] ?? 'there')) ?: 'there';
                $topic = $this->resolveSearchOfferTopic($search);
                $cleanDraft = "Hi {$firstName}, thanks for connecting — enjoyed your post on {$topic}. Curious how you're currently handling that on your side?";
            }

            $meta['dm_draft'] = $cleanDraft;
            $recipient->update(['metadata' => $meta]);
            $result['scrubbed_recipients']++;
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    protected function extractTopicTokens(string $text): array
    {
        $normalized = mb_strtolower($text, 'UTF-8');
        $normalized = (string) preg_replace('/\{\{[^}]+\}\}/', ' ', $normalized);
        $rawTokens = preg_split('/[^a-z0-9]+/', $normalized) ?: [];

        $stopwords = [
            'a', 'an', 'and', 'are', 'as', 'at', 'be', 'been', 'being', 'build', 'built',
            'business', 'businesses', 'by', 'can', 'company', 'connect', 'connecting', 'could',
            'day', 'days', 'do', 'does', 'for', 'from', 'get', 'happy', 'have', 'here', 'hi',
            'how', 'if', 'in', 'into', 'is', 'it', 'its', 'just', 'like', 'linkedin', 'live',
            'look', 'more', 'most', 'note', 'of', 'on', 'one', 'opportunity', 'or', 'our',
            'out', 'own', 'owns', 'quick', 'run', 'saw', 'search', 'searchers', 'share', 'so',
            'someone', 'sprint', 'starting', 'system', 'systems', 'team', 'teams', 'techfusion',
            'that', 'the', 'their', 'them', 'they', 'thing', 'this', 'to', 'up', 'usually',
            'we', 'what', 'when', 'will', 'with', 'without', 'would', 'you', 'your',
            'automate', 'automated', 'automation', 'buyer', 'buyers',
        ];
        $stopMap = array_flip($stopwords);

        $synonyms = [
            'enquiries' => 'lead',
            'enquiry' => 'lead',
            'inquiries' => 'lead',
            'inquiry' => 'lead',
            'leads' => 'lead',
            'reply' => 'response',
            'replies' => 'response',
            'responding' => 'response',
            'rfqs' => 'rfq',
            'suppliers' => 'supplier',
            'workflows' => 'workflow',
            'integrations' => 'integration',
            'operations' => 'ops',
        ];

        $tokens = [];
        foreach ($rawTokens as $token) {
            if (strlen($token) < 2 || isset($stopMap[$token])) {
                continue;
            }
            $canonical = $synonyms[$token] ?? $token;
            $tokens[$canonical] = true;
        }

        return array_keys($tokens);
    }

    protected function resolveSearchOfferTopic(?OpportunitySearch $search): string
    {
        $raw = trim((string) ($search?->offer_context ?: $search?->query ?: $search?->name ?: ''));
        $raw = self::normalizePlainText($raw);
        $raw = (string) preg_replace('/^(?:how\s+(?:do|can|to)\s+(?:you|we|teams?)\s+(?:automate|handle|manage|fix|solve|improve)\s+)/i', '', $raw);
        $raw = trim($raw, " \t\n\r\0\x0B?.!");

        if ($raw === '') {
            return 'this workflow';
        }

        return Str::limit($raw, 80, '');
    }

    /**
     * Enroll previously manually-engaged LinkedIn opportunities (acted/attempted) into the
     * search's linked campaign starting at Step 2 (Connect -> DM -> Follow-ups) so we never
     * double-comment on posts you already commented on manually.
     *
     * @return array{enrolled: int, skipped_no_profile: int, skipped_dedupe: int, skipped_blocked: int}
     */
    public function enrollEngagedBacklogForSearch(
        OpportunitySearch $search,
        int $limit = 50,
        ?CarbonInterface $now = null
    ): array {
        $timestamp = $now ? Carbon::instance($now) : now();
        $summary = [
            'enrolled' => 0,
            'skipped_no_profile' => 0,
            'skipped_dedupe' => 0,
            'skipped_blocked' => 0,
        ];

        if ($search->effectivePlatform() !== LinkedinCampaign::PLATFORM_LINKEDIN || ! $search->linkedin_campaign_id) {
            return $summary;
        }

        $campaign = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)->find($search->linkedin_campaign_id);
        if (! $campaign) {
            return $summary;
        }

        $minIntent = $search->effectiveMinIntentScore();
        $outreach = $this->outreachService ?? app(LinkedinOutreachService::class);
        $recentlyContactedHandles = $this->loadRecentContactedHandles(
            $campaign->team_id,
            LinkedinCampaign::PLATFORM_LINKEDIN,
            OpportunitySearch::DEFAULT_LINKEDIN_AUTHOR_DEDUPE_DAYS,
            $timestamp
        );

        $engagedOpps = Opportunity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $search->team_id !== null,
                fn ($q) => $q->where('team_id', $search->team_id),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('platform', LinkedinCampaign::PLATFORM_LINKEDIN)
            ->whereIn('status', [Opportunity::STATUS_ACTED, Opportunity::STATUS_ATTEMPTED])
            ->where('intent_score', '>=', $minIntent)
            ->latest('id')
            ->limit(max(1, $limit))
            ->get();

        $seenInBatch = [];

        foreach ($engagedOpps as $opportunity) {
            $profileUrl = $this->resolveProfileUrl($opportunity, LinkedinCampaign::PLATFORM_LINKEDIN);
            if (! $profileUrl || ! self::isPersonalLinkedinProfileUrl($profileUrl)) {
                $summary['skipped_no_profile']++;

                continue;
            }

            $normalizedHandle = LinkedinCampaignRecipient::normalizeProfileUrl(LinkedinCampaign::PLATFORM_LINKEDIN, $profileUrl);
            if (! $normalizedHandle) {
                $summary['skipped_no_profile']++;

                continue;
            }

            if (isset($seenInBatch[$normalizedHandle]) || isset($recentlyContactedHandles[$normalizedHandle])) {
                $summary['skipped_dedupe']++;

                continue;
            }

            $lead = $this->resolveOrCreateLead($opportunity, $campaign, LinkedinCampaign::PLATFORM_LINKEDIN, $profileUrl, $normalizedHandle);
            if ($lead->isChannelBlocked(LinkedinCampaign::PLATFORM_LINKEDIN)) {
                $summary['skipped_blocked']++;

                continue;
            }

            $enrollResult = $outreach->enrollLeads($campaign, collect([$lead]));
            if ($enrollResult['enrolled'] === 0 || empty($enrollResult['recipients'])) {
                if (($enrollResult['skipped_blocked'] ?? 0) > 0) {
                    $summary['skipped_blocked']++;
                } else {
                    $summary['skipped_dedupe']++;
                }

                continue;
            }

            /** @var LinkedinCampaignRecipient $recipient */
            $recipient = $enrollResult['recipients'][0];
            $sourceUrl = trim((string) $opportunity->source_url);
            $connectNote = $this->generateAiConnectNoteForOpportunity($opportunity, $campaign, $search, $sourceUrl);
            if ($connectNote === '') {
                $connectNote = $this->buildLinkedinConnectNote($opportunity, $search);
            }
            $dmDraft = trim((string) ($opportunity->dm_draft ?? ''));
            if ($dmDraft === '') {
                $dmDraft = $this->buildLinkedinPostContextDm($opportunity, $search);
            }

            $meta = array_merge(is_array($recipient->metadata) ? $recipient->metadata : [], array_filter([
                'source' => 'opportunity_engaged_backlog',
                'opportunity_id' => $opportunity->id,
                'opportunity_search_id' => $search->id,
                'discovered_post_url' => $sourceUrl !== '' ? $sourceUrl : null,
                'latest_post_url' => $sourceUrl !== '' ? $sourceUrl : null,
                'opportunity_snippet' => mb_substr(trim((string) $opportunity->snippet), 0, 500),
                'opportunity_intent_score' => (int) $opportunity->intent_score,
                'connect_note' => $connectNote,
                'dm_draft' => $dmDraft,
                'manual_comment_assumed' => true,
            ], static fn ($v) => $v !== null));

            // Start at Step 1 completed (in_sequence) so Step 2 (Connect -> DM -> Follow-ups) fires next
            // without double-commenting on a post the operator already engaged with manually.
            $recipient->update([
                'status' => LinkedinCampaignRecipient::STATUS_IN_SEQUENCE,
                'current_step' => 1,
                'next_action_at' => $timestamp,
                'metadata' => $meta,
            ]);

            if (! $opportunity->lead_id) {
                $opportunity->update(['lead_id' => $lead->id]);
            }

            $seenInBatch[$normalizedHandle] = true;
            $recentlyContactedHandles[$normalizedHandle] = true;
            $summary['enrolled']++;
        }

        return $summary;
    }

    /**
     * Alias for enrollOpportunitiesForSearch().
     *
     * @param  Collection<int, Opportunity>|array<int, Opportunity>  $opportunities
     * @return array<string, mixed>
     */
    public function enrollFromSearch(
        OpportunitySearch $search,
        Collection|array $opportunities,
        ?CarbonInterface $now = null
    ): array {
        return $this->enrollOpportunitiesForSearch($search, $opportunities, $now);
    }

    public static function isValidXStatusUrl(string $url): bool
    {
        return preg_match('#^https?://(?:www\.|mobile\.)?(?:x|twitter)\.com/([a-z0-9_]{1,15})/status/(\d+)#i', trim($url)) === 1;
    }

    public static function isPersonalLinkedinProfileUrl(string $url): bool
    {
        return preg_match('~^https?://(?:www\.)?linkedin\.com/in/[^/?#]+~i', trim($url)) === 1;
    }

    public static function isValidLinkedinPostUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return false;
        }

        return preg_match(
            '~^https?://(?:www\.|m\.)?linkedin\.com/(?:posts/[^/?#]+|feed/update/urn:li:(?:activity|ugcPost|share):\d+|groups/\d+)~i',
            $trimmed
        ) === 1;
    }

    public static function isLinkedinGroupUrl(string $url): bool
    {
        return preg_match('~linkedin\.com/groups/\d+~i', trim($url)) === 1;
    }

    public static function buildLinkedinSyntheticHandle(string $postUrl): string
    {
        if (preg_match('/urn:li:(?:activity|ugcPost|share):(\d+)/i', $postUrl, $m) === 1) {
            return 'post:'.$m[1];
        }
        if (preg_match('/-activity-(\d+)/i', $postUrl, $m) === 1) {
            return 'post:'.$m[1];
        }

        return 'post:'.substr(sha1(strtolower(trim($postUrl))), 0, 12);
    }

    protected function resolveAccountKey(?int $teamId, string $platform, ?string $explicitKey = null): string
    {
        $trimmed = trim((string) ($explicitKey ?? ''));
        if ($trimmed !== '' && $trimmed !== 'default') {
            return $trimmed;
        }

        $activePeerKey = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('platform', $platform)
            ->where('account_key', '!=', 'default')
            ->whereNotNull('account_key')
            ->orderByRaw("CASE status WHEN 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('last_worker_heartbeat_at')
            ->orderByDesc('updated_at')
            ->value('account_key');

        if (is_string($activePeerKey) && trim($activePeerKey) !== '') {
            return trim($activePeerKey);
        }

        return $trimmed !== '' ? $trimmed : 'default';
    }

    protected function resolveOpportunityCampaignPriority(?int $teamId, string $platform): int
    {
        $maxPeerPriority = (int) LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('platform', $platform)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE)
            ->max('priority');

        if ($maxPeerPriority > self::DEFAULT_CAMPAIGN_PRIORITY) {
            return $maxPeerPriority + 50;
        }

        return self::DEFAULT_CAMPAIGN_PRIORITY;
    }

    protected function enrollDeferredProfileOpportunity(
        LinkedinCampaign $campaign,
        Lead $lead,
        string $postUrl,
        string $syntheticHandle,
        Carbon $now
    ): ?LinkedinCampaignRecipient {
        $existing = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('linkedin_campaign_id', $campaign->id)
            ->where('normalized_handle', $syntheticHandle)
            ->first();

        if ($existing !== null) {
            return null;
        }

        $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)->create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $campaign->team_id,
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'person_id' => $lead->person_id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => '',
            'profile_url' => $postUrl,
            'normalized_linkedin_slug' => null,
            'normalized_handle' => $syntheticHandle,
            'status' => LinkedinCampaignRecipient::STATUS_QUEUED,
            'current_step' => 0,
            'next_action_at' => $now,
        ]);

        $campaign->increment('total_recipients');

        return $recipient;
    }

    protected function generateAiCommentDraftForOpportunity(
        Opportunity $opportunity,
        LinkedinCampaign $campaign,
        OpportunitySearch $search,
        string $sourceUrl,
        string $platform
    ): string {
        try {
            $profile = WorkspaceProfile::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when(
                    $campaign->team_id !== null,
                    fn ($q) => $q->where('team_id', $campaign->team_id),
                    fn ($q) => $q->whereNull('team_id')
                )
                ->first();

            $offerBrief = $profile ? $profile->resolvedOfferBrief($search->offer_context) : (string) ($search->offer_context ?? '');

            $result = app(VoiceDraftingEngine::class)->draft([
                'surface' => AiGenerationLog::SURFACE_OPPORTUNITY_COMMENT,
                'platform' => $platform,
                'team_id' => $campaign->team_id,
                'account_key' => $campaign->effectiveAccountKey(),
                'target_type' => Opportunity::class,
                'target_id' => (int) $opportunity->id,
                'post_text' => (string) ($opportunity->snippet ?: $opportunity->title),
                'post_url' => $sourceUrl,
                'post_author' => $opportunity->author_name,
                'post_tone' => $opportunity->post_tone ?? null,
                'offer_context' => $offerBrief !== '' ? $offerBrief : null,
                'include_offer' => in_array((string) ($opportunity->draft_mode ?? ''), ['direct_solution', 'soft_pivot', 'dm_bridge'], true),
                'variants' => 1,
                'headless' => true,
                'max_chars' => $platform === LinkedinCampaign::PLATFORM_X ? self::X_MAX_REPLY_CHARS : 780,
            ]);

            $draft = $this->sanitizeCommentDraft((string) ($result['draft'] ?? ''), $platform);
            if ($draft !== '') {
                $oppUpdates = ['ai_draft' => $draft];
                if (! empty($result['generation_log_id']) && Schema::hasColumn($opportunity->getTable(), 'ai_generation_log_id')) {
                    $oppUpdates['ai_generation_log_id'] = (int) $result['generation_log_id'];
                }
                $opportunity->update($oppUpdates);

                return $draft;
            }
        } catch (\Throwable) {
            // Fall back to deterministic context comment if AI provider is unavailable.
        }

        return '';
    }

    protected function generateAiConnectNoteForOpportunity(
        Opportunity $opportunity,
        LinkedinCampaign $campaign,
        OpportunitySearch $search,
        string $sourceUrl
    ): string {
        if (app()->runningUnitTests()) {
            return '';
        }

        try {
            $authorName = trim((string) ($opportunity->author_name ?? ''));
            $firstName = trim((string) (preg_split('/\s+/', ltrim($authorName, '@'), 2)[0] ?? 'there')) ?: 'there';
            $customTail = trim((string) ($search->connect_note_template ?? ''));
            $tailHint = $customTail !== ''
                ? "Naturally weave in this angle without sounding pasted or salesy: \"{$customTail}\"."
                : 'Keep it warm, peer-to-peer, and low-pressure.';

            $profile = WorkspaceProfile::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when(
                    $campaign->team_id !== null,
                    fn ($q) => $q->where('team_id', $campaign->team_id),
                    fn ($q) => $q->whereNull('team_id')
                )
                ->first();

            $offerBrief = $profile ? $profile->resolvedOfferBrief($search->offer_context) : (string) ($search->offer_context ?? '');

            $result = app(VoiceDraftingEngine::class)->draft([
                'surface' => AiGenerationLog::SURFACE_OPPORTUNITY_DM,
                'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
                'team_id' => $campaign->team_id,
                'account_key' => $campaign->effectiveAccountKey(),
                'target_type' => Opportunity::class,
                'target_id' => (int) $opportunity->id,
                'post_text' => (string) ($opportunity->snippet ?: $opportunity->title),
                'post_url' => $sourceUrl,
                'post_author' => $opportunity->author_name,
                'post_tone' => $opportunity->post_tone ?? null,
                'offer_context' => $offerBrief !== '' ? $offerBrief : null,
                'include_offer' => $customTail !== '',
                'custom_instruction' => "Write ONE concise LinkedIn connection request note to {$firstName} (strictly under 250 characters, plain standard text, NO quotes, NO em-dashes, NO ellipses). NEVER copy, paste, or quote the post title or sentences verbatim. Instead, synthesize the core theme of their post into a few natural words in your own voice, mention you just commented on their post, and invite them to connect. {$tailHint}",
                'variants' => 1,
                'headless' => true,
                'max_chars' => 260,
            ]);

            if (($result['model'] ?? '') === 'fallback') {
                return '';
            }

            $raw = trim((string) ($result['draft'] ?? ''));
            if ($raw === '') {
                return '';
            }

            $clean = self::normalizePlainText($raw);
            $clean = trim((string) preg_replace('#https?://\S+#i', '', $clean));
            $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

            if ($clean === '') {
                return '';
            }

            if (mb_strlen($clean, 'UTF-8') > self::LINKEDIN_CONNECT_NOTE_MAX_CHARS) {
                $clean = rtrim(mb_substr($clean, 0, self::LINKEDIN_CONNECT_NOTE_MAX_CHARS - 1, 'UTF-8')).'…';
            }

            return $clean;
        } catch (\Throwable) {
            return '';
        }
    }

    protected static function normalizePlainText(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if (is_string($normalized) && $normalized !== '') {
                $text = $normalized;
            }
        }

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    protected function buildLinkedinPostContextComment(Opportunity $opportunity, OpportunitySearch $search): string
    {
        $topic = trim((string) ($opportunity->title ?: $opportunity->matched_keyword ?: $search->query ?: 'this workflow'));
        $topic = Str::limit((string) (preg_replace('/\s+/', ' ', $topic) ?? $topic), 90, '...');

        return $this->sanitizeCommentDraft(
            "Really appreciate you breaking this down around {$topic}. The handoff and follow-up layer is usually where teams lose the most momentum — curious what part of the workflow has been the biggest bottleneck for you so far?",
            LinkedinCampaign::PLATFORM_LINKEDIN
        );
    }

    protected function buildLinkedinPostContextDm(Opportunity $opportunity, OpportunitySearch $search): string
    {
        $authorName = trim((string) ($opportunity->author_name ?? ''));
        $firstName = trim((string) (preg_split('/\s+/', ltrim($authorName, '@'), 2)[0] ?? 'there')) ?: 'there';
        $rawTopic = trim((string) ($opportunity->matched_keyword ?: $this->resolveSearchOfferTopic($search)));
        $topic = Str::limit(self::normalizePlainText($rawTopic) ?: 'your recent post', 60, '');

        return "Hi {$firstName}, thanks for connecting — enjoyed your post on {$topic}. Curious how you're currently handling that on your side?";
    }

    public static function isValidInstagramPostUrl(string $url): bool
    {
        return preg_match('~^https?://(?:www\.|m\.|mbasic\.)?instagram\.com/(?:p|reel|reels|tv)/[^/?#]+~i', trim($url)) === 1;
    }

    public static function isValidFacebookPostUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return false;
        }

        return preg_match(
            '~^https?://(?:www\.|m\.|mbasic\.|web\.)?(?:facebook\.com|fb\.com|fb\.watch)/(?:groups/[^/?#]+/(?:posts|permalink)/\d+|permalink\.php|story\.php|[^/?#]+/(?:posts|videos|photos)/|reel/|share/p/|watch/?\?v=)~i',
            $trimmed
        ) === 1;
    }

    public static function isFacebookGroupUrl(string $url): bool
    {
        return preg_match('~facebook\.com/groups/[^/?#]+~i', trim($url)) === 1;
    }

    public static function extractFacebookGroupUrl(string $url): ?string
    {
        if (preg_match('~^https?://(?:www\.|m\.|mbasic\.|web\.)?facebook\.com/groups/([^/?#]+)~i', trim($url), $m) === 1) {
            return 'https://www.facebook.com/groups/'.$m[1].'/';
        }

        return null;
    }

    public static function isFacebookGroupUserUrl(string $url): bool
    {
        return preg_match('~facebook\.com/groups/[^/?#]+/user/\d+~i', trim($url)) === 1;
    }

    /**
     * Exclude known Facebook Business/Brand Pages so DM-oriented Opportunity Campaigns
     * prioritize personal profiles (including group-scoped personal authors).
     */
    public static function isFacebookPageOpportunity(Opportunity $opportunity, string $profileUrl): bool
    {
        $oppMeta = is_array($opportunity->metadata) ? $opportunity->metadata : [];
        if (($oppMeta['is_page'] ?? false) === true) {
            return true;
        }
        $authorType = strtolower(trim((string) ($oppMeta['author_type'] ?? '')));
        if (in_array($authorType, ['page', 'business_page', 'brand_page'], true)) {
            return true;
        }

        $lowerUrl = strtolower(trim($profileUrl));
        if (preg_match('~facebook\.com/(?:pages|pg|business|brand)/~i', $lowerUrl) === 1) {
            return true;
        }

        return false;
    }

    protected function buildFacebookPostContextDm(
        Opportunity $opportunity,
        OpportunitySearch $search
    ): string {
        $authorName = trim((string) ($opportunity->author_name ?? ''));
        $firstName = trim((string) (preg_split('/\s+/', ltrim($authorName, '@'), 2)[0] ?? 'there')) ?: 'there';
        $topic = trim((string) ($opportunity->title ?: $opportunity->matched_keyword ?: $search->query ?: 'that post'));
        $topic = Str::limit(preg_replace('/\s+/', ' ', $topic) ?? $topic, 80, '...');
        $customTail = trim((string) ($search->connect_note_template ?? ''));

        $opener = "Hey {$firstName}, just commented on your post about {$topic}";
        $tail = $customTail !== ''
            ? $customTail
            : 'happy to share a few notes here if helpful.';

        return trim($opener.' — '.$tail);
    }

    /**
     * Build a personalized post/comment-context Instagram DM for Type A (commenter) or Type B (post author).
     *
     * @param  array<string, mixed>  $oppMeta
     */
    protected function buildInstagramPostContextDm(
        Opportunity $opportunity,
        OpportunitySearch $search,
        bool $isCommenterOpportunity,
        array $oppMeta = []
    ): string {
        $authorName = trim((string) ($opportunity->author_name ?? ''));
        $firstName = trim((string) (preg_split('/\s+/', ltrim($authorName, '@'), 2)[0] ?? 'there')) ?: 'there';
        $topic = trim((string) ($opportunity->title ?: $opportunity->matched_keyword ?: $search->query ?: 'that post'));
        $topic = Str::limit(preg_replace('/\s+/', ' ', $topic) ?? $topic, 80, '...');
        $parentAuthor = ltrim(trim((string) ($oppMeta['parent_post_author'] ?? '')), '@');
        $customTail = trim((string) ($search->connect_note_template ?? ''));

        if ($isCommenterOpportunity) {
            $opener = $parentAuthor !== ''
                ? "Hey {$firstName}, saw your comment on @{$parentAuthor}'s post and dropped a quick reply"
                : "Hey {$firstName}, saw your comment about {$topic} and dropped a quick reply";
        } else {
            $opener = "Hey {$firstName}, just commented on your post about {$topic}";
        }

        $tail = $customTail !== ''
            ? $customTail
            : 'happy to share a few notes here if helpful.';

        return trim($opener.' — '.$tail);
    }

    public static function sanitizeXReplyCopy(string $text): string
    {
        $stripped = (string) preg_replace('#https?://\S+#i', '', $text);
        $stripped = trim((string) preg_replace('/\s+/', ' ', $stripped));

        if (mb_strlen($stripped, 'UTF-8') > self::X_MAX_REPLY_CHARS) {
            return rtrim(mb_substr($stripped, 0, self::X_MAX_REPLY_CHARS - 1, 'UTF-8')).'…';
        }

        return $stripped;
    }

    protected function buildLinkedinConnectNote(Opportunity $opportunity, OpportunitySearch $search): string
    {
        $authorName = trim((string) ($opportunity->author_name ?? ''));
        $firstName = trim((string) (preg_split('/\s+/', ltrim($authorName, '@'), 2)[0] ?? 'there')) ?: 'there';
        $topic = self::normalizePlainText((string) ($opportunity->matched_keyword ?: $search->query ?: 'your recent post'));
        $topic = Str::limit($topic, 60, '');
        $customTail = trim((string) ($search->connect_note_template ?? ''));

        $note = "Hi {$firstName}, just commented on your post about {$topic}.";
        if ($customTail !== '') {
            $note .= ' '.ucfirst($customTail);
        } else {
            $note .= ' Would love to connect.';
        }

        if (mb_strlen($note, 'UTF-8') > self::LINKEDIN_CONNECT_NOTE_MAX_CHARS) {
            return rtrim(mb_substr($note, 0, self::LINKEDIN_CONNECT_NOTE_MAX_CHARS - 1, 'UTF-8')).'…';
        }

        return $note;
    }

    protected function logDuplicateAuthorNote(
        LinkedinCampaign $campaign,
        string $platform,
        string $normalizedHandle,
        Opportunity $opportunity
    ): void {
        try {
            $existingRecipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('platform', $platform)
                ->where('normalized_handle', $normalizedHandle)
                ->whereNotNull('lead_id')
                ->latest('id')
                ->first();

            $lead = $existingRecipient?->lead_id
                ? Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($existingRecipient->lead_id)
                : null;

            if (! $lead || ! method_exists($lead, 'notes')) {
                return;
            }

            $lead->notes()->create([
                'content' => "[{$campaign->name}] New high-intent {$platform} post detected (already enrolled; skipped duplicate): {$opportunity->source_url}",
            ]);
        } catch (\Throwable) {
            // Non-fatal if notes relation/table is unavailable in minimal test schemas.
        }
    }

    protected function sanitizeCommentDraft(string $draft, string $platform): string
    {
        $trimmed = trim($draft);
        if ($trimmed === '') {
            return '';
        }

        if ($platform === LinkedinCampaign::PLATFORM_X) {
            return self::sanitizeXReplyCopy($trimmed);
        }

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            $cleaned = trim((string) preg_replace('#https?://\S+#i', '', $trimmed));
            $cleaned = trim((string) preg_replace('/[ \t]+/', ' ', $cleaned));

            return mb_strlen($cleaned, 'UTF-8') > 800
                ? rtrim(mb_substr($cleaned, 0, 799, 'UTF-8')).'…'
                : $cleaned;
        }

        return $trimmed;
    }

    /**
     * @return array<string, true>
     */
    protected function loadRecentContactedHandles(?int $teamId, string $platform, int $dedupeDays, Carbon $now): array
    {
        if ($dedupeDays <= 0) {
            return [];
        }

        $cutoff = $now->copy()->subDays($dedupeDays);

        $rows = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('platform', $platform)
            ->where('created_at', '>=', $cutoff)
            ->whereNotNull('normalized_handle')
            ->pluck('normalized_handle');

        $handles = [];
        foreach ($rows as $handle) {
            $normalized = strtolower(trim((string) $handle));
            if ($normalized !== '') {
                $handles[$normalized] = true;
            }
        }

        return $handles;
    }

    protected function resolveProfileUrl(Opportunity $opportunity, string $platform): ?string
    {
        $authorUrl = trim((string) ($opportunity->author_url ?? ''));
        if ($authorUrl !== '') {
            return $authorUrl;
        }

        $handle = ltrim(trim((string) ($opportunity->author_handle ?? '')), '@/');
        if ($platform === LinkedinCampaign::PLATFORM_X) {
            if ($handle === '' && preg_match('#^https?://(?:www\.|mobile\.)?(?:x|twitter)\.com/([a-z0-9_]{1,15})/status/#i', (string) $opportunity->source_url, $m) === 1) {
                $handle = $m[1];
            }

            return $handle !== '' ? 'https://x.com/'.$handle : null;
        }

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $handle !== '') {
            return 'https://www.linkedin.com/in/'.$handle;
        }

        if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && $handle !== '') {
            $cleanHandle = strtolower(trim($handle, '@/'));
            if ($cleanHandle !== '' && preg_match('/^[a-z0-9._]{1,30}$/', $cleanHandle) === 1) {
                return 'https://www.instagram.com/'.$cleanHandle.'/';
            }
        }

        if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK && $handle !== '') {
            $cleanHandle = trim($handle, '@/');
            if ($cleanHandle !== '') {
                if (ctype_digit($cleanHandle)) {
                    return 'https://www.facebook.com/profile.php?id='.$cleanHandle;
                }
                if (preg_match('/^[a-zA-Z0-9._-]{3,80}$/', $cleanHandle) === 1) {
                    return 'https://www.facebook.com/'.$cleanHandle;
                }
            }
        }

        return null;
    }

    protected function resolveOrCreateLead(
        Opportunity $opportunity,
        LinkedinCampaign $campaign,
        string $platform,
        string $profileUrl,
        string $normalizedHandle
    ): Lead {
        if ($opportunity->lead_id) {
            $existingLead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->find($opportunity->lead_id);
            if ($existingLead) {
                $this->backfillLeadProfile($existingLead, $platform, $profileUrl, $normalizedHandle);

                return $existingLead;
            }
        }

        $authorName = trim((string) ($opportunity->author_name ?: ('@'.$normalizedHandle)));
        $parts = preg_split('/\s+/', ltrim($authorName, '@'), 2) ?: [$normalizedHandle];
        $firstName = trim((string) ($parts[0] ?? $normalizedHandle)) ?: $normalizedHandle;
        $lastName = trim((string) ($parts[1] ?? ''));

        $personAttrs = [
            'external_id' => (string) Uuid::uuid4(),
            'team_id' => $campaign->team_id,
            'first_name' => Str::limit($firstName, 120, ''),
            'last_name' => $lastName !== '' ? Str::limit($lastName, 120, '') : null,
        ];

        $personTable = (new Person)->getTable();
        if ($platform === LinkedinCampaign::PLATFORM_X && Schema::hasColumn($personTable, 'x_handle')) {
            $personAttrs['x_handle'] = $normalizedHandle;
        }
        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $profileUrl !== '' && Schema::hasColumn($personTable, 'linkedin')) {
            $personAttrs['linkedin'] = $profileUrl;
        }
        if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && Schema::hasColumn($personTable, 'instagram')) {
            $personAttrs['instagram'] = $profileUrl;
        }
        if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK && Schema::hasColumn($personTable, 'facebook')) {
            $personAttrs['facebook'] = $profileUrl;
        }

        $person = Person::create($personAttrs);

        $leadAttrs = [
            'external_id' => (string) Uuid::uuid4(),
            'team_id' => $campaign->team_id,
            'person_id' => $person->id,
            'title' => Str::limit($opportunity->title ?: (ucfirst($platform).' Opportunity · '.$authorName), 180, ''),
            'description' => Str::limit((string) $opportunity->snippet, 500, ''),
        ];

        $leadTable = (new Lead)->getTable();
        if ($platform === LinkedinCampaign::PLATFORM_X && Schema::hasColumn($leadTable, 'x_handle')) {
            $leadAttrs['x_handle'] = $normalizedHandle;
        }
        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $profileUrl !== '' && Schema::hasColumn($leadTable, 'linkedin')) {
            $leadAttrs['linkedin'] = $profileUrl;
        }
        if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && Schema::hasColumn($leadTable, 'instagram')) {
            $leadAttrs['instagram'] = $profileUrl;
        }
        if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK && Schema::hasColumn($leadTable, 'facebook')) {
            $leadAttrs['facebook'] = $profileUrl;
        }

        $prevAutoEnroll = config('laravel-crm.auto_enroll_leads_in_campaigns');
        config(['laravel-crm.auto_enroll_leads_in_campaigns' => false]);

        try {
            return Lead::create($leadAttrs);
        } finally {
            config(['laravel-crm.auto_enroll_leads_in_campaigns' => $prevAutoEnroll]);
        }
    }

    protected function backfillLeadProfile(Lead $lead, string $platform, string $profileUrl, string $normalizedHandle): void
    {
        $leadTable = $lead->getTable();
        if ($platform === LinkedinCampaign::PLATFORM_X && Schema::hasColumn($leadTable, 'x_handle') && empty($lead->x_handle)) {
            $lead->forceFill(['x_handle' => $normalizedHandle])->saveQuietly();
        }
        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $profileUrl !== '' && Schema::hasColumn($leadTable, 'linkedin') && empty($lead->linkedin)) {
            $lead->forceFill(['linkedin' => $profileUrl])->saveQuietly();
        }
        if ($platform === LinkedinCampaign::PLATFORM_INSTAGRAM && Schema::hasColumn($leadTable, 'instagram') && empty($lead->instagram)) {
            $lead->forceFill(['instagram' => $profileUrl])->saveQuietly();
        }
        if ($platform === LinkedinCampaign::PLATFORM_FACEBOOK && Schema::hasColumn($leadTable, 'facebook') && empty($lead->facebook)) {
            $lead->forceFill(['facebook' => $profileUrl])->saveQuietly();
        }
    }
}
