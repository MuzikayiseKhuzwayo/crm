<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Channels\ChannelHub;
use VentureDrake\LaravelCrm\Livewire\Opportunities\OpportunitiesIndex;
use VentureDrake\LaravelCrm\Models\ChannelIdentity;
use VentureDrake\LaravelCrm\Models\ChannelWarmupLog;
use VentureDrake\LaravelCrm\Models\EmailAccount;
use VentureDrake\LaravelCrm\Models\Opportunity;
use VentureDrake\LaravelCrm\Models\SocialAccountHealth;
use VentureDrake\LaravelCrm\Services\ChannelIdentityService;
use VentureDrake\LaravelCrm\Services\ChannelVerificationService;
use VentureDrake\LaravelCrm\Services\EmailCrossWarmupService;
use VentureDrake\LaravelCrm\Services\SocialWarmupService;

test('EmailCrossWarmupService runs across all non-null teams when scheduled with null teamId and supports single-mailbox seed pool', function () {
    Http::fake([
        'https://api.resend.com/emails' => Http::response(['id' => 're_mt_warmup'], 200),
    ]);

    config()->set('laravel-crm.email_warmup_seed_pool', ['seed-warmup@alchemy-network.test']);

    // Team 10: 2 mailboxes -> internal cross-warmup
    EmailAccount::create([
        'team_id' => 10,
        'name' => 'Team 10 Inbox A',
        'from_email' => 'alice@alpha-team.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_t10_a'],
        'daily_limit' => 50,
        'is_active' => true,
    ]);
    EmailAccount::create([
        'team_id' => 10,
        'name' => 'Team 10 Inbox B',
        'from_email' => 'bob@beta-team.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_t10_b'],
        'daily_limit' => 50,
        'is_active' => true,
    ]);

    // Team 20: 1 mailbox -> falls back to seed pool
    EmailAccount::create([
        'team_id' => 20,
        'name' => 'Team 20 Solo Inbox',
        'from_email' => 'solo@gamma-team.test',
        'driver' => 'resend',
        'credentials' => ['api_key' => 're_t20_a'],
        'daily_limit' => 50,
        'is_active' => true,
    ]);

    $now = Carbon::parse('2026-12-19 10:00:00', 'UTC');
    $summary = app(EmailCrossWarmupService::class)->runCycle(null, $now);

    expect($summary['teams_processed'])->toBe(2);
    expect($summary['sent'])->toBe(3);
    expect($summary['failed'])->toBe(0);

    $seedLog = ChannelWarmupLog::withoutGlobalScopes()
        ->where('team_id', 20)
        ->where('action', ChannelWarmupLog::ACTION_CROSS_SEND)
        ->first();

    expect($seedLog)->not->toBeNull();
    expect($seedLog->metadata['seed_pool'] ?? false)->toBeTrue();
    expect($seedLog->metadata['to'] ?? null)->toBe('seed-warmup@alchemy-network.test');
});

test('ChannelWarmupTickCommand processes multi-tenant social warmup and identity scoring when run without --team', function () {
    $now = Carbon::parse('2026-12-19 10:00:00', 'UTC');
    Carbon::setTestNow($now);

    try {
        $social = SocialAccountHealth::create([
            'team_id' => 42,
            'platform' => 'linkedin',
            'account_key' => 'founder_42',
            'score' => 92,
            'status' => SocialAccountHealth::STATUS_HEALTHY,
            'warmup_enabled' => true,
            'warmup_stage' => 1,
            'warmup_started_at' => $now->copy()->subDays(6),
        ]);

        $warmupSvc = app(SocialWarmupService::class);
        for ($i = 0; $i < 5; $i++) {
            $warmupSvc->recordHumanEngagement('linkedin', 'founder_42', 42, ['source' => 'opportunity'], $now->copy()->subDays(1));
        }

        $exitCode = Artisan::call('laravelcrm:channel-warmup-tick');
        expect($exitCode)->toBe(0);

        expect($social->fresh()->warmup_stage)->toBe(2);
        $identity = ChannelIdentity::withoutGlobalScopes()->where('team_id', 42)->first();
        expect($identity)->not->toBeNull();
        expect($social->fresh()->channel_identity_id)->toBe($identity->id);
    } finally {
        Carbon::setTestNow();
    }
});

test('OpportunitiesIndex::markActed logs proof-of-human comment warmup into ChannelWarmupLog', function () {
    $this->actingAsUserWithPermissions([
        'view crm leads',
        'create crm leads',
    ]);

    $url = 'https://www.linkedin.com/feed/update/urn:li:activity:999';
    $opp = Opportunity::create([
        'platform' => 'linkedin',
        'external_id' => 'li-post-warmup-1',
        'source_url' => $url,
        'source_hash' => Opportunity::hashFor($url, null),
        'author_name' => 'Jane Founder',
        'title' => 'Scaling outbound without burning domains',
        'snippet' => 'Looking for tips on multichannel warmup.',
        'ai_draft' => 'Great point — pairing DNS checks with human commenting is key.',
        'status' => Opportunity::STATUS_NEW,
    ]);

    Livewire::test(OpportunitiesIndex::class)
        ->call('markActed', $opp->id);

    expect($opp->fresh()->status)->toBe(Opportunity::STATUS_ACTED);

    $log = ChannelWarmupLog::withoutGlobalScopes()
        ->where('channel_type', ChannelWarmupLog::TYPE_SOCIAL)
        ->where('action', ChannelWarmupLog::ACTION_HUMAN_COMMENT)
        ->first();

    expect($log)->not->toBeNull();
    expect($log->metadata['source'] ?? null)->toBe('opportunity');
    expect($log->metadata['opportunity_id'] ?? null)->toBe($opp->id);
});

