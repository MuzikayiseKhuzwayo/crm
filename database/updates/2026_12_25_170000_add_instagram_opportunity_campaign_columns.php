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

        if (Schema::hasTable($searchesTable) && ! Schema::hasColumn($searchesTable, 'target_handles')) {
            Schema::table($searchesTable, function (Blueprint $table) {
                $table->json('target_handles')->nullable()->after('excluded_subreddits');
            });
        }

        if (Schema::hasTable($opportunitiesTable) && ! Schema::hasColumn($opportunitiesTable, 'metadata')) {
            Schema::table($opportunitiesTable, function (Blueprint $table) {
                $table->json('metadata')->nullable()->after('draft_history_json');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $searchesTable = $prefix.'opportunity_searches';
        $opportunitiesTable = $prefix.'opportunities';

        if (Schema::hasTable($searchesTable) && Schema::hasColumn($searchesTable, 'target_handles')) {
            Schema::table($searchesTable, function (Blueprint $table) {
                $table->dropColumn('target_handles');
            });
        }

        if (Schema::hasTable($opportunitiesTable) && Schema::hasColumn($opportunitiesTable, 'metadata')) {
            Schema::table($opportunitiesTable, function (Blueprint $table) {
                $table->dropColumn('metadata');
            });
        }
    }
};
