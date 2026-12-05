# DMS Freeze - Test Plan

Status: plan, with the automated coverage mapped in section 8 (2026-11-28). **No acceptance test has been run on a lab machine.** The automated tests exist and use fakes; their results
are recorded in `TEST_RESULTS.md`, each with evidence. A test with no evidence is "not run", never "passed".

## 1. Principles

1. The development host is the owner's primary Windows 10 Pro workstation. It is not elevated and must not be changed. Tests that touch the real machine are opt-in only: the `[VmFact]`
   attribute (`freeze/tests/Dms.Freeze.Tests/Support/VmFactAttribute.cs`) skips a test unless `DMS_FREEZE_VM_TESTS` is exactly `1`. Today every `[VmFact]` test only **reads** the machine.
   No state-changing VM test exists yet; those are to be written for disposable VMs when the lab exists. The recommended extra guard (the machine must also report a hypervisor) is
   not implemented.
2. Unit tests use fakes for process execution, registry, WMI (CIM output) and the clock (contract section 9). A default run also touches the real machine in harmless ways: real DPAPI, the
   process token, in-process named pipes and temporary files, and, in the agent tests, a few child processes, `mklink /J` in temporary folders, loopback UDP and one read of the registry
   edition. None of it changes machine state.
3. A protection claim needs a restart on a real provider. Logic tests prove the state machine; only a VM test proves that a
   change was undone.
4. Every result links to evidence: logs, event-log exports, WinDbg output, hash manifests, screenshots.
5. Failures are recorded, not hidden. At the base commit many existing backend tests failed with HTTP 403 because their fixtures created users without roles. The fixtures were
   repaired at integration (`backend/tests/Support/GrantsAdminRole.php`); what still fails is listed in `TEST_RESULTS.md` section 5.

### Execution classes

| Class | Meaning | Where |
|---|---|---|
| **A** | Automated in the repository | Developer machine and CI. Fakes for the write filter, registry, services and clock (principle 2). Safe on the development host. |
| **L** | Disposable VM lab | Hyper-V or VMware guests with checkpoints. May change anything inside the guest. |
| **P** | Pilot lab | A small group of real lab PCs, after the VM lab passes, with a rollback plan. |

## 2. Strategy by level

| Level | Scope | Tools | Runs on |
|---|---|---|---|
| Unit | Engine core (state machine, effective-state calculation, exclusion policy, path normalisation, recovery codes, report builder, slot files), UWF output parsing and WMI mapping with canned data (the samples are synthetic, not captured from a UWF machine), storage-engine C core (block map, overlay backends, control block, exhaustion, discard) | xUnit; the C test programs built with MSVC `cl.exe` | A |
| Unit (server) | Models, services, report ingestion, status derivation, command lifecycle, permissions | PHPUnit on in-memory SQLite | A |
| Unit (agent) | Handlers, envelope verification, idempotency, orchestrator | xUnit with fakes | A |
| Integration | `Dms.Freeze.Client` and the console against the pipe server and dispatcher in-process (no test starts the service itself) over a real named pipe with a **fake provider**; agent against a fake engine; backend against simulated agents; contract values asserted on both sides (recovery vector; report JSON and display-status table have no shared fixture file) | xUnit, PHPUnit | A (pipe use is not state-changing) |
| End to end | Server to agent to engine to real UWF, with restarts | Scripts driving the VM through Hyper-V and the DMS API | L |
| Driver | Driver Verifier, WinDbg, HLK, BitLocker, Secure Boot, HVCI | VM lab with the lab services in section 5 | L, then P. The Phase 4 pass-through prototype and its VM scripts exist (`driver/BUILD.md`); not run, no VM yet. |
| Performance and scale | Engine micro-benchmarks, check-in load, report ingestion | C bench harness, load generator | A (micro), L (scale) |
| Soak and fault injection | Power loss, network loss, repeated restart cycles | VM lab | L |

Contract fixtures that both sides must assert: the recovery-code vector in contract section 7 (`2687275063`), the report schema
(`dms.protection-report.v1`) with unknown keys tolerated, the display-status table of contract 1.5, and the thaw-for-N-restarts
sequence of contract 1.4.

Where that stands: the recovery vector is asserted separately by the engine and the PHP suites (a literal on each side, no shared file); the display-status table is asserted on the PHP side
only; the thaw-for-N sequence on the engine side (and by the C control block); unknown report keys are tolerated and tested on the server (`ProtectionReportNormalizerTest`), but not for a
`ProtectionReport` on the .NET side.

## 3. Mandatory acceptance tests

Run state on 2026-11-28: the lab part of every test below is **not run** (no VM lab exists). Section 8.1 lists the automated tests that cover part of each ID.

Prerequisites shorthand: **E** = Windows Enterprise or Education VM with the UWF feature (a Pro VM cannot run the UWF provider);
**N** = a VM for the native provider, which needs the driver, a signing route and the debugging setup (**Blocked**);
**S** = a DMS server (staging) reachable from the VM; **AD** = an Active Directory lab; **H** = HLK controller and client.

