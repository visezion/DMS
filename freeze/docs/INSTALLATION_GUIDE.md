# DMS Freeze - Installation Guide

**Checked against the code on 2026-11-28. Not yet checked against a real installation.** Every command, parameter, path, exit code and name in this guide was
compared with `freeze/installer/install-engine.ps1`, `freeze/installer/uninstall-engine.ps1`, `freeze/scripts/build-release.ps1`, the engine, console and agent source and the
backend code. Nothing in it has been run on a protected machine: the installer scripts have never been executed, and the project has no Windows Enterprise, Education or
IoT Enterprise machine or VM. Treat each step as unverified until it has been followed on a lab VM (`TEST_PLAN.md`, T-01 to T-15) and corrected here.

Do not install DMS Freeze on the owner's development workstation. It is a Windows 10 Pro machine, on which the UWF provider cannot run
and the native provider does not exist.

## 1. Before you start

### 1.1 Supported targets

| Provider | Targets | Status |
|---|---|---|
| UWF | Windows 10 and 11 **Enterprise, Education, IoT Enterprise** (including LTSC variants as listed in `WINDOWS_COMPATIBILITY.md`), 64-bit | Implemented. Never run on a real UWF machine |
| Native driver | Windows 10 and 11 including Pro | **Blocked**: not implemented. The engine's native provider only detects a driver and reports `driver_not_installed` |

The engine accepts only these `EditionID` values, compared exactly: `Enterprise`, `EnterpriseN`, `Education`, `EducationN`, `IoTEnterprise`, `IoTEnterpriseS`,
`EnterpriseS`, `EnterpriseSN`. Windows Home, Pro, Pro Education, Server and `*Eval` editions are refused with `edition_unsupported`. Check the value in the registry
(`HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion`, value `EditionID`). `install-engine.ps1` still installs on such a device and prints a warning; the engine then
reports `edition_unsupported`, cannot freeze the computer, and the device shows as Unsupported. The installer refuses Windows older than 10 and 32-bit systems (exit code 2).

### 1.2 Decisions to make first

| Topic | Decision |
|---|---|
| Overlay type and size | RAM (UWF default) or disk; maximum size; warning and critical thresholds. UWF defaults are 1024 MB with warning at 512 MB and critical at 1024 MB. Setting a disk overlay needs UWF disabled in the current session. While the filter is on in the current session, an overlay `type` or `max_size_mb` that already is what the next session uses is not sent to UWF, so a rule that carries them can be pushed again to protected devices. A different type or size is refused up front with `state_conflict` and nothing is changed: thaw the device first, or leave them out. Thresholds are applied either way (finding S-7 in `IMPLEMENTATION_STATUS.md`). |
| Volumes | Which fixed volumes to protect. Removable media cannot be protected. Storage Spaces are not supported. |
| Exclusions | Only what you must keep. The engine always excludes its own data directories. It adds `dms_agent_state` (and `domain_trust` on a domain-joined device) unless the rule lists its own `exclusion_presets`: an explicit list, even an empty one, replaces those defaults, and maintenance windows need `dms_agent_state`, so keep it in the list. Do not add system paths (they will be refused). |
| Persistent spaces | Not available in this build: the engine refuses a non-empty list. Keep data in an exclusion, on an unprotected volume or on the network. |
| Domain joined? | Keep the `domain_trust` preset on (it is on by default for a domain-joined device). See `WINDOWS_COMPATIBILITY.md` section 4. |
| Page file and hibernation | Page file on an unprotected volume. Fast Startup off. Hibernation off or understood. |
| Antivirus | Ask the vendor how to run alongside a write filter; signature folders may need an exclusion (`defender_definitions` is an optional preset for Microsoft Defender). Reboot-to-restore is not a replacement for antivirus, EDR or backup. |
| BitLocker | Have recovery keys available before installing or changing modes. |
| Maintenance | Plan a maintenance window for software and Windows updates. Anything installed while protected is lost at restart. |
| Who recovers | Decide who holds `protection.recovery` and where the recovery material is kept. |

