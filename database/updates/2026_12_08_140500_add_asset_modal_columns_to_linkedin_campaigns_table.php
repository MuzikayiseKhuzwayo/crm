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
            if (! Schema::hasColumn($tableName, 'asset_modal_eyebrow')) {
                $table->string('asset_modal_eyebrow', 255)->nullable()->after('reply_knowledge_snippet');
            }
            if (! Schema::hasColumn($tableName, 'asset_modal_hook')) {
                $table->string('asset_modal_hook', 255)->nullable()->after('asset_modal_eyebrow');
            }
            if (! Schema::hasColumn($tableName, 'asset_modal_body')) {
                $table->text('asset_modal_body')->nullable()->after('asset_modal_hook');
            }
            if (! Schema::hasColumn($tableName, 'asset_modal_cta')) {
                $table->string('asset_modal_cta', 120)->nullable()->after('asset_modal_body');
            }
            if (! Schema::hasColumn($tableName, 'asset_modal_reassurance')) {
                $table->string('asset_modal_reassurance', 255)->nullable()->after('asset_modal_cta');
            }
            if (! Schema::hasColumn($tableName, 'asset_modal_delay_seconds')) {
                $table->unsignedSmallInteger('asset_modal_delay_seconds')->nullable()->after('asset_modal_reassurance');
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
                [
                    'asset_modal_eyebrow',
                    'asset_modal_hook',
                    'asset_modal_body',
                    'asset_modal_cta',
                    'asset_modal_reassurance',
                    'asset_modal_delay_seconds',
                ],
                fn (string $col) => Schema::hasColumn($tableName, $col)
            ));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
