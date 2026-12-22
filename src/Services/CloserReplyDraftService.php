<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;

class CloserReplyDraftService
{
    public const TWEAKS = ['default', 'push_for_call', 'shorter', 'soft_aaa'];

    public const OFFER_NEUTRAL = 'neutral_discovery';

    public function __construct(
        protected OutreachActivityService $activityService,
        protected ConversationIntelligenceService $intelligenceService,
        protected OutreachBrandVoiceService $brandVoiceService,
        protected OutreachLlmClient $llmClient,
        protected ?LeadHygieneService $hygieneService = null,
        protected ?AlertDigestService $alertDigestService = null
    ) {}

    /**
     * Sync the live message stream, resolve or create the Lead, assemble full CRM + C.L.O.S.E.R.
     * context, and generate a ready-to-send reply draft.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function draftReply(array $input, ?int $teamId = null, ?int $userId = null): array
    {
        $platform = strtolower(trim((string) ($input['platform'] ?? LinkedinCampaign::PLATFORM_LINKEDIN)));
        $rawHandle = trim((string) ($input['slug'] ?? $input['handle'] ?? $input['profile_url'] ?? ''));
        $participantName = trim((string) ($input['participant_name'] ?? ''));
        $profileUrl = trim((string) ($input['profile_url'] ?? ''));
        $threadUrl = trim((string) ($input['thread_url'] ?? ''));
        $accountKey = trim((string) ($input['account_key'] ?? '')) ?: 'default';
        $tweak = strtolower(trim((string) ($input['tweak'] ?? 'default')));
        if (! in_array($tweak, self::TWEAKS, true)) {
            $tweak = 'default';
        }
        $offerOverride = isset($input['offer_override']) ? trim((string) $input['offer_override']) : null;
        if ($offerOverride === '') {
            $offerOverride = null;
        }
        $createLeadIfMissing = (bool) ($input['create_lead_if_missing'] ?? true);
        $incomingMessages = is_array($input['messages'] ?? null) ? $input['messages'] : [];

        $resolved = $this->resolveOrCreateLead(
            $teamId,
            $userId,
            $platform,
            $rawHandle,
            $participantName,
            $profileUrl,
            $threadUrl,
            $createLeadIfMissing
        );

        /** @var Lead|null $lead */
        $lead = $resolved['lead'];
        /** @var Person|null $person */
        $person = $resolved['person'];
        $leadCreated = (bool) $resolved['lead_created'];
        $hygieneWarning = $resolved['hygiene_warning'] ?? null;

        $syncSummary = [
            'created' => 0,
            'upgraded' => 0,
            'deduplicated' => 0,
            'unmatched' => 0,
        ];

        if ($lead && $incomingMessages !== []) {
            $recipient = $this->findRecipientForLead($lead, $platform);
            $syncRes = $this->activityService->syncThreadTranscript(
                $teamId ?? $lead->team_id,
                $platform,
                $accountKey,
                $incomingMessages,
                [
                    'lead' => $lead,
                    'person' => $person,
                    'recipient' => $recipient,
                    'campaign' => $recipient?->campaign,
                    'handle' => $rawHandle,
                    'thread_url' => $threadUrl !== '' ? $threadUrl : null,
                    'source' => OutreachActivity::SOURCE_THREAD_SCRAPE,
                    'sync_mode' => 'live_closer_draft',
                ]
            );

            $syncSummary = [
                'created' => (int) ($syncRes['created'] ?? 0),
                'upgraded' => (int) ($syncRes['upgraded'] ?? 0),
                'deduplicated' => (int) ($syncRes['deduplicated'] ?? 0),
                'unmatched' => (int) ($syncRes['unmatched'] ?? 0),
            ];

            if (($syncSummary['created'] > 0 || $syncSummary['upgraded'] > 0) && $lead->id) {
                ConversationIntelligenceService::dispatchDebounced($lead->id);
            }
        }

        $effectiveTeamId = $teamId ?? $lead?->team_id;
        $availableOffers = $this->listAvailableOffers($effectiveTeamId);
        $resolvedOffer = $this->resolveOfferAndVoice($lead, $effectiveTeamId, $offerOverride);

