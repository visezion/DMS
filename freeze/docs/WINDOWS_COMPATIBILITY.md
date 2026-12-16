# DMS Freeze - Windows Compatibility

Status: foundation iteration. All Microsoft pages were accessed on 2026-11-27. **No protection has been validated on any
Windows edition yet**; the tested matrix in section 7 says so cell by cell.

## 1. Summary

- The UWF provider works only on the editions Microsoft documents as supported: **Enterprise, Education and IoT Enterprise**.
  Windows Home and Windows Pro are documented as not supported.
- **Windows Pro Education is not listed anywhere in Microsoft's UWF documentation.** It is therefore treated as
  **unsupported** until it is tested on a real installation. The engine uses an exact `EditionID` allowlist, so
  "Pro Education" is rejected. The older agent code accepted it by substring match (finding U-5 in `IMPLEMENTATION_STATUS.md`).
- Windows Pro, including the Windows 10 Pro development host, cannot use UWF. It is protected by the **VHDX provider**
  ("DMS Native Protection", reboot to restore from a differencing VHDX, section 6a), which exists and has had its first
  hardware run (section 7). The block-level native filter driver (section 6) is still design only (`DRIVER_DESIGN.md`).
- Fast Startup and hibernation must be off on protected machines.
- Domain-joined machines need explicit handling of the machine-account password.

## 2. UWF edition support (Microsoft documentation)

The authoritative statement is the **Requirements** table of the UWF overview, repeated in the WMI class pages:

| Windows edition | Supported (Microsoft) |
|---|---|
| Windows Home | No |
| Windows Pro | No |
| Windows Enterprise | Yes |
| Windows Education | Yes |
| Windows IoT Enterprise | Yes |

Source: https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/ (page text dated 2018, content updated
2025-01-17); the same table appears in https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwf-filter ,
`uwf-overlay` and `uwf-volume`.

The UnifiedWriteFilter configuration service provider adds a version and variant statement for every node: editions
"Pro: no; Enterprise, Education, IoT Enterprise / IoT Enterprise LTSC: yes", applicable OS "Windows 10, version 1709 [10.0.16299]
and later".
https://learn.microsoft.com/en-us/windows/client-management/mdm/unifiedwritefilter-csp (updated 2026-10-23)

### Edition by edition

| Edition or variant | Documented? | Engine behaviour (`UwfEditionPolicy`, exact `EditionID`) | Notes |
|---|---|---|---|
| Home | Not supported | Rejected (`edition_unsupported`) | |
| Pro | Not supported | Rejected | The development host is Windows 10 Pro 19045. |
| **Pro Education** | **Not listed.** No Microsoft UWF page names it. A Microsoft training-page snippet found in search (not independently re-fetched) says Pro Education has the same features as Pro, which is listed as unsupported. | Rejected (`ProfessionalEducation` is not on the allowlist) | Treat as unsupported. **Not verified** on an installation. If it is ever found to work, adding it is a one-line allowlist change plus a test. |
| Pro for Workstations | Not listed | Rejected | |
| Enterprise | Supported | Accepted (`Enterprise`, `EnterpriseN`) | |
| Education | Supported | Accepted (`Education`, `EducationN`) | |
| IoT Enterprise | Supported | Accepted (`IoTEnterprise`) | |
| IoT Enterprise LTSC | Supported (CSP page names it) | Accepted (`IoTEnterpriseS`) | |
| Enterprise LTSC (LTSB) | Not named separately. Reasonably part of "Enterprise" but not stated. | Accepted (`EnterpriseS`, `EnterpriseSN`) | The mapping from the documented family names to `EditionID` strings is an inference: Microsoft does not publish identifiers next to the table. |
| Enterprise multi-session | Not documented | Rejected (`ServerRdsh`) | Fails closed. For information only: the vendor's own release notes list this edition as a known install failure for its product. |
| Windows Server | Not documented | Rejected | UWF is a client feature (`Client-UnifiedWriteFilter`). |
| IoT Core | The HORM page lists "Windows IoT Core" and a search result describes UWF there | Rejected | Not a target. The old agent check accepted any name containing "iot". |
| Windows 11 | The UWF overview text says "Windows 10"; the CSP says "Windows 10, version 1709 and later" | Same allowlist | No page found that states Windows 11 support in so many words for the overview. |

Anything not on the allowlist, including unknown future values, is reported unavailable. Availability claims fail closed.

