# DMS Freeze - Test Results

These are the results of the final integration runs on branch `feature/dms-freeze-foundation` (base commit `8d2a571`), recorded on
2026-11-27 and 2026-11-28. Every number here comes from a run on the machine described below. Nothing was run on UWF-capable
hardware or in a virtual machine. The dashboard pages were looked at in one browser engine, in an isolated copy of the backend
(section 5.5). Section 6 lists what is not tested.

## 1. Test machine

| Item | Value |
|---|---|
| Machine | The owner's development workstation (not a test machine), so nothing that changes system state was run |
| Windows | Windows 10 Pro 22H2, build 19045, x64, UEFI, Secure Boot off, not domain-joined |
| Rights | Standard (not elevated) |
| UWF | Not available: Microsoft documents UWF for Enterprise, Education and IoT Enterprise only |
| Toolchain | .NET SDK 10.0.201 (projects target `net8.0-windows`); PHP 8.2.12 with Laravel 11.48.0 (tests use in-memory SQLite); Visual Studio Build Tools 2026 (18.12) for the storage engine |
| Not available | A virtual machine, the Windows Driver Kit (WDK), a driver-signing certificate |
| Antivirus | Norton with Behavioral Protection, which deleted four backend test files during the work. All four were restored from its quarantine on 2026-11-28 and are in the results (section 5.3) |

## 2. Summary

| Component | Command | Result |
|---|---|---|
| Engine: build | `dotnet build freeze/Dms.Freeze.sln --no-incremental` | 0 warnings, 0 errors (warnings are errors in this solution) |
| Engine: tests | `dotnet test freeze/Dms.Freeze.sln` | 1441 passed, 0 failed, 7 skipped (1448 tests) |
| Engine: opt-in real-machine probes | `DMS_FREEZE_VM_TESTS=1 dotnet test freeze/Dms.Freeze.sln --filter ...` (the 7 skipped tests) | 7 passed, read-only (section 3.2) |
| Kernel driver (Phase 4 pass-through prototype) | `freeze/driver/build.ps1 -Analyze` | Builds in Release and Debug; driver code analysis clean; PE, `InfVerif` and `Inf2Cat` checks pass. Never loaded (section 4a) |
| Storage engine | `freeze/storage-engine/build.cmd` | All steps passed: release build 65 of 65, AddressSanitizer build 65 of 65 |
| Agent: build | `dotnet build agent/Dms.Agent.sln --no-incremental` | 0 warnings, 0 errors |
| Agent: tests | `dotnet test agent/Dms.Agent.sln` | 679 passed, 0 failed, 0 skipped |
| Agent: package | `dotnet publish` of `Dms.Agent.Service`, self-contained `win-x64` (the flags `backend/scripts/build-agent.ps1` uses) | `Dms.Freeze.Client.dll` and `Dms.Freeze.Core.dll` are in the output and in `Dms.Agent.Service.deps.json` |
| Backend: standalone mode (the default) | `php artisan test` | 913 passed, 7 failed, 23 skipped (9418 assertions). The 7 failures are older than this work (section 5.2) |
| Backend: multi-tenant mode | `DMS_STANDALONE_MODE=false php artisan test` | 936 passed, 7 failed, 0 skipped (9543 assertions). The same 7 failures (section 5.2) |
| Backend: asset build | `vite build` (what `npm run build` runs), into a scratch folder | Succeeds (section 5.4) |
| Dashboard: browser check | Headless Microsoft Edge 158 (Chromium) on an isolated copy with sample data (section 5.5) | 104 captures at 1440x900 and 390x844: no console error, every page answered 200. The layout defects found were fixed |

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

## 4a. Kernel driver (`freeze/driver`, Phase 4 pass-through prototype)

Run on 2026-11-30 on the development host. **The driver was not loaded, installed or registered anywhere**; these are build-time checks only.

