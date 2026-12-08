<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'outreach_asset_events';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable()->index('crm_oae_team_id_idx');
            $table->unsignedBigInteger('outreach_asset_id')->index('crm_oae_asset_id_idx');
            $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index('crm_oae_campaign_id_idx');
            $table->unsignedBigInteger('linkedin_campaign_recipient_id')->nullable()->index('crm_oae_recipient_id_idx');
            $table->unsignedBigInteger('lead_id')->nullable()->index('crm_oae_lead_id_idx');
            $table->string('visitor_id', 64)->nullable()->index('crm_oae_visitor_id_idx');
            $table->string('event_type', 40)->index('crm_oae_event_type_idx');
            $table->unsignedInteger('event_value')->nullable();
            $table->string('source', 64)->nullable()->index('crm_oae_source_idx');
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 120)->nullable();
            $table->string('referrer', 500)->nullable();
            $table->string('referrer_host', 190)->nullable()->index('crm_oae_ref_host_idx');
            $table->string('device_type', 20)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->index('crm_oae_occurred_at_idx');
            $table->timestamps();

            $table->index(['outreach_asset_id', 'event_type', 'occurred_at'], 'crm_oae_asset_type_time_idx');
            $table->index(['linkedin_campaign_id', 'event_type', 'occurred_at'], 'crm_oae_camp_type_time_idx');
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'outreach_asset_events');
    }
};
