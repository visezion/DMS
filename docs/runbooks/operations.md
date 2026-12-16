# Operations Runbook

New setup? Open **Getting started** in the dashboard (under Overview): it checks every setup step live. The same path and the debugging order are in [docs/GETTING_STARTED.md](../GETTING_STARTED.md).

## Daily checks
- Queue depth and worker health.
- Device online/offline deltas.
- Failed job runs and top error codes.
- Endpoint Intelligence freshness:
  - `Health -> Data Freshness`: verify `stale_*` and `missing_*` counts stay low.
  - `Risk -> Risk Freshness`: verify latest risk update is within SLO.
  - If findings show "Updated 2 weeks ago", confirm this matches last telemetry/check-in time for that endpoint.
- Time sanity:
  - The time zone DMS shows and schedules in is **Settings, Organization, Time zone** (`org.timezone`); it replaces `APP_TIMEZONE` from `backend/.env` at start-up. Restart the queue workers and scheduler after changing it.
  - `php artisan tinker --execute="echo now()->toIso8601String();"` shows the offset in use.
  - Verify server clock/NTP is in sync.

## Endpoint Intelligence freshness SLO breach
Use this when health/risk data freshness exceeds `DMS_INTELLIGENCE_FRESHNESS_STALE_MINUTES`.

1. Verify worker coverage includes the intelligence queue:
   - `backend/scripts/runtime/queue-worker.sh`
   - Queue list should include `default` and `health_compute`.
2. Confirm dispatch pipeline is running:
   - Check recent device check-ins.
   - Check `BuildDeviceIntelligenceJob` enqueue/consume rates.
3. Validate endpoint telemetry is still arriving:
   - `Endpoint Intelligence -> Telemetry Detail` for affected endpoints.
4. Check for stale-only-noisy findings:
   - Findings can remain open with old `last_seen_at` if no fresh telemetry arrived.
5. Recover in stages:
   - Restore queue workers.
   - Force telemetry collection/check-in on a pilot device.
   - Confirm freshness cards move from stale to current before broad restart.

## Incident: package deployment failures spike
1. Pause new install jobs.
2. Inspect package hash and source URI integrity.
3. Verify winget source health and endpoint DNS/TLS.
4. Resume staged rollout after validation.

## Incident: suspected command replay/tampering
1. Disable command dispatch globally.
2. Rotate signing keys and publish new keyset.
3. Force agent keyset refresh on next check-in.
4. Investigate affected device IDs and command IDs.

## Backup and restore drill
1. Create backup:
   - `powershell -ExecutionPolicy Bypass -File backend/scripts/backup.ps1`
2. Restore to staging:
   - `powershell -ExecutionPolicy Bypass -File backend/scripts/restore.ps1 -BackupZip <path-to-zip>`
3. Run integrity checks on `audit_logs` row hash chain.
4. Validate API read path and latest job/compliance data.

## Kill switch
- Use `Overview -> Operations Controls -> Pause all command dispatch`.
- Agents continue heartbeat/reporting but receive no new commands.

## Retry and backoff
- Configure in `Overview -> Operations Controls`:
  - `Max retries`
  - `Base backoff (seconds)`
- Device page shows `Retry/PFail` to track pending retries and failed runs.

## Key rotation
1. Click `Overview -> Rotate Signing Key`.
2. Confirm new key appears in `GET /api/v1/device/keyset`.
3. Monitor `Replay Rejects` metric for anomalies.

## Fleet policy enforcement with minimal interruption
Goal: enforce a policy on all agents without causing broad endpoint disruption.

### 1) Pre-flight checks (must pass before rollout)
1. `Devices`:
   - Confirm target devices are online recently.
   - Confirm `Agent` and `Build` are consistent across rollout scope.
2. `Overview -> Operations Controls`:
   - `Pause all command dispatch` must be OFF.
   - Retry values set (`Max retries`, `Base backoff`).
3. `Jobs` / `Device Detail`:
   - No ongoing spike of `E_SIG_INVALID` or repeated `failed` runs.
4. Time sanity:
   - App timezone is expected and server time is correct.

### 2) Create rollout groups
1. Open `Groups`.
2. Create/verify these groups:
   - `Policy-Pilot` (5-10 representative devices)
   - `Policy-Wave1` (25-30%)
   - `Policy-Wave2` (remaining endpoints)
3. Ensure every device is in exactly one rollout wave group.

### 3) Create policy and publish version
1. Open `Policies`.
2. Create policy (or reuse existing policy).
3. Publish new version:
   - Use preset or custom rule JSON.
   - Keep a rollback version ready (inverse settings).
4. Do not assign to `all` at once; start with `Policy-Pilot`.

### 4) Pilot rollout
1. In policy version `Assignments`, add `target_type=group`, `target_id=Policy-Pilot`.
2. Keep `queue job now` enabled.
3. Wait at least one agent polling cycle plus retries.
4. Validate in `Jobs` and `Device Detail`:
   - No critical failures.
   - Compliance trend is improving.
   - No service-impacting behavior on pilot devices.

### 5) Go/no-go gate after pilot
Promote only if all are true:
1. No systemic signature or transport errors.
2. Failure rate is low and explainable.
3. Pilot endpoints remain usable.

If gate fails:
1. Enable kill switch (`Overview -> Pause all command dispatch`).
2. Remove or pause problematic assignment.
3. Publish/assign rollback policy version to pilot.
4. Re-test and only resume after stable results.

### 6) Wave rollout
1. Assign same policy version to `Policy-Wave1`.
2. Monitor until stable.
3. Assign to `Policy-Wave2`.
4. Keep observing:
   - failed run count
   - retry backlog
   - compliance status

### 7) Completion criteria
Rollout is complete when:
1. All rollout groups have assignment to intended policy version.
2. New `apply_policy` runs reach final states without systemic errors.
3. Endpoint usability is unaffected.
4. Compliance data converges to expected state.

### 8) Emergency rollback procedure
1. Toggle kill switch ON.
2. Publish/assign rollback policy version.
3. Queue apply jobs for affected groups.
4. Validate recovery on pilot subset.
5. Toggle kill switch OFF and continue staged recovery.

## Workstation Protection (DMS Freeze)
Pages: **Workstation Protection** in the sidebar (`/admin/protection`). Permissions: `protection.view`, `.operate`, `.manage`, `.recovery`, `.releases`.

### Set-up checks
1. `php artisan migrate` has run (the module adds its tables and the five permissions; super-admin receives them). The deploy scripts run `php artisan migrate --force`.
2. The Laravel scheduler runs: a cron job or Task Scheduler entry runs `php artisan schedule:run` every minute. Without it no maintenance window opens. Symptom: a schedule shows "overdue: is the scheduler running?" on Maintenance Schedules, and runs end as `window_missed`. The Docker stack has a `scheduler` container; the supervisor template `deploy/supervisor/dms-scheduler.conf` runs `php artisan schedule:work`.
3. Protection Settings -> Artifact base URL is an address the client PCs can reach. A link that points at localhost is refused, and the engine install or package task fails with `public_base_url_unreachable`.
4. Roles that operate the module hold the right slugs. Pages hide controls a user may not use; a forced request is refused with 403.
5. The front-end assets were built for this release: `npm ci` and `npm run build` in `backend/`. `deploy/scripts/docker-deploy.sh` always builds them; `deploy/scripts/deploy.sh` builds only with `ENABLE_ASSET_BUILD=1` (the default is 0). Without a fresh build the Workstation Protection pages can be missing styles.
6. `FREEZE_DIR` (Docker deployments) points at the `freeze/` sources on the host. Default `${APP_BASE}/repo/freeze`, mounted read-only at `/var/www/freeze`. The agent project references `freeze/src/Dms.Freeze.Client`, so the agent build (Agent Delivery) needs it, and `docker-deploy.sh` stops with "FREEZE_DIR does not exist on host" or "DMS Freeze client project file missing" when it is wrong. Outside Docker, pass `-FreezeRoot <path>` to `backend/scripts/build-agent.ps1` or `--freeze-root <path>` to `build-agent.sh` (the default is the `freeze` folder next to the `agent` folder).
7. The agents on the devices are a protection-aware build: build and activate a new agent release in Agent Delivery, then push the update. An older agent sends no `protection` report and shows as Unknown.

