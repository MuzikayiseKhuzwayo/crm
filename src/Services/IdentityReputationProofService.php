<?php

namespace VentureDrake\LaravelCrm\Services;

use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Scopes\BelongsToTeamsScope;

class IdentityReputationProofService
{
    /**
     * Build a canonical, signed JSON reputation manifest containing zero private PII or incident logs.
     *
     * @return array<string, mixed>
     */
    public function buildSignedManifest(ChannelIdentity $identity): array
    {
        $domains = EmailDomainHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('channel_identity_id', $identity->id)
            ->orderBy('domain')
            ->get()
            ->map(fn (EmailDomainHealth $d): array => [
                'domain' => $d->domain,
                'status' => $d->status,
                'score' => (int) $d->score,
                'spf' => $d->spf_status,
                'dkim' => $d->dkim_status,
                'dmarc' => $d->dmarc_status,
            ])
            ->values()
            ->all();

        $channels = SocialAccountHealth::withoutGlobalScope(BelongsToTeamsScope::class)
            ->where('channel_identity_id', $identity->id)
            ->orderBy('platform')
            ->orderBy('account_key')
            ->get()
            ->map(fn (SocialAccountHealth $s): array => [
                'platform' => $s->platform,
                'handle' => $s->account_key,
                'status' => $s->status,
                'score' => (int) $s->score,
            ])
            ->values()
            ->all();

        $payload = [
            'version' => '1.0',
            'identity' => [
                'slug' => $identity->slug,
                'name' => $identity->name,
                'reputation_tier' => $identity->reputation_tier,
                'status' => $identity->status,
                'composite_score' => (int) $identity->composite_score,
            ],
            'verified_domains' => $domains,
            'active_channels' => $channels,
            'issued_at' => now()->toIso8601String(),
        ];

        $canonicalJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $secret = $identity->ensureSigningSecret();
        $signature = hash_hmac('sha256', (string) $canonicalJson, $secret);

        return [
            'payload' => $payload,
            'signature' => [
                'algorithm' => 'HMAC-SHA256',
                'value' => $signature,
            ],
        ];
    }

    /**
     * Verify a signed manifest against the identity's signing secret.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function verifyManifest(ChannelIdentity $identity, array $manifest): bool
    {
        if (empty($identity->signing_secret) || ! isset($manifest['payload'], $manifest['signature']['value'])) {
            return false;
        }

        $canonicalJson = json_encode($manifest['payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $expected = hash_hmac('sha256', (string) $canonicalJson, (string) $identity->signing_secret);

        return hash_equals($expected, (string) $manifest['signature']['value']);
    }
}
