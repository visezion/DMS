# DMS Freeze: Certificate-Free Protection, Feasibility Investigation

Date of research: 2026-11-30. Scope: protection engine with NO own kernel driver, NO Microsoft UWF, Secure Boot ON, Memory Integrity (HVCI) ON, real Windows 10/11 Pro/Education/Enterprise, BitLocker compatibility wanted.

Evidence grading used throughout:
- **[OFFICIAL]** quoted or paraphrased from a Microsoft page that I fetched and read in this session (URL given).
- **[SECONDARY]** search-result summary, forum, blog or third party. Not authoritative.
- **[INFERENCE]** my reasoning from the facts above it. Needs a lab test.
- **[UNVERIFIED]** I could not find a source. Do not rely on it.

Nothing here was lab-tested. No code was written. Several conclusions below are explicitly "must be validated in a spike".

---

## 0. Executive findings

1. Booting Windows natively from a VHDX is a documented Microsoft feature for Windows 10 and later, and differencing disks are an explicitly documented VHD type. It needs no driver of ours and no certificate: bootmgr and winload are Microsoft's. [OFFICIAL]
2. Microsoft states that BitLocker cannot encrypt the host volume holding a native-boot VHDX, and cannot be used on volumes inside a VHD. This is a hard conflict with the BitLocker requirement for the OS volume. [OFFICIAL]
3. Microsoft only recommends fixed VHDX for production and says differencing disks are "recommended only for development and testing environments". Using differencing children as a product mechanism is outside Microsoft's recommended use. It is documented as a type, not prohibited. [OFFICIAL]
4. Revert-to-shadow-copy (`vssadmin revert`, `RevertToSnapshot`) is Server-only. There is no client revert. [OFFICIAL]
5. UWF is not available on Pro (and the owner has excluded it). [OFFICIAL]
6. I found NO official statement on feature updates / in-place upgrades of a native-boot VHDX. Community reports conflict. Treat as unsupported until proven. [UNVERIFIED / SECONDARY]
7. No published performance numbers for native VHDX boot or differencing chains were found. [UNVERIFIED]
8. Edition support for native boot is not listed on the current Learn pages I read. Community says Home is NOT supported and Pro is. [SECONDARY]

---

## 1. Native VHDX boot (Boot to VHD)

### 1.1 Mechanism
Windows Boot Manager is pointed at a `.vhdx` file on an NTFS volume via BCD `device`/`osdevice` = `vhd=[locate]\file.vhdx`. The OS runs from the VHDX with no hypervisor or parent OS. [OFFICIAL]
- https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/boot-to-vhd--native-boot--add-a-virtual-hard-disk-to-the-boot-menu
- https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/deploy-windows-on-a-vhd--native-boot
- BCD `device vhd=[locate]` syntax (Windows 7 era page, still the documented BCD form): https://learn.microsoft.com/en-us/previous-versions/windows/it-pro/windows-7/dd799299(v=ws.10)

### 1.2 Supported editions
- Current Learn pages state native boot is for "Windows 10 or later" and requires `.vhdx` (not `.vhd`). They do NOT include an edition table. [OFFICIAL] (same two URLs above)
- Community sources say Home cannot native-boot a VHD(X) and Pro/Enterprise/Education can. [SECONDARY] https://www.tenforums.com/virtualization/185918-versions-windows-10-can-installed-vhd.html and https://www.ninjaone.com/blog/native-boot-vhdx-virtual-hard-disk/ . One Wikipedia line claims Home works. Conflicting, not authoritative.
- Status for DMS Freeze: Pro/Edu/Ent = works in practice per community, no official edition matrix found. Home = not a target. Validate on Pro in a spike. [UNVERIFIED officially]

