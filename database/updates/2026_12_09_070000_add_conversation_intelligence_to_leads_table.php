<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'leads';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'conversation_intelligence')) {
                $table->json('conversation_intelligence')->nullable()->after('description');
            }

            if (! Schema::hasColumn($tableName, 'conversation_intelligence_synced_at')) {
                $table->timestamp('conversation_intelligence_synced_at')->nullable()->after('conversation_intelligence');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'leads';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $cols = array_values(array_filter(
                ['conversation_intelligence', 'conversation_intelligence_synced_at'],
                fn (string $col) => Schema::hasColumn($tableName, $col)
            ));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
