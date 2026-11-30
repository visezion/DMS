# DMS Freeze - Known Limitations

Status: 2026-11-28 (integration). This list is meant to be uncomfortable. A limitation that is not written here is not thereby absent.

## 1. Environment blockers (why validation is missing)

| Blocker | Effect |
|---|---|
| The Windows Driver Kit is not installed; it is used from its NuGet package (`driver/BUILD.md`). | The driver builds and is checked statically here, but the Visual Studio driver project type and the WDK's own Visual Studio integration are not available; `driver/build.ps1` calls the compiler directly. |
| **The kernel driver is a Phase 4 pass-through prototype.** | It attaches to one test volume and passes everything through. It has not been loaded on any machine, has no copy-on-write and protects nothing. A status tool that keeps `\\.\DmsFreezeFlt` open while the last filtered volume detaches stops the control device from being recreated until the handle closes (status only; I/O is unaffected). |
| **No driver-signing certificate** (no EV certificate, no Hardware Dev Center account). | A kernel driver cannot be loaded with Secure Boot on or shipped. |
| **No disposable test VMs and no lab.** | No protection has been validated on any Windows machine. Only automated tests with fakes, and read-only probes of the development host, have run (`TEST_RESULTS.md`). |
| **The development host is the owner's primary workstation: Windows 10 Pro 19045, not elevated.** | UWF is not available on Pro. State-changing commands are forbidden by the safety rules (`dism /enable-feature`, mutating `uwfmgr`, `bcdedit`, `sc create`, `pnputil`, `manage-bde`, `shutdown`, `diskpart`, VHD creation, driver or service installation). |
| No Windows Enterprise, Education or IoT installation; no domain controller; no BitLocker or Secure Boot lab. | UWF behaviour, domain trust, BitLocker and Secure Boot are untested. |
| No WinDbg setup, no Driver Verifier runs, no HLK. | Nothing can be said about stability or certification. |
| One browser engine only. | The dashboard pages were looked at once in headless Microsoft Edge (Chromium), at desktop and phone widths, in an isolated copy (`TEST_RESULTS.md` section 5.5), and the defects found were fixed. Firefox and Safari, tablet widths, keyboard and screen-reader use and a real deployment were not checked. The layout fixes rely on CSS `:has()` and `contain: inline-size` (Chrome and Edge 105, Safari 15.4, Firefox 121 or later); in an older browser a protection page can again grow wider than the window. |

Consequence: every statement of the form "the engine does X on Windows" in the documents is a statement about code that has run only against
fakes, synthetic samples and read-only probes. It is not a statement about a protected machine.

## 2. What reboot-to-restore does not cover

1. **It is not antivirus, EDR or backup.** Malware executing in a session can steal data, encrypt network shares or persist outside the protected volumes before the restart.
2. **Firmware and boot components.** UEFI/BIOS, the boot sector, partition tables and the EFI system partition are not protected. UWF cannot protect hidden partitions.
3. **Unprotected volumes, removable and external media.** UWF does not protect removable drives, USB devices or flash drives. Other fixed volumes are protected only if configured.
4. **Network shares and cloud state.** Server-side state, cloud accounts, synchronised folders and identity providers are not rolled back. A synchronised folder can be inconsistent after a restore.
5. **Data loss by design.** Everything a user writes to a protected volume is discarded at restart. Users need an explicit place to keep work (an unprotected volume, a UWF exclusion or a network location; persistent spaces do not exist yet, see section 5).
6. **Remnants outside the filter.** On the UWF provider the pagefile, hibernation file and crash dumps are not filtered and can hold fragments of a discarded session (threat DAT-1).
7. **Anything running with Administrator or SYSTEM rights** can disable the filter, stop the engine or edit its state.
8. **DMS Freeze is not a deception tool.** No hidden processes, no hidden service, no evasion, by design.

## 3. UWF provider limits (Microsoft documentation)

