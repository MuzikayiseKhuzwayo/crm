<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'team_subscriptions';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'extra_seats')) {
                $table->unsignedInteger('extra_seats')->default(0)->after('max_linkedin_seats');
            }

            if (! Schema::hasColumn($tableName, 'extra_enterprise_slots')) {
                $table->unsignedInteger('extra_enterprise_slots')->default(0)->after('extra_seats');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'team_subscriptions';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $drop = [];
            if (Schema::hasColumn($tableName, 'extra_seats')) {
                $drop[] = 'extra_seats';
            }
            if (Schema::hasColumn($tableName, 'extra_enterprise_slots')) {
                $drop[] = 'extra_enterprise_slots';
            }
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
