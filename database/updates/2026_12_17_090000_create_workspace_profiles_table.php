<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'workspace_profiles';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->unique();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('domain', 255)->nullable();
            $table->string('company_name', 255)->nullable();
            $table->text('business_summary')->nullable();
            $table->text('value_proposition')->nullable();
            $table->string('crawl_status', 32)->default('idle');
            $table->json('crawl_pages_json')->nullable();
            $table->json('dns_audit_json')->nullable();
            $table->json('brand_kit_json')->nullable();
            $table->longText('icp_raw_text')->nullable();
            $table->json('icp_document_paths')->nullable();
            $table->json('icp_structured_json')->nullable();
            $table->string('icp_status', 32)->default('idle');
            $table->json('selected_channels_json')->nullable();
            $table->json('reputation_preview_json')->nullable();
            $table->unsignedTinyInteger('onboarding_step')->default(1);
            $table->timestamp('onboarding_completed_at')->nullable();
            $table->timestamp('walkthrough_completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'workspace_profiles');
    }
};
