<?php

use Illuminate\Support\Facades\File;
use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\LeadStatus;
use VentureDrake\LaravelCrm\Models\LinkedinCampaign;
use VentureDrake\LaravelCrm\Models\LinkedinCampaignRecipient;
use VentureDrake\LaravelCrm\Models\OutreachAsset;
use VentureDrake\LaravelCrm\Models\OutreachAssetEvent;
use VentureDrake\LaravelCrm\Services\Ai\OutreachLlmClient;
use VentureDrake\LaravelCrm\Services\LinkedinMessageRenderer;
use VentureDrake\LaravelCrm\Services\OutreachAnalyticsService;

beforeEach(function () {
    if (! LeadStatus::query()->where('id', 1)->exists()) {
        LeadStatus::query()->insert([
            'id' => 1,
            'name' => 'New',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

test('asset popup modal is campaign-dependent across briefing, PNG, and PDF modes', function () {
    $tempPng = storage_path('app/outreach-assets/test-modal-'.uniqid().'.png');
    $tempPdf = storage_path('app/outreach-assets/test-modal-'.uniqid().'.pdf');
    File::ensureDirectoryExists(dirname($tempPng));
    File::put($tempPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    File::put($tempPdf, '%PDF-1.4 test');

    try {
        $campaign = LinkedinCampaign::create([
            'external_id' => Uuid::uuid4()->toString(),
            'name' => 'Portugal Property Q4',
            'platform' => LinkedinCampaign::PLATFORM_INSTAGRAM,
            'brand_persona' => LinkedinCampaign::PERSONA_TECHFUSION_AUTOMATA,
            'reply_booking_url' => 'https://cal.com/techfusion/property-walkthrough',
            'asset_modal_eyebrow' => 'WAIT — BEFORE YOU BOOST ANOTHER REEL',
            'asset_modal_hook' => 'Stop boosting Instagram reels until your WhatsApp reply takes under 60 seconds.',
            'asset_modal_body' => 'Custom campaign explanation on why this diagnostic matters right now.',
            'asset_modal_cta' => 'Reserve Campaign Walkthrough',
            'asset_modal_reassurance' => 'Zero pitch · Live WhatsApp audit included',
            'asset_modal_delay_seconds' => 6,
        ]);

        $briefingAsset = OutreachAsset::create([
            'title' => 'Shared Briefing Asset',
            'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
            'phase_key' => 'phase_1_quick_fix',
            'phase_number' => 1,
            'engine' => 'general',
            'status' => OutreachAsset::STATUS_READY,
            'rendered_html' => '<p>Checklist body</p>',
            'generated_at' => now(),
        ]);

        $pngAsset = OutreachAsset::create([
            'title' => 'Shared PNG Visual Asset',
            'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
            'phase_key' => 'phase_2_attribution_benchmark',
            'phase_number' => 2,
            'engine' => 'general',
            'status' => OutreachAsset::STATUS_READY,
            'content_json' => ['image_path' => $tempPng],
            'generated_at' => now(),
        ]);

        $pdfAsset = OutreachAsset::create([
            'title' => 'Shared PDF Asset',
            'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
            'phase_key' => 'phase_3_intake_blueprint',
            'phase_number' => 3,
            'engine' => 'general',
            'status' => OutreachAsset::STATUS_READY,
            'pdf_path' => $tempPdf,
            'generated_at' => now(),
        ]);

        foreach ([$briefingAsset, $pngAsset, $pdfAsset] as $asset) {
            $res = $this->get('/p/assets/'.$asset->external_id.'?c='.$campaign->external_id.'&src=instagram');
            $res->assertOk()
                ->assertSee('id="tf-booking-modal"', false)
                ->assertSee('WAIT — BEFORE YOU BOOST ANOTHER REEL')
                ->assertSee('Stop boosting Instagram reels until your WhatsApp reply takes under 60 seconds.')
                ->assertSee('Custom campaign explanation on why this diagnostic matters right now.')
                ->assertSee('Reserve Campaign Walkthrough')
                ->assertSee('Zero pitch · Live WhatsApp audit included')
                ->assertSee('https://cal.com/techfusion/property-walkthrough')
                ->assertSee('var delayMs = 6000;', false);
        }

        // Dubstrata persona campaign uses Dubstrata anti-selling defaults and branding
        $dubstrataCampaign = LinkedinCampaign::create([
            'external_id' => Uuid::uuid4()->toString(),
            'name' => 'Dubstrata Quant Desk',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'brand_persona' => LinkedinCampaign::PERSONA_DUBSTRATA,
            'reply_booking_url' => 'https://cal.com/dubstrata/technical-walkthrough',
        ]);

        $dubRes = $this->get('/p/assets/'.$briefingAsset->external_id.'?c='.$dubstrataCampaign->external_id);
        $dubRes->assertOk()
            ->assertSee('Dubstrata')
            ->assertSee('bi-temporal zero-lookahead Parquet schema')
            ->assertSee('https://cal.com/dubstrata/technical-walkthrough');
    } finally {
        File::delete($tempPng);
        File::delete($tempPdf);
    }
});

test('asset portal tracks entry source, accurate PNG/PDF downloads, client interactions, and analytics rollups', function () {
    $tempPng = storage_path('app/outreach-assets/test-track-'.uniqid().'.png');
    $tempPdf = storage_path('app/outreach-assets/test-track-'.uniqid().'.pdf');
    File::ensureDirectoryExists(dirname($tempPng));
    File::put($tempPng, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    File::put($tempPdf, '%PDF-1.4 test');

    try {
        $lead = Lead::create([
            'external_id' => Uuid::uuid4()->toString(),
            'title' => 'Apex Dental - Founder',
            'lead_status_id' => 1,
        ]);

        $campaign = LinkedinCampaign::create([
            'external_id' => Uuid::uuid4()->toString(),
            'name' => 'Dental LinkedIn Outbound',
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
        ]);

        $recipient = LinkedinCampaignRecipient::create([
            'external_id' => Uuid::uuid4()->toString(),
            'linkedin_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'platform' => LinkedinCampaign::PLATFORM_LINKEDIN,
            'linkedin_url' => 'https://www.linkedin.com/in/apex-dental/',
        ]);

        $asset = OutreachAsset::create([
            'lead_id' => $lead->id,
            'linkedin_campaign_id' => $campaign->id,
            'title' => 'Apex Dental Speed-to-Lead Audit',
            'slug' => 'apex-dental-audit',
            'campaign_track' => OutreachAsset::TRACK_OUTREACH_7_PHASE,
            'phase_key' => 'phase_0_assessment',
            'phase_number' => 0,
            'engine' => 'dental',
            'status' => OutreachAsset::STATUS_READY,
            'content_json' => ['image_path' => $tempPng],
            'pdf_path' => $tempPdf,
            'rendered_html' => '<p>Dental briefing</p>',
            'generated_at' => now(),
        ]);

        // 1. Outbound message renderer appends ?c=...&r=...&src=linkedin
        $renderer = new LinkedinMessageRenderer;
        $vars = $renderer->extractVariables($recipient);
        expect($vars['asset_url'])
            ->toContain('/p/assets/'.$asset->external_id)
            ->toContain('c='.$campaign->external_id)
            ->toContain('r='.$recipient->external_id)
            ->toContain('src=linkedin');

        // 2. Page view logs structured page_view event with source, UTM, referrer, and campaign attribution
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148',
            'Referer' => 'https://www.linkedin.com/messaging/thread/123/',
        ])->get('/p/assets/'.$asset->external_id.'?c='.$campaign->external_id.'&r='.$recipient->external_id.'&src=linkedin&utm_campaign=dental-q4')
            ->assertOk();

        $viewEvent = OutreachAssetEvent::where('outreach_asset_id', $asset->id)
            ->where('event_type', OutreachAssetEvent::EVENT_PAGE_VIEW)
            ->first();
        expect($viewEvent)->not->toBeNull()
            ->and($viewEvent->linkedin_campaign_id)->toBe($campaign->id)
            ->and($viewEvent->linkedin_campaign_recipient_id)->toBe($recipient->id)
            ->and($viewEvent->source)->toBe('linkedin')
            ->and($viewEvent->referrer_host)->toBe('linkedin.com')
            ->and($viewEvent->utm_campaign)->toBe('dental-q4')
            ->and($viewEvent->device_type)->toBe('mobile');

        // 3. Inline <img> fetch does NOT increment download_count; ?download=1 DOES
        $this->get('/p/assets/'.$asset->external_id.'/image')->assertOk();
        expect($asset->fresh()->download_count)->toBe(0);

        $this->get('/p/assets/'.$asset->external_id.'/image?download=1&c='.$campaign->external_id)
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="apex-dental-audit.png"');
        expect($asset->fresh()->download_count)->toBe(1);

        // 4. Inline PDF iframe (?inline=1) does NOT increment download_count; direct download DOES
        $this->get('/p/assets/'.$asset->external_id.'/pdf?inline=1')->assertOk();
        expect($asset->fresh()->download_count)->toBe(1);

        $this->get('/p/assets/'.$asset->external_id.'/pdf?c='.$campaign->external_id)
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="apex-dental-audit.pdf"');
        expect($asset->fresh()->download_count)->toBe(2);

        // 5. Client beacon endpoint logs interactions and rejects invalid event types
        $eventsEndpoint = '/p/assets/'.$asset->external_id.'/events';
        $this->postJson($eventsEndpoint, ['event_type' => 'not_real'])->assertStatus(422);

        foreach ([
            ['event_type' => OutreachAssetEvent::EVENT_SCROLL, 'event_value' => 75],
            ['event_type' => OutreachAssetEvent::EVENT_DWELL, 'event_value' => 42],
            ['event_type' => OutreachAssetEvent::EVENT_COPY_TEXT],
            ['event_type' => OutreachAssetEvent::EVENT_MODAL_SHOWN, 'metadata' => ['trigger' => 'auto']],
            ['event_type' => OutreachAssetEvent::EVENT_CTA_CLICK, 'metadata' => ['placement' => 'modal']],
        ] as $payload) {
            $this->postJson($eventsEndpoint, array_merge($payload, [
                'visitor_id' => 'v_test_visitor_1',
                'c' => $campaign->external_id,
                'r' => $recipient->external_id,
                'src' => 'linkedin',
            ]))->assertNoContent();
        }

        // 6. OutreachAnalyticsService summarizes all asset engagement metrics
        $analytics = new OutreachAnalyticsService(app(OutreachLlmClient::class));
        $summary = $analytics->summary(['include_ai_health' => false, 'include_charts' => false]);
        $eng = $summary['asset_engagement'];

        expect($eng['totals']['views'])->toBe(1)
            ->and($eng['totals']['downloads'])->toBe(2)
            ->and($eng['totals']['saves_and_copies'])->toBe(1)
            ->and($eng['totals']['deep_reads'])->toBe(1)
            ->and($eng['totals']['avg_dwell_seconds'])->toBe(42)
            ->and($eng['totals']['modal_shown'])->toBe(1)
            ->and($eng['totals']['cta_clicks'])->toBe(1)
            ->and($eng['totals']['cta_rate_pct'])->toBe(100.0)
            ->and($eng['by_source'][0]['source'])->toBe('linkedin')
            ->and($eng['top_assets'][0]['title'])->toBe('Apex Dental Speed-to-Lead Audit');
    } finally {
        File::delete($tempPng);
        File::delete($tempPdf);
    }
});