### Reading a status
The status of a device comes only from what its engine reported: **Protected** only when the engine confirmed protection in the current session; **Offline** whenever the device has not checked in within the offline threshold (default 15 minutes), whatever it last reported; **Unknown** when it never reported. Legacy UWF policy compliance is never used.

### Safe changes
- Changes made to a protected device are discarded at restart. Install and update software inside a maintenance window (Maintenance Schedules, or "Start maintenance now"). Job Detail warns when a result says a change will be discarded.
- Every action that thaws, restarts, shuts down, logs off, runs maintenance or removes the engine passes a review that shows the exact device count. Maintenance and engine uninstall need a reason.
- Engine uninstall, DMS Native Protection install/uninstall, discarding maintenance changes and emergency recovery codes ask the acting admin for their own password (`confirm_password`; the review page and the API request body). When it is right the action runs at once; a wrong password changes nothing. Both outcomes are audited (`protection.<action>.confirmed` / `.denied`). There is no second-person rule and no `protection.approvals.require_distinct_approver` setting any more. Requests by the automated assistant still wait in Recovery Management (expire after 24 hours) until one admin confirms them with their password; approvals already pending can be approved by the requester too.
- A protection job is never re-run from the Jobs page: Job Detail and the Jobs list show no Re-run button for one, and the server refuses the request. To repeat an action, start it again from Workstation Protection, where its permission and approval apply.
- An engine cannot be installed or upgraded while the current session is protected (`state_conflict`): thaw the device, install, freeze it again (see "Engine upgrade and rollback").
- When a maintenance deadline passes, the engine returns the device to its prior mode for the next boot and asks for a restart: by default it keeps asking while somebody is signed in, and starts a restart with a 120-second countdown once nobody is. The restart-loop guard can drop it. Restarts and shutdowns started by the agent wait at least 10 seconds.
- A device runs one software job or maintenance task at a time. A second software job gets a transient failure and is retried.
- Use a blackout period (for example a busy week) to keep maintenance away from devices; it is checked when the window opens and again at dispatch.
- DMS Native Protection install (experimental) on the PC page: a Windows Pro PC with the engine but without UWF reads "Ready for DMS Native Protection" (not protected yet, still counted under Needs attention). While the install runs the page shows the percent, the phase in plain words, when the PC last reported and how long it has run, and a note after 15 minutes without a report. Convert needs free space of about 1.7 times the space Windows uses now, because the original Windows is kept (Windows is stored twice). A VPN adapter carrying the DMS traffic raises a warning: after each protected restart the PC stays offline until someone signs in and connects the VPN.
- A PC that reports Protected while its engine is not running (`engine_reachable` false, or `boot.next_child_ready` false in a frozen session) is stored and shown as Error, counted under Needs attention, with "The protection engine is not running: the next restart may not start clean." Fix: restart the PC; if it persists, run Diagnose this PC.
- Re-enroll revokes the PC's identity: the PC stops being managed until the agent install command is run on it again, as administrator. The confirmation says so.
- Tested on real hardware so far, on one Windows 11 Pro PC: convert install (started protected), freeze (changes gone after a restart) and maintenance (a program installed in the window stays) and recovery boot (back on the protected disk after a local restart). Not tested yet: uninstall there, and Install from image.
- Recovery boot (once) starts the original Windows, where the DMS agent and engine services are disabled on purpose: DMS cannot reach the PC there. Plan for someone to restart it locally (at the PC or through Remote Desktop) to return to the protected disk.

### Engine upgrade and rollback
1. Engine & Driver Releases: "Register an engine release" with the zip from `freeze\scripts\build-release.ps1` (version, channel, platform `windows-x64`). The server computes the SHA-256 and the size. Activate it. Start with a pilot group.
2. **Thaw first.** An engine install is refused with `state_conflict` while the device's current session is protected, because the installation would be discarded at the next restart. For each device: "Thaw now (restart now)", wait until it reports Unprotected, run "Deploy engine" (Protected Devices, or "Review deployment" on the release), then freeze it again. An upgrade inside a maintenance window is not offered.
3. Devices already on that version are skipped (`already_current`) unless "Install even where the same version already runs" is ticked.
4. **Rollback.** Deploy the older release and tick "Allow a rollback to an older release" (`allow_downgrade`). Without it devices on a newer engine are skipped with `downgrade_not_allowed`, and a device that receives the job anyway refuses it (`state_conflict`). A retired release cannot be deployed: activate it again first.
5. Check the result on the batch page and the device page: `install_failed`, `download_failed`, `artifact_hash_mismatch` and `verification_failed` are listed in `freeze/docs/INSTALLATION_GUIDE.md` section 8. The data of the engine (identity, recovery key, local password, state) survives an upgrade.

### Incident: a device has no recovery key
Symptom: a recovery code request answers `recovery_key_unavailable`, or the "Installed without a key" tile on Recovery Management is above zero.
1. Open the device page. A warning with code `internal_error` ("The recovery key was withheld because the DMS server address is not https") means the agent withheld the key: its server address is plain `http` to another computer.
2. Fix the address: use `https` for the address the agents use. Only on a closed network that cannot use https, set `DMS_ALLOW_INSECURE_RECOVERY_KEY=true` as a system environment variable on the device and restart the DMS agent service. The engine keeps the key until the server acknowledges it, so the key arrives with the next check-in after the fix.
3. A device that has not checked in since the engine was installed has not delivered its key yet: wait for its first report.
4. `recovery_key_unreadable` means the stored key cannot be decrypted because the application key changed since it was stored. Restore the previous application key. Until then no code can be computed for those devices.
5. If a device must be recovered before its key arrives, use R3 of `freeze/docs/RECOVERY_GUIDE.md` (local administrator).

