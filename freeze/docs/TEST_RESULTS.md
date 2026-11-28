# DMS Freeze - Test Results

These are the results of the final integration runs on branch `feature/dms-freeze-foundation` (base commit `8d2a571`), recorded on
2026-11-27 and 2026-11-28. Every number here comes from a run on the machine described below. Nothing was run on UWF-capable
hardware, in a virtual machine or in a browser. Section 6 lists what is not tested.

## 1. Test machine

| Item | Value |
|---|---|
| Machine | The owner's development workstation (not a test machine), so nothing that changes system state was run |
| Windows | Windows 10 Pro 22H2, build 19045, x64, UEFI, Secure Boot off, not domain-joined |
| Rights | Standard (not elevated) |
| UWF | Not available: Microsoft documents UWF for Enterprise, Education and IoT Enterprise only |
| Toolchain | .NET SDK 10.0.201 (projects target `net8.0-windows`); PHP 8.2.12 with Laravel 11.48.0 (tests use in-memory SQLite); Visual Studio Build Tools 2026 (18.12) for the storage engine |
| Not available | A virtual machine, the Windows Driver Kit (WDK), a driver-signing certificate |
| Antivirus | Norton with Behavioral Protection, which quarantined three existing backend test files during the work (section 5.3) |

## 2. Summary

| Component | Command | Result |
|---|---|---|
| Engine: build | `dotnet build freeze/Dms.Freeze.sln --no-incremental` | 0 warnings, 0 errors (warnings are errors in this solution) |
| Engine: tests | `dotnet test freeze/Dms.Freeze.sln` | 1441 passed, 0 failed, 7 skipped (1448 tests) |
| Engine: opt-in real-machine probes | `DMS_FREEZE_VM_TESTS=1 dotnet test freeze/Dms.Freeze.sln --filter ...` (the 7 skipped tests) | 7 passed, read-only (section 3.2) |
| Storage engine | `freeze/storage-engine/build.cmd` | All steps passed: release build 65 of 65, AddressSanitizer build 65 of 65 |
| Agent: build | `dotnet build agent/Dms.Agent.sln --no-incremental` | 0 warnings, 0 errors |
| Agent: tests | `dotnet test agent/Dms.Agent.sln` | 679 passed, 0 failed, 0 skipped |
| Agent: package | `dotnet publish` of `Dms.Agent.Service`, self-contained `win-x64` (the flags `backend/scripts/build-agent.ps1` uses) | `Dms.Freeze.Client.dll` and `Dms.Freeze.Core.dll` are in the output and in `Dms.Agent.Service.deps.json` |
| Backend: standalone mode (the default) | `php artisan test` | 854 passed, 0 failed, 23 skipped (8837 assertions) |
| Backend: multi-tenant mode | `DMS_STANDALONE_MODE=false php artisan test` | 872 passed, 5 failed, 0 skipped (8949 assertions). The 5 failures are older than this work (section 5.2) |

## 3. Engine (`freeze/`)

### 3.1 Unit and component tests

`freeze/tests/Dms.Freeze.Tests` runs the engine, the providers, the pipe protocol, the client SDK, the console and the service loops
against fakes: UWF/CIM, registry, processes, file system, clock and pipe. The real UWF is never called. The only skipped tests are the 7
opt-in real-machine probes marked `[VmFact]`, which run only when `DMS_FREEZE_VM_TESTS=1` is set.

A timing test was flaky: `FreezeClientTests`, a read timeout of 150 ms against a response delayed by 600 ms, failed once under a
loaded parallel run. The delayed response is now held back for 3 seconds. The final run above passed.

The numbers include the tests added with the fixes for findings S-4 and S-7 (`IMPLEMENTATION_STATUS.md`): the console help text and
a configuration pushed again to a protected device (`EngineOverlayReapplyTests`, `UwfScriptTests`).

### 3.2 Real-machine probes (read-only)

The 7 `[VmFact]` tests were run once on this workstation, after checking that they only read. They parse the engine's PowerShell
scripts without running them, run the UWF read script (`Get-CimInstance` and the read-only `GetExclusions` method), read registry
values and system facts, enumerate sessions, and run the default read-only probe. All 7 passed. After the UWF overlay script changed
(finding S-7), the script parse test (`Every_script_the_engine_sends_to_powershell_is_syntactically_valid`, Windows PowerShell 5.1
parser, nothing executed) was run again and passed.

The probe's report for this machine shows the required behaviour on an unsupported edition:

| Field | Value |
|---|---|
| `providers[uwf].available` | `false`, reason `edition_unsupported` (`edition_id` `Professional`, with the supported edition list in `details`) |
| `providers[native].available` | `false`, reason `driver_not_installed` (`implemented: false`: this provider detects only) |
| `engine.installed` | `false` |
| `effective_state` | `unsupported` |

UWF is not reported as available on Windows 10 Pro, and nothing is reported as protected.

### 3.3 Release package

`freeze/scripts/build-release.ps1` produced `freeze/dist/dms-freeze-0.1.0-win-x64.zip` (SHA-256 `83132e1e076b65a8f1c4be4c37591be2028aca9da01b27ab5dc6509fc7dc51cc`).
The script's own Release build had 0 warnings and 0 errors, and its test run passed 1441, failed 0 and skipped 7. No engine source
file changed after the package was built. The package is a build output and is not committed. Its installer scripts were not run
(section 6).

## 4. Storage engine (`freeze/storage-engine/`)

The final `build.cmd` run passed every step:

| Step | Result |
|---|---|
| `/kernel` compile check | OK |
| Recursion scan | No direct or mutual recursion |
| `/analyze` | No findings |
| Release build, 65 tests | 65 passed, 0 failed in 59.2 s (master seed `0xf245559d42f10725`) |
| AddressSanitizer build, 65 tests | 65 passed, 0 failed in 315.5 s (master seed `0x20b554a85ad9ec83`) |

