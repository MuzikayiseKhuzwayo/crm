<?php

namespace VentureDrake\LaravelCrm\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Models\Team;
use VentureDrake\LaravelCrm\Models\TeamSubscription;
use VentureDrake\LaravelCrm\Models\UserInvitation;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class PlanEntitlementService
{
    public function subscriptionFor(?object $user = null, ?int $teamId = null): ?TeamSubscription
    {
        if (! Schema::hasTable((new TeamSubscription)->getTable())) {
            return null;
        }

        $user ??= auth()->user();
        $resolvedTeamId = $teamId ?? ($user?->currentTeam?->id ?? $user?->current_team_id ?? null);

        if ($resolvedTeamId !== null) {
            $teamSub = TeamSubscription::withoutGlobalScopes()
                ->where('team_id', $resolvedTeamId)
                ->latest('id')
                ->first();

            if ($teamSub) {
                return $teamSub;
            }
        }

        if ($user && isset($user->id)) {
            return TeamSubscription::withoutGlobalScopes()
                ->where('user_id', $user->id)
                ->latest('id')
                ->first();
        }

        return null;
    }

    /**
     * Internal / bootstrap-owner workspaces (no Whop subscription row) and Scale tier are unrestricted.
     */
    public function isExempt(?object $user = null, ?int $teamId = null): bool
    {
        $subscription = $this->subscriptionFor($user, $teamId);

        if (! $subscription) {
            return true;
        }

        return $subscription->isUnlimitedTier();
    }

    public function isActive(?object $user = null, ?int $teamId = null): bool
    {
        $subscription = $this->subscriptionFor($user, $teamId);

        if (! $subscription || $subscription->isUnlimitedTier()) {
            return true;
        }

        return $subscription->isActive();
    }

    /**
     * @return array{used: int, limit: ?int, remaining: ?int, allowed: bool, tier: ?string, reason: ?string}
     */
    public function seatUsage(?object $user = null, ?int $teamId = null): array
    {
        $user ??= auth()->user();
        $resolvedTeamId = $teamId ?? ($user?->currentTeam?->id ?? $user?->current_team_id ?? null);
        $subscription = $this->subscriptionFor($user, $resolvedTeamId);
        $used = $this->countTeamSeats($resolvedTeamId);

        if (! $subscription || $subscription->isUnlimitedTier()) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription?->tier,
                'reason' => null,
            ];
        }

        if (! $subscription->isActive()) {
            return [
                'used' => $used,
                'limit' => $subscription->effectiveMaxSeats(),
                'remaining' => 0,
                'allowed' => false,
                'tier' => $subscription->tier,
                'reason' => 'Your Alchemy subscription is inactive. Reactivate your plan to add team members.',
            ];
        }

        $limit = $subscription->effectiveMaxSeats();
        if ($limit === null) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription->tier,
                'reason' => null,
            ];
        }

        $allowed = $used < $limit;

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => max(0, $limit - $used),
            'allowed' => $allowed,
            'tier' => $subscription->tier,
            'reason' => $allowed
                ? null
                : "Seat limit reached ({$used}/{$limit} seats on ".ucfirst($subscription->tier)."). Upgrade to Velocity (8 seats) or add a +2 Seats monthly pack to invite more team members.",
        ];
    }

    /**
     * @return array{used: int, limit: ?int, remaining: ?int, allowed: bool, tier: ?string, reason: ?string}
     */
    public function mailboxUsage(?object $user = null, ?int $teamId = null): array
    {
        $user ??= auth()->user();
        $resolvedTeamId = $teamId ?? ($user?->currentTeam?->id ?? $user?->current_team_id ?? null);
        $subscription = $this->subscriptionFor($user, $resolvedTeamId);
        $used = $this->countTeamMailboxes($resolvedTeamId);

        if (! $subscription || $subscription->isUnlimitedTier()) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription?->tier,
                'reason' => null,
            ];
        }

        if (! $subscription->isActive()) {
            return [
                'used' => $used,
                'limit' => $subscription->effectiveMaxMailboxes(),
                'remaining' => 0,
                'allowed' => false,
                'tier' => $subscription->tier,
                'reason' => 'Your Alchemy subscription is inactive. Reactivate your plan to connect mailboxes.',
            ];
        }

        $limit = $subscription->effectiveMaxMailboxes();
        if ($limit === null) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription->tier,
                'reason' => null,
            ];
        }

        $allowed = $used < $limit;

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => max(0, $limit - $used),
            'allowed' => $allowed,
            'tier' => $subscription->tier,
            'reason' => $allowed
                ? null
                : "Managed mailbox limit reached ({$used}/{$limit} on ".ucfirst($subscription->tier)."). Upgrade to Velocity (up to 25 mailboxes) to connect more inboxes.",
        ];
    }

    /**
     * @return array{used: int, limit: ?int, remaining: ?int, allowed: bool, tier: ?string, reason: ?string}
     */
    public function linkedinUsage(?object $user = null, ?int $teamId = null): array
    {
        $user ??= auth()->user();
        $resolvedTeamId = $teamId ?? ($user?->currentTeam?->id ?? $user?->current_team_id ?? null);
        $subscription = $this->subscriptionFor($user, $resolvedTeamId);
        $used = $this->countTeamLinkedinSeats($resolvedTeamId);

        if (! $subscription || $subscription->isUnlimitedTier()) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription?->tier,
                'reason' => null,
            ];
        }

        if (! $subscription->isActive()) {
            return [
                'used' => $used,
                'limit' => $subscription->effectiveMaxLinkedinSeats(),
                'remaining' => 0,
                'allowed' => false,
                'tier' => $subscription->tier,
                'reason' => 'Your Alchemy subscription is inactive. Reactivate your plan to connect LinkedIn identities.',
            ];
        }

        $limit = $subscription->effectiveMaxLinkedinSeats();
        if ($limit === null) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription->tier,
                'reason' => null,
            ];
        }

        $allowed = $used < $limit;

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => max(0, $limit - $used),
            'allowed' => $allowed,
            'tier' => $subscription->tier,
            'reason' => $allowed
                ? null
                : "LinkedIn identity limit reached ({$used}/{$limit} on ".ucfirst($subscription->tier)."). Upgrade to Velocity (up to 5 LinkedIn seats) to connect additional profiles.",
        ];
    }

    /**
     * Check whether a team may use a specific LinkedIn account_key (reusing an existing identity is always allowed
     * while active; adding a new distinct account_key requires a free LinkedIn seat).
     *
     * @return array{used: int, limit: ?int, remaining: ?int, allowed: bool, tier: ?string, reason: ?string}
     */
    public function canUseLinkedinAccountKey(string $accountKey, ?object $user = null, ?int $teamId = null): array
    {
        $user ??= auth()->user();
        $resolvedTeamId = $teamId ?? ($user?->currentTeam?->id ?? $user?->current_team_id ?? null);
        $usage = $this->linkedinUsage($user, $resolvedTeamId);

        if ($usage['allowed'] || $usage['limit'] === null) {
            return $usage;
        }

        if (! $this->isActive($user, $resolvedTeamId)) {
            return $usage;
        }

        $normalized = strtolower(trim($accountKey) !== '' ? trim($accountKey) : 'default');
        $existingKeys = $this->teamLinkedinAccountKeys($resolvedTeamId);

        if (in_array($normalized, $existingKeys, true)) {
            $usage['allowed'] = true;
            $usage['reason'] = null;
        }

        return $usage;
    }

    /**
     * @return array{allowed: bool, tier: ?string, reason: ?string}
     */
    public function canUseSmsWhatsapp(?object $user = null, ?int $teamId = null): array
    {
        $subscription = $this->subscriptionFor($user, $teamId);

        if (! $subscription || $subscription->isUnlimitedTier()) {
            return [
                'allowed' => true,
                'tier' => $subscription?->tier,
                'reason' => null,
            ];
        }

        if (! $subscription->isActive()) {
            return [
                'allowed' => false,
                'tier' => $subscription->tier,
                'reason' => 'Your Alchemy subscription is inactive. Reactivate your plan to use SMS & WhatsApp outreach.',
            ];
        }

        if ($subscription->allowsSmsWhatsapp()) {
            return [
                'allowed' => true,
                'tier' => $subscription->tier,
                'reason' => null,
            ];
        }

        return [
            'allowed' => false,
            'tier' => $subscription->tier,
            'reason' => 'SMS & WhatsApp outreach is included on Velocity ($497/mo) and Scale plans. Upgrade to Velocity to unlock Twilio, Telnyx, ClickSend, and WhatsApp Cloud drivers.',
        ];
    }

    /**
     * @return array{used: int, limit: ?int, remaining: ?int, allowed: bool, tier: ?string, reason: ?string}
     */
    public function enterpriseUsage(?object $user = null): array
    {
        $user ??= auth()->user();
        $subscription = $this->primaryOwnerSubscription($user);
        $used = $this->countOwnedEnterprises($user);

        if (! $subscription || $subscription->isUnlimitedTier()) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription?->tier,
                'reason' => null,
            ];
        }

        if (! $subscription->isActive()) {
            return [
                'used' => $used,
                'limit' => $subscription->effectiveMaxEnterprises(),
                'remaining' => 0,
                'allowed' => false,
                'tier' => $subscription->tier,
                'reason' => 'Your Alchemy subscription is inactive. Reactivate your plan before creating a new enterprise.',
            ];
        }

        $limit = $subscription->effectiveMaxEnterprises();
        $allowed = $limit === null || $used < $limit;

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
            'allowed' => $allowed,
            'tier' => $subscription->tier,
            'reason' => $allowed
                ? null
                : "Enterprise workspace limit reached ({$used}/{$limit}). Purchase a one-time Additional Enterprise Slot to unlock another isolated enterprise that inherits your ".ucfirst($subscription->tier)." plan quotas.",
        ];
    }

    /**
     * Clone the owner's active subscription quotas onto a newly created Enterprise so it inherits the owner's plan.
     */
    public function inheritOwnerSubscription(object $owner, int $newTeamId): ?TeamSubscription
    {
        $primary = $this->primaryOwnerSubscription($owner);
        if (! $primary) {
            return null;
        }

        $existing = TeamSubscription::withoutGlobalScopes()
            ->where('team_id', $newTeamId)
            ->first();

        if ($existing) {
            return $existing;
        }

        return TeamSubscription::withoutGlobalScopes()->create([
            'external_id' => (string) Str::uuid(),
            'team_id' => $newTeamId,
            'user_id' => $owner->id,
            'provider' => $primary->provider ?? 'whop',
            'whop_membership_id' => null,
            'whop_user_id' => $primary->whop_user_id,
            'whop_plan_id' => $primary->whop_plan_id,
            'tier' => $primary->tier,
            'status' => $primary->status,
            'is_test' => (bool) $primary->is_test,
            'max_seats' => $primary->max_seats,
            'max_mailboxes' => $primary->max_mailboxes,
            'max_linkedin_seats' => $primary->max_linkedin_seats,
            'extra_seats' => (int) ($primary->extra_seats ?? 0),
            'extra_enterprise_slots' => 0,
            'email' => $primary->email ?: (string) ($owner->email ?? ''),
            'activated_at' => now(),
            'raw_payload' => [
                'inherited_from_subscription_id' => $primary->id,
                'inherited_from_team_id' => $primary->team_id,
            ],
        ]);
    }

    /**
     * Track manual "Discover Opportunities" clicks in a rolling 24-hour window per team/user.
     *
     * @return array{used: int, limit: ?int, remaining: ?int, allowed: bool, tier: ?string, reason: ?string, next_available_at: ?Carbon}
     */
    public function opportunityDiscoveryUsage(?object $user = null, ?int $teamId = null): array
    {
        $user ??= auth()->user();
        $resolvedTeamId = $teamId ?? ($user?->currentTeam?->id ?? $user?->current_team_id ?? null);
        $subscription = $this->subscriptionFor($user, $resolvedTeamId);
        $timestamps = $this->activeOpportunityDiscoveryTimestamps($resolvedTeamId, $user);
        $used = count($timestamps);

        if (! $subscription || $subscription->isUnlimitedTier()) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription?->tier,
                'reason' => null,
                'next_available_at' => null,
            ];
        }

        $limit = $subscription->effectiveMaxDailyOpportunityDiscoveries();

        if (! $subscription->isActive()) {
            return [
                'used' => $used,
                'limit' => $limit,
                'remaining' => 0,
                'allowed' => false,
                'tier' => $subscription->tier,
                'reason' => 'Your Alchemy subscription is inactive. Reactivate your plan to run manual opportunity discoveries.',
                'next_available_at' => null,
            ];
        }

        if ($limit === null) {
            return [
                'used' => $used,
                'limit' => null,
                'remaining' => null,
                'allowed' => true,
                'tier' => $subscription->tier,
                'reason' => null,
                'next_available_at' => null,
            ];
        }

        $allowed = $used < $limit;
        $nextAvailableAt = (! $allowed && $timestamps !== [])
            ? Carbon::createFromTimestamp(min($timestamps) + 86400)
            : null;

        $reason = null;
        if (! $allowed) {
            $unlocksText = $nextAvailableAt ? ' Next scan unlocks '.$nextAvailableAt->diffForHumans().'.' : '';
            $tier = strtolower(trim((string) $subscription->tier));
            if ($tier === 'ignition') {
                $velocityLimit = (int) config('laravel-crm.opportunities.daily_discovery_limits.velocity', 25);
                $reason = "Daily discovery limit reached ({$used}/{$limit} in the last 24 hours on Ignition).{$unlocksText} Upgrade to Velocity ({$velocityLimit}/24h) or Scale (unlimited).";
            } else {
                $reason = "Daily discovery limit reached ({$used}/{$limit} in the last 24 hours on ".ucfirst($subscription->tier).").{$unlocksText} Upgrade to Scale for unlimited discoveries.";
            }
        }

        return [
            'used' => $used,
            'limit' => $limit,
            'remaining' => max(0, $limit - $used),
            'allowed' => $allowed,
            'tier' => $subscription->tier,
            'reason' => $reason,
            'next_available_at' => $nextAvailableAt,
        ];
    }

    /**
     * Record a manual opportunity discovery click in the rolling 24-hour window.
     *
     * @return array{used: int, limit: ?int, remaining: ?int, allowed: bool, tier: ?string, reason: ?string, next_available_at: ?Carbon}
     */
    public function recordOpportunityDiscovery(?object $user = null, ?int $teamId = null): array
    {
        $user ??= auth()->user();
        $resolvedTeamId = $teamId ?? ($user?->currentTeam?->id ?? $user?->current_team_id ?? null);
        $cacheKey = $this->opportunityDiscoveryCacheKey($resolvedTeamId, $user);

        $timestamps = $this->activeOpportunityDiscoveryTimestamps($resolvedTeamId, $user);
        $timestamps[] = now()->timestamp;
        sort($timestamps);

        Cache::put($cacheKey, $timestamps, now()->addDay());

        return $this->opportunityDiscoveryUsage($user, $resolvedTeamId);
    }

    /**
     * @return array{velocity_upgrade: string, scale_upgrade: string, enterprise_addon: string, seat_addon: string}
     */
    public function checkoutUrls(?object $user = null): array
    {
        $user ??= auth()->user();
        $email = is_string($user?->email ?? null) ? trim($user->email) : '';

        $appendEmail = static function (string $url) use ($email): string {
            if ($url === '' || $email === '') {
                return $url;
            }

            $separator = str_contains($url, '?') ? '&' : '?';

            return $url.$separator.'email='.rawurlencode($email);
        };

        return [
            'velocity_upgrade' => $appendEmail((string) config('laravel-crm.whop.checkout_urls.velocity_upgrade', 'https://whop.com/checkout/plan_gc19aGxaIXqGL')),
            'scale_upgrade' => $appendEmail((string) config('laravel-crm.whop.checkout_urls.scale_upgrade', '')),
            'enterprise_addon' => $appendEmail((string) config('laravel-crm.whop.checkout_urls.enterprise_addon', '')),
            'seat_addon' => $appendEmail((string) config('laravel-crm.whop.checkout_urls.seat_addon', '')),
        ];
    }

    public function primaryOwnerSubscription(?object $user): ?TeamSubscription
    {
        if (! $user || ! isset($user->id) || ! Schema::hasTable((new TeamSubscription)->getTable())) {
            return null;
        }

        // Prefer the root subscription (the one with a whop_membership_id or earliest id).
        return TeamSubscription::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderByRaw('CASE WHEN whop_membership_id IS NOT NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->first();
    }

    protected function countTeamSeats(?int $teamId): int
    {
        if ($teamId === null) {
            return 0;
        }

        $userIds = collect();

        $pivotTable = config('laravel-crm.db_table_prefix', 'crm_').'team_user';
        if (Schema::hasTable($pivotTable)) {
            $userIds = $userIds->merge(
                DB::table($pivotTable)->where('crm_team_id', $teamId)->pluck('user_id')
            );
        }

        if (Schema::hasTable('team_user')) {
            $userIds = $userIds->merge(
                DB::table('team_user')->where('team_id', $teamId)->pluck('user_id')
            );
        }

        $userModel = config('auth.providers.users.model', \App\Models\User::class);
        if (class_exists($userModel)) {
            $userTable = (new $userModel)->getTable();
            if (Schema::hasColumn($userTable, 'current_team_id')) {
                $userIds = $userIds->merge(
                    DB::table($userTable)->where('current_team_id', $teamId)->pluck('id')
                );
            }
        }

        $teamTable = (new Team)->getTable();
        if (Schema::hasTable($teamTable)) {
            $ownerId = DB::table($teamTable)->where('id', $teamId)->value('user_id');
            if ($ownerId) {
                $userIds->push($ownerId);
            }
        }

        $activeUsers = $userIds->filter()->unique()->count();

        $pendingInvites = 0;
        $invitationTable = (new UserInvitation)->getTable();
        if (Schema::hasTable($invitationTable)) {
            $inviteQuery = UserInvitation::withoutGlobalScopes()
                ->whereNull('accepted_at')
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                });
            if (Schema::hasColumn($invitationTable, 'team_id')) {
                $inviteQuery->where('team_id', $teamId);
            }
            $pendingInvites = $inviteQuery->count();
        }

        return $activeUsers + $pendingInvites;
    }

    protected function countTeamMailboxes(?int $teamId): int
    {
        $table = (new EmailAccount)->getTable();
        if ($teamId === null || ! Schema::hasTable($table)) {
            return 0;
        }

        return EmailAccount::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('team_id', $teamId)
            ->count();
    }

    protected function countTeamLinkedinSeats(?int $teamId): int
    {
        return count($this->teamLinkedinAccountKeys($teamId));
    }

    /**
     * @return array<int, string>
     */
    protected function teamLinkedinAccountKeys(?int $teamId): array
    {
        if ($teamId === null) {
            return [];
        }

        $keys = collect();

        $socialTable = (new SocialAccountHealth)->getTable();
        if (Schema::hasTable($socialTable)) {
            $keys = $keys->merge(
                SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('team_id', $teamId)
                    ->where('platform', 'linkedin')
                    ->pluck('account_key')
            );
        }

        $campaignTable = (new LinkedinCampaign)->getTable();
        if (Schema::hasTable($campaignTable)) {
            $keys = $keys->merge(
                LinkedinCampaign::withoutGlobalScope(BelongsToTeamsScope::class)
                    ->where('team_id', $teamId)
                    ->where('platform', 'linkedin')
                    ->pluck('account_key')
            );
        }

        return $keys
            ->map(static fn ($key): string => strtolower(trim((string) $key) !== '' ? trim((string) $key) : 'default'))
            ->unique()
            ->values()
            ->all();
    }

    protected function countOwnedEnterprises(?object $user): int
    {
        if (! $user || ! isset($user->id)) {
            return 0;
        }

        $teamTable = (new Team)->getTable();
        if (Schema::hasTable($teamTable)) {
            $query = DB::table($teamTable)->where('user_id', $user->id);
            if (Schema::hasColumn($teamTable, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $count = $query->count();
            if ($count > 0) {
                return $count;
            }
        }

        if (Schema::hasTable('teams') && $teamTable !== 'teams') {
            return DB::table('teams')->where('user_id', $user->id)->count();
        }

        return 0;
    }

    protected function opportunityDiscoveryCacheKey(?int $teamId, ?object $user): string
    {
        if ($teamId !== null) {
            return 'alchemy:opp_discovery:v1:team:'.$teamId;
        }

        if ($user && isset($user->id)) {
            return 'alchemy:opp_discovery:v1:user:'.$user->id;
        }

        return 'alchemy:opp_discovery:v1:global';
    }

    /**
     * @return array<int, int>
     */
    protected function activeOpportunityDiscoveryTimestamps(?int $teamId, ?object $user): array
    {
        $raw = Cache::get($this->opportunityDiscoveryCacheKey($teamId, $user), []);
        if (! is_array($raw)) {
            return [];
        }

        $cutoff = now()->timestamp - 86400;

        return array_values(array_filter(
            array_map(static fn ($value): int => (int) $value, $raw),
            static fn (int $timestamp): bool => $timestamp > $cutoff
        ));
    }
}
