# DMS Freeze - Native Driver Design Review

Status: **Phase 4 pass-through prototype written (2026-11-30); it protects nothing and has not been loaded on any machine.**
`freeze/driver` holds a WDM volume filter that attaches to one secondary volume and passes every request through, its package and
build, and the scripts for a disposable development VM (`freeze/driver/README.md`, `BUILD.md`). The decisions it needed are in section
14a. Copy-on-write (Phase 5) and everything after it are not started. The rest of this review is still the design to follow.

This document is the architecture review that must precede any driver code. Microsoft documentation is cited by URL; every
page was accessed on 2026-11-27. Three kinds of statement are kept apart:

- **Documented**: a Microsoft page says it. The URL is given.
- **Inference**: reasoning from documented facts. Marked "Inference".
- **Gap**: no authoritative Microsoft page was found. Marked "Gap". These must be settled empirically in the VM lab before
  they are relied on.

## 1. Why the driver is not implemented

| Blocker | Evidence | Consequence |
|---|---|---|
| No Windows Driver Kit (**resolved 2026-11-30**) | `C:\Program Files (x86)\Windows Kits\10\Include` holds only user-mode SDK folders; the `km` folder does not exist. Resolved without installing anything: WDK 10.0.26100.6584 is used from its NuGet package, extracted outside the repository (`freeze/driver/BUILD.md`) | The Phase 4 filter now compiles and links on the development host |
| No driver-signing certificate | None available | A kernel driver cannot be loaded with Secure Boot on, and cannot be shipped (section 9) |
| No disposable test VMs (being set up, 2026-11-30) | None provisioned yet; the owner is creating VMware VMs | A boot-start storage filter can make a machine unbootable; testing it on the owner's primary workstation is forbidden by the safety rules (contract section 9) |
| Host is Windows 10 Pro 19045, not elevated | `EditionID` Professional | UWF is unavailable, and no administrative or boot-configuration command may run |

A volume filter that loads at boot sits in the path of every read and write of the system volume. A defect there can cause
boot failure (stop code 0x7B, `INACCESSIBLE_BOOT_DEVICE`) or silent data corruption. That is why the design is written first and
why a portable C reference of the storage logic exists in `freeze/storage-engine`, tested in user mode.

What does exist: the storage engine reference (block map, overlay backends, persistent control block) and its tests, documented in
`STORAGE_ENGINE_DESIGN.md`. It is portable C17 written against a small platform shim so it can later be compiled into a driver. It
is reported by its authors to compile with `cl /kernel` on this host without WDK headers (not re-run for this review) and has user-mode tests only. It is not a driver, and it does not prove that
the code builds against the real WDK headers, passes Code Analysis for drivers or behaves under Driver Verifier.

## 2. Requirements for the native provider

1. Redirect every write to a volume it protects into an overlay. There is no write path to the baseline: the base device
   interface of the reference engine has a read callback and nothing else.
2. Reads return overlay data for redirected blocks and baseline data for everything else.
3. Overlay exhaustion fails writes with an error. It never falls back to writing the baseline.
4. The protection state of each boot is decided before the volume is used, from a persistent control block that survives restarts.
5. Report protection only from read-back of the driver's own state (contract 1.2).
6. Recovery and removal stay possible for authorised administrators, including when the machine cannot boot normally.
7. No hiding, no hooking of other drivers, no evasion (section 12).

Non-goals: protecting firmware, the boot sector or the EFI system partition; protecting removable or network storage;
multi-disk volumes and Storage Spaces; replacing antivirus, EDR or backup.

## 3. Windows storage stack and attachment point

### 3.1 What Microsoft documents

- Storage drivers form class, port and miniport layers. An upper filter storage driver sees IRPs from drivers higher in the
  stack; a lower filter sees SRBs issued by the class driver.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/storage/storage-driver-architecture
- The disk device-object tree: the port driver creates a physical device object per target, the class driver's function
  device object attaches above it, and the partition manager attaches to the function device object of partition 0 and
  handles PnP for all partitions. Example given by Microsoft: a filter device object created by a disk-encryption filter and
  attached to the PDO for partition 1.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/storage/device-object-example-for-a-scsi-hba
- A volume is a device object (a leaf of a tree), and the file system mounts on it. Even after mounting, "storage filter drivers
  can still attach to the top of the storage stack". When a file system sends an IRP it goes to the storage device object for the volume,
  not to the topmost device object.
  https://learn.microsoft.com/windows-hardware/drivers/ifs/how-the-volume-is-mounted ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ifs/storage-device-stacks--storage-volumes--and-file-system-stacks
