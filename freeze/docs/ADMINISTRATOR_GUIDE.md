# DMS Freeze - Administrator Guide

**Checked against the code on 2026-11-28. Not yet checked against a real installation.** This guide describes the Workstation Protection module of DMS and the local console
(`dmsfreeze.exe`). Page names, button labels, commands and fields were compared with the dashboard views, the REST API, the console and the agent. Nothing has been used on a protected
device yet.

## 1. What DMS Freeze does and does not do

- With protection on, every change made to a protected volume (software, settings, files) is discarded at the next restart. The volume
  returns to the state it had when it was frozen.
- It **is not** a replacement for antivirus, EDR or backups. Malware that runs in a session is removed by a restart only if it lived on a
  protected volume. Anything on an unprotected volume, removable media, a network share, firmware or the boot sector is out of reach
  (`KNOWN_LIMITATIONS.md`).
- The engine runs on the device and keeps protecting it when the DMS server, the network or the DMS agent is unavailable.
- A device is shown as **Protected** only when the protection provider on the device has read the state back and confirmed it for the current
  session. A device whose state cannot be read is Unknown or Error, never assumed unprotected or protected.

## 2. Modes and states

### 2.1 Requested mode (what you asked for)

| Mode | Meaning |
|---|---|
| `frozen` | Protected volumes return to baseline at every restart |
| `thawed` | Changes are permanent |
| `thawed_locked` | Thawed, with ordinary non-administrator interactive use restricted |
| `thawed_restarts` | Thawed for the next N boots, then frozen automatically. After the command, boots 1 to N are thawed and boot N+1 is frozen. |
| `maintenance` | An engine-tracked thawed session with a hard deadline |
| `audit_only` | No write redirection; protection-relevant changes are recorded as events |
| `emergency_recovery` | Entered only through a recovery code or a signed recovery command; protection is off for the next boot |

"Freeze on next restart" is `frozen` with restart `none`. "Freeze now" is `frozen` with restart `now`. The same applies to thaw.

The current engine build refuses `thawed_locked` and `audit_only` (`invalid_request`: it has no session restrictor and no change auditor). The dashboard shows them disabled.
`emergency_recovery` cannot be requested with a mode change: it is entered only by redeeming a recovery code. `maintenance` is entered by a maintenance session (section 5).

### 2.2 Effective state (what is true now, for this boot only)

`protected`, `unprotected`, `partial`, `maintenance`, `error`, `unsupported`, `unknown`. `restart_required` is true when the current session
differs from what is configured for the next one; `pending` says what the next boot will apply.

### 2.3 Status shown in the console

The server derives one label from the report, first match wins:

| Order | Condition | Label |
|---|---|---|
| 1 | Last seen longer ago than `protection.offline_after_minutes` (default 15) | Offline |
| 2 | No protection report ever received | Unknown |
| 3 | Effective state `unsupported` | Unsupported |
| 4 | Effective state `error`, or any critical report error | Error |
| 5 | Effective state `maintenance` | Maintenance |
| 6 | `restart_required` true | Pending restart |
| 7 | Effective state `protected` | Protected |
| 8 | Effective state `unprotected` | Unprotected |
| 9 | Effective state `partial` | Error |
| 10 | Anything else | Unknown |

A device that says `protected` but is Offline is shown as Offline: the last known state may be stale.

## 3. Roles

| Permission | Allows |
|---|---|
| `protection.view` | See all Workstation Protection pages |
| `protection.operate` | Freeze, thaw, restart, power actions, notifications, status, diagnostics, Wake-on-LAN, cancel running maintenance |
| `protection.manage` | Policies, volumes, overlay, exclusions, maintenance ("Start maintenance now" and schedules), blackout periods, settings, the console password |
| `protection.recovery` | Recovery codes, emergency recovery, engine uninstall |
| `protection.releases` | Engine releases, engine deploy and update |

`super-admin` has all of them. Every change writes an audit entry. Engine uninstall and emergency recovery always need an approval from a user with `protection.recovery`. By default the requester can approve their own request; tick the Protection Settings option "The person who asks for an uninstall or an emergency recovery code cannot approve their own request" (`protection.approvals.require_distinct_approver`, off by default) to force a second person. The review step, Recovery Management and the recovery response page say which of the two applies. Storage formatting and
driver installation would need a human approval too; neither exists in this build.

