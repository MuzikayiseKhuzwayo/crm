<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'social_account_healths';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index('crm_sah_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_sah_team_id_idx');
                $table->string('platform', 16)->index('crm_sah_platform_idx');
                $table->string('account_key', 64)->default('default');
                $table->unsignedTinyInteger('score')->default(100);
                $table->string('status', 16)->default('healthy')->index('crm_sah_status_idx');
                $table->string('mode', 16)->default('advisory');
                $table->unsignedTinyInteger('trust_score')->default(35);
                $table->unsignedTinyInteger('velocity_score')->default(25);
                $table->unsignedTinyInteger('engagement_score')->default(25);
                $table->unsignedTinyInteger('friction_score')->default(15);
                $table->timestamp('probation_until')->nullable();
                $table->timestamp('last_incident_at')->nullable();
                $table->string('last_incident_code', 32)->nullable();
                $table->json('details')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamps();

                $table->index(['team_id', 'platform', 'account_key'], 'crm_sah_team_platform_account_idx');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'social_account_healths');
    }
};