Availability also needs positive evidence the filter exists: a readable `UWF_Filter` instance, or `uwfmgr` output that can be understood.
The optional Windows feature is `Client-UnifiedWriteFilter` (shown as **Unified Write Filter** under **Device Lockdown** in
"Turn Windows features on or off"). Enabling or disabling UWF needs a restart.
https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwf-turnonuwf

## 3. UWF behaviour that affects DMS Freeze

| Topic | What Microsoft documents | Consequence |
|---|---|---|
| Volumes | Fixed disks, SSDs, internal USB and external SATA can be protected. External removable drives, USB devices and flash drives cannot. MBR and GPT. Up to 16 TB. | Removable media are never protected. |
| File systems | FAT and NTFS fully supported. Others (for example exFAT) can be protected but have no file exclusions or file commit. Storage Spaces are not supported. | Report unsupported volumes explicitly. |
| Early boot gap | "during device startup, NTFS file system journal files can write to a protected volume before UWF has started protecting the volume." | A small window exists before protection starts. The native filter is meant to close it. |
| Overlay | RAM overlay is the default; disk overlay optional; default size 1024 MB; warning 512 MB; critical 1024 MB. `uwfmgr overlay set-type DISK` requires UWF to be disabled in the current session. Events from `uwfvol` in the System log: ID 1 warning, 2 critical, 3 back to normal. | The engine reads consumption through `UWF_Overlay` and reports `overlay.status`. |
| Exhaustion | Writes fail with a not-enough-space error, the device "may become unresponsive and sluggish", a normal shutdown can take "up to an hour or longer", and "Windows 10 19H1 and later will automatically restart if the maximum size of the overlay is exceeded". `uwfmgr restart` and `shutdown` are safe when the overlay is full. | The baseline is not written. The engine should use UWF's restart rather than a normal one when the overlay is critical. |
| Exclusions | Take effect only after a restart; the folder must exist; changes need an administrator. **Never exclude** `\Windows\System32\config\{DEFAULT,SAM,SECURITY,SOFTWARE,SYSTEM}`, `\Users\<name>\NTUSER.DAT`, `\Windows\BOOTSTAT.DAT`, `%SystemDrive%\EFI\Microsoft\Boot\BOOTSTAT.DAT`, `%SystemDrive%\Boot\BOOTSTAT.DAT`, a volume root, `\Windows`, `\Windows\System32`, `\Windows\System32\Drivers`, or paging files. Subfolders and files under these folders may be excluded. Excluding `bootstat.dat` causes stop error 0x7E. Registry exclusions are allowed only under `HKLM\BCD00000000`, `SYSTEM`, `SOFTWARE`, `SAM`, `SECURITY`, `COMPONENTS`. | The engine deny-list must include at least the documented never-exclude set. Antivirus signature folders may need an exclusion; consult the antivirus vendor. |
| First enable | Disables paging files, system restore, SuperFetch, file indexing, fast boot and the defragmentation service, and sets `bootstatuspolicy` to `ignoreallfailures`. After `filter enable` and a restart, Windows Update, Store updates, registry reorganisation and the maintenance hour are disabled. Microsoft states that if UWF is later disabled "features above will not be turned on automatically" (paging files, system restore, SuperFetch, indexing, fast boot, defragmentation stay off); the page says the Windows Update, Store, registry-reorganisation and maintenance-hour settings are reverted after `uwfmgr filter disable` and a restart. | Report these side effects. A thawed device that was once protected keeps the first-enable changes. A Windows Update task needs servicing mode or a thawed session. |
| Servicing mode | `uwfmgr servicing enable` clears the overlay, restarts, runs a maintenance hour with the filter disabled, applies Windows and Store updates, then re-enables UWF. "Servicing mode requires that all user accounts on the system have a password." | Preflight must check for accounts without a password before using servicing mode. |
| Date and time | On a protected system drive C, the time cannot be permanently set to the past. | Known limitation. |
| Paging | UWF "supports paging ... if the page file exists on an unprotected volume." | Place the page file on an unprotected volume. |
| HORM | Needs a RAM overlay, all fixed volumes protected and no exclusions; not supported on Windows 11 24H2 and later with VBS enabled. | Not used by DMS Freeze. |
| Management | `uwfmgr.exe` (administrator for changes), the WMI provider in `root\standardcimv2\embedded` (`UWF_Filter`, `UWF_Volume`, `UWF_Overlay`, `UWF_OverlayConfig`, `UWF_RegistryFilter`, `UWF_Servicing`) and the CSP. | The engine reads with WMI and falls back to `uwfmgr get-config`. |

