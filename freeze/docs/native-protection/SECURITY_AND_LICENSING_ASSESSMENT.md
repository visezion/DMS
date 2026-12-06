# DMS Native Protection (`vhdx`): Security and Licensing Assessment

Status: 2026-11-30. This is an engineering assessment, **not legal advice**. Items marked **[UNVERIFIED]** must be confirmed by legal counsel or by lab evidence before any customer claim. Evidence grading follows `FEASIBILITY_INVESTIGATION.md` (OFFICIAL / SECONDARY / INFERENCE / UNVERIFIED).

## 1. What the architecture relies on

| Component | Provider | Reliance | Evidence |
|---|---|---|---|
| UEFI firmware, Secure Boot | OEM/Microsoft keys | Validates `bootmgfw.efi` | Platform; unchanged by DMS |
| `bootmgfw.efi`, `winload.efi` | Microsoft, signed | Boot manager reads BCD, opens the VHDX from the host NTFS volume, loads the OS | OFFICIAL: native boot documented (https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/boot-to-vhd--native-boot--add-a-virtual-hard-disk-to-the-boot-menu) |
| `vhdmp.sys`, `FsDepends.sys`, `VDrvRoot.sys` | Microsoft inbox drivers | VHDX stack, differencing semantics, `VirtualDiskExpandOnMount` | OFFICIAL for VHD support (https://learn.microsoft.com/en-us/windows/win32/vstor/about-vhd); the expand-on-mount value is a lab finding |
| VirtDisk API (`CreateVirtualDisk` v2, `OpenVirtualDisk`, `GetVirtualDiskInformation`) | Microsoft | Create/inspect children in user mode | OFFICIAL (https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/nf-virtdisk-createvirtualdisk); lab: v2 parameters required |
| BCD (`bcdedit`, `device vhd=[locate]` syntax) | Microsoft | Selects what boots | OFFICIAL (bcdedit docs; BCD vhd syntax page) |
| `diskpart` | Microsoft | Fallback child creation (lab proof) | Lab |
| DISM | Microsoft | Applying images to a VHDX | OFFICIAL (native-boot page) |
| DMS engine/agent | DMS | Control, rotation, tamper repair | Own code; user mode only |

The product ships **no driver, no boot component, no certificate**. Its trust anchor for what boots is the same Microsoft-signed chain as an unprotected PC. What Secure Boot does **not** verify here: BCD content, the baseline VHDX content, the DMS control files (all on unencrypted, unsigned storage).

## 2. Secure Boot and Memory Integrity (HVCI) implications

- Secure Boot: no Microsoft statement found that native VHD boot requires it off; since no DMS code is in the boot path, no change is expected. **[UNVERIFIED]** The lab runs so far had Secure Boot OFF; gate G1 (ROADMAP) validates ON.
- Memory Integrity: documentation covers HVCI generally (VBS, driver compatibility, HVCI silently stays off if a boot-critical driver is incompatible; https://learn.microsoft.com/en-us/windows-hardware/design/device-experiences/oem-hvci-enablement); nothing about VHD boot. Expectation (inference): inbox storage drivers are compatible; the BCD entries are copies of the working loader entry, so hypervisor/VBS settings are inherited. **[UNVERIFIED]**: confirm with `Win32_DeviceGuard` inside the child and a successful thaw/refreeze with HVCI ON.
- BitLocker interplay: with Secure Boot and BitLocker, Microsoft counters BCD tampering by sealing to PCR 7/11 and cryptographically verifying the target OS (https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/countermeasures). That mitigation is unavailable here because the OS and host volumes cannot be BitLocker-protected. Offline BCD/baseline substitution is therefore not detected by the platform.
- Measured boot and attestation: a native-VHDX boot changes boot measurements compared with a standard install; any device-health attestation (Intune compliance, Defender for Endpoint, conditional access) that expects BitLocker or a specific boot state may report non-compliant. **[UNVERIFIED]** Test in the identity matrix (RISK R-18).
- Windows Defender Application Control / Smart App Control and the proposed policy to block `bcdedit`/`diskpart`: App Control for Business can restrict executables by signer/path/hash; its tamper-resistance against a local administrator is limited (an admin can change policy unless the policy is signed and the platform enforces it). **[UNVERIFIED for this use; to be lab-tested]**

## 3. Licensing questions (all for legal review)

| # | Question | Current knowledge | Status |
|---|---|---|---|
| L1 | Does the Windows 10/11 client licence (OEM, retail, volume) permit running Windows from a VHDX natively on the licensed device? | Native boot is a documented Microsoft feature on the same device and install; single-device use is plausible. No licence text found that addresses it (search surfaced only VM scenarios in volume-licensing documents). | **[UNVERIFIED]** legal review of the Windows 10/11 Pro/Education/Enterprise licence terms and volume licensing terms |
| L2 | Many Windows installs per device (several children of one baseline) | They are children of one Windows instance and one device; activation/installation count per device is **[UNVERIFIED]**. | **[UNVERIFIED]** |
| L3 | Disk2vhd (P2V of an existing install) | Microsoft's Disk2vhd page says P2V is valid for customers with Software Assurance and full retail copies of Windows XP, Vista and 7, and that OEM-installed copies "may not be transferred to a virtual hard drive in accordance with Microsoft licensing terms" (https://learn.microsoft.com/en-us/sysinternals/downloads/disk2vhd). Text is dated; applicability to Windows 10/11 unstated. | **[UNVERIFIED]**; default decision: do not use Disk2vhd on OEM installs; prefer DISM apply of a licensed image |
| L4 | WinPE / ADK redistribution by an ISV | WinPE is for "deployment and recovery" only (https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/winpe-intro); a Microsoft Q&A answer (unofficial) says commercial redistribution with a product needs a separate agreement via a Microsoft distributor (https://learn.microsoft.com/en-us/answers/questions/5933103/commercial-distribution-of-windows-pe-with-proprie). No official permission found. | **[UNVERIFIED], treated as not allowed**. Decision: do not ship WinPE; prefer the device's own WinRE |
| L5 | Modifying the on-device WinRE (adding DMS recovery tooling) | Microsoft documents customising WinRE for OEM/IT deployment (customize-windows-re, content not re-verified here); whether an ISV may deliver it to customer devices is unverified. | **[UNVERIFIED]** |
| L6 | Windows image capture/sysprep licence conditions for the baseline | Customer responsibility; DMS does not distribute Windows images. | State in docs |
| L7 | Third-party paid engines | None used. No Faronics, Reboot Restore, or other third-party code or runtime is included or required; `faronics.com` material is used for comparison facts only. | Confirmed by design; keep a dependency list reviewed per release |
| L8 | Redistribution of Microsoft binaries by DMS (bootmgr copies, vhdmp) | DMS does not copy Microsoft binaries; BCD entries are copies of the installed loader entry. | Confirm in code review |
| L9 | Microsoft trademark/branding in dashboard text ("Windows", "BitLocker", "Deep Freeze" as comparison) | Comparative statements must be factual and sourced. | Review before publication |

## 4. Support and legal exposure from Microsoft statements

- Microsoft: native-boot VHDX "not designed or intended to replace full image deployment on all client or server systems"; differencing disks "recommended only for development and testing environments". Using differencing children as the production mechanism is outside the recommended use. Customers must be told; support cases may be refused. (RISK R-03)
- Microsoft: BitLocker cannot protect the host volume or volumes inside the VHD. Customer contracts and marketing must not claim BitLocker compatibility.
- Data-protection regimes (GDPR, sector rules) that require encryption at rest may be unmet; unencrypted page file and user data on the host volume. The customer decides; DMS must disclose.

## 5. Open verification items (security)

1. Secure Boot ON and Memory Integrity ON with native boot (lab, gate G1).
2. Whether servicing (CU, feature update) rewrites BCD entries or `device` elements (lab).
3. ACLs on `persist` and `\DMSNative` for standard users from within the VHDX OS (lab).
4. Effectiveness of WDAC/AppLocker for bcdedit/diskpart against local admin (lab).
5. Whether the Windows recovery environment can boot with the OS in a VHDX (WinRE spike).
6. Confirm that DMS ships no Microsoft binaries and no third-party engine (code review).
7. All **[UNVERIFIED]** licensing rows (legal).
