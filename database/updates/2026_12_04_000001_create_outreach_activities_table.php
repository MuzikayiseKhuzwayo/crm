<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        if (! Schema::hasTable($prefix.'outreach_activities')) {
            Schema::create($prefix.'outreach_activities', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->unique('crm_oa_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_oa_team_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_oa_lead_id_idx');
                $table->unsignedBigInteger('person_id')->nullable()->index('crm_oa_person_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index('crm_oa_campaign_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_recipient_id')->nullable()->index('crm_oa_recipient_id_idx');
                $table->string('platform', 32)->default('linkedin')->index('crm_oa_platform_idx');
                $table->string('account_key', 64)->default('default')->index('crm_oa_account_key_idx');
                $table->string('activity_type', 32)->index('crm_oa_type_idx');
                $table->string('actor', 16)->default('user')->index('crm_oa_actor_idx');
                $table->string('direction', 16)->nullable()->index('crm_oa_direction_idx');
                $table->unsignedTinyInteger('step')->nullable();
                $table->text('body')->nullable();
                $table->string('sender_name')->nullable();
                $table->string('sender_handle')->nullable();
                $table->string('source', 32)->default('worker');
                $table->string('thread_url', 2048)->nullable();
                $table->char('content_hash', 64)->index('crm_oa_content_hash_idx');
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at')->index('crm_oa_occurred_at_idx');
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'platform', 'activity_type', 'content_hash'], 'crm_oa_dedup_lookup_idx');
                $table->index(['lead_id', 'occurred_at'], 'crm_oa_lead_occurred_idx');
                $table->index(['person_id', 'occurred_at'], 'crm_oa_person_occurred_idx');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        Schema::dropIfExists($prefix.'outreach_activities');
    }
};
