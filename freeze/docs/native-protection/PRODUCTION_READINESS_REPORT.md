# DMS Native Protection (`vhdx`): Production Readiness Report

Date: 2026-11-30. Engine 0.4.0 (0.4.1 in progress).

## Verdict: EXPERIMENTAL. NOT production-ready.

The core mechanism works in one lab VM. Nearly everything that decides production readiness (Secure Boot ON, Memory Integrity ON, power loss, restart-cycle statistics, physical hardware, Windows 10, updates, performance, tamper tests, legal review) has not been done. Two requirements are not achievable under the constraints (BitLocker with native VHDX boot; prevention of administrator/offline tampering without a kernel filter).

## 1. Lab evidence so far

Machine: VMware VM, Windows 11 Pro build 26300, UEFI, **Secure Boot OFF at the time**, 7.9 GB RAM, host NTFS volume about 73 GB. One VM, one hypervisor, one disk type.

| # | Evidence | Result |
|---|---|---|
| E1 | Windows 11 Pro applied from `install.wim` index 6 into a dynamic 64 GB `base.vhdx` with DISM | Done |
| E2 | Native boot of the baseline failed at first: Windows expands a dynamic VHDX to its maximum size at boot and the host lacked space. `HKLM\SYSTEM\CurrentControlSet\Services\FsDepends\Parameters\VirtualDiskExpandOnMount=4` in the baseline fixed it | Fixed, now set offline by provisioning |
| E3 | Native boot of the baseline and of a differencing child works; inside the VHDX OS the host partition is `E:`, page file `E:\pagefile.sys`; new DHCP address (.180 vs .200) because each is a new Windows instance | Verified |
| E4 | Creating child B (differencing of the baseline) while booted from child A works (about 2.1 to 2.2 s). Creating a child of the baseline while the baseline itself is booted fails ("in use") | Verified (design depends on the first, refuses the second) |
| E5 | Restore: a file on C:, an HKLM\SOFTWARE key and a scheduled task created in a frozen session were gone after restart; a file in `\DMSNative\persist` on the host volume persisted | Verified |
| E6 | `dmsfreeze vhdx provision` (engine 0.4.0) from the service OS, end to end: base moved to `\DMSNative\base\base-v1.vhdx`, ExpandOnMount set offline, engine state moved behind junctions with volume-GUID targets resolved inside the VHDX OS, child-a, frozen/thaw/transition entries, control files, default = frozen | Verified |
| E7 | The engine rotated automatically after boot (child-b created about 30 s after boot) | Verified once |
| E8 | Bugs found and fixed or being fixed: VirtDisk v2 parameters required; dynamic-expansion boot failure; exclusion planner refused engine junctions; `booted_from` enum wire format; unconfigured device on a frozen child reported "unsupported" (safety gap; 0.4.1) | Fixed except the last, in progress |
| E9 | Power-loss / abrupt crash test | **Not done** (software crash attempts were blocked; hypervisor hard reset pending) |
| E10 | Not done: Secure Boot ON, Memory Integrity ON, restart-cycle runs, updates in maintenance, Windows 10, physical hardware, benchmarks, tamper tests | Open |

Earlier kernel-driver lab runs (`../TEST_RESULTS.md` 4a, 4b) belong to the other provider and are not evidence for `vhdx`.

## 2. Status per requirement

Legend: **LV** = implemented and lab-verified (one VM); **FK** = implemented, verified over fakes only; **NI** = not implemented; **NA** = not achievable under the constraints.

