<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'linkedin_campaigns';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        if (! Schema::hasColumn($tableName, 'priority')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->integer('priority')->default(0)->index()->after('status');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'linkedin_campaigns';

        if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'priority')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropIndex(['priority']);
                $table->dropColumn('priority');
            });
        }
    }
};
