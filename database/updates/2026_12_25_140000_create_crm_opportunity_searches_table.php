<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $searchesTable = $prefix.'opportunity_searches';
        $opportunitiesTable = $prefix.'opportunities';

        if (! Schema::hasTable($searchesTable)) {
            Schema::create($searchesTable, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->unique();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('user_created_id')->nullable()->index();
                $table->string('name', 160);
                $table->string('query', 255);
                $table->string('platform', 32)->default('linkedin')->index();
                $table->unsignedTinyInteger('min_intent_score')->default(75);
                $table->unsignedSmallInteger('max_post_age_days')->default(7);
                $table->unsignedSmallInteger('max_post_age_hours')->nullable();
                $table->string('schedule', 24)->default('manual')->index();
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index();
                $table->string('connect_note_template', 300)->nullable();
                $table->timestamp('last_run_at')->nullable()->index();
                $table->unsignedInteger('last_discovered_count')->default(0);
                $table->unsignedInteger('last_enrolled_count')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (Schema::hasTable($opportunitiesTable) && ! Schema::hasColumn($opportunitiesTable, 'opportunity_search_id')) {
            Schema::table($opportunitiesTable, function (Blueprint $table) {
                $table->unsignedBigInteger('opportunity_search_id')->nullable()->index()->after('lead_id');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $searchesTable = $prefix.'opportunity_searches';
        $opportunitiesTable = $prefix.'opportunities';

        if (Schema::hasTable($opportunitiesTable) && Schema::hasColumn($opportunitiesTable, 'opportunity_search_id')) {
            Schema::table($opportunitiesTable, function (Blueprint $table) {
                $table->dropColumn('opportunity_search_id');
            });
        }

        Schema::dropIfExists($searchesTable);
    }
};