The AI assistant and the autonomous engine can propose only three protection actions: refresh status and collect diagnostics (both read-only), and re-freeze a device that should be protected
but reports unprotected (frozen for the next restart; it never forces a restart). A re-freeze needs an approved remediation plan and then a second approval of the command by a user with
`protection.operate`. Thaw, power actions, maintenance, configuration, engine install or uninstall, the console password and recovery are never available to the AI.

## 4. Day-to-day tasks

Actions that thaw, restart, shut down, log off, run maintenance or remove the engine open a review page that shows the exact number of devices. Maintenance and engine uninstall need a reason.

| Task | How | Notes |
|---|---|---|
| See fleet status | Workstation Protection, Overview | Counts by label; filter by group; look at Error, Pending restart, Maintenance and Offline first |
| Freeze or thaw a device or group | Protected Devices (or a group page): select devices, then "Freeze on next restart", "Freeze now (restart now)", "Thaw on next restart" or "Thaw now (restart now)" | Success means the next-session configuration was read back. Confirm the label after the restart. |
| Thaw for N restarts | "Thaw for N restarts", 1 to 50 | Use for supervised changes. After N boots the device freezes by itself. |
| Restart, shut down, log off, lock | "Restart", "Shut down", "Log off users", "Lock workstation" (`power_action`), with `delay_seconds` (0 to 3600), message, `only_if_no_users`, `force` | The agent waits at least 10 seconds before any restart or shutdown. Tell users first |
| Message users | "Notify users" (`notify_users`) with title, message, timeout | `sessions = 0` is a success when nobody is logged on |
| Wake devices | "Wake-on-LAN" (`wake_on_lan`) | The server picks an online relay device in the same IPv4 /24 network or behind the same default gateway and uses the target's MAC address from inventory. Without a MAC, an address or a relay the command fails (`target_mac_unknown`, `target_network_unknown`, `no_relay_available`). The target needs BIOS support |
| Run status or diagnostics | "Refresh status", "Collect diagnostics" (`protection_status`, `protection_diagnostics`) | Diagnostics add preflight checks, events and the engine log tail |
| Engine | "Deploy engine", "Uninstall engine" | `INSTALLATION_GUIDE.md`. Uninstall needs a reason and an approval (section 3) |
| Console password | Protection Settings, then "Push console password" | Devices keep the hash they already received until a new one arrives |
| Maintenance | See section 5 | |
| Recovery | See section 7 and `RECOVERY_GUIDE.md` | |

## 5. Maintenance

Software, updates and anything else that must persist has to be installed in a thawed session. A maintenance job does that safely.

Fields (contract 4.1): `maintenance_id`, `duration_minutes` (the hard deadline; 15 to 1440 on the server), `lock_users`, `require_no_users`, `restart_delay_seconds` (0 to 3600, default 120; the agent never waits less than 10 seconds),
`notify` (title, message), `on_failure` (`refreeze`), and `tasks[]`. **`lock_users` defaults to false, and the current engine refuses `lock_users: true` with `invalid_request`: do not set it.**
Maintenance windows and "Start maintenance now" no longer request a user lock.

Tasks the server builds (up to 50 per schedule or command):

| Intent | Becomes |
|---|---|
| Package (install only) | `install_package` (winget), `install_msi`, `install_exe`, `install_archive` or a config-file push |
| Script | `run_command` with the script's SHA-256. The hash must be on the allow-list (`scripts.allowed_sha256`) or `scripts.auto_allow_run_command_hashes` must be on. `run_as` default, elevated or system (default system); timeout 30 to 3600 seconds (default 300) |
| Inventory | `reconcile_software_inventory` |

The agent can run these job types as tasks: `install_package`, `uninstall_package`, `install_msi`, `uninstall_msi`, `install_exe`, `uninstall_exe`, `install_archive`, `uninstall_archive`,
`install_custom`, `reconcile_software_inventory` and `run_command`. Tasks run in order and stop at the first failure unless `continue_on_error` is true.

