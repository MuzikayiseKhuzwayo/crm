<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('laravel-crm.db_table_prefix').'email_campaigns';

        if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'audience_filters')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->json('audience_filters')->nullable()->after('email_template_id');
            });
        }
    }

    public function down(): void
    {
        $tableName = config('laravel-crm.db_table_prefix').'email_campaigns';

        if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'audience_filters')) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('audience_filters');
            });
        }
    }
};
