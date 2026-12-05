# DMS Freeze - Implementation Status

Branch `feature/dms-freeze-foundation`, base commit `8d2a571`. Baseline audit date 2026-11-27. Integration status written 2026-11-28.

This file records (1) what the DMS code base could and could not do before DMS Freeze work started, and
(2) at integration, what DMS Freeze actually delivers. Every statement below was checked by reading code or by
running the existing tests; anything not checked is marked "not verified". Test results (with counts, dates and the
machine used) are in [`TEST_RESULTS.md`](TEST_RESULTS.md). The baseline section keeps the numbers measured before the
DMS Freeze work; the integration sections do not repeat any test count.

## Current state (2026-12-01)

Added after the original integration write-up; the sections below describe the foundation-branch state and are partly stale.

- **Kernel driver:** research only, on branch `feature/dms-freeze-kernel-driver`. Not a production path (no signing certificate; cannot load with Secure Boot).
- **DMS Native Protection (`vhdx`, certificate-free):** the production candidate, **experimental**. Lab-verified in one VM (Windows 11 Pro) with Secure Boot ON and Memory Integrity running in a thaw session; see [native-protection/PRODUCTION_READINESS_REPORT.md](native-protection/PRODUCTION_READINESS_REPORT.md). **Physical hardware not tested.** Nothing here is production-ready.
- **UWF:** optional, Enterprise/Education/IoT Enterprise only.
- **Legacy `uwf` result rewriting (baseline item 1) is removed.** `DeviceCheckinController` no longer converts failed or non-compliant `uwf` rule results to compliant; the true status is stored with the reason "not supported on this Windows edition" where the agent reported an unsupported edition. Covered by `backend/tests/Feature/Api/UwfResultHonestyTest.php`.
- **Removed as non-functional:** Engine/Rule Tuning page (hardcoded proposals; `/admin/intelligence/tuning` redirects), `meshcentral_device_id` form field, empty `RemoteConnect`, `deepfreeze` and `Dms.Agent.UiController` leftovers, agent placeholder classes.
- **AI labels:** Assistant and autonomous advisor show "Rule-based mode (no AI model configured)" unless an OpenAI key or HTTP advisor is configured. Scores are fixed-weight rules, not trained models.
- **Deferred (file locked by security remediation):** dashboard behavior-anomaly/remediation widgets and the "Start backend server" button in `AdminConsoleController`.

## Baseline capability matrix (pre-DMS Freeze audit)

### Method

- Code read with `Grep`/`Read` in `backend/` (Laravel 11) and `agent/` (.NET, target `net8.0-windows`) at the base commit.
  Other agents were editing `backend/` in the same working tree while this audit ran. Findings describe code that
  existed before the DMS Freeze work.
- No state-changing system command was run. Nothing was installed, enabled or modified on the host.
- Tests: the 33 tracked backend test files were executed one file at a time against the in-memory SQLite
  configuration of `phpunit.xml` on 2026-11-27 (see section 17). The agent suite (21 tests, all passing) is the
  owner-supplied baseline and was not re-run.

### Classification used

| Class | Meaning |
|---|---|
| Implemented and tested | Code exists and an automated test that **passed** asserts its behaviour. |
| Implemented but untested | Code exists. No passing automated test asserts the behaviour, or the tests only exercise dry-run or validation paths. |
| Partially implemented | Part of the function exists. The missing or defective part is named. |
| Missing | No implementation (empty class, unused column or no route). |
| Requires architectural improvement | Works as coded, but its structure breaks a DMS Freeze product rule or blocks safe extension. Written as a flag after the primary class. |

Path shorthand in the evidence columns: `Handlers.cs` = `agent/src/Dms.Agent.Core/Jobs/Handlers/Handlers.cs`;
`ApiClient.cs` = `agent/src/Dms.Agent.Core/Transport/ApiClient.cs`; backend paths are relative to `backend/`.

### Summary

| # | Area | Overall | Headline |
|---|---|---|---|
| 1 | Backend architecture and API routes | Implemented and tested; architectural flag | Device protocol and intelligence API pass tests. A single 10,372-line `AdminConsoleController` carries most admin behaviour. |
| 2 | Database schema and migrations | Implemented and tested; partially | 20 migrations. `device_groups.dynamic_rule`, `policy_assignments.schedule_window` and `jobs.not_before/expires_at` exist but nothing uses them. |
| 3 | Windows agent architecture | Partially implemented; architectural flag | Real logic is in one 5,822-line file. Eleven classes are empty placeholders and `PolicyEngine` is dead code. |
| 4 | Background services | Partially implemented | One polling loop plus a watchdog task. No scheduler, no maintenance windows, no local schedule store. |
| 5 | UWF implementation | Partially implemented (defective) | Reports "compliant" for unsupported editions, queued reboots and cooldowns; probe failures collapse to false; no overlay consumption. |
| 6 | Startup restoration | Implemented but untested (real paths); architectural flag | User-mode manifest applied by the agent at start. It is not block-level protection and the manifest is not signed. |
| 7 | Enrollment and registration | Implemented and tested; partially | Single-use token and Ed25519 request signing work. mTLS is not implemented. |
| 8 | Groups and policy management | Partially implemented | Static groups and versioned policies work. Dynamic groups, staged rollout and scheduling do not exist. |
| 9 | Software deployment | Implemented but untested | Handlers exist for winget, MSI, EXE, archive, custom. Package signature is stored but never verified. |
| 10 | Remote job execution | Implemented and tested; architectural flag | Signed envelopes with TTL and replay checks. `run_command` is on by default and its allowlist is off by default. |
| 11 | Security hardening | Partially implemented | ACL hardening of selected files, watchdog, binary integrity manifest. Several secrets stay in plaintext files. |
| 12 | Authentication, RBAC, MFA | Implemented and tested; partially | RBAC, TOTP and lockout exist. MFA is not applied to the API token login. |
| 13 | Audit logging | Partially implemented | Append-only triggers and a hash chain are written. Nothing verifies the chain. |
| 14 | AI assistant and remediation | Implemented and tested; partially | Approval workflow, guardrails and fixed-weight risk scoring exist. No ML. |
| 15 | Agent release and update | Implemented but untested | Server-side build, signed download URLs, `update_agent`. Hash check is optional and there is no code-signing check. |
| 16 | Frontend design system | Partially implemented | Tailwind with brand variables and one layout component. No reusable component set. |
| 17 | Automated tests | Partially implemented | Backend 52 passed / 33 failed / 18 skipped. CI runs only the backend. |

---

### 1. Backend architecture and API routes

| Function | Class | Evidence and notes |
|---|---|---|
| Device protocol endpoints: `enroll`, `heartbeat`, `checkin`, `job-ack`, `job-result`, `keyset`, `behavior-log`, `policies`, package `download-meta` | Implemented and tested | `routes/api.php`. Passing: `EnrollmentTest` (1), `CheckinTest` (2), `KeysetTest` (1), `WorkflowTest::test_end_to_end_enroll_checkin_and_job_result_flow`, `BaselineDriftRemediationTest` (1). |
| `POST /api/v1/device/compliance-report` | Implemented but untested | `DeviceCheckinController::complianceReport` (line 500). No test references the route and the agent never calls it (section 3). |
| Admin REST API: health, assistant, remediation, autonomous response | Implemented and tested | `EndpointIntelligenceTest` (16) and `AutonomousResponseApiTest` (6) pass. |
| Admin REST API: devices, enrollment tokens, jobs, login | Implemented and tested | `RbacTest` (2), `WorkflowTest` (2). |
| Admin REST API: groups, packages, policies, audit-logs, risk, incidents, approvals | Implemented but untested | Routes exist in `routes/api.php`; no passing test references `/admin/groups`, `/admin/packages`, `/admin/policies`, `/admin/audit-logs`, `/admin/risk`, `/admin/incidents` or `/admin/approvals`. |
| Admin web console (Blade) | Implemented but untested; architectural flag | `routes/web.php` (233 lines) maps to `Web/AdminConsoleController.php` (10,372 lines) plus three smaller controllers. Page-render tests for dashboard pass (2); 8 of 8 intelligence page tests, 2 kill-switch tests and 4 kiosk-bundle tests fail with HTTP 403. |
| Standalone vs multi-tenant mode | Implemented but untested | `config/dms.php` (`DMS_STANDALONE_MODE`, default true). `BelongsToTenant` global scope and `ResolveTenantContext` are active only when it is false. All 18 tenant tests skip in standalone mode. "Standalone" here means a single-tenant DMS server; it is unrelated to DMS Freeze standalone operation (engine without a DMS server). |
| Remote support / RDP | Missing (removed) | Commit `e59f827` removed the routes and tests. `backend/app/Domain/RemoteConnect/` is an empty directory, and the field `devices.meshcentral_device_id` is still editable in the devices page and API and searchable although no remote feature uses it. |
| Server-side normalisation of UWF job results | Requires architectural improvement | `DeviceCheckinController::normalizeApplyPolicyUwfCompatibilityResult` (lines 645-741) rewrites `failed`/`non_compliant` results to `success`/`compliant` by matching message substrings ("requires enterprise/education/iot enterprise", "pending reboot", "reboot queued", "reboot cooldown active"). It touches only rules of type `uwf`, so it does not apply to the new `workstation_protection` rule type, but it makes the legacy rule's compliance data unreliable. |
| Device record auto-creation | Implemented but untested | `recoverDeletedDeviceRecord` (line 1282) recreates a device from a check-in only when setting `devices.allow_orphan_auto_claim` is true (default false). |

### 2. Database schema and migrations

| Function | Class | Evidence and notes |
|---|---|---|
| Core schema: tenants, users, roles, permissions, devices, device_identities, key_materials, device_groups, packages, package_versions, package_files, policies, policy_versions, policy_rules, policy_assignments, jobs, job_runs, job_events, compliance_checks, compliance_results, audit_logs, enrollment_tokens | Implemented and tested | `database/migrations/2026_02_19_154500_create_dms_domain_tables.php`; exercised by every feature test through `RefreshDatabase`. |
| Further migrations (agent releases, control-plane settings, MFA columns, notes, behaviour/AI/baseline/endpoint-intelligence/autonomous tables) | Implemented and tested | 20 migrations in total at the base commit. |
| `audit_logs` append-only triggers (SQLite, PostgreSQL, MySQL) | Implemented but untested | `2026_02_19_154501_make_audit_logs_append_only.php`. No test attempts an update or delete. |
| `device_groups.dynamic_rule` | Missing | Column and model cast only (`app/Models/DeviceGroup.php:24`). No code reads it, so dynamic membership does not exist. |
| `policy_assignments.rollout_strategy`, `schedule_window` | Missing | Only the constant `'immediate'` is ever written (`AdminConsoleController::createPolicyAssignment`). `schedule_window` is never read. |
| `jobs.not_before`, `jobs.expires_at` | Missing | Model cast only (`app/Models/DmsJob.php:26`). The check-in dispatch query does not filter on them. Delayed dispatch works only through `job_runs.next_retry_at`. |
| Device protection state, protection commands, maintenance, recovery tables | Missing (baseline) | Added by the DMS Freeze backend work (migrations dated `2026_11_27_1000xx`); see the integration section. |

### 3. Windows agent architecture

| Function | Class | Evidence and notes |
|---|---|---|
| Windows service host, DI wiring, `--diagnostics` self-check | Implemented but untested | `Dms.Agent.Service/Program.cs`, `Runtime/AgentSelfDiagnostics.cs`. |
| Bootstrap configuration (API URL, token, check-in interval) | Implemented and tested | `AgentBootstrapConfiguration.cs`; `ApiClientBootstrapConfigurationTests` (4). Default API URL is `http://localhost/api/v1/`. |
| Job handlers (16 types) | Implemented but untested; architectural flag | `Handlers.cs` is 5,822 lines. Handler registration: `Jobs/JobProcessor.cs:29-47`. |
| `PolicyEngine.ApplyAsync` | Missing (dead code) | `Policies/PolicyEngine.cs` always returns `{ status = "success", applied = true }`. Nothing calls it; real rule execution is `PolicyApplyHandler` inside `Handlers.cs`. |
| `FirewallRuleExecutor`, `RegistryRuleExecutor`, `LocalGroupRuleExecutor`, `WindowsUpdateRuleExecutor`, `BitLockerRuleExecutor`, `ScheduledTaskRuleExecutor`, `NonceStore`, `SignatureValidator`, `EnrollmentClient`, `DeviceIdentityStore`, `MtlsHttpClientFactory` | Missing | Empty classes (`Policies/Rules/Executors.cs`, `Security/Placeholders.cs`, `Enrollment/EnrollmentPlaceholders.cs`, `Transport/MtlsHttpClientFactory.cs`). |
| `ComplianceCollector` | Missing | Returns only a timestamp (`Compliance/ComplianceCollector.cs`). The agent never posts to `/device/compliance-report`; compliance rows exist only as a by-product of `apply_policy` job results. |
| `ProcessRunner.RunAsync` | Requires architectural improvement | `Handlers.cs:21-42`. No timeout (only the cancellation token), and standard output is read to the end before standard error, which can deadlock when the child fills the error pipe. |
| Inventory and telemetry collectors | Implemented but untested | `Transport/DeviceInventoryCollector.cs`, `Transport/WindowsExtendedTelemetryCollector.cs`, `Telemetry/BehaviorTelemetryCollector.cs` (Security log events 4624, 4625, 4688, 4663). |
| Agent data on disk | Requires architectural improvement | Everything lives under `C:\ProgramData\DMS` (device id, enrollment token, signing key, check-in interval, telemetry bookmark and spool, restore manifests, UWF reboot guard, package staging). A write filter on `C:` reverts all of it at every restart unless excluded; see finding F-05. |

### 4. Background services

