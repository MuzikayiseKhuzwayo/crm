<?php

use Illuminate\Support\Facades\Route;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\AuthController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\AutomationController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\CloserReplyDraftController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\DealController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\DeliveryController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\FeatureController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\InvoiceController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\LeadController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\ExtensionContactController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\LinkedinOutreachController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\MonitorController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OrderController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OrganizationController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OutreachAnalyticsController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OutreachAssetController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OutreachBackfillController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OutreachDiscoveryController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OutreachIngestController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OutreachPostController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\OutreachReplyDraftController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\PersonController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\PreCallBookingController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\ProductController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\PurchaseOrderController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\QuoteController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\TaskController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\WhopProvisionController;

/*
 * Laravel CRM API routes (v2).
 *
 * This file is loaded by LaravelCrmServiceProvider::registerRoutes() under
 * the `crm/api/v2` prefix with the `api`, `laravel-crm.api.json`, and
 * `throttle:laravel-crm-api` middleware applied. Authenticated routes layer
 * `auth:sanctum`, `crm-api`, and `laravel-crm.api.team` on top.
 */

Route::post('auth/token', [AuthController::class, 'issueToken'])
    ->middleware('throttle:6,1')
    ->name('laravel-crm.api.v2.auth.token.issue');

// Internal Whop -> Alchemy tenant provisioning endpoints (Bearer secret guarded)
Route::post('internal/whop/provision', [WhopProvisionController::class, 'provision'])
    ->middleware('throttle:60,1')
    ->name('laravel-crm.api.v2.internal.whop.provision');
Route::post('internal/whop/resend', [WhopProvisionController::class, 'resend'])
    ->middleware('throttle:10,1')
    ->name('laravel-crm.api.v2.internal.whop.resend');

// Allow unauthenticated CORS preflight for Chrome extension outreach clients.
Route::options('linkedin/{any}', fn () => response('', 204))
    ->where('any', '.*')
    ->name('laravel-crm.api.v2.linkedin.cors.preflight');
Route::options('outreach/{any}', fn () => response('', 204))
    ->where('any', '.*')
    ->name('laravel-crm.api.v2.outreach.cors.preflight');

