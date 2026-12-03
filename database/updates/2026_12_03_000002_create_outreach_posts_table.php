<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'outreach_posts';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index('crm_op_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_op_team_id_idx');
                $table->string('platform', 32)->default('linkedin')->index('crm_op_platform_idx');
                $table->string('account_key', 64)->default('default')->index('crm_op_account_key_idx');
                $table->string('brand_persona', 64)->nullable();
                $table->string('target_url', 2048)->nullable();
                $table->string('title')->nullable();
                $table->text('body');
                $table->json('thread_items')->nullable();
                $table->json('media_urls')->nullable();
                $table->string('status', 32)->default('draft')->index('crm_op_status_idx');
                $table->timestamp('scheduled_at')->nullable()->index('crm_op_scheduled_at_idx');
                $table->string('lease_token')->nullable()->index('crm_op_lease_token_idx');
                $table->timestamp('leased_at')->nullable();
                $table->timestamp('lease_expires_at')->nullable()->index('crm_op_lease_expires_idx');
                $table->string('worker_id')->nullable();
                $table->unsignedTinyInteger('attempt_count')->default(0);
                $table->string('published_url', 2048)->nullable();
                $table->timestamp('published_at')->nullable()->index('crm_op_published_at_idx');
                $table->string('last_error_code')->nullable();
                $table->text('last_error_message')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'status', 'scheduled_at'], 'crm_op_team_status_sched_idx');
                $table->index(['team_id', 'platform', 'account_key', 'published_at'], 'crm_op_cap_lookup_idx');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'outreach_posts');
    }
};
