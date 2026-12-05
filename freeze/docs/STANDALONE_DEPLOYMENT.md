# DMS Freeze - Standalone Deployment

**Checked against the code on 2026-11-28. Not yet checked against a real installation.** Standalone operation means the DMS Freeze engine and its local console run on a device with
**no DMS server and no DMS agent**. It is a design requirement (contract section 0: the engine must work with no DMS server). The engine, the console and the installer scripts exist, and every
command, file name and parameter in this guide was compared with them. Nothing here has been run on a protected machine: the installer scripts have never been executed, and there is no
Windows Enterprise, Education or IoT Enterprise machine or VM. In this build a standalone install has real gaps (sections 4 to 6): read them first.

Do not try this on the owner's development workstation (Windows 10 Pro; UWF is unavailable and the native provider does not exist).

## 1. When to use it

| Use standalone when | Do not use it when |
|---|---|
| A handful of lab or kiosk machines, no DMS server | You need scheduled maintenance, fleet reports, approvals or audit on a server |
| A site with no network path to a server | You want recovery codes computed by a help desk (the server holds the secret; in this build a standalone engine cannot export it) |
| Evaluation on a VM | You need hands-off Windows Update handling |

"Standalone" here is unrelated to the DMS server setting `DMS_STANDALONE_MODE`, which means a single-tenant DMS server.

## 2. What you get and what you do not

| Capability | Standalone |
|---|---|
| Freeze, thaw, thaw for N restarts, maintenance with a hard deadline | Yes, through the local console `dmsfreeze.exe` |
| Audit-only and thawed-locked modes | No. This build refuses them (`invalid_request`) |
| Emergency recovery | Only with a recovery code, which needs the engine's secret (see section 5) |
| Provider read-back; `effective_state` never claims `protected` without confirmation | Yes |
| Local console password | Yes (`dmsfreeze password set`) |
| Recovery codes | Not usable in practice in this build: the console cannot export the recovery secret (section 5) |
| Engine events and logs | Local only (`C:\ProgramData\DMS\Freeze\events`, `logs`) |
| Reports to a server, fleet status, approvals, audit chain, schedules, blackout periods, Wake-on-LAN | No. Those belong to the DMS Workstation Protection module. |
| Software and update deployment | Manual, inside a local maintenance session |
| Configuration beyond the defaults (other volumes, a disk overlay, extra exclusions) | Not from the console (section 4) |

## 3. Requirements

- A supported edition for the UWF provider: Windows 10 or 11 **Enterprise, Education or IoT Enterprise**. Pro, Pro Education and Home are not supported by UWF.
  See `WINDOWS_COMPATIBILITY.md`.
- An elevated administrator. Fast Startup off. The page file on an unprotected volume. Windows PowerShell 5.1.
- The release package `dms-freeze-<version>-win-x64.zip` built by `freeze\scripts\build-release.ps1` (`INSTALLATION_GUIDE.md` section 3.3), with its SHA-256 (`.zip.sha256`) from a trusted source.
  Verify the hash before unpacking: `Get-FileHash .\dms-freeze-0.1.0-win-x64.zip -Algorithm SHA256`. The package is self-contained: no .NET installation is needed on the device.
- A secure place, **off the device**, for the BitLocker recovery keys.

## 4. Install and first use

1. Verify the hash of the package. The package is not code-signed yet (no certificate exists), so the hash is the only integrity check. Unpack it.
2. In a thawed state, from an elevated Windows PowerShell prompt in the unpacked folder, run the installer script (full parameters in `INSTALLATION_GUIDE.md` section 3.2):
   ```
   powershell -ExecutionPolicy Bypass -File .\installer\install-engine.ps1 -AddToPath
   ```
   There is no installer parameter for the operating mode. The engine starts as `standalone`.
3. Confirm the service `DmsFreeze` is running (LocalSystem, automatic start): `Get-Service DmsFreeze`. Confirm `C:\ProgramData\DMS\Freeze` exists with `state`, `events`, `logs` and `secrets`,
   readable only by SYSTEM and Administrators. Open a new elevated prompt and run `dmsfreeze hello`. It prints the version, the API version, the install id and `operating mode standalone`.
4. Set the local console password: `dmsfreeze password set` (asks twice without echo; at least 8 characters; only a PBKDF2 hash is sent to the engine, which rejects hashes with fewer than 100,000
   iterations). With `--new-password-stdin` the new password is read from standard input.
