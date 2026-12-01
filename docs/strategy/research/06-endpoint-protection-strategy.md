# 06 - Endpoint Protection Strategy (certificate-free, driver-free)

Date: 2026-12-01. Scope: desk research plus the existing `freeze/docs/native-protection/*.md` evidence. No code changes, no commits, no new lab runs.

Labels used throughout:
- **[FACT]** read on a Microsoft Learn page during this pass (URL given), or taken from an existing DMS document that cites one.
- **[LAB]** observed on the DMS lab VM (from PRODUCTION_READINESS_REPORT / VHDX_PROVIDER_DESIGN; not re-verified here).
- **[INF]** inference or general knowledge not confirmed on a page in this pass. Each one maps to an experiment in section 9.

---

## 1. Summary

1. **VHDX native boot remains the best primary reboot-to-restore engine under the owner's constraints, but only for a defined device class.** It is the only option that is certificate-free, driver-free, UWF-free, works on Pro, restores the whole OS volume (files, registry, services, System32) in seconds, and ran with Secure Boot ON and Memory Integrity running [LAB]. Costs: no BitLocker on the host volume, no hibernation, host-space exhaustion risk, weak tamper resistance against a local admin or offline attacker.
2. **No alternative beats it on all axes.** Every other certificate-free design either excludes Pro (UWF), is not a rollback mechanism (Windows Sandbox, containers, Dev Drive/ReFS, Reset this PC), or restores by replaying data in a pre-boot environment (WinRE/WinPE + WIM apply, VSS revert), which is slower and has its own fragility.
3. **The right architecture is layered:**
   - **Engine 1 (primary):** VHDX native boot, for lab/classroom/kiosk devices where OS-volume BitLocker is not mandatory.
   - **Engine 2 (build next):** a **WinPE/WinRE re-image provider** (apply baseline WIM/FFU at boot) for disaster recovery of Engine 1, for devices that must keep BitLocker (slower restore), and for post-tamper reset.
   - **Prevention (free, Pro-compatible):** App Control for Business (works on Pro), device-installation and removable-storage restrictions, local ASR rules, standard-user accounts with DMS-agent JIT elevation, DMS-owned local-admin password rotation (Windows LAPS cannot be used standalone).
   - **Detect/repair/alert:** boot-chain, BCD, ESP, policy-presence checks judged by the server, plus optional DIY TPM-quote attestation.
4. **Honest boundary:** DMS restores a protected device to its baseline on reboot against user and malware activity inside the running OS (even with admin rights inside it), and detects/repairs/alerts on tampering by a local admin or offline attacker. It must not claim anti-admin or tamper-proof protection without a kernel component.
5. **Biggest new finding:** App Control for Business is supported on Pro [FACT]. Combined with removing student admin rights, it is the real lockdown and costs no certificate.
6. **Second finding:** Windows LAPS backs up only to Entra ID or Active Directory [FACT]; it is not usable by a standalone DMS fleet. DMS must own the admin credential.

---

## 2. Alternatives matrix (reboot-to-restore engines)

