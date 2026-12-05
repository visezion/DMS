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

## 7. Required hardening (student-facing deployments) [engine 0.4.4]

DMS hides the boot menu and the host volume and locks `\DMSNative`, but **DMS cannot defend a PC against somebody who controls the firmware or the boot device**. These measures are part of a deployment and
are required before the PCs are handed to students; they are verified by the operator, not by DMS.

1. **Firmware (UEFI) administrator password** on every PC (and a different one per site/batch): no access to the setup, the boot menu key or the boot order without it.
2. **Boot order locked to the internal disk**; **USB, network (PXE) and optical boot disabled**; the one-time boot menu key disabled or password-gated.
3. **Secure Boot on** (the lab runs without it so far: it must be turned on and the native VHD boot re-verified with it on before a pilot).
4. **Standard (non-admin) student accounts.** Students never get a local administrator account; UAC at the default level or higher. An administrator can read and write the host volume, edit the BCD and run diskpart.
5. **App Control for Business / WDAC (or AppLocker) policy denying `bcdedit.exe`, `diskpart.exe`, `reagentc.exe`, `mountvol.exe`, `vssadmin.exe`, `reg.exe`/PowerShell script execution for non-administrators** (and `shutdown` options as the site requires). The DMS engine runs as SYSTEM and is not affected.
6. **BitLocker cannot be used** (host volume and VHDX): the firmware measures above are the substitute, and the dashboard says so.
7. Do not leave an unprotected local administrator password policy: use LAPS or equivalent for the staff account.

What DMS does itself in a frozen/protected device (and what it does NOT do):
- **No boot menu.** `{bootmgr} timeout 0` and `displayorder` contains only the entry that boots next; the engine re-applies this at every default switch and repairs any drift (report: `boot_configuration_tampered`, warning once repaired).
  The service OS loader and the other DMS entries stay in the store. Recovery without a menu: `dmsfreeze vhdx boot-once service-os` (as an administrator, in any DMS session or in the service OS) sets a one-shot
  boot sequence to the remembered service OS loader; the next restart boots it once. Out of band (a PC that does not boot): the firmware boot selection with the firmware password, or Windows RE.
- **Host volume hidden** from Explorer with the machine wide `NoDrives` policy for its letter (set in a thaw session so it persists into the baseline; report `host_volume_hidden`). This hides it from the shell only: it is not
  a security boundary (the path is still reachable) - the ACL below is. A letter-free host volume (no drive letter) was NOT chosen: the page file of a native-boot system lives on the host volume by letter and the engine
  addresses it by letter in the BCD, so removing the letter is not verified to be safe; verify on the lab VM before using it.
- **`\DMSNative` locked**: SYSTEM and Administrators full control, nothing for Users or Authenticated Users, inheritance blocked; re-applied at every engine start and by the upkeep (the host volume is not reverted by a
  restore); applied by the provisioning too (report `dmsnative_acl_locked`). Administrators can still change it: see item 4.
- Both items are advisory in the readiness list: they never block freezing (a frozen device cannot fix them); `status` shows them.

## 8. Real-device procedure: convert a PC (engine 0.5.0, experimental)

Use this to put DMS Native Protection on a **real, already installed** PC without building an image by hand. It is experimental and has not been run on a physical PC yet: the first device must be a **spare lab PC that
you can reimage**, never a production or student machine, and only after the owner has approved that device.

1. **Back up first.** A full disk image of the whole disk (Macrium, Veeam, `dism /Capture-Image` of every volume from WinPE, or a vendor tool), restored once on a test to prove it works. Keep the recovery media at hand.
2. **Prepare Windows**: Pro, Education or Enterprise; UEFI (Secure Boot on is fine); **BitLocker off and fully decrypted** (`manage-bde -status`; DMS never turns it off for you); a basic (not dynamic) disk; Windows Update finished and
   restarted (no pending restart); the DMS agent and the engine installed and enrolled **as the device you want to keep** (the identity is captured with the OS; see section 4); software installed that must be in the baseline.
   Free space on the system volume (or the volume you pass with `--host-volume`): `used x 1.7 + 10 GB + page file` (about 80 GB for 40 GB used).
3. **Preflight**: `dmsfreeze vhdx preflight` (or the dashboard's "Install DMS Native Protection" -> preflight, job `protection_native_preflight`). Fix every `fail`; read every `warn`. Add `--json` for tooling.
4. **Plan**: `dmsfreeze vhdx convert --dry-run`; decide dynamic (default) or `--fixed`.
5. **Convert**: `dmsfreeze vhdx convert` (elevated; or the dashboard job `protection_native_install`, mode `convert`, which needs `protection.manage` and an approval). It takes 20 to 60 minutes for a typical PC and prints
   `phase=<name> percent=<n>`. The PC stays usable but should not be used for real work meanwhile. An interruption is safe: run it again (the agent does this itself up to three times), or `convert --abort`.
6. **Restart** (the command or the agent does it). The PC boots the frozen entry straight into the desktop: no boot menu. The device checks in from the protected Windows.
7. **Verify** (before anything else): `dmsfreeze status --json` shows `provider vhdx`, `effective_state protected`, `boot.booted_from child_a`, all readiness items ok; make a change, restart, confirm it is gone; thaw,
   change, refreeze (two restarts), confirm it stayed; pull the power once while frozen and once while thawed (lab only); `dmsfreeze vhdx boot-once service-os` and the restart reach the original Windows, and the agent
   and engine services there are **disabled** (`sc qc DMSAgent` start type DISABLED); the dashboard shows exactly one device. Apply the hardening of section 7 before the PC leaves the bench.
8. **Uninstall path** (also to be tested on the spare PC): from the protected Windows `dmsfreeze vhdx uninstall --request` (dashboard job `protection_native_uninstall`), restart. The PC boots the service OS once, the helper
   removes the layout and restarts into the original Windows, the agent and engine are enabled again and the device reports unprotected plus the event `native_service_op`. Free the space by deleting
   `\DMSNative\` afterwards. If nothing works: the firmware boot selection -> the original Windows entry, then `dmsfreeze vhdx provision --undo --host-volume <letter>`; last resort: the disk image of step 1.

**From an image instead** (labs that reimage from a standard WIM): `dmsfreeze vhdx build-baseline --wim D:\images\lab.wim --index 1 --unattend D:\images\unattend.xml --stage D:\dms-setup` on the PC that will run it
(job `protection_native_install`, mode `image`: the agent downloads the WIM with a SHA-256 and size check). The unattend file must create the local administrator and install the DMS agent and engine at first logon
(the first boot is the protected child, so install them in a thaw session and refreeze to make them part of the baseline).

What can go wrong, and what the tools do: BitLocker on (preflight refuses); low space (preflight refuses; a converted PC with less than the critical threshold free refuses to refreeze); VSS disabled or DISM failing
(the run stops and cleans up, PC unchanged); power loss (state file, continue or abort); the agent stops (it resumes, then fails clean); a service that cannot be disabled (the run stops after the provisioning with a clear
message; the layout works; fix and run again); an OEM licence question for a virtualised copy (`PROVIDER_CATALOG_AND_VHDX_PREP.md`, `FEASIBILITY_INVESTIGATION.md` section 7: clear it with legal before a fleet).
