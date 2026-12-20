<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use Throwable;
use VentureDrake\LaravelCrm\Jobs\ExtractConversationContextJob;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\OutreachActivity;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PipelineStage;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;

class ConversationIntelligenceService
{
    public const MAX_MESSAGES = 60;

    public const MAX_TRANSCRIPT_CHARS = 12000;

    public const DEFAULT_DEBOUNCE_SECONDS = 15;

    /** @var array<int, string> */
    public const SENTIMENTS = ['positive', 'neutral', 'skeptical', 'polite_pass', 'negative'];

    /** @var array<int, string> */
    public const SENTIMENT_TRAJECTORIES = ['warming', 'stable', 'cooling', 'initial'];

    /** @var array<int, string> */
    public const OFFER_INTERESTS = ['explicit', 'exploratory', 'polite_only', 'none'];

    /** @var array<int, string> */
    public const AFFORDABILITY_FITS = ['high', 'medium', 'low', 'unknown'];

    /** @var array<int, string> */
    public const CLOSER_STAGES = ['C', 'L', 'O', 'S', 'E', 'R'];

    /** @var array<string, string> */
    public const CLOSER_STAGE_LABELS = [
        'C' => 'Clarify',
        'L' => 'Label',
        'O' => 'Overview & Kill Zombies',
        'S' => 'Sell the Vacation',
        'E' => 'Explain Concerns',
        'R' => 'Reinforce & BAMFAM',
    ];

    /** @var array<int, string> */
    public const BANT_STATUSES = ['confirmed', 'unknown', 'red_flag'];

    /** @var array<int, string> */
    protected const FREE_EMAIL_DOMAINS = [
        'gmail.com',
        'googlemail.com',
        'outlook.com',
        'hotmail.com',
        'live.com',
        'yahoo.com',
        'icloud.com',
        'me.com',
        'proton.me',
        'protonmail.com',
        'aol.com',
    ];

    /** @var array<string, string> */
    protected const MEETING_PROVIDERS = [
        'meet.google.com' => 'Google Meet',
        'zoom.us' => 'Zoom',
        'teams.microsoft.com' => 'Microsoft Teams',
        'cal.com' => 'Cal.com',
        'calendly.com' => 'Calendly',
        'whereby.com' => 'Whereby',
        'webex.com' => 'Webex',
    ];

    public function __construct(
        protected OutreachLlmClient $llmClient
    ) {}

    /**
     * Dispatch a debounced extraction job per Lead so rapid thread syncs coalesce.
     */
    public static function dispatchDebounced(int $leadId, int $delaySeconds = self::DEFAULT_DEBOUNCE_SECONDS): bool
    {
        $ttl = max(5, $delaySeconds);
        $cacheKey = "laravel_crm:conversation_intelligence:queued:{$leadId}";

        if (! Cache::add($cacheKey, true, now()->addSeconds($ttl))) {
            return false;
        }

        ExtractConversationContextJob::dispatch($leadId)
            ->delay(now()->addSeconds($ttl))
            ->afterCommit();

        return true;
    }

    /**
     * Analyze a Lead's complete chronological OutreachActivity transcript using:
     * - Pass 1: Deterministic regex extraction with exact outreach_activity_id provenance
     * - Pass 2: Self-hosted Qwen3-4B structured JSON extraction via OutreachLlmClient
     * - Safe Auto-Enrichment: attaches high-confidence prospect email/phone to primary Person if missing
     *
     * @return array<string, mixed>
     */
    public function analyzeLead(Lead $lead, bool $applyAutoEnrichment = true): array
    {
        $lead->loadMissing(['person.emails', 'person.phones', 'organization', 'pipelineStage']);

        $activities = $this->loadChronologicalTranscript($lead);
        $hasInboundReply = $activities->contains(
            fn (OutreachActivity $activity): bool => strtolower((string) $activity->direction) === OutreachActivity::DIRECTION_INBOUND
        );
        $pass1 = $this->extractDeterministicSignals($activities);
        $offerContext = $this->resolveOfferContext($lead);

        $llmRaw = $activities->isNotEmpty()
            ? $this->extractLlmIntelligence($lead, $activities, $pass1, $offerContext)
            : null;

        $normalized = $this->normalizeLlmPayload($llmRaw, $lead, $pass1, $hasInboundReply, $activities);
        $autoEnriched = $applyAutoEnrichment
            ? $this->applySafeAutoEnrichment($lead, $pass1, $normalized['stakeholders'])
            : ['email' => null, 'phone' => null];

        // Re-tag stakeholders after enrichment so primary/CRM status is accurate.
        $normalized['stakeholders'] = $this->annotateStakeholders($lead->fresh(['person.emails', 'person.phones', 'organization']) ?? $lead, $normalized['stakeholders']);

        $channels = $activities
            ->pluck('platform')
            ->filter()
            ->map(fn ($p) => strtolower((string) $p))
            ->unique()
            ->values()
            ->all();

        $payload = [
            'version' => 2,
            'analyzed_at' => now()->toIso8601String(),
            'messages_analyzed' => $activities->count(),
            'has_inbound_reply' => $hasInboundReply,
            'channels' => $channels,
            'offer_campaign' => $offerContext['campaign_name'],
            'llm_status' => $llmRaw !== null ? 'ok' : ($activities->isEmpty() ? 'no_messages' : 'unavailable'),
            'model_used' => $this->llmClient->model(),
            'sentiment' => $normalized['sentiment'],
            'sentiment_trajectory' => $normalized['sentiment_trajectory'],
            'offer_interest' => $normalized['offer_interest'],
            'affordability_fit' => $normalized['affordability_fit'],
            'qualified_for_offer' => $normalized['qualified_for_offer'],
            'qualification_rationale' => $normalized['qualification_rationale'],
            'summary_bullets' => $normalized['summary_bullets'],
            'stakeholders' => $normalized['stakeholders'],
            'company_details' => $normalized['company_details'],
            'pain_points' => $normalized['pain_points'],
            'objections' => $normalized['objections'],
            'buying_signals' => $normalized['buying_signals'],
            'committed_next_step' => $normalized['committed_next_step'],
            'preferred_channel' => $normalized['preferred_channel'],
            'sales_insights' => $normalized['sales_insights'],
            'deterministic' => $pass1,
            'auto_enriched' => $autoEnriched,
        ];

        $leadUpdates = [
            'conversation_intelligence' => $payload,
            'conversation_intelligence_synced_at' => now(),
        ];

        if ($llmRaw !== null) {
            $leadUpdates['qualified'] = $normalized['qualified_for_offer'] ? 1 : 0;
        }

        $lead->forceFill($leadUpdates)->saveQuietly();

        if ($llmRaw !== null) {
            $this->syncQualificationToRecipientsAndStage($lead, $normalized, $hasInboundReply);
        }

        return $payload;
    }