### 1.3 Differencing disks and native boot
- A differencing VHD "describes a modification of a parent image", parent can be any type including another differencing disk. Microsoft: "Differencing hard disk images are recommended only for development and testing environments." [OFFICIAL] https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/deploy-windows-on-a-vhd--native-boot
- Win32 VHD docs describe exactly the freeze use case: parent stays in original state "for quick recovery or for quickly creating more boot images based on additional differencing virtual disks", and "Virtual disks created with the VHD API can function as boot disks." [OFFICIAL] https://learn.microsoft.com/en-us/windows/win32/vstor/about-vhd
- A Microsoft engineer's (MDT) archived blog shows booting a differencing child with the parent "unchanged (and effectively read-only)", removing the child to return to the base, and notes "You can't create a differencing disk off of a parent VHD if that VHD is currently open, as it would be when boot from the VHD." [OFFICIAL-archived, Windows 7 era, 2012] https://learn.microsoft.com/en-nz/archive/blogs/mniehaus/using-boot-from-vhd-and-differencing-disks
  - Open question for the A/B design: creating child B from base while booted from child A (base open read-only as a chain parent). [INFERENCE: probably allowed, since parent is read-only in the chain; UNVERIFIED]. Must be tested first.
- Parent modification: the child records the parent's identifier and timestamp. `GetVirtualDiskInformation` exposes `ParentLocation`, `ParentIdentifier`, `ParentTimestamp`. If the parent changes, the child is invalid; MergeVirtualDisk docs say merging "modifies the parent disk ... any other differencing disks dependent on that parent will no longer be valid". [OFFICIAL] https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/ns-virtdisk-get_virtual_disk_info and https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/nf-virtdisk-mergevirtualdisk
- Community: a Microsoft Q&A answer says no supported utility auto-relinks children after the parent changed. [SECONDARY] https://learn.microsoft.com/answers/a/12906260
- Dynamic/differencing power-loss exposure: "Dynamically expanding VHDXs are recommended only for development and testing environments because they can be more easily corrupted by a catastrophic system shutdown, such as a power outage." [OFFICIAL] (deploy-windows-on-a-vhd page). Relevant: a differencing child is dynamic by nature. For a disposable child this means "child may be unusable after power loss", which the design must handle with a fallback, not that the base is at risk (base is read-only while chained).
- `CreateVirtualDisk` guidance for a differencing disk: do not pass FULL_PHYSICAL_ALLOCATION, pass ParentPath, no SourcePath. So differencing children cannot be pre-allocated; exhaustion is possible. [OFFICIAL] https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/nf-virtdisk-createvirtualdisk

### 1.4 Documented limitations (verbatim where possible)
From https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/deploy-windows-on-a-vhd--native-boot [OFFICIAL]:
- "Native VHDX boot does not support hibernation of the system, although sleep mode is supported." (Fast startup is hibernation-based: [INFERENCE] must be disabled; UNVERIFIED.)
- "VHDX files cannot be nested in other VHDX files."
- "Native VHDX boot is not supported over Server Message Block (SMB) shares."
- **"Windows BitLocker Drive Encryption cannot be used to encrypt the host volume that contains VHDX files that are used for native VHDX boot, and BitLocker cannot be used on volumes that are contained inside a VHD."**
- "The parent partition of a VHDX file cannot be part of a volume snapshot." (So no VSS on the host volume.)
- "An attached VHDX can't be a dynamic disk." and "The parent volume of the VHDX cannot be configured as a dynamic disk. Store the VHDX on a basic disk."
- Native VHDX disk management can attach ~512 VHDX files concurrently.
- Disk layout: at least two partitions: system partition (boot files + BCD) and a partition holding the VHDX.
- The host partition needs free space to "expand a dynamic VHDX to its maximum size and to create the page file". "The page file is created outside the VHDX file". So paging lives on the unencrypted host volume. [OFFICIAL]
- Mark of the Web: "If you have installed Windows updates from November 2022 or later, you can't natively boot from a VHDX that has the Windows Zone.Identifier alternate data stream" (MotW). Symptoms listed are app-level (Store prompt on opening files, SSMS failures), not boot failure per se. Remedy: ensure VHDX files lack `Zone.Identifier`. [OFFICIAL] Implication: if base.vhdx is downloaded or copied from a zone-marked source, strip the ADS (`Unblock-File` or delete the stream). Child files created locally have no ADS.
- Host volume cannot be compressed or EFS-encrypted: "The host volume containing the new virtual disk image file cannot be compressed or EFS encrypted." [OFFICIAL] createvirtualdisk page above.
- Microsoft says native-boot VHDX are "not designed or intended to replace full image deployment on all client or server systems." [OFFICIAL]