What happens: preflight; notify users; thaw and restart; verify the session is thawed; run the tasks; re-freeze and restart; verify protected.
Progress shows between check-ins in `protection.maintenance` (phase, started, deadline, tasks done, last error). The job result is posted once at the end
with a log per phase and task.

Rules of thumb:

1. **Never push software, an agent update or an engine upgrade to a protected device outside a maintenance session.** The job may report success (with a `protection_notice`) and the change will be gone
   after the next restart (open issue C-9). An engine install is refused with `state_conflict` while the session is protected: thaw the device first.
2. Choose `duration_minutes` generously but not wastefully. The engine checks the deadline every 30 seconds. When it has passed, the engine re-requests the previous mode for the next boot, even if the
   agent and the server are gone, and asks for a restart (policy `on_deadline`, default `if_no_users`). If somebody is signed in it keeps asking every 15 seconds for up to 24 hours; when nobody is signed in it
   starts a restart with a 120-second countdown. The reboot-loop guard (more than four engine-requested restarts in 60 minutes) can drop that restart. The previous mode is the mode the device had before
   the window: a device that was frozen is frozen again, and a device that was thawed stays thawed.
3. If a device was already thawed, no restarts are performed and the previous mode is restored at the end.
   Preconditions: the engine refuses to begin a window (`state_conflict`) on a device that never had a requested mode or is in emergency recovery, and refuses it while another window is open (`maintenance_active`). While a window is open, mode changes and a `thaw_next_restart` recovery code are refused with `maintenance_active`.
4. Windows Update: UWF disables Windows Update while the filter is on (and for the maintenance hour); updates run inside the thawed session. There is no dedicated Windows Update task: use a script task.
   UWF servicing mode needs every local user account to have a password, and this build can set it only through the engine's local API, not from the console or the server.
5. A device runs one software job or maintenance task at a time. A software job that arrives while a task runs gets a transient failure (`E_TRANSIENT`) and the server retries it.
6. On a protected device the agent opens a maintenance window only if its own state folder (`C:\ProgramData\DMS\Agent\state`) is excluded in the current session (the `dms_agent_state` preset).
7. A failed run ends `failed` or `timed_out`. Use "Cancel running maintenance" (`protection_maintenance_cancel`) to end it and re-request the previous mode (`RECOVERY_GUIDE.md` R5).
8. Use the blackout periods (for example exam days) so schedules do not start maintenance then. They are checked when a window opens and again at dispatch.

## 6. The `workstation_protection` policy

Delivered through the normal policy system (the catalog has a "Workstation Protection: Freeze C:" preset). The server checks the rule strictly: unknown keys and wrong types are errors, and every exclusion is checked against the deny-list. It carries **configuration only**: re-applying it never forces a mode change on an engine that already has a mode, so it
cannot undo a thaw or a running maintenance session.

| Field | Meaning |
|---|---|
| `provider` | `auto` (UWF if available, then native if available, else none), `uwf`, or `native` |
| `volumes[]` | `{ "volume": "C:", "protect": true }` for each volume |
| `overlay` | `type` (RAM or disk), `max_size_mb`, `warning_threshold_mb`, `critical_threshold_mb` |
| `file_exclusions`, `registry_exclusions` | Paths and keys that must persist. Dangerous ones are refused (`exclusion_denied`). |
| `exclusion_presets` | `dms_agent_state` (DMS data directories, never binaries and never `C:\ProgramData\DMS\Security`), `domain_trust`, `defender_definitions` (optional). If the key is left out the engine uses `dms_agent_state` plus `domain_trust` on a domain-joined device. An explicit list, even an empty one, replaces those defaults. Keep `dms_agent_state` in the list: a maintenance window will not open on a protected device without it |
| `persistent_spaces` | Native provider only (driver 0.3.0 or later): `[{ "id", "label", "size_mb" (64 to 1048576), "drive_letter" or null, "hidden", "host_volume" }]`, the COMPLETE list (a space that is not listed is deleted, with its data). UWF refuses a non-empty list with `provider_unavailable`. See "Native protection of the system volume and persistent spaces" below |
| `disable_fast_startup` | If the key is left out the engine does not touch Fast Startup (the default is false). Set it to true: with Fast Startup on, a shutdown does not clear the overlay. The catalog preset "Workstation Protection: Freeze C:" sets it to true |
| `initial_mode` | Applied only when the engine has never had a requested mode. Use `frozen` or `thawed`: the server also accepts `thawed_locked` and `audit_only`, which the engine refuses |

