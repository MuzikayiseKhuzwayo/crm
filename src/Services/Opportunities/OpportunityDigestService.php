<?php

namespace VentureDrake\LaravelCrm\Services\Opportunities;

use App\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Mail\MorningOpportunityDigestMail;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;
use VentureDrake\LaravelCrm\Services\DigestRecipientResolver;

class OpportunityDigestService
{
    public const DIGEST_TYPE = 'opportunities';

    public function __construct(
        protected DigestRecipientResolver $recipientResolver
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('laravel-crm.digests.opportunities_enabled', true);
    }

    /**
     * Dispatch morning opportunity digests to each eligible user whose local time
     * is in the morning send window and whose workspace has actionable opportunities.
     *
     * @return array{sent: int, skipped: int, opportunities_featured: int}
     */
    public function dispatchDueDigests(?Carbon $now = null, ?int $onlyTeamId = null, ?int $onlyUserId = null, bool $force = false): array
    {
        $stats = ['sent' => 0, 'skipped' => 0, 'opportunities_featured' => 0];

        if (! $this->isEnabled() && ! $force) {
            return $stats;
        }

        if (! Schema::hasTable((new Opportunity)->getTable())) {
            return $stats;
        }

        $nowUtc = ($now ?? Carbon::now('UTC'))->copy()->utc();
        $targetHour = max(0, min(23, (int) config('laravel-crm.digests.opportunities_send_hour', 8)));
        $windowHours = max(1, min(12, (int) config('laravel-crm.digests.opportunities_window_hours', 4)));
        $maxItems = max(1, min(50, (int) config('laravel-crm.digests.opportunities_max_items', 10)));
        $minIntent = max(0, min(100, (int) config('laravel-crm.digests.opportunities_min_intent', 55)));

        $teamIdsQuery = Opportunity::withoutGlobalScopes()
            ->whereIn('status', [Opportunity::STATUS_NEW, Opportunity::STATUS_SAVED])
            ->where('intent_score', '>=', $minIntent)
            ->select('team_id')
            ->distinct();

        if ($onlyTeamId !== null) {
            $teamIdsQuery->where('team_id', $onlyTeamId);
        }

        $teamIds = $teamIdsQuery->pluck('team_id');

        if ($teamIds->isEmpty()) {
            return $stats;
        }

        foreach ($teamIds as $teamId) {
            $normalizedTeamId = $teamId !== null ? (int) $teamId : null;

            $allOpportunities = Opportunity::withoutGlobalScopes()
                ->whereIn('status', [Opportunity::STATUS_NEW, Opportunity::STATUS_SAVED])
                ->where('intent_score', '>=', $minIntent)
                ->when(
                    $normalizedTeamId !== null,
                    fn ($q) => $q->where('team_id', $normalizedTeamId),
                    fn ($q) => $q->whereNull('team_id')
                )
                ->orderByDesc('intent_score')
                ->orderByDesc('discovered_at')
                ->orderByDesc('id')
                ->get();

            if ($allOpportunities->isEmpty()) {
                continue;
            }

            $recipients = $this->resolveRecipientsForTeam($normalizedTeamId, $allOpportunities, $onlyUserId);

            if ($recipients->isEmpty()) {
                continue;
            }

            $featured = $allOpportunities->take($maxItems)->values();
            $highIntentCount = $allOpportunities->where('intent_score', '>=', 80)->count();
            $fresh24hCount = $allOpportunities->filter(
                fn (Opportunity $opp) => $opp->discovered_at && $opp->discovered_at->gte($nowUtc->copy()->subDay())
            )->count();

            $platformBreakdown = $allOpportunities
                ->groupBy(fn (Opportunity $opp) => strtolower((string) ($opp->platform ?: 'other')))
                ->map(fn (Collection $group) => $group->count())
                ->sortDesc()
                ->toArray();

            $brandKit = $this->recipientResolver->resolveBrandKit($normalizedTeamId);

            foreach ($recipients as $user) {
                if (empty($user->email)) {
                    $stats['skipped']++;

                    continue;
                }

                $timezone = $this->recipientResolver->resolveTimezone($user, $normalizedTeamId);

                if (! $this->recipientResolver->isDueInLocalWindow(
                    $nowUtc,
                    $timezone,
                    $targetHour,
                    $windowHours,
                    self::DIGEST_TYPE,
                    (int) $user->id,
                    $normalizedTeamId,
                    $force
                )) {
                    $stats['skipped']++;

                    continue;
                }

                $localNow = $nowUtc->copy()->setTimezone($timezone);

                Mail::to($user->email)->send(new MorningOpportunityDigestMail(
                    recipient: $user,
                    opportunities: $featured,
                    totalCount: $allOpportunities->count(),
                    highIntentCount: $highIntentCount,
                    fresh24hCount: $fresh24hCount,
                    platformBreakdown: $platformBreakdown,
                    timezone: $timezone,
                    localDateLabel: $localNow->format('D, M j, Y'),
                    brandKit: $brandKit
                ));

                $this->recipientResolver->markSentOnLocalDate(
                    self::DIGEST_TYPE,
                    (int) $user->id,
                    $localNow->format('Y-m-d'),
                    $normalizedTeamId
                );

                $stats['sent']++;
                $stats['opportunities_featured'] += $featured->count();
            }
        }

        return $stats;
    }

    /**
     * Resolve deduplicated CRM user recipients for a given workspace team.
     *
     * @param  Collection<int, Opportunity>  $opportunities
     * @return Collection<int, object>
     */
    protected function resolveRecipientsForTeam(?int $teamId, Collection $opportunities, ?int $onlyUserId = null): Collection
    {
        $userModel = config('auth.providers.users.model', User::class);
        $userIds = collect();

        if ($teamId !== null) {
            if (Schema::hasTable('team_user')) {
                $userIds = $userIds->merge(
                    DB::table('team_user')->where('team_id', $teamId)->pluck('user_id')
                );
            }

            if (Schema::hasTable('users') && Schema::hasColumn('users', 'current_team_id')) {
                $userIds = $userIds->merge(
                    $userModel::query()->where('current_team_id', $teamId)->pluck('id')
                );
            }

            if (Schema::hasTable((new WorkspaceProfile)->getTable())) {
                $profileUserId = WorkspaceProfile::withoutGlobalScopes()
                    ->where('team_id', $teamId)
                    ->value('user_id');

                if ($profileUserId) {
                    $userIds->push($profileUserId);
                }
            }
        }

        $userIds = $userIds->merge(
            $opportunities->pluck('user_id')->filter()
        )->filter()->unique()->values();

        if ($userIds->isEmpty() && $teamId === null) {
            $query = $userModel::query()->whereNotNull('email');
            if (Schema::hasColumn((new $userModel)->getTable(), 'crm_access')) {
                $query->where('crm_access', 1);
            }
            $userIds = $query->pluck('id');
        }

        if ($onlyUserId !== null) {
            $userIds = $userIds->filter(fn ($id) => (int) $id === $onlyUserId)->values();
        }

        if ($userIds->isEmpty()) {
            return collect();
        }

        return $userModel::query()
            ->whereIn('id', $userIds)
            ->whereNotNull('email')
            ->get();
    }
}
