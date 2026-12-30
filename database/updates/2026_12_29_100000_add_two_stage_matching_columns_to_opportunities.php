<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $oppsTable = $prefix.'opportunities';
        $searchesTable = $prefix.'opportunity_searches';

        if (Schema::hasTable($oppsTable)) {
            Schema::table($oppsTable, function (Blueprint $table) use ($oppsTable) {
                if (! Schema::hasColumn($oppsTable, 'offer_fit_score')) {
                    $table->unsignedTinyInteger('offer_fit_score')->nullable()->index()->after('base_intent_score');
                }
                if (! Schema::hasColumn($oppsTable, 'extracted_need')) {
                    $table->text('extracted_need')->nullable()->after('offer_fit_score');
                }
                if (! Schema::hasColumn($oppsTable, 'offer_fit_reason')) {
                    $table->text('offer_fit_reason')->nullable()->after('extracted_need');
                }
            });
        }

        if (Schema::hasTable($searchesTable)) {
            Schema::table($searchesTable, function (Blueprint $table) use ($searchesTable) {
                if (! Schema::hasColumn($searchesTable, 'offer_context')) {
                    $table->text('offer_context')->nullable()->after('query');
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $oppsTable = $prefix.'opportunities';
        $searchesTable = $prefix.'opportunity_searches';

        if (Schema::hasTable($oppsTable)) {
            Schema::table($oppsTable, function (Blueprint $table) use ($oppsTable) {
                $drop = array_values(array_filter(
                    ['offer_fit_score', 'extracted_need', 'offer_fit_reason'],
                    static fn (string $col): bool => Schema::hasColumn($oppsTable, $col)
                ));
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        if (Schema::hasTable($searchesTable) && Schema::hasColumn($searchesTable, 'offer_context')) {
            Schema::table($searchesTable, function (Blueprint $table) {
                $table->dropColumn('offer_context');
            });
        }
    }
};
