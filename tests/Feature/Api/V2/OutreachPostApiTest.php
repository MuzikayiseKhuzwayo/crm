<?php

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\OutreachPosts\OutreachPostCreate;
use VentureDrake\LaravelCrm\Livewire\OutreachPosts\OutreachPostIndex;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

function postApiUser(): User
{
    return User::create([
        'name' => 'Outreach Post User',
        'email' => 'outreach-post-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => true,
    ]);
}

function postApiHeaders(User $user): array
{
    $token = $user->createToken('outreach-worker')->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

test('POST /crm/api/v2/outreach/posts/claim, complete, and fail execute full worker lifecycle', function () {
    $user = postApiUser();
    $headers = postApiHeaders($user);

    $post = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'body' => 'Shipping Wave 2 native auto-posting!',
        'media_urls' => ['https://cdn.example.com/banner.png'],
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinutes(5),
    ]);

    // Claim
    $claimResp = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/posts/claim', [
            'worker_id' => 'ext-worker-01',
            'account_key' => 'dubstrata',
            'platforms' => ['linkedin', 'x'],
        ]);

    $claimResp->assertOk()
        ->assertJsonPath('data.post_id', $post->external_id)
        ->assertJsonPath('data.platform', 'linkedin')
        ->assertJsonPath('data.media_urls.0', 'https://cdn.example.com/banner.png');

    $leaseToken = $claimResp->json('data.lease_token');
    expect($leaseToken)->toBeString()->not->toBeEmpty();

    // Complete with wrong lease token returns 409
    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/outreach/posts/{$post->external_id}/complete", [
            'lease_token' => 'wrong-token',
            'published_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:123',
        ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'invalid_lease_token');

    // Complete with valid lease token records published_url
    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/outreach/posts/{$post->external_id}/complete", [
            'lease_token' => $leaseToken,
            'published_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:123',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'published')
        ->assertJsonPath('data.published_url', 'https://www.linkedin.com/feed/update/urn:li:activity:123');

    // Create another post and test fail endpoint
    $post2 = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_SKOOL,
        'account_key' => 'dubstrata',
        'target_url' => 'https://www.skool.com/dubstrata',
        'title' => 'Weekly Digest',
        'body' => 'Body content',
        'status' => OutreachPost::STATUS_SCHEDULED,
        'scheduled_at' => now()->subMinute(),
    ]);

    $claim2 = $this->withHeaders($headers)
        ->postJson('/crm/api/v2/outreach/posts/claim', [
            'worker_id' => 'ext-worker-01',
            'account_key' => 'dubstrata',
        ])
        ->assertOk();

    $this->withHeaders($headers)
        ->postJson("/crm/api/v2/outreach/posts/{$post2->external_id}/fail", [
            'lease_token' => $claim2->json('data.lease_token'),
            'error_code' => 'composer_not_found',
            'error_message' => 'Could not locate Write something box',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.last_error_code', 'composer_not_found');
});

test('Livewire OutreachPostCreate schedules multi-platform posts with media and OutreachPostIndex lists them', function () {
    Storage::fake('public');
    Gate::before(fn () => true);

    $user = postApiUser();
    $this->actingAs($user);

    $fakeImage = UploadedFile::fake()->image('launch-card.png', 800, 600);

    Livewire::test(OutreachPostCreate::class)
        ->set('platforms', ['linkedin', 'x', 'skool'])
        ->set('account_key', 'dubstrata')
        ->set('brand_persona', 'dubstrata')
        ->set('target_url', 'https://www.skool.com/dubstrata')
        ->set('title', 'Wave 2 Launch')
        ->set('body', 'Multi-platform scheduled publishing is live.')
        ->set('thread_items', ['Tweet 2: Works with media too.'])
        ->set('media_uploads', [$fakeImage])
        ->set('status', OutreachPost::STATUS_SCHEDULED)
        ->call('save')
        ->assertHasNoErrors();

    expect(OutreachPost::count())->toBe(3);

    $xPost = OutreachPost::where('platform', 'x')->first();
    expect($xPost)->not->toBeNull();
    expect($xPost->thread_items)->toBe(['Tweet 2: Works with media too.']);
    expect($xPost->media_urls)->toBeArray()->toHaveCount(1);
    expect($xPost->title)->toBeNull();

    $skoolPost = OutreachPost::where('platform', 'skool')->first();
    expect($skoolPost->title)->toBe('Wave 2 Launch');
    expect($skoolPost->thread_items)->toBeNull();

    Livewire::test(OutreachPostIndex::class)
        ->assertSee('Multi-platform scheduled publishing is live.')
        ->assertSee('Wave 2 Launch');
});

test('POST /crm/api/v2/outreach/posts/claim accepts 3600s Co-Pilot lease_seconds', function () {
    $user = postApiUser();

    $this->actingAs($user, 'sanctum')
        ->postJson('/crm/api/v2/outreach/posts/claim', [
            'worker_id' => 'copilot-worker-1',
            'account_key' => 'techfusion_automata',
            'platforms' => ['linkedin', 'x', 'instagram'],
            'lease_seconds' => 3600,
        ])
        ->assertOk()
        ->assertJsonPath('data', null);
});
