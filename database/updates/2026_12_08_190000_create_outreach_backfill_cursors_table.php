<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'outreach_backfill_cursors';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_obc_team_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_obc_lead_id_idx');
                $table->unsignedBigInteger('person_id')->nullable()->index('crm_obc_person_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_recipient_id')->nullable()->index('crm_obc_recipient_id_idx');
                $table->string('platform', 32)->default('linkedin');
                $table->string('account_key', 64)->default('default');
                $table->string('normalized_handle', 255);
                $table->string('thread_url', 2048)->nullable();
                $table->unsignedTinyInteger('priority')->default(20);
                $table->string('status', 32)->default('pending')->index('crm_obc_status_idx');
                $table->timestamp('oldest_synced_at')->nullable();
                $table->timestamp('newest_synced_at')->nullable();
                $table->unsignedInteger('messages_synced_count')->default(0);
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('claimed_at')->nullable()->index('crm_obc_claimed_at_idx');
                $table->timestamp('next_retry_at')->nullable()->index('crm_obc_next_retry_at_idx');
                $table->timestamp('last_backfilled_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['team_id', 'platform', 'account_key', 'normalized_handle'],
                    'crm_obc_team_plat_acct_handle_uq'
                );
                $table->index(
                    ['team_id', 'platform', 'account_key', 'status', 'priority'],
                    'crm_obc_queue_claim_idx'
                );
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'outreach_backfill_cursors');
    }
};
