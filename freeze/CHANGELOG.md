# Changelog

All notable changes to DMS Freeze are recorded in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The project intends to follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
The version number comes from `Directory.Build.props`.

## [0.7.5-preview] - Unreleased

Found on TESTPC (Windows 11 Pro 26100, vhdx provider, engine 0.7.4-preview, agent 1.15.5): starting maintenance was refused by the agent because its state directory was "not excluded from the write filter", although the vhdx provider keeps that directory durable.

- **The report names the directories the provider keeps durable (`exclusions.durable_paths_current`).** The vhdx and native providers do not use write-filter exclusions (`exclusions.files_current` is empty); they keep the engine and agent state durable through junctions into the host volume or the state space, which the engine knew (`DurablePathsCurrent`) but never reported. The additive list holds only paths the provider verified in force now, is empty when there are none (UWF) and is omitted when the provider state could not be read. Tests: `ReportTests`.
- Version 0.7.5-preview.

## [0.7.4-preview] - Unreleased

Found on TESTPC with 0.7.3-preview (Windows 11 Pro 26100: thaw, engine install, agent update and refreeze all worked, and the service now starts at once: log "Application started" 12:53:54, initialised 12:54:05, pipe listening 12:54:15, rotation 171 ms, `next_child_ready=true`).

- **`child_reused` was absent on the first frozen boot after a refreeze, and the reason was invisible.** Three changes: (1) every frozen engine start now writes one information line to the engine log, "Session stamp: child a, prepared at <utc|none>, OS starts since then <n|unreadable: reason>, boot id <id|none>, stamp match <yes|no> -> reused=<true|false|unknown>"; a failing `wevtutil` reports its exit code and the first 200 characters of its error output (`BootEventCount.Problem`), a timeout and a start failure are named too. (2) The event-log query used to run BEFORE the rotation with a 20 s limit that was the same as the budget around it, so a slow query on a cold child was cancelled and swallowed as "unknown"; it now runs AFTER the rotation (it can no longer delay the freeze-critical step), with a 45 s limit inside a 60 s budget, and an unreadable log is tried again at the next upkeeps (up to 3 times per run). (3) The stamp finding is saved first; the event-log finding refines it.
- **The event-log count starts 60 s BEFORE the preparation time (it was 30 s after it).** The engine prepares a child and asks for the restart seconds later, so the child's first start can be inside the 30 s and was not counted, which hid a reuse. The child's log is a copy of its parent version's log: the newest Kernel-General 12 in it is the boot of the session that produced the version (the thaw boot, or the convert's Windows for the provisioned baseline), always many minutes before the child is prepared; the transition session's own boot lives in the transition child. Tests: first boot 5 s after the preparation is fresh, a second boot is reused, a baseline event older than a minute before the preparation is ignored (`VhdxChildBootLogTests`).
- **No more `state_commit_failed` noise on the vhdx provider.** The engine tried to commit its own state files (`state.a.json`, `state.b.json`, `events.jsonl`) through the provider, which cannot commit out of a differencing child ("not supported"), about 25 warnings per day, although those directories are junctions into `DMSNative\persist` and durable. `EnsureDurableAsync` now skips every path the provider reports as durable without a commit (`IProtectionProvider.CanPersistEngineData`, which the vhdx provider answers from its observed state links). When files really cannot be committed, one warning per pass names all of them (`paths`). Tests: `EngineDurabilityTests` (3 new).
- Version 0.7.4-preview.

## [0.7.3-preview] - Unreleased

Found on the first hardware run (TESTPC, Windows 11 Pro 26100, convert and protected boot): the engine service timed out while starting at a later boot (Service Control Manager 7009 and 7000) and stayed stopped for that whole session.

