# Provisioning the `vhdx` layout (`dmsfreeze vhdx provision`)

Status: experimental, engine 0.4.0. Verified over fakes (`VhdxProvisioningTests`, `ConsoleVhdxTests`); the real calls (offline attach and `reg load`, bcdedit, VirtDisk/diskpart, junction to a
volume GUID path) are for the lab VM. Background: `VHDX_PROVIDER_DESIGN.md`, contract `VHDX_PROVIDER_CONTRACT.md`.

## Why a command, and why in the console

The engine refuses to create the first frozen child from a baseline that is booted directly: a differencing child of a disk that is open read-write fails (lab fact 4). The first
child, the BCD entries and the control record therefore have to be created from a Windows that is **not** booted from the baseline: today the lab VM's original physical Windows
(the "service OS"), later a DMS Recovery / WinRE environment.

It lives in `dmsfreeze.exe` (not a separate tool): it ships with the engine and needs the same elevated prompt; it reuses the Core interfaces (BCD store, VirtDisk wrapper, state
junctions, control store) so the layout it writes is exactly what the provider expects; and it deliberately does **not** use the engine pipe, because the engine is not running (or not
configured) where it is used.

```
dmsfreeze vhdx provision --base <path.vhdx> [--host-volume <letter>] [--keep-versions N] [--source-entry <guid>] [--stage <folder>] [--dry-run]
dmsfreeze vhdx provision --undo --host-volume <letter> [--dry-run]
dmsfreeze vhdx status [--json]
```

Exit codes as the other commands: 0 done, 1 refused/failed, 2 wrong command line. Run it elevated (a `--dry-run` also works without elevation).

## The steps (each checks "already done", so a re-run after any interruption continues)