BitLocker inside the VHDX: the same sentence says it cannot be used on volumes inside a VHD. A different page (BitLocker FAQ) says BitLocker "should work like any specific physical machine" for VHDs, and is supported on data-volume VHDs, but that FAQ answer is about virtual environments, not native boot. [OFFICIAL] https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/faq . For native boot, the native-boot page wins. Why (mechanism): [INFERENCE] bootmgr must open the VHDX file from the host NTFS volume before any OS exists to unlock anything, and the BitLocker unlock logic is for the OS volume; a VHD volume's key protectors would have to be sealed to a TPM state that includes an unlocked host. Not documented why.

### 1.5 Secure Boot, measured boot, TPM, HVCI
- bootmgr/winload are Microsoft-signed; no change to Secure Boot is needed to point BCD at a VHDX. [INFERENCE from the documented flow; no statement says Secure Boot must be off]. I found no Microsoft statement that native VHD boot requires Secure Boot off. [UNVERIFIED either way]
- BitLocker and BCD: BCD sits on a non-encrypted partition (ESP); Windows counters tampering by cryptographically verifying the target OS and sealing to PCR 11; "When the boot manager passes the control to any boot loader (legitimate or rogue), it always changes PCR 11 to a value of 1." [OFFICIAL] https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/countermeasures . With Secure Boot + PCR7 configured, BitLocker binds to PCR 7 and 11 by default. [OFFICIAL] https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/configure
- HVCI/Memory Integrity: documentation found covers HVCI generally (VBS, driver compatibility, silently turned off if a boot-critical driver is incompatible). Nothing about native VHD boot. [OFFICIAL for HVCI generally: https://learn.microsoft.com/en-us/windows-hardware/design/device-experiences/oem-hvci-enablement ; UNVERIFIED for VHD boot]. Must test: VBS launch via the hypervisor BCD setting inherited by the VHD boot entry; storage stack (vhdmp.sys, FsDepends.sys, VDrvRoot.sys) are Microsoft inbox drivers so HVCI compatibility is expected. [INFERENCE] Driver names: https://learn.microsoft.com/en-us/windows/win32/vstor/about-vhd

### 1.6 Windows Update, feature updates, in-place upgrade
- Cumulative updates: NinjaOne states Windows Update works from a VHDX. [SECONDARY] https://www.ninjaone.com/blog/native-boot-vhdx-virtual-hard-disk/ . A forum thread reports problems after cumulative update KB5048685 (22631.4602) for native-boot VHDX, marked solved, cause not visible to me. [SECONDARY] https://elevenforum.com/t/major-issues-with-native-boot-vhdx-after-installing-22631-4602-cu-kb5048685.31408/post-536955 . Risk: cumulative updates have broken native VHDX boot at least once in community reports.
- Feature updates / in-place upgrade: no Microsoft statement found. Community: historically impossible ("not possible to update Windows on a virtual hard disk" for 8.1 to 10), and a recent thread says Windows 11 Insider upgrades on native-boot VHD now work. [SECONDARY] https://forums.tomshardware.com/threads/how-to-update-windows-running-on-a-native-boot-vhd.3640863/post-21936257 and https://www.elevenforum.com/t/finally-upgrading-windows-in-native-boot-vhd-just-got-easier.6762/ (page returned 403 to me; I rely on search excerpts). Another report: upgrading a VHDX inside a Hyper-V VM then re-native-booting it failed until the boot entry was recreated. [SECONDARY]
- Official analog: Microsoft says in-place upgrade of Windows 10 to 11 is not supported for Azure VMs (workaround: Hyper-V local). Not applicable to native boot, listed only to show VHD-hosted upgrades are not a blessed path. [SECONDARY via search summary] https://learn.microsoft.com/en-us/troubleshoot/azure/virtual-machines/windows/in-place-system-upgrade
- Conclusion: treat feature updates as UNSUPPORTED. Safer path is a new base VHDX produced from a new image (DISM apply, or upgrade performed inside a Hyper-V VM on a Pro admin PC and then re-prepared), with the user data in ThawSpace. [INFERENCE]

### 1.7 Windows RE
- No documentation found describing WinRE behaviour for native-boot VHDX (where winre.wim lives, whether Automatic Repair works, whether `reagentc` enables inside a VHD boot). [UNVERIFIED] Must test. Design must not depend on WinRE inside the VHDX. A bootable recovery path outside the VHDX (second BCD entry to physical-partition tooling) is required.

### 1.8 Performance
- No official or reputable benchmark found. [UNVERIFIED]. Microsoft says fixed disks are recommended "to increase performance", implying dynamic/differencing disks cost performance. [OFFICIAL] deploy-windows-on-a-vhd page. Needs measuring: boot time, 4K random IO, chain depth 1 vs 2, fragmentation (GET_VIRTUAL_DISK_INFO exposes FragmentationPercentage). 

### 1.9 VHDX format parameters
- VHDX block size: multiple of 1 MB between 1 and 256 MB (Version2 create params). Sector size: 512 or 4096 for VHDX. Differencing disk MaximumSize must be 0 (inherits parent). [OFFICIAL] https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/ns-virtdisk-create_virtual_disk_parameters
- Max size: VHD page states 2,040 GB for dynamic and differencing VHD. The VHDX maximum (64 TB per the VHDX spec) was NOT confirmed in this session. [UNVERIFIED here] Spec: https://learn.microsoft.com/en-us/openspecs/windows_protocols/ms-vhdx/
- 4K-native physical disks: not researched. [UNVERIFIED] Must test on a 4Kn disk. `PhysicalDisk.LogicalSectorSize` is queryable. https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/ns-virtdisk-get_virtual_disk_info
- Fixed vs dynamic parent: Microsoft recommends fixed for production. A fixed base costs its full size on disk. A dynamic parent cannot be expanded after children exist ("expanding a dynamic parent breaks the chain" is only a Q&A answer: [SECONDARY]).

### 1.10 Recovery, tampering
- BCD location: `\EFI\Microsoft\Boot\bootmgfw.efi` is documented for the boot manager; BCD store normally beside it in `\EFI\Microsoft\Boot\BCD` on the ESP. [OFFICIAL for bootmgfw path: https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/bcd-system-store-settings-for-uefi ; BCD file path itself UNVERIFIED in a fetched page]
- The ESP is FAT32 and not BitLocker-encrypted (BCD "stored on a nonencrypted partition", countermeasures page above). Any local administrator (and anyone with offline access) can change it.
- `bcdedit /bootsequence <id>` sets "the one-time boot sequence to be used by the boot manager." [OFFICIAL] https://learn.microsoft.com/en-us/windows-hardware/drivers/devtest/bcdedit--bootsequence . Use for "boot into X once", not as the freeze mechanism. Persistent switching uses `/default`.
- WMI BCD provider (root\WMI BcdObject/BcdStore): known to exist, not researched in this session. [UNVERIFIED here]

---

## 2. BitLocker and alternatives given the native-boot restriction

What is documented:
- OS volume: BitLocker is impossible for the VHDX volume and for its host volume (section 1.4). [OFFICIAL]
- Separate data volume: BitLocker on a separate fixed data drive (not the one holding the VHDX) is a standard feature; "Any number of internal, fixed data drives can be protected". [OFFICIAL] BitLocker FAQ. BUT: "Automatic unlocking for fixed data drives requires the operating system drive to also be protected by BitLocker." So with a VHD-hosted OS, data drives need password/smart-card/manual unlock, not auto-unlock. [OFFICIAL] https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/faq
- EFS: cannot be used on the VHDX host volume (createvirtualdisk page). EFS inside the OS volume works but its keys live in the user profile, which a freeze reverts; encrypted files outside the chain (ThawSpace) would become unreadable after the next reboot unless keys are escrowed outside. [INFERENCE]
- Device Encryption/auto BitLocker: relies on OS volume BitLocker; cannot apply. [INFERENCE]
- TPM-sealed secrets: can still be used by apps via TPM APIs/DPAPI-NG? Not researched. [UNVERIFIED]
- Disk2vhd cannot convert BitLocker volumes (must be fully decrypted first), documented. [OFFICIAL] https://learn.microsoft.com/en-us/sysinternals/downloads/disk2vhd

Security lost with native-boot VHDX (no BitLocker on OS or host): [INFERENCE from documented limits]
1. Data at rest: everything in base.vhdx, the children, pagefile.sys, and any ThawSpace on the host volume is readable offline by anyone with the disk (stolen laptop, WinPE boot).
2. Offline integrity: attacker with offline access can replace base.vhdx, edit BCD on the ESP, plant a backdoor in the frozen baseline, and it persists because it is "the baseline".
3. Secure Boot + TPM still protect the firmware to bootmgr/winload chain, but not the VHDX content.
4. Compliance regimes that mandate full-disk encryption for OS volumes cannot be met by this engine.
5. Page file on the unencrypted host contains memory pages, credentials fragments.

Strongest mitigation: place user-sensitive persistent data on a separate BitLocker-protected volume with a password protector (documented), keep the OS volume non-sensitive. Does not restore OS-volume encryption.

---

## 3. Windows Virtual Disk API (virtdisk.dll) and BCD

All [OFFICIAL] unless marked. Min client Windows 7 for v1 structs; v2 structs (VHDX, 4096 sectors) Windows 8+.
- `CreateVirtualDisk`: differencing via `ParentPath` (MaximumSize 0); v2 gives `ParentVirtualStorageType`, `ResiliencyGuid`. https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/nf-virtdisk-createvirtualdisk and .../ns-virtdisk-create_virtual_disk_parameters
- `MergeVirtualDisk`: "Merging a disk requires that the affected disks be detached during the operation"; interrupted merge "child disk is still usable. ... can be rerun to finish"; merge modifies the parent and invalidates other children of that parent. https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/nf-virtdisk-mergevirtualdisk . Use for "thaw then keep changes as new baseline" (merge child into base) only if the base is not mounted and no other children exist (or are recreated).
- `OpenVirtualDisk`: RWDepth controls how many layers open read/write; others read-only. ReadOnly flag in v2. https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/ns-virtdisk-open_virtual_disk_parameters
- `GetVirtualDiskInformation`: `ParentLocation` (resolved flag and path), `ParentIdentifier`, `ParentTimestamp`, `IsLoaded`, `FragmentationPercentage`, `PhysicalSize`. Detect a mismatching parent before booting. https://learn.microsoft.com/en-us/windows/win32/api/virtdisk/ns-virtdisk-get_virtual_disk_info
- AttachVirtualDisk: used for offline servicing (attach base, mount, DISM). Detail page not fetched. [UNVERIFIED here]
- Privilege: calling these needs admin (service as SYSTEM). The API surface runs in user mode and uses inbox drivers only (VDrvRoot.sys, FsDepends.sys, Vhdmp.sys). [OFFICIAL] about-vhd page.

---

## 4. Volume Shadow Copy

- Revert: `IVssBackupComponents::RevertToSnapshot` "is only supported on Windows Server operating systems", Minimum supported client "None supported". Only persistent contexts. Cannot be cancelled or undone; resumes after reboot. https://learn.microsoft.com/en-us/windows/win32/api/vsbackup/nf-vsbackup-ivssbackupcomponents-reverttosnapshot [OFFICIAL]
- `vssadmin revert shadow`: documented in the Windows Server command reference; same Server-only conclusion. I did not fetch the vssadmin page successfully (404 on my URL). [SECONDARY via search summary]
- Client-accessible shadow copies exist (System Protection / previous versions) but there is no supported client volume revert; file-level restore of OS files in use and registry hives from a running system is not possible (files locked). [INFERENCE]
- VSS with BitLocker: "shadow copies made prior to enabling BitLocker will be automatically deleted". [OFFICIAL] BitLocker FAQ.
- VSS and native-boot: the host partition cannot be in a snapshot (section 1.4). [OFFICIAL]
- Verdict: not a viable full-C: restore on Pro. Useful only as a file-level baseline source (read-only mounted snapshot) for an offline engine; whether "file-level" from snapshot captures consistent registry is [INFERENCE: yes, VSS gives crash-consistent hives, but not application-consistent].

---

## 5. WinRE / WinPE as offline restore environment

- WinPE is "a small operating system used to install, deploy, and repair". Limits: "may not be used for any purpose other than deployment and recovery"; shell auto-restarts after 240 hours (Windows 10 1803+); changes lost on reboot; supports optional BitLocker, TPM, Secure Boot components. [OFFICIAL] https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/winpe-intro
- WinPE delivery: add-on to the ADK. [OFFICIAL] same page.
- Redistribution/licensing: I could NOT find official text allowing a third-party software vendor to ship WinPE to end-customers. A Microsoft Q&A answer (unofficial) claims commercial redistribution as part of a product is not permitted by the standard ADK EULA and requires a separate agreement via a Microsoft distributor. [SECONDARY] https://learn.microsoft.com/en-us/answers/questions/5933103/commercial-distribution-of-windows-pe-with-proprie . Action: read the ADK + WinPE add-on license in the installer, and obtain Microsoft/legal confirmation before shipping any WinPE image. [UNVERIFIED -> blocker for a WinPE-based design]
- Using the customer's existing on-disk WinRE avoids shipping WinPE, but modifying/replacing it is a separate question. Not researched. [UNVERIFIED]
- BitLocker in WinRE: "On devices that support specific PCR 7 measurements, the TPM can unlock BitLocker-protected drives in Windows RE, but only if the Windows RE environment is unmodified. If ... modified ..., the drives stay locked until the BitLocker recovery key is provided." (paraphrase from search summary of Microsoft page) [SECONDARY summary of OFFICIAL] https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/recovery-overview . A custom WinPE/WinRE therefore may prompt for the recovery key on every restore boot. Must be lab-tested.
- Secure Boot: WinPE from the ADK is Microsoft-signed, boots under Secure Boot. [INFERENCE; WinPE page lists Secure Boot support]
- Boot time cost: no data. Estimated tens of seconds to boot WinPE plus restore time proportional to changed data. [UNVERIFIED estimate]
- Offline restore mechanics (design analysis, not sourced): volume is not mounted by a running OS, so file locks are gone and registry hives are plain files. Options: (a) block copy of a baseline partition image (needs a baseline copy of full size; BitLocker-hostile unless both copies are within an encrypted container), (b) file-level restore driven by an NTFS USN journal change list (journal is readable by user mode without a driver; an admin can delete or wrap it, so the list cannot be trusted as the only record), (c) full DISM re-apply of a WIM (minutes, not seconds). [INFERENCE]
- `reagentc /boottore` sets a one-time WinRE boot without disabling BitLocker. [UNVERIFIED here; recalled, not sourced]

---

## 6. Other options

| Option | Full C: restore | Pro | Power-loss safe | Speed | Security impact | Licensing | Evidence |
|---|---|---|---|---|---|---|---|
| UWF | Yes (whole volume overlay) | **No** (Home No, Pro No, Ent/Edu/IoT yes) | Yes (overlay discarded) | Instant | Fine; BitLocker supported (not re-verified) | Ent/Edu | https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/ (owner excluded) |
| Windows Reset / push-button | Yes (reinstall) | Yes | Mostly | Many minutes, loses state | BitLocker prompts in WinRE for some protectors | None | Not fetched in this session. [UNVERIFIED]. BitLocker/WinRE note: recovery-overview page above |
| VSS persistent shadow copies | Not revertable on client | n/a | n/a | n/a | n/a | n/a | RevertToSnapshot Server-only (section 4) |
| Storage Spaces | No CoW rollback of boot volume; UWF doc says UWF does not support Storage Spaces | Yes | n/a | n/a | n/a | n/a | Not researched as a boot volume. [UNVERIFIED] |
| ReFS block cloning / Dev Drive | No: cloning is file-level on one ReFS volume; Dev Drive is for dev workloads, 50 GB free recommended | Dev Drive "available on all Windows SKU" | n/a | n/a | n/a | n/a | https://learn.microsoft.com/en-us/windows-server/storage/refs/block-cloning , https://learn.microsoft.com/en-us/windows/dev-drive/ . Windows client system volume on ReFS: not documented as supported. [UNVERIFIED] |
| Hyper-V (OS in a VM, checkpoints, differencing) | Guest only; host OS unprotected | Pro, Ent, Edu (not Home) | Guest VHDX same dynamic caveats | Native-ish | Host stays exposed; user must work inside a VM; GPU/peripherals limited | Guest needs own licence | https://learn.microsoft.com/en-us/windows-server/virtualization/hyper-v/get-started/install-hyper-v |
| Windows Sandbox | No (apps only, discarded on close) | Pro, Ent, Edu, Pro Edu | Yes | Seconds | Strong isolation, not whole-OS | Included | https://learn.microsoft.com/en-us/windows/security/application-security/application-isolation/windows-sandbox/windows-sandbox-overview |
| Shared PC mode / guest accounts | No: deletes accounts / reclaims disk, not system files/registry | Pro, Ent, Edu, IoT (SharedPC CSP) | n/a | Fast | Policy-only | None | https://learn.microsoft.com/en-us/windows/configuration/shared-pc/set-up-shared-or-guest-pc , https://learn.microsoft.com/en-us/windows/client-management/mdm/sharedpc-csp |
| Windows Backup / System Restore points | Partial; not whole volume incl. profiles | Yes | n/a | n/a | n/a | n/a | Not researched. [UNVERIFIED] |
| IoT Enterprise / Kiosk (Assigned Access) | IoT Ent gets UWF; kiosk only restricts UI | IoT Ent separate licence | n/a | n/a | n/a | OEM/IoT licensing | UWF editions table. Assigned Access detail not researched |
| Native VHDX base + differencing child | Yes (entire C: incl registry, services, profiles) | Per community yes; no official matrix | Child disposable; base read-only | Instant revert; creating child seconds (UNVERIFIED) | No BitLocker on OS/host; tamper exposure | Needs licence check (section 7) | Section 1 |
| Offline restore from WinRE (file/USN or image) | Yes | Yes | Needs resumable design | Minutes per boot unless diff-based | BitLocker-compatible only if WinRE unlock works | WinPE redistribution blocked/unclear; own WinRE use TBD | Section 5 |

Microsoft-signed copy-on-write mechanisms other than UWF and VHDX for a physical boot volume: none found. (`Microsoft's Windows has no other documented writable-overlay for system volume on Pro`; absence of evidence, not proof.) [UNVERIFIED]

---

## 7. Licensing

- Windows client licence terms regarding running from a VHDX on the licensed device: not found in this session. Search surfaced only volume-licensing virtualisation terms (VM scenarios), not native-boot VHD. Native boot is a documented feature on the same device, same OS install, so single-device use is plausibly fine, but this is [UNVERIFIED]. Action: legal review of the Windows 10/11 Pro EULA and volume licence terms.
- WinPE / ADK: see section 5; redistribution unresolved. WinPE page also restricts use to "deployment and recovery". [OFFICIAL for restriction]
- Disk2vhd: Microsoft's page states P2V of a Windows installation is valid for customers with Software Assurance and full retail copies of Windows XP, Vista and 7, and that OEM-installed copies "may not be transferred to a virtual hard drive in accordance with Microsoft licensing terms." The text was written for XP/Vista/7; its applicability to Windows 10/11 is unstated. [OFFICIAL, dated] https://learn.microsoft.com/en-us/sysinternals/downloads/disk2vhd . Also: Disk2vhd does not support BitLocker volumes; attaching its VHD on the source machine changes disk signature and breaks BCD references. Same page. For physical PCs, most Windows 10/11 licences are OEM, so P2V of existing OEM installs is a licensing risk to confirm. [INFERENCE]
- Safer conversion route: apply a fresh/captured WIM (DISM `/Apply-Image`) into a new VHDX on the same device, as in Microsoft's documented native-boot procedure. [OFFICIAL] boot-to-vhd page.
- Faronics Deep Freeze: product spec lists Windows 7, 8.1, 10 (to 22H2) and 11 (to 26H2) and Server 2008 R2-2025; ThawSpace 16 MB to 1024 GB; compatible with Core Isolation; 10% free space needed. [SECONDARY via search of faronics.com] https://www.faronics.com/document-library/document/deep-freeze-product-spec-sheet . BitLocker: old release note 7.61 says BitLocker support was added. [SECONDARY] https://faronics.kayako.com/article/386-deep-freeze-7-61-released . Current BitLocker/Secure Boot statements not verified.

---

## 8. Unresolved / must-test list (spike backlog)

1. Create child B from base while booted from child A (base open).
2. Pro native boot with Secure Boot ON, HVCI ON, TPM 2.0: does VBS/HVCI start; any BitLocker-unrelated prompts.
3. Power-cut matrix: during child creation, during BCD flip, during base thaw writes.
4. Behaviour when host volume is full (differencing exhaustion): guest bugcheck vs I/O errors.
5. Cumulative update on base while thawed; feature update on base; new-base-from-WIM flow.
6. WinRE availability for the VHD OS; fallback entry.
7. Fast Startup / hibernation state under VHD boot.
8. Performance: boot time, IOPS, vs same hardware natively installed. 512e and 4Kn disks.
9. BitLocker policy fighting (Intune/GPO enforcing OS-drive encryption on VHD volume).
10. Licensing opinions (Windows EULA on VHD boot, ADK/WinPE).
