<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Fail-closed multi-tenancy, step 1 (docs/strategy/TENANCY.md):
 *  - every business table that lacked tenant_id gets one (nullable here, see the next migration for NOT NULL),
 *  - existing rows are backfilled: children inherit their parent's tenant, everything else goes to the default tenant
 *    (the one organisation of a standalone install; the oldest tenant otherwise; created if none exists),
 *  - API tokens are bound to their owner's tenant,
 *  - indexes on tenant_id (+ the most common lookup columns).
 * Portable: only the schema builder and correlated sub-selects (SQLite / MySQL / PostgreSQL).
 */
return new class extends Migration
{
    /** Tables that gain tenant_id: table => [parent foreign key, parent table] (null = no parent). */
    private const CHILD_TABLES = [
        'behavior_anomaly_cases' => ['device_id', 'devices'],
        'behavior_anomaly_signals' => ['anomaly_case_id', 'behavior_anomaly_cases'],
        'behavior_policy_recommendations' => ['anomaly_case_id', 'behavior_anomaly_cases'],
        'behavior_policy_feedback' => ['recommendation_id', 'behavior_policy_recommendations'],
        'behavior_remediation_executions' => ['device_id', 'devices'],
        'autonomous_execution_results' => ['decision_id', 'autonomous_decisions'],
        'confidence_evidence' => ['decision_id', 'autonomous_decisions'],
        'classroom_device_state' => ['device_id', 'devices'],
        'classroom_room_devices' => ['room_id', 'classroom_rooms'],
        'classroom_run_devices' => ['run_id', 'classroom_runs'],
        'compliance_results' => ['device_id', 'devices'],
        'device_behavior_baselines' => ['device_id', 'devices'],
        'device_behavior_drift_events' => ['device_id', 'devices'],
        'device_behavior_logs' => ['device_id', 'devices'],
        'device_identities' => ['device_id', 'devices'],
        'directory_group_members' => ['group_id', 'directory_groups'],
        'job_runs' => ['job_id', 'jobs'],
        'job_events' => ['job_run_id', 'job_runs'],
        'package_versions' => ['package_id', 'packages'],
        'package_files' => ['package_version_id', 'package_versions'],
        'policy_versions' => ['policy_id', 'policies'],
        'policy_rules' => ['policy_version_id', 'policy_versions'],
    ];

    /**
     * Existing nullable business tables whose NULL rows are backfilled with the default tenant. Tables where NULL is a
     * legitimate platform row (users, roles, audit_logs, agent_releases, protection_engine_releases, key_materials,
     * connector_instances, control_plane_settings) are deliberately not touched.
     */
    private const BACKFILL_TABLES = [
        'action_guardrails', 'action_rollbacks', 'admin_notes', 'agent_policies', 'ai_investigations',
        'ai_recommendations', 'app_control_observations', 'app_control_reports', 'approval_requests', 'asset_events',
        'assets', 'assistant_messages', 'assistant_sessions', 'autonomous_action_definitions', 'autonomous_decisions',
        'autonomous_response_policies', 'autonomy_policies', 'classroom_attendance', 'classroom_profiles',
        'classroom_rooms', 'classroom_runs', 'classroom_sessions', 'confidence_thresholds', 'correlated_incidents',
        'device_groups', 'device_health_scores', 'device_health_snapshots', 'device_protection_states',
        'device_risk_scores', 'device_security_events', 'devices', 'directory_computers', 'directory_groups',
        'directory_ous', 'directory_users', 'enrollment_tokens', 'feature_snapshots', 'incident_timelines',
        'integration_outbox', 'integration_routes', 'jobs', 'kb_articles', 'laps_accounts', 'lockdown_approvals',
        'lockdown_kill_switch_events', 'lockdown_revisions', 'maintenance_executions', 'maintenance_schedules',
        'network_addresses', 'network_mac_ports', 'network_ports', 'network_snmp_credentials', 'network_subnets',
        'network_switches', 'operator_conversations', 'packages', 'patch_approvals', 'patch_device_scans',
        'patch_device_updates', 'patch_rings', 'patch_run_devices', 'patch_runs', 'patch_updates', 'policies',
        'protection_blackout_periods', 'protection_commands', 'protection_events', 'protection_recovery_operations',
        'remediation_action_results', 'remediation_actions', 'remediation_plans', 'remote_device_links',
        'remote_policies', 'remote_sessions', 'risk_action_mappings', 'sla_policies', 'software_licenses',
        'temp_admin_grants', 'threat_findings', 'ticket_attachments', 'ticket_comments', 'ticket_events', 'tickets',
        'timeline_events',
    ];

    /** Composite lookup indexes: table => columns (created only when every column exists). */
    private const LOOKUP_INDEXES = [
        'devices' => ['status'],
        'jobs' => ['status'],
        'job_runs' => ['status'],
        'audit_logs' => ['created_at'],
        'protection_commands' => ['status'],
        'protection_events' => ['occurred_at'],
        'device_security_events' => ['occurred_at'],
        'tickets' => ['status'],
        'assets' => ['status'],
        'patch_runs' => ['state'],
    ];

    public function up(): void
    {
        foreach (array_keys(self::CHILD_TABLES) as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'tenant_id')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->uuid('tenant_id')->nullable()->index();
                });
            }
        }
        if (Schema::hasTable('personal_access_tokens') && ! Schema::hasColumn('personal_access_tokens', 'tenant_id')) {
            Schema::table('personal_access_tokens', function (Blueprint $blueprint): void {
                $blueprint->uuid('tenant_id')->nullable()->index();
            });
        }

        $this->relaxThreatFindingUnique();
        $this->backfill();
        $this->lookupIndexes();
    }

    /**
     * threat_findings was unique on (tenant_id, fingerprint, status) - without the device. With tenant_id NULL (every
     * row so far) the index never fired; once tenants are filled it would let only ONE device per tenant carry a given
     * finding. The real key is per device: replace it by a lookup index.
     */
    private function relaxThreatFindingUnique(): void
    {
        $name = 'threat_findings_tenant_fingerprint_status_unique';
        if (! Schema::hasTable('threat_findings')) {
            return;
        }
        $hasUnique = collect(Schema::getIndexes('threat_findings'))->contains(fn (array $index): bool => $index['name'] === $name);
        if ($hasUnique) {
            Schema::table('threat_findings', function (Blueprint $blueprint) use ($name): void {
                $blueprint->dropUnique($name);
            });
        }
        $lookup = 'threat_findings_tenant_device_fp_status_idx';
        $hasLookup = collect(Schema::getIndexes('threat_findings'))->contains(fn (array $index): bool => $index['name'] === $lookup);
        if (! $hasLookup) {
            Schema::table('threat_findings', function (Blueprint $blueprint) use ($lookup): void {
                $blueprint->index(['tenant_id', 'device_id', 'fingerprint', 'status'], $lookup);
            });
        }
    }

    public function down(): void
    {
        foreach (self::LOOKUP_INDEXES as $table => $columns) {
            $name = $table.'_tenant_'.implode('_', $columns).'_idx';
            if (Schema::hasTable($table) && collect(Schema::getIndexes($table))->contains(fn (array $index): bool => $index['name'] === $name)) {
                Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                    $blueprint->dropIndex($name);
                });
            }
        }
        foreach (array_keys(self::CHILD_TABLES) as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
                Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                    $blueprint->dropIndex($table.'_tenant_id_index');
                    $blueprint->dropColumn('tenant_id');
                });
            }
        }
        if (Schema::hasTable('threat_findings')) {
            Schema::table('threat_findings', function (Blueprint $blueprint): void {
                $blueprint->dropIndex('threat_findings_tenant_device_fp_status_idx');
            });
        }
        if (Schema::hasColumn('personal_access_tokens', 'tenant_id')) {
            Schema::table('personal_access_tokens', function (Blueprint $blueprint): void {
                $blueprint->dropIndex('personal_access_tokens_tenant_id_index');
                $blueprint->dropColumn('tenant_id');
            });
        }
    }

    private function backfill(): void
    {
        $hasRowsToBackfill = false;
        foreach (self::BACKFILL_TABLES as $table) {
            if ($this->hasNullTenantRows($table)) {
                $hasRowsToBackfill = true;
                break;
            }
        }

        $defaultTenantId = $this->defaultTenantId($hasRowsToBackfill);

        if ($defaultTenantId !== null) {
            foreach (self::BACKFILL_TABLES as $table) {
                if ($this->hasNullTenantRows($table)) {
                    $this->assign($table, $defaultTenantId);
                }
            }
        }

        // Children inherit the tenant of their parent; orphans (parent gone) fall back to the default tenant.
        $grammar = DB::connection()->getQueryGrammar();
        foreach (self::CHILD_TABLES as $table => [$foreignKey, $parent]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id') || ! Schema::hasColumn($table, $foreignKey)) {
                continue;
            }
            if (Schema::hasTable($parent) && Schema::hasColumn($parent, 'tenant_id')) {
                $child = $grammar->wrapTable($table);
                $parentTable = $grammar->wrapTable($parent);
                DB::table($table)->whereNull('tenant_id')->update([
                    'tenant_id' => DB::raw(sprintf(
                        '(select p.tenant_id from %s p where p.id = %s.%s)',
                        $parentTable,
                        $child,
                        $grammar->wrap($foreignKey)
                    )),
                ]);
            }
            if ($defaultTenantId !== null) {
                $this->assign($table, $defaultTenantId);
            }
        }

        // API tokens are bound to the tenant of their owner (platform users: NULL).
        if (Schema::hasTable('personal_access_tokens') && Schema::hasTable('users')) {
            DB::table('personal_access_tokens')
                ->whereNull('tenant_id')
                ->where('tokenable_type', 'App\\Models\\User')
                ->update(['tenant_id' => DB::raw('(select u.tenant_id from users u where u.id = personal_access_tokens.tokenable_id)')]);
        }
    }

    /**
     * Sets the tenant on every NULL row. A unique index that includes tenant_id (e.g. threat_findings) can reject the
     * bulk update when pre-existing rows duplicated each other under NULL; those rows are then assigned one by one and
     * the conflicting ones stay NULL (invisible to every tenant = fail closed) and are logged for manual review
     * (`php artisan dms:tenancy:audit`).
     */
    private function assign(string $table, string $tenantId): void
    {
        try {
            DB::table($table)->whereNull('tenant_id')->update(['tenant_id' => $tenantId]);

            return;
        } catch (UniqueConstraintViolationException) {
            // fall through to the row-by-row path
        }

        if (! Schema::hasColumn($table, 'id')) {
            Log::warning("Tenancy backfill: {$table} has unique conflicts and no id column; rows left without tenant_id.");

            return;
        }

        $skipped = 0;
        $ids = DB::table($table)->whereNull('tenant_id')->pluck('id');
        foreach ($ids as $id) {
            try {
                DB::table($table)->where('id', $id)->update(['tenant_id' => $tenantId]);
            } catch (UniqueConstraintViolationException) {
                $skipped++;
            }
        }
        if ($skipped > 0) {
            Log::warning("Tenancy backfill: {$skipped} row(s) of {$table} conflict with a unique index and keep a NULL tenant_id.");
        }
    }

    private function hasNullTenantRows(string $table): bool
    {
        return Schema::hasTable($table)
            && Schema::hasColumn($table, 'tenant_id')
            && DB::table($table)->whereNull('tenant_id')->exists();
    }

    /**
     * The tenant that receives rows without one. Standalone install: its only organisation (created when missing).
     * Multi-tenant install with tenants: the oldest tenant (orphans cannot be attributed better; review afterwards).
     * No tenants and nothing to backfill: nothing is created (a fresh multi-tenant install starts empty).
     */
    private function defaultTenantId(bool $hasRowsToBackfill): ?string
    {
        if (! Schema::hasTable('tenants')) {
            return null;
        }

        $id = DB::table('tenants')->where('status', 'active')->orderBy('created_at')->orderBy('id')->value('id')
            ?? DB::table('tenants')->orderBy('created_at')->orderBy('id')->value('id');
        if (is_string($id) && $id !== '') {
            return $id;
        }

        if (! $hasRowsToBackfill && ! (bool) config('dms.standalone_mode', true)) {
            return null;
        }

        $id = (string) Str::uuid();
        DB::table('tenants')->insert([
            'id' => $id,
            'name' => (string) config('dms.default_tenant_name', 'Default organisation'),
            'slug' => 'default',
            'status' => 'active',
            'settings' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Log::info('Tenancy backfill: created the default tenant '.$id.'.');

        return $id;
    }

    private function lookupIndexes(): void
    {
        foreach (self::LOOKUP_INDEXES as $table => $columns) {
            $all = array_merge(['tenant_id'], $columns);
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($all as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue 2;
                }
            }
            $name = $table.'_tenant_'.implode('_', $columns).'_idx';
            Schema::table($table, function (Blueprint $blueprint) use ($all, $name): void {
                $blueprint->index($all, $name);
            });
        }
    }
};
