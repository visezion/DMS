# Building and lab-testing the DMS Freeze volume filter (Phase 6, protocol 3)

The driver (`0.3.0-phase6`) is a WDM upper filter for volumes: a configured volume is frozen (its writes go into a RAM overlay or an
encrypted overlay on a raw extent of the volume itself, discarded at restart), with pass-through extents for persistent files, a persistent
control block that decides each boot's mode, and support for the system volume (`docs/PHASE6_DESIGN.md`, `docs/DRIVER_DESIGN.md`
section 16). History: Phase 4 was the pass-through prototype, Phase 5 the RAM overlay on secondary volumes.

Building is safe on any machine: nothing is loaded, installed or registered. Installing is done **only in a disposable development VM**,
and the system-volume tests only on a VM that has a snapshot (section 7).

## 1. Toolchain

| Item | Version used | How it was obtained |
|---|---|---|
| Compiler and linker | Visual Studio Community 2022 17.14, MSVC 14.44 | Already installed |
| Windows Driver Kit | 10.0.26100.6584, the kit Microsoft pairs with Visual Studio 2022 | NuGet package `Microsoft.Windows.WDK.x64`, extracted, not installed |
| `signtool`, `makecab` | 10.0.26100.6584 / Windows | NuGet package `Microsoft.Windows.SDK.BuildTools`, extracted / in Windows |
| SDK headers (CNG `bcrypt.h`, storage headers) | 10.0.26100.6584 | NuGet package `Microsoft.Windows.SDK.CPP`, extracted |

The WDK is not installed on the development host, because installing it needs administrator rights and changes the machine. The
Visual Studio driver project type (`WindowsKernelModeDriver10.0`) comes from the WDK component of the Visual Studio installer, so
`build.ps1` calls `cl` and `link` directly instead of using a `.vcxproj`.

Get the packages (about 1.2 GB once extracted; put them on a drive with room):

```powershell
$dir = 'F:\wdk\packages'
foreach ($id in 'microsoft.windows.wdk.x64', 'microsoft.windows.sdk.buildtools', 'microsoft.windows.sdk.cpp', 'microsoft.windows.sdk.cpp.x64') {
    $nupkg = "$env:TEMP\$id.10.0.26100.6584.nupkg"
    Invoke-WebRequest "https://api.nuget.org/v3-flatcontainer/$id/10.0.26100.6584/$id.10.0.26100.6584.nupkg" -OutFile $nupkg
    Expand-Archive $nupkg -DestinationPath "$dir\$id.10.0.26100.6584"
}
```

## 2. Build

```powershell
cd freeze\driver
.\build.ps1 -WdkPackages F:\wdk\packages -OutDir F:\wdk\out -Analyze
```

What it does, and fails on:

1. Compiles the six driver sources (`DmsFreezeFlt.c`, `...Protect.c`, `...Platform.c`, `...Io.c`, `...Crypto.c`, `...Layout.c`) and the storage-engine
   reference (`freeze/storage-engine/src`: engine, block map, slot map, RAM and disk overlay, CRC32C, control block) with `/kernel /W4 /WX /GS /guard:cf`
   against the WDK kernel headers (Release `/O2`, or `-Configuration Debug`).
2. With `-Analyze`: the compiler's code analysis with the WDK driver rules (`WindowsPrefast`) over the driver, and `/analyze` over the engine. The kit headers
   are excluded; a finding in this project's code fails the build.
3. Links `DmsFreezeFlt.sys` (`/DRIVER /SUBSYSTEM:NATIVE`, entry `GsDriverEntry`, `ntoskrnl.lib hal.lib wdmsec.lib cng.lib`).
4. Checks the PE layout that memory integrity (HVCI) requires: no section both writable and executable, 0x1000 section alignment, NX compatible; and that
   **no object file of the driver or the engine has a pageable (`PAGE*`) section** (the frozen system volume's worker must never page-fault on its own
   volume, `docs/DRIVER_DESIGN.md` section 16.6). The image itself has a PAGE section from `wdmsec.lib`; the build says so.
5. Host tests (user mode, nothing loaded): `tests\test_layout.c` checks every validation rule of the layout blob and the splitting of requests at extent
   boundaries (`-SkipHostTests` skips it).
6. Stamps the INF (`stampinf`, version 0.3.0.0), validates it with `InfVerif /w` (and `/h` was checked by hand, see `docs/TEST_RESULTS.md`), and creates
   the catalog with `Inf2Cat` for Windows 10 1809 to Windows 11 24H2.
