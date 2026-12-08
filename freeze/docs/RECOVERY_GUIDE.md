# DMS Freeze - Recovery Guide

**Checked against the code on 2026-11-28. Not yet executed.** The commands, parameters, paths and exit codes of the DMS Freeze engine, its console and its installer scripts in this guide were
compared with the code. No step has been executed: the project has no Windows Enterprise machine, no disposable VM and no driver. The Microsoft commands (`uwfmgr.exe`, `dism`, `manage-bde`,
`reg`) come from Microsoft documentation (cited), not from DMS code or tests. Each procedure must be run from scratch in the VM lab (test T-20 in `TEST_PLAN.md`) by someone who did not write it,
and corrected here, before anyone relies on it.

Do **not** run any command in this guide on the owner's development workstation. These procedures are for protected devices.

Who may use this guide: authorised administrators. On the server that means the `protection.recovery` permission. Engine uninstall,
emergency recovery, storage formatting and driver installation always need human approval.

## 1. What to use when

| Situation | Procedure |
|---|---|
| Keep changes from now on; the console or server works | R1 normal thaw |
| Console locked, local password forgotten | R2 recovery code `unlock_console_60m`, then R8 |
| Need the next restart thawed and the server is unreachable | R2 recovery code `thaw_next_restart` |
| The device is misbehaving because of protection, or the engine will not answer | R2 recovery code `emergency_recovery`, or R3 |
| Engine service dead, corrupt or removed | R3 then R4 |
| Overlay full, device sluggish | R7 |
| The server answers `recovery_key_unavailable` when you ask for a code | R9 |
| The device's events show `recovery_key_refused`, or the engine rejects a code from the server after the engine was reinstalled | R9 |
| Maintenance failed or hung | R5 |
| Domain trust lost after restarts | R10 |
| Windows will not start (native provider, future) | R11 |
| Anything else | R12 first, then escalate |

Before changing anything, collect diagnostics (R12). A recovery action discards evidence.

## 2. Facts to keep in mind

- UWF changes take effect at the **next restart**. `uwfmgr filter disable` "disables UWF protection for the next session after a system
  restart". Until the restart the device is still protected and still discarding changes.
- Everything written in the current protected session is discarded at that restart unless it was committed or excluded. If a change
  must be kept, commit it first (R3, step 2).
- Administrator rights are needed for every `uwfmgr` command that changes anything.
- The recovery secret lives on the device (DPAPI `LocalMachine`, under `C:\ProgramData\DMS\Freeze\secrets`) and, encrypted, on the DMS
  server. **Do not delete `C:\ProgramData\DMS\Freeze` until recovery is complete.** Deleting it makes recovery codes impossible.
- If BitLocker is on, have the recovery key before you start any Safe Mode or WinRE work.
- The engine reconciles the provider to its requested mode at every start, and checks it every 5 minutes while it runs. Disabling UWF behind a running engine's back is therefore undone within
  minutes, so either change the requested mode first (R2) or stop and disable the engine service first (R3).
- A hard power-off is safe for the baseline: nothing was written to it. It costs the contents of the overlay, by design.
- While the engine reports `state_not_durable` (one of its own directories is not excluded in the current session) it refuses recovery codes with `state_conflict`. The code is not consumed:
  restart once, then redeem it.
- The engine's own records: `dmsfreeze events` and the log files `C:\ProgramData\DMS\Freeze\logs\dmsfreeze-<yyyyMMdd>.log`.

## 3. Procedures

### R1 Normal thaw (not a recovery)

Use the DMS console (Workstation Protection, Protected Devices, "Thaw now (restart now)" or "Thaw on next restart"), the job `protection_set_mode`, or the local
console from an elevated prompt (`dmsfreeze thaw` restarts in 60 seconds; `dmsfreeze thaw-next` starts no restart). `status = success` means the next-session configuration was read back and verified, **not** that the device is thawed
now. Confirm `effective_state` after the restart.

### R2 Recovery code (offline, one time)

Purposes: `thaw_next_restart`, `unlock_console_60m`, `emergency_recovery`.

