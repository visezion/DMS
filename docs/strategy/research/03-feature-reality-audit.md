# 03 - Feature Reality Audit (DMS admin dashboard)

Date: 2026-12-01. Read-only audit. Method: walked `backend/routes/web.php` and `routes/api.php`, the nav in `resources/views/components/admin-layout.blade.php` (lines ~495-700 desktop, ~895-1090 mobile, protection nav via `admin/protection/partials/nav`), controllers, domain modules, agent handlers (`agent/src/Dms.Agent.Core`), and docs. I did not execute the test suites; "tested" means a test file asserting the behaviour exists (`backend/tests/**`, `agent/src/Dms.Agent.Tests`, `freeze/tests`). `freeze/docs/IMPLEMENTATION_STATUS.md` and `KNOWN_LIMITATIONS.md` were used as the project's own admissions and cross-checked against code.

Classes: A end-to-end implemented and tested; B end-to-end implemented, untested (or tests not verified by me); C backend only (no agent support); D UI only / static / simulated / dead; E planned in docs only.

## 1. Summary (10 bullets)

1. The admin console is mostly honest. No `rand()`, seeded fake telemetry, fake progress bars or "coming soon" labels were found in admin views or controllers (the only `random_int` uses are the login captcha, `AdminAuthController.php:526-553`, and TOTP secrets, `TotpService.php:12`).
2. Core fleet management is real end to end: enroll, check-in, signed job envelopes, packages (winget/MSI/EXE/archive/custom install and uninstall), policies (12 rule types), groups, jobs, agent self-update and uninstall, snapshots. Agent handlers verified in `agent/src/Dms.Agent.Core/Jobs/Handlers/Handlers.cs` (job types at lines 217-6066).
2b. The agent registers 16 legacy job types plus about 14 protection job types (`Protection/Handlers/*.cs`); every admin job type the backend creates (install_*, uninstall_*, apply_policy, run_command, uninstall_agent) has a handler. No orphan job types found (a "C" class finding does not exist for jobs).
3. The headline product claim, reboot-to-restore, is not real on any machine yet. `freeze/docs/KNOWN_LIMITATIONS.md` section 1: the kernel driver is a never-loaded prototype, nothing validated on any Windows machine, only fakes. The UWF provider needs Enterprise/Education/IoT; Pro is refused (`edition_unsupported`). The `/admin/protection/*` pages are fully wired to this engine but control something that has never protected a device.
4. Confirmed placeholder: `/admin/intelligence/tuning` shows four hardcoded "tuning proposals" with status "review" and no controls behind them (`AdminEndpointIntelligenceController.php:629-634`). It sits in the nav.
5. Confirmed dead data: dashboard anomaly/remediation widgets read `BehaviorAnomalyCase`/`BehaviorRemediationExecution` tables that nothing in `app/` writes (`AdminConsoleController.php:106-195, 236`; only model relations reference them). They always show zero, and `behavior.baseline.enabled` defaults to false (line 140).
6. "AI" is mostly deterministic rules. Risk scoring is fixed-weight (`app/Domain/Risk/RiskScoringService.php:6`, no ML; the repo's own status doc agrees). The Assistant needs an OpenAI key and degrades to a rule-based fallback (`OpenAiChatClient.php:14-20`, `AssistantService::mergeWithFallbackAnswer`). The autonomous advisor ranks by a local score unless an HTTP endpoint is configured (`AutonomousAiAdvisor.php:14-28`). README promises "train/retrain, inference" behavior models; no such code exists.
7. Remote support is absent: `app/Domain/RemoteConnect/` and `views/admin/remote-connect/` are empty dirs, yet `devices.meshcentral_device_id` is still an editable field on the Devices page (`devices.blade.php:145`) that drives nothing.
8. Duplication is heavy in policy and AI-ops: multiple policy systems, three "autonomy" UIs, two aliases for one security page, and an empty legacy `deepfreeze` view folder.
9. Large vision areas do not exist: SSO/identity, patch management, classroom/lab control, network/infrastructure, ITSM, backup/DR, remote support (all 0-10 percent).
10. Engineering risk: a 10,443-line `AdminConsoleController` and a 6,000-line `Handlers.cs` carry most behaviour; the agent has 436 test methods but CI runs only the backend (`IMPLEMENTATION_STATUS.md` item 17).

## 2. Page / feature table

Shorthand: ACC = `backend/app/Http/Controllers/Web/AdminConsoleController.php`; EIC = `.../Web/AdminEndpointIntelligenceController.php`; H = `agent/src/Dms.Agent.Core/Jobs/Handlers/Handlers.cs`.

| Page (route) | Feature / control | Class | Evidence |
|---|---|---|---|
| Login `/admin/login`, MFA, signup | Password, captcha, lockout, TOTP MFA, signup (standalone only) | A | AdminAuthController; ProfileMfaManagementTest, RbacTest |
| Dashboard `/admin` | Device/job/compliance counts, 7-day job/enrollment/audit trends | B | ACC:56-135 real queries; DashboardOverviewTest exists |
| Dashboard | Behavior anomaly trend, recent anomaly cases, behavior remediation counters | D | ACC:106,173-195,236 read tables with no writer in `app/`; flag default false ACC:140 |
| Devices `/admin/devices`, detail, live poll | List, edit, delete, force-delete, live JSON poll | A/B | web.php:43-56; EndDeviceLifecycleE2ETest |
| Device detail | Reboot (admin password) | B | ACC:2328-2370 queues `run_command` with `shutdown.exe /r /t 0`; agent ScriptHandler H:4871. Uses the arbitrary-script path (hash allowlist), not a typed reboot job |
| Devices page | `meshcentral_device_id` field | D | devices.blade.php:145; DeviceAdminController; no feature consumes it |
| Device detail | Uninstall agent / package, remove policy assignment, re-enroll | A/B | H:6066 `uninstall_agent`; H:249 `uninstall_package` |
| Enroll Devices | Token, installer script, launcher | A | EnrollmentTest, AgentInstallerBundleTest |
| Assets overview / hardware / software / clients | Inventory views from telemetry | B | ACC:484+; agent DeviceInventoryCollector, `reconcile_software_inventory` H:4856. Read-only; no export, no lifecycle fields |
| Groups, detail, create | Static groups, members, bulk assign, policy/package assignment | A/B | PolicyAndSoftwareLifecycleTest; `device_groups.dynamic_rule` unused (IMPLEMENTATION_STATUS section 2) |
| Group detail | Apply kiosk lockdown bundle | A | ACC:1640; KioskLockdownBundleTest (baseline doc recorded 403 failures; re-run needed) |
| Packages, detail | Create package/version, hash from URI, deploy | A/B | agent install handlers H:217-802; signature stored, never verified (status item 9) |
| Policies, detail, categories, catalog | Versioned policies, apply/remove, presets | B | PolicyApplyHandler H:860; rule types H:922-933 |
| Policy rules `uwf`, `reboot_restore_mode` | Legacy UWF policy | B, flawed | `DeviceCheckinController::normalizeApplyPolicyUwfCompatibilityResult` rewrites failed to compliant by message substring (IMPLEMENTATION_STATUS item 1): simulated success risk |
| Jobs, detail | Create, rerun, store and clear, run history | A | WorkflowTest, JobsTenantIsolationTest |
| Jobs | Ops settings, kill switch, rotate signing key | A | KillSwitchToggleTest; `dms:keys:rotate` |
| Agent Delivery `/admin/agent` | Upload/autobuild release, activate, push update, connectivity test, start backend server | B | ACC:5483,5755; H:5671 `update_agent`. Hash check optional, no code-signing check (status item 15). "Start backend server" is a dev convenience that spawns a process from the UI |
| EI Health, device health, telemetry detail | Health scores | B | HealthScoringService; EndpointIntelligenceHealthViewTest |
| EI Risk, Incidents, timeline | Fixed-weight risk, correlation | B | RiskScoringService.php:6-30; EndpointIntelligenceTest. No ML |
| EI Assistant | Ask, recommendations | B, conditional | Needs `OPENAI_API_KEY` (config/services.php:35); otherwise rule fallback |
| EI Remediation, Approvals, Actions | Plan, validate, approve, execute, rollback | B | RemediationPlannerService, ActionCatalog, GuardrailService |
| EI Autonomy (legacy) | Autonomy policy save | B | AutonomyPolicyUpsertService |
| EI Autonomous decisions, policies, mappings, catalog | Decision engine and approval flow | B | AutonomousResponseApiTest; AutonomousResponseEngine |
| EI Autonomous Simulation | "Run Simulation" | A (honest dry run) | AdminAutonomousResponseController:190 sets simulation+dry_run; labelled |
| EI Engine / Rule Tuning | "Current tuning proposals" | D | EIC:629-634 hardcoded; tuning.blade.php:30-44; no action or persistence |
| EI Executive summary `/intelligence/executive/{device}` | Per-device summary | B, orphan | EIC:639; not in nav |
| Device agent autonomous loop | Local rules-file remediation | B, off by default | AutonomousRemediationLoop.cs:11-35 needs env `DMS_AUTONOMOUS_REMEDIATION=true` and a hand-written JSON file; no admin UI |
| Protection Overview, Devices, Device detail, Groups, Volumes, Persistent storage | Status, volumes, per-device state | A server-side / D versus a real engine | tests in backend/tests/Feature/Protection; data comes from agent reports, engine never validated on hardware (KNOWN_LIMITATIONS 1). Persistent spaces "do not exist yet" |
| Protection actions (set mode, configure, status, maintenance, power, notify, wake-on-LAN, native install) | Review/confirm/batch | B agent-side | Protection/Handlers/*.cs real, tested against fakes only (TEST_RESULTS.md); native driver actions need test-signing |
| Protection Schedules, blackouts | Maintenance windows | A | MaintenanceDispatcherTest, ProtectionWebSchedulesTest |
| Protection Recovery | Recovery response code, forget key | B | ProtectionWebRecoveryTest; depends on engine |
| Protection Releases, Settings, Reports, Events, Policies | Engine release catalog, local password, reports | A server-side | ProtectionWebReleasesTest, ProtectionWebSettingsTest; "there is no driver release" (FUNCTIONS_GUIDE:250) |
| Settings `/admin/settings` | Signature bypass, auth policy, https url, environment posture, EI toggle | A/B | ACC:7668,7773 |
| Security Hardening / Command Center | 12-control checklist from real settings | B | ACC:7084-7200; real, but every "Open Settings"/"Review .env" button goes to the same Settings page |
| Settings Branding | Logo/theme | B | settings-branding.blade.php |
| Access: users, roles, permissions | RBAC, staff, role perms | A | RbacTest |
| SaaS dashboard/tenants | Tenant CRUD, context switch | B, hidden by default | web.php `if (! $standaloneMode)`; 18 tenant tests skip in standalone mode |
| Audit | List, filter | B | hash chain written, never verified (status item 13) |
| Docs, Getting started, Notes, Profile | Help, notes CRUD | B | docs.blade.php (800 lines) |

## 3. Capability-area maturity

| Area | Maturity | Justification |
|---|---|---|
| Identity and SSO | 10% | Local users, RBAC, TOTP, lockout. No SAML/OIDC/LDAP/AD. MFA not applied to API token login (status item 12) |
| Endpoint / device mgmt | 65% | Enrollment, signed check-in, tags, delete/re-enroll, reboot, agent update. No dynamic groups, no scheduled jobs (`not_before` unused), no mTLS (status item 7) |
| Inventory | 45% | Hardware and software pages. No change history, export, licensing, peripherals |
| Protection and lockdown | 55% code / 15% proven | Kiosk lockdown bundles real (registry, shell, USB; Handlers executors). Protection stack coded but unproven |
| Reboot-to-restore | 35% code / under 5% verified | Full server+agent+engine exists; limitations doc: no hardware validation, UWF excludes Pro, driver unsigned and unloaded |
| Policy | 60% | 12 rule types (H:922-933), versions, apply/remove, catalog; multiple overlapping policy models |
| Software and patch | 50% software / 5% patch | Packages strong; `windows_update` rule only sets settings (H:928). No patch scan, rings, CVE feed |
| Remote support | 0% | Removed (commit `e59f827` per status doc); empty `RemoteConnect/` |
| Classroom / lab | 10% | Groups, kiosk bundle, wake-on-LAN/power/notify via protection jobs. No exam mode, screen view, teacher console |
| Security and compliance | 40% | Fixed-weight risk, findings, incidents, hardening checklist, compliance results. No benchmark packs, no vuln data, no export |
| Network / infrastructure | 5% | Only firewall/DNS/NIC rules on endpoints; no discovery |
| Assets and lifecycle | 15% | Serial/hostname only; no warranty, owner, location, retirement |
| ITSM / helpdesk | 0% | None (Notes are private admin notes) |
| Automation | 35% | Job queue, retries, kill switch, protection maintenance scheduler, approval-gated autonomous response. No generic scheduler/workflow |
| AI | 25% | LLM only with API key, rule fallback; deterministic scoring; no learning |
| Backup / DR | 5% | Server `backup.ps1` only; reboot-to-restore explicitly "not backup" |
| Settings and integrations | 40% | Branding, auth policy, HTTPS URL, ops. No webhooks, SMTP, SIEM, API-key UI |

## 4. Placeholder / simulated findings (must-fix)

1. Engine/Rule Tuning page: hardcoded proposals with fake "review" status. `EIC:629-634`, `tuning.blade.php:30-44`. Remove from nav or build real tuning (persisted proposals, accept/reject, measured effect).
2. Dashboard behavior-anomaly and behavior-remediation widgets: tables never populated; permanently empty. `ACC:106-195,236`. Remove or reconnect to the incident/risk pipeline.
3. Legacy `uwf` rule result rewriting: failed converted to compliant by message match (`DeviceCheckinController` ~lines 645-741 per `freeze/docs/IMPLEMENTATION_STATUS.md` item 1; line numbers not re-verified). Simulated success; stop normalising and show "unsupported edition" honestly.
4. `meshcentral_device_id` editable field with no feature. `devices.blade.php:145`. Remove.
5. Protection pages imply device protection that is unproven. Add a persistent honest banner when the engine/provider is unvalidated (KNOWN_LIMITATIONS section 1); gate Freeze actions accordingly; hide native-driver controls unless test-signing detected. (Coordinate with the agent restyling Protection pages.)
6. AI-labelled features without a model: Assistant, "AI / Behavior Center" (README), autonomous advisor. Show a "rule-based mode" badge when no API key or driver is `local`. `OpenAiChatClient.php:14`, `AutonomousAiAdvisor.php:14-40`.
7. Security Hardening action buttons all link to the same Settings page and `.env` items cannot be changed in the UI (`ACC:7100-7200`). Label as read-only checks.
8. "Start backend server" button on Agent page (`ACC:5483`) is a dev-only process spawn exposed to `jobs.write` users; hide in production.
9. Executive summary route has no nav entry (orphan). Link from device pages or delete.
10. Agent stubs: `Enrollment/EnrollmentPlaceholders.cs`, `Security/Placeholders.cs` are empty class declarations; `Dms.Agent.UiController` has no sources; `PolicyEngine` dead (status doc item 3).

## 5. Duplication and navigation

- Policy systems: versioned `policies`; `catalog` presets; legacy `autonomy` policies (`/intelligence/autonomy`); `autonomous` policies (`/intelligence/autonomous/policies`); protection policies (`/protection/policies`) plus the `workstation_protection` rule; plus legacy `uwf`/`reboot_restore_mode` rules. Merge the two autonomy ones; retire legacy UWF rules once Protection is validated.
- Reboot-to-restore exists twice: legacy UWF policy rule (`H:932-933`, `Jobs/Handlers/RebootRestoreProfiles.cs`) and DMS Freeze `workstation_protection`. `views/admin/endpoint-intelligence/deepfreeze/partials/` is empty (dead leftover).
- Security posture: `/admin/security-hardening` and `/admin/security-command-center` map to the same method (`web.php`); plus risk dashboard and Settings.
- AI/remediation: Remediation, Actions, Approvals, Autonomy, Decisions, Policies, Mappings, Catalog, Simulation, Tuning are 10 nav items (`admin-layout.blade.php:545-620`) for one pipeline. Approvals exist twice (EI approvals and protection approvals).
- Nav is duplicated for desktop (~495-700) and mobile (~895-1090) in a 1,100-line layout, the Protection nav is a separate partial, and the "Agent Delivery" link is shown under the `protection.view` check (layout ~line 637) though routes require `jobs.write` (web.php agent group). Inconsistent permissions.
- Two surfaces: web actions in ACC versus `routes/api.php` admin endpoints; groups/packages/policies admin API untested (status doc).
- Strays: `backend/tmp_check_job_state.php`, `backend/agent-backend/`.

## 6. Docs vs reality

| Claim | Where | Reality |
|---|---|---|
| "AI Runtime / Behavior Models, train/retrain, inference" | README.md diagram | No training code; only `routes/console.php:62` dataset-rebuild command. Fixed-weight scoring |
| "AI / Behavior Center" page | README.md diagram | No such page; behavior tables unpopulated |
| Agent transport mTLS | `MtlsHttpClientFactory.cs` exists | status doc item 7: mTLS is not implemented |
| "Admin Console Overview (Current)" | README.md | Names "Deployment Center", "Policy Center" groupings; omits Endpoint Intelligence, Assets, Protection |
| Agent "scaffold" | README.md | Understates; agent is substantial |
| "Protect `Student Lab - Floor 2`... maintenance window" | `docs/FUNCTIONS_GUIDE.md:51` | Works only where the engine is validated; never run on hardware |
| Windows 11 protection | freeze docs | No Microsoft statement found (KNOWN_LIMITATIONS section 3) |
| Remote support | historical | Removed; do not advertise |
| "Request a demo" | `welcome.blade.php:228` | Links to login; no demo flow |

## 7. Recommendations

Remove or hide: Tuning page and nav; dashboard behavior widgets; `meshcentral_device_id` input; "Start backend server" button; empty `deepfreeze`, `remote-connect`, `RemoteConnect`, `UiController` and placeholder stubs; `tmp_check_job_state.php`; one of the two security-hardening aliases.

Finish: validate the freeze engine in a VM lab (UWF on Enterprise first, driver later); typed `reboot` job instead of `run_command` shutdown; honest UWF compliance; AI mode badges plus a real feedback loop or removal; package signature verification and agent code-signing; agent tests in CI.

Merge: autonomy and autonomous policies; EI approvals with protection approvals; legacy UWF rule into Protection; split `AdminConsoleController` by domain; one nav source for desktop and mobile.

## 8. Top 10 actions

1. Replace the Tuning page with real function or delete it (hours).
2. Delete or rewire dashboard behavior-anomaly widgets (hours).
3. Remove the UWF result-normalisation rewrite and surface true status (1 day).
4. Add an "engine unvalidated / provider type" honesty banner to Protection pages (1 day, after restyle).
5. Stand up a Windows Enterprise VM lab, run the freeze test plan, publish results (1-2 weeks).
6. Add AI mode badge (LLM vs rules) and correct README AI claims (1 day).
7. Remove dead stubs, empty folders, meshcentral field, dev-only buttons (1 day).
8. Consolidate autonomy policy UIs and approvals (1 week).
9. Add agent tests to CI and re-run the failing backend tests recorded in `IMPLEMENTATION_STATUS.md` (2 days).
10. Decide scope for missing vision areas (remote support, patch, SSO, ITSM) and drop them from marketing until started (decision).
