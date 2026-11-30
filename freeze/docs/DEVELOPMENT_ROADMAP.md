# DMS Freeze - Development Roadmap

Status: plan of 2026-11-27, with the position of Phase 1 updated at integration, 2026-11-28. Phases are ordered by dependency, not by calendar. No dates are promised because phases 4 to 7 depend on things the
project does not have yet (WDK, signing certificate, test VMs).

## Current position

**Phase 1 (Foundation) is code complete, and its exit criteria are not all met.** As of 2026-11-28 the contract, this documentation set, the engine
(core, service, client SDK and console), the storage-engine C reference, the backend module (data model, API, scheduler, dashboard pages, AI integration)
and the DMS agent integration all exist, with automated tests that use fakes. The UWF provider has never run on a real UWF machine, no VM lab exists and the
kernel driver is a Phase 4 pass-through prototype that has not been loaded anywhere. What is built, tested and missing is in `IMPLEMENTATION_STATUS.md` ("DMS Freeze implementation status"). Test results with counts are in
`TEST_RESULTS.md`. No protection has been validated on any Windows machine.

**Next:** close the Phase 1 exit criteria that need no lab (shared contract fixtures, a CI job for the C tests, the first run of the Windows CI job, an independent review
of the whole system, committing `freeze/` and merging the branch). The code findings S-1 to S-7 were fixed at integration (`IMPLEMENTATION_STATUS.md`); none of the fixes was
checked on a device. The dashboard was looked at in headless Edge, and its layout defects were fixed (`TEST_RESULTS.md` section 5.5). Then start Phase 2, which needs a VM lab with Windows Enterprise or Education media. Phases 4 to 7 stay blocked until a WDK, a signing
certificate and test VMs exist.

## Phase overview

| Phase | Name | Depends on | Blocked by | State |
|---|---|---|---|---|
| 1 | Foundation | Contract | nothing | Code complete; exit criteria open (see below) |
| 2 | VM lab and UWF validation | Phase 1 merged | Test VMs and Windows Enterprise or Education media | Not started |
| 3 | Managed rollout and scale | Phase 2 | Staging server | Not started |
| 4 | Driver prerequisites and pass-through prototype | Phase 2 | WDK, VMs, kernel debugging | Not started (**Blocked**) |
| 5 | Native copy-on-write on non-boot volumes | Phase 4 | Same | Not started (**Blocked**) |
| 6 | Native protection of the system volume | Phase 5 | Same, plus BitLocker and Secure Boot labs | Not started (**Blocked**) |
| 7 | Signing, certification and release engineering | Phases 5 and 6 | EV certificate, Partner Center, HLK | Not started (**Blocked**) |
| 8 | Production hardening and extended features | Phases 3 and 7 | | Not started |

Phases 3 and 4 can run in parallel once Phase 2 is done.

## Phase 1 - Foundation

Goal: a coherent contract, a tested engine core with the UWF provider behind fakes, a tested storage-engine reference, the server module and the agent
integration, and honest documentation.

Deliverables, and where each stands on 2026-11-28:

| Deliverable | State |
|---|---|
| `INTEGRATION_CONTRACT.md` v1 and `freeze/docs/api/` (local engine API, API documentation) | Done. The contract was amended at integration (minimum restart delay, `allow_downgrade`, `lock_users`, the restart at the maintenance deadline, the acknowledgement of a recovery key, new error notes) |
| Engine core, service, client SDK and console (`freeze/src`), unit-tested with fakes | Done in code. Never run against a real UWF; the installer scripts were never executed |
| Storage-engine C reference and tests (`freeze/storage-engine`) | Done (user mode only) |
| Backend module: data model, API, permissions, audit, report ingestion, scheduling model, UI pages | Done in code. Run on SQLite only; the pages were looked at in one browser engine (headless Edge) |
| Agent integration: job handlers, report, maintenance orchestrator | Done in code. Open items 3 to 6 of `IMPLEMENTATION_STATUS.md` remain |
| AI integration (three fixed, approval-gated actions; risk signals) | Done in code. No live model was run |
| This documentation set, kept consistent with the contract | Done at integration. The guides were checked against the code, not against a real installation |
| Repair of the pre-existing failing backend tests so CI can gate | Mostly done: the fixtures that created users without a role were repaired. Some older tenant tests still fail in multi-tenant mode (`TEST_RESULTS.md` section 5.2) |
| CI jobs for `freeze/` (.NET, C, contract fixtures) | Partly: a Windows job for the agent and engine tests is written and has not run. There is no job for the C tests and there are no shared contract fixtures |
| Resolution or tracking of SR-01 to SR-14 and C-1 to C-9 | C-1 to C-9 are resolved, accepted or partly resolved (`IMPLEMENTATION_STATUS.md`). SR-01 to SR-14 are not re-audited. Known gaps: SR-02 and SR-12 are not met (F-03, F-14). SR-03 is implemented with a deviation: a different recovery key needs a signed request instead of first-write-wins (finding S-5). Findings S-1 to S-7 are fixed |