| Function | Class | Evidence and notes |
|---|---|---|
| Agent main loop: tamper hardening, startup restore, optional remediation, check-in (3 attempts), job processing, telemetry flush | Implemented but untested | `Dms.Agent.Service/Worker.cs`. Single hosted service; jobs run sequentially inside the check-in cycle, so one long job delays the next check-in. Interval is server-driven (default 60 s, clamped to 1-300 s). |
| Agent watchdog | Implemented but untested | Scheduled task `DMSAgent-Watchdog` every 2 minutes as SYSTEM, started by `AgentTamperProtection.EnsureWatchdogTaskAsync`. |
| Agent-local autonomous remediation | Implemented but untested | `Runtime/AutonomousRemediationLoop.cs`. Off unless `DMS_AUTONOMOUS_REMEDIATION=true`; reads rules from a local JSON file. Separate from the server-side autonomous response. |
| Per-check-in UWF probe | Requires architectural improvement | `CollectRuntimeDiagnostics` (`ApiClient.cs:754`, called at lines 68, 90 and 226) runs `ReadUwfDiagnostics` (807-970) on every check-in: `dism.exe /Get-FeatureInfo` always, and when `uwfmgr.exe` exists four to five `uwfmgr.exe` processes (timeouts 12 s, 8 s, 8 s, 25 s, plus 12 s on the fallback). |
| Backend queue worker and scheduler | Implemented but untested | `deploy/supervisor/dms-queue.conf` (`queue:work redis`) and `dms-scheduler.conf` (`schedule:work`). The only scheduled command is `dms:approvals:sweep` every five minutes (`routes/console.php`). |
| Job scheduling, maintenance windows, blackout periods, recurring tasks | Missing | No scheduler model exists. Staggered dispatch is a side effect of `job_runs.next_retry_at` (`pushAgentUpdate`). |
| Server-pushed commands | Missing | The agent polls; there is no push channel, so command latency is up to one check-in interval. |

### 5. UWF implementation

DMS reaches the Windows Unified Write Filter through the policy rule type `uwf`. All logic is in `Handlers.cs`
(`ApplyUwfAsync`, line 2602, through `GetUwfFeatureStateAsync`, line 3650) and in a second copy of the probe inside
`ApiClient.cs`.

| Function | Class | Evidence and notes |
|---|---|---|
| Enable feature (`dism /Enable-Feature /FeatureName:Client-UnifiedWriteFilter`), `filter enable`, `volume protect`, overlay settings, exclusions | Implemented but untested | `ApplyUwfAsync` (`Handlers.cs:2602-2990`). The only tests (`UwfPolicyRuleTests`, 2) use `dry_run` and return before any system call. |
| Reboot-loop guard (max attempts, cooldown) | Implemented but untested | `TryQueueUwfRebootAsync` (3000-3069). State is stored in `C:\ProgramData\DMS\Uwf\reboot-guard-*.json` (`Handlers.cs:3463-3478`), which a write filter on `C:` reverts at each restart. |
| Defect U-1: unsupported edition reports compliant | Partially implemented | `Handlers.cs:2692-2704` returns `(true, "uwf skipped: ...")` unless `fail_on_unsupported_edition` is set. A device that cannot be protected is reported compliant. |
| Defect U-2: reboot queued and cooldown reported compliant | Partially implemented | `TryQueueUwfRebootAsync` returns `(true, "...reboot queued...")` (line 3068). Callers convert "cooldown active" to compliant (lines 2908, 2959, 2982). The state is not confirmed. |
| Defect U-3: probe failure collapses to false | Partially implemented | `ReadUwfStateAsync` (3480-3555): `filterCurrent = parsed ?? UwfOutputContainsAny(...)`, which is `false` when nothing matches. `ParseUwfSessionState` defaults the same way. Exit codes are zeroed when either probe command succeeds. |
| Defect U-4: first boolean-like word wins | Partially implemented | `ParseUwfAnyBooleanToken` (3633-3648) takes the first of `on/off/enabled/disabled/true/false/protected/unprotected` anywhere in the output, including error text. |
| Defect U-5: edition detection by substring | Partially implemented | `IsLikelyUwfSupportedEdition` (3396-3407) accepts any name containing "enterprise", "education" or "iot", so "Pro Education" and IoT Core pass. Microsoft documents Enterprise, Education and IoT Enterprise only. |
| Defect U-6: undocumented `uwfmgr` sub-commands | Partially implemented | The probe calls `filter get-config`, `filter get-current-session` and `filter get-next-session` (`Handlers.cs:3483-3497`, `ApiClient.cs:845-856`). Microsoft's `uwfmgr.exe` reference lists no such sub-commands (`Filter` has Enable, Disable, Reset-Settings, Shutdown, Restart). Not verified on a UWF host. Output is also parsed with English labels, so a localised Windows would fail to parse. |
| Defect U-7: no overlay consumption, servicing mode or commit | Missing | `Overlay Get-Consumption`, `Get-AvailableSpace`, UWF servicing and the `uwfvol` events are not read. Overlay exhaustion is invisible to DMS. |
| Defect U-8: second probe reports `uwf_supported = IsWindows` | Partially implemented | `ApiClient.cs:811` and `BuildUwfStatus` (1034-1050). The server stores this under `devices.tags.uwf_status`. A Windows 10 Pro device is reported as UWF "supported". |
| Defect U-9: privilege escalation through a scheduled task | Requires architectural improvement | On "access denied" the handler re-runs `uwfmgr` as SYSTEM through a scheduled task (`RunUwfCommandAsync`, 3134-3163). The product rules forbid that kind of workaround. |
| Reboot command taken from policy | Requires architectural improvement | `reboot_command` from the rule config is executed through `cmd.exe /c` (`Handlers.cs:3050-3060`). Signed, but it is arbitrary command execution inside a policy rule. |

### 5a. `reboot_restore_mode`

| Function | Class | Evidence and notes |
|---|---|---|
| Rule `reboot_restore_mode` (cleanup paths, steps, restore steps, profiles `lab_fast`, `deepfreeze_fast`, `school_fast`) | Implemented and tested; architectural flag | `ApplyRebootRestoreModeAsync`, `BuildProfileRestoreManifest` (`Handlers.cs:3660-3900`). `RebootRestoreModePolicyRuleTests` (1) enables and disables the manifest. It writes a JSON manifest under `C:\ProgramData\DMS\Restore`. It is a user-mode clean-up script, **not** block-level protection: it cannot undo registry, service, driver or file changes outside the paths it names. |
| Profile name `deepfreeze_fast` | Requires architectural improvement | The name contains a competitor's trademark. It is validated in `Handlers.cs:3791` and `AdminConsoleController.php` (lines 4504, 9060-9061, 9148). Recommendation: introduce a neutral name (for example `lab_restore_fast`), keep `deepfreeze_fast` as a documented, deprecated alias so existing policies keep working, and never show it in the UI. |
| Profile script deletes user folders | Implemented but untested | The generated PowerShell removes the contents of `Downloads`, `AppData\Local\Temp` and optionally `Desktop`, `Documents` of every profile except a short exclusion list. Intentional, but destructive. |

### 5b. Snapshots

| Function | Class | Evidence and notes |
|---|---|---|
| `create_snapshot` / `restore_snapshot` with providers `windows_restore_point` (restore point and optional VSS) and `external_hook` | Implemented but untested | `Handlers.cs:5050`, `5366`. `SnapshotHandlersTests` (4) cover dry-run and parameter validation only. These are Windows restore points or an external call, not a block-level snapshot of the volume. |

### 6. Startup restoration

