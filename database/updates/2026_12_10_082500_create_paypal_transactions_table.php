<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'paypal_transactions';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable()->index();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->string('transaction_id', 128)->unique();
            $table->string('order_id', 128)->nullable()->index();
            $table->string('event_code', 32)->nullable();
            $table->string('status', 32)->default('S')->index();
            $table->string('direction', 16)->default('incoming')->index();
            $table->integer('gross_amount')->default(0);
            $table->integer('fee_amount')->default(0);
            $table->integer('net_amount')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('payer_email', 255)->nullable()->index();
            $table->string('payer_name', 255)->nullable();
            $table->string('subject', 255)->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();
            $table->unsignedBigInteger('person_id')->nullable()->index();
            $table->string('source', 32)->default('sync');
            $table->timestamp('transacted_at')->nullable()->index();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'paypal_transactions');
    }
};
