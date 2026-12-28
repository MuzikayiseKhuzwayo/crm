<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'linkedin_campaign_recipients';

        if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'platform_member_id')) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->string('platform_member_id', 128)->nullable()->after('normalized_linkedin_slug');
                $table->index(['team_id', 'platform', 'platform_member_id'], $tableName.'_member_id_idx');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'linkedin_campaign_recipients';

        if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'platform_member_id')) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropIndex($tableName.'_member_id_idx');
                $table->dropColumn('platform_member_id');
            });
        }
    }
};