| Function | Class | Evidence and notes |
|---|---|---|
| Apply pending and persistent manifests at agent start | Implemented and tested; architectural flag | `Runtime/StartupRestoreApplier.cs`; `StartupRestoreApplierTests` (2) apply a manifest and archive it. Steps run `cmd.exe`, `powershell.exe -ExecutionPolicy Bypass`, an arbitrary process, or `delete_path`, under the agent's account (LocalSystem). |
| Manifest authenticity | Missing | No signature or hash check on `pending-restore.json` / `persistent-restore.json`. `C:\ProgramData\DMS\Restore` is not among the paths hardened by `AgentTamperProtection` (which hardens only a few files and `Security\`). Whether a standard user can write there depends on inherited ProgramData permissions: not verified on a live system. |
| Timing | Requires architectural improvement | Runs only when the agent service starts, after logon-time activity may already have happened. Any boot-time protection claim would be false. |

### 7. Enrollment and registration

| Function | Class | Evidence and notes |
|---|---|---|
| One-time enrollment token (SHA-256 stored, expiry, single use) | Implemented and tested | `EnrollmentController.php`; `EnrollmentTest` passes. The token is checked, a device is created and the token is marked used by separate statements without a transaction or lock (race window for parallel use). |
| Per-device Ed25519 request-signing identity | Implemented but untested | Agent: `ApiClient.cs:470-550`. Server: `Domain/Common/DeviceRequestAuthService.php`. No test sends `X-DMS-Signature`. |
| Enforcement of signed device requests | Partially implemented | Default `DMS_DEVICE_REQUEST_AUTH_MODE=required_for_signed_devices`: a device without a registered signing key may send unsigned requests ("legacy"), which are only logged. See F-03. The registered key is valid for one year, and each verified request extends it, so only a device that sends no verified request for a year loses it (F-18, fixed 2026-11-28). |
| mTLS client certificates | Missing | The enrollment response returns `certificate_pem: null`; `MtlsHttpClientFactory` is empty; `DMS_ENFORCE_MTLS` defaults to false. |
| Re-enrollment after server-side deletion | Implemented but untested | `ApiClient.CheckinAsync` clears the device id and re-enrolls on HTTP 404 when a token exists. |

### 8. Groups and policy management

| Function | Class | Evidence and notes |
|---|---|---|
| Static device groups and membership | Implemented but untested | `groups` routes in `routes/web.php`. Only the failing `KioskLockdownBundleTest` and `PolicyAndSoftwareLifecycleTest` touch them. |
| Dynamic groups | Missing | See section 2. |
| Policies, versions, rules, assignments to device or group | Implemented but untested | 13 rule types are validated in `AdminConsoleController::validateRuleConfig` (line 8910) and applied by `PolicyApplyHandler`: `baseline_profile`, `firewall`, `dns`, `network_adapter`, `time`, `registry`, `local_group`, `windows_update`, `bitlocker`, `scheduled_task`, `command`, `uwf`, `reboot_restore_mode`. `PolicyAndSoftwareLifecycleTest` has 15 tests; 14 fail with HTTP 403. An unknown rule type is rejected by the server and reported non-compliant by the agent. |
| Rule type `workstation_protection` | Missing (baseline) | To be added by the DMS Freeze backend and agent work. |
| Staged rollout, schedule windows | Missing | See section 2. |
| Kiosk lockdown bundle | Implemented but untested | `applyGroupKioskLockdown`; `KioskLockdownBundleTest` (4) all fail with HTTP 403. |
| Baseline drift detection and remediation | Implemented and tested | `BaselineDriftRemediationTest` (1) passes. |

### 9. Software deployment

| Function | Class | Evidence and notes |
|---|---|---|
| Package, version and file model; signed download URLs | Implemented but untested | `package_files` stores `sha256`, `signature_type`, `signature_metadata`. Tests of package deployment are in the failing `PolicyAndSoftwareLifecycleTest`. `AgentInstallerBundleTest` (4) covers signed installer routes only. |
| Agent handlers: `install_package`/`uninstall_package` (winget), `install_msi`/`uninstall_msi`, `install_exe`/`uninstall_exe`, `install_archive`/`uninstall_archive`, `install_custom`, `reconcile_software_inventory` | Implemented but untested | `Handlers.cs:190-800`, `4787`. |
| Artifact integrity | Partially implemented | `ProcessRunner.DownloadArtifactAsync` (`Handlers.cs:44-70`) compares SHA-256 only when the payload carries one. The agent never reads `signature_type` or verifies Authenticode. |
| Detection pre-checks and rollback hooks | Implemented but untested | `PolicyApplyHandler.HasDetection/EvaluateDetection`, `JobHandlerSupport.TryRunRollbackAsync`. |

### 10. Remote job execution

| Function | Class | Evidence and notes |
|---|---|---|
| Signed command envelope (`dms.command.v1`, Ed25519, TTL, nonce, sequence) | Implemented but untested | Server: `Services/CommandEnvelopeSigner.php`, `DeviceCheckinController::checkin`. Agent: `Transport/CommandEnvelopeVerifier.cs`. Only the keyset endpoint and the replay set have tests; no test verifies a signature end to end. The verifier tries many canonicalisation variants and, if the named key fails, every known key. |
| Replay protection | Partially implemented | `Security/ReplayProtector.cs` keeps seen ids in memory only. After an agent restart the last sequence is 0, so a captured, still-valid envelope can be replayed until `expires_at` plus a 900-second grace. Sequences are server wall-clock seconds. |
| Signature bypass | Requires architectural improvement | `DMS_SIGNATURE_BYPASS=true` on the endpoint skips signature verification (`CommandEnvelopeVerifier.cs:16-17, 70-74`). The super-admin console also writes `DMS_SIGNATURE_BYPASS` into the server `.env` (`AdminConsoleController::updateSignatureBypass`, line 7591). |
| `run_command` | Implemented but untested; architectural flag | `ScriptHandler` (`Handlers.cs:4802`). Enabled unless `DMS_RUN_COMMAND_ENABLED=false`. The allowlist (`DMS_RUN_COMMAND_ENFORCE_ALLOWLIST`) and local approval (`DMS_RUN_COMMAND_APPROVAL_REQUIRED`) are off by default. The server setting `scripts.auto_allow_run_command_hashes` can add every created script's hash to its own allowlist. |
| Job lifecycle (ack, result, retry with backoff, kill switch, rerun) | Implemented and tested; partially | Retry and E_TRANSIENT handling in `jobResult`. The kill switch tests fail with 403; the check-in kill-switch path has no passing test. |
| `uninstall_agent` | Implemented but untested; architectural flag | `AgentUninstallHandler` (`Handlers.cs:5729`) deletes the service, the install directory **and the whole data directory** `C:\ProgramData\DMS` (finding F-06). Authorisation is a set of payload flags inside the signed payload. |

### 11. Security hardening

| Function | Class | Evidence and notes |
|---|---|---|
| ACL hardening (`icacls /inheritance:r`, SYSTEM and Administrators) | Partially implemented | `AgentTamperProtection.HardenSensitiveAclAsync` covers `enrollment-token.txt`, `device-id.txt`, `device-hmac-secret.txt`, `api-base-url.txt` and `Security\`. It does **not** cover `device-request-signing.sk.b64` (the Ed25519 private key, stored as plaintext base64), `Restore\`, `Uwf\` or `Telemetry\`. |
| Binary integrity manifest and self-heal | Implemented but untested | Hashes of `Dms.Agent.Service.exe/.dll`, `Dms.Agent.Core.dll`; the manifest is created on first run from whatever is on disk and is not signed. |
| Watchdog task | Implemented but untested | See section 4. Runs PowerShell with `-ExecutionPolicy Bypass`. |
| Transport security | Partially implemented | Default HTTPS validation, no certificate pinning, no client certificate. |
| Server signing key storage | Requires architectural improvement | `storage/app/keys/<kid>.sk` as plaintext base64; the directory mode `0700` has no effect on Windows hosts. |
| Seeded administrator | Requires architectural improvement | `RolePermissionSeeder` creates `admin@example.com` with password `admin123` when `DMS_SEED_ADMIN_*` is unset. |
| Code signing of agent artifacts | Missing | No `signtool`/Authenticode step in any build script (`backend/scripts/build-agent.ps1`, `agent/installer`). The build script also downloads `dotnet-install.ps1` without a hash check. |

### 12. Authentication, RBAC, MFA

| Function | Class | Evidence and notes |
|---|---|---|
| Permission middleware and roles (`super-admin` plus slugs) | Implemented and tested | `RequirePermission`, `User::hasPermission`. `RbacTest` (2) pass. 29 permission slugs are seeded at the base commit. |
| Web login: captcha, lockout, TOTP, `auth.require_mfa` policy | Implemented but untested; partially | `AdminAuthController`. `ProfileMfaManagementTest` (3) covers enabling and disabling MFA in the profile with a **mocked** `TotpService`. Login-time captcha, lockout and real TOTP verification have no test. TOTP secrets are encrypted with Laravel `Crypt`. |
| API token login | Implemented and tested; partially | `AuthController::login`, rate limit tested (`WorkflowTest`). It issues a Sanctum token with a password only and never checks `mfa_enabled`. |
| TOTP replay protection | Missing | `TotpService::verifyCode` accepts any code in the +/- 1 step window repeatedly. |
| Per-user and per-tenant isolation | Implemented but untested | Skipped tests in standalone mode (section 1). |

### 13. Audit logging

| Function | Class | Evidence and notes |
|---|---|---|
| Append-only table with hash chain | Partially implemented | `Services/AuditLogger.php` stores `prev_hash` and `row_hash` (SHA-256). The hashed payload includes a timestamp `at` that is not stored, so a row cannot be re-hashed from its columns. |
| Chain verification | Missing | `row_hash`/`prev_hash` are referenced only inside `AuditLogger`. No command, endpoint or test verifies the chain. |
| Chain integrity under concurrency | Requires architectural improvement | The previous hash is read with `latest('id')->first()` without a lock or transaction, so parallel writers can fork the chain. In multi-tenant mode the read goes through the tenant global scope, so the chain is per tenant (or global in platform context), not one chain for the table. |
| Coverage | Implemented but untested | Calls exist across controllers (`auth.login`, `device.enroll`, `job.ack`, `job.result`, settings). The only assertion is in `WorkflowTest`. |
| Audit read API/UI | Implemented but untested | `/api/v1/admin/audit-logs`, `/admin/audit`. |

### 14. AI assistant and remediation

| Function | Class | Evidence and notes |
|---|---|---|
| Assistant (OpenAI chat client, JSON schema validation, fallback mode, evidence) | Implemented and tested | `Domain/Assistant/*`; `OpenAiChatClientTest` (2), `AssistantSchemaValidatorTest` (3) and assistant cases in `EndpointIntelligenceTest` pass. Requires `OPENAI_API_KEY`; data leaves the deployment for the configured provider (`assistant_redact_behavior_details` defaults to true). |
| Remediation plans, approvals, rollback | Implemented and tested | `EndpointIntelligenceTest`, `AutonomousResponseApiTest`. Web approval pages are not covered by passing tests. |
| Guardrails | Partially implemented | `Domain/Remediation/GuardrailService.php`: action allowlist from `ActionCatalog` (27 default actions), a substring deny-list of command text (`remove-item`, `format`, `cipher /w`, `bcdedit`, ...), max targets, rollback-plan requirement. Substring deny-lists are easy to bypass. |
| Autonomous response engine | Implemented and tested | `Domain/Autonomy/*`; 6 API tests and 1 resolver test pass. |
| Risk scoring | Implemented and tested | `Domain/Risk/RiskScoringService.php`: fixed-weight rules over eight metrics, capped contributions, severity thresholds 30/60/80. No machine learning. |
| Health scoring, baselines, behaviour anomaly pipeline | Implemented but untested | `HealthScoringService`, `BuildDeviceIntelligenceJob`, behaviour tables. `HealthScoringService` has no direct test. |

### 15. Agent release and update

| Function | Class | Evidence and notes |
|---|---|---|
| Server-side build of the agent bundle | Implemented but untested | `Services/AgentBuildService.php` runs `scripts/build-agent.ps1` (or `.sh`) as a subprocess of the web application. |
| Release upload, activation, signed download and install-script URLs | Implemented and tested | `AgentInstallerBundleTest` (4), `AgentDeliveryTenantIsolationTest` (skipped in standalone mode). |
| `update_agent` job and push to all, group or device (with stagger) | Implemented but untested | `Handlers.cs:5602`; `AdminConsoleController::pushAgentUpdate`. SHA-256 is verified only if present in the payload. No signature check. The update is applied by a detached PowerShell process; there is no health check and no automatic rollback. |
| Rings, canary, version pinning | Missing | `target_scope` is `all`, `group` or `device` only. |

### 16. Frontend design system

| Function | Class | Evidence and notes |
|---|---|---|
| Layout and navigation | Partially implemented | `resources/views/components/admin-layout.blade.php` (1,719 lines, permission checks computed inline). |
| Design tokens and theming | Partially implemented | Tailwind 3.4 (`tailwind.config.js`), CSS variables `--brand-*` driven by branding settings, a theme selector, `resources/css/app.css` (1,825 lines). A second theme partial exists for the intelligence pages (551 lines). |
| Reusable components | Missing | Only two Blade components exist (`admin-layout`, `theme-select`). Pages repeat Tailwind class strings; `policy-detail.blade.php` is 2,905 lines. |
| Page rendering tests | Implemented but untested; partially | Dashboard (2) passes; intelligence pages (8 of 8) fail with 403. |
| Documentation of the UI | Implemented but untested | `docs/DOCS_MAINTENANCE_POLICY.md` requires `docs/FUNCTIONS_GUIDE.md`, `docs/runbooks/operations.md`, `docs/architecture/architecture.md` and `backend/resources/views/admin/docs.blade.php` to be updated for functional changes. Not updated by the first documentation task (out of its file scope). Updated at integration, 2026-11-28 (see the integration checklist below). |

### 17. Automated tests

Measured on 2026-11-27, one process per file, pre-existing files only.

| Suite | Result | Notes |
|---|---|---|
| Backend (103 tests in 33 files) | **52 passed, 33 failed, 18 skipped** | Matches the owner baseline exactly. |
| Failures | 33 | All reported "Expected response status ... but received 403": `PolicyAndSoftwareLifecycleTest` 14, `EndpointIntelligencePagesTest` 8, `KioskLockdownBundleTest` 4, `KillSwitchToggleTest` 2, `PolicyJobRerunNormalizationTest` 2, `EndDeviceLifecycleE2ETest` 1, `FullServerToAgentWorkflowE2ETest` 1, `EndpointIntelligenceHealthViewTest` 1. The fixtures create users without roles or permissions, so the permission middleware correctly refuses them. The tests are broken, not (necessarily) the features. |
| Skipped | 18 | Tenant tests, skipped when `dms.standalone_mode` is true. |
| Agent (xUnit) | 21 of 21 passed (owner baseline, not re-run) | 17 test methods; one is a theory with five cases (`NormalizeTimeSyncMode` string mapping). Coverage is thin: UWF rule dry-run (2), reboot restore manifest (1), startup restore (2), snapshots dry-run and validation (4), network dry-run (2), time-sync mode mapping (5 cases), replay set (1), bootstrap configuration (4). No test covers envelope verification, `run_command`, software handlers, tamper protection or any real UWF call. |
| CI | `.github/workflows/ci-cd.yml` | Runs only `php artisan test` on `backend/**` changes and deploys on push to `main` when it passes. No .NET build or test, no `freeze/` job, no static analysis. |

### Cross-cutting findings that affect DMS Freeze

| ID | Finding | Consequence for DMS Freeze |
|---|---|---|
| F-01 | Server rewrites UWF results to compliant (section 1). | Protection state must come only from provider read-back in the new report, never from message text. |
| F-02 | `DMS_SIGNATURE_BYPASS` disables verification on the agent. | `protection_*` job types must be verified even when the flag is set, or refused. |
| F-03 | Devices without a signing key may send unsigned requests. | A forged check-in could carry a `recovery_key` or events for another device. Require `required_for_all` for devices with the engine, and accept a recovery key only once per `install_id`. Update at integration: `required_for_all` is still not the default, and the once-per-`install_id` rule was not used. A recovery key that differs from the stored one is accepted only from a signed request (finding S-5 below). Before setting `required_for_all`, see F-18: until its fix that mode would have locked each device out one year after its enrollment. |
| F-04 | Orphan auto-claim exists (default off). | Keep it off. |
| F-05 | Agent state lives on the protected volume. | The `dms_agent_state` preset is mandatory, and it needs an owner-only ACL (see `THREAT_MODEL.md`, exclusions abuse). |
| F-06 | `uninstall_agent` removes `C:\ProgramData\DMS` recursively. | The engine data directory is `C:\ProgramData\DMS\Freeze` (contract section 3). Agent uninstall must skip it or refuse while any volume is protected. |
| F-07 | Artifact hash is optional, no code-signature check. | `protection_engine_install` must require `sha256` and `size_bytes` and, once the artifacts are signed, verify the signature. |
| F-08 | `ProcessRunner` has no timeout. | The engine uses its own timeouts and a WMI-first provider. |
| F-09 | `uwfmgr` sub-commands used by the old probe are undocumented. | UWF provider reads through WMI (`root\standardcimv2\embedded`) and uses `uwfmgr get-config` only as fallback. |
| F-10 | CI covers the backend only. | Add .NET and C jobs for `freeze/` (roadmap phase 1). |
| F-11 | Replay set is memory-only. | Protection commands also carry `command_id` for idempotency (contract section 4), which survives an agent restart. |
| F-12 | `run_command` is on by default. | Maintenance tasks may include `run_command`; the maintenance orchestrator must be audited and approval-gated. |
| F-13 | Audit chain is unverified and can fork. | Protection audit entries inherit this weakness until a verifier exists. |
| F-14 | API login ignores MFA. | Protection mutations through the API are single-factor unless this is fixed. |
| F-15 | Default administrator password. | Installation guides must require changing it. |
| F-16, F-17 | Server signing key and device request-signing key are plaintext files. | Compromise of either allows forged commands or forged device requests. |
| F-18 | A device's request-signing key is registered only at enrollment, with `valid_to` one year later (`EnrollmentController`). `DeviceRequestAuthService::resolveSigningIdentity` ignores a key past its `valid_to`, and nothing renews it or registers a new one short of enrolling again. Found in the recheck of 2026-11-28. The code came with commit `8d2a571` (2026-05-08), so the first keys expire around 2027-05-08. | After that the agent still signs, but the server treats the device as having no key. In the default mode its requests are accepted as legacy (`missing_signing_identity`): F-03 applies to it again, and a replacement recovery key from it is refused (S-5). With `required_for_all` the device is refused and stops reporting. Enrolling again registers a new key but creates a new device record, which strands the engine's recovery key ("Recheck on 2026-11-28" below). This is the shared DMS device authentication, so the recheck first left it unchanged. **Update 2026-11-28: fixed.** A request verified with the key moves its `valid_to` to one year from then, written at most once a month (`DeviceRequestAuthService::renewSigningIdentity`), so a device that keeps reporting keeps its key. A device that sends no verified request for a year still loses it. Its requests are then refused or logged with the reason `signing_key_expired` instead of `missing_signing_identity`, and `php artisan dms:device-keys:renew <device id>` (or `--expired` for every expired, unrevoked key) gives the key another year and writes the audit entry `device.signing_key.renewed`. Tests: `backend/tests/Feature/Api/DeviceRequestSigningTest.php`. |

---

## DMS Freeze implementation status

Written 2026-11-28, at integration, from reading the code and the test files. Results of the test runs (counts, dates and the machine used)
are in [`TEST_RESULTS.md`](TEST_RESULTS.md). This section does not repeat them.

### Reading guide

- **Implemented** means the code exists and automated tests cover it. It does not mean the code has run on a protected Windows machine.
  **Nothing has.** The development host runs Windows 10 Pro, where the Windows Unified Write Filter (UWF) is not available. The project has
  no virtual machine yet and no signing certificate. The Windows Driver Kit (WDK) is used from its NuGet package without being installed.
- **Tested by** names a test project or folder. All of them replace the write filter, registry, process execution, services and clock with
  fakes. A few engine and agent tests touch the real machine in harmless ways (a real in-process named pipe, DPAPI, the process token,
  temporary files, loopback UDP). A small set of engine tests that only **read** the real machine (the UWF read script, registry values,
  sessions, the probe) is skipped unless `DMS_FREEZE_VM_TESTS=1` is set. They were run once on the development host (`TEST_RESULTS.md` section 3.2).
- UWF behaviour is therefore tested against fakes, synthetic CIM and `uwfmgr` samples, and read-only probes. No test enables UWF, protects a
  volume, restarts a machine or removes a change.

### Component summary

| # | Component | State | Tested by | Main gap |
|---|---|---|---|---|
| D1 | Engine service, client SDK, console (`freeze/src`) | Implemented | `freeze/tests/Dms.Freeze.Tests` | Never run against a real UWF; installers never executed; the Phase 6 native part (system volume, disk overlay, persistent spaces, control block; engine 0.3.0) never run on a real machine; `thawed_locked`, `audit_only` and `lock_users` are refused |
| D2 | Storage-engine reference (`freeze/storage-engine`) | Implemented, user mode only | C tests run by `storage-engine/build.cmd` | Not a driver; no real storage stack |
| D3 | Kernel driver (`freeze/driver`) | **Phase 4 pass-through prototype** (protects nothing) | `driver/build.ps1` (compile, driver code analysis, PE and INF checks); `driver/scripts/Test-PassThrough.ps1` for the VM, not run | Never loaded on any machine; no copy-on-write; no release signature |
| D4 | Backend data model and API | Implemented | `backend/tests/Unit/Protection`, `backend/tests/Feature/Protection` | Run on SQLite only; no real engine or agent |
| D5 | Dashboard pages | Implemented | `backend/tests/Feature/Protection/Web` | Looked at in one browser engine only (headless Edge) |
| D6 | AI integration | Implemented (three fixed actions) | `ProtectionAi*Test`, `ProtectionAssistantTest`, `ProtectionRiskSignalsTest`, `ProtectionWebRollbackGuardTest` | No live model run |
| D7 | Agent integration | Implemented | `agent/src/Dms.Agent.Tests/Protection` | Open items 3 to 6 below |
| D8 | Deploy and CI | Implemented | Read, parsed, run with a stubbed `dotnet` | Deploy scripts never run on a host; the new CI job has not run |

### D1. Engine service, client SDK and console

Implemented:

- Windows service `DmsFreeze` (LocalSystem, automatic start) with a local API on the named pipe `\\.\pipe\dms-freeze-v1` (API version 1). The pipe
  ACL allows SYSTEM and Administrators only, remote clients are refused, and the caller's token is checked on every request. Every operation is
  documented in `api/LOCAL_ENGINE_API.md`.
- Modes `frozen`, `thawed`, `thawed_restarts` (1 to 50), `maintenance` (with an engine-owned deadline) and `emergency_recovery` (only through a
  redeemed recovery code). A restart request carries a loop guard and uses the provider's safe restart when the overlay is nearly full.
- The state machine, the effective state (from provider read-back only: unknown stays unknown, never `protected`), two-slot state files with
  a checksum, an append-only event store, idempotency by `command_id`, and the `state_not_durable` check (contract C-2, C-5).
- UWF provider: exact edition allow-list, CIM through Windows PowerShell 5.1 as the primary path and `uwfmgr.exe` as the fallback, feature
  install through DISM, overlay, exclusions with the deny-list and presets (`dms_agent_state`, `domain_trust`, `defender_definitions`),
  `PersistDomainSecretKey`, servicing mode (local API only), file and registry commit, and the report of UWF's first-enable side effects.
- `configure` decides the overlay before it changes anything else (`PlanOverlayAsync`). While the write filter is on in the current session, an overlay type or
  size equal to the next-session value is not sent to the provider, and a different or unreadable one is refused up front with `state_conflict`
  (`details.filter_enabled_in_current_session`, `details.conflicts`). Pushing the same rule again to a protected device therefore succeeds (finding S-7).
- Native provider (written 2026-11-30, engine 0.2.0; `Providers/Native`): a real driver client (`CreateFileW` + `DeviceIoControl` on `\\.\DmsFreezeFlt`, protocol 2, exact struct
  decoding pinned by tests: `DMSFZ_DRIVER_STATUS` 112 bytes, `DMSFZ_VOLUME_STATUS` 464 bytes, `DMSFZ_VOLUME_LIST` 7432 bytes), detection from positive evidence, tri-state state readback
  (current session from the control device, next session from `Parameters\Volumes` plus the device's `UpperFilters`), `ConfigureNextSession` (drive letter to volume instance id through
  `QueryDosDevice` + `CM_DRP_PHYSICAL_DEVICE_OBJECT_NAME`, per-device `UpperFilters` append through `CM_Set_DevNode_Registry_Property`, registry value, readback), refusals (system volume, paging/dump volume,
  disk overlay, exclusions on a protected volume), one shared RAM-overlay budget split evenly, and driver installation from the bundled package with `pnputil`. Exclusions, commits and servicing mode
  are `provider_unavailable` by design; `configure` with provider `native` and empty exclusions works end to end, and the engine's state on the unprotected system volume counts as durable. Release
  `dms-freeze-0.2.0-win-x64.zip` can bundle the test-signed driver (`build-release.ps1 -DriverPackage`). Contract fields added: see `INTEGRATION_CONTRACT.md` section 2 (amended).
  0.2.1 (lab-found): "driver installed" is the SCM + type + binary (not a registry key), engine settings moved to `HKLM\SOFTWARE\DMS\Freeze\NativeProvider`, install-verify-then-attach ordering, dangling `UpperFilters` detection and heal, a thaw that always works,
  uninstall removes filter entries before the package.
  **Everything native is verified only against fakes** (driver client, Device Manager, registry, `pnputil`): no real CfgMgr call, no real driver load and no real control-device call has been made.
- Native provider, Phase 6 (written 2026-11-30, engine 0.3.0; `Providers/Native`; contract `PHASE6_DESIGN.md`): protocol 3 client (`DMSFZ_VOLUME_STATUS` 512 bytes, list 8200, `IOCTL_DMSFZ_SET_NEXT_STATE` 416 byte input, capability flags, protocol 2 still
  accepted for secondary volumes); pure encoders and parsers for CRC32C (the storage engine's vectors), the layout blob and the control block records; `PersistentAreaProvisioner` (hidden `DMSFreeze` folder, `control.bin`, `overlay.bin`, `state.vhdx`, spaces; full valid
  data length, cluster protection, extents, layout published after the first control record, re-verified at every start: `layout_moved`); modes through the control block (`SET_NEXT_STATE`, or `control.bin` when the driver does not run the layout; thawed restarts counted by the driver and adopted by the engine);
  `SystemVolumePreparer` (paging file, hibernation, Fast Startup, System Restore, defragmentation, dump file, boot start, agent dependency) and the readiness gate `system_volume_not_ready` read from the current session; the state space (`StateSpaceManager`: attached by the service before anything
  else, two phase migration of the engine's and the agent's state behind junctions, fail closed with `state_space_unavailable`); persistent spaces and the disk overlay from `configure`; removal of native protection; report additions (`INTEGRATION_CONTRACT.md` section 2, amended); `driver.json` capabilities in `build-release.ps1`;
  installer and uninstaller changes. Every Windows call (`SetFileValidData`, `FSCTL_*`, VirtDisk, Storage cmdlets, `mklink`, `schtasks`, `powercfg`) sits behind an interface with an in-memory fake (`Support/NativePersistenceFakes.cs`, `Support/Phase6Rig.cs`). `freeze/tests/Dms.Freeze.Tests`: 1652 passed, 0 failed, 7 skipped (the VM-only tests);
  new files `Providers/NativeProtocol3Tests.cs`, `PersistentAreaTests.cs`, `SystemVolumeAndStateSpaceTests.cs`, `Engine/EngineSystemVolumeTests.cs`, `EngineControlBlockTests.cs`, `Phase6ContractTests.cs`. **Nothing of this has run on a real machine**; the lab VM tests are listed in `PHASE6_DESIGN.md` section 10.
- Recovery codes (HMAC-SHA256, shared test vector `2687275063`), the local console password (PBKDF2-SHA256, at least 100,000 iterations,
  lockout after five failures for 15 minutes) and the read-only probe the agent uses when the engine is not installed or not running.
- Client SDK `Dms.Freeze.Client` (`FreezeEngineClient`, `ProtectionReportCollector`, typed exceptions).
- Console `dmsfreeze.exe` (`status`, `freeze`, `thaw`, `thaw-restarts`, `freeze-next`, `thaw-next`, `maintenance`, `restart`, `diagnostics`,
  `events`, `recovery`, `password set`, `hello`). Exit codes are in `api/LOCAL_ENGINE_API.md` section 11. The general help says that every command that talks to the
  engine needs an elevated administrator prompt (exit code 5 otherwise) and which commands ask for the console password (finding S-4).
- `installer/install-engine.ps1`, `installer/uninstall-engine.ps1` and `scripts/build-release.ps1`. The release script was run on the
  development host (it builds, tests and packages, and installs nothing). The two installer scripts were written and parse-checked only.

Tested by `freeze/tests/Dms.Freeze.Tests` (folders `Engine`, `Providers`, `Exclusions`, `Persistence`, `Protocol`, `Reporting`, `Security`,
`Service`, `Client`, `Console`). The provider tests run over a fake process runner with **synthetic** CIM and `uwfmgr` output. Some service
and console tests use a real in-process named pipe with the current user allowed by a test hook.

Not done or not verified:

- No UWF call has run on a real machine: feature install, overlay, exclusions, volume protection, filter enable, safe restart, commit. What a
  real UWF returns is unknown. `api/LOCAL_ENGINE_API.md` section 13 lists the points that Microsoft's documents do not settle.
- Not supported in this build: `thawed_locked`, `audit_only`, `lock_users` (all refused with `invalid_request`) and a tray application. Persistent spaces are refused with `provider_unavailable` by UWF and supported by the native provider (unproven). The native provider has no exclusions, commit or servicing mode (a block level RAM overlay cannot offer them). The console has no `configure` command, and it never prints the recovery key,
  so a standalone install cannot export it (`STANDALONE_DEPLOYMENT.md` section 5).
- The service has never been started as a Windows service. The installer scripts have never been executed. The binaries are not code-signed.
- The data-directory ACL code (`WindowsFileSecurity`) has no test: the tests use a null implementation. The pipe ACL is read back from a real pipe
  instance, but the refusal of a non-elevated caller depends on whether the test process is elevated.
- An administrator can stop the service or replace its binaries. The engine protects against accidents and non-administrators only.

### D2. Storage-engine reference

Implemented: a portable C17 block-level copy-on-write core: lazy radix block map, slot allocator, RAM and disk overlay backends, A/B control
block with a fail-safe default of FROZEN, exhaustion handling (writes fail, the baseline is never written), discard, usage thresholds and
events. The engine's base interface has no write callback.

Tested by the C tests in `freeze/storage-engine/tests`, run by `storage-engine/build.cmd` (MSVC, `/std:c17 /W4 /WX`): engine semantics, baseline
invariants, randomised model tests, multithreaded stress, exhaustion, fault injection, torn control-block writes, and an AddressSanitizer build.
The same script runs a `cl /kernel` compile check, an import check, a static scan and an optional `/analyze`. The benchmark is a user-mode
simulation and says so. `STORAGE_ENGINE_DESIGN.md` sections 14 to 16 hold the details.

Not done or not verified: it is not a driver and has never run in a kernel. It was never compiled against WDK headers. Nothing was tested
against a real storage stack, volume mount order, paging I/O, BitLocker, TRIM or write caches. MSVC x64 is the only verified target. The
engine's native provider does not use it yet. It is not part of CI (it needs MSVC).

### D3. Kernel driver

Phase 4 written on 2026-11-30 (`driver/README.md`, `driver/BUILD.md`): `DmsFreezeFlt.sys`, a WDM volume upper filter that attaches to one
secondary volume, sends every request down unchanged with a remove lock, handles start, remove, device-usage notification and power as
Microsoft's filter sample does, never attaches in Safe Mode, fails open, and exposes a control device for SYSTEM and Administrators with one
read-only status IOCTL that says "pass-through only". A primitive driver package installs the service (demand start, `SERVICE_ERROR_NORMAL`).
The decisions it needed are `DRIVER_DESIGN.md` section 14a.

Checked on the development host (`TEST_RESULTS.md`, "Kernel driver"): built with WDK 10.0.26100.6584 from NuGet (nothing installed) and
Visual Studio 2022 with `/W4 /WX`, code analysis with the WDK driver rules clean, PE layout fit for memory integrity, `InfVerif /w` and `/h`
valid, catalog for Windows 10 1809 to Windows 11 24H2, test signature applied. An independent code review found no definite bug. The read-only
helpers of the VM scripts were run on the host, and the host's real volume stack confirmed where a device-level upper filter lands.

Not done: the driver has **not been loaded on any machine**. The VM steps (install, `Test-PassThrough.ps1`, Driver Verifier, removal from a running
system and from Windows RE, the stack on each Windows 11 build) are Phase 4's exit criteria and wait for the development VM. Copy-on-write
(Phase 5), the system volume (Phase 6), a Microsoft release signature (Phase 7, needs the university's EV certificate and Hardware Dev Center
account), CodeQL and HLK are not started.

Lab (0.2.1): the driver loaded on the Win11 VM and the dashboard-to-engine path ran; the dangling-filter bug above was found there and fixed (E: was recovered by hand).

Phase 5 (2026-11-30): the driver protocol is 2 (`DMSFZ_CAP_RAM_OVERLAY`, version string `0.2.0-phase5`): a configured secondary volume is frozen, its writes go into a RAM overlay that is discarded when the
volume stops. The engine side is written (see D1, "Native provider"): `NativeProtectionProvider` drives it end to end (dashboard, backend, agent, engine service, driver) in code and over fakes. **No part
of it has run against a loaded driver.** The VM lab must still verify, at least: that `pnputil /add-driver` + the per-device `UpperFilters` append attach the filter after a restart; that the control
device answers protocol 2 and the instance id the driver reports equals the id the engine wrote (`STORAGE\VOLUME\{...}#...`, case); that the value name format is the one the driver parses; that
a restart discards the overlay; the exhausted-overlay behaviour; a volume that fails to protect (fail open) and `protection_failed`; that the engine's own report of `protected_current` matches an actual
write test; thaw (value removed, restart); removal; and that the 1/4-RAM cap shows as `overlay.max_size_mb` below `next_max_size_mb`. Not covered by Phase 5: the system volume (Phase 6), Safe Mode, a release signature
(the package is test-signed, `driver.json` says `"signing": "test"`), persistent spaces, a disk overlay.

### D4. Backend data model and API

Implemented:

- Migrations `2026_11_27_1000xx` (protection state, events, commands, maintenance schedules, executions and blackouts, engine releases,
  recovery operations) and the five permissions `protection.view`, `.operate`, `.manage`, `.recovery`, `.releases`.
- Services in `backend/app/Services/Protection` and the REST API under `/api/v1/protection` (documented in `api/DMS_PROTECTION_API.md`).
- Report ingestion from check-in, heartbeat and job results (optional `protection` object, `protection_ack` in the answer), display-status
  derivation (contract 1.5), events, and the encrypted recovery key. The first key a device delivers is stored. A different key replaces it only from a
  request signed with the device's registered key (event `recovery_key_rotated`). In an unsigned request it is refused, not acknowledged, and recorded
  (`recovery_key_refused`). An administrator with `protection.recovery` can forget the stored key (`POST /api/v1/protection/devices/{deviceId}/recovery-key/forget`),
  so that the next key is stored as a first key (finding S-5).
- Command lifecycle with idempotency keys, superseding, expiry, bulk targets and staggering; approvals for engine uninstall, emergency recovery
  and every mutating AI action; the maintenance scheduler (`dms:protection:dispatch-maintenance`, recurrence in IANA time zones, blackouts,
  waves, kill switch) and the daily event prune (`dms:protection:prune-events`).
- Engine releases (server-computed SHA-256, signed download link), recovery code responses (bcmath), the local console password hash and its push.
- Strict validation of the `workstation_protection` rule and the server-side exclusion deny-list (it removes trailing dots and spaces from a path segment
  and refuses alternate data streams and names that look like 8.3 short names, finding S-3); a catalog preset for the rule; the generic job
  endpoint refuses protection job types (`protection_job_type_reserved`).
- The generic job pages never re-run a protection job (finding S-1), and the console password hash of a protection job is shown as `[redacted]` on Job Detail
  and in `GET /api/v1/admin/jobs` (finding S-2).
- Handling of `protection_notice` and `state_conflict` results of non-protection jobs (recorded once per run, no retry, no legacy uninstall fallback).
- `lock_users` defaults to false for maintenance (API, schedules, migration column). `engine_install` and `POST /releases/{id}/deploy` accept
  `allow_downgrade`; devices on a newer engine are skipped with `downgrade_not_allowed` unless it is set.

- Native kernel driver (Phase 5), additive and backward compatible (2026-11-30): the report normaliser keeps the per-volume driver fields
  (`instance_id`, `driver_state`, `overlay_max_mb`, `overlay_used_mb`, `overlay_status`, `writes_redirected`, `writes_failed`, `reads_served`,
  `last_error`) and types the `native` provider details (`driver_version`, `protocol_version`, `test_signing`, `control_device`, `attach_failures`,
  ...) inside the existing JSON columns (no migration for reports). `NativeDriverFacts` derives warnings once for pages, API, reports and AI.
  The rule validator enforces the native limits (no `C:`, RAM overlay only, shared budget 16 MiB to 16 GiB per volume, at most 16 volumes, no
  exclusions, presets or persistent spaces). Engine releases read `driver/driver.json` from an uploaded zip (new nullable columns, migration
  `2026_11_30_100000`). A volume that newly reports `protection_failed` records the server event `driver_volume_failed`; the display status is
  untouched (still derived from `effective_state` only). Risk factor `protection_volume_failed` (weight 14, mapped to diagnostics and refresh only),
  per-volume overlay status feeds the existing overlay factors, and the assistant context carries `native_driver` facts. No new mutating AI action.

- Native driver protocol 3 (Phase 6), additive (2026-11-30): the normaliser keeps `is_system`, `overlay_type`, `session_mode`, `next_mode`,
  `thaw_restarts_remaining`, `control_status`, `overlay_encrypted`, `pass_through_mb`, `layout_valid`, the native details `boot_start`,
  `system_volume_readiness`, `state_space`, and `host_volume`/`kind` on persistent spaces. Report-only error codes `layout_moved` and
  `state_space_unavailable` (critical). The rule validator now allows C:, a disk overlay and persistent spaces (8 per volume, 64 MiB to 1 TiB)
  for native; exclusions stay refused. Releases keep `driver.json` `capabilities` (migration `2026_11_30_110000`). `result_summary` keeps
  `restart` and `warnings` (restart-loop guard visible). Risk: `protection_layout_moved`, `protection_state_space_unavailable`,
  `protection_system_volume_not_ready`; no new mutating AI action. Decision: the server cannot see capabilities at validation time, so it
  accepts what the engine may refuse and the review step warns with device counts (`NativeTargetAdvisor`).

Multi-provider and DMS Native Protection (`vhdx`, experimental; owner redirect to a certificate-free engine, 2026-11-30): one class,
`App\Support\Protection\ProtectionProviders`, now holds the provider ids, display names ("Microsoft UWF (optional)", "DMS Kernel Protection (research)",
"DMS Native Protection (experimental)", "DMS Recovery (experimental)"), stability and the rule fields each provider supports; the rule validator,
`UiOperations`, the device filter and the pages read from it. `vhdx` rules are validated (C: only, `baseline.keep_versions` 1-5, `host_space`, safe
`persistent_folders`; overlay, exclusions and persistent spaces refused), the report `boot` object is normalised and stored in a new nullable JSON column
(`2026_11_30_120000_add_boot_to_device_protection_states`, plain `json()->nullable()`, guarded by `hasColumn`), and the five report-only error codes
(`host_volume_low_space`, `boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active`) have hints, risk
findings and a diagnostic-first assistant path. Decisions: display status is unchanged (Protected only when `effective_state` is `protected`; a critical
error still makes `error`); `recovery` is in the catalog and the filters but cannot be selected in a rule (`provider_not_available`) until it exists;
`native` keeps its wire id and its existing behaviour, only its display name changed; the rule types `uwf` / `workstation_protection` in the policy editor,
`DeviceCheckinController` and `ProtectionJobGuard` are rule types, not provider ids, so they stay (the guard also reserves `bcdedit` and `DMSNative`); the
default policy template "DMS Native Protection: freeze C:" is added next to the kernel one; a report from another active provider that omits `boot`
clears the stored one; host space thresholds default to 20480/10240 MB when the policy sets none. API: section 3.2.3 of `api/DMS_PROTECTION_API.md`.
Tests: `backend/tests/Feature/Protection/Web/VhdxProviderTest.php` (23 tests). Test wording that legitimately changed with the display names: three
assertions in `NativeDriverPagesTest` (provider options and the "freeze D:" template) and the report-only error code list in
`ProtectionNoticesAndRefusalsTest`.

**DMS Native Protection install from the dashboard (2026-11-30, experimental).** Actions `native_preflight`, `native_install`, `native_uninstall`,
`native_boot_once` in `ProtectionActionCatalog` / `ProtectionCommandValidator` / `ProtectionCommandService` with their jobs (`protection_native_*`,
`DMS_PROTECTION_API.md` section 4.4): permissions `operate` / `manage`, install and uninstall always approved by a second person (the requester can never
approve, whatever the distinct-approver setting says), server refusals `preflight_missing|failed|stale`, `native_layout_present`,
`native_layout_missing`, `native_install_in_progress` (also re-checked when the job is built after the approval), `wave_size` / `wave_gap_minutes`
staged delivery, typed storage of the pre-flight result and of install progress (`native_install_progress` events and running results) read by
`NativeInstallFacts`, `GET /devices/{id}` `native`, AI reserved list extended. No migration. Tested by `NativeInstallTest`. Not verified: no engine or agent
answers these jobs yet (they are implemented in parallel in `freeze/` and `agent/`), so the payloads, the result shapes and the progress events were exercised
with simulated device calls only; nothing was run on a real PC.

Not verified for the new provider: no real `vhdx` engine report exists yet (the `boot` object follows the draft contract and is built in tests), the new
migration ran on SQLite only (not MySQL), and the fleet counters read each device's last report.

Tested by `backend/tests/Unit/Protection` and `backend/tests/Feature/Protection` (the `Web` subfolder is D5), with fixtures in
`backend/tests/Support`. They run on in-memory SQLite. The tenant-isolation tests skip in standalone mode (the default) and run with
`DMS_STANDALONE_MODE=false`.

Not done or not verified:

- The Phase 5 release-driver migration (`2026_11_30_100000`, four nullable columns) ran on SQLite only. The server does not check the driver's own
  limits that only a device can see: the quarter-of-RAM cap on the overlay and paging or crash-dump files on a volume (the engine refuses those with
  `invalid_request`). The real engine and driver were not run against this server: every native report in the tests is built from the field list.
- The new migrations ran on SQLite only, not on MySQL (the Docker stack) or PostgreSQL.
- No real engine, agent or device: the payloads and reports in the tests are built from the contract. No load test (T-21).
- Signed device requests are not enforced for a device without a registered signing key (`DMS_DEVICE_REQUEST_AUTH_MODE=required_for_signed_devices`,
  finding F-03), and a registered key expires when its device sends no verified request for a year (F-18). Such a device can still report state and deliver a first recovery key without proof. The only protection test that sends a signed request is the
  recovery key replacement (its unsigned counterpart is refused). A refused key needs an administrator to forget the stored key (finding S-5).
- The server-side exclusion check cannot resolve an 8.3 short name or see a junction: it refuses names that look like short names and leaves junctions to the
  engine (finding S-3). The engine is the enforcement point.
- Findings S-1 to S-7 were fixed at integration (the section "Findings recorded during the documentation pass" below). Automated tests cover the fixes; none of
  them was checked on a device, and S-1, S-2 and S-6 were seen in a browser (`TEST_RESULTS.md` section 5.5).

### D5. Dashboard pages

**DMS Native Protection install (2026-11-30, experimental).** Device Detail has a "DMS Native Protection" section: for a PC without a layout, "Check this PC" (runs the
pre-flight), a results table (pass / warn / fail with plain-language details and the estimate), "Install (convert this PC)" and "Install from image" enabled only after
a passing, fresh check; a confirmation screen (what happens, original Windows kept as the recovery system, BitLocker off, expected time and disk space, restart, written
confirmations, image link / SHA-256 / index, fixed disk, restart timing, staged waves for several PCs); the pending approval; a live progress bar and the outcome (the
page polls `GET /admin/protection/devices/{id}/native` every 5 seconds while a check or install is active). For a protected PC: "Recovery boot (once)" and "Uninstall DMS
Native Protection" (reason + approval). The DMS Native Protection group in the action picker gives the bulk check and the staged install on Protected Devices and
Group pages. Every screen carries the experimental notice ("test on a spare lab PC with a full disk backup first"). Tested by `NativeInstallPagesTest`; not looked at in a
browser, not run against a real device.

Implemented: twelve pages under `/admin/protection` (Overview, Protected Devices, Groups, Policies, Volume Management, Persistent Storage,
Maintenance Schedules, Protection Events, Recovery Management, Engine & Driver Releases, Reports & Analytics, Protection Settings), a review
step with the exact device count before disruptive actions, a Workstation Protection card on Device Detail, a "discarded at restart" warning
on Job Detail, the sidebar entry, and the update log and handbook section in `/admin/docs`. Modes and options the engine refuses are shown
disabled. The engine-install form has the checkbox "Allow a rollback to an older release". Maintenance schedules and "Start maintenance now"
no longer request a user lock. The Jobs page and Job Detail show no "Re-run" button for a protection job, and the server refuses such a re-run (finding S-1).
Job Detail shows the console password hash of a push job as `[redacted]` (finding S-2). The Recovery code panel of the device page shows "Forget stored key" after the server refused a different key
(needs `protection.recovery`, a reason of 5 to 500 characters and a confirmation; finding S-5). The review step, Recovery Management and the recovery response
page say whether the requester may approve their own request, and the purpose is labelled "Emergency recovery (needs approval)" (finding S-6).

Native kernel driver support (Phase 5, 2026-11-30): Policies explains the three providers (Auto, UWF, Native driver) and validates a configuration from a
template; Volume Management has a provider selector (Auto, UWF, Native), the volume field offers the secondary volumes the fleet reports, and choosing Native
disables the disk overlay, shows what the driver cannot do (no `C:`, RAM overlay only with one shared budget, no exclusions, no persistent spaces, effective at the
next restart) and warns when `C:` is typed; the table shows driver state, overlay meter, failed writes and last error per volume and filters by driver state. The
review step of "Change volume protection" has the same provider field, and the server refuses a native request for `C:` or a disk overlay before any command is
created. Device Detail (and the compact card on the device page, and the Protected Devices table) shows the driver version, protocol, test signing, control
device state and attach failures, a per-volume table (driver state, overlay used and maximum with a meter and level, writes redirected and failed, reads served,
last error) and warnings for `protection_failed`, a critical or exhausted overlay, test signing off while the driver is required, an unreachable control device
and a missing driver. Overview and Reports show devices protected through native and through UWF, driver versions in the fleet and devices with a failed volume.
Engine & Driver Releases replaced the "no kernel driver" notice with a "test-signed, lab only" notice and shows, per release, the bundled driver version,
protocol, signing and the `.sys` hash read from `driver/driver.json`, with a "test-signed: lab only" badge. The handbook (`/admin/docs`) has an update-log entry and
the Protection Settings operating notes describe the native provider. A catalog preset "Workstation Protection: Native driver, freeze D:" exists. Job results show
the engine's `details.reason` with a plain-language hint.

Tested by `backend/tests/Feature/Protection/Web` (HTTP-level feature tests: access and permissions, pages, actions and the review flow,
configure, schedules, releases, recovery, settings, hooks, rollback guard; `NativeDriverPagesTest` for the Phase 5 pages, `NativePhase6Test` for Phase 6).

Phase 6 pages (feature-tested, not yet looked at in a browser): Device Detail native card (per-volume session/next mode, thaw restarts, overlay
type and encryption, control status, pass-through, system badge, readiness checklist with restart-required note, state space, persistent
spaces), Volume Management and review steps (C: and disk overlay for native, device-count warnings), Persistent Storage (native spaces, thawed-only
notice), Policies (native starter template "freeze C: + D: with disk overlay and a persistent space", provider guide presenting the native
driver), Overview/Reports (system-protected, not-ready, layout-moved, state-space-unavailable counts), Releases (driver capabilities),
Settings and the docs update log. An amber "Restart not scheduled" notice shows on the batch and device command history.

Looked at in a browser on 2026-11-28 (`TEST_RESULTS.md` section 5.5): every page, the review step, the recovery response page, the Device Detail card and
Job Detail, in headless Microsoft Edge at desktop and phone widths, in an isolated copy with sample data. That found layout defects, all fixed: the pages grew
wider than the window and squeezed the sidebar, "select all" in the device tables did nothing, the pager of long lists overlapped itself, long names ran off
cards on phones, and text was unreadable in the dark theme. Device Detail now names the schedule of each maintenance run.

Multi-provider pages: Volume Management, the "change a volume" review step and Policies list all four providers by catalog name with a
stability suffix and, for `vhdx`, an amber "experimental, not production-ready, BitLocker is not available" notice and the starter template "DMS Native Protection:
freeze C:"; Device Detail shows a DMS Native Protection card for a device that uses or reports `vhdx` (booted from, session, next boot, next child ready, baseline
version and kept versions, host free space meter with warning and critical marks, child usage, boot entry consistency, last rotation, integrity, the BitLocker
notice, warnings with hints) and the Provider field names the provider with its stability; Protected Devices shows a generic per-provider summary and filters by
`vhdx`/`recovery`; Overview and Reports show devices per provider and the native-boot, low host space, tamper and not-running-protected counters; Settings and
the `/admin/docs` update log describe the multi-provider model and that the certificate-free provider is experimental pending validation. Tested by
`VhdxProviderTest`; not looked at in a browser (layout at phone width, dark theme and the provider-notice script need a look).

Not done or not verified: Firefox and Safari, tablet widths, keyboard and screen-reader use, a deployment behind Apache, and submitting the forms (no command
was created). "Forget stored key" (S-5) was not seen, because it appears only after a refused key. The layout fixes need a browser with CSS `:has()` and
`contain: inline-size`. The Phase 5 pages were checked by feature tests only, not yet in a browser (layout at phone width, the dark theme and the provider-selector script of Volume Management need a look). A driver is registered only as part of an engine release package; there is no separate driver release or deployment, and no production-signed driver exists (test-signed, lab only).

**Simpler dashboard organised by task (2026-12-01).** A presentation change only: no behaviour, permission, approval, validation, API or AI change.
Overview now shows four plain counts (Protected, In maintenance, Needs attention, Offline; `PlainStatus` groups the existing display statuses, and
"Protected" still means exactly the display status `protected`), a short Needs-attention list with one action per PC (Refreeze, Restart or Refresh
status, posted through the same `protection.actions.start` review flow), and up to five task buttons that respect `protection.operate`,
`protection.manage` and `protection.recovery`. Everything previously on Overview is kept under a collapsed "More details". Navigation went from twelve
items to five (Overview, Computers, Maintenance, Settings, Reports and history) with the pages of the open item as a second row; all route names and
URLs are unchanged. Device Detail starts with a plain status card and quick actions; provider list, compatibility, volumes, overlay, exclusions,
configuration, kernel driver, maintenance sessions, events and command history are collapsed "Technical details"; UWF rows show only for a PC whose
active provider is UWF; raw JSON stays inside nested collapsed details. The Computers list hides its technical columns behind a tick box and gains a
"Needs attention" tab and `?task=` preselection of the action. The experimental notice is one line. Tested by `SimplifiedDashboardTest` plus the existing
protection tests. Not verified: Firefox and Safari, screen readers, and the Tailwind classes used by the new markup need `npm run build` on deploy
(the layout-critical rules are inline in the page theme).

### D6. AI integration

Implemented: exactly three fixed actions, `protection_refresh_status` and `protection_collect_diagnostics` (read-only) and `protection_refreeze`
(`set_mode` frozen with no restart). Their parameters are fixed in code. A re-freeze needs an approved remediation plan and then a second
approval of the command by a user with `protection.operate`. Thaw, power, Wake-on-LAN, maintenance, configuration, engine install and
uninstall, the console password and recovery are never available to the AI. `ProtectionJobGuard` refuses protection job types and freeze,
storage and driver tooling on every generic remediation, rollback and autonomy path. The assistant gets read-only protection facts and may not
call a device protected unless its status is exactly `protected`. The risk engine has protection signals with thresholds in
`config('dms.protection_risk')`, and the autonomous-response seeder maps the signals to the vetted actions.

Tested by `ProtectionAiCatalogAndGuardTest`, `ProtectionAiRemediationTest`, `ProtectionAssistantTest`, `ProtectionRiskSignalsTest` and
`ProtectionWebRollbackGuardTest` in `backend/tests/Feature/Protection`. The model client is mocked.

Not done or not verified: no live model was called, so nothing is known about how a real model behaves with the added context. The guardrails
are code rules in the server, not model behaviour.

### D7. Agent integration

Implemented (`agent/src/Dms.Agent.Core/Protection`, `Jobs/Handlers/RebootRestoreProfiles.cs`): handlers for all twelve protection job types,
the maintenance orchestrator with state in `C:\ProgramData\DMS\Agent\state\maintenance`, the durable command journal, the `protection` report in
every check-in (engine report, or the read-only probe) and the forwarding of `protection_ack` to the engine, the `workstation_protection`
rule inside `apply_policy`, the `protection_notice` on software, `run_command` and `update_agent` results while the session is protected, the
`uninstall_agent` refusals, and the refusal of protection jobs under `DMS_SIGNATURE_BYPASS`. Deviations A-1 to A-11 and the open items are at the
end of this file.

Tested by `agent/src/Dms.Agent.Tests/Protection` (xUnit with a fake engine, fake clock and fake process runner). No test starts `shutdown`,
calls UWF, opens a real engine pipe or changes a real service. A few tests run real child processes or `mklink /J` inside temporary folders.

Not done or not verified: see open items 3 to 6. Nothing in the agent has run against a real engine on a real Windows machine.

### D8. Deploy and CI

Implemented: `deploy/` has a new `FREEZE_DIR` (default `${APP_BASE}/repo/freeze`, mounted read-only at `/var/www/freeze`) because the agent
project references `freeze/src/Dms.Freeze.Client`. `backend/scripts/build-agent.ps1` takes `-FreezeRoot` and `build-agent.sh` takes
`--freeze-root`; both check that the two engine DLLs are in the agent package. `agent/installer/windows-service-install.ps1` lists them in its
layout check and its integrity manifest. `.github/workflows/ci-cd.yml` has a new Windows job `test-agent-and-engine` that runs
`dotnet test agent/Dms.Agent.sln` and `dotnet test freeze/Dms.Freeze.sln`. It runs on pull requests that touch `agent/**` or `freeze/**`, on
pushes that touch `backend/**`, `deploy/**` or the workflow, and on manual dispatch. The deploy job still depends only on the backend tests.

Tested by: the scripts were read, parsed and run with a stubbed `dotnet`. The agent package was published with the flags the build script uses.

Not done or not verified: the deploy scripts were never run on a host. The CI job has not run (nothing was pushed). The storage-engine tests
and the VM lab are not in CI. `freeze/` is not committed yet, so a deploy cannot mount it until it is.

### Findings recorded during the documentation pass

These were found while checking the documents against the code. The first table is the original finding, written before any code was changed (its "Where"
column gives the lines of that time). All seven were fixed at integration on 2026-11-28. The second table, after it, says how each was resolved, which tests cover
it and what is still open.

| ID | Where | What is wrong | Effect |
|---|---|---|---|
| S-1 | `backend/app/Http/Controllers/Web/AdminConsoleController.php` `rerunJob` and `rerunJobRun` (around lines 5055 to 5099) and `cloneJobWithRuns` (around line 4843) | Re-running a job clones any job, including protection jobs, with the same payload and `command_id`. There is no protection permission, approval or `protection_commands` row, and the clone has no expiry. The generic create paths refuse protection job types. | A user with `jobs.write` can repeat a protection job from the Jobs page. The engine's replay cache (14 days) and the agent journal (2 days) return the old result for the same `command_id`, but after that window, or after a failed run, the job runs again |
| S-2 | `backend/app/Services/Protection/ProtectionCommandService.php` (`localPasswordPayload`, around line 610), `backend/resources/views/admin/job-detail.blade.php` (around line 253), `JobAdminController::index` | The PBKDF2 hash of the console password is the payload of `protection_set_local_password` jobs. Job Detail prints the payload and `GET /api/v1/admin/jobs` returns it | Anyone with `jobs.read` can read the hash and try to crack it offline. The hash is never audited or logged, but it is not hidden here |
| S-3 | `backend/app/Services/Protection/ExclusionPolicy.php` `normalizeFilePath` (around line 221) | It does not resolve 8.3 short names, trailing dots or spaces, or alternate data streams (`C:\Windows.`, `C:\PROGRA~1`, `C:\Windows::$DATA`) | The server accepts a policy that the engine then refuses with `exclusion_denied`. The engine normalises these spellings and denies them (tested with fakes only), so the server check is defence in depth |
| S-4 | `freeze/src/Dms.Freeze.Console/Usage.cs` (the general help text, around line 80) | The help text says only some commands need an elevated prompt. The pipe is closed to a non-elevated administrator, so every command needs one (`not_elevated`, exit code 5) | Help text only |
| S-5 | `backend/app/Services/Protection/ProtectionIngestionService.php` `storeRecoveryKey` (around line 372) | A report that carries a different recovery `key_id` replaces the stored key (event `recovery_key_rotated`, audit `protection.recovery_key.rotated`). `SECURITY_MODEL.md` SR-03 asks for first-write-wins, and finding F-03 suggested accepting a key once per `install_id`. `api/DMS_PROTECTION_API.md` records the rotation as intended (a re-installed engine has a new key) | With unsigned requests accepted by default (F-03), a forged check-in could replace a device's stored key, and the server's recovery codes would then stop matching the engine. Not tested |
| S-6 | `backend/resources/views/admin/protection/actions/review.blade.php` (line 28), `recovery.blade.php` (lines 17 and 97), `recovery-response.blade.php` (line 42), `backend/app/Support/Protection/UiOperations.php` (line 108), `ProtectionRecoveryController.php` (line 35) | The pages say an engine uninstall and an emergency recovery code "always" need "a second person". The code forbids self-approval only when the setting `protection.approvals.require_distinct_approver` is on (`ProtectionCommandService::assertDecidable`, `RecoveryCodeService`), and it is off by default. A test pins the page text (`ProtectionWebActionsTest`) | By default one user who holds `protection.recovery` can request and approve their own engine uninstall or emergency recovery. The wording promises more than the code enforces |
| S-7 | `freeze/src/Dms.Freeze.Core/Providers/Uwf/UwfScripts.cs` (the `Overlay` script, around lines 218 to 240) and `FreezeEngine.Modes.cs` (`ConfigureAsync`, around lines 138 to 160) | While the filter is active in the current session, the script refuses any request that carries an overlay `type` or `max_size_mb` (`state_conflict`), without first comparing with the value already set. `ConfigureAsync` has already disabled Fast Startup and applied the exclusions by then, and the requested mode is not re-asserted | A `workstation_protection` rule that carries `overlay.type` or `overlay.max_size_mb` (the catalog preset does) fails when it is pushed again to a protected device, after a partial application. Thresholds are applied regardless. Fix: skip an unchanged value, or refuse before anything is applied |

### Resolution of S-1 to S-7 at integration (checked against the code, 2026-11-28)

"Resolved" means the code now does what the row says and an automated test covers it. It does not mean the behaviour was seen on a real device: none of
it was. In a browser, the pages of S-1, S-2 and S-6 were seen later (`TEST_RESULTS.md` section 5.5).

| ID | Status | Resolution | Tests | Still open |
|---|---|---|---|---|
| S-1 | Resolved | `rerunJob` and `rerunJobRun` in `AdminConsoleController` first call `protectionRerunRefusal`. When the job type is a Workstation Protection job type (`ProtectionActionCatalog::isProtectionJobType`) they clone nothing and answer with the error "Workstation Protection jobs cannot be re-run here. Send the action again from Workstation Protection, where its permissions and approvals apply." The Jobs page and Job Detail no longer show the "Re-run", "Re-run Job" and "Re-run This Run" buttons for those jobs. Other job types are re-run as before | `backend/tests/Feature/Protection/Web/ProtectionWebHooksTest.php` (`test_a_protection_job_is_never_re_run_from_the_generic_job_pages`) | None for protection jobs |
| S-2 | Resolved | `ProtectionPresenter::jobPayload()` replaces `password_hash` with `[redacted]` for protection job types. Job Detail (`job-detail.blade.php`) and `GET /api/v1/admin/jobs` (`JobAdminController::index`) use it. Every other payload is shown unchanged. The device still receives the hash in its signed job | `backend/tests/Feature/Protection/Web/ProtectionWebHooksTest.php` (`test_the_console_password_hash_is_never_shown_on_the_job_page_or_listed_by_the_jobs_api`) | The hash is still stored in `jobs.payload` and travels in the signed job to the device. Only the pages and the jobs API hide it |
| S-3 | Resolved | `ExclusionPolicy.php` removes trailing dots and spaces from each path segment before it compares (Windows ignores them and the engine does the same), so `C:\Windows.` is `C:\Windows`. It refuses a segment made only of dots or spaces, a colon after the drive letter (an alternate data stream, `C:\Windows::$DATA`) and a segment that looks like an 8.3 short name (`^[^~]{1,8}~[0-9]+(\.[^.]{0,3})?$`, for example `PROGRA~1`), because only the device can resolve a short name. The engine resolves short names on the device and accepts a real long name that merely looks like one; the server cannot tell the two apart, so it refuses both and asks for the long name. Duplicate detection also ignores trailing dots and spaces | `backend/tests/Unit/Protection/WorkstationProtectionRuleValidatorTest.php` | A long name that looks like a short name is refused by the server although the engine would accept it. Junctions are checked by the engine only (X-04, lab part) |
| S-4 | Resolved | The general help of `dmsfreeze` (`Usage.cs`) says that every command that talks to the engine needs an elevated administrator prompt, that only `help` and `version` work without one, and that a normal prompt fails with exit code 5 (`not_elevated`). It lists the commands that change the machine and ask for the console password when one is set (`freeze`, `thaw`, `thaw-restarts`, `freeze-next`, `thaw-next`, `maintenance`, `restart`, `password set`) and says that `recovery redeem` changes the machine but never asks for the password. Reason: the pipe's access list admits SYSTEM and the Administrators group (`SecurePipe.BaseSddl`), and a UAC-filtered token has that group deny-only. Behaviour did not change | `freeze/tests/Dms.Freeze.Tests/Console/ConsoleAppTests.cs` (`The_general_help_says_that_every_command_that_talks_to_the_engine_needs_an_elevated_prompt`) | The test checks the text. The refusal of a non-elevated prompt by a running engine service was not seen (D1) |
| S-5 | Resolved with a deviation from SR-03 | The first key a device delivers is stored (any authenticated device request), as before. A report with a different `key_id` replaces the stored key only when the request was verified with the device's registered Ed25519 request-signing key (`VerifyDeviceRequest`, `auth_mode` `signature`): event `recovery_key_rotated` (warning) and audit `protection.recovery_key.rotated`, as before. In an unsigned request a different key is refused: it is not stored and not acknowledged (`protection_ack.recovery_key_id` is null, so the engine keeps offering it with each report), the stored key is kept, and a critical event `recovery_key_refused` (details `key_id`, `stored_key_id`) and an audit entry `protection.recovery_key.refused` are recorded once per refused key id. The rest of the report is still applied. The same rule applies to a report in a job result. New admin action: an administrator with `protection.recovery` can forget the stored key (`RecoveryCodeService::forgetKey`, API `POST /api/v1/protection/devices/{deviceId}/recovery-key/forget`, page: "Forget stored key" in the Recovery code panel of the device page, with a reason and a confirmation). It is allowed only when the device offered a different key that was refused since the stored key arrived (`409 no_refused_recovery_key` otherwise), because the engine sends a key only until the server acknowledges it. The next key the engine delivers is then stored as a first key. The action records a warning event `recovery_key_forgotten` and an audit entry `protection.recovery_key.forgotten` with the reason. Until that key arrives no code can be produced (`recovery_key_unavailable`). Contract section 2.1 was amended | `backend/tests/Feature/Protection/ProtectionIngestionTest.php` (a different key replaces the stored one in a signed request; in an unsigned request it is refused, not acknowledged and recorded once), `backend/tests/Feature/Protection/ProtectionAdminApiTest.php` (`test_a_forgotten_recovery_key_lets_an_unsigned_device_deliver_its_new_key`), `backend/tests/Feature/Protection/Web/ProtectionWebRecoveryTest.php` (`test_the_stored_key_can_be_forgotten_from_the_device_page_with_a_reason`) | A device without a registered signing key (an older agent, F-03) can still deliver a first key, and report state, without proof. Its replacement key is accepted only after an administrator forgets the stored key. The tests use check-ins built from the contract, not a real engine or agent. The refusal in a job-result report has no test of its own |
| S-6 | Resolved | Engine uninstall and emergency recovery always need an approval by a user with the required permission (`protection.recovery`). The requester may approve their own request unless the Protection Settings option `require_distinct_approver` ("The person who asks for an uninstall or an emergency recovery code cannot approve their own request") is on. It is off by default. The pages now say which applies: the review step, Recovery Management and the recovery response page. The purpose label is "Emergency recovery (needs approval)". The 202 message of `POST /recovery/response` is now "This purpose needs an approval. Ask an approver to approve the request, then repeat this call to receive the code." The contract only requires these actions to be human-approved (section 8), and the code does that | `backend/tests/Feature/Protection/Web/ProtectionWebActionsTest.php` (the review step), `backend/tests/Feature/Protection/Web/ProtectionWebRecoveryTest.php` (the recovery response page) | The wording is fixed. The default is unchanged: with the option off, one user who holds `protection.recovery` can request and approve their own engine uninstall or emergency recovery |
| S-7 | Resolved | `ConfigureAsync` plans the overlay right after the provider is selected and before it touches Fast Startup, exclusions, the overlay or servicing (`PlanOverlayAsync`). When the request carries an overlay type and/or size and the write filter is on in the current session, a type or size equal to the next-session value is not sent to the provider (thresholds still apply; `applied` lists "overlay type and size already as requested (not changed: the write filter is on in this session)"), and a different or unreadable value is refused up front with `state_conflict`, with `details.filter_enabled_in_current_session: true` and `details.conflicts: [{setting, requested, next_session}]`, before anything is changed. With the filter off, or when its state is unknown, behaviour is as before. The UWF `Overlay` script (`UwfScripts.cs`) also compares and records an `unchanged` step instead of refusing an equal value. So pushing the same `workstation_protection` rule again to a protected device, the catalog preset with `overlay.type` and `max_size_mb` included, succeeds, and a refused one leaves nothing half applied | `freeze/tests/Dms.Freeze.Tests/Engine/EngineOverlayReapplyTests.cs`, `freeze/tests/Dms.Freeze.Tests/Providers/UwfScriptTests.cs`, `freeze/tests/Dms.Freeze.Tests/Providers/UwfProviderTests.cs` | The script was never run against a real UWF; the fake provider is stricter than the real one, so what a real UWF accepts is unknown. A parse check of the script by the Windows PowerShell parser is an opt-in real-machine test (`DMS_FREEZE_VM_TESTS=1`, `TEST_RESULTS.md` section 3.2). A rule that really changes type or size still needs a thawed session |

**S-5 and SR-03.** `SECURITY_MODEL.md` SR-03 asked for first-write-wins per `install_id`, and finding F-03 suggested accepting a key once per `install_id`. Neither
was done, for two reasons. The engine itself creates a new secret under the same install id when it cannot unprotect the stored one (`FreezeEngine.cs`, event
`recovery_secret_regenerated`: "a new one will be delivered to the server"), so first-write-wins would leave the server with a key that the engine no longer has.
And an install id can be forged as easily as a key. A signature by the device's key is what proves that a key came from the device, so the rule is that a different
key needs a signed request. The current agent signs all its device requests with the key it registered at enrollment. A device enrolled by an older agent without a
registered signing key sends unsigned requests (F-03), and a device whose key expired after a year without a verified request counts as one that does not sign (F-18): the forget
action is how an administrator accepts a new key from such a device (`RECOVERY_GUIDE.md` R9).

### Recheck on 2026-11-28

The deployment and security notes handed over at integration were checked again against the code, and the backend tests were run again. What changed:

- **Four test files restored, not three.** The antivirus had also deleted `backend/tests/Feature/Protection/ProtectionCommandApiTest.php`: 30 tests of
  `/api/v1/protection/commands` (bulk creation, `Idempotency-Key` replays, the permission each action needs, approvals, listing and cancelling), written on
  2026-11-27 and gone before it was committed or counted. All four files were restored from the antivirus quarantine and committed (`TEST_RESULTS.md` section 5.3).
- **F-18 found and fixed** (table above). The guides advised setting `DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all` once every agent has a signing key. In that mode
  each device would have stopped reporting one year after it enrolled. A verified request now renews the key, and the guides say when the switch is safe.
- **Enrolling again strands the engine's recovery key.** Enrollment always creates a new device record. On a device that already runs the engine the recovery key
  has been acknowledged, and the engine never sends an acknowledged key again (`RecoveryService.GetDelivery`). The new record therefore never receives it, and no
  recovery code can be produced for the device (`recovery_key_unavailable`) until the engine is reinstalled with its data removed, which makes a new key. A device
  that needs a signing key should be enrolled again before the engine is installed on it. The agent also enrolls again by itself when the server answers its
  check-in with 404 and an enrollment token is still configured (`ApiClient`), so deleting a device that runs the engine in DMS has the same effect.
- **Multi-tenant test failures fixed.** The five tenant-isolation tests that failed in multi-tenant mode (`JobsTenantIsolationTest`, `SettingsTenantIsolationTest`)
  created users without a role. In that mode a tenant user's roles are read through the tenant scope, so they now get a role in their own tenant with only the
  permissions the test needs (`GrantsAdminRole::grantTenantPermissions`). What they check did not change.
- **Dashboard looked at in a browser.** The pages were rendered in headless Microsoft Edge for the first time (`TEST_RESULTS.md` section 5.5). The layout
  defects it found were fixed in the views (D5 above), and Device Detail now names the schedule of a maintenance run (`ProtectionDeviceQuery::detail`).
- **Deployment notes confirmed.** Five new migrations need `php artisan migrate`. The maintenance dispatcher runs every minute from the Laravel scheduler. The
  Docker deployment (its `scheduler` service) and the supervisor configuration (`dms-scheduler`, `schedule:work`) already run the scheduler; a manual installation
  needs `php artisan schedule:run` every minute (or `schedule:work`). The Docker deployment runs `npm ci && npm run build`; a manual installation must run
  `npm run build`, because the new pages use 54 Tailwind classes that an asset build made before them lacks (`TEST_RESULTS.md` section 5.4).

---

## Contract issues found during documentation review (C-1 to C-9)

These are inconsistencies between `INTEGRATION_CONTRACT.md` and Microsoft documentation or between parts of the
contract. They are recorded here because the contract asks for deviations to be recorded in this file. The first
table is the original finding, written before the code existed. The second table records how each issue was
resolved at integration, checked against the code and the amended contract.

| ID | Contract text | What the documentation or code review found | Suggested resolution |
|---|---|---|---|
| C-1 | Section 3: preset `domain_trust` excludes `HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC`. | Microsoft's UWF exclusions page lists this key under "Don't add exclusions for". The UnifiedWriteFilter CSP has a dedicated `PersistDomainSecretKey` setting whose default is true. | For the UWF provider map the preset to `PersistDomainSecretKey`, not to a registry exclusion. The engine's `ExclusionPolicy` already follows this. Amend the contract wording. |
| C-2 | Section 3: engine "always excludes" its state directory before enabling protection. | Microsoft: exclusions, `filter enable` and `volume protect` all take effect only at the next restart, and an excluded folder must exist when the exclusion is added. So an exclusion added in the same configuration step as protection becomes effective in the same session, but an exclusion added **after** protection is already active (an engine installed on a protected machine, a policy that adds an exclusion, a recreated directory) is not effective until the next restart, and writes to that path are discarded in the meantime. | Engine must verify the exclusion is **effective in the current session** (read it back from the provider) before it trusts state written to that directory, and treat state as non-durable until it is. The contract wording "before enabling protection" holds only for the first-enable sequence. |
| C-3 | Section 3: deny `\Windows\System32` and `\Windows`. | Microsoft says subfolders and files under these folders may be excluded and lists extra never-exclude paths (hive files, `NTUSER.DAT`, three `BOOTSTAT.DAT` locations, paging files). Excluding `\Windows\BOOTSTAT.DAT` causes stop error 0x7E. | Contract list is a safe superset; add the documented never-exclude list explicitly. |
| C-4 | Section 1.1: `thawed_restarts` accepts 1-50. | The vendor console documents a larger range (reported as 99). | No conflict; DMS Freeze keeps its own limit. Noted in the parity matrix. |
| C-5 | Section 7: "Single use; a challenge expires after 24 h". | The engine stores challenge state in `C:\ProgramData\DMS\Freeze\secrets`. If that directory is not durably excluded (C-2), counters and used-challenge records revert at restart, enabling replay and lockout reset. | Same as C-2; covered by additional test X-01 in `TEST_PLAN.md`. |
| C-6 | Section 5: "Callers running as `SYSTEM` (the DMS agent) are trusted by identity." | Any process running as SYSTEM, including a SYSTEM scheduled task created by an attacker with admin rights, can call the engine. The legacy agent itself starts SYSTEM tasks (`RunCommandAsSystemViaScheduledTaskAsync`). | Acceptable for the stated threat model (admin compromise equals game over for reboot-to-restore), but document it; consider also checking the caller's image path/signature in a later phase. |
| C-7 | Section 4: `protection_engine_uninstall` is refused while "protected in the current or next session". | Safe wording. `uninstall_agent` (F-06) deletes the engine data directory and is not covered by this rule. | Add the same refusal to `uninstall_agent`. |
| C-8 | Section 2: `compatibility.fast_startup_enabled`, `hibernation_enabled`. | Microsoft: the first time UWF is enabled it disables fast boot, paging files, system restore and others; after `filter enable` it also disables Windows Update and the maintenance hour until servicing. | Report these side effects as `details` of the UWF provider so operators are not surprised. |
| C-9 | Section 4: `protection_engine_install` ("installed/upgraded") and the existing software and `update_agent` jobs say nothing about the protection state of the target. | Engine binaries live under `\Program Files`, and the deny-list forbids excluding binaries. Anything installed or upgraded while a volume is protected is discarded at the next restart, so a successful job result would be false in effect. | Engine install or upgrade, agent update and software deployment to a protected device must run inside a maintenance session (or UWF servicing mode), or be refused with `state_conflict`. Add an acceptance test (T-01 and T-15 variants). |

### Resolution at integration (checked against the code, 2026-11-28)

"Resolved" means the contract text and the code now agree and automated tests cover it. It does not mean the behaviour was seen on real UWF
hardware: none of it was.

| ID | Status | Resolution | Still open |
|---|---|---|---|
| C-1 | Resolved | Contract section 3 was amended. The engine's `ExclusionPolicy` accepts `HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC` only as the exact domain-secret entry, and the UWF provider maps that entry and the `domain_trust` preset to `PersistDomainSecretKey` through CIM. The key is never added as a registry exclusion. Tests: `ExclusionPolicyTests`, `ExclusionPresetTests`, `UwfMutationTests` | The outcome on a domain-joined VM with the setting on and off (T-10) |
| C-2 | Resolved in design and code | Contract section 3 was amended. The engine reads the current-session exclusion list back. When one of its four directories is not excluded in this session it reports `state_not_durable` (critical; a warning when the list cannot be read), refuses `recovery_redeem` with `state_conflict` (the code is not consumed), queues the exclusions for the next boot and commits its state files through the provider meanwhile. The agent's maintenance preflight requires the `dms_agent_state` exclusion in force in the current session. The server shows a critical report error as Error and scores it as a risk signal. Tests: `EngineDurabilityTests`, agent `MaintenanceOrchestratorTests` (Preflight cases), backend `ProtectionNoticesAndRefusalsTest` and `ProtectionRiskSignalsTest` | Real UWF behaviour (X-01 on a VM). No test restores the data directory: the fake reboot does not revert files, so "state survives a restore" is argued from the exclusion logic, not asserted |
| C-3 | Resolved | Contract section 3 was amended with the never-exclude list. The engine matches hive files under `\Windows\System32\config`, `NTUSER.DAT`, `UsrClass.dat` (and their `.LOG1`/`.LOG2`), `BOOTSTAT.DAT` anywhere, `pagefile.sys`, `swapfile.sys` and `hiberfil.sys` by exact name. The server's `ExclusionPolicy.php` mirrors the file names and the `\Windows` tree. Tests: engine `ExclusionPolicyTests` (X-04), backend `WorkstationProtectionRuleValidatorTest` | The server mirror now normalises the same spellings (trailing dots and spaces, alternate data streams) and refuses names that look like 8.3 short names (finding S-3). It cannot resolve a short name or check a junction: those are the engine's job only |
| C-4 | Closed, no conflict | The engine (`MaxThawRestarts` is 50), the server validator and the pages all limit `thawed_restarts` to 1 to 50. The parity matrix notes the vendor difference | None |
| C-5 | Resolved with C-2 | The `secrets` directory is one of the four checked directories. While it is not durable `recovery_redeem` is refused, and a failed password attempt is committed through the provider so a lockout cannot be rebooted away. Test: `EngineDurabilityTests` (X-01) | As C-2 |
| C-6 | Accepted | A SYSTEM caller is trusted by identity (contract section 5, `api/LOCAL_ENGINE_API.md` section 3). It is recorded as ENG-8 in `THREAT_MODEL.md`. No check of the caller's image was added | A caller-image check stays a candidate for a later phase |
| C-7 | Resolved | Contract section 4 was amended. In the agent, `uninstall_agent` is refused with `state_conflict` while any volume is protected in the current session, and when the engine is installed but its state cannot be determined. It never deletes `C:\ProgramData\DMS\Freeze`: the clean-up script removes named agent folders only, and `install_dir` and `data_dir` from the payload are validated first (A-7). `protection_engine_uninstall` is refused by the agent and by `uninstall-engine.ps1` (exit code 4) while protection is active in the current or the next session. Backend: a `state_conflict` result is not retried, gets no legacy uninstall fallback and is recorded as a `job_state_conflict` event, and an engine uninstall needs an approval. The server does not refuse in advance to queue `uninstall_agent`. Tests: agent `AgentUninstallTests` and `EngineUninstallHandlerTests`, backend `ProtectionNoticesAndRefusalsTest` | The `uninstall_agent` refusal covers the current session only, as the amended contract says |
| C-8 | Resolved (reporting only) | `providers[].details.first_enable_side_effects` lists UWF's first-enable side effects and says they are not restored. The diagnostics check `uwf_side_effects` warns about the ones that are currently on. The engine and the uninstaller do not undo them. Test: `UwfSideEffectsTests` | None |
| C-9 | Partly resolved | `protection_engine_install` is refused with `state_conflict` while the current session is protected and no maintenance session is active (agent `ProtectionEngineInstallHandler`). Contract section 4 says to thaw first, install, then freeze again, and lists an upgrade inside a maintenance window as a later item. The server does not offer engine install as a maintenance task. Software jobs, `run_command` and `update_agent` are **not** refused: they keep their behaviour and, while the session is protected, carry a `protection_notice` (`changes_discarded_on_restart`). The server records it once per run and Job Detail warns. Tests: agent `EngineInstallHandlerTests` and `JobProcessorProtectionTests`, backend `ProtectionNoticesAndRefusalsTest` and `ProtectionWebHooksTest` | A software job pushed to a protected device still reports success and the change is discarded at the next restart. Upgrading inside a maintenance window. The acceptance variants of T-01 and T-15 on a VM |

### Integration checklist

- [x] Update `docs/FUNCTIONS_GUIDE.md`, `docs/runbooks/operations.md`, `docs/architecture/architecture.md` and `backend/resources/views/admin/docs.blade.php` as required by `docs/DOCS_MAINTENANCE_POLICY.md`. Done 2026-11-28.
- [x] Add a neutral replacement for the profile name `deepfreeze_fast`, keeping the old value as an alias. The agent accepts `full_restore_fast` and the old name (`RebootRestoreProfiles`). The backend lists `lab_fast`, `full_restore_fast` and `school_fast` for new rules, still accepts the old name, and expands either into the same steps at dispatch. A stored policy keeps the name it was saved with.
- [x] Record every deviation from the contract in this file (A-1 to A-11 below, and the resolutions above).
- [x] Contract amended at integration: the acknowledgement of a recovery key that differs from the stored one (section 2.1), the minimum restart delay and the ignored `force` (section 4), `allow_downgrade` (section 4), `lock_users: false` in the example (4.1), the engine's restart at the maintenance deadline according to `on_deadline` (4.1), and `E_WRONG_DEVICE`, the withheld recovery key and the `lock_users` refusal (section 6).
- [x] Repair the existing backend test fixtures that created users without a role (`backend/tests/Support/GrantsAdminRole.php`). The older tenant-isolation tests that still failed in multi-tenant mode got the same repair on 2026-11-28 (a role in the user's own tenant); see `TEST_RESULTS.md` section 5.2.
- [x] Add a Windows CI job for the agent and the engine tests (written; it has not run).
- [ ] Run T-01 to T-21 and X-01 to X-17 on a disposable Windows Enterprise or Education VM (`TEST_PLAN.md`). Not started.
- [ ] Shared contract fixtures asserted by both the .NET and the PHP suites (the recovery vector is asserted separately on each side; the report JSON and the display-status table have no shared file).
- [ ] CI job for the storage-engine C tests (needs MSVC).
- [ ] A reviewer who did not write the code reads `SECURITY_MODEL.md` and `THREAT_MODEL.md` against the implementation. An independent review of the agent was done (A-9); there is none of the whole system yet.
- [x] Fix findings S-1 to S-7 above. Done 2026-11-28; see the resolution table above. S-5 is resolved with a deviation from SR-03: a different recovery key needs a signed request, and an administrator can forget the stored key. The fixes were not checked on a device; S-1, S-2 and S-6 were seen in a browser.
- [ ] Commit `freeze/` (it is untracked) and merge the branch.

---

## DMS agent integration: deviations and open items

Written when the Windows agent (`agent/`) was connected to the DMS Freeze engine (branch `feature/dms-freeze-foundation`, 2026-11-27).
It records what the agent does that differs from `INTEGRATION_CONTRACT.md`, and what is still open. The agent code is in
`agent/src/Dms.Agent.Core/Protection/`; its tests are in `agent/src/Dms.Agent.Tests/Protection/` (xUnit, fakes only: no test starts
`shutdown`, calls UWF, touches a real engine pipe or changes a real service). Results are in `TEST_RESULTS.md`. The agent work reports that each
safeguard below was also checked by removing it and seeing a test fail; the coordinator did not repeat that check (`TEST_RESULTS.md` section 5.1).

### What the agent now does

- All twelve job types of contract section 4 are handled (`protection_set_mode`, `protection_configure`, `protection_status`, `protection_diagnostics`,
  `protection_maintenance`, `protection_maintenance_cancel`, `protection_engine_install`, `protection_engine_uninstall`,
  `protection_set_local_password`, `power_action`, `notify_users`, `wake_on_lan`). Every result carries a post-operation `protection` report.
- The check-in carries the `protection` object (the engine's report, or the read-only probe when the engine is absent). The recovery key and the
  events are acknowledged to the engine only after the server returned `protection_ack`.
- `apply_policy` routes the `workstation_protection` rule to the engine's `configure` (configuration only; it never changes a requested mode).
- Software jobs, `run_command` and `update_agent` keep their behaviour and get a `protection_notice` while the current session is protected.
- Audit findings closed on the agent side: F-02 (protection jobs and the `workstation_protection` rule are refused under `DMS_SIGNATURE_BYPASS`),
  F-06 and C-7 (`uninstall_agent` refuses a protected device and never touches `C:\ProgramData\DMS\Freeze`), F-07 (`sha256` and `size_bytes` are
  mandatory for `protection_engine_install`), F-11 (a durable per-command journal), T-14 (unsigned, expired, replayed and wrong-device commands).
- The reboot-restore profile `deepfreeze_fast` has the neutral name `full_restore_fast` (next to `lab_fast` and `school_fast`) in the agent; the old name
  stays accepted as an alias. Update at integration: the backend now lists the neutral names for new rules, still accepts the old one, and expands
  either name into the same steps when it dispatches the policy.
- Build and deployment: `Dms.Agent.Core` references `Dms.Freeze.Client` (and through it `Dms.Freeze.Core`) with the MSBuild property `DmsFreezeRoot`
  (default `..\..\..\freeze`); both DLLs ship in the agent package and are in the installer's layout check and integrity manifest; CI has a
  Windows job `test-agent-and-engine`.

### Deviations from the contract

| ID | Contract | What the agent does | Reason |
|---|---|---|---|
| A-1 | Modes `thawed_locked`, `audit_only`; `lock_users` in maintenance. | Passed to the engine unchanged. This engine build refuses them with `invalid_request` ("not supported in this build"), and the job fails with that code. A `protection_maintenance` payload with `lock_users: true` therefore fails at the start, before any window is opened. Update at integration: the server now defaults `lock_users` to false (open item 1), and the contract records the refusal (section 6). | The engine has no session restrictor. Reporting success for a mode that is not enforced would be wrong. |
| A-2 | Section 4: a repeated `command_id` returns the original outcome. | Engine operations rely on the engine's own replay cache (ids `<server command>:begin`, `:end`, `:abort`, `:deadline-restart`, `:verify-restart`). `power_action`, `notify_users`, `wake_on_lan`, `protection_engine_install` and `protection_engine_uninstall` use a journal in `C:\ProgramData\DMS\Agent\state\commands\journal.json` (200 entries, 2 days, results up to 64 KB with the report removed and secret fields masked; Wake-on-LAN keeps `device_id`, `status`, `error_code` per target). | The envelope replay set is memory only (F-11). |
| A-3 | `delay_seconds` 0-3600. | Every restart or shutdown the agent asks for waits at least 10 seconds (`power_action` restart and shutdown, the `restart` of `set_mode` and `configure`, `restart_delay_seconds` of a maintenance window). The result of `power_action` has `requested_delay_seconds` next to the delay used. | The server's default is 0. A restart that starts before the result is posted leaves the job "acked" for ever. |
| A-4 | Section 2: the recovery key is part of the report. | The key is withheld when the API base address is plain `http` to another computer: `recovery_key` is `null` and `errors[]` has a warning (code `internal_error`, severity `warning`). `https` and loopback send it. `DMS_ALLOW_INSECURE_RECOVERY_KEY=true` on the agent sends it anyway. The engine keeps the key until a server acknowledges it, so nothing is lost. | The shipped default base address is `http://localhost/api/v1/`; the key mints offline recovery codes. The contract had no code for "withheld"; `internal_error` was the closest. Update at integration: contract section 6 now records this. |
| A-5 | Section 4: engine install. | The package is unpacked in `C:\Program Files\DMS Agent\engine-staging\<guid>` (restricted to SYSTEM and Administrators before the download; a link as the staging folder or its parent, or a folder that cannot be restricted, fails the install with `install_failed`). Only old folders named like a GUID are cleaned up. | The folder was under `C:\ProgramData`, where a standard user can create folders (a junction there would have aimed the clean-up and the SYSTEM installer at any directory). The folder is under Program Files whatever the agent's own install folder is. |
| A-6 | Section 8: downgrades. | `allow_downgrade: true` in the payload allows a lower version (with a warning). The installed version is the engine's answer, or else the file version of `Dms.Freeze.Service.exe`; when neither is known the install goes ahead with a warning. | A stopped service must not hide a downgrade. Update at integration: the backend now sends `allow_downgrade` (open item 2). |
| A-7 | F-06, C-7. | `uninstall_agent` canonicalises `install_dir` and `data_dir` (`.`, `..` and 8.3 short names are resolved first) and refuses (`invalid_request`) a path that is relative, UNC, contains `%`, a quote or a control character, is a drive root, or is, contains or lies inside the engine's program or data folders; `install_dir` may not be, contain or lie inside Windows, Program Files or ProgramData; `data_dir` has to be a folder named `DMS`. It also refuses (`state_conflict`) when the engine is installed but its state cannot be determined. The clean-up script removes named agent folders only. | The old script removed `data_dir` recursively and trusted whatever path came with the command. |
| A-8 | Section 6. | A validly signed command for another device is refused with `E_WRONG_DEVICE` (not acknowledged, not executed, a refusal report is attempted). | Replay of a captured command on another device. The code is new. Update at integration: it is now in contract section 6. |
| A-9 | Section 4.1 (the window is the engine's). | The deadline is never extended. Tasks are read from the signed command, which is stored in `C:\ProgramData\DMS\Agent\state\maintenance\active.json`; before the first task its signature and device are verified again whenever the stored command is not the one this process verified, its maintenance id has to be the run's, and the tasks run one after the other. A task process tree is ended at the deadline and on cancellation, not when the service stops. A result the server refuses for good (400, 404, 409, 410, 422) or cannot take for 24 hours is dropped, so that it cannot block every later window. A `begin_maintenance` that timed out or lost its connection keeps the run, and the workflow adopts the engine's own report (90 s grace). The state file and the command journal are replaced atomically, and the replacement is tried again when a virus scanner holds the file (a file that is busy is never taken for a damaged one). | Findings of the independent review of the agent, and a sharing violation that showed up in a test run on a host with a virus scanner. |
| A-10 | None. | One software job (or maintenance task) at a time on a device. A software job that arrives while a task runs gets a transient failure (`E_TRANSIENT`) and is retried by the server. | Installers and package folders do not run side by side. |
| A-11 | Section 1.1: restart `force`. | A `force` in the `restart` of a job payload is ignored: the agent never bypasses the engine's reboot-loop guard. | The switch is for an operator at the device. |

### Open items

Items 1, 2 and 7 were resolved at integration (2026-11-28). Items 3 to 6 are still open.

1. **Resolved.** The backend API and the schedule service defaulted `lock_users` to true for maintenance, so a window requested without an explicit
   `lock_users: false` failed with `invalid_request` (A-1). The default is now false in `ProtectionCommandValidator`, `MaintenanceScheduleService` and the
   migration column. The current engine still refuses `lock_users: true`, which stays true until `ISessionRestrictor` is implemented in the engine.
2. **Resolved.** The backend did not emit `allow_downgrade` (A-6). The `engine_install` action and `POST /api/v1/protection/releases/{id}/deploy`
   now accept it (default false) and the job payload carries it. Devices on a newer engine (plain `x.y.z` versions) are skipped with
   `downgrade_not_allowed` unless it is set. The engine-install form has the checkbox "Allow a rollback to an older release".
3. Nothing in the agent has run on a real Windows 10/11 Enterprise device with UWF. The real named pipe, `DirectoryAcl` on a real folder in a
   standard-user scenario, the Windows service installer, `shutdown.exe` and the engine's own installer scripts are covered only by fakes,
   parse checks and dry runs. The acceptance runs of `TEST_PLAN.md` (T-01 to T-15) on a VM are still to do.
4. The owner-only ACLs on the agent's state folders are applied on a best-effort basis and tried again with every write; links are refused, but the
   owner of a folder that a user created in advance is not checked.
5. The command journal lives in the same excluded folder as the maintenance state. The maintenance preflight checks that the `dms_agent_state`
   exclusion is in force in the current session; the journal handlers do not, so a `power_action` restart on a protected device without the exclusion
   loses its journal record at the restart it causes.
6. `agent/installer/windows-service-install.ps1` and the deploy scripts were checked by parsing and by a stubbed `dotnet`; they have not been run on a
   real Windows machine or on a production host.
7. **Resolved.** Contract wording to add: the error code for a withheld recovery key (A-4), `E_WRONG_DEVICE` (A-8), the minimum restart delay (A-3).
   Contract section 4 now has the minimum 10-second delay, the ignored `force` in a job's `restart` object and `allow_downgrade`; section 6 has
   `E_WRONG_DEVICE`, the withheld-key warning and the `lock_users` refusal.
