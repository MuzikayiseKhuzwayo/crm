<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'opportunities';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->unique();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->string('type', 32)->default('comment_post')->index();
            $table->string('platform', 32)->default('linkedin')->index();
            $table->string('source_provider', 32)->default('treg');
            $table->string('treg_call_id', 128)->nullable();
            $table->unsignedBigInteger('cost_micro_usd')->default(0);
            $table->string('source_url', 1000);
            $table->string('source_hash', 64)->index();
            $table->string('author_name', 255)->nullable();
            $table->string('author_handle', 255)->nullable();
            $table->string('author_url', 1000)->nullable();
            $table->string('title', 500)->nullable();
            $table->text('snippet');
            $table->string('matched_keyword', 255)->nullable();
            $table->unsignedTinyInteger('intent_score')->default(60)->index();
            $table->text('intent_reason')->nullable();
            $table->text('ai_draft')->nullable();
            $table->string('status', 32)->default('new')->index();
            $table->timestamp('acted_at')->nullable();
            $table->timestamp('discovered_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'opportunities');
    }
};
