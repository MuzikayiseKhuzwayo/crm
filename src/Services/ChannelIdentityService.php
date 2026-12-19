<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\OutreachBrandVoice;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class ChannelIdentityService
{
    /**
     * Auto-discover identities from BrandVoices, SocialAccountHealths, EmailAccounts, and
     * EmailDomainHealths, link unattached channel records, and recompute composite reputation scores.
     *
     * @return Collection<int, ChannelIdentity>
     */
    public function syncAndScoreAll(?int $teamId = null): Collection
    {
        if ($teamId === null) {
            $teamIds = $this->discoverActiveTeamIds();
            $all = collect();

            foreach ($teamIds as $discoveredTeamId) {
                $all = $all->merge($this->syncAndScoreForTeam($discoveredTeamId));
            }

            return $all;
        }

        return $this->syncAndScoreForTeam($teamId);
    }

    /**
     * @return Collection<int, ChannelIdentity>
     */
    protected function syncAndScoreForTeam(?int $teamId): Collection
    {
        $this->ensureIdentitiesAndBackfillLinks($teamId);

        $identities = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->orderBy('name')
            ->get();

        foreach ($identities as $identity) {
            $this->recomputeScore($identity);
        }

        return $identities->fresh();
    }

    /**
     * @return list<int|null>
     */
    protected function discoverActiveTeamIds(): array
    {
        $ids = collect()
            ->merge(OutreachBrandVoice::withoutGlobalScope(BelongsToTeamsScope::class)->distinct()->pluck('team_id'))
            ->merge(SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)->distinct()->pluck('team_id'))
            ->merge(EmailDomainHealth::withoutGlobalScope(BelongsToTeamsScope::class)->distinct()->pluck('team_id'))
            ->merge(EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)->distinct()->pluck('team_id'))
            ->merge(ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)->distinct()->pluck('team_id'))
            ->map(fn ($id) => $id !== null ? (int) $id : null)
            ->unique(fn ($id) => $id === null ? '__null__' : (string) $id)
            ->values()
            ->all();

        return $ids !== [] ? $ids : [null];
    }

    public function ensureIdentitiesAndBackfillLinks(?int $teamId = null): void
    {
        $voices = OutreachBrandVoice::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->get();

        foreach ($voices as $voice) {
            $slug = ChannelIdentity::normalizeSlug((string) ($voice->brand_key ?: $voice->name ?: 'default'));
            $identity = $this->findOrCreateBySlug($slug, $voice->name ?: Str::headline($slug), $teamId);
            if ($identity->brand_voice_id === null) {
                $identity->update(['brand_voice_id' => $voice->id]);
            }
        }

        $socials = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->whereNull('channel_identity_id')
            ->get();

        foreach ($socials as $social) {
            $slug = ChannelIdentity::normalizeSlug((string) ($social->account_key ?: 'default'));
            $identity = $this->findOrCreateBySlug($slug, Str::headline($slug), $teamId);
            $social->update(['channel_identity_id' => $identity->id]);
        }

        $domains = EmailDomainHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->whereNull('channel_identity_id')
            ->get();

        foreach ($domains as $domain) {
            $slug = $this->inferSlugFromDomain((string) $domain->domain, $teamId);
            $identity = $this->findOrCreateBySlug($slug, Str::headline($slug), $teamId);
            $domain->update(['channel_identity_id' => $identity->id]);
        }

        $accounts = EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->whereNull('channel_identity_id')
            ->get();

        foreach ($accounts as $account) {
            $domain = '';
            if (str_contains((string) $account->from_email, '@')) {
                [, $domain] = explode('@', strtolower((string) $account->from_email), 2);
            }
            $slug = $domain !== '' ? $this->inferSlugFromDomain($domain, $teamId) : 'default';
            $identity = $this->findOrCreateBySlug($slug, Str::headline($slug), $teamId);
            $account->update(['channel_identity_id' => $identity->id]);
        }
    }

    public function recomputeScore(ChannelIdentity $identity): ChannelIdentity
    {
        $domains = EmailDomainHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('channel_identity_id', $identity->id)
            ->get();

        $socials = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('channel_identity_id', $identity->id)
            ->get();

        $scores = collect()
            ->merge($domains->pluck('score')->map(fn ($s) => (int) $s))
            ->merge($socials->pluck('score')->map(fn ($s) => (int) $s));

        $composite = $scores->isNotEmpty()
            ? (int) round($scores->avg())
            : 100;

        $hasCritical = $domains->contains(fn (EmailDomainHealth $d) => $d->status === EmailDomainHealth::STATUS_CRITICAL || (int) $d->score < 50)
            || $socials->contains(fn (SocialAccountHealth $s) => $s->status === SocialAccountHealth::STATUS_CRITICAL || (int) $s->score < 50);

        $hasWarning = $domains->contains(fn (EmailDomainHealth $d) => $d->status === EmailDomainHealth::STATUS_WARNING)
            || $socials->contains(fn (SocialAccountHealth $s) => $s->status === SocialAccountHealth::STATUS_WARNING || $s->isProbationActive());

        $status = $hasCritical
            ? ChannelIdentity::STATUS_CRITICAL
            : ($hasWarning || $composite < 80 ? ChannelIdentity::STATUS_WARNING : ChannelIdentity::STATUS_HEALTHY);

        $channelCount = $domains->count() + $socials->count();
        $tier = match (true) {
            $hasCritical || $composite < 60 => ChannelIdentity::TIER_AT_RISK,
            $channelCount >= 2 && $composite >= 85 && ! $hasWarning => ChannelIdentity::TIER_VERIFIED,
            default => ChannelIdentity::TIER_BUILDING,
        };

        $identity->update([
            'composite_score' => max(0, min(100, $composite)),
            'reputation_tier' => $tier,
            'status' => $status,
            'has_critical_spillover' => $hasCritical,
            'last_scored_at' => now(),
        ]);

        return $identity->fresh();
    }

    public function findOrCreateBySlug(string $slug, string $name, ?int $teamId = null): ChannelIdentity
    {
        $normalized = ChannelIdentity::normalizeSlug($slug);

        $existing = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->where('slug', $normalized)
            ->first();

        if ($existing) {
            return $existing;
        }

        return ChannelIdentity::create([
            'team_id' => $teamId,
            'slug' => $normalized,
            'name' => trim($name) !== '' ? trim($name) : Str::headline($normalized),
        ]);
    }

    protected function inferSlugFromDomain(string $domain, ?int $teamId = null): string
    {
        $normalizedDomain = strtolower(trim($domain));

        if (str_contains($normalizedDomain, 'dubstrata')) {
            return 'dubstrata';
        }
        if (str_contains($normalizedDomain, 'techfusion')) {
            return 'techfusion_automata';
        }

        $existing = ChannelIdentity::withoutGlobalScope(BelongsToTeamsScope::class)
            ->when(
                $teamId !== null,
                fn ($q) => $q->where('team_id', $teamId),
                fn ($q) => $q->whereNull('team_id')
            )
            ->get();

        foreach ($existing as $identity) {
            $token = str_replace('_', '', $identity->slug);
            if ($token !== '' && $token !== 'default' && str_contains(str_replace(['-', '.'], '', $normalizedDomain), $token)) {
                return $identity->slug;
            }
        }

        return 'default';
    }
}
