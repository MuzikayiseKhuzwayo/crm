<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'opportunities';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'dm_draft')) {
                $table->text('dm_draft')->nullable()->after('ai_draft');
            }
            if (! Schema::hasColumn($tableName, 'draft_mode')) {
                $table->string('draft_mode', 32)->default('helpful')->after('dm_draft');
            }
            if (! Schema::hasColumn($tableName, 'draft_size')) {
                $table->string('draft_size', 16)->default('medium')->after('draft_mode');
            }
            if (! Schema::hasColumn($tableName, 'draft_history_json')) {
                $table->json('draft_history_json')->nullable()->after('draft_size');
            }
            if (! Schema::hasColumn($tableName, 'base_intent_score')) {
                $table->unsignedTinyInteger('base_intent_score')->nullable()->after('intent_score');
            }
            if (! Schema::hasColumn($tableName, 'author_touchpoint_count')) {
                $table->unsignedInteger('author_touchpoint_count')->default(0)->index()->after('base_intent_score');
            }
            if (! Schema::hasColumn($tableName, 'relationship_stage')) {
                $table->string('relationship_stage', 24)->default('cold')->index()->after('author_touchpoint_count');
            }
        });
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $tableName = $prefix.'opportunities';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $columns = [
                'dm_draft',
                'draft_mode',
                'draft_size',
                'draft_history_json',
                'base_intent_score',
                'author_touchpoint_count',
                'relationship_stage',
            ];
            $drop = array_values(array_filter($columns, fn (string $col): bool => Schema::hasColumn($tableName, $col)));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
