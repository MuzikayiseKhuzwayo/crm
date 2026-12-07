<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'outreach_reply_drafts';

        if (Schema::hasTable($tableName)) {
            return;
        }

        Schema::create($tableName, function (Blueprint $table) {
            $table->id();
            $table->string('external_id')->unique('crm_ord_external_id_uq');
            $table->unsignedBigInteger('team_id')->nullable()->index('crm_ord_team_id_idx');
            $table->unsignedBigInteger('recipient_id')->index('crm_ord_recipient_id_idx');
            $table->unsignedBigInteger('campaign_id')->nullable()->index('crm_ord_campaign_id_idx');
            $table->unsignedBigInteger('lead_id')->nullable()->index('crm_ord_lead_id_idx');
            $table->string('platform', 32)->default('linkedin')->index('crm_ord_platform_idx');
            $table->char('inbound_message_hash', 64)->index('crm_ord_inbound_hash_idx');
            $table->text('inbound_text');
            $table->string('intent', 32)->index('crm_ord_intent_idx');
            $table->decimal('confidence', 5, 4)->default(0);
            $table->boolean('requires_escalation')->default(false)->index('crm_ord_escalation_idx');
            $table->string('escalation_reason')->nullable();
            $table->text('draft_text')->nullable();
            $table->string('status', 32)->default('pending_hitl')->index('crm_ord_status_idx');
            $table->string('approval_outcome', 32)->nullable()->index('crm_ord_outcome_idx');
            $table->string('model_used', 128)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['recipient_id', 'inbound_message_hash'], 'crm_ord_recipient_hash_uq');
            $table->index(['team_id', 'status'], 'crm_ord_team_status_idx');
            $table->index(['team_id', 'approval_outcome'], 'crm_ord_team_outcome_idx');
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'outreach_reply_drafts');
    }
};