- Filters are registered through `UpperFilters` and `LowerFilters` (REG_MULTI_SZ lists of service names) on a device class or a
  device. Volume class GUID `{71A27CDD-812A-11D0-BEC7-08002BE2092F}` ("storage volumes as defined by the system-supplied logical
  volume manager"); DiskDrive class `{4D36E967-E325-11CE-BFC1-08002BE10318}`; NVMe disks are a separate class,
  NvmeDisk `{75416E63-5912-4DFA-AE8F-3EFACCAFFB14}`.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/system-defined-device-setup-classes-available-to-vendors
- Order matters: "Filter registration using the AddReg directive simply appends the filter to the end of the filter list", and the
  order of the list "determines where in the stack the filter is loaded".
  https://learn.microsoft.com/en-us/windows-hardware/drivers/develop/device-filter-driver-ordering
- Stack build order: lower filters attach before the function driver, upper filters after it; the last device object attached is
  at the top.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/adding-a-pnp-device-to-a-running-system ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/gettingstarted/device-nodes-and-device-stacks
- `volsnap.sys` "is a storage filter driver that loads on top of the storage stack below file systems". The system VSS provider
  intercepts reads and writes "between the file system and the volume manager". `IOCTL_VOLSNAP_FLUSH_AND_HOLD_WRITES` must be
  passed down through every filter between the file system and volsnap.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ddi/ntifs/ni-ntifs-ioctl_volsnap_flush_and_hold_writes ,
  https://learn.microsoft.com/windows-server/storage/file-server/volume-shadow-copy-service
- BitLocker's `fvevol.sys` is in the volume stack. Its documented behaviour: the filter "must decrypt or encrypt data in real time,
  sector by sector" (archived 2008 R2 page), and `fsutil bypassio state` reports "Volume stack bypass is disabled (fvevol.sys)" when
  BitLocker is enabled.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ifs/bypassio

### 3.2 Gaps

- **Gap:** no authoritative Microsoft page gives the relative order of `volsnap`, `fvevol`, `rdyboost`, `partmgr`, `volmgr` or
  which end of an `UpperFilters` list is nearest the function driver. Community material exists and is not relied on.
- **Gap:** no page states which IRP major functions a non-file-system volume filter receives.
- **Inference:** from "lower filters before the function driver, upper filters after, last attached is top" plus "order
  matters", the **last** `UpperFilters` entry probably ends up topmost.

Both gaps are closed by one lab procedure: on each target build, attach WinDbg and run `!devstack` on a volume device object
(see section 11). The result is part of the compatibility record, not an assumption.

**Observation (2026-11-30, development host, Windows 10 Pro 22H2 build 19045, read-only):** the device property `DEVPKEY_Device_Stack` of a
data volume (`STORAGE\VOLUME\...`) lists, top first, `\Driver\volsnap`, `\Driver\volume`, `\Driver\iorate`, `\Driver\fvevol`,
`\Driver\volmgr`. So on this build `volsnap` is above the volume function driver and `fvevol` below it. By the documented build order
(device upper filters attach after the function driver and before class upper filters), a filter in the device's `UpperFilters` lands
between `volsnap` and `volume`, above `fvevol`, which is the placement section 3.3 asks for. To be confirmed with the filter attached in
the VM on each Windows 11 build (Phase 4 exit criterion 2); `Test-PassThrough.ps1` records the stack.

### 3.3 Candidates

| | Volume-class upper filter (recommended) | Disk-class filter | Below the partition manager |
|---|---|---|---|
| Sees | One volume at a time, volume-relative offsets | Whole disk: partition tables, boot sectors, every partition | Whole disk, physical offsets |
| Matches the product model | Yes: `volumes[]`, one overlay per volume, same unit as UWF | Partly: protects what UWF cannot (partition tables) at a high price | Same as disk class |
| BitLocker | Above `fvevol` it sees plaintext | Below `fvevol`, so it sees ciphertext | Ciphertext |
| Dynamic or multi-disk volumes | Detectable (volume extents) and rejectable | Must model them | Must model them |
| NVMe | Volume class covers NVMe-backed volumes | NvmeDisk is a separate class, so two registrations (Inference) | Same |
| Writes sent straight to the disk (raw disk handle, SCSI or ATA pass-through) | **Not seen** (administrator-level path; not verified how far Windows restricts it on a disk with mounted volumes) | Seen | Seen |
| Blast radius of a bug | Per volume; can decline to attach to other volumes | Entire disk, including boot structures | Entire disk |
| Scope creep | Low | High: partition table writes, GPT repair, firmware boot entries | High |

The raw-write row is the main argument for a disk-level filter and is recorded as an open risk in `STORAGE_ENGINE_DESIGN.md` section 18
(items 3 and 4). It is accepted for the first release because it needs administrator rights, which the security model already treats as able to
defeat protection, but it means a volume filter cannot claim that **no** path reaches the physical medium (risk R-02).

Decision (proposed, to be confirmed): **volume-class upper filter**, attached **above `fvevol`** (verify with `!devstack`), WDM,
boot-start. The filter attaches only to volumes listed in its configuration and declines all others in `AddDevice` (returns success
without attaching), which keeps every unprotected volume out of the data path.

### 3.4 Why the filter must see plaintext, above BitLocker

1. **Transparent BitLocker operations (Inference).** `fvevol` encrypts and decrypts below the filter. Its metadata writes,
   conversion and key changes originate below us and therefore reach the disk directly. Their effect on the data the file system
   sees is nil, so the baseline remains the baseline in the plaintext view. A filter below `fvevol` would redirect those writes
   into the overlay and discard them at restart, which would revert BitLocker's own metadata and conversion progress.
2. **Meaning of an overlay block (Inference).** Above `fvevol` an overlay block is plaintext at a volume offset. Below it, it is
   ciphertext bound to a sector tweak. Both are internally consistent, but only the plaintext view lets future features (persistent
   spaces, per-file decisions, audit-only records) interpret the data.
3. **Confidentiality of a disk-backed overlay (Inference).** Plaintext in an overlay is only as private as the overlay medium. A
   RAM overlay is as private as RAM. A disk overlay needs one of: a medium on a BitLocker-protected volume, or an engine-level
   per-boot ephemeral key held only in nonpaged memory, which also makes the overlay unreadable after power loss. Kernel-mode
   cryptography in the data path is not designed here (open question OQ-D4).
4. **Boot components are never touched.** Whatever the placement, boot manager, BCD and TPM measurements must remain unchanged,
   because those are the documented BitLocker recovery triggers: changes to the boot manager, to PCR values in the validation
   profile, to the NTFS partition table, firmware updates and boot-order changes.
   https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/recovery-overview ,
   https://learn.microsoft.com/en-us/windows/security/operating-system-security/data-protection/bitlocker/countermeasures

Nothing found says that installing a boot-start filter or editing `UpperFilters` triggers BitLocker recovery. Verify in the lab (test T-18).

## 4. KMDF or WDM

Documented:

- KMDF supports filters. A filter must call `WdfFdoInitSetFilter`; requests with no queue are forwarded to the next driver.
  The framework ignores the filter's `WdfDeviceInitSetIoType`, `SetPowerInrush` and `SetPowerPageable` and takes the values from the
  next-lower device object.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ddi/wdffdo/nf-wdffdo-wdffdoinitsetfilter
- KMDF has no direct support for `IRP_MJ_FLUSH_BUFFERS` (use `EvtDeviceWdmIrpPreprocess`), does not hand the driver individual
  `IRP_MJ_PNP` or `IRP_MJ_POWER` minors, and `IRP_MJ_SCSI` is not in the callback table. Special-file (paging, dump) support is
  disabled by default and is set by the function driver.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/wdf/wdm-irps-and-kmdf-event-callback-functions ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/wdf/supporting-special-files
- Microsoft's model guidance: "In the rare case that your driver needs access to data structures not available through KMDF, use WDM".
  https://learn.microsoft.com/en-us/windows-hardware/drivers/gettingstarted/choosing-a-driver-model
- Microsoft's storage-filter guidance and archived sample are WDM: dispatch routines for every major function the underlying driver
  supports, `IoSkipCurrentIrpStackLocation` pass-through, `IoCopyCurrentIrpStackLocationToNext` plus a completion routine where
  needed. The only storage filter sample in the archived sample list is `diskperf`.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/storage/storage-filter-driver-s-dispatch-routines

**Gap:** no page says KMDF is unsuitable for storage filters, and none describes how framework code behaves in the paging or
dump path.

Decision (proposed): **WDM** for the data path. The paging-path rules in section 7 are easy to satisfy in a small WDM driver and hard to
prove for framework code. A single WDM driver also keeps the Driver Verifier and HLK story simple. Language: C, kernel-compatible
subset, the same code as the reference engine.

## 5. Loading, ordering and installation

### 5.1 Boot-start

- A driver required to start the machine uses start type `SERVICE_BOOT_START` (0x0); boot-start drivers load before the kernel gets
  control. `LoadOrderGroup` may order boot-start drivers; "The operating system ignores INF Dependencies entries for boot-start drivers".
  Filters in a filter group "cannot predict their load ordering". If a device's drivers are not all boot-start, the PnP manager creates
  the devnode but "does not start the device yet".
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/specifying-driver-load-order ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/inf-addservice-directive
- Consequence (Inference): to filter the system volume the driver must be boot-start and registered in the Volume class
  `UpperFilters`. A non-boot-start class filter would leave the boot volume unfiltered or unstarted.
- UWF itself documents the equivalent gap: "during device startup, NTFS file system journal files can write to a protected volume
  before UWF has started protecting the volume".
  https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/
  A boot-start volume filter should close that gap because it is in the stack before the file system mounts. Verify in the lab.
- The driver must not depend on user-mode services at start. Configuration comes from the `Parameters` key of its service under the
  SYSTEM hive, available at boot-driver initialisation (the ELAM page states that the System hive "is loaded by Winload and is
  available at the time of boot driver initialization"; another Microsoft page words this differently, so confirm in the lab).
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/elam-driver-requirements
- Error control: use `SERVICE_ERROR_NORMAL` (1). `SERVICE_ERROR_CRITICAL` (3) falls back to LastKnownGood and then bug-checks, which
  is the wrong failure mode for a protective filter. A driver that cannot initialise must **fail open and say so** (the volume stays
  unprotected, `effective_state` becomes `error` or `unprotected`) rather than block boot.

### 5.2 Registration and installation route

- Device-specific filter: `AddReg` in `DDInstall.HW` (`HKR,,"UpperFilters",0x00010000,"Name"`) or, since Windows 10 1903, `AddFilter`.
- Class-wide filter: Microsoft documents an installer application that installs the service and then writes `UpperFilters` on the
  class key (`SetupInstallServicesFromInfSection`, `SetupInstallFromInfSection` with a class key handle). The append flag is
  `0x00010008` (`FLG_ADDREG_APPEND` plus `FLG_ADDREG_TYPE_MULTI_SZ`); the string is not appended twice.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/installing-a-filter-driver ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/inf-addreg-directive
- Universal and "InfVerif /h" rules restrict a driver INF to `HKR` registry roots and, from Windows 11 25H2, remove the
  `HKLM\SYSTEM\CurrentControlSet` exception; `ClassInstall32`, coinstallers and `DelReg`/`DelService` are not allowed in a universal INF.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/using-a-universal-inf-file ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/devtest/infverif_h
- **Gap:** no fetched page shows a package that passes `InfVerif /h` and registers a class-wide filter on an existing class such as
  Volume. Two candidate routes remain, both to be proven in the lab: (a) the documented installer-application route (Dashboard
  acceptance unverified), (b) an extension INF that adds the filter with `AddFilter` to devices matched by hardware ID (documented
  for devices; not verified for volume devnodes).
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/using-an-extension-inf-file
- Always append, never overwrite: an overwrite "could wipe out a filter added by a different INF". Install the service and files before
  registering the filter, and remove the filter entry before removing the service on uninstall.
- Install with `pnputil /add-driver <inf> /install`; `pnputil` does not force a driver onto a device unless it is the highest-ranked.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/devtest/pnputil-command-syntax

### 5.3 Safe Mode

- `HKLM\SYSTEM\CurrentControlSet\Control\SafeBoot\Minimal` (and `...\Network`) lists the drivers and services loaded in Safe Mode.
  By that page's wording a driver not listed does not load.
  https://learn.microsoft.com/en-us/previous-versions/windows/desktop/bcd/bcdlibrary-safeboot
- A filter that starts at boot and runs in Safe Mode must not attach in `AddDevice` when `InitSafeBootMode` is non-zero, and must return
  success; it must never fail `DriverEntry`.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/determining-whether-the-operating-system-is-running-in-safe-mode
- **Gap:** no page says outright that an unlisted driver is skipped, or how to add a service to those keys.
- Consequence (Inference): unless the driver is listed, Safe Mode is an **unprotected** path: writes made in Safe Mode go straight to
  the baseline. That is the right behaviour for recovery (an administrator can boot Safe Mode and remove the filter) and a policy
  decision for protection. The proposal is **not** to list the driver in the SafeBoot keys and to document Safe Mode as unprotected
  (`KNOWN_LIMITATIONS.md`). Any software that adds the driver to those keys makes the system volume protected in Safe Mode, which
  complicates recovery. Decide before implementation (OQ-D2).

## 6. IRP handling

Reference points: https://learn.microsoft.com/en-us/windows-hardware/drivers/storage/storage-filter-driver-s-dispatch-routines
and the pass-down and completion pages for `IoSkipCurrentIrpStackLocation`, `IoCopyCurrentIrpStackLocationToNext`,
`IoMarkIrpPending`.

| IRP or request | Proposed behaviour | Why |
|---|---|---|
| `IRP_MJ_READ` | For each block of the request: redirected block, read from the overlay; otherwise read from the lower device. A request spanning both is split. Uses the lock-striped map of the reference engine. | Reads return overlay data for redirected blocks and baseline data otherwise. |
| `IRP_MJ_WRITE` | Never forwarded. Look up or allocate overlay slots, write to the overlay. A write that does not cover a whole block reads the current view of that block, merges, and writes the block (read-modify-write). Overlay full returns an error. | There is no write path to the baseline. |
| `IRP_MJ_FLUSH_BUFFERS` | Flush the overlay medium (disk overlay) and complete. Not forwarded while no passthrough range exists. | Nothing the filter wrote reached the baseline device, so there is nothing to flush there. |
| `IRP_MJ_DEVICE_CONTROL`: `IOCTL_STORAGE_MANAGE_DATA_SET_ATTRIBUTES` | Intercept. Trim is applied to the overlay only (drop overlay slots, or no-op by flag), then complete with success. Destructive actions such as offload write (`DeviceDsmAction_OffloadWrite`) are failed so the system falls back to ordinary writes. Never forwarded. | A TRIM that reached the device would destroy baseline blocks that the restore must bring back. Microsoft: for a non-destructive action a driver can forward; "If DeviceDsmActionFlag_NonDestructive is not set, the driver should instead return with an error". Trim is not labelled non-destructive. |
| `IRP_MJ_DEVICE_CONTROL`: size and geometry queries (`IOCTL_DISK_GET_LENGTH_INFO`, `IOCTL_DISK_GET_PARTITION_INFO_EX`, `IOCTL_DISK_GET_DRIVE_GEOMETRY_EX`, `IOCTL_VOLUME_GET_VOLUME_DISK_EXTENTS`, `IOCTL_STORAGE_QUERY_PROPERTY`) | Forward unchanged | The overlay does not change the volume's size or placement. |
| `IRP_MJ_DEVICE_CONTROL`: `IOCTL_VOLSNAP_FLUSH_AND_HOLD_WRITES` and its release | Forward unchanged | A filter between the file system and volsnap must pass it down. |
| `IRP_MJ_DEVICE_CONTROL`: `IOCTL_STORAGE_MANAGE_BYPASS_IO` and BypassIO queries | Veto, and do not declare BypassIO support | On Windows 11 a fully bypassed read path "skips all volume stack filters" (client, NVMe, NTFS, non-cached file reads). Unvetoed, it could return baseline data for redirected blocks. Check with `fsutil bypassio state /v`. |
| Destructive disk IOCTLs that may reach the volume stack (`IOCTL_DISK_SET_DRIVE_LAYOUT_EX`, `CREATE_DISK`, `DELETE_DRIVE_LAYOUT`, `GROW_PARTITION`, `FORMAT_TRACKS`, `COPY_DATA`, `REASSIGN_BLOCKS`) | Deny for a protected volume (return an error) | They would modify the baseline outside the overlay. Which of them actually reach a volume filter is a **Gap**; lab-verify. |
| Unknown device-control codes | Forward | Default for filters. |
| `IRP_MJ_INTERNAL_DEVICE_CONTROL`, `IRP_MJ_SCSI` | Forward unchanged | A volume filter does not originate or interpret SRBs. (A disk-level filter would, including the Windows 8 SRB-format check.) |
| `IRP_MJ_PNP` | Forward with the standard patterns. `START_DEVICE`: initialise after the lower stack succeeds. `QUERY_REMOVE` and `QUERY_STOP`: fail while a protected volume holds redirected data. `SURPRISE_REMOVAL` and `REMOVE_DEVICE`: block new I/O, fail outstanding I/O, detach and free. `DEVICE_USAGE_NOTIFICATION`: see below. | Removing the volume device mid-session would destroy the overlay while the file system still caches the redirected view. |
| `IRP_MN_DEVICE_USAGE_NOTIFICATION` | Handle for paging, hibernation and dump-file types as Microsoft specifies: keep a paging count and an event in the device extension, set `DO_POWER_PAGABLE` before forwarding when removing the last paging file, clear it only if lower drivers succeed. | "Filter drivers must handle this IRP if the function driver they are filtering handles the IRP." |
| `IRP_MJ_POWER` | Forward with `PoStartNextPowerIrp` and `PoCallDriver`. A filter must not fail a device set-power IRP. On system S4 or S5 transitions flush the overlay medium. | Documented power rules for filters. |
| `IRP_MJ_CREATE`, `CLOSE`, `CLEANUP` on the control device | Implemented; every other device object passes them down | Only the control device object has handles. |
| `IRP_MJ_SHUTDOWN` | Flush overlay medium, forward | Same as power. |

Further rules:

- The control interface is one device object created with `IoCreateDeviceSecure`, `FILE_DEVICE_SECURE_OPEN`, a custom class GUID, and
  the security descriptor `D:P(A;;GA;;;SY)(A;;GA;;;BA)` (SYSTEM and Administrators). IOCTLs use `METHOD_BUFFERED`, an explicit
  required access, validated buffer lengths, and zeroed output. **No IOCTL reads or writes raw baseline blocks or arbitrary kernel memory.**
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ddi/wdmsec/nf-wdmsec-wdmlibiocreatedevicesecure ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/sddl-for-device-objects ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/security-issues-for-i-o-control-codes
- Volume identification (design item): match the configured volume to the device by disk identity plus partition offset and length
  (from the volume's disk extents) rather than by drive letter, which is assigned later by the mount manager. Volumes that span
  several disks (several extents) are rejected as unsupported. **Gap:** no Microsoft page lists the identity queries a volume filter
  should make at `AddDevice`.

## 7. Memory, IRQL, paging I/O and synchronisation

Documented constraints:

- Dispatch routines of drivers in the paging path can be called at `APC_LEVEL` in an arbitrary thread context and "can neither be
  pageable nor be part of a driver's pageable-image section; they must not access any pageable memory". Power dispatch routines in the
  hibernation or paging path can run at `DISPATCH_LEVEL`. Completion routines run "at an IRQL that is less than or equal to
  DISPATCH_LEVEL" in an arbitrary context.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/dispatch-routines-and-irqls ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/managing-hardware-priorities
- Code at `DISPATCH_LEVEL` or holding a spin lock must be resident; a page fault there is a bug check. A wait with a non-zero timeout
  at or above `DISPATCH_LEVEL` is a fatal error.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/making-drivers-pageable
- Pool: `ExAllocatePool2` with `POOL_FLAG_NON_PAGED` (non-paged, no-execute) is required at `DISPATCH_LEVEL`; `ExAllocatePoolWithTag` is
  deprecated since Windows 10 2004. Since Windows 8 drivers should use no-execute non-paged pool. Non-paged memory is scarce.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ddi/wdm/nf-wdm-exallocatepool2
- Spin locks and the data they protect must be non-paged, and no routine should hold one longer than 25 microseconds. Lookaside list
  entries used at `DISPATCH_LEVEL` must be non-paged. Buffers: map MDLs with `MmGetSystemAddressForMdlSafe` and no-execute; use
  `HighPagePriority` in the paging path.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/kernel/using-lookaside-lists ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ddi/wdm/nf-wdm-mmgetsystemaddressformdlsafe
- Data-set-management completion: completion of `IOCTL_STORAGE_MANAGE_DATA_SET_ATTRIBUTES` "must be at IRQL < DISPATCH_LEVEL".
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ddi/ntddstor/ni-ntddstor-ioctl_storage_manage_data_set_attributes

**Gap:** no page explicitly requires paging-path drivers to preallocate memory, guarantees a lookaside reserve, or explains the
recursive-paging deadlock. The rules below are therefore Inference, chosen to be conservative.

Design rules:

1. Everything the read, write and flush paths touch is non-paged no-execute memory reserved at start-up: the block map, slot bitmap,
   request contexts (a pool of preallocated contexts), locks and buffers. No allocation in the data path that can fail in a way the
   request cannot survive; a failure completes that request with `STATUS_INSUFFICIENT_RESOURCES`.
2. No registry access, file I/O or user-mode callback from the data path. No waits at elevated IRQL.
3. The reference block map is a lazily allocated radix tree: nodes are published with compare-and-swap and never freed before
   destruction; entries are protected by per-block stripe locks (up to 64 stripes). Per `STORAGE_ENGINE_DESIGN.md` section 11, dense
   overlay use costs about 4.25 bytes per redirected block (about 1.1 MiB of non-paged memory per GiB of overlay at 4 KiB blocks, 0.1%),
   and the scattered worst case about 8% (about 320 MiB for 4 GiB of fully scattered 4 KiB blocks). A 2 TiB volume with 4 KiB blocks needs
   three pointer levels. These figures are design numbers from the C reference in user mode, not driver measurements. In the reference,
   reads, discards, flush and telemetry never allocate; only the write path allocates (map nodes, read-modify-write scratch, slot-bitmap
   pages, RAM chunks), and it obtains everything a chunk needs before changing anything, so an `INSUFFICIENT_RESOURCES` failure leaves state
   untouched and the request can be retried.
4. **The overlay's own I/O must not re-enter the filter.** A disk overlay that is a file on the protected volume would be written
   through the stack below the file system, i.e. into this filter. The first release therefore allows only (a) a RAM overlay or
   (b) a disk overlay on a medium that is not a protected volume (a raw partition or a separate volume). A file overlay on the protected
   volume is rejected because extents can move and the I/O recurses. (Inference; Microsoft's VSS provider guidance makes the same point
   about non-paging file I/O from a provider: it "has a very high probability of deadlocking".)
   https://learn.microsoft.com/en-us/windows/win32/vss/shadow-copy-creation-for-providers
5. Overlay-backed I/O completes at `DISPATCH_LEVEL` or below. Anything that needs `PASSIVE_LEVEL` (a disk overlay write that must wait)
   goes to a work item from a preallocated pool. The pagefile must not be placed on a protected volume (section 8).

## 8. Overlay placement, exhaustion, crash dump, hibernation and consistency

### 8.1 Overlay and state placement

| Item | Where | Reason |
|---|---|---|
| Overlay data | RAM (nonpaged, lazily allocated chunks) or a disk medium that is not a protected volume | See rule 4. The disk header carries volume id, session generation and boot id, and an overlay is never reused by another session: creating the backend always discards what the medium held. |
| Block map | RAM only | An overlay file cannot be merged into or reused by a later session, which preserves "restore at every restart". |
| Control block | Two 4096-byte slots, CRC32C, highest valid sequence wins, update the inactive slot then commit, fail-safe default FROZEN | The mode for the next boot must survive restarts. The reference states the medium **must lie outside every block range an engine protects**, because control-block writes are the only thing that legitimately reach the physical device. |
| `events`, `logs`, `secrets` of the engine | Open (OQ-D1) | Block-level protection cannot exclude a registry key or a path. |

OQ-D1 options for the control block and engine state, none implemented:

| Option | Idea | Concern |
|---|---|---|
| A. Dedicated unprotected partition | Small raw or NTFS partition created at provisioning | Needs a partition layout change; clean otherwise. Preferred. |
| B. Passthrough extents of a pre-allocated file | The engine pins a fully written file and tells the driver its extents are never redirected | NTFS metadata for the file (valid data length, timestamps) lives in the MFT, which is redirected and reverts at restart; fragile. Not for the first release. |
| C. UEFI NVRAM variable for the 64-byte control record only | Read in the driver with the documented firmware-variable API | UEFI only; write endurance; not enough room for secrets or logs. Not verified in the lab. |
| D. Registry or a file on the protected volume | Rejected: the SYSTEM hive is on the protected volume and the write would be redirected and lost. | UWF avoids this only because it excludes its own registry entries. |
| E. A reserved raw sector range outside every partition | The storage-engine author's "natural choice" for the control block (`STORAGE_ENGINE_DESIGN.md` section 18, item 2): reachable early at boot, written only by the driver | Needs unallocated space; partitioning tools can overwrite it unless it is excluded from their view; it must be documented and visible, never hidden from the operating system. Holds only the control block and, at most, a small overlay area, not logs or secrets. |

Recommendation: A for the whole engine state, or E for the control block combined with A for the rest; C as an optional fallback for the
control record on UEFI. Decision needed before code. Whatever is chosen also fixes where a disk overlay lives: the engine's own list of open
questions makes the same point (a file on the protected volume would loop, so the overlay needs a raw reserved extent or a separate volume).

### 8.2 Exhaustion

The reference engine has four levels: normal, warning (default 75% of the limit), critical (default 90%) and exhausted. At
exhaustion every write fails with an overlay-full status, reads and discards keep working, and **the baseline is never written**.
Level changes are delivered one step at a time.

Policy proposed for the driver:

- Map overlay-full to a "disk full" style NT status so applications see an ordinary full-disk error.
- At `critical` raise an event; the engine can notify users and schedule a restart. At `exhausted` the engine requests a restart.
- Comparison: UWF fails writes with a "not enough space" error, the machine "may become unresponsive and sluggish", a normal shutdown can take
  "up to an hour or longer", and Windows 10 19H1 and later restarts automatically when the maximum overlay size is exceeded.
  https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwfoverlay
- Risk to mitigate: a failed page-out write can destabilise the system. Keep the pagefile off protected volumes and size RAM overlays with
  the paging budget in mind.

### 8.3 Crash dump, hibernation and Fast Startup

Documented:

- When the system crashes, "dump data is written to the disk using these special sets of drivers instead of the typical storage
  stack", "without using file system or volume manager drivers". Dump filter drivers are registered under
  `HKLM\SYSTEM\CurrentControlSet\Control\CrashControl` in the `DumpFilters` value; `dumpfve.sys` is the BitLocker dump filter.
  A dump filter's `DUMP_WRITE` callback must not modify `DiskByteOffset` and must not change the size of the data.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/storage/problem-description ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/storage/crash-dump-filter-drivers ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/storage/filter-installation ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/ddi/ntdddump/nc-ntdddump-dump_write
- Hibernation uses the same driver set. A dump filter that fails to load breaks hibernation and Fast Startup (event 45 with status
  C004002D `IO_DUMP_DRIVER_LOAD_FAILURE`; remedy: make `dumpfve.sys` the only value).
  https://learn.microsoft.com/en-us/troubleshoot/windows-client/setup-upgrade-and-drivers/fast-startup-causes-system-hibernation-shutdown-fail
- Fast Startup: "During Fast Startup, the kernel session is not closed, but it is hibernated", so a shutdown does not clear a RAM
  overlay. Restart is unaffected. UWF states it does not support Fast Startup.
  https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/ ,
  https://learn.microsoft.com/en-us/windows-hardware/test/weg/delivering-a-great-startup-and-shutdown-experience
- Disable with `HiberbootEnabled = 0` under `HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power`; `powercfg /hibernate off`
  disables hibernation. (No Microsoft page found that says the latter also disables Fast Startup.)
  https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/hibernate-once-resume-many-horm ,
  https://learn.microsoft.com/en-us/windows-hardware/design/device-experiences/powercfg-command-line-options

Consequences (Inference):

- A crash dump or hibernation file write bypasses the filter and lands on the baseline disk at the file's physical offsets. A dump
  filter can observe or transform but cannot redirect to the overlay, because the offset may not change. If the pagefile or dump file
  was grown in-session into blocks the baseline uses for other files, the dump would overwrite baseline data. **Policy: keep pagefile
  and dump file on an unprotected volume, or disable crash dumps on protected systems** (`CrashDumpEnabled = 0`). Add a dump filter only
  if lab results prove it necessary; it must be minimal, non-pageable and must sit alongside `dumpfve.sys`.
- Fast Startup and hibernation must be disabled on protected machines (contract: `disable_fast_startup`). Resume from S4 would
  otherwise restore a RAM overlay together with the session, defeating restore-on-restart; if hibernation is ever allowed, the
  overlay map must survive S4 resume and disk contents must not change in between.
- Power loss is the benign case: a RAM overlay disappears and the baseline is intact, because it was never written. The exceptions are
  control-block updates (two-slot atomic) and dump or hibernation writes.
- Crash consistency: a request is not atomic as a whole but every block is. After a failed write a block holds either its old or new
  content (reference engine contract). File-system journaling above the filter is unchanged.
- Mount-time writes (journal replay, `chkdsk`) go through the filter and are discarded at restart. An NTFS volume captured dirty
  replays its journal in every session, and `autochk` may run on each boot (record in `KNOWN_LIMITATIONS.md`).

## 9. Compatibility and signing

### 9.1 Secure Boot, HVCI, blocklist

- Test signing is not usable with Secure Boot on: enabling `TESTSIGNING` can fail with "The value is protected by Secure Boot policy".
  Attaching a kernel debugger disables load-time enforcement; "Kernel debugging isn't compatible with Secure Boot".
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/the-testsigning-boot-configuration-option ,
  https://learn.microsoft.com/en-us/windows-server/virtualization/hyper-v/plan/should-i-create-a-generation-1-or-2-virtual-machine-in-hyper-v
- HVCI (memory integrity) requirements for drivers: opt in to no-execute pool and use no-execute allocations, no sections that are both
  writable and executable, no direct modification of executable memory, section alignment of 0x1000 (`DRIVER_ALIGNMENT`), and no import
  address table in an executable section. The HLK "HyperVisor Code Integrity Readiness Test" must pass for Microsoft signing.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/driversecurity/implement-hvci-compatible-code ,
  https://learn.microsoft.com/en-us/windows-hardware/test/hlk/testref/driver-compatibility-with-device-guard
- Memory integrity is on by default on clean installs of Windows 11 on compatible hardware, and "if an incompatibility exists for a
  boot-critical driver, memory integrity protection will be silently turned off if it had been auto-enabled". A boot-critical filter that is not HVCI-clean therefore weakens
  the machine's security posture.
  https://learn.microsoft.com/en-us/windows/security/hardware-security/enable-virtualization-based-protection-of-code-integrity ,
  https://learn.microsoft.com/en-us/windows-hardware/design/device-experiences/oem-hvci-enablement
- Vulnerable-driver blocklist: enabled by default since the Windows 11 2022 update. It targets known-vulnerable drivers and
  "Behaviors that aren't malicious but circumvent the Windows Security Model". The Driver Security Checklist lists "Providing access
  to storage that bypasses Windows access control" among dangerous behaviours. Hence the rule that no IOCTL exposes raw baseline access.
  https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/design/microsoft-recommended-driver-block-rules ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/driversecurity/driver-security-checklist

### 9.2 Signing

- Since Windows 10 1607 "Windows will not load any new kernel-mode drivers which are not signed by the Dev Portal"; cross-signed drivers
  load only in listed exceptions (upgrade from earlier versions, Secure Boot off, certificates issued before 29 July 2015).
  A 64-bit boot-start driver needs an embedded signature.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/kernel-mode-code-signing-policy--windows-vista-and-later- ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/kernel-mode-code-signing-requirements--windows-vista-and-later-
- 2026 change (tool-summarised pages, re-check on the page): "Starting in April 2026, the Windows Driver Policy no longer trusts
  cross-signed certificate authorities (CAs) by default for kernel mode driver signing", and the standard path is the Hardware Dev
  Center. Scope stated: Windows 11 24H2/25H2/26H1 and Server 2025 from the April 2026 update; Windows 10 is not mentioned.
  https://support.microsoft.com/windows/the-windows-driver-policy-ecd2a78c-750c-415d-93f2-e37302ce0443 ,
  https://techcommunity.microsoft.com/blog/windows-itpro-blog/advancing-windows-driver-security-removing-trust-for-the-cross-signed-driver-pro/4504818
- **EV certificate:** "To submit binaries for attestation signing, your Hardware Dev Center dashboard account must have at least one EV
  certificate associated with it." The same applies to HLK submissions. Registration needs an Entra ID global administrator, company
  verification and acceptance of the program agreements. The CA list includes Certum, DigiCert, GlobalSign, IdenTrust, Sectigo and SSL.com.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-reqs ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/hardware-program-register
- **Attestation signing:** submit a CAB (driver, INF and PDB) signed with the EV certificate; Microsoft adds its signature. Documented
  limits: "For testing purposes only, you can submit your drivers for attestation signing, which doesn't require HLK testing";
  attestation-signed drivers "can't be published to Windows Update for retail audiences"; it works on Windows 10 and later desktop; "Windows
  Server 2016 and greater doesn't accept attested device and filter driver signing submissions"; the result "is not Windows Certified".
  https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-attestation ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/driver-signing-offerings
- **HLK / WHCP:** the Windows Hardware Lab Kit is the test framework; the controller and studio run on a dedicated machine, clients on test
  systems (Secure Boot enabled on a client "can cause the HLK Client installation to fail"). A "software device" target covers filter drivers.
  The submission package must be signed and uploaded to the Hardware Dev Center.
  https://learn.microsoft.com/en-us/windows-hardware/test/hlk/ ,
  https://learn.microsoft.com/en-us/windows-hardware/test/hlk/getstarted/step-5--select-target-to-test ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/hardware-submission-create
- **Gap:** no page says whether an attestation-signed, non-certified driver loads on a retail Windows 11 machine once the April 2026
  policy is enforcing. The enforcement text names only WHCP-signed and allow-listed cross-signed drivers.

Plan (Inference): production and any Server or Windows Update path needs **HLK/WHCP**. Attestation signing is for pilots and
internal test only. A private fleet can alternatively use App Control custom kernel signers (Secure Boot on, signed policy, Windows 11
24H2 with the April 2026 update, clean install).
https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/design/custom-kernel-signers

## 10. Recovery design

The full procedures are in `RECOVERY_GUIDE.md`. Design requirements here:

1. Removal must not depend on the driver running. Every route works with the service stopped or with Windows not booted.
2. Offline removal from WinRE: unlock BitLocker with the recovery key (`manage-bde -unlock <drive>: -recoverypassword ...`), load the offline
   SYSTEM hive (`reg load HKLM\OFFLINE <path>\config\SYSTEM`), remove the service name from the Volume class `UpperFilters` or set the
   service `Start` to 4 (disabled), unload the hive, restart. `DISM /Image:<path> /Remove-Driver` is the alternative for packages in the driver store;
   Microsoft warns that removing a boot-critical driver package can make an image unbootable.
   https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/windows-recovery-environment--windows-re--technical-reference ,
   https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/manage-bde-unlock ,
   https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/reg-load ,
   https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/add-and-remove-drivers-to-an-offline-windows-image
3. Microsoft's boot-failure guidance for stop code 0x7B is to inspect the lower and upper filter entries of non-Microsoft drivers
   under the class key and delete them.
   https://learn.microsoft.com/en-us/troubleshoot/windows-client/performance/windows-boot-issues-troubleshooting
4. **Gap:** whether the loading of an offline SYSTEM hive works exactly this way from WinRE for a BitLocker volume, and the exact Safe Mode
   interplay, are not documented as one procedure; they are lab test T-20.
5. The installer must record what it changed (previous `UpperFilters` value, service state) so uninstall restores it.

## 11. Test approach

| Tool | Use | Source |
|---|---|---|
| Driver Verifier (`verifier /standard /driver dmsfz.sys`, then more) | Special pool (1), force IRQL checking (2), pool tracking (4), I/O verification (5), deadlock detection (6), DMA checking (8), security checks (9), miscellaneous checks (12), DDI compliance (18), randomized and systematic low-resources simulation (3, 19), force pending I/O (10), IRP logging (11), invariant MDL (14, 15), kernel synchronisation delay fuzzing (24), code-integrity checks (26). Only on test machines. | https://learn.microsoft.com/en-us/windows-hardware/drivers/devtest/driver-verifier-options |
| WinDbg, `!devstack`, `!analyze` | Verify stack order on each build; analyse bug checks. KDNET is the recommended transport; Generation 2 VMs need Secure Boot off for debugging. | https://learn.microsoft.com/en-us/windows-hardware/drivers/debugger/setting-up-network-debugging-of-a-virtual-machine-host , https://learn.microsoft.com/en-us/windows-hardware/drivers/debugger/attaching-to-a-virtual-machine--kernel-mode- |
| CodeQL for drivers | Required by the Windows Hardware Compatibility Program for the Static Tools Logo test; Must-Fix suite must be clean. Static Driver Verifier "is no longer supported" in the 24H2 WDK. | https://learn.microsoft.com/en-us/windows-hardware/drivers/devtest/static-tools-and-codeql , https://learn.microsoft.com/en-us/windows-hardware/drivers/devtest/static-driver-verifier |
| HLK | Software-device target, matching playlist version; includes the HVCI readiness test. | see section 9 |
| `fsutil bypassio state /v` | Confirms BypassIO is disabled with the filter attached. | https://learn.microsoft.com/en-us/windows-hardware/drivers/ifs/bypassio |
| Hyper-V | Generation 2 VMs. Standard checkpoints capture memory state; production checkpoints use VSS inside the guest, which puts `volsnap` in play and must be tested with the filter. One VM with Secure Boot off, test signing and KDNET for development; one with Secure Boot on and a pre-production or WHCP-signed build for HVCI validation. | https://learn.microsoft.com/en-us/windows-server/virtualization/hyper-v/checkpoints |

The full strategy and prerequisites for every acceptance test are in `TEST_PLAN.md`.

## 12. Forbidden techniques

These are excluded by the product rules and by Microsoft's platform rules. None may appear in the driver, installer or engine.

1. **Hooking or patching** kernel structures or other drivers: system service tables, the IDT, the GDT, dispatch tables of other
   drivers, IRP allocator or completion hooks, loaded-module lists. Kernel Patch Protection treats these as critical structure
   corruption (bug check 0x109 with types for the IDT, GDT, system service functions, IRP dispatchers, driver call dispatchers, driver
   objects, import tables and the module list). The driver uses documented attachment and documented DDIs only.
   https://learn.microsoft.com/en-us/windows-hardware/drivers/debugger/bug-check-0x109---critical-structure-corruption ,
   https://learn.microsoft.com/en-us/previous-versions/windows/it-pro/windows-server-2003/cc759759(v=ws.10) (archived)
2. **Weakening code integrity:** disabling driver signature enforcement, `nointegritychecks`, shipping test-signed builds, using a
   vulnerable driver to load code, adding itself to trust stores. Test signing is for development VMs only; the Driver Security Checklist
   says test code must not be production-signed.
3. **Hiding:** unlinking from the module list, hiding processes, services, files, devices or volumes, anti-debugging, VM detection,
   registering as an anti-malware early-launch driver to avoid scrutiny, evading security products. The product is not a rootkit.
4. **Undocumented kernel structures or APIs** for the core function.
5. **Raw access:** any IOCTL that exposes baseline blocks or kernel memory to user mode; `METHOD_NEITHER`; an unnamed access control list.
6. **Writing the baseline** from the filter, including as a "fallback" when the overlay is full. The base interface has no write callback.
7. **Persisting an overlay across sessions** or merging an old overlay into a new session.
8. **Network access, phone-home or telemetry** from kernel mode. The driver does not talk to servers.
9. **Self-defence that blocks removal:** no object-callback protection that stops an administrator stopping the service, no registry
   callbacks that undo removal of the filter, no tamper loops. Tamper resistance is the engine's authorisation, not the driver fighting
   administrators.
10. **Paged allocation, waits or file and registry I/O** in the data path (section 7).
11. **Disabling Windows security features** (HVCI, Defender, Secure Boot) to work.

## 13. Risk register

Likelihood and impact are reviewer judgements for planning (L = low, M = medium, H = high); they are not measurements.

| ID | Risk | L | I | Mitigation | Verified by |
|---|---|---|---|---|---|
| R-01 | Faulty boot-start class filter causes boot failure (0x7B) | M | H | `ERROR_NORMAL`; fail open and report; attach only to configured volumes; WinRE removal procedure written first; never test on the dev host; staged pilot | T-20, lab |
| R-02 | Baseline modified through a path the filter does not see (BypassIO, TRIM or offload, crash dump, hibernation, early boot, raw disk writes, pass-through) | M | H | Veto BypassIO; intercept DSM; pagefile and dump off protected volumes; Fast Startup and hibernation off; closing the UWF-documented early-boot gap; raw writes accepted as an administrator-level bypass (OQ-D9) | T-01 to T-05, T-12 |
| R-03 | Overlay exhaustion breaks applications or destabilises paging; failed paging or metadata writes can bug-check (`KERNEL_DATA_INPAGE_ERROR`, `NTFS_FILE_SYSTEM`, per `STORAGE_ENGINE_DESIGN.md` section 18) | M | H | Thresholds and events; restart before exhaustion; pagefile off protected volume; size guidance; measure NTFS behaviour in the lab | T-11 |
| R-04 | Non-paged pool exhaustion from map and RAM overlay | M | M | Design numbers per block; cap overlay; report `map_memory_bytes`; Verifier low-resources | benchmarks, T-11 |
| R-05 | Deadlock or recursion: overlay I/O re-entering the filter, paging-path allocation | M | H | No file overlay on protected volume; preallocated contexts; Verifier deadlock detection | Verifier |
| R-06 | BitLocker interaction: recovery prompts, conversion in progress | M | H | Place above `fvevol`; do not touch boot components; suspend and resume in runbooks; refuse to enable while conversion is running | T-18 |
| R-07 | HVCI or Secure Boot blocks the driver, or HVCI is auto-disabled by a non-compliant boot driver | M | H | HVCI-clean build; test with memory integrity on; HLK HVCI test | T-17 |
| R-08 | No EV certificate, no Dashboard registration, April 2026 policy | H | H | Plan for HLK/WHCP; attestation for pilots only; track Microsoft policy pages | prerequisites in `driver/README.md` |
| R-09 | Fast Startup or hibernate resume restores a session with a stale overlay | M | M | Disable; report `fast_startup_enabled` and `hibernation_enabled`; refuse `protected` if enabled (policy) | T-01 variants |
| R-10 | Volume device removed or re-added mid-session loses the overlay | L | H | Fail query-remove and query-stop; keep the overlay owner in driver globals | lab |
| R-11 | Control-block corruption: fail-safe FROZEN discards changes the administrator wanted | L | M | Two slots with CRC; document; event on fallback | engine tests |
| R-12 | Third-party volume filters (encryption, backup, EDR) and ordering conflicts | M | M | Document supported stacks; `!devstack` check in diagnostics; per-build compatibility matrix | lab |
| R-13 | Windows feature update removes or disables the driver or blocks the upgrade | M | M | Compatibility check before upgrade; maintenance procedure; announced limitation | lab |
| R-14 | The IOCTL channel becomes an attack surface or a blocklist candidate | L | H | SDDL to SYSTEM and Administrators, `METHOD_BUFFERED`, no raw access, security checklist | review, HLK security tests |
| R-15 | Misleading "protected" report | L | H | Report only from driver read-back; probe failure is unknown or error | unit and VM tests |
| R-16 | Kernel crypto for a disk overlay is slow or unsafe at elevated IRQL | M | M | Phase 5: RAM overlay only. Phase 6: CNG in its dispatch-level (resident) mode, preallocated buffers, section 16.4 | design review, Verifier, lab |
| R-17 | Test environment gap: no WDK, signing or VMs | H | H | This document, the C reference tests, `KNOWN_LIMITATIONS.md` | n/a |

## 14. Open questions (decide before code)

| ID | Question |
|---|---|
| OQ-D1 | Where do the control block and the engine's `events`, `logs`, `secrets` live for the native provider (section 8.1)? |
| OQ-D2 | Register the driver in the SafeBoot keys, or document Safe Mode as unprotected (section 5.3)? |
| OQ-D3 | Installation route for a class-wide filter that passes `InfVerif /h` and Dashboard review (section 5.2). |
| OQ-D4 | Ephemeral-key encryption of a disk overlay, and where the cryptography runs. |
| OQ-D5 | One overlay per volume with a size each, or a shared budget? The contract's overlay settings are not per volume. |
| OQ-D6 | Does a dump filter earn its complexity, or is "pagefile and dump off protected volumes" enough? |
| OQ-D7 | Behaviour for `audit_only` in the native provider. |
| OQ-D8 | Report TRIM support so NTFS keeps issuing discards (overlay space is then reclaimed) or report none (the overlay only grows)? Both are safe for the engine (`STORAGE_ENGINE_DESIGN.md` section 18, item 7). |
| OQ-D9 | Complete inventory of write-capable paths: TRIM, WRITE SAME, ODX offload, SCSI and ATA pass-through, raw disk handles, secure erase, layout-changing disk IOCTLs. Each is intercepted, denied, or recorded as an accepted bypass. |

## 14a. Decisions for Phases 4 and 5 (2026-11-30)

Taken so that the Phase 4 prototype could be written. Each is revisited when lab evidence contradicts it.

| ID | Decision | Reason |
|---|---|---|
| OQ-D1 | Option A: a small dedicated unprotected partition, created at provisioning, holds the control block and the engine's `events`, `logs` and `secrets` for the native provider. Option E (raw sectors outside every partition) is not used in the first release. Phase 4 has no state, so nothing is implemented yet | A is the only option that is visible to the operating system and its tools, survives partitioning tools, and holds all of the engine state; E holds only the control block and can be overwritten by partitioning tools |
| OQ-D2 | The driver is **not** registered in the SafeBoot keys, and it never attaches when `InitSafeBootMode` is non-zero (implemented in `DmsfzAddDevice`). Safe Mode is documented as unprotected | Safe Mode stays a recovery route where an administrator can remove the filter; the trade-off goes into `KNOWN_LIMITATIONS.md` when protection exists |
| OQ-D3 | Phase 4: a device-specific `UpperFilters` entry on one secondary test volume, written by a VM-only test script through the configuration manager, with a primitive driver package that only installs the service. Phase 5 and later: the class-wide route is chosen in the lab between the documented installer-application route and an extension INF with `AddFilter`, by `InfVerif /h` and Dashboard acceptance | A per-device entry cannot touch any other volume, needs no boot-start and no class-key change, and is removable with Safe Mode or offline; it is a lab route only, never the product installer |
| OQ-D4 | No disk overlay in the first release of the native provider: RAM overlay only. Disk overlay and its ephemeral-key encryption are deferred together. **Superseded in Phase 6: see section 16** (disk overlay on the volume's own raw extents, per-boot AES-XTS key) | Avoids cryptography in the data path (R-16) and the recursion risk of rule 4 in section 7 |
| OQ-D5 | One overlay budget shared by all protected volumes, with per-volume usage reported | Matches the contract, whose overlay settings are not per volume, and UWF's single overlay |
| OQ-D6 | No dump filter. Policy: paging file and crash dump stay off protected volumes, or crash dumps are disabled; the engine is to report a critical error when a paging or dump file is on a protected volume (Phase 5) | A dump filter cannot redirect (the offset may not change) and adds a boot-critical component that can break hibernation |
| OQ-D7 | The native provider refuses `audit_only`, as the UWF provider does (`invalid_request`, "not supported in this build") | No engine-wide audit mode exists; reporting a mode that is not enforced is forbidden |
| OQ-D8 | **Decided in Phase 6 (2026-11-30): a TRIM on a frozen volume is dropped from the overlay and never forwarded.** The driver keeps reporting TRIM support (it does not veto the data-set-management IOCTL), the worker shrinks each range to whole sectors and calls the engine's discard, which drops the overlay copy of every block the range covers completely; those blocks then read as the baseline again. Every other destructive data-set action (offload write, copy offload, scrub) is refused with `STATUS_INVALID_DEVICE_REQUEST`; non-destructive actions are forwarded | NTFS trims clusters it frees; with "complete without effect" a frozen volume that deletes temporary files (updates, installers) keeps their overlay blocks until the restart and runs the overlay full sooner, which matters most for a RAM overlay on the system volume. Dropping an overlay block of a freed cluster is the same as what a real TRIM allows (the content is undefined afterwards: NTFS zero-fills beyond the valid data length and never reads a free cluster). The engine's discard needs no memory and no I/O (`STORAGE_ENGINE_DESIGN.md` section 18, item 7) and is covered by its tests. The worker, not the dispatch routine, does it, because the engine's locks need PASSIVE_LEVEL. Only overlay copies are dropped: pass-through extents and the baseline are untouched. Alternative if the lab shows a problem: `DMSFZ_ENGINE_FLAG_DISCARD_NOOP` (one line in `DmsfzCreateFrozen`) |
| OQ-D9 | **Decided in Phase 6: inventory below (section 16.5).** Every write-capable path on the volume stack is redirected, absorbed or refused; the only accepted bypasses are those that cannot be seen from a volume filter and are administrator-level or off by readiness rules | A complete list with the decision for each path, so that no path is "forgotten" |

## 15. What this review does not claim

- That any placement, ordering or IRP behaviour above has been observed. Nothing here ran on a Windows machine with a filter.
- That the C reference performs acceptably inside a kernel. It has user-mode tests only.
- That the signing route works for production without HLK. That depends on a Microsoft policy that was still changing in 2026.

## 16. Protocol 3 (Phase 6): system volume, disk overlay, pass-through extents, control block

The interface and the on-disk formats are in `PHASE6_DESIGN.md` (sections 2 to 4, 7, 8); this section records how the driver implements them
and the decisions taken. Code: `freeze/driver/src`. Nothing here has run yet (the VM lab is the next step, `driver/BUILD.md`).

### 16.1 Where each piece lives

| File | Content |
|---|---|
| `DmsFreezeFltLayout.c/.h` | Portable: the layout blob validation (magic, version, header size, count 1 to 1024, exact size, CRC32C, overlay type, size, flags, sector size equal to the volume's, extents sector aligned and non-empty with a known kind and zero reserved field, inside the volume, no overlap, exactly one control extent of at least 8 KiB, disk overlay needs an overlay extent) and the request splitting (`DmsfzLayoutNextSegment`). Tested in user mode by `driver/tests/test_layout.c` (run by `build.ps1`) |
| `DmsFreezeFltIo.c` | I/O to the device below the filter (`IoBuildSynchronousFsdRequest` to `LowerDevice`, never to the filter's own device) and the raw-extent medium: one logical byte range over the extents of one kind (the engine's `dmsfz_file_ops`) |
| `DmsFreezeFltCrypto.c` | The per-boot key and the encrypting overlay backend (16.4) |
| `DmsFreezeFltProtect.c` | Layout and control block at volume start, the frozen session, the worker, the data path, the status |
| `DmsFreezeFltPlatform.c` | The engine's platform shim; a preallocated pair of scratch images |

### 16.2 Volume start

`IRP_MN_START_DEVICE` (after the volume below started, before any file system mounts): read the instance id; read `Parameters\Layout\<id>` from
the SYSTEM hive (registry only: no file system, no user mode, so it works for a boot-start driver, and `DriverEntry` never fails); a volume
without a layout falls back to the protocol 2 `Parameters\Volumes` DWORD (RAM overlay, always frozen); a layout that fails validation leaves
the volume passing through with state `PROTECTION_FAILED`, `LastError = STATUS_INVALID_PARAMETER` and the flag `LAYOUT_INVALID`. With a valid
layout the driver builds the control medium (the one control extent), opens the engine's `dmsfz_ctl`, runs `dmsfz_ctl_boot` (reads both
slots, commits generation + 1, applies the transition: frozen stays frozen, thawed stays thawed, thawed for N counts down and becomes frozen at
0) and keeps the control block open for the whole session. **Neither slot valid** gives the engine's fail-safe FROZEN session (flag
`CONTROL_FAILSAFE`, `ControlStatus` 1, or 2 when a slot could not be read), and `dmsfz_ctl_boot` re-initialises the medium. A commit that fails
makes a thaw countdown degrade to a frozen session (the engine's rule). A volume that owns a control block, frozen or thawed, **refuses
`IRP_MN_QUERY_REMOVE_DEVICE` and `QUERY_STOP_DEVICE`** (`STATUS_DEVICE_BUSY`): restarting the volume's device would commit another
generation and decrement a countdown without a boot. Layout changes and countdowns therefore take effect at a restart of the machine.

### 16.2a Deferred decision (0.3.1; found in the first lab run)

`IRP_MN_START_DEVICE` reaches the volume stack while a volume can still be **offline**: volumes go online with `IOCTL_VOLUME_ONLINE`, sent later in the boot
(mount manager, partmgr). Raw reads of the control extent below the filter fail until then, so reading the control block at START (0.3.0) gave
`ControlStatus` read error and the fail-safe default on every boot, while a later device restart worked. The registry read at START is unaffected.

From 0.3.1 START only does what needs no volume I/O: instance id, layout (registry), geometry, validation, building the raw media (no I/O), and starting the
worker. The control-block read, the boot commit (generation + 1, countdown) and the disk-overlay open (which reads the previous header) run **on the worker,
once, when the volume answers**:
- **Hold.** While the decision is pending (`Pending`, reported as flag `DECISION_PENDING` 0x40) every read, write and flush is queued (`DmsfzProtectionHoldsIo`
  covers `Pending || Frozen`; `Pending` is read first and `Frozen` is always set before `Pending` is cleared). Nothing is served and nothing is written to the
  baseline before the state is known. The driver's own raw control and overlay I/O never goes through the queue.
- **Attempts.** The worker retries every second (timer) and for every held request. An attempt reads both slots; a slot that cannot be *read* (not the same as
  invalid) means "not ready": nothing is committed, the ctl object is closed, and held requests fail with `STATUS_DEVICE_NOT_READY` (the offline volume below would
  fail them as well). A volume that is simply not online sends no I/O, so the timer finds the moment it comes up. Only after 3 attempts triggered by real
  I/O does the driver accept the read errors and apply the engine's fail-safe FROZEN (`ControlStatus` 2, flag `CONTROL_FAILSAFE`), so a disk with a bad control
  sector cannot hold a volume pending forever.
- **Decision.** `dmsfz_ctl_boot` (commit), the session mode, and for a frozen session the overlay (RAM committed, or disk: header write, key, engine) happen in
  the worker; then `Frozen`/engine are published and `Pending` cleared, and the worker answers the held requests: frozen: engine; thawed (or overlay failed,
  fail open): forwarded down unchanged (`DmsfzProcessRequest`). Requests that arrive after the decision of a thawed volume are forwarded in the dispatch routine.
  Held requests are not reordered against new ones for a frozen volume (one FIFO); for a thawed volume ordering among outstanding I/O is not guaranteed by Windows anyway.
- **Once per boot.** The decision runs once; a volume that owns a control block refuses `QUERY_REMOVE`/`QUERY_STOP`, so `IOCTL_VOLUME_OFFLINE`/`ONLINE` cycles
  and device restarts cannot cause a second generation commit or countdown decrement. `SET_NEXT_STATE` while pending returns `STATUS_DEVICE_NOT_READY`.
- **Diagnostics.** The failure is visible in the status: flags `CONTROL_READ_A_FAILED` 0x80, `CONTROL_READ_B_FAILED` 0x100, `CONTROL_COMMIT_FAILED` 0x200 and `LastError` =
  the NTSTATUS of the failed raw transfer (also `DbgPrintEx` at error level). `ControlStatus` is `read error` while pending with a failed read.
- **The system volume.** C: is online when the boot-start filter starts it, so the first attempt (triggered by the first request, normally the file system mount
  reading the boot sector) succeeds at once: the decision needs only the device below (one or two raw reads, one write, a flush, and for a disk overlay the header
  write), no file system, no memory manager waits on this volume and no user mode, so holding the first requests cannot deadlock the boot: nothing that
  decision depends on is itself held (its I/O bypasses the queue, goes to the lower device, uses non-paged buffers and the worker's own thread). Paging reads
  that arrive before the decision wait in the queue behind it; the decision does not page. If the volume were not ready, held boot I/O would fail with
  `STATUS_DEVICE_NOT_READY` exactly as the unfiltered volume would.
### 16.4a Overlay cipher: root cause of the first disk-overlay failure (0.3.2)

In the first lab run with a disk overlay every write failed (`WritesFailed` grew, nothing was redirected, NTFS could not mount). Cause, reproduced in user mode with CNG:
`BCryptEncrypt`/`BCryptDecrypt` of `XTS-AES` answer `STATUS_INVALID_PARAMETER` unless **both** (a) the data unit size is set on the key
(`BCryptSetProperty(key, BCRYPT_MESSAGE_BLOCK_LENGTH, 512)`) and (b) the IV is the **8-byte** little-endian data unit number (not a 16-byte tweak block). 0.3.0/0.3.1 did neither.
From 0.3.2 the key gets the property, the tweak is 8 bytes, and the wrapper proves the cipher at overlay creation (encrypt and decrypt a test pattern, which fails the overlay
setup with the real NTSTATUS instead of failing every write later). If the dispatch-level provider mode failed, secondary volumes fall back to the ordinary provider (flag `CRYPTO_PASSIVE_MODE`);
the system volume never does. Per-step failure diagnostics (`DMSFZ_IO_DIAG`: first failing step and its NTSTATUS in `LastError`, one flag per step 0x400..0x10000) show the cause of
any later overlay failure directly. The chain (encrypting backend, raw-extent medium, the engine's disk backend and engine) is now tested in user mode against a fake sector-only device
(`driver\tests\test_overlay_io.c`, built from the driver's own sources through `tests\kshim.h`), including: baseline never written, never-written blocks read as baseline, ciphertext only on the medium,
stale-session header classification, exhaustion, failure attribution, 512- and 4096-byte sectors.
### 16.4b Dispatch-level cipher without CNG XTS (0.3.3)

In the kernel lab run of 0.3.2 the preferred mode (CNG `XTS-AES` with `BCRYPT_PROV_DISPATCH`) failed its self-test and the driver fell back to the ordinary provider
(`CRYPTO_PASSIVE_MODE`), which is refused for the system volume. 0.3.3 therefore tries, in order: mode 0 CNG XTS at dispatch level; **mode 1 our own XTS (IEEE 1619, `DmsFreezeFltXts.c`) over CNG
`AES` in ECB mode opened with `BCRYPT_PROV_DISPATCH`** (resident, allowed for the system volume, flag `CRYPTO_OWN_XTS`); mode 2/3 CNG XTS with the ordinary provider (secondary volumes only).
The own XTS is byte-identical to CNG's XTS-AES (random keys and data, 512-byte units, several units per call, high unit numbers) and to IEEE 1619 vectors 1 to 3; every mode runs the whole overlay chain in the
host test. **Why mode 0 fails in the kernel is not known yet**: the driver now records every failed trial as mode, failing call and NTSTATUS in `LastError` (while a fallback runs), in the debugger
(`DmsFreezeFlt: overlay cipher: ...`) and in `HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Diagnostics\<instance id>` (REG_SZ, written by the worker at PASSIVE_LEVEL). Call ids: 1 open provider, 2 object length,
3 allocate, 4 random, 5 generate key, 6 set block length, 7 encrypt, 8 decrypt, 9 round trip mismatch, 10 set chaining mode. If the AES-ECB dispatch provider fails too, the system volume's disk overlay still cannot start
(RAM overlay is unaffected) and the same diagnostics say where.
### 16.3 The data path of a frozen volume

Dispatch (non-paged, DISPATCH_LEVEL safe, allocation free): a read or write **entirely inside the pass-through ranges** (the extents
coalesced into sorted runs; binary search) is sent straight down, unchanged, in the caller's context (also paging I/O), and a write counts
`PassThroughWrites`. Everything else is queued to the volume's worker (a system thread, PASSIVE_LEVEL). The worker maps the request's MDL
once and walks it in segments (`DmsfzLayoutNextSegment` yields the longest run entirely inside or entirely outside the extents): an
outside segment goes to the engine (writes into the overlay, reads return the overlay view), an inside segment goes to the device below
with the corresponding part of the mapped buffer. A request that straddles one or more extent boundaries is therefore split into two or more
segments of one request, completed once; if a segment fails the request completes with that status and `Information` = the bytes that did
complete (the partial-completion contract of block devices). The worker counts the write as redirected when any segment went through the engine
and as a pass-through write when any went to the device. Flush: the engine flushes the overlay medium; when a layout exists the device below is
also flushed (the file system's pass-through writes must be durable too).

Writes of the *engine* to the base are impossible by construction (the base interface has only a read callback). The only volume bytes the
driver ever writes are the layout's extents: the control block, the overlay medium, and the pass-through writes of the file system.

### 16.4 Disk overlay and encryption (resolves OQ-D4; R-16)

The overlay medium is the layout's overlay extents in blob order, as one logical byte range, used through the engine's disk backend: it writes
a fresh 4 KiB header (volume id = hash of the instance id, geometry, **session generation from the control block**, a **random boot id** from
`BCryptGenRandom`) and discards whatever the file held; the slot map lives in RAM only, so **nothing of a previous session is ever served**
(the next session classifies the old header only for statistics). The capacity is the layout's MiB or what the medium holds after the header,
whichever is less, in whole 4 KiB blocks.

Every byte of overlay data is encrypted, always, whether or not the layout's encrypt flag is set (a disk overlay in clear is never created; the
flag is accepted and the status reports `OVERLAY_ENCRYPTED`): **AES-256-XTS (CNG `XTS-AES`)**, 512-bit key from the system RNG at overlay
creation, data unit 512 bytes numbered by the byte offset in the overlay medium, so any sector-aligned engine request works. The key exists only
in the key object CNG fills in a non-paged buffer, is never stored, and is wiped (`RtlSecureZeroMemory`) when the volume stops; after a restart
the old key is gone and the old blocks are unreadable. Equal plaintext at equal offsets in one session gives equal ciphertext (XTS has no
authentication or per-write nonce): that is accepted for a session-lifetime key on a medium nobody else can read without the key, and no
integrity is claimed. **Metadata:** the block map and slot map are RAM only (never on disk), so the only metadata on disk is the 4 KiB
header (volume id, sizes, generation, boot id, capacity): identification, no user data, no key material, deliberately in the clear so a later
session can classify and discard the file; the engine's `dmsfz_ctl` block is not encrypted either (mode and counters only).
Kernel rules: the provider is opened with `BCRYPT_PROV_DISPATCH` (resident, dispatch-level capable CNG code: the worker never faults on pageable
code) and `BCRYPT_BUFFERS_LOCKED_FLAG`; read decrypts in the caller's buffer, write encrypts in 64 KiB chunks through a preallocated buffer.
A crash dump of the machine would contain the key (non-paged memory): dumps are off the protected volume by the readiness rules and a dump is
written only after a crash, outside the filter. If CNG or the overlay cannot be set up the volume passes through and reports the failure
(fail open).

### 16.5 OQ-D9: the inventory of write-capable paths

| Path | Where it comes from | Decision |
|---|---|---|
| `IRP_MJ_WRITE` | file system, paging, raw volume handle | Redirected into the overlay; inside pass-through extents sent down |
| TRIM (`IOCTL_STORAGE_MANAGE_DATA_SET_ATTRIBUTES`, action trim) | NTFS free-space trim, `Optimize-Volume -ReTrim` | OQ-D8: dropped from the overlay, never forwarded |
| Offload write (ODX, `DeviceDsmAction_OffloadWrite`), copy offload, scrub, any other destructive data-set action | `FSCTL_OFFLOAD_WRITE`, copy engines | Refused (`STATUS_INVALID_DEVICE_REQUEST`): the caller falls back to ordinary reads and writes |
| WRITE SAME, UNMAP, secure erase | SRBs below the class driver; storage firmware/protocol commands | Not reachable from a volume filter; the user-reachable forms (below) are refused |
| `IOCTL_SCSI_PASS_THROUGH` (all four forms), `IOCTL_ATA_PASS_THROUGH(_DIRECT)`, `IOCTL_SCSI_MINIPORT`, `IOCTL_STORAGE_PROTOCOL_COMMAND`, `IOCTL_STORAGE_FIRMWARE_DOWNLOAD/ACTIVATE`, `IOCTL_STORAGE_REINITIALIZE_MEDIA` | administrator tools | Refused with `STATUS_ACCESS_DENIED` while frozen |
| `IOCTL_DISK_SET_DRIVE_LAYOUT(_EX)`, `CREATE_DISK`, `DELETE_DRIVE_LAYOUT`, `GROW_PARTITION`, `SET_PARTITION_INFO(_EX)`, `FORMAT_TRACKS(_EX)`, `REASSIGN_BLOCKS(_EX)`, `COPY_DATA` | partitioning tools | Refused with `STATUS_ACCESS_DENIED` while frozen (which of them reach a volume filter is still to be lab-verified) |
| `IOCTL_STORAGE_MANAGE_BYPASS_IO` (BypassIO) | NTFS on Windows 11 | Vetoed (`STATUS_NOT_SUPPORTED`) so every read reaches the filter; check with `fsutil bypassio state /v` |
| Raw writes to the *physical disk* (`\\.\PhysicalDriveN`) | administrator tools, other OS | **Accepted bypass**, administrator level: invisible to a volume filter. Windows refuses direct writes to sectors of a mounted volume (since Windows Vista), which covers the common case; offline modification is out of scope (`PHASE6_DESIGN.md` section 1) |
| Crash dump, hibernation, paging file | kernel | **Accepted bypass, closed by readiness rules**: no paging file, dump file or hibernation file on a frozen volume (the filter also refuses `IRP_MN_DEVICE_USAGE_NOTIFICATION` for them); the dump stack bypasses every filter |
| Writes by other drivers *below* the filter (volume manager metadata, BitLocker, storage drivers) | below the filter | Not seen: accepted; the filter sits above them |
| Writes during early boot before the filter attaches | boot loader, `autochk` before the boot-start filter | Boot-start closes this for the system volume (the filter attaches when the volume starts, before the file system mounts); the boot loader's own writes (BCD) are outside the system volume's protected content or accepted |
| The filter's own writes | control block commit, overlay medium | The only intentional baseline-area writes; confined to the layout's extents (`DmsfzMediumTransfer` bounds-checks every offset) |

### 16.6 System volume memory rules (`PHASE6_DESIGN.md` section 8)

A frozen volume's reads and writes are answered by the worker, so for the system volume the worker itself must never block on the volume it
serves (it would wait for a page-in that only it can satisfy). The rules and how they hold:
1. **No pageable code or data**: no `alloc_text(PAGE)`/`data_seg(PAGE)` anywhere; `build.ps1` fails if any object file of the driver or the
   engine has a `PAGE*` section. (The linked image has a PAGE section from `wdmsec.lib`, the static `IoCreateDeviceSecure` helper that runs only when
   the control device is created, on a PnP thread, never on the worker. Its code would at worst be read in through the worker.) The
   `INIT` section holds `DriverEntry` only.
2. **No allocation that can wait for the memory manager**: only `POOL_FLAG_NON_PAGED` allocations, which are served from non-paged pool and
   fail (never wait for paging I/O) when memory is exhausted; the request then fails with `STATUS_INSUFFICIENT_RESOURCES` and the engine leaves
   its state unchanged (its write path obtains everything a chunk needs before changing anything).
3. **Reserved at volume start for the system volume**: a RAM overlay is committed completely (`dmsfz_overlay_ram_preallocate`, new in the
   storage engine; failure means the volume stays unprotected and says so); the engine's two read-modify-write images come from a preallocated
   pair (`DMSFZ_SCRATCH_POOL`); the disk overlay's encryption buffer, the key object, the raw-I/O contexts and the layout are allocated
   once. The block map's nodes (256 bytes per 64 blocks, 4 KiB interior nodes) remain lazily allocated from non-paged pool by the engine: they
   are the one write-path allocation that is not reserved (about 4 bytes per redirected block when dense), and a failure fails the request.
   Not reserving them is a conscious limit: a map reserve would have to be sized for the worst case (about 8% of the overlay) up front.
4. **Paging I/O**: reads of the volume's own image and data sections (`IRP_PAGING_IO`, `IRP_SYNCHRONOUS_PAGING_IO`) are ordinary reads for the
   worker and take the same path; paging writes of other volumes' files are unaffected. The MDL of a paging request is mapped with
   `HighPagePriority`; if the mapping fails the request fails rather than waits. The worker never touches user-mode memory.
5. **No re-entry**: all raw I/O goes to the device below the filter. All completion of queued requests is on the worker.
6. **Crypto**: CNG in its dispatch-level mode (16.4).
7. **The dump stack bypasses every filter**: with no paging file and no dedicated dump file on C:, no crash dump is written there; if
   one existed it would land at its physical offsets.

### 16.7 Boot start and Safe Mode

The package keeps `StartType = 3` (demand) and the engine changes the service to `Start = 0` through the Service Control Manager when it
protects the system volume. Reasons: a boot-start default in the INF would make `pnputil /add-driver /install` load the filter at the next boot
on *every* machine that merely installs the package (the filter is inert without a layout, but an unconfigured boot-start driver is still a boot
dependency), and `InfVerif /h` passes either way. Consequence the engine must handle: re-installing or updating the package can reset the
start type, so the engine verifies `Start` at every run and corrects it while the volume is thawed. The driver reads its own `Start` value to
set the boot flag. A boot-start driver needs an embedded signature (`SIGNING.md`). `ErrorControl` stays NORMAL, `DriverEntry` always returns
success (without its configuration path no volume is protected and everything passes through), and `DmsfzAddDevice` still never attaches when
`InitSafeBootMode` is non-zero (OQ-D2): **Safe Mode stays unprotected and is the recovery route**; WinRE removal is in `RECOVERY_GUIDE.md`.