| Check | Command | Result |
|---|---|---|
| Toolchain | WDK 10.0.26100.6584 and SDK build tools from NuGet, extracted to a scratch folder; Visual Studio Community 2022 17.14 (MSVC 14.44) | Nothing installed |
| Build, Release and Debug | `driver\build.ps1 -Analyze -TestSignPfx ...` | Compiled with `/kernel /W4 /WX /GS /guard:cf`, linked; both configurations |
| Code analysis | `/analyze` with the WDK driver rules (`WindowsPrefast`), kit headers excluded | No finding in the driver's code. Two findings were false positives for filter drivers and are suppressed at the site with the reason: the device object "leak" (owned by the device stack after attach) and a null completion-routine context (always passed) |
| Layout of the status structure | `C_ASSERT` on size 112 and the field offsets the user-mode parser reads | Holds |
| PE layout for memory integrity | `dumpbin /headers` in `build.ps1` | No section both writable and executable; 0x1000 section alignment; NX compatible |
| Imports | `dumpbin /imports` | Documented kernel exports only (`ntoskrnl`), including `InitSafeBootMode`; the rest come from Microsoft's `wdmsec.lib` behind `IoCreateDeviceSecure` |
| INF | `InfVerif /w` and `InfVerif /h` | Valid in both modes (Windows Driver and WHQL signature requirements, rules of OS build 10.0.26200) |
| Catalog | `Inf2Cat /os:10_RS5_X64,10_VB_X64,10_CO_X64,10_NI_X64,10_GE_X64` | Signability test passed, no errors or warnings |
| Test signature | `signtool sign /fd SHA256` with a self-made code-signing certificate (files only, in no certificate store) | Signed. `signtool verify` on the host fails with an untrusted root, as it must: the host does not trust the test certificate |
| VM scripts | PowerShell parser on all scripts; the read-only helpers run on the host | No parse error. On the host: the guard refuses (not elevated, not a VM), the system volume is refused, the volume lookup and the status query work, and `DEVPKEY_Device_Stack` of a data volume reads `volsnap > volume > iorate > fvevol > volmgr` (`DRIVER_DESIGN.md` section 3.2) |
| Independent review | A reviewer read the driver, INF and IOCTL header against the WDM filter rules | No definite bug. Taken up: compile-time layout checks. Recorded: the control device cannot be recreated while a handle to the previous one is open (`KNOWN_LIMITATIONS.md`) |

Not run at that time: everything that needs the development VM. Section 4b has the first VM runs.

## 4b. Kernel driver on the lab VM (Phase 5 RAM overlay, 2026-11-30)

**Machine:** VMware Workstation VM, Windows 11 Education build 26300, 4 vCPU, 7.9 GB RAM, UEFI with Secure Boot **off**, test signing **on**
(checked in the running kernel: `CodeIntegrityOptions` 0x280207), BitLocker device encryption turned off, data disk `E:` (NTFS, 10 GB, label
`DMSDATA`). Driver `DmsFreezeFlt.sys` 0.2.0-phase5, protocol 2, test-signed with an end-entity certificate (`BUILD.md` section 3), SHA-256
`c9b260bb7237429491417646d88f703d31e9f627cc825a6ee75d820a7e4cd9ee`. A snapshot was taken before the first load. Nothing ran on the development host.

**Driver alone (lab scripts):**

