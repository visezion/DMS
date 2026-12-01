<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Optional defence in depth (PostgreSQL only; a no-op on SQLite and MySQL).
 *
 * Row-level-security policies on the main business tables: a row is visible/writable when its tenant_id equals the
 * session setting app.tenant_id, or when app.platform is 'on' (explicit platform mode), or when the row has no tenant
 * (platform rows). TenantContext sets both settings (set_config) whenever the context changes, per request / job.
 *
 * ENABLE (not FORCE) ROW LEVEL SECURITY: the policies bind a non-owner application role. Run the application with a
 * dedicated role that does not own the tables (migrations keep using the owner). See docs/strategy/TENANCY.md.
 */
return new class extends Migration
{
    private const TABLES = [
        'devices', 'device_groups', 'policies', 'packages', 'jobs', 'job_runs', 'enrollment_tokens',
        'protection_commands', 'protection_events', 'device_protection_states', 'threat_findings',
        'device_security_events', 'directory_users', 'directory_computers', 'directory_groups', 'assets', 'tickets',
        'remote_sessions', 'classroom_rooms', 'classroom_runs', 'network_switches', 'network_subnets', 'network_addresses',
        'lockdown_revisions', 'patch_runs', 'patch_rings', 'connector_instances', 'integration_outbox',
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            DB::statement("ALTER TABLE \"{$table}\" ENABLE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON \"{$table}\"");
            DB::statement(
                "CREATE POLICY tenant_isolation ON \"{$table}\" "
                ."USING (tenant_id IS NULL OR current_setting('app.platform', true) = 'on' OR tenant_id::text = current_setting('app.tenant_id', true)) "
                ."WITH CHECK (tenant_id IS NULL OR current_setting('app.platform', true) = 'on' OR tenant_id::text = current_setting('app.tenant_id', true))"
            );
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON \"{$table}\"");
            DB::statement("ALTER TABLE \"{$table}\" DISABLE ROW LEVEL SECURITY");
        }
    }
};
