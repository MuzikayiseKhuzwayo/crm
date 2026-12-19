<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        $cursorsTable = $prefix.'outreach_backfill_cursors';
        if (Schema::hasTable($cursorsTable)) {
            Schema::table($cursorsTable, function (Blueprint $table) use ($cursorsTable) {
                if (! Schema::hasColumn($cursorsTable, 'candidate_id')) {
                    $table->unsignedBigInteger('candidate_id')->nullable()->index('crm_obc_candidate_id_idx');
                }
                if (! Schema::hasColumn($cursorsTable, 'discovery_source')) {
                    $table->string('discovery_source', 64)->nullable();
                }
            });
        }

        $socialHealthTable = $prefix.'social_account_healths';
        if (Schema::hasTable($socialHealthTable)) {
            Schema::table($socialHealthTable, function (Blueprint $table) use ($socialHealthTable) {
                if (! Schema::hasColumn($socialHealthTable, 'discovery_sweep_requested_at')) {
                    $table->timestamp('discovery_sweep_requested_at')->nullable();
                }
                if (! Schema::hasColumn($socialHealthTable, 'last_discovery_sweep_at')) {
                    $table->timestamp('last_discovery_sweep_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        $cursorsTable = $prefix.'outreach_backfill_cursors';
        if (Schema::hasTable($cursorsTable)) {
            Schema::table($cursorsTable, function (Blueprint $table) use ($cursorsTable) {
                if (Schema::hasColumn($cursorsTable, 'candidate_id')) {
                    $table->dropIndex('crm_obc_candidate_id_idx');
                    $table->dropColumn('candidate_id');
                }
                if (Schema::hasColumn($cursorsTable, 'discovery_source')) {
                    $table->dropColumn('discovery_source');
                }
            });
        }

        $socialHealthTable = $prefix.'social_account_healths';
        if (Schema::hasTable($socialHealthTable)) {
            Schema::table($socialHealthTable, function (Blueprint $table) use ($socialHealthTable) {
                $cols = array_values(array_filter(
                    ['discovery_sweep_requested_at', 'last_discovery_sweep_at'],
                    static fn (string $col): bool => Schema::hasColumn($socialHealthTable, $col)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
