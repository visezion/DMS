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