Route::middleware(['auth:sanctum', 'crm-api', 'laravel-crm.api.team'])->group(function () {
    Route::get('auth/me', [AuthController::class, 'me'])
        ->name('laravel-crm.api.v2.auth.me');

    Route::delete('auth/token', [AuthController::class, 'revokeToken'])
        ->name('laravel-crm.api.v2.auth.token.revoke');

    Route::apiResource('leads', LeadController::class)
        ->names('laravel-crm.api.v2.leads')
        ->scoped(['lead' => 'external_id']);

    Route::apiResource('products', ProductController::class)
        ->names('laravel-crm.api.v2.products')
        ->scoped(['product' => 'external_id']);

    Route::apiResource('organizations', OrganizationController::class)
        ->names('laravel-crm.api.v2.organizations')
        ->scoped(['organization' => 'external_id']);

    Route::apiResource('people', PersonController::class)
        ->parameters(['people' => 'person'])
        ->names('laravel-crm.api.v2.people')
        ->scoped(['person' => 'external_id']);

    Route::apiResource('deals', DealController::class)
        ->names('laravel-crm.api.v2.deals')
        ->scoped(['deal' => 'external_id']);

    Route::apiResource('quotes', QuoteController::class)
        ->names('laravel-crm.api.v2.quotes')
        ->scoped(['quote' => 'external_id']);

    Route::apiResource('orders', OrderController::class)
        ->names('laravel-crm.api.v2.orders')
        ->scoped(['order' => 'external_id']);

    Route::apiResource('invoices', InvoiceController::class)
        ->names('laravel-crm.api.v2.invoices')
        ->scoped(['invoice' => 'external_id']);

    Route::apiResource('tasks', TaskController::class)
        ->names('laravel-crm.api.v2.tasks')
        ->scoped(['task' => 'external_id']);

    Route::apiResource('deliveries', DeliveryController::class)
        ->names('laravel-crm.api.v2.deliveries')
        ->scoped(['delivery' => 'external_id']);

    Route::apiResource('purchase-orders', PurchaseOrderController::class)
        ->names('laravel-crm.api.v2.purchase-orders')
        ->scoped(['purchase_order' => 'external_id']);

    Route::apiResource('features', FeatureController::class)
        ->names('laravel-crm.api.v2.features')
        ->scoped(['feature' => 'external_id']);

    Route::apiResource('monitors', MonitorController::class)
        ->names('laravel-crm.api.v2.monitors')
        ->scoped(['monitor' => 'external_id']);

    // Automation & Operational Bridge APIs
    Route::post('automations/sync-lead-stages', [AutomationController::class, 'syncLeadStages'])
        ->name('laravel-crm.api.v2.automations.sync-lead-stages');
    Route::post('automations/generate-playbook-tasks', [AutomationController::class, 'generatePlaybookTasks'])
        ->name('laravel-crm.api.v2.automations.generate-playbook-tasks');
    Route::get('system/health', [AutomationController::class, 'health'])
        ->name('laravel-crm.api.v2.system.health');
    Route::post('system/ai-provider', [AutomationController::class, 'setAiProvider'])
        ->name('laravel-crm.api.v2.system.ai-provider');

    // LinkedIn Outreach Extension APIs (100% backward-compatible alias, defaults to platform=linkedin, account_key=default)
    Route::get('linkedin/status', [LinkedinOutreachController::class, 'status'])
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.status');
    Route::post('linkedin/tasks/claim', [LinkedinOutreachController::class, 'claim'])
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.tasks.claim');
    Route::post('linkedin/tasks/{recipient:external_id}/complete', [LinkedinOutreachController::class, 'complete'])
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.tasks.complete');
    Route::post('linkedin/tasks/{recipient:external_id}/fail', [LinkedinOutreachController::class, 'fail'])
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.tasks.fail');
    Route::post('linkedin/inbox/sync', [LinkedinOutreachController::class, 'syncInbox'])
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.inbox.sync');
    Route::post('linkedin/circuit-breaker/reset', [LinkedinOutreachController::class, 'resetCircuitBreaker'])
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.circuit_breaker.reset');
    Route::post('linkedin/limits', [LinkedinOutreachController::class, 'updateLimits'])
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.limits.update');

    // Multi-Platform Outreach Extension APIs (LinkedIn, Skool, X, Instagram, Facebook)
    Route::get('outreach/analytics', [OutreachAnalyticsController::class, 'index'])
        ->name('laravel-crm.api.v2.outreach.analytics');
    Route::get('outreach/status', [LinkedinOutreachController::class, 'status'])
        ->name('laravel-crm.api.v2.outreach.status');
    Route::post('outreach/tasks/claim', [LinkedinOutreachController::class, 'claim'])
        ->name('laravel-crm.api.v2.outreach.tasks.claim');
    Route::post('outreach/tasks/{recipient:external_id}/complete', [LinkedinOutreachController::class, 'complete'])
        ->name('laravel-crm.api.v2.outreach.tasks.complete');
    Route::post('outreach/tasks/{recipient:external_id}/fail', [LinkedinOutreachController::class, 'fail'])
        ->name('laravel-crm.api.v2.outreach.tasks.fail');
    Route::post('outreach/inbox/sync', [LinkedinOutreachController::class, 'syncInbox'])
        ->name('laravel-crm.api.v2.outreach.inbox.sync');
    Route::post('outreach/activities/sync', [LinkedinOutreachController::class, 'syncActivities'])
        ->name('laravel-crm.api.v2.outreach.activities.sync');
    Route::get('outreach/activities', [LinkedinOutreachController::class, 'activities'])
        ->name('laravel-crm.api.v2.outreach.activities.index');

    // Recursive Historical Activity Backfill Queue APIs
    Route::get('outreach/backfill/next', [OutreachBackfillController::class, 'next'])
        ->name('laravel-crm.api.v2.outreach.backfill.next');
    Route::post('outreach/backfill/seed', [OutreachBackfillController::class, 'seed'])
        ->name('laravel-crm.api.v2.outreach.backfill.seed');
    Route::post('outreach/backfill/{cursor}/fail', [OutreachBackfillController::class, 'fail'])
        ->name('laravel-crm.api.v2.outreach.backfill.fail');

    // Touchpoint Discovery & Candidate Triage APIs
    Route::post('outreach/discovery/ingest', [OutreachDiscoveryController::class, 'ingest'])
        ->name('laravel-crm.api.v2.outreach.discovery.ingest');
    Route::post('outreach/discovery/start-sweep', [OutreachDiscoveryController::class, 'startSweep'])
        ->name('laravel-crm.api.v2.outreach.discovery.start_sweep');
    Route::get('outreach/discovery/status', [OutreachDiscoveryController::class, 'status'])
        ->name('laravel-crm.api.v2.outreach.discovery.status');
    Route::post('outreach/discovery/candidates/{candidate}/triage', [OutreachDiscoveryController::class, 'triage'])
        ->name('laravel-crm.api.v2.outreach.discovery.candidates.triage');
    Route::post('outreach/circuit-breaker/reset', [LinkedinOutreachController::class, 'resetCircuitBreaker'])
        ->name('laravel-crm.api.v2.outreach.circuit_breaker.reset');
    Route::post('outreach/limits', [LinkedinOutreachController::class, 'updateLimits'])
        ->name('laravel-crm.api.v2.outreach.limits.update');
    Route::post('outreach/draft-comment', [LinkedinOutreachController::class, 'draftComment'])
        ->name('laravel-crm.api.v2.outreach.draft_comment');
    Route::post('outreach/comments/draft', [LinkedinOutreachController::class, 'draftComment'])
        ->name('laravel-crm.api.v2.outreach.comments.draft');
    Route::post('outreach/copilot/draft', [ExtensionContactController::class, 'draftComment'])
        ->name('laravel-crm.api.v2.outreach.copilot.draft');
    Route::post('outreach/copilot/touchpoint', [ExtensionContactController::class, 'logTouchpoint'])
        ->name('laravel-crm.api.v2.outreach.copilot.touchpoint');
    Route::post('outreach/contacts/classify', [ExtensionContactController::class, 'classify'])
        ->name('laravel-crm.api.v2.outreach.contacts.classify');

    // Autonomous Inbound Reply Triage & Graduated Autonomy APIs
    Route::get('outreach/reply-drafts', [OutreachReplyDraftController::class, 'index'])
        ->name('laravel-crm.api.v2.outreach.reply_drafts.index');
    Route::post('outreach/reply-drafts/{draft}/approve', [OutreachReplyDraftController::class, 'approve'])
        ->name('laravel-crm.api.v2.outreach.reply_drafts.approve');
    Route::post('outreach/reply-drafts/{draft}/escalate', [OutreachReplyDraftController::class, 'escalate'])
        ->name('laravel-crm.api.v2.outreach.reply_drafts.escalate');
    Route::post('outreach/reply-drafts/{draft}/discard', [OutreachReplyDraftController::class, 'discard'])
        ->name('laravel-crm.api.v2.outreach.reply_drafts.discard');
    Route::post('outreach/closer-reply-draft', [CloserReplyDraftController::class, 'draft'])
        ->name('laravel-crm.api.v2.outreach.closer_reply_draft');

    // Pre-Call Show-Up & Indoctrination Sequence APIs
    Route::get('outreach/precall-bookings', [PreCallBookingController::class, 'index'])
        ->name('laravel-crm.api.v2.outreach.precall_bookings.index');
    Route::post('outreach/precall-bookings', [PreCallBookingController::class, 'store'])
        ->name('laravel-crm.api.v2.outreach.precall_bookings.store');
    Route::patch('outreach/precall-bookings/{booking}/reschedule', [PreCallBookingController::class, 'reschedule'])
        ->name('laravel-crm.api.v2.outreach.precall_bookings.reschedule');
    Route::post('outreach/precall-bookings/{booking}/cancel', [PreCallBookingController::class, 'cancel'])
        ->name('laravel-crm.api.v2.outreach.precall_bookings.cancel');

    // Multi-Platform Lead Ingest & Campaign Provisioning APIs
    Route::get('outreach/metadata', [OutreachIngestController::class, 'metadata'])
        ->name('laravel-crm.api.v2.outreach.metadata');
    Route::get('outreach/campaigns', [OutreachIngestController::class, 'listCampaigns'])
        ->name('laravel-crm.api.v2.outreach.campaigns.index');
    Route::post('outreach/campaigns', [OutreachIngestController::class, 'storeCampaign'])
        ->name('laravel-crm.api.v2.outreach.campaigns.store');
    Route::post('outreach/ingest', [OutreachIngestController::class, 'ingest'])
        ->name('laravel-crm.api.v2.outreach.ingest');

    // Multi-Phase Outreach & Pre-Meeting Asset Pipeline APIs
    Route::get('outreach/assets/catalog', [OutreachAssetController::class, 'catalog'])
        ->name('laravel-crm.api.v2.outreach.assets.catalog');
    Route::get('outreach/assets', [OutreachAssetController::class, 'index'])
        ->name('laravel-crm.api.v2.outreach.assets.index');
    Route::post('outreach/assets/generate', [OutreachAssetController::class, 'generate'])
        ->name('laravel-crm.api.v2.outreach.assets.generate');
    Route::post('outreach/assets/upload', [OutreachAssetController::class, 'upload'])
        ->name('laravel-crm.api.v2.outreach.assets.upload');

    // Wave 2 Scheduled Auto-Nav & Native Posting APIs
    Route::post('outreach/posts/claim', [OutreachPostController::class, 'claim'])
        ->name('laravel-crm.api.v2.outreach.posts.claim');
    Route::post('outreach/posts/{post}/complete', [OutreachPostController::class, 'complete'])
        ->name('laravel-crm.api.v2.outreach.posts.complete');
    Route::post('outreach/posts/{post}/fail', [OutreachPostController::class, 'fail'])
        ->name('laravel-crm.api.v2.outreach.posts.fail');
});
