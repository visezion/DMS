<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Remote support (roadmap D7): device-to-remote-tool links, per-group policy and the session record.
 * The old `devices.meshcentral_device_id` column is kept and still written when a MeshCentral link is confirmed (additive only).
 *
 * Portable on SQLite, MySQL and PostgreSQL: uuid/string/json/integer/timestamp columns only, no enums, no partial indexes.
 * A session never stores a connection link or password: links are credentials and are created at the moment they are used.
 */
return new class extends Migration {
    /** @var array<string,string> */
    private const PERMISSIONS = [
        'remote.view' => 'View remote support sessions and which computers are linked to a remote tool',
        'remote.start' => 'Start an attended remote support session (the person at the PC is asked or told) and confirm device links',
        'remote.unattended' => 'Start a remote session on a PC without asking the user, where the group policy allows it, and approve such requests',
    ];

    public function up(): void
    {
        Schema::create('remote_device_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->string('provider', 24); // meshcentral|guacamole|rustdesk
            $table->uuid('connector_instance_id')->nullable()->index();
            $table->string('external_id', 255)->nullable(); // MeshCentral node id, Guacamole connection id, RustDesk ID
            $table->string('external_name', 255)->nullable();
            $table->string('match_method', 16)->default('manual'); // hostname|mac|serial|manual
            $table->string('status', 16)->default('suggested'); // suggested|confirmed
            $table->json('settings')->nullable(); // Guacamole: protocol, host, port. Never passwords.
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'provider']);
            $table->index(['provider', 'external_id']);
        });

        Schema::create('remote_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_group_id')->nullable()->unique(); // null = the default for computers with no group policy
            $table->string('mode', 24)->default('consent_required'); // consent_required|notify_only|unattended_allowed
            $table->boolean('require_approval')->default(false);
            $table->unsignedSmallInteger('max_minutes')->default(60);
            $table->unsignedSmallInteger('consent_timeout_seconds')->default(60);
            $table->timestamps();
        });

        Schema::create('remote_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable()->index();
            $table->uuid('device_id')->index();
            $table->unsignedBigInteger('requested_by')->nullable()->index();
            $table->string('provider', 24);
            $table->uuid('connector_instance_id')->nullable();
            $table->string('method', 32); // desktop|terminal|files|rdp|ssh|vnc|rustdesk
            $table->string('reason', 500);
            $table->string('policy_mode', 24);
            $table->boolean('unattended')->default(false);
            $table->string('consent_result', 16)->default('not_required'); // not_required|pending|granted|denied|timeout|no_user|notified|failed
            $table->string('consent_user', 190)->nullable();
            $table->uuid('consent_job_id')->nullable();
            $table->string('status', 20)->default('requested')->index(); // awaiting_approval|awaiting_consent|ready|active|ended|declined|expired|failed|cancelled
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedSmallInteger('max_minutes')->default(60);
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('link_issued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('ended_by', 16)->nullable(); // technician|expiry|connector
            $table->string('note', 500)->nullable();
            $table->json('cleanup')->nullable(); // connector clean-up facts (Guacamole temporary user id). No secrets.
            $table->string('initiated_via', 16)->default('console');
            $table->timestamps();
            $table->index(['device_id', 'created_at']);
        });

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
        Schema::dropIfExists('remote_sessions');
        Schema::dropIfExists('remote_policies');
        Schema::dropIfExists('remote_device_links');
    }
};
