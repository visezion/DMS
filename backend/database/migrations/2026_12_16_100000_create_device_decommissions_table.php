<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * "Remove from DMS and the domain": one row per run that takes a PC out of management step by step (protection, temporary admin
 * rights, DMS apps and settings, a final local admin password, leaving the domain, the agent, then the AD computer account).
 * The steps column keeps each step's state and the job runs it waits for. Plus the devices.decommission permission, inserted
 * idempotently and granted to every super-admin role (same upgrade path as the other permission migrations).
 */
return new class extends Migration {
    /** @var array<string,string> */
    private const PERMISSIONS = [
        'devices.decommission' => 'Remove a PC from DMS and the domain: undo what DMS installed and changed, leave the domain, remove the agent and delete the AD computer account',
    ];

    public function up(): void
    {
        Schema::create('device_decommissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('hostname', 255);
            $table->string('status', 32)->default('running')->index(); // running | failed | completed | cancelled
            $table->string('current_step', 64)->nullable();
            $table->json('steps');
            $table->text('reason');
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('laps_account_id', 64)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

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
        Schema::dropIfExists('device_decommissions');
    }
};