        $transcript = $this->buildTranscript($lead, $incomingMessages, $platform, $participantName);
        $leadContext = $this->buildLeadContext($lead, $person, $participantName);
        $existingIntel = is_array($lead?->conversation_intelligence) ? $lead->conversation_intelligence : [];
        $existingSales = is_array($existingIntel['sales_insights'] ?? null) ? $existingIntel['sales_insights'] : [];

        $llmResult = $this->callLlm($platform, $transcript, $leadContext, $existingIntel, $existingSales, $resolvedOffer, $tweak);

        $stage = strtoupper(trim((string) ($llmResult['closer_stage'] ?? ($existingSales['closer_stage'] ?? 'C'))));
        if (! in_array($stage, ConversationIntelligenceService::CLOSER_STAGES, true)) {
            $stage = 'C';
        }
        $stageLabel = ConversationIntelligenceService::CLOSER_STAGE_LABELS[$stage] ?? 'Clarify';

        $draftText = trim((string) ($llmResult['draft'] ?? ''));
        if ($draftText === '') {
            $draftText = $this->fallbackDraft($participantName, $stage);
        }

        $bant = $this->normalizeBant(
            is_array($llmResult['bant_zombies'] ?? null) ? $llmResult['bant_zombies'] : ($existingSales['bant_zombies'] ?? [])
        );

        $leadUrl = null;
        if ($lead && \Illuminate\Support\Facades\Route::has('laravel-crm.leads.show')) {
            try {
                $leadUrl = route('laravel-crm.leads.show', $lead);
            } catch (\Throwable) {
                $leadUrl = null;
            }
        }

