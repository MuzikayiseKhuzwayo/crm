<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $campaignsTable = $prefix.'email_campaigns';
        $recipientsTable = $prefix.'email_campaign_recipients';

        if (Schema::hasTable($campaignsTable)) {
            Schema::table($campaignsTable, function (Blueprint $table) use ($campaignsTable) {
                if (! Schema::hasColumn($campaignsTable, 'email_account_id')) {
                    $table->unsignedBigInteger('email_account_id')->nullable()->index('crm_ec_email_account_id_idx');
                }

                if (! Schema::hasColumn($campaignsTable, 'rotation_enabled')) {
                    $table->boolean('rotation_enabled')->default(false);
                }
            });
        }

        if (Schema::hasTable($recipientsTable)) {
            Schema::table($recipientsTable, function (Blueprint $table) use ($recipientsTable) {
                if (! Schema::hasColumn($recipientsTable, 'email_account_id')) {
                    $table->unsignedBigInteger('email_account_id')->nullable()->index('crm_ecr_email_account_id_idx');
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $campaignsTable = $prefix.'email_campaigns';
        $recipientsTable = $prefix.'email_campaign_recipients';

        if (Schema::hasTable($campaignsTable)) {
            Schema::table($campaignsTable, function (Blueprint $table) use ($campaignsTable) {
                $cols = array_values(array_filter(
                    ['email_account_id', 'rotation_enabled'],
                    fn (string $col) => Schema::hasColumn($campaignsTable, $col)
                ));

                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable($recipientsTable)) {
            Schema::table($recipientsTable, function (Blueprint $table) use ($recipientsTable) {
                if (Schema::hasColumn($recipientsTable, 'email_account_id')) {
                    $table->dropColumn('email_account_id');
                }
            });
        }
    }
};
