<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Directory / identity permissions. Inserted idempotently and granted to every super-admin role (same upgrade path as
 * the other permission migrations).
 */
return new class extends Migration {
    /** @var array<string,string> */
    private const PERMISSIONS = [
        'directory.view' => 'View the directory (users, groups, computers) and directory sources',
        'directory.manage' => 'Create, edit, import and sync directory objects and directory sources',
        'directory.laps.reveal' => 'Reveal a managed local administrator password (re-authentication and audit apply)',
        'directory.access.manage' => 'Request and revoke temporary administrator rights on computers',
        'directory.access.approve' => 'Approve or reject temporary administrator rights and password reveals',
    ];

    public function up(): void
    {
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

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id')->all();
        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }
};
