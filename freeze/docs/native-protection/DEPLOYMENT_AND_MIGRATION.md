# DMS Native Protection (`vhdx`): Deployment, Migration and Runbooks

Status: 2026-11-30, EXPERIMENTAL. Procedures marked **[lab-verified]** were executed in the one lab VM (Windows 11 Pro 26300, VMware, UEFI, Secure Boot OFF at the time). Everything else is a procedure
derived from the design and Microsoft documentation and **has not been executed**; treat it as a draft to be validated in the lab before use. Never run these on a PC that is not an owner-approved test device.
Command details of the provisioning tool: `PROVISIONING.md`. Mechanism: `VHDX_PROVIDER_DESIGN.md`.

## 0. Prerequisites and what you lose

Requirements for a protected PC: Windows 10/11 Pro, Education or Enterprise (Home cannot native-boot a VHD per community reports; FI 1.2), UEFI/GPT, an NTFS host volume with enough free space,
**BitLocker off on the host volume and OS** (Microsoft: not supported with native VHDX boot), no hibernation, host volume not compressed/EFS-encrypted, base.vhdx without a `Zone.Identifier` stream.
You accept: unencrypted OS volume, admin/offline tamper limits (`THREAT_MODEL.md`), no in-place feature updates, only C: protected.

Space sizing (rule of thumb to be validated; no measured values yet): host free space >= baseline used size (after the move; a dynamic baseline expands to its maximum size at boot unless
`VirtualDiskExpandOnMount=4` is set, which provisioning does) + largest expected session growth + page file + each retained baseline version + `critical_free_mb` headroom.
The lab host (about 73 GB) held a 64 GB dynamic base only after `VirtualDiskExpandOnMount=4`.

## 1. Build a baseline VHDX from a captured WIM

1. Capture a reference Windows (outside this product): a prepared reference machine, `dism /Capture-Image /ImageFile:D:\images\ref.wim /CaptureDir:C:\ /Name:ref` from WinPE/WinRE the customer already licenses, or take a stock `install.wim` index (lab: index 6, Windows 11 Pro).
2. Create and attach the VHDX **[lab-verified approach]**, from an elevated prompt on the service OS:

```
diskpart
  create vdisk file=D:\images\base.vhdx maximum=65536 type=expandable
  attach vdisk
  create partition primary
  format quick fs=ntfs label="Windows"
  assign letter=V
  exit
dism /Apply-Image /ImageFile:D:\images\ref.wim /Index:6 /ApplyDir:V:\
```

   This is the procedure of Microsoft's native-boot page (https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/deploy-windows-on-a-vhd--native-boot). The maximum size must fit on the host volume: a dynamic VHDX is expanded to its maximum at boot unless `VirtualDiskExpandOnMount=4` (set offline by provisioning); choose the size from the data you need, not a large default.
3. Drivers: inject needed storage/network drivers into the image (`dism /Image:V:\ /Add-Driver ...`) before detaching.
4. Install the DMS engine and agent in the baseline. Two routes:
   - **Customisation boot** (to be validated): before provisioning, make a *copy* of the baseline, boot the copy once through a temporary entry, install the engine and agent with the standard DMS installer (engine package from the dashboard release page; do not enrol yet if the baseline will be cloned to many PCs), shut down, detach. Keep the copy as the golden file; the baseline is modified only before it is sealed.
   - **Staging**: `dmsfreeze vhdx provision ... --stage <folder>` copies a folder to `ProgramData\DMS\Setup` in the image; install by hand in the first thawed session (a first-boot task is not implemented).
5. Remove `Zone.Identifier` if the file came from a download or share: `Unblock-File D:\images\base.vhdx` (or delete the stream). **[documented by Microsoft; check planned in the readiness list]**
6. `diskpart: detach vdisk` (or `Dismount-DiskImage`). The base must be detached and not open anywhere.

## 2. Provision **[lab-verified end to end with engine 0.4.0 from the service OS]**

```
dmsfreeze vhdx status
dmsfreeze vhdx provision --base D:\images\base.vhdx --host-volume E: --dry-run
dmsfreeze vhdx provision --base D:\images\base.vhdx --host-volume E:  [--keep-versions N] [--stage <folder>]
dmsfreeze vhdx status
```