### Incident: the server refused a device's new recovery key
Symptom: Protection Events shows a critical `recovery_key_refused` for a device (details: `key_id` of the refused key and `stored_key_id`), or the engine rejects a recovery code that the server computed.
Meaning: the engine delivered a key that differs from the one the server stores, in a request that was not signed with the device's key. The server keeps the stored key, does not acknowledge the new one (the engine keeps offering it with each report), records the event once per refused key id and applies the rest of the report. A different key in a signed request replaces the stored one without any action (`recovery_key_rotated`, a warning).
1. Find out why the key changed. Usual causes: the engine was reinstalled with its data removed (`uninstall-engine.ps1 -RemoveData`), or it could not unprotect its secret and made a new one (the engine event `recovery_secret_regenerated`). A forged check-in looks the same.
2. Ask whoever works on the device whether the engine was reinstalled. If nobody did, do not forget the key: collect diagnostics, treat the device as suspect, and look in the Laravel log for the warning "Legacy unsigned device request accepted" (it names the device id and the source address).
3. If the change is expected, open the device page, open "Forget stored key" in the Recovery code panel, give a reason (5 to 500 characters) and confirm. It needs `protection.recovery` and is audited (`protection.recovery_key.forgotten`, with the reason). The API call is `POST /api/v1/protection/devices/{deviceId}/recovery-key/forget`. The panel appears, and the server allows the action, only after a `recovery_key_refused` event (otherwise `409 no_refused_recovery_key`): the engine sends a key only until the server acknowledges it, so a key that the engine already delivered would not come back.
4. Do it while the device is online. Its next report stores the key the engine is still offering, as a first key. Until then no code can be produced (`recovery_key_unavailable`). Check that the device page shows the new key id.
5. Long term: every device needs a valid registered signing key before `DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all` can be set (`freeze/docs/INSTALLATION_GUIDE.md` step 5). The current agent signs with the key it registers at enrollment; each verified request renews the key, and it expires only after a year without one (F-18 in `freeze/docs/KNOWN_LIMITATIONS.md`). A device whose key expired (log reason `signing_key_expired`) is treated like one that never signed until `php artisan dms:device-keys:renew <device id>` gives the key another year (audited as `device.signing_key.renewed`).

### Incident: a device reports `state_not_durable`
Meaning: the device is protected in the current session, and one of the engine's own directories (`C:\ProgramData\DMS\Freeze\state`, `events`, `logs`, `secrets`) is not excluded from the write filter in this session. What the engine writes there would be discarded at the next restart. The device shows Error (a critical report error). The engine refuses recovery codes with `state_conflict` (the code is not used up), queues the missing exclusions for the next boot, and commits its state files through the write filter meanwhile. A maintenance window will not open on a protected device whose agent state folder is not excluded either.
1. Cause: usually an engine installed, or a configuration changed, on a device that was already protected. Write-filter exclusions become effective only after a restart.
2. Restart the device once (Protected Devices, "Restart"), then "Refresh status". The error clears at the first restart after the exclusions were queued.
3. If it comes back, run "Collect diagnostics" and read the checks `state_durability` and `engine_exclusions` and the events `state_not_durable` and `engine_exclusions_queued`. Do not delete `C:\ProgramData\DMS\Freeze`.
4. Do not hand out recovery codes for the device until the error is gone.

### Incident: a device is locked out of its console
1. Open the device in Protected Devices (or Recovery Management) and use the recovery code form. The person at the device reads the 9-digit challenge from the screen.
2. The 10-digit response is shown once, on the answer page; it is not stored. Do not refresh it. If it is lost, ask for a new challenge.
3. A device with no stored recovery key cannot get a code; the engine delivers its key with its first report after install.
4. Audit: Recovery Management lists who asked, why, and the last three digits of the challenge. Codes and secrets are never stored or logged.
5. If the engine rejects a code that the server computed and the engine was reinstalled recently, the server may still hold the old key: see "Incident: the server refused a device's new recovery key". Each rejected code counts as a failed attempt (five lock code entry for 15 minutes).

### Incident: a reinstalled PC never appears (401 `unknown_device`)

- A PC that was enrolled with another DMS server (old `C:\ProgramData\DMS\device-id.txt` or machine variable `DMS_DEVICE_ID`) gets 401 `unknown_device`. Install the agent again with a new enrollment token: agent 1.15.2 and newer then drop the old identity and enroll. Older agents need the service stopped, `device-id.txt` removed and the machine variable `DMS_DEVICE_ID` cleared first.

### Incident: commands are not reaching devices
- Delivery needs the device to check in (the agent polls about once a minute). An offline device receives the command when it returns, until the command expires (Protection Settings, default 60 minutes).
- The kill switch (`jobs.kill_switch`) stops check-in from handing out commands and stops the maintenance scheduler from dispatching.
- A newer mode or configuration command for the same device replaces an older one that was not delivered (`superseded`).
- Command results and error codes are on the device page (Command history) and on the batch page.

### Known limits
- The native kernel driver is a pass-through prototype for test VMs (`freeze/driver/README.md`): it protects nothing, and a version that loads on ordinary PCs needs a Microsoft signature (an EV certificate and a Hardware Dev Center account). Only engine releases exist. Devices are protected through the Windows Unified Write Filter, which needs Windows Enterprise, Education or IoT Enterprise.
- The current engine build refuses `thawed_locked`, `audit_only`, locking users out during maintenance and non-empty persistent spaces; the pages show these disabled or say so.
- Nothing has been validated on a physical Windows machine yet: start with a pilot group. The pages were looked at in one browser engine only, headless Edge (`freeze/docs/TEST_RESULTS.md` section 5.5); run `npm run build` after updating so that their styles are in the asset build.
- There is no tray application and no status display for standard users. A standalone engine cannot export its recovery secret.
- Full list: `freeze/docs/KNOWN_LIMITATIONS.md`.

## Agent integrity: payload hash, signed restore manifests, result outbox

What changed (agent 1.8.x with the hardening of 2026-12-13; details in `docs/strategy/AGENT_HARDENING.md`, findings 11 to 13):

- Every command's payload hash is now enforced. `DMS_ALLOW_UNHASHED_PAYLOADS=true` (machine variable) is a lab-only opt-out; the service logs a critical message at every start and the device reports `payload_hash_enforced=false` in its check-in diagnostics. Never set it on a production device.
- Privileged files on the device are executed only when they are a server-signed container. `Restore\persistent-restore.json` and `pending-restore.json` are written by the `reboot_restore_mode` policy rule and re-verified (signature, payload hash, device, age) at every start. Plain files are refused.
- Job results that cannot be delivered wait in `%ProgramData%\DMS\Security\result-outbox` (encrypted for the machine) and are sent in order when the server is reachable again.

### Incident: a restore manifest was refused
1. The device shows `restore_last_apply_status = refused` (Devices, runtime diagnostics) and the agent event log has "Refused N startup restore manifest(s)". `Restore\last-apply.json` lists the reason per file in `runs[].error_code`: `E_UNSIGNED` (plain file or damaged container), `E_SIG_INVALID` (edited, or no root-signed keyset cached yet), `E_WRONG_DEVICE` (file copied from another PC, or the device id is unreadable), `E_EXPIRED` (older than `DMS_RESTORE_MANIFEST_MAX_AGE_HOURS`, default 720), `E_PAYLOAD_HASH`.
2. Nothing was executed from the file. Do not recreate it by hand. Apply the policy that contains the `reboot_restore_mode` rule to the device again (Policies, queue now): the agent writes a fresh signed container and the next start applies it.
3. `E_SIG_INVALID` right after a first install usually means the device has not yet fetched a root-signed keyset; it clears after the first successful check-in.

### Incident: results are missing or late after an outage
1. On the device, `%ProgramData%\DMS\Security\result-outbox\outbox-state.json` has `DroppedTotal`, `RejectedTotal` and `ReplayedTotal`; the check-in diagnostics carry `result_outbox_pending` and `result_outbox_dropped_total`.
2. Pending results are retried on every check-in with a backoff of 15 s doubling up to 30 min. Results older than 72 h, or beyond 500 entries or 32 MB, are dropped oldest first (tune with `DMS_OUTBOX_MAX_AGE_HOURS`, `DMS_OUTBOX_MAX_ENTRIES`, `DMS_OUTBOX_MAX_MB`); a dropped result means the server re-queues that command as before.
3. A repeated result is harmless: the server answers `duplicate: true` and changes nothing (same `idempotency_key`).