The engine always excludes its own data directories (`state`, `events`, `logs` and `secrets` under `C:\ProgramData\DMS\Freeze`) before it enables
protection. The engine rejects exclusions that would let unauthorised changes persist: volume roots, `\Windows`, `\Windows\System32`, driver stores,
`\Program Files` roots, user profile roots, `HKLM\SYSTEM\CurrentControlSet\Services`, autorun keys, Winlogon and similar.

**Overlay `type` and `max_size_mb` and re-applying a rule.** UWF can change the overlay type and size only while the filter is off in the current session. When a rule that carries them reaches a device
that is protected now, the engine compares them with what is configured for the next session before it changes anything. A value that is already set is left alone (the thresholds in the rule are still
applied), so the same rule, the catalog preset included, can be pushed to a protected device again. A different type or size is refused up front with `state_conflict` (`details.filter_enabled_in_current_session` and
`details.conflicts`): nothing is changed, not Fast Startup, exclusions or servicing. To change the type or size, thaw the device first ("Thaw now (restart now)", then wait until it reports Unprotected), push the rule, and freeze the device again; or leave `type` and
`max_size_mb` out of the rule (`IMPLEMENTATION_STATUS.md`, finding S-7). With the filter off, the values are applied as before. This was tested against a fake provider only, not against a real UWF.

### Native protection of the system volume and persistent spaces (engine 0.3.0, driver protocol 3; never run on a real machine)

With `provider: "native"` and a driver that reports `system_volume` (`providers[native].details.system_volume_supported`), `volumes: [{"volume": "C:", "protect": true}]` freezes the system volume.

1. **The first request prepares the machine and is refused on purpose.** The engine moves the paging file to an unprotected volume (or disables it), turns hibernation, Fast Startup, System Restore for C: and the scheduled defragmentation off, removes a
   dedicated dump file on C:, sets the driver to boot start, makes the DMS agent service depend on the engine, creates the persistent area (`C:\DMSFreeze`: control block, a disk overlay of 4096 MiB by default, a 256 MiB state space) and copies the engine's and the agent's state into the state space.
   It then answers `invalid_request` / `system_volume_not_ready` with the readiness of the CURRENT session (`details.readiness`). Nothing is frozen and the computer is not restarted by it.
