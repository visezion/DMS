# Architecture

## Text diagram
- Admin Browser -> Nginx -> Laravel API + Blade
- Laravel API -> PostgreSQL
- Laravel API -> Redis queue
- Horizon workers -> Redis
- Windows Agent -> Laravel API (HTTPS, mTLS-ready)
- Agent -> package source via backend metadata (hash validated)
- Device details -> optional MeshCentral deep link

## Core data flows
1. Enrollment: one-time token -> device record + identity metadata.
2. Check-in: agent polls -> signed envelopes returned.
3. Execution: agent acks command -> executes installer/policy -> posts results.
4. Audit: admin and device actions written append-only in `audit_logs`.
5. Workstation Protection: the admin pages and the REST API call the same services (`App\Services\Protection`). An operator action becomes `protection_commands` and, through the existing `jobs` / `job_runs` path, a signed job per device; the agent's optional `protection` report in check-ins feeds `device_protection_states`, from which the status shown in the pages is derived. The scheduler (`php artisan schedule:run`) opens maintenance windows every minute.
6. Job housekeeping: `dms:jobs:housekeeping` (every 15 minutes) and the device purge paths close runs that can never finish (device deleted, job expired, no answer within `jobs.stale_running_hours`) and roll the job status up from its runs (`App\Services\Jobs\JobHousekeeping`). Protection commands keep their own expiry.
7. Group Policy (Samba AD), see below.

## Group Policy (Samba AD)
Optional module, present only while an enabled `samba_ad` integration exists (`GroupPolicyAvailability`, middleware `module.gpo`).

- Admin Browser -> Laravel (`App\Services\GroupPolicy\GpoService`) -> one of two writers:
  - `samba-tool gpo|ou|computer ...` (create, delete, settings load/remove, links, inheritance, backup) through `SambaToolRunner`: channel `local` runs it on the DMS host (Docker image); channel `ssh` uploads the per-call files (auth file, minimal smb.conf, JSON) by SFTP into a private temp folder on a Linux host with the Samba tools and runs it there as a normal user with a clean environment (host key pinned as SHA-256). Remote mode: `-H ldap://<dc> -A <authfile> --use-kerberos=off`.
  - LDAP over TLS (`GpoLdapWriter`, compare-and-swap) for what samba-tool 4.19 cannot do: rename (displayName), status (`flags`) and link order (`gPLink`).
- Reads: `GpoDirectoryReader` over LDAP (GPO containers, domain root and OU tree with `gPLink`/`gPOptions`, computers), cached 60 s and re-read before every write; GPO settings from `samba-tool gpo show`, cached in `gpo_settings` with the `versionNumber` they were read at (a save is refused if it changed).
- Credentials: the domain's built-in Administrator (RID 500, checked by SID), stored encrypted in the integration; it is the only account Samba 4.19 lets write GPO files. Automatic setup (`SambaSetupService`) creates OU "DMS Service Accounts" and the Windows sign-in account with delegated rights, so nothing is done on the DC by hand.
- Every change: per-integration lock -> fresh read -> `gpo_changes` row (pending) -> write -> fresh read -> row succeeded/failed -> audit `gpo.<action>`. Deletes take a `gpo backup` first.
- PCs: jobs `gpo_refresh` (`gpupdate`) and `gpo_report` (`gpresult /x`) through the normal job path; `GpoResultIngestor` stores `gpo_device_reports` and `gpo_device_report_gpos`. `dms:gpo:tick` (hourly) refreshes stale reports.
- Organisation page: `OuTree` builds the OU tree from the cached reads, places computer accounts (computers outside every OU are listed apart), matches them to DMS devices by host name and computes the GPO precedence a PC in an OU gets. OU rename and move go through `samba-tool ou rename|move`; the protected OUs (Domain Controllers, DMS Service Accounts, the managed OU) are refused by `GpoService`.
- Conflicts: `GpoConflictDetector` compares registry values of active DMS policy versions with `gpo_settings` (`RegistrySignature` normalises hive and path).

## Privileged policy execution
Policy rules that can run a free-form command as SYSTEM are authorized separately from ordinary policy administration (`App\Services\Policies\PolicyCommandClassifier`, `PrivilegedExecutionService`, `PolicyCommandRedactor`).

