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
            if (! Schema::hasColumn($tableName, 'brand_kit_json')) {
                $table->json('brand_kit_json')->nullable()->after('asset_modal_delay_seconds');
            }
            if (! Schema::hasColumn($tableName, 'asset_blueprint_json')) {
                $table->json('asset_blueprint_json')->nullable()->after('brand_kit_json');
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
                ['brand_kit_json', 'asset_blueprint_json'],
                fn (string $col) => Schema::hasColumn($tableName, $col)
            ));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