| Step | Command | Result |
|---|---|---|
| First load | a temporary kernel service on the `.sys` (removed again) | Loaded (`RUNNING`); `sc stop` answers 1052, as for any PnP driver. First attempt failed with 577 because the first restart after `bcdedit` had not applied test signing |
| Install and attach | `Install-TestFilter.ps1 -Volume E:` | Package `oem3.inf`; `UpperFilters` of E: = `DmsFreezeFlt`; stack top first `volsnap > DmsFreezeFlt > volume > iorate > fvevol > volmgr`; status IOCTL: protocol 2, 1 attached, 0 failures, version `0.2.0-phase5` |
| Freeze | `Test-RamOverlay.ps1 -Stage Freeze` (256 MiB) after a device restart | `protected`, overlay 268435456 bytes, level normal, LastError 0 |
| Write in the frozen session | `-Stage Write`: 1 MiB of a 4 MiB baseline overwritten, a new file created | Visible in the session; 13 writes redirected, 1.07 MiB overlay used, 0 failed |
| Restart, restored | `-Stage VerifyRestored` | Baseline SHA-256 identical to the original (`366C7592...C5E0`), new file gone, volume protected again |
| Thaw | `-Stage Thaw`, `-Stage VerifyThawed` | Removing the value needed a VM restart (pnputil: reboot required, 3010); then `pass_through`, and a file written in that session survived the next restart |
| Removal | `Remove-TestFilter.ps1` | `UpperFilters` empty, package deleted |

The evidence file of `Test-RamOverlay.ps1` is `C:\ProgramData\DmsFreezeFltTest\overlay-test.json` on the VM.

**Through the product (lab dashboard → agent 1.5.0 → engine → driver):** the VM ran the dashboard's one-click agent installer and enrolled.
Every step below was a dashboard command (`/api/v1/protection`, the same services as the pages):

| Step | Result |
|---|---|
| Engine install 0.2.0, upgrades to 0.2.1, 0.2.2, 0.2.3 | Each succeeded within one check-in; the release page reads the bundled driver from `driver/driver.json` |
| `configure` provider `native`, E: protected, RAM overlay, `disable_fast_startup` | Succeeded; Fast Startup off |
| `set_mode frozen` (0.2.0) | **Failed**: E: did not resolve to a device (`CM_DRP` code 0x0E instead of 0x0F). Fixed in 0.2.1 |
| `set_mode frozen` + restart (0.2.1) | **E: went offline** after the restart (problem code 32): the filter was attached but the driver was never installed, because a registry key the engine itself had created was taken for "installed". E: was recovered by removing the entry; no data lost. Fixed in 0.2.2 (CHANGELOG) |
| `set_mode thawed` without a driver (0.2.1) | Refused (`driver_not_installed`). Fixed in 0.2.2: verified no-op |
| `set_mode frozen` (0.2.2), then a dashboard restart | Driver installed by the engine first (driver store, service, binary), then the filter, then the value (1024 MiB). After the restart the dashboard showed E: `protected` via the native driver, control device open, 0 attach failures |
| Writes in the frozen session | Dashboard: overlay 2.09 MB used, 59 writes redirected, 0 failed |
| Dashboard restart | E: restored: baseline SHA-256 back to the original, the session's file gone; reported `protected` again |
| Display status | `error` on 0.2.2 from a false `driver_filter_without_driver`; fixed in 0.2.3 |
| `set_mode thawed` + restart, upgrade to 0.2.3, `set_mode frozen` + restart | Thawed: E: `pass_through`; after the upgrade and freeze the dashboard shows `protected` with no error |
| Pages with this device | Overview, Protected Devices, Device Detail, Volume Management, Policies, Releases, Reports, Events render (HTTP 200) with the native-driver card, fleet block and release driver |

Not run yet: Driver Verifier, overlay exhaustion and the `protection_failed` fail-open path, a paging file or crash dump on a protected volume,
hibernation, Windows 10, removal from Windows RE, a real browser session on the new native-driver page sections, CodeQL, HLK.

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
| Standalone (default) | 830: 825 passed, 5 skipped | 113: 88 passed, 7 failed, 18 skipped |
| Multi-tenant (`DMS_STANDALONE_MODE=false`) | 830: 830 passed | 113: 106 passed, 7 failed |

- These are the last runs of 2026-11-28: after the four test files deleted by the antivirus were restored (section 5.3), after the fix for F-18, the repair
  of the tenant-isolation fixtures (`IMPLEMENTATION_STATUS.md`) and the dashboard fixes of the browser check (section 5.5), whose Device Detail test is one
  of the 830 protection tests. The runs before the restore had 799 protection tests and 78 existing tests.
