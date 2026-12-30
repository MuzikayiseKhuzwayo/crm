<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\ExtensionContactController;
use VentureDrake\LaravelCrm\Livewire\OutreachPosts\OutreachBrandVoiceManager;
use VentureDrake\LaravelCrm\Services\Ai\CommentDraftingEngine;
use VentureDrake\LaravelCrm\Services\OutreachBrandVoiceService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

it('injects commenting principles, server-side mode instructions, and CRM Voice DNA samples into draftComment', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_dna');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_dna');

    $user = User::create([
        'name' => 'Voice DNA Founder',
        'email' => 'voicedna_'.Str::random(6).'@example.com',
        'crm_access' => 1,
    ]);
    $this->actingAs($user);
    Gate::before(fn () => true);

    Livewire::test(OutreachBrandVoiceManager::class)
        ->set('new_profile_name', 'Founder Personal')
        ->call('createProfile')
        ->assertSet('brand_persona', 'founder_personal')
        ->set('positioning', 'We help B2B ops teams eliminate manual lead handoff delays.')
        ->set('voice_rules', 'First-person operator voice. Crisp sentences, concrete bottlenecks.')
        ->set('gold_examples', [
            'Most deals do not die in the pitch, they die in the 14-hour gap before anyone replies.',
        ])
        ->call('save');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_dna/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
                'response' => 'Great post! **Most handoffs break** overnight — not because of tools, but because nobody owns the first 15 minutes. #ops 🚀',
            ],
        ], 200),
    ]);

    $controller = app(ExtensionContactController::class);
    $req = Request::create('/crm/api/v2/outreach/copilot/draft', 'POST', [
        'platform' => 'linkedin',
        'post_text' => 'New leads sitting in an inbox overnight or briefs waiting for sign-off slow down every team.',
        'post_author' => 'Ops Leader',
        'mode' => 'authority',
        'size' => 'medium',
    ]);

    $res = $controller->draftComment($req);
    $payload = $res->getData(true);

    expect($res->getStatusCode())->toBe(200)
        ->and($payload['data']['voice_persona'])->toBe('founder_personal')
        ->and($payload['data']['draft'])->not->toContain('Great post')
        ->and($payload['data']['draft'])->not->toContain('**')
        ->and($payload['data']['draft'])->not->toContain('—')
        ->and($payload['data']['draft'])->not->toContain('#ops')
        ->and($payload['data']['draft'])->not->toContain('🚀')
        ->and($payload['data']['draft'])->toContain('Most handoffs break');

    Http::assertSent(function ($request) {
        $body = json_encode($request->data());

        return str_contains($body, 'PRINCIPLES OF EFFECTIVE COMMENTING')
            && str_contains($body, 'ZERO BOOK-REPORT VOICE')
            && str_contains($body, '14-hour gap before anyone replies')
            && str_contains($body, 'STRICT NON-PROMOTION RULE');
    });
});

it('drafts a conversational Panoski paired DM grounded in workspace context', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_dm');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_dm');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_dm/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
                'response' => '"Hey Alex, saw you are comparing outbound warmup tools. I built Alchemy to handle cross-warmup and DNS guards automatically. Want to try it out?"',
            ],
        ], 200),
    ]);

    $result = app(CommentDraftingEngine::class)->draftPairedDm([
        'platform' => 'reddit',
        'post_author' => 'u/alex_founder',
        'post_text' => 'Looking for the best alternative to Smartlead for email warmup.',
    ]);

    expect($result['draft'])->toStartWith('Hey Alex,')
        ->and($result['draft'])->not->toStartWith('"')
        ->and($result['draft'])->toContain('Want to try it out?');
});

it('supports creating and listing custom workspace voice profiles without breaking canonical defaults', function () {
    $service = app(OutreachBrandVoiceService::class);
    $service->saveProfile('custom_founder', [
        'display_name' => 'Custom Founder',
        'positioning' => 'Operational automation for agencies.',
        'voice_rules' => 'Direct and concise.',
        'gold_examples' => ['Speed to lead beats clever copywriting every single time.'],
    ], 42);

    $profiles = $service->listProfilesForWorkspace(42);
    $ids = array_column($profiles, 'id');

    expect($ids)->toContain('custom_founder')
        ->and($ids)->toContain('techfusion_automata')
        ->and($ids)->not->toContain('dubstrata');

    $active = $service->getActiveProfile(42);
    expect($active['brand_persona'])->toBe('custom_founder')
        ->and($active['gold_examples'])->toContain('Speed to lead beats clever copywriting every single time.');
});
