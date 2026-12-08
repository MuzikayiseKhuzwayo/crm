<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\OutreachPosts\OutreachPostCreate;
use VentureDrake\LaravelCrm\Livewire\OutreachPosts\OutreachPostIndex;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\OutreachPost;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Post UI Admin',
        'email' => 'post_ui_'.Str::random(6).'@example.com',
        'crm_access' => 1,
    ]);

    $this->actingAs($this->user);
});

it('creates multi-platform scheduled posts with brand persona, thread items, and media uploads', function () {
    Storage::fake('public');

    $image = UploadedFile::fake()->image('launch-slide.png', 1080, 1080);

    Livewire::test(OutreachPostCreate::class)
        ->set('platforms', [
            LinkedinCampaign::PLATFORM_LINKEDIN,
            LinkedinCampaign::PLATFORM_SKOOL,
            LinkedinCampaign::PLATFORM_X,
        ])
        ->set('brand_persona', LinkedinCampaign::PERSONA_DUBSTRATA)
        ->set('account_key', 'dubstrata-main')
        ->set('target_url', 'https://www.skool.com/dubstrata-lab')
        ->set('title', 'Wave 2 Launch Notes')
        ->set('body', 'Automated native publishing from CRM.')
        ->call('addThreadItem')
        ->set('thread_items.0', 'Second tweet in the thread.')
        ->set('media_uploads', [$image])
        ->set('media_urls_text', "https://cdn.example.com/extra.png\nnot-a-url")
        ->set('status', OutreachPost::STATUS_SCHEDULED)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('laravel-crm.outreach-posts.index'));

    $posts = OutreachPost::orderBy('id')->get();
    expect($posts)->toHaveCount(3);

    $liPost = $posts->firstWhere('platform', 'linkedin');
    $skoolPost = $posts->firstWhere('platform', 'skool');
    $xPost = $posts->firstWhere('platform', 'x');

    expect($liPost->title)->toBeNull()
        ->and($liPost->thread_items)->toBeNull()
        ->and($liPost->media_urls)->toHaveCount(2)
        ->and($skoolPost->title)->toBe('Wave 2 Launch Notes')
        ->and($skoolPost->target_url)->toBe('https://www.skool.com/dubstrata-lab')
        ->and($xPost->thread_items)->toBe(['Second tweet in the thread.'])
        ->and($xPost->brand_persona)->toBe(LinkedinCampaign::PERSONA_DUBSTRATA)
        ->and($xPost->account_key)->toBe('dubstrata-main');
});

it('filters, retries, displays live published URLs, and deletes posts in OutreachPostIndex', function () {
    $published = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        'account_key' => 'dubstrata',
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'body' => 'Published launch announcement',
        'status' => OutreachPost::STATUS_PUBLISHED,
        'published_url' => 'https://www.linkedin.com/feed/update/urn:li:activity:777/',
        'published_at' => now(),
    ]);

    $failed = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'techfusion',
        'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
        'body' => 'Failed thread post',
        'status' => OutreachPost::STATUS_FAILED,
        'attempt_count' => 3,
        'last_error_code' => 'transient_dom_error',
        'last_error_message' => 'Composer timed out',
    ]);

    Livewire::test(OutreachPostIndex::class)
        ->assertSee('Published launch announcement')
        ->assertSee('https://www.linkedin.com/feed/update/urn:li:activity:777/')
        ->assertSee('Failed thread post')
        ->set('platform', LinkedinCampaign::PLATFORM_X)
        ->assertSee('Failed thread post')
        ->assertDontSee('Published launch announcement')
        ->call('retry', $failed->external_id);

    $retried = $failed->fresh();
    expect($retried->status)->toBe(OutreachPost::STATUS_SCHEDULED)
        ->and($retried->attempt_count)->toBe(0)
        ->and($retried->last_error_code)->toBeNull();

    Livewire::test(OutreachPostIndex::class)
        ->call('delete', $published->external_id);

    expect(OutreachPost::find($published->id))->toBeNull();
});

it('renders outreach posts index and create routes with the CRM layout and a single sidebar link', function () {
    $this->withoutVite();

    $indexResponse = $this->get(route('laravel-crm.outreach-posts.index'));
    $indexResponse->assertOk()
        ->assertSee('Multi-Platform Native Posting Queue');

    $indexUrl = url(route('laravel-crm.outreach-posts.index'));
    expect(substr_count($indexResponse->getContent(), 'href="'.$indexUrl.'"'))->toBe(1);

    $this->get(route('laravel-crm.outreach-posts.create'))
        ->assertOk()
        ->assertSee('Schedule Native Post');
});

it('opens full post details and thread items in OutreachPostIndex modal and saves edits', function () {
    $post = OutreachPost::create([
        'platform' => LinkedinCampaign::PLATFORM_X,
        'account_key' => 'default',
        'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
        'body' => 'Exchange orderbooks are anonymous. Benchmarking binary strikes against Deribit DVOL isolates real dislocations.',
        'thread_items' => [
            'Tweet 2 with verifiable Polygon audit data.',
            'Full note at https://dubstrata.com',
        ],
        'status' => OutreachPost::STATUS_DRAFT,
    ]);

    Livewire::test(OutreachPostIndex::class)
        ->call('openPost', $post->external_id)
        ->assertSet('showPostModal', true)
        ->assertSet('editBody', $post->body)
        ->assertSet('editThreadItems', [
            'Tweet 2 with verifiable Polygon audit data.',
            'Full note at https://dubstrata.com',
        ])
        ->set('editBody', 'Updated root tweet without hype or exclamation marks.')
        ->set('editThreadItems.0', 'Updated second tweet in the thread.')
        ->set('editStatus', OutreachPost::STATUS_SCHEDULED)
        ->call('saveEditedPost')
        ->assertHasNoErrors()
        ->assertSet('showPostModal', false);

    $fresh = $post->fresh();
    expect($fresh->body)->toBe('Updated root tweet without hype or exclamation marks.')
        ->and($fresh->thread_items)->toBe([
            'Updated second tweet in the thread.',
            'Full note at https://dubstrata.com',
        ])
        ->and($fresh->status)->toBe(OutreachPost::STATUS_SCHEDULED);
});
