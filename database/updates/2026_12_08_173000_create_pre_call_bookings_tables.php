<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $bookingsTable = $prefix.'pre_call_bookings';
        $touchpointsTable = $prefix.'pre_call_touchpoints';

        if (! Schema::hasTable($bookingsTable)) {
            Schema::create($bookingsTable, function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique('crm_pcb_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_pcb_team_id_idx');
                $table->unsignedBigInteger('lead_id')->index('crm_pcb_lead_id_idx');
                $table->unsignedBigInteger('person_id')->nullable()->index('crm_pcb_person_id_idx');
                $table->unsignedBigInteger('email_account_id')->nullable()->index('crm_pcb_email_account_id_idx');
                $table->json('attendee_emails');
                $table->timestamp('meeting_at')->index('crm_pcb_meeting_at_idx');
                $table->string('prospect_timezone', 64)->default('Africa/Johannesburg');
                $table->string('meeting_url', 2048);
                $table->string('briefing_url', 2048)->default('https://techfusion-ventures.xyz/briefing');
                $table->text('prospect_context')->nullable();
                $table->string('subject');
                $table->string('status', 32)->default('armed')->index('crm_pcb_status_idx');
                $table->json('thread_message_ids')->nullable();
                $table->unsignedBigInteger('user_owner_id')->nullable()->index('crm_pcb_owner_idx');
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'status'], 'crm_pcb_team_status_idx');
                $table->index(['lead_id', 'status'], 'crm_pcb_lead_status_idx');
            });
        }

        if (! Schema::hasTable($touchpointsTable)) {
            Schema::create($touchpointsTable, function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique('crm_pct_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_pct_team_id_idx');
                $table->unsignedBigInteger('pre_call_booking_id')->index('crm_pct_booking_id_idx');
                $table->string('touch_key', 32)->index('crm_pct_touch_key_idx');
                $table->timestamp('scheduled_for')->nullable()->index('crm_pct_scheduled_for_idx');
                $table->string('subject');
                $table->longText('body');
                $table->json('attachments')->nullable();
                $table->boolean('is_reply')->default(false);
                $table->string('status', 32)->default('pending')->index('crm_pct_status_idx');
                $table->string('skip_reason', 64)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->string('message_id', 255)->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->unique(['pre_call_booking_id', 'touch_key'], 'crm_pct_booking_touch_uq');
                $table->index(['status', 'scheduled_for'], 'crm_pct_status_due_idx');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'pre_call_touchpoints');
        Schema::dropIfExists($prefix.'pre_call_bookings');
    }
};