5. Understand what the console can configure. **The console has no `configure` command.** `dmsfreeze freeze` on an engine that has never been configured uses a default configuration: provider
   `auto`, the system drive protected, the overlay left at the UWF defaults, and the default exclusion presets (`dms_agent_state`, plus `domain_trust` on a domain-joined device). The engine
   also excludes its own four directories. Other volumes, a disk overlay, extra exclusions or `initial_mode` need the DMS server, or a small custom client built on `Dms.Freeze.Client`
   (`ConfigureAsync`), run elevated. That is not a tested procedure.
6. Prepare the machine yourself. Only a `configure` request installs the UWF feature and turns Fast Startup off, and the console cannot send one:
   - Enable the Windows feature and restart: `dism /online /Enable-Feature /FeatureName:Client-UnifiedWriteFilter /All /NoRestart` (or Windows Features, "Unified Write Filter"). Without it
     `dmsfreeze freeze` fails with `provider_unavailable` (the provider reason is `feature_not_installed`; `dmsfreeze diagnostics` shows it).
   - Turn Fast Startup off: set `HiberbootEnabled` to 0 under `HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power`, then check that `dmsfreeze diagnostics` shows `[ok  ] fast_startup`.
7. Protect: `dmsfreeze freeze` requests the frozen mode and restarts the computer in 60 seconds (default). Options: `--restart now|if-no-users|none`, `--delay <seconds>` (0 to 3600), `--message <text>`,
   `--reason <text>`. `dmsfreeze freeze-next` requests it for the next restart and starts no restart. The engine adds its data-directory exclusions, protects the volume and enables the filter for the
   next session, and reads that back. After the restart verify with `dmsfreeze status` that `Protection (now)` is `protected`, `Restart required` is `no`,
   and that no `CRITICAL: [state_not_durable]` line is shown (`INSTALLATION_GUIDE.md` sections 4 and 5).

Every command that talks to the engine needs an elevated prompt, because the engine's pipe is closed to everybody else (`help` and `version` need nothing; `version` prints the console's own version). When a local console password is set, state-changing commands ask for it; `--password-stdin` reads it from
the first line of standard input; `--recovery-token <token>` uses a console session token from a recovery code.

## 5. The recovery secret

In managed mode the engine sends its 32-byte secret once to the DMS server and stops sending it when the server acknowledges. Standalone has no server, and **in this build you cannot export the secret**:

- The console never asks for the secret and never prints it (by design, so that it cannot end up in a terminal log).
- There is no export command and no offline tool that computes a response. The definition is in contract section 7 (`HMAC-SHA256(secret, "dmsfz-recovery-v1|" + challenge_digits + "|" + purpose)`, first
  8 bytes as an unsigned big-endian 64-bit integer, modulo 10^10, zero-padded to 10 digits; the test vector with secret bytes `0x00` to `0x1F`, challenge `123456789` and purpose `thaw_next_restart`
  gives `2687275063`). The only implementations are the engine's and the DMS server's.
- The engine's local API can return the key (`get_status` with `include_recovery_key`, for SYSTEM, or for an elevated administrator who gives the local password when one is set), and the SDK exposes it (`StatusRequest.IncludeRecoveryKey`).
  A custom program could use that. It is not a supported or tested procedure, and the program must not call `ack_recovery_key`, which makes the engine stop returning the key.

So `dmsfreeze recovery challenge <purpose>` works and shows a 9-digit challenge, but nobody can compute the response for a standalone device. Plan for R3 of `RECOVERY_GUIDE.md` (local administrator,
stop the engine, disable the filter) instead, and keep the local console password and the BitLocker keys safe.

## 6. Daily use

| Task | How |
|---|---|
| Check state | `dmsfreeze status` (add `--json` for the full report): requested mode, protection now, restart required, overlay use, exclusions, warnings |
| Keep a change | `dmsfreeze maintenance begin --minutes 120` (1 to 1440; restarts to thaw, default in 60 s; add `--restart none` to restart yourself), do the work, `dmsfreeze maintenance end` (restarts to freeze, default in 60 s), verify `protected` |
| Supervised change | `dmsfreeze thaw-restarts <n>` (1 to 50): thawed for n restarts, then frozen by itself. It restarts the computer in 60 seconds by default, with the same options as `thaw` |
| Thaw for good | `dmsfreeze thaw` (restarts to enter it); `dmsfreeze thaw-next` for the next restart only |
| Restart, or cancel one | `dmsfreeze restart [--delay <s>] [--if-no-users] [--message <t>]`, `dmsfreeze restart cancel` |
| Look at events and the log | `dmsfreeze events [--all] [--limit <n>]`, `dmsfreeze diagnostics [--lines <n>]` |
| Recover | `RECOVERY_GUIDE.md` |

