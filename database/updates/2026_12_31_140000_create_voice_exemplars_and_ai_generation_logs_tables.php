<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        $exemplarsTable = $prefix.'voice_exemplars';
        if (! Schema::hasTable($exemplarsTable)) {
            Schema::create($exemplarsTable, function (Blueprint $table) {
                $table->id();
                $table->string('external_id', 64)->unique('crm_ve_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_ve_team_id_idx');
                $table->unsignedBigInteger('user_id')->nullable()->index('crm_ve_user_id_idx');
                $table->string('bucket', 16)->default('public')->index('crm_ve_bucket_idx');
                $table->string('origin', 32)->default('manual_paste')->index('crm_ve_origin_idx');
                $table->text('body');
                $table->char('content_hash', 64);
                $table->unsignedSmallInteger('word_count')->default(0);
                $table->boolean('is_pinned')->default(false);
                $table->string('starter_pack_key', 32)->nullable();
                $table->unsignedBigInteger('source_generation_log_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'user_id', 'bucket'], 'crm_ve_team_user_bucket_idx');
                $table->index(['team_id', 'content_hash'], 'crm_ve_team_hash_idx');
            });
        }

        $logsTable = $prefix.'ai_generation_logs';
        if (! Schema::hasTable($logsTable)) {
            Schema::create($logsTable, function (Blueprint $table) {
                $table->id();
                $table->string('external_id', 64)->unique('crm_agl_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_agl_team_id_idx');
                $table->unsignedBigInteger('user_id')->nullable()->index('crm_agl_user_id_idx');
                $table->string('surface', 32)->index('crm_agl_surface_idx');
                $table->string('platform', 32)->index('crm_agl_platform_idx');
                $table->string('account_key', 64)->nullable();
                $table->string('target_type', 64)->nullable();
                $table->unsignedBigInteger('target_id')->nullable();
                $table->string('model', 120)->nullable();
                $table->string('post_tone', 32)->nullable();
                $table->string('move_id', 32)->nullable();
                $table->string('shape_id', 32)->nullable();
                $table->json('exemplar_ids_json')->nullable();
                $table->json('options_json')->nullable();
                $table->unsignedTinyInteger('selected_option_index')->nullable();
                $table->text('raw_draft');
                $table->text('final_sent_text')->nullable();
                $table->decimal('edit_distance', 5, 4)->nullable();
                $table->string('outcome', 32)->default('pending')->index('crm_agl_outcome_idx');
                $table->timestamp('acted_at')->nullable();
                $table->timestamps();

                $table->index(['team_id', 'user_id', 'platform', 'created_at'], 'crm_agl_team_user_plat_idx');
                $table->index(['team_id', 'account_key', 'platform', 'created_at'], 'crm_agl_team_acct_plat_idx');
                $table->index(['target_type', 'target_id'], 'crm_agl_target_idx');
            });
        }

        $opportunitiesTable = $prefix.'opportunities';
        if (Schema::hasTable($opportunitiesTable)) {
            Schema::table($opportunitiesTable, function (Blueprint $table) use ($opportunitiesTable) {
                if (! Schema::hasColumn($opportunitiesTable, 'post_tone')) {
                    $table->string('post_tone', 32)->nullable()->after('offer_fit_reason');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'draft_options_json')) {
                    $table->json('draft_options_json')->nullable()->after('ai_draft');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'ai_generation_log_id')) {
                    $table->unsignedBigInteger('ai_generation_log_id')->nullable()->after('draft_options_json');
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        $opportunitiesTable = $prefix.'opportunities';
        if (Schema::hasTable($opportunitiesTable)) {
            Schema::table($opportunitiesTable, function (Blueprint $table) use ($opportunitiesTable) {
                foreach (['ai_generation_log_id', 'draft_options_json', 'post_tone'] as $col) {
                    if (Schema::hasColumn($opportunitiesTable, $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists($prefix.'ai_generation_logs');
        Schema::dropIfExists($prefix.'voice_exemplars');
    }
};
