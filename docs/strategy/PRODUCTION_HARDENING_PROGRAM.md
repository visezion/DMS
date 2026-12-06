# Production hardening program: traceability

Branch: `feature/production-hardening`. This file maps every requirement of the production-readiness brief, and every finding of
the architecture investigation, to what was built, how it was tested, and what is still unproven. It is updated with each commit
of the program. Nothing here is "verified" unless the real code path ran against real systems.

Status words:
- **Verified**: ran end to end against real systems (lab domain, real PC).
- **Awaiting lab**: implemented, automated tests pass (fakes for LDAP/AD/Windows), not yet run against the lab domain or a PC.
- **Partial**: some of the requirement is built; the rest is listed.
- **Blocked**: needs something outside the code (hardware, licence, a decision).
- **Not started**.

## Investigation findings

| # | Finding | Status | Where | Tests |
|---|---|---|---|---|
| F1 | Leavers keep enabled AD accounts | Awaiting lab | `App\Services\Identity\Lifecycle\AdAccountLifecycleService`, Windows sign-in > Account lifecycle | `AccountLifecycleTest` (17) |
| F2 | `native` fallback skips OpenLDAP | Awaiting lab | modes deny (default) / offline_grace / native in `LogonSettings`, logon service `LogonCoordinator`, `OfflineGraceStore` | `SignInAvailabilityTests`, `WindowsSignInTest` |
| F3 | Domain-wide password relaxation | Awaiting lab | PSO for the DMS group (`SambaSetupService`, `password_policy`), restore defaults option; Authentication Service adds new accounts to the group before the first password | `GpoSetupAndCatalogTest`, auth-service `HardeningTests` |
| F4 | `dms-signin` GenericAll | Awaiting lab | `SambaSetupService::signinAces` (create, reset password, UAC, marker); old ACEs removed with `dsacl delete` (Samba 4.17+) | `GpoSetupAndCatalogTest` |
| F5 | Domain Administrator password stored | Awaiting lab | still needed by Samba 4.19 for GPO files (only RID 500 maps to root). New: unlock per session (`GpoSessionUnlock`): only the user name is stored, the password is checked with one LDAP bind and kept encrypted in the person's session for 15 minutes; setup option and FORGET action for existing installs. Storing it encrypted stays possible (scheduled GPO work needs it) | `GpoSessionUnlockTest` (5) |
| F6 | Decrypted secrets over loopback HTTP | Awaiting lab | sealed delivery `DMS-SEALED-V1` (ECDH P-256, HKDF, AES-GCM, signed requests, nonce cache), rotation, revoke | `SealedSecretDeliveryTest` (17), `SealedDeliveryTests` (27), cross-language vector |
| F7 | `command` rules run as SYSTEM without approval | Awaiting lab | `PolicyCommandClassifier`, `policies.privileged_execute`, two-person approval bound to content hash, redaction, emergency cancel, agent timeout | `PrivilegedPolicyExecutionTest` (25), `PolicyCommandRedactorTest` (18), `PolicyCommandTimeoutTests` |
| F8 | Unsigned local files run as SYSTEM, payload hash opt-in | Awaiting lab | payload hash enforced by default (`DMS_ALLOW_UNHASHED_PAYLOADS` lab opt-out); restore manifest and remediation rules accepted only as stored server-signed envelopes, re-verified at every read (`SignedStateFile`) | `PayloadHashEnforcementTests`, `StartupRestoreApplierTests`, `AutonomousRemediationLoopTests`, `RebootRestoreModePolicyRuleTests` |
| F9 | Offline job results lost | Awaiting lab | DPAPI result outbox (500 entries, 32 MB, 72 h), replay oldest first with backoff; server result handling locked per run (idempotent) | `ResultOutboxTests`, `ResultOutboxJobProcessorTests`, `JobResultIdempotencyTest` |
| F10 | `write_dc` ignored with several DCs | Awaiting lab | Authentication Service writes the password to every other reachable writable DC in parallel (`AlignOtherDcs`, `AlignDcs`) | auth-service `HardeningTests`, `VerifyBenchmarkTests` |
| F11 | Half-provisioned AD account stuck disabled | Awaiting lab | `description=dms-provisioned` tag; tagged disabled account without marker is completed | auth-service `HardeningTests` |
| F12 | No group sync, no role mapping, all users in one OU | Awaiting lab | Role rules (`App\Services\Identity\Roles`, Windows sign-in > Role rules): OU inside the managed OU and DMS security groups per role, applied by the lifecycle run with preview and its own brake; DMS-added memberships tracked, manual ones kept; built-in groups refused; privileged rules need a second person bound to the content hash; `dms-sync` rights on `OU=DMS Groups` only | `RoleRulesTest` (11), `GpoSetupAndCatalogTest` |
| F13 | OpenLDAP groups resolved by DN only (no memberUid) | Awaiting lab | several member attributes (member, uniqueMember with `#'…'B` stripped, memberUid by user name), posixGroup primary `gidNumber`, nested groups | `LdapSyncTest` |
| F14 | ppolicy lock not used by sync | Awaiting lab | `pwdAccountLockedTime` administrator lock and account expiry (accountExpires, shadowExpire, generalized time) disable the person; temporary lockout recorded only; extra attributes for rules, password attributes never requested | `LdapSyncTest` |
| F15 | DMS policies sent once, never re-checked | Awaiting lab | agent `PolicyEnforcementStore` (signed apply_policy kept per version, re-verified at every read) + `PolicyDriftMonitor` (every 30 min: assigned-list sync, check-only run, repair of safe rule types, conflicts between policies never flipped, report to compliance-report); device page shows drift reports | agent `PolicyDriftMonitorTests` (16), `PolicyDriftReportTest` |
| F16 | No user/OU targeting, no precedence for DMS policies | Partial | OU targeting through dynamic device groups (`DynamicDeviceGroups`: OU of the linked directory computer, host name, OS; synced every 15 min and after each directory sync, removal brake); per-role user settings through role rules (F12) and GPO; DMS-vs-DMS conflicts detected server-side and on the PC (reported, never flipped). Not built: a priority order between DMS policy assignments (conflicts are reported instead of resolved) | `DynamicDeviceGroupsTest` (5), `PolicyDriftMonitorTests`, `GpoReportsAndConflictsTest` |
| F17 | HKCU writes go to SYSTEM's hive | Awaiting lab | `UserRegistryHives`: as SYSTEM, HKCU rules go to every loaded user hive (S-1-5-21 / S-1-12-1), nobody signed in is not an error, later sign-ins get it at the next drift check; unloaded profiles never touched | `PolicyDriftMonitorTests` |
| F18 | Conflict detector registry-only, blind to scope | Awaiting lab | `GpoScope` (computers a GPO reaches, OU tree + link precedence) and `PolicyScope` (devices a DMS policy reaches); conflicts marked overlap / no_overlap / user / unknown, list counts only real ones; `PolicyConflictDetector` for DMS-vs-DMS. Still registry-only (other setting types are not compared) | `GpoReportsAndConflictsTest` (10) |
| F20 | Raw `run_command` jobs bypass the two-person approval | Awaiting lab | `PrivilegedJobApproval`: every new run_command job held (`awaiting_approval`, model hook) whatever creates it; author needs `policies.privileged_execute` + reason; second person approves the content hash; check-in re-verifies; expiry 24 h; migration holds jobs queued at upgrade; masked script in audit | `PrivilegedCommandJobTest` (9) |
| F21 | No machine-readable monitoring | Awaiting lab | `GET /metrics` (Prometheus, bearer token `DMS_METRICS_TOKEN`, off by default; counts and timestamps only) and suggested alerts in the runbook | `MetricsEndpointTest` |
| F22 | GPO copy / import / export, security filtering, WMI filters, ADMX | Partial | Copy built (`GpoService::copy`: new unlinked GPO with the registry settings DMS edits). Not built: security filtering (needs nTSecurityDescriptor and SYSVOL ACL edits that samba-tool 4.19 does not offer safely), WMI filters, ADMX import, export/import of GPO backups (an uploaded backup would be written to SYSVOL as the root-mapped Administrator) | `GpoManagementTest` |
| F19 | Per-user session revocation | Awaiting lab | `power_action` logoff with `user` (agent 1.9.0+), queued by the lifecycle for DMS sign-ins in the last 12 hours | `AccountLifecycleTest`, agent `PowerActionHandlerTests` |