Result: base moved to `\DMSNative\base\base-v1.vhdx`, `VirtualDiskExpandOnMount=4` and state junctions written offline, `child-a` created, three BCD entries (frozen/thaw/transition) copied from the service OS entry,
control written, default = frozen, 10 s menu, service OS entry kept as the recovery path. Take a VM snapshot or a disk image before the first run. Restart; the frozen entry boots `child-a`; the engine rotates automatically (lab: `child-b` about 30 s after boot).
Check from inside: `dmsfreeze status --json` shows provider `vhdx`, `boot.booted_from`, `next_child_ready: true`, all `readiness` ok.

## 3. Enrol and set dashboard policy

1. Enrol the device with the DMS agent as for any device (dashboard one-click installer, or the agent installed in the baseline). Because every boot is a new Windows instance, confirm that the device identity (device id, request-signing key) is stored in the persistent agent state (junction into `persist\agent\state`); duplicate enrolments after a restore indicate the state was not durable (`state_durable` not ok). **Needs lab confirmation for fleet cloning** (a golden baseline cloned to many PCs must not carry one device's identity or recovery secret).
2. Policy rule `workstation_protection` with `provider: "vhdx"` (never chosen by `auto`):

```json
{ "provider": "vhdx", "volumes": [ { "volume": "C:", "protect": true } ],
  "baseline": { "keep_versions": 2 },
  "host_space": { "warning_free_mb": 20480, "critical_free_mb": 10240 },
  "initial_mode": "frozen" }
```

   Only `C:`; exclusions and overlay settings are refused; persistent folders are not implemented yet. Wiring of the rule fields into engine options is a pending step (contract section 3).
3. Dashboard must show `bitlocker_compatible: false`, `boot` details, and the five report errors. Create alerts for `boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active`, `host_volume_low_space`.

## 4. Migration

### 4.1 From the kernel-driver provider (`native`, research)
No in-place conversion exists; the two providers are different disk layouts.
1. Thaw all volumes; wait for restart; confirm `native` provider reports pass-through. Uninstall/remove the filter per the kernel provider's removal procedure (`../KNOWN_LIMITATIONS.md` section 4; removal also requires a restart; lab note: removing the filter value needed a restart).
2. Decide the baseline: build a new baseline from a WIM (section 1) rather than converting the live install (OEM P2V risk, see below).
3. Provision (section 2). Change the policy `provider` to `vhdx`. The kernel driver (test-signed in the lab) must not be present in the baseline; if present, remove it first and confirm `Memory Integrity`/Secure Boot expectations.
4. Verification: `dmsfreeze status` reports `active_provider: "vhdx"`; no `DmsFreezeFlt` in the volume stack.

### 4.2 From UWF
1. Disable UWF filter and clear its configuration (`uwfmgr filter disable`, `uwfmgr volume unprotect`, per Microsoft UWF documentation), restart. UWF is not available on Pro; this applies to Education/Enterprise only.
2. Follow 4.1 steps 2 to 4. Page file/hibernation: disable hibernation (`powercfg /h off`).

### 4.3 From an unprotected existing PC
Required: decrypt BitLocker (`manage-bde -off C:`; wait until decryption completes; record the explicit approval of the security downgrade), back up the disk, make room for a host volume (shrink or reinstall), then build and apply a new baseline (section 1, WIM route). Capturing the live install with Disk2vhd is **not recommended**: it refuses BitLocker volumes, changes the disk signature if the VHD is attached on the source PC, and Microsoft's page says OEM installs may not be transferred to a virtual hard disk (**legal review required**; see `SECURITY_AND_LICENSING_ASSESSMENT.md`). The existing Windows becomes the service OS and remains in the boot menu.

## 5. Rollback and removal

| Situation | Action | Status |
|---|---|---|
| Before the first frozen boot | Pick the service OS entry in the 10 s menu, or run `--undo` | Documented in PR; `--undo` verified over fakes |
| After deployment, PC boots | Boot the service OS entry, then `dmsfreeze vhdx provision --undo --host-volume E:` (restores the previous default entry and timeout, deletes the three DMS entries, `child-*`, `thaw`, `transition`, control; **never deletes the base files or `persist`**); to re-provision use `--base <layout base>` | Over fakes; lab undo not recorded |
| Service OS entry gone or not bootable | WinRE: Troubleshoot > Command Prompt (from Windows install media or the device's own recovery); use `bcdedit` and `diskpart` to list entries/volumes, set the default to the service OS or to an entry that boots a valid child (DMS Recovery Provider will automate this) | **Not validated**; Recovery Provider is a stub |
| Remove the product completely | After `--undo`, delete `\DMSNative` (including the baseline and persistent data) only after the data is saved, uninstall the engine/agent in the service OS | Procedure only |

## 6. Operator runbooks

Dashboard action names follow the existing contract (`set_mode` frozen / thawed / thawed_restarts N, `maintenance`, `power`, `status`, `diagnostics`). The baseline rollback wire command is not available yet; the provider API exists (`RollbackBaselineAsync`).

### 6.1 Thaw, maintenance, refreeze
1. Pre-check: report `session=frozen`, `phase=idle`, `next_child_ready=true`, `host_free_mb` above `warning_free_mb` plus the expected update size; AC power connected (power loss in thaw is the exposure, RISK R-04).
2. Notify users; `set_mode thawed` (or a maintenance window). The thaw child `base\v<N+1>.vhdx` (created there directly, never moved) is created and the default entry becomes the thaw entry; restart. Confirm `session=thawed`.
3. Do the work (Windows cumulative updates, applications, drivers). Do not run a feature update (unsupported/untested).
4. Refreeze: `set_mode frozen`. Step 1 runs in T (creates R, transition entry becomes default) and restarts; step 2 runs in R (promotes T to `v<N+1>`, creates the new frozen child) and restarts again. Do not interrupt; expect two restarts. Verify `baseline.version` increased, `session=frozen`, `next_child_ready=true`.
5. If the maintenance must be abandoned: **discard** (maintenance rollback): T is dropped and a frozen child of the current version is created.
6. Failure: if `child_rotation_failed` or the device does not return to frozen, go to 6.5.

### 6.2 Baseline rollback
1. Use when the new baseline is bad (after a refreeze). Requirements: frozen session, `phase=idle`, target version within `keep_versions` and `rollback_target=true`.
2. Provider API `RollbackBaselineAsync(version)` creates a child of version k, sets `current_version=k`, converges BCD, restarts. Versions above k become an abandoned branch (pruned at the next promotion). Until the wire command exists this is a lab/engineering operation.
3. If the target version is missing or invalid, rebuild from the golden baseline (section 1) and provision as a new base.

### 6.3 Low host space
1. Alert `host_volume_low_space` (warning below `warning_free_mb`, critical below `critical_free_mb`).
2. Frozen session: at critical the engine restarts to discard the session; if it repeats, find the cause: a persistent folder or `persist` growing, page file, too many retained versions (lower `keep_versions`), chain depth.
3. Thawed session: finish or discard the maintenance before space is exhausted; do not let thaw run to zero free space (the thaw child is the pending baseline).
4. Reclaim space only from the service OS or a thawed session: old versions that are not ancestors of the current version and not rollback targets. **Never delete a file of the current chain.**

### 6.4 Tamper alert
1. Alerts: `boot_configuration_tampered` (critical while present or if repair failed), `baseline_integrity_failed`, `native_boot_not_active`, missing heartbeat.
2. If the engine reports repaired (24 h warning): identify who changed it from the audit and local admin logs (bcdedit/diskpart use, Event Log, WDAC audit events), review local admin membership, and check the baseline hash/identifier against the sealed one.
3. If `baseline_integrity_failed` or the PC booted from the baseline or thaw entry unexpectedly: treat the session as unprotected and the endpoint as potentially compromised; isolate, examine, then rebuild from the golden baseline (6.2 step 3) rather than trusting the chain.
4. Preventive steps (WDAC/AppLocker, firmware lock, least privilege) are in `THREAT_MODEL.md` section 8.

### 6.5 Failed boot
1. Black screen/boot error after thaw/refreeze/power loss: reset; at the 10 s menu choose another DMS entry (frozen, thaw), then the service OS entry.
2. In the service OS: `dmsfreeze vhdx status` (shows BCD default, loader entries, layout files with parents, readiness and findings). Typical causes: missing child (re-run `provision`, idempotent), parent mismatch (child's parent changed: recreate the child; never modify a sealed baseline), host space exhausted, Mark-of-the-Web ADS on the VHDX, a Windows update that changed boot behaviour.
3. Repair: `dmsfreeze vhdx provision --base <layout base>` to complete a half-built layout; else `--undo` then provision again.
4. If the service OS is not available: WinRE command prompt (section 5, row 4). If nothing boots: restore the disk image backup. Open an incident; record the build number and the last servicing event (RISK R-10).
