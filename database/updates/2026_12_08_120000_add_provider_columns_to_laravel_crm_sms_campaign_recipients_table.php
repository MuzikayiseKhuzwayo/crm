<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        $tableName = config('laravel-crm.db_table_prefix').'sms_campaign_recipients';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'provider')) {
                $table->string('provider', 64)->nullable()->after('clicksend_message_id');
            }

            if (! Schema::hasColumn($tableName, 'provider_message_id')) {
                $table->string('provider_message_id', 255)->nullable()->after('provider');
            }
        });
    }

    public function down()
    {
        $tableName = config('laravel-crm.db_table_prefix').'sms_campaign_recipients';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        $columns = array_values(array_filter(
            ['provider', 'provider_message_id'],
            fn (string $column) => Schema::hasColumn($tableName, $column)
        ));

        if ($columns !== []) {
            Schema::table($tableName, function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
