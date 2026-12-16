# DMS Function Guide

Complete functional inventory for the DMS workspace.

Last updated: 2026-12-01

## Scope
This guide covers:
- Laravel web/admin functions (Blade UI routes)
- Laravel API functions (`/api/v1`)
- Console/Artisan functions
- Backend operational scripts (`backend/scripts`)
- Agent runtime functions and supported job handlers
- Workstation Protection (DMS Freeze): dashboard pages, the `/api/v1/protection` API, artisan commands and the agent's protection jobs

## 0. Project Capabilities (What DMS Can Do)
Use this section as a quick map of what the platform does and why it exists.

- **Enroll Windows endpoints**
  - Meaning: Generate a signed PowerShell install script that enrolls a PC and starts the agent service.
  - Example: Onboard `LAB-PC-22`, then verify it appears in Devices within minutes.
- **Maintain device inventory**
  - Meaning: Track hostnames, OS, agent version, IPs, and last check-in status.
  - Example: Find a staff laptop, confirm it is online, and review hardware inventory.
- **Target with groups**
  - Meaning: Use groups as the targeting layer for policies, packages, and jobs.
  - Example: Add all room devices to `Lab - Floor 2` and manage them as one unit.
- **Deploy software packages**
  - Meaning: Create package versions with hashes/detection rules and deploy them to devices or groups.
  - Example: Deploy Notepad++ to the Accounting group and monitor job results.
- **Apply policy rules**
  - Meaning: Assign versioned policy rules (registry, firewall, DNS, scheduled tasks, etc.) with cleanup logic.
  - Example: Disable Control Panel for lab PCs, then remove it to restore defaults.
- **Run jobs and actions**
  - Meaning: Queue jobs such as install/uninstall, run_command, snapshots, and reboot across targets.
  - Example: Run a single `hostname` command against one endpoint to validate connectivity.
