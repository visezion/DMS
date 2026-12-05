<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lockdown (App Control for Business + device control): revisions, approvals, kill-switch events, the latest agent
 * report per device and the files the agent saw (or would have blocked).
 *
 * Portable on SQLite, MySQL and PostgreSQL: only uuid/string/json/integer/timestamp columns, no enums, no partial indexes.
 */
return new class extends Migration {
    /** @var array<string,string> */
    private const PERMISSIONS = [
        'app_control.view' => 'View application control (lockdown) reports and audit results',
        'app_control.audit' => 'Create and edit application control policies in audit mode, allow apps while auditing',
        'app_control.enforce' => 'Request, approve and publish application control enforce mode and changes to an enforcing policy',
        'app_control.killswitch' => 'Revert application control to audit (kill switch) or remove it from a device',
        'device_control.edit' => 'Create and edit USB / device control policies',
    ];

    public function up(): void
    {
        Schema::create('lockdown_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('policy_id')->index();
            $table->uuid('policy_version_id')->nullable()->index();
            $table->unsignedInteger('revision');
            $table->string('mode', 16)->default('audit');
            $table->string('config_sha256', 64);
            $table->json('config');
            $table->string('change_kind', 40)->default('edit');
            $table->string('change_note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('actor_type', 16)->default('human');
            $table->uuid('approval_id')->nullable();
            $table->timestamps();
            $table->index(['policy_id', 'revision']);
        });

        Schema::create('lockdown_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('display_id', 40)->unique();
            $table->uuid('policy_id')->index();
            $table->uuid('base_version_id')->nullable();
            $table->string('kind', 32)->default('enforce');
            $table->unsignedInteger('revision');
            $table->string('config_sha256', 64);
            $table->json('proposed_config');
            $table->json('gate_snapshot')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->string('reason', 500)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('requested_by_label', 190)->nullable();
            $table->string('requested_actor_type', 16)->default('human');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->string('approved_by_label', 190)->nullable();
            $table->string('approver_type', 16)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('lockdown_kill_switch_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->uuid('policy_id')->nullable();
            $table->uuid('job_id')->nullable();
            $table->string('action', 24)->default('revert_to_audit');
            $table->string('reason', 300)->nullable();
            $table->unsignedBigInteger('triggered_by')->nullable();
            $table->string('actor_type', 16)->default('human');
            $table->timestamps();
        });

        Schema::create('app_control_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->unique();
            $table->string('mode', 16)->default('none');
            $table->string('policy_id', 64)->nullable();
            $table->unsignedInteger('revision')->nullable();
            $table->string('policy_version', 40)->nullable();
            $table->unsignedInteger('audit_hours')->nullable();
            $table->timestamp('audit_started_at')->nullable();
            $table->timestamp('enforced_since_at')->nullable();
            $table->timestamp('kill_switch_at')->nullable();
            $table->boolean('reboot_required')->default(false);
            $table->boolean('dms_policy_present')->default(false);
            $table->boolean('events_available')->default(false);
            $table->unsignedInteger('would_block_total')->default(0);
            $table->unsignedInteger('blocked_total')->default(0);
            $table->unsignedInteger('distinct_files')->default(0);
            $table->unsignedInteger('dms_would_block')->default(0);
            $table->unsignedInteger('dms_blocked')->default(0);
            $table->string('last_message', 300)->nullable();
            $table->string('last_refusal', 60)->nullable();
            $table->json('report');
            $table->timestamp('collected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('app_control_observations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('file_key', 64);
            $table->string('file', 300);
            $table->string('sha256', 64)->nullable()->index();
            $table->string('process', 300)->nullable();
            $table->unsignedInteger('would_block')->default(0);
            $table->unsignedInteger('blocked')->default(0);
            $table->boolean('dms_component')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'file_key']);
        });

        $this->grantPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('app_control_observations');
        Schema::dropIfExists('app_control_reports');
        Schema::dropIfExists('lockdown_kill_switch_events');
        Schema::dropIfExists('lockdown_approvals');
        Schema::dropIfExists('lockdown_revisions');

        $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }

    private function grantPermissions(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $now = now();
        foreach (self::PERMISSIONS as $slug => $description) {
            if (! DB::table('permissions')->where('slug', $slug)->exists()) {
                DB::table('permissions')->insert([
                    'id' => (string) Str::uuid(),
                    'name' => $slug,
                    'slug' => $slug,
                    'description' => $description,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $permissionIds = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();
        foreach (DB::table('roles')->where('slug', 'super-admin')->pluck('id')->all() as $roleId) {
            foreach ($permissionIds as $permissionId) {
                if (! DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists()) {
                    DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId, 'created_at' => $now]);
                }
            }
        }
    }
};
