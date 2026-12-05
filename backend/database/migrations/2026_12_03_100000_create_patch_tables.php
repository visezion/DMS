<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Patch management (roadmap D8): update catalogue from agent scans, per-device missing updates, the latest scan per device,
 * rings, approvals and patch maintenance runs (with one row per device and its timeline).
 *
 * Portable on SQLite, MySQL and PostgreSQL: uuid/string/json/integer/timestamp columns only, no enums, no partial indexes.
 */
return new class extends Migration {
    /** @var array<string,string> */
    private const PERMISSIONS = [
        'patch.view' => 'View update compliance, the update catalogue, rings and patch runs',
        'patch.approve' => 'Approve or decline updates, edit rings and approve patch runs that thaw protected PCs',
        'patch.run' => 'Schedule and cancel patch runs, scan devices, re-check or re-freeze devices of a run',
    ];

    public function up(): void
    {
        Schema::create('patch_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('update_id', 64);
            $table->string('kb', 24)->nullable()->index();
            $table->string('title', 500);
            $table->string('classification', 24)->default('other')->index();
            $table->string('severity', 16)->nullable()->index();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('reboot_behavior', 16)->nullable();
            $table->timestamp('release_date')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('status', 16)->default('pending')->index(); // pending|approved|declined (summary of the global decision)
            $table->json('cve_ids')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'update_id']);
        });

        Schema::create('patch_device_updates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->uuid('patch_update_id')->index();
            $table->string('state', 16)->default('missing')->index(); // missing|installed|failed
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'patch_update_id']);
        });

        Schema::create('patch_device_scans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->unique();
            $table->timestamp('scanned_at')->nullable()->index();
            $table->boolean('reboot_required')->default(false);
            $table->boolean('frozen_session')->default(false);
            $table->string('protection_state', 24)->nullable();
            $table->unsignedInteger('missing_total')->default(0);
            $table->unsignedInteger('missing_critical')->default(0);
            $table->unsignedInteger('missing_important')->default(0);
            $table->unsignedInteger('missing_moderate')->default(0);
            $table->unsignedInteger('missing_low')->default(0);
            $table->unsignedInteger('missing_unrated')->default(0);
            $table->json('history')->nullable();
            $table->json('last_install')->nullable();
            $table->timestamps();
        });

        Schema::create('patch_rings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 80);
            $table->string('kind', 12)->default('broad'); // pilot|broad|late
            $table->unsignedSmallInteger('sort_order')->default(10);
            $table->uuid('device_group_id')->nullable()->index();
            $table->unsignedSmallInteger('quality_deferral_days')->default(0);
            $table->unsignedSmallInteger('feature_deferral_days')->default(0);
            $table->boolean('pause_updates')->default(false);
            $table->string('target_release_version', 8)->nullable();
            $table->string('target_product_version', 24)->nullable();
            $table->unsignedTinyInteger('active_hours_start')->nullable();
            $table->unsignedTinyInteger('active_hours_end')->nullable();
            $table->unsignedTinyInteger('auto_update_option')->nullable();
            $table->boolean('no_auto_reboot_with_logged_on_users')->default(true);
            $table->boolean('exclude_drivers')->default(false);
            $table->boolean('requires_approval')->default(true);
            $table->json('auto_approve')->nullable(); // {enabled, classifications[], severities[], soak_days}
            $table->timestamps();
        });

        Schema::create('patch_approvals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('patch_update_id')->index();
            $table->uuid('ring_id')->nullable()->index(); // null = every ring
            $table->string('decision', 12)->default('approved'); // approved|declined
            $table->boolean('automatic')->default(false);
            $table->string('reason', 300)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->string('decided_by_label', 190)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['patch_update_id', 'ring_id']);
        });

        Schema::create('patch_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->uuid('ring_id')->nullable()->index();
            $table->uuid('device_group_id')->nullable();
            $table->string('status', 24)->default('draft')->index(); // awaiting_approval|scheduled|running|completed|needs_attention|cancelled|rejected
            $table->timestamp('window_start')->nullable()->index();
            $table->timestamp('window_end')->nullable();
            $table->string('on_failure', 24)->default('keep_maintenance'); // keep_maintenance|refreeze_anyway
            $table->boolean('allow_reboot')->default(true);
            $table->unsignedTinyInteger('max_reboot_cycles')->default(2);
            $table->unsignedSmallInteger('max_concurrency')->default(10);
            $table->boolean('touches_protected')->default(false);
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->json('summary')->nullable();
            $table->timestamps();
        });

        Schema::create('patch_run_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('run_id')->index();
            $table->uuid('device_id')->index();
            $table->boolean('protected')->default(false);
            $table->boolean('thawed')->default(false);
            $table->string('state', 24)->default('queued')->index();
            $table->string('result', 16)->nullable(); // success|failed|skipped|deferred
            $table->timestamp('state_since')->nullable();
            $table->unsignedTinyInteger('reboot_cycles')->default(0);
            $table->uuid('current_job_id')->nullable();
            $table->uuid('current_command_id')->nullable();
            $table->json('approved_updates')->nullable();
            $table->json('installed')->nullable();
            $table->json('failed')->nullable();
            $table->json('timeline')->nullable();
            $table->string('error', 500)->nullable();
            $table->boolean('alerted')->default(false);
            $table->timestamps();
            $table->unique(['run_id', 'device_id']);
        });

        $now = now();
        foreach (self::PERMISSIONS as $slug => $description) {
            if (! DB::table('permissions')->where('slug', $slug)->exists()) {
                DB::table('permissions')->insert([
                    'id' => (string) Str::uuid(), 'name' => $slug, 'slug' => $slug, 'description' => $description,
                    'created_at' => $now, 'updated_at' => $now,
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

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();
        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        foreach (['patch_run_devices', 'patch_runs', 'patch_approvals', 'patch_rings', 'patch_device_scans', 'patch_device_updates', 'patch_updates'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