1. At the device, from an elevated prompt, request a challenge for the purpose: `dmsfreeze recovery challenge <purpose>` (for example `dmsfreeze recovery challenge emergency_recovery`).
   It shows 9 digits, for example `123-456-789`, and when the challenge expires. This command needs no password.
2. Read the challenge and the purpose to the help desk. The help desk **verifies who is asking and that the device is theirs** before
   going on.
3. In the DMS server: Workstation Protection, Recovery Management (or the device page), the recovery code form. Enter the device, the challenge, the purpose and a reason. The server computes the
   10-digit response and audits who asked. The response is shown once and is not stored. `emergency_recovery` needs your own password in the form; the code is then issued at once (audited). If the server answers `recovery_key_unavailable`, or the engine rejects the code after a reinstall, see R9.
4. Type the response at the device: `dmsfreeze recovery redeem <challenge> <code>` (add `--restart now` to restart in 60 seconds; the default is `none`). This command needs no password.
   For `unlock_console_60m` it prints a console session token, valid for 60 minutes, which replaces the password: `dmsfreeze <command> --recovery-token <token>`.
5. The challenge is single use and expires after 24 hours. Five wrong attempts lock the device's code entry for 15 minutes; wait.
6. Restart if the purpose requires it, and confirm `effective_state` (`dmsfreeze status`).

After `emergency_recovery`, the engine has protection disabled for the next boot. A used code cannot be used again. There is no command that rotates the recovery secret in this build: a new secret
exists only after the engine's data is removed and the engine is installed again (R9).

### R3 Emergency thaw without the engine (UWF provider)

Use when the engine does not answer or cannot be trusted and no recovery code can be used. Needs an elevated prompt on the device.

1. Stop the engine so it cannot undo your change at the next boot:
   ```
   sc.exe stop DmsFreeze
   sc.exe config DmsFreeze start= disabled
   ```
2. Optional: keep specific changes from this session. Microsoft documents `uwfmgr.exe file commit <file>` and
   `uwfmgr.exe registry commit <key> [<value>]` (administrator only); they write the changes from the overlay to the volume. Only
   commit what you intend to keep.
3. Disable the filter for the next session:
   ```
   uwfmgr.exe filter disable
   ```
4. Restart. If the overlay is full or nearly full, use UWF's own restart, which Microsoft documents as safe in that case:
   ```
   uwfmgr.exe filter restart
   ```
   (`uwfmgr.exe restart` is the form shown in the overlay-exhaustion page; both are listed as safe. Use whichever the device accepts.)
5. After the restart verify with `uwfmgr.exe get-config` that the filter is disabled for the current session, and note the result.
6. The same can be done through WMI (`UWF_Filter.Disable()` in `root\standardcimv2\embedded`).

Source: https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwfmgrexe

### R4 Stop and remove the engine

Preconditions: `protection_engine_uninstall` is refused (`state_conflict`) while any volume is protected in the current **or** next
session. So first thaw (R1, R2 or R3), restart, and confirm the volumes are no longer protected.

1. Normal route: run the `protection_engine_uninstall` job ("Uninstall engine"; it needs a reason and an approval), or run the uninstaller script from an elevated prompt:
   ```
   powershell -ExecutionPolicy Bypass -File "C:\Program Files\DMS Freeze\installer\uninstall-engine.ps1"
   ```
   That copy exists when the agent installed the engine. For an engine installed by hand use `.\installer\uninstall-engine.ps1` from the release folder (`install-engine.ps1` does not copy it, and the job
   fails with `install_failed` without it). Parameters: `-InstallDirectory`, `-RemoveData` (also deletes `C:\ProgramData\DMS\Freeze`, which makes recovery codes impossible), `-EngineUnreachableOverride`
   (only for an engine that cannot be reached at all; logged as event 9001), `-StopTimeoutSeconds`, `-WhatIf`. The script refuses with exit code 4 while protection is active in the current or next
   session, a maintenance window runs, a restart is pending, or the state cannot be read. Exit codes: 0 removed, 1 failed, 4 refused, 5 not elevated. It keeps the data folder unless `-RemoveData` is
   given, and it does not touch the write filter or the Windows settings that UWF changed.
2. Manual route when the installer fails:
   ```
   sc.exe stop DmsFreeze
   sc.exe delete DmsFreeze
   ```
   Then remove the program directory. Keep `C:\ProgramData\DMS\Freeze` until you are certain no recovery is needed, then delete it.
