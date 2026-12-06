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
| F3 | Domain-wide password relaxation | Verified (setup on lab DC), JIT path awaiting lab | PSO for the DMS group (`SambaSetupService`, `password_policy`), restore defaults option; Authentication Service adds new accounts to the group before the first password. 2026-12-06 on DC1 (Samba 4.19.5): setup created the group and the PSO, gave the sign-in account the member write, added the 3 existing DMS accounts; domain rules unchanged | `GpoSetupAndCatalogTest`, auth-service `HardeningTests`, lab run `lab-setup-lifecycle.php` |
| F4 | `dms-signin` GenericAll | Verified (rights set on lab DC), JIT creation awaiting lab | `SambaSetupService::signinAces` (create, reset password, UAC, marker); old full-control ACE removed with `dsacl delete` (2026-12-06 on DC1: "Removed"). A sign-in that creates an account with only these rights still has to run (the lab Authentication Service is stopped) | `GpoSetupAndCatalogTest` |
| F5 | Domain Administrator password stored | Verified (unlock bind on lab DC) | still needed by Samba 4.19 for GPO files (only RID 500 maps to root). Unlock per session (`GpoSessionUnlock`): only the user name is stored, the password is checked with one LDAP bind and kept encrypted in the person's session for 15 minutes; setup option and FORGET action. 2026-12-06 on DC1: right password accepted (one bind, 57 ms), wrong one refused | `GpoSessionUnlockTest` (5), lab `lab-unlock-check.php` |
| F6 | Decrypted secrets over loopback HTTP | Awaiting lab | sealed delivery `DMS-SEALED-V1` (ECDH P-256, HKDF, AES-GCM, signed requests, nonce cache), rotation, revoke | `SealedSecretDeliveryTest` (17), `SealedDeliveryTests` (27), cross-language vector |
| F7 | `command` rules run as SYSTEM without approval | Awaiting lab | `PolicyCommandClassifier`, `policies.privileged_execute`, two-person approval bound to content hash, redaction, emergency cancel, agent timeout | `PrivilegedPolicyExecutionTest` (25), `PolicyCommandRedactorTest` (18), `PolicyCommandTimeoutTests` |
| F8 | Unsigned local files run as SYSTEM, payload hash opt-in | Awaiting lab | payload hash enforced by default (`DMS_ALLOW_UNHASHED_PAYLOADS` lab opt-out); restore manifest and remediation rules accepted only as stored server-signed envelopes, re-verified at every read (`SignedStateFile`) | `PayloadHashEnforcementTests`, `StartupRestoreApplierTests`, `AutonomousRemediationLoopTests`, `RebootRestoreModePolicyRuleTests` |
| F9 | Offline job results lost | Awaiting lab | DPAPI result outbox (500 entries, 32 MB, 72 h), replay oldest first with backoff; server result handling locked per run (idempotent) | `ResultOutboxTests`, `ResultOutboxJobProcessorTests`, `JobResultIdempotencyTest` |
| F10 | `write_dc` ignored with several DCs | Awaiting lab | Authentication Service writes the password to every other reachable writable DC in parallel (`AlignOtherDcs`, `AlignDcs`) | auth-service `HardeningTests`, `VerifyBenchmarkTests` |
| F11 | Half-provisioned AD account stuck disabled | Awaiting lab | `description=dms-provisioned` tag; tagged disabled account without marker is completed | auth-service `HardeningTests` |
| F12 | No group sync, no role mapping, all users in one OU | Verified (lab DC) | Role rules (`App\Services\Identity\Roles`): OU inside the managed OU and DMS security groups per role, applied by the lifecycle run with preview and its own brake; DMS-added memberships tracked; built-in groups refused; privileged rules need a second person. 2026-12-06 on DC1 with OpenLDAP groups from LDAP-TEST: setup made `OU=DMS Groups` with the group ACEs; preview then enforce: 2 groups created (global security), testuser1-3 moved to `OU=Students`, added to `DMS Students`, nobody disabled; a second run changed nothing. Still to see: a per-role user GPO applying at the next sign-in | `RoleRulesTest` (11), `GpoSetupAndCatalogTest`, lab `lab-roles-e2e.php` |
| F13 | OpenLDAP groups resolved by DN only (no memberUid) | Verified for groupOfNames (lab OpenLDAP); uniqueMember / memberUid awaiting a directory that has them | several member attributes, posixGroup primary `gidNumber`, nested groups. 2026-12-06: the lab connection had the Active Directory group filter (`objectClass=group`), so no group had ever synced; with the OpenLDAP filter the real sync read `students` (6) and `staff` (1) | `LdapSyncTest` |
| F14 | ppolicy lock not used by sync | Awaiting lab | `pwdAccountLockedTime` administrator lock and account expiry (accountExpires, shadowExpire, generalized time) disable the person; temporary lockout recorded only; extra attributes for rules, password attributes never requested | `LdapSyncTest` |
| F15 | DMS policies sent once, never re-checked | Verified on a real PC | agent `PolicyEnforcementStore` + `PolicyDriftMonitor` (every 30 min). 2026-12-06 on WIN11-LAB01: after the higher-priority policy was unassigned, the next drift check (20:41) dropped it from the stored policies, found the lower-priority policy's value different, set it back and reported drifted 1 / repaired 1; the per-person policy reported compliant. Agent 1.9.0 built from this branch and installed on WIN11-LAB01 through DMS's own update (staged, swapped, checked in) | agent `PolicyDriftMonitorTests` (21), `PolicyDriftReportTest` |
| F16 | No user/OU targeting, no precedence for DMS policies | Verified on a real PC (priority, per-person); OU targeting awaiting real computer accounts | Priority per policy (0-1000, agent `PolicyPrecedence`: the higher wins at apply time and in drift checks, ties reported); policies for an OU (a dynamic group DMS keeps per OU) and for people (directory group or person; HKCU registry rules only, delivered when the agent reports the signed-in domain accounts). 2026-12-06 on WIN11-LAB01: priority 80 applied, priority 20 reported "not applied: higher priority"; a per-person policy for testuser1 reached exactly 1 of the 2 signed-in users | `PolicyPriorityTest` (4), `PolicyTargetingTest` (5), `DynamicDeviceGroupsTest`, agent `PolicyDriftMonitorTests` |
| F17 | HKCU writes go to SYSTEM's hive | Verified on a real PC | `UserRegistryHives`: as SYSTEM, HKCU rules go to loaded user hives (all, or only those of the people a per-person policy is for). 2026-12-06 on WIN11-LAB01 (agent 1.9.0): the agent reported `DMSLAB\testuser1` and `DMSLAB\testuser2` signed in; the per-person rule matched for 1 user | `PolicyDriftMonitorTests` |
| F18 | Conflict detector registry-only, blind to scope | Awaiting lab | `GpoScope` (computers a GPO reaches, OU tree + link precedence) and `PolicyScope` (devices a DMS policy reaches); conflicts marked overlap / no_overlap / user / unknown, list counts only real ones; `PolicyConflictDetector` for DMS-vs-DMS. Still registry-only (other setting types are not compared) | `GpoReportsAndConflictsTest` (10) |
| F20 | Raw `run_command` jobs bypass the two-person approval | Awaiting a second person | `PrivilegedJobApproval` as before. The real-PC run needs two people on purpose: enabling run_command on a PC (signed agent policy) and approving the job both need a second human approver; DMS refuses the author as approver, and the test was not faked with a second account | `PrivilegedCommandJobTest` (9) |
| F21 | No machine-readable monitoring | Verified on the lab server (not behind a proxy) | `GET /metrics` with `DMS_METRICS_TOKEN`. 2026-12-06 over the LAN: no token 401, wrong token 401, right token the metrics (devices, jobs, runs, sync and lifecycle timestamps), token unset 404 | `MetricsEndpointTest` |
| F22 | GPO copy / import / export, security filtering, WMI filters, ADMX | Verified (lab DC and a real Windows PC) | Copy; security filtering (Apply Group Policy rule via `samba-tool dsacl`, Authenticated Users keep read; DC aliases DU/DC/DA understood); WMI filters (msWMI-Som, gPCWQLFilter); export/import (DMS file with filters, Registry.pol from GPMC); ADMX/ADML import. 2026-12-06: on DC1 every step ran (filter to Domain Users + Domain Computers and back, WMI filter create/link/refuse delete while used/delete, export and import with filters); on WIN11-LAB01 a test GPO filtered to Domain Computers was applied and, after filtering to an empty group, denied with reason "security filtering" (gpresult); all 214 Windows 10 ADMX templates parse (3281 policies, 4850 settings, none invalid), the two biggest imported into the lab (editor 2.4 MB, 1.7 s). SYSVOL folder ACLs are not rewritten (GPMC may warn; `samba-tool ntacl sysvolreset` aligns them) | `GpoFiltersAndTransferTest` (10), `GpoManagementTest`, lab `lab-gpo-filters-e2e.php`, `lab-gpo-filter-pc.php` |
| F19 | Per-user session revocation | Awaiting lab | `power_action` logoff with `user` (agent 1.9.0+, now installed on WIN11-LAB01), queued by the lifecycle for DMS sign-ins in the last 12 hours; not run yet (needs a leaver) | `AccountLifecycleTest`, agent `PowerActionHandlerTests` |