- Classification: `PolicyCommandClassifier` walks every rule (apply rules and the removal rules DMS derives or stores) for command text and marks a version `standard`, `vetted` (every text hashes, normalized, to a text in `PolicyCatalogService::shippedDefaults()`; overrides and custom presets in the settings never count) or `privileged`. It is stored on `policy_versions` (`execution_class`, `content_sha256`, `last_edited_by`) and always recomputed from the rules at dispatch, so a stale value cannot be used.
- Approval reuses `approval_requests` (`request_type policy_privileged_exec`, `request_ref_id` = version): the content hash binds it to the exact apply and removal rules, `expires_at` limits it until `first_dispatched_at`, `grandfathered` marks versions in use at upgrade. The generic approval endpoints refuse these rows (`ProtectionApprovalGuard`); decisions go through `PrivilegedExecutionController` and the permission `policies.privileged_execute`; the approver is never the author, last editor or requester.
- Gate: `PolicyDispatchService::queueApplyPolicyJob` (assign, reconcile, group backfill), `PolicyRemovalRuleBuilder::queuePolicyRemovalProfileForDevice` (cleanup), raw `apply_policy` payloads (Jobs page, re-run, API: `assertPayloadAllowed`) and delivery at check-in (`blockDelivery`) all call `PrivilegedExecutionService`; refusals raise `PrivilegedExecutionException`, which renders itself (back with the message, or JSON).
- Emergency cancel cancels queued/undelivered runs of a version and revokes the approval. Every step is written through `AuditLogger` (`policy.privileged.*`) with command text redacted.
- Agent: a `command` rule always has a time limit (`timeout_seconds` or 600 s) enforced by `ProcessRunner.RunWithTimeoutAsync`, which kills the process tree; the SYSTEM scheduled-task path ends its task on expiry.

## Languages (English and Turkish)
Pages are written in English and translated after rendering: the `ApplyLocalizedUiStrings` middleware passes the HTML of a Turkish user's response through `UiTextLocalizer`, which looks text nodes, placeholders, titles, `confirm('...')` messages and exact script message strings up in `lang/tr/runtime.php` + `lang/tr/runtime/*.php` (compiled once per process into an exact map, a number-template map and a first-word index for longest matches at word boundaries; short function words only as whole texts). Code, preformatted text and inputs are left alone; text on each side of an inline code element is translated as its own text. The chosen language is also kept in the plain cookie `dms_locale`, so the error page of an address no route matches (rendered without the session) is translated by the exception handler. `TurkishCoverageTest` keeps every page and error page covered.