| Limit | Detail |
|---|---|
| Editions | Windows Enterprise, Education and IoT Enterprise only. Home and Pro are not supported. **Pro Education is not listed**; treated as unsupported and untested. The engine matches the `EditionID` exactly against an allow-list and refuses everything else with `edition_unsupported`. |
| Windows 11 | The overview text says Windows 10; the CSP says "Windows 10, version 1709 and later". No sentence found that states Windows 11 support for the overview. |
| Storage | No Storage Spaces; up to 16 TB protected; removable media not protected; exFAT and other file systems can be protected but have no file exclusions or commit. |
| Early boot | NTFS journal files can be written to a protected volume before UWF starts protecting it. |
| Fast Startup | Not supported. With it on, a shutdown does not clear the overlay. |
| First enable | Disables paging files, system restore, SuperFetch, indexing, fast boot and defragmentation; sets `bootstatuspolicy` to `ignoreallfailures`. Microsoft states these are not turned back on automatically if UWF is later disabled, so a device that was once protected keeps those changes when thawed. The engine reports them (`first_enable_side_effects`) and does not undo them. |
| After enable | Windows Update, Store updates, registry reorganisation and the maintenance hour are disabled until servicing mode or a thawed session. |
| Servicing mode | Needs every user account to have a password; clears the overlay and restarts. The engine can set it through its local API only (`configure` with `servicing_mode`); the console, the agent and the server do not offer it. |
| Overlay | Default 1024 MB RAM; exhaustion makes writes fail, can make the device sluggish, a normal shutdown can take up to an hour or longer; Windows 10 19H1 and later restart automatically at the maximum. Setting a disk overlay needs UWF disabled in the current session: while the filter is on, the engine refuses a request whose overlay type or size differs from the next session's (`state_conflict`, nothing is changed first) and accepts the same value again without calling UWF (finding S-7). |
| Exclusions | Effective only after a restart; the folder must exist; they do not reduce overlay use; excluded files deleted through Explorer can fail because the Recycle Bin is not excluded; a defined never-exclude set (hive files, `NTUSER.DAT`, `bootstat.dat`, volume root, `\Windows`, `\Windows\System32`, `\Windows\System32\Drivers`, paging files). While the current session is protected, an exclusion added now is not durable until the next restart; the engine reports `state_not_durable` for its own directories. |
| Date and time | The time cannot be permanently set to the past while the system drive is protected. |
| Page file | Supported only on an unprotected volume. |
| HORM | Not used; not available on Windows 11 24H2 and later with VBS on. |
| Not documented | BitLocker compatibility, Safe Mode behaviour, behaviour of a junction inside an excluded folder, and how UWF interacts with third-party volume filters. All need lab evidence. |
| Output formats | The text output of `uwfmgr.exe` is not specified by Microsoft. The engine reads UWF through CIM and uses `uwfmgr.exe` only as a fallback. Both parsers were tested with synthetic samples, not with output captured from a UWF machine. |

## 4. Native driver limits (Phase 5: written, never run on a real machine)

- **Phase 5 is unproven.** `driver/` holds the Phase 5 volume filter (RAM overlay, protocol 2) and the engine's native provider drives it, but the driver has **not been loaded on any machine** and the provider has only run against fakes (`driver/README.md`, `IMPLEMENTATION_STATUS.md` D3). Treat every native behaviour below as designed, not observed. Windows Pro and Pro Education devices can only be protected once the driver passes the VM lab and is release-signed.
- **The system/boot volume is not protected in Phase 5.** The engine refuses it (`system_volume_not_supported`), so a device cannot be frozen as a whole: only secondary volumes. The engine's own state therefore stays on an unprotected volume and is durable. Phase 6 is the system volume.
- **RAM overlay only.** A disk overlay is refused (`overlay_type_not_supported`). One overlay budget is shared by every protected volume (split evenly, 16 to 16384 MiB per volume, the driver also caps at a quarter of RAM). When the overlay is full, writes to the volume fail until the restart.
- **Test-signed only.** The driver loads only on a computer started with test signing (and, for Secure Boot, only with it off). The release package says `"signing": "test"`. The engine refuses to install it when test signing is known to be off and never changes boot settings. A release signature is Phase 7.
- **Safe Mode is unprotected.** The driver is not registered for Safe Mode (decision OQ-D2), so a restart into Safe Mode is an unprotected session.
- **No file or registry exclusions, no commit, no servicing mode** for the native provider (`provider_unavailable`). An exclusion on a protected volume is refused; on an unprotected volume it is accepted and has no effect (the volume persists anyway).
- A volume with a paging file, hibernation file or crash-dump target is refused; the check reads the paging and crash-control settings and looks for `pagefile.sys`, `swapfile.sys` and `hiberfil.sys` in the volume root, so a paging file created later on a protected volume is not noticed until the next configure.
- Only one engine at a time should write `Parameters\Volumes`; the values are read when each volume starts, so a change always applies at the next start of that volume (normally a restart) and `restart_required` stays true until the driver reports it in force.
- Removing the driver out from under a configured volume is the dangerous case: a volume whose `UpperFilters` names a missing service cannot start. The engine heals this (removes only its own entry) at start and before configuring, and `uninstall-engine.ps1` removes the entries before the package; but while the engine is not running nothing heals it, and the manual way out is to remove `DmsFreezeFlt` from that volume device's `UpperFilters` and restart the device.
- Configuring with the control device missing and the driver service running leaves the current session unknown (never "unprotected").
- Volume-class filter, single-disk NTFS volumes only in the first release. No dynamic disks, no spanned volumes, no Storage Spaces.
- No path or registry exclusions at block level. Persistent spaces replace them; engine state needs a medium outside the protected volume (open question OQ-D1).
- Safe Mode is expected to be unprotected unless the driver is added to the SafeBoot keys (open question OQ-D2).
- Crash dump and hibernation writes bypass the filter. Pagefile and dump file must be off protected volumes, or dumps off.
- Fast Startup and hibernation must be off.
- BypassIO must be vetoed; TRIM and offload writes are intercepted.
- A volume-level filter does not see writes sent straight to the disk device (raw disk handle, SCSI or ATA pass-through). That path needs administrator
  rights and is accepted in the first release; a disk-level filter would see it at a higher price (`DRIVER_DESIGN.md` section 3.3).