- The 113 existing tests include the 10 of `tests/Feature/Api/DeviceRequestSigningTest.php`, added with the F-18 fix: a verified request renews an expiring
  key, unsigned and badly signed requests do not, a device with monthly check-ins is still accepted after 18 months with `required_for_all`, an expired key
  is refused or logged with the reason `signing_key_expired`, and the `dms:device-keys:renew` command. With the renewal call removed, the two renewal tests fail.
- The protection numbers include the tests added with the fixes for findings S-1, S-2, S-3, S-5 and S-6 (`IMPLEMENTATION_STATUS.md`),
  among them signed and unsigned check-ins that carry a different recovery key, and the 30 tests of the restored `ProtectionCommandApiTest`.
- The skipped tests in standalone mode are tenant-isolation tests. They run only in multi-tenant mode, where all of them run.
- Every failure is older than this work. On 2026-11-28 each one was reproduced on the base commit (its `backend/` extracted with `git archive` and run with the
  same `vendor/` and the same test files):
  - in both modes, `PolicyAndSoftwareLifecycleTest` (5: two extensionless-installer tests, the Notepad++ architecture test, the recurring power-schedule
    preset, and scheduled-task quote escaping) and `PolicyJobRerunNormalizationTest` (2: quote escaping). They test behaviour that the product code does not
    have, in software deployment, inventory, the policy catalog and scheduled tasks, which this work does not touch, so they were left. CI runs
    `php artisan test` in standalone mode (`.env.example`), so its backend job fails on these seven until they are fixed;
  - in multi-tenant mode only, `JobsTenantIsolationTest` (3) and `SettingsTenantIsolationTest` (2) failed because their fixtures created users without a
    role, so the permission middleware answered 403. Since the fixture repair of 2026-11-28 (a role in the user's own tenant with only `jobs.read` and
    `jobs.write`, `GrantsAdminRole::grantTenantPermissions`) they pass.
- At the base commit, `php artisan test` gave 52 passed, 33 failed, 18 skipped. Nearly every failure was the same 403 from users created
  without a role. Eight existing test files now grant a role through `tests/Support/GrantsAdminRole.php`. This changes test fixtures
  only, not product code.

### 5.3 Test files the antivirus deleted

While the suite was running on 2026-11-27, Norton Behavioral Protection reported `IDP.Generic` on `php.exe` and deleted four backend test files from the
working tree. They are PHPUnit tests from this repository, so the detection is taken to be a false positive. The fourth file was not noticed missing at the
time, so it was neither committed nor counted. On 2026-11-28 all four were restored from Norton's quarantine, run again and committed:

| File | Tests | Result on 2026-11-28 |
|---|---|---|
| `backend/tests/Feature/Protection/ProtectionCommandApiTest.php` (written during this work) | 30 | 30 passed in both modes. It covers `/api/v1/protection/commands`: bulk creation, `Idempotency-Key` replays, duplicates and skipped devices, the error envelope, the permission each action needs, approvals, listing, filtering and cancelling |
| `backend/tests/Feature/Web/EndpointIntelligencePagesTest.php` | 8 | 8 passed in both modes. At the base commit, without the role fixture, all 8 failed with 403 (users created without a role) |
| `backend/tests/Feature/PolicyAndSoftwareLifecycleTest.php` | 15 | 10 passed, 5 failed; the same 5 fail on the base commit (section 5.2) |
| `backend/tests/Feature/Web/PolicyJobRerunNormalizationTest.php` | 2 | 2 failed; the same 2 fail on the base commit (section 5.2) |

A correction to the earlier version of this section: the backup ref `refs/backup/dms-freeze-wip-20261127-1608` did not hold the role fixture for
`EndpointIntelligencePagesTest.php` (it held the file unchanged); only the quarantined copy had it. The fixture was applied again: the six tests that only
render pages act as super-admin, and the two tests that grant specific permissions (`autonomy.manage`; `assistant.use` and three `remediation.*` permissions)
keep exactly those permissions, with the user row reloaded so that the guard sees `is_active`.

