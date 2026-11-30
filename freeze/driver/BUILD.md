# Building and lab-testing the DMS Freeze volume filter (Phase 4)

Phase 4 is the pass-through prototype (`docs/DEVELOPMENT_ROADMAP.md`): a WDM upper filter that attaches to one secondary volume, sends
every request down unchanged, counts what it passed, and detaches cleanly. **It protects nothing.** It exists to prove the attachment,
the PnP, power and paging handling, the package and the removal before any copy-on-write code is added (Phase 5).

Building is safe on any machine: nothing is loaded, installed or registered. Installing is done **only in a disposable development VM**.

## 1. Toolchain

| Item | Version used | How it was obtained |
|---|---|---|
| Compiler and linker | Visual Studio Community 2022 17.14, MSVC 14.44 | Already installed |
| Windows Driver Kit | 10.0.26100.6584, the kit Microsoft pairs with Visual Studio 2022 | NuGet package `Microsoft.Windows.WDK.x64`, extracted, not installed |
| `signtool` | 10.0.26100.6584 | NuGet package `Microsoft.Windows.SDK.BuildTools`, extracted |

The WDK is not installed on the development host, because installing it needs administrator rights and changes the machine. The
Visual Studio driver project type (`WindowsKernelModeDriver10.0`) comes from the WDK component of the Visual Studio installer, so
`build.ps1` calls `cl` and `link` directly instead of using a `.vcxproj`.

Get the packages (about 1.2 GB once extracted; put them on a drive with room):

```powershell
$dir = 'F:\wdk\packages'
foreach ($id in 'microsoft.windows.wdk.x64', 'microsoft.windows.sdk.buildtools') {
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

1. Compiles `src\DmsFreezeFlt.c` with `/kernel /W4 /WX /GS /guard:cf` against the WDK kernel headers (Release `/O2`, or `-Configuration Debug`).
2. With `-Analyze`: the compiler's code analysis with the WDK driver rules (`WindowsPrefast`). The kit headers are excluded; a finding
   in this driver's code fails the build.
3. Links `DmsFreezeFlt.sys` (`/DRIVER /SUBSYSTEM:NATIVE`, entry `GsDriverEntry`, `ntoskrnl.lib hal.lib wdmsec.lib`).
4. Checks the PE layout that memory integrity (HVCI) requires: no section both writable and executable, 0x1000 section alignment,
   NX compatible.
5. Stamps the INF (`stampinf`), validates it with `InfVerif /w`, and creates the catalog with `Inf2Cat` for Windows 10 1809 to
   Windows 11 24H2.
6. With `-TestSignPfx`: test-signs the `.sys` and the `.cat`.

The package is `<OutDir>\package\<Configuration>`: `DmsFreezeFlt.sys`, `.inf`, `.cat`, `.pdb`.

## 3. Test signing (development VMs only)

A test signature loads only where test signing is on, and test signing needs Secure Boot off. That is a disposable development VM,
never a real computer, and never the release route (`docs/DRIVER_DESIGN.md` sections 9.1 and 12, item 2).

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
3. Add a second virtual disk (10 GB), bring it online, and format it as `D:` (NTFS). It holds no paging file.
4. Copy the package folder, the `.cer` and `freeze\driver\scripts` into the VM.

## 5. Install, test, remove

In an elevated PowerShell inside the VM:

```powershell
$env:DMS_FREEZE_VM_TESTS = '1'
cd C:\dmsfz\scripts
.\Install-TestFilter.ps1 -PackagePath C:\dmsfz\package -Volume D: -EnableTestSigning     # first time only, then restart the VM
.\Install-TestFilter.ps1 -PackagePath C:\dmsfz\package -Volume D: -TestCertificate C:\dmsfz\DmsFreezeTest.cer
.\Test-PassThrough.ps1 -Volume D: -RestartCycles 5
.\Remove-TestFilter.ps1
```

Every script first checks that it runs elevated in a VM that has the marker file and `DMS_FREEZE_VM_TESTS=1`, and refuses the system
volume, a volume with a paging file and the Windows volume.

- `Install-TestFilter.ps1` adds the package to the driver store (`pnputil /add-driver /install`), appends `DmsFreezeFlt` to the
  `UpperFilters` of that one volume's device (never the class, never overwriting another filter), records the previous list in
  `C:\ProgramData\DmsFreezeFltTest\state.json`, restarts the volume, and prints the driver stack and the driver's status.
- `Test-PassThrough.ps1` checks exit criterion 1 of Phase 4: the control device answers (protocol 1, pass-through only, a volume
  attached), the device stack holds the filter, files of awkward sizes written with write-through read back with the same SHA-256, the
  driver's counters grew, and after each of several volume restarts (a remove and a fresh attach) the filter is back and the files are
  unchanged. It writes `report.json` and exits non-zero on any failure.
- `Remove-TestFilter.ps1` takes the filter out of that device's `UpperFilters` (keeping any other filter), restarts the volume, and
  removes the package (`pnputil /delete-driver <oem#.inf> /uninstall`).

## 6. Driver Verifier

Phase 4 exit criterion 3. In the VM, after installing and before running the test:

```powershell
verifier /flags 0x20FBB /driver DmsFreezeFlt.sys    # the standard set (0x209BB) plus force pending I/O (0x200) and IRP logging (0x400)
verifier /query                                     # after the restart: confirm the settings are active
```

For a second run add randomized low-resources simulation (`0x4`, so `/flags 0x20FBF`). Remove with `verifier /reset`
and restart. A bug check under Verifier is a result: keep the dump (`C:\Windows\MEMORY.DMP`) and analyse it with WinDbg (`!analyze -v`).

## 7. If the VM misbehaves

1. Restore the snapshot. That is what it is for.
2. Without a snapshot: boot Safe Mode. The filter never attaches there (decision OQ-D2), so the volume works, and
   `Remove-TestFilter.ps1` runs there too.
3. Offline, from Windows RE: `reg load HKLM\OFFLINE C:\Windows\System32\config\SYSTEM`, then under
   `HKLM\OFFLINE\ControlSet001\Enum\STORAGE\Volume\<instance>` remove `DmsFreezeFlt` from `UpperFilters` (or set
   `HKLM\OFFLINE\ControlSet001\Services\DmsFreezeFlt\Start` to 4), `reg unload HKLM\OFFLINE`, restart. The instance id is in
   `C:\ProgramData\DmsFreezeFltTest\state.json`.

Because the filter is attached to a secondary data volume only and is demand-start, a broken filter can make `D:` unusable but cannot
stop Windows from booting.

## 8. What has been checked, and what has not

Recorded in `docs/TEST_RESULTS.md` (section "Kernel driver"). In short: the build, code analysis, the PE checks, `InfVerif` and
`Inf2Cat` ran on the development host. **The driver has not been loaded anywhere yet.** Everything in sections 4 to 6 is still to do.
