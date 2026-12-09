<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'meetings';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'ical_uid')) {
                $table->string('ical_uid', 255)->nullable()->index()->after('external_id');
            }

            if (! Schema::hasColumn($tableName, 'calendar_source')) {
                $table->string('calendar_source', 64)->nullable()->index()->after('ical_uid');
            }

            if (! Schema::hasColumn($tableName, 'calendar_account')) {
                $table->string('calendar_account', 255)->nullable()->index()->after('calendar_source');
            }

            if (! Schema::hasColumn($tableName, 'meeting_url')) {
                $table->string('meeting_url', 2048)->nullable()->after('location');
            }

            if (! Schema::hasColumn($tableName, 'attendees')) {
                $table->json('attendees')->nullable()->after('meeting_url');
            }

            if (! Schema::hasColumn($tableName, 'synced_at')) {
                $table->timestamp('synced_at')->nullable()->after('attendees');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'meetings';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $cols = array_values(array_filter(
                ['ical_uid', 'calendar_source', 'calendar_account', 'meeting_url', 'attendees', 'synced_at'],
                fn (string $col) => Schema::hasColumn($tableName, $col)
            ));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
