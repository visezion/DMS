<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * - users: TOTP replay protection (last accepted step), hashed recovery codes, password change timestamp.
 * - platform.admin permission, granted only to platform-level (tenant_id NULL) super-admin roles.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'mfa_last_step')) {
                $table->unsignedBigInteger('mfa_last_step')->nullable();
            }
            if (! Schema::hasColumn('users', 'mfa_recovery_codes')) {
                $table->text('mfa_recovery_codes')->nullable();
            }
            if (! Schema::hasColumn('users', 'password_changed_at')) {
                $table->timestamp('password_changed_at')->nullable();
            }
        });

        $now = now();
        $permissionId = DB::table('permissions')->where('slug', 'platform.admin')->value('id');
        if (! $permissionId) {
            $permissionId = (string) Str::uuid();
            DB::table('permissions')->insert([
                'id' => $permissionId,
                'name' => 'platform.admin',
                'slug' => 'platform.admin',
                'description' => 'Platform-level: command-signing key rotation, agent builds/uploads, host process control, platform settings',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleIds = DB::table('roles')->where('slug', 'super-admin')->whereNull('tenant_id')->pluck('id')->all();
        foreach ($roleIds as $roleId) {
            $linked = DB::table('permission_role')->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
            if (! $linked) {
                DB::table('permission_role')->insert([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                    'created_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('slug', 'platform.admin')->value('id');
        if ($permissionId) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        Schema::table('users', function (Blueprint $table) {
            foreach (['mfa_last_step', 'mfa_recovery_codes', 'password_changed_at'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
