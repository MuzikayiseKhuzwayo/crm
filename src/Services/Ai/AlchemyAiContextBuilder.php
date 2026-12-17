<?php

namespace VentureDrake\LaravelCrm\Services\Ai;

use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\EmailDomainHealth;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachBrandVoice;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Models\WorkspaceProfile;

class AlchemyAiContextBuilder
{
    /**
     * Build a concise workspace snapshot for display pills and AI system prompt grounding.
     *
     * @return array{
     *     team_name: string,
     *     brand_voices: array<int, string>,
     *     open_leads: int,
     *     open_deals: int,
     *     active_campaigns: int,
     *     email_domains: array<int, string>,
     *     social_channels: array<int, string>,
     *     identities: array<int, string>
     * }
     */
    public function snapshot(): array
    {
        $user = auth()->user();
        $teamName = 'Alchemy Workspace';

        if ($user) {
            try {
                if ($user->currentTeam && ! empty($user->currentTeam->name)) {
                    $teamName = (string) $user->currentTeam->name;
                }
            } catch (\Throwable) {
                // Keep default workspace label when teams are disabled or unset.
            }
        }

        $brandVoices = [];
        $emailDomains = [];
        $socialChannels = [];
        $identities = [];
        $openLeads = 0;
        $openDeals = 0;
        $activeCampaigns = 0;

        try {
            if (Schema::hasTable((new OutreachBrandVoice)->getTable())) {
                $brandVoices = OutreachBrandVoice::query()
                    ->limit(5)
                    ->get(['name', 'brand_key'])
                    ->map(fn ($v) => trim((string) ($v->name ?: $v->brand_key)))
                    ->filter()
                    ->values()
                    ->all();
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new EmailDomainHealth)->getTable())) {
                $emailDomains = EmailDomainHealth::query()
                    ->limit(6)
                    ->get(['domain', 'status', 'score', 'spf_status', 'dkim_status', 'dmarc_status'])
                    ->map(fn ($d) => sprintf(
                        '%s (%s, score %d, SPF:%s DKIM:%s DMARC:%s)',
                        $d->domain,
                        $d->status ?: 'unknown',
                        (int) $d->score,
                        $d->spf_status ?: 'n/a',
                        $d->dkim_status ?: 'n/a',
                        $d->dmarc_status ?: 'n/a'
                    ))
                    ->all();
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new SocialAccountHealth)->getTable())) {
                $socialChannels = SocialAccountHealth::query()
                    ->limit(8)
                    ->get(['platform', 'account_key', 'status', 'score', 'warmup_stage'])
                    ->map(fn ($s) => sprintf(
                        '%s:%s (%s, score %d, stage %d)',
                        $s->platform,
                        $s->account_key,
                        $s->status ?: 'unknown',
                        (int) $s->score,
                        (int) ($s->warmup_stage ?: 1)
                    ))
                    ->all();
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new ChannelIdentity)->getTable())) {
                $identities = ChannelIdentity::query()
                    ->limit(5)
                    ->get(['name', 'reputation_tier', 'composite_score'])
                    ->map(fn ($i) => sprintf('%s (%s, %d/100)', $i->name, $i->reputation_tier ?: 'unrated', (int) $i->composite_score))
                    ->all();
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new Lead)->getTable())) {
                $openLeads = Lead::query()->whereNull('converted_at')->count();
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new Deal)->getTable())) {
                $openDeals = Deal::query()->whereNull('closed_at')->count();
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable((new LinkedinCampaign)->getTable())) {
                $activeCampaigns = LinkedinCampaign::query()->count();
            }
        } catch (\Throwable) {
        }

        $workspaceProfile = null;
        try {
            if (Schema::hasTable((new WorkspaceProfile)->getTable())) {
                $wp = WorkspaceProfile::query()->first();
                if ($wp) {
                    $workspaceProfile = [
                        'domain' => $wp->domain,
                        'company_name' => $wp->company_name,
                        'business_summary' => $wp->business_summary,
                        'value_proposition' => $wp->value_proposition,
                        'icp_summary' => $wp->icp_structured_json['summary'] ?? null,
                        'target_titles' => $wp->icp_structured_json['target_titles'] ?? [],
                    ];
                }
            }
        } catch (\Throwable) {
        }

        return [
            'team_name' => $teamName,
            'brand_voices' => $brandVoices,
            'open_leads' => $openLeads,
            'open_deals' => $openDeals,
            'active_campaigns' => $activeCampaigns,
            'email_domains' => $emailDomains,
            'social_channels' => $socialChannels,
            'identities' => $identities,
            'workspace_profile' => $workspaceProfile,
        ];
    }

    public function buildSystemPrompt(?array $snapshot = null): string
    {
        $s = $snapshot ?? $this->snapshot();
        $wp = is_array($s['workspace_profile'] ?? null) ? $s['workspace_profile'] : [];

        $lines = [
            'You are Alchemy AI, the internal multichannel outreach, reputation management, and revenue copilot built into Alchemy (by Techfusion Automata).',
            'Help the operator draft sharp, human-sounding outreach messages (Email, LinkedIn, X, Instagram, Facebook, Skool, Reddit, SMS/WhatsApp), diagnose email/social warmup & DNS reputation health, plan content/comments, and prioritize pipeline follow-ups.',
            'Keep answers concise, tactical, and immediately copy-pasteable. Never fabricate metrics that are not in the workspace snapshot below.',
            '',
            '--- ACTIVE WORKSPACE SNAPSHOT ---',
            'Workspace: '.$s['team_name'],
            'Business Domain: '.($wp['domain'] ?? 'Not onboarded yet'),
            'Business Summary: '.($wp['business_summary'] ?? 'Not crawled yet'),
            'ICP Summary: '.($wp['icp_summary'] ?? 'Not configured yet'),
            'Target Titles: '.(! empty($wp['target_titles']) ? implode(', ', (array) $wp['target_titles']) : 'Not configured yet'),
            'Open Leads: '.$s['open_leads'].' | Open Deals: '.$s['open_deals'].' | Outreach Campaigns: '.$s['active_campaigns'],
            'Brand Voices: '.(count($s['brand_voices']) ? implode(', ', $s['brand_voices']) : 'None configured yet'),
            'Channel Identities: '.(count($s['identities']) ? implode('; ', $s['identities']) : 'None synced yet'),
            'Email Domain Health: '.(count($s['email_domains']) ? implode('; ', $s['email_domains']) : 'No domains audited yet'),
            'Social Account Health: '.(count($s['social_channels']) ? implode('; ', $s['social_channels']) : 'No social accounts connected yet'),
        ];

        return implode("\n", $lines);
    }
}