### Autonomous remediation (`DMS_AUTONOMOUS_REMEDIATION`)
Off by default. Even when enabled it only runs rules from a server-signed `autonomous_remediation_rules` command stored in `autonomous-remediation.json`; the server has no issuer for that command yet, so it does nothing today. A plain JSON file is refused (logged as "Autonomous remediation rules refused").

## Jobs that stay queued or show cancelled/expired
- `php artisan dms:jobs:housekeeping` runs every 15 minutes (needs the scheduler). Run it by hand to see what it closes.
- **Cancelled** with `last_error` "cancelled: the device was deleted" or "the job was cancelled": nothing to do; re-run on another device if still needed.
- **Expired**, "not picked up by the device before the job expired": the PC was offline for the whole window. Re-run when it is online.
- **Expired**, "no result from the device within N hours": the agent took the job and never answered (agent reinstalled, PC rebuilt, crash). Check the agent on the PC (service `DMSAgent` running, its data under `C:\ProgramData\DMS`), then re-run. Raise `jobs.stale_running_hours` (1 to 720) only if a real job type runs longer than 24 hours.
- A job still queued for a long time with a pending run: the PC is offline or the jobs kill switch is on.

## Group Policy (Samba AD)
### Set-up checks
- The Samba AD integration is enabled and its health is green; Group Policy, Domain connection shows the channel, a trusted host key (ssh) and "Set up" done.
- Docker: `docker compose exec app samba-tool --version` works and the DC name resolves inside the container; TCP 389 and 445 to the DC are open.
- Windows DMS server: channel `ssh` to a Linux host with the Samba tools (a DC works), as a normal user without sudo.

### Incident: "changes are unavailable" on Group Policy pages
- Read the banner: missing Administrator login (run Set up again), host key not trusted or changed (read it again and compare with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the host before trusting), or samba-tool missing.
- A host key that changed without a server rebuild is a security incident: do not trust it until explained.
- "Changes are locked": the install does not store the Administrator password (unlock per session). Type it in the banner; it lasts `DMS_GPO_UNLOCK_MINUTES` (15) in your session only. "The domain controller refused that password": wrong password, or the account is locked out in AD. Failed unlocks are audited as `gpo.unlock.failed`; several in a row from one person deserve a look.
- Imaging fails to rejoin a PC to the domain with "locked": the install does not store the Administrator password; the rejoin runs without a person, so it needs the stored password.
- To stop storing the Administrator password on an existing install: Domain connection, Administrator password, type FORGET. To store it again, run Set up with Group Policy ticked and "Do not store the password" not ticked.

### Incident: create or settings save fails with "access denied"
- The stored login is not the built-in Administrator (RID 500). Samba 4.19 writes GPO files only for that account. Run Set up again with it.
- A failed create is cleaned up by DMS (also a half-created GPO without a name); check History for the result.

### Incident: a GPO does not apply on a PC
- On Device Detail press Refresh Group Policy now, then open the report: a denied GPO shows the reason (security filter, WMI filter, disabled GPO or link, inaccessible, empty).
- Check that the computer is in the OU the GPO is linked to (Group Policy, Organisation: open the OU, check the PC is listed and the GPO is under That apply to PCs here), and that the GPO's computer or user part is on.
- A frozen PC forgets a refresh at the next restart unless it ran in a maintenance window.
- Report fails: PC not domain-joined or agent older than 1.7.9.

