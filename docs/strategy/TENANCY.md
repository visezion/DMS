# Multi-tenancy (fail closed)

Status: implemented on `feature/dms-freeze-native-protection`. Findings that motivated it: `docs/strategy/research/01-backend-architecture-security.md`
(opt-in scoping, `standalone_mode` default true, null tenant = no filtering, 21+ unscoped models); design target:
`research/07-platform-architecture.md` section 3.5; platform vs tenant roles: `SECURITY_REMEDIATION.md`.

## Model

Organisation (`tenants` row) is the isolation boundary. Every business row carries `tenant_id`. There is no mode in which a
missing tenant means "everything":

| Context | Behaviour of a tenant-scoped model |
| --- | --- |
| Tenant resolved (request, device, job, `Tenancy::runForTenant`) | reads/writes confined to that tenant |
| Standalone install, nothing explicit | the single default organisation is resolved lazily by `TenantContext::tenantId()` - same scope code, same `WHERE tenant_id = ?` |
| Nothing resolvable (multi-tenant) | **`MissingTenantContextException`** on read and on create (HTTP 409 `tenant_context_required`) |
| `Tenancy::runAsPlatform()` / audited all-organisations switch / `dms:*` console commands | unfiltered; creates still need a tenant (context, parent row, or explicit) except documented platform rows |

### Components

* `App\Models\Concerns\BelongsToTenant` - global scope `tenant` + hooks. On create `tenant_id` comes from the explicit context, else the
  first declared parent (`tenantParents()`), else the standalone default, else the write fails. A write into another tenant
  (`CrossTenantViolationException`), moving a row to another tenant, or attaching a child to a parent of another tenant is refused.
  Per-model hooks: `tenantParents()` (fk => parent class), `tenantAllowsPlatformRows()` (NULL tenant is a real platform row),
  `tenantIncludesNullRows()` (identity models in a standalone install), `tenantPlatformRowsWithoutContext()` (audit log only).
* `App\Support\TenantContext` (singleton) and `App\Support\Tenancy` (`runForTenant`, `runAsPlatform`, `eachTenant`, `currentId`).
* `App\Support\TenancyRegistry` - the platform-level model list with reasons; drives the CI inventory test and `dms:tenancy:audit`.
* Exceptions: `App\Exceptions\Tenancy\MissingTenantContextException` (409), `CrossTenantViolationException` (403).

### Context resolution

