<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\AiGenerationLog;
use VentureDrake\LaravelCrm\Models\VoiceExemplar;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class VoiceExemplarService
{
    protected const LOGISTICS_PATTERN = '/\b(calendly|cal\.com|zoom\.us|meet\.google|teams\.microsoft|monday|tuesday|wednesday|thursday|friday|saturday|sunday|sounds good|see you at|sent the link|just sent)\b/i';

    /**
     * Resolve 3-4 rotated exemplars for drafting using strict multi-seat hierarchy:
     * user bucket -> user other bucket -> team shared bucket -> starter pack fallback.
     *
     * @param  array<int, int>  $recentExemplarIds
     * @return array<int, array{id: ?int, body: string, origin: string}>
     */
    public function resolveForDraft(
        ?int $teamId,
        ?int $userId,
        string $bucket = VoiceExemplar::BUCKET_PUBLIC,
        int $count = 3,
        array $recentExemplarIds = []
    ): array {
        $bucket = $bucket === VoiceExemplar::BUCKET_DIRECT
            ? VoiceExemplar::BUCKET_DIRECT
            : VoiceExemplar::BUCKET_PUBLIC;
        $otherBucket = $bucket === VoiceExemplar::BUCKET_PUBLIC
            ? VoiceExemplar::BUCKET_DIRECT
            : VoiceExemplar::BUCKET_PUBLIC;

        $table = (new VoiceExemplar)->getTable();
        if (! Schema::hasTable($table)) {
            return $this->starterPackFallback('blunt_builder', $bucket, $count);
        }

        $pool = collect();

        if ($userId !== null) {
            $pool = $this->queryBucket($teamId, $userId, $bucket);
            if ($pool->count() < $count) {
                $extra = $this->queryBucket($teamId, $userId, $otherBucket);
                $pool = $pool->concat($extra)->unique('id');
            }
        }

        if ($pool->count() < $count && $teamId !== null) {
            $teamPool = $this->queryBucket($teamId, null, $bucket);
            $pool = $pool->concat($teamPool)->unique('id');
            if ($pool->count() < $count) {
                $teamOther = $this->queryBucket($teamId, null, $otherBucket);
                $pool = $pool->concat($teamOther)->unique('id');
            }
        }

        if ($pool->isEmpty()) {
            return $this->starterPackFallback('blunt_builder', $bucket, $count);
        }

        $recentLookup = array_flip(array_map('intval', $recentExemplarIds));

        // Prefer non-recently-used exemplars first, then pinned/real human samples over starter packs.
        $sorted = $pool->sortBy(function (VoiceExemplar $ex) use ($recentLookup): array {
            $wasRecent = isset($recentLookup[(int) $ex->id]) ? 1 : 0;
            $isStarter = $ex->origin === VoiceExemplar::ORIGIN_STARTER_PACK ? 1 : 0;

            return [$wasRecent, $isStarter, mt_rand(0, 1000)];
        })->values();

        return $sorted->take($count)->map(fn (VoiceExemplar $ex): array => [
            'id' => (int) $ex->id,
            'body' => $ex->body,
            'origin' => (string) $ex->origin,
        ])->all();
    }

    /**
     * Ingest a verified human exemplar with PII scrubbing, dedupe, and bounded pool eviction.
     *
     * @param  array{team_id?: ?int, user_id?: ?int, bucket?: string, origin?: string, body: string, is_pinned?: bool, starter_pack_key?: ?string, source_generation_log_id?: ?int}  $data
     */
    public function ingest(array $data): ?VoiceExemplar
    {
        $clean = $this->scrubPii((string) ($data['body'] ?? ''));
        $words = str_word_count($clean);
        if ($clean === '' || $words < 4 || $words > 120) {
            return null;
        }

        $teamId = isset($data['team_id']) ? (int) $data['team_id'] : null;
        $userId = isset($data['user_id']) ? (int) $data['user_id'] : null;
        $bucket = ($data['bucket'] ?? VoiceExemplar::BUCKET_PUBLIC) === VoiceExemplar::BUCKET_DIRECT
            ? VoiceExemplar::BUCKET_DIRECT
            : VoiceExemplar::BUCKET_PUBLIC;
        $origin = (string) ($data['origin'] ?? VoiceExemplar::ORIGIN_MANUAL_PASTE);
        $hash = VoiceExemplar::computeHash($clean);

        $existing = VoiceExemplar::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->whereNull('user_id'))
            ->where('bucket', $bucket)
            ->where('content_hash', $hash)
            ->first();

        if ($existing) {
            if (! empty($data['is_pinned']) && ! $existing->is_pinned) {
                $existing->update(['is_pinned' => true]);
            }

            return $existing;
        }

        $created = VoiceExemplar::withoutGlobalScope(BelongsToTeamsScope::class)->create([
            'team_id' => $teamId,
            'user_id' => $userId,
            'bucket' => $bucket,
            'origin' => $origin,
            'body' => $clean,
            'content_hash' => $hash,
            'word_count' => $words,
            'is_pinned' => (bool) ($data['is_pinned'] ?? in_array($origin, [
                VoiceExemplar::ORIGIN_MANUAL_PASTE,
                VoiceExemplar::ORIGIN_CALIBRATION,
            ], true)),
            'starter_pack_key' => $data['starter_pack_key'] ?? null,
            'source_generation_log_id' => $data['source_generation_log_id'] ?? null,
        ]);

        $this->enforcePoolCap($teamId, $userId, $bucket);

        return $created;
    }

    /**
     * Promote a meaningful human-rewritten send into VoiceExemplars (admission-filtered).
     */
    public function maybePromoteEditedSend(AiGenerationLog $log): ?VoiceExemplar
    {
        if ($log->outcome !== AiGenerationLog::OUTCOME_SENT_EDITED) {
            return null;
        }

        $final = trim((string) ($log->final_sent_text ?? ''));
        if ($final === '') {
            return null;
        }

        $words = str_word_count($final);
        if ($words < 6 || $words > 75) {
            return null;
        }

        $dist = (float) ($log->edit_distance ?? 0.0);
        if ($dist < 0.25 || $dist > 0.95) {
            return null;
        }

        if ($words < 18 && preg_match(self::LOGISTICS_PATTERN, $final) === 1) {
            return null;
        }

        $bucket = in_array($log->surface, [
            AiGenerationLog::SURFACE_OPPORTUNITY_DM,
            AiGenerationLog::SURFACE_INBOUND_REPLY,
        ], true) ? VoiceExemplar::BUCKET_DIRECT : VoiceExemplar::BUCKET_PUBLIC;

        return $this->ingest([
            'team_id' => $log->team_id,
            'user_id' => $log->user_id,
            'bucket' => $bucket,
            'origin' => VoiceExemplar::ORIGIN_USER_EDITED_SEND,
            'body' => $final,
            'is_pinned' => false,
            'source_generation_log_id' => $log->id,
        ]);
    }

    public function seedStarterPack(?int $teamId, ?int $userId, string $packKey): int
    {
        $pack = VoiceExemplar::STARTER_PACKS[$packKey] ?? null;
        if (! $pack) {
            return 0;
        }

        // Remove any prior unpinned starter pack rows for this scope before seeding the chosen pack.
        VoiceExemplar::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->whereNull('user_id'))
            ->where('origin', VoiceExemplar::ORIGIN_STARTER_PACK)
            ->delete();

        $saved = 0;
        foreach ([VoiceExemplar::BUCKET_PUBLIC, VoiceExemplar::BUCKET_DIRECT] as $bucket) {
            foreach ($pack[$bucket] ?? [] as $snippet) {
                $row = $this->ingest([
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'bucket' => $bucket,
                    'origin' => VoiceExemplar::ORIGIN_STARTER_PACK,
                    'body' => $snippet,
                    'is_pinned' => false,
                    'starter_pack_key' => $packKey,
                ]);
                if ($row) {
                    $saved++;
                }
            }
        }

        return $saved;
    }

    /**
     * Save replies from the 8-post Voice Calibration flow.
     *
     * @param  array<string, string>  $repliesByPromptId
     */
    public function saveCalibrationReplies(?int $teamId, ?int $userId, array $repliesByPromptId): int
    {
        $promptBuckets = [];
        foreach (VoiceExemplar::CALIBRATION_PROMPTS as $prompt) {
            $promptBuckets[$prompt['id']] = $prompt['bucket'];
        }

        $saved = 0;
        foreach ($repliesByPromptId as $promptId => $replyText) {
            $trimmed = trim((string) $replyText);
            if ($trimmed === '') {
                continue;
            }
            $bucket = $promptBuckets[$promptId] ?? VoiceExemplar::BUCKET_PUBLIC;
            $row = $this->ingest([
                'team_id' => $teamId,
                'user_id' => $userId,
                'bucket' => $bucket,
                'origin' => VoiceExemplar::ORIGIN_CALIBRATION,
                'body' => $trimmed,
                'is_pinned' => true,
            ]);
            if ($row) {
                $saved++;
            }
        }

        return $saved;
    }

    public function scrubPii(string $text): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $text));
        $clean = (string) preg_replace('#https?://\S+#i', '', $clean);
        $clean = (string) preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[email]', $clean);
        // Normalize direct greeting names ("Hey Sarah," -> "Hey [Name],") without touching casual words like "bro"/"man".
        $clean = (string) preg_replace('/^((?i:hi|hey|hello))\s+(?!(?i:bro|man|dude|team|everyone|all|folks|there|glad|just|honestly)\b)([A-Z][a-z]{2,18})([,!.\s])/u', '$1 [Name]$3', $clean);

        return trim((string) preg_replace('/\s+/', ' ', $clean));
    }

    protected function queryBucket(?int $teamId, ?int $userId, string $bucket)
    {
        return VoiceExemplar::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->whereNull('user_id'))
            ->where('bucket', $bucket)
            ->orderByDesc('is_pinned')
            ->orderByDesc('id')
            ->limit(VoiceExemplar::MAX_PER_BUCKET)
            ->get();
    }

    protected function enforcePoolCap(?int $teamId, ?int $userId, string $bucket): void
    {
        $rows = VoiceExemplar::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId), fn ($q) => $q->whereNull('team_id'))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId), fn ($q) => $q->whereNull('user_id'))
            ->where('bucket', $bucket)
            ->get();

        // Auto-evict starter packs once the user has >= 8 real human exemplars in this bucket.
        $realCount = $rows->where('origin', '!=', VoiceExemplar::ORIGIN_STARTER_PACK)->count();
        if ($realCount >= 8) {
            $starterIds = $rows->where('origin', VoiceExemplar::ORIGIN_STARTER_PACK)->pluck('id')->all();
            if ($starterIds !== []) {
                VoiceExemplar::withoutGlobalScope(BelongsToTeamsScope::class)->whereIn('id', $starterIds)->delete();
                $rows = $rows->whereNotIn('id', $starterIds)->values();
            }
        }

        if ($rows->count() <= VoiceExemplar::MAX_PER_BUCKET) {
            return;
        }

        // Evict lowest-priority rows first: starter packs -> oldest unpinned -> oldest pinned.
        $evictCount = $rows->count() - VoiceExemplar::MAX_PER_BUCKET;
        $toEvict = $rows->sortBy(fn (VoiceExemplar $ex): array => [
            $ex->origin === VoiceExemplar::ORIGIN_STARTER_PACK ? 0 : 1,
            $ex->is_pinned ? 1 : 0,
            $ex->id,
        ])->take($evictCount)->pluck('id')->all();

        if ($toEvict !== []) {
            VoiceExemplar::withoutGlobalScope(BelongsToTeamsScope::class)->whereIn('id', $toEvict)->delete();
        }
    }

    /**
     * @return array<int, array{id: ?int, body: string, origin: string}>
     */
    protected function starterPackFallback(string $packKey, string $bucket, int $count): array
    {
        $pack = VoiceExemplar::STARTER_PACKS[$packKey] ?? VoiceExemplar::STARTER_PACKS['blunt_builder'];
        $items = $pack[$bucket] ?? $pack[VoiceExemplar::BUCKET_PUBLIC];
        shuffle($items);

        return array_map(fn (string $body): array => [
            'id' => null,
            'body' => $body,
            'origin' => VoiceExemplar::ORIGIN_STARTER_PACK,
        ], array_slice($items, 0, $count));
    }
}
