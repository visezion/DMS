# DMS Freeze - Phase 6 design: system volume, disk overlay, persistent spaces (driver protocol 3)

Written 2026-11-30 as the shared contract for the driver (`freeze/driver`), the engine (`freeze/src`) and the dashboard (`backend/`).
`DRIVER_DESIGN.md` remains the review of the storage stack; this file fixes the decisions and interfaces of the next protocol. A
change to any structure here is a protocol change: update all three sides and this file together.

## 1. Goals

1. Freeze the **system volume** (C:) with the native driver, as Deep Freeze does, not only secondary volumes.
2. A **disk overlay** (large sessions), encrypted with a key that exists only for the current boot.
3. **Persistent spaces** ("ThawSpace"): virtual disks whose content survives restores while the volume around them is frozen.
4. A next-boot mode that can be changed **while the system volume is frozen** (the registry of a frozen C: is reverted at restart, so it
   cannot hold that state).

Out of scope: a Microsoft release signature (owner action, see `driver/SIGNING.md`), Safe Mode protection (never, OQ-D2), protection
against offline modification (another OS, WinRE, removing the disk).

## 2. The persistent area: pass-through extents

A protected volume can carry a few **fixed-size, preallocated files** in `<volume>\DMSFreeze\` (hidden, system):

| File | Kind | Size | Purpose |
|---|---|---|---|
| `control.bin` | 1 control | 1 MiB | the A/B control block of `storage-engine/include/dmsfz_ctl.h` in its first 8 KiB |
| `overlay.bin` | 2 overlay | overlay budget | the disk overlay medium (only with overlay type `disk`) |
| `state.vhdx` | 3 state space | 256 MiB, fixed VHDX | the engine's and the DMS agent's durable state (section 5) |
| `spaces\<id>.vhdx` | 4 persistent space | per space, fixed VHDX | user persistent spaces (section 6) |

The engine creates them **only while the volume is thawed** (so the allocation is part of the baseline), makes the valid data length
equal to the size (no lazily zeroed tail: a VDL change made in a frozen session would be reverted and expose zeros), never sparse or
compressed, marks their clusters as not movable (`FSCTL_MARK_HANDLE` with `MARK_HANDLE_PROTECT_CLUSTERS` while it holds a handle) and
disables the scheduled defragmentation of the volume. It reads each file's extents with `FSCTL_GET_RETRIEVAL_POINTERS` (LCN x cluster
size = volume byte offset) and records them in the layout (section 3).

The driver treats every extent of the layout as **pass-through**: reads and writes inside it go to the lower device unchanged even while
the volume is frozen (a request that straddles an extent boundary is split). The driver's own control-block and overlay I/O goes raw to
the lower device at those offsets, below the filter, so there is no recursion. The files' metadata (timestamps in the MFT) is frozen like
everything else and is reverted harmlessly. Because the allocation never changes, the data stays where the extents say.

At every start the engine re-reads the extents. If they differ from the layout (something moved a file) it reports `layout_moved`
(critical) and refuses to freeze until the layout is rebuilt in a thawed session (applying the configuration while the volume is thawed
rebuilds it; while the volume is frozen the request is refused with `details.reason = "layout_moved"`).

*Engine note (clarification, 0.3.0):* of `control.bin` the layout lists only the **first run** of its allocation (capped at the file size, at least
8 KiB), because the layout takes exactly one control extent and the driver reads only the first 8 KiB; the other files list every run (merged when
adjacent). A `control.bin` whose first run is smaller than 8 KiB is refused at creation. An extent list over 1024 entries is refused. A fixed VHDX is a
few MiB larger than its virtual size (header, log, metadata); its extents cover the whole file.

## 3. Layout (registry, written only while the volume is thawed)

`HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Layout`, one `REG_BINARY` value per volume; the value name is the
volume's device instance id (as in `Parameters\Volumes`). Little endian:

| Offset | Type | Field |
|---|---|---|
| 0 | u32 | magic `0x4C5A4644` ("DFZL") |
| 4 | u32 | version 1 |
| 8 | u32 | header size (32) |
| 12 | u32 | extent count N (1 to 1024) |
| 16 | u32 | overlay type: 1 RAM, 2 disk |
| 20 | u32 | overlay size in MiB (RAM budget, or disk capacity <= the overlay file) |
| 24 | u32 | flags: 0x1 system volume, 0x2 encrypt the disk overlay (always set by this engine) |
| 28 | u32 | sector size the extents were computed with |
| 32 | N x 24 | extents: u64 volume byte offset, u64 length in bytes (both sector aligned), u32 kind (1 control, 2 overlay, 3 state space, 4 persistent space), u32 reserved 0 |
| 32 + 24N | u32 | CRC32C (Castagnoli, the storage engine's `dmsfz_crc32c`) over bytes [0, 32 + 24N) |

Rules: exactly one control extent of at least 8 KiB; overlay extents (kind 2) in file order form the overlay medium; extents do not
overlap and lie inside the volume. A layout that fails any check is ignored: the volume passes through and reports `LAYOUT_INVALID`.

**Legacy (protocol 2):** a volume with no layout but a `Parameters\Volumes` DWORD is frozen with a RAM overlay of that size, as in Phase 5.
The engine no longer writes `Volumes` values (it removes them when it writes a layout).

The driver service's `Start` value is 0 (boot start) when any layout has the system-volume flag, otherwise 3. The engine sets it.

## 4. Control block and modes

The control block (`dmsfz_ctl`, two 4 KiB slots, CRC32C, highest valid sequence wins, fail-safe FROZEN when neither slot is valid) is the
only source of the mode for volumes with a layout. Modes: 1 frozen, 2 thawed, 3 thawed for N restarts.

At **volume start** the driver reads the control block, then commits generation + 1 (a write every boot), and decides this session:
- frozen: the overlay is created and writes are redirected;
- thawed: everything passes through (the filter stays attached so a later boot can freeze);
- thawed for N restarts with N >= 1: this session is thawed; the driver commits N - 1, and mode frozen when that reaches 0.

The engine changes the **next** boot's mode with `IOCTL_DMSFZ_SET_NEXT_STATE` (section 7) at any time, frozen or not. When the engine
creates `control.bin` (thawed) it writes the first record itself in the documented format (sequence 1, the requested mode).

## 5. Engine and agent state on a frozen system volume

A frozen C: reverts `C:\ProgramData\DMS\...` at every restart. The engine therefore keeps its durable state, and the DMS agent's, in the
**state space**: `state.vhdx`, mounted at the folder mount point `C:\ProgramData\DMS\Persist` (created while thawed, so the mount point and
its `MountedDevices` entry are part of the baseline). While thawed, the engine moves its directories (`Freeze\state`, `events`, `logs`,
`secrets`) and the agent's state directories (`Agent\state` and the maintenance and journal folders below it) into
`Persist\freeze\...` and `Persist\agent\...` and leaves directory junctions at the old paths. No path in either program changes.

*Engine note (clarification, 0.3.0): the move is two phase.* While the engine runs it has files open in its own directories, so they cannot be
swapped for a junction. Preparation (thawed) creates the state space, mounts it, writes `.dmsfz-state-space` at its root, copies the content of
every directory into it and records `StateMigrationPending` in `HKLM\SOFTWARE\DMS\Freeze\NativeProvider`; the **next start** of the engine, in a thawed
session only, brings the copy up to date, renames the original aside (`<dir>.premigrate`), creates the junction (`mklink /J`), verifies its target and then
deletes the renamed copy; a directory that cannot be renamed (in use) or a junction that cannot be verified is rolled back and retried at the next start. A
pending migration is never finished in a frozen session (the junction would be reverted at the restart). The system volume is not frozen while a migration
is pending (`system_volume_not_ready`). `state.vhdx` is recorded in `StateSpacePath` of the same key.

The engine attaches `state.vhdx` (VirtDisk, permanent lifetime) as the first thing it does at start, before it opens any state. The agent
service gets `DependOnService = DmsFreeze` (set while thawed). If the state space cannot be attached, the junctions lead nowhere and
writes fail (fail closed, never silently onto the frozen volume); the engine reports `state_space_unavailable` (critical).

## 6. Persistent spaces

A persistent space is a fixed VHDX (kind 4) the engine attaches at start, with a drive letter or hidden. Contract shape (report
`persistent_spaces[]`, rule `persistent_spaces[]`): `{ id, label, size_mb, drive_letter|null, hidden, status }`, status
`attached|detached|missing|error`; the report adds `host_volume` and `kind` (`user` or `state`). The state space is listed as
`id = "state"`, `kind = "state"`, hidden, 256 MiB. The rule's list is **complete**: a space that is not in it is deleted (its disk detached, its file
deleted, the layout republished), only while the host volume is thawed. `host_volume` is optional in the rule (default: the system volume when it is
protected, else the first protected volume). Creating, resizing (not supported) or
deleting a space changes the layout, so it is allowed only while the host volume is thawed (`state_conflict`,
`details.reason = "persistent_space_requires_thawed"`). Size 64 MiB to 1 TiB, at most 8 spaces per volume.

## 7. Driver interface, protocol 3 (`include/DmsFreezeFltIoctl.h`)

- `DMSFZ_PROTOCOL_VERSION 3`.
- Capabilities: `RAM_OVERLAY 0x02`, `DISK_OVERLAY 0x04`, `SYSTEM_VOLUME 0x08`, `PASS_THROUGH_RANGES 0x10`, `CONTROL_BLOCK 0x20`,
  `OVERLAY_ENCRYPTION 0x40`.
- `IOCTL_DMSFZ_GET_STATUS` (0x800, read) and `IOCTL_DMSFZ_GET_VOLUMES` (0x801, read) as before; `DMSFZ_DRIVER_STATUS` stays 112 bytes.
- `DMSFZ_VOLUME_STATUS` grows from 464 to **512** bytes; the existing fields keep their offsets, appended:

  | Offset | Type | Field |
  |---|---|---|
  | 464 | u32 | OverlayType: 0 none, 1 RAM, 2 disk |
  | 468 | u32 | Flags: 0x1 system volume, 0x2 boot volume, 0x4 layout present, 0x8 overlay encrypted, 0x10 layout invalid, 0x20 control block fail-safe default used |
  | 472 | u32 | SessionMode: 0 not configured, 1 frozen, 2 thawed, 3 thawed (counting restarts) |
  | 476 | u32 | NextMode (the control block now) |
  | 480 | u32 | ThawRestartsRemaining |
  | 484 | u32 | ControlStatus: 0 ok, 1 fail-safe default, 2 read error, 3 no layout |
  | 488 | u64 | Generation |
  | 496 | u64 | PassThroughBytes (total length of the layout's extents) |
  | 504 | u64 | PassThroughWrites (write requests passed through inside extents this session) |

  `DMSFZ_VOLUME_LIST` = 8 + 16 x 512 = 8200 bytes.
- New `IOCTL_DMSFZ_SET_NEXT_STATE` = `CTL_CODE(0x8F5A, 0x810, METHOD_BUFFERED, FILE_WRITE_ACCESS)` = `0x8F5AA040`. Input
  `DMSFZ_SET_NEXT_STATE` (416 bytes): u32 StructSize, u32 Mode (1 to 3), u32 ThawRestarts (1 to 50 for mode 3, else 0), u32 Flags
  (`DMSFZ_CTL_FLAG_*`), wchar InstanceId[200]. Output: that volume's `DMSFZ_VOLUME_STATUS` read back after the commit. Errors:
  `STATUS_NOT_FOUND` (no such filtered volume), `STATUS_INVALID_DEVICE_STATE` (no valid layout), `STATUS_INVALID_PARAMETER`.
  It writes only the control block of that volume.

## 8. System volume rules (driver and engine)

- The engine prepares C: before the first freeze, in a thawed session, and says a restart is required: paging files off C: (moved to
  an unprotected volume when one exists, otherwise disabled), hibernation off (`powercfg /h off`), Fast Startup off, System Restore off
  for C:, scheduled defragmentation off, no dedicated dump file on C:, driver `Start` = 0, the state space created and the state moved
  (section 5). It refuses to freeze C: while any of these is not in effect in the **current** session (`invalid_request`,
  `details.reason = "system_volume_not_ready"`, `details.readiness = {...}`), and reports readiness in the provider details.
  *Engine note (clarification, 0.3.0):* the first request on an unprepared machine **applies the preparation, the persistent area, the layout, the
  filter attachment and a thawed control block, and is then refused** with `system_volume_not_ready` (`details.restart_required = true`); the request is
  repeated after the restart (after which the state migration has finished) and is accepted. Of the six readiness members only the paging file really
  needs the restart (Windows opened the paging files at boot, `ExistingPageFiles`); `powercfg /h off`, System Restore, the defragmentation task and the
  Fast Startup value act at once. `details.readiness`, `details.blocking`, `details.unknown` and `details.state_migration_pending` are in the refusal.
- Default overlay for C: is `disk`, 4096 MiB (configurable); RAM is allowed.
- The driver's write path for a frozen system volume must not touch paged memory or pageable code, must not allocate in a way that can
  wait for the memory manager, and fails the request rather than deadlocking when it has no resources. RAM overlay memory for the system
  volume is reserved at volume start. TRIM on a frozen volume is absorbed (it drops overlay copies only and is never forwarded; **changed from \ that bypass the
  overlay are refused (OQ-D8, OQ-D9: decided in `DRIVER_DESIGN.md` section 14a).
- The dump stack bypasses every filter; with no paging file and no dedicated dump file on C:, no crash dump is written there.
- Removal from a machine that no longer boots: `RECOVERY_GUIDE.md` (WinRE: load the SYSTEM hive offline and remove `DmsFreezeFlt` from
  the volume's `UpperFilters`, or set the service's `Start` to 4).

## 9. Report additions (agent -> server, all optional)

- `volumes[]`: `is_system` (bool), `overlay_type` (`ram|disk`), `session_mode` and `next_mode` (`frozen|thawed|thawed_restarts|null`),
  `thaw_restarts_remaining` (int), `control_status` (`ok|fail_safe_default|read_error|no_layout`), `overlay_encrypted` (bool),
  `pass_through_mb` (number), `layout_valid` (bool|null).
- `providers[native].details`: `capabilities` may contain `disk_overlay`, `system_volume`, `pass_through_ranges`, `control_block`,
  `overlay_encryption`; `boot_start` (bool); `system_volume_supported` true when the driver has `system_volume`; `overlay_types`
  (`["ram","disk"]`); `system_volume_readiness` `{ paging_file_on_volume, hibernation_enabled, fast_startup_enabled,
  system_restore_enabled, dedicated_dump_on_volume, defrag_task_enabled }` (each bool|null); `state_space` `{ status, size_mb }`.
- `persistent_spaces[]` as in section 6.
- Error codes (report only): `layout_moved`, `state_space_unavailable` (both critical).
- Refusal reasons (`details.reason`): `system_volume_not_ready`, `layout_moved`, `persistent_space_requires_thawed`,
  `driver_lacks_capability`, plus the Phase 5 ones.
- `driver/driver.json` in the release gains `"capabilities": [ ... ]`.

## 10. Test plan on the lab VM

Driver alone: protocol 3 status, layout with RAM and disk overlay on E:, pass-through file content survives while the rest is restored,
control block mode changes while frozen, thawed-for-N counting, disk overlay previous-session data never served, exhaustion (writes fail,
baseline intact, system stable), Driver Verifier on all of it. Then C:: preparation, boot start, freeze, restore, thaw from frozen,
state space and agent state across restores, a persistent space across restores, maintenance from the dashboard. A VM snapshot is
taken before the first system-volume boot.

## 11. Driver implementation notes (clarifications added by the driver implementation, 2026-11-30)

These keep every structure of sections 2 to 9 as written; they fix points the text left open. The engine must follow them.

1. **Invalid layout.** The volume passes through; its state is `PROTECTION_FAILED` (2) with `LastError = STATUS_INVALID_PARAMETER` and Flags
   `LAYOUT_PRESENT | LAYOUT_INVALID`. Flag `LAYOUT_PRESENT` (0x4) means "a Layout value exists for this volume", valid or not. A volume that is
   configured, valid and **thawed this session** is `PASS_THROUGH` (0) with `SessionMode` 2 or 3; frozen is `PROTECTED` (1). Unknown bits in the
   layout flags are invalid (version 1 knows 0x1 and 0x2). The value must be `REG_BINARY`.
2. **Encryption.** A disk overlay is encrypted **always**, whatever flag 0x2 says (the flag is accepted); the status flag `OVERLAY_ENCRYPTED`
   (0x8) reports it. AES-256-XTS, per-boot key, see `DRIVER_DESIGN.md` section 16.4.
3. **Overlay size.** Disk: the capacity is `min(overlay MiB, overlay medium - 4 KiB header)` in whole 4 KiB blocks (the budget and the file are
   normally the same size, so the header makes the usable area slightly smaller); the overlay extents together must hold at least 68 KiB. RAM:
   the MiB value is clamped to 16 MiB .. min(16384 MiB, a quarter of physical memory); for the system volume a RAM overlay is committed
   completely at start (failure leaves the volume unprotected and reported as `PROTECTION_FAILED`).
4. **A volume that owns a control block cannot be stopped.** `QUERY_REMOVE` and `QUERY_STOP` of its device fail with `STATUS_DEVICE_BUSY`,
   frozen or thawed (a device restart would commit another generation and decrement a countdown without a boot). Consequences for the
   engine: a new or changed layout, and every change of the next mode that must be *observed*, takes effect at a **restart of the
   machine**, not at a device restart (a volume without a layout can still be restarted, which is how the first configuration is applied in
   the lab). "Thawed for N restarts" counts machine starts of the volume.
5. **`SET_NEXT_STATE` works in any session** (frozen or thawed) and writes only the control extent; `Flags` are stored verbatim in the control record (the status structure has no field for them). The status it returns shows the *session* unchanged and `NextMode`/`ThawRestartsRemaining` as committed. Errors as in section 7; a failed commit returns
   `STATUS_IO_DEVICE_ERROR` after re-reading the medium.
6. **`BOOT_VOLUME` (0x2)** is set for a system volume when the driver service's `Start` value is 0. **`SessionMode` 3** means the session is
   thawed *because* of a "thawed for N restarts" record. **`ControlStatus`**: 0 ok; 1 neither slot was valid (flag `CONTROL_FAILSAFE`, the engine's
   fail-safe FROZEN, the medium was re-initialised); 2 a slot could not be read or the boot-time commit failed; 3 the volume has no layout.
7. **Control block initial record.** The engine (or the lab script) writes slot A: sequence 1, generation 0, the requested mode, in the
   `dmsfz_ctl.h` format. The first boot with it commits generation 1.
8. **Pass-through requests that straddle an extent** are split by the driver (`DRIVER_DESIGN.md` section 16.3); the file system and the engine see one
   request. Reads and writes of extents by the engine's own programs are ordinary file I/O: they reach the extents unchanged, also while frozen.
9. **Start type.** The INF keeps demand start; the engine sets `Start = 0` and must re-check it at every run (`DRIVER_DESIGN.md` section 16.7).
10. **Deferred decision (driver 0.3.1).** The control block is read, the boot generation committed and a disk overlay opened when the volume is *online* and answers
    I/O (a boot-time `IRP_MN_START_DEVICE` can precede `IOCTL_VOLUME_ONLINE`), not at start. Until then reads, writes and flushes are held and the volume entry shows
    flag `DECISION_PENDING` (0x40), `SessionMode` 0 and generation 0: the engine must treat a pending entry as "not yet known" and poll (a second or two). New status flags:
    `CONTROL_READ_A_FAILED` 0x80, `CONTROL_READ_B_FAILED` 0x100, `CONTROL_COMMIT_FAILED` 0x200, with the NTSTATUS in `LastError`. `SET_NEXT_STATE` returns
    `STATUS_DEVICE_NOT_READY` while pending. Structure sizes and offsets are unchanged.