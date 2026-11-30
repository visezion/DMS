# DMS Freeze kernel driver

## Status: Phase 6 (protocol 3, `0.3.1-phase6`): system volume, encrypted disk overlay, pass-through extents, control block. Built and statically checked; **never loaded on any machine**.

Protocol 3 (contract: `docs/PHASE6_DESIGN.md`; design and decisions: `docs/DRIVER_DESIGN.md` sections 14a and 16) adds to the Phase 5 RAM overlay:

- a **layout** per volume (`Parameters\Layout\<instance id>`, REG_BINARY, validated completely: magic, version, CRC32C, aligned non-overlapping extents inside the volume, exactly one control extent) with a legacy fallback to the protocol 2 `Volumes` value;
- **pass-through extents**: reads and writes inside the layout's extents (the control block, the overlay medium, persistent files) go to the device unchanged even while frozen; requests that straddle an extent boundary are split by the worker (MDL mapped once, completed once);
- the persistent **control block** (the storage engine's `dmsfz_ctl`, two CRC32C slots, fail-safe FROZEN) read and advanced at every volume start: frozen, thawed, or thawed for N restarts; `IOCTL_DMSFZ_SET_NEXT_STATE` (0x8F5AA040, `FILE_WRITE_ACCESS`, same SYSTEM + Administrators ACL) commits the next boot's mode at any time and returns the volume status read back;
- a **disk overlay** over the layout's overlay extents (one logical medium, the engine's disk backend, session generation from the control block, random boot id, previous-session data never served), **encrypted** with a per-boot AES-256-XTS key (CNG, non-paged memory only, wiped at stop);
- the **system volume**: boot start (the engine sets `Start = 0`; the INF keeps demand start), no user-mode or file-system dependency at volume start, never failing `DriverEntry`, never attaching in Safe Mode, no pageable code in the data path (checked by `build.ps1`), a RAM overlay committed completely at start, preallocated scratch images, CNG in dispatch-level mode, paging requests handled as ordinary reads and writes;
- TRIM on a frozen volume drops overlay blocks only (OQ-D8); the inventory of write-capable IOCTL paths (OQ-D9) is in `DRIVER_DESIGN.md` section 16.5.

Exhaustion fails writes with `STATUS_DISK_FULL`, never writes the baseline, and reports level `EXHAUSTED`. Structure sizes pinned by `C_ASSERT`s: status 112, volume status 512 (new fields at 464 to 504), volume list 8200, set-next-state 416.
`SIGNING.md` is the owner's step-by-step for the Microsoft signature (EV certificate, Partner Center, attestation CAB, HLK, custom kernel signers, why test signing is lab-only); `build.ps1 -SubmissionCab -ReleaseSignThumbprint <sha1>` produces and signs what it needs.
**Nothing here has run on Windows yet**: the VM lab procedure (`BUILD.md` sections 6 and 7, `scripts\Test-Protocol3.ps1`, `Enable-Verifier.ps1`) is the next step, and what it must prove is listed in `docs/IMPLEMENTATION_STATUS.md` D3. Phase 5 itself (RAM overlay on a secondary volume) was proven on the lab VM (`docs/TEST_RESULTS.md` section 4b).

### Phase 5 note (kept for the structure it introduced)