## Imaging (golden images)
Status: built, pilot until `ImagingReadiness` passes on a virtual machine and a physical PC.
- Files (`imaging_files`): received by `ChunkedUploadService` in ordered chunks (`PUT` + `Content-Range`, at most 64 MiB, appended under a file lock; a wrong offset answers 409 with the offset) or registered from `storage/app/imaging/incoming`. `ImagingFileProcessor` (queued `ProcessImagingFile`, or the every-minute `dms:imaging:process`) computes the SHA-256 of the file and of every chunk, and reads the contents: `WimReader` parses the WIM header and its uncompressed UTF-16 XML (editions, build, architecture, applied size) in pure PHP; `WimInspector` uses `wimlib-imagex` when present for `State.ini` (generalized), the DMS agent folders and the boot manager's signing CA.
- Library: `golden_images` -> `golden_image_versions` (file + WIM index; draft / approved / retired; approval requires generalized = yes and no agent inside; pilot counter), `boot_environments` (customer-built WinPE boot.wim + boot.sdi; one active per architecture), `driver_packs` (manufacturer + model + SKU). `ImageLibraryService` owns every change and writes the audit log.
- Downloads: `ImagingFileResponder` answers with HTTP Range (Symfony `BinaryFileResponse`) or, with `imaging.x_accel_prefix`, an `X-Accel-Redirect` to nginx's internal `/protected-imaging/` location so multi-gigabyte transfers never hold PHP.
- Re-imaging (`image_deployments`, `ImageDeploymentService`): no PXE. The agent downloads image, WinPE and driver pack with resumable chunk-verified transfers (`ArtifactFetcher.DownloadResumableAsync`, relative signed URLs bound to the deployment) and the engine imports them into `\DMSRecovery` on the physical host volume, pinning their hashes (`recovery-pins.json`). `image_deploy` fetches the one-time personalization (`UnattendBuilder`: computer name, `PreventDeviceEncryption`, local admin `dmsadmin` with a random password, the offline domain join blob from `DomainRejoinService` = `net offlinejoin provision ... reuse printblob` over the samba-tool channel, a `DMS\Bootstrap` task; plus a single-use 72 h rebind token) and arms a one-time WinPE ramdisk boot. In WinPE `dms-recovery-loader.ps1` verifies and starts the staged runner, which purges C: except `\DMSRecovery`, applies the WIM (DISM), injects drivers, writes the unattend, `SetupComplete.cmd` and the `HKLM\SOFTWARE\DMS\Image` marker, runs `bcdboot` and writes `result.json`. Windows setup joins the domain offline; the bootstrap installs the agent with the rebind token; `EnrollmentController` checks the SMBIOS UUID, keeps the Device row, revokes the old identities and certificates and hands `dmsadmin` to LAPS; the agent reports `result.json` and the deployment is done. `dms:imaging:tick` starts scheduled ones and marks silent armed ones stalled.
- Capture (`ImageCaptureService`): a detached SYSTEM task removes agent and engine, runs sysprep and arms `recovery arm-capture` from a standalone engine copy in `\DMSRecovery\tools`; the runner captures C: in WinPE, personalizes the same PC back, which rebinds and uploads the WIM in chunks (`ChunkedUploadService::startCapture`, origin capture, expected SHA-256); `ImagingFileProcessor` refuses a hash mismatch and adds a draft generalized version.
- USB kit (`imaging_kits`, `ImagingKitService`): a multi-use group-scoped enrollment token (`purpose = kit`, `max_uses`) plus signed links in `dms-kit.json`; `New-DmsImagingKit.ps1` builds a FAT32 boot + NTFS data stick from the ADK media and the DMS boot.wim; the loader finds `\DMSKit` and the runner's bare-metal path partitions an internal disk (GPT), applies, names the PC from the pattern and copies the bootstrap. The PC enrolls into the group and receives `domain_join_odj` (`djoin /requestODJ`).
- Group images (`image_assignments`, `ImageAssignmentService`): compliance from the image marker in inventory; scheduled replacement creates normal deployments in waves, subject to the same checks and pilot gate.
- Sealed agent (`agent_seal_profiles`, `AgentSealService`, agent `Runtime/AgentSeal.cs`): an agent without identity carries the profile's image token (`purpose = seal`, multi-use, group-scoped). `seal.json` records the machine SID at seal time; `ApiClient.EnsureEnrolledAsync` and the worker loop stay silent until the SID changed and `ImageState` is complete, so each PC made from the image enrols with its own new keys; leftover identity files are deleted first. Sealing uses a keep-list over `%ProgramData%\DMS`; an enrolled agent is sealed only as SYSTEM (`agent_seal`: token fetched while enrolled, applied after the result was sent; or the capture script). `EnrollmentController` reuses a silent device of the profile's group with the same SMBIOS UUID and serial. `WimInspector` reads `ProgramData/DMS/seal.json` and the absence of identity files (`agent_sealed`); the WinPE runner's `Clear-SealedAgent` removes the seal and token wherever DMS brings a PC back itself.
- Imaging job types are reserved: the generic jobs API and protection job guard refuse them, and check-in never auto-retries them.

## Windows sign-in (Authentication Service)
`identity/auth-service` (.NET 8, port 9443) verifies sign-ins against OpenLDAP and aligns Samba AD; it is configured by the backend over loopback. LDAP calls run on dedicated threads with a connect+operation deadline; a connection is never disposed under a running call; calls the library never returns from are counted (`StuckCallTracker`), new calls fail fast at 8, and `DirectoryWatchdog` exits with code 75 after 5 minutes so the supervisor restarts the process.

## DMS Freeze (Workstation Protection)
Reboot-to-restore protection for Windows PCs: changes made to a protected volume are discarded at restart. More detail: `freeze/docs/ARCHITECTURE.md` (engine), `freeze/docs/INTEGRATION_CONTRACT.md` (contract), `freeze/docs/api/DMS_PROTECTION_API.md` (server API), `freeze/docs/api/LOCAL_ENGINE_API.md` (local API).

