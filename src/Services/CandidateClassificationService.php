<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\OutreachContactCandidate;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;

class CandidateClassificationService
{
    public const BATCH_SIZE = 10;

    public const HIGH_CONFIDENCE_THRESHOLD = 0.85;

    public const SILENT_CONNECTION_CONFIDENCE = 0.400;

    public function __construct(
        protected OutreachLlmClient $llmClient
    ) {}

    /**
     * Classify pending unclassified candidates for a team.
     *
     * @return array{
     *     processed: int,
     *     deterministic: int,
     *     llm: int,
     *     fallback: int,
     *     unclassified: int
     * }
     */
    public function classifyPendingForTeam(?int $teamId = null, int $limit = 25): array
    {
        $candidates = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->where('status', OutreachContactCandidate::STATUS_PENDING_TRIAGE)
            ->whereNull('classified_at')
            ->orderByDesc('last_interaction_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        return $this->classifyBatch($candidates, $teamId);
    }

    /**
     * Classify a batch of candidates using deterministic fast-paths and batched LLM calls.
     *
     * @param  Collection<int, OutreachContactCandidate>|array<int, OutreachContactCandidate|int>  $candidates
     * @return array{
     *     processed: int,
     *     deterministic: int,
     *     llm: int,
     *     fallback: int,
     *     unclassified: int
     * }
     */
    public function classifyBatch(Collection|array $candidates, ?int $teamId = null): array
    {
        $stats = [
            'processed' => 0,
            'deterministic' => 0,
            'llm' => 0,
            'fallback' => 0,
            'unclassified' => 0,
        ];

        $models = $this->normalizeCandidates($candidates, $teamId);
        if ($models->isEmpty()) {
            return $stats;
        }

        $effectiveTeamId = $teamId ?? $models->first()?->team_id;
        $ventures = $this->loadVentures($effectiveTeamId);

        $llmQueue = collect();

        foreach ($models as $candidate) {
            if ($this->isSilentConnection($candidate)) {
                $this->applySilentConnectionClassification($candidate);
                $stats['processed']++;
                $stats['deterministic']++;

                continue;
            }

            $llmQueue->push($candidate);
        }

        if ($llmQueue->isEmpty()) {
            return $stats;
        }

        $allowKeywordFallback = (bool) config('laravel-crm.outreach_ai.discovery_keyword_fallback', false);

        foreach ($llmQueue->chunk(self::BATCH_SIZE) as $chunk) {
            $resultsById = $this->requestLlmBatch($chunk, $ventures);

            foreach ($chunk as $candidate) {
                $item = $resultsById[$candidate->id] ?? null;

                if (is_array($item)) {
                    $this->applyLlmClassification($candidate, $item, $ventures);
                    $stats['processed']++;
                    $stats['llm']++;

                    continue;
                }

                if ($allowKeywordFallback && $this->applyKeywordFallbackClassification($candidate, $ventures)) {
                    $stats['processed']++;
                    $stats['fallback']++;

                    continue;
                }

                $stats['unclassified']++;
            }
        }

        return $stats;
    }

    /**
     * @param  Collection<int, OutreachContactCandidate>|array<int, OutreachContactCandidate|int>  $candidates
     * @return Collection<int, OutreachContactCandidate>
     */
    protected function normalizeCandidates(Collection|array $candidates, ?int $teamId): Collection
    {
        $collection = $candidates instanceof Collection ? $candidates : collect($candidates);
        if ($collection->isEmpty()) {
            return collect();
        }

        $models = collect();
        $idsToFetch = [];

        foreach ($collection as $item) {
            if ($item instanceof OutreachContactCandidate) {
                $models->push($item);
            } elseif (is_numeric($item) && (int) $item > 0) {
                $idsToFetch[] = (int) $item;
            }
        }

        if ($idsToFetch !== []) {
            $fetched = OutreachContactCandidate::withoutGlobalScope(BelongsToTeamsScope::class)
                ->when(
                    $teamId !== null,
                    fn (Builder $q) => $q->where('team_id', $teamId)
                )
                ->whereIn('id', array_values(array_unique($idsToFetch)))
                ->get();

            $models = $models->merge($fetched);
        }

        return $models->unique('id')->values();
    }

    /**
     * @return Collection<int, array{
     *     id: int,
     *     name: string,
     *     slug: string,
     *     brand_voice_name: ?string,
     *     brand_voice_description: ?string,
     *     classification_context: ?string
     * }>
     */
    protected function loadVentures(?int $teamId): Collection
    {
        return ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->with('brandVoice')
            ->when(
                $teamId === null,
                fn (Builder $q) => $q->whereNull('team_id'),
                fn (Builder $q) => $q->where('team_id', $teamId)
            )
            ->orderBy('name')
            ->get()
            ->map(static function (ChannelIdentity $identity): array {
                $metadata = is_array($identity->metadata) ? $identity->metadata : [];
                $context = isset($metadata['classification_context']) && is_string($metadata['classification_context'])
                    ? trim($metadata['classification_context'])
                    : null;

                $voiceName = $identity->brandVoice?->display_name
                    ?: ($identity->brandVoice?->name ?: $identity->brandVoice?->brand_persona);
                $voiceDesc = $identity->brandVoice?->positioning
                    ?: $identity->brandVoice?->description;

                return [
                    'id' => (int) $identity->id,
                    'name' => trim((string) $identity->name),
                    'slug' => strtolower(trim((string) $identity->slug)),
                    'brand_voice_name' => is_string($voiceName) && trim($voiceName) !== '' ? trim($voiceName) : null,
                    'brand_voice_description' => is_string($voiceDesc) && trim($voiceDesc) !== '' ? trim($voiceDesc) : null,
                    'classification_context' => $context !== '' ? $context : null,
                ];
            })
            ->values();
    }

    protected function isSilentConnection(OutreachContactCandidate $candidate): bool
    {
        $samples = is_array($candidate->sample_messages) ? $candidate->sample_messages : [];
        $hasMessages = false;

        foreach ($samples as $msg) {
            if (is_array($msg) && trim((string) ($msg['body'] ?? '')) !== '') {
                $hasMessages = true;
                break;
            }
        }

        $hasHeadline = trim((string) ($candidate->headline ?? '')) !== '';
        $hasCompany = trim((string) ($candidate->company_name ?? '')) !== '';

        return ! $hasMessages && ! $hasHeadline && ! $hasCompany;
    }

    protected function applySilentConnectionClassification(OutreachContactCandidate $candidate): void
    {
        $metadata = is_array($candidate->metadata) ? $candidate->metadata : [];
        $metadata['classification_source'] = 'deterministic_silent';

        $candidate->update([
            'suggested_disposition' => OutreachContactCandidate::DISPOSITION_CONTACT,
            'suggested_channel_identity_id' => null,
            'ai_confidence' => self::SILENT_CONNECTION_CONFIDENCE,
            'ai_summary' => 'Silent connection with no message history yet.',
            'ai_reasoning' => 'No conversation context or headline available.',
            'classified_at' => now(),
            'metadata' => $metadata,
        ]);
    }

    /**
     * @param  Collection<int, OutreachContactCandidate>  $chunk
     * @param  Collection<int, array<string, mixed>>  $ventures
     * @return array<int, array<string, mixed>>
     */
    protected function requestLlmBatch(Collection $chunk, Collection $ventures): array
    {
        $system = $this->buildSystemPrompt($ventures);
        $user = $this->buildUserPrompt($chunk);

        $decoded = $this->llmClient->chatJson($system, $user, [
            'temperature' => 0.2,
            'max_tokens' => 1500,
            'timeout_seconds' => 25,
        ]);

        if (! is_array($decoded)) {
            return [];
        }

        $items = $this->extractCandidateItems($decoded);
        $indexed = [];

        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item['id']) || ! is_numeric($item['id'])) {
                continue;
            }