### 5.4 Asset build

The dashboard's CSS comes from Tailwind, which scans the Blade views when the assets are built. On 2026-11-28 the build was run into a scratch folder
(`vite build --outDir`), so `public/build` was not touched. It succeeded with the local `node_modules` (Vite 5.4.21; `package-lock.json` pins Vite 8.0.8,
which `npm ci` installs; that was not run). The fresh CSS has 54 classes that the asset build in the working copy, made before the protection pages existed,
lacks (among them table minimum widths, grid layouts and status colours of the new pages), and it lacks none that the old build had. Every colour utility
named in a view or PHP class changed by this work is in it. So a manual installation must run `npm run build` after updating; the Docker deployment runs
`npm ci && npm run build` itself. The pages were then looked at in a browser (section 5.5).

### 5.5 Browser check

On 2026-11-28 the dashboard was rendered in a browser for the first time. The run used an isolated copy, so the working copy's `.env`, database and
`public/build` and the XAMPP installation were not touched:

- the backend of the committed tree, extracted with `git archive` into a scratch folder, with copies of `vendor/` and `node_modules/`, its own `.env`
  (an SQLite file, file sessions and cache, standalone mode), `migrate --seed` and a fresh `npm run build`;
- sample data made through the app's own services: 30 devices whose check-in reports went through the protection ingestion (every display status, an
  exhausted overlay, a device protected on C: only, an unsupported edition, one that never reported, a 49-character host name), commands in every status
  including one waiting for approval, a running maintenance, schedules with run history, blackout periods, three engine releases, recovery operations and
  five groups;
- `php artisan serve` on 127.0.0.1, and headless Microsoft Edge 158 with a throwaway profile, driven over the DevTools protocol by a small Node script that
  logged in through the login form. The scripts stayed in the scratch folder and are not part of the repository.

Looked at: the twelve pages and their sub-pages (device, group, schedule and batch pages, the create and edit forms, a filter, a second page, an empty
result), the review step of five disruptive actions on a whole group, the recovery response page and the app's confirmation dialogs, the Workstation
Protection card on Device Detail, Job Detail of protection jobs, the protection section of `/admin/docs`, and the sidebar and the phone menu. Each at
1440x900 and 390x844 in the light theme (104 captures), and part of them in the dark theme, with a computed contrast scan of 24 pages. Most desktop
captures and a part of the phone captures were looked at as images; the other phone captures were checked by measurement (page width, the elements that
stick out, tables inside their scrolling box, CSS classes missing from the build, console).

Defects found and fixed:

| # | Where | What was wrong | Fix |
|---|---|---|---|
| 1 | Every protection page | The page grew to 2236 px in a 1440 px window (2034 px on a 390 px phone) and squeezed the sidebar. The tab strip and wide tables set the minimum width of the layout's `<main>`, so they never scrolled inside their own boxes | `contain: inline-size` on the page and `min-width: 0` on `<main>` for protection pages (`partials/theme.blade.php`) |
| 2 | Protected Devices, group page | "Select all" did nothing: its script ran before the table existed | The box is looked up when it is used (`partials/action-bar.blade.php`) |
| 3 | Every paginated list | The default pager's responsive classes are not in the Tailwind build (its view is in `vendor/`), so the phone and the desktop pager showed at once and overlapped | A pager of its own on the 14 lists (`partials/pagination.blade.php`) |
| 4 | Device Detail, Reports (phone) | A table in a one-column grid stretched the column to 586 to 730 px | `min-width: 0` on grid items |
| 5 | Policies, Device Detail, long titles (phone) | A long group name, policy target, schedule name or host name ran off its card or pushed the menu buttons off the screen | Badges that hold a typed name wrap; the phone top bar truncates the title |
| 6 | Recovery approvals, batch page | The note field took the whole row and pushed Approve and Reject onto other lines | The field keeps its width class |
| 7 | Recovery response (phone) | The 10-digit code ran past its box at 390 and 320 px | The digits follow the screen width, up to their desktop size |
| 8 | Dark theme | Unreadable: secondary buttons (contrast 1.65:1), labels (2.3:1), hints and column heads (3.6:1), the active-release panel and two maintenance panels (about 1:1), the Protected badge on Device Detail (2.7:1) | Dark-theme rules with the app's theme colours |
| 9 | Device Detail, maintenance runs | The Schedule column said "Schedule" instead of the schedule's name | `ProtectionDeviceQuery::detail` looks the names up, as the schedule pages do (test `test_the_detail_page_names_the_schedule_of_each_maintenance_run`) |
| 10 | Job Detail (phone) | A long job type such as `protection_set_local_password` made the page 455 px wide | The heading breaks inside the name |

