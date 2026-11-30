# DMS Freeze

DMS Freeze is reboot-to-restore protection for Windows workstations. With protection on, changes made to a protected volume (software, settings,
files) are discarded at restart, and the volume returns to the state it had when it was frozen. It is an original implementation, built as a second
product next to the Device Management System (DMS): the **DMS Freeze engine** protects one machine and works with no DMS server; the **DMS Workstation
Protection module** adds fleet control, scheduling, reporting, approvals and audit.

**Status: foundation iteration, integrated on 2026-11-28. The code is written and covered by automated tests that use fakes. Nothing in this directory has been validated on a protected Windows machine.**
The development host runs Windows 10 Pro, on which the Windows Unified Write Filter is unavailable, and it has no signing certificate and no test VMs yet. The kernel
driver exists only as a Phase 4 pass-through prototype (built with the WDK from NuGet) that protects nothing and has not been loaded on any machine. What has and has not been built and tested is recorded in `docs/IMPLEMENTATION_STATUS.md` and `docs/TEST_RESULTS.md`; the list of limits is
`docs/KNOWN_LIMITATIONS.md`. This is not a claim of feature parity with any commercial product.

## Rules the product follows

- Original implementation. No vendor code, text or branding.
- Two protection providers: Microsoft Unified Write Filter (UWF) and a native block-level copy-on-write filter driver. Only the UWF provider exists; the native provider detects the driver and cannot freeze anything.
- The engine works without the DMS server, and protection stays in force when the server, the network or the DMS agent is unavailable.
- A device is reported `protected` only when the provider has read the state back and confirmed it for the current boot session.
- Overlay exhaustion never writes to the baseline.
- Recovery and removal are always possible for authorised administrators.
- Not a rootkit: no hidden processes, no hidden service, no evasion.
- Reboot-to-restore does not replace antivirus, EDR or backups.
- No validation claim without evidence.

## What works today and what does not

| Component | State |
|---|---|
| Integration contract v1 | Written (`docs/INTEGRATION_CONTRACT.md`), authoritative. Amended at integration |
| Engine core, service, client SDK, console | Implemented in `src/`, with automated tests in `tests/`. Never run against a real UWF |
| UWF provider | Implemented (CIM first, `uwfmgr.exe` as the fallback). Supports Windows Enterprise, Education and IoT Enterprise only. Not run on a real UWF machine |
| Native provider | Detection only. It cannot freeze anything |
| Native storage engine (C reference) | Implemented in `storage-engine/`; user-mode tests only (`docs/STORAGE_ENGINE_DESIGN.md`) |
| **Kernel driver** | **Phase 4 pass-through prototype only: builds and passes the static checks, protects nothing, never loaded** (`driver/README.md`, `docs/DRIVER_DESIGN.md`) |
| Installer and release scripts | Written in `installer/` and `scripts/`. The installer scripts have never been executed |
| DMS server module and agent integration | Implemented in `backend/` and `agent/` of the DMS repository. Open items are in `docs/IMPLEMENTATION_STATUS.md` |

Not supported in this build: the modes `thawed_locked` and `audit_only`, `lock_users` in maintenance, persistent spaces, and a tray application. Windows Pro and Pro Education cannot use the UWF
provider; they would need the native driver.

## Layout

```
freeze/
  README.md                  this file
  CHANGELOG.md               what 0.1.0 contains
  Dms.Freeze.sln             .NET solution
  global.json                SDK pin
  NuGet.Config               package sources (the offline cache agent/.nuget/packages is read first)
  Directory.Build.props      shared build settings (net8.0-windows, warnings as errors, version)
  src/
    Dms.Freeze.Core/         state machine, providers, persistence, recovery codes, exclusions, reports, protocol
    Dms.Freeze.Service/      Windows service DmsFreeze and the local API host (named pipe)
    Dms.Freeze.Client/       named-pipe client SDK (used by the DMS agent and the console)
    Dms.Freeze.Console/      local console dmsfreeze.exe
  tests/
    Dms.Freeze.Tests/        xUnit tests with fakes (some use a real in-process pipe and temporary files)
  storage-engine/            portable C17 block-level copy-on-write core, tests, micro-benchmark, build.cmd
  driver/                    kernel driver: Phase 4 pass-through prototype, package, build and VM test scripts
  installer/                 install-engine.ps1, uninstall-engine.ps1
  scripts/                   build-release.ps1
  dist/                      release package output (ignored by git)
  docs/                      documentation (below)
```

## Documentation

