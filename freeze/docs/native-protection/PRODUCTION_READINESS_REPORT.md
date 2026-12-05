# DMS Native Protection (`vhdx`): Production Readiness Report

Date: 2026-11-30 (updated late evening). Engine 0.4.4 in the lab; 0.5.0 (easy installation) in development.

## Verdict: EXPERIMENTAL. NOT production-ready.

The core mechanism works in one lab VM, including with Secure Boot ON, with Memory Integrity running (thaw session), and after one hard power-off. What decides production readiness at scale (restart and power-loss statistics, physical hardware, Windows 10, cumulative updates, performance, tamper tests, legal review) has not been done. Two requirements are not achievable under the constraints (BitLocker with native VHDX boot; prevention of administrator/offline tampering without a kernel filter).

## 1. Lab evidence so far

Machine: VMware VM, Windows 11 Pro build 26300, UEFI (Secure Boot OFF for E1 to E8, ON from E11), 7.9 GB RAM, host NTFS volume 73 GB (78 GB disk). One VM, one hypervisor, one disk type.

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
| E9 | Hard power-off (VMware "Power Off") during a frozen session: the engine log shows no clean shutdown; the next boot came up on the clean child and the session's changes were gone | Verified **once** (one sample, no statistics) |
| E10 | Dashboard-driven cycle: configure; restart from the dashboard; file, HKLM key, scheduled task and a file in System32 gone after restart; device shown as Protected with the full `boot` object | Verified |
| E11 | **Secure Boot ON** (firmware setting, `Confirm-SecureBootUEFI` = True): native VHDX boot and restore work | Verified |
| E12 | Thaw → maintenance change (test program installed) → refreeze through the transition child → change kept in baseline v2, student changes discarded. Found and fixed on the way: moving a chain file breaks the parent locator and the boot (0.4.2: chain files are never moved); the engine wrote the control record in a directly booted baseline (0.4.3: provisioning owns it) | Verified (after the 0.4.2/0.4.3 fixes) |
| E13 | **Memory Integrity running** (`Win32_DeviceGuard` VBS status 2, HVCI in SecurityServicesRunning) in a thaw session on baseline v3, Secure Boot ON | Verified in thaw; a frozen session with Memory Integrity is still pending (E15) |
| E14 | Engine upgrade 0.4.3 → 0.4.4 pushed from the dashboard during maintenance; installs are refused in frozen sessions (they would be discarded) | Verified |
| E15 | Refreeze from v3 was **refused** with `state_conflict`: the host volume had 8.5 GB free, below the 10,240 MB critical level. Nothing changed. The guard worked; the lab VM disk is too small for further cycles until it is enlarged (or the threshold is lowered by policy, which needs the policy wiring in 0.5.0) | Guard verified; frozen + Memory Integrity + 0.4.4 hardening check pending |
| E16 | `vhdx provision --undo` and re-provision (with automatic source-entry detection, 0.4.3) | Verified |
| E18 | **Host exhaustion in a thaw session crashed Windows.** On baseline v3 in maintenance, Windows Update installed updates (.NET, Defender platform; 2 GB downloads; restart pending). Host free space fell from 8.5 GB to 119 MB in about an hour and the VM hung (VMware Tools heartbeat lost, no disk activity). The engine's forced restart only covers frozen sessions, where a restart frees space; nothing protected a maintenance session. Fix in progress (engine 0.5.1): a reserve file released at the critical level, Windows Update paused in maintenance below the warning level, and thaw refused below the warning level. The lab VM needs recovery from the Windows ISO or a larger disk | **Defect found**, fix in development |
| E19 | Recovery after E18: VM disk enlarged to 160 GB from the Windows ISO (diskpart extend). The thaw session on v3 came back intact (Windows Update finished; maintenance changes present); 87.8 GB free | Verified |
| E20 | Engine 0.5.1 host guard on real Windows: `reserve.bin` 4096 MB created on the host volume at the first upkeep | Verified (reserve creation only; release at critical not yet exercised) |
| E21 | **Refreeze boot loop (defect, version skew):** the transition session runs the engine of the PREVIOUS baseline (0.4.3). It set the default without updating the 0.4.4 single-entry display order, so Windows Boot Manager booted the transition disk again; 3 restarts, then it stopped. Recovered by hand (`bcdedit /displayorder {frozen}`). Fixed in 0.5.2 (default and order are one operation; step 1 keeps `[transition, frozen]`; boot-loop guard) | Defect found and fixed |
| E22 | 0.5.2 in maintenance, refreeze with the OLD 0.5.1 in transition: v4 promoted, default and order correct, no loop. The final restart was blocked by the generic restart guard (4 per hour), so the PC waited in transition. Fixed in 0.5.3 (refreeze restart exempt, blocked restarts reported) | Verified + defect fixed |
| E23 | **Hands-off cycle with 0.5.3:** one dashboard refreeze command → transition (00:43) → frozen child of v5 (00:45) with no manual step. Frozen session: Secure Boot ON, Memory Integrity running, boot menu hidden, `\DMSNative` ACL locked, host drive hidden; then a student file, HKLM key and System32 file were gone after a dashboard restart | Verified (one cycle) |
| E24 | Lab network: a host network reconnect changed the profile to Public and the dashboard firewall rule (Private only) blocked the agent; fixed by the owner. Deployment note: DMS server firewall rules must not depend on the network profile | Ops finding |
| E25 | Hardened DMS agent on the protected VM: 1.6.2 → 1.7.0 exposed three defects — E-lab-1 self-heal restored old binaries after the update (new key → `invalid_signature`, device cut off), E-lab-2 trust root never pinned (`+00:00` vs `Z` in the signed text), E-lab-3 an unpinned agent refused root-signed packages as invalid. All three fixed (agent 1.7.1, server delivery rule) | Defects found and fixed |
| E26 | 1.7.0 → 1.7.1 through the normal dashboard/CLI push with no manual step: same device key (DPAPI file unchanged), manifest v2 adopted, no self-heal, trust root pinned, `run_command` off, machine-scope DPAPI key storage, security events reach the server | Verified (one update) |
| E27 | Refreeze with agent 1.7.1 in the baseline: maintenance → transition → frozen child with no manual step; the frozen session keeps Secure Boot ON, Memory Integrity running, agent 1.7.1 with the same key and pinned root, check-ins accepted | Verified (one cycle) |
| E28 | First `vhdx convert` on a **physical** PC (Windows 11 24H2 Pro, UEFI, Secure Boot on, BitLocker off). The convert ran to the end (capture, apply, provision, BCD) and restarted, but the protected Windows booted with **system drive D:**, because the captured `MountedDevices` still gave C: to the physical partition. Every registry path said C:\, so sign-in looped. Two more problems: the agent resumed its captured install job **inside** the protected Windows, which ran preflight and rollback there, and the server let that late "failed" result overwrite the earlier success (E-lab-5). Fixed in engine 0.6.3-preview (MountedDevices emptied offline; a system drive gate that self-recovers into the service OS; convert, abort and rollback refuse in a protected session; the agent job record excluded from the capture), agent (no resume when booted from the DMS virtual disk) and server (the first terminal result wins). Recovery, also an E-lab-5 finding: the dashboard "Recovery boot" failed in the mis-lettered session (the console did not find the control record). CIU was recovered at the PC: WinRE, then `bcdedit /default` the original loader, then in the original Windows `dmsfreeze vhdx provision --undo --host-volume C` (entries and children removed cleanly) and the two services re-enabled. **Not yet re-verified:** convert must pass on a VM before any physical PC | Defect found; PC recovered; fix unverified in the lab |
| E29 | Same physical PC (CIU), retried with the owner's backup confirmed:
- 0.6.3-preview failed at 85 % with a clean rollback. A backspace byte in the offline read-back regex was fixed in 0.6.4.
- 0.6.4-preview converted, and the protected Windows ran on C: with sign-in working. But the emptied `MountedDevices` left the host partition without a letter, so the frozen entry could not be re-pointed and there was no paging file.
- That layout was removed automatically with `native_uninstall` (service-OS helper, no manual step).
- **0.6.5-preview** (explicit `MountedDevices`: baseline C:, host D:) converted in about 45 minutes. The protected Windows runs on **C:** (the VHDX) with the host on **D:**.
- Rotation then worked across two restarts: child_a with child_b prepared (99 ms), then child_b with child_a prepared (39 ms). Boot entries were consistent and the integrity checks passed.
- Remaining: `events.jsonl` is not redirected to persist (`state_commit_failed` at each start); the paging file and the owner's file-discard check are still to be confirmed. | Verified (one physical PC, two restart cycles) |
| E17 | Not done: restart-cycle runs, power-loss campaign, cumulative updates in maintenance, Windows 10, physical hardware, benchmarks, tamper tests, 0.4.4 hardening (hidden boot menu, `\DMSNative` ACL, hidden host drive) in a frozen session | Open |

