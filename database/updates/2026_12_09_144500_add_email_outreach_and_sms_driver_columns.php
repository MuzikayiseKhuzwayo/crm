<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        $linkedinCampaignsTable = $prefix.'linkedin_campaigns';
        if (Schema::hasTable($linkedinCampaignsTable)) {
            Schema::table($linkedinCampaignsTable, function (Blueprint $table) use ($linkedinCampaignsTable) {
                if (! Schema::hasColumn($linkedinCampaignsTable, 'email_account_id')) {
                    $table->unsignedBigInteger('email_account_id')->nullable()->index()->after('account_key');
                }
                if (! Schema::hasColumn($linkedinCampaignsTable, 'rotation_enabled')) {
                    $table->boolean('rotation_enabled')->default(false)->after('email_account_id');
                }
            });
        }

        $smsCampaignsTable = $prefix.'sms_campaigns';
        if (Schema::hasTable($smsCampaignsTable) && ! Schema::hasColumn($smsCampaignsTable, 'driver')) {
            Schema::table($smsCampaignsTable, function (Blueprint $table) {
                $table->string('driver', 32)->nullable()->index()->after('from');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        $linkedinCampaignsTable = $prefix.'linkedin_campaigns';
        if (Schema::hasTable($linkedinCampaignsTable)) {
            Schema::table($linkedinCampaignsTable, function (Blueprint $table) use ($linkedinCampaignsTable) {
                $drops = array_values(array_filter(
                    ['email_account_id', 'rotation_enabled'],
                    fn (string $column): bool => Schema::hasColumn($linkedinCampaignsTable, $column)
                ));
                if ($drops !== []) {
                    $table->dropColumn($drops);
                }
            });
        }

        $smsCampaignsTable = $prefix.'sms_campaigns';
        if (Schema::hasTable($smsCampaignsTable) && Schema::hasColumn($smsCampaignsTable, 'driver')) {
            Schema::table($smsCampaignsTable, function (Blueprint $table) {
                $table->dropColumn('driver');
            });
        }
    }
};
