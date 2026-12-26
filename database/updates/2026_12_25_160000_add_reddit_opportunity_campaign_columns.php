<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $campaignsTable = $prefix.'linkedin_campaigns';
        $searchesTable = $prefix.'opportunity_searches';
        $opportunitiesTable = $prefix.'opportunities';

        if (Schema::hasTable($campaignsTable) && ! Schema::hasColumn($campaignsTable, 'per_subreddit_daily_limit')) {
            Schema::table($campaignsTable, function (Blueprint $table) {
                $table->unsignedInteger('per_subreddit_daily_limit')->nullable()->default(2)->after('daily_comment_limit');
            });
        }

        if (Schema::hasTable($searchesTable)) {
            Schema::table($searchesTable, function (Blueprint $table) use ($searchesTable) {
                if (! Schema::hasColumn($searchesTable, 'target_subreddits')) {
                    $table->json('target_subreddits')->nullable()->after('platform');
                }
                if (! Schema::hasColumn($searchesTable, 'excluded_subreddits')) {
                    $table->json('excluded_subreddits')->nullable()->after('target_subreddits');
                }
                if (! Schema::hasColumn($searchesTable, 'max_comment_count')) {
                    $table->unsignedInteger('max_comment_count')->nullable()->after('max_post_age_days');
                }
            });
        }

        if (Schema::hasTable($opportunitiesTable)) {
            Schema::table($opportunitiesTable, function (Blueprint $table) use ($opportunitiesTable) {
                if (! Schema::hasColumn($opportunitiesTable, 'subreddit')) {
                    $table->string('subreddit', 120)->nullable()->index()->after('platform');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'reply_followup_draft')) {
                    $table->text('reply_followup_draft')->nullable()->after('dm_draft');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'comment_removed_at')) {
                    $table->timestamp('comment_removed_at')->nullable()->after('dead_reason');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'comment_removed_reason')) {
                    $table->string('comment_removed_reason', 120)->nullable()->after('comment_removed_at');
                }
                if (! Schema::hasColumn($opportunitiesTable, 'dm_sent_at')) {
                    $table->timestamp('dm_sent_at')->nullable()->after('last_reply_at');
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');
        $campaignsTable = $prefix.'linkedin_campaigns';
        $searchesTable = $prefix.'opportunity_searches';
        $opportunitiesTable = $prefix.'opportunities';

        if (Schema::hasTable($opportunitiesTable)) {
            $dropOpp = array_values(array_filter(
                ['subreddit', 'reply_followup_draft', 'comment_removed_at', 'comment_removed_reason', 'dm_sent_at'],
                fn (string $col) => Schema::hasColumn($opportunitiesTable, $col)
            ));
            if ($dropOpp !== []) {
                Schema::table($opportunitiesTable, function (Blueprint $table) use ($dropOpp) {
                    $table->dropColumn($dropOpp);
                });
            }
        }

        if (Schema::hasTable($searchesTable)) {
            $dropSearch = array_values(array_filter(
                ['target_subreddits', 'excluded_subreddits', 'max_comment_count'],
                fn (string $col) => Schema::hasColumn($searchesTable, $col)
            ));
            if ($dropSearch !== []) {
                Schema::table($searchesTable, function (Blueprint $table) use ($dropSearch) {
                    $table->dropColumn($dropSearch);
                });
            }
        }

        if (Schema::hasTable($campaignsTable) && Schema::hasColumn($campaignsTable, 'per_subreddit_daily_limit')) {
            Schema::table($campaignsTable, function (Blueprint $table) {
                $table->dropColumn('per_subreddit_daily_limit');
            });
        }
    }
};