| Document | Content |
|---|---|
| `docs/INTEGRATION_CONTRACT.md` | Authoritative contract: components, modes and states, report schema, job types, local API summary, recovery codes, permissions, safety rules |
| `docs/API_DOCUMENTATION.md` | Index of the three interfaces (contract, local engine API, DMS protection API) and where to find an answer |
| `docs/api/LOCAL_ENGINE_API.md`, `docs/api/DMS_PROTECTION_API.md` | The local engine API (named pipe, console, SDK) and the server REST API |
| `docs/ARCHITECTURE.md` | Components, trust boundaries, data flows, provider model, state machine, persistence and exclusions, standalone versus managed, repository split plan |
| `docs/DRIVER_DESIGN.md` | Technical review required before any driver code: storage stack, attachment point, IRP handling, signing, recovery, forbidden techniques, risk register |
| `docs/STORAGE_ENGINE_DESIGN.md` | The C reference engine |
| `docs/WINDOWS_COMPATIBILITY.md` | UWF edition support, domain-join guidance, Fast Startup, native targets, the honest tested matrix |
| `docs/SECURITY_MODEL.md`, `docs/THREAT_MODEL.md` | Security objectives and controls; STRIDE analysis |
| `docs/TEST_PLAN.md` | Test strategy, the acceptance tests T-01 to T-21 and additional tests X-01 to X-17, VM lab design, and the map of automated coverage |
| `docs/TEST_RESULTS.md` | Results of the integration runs: what ran, on which machine, and what was not tested |
| `docs/RECOVERY_GUIDE.md` | Recovery procedures for both providers |
| `docs/INSTALLATION_GUIDE.md`, `docs/ADMINISTRATOR_GUIDE.md`, `docs/STANDALONE_DEPLOYMENT.md` | Operator guides, checked against the code but not against a real installation |
| `docs/FEATURE_PARITY_MATRIX.md` | What two commercial products document, versus what DMS Freeze does today. It does not claim parity |
| `docs/DEVELOPMENT_ROADMAP.md` | Eight phases, current position, exit criteria |
| `docs/KNOWN_LIMITATIONS.md` | Environment blockers, scope boundaries and open items |
| `docs/PERFORMANCE_BENCHMARKS.md` | Methodology and proposed targets; no data yet |
| `docs/IMPLEMENTATION_STATUS.md` | Baseline audit of the DMS code base, the implementation status of DMS Freeze, contract issue resolutions and agent deviations |
| `CHANGELOG.md` | What release 0.1.0 contains |

## Building and testing (safe on the development host)

These commands only build and run user-mode tests. They do not install anything, enable any Windows feature or touch a volume.

- .NET engine, console, client and tests: `dotnet build freeze/Dms.Freeze.sln`, then `dotnet test freeze/Dms.Freeze.sln` (from the repository root; from this directory use `Dms.Freeze.sln`).
  The SDK is pinned in `global.json` (version 10.0.103 with roll-forward to the latest feature band); the target framework is `net8.0-windows`. Warnings are errors.
- Agent tests (the agent references the client SDK): `dotnet test agent/Dms.Agent.sln`.
- Storage engine: `freeze\storage-engine\build.cmd` (MSVC, C17, warnings as errors; it also runs the `cl /kernel` compile check, an import check, a static scan, the tests, an AddressSanitizer build of
  the tests and a user-mode micro-benchmark; options are listed at the top of the script).
- Release package: `powershell -File freeze\scripts\build-release.ps1` builds, tests and publishes the service and console self-contained for `win-x64` and writes
  `freeze\dist\dms-freeze-<version>-win-x64.zip` and its `.sha256`. It installs nothing.
- Backend tests for the module: `cd backend`, then `php artisan test`. The tenant-isolation tests skip in standalone mode; run them with `DMS_STANDALONE_MODE=false` (PowerShell: `$env:DMS_STANDALONE_MODE='false'`).

A small set of engine tests that **read** the real machine (the UWF read script, registry values, sessions, the probe) is skipped unless `DMS_FREEZE_VM_TESTS=1` is set. They change nothing, but they exist to
touch the real machine: run them on a machine you can spare. No test that changes machine state exists yet; those belong in a disposable VM (`docs/TEST_PLAN.md`).
Do not run `dism /enable-feature`, mutating `uwfmgr` commands, `bcdedit`, `sc create`, `pnputil`, `manage-bde`, `shutdown`, `diskpart`, or anything that installs a driver or service on the development host.
That includes `installer\install-engine.ps1`.

## Where this is going

Phase 1 (foundation) is code complete and its exit criteria are not all met (`docs/DEVELOPMENT_ROADMAP.md`). Phase 2 needs a VM lab with Windows Enterprise or Education media. Phases 4 to 7, which
cover the native driver, depend on a WDK, test VMs and a signing certificate that the project does not have yet.

The plan is to move this directory to its own repository, `visezion/DMS-Freeze`, after the integration iteration is merged (`docs/ARCHITECTURE.md` section 8).
