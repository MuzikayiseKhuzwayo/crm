<?php

use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\ExtensionContactController;
use VentureDrake\LaravelCrm\Livewire\Extension\ExtensionHub;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Person;

it('classifies a backfilled profile as a non-lead Contact without creating a Lead', function () {
    $controller = app(ExtensionContactController::class);
    $request = \Illuminate\Http\Request::create('/crm/api/v2/outreach/contacts/classify', 'POST', [
        'platform' => 'linkedin',
        'profile_url' => 'https://www.linkedin.com/in/peer-founder',
        'author_name' => 'Thabo Mokoena',
        'classification' => 'contact',
        'note' => 'Met at conference — keep as warm network contact, not a sales lead.',
    ]);

    $response = $controller->classify($request);
    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(201)
        ->and($payload['data']['classification'])->toBe('contact')
        ->and($payload['data']['person_id'])->not->toBeNull()
        ->and($payload['data']['lead_id'])->toBeNull()
        ->and(Person::withoutGlobalScopes()->find($payload['data']['person_id'])->first_name)->toBe('Thabo')
        ->and(Lead::withoutGlobalScopes()->count())->toBe(0);
});

it('classifies a high-intent profile as a Lead and links it to a Contact', function () {
    $controller = app(ExtensionContactController::class);
    $request = \Illuminate\Http\Request::create('/crm/api/v2/outreach/contacts/classify', 'POST', [
        'platform' => 'reddit',
        'profile_url' => 'https://www.reddit.com/user/growth_lead',
        'author_name' => 'Jordan Lee',
        'classification' => 'lead',
        'post_url' => 'https://www.reddit.com/r/sales/comments/xyz',
        'note' => 'Asked for multichannel warmup automation.',
    ]);

    $response = $controller->classify($request);
    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(201)
        ->and($payload['data']['classification'])->toBe('lead')
        ->and($payload['data']['person_id'])->not->toBeNull()
        ->and($payload['data']['lead_id'])->not->toBeNull()
        ->and(Lead::withoutGlobalScopes()->find($payload['data']['lead_id'])->person_id)->toBe($payload['data']['person_id']);
});

it('drafts mode-and-size-aware comments via Cloudflare Workers AI', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_ext');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_ext');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_ext/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
                'response' => 'Strong take — warming up social accounts in stages beats blasting cold volume every time.',
            ],
        ], 200),
    ]);

    $controller = app(ExtensionContactController::class);
    $request = \Illuminate\Http\Request::create('/crm/api/v2/outreach/copilot/draft', 'POST', [
        'platform' => 'linkedin',
        'post_text' => 'Why most LinkedIn outreach gets accounts restricted in week one.',
        'post_author' => 'Founder Jane',
        'mode' => 'authority',
        'size' => 'micro',
    ]);

    $response = $controller->draftComment($request);
    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['data']['mode'])->toBe('authority')
        ->and($payload['data']['size'])->toBe('micro')
        ->and($payload['data']['draft'])->toContain('warming up social accounts');
});

it('applies voice_profile, guardrails, and nullable post_text fallback in draftComment', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_ext2');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_ext2');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_ext2/ai/run/*' => Http::response([
            'success' => true,
            'result' => [
                'model' => '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
                'response' => 'Most teams burn domains in week one by skipping warmup stages.',
            ],
        ], 200),
    ]);

    $controller = app(ExtensionContactController::class);
    $request = \Illuminate\Http\Request::create('/crm/api/v2/outreach/copilot/draft', 'POST', [
        'platform' => 'x',
        'post_url' => 'https://x.com/founder/status/123',
        'custom_instruction' => 'Point out why domain warmup matters.',
        'mode' => 'contrarian',
        'size' => 'micro',
        'mode_instruction' => 'Challenge conventional cold volume advice politely.',
        'voice_profile' => [
            'name' => 'Muzi',
            'role' => 'Founder',
            'tone' => 'Direct and concise',
            'voice_samples' => ['Volume without deliverability is just noise.'],
        ],
        'guardrails' => [
            'banned_openers' => ['Great post!'],
            'banned_words' => ['delve', 'synergy'],
            'no_hashtags' => true,
            'no_emojis' => true,
            'no_em_dashes' => true,
            'lowercase_only_on_x' => true,
            'max_sentences' => 2,
        ],
    ]);

    $response = $controller->draftComment($request);
    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['data']['draft'])->toContain('warmup stages');

    Http::assertSent(function ($req) {
        $body = json_encode($req->data());
        return str_contains($body, 'Great post!')
            && str_contains($body, 'delve, synergy')
            && str_contains($body, 'Direct and concise')
            && str_contains($body, 'casual lowercase only');
    });
});

it('routes multimodal post images to Llama 4 Scout vision and logs warming comment touchpoints as CRM Contacts', function () {
    config()->set('laravel-crm.alchemy_ai.cloudflare.account_id', 'acc_vis');
    config()->set('laravel-crm.alchemy_ai.cloudflare.api_token', 'tok_vis');

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acc_vis/ai/run/@cf/meta/llama-4-scout-17b-16e-instruct' => Http::response([
            'success' => true,
            'result' => [
                'choices' => [
                    ['message' => ['content' => 'That 42% reply drop after week 3 matches what we see when warmup caps are skipped.']],
                ],
            ],
        ], 200),
    ]);

    $controller = app(ExtensionContactController::class);
    $draftReq = \Illuminate\Http\Request::create('/crm/api/v2/outreach/copilot/draft', 'POST', [
        'platform' => 'linkedin',
        'post_text' => 'Here is our Q4 cold email benchmark chart.',
        'top_comments' => ['Interesting numbers on open rates.'],
        'images' => [
            [
                'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=',
                'mime_type' => 'image/png',
            ],
        ],
        'mode' => 'authority',
        'size' => 'micro',
    ]);

    $draftRes = $controller->draftComment($draftReq);
    $draftPayload = $draftRes->getData(true);

    expect($draftRes->getStatusCode())->toBe(200)
        ->and($draftPayload['data']['images_used'])->toBe(1)
        ->and($draftPayload['data']['draft'])->toContain('42% reply drop');

    $touchReq = \Illuminate\Http\Request::create('/crm/api/v2/outreach/copilot/touchpoint', 'POST', [
        'platform' => 'linkedin',
        'post_url' => 'https://www.linkedin.com/posts/sarah-founder_q4-benchmarks',
        'post_author' => 'Sarah Founder',
        'post_author_url' => 'https://www.linkedin.com/in/sarah-founder',
        'post_excerpt' => 'Here is our Q4 cold email benchmark chart.',
        'comment_text' => $draftPayload['data']['draft'],
        'mode' => 'authority',
        'size' => 'micro',
        'images_used' => 1,
    ]);

    $touchRes = $controller->logTouchpoint($touchReq);
    $touchPayload = $touchRes->getData(true);

    expect($touchRes->getStatusCode())->toBe(201)
        ->and($touchPayload['data']['status'])->toBe('contact_warming')
        ->and($touchPayload['data']['person_id'])->not->toBeNull()
        ->and($touchPayload['data']['activity_id'])->not->toBeNull()
        ->and(\VentureDrake\LaravelCrm\Models\OutreachActivity::withoutGlobalScopes()->find($touchPayload['data']['activity_id'])->body)->toContain('42% reply drop');
});

it('renders ExtensionHub with bundled Alchemy Companion zip package', function () {
    Livewire::test(ExtensionHub::class)
        ->assertSee('Alchemy Companion Extension')
        ->assertSee('Download .zip')
        ->assertSee('v3.0.0')
        ->assertSee('Comment Outreach (8 Modes');
});
