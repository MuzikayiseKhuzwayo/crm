<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'invoices';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'sent_at')) {
                $table->timestamp('sent_at')->nullable()->after('sent');
            }

            if (! Schema::hasColumn($tableName, 'sent_to')) {
                $table->string('sent_to', 255)->nullable()->after('sent_at');
            }

            if (! Schema::hasColumn($tableName, 'sent_cc')) {
                $table->string('sent_cc', 255)->nullable()->after('sent_to');
            }

            if (! Schema::hasColumn($tableName, 'sent_by_user_id')) {
                $table->unsignedBigInteger('sent_by_user_id')->nullable()->after('sent_cc');
            }

            if (! Schema::hasColumn($tableName, 'payment_url')) {
                $table->string('payment_url', 2048)->nullable()->after('fully_paid_at');
            }

            if (! Schema::hasColumn($tableName, 'payment_provider')) {
                $table->string('payment_provider', 64)->nullable()->after('payment_url');
            }

            if (! Schema::hasColumn($tableName, 'paypal_order_id')) {
                $table->string('paypal_order_id', 128)->nullable()->index()->after('payment_provider');
            }

            if (! Schema::hasColumn($tableName, 'paypal_capture_id')) {
                $table->string('paypal_capture_id', 128)->nullable()->index()->after('paypal_order_id');
            }

            if (! Schema::hasColumn($tableName, 'payment_metadata')) {
                $table->json('payment_metadata')->nullable()->after('paypal_capture_id');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'invoices';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $cols = array_values(array_filter(
                [
                    'sent_at',
                    'sent_to',
                    'sent_cc',
                    'sent_by_user_id',
                    'payment_url',
                    'payment_provider',
                    'paypal_order_id',
                    'paypal_capture_id',
                    'payment_metadata',
                ],
                fn (string $col) => Schema::hasColumn($tableName, $col)
            ));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