        return [
            'draft' => $draftText,
            'closer_stage' => $stage,
            'closer_stage_label' => $stageLabel,
            'tactic_used' => $this->cleanNullableString($llmResult['tactic_used'] ?? null),
            'rationale' => $this->cleanNullableString($llmResult['rationale'] ?? null),
            'next_closing_move' => $this->cleanNullableString($llmResult['next_closing_move'] ?? ($existingSales['next_closing_move'] ?? null)),
            'bant_zombies' => $bant,
            'tweak' => $tweak,
            'resolved_offer' => [
                'key' => $resolvedOffer['key'],
                'label' => $resolvedOffer['label'],
                'source' => $resolvedOffer['source'],
            ],
            'available_offers' => $availableOffers,
            'lead_id' => $lead?->id,
            'lead_created' => $leadCreated,
            'lead_url' => $leadUrl,
            'hygiene_warning' => $hygieneWarning,
            'sync_summary' => $syncSummary,
            'llm_status' => $llmResult !== null ? 'ok' : 'fallback',
        ];
    }

    /**
     * Resolve an existing Lead/Person by platform handle, opaque URN alias, thread URL,
     * or contact name; create on demand only when identity is non-opaque.
     *
     * @return array{lead: ?Lead, person: ?Person, lead_created: bool, hygiene_warning: ?string}
     */
    protected function resolveOrCreateLead(
        ?int $teamId,
        ?int $userId,
        string $platform,
        string $rawHandle,
        string $participantName,
        string $profileUrl,
        string $threadUrl,
        bool $createIfMissing
    ): array {
        $hygiene = $this->hygieneService ?? app(LeadHygieneService::class);

        $resolved = $rawHandle !== ''
            ? $this->activityService->resolveTargetByHandle($teamId, $platform, $rawHandle)
            : ['lead' => null, 'person' => null];

        /** @var Lead|null $lead */
        $lead = $resolved['lead'] ?? null;
        /** @var Person|null $person */
        $person = $resolved['person'] ?? null;

        if (! $lead && ($rawHandle !== '' || $threadUrl !== '')) {
            $byThreadOrUrn = $hygiene->resolveLeadByOpaqueUrnOrThread($teamId, $platform, $rawHandle, $threadUrl);
            $lead = $byThreadOrUrn['lead'] ?? null;
            $person = $person ?? ($byThreadOrUrn['person'] ?? null);
        }

        $cleanParticipantName = (LeadHygieneService::isOpaqueLinkedinHandle($participantName) || LeadHygieneService::isPlaceholderInboundName($participantName))
            ? ''
            : $participantName;

        if (! $lead && $cleanParticipantName !== '') {
            $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                ->where('title', 'like', '%'.$cleanParticipantName.'%')
                ->orderByDesc('updated_at')
                ->first();

            if (! $lead) {
                $nameParts = preg_split('/\s+/', trim($cleanParticipantName), 2) ?: [];
                if (count($nameParts) === 2) {
                    $matchedPerson = Person::withoutGlobalScope(BelongsToTeamsScope::class)
                        ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                        ->whereRaw('LOWER(TRIM(first_name)) = ?', [strtolower($nameParts[0])])
                        ->whereRaw('LOWER(TRIM(last_name)) = ?', [strtolower($nameParts[1])])
                        ->orderByDesc('updated_at')
                        ->first();

                    if ($matchedPerson) {
                        $person = $matchedPerson;
                        $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)
                            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))
                            ->where('person_id', $matchedPerson->id)
                            ->orderByDesc('updated_at')
                            ->first();
                    }
                }
            }

            if ($lead && ! $person && $lead->person_id) {
                $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($lead->person_id);
            }
        }

        $opaqueUrn = LeadHygieneService::extractOpaqueLinkedinUrn($rawHandle)
            ?? LeadHygieneService::extractOpaqueLinkedinUrn($profileUrl)
            ?? LeadHygieneService::extractOpaqueLinkedinUrn($threadUrl);

        if ($lead) {
            if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $opaqueUrn !== null) {
                $hygiene->rememberLinkedinUrnAlias($lead, $opaqueUrn);
            }

            return ['lead' => $lead, 'person' => $person, 'lead_created' => false, 'hygiene_warning' => null];
        }

        if (! $createIfMissing) {
            return ['lead' => null, 'person' => $person, 'lead_created' => false, 'hygiene_warning' => null];
        }

        $isEncodedLinkedinUrn = $rawHandle !== '' && LeadHygieneService::isOpaqueLinkedinHandle($rawHandle);
        $isOpaqueProfileUrl = $profileUrl !== '' && LeadHygieneService::isOpaqueLinkedinHandle($profileUrl);
        $hasUsableVanityUrl = $profileUrl !== '' && ! $isOpaqueProfileUrl;

        // Hard gate: never auto-create a Lead from an unmatched opaque LinkedIn URN without a real name or vanity URL.
        if (($isEncodedLinkedinUrn || $isOpaqueProfileUrl) && $cleanParticipantName === '' && ! $hasUsableVanityUrl) {
            $warning = 'Blocked auto-creating lead from unmatched opaque LinkedIn URN ('.($opaqueUrn ?? $rawHandle).').';
            $this->recordHygieneAlert($userId, $teamId, $platform, $opaqueUrn ?? $rawHandle, $threadUrl);

            return ['lead' => null, 'person' => $person, 'lead_created' => false, 'hygiene_warning' => $warning];
        }

        $socialColumn = $this->socialColumnForPlatform($platform);
        $socialValue = $hasUsableVanityUrl
            ? $profileUrl
            : (($rawHandle !== '' && ! $isEncodedLinkedinUrn) ? $rawHandle : null);

        if (! $person) {
            $fallbackName = ($rawHandle !== '' && ! $isEncodedLinkedinUrn) ? $rawHandle : 'Inbound Prospect';
            $displayName = $cleanParticipantName !== '' ? $cleanParticipantName : $fallbackName;
            $nameParts = preg_split('/\s+/', trim($displayName), 2) ?: [$displayName];

            $personData = [
                'external_id' => Uuid::uuid4()->toString(),
                'first_name' => $nameParts[0] ?? $displayName,
                'last_name' => $nameParts[1] ?? null,
                'user_created_id' => $userId,
                'user_updated_id' => $userId,
            ];
            if ($teamId !== null) {
                $personData['team_id'] = $teamId;
            }
            if ($socialValue !== null && Schema::hasColumn((new Person)->getTable(), $socialColumn)) {
                $personData[$socialColumn] = $socialValue;
            }

            $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->create($personData);
        }

        $defaultStatusId = LeadStatus::query()->orderBy('order')->orderBy('id')->value('id') ?? 1;
        $safeHandleForTitle = ($rawHandle !== '' && ! $isEncodedLinkedinUrn) ? $rawHandle : '';
        $title = $cleanParticipantName !== ''
            ? $cleanParticipantName.' ('.ucfirst($platform).' Inbound)'
            : ($safeHandleForTitle !== '' ? $safeHandleForTitle.' ('.ucfirst($platform).' Inbound)' : ucfirst($platform).' Inbound Lead');

        $leadData = [
            'external_id' => Uuid::uuid4()->toString(),
            'title' => $title,
            'person_id' => $person->id,
            'lead_status_id' => $defaultStatusId,
            'user_owner_id' => $userId,
            'user_created_id' => $userId,
            'user_updated_id' => $userId,
            'description' => 'Auto-created from '.ucfirst($platform).' chat via C.L.O.S.E.R. Reply Drafter.',
        ];
        if ($teamId !== null) {
            $leadData['team_id'] = $teamId;
        }
        if ($socialValue !== null && Schema::hasColumn((new Lead)->getTable(), $socialColumn)) {
            $leadData[$socialColumn] = $socialValue;
        }

        $lead = Lead::withoutGlobalScope(BelongsToTeamsScope::class)->create($leadData);

        if ($platform === LinkedinCampaign::PLATFORM_LINKEDIN && $opaqueUrn !== null) {
            $hygiene->rememberLinkedinUrnAlias($lead, $opaqueUrn);
        }

        return ['lead' => $lead, 'person' => $person, 'lead_created' => true, 'hygiene_warning' => null];
    }

    protected function recordHygieneAlert(
        ?int $userId,
        ?int $teamId,
        string $platform,
        string $urn,
        string $threadUrl
    ): void {
        if ($userId === null) {
            return;
        }

        try {
            $alertService = $this->alertDigestService ?? app(AlertDigestService::class);
            $alertService->recordAlert(
                userId: $userId,
                category: 'data_hygiene',
                severity: 'warning',
                title: 'Unmatched '.ucfirst($platform).' inbound URN blocked from duplicate lead creation',
                summary: 'Inbound sync received opaque member ID '.$urn.' with no matching CRM lead or contact name. Open the thread or run laravelcrm:audit-lead-hygiene to link it.',
                actionUrl: $threadUrl !== '' ? $threadUrl : null,
                actionLabel: $threadUrl !== '' ? 'Open Thread' : null,
                teamId: $teamId,
                dedupeKey: 'hygiene:opaque_urn:'.$platform.':'.strtolower($urn),
                metadata: [
                    'platform' => $platform,
                    'opaque_urn' => strtolower($urn),
                    'thread_url' => $threadUrl !== '' ? $threadUrl : null,
                ]
            );
        } catch (\Throwable) {
            // Never block reply drafting if alert storage is unavailable.
        }
    }

    protected function findRecipientForLead(Lead $lead, string $platform): ?LinkedinCampaignRecipient
    {
        try {
            if (! Schema::hasTable((new LinkedinCampaignRecipient)->getTable())) {
                return null;
            }

            return LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with('campaign')
                ->where('lead_id', $lead->id)
                ->orderByDesc('replied_at')
                ->orderByDesc('id')
                ->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    protected function listAvailableOffers(?int $teamId): array
    {
        $offers = [
            ['key' => self::OFFER_NEUTRAL, 'label' => 'Neutral Discovery (Clarify)'],
        ];

        try {
            foreach ($this->brandVoiceService->listProfilesForWorkspace($teamId) as $profile) {
                $offers[] = [
                    'key' => (string) $profile['id'],
                    'label' => (string) $profile['name'],
                ];
            }
        } catch (\Throwable) {
            // Keep neutral fallback if brand voices table is unavailable.
        }

        return $offers;
    }

    /**
     * Resolve offer & brand voice in strict priority order:
     * 1. Explicit override from companion selector
     * 2. Lead's active campaign / brand_persona
     * 3. Workspace default custom brand voice
     * 4. Neutral Discovery fallback (ask clarifying questions without guessing an offer)
     *
     * @return array{key: string, label: string, source: string, summary: ?string, tone: ?string}
     */
    protected function resolveOfferAndVoice(?Lead $lead, ?int $teamId, ?string $offerOverride): array
    {
        if ($offerOverride === self::OFFER_NEUTRAL) {
            return [
                'key' => self::OFFER_NEUTRAL,
                'label' => 'Neutral Discovery (Clarify)',
                'source' => 'override',
                'summary' => null,
                'tone' => 'Direct, peer-level, concise. Do not pitch a specific product yet; clarify their goal and bottleneck first.',
            ];
        }

        if ($offerOverride !== null) {
            $profile = $this->brandVoiceService->getProfile($offerOverride, $teamId);

            return [
                'key' => $offerOverride,
                'label' => (string) ($profile['display_name'] ?? $offerOverride),
                'source' => 'override',
                'summary' => $this->cleanNullableString($profile['positioning'] ?? null),
                'tone' => $this->cleanNullableString($profile['tone'] ?? null),
            ];
        }

        if ($lead) {
            $campaignOffer = $this->intelligenceService->resolveOfferContext($lead);
            if (! empty($campaignOffer['brand_persona']) || ! empty($campaignOffer['offer_summary'])) {
                $persona = (string) ($campaignOffer['brand_persona'] ?? 'campaign_offer');
                $profile = ! empty($campaignOffer['brand_persona'])
                    ? $this->brandVoiceService->getProfile($persona, $teamId)
                    : [];

                return [
                    'key' => $persona,
                    'label' => (string) ($profile['display_name'] ?? $campaignOffer['campaign_name'] ?? $persona),
                    'source' => 'campaign',
                    'summary' => $campaignOffer['offer_summary'] ?? $this->cleanNullableString($profile['positioning'] ?? null),
                    'tone' => $this->cleanNullableString($profile['tone'] ?? null),
                ];
            }
        }

        return [
            'key' => self::OFFER_NEUTRAL,
            'label' => 'Neutral Discovery (Clarify)',
            'source' => 'neutral_fallback',
            'summary' => null,
            'tone' => 'Direct, peer-level, concise. No campaign is attached yet — clarify their current priority and pain before pitching.',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $incomingMessages
     */
    protected function buildTranscript(?Lead $lead, array $incomingMessages, string $platform, string $participantName): string
    {
        $lines = [];

        if ($lead) {
            /** @var Collection<int, OutreachActivity> $activities */
            $activities = $this->intelligenceService->loadChronologicalTranscript($lead, 40);
            foreach ($activities as $activity) {
                $ts = $activity->occurred_at?->format('Y-m-d H:i') ?? 'unknown';
                $speaker = strtolower((string) $activity->direction) === OutreachActivity::DIRECTION_INBOUND
                    ? ($activity->sender_name ?: ($participantName ?: 'Prospect'))
                    : 'You';
                $body = trim(preg_replace('/\s+/', ' ', (string) $activity->body) ?? '');
                if ($body !== '') {
                    $lines[] = "[{$ts}] [{$activity->platformLabel()}] {$speaker}: {$body}";
                }
            }
        }

        if ($lines === [] && $incomingMessages !== []) {
            foreach (array_slice($incomingMessages, -30) as $msg) {
                if (! is_array($msg)) {
                    continue;
                }
                $body = trim(preg_replace('/\s+/', ' ', (string) ($msg['body'] ?? $msg['text'] ?? '')) ?? '');
                if ($body === '') {
                    continue;
                }
                $dir = strtolower(trim((string) ($msg['direction'] ?? 'inbound')));
                $speaker = $dir === 'outbound' ? 'You' : ($msg['sender_name'] ?? ($participantName ?: 'Prospect'));
                $ts = $msg['occurred_at'] ?? 'recent';
                $lines[] = "[{$ts}] [".ucfirst($platform)."] {$speaker}: {$body}";
            }
        }

        return implode("\n", array_slice($lines, -40));
    }

    protected function buildLeadContext(?Lead $lead, ?Person $person, string $participantName): string
    {
        $parts = [];
        if ($lead) {
            $lead->loadMissing(['organization', 'pipelineStage']);
            $parts[] = "Lead: {$lead->title}";
            if ($lead->pipelineStage?->name) {
                $parts[] = "Pipeline Stage: {$lead->pipelineStage->name}";
            }
            if ($lead->organization?->name) {
                $parts[] = "Company: {$lead->organization->name}";
            }
            if (! empty($lead->description)) {
                $parts[] = 'Lead Notes/Bio: '.trim(mb_substr((string) $lead->description, 0, 260));
            }
            try {
                if (Schema::hasTable((new Note)->getTable())) {
                    $notes = Note::withoutGlobalScope(BelongsToTeamsScope::class)
                        ->where('noteable_type', $lead->getMorphClass())
                        ->where('noteable_id', $lead->id)
                        ->latest()
                        ->limit(3)
                        ->pluck('content')
                        ->filter()
                        ->map(fn ($n) => trim(mb_substr((string) $n, 0, 160)))
                        ->all();
                    if ($notes !== []) {
                        $parts[] = "Recent CRM Notes:\n- ".implode("\n- ", $notes);
                    }
                }
            } catch (\Throwable) {
                // Ignore if notes table unavailable.
            }
        } elseif ($participantName !== '') {
            $parts[] = "Prospect: {$participantName}";
        }

        if ($person && trim((string) $person->name) !== '') {
            $parts[] = "Primary Contact: {$person->name}";
        }

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $existingIntel
     * @param  array<string, mixed>  $existingSales
     * @param  array{key: string, label: string, source: string, summary: ?string, tone: ?string}  $resolvedOffer
     * @return array<string, mixed>|null
     */
    protected function callLlm(
        string $platform,
        string $transcript,
        string $leadContext,
        array $existingIntel,
        array $existingSales,
        array $resolvedOffer,
        string $tweak
    ): ?array {
        if ($transcript === '') {
            return null;
        }

        $tweakDirective = match ($tweak) {
            'push_for_call' => 'GOAL OVERRIDE: Transition smoothly to a brief 15-minute call and propose 2 specific time slots (e.g., tomorrow or Thursday afternoon).',
            'shorter' => 'GOAL OVERRIDE: Ultra-concise — maximum 2 short sentences (under 35 words total), punchy and natural.',
            'soft_aaa' => 'GOAL OVERRIDE: Low-pressure AAA Loop (Acknowledge -> Associate -> Ask 1 calm, curious question) to lower defenses without pushing for a call yet.',
            default => 'GOAL: Advance one step along the C.L.O.S.E.R. framework based on the prospect\'s last reply.',
        };

        $system = <<<'PROMPT'
You are an elite B2B closer operating inside a live social DM chat using the C.L.O.S.E.R. methodology (Clarify, Label, Overview Past Pain & Kill BANT Zombies, Sell the Vacation, Explain Concerns via AAA Loop, Reinforce & BAMFAM).
Return STRICT JSON ONLY (no markdown fences, no commentary):
{"draft":"Ready-to-send DM reply matching the platform's natural conversational style","closer_stage":"C|L|O|S|E|R","tactic_used":"Short tactic name e.g. Clarify Why Now | Kill Authority Zombie | Mechanic Close | 1-to-10 Scale | Terms Not Discount | Support Not Permission | Best/Worst Case | Propose 2 Call Slots | AAA Loop","rationale":"1 short sentence explaining why this reply works","next_closing_move":"1 short imperative goal for after they respond","bant_zombies":{"budget":{"status":"confirmed|unknown|red_flag","evidence":null},"authority":{"status":"confirmed|unknown|red_flag","evidence":null},"need":{"status":"confirmed|unknown|red_flag","evidence":null},"timing":{"status":"confirmed|unknown|red_flag","evidence":null}}}
Rules:
- Write like a sharp human founder/operator in DMs: no corporate buzzwords, no "Hope this finds you well", no bullet lists unless strictly necessary, no placeholders like [Name] or [Link].
- Never discount to close; never pitch deep technical weeds (use Mechanic Close if they ask granular technical details).
- When handling an objection or stall, run Acknowledge -> Associate -> Ask naturally in 2-4 crisp sentences.
- If they already agreed/said yes, stop pitching and move straight to locking the next step (BAMFAM / 2 specific slots).
- Respect the Active Offer context; if Neutral Discovery, clarify their goal/bottleneck without inventing an offer.
PROMPT;

        $userParts = array_filter([
            "Platform: {$platform}",
            $tweakDirective,
            "Active Offer: {$resolvedOffer['label']} (source: {$resolvedOffer['source']})",
            $resolvedOffer['summary'] ? "Offer Positioning:\n{$resolvedOffer['summary']}" : null,
            $resolvedOffer['tone'] ? "Voice & Tone: {$resolvedOffer['tone']}" : null,
            $leadContext !== '' ? "CRM Lead Context:\n{$leadContext}" : null,
            ! empty($existingIntel['pain_points']) ? 'Known Pain Points: '.implode('; ', (array) $existingIntel['pain_points']) : null,
            ! empty($existingIntel['objections']) ? 'Known Objections: '.implode('; ', (array) $existingIntel['objections']) : null,
            ! empty($existingSales['closer_stage']) ? "Prior C.L.O.S.E.R. Stage: {$existingSales['closer_stage']}" : null,
            "Full Conversation Transcript (chronological):\n{$transcript}",
        ]);

        return $this->llmClient->chatJson($system, implode("\n\n", $userParts), [
            'temperature' => 0.35,
            'max_tokens' => 900,
            'timeout_seconds' => max(60, (int) config('laravel-crm.outreach_ai.timeout_seconds', 60)),
        ]);
    }

    protected function fallbackDraft(string $participantName, string $stage): string
    {
        $first = trim(explode(' ', trim($participantName))[0] ?? '');
        $greeting = $first !== '' ? "Appreciate the reply, {$first}." : 'Appreciate the reply.';

        return match ($stage) {
            'E' => "{$greeting} Totally fair point — what's the main thing you'd want to be 100% sure works before moving forward?",
            'S', 'R' => "{$greeting} Easiest way to map this out is a quick 15-minute walk-through — does tomorrow afternoon or the day after work better on your end?",
            default => "{$greeting} Quick question so I don't guess: what's the main bottleneck you're trying to solve on this right now?",
        };
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, array{status: string, evidence: ?string}>
     */
    protected function normalizeBant(array $raw): array
    {
        $out = [];
        foreach (['budget', 'authority', 'need', 'timing'] as $key) {
            $entry = is_array($raw[$key] ?? null) ? $raw[$key] : [];
            $status = strtolower(trim((string) ($entry['status'] ?? 'unknown')));
            if (! in_array($status, ConversationIntelligenceService::BANT_STATUSES, true)) {
                $status = 'unknown';
            }
            $out[$key] = [
                'status' => $status,
                'evidence' => $this->cleanNullableString($entry['evidence'] ?? null),
            ];
        }

        return $out;
    }

    protected function socialColumnForPlatform(string $platform): string
    {
        return match ($platform) {
            LinkedinCampaign::PLATFORM_FACEBOOK => 'facebook_url',
            LinkedinCampaign::PLATFORM_INSTAGRAM => 'instagram_url',
            LinkedinCampaign::PLATFORM_X => 'x_url',
            LinkedinCampaign::PLATFORM_SKOOL => 'skool_url',
            default => 'linkedin_url',
        };
    }

    protected function cleanNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