3. UWF is configured independently of the engine. To remove protection completely: `uwfmgr.exe filter disable`, restart, confirm it is
   off. Only then, optionally, remove the Windows feature (`dism /online /Disable-Feature /FeatureName:Client-UnifiedWriteFilter`,
   which needs a restart). Microsoft's warning: do not uninstall UWF while the filter is enabled (the warning on its HORM page names
   HORM; apply the same caution here).
4. Do **not** run `uninstall_agent` while any volume is protected. The agent refuses it (`state_conflict`) while a volume is protected in the current session, or when the engine is installed but its
   state cannot be read, and it no longer deletes `C:\ProgramData\DMS\Freeze` (`IMPLEMENTATION_STATUS.md` F-06, A-7). Thaw first anyway: the removal would be undone at the next restart.
5. The agent's watchdog task `DMSAgent-Watchdog` runs every two minutes and starts the agent service if it is not running. `uninstall_agent` deletes it since DMS 0.9.6;
   with an older agent, or when you remove the agent by hand, remove that task first (`schtasks.exe /Delete /TN DMSAgent-Watchdog /F`).
6. To take a PC out of DMS completely (protection, DMS apps and settings, the domain, the agent, the AD computer account), use "Remove from DMS and the domain" on the
   device page (`docs/runbooks/operations.md`).

### R5 Failed or hung maintenance

1. In the console open the device and read `protection.maintenance`: phase, `started_at`, `deadline_at`, `last_error`.
2. Cancel it from the server with "Cancel running maintenance" (`protection_maintenance_cancel`, `maintenance_id`). The prior mode is re-requested. At the device: `dmsfreeze maintenance end --outcome cancelled`
   (it restarts in 60 seconds; add `--restart none` to restart yourself).
3. The engine does this on its own at the deadline (`maintenance_deadline_enforced`), even if the agent or server is gone. It re-requests the prior mode for the **next boot**, and then restarts the
   computer according to the window's `on_deadline` policy. The deadline is checked every 30 seconds. By default, if somebody is signed in the engine keeps asking every 15 seconds for up to 24 hours; when
   nobody is signed in it starts a restart with a 120-second countdown. The restart-loop guard (more than four engine-requested restarts in 60 minutes) can drop the restart. Until that restart the current
   session stays thawed. Restart yourself if it is safe (`dmsfreeze restart`), and confirm `effective_state = protected`. The prior mode is what the device had before the window: a device that was thawed
   before it stays thawed.
4. If the engine does not answer, use R3.
5. A task that half-installed software needs a new maintenance session to repair or remove it.

### R6 Safe Mode and WinRE with the UWF provider

- Microsoft's UWF pages do not say whether UWF protects a Safe Mode session. **Not verified**; test it in the VM lab (X-11) and write the result
  here. Until then do not rely on Safe Mode either to bypass protection or to keep changes.
- No Microsoft-documented offline method to disable UWF was found (the only offline UWF procedure on the pages read concerns HORM, which
  DMS Freeze does not use). If Windows starts, use R3. If it does not, use ordinary Windows repair; protection is not the usual cause.
- Have the BitLocker recovery key ready before entering Safe Mode or WinRE on an encrypted device.

### R7 Overlay full or device sluggish (UWF provider)

Microsoft: when the overlay is close to full, writes fail with a not-enough-space error, the device "may become unresponsive and sluggish",
and a normal shutdown "can result in the device taking a long time, in some cases up to an hour or longer". Use `uwfmgr.exe restart` or
`uwfmgr.exe shutdown`, which are safe when the overlay is full. Windows 10 19H1 and later restart automatically when the maximum size is
exceeded. The engine's own restarts (`dmsfreeze restart` and the ones it schedules) already use the write filter's safe restart when the overlay is at its critical level or full. After the restart check the overlay size and the exclusions that grew it; raise the maximum or move work to an unprotected volume.
https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwfoverlay

### R8 Local console password forgotten

1. R2 with `unlock_console_60m`.
2. Within the 60 minutes set a new password from the local console with the session token that `dmsfreeze recovery redeem` printed: `dmsfreeze password set --recovery-token <token>` (type the new password twice),
   or send `protection_set_local_password` ("Push console password", a PBKDF2 hash) from the server.