| Entry | Resolution |
| --- | --- |
| Web session | `ResolveTenantContext` (always registered, standalone too): the user's tenant. A tenantless **platform.admin** user may select an organisation (session, `X-Tenant-Id` / `X-Tenant-Slug`) or the explicit "all organisations" mode; **both are audited** (`tenant.context.switch`, `tenant.context.all`). Tenantless users without `platform.admin`, and tenant users, cannot switch. A platform user with neither selection has *no* context and gets 409 on tenant pages. |
| API token (Sanctum) | `App\Models\PersonalAccessToken` stores `tenant_id` (the owner's tenant at creation). If the owner moves to another tenant the token no longer matches and the request has no context (fail closed). Authentication itself (`TenantAwareUserProvider`, token `tokenable`) looks users up as platform because the context is derived from the user. |
| Branch relay endpoints | `POST /relay/heartbeat`: `VerifyRelayRequest` finds the relay by id (platform lookup), verifies its Ed25519 signature and then sets the relay's organisation as the context. `POST /relay/enroll`: the one-time token (platform lookup by hash) names the organisation; the key is bound inside it. A relayed device request is attested in the DEVICE's organisation, so a relay of another organisation is not found. `relay_id` is globally unique. |
| Device / agent endpoints | `VerifyDeviceRequest` resolves the claimed device's tenant (platform lookup by id) before the authenticator reads scoped rows, keeps it only if authentication succeeds, and refuses a body `device_id` that differs from the authenticated device. All later reads/writes in the request are scoped to the device's tenant. Enrollment takes the tenant from the one-time enrollment token. The old behaviour (trusting `device_id` in the payload for tenant selection before authentication) is gone. |
| Queued jobs | The dispatching context (`tenant_id` or `platform`) is serialized into every payload (`Queue::createPayloadUsing`); the worker restores it around the job (`Queue::before/after/failing`). A job dispatched with no context runs with none (standalone: default org; multi-tenant: fails closed). |
| Scheduler / commands | `dms:*` commands and `db:seed` run explicitly as platform (they work across organisations; the rows carry `tenant_id`) via `CommandStarting`/`CommandFinished`. Per-organisation work uses `Tenancy::eachTenant()`. Any other artisan command (e.g. tinker) starts with no context. |
| Standalone install | No configuration. The default organisation (oldest tenant, created on first use as slug `default`) is resolved through `TenantContext::tenantId()`; rows created without a tenant get it. `dms.standalone_mode` now only chooses *where the tenant comes from* (default org vs user/device/token); it never switches scoping off. |

### Platform-level vs tenant data

* **Users / roles:** tenant users and roles carry the tenant. A user/role with `tenant_id = NULL` is a *platform* identity (only those can hold
  `platform.admin`; see `User::hasPermission`). In a standalone install NULL identity rows are visible with the default org
  (`tenantIncludesNullRows`) because the platform *is* the one organisation there; in multi-tenant mode they are invisible to tenants.
* **Permissions** are a global slug catalogue. **Platform settings, PKI, LAPS sealing keys, OUI data, API tokens** are platform-level (below).
* **Releases / signing keys / connectors / audit log** are scoped with NULL = platform row (shared agent release, platform signing key,
  platform connector, platform audit event). Tenants see only their own rows; platform mode sees all.
* Settings in `control_plane_settings` are tenant-keyed (`tenant:<id>:<key>`); the builder refuses to run without a context in multi-tenant mode.

## Inventory (every Eloquent model)

Generated from the schema and `TenancyRegistry`; the CI test `TenancyModelInventoryTest` keeps it honest (a model that is
neither `BelongsToTenant` nor listed in `TenancyRegistry::PLATFORM_MODELS` fails the build).

| Model | Table | Class | Notes |
| --- | --- | --- | --- |
| Backup\BackupRun | `backup_runs` | Platform | Server backups cover the whole DMS server (database, keys, PKI); one backup history, visible only to a platform user in multi-tenant mode (`backup.view` is refused to tenant users). |
| Backup\ConfigVersion | `config_versions` | Scoped | Immutable configuration snapshots; NULL tenant = a platform policy or connector. Secrets are never stored. |
| Backup\EndpointBackupPolicy | `endpoint_backup_policies` | Scoped | Credentials kept APP_KEY-encrypted and hidden from serialisation. |
| Backup\DeviceBackupKey | `device_backup_keys` | Scoped | Public key a device generated for receiving sealed backup credentials. |
| Backup\EndpointBackupRun | `endpoint_backup_runs` | Scoped | Results of endpoint backup jobs. |
| ControlPlaneSetting | `control_plane_settings` | Platform | Per-tenant settings stored under a "tenant:<id>:" key prefix (platform keys have none); builder fails closed without a context. |
| Identity\ConsoleIdentityLink | `console_identity_links` | Platform | Owned by a user (tenant-scoped); reached only through the user. No tenant column of its own. |
| Identity\LapsKey | `identity_laps_keys` | Platform | Server-wide LAPS sealing key pair (APP_KEY encrypted); not organisation data. |
| Identity\WebauthnCredential | `webauthn_credentials` | Platform | Owned by a user (tenant-scoped); reached only through the user. No tenant column of its own. |
| Network\NetworkOui | `network_oui` | Platform | Public IEEE OUI vendor reference data. |
| Permission | `permissions` | Platform | Global permission catalogue (slugs); roles, which are tenant-scoped, grant them. |
| PersonalAccessToken | `personal_access_tokens` | Platform | Sanctum token: resolved before any tenant exists; carries tenant_id and is bound to its owner's tenant by the middleware. |
| PkiCertificate | `pki_certificates` | Platform | Internal PKI (CA / server / device certificates) is installed once per server; issuance is gated by platform.admin / device auth. |
| PlatformSetting | `platform_settings` | Platform | Platform/server settings (URLs, device-auth mode, PKI, setup state); only platform.admin edits them. |
| Tenant | `tenants` | Platform | The organisation registry itself. |
| ActionGuardrail | `action_guardrails` | Scoped |  |
| ActionRollback | `action_rollbacks` | Scoped |  |
| AdminNote | `admin_notes` | Scoped |  |
| AgentPolicy | `agent_policies` | Scoped |  |
| AiInvestigation | `ai_investigations` | Scoped |  |
| AiRecommendation | `ai_recommendations` | Scoped |  |
| ApprovalRequest | `approval_requests` | Scoped |  |
| Assets\SoftwareLicense | `software_licenses` | Scoped |  |
| AssistantMessage | `assistant_messages` | Scoped |  |
| AssistantSession | `assistant_sessions` | Scoped |  |
| AutonomousActionDefinition | `autonomous_action_definitions` | Scoped |  |
| AutonomousDecision | `autonomous_decisions` | Scoped |  |
| AutonomousResponsePolicy | `autonomous_response_policies` | Scoped |  |
| AutonomyPolicy | `autonomy_policies` | Scoped |  |
| Classroom\ClassroomProfile | `classroom_profiles` | Scoped |  |
| Classroom\ClassroomRoom | `classroom_rooms` | Scoped |  |
| Classroom\ClassroomRun | `classroom_runs` | Scoped |  |
| Classroom\ClassroomSession | `classroom_sessions` | Scoped |  |
| ConfidenceThreshold | `confidence_thresholds` | Scoped |  |
| CorrelatedIncident | `correlated_incidents` | Scoped |  |
| Device | `devices` | Scoped |  |
| DeviceGroup | `device_groups` | Scoped |  |
| DmsJob | `jobs` | Scoped |  |
| EnrollmentToken | `enrollment_tokens` | Scoped |  |
| FeatureSnapshot | `feature_snapshots` | Scoped |  |
| Helpdesk\KbArticle | `kb_articles` | Scoped |  |
| Helpdesk\SlaPolicy | `sla_policies` | Scoped |  |
| Identity\DirectoryComputer | `directory_computers` | Scoped |  |
| Identity\DirectoryGroup | `directory_groups` | Scoped |  |
| Identity\DirectoryOu | `directory_ous` | Scoped |  |
| Identity\DirectoryUser | `directory_users` | Scoped |  |
| Identity\TempAdminGrant | `temp_admin_grants` | Scoped |  |
| IncidentTimeline | `incident_timelines` | Scoped |  |
| IntegrationOutbox | `integration_outbox` | Scoped |  |
| IntegrationRoute | `integration_routes` | Scoped |  |
| Lockdown\LockdownApproval | `lockdown_approvals` | Scoped |  |
| Lockdown\LockdownKillSwitchEvent | `lockdown_kill_switch_events` | Scoped |  |
| Lockdown\LockdownRevision | `lockdown_revisions` | Scoped |  |
| MaintenanceSchedule | `maintenance_schedules` | Scoped |  |
| Network\NetworkSnmpCredential | `network_snmp_credentials` | Scoped |  |
| Network\NetworkSubnet | `network_subnets` | Scoped |  |
| Network\NetworkSwitch | `network_switches` | Scoped |  |
| OperatorConversation | `operator_conversations` | Scoped |  |
| PackageModel | `packages` | Scoped |  |
| Patch\PatchApproval | `patch_approvals` | Scoped |  |
| Patch\PatchRing | `patch_rings` | Scoped |  |
| Patch\PatchRun | `patch_runs` | Scoped |  |
| Patch\PatchUpdate | `patch_updates` | Scoped |  |
| Policy | `policies` | Scoped |  |
| ProtectionBlackoutPeriod | `protection_blackout_periods` | Scoped |  |
| RemediationAction | `remediation_actions` | Scoped |  |
| RemediationActionResult | `remediation_action_results` | Scoped |  |
| RelayEnrolmentToken | `relay_enrolment_tokens` | Scoped |  |
| Relay | `relays` | Scoped |  |
| RemediationPlan | `remediation_plans` | Scoped |  |
| Remote\RemotePolicy | `remote_policies` | Scoped |  |
| RiskActionMapping | `risk_action_mappings` | Scoped |  |
| TimelineEvent | `timeline_events` | Scoped |  |
| AgentRelease | `agent_releases` | Scoped (NULL = platform row) | tenant_id nullable by design |
| AuditLog | `audit_logs` | Scoped (NULL = platform row) | tenant_id nullable by design |
| ConnectorInstance | `connector_instances` | Scoped (NULL = platform row) | tenant_id nullable by design |
| KeyMaterial | `key_materials` | Scoped (NULL = platform row) | tenant_id nullable by design |
| ProtectionEngineRelease | `protection_engine_releases` | Scoped (NULL = platform row) | tenant_id nullable by design |
| Role | `roles` | Scoped (NULL = platform row) | tenant_id nullable by design |
| User | `users` | Scoped (NULL = platform row) | tenant_id nullable by design |
| Assets\Asset | `assets` | Scoped (inherits parent) | parents: device_id -> Device |
| Assets\AssetEvent | `asset_events` | Scoped (inherits parent) | parents: asset_id -> Asset |
| AutonomousExecutionResult | `autonomous_execution_results` | Scoped (inherits parent) | parents: decision_id -> AutonomousDecision |
| BehaviorAnomalyCase | `behavior_anomaly_cases` | Scoped (inherits parent) | parents: device_id -> Device |
| BehaviorAnomalySignal | `behavior_anomaly_signals` | Scoped (inherits parent) | parents: anomaly_case_id -> BehaviorAnomalyCase |
| BehaviorPolicyFeedback | `behavior_policy_feedback` | Scoped (inherits parent) | parents: recommendation_id -> BehaviorPolicyRecommendation |
| BehaviorPolicyRecommendation | `behavior_policy_recommendations` | Scoped (inherits parent) | parents: anomaly_case_id -> BehaviorAnomalyCase |
| BehaviorRemediationExecution | `behavior_remediation_executions` | Scoped (inherits parent) | parents: device_id -> Device |
| Classroom\ClassroomAttendance | `classroom_attendance` | Scoped (inherits parent) | parents: device_id -> Device, room_id -> ClassroomRoom |
| Classroom\ClassroomDeviceState | `classroom_device_state` | Scoped (inherits parent) | parents: device_id -> Device |
| Classroom\ClassroomRoomDevice | `classroom_room_devices` | Scoped (inherits parent) | parents: room_id -> ClassroomRoom |
| Classroom\ClassroomRunDevice | `classroom_run_devices` | Scoped (inherits parent) | parents: run_id -> ClassroomRun |
| ComplianceResult | `compliance_results` | Scoped (inherits parent) | parents: device_id -> Device |
| ConfidenceEvidence | `confidence_evidence` | Scoped (inherits parent) | parents: decision_id -> AutonomousDecision |
| DeviceBehaviorBaseline | `device_behavior_baselines` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceBehaviorDriftEvent | `device_behavior_drift_events` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceBehaviorLog | `device_behavior_logs` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceHealthScore | `device_health_scores` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceHealthSnapshot | `device_health_snapshots` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceIdentity | `device_identities` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceProtectionState | `device_protection_states` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceRiskScore | `device_risk_scores` | Scoped (inherits parent) | parents: device_id -> Device |
| DeviceSecurityEvent | `device_security_events` | Scoped (inherits parent) | parents: device_id -> Device |
| Helpdesk\Ticket | `tickets` | Scoped (inherits parent) | parents: device_id -> Device, asset_id -> Asset |
| Helpdesk\TicketAttachment | `ticket_attachments` | Scoped (inherits parent) | parents: ticket_id -> Ticket |
| Helpdesk\TicketComment | `ticket_comments` | Scoped (inherits parent) | parents: ticket_id -> Ticket |
| Helpdesk\TicketEvent | `ticket_events` | Scoped (inherits parent) | parents: ticket_id -> Ticket |
| Identity\DirectoryGroupMember | `directory_group_members` | Scoped (inherits parent) | parents: group_id -> DirectoryGroup |
| Identity\LapsAccount | `laps_accounts` | Scoped (inherits parent) | parents: device_id -> Device |
| JobEvent | `job_events` | Scoped (inherits parent) | parents: job_run_id -> JobRun |
| JobRun | `job_runs` | Scoped (inherits parent) | parents: job_id -> DmsJob |
| Lockdown\AppControlObservation | `app_control_observations` | Scoped (inherits parent) | parents: device_id -> Device |
| Lockdown\AppControlReport | `app_control_reports` | Scoped (inherits parent) | parents: device_id -> Device |
| MaintenanceExecution | `maintenance_executions` | Scoped (inherits parent) | parents: device_id -> Device |
| Network\NetworkAddress | `network_addresses` | Scoped (inherits parent) | parents: subnet_id -> NetworkSubnet, device_id -> Device |
| Network\NetworkMacPort | `network_mac_ports` | Scoped (inherits parent) | parents: switch_id -> NetworkSwitch |
| Network\NetworkPort | `network_ports` | Scoped (inherits parent) | parents: switch_id -> NetworkSwitch |
| PackageFile | `package_files` | Scoped (inherits parent) | parents: package_version_id -> PackageVersion |
| PackageVersion | `package_versions` | Scoped (inherits parent) | parents: package_id -> PackageModel |
| Patch\PatchDeviceScan | `patch_device_scans` | Scoped (inherits parent) | parents: device_id -> Device |
| Patch\PatchDeviceUpdate | `patch_device_updates` | Scoped (inherits parent) | parents: device_id -> Device, patch_update_id -> PatchUpdate |
| Patch\PatchRunDevice | `patch_run_devices` | Scoped (inherits parent) | parents: device_id -> Device, run_id -> PatchRun |
| PolicyRule | `policy_rules` | Scoped (inherits parent) | parents: policy_version_id -> PolicyVersion |
| PolicyVersion | `policy_versions` | Scoped (inherits parent) | parents: policy_id -> Policy |
| ProtectionCommand | `protection_commands` | Scoped (inherits parent) | parents: device_id -> Device |
| ProtectionEvent | `protection_events` | Scoped (inherits parent) | parents: device_id -> Device |
| ProtectionRecoveryOperation | `protection_recovery_operations` | Scoped (inherits parent) | parents: device_id -> Device |
| Remote\RemoteDeviceLink | `remote_device_links` | Scoped (inherits parent) | parents: device_id -> Device |
| Remote\RemoteSession | `remote_sessions` | Scoped (inherits parent) | parents: device_id -> Device |
| ThreatFinding | `threat_findings` | Scoped (inherits parent) | parents: device_id -> Device |

Tables without a model: pivots (`role_user`, `permission_role`, `device_group_memberships`, `policy_assignments`, `ticket_kb_articles`,
`agent_policy_revisions`, `ai_event_streams`) are scoped through their parents (both sides are tenant-scoped; attaching across tenants fails
at the scoped parent lookup). `compliance_checks`, `install_profiles`, `anomaly_findings`, `event_embeddings`, `feedback_outcomes`,
`incident_labels`, `knowledge_artifacts`, `learning_signals` already carry `tenant_id` and are accessed through scoped services / query builder
(no Eloquent model: not covered by the global scope - residual risk, see below). Framework tables (`cache`, `sessions`, `migrations`, queue,
`password_reset_tokens`) are infrastructure.

## Schema and migrations

* `2026_12_07_100000_add_tenant_id_to_business_tables` - adds `tenant_id` (indexed) to the 22 child tables that lacked it and to
  `personal_access_tokens`; backfills: existing NULL rows of business tables get the default tenant (the standalone install's only
  organisation; otherwise the oldest tenant; created as `default` when none exists), children inherit their parent's tenant via a
  correlated sub-select (portable), orphans get the default tenant. A bulk update that violates a unique index including `tenant_id` falls
  back to row-by-row; conflicting rows stay NULL (invisible) and are logged. Adds `(tenant_id, status|occurred_at|...)` lookup indexes.
  Users, roles, audit log, releases, signing keys and connectors are *not* touched (NULL is legitimate).
  Also replaces `threat_findings` unique `(tenant_id, fingerprint, status)` (it ignored the device and was a no-op only because
  `tenant_id` was NULL; with tenants filled it would have limited a finding to one device per tenant) by a lookup index.
  **Behaviour change for standalone installs:** unique indexes that include `tenant_id` (e.g. `(tenant_id, slug)` on packages/policies/roles)
  were never enforced while `tenant_id` was NULL and are now; pre-existing duplicate slugs keep NULL (invisible) and are reported by the audit command.
* `2026_12_07_100100_enforce_tenant_id_not_null` - MySQL/PostgreSQL only: `ALTER ... NOT NULL` per table when no NULL row is left.
  **SQLite keeps the column nullable** (ALTER COLUMN needs a table rebuild; ~100 tables with indexes): the trait refuses to write a NULL
  tenant, and `TenancyModelInventoryTest` guards the schema. Tables that still hold NULL rows are skipped and logged.
* `2026_12_07_100200_enable_postgres_tenant_rls` - PostgreSQL only: RLS policy `tenant_isolation` on the main business tables:
  row visible/writable when `tenant_id` is NULL, `app.platform = 'on'`, or `tenant_id::text = current_setting('app.tenant_id')`.
  `TenantContext` calls `set_config('app.tenant_id' / 'app.platform', ..., false)` whenever the context changes (per request and per job).
  Defence in depth only: it binds a **non-owner** application role (`ENABLE`, not `FORCE`, so migrations as owner keep working); it is not
  meaningful for standalone installs. No effect on SQLite/MySQL.
* `php artisan dms:tenancy:audit [--fix]` - lists rows without `tenant_id` per scoped table (`--fix` assigns them to the default tenant).

## Upgrading an existing install

1. Back up the database. `php artisan migrate` (the backfill is idempotent and can be re-run; large tables such as `device_behavior_logs`
   take a while on the sub-select).
2. `php artisan dms:tenancy:audit` - must report "clean". Fix leftovers with `--fix` (or by hand when you run several tenants and the
   oldest tenant is not the right owner of orphaned rows), then migrate again to apply `NOT NULL` (MySQL/PostgreSQL).
3. Standalone: nothing else. The default organisation is created/reused automatically and your existing platform admin keeps working.
4. Multi-tenant (`DMS_STANDALONE_MODE=false`): platform admins must now pick an organisation (or the audited all-organisations mode) before
   tenant pages work; existing API tokens of platform users keep NULL; tokens of tenant users are bound to their tenant. Cron/queue need no
   change. Optional Postgres RLS: connect the app as a non-owner role.
5. Switching a standalone install to multi-tenant later: run `dms:tenancy:audit` first; NULL identity rows (users/roles) stop being
   visible to tenants (they become platform identities).

## Tests

`tests/Feature/Tenancy/*`: model inventory (CI guard), fail-closed behaviour for every scoped model, generic cross-tenant row isolation for
every scoped table (read/find/delete), cross-tenant write/attachment refusal, queue/command/`eachTenant` context handling, HTTP isolation
for API-token (devices, policies, jobs, audit), device endpoints, token binding, platform-admin switch audited. The pre-existing
tenant-isolation suites (protection, jobs, settings, agent delivery, SaaS admin, signup, multi-tenant scope) previously only ran with
`DMS_STANDALONE_MODE=false`; they now force multi-tenant mode (`Tests\Support\ForcesMultiTenantMode`) and run in every `artisan test`.

## Residual risks

* `withoutGlobalScope('tenant')` is still used ~90 times for legitimate cross-tenant lookups (device by id before context, OIDC, outbox, ...).
  Each is a review item; none is generated by the trait. A follow-up should replace them by `Tenancy::runAsPlatform` blocks.
* Raw `DB::table(...)` access (dashboards, `compliance_checks`, ...) bypasses the global scope; RLS (Postgres) is the safety net there.
* SQLite stays nullable (application-level guard only); raw inserts without `tenant_id` are possible there.
* Device requests in `compat` unsigned mode derive the tenant from the claimed device id (as authentication already does); `required` mode
  proves it with the signature.
* `ControlPlaneSetting` is key-prefix scoped rather than trait scoped.
* Not exercised end-to-end by HTTP tests for every module (assets/helpdesk, remote, classroom, network, lockdown, patch, identity directory,
  integrations): they are covered by the generic per-table isolation test and the global-scope guarantee, plus the existing module suites.