- The reference engine cannot shrink an overlay within a session, has 32-bit slot numbers (at most 2^32 - 2 blocks, 16 TiB at 4 KiB blocks), does not scrub or
  encrypt overlay data, is synchronous (no asynchronous I/O), and is verified only with MSVC on x64 (`STORAGE_ENGINE_DESIGN.md` section 17). It runs in user mode only.
- A disk overlay may not be a file on the protected volume. A disk overlay holds plaintext unless its medium is protected.
- Needs a Microsoft signing route; production likely needs HLK/WHCP. Attestation signing is documented as for testing only, cannot go to Windows Update for retail, and is not accepted for filter drivers on Windows Server 2016 and later.
- A fault in a boot-start filter can stop Windows from starting. Recovery is offline (`RECOVERY_GUIDE.md` R11), unproven.

## 5. What this build of the engine does not do

| Not supported | Detail |
|---|---|
| Mode `thawed_locked` | The engine refuses it (`set_mode` and `initial_mode`) with `invalid_request` ("not supported in this build"): there is no session restrictor. The dashboard shows it disabled. Even when built it restricts ordinary interactive use; it does not lock keyboard and mouse as the compared products do (open question OQ-2). |
| Mode `audit_only` | Refused the same way (no change auditor). |
| `lock_users` in maintenance | Refused with `invalid_request`. The server therefore defaults `lock_users` to false for schedules and commands. A schedule or command that sets it to true fails when the window starts. |
| Persistent spaces | Only with the native provider, which does not exist. The engine refuses every non-empty `persistent_spaces` list with `provider_unavailable`. The server and the pages accept and display the setting, so a request is refused by the device, not by the server. Keep data in a UWF exclusion, an unprotected volume or on the network. |
| Tray application and status display for standard users | There is none. The engine pipe is closed to standard users, and the console is a command-line tool that needs an elevated prompt for every command. |
| Standalone configuration | The console has no `configure` command. `dmsfreeze freeze` on a never-configured engine protects the system drive with the default exclusion presets and leaves the overlay at the UWF defaults. It does not install the UWF feature or turn Fast Startup off (only a `configure` request does): enable the feature and set `HiberbootEnabled` to 0 first. Other volumes, a disk overlay or extra exclusions need the DMS server or a custom client built on `Dms.Freeze.Client`. |
| Standalone recovery codes | The console never prints the recovery key, and there is no export command. A standalone engine has no usable offline recovery codes; use R3 of `RECOVERY_GUIDE.md`. |
| Windows Update handling | There is no dedicated task type and no idle-time task. A script task (`run_command`) inside a maintenance session is the way. |
| ARM64 | The server accepts a `windows-arm64` release record, but the release script builds `win-x64` only and nothing was tested on ARM64. |
| Uninstall script for a hand-installed engine | `install-engine.ps1` copies `bin\` only. The agent copies `uninstall-engine.ps1` into `C:\Program Files\DMS Freeze\installer\` after it installs an engine. For an engine installed by hand keep the release folder; otherwise `protection_engine_uninstall` fails with `install_failed`. |
| Code signing | The engine package, its scripts and the agent build are not code-signed (no certificate). Integrity relies on the SHA-256 and size the server computes and sends in the signed job, which the agent checks before it unpacks anything. |

## 6. DMS integration limits

| Limit | Detail |
|---|---|
| Updates to protected devices | A software job, `run_command` or `update_agent` pushed to a device whose current session is protected still runs and still reports success, with a `protection_notice` (`changes_discarded_on_restart`). The change is discarded at the next restart. Use a maintenance window (C-9). |
| Upgrading a protected device | `protection_engine_install` is refused with `state_conflict` while the current session is protected (and not in maintenance). Thaw the device and restart it, install, then freeze it again. Upgrading inside a maintenance window is a later-phase item. A rollback to an older engine needs `allow_downgrade` ("Allow a rollback to an older release"); otherwise the device refuses it, and the server skips devices on a newer engine with `downgrade_not_allowed`. |
| Removing things from a protected device | `protection_engine_uninstall` and `uninstall-engine.ps1` refuse while any volume is protected now or for the next session. `uninstall_agent` refuses (`state_conflict`) while a volume is protected now, or when the engine is installed but its state cannot be read. The server does not refuse in advance; the device answers. |
| Maintenance deadline | When the deadline passes (the engine checks every 30 seconds), it re-requests the prior mode for the **next** boot and also asks for a restart per `on_deadline`. The default is `if_no_users`: if somebody is signed in the engine keeps asking every 15 seconds for up to 24 hours; when nobody is signed in it starts a restart with a 120-second countdown. The reboot-loop guard (more than four engine-requested restarts in 60 minutes) can drop the restart. Until the restart the session stays thawed, and a device that was thawed before the window stays thawed. |
| Minimum restart delay | Every restart or shutdown the agent starts waits at least 10 seconds, whatever `delay_seconds` or `restart_delay_seconds` says, so that the job result is posted first. A `power_action` result reports `requested_delay_seconds` next to the delay used. A `force` inside the `restart` object of a job payload is ignored: jobs never bypass the engine's reboot-loop guard. |
| One software job at a time | A device runs one software job or maintenance task at a time. A software job that arrives while a task runs gets a transient failure (`E_TRANSIENT`) and the server retries it. |
| Recovery key withheld | If the agent's server address is plain `http` to another computer, the agent withholds the engine's recovery key: `recovery_key` is `null` and `errors[]` carries a warning with code `internal_error` ("The recovery key was withheld because the DMS server address is not https..."). The server then has no key for the device and cannot compute recovery codes (`recovery_key_unavailable`). `https` and loopback addresses send the key. Setting `DMS_ALLOW_INSECURE_RECOVERY_KEY=true` on the agent sends it over plain http; do that only on a closed network. The engine keeps the key until a server acknowledges it, so nothing is lost. The shipped default server address is `http://localhost/api/v1/`. |
| Signature bypass | With `DMS_SIGNATURE_BYPASS=true` on a device the agent refuses every protection job and the `workstation_protection` rule (`unauthorized`), because nothing proves who sent them. |
| Latency | The agent polls (default 60 s). There is no push channel. Offline devices receive nothing until they reconnect. |
| Scheduling | The module adds its own maintenance scheduler and blackout periods. DMS still has no dynamic groups, no rings and no staged rollout. A schedule needs the server to open a window; once it has started, the agent runs the signed tasks from its own state. |
| Recovery codes | The server holds the secret. Database and application key together disclose every device's recovery capability. The first key a device delivers is stored. A report with a different key id replaces it only when the request is signed with the device's registered key (event `recovery_key_rotated`). In an unsigned request the new key is refused, not acknowledged, and the stored key is kept (critical event `recovery_key_refused`). A device that does not sign its requests, or whose signing key has expired (F-18), therefore needs an administrator to forget the stored key ("Forget stored key" in the Recovery code panel of the device page) before its new key is accepted, for example after a reinstall that removed the engine's data. No code can be produced until that key arrives. The server allows forgetting only after such a refusal (`409 no_refused_recovery_key` otherwise), because the engine sends a key only until it is acknowledged and a forgotten key it already delivered would never come back. This differs from `SECURITY_MODEL.md` SR-03 (first write wins), because the engine makes a new key under the same install id when it cannot unprotect its stored one (finding S-5). |
| Enrolling a device again | Enrollment always creates a new device record; the old record keeps the history, the protection state and the stored recovery key. The engine on the device has already had its recovery key acknowledged and never sends it again, so the new record gets no key and no recovery code can be produced for the device (`recovery_key_unavailable`) until the engine is reinstalled with its data removed (`RECOVERY_GUIDE.md` R4), which makes a new key. Enroll a device again, if it needs a signing key (an agent enrolled without one, F-03), before the engine is installed on it, and renew an expired key with `dms:device-keys:renew` instead of enrolling again (F-18, section 8). The agent enrolls again by itself when the server answers its check-in with 404 and an enrollment token is still configured, so deleting a device that runs the engine has the same effect. |
| Report freshness | A report is a snapshot at check-in; an offline device shows Offline even if it is protected. |
| Legacy agent weaknesses | Plaintext signing keys, memory-only replay set (protection jobs add a durable `command_id` journal), unsigned restore manifests, `run_command` on by default, optional hash checks for older job types (`IMPLEMENTATION_STATUS.md` F-01 to F-17). They affect any feature that rides on the agent. |
| Legacy UWF rule | The old `uwf` rule reports compliance incorrectly (U-1 to U-9). It must not be used to judge protection; the module never does. The profile name `deepfreeze_fast` carries a competitor's trademark; the neutral name is `full_restore_fast` and the old name is accepted as an alias. |
| Tenant isolation | The tenant tests skip in standalone mode (the default). The protection tenant tests run with `DMS_STANDALONE_MODE=false` (`TEST_RESULTS.md`). The web pages, approvals and recovery lists have no dedicated tenant-isolation test. |
| AI assistant | Sends data to the configured model provider; its guardrails use substring deny-lists. For protection it may propose three fixed actions only (refresh status, collect diagnostics, re-freeze); the re-freeze needs two approval steps (a plan approval and a command approval). No live model was run against the new context. |
| Audit | Append-only triggers can be dropped by a database administrator; the hash chain is unverified and can fork. |
| Approvals | Engine uninstall and emergency recovery codes always need an approval from a user with `protection.recovery`. By default the person who requests one can approve it themselves. Tick the Protection Settings option "The person who asks for an uninstall or an emergency recovery code cannot approve their own request" (`protection.approvals.require_distinct_approver`, off by default) to force a second person. The pages say which of the two applies (finding S-6). |
| Limits left after findings S-1 to S-7 | Findings S-1 to S-7 of `IMPLEMENTATION_STATUS.md` were fixed at integration; none of the fixes was checked on a device, and S-1, S-2 and S-6 were seen in a browser (`TEST_RESULTS.md` section 5.5). What stays limited: a device that does not sign its requests (F-03), or whose signing key has expired (F-18), can still report state and deliver a first recovery key without proof, and a different key from it is refused until an administrator forgets the stored key (S-5). The server cannot resolve an 8.3 short name or check a junction, so it refuses names that look like short names and leaves junctions to the engine (S-3). While the write filter is on in the current session the engine refuses an overlay type or size that differs from the next session's (`state_conflict`, nothing changed) and accepts the same value without calling UWF (S-7). The console password hash is hidden on Job Detail and in the jobs API, but it is still stored in the job and sent to the device (S-2). A protection job is sent again from Workstation Protection and never re-run from the Jobs page (S-1). |

