<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Sanctum\PersonalAccessToken;

final class ApiKeyScopes
{
    public const TEAM_PREFIX = 'team:';

    public const CRM_READ = 'crm:read';

    public const CRM_WRITE = 'crm:write';

    public const CRM_DELETE = 'crm:delete';

    public const OUTREACH_READ = 'outreach:read';

    public const OUTREACH_INGEST = 'outreach:ingest';

    public const OUTREACH_DRAFT = 'outreach:draft';

    public const OUTREACH_ENROLL = 'outreach:enroll';

    public const OUTREACH_SEND = 'outreach:send';

    public const OUTREACH_WORKER = 'outreach:worker';

    public const OPS_ADMIN = 'ops:admin';

    public const PRESET_AGENT_DEFAULT = 'agent_default';

    public const PRESET_AGENT_FULL_OUTREACH = 'agent_full_outreach';

    public const PRESET_EXTENSION_WORKER = 'extension_worker';

    public const PRESET_READ_ONLY = 'read_only';

    /**
     * @return array<string, array{label: string, group: string, description: string, elevated: bool, default: bool}>
     */
    public static function definitions(): array
    {
        return [
            self::CRM_READ => [
                'label' => 'CRM Read',
                'group' => 'Core CRM',
                'description' => 'Read leads, deals, people, organizations, tasks, quotes, orders, invoices, and products.',
                'elevated' => false,
                'default' => true,
            ],
            self::CRM_WRITE => [
                'label' => 'CRM Write',
                'group' => 'Core CRM',
                'description' => 'Create and update CRM records (excludes destructive deletes).',
                'elevated' => false,
                'default' => true,
            ],
            self::CRM_DELETE => [
                'label' => 'CRM Delete',
                'group' => 'Core CRM',
                'description' => 'Permanently delete CRM records.',
                'elevated' => true,
                'default' => false,
            ],
            self::OUTREACH_READ => [
                'label' => 'Outreach Read',
                'group' => 'Multichannel Outreach',
                'description' => 'List campaigns, analytics, queue status, activities, reply drafts, assets, and bookings.',
                'elevated' => false,
                'default' => true,
            ],
            self::OUTREACH_INGEST => [
                'label' => 'Outreach Ingest',
                'group' => 'Multichannel Outreach',
                'description' => 'Upsert leads, people, and organizations via batch ingest (without auto-enrolling campaigns).',
                'elevated' => false,
                'default' => true,
            ],
            self::OUTREACH_DRAFT => [
                'label' => 'Outreach Draft',
                'group' => 'Multichannel Outreach',
                'description' => 'Draft social comments, generate/upload outreach assets, classify contacts, and manage bookings.',
                'elevated' => false,
                'default' => true,
            ],
            self::OUTREACH_ENROLL => [
                'label' => 'Outreach Enroll',
                'group' => 'Multichannel Outreach',
                'description' => 'Create campaigns and enroll ingested leads into active multichannel outreach sequences.',
                'elevated' => true,
                'default' => false,
            ],
            self::OUTREACH_SEND => [
                'label' => 'Outreach Send / Approve',
                'group' => 'Multichannel Outreach',
                'description' => 'Approve autonomous reply drafts for live dispatch and manage scheduled outbound posts.',
                'elevated' => true,
                'default' => false,
            ],
            self::OUTREACH_WORKER => [
                'label' => 'Extension / Worker',
                'group' => 'Multichannel Outreach',
                'description' => 'Claim/complete outreach tasks, sync inbox threads and historical backfill, and update limits.',
                'elevated' => false,
                'default' => false,
            ],
            self::OPS_ADMIN => [
                'label' => 'Operations & Automations',
                'group' => 'Operations',
                'description' => 'Trigger lead stage syncs, playbook task generation, and AI provider configuration.',
                'elevated' => true,
                'default' => false,
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, description: string, scopes: list<string>}>
     */
    public static function presets(): array
    {
        return [
            self::PRESET_AGENT_DEFAULT => [
                'label' => 'Agent Research & Lead Push (Recommended)',
                'description' => 'Safe default for IDE/CLI agents: read/write CRM, ingest leads, and draft replies without live sends or deletes.',
                'scopes' => [
                    self::CRM_READ,
                    self::CRM_WRITE,
                    self::OUTREACH_READ,
                    self::OUTREACH_INGEST,
                    self::OUTREACH_DRAFT,
                ],
            ],
            self::PRESET_AGENT_FULL_OUTREACH => [
                'label' => 'Agent Full Outreach (Includes Campaign Enroll)',
                'description' => 'Everything in Agent Default plus enrolling pushed leads directly into active multichannel campaigns.',
                'scopes' => [
                    self::CRM_READ,
                    self::CRM_WRITE,
                    self::OUTREACH_READ,
                    self::OUTREACH_INGEST,
                    self::OUTREACH_DRAFT,
                    self::OUTREACH_ENROLL,
                ],
            ],
            self::PRESET_EXTENSION_WORKER => [
                'label' => 'Alchemy Companion Extension / Worker',
                'description' => 'Multichannel browser extension permissions: outreach worker queue, inbox sync, copilot drafts, and contact classification.',
                'scopes' => [
                    self::OUTREACH_READ,
                    self::OUTREACH_DRAFT,
                    self::OUTREACH_WORKER,
                ],
            ],
            self::PRESET_READ_ONLY => [
                'label' => 'Read-Only Analytics & Reporting',
                'description' => 'Inspect CRM records, campaigns, and multichannel outreach metrics with zero write access.',
                'scopes' => [
                    self::CRM_READ,
                    self::OUTREACH_READ,
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function allScopes(): array
    {
        return array_keys(self::definitions());
    }

    /**
     * @return list<string>
     */
    public static function defaultScopes(): array
    {
        return self::presets()[self::PRESET_AGENT_DEFAULT]['scopes'];
    }

    public static function teamAbility(int $teamId): string
    {
        return self::TEAM_PREFIX.$teamId;
    }

    /**
     * @param  array<int, mixed>|null  $abilities
     */
    public static function extractTeamId(?array $abilities): ?int
    {
        if (! is_array($abilities)) {
            return null;
        }

        foreach ($abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, self::TEAM_PREFIX)) {
                $raw = substr($ability, strlen(self::TEAM_PREFIX));
                if ($raw !== '' && ctype_digit($raw)) {
                    return (int) $raw;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, mixed>|null  $abilities
     * @return list<string>
     */
    public static function extractScopes(?array $abilities): array
    {
        if (! is_array($abilities)) {
            return [];
        }

        if (in_array('*', $abilities, true)) {
            return ['*'];
        }

        $known = array_flip(self::allScopes());
        $scopes = [];

        foreach ($abilities as $ability) {
            if (is_string($ability) && isset($known[$ability])) {
                $scopes[] = $ability;
            }
        }

        return array_values(array_unique($scopes));
    }

    /**
     * @param  array<int, mixed>  $scopes
     * @return list<string>
     */
    public static function normalizeScopes(array $scopes): array
    {
        $known = array_flip(self::allScopes());
        $normalized = [];

        foreach ($scopes as $scope) {
            if (is_string($scope)) {
                $trimmed = trim($scope);
                if (isset($known[$trimmed])) {
                    $normalized[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<int, string>  $scopes
     * @return list<string>
     */
    public static function buildAbilities(array $scopes, ?int $teamId = null): array
    {
        $abilities = self::normalizeScopes($scopes);

        if ($abilities === []) {
            $abilities = self::defaultScopes();
        }

        if ($teamId !== null && $teamId > 0) {
            array_unshift($abilities, self::teamAbility($teamId));
        }

        return array_values(array_unique($abilities));
    }

    /**
     * @param  array<int, mixed>|null  $abilities
     */
    public static function hasScope(?array $abilities, string $requiredScope): bool
    {
        if (! is_array($abilities)) {
            return false;
        }

        if (in_array('*', $abilities, true)) {
            return true;
        }

        return in_array($requiredScope, $abilities, true);
    }

    public static function tokenAllows(?Authenticatable $user, string $requiredScope): bool
    {
        if (! $user || ! method_exists($user, 'currentAccessToken')) {
            return true;
        }

        $token = $user->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            // TransientToken (e.g. Sanctum::actingAs($user) without explicit abilities) or session auth.
            if ($token && method_exists($token, 'can')) {
                return (bool) ($token->can('*') || $token->can($requiredScope));
            }

            return true;
        }

        return self::hasScope($token->abilities ?? [], $requiredScope);
    }

    /**
     * @return list<string>
     */
    public static function grantedScopesForUser(?Authenticatable $user): array
    {
        if (! $user || ! method_exists($user, 'currentAccessToken')) {
            return [];
        }

        $token = $user->currentAccessToken();
        if (! $token) {
            return [];
        }

        if ($token instanceof PersonalAccessToken) {
            return self::extractScopes($token->abilities ?? []);
        }

        if (property_exists($token, 'abilities') && is_array($token->abilities)) {
            return self::extractScopes($token->abilities);
        }

        return ['*'];
    }
}
