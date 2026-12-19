<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'outreach_contact_candidates';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->string('external_id', 64)->nullable()->index('crm_occ_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_occ_team_id_idx');
                $table->string('platform', 32);
                $table->string('account_key', 191)->default('default');
                $table->string('normalized_handle', 191)->nullable();
                $table->string('email', 191)->nullable();
                $table->string('display_name', 191)->nullable();
                $table->string('headline', 255)->nullable();
                $table->string('company_name', 191)->nullable();
                $table->string('profile_url', 500)->nullable();
                $table->string('thread_url', 500)->nullable();
                $table->string('discovery_source', 64);
                $table->string('status', 32)->default('pending_triage');
                $table->unsignedInteger('message_count')->default(0);
                $table->timestamp('first_interaction_at')->nullable();
                $table->timestamp('last_interaction_at')->nullable();
                $table->json('sample_messages')->nullable();
                $table->string('suggested_disposition', 32)->nullable();
                $table->unsignedBigInteger('suggested_channel_identity_id')->nullable()->index('crm_occ_channel_identity_idx');
                $table->decimal('ai_confidence', 4, 3)->nullable();
                $table->string('ai_summary', 500)->nullable();
                $table->text('ai_reasoning')->nullable();
                $table->timestamp('classified_at')->nullable();
                $table->unsignedBigInteger('triaged_by_user_id')->nullable();
                $table->timestamp('triaged_at')->nullable();
                $table->unsignedBigInteger('promoted_lead_id')->nullable();
                $table->unsignedBigInteger('person_id')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'status'], 'crm_occ_team_status_idx');
                $table->index(
                    ['team_id', 'platform', 'account_key', 'normalized_handle'],
                    'crm_occ_team_plat_acct_handle_idx'
                );
                $table->index(
                    ['team_id', 'platform', 'account_key', 'email'],
                    'crm_occ_team_plat_acct_email_idx'
                );
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'outreach_contact_candidates');
    }
};
