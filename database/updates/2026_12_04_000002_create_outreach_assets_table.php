<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'outreach_assets';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->string('external_id')->unique();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index();
            $table->string('engine', 50)->default('general')->index();
            $table->string('campaign_track', 50)->default('outreach_7_phase')->index();
            $table->string('phase_key', 60)->index();
            $table->unsignedTinyInteger('phase_number')->default(0);
            $table->string('title');
            $table->string('slug')->nullable()->index();
            $table->string('status', 30)->default('pending')->index();
            $table->string('source', 30)->default('ai_generated');
            $table->string('brand_persona', 60)->default('techfusion_automata')->index();
            $table->json('context_snapshot')->nullable();
            $table->json('content_json')->nullable();
            $table->longText('rendered_html')->nullable();
            $table->string('pdf_path', 500)->nullable();
            $table->unsignedInteger('view_count')->default(0);
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('first_viewed_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable()->index();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['lead_id', 'campaign_track', 'phase_key'], 'crm_outreach_assets_lead_track_phase_idx');
            $table->index(['engine', 'campaign_track', 'phase_key'], 'crm_outreach_assets_engine_track_phase_idx');
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'outreach_assets');
    }
};
