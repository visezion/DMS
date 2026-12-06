<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Fail-closed multi-tenancy, step 2: tenant_id NOT NULL on business tables.
 *
 * - MySQL / PostgreSQL: ALTER the column to NOT NULL, per table, only when no NULL row remains (after the backfill of
 *   the previous migration). A table that still holds NULL rows is skipped and logged; fix the rows and re-run
 *   `php artisan dms:tenancy:audit --fix` and migrate again.
 * - SQLite: ALTER COLUMN is not supported without rebuilding the table (risky with the many indexes here), so the column
 *   stays nullable and the BelongsToTenant trait refuses to write a NULL tenant_id (application-level guard).
 *
 * Tables where NULL is a legitimate platform row stay nullable: users, roles, audit_logs, agent_releases,
 * protection_engine_releases, key_materials, connector_instances, control_plane_settings.
 */
return new class extends Migration
{
    /** @return list<string> */
    public static function tables(): array
    {
        return [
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
            // inherited from parents by the previous migration
            'behavior_anomaly_cases', 'behavior_anomaly_signals', 'behavior_policy_recommendations',
            'behavior_policy_feedback', 'behavior_remediation_executions', 'autonomous_execution_results',
            'confidence_evidence', 'classroom_device_state', 'classroom_room_devices', 'classroom_run_devices',
            'compliance_results', 'device_behavior_baselines', 'device_behavior_drift_events', 'device_behavior_logs',
            'device_identities', 'directory_group_members', 'job_runs', 'job_events', 'package_versions', 'package_files',
            'policy_versions', 'policy_rules',
        ];
    }

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return; // SQLite: application-level guard only (see class comment)
        }

        foreach (self::tables() as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            if (DB::table($table)->whereNull('tenant_id')->exists()) {
                Log::warning("Tenancy: {$table} still has rows without tenant_id; tenant_id left nullable.");

                continue;
            }

            $column = collect(Schema::getColumns($table))->firstWhere('name', 'tenant_id');
            if (! $column || ! $column['nullable']) {
                continue;
            }

            $wrappedTable = DB::connection()->getQueryGrammar()->wrapTable($table);
            if ($driver === 'pgsql') {
                DB::statement("ALTER TABLE {$wrappedTable} ALTER COLUMN \"tenant_id\" SET NOT NULL");
            } else {
                // MySQL needs the full column definition; tenant_id is a plain uuid (char(36)) without default.
                DB::statement("ALTER TABLE {$wrappedTable} MODIFY `tenant_id` ".$column['type'].' NOT NULL');
            }
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        foreach (self::tables() as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            $wrappedTable = DB::connection()->getQueryGrammar()->wrapTable($table);
            if ($driver === 'pgsql') {
                DB::statement("ALTER TABLE {$wrappedTable} ALTER COLUMN \"tenant_id\" DROP NOT NULL");
            } else {
                $column = collect(Schema::getColumns($table))->firstWhere('name', 'tenant_id');
                DB::statement("ALTER TABLE {$wrappedTable} MODIFY `tenant_id` ".$column['type'].' NULL');
            }
        }
    }
};
