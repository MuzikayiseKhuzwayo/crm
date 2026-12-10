<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        $identitiesTable = $prefix.'channel_identities';
        if (! Schema::hasTable($identitiesTable)) {
            Schema::create($identitiesTable, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->string('slug', 64)->index();
                $table->string('name');
                $table->unsignedBigInteger('brand_voice_id')->nullable()->index();
                $table->unsignedTinyInteger('composite_score')->default(100);
                $table->string('reputation_tier', 24)->default('building')->index();
                $table->string('status', 16)->default('healthy')->index();
                $table->boolean('has_critical_spillover')->default(false);
                $table->boolean('public_proof_enabled')->default(false)->index();
                $table->string('signing_secret', 128)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('last_scored_at')->nullable();
                $table->unsignedBigInteger('user_owner_id')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        $warmupLogsTable = $prefix.'channel_warmup_logs';
        if (! Schema::hasTable($warmupLogsTable)) {
            Schema::create($warmupLogsTable, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->string('channel_type', 16)->index();
                $table->unsignedBigInteger('channel_id')->index();
                $table->unsignedBigInteger('peer_account_id')->nullable();
                $table->string('action', 32)->index();
                $table->string('message_id', 255)->nullable()->index();
                $table->string('status', 24)->default('sent');
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at')->nullable()->index();
                $table->timestamps();
            });
        }

        $emailAccountsTable = $prefix.'email_accounts';
        if (Schema::hasTable($emailAccountsTable)) {
            Schema::table($emailAccountsTable, function (Blueprint $table) use ($emailAccountsTable) {
                if (! Schema::hasColumn($emailAccountsTable, 'channel_identity_id')) {
                    $table->unsignedBigInteger('channel_identity_id')->nullable()->index()->after('team_id');
                }
                if (! Schema::hasColumn($emailAccountsTable, 'cross_warmup_enabled')) {
                    $table->boolean('cross_warmup_enabled')->default(false)->after('warmup_max_limit');
                }
                if (! Schema::hasColumn($emailAccountsTable, 'cross_warmup_daily_target')) {
                    $table->unsignedInteger('cross_warmup_daily_target')->default(5)->after('cross_warmup_enabled');
                }
                if (! Schema::hasColumn($emailAccountsTable, 'cross_warmup_sent_today')) {
                    $table->unsignedInteger('cross_warmup_sent_today')->default(0)->after('cross_warmup_daily_target');
                }
                if (! Schema::hasColumn($emailAccountsTable, 'cross_warmup_sent_date')) {
                    $table->date('cross_warmup_sent_date')->nullable()->after('cross_warmup_sent_today');
                }
            });
        }

        $emailHealthTable = $prefix.'email_domain_healths';
        if (Schema::hasTable($emailHealthTable) && ! Schema::hasColumn($emailHealthTable, 'channel_identity_id')) {
            Schema::table($emailHealthTable, function (Blueprint $table) {
                $table->unsignedBigInteger('channel_identity_id')->nullable()->index()->after('team_id');
            });
        }

        $socialHealthTable = $prefix.'social_account_healths';
        if (Schema::hasTable($socialHealthTable)) {
            Schema::table($socialHealthTable, function (Blueprint $table) use ($socialHealthTable) {
                if (! Schema::hasColumn($socialHealthTable, 'channel_identity_id')) {
                    $table->unsignedBigInteger('channel_identity_id')->nullable()->index()->after('team_id');
                }
                if (! Schema::hasColumn($socialHealthTable, 'warmup_enabled')) {
                    $table->boolean('warmup_enabled')->default(false)->after('mode');
                }
                if (! Schema::hasColumn($socialHealthTable, 'warmup_stage')) {
                    $table->unsignedTinyInteger('warmup_stage')->default(1)->after('warmup_enabled');
                }
                if (! Schema::hasColumn($socialHealthTable, 'warmup_started_at')) {
                    $table->timestamp('warmup_started_at')->nullable()->after('warmup_stage');
                }
                if (! Schema::hasColumn($socialHealthTable, 'warmup_daily_cap_override')) {
                    $table->unsignedInteger('warmup_daily_cap_override')->nullable()->after('warmup_started_at');
                }
                if (! Schema::hasColumn($socialHealthTable, 'warmup_target_cap')) {
                    $table->unsignedInteger('warmup_target_cap')->nullable()->after('warmup_daily_cap_override');
                }
                if (! Schema::hasColumn($socialHealthTable, 'auto_enforced')) {
                    $table->boolean('auto_enforced')->default(false)->after('warmup_target_cap');
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        $socialHealthTable = $prefix.'social_account_healths';
        if (Schema::hasTable($socialHealthTable)) {
            Schema::table($socialHealthTable, function (Blueprint $table) use ($socialHealthTable) {
                $drops = array_values(array_filter([
                    'channel_identity_id',
                    'warmup_enabled',
                    'warmup_stage',
                    'warmup_started_at',
                    'warmup_daily_cap_override',
                    'warmup_target_cap',
                    'auto_enforced',
                ], fn (string $c): bool => Schema::hasColumn($socialHealthTable, $c)));
                if ($drops !== []) {
                    $table->dropColumn($drops);
                }
            });
        }

        $emailHealthTable = $prefix.'email_domain_healths';
        if (Schema::hasTable($emailHealthTable) && Schema::hasColumn($emailHealthTable, 'channel_identity_id')) {
            Schema::table($emailHealthTable, function (Blueprint $table) {
                $table->dropColumn('channel_identity_id');
            });
        }

        $emailAccountsTable = $prefix.'email_accounts';
        if (Schema::hasTable($emailAccountsTable)) {
            Schema::table($emailAccountsTable, function (Blueprint $table) use ($emailAccountsTable) {
                $drops = array_values(array_filter([
                    'channel_identity_id',
                    'cross_warmup_enabled',
                    'cross_warmup_daily_target',
                    'cross_warmup_sent_today',
                    'cross_warmup_sent_date',
                ], fn (string $c): bool => Schema::hasColumn($emailAccountsTable, $c)));
                if ($drops !== []) {
                    $table->dropColumn($drops);
                }
            });
        }

        Schema::dropIfExists($prefix.'channel_warmup_logs');
        Schema::dropIfExists($prefix.'channel_identities');
    }
};