3. Confirm the old password no longer works.

### R9 Recovery secret or server data lost

- If the engine data is intact on the device but the server lost the secret, codes cannot be computed, and a reinstall that keeps the data folder does not help: the engine never sends an acknowledged
  key again. Use R3 with local Administrator rights to thaw the device. To get a new secret, remove the engine together with its data (R4, `uninstall-engine.ps1 -RemoveData`), install the engine again,
  and let its first report deliver the new key to the server. Removing the data also removes the engine's identity, events and local password. The server stores that key at once when it has no key for
  the device. When it still holds an old one (for example one it can no longer decrypt), the next bullet applies.
- **A device that does not sign its requests gets its new key refused after the reinstall.** The server replaces a stored key only when the report that carries the new one arrives in a request signed with
  the device's registered request-signing key (the current agent signs; the server records `recovery_key_rotated`). From a device that does not sign (an agent enrolled without a registered signing key, or one whose key expired after a year without a verified request, F-18 in `KNOWN_LIMITATIONS.md`; renew such a key with `php artisan dms:device-keys:renew <device id>` first, then the device's next signed report replaces the key without the steps below) the
  server refuses a different key: the stored key stays, `protection_ack.recovery_key_id` stays empty so the engine keeps sending the new key, and the device's events show a critical `recovery_key_refused` with
  the new and the stored key id. Meanwhile the engine rejects every code that the server computes from the old key, and each rejected code counts as a failed attempt (five lock code entry for 15 minutes). To fix it:
  1. Open the `recovery_key_refused` event (Protection Events, or the device page) and confirm that the reinstall was yours or was agreed. A forged check-in looks the same.
  2. On the device page (`/admin/protection/devices/{id}`), open "Forget stored key" in the Recovery code panel, give a reason (5 to 500 characters) and confirm. Or call
     `POST /api/v1/protection/devices/{deviceId}/recovery-key/forget` with `{"reason": "..."}`. Both need `protection.recovery`, and both are audited. The panel appears, and the server allows it, only
     after such a refusal (otherwise `409 no_refused_recovery_key`): the engine sends a key only until the server acknowledges it, so forgetting a key the engine already delivered would leave the device
     without one. Do it while the device is online and checking in, so that the engine's own report is the next one: until a key is stored, the server accepts the first key it receives.
  3. The next report stores the key the engine is still offering, as a first key. Check that the device page shows the new key id, then ask for a code again. Until then the server answers
     `recovery_key_unavailable`.
- Back up the server database and application key **separately**. The encrypted recovery secrets are useless without the application key.
- If the server answers `recovery_key_unavailable`, it never received the device's key. The usual cause is an agent that withholds the key because the server address is plain `http` to another
  computer (the report then carries a warning `internal_error`). Use `https`, or set `DMS_ALLOW_INSECURE_RECOVERY_KEY=true` on the agent on a closed network. The engine keeps the key and sends it with
  each report until the server acknowledges it. Another cause is a device that was enrolled again after the engine was installed: enrollment creates a new device record,
  and the engine never sends a key that the old record already acknowledged. The agent enrolls again by itself when its check-in gets a 404 (for example after the
  device was deleted in DMS) and an enrollment token is still configured. Remove the engine with its data and install it again (R4) to make a new key, which the new
  record then stores. `recovery_key_unreadable` means the stored key cannot be decrypted because the application key changed.
- In standalone installations there is no way to export the secret in this build (`STANDALONE_DEPLOYMENT.md` section 5), so R3 is the recovery path.

### R10 Domain trust lost after restarts

Symptom: domain logons fail or the secure channel is broken after one or more restarts of a protected, domain-joined device.

1. Thaw (R1, R2 or R3) so repairs can persist.
2. From an elevated prompt: `Test-ComputerSecureChannel -Repair -Credential <domain admin>`, or rejoin the domain.
3. Prevent a repeat: keep the UWF setting `PersistDomainSecretKey` on (its documented default is true), and confirm the `domain_trust` preset is active.
   Do not add `HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC` as an exclusion; Microsoft says not to. The documented alternative is disabling
   machine-account password changes (`DisablePasswordChange = 1` under `HKLM\SYSTEM\CurrentControlSet\Services\Netlogon\Parameters`, or
   `RefusePasswordChange` on domain controllers), with the security trade-off Microsoft describes.
