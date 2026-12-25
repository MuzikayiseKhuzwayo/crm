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
            if (! Schema::hasColumn($tableName, 'posted_at')) {
                $table->timestamp('posted_at')->nullable()->index()->after('discovered_at');
            }
            if (! Schema::hasColumn($tableName, 'last_activity_at')) {
                $table->timestamp('last_activity_at')->nullable()->after('posted_at');
            }
            if (! Schema::hasColumn($tableName, 'comment_count')) {
                $table->unsignedInteger('comment_count')->nullable()->after('last_activity_at');
            }
            if (! Schema::hasColumn($tableName, 'engagement_score')) {
                $table->unsignedInteger('engagement_score')->nullable()->after('comment_count');
            }
            if (! Schema::hasColumn($tableName, 'dead_flagged_at')) {
                $table->timestamp('dead_flagged_at')->nullable()->index()->after('engagement_score');
            }
            if (! Schema::hasColumn($tableName, 'dead_reason')) {
                $table->string('dead_reason', 64)->nullable()->after('dead_flagged_at');
            }
            if (! Schema::hasColumn($tableName, 'comment_url')) {
                $table->string('comment_url', 1000)->nullable()->after('dead_reason');
            }
            if (! Schema::hasColumn($tableName, 'comment_reply_count')) {
                $table->unsignedInteger('comment_reply_count')->default(0)->after('comment_url');
            }
            if (! Schema::hasColumn($tableName, 'last_reply_at')) {
                $table->timestamp('last_reply_at')->nullable()->index()->after('comment_reply_count');
            }
            if (! Schema::hasColumn($tableName, 'last_reply_author')) {
                $table->string('last_reply_author', 255)->nullable()->after('last_reply_at');
            }
            if (! Schema::hasColumn($tableName, 'last_reply_snippet')) {
                $table->text('last_reply_snippet')->nullable()->after('last_reply_author');
            }
            if (! Schema::hasColumn($tableName, 'reply_checked_at')) {
                $table->timestamp('reply_checked_at')->nullable()->after('last_reply_snippet');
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
                'posted_at',
                'last_activity_at',
                'comment_count',
                'engagement_score',
                'dead_flagged_at',
                'dead_reason',
                'comment_url',
                'comment_reply_count',
                'last_reply_at',
                'last_reply_author',
                'last_reply_snippet',
                'reply_checked_at',
            ];
            $drop = array_values(array_filter($columns, fn (string $col): bool => Schema::hasColumn($tableName, $col)));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