Phase 5 turned the pass-through filter into a frozen volume: a volume configured in `HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Volumes`
(one REG_DWORD per volume, value name = the volume's device instance id, data = overlay MiB) sends its writes into a RAM overlay that is discarded when the volume stops.
The engine's native provider (`freeze/src/Dms.Freeze.Core/Providers/Native`) is the user mode half: it resolves a drive letter to that instance id, appends `DmsFreezeFlt`
to that one device's `UpperFilters`, and reads the driver back through `IOCTL_DMSFZ_GET_STATUS` / `GET_VOLUMES`. A release built with `scripts/build-release.ps1 -DriverPackage <package dir>`
carries the package in `driver\` with `driver.json` (`"signing": "test"`); the engine installs it with `pnputil` when a configuration asks for the native provider.
The Phase 4 text below describes the structure of the filter (attach, pass-through dispatch, PnP, power, control device), which Phases 5 and 6 keep.
### Phase 4 history: pass-through prototype. Built and statically checked.

`src/DmsFreezeFlt.c` is a WDM volume upper filter that attaches to one secondary volume, passes every request down unchanged, counts what
it passed, and detaches cleanly (Phase 4 of `docs/DEVELOPMENT_ROADMAP.md`). **It does not protect anything**: there is no copy-on-write
and no overlay yet, it says so in its status (`DMSFZ_CAP_PASS_THROUGH_ONLY`), and the engine's native provider still reports itself as not
available. The block-level protection (Phase 5), the system volume (Phase 6) and a signed release (Phase 7) are not started.

| Contents | What it is |
|---|---|
| `src/DmsFreezeFlt.c`, `src/DmsFreezeFlt.h` | The filter: AddDevice (never in Safe Mode, fail open), pass-through dispatch with a remove lock, PnP (start, remove, device-usage notification), power, and a control device for SYSTEM and Administrators that exists while a volume is filtered |
| `src/DmsFreezeFltProtect.c`, `...Io.c`, `...Crypto.c`, `...Platform.c`, `...Layout.c/.h` | Protocol 3: layout and control block at volume start, the frozen data path and worker, raw I/O to the device below and the raw-extent medium, the per-boot overlay encryption, the engine's platform shim, the portable layout parser and request splitter (host-tested by `tests\test_layout.c`) |
| `SIGNING.md` | Owner steps for the release signature |
| `include/DmsFreezeFltIoctl.h` | The control interface shared with user mode: `\\.\DmsFreezeFlt`, one read-only `METHOD_BUFFERED` status IOCTL (protocol 1, capabilities, attached volumes, attach failures, counters, version). No IOCTL touches volume data or kernel memory |
| `inf/DmsFreezeFlt.inf` | A primitive driver package: installs the `DmsFreezeFlt` service (kernel driver, demand start, `SERVICE_ERROR_NORMAL`) from the driver store. It attaches to no device by itself |
| `build.ps1` | Build and package checks (section "Build" of `BUILD.md`) |
| `scripts/` | Install, pass-through test and removal for a **disposable development VM**, with guards that refuse any other machine |
| `BUILD.md` | Toolchain, build, test signing, the VM procedure, Driver Verifier, recovery |

What has been checked is in `docs/TEST_RESULTS.md` ("Kernel driver"): compiled with `/W4 /WX` against WDK 10.0.26100, code analysis with
the WDK driver rules clean, PE layout fit for memory integrity, `InfVerif /w` and `/h` valid, catalog created for Windows 10 1809 to
Windows 11 24H2, test signature applied. The real volume stack of the development host was read (read-only) to confirm where a
device-level upper filter lands.

## Prerequisites, and where each stands

### 1. Build toolchain: met (without installing anything)

Source: https://learn.microsoft.com/en-us/windows-hardware/drivers/download-the-wdk (page updated 2026-11-23).

Microsoft pairs **WDK 10.0.26100.6584** with Visual Studio 2022. The development host has Visual Studio Community 2022 17.14 (MSVC 14.44).
The WDK is used from its NuGet packages (`Microsoft.Windows.WDK.x64` and `Microsoft.Windows.SDK.BuildTools` 10.0.26100.6584), extracted
outside the repository; nothing was installed. The Visual Studio driver project type needs the WDK component of the Visual Studio
installer (administrator rights), so `build.ps1` calls `cl` and `link` directly. Kit versioning rule: the build number of the SDK must
match the WDK's (26100 here).

Other documented options, not used: Visual Studio 2026 with WDK 28000 (the host has Build Tools 2026 18.12; Microsoft warns about
MSVC 14.52 warning C4392 in some builds), and the Enterprise WDK ISO.

### 2. Test machines: being set up by the owner

- A **development** VM (Secure Boot off, test signing on, optionally kernel debugging over KDNET) for this driver, and a **validation** VM
  (Secure Boot and memory integrity on) for signed builds later. Windows 10 22H2 and current Windows 11 builds, with a vTPM for BitLocker.
- Checkpoints (standard, not production, for filter tests) and a way to hash a volume offline to prove the baseline was not written
  (`docs/TEST_PLAN.md` section 5).
- WinDbg with symbols, `kdnet`, Driver Verifier.
- Never the owner's workstation. The scripts refuse to run on a machine that is not a VM with the marker file and `DMS_FREEZE_VM_TESTS=1`.

### 3. Signing: test signing works for the development VM; a release signature needs the owner

For the development VM a self-made test certificate is enough (`BUILD.md` section 3). It only loads with test signing on, which needs
Secure Boot off, so it can never run on a normal computer. Nothing else is needed for Phases 4 to 6 in the lab.

A driver that loads on ordinary university PCs needs a Microsoft signature, and only the university can obtain it:

| Step | Who | Source |
|---|---|---|
| Buy an **EV code-signing certificate** from a listed certification authority (Certum, DigiCert, GlobalSign, IdenTrust, Sectigo, SSL.com). It is issued to the organisation after identity checks and comes on a hardware token or in a cloud HSM | The university (legal entity), IT and procurement | https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-reqs |
| Register in the **Hardware Dev Center** (Partner Center): an Entra ID global administrator, a legal contact, company verification (or a D-U-N-S number), the program agreements, then upload the EV certificate | The university's Microsoft tenant administrator | https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/hardware-program-register |
| **Attestation signing** for pilots: submit a CAB (driver, INF, PDB) signed with the EV certificate; Microsoft signs it. "For testing purposes only", not Windows Certified, not for Windows Update retail, not accepted for filter drivers on Windows Server 2016 and later | Developer, with the EV token | https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-attestation |
| **HLK certification (WHCP)** for production: the Windows Hardware Lab Kit (a controller and test clients), the software-device target for filter drivers, the HVCI readiness test, then a signed submission | Developer and a lab | https://learn.microsoft.com/en-us/windows-hardware/test/hlk/ |
| Re-check the policy first: since April 2026 Windows no longer trusts cross-signed certificate authorities by default for kernel drivers, and it is **not documented** whether an attestation-signed driver loads on retail Windows 11 once that enforces | Developer | https://support.microsoft.com/windows/the-windows-driver-policy-ecd2a78c-750c-415d-93f2-e37302ce0443 |

A private fleet may instead use App Control custom kernel signers (`docs/DRIVER_DESIGN.md` section 9.2). Test signing, disabling Secure
Boot or disabling signature enforcement on real computers is not an option (section 12 of the design, and the product rules).

### 4. Decisions: recorded

`docs/DRIVER_DESIGN.md` section 14 lists the open questions and section 14a records the decisions taken for Phases 4 and 5 (OQ-D1 to
OQ-D7). OQ-D8 and OQ-D9 are decided in Phase 6 (14a and section 16.5), still to be confirmed in the lab; OQ-D4 is superseded by section 16.

### 5. Process rules

- Forbidden techniques (`docs/DRIVER_DESIGN.md` section 12) apply to every change: no hooking or patching, no weakening of code integrity,
  no hiding, no undocumented structures, no raw-access IOCTL, no baseline writes, no cross-session overlays, no kernel networking, no
  self-defence that blocks removal.
- WDM, C, kernel-compatible subset, the same sources as the storage-engine reference. `SERVICE_ERROR_NORMAL`, fail open and report.
- Driver Verifier clean, CodeQL (Must-Fix) clean, HVCI-compatible, HLK passed before any signed release.
- Every behaviour claim links to lab evidence. No claim without it.

## Next steps

1. The VM lab for protocol 3 (`BUILD.md` section 6): `scripts\Test-Protocol3.ps1` stages for the RAM and the disk overlay, pass-through extents,
   control-block changes while frozen, thaw countdown, exhaustion; then everything again under Driver Verifier (`scripts\Enable-Verifier.ps1`).
   Record the device stack on each Windows build and confirm the OQ-D8/OQ-D9 decisions.
2. The system volume on a snapshotted VM (`BUILD.md` section 7), driven by the engine, and the WinRE removal steps of `docs/RECOVERY_GUIDE.md` R11a.
3. In parallel, the university starts the EV certificate and Hardware Dev Center registration, which take weeks (`SIGNING.md`).