1. **Preconditions** (read only): the base is an existing standalone `.vhdx` (not a differencing disk), detached and not open anywhere (`FileShare.None` probe plus VirtDisk attach state); the host
   volume (default: the volume of the base file) is NTFS, not BitLocker-encrypted (`on` refuses, `unknown` is noted) and has at least the critical free space (plus the file size when the base has
   to be copied across volumes); no differencing child of the base exists elsewhere (scanned in the base's folder, the volume root and `\DMSNative`); the volume's GUID path can be read; the
   usable service OS loader entry is found (default: the entry running now; `--source-entry` when running from a recovery environment).
2. **Move** the base to `\DMSNative\base\base-v1.vhdx` (a rename on one volume; a copy across volumes). If an earlier run already moved it, the run continues from the layout.
3. **Offline preparation**, the LAST modification of the baseline: attach (VirtDisk, never booted) and mount its Windows partition at a temporary folder; `reg load` the SYSTEM hive and set
   `ControlSet00N\Services\FsDepends\Parameters\VirtualDiskExpandOnMount = 4` (verified by readback; `reg unload` is retried up to 6 times); make the engine's four state directories and the
   agent state junctions into `\\?\Volume{guid}\DMSNative\persist\freeze\{state,events,logs,secrets}` and `\persist\agent\state` (the same `VhdxStateLinks` the provider uses; the persist
   directories are created on the host volume); optionally copy `--stage <folder>` into the image's `ProgramData\DMS\Setup`; unmount and detach (a baseline that stays attached stops the run).
   This step is skipped once the layout has been built (the baseline is never opened again, because children record its identifier).
4. **Seal** the baseline's identifiers (VirtDisk identifier, length, last write) AFTER step 3, so the child created next accepts it. A later run that finds a different identifier stops.
5. **child-a** as a differencing child of `base-v1.vhdx` (VirtDisk v2 `ParentPath`, diskpart fallback), read back as a child of the base.
6. **Boot entries**: three copies of the service OS loader entry ("DMS Native Protection (frozen|thaw|transition)", `bcdedit /copy`), pointed (`device` and `osdevice`) at `child-a.vhdx`,
   `base\v2.vhdx` (the thaw child is created there, next to its parent, when the first thaw is requested) and `transition.vhdx`. Copying (rather than `/create /application osloader` from scratch) inherits a loader that is already valid for this machine (winload path, locale,
   hypervisor and security settings); creating from scratch is not implemented. A copy left by an interrupted run is adopted, never duplicated. The previous default and menu timeout are
   recorded in `\DMSNative\provision.json` BEFORE anything changes.
7. **control**, OWNED by the provisioning: written fresh as the last step before the default (version 1 = the sealed base, mode frozen, phase idle, frozen child a, the three entry ids, the service OS entry as `entry_original`), two slots with a checksum. A control record that does not match (another mode, other entry ids, another base) is saved as `control.prev.json` and replaced; one with history (versions above 1) stops the run (`--undo` first). A record never makes the offline preparation (step 3) or the seal (step 4) count as done: `provision.json` does.
8. **Default entry** = the frozen entry; **menu timeout** = 10 s; the service OS entry stays in the boot menu as the recovery path (the step reports it if it is not in the display order).

`--dry-run` prints the plan (`planned` / `done` per step) without touching anything. Not implemented: a first-boot install task for the engine and agent inside the baseline (a scheduled task
cannot be created reliably in an offline image); the engine and agent are installed in the baseline while it is still the service OS's image (before provisioning), or staged with `--stage` and
installed by hand in the first thawed session.

## `--undo`

`dmsfreeze vhdx provision --undo --host-volume E:` restores the recorded default entry (if the default still is one of ours; an administrator's own change is left) and menu timeout, deletes the
three DMS entries, `child-a/b`, `thaw`, `transition`, control and the record. It **never deletes or moves the base files or `\DMSNative\persist`** (the base stays at `base\base-v1.vhdx`; the
record says where it came from). It refuses while a DMS child disk is in use, so it must run from the service OS, not from the protected session. After an undo, `provision --base
<layout base>` builds the layout again.

## `dmsfreeze vhdx status`

Read only: where Windows runs from, the host volume, control (mode, phase, versions), the BCD default/timeout/loader entries, the layout files with their parents, the provisioning record, the
readiness checks and any BCD/integrity findings (`--json` for tooling). Works from the service OS (it then says `running: other`, and `native_boot` is not ready: expected).

## Lab procedure (the VM that has the original physical Windows and a prepared base VHDX)

1. In the service OS (elevated): `dmsfreeze vhdx status` (expect: not provisioned). Make sure the base VHDX is detached (`Dismount-DiskImage`), the volume that will hold `\DMSNative` is
   NTFS and BitLocker is off, and the engine/agent are already installed in the image if they should be part of the baseline.
2. Snapshot the VM. `dmsfreeze vhdx provision --base D:\images\base.vhdx --host-volume E: --dry-run`, read the plan.
3. `dmsfreeze vhdx provision --base D:\images\base.vhdx --host-volume E:`. Check `dmsfreeze vhdx status`; `bcdedit /enum all /v` shows the service OS plus three DMS entries; the default is the frozen entry.
4. Restart: the menu shows for 10 s; the frozen entry boots `child-a`. In that session `dmsfreeze status --json` (provider `vhdx`, selected explicitly in the policy) should show `boot.booted_from: child_a`,
   `next_child_ready: true` after the engine starts, `readiness` all ok (`state_durable` needs the junctions; `expand_on_mount` the DWORD).
5. Exercise thaw, refreeze, discard and rollback as in `VHDX_PROVIDER_DESIGN.md` section 8; pull power at chosen points.
6. Back out at any time: boot the service OS entry from the menu, then `dmsfreeze vhdx provision --undo --host-volume E:`.

## Production procedure (a fleet PC)

The provisioning needs an existing baseline VHDX that contains the PC's own Windows. Two ways to get one (see `FEASIBILITY_INVESTIGATION.md` sections 4 and 7):
- **Preferred: apply a captured image.** Capture a reference Windows with DISM (`/Capture-Image` to a WIM), create a VHDX on the PC's data/host volume (`diskpart: create vdisk ... type=expandable`, GPT,
  ESP-less NTFS partition), `dism /Apply-Image` the WIM into it, add drivers if needed, install the DMS engine and agent into the image (offline `dism /Add-Package`/copy plus the installer in
  the first thawed session, or `--stage`). This is Microsoft's documented native-boot procedure. It is also the safe path for feature updates: a new baseline from a new image rather than an in-place upgrade.
- **Disk2vhd** (capture the running install): works only on a fully decrypted volume, changes the disk signature when its VHD is attached on the source machine (it breaks BCD references: never
  attach the output on the source PC before provisioning, mount it offline from another volume only), and Microsoft's page ties P2V to Software Assurance / full retail licences and says
  OEM-installed copies may not be transferred to a virtual hard disk. Most client Windows 10/11 licences on fleet PCs are OEM, so Disk2vhd of an existing OEM install is a **licensing risk to be
  cleared with legal** before it is used in production. The licensing of running a client Windows from a VHDX on the licensed device (native boot) is also unverified (feasibility section 7).
- Then run `dmsfreeze vhdx provision` from the PC's current Windows (the service OS), which stays in the boot menu as the recovery path. Fleet automation: the agent can run the command from the existing
  Windows, but only after the preconditions (BitLocker off, free space, a verified baseline) are confirmed by an operator; the dashboard must state that BitLocker cannot be used.
- Existing installs must first be decrypted (BitLocker off) and have a host volume with space for the baseline plus child growth, the page file and the retained versions.

## Rollback and recovery

- **Before the first frozen boot:** `--undo`, or simply pick the service OS entry in the 10 s menu.
- **After:** the service OS entry remains in the menu. Boot it and `--undo` (the base files are kept; nothing is lost). A damaged control or BCD is repaired by re-running `provision` (idempotent) or
  `--undo` and provisioning again; `status` shows what is inconsistent.
- **Baseline versions** can be rolled back by the provider (`RollbackBaselineAsync`) from a frozen session; the provisioning never deletes versions.

## Risks

- The offline hive edit and the junctions are the only changes to the baseline; both are verified by readback, but `reg load/unload` on a just-mounted image can fail transiently (retried) and a baseline
  that does not detach stops the run. Children created before such a failure do not exist yet (the order guarantees it), so a retry is safe.
- The state junctions target the host volume's GUID path as seen from the service OS. The running VHDX OS may assign the host partition a different volume GUID; a junction that does not resolve
  there is reported as not durable (`state_durable`) and is re-made in a thawed session by the provider's bootstrap. To verify on the lab VM.
- Power loss at any step (swept in the tests) leaves either the previous boot configuration or a layout that a re-run completes; the default entry is only switched to the frozen entry after child-a, the entries and
  control exist.
- `bcdedit /copy` output parsing, entry copy of a loader that has a physical `device`, and the boot of `child-a` with a firmware (UEFI) BCD are lab-verified items; Secure Boot was off in the first lab runs.
- Provisioning does not make an unsupported edition supported: Home cannot native boot; BitLocker cannot be used on the host volume or inside the VHDX.

## Boot menu and folder lock (0.4.4)

Steps added to the provisioning: `lock_folder` (`\DMSNative`: SYSTEM and Administrators only, after the move), `menu_order` (displayorder = the frozen entry only; the previous order is remembered) and
`menu_timeout` (0 s; the previous value is remembered). The service OS entry stays in the boot configuration but is NOT displayed: boot it once with `dmsfreeze vhdx boot-once service-os`, or from the firmware
boot selection. `--undo` restores the previous default, display order and timeout (and does not unlock the folder). The lab procedure's step "the menu shows for 10 s" no longer applies: the frozen
entry boots at once; keep a way back (the firmware boot menu, or run `boot-once` from the protected Windows as an administrator) before provisioning a machine you cannot reach.

## Easy installation: `preflight`, `convert`, `build-baseline`, `uninstall` (engine 0.5.0)

Status: experimental. Verified over fakes (`NativeInstallTests`, `ConsoleVhdxInstallTests`); the real calls (WMI `Win32_ShadowCopy`, `dism.exe`, diskpart/VirtDisk/Storage, `schtasks`, `sc config`)
have **not** been run on any machine yet. Design: `NATIVE_INSTALL_DESIGN.md`. Everything below ends in the same layout and the same `provision` as the manual procedure above.

```
dmsfreeze vhdx preflight [--json] [--fixed] [--host-volume <letter>]
dmsfreeze vhdx convert [--fixed] [--dry-run] [--abort] [--host-volume <letter>] [--keep-versions N]
dmsfreeze vhdx build-baseline --wim <file> --index <n> [--unattend <xml>] [--stage <folder>] [--size-gb N] [--fixed] [--dry-run]
dmsfreeze vhdx uninstall --request
dmsfreeze vhdx service-op          (run by the helper task; not for operators)
```

**preflight** (read only, exit 0 = can convert): edition (Home refused), firmware, Secure Boot (either state is fine), TPM (info), **BitLocker on the system or host volume (refused: DMS never turns it off;
`manage-bde -off` and wait for the decryption)**, NTFS fixed host volume, dynamic disk (refused), free space, no DMS layout and no VHDX session, no pending restart, disk health, domain join (warning), Fast Startup.
Space: `used x 1.7 + critical host-space threshold (10 GB) + page file` (a fixed VHDX: the larger of that and WIM + disk size, the disk being used x 1.25 + 10 GB). Example: 40 GB used needs 68 + 10 + 2 = 80 GB free
on the host volume. The default host volume is the system volume; `--host-volume` picks another NTFS volume. `--critical-free-mb` / `--warning-free-mb` change the thresholds used for the planning.

> **Lab finding E-lab-5 (2026-12-03):** the first convert on a physical PC booted the protected Windows as drive D: (stale `MountedDevices` in the captured image), which caused a sign-in loop. Since engine 0.6.3-preview the offline preparation empties `MountedDevices`, a system drive gate sends a mis-lettered session back to the service OS, and convert, abort and rollback refuse to run inside a protected session. **Run convert on a VM before any physical PC** until this is re-verified.

**convert** (from the original, physical Windows, elevated; phases and percent ranges in `VHDX_PROVIDER_CONTRACT.md` section 9):
1. preflight; 2. VSS snapshot of the system volume (exposed through a directory link at `\DMSNative\tmp\shadow`); 3. `dism /Capture-Image` into `\DMSNative\tmp\capture.wim` (excluding `\DMSNative\`, the page file, the hibernation file,
the recycle bin); 4. create `\DMSNative\base\base-v1.vhdx` (dynamic by default, virtual size = the source volume; `--fixed`: used x 1.25 + 10 GB), GPT + NTFS, mounted at `\DMSNative\tmp\mnt`; 5. `dism /Apply-Image`;
6. offline: Fast Startup and hibernation off in the baseline (`ExpandOnMount` follows in step 7); 7. `provision` (unchanged); 8. the helper task "DMS Native Service OS Helper" is installed and the services
`DMSAgent` and `DmsFreeze` are **disabled in the physical Windows** (the captured copy keeps them enabled, so the device has one identity, in the protected Windows); 9. the WIM and the snapshot are removed.
Then restart: the frozen entry boots. `--dry-run` prints the plan and changes nothing.

*Safety*: every step checks `\DMSNative\install-state.json`, so a run interrupted anywhere (power, console, agent) continues from where it stopped (the capture and the disk are redone completely if they were not
finished; a half-applied disk is never trusted). A failure **before** the provisioning (any exit, Ctrl+C) removes the snapshot, the WIM, the new disk and the state: the PC is exactly as it was. A failure after it is
not rolled back (the layout exists and works): run `convert` again to finish, or undo with `provision --undo`. After 4 interrupted attempts the run is cleaned up instead of continued. `convert --abort` cleans
up an interrupted run that has not reached the provisioning. The only changes to the original Windows are the helper task and the disabled services, both made last.

**build-baseline** is the same from a WIM you already have (official media or your own capture): `--index` selects the image, `--unattend` is copied to `Windows\Panther\unattend.xml`, `--stage` is
passed to `provision` (copied to `ProgramData\DMS\Setup`), `--size-gb` is the virtual size (default 64). The WIM is never deleted.

**uninstall --request** (from the protected Windows): writes `\DMSNative\pending-service-op.json` and sets the one-time boot into the service OS; restart. The helper task in the service OS runs `provision --undo`, enables the
agent and engine again, removes its task, records `\DMSNative\persist\service-op-result.json` (the engine reports it as the event `native_service_op`) and restarts into the original Windows. The baseline files stay in
`\DMSNative\`; delete them to get the space back.

Not covered: the capture is crash consistent (VSS without application writers), so databases that were writing during the snapshot recover as after a power loss; a converted Windows keeps its machine identity
(SID, domain machine account), both Windows copies exist side by side but only one runs; drivers of other hardware are not touched (convert on the PC that will be protected). Whether DISM follows a directory link to the
shadow copy device on every build is an open lab item, with the Windows licensing question of `FEASIBILITY_INVESTIGATION.md` section 7.