| ID | Test | Class | How and where | Prerequisites | Passes when |
|---|---|---|---|---|---|
| T-01 | Install software while frozen | L (UWF), L (native, Blocked) | Install an MSI in a frozen session, confirm present, restart, confirm gone. Repeat with an EXE and a winget package. Variant: shut down and power on with Fast Startup enabled (must **not** pass until it is disabled, see X-08). | E, S; N for native | Software present before restart and absent after; `effective_state` was `protected` before; report shows overlay consumption growth |
| T-02 | Delete a protected file | L | Delete a system file copy, a user file and a Program Files file; empty the Recycle Bin; restart. | E (N) | All files restored after restart. Baseline unchanged (offline hash, section 5) for the native provider |
| T-03 | Registry change | L | Change HKLM and HKCU values, add a service and a Run key, restart. Repeat for an excluded key (must persist) and for a denied key (exclusion refused). | E (N) | Non-excluded changes revert; excluded persists; denied is rejected with `exclusion_denied` |
| T-04 | Windows settings | L | Change time zone, firewall rule, display and power settings, a service start type; restart. | E (N) | Settings revert, except documented UWF behaviours (for example date and time cannot be permanently set to the past) |
| T-05 | Temp files | L | Generate temp and download files up to warning, restart. Check `overlay.used_mb` and that the temp contents are gone. | E (N) | Files gone; overlay returns to zero at restart |
| T-06 | Persistent storage | L | Excluded folder (UWF) and persistent space (later phase): write data, restart three times, verify. Verify data on a persistent space survives mode changes and `thawed_restarts`. | E, S | Data persists; space status `attached`; engine data survives (X-01) |
| T-07 | Maintenance install | A (logic), L (real) | A: orchestrator with fake engine and clock walks every phase. L: `protection_maintenance` with an MSI task across two restarts. | E, S | `completed`; software present after re-freeze; engine reports `protected`; job result posted once with a per-phase log |
| T-08 | Thaw for three restarts | A, L | A: state machine with a fake boot-id source, N=3 (boots 1-3 thawed, boot 4 frozen). L: same on a VM with real restarts. | E | Exact semantics of contract 1.4; `thaw_restarts_remaining` 3, 2, 1, then frozen |
| T-09 | Server disconnected | A, L | A: fake server refusing connections; reports queue; engine unaffected. L: block the network from the VM, change nothing, restart repeatedly, then restore. | E, S | Protection stays in force; local console works; deadlines enforced; reports and events delivered after reconnect, ids not duplicated |
| T-10 | Domain-joined restart | L | Join the VM to a domain, protect, force a machine-account password change while protected (for example `Reset-ComputerMachinePassword`), restart, check `Test-ComputerSecureChannel`. Run with `PersistDomainSecretKey` on and off. | E, AD | Trust survives with the preset on; the outcome with it off is recorded as evidence for `WINDOWS_COMPATIBILITY.md` |
| T-11 | Overlay exhaustion | A (C core), L | A: C reference tests drive the overlay to warning, critical and exhausted and assert the overlay-full status, working reads and discards, and **no base write** (the base interface has no write callback). L: fill the overlay on a VM; observe events (`uwfvol` IDs 1, 2, 3), failed writes, restart behaviour. For the native provider compare the offline hash of the baseline before and after. | E (N) | Writes fail with a disk-full style error; the machine stays usable or restarts as documented; baseline unchanged |
| T-12 | Power loss | A (C core), L | A: torn control-block and overlay-header cases in the reference tests. L: hard power-off the VM during heavy writes and during a mode change. | E (N) | Next boot is clean; baseline intact; mode is the last committed one; if no valid control-block slot exists the state is FROZEN |
| T-13 | Interrupted maintenance | A, L | A: fake engine and clock, kill the orchestrator at every phase. L: power off and stop the agent in each phase on a VM. | E, S | After the deadline the next boot is protected; `maintenance_deadline_enforced` recorded; job ends `timed_out` or `failed` with the log |
| T-14 | Unauthorised commands | A, L | A: unsigned, expired, replayed, wrong-device envelopes; `DMS_SIGNATURE_BYPASS=true` with a protection job (must still be refused); API calls without permission; wrong recovery codes and lockout; unsigned check-in with `protection`. L: pipe access from a standard user and from a remote client. | E, S | Every case refused with the documented error code and audited; nothing changes state |
| T-15 | Windows Update | L, P | L: a Windows Update task in maintenance; UWF servicing mode where applicable; check the side effects UWF imposes (updates disabled while protected). P: a real update cycle on lab PCs. | E, S; WSUS optional | Updates install only in the maintenance or servicing session; device returns to `protected`; no update persists from a frozen session |
| T-16 | Driver update | L (UWF), L (native, Blocked) | (a) A third-party device driver installed in a frozen session reverts; installed in maintenance it persists. (b) Upgrade of the native driver and engine while protected: procedure and rollback. | E; N for (b) | (a) as described; (b) upgrade needs a thawed or maintenance session and ends protected on the new version |
| T-17 | Secure Boot | L (Blocked for native) | UWF with Secure Boot on (Generation 2 VM, default). Native: a WHCP or pre-production signed build with Secure Boot **and** memory integrity on. | E; N, signing | UWF works with Secure Boot on; the native build loads with both on, and Driver Verifier code-integrity checks are clean |
| T-18 | BitLocker | L (Blocked for native) | Enable BitLocker (vTPM or a password protector), protect, restart; suspend and resume; conversion in progress; check for recovery prompts after install, mode change and maintenance. | E (vTPM); N | No unexpected recovery prompt; state reporting correct; `!devstack` shows the filter above `fvevol` (native) |
| T-19 | Unauthorised uninstall | A, L | A: `protection_engine_uninstall` and `uninstall_agent` refused while protected (`state_conflict`); the Freeze directory untouched. L: a standard user and an administrator without the password try to stop, delete or uninstall; an administrator disables UWF behind the engine's back (drift must be reported). | E, S | Refusals as specified; drift visible as `unprotected` or `error`; engine data intact |
| T-20 | Authorised recovery | L (Blocked for native) | Emergency recovery with a recovery code; recovery from WinRE (offline); Safe Mode; engine removal. Native: offline removal of the filter from `UpperFilters` with the BitLocker recovery key. | E; N; recovery key | The machine boots thawed and usable; the procedure in `RECOVERY_GUIDE.md` is followed exactly and any deviation is written back into the guide |
| T-21 | Thousands of endpoints | L | Load generator creating thousands of simulated devices with signed requests: check-ins carrying protection reports, event batches, job dispatch and results, an engine-install storm, a mode change for a large group. No real devices. | A staging server with a production-like database | Recorded: check-in p50/p95/p99, report ingestion rate, queue depth, database growth per device per day, error rate, behaviour of staggered dispatch. Targets in `PERFORMANCE_BENCHMARKS.md` |

