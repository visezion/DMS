<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identity & access (docs/strategy/IDENTITY.md): the DMS directory model, console SSO links, passkeys,
 * local-admin password escrow (LAPS-like) and temporary admin grants. Portable across SQLite/MySQL/PostgreSQL:
 * no raw SQL, no enum columns, no DB-level foreign keys (consistent with the rest of the schema).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('directory_ous', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('parent_id')->nullable()->index();
            $table->string('name', 190);
            $table->string('path', 1000)->index();
            $table->text('description')->nullable();
            $table->string('source', 120)->default('local')->index();
            $table->string('external_id', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('directory_users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('ou_id')->nullable()->index();
            $table->string('username', 190)->index();
            $table->string('display_name', 255)->nullable();
            $table->string('email', 255)->nullable()->index();
            $table->string('employee_id', 120)->nullable()->index();
            $table->string('department', 190)->nullable()->index();
            $table->string('title', 190)->nullable();
            $table->string('location', 190)->nullable();
            $table->string('state', 16)->default('active')->index();
            $table->timestamp('state_changed_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unsignedBigInteger('console_user_id')->nullable()->index();
            $table->string('source', 120)->default('local')->index();
            $table->string('external_id', 500)->nullable()->index();
            $table->unsignedInteger('missing_syncs')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
        });

        Schema::create('directory_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('ou_id')->nullable()->index();
            $table->string('name', 190)->index();
            $table->text('description')->nullable();
            $table->string('kind', 12)->default('static');
            $table->json('rule')->nullable();
            $table->string('source', 120)->default('local')->index();
            $table->string('external_id', 500)->nullable()->index();
            $table->unsignedInteger('missing_syncs')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('directory_group_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id')->index();
            $table->string('member_type', 12);
            $table->uuid('member_id');
            $table->string('source', 120)->default('local');
            $table->timestamps();
            $table->unique(['group_id', 'member_type', 'member_id'], 'dir_group_member_unique');
            $table->index(['member_type', 'member_id']);
        });

        Schema::create('directory_computers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('ou_id')->nullable()->index();
            $table->string('name', 190)->index();
            $table->string('dns_name', 255)->nullable();
            $table->string('os', 190)->nullable();
            $table->uuid('device_id')->nullable()->index();
            $table->string('state', 16)->default('active')->index();
            $table->timestamp('state_changed_at')->nullable();
            $table->string('source', 120)->default('local')->index();
            $table->string('external_id', 500)->nullable()->index();
            $table->unsignedInteger('missing_syncs')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
        });

        Schema::create('console_identity_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('source', 120);
            $table->string('subject', 255);
            $table->boolean('jit_created')->default(false);
            $table->json('managed_roles')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
            $table->unique(['source', 'subject']);
        });

        Schema::create('webauthn_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('name', 120);
            $table->string('credential_id', 512)->unique();
            $table->text('public_key');
            $table->integer('cose_alg');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->json('transports')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('identity_laps_keys', function (Blueprint $table) {
            $table->string('id', 32)->primary();
            $table->text('public_pem');
            $table->text('private_encrypted');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });

        Schema::create('laps_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('account_name', 64);
            $table->text('sealed')->nullable();
            $table->string('key_id', 32)->nullable();
            $table->unsignedInteger('generation')->default(0);
            $table->string('status', 16)->default('pending')->index();
            $table->unsignedInteger('rotation_interval_hours')->default(720);
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('next_rotation_at')->nullable()->index();
            $table->boolean('rotate_after_reveal')->default(true);
            $table->timestamp('last_revealed_at')->nullable();
            $table->unsignedBigInteger('last_revealed_by')->nullable();
            $table->timestamp('reveal_rotation_due_at')->nullable()->index();
            $table->string('last_job_id', 64)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'account_name']);
        });

        Schema::create('temp_admin_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->uuid('directory_user_id')->nullable();
            $table->string('account', 255);
            $table->text('reason');
            $table->string('ticket', 120)->nullable();
            $table->unsignedInteger('minutes');
            $table->string('status', 16)->default('requested')->index();
            $table->uuid('approval_request_id')->nullable()->index();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->string('grant_job_id', 64)->nullable();
            $table->string('revoke_job_id', 64)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['temp_admin_grants', 'laps_accounts', 'identity_laps_keys', 'webauthn_credentials', 'console_identity_links', 'directory_computers', 'directory_group_members', 'directory_groups', 'directory_users', 'directory_ous'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
