<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        $socialHealthTable = $prefix.'social_account_healths';
        if (Schema::hasTable($socialHealthTable)) {
            Schema::table($socialHealthTable, function (Blueprint $table) use ($socialHealthTable) {
                if (! Schema::hasColumn($socialHealthTable, 'profile_url')) {
                    $table->string('profile_url', 512)->nullable()->after('account_key');
                }
                if (! Schema::hasColumn($socialHealthTable, 'verification_status')) {
                    $table->string('verification_status', 24)->default('unverified')->index()->after('profile_url');
                }
                if (! Schema::hasColumn($socialHealthTable, 'optimization_score')) {
                    $table->unsignedTinyInteger('optimization_score')->nullable()->after('verification_status');
                }
                if (! Schema::hasColumn($socialHealthTable, 'verified_at')) {
                    $table->timestamp('verified_at')->nullable()->after('optimization_score');
                }
            });
        }

        $emailAccountsTable = $prefix.'email_accounts';
        if (Schema::hasTable($emailAccountsTable) && Schema::hasColumn($emailAccountsTable, 'cross_warmup_enabled')) {
            DB::table($emailAccountsTable)
                ->where('is_active', true)
                ->where('circuit_broken', false)
                ->where('cross_warmup_enabled', false)
                ->update(['cross_warmup_enabled' => true]);
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        $socialHealthTable = $prefix.'social_account_healths';
        if (Schema::hasTable($socialHealthTable)) {
            Schema::table($socialHealthTable, function (Blueprint $table) use ($socialHealthTable) {
                $drops = array_values(array_filter([
                    'profile_url',
                    'verification_status',
                    'optimization_score',
                    'verified_at',
                ], fn (string $c): bool => Schema::hasColumn($socialHealthTable, $c)));

                if ($drops !== []) {
                    $table->dropColumn($drops);
                }
            });
        }
    }
};