## 7. Open items from the agent integration

These are open items 3 to 6 of `IMPLEMENTATION_STATUS.md` ("DMS agent integration: deviations and open items"). Items 1, 2 and 7 were resolved at integration.

3. Nothing in the agent has run on a real Windows 10 or 11 Enterprise device with UWF. The real named pipe, `DirectoryAcl` on a real folder in a standard-user
   scenario, the Windows service installer, `shutdown.exe` and the engine's installer scripts are covered only by fakes, parse checks and dry runs. The acceptance runs
   of `TEST_PLAN.md` on a VM are still to do.
4. The owner-only ACLs on the agent's state folders are applied on a best-effort basis and tried again with every write. Links are refused, but the owner of a
   folder that a user created in advance is not checked.
5. The command journal lives in the same excluded folder as the maintenance state. The maintenance preflight checks that the `dms_agent_state` exclusion is in force
   in the current session; the journal handlers do not, so a `power_action` restart on a protected device without the exclusion loses its journal record at the
   restart it causes.
6. `agent/installer/windows-service-install.ps1` and the deploy scripts were checked by parsing and by a stubbed `dotnet`. They have not been run on a real
   Windows machine or on a production host.

## 8. Pre-existing DMS issues that matter for protection

These existed before DMS Freeze (`IMPLEMENTATION_STATUS.md` baseline section). Apart from F-18, which was fixed on 2026-11-28, they are not fixed by it, and they weaken the protection features that rely on them.