    /**
     * Load the Lead's chronological OutreachActivity transcript (most recent N messages, ASC order).
     *
     * @return EloquentCollection<int, OutreachActivity>
     */
    public function loadChronologicalTranscript(Lead $lead, int $maxMessages = self::MAX_MESSAGES): EloquentCollection
    {
        $query = OutreachActivity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where(function ($q) use ($lead): void {
                $q->where('lead_id', $lead->id);
                if ($lead->person_id) {
                    $q->orWhere(function ($sub) use ($lead): void {
                        $sub->whereNull('lead_id')
                            ->where('person_id', $lead->person_id);
                    });
                }
            })
            ->whereNotNull('body')
            ->where('body', '!=', '')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(max(1, $maxMessages));

        $rows = $query->get()->reverse()->values();

        return new EloquentCollection($rows->all());
    }

    /**
     * Pass 1: Deterministic regex extraction of emails, phone/WhatsApp numbers,
     * URLs/domains, and meeting links with exact outreach_activity_id provenance.
     *
     * @param  Collection<int, OutreachActivity>  $activities
     * @return array{
     *     emails: array<int, array<string, mixed>>,
     *     phones: array<int, array<string, mixed>>,
     *     urls: array<int, array<string, mixed>>,
     *     meeting_links: array<int, array<string, mixed>>
     * }
     */
    public function extractDeterministicSignals(Collection $activities): array
    {
        $ownDomains = $this->resolveOwnDomains();

        $emails = [];
        $phones = [];
        $urls = [];
        $meetingLinks = [];

        foreach ($activities as $activity) {
            $body = (string) ($activity->body ?? '');
            $meta = is_array($activity->metadata) ? $activity->metadata : [];
            $searchableText = $body;

            foreach (['subject', 'from', 'to', 'cc'] as $metaKey) {
                $val = $meta[$metaKey] ?? null;
                if (is_string($val) && trim($val) !== '') {
                    $searchableText .= "\n".$val;
                } elseif (is_array($val)) {
                    $searchableText .= "\n".implode(', ', array_filter($val, 'is_string'));
                }
            }

            $direction = strtolower((string) ($activity->direction ?? OutreachActivity::DIRECTION_OUTBOUND));
            $occurredAt = $activity->occurred_at?->toIso8601String();

            // 1. Emails
            if (preg_match_all('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/', $searchableText, $emailMatches)) {
                foreach ($emailMatches[0] as $rawEmail) {
                    $cleanEmail = strtolower(trim($rawEmail, " \t\n\r\0\x0B.,;:<>()[]{}\"'"));
                    if (filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
                        continue;
                    }

                    $domain = strtolower((string) substr(strrchr($cleanEmail, '@') ?: '', 1));
                    $isOwn = in_array($domain, $ownDomains, true);
                    $isFree = in_array($domain, self::FREE_EMAIL_DOMAINS, true);

                    if (! isset($emails[$cleanEmail]) || ($emails[$cleanEmail]['direction'] !== OutreachActivity::DIRECTION_INBOUND && $direction === OutreachActivity::DIRECTION_INBOUND)) {
                        $emails[$cleanEmail] = [
                            'value' => $cleanEmail,
                            'domain' => $domain,
                            'is_own_domain' => $isOwn,
                            'is_free_domain' => $isFree,
                            'direction' => $direction,
                            'outreach_activity_id' => $activity->id,
                            'occurred_at' => $occurredAt,
                        ];
                    }
                }
            }

            // 2. Phone / WhatsApp numbers (international or formatted 9-15 digits)
            if (preg_match_all('/(?<![a-zA-Z0-9])(\+\d{1,3}[\s.\-]?(?:\(?\d{1,4}\)?[\s.\-]?){2,5}\d{2,4}|\b0\d{2}[\s.\-]\d{3}[\s.\-]\d{4}\b)/', $body, $phoneMatches)) {
                foreach ($phoneMatches[1] as $rawPhone) {
                    $trimmed = trim($rawPhone, " \t\n\r\0\x0B.,;:()");
                    $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

                    if (strlen($digits) < 9 || strlen($digits) > 15) {
                        continue;
                    }

                    $normalizedPhone = str_starts_with($trimmed, '+') ? '+'.$digits : $digits;

                    if (! isset($phones[$normalizedPhone]) || ($phones[$normalizedPhone]['direction'] !== OutreachActivity::DIRECTION_INBOUND && $direction === OutreachActivity::DIRECTION_INBOUND)) {
                        $phones[$normalizedPhone] = [
                            'value' => $trimmed,
                            'normalized' => $normalizedPhone,
                            'direction' => $direction,
                            'outreach_activity_id' => $activity->id,
                            'occurred_at' => $occurredAt,
                        ];
                    }
                }
            }

            // 3. URLs and Meeting Links
            if (preg_match_all('#https?://[^\s<>"\'\)\]]+#i', $body, $urlMatches)) {
                foreach ($urlMatches[0] as $rawUrl) {
                    $cleanUrl = rtrim($rawUrl, '.,;:!?)]}');
                    $host = strtolower((string) parse_url($cleanUrl, PHP_URL_HOST));
                    $host = preg_replace('/^www\./i', '', $host) ?? $host;

                    if ($host === '') {
                        continue;
                    }

                    $meetingProvider = $this->detectMeetingProvider($host);
                    if ($meetingProvider !== null) {
                        if (! isset($meetingLinks[$cleanUrl])) {
                            $meetingLinks[$cleanUrl] = [
                                'value' => $cleanUrl,
                                'provider' => $meetingProvider,
                                'outreach_activity_id' => $activity->id,
                                'occurred_at' => $occurredAt,
                            ];
                        }
                    }

                    if (! isset($urls[$cleanUrl])) {
                        $urls[$cleanUrl] = [
                            'value' => $cleanUrl,
                            'domain' => $host,
                            'outreach_activity_id' => $activity->id,
                            'occurred_at' => $occurredAt,
                        ];
                    }
                }
            }
        }

        return [
            'emails' => array_values($emails),
            'phones' => array_values($phones),
            'urls' => array_values($urls),
            'meeting_links' => array_values($meetingLinks),
        ];
    }