4. Re-protect and run the domain-joined restart test (T-10) again.

Sources: https://learn.microsoft.com/en-us/troubleshoot/windows-server/windows-security/disable-machine-account-password ,
https://learn.microsoft.com/en-us/windows/client-management/mdm/unifiedwritefilter-csp

### R11 Native provider (driver protocol 3 written, never run: these steps are unproven)

The protecting driver (`DmsFreezeFlt`, protocol 3) exists but has never run on a real Windows volume stack; when the **system volume** is frozen it is a boot-start filter, so a fault in it can stop Windows from starting. The VM lab steps for the test filter are in `freeze/driver/BUILD.md` section 7. This is the offline removal when Windows will not start, to be proved in the lab (the exact commands are in R11a). Microsoft's own boot-failure guidance for stop code 0x7B is to delete non-Microsoft lower and upper filter entries.
boot-failure guidance for stop code 0x7B is to delete non-Microsoft lower and upper filter entries under the class key.

1. Have the BitLocker recovery key. Boot the Windows Recovery Environment (Shift+Restart, recovery media, or after two failed starts).
2. Unlock the volume: `manage-bde -unlock <drive>: -recoverypassword <48-digit key>`.
3. Load the offline SYSTEM hive: `reg load HKLM\OFFLINE <drive>:\Windows\System32\config\SYSTEM`.
4. Under `HKLM\OFFLINE\ControlSet001\Control\Class\{71A27CDD-812A-11D0-BEC7-08002BE2092F}` edit the `UpperFilters` multi-string value and
   remove the driver's service name (leave every other entry). Drive letters in WinRE can differ from Windows; confirm which volume is the
   Windows volume first.
5. Set `HKLM\OFFLINE\ControlSet001\Services\<driver service>\Start` to `4` (disabled).
6. `reg unload HKLM\OFFLINE`, then restart.
7. Alternative for a driver in the driver store: `DISM /Image:<drive>:\ /Remove-Driver /Driver:<oemNN.inf>`. Microsoft warns that removing a
   boot-critical driver package can make the image unbootable.
8. **Safe Mode:** unless the driver is listed under `SafeBoot\Minimal` it is not loaded in Safe Mode, so the system volume is unprotected there
   and the driver can be removed from a Safe Mode session. This is a design decision still open (OQ-D2 in `DRIVER_DESIGN.md`).

#### R11a Exact commands from the Windows Recovery Environment (remove `DmsFreezeFlt` offline)

The filter is attached by a **device-specific** `UpperFilters` value on the protected volume's device (not by the class key). The engine writes it; the
lab scripts write it too. Remove the name from every volume that lists it **first**, because a volume whose `UpperFilters` names a service that does not
start can itself fail to start (`INACCESSIBLE_BOOT_DEVICE`); setting the service to disabled is the second, additional step. In WinRE (command prompt):

```
:: 1. find the Windows volume (letters in WinRE differ) and unlock it if BitLocker is on
diskpart
  list volume
  exit
manage-bde -unlock D: -recoverypassword <48-digit recovery key>

:: 2. load the offline SYSTEM hive
reg load HKLM\OFFLINE D:\Windows\System32\config\SYSTEM

:: 3. which control set is current? (Select\Current = 1 means ControlSet001)
reg query HKLM\OFFLINE\Select /v Current

:: 4. list every volume device that names the filter
reg query HKLM\OFFLINE\ControlSet001\Enum\STORAGE\Volume /s /v UpperFilters

:: 5. for each instance that lists DmsFreezeFlt: show it, then write back the list WITHOUT it
reg query "HKLM\OFFLINE\ControlSet001\Enum\STORAGE\Volume\<instance id>" /v UpperFilters
reg add "HKLM\OFFLINE\ControlSet001\Enum\STORAGE\Volume\<instance id>" /v UpperFilters /t REG_MULTI_SZ /d "<other filter 1>\0<other filter 2>" /f
::    when DmsFreezeFlt was the only entry, delete the value instead:
reg delete "HKLM\OFFLINE\ControlSet001\Enum\STORAGE\Volume\<instance id>" /v UpperFilters /f

:: 6. disable the service (boot start -> disabled)
reg add HKLM\OFFLINE\ControlSet001\Services\DmsFreezeFlt /v Start /t REG_DWORD /d 4 /f

:: 7. optional, so a later start of the driver does not pick the layout up again
reg delete HKLM\OFFLINE\ControlSet001\Services\DmsFreezeFlt\Parameters\Layout /f

:: 8. unload and restart
reg unload HKLM\OFFLINE
wpeutil reboot
```