Sources: the overview, `uwfoverlay`, `uwfexclusions`, `service-uwf-protected-devices`, `uwf-turnonuwf`, `uwfmgrexe`,
`hibernate-once-resume-many-horm` and `uwf-filter`/`uwf-overlay`/`uwf-volume` pages under
https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/ .

`uwfmgr.exe` sub-commands documented by Microsoft: `Get-Config`; `Filter` (Enable, Disable, Reset-Settings, Shutdown, Restart);
`Volume` (Get-Config, Protect, Unprotect); `File`; `Registry`; `Overlay` (Get-Config, Get-AvailableSpace, Get-Consumption, Set-Size,
Set-Type, Set-WarningThreshold, Set-CriticalThreshold, Set-Passthrough, Set-Persistent, Reset-PersistentState); `Servicing` (Enable,
Disable, Update-Windows, Get-Config). The sub-commands the old agent probe called (`filter get-config`, `filter get-current-session`,
`filter get-next-session`) are **not** in this reference.
https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwfmgrexe

## 4. Domain-joined devices

| Topic | Documented fact |
|---|---|
| Machine-account password | Windows changes it automatically, by default every 30 days (Windows 2000 and later). https://learn.microsoft.com/en-us/troubleshoot/windows-server/windows-security/disable-machine-account-password |
| Why a restore breaks trust | If the password changes while protected and the change is discarded at restart, the device holds an older password than the domain controller. This is an **inference** from how both documents fit together. A Microsoft statement of the effect for UWF specifically was not found. |
| UWF's own setting | `PersistDomainSecretKey` (CSP, current and next session): "Indicates if the domain secret registry key is in the registry exclusion list. If the registry key isn't in the exclusion list, changes aren't persisted after a restart." **Default: true.** The CSP also has `PersistTSCAL` for the Terminal Server client access license key, default true. https://learn.microsoft.com/en-us/windows/client-management/mdm/unifiedwritefilter-csp |
| What not to do | The exclusions page lists `HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC` under "Don't add exclusions for". https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwfexclusions |
| Alternative | Disable client-side changes with `DisablePasswordChange = 1` under `HKLM\SYSTEM\CurrentControlSet\Services\Netlogon\Parameters`, or refuse changes on domain controllers with `RefusePasswordChange = 1`. Microsoft states the security risk: with changes disabled, a discovered password can be used for pass-through authentication. It also names "virtual guests where you bring back older snapshots" as a use. |

Engine behaviour:

- Preset `domain_trust` (default on for domain-joined devices) maps, for the UWF provider, to `PersistDomainSecretKey = true`. It does
  **not** add a raw registry exclusion. This differs from the wording of contract section 3 (open issue C-1).
- The engine reports `compatibility.domain_joined`. The restart test with a domain-joined VM (T-10) must cover a password change
  that happens while protected.
- For the native provider, which cannot exclude registry keys, domain-trust handling is open (the policy route above is the candidate).

## 5. Fast Startup and hibernation

| Fact | Source |
|---|---|
| UWF "doesn't support the use of fast startup when shutting down your device. If fast startup is turned on, shutting down the device doesn't clear the overlay." | UWF overview |
| The first time UWF is enabled it disables fast boot. | `uwf-turnonuwf` |
| Fast Startup hibernates the kernel session at shutdown; a restart is not affected; `shutdown /s /t 0` is a full shutdown. | https://learn.microsoft.com/en-us/troubleshoot/windows-client/setup-upgrade-and-drivers/fast-startup-causes-system-hibernation-shutdown-fail |
| Disable by setting `HiberbootEnabled` to 0 under `HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power`; `powercfg /hibernate off` disables hibernation. | HORM page, https://learn.microsoft.com/en-us/windows-hardware/design/device-experiences/powercfg-command-line-options |
| UWF does not filter hibernation files. | HORM page |

Policy for DMS Freeze: `disable_fast_startup` defaults to true. The report carries `fast_startup_enabled` and `hibernation_enabled`.
`effective_state = protected` for a restore-on-restart claim must not be given while Fast Startup is enabled and a shutdown could
preserve the overlay (a decision for the engine; flagged in `KNOWN_LIMITATIONS.md`). `powercfg /h off` is not recommended as a
substitute for the registry value because no Microsoft page was found saying it disables Fast Startup.

