<?php

namespace VentureDrake\LaravelCrm\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class TestSchema
{
    public static function up(): void
    {
        $prefix = config('laravel-crm.db_table_prefix');

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name');
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password')->nullable();
                $table->boolean('crm_access')->default(true);
                $table->text('crm_permissions')->nullable();
                // Drives the stub's hasRole(); permissive when null.
                $table->text('crm_roles')->nullable();
                $table->timestamp('last_online_at')->nullable();
                // Added in production by add_mailing_list_to_users_table.php.stub
                $table->boolean('mailing_list')->default(true);
                $table->unsignedBigInteger('current_crm_team_id')->nullable();
                $table->unsignedBigInteger('current_team_id')->nullable();
                $table->text('team_ids')->nullable();
                $table->rememberToken();
                $table->timestamps();
            });
        }

        // Jetstream's tenancy pivot. Not a CRM migration, but UserController::store()
        // and UserIndex::users() both hard-require it when laravel-crm.teams is on.
        if (! Schema::hasTable('team_user')) {
            Schema::create('team_user', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('team_id');
                $table->unsignedBigInteger('user_id');
                $table->string('role')->nullable();
                $table->timestamps();
            });
        }

        // The CRM's own team grouping (crm_teams / crm_team_user). Note these are
        // NOT prefixed by db_table_prefix in the production stub either.
        if (! Schema::hasTable('crm_teams')) {
            Schema::create('crm_teams', function (Blueprint $table) {
                $table->bigIncrements('id');
                // Added in production by add_team_id_to_laravel_crm_tables.php.stub;
                // the BelongsToTeams global scope on Team requires it.
                $table->unsignedBigInteger('team_id')->nullable();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('team_owner_id')->nullable();
                $table->string('name');
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('crm_team_user')) {
            Schema::create('crm_team_user', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('crm_team_id');
                $table->unsignedBigInteger('user_id');
                $table->timestamps();
            });
        }

        Schema::create($prefix.'settings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->text('value')->nullable();
            $table->string('label')->nullable();
            $table->boolean('global')->default(false);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'organizations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('vat_number')->nullable();
            $table->string('website_url')->nullable();
            $table->string('linkedin')->nullable();
            $table->integer('number_of_employees')->nullable();
            $table->bigInteger('annual_revenue')->nullable();
            $table->bigInteger('total_money_raised')->nullable();
            $table->unsignedBigInteger('organization_type_id')->nullable();
            $table->unsignedBigInteger('timezone_id')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('industry_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'people', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('title')->nullable();
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('maiden_name')->nullable();
            $table->date('birthday')->nullable();
            $table->string('gender')->nullable();
            $table->text('description')->nullable();
            $table->string('linkedin')->nullable();
            $table->string('instagram')->nullable()->index();
            $table->string('facebook')->nullable()->index();
            $table->string('x_handle')->nullable()->index();
            $table->string('skool')->nullable()->index();
            $table->string('twitter')->nullable();
            $table->string('website')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'emails', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('address');
            $table->boolean('primary')->default(false);
            $table->boolean('subscribed')->default(true);
            $table->timestamp('unsubscribed_at')->nullable();
            $table->string('type')->default('work')->nullable();
            $table->morphs('emailable');
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'phones', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('number');
            $table->boolean('primary')->default(false);
            $table->boolean('subscribed')->default(false);
            $table->timestamp('unsubscribed_at')->nullable();
            $table->string('type')->default('work')->nullable();
            $table->morphs('phoneable');
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'addresses', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name')->nullable();
            $table->string('address')->nullable();
            $table->string('line')->nullable();
            $table->string('line1')->nullable();
            $table->string('line2')->nullable();
            $table->string('line3')->nullable();
            $table->string('code')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable();
            $table->morphs('addressable');
            $table->boolean('primary')->default(false);
            $table->unsignedBigInteger('address_type_id')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('phone_id')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'lead_statuses', function (Blueprint $table) {
            $table->smallIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->smallInteger('order')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'lead_sources', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'pipelines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            $table->string('model');
            $table->boolean('default')->default(false);
            $table->integer('order')->default(0);
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'pipeline_stages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('pipeline_id');
            $table->unsignedBigInteger('pipeline_stage_probability_id')->nullable();
            $table->integer('order')->default(0);
            $table->string('color')->nullable();
            $table->integer('probability')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'leads', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('lead_id')->nullable();
            $table->string('prefix')->nullable();
            $table->unsignedInteger('number')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->json('conversation_intelligence')->nullable();
            $table->timestamp('conversation_intelligence_synced_at')->nullable();
            $table->json('channel_reachability')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->string('linkedin')->nullable();
            $table->string('instagram')->nullable()->index();
            $table->string('facebook')->nullable()->index();
            $table->string('x_handle')->nullable()->index();
            $table->string('skool')->nullable()->index();
            $table->string('twitter')->nullable();
            $table->string('website')->nullable();
            $table->unsignedSmallInteger('lead_status_id')->nullable();
            $table->unsignedBigInteger('lead_source_id')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->integer('pipeline_stage_order')->nullable();
            $table->integer('pipeline_order')->nullable();
            $table->boolean('qualified')->default(false);
            $table->string('relay_status')->nullable()->default('active');
            $table->integer('relay_order')->nullable()->default(1);
            $table->datetime('relay_activated_at')->nullable();
            $table->datetime('relay_fallen_off_at')->nullable();
            $table->datetime('expected_close')->nullable();
            $table->datetime('converted_at')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'deals', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('deal_id')->nullable();
            $table->string('prefix')->nullable();
            $table->unsignedInteger('number')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->integer('pipeline_stage_order')->nullable();
            $table->integer('pipeline_order')->nullable();
            $table->boolean('qualified')->default(false);
            $table->datetime('expected_close')->nullable();
            $table->datetime('closed_at')->nullable();
            $table->string('closed_status')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'deal_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('deal_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variation_id')->nullable();
            $table->text('comments')->nullable();
            $table->integer('order')->nullable();
            $table->integer('price')->nullable();
            $table->decimal('quantity', 15, 3)->nullable();
            $table->decimal('tax_rate')->nullable();
            $table->integer('tax_amount')->nullable();
            $table->integer('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'labels', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('hex')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'labelables', function (Blueprint $table) use ($prefix) {
            $table->bigInteger('label_id');
            $table->bigInteger($prefix.'labelable_id');
            $table->string($prefix.'labelable_type');
        });

        Schema::create($prefix.'industries', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'timezones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('offset')->nullable();
            $table->string('diff_from_gtm')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'organization_types', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'contact_types', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'contacts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->morphs('contactable');
            $table->morphs('entityable');
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create($prefix.'calls', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->datetime('start_at')->nullable();
            $table->datetime('finish_at')->nullable();
            $table->string('location')->nullable();
            $table->boolean('reminder_email')->default(false);
            $table->boolean('reminder_sms')->default(false);
            $table->nullableMorphs('callable');
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'meetings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('ical_uid', 255)->nullable()->index();
            $table->string('calendar_source', 64)->nullable()->index();
            $table->string('calendar_account', 255)->nullable()->index();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->datetime('start_at')->nullable();
            $table->datetime('finish_at')->nullable();
            $table->string('location')->nullable();
            $table->string('meeting_url', 2048)->nullable();
            $table->json('attendees')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->boolean('reminder_email')->default(false);
            $table->boolean('reminder_sms')->default(false);
            $table->nullableMorphs('meetingable');
            $table->timestamp('meetingable_manually_linked_at')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'lunches', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->datetime('start_at')->nullable();
            $table->datetime('finish_at')->nullable();
            $table->string('location')->nullable();
            $table->boolean('reminder_email')->default(false);
            $table->boolean('reminder_sms')->default(false);
            $table->nullableMorphs('lunchable');
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'notes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->text('content');
            $table->morphs('noteable');
            $table->boolean('pinned')->default(false);
            $table->datetime('noted_at')->nullable();
            $table->unsignedBigInteger('related_note_id')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'activities', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('log_name')->default('default');
            $table->string('description')->nullable();
            $table->nullableMorphs('causeable');
            $table->nullableMorphs('timelineable');
            $table->nullableMorphs('recordable');
            $table->string('event')->nullable();
            $table->string('location')->nullable();
            $table->json('properties')->nullable();
            $table->json('modified')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('url')->nullable();
            $table->string('user_agent')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'files', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->morphs('fileable');
            $table->string('file');
            $table->string('name')->nullable();
            $table->string('title')->nullable();
            $table->string('format')->nullable();
            $table->string('filesize')->nullable();
            $table->string('mime')->nullable();
            $table->string('disk')->default('local');
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'tasks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->datetime('start_at')->nullable();
            $table->datetime('due_at')->nullable();
            $table->datetime('completed_at')->nullable();
            $table->datetime('uncompleted_at')->nullable();
            $table->text('uncompleted_reason')->nullable();
            $table->boolean('reminder_email')->default(false);
            $table->boolean('reminder_sms')->default(false);
            $table->nullableMorphs('taskable');
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'fields', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            // add_label_type_to_laravel_crm_fields_table drops `key` outright, so no
            // production schema still requires it. Kept nullable rather than removed so
            // any host still on the pre-drop schema keeps resolving.
            $table->string('key')->nullable();
            $table->string('type')->nullable();
            $table->string('label_type')->nullable();
            $table->string('default')->nullable();
            $table->boolean('system')->default(false);
            $table->unsignedBigInteger('field_group_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'field_groups', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('name');
            // The shipped table has no `model` column — a group is bound to its
            // models through crm_field_models. Kept nullable rather than dropped
            // so nothing that happened to write it starts failing.
            $table->string('model')->nullable();
            $table->string('handle')->nullable();
            $table->boolean('system')->default(false);
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'field_models', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('field_id');
            $table->string('model');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'field_options', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('field_id');
            $table->string('value');
            $table->string('label')->nullable();
            $table->integer('order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'field_values', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('field_id');
            $table->morphs('field_valueable');
            $table->text('value')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // -------------------------------------------------------------------
        // Commerce tables (customers, products, quotes, orders, invoices)
        // -------------------------------------------------------------------

        Schema::create($prefix.'customers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('customerable_type')->nullable();
            $table->unsignedBigInteger('customerable_id')->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'tax_rates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('rate');
            $table->boolean('default')->default(false);
            $table->string('tax_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'product_categories', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Core ships no migration stub for product_attributes, but the model, controller
        // and routes all exist. Mirrors the product_categories shape so the routes are
        // exercisable in tests.
        Schema::create($prefix.'product_attributes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('barcode')->nullable();
            $table->string('unit')->nullable();
            $table->decimal('tax_rate')->nullable();
            $table->unsignedBigInteger('tax_rate_id')->nullable();
            $table->unsignedBigInteger('product_category_id')->nullable();
            $table->string('purchase_account')->nullable();
            $table->string('sales_account')->nullable();
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'product_variations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('name')->nullable();
            $table->string('code')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'product_prices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variation_id')->nullable();
            $table->integer('unit_price')->nullable();
            $table->integer('cost_per_unit')->nullable();
            $table->integer('direct_cost')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->boolean('default')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'quotes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('deal_id')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('quote_id')->nullable();
            $table->string('prefix')->nullable();
            $table->integer('number')->nullable();
            $table->string('reference')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->datetime('issue_at')->nullable();
            $table->datetime('expire_at')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->integer('subtotal')->nullable();
            $table->integer('discount')->nullable();
            $table->integer('tax')->nullable();
            $table->integer('adjustments')->nullable();
            $table->integer('total')->nullable();
            $table->text('terms')->nullable();
            $table->string('pdf_template')->nullable();
            $table->datetime('accepted_at')->nullable();
            $table->datetime('rejected_at')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->integer('pipeline_stage_order')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'delivery_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('delivery_id');
            // Present in production since the create stub; Order::deliveryComplete()
            // draws down against it.
            $table->unsignedBigInteger('order_product_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variation_id')->nullable();
            $table->text('comments')->nullable();
            $table->integer('order')->nullable();
            $table->decimal('quantity', 15, 3)->nullable();
            $table->integer('price')->nullable();
            $table->decimal('tax_rate')->nullable();
            $table->integer('tax_amount')->nullable();
            $table->integer('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'address_types', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'deliveries', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->integer('pipeline_stage_order')->nullable();
            $table->string('delivery_id')->nullable();
            $table->string('prefix')->nullable();
            $table->integer('number')->nullable();
            $table->string('reference')->nullable();
            $table->string('pdf_template')->nullable();
            $table->datetime('delivery_initiated')->nullable();
            $table->datetime('delivery_shipped')->nullable();
            $table->datetime('delivery_expected')->nullable();
            $table->datetime('delivered_on')->nullable();
            $table->text('description')->nullable();
            $table->text('terms')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'quote_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('quote_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variation_id')->nullable();
            $table->text('comments')->nullable();
            $table->integer('order')->nullable();
            $table->integer('price')->nullable();
            $table->decimal('quantity', 15, 3)->nullable();
            $table->decimal('tax_rate')->nullable();
            $table->integer('tax_amount')->nullable();
            $table->integer('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'orders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('deal_id')->nullable();
            $table->unsignedBigInteger('quote_id')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->text('description')->nullable();
            $table->string('reference')->nullable();
            $table->string('order_id')->nullable();
            $table->string('prefix')->nullable();
            $table->integer('number')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->integer('subtotal')->nullable();
            $table->integer('discount')->nullable();
            $table->integer('tax')->nullable();
            $table->integer('adjustments')->nullable();
            $table->integer('total')->nullable();
            $table->string('pdf_template')->nullable();
            $table->text('terms')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->integer('pipeline_stage_order')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'order_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('quote_product_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variation_id')->nullable();
            $table->text('comments')->nullable();
            $table->integer('order')->nullable();
            $table->integer('price')->nullable();
            $table->decimal('quantity', 15, 3)->nullable();
            $table->decimal('tax_rate')->nullable();
            $table->integer('tax_amount')->nullable();
            $table->integer('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'invoices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->string('reference')->nullable();
            $table->string('invoice_id');
            $table->string('prefix')->nullable();
            $table->unsignedBigInteger('number')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->integer('subtotal')->nullable();
            $table->integer('discount')->nullable();
            $table->integer('tax')->nullable();
            $table->integer('adjustments')->nullable();
            $table->integer('total')->nullable();
            $table->text('terms')->nullable();
            $table->string('pdf_template')->nullable();
            $table->boolean('sent')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->string('sent_to', 255)->nullable();
            $table->string('sent_cc', 255)->nullable();
            $table->unsignedBigInteger('sent_by_user_id')->nullable();
            $table->integer('amount_due')->nullable();
            $table->integer('amount_paid')->nullable();
            $table->datetime('fully_paid_at')->nullable();
            $table->string('payment_url', 2048)->nullable();
            $table->string('payment_provider', 64)->nullable();
            $table->string('paypal_order_id', 128)->nullable()->index();
            $table->string('paypal_capture_id', 128)->nullable()->index();
            $table->json('payment_metadata')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->integer('pipeline_stage_order')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'paypal_transactions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable()->index();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->string('transaction_id', 128)->unique();
            $table->string('order_id', 128)->nullable()->index();
            $table->string('event_code', 32)->nullable();
            $table->string('status', 32)->default('S')->index();
            $table->string('direction', 16)->default('incoming')->index();
            $table->integer('gross_amount')->default(0);
            $table->integer('fee_amount')->default(0);
            $table->integer('net_amount')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('payer_email', 255)->nullable()->index();
            $table->string('payer_name', 255)->nullable();
            $table->string('subject', 255)->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();
            $table->unsignedBigInteger('person_id')->nullable()->index();
            $table->string('source', 32)->default('sync');
            $table->timestamp('transacted_at')->nullable()->index();
            $table->json('raw_payload')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'invoice_lines', function (Blueprint $table) {
            // ...existing code...
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('order_product_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variation_id')->nullable();
            $table->text('description')->nullable();
            $table->text('comments')->nullable();
            $table->integer('order')->nullable();
            $table->integer('price')->nullable();
            $table->decimal('quantity', 15, 3)->nullable();
            $table->decimal('tax_rate')->nullable();
            $table->integer('tax_amount')->nullable();
            $table->integer('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'purchase_orders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();
            $table->integer('pipeline_stage_order')->nullable();
            $table->string('reference')->nullable();
            $table->string('purchase_order_id')->nullable();
            $table->string('prefix')->nullable();
            $table->unsignedBigInteger('number')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('delivery_date')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->integer('subtotal')->nullable();
            $table->integer('discount')->nullable();
            $table->integer('tax')->nullable();
            $table->integer('adjustments')->nullable();
            $table->integer('total')->nullable();
            $table->string('delivery_type')->default('deliver');
            $table->string('pdf_template')->nullable();
            $table->text('delivery_instructions')->nullable();
            $table->text('terms')->nullable();
            $table->boolean('sent')->default(false);
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'purchase_order_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variation_id')->nullable();
            $table->text('description')->nullable();
            $table->text('comments')->nullable();
            $table->integer('order')->nullable();
            $table->integer('price')->nullable();
            $table->decimal('quantity', 15, 3)->nullable();
            $table->decimal('tax_rate')->nullable();
            $table->integer('tax_amount')->nullable();
            $table->integer('amount')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'xero_purchase_orders', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->string('xero_type')->nullable();
            $table->string('xero_id')->nullable();
            $table->string('number')->nullable();
            $table->string('reference')->nullable();
            $table->integer('subtotal')->nullable();
            $table->integer('total_tax')->nullable();
            $table->integer('total')->nullable();
            $table->string('status')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('delivery_date')->nullable();
            $table->string('line_amount_types')->nullable();
            $table->string('currency_code', 3)->nullable();
            $table->datetime('xero_updated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'xero_invoices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('xero_type')->nullable();
            $table->string('xero_id')->nullable();
            $table->string('number')->nullable();
            $table->string('reference')->nullable();
            $table->integer('subtotal')->nullable();
            $table->integer('total_tax')->nullable();
            $table->integer('total')->nullable();
            $table->string('status')->nullable();
            $table->integer('amount_due')->nullable();
            $table->integer('amount_paid')->nullable();
            $table->integer('amount_credited')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('due_date')->nullable();
            $table->string('line_amount_types')->nullable();
            $table->string('currency_code', 3)->nullable();
            $table->datetime('fully_paid_at')->nullable();
            $table->datetime('xero_updated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // The organizations and products index pages both render a Xero badge
        // off these, so the tables have to exist for those tables to render at
        // all — even on an install with no Xero connection.
        Schema::create($prefix.'xero_contacts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->string('xero_id')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->nullable();
            $table->datetime('xero_updated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'xero_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('xero_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->datetime('xero_updated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // -------------------------------------------------------------------
        // Email & SMS marketing tables
        // -------------------------------------------------------------------

        Schema::create($prefix.'email_templates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->string('subject');
            $table->string('preview_text')->nullable();
            $table->longText('body')->nullable();
            $table->boolean('is_system')->default(false);
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'email_campaigns', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('campaign_id')->nullable();
            $table->unsignedInteger('number')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->string('subject');
            $table->string('preview_text')->nullable();
            $table->longText('body')->nullable();
            $table->unsignedBigInteger('email_template_id')->nullable();
            $table->json('audience_filters')->nullable();
            $table->unsignedBigInteger('email_account_id')->nullable();
            $table->boolean('rotation_enabled')->default(false);
            $table->string('status')->default('draft');
            $table->timestamp('scheduled_at')->nullable();
            $table->string('timezone')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('opens_count')->default(0);
            $table->unsignedInteger('unique_opens_count')->default(0);
            $table->unsignedInteger('clicks_count')->default(0);
            $table->unsignedInteger('unique_clicks_count')->default(0);
            $table->unsignedInteger('unsubscribes_count')->default(0);
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'email_campaign_recipients', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('email_campaign_id');
            $table->unsignedBigInteger('email_account_id')->nullable();
            $table->unsignedBigInteger('email_id')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->string('address')->nullable();
            $table->string('tracking_token', 64)->nullable();
            $table->string('status')->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('first_opened_at')->nullable();
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedInteger('opens_count')->default(0);
            $table->timestamp('first_clicked_at')->nullable();
            $table->timestamp('last_clicked_at')->nullable();
            $table->unsignedInteger('clicks_count')->default(0);
            $table->timestamp('unsubscribed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'channel_identities', function (Blueprint $table) {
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

        Schema::create($prefix.'channel_warmup_logs', function (Blueprint $table) {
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

        Schema::create($prefix.'email_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->index();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('channel_identity_id')->nullable()->index();
            $table->unsignedBigInteger('user_owner_id')->nullable()->index();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->string('name');
            $table->string('from_email');
            $table->string('from_name')->nullable();
            $table->string('reply_to')->nullable();
            $table->string('driver', 32)->default('smtp')->index();
            $table->text('credentials')->nullable();
            $table->unsignedInteger('daily_limit')->default(50);
            $table->unsignedInteger('sent_today')->default(0);
            $table->date('sent_today_date')->nullable();
            $table->boolean('warmup_enabled')->default(false);
            $table->timestamp('warmup_started_at')->nullable();
            $table->unsignedInteger('warmup_start_limit')->default(5);
            $table->unsignedInteger('warmup_daily_increment')->default(5);
            $table->unsignedInteger('warmup_max_limit')->default(50);
            $table->boolean('cross_warmup_enabled')->default(true);
            $table->unsignedInteger('cross_warmup_daily_target')->default(5);
            $table->unsignedInteger('cross_warmup_sent_today')->default(0);
            $table->date('cross_warmup_sent_date')->nullable();
            $table->unsignedInteger('min_delay_seconds')->default(30);
            $table->unsignedInteger('max_delay_seconds')->default(120);
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->boolean('circuit_broken')->default(false)->index('crm_ea_circuit_broken_idx');
            $table->text('circuit_broken_reason')->nullable();
            $table->timestamp('circuit_broken_at')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_default')->default(false)->index();
            $table->timestamp('last_verified_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'email_domain_healths', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->index();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('channel_identity_id')->nullable()->index();
            $table->string('domain')->index();
            $table->string('dkim_selector')->nullable();
            $table->unsignedTinyInteger('score')->default(0);
            $table->string('status', 16)->default('critical')->index();
            $table->string('spf_status', 16)->default('missing');
            $table->string('dkim_status', 16)->default('missing');
            $table->string('dmarc_status', 16)->default('missing');
            $table->string('mx_status', 16)->default('missing');
            $table->string('blacklist_status', 16)->default('pass');
            $table->json('details')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('discovery_sweep_requested_at')->nullable();
            $table->timestamp('last_discovery_sweep_at')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'social_account_healths', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->index();
            $table->unsignedBigInteger('team_id')->nullable()->index();
            $table->unsignedBigInteger('channel_identity_id')->nullable()->index();
            $table->string('platform', 16)->index();
            $table->string('account_key', 64)->default('default');
            $table->string('profile_url', 512)->nullable();
            $table->string('verification_status', 24)->default('unverified')->index();
            $table->unsignedTinyInteger('optimization_score')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedTinyInteger('score')->default(100);
            $table->string('status', 16)->default('healthy')->index();
            $table->string('mode', 16)->default('advisory');
            $table->boolean('warmup_enabled')->default(false);
            $table->unsignedTinyInteger('warmup_stage')->default(1);
            $table->timestamp('warmup_started_at')->nullable();
            $table->unsignedInteger('warmup_daily_cap_override')->nullable();
            $table->unsignedInteger('warmup_target_cap')->nullable();
            $table->boolean('auto_enforced')->default(false);
            $table->unsignedTinyInteger('trust_score')->default(35);
            $table->unsignedTinyInteger('velocity_score')->default(25);
            $table->unsignedTinyInteger('engagement_score')->default(25);
            $table->unsignedTinyInteger('friction_score')->default(15);
            $table->timestamp('probation_until')->nullable();
            $table->timestamp('last_incident_at')->nullable();
            $table->string('last_incident_code', 32)->nullable();
            $table->json('details')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('discovery_sweep_requested_at')->nullable();
            $table->timestamp('last_discovery_sweep_at')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'sms_templates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('body')->nullable();
            $table->boolean('is_system')->default(false);
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'sms_campaigns', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->string('campaign_id')->nullable();
            $table->unsignedInteger('number')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('body')->nullable();
            $table->string('from')->nullable();
            $table->string('driver', 32)->nullable()->index();
            $table->unsignedBigInteger('sms_template_id')->nullable();
            $table->json('audience_filters')->nullable();
            $table->string('status')->default('draft');
            $table->timestamp('scheduled_at')->nullable();
            $table->string('timezone')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('clicks_count')->default(0);
            $table->unsignedInteger('unique_clicks_count')->default(0);
            $table->unsignedInteger('unsubscribes_count')->default(0);
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'sms_campaign_recipients', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('sms_campaign_id');
            $table->unsignedBigInteger('phone_id')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->string('tracking_token', 64)->nullable();
            $table->string('status')->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('first_clicked_at')->nullable();
            $table->timestamp('last_clicked_at')->nullable();
            $table->unsignedInteger('clicks_count')->default(0);
            $table->timestamp('unsubscribed_at')->nullable();
            $table->string('clicksend_message_id')->nullable();
            $table->string('provider', 64)->nullable();
            $table->string('provider_message_id', 255)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'feature_statuses', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('color')->nullable();
            $table->tinyInteger('order')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_closed')->default(false);
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'features', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedInteger('number')->nullable();
            $table->string('feature_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->boolean('is_public')->default(true);
            $table->unsignedInteger('votes_count')->default(0);
            $table->unsignedInteger('comments_count')->default(0);
            $table->unsignedInteger('views_count')->default(0);
            $table->unsignedBigInteger('feature_status_id')->nullable();
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'feature_comments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('feature_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->text('body');
            $table->boolean('is_admin_reply')->default(false);
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'feature_votes', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('feature_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->unique(['feature_id', 'user_id']);
        });

        Schema::create($prefix.'feature_views', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('feature_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('viewed_at');
        });

        Schema::create($prefix.'user_invitations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->string('code', 64)->unique();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('email');
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('invited_by')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'monitors', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->string('monitor_id')->nullable();
            $table->unsignedInteger('number')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name')->nullable();
            $table->text('description')->nullable();
            $table->string('type')->default('https');
            $table->string('url', 1024);
            $table->string('host')->nullable();
            $table->string('method', 16)->default('GET');
            $table->json('headers')->nullable();
            $table->text('body')->nullable();
            $table->unsignedInteger('expected_status_code')->default(200);
            $table->unsignedInteger('interval')->default(5);
            $table->unsignedInteger('timeout')->default(30);
            $table->boolean('is_active')->default(true);
            $table->boolean('uptime_enabled')->default(true);
            $table->boolean('ssl_enabled')->default(false);
            $table->unsignedInteger('perf_threshold_ms')->nullable();
            $table->unsignedInteger('downtime_minutes_before_alert')->nullable();
            $table->string('last_status')->nullable();
            $table->unsignedInteger('last_response_time')->nullable();
            $table->unsignedInteger('last_status_code')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_status_changed_at')->nullable();
            $table->timestamp('down_since_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('perf_notified_at')->nullable();
            $table->timestamp('recovered_notified_at')->nullable();
            $table->timestamp('ssl_last_checked_at')->nullable();
            $table->string('ssl_status')->nullable();
            $table->string('ssl_issuer')->nullable();
            $table->timestamp('ssl_expires_at')->nullable();
            $table->timestamp('ssl_notified_at')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->unsignedBigInteger('user_restored_id')->nullable();
            $table->unsignedBigInteger('user_owner_id')->nullable();
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'monitor_checks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('monitor_id');
            $table->string('type')->default('http');
            $table->string('status');
            $table->unsignedInteger('response_time')->nullable();
            $table->unsignedInteger('status_code')->nullable();
            $table->text('error_message')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('ssl_expires_at')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();
        });

        // Chat tables. Mirrors create_laravel_crm_chat_tables.php.stub, with the two
        // follow-up patch stubs folded in (chat_conversations.lead_id and
        // chat_messages.visitor_read_at). FK constraints omitted per this file's convention.
        Schema::create($prefix.'chat_widgets', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('public_key', 64)->unique();
            $table->string('name');
            $table->string('welcome_message')->nullable();
            $table->string('color', 16)->default('#2563eb');
            $table->string('position', 16)->default('bottom-right');
            $table->json('allowed_origins')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'chat_visitors', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('chat_widget_id');
            $table->string('visitor_token', 64)->unique();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('current_url', 1024)->nullable();
            $table->string('country_code', 8)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedBigInteger('person_id')->nullable();
            $table->timestamps();
        });

        Schema::create($prefix.'chat_conversations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->string('chat_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('chat_widget_id');
            $table->unsignedBigInteger('chat_visitor_id');
            $table->string('subject')->nullable();
            $table->string('status')->default('open');
            $table->unsignedBigInteger('user_assigned_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('user_created_id')->nullable();
            $table->unsignedBigInteger('user_updated_id')->nullable();
            $table->unsignedBigInteger('user_deleted_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create($prefix.'chat_messages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('external_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('chat_conversation_id');
            $table->string('sender_type');
            $table->unsignedBigInteger('sender_id')->nullable();
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('visitor_read_at')->nullable();
            $table->timestamps();
        });

        // Business Development & Commercial Telemetry Tables
        if (! Schema::hasTable($prefix.'contracts')) {
            Schema::create($prefix.'contracts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->index()->nullable();
                $table->unsignedBigInteger('deal_id')->index();
                $table->unsignedBigInteger('organization_id')->index()->nullable();
                $table->string('contract_type')->default('direct');
                $table->integer('term_months')->default(12);
                $table->string('payment_terms')->nullable();
                $table->string('sla_commitment_level')->default('standard');
                $table->boolean('sla_penalty_clause')->default(false);
                $table->decimal('partner_rev_share_percent', 5, 2)->default(0.00);
                $table->decimal('annual_price_escalation_percent', 5, 2)->default(0.00);
                $table->bigInteger('minimum_commitment_amount')->default(0);
                $table->decimal('bespoke_work_ratio', 5, 2)->default(0.00);
                $table->boolean('is_referenceable')->default(false);
                $table->boolean('is_design_partner')->default(false);
                $table->timestamp('kickoff_at')->nullable();
                $table->timestamp('signed_at')->nullable();
                $table->timestamp('renewed_at')->nullable();
                $table->string('renewal_status')->default('pending');
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->unsignedBigInteger('user_deleted_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'handoff_gates')) {
            Schema::create($prefix.'handoff_gates', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->index()->nullable();
                $table->unsignedBigInteger('deal_id')->index();
                $table->string('gate_type');
                $table->string('status')->default('pending');
                $table->unsignedBigInteger('cleared_by_user_id')->nullable();
                $table->timestamp('cleared_at')->nullable();
                $table->text('rejection_reason')->nullable();
                $table->json('metadata')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($prefix.'partner_profiles')) {
            Schema::create($prefix.'partner_profiles', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->index()->nullable();
                $table->unsignedBigInteger('organization_id')->index();
                $table->string('partner_tier')->default('referral');
                $table->string('status')->default('prospect');
                $table->string('region_code')->nullable();
                $table->timestamp('recruited_at')->nullable();
                $table->timestamp('first_sale_at')->nullable();
                $table->timestamp('last_deal_at')->nullable();
                $table->bigInteger('total_sourced_pipeline_amount')->default(0);
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->unsignedBigInteger('user_deleted_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'deal_derisking')) {
            Schema::create($prefix.'deal_derisking', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->index()->nullable();
                $table->unsignedBigInteger('deal_id')->index();
                $table->unsignedBigInteger('competitor_id')->nullable();
                $table->text('problem_statement')->nullable();
                $table->text('pitfalls_identified')->nullable();
                $table->text('unique_insight')->nullable();
                $table->text('execution_plan')->nullable();
                $table->boolean('commercial_thesis_validated')->nullable();
                $table->timestamp('loi_signed_at')->nullable();
                $table->timestamp('pilot_converted_at')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($prefix.'telemetry_events')) {
            Schema::create($prefix.'telemetry_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->index()->nullable();
                $table->string('event_name')->index();
                $table->string('entity_type');
                $table->string('entity_id')->index();
                $table->string('ansoff_quadrant')->index();
                $table->string('pirate_stage')->index();
                $table->string('metric_key')->index();
                $table->decimal('metric_value', 15, 4)->default(0.0000);
                $table->json('payload')->nullable();
                $table->timestamp('recorded_at')->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($prefix.'processing_performance_logs')) {
            Schema::create($prefix.'processing_performance_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->string('trace_id')->index();
                $table->string('stage')->index();
                $table->decimal('latency_ms', 10, 3);
                $table->string('status');
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        if (! Schema::hasTable($prefix.'linkedin_templates')) {
            Schema::create($prefix.'linkedin_templates', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->string('platform', 32)->default('linkedin');
                $table->string('account_key', 64)->default('default');
                $table->string('name');
                $table->string('type')->default('connect_note')->index();
                $table->text('body');
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'linkedin_campaigns')) {
            Schema::create($prefix.'linkedin_campaigns', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->string('platform', 32)->default('linkedin')->index();
                $table->string('account_key', 64)->default('default')->index();
                $table->unsignedBigInteger('email_account_id')->nullable()->index();
                $table->boolean('rotation_enabled')->default(false);
                $table->string('brand_persona', 64)->nullable();
                $table->string('community_url')->nullable();
                $table->string('reply_booking_url', 500)->nullable();
                $table->text('reply_knowledge_snippet')->nullable();
                $table->string('asset_modal_eyebrow', 255)->nullable();
                $table->string('asset_modal_hook', 255)->nullable();
                $table->text('asset_modal_body')->nullable();
                $table->string('asset_modal_cta', 120)->nullable();
                $table->string('asset_modal_reassurance', 255)->nullable();
                $table->unsignedSmallInteger('asset_modal_delay_seconds')->nullable();
                $table->json('brand_kit_json')->nullable();
                $table->json('asset_blueprint_json')->nullable();
                $table->boolean('warmup_enabled')->default(false);
                $table->unsignedTinyInteger('warmup_cap_percent')->default(40);
                $table->string('name');
                $table->string('status')->default('draft')->index();
                $table->integer('priority')->default(0)->index();
                $table->json('sequence_steps')->nullable();
                $table->unsignedInteger('daily_connect_limit')->default(15);
                $table->unsignedInteger('daily_dm_limit')->default(30);
                $table->unsignedInteger('weekly_dm_limit')->nullable();
                $table->unsignedInteger('weekly_connect_limit')->default(80);
                $table->unsignedInteger('daily_follow_limit')->default(30);
                $table->unsignedInteger('daily_like_limit')->default(60);
                $table->unsignedInteger('daily_comment_limit')->default(15);
                $table->unsignedInteger('per_subreddit_daily_limit')->nullable()->default(2);
                $table->unsignedInteger('min_delay_seconds')->default(180);
                $table->unsignedInteger('max_delay_seconds')->default(420);
                $table->json('active_days')->nullable();
                $table->unsignedTinyInteger('active_start_hour')->default(8);
                $table->unsignedTinyInteger('active_end_hour')->default(18);
                $table->string('timezone')->default('Africa/Johannesburg');
                $table->timestamp('circuit_broken_at')->nullable();
                $table->string('circuit_broken_reason')->nullable();
                $table->timestamp('last_worker_heartbeat_at')->nullable();
                $table->unsignedInteger('total_recipients')->default(0);
                $table->unsignedInteger('connects_sent_count')->default(0);
                $table->unsignedInteger('accepted_count')->default(0);
                $table->unsignedInteger('dms_sent_count')->default(0);
                $table->unsignedInteger('replied_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->unsignedBigInteger('user_owner_id')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'linkedin_campaign_recipients')) {
            Schema::create($prefix.'linkedin_campaign_recipients', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('linkedin_campaign_id')->index();
                $table->unsignedBigInteger('lead_id')->nullable()->index();
                $table->unsignedBigInteger('person_id')->nullable()->index();
                $table->string('platform', 32)->default('linkedin')->index();
                $table->string('profile_url')->nullable();
                $table->string('normalized_handle')->nullable()->index();
                $table->json('metadata')->nullable();
                $table->string('linkedin_url')->index();
                $table->string('normalized_linkedin_slug')->nullable()->index();
                $table->string('platform_member_id', 128)->nullable()->index();
                $table->text('personalized_opener')->nullable();
                $table->string('status')->default('queued')->index();
                $table->unsignedTinyInteger('current_step')->default(0);
                $table->timestamp('next_action_at')->nullable()->index();
                $table->string('lease_token')->nullable()->index();
                $table->timestamp('leased_at')->nullable();
                $table->timestamp('lease_expires_at')->nullable()->index();
                $table->string('worker_id')->nullable();
                $table->unsignedTinyInteger('attempt_count')->default(0);
                $table->string('last_error_code')->nullable();
                $table->text('last_error_message')->nullable();
                $table->timestamp('connect_sent_at')->nullable();
                $table->timestamp('connected_at')->nullable();
                $table->timestamp('last_dm_sent_at')->nullable();
                $table->timestamp('replied_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($prefix.'linkedin_outreach_events')) {
            Schema::create($prefix.'linkedin_outreach_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('linkedin_campaign_id')->index();
                $table->unsignedBigInteger('linkedin_campaign_recipient_id')->nullable()->index();
                $table->string('platform', 32)->default('linkedin');
                $table->string('account_key', 64)->default('default');
                $table->string('action')->index();
                $table->unsignedTinyInteger('step')->nullable();
                $table->json('payload')->nullable();
                $table->timestamp('occurred_at')->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($prefix.'linkedin_outreach_messages')) {
            Schema::create($prefix.'linkedin_outreach_messages', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('linkedin_campaign_id')->index();
                $table->unsignedBigInteger('linkedin_campaign_recipient_id')->index();
                $table->string('platform', 32)->default('linkedin');
                $table->string('account_key', 64)->default('default');
                $table->string('direction', 20)->index();
                $table->unsignedTinyInteger('step')->nullable();
                $table->string('source', 32)->default('worker');
                $table->text('body_snippet');
                $table->char('content_hash', 64);
                $table->timestamp('occurred_at')->index();
                $table->timestamps();

                $table->unique(
                    ['linkedin_campaign_recipient_id', 'direction', 'content_hash'],
                    'crm_lom_recip_dir_hash_uq'
                );
            });
        }

        if (! Schema::hasTable($prefix.'outreach_posts')) {
            Schema::create($prefix.'outreach_posts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->index('crm_op_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_op_team_id_idx');
                $table->string('platform', 32)->default('linkedin')->index('crm_op_platform_idx');
                $table->string('account_key', 64)->default('default')->index('crm_op_account_key_idx');
                $table->string('brand_persona', 64)->nullable();
                $table->string('target_url', 2048)->nullable();
                $table->string('title')->nullable();
                $table->text('body');
                $table->json('thread_items')->nullable();
                $table->json('media_urls')->nullable();
                $table->string('status', 32)->default('draft')->index('crm_op_status_idx');
                $table->timestamp('scheduled_at')->nullable()->index('crm_op_scheduled_at_idx');
                $table->string('lease_token')->nullable()->index('crm_op_lease_token_idx');
                $table->timestamp('leased_at')->nullable();
                $table->timestamp('lease_expires_at')->nullable()->index('crm_op_lease_expires_idx');
                $table->string('worker_id')->nullable();
                $table->unsignedTinyInteger('attempt_count')->default(0);
                $table->string('published_url', 2048)->nullable();
                $table->timestamp('published_at')->nullable()->index('crm_op_published_at_idx');
                $table->string('last_error_code')->nullable();
                $table->text('last_error_message')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'outreach_brand_voices')) {
            Schema::create($prefix.'outreach_brand_voices', function (Blueprint $table) {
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

        if (! Schema::hasTable($prefix.'outreach_activities')) {
            Schema::create($prefix.'outreach_activities', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->unique('crm_oa_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_oa_team_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_oa_lead_id_idx');
                $table->unsignedBigInteger('person_id')->nullable()->index('crm_oa_person_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index('crm_oa_campaign_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_recipient_id')->nullable()->index('crm_oa_recipient_id_idx');
                $table->string('platform', 32)->default('linkedin')->index('crm_oa_platform_idx');
                $table->string('account_key', 64)->default('default')->index('crm_oa_account_key_idx');
                $table->string('activity_type', 32)->index('crm_oa_type_idx');
                $table->string('actor', 16)->default('user')->index('crm_oa_actor_idx');
                $table->string('direction', 16)->nullable()->index('crm_oa_direction_idx');
                $table->unsignedTinyInteger('step')->nullable();
                $table->text('body')->nullable();
                $table->string('sender_name')->nullable();
                $table->string('sender_handle')->nullable();
                $table->string('source', 32)->default('worker');
                $table->string('thread_url', 2048)->nullable();
                $table->char('content_hash', 64)->index('crm_oa_content_hash_idx');
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at')->index('crm_oa_occurred_at_idx');
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'platform', 'activity_type', 'content_hash'], 'crm_oa_dedup_lookup_idx');
                $table->index(['lead_id', 'occurred_at'], 'crm_oa_lead_occurred_idx');
                $table->index(['person_id', 'occurred_at'], 'crm_oa_person_occurred_idx');
            });
        }

        if (! Schema::hasTable($prefix.'outreach_assets')) {
            Schema::create($prefix.'outreach_assets', function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('lead_id')->nullable()->index();
                $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index();
                $table->string('engine', 50)->default('general')->index();
                $table->string('campaign_track', 50)->default('outreach_7_phase')->index();
                $table->string('phase_key', 60)->index();
                $table->unsignedTinyInteger('phase_number')->default(0);
                $table->string('title');
                $table->string('slug')->nullable()->index();
                $table->string('status', 30)->default('pending')->index();
                $table->string('source', 30)->default('ai_generated');
                $table->string('brand_persona', 60)->default('techfusion_automata')->index();
                $table->json('context_snapshot')->nullable();
                $table->json('content_json')->nullable();
                $table->longText('rendered_html')->nullable();
                $table->string('pdf_path', 500)->nullable();
                $table->unsignedInteger('view_count')->default(0);
                $table->unsignedInteger('download_count')->default(0);
                $table->timestamp('first_viewed_at')->nullable();
                $table->timestamp('last_viewed_at')->nullable();
                $table->timestamp('generated_at')->nullable();
                $table->text('last_error')->nullable();
                $table->unsignedBigInteger('user_owner_id')->nullable()->index();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'outreach_asset_events')) {
            Schema::create($prefix.'outreach_asset_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_oae_team_id_idx');
                $table->unsignedBigInteger('outreach_asset_id')->index('crm_oae_asset_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index('crm_oae_campaign_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_recipient_id')->nullable()->index('crm_oae_recipient_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_oae_lead_id_idx');
                $table->string('visitor_id', 64)->nullable()->index('crm_oae_visitor_id_idx');
                $table->string('event_type', 40)->index('crm_oae_event_type_idx');
                $table->unsignedInteger('event_value')->nullable();
                $table->string('source', 64)->nullable()->index('crm_oae_source_idx');
                $table->string('utm_source', 100)->nullable();
                $table->string('utm_medium', 100)->nullable();
                $table->string('utm_campaign', 120)->nullable();
                $table->string('referrer', 500)->nullable();
                $table->string('referrer_host', 190)->nullable()->index('crm_oae_ref_host_idx');
                $table->string('device_type', 20)->nullable();
                $table->char('ip_hash', 64)->nullable();
                $table->string('user_agent', 500)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at')->index('crm_oae_occurred_at_idx');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($prefix.'outreach_reply_drafts')) {
            Schema::create($prefix.'outreach_reply_drafts', function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique('crm_ord_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_ord_team_id_idx');
                $table->unsignedBigInteger('recipient_id')->index('crm_ord_recipient_id_idx');
                $table->unsignedBigInteger('campaign_id')->nullable()->index('crm_ord_campaign_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_ord_lead_id_idx');
                $table->string('platform', 32)->default('linkedin')->index('crm_ord_platform_idx');
                $table->char('inbound_message_hash', 64)->index('crm_ord_inbound_hash_idx');
                $table->text('inbound_text');
                $table->string('intent', 32)->index('crm_ord_intent_idx');
                $table->decimal('confidence', 5, 4)->default(0);
                $table->boolean('requires_escalation')->default(false)->index('crm_ord_escalation_idx');
                $table->string('escalation_reason')->nullable();
                $table->text('draft_text')->nullable();
                $table->string('status', 32)->default('pending_hitl')->index('crm_ord_status_idx');
                $table->string('approval_outcome', 32)->nullable()->index('crm_ord_outcome_idx');
                $table->string('model_used', 128)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['recipient_id', 'inbound_message_hash'], 'crm_ord_recipient_hash_uq');
                $table->index(['team_id', 'status'], 'crm_ord_team_status_idx');
                $table->index(['team_id', 'approval_outcome'], 'crm_ord_team_outcome_idx');
            });
        }

        if (! Schema::hasTable($prefix.'pre_call_bookings')) {
            Schema::create($prefix.'pre_call_bookings', function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique('crm_pcb_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_pcb_team_id_idx');
                $table->unsignedBigInteger('lead_id')->index('crm_pcb_lead_id_idx');
                $table->unsignedBigInteger('person_id')->nullable()->index('crm_pcb_person_id_idx');
                $table->unsignedBigInteger('email_account_id')->nullable()->index('crm_pcb_email_account_id_idx');
                $table->json('attendee_emails');
                $table->timestamp('meeting_at')->index('crm_pcb_meeting_at_idx');
                $table->string('prospect_timezone', 64)->default('Africa/Johannesburg');
                $table->string('meeting_url', 2048);
                $table->string('briefing_url', 2048)->default('https://techfusion-ventures.xyz/briefing');
                $table->text('prospect_context')->nullable();
                $table->string('subject');
                $table->string('status', 32)->default('armed')->index('crm_pcb_status_idx');
                $table->json('thread_message_ids')->nullable();
                $table->unsignedBigInteger('user_owner_id')->nullable()->index('crm_pcb_owner_idx');
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'status'], 'crm_pcb_team_status_idx');
                $table->index(['lead_id', 'status'], 'crm_pcb_lead_status_idx');
            });
        }

        if (! Schema::hasTable($prefix.'pre_call_touchpoints')) {
            Schema::create($prefix.'pre_call_touchpoints', function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique('crm_pct_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_pct_team_id_idx');
                $table->unsignedBigInteger('pre_call_booking_id')->index('crm_pct_booking_id_idx');
                $table->string('touch_key', 32)->index('crm_pct_touch_key_idx');
                $table->timestamp('scheduled_for')->nullable()->index('crm_pct_scheduled_for_idx');
                $table->string('subject');
                $table->longText('body');
                $table->json('attachments')->nullable();
                $table->boolean('is_reply')->default(false);
                $table->string('status', 32)->default('pending')->index('crm_pct_status_idx');
                $table->string('skip_reason', 64)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->string('message_id', 255)->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->unique(['pre_call_booking_id', 'touch_key'], 'crm_pct_booking_touch_uq');
                $table->index(['status', 'scheduled_for'], 'crm_pct_status_due_idx');
            });
        }

        if (! Schema::hasTable($prefix.'meeting_outcomes')) {
            Schema::create($prefix.'meeting_outcomes', function (Blueprint $table) {
                $table->id();
                $table->string('external_id')->unique('crm_mo_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_mo_team_id_idx');
                $table->unsignedBigInteger('meeting_id')->nullable()->unique('crm_mo_meeting_id_uq');
                $table->unsignedBigInteger('pre_call_booking_id')->nullable()->index('crm_mo_pcb_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_mo_lead_id_idx');
                $table->unsignedBigInteger('deal_id')->nullable()->index('crm_mo_deal_id_idx');
                $table->unsignedBigInteger('next_meeting_id')->nullable()->index('crm_mo_next_meeting_idx');
                $table->unsignedBigInteger('user_owner_id')->nullable()->index('crm_mo_owner_idx');
                $table->string('mode', 32)->default('external_revenue')->index('crm_mo_mode_idx');
                $table->string('series_key', 128)->nullable()->index('crm_mo_series_idx');
                $table->string('decision_topic_key', 128)->nullable()->index('crm_mo_topic_idx');
                $table->string('title', 255);
                $table->timestamp('meeting_at')->index('crm_mo_meeting_at_idx');
                $table->decimal('duration_minutes', 6, 2)->nullable();
                $table->unsignedSmallInteger('attendee_count')->default(2);
                $table->decimal('person_hours', 6, 2)->default(0);
                $table->string('success_criterion', 500)->nullable();
                $table->timestamp('prepared_at')->nullable();
                $table->json('prep_brief')->nullable();
                $table->string('attendance_status', 32)->default('held')->index('crm_mo_attendance_idx');
                $table->string('outcome_status', 16)->nullable()->index('crm_mo_outcome_idx');
                $table->string('lag_status', 16)->default('n_a')->index('crm_mo_lag_status_idx');
                $table->string('artifact_type', 32)->nullable();
                $table->text('artifact_summary')->nullable();
                $table->string('defect_code', 64)->nullable()->index('crm_mo_defect_idx');
                $table->timestamp('lag_audited_at')->nullable();
                $table->timestamp('false_hit_at')->nullable();
                $table->string('source_provider', 32)->default('manual')->index('crm_mo_provider_idx');
                $table->string('external_doc_id', 255)->nullable()->index('crm_mo_ext_doc_idx');
                $table->string('external_doc_url', 2048)->nullable();
                $table->decimal('host_talk_share_pct', 5, 1)->nullable();
                $table->decimal('external_talk_share_pct', 5, 1)->nullable();
                $table->unsignedTinyInteger('closer_score')->nullable();
                $table->json('closer_breakdown')->nullable();
                $table->unsignedSmallInteger('orphan_action_count')->default(0);
                $table->json('canonical_artifact')->nullable();
                $table->unsignedBigInteger('user_created_id')->nullable();
                $table->unsignedBigInteger('user_updated_id')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'outreach_backfill_cursors')) {
            Schema::create($prefix.'outreach_backfill_cursors', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_obc_team_id_idx');
                $table->unsignedBigInteger('lead_id')->nullable()->index('crm_obc_lead_id_idx');
                $table->unsignedBigInteger('person_id')->nullable()->index('crm_obc_person_id_idx');
                $table->unsignedBigInteger('linkedin_campaign_recipient_id')->nullable()->index('crm_obc_recipient_id_idx');
                $table->unsignedBigInteger('candidate_id')->nullable()->index('crm_obc_candidate_id_idx');
                $table->string('discovery_source', 64)->nullable();
                $table->string('platform', 32)->default('linkedin');
                $table->string('account_key', 64)->default('default');
                $table->string('normalized_handle', 255);
                $table->string('thread_url', 2048)->nullable();
                $table->unsignedTinyInteger('priority')->default(20);
                $table->string('status', 32)->default('pending')->index('crm_obc_status_idx');
                $table->timestamp('oldest_synced_at')->nullable();
                $table->timestamp('newest_synced_at')->nullable();
                $table->unsignedInteger('messages_synced_count')->default(0);
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('claimed_at')->nullable()->index('crm_obc_claimed_at_idx');
                $table->timestamp('next_retry_at')->nullable()->index('crm_obc_next_retry_at_idx');
                $table->timestamp('last_backfilled_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['team_id', 'platform', 'account_key', 'normalized_handle'],
                    'crm_obc_team_plat_acct_handle_uq'
                );
                $table->index(
                    ['team_id', 'platform', 'account_key', 'status', 'priority'],
                    'crm_obc_queue_claim_idx'
                );
            });
        }

        if (! Schema::hasTable('password_reset_tokens')) {
            Schema::create('password_reset_tokens', function (Blueprint $table) {
                $table->string('email')->primary();
                $table->string('token');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable($prefix.'team_subscriptions')) {
            Schema::create($prefix.'team_subscriptions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->unique();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('provider', 32)->default('whop')->index();
                $table->string('whop_membership_id', 128)->nullable()->unique();
                $table->string('whop_user_id', 128)->nullable()->index();
                $table->string('whop_plan_id', 128)->nullable()->index();
                $table->string('tier', 32)->default('ignition')->index();
                $table->string('status', 32)->default('active')->index();
                $table->boolean('is_test')->default(false);
                $table->unsignedInteger('max_seats')->nullable();
                $table->unsignedInteger('max_mailboxes')->nullable();
                $table->unsignedInteger('max_linkedin_seats')->nullable();
                $table->unsignedInteger('extra_seats')->default(0);
                $table->unsignedInteger('extra_enterprise_slots')->default(0);
                $table->string('email', 255)->index();
                $table->timestamp('activated_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->json('raw_payload')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'workspace_profiles')) {
            Schema::create($prefix.'workspace_profiles', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->unique();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('domain', 255)->nullable();
                $table->string('company_name', 255)->nullable();
                $table->text('business_summary')->nullable();
                $table->text('value_proposition')->nullable();
                $table->string('crawl_status', 32)->default('idle');
                $table->json('crawl_pages_json')->nullable();
                $table->json('dns_audit_json')->nullable();
                $table->json('brand_kit_json')->nullable();
                $table->longText('icp_raw_text')->nullable();
                $table->json('icp_document_paths')->nullable();
                $table->json('icp_structured_json')->nullable();
                $table->string('icp_status', 32)->default('idle');
                $table->json('selected_channels_json')->nullable();
                $table->json('reputation_preview_json')->nullable();
                $table->unsignedTinyInteger('onboarding_step')->default(1);
                $table->timestamp('onboarding_completed_at')->nullable();
                $table->timestamp('walkthrough_completed_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'opportunities')) {
            Schema::create($prefix.'opportunities', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->unique();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('lead_id')->nullable()->index();
                $table->unsignedBigInteger('opportunity_search_id')->nullable()->index();
                $table->string('type', 32)->default('comment_post')->index();
                $table->string('platform', 32)->default('linkedin')->index();
                $table->string('subreddit', 120)->nullable()->index();
                $table->string('source_provider', 32)->default('treg');
                $table->string('treg_call_id', 128)->nullable();
                $table->unsignedBigInteger('cost_micro_usd')->default(0);
                $table->string('source_url', 1000);
                $table->string('source_hash', 64)->index();
                $table->string('author_name', 255)->nullable();
                $table->string('author_handle', 255)->nullable();
                $table->string('author_url', 1000)->nullable();
                $table->string('title', 500)->nullable();
                $table->text('snippet');
                $table->string('matched_keyword', 255)->nullable();
                $table->unsignedTinyInteger('intent_score')->default(60)->index();
                $table->unsignedTinyInteger('base_intent_score')->nullable();
                $table->unsignedTinyInteger('offer_fit_score')->nullable()->index();
                $table->text('extracted_need')->nullable();
                $table->text('offer_fit_reason')->nullable();
                $table->unsignedInteger('author_touchpoint_count')->default(0)->index();
                $table->string('relationship_stage', 24)->default('cold')->index();
                $table->text('intent_reason')->nullable();
                $table->text('ai_draft')->nullable();
                $table->text('dm_draft')->nullable();
                $table->text('reply_followup_draft')->nullable();
                $table->string('draft_mode', 32)->default('helpful');
                $table->string('draft_size', 16)->default('medium');
                $table->json('draft_history_json')->nullable();
                $table->json('metadata')->nullable();
                $table->json('author_enrichment_json')->nullable();
                $table->timestamp('author_enriched_at')->nullable()->index();
                $table->timestamp('cross_channel_enrolled_at')->nullable()->index();
                $table->string('cross_channel_platform', 32)->nullable();
                $table->string('status', 32)->default('new')->index();
                $table->string('stage_reason', 64)->nullable()->index();
                $table->string('stage_note', 500)->nullable();
                $table->timestamp('attempted_at')->nullable();
                $table->timestamp('acted_at')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('auto_promoted_at')->nullable();
                $table->timestamp('discovered_at')->nullable();
                $table->timestamp('posted_at')->nullable()->index();
                $table->timestamp('last_activity_at')->nullable();
                $table->unsignedInteger('comment_count')->nullable();
                $table->unsignedInteger('engagement_score')->nullable();
                $table->timestamp('dead_flagged_at')->nullable()->index();
                $table->string('dead_reason', 64)->nullable();
                $table->timestamp('comment_removed_at')->nullable();
                $table->string('comment_removed_reason', 120)->nullable();
                $table->string('comment_url', 1000)->nullable();
                $table->unsignedInteger('comment_reply_count')->default(0);
                $table->timestamp('last_reply_at')->nullable()->index();
                $table->timestamp('dm_sent_at')->nullable();
                $table->string('last_reply_author', 255)->nullable();
                $table->text('last_reply_snippet')->nullable();
                $table->timestamp('reply_checked_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'opportunity_searches')) {
            Schema::create($prefix.'opportunity_searches', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('external_id')->unique();
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('user_created_id')->nullable()->index();
                $table->string('name', 160);
                $table->string('query', 255);
                $table->text('offer_context')->nullable();
                $table->string('platform', 32)->default('linkedin')->index();
                $table->json('target_subreddits')->nullable();
                $table->json('excluded_subreddits')->nullable();
                $table->json('target_handles')->nullable();
                $table->unsignedTinyInteger('min_intent_score')->default(75);
                $table->unsignedSmallInteger('max_post_age_days')->default(7);
                $table->unsignedSmallInteger('max_post_age_hours')->nullable();
                $table->unsignedInteger('max_comment_count')->nullable();
                $table->string('schedule', 24)->default('manual')->index();
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedBigInteger('linkedin_campaign_id')->nullable()->index();
                $table->string('connect_note_template', 300)->nullable();
                $table->string('hn_trigger_mode', 24)->default('after_comment');
                $table->json('hn_types')->nullable();
                $table->json('target_campaign_ids')->nullable();
                $table->json('channel_priority')->nullable();
                $table->timestamp('last_run_at')->nullable()->index();
                $table->unsignedInteger('last_discovered_count')->default(0);
                $table->unsignedInteger('last_enrolled_count')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable($prefix.'outreach_contact_candidates')) {
            Schema::create($prefix.'outreach_contact_candidates', function (Blueprint $table) {
                $table->id();
                $table->string('external_id', 64)->nullable()->index('crm_occ_external_id_idx');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_occ_team_id_idx');
                $table->string('platform', 32);
                $table->string('account_key', 191)->default('default');
                $table->string('normalized_handle', 191)->nullable();
                $table->string('email', 191)->nullable();
                $table->string('display_name', 191)->nullable();
                $table->string('headline', 255)->nullable();
                $table->string('company_name', 191)->nullable();
                $table->string('profile_url', 500)->nullable();
                $table->string('thread_url', 500)->nullable();
                $table->string('discovery_source', 64);
                $table->string('status', 32)->default('pending_triage');
                $table->unsignedInteger('message_count')->default(0);
                $table->timestamp('first_interaction_at')->nullable();
                $table->timestamp('last_interaction_at')->nullable();
                $table->json('sample_messages')->nullable();
                $table->string('suggested_disposition', 32)->nullable();
                $table->unsignedBigInteger('suggested_channel_identity_id')->nullable()->index('crm_occ_channel_identity_idx');
                $table->decimal('ai_confidence', 4, 3)->nullable();
                $table->string('ai_summary', 500)->nullable();
                $table->text('ai_reasoning')->nullable();
                $table->timestamp('classified_at')->nullable();
                $table->unsignedBigInteger('triaged_by_user_id')->nullable();
                $table->timestamp('triaged_at')->nullable();
                $table->unsignedBigInteger('promoted_lead_id')->nullable();
                $table->unsignedBigInteger('person_id')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'status'], 'crm_occ_team_status_idx');
                $table->index(
                    ['team_id', 'platform', 'account_key', 'normalized_handle'],
                    'crm_occ_team_plat_acct_handle_idx'
                );
                $table->index(
                    ['team_id', 'platform', 'account_key', 'email'],
                    'crm_occ_team_plat_acct_email_idx'
                );
            });
        }

        if (! Schema::hasTable($prefix.'alert_digest_items')) {
            Schema::create($prefix.'alert_digest_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('team_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('category', 32)->default('general')->index();
                $table->string('severity', 16)->default('info')->index();
                $table->string('title', 255);
                $table->text('summary')->nullable();
                $table->string('action_url', 1000)->nullable();
                $table->string('action_label', 120)->nullable();
                $table->string('dedupe_key', 191)->nullable()->index();
                $table->unsignedInteger('occurrences')->default(1);
                $table->json('metadata_json')->nullable();
                $table->timestamp('occurred_at')->nullable()->index();
                $table->timestamp('digested_at')->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($prefix.'voice_exemplars')) {
            Schema::create($prefix.'voice_exemplars', function (Blueprint $table) {
                $table->id();
                $table->string('external_id', 64)->unique('crm_ve_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_ve_team_id_idx');
                $table->unsignedBigInteger('user_id')->nullable()->index('crm_ve_user_id_idx');
                $table->string('bucket', 16)->default('public')->index('crm_ve_bucket_idx');
                $table->string('origin', 32)->default('manual_paste')->index('crm_ve_origin_idx');
                $table->text('body');
                $table->char('content_hash', 64);
                $table->unsignedSmallInteger('word_count')->default(0);
                $table->boolean('is_pinned')->default(false);
                $table->string('starter_pack_key', 32)->nullable();
                $table->unsignedBigInteger('source_generation_log_id')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['team_id', 'user_id', 'bucket'], 'crm_ve_team_user_bucket_idx');
                $table->index(['team_id', 'content_hash'], 'crm_ve_team_hash_idx');
            });
        }

        if (! Schema::hasTable($prefix.'ai_generation_logs')) {
            Schema::create($prefix.'ai_generation_logs', function (Blueprint $table) {
                $table->id();
                $table->string('external_id', 64)->unique('crm_agl_external_id_uq');
                $table->unsignedBigInteger('team_id')->nullable()->index('crm_agl_team_id_idx');
                $table->unsignedBigInteger('user_id')->nullable()->index('crm_agl_user_id_idx');
                $table->string('surface', 32)->index('crm_agl_surface_idx');
                $table->string('platform', 32)->index('crm_agl_platform_idx');
                $table->string('account_key', 64)->nullable();
                $table->string('target_type', 64)->nullable();
                $table->unsignedBigInteger('target_id')->nullable();
                $table->string('model', 120)->nullable();
                $table->string('post_tone', 32)->nullable();
                $table->string('move_id', 32)->nullable();
                $table->string('shape_id', 32)->nullable();
                $table->json('exemplar_ids_json')->nullable();
                $table->json('options_json')->nullable();
                $table->unsignedTinyInteger('selected_option_index')->nullable();
                $table->text('raw_draft');
                $table->text('final_sent_text')->nullable();
                $table->decimal('edit_distance', 5, 4)->nullable();
                $table->string('outcome', 32)->default('pending')->index('crm_agl_outcome_idx');
                $table->timestamp('acted_at')->nullable();
                $table->timestamps();

                $table->index(['team_id', 'user_id', 'platform', 'created_at'], 'crm_agl_team_user_plat_idx');
                $table->index(['team_id', 'account_key', 'platform', 'created_at'], 'crm_agl_team_acct_plat_idx');
                $table->index(['target_type', 'target_id'], 'crm_agl_target_idx');
            });
        }

        if (Schema::hasTable($prefix.'opportunities')) {
            Schema::table($prefix.'opportunities', function (Blueprint $table) use ($prefix) {
                if (! Schema::hasColumn($prefix.'opportunities', 'post_tone')) {
                    $table->string('post_tone', 32)->nullable();
                }
                if (! Schema::hasColumn($prefix.'opportunities', 'draft_options_json')) {
                    $table->json('draft_options_json')->nullable();
                }
                if (! Schema::hasColumn($prefix.'opportunities', 'ai_generation_log_id')) {
                    $table->unsignedBigInteger('ai_generation_log_id')->nullable();
                }
            });
        }
    }
}