### 1.3 Requirements

- An elevated administrator on the device, and Windows PowerShell 5.1 (`powershell.exe`): the engine reads and changes UWF through it.
- UWF provider: the optional Windows feature `Client-UnifiedWriteFilter` ("Unified Write Filter" under "Device Lockdown"). The engine installs it with DISM when a `configure` request (a policy from the server) finds it
  missing; a standalone `dmsfreeze freeze` does not, so enable it yourself first. That can need a restart (the engine reports `restart_required`; the provider reason is `feature_pending_restart`).
- Free space for a disk overlay, or enough RAM headroom for a RAM overlay (budget memory for the operating system as Microsoft advises).
- Every user account has a password if you intend to use UWF servicing mode for Windows updates. (Servicing mode is reachable only through the engine's local API in
  this build: `ADMINISTRATOR_GUIDE.md` section 5.)
- For managed installs: the DMS agent enrolled and checking in, **a protection-aware agent build** (it carries `Dms.Freeze.Client.dll` and `Dms.Freeze.Core.dll`), and an engine
  release uploaded to the server (`protection.releases`).

## 2. Server side (managed installs)

1. Deploy the DMS version that contains the Workstation Protection module.
   - Run `php artisan migrate`. The deploy scripts do (`docker-deploy.sh` and `deploy.sh` run `php artisan migrate --force`). The migrations `2026_11_27_1000xx` add the tables
     for protection state, events, commands, maintenance, releases and recovery, and the five permissions.
   - Build the front-end assets: `npm ci` and `npm run build` in `backend/`. `docker-deploy.sh` always does it. `deploy.sh` does it only with `ENABLE_ASSET_BUILD=1`.
   - Keep the scheduler running (`php artisan schedule:run` every minute, or the Docker `scheduler` container, or the `dms-scheduler` supervisor program). Without it no
     maintenance window opens.
   - The agent build needs the engine sources: the agent project references `freeze/src/Dms.Freeze.Client`. Docker deployments mount them with `FREEZE_DIR`
     (default `${APP_BASE}/repo/freeze`, read-only at `/var/www/freeze`). `build-agent.ps1` takes `-FreezeRoot`, `build-agent.sh` takes `--freeze-root`.
2. Build and activate a new agent release (Deployment Center, Agent Delivery), then update the agents on the pilot devices first. An older agent has no protection handlers,
   sends no `protection` report and shows as Unknown.
3. Make sure the five `protection.*` permissions exist and are assigned deliberately. `super-admin` receives all. Give `protection.recovery`
   to a small group.
4. Change the seeded administrator password (`admin@example.com` / `admin123` if the seed variables were not set), enable MFA, and require
   MFA by policy. API tokens from `POST /api/v1/auth/login` skip MFA (finding F-14).
5. Keep `DMS_DEVICE_REQUEST_AUTH_MODE` at its default, `required_for_signed_devices`, until every device signs its requests; then set `required_for_all`, which refuses every
   unsigned device request (finding F-03). A device's request-signing key is renewed by its own signed requests and expires only after a year without one (finding F-18,
   fixed on 2026-11-28). Before you switch, watch the Laravel log for "Legacy unsigned device request accepted." warnings for a week or so (a device that is switched off
   shows up only when it reports): each names a device (`device_id`, `reason`) whose requests would then be refused. For the reason `signing_key_expired`, renew the key with
   `php artisan dms:device-keys:renew <device id>`. A device without any key gets one only by enrolling again, which creates a new device record; do that before the
   engine is installed on it (`KNOWN_LIMITATIONS.md` section 6).
6. Use HTTPS with a certificate the devices trust. The agent's default fallback URL is plain `http://localhost`. Over plain `http` to another computer the agent withholds the engine's
   recovery key (`KNOWN_LIMITATIONS.md` section 6).