- **The service reports "started" at once.** `AddFreezeEngine` attached the state space and switched the vhdx state junctions while the host was being built, before the process connected to the service control manager; on a busy boot that took longer than the manager allows, and its failure actions do not fire for a start timeout. The slow work now runs as the first step of `EngineWorker` (after `await Task.Yield()`), through the new `EngineBootstrap`; the log file stays closed (lines are kept in memory) until the state space is attached, so no log directory is created in the way of a junction. Unchanged: the pipe opens only after the engine is ready, a failed initialise exits non-zero. Tests: `EngineWorkerTests`.
- **A frozen session that starts in an already used child is reported.** If a session's rotation did not finish, the next boot runs the same child again and the earlier changes may still be there. The vhdx provider now stamps the child and boot of every frozen engine start in `control.json` (`session_child`, `session_version`, `session_boot`, `session_child_reused`); the boot report has the additive `boot.child_reused` (true/false, absent when unknown) and the engine raises a `frozen_child_reused` warning event. That stamp alone cannot see a session in which the engine did not run at all, so there is a second signal: each child keeps its own System event log inside the differencing disk, so the engine records when every child was created (`child_a_prepared_at`, `child_b_prepared_at` in control) and, at a frozen start, counts the `Microsoft-Windows-Kernel-General` event 12 ("the operating system started") written after that time (`wevtutil qe`, at most 50 events, 20 s, behind `IBootEventLog`). One start is a normal first boot; two or more mean the child was booted before, whatever the engine saw. Either signal sets `child_reused`. Counting starts 30 s after the preparation time (events copied from the baseline are always older; the margin covers a small clock correction). An unreadable log is "unknown" (the field stays absent unless the stamp already found a reuse), never "reused". Tests: `VhdxChildReuseTests` (4), `VhdxChildBootLogTests` (7).
- **"Same boot" is decided by the boot counter, not the clock.** The session stamp and the system-drive gate compared boot times (wall clock minus tick count), so an NTP or RTC correction between two engine starts in one boot looked like a new boot and produced a false `child_reused`. They now compare the Windows per-boot counter (`HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management\PrefetchParameters\BootId`, read from the running child's own hive; stored as `session_boot_id` in control and `boot_id` in the gate record) and use the clock only when it cannot be read. Two children of one baseline having the same counter value are different children, so they are never confused. The refreeze loop record still compares boot time strings (unchanged). A control without preparation times (written by an older engine) gives an unknown `child_reused` (absent), not "fresh". Tests: `VhdxBootIdentityTests` (5).
- **A failed bootstrap still opens the log file**, so the worker's critical line and the lines held in memory reach `dmsfreeze-*.log` instead of being lost. Test in `EngineWorkerTests`.
- **Ready signal for the agent.** After the bootstrap the engine sets the machine-wide event `Global\DmsFreezeReady` (manual reset, SYSTEM and Administrators only; it belongs to the engine process, so it disappears with it). The agent service reports started before the engine's bootstrap is done, so the agent waits for this event or the pipe (at most 120 s) before it opens files under its own state directory, which can be a junction that leads nowhere until the state space is attached. Tests: `EngineWorkerTests` (10 in total with the start-up tests).
- **Convert time estimate calibrated:** 1.6 minutes per GB used plus 10 minutes (about 90 minutes for 50 GB, as measured; it was 0.8 per GB plus 8). The image-install estimate (15 minutes) is unmeasured and unchanged.
- **Preflight space rule no longer counts files the capture excludes.** `pagefile.sys`, `hiberfil.sys` and `swapfile.sys` of the system volume (new fact `system_files_mb`) are subtracted from the used space before the 1.7 factor; the page file stays a separate term. The failure text shows the subtraction.
- **Windows Home is a warning, not a blocker.** Microsoft's native-boot documents do not exclude any edition; the preflight says "not verified on Home yet". ARM64 is documented as not supported.
- `docs/WINDOWS_COMPATIBILITY.md` now covers the VHDX provider (editions, Microsoft's documented limitations, tested matrix).
- Version 0.7.3-preview.

## [0.6.7-preview] - Unreleased

- **A frozen domain-joined PC keeps its domain trust.** A frozen PC returns to its baseline at every restart, so the machine account password Windows changes every 30 days was forgotten and the PC lost the domain ("trust relationship failed"). When the PC is domain joined, the offline preparation of the baseline (`VhdxProvisioner`, same SYSTEM hive session as ExpandOnMount and MountedDevices, current control set) now sets `Services\Netlogon\Parameters\DisablePasswordChange = 1` (DWORD). The previous value is written to `provision.json` (`domain_password_change`: `previous`, `dms_set`) BEFORE the value, so an interrupted run never takes DMS's own 1 for the original; a baseline that already had 1 is not recorded as DMS's. `vhdx provision --undo` (and so the service-OS uninstall) puts back the previous value, or removes the value, only if DMS set it and it is still 1; a failure there is a warning and never stops the uninstall. The result carries `DomainPasswordChangeDisabled` (`ProvisionResult`, `InstallResult`, `install-state.json` `domain_password_change_disabled`). The image path (`build-baseline`) does not set it: its image is not joined yet. A failed write fails the provisioning (rolled back as before). New `IOfflineImage.ReadSystemDwordAsync` / `DeleteSystemValueAsync`. The preflight `domain_join` warning now says DMS handles it. Tests: `VhdxDomainTrustTests` (14).
- **No `domain_trust` warning for a device whose baseline is already handled.** The vhdx provider (`VhdxSessionManager.ReadStateAsync`) now reports `PersistDomainSecretCurrent/Next = true` when `\DMSNative\provision.json` carries `domain_password_change` (DMS set `DisablePasswordChange = 1`, or it was already 1); the engine's status check then does not raise `domain_trust`. Not joined or no record: unchanged (false). Tests: `The_provider_reports_the_domain_secret_as_handled_only_when_the_record_says_so` (3 cases).
- **The install rollback and `convert --abort` never delete the baseline of a provisioned layout.** `RollbackAsync` now refuses (step `rollback` / `refused`) when `\DMSNative\provision.json` exists. Before, `convert --abort` with a torn `install-state.json` assumed the default `base\base-v1.vhdx` and deleted it even though the boot entries, `child-a.vhdx` and the control record depended on it; the same happened when the "too many attempts" cleanup ran after a provisioning whose state save was lost. That cleanup also reported `rolled_back` even when the rollback had refused or left files. Tests: `NativeInstallTests` (2 new).
- **Agent: a failed image install keeps its downloaded WIM unless the console rolled back.** `NativeInstallRunner` deleted the staged WIM after every outcome, but after a timeout or a failure past the provisioning the console's `install-state.json` still names that file and "run it again to continue" needs it. Test: `A_failed_image_install_keeps_the_downloaded_image_only_when_the_console_can_still_continue`.
- Version 0.6.7-preview.

## [0.6.6-preview] - Unreleased

- **An uninstall no longer blocks the next install.** `vhdx provision --undo`, which the service-OS uninstall also runs, now also removes `\DMSNative\install-state.json`. Left behind with phase `done`, it made every later preflight answer "already installed" (CIU, after the automatic uninstall of the 0.6.4 layout).
- **The host drive is hidden from users from the first frozen session on.** The convert's offline preparation sets the host drive's bit (D:) in the Explorer policies `NoDrives` (not shown) and `NoViewOnDrive` (not opened from Explorer or file dialogs) in the baseline's SOFTWARE hive. It keeps other bits, and the system keeps the letter for the engine and the paging file. Before, only a thaw session set `NoDrives`, so on CIU D: was visible and writable in the first frozen sessions. Files saved there persisted, because D: is the physical disk outside the protection. The thaw-session hardening now also sets `NoViewOnDrive`. Advisory: command-line tools can still reach D:\ unless application control blocks them for students.
- **Clearer preflight message for leftover baselines.** When only the baseline files of an uninstalled layout remain (an uninstall keeps them on purpose), the preflight says so and names the folder to delete, instead of asking for an undo that already happened. Removing those files automatically during the install is left as an open decision.

## [0.6.5-preview] - Unreleased

Lab E-lab-5, third CIU attempt with 0.6.4-preview. The convert succeeded, the protected Windows ran on C:, and sign-in worked. But emptying `MountedDevices` left the **host partition without a drive letter** in the protected Windows. As a result:
- the frozen entry could not be re-pointed after the child rotation (`boot_configuration_tampered`: "boots child-a.vhdx instead of child-b.vhdx"; the converge refuses to write a BCD entry without a host letter), so the next restart would reuse the same child;
- Windows had no paging file ("No paging file", 0 MB).

Fix:
- **`IOfflineImage.SetMountedDevicesAsync`** replaces `ClearMountedDevicesAsync`. It writes exactly two values into the baseline's offline SYSTEM hive, `\DosDevices\C:` (the baseline's Windows partition) and `\DosDevices\D:` (the host partition, found by its volume GUID path), each as `DMIO:ID:` + GPT partition GUID, and verifies them by read-back.
- MBR disks are refused before anything is written.
- Tests: `OfflineRegistryReadBackTests` (real `WindowsOfflineImage` over a scripted `reg.exe` and PowerShell). These tests also caught a script input name (`host_root`, snake_case like every engine script input).

## [0.6.4-preview] - Unreleased

Lab E-lab-5, second CIU attempt with 0.6.3-preview: the convert failed at 85 % (`bcd_ready`, "HiberbootEnabled could not be read back after it was written") and rolled back cleanly. Cause: a backspace character (0x08) had replaced the `\b` at the end of the offline read-back pattern in `WindowsOfflineImage.SetSystemDwordAsync`, so no read-back could ever match; the provisioning tests use a fake offline image and did not see it.

- The read-back parses the DWORD (`WindowsOfflineImage.ReadDword`) and the error now includes what `reg query` printed.
- `HibernateEnabled = 0` is set first and stays required; `HiberbootEnabled = 0` (Fast Startup) only warns, since Fast Startup cannot run with hibernation off.
- Tests: `OfflineRegistryReadBackTests` run the real `WindowsOfflineImage` over a scripted `reg.exe`. A scan found and fixed the same stray character in two docs.

## [0.6.3-preview] - Unreleased

Lab E-lab-5 (physical Windows 11 24H2 PC, `vhdx convert`): the protected Windows booted from the VHDX child with system drive D: (the physical partition kept C:), `state_commit_failed` on `D:\ProgramData\...`, a
sign-in loop (every registry path says C:\), and the agent re-ran `vhdx convert` inside the protected session, whose preflight failed and whose rollback ran there. The captured image's `HKLM\SYSTEM\MountedDevices`
still mapped `\DosDevices\C:` to the physical partition.

- **MountedDevices is emptied in the baseline, offline** (`IOfflineImage.ClearMountedDevicesAsync`, `reg delete ... /va /f` on the loaded SYSTEM hive, verified by readback; the key stays, Windows rebuilds it): step of the
  provisioning's `offline_prepare`, so convert and build-baseline both get it, once (the baseline is never reopened once children exist). A failure stops the provisioning.
- **System drive gate** (vhdx provider upkeep, once per engine run, only in a session booted from the DMS virtual disk): the system drive must be `C:` and every real user profile (`S-1-5-21-*` in ProfileList) must be on it.
  Otherwise the critical event `system_drive_mismatch` (`system_drive`, `expected`, `offending_profile_paths`), then the self-recovery of `vhdx uninstall --request` (`\DMSNative\pending-service-op.json` on the host volume,
  reached through the control record's volume root, plus the one-time boot into the service OS; events `system_drive_recovery_requested` / `system_drive_recovery_skipped`) and a restart reason the engine carries out behind
  its restart guard. No loop: one attempt per boot, at most 2 per layout (`persist\system-drive-gate.json`), never over a request that is already pending.
- **`vhdx convert`, `convert --abort`, `build-baseline` and the rollback refuse in a protected session** with `running_in_protected_session`, before anything that modifies or deletes (the rollback re-checks itself).
- **The DISM capture excludes `\ProgramData\DMS\Agent\state\native-install`** (the agent's running install job record).
- Tests: `ProtectedSessionTests` (11).

## [0.6.2-preview] - Unreleased

- **`discard_maintenance` local API operation** (privileged). Throws away everything done in the thawed (maintenance) session and returns to the protected baseline: the engine asks the active provider through the new
  optional `IProviderDiscardThaw` (implemented by the vhdx provider, whose `DiscardThawAsync` already existed but had no wire command), ends the maintenance session without running its tasks' completion, re-requests `frozen`,
  emits the `maintenance_discarded` event (warning) and queues the optional restart. A device that is not in a thawed or maintenance session is refused with `state_conflict`; a provider that cannot discard (uwf, native,
  recovery) with `provider_unavailable`; a wrong `maintenance_id` with `maintenance_not_found`. Idempotent by `command_id`. `IFreezeEngineClient.DiscardMaintenanceAsync`. Five engine tests. Experimental, lab only.

## [0.6.1-preview] - Unreleased

- **vhdx upkeep no longer cancels the recovery provider's one-time WinPE boot.** `VhdxSessionManager.BootSequenceAllowed` still clears any `bootsequence` that names something other than a vhdx entry (reported as tampering),
  except an entry that is recognised as the recovery provider's own: its id equals the `entry_id` recorded in `\DMSRecovery\pending-op.json` on the host volume AND the BCD shows it as an OS loader described
  `DMS Recovery (WinPE)` booting `ramdisk=...\DMSRecovery\winpe\boot.wim`. A description alone, an unrecorded id, a corrupt or missing pending file, a changed device, or a sequence that mixes the recovery entry with
  any other entry is still cleared. Six hardening tests in `VhdxHardeningTests`. Closes the first known gap of 0.6.0-preview. Experimental, lab only.

## [0.6.0-preview] - Unreleased

Decision D5 of the strategic assessment: the `vhdx` provider stays the primary reboot-to-restore engine; this adds a WinPE re-image recovery provider for BitLocker devices and emergency recovery. **Experimental,
lab only, unverified on real hardware (never run against a real BCD, DISM or manage-bde); not production-ready.** Design `docs/native-protection/RECOVERY_PROVIDER_DESIGN.md`, contract
`RECOVERY_PROVIDER_CONTRACT.md`, lab plan `RECOVERY_LAB_PLAN.md`.

- **`recovery` provider** replaces the stub (real data root only; test roots keep the stub): `Providers/Recovery` (`RecoveryManager`, `WinPeBuilder`, `RecoveryProtectionProvider`) over interfaces (file host, BCD store, BitLocker
  controller, imaging, VSS), tested over fakes. It is an **operations provider**: `available=false`, new additive `ProviderReason` `operation_only`, readiness in `providers[recovery].details`; every protection call is refused.
- **Preflight** (WinPE/ADK present, WinPE and baseline hashes, free space, UEFI, BitLocker), **capture-baseline** (VSS + DISM, SHA-256 manifest, never overwrites), **re-image request** (hidden WinPE ramdisk BCD entry,
  `pending-op.json` with a nonce, `manage-bde -protectors -disable -RebootCount 1` when BitLocker is on and the key escrow is confirmed, one-time `bootsequence`, every failure undoes the previous steps), **boot-once**,
  **cancel**, **status**. The engine does not restart the PC itself in this release.
- **Console:** `dmsfreeze recovery preflight|build-winpe|capture|reimage|boot-once|cancel|status` (local, elevated, `--dry-run`); `recovery challenge|redeem` unchanged. `build-winpe` drives the customer's own ADK + WinPE add-on
  (documented optional-component order, hash recorded); DMS never ships WinPE or the ADK.
- **WinPE runner template** `recovery/winpe/dms-recovery-runner.ps1` (header "LAB ONLY. UNVERIFIED"), shipped in `bin\recovery\winpe` of the release: validates, verifies the image hash, unlocks BitLocker when asked, purges, applies with DISM,
  writes `result.json`, restarts.
- The vhdx DISM capture exclusion list also names `\DMSRecovery`. `ReportTests` knows the `operation_only` reason.
- Known gaps (design section 14; the vhdx upkeep gap was closed in 0.6.1-preview): no trust-anchor pin outside the volume; no wire ops, agent jobs, result reporting at engine start, escrow pipeline or post-restore BitLocker resume.

## [0.5.3] - Unreleased

Lab (0.5.2, refreeze from v4, the old engine 0.5.1 in the transition session): the refreeze itself worked, but the generic engine restart-loop guard (4 restarts per 60 minutes) held back the transition
session's "refreeze: start the new frozen session" restart, and also set_mode thaw/refreeze restarts the dashboard asked for (`deferred_reason: restart_loop_guard`), so the PC stayed parked in the transition session
until somebody restarted it.

- **The refreeze completion restart is exempt from the generic guard** (`IProviderRestartExemption`, implemented by the vhdx provider for reasons starting with `refreeze:`; the intent carries `exempt`): it is
  bounded by the dedicated refreeze-loop guard (2 restarts, plus one after a repair, per control state), so it is neither blocked nor counted. The generic guard still bounds everything else; discard and rollback
  have no provider-initiated restart (the operator's `set_mode`/maintenance restart stays behind the guard).
- **A restart that does not happen is reported**: a restart blocked by the guard (`restart_loop_guard`) or waiting for the users (`users_signed_in`) shows in the report as `providers[active].details.pending_restart =
  { reason, blocked_by, since }` and the warning `restart_pending` ("The PC must restart to finish <reason>. ..."), until the machine restarts or the restart is scheduled or cancelled. The dashboard can show
  "Waiting for restart" with a "Restart now" button (`protection_set_mode`/`power_action` with `restart`, or `schedule_restart` with `force` at the device).
- **The guard counts only what the engine itself scheduled**: 4 restarts per 60 minutes (`FreezeEngineOptions.MaxRestartsPerWindow`, `RestartGuardWindow`), recorded when the engine's restart executor accepts them. Not counted:
  restarts by users, Windows or the power button (the engine only sees a new boot), an agent `power_action` (it restarts through `shutdown.exe`, not through the engine), forced restarts and exempt ones.

## [0.5.2] - Unreleased

Lab bug (real, 0.5.1 in a thaw, refreeze with an older engine in the transition session): boot loop of three restarts, recovered by hand with `bcdedit /displayorder {frozen}`.
The refreeze's step 1 (engine of the thaw, new) created `transition.vhdx` as a child of the CURRENT version and set default = transition and `displayorder` = [transition] (the 0.4.4 hardening). The
transition session runs the engine inside that old version (0.4.3, version skew is inherent: a child of the read-write thaw disk cannot be made). It promoted the new version, created the child and
set default = frozen, but it does not know the display order, so the order stayed [transition]; with `timeout 0` and a default that is not in `displayorder` the boot manager boots the first entry of the
order: the transition session again, and its `RestartReason` restarted the machine three times.

- **Default and display order are one operation** (`BootDefaultOrder.SetAsync`, used by the rotation, `set_mode`, thaw, refreeze, discard, rollback, repair, provisioning and undo): the order is widened to hold the
  old default, the new default and the old order, the default is set, then the order is set to its final value (the new default first). The default is outside a non-empty order after no write (the fake BCD
  of the tests records every violation). `--undo` keeps the restored default in the restored order.
- **Refreeze step 1 makes the transition boot safe for an older engine**: `displayorder` = [transition, frozen] (timeout 0 still hides the menu), so when the old engine sets the default to the frozen entry the
  boot manager boots it. The frozen session's engine (new, inside the promoted version) re-applies the hardening: the order is exactly [frozen].
- **Boot-loop guard** in the transition session: after the engine asked twice for "refreeze: start the new frozen session" (counted once per boot, per control state `v<current>-<frozen child>`, kept in
  `\DMSNative\persist\refreeze-loop.json`) and still finds itself in the transition session, it stops asking, repairs default and display order itself, raises the critical error/event `refreeze_boot_loop` (plain text)
  and restarts once more only if the repair worked; if it could not repair it stops for good and says how to recover (`boot-once service-os` or the default entry by hand). The record is removed in the frozen session.
- **Tamper check**: a default that is not in the display order is a boot configuration problem ("the default entry is not in the boot menu order") reported and repaired in frozen, thaw and transition sessions, not
  only an entry count or timeout mismatch.

## [0.5.1] - Unreleased

Lab finding (real): in a THAW session of baseline v3 Windows Update downloaded and installed updates (.NET CU, Defender platform, 2 GB SoftwareDistribution, CBS reboot pending); the host volume (78 GB disk) fell
from 8.5 GB to 119 MB free within about an hour and Windows hung (VMware Tools heartbeat lost). Only frozen children were protected (a restart frees nothing in a thaw), so nothing guarded the thaw / maintenance
session. Host-exhaustion guard for every vhdx session (`VhdxHostGuard`, run by every upkeep):

- **Reserve file** `\DMSNative\reserve.bin` (policy `host_space.reserve_mb`, default 4096, 0 = off, else 256 to 1048576, `invalid_config` otherwise): allocated with `FileStream.SetLength` (no `SetFileValidData`) only
  while the free space stays at least the warning level; deleted at once when free falls below the critical level in ANY session (critical event `host_volume_reserve_released`), recreated only when free is at
  least warning + reserve. It occupies the space, so it is never counted as free; `details.host_space.reserve_mb_present` reports it (and `reserve_mb`, `updates_paused`).
- **Windows Update pause** in thaw, maintenance and transition sessions below the warning level: `UX\Settings` Pause* values for 24 hours plus the automatic-update policy `NoAutoUpdate=1`, `wuauserv`, `BITS` and
  `UsoSvc` stopped best effort; the previous values are recorded in `\DMSNative\persist\wu-pause.json` and put back when the space recovers (event `maintenance_updates_resumed`) and **before every refreeze** (so the
  pause never becomes part of the next baseline). Warning event `maintenance_updates_paused`; below the critical level also the critical event `host_volume_low_space` with "refreeze or discard maintenance now; an
  update in maintenance can fill the disk" (also in the report's `errors[]` message). Events are raised once per episode and recorded by the engine at every upkeep.
- **A thaw or maintenance session starts only with at least the warning level free** (`state_conflict`, `details.reason = host_space`); a refreeze below the critical level is still refused; a **discard of the thaw
  stays allowed at any free level**, and when its new frozen child cannot be created for lack of space the reserve is given up and the creation retried once.
- Engine 0.5.1 requires nothing new from the console; the agent and the dashboard can show the three events and `details.host_space`.

## [0.5.0] - Unreleased

Easy installation of DMS Native Protection on a real PC (`native-protection/NATIVE_INSTALL_DESIGN.md`). Experimental; verified over fakes only. Nothing was run on a real device.

- **Console**: `dmsfreeze vhdx preflight [--json]`, `convert [--fixed] [--dry-run] [--abort]`, `build-baseline --wim --index [--unattend] [--stage] [--size-gb]`, `uninstall --request`, `service-op`.
  `convert` takes a VSS snapshot (WMI `Win32_ShadowCopy`), captures it with DISM into a temporary WIM on the host volume, creates a GPT/NTFS VHDX (fixed or dynamic), applies the image, sets Fast Startup
  and hibernation off offline, runs the existing `provision`, installs the service-OS helper task and disables the DMS agent and engine services in the physical Windows, and cleans up. Resumable by phase
  (`\DMSNative\install-state.json`); progress lines `phase=<p> percent=<n>`; a failure before the provisioning removes everything it created (the PC is as it was), after it nothing is rolled back and
  `provision --undo` works. Refuses BitLocker (never turned off for you), dynamic disks, a pending restart, a non-NTFS host volume, too little space (`used x 1.7 + critical threshold + page file`), an existing
  layout and a VHDX session. A named semaphore keeps two installations from running at once.
- **Service-OS helper**: startup task (SYSTEM) processing `\DMSNative\pending-service-op.json` (`undo`); result in `\DMSNative\persist\service-op-result.json`; the engine reports it once as the event
  `native_service_op` and in the provider details (`details.service_op`).
- **Policy wiring**: `host_space {warning_free_mb, critical_free_mb}` and `baseline {keep_versions}` of the rule now reach the vhdx provider (new error `invalid_config`), persisted with the configuration,
  applied at configure and at start, reported in `details.host_space` / `details.baseline`.
- `ProcessRequest.OnOutput` (line callback, carriage returns end a line) for DISM percentages.
- Agent (same release train): jobs `protection_native_preflight`, `protection_native_install` (convert|image, resumable, deferred result), `protection_native_uninstall`, `protection_native_boot_once`
  (INTEGRATION_CONTRACT.md section 4).

## [0.4.4] - Unreleased

Student-facing UX and hardening of the `vhdx` provider (lab 0.4.3: the full cycle from the dashboard, provision with control replacement, thaw, refreeze and a hard power off all passed).

- **No boot menu.** Provisioning sets `{bootmgr} timeout 0` and a `displayorder` that contains only the entry that boots next. The engine maintains this at every default switch (frozen, thaw, transition, rollback,
  discard); other entries in the display order or a non-zero timeout are BCD drift, repaired and reported through the tamper path (warning once repaired). The service OS loader and the other DMS entries stay in the
  store. `--undo` restores the previous default, display order and timeout (recorded in `provision.json`). New `IBootConfigurationStore.SetDisplayOrderAsync` (`bcdedit /displayorder`, read back).
- **Recovery without a menu: `dmsfreeze vhdx boot-once service-os`** sets a one-shot boot sequence to the remembered original loader (allowed by the upkeep, consumed by the boot manager); engine API
  `BootOnceAsync`. No dashboard/wire command yet: documented for the backend agent (`vhdx_boot_once`).
- **The host volume is hidden from standard users.** The machine wide `NoDrives` policy for the host letter is set in a thaw session (and by the refreeze preparation) so it persists into the baseline; a frozen
  session reports "not hidden yet". Letter-free hiding was not chosen (page file and BCD use the letter; unverified) and is documented. **`\DMSNative` is locked** to SYSTEM and Administrators (inheritance blocked,
  nothing for Users or Authenticated Users), re-applied at every engine start and by the upkeep and by the provisioning. Readiness items `host_volume_hidden` and `dmsnative_acl_locked` (advisory: they never block freezing).
- Docs: required firmware/account hardening (`DEPLOYMENT_AND_MIGRATION.md` section 7) and the physical boot-menu/firmware threats (`THREAT_MODEL.md` section 10).

## [0.4.3] - Unreleased

Lab findings of 0.4.2 (re-provision without --source-entry, the startup report, rotation and the dashboard all worked).

- **Control ownership (fixed).** While the baseline was booted directly (the provisioning stage that installs the engine) the provider wrote a control record (`mode thawed`), the provisioning kept it as "done",
  and the frozen child later ran with control saying thawed while the BCD default and the dashboard said frozen. Now: a baseline booted directly is only reported (`baseline_booted_directly`): the provider
  never creates or writes control, never touches the BCD, the registry or the state directories there. `dmsfreeze vhdx provision` OWNS control: it writes it fresh as the last step before the default is set
  (mode frozen, phase idle, version 1 = the base it sealed, the entry ids it created or adopted), never accepts a record that does not match its own entry ids and base, saves an existing one as
  `control.prev.json` before replacing it, refuses (`--undo` first) a control that has history (more than version 1), and does not skip the offline preparation because a control record exists.
  The sealed identifier is kept in `provision.json`.
- **Entries that exist are never re-created (fixed).** In the frozen child session `set_mode frozen` failed with "no loader entry to copy the engine entries from" although the three entries existed. Entries whose
  ids control names and the store has are left alone; a role without a valid id is ADOPTED from an existing DMS entry by its description (the id goes to control); only when none exists is one copied. The copy
  source is found inside the VHDX OS too: `{current}` and the default are DMS entries there and are skipped, a non-DMS Windows loader whose osdevice is a partition (the service OS, upper-case path) qualifies.
- **Tamper note.** A repaired boot configuration is reported as a warning that says "repaired at <time>" and that the entries are consistent now. NOTE for the backend: `VhdxProviderFacts` raises
  `boot_configuration_tampered` as critical whenever the code is present in `errors[]`, ignoring its severity; it should honour `errors[].severity` (warning = repaired within 24 h).

## [0.4.2] - Unreleased

Lab findings of 0.4.1 (provision, undo, re-provision, dashboard status, restore after a restart, engine upgrade in the baseline and the thaw all passed).

- **Fixed (critical): a refreeze left the device unbootable.** The thaw child was created as `\DMSNative\thaw.vhdx` and MOVED to `base\v2.vhdx` at promotion; the boot path resolves a child's parent through
  the relative parent locator written at creation, which is wrong after a move, so the new frozen child never booted (a service OS could still attach the chain, which hid the problem; a chain created without a move
  boots). Rule now enforced in code and tests: a VHDX that is part of a chain is never moved or renamed. The thaw child is created directly at `base\v<N+1>.vhdx` next to its parent (the thaw entry points there at thaw
  time), promotion is a control change only, discard deletes the file, and the provisioned thaw entry is pre-pointed at `base\v2.vhdx`. The fake world fails any move of a disk that has a parent or a child. Engines
  that already created a `thaw.vhdx` in a thaw session must discard it (it is not recognised by 0.4.2); a frozen 0.4.1 device is unaffected.
- **Fixed: re-provision after `--undo` found no service OS entry.** The source entry is now resolved without depending on the entry order, `{current}` or the path's case (`\WINDOWS\system32\winload.efi`):
  explicit, remembered, the running entry (also when bcdedit prints the alias `{current}` as the identifier: it is matched by what it says), the default entry, or the single physical Windows loader that is not a DMS
  entry; otherwise the error lists what was tried and the candidates.
- **Fixed: the dashboard showed the session from before the restart.** The agent now sends a lightweight protection report (identity and the protection object, no inventory) to `device/heartbeat` right after the
  service starts, before the first check-in, whose inventory and telemetry take minutes the first time. Best effort: never breaks the start.

## [0.4.1] - Unreleased

Lab findings of 0.4.0 on the Windows 11 Pro VM (provisioning, boot into frozen child-a, automatic rotation and a durable engine log all worked).

- **The layout is authoritative.** While Windows runs from a DMS frozen child, R or the thaw disk, the `vhdx` provider is the active provider whatever the configured one is (also on a device that was
  never configured): effective state, `volumes[C:]` and the `boot` object come from its readback (frozen/transition = protected, thaw = unprotected, baseline booted directly = unprotected plus
  `baseline_integrity_failed`). A conflicting configured provider (`uwf`, `native`) is not acted on and is reported as the new warning `provider_conflict`. This makes the agent's guards
  (`SystemVolumeChangesDiscarded`: engine install, "changes discarded" notice, uninstall) correct on such a device; before, an engine install in a frozen session would have vanished at the restart.
- **Engine updates under vhdx:** refused in a frozen or transition session (message: thaw, install, freeze), allowed in a thaw session where they become part of the next baseline at refreeze.
- **Fixed: `exclusion_denied` "the path crosses a junction" on configure.** The state directories are junctions into the host volume by design; engine-required directories and the built-in presets are
  validated as engine-defined paths (deny-list kept, junction check skipped); configured paths stay strict. A preset directory the provider keeps durable is no longer reported as volatile.
- **Fixed: enum wire format.** `providers[vhdx].details.booted_from` was `childa`/`childb`; every vhdx enum on the wire (`booted_from`, `session`, `next_boot`, `boot_entries.default`, `phase`) now uses the
  contract's snake_case strings (`child_a`, `child_b`, `thaw`, `transition`, `base`, `other`, `unknown`), pinned by tests; `dmsfreeze vhdx status` uses the same names.

## [0.4.0] - Unreleased

- **Certificate-free DMS Native Protection provider (`vhdx`), experimental.** Windows boots natively from a differencing child of a baseline VHDX on the host volume
  (`\DMSNative`), switched by the boot configuration: no driver, no certificate, Microsoft-signed components only. Explicit only (`provider: "vhdx"`), never part of `auto`.
  Every frozen session starts from a clean child (the other child is recreated first thing at engine start); a thaw runs on a persistent thaw child that a two step
  refreeze promotes to the next baseline version; discard and baseline rollback; tamper repair of the boot entries, baseline integrity sealing, host-volume exhaustion
  handling; engine and agent state on the host volume behind junctions. Report: new optional `boot` object and report-only errors `host_volume_low_space`,
  `boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active`. Design and power-loss analysis:
  `docs/native-protection/VHDX_PROVIDER_DESIGN.md`; contract: `VHDX_PROVIDER_CONTRACT.md`. Verified over fakes only; the real bcdedit, VirtDisk differencing, diskpart and
  junction calls are pending lab verification.
- **`dmsfreeze vhdx provision|status`.** Builds the layout around an existing baseline from a Windows that is not booted from it (move to `base-v1.vhdx`, offline
  `VirtualDiskExpandOnMount = 4` and state junctions, first frozen child, three boot entries, control, default entry, 10 s menu with the service OS kept as the recovery
  path), `--dry-run`, `--undo`, idempotent and resumable after a power loss. See `docs/native-protection/PROVISIONING.md`.
- **Provider catalog.** `ProviderCatalog` is the single source of provider ids, display names, `auto` order and stability; hard-coded `uwf`/`native` checks in the engine
  became provider behaviours (no behaviour change). `vhdx` and `recovery` are registered; `recovery` is a stub (`not_implemented`). New provider reasons `not_implemented`,
  `experimental_disabled`, `boot_environment_not_ready`.
- Engine: new provider hook `MaintainAsync` (called after provider start and by the verification loop) and `pending_restart.immediate` for provider-requested restarts
  (still behind the reboot-loop guard). The BCD store gains `/timeout`. No driver is needed for this provider; the release builds without `-DriverPackage`.

## [0.3.4] - Unreleased

- Bundles driver 0.3.3-phase6: the disk overlay encrypts with the driver's own IEEE 1619 XTS over dispatch-level AES-ECB when CNG's XTS-AES is not
  usable at dispatch level in the kernel (seen on the lab VM), so a system volume can have an encrypted disk overlay.
- Agent side (agent 1.5.1): the engine install, the "changes discarded" notice and the agent-uninstall guard now ask whether the **system volume** is
  frozen, not whether any volume is. A frozen data volume (D:, E:) no longer blocks an engine upgrade.

## [0.3.3] - Unreleased

- **Fixed: a persistent space stayed blank.** A VHDX left by an interrupted earlier attempt was attached but never formatted (only files created in that run
  were formatted), so it could not be mounted at start (status `error`, seen on the lab VM). Formatting now applies to every attached state or persistent
  space disk that is RAW, at provisioning and at engine start, and it never touches a disk that has a partition table.

- **Driver upgrade.** A bundled driver (`driver\driver.json` version) that is NEWER than the installed one (the running driver's `DriverVersion` from `GET_STATUS`, else the
  version recorded in `HKLM\SOFTWARE\DMS\Freeze\NativeProvider\DriverVersionInstalled`) is staged with `pnputil /add-driver <inf> /install` at engine start and before a
  configuration is applied. Only numeric `major.minor.patch` is compared (the `-phase6` suffix is ignored); equal, older or unknown versions never install anything (no downgrade, no
  guessing). Never while the system volume is frozen in this session (driver store and service key would be reverted): the report then carries the warning `driver_update_pending`
  ("thaw the system volume to update the driver"). Refused when the bundled protocol is lower than the layouts in use (3) or than the installed driver's. After staging: `restart_required`,
  `providers[native].details.driver_update = {installed, bundled, staged: true}`, and `DriverVersionStaged` (cleared when the running driver reaches it). New details:
  `driver_version_installed`, `driver_version_bundled`, `driver_update_pending`. A failing pnputil is a step in the result, never a failed configuration and never recorded as staged.
- Cluster protection (`FSCTL_MARK_HANDLE`) also tries a volume handle in `MARK_HANDLE_INFO`, the `SeManageVolumePrivilege` and a read/write mask (still best effort, see 0.3.2).

## [0.3.2] - Unreleased

- Cluster protection is best effort: `FSCTL_MARK_HANDLE` failed with `ERROR_ACCESS_DENIED` for `control.bin` with every access mask on the lab VM. Provisioning goes on; the step `protect_clusters`
  says "N of M file(s); relying on defragmentation off and the extent check at start (<error>)". Test: a fake that throws from `ProtectClusters`.

## [0.3.1] - Unreleased

- Fixed: `CreateVirtualDisk` failed with `ERROR_ACCESS_DENIED` for a fixed VHDX. A VHDX needs `CREATE_VIRTUAL_DISK_PARAMETERS` version 2 (256 byte block, `MaximumSize` at 24) and
  `VIRTUAL_DISK_ACCESS_NONE`; every `OpenVirtualDisk` uses `OPEN_VIRTUAL_DISK_PARAMETERS` version 2 (`GetInfoOnly` at 4) with mask NONE. Test pins the block layouts.

## [0.3.0] - Unreleased

Phase 6, engine side: native protection of the system volume, a disk overlay, persistent spaces and the next-boot mode in the driver's control
block (driver protocol 3). The contract is `docs/PHASE6_DESIGN.md`; the kernel side is the driver 0.3.0-phase6.

- **Protocol 3 client.** The 512 byte `DMSFZ_VOLUME_STATUS` (list of 8200 bytes) is parsed at pinned offsets; `IOCTL_DMSFZ_SET_NEXT_STATE`
  (`0x8F5AA040`, 416 byte input) is called with a read back of the volume status; the driver's capabilities (`disk_overlay`, `system_volume`,
  `pass_through_ranges`, `control_block`, `overlay_encryption`) are reported. A protocol 2 driver is still accepted for secondary volumes (legacy
  `Volumes` DWORD, RAM overlay); the system volume, a disk overlay and persistent spaces are refused with `details.reason = driver_lacks_capability`
  unless the driver has the capability. The control device does not exist before a volume is filtered, so the last capabilities seen are cached in
  `HKLM\SOFTWARE\DMS\Freeze\NativeProvider` (`DriverProtocol`, `DriverCapabilities`; written from `driver.json` by the install of the package).
- **Persistent area** (`<volume>\DMSFreeze\`, hidden + system, SYSTEM/Administrators): `control.bin` (1 MiB, zero filled, first record written by the engine
  through the file), `overlay.bin` (disk overlay), `state.vhdx` (fixed 256 MiB), `spaces\<id>.vhdx`. Created only while the volume is thawed, full valid data
  length (`SetFileValidData` with `SeManageVolumePrivilege`, zero fill as the fallback), never sparse or compressed, clusters protected with
  `FSCTL_MARK_HANDLE` while the engine holds the handles, extents from `FSCTL_GET_RETRIEVAL_POINTERS`, layout blob with CRC32C published to
  `Parameters\Layout` only after the files hold a valid control block; the legacy `Volumes` value of the volume is removed. Extents are re-read at every
  start: a file that moved is `layout_moved` (critical) and the volume is not frozen again until a thawed session rebuilds the layout.
- **Modes through the control block.** For a volume with a layout the next boot's mode is `SET_NEXT_STATE` (or, when the driver does not run that layout,
  a write through `control.bin`): thawed restarts is mode 3 with a count, maintenance/locked/audit/emergency set the control flags. A thaw is always possible.
  The DRIVER counts thaw-N boots now; the engine adopts the driver's remaining count at a new boot (never counting those boots itself) and re-freezes
  bookkeeping-wise when the driver reports "frozen next". Volumes without a layout are counted by the engine as before.
- **System volume (C:).** Preparation in a thawed session: paging file moved to an unprotected volume (else disabled), hibernation off, Fast Startup off,
  System Restore off for the volume, the scheduled defragmentation task disabled, no dedicated dump file on it, driver `Start` = 0, the agent service
  `DependOnService` = `DmsFreeze`, the state space created. Freezing is refused with `invalid_request`, `details.reason = system_volume_not_ready` (and
  `details.readiness`) until the CURRENT session is ready (paging file actually in use, `hiberfil.sys`, ...) and the state migration is finished.
- **State space.** `state.vhdx` is attached (VirtDisk, permanent lifetime) by the service before it creates its log directory or opens any state, and
  mounted at `C:\ProgramData\DMS\Persist`; the engine's four directories and the agent's `Agent\state` move there behind directory junctions (copy while
  running, swap at the next start in a thawed session only). If it cannot be attached the engine fails closed: `state_space_unavailable` (critical),
  every change refused.
- **Persistent spaces.** `persistent_spaces` of the rule (`id`, `label`, `size_mb` 64 to 1048576, `drive_letter`, `hidden`, `host_volume`) create and delete fixed VHDX files
  (thawed only: `state_conflict`, `details.reason = persistent_space_requires_thawed`; the same list again is accepted while frozen); they are attached at every start.
- **Disk overlay** (`overlay.type = disk`) when the driver has `disk_overlay` (encrypted by the driver; the budget is the size of `overlay.bin`);
  RAM stays the default of secondary volumes, disk the default of the system volume (4096 MiB).
- **Removing native protection** (`volumes[].remove_layout` with `protect=false`, thawed session): control block thawed, layout deleted, driver back to demand start,
  agent dependency removed; `control.bin` and `overlay.bin` are deleted at the next start, when the driver no longer reports the layout. The state space, the junctions and the spaces stay.
- **Report additions** (all optional): `volumes[]`: `is_system`, `overlay_type`, `session_mode`, `next_mode`, `thaw_restarts_remaining`, `control_status`, `overlay_encrypted`,
  `pass_through_mb`, `layout_valid`; `providers[native].details`: `boot_start`, `system_volume_supported`, `overlay_types`, `system_volume_readiness`, `state_space`;
  `persistent_spaces[]` (+ `host_volume`, `kind` = `user` or `state`); report errors `layout_moved`, `state_space_unavailable`.
- `build-release.ps1` writes `capabilities` into `driver\driver.json` from the `DMSFZ_CAP_*` defines of the driver header, and describes a `.sys` built from older
  sources as the protocol 2 driver it is. The installer records the driver's capabilities with `-InstallDriver`; the uninstaller refuses a frozen control block, removes the
  agent dependency and never deletes through a junction.
- The Phase 5 refusals `system_volume_not_supported` and `overlay_type_not_supported` are replaced by `driver_lacks_capability`; an exclusion of the engine's own
  directories on a natively protected system volume is satisfied by the state space, preset exclusions on a protected volume are warnings (explicit ones still refuse).

## [0.2.3] - Unreleased

- Fixed: a frozen volume was reported as `driver_filter_without_driver` (critical, display status `error`) although the driver was installed and
  running: every volume that lists the filter was put in `dangling_filter_volumes`. A filter entry now counts as dangling only while the driver is
  definitely not installed, the rule `RepairAsync` already used (so the heal never removed a working filter). Seen on the lab VM with 0.2.2.

First complete dashboard-driven cycle on the lab VM (0.2.2): engine upgrade, `set_mode frozen` (driver installed by the engine, filter attached,
1024 MiB RAM overlay), restart from the dashboard, writes absorbed by the overlay, restart, E: restored byte for byte (SHA-256 identical, the
session's file gone). `TEST_RESULTS.md` section "Kernel driver" has the details.

## [0.2.2] - Unreleased

Fixes from the first dashboard-driven freeze on the lab VM (0.2.1 took the protected volume offline at the restart).

- **Fixed (critical): a volume could be taken offline.** The engine's own overlay settings were written under `Services\DmsFreezeFlt\Parameters`, which created the driver's service key
  without a service. The provider took that key for "driver installed", skipped `pnputil` and appended `DmsFreezeFlt` to a volume's `UpperFilters` with no driver behind it: the volume
  failed to start (problem code 32) after the restart. Now:
  - "installed" means the service control manager knows the service, it is a kernel driver and its binary exists (never a registry key);
  - the engine's settings (budget, thresholds) live in `HKLM\SOFTWARE\DMS\Freeze\NativeProvider` (the old location is read as a fallback, never written);
  - protecting verifies or installs the driver, re-verifies, and only then appends the filter and writes the values; otherwise `provider_unavailable`
    (`details.reason = "driver_not_installed"`) and nothing is changed (`set_mode frozen` included);
  - a filter entry without a driver is reported (`driver_filter_without_driver`, critical, also by the read-only probe) and the engine removes only its own entry
    at start and before applying a configuration (event `driver_filter_removed`);
  - `uninstall-engine.ps1` removes the filter entries from every volume device before it deletes the package, and refuses when it cannot; an engine upgrade never touches the driver.
- **Fixed: a thaw is always possible.** `set_mode thawed`, `thawed_restarts` and a `configure` where nothing is protected no longer fail with `driver_not_installed`: without the
  native driver nothing is protected now or next session, so the engine serves the request as a verified no-op (removes leftover volume values, heals the filter entries).

## [0.2.1] - Unreleased

First release run end to end on a lab VM (Windows 11 Education build 26300, test signing on) through the dashboard, agent and engine.

- Fixed: a drive letter never resolved to its volume device, so `configure`/`set_mode` with the native provider failed with
  `invalid_request` ("no volume device was found"). The physical device object name was read with the SetupAPI property code
  (`SPDRP_*`, 0x0E) instead of the CfgMgr one (`CM_DRP_PHYSICAL_DEVICE_OBJECT_NAME`, 0x0F). A test now pins both codes.
- The test-signing certificate is an end-entity code-signing certificate (`CA:FALSE`); `pnputil` refused the earlier CA certificate
  (`TRUST_E_BASIC_CONSTRAINTS`). See `driver/BUILD.md` section 3.

## [0.2.0] - Unreleased

Engine side of the Phase 5 native provider. Verified against fakes only; the driver has never been loaded on a machine.

- Native provider: real driver control client (protocol 2), per-device `UpperFilters` attach, `Parameters\Volumes` configuration with readback, refusals (system volume, paging/dump volume, disk overlay,
  exclusions on a protected volume), one shared RAM overlay budget, driver installation from a bundled package.
- Report (additive): `volumes[].instance_id|driver_state|overlay_max_mb|overlay_used_mb|overlay_status|writes_redirected|writes_failed|reads_served|last_error`; native `providers[].details`.
- `build-release.ps1 -DriverPackage`; `install-engine.ps1` copies `driver\` (and `-InstallDriver`); `uninstall-engine.ps1` removes the kernel parts only when nothing is configured (`-KeepDriver` to skip).
- Providers without exclusions no longer break `configure` (native + system volume engine state is durable).

## [0.1.0] - Unreleased

The foundation iteration, built on branch `feature/dms-freeze-foundation`. The code is written and covered by automated tests that use fakes. **Nothing has been validated on a protected
Windows machine or in a VM**, the dashboard was looked at in one browser engine only, and the kernel driver is a pass-through prototype that protects nothing. Results of the test runs are in `docs/TEST_RESULTS.md`. The list of limits is in `docs/KNOWN_LIMITATIONS.md`;
read it before relying on any item below.

### Added

#### Engine, client SDK and console (`src/`)

- Windows service `DmsFreeze` with a local API on the named pipe `\\.\pipe\dms-freeze-v1` (API version 1): `hello`, `get_status`, `set_mode`, `configure`, `begin_maintenance`, `update_maintenance`,
  `end_maintenance`, `get_events`, `ack_events`, `ack_recovery_key`, `recovery_challenge`, `recovery_redeem`, `set_local_password`, `diagnostics`, `schedule_restart`, `cancel_restart`, `commit_file`,
  `commit_registry` (`docs/api/LOCAL_ENGINE_API.md`).
- Modes `frozen`, `thawed`, `thawed_restarts` (1 to 50), `maintenance` with an engine-owned deadline, and `emergency_recovery` (only through a redeemed recovery code). Effective state is derived from
  provider read-back only.
- UWF provider: exact edition allow-list, CIM as the primary path and `uwfmgr.exe` as the fallback, feature install through DISM, overlay, exclusions with a deny-list and presets
  (`dms_agent_state`, `domain_trust`, `defender_definitions`), `PersistDomainSecretKey`, servicing mode (local API only), file and registry commit, UWF's safe restart, and a report of UWF's
  first-enable side effects.
- Native provider that detects the driver service only.
- Two-slot state files, an append-only event store, idempotency by `command_id`, restart scheduling with a reboot-loop guard, and a check that the engine's own directories are excluded in the current
  session (`state_not_durable`).
- Offline recovery codes (HMAC-SHA256, single use, 24-hour challenge, lockout after five failures for 15 minutes), a local console password (PBKDF2-SHA256), and a read-only probe for devices
  without the engine.
- Client SDK `Dms.Freeze.Client` (`FreezeEngineClient`, `ProtectionReportCollector`, typed exceptions).
- Console `dmsfreeze.exe`: `status`, `freeze`, `thaw`, `freeze-next`, `thaw-next`, `thaw-restarts`, `maintenance begin|end`, `restart`, `diagnostics`, `events`, `recovery challenge|redeem`,
  `password set`, `hello`, `version`.
- `installer/install-engine.ps1` and `installer/uninstall-engine.ps1` (the uninstaller refuses while the computer is protected), and `scripts/build-release.ps1`, which builds, tests and packages a
  self-contained `win-x64` release with `SHA256SUMS`.

#### Storage engine (`storage-engine/`)

- A portable C17 reference implementation of the block-level copy-on-write design: lazy block map, slot allocator, RAM and disk overlay backends, A/B control block with a fail-safe default of FROZEN,
  overlay exhaustion that never writes the baseline, and discard. Tests, an AddressSanitizer build, a `cl /kernel` compile check and a user-mode micro-benchmark run from `build.cmd`.
- The kernel driver is **not** part of this release. `driver/` holds the Phase 4 pass-through prototype (`DmsFreezeFlt.sys`, a WDM volume upper
  filter that sends every request down unchanged and protects nothing), its primitive driver package, `build.ps1` (WDK 10.0.26100 from NuGet, code
  analysis with the driver rules, PE checks for memory integrity, `InfVerif`, `Inf2Cat`, optional test signature) and guarded install, test and removal
  scripts for a disposable development VM. It has not been loaded on any machine (`driver/README.md`, `driver/BUILD.md`, `docs/DRIVER_DESIGN.md` 14a).

#### DMS server module (`backend/`)

- Data model: device protection state, protection events, protection commands, maintenance schedules, executions and blackout periods, engine releases, recovery operations; five permissions
  (`protection.view`, `.operate`, `.manage`, `.recovery`, `.releases`).
- REST API under `/api/v1/protection` (`docs/api/DMS_PROTECTION_API.md`), report ingestion from check-in, heartbeat and job results with `protection_ack`, display-status derivation, and engine release
  management with server-computed SHA-256 and signed download links.
- Commands with idempotency keys, superseding and expiry; approvals; recovery code responses; the local console password hash and its push; maintenance schedules with time zones and DST, blackout periods
  and waves (`dms:protection:dispatch-maintenance` every minute, `dms:protection:prune-events` daily); the `workstation_protection` policy rule with strict validation.
- Maintenance windows no longer request a user lock (`lock_users` defaults to false). Engine install and `POST /releases/{id}/deploy` accept `allow_downgrade` for a rollback.
- Twelve dashboard pages under `/admin/protection`, a review step before disruptive actions, a card on Device Detail, a warning on Job Detail, and a section and update log in `/admin/docs`. The
  engine-install form has the checkbox "Allow a rollback to an older release".
- AI integration limited to three fixed actions: refresh status, collect diagnostics and re-freeze; protection facts for the assistant; protection signals in the risk engine.
- `POST /api/v1/protection/devices/{deviceId}/recovery-key/forget` and "Forget stored key" in the Recovery code panel of the device page (`protection.recovery`, a reason of 5 to 500
  characters, audited; allowed only after the device offered a different key that was refused): the next key the engine delivers is stored as a first key. New server events `recovery_key_refused` and `recovery_key_forgotten`.

#### DMS agent (`agent/`)

- Handlers for `protection_set_mode`, `protection_configure`, `protection_status`, `protection_diagnostics`, `protection_maintenance`, `protection_maintenance_cancel`, `protection_engine_install`,
  `protection_engine_uninstall`, `protection_set_local_password`, `power_action`, `notify_users` and `wake_on_lan`; the maintenance orchestrator; a durable command journal; the `protection` report in
  every check-in; the `workstation_protection` rule inside `apply_policy`; the `protection_notice` on software, `run_command` and `update_agent` results while the session is protected.
- The neutral reboot-restore profile name `full_restore_fast`.

#### Deploy, CI and documentation

- `deploy/`: `FREEZE_DIR` (mounted read-only at `/var/www/freeze`) for the agent build; `-FreezeRoot` and `--freeze-root` in the agent build scripts; a Windows CI job `test-agent-and-engine`.
- This documentation set: contract, API references, architecture, security and threat models, driver and storage-engine design, guides, test plan and results, parity matrix, roadmap, limitations and the
  implementation status.

### Changed

- Check-in no longer hands out a job whose `expires_at` has passed.
- A failed job result with `error_code: state_conflict` is not retried and gets no legacy uninstall fallback.
- `uninstall_agent` is refused on a device that is protected in the current session, never deletes `C:\ProgramData\DMS\Freeze`, validates `install_dir` and `data_dir`, and removes named agent folders
  instead of the whole data directory.
- The agent package contains `Dms.Freeze.Client.dll` and `Dms.Freeze.Core.dll`, and the agent build needs the `freeze/` sources next to the `agent/` folder.
- The generic approval endpoints refuse protection approvals; the generic job endpoint refuses protection job types (`protection_job_type_reserved`).
- The `reboot_restore_mode` profile list shows `lab_fast`, `full_restore_fast` and `school_fast`. The retired name is still accepted as an alias.
- The existing `uwf` policy rule is unchanged. Its compliance is never used to judge protection.
- Existing backend test fixtures that created users without a role now grant a role (`backend/tests/Support/GrantsAdminRole.php`).
- A recovery key that differs from the stored one is accepted only from a request signed with the device's key. In an unsigned request it is refused and not acknowledged (the engine
  keeps offering it), and a critical event `recovery_key_refused` is recorded. Contract section 2.1 was amended (finding S-5).
- The Jobs page and Job Detail show no Re-run button for a protection job, and the server refuses such a re-run: the action is sent again from Workstation Protection (S-1).
- Pushing the same `workstation_protection` rule again to a protected device succeeds. `configure` plans the overlay first: an overlay type or size that already is what the next session
  uses is not sent to the provider, and a different one is refused up front with `state_conflict`, before Fast Startup, exclusions or servicing are touched (S-7).
- The review step, Recovery Management and the recovery response page say whether the requester may approve their own request (the Protection Settings option is off by default). The purpose
  label is "Emergency recovery (needs approval)" and the API's 202 message for it says "This purpose needs an approval. ..." (S-6).
- The general help of `dmsfreeze` says that every command that talks to the engine needs an elevated administrator prompt, and which commands ask for the console password (S-4).
- The dashboard was looked at in a browser (headless Edge, `docs/TEST_RESULTS.md` section 5.5) and these defects were fixed:
  - The pages grew wider than the window and squeezed the sidebar. The tab strip and wide tables now scroll inside their own boxes.
  - "Select all" in the device tables did nothing.
  - The pager of long lists overlapped itself. The lists now use a pager of their own.
  - On phones, long names ran off their cards and the recovery response ran past its box.
  - The note field of a recovery approval pushed its buttons onto other lines.
  - Buttons, labels and three panels were unreadable in the dark theme.
  - Device Detail showed "Schedule" instead of the schedule's name for a scheduled maintenance run.
  - On phones, Job Detail's heading overflowed for a long job type.

### Security

- A device is `protected` only when the provider has read the state back and confirmed it for the current boot session. A failed read is `unknown` or `error`, never `unprotected` by default.
- The pipe is open to SYSTEM and Administrators only, refuses remote clients, claims the pipe name first, limits frame sizes and times, and checks the caller's token on every request. A local console
  password (or a recovery session) is needed for state-changing commands from an administrator.
- Exclusions that would let system changes persist are refused (volume roots, `\Windows`, driver stores, autorun keys, hive files, `BOOTSTAT.DAT`, paging files). The domain secret is kept with
  `PersistDomainSecretKey`, not an exclusion. The engine's own directories are excluded first and read back, and recovery codes are refused (without being used up) while they are not durable.
- Recovery codes are single use, expire after 24 hours and lock after five failures. The server stores the recovery key encrypted, shows a response once, and records only the last three digits of a
  challenge. Secrets never go to logs, audit entries, events or API lists. Job Detail and `GET /api/v1/admin/jobs` show the console password hash of a job as `[redacted]`; the device still
  receives it in its signed job (`docs/IMPLEMENTATION_STATUS.md` S-2).
- A forged unsigned check-in can no longer replace a device's stored recovery key (S-5). A device without a registered request-signing key can still deliver a first key, and report state,
  without a signature (F-03). Device request-signing keys expired one year after enrollment and nothing renewed them (F-18, older than DMS Freeze). Fixed: each verified request renews the key, an expired key
  is logged or refused with the reason `signing_key_expired`, and `php artisan dms:device-keys:renew` gives one another year (audited).
- The server's exclusion check removes trailing dots and spaces from a path segment and refuses alternate data streams and names that look like 8.3 short names (S-3).
- Protection jobs are verified against the server's signature before they run, are refused under `DMS_SIGNATURE_BYPASS`, and a command signed for another device is refused (`E_WRONG_DEVICE`).
  Repeats are stopped by `command_id` idempotency, also after an agent restart.
- The agent withholds the engine's recovery key over plain `http` to another computer unless `DMS_ALLOW_INSECURE_RECOVERY_KEY=true`.
- Engine install requires `sha256` and `size_bytes`, checks both before unpacking, unpacks into an owner-only folder under Program Files, and refuses a lower version without `allow_downgrade`. Engine
  uninstall and `uninstall_agent` refuse while the device is protected.
- Engine uninstall and emergency recovery codes always need an approval; the requester may approve their own request unless the Protection Settings option that forbids it is on. The AI can
  propose only refresh status, collect diagnostics and a re-freeze, and the re-freeze needs a plan approval and a command approval. Protection job types, protection rules and freeze tooling
  are refused on every generic job, rollback and autonomy path.
- The maintenance deadline belongs to the engine: it returns the device to its prior mode for the next boot even if the agent or the server is gone. Restarts the agent starts wait at least 10 seconds,
  and a `force` in a job's restart request is ignored.

### Known limitations

See [`docs/KNOWN_LIMITATIONS.md`](docs/KNOWN_LIMITATIONS.md). The main ones: no validation on real hardware or in a VM, the kernel driver is a pass-through prototype that protects nothing, the modes `thawed_locked` and `audit_only` and
`lock_users` are refused, persistent spaces do not exist, a standalone engine cannot export its recovery secret, and a device without a registered request-signing key can still report state and
deliver a first recovery key without a signature; a device key expires after a year without a verified request (F-18). The code findings S-1 to S-7 were fixed at integration
(`docs/IMPLEMENTATION_STATUS.md`).
