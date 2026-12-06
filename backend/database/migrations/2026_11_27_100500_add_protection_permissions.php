<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Upgrade path for existing installs: the RBAC seeder is only run on fresh installs, so the
 * Workstation Protection permissions are inserted here (idempotently) and granted to every
 * super-admin role so existing super-admins keep access to everything.
 */
return new class extends Migration {
    /**
     * @var array<string,string>
     */
    private const PERMISSIONS = [
        'protection.view' => 'View Workstation Protection pages (read-only)',
        'protection.operate' => 'Freeze/thaw/restart/power/notify/status/diagnostics commands',
        'protection.manage' => 'Manage protection policies, volumes, overlay, exclusions, schedules, blackout periods and settings',
        'protection.recovery' => 'Recovery codes, emergency recovery and engine uninstall',
        'protection.releases' => 'Manage engine releases and engine deployment',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $slug => $description) {
            $exists = DB::table('permissions')->where('slug', $slug)->exists();
            if (! $exists) {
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

        $permissionIds = DB::table('permissions')
            ->whereIn('slug', array_keys(self::PERMISSIONS))
            ->pluck('id')
            ->all();
        $superAdminRoleIds = DB::table('roles')->where('slug', 'super-admin')->pluck('id')->all();

        foreach ($superAdminRoleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                $linked = DB::table('permission_role')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->exists();
                if (! $linked) {
                    DB::table('permission_role')->insert([
                        'permission_id' => $permissionId,
                        'role_id' => $roleId,
                        'created_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', array_keys(self::PERMISSIONS))
            ->pluck('id')
            ->all();

        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }
};
