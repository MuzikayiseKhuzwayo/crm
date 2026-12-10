<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'settings';

        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'value')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) {
            $table->text('value')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Intentionally left as TEXT to avoid truncating encrypted secrets or long settings.
    }
};
