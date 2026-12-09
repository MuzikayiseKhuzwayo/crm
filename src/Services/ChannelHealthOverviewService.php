<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Collection;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;

class ChannelHealthOverviewService
{
    /**
     * Return a unified list of channel health snapshots across Email domains and Social accounts,
     * sorted worst-score-first so operators immediately see channels that need attention.
     *
     * @return list<array<string, mixed>>
     */
    public function snapshots(?Collection $emailHealths = null, ?Collection $socialHealths = null): array
    {
        $emails = $emailHealths ?? EmailDomainHealth::query()->orderBy('domain')->get();
        $socials = $socialHealths ?? SocialAccountHealth::query()->orderBy('platform')->orderBy('account_key')->get();

        $items = [];

        foreach ($emails as $email) {
            $items[] = [
                'type' => 'email',
                'id' => $email->id,
                'channel' => 'email',
                'subject_key' => $email->domain,
                'score' => (int) $email->score,
                'status' => $email->status,
                'mode' => 'enforced',
                'probation_active' => false,
                'recommendations' => $email->recommendations(),
                'checked_at' => $email->checked_at?->toIso8601String(),
            ];
        }

        foreach ($socials as $social) {
            $items[] = [
                'type' => 'social',
                'id' => $social->id,
                'channel' => $social->platform,
                'subject_key' => $social->account_key,
                'score' => (int) $social->score,
                'status' => $social->status,
                'mode' => $social->mode ?: SocialAccountHealth::MODE_ADVISORY,
                'probation_active' => $social->isProbationActive(),
                'pacing_policy' => $social->pacingPolicy(),
                'recommendations' => $social->recommendations(),
                'checked_at' => $social->checked_at?->toIso8601String(),
            ];
        }

        usort($items, static fn (array $a, array $b): int => $a['score'] <=> $b['score']);

        return $items;
    }

    /**
     * @return array{total: int, healthy: int, warning: int, critical: int, probation: int}
     */
    public function summary(?Collection $emailHealths = null, ?Collection $socialHealths = null): array
    {
        $snapshots = $this->snapshots($emailHealths, $socialHealths);

        $summary = [
            'total' => count($snapshots),
            'healthy' => 0,
            'warning' => 0,
            'critical' => 0,
            'probation' => 0,
        ];

        foreach ($snapshots as $item) {
            if ($item['status'] === 'healthy') {
                $summary['healthy']++;
            } elseif ($item['status'] === 'warning') {
                $summary['warning']++;
            } else {
                $summary['critical']++;
            }
            if (! empty($item['probation_active'])) {
                $summary['probation']++;
            }
        }

        return $summary;
    }
}