- **Agent release lifecycle**
  - Meaning: Upload/autobuild agent releases, activate them, and push updates to the fleet.
  - Autobuild (Build and Register) runs `scripts/build-agent.ps1` on a Windows server (PowerShell, with only the Windows
    environment variables, never the dashboard's .env values) or `scripts/build-agent.sh` on Linux/Docker. The agent is always
    self-contained (the updater must be, and PCs have no .NET runtime); the zip holds `agent/` and `installer/`. The
    scripts keep only the zip, not their work folders.
  - Compilers differ: Windows downloads the .NET SDK pinned in `agent/global.json` (10.x); the Docker image installs
    `DOTNET_CHANNEL` (8.0), whose older C# compiler rejects some code the newer one accepts. The CI job "Agent build on
    Linux" (`.github/workflows/agent-engine.yml`) runs `build-agent.sh` with that SDK on every agent/engine change.
  - Signing: after the build the server signs the DMS programs (`Dms.*.exe`, `Dms.*.dll`) with its own code-signing certificate
    (`osslsigncode` in the Docker image, PowerShell `Set-AuthenticodeSignature` on a Windows server), checks every signature and
    only then takes the SHA-256 of the zip. Agent delivery shows "Signed by <thumbprint>" or "Unsigned" for each release. The
    agent trusts that one certificate on the PC (code signing only). It gives a verified publisher on your PCs and tamper
    evidence; it does not improve SmartScreen or antivirus reputation. See `docs/strategy/SETUP_AND_PKI.md`.
  - Example: Activate agent 1.3.0, pilot on one device, then push update to all devices.
- **Security and operations controls**
  - Meaning: Kill switch, signature/allowlist controls, auth posture, and environment hardening settings.
  - Example: Enable kill switch during maintenance to pause dispatch.
- **Audit and access control**
  - Meaning: Role-based access and immutable audit trail for changes and actions.
  - Example: Grant helpdesk read-only access and audit who changed a policy.
- **Endpoint intelligence (optional)**
  - Meaning: Collect health/behavior telemetry and surface incidents, risk, and remediation queues. Scores are fixed-weight rules; the assistant and advisor run in rule-based mode unless an OpenAI key or HTTP advisor endpoint is configured. No models are trained.
  - Example: Review a new incident, approve remediation, and track the action history.
- **Workstation Protection (DMS Freeze)**
  - Status: **experimental, not production-ready.** The kernel driver is research only (branch `feature/dms-freeze-kernel-driver`). The production candidate is DMS Native Protection (`vhdx`, certificate-free), verified in a lab VM with Secure Boot ON and Memory Integrity (`freeze/docs/native-protection/PRODUCTION_READINESS_REPORT.md`); on physical hardware only a convert install on one Windows 11 Pro PC has been tried (it started protected); freeze, maintenance, recovery boot, uninstall and Install from image are not tested there yet. The PC page shows install progress (percent, phase, last report, running time), a warning when the protection engine is not running, and a warning when the PC reaches DMS through a VPN. UWF is optional and only on Enterprise/Education.
  - Meaning: Reboot-to-restore protection for Windows PCs. Protected volumes return to their baseline at every restart. DMS shows the state each device confirmed, sends freeze, thaw and maintenance commands, and schedules the maintenance windows in which changes may last.
  - Example (works only where the engine is validated; lab use only today): Protect `Lab - Floor 2`, then install new software in a Friday-evening maintenance window.
- **Group Policy for Samba AD (optional)**
  - Meaning: Manage the domain's native Group Policy (GPOs, settings, links, OUs) from DMS and see which PCs applied each GPO. Shown only while a Samba AD connection is enabled; nothing is set up on the domain controller by hand.
  - Example: Create "Users - restrictions" with "Prevent access to the command prompt", link it to the users' OU and confirm on a PC's report that it applied.
- **Golden images (Imaging)**
  - Status: **built, pilot only.** The image library (versions, approval rules), WinPE boot environments, driver packs, re-imaging enrolled PCs from the dashboard (they keep their name, device record and groups and rejoin the domain by themselves), capturing a reference PC into the library, USB kits for new or broken PCs, group images with scheduled replacement, a sealed DMS agent that can live inside a golden image (each PC made from it enrols on its own, with its own identity, whatever tool deploys it), and a readiness page. Until the readiness page shows every check passed (a virtual machine and a physical pilot PC re-imaged, rejoined, captured and kit-imaged), treat it as a pilot.
  - Meaning: Keep standard Windows images (WIM) with numbered versions and deploy them to lab PCs, which re-image themselves from their own disk, keep their name, DMS record and groups, and rejoin the domain.
  - Example: Upload install.wim, add "Windows 11 Education" as version 1 of "Lab 2", confirm it is generalized and approve it.

## 1. Web/Admin Functions
Source: `backend/routes/web.php`

### 1.1 Public and Guest Auth
- `GET /` -> welcome page
- `GET /login` -> redirect to `/admin/login`
- `GET /admin/login` -> admin login form
- `POST /admin/login` -> authenticate admin
- `GET /admin/login/captcha-refresh` -> refresh captcha challenge
- `GET /admin/login/mfa` -> MFA challenge form
- `POST /admin/login/mfa` -> verify MFA code
- `POST /admin/login/mfa/cancel` -> cancel MFA flow

### 1.2 Admin Session
- `POST /admin/logout` -> terminate admin session

### 1.3 Dashboard
- `GET /admin/` -> operations dashboard

### 1.4 Devices
- `GET /admin/devices` -> list devices
- `GET /admin/enroll-devices` -> enrollment workflow page
- `GET /admin/devices/{deviceId}` -> device detail
- `GET /admin/devices/{deviceId}/live` -> live device detail panel
- `PATCH /admin/devices/{deviceId}` -> update device metadata
- `DELETE /admin/devices/{deviceId}` -> soft delete device
- `POST /admin/devices/{deviceId}/force-delete` -> permanent delete
- `DELETE /admin/devices/{deviceId}/policy-assignments/{assignmentId}` -> remove device policy assignment
- `POST /admin/devices/{deviceId}/packages/uninstall` -> queue package uninstall
- `POST /admin/devices/{deviceId}/agent/uninstall` -> queue agent uninstall
- `POST /admin/devices/{deviceId}/reboot` -> queue reboot action
- `POST /admin/devices/{deviceId}/reenroll` -> regenerate enrollment identity/token
- `POST /admin/devices/enrollment-token` -> create enrollment token
- Remove from DMS and the domain (`App\Services\Devices\DeviceDecommissionService`, permission `devices.decommission`, table `device_decommissions`):
  - `GET /admin/devices/{deviceId}/remove-from-dms` -> review: the steps for this PC and what blocks the start (PC not seen for 15 minutes, no escrowed LAPS password, looks like a domain controller, missing `protection.manage` / `protection.recovery` for its protection). `POST` (`reason` 5-500, `confirm_hostname` equal to the PC name, `confirm_password`; throttled) starts a run; a wrong password is audited (`device.decommission.denied`).
  - `GET .../remove-from-dms/{runId}` -> progress; `POST .../remove-from-dms/{runId}/retry|skip|cancel`.
  - Steps, each sent only after the PC confirmed the previous one (a `JobRun::updated` hook and `dms:devices:decommission-run` every minute move the run on): `remove_protection` (DMS Native Protection, then the engine, through `ProtectionCommandService` confirmed in the admin's name; waits until the PC reports the layout or the engine gone), `revoke_admin_rights` (`TempAdminService::revoke`), `remove_software` (the PC leaves its groups and loses its device policy assignments with plain deletes, then `PackageUninstallService` per installed version), `remove_settings` (policy removal profiles of the remembered versions, `app_control_remove`, `patch_policy` with `remove: true`, `identity_logon_uninstall`), `final_password` (`local_admin_rotate`), `leave_domain` (agent job `domain_leave`, workgroup `WORKGROUP`), `remove_agent` (`uninstall_agent` with `remove_device_certificate` and `restart_after_seconds: 60`; the device record is kept), `server_cleanup` (`GpoService::deleteComputer` via `samba-tool computer delete`, never a domain controller, skipped with a note when Samba AD is not connected; PKI revocation; open job runs cancelled; device status `decommissioned`).
  - A step with nothing to do is skipped. A failed step stops the run (`E_UNSUPPORTED` says to update the agent); a waiting step times out after 4 hours (protection, apps and settings after 24). Cancel withdraws the pending jobs of the current step; what the PC already removed stays removed. The LAPS row stays so the password can be revealed afterwards. Audit: `device.decommission.started|confirmed|denied|step_failed|step_retried|step_skipped|cancelled|server_cleanup|completed`.
  - `domain_leave` is reserved: refused by `POST /api/v1/admin/jobs` (`decommission_job_type_reserved`), by the Jobs page re-run and by remediation/AI (`decommission_person_only`).

- Load tests: `php artisan dms:loadtest:devices seed --count=N --out=devices.json` creates N devices named `LOADTEST-00001...` with Ed25519 request-signing keys (private keys only in the file; refused when APP_ENV=production unless `--allow-production`); `... purge` removes them and their rows. The driver `tools/loadtest/dms-loadtest.php` signs check-in, heartbeat, signed-in-users and policy-list requests like the agent and reports latency percentiles per endpoint.

### 1.5 Groups
- `GET /admin/groups` -> list groups
- `GET /admin/groups/{groupId}` -> group detail
- `POST /admin/groups` -> create group
- `DELETE /admin/groups/{groupId}` -> delete group
- `POST /admin/groups/bulk-assign` -> bulk assign devices to group
- `POST /admin/groups/{groupId}/dynamic-rule` -> make the group dynamic (`mode=dynamic`, `match`, `rule_attribute[]` ou|hostname|os|os_version|agent_version, `rule_op[]` equals|not_equals|starts_with|contains|in|within, `rule_value[]`) or static again (`mode=static`); the members are synced at once. `POST /admin/groups/{groupId}/dynamic-sync` updates the members now (`force=1` + `confirm=SYNC` past the safety limit). Both `groups.write`.
- Dynamic groups (`App\Services\Groups\DynamicDeviceGroups`, `device_groups.dynamic_rule`): `ou` is the directory OU path of the computer linked to the device (`directory_computers.device_id`, from the LDAP/AD sync); `within` matches the OU and every OU below it. Joining and leaving use `DeviceGroupMembership` exactly like a manual change (group policies and packages queued; removal profiles, reconcile and uninstalls on leave). Members of a dynamic group cannot be added or removed by hand. `dms:groups:sync-dynamic` runs every 15 minutes and after each successful directory sync (`dms:identity:run-due`); a sync that would remove more than half of the members of a group with more than 10 stops (`group.dynamic.sync_stopped`) unless forced. Audit: `group.dynamic.rule_saved|rule_cleared|synced|sync_stopped`.
- `POST /admin/groups/{groupId}/members` -> add member
- `DELETE /admin/groups/{groupId}/members/{deviceId}` -> remove member
- `POST /admin/groups/{groupId}/kiosk-lockdown` -> apply kiosk lockdown profile
- `POST /admin/groups/{groupId}/policy-assignments` -> assign policy to group
- `DELETE /admin/groups/{groupId}/policy-assignments/{assignmentId}` -> remove group policy assignment
- `POST /admin/groups/{groupId}/package-assignments` -> assign/deploy package to group
- `DELETE /admin/groups/{groupId}/package-assignments/{jobId}` -> remove package assignment job

### 1.6 Packages
- `GET /admin/packages` -> list packages
- `GET /admin/packages/icon/windows-store` -> resolve package icon from Windows Store metadata
- `POST /admin/packages/hash-from-uri` -> derive SHA256 from package URL
- `GET /admin/packages/{packageId}` -> package detail
- `POST /admin/packages` -> create package
- `POST /admin/packages/{packageId}/versions` -> create package version. Besides the file or link and `install_args_json`/`uninstall_args_json` it takes plain fields: `silent_args` (exe/custom), `msi_args`, `product_code` (`{GUID}`, also used to uninstall an MSI), `winget_id` + `winget_scope` (machine|user), `extract_to` (required for a ZIP) with `clean_target`/`strip_top_level`/`post_install_command`, `uninstall_command`, `remove_path`. A plain field wins over the same JSON key. The page sends it with XHR (progress bar); a JSON request gets `{status, version_id, redirect}` or 422 `{message, errors}` with one message per field, a normal form post is redirected as before. The page fills the form from the newest version (`PackagePayloadBuilder::detectionToForm` turns its detection rule back into the form's type and value).
- `DELETE /admin/packages/{packageId}` -> delete package
- `DELETE /admin/packages/{packageId}/versions/{versionId}` -> delete package version
- `POST /admin/packages/versions/{versionId}/deploy` -> deploy version (queue jobs)
- Detection (`PackagePayloadBuilder::detectionFromForm`): the version form's type and value become the rule the agent checks: `file` (a path), `product_code` (`{GUID}`), `registry` (`key path|value name|expected value`), `version` (`file path|minimum version`). A value that does not fit is refused. Versions saved before as `{type, value}` are converted when they are sent (they used to reach the agent without detection).
- App catalog (`App\Services\Packages\AppCatalogService`, entries in `config/app_catalog.php` plus an optional `config/app_catalog_local.php`):
  - `GET /admin/packages/catalog` (packages.read) -> the apps, with "In your packages" for a winget id that already has a package.
  - `POST /admin/packages/catalog/add` (`key`) and `POST /admin/packages/catalog/winget` (`winget_id`, `name`, `scope` machine|user) -> a `winget` package with version `latest`, `install_args {winget_id, scope, installer_type?}`, `uninstall_args {winget_id, uninstall_command?}` and the entry's detection file (or an empty rule). Every entry was installed and uninstalled through DMS on a Windows 11 PC before it was added (the first 24 on 2026-12-08, 22 more on 2026-12-11; see the header of `config/app_catalog.php` for what that changed: apps whose winget uninstall leaves them behind carry their own silent `uninstall_command`). Categories: Browsers, Communication, Office and PDF, Media and graphics, Utilities, Development, Science and education, Engineering and CAD, Runtimes. Ids are checked (`^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$`); nothing is added twice. Audit `package.catalog.added`.
  - Search over the whole public winget catalog (`App\Services\Packages\WingetIndex`): `GET /admin/packages/catalog?q=...` shows up to 50 matches (name, winget id, latest version; exact id, name or moniker first, then names starting with the words, then any id, name, moniker or tag containing them). Add posts to `POST /admin/packages/catalog/winget` like the form. The index is Microsoft's public `source2.msix` (`DMS_WINGET_INDEX_URL`, default `https://cdn.winget.microsoft.com/cache/source2.msix`; an MSIX zip with `Public/index.db`, SQLite, about 17,000 apps), downloaded with the checked downloader (`RemoteArtifactService`, size limit `DMS_WINGET_INDEX_MAX_BYTES`, 64 MiB), unpacked, checked (SQLite header, `packages`/`tags2` tables, at least one app) and swapped in atomically under `storage/app/winget-index/` (when the update runs as root, as in the Docker scheduler, the folder and files are given to the owner of `storage/app` so php-fpm can read them); one copy serves every organisation (public data). A failed update keeps the previous index and shows the reason. `php artisan dms:packages:winget-index [--if-stale]` (scheduled hourly with `--if-stale`, so it downloads about once a day); `POST /admin/packages/catalog/winget-index` (packages.write, 6 per 10 minutes) is "Update now", audited `packages.winget_index.refreshed`. Ids that the package form would refuse are never offered. `DMS_WINGET_INDEX_ENABLED=false` hides the search (servers without internet). The index only lists apps; the PC installs with winget, which checks the installer. Paid apps people sign in to after install (Microsoft 365 as `Microsoft.Office`, Adobe Creative Cloud) are found and installed the same way; no licence key passes through DMS.
  - winget payloads (install and uninstall, all three builders and `PackageUninstallService`) carry `scope` and an optional exact `version` from the install args (`PackagePayloadBuilder::wingetOptions`).
- Import from a download URL (`PackageUrlImportService`, job `ImportPackageFromUrlJob`):
  - `GET|POST /admin/packages/import-url` (packages.write; start throttled) -> `RemoteArtifactService::downloadToFile` (every redirect checked, private/link-local addresses refused, connection pinned, `dms.max_package_artifact_kb`) into `package-imports/<id>/`; `InstallerInspector` recognises MSI, Inno Setup, NSIS, WiX Burn and Squirrel from the bytes (nothing is run) and suggests silent switches. ZIP and non-installers are refused.
  - `GET .../import-url/{id}/status` (JSON), `POST .../{id}/confirm` (`name`, `version`, `publisher`, `silent_args` required for an unrecognised EXE, optional detection) -> an `msi` or `exe` package whose file is stored like an upload (`uploaded://package-artifacts/...`, `signature_metadata.imported_from`), so PCs download it from DMS. `POST .../{id}/discard`. The import lives one day in the cache and belongs to the admin who started it. Audit `package.import.started|created`.

### 1.7 Policies and Catalog
- `GET /admin/policies` -> list policies
- `GET /admin/policy-categories` -> category management page
- `GET /admin/policies/{policyId}` -> policy detail
- `POST /admin/policies` -> create policy
- `GET /admin/catalog` -> policy catalog presets
- `POST /admin/policies/catalog` -> create preset
- `PATCH /admin/policies/catalog/{catalogKey}` -> update preset
- `DELETE /admin/policies/catalog/{catalogKey}` -> delete preset
- `POST /admin/policies/categories` -> create category
- `PATCH /admin/policies/categories` -> update category
- `DELETE /admin/policies/categories` -> delete category
- `PATCH /admin/policies/{policyId}` -> update policy (`priority` 0-1000, default 50: when two DMS policies on one PC set the same registry value differently the higher priority wins; the agent's `PolicyPrecedence` leaves the losing rule alone at apply time and in drift checks, equal priorities stay a reported conflict). A changed priority queues the policy's active versions again for every assignment, because the PCs learn it from the signed `apply_policy` payload (`policy_priority`).
- `DELETE /admin/policies/{policyId}` -> delete policy
- `POST /admin/policies/{policyId}/versions` -> create policy version
- `PATCH /admin/policies/{policyId}/versions/{versionId}` -> update policy version
- `POST /admin/policies/{policyId}/versions/{versionId}/assignments` -> assign a version. `target_type`: `device` | `group` (`target_id`), `ou` (`target_id` = directory OU: DMS keeps one dynamic device group per OU, `device_groups.system_kind = ou_target`, rule `ou within <path>`, and assigns the version to it; its rule cannot be edited), `directory_group` (`target_id`) or `directory_user` (`target_username`): per-person policies in `user_policy_assignments`. A version for people may only contain HKCU registry rules (`UserPolicyDelivery::assertAssignable`). `DELETE .../user-assignments/{assignmentId}` removes a per-person assignment (values already written stay in the profiles).
- Per-person delivery (`App\Services\Policies\UserPolicyDelivery`): agent 1.9.0 posts the signed-in domain accounts (`POST /api/v1/device/signed-in-users`, `accounts[]` = `DOMAIN\user`, at most 50, names only, when they change and every 30 minutes). Each account is matched to an active directory person (the DMS-managed AD account with that sAMAccountName, else the same user name); their groups (nested) give the versions; an `apply_policy` job with `user_scope.accounts` is queued for the PC when the set of accounts for a version changes (`device_user_policy_deliveries`), and `GET /device/policies` lists those versions so drift checks keep them. The agent applies the rules only to those people's loaded hives and refuses any rule that is not an HKCU registry rule. Audit `policy.user_scope.delivered`, `policy.user_assignment.create.web|delete.web`.
- `DELETE /admin/policies/{policyId}/versions/{versionId}` -> delete policy version
- `POST /admin/policies/{policyId}/versions/{versionId}/assignments` -> assign policy version
- `DELETE /admin/policies/{policyId}/versions/{versionId}/assignments/{assignmentId}` -> remove policy assignment
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/request` -> confirm a privileged version with your own password (`policies.write` + `policies.privileged_execute`, `reason` and `confirm_password` required): the request is recorded and approved in your name in one step and the version can be sent at once
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/approve` -> confirm an open request (created automatically by the API or a catalog preset) for the exact content (`policies.privileged_execute`, `reason` and `confirm_password` required; the author or requester may do it)
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/reject` -> reject it (`policies.privileged_execute`, reason required)
- `POST /admin/policies/{policyId}/versions/{versionId}/privileged/cancel` -> emergency cancel: cancel every queued or undelivered `apply_policy` job of the version and revoke its approval (`policies.privileged_execute`, reason required)

Continuous enforcement (agent 1.9.0+, `Dms.Agent.Core.Policies`):
- When a device applies a policy version (`apply_policy` with `policy_version_id`), the agent keeps the server-signed command exactly as it arrived (`PolicyEnforcementStore`, one `SignedStateFile` per version under the agent security directory); a cleanup command for the version removes it. Nothing written locally is ever enforced: every read re-verifies signature, payload hash, device and age (`DMS_POLICY_ENFORCEMENT_MAX_AGE_DAYS`, default 180; older copies are dropped until the server sends the policy again).
- `PolicyDriftMonitor` runs every `DMS_POLICY_DRIFT_INTERVAL_MINUTES` (default 30, at least 5, 0 = off). It asks `GET /api/v1/device/policies` which versions are still assigned and drops the others (offline: keeps them), checks the rules without changing anything, sets drifted rules back when their type is safe to repeat (`registry`, `windows_update`, `firewall`, `dns`, `time`, `device_control`, `remote_desktop`; off with `DMS_POLICY_DRIFT_REMEDIATE=false`), checks again, and posts `POST /api/v1/device/compliance-report` when the state changed or something was repaired (`details.source = drift_monitor`, `drifted`, `repaired`, `still_drifted`).
- Two stored policies that set the same registry value differently would undo each other at every run: such values are reported as `conflicts` and never repaired until one policy is changed or removed on the server.
- Checked but never changed: `local_group`, `bitlocker`, `network_adapter`, and audit-mode rules. Never run by the monitor at all: `command`, `scheduled_task`, `uwf`, `reboot_restore_mode`, `workstation_protection`, `app_control`, `baseline_profile`.
- Per-user registry rules (`HKCU\…`): the agent runs as SYSTEM, so such a rule is applied to the hive of every signed-in person (`HKEY_USERS\<SID>` of local, domain and Entra ID accounts), not to SYSTEM's own hive. Nobody signed in is not an error; people who sign in later get it at the next drift check. Profiles that are not loaded are never touched (DMS does not load another person's `NTUSER.DAT`).

Privileged execution (commands run as SYSTEM):
- A policy version is **privileged** when any apply or removal rule can run a free-form command: `command`, `scheduled_task` with a command, script or process steps and `reboot_command` of `reboot_restore_mode`/`uwf`, anything nested in a `baseline_profile`, or an unknown rule type carrying `command`/`script`. It is **vetted** when every command text is exactly one DMS ships in the catalog (SHA-256 of the normalized text; an edit makes it privileged). Everything else is **standard**.
- Writing or editing privileged rules (pages, API, catalog presets) needs the `policies.privileged_execute` permission. Ordinary policy admins still use vetted presets and every non-command rule type.
- A privileged version is sent to devices (assign, reconcile, re-run, removal, Jobs page, API) only while an approval (confirmed with an administrator's own password) of its exact content is valid. The approval is stored in `approval_requests` (`request_type = policy_privileged_exec`) with a SHA-256 of the apply and removal rules, a reason, and an expiry (`DMS_POLICY_PRIVILEGED_APPROVAL_DAYS`, default 7, counted until the first dispatch). The author may confirm; there is no second-person rule (the old `DMS_POLICY_PRIVILEGED_REQUIRE_SECOND_PERSON` setting is gone). A wrong password changes nothing and is audited (`policy.privileged.denied`; `.confirmed` on success).
- Delivery check (`PrivilegedExecutionService::blockDelivery`, at every check-in): a command in an apply_policy payload must be shipped text, a command of the job's version, or DMS's own dispatch form of that version (`PolicyDispatchService::dispatchRules`: scheduled-task quotes escaped as `\"`, the steps built from reboot-restore options); otherwise the run is cancelled (`payload_not_in_version`). A version without privileged commands needs no approval.
- Removal rules: a `command` rule has no automatic removal (only `remove_rules` the version defines run); `reboot_restore_mode` removal rules are sent as they are unless another active policy of the device has a rule of the same type; a `device_control` rule is undone key by key (`PolicyRemovalRuleBuilder::deviceControlReverseConfig`: each storage class it names becomes `allow`, `deny_all` false, each device installation list it sets `[]`, `layered` false), all removal rules of the version are merged into one and keys another active policy of the device sets are left out; a `windows_update` rule is undone with active hours 8 to 17 (Windows default; the value a person chose before is not remembered) plus `registry` `ensure: absent` for each Windows Update policy value it wrote (AUOptions, NoAutoRebootWithLoggedOnUsers, deferrals, WSUS values), values another active windows_update policy writes are kept, and the pre-0.11.1 stored removal (forced `update_source: microsoft`) is ignored; a `firewall` rule is undone by deleting the named rules it added (`ensure: absent`, never a name another active policy adds) with the state of another active firewall policy or `on` (removal never turns the firewall off). The agent deletes a named firewall rule before adding it (netsh `add rule` duplicated it on every re-apply); names, ports, protocol, profile and program are validated without quotes before netsh. Publish New Version starts with the policy's latest rule type and config (not prefilled when the page would show it redacted), else the catalog preset of the same slug, else "Choose a rule type" (`PolicyRuleTypes::FORM_TYPES` is the one list for the form and its validation). Removing the last `app_control` policy of a device queues `app_control_remove` (priority 190); registry removals delete the value except for the Windows values in `PolicyRemovalRuleBuilder::REGISTRY_WINDOWS_DEFAULTS` (USBSTOR, AppIDSvc start type, Winlogon Shell, CachedLogonsCount, EnableLUA, fDenyTSConnections, ClearPageFileAtShutdown), which get their Windows default.
- Built-in presets tested on a Windows lab PC (2026-12-08): every preset except DNS/IPv4 static (example addresses), UWF, Workstation Protection and App Control enforce was applied and removed through DMS.
- Reconcile (after an assignment is removed, a group changes, ...) does not queue a version again while a queued job of the same version, priority and rules waits for every device of the target. Removing an assignment cancels the waiting apply runs of that version on the device (`last_error` says why), unless the device still gets the version through a group.
- A privileged version may not be assigned to more devices than `DMS_POLICY_PRIVILEGED_MAX_DEVICES` (default 25) unless "I confirm this wide scope" is ticked.
- Command text is limited to 15000 characters, may not hold NUL or control characters, and a `command` rule has a time limit (30 to 3600 seconds, default 10 minutes on the agent; the process tree is killed when it passes).
- Command text on pages, in audit rows and in stored job results is masked (`-Password x`, `password=`, `/p:`, `ConvertTo-SecureString '...'`, bearer tokens, URL credentials). The signed job payload keeps the real command.
- Audit actions: `policy.privileged.classification_changed`, `.approval_requested`, `.approved`, `.rejected`, `.approval_refused`, `.approval_invalidated`, `.approval_expired`, `.dispatch`, `.dispatch_blocked`, `.cancelled`, `.write_denied`.
- Upgrade: versions already assigned or sent before this release keep working through a grandfathered approval (until they are edited); versions never used need an approval for their first dispatch.

Supported policy rule types in current controller validation:
- `firewall`
- `remote_desktop` (`enabled` default true, `allow_from` default `["localsubnet"]`: 1 to 32 entries of `localsubnet`, an IPv4/IPv6 address, a CIDR block with prefix at least 1 or an a-b range; `any` and /0 are refused). The agent sets `fDenyTSConnections` and adds or updates two inbound Windows Firewall rules, "DMS Remote Desktop (TCP-In)" and "(UDP-In)", for the RDP port the PC really uses (`WinStations\RDP-Tcp\PortNumber`, default 3389), all profiles, only from `allow_from`. It reports a Group Policy that turns Remote Desktop off (Terminal Services policy value `fDenyTSConnections=1`) as non-compliant instead of fighting it. `enabled: false` turns Remote Desktop off and deletes both rules; removing an enable policy queues exactly that. The drift monitor checks and repairs it (Remote Desktop off again, a DMS rule deleted); a DMS rule disabled by hand is not detected (netsh output is localized), the next apply sets it back. The catalog preset "Enable Remote Desktop" uses this type since 0.12.1 (before, it only set the registry value, so a PC on a Public network listened on 3389 while Windows Firewall dropped every connection).
- `dns`
- `network_adapter`
- `registry`
- `bitlocker`
- `local_group`
- `windows_update`
- `scheduled_task`
- `command`
- `baseline_profile`
- `reboot_restore_mode`
- `uwf`
- `workstation_protection` (configuration only: it never changes the freeze or thaw mode of a device that already has one; see 1.12)

### 1.8 Jobs and Operations
- `GET /admin/jobs` -> list jobs
- `GET /admin/jobs/{jobId}` -> job detail
- `POST /admin/jobs` -> create/queue job
- `POST /admin/jobs/{jobId}/rerun` -> rerun whole job (refused for Workstation Protection jobs)
- `POST /admin/job-runs/{runId}/rerun` -> rerun specific run (refused for Workstation Protection jobs)
- `POST /admin/jobs/store-clear` -> snapshot and clear job history
- `POST /admin/ops/settings` -> update runtime controls
- `POST /admin/ops/rotate-signing-key` -> rotate command signing key

Supported UI job types in current validation:
- `install_package`
- `uninstall_package`
- `install_msi`
- `install_exe`
- `install_custom`
- `install_archive`
- `uninstall_msi`
- `uninstall_exe`
- `uninstall_archive`
- `apply_policy`
- `run_command`
- `create_snapshot`
- `restore_snapshot`
- `update_agent`
- `uninstall_agent`
- `reconcile_software_inventory`

Command jobs (`run_command`) run their script with the agent's rights (SYSTEM) and need the admin's own password (`App\Services\Jobs\PrivilegedJobApproval`; no second person):
- Every new `run_command` job, whatever creates it (Jobs page, `POST /api/v1/admin/jobs`, a remediation rollback, autonomous response, a re-run), is created with status `awaiting_approval` (model hook on `DmsJob`, the safety net). The Jobs page (with `confirm_password`) and the API (with `confirm_password` and `reason`) create the job held and release it in the same request with an approval recorded in the admin's name, so it is queued at once; a wrong password creates nothing. Check-in never hands a held job out, and for a queued `run_command` job it also checks that an approved request exists for the exact content hash (job type, target, payload); a job changed after approval is not delivered.
- Writing one by hand needs `policies.privileged_execute` , a reason (`approval_reason` on the form, `reason` in the API body; 403 `privileged_permission_required`, 422 `reason_required`) and the admin's own password (`confirm_password`), which records an approved `approval_requests` row (`request_type=job_privileged_exec`). An API request without `confirm_password` leaves the job held.
- `POST /admin/jobs/{id}/request-approval` and `POST /admin/jobs/{id}/decide`, and `POST /api/v1/admin/jobs/{id}/decide` (`decision=approve|reject`, `reason`, and `confirm_password` for approve; `policies.privileged_execute`) confirm a held job (also one automation, AI or a rollback created). The creator may confirm. Approve queues the job; refuse cancels it and its runs.
- A held job not confirmed within `policies.privileged.job_approval_ttl_hours` (24) expires with the job and its runs (housekeeping, counter `approval_expired`).
- Job Detail shows the script with passwords and tokens masked; audit rows (`job.create.web`, `job.create`, `job.privileged.confirmed|denied|approved|rejected|expired`) never contain the unmasked script.
- The agent's own gate stays: `run_command` runs only where a signed agent policy enables it and only for allowlisted script hashes.

Protection job types (`protection_*`, `power_action`, `notify_users`, `wake_on_lan`) are not in this list. They cannot be created here or through `POST /api/v1/admin/jobs` (`403 protection_job_type_reserved`):
use Workstation Protection (1.12), so that permissions, approvals and audit apply. The Jobs page and Job Detail show no Re-run button for a protection job, and the two re-run routes above refuse it with the error "Workstation Protection jobs cannot be re-run here. Send the action again from Workstation Protection, where its permissions and approvals apply." (`freeze/docs/IMPLEMENTATION_STATUS.md`, finding S-1). Job Detail and `GET /api/v1/admin/jobs` show the console password hash in the payload of a `protection_set_local_password` job as `[redacted]` (finding S-2).

Job housekeeping (`App\Services\Jobs\JobHousekeeping`, command `dms:jobs:housekeeping` every 15 minutes) makes sure no job stays open forever. Each closed run gets `finished_at` and the reason in `last_error`:
- Deleting a device (both the admin force delete and the purge after a successful agent uninstall) cancels the jobs that only waited for that device; jobs with other devices are rolled up from their remaining runs.
- Open runs of devices that no longer exist, and waiting runs of a job already cancelled or expired -> `cancelled`.
- Runs still `pending` after their job's `expires_at` (check-in never hands them out) -> `expired`.
- Runs `acked` or `running` with no result after `jobs.stale_running_hours` (control-plane setting, default 24, 1 to 720) -> `expired`. A real result the device sends later directly still replaces it (a late result delivered through a branch relay is ignored).
- Jobs `queued` or `running` with no runs at all, older than one hour -> `cancelled`. Jobs waiting for approval are left alone.
- Workstation Protection commands are excluded: `ProtectionCommandService::expireStale()` owns them.
Check-in never hands out a run whose job is `cancelled` or `expired`. Job status roll-up: any open run -> `queued`; any failed -> `failed`; all success -> `success`; otherwise `expired` or `cancelled`. The Jobs page keeps the stored status of a job without runs.

### 1.9 Agent Delivery
- `GET /admin/agent` -> agent delivery page
- `POST /admin/agent/releases` -> upload release artifact
- `POST /admin/agent/releases/autobuild` -> build release from repo (the version must be at least `AgentVersionGuard::SOURCE_FEATURE_LEVEL`, 1.10.0, the highest minimum agent any feature needs; the form suggests one patch above the newest release)
- `POST /admin/agent/releases/{releaseId}/activate` -> activate release
- `DELETE /admin/agent/releases/{releaseId}` -> delete release
- `POST /admin/agent/releases/generate` -> generate signed installer URL/script
- `POST /admin/agent/push-update` -> push update job
- `POST /admin/agent/test-connectivity` -> test API connectivity for installer path
- `POST /admin/agent/backend/start` -> start optional local backend helper
- `GET /admin/agent/backend/status` -> backend helper status

### 1.10 Docs, Notes, Profile, Settings, RBAC, Audit
- Languages: every admin page is available in English and Turkish (Profile > Language, kept per user and in the session). `ApplyLocalizedUiStrings` translates the rendered HTML with `App\Support\UiTextLocalizer` and the phrase dictionaries `backend/lang/tr/runtime.php` (navigation and common words) and `lang/tr/runtime/*.php` (`pages.php`, `docs.php`, `messages.php` generated from translation rounds; `manual.php` maintained by hand): English phrase => Turkish, `#` for a number (`#1`, `#2` reorder). Whole text first, then the number template, then the longest phrases at word boundaries, but only when nothing English is left over (otherwise the text stays English rather than half-translated: "Taşı to Open", a translated word inside a person's name); a text made of parts joined by " · ", " | ", " - ", " — " or ": " (a page title and the organisation name, a label and a value) is translated part by part, each whole or not at all. Laravel's validation messages come from `lang/tr/validation.php`; code, `pre`, form fields and scripts are not translated, except script string literals that are exactly a known phrase. `tests/Feature/Web/TurkishCoverageTest.php` renders every admin page and fails on English left over; `DMS_I18N_REPORT=<file.json> php artisan test --filter=TurkishCoverageTest` lists the missing phrases with their pages.
- `GET /admin/getting-started` -> the Getting started checklist (`App\Services\Setup\GettingStartedGuide`): 16 steps in four parts, each `{key, done, optional, skipped, managed, detail}` read from the real state. `GET /admin/getting-started/go/{step}` remembers the step in the session (the layout then shows a "Back to Getting started" bar) and redirects to its page; `POST /admin/getting-started/leave` closes that bar. `POST /admin/getting-started/steps/{step}/skip|unskip` and `POST /admin/getting-started/production` (`ready=1|0`, refused while a required step is missing) need `settings.manage` and are audited (`setup.step.skipped|unskipped`, `setup.production_ready.confirmed|withdrawn`). `POST /admin/getting-started/banner` (`hidden=1|0`) hides or shows the Overview banner for the signed-in admin. Stored in control-plane settings `onboarding.skipped`, `onboarding.production_ready` and `users.onboarding.<id>`.
- `GET /admin/docs` -> docs page
- `GET /admin/notes` -> notes page
- `POST /admin/notes` -> create note
- `PATCH /admin/notes/{noteId}` -> update note
- `DELETE /admin/notes/{noteId}` -> delete note
- `GET /admin/profile` -> profile page
- `POST /admin/profile` -> update profile
- `POST /admin/profile/mfa/setup` -> generate MFA setup
- `POST /admin/profile/mfa/enable` -> enable MFA
- `POST /admin/profile/mfa/disable` -> disable MFA
- `GET /admin/settings` -> settings page
- `GET /admin/settings/organization` -> organisation basics. The **Time zone** (`org.timezone`) is the application time zone: it is applied at start-up, so every date and time DMS shows, schedules and stores in local terms uses it.
- `GET /admin/security-hardening` -> security command center
- `GET /admin/security-command-center` -> alias of security command center
- `GET /admin/settings/branding` -> branding settings page
- `POST /admin/settings/branding` -> update branding
- `POST /admin/settings/signature-bypass` -> update signature bypass policy
- `POST /admin/settings/auth-policy` -> update auth hardening policy
- `POST /admin/settings/https-app-url` -> update HTTPS application URL
- `POST /admin/settings/environment-posture` -> update environment posture
- `GET /admin/access` -> access control page
- `POST /admin/access/users` -> create staff user
- `POST /admin/access/roles` -> create role
- `PATCH /admin/access/roles/{roleId}/permissions` -> update role permissions
- `DELETE /admin/access/roles/{roleId}` -> delete role
- `PATCH /admin/access/users/{userId}/roles` -> assign user roles
- `GET /admin/audit` -> audit log page (filters `action` (contains), `user`, `from`, `to` (YYYY-MM-DD); actors shown by name; a page past the end says so)
- `GET /admin/intelligence/health` -> fleet health overview
- `GET /admin/intelligence/risk` -> risk dashboard
- `GET /admin/intelligence/incidents` -> incident explorer
- `GET /admin/intelligence/assistant` -> assistant workspace (answers are written in English whatever the page language; the headings and labels around them are translated; a suggested question is sent in the page language)
- `POST /admin/intelligence/autonomous/policies` and `PATCH .../policies/{id}` -> autonomous response policies; a `group` or `device` scope must name an existing group or device UUID of this organisation (otherwise a `scope_id` validation error), `global` takes no ID
- Public request form (`/helpdesk/request/{token}`): rate limited per IP, with a hidden honeypot field and a minimum fill time of about 2 seconds; a form sent faster is refused with "Your request was not sent. Please send it again." and keeps what was typed
- `GET /admin/intelligence/remediation` -> remediation queue
- `GET /admin/intelligence/approvals` -> approval center
- `GET /admin/intelligence/actions` -> remediation action history
- `GET /admin/intelligence/autonomy` -> autonomy policy page
- `GET /admin/intelligence/tuning` -> 301 redirect to Autonomy (the tuning page was removed; no tuning is implemented)

### 1.11 Signed/External Downloads
- `GET /agent/releases/{releaseId}/download` -> signed agent release download
- `GET /agent/releases/{releaseId}/install-script` -> signed installer script
- `GET /agent/releases/{releaseId}/install-launcher` -> signed installer launcher
- `GET /packages/files/{packageFileId}/download` -> signed package file download
- `GET /packages/files/{packageFileId}/download-public` -> public package file download

### 1.12 Workstation Protection (DMS Freeze)
Source: `backend/routes/web.php` (`admin.protection.*`), `backend/app/Http/Controllers/Web/Protection/*`.
Every route carries a `permission:protection.*` slug. Pages need `protection.view`; actions need the permission of the action
(`protection.operate`, `.manage`, `.recovery`, `.releases`). The REST equivalent is documented in `freeze/docs/api/DMS_PROTECTION_API.md`.
- `GET /admin/protection` -> overview: devices per protection status, engine versions, upcoming maintenance, latest commands and events
- `GET /admin/protection/devices` -> protected devices list (status tabs, filters, sorting, bulk actions) (`protection.view`)
- `GET /admin/protection/devices/{deviceId}` -> one device: report, volumes, overlay, errors, events, command history, recovery code form and "Forget stored key"
- `POST /admin/protection/devices/{deviceId}/recovery-key/forget` -> forget the stored recovery key of a device, so that the next key its engine delivers is stored as a first key (`protection.recovery`, a reason of 5 to 500 characters, audited; offered and allowed only after a `recovery_key_refused` event, see `freeze/docs/RECOVERY_GUIDE.md` R9)
- `GET /admin/protection/groups` and `GET /admin/protection/groups/{groupId}` -> status per group and actions on group members
- `GET /admin/protection/policies` -> protection policies (`workstation_protection` rules); `POST /admin/protection/policies/validate` checks a configuration without saving (`protection.manage`)
- `GET /admin/protection/volumes` -> restore-on-restart per volume (changes need `protection.manage`)
- `GET /admin/protection/persistent-storage` -> persistent spaces (the current engine build refuses non-empty lists)
- `GET /admin/protection/schedules` (tabs: schedules, history, blackouts, now) -> maintenance schedules; `GET .../schedules/create`, `POST .../schedules`, `GET|PUT|DELETE .../schedules/{id}`, `POST .../schedules/{id}/toggle`, `POST .../schedules/preview`, `POST|PUT|DELETE .../blackouts` (`protection.manage`)
- `GET /admin/protection/events` -> protection events with filters and a daily trend
- `GET /admin/protection/recovery` -> key coverage, approvals inbox, issued codes; `POST /admin/protection/recovery/response` -> recovery code response, shown once (`protection.recovery`, throttled; emergency recovery needs the admin's own password in `confirm_password` and the code is issued at once, audited; no second person)
- `GET /admin/protection/releases` -> engine releases (there is no driver release); `POST .../releases`, `PATCH|DELETE .../releases/{id}`, `POST .../releases/{id}/activate|retire` (`protection.releases`)
- `POST /admin/protection/releases/build` -> build the engine on this server now (`protection.releases`, throttled 6 per 10 minutes). With a running scheduler it is queued for the next minute; without one it builds during the request. `GET /admin/protection/releases/build-status` (`protection.view`) -> JSON `{status, version, message}` that the page polls while it builds. Releases have an `origin`: `upload`, `registered` or `server_build`.
- `GET /admin/protection/reports` -> maintenance and command outcomes, attention counts
- `GET /admin/protection/settings` -> limits, thresholds and the console password; `POST .../settings`, `POST|DELETE .../settings/local-password` (`protection.manage`)
- `POST /admin/protection/actions` -> start an action on selected devices (runs at once, or opens a review); `GET|POST /admin/protection/actions/review/{token}` -> review (device count, impact, reason) and confirm
- `GET /admin/protection/batches/{batchId}` -> everything one request created; `POST .../commands/{id}/cancel`; `POST .../approvals/{id}/approve|reject` (approve needs the admin's own password)
- `GET /admin/protection/readiness` -> Native readiness: ten criteria measured from this installation's records (PCs converted, freeze and thaw cycles, uninstall and recovery-boot tests, HTTPS, errors) with Met or Not yet and the evidence (`protection.view`). DMS never removes the "experimental" label by itself.
- Hooks into existing pages: a Workstation Protection card on Device Detail, and a "discarded at restart" warning on Job Detail.

### 1.13 Group Policy (Samba AD)
Source: `backend/routes/group-policy.php` (`admin.gpo.*`), `backend/app/Http/Controllers/Web/GroupPolicy/*`, `backend/app/Services/GroupPolicy/*`, `backend/config/gpo.php`.
The module exists only while an enabled `samba_ad` integration exists (middleware `module.gpo`): otherwise the menu, help and settings links are hidden, every route answers 404 and `dms:gpo:tick` only cancels waiting Group Policy jobs. Pages need `gpo.view`; every change needs `gpo.manage` (throttled 20/min; setup and bulk PC jobs 5/min). Every change is written to `gpo_changes` (pending before it runs, then succeeded or failed, before/after, no secrets) and to the audit log as `gpo.<action>`.
- `GET /admin/group-policy` -> GPOs with status, version, links, applied PCs and conflict warnings; `POST .../gpos` create; `POST .../gpos/{guid}/rename|status|delete` (delete takes a `samba-tool gpo backup` first and needs the typed name). Default Domain Policy and Default Domain Controllers Policy are read-only.
- `POST /admin/group-policy/gpos/{guid}/copy` (`name`) -> a new, unlinked GPO with the registry settings DMS can edit (create + load); security settings, scripts and other non-registry parts are not copied and the message says how many were left out. Allowed for built-in GPOs too (they are only read).
- `GET /admin/group-policy/gpos/{guid}` -> GPO detail (tabs Settings, Links, Status, History, PCs); `POST .../gpos/{guid}/settings` saves added, changed and removed entries (refused when the GPO `versionNumber` changed since the page was read; never uses `--replace`); `POST .../gpos/{guid}/settings/read` re-reads them from the domain.
- `GET /admin/group-policy/containers` ("Organisation", `?ou=<DN>` selects an OU, `?ou=unplaced` the computers in no OU) -> OU tree (`OuTree`: PCs per OU with their DMS device and online state, link counts) and the selected OU with its links and the GPOs that reach it in precedence order (enforced from the domain down, then the OU itself up to the domain or the first OU that blocks inheritance; turned-off links left out); `POST .../containers/ou/rename` and `.../containers/ou/move` rename or move an OU with its contents (`samba-tool ou rename|move`; never the Domain Controllers OU, "DMS Service Accounts" or the managed OU; never into itself), `.../containers/ou/many` create up to 40 OUs from an indented outline (existing ones kept), `.../containers/gpos` create a GPO and link it to the container, `.../containers/computers/move` also takes `computers[]` (at most 25); `POST .../links` link, `.../links/update` enforce or disable, `.../links/move` link order, `.../links/delete` unlink, `.../containers/inheritance` block inheritance (refused on the Domain Controllers OU), `.../containers/ou` and `.../containers/ou/delete` create or delete an OU (only empty, never a protected one), `.../containers/computers/move`, `.../containers/jobs` refresh or report every PC in a container (at most 200).
- `GET /admin/group-policy/settings-list` -> built-in ready-made settings plus your own; `POST .../settings-list`, `.../settings-list/{id}`, `.../settings-list/{id}/delete`.
- ADMX templates (`App\Services\GroupPolicy\AdmxImporter`): `POST .../settings-list/admx` (`admx` file, optional `adml`) adds every policy value DMS can write (the policy's own value as Enabled/Disabled, and its boolean, decimal, text and enum elements; class Both gives a Computer and a User entry) to `gpo_catalog_entries` with `source = admx:<file>` and the category path; lists and multi-text are skipped; values already in the list are not added twice; re-importing a file replaces it; `POST .../settings-list/admx/delete` (`source`) removes a template. Parsed as data only (no DOCTYPE/entities, no network, 8 MB, 2500 entries). The editor shows them under "Imported Administrative Templates (ADMX)", one folding section per template category.
- Security filtering (`GpoFilters`): the GPO tab Filtering reads the GPO object's SDDL (`samba-tool dsacl get`); `POST .../gpos/{guid}/security-filter` (`sids[]`: domain security group SIDs and/or `S-1-5-11` Authenticated Users) adds `(A;CI;LCRPLORC;;;SID)(OA;CI;CR;edacfd8f-ffb3-11d1-b41d-00a0c968f939;;SID)` for new groups and removes the apply rule (only) of trustees no longer chosen (`dsacl set|delete`, rules built by DMS, checked by `SambaToolCommands::gpoFilterAcl`). Authenticated Users keep read access (MS16-072). Built-in groups (S-1-5-32) and built-in GPOs are refused; the result is read back and compared. SYSVOL folder permissions are not changed (Windows decides with the directory object; run `samba-tool ntacl sysvolreset` on the DC if GPMC reports a difference). History/audit action `security_filter`.
- WMI filters: `GET .../wmi-filters`, `POST .../wmi-filters` (`name`, `description`, `query[]`, `namespace[]`: up to 10 WQL `SELECT ... FROM` queries) adds an `msWMI-Som` object under `CN=SOM,CN=WMIPolicy,CN=System` (`msWMI-Parm2` in the GPMC format); `POST .../wmi-filters/{id}/delete` (refused while a GPO uses it); `POST .../gpos/{guid}/wmi-filter` (`filter_id` or empty) writes the GPO's `gPCWQLFilter` (`[domain;{id};0]`) as compare-and-swap. Actions `wmi_filter_create|delete|link`.
- Export/import (`GpoTransfer`): `GET .../gpos/{guid}/export` downloads `<name>.dms-gpo.json` (format `dms-gpo-export` v1: name, parts on/off, editable registry settings, WMI filter name and queries, security filter group names; no links); `POST .../import` (`name`, `kind` dms|registry_pol, `file`, `class` MACHINE|USER for Registry.pol, `with_filters`) creates a new GPO (never overwrites; a name in use is refused), loads the checked settings and, when asked, applies the security filter by group name (missing groups reported) and the WMI filter (created when missing). Registry.pol (`GpoRegistryPol`, PReg v1 from a GPMC backup) keeps REG_SZ/EXPAND_SZ/DWORD/QWORD and counts the rest as skipped.
- `GET /admin/group-policy/history` -> all changes; `GET /admin/group-policy/devices/{deviceId}` -> a PC's last report; `POST .../devices/{deviceId}/refresh` (`gpo_refresh`) and `.../report` (`gpo_report`).
- `GET /admin/group-policy/connection` (`gpo.manage`) -> Domain connection: `POST .../connection/host-key` reads the SSH host key, `.../connection/host-key/trust` pins it, `.../connection/setup` runs the automatic setup with the domain's built-in Administrator login (creates OU "DMS Service Accounts" and the Windows sign-in account with delegated rights over TLS, verifies the Administrator SID ends in -500, stores it encrypted). Parts: `signin` (`dms-signin`: create users, Reset Password, write `userAccountControl` and the marker attribute, by schema GUID, on user objects in the managed OU; removes the `GenericAll` and `CCDC` entries older setups granted with `samba-tool dsacl delete`, Samba 4.17+, else reports what to remove by hand), `lifecycle` (`dms-sync`, stored as `sync_bind_dn`: write `userAccountControl`, marker, `name`, `cn`, create/delete users and create OUs in the managed OU; no password rights), `gpo`, `password_policy` (global group `dms-password-policy` in the service OU, PSO "DMS OpenLDAP users" precedence 10 applied to it: complexity off, history 0, length 1, ages 0, lockout 10/30/30; `dms-signin` may write `member` of that group only; existing managed users are added; stored as `password_policy_group_dn`, so the Authentication Service adds new accounts before their first password), `restore_password_rules` (domain: complexity on, history 24, length 7, minimum age 1 day; maximum age unchanged). The domain-wide relaxation of older versions is no longer offered. `POST .../capability` checks that samba-tool works.
- Channel (Samba AD integration, "Where samba-tool runs"): `local` runs `samba-tool` on the DMS host (Docker image includes it; needs TCP 389 and 445 to the DC); `ssh` runs it on a Linux host with the Samba tools as a normal user (SFTP upload into a private temp folder, clean environment, removed afterwards; host key pinned as SHA-256). Rename, status and link order are written over LDAP with compare-and-swap, because samba-tool 4.19 cannot do them.
- Hooks into existing pages: a Group Policy card on Device Detail (applied and denied counts, last refresh, Refresh and Collect report) and DMS-policy/GPO conflicts on Policy Detail.
- Conflicts are scope-aware (`GpoConflictDetector` with `GpoScope` and `App\Services\Policies\PolicyScope`): `overlap` (the GPO reaches computers the DMS policy is assigned to; how many), `no_overlap` (same value, different PCs today; not counted on the GPO list), `user` (a user-side HKCU setting follows the person's OU), `unknown` (domain not readable). Policy Detail also lists registry values another DMS policy sets differently (`PolicyConflictDetector`), with the number of PCs that get both; the agent reports such values as conflicts and never flips them.
- Unlock per session (no stored Administrator password; `App\Services\GroupPolicy\GpoSessionUnlock`): when the connection has `gpo_admin_user` but no `gpo_admin_password`, management reports `locked` and every page shows an unlock form. `POST /admin/group-policy/unlock` (`gpo.manage`, 5/min) checks the password with one LDAP bind (`GpoLdapWriter::verifyLogin`) and keeps it encrypted in that person's server-side session for `gpo.unlock_minutes` (`DMS_GPO_UNLOCK_MINUTES`, default 15), bound to the person and the connection; `POST .../lock` forgets it. Scheduled tasks, queue workers and device requests never use an unlock, so work DMS does without a person (the offline domain join of Imaging) needs the stored password. The setup option "Do not store the password: unlock per session" (`gpo_per_session=1`) keeps only the user name; `POST .../connection/forget-admin-password` (`confirm=FORGET`, gpo.manage + settings.manage) removes a stored password. Audit: `gpo.unlock`, `gpo.unlock.failed`, `gpo.lock`, `gpo.admin_password.forgotten`; the password itself is never in a log, an audit row or the database.

### 1.13a Windows sign-in (identity)
Source: `backend/app/Services/Identity/Logon/*`, `backend/resources/views/admin/identity/logon/*`, `identity/auth-service`, `identity/logon-service`, `identity/credential-provider`, contract `docs/strategy/IDENTITY_LOGON_CONTRACT.md`.
- `GET/POST /admin/identity/logon/settings` (`identity.logon.view` / `identity.logon.manage`) -> selections and policies. **Sign-in availability** (`on_bridge_unavailable`): `deny` (default, strict online: the tile says the sign-in service is unavailable), `offline_grace` (native fallback only for a user DMS verified on that PC within `offline_grace_hours`, 1 to 720, default 24) and `native` (legacy, insecure; needs `confirm_insecure_native`). Local accounts (`.\name`, `COMPUTERNAME\name`) always sign in through Windows in every mode; password changes never fall back. The Configure job carries `on_bridge_unavailable` (legacy key; `deny` for `offline_grace`, so older software stays strict) plus `sign_in_availability` and `offline_grace_hours`; unknown values mean `deny`. `deny` does not stop Windows cached logons through the standard tile: use `university_only` and the GPO `CachedLogonsCount`.
- Samba AD connection (Integrations): `align_other_dcs`, `align_dcs` (other writable DCs that also receive the password and marker, best effort, parallel, `ad_replicas_ok` / `ad_replicas_failed` in the sign-in record) and `password_policy_group_dn` (new people are added to that group before their first password). The service pulls them from `LogonServiceManager::configForService()` as `samba.align_other_dcs`, `samba.align_dcs`, `samba.password_policy_group_dn`.
- Accounts: a new Samba AD account is created disabled and tagged `description=dms-provisioned`; an account that is disabled, tagged and has no marker is completed at the next sign-in, while any marker (`dms-off:`, `dms-pwd:`) or a missing tag keeps `ad_account_disabled`.

### 1.14 Imaging (golden Windows images)
Source: `backend/routes/imaging.php` (`admin.imaging.*`), `backend/app/Http/Controllers/Web/Imaging/*`, `backend/app/Services/Imaging/*`, `backend/config/imaging.php`.
Permissions: `imaging.view` (pages), `imaging.manage` (library changes, uploads, downloads), `imaging.deploy` (re-imaging, group images, USB kits) and `imaging.capture` (capture a reference PC). Every change is audited as `imaging.*`.
- `GET /admin/imaging` -> images with latest and approved version; `POST .../images` create; `POST .../images/{id}` rename; `POST .../images/{id}/delete` (only without versions).
- `GET /admin/imaging/images/{id}` -> versions; `POST .../images/{id}/versions` adds a version from a checked WIM (`source` = `<file id>:<image index>`; the edition must match the image's architecture); `POST .../versions/{id}` notes, pilot computers required (0 to 50), boot signer when unknown; `.../versions/{id}/attest` the admin confirms generalized / agent inside when the server could not read it (never overrides what it read); `.../versions/{id}/approve` (refused unless generalized and without an enrolled DMS agent; a sealed agent is allowed); `.../retire`; `.../delete` (draft or retired only; deletes the file when nothing else uses it).
- `GET /admin/imaging/boot` -> WinPE boot environments built by the customer with the ADK (`dmsfreeze recovery build-winpe`): `POST .../boot` from a checked boot.wim (installation type WindowsPE) and boot.sdi (`$SDI` header), with ADK version, boot signer and the storage/network drivers added; `.../boot/{id}/activate` (one active per architecture, the previous one is retired), `.../retire`, `.../delete` (not the active one).
- `GET /admin/imaging/drivers` -> driver packs (zip of INF folders; refused without an .inf or with unsafe paths) matched by manufacturer + model + optional SKU, with the models the agents report; `POST .../drivers`, `.../drivers/{id}/toggle`, `.../drivers/{id}/delete`.
- Uploads (JSON, resumable): `POST /admin/imaging/uploads` {kind: image|boot_wim|boot_sdi|driver_pack, file_name, size_bytes, fingerprint} starts or resumes (same person, name, size and fingerprint of the first MiB) and returns `chunk_bytes` (64 MiB, kept 1 MiB under PHP `post_max_size`); `PUT /admin/imaging/uploads/{id}` raw chunk with `Content-Range: bytes <start>-<end>/<total>` (strictly in order; a wrong offset answers 409 with `offset`); `GET .../uploads/{id}` state; `DELETE .../uploads/{id}` cancels. `POST /admin/imaging/files/register` moves a file copied to `storage/app/imaging/incoming/` into the library.
- After the last chunk the file is `hashing`: the server computes the SHA-256 of the file and of every 64 MiB chunk, reads the WIM header and XML (editions, build, architecture, size once applied; split WIMs refused) and, with `wimlib-imagex` (Docker image), the generalized state (`State.ini`), whether the DMS agent is inside and the boot signer (2011 or 2023 CA). Then `ready` or `failed` with the reason.
- `GET /admin/imaging/files/{id}/download` (`imaging.manage`) with HTTP Range; behind nginx with `DMS_IMAGING_X_ACCEL_PREFIX=/protected-imaging/` PHP only authorizes and nginx sends the file.
- Re-imaging (`imaging.deploy`): `GET /admin/imaging/versions/{id}/deploy` chooses PCs (approved versions only); `POST .../deploy/review` runs the per-PC checks and shows what will happen; `POST .../deploy` {device_ids[], reason, pilot, scheduled_at?, reinstall_engine (default on: the protection engine is installed again afterwards), confirm = `REIMAGE`} creates one deployment per eligible PC. Checks per PC: agent 1.8.0+, protection engine 0.7.0+, an active boot environment for the architecture, no other re-image or capture in progress, a computer name Windows accepts (1 to 15 letters, digits, dashes), and for a domain-joined PC a working offline domain join. A version that has not passed its pilot (`pilot_succeeded` < `pilot_required`) can only be deployed as a pilot, to at most `pilot_required` PCs.
- `GET /admin/imaging/deployments` (`imaging.view`) all re-images and captures with status; `GET .../deployments/{id}` timeline, jobs, runner result and error; `POST .../deployments/{id}/cancel` while queued, staging, staged, arming or armed (an armed PC gets `image_cancel`, which removes the one-time boot before it restarts).
- Statuses: `queued` -> `staging` (`image_stage`: image, WinPE and driver pack downloaded and imported by the engine) -> `staged` -> `arming` (`image_deploy`: personalization fetched, one-time WinPE boot armed, restart) -> `armed` -> `done` when the re-imaged Windows enrolls again with its rebind token and the runner result is reported. `failed`, `cancelled`, and `stalled` (armed for more than `imaging.stall_hours`, default 6, without coming back; enrolled but no result for 24 hours; a capture upload without progress for 2 days). A staged deployment with `scheduled_at` waits until then. Every transition only happens from the expected status (late or repeated job results and reports are ignored), arming re-checks that the version is still approved and not deleted (a WinPE retired by activating a newer one is fine), `dms:imaging:tick` fails deployments whose job could no longer arrive (queued over 1 hour, downloading over 3 days, arming over 12 hours) and re-tries staged ones that were not armed. A stalled deployment blocks new ones for that PC until an admin closes it (`POST .../deployments/{id}/cancel` closes enrolled, uploading and stalled deployments without contacting the PC). Cancelling an armed deployment keeps its rebind token valid until the PC confirmed the withdrawal, and refuses the personalization from then on. A PC needs a reported SMBIOS UUID to be re-imaged (the rebind token is bound to it). A version or boot environment used by an unfinished deployment, a usable kit or a pinned group image cannot be deleted. USB kits count every PC they enrolled (`imaging_kits.enrolled_count`) across configuration downloads.
- Setup checklist on `GET /admin/imaging` (`ImagingSetupGuide`): boot environment, image version, approval, PCs ready (agent and engine versions), pilot, domain join (optional), scheduler heartbeat (`dms:imaging:tick` in the last 15 minutes), disk space (twice the largest image, at least 20 GB), HTTPS and wimlib (optional), each with the page that fixes it.
- Capture (`imaging.capture`): `POST /admin/imaging/images/{id}/capture` {device_id, reason, confirm = `CAPTURE`} on the image page. The reference PC must not use Native Protection (a virtual machine is best) and must leave App Control lockdown first. `image_capture` stages WinPE, uninstalls the agent and engine, runs `sysprep /generalize /oobe`, captures C: in WinPE, re-enrolls with its rebind token and uploads the WIM in chunks; the server checks the SHA-256 the PC reported and adds a draft version marked generalized.
- Group images (`imaging.deploy`): `GET /admin/imaging/group-images` assignments with compliance per PC (from the registry marker `HKLM\SOFTWARE\DMS\Image` the agent reports); `POST .../group-images` {group_id, golden_image_id, pinned_version_id? (else the latest approved version that passed its pilot), auto_replace, replace_weekday? (0 = Sunday), replace_time? (HH:MM, server time zone), wave_size (1 to 100)}; `POST .../group-images/{id}/delete`. With auto replace, `dms:imaging:tick` re-images up to `wave_size` non-compliant PCs once a day in the hour after `replace_time` (on `replace_weekday`, if set).
- USB kits (`imaging.deploy`): `GET /admin/imaging/kits`; `POST .../kits` {golden_image_version_id, group_id, name, name_pattern (a prefix of up to 10 characters plus `{serial}`, `{mac}` or `{n:3}`, e.g. `LAB1-{n:3}`), max_uses (1 to 1000), days (1 to 30), unattended_wipe, domain_join}; `POST .../kits/{id}/configuration` downloads `dms-kit.json` (a new multi-use kit token each time, signed file links valid until the kit expires; treat it as a secret); `POST .../kits/{id}/revoke`; `GET .../kit-tool` downloads `New-DmsImagingKit.ps1`, which builds the stick on an admin PC with the Windows ADK. A PC imaged from a kit enrolls into the kit's group, and with domain join it receives `domain_join_odj`.
- Sealed agent (`imaging.view` to see, `imaging.deploy` to change): `GET /admin/imaging/sealed-agent` profiles; `POST .../sealed-agent` {name, group_id, max_uses (1 to 5000), days (1 to 730), domain_join, reuse_records} creates a profile with a multi-use image enrolment token (`purpose = seal`, scoped to the group, stored encrypted) and answers with the token and the install commands in the page (never in the session); `POST .../sealed-agent/{id}/token` shows it again (audited `imaging.seal.token_viewed`); `POST .../sealed-agent/{id}/revoke` stops every image that carries it; `POST .../sealed-agent/{id}/seal` {device_id, reason, confirm = `SEAL`} seals an enrolled reference PC (agent 1.8.1+) with job `agent_seal`. A fresh reference PC is installed sealed with `installer\windows-service-install.ps1 -Sealed -SealTokenFile <file> -ApiBaseUrl <url>`. Capture can keep a sealed agent in the image: `POST .../images/{id}/capture` with `seal_profile_id` (the token reaches the PC only in the one-time personalization). Versions record `agent_sealed`: an image with a sealed agent can be approved, one with an enrolled agent cannot; re-imaging with a sealed image needs engine 0.7.1+ (its runner removes the seal so DMS enrols the PC with its own token).
- `GET /admin/imaging/readiness` (`imaging.view`): the evidence that decides whether Imaging is still a pilot (active WinPE, an approved version that passed its pilot, a virtual and a physical PC re-imaged, an offline domain rejoin, a capture, a kit enrollment, fewer than 1 in 10 failures over at least 5 recent re-images, nothing stalled, HTTPS downloads).

### 1.15 Windows sign-in: account lifecycle (OpenLDAP to Samba AD)
Source: `backend/routes/identity-logon.php` (`admin.identity.logon.lifecycle*`), `backend/app/Http/Controllers/Web/Identity/AccountLifecycleController.php`, `backend/app/Services/Identity/Lifecycle/*`, table `directory_ad_accounts`.
Keeps the Samba AD accounts of the managed OU in line with the people the LDAP sync (`LdapSyncService`) read from OpenLDAP, so losing access in OpenLDAP also ends the standard Windows sign-in, the copy of the password in AD, Remote Desktop, file shares and Kerberos, not only the DMS tile.
- `GET /admin/identity/logon/lifecycle` (`identity.logon.view`): mode, last run and last preview (every account touched and why), accounts DMS knows (`?state=enabled|disabled|missing|deleted`, `?filter=problems`). `POST .../lifecycle` saves the settings, `.../lifecycle/preview` runs a preview, `.../lifecycle/run` runs now (`force=1` with `confirm=DISABLE` passes the safety limit); all three need `identity.logon.manage`. Settings live in `control_plane_settings` as `identity.lifecycle.*`; every change is audited as `identity.lifecycle.settings.updated`.
- Modes: `off`; `report` (default: every run is a preview, nothing changes in AD); `enforce`. `dms:identity:run-due` runs it every `interval_minutes` (default 15) and right after each successful sync, so the longest a leaver keeps Windows access is the sync interval plus this interval.
- What a run does (`AdAccountLifecycleService`): person `disabled`, `suspended` or `deleted` -> AD account disabled (`userAccountControl` ACCOUNTDISABLE) and its marker set to `dms-off:<unix time>`, optionally moved to a quarantine OU inside the managed OU (default `OU=Disabled by DMS`), and logged off (`power_action` logoff with `user`, only to agents 1.9.0+ where the person signed in with DMS in the last 12 hours); person active again -> an account DMS disabled is enabled again, moved back, and its marker set to `dms-pwd:reenabled` so the next DMS sign-in aligns the password afresh; deleted for `delete_after_days` (default 0 = never) -> the AD account DMS disabled is deleted (never files or profiles); a DMS-aligned account no person matches -> orphan, reported, or disabled after `orphan_grace_hours` with `orphan_action=disable`.
- Matching: by `objectGUID` once linked in `directory_ad_accounts` (so a rename in OpenLDAP keeps the same AD account), else by the sAMAccountName mapped exactly like the Authentication Service (`SamAccountName`, at most 20 characters, never renamed).
- Safety: nothing runs when the last sync of the OpenLDAP connection is missing, was stopped or is older than `max_sync_age_hours` (6); a run that would disable or delete more than `max(max_changes_per_run, max_percent_per_run % of enabled accounts)` (25, 10%) stops unless forced; an account someone else disabled is never enabled; every change is audited as `identity.ad_account.disable|enable|delete` and the run as `identity.lifecycle.run|preview`; a failing account is recorded (`last_error`) and the rest continue.
- Account: the Samba AD connection's `sync_bind_dn` / `sync_bind_password` (lifecycle account) when set, else the sign-in account (`bind_dn`). It needs write access to `userAccountControl` and the marker attribute in the managed OU, plus create/delete of user objects there when quarantine is used.
- Limits: an offline PC still accepts cached Windows credentials until it reaches a domain controller; Kerberos tickets already issued stay valid until they expire (10 hours by default). Limit `CachedLogonsCount` by Group Policy on shared PCs if that matters.

### 1.16 Windows sign-in: role rules (OU and security groups per role)
Source: `backend/routes/identity-logon.php` (`admin.identity.logon.roles*`), `backend/app/Http/Controllers/Web/Identity/RoleRulesController.php`, `backend/app/Services/Identity/Roles/{RoleRuleService,RolePlacement}.php`, tables `identity_role_rules`, `directory_ad_groups`, `directory_ad_group_members`, column `directory_ad_accounts.placed_ou_dn`.
Puts each person's Samba AD account in an OU inside the managed OU and in DMS security groups, from OpenLDAP data, so user GPOs can be linked per role (participants, hosts, staff) on the same PC.
- `GET /admin/identity/logon/roles` (`identity.logon.view`): rules in priority order with status (`active`, `needs_request`, `pending`, `rejected`, `off`), `?test=<username>` shows what the rules in effect give that person, `?edit=<id>` loads a rule into the form, plus the DMS groups and how many members DMS added. `POST .../roles`, `.../roles/{rule}`, `.../roles/{rule}/delete`, `.../roles/{rule}/request-approval` need `identity.logon.manage`; `POST .../roles/{rule}/decide` (`decision=approve|reject`, `reason`) needs `identity.roles.approve`.
- A rule: `conditions` {match all|any, up to 20 of attribute/op/value}, optional `exceptions` (any match skips the rule), `target_ou` (relative path such as `Participants/Team 1`, at most 5 levels, created inside the managed OU), `ad_groups` (up to 10 names, created as global security groups in `groups_ou`, default `OU=DMS Groups,<managed OU>`), `priority` (lowest first), `privileged`. Attributes: `group` (synced directory group, nested membership included), `username`, `department`, `title`, `location`, `employee_id`, `email`, `ou`, `attr.<name>` (extra attribute copied by the LDAP source). Ops: `equals`, `not_equals`, `contains`, `starts_with`, `in` (comma list), `has` (one value of a multi-valued attribute).
- Evaluation: the first matching rule with a target OU decides the OU; the groups of all matching rules are combined.
- Applied by the account lifecycle run (`AdAccountLifecycleService` -> `RolePlacement`), same preview/report/enforce modes: enabled accounts of active people (not in the quarantine OU, not changed by the lifecycle in the same run) are moved when they sit in the managed OU itself, in a rule's OU, or in `placed_ou_dn` (else reported as `placed_elsewhere`); missing groups are created; members are added; memberships DMS added (`directory_ad_group_members`) that no rule gives any more are removed. Members added by hand are never removed; groups and OUs are never deleted. Report kinds `place`, `group_add`, `group_remove`, `group_create`, `placed_elsewhere`; done counters `placed`, `group_added`, `group_removed`, `groups_created`. Its own limit (same numbers as the lifecycle limit) stops only the placement (`placement_aborted`); disabling leavers continues. Audit: `identity.role_rule.created|updated|deleted|approval_requested|approved|rejected|approval_refused`, `identity.ad_account.placed`, `identity.ad_group.created|member_added|member_removed`.
- Safety: built-in AD group names (Domain Admins, Administrators, Account Operators, Remote Desktop Users and the rest of `RoleRuleService::PROTECTED_GROUPS`) are refused. A rule is privileged when marked so, when a group name matches admin/operator/owner/root/sudo/privileg, or when a privileged rule already uses one of its groups (a non-privileged rule may not reuse it). A privileged rule must use match "all" with at least one `group` or `username` condition (equals/in/has), and is in effect only with an `approval_requests` row (`request_type=identity_role_rule`) approved for its exact `content_sha256` (conditions, exceptions, OU, groups, privileged flag) by someone who did not create, last change or request it; any such edit invalidates the approval and the next run removes the memberships it gave. Pending requests expire after 14 days.
- Rights: the automatic Samba setup (lifecycle part) creates `groups_ou` and grants `dms-sync` create-group and write-member there only (`SambaSetupService::groupAces`). Moves use the lifecycle rights on the managed OU (create/delete user, write name/cn, create OU).
- Limits: an account created at the first DMS sign-in starts in the managed OU and is moved at the next lifecycle run (at most `interval_minutes`, and right after each sync).

### 1.17 Directory sync from OpenLDAP: group types, lock, expiry, extra attributes
Source: `backend/app/Integrations/Connectors/LdapConnector.php`, `backend/app/Services/Identity/Sync/LdapSyncService.php`.
- `attr_group_member` takes several attributes (`member, uniqueMember, memberUid`). DN values resolve to people, computers and nested groups; plain values resolve to user names; the optional uniqueMember `#'…'B` suffix is removed. Groups with a `gidNumber` include the people whose primary `gidNumber` matches (posixGroup).
- `attr_locked` (default `pwdAccountLockedTime`): the value `000001010000Z` (administrator lock) makes the person `disabled` (`dms.disabled_reason=locked`); any other value is a temporary lockout, recorded as `dms.lock=lockout`, and does not disable.
- `attr_expires` (default `accountExpires`): AD FILETIME (0 and 9223372036854775807 = never), `shadowExpire` days, or generalized time. A past expiry makes the person `disabled` (`dms.disabled_reason=expired`); a future one is stored as `dms.expires_at`.
- `extra_attributes`: up to 20 attribute names copied into `custom_attributes` (multi-valued joined with ", "); names containing pass, pwd, secret, key, credential or hash are never requested. Shown on the person page and usable as `attr.<name>` in dynamic groups and role rules (case-insensitive name lookup).

### 1.18 Operations metrics (Prometheus)
Source: `backend/app/Http/Controllers/Ops/MetricsController.php`, route `ops.metrics`, config `dms.metrics.token` (`DMS_METRICS_TOKEN`).
- `GET /metrics` -> Prometheus text format 0.0.4. 404 while the token is empty; 401 without `Authorization: Bearer <token>`; throttled 60/min. Counts and timestamps across all organisations, never names, addresses or secrets.
- Gauges: `dms_up`, `dms_devices{state=total|online|unseen_7d}`, `dms_jobs{status}`, `dms_job_runs{status}`, `dms_approval_requests_pending{type}`, `dms_queue_failed_jobs`, `dms_backup_last_success_timestamp_seconds`, `dms_directory_sync_last_finished_timestamp_seconds{source}`, `dms_directory_sync_aborted{source}`, `dms_identity_lifecycle_last_finished_timestamp_seconds`, `dms_identity_lifecycle_aborted`, `dms_identity_lifecycle_placement_aborted`, `dms_audit_log_entries`, `dms_metrics_errors` (queries that failed during the scrape; the scrape itself never fails because of one).

### 1.19 Printing (pilot)
Source: `backend/routes/printing.php` (`admin.printing.*`), `backend/app/Http/Controllers/Web/Printing/*`, `backend/app/Services/Printing/*` (including `Server/`), `backend/app/Integrations/Connectors/{CupsConnector,SmbPrintServerConnector,PaperCutConnector}.php`, `agent/src/Dms.Agent.Core/Printing/*`. Contract: `docs/strategy/PRINTING.md`. Status: **pilot**. The backend and the agent are covered by automated tests with fakes. A real Samba print server and a live PaperCut server have **not** been tested end to end yet; do not treat them as verified.
- Off until an administrator turns it on (`printing.enabled`, Printing, Settings). While off, no `print_sync` job is created and every PC is shown as "refused: printing is off".
- Permissions: `printing.view` (look), `printing.manage` (printers, print servers, queues, settings), `printing.deploy` (who gets which printer, "Sync now"). Every change is audited (`printing.printer.*`, `printing.assignment.*`, `printing.queue.*`, `printing.settings.*`).
- Pages: `GET /admin/printing` (overview and setup checklist: turn on, add a print server, add printers, assign, check PCs; PaperCut card), `GET .../servers` (print servers and queue management), `GET .../printers` (list), `GET .../printers/new` and `.../printers/{id}/edit` (create, edit), `GET .../settings`. Actions: `POST .../printers`, `POST .../printers/{id}` (update), `POST .../printers/{id}/delete`, `POST .../printers/{id}/assignments` and `.../assignments/{assignmentId}/delete` (to a group or one PC), `POST .../devices/{deviceId}/sync` (sync now), `POST .../settings`. Panels on Device Detail and Group Detail show a PC's or group's printers and their state.
- Print servers are per-organization connectors (Integrations): `cups` (CUPS over IPP), `smb_print_server` (Samba with CUPS, or a Windows print server) and the optional `papercut`. A printer names its server explicitly; there is no "default server". DMS does not install or host a print server: it connects to the one the organization runs. Disabling a connector never removes printers from PCs. Deleting a connector that printers still use is refused.
- Printer kinds: `ipp` (`ipp://` or `ipps://`, Microsoft IPP Class Driver, the default and the only kind allowed when Windows protected print mode is on), `smb` (`\\server\queue`, a per-machine connection through `printui /ga`, shown after the next user sign-in), `tcpip` (direct port, the driver must already be in the Windows driver store).
- Queue management over SSH (needs `ssh_enabled` on the connector, a pinned host key SHA-256 and a key that DMS holds encrypted): import the queues the server already has (read only), create a queue, remove a queue. Only the fixed `lpstat` and `lpadmin` commands are built (`Server\LpadminCommands`); no free text reaches a shell. Create and remove need the administrator's password again, are audited and are kept in `print_server_changes`. DMS never uploads Windows drivers to a Samba server; the administrator does that with Windows Print Management.
- Sync engine: one `print_sync` job per PC carries the complete list of printers the PC should have (the union of its own and its groups' assignments). The desired hash is compared with the last applied hash. Every edit marks the affected PCs dirty; `dms:printing:tick` (every 5 minutes) also queues work for any PC whose desired hash differs, so group changes made anywhere (kit enrolment, check-in, decommission) are caught. A newer job supersedes waiting ones. A PC whose agent is older than 1.10.0, that is not Windows, or is being decommissioned is refused with the reason shown, and is picked up after an upgrade.
- Statuses per PC (`print_device_syncs.status`): `idle`, `queued`, `applied`, `partial`, `failed`, `refused`. Statuses per printer (`print_device_states`): `installed`, `pending_logon` (smb connection added, appears at the next sign-in), `refused_wpp` (Windows protected print mode blocks smb and tcpip), `conflict_existing` (a printer with that name exists that DMS did not create; it is never touched), `failed` (the message says why, for example "driver not installed"). Removal statuses: `removed`, `pending_removal_logon`, `failed`.
- Safety: DMS removes only printers it added (the agent keeps a signed ledger). `PointAndPrintGuard` refuses any policy, Group Policy entry or catalog entry that would let standard users install printer drivers or turn off print encryption (`NoWarningNoElevationOnInstall` other than 0, `UpdatePromptSettings` other than 0, `RestrictDriverInstallationToAdministrators` = 0, `RpcUseNamedPipeProtocol` other than 0, `RpcAuthnLevelPrivacyEnabled` = 0). Windows 11 with Samba: the answer is RPC over TCP or IPP, never the named-pipe workaround.
- Inventory: agent 1.10.0+ reports an inventory section `printers` (local printers, which ones DMS added, machine-wide connections, the Point and Print values, protected print mode). Weak values are flagged on Device Detail and never changed.
- PaperCut (optional, `papercut` connector, one per organization): DMS ships nothing of PaperCut. The administrator uploads the client folder of their own PaperCut server (`\\<server>\PCClient\win`) as a ZIP on the PaperCut client page, which checks it and makes the package; `print_sync` then writes the client's `config.properties` values (`server-name`, `server-ip`, `server-port`, nothing else). The connector is read only: server health, printers in error and a username check. It needs DMS's address in PaperCut's `auth.webservices.allowed-addresses`. With "PaperCut Print Deploy" as printer authority, DMS installs only the client settings and adds or removes no printer. **Not tested against a live PaperCut server.**
- Agent job `print_sync` (agent 1.10.0+) is listed in 5.2; it is created only by the Printing module and is refused by `POST /api/v1/admin/jobs` and the Jobs page (reserved type). Results are stored by `PrintResultIngestor`.
- Print profiles (0.13.0): `GET /admin/printing/profiles` (list, import), `.../profiles/new`, `.../profiles/{id}` (edit, who gets it, what the PCs report, tools). Actions (`printing.manage`): `POST .../profiles`, `.../profiles/{id}` (update), `.../profiles/{id}/delete`, `.../profiles/{id}/duplicate`, `GET .../profiles/{id}/export` (file `dms.print-profile.v1`), `POST .../profiles/import/preview` and `.../profiles/import` (plan first, then import; the profile starts turned off), `POST .../profiles/printers/quick-add` (add a printer by pasting its address), `.../profiles/tickets/upload` (PrintTicket XML, at most 256 KB, checked by `SafeXml`/`PrintTicketXml`), `.../profiles/capture` (read a printer's options from a PC). Actions (`printing.deploy`): `POST .../profiles/{id}/assignments`, `.../profiles/assignments` (profile chosen in the form, used by the group page), `.../profiles/{id}/assignments/{assignmentId}/delete`. A profile holds printers with settings per printer (colour, two-sided, paper size, orientation, collate, quality, pages per sheet, paper tray, paper type, up to 20 vendor options, an optional PrintTicket as the base), a default printer (`set_once` or `always`, set per person at sign-in), a PaperCut choice and a priority. Conflict rule: given to the PC before given through a group, then higher priority, then name; printers are the union, the settings of one printer come whole from the first profile that has it. Device Detail shows the profiles of the PC in that order, the settings per printer and their result; Group Detail lists the group's profiles with a quick assign. Giving a profile to a group of more than 25 PCs or deleting one that reaches more than 25 PCs asks for the password. Audited (`printing.profile.*`, `printing.ticket.uploaded`, `printing.capture.requested`). Contract: `docs/strategy/PRINTING.md`, "Print profiles". Printer settings, the default printer and reading options need agent 1.13.0 or newer; older agents get the printers only and the page says so.
- Agent job `print_capture` (agent 1.13.0+, read only, made only by the Printing module): the PC reads one installed printer's features and options, its current settings and its PrintTicket; the result is stored in `print_captures` (at most 100 features of 200 options) and fills the Advanced choices of the profile editor.
- PaperCut client page `GET /admin/printing/papercut-client`: upload the ZIP of the client folder of your own PaperCut server (DMS checks the MSI and the files next to it and makes the package), set the server address if the PCs must use another one, tick the groups that get the client.

### 1.20 Diagnose this PC and Health check
Source: `backend/routes/diagnostics.php`, `docs/DIAGNOSTICS.md`, `docs/HEALTH_CHECK.md`. Needs agent 1.14.0 or newer for the PC part.
- Diagnose this PC (Device Detail): `POST /admin/devices/{device}/diagnose` (`admin.devices.diagnose`, `devices.diagnose`, queues the read-only agent job `collect_diagnostics`), `GET /admin/devices/{device}/diagnose/status` (`admin.devices.diagnose.status`, `devices.read`, JSON). The result lists findings worst first with a next step; the last 10 per PC are kept. Without a usable agent or while the PC is offline the result is server-only and says why. Nothing on the PC is changed.
- Health check (Settings, Health check): `GET /admin/health-check` (`admin.health-check`), `POST .../health-check/settings` (`admin.health-check.settings`, chooses the test PC), `POST .../health-check/run` (`admin.health-check.run`, Run now), `GET .../health-check/status` (`admin.health-check.status`, JSON). All need `settings.manage`. It tests the server (database, pending migrations, scheduler and queue heartbeats, storage, command signing, agent release file, engine release, backups, disk) and one always-on test PC (online, answers a diagnostics job within 5 minutes, no critical findings). It runs daily at 04:10, once after an upgrade and on Run now; the last 20 runs are kept and the Overview shows an attention item on a failure or warning.
- Commands: `dms:health-check` and `dms:health:tick` (see 3).

### 1.21 Software usage
Source: `backend/routes/software-usage.php` (`admin.software-usage.*`), `docs/SOFTWARE_USAGE.md`. Menu: Software and updates, Software usage.
- Pages (`software_usage.view`): `GET /admin/software-usage` (licensed programs for 30, 90 or 365 days), `.../all` (all programs, with "Track as a licensed program"), `.../programs/{id}` (program detail), `.../export` (CSV). Actions (`software_usage.manage`): `GET .../programs/new`, `.../programs/{id}/edit`, `POST .../programs`, `.../programs/{id}` (update), `.../programs/{id}/delete`, `.../settings` (currency label). The PC page has a usage panel.
- Data comes from agent 1.14.0+: it notes once a minute which programs run in interactive sessions (no user names, command lines or window titles) and sends daily minutes and launches per program about once an hour to `POST /api/v1/device/usage-report` (device authentication). Kept 400 days; `dms:software-usage:prune` removes older rows.

### 1.22 Power schedules
Source: `backend/routes/power.php` (`admin.power.*`), `docs/POWER_SCHEDULES.md`. Menu: Devices, Power schedules.
- Pages: `GET /admin/power-schedules` (`power.view`), `.../{id}` (`power.view`, results per PC), `.../new` and `.../{id}/edit` (`power.manage`). Actions (`power.manage`): `POST /admin/power-schedules` (create), `.../{id}` (update), `.../{id}/toggle`, `.../{id}/delete`, `.../settings` (watts per PC, price, currency label), `.../{id}/run/{action}` (`shutdown` or `wake`: Run shutdown now, Wake now).
- A schedule has groups or PCs, weekdays, wake time, shutdown time, time zone and holidays. At shutdown time every online PC that is not busy (session in its room, maintenance window, update run, blackout) gets the normal power command; a PC with someone signed in is left on unless the box is unticked (then 0 to 30 warning minutes). At wake time offline PCs get Wake-on-LAN through another online PC on the same network. Each action runs once, at most 10 minutes late. Energy saved (last 30 days) is an estimate. Creating, enabling, Run shutdown now and Wake now ask for the password and are audited. Driven by `dms:power:tick` (every minute).

### 1.23 Room calendar
Source: `backend/routes/classroom.php` (`admin.classroom.calendar*`), `docs/ROOM_CALENDAR.md`. Menu: Rooms, Calendar.
- `GET /admin/classrooms/calendar` (week grid of every room or one room; `classroom.view`), `GET .../calendar/rooms/{roomId}.ics` (download one room's week; `classroom.view`), `POST .../calendar/book` (book a session as a one-time booked session; `classroom.manage`; an overlap in the same room is refused unless "Book anyway", a maintenance window gives a warning), `POST .../calendar/exam-profile` (create the standard strict profile; `classroom.manage`). Times use the organization time zone.

## 2. API Functions (`/api/v1`)
Source: `backend/routes/api.php`

### 2.1 Device and Auth Public Endpoints
- `POST /api/v1/auth/login` -> issue Sanctum token (expires after `auth.token_ttl_minutes`, default 8 h). Users with MFA must send `mfa_code` (TOTP or one-time recovery code); when `auth.require_mfa` is on, unenrolled users get 403 `mfa_enrollment_required`.
- `POST /api/v1/auth/tokens` -> named, scoped, expiring API token (re-enter `password` and `mfa_code`; `abilities` = permission slugs; never `platform.*`)
- `POST /api/v1/auth/logout-all` -> revoke every token of the caller
- `POST /api/v1/device/enroll` -> enroll endpoint and issue device identity. Token purposes: normal (single use, new device); `rebind` (Imaging: single use, bound to one device and the PC's SMBIOS UUID; the same device record comes back, its old identities and certificates are revoked and the local admin is handed to LAPS; a hardware mismatch is refused without using the token); `kit` (Imaging USB kit: up to `max_uses` new devices, each added to the kit's group); `seal` (sealed agent in a golden image: up to `max_uses` PCs, each added to the profile's group; with `reuse_records` a PC whose SMBIOS UUID and serial number match a device of that group that has been silent for 15 minutes takes that record back, with its old identities and certificates revoked; with `domain_join` a PC outside the domain gets `domain_join_odj`)
- Imaging (device-signed unless noted): `GET /api/v1/device/imaging/deployments/{id}/personalize` (once per deployment: unattend with computer name and offline domain join blob, rebind token, bootstrap, agent package link; never logged); `POST /api/v1/device/imaging/report` (the WinPE runner's result.json after re-enrollment); `POST /api/v1/device/imaging/deployments/{id}/capture` starts or resumes a capture upload {size_bytes, sha256}; `PUT` same path, raw chunk with `Content-Range` (throttle 600/min); `POST /api/v1/device/imaging/domain-join` (kit and sealed-image PCs, once per `domain_join_odj` job); `POST /api/v1/device/imaging/seal` (a reference PC with a waiting `agent_seal` job: the image token, once per job); `GET /api/v1/imaging/files/{id}/download` (relative signed URL bound to one deployment or kit, HTTP Range)
- `POST /api/v1/device/heartbeat` -> heartbeat/update liveness
- `POST /api/v1/device/checkin` -> poll for commands
- `GET /api/v1/device/keyset` -> fetch active + retiring signing keys
- `GET /api/v1/device/policies` -> fetch effective policies for device
- `POST /api/v1/device/job-ack` -> acknowledge command receipt
- `POST /api/v1/device/job-result` -> upload execution result
- `POST /api/v1/device/compliance-report` -> upload compliance report
- `POST /api/v1/device/usage-report` -> upload daily program usage minutes and launches (agent 1.14.0+, device authentication; see 1.21)
- `POST /api/v1/device/behavior-log` -> ingest behavioral telemetry events (logon/app launch/file access)
- `GET /api/v1/device/packages/{packageVersionId}/download-meta` -> fetch package metadata (URI/hash/size). Requires device request signing and the version must be assigned to the calling device (404 otherwise)

### 2.2 Authenticated API Endpoints (`auth:sanctum`)
- `GET /api/v1/auth/me` -> token identity
- `POST /api/v1/auth/logout` -> revoke current token

### 2.3 Authenticated Admin API (`/api/v1/admin`)
- Devices:
  - `GET /devices`
  - `GET /devices/{id}`
  - `PATCH /devices/{id}`
  - `POST /enrollment-tokens`
- Groups:
  - `GET /groups`
  - `POST /groups`
- Packages:
  - `GET /packages`
  - `POST /packages`
  - `POST /packages/{packageId}/versions`
- Policies:
  - `GET /policies`
  - `POST /policies`
  - `POST /policies/{policyId}/versions`
- Jobs:
  - `GET /jobs`
  - `POST /jobs`
- Audit:
  - `GET /audit-logs`

Each endpoint is permission-gated with middleware such as:
- `permission:devices.read`
- `permission:devices.write`
- `permission:groups.read`
- `permission:groups.write`
- `permission:packages.read`
- `permission:packages.write`
- `permission:policies.read`
- `permission:policies.write`
- `permission:jobs.read`
- `permission:jobs.write`
- `permission:audit.read`

### 2.4 Workstation Protection API (`/api/v1/protection`)
Source: `backend/routes/api.php` (the `/protection` group), `backend/app/Http/Controllers/Api/V1/Protection/*`. Full reference with request and response shapes: `freeze/docs/api/DMS_PROTECTION_API.md`.
Authentication is the Sanctum bearer token. Every route has a `permission:protection.*` slug (`view`, `operate`, `manage`, `recovery`, `releases`); `POST /commands` checks the permission of the action in the controller.
Errors use `{message, code, errors?, details?}`.
- Overview and reports: `GET /overview`, `GET /reports/summary`
- Devices, groups, volumes: `GET /devices`, `GET /devices/{deviceId}`, `GET /groups`, `GET /groups/{groupId}/devices`, `GET /volumes`, `GET /volumes/totals`, `GET /persistent-spaces`
- Events: `GET /events`, `GET /events/types`, `GET /events/trend`
- Policies: `GET /policies`, `POST /policies/validate` (checks a `workstation_protection` configuration without saving)
- Commands: `POST /commands` (one command per target device; actions `set_mode`, `configure`, `status`, `diagnostics`, `maintenance`, `maintenance_cancel`, `discard_maintenance`, `engine_install`, `engine_uninstall`, `set_local_password`, `power`, `notify`, `wake_on_lan`; the `Idempotency-Key` header is supported), `GET /commands`, `GET /commands/catalog`, `GET /commands/{commandId}`, `GET /command-batches/{batchId}`, `POST /commands/{commandId}/cancel`, `POST /approvals/{approvalId}/approve|reject`
- Maintenance: `GET|POST /schedules`, `POST /schedules/preview`, `GET|PUT|PATCH|DELETE /schedules/{id}`, `GET /schedules/{id}/executions`, `GET /maintenance-executions`, `GET|POST /blackouts`, `PUT|PATCH|DELETE /blackouts/{id}`
- Engine releases: `GET|POST /releases`, `PUT|PATCH|DELETE /releases/{id}`, `POST /releases/{id}/activate|retire|deploy` (deploy accepts `force` and `allow_downgrade`)
- Recovery: `POST /recovery/response` (throttled; returns the 10-digit code once), `POST /devices/{deviceId}/recovery-key/forget` (forgets the stored recovery key so the next key the engine delivers is stored; body `reason`, 5 to 500 characters; `409 recovery_key_unavailable` when no key is stored, `409 no_refused_recovery_key` when the device has not offered a different key), `GET /recovery/operations`, `GET /recovery/coverage`
- Settings: `GET|PUT|PATCH /settings`, `PUT|DELETE /settings/local-password`, `POST /settings/local-password/push`
- Device side (public group, device authentication): `POST /api/v1/device/checkin` and `/heartbeat` accept an optional `protection` object and answer with `protection_ack` (a recovery key that differs from the stored one is stored and acknowledged only when the request is signed with the device's key; otherwise it is refused, not acknowledged, and recorded as `recovery_key_refused`); `POST /api/v1/device/job-result` accepts `result.protection` and also answers with `protection_ack`; `GET /api/v1/protection/engine-releases/{releaseId}/download` streams an engine package and needs a relative signed URL.

## 3. Console/Artisan Functions
Source: `backend/routes/console.php`

- `php artisan inspire`
  - Prints an inspiring quote.
- `php artisan dms:keys:rotate {kid?}`
  - Rotates/activates the command-signing key.
- `php artisan dms:device-keys:renew {device_id?*} [--expired]`
  - Gives the request-signing keys of the named devices another year, or with `--expired` every unrevoked key whose end date has passed (both together: only the named devices' expired keys). Writes the audit entry `device.signing_key.renewed` for each key; keys without an end date are left alone.
  - A verified signed device request already renews its key (at most once a month), so this is for a device that sent no verified request for a year. Until its key is renewed, that device's requests are logged as legacy (default mode) or refused (`DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all`) with the reason `signing_key_expired`.
- `php artisan dms:behavior:dataset:backfill --days=30`
  - Rebuilds local AI training dataset JSONL from stored behavior logs.
- `php artisan dms:approvals:sweep`
  - Expires pending approval requests that crossed `expires_at` and reports SLA breaches.
- `php artisan dms:devices:decommission-run` (scheduled every minute)
  - Moves running "Remove from DMS and the domain" runs on: time-outs, and PCs that came back after a restart.
- `php artisan dms:protection:dispatch-maintenance [--now=<ISO-8601>] [--skip-housekeeping]`
  - Workstation Protection scheduler tick (every minute, without overlapping): opens due maintenance windows, dispatches them in concurrency-limited waves, ends finished windows, expires undelivered commands. Needs `php artisan schedule:run` to run every minute (or the Docker `scheduler` container, or the `dms-scheduler` supervisor program).
  - `--now` evaluates as of another instant (diagnostics: it dispatches real jobs). `--skip-housekeeping` skips the expiry of undelivered commands. Prints counters (windows opened, missed and ended, skipped, dispatched, failed, timed out, commands expired). While the jobs kill switch is on nothing is dispatched.
- `php artisan dms:protection:engine-build [--if-needed] [--force]`
  - Builds the protection engine from the shipped source (`../freeze` or `/var/www/freeze`, or `DMS_ENGINE_BUILD_SOURCE_PATH`) with the .NET SDK, signs the DMS programs, registers it for every organization that does not have that version yet and activates it unless an uploaded package is active. `--if-needed` (scheduled every minute) does nothing when every organization has the version or a failure is less than six hours old; `--force` rebuilds and re-registers. Needs about 200 MB free disk space and network access to nuget.org on the first build.
- `php artisan dms:protection:prune-events [--days=N]`
  - Deletes protection events and finished maintenance runs older than the retention (`--days`, default the setting `protection.events.retention_days`, 365). Commands and audit logs are kept. Scheduled daily at 03:15.
- `php artisan dms:intelligence:prune [--days=N]`
  - Deletes endpoint-intelligence history older than the retention (`--days`, default `DMS_INTELLIGENCE_HISTORY_DAYS`, 30): health snapshots, health and risk scores and feature snapshots. Every check-in adds a row to each, so without this the database grows without limit. The newest row of each PC is always kept. Findings, incidents, decisions and audit logs are not touched. Scheduled daily at 03:20.
  - Only the newest health snapshot of a PC keeps the full raw telemetry (inventory, event and process lists, about 300 KB); older snapshots keep their metrics. On an existing server, run the command once after updating and then reclaim the space (SQLite: `VACUUM`; MySQL: `OPTIMIZE TABLE device_health_snapshots`).
- `php artisan dms:jobs:housekeeping`
  - Closes runs of deleted devices and of cancelled jobs, runs not picked up before their job expired, runs without an answer after `jobs.stale_running_hours` (default 24) and jobs left without runs (see 1.8). Prints what it closed. Scheduled every 15 minutes, without overlapping.
- `php artisan dms:imaging:process [--limit=3]`
  - Imaging (1.14): hashes and inspects complete uploads that no queue worker took (the `sync` queue, a stopped worker) and deletes uploads without progress for `imaging.abandon_after_hours` (48). Scheduled every minute, without overlapping.
- `php artisan dms:imaging:tick`
  - Imaging (1.14): starts staged re-images whose scheduled time came, marks armed re-images that did not come back within `imaging.stall_hours` (6) as stalled, and queues the scheduled replacements of group images. Scheduled every five minutes.
- `php artisan dms:identity:run-due`
  - Every minute: queues due local-admin password rotations, expires temporary admin grants, runs due directory syncs, then the account lifecycle (1.15) when its interval passed or a sync just succeeded.
- `php artisan dms:printing:tick`
  - Printing (1.19). Every 5 minutes, per organization: queues a `print_sync` for each PC whose desired printers differ from what was last applied (respecting back-off), re-checks refused PCs (for example after an agent upgrade) and refreshes the cached PaperCut status. Does nothing for an organization with printing off.
- `php artisan dms:gpo:tick`
  - Group Policy (1.13). While the module is off it cancels waiting `gpo_refresh` and `gpo_report` jobs and their runs. Otherwise it asks online, domain-joined PCs with agent 1.7.9 or later for a fresh report when theirs is older than `gpo.report_interval_hours` (default 24; 0 turns it off), at most 50 per run. Scheduled hourly.

- `php artisan dms:health-check [--trigger=manual|upgrade|daily]`
  - Runs the health check (1.20): server tests and the test PC. Scheduled daily at 04:10 (`--trigger=daily`); also started once after an upgrade.
- `php artisan dms:health:tick`
  - Health check (1.20). Every minute: starts a waiting run, finishes runs whose test PC answered or timed out and raises or clears the attention item.
- `php artisan dms:power:tick`
  - Power schedules (1.22). Every minute: queues the due shutdown and wake actions of enabled schedules, skips busy PCs and records results per PC.
- `php artisan dms:software-usage:prune [--days=400]`
  - Software usage (1.21). Deletes usage rows older than `--days` (default 400). Scheduled daily at 03:55.

## 4. Backend Script Functions
Source folder: `backend/scripts`

### 4.1 Backup/Restore and Build
- `backup.ps1` -> create backend backup archive
- `restore.ps1` -> restore from backup archive
- `build-agent.ps1` -> build/package agent artifacts
- `bootstrap-enable-remote-deploy.ps1` -> configure Windows host for remote deployment prerequisites

### 4.2 Debug/Utility Scripts
- `e2e-device-test.php` -> end-to-end device API flow checks
- `queue-one-run.php` -> enqueue one run for test/debug
- `queue-debug-runs.php` -> enqueue debug runs
- `requeue-run.php` -> requeue failed/pending run
- `inspect-run.php` -> inspect run payload/status
- `inspect-run-eloquent.php` -> inspect run via Eloquent
- `find-device-assignment.php` -> inspect policy/package assignment state
- `print-php-canonical.php` -> canonical JSON/hash diagnostic helper

### 4.3 Sample Payload Files
- `command-sample.json`
- `command-sample-new.json`
- `keyset-sample.json`
- `last-checkin.json`

## 5. Agent Runtime Functions
Primary sources:
- `agent/src/Dms.Agent.Service/Worker.cs`
- `agent/src/Dms.Agent.Core/Jobs/JobProcessor.cs`
- `agent/src/Dms.Agent.Core/Jobs/Handlers/Handlers.cs`
- `agent/src/Dms.Agent.Core/Transport/*`

### 5.1 Core Runtime
- Windows service worker loop for periodic check-in and execution
- Device enrollment bootstrap and identity persistence
- Signed command verification with replay protection
- ACK/result transport back to backend
- Compliance and inventory collection helpers

### 5.2 Supported Agent Job Handlers (active in JobProcessor)
- `install_package`
- `uninstall_package`
- `install_msi`
- `uninstall_msi`
- `install_exe`
- `uninstall_exe`
- `install_custom`
- `install_archive`
- `uninstall_archive`
- `reconcile_software_inventory`
- `apply_policy`
- `run_command`
- `create_snapshot`
- `restore_snapshot`
- `update_agent`
- `uninstall_agent`: always deletes the `DMSAgent-Watchdog` scheduled task; optional `remove_device_certificate` (removes only the `CN=<device id>` certificates and their DMS keys) and `restart_after_seconds` (30-600, restarts the PC after the clean-up).
- `install_package` / `uninstall_package` (winget): `winget_id`, optional `scope` (machine|user), `version` (install only), `source` (default `winget`), each checked against a strict pattern. winget.exe is found on PATH, else in the highest `Microsoft.DesktopAppInstaller_*_x64|arm64__8wekyb3d8bbwe` folder under Program Files\WindowsApps (the service runs as LocalSystem), else the user alias; missing: `winget_not_found`. Already installed (0x8A150061) and nothing newer (0x8A15002B) count as installed; an uninstall of an absent app (0x8A150014) succeeds with `already_absent`. The uninstall matches on the id alone (no `--source`/`--scope`). App Installer's winget is started in its own folder with its folder and the newest `Microsoft.VCLibs.140.00(.UWPDesktop)` folders of its architecture in front of PATH (otherwise 0xC0000135 on PCs without the Visual C++ Redistributable). `installer_type` (msi, msix, exe, ...) picks the installer of a package that offers several. A failure leaves `error` empty (winget prints its reason only in the PC's language), so the server names the exit code in `last_error` (`App\Services\Packages\WingetFailure`); an installer hash mismatch (0x8A150011: the publisher changed the file before the winget catalog was updated) and an unknown id (0x8A150014) are not retried automatically, other winget codes are. DMS never overrides the hash check; to install at once, add the publisher's installer as an MSI or EXE package.
- Uninstall verification (`UninstallVerification`): after a winget, EXE or MSI uninstall that reports success, the version's detection (sent with every uninstall) must stop finding the app within 2 minutes; otherwise the job fails with `still_installed`. A winget package can name the vendor's own silent uninstall in `uninstall_args.uninstall_command` (sent as `uninstall_exe`).
- `domain_leave`: payload `workgroup` (default `WORKGROUP`, 1-15 letters, digits, hyphens) and optional `expected_domain`. Refuses `state_conflict` (frozen), `is_domain_controller`, `domain_mismatch`; `NetUnjoinDomain` without disabling the AD account (no domain credentials; the server deletes the account), then the workgroup. Success `{previous_domain, workgroup, already_workgroup, restart_required, workgroup_set}`; errors `unjoin_failed` (`win32_error`), `join_state_unknown`, `invalid_request`. Not restarted by itself.
- `gpo_refresh` (agent 1.7.9+): `gpupdate.exe /target:computer /force /wait:600` with stdin closed (never restarts the PC), then a report. Not retried automatically. On a frozen PC the result carries the "discarded at restart" notice.
- `gpo_report` (agent 1.7.9+): `gpresult.exe /scope computer /x` (and `/scope user` for the signed-in domain user), parsed with DTD processing off; the server stores applied and denied GPOs with the reason (`gpo_device_reports`, `gpo_device_report_gpos`). Only for domain-joined PCs.
- Imaging (agent 1.8.0+, engine 0.7.0+; created only by the Imaging pages, never through the generic jobs API, never retried automatically): `image_stage` (resumable download with a SHA-256 per 64 MiB chunk, then `dmsfreeze recovery import-image` / `import-winpe`), `image_deploy` (fetch personalization, `recovery reimage --personalize`, restart), `image_capture` (stage WinPE, detached SYSTEM task: uninstall agent and engine, sysprep, `recovery arm-capture`, restart), `image_cancel` (remove the armed one-time boot), `domain_join_odj` (kit PCs: `djoin /requestODJ /loadfile <blob> /windowspath %SystemRoot% /localos` with the blob from the server, then restart). After re-imaging the bootstrap reinstalls the agent with the rebind token; the agent reports `\DMSRecovery\result.json` and uploads a capture from there. Inventory adds `smbios_uuid`, `system_sku` and `imaging` (the image marker).
- `print_sync` (agent 1.10.0+, Printing 1.19; created only by the Printing module, never through the generic jobs API, never retried automatically): payload is the complete desired list of printers (`ipp`, `smb`, `tcpip`) and the PaperCut client settings. The agent validates every entry (one bad entry rejects the whole job and changes nothing), adds what is missing, removes only printers it added (signed ledger under `ProgramData\DMS\Agent\state\printing`), reports a status per printer, and re-applies the stored state at service start (frozen PCs). Printer work runs through the shipped `dms-printing.ps1` with `-File`; Point and Print values are only read.
- `agent_seal` (agent 1.8.1+, Imaging): fetches the image token while still enrolled, answers, then removes its identity (keep-list: only the server address and relays, trust bundle, pinned trust store, keyset cache, integrity manifest and the engine folder stay; the device certificate and key go) and stays silent. A sealed agent (`%ProgramData%\DMS\seal.json` with the machine SID) sends nothing until the machine SID changed (sysprep /generalize) and setup's `ImageState` is complete; then it removes any leftover identity file, enrols with the image token and removes the seal. Service verbs: `Dms.Agent.Service.exe seal --token-file <file> [--api-base-url <url>]` (a never-enrolled install as administrator, or any install as SYSTEM), `unseal`, `seal-status` (JSON; the token is never printed).
- Protection job types (5.3): `protection_set_mode`, `protection_configure`, `protection_status`, `protection_diagnostics`, `protection_maintenance`, `protection_maintenance_cancel`, `protection_discard_maintenance`, `protection_engine_install`, `protection_engine_uninstall`, `protection_set_local_password`, `power_action`, `notify_users`, `wake_on_lan`

### 5.3 Workstation Protection (agent)
Source: `agent/src/Dms.Agent.Core/Protection/**`, `agent/src/Dms.Agent.Core/Jobs/Handlers/RebootRestoreProfiles.cs`. Contract: `freeze/docs/INTEGRATION_CONTRACT.md` section 4.
The agent talks to the DMS Freeze engine (Windows service `DmsFreeze`) over the named pipe `\\.\pipe\dms-freeze-v1` with the client SDK `Dms.Freeze.Client`. The agent runs as SYSTEM, and the engine trusts SYSTEM by identity.
- Protection job types: `protection_set_mode`, `protection_configure`, `protection_status`, `protection_diagnostics`; `protection_maintenance` (the maintenance orchestrator: preflight, notify, thaw, tasks, re-freeze, verify; its state is in `C:\ProgramData\DMS\Agent\state\maintenance`) and `protection_maintenance_cancel`; `protection_engine_install` and `protection_engine_uninstall`; `protection_set_local_password`; `power_action` (`restart`, `shutdown`, `logoff`, `lock`), `notify_users` and `wake_on_lan`. Maintenance tasks may be the software job types and `run_command`.
- Protection report: every check-in carries the optional `protection` object (the engine's report, or a read-only probe when the engine is not installed or not running). The server answers with `protection_ack`, and only then does the agent tell the engine to stop sending the recovery key and the acknowledged events. The agent signs its device requests with the key it registered at enrollment. The server relies on that signature before it replaces a stored recovery key by a different one; when it refuses a key, `protection_ack` carries no key id and the engine keeps offering it. Results of protection jobs carry a `protection` report taken after the operation.
- Idempotency: a repeated `command_id` returns the original outcome. The engine keeps its own replay cache; `power_action`, `notify_users`, `wake_on_lan`, `protection_engine_install` and `protection_engine_uninstall` also use a durable journal, `C:\ProgramData\DMS\Agent\state\commands\journal.json` (200 entries, two days).
- Minimum restart delay: every restart or shutdown the agent starts waits at least 10 seconds, whatever `delay_seconds` or `restart_delay_seconds` says (`power_action` results report `requested_delay_seconds`). A `force` inside the `restart` object of a job payload is ignored.
- `apply_policy` routes the `workstation_protection` rule to the engine's `configure`. It is configuration only: it never changes a requested mode and never restarts. It is refused, like every protection job, while `DMS_SIGNATURE_BYPASS` is on.
- `protection_engine_install` needs `version`, `artifact_url`, `sha256` and `size_bytes`, and takes an optional `allow_downgrade`. The agent downloads the release package, checks size and SHA-256, unpacks it in `C:\Program Files\DMS Agent\engine-staging\<guid>` (restricted to SYSTEM and Administrators), runs `installer\install-engine.ps1` and checks the engine's handshake. It is refused with `state_conflict` while the current session is protected, and for a version lower than the installed one unless `allow_downgrade` is true.
- `DMS_ALLOW_INSECURE_RECOVERY_KEY`: the engine's recovery key is withheld when the server address is plain `http` to another computer (the report carries `recovery_key: null` and a warning). Set it to `true` on the agent (a system environment variable; restart the agent service) to send the key anyway. Default: not set.
- `uninstall_agent` refusals: `state_conflict` while any volume is protected in the current session, or when the engine is installed but its state cannot be read; `invalid_request` for an unsafe `install_dir` or `data_dir`. It never deletes `C:\ProgramData\DMS\Freeze`.
- Software jobs, `run_command` and `update_agent` keep their behaviour. While the current session is protected and not in maintenance, their result carries `protection_notice` (`changes_discarded_on_restart`).
- One software job or maintenance task runs at a time; another software job gets the transient failure `E_TRANSIENT` and the server retries it. A command signed for another device is refused with `E_WRONG_DEVICE` (not acknowledged, not executed).
- The `reboot_restore_mode` profile `full_restore_fast` is the neutral name; the older name is still accepted.

## 6. Function Ownership Map
- Web/UI controllers:
  - `backend/app/Http/Controllers/Web/<Area>/*Controller.php` (Dashboard, Devices, Groups, Packages, Policies, Jobs, Agent, Access, Settings, Security, Profile, Saas, Docs, Notes, Audit; the former `AdminConsoleController` was split, see `docs/strategy/MODULES.md`)
  - shared helpers: `backend/app/Services/{Policies,Packages,Agent,Devices,Assets}/*`, `backend/app/Support/Admin/*`
  - `backend/app/Http/Controllers/Web/AdminAuthController.php`
- API controllers:
  - `backend/app/Http/Controllers/Api/V1/*`
- API route registry:
  - `backend/routes/api.php`
- Web route registry:
  - `backend/routes/web.php`
- Console route registry:
  - `backend/routes/console.php`
- Agent command execution:
  - `agent/src/Dms.Agent.Core/Jobs/JobProcessor.cs`
  - `agent/src/Dms.Agent.Core/Jobs/Handlers/Handlers.cs`
- Workstation Protection:
  - API controllers: `backend/app/Http/Controllers/Api/V1/Protection/*`; web controllers: `backend/app/Http/Controllers/Web/Protection/*`; views: `backend/resources/views/admin/protection/*`
  - Services and scheduler: `backend/app/Services/Protection/**`, `backend/app/Console/Commands/*Protection*.php`
  - AI actions and guard: `backend/app/Domain/Remediation/Protection*.php`, `backend/app/Domain/Common/DeviceProtectionFactsBuilder.php`
  - Agent: `agent/src/Dms.Agent.Core/Protection/**`
  - Engine, client SDK and console: `freeze/src/**` (see `freeze/README.md`)

## 7. Update Rule
When adding or changing any route/job type/script, update this file in the same PR so the functional inventory stays accurate.

## 8. AI/Intelligence Ops
- Assistant recommendations are generated from current endpoint intelligence context and optional OpenAI responses.
- Behavior telemetry ingestion endpoint:
  - `POST /api/v1/device/behavior-log`
  - Requires either `X-DMS-Behavior-Token` or a recent valid `checkin_id` fallback match.
- Dataset utility:
  - `php artisan dms:behavior:dataset:backfill --days=30`
  - Rebuilds `storage/app/behavior_models/datasets/latest.jsonl` from stored behavior logs.
- Approval hygiene utility:
  - `php artisan dms:approvals:sweep`
  - Expires stale pending approval requests and surfaces pending requests past SLA.

### 8.1 Workstation Protection and AI
Source: `backend/app/Domain/Remediation/ProtectionAiActions.php`, `ProtectionActionExecutor.php`, `ProtectionJobGuard.php`, `backend/app/Domain/Common/DeviceProtectionFactsBuilder.php`.
The assistant, the remediation planner and the autonomous response engine can propose exactly three protection actions. Their parameters are fixed in code and never taken from AI output.

| Action | What it sends to the device | Approvals |
|---|---|---|
| `protection_refresh_status` | `protection_status` (read-only report) | none beyond the plan step |
| `protection_collect_diagnostics` | `protection_diagnostics` (preflight checks, events, log tail; read-only) | none beyond the plan step |
| `protection_refreeze` | `protection_set_mode` frozen with restart `none` (frozen at the next restart; nothing is restarted) | An approved remediation plan, then a second approval of the command by a user with `protection.operate` |

- Never available to the AI: thaw in any variant, power actions, Wake-on-LAN, notifications, maintenance, configuration, engine install or uninstall, the console password, recovery codes. `ProtectionJobGuard` refuses protection job types and UWF, engine, disk and driver tooling on every generic remediation, rollback and autonomy path (`403 protection_job_type_reserved`).
- A re-freeze is proposed only for a device that is online, expected to be protected, reports `unprotected`, is not in maintenance or emergency recovery, and has no other open mode or maintenance command. The check is repeated when the plan is executed. The jobs kill switch blocks it.
- The autonomous engine treats the re-freeze as approval-required whatever the policy mode says. The generic approval endpoints refuse protection approvals (`409`): decide them on the Workstation Protection pages or with `POST /api/v1/protection/approvals/{id}/approve|reject`; approving asks the deciding admin for their own password (`confirm_password`), and the requester may approve.
- The assistant receives read-only protection facts. It must not call a device protected unless its status is exactly `protected`; a device that never reported is described as unknown.
- Risk signals (`RiskScoringService`): protection not enforced (expected protected, but unprotected or error for 240 minutes, higher after 1440), overlay critical or exhausted, `state_not_durable`, engine installed but unreachable, repeated maintenance failures, a restart pending for 1440 minutes. Thresholds: `DMS_PROTECTION_RISK_NOT_ENFORCED_AFTER_MINUTES` (240), `DMS_PROTECTION_RISK_NOT_ENFORCED_ESCALATE_AFTER_MINUTES` (1440), `DMS_PROTECTION_RISK_RESTART_PENDING_AFTER_MINUTES` (1440), `DMS_PROTECTION_RISK_MAINTENANCE_FAILURES` (2) and `DMS_PROTECTION_RISK_MAINTENANCE_WINDOW_DAYS` (14). The autonomous-response seeder maps each signal to the actions above.

## 9. How Core Modules Work (Examples)

### 9.1 Overview Dashboard
- Use it to see fleet health, rollout risk, and security posture first.
- Example:
  - A policy rollout creates failed jobs.
  - Open `Overview`, identify the spike, then move into `Jobs` or `Policies` to fix or remove the bad assignment.

### 9.2 Enroll Devices
- Before the first PC (Docs, Getting started, "Prepare the server before you enroll PCs"): finish the setup wizard, turn on HTTPS, check that the server certificate covers the address PCs use, build and activate an agent release on Agent delivery (`/admin/agent`, Build and Register), run Connectivity Test, and open TCP 443 from the PCs.
- Optional, after the first PCs are enrolled: printers. Docs, Getting started lists "Printing" as an optional step; set it up under Printing (1.19, runbook `docs/runbooks/operations.md` "Set up printing"). A PC receives printers only with agent 1.10.0 or newer, so build and activate an agent that new before you assign printers. PCs enrolled with a USB kit or a sealed image into a group now also receive that group's policies, packages and printers.
- Click One-Click Install Agent to generate a signed PowerShell script, then run it on Windows as Administrator.
- Over HTTPS with the DMS internal certificate, every install command (copy command, `.cmd` launcher, `.ps1` script, config file push) carries the DMS root certificate (public part only) and accepts the server only when its certificate chains to that root and names the address in the command (`App\Services\Agent\InstallerTls`). Nothing is added to the PC's certificate store. Generate commands again after re-issuing the issuing CA or the root.
- The address in the command must be in the server certificate (the agent refuses any other). When it is not, Agent Delivery and Enroll Devices show a red warning with the covered addresses. Fix: Settings > Certificates and trust, issue the server certificate with the address, run `sudo dmsctl reload-proxy`, then generate the command again.
- Example:
  - Onboard `LAB-PC-22`.
  - Open `Enroll Devices`, click One-Click Install Agent, run the script on the device, then add it to `Lab`.

### 9.3 Devices
- Use `Devices` and `Device Detail` to inspect inventory, network state, assignments, and one-off actions.
- Example:
  - A laptop is misbehaving after a rollout.
  - Open its detail page, review assignments, then reboot or remove the bad assignment only for that device.

### 9.4 Groups
- Groups are the main targeting layer for member devices, policy versions, and package deployments.
- Example:
  - Create `Lab - Floor 2`.
  - Add room devices, attach the kiosk lockdown bundle, then assign the required packages once for the whole lab.

### 9.5 Packages
- Create a package shell first, then create versions with detection rules and deploy those versions to devices or groups.
- Example:
  - Create `Notepad++`, add version `8.9.2`, then deploy it to the `Accounting` group from `Package Detail`.

### 9.6 Policies
- Policies are versioned rules that support assignment and cleanup.
- Example:
  - Assign `Disable Control Panel` to `Lab`.
  - When you remove the policy assignment, cleanup restores the Windows default behavior.

### 9.7 Network Policies
- Use `dns` and `network_adapter` rules for guided DNS and IPv4 management instead of raw command payloads.
- Example:
  - Set branch office DNS servers on the `Ethernet` adapter.
  - Later remove the policy so the adapter returns to automatic DNS or DHCP.

### 9.8 Jobs
- Every remote action becomes a job and device runs with statuses such as pending, running, acked, completed, or failed.
- Example:
  - Queue `run_command` with `hostname` against one endpoint.
  - Confirm the device ACKs the job and posts the final result.

### 9.8a Command integrity and offline job results

- Purpose: make sure a device only acts on content the server signed, and that a result is not lost when the device is offline.
- Command payload hash: enforced on the agent by default. `DMS_ALLOW_UNHASHED_PAYLOADS=true` is a lab-only opt-out (reported in the device check-in as `payload_hash_enforced=false`).
- Restore manifests (`reboot_restore_mode`): stored as a server-signed container and verified again at every start; unsigned, edited, expired or foreign files are refused and shown as `restore_last_apply_status = refused`. Re-apply the policy to the device to write a fresh container.
- Offline results: queued on the device (encrypted, capped at 500 results, 32 MB or 72 h, oldest dropped first and counted) and sent in order after reconnect. Repeated results are accepted once (`idempotency_key`); the answer to a repeat is `{"ok": true, "duplicate": true}`.
- Where to look: Devices > runtime diagnostics (`payload_hash_enforced`, `restore_last_apply_status`, `result_outbox_pending`, `result_outbox_dropped_total`); runbook "Agent integrity" in `docs/runbooks/operations.md`.

### 9.9 Agent Delivery
- Agent Delivery manages releases, installer generation, and fleet updates.
- Example:
  - Upload or autobuild release `1.10.1`, activate it, then push an update to a pilot group.

### 9.10 Behavior AI
- Behavior AI turns endpoint behavior logs into cases, recommendations, and model training workflows.
- Example:
  - A suspicious off-hours tool launch creates a case.
  - Review the case, approve the recommendation if valid, or dismiss it if it is expected activity.

### 9.11 Settings, Access, and Audit
- Settings define global safety rails, Access Control limits who can change what, and Audit Logs record important actions.
- Example:
  - Enable kill switch before maintenance, create a read-only helpdesk role, then verify later in Audit Logs who changed a policy.

### 9.12 Workstation Protection
- Use it to keep lab PCs in a known state: protected volumes return to their baseline at every restart. A device is shown as Protected only when its engine confirmed it.
- Example:
  - Deploy the engine to `Lab - Floor 2` (Protected Devices, Deploy engine), assign a `workstation_protection` policy, and restart the devices. Confirm they show Protected.
  - Install new software through a maintenance schedule: each device thaws, installs and is frozen again. A software job pushed to a protected device outside a window reports success and the change is gone after the next restart.

### 2.5 Application control (lockdown) API and jobs

- Policy versions (`POST /api/v1/admin/policies/{id}/versions`) accept rule types `app_control` and `device_control` (contract: `docs/strategy/APP_CONTROL_LOCKDOWN.md`). An `app_control` rule with `mode: enforce` is rejected (422) unless `config.approval.approval_id` is an approval recorded by the dashboard (approved by a human, bound to this exact content). Violations come back as `rules.N.config` errors.
- `POST /api/v1/admin/jobs` refuses `app_control_revert_to_audit`, `app_control_remove` and `app_control_report` (403 `lockdown_job_type_reserved`) and an `apply_policy` payload with an invalid lockdown rule (422 `lockdown_rule_invalid`). These jobs are created only from the dashboard (`/admin/lockdown`) by a signed-in person; there is no API that creates or decides an approval.
- Device side: `POST /api/v1/device/job-result` stores the agent's App Control report from `apply_policy` rule rows (`app_control_report`), `app_control_report` results and `details.app_control_report` of the kill switch and remove results.