## 6a. VHDX provider (DMS Native Protection)

The VHDX provider converts the physical Windows install into a baseline VHDX and boots a differencing child of it. Every restart
discards the child and creates a fresh one. It needs no UWF and no custom driver, so it is the route for editions UWF does not
cover. The engine's `edition` readiness check and the convert preflight (`vhdx preflight`) apply the rules below.

### Editions for native VHDX boot

Microsoft's native-boot pages name no excluded edition:
https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/deploy-windows-on-a-vhd--native-boot and
https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/boot-to-vhd--native-boot--add-a-virtual-hard-disk-to-the-boot-menu .
What DMS has actually run is much narrower, so the preflight separates "tested" from "not excluded".

| Edition (`EditionID`) | Microsoft excludes it? | Preflight | Tested by DMS |
|---|---|---|---|
| Pro (`Professional`), Pro for Workstations, Pro Education | No | Pass | Pro 26100: convert and protected boot only (section 7) |
| Education, Enterprise, Enterprise LTSC, IoT Enterprise (+LTSC), Server | No | Pass | Not tested |
| Home (`Core`, `CoreSingleLanguage`, `CoreN`) | No | **Warn**: "not verified on Home yet" (before 0.7.3 it was a hard fail with the claim that Home cannot boot from a VHDX; the Microsoft pages do not say that) | Not tested |
| Any other `EditionID` | No | Warn: not one of the verified editions | Not tested |
| ARM64 (any edition) | Not addressed | **Not supported**: no ARM64 builds exist and there is no ARM test hardware | Not tested |

### Limitations Microsoft documents for native VHDX boot

| Limitation | DMS behaviour |
|---|---|
| BitLocker on the host volume is not supported | Preflight fails when BitLocker is on for the system or the host volume. DMS never turns it off. |
| Hibernation is not supported from a VHDX | Preflight reports Fast Startup and hibernation; the convert turns them off in the baseline. |
| Dynamic disks are not supported for the volume that holds the VHDX | Preflight fails on a dynamic system volume. |
| The VHDX must not be on an SMB share | The host volume must be a fixed local NTFS volume (preflight `host_volume`). |
| Files that carry a `Zone.Identifier` stream can misbehave in a VHDX boot after the November 2022 Windows updates | Known issue, not worked around by DMS. Test downloaded installers on a protected PC before relying on them. |

### Known harmless artifact

Every boot of the protected child logs EventLog 6008 and Kernel-Power 41 ("the previous shutdown was unexpected"). The baseline was captured
from a running Windows, so its registry says it was not shut down cleanly. This does not indicate a crash. DMS does not suppress it.

### Expected duration and space

Measured on one PC (about 50 GB used): about 90 minutes (snapshot 20, capture 34, create VHDX under 1, apply 33, rest about 1).
The preflight estimates 1.6 minutes per GB used plus 10 minutes. The image-install estimate (15 minutes) is unmeasured.
The space rule counts the used space of the system volume **without** `pagefile.sys`, `hiberfil.sys` and `swapfile.sys` (the capture
excludes them), times 1.7, plus the host-space reserve and the page file (recreated outside the VHDX).

## 6. Native provider targets (design stage)

The block-level native filter driver does not exist yet. These are design targets, not claims.

| Item | Target |
|---|---|
| Windows | Windows 10 22H2 x64 and Windows 11 x64, **including Pro** (the reason the native provider exists). ARM64 and Server are not targets for the first release. |
| Firmware and disks | UEFI with GPT first. BIOS with MBR later if the lab allows. Single-disk NTFS volumes. |
| Excluded | Dynamic disks, Storage Spaces, volumes spanning several disks, removable media, the EFI system partition. |
| BitLocker | Supported with the filter above `fvevol` (verify with `!devstack`). Boot components are never modified. |
| Secure Boot and HVCI | Must work with both on. The build must be HVCI-compatible and signed through the Hardware Dev Center. |
| Fast Startup and hibernation | Must be off. |
| Page file and crash dump | On an unprotected volume, or crash dumps off. |
| Signing | HLK/WHCP for production; attestation for pilots (see `DRIVER_DESIGN.md` section 9). |

## 7. Tested matrix