| # | Option | Restore fidelity | Speed | BitLocker on OS volume | Secure Boot / HVCI | Edition | Tamper resistance | Persistent data | Data-drive protection | Licensing / support | Verdict |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | **VHDX native boot + per-boot differencing child** (current) | Whole volume: files, registry, services, System32 [LAB] | Seconds (child creation ~2 s [LAB]) | **No**: host volume and volumes inside the VHD cannot use BitLocker (Microsoft, FEASIBILITY sec 1.4) | Yes: Secure Boot ON, Memory Integrity running [LAB] | Works on Pro VM [LAB]; no Microsoft edition matrix [INF] | Weak: admin can run bcdedit/diskpart/delete files; offline attacker can edit anything. Detect+repair only | Yes: folder or separate VHDX on host volume (unencrypted) | No, unless another mechanism is added | Native boot is documented; per-boot child and thaw/refreeze are DMS usage, not a Microsoft "reset" product | **Primary** with stated limits |
| 2 | **UWF** | Yes | Instant | Yes | Yes | **Enterprise, Education, IoT Enterprise only; Pro/Home No** [FACT] | Partial | Via exclusions | Per volume | Supported | Out of scope (owner; not on Pro). Reference only |
| 3 | **Windows Sandbox / containers / VM-as-desktop** | Guest only; host unprotected | Fast | Host can | Yes | Sandbox Pro/Ent/Edu [INF] | n/a | No | No | Supported | **No.** Does not protect the host OS |
| 4 | **System Restore / VSS rollback** | Partial (system files/registry subset); online revert of in-use OS volume not possible | Minutes | Yes | Yes | All | None: admin/malware can delete shadow copies [INF] | n/a | n/a | Off by default on Win11 [INF] | **No** |
| 5 | **Offline revert of VSS snapshot from WinRE** | `vssadmin revert shadow` is Server-only [INF, verify] | Minutes | Yes if unlocked | Yes | Client tooling likely missing [INF] | None | n/a | n/a | Undocumented | **No-go** unless E9 surprises |
| 6 | **WinRE/WinPE + WIM/FFU apply** (Clonezilla-like) | Yes if captured with DISM/FFU (ACLs, ADS, reparse, hardlinks) | **Slow**: minutes (boot + apply) | Partial: stock on-disk WinRE can auto-unlock; custom WinPE from USB likely asks for recovery key [INF, E7] | Yes: MS-signed bootmgr chain; WIM contents not Secure-Boot-verified [INF, E6] | All | Weak: BCD/recovery entry editable | Yes: partition excluded | Yes (can re-image other volumes, slow) | WinPE/ADK redistribution terms apply [INF, legal] | **Best complement / fallback** |
| 7 | **Customised WinRE** (DMS tool in winre.wim / Advanced Startup) | = 6 | = 6 | Best of the pre-boot options but modified image may change unlock behaviour [INF, E7] | Yes [INF] | All; documented OEM procedure [FACT] | Weak | n/a | n/a | Documented for OEMs; servicing may replace the image [INF, E8] | Carrier for 6; needs re-apply watchdog |
| 8 | **ReFS / Storage Spaces / Dev Drive** | Block cloning is a copy optimisation, not a snapshot. Dev Drive: all SKUs, not C:, no rollback feature [FACT] | n/a | n/a | n/a | n/a | n/a | n/a | n/a | n/a | **No** |
| 9 | **Reset this PC / push-button reset** | Yes but destructive, interactive | Many minutes | Yes | Yes | All | None | Scripted preserve only | No | Supported | **No** per-boot; manual last resort |
| 10 | **WinPE recovery partition** | = 6 | = 6 | = 6 | = 6 | All | Admin can delete partition | Yes | Yes | = 6 | Implementation vehicle for 6 |
| 11 | **Own filter driver** (research branch) | Yes | Instant | Yes | HVCI-clean driver needs a Microsoft-trusted signature | All | Better | Yes | Yes | Not allowed in production | Excluded by constraint |

