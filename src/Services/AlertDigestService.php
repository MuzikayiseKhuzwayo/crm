<?php

namespace VentureDrake\LaravelCrm\Services;

use App\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Mail\DailyAlertDigestMail;
use VentureDrake\LaravelCrm\Models\AlertDigestItem;

class AlertDigestService
{
    public const DIGEST_TYPE = 'alerts';

    public function __construct(
        protected DigestRecipientResolver $recipientResolver
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('laravel-crm.digests.alerts_enabled', true);
    }

    public function shouldAggregateReminders(): bool
    {
        return $this->isEnabled() && (bool) config('laravel-crm.digests.aggregate_reminders', true);
    }

    public function shouldAggregateMonitors(): bool
    {
        return $this->isEnabled() && (bool) config('laravel-crm.digests.aggregate_monitors', true);
    }

    /**
     * Queue an alert for the recipient's next daily digest.
     * Identical undigested alerts (matching user_id + dedupe_key) are collapsed into
     * a single row with an incremented occurrence counter.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordAlert(
        int $userId,
        string $category,
        string $severity,
        string $title,
        ?string $summary = null,
        ?string $actionUrl = null,
        ?string $actionLabel = null,
        ?int $teamId = null,
        ?string $dedupeKey = null,
        array $metadata = [],
        ?Carbon $occurredAt = null
    ): ?AlertDigestItem {
        if (! Schema::hasTable((new AlertDigestItem)->getTable())) {
            return null;
        }

        $timestamp = $occurredAt ?? Carbon::now('UTC');

        if ($dedupeKey !== null && $dedupeKey !== '') {
            $existing = AlertDigestItem::withoutGlobalScopes()
                ->where('user_id', $userId)
                ->where('dedupe_key', $dedupeKey)
                ->whereNull('digested_at')
                ->first();

            if ($existing) {
                $existing->occurrences = (int) $existing->occurrences + 1;
                $existing->severity = $severity;
                $existing->title = mb_substr($title, 0, 255);
                if ($summary !== null) {
                    $existing->summary = $summary;
                }
                if ($actionUrl !== null) {
                    $existing->action_url = mb_substr($actionUrl, 0, 1000);
                }
                if ($actionLabel !== null) {
                    $existing->action_label = mb_substr($actionLabel, 0, 120);
                }
                $existing->metadata_json = array_merge($existing->metadata_json ?? [], $metadata);
                $existing->occurred_at = $timestamp;
                $existing->save();

                return $existing;
            }
        }

        return AlertDigestItem::withoutGlobalScopes()->create([
            'team_id' => $teamId,
            'user_id' => $userId,
            'category' => mb_substr($category, 0, 32),
            'severity' => mb_substr($severity, 0, 16),
            'title' => mb_substr($title, 0, 255),
            'summary' => $summary,
            'action_url' => $actionUrl !== null ? mb_substr($actionUrl, 0, 1000) : null,
            'action_label' => $actionLabel !== null ? mb_substr($actionLabel, 0, 120) : null,
            'dedupe_key' => $dedupeKey !== null ? mb_substr($dedupeKey, 0, 191) : null,
            'occurrences' => 1,
            'metadata_json' => $metadata !== [] ? $metadata : null,
            'occurred_at' => $timestamp,
        ]);
    }

    /**
     * Dispatch daily aggregated alert digests for all users whose local time
     * is inside the send window and who have pending undigested alerts.
     *
     * @return array{sent: int, skipped: int, alerts_digested: int}
     */
    public function dispatchDueDigests(?Carbon $now = null, ?int $onlyUserId = null, bool $force = false): array
    {
        $stats = ['sent' => 0, 'skipped' => 0, 'alerts_digested' => 0];

        if (! $this->isEnabled() && ! $force) {
            return $stats;
        }

        if (! Schema::hasTable((new AlertDigestItem)->getTable())) {
            return $stats;
        }

        $nowUtc = ($now ?? Carbon::now('UTC'))->copy()->utc();
        $targetHour = max(0, min(23, (int) config('laravel-crm.digests.alerts_send_hour', 8)));
        $windowHours = max(1, min(24, (int) config('laravel-crm.digests.alerts_window_hours', 6)));
        $maxItems = max(1, min(200, (int) config('laravel-crm.digests.alerts_max_items', 50)));

        $userIdsQuery = AlertDigestItem::withoutGlobalScopes()
            ->whereNull('digested_at')
            ->select('user_id')
            ->distinct();

        if ($onlyUserId !== null) {
            $userIdsQuery->where('user_id', $onlyUserId);
        }

        $userIds = $userIdsQuery->pluck('user_id');

        if ($userIds->isEmpty()) {
            return $stats;
        }

        $userModel = config('auth.providers.users.model', User::class);

        foreach ($userIds as $userId) {
            $user = $userModel::find($userId);

            if (! $user || empty($user->email)) {
                $stats['skipped']++;

                continue;
            }

            $pending = AlertDigestItem::withoutGlobalScopes()
                ->where('user_id', $userId)
                ->whereNull('digested_at')
                ->orderByDesc('occurred_at')
                ->get();

            if ($pending->isEmpty()) {
                continue;
            }

            $primaryTeamId = $pending->pluck('team_id')->filter()->first()
                ?? ($user->current_team_id ?? null);

            $timezone = $this->recipientResolver->resolveTimezone($user, $primaryTeamId);

            if (! $this->recipientResolver->isDueInLocalWindow(
                $nowUtc,
                $timezone,
                $targetHour,
                $windowHours,
                self::DIGEST_TYPE,
                (int) $userId,
                null,
                $force
            )) {
                $stats['skipped']++;

                continue;
            }

            $sorted = $pending->sort(function (AlertDigestItem $a, AlertDigestItem $b) {
                $weightCmp = $a->severityWeight() <=> $b->severityWeight();
                if ($weightCmp !== 0) {
                    return $weightCmp;
                }

                return ($b->occurred_at?->getTimestamp() ?? 0) <=> ($a->occurred_at?->getTimestamp() ?? 0);
            })->values();

            $visibleItems = $sorted->take($maxItems);
            $overflowCount = max(0, $sorted->count() - $visibleItems->count());
            $localNow = $nowUtc->copy()->setTimezone($timezone);
            $brandKit = $this->recipientResolver->resolveBrandKit($primaryTeamId);

            Mail::to($user->email)->send(new DailyAlertDigestMail(
                recipient: $user,
                items: $visibleItems,
                totalAlertCount: $sorted->count(),
                overflowCount: $overflowCount,
                timezone: $timezone,
                localDateLabel: $localNow->format('D, M j, Y'),
                brandKit: $brandKit
            ));

            AlertDigestItem::withoutGlobalScopes()
                ->whereIn('id', $pending->pluck('id'))
                ->update(['digested_at' => $nowUtc]);

            $this->recipientResolver->markSentOnLocalDate(
                self::DIGEST_TYPE,
                (int) $userId,
                $localNow->format('Y-m-d'),
                null
            );

            $stats['sent']++;
            $stats['alerts_digested'] += $pending->count();
        }

        return $stats;
    }