"Not tested" means exactly that. The project has no Windows Enterprise, Education or IoT installation, no Hyper-V lab and no
signing certificate. The only machine used so far is the Windows 10 Pro development host.

| OS and edition | UWF provider | Native provider | Evidence |
|---|---|---|---|
| Windows 10 Pro 19045 (development host, not elevated) | Not applicable: UWF is unavailable on Pro. **No protection validated.** | Not implemented | Unit tests with fakes for the process runner, registry, WMI and clock ran here. They exercise logic, not Windows features. Results belong in `TEST_RESULTS.md`. |
| Windows 10 Enterprise or Education 22H2 | Not tested | Not implemented | none |
| Windows 11 Enterprise or Education 23H2, 24H2, 25H2 | Not tested | Not implemented | none |
| Windows 10 and 11 IoT Enterprise (including LTSC) | Not tested | Not implemented | none |
| Windows 10 and 11 Pro Education | Not tested (expected unsupported) | Not implemented | none |
| Windows 11 Pro | Not applicable | Not implemented | none |
| Enterprise multi-session, Server | Not tested (rejected by design) | Not applicable | none |
| Domain-joined with a password change while protected | Not tested | Not applicable | none |
| BitLocker on, Secure Boot on, memory integrity on | Not tested | Not tested | none |
| Windows feature update while protected | Not tested | Not tested | none |

### VHDX provider (DMS Native Protection)

| OS and edition | Result | Evidence |
|---|---|---|
| Windows 11 Pro 26100, physical PC (TESTPC), engine 0.7.2-preview, agent 1.15.3 | **convert:** install OK. **Boots protected:** OK (child B, session frozen). **Found:** the engine service start timed out at a later boot (Service Control Manager 7009 and 7000; the service stayed stopped, so the agent reported `engine_unavailable` and `next_child_ready=false`). Fixed in 0.7.3-preview (the service now reports started at once and does the slow start-up work afterwards) - **verified on this PC with 0.7.3-preview: the service started at once, initialised after about 11 s, the pipe was listening after about 21 s, the rotation took 171 ms and `next_child_ready` was true; thaw, engine install, agent update and refreeze (freeze_now) worked**. **Freeze verified (0.7.3-preview):** a program installed with winget in the frozen session was gone after a restart; the PC started from child B with `next_child_ready` true and `child_reused` false. 0.7.4-preview fixes the diagnostics of `child_reused` and the state commit warnings - **verified on this PC: after a refreeze the engine logged `Session stamp: child a, ... OS starts since then 1, ... -> reused=false`, and the frozen session logged no `state_commit_failed`** (one is still logged in the short transition session of a refreeze, before the provider has observed its state links). A boot without the engine reuses the same child once more (see `child_reused` in the boot report, 0.7.3-preview). **Maintenance sessions, recovery boot and uninstall: NOT tested.** | TESTPC session logs and the System event log, 2026-12. |
| Any other edition, Windows 10, Home, ARM64 | Not tested | none |

When a cell is filled in, record the build number, the edition `EditionID`, the date, who ran it, and a link to the evidence
(log, screenshot, WinDbg output). A cell without evidence stays "Not tested".

## 8. Facts the engine reports (`compatibility` object)

`os_caption`, `edition_id`, `build`, `architecture`, `firmware` (uefi or bios), `secure_boot`, per-volume BitLocker state,
`fast_startup_enabled`, `hibernation_enabled`, `domain_joined`. Provider availability is reported with a reason from
`ok`, `not_windows`, `edition_unsupported`, `feature_not_installed`, `feature_pending_restart`, `tool_missing`, `not_elevated`,
`probe_failed`, `driver_not_installed`, `driver_version_mismatch`, `disabled_by_policy`.

## 9. Preflight checklist (what `protection_diagnostics` should assert)

1. Edition is on the allowlist, or the native driver is installed and matches.
2. The elevated engine can read `UWF_Filter` (UWF) or the driver handshake (native).
3. Fast Startup is off; hibernation is off or understood.
4. The page file is not on a protected volume.
5. Engine data directories exist, are owner-only, and are excluded **and effective in this session**.
6. Domain-joined: `PersistDomainSecretKey` is on, or the machine-account policy is deliberate.
7. Every user account has a password if servicing mode will be used.
8. Free disk space for a disk overlay, or RAM headroom for a RAM overlay.
9. Third-party volume filters and antivirus are known (for exclusions and ordering).