| # | Requirement (owner's brief) | Status | Notes |
|---|---|---|---|
| 1 | No own kernel driver, no certificate, no test signing | **LV** (by construction) | Uses Microsoft-signed bootmgr/winload/vhdmp, VirtDisk, BCD only |
| 2 | Secure Boot ON | **Not verified** (open gate) | Lab was OFF; no known requirement to turn it off (inference) |
| 3 | Memory Integrity ON | **Not verified** (open gate) | No Microsoft statement for VHD boot |
| 4 | Windows 10/11 Pro, Education, Enterprise | **Partial**: Windows 11 Pro 26300 only (LV); Windows 10, Education, Enterprise not tested | Home not supported |
| 5 | Physical PCs (Intel/AMD, SSD/NVMe/HDD, 512e/4Kn) | **Not verified**; VM only | Owner-approved test PCs required |
| 6 | Full C: restore at reboot (files, registry, tasks) | **LV** | E5 |
| 7 | Restore speed / clean child per boot | **LV** for child creation (about 2 s); automatic rotation seen once (E7); no statistics | Boot-time overhead not measured |
| 8 | Power-loss safe (clean boot after any cut) | **FK** (design + sweep over fakes) | Real power-loss campaign not run; early-boot window documented |
| 9 | Thaw / thawed N restarts / maintenance / refreeze with promotion | **FK** | Thaw child creation, promotion move, refreeze steps not lab-run via the engine |
| 10 | Discard thaw and baseline rollback | **FK** | Provider API only; wire commands `baseline_rollback` / `baseline_list` **NI** |
| 11 | Baseline versioning and retention | **FK** | `keep_versions` 1 to 5; consolidation **NI** (report only) |
| 12 | Provisioning/conversion tool (`vhdx provision`, `--undo`, `status`, `--dry-run`) | **LV** for provision (E6); `--undo` and resume after interruption **FK** | First-boot install task for engine/agent **NI** |
| 13 | Conversion of existing installed PCs (shrink/repartition, capture) | **NI** | Needs partition tooling; licensing question (OEM P2V) open |
| 14 | Engine/agent state survives restores (junctions to `persist`) | **LV** (junction with volume GUID target resolves in VHDX OS) | ACL verification pending |
| 15 | Tamper detection and repair of BCD/entries (start + 3 min) | **FK** | Real bcdedit parsing on a real store only partly exercised; tamper tests not run |
| 16 | Baseline integrity sealing | **FK** | |
| 17 | Host free-space monitoring and forced restart | **FK** | Real exhaustion not tested |
| 18 | Report/contract fields (`boot`, `boot_entries`, `integrity`, errors, `bitlocker_compatible:false`) | **LV** partly (wire format bug found and fixed); remainder **FK** | |
| 19 | DMS dashboard control, signed commands, RBAC, approvals, audit, recovery codes | Existing (see `../SECURITY_MODEL.md`); not re-verified for `vhdx` | Policy rule field wiring into engine options is a pending step |
| 20 | Persistent folders (user data surviving restore) | **NI** (contract only); raw `persist` folder LV | |
| 21 | Per-file/registry exclusions on C:, ThawSpace-like volumes | **NA** (no filter) | Redirect data instead |
| 22 | Freezing secondary data drives | **NA** with this mechanism | Another technique needed |
| 23 | BitLocker compatibility on the OS/host volume | **NA** (Microsoft: unsupported) | Preflight blocks; disclose |
| 24 | Resistance to local-admin tampering | **NA** (prevention); detection/repair **FK** | WDAC/AppLocker policy not authored or tested |
| 25 | Resistance to offline attacker | **NA** | Unencrypted host volume |
| 26 | In-place feature updates | **NA** / unknown (Microsoft silent); rebuild pipeline **NI** | |
| 27 | Cumulative updates in maintenance | **Not tested** | One community report of a CU regression |
| 28 | Hibernation / Fast Startup | **NA** (hibernate unsupported by Microsoft); Fast Startup unverified | |
| 29 | DMS Recovery Provider (WinRE offline repair/rollback) | **NI** (registered as a stub: `not_implemented`) | Service OS entry is the only recovery path today |
| 30 | Performance parity / low overhead | **Not benchmarked**; no numbers exist | |
| 31 | Support/licensing clearance | **Open** (legal) | `SECURITY_AND_LICENSING_ASSESSMENT.md` |
| 32 | Automated tests | Fakes-based unit/power-loss-sweep tests exist; lab tests are manual | CI for real mechanism **NI** |

## 3. Open gates (all must be closed before "limited production")

1. Secure Boot ON and Memory Integrity ON, on Windows 11 and Windows 10 (G1).
2. 1,000 restart cycles and 100 power-loss cycles, VM then hardware (G1, G2).
3. Host exhaustion behaviour proven (G1).
4. Cumulative update in maintenance proven; feature-update rebuild pipeline built (G1, G5).
5. Tamper test campaign run; WDAC/AppLocker policy authored and tested (G1, G7).
6. Identity/enrolment/activation matrix (domain, Entra/Intune, TPM secrets) (G1).
7. Physical hardware pilot on owner-approved PCs, incl. NVMe, 4Kn, Intel/AMD (G2).
8. Recovery path independent of the service OS: DMS Recovery Provider on WinRE (G3).
9. Baseline consolidation (G4) and chain-depth performance.
10. Fleet provisioning pipeline, compatibility check, wire commands for baseline operations (G6).
11. Performance benchmarks measured and published (G1, G2).
12. 0.4.1 safety-gap fix (unconfigured frozen child) re-verified in the lab.
13. Independent security review; legal sign-off (licensing, Microsoft support stance in customer terms) (G7).
14. Owner acceptance of the permanent limits: no BitLocker, admin/offline tamper limits, differencing disks "dev/test" per Microsoft.

## 4. What may be said today

Allowed: "experimental certificate-free reboot-to-restore engine, lab proof on one VM". Not allowed: production-ready, BitLocker-compatible, tamper-proof, equivalent to Deep Freeze, any performance claim.

See: `THREAT_MODEL.md`, `RISK_ASSESSMENT.md`, `ROADMAP.md`, `DEPLOYMENT_AND_MIGRATION.md`, `SECURITY_AND_LICENSING_ASSESSMENT.md`, `DEEP_FREEZE_COMPARISON.md`.
