<?php

namespace VentureDrake\LaravelCrm\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\Treg\TregClient;

class ChannelVerificationService
{
    public const SUPPORTED_PLATFORMS = [
        'linkedin',
        'x',
        'instagram',
        'facebook',
        'reddit',
    ];

    public function __construct(
        private ?TregClient $treg = null,
        private ?SocialAccountHealthService $socialHealthService = null,
        private ?ChannelIdentityService $identityService = null,
    ) {
        $this->treg ??= app(TregClient::class);
        $this->socialHealthService ??= app(SocialAccountHealthService::class);
        $this->identityService ??= app(ChannelIdentityService::class);
    }

    /**
     * Verify a social channel via Treg and compute a deterministic Optimization Consensus score.
     *
     * @return array{
     *     ok: bool,
     *     cached: bool,
     *     status: string,
     *     optimization_score: ?int,
     *     consensus: array<string, mixed>,
     *     message: string,
     *     cost_micro: int,
     *     call_id: ?string
     * }
     */
    public function verifyAndAuditSocialAccount(
        SocialAccountHealth $social,
        ?string $profileUrlOrHandle = null,
        bool $force = false,
        ?CarbonInterface $now = null
    ): array {
        $timestamp = $now ? Carbon::instance($now) : now();
        $platform = strtolower(trim((string) $social->platform));

        if (! in_array($platform, self::SUPPORTED_PLATFORMS, true)) {
            return [
                'ok' => false,
                'cached' => false,
                'status' => SocialAccountHealth::VERIFICATION_UNVERIFIED,
                'optimization_score' => $social->optimization_score,
                'consensus' => [],
                'message' => "Treg profile verification is not supported for platform '{$platform}'.",
                'cost_micro' => 0,
                'call_id' => null,
            ];
        }

        $targetInput = trim((string) ($profileUrlOrHandle ?? $social->profile_url ?? $social->account_key));
        if ($targetInput === '' || strtolower($targetInput) === 'default') {
            return [
                'ok' => false,
                'cached' => false,
                'status' => SocialAccountHealth::VERIFICATION_UNVERIFIED,
                'optimization_score' => $social->optimization_score,
                'consensus' => [],
                'message' => 'Set a real profile URL or handle before running Treg verification.',
                'cost_micro' => 0,
                'call_id' => null,
            ];
        }

        $normalizedTarget = $this->normalizeTarget($platform, $targetInput);
        $cacheDays = max(1, (int) config('laravel-crm.treg.profile_audit_cache_days', 7));

        if (
            ! $force
            && $social->verified_at !== null
            && $social->verified_at->gt($timestamp->copy()->subDays($cacheDays))
            && $social->verification_status === SocialAccountHealth::VERIFICATION_VERIFIED
            && ($profileUrlOrHandle === null || $normalizedTarget['canonical_url'] === (string) $social->profile_url)
        ) {
            $cachedVerification = is_array($social->details['verification'] ?? null)
                ? $social->details['verification']
                : [];

            return [
                'ok' => true,
                'cached' => true,
                'status' => $social->verification_status,
                'optimization_score' => $social->optimization_score,
                'consensus' => $cachedVerification,
                'message' => sprintf(
                    'Using cached Treg verification for %s (%d/100, audited %s).',
                    $normalizedTarget['canonical_url'],
                    (int) ($social->optimization_score ?? 0),
                    $social->verified_at->diffForHumans($timestamp)
                ),
                'cost_micro' => 0,
                'call_id' => $cachedVerification['call_id'] ?? null,
            ];
        }

        if (! $this->treg->isConfigured()) {
            return [
                'ok' => false,
                'cached' => false,
                'status' => $social->verification_status ?: SocialAccountHealth::VERIFICATION_UNVERIFIED,
                'optimization_score' => $social->optimization_score,
                'consensus' => [],
                'message' => 'Treg API token is not configured. Set TREG_TOKEN in your environment to verify channels.',
                'cost_micro' => 0,
                'call_id' => null,
            ];
        }

        [$endpointId, $payload] = $this->buildTregRequest($platform, $normalizedTarget);
        $maxCost = (string) config('laravel-crm.treg.max_cost_usd', '0.02');

        try {
            $response = $this->treg->call(
                $endpointId,
                'POST',
                $payload,
                $social->team_id !== null ? (int) $social->team_id : null,
                $maxCost
            );
        } catch (Throwable $e) {
            Log::warning('Treg channel verification call failed', [
                'social_account_health_id' => $social->id,
                'platform' => $platform,
                'endpoint' => $endpointId,
                'error' => $e->getMessage(),
            ]);

            $social->update([
                'profile_url' => $normalizedTarget['canonical_url'],
                'verification_status' => SocialAccountHealth::VERIFICATION_FAILED,
            ]);

            return [
                'ok' => false,
                'cached' => false,
                'status' => SocialAccountHealth::VERIFICATION_FAILED,
                'optimization_score' => $social->optimization_score,
                'consensus' => [],
                'message' => 'Treg verification failed: '.$e->getMessage(),
                'cost_micro' => 0,
                'call_id' => null,
            ];
        }

        $profile = $this->extractProfileNode($response['data']);
        $servedBy = (string) ($response['data']['_treg']['served_by'] ?? $endpointId);
        $consensus = $this->scoreOptimizationConsensus($platform, $profile, $servedBy, $response['call_id'], $response['cost_micro']);

        $status = $consensus['exists_live']
            ? SocialAccountHealth::VERIFICATION_VERIFIED
            : SocialAccountHealth::VERIFICATION_NOT_FOUND;

        $details = is_array($social->details) ? $social->details : [];
        $details['verification'] = $consensus;

        $social->update([
            'profile_url' => $normalizedTarget['canonical_url'],
            'verification_status' => $status,
            'optimization_score' => $consensus['score'],
            'verified_at' => $timestamp,
            'details' => $details,
        ]);

        ChannelWarmupLog::create([
            'team_id' => $social->team_id,
            'channel_type' => ChannelWarmupLog::TYPE_SOCIAL,
            'channel_id' => $social->id,
            'action' => ChannelWarmupLog::ACTION_TREG_VERIFY,
            'status' => $status,
            'metadata' => [
                'platform' => $platform,
                'account_key' => $social->account_key,
                'profile_url' => $normalizedTarget['canonical_url'],
                'optimization_score' => $consensus['score'],
                'grade' => $consensus['grade'],
                'served_by' => $servedBy,
                'call_id' => $response['call_id'],
                'cost_micro' => $response['cost_micro'],
            ],
            'occurred_at' => $timestamp,
        ]);

        $refreshed = $this->socialHealthService->evaluateAccount(
            $social->platform,
            $social->account_key,
            $social->team_id !== null ? (int) $social->team_id : null,
            $timestamp
        );

        if ($refreshed->channel_identity_id) {
            $identity = ChannelIdentity::withoutGlobalScopes()->find($refreshed->channel_identity_id);
            if ($identity) {
                $this->identityService->recomputeScore($identity);
            }
        }

        $message = $status === SocialAccountHealth::VERIFICATION_VERIFIED
            ? sprintf(
                'Verified %s profile via Treg (%s): optimization consensus %d/100 (%s).',
                strtoupper($platform),
                $normalizedTarget['handle'] ?: $normalizedTarget['canonical_url'],
                $consensus['score'],
                str_replace('_', ' ', $consensus['grade'])
            )
            : sprintf(
                'Profile %s was not found publicly on %s via Treg.',
                $normalizedTarget['canonical_url'],
                strtoupper($platform)
            );

        return [
            'ok' => $status === SocialAccountHealth::VERIFICATION_VERIFIED,
            'cached' => false,
            'status' => $status,
            'optimization_score' => $consensus['score'],
            'consensus' => $consensus,
            'message' => $message,
            'cost_micro' => $response['cost_micro'],
            'call_id' => $response['call_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    public function scoreOptimizationConsensus(
        string $platform,
        array $profile,
        string $servedBy = 'treg',
        ?string $callId = null,
        int $costMicro = 0
    ): array {
        $displayName = $this->firstNonEmptyString($profile, [
            'full_name', 'name', 'display_name', 'title', 'fullName', 'screen_name', 'username',
        ]);
        $handle = $this->firstNonEmptyString($profile, [
            'username', 'handle', 'screen_name', 'public_identifier', 'linkedin_handle', 'slug',
        ]);
        $bio = $this->firstNonEmptyString($profile, [
            'headline', 'bio', 'description', 'about', 'summary', 'biography', 'public_description',
        ]);
        $avatar = $this->firstNonEmptyString($profile, [
            'avatar', 'avatar_url', 'profile_pic_url', 'profile_image_url', 'profile_image_url_https', 'photo_url', 'picture', 'icon_img',
        ]);
        $website = $this->firstNonEmptyString($profile, [
            'website', 'external_url', 'url', 'link', 'cta_url', 'blog',
        ]);
        $followers = $this->firstPositiveInt($profile, [
            'followers_count', 'followers', 'follower_count', 'connections_count', 'connection_count', 'subscribers', 'total_karma', 'link_karma',
        ]);
        $postsCount = $this->firstPositiveInt($profile, [
            'posts_count', 'media_count', 'statuses_count', 'tweet_count', 'post_count', 'recent_posts_count', 'comment_karma',
        ]);
        if ($postsCount === 0 && is_array($profile['experiences'] ?? $profile['experience'] ?? null)) {
            $postsCount = count($profile['experiences'] ?? $profile['experience']);
        }
        $isVerifiedBadge = (bool) ($profile['is_verified'] ?? $profile['verified'] ?? $profile['is_blue_verified'] ?? false);

        $existsLive = $displayName !== '' || $handle !== '';

        $checks = [];
        $recommendations = [];

        // 1. Live Existence (25 pts)
        $existsScore = $existsLive ? 25 : 0;
        $checks[] = [
            'key' => 'exists_live',
            'label' => 'Public profile reachable',
            'passed' => $existsLive,
            'score' => $existsScore,
            'max_score' => 25,
            'note' => $existsLive ? 'Confirmed live via Treg lookup.' : 'No live public profile returned for this handle/URL.',
        ];
        if (! $existsLive) {
            $recommendations[] = [
                'check' => 'verification',
                'title' => 'Verify profile URL or visibility',
                'summary' => "Confirm the {$platform} profile URL/handle is spelled correctly and publicly discoverable.",
            ];
        }

        // 2. Bio / Headline Clarity (20 pts)
        $bioLen = mb_strlen($bio);
        $bioScore = ! $existsLive ? 0 : ($bioLen >= 25 ? 20 : ($bioLen > 0 ? 10 : 0));
        $checks[] = [
            'key' => 'bio_headline',
            'label' => 'Headline / Bio positioning',
            'passed' => $bioScore >= 20,
            'score' => $bioScore,
            'max_score' => 20,
            'note' => $bioLen >= 25 ? "Clear positioning ({$bioLen} chars)." : ($bioLen > 0 ? 'Bio/headline is very short.' : 'Missing bio or headline.'),
        ];
        if ($existsLive && $bioScore < 20) {
            $recommendations[] = [
                'check' => 'optimization',
                'title' => 'Sharpen profile headline & bio',
                'summary' => 'Add a clear value proposition (25+ chars) stating who you help and the outcome you deliver.',
            ];
        }

        // 3. Visual Identity / Avatar (15 pts)
        $hasAvatar = $existsLive && $avatar !== '';
        $avatarScore = $hasAvatar ? 15 : 0;
        $checks[] = [
            'key' => 'avatar',
            'label' => 'Profile photo / brand avatar',
            'passed' => $hasAvatar,
            'score' => $avatarScore,
            'max_score' => 15,
            'note' => $hasAvatar ? 'Profile image detected.' : 'No profile image detected.',
        ];
        if ($existsLive && ! $hasAvatar) {
            $recommendations[] = [
                'check' => 'optimization',
                'title' => 'Add a high-trust profile photo',
                'summary' => 'Profiles without a clear headshot or brand mark suffer steep reply and acceptance drop-off.',
            ];
        }

        // 4. Audience & Trust Signal (15 pts)
        $audienceScore = ! $existsLive ? 0 : ($followers >= 250 ? 15 : ($followers >= 50 ? 10 : ($followers > 0 ? 5 : 0)));
        $checks[] = [
            'key' => 'audience',
            'label' => 'Audience & network footprint',
            'passed' => $audienceScore >= 10,
            'score' => $audienceScore,
            'max_score' => 15,
            'note' => $followers > 0 ? number_format($followers).' followers/connections.' : 'No visible audience count yet.',
        ];
        if ($existsLive && $audienceScore < 10) {
            $recommendations[] = [
                'check' => 'optimization',
                'title' => 'Grow baseline network before heavy outreach',
                'summary' => 'Build at least 50–250 relevant connections/followers via daily comments and content.',
            ];
        }

        // 5. Activity & Proof of Human (15 pts)
        $activityScore = ! $existsLive ? 0 : ($postsCount >= 10 ? 15 : ($postsCount >= 1 ? 8 : 0));
        $checks[] = [
            'key' => 'activity',
            'label' => 'Public posts / activity history',
            'passed' => $activityScore >= 8,
            'score' => $activityScore,
            'max_score' => 15,
            'note' => $postsCount > 0 ? number_format($postsCount).' public posts/entries detected.' : 'No public posts or history detected.',
        ];
        if ($existsLive && $activityScore < 8) {
            $recommendations[] = [
                'check' => 'optimization',
                'title' => 'Publish authority posts & human comments',
                'summary' => 'Empty profiles trigger spam filters; add 3–10 posts and consistent daily comments.',
            ];
        }

        // 6. Link / CTA / Verified Badge (10 pts)
        $hasLinkOrBadge = $existsLive && ($website !== '' || $isVerifiedBadge);
        $ctaScore = $hasLinkOrBadge ? 10 : 0;
        $checks[] = [
            'key' => 'cta_link',
            'label' => 'Website CTA or verified badge',
            'passed' => $hasLinkOrBadge,
            'score' => $ctaScore,
            'max_score' => 10,
            'note' => $website !== '' ? 'External link present.' : ($isVerifiedBadge ? 'Verified account badge detected.' : 'No website/CTA link detected.'),
        ];
        if ($existsLive && ! $hasLinkOrBadge) {
            $recommendations[] = [
                'check' => 'optimization',
                'title' => 'Add a website or booking CTA link',
                'summary' => 'Include your primary domain or landing page URL in the profile bio to anchor brand identity.',
            ];
        }

        $totalScore = $existsScore + $bioScore + $avatarScore + $audienceScore + $activityScore + $ctaScore;
        $grade = match (true) {
            ! $existsLive => 'not_found',
            $totalScore >= 80 => 'optimized',
            $totalScore >= 55 => 'needs_work',
            default => 'weak',
        };

        return [
            'exists_live' => $existsLive,
            'score' => $totalScore,
            'grade' => $grade,
            'checks' => $checks,
            'recommendations' => $recommendations,
            'profile_snapshot' => [
                'display_name' => $displayName,
                'handle' => $handle,
                'headline_or_bio' => mb_substr($bio, 0, 240),
                'followers_count' => $followers,
                'posts_count' => $postsCount,
                'has_avatar' => $hasAvatar,
                'has_link' => $website !== '',
                'verified_badge' => $isVerifiedBadge,
            ],
            'served_by' => $servedBy,
            'call_id' => $callId,
            'cost_micro' => $costMicro,
            'audited_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{handle: string, canonical_url: string}
     */
    public function normalizeTarget(string $platform, string $input): array
    {
        $trimmed = trim($input);
        if (preg_match('/^(www\.)?(linkedin\.com|x\.com|twitter\.com|instagram\.com|facebook\.com|reddit\.com)\//i', $trimmed)) {
            $trimmed = 'https://'.$trimmed;
        }

        $isUrl = str_starts_with(strtolower($trimmed), 'http://') || str_starts_with(strtolower($trimmed), 'https://');

        if ($isUrl) {
            $path = trim((string) parse_url($trimmed, PHP_URL_PATH), '/');
            $segments = array_values(array_filter(explode('/', $path)));
            $handle = match ($platform) {
                'linkedin' => (isset($segments[0]) && in_array(strtolower($segments[0]), ['in', 'company'], true) && isset($segments[1]))
                    ? $segments[1]
                    : (end($segments) ?: ''),
                'reddit' => (isset($segments[0]) && in_array(strtolower($segments[0]), ['u', 'user'], true) && isset($segments[1]))
                    ? $segments[1]
                    : (end($segments) ?: ''),
                default => $segments[0] ?? '',
            };
            $handle = ltrim((string) $handle, '@');

            return [
                'handle' => $handle,
                'canonical_url' => $trimmed,
            ];
        }

        $handle = ltrim($trimmed, '@/');
        if ($platform === 'reddit') {
            $handle = preg_replace('/^(u|user)\//i', '', $handle) ?? $handle;
        }

        $canonicalUrl = match ($platform) {
            'linkedin' => 'https://www.linkedin.com/in/'.$handle,
            'x' => 'https://x.com/'.$handle,
            'instagram' => 'https://www.instagram.com/'.$handle,
            'facebook' => 'https://www.facebook.com/'.$handle,
            'reddit' => 'https://www.reddit.com/user/'.$handle,
            default => $trimmed,
        };

        return [
            'handle' => $handle,
            'canonical_url' => $canonicalUrl,
        ];
    }

    /**
     * @param  array{handle: string, canonical_url: string}  $target
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected function buildTregRequest(string $platform, array $target): array
    {
        return match ($platform) {
            'linkedin' => [
                (string) config('laravel-crm.treg.linkedin_profile_endpoint', 'treg.linkedin.user.profile'),
                ['linkedin_url' => $target['canonical_url']],
            ],
            'x' => [
                (string) config('laravel-crm.treg.x_profile_endpoint', 'treg.x.user.profile'),
                ['username' => $target['handle']],
            ],
            'instagram' => [
                (string) config('laravel-crm.treg.instagram_profile_endpoint', 'treg.instagram.user.profile'),
                ['username' => $target['handle']],
            ],
            'facebook' => [
                (string) config('laravel-crm.treg.facebook_profile_endpoint', 'treg.facebook.user.profile'),
                ['url' => $target['canonical_url']],
            ],
            'reddit' => [
                (string) config('laravel-crm.treg.reddit_profile_endpoint', 'tikhub.x.reddit-app-fetch-user-profile'),
                ['username' => $target['handle']],
            ],
            default => [
                (string) config('laravel-crm.treg.serp_endpoint', 'treg.google.serp.organic'),
                ['q' => $target['canonical_url']],
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $responseData
     * @return array<string, mixed>
     */
    protected function extractProfileNode(array $responseData): array
    {
        if (isset($responseData['output']) && is_array($responseData['output'])) {
            return $responseData['output'];
        }
        if (isset($responseData['data']) && is_array($responseData['data'])) {
            if (isset($responseData['data']['user']) && is_array($responseData['data']['user'])) {
                return $responseData['data']['user'];
            }

            return $responseData['data'];
        }
        if (isset($responseData['profile']) && is_array($responseData['profile'])) {
            return $responseData['profile'];
        }

        return $responseData;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    protected function firstNonEmptyString(array $data, array $keys): string
    {
        foreach ($keys as $key) {
            $val = $data[$key] ?? null;
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    protected function firstPositiveInt(array $data, array $keys): int
    {
        foreach ($keys as $key) {
            $val = $data[$key] ?? null;
            if (is_numeric($val) && (int) $val > 0) {
                return (int) $val;
            }
        }

        return 0;
    }
}
