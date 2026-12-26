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

        if (Schema::hasTable($searchesTable)) {
            Schema::table($searchesTable, function (Blueprint $table) use ($searchesTable) {
                if (! Schema::hasColumn($searchesTable, 'hn_trigger_mode')) {
                    $table->string('hn_trigger_mode', 24)->default('after_comment')->after('connect_note_template');
                }
                if (! Schema::hasColumn($searchesTable, 'hn_types')) {
                    $table->json('hn_types')->nullable()->after('hn_trigger_mode');
                }
                if (! Schema::hasColumn($searchesTable, 'target_campaign_ids')) {
                    $table->json('target_campaign_ids')->nullable()->after('hn_types');
                }
                if (! Schema::hasColumn($searchesTable, 'channel_priority')) {
                    $table->json('channel_priority')->nullable()->after('target_campaign_ids');
                }
            });
        }

        if (Schema::hasTable($opportunitiesTable)) {
            Schema::table($opportunitiesTable, function (Blueprint $table) use ($opportunitiesTable) {
                if (! Schema::hasColumn($opportunitiesTable, 'author_enrichment_json')) {
                    $table->json('author_enrichment_json')->nullable()->after('metadata');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'author_enriched_at')) {
                    $table->timestamp('author_enriched_at')->nullable()->index()->after('author_enrichment_json');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'cross_channel_enrolled_at')) {
                    $table->timestamp('cross_channel_enrolled_at')->nullable()->index()->after('author_enriched_at');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'cross_channel_platform')) {
                    $table->string('cross_channel_platform', 32)->nullable()->after('cross_channel_enrolled_at');
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $searchesTable = $prefix.'opportunity_searches';
        $opportunitiesTable = $prefix.'opportunities';

        if (Schema::hasTable($searchesTable)) {
            Schema::table($searchesTable, function (Blueprint $table) use ($searchesTable) {
                foreach (['channel_priority', 'target_campaign_ids', 'hn_types', 'hn_trigger_mode'] as $col) {
                    if (Schema::hasColumn($searchesTable, $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable($opportunitiesTable)) {
            Schema::table($opportunitiesTable, function (Blueprint $table) use ($opportunitiesTable) {
                foreach (['cross_channel_platform', 'cross_channel_enrolled_at', 'author_enriched_at', 'author_enrichment_json'] as $col) {
                    if (Schema::hasColumn($opportunitiesTable, $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
