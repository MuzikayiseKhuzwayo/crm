<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'outreach_brand_voices';

        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index('crm_obv_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_obv_team_id_idx');
                $table->string('brand_persona', 64)->index('crm_obv_persona_idx');
                $table->string('display_name');
                $table->text('positioning')->nullable();
                $table->text('voice_rules')->nullable();
                $table->json('banned_phrases')->nullable();
                $table->json('ip_shield_terms')->nullable();
                $table->json('gold_examples')->nullable();
                $table->json('platform_guidelines')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['team_id', 'brand_persona'], 'crm_obv_team_persona_unique');
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        Schema::dropIfExists($prefix.'outreach_brand_voices');
    }
};
