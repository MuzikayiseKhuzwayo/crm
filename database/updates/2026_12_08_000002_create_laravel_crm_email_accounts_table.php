<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'email_accounts';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index('crm_ea_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_ea_team_id_idx');
                $table->unsignedBigInteger('user_owner_id')->nullable()->index('crm_ea_owner_id_idx');
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->unsignedBigInteger('user_deleted_id')->nullable();
                $table->string('name');
                $table->string('from_email');
                $table->string('from_name')->nullable();
                $table->string('reply_to')->nullable();
                $table->string('driver', 32)->default('smtp')->index('crm_ea_driver_idx');
                $table->text('credentials')->nullable();
                $table->unsignedInteger('daily_limit')->default(50);
                $table->unsignedInteger('sent_today')->default(0);
                $table->date('sent_today_date')->nullable();
                $table->boolean('is_active')->default(true)->index('crm_ea_is_active_idx');
                $table->boolean('is_default')->default(false)->index('crm_ea_is_default_idx');
                $table->timestamp('last_verified_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'email_accounts');
    }
};