### Components
- DMS server module (`backend/`): protection state, commands, events, maintenance schedules and executions, blackout periods, engine releases and recovery operations (`device_protection_states`, `protection_commands`, `protection_events`, `maintenance_schedules`, `maintenance_executions`, `protection_blackout_periods`, `protection_engine_releases`, `protection_recovery_operations`); services in `App\Services\Protection`; REST API `/api/v1/protection`; admin pages `/admin/protection`; scheduler commands `dms:protection:dispatch-maintenance` and `dms:protection:prune-events`.
- DMS agent (`agent/`, Windows service, SYSTEM): protection job handlers, the maintenance orchestrator, the `protection` report in check-ins, and the engine client `Dms.Freeze.Client`.
- DMS Freeze engine (`freeze/src`, Windows service `DmsFreeze`, SYSTEM): owns the requested mode, the provider, the state, the events and the recovery codes. Its local API is the named pipe `\\.\pipe\dms-freeze-v1`. It works without the server and the agent (console `dmsfreeze.exe`).
- Providers: the Windows Unified Write Filter (UWF), through CIM with `uwfmgr.exe` as the fallback. The native provider only detects a driver. The kernel driver (`freeze/driver`) is a Phase 4 pass-through prototype that protects nothing; `freeze/storage-engine` is the user-mode reference of the copy-on-write core it will use.

### Text diagram
- Admin browser or API client -> Laravel (`protection.*` permissions, approvals, audit) -> `protection_commands` + `jobs` / `job_runs`
- Check-in response -> signed command envelope (Ed25519) -> DMS agent
- DMS agent -> named pipe `\\.\pipe\dms-freeze-v1` (SYSTEM and Administrators only) -> `DmsFreeze` engine service -> UWF provider -> Windows Unified Write Filter
- Reports back: engine report (`dms.protection-report.v1`) -> agent -> `protection` object in check-in, heartbeat or job result -> ingestion -> `device_protection_states` and `protection_events` -> status shown in the pages
- Acknowledgement: the server's answer carries `protection_ack` (recovery key id, event ids) -> agent -> engine (`ack_recovery_key`, `ack_events`); the engine then stops sending them
- Standalone use: administrator -> `dmsfreeze.exe` -> the same pipe

### Data flow: a command
1. An operator submits an action (the AI can submit three fixed ones). The service checks the permission and the approval rules and writes a `protection_commands` row and a job with an expiry. The job payload carries the command id (`command_id`).
2. The device picks the job up at its next check-in in a signed envelope. The agent verifies the signature, the target device and replay, then calls the engine. A protected session, or a lower engine version, produces a refusal (`state_conflict`).
3. The engine applies the change to the provider for the **next** boot session and reads it back. The agent posts the result with a `protection` report taken after the operation.
4. The server ends the command, records events and updates the state. A device is shown as Protected only when its engine confirmed protection in the current session; a device that has not checked in recently is shown as Offline.

### Data flow: a maintenance window
1. The scheduler tick (`dms:protection:dispatch-maintenance`, every minute) opens due windows and dispatches `protection_maintenance` commands in concurrency-limited waves, skipping devices inside a blackout period.
2. The agent's orchestrator runs: preflight, notify users, thaw (engine `begin_maintenance`, restart), run the tasks, re-freeze (`end_maintenance`, restart), verify. The result is posted once, at the end.
3. The deadline belongs to the engine. When it passes, the engine returns the device to its prior mode for the next boot and asks for a restart (by default it waits until nobody is signed in, then counts down 120 seconds), even if the agent or the server is gone.

### Trust and secrets
- The pipe is open to SYSTEM and Administrators only, and the engine checks the caller's token on every request. The agent is trusted by identity.
- The engine's recovery key travels once, in a report, over https (the agent withholds it over plain `http` to another computer), and is stored encrypted with Laravel `Crypt`. The server computes recovery codes from it. The first key a device delivers is stored. A different key replaces it only when the request is signed with the device's request-signing key; otherwise it is refused, not acknowledged and recorded (`recovery_key_refused`), and an administrator can forget the stored key so that the next key is accepted (`freeze/docs/SECURITY_MODEL.md` section 4.1).
- Everything here was tested with fakes. Nothing has run on a protected Windows machine, and the kernel driver is a pass-through prototype that has not been loaded anywhere (`freeze/docs/KNOWN_LIMITATIONS.md`).