## Automated test totals on the branch (ee45929d)

- Backend: 2073 passed, 4 skipped, 0 failed (full suite).
- Agent: 1433 passed (Dms.Agent.Service builds self-contained win-x64). Authentication Service: 203 passed. Logon service: 125 passed.
- C++ credential provider: builds with Visual Studio 2022 on the dev PC (the earlier "no MSVC" note was wrong); its 45 tests pass.

## Open follow-ups

- Existing installs that saved sign-in mode `native` keep it (warning shown); no migration flips it to `deny` without a decision.
- Agent 1.9.0 is built from this branch and running on the lab PC WIN11-LAB01 (pushed through DMS). Rolling it out further is a release decision.
- The automatic Samba setup was run again on the lab domain on 2026-12-06 (sign-in, lifecycle, password policy). Every other domain needs the same run.
- Load test: the tool exists (`tools/loadtest`, `dms:loadtest:devices`); production figures need a staging run on PostgreSQL (local runs only show that SQLite and the PHP built-in server cannot take concurrent writes). A local PostgreSQL was not set up.
- Command jobs on a real PC need a real second person (see F20).

## Measured numbers

- Authentication Service overhead (in-memory fakes, 299 calls): p50 0.42 ms in sync, 0.45 ms aligned, 0.87 ms aligned with two
  replica writes. Network and directory latency are not included; real sign-in latency must be measured on the lab domain.
