<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        if (Schema::hasTable($prefix.'leads')) {
            Schema::table($prefix.'leads', function (Blueprint $table) {
                if (! Schema::hasColumn($table->getTable(), 'instagram')) {
                    $table->string('instagram')->nullable()->index('crm_leads_instagram_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'facebook')) {
                    $table->string('facebook')->nullable()->index('crm_leads_facebook_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'x_handle')) {
                    $table->string('x_handle')->nullable()->index('crm_leads_x_handle_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'skool')) {
                    $table->string('skool')->nullable()->index('crm_leads_skool_idx');
                }
            });
        }

        if (Schema::hasTable($prefix.'people')) {
            Schema::table($prefix.'people', function (Blueprint $table) {
                if (! Schema::hasColumn($table->getTable(), 'instagram')) {
                    $table->string('instagram')->nullable()->index('crm_people_instagram_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'facebook')) {
                    $table->string('facebook')->nullable()->index('crm_people_facebook_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'x_handle')) {
                    $table->string('x_handle')->nullable()->index('crm_people_x_handle_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'skool')) {
                    $table->string('skool')->nullable()->index('crm_people_skool_idx');
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_campaigns')) {
            Schema::table($prefix.'linkedin_campaigns', function (Blueprint $table) {
                if (! Schema::hasColumn($table->getTable(), 'platform')) {
                    $table->string('platform', 32)->default('linkedin')->index('crm_lc_platform_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'account_key')) {
                    $table->string('account_key', 64)->default('default')->index('crm_lc_account_key_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'brand_persona')) {
                    $table->string('brand_persona', 64)->nullable();
                }
                if (! Schema::hasColumn($table->getTable(), 'community_url')) {
                    $table->string('community_url')->nullable();
                }
                if (! Schema::hasColumn($table->getTable(), 'warmup_enabled')) {
                    $table->boolean('warmup_enabled')->default(false);
                }
                if (! Schema::hasColumn($table->getTable(), 'warmup_cap_percent')) {
                    $table->unsignedTinyInteger('warmup_cap_percent')->default(40);
                }
                if (! Schema::hasColumn($table->getTable(), 'daily_follow_limit')) {
                    $table->unsignedInteger('daily_follow_limit')->default(30);
                }
                if (! Schema::hasColumn($table->getTable(), 'daily_like_limit')) {
                    $table->unsignedInteger('daily_like_limit')->default(60);
                }
                if (! Schema::hasColumn($table->getTable(), 'daily_comment_limit')) {
                    $table->unsignedInteger('daily_comment_limit')->default(15);
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_campaign_recipients')) {
            Schema::table($prefix.'linkedin_campaign_recipients', function (Blueprint $table) {
                $addedHandle = false;

                if (! Schema::hasColumn($table->getTable(), 'platform')) {
                    $table->string('platform', 32)->default('linkedin')->index('crm_lcr_platform_idx');
                }
                if (! Schema::hasColumn($table->getTable(), 'profile_url')) {
                    $table->string('profile_url')->nullable();
                }
                if (! Schema::hasColumn($table->getTable(), 'normalized_handle')) {
                    $table->string('normalized_handle')->nullable()->index('crm_lcr_norm_handle_idx');
                    $addedHandle = true;
                }
                if (! Schema::hasColumn($table->getTable(), 'metadata')) {
                    $table->json('metadata')->nullable();
                }

                if ($addedHandle) {
                    $table->index(['team_id', 'platform', 'normalized_handle'], 'crm_lcr_team_plat_handle_idx');
                }
            });

            DB::table($prefix.'linkedin_campaign_recipients')
                ->whereNull('profile_url')
                ->whereNotNull('linkedin_url')
                ->update([
                    'profile_url' => DB::raw('linkedin_url'),
                    'normalized_handle' => DB::raw('normalized_linkedin_slug'),
                ]);
        }

        if (Schema::hasTable($prefix.'linkedin_outreach_events')) {
            Schema::table($prefix.'linkedin_outreach_events', function (Blueprint $table) {
                $added = false;

                if (! Schema::hasColumn($table->getTable(), 'platform')) {
                    $table->string('platform', 32)->default('linkedin');
                    $added = true;
                }
                if (! Schema::hasColumn($table->getTable(), 'account_key')) {
                    $table->string('account_key', 64)->default('default');
                    $added = true;
                }

                if ($added) {
                    $table->index(
                        ['team_id', 'platform', 'account_key', 'action', 'occurred_at'],
                        'crm_loe_team_plat_acct_act_idx'
                    );
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_outreach_messages')) {
            Schema::table($prefix.'linkedin_outreach_messages', function (Blueprint $table) {
                $added = false;

                if (! Schema::hasColumn($table->getTable(), 'platform')) {
                    $table->string('platform', 32)->default('linkedin');
                    $added = true;
                }
                if (! Schema::hasColumn($table->getTable(), 'account_key')) {
                    $table->string('account_key', 64)->default('default');
                    $added = true;
                }

                if ($added) {
                    $table->index(['platform', 'account_key'], 'crm_lom_plat_acct_idx');
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_templates')) {
            Schema::table($prefix.'linkedin_templates', function (Blueprint $table) {
                $added = false;

                if (! Schema::hasColumn($table->getTable(), 'platform')) {
                    $table->string('platform', 32)->default('linkedin');
                    $added = true;
                }
                if (! Schema::hasColumn($table->getTable(), 'account_key')) {
                    $table->string('account_key', 64)->default('default');
                    $added = true;
                }

                if ($added) {
                    $table->index(['platform', 'account_key'], 'crm_lt_plat_acct_idx');
                }
            });
        }
    }

    public function down(): void
    {
        $prefix = config('laravel-crm.db_table_prefix', 'crm_');

        if (Schema::hasTable($prefix.'linkedin_templates')) {
            Schema::table($prefix.'linkedin_templates', function (Blueprint $table) {
                $cols = array_filter(['platform', 'account_key'], fn (string $c) => Schema::hasColumn($table->getTable(), $c));
                if (! empty($cols)) {
                    $table->dropIndex('crm_lt_plat_acct_idx');
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_outreach_messages')) {
            Schema::table($prefix.'linkedin_outreach_messages', function (Blueprint $table) {
                $cols = array_filter(['platform', 'account_key'], fn (string $c) => Schema::hasColumn($table->getTable(), $c));
                if (! empty($cols)) {
                    $table->dropIndex('crm_lom_plat_acct_idx');
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_outreach_events')) {
            Schema::table($prefix.'linkedin_outreach_events', function (Blueprint $table) {
                $cols = array_filter(['platform', 'account_key'], fn (string $c) => Schema::hasColumn($table->getTable(), $c));
                if (! empty($cols)) {
                    $table->dropIndex('crm_loe_team_plat_acct_act_idx');
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_campaign_recipients')) {
            Schema::table($prefix.'linkedin_campaign_recipients', function (Blueprint $table) {
                if (Schema::hasColumn($table->getTable(), 'normalized_handle')) {
                    $table->dropIndex('crm_lcr_team_plat_handle_idx');
                    $table->dropIndex('crm_lcr_norm_handle_idx');
                }
                if (Schema::hasColumn($table->getTable(), 'platform')) {
                    $table->dropIndex('crm_lcr_platform_idx');
                }
                $cols = array_filter(['platform', 'profile_url', 'normalized_handle', 'metadata'], fn (string $c) => Schema::hasColumn($table->getTable(), $c));
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable($prefix.'linkedin_campaigns')) {
            Schema::table($prefix.'linkedin_campaigns', function (Blueprint $table) {
                if (Schema::hasColumn($table->getTable(), 'platform')) {
                    $table->dropIndex('crm_lc_platform_idx');
                }
                if (Schema::hasColumn($table->getTable(), 'account_key')) {
                    $table->dropIndex('crm_lc_account_key_idx');
                }
                $cols = array_filter([
                    'platform',
                    'account_key',
                    'brand_persona',
                    'community_url',
                    'warmup_enabled',
                    'warmup_cap_percent',
                    'daily_follow_limit',
                    'daily_like_limit',
                    'daily_comment_limit',
                ], fn (string $c) => Schema::hasColumn($table->getTable(), $c));
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        foreach (['people', 'leads'] as $tableName) {
            if (Schema::hasTable($prefix.$tableName)) {
                Schema::table($prefix.$tableName, function (Blueprint $table) use ($tableName) {
                    $cols = [];
                    foreach (['instagram', 'facebook', 'x_handle', 'skool'] as $col) {
                        if (Schema::hasColumn($table->getTable(), $col)) {
                            $table->dropIndex("crm_{$tableName}_{$col}_idx");
                            $cols[] = $col;
                        }
                    }
                    if (! empty($cols)) {
                        $table->dropColumn($cols);
                    }
                });
            }
        }
    }
};
