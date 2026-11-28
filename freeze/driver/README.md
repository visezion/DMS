# DMS Freeze kernel driver

## Status: BLOCKED. Not implemented. No driver code exists.

This directory deliberately contains only this file. Do not add driver sources, an INF, a project file or a binary until every item in
"Prerequisites" is met **and** the open questions in `docs/DRIVER_DESIGN.md` section 14 have a written decision.

Why it is blocked, in one table (verified on 2026-11-27):

| Missing | Evidence |
|---|---|
| Windows Driver Kit | `C:\Program Files (x86)\Windows Kits\10\Include` contains only SDK folders (10.0.19041.0, 10.0.22621.0, 10.0.26100.0); the kernel-mode header folder (`km`) does not exist |
| Driver-signing certificate and Hardware Dev Center account | none |
| Disposable test VMs and a kernel-debugging setup | none |
| A machine on which a boot-start storage filter may safely fail | the only machine is the owner's primary Windows 10 Pro workstation |

What to read instead:

- `docs/DRIVER_DESIGN.md`: the architecture review (storage stack, attachment point, IRP handling, loading, crash dump and hibernation, BitLocker, Secure Boot, HVCI, signing, recovery, forbidden techniques, risk register).
- `docs/STORAGE_ENGINE_DESIGN.md` and `storage-engine/`: the portable C reference of the copy-on-write core, with user-mode tests. It is the part that can be reviewed and tested today. It is not a driver.
- `docs/RECOVERY_GUIDE.md` R11: the intended offline removal procedure, unproven.

## Prerequisites

All of these are needed before the first line of driver code. Versions are those Microsoft documents as of 2026-11-27; re-read the pages when the work starts.

### 1. Build toolchain

Source: https://learn.microsoft.com/en-us/windows-hardware/drivers/download-the-wdk (page updated 2026-11-23).

| Option | What Microsoft states |
|---|---|
| Visual Studio 2022 | Use **WDK 26100.6584** (listed under "Other WDK Downloads"). The development host has Visual Studio Community 2022 17.14.45. The WDK is delivered as an individual component ("Windows Driver Kit") of the Visual Studio installer from 17.11. The page describes the "Desktop development with C++" workload for Visual Studio 2026; the same workload is expected for 2022 but that was not verified. |
| Visual Studio 2026 | Use the latest WDK (**28000.3231** at the time of the page). The host has Visual Studio Build Tools 2026 (18.12.1); whether the WDK component can be added to Build Tools was **not verified**. The page also warns about a compiler issue (MSVC 14.52, warning C4392) in some builds. |
| Enterprise WDK (EWDK) | A standalone, self-contained command-line environment (an ISO mounted from a drive volume) that includes Visual Studio Build Tools, the SDK and the WDK. It needs no installation of the kits and is the least invasive way to run a **compile-only** check. It does not provide a signing certificate or a test machine, so it does not unblock the driver. |
| WDK from NuGet | Available from version 10.0.26100.1. |

Kit versioning rule: the **build number** of the Windows SDK must match the build number of the WDK. The host has an SDK folder `10.0.26100.0`, which matches a 26100 WDK by build number; the QFE need not match unless a later header is required. Install the matching SDK from Microsoft if the build numbers differ.

### 2. Test machines

- At least two Generation 2 virtual machines (Hyper-V or VMware): a **development** profile with Secure Boot off, test signing on and kernel debugging over KDNET; a **validation** profile with Secure Boot and memory integrity on running a pre-production or certified build. Windows 10 22H2 and the current Windows 11 builds, each with BitLocker-capable (vTPM) configuration.
- Checkpoints (standard, not production, for filter tests) and a way to hash the system volume offline to prove the baseline was not written (`docs/TEST_PLAN.md` section 5).
- WinDbg with symbols; the `kdnet` utility on each target; Driver Verifier available on every target.
- Never the owner's workstation.

### 3. Signing

| Item | Source |
|---|---|
| An **EV code-signing certificate** from a listed certification authority (Certum, DigiCert, GlobalSign, IdenTrust, Sectigo, SSL.com), registered on a Hardware Dev Center (Partner Center) account. "To submit binaries for attestation signing, your Hardware Dev Center dashboard account must have at least one EV certificate associated with it." The same applies to HLK submissions. | https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-reqs |
| Hardware Dev Center registration: an Entra ID global administrator, a legal contact, company verification (or a D-U-N-S number), acceptance of the program agreements, upload of the EV certificate. | https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/hardware-program-register |
| **Attestation signing** for pilots and test: a CAB signed with the EV certificate. Documented as "for testing purposes only", not publishable to Windows Update for retail, not Windows Certified, and not accepted for filter drivers on Windows Server 2016 and later. | https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-attestation , https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/driver-signing-offerings |
| **HLK certification (WHCP)** for production. The Windows Hardware Lab Kit with a matching kit and playlist, a software-device target for filter drivers, the HVCI readiness test, then a signed submission package. | https://learn.microsoft.com/en-us/windows-hardware/test/hlk/ |
| Policy to re-check at the start of the work: since April 2026 the Windows Driver Policy no longer trusts cross-signed certificate authorities by default for kernel-mode driver signing, and the enforcement text names WHCP-signed and allow-listed cross-signed drivers. It is **not documented** whether an attestation-signed driver loads on retail Windows 11 once that policy enforces. | https://support.microsoft.com/windows/the-windows-driver-policy-ecd2a78c-750c-415d-93f2-e37302ce0443 |

Test signing is for development VMs only and does not work with Secure Boot on.

### 4. Decisions to record first

`docs/DRIVER_DESIGN.md` section 14: where the control block and engine state live (OQ-D1), Safe Mode registration (OQ-D2), the installation route for a class-wide filter (OQ-D3), disk-overlay encryption (OQ-D4), per-volume overlay budgets (OQ-D5), a dump filter (OQ-D6), `audit_only` (OQ-D7), TRIM reporting (OQ-D8) and the write-path inventory (OQ-D9).

### 5. Process rules

- No driver code lands without the prerequisites above and a decision record.
- Forbidden techniques (`docs/DRIVER_DESIGN.md` section 12) apply to every change: no hooking or patching, no weakening of code integrity, no hiding, no undocumented structures, no raw-access IOCTL, no baseline writes, no cross-session overlays, no kernel networking, no self-defence that blocks removal.
- WDM, C, kernel-compatible subset, the same sources as the storage-engine reference. Boot-start, `SERVICE_ERROR_NORMAL`, fail open and report.
- Driver Verifier clean, CodeQL (Must-Fix) clean, HVCI-compatible, HLK passed before any signed release.
- Every behaviour claim links to lab evidence. No claim without it.

## When the prerequisites are met

Planned contents of this directory (not created): `src/` (WDM sources), `inf/` (the driver package and installer-application sources), `tests/` (kernel-mode test scaffolding), and a `BUILD.md` produced from the real build. The phases that deliver it are 4 to 7 in `docs/DEVELOPMENT_ROADMAP.md`.