7. Build the engine release package with `freeze\scripts\build-release.ps1` (see section 3.3). In the dashboard open Workstation Protection, Engine & Driver Releases, and use
   the form "Register an engine release" (button "Register release"): version (for example `0.1.0`), channel (`stable`, `beta` or `canary`), platform `windows-x64`, and the zip file (up to 300 MiB; or a path below
   `storage/app/protection-engine-releases/`). The server computes the SHA-256 and the size. The release starts as `draft`; "Activate" makes it the active release of its channel
   and platform. The job carries a signed, expiring download link, the hash and the size.
8. Protection Settings: set the **artifact base URL** to an address the client PCs can reach (a link that points at localhost is refused with `public_base_url_unreachable`). Review
   the offline threshold (default 15 minutes), the command expiry (default 60 minutes), the maintenance concurrency limit (default 20) and whether approvers must be distinct.
9. Optional: set the local console password in Protection Settings, then push it to devices ("Push console password").
10. Back up the database and the application key separately (`RECOVERY_GUIDE.md` R9).

## 3. Device install

### 3.1 Managed (recommended)

1. Create a pilot group of devices on a supported edition. Do not start with the whole fleet.
2. Create a `workstation_protection` policy (see `ADMINISTRATOR_GUIDE.md` section 6) but **do not** assign it yet.
3. Deploy the engine to the pilot group: Protected Devices, select the devices, "Deploy engine" (or "Review deployment" on the release). Choose the release. The review page shows the exact device count.
   Devices that already run that version are skipped (`already_current`) unless you tick "Install even where the same version already runs".
4. What the device does with the `protection_engine_install` job: refuses it with `state_conflict` if the current session is protected; checks that the version is not lower than the installed
   one (`allow_downgrade` is needed otherwise); downloads the package; checks the size (`download_failed`) and the SHA-256 (`artifact_hash_mismatch`); unpacks it into
   `C:\Program Files\DMS Agent\engine-staging\<32-hex-id>\package` (the folder is restricted to SYSTEM and Administrators); runs `installer\install-engine.ps1` (with `-Upgrade` if an engine is already installed);
   asks the engine for its handshake and compares the version; keeps `install-engine.ps1` and `uninstall-engine.ps1` in `C:\Program Files\DMS Freeze\installer`. Success means all of that
   worked and the service answered with the requested version.
5. Check that the device shows the engine version in its report.
6. Confirm the device is **not** yet protected: `requested_mode` empty ("none yet"), `effective_state` `unprotected` (or `unsupported` on an unsupported edition).
7. Assign the policy. The agent routes the `workstation_protection` rule to the engine's `configure`. Because `initial_mode` applies only when the engine has never had a requested mode,
   the first assignment sets the initial mode. `frozen` starts protection at the next restart: the device shows Pending restart until you restart it (Protected Devices, "Restart").
8. Follow section 4 and verify.

### 3.2 Manual or scripted

Unpack the release zip (section 3.3) on the device. From an elevated Windows PowerShell prompt in the unpacked folder:

```
powershell -ExecutionPolicy Bypass -File .\installer\install-engine.ps1
```

Parameters of `install-engine.ps1`:

| Parameter | Meaning |
|---|---|
| `-SourceDirectory` | Folder with `Dms.Freeze.Service.exe` and `dmsfreeze.exe`. Default: `..\bin` next to the installer folder |
| `-InstallDirectory` | Program folder. Default: `C:\Program Files\DMS Freeze` |
| `-Upgrade` | Replace an existing installation and keep its data. Without it an existing service is refused (exit code 2) |
| `-AddToPath` | Add the install folder to the machine `PATH`, so `dmsfreeze` works from any new prompt. Without it, run `"C:\Program Files\DMS Freeze\dmsfreeze.exe"` |
| `-HandshakeTimeoutSeconds` | How long to wait for the engine to answer after it starts. 10 to 600, default 90 |
| `-WhatIf` | Show what would be done without doing it |

What the script does, in order:

1. Checks elevation, Windows 10 or later and a 64-bit system, that both programs are in the source folder, and that every `bin\` file listed in `SHA256SUMS` is there and matches (a file that is not listed is not checked; it only warns when
   `SHA256SUMS` is missing). Warns if the edition is not on the list.
2. Creates `C:\ProgramData\DMS\Freeze` with `state`, `events`, `logs` and `secrets`, readable only by SYSTEM and Administrators. Writes a transcript to
   `C:\ProgramData\DMS\Freeze\logs\install-<yyyyMMdd-HHmmss>.log`.
3. On an upgrade: stops the service and copies the current folder to `<InstallDirectory>.previous-<yyyyMMdd-HHmmss>`.
4. Copies `bin\*` to the install folder (SYSTEM and Administrators full control, Users read and execute) and registers the event log source `DMS Freeze`.
5. Registers the Windows service `DmsFreeze` ("DMS Freeze Engine": LocalSystem, automatic start, depends on `Winmgmt`) and sets failure recovery: restart after 5, 30 and 60 seconds,
   counter reset after one day, an exit with an error counts as a failure.
6. Starts the service and runs `dmsfreeze.exe hello --json` until the engine answers with `name` `dms-freeze-engine` and `api_version` 1. If it does not, a fresh install is rolled back
   (service deleted, program folder removed; the data folder, the `PATH` entry that `-AddToPath` added and the event log source stay) and an upgrade is restored from the backup copy. A good upgrade deletes the backup.

Exit codes: 0 installed, 1 failed, 2 the source folder, its files, the Windows version or the existing service are not acceptable, 3 the engine did not answer the handshake, 5 not elevated. A parameter that
PowerShell itself rejects (an unknown name, or a `-HandshakeTimeoutSeconds` outside 10 to 600) is refused before the script runs, so its exit code comes from PowerShell, not from this list.

Things to know:

- The script does not look at the protection state and does not enable protection. Run it in a thawed or maintenance session: files installed under `\Program Files` while a volume is
  protected are discarded at the next restart (contract issue C-9). The DMS job refuses to run in a protected session; the script does not.
- On first start the engine creates its 32-byte recovery secret (DPAPI `LocalMachine`). In managed mode it goes to the server once. For a standalone install see `STANDALONE_DEPLOYMENT.md`
  (there is no export command).
- The script does not copy `uninstall-engine.ps1` to the install folder. Keep the release folder if you want to uninstall by hand.
- No hidden service, process or driver is installed.

### 3.3 The release package

`freeze\scripts\build-release.ps1` builds and tests `freeze\Dms.Freeze.sln`, publishes the service and the console self-contained for `win-x64` (the device needs no .NET installation) and
writes `freeze\dist\dms-freeze-<version>-win-x64.zip` plus `.zip.sha256`. Parameters: `-Configuration` (default `Release`), `-OutputDirectory`, `-SkipTests`, `-KeepStaging`. The version comes from
`freeze\Directory.Build.props`. It installs nothing. The zip contains one folder `dms-freeze-<version>-win-x64` with `bin\`, `installer\` (both scripts), `VERSION`, `INSTALL.txt`,
`dependencies.txt` and `SHA256SUMS`. The package is not code-signed (no certificate exists): the hash is the only integrity check, so compare the `.zip.sha256` value with a trusted copy.

## 4. First protection (UWF provider)

For a managed device the policy rule calls the engine's `configure`; for a standalone device `dmsfreeze freeze` calls `set_mode` on a default configuration. A `set_mode` request skips steps 3, 4 and 6: it
does not install the UWF feature (it fails with `provider_unavailable` when the feature is missing), does not touch Fast Startup and does not change the overlay. The engine works in this order and
stops at the first failure, so read the events (`dmsfreeze events`) if something stops:

1. Validates the configuration. Every exclusion is checked against the deny-list **before** anything is applied; one denied entry (`exclusion_denied`) fails the whole request.
2. Selects the provider. An edition that is not on the allow-list ends here (`edition_unsupported`).
3. Installs the `Client-UnifiedWriteFilter` feature if it is missing (`dism /online /Enable-Feature /FeatureName:Client-UnifiedWriteFilter /All /NoRestart`). This can end with
   `restart_required`; restart and send the request again.
4. If `disable_fast_startup` is true, sets `HiberbootEnabled` to 0 and reads it back. A Group Policy that forces Fast Startup on is reported as a warning. The catalog preset sets the key to true; a rule that leaves it out does not turn Fast Startup off, and the diagnostics preflight then fails the `fast_startup` check.
5. Adds the exclusions, the engine's own four directories first (they are created first; the folders must exist when the exclusion is added), and reads the list back. UWF applies exclusions,
   the filter and volume protection at the next restart, so a first enable activates them together; an exclusion added while protection is already active is not effective until a restart.
6. Applies the overlay (type, maximum size, thresholds) and reads it back. Thresholds read back from the current session only; a difference is a warning. (A `configure` request that carries `servicing_mode` also sets UWF servicing mode for the next session at this point; only the engine's local API can send that key.)
7. For `frozen`: protects the configured volumes and enables the filter for the next session, then reads both back (`verification_failed` if the provider does not confirm).
8. Restarts only if the request asked for it. The policy rule never restarts; use "Restart" or `dmsfreeze restart`.
9. After the restart the engine reads the current session back. `effective_state` is `protected` when the filter is enabled and every configured volume is protected in this session. The engine also
   checks that its own data directories are excluded in this session. If one is not, `effective_state` stays `protected` but the report carries `state_not_durable` (critical): the server shows the device as
   Error, and the engine refuses recovery codes until the next restart.

Side effects that UWF itself makes the first time it is enabled (Microsoft): paging files, system restore, SuperFetch, file indexing, fast boot and
the defragmentation service are disabled; the `bootstatuspolicy` BCD setting becomes `ignoreallfailures`. After the filter is enabled and the
machine restarted, Windows Update, Store update, registry reorganisation and the maintenance hour are disabled until servicing mode or a thawed session. The engine reports these
(`providers[].details.first_enable_side_effects`, diagnostics check `uwf_side_effects`) and does not undo them.

## 5. Verify the installation

On the device, from an elevated prompt:

| Check | Command | Expected |
|---|---|---|
| Service | `Get-CimInstance Win32_Service -Filter "Name='DmsFreeze'" \| Select-Object State, StartMode, StartName` | `Running`, `Auto`, `LocalSystem` |
| Engine answers | `dmsfreeze hello` | `dms-freeze-engine 0.1.0, API version 1`, install id, operating mode `standalone` or `managed`, modes this build can enforce (`frozen`, `thawed`, `thawed_restarts`, `maintenance`, `emergency_recovery`), password set or not |
| State | `dmsfreeze status` | See the table below |
| Pre-flight | `dmsfreeze diagnostics` | `[ok  ]` lines; read each `[warn]` and `[FAIL]` |

What `dmsfreeze status` should show after the restart that activates protection (the same fields are in the report the server shows):

| Line | Expected |
|---|---|
| `Provider` | `uwf` |
| `Requested mode` | `frozen` |
| `Protection (now)` | `protected` |
| `Restart required` | `no` |
| `Volume C:` | `protected now yes, at next restart yes` for each configured volume |
| `Overlay` | type, used and maximum size, status `normal` |
| `Exclusions` | at least the engine's directories counted (file/folder count above 0) |
| `Windows` | the edition ID you expected |
| `CRITICAL` or `Warning` lines | none, or understood. `[state_not_durable]` means wait for the next restart |

On the server: the device shows **Protected** on Protected Devices, with the engine version, provider `uwf`, `requested_mode` `frozen`, overlay `normal`, and `restart_required` false. A functional
test belongs on a lab device only: create a file, restart, confirm it is gone.

## 6. Upgrade and rollback

- Engine upgrades are installed like a first install. The `protection_engine_install` job is refused with `state_conflict` while the current session is protected (a session in a maintenance window is
  thawed and passes the check, but the server does not offer an engine install as a maintenance task). To upgrade a protected device: thaw it with a restart ("Thaw now (restart now)"), install,
  freeze it again. Upgrading inside a maintenance window is a later-phase item.
- By hand: run `install-engine.ps1 -Upgrade` from the new release folder, in a thawed or maintenance session. The data folder (identity, recovery key, local password, state) is kept.
- A version lower than the installed one is refused (`state_conflict`) unless the job carries `allow_downgrade`. In the dashboard tick "Allow a rollback to an older release" on the deploy form
  (also available as `allow_downgrade` in the API for `engine_install` and `POST /releases/{id}/deploy`). Without it the server skips devices on a newer engine with `downgrade_not_allowed`. Pre-release
  versions compare as lower than the same release version.
- After the upgrade confirm `dmsfreeze hello` shows the new version and that the mode, exclusions and recovery secret survived. If the upgrade changes the local API version, the agent and engine
  must support the combination; additive changes keep version 1.

## 7. Uninstall

Follow `RECOVERY_GUIDE.md` R4. The engine itself has no uninstall operation. Two things refuse while any volume is protected in the current or the next session, while a maintenance window runs, while a
restart is pending, or when the state cannot be read: the job `protection_engine_uninstall` (`state_conflict`; it also needs an approval) and `uninstall-engine.ps1` (exit code 4).

`uninstall-engine.ps1` parameters: `-InstallDirectory`, `-RemoveData` (also delete `C:\ProgramData\DMS\Freeze`; the server's copy of the recovery key then stops being useful, and the new engine's key is accepted as `RECOVERY_GUIDE.md` R9 describes),
`-EngineUnreachableOverride` (only for an engine that cannot be reached at all; logged to the Application event log, event 9001), `-StopTimeoutSeconds` (10 to 600, default 60), `-WhatIf`.
Exit codes: 0 removed or nothing to remove, 1 failed, 4 refused, 5 not elevated. The write filter and the Windows settings it changed are left as they are.

## 8. Troubleshooting by reason code

| `providers[].reason` | Meaning | Action |
|---|---|---|
| `not_windows` | Not a Windows device | None |
| `edition_unsupported` | Edition is not on the allowlist | Use a supported edition or wait for the native provider |
| `feature_not_installed` | `Client-UnifiedWriteFilter` is missing | Let the engine install it (a policy from the server does it), or enable the Windows feature yourself |
| `feature_pending_restart` | Feature installed, restart needed | Restart |
| `tool_missing` | `uwfmgr.exe` not found | Check the feature install; WMI may still work |
| `not_elevated` | The engine could not run elevated | Check the service account |
| `probe_failed` | The provider could not be read | Collect diagnostics (`RECOVERY_GUIDE.md` R12); the device shows `unknown` or `error`, never `unprotected` by default |
| `driver_not_installed` | Native driver absent | Not available yet; this build has no driver |
| `driver_version_mismatch` | Engine and driver versions differ | Not reachable today (no driver exists) |
| `disabled_by_policy` | Defined in the contract; this build never reports it | None |

Errors of the `protection_engine_install` job:

| `error_code` | Cause |
|---|---|
| `invalid_request` | A field is missing or malformed (`version`, `artifact_url`, `sha256`, `size_bytes`) |
| `state_conflict` | The session is protected, or the version is lower and `allow_downgrade` is not set |
| `download_failed` | The package could not be downloaded, or its size is not the announced size. Check the artifact base URL |
| `artifact_hash_mismatch` | The SHA-256 does not match. The package was not used |
| `install_failed` | The package has no `installer\install-engine.ps1` next to `bin\`, the staging folder could not be made safe, or the installer failed or the engine does not answer |
| `not_elevated` | The installer exited with code 5 |
| `timeout` | The installer did not finish in 15 minutes |
| `verification_failed` | The engine runs, but reports another version than requested |

Error codes returned to the server are listed in contract section 6 (for example `edition_unsupported`, `not_elevated`, `exclusion_denied`,
`state_conflict`, `maintenance_active`, `restart_required`, `overlay_critical`, `overlay_exhausted`, `verification_failed`, `artifact_hash_mismatch`).