| Issue | Why it matters for protection |
|---|---|
| **API login ignores MFA** (F-14). `POST /api/v1/auth/login` issues a token with a password only. | Anyone with an administrator's password and a role with `protection.*` can freeze, thaw, restart or run maintenance through the API without a second factor. Limit who can create tokens. |
| **The seeded default administrator password** (F-15). `RolePermissionSeeder` creates `admin@example.com` with password `admin123` when `DMS_SEED_ADMIN_*` is not set. | Super-admin holds every `protection.*` permission. Change the password before any device is enrolled. |
| **The audit chain is not verified** (F-13). `audit_logs` stores a hash chain, nothing checks it, and it can fork under concurrency. | Protection audit entries (commands, approvals, recovery codes, releases) are not tamper-evident evidence. |
| **Device request signing is not enforced by default** (F-03). Devices without a signing key may send unsigned requests. | A forged check-in can still report protection state and events for such a device, and deliver a first recovery key for it. It can no longer replace a stored recovery key: a different key in an unsigned request is refused and recorded (`recovery_key_refused`) and the stored key stays (finding S-5). A forged first key is stored too, so the codes the server computes would not match the engine until the device's own key replaces it in a signed request or an administrator forgets it. `DMS_DEVICE_REQUEST_AUTH_MODE=required_for_all` closes this once every device signs; `INSTALLATION_GUIDE.md` step 5 says how to check that first. |
| A device's request-signing key expires after a year without a verified request (F-18, fixed on 2026-11-28). Until the fix every key expired one year after enrollment and nothing renewed it; now each verified request extends the key to a year from then. | A device that was offline for a year is treated as having no key: in the default mode its requests are accepted as unsigned and logged with the reason `signing_key_expired` (forged check-ins work again for it, and a new recovery key from it is refused until an administrator forgets the stored one, S-5); with `required_for_all` it is refused. Renew its key with `php artisan dms:device-keys:renew <device id>` (audited) rather than enrolling it again, which creates a new device record and strands the engine's recovery key (section 6). |
| Server and device signing keys are plaintext files (F-16, F-17). | Compromise of either allows forged commands or forged device requests. |