2. **Restart (still thawed), then send the same rule again.** At that start the engine finishes the move (junctions from its own and the agent's state folders into `C:\ProgramData\DMS\Persist`). The rule is then accepted and the next boot is frozen
   (`restart_required`). The report shows the readiness in `providers[native].details.system_volume_readiness`; only the paging file really needs the restart.
3. **Frozen C:.** The engine's state, its recovery data and the agent's state live in the state space, which is not restored; everything else on C: is. If the state space cannot be attached the engine fails closed (`state_space_unavailable`, every change
   refused): restart the service, then the computer; offline recovery is `RECOVERY_GUIDE.md`.
4. **Thawing a frozen C:** `set_mode thawed`, `thawed_restarts` and maintenance work as before; the next boot's mode is written into the driver's control block, so the change survives the restore of the registry. The driver counts the thaw-N boots.
5. **Removing the protection:** `volumes: [{"volume": "C:", "protect": false, "remove_layout": true}]` in a thawed session. The state space, its junctions and the persistent spaces are kept (they hold state and user data); see `KNOWN_LIMITATIONS.md` to remove them by hand.

A **disk overlay** (`overlay.type: "disk"`, any protected volume, driver `disk_overlay`) is a file of the volume itself, encrypted by the driver; its size is `max_size_mb` and it can only change while the volume is thawed.
**Persistent spaces** are fixed virtual disks (VHDX) that keep their content across restores of the volume that holds them: list them in `persistent_spaces`, with a drive letter or hidden. They can only be created or deleted while the host volume is thawed
(`state_conflict`, `persistent_space_requires_thawed`); the same list sent again to a frozen device changes nothing and is accepted. The report lists them (`persistent_spaces[]`, status `attached|detached|missing|error`) and shows the state space as `kind: "state"`.

### Choosing the overlay

- RAM is faster and spares solid-state drives, but it is limited. Budget memory for Windows first (Microsoft's example: a device with 4 GB of RAM, a system that
  needs 2 GB, a maximum of 2 GB or less). A disk overlay uses disk space and can be larger.
- Test on one device: install the applications, simulate real use, and watch consumption. Microsoft documents a WMI call that lists the files filling the overlay.
- Set warning below critical below maximum. When the overlay is nearly full, writes fail with a disk-full error, the device can become sluggish and a normal shutdown can
  take very long; Windows 10 19H1 and later restart automatically when the maximum is exceeded. Plan for a restart before that point.
- The report carries `overlay.used_mb`, `available_mb` and `status` (`normal`, `warning`, `critical`, `exhausted`, `unknown`). Alert on `warning`.

### Exclusions: use sparingly

- They exist to keep small amounts of data and configuration, not to reduce overlay use (Microsoft: exclusions do not reduce consumption).
- UWF applies a new exclusion only after a restart, and the folder must exist when you add it.
- Deleting an excluded file from Windows Explorer can fail because the Recycle Bin is not excluded; delete from a command prompt or use Ctrl+Shift.
- The report lists active exclusions. Compare them with policy; an extra exclusion is a finding.
- Do not exclude `bootstat.dat`, registry hive files or paging files. Microsoft documents stop error 0x7E for `bootstat.dat`.

### Domain-joined devices

Keep the `domain_trust` preset on. For the UWF provider it uses UWF's own `PersistDomainSecretKey` setting (default on), not a manual registry exclusion. Test a restart
with a machine-account password change on a pilot device (T-10).

## 7. Recovery

- **Recovery codes** (offline, one time): the user reads a 9-digit challenge and the purpose to you (at the device: `dmsfreeze recovery challenge <purpose>`); you enter both in the server
  (Recovery Management or the device page; needs `protection.recovery` and a reason of 5 to 500 characters); you read back the 10-digit response. Purposes: `thaw_next_restart`, `unlock_console_60m`,
  `emergency_recovery`. A code works once, a challenge expires after 24 hours, and five wrong attempts lock code entry for 15 minutes. Verify the caller's identity and the device before reading
  a response; the audit shows who computed it. The response is shown once, on the answer page: do not refresh it, and ask for a new challenge if it is lost.
- `emergency_recovery` needs an approval: the first request creates an approval (it expires after 24 hours); a user with `protection.recovery` approves it in Recovery Management (by default that can be
  the requester; tick the Protection Settings option that stops the requester approving their own request to force a second person); the same requester then repeats the request and receives the code. A device gets at most 10 codes an hour by default (Protection Settings).
- The server needs the device's recovery key. If it answers `recovery_key_unavailable`, the key has not arrived: the agent withholds it when the server address is plain `http` to another computer
  (use `https`, or set `DMS_ALLOW_INSECURE_RECOVERY_KEY=true` on the agent on a closed network). `recovery_key_unreadable` means the stored key cannot be decrypted (the application key changed).
- **A new key that the server refuses (`recovery_key_refused`).** The server stores the first key a device delivers. A different key replaces it only when the report arrives in a request that is signed with the
  device's registered request-signing key (event `recovery_key_rotated`, warning). In an unsigned request the different key is refused: it is not stored and not acknowledged (the engine keeps offering it with every
  report), the stored key stays, and the server records a critical event `recovery_key_refused` (once per refused key) and an audit entry `protection.recovery_key.refused`. The rest of the report is still applied.
  The usual causes are an engine that was reinstalled with its data removed, or one that could not unprotect its secret and made a new one (the engine event `recovery_secret_regenerated`), on a device whose agent
  does not sign its requests (an agent enrolled without a registered signing key, or one whose key expired after a year without a verified request, F-18; the current agent signs). A forged check-in looks the same, so find out why the key changed before you act: read the event on Protection
  Events, and confirm with whoever works on the device that the engine was reinstalled. Then open the device page, open "Forget stored key" in the Recovery code panel, give a reason (5 to 500 characters) and
  confirm (needs `protection.recovery`; the API call is `POST /api/v1/protection/devices/{deviceId}/recovery-key/forget` with `{"reason": "..."}`). The panel appears, and the server allows the action, only
  when the device offered a different key that was refused since the stored key arrived; otherwise the server answers `409 no_refused_recovery_key`. The engine sends a key only until the server acknowledges
  it, so forgetting a key the engine already delivered would leave the device without one (`RECOVERY_GUIDE.md` R9). The server records a warning event `recovery_key_forgotten` and
  an audit entry `protection.recovery_key.forgotten` with your reason. Until you forget the key, a code that the server computes from the old key is rejected by the engine, and each rejected code counts as a
  failed attempt. After you forget it, no code can be produced for the device (`recovery_key_unavailable`) until the engine's next report delivers its key, which is stored as a first key.
