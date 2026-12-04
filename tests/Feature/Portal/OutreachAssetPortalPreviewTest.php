<?php

use Illuminate\Support\Facades\File;
use VentureDrake\LaravelCrm\Models\OutreachAsset;

test('brand-logo.png serves the Techfusion Automata PNG logo publicly', function () {
    $this->get('/p/assets/brand-logo.png')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});

test('outreach asset portal emits Open Graph, X Card, and favicon meta tags and ignores crawler hits for view counts', function () {
    $tempPng = storage_path('app/outreach-assets/test-preview-'.uniqid().'.png');
    File::ensureDirectoryExists(dirname($tempPng));
    // 1x1 valid PNG
    File::put($tempPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

    try {
        $asset = OutreachAsset::create([
            'title' => 'Portugal Realty Speed-to-Lead Diagnostic',
            'slug' => 'portugal-realty-diagnostic',
            'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
            'phase_key' => 'phase_0_assessment',
            'phase_number' => 0,
            'engine' => 'property',
            'status' => OutreachAsset::STATUS_READY,
            'source' => OutreachAsset::SOURCE_AI_GENERATED,
            'content_json' => [
                'headline' => 'Portugal Realty — Sub-60s Cross-Border Lead Audit',
                'executive_summary' => 'Cross-border buyers enquire across time zones and book with the fastest agency on WhatsApp.',
                'image_path' => $tempPng,
            ],
            'rendered_html' => '<p>Diagnostic body</p>',
            'generated_at' => now(),
        ]);

        // 1. X/Twitter crawler fetches preview without incrementing view_count
        $botRes = $this->withHeaders(['User-Agent' => 'Twitterbot/1.0'])
            ->get('/p/assets/'.$asset->external_id);

        $botRes->assertOk()
            ->assertSee('rel="icon" type="image/png"', false)
            ->assertSee('/p/assets/brand-logo.png', false)
            ->assertSee('property="og:type" content="article"', false)
            ->assertSee('property="og:site_name" content="Techfusion Automata"', false)
            ->assertSee('property="og:title" content="Portugal Realty — Sub-60s Cross-Border Lead Audit — Techfusion Automata"', false)
            ->assertSee('property="og:image:type" content="image/png"', false)
            ->assertSee('property="og:image:width" content="1"', false)
            ->assertSee('property="og:image:height" content="1"', false)
            ->assertSee('name="twitter:card" content="summary_large_image"', false)
            ->assertSee('name="twitter:image" content="', false)
            ->assertSee('/p/assets/'.$asset->external_id.'/image', false);

        expect($asset->fresh()->view_count)->toBe(0)
            ->and($asset->fresh()->first_viewed_at)->toBeNull();

        // 2. Real browser request increments view_count
        $humanRes = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0'])
            ->get('/p/assets/'.$asset->external_id);

        $humanRes->assertOk();
        expect($asset->fresh()->view_count)->toBe(1)
            ->and($asset->fresh()->first_viewed_at)->not->toBeNull();
    } finally {
        if (File::exists($tempPng)) {
            File::delete($tempPng);
        }
    }
});

test('briefing-only asset without raster image falls back to brand-logo.png and twitter summary card', function () {
    $asset = OutreachAsset::create([
        'title' => '10-Minute Cross-Border Leak Fix Sheet',
        'slug' => 'cross-border-leak-fix',
        'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
        'phase_key' => 'phase_1_quick_fix',
        'phase_number' => 1,
        'engine' => 'property',
        'status' => OutreachAsset::STATUS_READY,
        'source' => OutreachAsset::SOURCE_AI_GENERATED,
        'content_json' => [
            'headline' => '10-Minute Cross-Border Leak Fix Sheet',
            'executive_summary' => 'Three immediate fixes any agency can apply in 10 minutes.',
        ],
        'rendered_html' => '<p>Fix sheet</p>',
        'generated_at' => now(),
    ]);

    $this->withHeaders(['User-Agent' => 'facebookexternalhit/1.1'])
        ->get('/p/assets/'.$asset->external_id)
        ->assertOk()
        ->assertSee('name="twitter:card" content="summary"', false)
        ->assertSee('property="og:image" content="', false)
        ->assertSee('/p/assets/brand-logo.png', false);

    expect($asset->fresh()->view_count)->toBe(0);
});
