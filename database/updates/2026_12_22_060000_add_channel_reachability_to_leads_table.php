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
            if (! Schema::hasColumn($tableName, 'channel_reachability')) {
                $table->json('channel_reachability')->nullable()->after('description');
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
            if (Schema::hasColumn($tableName, 'channel_reachability')) {
                $table->dropColumn('channel_reachability');
            }
        });
    }
};