- While the engine reports `state_not_durable` it refuses recovery codes (`state_conflict`) without using them up. Restart the device once, then try again.
- The recovery secret is held encrypted by the server. Protect the database **and** the application key, separately.
- Emergency recovery turns protection off for the next boot. Afterwards re-freeze deliberately. There is no command to rotate the recovery secret in this build; the only way to get a new one is to remove the
  engine's data and install the engine again, and the server accepts the new key as above (`RECOVERY_GUIDE.md` R9).
- Full procedures, including what to do when the engine does not answer: `RECOVERY_GUIDE.md`.

## 8. Local console (`dmsfreeze.exe`)

For an administrator at the device. It talks to the engine over a local named pipe (`\\.\pipe\dms-freeze-v1`) that only SYSTEM and Administrators can open, so **every command that talks to the engine needs an
elevated prompt** (otherwise the console says "This command must run from an elevated prompt" and exits with code 5; `help` and `version` need nothing). State-changing commands need the local console password when one is set (a PBKDF2 hash set with `dmsfreeze password set` or pushed from the server with
`protection_set_local_password`), or a console session token from a recovery code (`--recovery-token <token>`). `--password-stdin` reads the password from the first line of standard input.

| Task | Command |
|---|---|
| Show state | `dmsfreeze status` (`--json` for the full report) |
| Freeze or thaw, restart in 60 seconds | `dmsfreeze freeze`, `dmsfreeze thaw` (options `--restart now\|if-no-users\|none`, `--delay <seconds>`, `--message <text>`, `--reason <text>`) |
| Freeze or thaw at the next restart | `dmsfreeze freeze-next`, `dmsfreeze thaw-next` (no restart is started) |
| Thaw for N restarts | `dmsfreeze thaw-restarts <n>` (1 to 50; restarts in 60 seconds by default, with the same options as `thaw`) |
| Begin or end maintenance | `dmsfreeze maintenance begin [--minutes <1-1440>] [--require-no-users] [--id <uuid>]` (default 120 minutes), `dmsfreeze maintenance end [--id <uuid>] [--outcome completed\|failed\|cancelled] [--error <text>]`. Both restart the computer in 60 seconds by default and take `--restart now\|if-no-users\|none`, `--delay <seconds>` and `--message <text>`. `--lock-users` exists and is refused |
| Restart or cancel a restart | `dmsfreeze restart [--delay <s>] [--if-no-users] [--message <t>] [--force]`, `dmsfreeze restart cancel` |
| Request a recovery challenge, enter a response | `dmsfreeze recovery challenge <purpose>`, `dmsfreeze recovery redeem <challenge> <code> [--restart now\|if-no-users\|none]` (needs no password) |
| Set the local password | `dmsfreeze password set` (prompts twice without echo; at least 8 characters; `--new-password-stdin`) |
| Diagnostics and events | `dmsfreeze diagnostics [--lines <n>] [--json]`, `dmsfreeze events [--all] [--limit <n>] [--json]` |
| Engine version and capabilities | `dmsfreeze hello [--json]`. `dmsfreeze version` prints the console's own version and does not contact the engine |