            $indexed[(int) $item['id']] = $item;
        }

        return $indexed;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $ventures
     */
    protected function buildSystemPrompt(Collection $ventures): string
    {
        $ventureLines = [];

        foreach ($ventures as $venture) {
            $parts = ["slug: \"{$venture['slug']}\"", "name: \"{$venture['name']}\""];
            if (! empty($venture['classification_context'])) {
                $parts[] = 'context: "'.mb_substr((string) $venture['classification_context'], 0, 400, 'UTF-8').'"';
            }
            if (! empty($venture['brand_voice_name'])) {
                $parts[] = "voice: \"{$venture['brand_voice_name']}\"";
            }
            if (! empty($venture['brand_voice_description'])) {
                $parts[] = 'voice_desc: "'.mb_substr((string) $venture['brand_voice_description'], 0, 240, 'UTF-8').'"';
            }
            $ventureLines[] = '- '.implode(' | ', $parts);
        }

        $ventureBlock = $ventureLines !== []
            ? implode("\n", $ventureLines)
            : '- (No ventures configured; set venture_slug to null)';

        return <<<PROMPT
You are a B2B CRM triage classifier. Given discovered contacts and their recent messages, classify each contact into:
- disposition:
  - "lead": prospective customer, partner, investor, or commercial buyer relevant to one of the configured ventures
  - "contact": colleague, mentor, peer, warm network connection, or ambiguous contact worth keeping as a Person without creating a sales Lead
  - "ignore": family, personal friend, recruiter pitch, vendor spam, newsletter, or irrelevant noise
- venture_slug: the exact slug of the best matching venture from the list below, or null if none applies (or disposition is "ignore").
- confidence: float between 0.0 and 1.0.
- summary: concise 1-line summary (<= 140 chars).
- reasoning: brief evidence-based rationale (<= 280 chars).

Configured Ventures:
{$ventureBlock}

Return ONLY a strict JSON array matching this exact schema (no markdown fences, no commentary):
[{"id": 123, "disposition": "lead", "venture_slug": "alchemy", "confidence": 0.92, "summary": "...", "reasoning": "..."}]
PROMPT;
    }

    /**
     * @param  Collection<int, OutreachContactCandidate>  $chunk
     */
    protected function buildUserPrompt(Collection $chunk): string
    {
        $payload = $chunk->map(static function (OutreachContactCandidate $candidate): array {
            $samples = is_array($candidate->sample_messages) ? array_slice($candidate->sample_messages, -5) : [];
            $compactSamples = [];

            foreach ($samples as $msg) {
                if (! is_array($msg)) {
                    continue;
                }
                $body = trim((string) ($msg['body'] ?? ''));
                if ($body === '') {
                    continue;
                }

                $entry = [
                    'direction' => (string) ($msg['direction'] ?? 'inbound'),
                    'body' => mb_substr($body, 0, 300, 'UTF-8'),
                ];
                if (! empty($msg['subject'])) {
                    $entry['subject'] = mb_substr((string) $msg['subject'], 0, 120, 'UTF-8');
                }
                $compactSamples[] = $entry;
            }

            return [
                'id' => (int) $candidate->id,
                'platform' => (string) $candidate->platform,
                'discovery_source' => (string) $candidate->discovery_source,
                'display_name' => $candidate->display_name,
                'headline' => $candidate->headline,
                'company_name' => $candidate->company_name,
                'email' => $candidate->email,
                'sample_messages' => $compactSamples,
            ];
        })->values()->all();

        return 'Classify these discovered contacts:'."\n".json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<mixed>  $decoded
     * @return array<int, mixed>
     */
    protected function extractCandidateItems(array $decoded): array
    {
        if (array_is_list($decoded)) {
            return $decoded;
        }

        foreach (['results', 'candidates', 'items', 'data'] as $key) {
            if (isset($decoded[$key]) && is_array($decoded[$key]) && array_is_list($decoded[$key])) {
                return $decoded[$key];
            }
        }

        if (isset($decoded['id'])) {
            return [$decoded];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  Collection<int, array<string, mixed>>  $ventures
     */
    protected function applyLlmClassification(
        OutreachContactCandidate $candidate,
        array $item,
        Collection $ventures
    ): void {
        $disposition = $this->normalizeDisposition($item['disposition'] ?? null);
        $ventureSlug = isset($item['venture_slug']) && is_string($item['venture_slug'])
            ? trim($item['venture_slug'])
            : null;

        $ventureId = $disposition === OutreachContactCandidate::DISPOSITION_IGNORE
            ? null
            : $this->resolveVentureId($ventureSlug, $ventures);

        $confidence = $this->normalizeConfidence($item['confidence'] ?? 0.5);

        $summary = isset($item['summary']) && is_string($item['summary'])
            ? mb_substr(trim($item['summary']), 0, 140, 'UTF-8')
            : null;
        $reasoning = isset($item['reasoning']) && is_string($item['reasoning'])
            ? mb_substr(trim($item['reasoning']), 0, 280, 'UTF-8')
            : null;

        $metadata = is_array($candidate->metadata) ? $candidate->metadata : [];
        $metadata['classification_source'] = 'llm';
        $metadata['classification_model'] = $this->llmClient->model();

        $candidate->update([
            'suggested_disposition' => $disposition,
            'suggested_channel_identity_id' => $ventureId,
            'ai_confidence' => $confidence,
            'ai_summary' => $summary !== '' ? $summary : null,
            'ai_reasoning' => $reasoning !== '' ? $reasoning : null,
            'classified_at' => now(),
            'metadata' => $metadata,
        ]);
    }

    /**
     * Optional deterministic keyword fallback when LLM is unavailable and explicitly enabled.
     *
     * @param  Collection<int, array<string, mixed>>  $ventures
     */
    protected function applyKeywordFallbackClassification(
        OutreachContactCandidate $candidate,
        Collection $ventures
    ): bool {
        if ($ventures->isEmpty()) {
            return false;
        }

        $haystack = strtolower(implode(' ', array_filter([
            (string) ($candidate->headline ?? ''),
            (string) ($candidate->company_name ?? ''),
            (string) ($candidate->email ?? ''),
            implode(' ', array_map(
                static fn ($m): string => is_array($m) ? ((string) ($m['subject'] ?? '').' '.(string) ($m['body'] ?? '')) : '',
                is_array($candidate->sample_messages) ? $candidate->sample_messages : []
            )),
        ])));

        if (trim($haystack) === '') {
            return false;
        }

        $bestVenture = null;
        $bestScore = 0;

        foreach ($ventures as $venture) {
            $tokens = $this->extractKeywords(
                trim((string) $venture['name'].' '.(string) ($venture['classification_context'] ?? ''))
            );

            $score = 0;
            foreach ($tokens as $token) {
                if (str_contains($haystack, $token)) {
                    $score++;
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestVenture = $venture;
            }
        }

        if ($bestVenture === null || $bestScore === 0) {
            return false;
        }

        $metadata = is_array($candidate->metadata) ? $candidate->metadata : [];
        $metadata['classification_source'] = 'keyword_fallback';

        $candidate->update([
            'suggested_disposition' => $bestScore >= 2
                ? OutreachContactCandidate::DISPOSITION_LEAD
                : OutreachContactCandidate::DISPOSITION_CONTACT,
            'suggested_channel_identity_id' => $bestVenture['id'],
            'ai_confidence' => min(0.750, round(0.45 + ($bestScore * 0.10), 3)),
            'ai_summary' => "Matched {$bestVenture['name']} keywords (offline fallback).",
            'ai_reasoning' => "LLM unavailable; matched {$bestScore} keyword(s) from {$bestVenture['name']} context.",
            'classified_at' => now(),
            'metadata' => $metadata,
        ]);

        return true;
    }

    /**
     * @return array<int, string>
     */
    protected function extractKeywords(string $text): array
    {
        $parts = preg_split('/[^a-z0-9]+/i', strtolower($text)) ?: [];
        $stopWords = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'your', 'our', 'are', 'pty', 'ltd', 'inc', 'llc'];

        return array_values(array_unique(array_filter(
            $parts,
            static fn (string $token): bool => strlen($token) >= 4 && ! in_array($token, $stopWords, true)
        )));
    }

    protected function normalizeDisposition(mixed $value): string
    {
        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, OutreachContactCandidate::DISPOSITIONS, true)
            ? $normalized
            : OutreachContactCandidate::DISPOSITION_CONTACT;
    }

    protected function normalizeConfidence(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 0.500;
        }

        $float = (float) $value;
        if ($float > 1.0 && $float <= 100.0) {
            $float /= 100.0;
        }

        return round(max(0.0, min(1.0, $float)), 3);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $ventures
     */
    protected function resolveVentureId(?string $slugOrName, Collection $ventures): ?int
    {
        if ($slugOrName === null || $slugOrName === '') {
            return null;
        }

        $needle = strtolower(trim($slugOrName));

        foreach ($ventures as $venture) {
            if ($venture['slug'] === $needle || strtolower($venture['name']) === $needle) {
                return (int) $venture['id'];
            }
        }

        return null;
    }
}
