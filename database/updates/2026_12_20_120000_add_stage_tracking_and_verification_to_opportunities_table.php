<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'opportunities';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'stage_reason')) {
                $table->string('stage_reason', 64)->nullable()->index()->after('status');
            }
            if (! Schema::hasColumn($tableName, 'stage_note')) {
                $table->string('stage_note', 500)->nullable()->after('stage_reason');
            }
            if (! Schema::hasColumn($tableName, 'attempted_at')) {
                $table->timestamp('attempted_at')->nullable()->after('stage_note');
            }
            if (! Schema::hasColumn($tableName, 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('acted_at');
            }
            if (! Schema::hasColumn($tableName, 'auto_promoted_at')) {
                $table->timestamp('auto_promoted_at')->nullable()->after('verified_at');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'opportunities';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $columns = [
                'stage_reason',
                'stage_note',
                'attempted_at',
                'verified_at',
                'auto_promoted_at',
            ];
            $drop = array_values(array_filter($columns, fn (string $col): bool => Schema::hasColumn($tableName, $col)));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
