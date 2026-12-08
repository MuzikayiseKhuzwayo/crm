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
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'warmup_enabled')) {
                $table->boolean('warmup_enabled')->default(false)->after('sent_today_date');
            }
            if (! Schema::hasColumn($tableName, 'warmup_started_at')) {
                $table->timestamp('warmup_started_at')->nullable()->after('warmup_enabled');
            }
            if (! Schema::hasColumn($tableName, 'warmup_start_limit')) {
                $table->unsignedInteger('warmup_start_limit')->default(5)->after('warmup_started_at');
            }
            if (! Schema::hasColumn($tableName, 'warmup_daily_increment')) {
                $table->unsignedInteger('warmup_daily_increment')->default(5)->after('warmup_start_limit');
            }
            if (! Schema::hasColumn($tableName, 'warmup_max_limit')) {
                $table->unsignedInteger('warmup_max_limit')->default(50)->after('warmup_daily_increment');
            }
            if (! Schema::hasColumn($tableName, 'min_delay_seconds')) {
                $table->unsignedInteger('min_delay_seconds')->default(30)->after('warmup_max_limit');
            }
            if (! Schema::hasColumn($tableName, 'max_delay_seconds')) {
                $table->unsignedInteger('max_delay_seconds')->default(120)->after('min_delay_seconds');
            }
            if (! Schema::hasColumn($tableName, 'consecutive_failures')) {
                $table->unsignedInteger('consecutive_failures')->default(0)->after('max_delay_seconds');
            }
            if (! Schema::hasColumn($tableName, 'circuit_broken')) {
                $table->boolean('circuit_broken')->default(false)->index('crm_ea_circuit_broken_idx')->after('consecutive_failures');
            }
            if (! Schema::hasColumn($tableName, 'circuit_broken_reason')) {
                $table->text('circuit_broken_reason')->nullable()->after('circuit_broken');
            }
            if (! Schema::hasColumn($tableName, 'circuit_broken_at')) {
                $table->timestamp('circuit_broken_at')->nullable()->after('circuit_broken_reason');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'email_accounts';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        $columns = [
            'warmup_enabled',
            'warmup_started_at',
            'warmup_start_limit',
            'warmup_daily_increment',
            'warmup_max_limit',
            'min_delay_seconds',
            'max_delay_seconds',
            'consecutive_failures',
            'circuit_broken',
            'circuit_broken_reason',
            'circuit_broken_at',
        ];

        $existing = array_values(array_filter($columns, fn (string $col) => Schema::hasColumn($tableName, $col)));

        if ($existing !== []) {
            Schema::table($tableName, function (Blueprint $table) use ($existing) {
                if (in_array('circuit_broken', $existing, true)) {
                    $table->dropIndex('crm_ea_circuit_broken_idx');
                }
                $table->dropColumn($existing);
            });
        }
    }
};
