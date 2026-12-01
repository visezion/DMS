<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Automation and AI permissions, inserted idempotently and granted to every super-admin role. */
return new class extends Migration {
    /** @var array<string,string> */
    private const PERMISSIONS = [
        'automation.view' => 'View workflows, their runs and the automation pages',
        'automation.edit' => 'Create and edit draft workflows and run them in dry-run mode',
        'automation.run' => 'Start workflows, cancel runs and decide the approval steps of a run',
        'automation.publish' => 'Publish workflows (make them live) and archive them',
        'ai.use' => 'Use the optional AI helpers (summaries, explanations, drafts); they only propose',
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::PERMISSIONS as $slug => $description) {
            if (! DB::table('permissions')->where('slug', $slug)->exists()) {
                DB::table('permissions')->insert(['id' => (string) Str::uuid(), 'name' => $slug, 'slug' => $slug, 'description' => $description, 'created_at' => $now, 'updated_at' => $now]);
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