### Recovering a deleted GPO
- Every delete is preceded by `samba-tool gpo backup`; the path is in History (on the samba-tool host, for ssh in the SSH user's `~/dms-gpo-backups/`). Restore on that host with `samba-tool gpo restore`.

## Imaging (golden images)
Status: pilot. Library, re-imaging, capture, USB kits and group images are built; Windows images > Readiness shows what is still unproven on real PCs.

### Set-up checks
- Disk space: each image version is one WIM of 4 to 15 GB in `storage/app/imaging/`, plus the same again while an upload is in progress. Keep at least twice the largest image free.
- The scheduler runs `dms:imaging:process` every minute; without it (or a queue worker) uploads stay "being checked".
- Docker: nginx mounts `storage/app/imaging` read-only and `.env` has `DMS_IMAGING_X_ACCEL_PREFIX=/protected-imaging/`, so image downloads never hold a PHP worker. Bare-metal nginx: the `/protected-imaging/` location in `deploy/nginx/dms.conf` plus the same `.env` line. `wimlib-imagex --version` works in the app container (it lets DMS read the generalized state of images).
- PHP request bodies of at least 65 MB (`post_max_size`), or uploads use smaller chunks automatically.
- The scheduler runs `dms:imaging:tick` every five minutes (scheduled re-images, stalled detection, group image replacements).
- Re-imaging needs, on each PC: agent 1.8.0+ and protection engine 0.7.0+ (activate both releases first), an active boot environment for its architecture, BitLocker off on C:. A domain-joined PC also needs the Samba AD integration with samba-tool reachable (Settings > Samba AD; the same channel runs `net offlinejoin provision`).
- `APP_URL` must be the address PCs reach: download links and the agent package link in the personalization are built from it. Use HTTPS outside the lab (Readiness checks it).

### Before re-imaging a PC
- Take a snapshot (virtual machine) or make sure nothing on C: is needed: everything on C: is replaced; other volumes are not touched.
- Deploy a new version as a pilot first. Watch the deployment page: queued -> staging (download, can take an hour on slow links) -> staged -> arming -> armed (restarted into WinPE) -> done (the PC enrolled again).

### Incident: a re-image failed or stalled
- Failed before "armed": nothing on the PC changed. The error is on the deployment page (download, hash, disk space, engine import). Fix and deploy again.
- Stalled (armed and silent for `imaging.stall_hours`, default 6): go to the PC.
  - At the WinPE screen or after a failed apply, the runner restarts into WinPE again by itself (it made the recovery entry the default); its logs are in `\DMSRecovery\logs` on the host volume (in WinPE usually `C:` or `D:`).
  - Windows started but did not enroll: check `C:\DMSRecovery\logs\bootstrap.log` and the scheduled task `DMS\Bootstrap` (it retries every 15 minutes; after 24 hours it removes the answer file and its secrets and stops). The rebind token is valid for `imaging.rebind_token_hours` (72); after that, enroll the PC by hand with a normal token (it becomes a new device record).
  - Windows started but is not in the domain: the offline join blob is used during setup; check `C:\Windows\Panther\UnattendGC\setupact.log` and the `djoin` events. The computer account is reused, never deleted, so a later normal join with the same name keeps its groups.
- Cancel works until the PC restarts into WinPE (statuses queued to armed). An armed PC is told to withdraw; until it confirms, its token stays valid so it can still come back if it re-images anyway. After the restart, wait for the result.
- A stalled, enrolled or uploading deployment that you have checked on the PC: press **Close** on its page. Until then the PC cannot be re-imaged again.
- Deployments whose PC was off too long fail by themselves (download not started within 3 days, not armed within 12 hours); nothing on the PC changed. Deploy again when it is online.
- First steps and server problems (scheduler, disk space, HTTPS): the **Setup checklist** on Windows images shows what is missing.
- Rollback: deploy the previous approved version the same way.

### Incident: a capture failed
- "sysprep failed": usually a Store app installed for one user only. Read `C:\Windows\System32\Sysprep\Panther\setuperr.log` on the reference PC, remove that app for the user (`Remove-AppxPackage`), and capture again. On a failure the capture script reinstalls the agent by itself (same device record) so the deployment shows the error; its log is `\DMSRecovery\logs\capture-prep.log`. If the agent did not come back, run `\DMSRecovery\prep\bootstrap\imaging-bootstrap.ps1` as administrator or reinstall the agent.
- The capture never uploads: after the WinPE capture the PC restarts into its generalized Windows, re-enrolls and uploads the WIM from `\DMSRecovery\images`. The deployment page shows the upload progress; uploads resume after a restart.
- A PC with App Control lockdown: turn lockdown off for that PC before capturing (the capture script runs PowerShell after the agent is gone).

### Sealed agent in a golden image
- Use it when images are deployed by other tools too (or by a PC vendor): every PC made from the image enrols by itself. Windows images > Sealed agent: create a profile (group, how many PCs, how long), keep the token like a password.
- Fresh reference PC: extract the agent package and run the shown commands (`windows-service-install.ps1 -Sealed -SealTokenFile ... -ApiBaseUrl ...`). Enrolled reference PC: "Seal a reference PC" (agent 1.8.1+); its record stops reporting. Or capture through DMS with "Keep a sealed agent".
- Check on the reference PC: `& 'C:\Program Files\DMS Agent\Dms.Agent.Service.exe' seal-status` shows `sealed_agent: true, will_enrol: false`. Then `sysprep /generalize /oobe /shutdown` and capture.
- A PC made from the image does not appear: on it, `seal-status` says why (`will_enrol` false while setup runs or when sysprep did not run: a clone without sysprep never enrols, on purpose). `C:\ProgramData\DMS\Diagnostics\last-enrollment-error.txt` shows a refused token (expired, used up, revoked).
- Revoke the profile when an image leaks; PCs already enrolled keep working. Undo a seal on the reference PC: `Dms.Agent.Service.exe unseal` (it then enrols as a new device).
- Re-imaging with a sealed image through DMS needs engine 0.7.1+ on the PCs. USB kits: rebuild the boot environment with engine 0.7.1+ (`dmsfreeze recovery build-winpe`), otherwise the sealed agent may enrol the PC through its profile instead of the kit.

### USB kits
- Build on an admin PC with the Windows ADK and WinPE add-on: download `dms-kit.json` (Windows images > USB kits > Download configuration) and `New-DmsImagingKit.ps1`, then run it as administrator with `-Config dms-kit.json -DiskNumber <USB disk>` (it asks to type the disk number again before erasing the stick). The script checks every download against its SHA-256.
- `dms-kit.json` contains a kit token: keep it like a password, revoke the kit when a stick is lost. Each download of the configuration makes a new token (the old one stops working).
- The stick only offers internal disks (never USB disks). It asks for the disk number and the word ERASE, unless the kit has "unattended wipe" and the PC has exactly one internal disk. The new PC names itself from the pattern, enrolls into the kit's group and, with domain join, joins the domain after enrollment (`domain_join_odj`).

### Incident: an upload stopped
- The uploader retries by itself (8 times with back-off), then shows Continue. After closing the browser, open the image page, choose the same file and press Upload: it continues where the server stopped.
- Uploads without progress for 48 hours are deleted (`imaging.abandon_after_hours`).
- For very large files or slow links, copy the file to `storage/app/imaging/incoming/` on the server and use "Register a file already on the server".

### Incident: a file failed its checks
- The reason is shown in the list of files not used yet. Common ones: not a WIM (an ESD must be exported with `dism /Export-Image /SourceImageFile:install.esd /SourceIndex:N /DestinationImageFile:install.wim /Compress:max`), a split WIM (.swm), a boot.wim that is not WinPE, a driver zip without .inf files.
- A file stuck in "being checked" for more than 10 minutes: run `php artisan dms:imaging:process` and read its output.

### Incident: a version cannot be approved
- "Not known to be generalized": the server has no wimlib, or the image has no `State.ini`. Confirm what it is on the version (Microsoft installation media are generalized; a copy of a running PC is not). Never approve a copy of a running PC for other computers: they would share its domain identity.

## Removing a PC from DMS and the domain
Device page, Danger Zone, "Remove from DMS and the domain" (permission `devices.decommission`). Use it when a PC leaves the organisation or goes back to the supplier.
### Before you start
- The PC is switched on and checked in during the last 15 minutes.
- It has a managed local administrator with a stored password (Directory, Local admin passwords). After leaving the domain only a local account can sign in; the final password stays viewable on that page.
- If it has DMS Native Protection or the protection engine, you hold `protection.manage` / `protection.recovery`. Removing Native Protection restarts the PC into its original Windows and loses what was stored only inside the protected disk since the last baseline: copy anything needed first.
- Samba AD connected to DMS (Group Policy settings) lets DMS delete the computer account; without it, delete the account by hand afterwards (`samba-tool computer delete <NAME>`).
### What happens
Protection, temporary admin rights, the apps DMS installed (the PC leaves its groups first), DMS settings, a final local admin password, leaving the domain (workgroup `WORKGROUP`), the agent (watchdog task and device certificate too; the PC restarts a minute later), then the AD computer account, the certificate revocation and the status `decommissioned`. Each step waits for the PC; user files, profiles and other apps are never touched.
### Incident: a step failed
- "The DMS agent on this PC is too old": update the agent (Agent delivery), then Retry.
- `state_conflict` on leaving the domain: the PC is frozen; the protection step must finish first (Retry it, or check the PC's protection page).
- "did not finish this step in time": the PC was off for over 4 hours (24 for protection, apps and settings). Switch it on, then Retry.
- Skip goes on with the next step; what the failed step should have removed may stay on the PC. Cancel stops the run; what was removed stays removed.
### After the run
Sign in with the local administrator (reveal the password from the progress page). The device record, its history and the audit log stay; delete the record later with Delete device if wanted.

## Windows sign-in: Authentication Service not answering
- `GET https://<dms>:9443/v1/health` shows each OpenLDAP host and DC with `ok` and `ms`. The service log has one line when a host stops answering and one when it is back.
- If a host shows `ok: false` while it answers other clients quickly, the LDAP library in the service is stuck. The service refuses new directory calls once 8 are stuck and exits with code 75 after one stays stuck for 5 minutes; systemd (`Restart=always`), Supervisor (`autorestart=unexpected`) and the Windows service (recovery actions plus `sc failureflag 1`, set by `install-windows-service.ps1`) restart it. A Windows service installed before this change needs `sc.exe failureflag DmsAuthService 1` once.
- If it keeps restarting, check the directory server's TLS (StartTLS or LDAPS certificate, CA) and the network path; the restarts only limit the damage.

## Windows sign-in: a person who left can still sign in to Windows
- Open Windows sign-in, Account lifecycle. If the mode is "Preview only", DMS only reports; choose "Make the changes" after checking a preview.
- "Stopped" on the last run: read the reason. The last OpenLDAP sync failed, was stopped by its own safety brake, or is older than "Newest sync it trusts"; fix the sync (Directory, Sync) first. "Would disable or delete N accounts at once": check that the OpenLDAP filter and search base are right; when the change is expected (end of term), run past the safety limit by typing DISABLE.
- An account in the list with an error such as "Insufficient access rights": the lifecycle account (or the sign-in account) lacks write access to `userAccountControl` or the marker attribute in the managed OU. Run Group Policy, Domain connection, Set up automatically again.
- The person is shown as disabled in DMS and in AD but still has a session: sign-outs need agent 1.9.0+ and a DMS sign-in in the last 12 hours. Use Log off users on the device. An offline PC accepts cached credentials until it reaches a domain controller.
- An account disabled by someone in AD is never enabled by DMS ("Left alone"); enable it in AD yourself if that was a mistake.
- A person locked in OpenLDAP (ppolicy administrator lock) or whose account expired is disabled like a leaver; the person page shows why under "From the directory". A temporary lockout after wrong passwords does not disable anyone.

## Windows sign-in: role rules (wrong OU, wrong group, GPO per role)
- Someone gets the wrong user settings: Windows sign-in, Role rules, Test a person, and compare with Group Policy (which GPO is linked to that OU or filtered by that group). Remember a new account is moved to its role OU at the next lifecycle run, not at the first sign-in.
- "Role rules were not applied in this run" on Account lifecycle: a rule change would move or regroup more accounts than the safety limit. Check the preview; if it is expected, run past the safety limit (DISABLE). Disabling leavers was not held back.
- "Left alone, someone moved it to another OU": the account sits in an OU no rule targets and DMS did not put it there. Move it back to the managed OU (or a rule OU) by hand if DMS should place it.
- A failed "Add to group" or "Create group" with "Insufficient access rights": the lifecycle account has no rights on OU=DMS Groups yet. Run Group Policy, Domain connection, Set up automatically again with Account lifecycle account ticked.
- A rule "Waiting for approval" or "Needs approval": it gives administrator rights; confirm it with your own password (saving it does this). After any change of its conditions, OU or groups it needs a new password confirmation and DMS removes the memberships it gave until then; this is intended.
- To take rights away at once: delete or turn off the rule, then Preview now and Run now on Account lifecycle. DMS removes only the memberships it added; remove members someone added by hand in AD yourself.

## Windows sign-in: DMS unreachable, offline grace, cached logons
- Windows sign-in, Settings, **If the service is unreachable**: `Deny` (default) shows "The DMS sign-in service is unavailable" on the tile; `Offline grace` lets only people DMS verified on that PC within N hours (1 to 720, default 24) sign in; `Native` is legacy and insecure and needs a confirmation tick. Press **Configure** on the PCs afterwards. A PC with an older logon service or agent receives `deny` for `Offline grace`.
- Emergency access: local accounts (`.\name` or `COMPUTERNAME\name`, for example the DMS-managed LAPS administrator) always sign in through Windows itself, in every mode. Test it once per lab before enforcing `Deny`.
- `Deny` does not stop Windows cached domain logons through the standard Windows sign-in option. Turn on `Organization sign-in only` to hide it and set the GPO `Interactive logon: Number of previous logons to cache` (`CachedLogonsCount`) to 0 if cached logons must stop as well.
- Offline grace data is on the PC in `%ProgramData%\DMS\Identity\grace.dat` (DPAPI, SYSTEM only, user hashes only). Delete it to end every user's grace period at once.
- A user stuck with `ad_account_disabled`: the lifecycle job disabled it (`adminDescription` = `dms-off:<time>`), an administrator did, or it was made by an old version without the `description=dms-provisioned` tag. New half-finished accounts are completed automatically at the next sign-in.
- With several domain controllers, each sign-in that changes a password also writes it to the other reachable DCs; `ad_replicas_failed` in the sign-in record shows how many could not be reached. Limit or switch this off in the Samba AD connection (`Domain controllers to align`, `Write the password to the other domain controllers too`).

## Windows sign-in: rotate the service token or key, revoke, legacy delivery
- Open Windows sign-in, Service, card Sealed secret delivery. Create a new token (or rotate the key, or both): the running service picks the new value up by itself and the old one keeps working for 10 minutes (`dms.identity_rotation_grace_seconds`, minimum 60). No restart is needed. After a key rotation, the service log shows a new `Sealed delivery key` line.
- Revoke delivery if the token file or the server may have been exposed: the token, the previous token and the registered key stop working at once and the token file is deleted. Turn the service on again in Windows sign-in settings to enrol it with a new token; it registers its key again on its own. Also change the directory account passwords in Integrations if the key file itself may have been copied.
- Service log "The backend already has a different key": the backend's key and the service's key file differ (key file lost, reinstalled, or restored from backup). Press Rotate the key; the service registers its current key within one poll. HTTP 401 with `stale_timestamp` means the server and the service clocks differ by more than 5 minutes; fix the clock.
- "Legacy unsealed delivery is on" warning: an old service (or a new one that has not registered yet) still gets the passwords unsealed. Update the service, check that the card shows a fingerprint, then switch the legacy option off. The service key is stored at `Backend:KeyFile`; back it up only with the same care as the token file, never in a ticket or chat.

## Privileged policies (commands run as SYSTEM): approve, block, cancel
- A policy version with a command (command rule, scheduled task command, script step, removal command, or an edited preset) shows "Privileged (runs as SYSTEM)" and is never sent to a device until you confirm it with your own password (Confirm and allow on the policy page; the author may do it).
- Approve: open the policy page, read the commands (secrets are masked), then confirm with a reason and your password. You need `policies.privileged_execute`; the author may confirm (no second person). A wrong password changes nothing and is audited (`policy.privileged.denied`). The approval is valid for 7 days (`DMS_POLICY_PRIVILEGED_APPROVAL_DAYS`) until the first dispatch; any edit cancels it.
- "Dispatch blocked" message when assigning: the version has no valid approval (or the target has more than `DMS_POLICY_PRIVILEGED_MAX_DEVICES` devices and the wide scope was not confirmed). Nothing was queued. Reconcile (new group members, re-run) skips a blocked version and writes `policy.privileged.dispatch_blocked` to the audit log; the other policies of the device still go out.
- Emergency stop: Cancel queued jobs and revoke approval on the version (the button posts to `/admin/policies/{policyId}/versions/{versionId}/privileged/cancel`). Every queued or undelivered `apply_policy` job of that version is cancelled, runs a device already started are left to finish, and the approval is revoked. Delivery is checked again at check-in, so a run that was queued earlier is also held back.
- Single-administrator installs need no extra setting: the old `DMS_POLICY_PRIVILEGED_REQUIRE_SECOND_PERSON` option is gone. The sweep `php artisan dms:policies:expire-privileged` (hourly) expires unused approvals and audits it.
- Upgrade note: privileged versions that were already assigned or sent keep working (grandfathered approval, no expiry) until they are edited.
- A rule that runs a command is stopped after its `timeout_seconds` (default 600 on the agent); the process tree is killed and the run fails with exit code 124.

## Command jobs (run_command): held, approve, refuse
- Every `run_command` job is created as "awaiting_approval" and no device receives it until it is confirmed. Writing one on the Jobs page asks for a reason and your own password and queues it at once. A job that nobody confirmed (a remediation rollback, autonomous response, a re-run, the API without `confirm_password`) stays held: open the job, give a reason, enter your password and press Confirm and run (or `POST /api/v1/admin/jobs/{id}/decide` with `confirm_password`).
- There is no second-person rule: the creator may confirm. Every confirmation and every wrong password is audited.
- An approved job that was never delivered: check the job's status is queued; if its payload was changed after approval, check-in refuses it on purpose. Create the job again.
- Requests nobody decides expire after `DMS_JOB_APPROVAL_TTL_HOURS` (24) together with the job; housekeeping reports `approval_expired`.
- Upgrade note: `run_command` jobs still queued at the upgrade are marked as held by a migration; ask for approval on each (or let them expire) and create them again if needed.

## Turkish translation: English text on a Turkish page
- Find what is missing: `DMS_I18N_REPORT=missing.json php artisan test --filter=TurkishCoverageTest` (lists each phrase and the pages it appears on).
- Add the phrases to `backend/lang/tr/runtime/manual.php` (English exactly as rendered => Turkish; `#` for numbers). Use proper Turkish letters and the same terms as the rest (cihaz, ajan, ilke, görev, imaj, etki alanı).
- Text in code blocks, commands, file names and form values stays English on purpose. Error messages shown after an action are in `messages.php`.
- The guides embedded on the docs page (this runbook, the architecture, the function guide, the docs policy) are Markdown files. Each has a Turkish copy next to it (`<name>.tr.md`), which the docs page shows in Turkish mode. Change both in the same commit: `DocsTranslationSyncTest` fails when their headings or code blocks differ, and checks that `.dockerignore` ships both files. A guide without a Turkish copy is shown in English with an English reference label.
- No restart is needed: the dictionaries are reloaded when a file changes (with OPcache, after its revalidation interval).

## Group Policy: a GPO does not apply to a PC or person it should
Refresh Group Policy now runs `gpupdate /target:computer`: computer settings apply at once, user settings reach a person at the next sign-in or at Windows' own background refresh (every 90 minutes, give or take 30). A user GPO missing from the user part of the report right after a refresh is normal; ask the person to sign out and in again. Open the GPO's Filtering tab. Security filtering lists who it applies to: a computer setting needs the computer account in a chosen group, a user setting the person. After changing group membership, the PC needs a restart (computer groups) or the person a new sign-in (user groups) before Windows sees it. A WMI filter that finds nothing makes the PC skip the GPO: run the query on the PC with `Get-CimInstance -Query "..."`. The PC's Group Policy report (Device page, Collect report) says "security filtering" or "WMI filter" as the reason. GPMC may say the SYSVOL permissions differ from the directory after DMS filtered a GPO; Windows does not need them to match, and `samba-tool ntacl sysvolreset` on the DC aligns them.

## A per-person policy does not reach someone
Per-person policies (assigned to a directory group or one person) need agent 1.9.0 on the PC, a domain sign-in (local accounts never get them) and a directory person that matches the account: the DMS-managed AD account with that sAMAccountName, or the same user name. The person must be active in DMS. The PC reports who is signed in when it changes (and every 30 minutes); the job then appears on the device page. Check the audit log for `policy.user_scope.delivered` and the device's job list. Only HKCU registry rules can follow people; anything else is refused when you assign it, and again by the agent.

## Two DMS policies fight over a value
The policy page warns when another DMS policy sets the same registry value differently and says which one wins. Give the policy that should win a higher priority (policy page, 0-1000): it is sent to its PCs again and from then on the lower one leaves the value alone, also during drift checks (agent 1.9.0). Equal priorities stay a conflict: the device page shows it under the drift check and the value is not set back.

## Dynamic device groups (OU targeting)
- OU rules need the computer accounts in DMS. When people come from OpenLDAP and the computers live in Samba AD, add a second directory source for the Samba AD domain that reads only computers: People filter that matches nothing (for example `(&(objectClass=user)(cn=dms-no-people))`), Sync groups off, Sync computers on, a read-only account. The sync links each computer account to its device by name. Without it the OU of every PC is empty and OU groups stay empty.
- A PC does not join its OU group: check that the directory sync links its computer account to the device (Directory, Computers: the device column) and that the OU path matches the rule (`within /Site/Lab 1` also covers sub-OUs). Press Update members now on the group page.
- "The rule would take N of M devices out of the group at once": usually a failed or partial directory sync. Fix the sync first; if the change is real, update past the safety limit (type SYNC). Leaving queues the removal profiles of the group policies.

## Printing (pilot)

Status: **pilot.** Covered by automated tests with fakes. Not yet tested end to end against a real Samba print server or a
live PaperCut server: run the steps below on a test group first and record what you see. Contract:
`docs/strategy/PRINTING.md`. DMS does not install or host a print server; it connects to the CUPS or Samba server your
organization runs.

### Set up printing

1. **Check the agent.** PCs need agent 1.10.0 or newer. Build and activate it on Agent delivery and let the test PCs
   upgrade. Older PCs are shown as "refused: agent too old" and are picked up after they upgrade.
2. **Turn printing on.** Printing, Settings, "Turn printing on for this organization", Save. Leave "Who manages the
   printers" on DMS unless PaperCut Print Deploy hands out your printers.
3. **Add the print server to DMS.** Printing, Print servers, "Add a CUPS server" or "Add a Samba or Windows print
   server" (this opens Integrations). Enter only the name and the address and save. Do not enter a key: DMS makes and
   stores it in the next step. For a Windows print server leave the Samba/CUPS box off: DMS then only deploys
   connections to its shares and cannot create queues (skip step 4 for it).
4. **Prepare the print server (Ubuntu 22.04/24.04).** On Print servers, under "Prepare a new print server", for your
   server:
   1. "Make the key" (asks for your admin password). DMS stores the private key encrypted and never shows it; it shows
      only the public key.
   2. "Show the script": type the PC subnet (for example `192.168.10.0/24`), the DMS server address (so the connection
      test and SSH are allowed if DMS is outside that subnet) and, for SMB printers, tick the Samba box. Copy the script
      to the server, read it, and run `sudo bash prepare-print-server.sh`. The script installs CUPS (and Samba), makes
      the no-sudo `lpadmin` user with the public key, shares queues only to the subnet, sets the firewall when ufw is
      on, and prints the host key fingerprint and the CUPS certificate at its end.
   3. "Pin it": paste the SHA256 fingerprint the script printed. DMS then refuses a server whose key changes.
   4. Then "Import queues" reads what the server has (read only) and proves the connection.
   If you keep "Use encrypted IPP" on, paste the printed CUPS certificate into "CA certificate" of the print server (or
   install it on the PCs); the CUPS certificate is self-signed, so otherwise printing over ipps fails. Join the server to
   the domain yourself first if you want domain accounts for SMB shares; DMS does not do that.
   Appendix (only if you cannot run the script): set up by hand with `apt install cups samba`, `load printers = yes`,
   `printing = cups` and `printcap name = cups` in `smb.conf`, a normal user in `lpadmin` with no sudo and the public key
   in its `authorized_keys`, and read the host key with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256`.
5. **Import the queues.** Print servers, "Import queues" reads what the server already has (read only). Nothing changes on
   the server. Imported queues become printers you can edit.
6. **Add printers.** Printing, Printers, Add. Pick the kind: `ipp` (default, a CUPS queue or a printer that speaks IPP),
   `smb` (`\\server\queue`) or `tcpip` (direct, driver already on the PCs). To create a new queue on the server, use
   "Create queue" on Print servers (needs your password again); it is audited. To remove one, use "Remove queue" (also
   password-confirmed). Removing a queue never removes printers from PCs by itself: remove the printer in DMS first.
7. **Drivers for SMB printers.** DMS never uploads drivers to Samba. Either use `ipp` (no driver to manage) or upload the
   driver to the print server with Windows Print Management (Print Server, Drivers, Add driver) and set the same
   driver name on the printer in DMS. For `tcpip` and driver-dependent `smb` printers, install the driver package on the
   PCs first (a normal package from Software Packages).
8. **Assign to a group.** On the printer, Assignments, pick a group (or one PC) and save. Start with a pilot group.
9. **Check the PCs.** Printing overview and the Printing panel on the PC or group page show the status per printer. An
   `ipp` printer is `installed` within minutes. An `smb` printer is `pending_logon` until the next user sign-in. If a PC
   shows nothing, use "Sync now" on the PC and read the refusal text.

### PaperCut (optional)

DMS ships nothing of PaperCut and needs no PaperCut licence of its own. You use the PaperCut server and the client files
your organization already has.

1. In PaperCut, add the DMS server address to `auth.webservices.allowed-addresses` (System, Config editor) and create the
   web-services token and a health API key. Without this PaperCut answers 403 (see the incident below).
2. Printing, Settings, "Connect PaperCut" (Integrations): server address, client port 9191, API port 9192, your CA
   certificate if PaperCut uses a private one, the token and the health key, and tick that your organization is licensed
   for PaperCut. Save and test. The connector is read only (health, printers in error, username check).
3. Upload `pc-client-admin-deploy.msi` from **your own** `\\<papercut server>\PCClient\win` as a package (Software
   Packages) and choose it in Printing, Settings, "PaperCut client package". Deploy that package to the groups like any
   other. DMS then writes `config.properties` (`server-name`, `server-ip`, `server-port`) and the autostart entry on
   those PCs, and removes only what it added.
4. Use the username check on the PaperCut card to confirm that a few directory sign-in names exist in PaperCut. A name
   that PaperCut does not know prints under another account or is refused by PaperCut.
5. If PaperCut Print Deploy hands out the printers, set "Who manages the printers" to PaperCut Print Deploy: DMS then
   installs only the client settings and adds or removes no printer.

### Incident: a printer stays `pending_logon`

An `smb` printer is added as a machine-wide connection and Windows shows it at the **next user sign-in**. Ask the person to
sign out and in (or reboot the PC). If it is still missing after a sign-in: check the print server name resolves from the
PC, TCP 445 and 135 are open, the PC can open `\\<server>\<queue>` in Explorer, and the driver is on the server (see
"driver missing"). A PC that nobody signs in to never shows it: use `ipp` for those PCs.

### Incident: `refused_wpp`

Windows protected print mode is on, which blocks `smb` and `tcpip` printers. Change the printer to `ipp` (CUPS or the
printer itself). Do not turn protected print mode off only for DMS; that is your Windows policy to decide.

### Incident: `conflict_existing`

A printer with the same name already exists on the PC and DMS did not add it, so DMS never touches it. Rename the printer
in DMS, or remove the old one on the PC yourself. Do not expect DMS to adopt it.

### Incident: Windows 11 cannot add an SMB printer from Samba (RPC over TCP)

Windows 11 uses RPC over TCP with packet privacy for printing. Samba's print service must be reachable over TCP:
- On the print server open **TCP 135** (the endpoint mapper) and the **dynamic RPC range** Samba uses, or pin it in
  `smb.conf` and open only that range (for example `rpc server dynamic port range = 49152-49200`; restart `smbd`).
  Also TCP 445 for SMB.
- **Never** turn on the named-pipe workaround (`RpcUseNamedPipeProtocol`) or turn off `RpcAuthnLevelPrivacyEnabled` on the
  PCs. DMS refuses these settings in policies and Group Policy on purpose: they weaken Point and Print.
- If it still fails, use `ipp`: add the same CUPS queue as an `ipp` printer (port 631 from the PCs). This needs no
  driver and no RPC.

### Incident: driver missing

An `smb` printer with a driver name shows `failed` "driver not installed" when the PC does not have the driver, and a
`tcpip` printer fails when the driver is not in the driver store. DMS never installs drivers from a path. Install the
driver as a package on the PCs first (deploy it to the same group), or switch to `ipp`. Standard users cannot install
drivers and DMS will not change that.

### Incident: agent too old

The PC shows "refused: agent too old". Printing needs agent 1.10.0 or newer. Build and activate a newer agent on Agent
delivery; the PC upgrades on its own and the next tick (5 minutes) sends the printers. Nothing else is needed.

### Incident: PaperCut answers 403

The PaperCut card shows "403" or "not allowed". PaperCut refused DMS's address. Add the DMS server address (the one PaperCut
sees, behind NAT the NAT address) to `auth.webservices.allowed-addresses` and save. Check the token and the health key.
If PaperCut uses a private CA, paste it into the connector. DMS refuses redirects and private addresses unless "Allow
private network" is on for the connector.

### Incident: nothing reaches a PC

Open the PC in Printing, read the refusal (printing off, agent too old, not Windows, decommission running). A PC that is
refused is picked up by the tick after the cause is fixed. Check Jobs for the `print_sync` job and its result. Printing
jobs are never retried automatically, because the next tick sends the current state anyway.

## Load test before a large roll-out
Use `tools/loadtest` (see its README) against a staging copy, never production: `php artisan dms:loadtest:devices seed --count=500 --out=devices.json` on staging (refused when APP_ENV=production), then `php tools/loadtest/dms-loadtest.php --base=https://staging/api/v1 --devices=devices.json --concurrency=50 --duration=300`, then `php artisan dms:loadtest:devices purge` and delete devices.json (it holds private keys). Requests are signed like real agents. SQLite and `php artisan serve` cannot carry concurrent load; use the production stack (PostgreSQL, php-fpm) with the configuration cached (`php artisan config:cache route:cache event:cache`).
- Refused requests are counted with the server's reason (`HTTP 401 replay_detected`, `invalid_signature`, `missing_signing_identity` ...). Many `missing_signing_identity` on Apache with threaded PHP (Windows) without cached configuration come from `.env` being read unsafely across threads, not from the devices.
- Rough capacity: the agent checks in about once a minute, so 2,000 PCs mean about 35 check-ins and 100 requests per second at peak. Measured on a Windows desktop with PostgreSQL 16 and cached configuration: about 40 requests per second with no errors (`tools/loadtest/README.md`).

## Monitoring with Prometheus
- Set `DMS_METRICS_TOKEN` to a long random value and scrape `https://<dms>/metrics` with `authorization: { type: Bearer, credentials: <token> }`. Without the token the endpoint answers 404.
- Suggested alerts: `dms_up == 0` or the scrape failing; `time() - dms_backup_last_success_timestamp_seconds > 2*86400` (no backup in two days); `dms_directory_sync_aborted == 1` or `time() - dms_directory_sync_last_finished_timestamp_seconds > 6*3600` (people who leave keep access); `dms_identity_lifecycle_aborted == 1`; `dms_queue_failed_jobs > 0` for 30 minutes; `dms_approval_requests_pending > 0` for a working day; `dms_metrics_errors > 0`.
- Device health stays in the dashboard; the metrics carry no device names on purpose.

## Remote install note
Standalone IP deployment scripts were removed from this project.

Use **Deployment Center -> Agent Delivery** to:
- activate a release,
- generate signed installer links/scripts,
- and roll out updates through managed job workflows.