Exit criteria (all recorded with evidence):

| # | Criterion | State on 2026-11-28 |
|---|---|---|
| 1 | `dotnet build` and `dotnet test` for `freeze/` pass with warnings as errors; the C reference tests pass under MSVC | Run locally; see `TEST_RESULTS.md`. Not yet run in CI |
| 2 | The recovery test vector (`2687275063`) is asserted by the .NET and PHP suites; the report schema and display-status table have shared fixtures | Half: the vector is asserted on both sides. There are no shared fixture files |
| 3 | Backend suite: no regression from the baseline; the tests that failed at the baseline are repaired or each has a tracked reason; new module tests pass | See `TEST_RESULTS.md` section 5.2 (fixtures repaired; older multi-tenant failures tracked) |
| 4 | Agent suite passes with the new handlers; envelope verification, `command_id` idempotency and the bypass-flag rule have tests (SR-01, X-03) | Tests exist; results in `TEST_RESULTS.md` |
| 5 | Every protection mutation is audited; secrets never appear in logs (SR-06, X-16) | Mostly: tests exist for the main paths. The console password hash is redacted on Job Detail and in the jobs API (S-2), but it is still stored in the job and sent to the device, and no test scans the Laravel log |
| 6 | `IMPLEMENTATION_STATUS.md` is filled in from real results; `TEST_RESULTS.md` lists what ran and what is blocked | Done |
| 7 | A reviewer who did not write the code has read `SECURITY_MODEL.md` and `THREAT_MODEL.md` against the implementation | Not done. An independent review of the agent was done (A-9); there is none of the whole system |
| 8 | The integration is merged on `feature/dms-freeze-foundation`'s target branch | Not done. `freeze/` is not committed yet |

## Phase 2 - VM lab and UWF validation

Entry: Phase 1 merged. First task of the phase: the repository split to `visezion/DMS-Freeze` (`ARCHITECTURE.md` section 8), so the lab CI lives with the engine.

Deliverables: the VM lab of `TEST_PLAN.md` section 5 (Hyper-V or VMware, golden checkpoints, evidence capture, the VM-test guard); execution of T-01 to T-21 and
X-01 to X-17 for the UWF provider; corrected installation and recovery guides; a filled compatibility matrix.

Exit criteria:

1. T-01 to T-16, T-19, T-20 and the UWF cases of T-17 and T-18 pass on Windows 10 and 11 Enterprise or Education, with evidence per run.
2. Windows Pro and Pro Education are confirmed refused (and the Pro Education result is written into `WINDOWS_COMPATIBILITY.md`).
3. The domain-joined test (T-10) has a recorded outcome with `PersistDomainSecretKey` on and off.
4. The recovery guide was executed from scratch by someone other than its author and corrected.
5. Open items C-1 to C-9 are closed or accepted in writing.
6. No claim in any document exceeds the evidence.

## Phase 3 - Managed rollout and scale

Deliverables: complete Workstation Protection pages; schedules, blackout periods and rings; enforcement of signed device requests; MFA step-up or MFA on API login; a verifiable audit chain
(verification command, serialised writes, stored timestamp); staged rollout; engine release management; the scale test (T-21); a pilot on real lab PCs.

Exit criteria:

1. T-21 results recorded against the targets in `PERFORMANCE_BENCHMARKS.md`; any miss has an agreed action.
2. SR-02, SR-03, SR-12 and the audit requirements pass their tests.
3. A pilot (see `TEST_PLAN.md` section 6) of an agreed period ends without a device that needed recovery outside the guide.
4. Tenant isolation tests run with `DMS_STANDALONE_MODE=false` (X-15).

## Phase 4 - Driver prerequisites and pass-through prototype (in progress)

State on 2026-11-30: the toolchain (WDK from NuGet), decisions OQ-D1 to OQ-D7 (`DRIVER_DESIGN.md` section 14a), the pass-through filter, its
package, build checks and guarded VM scripts are done (`freeze/driver`). None of the exit criteria below has been run: they need the
development VM.

Prerequisites (`freeze/driver/README.md`): a WDK that matches the compiler (WDK 10.0.26100.6584 with Visual Studio 2022, or the current WDK with Visual Studio 2026, or the EWDK), disposable VMs, kernel
debugging over KDNET, a development signing method for a test VM.