Exit codes: 0 done, 1 refused by the engine, 2 wrong command line (also: a password is needed but cannot be asked for because standard input is redirected), 3 password or token rejected, or locked out,
4 engine not reachable, 5 not elevated, 6 timed out (a change may still apply), 7 answer not understood, 70 unexpected failure, 130 cancelled with Ctrl+C. The console never takes a password as a command-line argument and never prints the recovery key. A standard user cannot reach the engine, so a status display for standard
users is not available (there is no tray application). The console has no command to configure volumes, overlay or exclusions: use a policy from the server (`STANDALONE_DEPLOYMENT.md` section 4).

## 9. Monitoring routine

| Frequency | Look at | Act on |
|---|---|---|
| Daily | Error, Unsupported, Offline, Unknown counts | Open the device; collect diagnostics; check provider reason codes |
| Daily | Pending restart older than a day | The device needs a restart for a mode change to apply |
| Daily | Maintenance longer than planned | Cancel or investigate (`RECOVERY_GUIDE.md` R5) |
| Daily | Overlay `warning` or `critical` | Schedule a restart; revisit size or the workload |
| Daily | Devices with a critical `state_not_durable` error | Restart the device once so its engine exclusions take effect; recovery codes are refused until then |
| Daily | Recovery Management: the "Installed without a key" count | Check the server address is https (the agent withholds the key over plain `http`) |
| Daily | Protection Events: `recovery_key_refused` (critical) | Find out why the device's key changed. Forget the stored key only when the change was expected (section 7) |
| Weekly | Exclusion drift versus policy | Remove unexplained exclusions |
| Weekly | Audit entries for recovery codes, emergency recovery, uninstall and releases | Confirm each had a reason |
| Monthly | A full recovery drill on a lab device | Update the guide |

The audit log is append-only in the database, but its hash chain is not verified by any tool yet and can fork under concurrency (`IMPLEMENTATION_STATUS.md` F-13). Do not
treat it as tamper-proof evidence until a verifier exists.

## 10. Security practices

- Change the default administrator password, enable MFA, and require MFA by policy. API tokens issued by `POST /api/v1/auth/login` bypass MFA today (F-14); limit who can
  create them.
- Give `protection.recovery` and `protection.releases` to different people where you can.
- Set `DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all` only when every device signs (`INSTALLATION_GUIDE.md` step 5). A signing key renews itself while its device reports
  and expires after a year without a verified request (F-18 in `KNOWN_LIMITATIONS.md`); renew an expired one with `php artisan dms:device-keys:renew <device id>`. Watch the
  Laravel log for "Legacy unsigned device request accepted." (it gives the device id and the reason).
- Do not paste recovery challenges, responses or keys into tickets or chat.
- Keep Fast Startup off on protected machines; keep the page file on an unprotected volume.
- Treat `jobs.write` and `jobs.read` as sensitive. The Jobs page never re-runs a protection job: it shows no Re-run button for one and refuses the request, so a protection action is sent again from
  Workstation Protection, where its permission and approval apply (finding S-1). `jobs.write` can still queue and re-run software and `run_command` jobs. Job Detail and `GET /api/v1/admin/jobs` show the
  PBKDF2 hash of a pushed console-password job as `[redacted]` (S-2); the hash is still stored in the job and sent to the device.
- Forget a stored recovery key only after you know why the device's key changed (section 7).
- Use `DMS_ALLOW_INSECURE_RECOVERY_KEY=true` on an agent only on a closed network.
- Treat the AI assistant's suggestions as suggestions. A re-freeze it proposes needs two approvals; its other protection actions only read.

## 11. Known limits (summary)

No validation on real devices or in a VM yet, and the pages were looked at in one browser engine only; the native driver is only a pass-through prototype for test VMs and protects nothing; UWF supports only Enterprise, Education and IoT Enterprise;
Pro and Pro Education are unsupported by UWF; `thawed_locked`, `audit_only` and `lock_users` are refused by this engine build (persistent spaces only with the native driver, which is itself unproven); there is no tray application; firmware,
boot sector, removable media and network shares are not protected; the pagefile, hibernation file and crash dumps are outside the UWF filter; upgrading a protected device means thaw, install,
freeze. See `KNOWN_LIMITATIONS.md`.