- Lab DC1 (Samba 4.19.5, over SSH from the dev PC): create GPO 1.2-3 s, load settings 4-4.5 s, security filter change 4.5-6.5 s (read, set, delete, read back), WMI filter create 0.07-0.16 s, export 2-3 s, import with filters 7-10 s.
- GPO unlock check: one LDAP bind, 57 ms.
- ADMX import (lab, SQLite): WindowsUpdate.admx 85 settings in 0.08 s; inetres.admx 1774 settings in 1.1 s.
- Load test on the dev PC (Apache 2.4, PHP 8.2, SQLite, 8 parallel): about 9% "database is locked"; not a production figure.

## Not verified yet (must run before "production ready")

- JIT account creation by the Authentication Service with the narrowed `dms-signin` rights, and `pso show-user` for that account (the lab Authentication Service is stopped).
- `dms-sync` move into and out of the quarantine OU; lifecycle disable of a real account, Windows/RDP/SMB refused, re-enable; per-user logoff of a leaver.
- Offline grace store under SYSTEM on a real PC; local-account emergency sign-in in `deny`.
- Multi-DC alignment with a second DC (there is one DC in the lab).
- Sealed delivery between the real service and backend over HTTPS (Norton intercepts TLS on the dev PC).
- A per-role user GPO applying to a moved account at the next sign-in.
- OpenLDAP uniqueMember / memberUid groups and a ppolicy administrator lock on the university OpenLDAP.
- Command-job approval on a real PC with two real people.
- Drift repair after a person changes a value by hand on a PC (the repair path ran on the lab PC through a policy handover, see F15).
- Dynamic device groups / OU targeting driven by real computer accounts linked to devices (the lab directory source has no computers).
- Prometheus scrape through the production reverse proxy.
- Load test on a staging copy with PostgreSQL.