## 9. Verification limits

- Nothing was run on UWF-capable hardware or in a VM. The dashboard pages were looked at in one browser engine only (section 1). The acceptance tests T-01 to T-21 and X-01 to X-17 have not been run on a lab machine; the automated parts are mapped in `TEST_PLAN.md` section 8.
- Test counts and dates are in `TEST_RESULTS.md`. They describe the working tree when the tests ran.
- The new migrations ran on SQLite only (the test database), not on MySQL or PostgreSQL.
- The new Windows CI job in `.github/workflows/ci-cd.yml` has not run. The storage-engine C tests and the VM lab are not in CI.
- The agent tests do not cover the software handlers or `run_command` themselves, tamper protection or any real UWF call. They do cover envelope verification, the protection handlers and the maintenance orchestrator.
- Some older tenant-isolation tests fail in multi-tenant mode because their fixtures create users without a role. They predate DMS Freeze (`TEST_RESULTS.md` section 5.2).

## 10. Documentation limits

- The installation, administrator, recovery and standalone guides were checked against the code on 2026-11-28. They were not checked against a real installation: the installer scripts have never been executed.
- The recovery guide has not been executed.
- Vendor facts come from published documents; several could not be verified (`FEATURE_PARITY_MATRIX.md`). Some vendor pages and a knowledge base could not be fetched.
- Several Microsoft statements are inferences where a page was silent; each is labelled. Some Microsoft pages were read through a summarising tool and must be re-read at the source before being quoted (`DRIVER_DESIGN.md` section 9.2).
- The files that `docs/DOCS_MAINTENANCE_POLICY.md` requires to be updated for functional changes (`docs/FUNCTIONS_GUIDE.md`, `docs/runbooks/operations.md`, `docs/architecture/architecture.md`, `backend/resources/views/admin/docs.blade.php`) were updated at integration, 2026-11-28.
- Contract issues C-1 to C-9: resolved or accepted, except C-9, which is partly resolved (a software job pushed to a protected device is not refused). See `IMPLEMENTATION_STATUS.md`.