Reading the matrix:
- Only #1 and #6/#7/#10 satisfy "Pro + no cert + no driver + Secure Boot on". #1 pays at runtime (differencing chain, no BitLocker); #6 pays at restore time (minutes) and in image management.
- Neither stops a local admin. That is a platform fact (section 6).
- VSS routes (#4, #5) fail because Windows exposes no supported "revert system volume at next boot" primitive on client SKUs [INF]. Close unless E9 shows otherwise.

---

## 3. Recommendation

### 3.1 Primary engine: keep VHDX, scope it honestly

Keep `vhdx` as the primary provider for the device class "lab/classroom/kiosk PC where OS-volume BitLocker is not required". Conditions:

| Condition | Why | Source |
|---|---|---|
| BitLocker off on host volume and inside VHDX; compensate with Secure Boot, firmware password, boot-order lock, BCD/ESP monitoring | Microsoft restriction | [FACT] FEASIBILITY sec 1.4 |
| Hibernation unsupported; Fast Startup off in guest | Known limit | [LAB]/design |
| Host free-space guard (0.5.1) mandatory | Exhaustion crashed Windows | [LAB] E18 |
| Refreeze version-skew fix (0.5.2) mandatory | Boot loop | [LAB] |
| No promise for in-place feature updates to a new Windows version | No Microsoft guarantee | [INF] FEASIBILITY sec 1.6 |
| Claim only the editions/builds actually lab-tested | No edition matrix | [INF] |

Present it as a device profile ("reboot-to-restore, no BitLocker"), not universal protection.

### 3.2 Complementary providers

1. **`winre-reimage` provider (priority 1 after current hardening).** Boot a DMS WinPE (or customised stock WinRE) from a hidden recovery partition or a one-shot BCD ramdisk entry, apply the baseline WIM/FFU, reboot. Roles: disaster recovery for Engine 1 (corrupt child, bad BCD, broken chain; currently an open gap per ARCHITECTURE_COMPARISON), BitLocker-required devices (slower profile), post-tamper reset.
2. Do not invest in VSS/System Restore, Sandbox, Dev Drive or Reset-this-PC as engines.
3. Do not promote UWF (owner decision; unavailable on Pro [FACT]).

### 3.3 Layers around the engine

| Layer | Mechanism | Purpose |
|---|---|---|
| Prevent | App Control for Business (device-wide) | Blocks unapproved code and tamper tools |
| Prevent | Standard-user accounts, JIT elevation by DMS agent | Removes student admin |
| Prevent | Device-install and removable-storage restrictions, ASR rules | Reduces USB/driver routes |
| Prevent | Firmware password, boot-order lock (deployment practice) | Blocks offline boot media |
| Contain | Reboot-to-restore (Engine 1 or 2) | Makes anything that got through temporary |
| Detect | Boot-chain/BCD/ESP/service-ACL/policy-presence checks, judged by the server | Finds tampering |
| Repair | Re-assert BCD/entries/policy from a copy held outside the guest; WinPE fallback | Self-heal |
| Alert | Server alert, device flagged "unprotected/tampered" | Honest status |

---

## 4. Alternatives: evidence notes

### 4.1 UWF
- [FACT] Home No, Pro No, Enterprise Yes, Education Yes, IoT Enterprise Yes. Fast startup unsupported. https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/
- Pro is a core target, so UWF cannot be the main answer even if wanted. Not promoted.

### 4.2 VHDX native boot
- [FACT] Native boot requires `.vhdx` on Windows 10 or later; `bcdboot` boot-menu procedure. https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/boot-to-vhd--native-boot--add-a-virtual-hard-disk-to-the-boot-menu
- [FACT] BitLocker and hibernation restrictions: quoted in `freeze/docs/native-protection/FEASIBILITY_INVESTIGATION.md` sec 1.4/1.5 from Microsoft Learn.
- [LAB] Secure Boot ON + Memory Integrity, restore of file/registry/System32, one hard power-off survived (n=1).
- [INF] Per-boot differencing with A/B rotation has no Microsoft guidance; all failures so far (version skew, exhaustion, moved parent) were implementation-level. Expect more in a power-loss campaign.

### 4.3 WinRE / WinPE re-image
- [FACT] Microsoft documents customising WinRE: mount `winre.wim` inside the Windows image, add packages/drivers/custom tools, commit; update WinRE whenever Windows is updated. https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/customize-windows-re
- [INF] Secure Boot validates the boot manager and Windows boot loader, not WIM contents, so a custom WinPE boots with Secure Boot ON (common USB-WinPE experience) and the restore tool inside needs no certificate. The same property means a recovery partition is a tamper target.
- [INF] A modified `winre.wim` may or may not still auto-unlock BitLocker (PCR7 is Secure Boot state). Unproven: E7.
- Restore time is the weakness (20-40 GB image: minutes). Diff schemes shorten it but add fragility.

### 4.4 VSS / System Restore
- [INF] `vssadmin revert shadow` is Server-only; no supported client equivalent; online system-volume revert impossible; shadow copies deletable by admin.

### 4.5 ReFS / Dev Drive
- [FACT] Dev Drive: ReFS, all SKUs, not C:, block cloning on 24H2/Server 2025, for developer workloads, no rollback feature. https://learn.microsoft.com/en-us/windows/dev-drive/
- [INF] ReFS is not a client boot volume.

### 4.6 Reset this PC
- [INF] Destructive and interactive; keep as manual runbook only.

---

## 5. Lockdown capability matrix by edition

"Y" works; "-" not available. Home is out of scope.

| Capability | Pro | Edu | Ent | Notes | Source |
|---|---|---|---|---|---|
| **App Control for Business (WDAC) enforcement** | **Y** | Y | Y | Edition table: Pro Yes, Pro Education/SE Yes, Enterprise Yes, Education Yes. Licence entitlement includes Pro. Policies can be applied on any client edition of Win10/11. Cmdlets missing on Home only | [FACT] https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/appcontrol ; .../appcontrol-and-applocker-overview ; .../feature-availability |
| App Control multiple policies (base + supplemental) | Y | Y | Y | Win10 1903+/Win11. **Group Policy is limited to single-policy format** (the Win Server 2016/2019 format); DMS must deploy by script/CiTool/file placement | [FACT] overview + feature-availability |
| App Control **signed** policy (tamper-resistant) | needs certificate | | | DMS has no cert, so policies are unsigned. That an unsigned policy is removable by a local admin is **[INF]**, verify in E4 | [INF] |
| App Control path/hash/publisher rules, managed installer, ISG | Y | Y | Y | Path rules: no exclusions, runtime user-writeability check | [FACT] feature-availability |
| **AppLocker enforcement** | **Y** (Win10 2004+ with KB 5024351; all Win11) | Y | Y | "No longer require a specific edition". Older builds: GPO only on Enterprise/Server. Per-user/group rules supported. Not an MSRC security feature; receives security fixes only | [FACT] https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/applocker/requirements-to-use-applocker |
| **Smart App Control** | Y (Win11 22H2+, evaluation mode) | Y | Y | Cloud-reputation based; switches off within 48 h on enterprise-managed devices unless user enables; unsuitable for a managed lab. Use App Control instead. Registry value `VerifiedAndReputablePolicyState` | [FACT] appcontrol page |
| **Software Restriction Policies** | legacy | legacy | legacy | Superseded by AppLocker/App Control; do not build on it | [INF] |
| **Local policy via registry** | Y | Y | Y | ADMX-backed policies map to `HKLM\Software\Policies\...` values; Policy CSP lists Pro/Enterprise/Education for the device-installation policies | [FACT] https://learn.microsoft.com/en-us/windows/client-management/mdm/policy-csp-deviceinstallation |
| **Device installation restrictions** | **Y** | Y | Y | Key `HKLM\Software\Policies\Microsoft\Windows\DeviceInstall\Restrictions`: `DenyDeviceIDs`, `DenyDeviceClasses`, `DenyInstanceIDs`, `AllowDenyLayered`; retroactive flags; verify in `setupapi.dev.log` | [FACT] same page |
| **Removable storage deny read/write** | Y [INF] | Y | Y | Registry-backed ADMX policy; not fetched this pass | [INF] E3 |
| **Defender ASR rules** | **Y** (local) | Y | Y | "Any edition of Windows that includes Microsoft Defender Antivirus ... configure locally using PowerShell or Group Policy"; central reporting needs Intune/Defender for Endpoint. Useful rules: *Block rebooting machine in Safe Mode* (blocks bcdedit/bootcfg safe-mode restarts), *Block abuse of exploited vulnerable signed drivers*, *Block untrusted and unsigned processes that run from USB*, *Block use of copied or impersonated system tools*, *Block process creations from PSExec and WMI*. Depends on Defender AV active. Admin override limited only by Tamper Protection [INF] | [FACT] https://learn.microsoft.com/en-us/defender-endpoint/attack-surface-reduction-rules-reference |
| **Controlled Folder Access** | Y [INF] | Y | Y | Defender AV feature; low value (reboot-to-restore covers OS volume; data drives/ThawSpace are the exposure) | [INF] |
| **Windows LAPS** | feature present on updated Win10/11 | Y | Y | **Backup to Entra ID or Windows Server AD only; no local-only mode.** Free. Win10 only with updates/ESU. Auto account management needs Win11 24H2+. **Not usable standalone**; DMS must set, rotate and escrow the admin password | [FACT] https://learn.microsoft.com/en-us/windows-server/identity/laps/laps-overview |
| **Remove students from Administrators + JIT elevation** | Y | Y | Y | Account management, no edition limit; needs a safe broker (E12) | [INF] design |
| **Credential Guard** | - | Y | Y | Commonly documented Enterprise/Education only; not verified | [INF] |
| **Secure Boot / HVCI** | Y | Y | Y | Never weakened (owner constraint) | owner |

### Minimal App Control policy intent (design, not code)

- [FACT] The Smart App Control sample policy ships at `%windir%\schemas\CodeIntegrity\ExamplePolicies\SmartAppControl.xml`; to reuse it as a base the "Enabled:Conditional Windows Lockdown Policy" option must be removed.
- [INF] Add DMS binaries by hash/path rule (no signing needed), allow the lab software set, deny the tamper toolset (bcdedit, diskpart, mountvol, vssadmin, wbadmin, reagentc, dism outside DMS, full-language PowerShell, cmd for students if feasible), include Microsoft's recommended vulnerable-driver block list, audit first.
- Limit: without a signed policy an admin can remove it. It is prevention against standard users, not an anti-admin boundary. Pair with "no admin for students".

---

## 6. Tamper threat model and honest boundary

### 6.1 What each attacker can do (no kernel driver)

| Attacker | Can do | DMS response |
|---|---|---|
| **A. Standard user, App Control enforcing** | Run approved apps only; cannot change BCD, services, HKLM, System32 | Prevent; residue wiped at reboot |
| **B. Standard user, no App Control** | Run arbitrary user-mode code; may find local-privilege bugs | Restore at reboot; patching |
| **C. Local administrator** | Stop/delete DMS service, `bcdedit`, `diskpart`, mount the host volume, edit/delete VHDX files, remove unsigned App Control policy, disable Defender (unless Tamper Protection), boot WinRE/Safe Mode, delete shadow copies | Detect + repair + alert only |
| **D. Admin with vulnerable signed driver (BYOVD)** | Kernel read/write; defeats user-mode controls | HVCI ON, Microsoft vulnerable-driver block list, ASR vulnerable-driver rule [FACT], App Control driver rules |
| **E. Offline/physical attacker** | Edit ESP/BCD, modify VHDX files (host volume unencrypted in native boot), delete recovery partition, plant an implant in the baseline so it returns every boot | Firmware password, boot-order lock, Secure Boot (blocks unsigned boot media only). Disk content is neither confidential nor integrity-protected without BitLocker |
| **F. Firmware attacker** | Out of scope | n/a |

### 6.2 Specific questions

- **PPL for the DMS service: not available.** [FACT] Protected anti-malware services require an ELAM driver with an embedded certificate resource, certified by Microsoft, and service binaries signed with certificates chaining to a known root; self-signed chaining does not work. https://learn.microsoft.com/en-us/windows/win32/services/protecting-anti-malware-services-
- **Service ACL hardening.** [INF] Denying `SERVICE_STOP` (SDDL via `sc sdset`/`SetServiceObjectSecurity`) stops casual `sc stop`; an admin with take-ownership/restore privilege can reset it. Raises effort; not a security boundary.
- **App Control to block tamper tools.** Section 5; effective against standard users; removable by an admin when unsigned [INF].
- **BCD protection.** [INF] BCD cannot be made admin-proof. Microsoft's countermeasure is PCR 11 measurement bound to BitLocker [FACT, FEASIBILITY sec 1.4], which is unavailable here. Practical: re-assert expected BCD each boot and hash-compare, hidden menu with zero timeout, WinPE fallback entry outside the guest, alert on drift (all detection).
- **Secure Boot + BitLocker interplay.** BitLocker would give offline confidentiality/integrity; native VHDX boot forbids it. This is the central security cost of Engine 1. Devices with sensitive data go to Engine 2 or a hardening-only profile.
- **Remote attestation.** [FACT] The HealthAttestation CSP is an MDM CSP backed by a DHA service reachable by enterprise-managed devices through DHA-enabled management providers (on-prem or hybrid). Not a free standalone service for DMS. https://learn.microsoft.com/en-us/windows/client-management/mdm/healthattestation-csp . [INF] A DIY path is feasible: read the TPM measured-boot log (`C:\Windows\Logs\MeasuredBoot`), have a service create a TPM attestation key and quote PCRs via TBS/CNG, verify on the DMS server; an admin cannot forge a quote but can silence the client, so "missed check-in = alert". Verify in E10.
- **Detect, repair, alert.** All possible in user mode; the server, not the device, must be the judge.

### 6.3 Boundary statement (copy-ready, subject to legal/support review)

> **What DMS Protection guarantees.** On a device in Protected mode, changes made to the operating system volume while Windows is running, by a user, by malware, or by accident, are discarded at the next restart and the device returns to its approved baseline. This holds even for changes made with administrator rights inside the running system, provided the boot configuration and protection files are intact.
>
> **What DMS detects and repairs but cannot prevent.** A local administrator, or anyone with physical access who can boot other media or edit the disk, can alter the boot configuration or protection files. DMS monitors for such changes, repairs those it can, reports the device as not protected when it cannot, and alerts the administrator.
>
> **What DMS does not do.** It is not tamper-proof against administrators and does not provide disk encryption on devices using native VHDX boot (a Microsoft restriction). It is not an antivirus or EDR and does not replace removing administrator rights and restricting what can run. It does not protect volumes outside the protected OS volume unless separately configured.
>
> **Recommended posture.** Standard-user accounts, App Control in enforce mode, Secure Boot and Memory Integrity on, firmware password and fixed boot order, DMS-managed administrator credential.

---

## 7. Recovery architecture

### 7.1 Components

| Layer | Contents | Location | Notes |
|---|---|---|---|
| Live OS | VHDX child A/B, baseline versions | Host NTFS volume | Current |
| Service OS | Physical Windows install used for provisioning/maintenance | Physical volume | Current; an admin there is admin everywhere |
| **Recovery tool** | DMS WinPE/WinRE + restore tool + baseline WIM/FFU | Hidden recovery partition (preferred) or `\DMSNative\recovery` with a ramdisk BCD entry (simpler, easier to tamper) | No driver, no cert [INF, E6] |
| Boot entries | Default = protected, fallback = recovery, hidden menu | ESP BCD | Drift-monitored |
| Orchestration | Server: "boot next into recovery", "restore baseline vN", report | Server + agent | Agent uses `bcdedit /bootsequence` (one-shot; existing docs) |

### 7.2 WinRE customisation and signing
- [FACT] Procedure and custom-tool menu are Microsoft-documented for OEMs (customize-windows-re page above).
- [INF] No certificate is needed for files inside the WIM. Boot-critical drivers added to WinRE would need signing; DMS adds none.
- [INF] Feature updates may replace or re-register `winre.wim` (`reagentc`); include a verify-and-reinstall step, and prefer a private ramdisk BCD entry that servicing does not manage as fallback.
- [INF] Shipping a modified Microsoft WinRE/WinPE may touch redistribution terms. Prefer building the image on the customer machine from their own media/ADK. Needs a legal read.

### 7.3 Network boot
- [INF] Secure Boot network boot needs a firmware-trusted loader. Free route: PXE-serve Microsoft's own signed `bootmgfw.efi` + BCD + WinPE `boot.wim` (WDS or TFTP), which reuses Microsoft's signature. Not available without a Microsoft signing relationship: iPXE with its own binary, shim/GRUB Linux recovery (Microsoft UEFI CA submission policy page was not retrievable in this pass).
- Many school networks block PXE/DHCP options; treat network recovery as phase 3.

### 7.4 USB recovery media
- [INF] Build from the customer's Windows media/ADK; boots under Secure Boot; asks for the BitLocker recovery key if the OS volume is encrypted (DMS server escrows keys on Engine 2 devices).

---

## 8. Confirmed facts vs assumptions

### Confirmed (URLs)

| Fact | URL |
|---|---|
| App Control supported on Pro/Pro Edu/Enterprise/Education; licence entitlement includes Pro | https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/appcontrol |
| Policies apply on any client edition; GPO limited to single-policy format; MDM/script OK | .../app-control-for-business/appcontrol-and-applocker-overview |
| Multiple policy 1903+, path rules, no per-user rules, cmdlets absent on Home only | .../app-control-for-business/feature-availability |
| AppLocker enforced on all editions of Win10 2004+/Win11 (KB 5024351); not a security feature; no new features | .../applocker/requirements-to-use-applocker and overview page |
| Smart App Control behaviour, registry value, sample policy path | appcontrol page |
| UWF: Ent/Edu/IoT Ent only; Home/Pro No; fast startup unsupported | https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/ |
| Windows LAPS: Entra ID or AD backup only; free | https://learn.microsoft.com/en-us/windows-server/identity/laps/laps-overview |
| ASR: any edition with Defender AV; local PowerShell/GPO; rule list | https://learn.microsoft.com/en-us/defender-endpoint/attack-surface-reduction-rules-reference |
| Device installation restrictions: Pro/Ent/Edu; registry names | https://learn.microsoft.com/en-us/windows/client-management/mdm/policy-csp-deviceinstallation |
| PPL anti-malware needs ELAM driver and certified chain | https://learn.microsoft.com/en-us/windows/win32/services/protecting-anti-malware-services- |
| WinRE customisation | https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/customize-windows-re |
| Native boot needs .vhdx | https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/boot-to-vhd--native-boot--add-a-virtual-hard-disk-to-the-boot-menu |
| Dev Drive facts | https://learn.microsoft.com/en-us/windows/dev-drive/ |
| HealthAttestation is MDM/DHA based | https://learn.microsoft.com/en-us/windows/client-management/mdm/healthattestation-csp |
| BitLocker vs native VHDX boot; PCR 11; ESP unencrypted | `freeze/docs/native-protection/FEASIBILITY_INVESTIGATION.md` sec 1.4/1.5 (cites Microsoft Learn) |

### Assumptions to verify
1. Unsigned App Control policy is removable by a local admin (E4).
2. Removable-storage deny policies are honoured on Pro (E3).
3. Custom WinPE/WinRE boots under Secure Boot without a cert (E6).
4. Modified `winre.wim` still auto-unlocks BitLocker (E7).
5. Windows servicing replaces custom `winre.wim` (E8).
6. No client VSS offline revert path (E9).
7. ReFS is not a client boot volume.
8. Tamper Protection prevents local-admin change of Defender/ASR on unmanaged Pro (E5).
9. DIY TPM quote attestation works on lab and real hardware (E10).
10. WinPE/WinRE redistribution licensing (legal).
11. Windows Sandbox editions, Credential Guard editions not re-verified.

---

## 9. Open experiments on the lab VM (ordered)

Enlarge the VM disk first (readiness E15/E18). Snapshot before each.

| # | Experiment | Pass criterion | Answers |
|---|---|---|---|
| E1 | Finish pending VHDX items: frozen session with Memory Integrity; 20+ restart cycles; 10-run power-off campaign under write load; cumulative update in maintenance with free-space guard | No unrecoverable boot; restore verified every time | Primary engine reliability |
| E2 | **App Control on Pro**: unsigned base + DMS supplemental policy via CiTool/file placement; audit then enforce; standard user cannot run bcdedit, diskpart, reg, full-language PowerShell; DMS agent and VHDX engine still work with Secure Boot + HVCI | Tools blocked, DMS functional, event log clean | Lockdown value, no-cert viability |
| E3 | Device-install and removable-storage restrictions via registry on Pro; confirm they return after every child rotation (baseline carries them) | USB blocked; policy present after each boot | Pro honours registry policy |
| E4 | As admin, remove the unsigned App Control policy; check watchdog and reboot-restore bring it back | Policy returns after reboot | Honest boundary for unsigned policy |
| E5 | Local ASR via `Set-MpPreference` (Safe Mode reboot, vulnerable drivers, USB untrusted); try to disable as admin with/without Tamper Protection | Rules enforce; override behaviour documented | ASR value and limits |
| E6 | WinPE ramdisk recovery entry outside the VHDX (ADK, no cert) with Secure Boot ON, plus USB boot | Both boot; dummy restore tool runs | Engine 2 feasibility |
| E7 | BitLocker on a non-VHDX test install: stock WinRE, custom WinPE ramdisk, custom `winre.wim` via `reagentc` | Record which ask for recovery key | Engine 2 BitLocker story |
| E8 | Cumulative and feature update vs custom `winre.wim`; `reagentc /info`, file hash | Survives or watchdog repairs | WinRE carrier durability |
| E9 | Offline VSS revert / `wbadmin` system-image restore in Pro WinRE | Go/no-go recorded | Close VSS options |
| E10 | Attestation: read MeasuredBoot logs; TPM attestation key + PCR 7/11 quote verified on server; compare normal, BCD-edited, VHDX child vs baseline boots | Quote verifies; tamper visible | DIY attestation |
| E11 | BCD/ESP tamper drill as admin and as offline attacker (WinPE); measure detection latency, auto-repair, alert | Detected within one boot; repaired from fallback | Detect/repair claim |
| E12 | JIT elevation broker: standard user requests; agent runs only hash-approved actions; negative tests (arbitrary command, arg injection, race) | Rejected, no admin token leaked | Local-admin removal viability |
| E13 | DMS-owned admin password: set, rotate, escrow; re-assert at each boot since the account lives in the baseline | Consistent credential across rotations | LAPS substitute |
| E14 | Win10 22H2, second Win11 build, one Education and one Enterprise SKU (evaluation ISOs): repeat E1 subset | Same results | Edition claims |
| E15 | One physical laptop and one desktop (UEFI, TPM 2.0, Secure Boot ON): repeat E1/E6/E10 subset | Same results | Hardware coverage |

Decisions pending results:
- E2 + E4 pass: ship App Control profile as default lockdown; document admin-removal.
- E6 + E7 pass: build `winre-reimage` as Engine 2 and as VHDX disaster recovery.
- E7 shows custom WinPE always needs the key: BitLocker devices use stock WinRE only, or the hardening-only profile.
- E10 passes: add server-side attestation and state it in the boundary.

---

## 10. Final recommendation

1. VHDX remains the best primary engine within the stated device class; market it as "reboot-to-restore without BitLocker", not as universal.
2. It is not enough alone. Add a WinPE/WinRE re-image provider next: it closes VHDX's recovery gap and serves BitLocker-required devices at the cost of restore time.
3. Lead the security story with App Control for Business, standard-user accounts and DMS-owned admin credentials; they are free, Pro-compatible and Microsoft-supported.
4. Never claim anti-admin tamper-proofing; claim restore, detection, repair, alert.
5. Drop from consideration as engines: UWF, Sandbox/containers, Dev Drive/ReFS, Reset this PC, System Restore/VSS; PPL is unavailable.