Fixes 1 to 8 were confirmed by capturing the pages again: every protection page is then exactly as wide as the window (1425 of 1425 px and 390 of 390 px).
Fix 10 was confirmed with the same flex layout in headless Edge (in a 350 px box, 359 px wide without the change and 350 px with it). Fix 9 is covered by
its test.

The fixes for findings S-1, S-2 and S-6 (`IMPLEMENTATION_STATUS.md`) were seen on the pages: Job Detail of a protection job has no Re-run button and shows the
console password hash as `[redacted]`, and the engine-uninstall review step says that an approval is always needed and that the settings let the requester
approve their own request. "Forget stored key" (S-5) was not seen, because it appears only after a refused key.

Seen and left:

- `/admin/docs` is 462 px wide on a phone because of sections outside Workstation Protection. The protection section fits.
- The causes in the shared admin layout: `<main>` and the phone top bar need `min-w-0`, and Tailwind does not scan the vendor pagination views. Fixing them
  there would change every admin page, so the protection pages work around them (fixes 1, 3 and 5).
- Cosmetic: the "Delivery options" and "More filters" disclosures look like plain labels; the axis labels of the 30-day chart wrap; across the app the brand's
  sky text on pale sky reaches only about 2.4 to 2.8:1 and white on amber-600 buttons 3.2:1; Job Detail's "failed" run chip is hard to read in the dark theme.

Console and network: no console error and no uncaught exception on any capture, and every page answered 200. Three requests for the JavaScript bundle were
reset by the single-threaded development server; they loaded when the pages were captured again.

Not checked: Firefox and Safari, tablet widths, keyboard and screen-reader use, printing, a deployment behind Apache with the working copy's `public/build`,
more than 30 devices, and submitting the forms. No command was created; the only submission was a recovery response for a sample device in the scratch
database. The layout fixes use CSS `:has()` and `contain: inline-size`, which need Chrome or Edge 105, Safari 15.4 or Firefox 121 or later.

## 6. Not tested

| Area | Why |
|---|---|
| UWF on a supported edition (Enterprise, Education, IoT Enterprise) | No such machine or VM was available. All UWF behaviour is tested against fakes and the read-only probe. The acceptance tests in `TEST_PLAN.md` (T-01 to T-15, X-01 and others) are still to be run on a disposable VM |
| Native kernel driver | The Phase 4 pass-through prototype was built and checked statically (section 4a) but never loaded: that needs the development VM. Copy-on-write does not exist. A release signature needs an EV certificate and a Hardware Dev Center account. Secure Boot and driver signature enforcement were not, and must not be, bypassed on a real computer |
| Dashboard pages beyond one browser engine | The pages were looked at in headless Edge (Chromium) only (section 5.5). Firefox, Safari, tablet widths, keyboard and screen-reader use, and submitting the forms were not checked |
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
npm run build                                   (replaces public/build; to only check it: node_modules/.bin/vite build --outDir <empty folder>)
```

Run the opt-in real-machine probes (`DMS_FREEZE_VM_TESTS=1`) only on a machine you can spare, preferably a disposable VM. They are
read-only, but they exist to exercise the real machine.