7. With `-TestSignPfx`: test-signs the `.sys` and the `.cat`. With `-ReleaseSignThumbprint <sha1>`: signs them with the EV certificate (token or store).
8. With `-SubmissionCab`: builds the Partner Center attestation CAB `<OutDir>\submission\DmsFreezeFlt-<version>.cab` (see `SIGNING.md`).

The package is `<OutDir>\package\<Configuration>`: `DmsFreezeFlt.sys`, `.inf`, `.cat`, `.pdb`. The storage engine's own tests are `freeze\storage-engine\build.cmd`.

The complete command used for lab builds (the password is in `F:\DMS\tools\wdk\testcert\pfx-password.txt`):

```powershell
.\build.ps1 -WdkPackages F:\DMS\tools\wdk\packages -OutDir F:\DMS\tools\wdk\out -Analyze `
    -TestSignPfx F:\DMS\tools\wdk\testcert\DmsFreezeTest.pfx -TestSignPassword (Get-Content F:\DMS\tools\wdk\testcert\pfx-password.txt -Raw).Trim()
```

## 3. Test signing (development VMs only)

A test signature loads only where test signing is on, and test signing needs Secure Boot off. That is a disposable development VM,
never a real computer, and never the release route (`docs/DRIVER_DESIGN.md` sections 9.1 and 12, item 2; `SIGNING.md` section 7).

Create a throwaway code-signing certificate as files, without touching any certificate store (OpenSSL ships with Git for Windows).
It must be an **end-entity** certificate (`CA:FALSE`): OpenSSL's default `req -x509` profile marks it as a CA, and `pnputil` then refuses
the package with `0x80096019` (`TRUST_E_BASIC_CONSTRAINTS`, "A certificate's basic constraint extension has not been observed"), seen on
the lab VM on 2026-11-30. Use an explicit extension section:

```bash
cat > testcert.cnf <<'EOF'
[ req ]
distinguished_name = dn
x509_extensions = codesign
prompt = no
[ dn ]
CN = DMS Freeze Test Signing (development VMs only)
[ codesign ]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = codeSigning
subjectKeyIdentifier = hash
EOF
openssl req -x509 -newkey rsa:3072 -sha256 -days 365 -nodes -config testcert.cnf -keyout test.key -out test.pem
openssl pkcs12 -export -out DmsFreezeTest.pfx -inkey test.key -in test.pem -passout pass:<password>
openssl x509 -in test.pem -outform der -out DmsFreezeTest.cer
```

Then `.\build.ps1 ... -TestSignPfx DmsFreezeTest.pfx -TestSignPassword <password>`; without `-TestSignPfx` the package is unsigned.
Keep the `.pfx` out of the repository (`freeze/driver/.gitignore`). Only the `.cer` goes to the VM, into **both** `Root` and
`TrustedPublisher` of the local machine (`certutil -addstore Root DmsFreezeTest.cer` and `certutil -addstore TrustedPublisher DmsFreezeTest.cer`);
without `TrustedPublisher` a non-interactive `pnputil` fails with "The publisher of an Authenticode(tm) signed catalog has not yet been
established as trusted". After `bcdedit /set testsigning on`, check that the running kernel really has it
(`NtQuerySystemInformation(SystemCodeIntegrityInformation)` option `0x2`): on the lab VM the first restart after the change did not apply it
and a second one did.

## 4. The development VM

Use a **separate** VM, or a linked clone of the UWF test VM, because the driver work needs Secure Boot **off** and the UWF tests need it on:

1. VMware: VM settings, Options, Advanced: firmware UEFI, **Secure Boot off**. Take a snapshot `dev-golden` first.
2. In the VM, as administrator: `New-Item C:\DMS-FREEZE-TEST-VM.txt -Value 'Disposable DMS Freeze driver test VM'`.
3. Add a second virtual disk (10 GB or more; the disk-overlay and exhaustion tests want 1 GB or more), bring it online, and format it as `E:` (NTFS, a
   **fresh** volume so that the preallocated files are not fragmented). It holds no paging file.
4. Copy the package folder, the `.cer` and `freeze\driver\scripts` into the VM.

## 5. Install, test, remove (phases 4 and 5 scripts)

In an elevated PowerShell inside the VM:

```powershell
$env:DMS_FREEZE_VM_TESTS = '1'
cd C:\dmsfz\scripts
.\Install-TestFilter.ps1 -PackagePath C:\dmsfz\package -Volume E: -EnableTestSigning     # first time only, then restart the VM
.\Install-TestFilter.ps1 -PackagePath C:\dmsfz\package -Volume E: -TestCertificate C:\dmsfz\DmsFreezeTest.cer
.\Test-PassThrough.ps1 -Volume E: -RestartCycles 5
.\Test-RamOverlay.ps1 -Volume E: -Stage Prepare        # protocol 2 (legacy Volumes value), stages in the script's help
.\Remove-TestFilter.ps1
```

Every script first checks that it runs elevated in a VM that has the marker file and `DMS_FREEZE_VM_TESTS=1`, and refuses the system
volume, a volume with a paging file and the Windows volume (the system-volume run in section 7 is done by the engine, not by these scripts).

- `Install-TestFilter.ps1` adds the package to the driver store (`pnputil /add-driver /install`), appends `DmsFreezeFlt` to the
  `UpperFilters` of that one volume's device (never the class, never overwriting another filter), records the previous list in
  `C:\ProgramData\DmsFreezeFltTest\state.json`, restarts the volume, and prints the driver stack and the driver's status.
- `Test-PassThrough.ps1` (Phase 4): the control device answers, the device stack holds the filter, files written with write-through read back with the
  same SHA-256 across volume restarts.
- `Test-RamOverlay.ps1` (Phase 5): the legacy `Parameters\Volumes` RAM overlay: prepare, freeze, write, restart, verify restored, thaw.
- `Remove-TestFilter.ps1` takes the filter out of that device's `UpperFilters` (keeping any other filter), removes this volume's `Layout` and `Volumes` values,
  restarts the volume (a volume that owns a control block needs a VM restart instead), and removes the package (`pnputil /delete-driver <oem#.inf> /uninstall`).

