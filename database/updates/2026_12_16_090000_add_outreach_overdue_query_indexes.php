<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tasksTable = $prefix.'tasks';
        $recipientsTable = $prefix.'linkedin_campaign_recipients';

        if (Schema::hasTable($tasksTable) && ! Schema::hasIndex($tasksTable, 'crm_tasks_outreach_overdue_idx')) {
            Schema::table($tasksTable, function (Blueprint $table) {
                $table->index(
                    ['taskable_type', 'taskable_id', 'completed_at', 'deleted_at', 'due_at'],
                    'crm_tasks_outreach_overdue_idx'
                );
            });
        }

        if (Schema::hasTable($recipientsTable) && ! Schema::hasIndex($recipientsTable, 'crm_lcr_lead_overdue_idx')) {
            Schema::table($recipientsTable, function (Blueprint $table) {
                $table->index(
                    ['lead_id', 'status', 'replied_at', 'completed_at'],
                    'crm_lcr_lead_overdue_idx'
                );
            });
        }

        if (Schema::hasTable($recipientsTable) && ! Schema::hasIndex($recipientsTable, 'crm_lcr_person_overdue_idx')) {
            Schema::table($recipientsTable, function (Blueprint $table) {
                $table->index(
                    ['person_id', 'status', 'replied_at', 'completed_at'],
                    'crm_lcr_person_overdue_idx'
                );
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tasksTable = $prefix.'tasks';
        $recipientsTable = $prefix.'linkedin_campaign_recipients';

        if (Schema::hasTable($recipientsTable)) {
            foreach (['crm_lcr_lead_overdue_idx', 'crm_lcr_person_overdue_idx'] as $index) {
                if (Schema::hasIndex($recipientsTable, $index)) {
                    Schema::table($recipientsTable, fn (Blueprint $table) => $table->dropIndex($index));
                }
            }
        }

        if (Schema::hasTable($tasksTable) && Schema::hasIndex($tasksTable, 'crm_tasks_outreach_overdue_idx')) {
            Schema::table($tasksTable, fn (Blueprint $table) => $table->dropIndex('crm_tasks_outreach_overdue_idx'));
        }
    }
};
