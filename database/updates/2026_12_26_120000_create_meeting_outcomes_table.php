<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'meeting_outcomes';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique('crm_mo_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_mo_team_id_idx');
                $table->unsignedBigInteger('meeting_id')->nullable()->unique('crm_mo_meeting_id_uq');
                $table->unsignedBigInteger('pre_call_booking_id')->nullable()->index('crm_mo_pcb_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_mo_lead_id_idx');
                $table->unsignedBigInteger('deal_id')->nullable()->index('crm_mo_deal_id_idx');
                $table->unsignedBigInteger('next_meeting_id')->nullable()->index('crm_mo_next_meeting_idx');
                $table->unsignedBigInteger('user_owner_id')->nullable()->index('crm_mo_owner_idx');

                $table->string('mode', 32)->default('external_revenue')->index('crm_mo_mode_idx');
                $table->string('series_key', 128)->nullable()->index('crm_mo_series_idx');
                $table->string('decision_topic_key', 128)->nullable()->index('crm_mo_topic_idx');
                $table->string('title', 255);
                $table->timestamp('meeting_at')->index('crm_mo_meeting_at_idx');
                $table->decimal('duration_minutes', 6, 2)->nullable();
                $table->unsignedSmallInteger('attendee_count')->default(2);
                $table->decimal('person_hours', 6, 2)->default(0);

                // Pre-meeting prep
                $table->string('success_criterion', 500)->nullable();
                $table->timestamp('prepared_at')->nullable();
                $table->json('prep_brief')->nullable();

                // Attendance & Evidence-Gated Outcome Spine
                $table->string('attendance_status', 32)->default('held')->index('crm_mo_attendance_idx');
                $table->string('outcome_status', 16)->nullable()->index('crm_mo_outcome_idx');
                $table->string('lag_status', 16)->default('n_a')->index('crm_mo_lag_status_idx');
                $table->string('artifact_type', 32)->nullable();
                $table->text('artifact_summary')->nullable();
                $table->string('defect_code', 64)->nullable()->index('crm_mo_defect_idx');
                $table->timestamp('lag_audited_at')->nullable();
                $table->timestamp('false_hit_at')->nullable();

                // Provider-agnostic post-meeting artifact & C.L.O.S.E.R. analysis
                $table->string('source_provider', 32)->default('manual')->index('crm_mo_provider_idx');
                $table->string('external_doc_id', 255)->nullable()->index('crm_mo_ext_doc_idx');
                $table->string('external_doc_url', 2048)->nullable();
                $table->decimal('host_talk_share_pct', 5, 1)->nullable();
                $table->decimal('external_talk_share_pct', 5, 1)->nullable();
                $table->unsignedTinyInteger('closer_score')->nullable();
                $table->json('closer_breakdown')->nullable();
                $table->unsignedSmallInteger('orphan_action_count')->default(0);
                $table->json('canonical_artifact')->nullable();

                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'mode', 'meeting_at'], 'crm_mo_team_mode_at_idx');
                $table->index(['team_id', 'series_key', 'meeting_at'], 'crm_mo_team_series_idx');
                $table->index(['team_id', 'lag_status', 'meeting_at'], 'crm_mo_team_lag_idx');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'meeting_outcomes');
    }
};
