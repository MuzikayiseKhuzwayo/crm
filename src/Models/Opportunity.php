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

    public const STATUS_SAVED = 'saved';

    public const STATUS_PROMOTED = 'promoted';

    public const STATUS_ACTED = 'acted';

    public const STATUS_DISMISSED = 'dismissed';

    protected $guarded = ['id'];

    protected $casts = [
        'cost_micro_usd' => 'integer',
        'intent_score' => 'integer',
        'acted_at' => 'datetime',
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

    public static function hashFor(string $url, ?int $teamId = null): string
    {
        return hash('sha256', ($teamId ?? 'global').'|'.strtolower(trim($url)));
    }
}
