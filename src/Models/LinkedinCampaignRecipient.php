<?php

namespace VentureDrake\LaravelCrm\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;
use VentureDrake\LaravelCrm\Traits\SearchFilters;

class LinkedinCampaignRecipient extends Model
{
    use BelongsToTeams;
    use SearchFilters;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_LEASED = 'leased';

    public const STATUS_CONNECT_SENT = 'connect_sent';

    public const STATUS_AWAITING_COMMENT_REPLY = 'awaiting_comment_reply';

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_IN_SEQUENCE = 'in_sequence';

    public const STATUS_REPLIED = 'replied';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_LEASED,
        self::STATUS_CONNECT_SENT,
        self::STATUS_AWAITING_COMMENT_REPLY,
        self::STATUS_CONNECTED,
        self::STATUS_IN_SEQUENCE,
        self::STATUS_REPLIED,
        self::STATUS_COMPLETED,
        self::STATUS_SKIPPED,
        self::STATUS_FAILED,
    ];

    public const ACTIVE_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_LEASED,
        self::STATUS_CONNECT_SENT,
        self::STATUS_AWAITING_COMMENT_REPLY,
        self::STATUS_CONNECTED,
        self::STATUS_IN_SEQUENCE,
    ];

    public const ACTIONABLE_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_CONNECTED,
        self::STATUS_IN_SEQUENCE,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_REPLIED,
        self::STATUS_COMPLETED,
        self::STATUS_SKIPPED,
        self::STATUS_FAILED,
    ];

    protected $guarded = ['id'];

    protected $attributes = [
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'status' => self::STATUS_QUEUED,
        'current_step' => 0,
        'attempt_count' => 0,
    ];

    protected $casts = [
        'current_step' => 'integer',
        'attempt_count' => 'integer',
        'metadata' => 'array',
        'next_action_at' => 'datetime',
        'leased_at' => 'datetime',
        'lease_expires_at' => 'datetime',
        'connect_sent_at' => 'datetime',
        'connected_at' => 'datetime',
        'last_dm_sent_at' => 'datetime',
        'replied_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected $searchable = [
        'linkedin_url',
        'normalized_linkedin_slug',
        'platform_member_id',
        'profile_url',
        'normalized_handle',
    ];

    protected $filterable = [
        'status',
        'platform',
        'linkedin_campaign_id',
    ];

    public function getSearchable()
    {
        return $this->searchable;
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix').'linkedin_campaign_recipients';
    }

    public function campaign()
    {
        return $this->belongsTo(LinkedinCampaign::class, 'linkedin_campaign_id');
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function person()
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function events()
    {
        return $this->hasMany(LinkedinOutreachEvent::class, 'linkedin_campaign_recipient_id');
    }

    public function messages()
    {
        return $this->hasMany(LinkedinOutreachMessage::class, 'linkedin_campaign_recipient_id');
    }

    public function replyDrafts()
    {
        return $this->hasMany(OutreachReplyDraft::class, 'recipient_id');
    }

    /**
     * Extract a platform-specific opaque member ID (e.g. LinkedIn ACoAA... member URN)
     * from one or more URLs, URNs, or handle strings.
     */
    public static function extractPlatformMemberId(string $platform, ?string ...$sources): ?string
    {
        $normalizedPlatform = strtolower(trim($platform));
        if ($normalizedPlatform !== '' && $normalizedPlatform !== LinkedinCampaign::PLATFORM_LINKEDIN) {
            return null;
        }

        foreach ($sources as $raw) {
            if (! is_string($raw) || trim($raw) === '') {
                continue;
            }
            $decoded = rawurldecode(trim($raw));
            if (preg_match('/(?:fsd_profile:|member:|recipient=|\/in\/|^)(acoa[a-z0-9_-]{12,80})(?:[^a-z0-9_-]|$)/i', $decoded, $matches) === 1) {
                return strtolower($matches[1]);
            }
        }

        return null;
    }

    public static function isOpaqueLinkedinMemberId(?string $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        return preg_match('/^acoa[a-z0-9_-]{12,80}$/i', trim($value)) === 1;
    }

    /**
     * Normalize a profile URL or handle for any supported outreach platform.
     */
    public static function normalizeProfileUrl(string $platform, string $url): ?string
    {
        $platform = strtolower(trim($platform));

        if ($platform === '' || $platform === LinkedinCampaign::PLATFORM_LINKEDIN) {
            return self::normalizeLinkedinUrl($url);
        }

        $trimmed = trim($url);

        if ($trimmed === '') {
            return null;
        }

        return match ($platform) {
            LinkedinCampaign::PLATFORM_X, 'twitter' => self::normalizeSocialHandleOrUrl(
                $trimmed,
                ['x.com', 'twitter.com'],
                ['home', 'explore', 'search', 'settings', 'i', 'intent', 'share', 'hashtag', 'notifications', 'messages']
            ),
            LinkedinCampaign::PLATFORM_INSTAGRAM => self::normalizeSocialHandleOrUrl(
                $trimmed,
                ['instagram.com'],
                ['p', 'reel', 'reels', 'stories', 'explore', 'direct', 'accounts']
            ),
            LinkedinCampaign::PLATFORM_FACEBOOK => self::normalizeFacebookUrl($trimmed),
            LinkedinCampaign::PLATFORM_SKOOL => self::normalizeSocialHandleOrUrl(
                $trimmed,
                ['skool.com'],
                ['discovery', 'login', 'signup', 'settings', 'pricing', 'about']
            ),
            LinkedinCampaign::PLATFORM_EMAIL => self::normalizeEmailAddress($trimmed),
            default => null,
        };
    }

    public static function normalizeEmailAddress(string $input): ?string
    {
        $normalized = strtolower(trim($input));

        if ($normalized === '' || ! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $normalized;
    }

    protected static function isValidNormalizedHandle(string $handle): bool
    {
        if ($handle === '' || mb_strlen($handle, 'UTF-8') > 255) {
            return false;
        }

        // Reject scraped CSS/HTML fragments, whitespace, quotes, or control chars.
        return ! preg_match('/[\s{}\<\>"\'\\\\;`\x00-\x1F\x7F]/u', $handle);
    }

    /**
     * @param  array<int, string>  $allowedHosts
     * @param  array<int, string>  $reservedPaths
     */
    protected static function normalizeSocialHandleOrUrl(string $input, array $allowedHosts, array $reservedPaths): ?string
    {
        if (! str_contains($input, '/') && ! str_contains($input, '.com')) {
            $handle = strtolower(trim(rawurldecode(ltrim($input, '@'))));

            return (self::isValidNormalizedHandle($handle) && ! in_array($handle, $reservedPaths, true)) ? $handle : null;
        }

        $candidate = preg_match('#^https?://#i', $input) ? $input : 'https://'.ltrim($input, '/');
        $parsed = parse_url($candidate);

        if ($parsed === false || empty($parsed['host']) || empty($parsed['path'])) {
            return null;
        }

        $host = strtolower($parsed['host']);
        $hostMatched = false;
        foreach ($allowedHosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                $hostMatched = true;
                break;
            }
        }

        if (! $hostMatched) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', trim($parsed['path'], '/'))));
        if (empty($segments)) {
            return null;
        }

        $handle = strtolower(trim(rawurldecode(ltrim($segments[0], '@'))));

        if (! self::isValidNormalizedHandle($handle) || in_array($handle, $reservedPaths, true)) {
            return null;
        }

        return $handle;
    }

    protected static function normalizeFacebookUrl(string $input): ?string
    {
        if (! str_contains($input, '/') && ! str_contains($input, '.com') && ! str_contains($input, '.me')) {
            $handle = strtolower(trim(rawurldecode(ltrim($input, '@'))));

            return self::isValidNormalizedHandle($handle) ? $handle : null;
        }

        $candidate = preg_match('#^https?://#i', $input) ? $input : 'https://'.ltrim($input, '/');
        $parsed = parse_url($candidate);

        if ($parsed === false || empty($parsed['host'])) {
            return null;
        }

        $host = strtolower($parsed['host']);
        $allowedHosts = ['facebook.com', 'fb.com', 'fb.me'];
        $hostMatched = false;
        foreach ($allowedHosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                $hostMatched = true;
                break;
            }
        }

        if (! $hostMatched) {
            return null;
        }

        $path = trim((string) ($parsed['path'] ?? ''), '/');
        if ($path === '') {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $path)));
        $first = strtolower($segments[0] ?? '');

        if ($first === 'profile.php') {
            parse_str((string) ($parsed['query'] ?? ''), $queryParams);
            $profileId = trim((string) ($queryParams['id'] ?? ''));

            return ($profileId !== '' && self::isValidNormalizedHandle($profileId))
                ? 'id:'.strtolower($profileId)
                : null;
        }

        if ($first === 'people') {
            $profileId = trim((string) ($segments[2] ?? $segments[1] ?? ''));

            return ($profileId !== '' && ctype_digit($profileId) && self::isValidNormalizedHandle($profileId))
                ? 'id:'.strtolower($profileId)
                : null;
        }

        if ($first === 'groups' && strtolower((string) ($segments[2] ?? '')) === 'user') {
            $profileId = trim((string) ($segments[3] ?? ''));

            return ($profileId !== '' && ctype_digit($profileId) && self::isValidNormalizedHandle($profileId))
                ? 'id:'.strtolower($profileId)
                : null;
        }

        $reserved = [
            'sharer',
            'share',
            'watch',
            'groups',
            'events',
            'marketplace',
            'index.marketplace',
            'login',
            'pages',
            'reel',
            'reels',
            'photo',
            'before',
            'after',
            'messages',
            'friends',
            'notifications',
            'bookmarks',
            'settings',
            'recover',
            'reg',
            'checkpoint',
            'help',
            'stories',
            'privacy',
            'policies',
            'legal',
            'about',
            'dialog',
            'plugins',
            'ads',
            'business',
            'gaming',
            'hashtag',
            'app_id',
        ];
        $handle = strtolower(trim(rawurldecode(ltrim($first, '@'))));

        if (! self::isValidNormalizedHandle($handle) || str_ends_with($handle, '.php') || in_array($handle, $reserved, true)) {
            return null;
        }

        return $handle;
    }

    public function resolvedProfileUrl(): string
    {
        return (string) ($this->profile_url ?: $this->linkedin_url ?: '');
    }

    public function resolvedNormalizedHandle(): ?string
    {
        return $this->normalized_handle ?: $this->normalized_linkedin_slug;
    }

    /**
     * Strip query params, fragments, and trailing slashes to extract the canonical /in/<slug> identifier.
     */
    public static function normalizeLinkedinUrl(string $url): ?string
    {
        $url = trim($url);

        if ($url === '') {
            return null;
        }

        if (! preg_match('#^https?://#i', $url)) {
            $url = (str_starts_with($url, '/in/') || str_starts_with($url, '/sales/'))
                ? 'https://www.linkedin.com'.$url
                : 'https://'.$url;
        }

        $parsed = parse_url($url);

        if ($parsed === false || empty($parsed['host']) || empty($parsed['path'])) {
            return null;
        }

        $host = strtolower($parsed['host']);
        if ($host !== 'linkedin.com' && ! str_ends_with($host, '.linkedin.com')) {
            return null;
        }

        $path = trim($parsed['path'], '/');

        if (preg_match('#^in/([^/]+)#i', $path, $matches)) {
            $slug = strtolower(trim(rawurldecode($matches[1])));
        } elseif (preg_match('#^sales/(?:lead|people)/([^/,]+)#i', $path, $matches)) {
            $slug = strtolower(trim(rawurldecode($matches[1])));
        } else {
            return null;
        }

        if (! self::isValidNormalizedHandle($slug) || in_array($slug, ['before', 'after'], true)) {
            return null;
        }

        return $slug;
    }

    public function scopeDueForAction(Builder $query, ?CarbonInterface $now = null): Builder
    {
        $at = $now ?? now();

        return $query
            ->whereIn('status', self::ACTIONABLE_STATUSES)
            ->whereNull('replied_at')
            ->whereNull('completed_at')
            ->where(function (Builder $q) use ($at) {
                $q->whereNull('next_action_at')
                    ->orWhere('next_action_at', '<=', $at);
            })
            ->where(function (Builder $q) use ($at) {
                $q->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<=', $at);
            });
    }

    public function scopeExpiredLeases(Builder $query, ?CarbonInterface $now = null): Builder
    {
        $at = $now ?? now();

        return $query
            ->where('status', self::STATUS_LEASED)
            ->whereNotNull('lease_expires_at')
            ->where('lease_expires_at', '<=', $at);
    }

    public function scopeActiveInSequence(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }
}