Earlier kernel-driver lab runs (`../TEST_RESULTS.md` 4a, 4b) belong to the other provider and are not evidence for `vhdx`.

## 2. Status per requirement

Legend: **LV** = implemented and lab-verified (one VM); **FK** = implemented, verified over fakes only; **NI** = not implemented; **NA** = not achievable under the constraints.

| # | Requirement (owner's brief) | Status | Notes |
|---|---|---|---|
| 1 | No own kernel driver, no certificate, no test signing | **LV** (by construction) | Uses Microsoft-signed bootmgr/winload/vhdmp, VirtDisk, BCD only |
| 2 | Secure Boot ON | **LV** (E11) | One VM; physical firmware not tested |
| 3 | Memory Integrity ON | **LV partly** (E13: running in a thaw session) | Frozen session pending; no Microsoft statement for VHD boot |
| 4 | Windows 10/11 Pro, Education, Enterprise | **Partial**: Windows 11 Pro 26300 only (LV); Windows 10, Education, Enterprise not tested | Home not supported |
| 5 | Physical PCs (Intel/AMD, SSD/NVMe/HDD, 512e/4Kn) | **Not verified**; VM only | Owner-approved test PCs required |
| 6 | Full C: restore at reboot (files, registry, tasks) | **LV** | E5 |
| 7 | Restore speed / clean child per boot | **LV** for child creation (about 2 s); automatic rotation seen once (E7); no statistics | Boot-time overhead not measured |
| 8 | Power-loss safe (clean boot after any cut) | **FK** + one real hard power-off (E9) | Power-loss campaign not run; early-boot window documented |
| 9 | Thaw / thawed N restarts / maintenance / refreeze with promotion | **LV** for thaw → refreeze (E12); thawed-N **FK** | |
| 10 | Discard thaw and baseline rollback | **FK** | Provider API only; wire commands `baseline_rollback` / `baseline_list` **NI** |
| 11 | Baseline versioning and retention | **FK** | `keep_versions` 1 to 5; consolidation **NI** (report only) |
| 12 | Provisioning/conversion tool (`vhdx provision`, `--undo`, `status`, `--dry-run`) | **LV** for provision, undo, re-provision (E6, E16); resume after interruption **FK** | Easy installation (preflight, convert, dashboard) in development: `NATIVE_INSTALL_DESIGN.md` |
| 13 | Conversion of existing installed PCs | **In development** (VSS + DISM capture into the baseline VHDX, original Windows kept as service OS; no repartitioning) | Licensing question (OEM P2V) open; needs free space about 1.7 × used |
| 14 | Engine/agent state survives restores (junctions to `persist`) | **LV** (junction with volume GUID target resolves in VHDX OS) | ACL verification pending |
| 15 | Tamper detection and repair of BCD/entries (start + 3 min) | **FK** | Real bcdedit parsing on a real store only partly exercised; tamper tests not run |
| 16 | Baseline integrity sealing | **FK** | |
| 17 | Host free-space monitoring and forced restart | **FK**; refusal below the critical level **LV** (E15); real exhaustion in a thaw session **crashed Windows** (E18) | Guard for maintenance sessions in development (0.5.1); policy thresholds wired in 0.5.0 |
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

1. Secure Boot ON and Memory Integrity ON: Windows 11 done in one VM (E11, E13); frozen session with Memory Integrity and Windows 10 open (G1).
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
12. Frozen session with Memory Integrity and the 0.4.4 hardening verified (needs a larger lab disk); the 0.4.1 safety-gap fix is lab-verified (E10).
13. Independent security review; legal sign-off (licensing, Microsoft support stance in customer terms) (G7).
14. Owner acceptance of the permanent limits: no BitLocker, admin/offline tamper limits, differencing disks "dev/test" per Microsoft.

## 4. What may be said today

Allowed: "experimental certificate-free reboot-to-restore engine, lab proof on one VM with Secure Boot ON". Not allowed: production-ready, BitLocker-compatible, tamper-proof, equivalent to Deep Freeze, any performance claim.

See: `THREAT_MODEL.md`, `RISK_ASSESSMENT.md`, `ROADMAP.md`, `DEPLOYMENT_AND_MIGRATION.md`, `SECURITY_AND_LICENSING_ASSESSMENT.md`, `DEEP_FREEZE_COMPARISON.md`.
