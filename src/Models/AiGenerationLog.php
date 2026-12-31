<?php

namespace VentureDrake\LaravelCrm\Models;

use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Traits\BelongsToTeams;

class AiGenerationLog extends Model
{
    use BelongsToTeams;

    public const SURFACE_OPPORTUNITY_COMMENT = 'opportunity_comment';

    public const SURFACE_OPPORTUNITY_DM = 'opportunity_dm';

    public const SURFACE_INLINE_COPILOT = 'inline_copilot';

    public const SURFACE_CAMPAIGN_COMMENT = 'campaign_comment';

    public const SURFACE_INBOUND_REPLY = 'inbound_reply';

    public const OUTCOME_PENDING = 'pending';

    public const OUTCOME_SENT_UNEDITED = 'sent_unedited';

    public const OUTCOME_SENT_EDITED = 'sent_edited';

    public const OUTCOME_COPIED_UNVERIFIED = 'copied_unverified';

    public const OUTCOME_REGENERATED = 'regenerated';

    public const OUTCOME_DISCARDED = 'discarded';

    protected $guarded = ['id'];

    protected $casts = [
        'exemplar_ids_json' => 'array',
        'options_json' => 'array',
        'selected_option_index' => 'integer',
        'edit_distance' => 'float',
        'acted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            if (empty($log->external_id)) {
                $log->external_id = (string) Str::uuid();
            }
        });
    }

    public static function computeNormalizedEditDistance(string $original, string $final): float
    {
        $a = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $original)), 'UTF-8');
        $b = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $final)), 'UTF-8');

        if ($a === $b) {
            return 0.0;
        }
        if ($a === '' || $b === '') {
            return 1.0;
        }

        // Token-level symmetric difference avoids PHP levenshtein 255-byte limit.
        $tokensA = preg_split('/\s+/', $a) ?: [];
        $tokensB = preg_split('/\s+/', $b) ?: [];
        $common = count(array_intersect_assoc($tokensA, $tokensB));
        $bagCommon = 0;
        $countsA = array_count_values($tokensA);
        $countsB = array_count_values($tokensB);
        foreach ($countsA as $tok => $cnt) {
            if (isset($countsB[$tok])) {
                $bagCommon += min($cnt, $countsB[$tok]);
            }
        }
        $maxLen = max(count($tokensA), count($tokensB));
        if ($maxLen === 0) {
            return 0.0;
        }

        $score = 1.0 - (($bagCommon * 0.7 + $common * 0.3) / $maxLen);

        return round(max(0.0, min(1.0, $score)), 4);
    }

    public function getTable()
    {
        return config('laravel-crm.db_table_prefix', 'crm_').'ai_generation_logs';
    }
}
