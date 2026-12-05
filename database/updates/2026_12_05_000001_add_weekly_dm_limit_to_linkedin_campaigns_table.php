<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        if (! Schema::hasColumn($tableName, 'weekly_dm_limit')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->unsignedInteger('weekly_dm_limit')->nullable()->after('daily_dm_limit');
            });
        }

        DB::table($tableName)
            ->where('platform', 'skool')
            ->whereNull('weekly_dm_limit')
            ->update(['weekly_dm_limit' => 8]);
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'linkedin_campaigns';

        if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'weekly_dm_limit')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('weekly_dm_limit');
            });
        }
    }
};