    /**
     * Add a suggested stakeholder from conversation intelligence to the CRM as a Person
     * linked to the Lead's organization, with email/phone attached and a Lead note logged.
     *
     * @param  array<string, mixed>  $stakeholder
     */
    public function addStakeholderToCrm(Lead $lead, array $stakeholder, ?int $userId = null): Person
    {
        $name = trim((string) ($stakeholder['name'] ?? ''));
        $email = strtolower(trim((string) ($stakeholder['email'] ?? '')));
        $phone = trim((string) ($stakeholder['phone'] ?? ''));
        $role = trim((string) ($stakeholder['role'] ?? ''));

        if ($name === '' && $email !== '') {
            $local = explode('@', $email)[0] ?? 'Contact';
            $name = ucwords(str_replace(['.', '_', '-'], ' ', $local));
        }

        if ($name === '') {
            $name = 'Unknown Stakeholder';
        }

        $nameParts = preg_split('/\s+/', $name, 2) ?: [$name];
        $firstName = trim($nameParts[0] ?? $name);
        $lastName = trim($nameParts[1] ?? '');

        $effectiveUserId = $userId ?? auth()->id() ?? $lead->user_owner_id;
        $person = null;

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $existingEmail = Email::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('emailable_type', (new Person)->getMorphClass())
                ->get()
                ->first(fn (Email $row) => strtolower(trim((string) $row->address)) === $email);

            if ($existingEmail && $existingEmail->emailable_id) {
                $person = Person::withoutGlobalScope(BelongsToTeamsScope::class)->find($existingEmail->emailable_id);
            }
        }

        if (! $person) {
            $person = Person::create([
                'external_id' => Uuid::uuid4()->toString(),
                'first_name' => $firstName,
                'last_name' => $lastName !== '' ? $lastName : null,
                'title' => $role !== '' ? $role : null,
                'organization_id' => $lead->organization_id,
                'team_id' => $lead->team_id,
                'user_owner_id' => $effectiveUserId,
                'user_created_id' => $effectiveUserId,
                'user_updated_id' => $effectiveUserId,
            ]);
        }

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $hasEmail = $person->emails()->get()->contains(
                fn (Email $row) => strtolower(trim((string) $row->address)) === $email
            );

