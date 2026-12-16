<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'team_subscriptions';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->unique();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('provider', 32)->default('whop')->index();
            $table->string('whop_membership_id', 128)->nullable()->unique();
            $table->string('whop_user_id', 128)->nullable()->index();
            $table->string('whop_plan_id', 128)->nullable()->index();
            $table->string('tier', 32)->default('ignition')->index();
            $table->string('status', 32)->default('active')->index();
            $table->boolean('is_test')->default(false);
            $table->unsignedInteger('max_seats')->nullable();
            $table->unsignedInteger('max_mailboxes')->nullable();
            $table->unsignedInteger('max_linkedin_seats')->nullable();
            $table->string('email', 255)->index();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'team_subscriptions');
    }
};
