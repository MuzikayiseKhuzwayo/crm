<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'email_domain_healths';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index('crm_edh_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_edh_team_id_idx');
                $table->string('domain')->index('crm_edh_domain_idx');
                $table->string('dkim_selector')->nullable();
                $table->unsignedTinyInteger('score')->default(0);
                $table->string('status', 16)->default('critical')->index('crm_edh_status_idx');
                $table->string('spf_status', 16)->default('missing');
                $table->string('dkim_status', 16)->default('missing');
                $table->string('dmarc_status', 16)->default('missing');
                $table->string('mx_status', 16)->default('missing');
                $table->string('blacklist_status', 16)->default('pass');
                $table->json('details')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamps();

                $table->index(['team_id', 'domain'], 'crm_edh_team_domain_idx');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'email_domain_healths');
    }
};
