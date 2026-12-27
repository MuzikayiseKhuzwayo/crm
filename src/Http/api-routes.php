<?php

use Illuminate\Support\Facades\Route;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\AuthController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\AutomationController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\CloserReplyDraftController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\DealController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\DeliveryController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\ExtensionContactController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\FeatureController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\InvoiceController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\LeadController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\LinkedinOutreachController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\McpController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\MeetingInboundEmailController;
use VentureDrake\LaravelCrm\Http\Controllers\Api\V2\MeetingPerformanceController;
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
use VentureDrake\LaravelCrm\Support\ApiKeyScopes;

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

// Internal Cloudflare Email Worker -> Alchemy universal meeting notes ingestion (HMAC/Bearer guarded)
Route::post('internal/meetings/inbound-email', [MeetingInboundEmailController::class, 'ingest'])
    ->middleware('throttle:120,1')
    ->name('laravel-crm.api.v2.internal.meetings.inbound_email');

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

    // Stateless Remote MCP endpoint (Streamable JSON-RPC 2.0, scope-filtered per API key)
    Route::get('mcp', [McpController::class, 'info'])
        ->name('laravel-crm.api.v2.mcp.info');
    Route::post('mcp', [McpController::class, 'handle'])
        ->name('laravel-crm.api.v2.mcp');

    $registerScopedResource = function (string $uri, string $controller, string $namePrefix, string $paramName): void {
        Route::get($uri, [$controller, 'index'])
            ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::CRM_READ)
            ->name("{$namePrefix}.index");
        Route::post($uri, [$controller, 'store'])
            ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::CRM_WRITE)
            ->name("{$namePrefix}.store");
        Route::get("{$uri}/{{$paramName}:external_id}", [$controller, 'show'])
            ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::CRM_READ)
            ->name("{$namePrefix}.show");
        Route::match(['put', 'patch'], "{$uri}/{{$paramName}:external_id}", [$controller, 'update'])
            ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::CRM_WRITE)
            ->name("{$namePrefix}.update");
        Route::delete("{$uri}/{{$paramName}:external_id}", [$controller, 'destroy'])
            ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::CRM_DELETE)
            ->name("{$namePrefix}.destroy");
    };

    $registerScopedResource('leads', LeadController::class, 'laravel-crm.api.v2.leads', 'lead');
    $registerScopedResource('products', ProductController::class, 'laravel-crm.api.v2.products', 'product');
    $registerScopedResource('organizations', OrganizationController::class, 'laravel-crm.api.v2.organizations', 'organization');
    $registerScopedResource('people', PersonController::class, 'laravel-crm.api.v2.people', 'person');
    $registerScopedResource('deals', DealController::class, 'laravel-crm.api.v2.deals', 'deal');
    $registerScopedResource('quotes', QuoteController::class, 'laravel-crm.api.v2.quotes', 'quote');
    $registerScopedResource('orders', OrderController::class, 'laravel-crm.api.v2.orders', 'order');
    $registerScopedResource('invoices', InvoiceController::class, 'laravel-crm.api.v2.invoices', 'invoice');
    $registerScopedResource('tasks', TaskController::class, 'laravel-crm.api.v2.tasks', 'task');
    $registerScopedResource('deliveries', DeliveryController::class, 'laravel-crm.api.v2.deliveries', 'delivery');
    $registerScopedResource('purchase-orders', PurchaseOrderController::class, 'laravel-crm.api.v2.purchase-orders', 'purchase_order');
    $registerScopedResource('features', FeatureController::class, 'laravel-crm.api.v2.features', 'feature');
    $registerScopedResource('monitors', MonitorController::class, 'laravel-crm.api.v2.monitors', 'monitor');

    // Automation & Operational Bridge APIs
    Route::post('automations/sync-lead-stages', [AutomationController::class, 'syncLeadStages'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::OPS_ADMIN)
        ->name('laravel-crm.api.v2.automations.sync-lead-stages');
    Route::post('automations/generate-playbook-tasks', [AutomationController::class, 'generatePlaybookTasks'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::OPS_ADMIN)
        ->name('laravel-crm.api.v2.automations.generate-playbook-tasks');
    Route::get('system/health', [AutomationController::class, 'health'])
        ->name('laravel-crm.api.v2.system.health');
    Route::post('system/ai-provider', [AutomationController::class, 'setAiProvider'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::OPS_ADMIN)
        ->name('laravel-crm.api.v2.system.ai-provider');

    // Legacy LinkedIn Outreach Extension Alias (defaults to platform=linkedin, account_key=default; prefer /outreach/*)
    Route::get('linkedin/status', [LinkedinOutreachController::class, 'status'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_READ)
        ->defaults('legacy_linkedin', true)
        ->name('laravel-crm.api.v2.linkedin.status');
    Route::middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_WORKER)->group(function () {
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
    });

    // Canonical Multichannel Outreach APIs (LinkedIn, Skool, X, Instagram, Facebook, Email, SMS/WhatsApp)
    Route::middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_READ)->group(function () {
        Route::get('outreach/analytics', [OutreachAnalyticsController::class, 'index'])
            ->name('laravel-crm.api.v2.outreach.analytics');
        Route::get('outreach/status', [LinkedinOutreachController::class, 'status'])
            ->name('laravel-crm.api.v2.outreach.status');
        Route::get('outreach/activities', [LinkedinOutreachController::class, 'activities'])
            ->name('laravel-crm.api.v2.outreach.activities.index');
        Route::get('outreach/discovery/status', [OutreachDiscoveryController::class, 'status'])
            ->name('laravel-crm.api.v2.outreach.discovery.status');
        Route::get('outreach/reply-drafts', [OutreachReplyDraftController::class, 'index'])
            ->name('laravel-crm.api.v2.outreach.reply_drafts.index');
        Route::get('outreach/precall-bookings', [PreCallBookingController::class, 'index'])
            ->name('laravel-crm.api.v2.outreach.precall_bookings.index');
        Route::get('meetings/outcomes', [MeetingPerformanceController::class, 'index'])
            ->name('laravel-crm.api.v2.meetings.outcomes.index');
        Route::get('meetings/performance/report', [MeetingPerformanceController::class, 'report'])
            ->name('laravel-crm.api.v2.meetings.performance.report');
        Route::get('meetings/ingest-config', [MeetingPerformanceController::class, 'ingestConfig'])
            ->name('laravel-crm.api.v2.meetings.ingest_config');
        Route::get('outreach/campaigns', [OutreachIngestController::class, 'listCampaigns'])
            ->name('laravel-crm.api.v2.outreach.campaigns.index');
        Route::get('outreach/campaigns/{campaign}', [OutreachIngestController::class, 'showCampaign'])
            ->name('laravel-crm.api.v2.outreach.campaigns.show');
        Route::get('outreach/assets/catalog', [OutreachAssetController::class, 'catalog'])
            ->name('laravel-crm.api.v2.outreach.assets.catalog');
        Route::get('outreach/assets', [OutreachAssetController::class, 'index'])
            ->name('laravel-crm.api.v2.outreach.assets.index');
    });

    // Extension & Background Worker Queue APIs
    Route::middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_WORKER)->group(function () {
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
        Route::get('outreach/backfill/next', [OutreachBackfillController::class, 'next'])
            ->name('laravel-crm.api.v2.outreach.backfill.next');
        Route::post('outreach/backfill/seed', [OutreachBackfillController::class, 'seed'])
            ->name('laravel-crm.api.v2.outreach.backfill.seed');
        Route::post('outreach/backfill/{cursor}/fail', [OutreachBackfillController::class, 'fail'])
            ->name('laravel-crm.api.v2.outreach.backfill.fail');
        Route::post('outreach/discovery/ingest', [OutreachDiscoveryController::class, 'ingest'])
            ->name('laravel-crm.api.v2.outreach.discovery.ingest');
        Route::post('outreach/discovery/start-sweep', [OutreachDiscoveryController::class, 'startSweep'])
            ->name('laravel-crm.api.v2.outreach.discovery.start_sweep');
        Route::post('outreach/discovery/candidates/{candidate}/triage', [OutreachDiscoveryController::class, 'triage'])
            ->name('laravel-crm.api.v2.outreach.discovery.candidates.triage');
        Route::post('outreach/circuit-breaker/reset', [LinkedinOutreachController::class, 'resetCircuitBreaker'])
            ->name('laravel-crm.api.v2.outreach.circuit_breaker.reset');
        Route::post('outreach/limits', [LinkedinOutreachController::class, 'updateLimits'])
            ->name('laravel-crm.api.v2.outreach.limits.update');
    });

    // Drafting, Assets, Copilot & Pre-Call Bookings
    Route::middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_DRAFT)->group(function () {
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
        Route::post('outreach/reply-drafts/{draft}/escalate', [OutreachReplyDraftController::class, 'escalate'])
            ->name('laravel-crm.api.v2.outreach.reply_drafts.escalate');
        Route::post('outreach/reply-drafts/{draft}/discard', [OutreachReplyDraftController::class, 'discard'])
            ->name('laravel-crm.api.v2.outreach.reply_drafts.discard');
        Route::post('outreach/closer-reply-draft', [CloserReplyDraftController::class, 'draft'])
            ->name('laravel-crm.api.v2.outreach.closer_reply_draft');
        Route::post('outreach/precall-bookings', [PreCallBookingController::class, 'store'])
            ->name('laravel-crm.api.v2.outreach.precall_bookings.store');
        Route::patch('outreach/precall-bookings/{booking}/reschedule', [PreCallBookingController::class, 'reschedule'])
            ->name('laravel-crm.api.v2.outreach.precall_bookings.reschedule');
        Route::post('outreach/precall-bookings/{booking}/cancel', [PreCallBookingController::class, 'cancel'])
            ->name('laravel-crm.api.v2.outreach.precall_bookings.cancel');
        Route::post('meetings/prep', [MeetingPerformanceController::class, 'prep'])
            ->name('laravel-crm.api.v2.meetings.prep');
        Route::post('meetings/artifacts/{provider}', [MeetingPerformanceController::class, 'ingestArtifact'])
            ->name('laravel-crm.api.v2.meetings.artifacts.ingest');
        Route::post('meetings/outcomes/{outcome}/close', [MeetingPerformanceController::class, 'close'])
            ->name('laravel-crm.api.v2.meetings.outcomes.close');
        Route::post('meetings/outcomes/{outcome}/audit-lag', [MeetingPerformanceController::class, 'auditLag'])
            ->name('laravel-crm.api.v2.meetings.outcomes.audit_lag');
        Route::post('meetings/ingest-config/rotate', [MeetingPerformanceController::class, 'rotateIngestConfig'])
            ->name('laravel-crm.api.v2.meetings.ingest_config.rotate');
        Route::post('outreach/assets/generate', [OutreachAssetController::class, 'generate'])
            ->name('laravel-crm.api.v2.outreach.assets.generate');
        Route::post('outreach/assets/upload', [OutreachAssetController::class, 'upload'])
            ->name('laravel-crm.api.v2.outreach.assets.upload');
    });

    // Multi-Platform Lead Ingest & Campaign Provisioning APIs
    Route::get('outreach/metadata', [OutreachIngestController::class, 'metadata'])
        ->name('laravel-crm.api.v2.outreach.metadata');
    Route::post('outreach/campaigns', [OutreachIngestController::class, 'storeCampaign'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_ENROLL)
        ->name('laravel-crm.api.v2.outreach.campaigns.store');
    Route::match(['patch', 'put'], 'outreach/campaigns/{campaign}', [OutreachIngestController::class, 'updateCampaign'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::CRM_WRITE)
        ->name('laravel-crm.api.v2.outreach.campaigns.update');
    Route::post('outreach/campaigns/{campaign}/setup', [OutreachIngestController::class, 'setupCampaign'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::CRM_WRITE)
        ->name('laravel-crm.api.v2.outreach.campaigns.setup');
    Route::post('outreach/campaigns/{campaign}/reset', [OutreachIngestController::class, 'resetCampaign'])
        ->name('laravel-crm.api.v2.outreach.campaigns.reset');
    Route::post('outreach/ingest', [OutreachIngestController::class, 'ingest'])
        ->middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_INGEST)
        ->name('laravel-crm.api.v2.outreach.ingest');

    // Live Send / Autonomous Approval & Native Posting (Opt-In Elevated Scope)
    Route::middleware('laravel-crm.api.scope:'.ApiKeyScopes::OUTREACH_SEND)->group(function () {
        Route::post('outreach/reply-drafts/{draft}/approve', [OutreachReplyDraftController::class, 'approve'])
            ->name('laravel-crm.api.v2.outreach.reply_drafts.approve');
        Route::post('outreach/posts/claim', [OutreachPostController::class, 'claim'])
            ->name('laravel-crm.api.v2.outreach.posts.claim');
        Route::post('outreach/posts/{post}/complete', [OutreachPostController::class, 'complete'])
            ->name('laravel-crm.api.v2.outreach.posts.complete');
        Route::post('outreach/posts/{post}/fail', [OutreachPostController::class, 'fail'])
            ->name('laravel-crm.api.v2.outreach.posts.fail');
    });
});
