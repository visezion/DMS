<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Role rules: which OU inside the managed OU and which DMS security groups a person's Samba AD account belongs to, decided from
 * OpenLDAP data (attributes, groups). The account lifecycle applies them.
 *
 *  identity_role_rules         the rules (priority, conditions, exceptions, target OU, groups, privileged flag)
 *  directory_ad_groups         security groups DMS created in OU=DMS Groups (the only groups DMS changes)
 *  directory_ad_group_members  memberships DMS added; only these are ever removed by DMS (manual ones stay)
 *  directory_ad_accounts       + placed_ou_dn: the OU DMS last moved the account into
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('identity_role_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedInteger('priority')->default(100)->index();
            $table->boolean('enabled')->default(true);
            $table->json('conditions');
            $table->json('exceptions')->nullable();
            $table->string('target_ou', 500)->nullable();
            $table->json('ad_groups')->nullable();
            $table->boolean('privileged')->default(false);
            $table->string('content_sha256', 64);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('directory_ad_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('connector_instance_id')->index();
            $table->string('name', 64);
            $table->string('dn', 500);
            $table->string('object_guid', 64)->nullable();
            $table->boolean('privileged')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['connector_instance_id', 'name']);
        });

        Schema::create('directory_ad_group_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('ad_group_id')->index();
            $table->string('object_guid', 64);
            $table->string('sam_account_name', 64);
            $table->string('rule_name', 120)->nullable();
            $table->timestamp('added_at');
            $table->timestamps();
            $table->unique(['ad_group_id', 'object_guid']);
        });

        Schema::table('directory_ad_accounts', function (Blueprint $table) {
            $table->string('placed_ou_dn', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('directory_ad_accounts', function (Blueprint $table) {
            $table->dropColumn('placed_ou_dn');
        });
        Schema::dropIfExists('directory_ad_group_members');
        Schema::dropIfExists('directory_ad_groups');
        Schema::dropIfExists('identity_role_rules');
    }
};