## Automated test totals on the branch (9626ba0e)

- Backend: 2051 passed, 4 skipped, 0 failed (full suite at f1c5fbc4); the GPO copy commit added 1 test, Group Policy and Turkish suites re-run green.
- Agent: 1428 passed (Dms.Agent.Service builds self-contained win-x64). Authentication Service: 203 passed. Logon service: 125 passed (both unchanged since Phase 1).
- Not covered by automation: C++ credential provider (no MSVC on the build PC; unchanged).

## Open follow-ups from Phase 1

- Existing installs that saved sign-in mode `native` keep it (warning shown); no migration flips it to `deny` without a decision.
- Agent version must be released as 1.9.0 for per-user logoff (`AdAccountLifecycleService::USER_LOGOFF_MIN_AGENT`), drift checks and per-user HKCU rules.
- The automatic Samba setup must be run again on each domain (Account lifecycle account ticked) before role rules can create groups; that changes ACLs on the domain and needs an administrator's go-ahead.

## Measured numbers

- Authentication Service overhead (in-memory fakes, 299 calls): p50 0.42 ms in sync, 0.45 ms aligned, 0.87 ms aligned with two
  replica writes. Network and directory latency are not included; real sign-in latency must be measured on the lab domain.

## Not verified yet (must run on the lab before "production ready")

- Narrowed `dms-signin` rights: JIT creation, password set and enable on Samba 4.19 with only CC + Reset Password + WP UAC/marker.
- `dms-sync` move into and out of the quarantine OU with CCDC + WP name/cn.
- PSO apply to the group and `pso show-user` for a JIT user.
- Lifecycle disable of a real account; Windows sign-in refused; RDP/SMB refused; re-enable.
- Offline grace store under SYSTEM on a real PC; local-account emergency sign-in in `deny`.
- Multi-DC alignment with a second DC.
- Sealed delivery between the real service and backend (HTTPS check skipped on the dev PC because Norton intercepts TLS).
- Role rules on Samba 4.19: OU creation and moves inside the managed OU by `dms-sync`, group creation and `member` writes on `OU=DMS Groups` with only the new ACEs; a per-role user GPO applying after the move.
- OpenLDAP group types and ppolicy lock against the university OpenLDAP (attribute names and lock values as configured there).
- Command-job approval end to end with a real agent that has run_command enabled.
- Group Policy unlock per session: one LDAP bind with the Administrator password, then a GPO change via samba-tool over SSH.
- Drift checks on a real PC as SYSTEM: a registry setting changed by a user set back within the interval; HKCU rule reaching a signed-in student's hive; no flip between two conflicting policies.
- Dynamic device groups driven by the real directory sync (computer accounts linked to devices).
- Prometheus scrape through the production reverse proxy.