## 4. Additional tests

Run state on 2026-11-28: the lab part of X-01, X-04 (junctions), X-08 to X-13 and X-17 is **not run**. Section 8.2 lists the automated tests that cover part of each ID.

| ID | Test | Class | Note |
|---|---|---|---|
| X-01 | Engine state durability: state, secrets and events survive a restore; a pending exclusion is detected as "not yet effective" | A (fake provider), L | Closes open issues C-2 and C-5 |
| X-02 | Report fidelity: provider read failure produces `unknown` or `error`, never `unprotected` or `protected`; allowlisted edition plus evidence of the filter required | A | Fault-injecting fake provider |
| X-03 | Idempotency: a repeated `command_id` returns the original outcome, also after an agent restart | A | Agent and backend |
| X-04 | Exclusion deny-list under adversarial paths: 8.3 names, `\\?\`, forward slashes, trailing dots and spaces, alternate data streams, volume GUID paths, case, environment variables, Microsoft's never-exclude set | A; junction behaviour L | Threat EXC-2, EXC-3 |
| X-05 | Backward compatibility: a check-in without `protection` is unchanged; unknown keys accepted | A | Backend |
| X-06 | Recovery vector asserted by the .NET and PHP implementations; lockout and expiry with a fake clock | A | Both sides |
| X-07 | Display-status derivation follows the contract table for every combination | A | Backend |
| X-08 | Fast Startup: a shutdown and power-on keeps the overlay when Fast Startup is on and clears it when off | L | Documented by Microsoft for UWF; verify for both providers |
| X-09 | BypassIO: `fsutil bypassio state /v` with the filter attached on Windows 11 NVMe | L (native, Blocked) | Design risk R-02 |
| X-10 | TRIM and offload writes never reach the baseline | A (C core), L | Offline baseline hash |
| X-11 | Safe Mode: protection state and the documented behaviour | L | Decision OQ-D2 |
| X-12 | Pagefile, hibernation file and crash dump: where they live, remnants after a restart | L | Threat DAT-1 |
| X-13 | Pipe: squatting, frame limit, slow client, instance exhaustion | A, L | Threat PIPE-1, PIPE-3 |
| X-14 | Clock manipulation against challenge expiry | A | Fake clock; documents the accepted risk |
| X-15 | Tenant isolation with two tenants and `DMS_STANDALONE_MODE=false` | A | Threat TEN-1; the existing tenant tests skip otherwise |
| X-16 | Secrets never appear in logs, audit rows, API lists or assistant context | A | Seed a known secret, scan outputs |
| X-17 | Engine install: missing hash, wrong hash, wrong size, lower version, interrupted install | A, L | Requirement SR-05 |

## 5. VM lab design

### 5.1 Machines

| Role | Guest | Purpose |
|---|---|---|
| Host | Windows with Hyper-V, or VMware Workstation | Runs everything below. Not the development host. |
| UWF clients | Windows 10 Enterprise 22H2, Windows 11 Enterprise (current release), Windows 11 Education, an IoT Enterprise build if licensing allows | UWF provider tests. Generation 2 VMs. |
| Pro and Pro Education clients | Windows 11 Pro, Windows 10 Pro | Confirm UWF is refused; native provider target when the driver exists. |
| Domain | A Windows Server domain controller and a domain-joined client | T-10 |
| DMS server | The `deploy/` stack (Docker) or a Linux VM | Server, queue worker, scheduler |
| HLK | An HLK controller VM and client VMs | Driver certification (Blocked) |
| Debugger | Host or a separate VM running WinDbg | Kernel debugging over KDNET |

### 5.2 Checkpoints and baselines

- A **golden** checkpoint per image: clean install, updates applied, tools installed, no DMS software.
- Per test: restore the golden checkpoint, install DMS agent and engine from the artifact under test, run the scenario, collect evidence, discard.
- Hyper-V **standard** checkpoints capture memory state; **production** checkpoints use VSS in the guest and put `volsnap` in the
  path, so do not use production checkpoints for filter tests, and test them separately with the filter attached.
- Baseline integrity proof for any test that claims "the baseline was not modified": power the VM off, record a hash manifest of the
  system volume from the host with the disk attached read-only, run the scenario, power off, record again, and compare. Regions
  known to change by design (the control block, dump and hibernation files) are listed and excluded.
- Fault injection from the host: hard power-off, forced restart, disconnecting the virtual network adapter, shrinking dynamic memory,
  filling the overlay disk, disabling the time-sync integration service for clock tests.

### 5.3 Secure Boot and debugging

- Generation 2 guests have Secure Boot on by default. Test signing needs Secure Boot off, and a kernel debugger is not compatible with
  Secure Boot, so use two VM profiles: (1) development: Secure Boot off, test signing, KDNET; (2) validation: Secure Boot on, a
  pre-production or WHCP-signed build, memory integrity on.
- KDNET is the recommended debugger transport. Configure with the `kdnet` utility on the target and attach WinDbg from the host.

### 5.4 Driver Verifier, WinDbg, HLK (for the native driver)

- Driver Verifier on test machines only: start with `verifier /standard /driver dmsfz.sys`, then add low-resources simulation, force pending
  I/O, IRP logging, invariant MDL, delay fuzzing and code-integrity checks. Run the whole acceptance suite under it.
- WinDbg: `!devstack` on a volume device object on every target build (settles the filter order gaps in `DRIVER_DESIGN.md`), `!analyze` on every
  bug check. Dumps go to an unprotected disk.
- Static analysis: CodeQL for drivers (Static Driver Verifier is no longer supported in the 24H2 WDK).
- HLK: matching kit and playlist versions, software-device target, the HVCI readiness test, then a signed submission package.
- References: see `DRIVER_DESIGN.md` section 11.

### 5.5 Evidence

For each run keep: image and build, artifact hashes, commands, `uwfmgr get-config` or driver status before and after, the
UnifiedWriteFilter Admin and Operational logs and `uwfvol` events from the System log, the protection report JSON before and after,
and, for the native provider, WinDbg output and the baseline manifests.

## 6. Pilot lab

- Entry: every L test above passes on the supported builds, the recovery guide has been executed from scratch by someone who did not write it, and a
  documented rollback exists.
- Population: a small group of lab PCs that covers UEFI and BIOS, SATA and NVMe, BitLocker with TPM, a domain-joined and a workgroup case.
- Rings: pilot, then a larger group, then the fleet; the existing `stagger_seconds` dispatch can space installs, but there are no rings yet.
- Exit: an agreed period (for example 30 days) with no device that needed manual recovery that the guide did not cover, and a reviewed list of
  support tickets.

## 7. Continuous integration

| Job | Content | Runner | State |
|---|---|---|---|
| Backend | `php artisan test` | Linux | Exists (`test-backend`) |
| Agent and engine | `dotnet test agent/Dms.Agent.sln` and `dotnet test freeze/Dms.Freeze.sln` (warnings are errors through `freeze/Directory.Build.props`) | Windows | Written (`test-agent-and-engine`); it has not run |
| Storage engine | Build the C tests with MSVC and run them (`freeze/storage-engine/build.cmd`) | Windows | Not in CI |
| Contract | Shared fixtures asserted by the .NET and PHP suites | both | No shared fixtures exist |
| Docs | Link check; contract and doc consistency review | any | None |
| VM lab | Manual or on a self-hosted runner with Hyper-V, gated by `DMS_FREEZE_VM_TESTS=1` | Self-hosted | Does not exist |

`.github/workflows/ci-cd.yml` runs the Windows job on pull requests that touch `agent/**` or `freeze/**`, on pushes that touch `backend/**`, `deploy/**` or the workflow, and on manual
dispatch. The deploy job still needs only the backend tests. Nothing in CI sets `DMS_FREEZE_VM_TESTS`.

## 8. Automated coverage by test ID

This section maps the planned IDs to the automated tests that exist on 2026-11-28. It was written by reading the test code, not by running it; results are in `TEST_RESULTS.md`. The
automated tests use fakes (principles 1 and 2). Every lab part that needs a VM or real UWF hardware is **not run**, because no lab exists. A row that says "none" has no automated test at all.

Paths: `E/` = `freeze/tests/Dms.Freeze.Tests/`, `C/` = `freeze/storage-engine/tests/`, `A/` = `agent/src/Dms.Agent.Tests/Protection/`, `BU/` = `backend/tests/Unit/Protection/`,
`BF/` = `backend/tests/Feature/Protection/`, `BW/` = `backend/tests/Feature/Protection/Web/`.

### 8.1 Acceptance tests

| ID | Automated tests that cover part of it | What the automated part shows | Not covered by automation | Lab part |
|---|---|---|---|---|
| T-01 | `E/Engine/EngineModeTests.cs`, `C/test_invariants.c` (`restore_discards_overlay_ram`, `restore_discards_overlay_file`, `invariant_baseline_untouched`), `A/JobProcessorProtectionTests.cs`, `BF/ProtectionNoticesAndRefusalsTest.php`, `BW/ProtectionWebHooksTest.php` | With a fake provider a frozen request is pending until a simulated restart and only then protected. The C core discards a session's writes and leaves the baseline hash unchanged. Install results carry a `protection_notice` and the job page warns | A real MSI, EXE or winget install, real overlay growth, a real restart, the Fast Startup variant (X-08) | Not run |
| T-02 | `C/test_invariants.c`, `C/test_fuzz.c` | Random write, discard and flush workloads, also to exhaustion, leave the base hash unchanged; a new session reads the baseline | Real file or Recycle Bin deletion, a real volume, any UWF path | Not run |
| T-03 | `E/Exclusions/ExclusionTests.cs`, `E/Engine/EngineModeTests.cs`, `BU/WorkstationProtectionRuleValidatorTest.php`, `A/EngineHandlerTests.cs`, `A/WorkstationProtectionRuleTests.cs` | Service, Run and HKCU keys are refused with `exclusion_denied` by the engine and the server; one denied entry fails the whole configuration and nothing is applied | Non-excluded changes reverting, an excluded key persisting, real registry edits | Not run |
| T-04 | `E/Providers/UwfSideEffectsTests.cs` | Supporting only: UWF's documented first-enable side effects are reported and warned about, from canned registry data | Any setting actually reverting | Not run |
| T-05 | `E/Engine/EngineResilienceTests.cs`, `E/Reporting/ReportTests.cs`, `C/test_exhaustion.c`, `C/test_invariants.c` | Injected overlay numbers become `used_mb`, status and threshold events; a new C session starts with zero redirected blocks | Real temp-file growth; `used_mb` returning to zero at a real restart (the fake sets it) | Not run |
| T-06 | `E/Exclusions/ExclusionTests.cs`, `E/Engine/EngineModeTests.cs`, `E/Engine/EngineOverlayReapplyTests.cs`, `E/Providers/UwfScriptTests.cs`, `E/Providers/UwfProviderTests.cs`, `BU/WorkstationProtectionRuleValidatorTest.php`, `BW/ProtectionWebConfigureTest.php` | Exclusion planning and order (engine directories first, before the filter); persistent spaces refused with `provider_unavailable`; the setting is validated and displayed. The same `workstation_protection` rule (the catalog preset included) pushed again to a protected device succeeds: an overlay type or size equal to the next session's is not sent to the provider and thresholds still apply, while a different one is refused with `state_conflict` before anything is changed (S-7). The overlay script's decision is pinned in its text | Data surviving restarts. Persistent spaces do not exist. The overlay script was never run against UWF, and the fake provider is stricter than UWF | Not run |
| T-07 | `E/Engine/EngineMaintenanceTests.cs`, `A/MaintenanceOrchestratorTests.cs`, `A/MaintenanceResilienceTests.cs`, `A/OrchestratorHardeningTests.cs`, `BF/ProtectionJobLifecycleTest.php`, `BF/MaintenanceDispatcherTest.php` | The engine phases, and the orchestrator over a fake engine and clock across two simulated restarts, post one result with a per-phase log; the server finalises the execution and dispatches the contract payload | A real MSI task (a fake task executor is used), real restarts | Not run |
| T-08 | `E/Engine/EngineModeTests.cs` (thaw-restarts tests), `E/Engine/EngineRecoveryTests.cs`, `C/test_ctl.c` (`ctl_boot_transition_table`, `ctl_boot_sequence_on_medium`), `A/EngineHandlerTests.cs`, `BF/ProtectionCommandServiceTest.php`, `BW/ProtectionWebActionsTest.php` | N=3: the counter reads 3, 2, 1, then frozen; boots 1 to N are thawed and boot N+1 is frozen. The fake boot source is boot time plus uptime (the engine has no boot id). The server and pages validate and forward 1 to 50 | Real boot detection (Fast Startup, clock jumps), real restarts | Not run |
| T-09 | `E/Engine/EngineMaintenanceTests.cs`, `E/Service/ServiceLoopsTests.cs`, `E/Persistence/PersistenceTests.cs`, `E/Console/ConsoleEndToEndTests.cs`, `A/OrchestratorHardeningTests.cs`, `BF/ProtectionIngestionTest.php` | With no agent or server the engine enforces deadlines and the console works over the pipe; events and the recovery key keep stable ids until acknowledged; result posts are retried; the server de-duplicates events | A failing check-in (no test makes it fail), a report queue (the agent has none: events and key stay in the engine), a blocked network | Not run |
| T-10 | `E/Exclusions/ExclusionTests.cs`, `E/Providers/UwfProviderTests.cs` | Supporting only: `domain_trust` is applied through `PersistDomainSecretKey`, never as a key exclusion | Trust surviving a machine-account password change | Not run (needs AD) |
| T-11 | `C/test_exhaustion.c`, `C/test_invariants.c`, `C/test_fuzz.c`, `E/Engine/EngineResilienceTests.cs`, `E/Reporting/ReportTests.cs`, `BF/ProtectionIngestionTest.php`, `BF/ProtectionRiskSignalsTest.php` | The C engine is driven through warning, critical and exhausted: every write kind gets `OVERLAY_FULL`, the base is never read or written, reads and discards work. The engine turns an exhausted overlay into `error`, raises overlay events once per change and restarts through the provider's safe restart; the server scores it | UWF `uwfvol` events, real failed writes, the native driver | Not run |
| T-12 | `C/test_ctl.c`, `C/test_invariants.c`, `C/test_fault.c`, `E/Persistence/PersistenceTests.cs`, `E/Engine/EngineResilienceTests.cs`, `A/MaintenanceResilienceTests.cs` | A control-block write torn at every byte offset recovers to the old or the new committed state; no valid slot gives FROZEN (native control block only). The managed engine survives a damaged state slot, and a corrupt state changes no provider configuration (it reports `error`) | A real power cut | Not run |
| T-13 | `E/Engine/EngineMaintenanceTests.cs`, `E/Service/ServiceLoopsTests.cs`, `A/MaintenanceResilienceTests.cs`, `A/MaintenanceOrchestratorTests.cs`, `BF/ProtectionJobLifecycleTest.php` | After the deadline the engine ends the session itself and records `maintenance_deadline_enforced`; the orchestrator, killed after every step, ends with the same outcome and runs each task once; the job ends `failed` with phase `timed_out` and `error_code` `timeout`, and the server shows the execution as `timed_out` | Engine tests start only from `ThawRequested` or `ThawedVerified`; no agent test asserts the `maintenance_deadline_enforced` event; real power-off | Not run |
| T-14 | `E/Protocol/OpDispatcherTests.cs`, `E/Protocol/CallerClassifierTests.cs`, `E/Service/PipeServerTests.cs`, `E/Service/SecurePipeTests.cs`, `E/Security/*`, `A/EnvelopeVerificationTests.cs`, `A/JobProcessorProtectionTests.cs`, `A/TransportHardeningTests.cs`, `BF/ProtectionRbacTest.php`, `BF/ProtectionReadApiTest.php`, `BF/ProtectionAdminApiTest.php`, `BF/ProtectionAiCatalogAndGuardTest.php`, `BF/ProtectionIngestionTest.php`, `BW/ProtectionWebActionsTest.php`, `BW/ProtectionWebHooksTest.php`, `E/Console/ConsoleAppTests.cs` | Unsigned, bad-signature, unknown-key, expired, replayed (also after an agent restart, stopped by `command_id`) and wrong-device (`E_WRONG_DEVICE`) commands are refused and change nothing; with `DMS_SIGNATURE_BYPASS` protection jobs and the rule are refused; callers other than SYSTEM or an elevated administrator are refused; password and recovery lockouts; API permission checks. A different recovery key in an unsigned check-in is refused, not acknowledged and recorded once, and in a check-in signed with the device key it replaces the stored one (S-5). A protection job cannot be re-run from the Jobs pages (S-1). The console help says that every command needs an elevated prompt (S-4: the text only) | An unsigned check-in with `protection` is accepted by the default mode (finding F-03); the only test of one is the refused recovery key replacement, and only on the check-in channel (`BF/ProtectionIngestionTest.php` is also the only protection test that signs a request); audit of refused calls; a real standard user or remote client; a real non-elevated prompt; the bypass is tested through an injected flag, not the environment variable | Not run |
| T-15 | `E/Engine/EngineModeTests.cs`, `E/Providers/UwfProviderTests.cs`, `E/Providers/UwfSideEffectsTests.cs` | Servicing-mode plumbing and the side-effect report, with fakes | Any update install. No Windows Update task type exists | Not run |
| T-16 | none | | Everything | Not run |
| T-17 | none | Only report-field plumbing for `compatibility.secure_boot` | Everything | Not run |
| T-18 | `E/Providers/RealHostReadOnlyTests.cs`, `E/Reporting/ReportTests.cs` | BitLocker status parsed from canned CIM output; an unreadable status is `unknown`, never `off` | Real BitLocker or vTPM, recovery prompts, suspend and resume | Not run |
| T-19 | `A/AgentUninstallTests.cs`, `A/EngineLifecycleHandlerTests.cs`, `E/Engine/EngineResilienceTests.cs`, `BF/ProtectionNoticesAndRefusalsTest.php`, `BF/ProtectionCommandServiceTest.php` | `uninstall_agent` and `protection_engine_uninstall` are refused with `state_conflict` while protected, no script is launched, the clean-up leaves `C:\ProgramData\DMS\Freeze` alone (run on a temporary tree); the server neither retries nor falls back; drift (filter toggled, engine exclusion removed) is detected and corrected | A standard user or administrator trying to stop or delete the service; engine data after a real uninstall; the data-directory ACL (untested) | Not run |
| T-20 | `E/Engine/EngineRecoveryTests.cs`, `E/Console/ConsoleEndToEndTests.cs`, `E/Security/RecoveryTests.cs`, `BU/RecoveryCodeAndPasswordHashTest.php`, `BF/ProtectionAdminApiTest.php`, `BW/ProtectionWebRecoveryTest.php` | The online recovery-code path with fakes; the contract vector on both sides; the approval step for `emergency_recovery`; the response is shown once; the stored key can be forgotten with a reason, and the next key the engine delivers is then stored (S-5) | WinRE, Safe Mode, engine removal, offline filter removal, following `RECOVERY_GUIDE.md` | Not run |
| T-21 | `BW/ProtectionWebPagesTest.php`, `BF/MaintenanceDispatcherTest.php`, `BF/ProtectionCommandServiceTest.php`, `BW/ProtectionWebActionsTest.php`, `BF/ProtectionHousekeepingCommandsTest.php`, `BF/ProtectionReadApiTest.php` | Functional scale guards only: no N+1 queries, concurrency caps and waves, staggering, a batch cap, retention, pagination | No load generator; no p50, p95 or p99, ingestion rate, queue depth or database growth. `freeze/storage-engine/bench/bench_main.c` is an engine micro-benchmark, not an endpoint test | Not run |

### 8.2 Additional tests

| ID | Automated tests that cover part of it | What the automated part shows | Not covered by automation | Lab part |
|---|---|---|---|---|
| X-01 | `E/Engine/EngineDurabilityTests.cs`, `A/MaintenanceOrchestratorTests.cs` (preflight cases), `BF/ProtectionNoticesAndRefusalsTest.php`, `BF/ProtectionRiskSignalsTest.php` | A pending exclusion is detected as not yet effective: the engine reports `state_not_durable`, refuses recovery codes without using them up, queues the exclusions and commits state through the provider; the agent preflight and the server's Error status follow | "State, secrets and events survive a restore" is not asserted: the fake reboot does not revert files | Not run |
| X-02 | `E/Reporting/ReportTests.cs`, `E/Engine/EngineResilienceTests.cs`, `E/Providers/UwfParsingTests.cs`, `E/Providers/UwfProviderTests.cs`, `A/ProtectionReportServiceTests.cs`, `BU/DisplayStatusDerivationTest.php`, `BU/ProtectionReportNormalizerTest.php`, `BW/ProtectionWebPagesTest.php` | A failed read is `error` for the engine and `unknown` for the probe, never `protected` or `unprotected`; an allow-listed edition plus a readable filter is required; offline and never-reported devices are never shown as protected | All provider samples are synthetic | n/a (class A) |
| X-03 | `E/Engine/EngineModeTests.cs`, `E/Engine/EngineMaintenanceTests.cs`, `A/CommandJournalTests.cs`, `A/EngineHandlerTests.cs`, `A/EngineInstallHardeningTests.cs`, `BF/ProtectionCommandServiceTest.php`, `BF/ProtectionIngestionTest.php` | A repeated `command_id` returns the original outcome (`replayed: true`) also after an engine restart, a reboot and an agent restart; failed commands are forgotten; server idempotency keys | A command without a `command_id` runs again; the agent tests use the fake engine's own replay cache | n/a |
| X-04 | `E/Exclusions/ExclusionTests.cs`, `E/Providers/UwfProviderTests.cs`, `BU/WorkstationProtectionRuleValidatorTest.php`, `A/FileSafetyTests.cs` | The engine denies 8.3 names, `\\?\` prefixes, forward slashes, trailing dots and spaces, alternate data streams, volume GUID paths, case, variables and the never-exclude set, and denies junction paths. The server mirror removes trailing dots and spaces, refuses a segment made only of dots or spaces, alternate data streams and names that look like 8.3 short names (`PROGRA~1`), and ignores trailing dots and spaces when it looks for duplicates (`IMPLEMENTATION_STATUS.md` S-3). It cannot resolve short names or check junctions | Junction behaviour on a real NTFS volume | Not run (junctions) |
| X-05 | `BF/ProtectionIngestionTest.php`, `BF/ProtectionJobLifecycleTest.php`, `BF/ProtectionRiskSignalsTest.php`, `BU/ProtectionReportNormalizerTest.php`, `A/ApiClientProtectionTests.cs` | A check-in or heartbeat without `protection` is unchanged; unknown keys are tolerated; a new agent omits `protection` when it has nothing to say | A new agent against an old server | n/a |
| X-06 | `E/Security/RecoveryTests.cs`, `E/Engine/EngineRecoveryTests.cs`, `BU/RecoveryCodeAndPasswordHashTest.php`, `BF/ProtectionAdminApiTest.php` | The vector `2687275063` is asserted by .NET and by PHP (a literal on each side); lockout and expiry with fake clocks | A shared fixture file | n/a |
| X-07 | `BU/DisplayStatusDerivationTest.php`, `BF/ProtectionIngestionTest.php`, `BF/ProtectionReadApiTest.php`, `BW/ProtectionWebPagesTest.php` | Contract 1.5: every rule and the main precedence interactions | A curated list, not every combination of the inputs | n/a |
| X-08 | `E/Engine/EngineModeTests.cs`, `E/Providers/RealHostReadOnlyTests.cs`, `E/Providers/UwfSideEffectsTests.cs` | Supporting only: Fast Startup detection, disabling it (a verified registry write) and the Group Policy warning | The overlay kept or cleared across shutdown and power-on | Not run |
| X-09 | none | | Everything (native provider, Blocked) | Not run |
| X-10 | `C/test_engine.c`, `C/test_invariants.c`, `C/test_fuzz.c`, `C/test_mt.c`, `C/test_exhaustion.c` | Discard drops overlay blocks only; the base hash is unchanged after discard-heavy random, concurrent and exhausted workloads | Offload writes, real TRIM through a storage stack, an offline baseline hash | Not run |
| X-11 | none | | Everything | Not run |
| X-12 | `E/Exclusions/ExclusionTests.cs`, `E/Providers/UwfSideEffectsTests.cs`, `BU/WorkstationProtectionRuleValidatorTest.php` | Supporting only: pagefile, hibernation and swap files cannot be excluded; the paging-file side effect is probed | Where they live and what remains after a restart | Not run |
| X-13 | `E/Service/PipeServerTests.cs`, `E/Service/SecurePipeTests.cs`, `E/Protocol/FrameCodecTests.cs`, `E/Client/FreezeClientTests.cs` | A second server cannot claim the name; the pipe DACL; oversize, empty and garbage frames; stalled, trickling and idle clients are dropped | The client does not check the server's identity; a hostile process squatting before the engine starts; instance exhaustion | Not run |
| X-14 | `E/Security/RecoveryTests.cs`, `E/Security/PasswordTests.cs`, `E/Service/ServiceLoopsTests.cs`, `A/EnvelopeVerificationTests.cs`, `A/MaintenanceOrchestratorTests.cs` | Fake-clock expiry of challenges, sessions, lockouts, commands and deadlines | No test moves the clock backwards against challenge expiry, lockout, session or deadline; the accepted risk is not asserted | n/a |
| X-15 | `BF/ProtectionTenantIsolationTest.php` | Two tenants: lists, commands, schedules, releases, settings, check-in reports and recovery responses stay inside the caller's tenant | It is skipped in standalone mode, the default and the CI default. Run it with `DMS_STANDALONE_MODE=false php artisan test --filter=ProtectionTenantIsolationTest` (PowerShell: `$env:DMS_STANDALONE_MODE='false'; php artisan test --filter=ProtectionTenantIsolationTest`). No tenant test for the web pages, approvals, recovery lists, the signed release download or the AI contexts | n/a |
| X-16 | `E/Protocol/OpDispatcherTests.cs`, `E/Reporting/ReportTests.cs`, `E/Security/*`, `E/Console/ConsoleAppTests.cs`, `A/CommandJournalTests.cs`, `A/ProductionWiringTests.cs`, `A/TransportHardeningTests.cs`, `BF/ProtectionIngestionTest.php`, `BF/ProtectionJobLifecycleTest.php`, `BF/ProtectionAdminApiTest.php`, `BF/ProtectionAssistantTest.php`, `BW/ProtectionWebHooksTest.php`, `BW/ProtectionWebRecoveryTest.php` | Seeded-secret checks of the diagnostics, wire responses, request log entries, status report, state files, console output, exception text, agent logs, journal, server tables, API lists and the assistant context. The console password hash is `[redacted]` on Job Detail and in `GET /api/v1/admin/jobs`, while the device still receives it (S-2). The secret of a refused recovery key is not in the audit log (S-5) | No scan of the Laravel log or of the engine's own log and event files. The console password hash is still the payload of its job and reaches the device; only the pages and the jobs API hide it (`IMPLEMENTATION_STATUS.md` S-2) | n/a |
| X-17 | `A/EngineInstallHardeningTests.cs`, `A/EngineLifecycleHandlerTests.cs`, `BF/ProtectionCommandServiceTest.php`, `BF/ProtectionAdminApiTest.php`, `BW/ProtectionWebReleasesTest.php` | All five cases on both sides: missing hash or size, wrong hash, wrong size, lower version, interrupted install (no staging left behind) | The real installer and download; package signatures | Not run |

## 9. Status

| Item | State |
|---|---|
| Backend and agent test results | See `TEST_RESULTS.md` (the baseline before DMS Freeze and the integration runs) |
| Acceptance tests T-01 to T-21 | Automated parts exist for most (section 8.1); T-16 and T-17 have none. The lab parts are **not run** |
| Additional tests X-01 to X-17 | Automated parts exist for most (section 8.2); X-09 and X-11 have none. The lab parts (junctions, Fast Startup, Safe Mode, pagefile, the real installer) are **not run** |
| VM lab | Does not exist |
| Pilot lab | Does not exist |
