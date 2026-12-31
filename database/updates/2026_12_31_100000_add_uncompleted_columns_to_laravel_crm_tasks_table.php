<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('laravel-crm.db_table_prefix', 'crm_').'tasks';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'uncompleted_at')) {
                $table->datetime('uncompleted_at')->nullable()->after('completed_at');
            }
            if (! Schema::hasColumn($tableName, 'uncompleted_reason')) {
                $table->text('uncompleted_reason')->nullable()->after('uncompleted_at');
            }
        });
    }

    public function down(): void
    {
        $tableName = config('laravel-crm.db_table_prefix', 'crm_').'tasks';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $drop = array_values(array_filter(
                ['uncompleted_at', 'uncompleted_reason'],
                static fn (string $col): bool => Schema::hasColumn($tableName, $col)
            ));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