## 6. Lab procedure, protocol 3 (secondary volume `E:`)

`scripts\Test-Protocol3.ps1` (help: `Get-Help .\Test-Protocol3.ps1`) builds the persistent area itself, then drives every stage; the evidence goes to
`C:\ProgramData\DmsFreezeFltTest\protocol3-test.json`. A volume that owns a control block refuses to be stopped, so after the first configuration
**stages marked (restart) need a VM restart**, not a device restart. Take a snapshot first. Order:

| # | Command (`-Volume E:`) | Expected | Then |
|---|---|---|---|
| 0 | `Install-TestFilter.ps1 ...` then `Test-Protocol3.ps1 -Stage Status` | protocol 3, six capabilities (0x7E), the volume listed, `pass_through` | |
| 1 | `-Stage Prepare -OverlayType Ram` | files in `E:\DMSFreeze`, layout value, evidence `Prepare` | |
| 2 | `-Stage Freeze` | device restart; `protected`, `ram`, session frozen, control `ok`, generation >= 1 | if pnputil asks for a restart: restart the VM, then `Freeze -NoRestart` |
| 3 | `-Stage Write` | baseline file and `pass.bin` changed; `WritesRedirected` and `PassThroughWrites` grew, no failures | restart the VM |
| 4 | `-Stage VerifyRestored` | baseline restored, session file gone, `pass.bin` change persisted, generation +1 | |
| 5 | `-Stage SetNextThawed`, restart, `-Stage VerifyThawed`, restart, `-Stage VerifyThawedPersisted` | still frozen after SET_NEXT_STATE; thawed session; thawed writes persisted | |
| 6 | `-Stage SetNextFrozen`, restart, `-Stage VerifyFrozenAgain` | frozen again with the thawed writes as the new baseline | |
| 7 | `-Stage ThawRestarts -Count 2`, restart, `-Stage CountdownCheck`, restart, `CountdownCheck`, restart, `CountdownCheck` | boots 1 and 2 thawed (counting, remaining 1 then 0, next mode frozen at 0), boot 3 frozen | no extra restarts in between |
| 8 | `-Stage SetNextThawed`, restart, `-Stage Prepare -OverlayType Disk -OverlayMb 256`, restart, `-Stage Freeze -NoRestart`, `Write`, restart, `VerifyRestored` | disk overlay, `OverlayEncrypted`, same results as 2 to 4 | |
| 9 | `-Stage SetNextThawed`, restart, `-Stage Prepare -OverlayType Disk -OverlayMb 16`, restart, `Freeze -NoRestart`, `-Stage Exhaustion`, restart, `VerifyExhaustionRestored` | writes fail (disk full), level `exhausted`, baseline intact, system stable, restored | NTFS may log errors: see below |
| 10 | `-Stage Cleanup`, restart, `-Stage CleanupFiles`, `Remove-TestFilter.ps1` | clean | |

