<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'alert_digest_items';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('category', 32)->default('general')->index();
            $table->string('severity', 16)->default('info')->index();
            $table->string('title', 255);
            $table->text('summary')->nullable();
            $table->string('action_url', 1000)->nullable();
            $table->string('action_label', 120)->nullable();
            $table->string('dedupe_key', 191)->nullable()->index();
            $table->unsignedInteger('occurrences')->default(1);
            $table->json('metadata_json')->nullable();
            $table->timestamp('occurred_at')->nullable()->index();
            $table->timestamp('digested_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'alert_digest_items');
    }
};