            if (! $hasEmail) {
                $person->emails()->create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'address' => $email,
                    'type' => 'work',
                    'primary' => $person->emails()->count() === 0,
                    'team_id' => $lead->team_id,
                ]);
            }
        }

        if ($phone !== '') {
            $digits = preg_replace('/\D+/', '', $phone) ?? '';
            $hasPhone = $person->phones()->get()->contains(
                fn ($row) => (preg_replace('/\D+/', '', (string) $row->number) ?? '') === $digits
            );

            if (! $hasPhone) {
                $person->phones()->create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'number' => $phone,
                    'type' => 'mobile',
                    'primary' => $person->phones()->count() === 0,
                    'team_id' => $lead->team_id,
                ]);
            }
        }

        $details = array_filter([
            $role !== '' ? "Role: {$role}" : null,
            $email !== '' ? "Email: {$email}" : null,
            $phone !== '' ? "Phone: {$phone}" : null,
        ]);

        $this->logLeadNote(
            $lead,
            "Added stakeholder {$person->name} to CRM from Conversation Intelligence".($details !== [] ? ' ('.implode(', ', $details).').' : '.'),
            $effectiveUserId
        );

        // Refresh stakeholder badges in stored conversation_intelligence
        $intel = is_array($lead->conversation_intelligence) ? $lead->conversation_intelligence : [];
        if (isset($intel['stakeholders']) && is_array($intel['stakeholders'])) {
            $intel['stakeholders'] = $this->annotateStakeholders($lead, $intel['stakeholders']);
            $lead->forceFill(['conversation_intelligence' => $intel])->saveQuietly();
        }

        return $person->fresh(['emails', 'phones']);
    }

    /**
     * Pass 2: Call self-hosted Qwen3-4B via OutreachLlmClient::chatJson().
     *
     * @param  Collection<int, OutreachActivity>  $activities
     * @param  array<string, mixed>  $pass1
     * @param  array{campaign_name: ?string, brand_persona: ?string, offer_summary: ?string}  $offerContext
     * @return array<string, mixed>|null
     */
    protected function extractLlmIntelligence(Lead $lead, Collection $activities, array $pass1, array $offerContext = ['campaign_name' => null, 'brand_persona' => null, 'offer_summary' => null]): ?array
    {
        $transcript = $this->formatTranscriptForLlm($activities, self::MAX_TRANSCRIPT_CHARS);
        if ($transcript === '') {
            return null;
        }

        $system = <<<'PROMPT'
You are a B2B sales analyst trained in the C.L.O.S.E.R. closing methodology. Analyze the transcript between "You" and "Prospect". Return STRICT JSON ONLY (no prose, no markdown fences, <= 18 words per string):
{"sentiment":"positive|neutral|skeptical|polite_pass|negative","sentiment_trajectory":"warming|stable|cooling|initial","offer_interest":"explicit|exploratory|polite_only|none","affordability_fit":"high|medium|low|unknown","qualified_for_offer":false,"qualification_rationale":"1 short sentence","summary_bullets":["1-3 short bullets"],"stakeholders":[{"name":"Full Name","role":"Title or null","email":"email or null","phone":"phone or null"}],"company_details":{"name":null,"domain":null,"industry":null,"size":null},"pain_points":[],"objections":[],"buying_signals":[],"committed_next_step":null,"preferred_channel":"linkedin|email|whatsapp|phone|skool|x|instagram|facebook|null","sales_insights":{"closer_stage":"C|L|O|S|E|R","closer_stage_rationale":"1 short sentence","bant_zombies":{"budget":{"status":"confirmed|unknown|red_flag","evidence":null},"authority":{"status":"confirmed|unknown|red_flag","evidence":null},"need":{"status":"confirmed|unknown|red_flag","evidence":null},"timing":{"status":"confirmed|unknown|red_flag","evidence":null}},"objection_tactic":{"objection":null,"tactic_name":null,"acknowledge":null,"associate":null,"ask":null},"next_closing_move":"1 concrete imperative next move"}}
Rules:
- Polite replies ("thanks", "interesting", "will keep in mind", networking chat without wanting our service) => sentiment="polite_pass", offer_interest="polite_only", qualified_for_offer=false.
- Detect sentiment change across turns: warming (more engaged), cooling (pulling back/declining), stable, or initial (0-1 replies).
- affordability_fit: judge role/company scale vs Active Offer ("low" for solo hobbyists, students, self-directed retail, non-commercial roles).
- qualified_for_offer=true ONLY if prospect replied, wants our specific service (explicit, or exploratory + concrete buying signal/next step), not polite_pass/negative/cooling, AND affordability_fit is high or medium.
- sales_insights.closer_stage: C (Clarify goal/why now), L (Label gap), O (Overview past pain & kill BANT zombies), S (Sell vacation in 3 pillars), E (Explain concerns via AAA Loop), R (Reinforce YES & BAMFAM).
- sales_insights.bant_zombies: set "red_flag" for commission-only expectations, partner-permission blockers, or budget mismatch; "confirmed" only with transcript evidence; otherwise "unknown".
- sales_insights.objection_tactic: when any stall/objection exists, pick a C.L.O.S.E.R. tactic (Mechanic Close, 1-to-10 Scale, Terms Not Discount, Support Not Permission, Best Case / Worst Case, Prioritization Reframe, Anti-Guarantee, Empathy + 2 Slots, Pattern-Interrupt) and provide concise Acknowledge, Associate, and Ask cues.
- Exclude our team from stakeholders; never invent emails/phones.
PROMPT;

        $leadName = trim((string) ($lead->person?->name ?? ''));
        $orgName = trim((string) ($lead->organization?->name ?? ''));
        $leadDescription = trim(mb_substr((string) ($lead->description ?? ''), 0, 180));
        $offerSummary = $offerContext['offer_summary']
            ? trim(mb_substr((string) $offerContext['offer_summary'], 0, 220))
            : null;
        $prospectEmails = collect($pass1['emails'] ?? [])
            ->filter(fn (array $e) => ! ($e['is_own_domain'] ?? false))
            ->pluck('value')
            ->values()
            ->all();
        $prospectPhones = collect($pass1['phones'] ?? [])
            ->filter(fn (array $p) => ($p['direction'] ?? '') === OutreachActivity::DIRECTION_INBOUND)
            ->pluck('value')
            ->values()
            ->all();

        $userParts = array_filter([
            "Lead Title: {$lead->title}",
            $leadName !== '' ? "Primary Contact: {$leadName}" : null,
            $orgName !== '' ? "Organization: {$orgName}" : null,
            $leadDescription !== '' ? "Lead Profile Context: {$leadDescription}" : null,
            $offerContext['campaign_name'] ? "Active Campaign: {$offerContext['campaign_name']}" : null,
            $offerSummary ? "Active Offer Context:\n{$offerSummary}" : null,
            $prospectEmails !== [] ? 'Detected Prospect Emails: '.implode(', ', $prospectEmails) : null,
            $prospectPhones !== [] ? 'Detected Prospect Phones: '.implode(', ', $prospectPhones) : null,
            "Chronological Transcript:\n{$transcript}",
        ]);

        return $this->llmClient->chatJson($system, implode("\n\n", $userParts), [
            'temperature' => 0.1,
            'max_tokens' => 1600,
            'timeout_seconds' => max(120, (int) config('laravel-crm.outreach_ai.timeout_seconds', 120)),
        ]);
    }

    /**
     * Format chronological activities into a bounded prompt string (~12k chars max, keeping newest).
     *
     * @param  Collection<int, OutreachActivity>  $activities
     */
    protected function formatTranscriptForLlm(Collection $activities, int $maxChars): string
    {
        $lines = [];
        foreach ($activities as $activity) {
            $ts = $activity->occurred_at?->format('Y-m-d H:i') ?? 'unknown-time';
            $platform = $activity->platformLabel();
            $speaker = $activity->direction === OutreachActivity::DIRECTION_INBOUND
                ? ($activity->sender_name ?: 'Prospect')
                : 'You';
            $subject = is_array($activity->metadata) && ! empty($activity->metadata['subject'])
                ? ' [Subject: '.trim((string) $activity->metadata['subject']).']'
                : '';
            $body = trim(preg_replace('/\s+/', ' ', (string) $activity->body) ?? '');

            $lines[] = "[{$ts}] [{$platform}] {$speaker} (activity #{$activity->id}){$subject}: {$body}";
        }

        // Keep most recent messages if total length exceeds maxChars.
        $kept = [];
        $total = 0;
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $lineLen = mb_strlen($lines[$i]) + 1;
            if ($total + $lineLen > $maxChars && $kept !== []) {
                break;
            }
            $kept[] = $lines[$i];
            $total += $lineLen;
        }

        return implode("\n", array_reverse($kept));
    }

    /**
     * Normalize raw LLM JSON and merge deterministic prospect emails into stakeholder suggestions.
     *
     * @param  array<string, mixed>|null  $raw
     * @param  array<string, mixed>  $pass1
     * @return array<string, mixed>
     */
    protected function normalizeLlmPayload(
        ?array $raw,
        Lead $lead,
        array $pass1,
        bool $hasInboundReply = false,
        ?Collection $activities = null
    ): array {
        $ownDomains = $this->resolveOwnDomains();

        $summaryBullets = $this->cleanStringList($raw['summary_bullets'] ?? [], 6);
        $painPoints = $this->cleanStringList($raw['pain_points'] ?? [], 10);
        $objections = $this->cleanStringList($raw['objections'] ?? [], 10);
        $buyingSignals = $this->cleanStringList($raw['buying_signals'] ?? [], 10);
        $committedNextStep = $this->cleanNullableString($raw['committed_next_step'] ?? null);

        $sentiment = strtolower(trim((string) ($raw['sentiment'] ?? '')));
        if (! in_array($sentiment, self::SENTIMENTS, true)) {
            $sentiment = 'neutral';
        }

        $sentimentTrajectory = strtolower(trim((string) ($raw['sentiment_trajectory'] ?? '')));
        if (! in_array($sentimentTrajectory, self::SENTIMENT_TRAJECTORIES, true)) {
            $sentimentTrajectory = 'initial';
        }

        $offerInterest = strtolower(trim((string) ($raw['offer_interest'] ?? '')));
        if (! in_array($offerInterest, self::OFFER_INTERESTS, true)) {
            $offerInterest = 'none';
        }

        $affordabilityFit = strtolower(trim((string) ($raw['affordability_fit'] ?? '')));
        if (! in_array($affordabilityFit, self::AFFORDABILITY_FITS, true)) {
            $affordabilityFit = 'unknown';
        }

        $llmQualified = (bool) ($raw['qualified_for_offer'] ?? false);
        $hasConcreteSignal = $buyingSignals !== [] || $committedNextStep !== null;
        $interestOk = $offerInterest === 'explicit'
            || ($offerInterest === 'exploratory' && $hasConcreteSignal);
        $sentimentOk = ! in_array($sentiment, ['polite_pass', 'negative'], true)
            && $sentimentTrajectory !== 'cooling';
        $affordabilityOk = in_array($affordabilityFit, ['high', 'medium'], true);

        $qualifiedForOffer = $raw !== null
            && $hasInboundReply
            && $llmQualified
            && $interestOk
            && $sentimentOk
            && $affordabilityOk;

        $qualificationRationale = $this->cleanNullableString($raw['qualification_rationale'] ?? null);

        $companyRaw = is_array($raw['company_details'] ?? null) ? $raw['company_details'] : [];
        $companyDetails = [
            'name' => $this->cleanNullableString($companyRaw['name'] ?? null) ?? $this->cleanNullableString($lead->organization?->name),
            'domain' => $this->cleanNullableString($companyRaw['domain'] ?? null),
            'industry' => $this->cleanNullableString($companyRaw['industry'] ?? null),
            'size' => $this->cleanNullableString($companyRaw['size'] ?? null),
        ];

        $stakeholders = [];
        $seenEmails = [];

        if (isset($raw['stakeholders']) && is_array($raw['stakeholders'])) {
            foreach ($raw['stakeholders'] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $email = $this->cleanNullableString($row['email'] ?? null);
                if ($email !== null) {
                    $email = strtolower($email);
                    $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
                    if (in_array($domain, $ownDomains, true)) {
                        continue;
                    }
                    $seenEmails[$email] = true;
                }

                $name = $this->cleanNullableString($row['name'] ?? null);
                $phone = $this->cleanNullableString($row['phone'] ?? null);
                $role = $this->cleanNullableString($row['role'] ?? null);

                if ($name === null && $email === null && $phone === null) {
                    continue;
                }

                $stakeholders[] = [
                    'name' => $name ?? $this->guessNameFromEmail((string) $email),
                    'role' => $role,
                    'email' => $email,
                    'phone' => $phone,
                    'source' => 'llm',
                ];
            }
        }

        // Ensure every non-own deterministic prospect email is surfaced even if LLM missed it or was unavailable.
        foreach ($pass1['emails'] ?? [] as $emailRow) {
            if (($emailRow['is_own_domain'] ?? false) === true) {
                continue;
            }
            $email = strtolower((string) ($emailRow['value'] ?? ''));
            if ($email === '' || isset($seenEmails[$email])) {
                continue;
            }
            $seenEmails[$email] = true;
            $stakeholders[] = [
                'name' => $this->guessNameFromEmail($email),
                'role' => null,
                'email' => $email,
                'phone' => null,
                'source' => 'regex',
                'outreach_activity_id' => $emailRow['outreach_activity_id'] ?? null,
            ];
        }

        $preferredChannel = $this->cleanNullableString($raw['preferred_channel'] ?? null);
        if ($preferredChannel !== null) {
            $preferredChannel = strtolower($preferredChannel);
        }

        $salesInsights = $this->normalizeSalesInsights(
            is_array($raw['sales_insights'] ?? null) ? $raw['sales_insights'] : null,
            $hasInboundReply,
            $painPoints,
            $objections,
            $buyingSignals,
            $committedNextStep,
            $qualifiedForOffer,
            $activities
        );

        return [
            'sentiment' => $sentiment,
            'sentiment_trajectory' => $sentimentTrajectory,
            'offer_interest' => $offerInterest,
            'affordability_fit' => $affordabilityFit,
            'qualified_for_offer' => $qualifiedForOffer,
            'qualification_rationale' => $qualificationRationale,
            'summary_bullets' => $summaryBullets,
            'stakeholders' => $stakeholders,
            'company_details' => $companyDetails,
            'pain_points' => $painPoints,
            'objections' => $objections,
            'buying_signals' => $buyingSignals,
            'committed_next_step' => $committedNextStep,
            'preferred_channel' => $preferredChannel,
            'sales_insights' => $salesInsights,
        ];
    }

    /**
     * Normalize C.L.O.S.E.R. Sales Insights with deterministic fallbacks and momentum cues.
     *
     * @param  array<string, mixed>|null  $raw
     * @param  array<int, string>  $painPoints
     * @param  array<int, string>  $objections
     * @param  array<int, string>  $buyingSignals
     * @param  Collection<int, OutreachActivity>|null  $activities
     * @return array<string, mixed>
     */
    protected function normalizeSalesInsights(
        ?array $raw,
        bool $hasInboundReply,
        array $painPoints,
        array $objections,
        array $buyingSignals,
        ?string $committedNextStep,
        bool $qualifiedForOffer,
        ?Collection $activities = null
    ): array {
        $stage = strtoupper(trim((string) ($raw['closer_stage'] ?? '')));
        if (! in_array($stage, self::CLOSER_STAGES, true)) {
            $stage = match (true) {
                $committedNextStep !== null => 'R',
                $objections !== [] => 'E',
                $qualifiedForOffer && $buyingSignals !== [] => 'S',
                $painPoints !== [] => 'O',
                $hasInboundReply => 'L',
                default => 'C',
            };
        }

        $stageLabel = self::CLOSER_STAGE_LABELS[$stage] ?? 'Clarify';
        $stageRationale = $this->cleanNullableString($raw['closer_stage_rationale'] ?? null);

        $rawBant = is_array($raw['bant_zombies'] ?? null) ? $raw['bant_zombies'] : [];
        $bant = [];
        foreach (['budget', 'authority', 'need', 'timing'] as $key) {
            $entry = is_array($rawBant[$key] ?? null) ? $rawBant[$key] : [];
            $status = strtolower(trim((string) ($entry['status'] ?? 'unknown')));
            if (! in_array($status, self::BANT_STATUSES, true)) {
                $status = 'unknown';
            }
            $bant[$key] = [
                'status' => $status,
                'evidence' => $this->cleanNullableString($entry['evidence'] ?? null),
            ];
        }

        $rawTactic = is_array($raw['objection_tactic'] ?? null) ? $raw['objection_tactic'] : [];
        $objectionText = $this->cleanNullableString($rawTactic['objection'] ?? null)
            ?? ($objections[0] ?? null);
        $tacticName = $this->cleanNullableString($rawTactic['tactic_name'] ?? null);
        $acknowledge = $this->cleanNullableString($rawTactic['acknowledge'] ?? null);
        $associate = $this->cleanNullableString($rawTactic['associate'] ?? null);
        $ask = $this->cleanNullableString($rawTactic['ask'] ?? null);

        $objectionTactic = ($objectionText !== null || $tacticName !== null || $acknowledge !== null || $ask !== null)
            ? [
                'objection' => $objectionText,
                'tactic_name' => $tacticName,
                'acknowledge' => $acknowledge,
                'associate' => $associate,
                'ask' => $ask,
            ]
            : null;

        $nextClosingMove = $this->cleanNullableString($raw['next_closing_move'] ?? null);

        $momentumCue = null;
        if ($activities !== null && $activities->isNotEmpty()) {
            $latest = $activities->last();
            if ($latest instanceof OutreachActivity && $latest->occurred_at !== null) {
                $minutesAgo = max(0, (int) $latest->occurred_at->diffInMinutes(now()));
                $daysAgo = (int) $latest->occurred_at->diffInDays(now());
                $latestIsInbound = strtolower((string) $latest->direction) === OutreachActivity::DIRECTION_INBOUND;

                if ($latestIsInbound && $minutesAgo <= 5) {
                    $momentumCue = 'Speed-to-lead window (<5m) — reply immediately while attention is hot.';
                } elseif ($latestIsInbound && $minutesAgo <= 1440) {
                    $momentumCue = 'Prospect replied — respond promptly to keep C.L.O.S.E.R. momentum.';
                } elseif (! $latestIsInbound && $daysAgo >= 5) {
                    $momentumCue = "No reply in {$daysAgo}d — use a lightweight pattern-interrupt check-in.";
                }
            }
        }

        return [
            'closer_stage' => $stage,
            'closer_stage_label' => $stageLabel,
            'closer_stage_rationale' => $stageRationale,
            'bant_zombies' => $bant,
            'objection_tactic' => $objectionTactic,
            'next_closing_move' => $nextClosingMove,
            'momentum_cue' => $momentumCue,
        ];
    }

    /**
     * Resolve the active outreach campaign and offer positioning for this Lead so the LLM
     * evaluates interest and affordability against the actual service being pitched.
     *
     * @return array{campaign_name: ?string, brand_persona: ?string, offer_summary: ?string}
     */
    public function resolveOfferContext(Lead $lead): array
    {
        $empty = [
            'campaign_name' => null,
            'brand_persona' => null,
            'offer_summary' => null,
        ];

        try {
            $recipientTable = (new LinkedinCampaignRecipient)->getTable();
            if (! Schema::hasTable($recipientTable)) {
                return $empty;
            }

            $recipient = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                ->with('campaign')
                ->where('lead_id', $lead->id)
                ->orderByRaw('CASE WHEN replied_at IS NOT NULL THEN 0 ELSE 1 END')
                ->orderByDesc('replied_at')
                ->orderByDesc('id')
                ->first();

            $campaign = $recipient?->campaign;
            if (! $campaign) {
                return $empty;
            }

            $persona = trim((string) ($campaign->brand_persona ?? ''));
            if ($persona === '') {
                $lowerName = strtolower((string) ($campaign->name ?? ''));
                if (str_contains($lowerName, 'dubstrata')) {
                    $persona = LinkedinCampaign::PERSONA_DUBSTRATA;
                } elseif (str_contains($lowerName, 'techfusion') || str_contains($lowerName, 'automata') || str_contains($lowerName, 'dental')) {
                    $persona = LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA;
                }
            }
            $parts = [];

            if ($persona !== '') {
                $profile = app(OutreachBrandVoiceService::class)->getProfile($persona, $lead->team_id ?? $campaign->team_id);
                if (! empty($profile['positioning'])) {
                    $parts[] = trim((string) $profile['positioning']);
                }
            }

            $knowledge = trim((string) ($campaign->reply_knowledge_snippet ?? ''));
            if ($knowledge !== '') {
                $parts[] = $knowledge;
            }

            return [
                'campaign_name' => trim((string) $campaign->name) ?: null,
                'brand_persona' => $persona !== '' ? $persona : null,
                'offer_summary' => $parts !== [] ? implode("\n", $parts) : null,
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    /**
     * Persist AI qualification & sentiment shift onto linked campaign recipients and sync
     * the lead's pipeline stage (routing low-affordability replies to Not Qualified,
     * polite/cooling/declined replies to Not Interested, active exploratory replies to
     * Connected / DM Sent, and qualified buyers to Engaged / Qualified — never auto-moving
     * to Closed Lost).
     *
     * @param  array<string, mixed>  $normalized
     */
    protected function syncQualificationToRecipientsAndStage(Lead $lead, array $normalized, bool $hasInboundReply = false): void
    {
        try {
            $recipientTable = (new LinkedinCampaignRecipient)->getTable();
            if (Schema::hasTable($recipientTable)) {
                $recipients = LinkedinCampaignRecipient::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('lead_id', $lead->id)
                    ->get();

                $syncedAt = now()->toIso8601String();
                foreach ($recipients as $recipient) {
                    $meta = is_array($recipient->metadata) ? $recipient->metadata : [];
                    $meta['sentiment'] = $normalized['sentiment'];
                    $meta['sentiment_trajectory'] = $normalized['sentiment_trajectory'];
                    $meta['offer_interest'] = $normalized['offer_interest'];
                    $meta['affordability_fit'] = $normalized['affordability_fit'];
                    $meta['qualified_for_offer'] = (bool) $normalized['qualified_for_offer'];
                    $meta['qualification_rationale'] = $normalized['qualification_rationale'];
                    $meta['qualification_analyzed_at'] = $syncedAt;

                    $recipient->forceFill(['metadata' => $meta])->saveQuietly();
                }
            }
        } catch (Throwable) {
            // Keep conversation intelligence saved even if recipient table is unavailable in unit tests.
        }

        try {
            $currentStage = strtolower(trim((string) ($lead->pipelineStage?->name ?? '')));
            // Never touch advanced pipeline stages or manual terminal/nurture stages.
            foreach (['call', 'meeting', 'demo', 'proposal', 'closed won', 'closed lost', 'lost', 'disqualif', 'not qualified', 'not interested', 'nurture'] as $protected) {
                if ($currentStage !== '' && str_contains($currentStage, $protected)) {
                    return;
                }
            }

            $pipelineId = $lead->pipeline_id;
            if (! $pipelineId) {
                $pipelineId = Pipeline::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('model', Lead::class)
                    ->value('id');
            }
            if (! $pipelineId) {
                return;
            }

            $stages = PipelineStage::withoutGlobalScope(BelongsToTeamsScope::class)
                ->where('pipeline_id', $pipelineId)
                ->orderBy('order', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            if ($stages->isEmpty()) {
                return;
            }

            $qualified = (bool) ($normalized['qualified_for_offer'] ?? false);
            $isCurrentlyQualifiedStage = (str_contains($currentStage, 'engaged') || str_contains($currentStage, 'qualified'))
                && ! str_contains($currentStage, 'not qualified');

            $findStage = static function (array $exactNames, ?string $fallbackContains = null, ?string $excludeContains = null) use ($stages): ?PipelineStage {
                foreach ($exactNames as $name) {
                    $match = $stages->last(fn (PipelineStage $s): bool => strtolower(trim((string) $s->name)) === $name);
                    if ($match) {
                        return $match;
                    }
                }
                if ($fallbackContains !== null) {
                    return $stages->last(function (PipelineStage $s) use ($fallbackContains, $excludeContains): bool {
                        $lower = strtolower(trim((string) $s->name));

                        return str_contains($lower, $fallbackContains)
                            && ($excludeContains === null || ! str_contains($lower, $excludeContains));
                    });
                }

                return null;
            };

            $target = null;

            if ($qualified && ! $isCurrentlyQualifiedStage) {
                $target = $findStage(['engaged / qualified'], 'qualified', 'not qualified');
            } elseif (! $qualified) {
                $sentiment = strtolower(trim((string) ($normalized['sentiment'] ?? '')));
                $trajectory = strtolower(trim((string) ($normalized['sentiment_trajectory'] ?? '')));
                $offerInterest = strtolower(trim((string) ($normalized['offer_interest'] ?? '')));
                $affordability = strtolower(trim((string) ($normalized['affordability_fit'] ?? '')));
                $summaryText = strtolower(trim((string) ($normalized['summary'] ?? '').' '.(string) ($normalized['next_best_action'] ?? '')));
                $isTimingDeferral = in_array($sentiment, ['timing_deferral', 'deferral'], true)
                    || in_array($offerInterest, ['timing', 'later', 'deferred'], true)
                    || (bool) preg_match(
                        '/\b(?:not\s+right\s+now|next\s+quarter|few\s+(?:weeks|months)|reach\s+(?:back\s+)?out\s+(?:in|later|next)|circle\s+back|check\s+back\s+(?:in|later)|locked\s+into\s+a\s+contract|after\s+the\s+holidays|revisit\s+(?:in|later|next))\b/i',
                        $summaryText
                    );

                if ($hasInboundReply && $affordability === 'low') {
                    $target = $findStage(['not qualified'])
                        ?? ($isCurrentlyQualifiedStage ? $findStage(['replied / qualifying', 'connected / dm sent'], 'connected') : null);
                } elseif ($hasInboundReply && $isTimingDeferral) {
                    $target = $findStage(['nurture / timing'], 'nurture')
                        ?? ($isCurrentlyQualifiedStage ? $findStage(['replied / qualifying', 'connected / dm sent'], 'connected') : null);
                } elseif ($hasInboundReply && (
                    in_array($sentiment, ['polite_pass', 'negative'], true)
                    || $trajectory === 'cooling'
                    || in_array($offerInterest, ['polite_only', 'none'], true)
                )) {
                    $target = $findStage(['not interested'])
                        ?? ($isCurrentlyQualifiedStage ? $findStage(['replied / qualifying', 'connected / dm sent'], 'connected') : null);
                } elseif ($hasInboundReply) {
                    // Exploratory/warm inbound reply not yet meeting qualification threshold -> Replied / Qualifying.
                    $target = $findStage(['replied / qualifying'], 'replied')
                        ?? ($isCurrentlyQualifiedStage ? $findStage(['connected / dm sent'], 'connected') : null);
                } elseif ($isCurrentlyQualifiedStage) {
                    $target = $findStage(['connected / dm sent'], 'connected');
                }
            }

            if ($target && (int) $lead->pipeline_stage_id !== (int) $target->id) {
                $lead->forceFill([
                    'pipeline_id' => $pipelineId,
                    'pipeline_stage_id' => $target->id,
                    'pipeline_stage_order' => $target->order,
                ])->saveQuietly();
            }
        } catch (Throwable) {
            // Non-fatal in minimal test schemas.
        }
    }

    /**
     * Safe Auto-Enrichment:
     * Only attaches a high-confidence Pass 1 email or phone to the Lead's primary Person
     * when that field is currently empty, never touching own-domain addresses and never
     * creating secondary stakeholder Person records automatically.
     *
     * @param  array<string, mixed>  $pass1
     * @param  array<int, array<string, mixed>>  $stakeholders
     * @return array{email: ?string, phone: ?string}
     */
    protected function applySafeAutoEnrichment(Lead $lead, array $pass1, array $stakeholders = []): array
    {
        $enriched = ['email' => null, 'phone' => null];
        $person = $lead->person;

        if (! $person) {
            return $enriched;
        }

        $notes = [];

        if (! $person->getPrimaryEmail()) {
            $candidate = $this->selectPrimaryPersonEmailCandidate($person, $pass1['emails'] ?? [], $stakeholders);
            if ($candidate !== null) {
                $person->emails()->create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'address' => $candidate['value'],
                    'type' => 'work',
                    'primary' => true,
                    'team_id' => $lead->team_id,
                ]);
                $enriched['email'] = $candidate['value'];
                $notes[] = "primary email {$candidate['value']} (from activity #{$candidate['outreach_activity_id']})";
            }
        }

        if (! $person->getPrimaryPhone()) {
            $candidate = $this->selectPrimaryPersonPhoneCandidate($pass1['phones'] ?? []);
            if ($candidate !== null) {
                $person->phones()->create([
                    'external_id' => Uuid::uuid4()->toString(),
                    'number' => $candidate['value'],
                    'type' => 'mobile',
                    'primary' => true,
                    'team_id' => $lead->team_id,
                ]);
                $enriched['phone'] = $candidate['value'];
                $notes[] = "primary phone {$candidate['value']} (from activity #{$candidate['outreach_activity_id']})";
            }
        }

        if ($notes !== []) {
            $this->logLeadNote(
                $lead,
                'Auto-enriched primary contact '.$person->name.' with '.implode(' and ', $notes).' via Conversation Intelligence.',
                auth()->id() ?? $lead->user_owner_id
            );
        }

        return $enriched;
    }

    /**
     * Pick a high-confidence Pass 1 email belonging to the Lead's primary Person.
     *
     * @param  array<int, array<string, mixed>>  $emails
     * @param  array<int, array<string, mixed>>  $stakeholders
     * @return array<string, mixed>|null
     */
    protected function selectPrimaryPersonEmailCandidate(Person $person, array $emails, array $stakeholders = []): ?array
    {
        $firstName = strtolower(trim((string) $person->first_name));
        $lastName = strtolower(trim((string) $person->last_name));

        // Exclude any email explicitly attributed by LLM to a different named stakeholder.
        $otherStakeholderEmails = [];
        foreach ($stakeholders as $row) {
            $sEmail = strtolower(trim((string) ($row['email'] ?? '')));
            $sName = strtolower(trim((string) ($row['name'] ?? '')));
            if ($sEmail === '' || $sName === '') {
                continue;
            }
            $matchesPrimary = ($firstName !== '' && str_contains($sName, $firstName))
                || ($lastName !== '' && str_contains($sName, $lastName));
            if (! $matchesPrimary) {
                $otherStakeholderEmails[$sEmail] = true;
            }
        }

        $inboundProspectEmails = array_values(array_filter(
            $emails,
            fn (array $row) => ! ($row['is_own_domain'] ?? false)
                && ($row['direction'] ?? '') === OutreachActivity::DIRECTION_INBOUND
                && ! isset($otherStakeholderEmails[strtolower((string) ($row['value'] ?? ''))])
        ));

        if ($inboundProspectEmails === []) {
            return null;
        }

        // 1. Prefer an email whose local-part matches the primary person's first or last name.
        foreach ($inboundProspectEmails as $row) {
            $local = strtolower(explode('@', (string) $row['value'])[0] ?? '');
            if (($firstName !== '' && strlen($firstName) >= 2 && str_contains($local, $firstName))
                || ($lastName !== '' && strlen($lastName) >= 2 && str_contains($local, $lastName))) {
                return $row;
            }
        }

        // 2. If only a single non-own inbound email exists and doesn't look like another person's full name, attach it safely.
        if (count($inboundProspectEmails) === 1) {
            $local = strtolower(explode('@', (string) $inboundProspectEmails[0]['value'])[0] ?? '');
            $looksLikeDifferentPerson = $firstName !== '' && preg_match('/^[a-z]{2,}[._-][a-z]{2,}$/', $local) === 1;
            if (! $looksLikeDifferentPerson) {
                return $inboundProspectEmails[0];
            }
        }

        // Multiple or ambiguous inbound emails -> leave for 1-click UI confirmation.
        return null;
    }

    /**
     * Pick a high-confidence Pass 1 phone from an inbound message.
     *
     * @param  array<int, array<string, mixed>>  $phones
     * @return array<string, mixed>|null
     */
    protected function selectPrimaryPersonPhoneCandidate(array $phones): ?array
    {
        $inboundPhones = array_values(array_filter(
            $phones,
            fn (array $row) => ($row['direction'] ?? '') === OutreachActivity::DIRECTION_INBOUND
        ));

        if (count($inboundPhones) === 1) {
            return $inboundPhones[0];
        }

        return null;
    }

    /**
     * Mark each stakeholder with whether it is the primary contact or already exists in CRM.
     *
     * @param  array<int, array<string, mixed>>  $stakeholders
     * @return array<int, array<string, mixed>>
     */
    protected function annotateStakeholders(Lead $lead, array $stakeholders): array
    {
        $primaryEmail = strtolower(trim((string) ($lead->getPrimaryEmail()?->address ?? '')));
        $primaryName = strtolower(trim((string) ($lead->person?->name ?? '')));

        $knownEmails = Email::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('emailable_type', (new Person)->getMorphClass())
            ->get()
            ->mapWithKeys(fn (Email $row) => [strtolower(trim((string) $row->address)) => (int) $row->emailable_id]);

        return array_values(array_map(function (array $row) use ($primaryEmail, $primaryName, $knownEmails, $lead): array {
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $name = strtolower(trim((string) ($row['name'] ?? '')));

            $isPrimary = ($email !== '' && $email === $primaryEmail)
                || ($primaryName !== '' && $name !== '' && $name === $primaryName);

            $existingPersonId = $email !== '' ? ($knownEmails[$email] ?? null) : null;
            if ($isPrimary && ! $existingPersonId && $lead->person_id) {
                $existingPersonId = $lead->person_id;
            }

            $row['is_primary_contact'] = $isPrimary;
            $row['already_in_crm'] = $isPrimary || $existingPersonId !== null;
            $row['person_id'] = $existingPersonId;

            return $row;
        }, $stakeholders));
    }

    /**
     * Resolve our own sender domains so our own addresses are never attached to prospects.
     *
     * @return array<int, string>
     */
    public function resolveOwnDomains(): array
    {
        $emails = array_filter([
            (string) config('laravel-crm.pre_call.sender_email', ''),
            (string) config('laravel-crm.email_backfill.email', ''),
            (string) config('mail.from.address', ''),
        ]);

        try {
            $table = (new EmailAccount)->getTable();
            if (Schema::hasTable($table)) {
                $accountEmails = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->pluck('email')
                    ->filter()
                    ->all();
                $emails = array_merge($emails, $accountEmails);
            }
        } catch (Throwable) {
            // Ignore when table is unavailable.
        }

        $domains = [];
        foreach ($emails as $email) {
            $trimmed = strtolower(trim((string) $email));
            if (str_contains($trimmed, '@')) {
                $domain = substr(strrchr($trimmed, '@') ?: '', 1);
                if ($domain !== '' && ! in_array($domain, self::FREE_EMAIL_DOMAINS, true)) {
                    $domains[$domain] = $domain;
                }
            }
        }

        return array_values($domains);
    }

    protected function detectMeetingProvider(string $host): ?string
    {
        foreach (self::MEETING_PROVIDERS as $domain => $label) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return $label;
            }
        }

        return null;
    }

    protected function logLeadNote(Lead $lead, string $content, ?int $userId = null): Note
    {
        $note = Note::create([
            'external_id' => Uuid::uuid4()->toString(),
            'content' => $content,
            'noteable_type' => $lead->getMorphClass(),
            'noteable_id' => $lead->id,
            'user_created_id' => $userId,
            'user_updated_id' => $userId,
            'team_id' => $lead->team_id,
        ]);

        $lead->activities()->create([
            'causeable_type' => $userId ? (config('auth.providers.users.model') ?: 'App\\Models\\User') : null,
            'causeable_id' => $userId,
            'timelineable_type' => $lead->getMorphClass(),
            'timelineable_id' => $lead->id,
            'recordable_type' => $note->getMorphClass(),
            'recordable_id' => $note->id,
            'team_id' => $lead->team_id,
        ]);

        return $note;
    }

    /**
     * @return array<int, string>
     */
    protected function cleanStringList(mixed $items, int $limit): array
    {
        if (! is_array($items)) {
            return [];
        }

        $clean = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
            if (count($clean) >= $limit) {
                break;
            }
        }

        return $clean;
    }

    protected function cleanNullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || strtolower($trimmed) === 'null' || strtolower($trimmed) === 'n/a') {
            return null;
        }

        return $trimmed;
    }

    protected function guessNameFromEmail(string $email): string
    {
        $local = explode('@', $email)[0] ?? '';
        $name = trim(ucwords(str_replace(['.', '_', '-'], ' ', $local)));

        return $name !== '' ? $name : $email;
    }
}