What can hang or bug-check, and how to recover (snapshot restore always works): (a) the exhaustion stage writes until the overlay is full; NTFS
may report "delayed write failed" or mark the volume dirty; it must not hang the VM or bug-check (`NTFS_FILE_SYSTEM`, `KERNEL_DATA_INPAGE_ERROR`
would be a driver finding: keep `MEMORY.DMP`, `!analyze -v`); (b) a layout with a wrong extent could make the driver write into another file's clusters:
the script reads the extents itself and the evidence lists them; if `chkdsk E:` finds damage after a stage, that is a finding; (c) if the volume does
not start (code 39/43), boot Safe Mode (the filter never attaches there) and run `Remove-TestFilter.ps1`, or remove `DmsFreezeFlt` from the volume's
`UpperFilters` offline (section 8); (d) a VM that hangs at a frozen-volume write: that is the deadlock the design rules out; capture a memory dump
(VM debugger / `NotMyFault`) before restoring.

Driver Verifier (`scripts\Enable-Verifier.ps1`, `Disable-Verifier.ps1`): standard flags (0x209BB, which include I/O verification and deadlock
detection) on `DmsFreezeFlt.sys` only; `-LowResources` adds low-resources simulation (secondary volume only). Run `Status`, steps 1 to 9 and the
restarts again with Verifier on; `verifier /querysettings` after the restart confirms it. A bug check under Verifier is a result: keep
`C:\Windows\MEMORY.DMP`, analyse with WinDbg (`!analyze -v`). Disable with `Disable-Verifier.ps1` and restart.

## 7. The system volume, on a VM that has a snapshot (the engine drives this, not these scripts)

This is the first time a boot-start volume filter of this project runs. **Take a VM snapshot (`pre-system-freeze`) first. Never do it on a machine
that is not a disposable VM.** Procedure (the engine's `docs/ADMINISTRATOR_GUIDE.md` for the product commands):

1. Install the package and the test certificate on the dev VM (sections 3 to 5), with Secure Boot off and test signing on. Check that the engine
   reports the native provider as available with `system_volume` and `boot_start` capabilities.
2. Let the engine prepare C: while thawed (`system_volume_not_ready` lists what is missing): paging file off C:, hibernation off, Fast Startup off,
   System Restore off for C:, scheduled defragmentation off, no dedicated dump file on C:, the state space created, `Start = 0` set, the layout written
   (`C:\DMSFreeze`, `Parameters\Layout`). Restart (the engine says so).
3. Check `Test-Protocol3.ps1`-style status through the engine (or `scripts\Test-Protocol3.ps1 -Stage Status` after pointing it at the C: instance id
   by hand): the volume entry has `SystemVolume` and `BootVolume` flags, `layout present`, session thawed or frozen as requested.
4. Freeze C: through the engine, restart, write a file and change an installed file, restart: both reverted. Persistent space and state space survive.
5. Thaw from frozen (`SET_NEXT_STATE` through the engine), restart, and the thawed changes persist.
6. Verifier on C: is a separate, later, run (boot-time bug check on a boot volume: recover with the snapshot or section 8).

If the VM does not boot: (1) restore the snapshot; (2) boot Safe Mode (the filter never attaches there) and remove the filter with the engine or by
hand; (3) WinRE: `docs/RECOVERY_GUIDE.md` R11a has the exact `reg load` / `reg add` / `reg delete` commands to remove `DmsFreezeFlt` from the
volume's `UpperFilters` and set the service's `Start` to 4.

## 8. If a lab VM misbehaves

1. Restore the snapshot. That is what it is for.
2. Without a snapshot: boot Safe Mode. The filter never attaches there (decision OQ-D2), so the volume works, and `Remove-TestFilter.ps1` runs there too.
3. Offline, from Windows RE: `docs/RECOVERY_GUIDE.md` R11a (volume `UpperFilters` first, then `Start` = 4). The instance id is in
   `C:\ProgramData\DmsFreezeFltTest\state.json`.

A broken filter on a secondary data volume can make that volume unusable but cannot stop Windows from booting; a broken filter on the system
volume can (section 7).

## 9. What has been checked, and what has not

Recorded in `docs/TEST_RESULTS.md` (sections "Kernel driver", 4b and the Phase 6 section when the lab has run). In short: the build, code analysis,
the PE checks, the layout host tests, the storage-engine tests, `InfVerif` and `Inf2Cat` run on the development host. Phase 5 (RAM overlay on a secondary
volume) was proven on the lab VM (Windows 11 26300). **Protocol 3 has not been loaded anywhere yet.** Sections 6 and 7 are still to do.
