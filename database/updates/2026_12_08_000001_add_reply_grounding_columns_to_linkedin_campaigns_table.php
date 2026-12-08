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

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'reply_booking_url')) {
                $table->string('reply_booking_url', 500)->nullable()->after('community_url');
            }

            if (! Schema::hasColumn($tableName, 'reply_knowledge_snippet')) {
                $table->text('reply_knowledge_snippet')->nullable()->after('reply_booking_url');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'linkedin_campaigns';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $cols = array_values(array_filter(
                ['reply_booking_url', 'reply_knowledge_snippet'],
                fn (string $col) => Schema::hasColumn($tableName, $col)
            ));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
