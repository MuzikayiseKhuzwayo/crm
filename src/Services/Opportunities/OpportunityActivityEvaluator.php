<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use Illuminate\Support\Carbon;
use VentureDrake\LaravelCrm\Models\Opportunity;

class OpportunityActivityEvaluator
{
    /**
     * Deterministically classify thread vitality from age, comment volume, and lock/archive signals.
     *
     * @param  array{locked?: bool, archived?: bool, removed?: bool}  $flags
     * @return array{vitality: string, should_flag_dead: bool, dead_reason: ?string}
     */
    public function evaluateSignals(
        ?Carbon $postedAt,
        ?Carbon $lastActivityAt,
        ?int $commentCount,
        string $status,
        int $commentReplyCount = 0,
        array $flags = []
    ): array {
        if ($status === Opportunity::STATUS_PROMOTED || $commentReplyCount > 0) {
            return ['vitality' => 'active', 'should_flag_dead' => false, 'dead_reason' => null];
        }

        if (! empty($flags['removed'])) {
            return ['vitality' => 'dead', 'should_flag_dead' => true, 'dead_reason' => Opportunity::DEAD_REASON_REMOVED];
        }

        if (! empty($flags['archived'])) {
            return ['vitality' => 'dead', 'should_flag_dead' => true, 'dead_reason' => Opportunity::DEAD_REASON_ARCHIVED];
        }

        if (! empty($flags['locked'])) {
            return ['vitality' => 'dead', 'should_flag_dead' => true, 'dead_reason' => Opportunity::DEAD_REASON_LOCKED];
        }

        if ($postedAt === null) {
            return ['vitality' => 'active', 'should_flag_dead' => false, 'dead_reason' => null];
        }

        $now = now();
        $ageHours = $postedAt->diffInHours($now, false);
        if ($ageHours < 0) {
            $ageHours = 0;
        }

        $effectiveLastActivity = $lastActivityAt ?? $postedAt;
        $inactiveHours = max(0, $effectiveLastActivity->diffInHours($now, false));

        if ($ageHours >= 120 && $commentCount === 0) {
            return [
                'vitality' => 'dead',
                'should_flag_dead' => true,
                'dead_reason' => Opportunity::DEAD_REASON_ZERO_ACTIVITY,
            ];
        }

        if ($ageHours >= 168 && $status === Opportunity::STATUS_NEW && ($inactiveHours >= 72 || ($commentCount !== null && $commentCount <= 1))) {
            return [
                'vitality' => 'dead',
                'should_flag_dead' => true,
                'dead_reason' => Opportunity::DEAD_REASON_STALE_NO_ACTIVITY,
            ];
        }

        if ($ageHours >= 72 && (($commentCount !== null && $commentCount <= 2) || $inactiveHours >= 48)) {
            return ['vitality' => 'cooling', 'should_flag_dead' => false, 'dead_reason' => null];
        }

        return ['vitality' => 'active', 'should_flag_dead' => false, 'dead_reason' => null];
    }

    /**
     * Evaluate an Opportunity and optionally flag it as dead when activity has decayed.
     *
     * @param  array{locked?: bool, archived?: bool, removed?: bool}  $flags
     * @return array{vitality: string, should_flag_dead: bool, dead_reason: ?string, flagged: bool}
     */
    public function evaluateOpportunity(Opportunity $opportunity, array $flags = [], bool $persist = true): array
    {
        if ($opportunity->status === Opportunity::STATUS_DEAD) {
            return [
                'vitality' => 'dead',
                'should_flag_dead' => false,
                'dead_reason' => $opportunity->dead_reason,
                'flagged' => false,
            ];
        }

        $result = $this->evaluateSignals(
            $opportunity->effectivePostedAt(),
            $opportunity->last_activity_at,
            $opportunity->comment_count,
            (string) $opportunity->status,
            (int) $opportunity->comment_reply_count,
            $flags
        );

        $flagged = false;
        if ($result['should_flag_dead'] && $persist) {
            $opportunity->update([
                'status' => Opportunity::STATUS_DEAD,
                'dead_flagged_at' => now(),
                'dead_reason' => $result['dead_reason'],
            ]);
            $flagged = true;
        }

        return [
            ...$result,
            'flagged' => $flagged,
        ];
    }
}