test('ChannelVerificationService verifies social profiles via Treg, scores optimization consensus, caches 7d, and updates health score', function () {
    config()->set('laravel-crm.treg.token', 'treg_test_token');
    config()->set('laravel-crm.treg.base_url', 'https://treg.to');
    config()->set('laravel-crm.treg.max_cost_usd', '0.02');

    Http::fake([
        'https://treg.to/call/treg.linkedin.user.profile' => Http::response([
            'output' => [
                'full_name' => 'Muzi Khuzwayo',
                'public_identifier' => 'muzikayise',
                'headline' => 'Founder at Techfusion Automata — Building Autonomous Revenue & Reputation Systems',
                'profile_pic_url' => 'https://cdn.example.com/muzi.jpg',
                'followers_count' => 1420,
                'posts_count' => 28,
                'website' => 'https://techfusion-alchemy.xyz',
                'is_verified' => true,
            ],
            '_treg' => [
                'served_by' => 'crawl4ai.linkedin.user.profile',
            ],
        ], 200, [
            'X-Treg-Call-Id' => 'call_treg_123',
            'X-Treg-Cost-Micro' => '990',
        ]),
    ]);

    $social = SocialAccountHealth::create([
        'platform' => 'linkedin',
        'account_key' => 'muzikayise',
        'score' => 90,
        'status' => SocialAccountHealth::STATUS_HEALTHY,
    ]);

    $service = app(ChannelVerificationService::class);
    $first = $service->verifyAndAuditSocialAccount($social, 'https://www.linkedin.com/in/muzikayise');

    expect($first['ok'])->toBeTrue();
    expect($first['cached'])->toBeFalse();
    expect($first['status'])->toBe(SocialAccountHealth::VERIFICATION_VERIFIED);
    expect($first['optimization_score'])->toBe(100);
    expect($first['consensus']['grade'])->toBe('optimized');
    expect($first['cost_micro'])->toBe(990);

    $fresh = $social->fresh();
    expect($fresh->verification_status)->toBe(SocialAccountHealth::VERIFICATION_VERIFIED);
    expect($fresh->optimization_score)->toBe(100);
    expect($fresh->profile_url)->toBe('https://www.linkedin.com/in/muzikayise');
    expect($fresh->verified_at)->not->toBeNull();
    expect($fresh->score)->toBe(100); // 95 base + 5 verified/optimized bonus

    // Second call within 7 days uses cache and makes zero additional HTTP calls
    $second = $service->verifyAndAuditSocialAccount($fresh);
    expect($second['ok'])->toBeTrue();
    expect($second['cached'])->toBeTrue();
    expect($second['cost_micro'])->toBe(0);
    Http::assertSentCount(1);

    // Also verify ChannelHub Livewire action renders cleanly
    $this->actingAsUserWithPermissions([
        'view crm email-campaigns',
        'create crm email-campaigns',
        'edit crm email-campaigns',
        'view crm settings',
    ]);

    Livewire::test(ChannelHub::class)
        ->call('setTab', 'accounts')
        ->assertSee('verified')
        ->assertSee('100/100');
});

test('ChannelVerificationService penalizes not_found social profiles honestly', function () {
    config()->set('laravel-crm.treg.token', 'treg_test_token');
    config()->set('laravel-crm.treg.base_url', 'https://treg.to');

    Http::fake([
        'https://treg.to/call/treg.x.user.profile' => Http::response([
            'output' => [],
            '_treg' => ['served_by' => 'crawl4ai.x.user.profile'],
        ], 200),
    ]);

    $social = SocialAccountHealth::create([
        'platform' => 'x',
        'account_key' => 'ghost_handle_999',
        'score' => 95,
        'status' => SocialAccountHealth::STATUS_HEALTHY,
    ]);

    $result = app(ChannelVerificationService::class)->verifyAndAuditSocialAccount($social, '@ghost_handle_999');

    expect($result['ok'])->toBeFalse();
    expect($result['status'])->toBe(SocialAccountHealth::VERIFICATION_NOT_FOUND);
    expect($result['optimization_score'])->toBe(0);

    $fresh = $social->fresh();
    expect($fresh->verification_status)->toBe(SocialAccountHealth::VERIFICATION_NOT_FOUND);
    expect($fresh->score)->toBeLessThanOrEqual(75);
});