Without a server, nothing orchestrates a maintenance session for you: the console restarts the computer when you begin and when you end (unless you say `--restart none`). The engine's deadline returns
the device to the mode it had before `maintenance begin`: a device that was frozen is protected again at the next boot, a device that was thawed stays thawed. When the deadline has passed (it is checked every 30
seconds) the engine also asks for a restart. If somebody is signed in it keeps asking every 15 seconds for up to 24 hours; when nobody is signed in it starts a restart with a 120-second countdown. The
restart-loop guard (more than four engine-requested restarts in 60 minutes) can drop that restart. A device that was already thawed when you began is not restarted at the start. `maintenance begin` is refused
(`state_conflict`) on an engine that never had a requested mode, and while another window is open (`maintenance_active`); `dmsfreeze freeze` and `thaw` are refused during a window (`maintenance_active`).

Console exit codes: 0 done, 1 refused by the engine, 2 wrong command line (also: a password is needed but cannot be asked for because standard input is redirected), 3 password or token rejected, or locked
out, 4 engine not reachable, 5 not elevated, 6 timed out (a change may still apply), 7 answer not understood, 70 unexpected failure, 130 cancelled with Ctrl+C.

### 6.1 Native protection of C: and persistent spaces (Phase 6; the console has no `configure` command)

A standalone engine can protect C: with the native driver only through a client of `Dms.Freeze.Client` (a `configure` request with `provider: "native"`, `volumes: [{"volume": "C:", "protect": true}]`, optionally `overlay` `{"type": "disk", "max_size_mb": 4096}` and `persistent_spaces`).
The first request prepares the machine (paging file off C:, hibernation, Fast Startup, System Restore and defragmentation off, a state space) and is refused with `system_volume_not_ready`; restart, then repeat it. After that `dmsfreeze freeze`, `thaw`, `thaw-restarts` and
`maintenance` work as for any other mode: the next boot's mode is kept in the driver's control block. Persistent spaces survive restores. Details and limits: `ADMINISTRATOR_GUIDE.md` section 6 and `KNOWN_LIMITATIONS.md` section 4a. None of it has run on a real machine yet.

## 7. Updates and monitoring

- Updates of Windows and applications: only in a maintenance session. UWF servicing mode is an alternative that needs every local account to have a password, but this build can set it only through the
  engine's local API (`configure` with `servicing_mode`), not from the console. Anything installed while protected is discarded at restart.
- Engine upgrades are also installed in a thawed or maintenance session (open issue C-9): run `install-engine.ps1 -Upgrade` from the new release folder.
- Monitoring is local: the engine event store and log directory, the UWF event logs (`Applications and Services Logs\Microsoft\Windows\UnifiedWriteFilter\Admin` and `Operational`) and the
  `uwfvol` entries in the System log (event IDs 1, 2, 3 for overlay warning, critical and back to normal). The engine's own log files are `C:\ProgramData\DMS\Freeze\logs\dmsfreeze-<yyyyMMdd>.log`
  (UTC date, 10 MB roll, 14 days). Warnings and errors also go to the Windows event log, Application, source `DMS Freeze`, because the installer registers that source.
- Back up your local console password and note where the BitLocker keys are kept. The engine data folder holds the engine's identity and (DPAPI-protected) secret; do not copy it between machines.

## 8. Many devices without a server

Group Policy, Intune or scripts can install standalone devices (the installer takes parameters and exit codes, section 3.2 of the installation guide), but none of that is integrated or tested here, and
the console cannot configure them beyond the defaults. If you need fleet control, install the DMS agent and move to managed mode (section 9).

## 9. Moving to managed mode

1. Install and enroll the DMS agent (existing process; use a protection-aware agent build). The agent collects the engine's report at every check-in and asks for the recovery key.
2. The engine switches `operating_mode` to `managed` the first time it receives a command that carries a `command_id`, which only the DMS server's jobs do.
3. The first report carries the recovery key until the server acknowledges it. The server stores it encrypted and acknowledges it (`protection_ack`); the engine then stops sending it. Over plain `http`
   to another computer the agent withholds the key (`KNOWN_LIMITATIONS.md` section 6): use `https`.
4. Apply a `workstation_protection` policy. It carries configuration only and will not change a mode that is already set.
5. The local console password stays valid. Push the server's password hash to replace it, if you want one password for the fleet.

## 10. Limits

- Everything in `KNOWN_LIMITATIONS.md` applies. Standalone adds: no server audit, no automated reports and no automated alerts, no configuration beyond the defaults from the console, and no usable offline
  recovery codes.
- The native driver is written but unproven (test-signed, never run on a real machine); Windows Pro devices can only be protected once it has passed the VM lab and is release-signed.
- Recovery depends on you keeping the console password and the BitLocker keys safe, and on R3 of the recovery guide.