Notes: the `<instance id>` is the key name under `Enum\STORAGE\Volume` (for example `{GUID}#0000000000100000`); `reg add ... /d "a\0b"` separates the multi-string
entries with `\0`. If the machine also has a `CurrentControlSet` other than 1, repeat for it (`reg query HKLM\OFFLINE` lists `ControlSet00N`). A system volume that
was frozen in its last session comes up with everything written in that session gone (that is the product working, not damage); the control block
(`C:\DMSFreeze\control.bin`) still says "frozen" and nothing re-freezes the volume while the filter is gone. When Windows is back, let the engine
(or `scripts\Remove-TestFilter.ps1` in a lab VM) remove the package properly; do not re-enable `Start` by hand. From Safe Mode (the filter never attaches there) the same
values can be edited with `regedit` or `reg add` against the live `HKLM\SYSTEM\CurrentControlSet`, and `sc config DmsFreezeFlt start= disabled` works there too.
**Last resort:** the snapshot (VM) or `DISM /Image:D:\ /Remove-Driver /Driver:<oemNN.inf>` (R11 step 7).
Sources: https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/windows-recovery-environment--windows-re--technical-reference ,
https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/manage-bde-unlock ,
https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/reg-load ,
https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/add-and-remove-drivers-to-an-offline-windows-image ,
https://learn.microsoft.com/en-us/troubleshoot/windows-client/performance/windows-boot-issues-troubleshooting

Not documented by Microsoft as one procedure and therefore **not verified**: loading an offline SYSTEM hive from WinRE for a BitLocker volume
exactly as above, and the exact Safe Mode interplay. They are part of test T-20.

For the UWF provider no Microsoft-documented offline method to disable UWF was found; use R3 from a running Windows, or ordinary Windows
repair if Windows will not start.

### R12 Diagnostics to collect before acting

1. `protection_diagnostics` from the server ("Collect diagnostics": preflight checks, events, engine log tail), or at the device `dmsfreeze diagnostics`, `dmsfreeze events --all` and `dmsfreeze status --json`.
   The engine log files are in `C:\ProgramData\DMS\Freeze\logs`.
2. `uwfmgr.exe get-config` output.
3. Event logs: `Applications and Services Logs\Microsoft\Windows\UnifiedWriteFilter\Admin` and `Operational`, and `uwfvol` events in the System log
   (overlay IDs 1 warning, 2 critical, 3 back to normal).
4. The latest protection report JSON.
5. The date, the device name, and what was tried.

## 4. Do not

- Delete `C:\ProgramData\DMS\Freeze` while any volume is protected, or before recovery is finished.
- Edit the engine state files by hand.
- Run `dism /Disable-Feature` for UWF while the filter is enabled.
- Run `uninstall_agent` on a protected device.
- Exclude `bootstat.dat`, hive files, a volume root, `\Windows`, `\Windows\System32` or paging files to "fix" something. Microsoft documents
  stop error 0x7E for `bootstat.dat`.
- Disable Fast Startup by `powercfg /h off` alone and assume it is off; set `HiberbootEnabled` to 0 and verify.

## 5. After recovery

1. Confirm `effective_state` and `restart_required` in the console, and that the provider read-back agrees.
2. Re-enable protection deliberately (`frozen` with a restart) and wait for `protected`.
3. If `emergency_recovery` was used, note that this build has no command to rotate the recovery secret (R9 describes how to get a new one).
4. Check that every step was audited on the server and that the device's events were delivered.
5. Write down anything in this guide that was wrong or unclear and fix the guide.