Deliverables: resolve OQ-D1 to OQ-D7 in `DRIVER_DESIGN.md`; an empty-behaviour pass-through volume filter with correct PnP, power, paging and usage-notification handling; installation by the chosen route;
`!devstack` evidence of the stack order on each target build; Driver Verifier runs.

Exit criteria:

1. The filter attaches to a **secondary** test volume only, passes every IRP through, and detaches cleanly.
2. `!devstack` output recorded for Windows 10 22H2 and the Windows 11 builds in the support list; the filter position relative to `fvevol` and `volsnap` is no longer a gap.
3. Driver Verifier (standard set plus low-resources, pending I/O, IRP logging, deadlock detection) is clean for the full pass-through test run.
4. Removal and rollback are demonstrated from a running system and from WinRE.

## Phase 5 - Native copy-on-write on non-boot volumes (Blocked)

Deliverables: the storage-engine core compiled into the driver; RAM overlay; control block on the chosen medium; data-volume protection with the IRP table of `DRIVER_DESIGN.md` section 6; BypassIO veto; TRIM interception;
the engine's native provider and the driver handshake; native versions of T-01 to T-06 and T-11 to T-13 on a data volume.

Exit criteria:

1. Baseline-integrity proof (offline hash before and after) passes for every scenario, including exhaustion, power loss and TRIM.
2. Driver Verifier with all listed options is clean while the acceptance tests run; CodeQL Must-Fix suite is clean.
3. The build is HVCI-compatible and loads with memory integrity on (pre-production signed, Secure Boot on).
4. `fsutil bypassio state /v` shows BypassIO disabled with the filter attached (X-09).

## Phase 6 - Native protection of the system volume (Blocked)

Deliverables: boot-start loading and registration; protection of the system volume; BitLocker behaviour (filter above `fvevol`); decisions on Safe Mode, pagefile, crash dump and hibernation; the recovery procedure of
`RECOVERY_GUIDE.md` R11 proven; fail-open behaviour and `ERROR_NORMAL`.

Exit criteria:

1. T-17 to T-20 pass for the native provider on Generation 2 VMs with Secure Boot and memory integrity on.
2. A fault-injection campaign (power loss at random points, repeated restarts, disk full) produces no `INACCESSIBLE_BOOT_DEVICE` and no baseline change.
3. The offline removal procedure works with and without BitLocker and was executed by a second person.
4. The decisions OQ-D2 (Safe Mode) and OQ-D6 (dump filter) are written into the design and the limitations.

## Phase 7 - Signing, certification and release engineering (Blocked)

Deliverables: EV certificate; Hardware Dev Center registration; attestation-signed pilot builds; HLK runs with the matching kit and playlist, including the HVCI readiness test; submission for WHCP signing; installer and engine signing;
a release pipeline in CI with pinned dependencies, locked restore, published hashes and an SBOM.

Exit criteria:

1. A production-signed driver loads on retail Windows 11 with Secure Boot and memory integrity on, under the driver policy in force at the time (re-check Microsoft's pages; the April 2026 change may have moved).
2. HLK results attached to the release; Static Tools Logo test passed.
3. Engine install refuses unsigned or mismatched artifacts (SR-05, X-17).

## Phase 8 - Production hardening and extended features

Candidates, to be prioritised after phases 3 and 7: persistent-space provisioning, first-class Windows Update and idle-time tasks, local schedule store, report export and alerts, ephemeral-key encryption of a disk overlay,
a dump filter if needed, ARM64 evaluation, Windows feature-update handling, upgrade testing across Windows releases, performance tuning against measured data, long-term support policy.

Exit criteria (general availability): documented support matrix with evidence for every supported build; a support and security-fix process; the limitations list reviewed; every acceptance test repeated on the release candidate.

## Risks to the plan

| Risk | Effect | Response |
|---|---|---|
| No signing certificate or Partner Center access | Phase 7 never completes; production use of the native driver impossible | Keep the UWF path complete and supported; start certificate procurement during Phase 3 |
| Microsoft changes driver-signing policy again | Rework of Phase 7 | Re-read the policy pages at the start of Phase 7; plan for HLK/WHCP |
| Class-wide filter installation does not pass INF verification | Phase 4 stalls | Try both documented routes early (`DRIVER_DESIGN.md` section 5.2) |
| UWF behaves differently from its documentation | Phase 2 findings force design changes | Record evidence, fix the engine, update the guides |
| Test fixtures keep failing | CI never gates | Treat repair as a Phase 1 exit criterion |
