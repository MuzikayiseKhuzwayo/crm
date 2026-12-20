<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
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

    public const STATUS_DISMISSED = 'dismissed';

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
        'author_touchpoint_count' => 'integer',
        'draft_history_json' => 'array',
        'attempted_at' => 'datetime',
        'acted_at' => 'datetime',
        'verified_at' => 'datetime',
        'auto_promoted_at' => 'datetime',
        'discovered_at' => 'datetime',
    ];

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix', 'crm_').'opportunities';
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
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

    public static function hashFor(string $url, ?int $teamId = null): string
    {
        return hash('sha256', ($teamId ?? 'global').'|'.strtolower(trim($url)));
    }
}
