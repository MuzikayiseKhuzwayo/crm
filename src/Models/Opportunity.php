<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class Opportunity extends Model
{
    use BelongsToTeams;
    use SoftDeletes;

    public const TYPE_COMMENT_POST = 'comment_post';

    public const TYPE_HIGH_INTENT_DM = 'high_intent_dm';

    public const STATUS_NEW = 'new';

    public const STATUS_ATTEMPTED = 'attempted';

    public const STATUS_PENDING_ACCESS = 'pending_access';

    public const STATUS_SAVED = 'saved';

    public const STATUS_PROMOTED = 'promoted';

    public const STATUS_ACTED = 'acted';

    public const STATUS_DEAD = 'dead';

    public const STATUS_DISMISSED = 'dismissed';

    public const DEAD_REASON_MANUAL = 'manual_dead';

    public const DEAD_REASON_LOCKED = 'thread_locked';

    public const DEAD_REASON_ARCHIVED = 'thread_archived';

    public const DEAD_REASON_REMOVED = 'thread_removed';

    public const DEAD_REASON_ZERO_ACTIVITY = 'zero_activity_decay';

    public const DEAD_REASON_STALE_NO_ACTIVITY = 'stale_no_activity';

    /** @var array<string, string> */
    public const DEAD_REASONS = [
        self::DEAD_REASON_MANUAL => 'Flagged Dead',
        self::DEAD_REASON_LOCKED => 'Thread Locked',
        self::DEAD_REASON_ARCHIVED => 'Thread Archived',
        self::DEAD_REASON_REMOVED => 'Post Removed',
        self::DEAD_REASON_ZERO_ACTIVITY => 'Zero Activity Decay',
        self::DEAD_REASON_STALE_NO_ACTIVITY => 'Stale · No Recent Activity',
    ];

    public const REASON_GROUP_JOIN_PENDING = 'group_join_pending';

    public const REASON_CONNECTION_REQUIRED = 'connection_required';

    public const REASON_RATE_LIMITED = 'rate_limited';

    public const REASON_ACCESS_OTHER = 'access_other';

    public const REASON_COMMENTS_LOCKED = 'comments_locked';

    public const REASON_POST_UNAVAILABLE = 'post_unavailable';

    public const REASON_NOT_RELEVANT = 'not_relevant';

    public const REASON_AUTO_PROMOTED_LEAD = 'auto_promoted_lead';

    public const REASON_AUTO_PROMOTED_CONVERSATION = 'auto_promoted_conversation';

    /** @var array<string, string> */
    public const PENDING_ACCESS_REASONS = [
        self::REASON_GROUP_JOIN_PENDING => 'Group Join Pending',
        self::REASON_CONNECTION_REQUIRED => 'Connection Required',
        self::REASON_RATE_LIMITED => 'Rate Limited',
        self::REASON_ACCESS_OTHER => 'Other Access Gate',
    ];

    /** @var array<string, string> */
    public const DISMISS_REASONS = [
        self::REASON_COMMENTS_LOCKED => 'Comments Locked',
        self::REASON_POST_UNAVAILABLE => 'Post Unavailable',
        self::REASON_NOT_RELEVANT => 'Not Relevant',
    ];

    public const RELATIONSHIP_COLD = 'cold';

    public const RELATIONSHIP_WARMING = 'warming';

    public const RELATIONSHIP_ENGAGED = 'engaged';

    public const RELATIONSHIP_LEAD = 'lead';

    protected $guarded = ['id'];

    protected $casts = [
        'cost_micro_usd' => 'integer',
        'intent_score' => 'integer',
        'base_intent_score' => 'integer',
        'offer_fit_score' => 'integer',
        'author_touchpoint_count' => 'integer',
        'draft_history_json' => 'array',
        'metadata' => 'array',
        'author_enrichment_json' => 'array',
        'author_enriched_at' => 'datetime',
        'cross_channel_enrolled_at' => 'datetime',
        'attempted_at' => 'datetime',
        'acted_at' => 'datetime',
        'verified_at' => 'datetime',
        'auto_promoted_at' => 'datetime',
        'discovered_at' => 'datetime',
        'posted_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'comment_count' => 'integer',
        'engagement_score' => 'integer',
        'dead_flagged_at' => 'datetime',
        'comment_removed_at' => 'datetime',
        'comment_reply_count' => 'integer',
        'last_reply_at' => 'datetime',
        'dm_sent_at' => 'datetime',
        'reply_checked_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix', 'crm_').'opportunities';
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function opportunitySearch(): BelongsTo
    {
        return $this->belongsTo(OpportunitySearch::class, 'opportunity_search_id');
    }

    public function stageReasonLabel(): ?string
    {
        if (! $this->stage_reason) {
            return null;
        }

        return match ($this->stage_reason) {
            self::REASON_GROUP_JOIN_PENDING => 'Group Join Pending',
            self::REASON_CONNECTION_REQUIRED => 'Connection Required',
            self::REASON_RATE_LIMITED => 'Rate Limited',
            self::REASON_ACCESS_OTHER => 'Access Blocked',
            self::REASON_COMMENTS_LOCKED => 'Comments Locked',
            self::REASON_POST_UNAVAILABLE => 'Post Unavailable',
            self::REASON_NOT_RELEVANT => 'Not Relevant',
            self::REASON_AUTO_PROMOTED_LEAD => 'Auto-Promoted · Existing Lead',
            self::REASON_AUTO_PROMOTED_CONVERSATION => 'Auto-Promoted · Active Conversation',
            default => ucwords(str_replace('_', ' ', (string) $this->stage_reason)),
        };
    }

    public function deadReasonLabel(): ?string
    {
        if (! $this->dead_reason) {
            return null;
        }

        return self::DEAD_REASONS[$this->dead_reason]
            ?? ucwords(str_replace('_', ' ', (string) $this->dead_reason));
    }

    public function effectivePostedAt(): ?Carbon
    {
        return $this->posted_at ?? $this->discovered_at;
    }

    public static function extractSubredditFromUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        if (preg_match('#reddit\.com/r/([a-zA-Z0-9_]+)#i', $url, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    public function resolvedSubreddit(): ?string
    {
        $stored = trim((string) ($this->subreddit ?? ''));
        if ($stored !== '') {
            return preg_replace('#^/?r/#i', '', $stored) ?: $stored;
        }

        return self::extractSubredditFromUrl($this->source_url);
    }

    public function vitalityState(): string
    {
        if ($this->status === self::STATUS_DEAD || $this->dead_flagged_at !== null) {
            return 'dead';
        }

        $postedAt = $this->effectivePostedAt();
        if (! $postedAt) {
            return 'active';
        }

        $ageHours = $postedAt->diffInHours(now());
        $lastActHours = $this->last_activity_at ? $this->last_activity_at->diffInHours(now()) : $ageHours;

        if ($ageHours >= 72 && (($this->comment_count !== null && $this->comment_count <= 2) || $lastActHours >= 48)) {
            return 'cooling';
        }

        return 'active';
    }

    public static function hashFor(string $url, ?int $teamId = null): string
    {
        return hash('sha256', ($teamId ?? 'global').'|'.strtolower(trim($url)));
    }
}
