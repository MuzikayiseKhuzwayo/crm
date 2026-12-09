<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class OutreachPostService
{
    public const MAX_TRANSIENT_ATTEMPTS = 3;

    public const DEFAULT_LEASE_SECONDS = 300;

    public const CIRCUIT_BREAKER_ERROR_CODES = [
        'rate_limited',
        'captcha_detected',
        'account_suspended',
        'auth_expired',
    ];

    protected LinkedinSafetyGovernor $safetyGovernor;

    public function __construct(?LinkedinSafetyGovernor $safetyGovernor = null)
    {
        $this->safetyGovernor = $safetyGovernor ?? new LinkedinSafetyGovernor;
    }

    public function reclaimExpiredLeases(?int $teamId, ?CarbonInterface $now = null): int
    {
        $nowUtc = $now ? Carbon::instance($now)->copy()->utc() : Carbon::now('UTC');

        return $this->teamPostsQuery($teamId)
            ->where('status', OutreachPost::STATUS_LEASED)
            ->whereNotNull('lease_expires_at')
            ->where('lease_expires_at', '<=', $nowUtc)
            ->update([
                'status' => OutreachPost::STATUS_SCHEDULED,
                'lease_token' => null,
                'leased_at' => null,
                'lease_expires_at' => null,
                'worker_id' => null,
                'updated_at' => $nowUtc,
            ]);
    }

    /**
     * Atomically claim the next due scheduled post for a worker, enforcing
     * per-(platform, account_key) daily post caps and circuit breakers.
     *
     * @param  array<int, string>|null  $platforms
     * @return array<string, mixed>|null
     */
    public function claimNextPost(
        ?int $teamId,
        string $workerId,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
        ?string $accountKey = null,
        ?array $platforms = null,
        ?CarbonInterface $now = null
    ): ?array {
        $nowUtc = $now ? Carbon::instance($now)->copy()->utc() : Carbon::now('UTC');
        $leaseSeconds = max(60, min(900, $leaseSeconds));

        $this->reclaimExpiredLeases($teamId, $nowUtc);

        $query = $this->teamPostsQuery($teamId)
            ->dueForPublish($nowUtc)
            ->orderByRaw('CASE WHEN scheduled_at IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('scheduled_at', 'asc')
            ->orderBy('id', 'asc');

        $expandedAccountKeys = LinkedinOutreachService::expandAccountKeyFilter($accountKey);
        if ($expandedAccountKeys !== null) {
            $query->whereIn('account_key', $expandedAccountKeys);
        }

        if ($platforms !== null && count($platforms) > 0) {
            $normalizedPlatforms = array_values(array_unique(array_map(
                fn (string $p) => strtolower(trim($p)),
                $platforms
            )));
            $query->whereIn('platform', $normalizedPlatforms);
        }

        $candidates = $query->limit(50)->get();
        $capCache = [];

        foreach ($candidates as $candidate) {
            $platform = $candidate->effectivePlatform();
            $acctKey = $candidate->effectiveAccountKey();
            $cacheKey = $platform.':'.$acctKey;

            if (! array_key_exists($cacheKey, $capCache)) {
                $capCache[$cacheKey] = $this->safetyGovernor->evaluatePostCap(
                    $teamId,
                    $platform,
                    $acctKey,
                    $nowUtc
                );
            }

            if (! $capCache[$cacheKey]['allowed']) {
                continue;
            }

            $leaseToken = Uuid::uuid4()->toString();
            $leaseExpiresAt = $nowUtc->copy()->addSeconds($leaseSeconds);

            $claimed = DB::transaction(function () use ($candidate, $leaseToken, $nowUtc, $leaseExpiresAt, $workerId): bool {
                $updated = OutreachPost::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('id', $candidate->id)
                    ->where('status', OutreachPost::STATUS_SCHEDULED)
                    ->whereNull('lease_token')
                    ->update([
                        'status' => OutreachPost::STATUS_LEASED,
                        'lease_token' => $leaseToken,
                        'leased_at' => $nowUtc,
                        'lease_expires_at' => $leaseExpiresAt,
                        'worker_id' => $workerId,
                        'updated_at' => $nowUtc,
                    ]);

                return $updated === 1;
            });

            if (! $claimed) {
                continue;
            }

            $fresh = OutreachPost::withoutGlobalScope(BelongsToTeamsScope::class)->find($candidate->id);
            if (! $fresh) {
                continue;
            }

            return $this->formatClaimedPost($fresh, $capCache[$cacheKey]);
        }

        return null;
    }

    /**
     * Mark a leased post as published and record its live URL.
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public function completePost(
        OutreachPost $post,
        string $leaseToken,
        ?string $publishedUrl = null,
        ?array $metadata = null,
        ?CarbonInterface $now = null
    ): OutreachPost {
        $this->assertValidLease($post, $leaseToken);

        $nowUtc = $now ? Carbon::instance($now)->copy()->utc() : Carbon::now('UTC');
        $cleanUrl = $publishedUrl !== null ? trim($publishedUrl) : null;

        $post->forceFill([
            'status' => OutreachPost::STATUS_PUBLISHED,
            'published_url' => $cleanUrl !== '' ? $cleanUrl : null,
            'published_at' => $nowUtc,
            'lease_token' => null,
            'leased_at' => null,
            'lease_expires_at' => null,
            'worker_id' => null,
            'last_error_code' => null,
            'last_error_message' => null,
        ])->save();

        return $post->fresh();
    }

    /**
     * Handle a failed or cancelled post publish attempt.
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public function failPost(
        OutreachPost $post,
        string $leaseToken,
        string $errorCode,
        ?string $errorMessage = null,
        ?array $metadata = null,
        ?CarbonInterface $now = null
    ): OutreachPost {
        $this->assertValidLease($post, $leaseToken);

        $nowUtc = $now ? Carbon::instance($now)->copy()->utc() : Carbon::now('UTC');
        $errorCode = strtolower(trim($errorCode));

        $updates = [
            'lease_token' => null,
            'leased_at' => null,
            'lease_expires_at' => null,
            'worker_id' => null,
            'last_error_code' => $errorCode,
            'last_error_message' => $errorMessage,
        ];

        if ($errorCode === 'operator_cancelled') {
            $updates['status'] = OutreachPost::STATUS_SCHEDULED;
        } elseif (in_array($errorCode, self::CIRCUIT_BREAKER_ERROR_CODES, true)) {
            $updates['attempt_count'] = ((int) $post->attempt_count) + 1;
            $updates['status'] = OutreachPost::STATUS_FAILED;
            $this->tripPlatformCircuitBreaker(
                $post->team_id,
                $post->effectivePlatform(),
                $post->effectiveAccountKey(),
                $errorCode,
                $nowUtc
            );
        } elseif ($errorCode === 'transient_dom_error') {
            $nextAttempt = ((int) $post->attempt_count) + 1;
            $updates['attempt_count'] = $nextAttempt;

            if ($nextAttempt < self::MAX_TRANSIENT_ATTEMPTS) {
                $updates['status'] = OutreachPost::STATUS_SCHEDULED;
                $updates['scheduled_at'] = $nowUtc->copy()->addMinutes(5 * $nextAttempt);
            } else {
                $updates['status'] = OutreachPost::STATUS_FAILED;
            }
        } else {
            $updates['attempt_count'] = ((int) $post->attempt_count) + 1;
            $updates['status'] = OutreachPost::STATUS_FAILED;
        }

        $post->forceFill($updates)->save();

        return $post->fresh();
    }

    /**
     * @param  array<string, mixed>  $capEvaluation
     * @return array<string, mixed>
     */
    protected function formatClaimedPost(OutreachPost $post, array $capEvaluation): array
    {
        return [
            'post_id' => $post->external_id,
            'lease_token' => $post->lease_token,
            'lease_expires_at' => $post->lease_expires_at?->toIso8601String(),
            'platform' => $post->effectivePlatform(),
            'account_key' => $post->effectiveAccountKey(),
            'brand_persona' => $post->brand_persona,
            'target_url' => $post->target_url,
            'title' => $post->title,
            'body' => $post->body,
            'thread_items' => array_values(array_filter(
                is_array($post->thread_items) ? $post->thread_items : [],
                fn ($item) => is_string($item) && trim($item) !== ''
            )),
            'media_urls' => array_values(array_filter(
                is_array($post->media_urls) ? $post->media_urls : [],
                fn ($url) => is_string($url) && trim($url) !== ''
            )),
            'scheduled_at' => $post->scheduled_at?->toIso8601String(),
            'attempt_count' => (int) $post->attempt_count,
            'remaining_today' => (int) ($capEvaluation['remaining_today'] ?? 0),
        ];
    }

    protected function assertValidLease(OutreachPost $post, string $leaseToken): void
    {
        if (
            $post->status !== OutreachPost::STATUS_LEASED
            || ! is_string($post->lease_token)
            || ! hash_equals($post->lease_token, $leaseToken)
        ) {
            throw new RuntimeException('invalid_lease_token');
        }
    }

    protected function tripPlatformCircuitBreaker(
        ?int $teamId,
        string $platform,
        string $accountKey,
        string $reason,
        Carbon $nowUtc
    ): void {
        $query = LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('platform', $platform)
            ->where('account_key', $accountKey)
            ->where('status', LinkedinCampaign::STATUS_ACTIVE);

        if ($teamId === null) {
            $query->whereNull('team_id');
        } else {
            $query->where('team_id', $teamId);
        }

        $query->update([
            'status' => LinkedinCampaign::STATUS_CIRCUIT_BROKEN,
            'circuit_broken_at' => $nowUtc,
            'circuit_broken_reason' => $reason,
            'updated_at' => $nowUtc,
        ]);

        app(SocialAccountHealthService::class)->recordIncident(
            $platform,
            $accountKey,
            $reason,
            $teamId,
            $nowUtc
        );
    }

    /**
     * @return Builder<OutreachPost>
     */
    protected function teamPostsQuery(?int $teamId): Builder
    {
        $query = OutreachPost::withoutGlobalScope(BelongsToTeamsScope::class);

        return $teamId === null
            ? $query->whereNull('team_id')
            : $query->where('team_id', $teamId);
    }
}
