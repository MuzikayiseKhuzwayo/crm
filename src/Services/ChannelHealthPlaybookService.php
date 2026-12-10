<?php

namespace VentureDrake\LaravelCrm\Services;

use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;

class ChannelHealthPlaybookService
{
    /**
     * Build copyable DNS remediation snippets for a domain whose score is below 100.
     *
     * @return list<array{type: string, host: string, value: string, reason: string, projected_lift: int}>
     */
    public function dnsRemediationSnippets(EmailDomainHealth $health): array
    {
        $domain = trim((string) $health->domain);
        $selector = trim((string) ($health->dkim_selector ?: 'default'));
        $snippets = [];

        if ($health->spf_status !== 'pass') {
            $snippets[] = [
                'type' => 'TXT',
                'host' => '@',
                'value' => 'v=spf1 include:_spf.google.com include:amazonses.com ~all',
                'reason' => 'Publish an SPF record authorizing your sending mail servers.',
                'projected_lift' => 25,
            ];
        }

        if ($health->dkim_status !== 'pass') {
            $snippets[] = [
                'type' => 'TXT',
                'host' => "{$selector}._domainkey.{$domain}",
                'value' => 'v=DKIM1; k=rsa; p=<PASTE_PUBLIC_KEY_FROM_MAIL_PROVIDER>',
                'reason' => "Publish DKIM public key under selector '{$selector}' and re-run check.",
                'projected_lift' => 25,
            ];
        }

        if ($health->dmarc_status !== 'pass') {
            $snippets[] = [
                'type' => 'TXT',
                'host' => "_dmarc.{$domain}",
                'value' => "v=DMARC1; p=quarantine; pct=100; rua=mailto:dmarc@{$domain}; adkim=s; aspf=s",
                'reason' => 'Add DMARC enforcement policy so mailbox providers trust your domain.',
                'projected_lift' => 20,
            ];
        }

        if ($health->mx_status !== 'pass') {
            $snippets[] = [
                'type' => 'MX',
                'host' => '@',
                'value' => "10 mail.{$domain}",
                'reason' => 'Configure MX records so replies and bounce notices route cleanly.',
                'projected_lift' => 15,
            ];
        }

        return $snippets;
    }

    /**
     * Build actionable remediation checklist items with projected score lift for a social account.
     *
     * @return list<array{title: string, action: string, projected_lift: int, priority: string}>
     */
    public function socialPlaybook(SocialAccountHealth $social): array
    {
        $items = [];

        if ($social->isProbationActive()) {
            $items[] = [
                'title' => 'Complete Post-Incident Probation Window',
                'action' => 'Keep outbound volume at <=40% cap and disable heavy backfills until '.$social->probation_until?->toDateString().'.',
                'projected_lift' => 25,
                'priority' => 'high',
            ];
        }

        if ((int) $social->velocity_score < 20) {
            $items[] = [
                'title' => 'Reduce Daily Outbound Velocity',
                'action' => 'Enable Social Warmup Stage 1/2 to cap daily actions and widen min/max delays.',
                'projected_lift' => 15,
                'priority' => 'high',
            ];
        }

        if ((int) $social->engagement_score < 18) {
            $items[] = [
                'title' => 'Boost Two-Way Engagement Ratio',
                'action' => 'Reply promptly to 5+ inbound threads and shift sequence Step 1 to engagement (like/comment) before cold DM.',
                'projected_lift' => 12,
                'priority' => 'medium',
            ];
        }

        if ((int) $social->friction_score < 12) {
            $items[] = [
                'title' => 'Clean Stale / Unreachable Leads',
                'action' => 'Skip leads with cannot_message or profile_unavailable errors before re-enrolling.',
                'projected_lift' => 10,
                'priority' => 'medium',
            ];
        }

        if ($items === [] && (int) $social->score < 100) {
            $items[] = [
                'title' => 'Maintain Clean Cadence',
                'action' => 'Continue steady daily pacing and keep engagement replies active to reach 100/100.',
                'projected_lift' => max(1, 100 - (int) $social->score),
                'priority' => 'low',
            ];
        }

        return $items;
    }
}