    /**
     * Group alert items into human-readable sections ordered by urgency.
     *
     * @param  Collection<int, AlertDigestItem>  $items
     * @return array<string, Collection<int, AlertDigestItem>>
     */
    public static function groupItemsForDisplay(Collection $items): array
    {
        $groups = [
            'Critical & Monitoring' => $items->filter(fn (AlertDigestItem $i) => $i->category === AlertDigestItem::CATEGORY_MONITOR || $i->severity === AlertDigestItem::SEVERITY_CRITICAL)->values(),
            'Tasks & Schedule' => $items->filter(fn (AlertDigestItem $i) => in_array($i->category, [
                AlertDigestItem::CATEGORY_TASK,
                AlertDigestItem::CATEGORY_CALL,
                AlertDigestItem::CATEGORY_MEETING,
                AlertDigestItem::CATEGORY_LUNCH,
            ], true) && $i->severity !== AlertDigestItem::SEVERITY_CRITICAL)->values(),
            'Other Alerts' => $items->filter(fn (AlertDigestItem $i) => ! in_array($i->category, [
                AlertDigestItem::CATEGORY_MONITOR,
                AlertDigestItem::CATEGORY_TASK,
                AlertDigestItem::CATEGORY_CALL,
                AlertDigestItem::CATEGORY_MEETING,
                AlertDigestItem::CATEGORY_LUNCH,
            ], true) && $i->severity !== AlertDigestItem::SEVERITY_CRITICAL)->values(),
        ];

        return array_filter($groups, fn (Collection $group) => $group->isNotEmpty());
    }
}