An earlier AddressSanitizer run had 6 failures out of 65. All 6 were in the test-rig setup, where creating the test files failed while
drive C: briefly had 0 bytes free and the antivirus was active. All 6 passed when rerun with the same master seed (`0x1462365da3bba04`).
The rig now logs the Win32 error when it cannot create or write a test file, so a host problem cannot be mistaken for an engine
defect. The full run above was made after that change.

This is a user-mode reference implementation. It shows the copy-on-write logic is correct, not that a kernel driver works (section 6).

## 5. DMS integration

### 5.1 Agent (`agent/`)

All 679 tests pass. Before this work the project had 21 tests; they all still pass. The new tests are in
`agent/src/Dms.Agent.Tests/Protection/` and use fakes only: no test starts `shutdown`, calls UWF, opens a real engine pipe or changes
a real service.

The integration work also reported two checks that the coordinator did not repeat:
- The suite was run about 250 times while flaky tests were being fixed. The final state passed 80 of 80 and then 15 of 15 consecutive
  runs.
- 66 deliberate reverts of safeguards were each caught by a failing test.

### 5.2 Backend (`backend/`)

| Mode | Protection tests (`tests/*/Protection/`) | Existing tests |
|---|---|---|
| Standalone (default) | 799: 794 passed, 5 skipped | 78: 60 passed, 18 skipped |
| Multi-tenant (`DMS_STANDALONE_MODE=false`) | 799: 799 passed | 78: 73 passed, 5 failed |

- The protection numbers include the tests added with the fixes for findings S-1, S-2, S-3, S-5 and S-6 (`IMPLEMENTATION_STATUS.md`),
  among them signed and unsigned check-ins that carry a different recovery key.
- The skipped tests in standalone mode are tenant-isolation tests. They run only in multi-tenant mode, where all of them run.
- The 5 multi-tenant failures are older than this work. The same 5 fail at the base commit: `JobsTenantIsolationTest` (3) and
  `SettingsTenantIsolationTest` (2). Their fixtures create users without a role, so the permission middleware answers 403.
- At the base commit, `php artisan test` gave 52 passed, 33 failed, 18 skipped. Nearly every failure was the same 403 from users created
  without a role. Eight existing test files now grant a role through `tests/Support/GrantsAdminRole.php`. This changes test fixtures
  only, not product code.

### 5.3 Test files quarantined by the antivirus

While the suite was running, Norton Behavioral Protection reported `IDP.Generic` (a false positive) on `php.exe` and deleted three
existing test files from the working tree:

| File | Tests | Last known result |
|---|---|---|
| `backend/tests/Feature/PolicyAndSoftwareLifecycleTest.php` | 15 | 10 passed, 5 failed. The same 5 fail at the base commit (with the role fixture applied): two extensionless-installer tests, the Notepad architecture test, the recurring power-schedule preset, and scheduled-task quote escaping |
| `backend/tests/Feature/Web/PolicyJobRerunNormalizationTest.php` | 2 | 2 failed. The same failures (quote escaping) happen at the base commit |
| `backend/tests/Feature/Web/EndpointIntelligencePagesTest.php` | 8 | 8 failed at the base commit (403: users created without a role). The role fixture was added, but the file was deleted before it could be run again |

These 25 tests are not part of the numbers above. The deletions are not committed. Copies of the three files, including the role
fixture, are kept in the git ref `refs/backup/dms-freeze-wip-20261127-1608`. To bring them back after excluding the folder in Norton,
or after restoring the files from its quarantine:

```
git checkout refs/backup/dms-freeze-wip-20261127-1608 -- backend/tests/Feature/PolicyAndSoftwareLifecycleTest.php backend/tests/Feature/Web/PolicyJobRerunNormalizationTest.php backend/tests/Feature/Web/EndpointIntelligencePagesTest.php
```

## 6. Not tested

| Area | Why |
|---|---|
| UWF on a supported edition (Enterprise, Education, IoT Enterprise) | No such machine or VM was available. All UWF behaviour is tested against fakes and the read-only probe. The acceptance tests in `TEST_PLAN.md` (T-01 to T-15, X-01 and others) are still to be run on a disposable VM |
| Native kernel driver | It is not built. Building, signing and loading it needs the WDK, a signing certificate and test VMs. Secure Boot and driver signature enforcement were not, and must not be, bypassed |
| Dashboard pages in a browser | The pages and forms (43 web routes) are covered by HTTP-level feature tests only. The Tailwind build (`npm run build`) and visual layout were not checked |
| Installers and deployment scripts | `freeze/installer/install-engine.ps1`, `uninstall-engine.ps1`, `agent/installer/windows-service-install.ps1` and the `deploy/` scripts were checked by reading, parsing or a stubbed `dotnet` only. None was run on a real machine |
| CI | The new Windows job in `.github/workflows/ci-cd.yml` has not run, because nothing was pushed |
| Performance | No measurements on protected hardware. `PERFORMANCE_BENCHMARKS.md` describes the method only |

## 7. Reproducing the runs

```
dotnet build freeze/Dms.Freeze.sln --no-incremental
dotnet test freeze/Dms.Freeze.sln
dotnet build agent/Dms.Agent.sln --no-incremental
dotnet test agent/Dms.Agent.sln
freeze\storage-engine\build.cmd
cd backend
php artisan test
DMS_STANDALONE_MODE=false php artisan test      (PowerShell: $env:DMS_STANDALONE_MODE='false'; php artisan test)
```

Run the opt-in real-machine probes (`DMS_FREEZE_VM_TESTS=1`) only on a machine you can spare, preferably a disposable VM. They are
read-only, but they exist to exercise the real machine.
