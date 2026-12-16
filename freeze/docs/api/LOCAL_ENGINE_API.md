# DMS Freeze — Local Engine API v1

Reference for the engine's local interface: the named pipe protocol, every operation, the client SDK (`Dms.Freeze.Client`),
the console (`dmsfreeze.exe`), the read-only probe, the exclusion rules, the on-disk layout and the limits of this build.
`INTEGRATION_CONTRACT.md` is authoritative for the report schema, error codes, modes and recovery codes; this document
describes how the engine implements them and what the agent and operators can rely on.

Everything here is implemented in `freeze/src` and covered by the tests in `freeze/tests/Dms.Freeze.Tests`.

---

## 1. Overview

| Part | What it is |
|---|---|
| `Dms.Freeze.Service.exe` | Windows service **`DmsFreeze`** ("DMS Freeze Engine"), LocalSystem. Owns the requested mode, the provider, the state, events, recovery codes. Serves the pipe. |
| `Dms.Freeze.Core` | Models, state machine, UWF provider, exclusion policy, persistence, report builder, protocol dispatcher, read-only probe. |
| `Dms.Freeze.Client` | The SDK the agent uses: `FreezeEngineClient`, `IFreezeEngineClient`, `ProtectionReportCollector`, typed exceptions. |
| `dmsfreeze.exe` | Console for operators. Uses the client SDK only. |

The pipe is the only way to change anything. Nothing else (files, registry, command line of the service) is an input.

---

## 2. Transport

- **Pipe:** `\\.\pipe\dms-freeze-v1`, byte mode, duplex, overlapped. Remote clients are refused
  (`PIPE_REJECT_REMOTE_CLIENTS`). The service claims the name with `FILE_FLAG_FIRST_PIPE_INSTANCE`: if another process already owns
  the name the service logs an error and retries every 10 s; it never serves through somebody else's pipe.
- **Pipe ACL** (SDDL `D:P(D;;GA;;;NU)(A;;GA;;;SY)(A;;0x12019b;;;BA)`): network denied, SYSTEM full control, Administrators may read and
  write the pipe (`0x12019b` = `FILE_GENERIC_READ|FILE_GENERIC_WRITE` without `FILE_CREATE_PIPE_INSTANCE`, so an administrator cannot
  stand up a second server next to the engine). Nobody else has an entry (not Everyone, Authenticated Users, Users or Anonymous).
  A UAC-filtered administrator token carries the Administrators SID as *deny only*, so it cannot even connect: the client reports
  `not_elevated` ("run from an elevated prompt").
- **Caller verification on every request:** after reading a request the server impersonates the client for an instant
  (`ImpersonateNamedPipeClient`), reads the token (user SID, every group with its attributes) and classifies it:

  | Caller | Token | Treatment |
  |---|---|---|
  | `System` | user is `S-1-5-18` | trusted by identity (the DMS agent) |
  | `Administrator` | `S-1-5-32-544` enabled, not deny-only | interactive: needs the local password for state-changing operations when one is configured |
  | `NotElevated` | Administrators group present but deny-only/disabled | refused, `not_elevated` |
  | `Network` | `S-1-5-2` enabled | refused, `unauthorized` |
  | `Other` | anything else, or identification failed | refused, `unauthorized` |

  Identification is never cached per connection. The client connects with `TokenImpersonationLevel.Identification`, so a rogue pipe
  server can see who calls but cannot act as the caller.
- **Framing:** a 4-byte **little-endian** unsigned length, then that many bytes of UTF-8 JSON. One request frame → one response frame, in
  order; several requests may share a connection (the SDK uses one connection per call).
- **Limits** (all enforced by the server; `Dms.Freeze.Core.Protocol.ProtocolLimits` and `PipeServerOptions`):

  | Limit | Value | When exceeded |
  |---|---|---|
  | Request frame | 1 MiB | the *declared* length is checked before the body is read; error `invalid_request` ("larger than the limit") then the connection is closed |
  | Empty frame (length 0) | not a request | `invalid_request`, connection closed |
  | Idle connection | 30 s without a request | connection closed |
  | Time to finish a frame once its first byte arrived | 10 s (whole frame, so trickling bytes does not help) | connection closed |
  | Time for the client to read a response | 15 s | connection closed |
  | Simultaneous connections | 6 listeners (others wait in the pipe queue and retry) | |
  | Requests per connection | 10 000 | connection closed |
  | Response frame | 16 MiB | `internal_error` ("result too large") |
  | `id` | 1–128 characters | `invalid_request` |
  | `op` | 1–64 characters, case sensitive | `invalid_request` |
  | `auth.password`, `auth.recovery_token` | 512 characters | `invalid_request` |

- **Operation time limits** (the response is sent when the limit passes even if the work ignores cancellation; the work is cancelled):
  `hello` 10 s, read-only operations 90 s, state-changing operations 4 minutes → error `timeout`. A timed-out *change* may still
  complete: read the status, or repeat the call with the same `command_id`.

---

## 3. Envelope

Request:

```json
{ "api_version": 1, "id": "3f0c8f7e-…", "op": "set_mode", "args": { "mode": "frozen" }, "auth": { "password": "…" } }
```

Response:

```json
{ "api_version": 1, "id": "3f0c8f7e-…", "ok": true,  "result": { … } }
{ "api_version": 1, "id": "3f0c8f7e-…", "ok": false, "error": { "code": "state_conflict", "message": "…", "details": { … } } }
```

Rules:

- `api_version` must be the integer `1`; anything else → `unsupported_api_version` with `details: { requested, supported: [1] }`. Additive
  changes (new operations, new optional arguments, new result keys, new event types) keep version 1, so **clients ignore unknown keys** and the
  engine ignores unknown request keys.
- `id` is echoed. It is required; a request whose id is missing/invalid gets `id: null` in the error. An unparseable request is
  answered with `invalid_request` and `id: null`.
- `args` is optional (`null`/absent = no arguments) and must be an object. Argument names are the snake_case names below; enum values
  are snake_case strings (`thawed_restarts`, `if_no_users`); integers must be JSON integers (no strings); timestamps are
  `yyyy-MM-ddTHH:mm:ssZ` UTC.
- A bad argument is answered with `invalid_request` naming the JSON path (`The arguments of 'set_mode' are not valid (at $.mode).`), never the value.
- `auth` is optional: `{ "password": "…", "recovery_token": "…" }`. Never echoed, never logged.
- Unexpected failures inside the engine → `internal_error` with `details.incident` (8 hex characters). The same incident id is in the
  engine log with the exception; the response never carries the exception text.
- Unknown operation → `invalid_request` (`details.operations` lists the known ones).

### Authorisation per operation

| Class | Operations | SYSTEM | Elevated administrator |
|---|---|---|---|
| Public | `hello` | yes | yes |
| Read-only | `get_status`, `get_events`, `diagnostics`, `recovery_challenge` | yes | yes, no password |
| Self-authenticating | `recovery_redeem` | yes | yes, no password (the recovery code is the proof; a wrong code counts toward the lockout) |
| Privileged | `set_mode`, `configure`, `begin_maintenance`, `update_maintenance`, `end_maintenance`, `discard_maintenance`, `ack_events`, `ack_recovery_key`, `set_local_password`, `schedule_restart`, `cancel_restart`, `commit_file`, `commit_registry` | yes, trusted by identity | yes **and**, when a local password is configured, `auth.password` or a valid `auth.recovery_token` |

- `get_status` with `include_recovery_key: true` counts as privileged for an administrator (the key can mint recovery codes).
- Wrong or missing password → `unauthorized` with `details.password_required: true`. After **5** wrong passwords the console is locked for
  **15 minutes**: `unauthorized` with `details.locked_out: true` and `details.retry_after_seconds`; SYSTEM is not affected.
  The attempt counter and the lockout live in the secrets directory and survive restarts and restores.
- No password configured → an elevated administrator may do everything (the pipe ACL is the barrier).
- `recovery_token`: obtained by redeeming an `unlock_console_60m` code; valid for 60 minutes; replaces the password.

Every event written while a request runs carries `details.actor` (`CONTOSO\bob (Administrator)` or `NT AUTHORITY\SYSTEM (System)`).

---

## 4. Modes

Requested modes (`requested_mode`): `frozen`, `thawed`, `thawed_locked`, `thawed_restarts`, `maintenance`, `audit_only`, `emergency_recovery`.
The **effective state** is computed only from provider readback of the *current* boot session and is reported separately
(`protected`, `unprotected`, `partial`, `maintenance`, `error`, `unsupported`, `unknown`). A successful `set_mode` means "accepted **and** the
next-session configuration was read back and matches" (`next_session_verified`), never "protected now".

| Mode | Enforced by this build |
|---|---|
| `frozen` | yes: filter on and volumes protected from the next session |
| `thawed` | yes |
| `thawed_restarts` (N) | yes: boots 1..N are thawed, boot N+1 is frozen. The counter is decremented once per *new boot*, never by an engine restart inside a boot |
| `maintenance` | yes, with an engine-owned deadline (section 5.7) |
| `emergency_recovery` | yes, only through a redeemed `emergency_recovery` code; leave it with `set_mode` |
| `thawed_locked` | **not supported in this build**: `set_mode` and `initial_mode` return `invalid_request` "thawed_locked is not supported in this build." |
| `audit_only` | **not supported in this build**: same, "audit_only is not supported in this build." |

`hello.supported_modes` lists exactly what the build can enforce. `begin_maintenance` with `lock_users: true` is refused the same way.
No half-working user locking or auditing is shipped: the interfaces (`ISessionRestrictor`, `IChangeAuditor`) exist and a build that wires
implementations in will advertise the modes; this one does not.

Transitions (contract 1.1; the table lives in `StateMachine`): `set_mode` is allowed from every mode except `maintenance`
(`maintenance_active`); `begin_maintenance` from frozen/thawed/thawed_restarts (not from `maintenance`: `maintenance_active`; not from
`emergency_recovery` or a never-initialised engine: `state_conflict`); `end_maintenance` only from `maintenance` (`maintenance_not_found`);
a redeemed emergency code is allowed from anywhere and cancels a maintenance session. Invalid transitions are errors, never silent no-ops.

---

## 5. Operations

All results are objects. State-changing results may carry `"replayed": true` (see 5.17). `restart` in a result is:

```json
{ "requested": "if_no_users", "scheduled": false, "delay_seconds": 120, "via": null,
  "deferred_reason": "users_signed_in", "error": null }
```

`deferred_reason`: `none_requested`, `users_signed_in` (retried every 15 s until nobody is signed in or 24 h pass), `restart_loop_guard`
(more than 4 engine-requested restarts in 60 minutes; bypass with `restart.force`), `executor_unavailable`, `failed`, `already_thawed`.
`via` is `shutdown` (`shutdown.exe /r /t N /c "message"`, message sanitised, ≤512 characters) or `provider` (UWF safe restart, used when the overlay is critical
or exhausted so the cache is flushed in an orderly way). Request shape `restart`: `{ "when": "none|now|if_no_users", "delay_seconds": 0-3600, "message": "…", "force": false }`.

### 5.1 `hello`
No arguments. Result: `{ name: "dms-freeze-engine", version, api_version: 1, install_id, operating_mode: "standalone"|"managed",
operations: [...], max_request_bytes, password_configured, supported_modes: [...] }`. `operating_mode` becomes `managed` the first time a
command carries a `command_id` (a command from the DMS server).

### 5.2 `get_status`
Args: `include_events` (default true), `max_events` (default 100, ≤100), `include_recovery_key` (default false), `refresh` (default false; bypasses the 5 s provider cache).
Result: the protection report `dms.protection-report.v1` (INTEGRATION_CONTRACT §2) with these **additive** keys:
`overlay.next_type`, `overlay.next_max_size_mb` (only when the next session differs), `exclusions.files_current`, `exclusions.registry_current`, `exclusions.durable_paths_current` (engine 0.7.5: directories the vhdx and native providers keep durable without a write-filter exclusion; an empty list when none, absent from older engines and when the provider state is unreadable)
(what is in force now; `files`/`registry` are the configured next-session lists), report error `state_not_durable` (6.3), and
`providers[].details.first_enable_side_effects` (7.4). Unknown values are `null`, never a default that looks like a confirmed state.
`recovery_key` appears only when asked for and only until `ack_recovery_key`.

### 5.3 `set_mode`
Args: `mode` (required), `restarts` (1–50; required for `thawed_restarts`, forbidden otherwise), `restart` (restart request), `reason` (≤256 characters), `command_id`,
`recover_from_corrupt_state` (default false).
Result: `{ accepted, requested_mode, thaw_restarts_remaining, state_revision, next_session_verified, restart_required, pending: {mode, reason}|null, restart }`.
Errors: `invalid_request` (bad mode/restarts/unsupported mode), `maintenance_active`, `state_conflict` (corrupt state file: nothing is accepted until
`recover_from_corrupt_state: true`, which quarantines the damaged files and starts clean), `provider_unavailable`, `edition_unsupported`,
`not_elevated`, `verification_failed` (the next-session configuration could not be read back: nothing is claimed), `restart_required`.

### 5.4 `configure`
Args: a `workstation_protection` config (INTEGRATION_CONTRACT §3) plus `restart`, `command_id`, `recover_from_corrupt_state`:
`provider` (`auto|uwf|native|vhdx|recovery`; an unknown id is `invalid_request`), `volumes[{volume,protect}]`, `overlay{type: ram|disk, max_size_mb 128–1048576, warning_threshold_mb, critical_threshold_mb}`,
`file_exclusions[]`, `registry_exclusions[]` (≤256 each, ≤1024 characters), `exclusion_presets[]` (absent = defaults), `persistent_spaces[]` (only `[]`
is accepted), `disable_fast_startup`, `initial_mode`, and the additive `servicing_mode` (true/false). It **never changes an existing requested mode**: `initial_mode` applies
only to an engine that never had one; otherwise the current mode is re-asserted against the new volumes/exclusions. The engine's own four directories are excluded first
and read back; every exclusion is validated against the deny-list *before* anything is applied.
Result: `{ provider, applied: [..], warnings: [..], requested_mode, state_revision, next_session_verified, restart_required, restart }`.
Overlay type and size can change only while the filter is off in the current session, so the engine decides them before it changes anything else (right after the provider is selected, before
Fast Startup, the exclusions, the overlay and servicing). While the filter is on in the current session, a `type` or `max_size_mb` that equals the value configured for the next session is not sent to the
provider (the thresholds still apply, and `applied` lists "overlay type and size already as requested (not changed: the write filter is on in this session)"), so the same configuration can be sent again to a
protected device. A different or unreadable value is refused with `state_conflict` before anything is changed, with `details.filter_enabled_in_current_session: true` and
`details.conflicts: [{setting: "type"|"size", requested, next_session}]` (`next_session` is null when it could not be read). While the filter is off, or when its state cannot be determined, the request goes to the
provider as before. Everything that was requested for the overlay is read back and verified.
Errors: `exclusion_denied`, `invalid_request`, `state_conflict` (an overlay type or size that differs from the next session's while the filter is on), `provider_unavailable`, `verification_failed`, `restart_required` (the UWF feature was just enabled and Windows wants a restart).

### 5.5 `begin_maintenance`
Args: `maintenance_id` (uuid, default generated), `duration_minutes` (1–1440, default 120), `lock_users` (refused in this build), `require_no_users`,
`tasks_total`, `restart` (to enter the thawed session; ignored when the session is already thawed), `on_deadline` (restart policy when the deadline passes;
default `if_no_users`, 120 s), `command_id`.
Result: `{ maintenance: {id, phase, started_at, deadline_at, tasks_total, tasks_completed, last_error}, already_thawed, next_session_verified, restart_required, state_revision, restart }`.
The next session is made thawed too, so a restart during maintenance does not revert what the tasks installed.
Errors: `maintenance_active`, `state_conflict` (no mode yet, emergency recovery, `require_no_users` with a user signed in), `invalid_request`.

### 5.6 `update_maintenance`
Args: `maintenance_id`, `phase`, `tasks_total`, `tasks_completed`, `last_error`, `command_id` (at least one of phase/tasks/last_error). Phases move forward only
(`thaw_requested → thawed_verified → executing → refreeze_requested → verifying`); terminal phases are reached only through `end_maintenance` or the deadline.
Result: `{ maintenance, state_revision }`. Errors: `maintenance_not_found`, `invalid_request`.

### 5.7 `end_maintenance`
Args: `maintenance_id`, `outcome` (`completed` default | `failed` | `cancelled`), `restart`, `error`, `command_id`.
Result: `{ maintenance_id, final_phase, requested_mode (the prior mode, re-requested), thaw_restarts_remaining, next_session_verified, restart_required, state_revision, restart }`.
**The deadline is the engine's:** every 30 s, and at start-up, the engine compares `now` with `started_at + duration`; when it passed — even if the agent and
the server are gone — it re-requests the prior mode for the next boot, records `maintenance_deadline_enforced`, and restarts only per `on_deadline`
(`if_no_users` honoured). A device that restarts after the deadline has passed is re-frozen at boot.

### 5.8 `get_events`
Args: `limit` (1–1000, default 100), `include_acked` (default false). Result: `{ events: [{ event: {id, type, severity, occurred_at, details}, acked }], unacked_count }`, oldest first.
Event `type` values include (the list is open; new types are additive): `boot_detected`, `mode_requested`, `mode_applied`, `configuration_applied`,
`configuration_drift_detected`, `configuration_drift_corrected`, `maintenance_started`, `maintenance_phase_changed`, `maintenance_ended`,
`maintenance_deadline_enforced`, `maintenance_deadline_failed`, `thaw_restarts_decremented`, `thaw_restarts_completed`, `overlay_warning`,
`overlay_critical`, `overlay_exhausted`, `overlay_normal`, `restart_scheduled`, `restart_deferred`, `restart_cancelled`, `restart_failed`, `restart_blocked_by_guard`, `restart_via_provider`,
`recovery_challenge_issued`, `recovery_redeemed`, `recovery_failed`, `recovery_locked_out`, `emergency_recovery_entered`, `auth_failed`, `local_password_set`,
`file_committed`, `registry_committed`, `engine_exclusions_queued`, `state_not_durable`, `state_corrupt`, `state_recovered`, `state_slot_recovered`, `state_commit_failed`,
`provider_error`, `verification_failed`, `recovery_key_acknowledged`, `recovery_secret_regenerated`, `error`.
Events are persisted (append-only), repeated in every report (≤100 per report, oldest first) until acknowledged, and inserted by the server idempotently by `id`.
`details` is bounded (4 KB) and never contains secrets.

### 5.9 `ack_events`
Args: `ids` (1–1000 event ids). Result: `{ acked, remaining }`. Unknown and already acknowledged ids are ignored.

### 5.10 `ack_recovery_key`
Args: `key_id`. Result: `{ acknowledged: true }`. A `key_id` that is not the current key → `invalid_request`. After it the engine stops sending the key.

### 5.11 `recovery_challenge`
Args: `purpose` (`thaw_next_restart` | `unlock_console_60m` | `emergency_recovery`). Result: `{ challenge: "123-456-789", purpose, expires_at }` (24 h).
Unknown purpose → `invalid_request`. At most 10 challenges are outstanding (the oldest is dropped).

### 5.12 `recovery_redeem`
Args: `challenge` (with or without dashes), `code` (10 digits), `restart`, `command_id`. Result: `{ purpose, accepted, effect, session_token, session_expires_at, requested_mode, next_session_verified, restart_required, restart }`.
Effects: `thaw_next_restart` → `thawed_for_1_restart` (mode `thawed_restarts`, N=1); `unlock_console_60m` → `console_unlocked_60_minutes` plus a bearer `session_token`
(60 minutes, never stored in the replay cache); `emergency_recovery` → `emergency_recovery_protection_disabled_for_next_boot` (mode `emergency_recovery`, a running maintenance session is cancelled).
A code is single use and expires with its challenge. Everything that can be checked is checked **before** the code is spent (a refused effect does not burn it).
Errors: `recovery_code_invalid`, `recovery_locked_out` (5 failures → 15 minutes), `maintenance_active` (`thaw_next_restart` during maintenance),
**`state_conflict` while the engine's directories are not durable (6.3)** — the code is not consumed and works after the restart that activates the exclusions.

### 5.13 `set_local_password`
Args: `password_hash` (`pbkdf2-sha256$<iterations>$<salt_b64>$<hash_b64>`, ≥100000 iterations, 16-byte salt, 32-byte key), `command_id`. Result: `{ configured: true }`.
Clears the failure counter. The engine never sees or stores the password itself. Verification is constant time.

### 5.14 `diagnostics`
Args: `include_events` (default true), `max_events` (default 200), `include_log_tail` (default true), `log_tail_lines` (default 100). Result: `{ preflight: [{check, status: pass|warn|fail, detail}], events, engine_log_tail, report }`.
`max_events` and `log_tail_lines` are clamped to 1–1000. Preflight checks (`check` names): `windows`, `edition`, `elevation`, `provider_selected`, `provider_state`, `provider_native`, `state_store`, `state_durability`,
`engine_exclusions`, `overlay`, `overlay_headroom`, `domain_trust`, `fast_startup`, `hibernation`, `maintenance`, `pending_restart`, `restart_guard`, `local_password`, and `uwf_side_effects` (warns about SuperFetch, search indexing,
paging file, System Restore, fast startup and defragmentation that are currently on and that enabling UWF turns off *without restoring them*; also notes that Windows Update is blocked outside servicing). The embedded report never contains the recovery key.

### 5.15 `schedule_restart` / `cancel_restart`
`schedule_restart` args: `when` (`now` default | `if_no_users`), `delay_seconds` (0–3600, default 30), `message`, `force`, `command_id`. Result: `{ restart }`.
`cancel_restart`: no arguments; aborts a pending `shutdown.exe` and drops a deferred "restart when nobody is signed in" intent. Result: `{ cancelled, deferred_intent_cleared }`.
If the sessions cannot be enumerated the engine assumes somebody is signed in and does not restart (`users_signed_in`).

### 5.16 `commit_file` / `commit_registry`
Make one change permanent without thawing. Args: `path`; `key` and optional `value`. The same deny-list as for exclusions applies (committing into protected system locations is a
maintenance session's job): `exclusion_denied`. Result: `{ committed, target }`. Requires the active provider to support the commit (`provider_unavailable` otherwise). Events: `file_committed`, `registry_committed` (warning).

### 5.16a `discard_maintenance`
Args: `maintenance_id` (optional uuid, must be the active session), `restart` (as in `end_maintenance`), `command_id`. Throws away every change made in the thawed session and goes back to the protected baseline
(vhdx provider: the thaw child is dropped and a fresh frozen child is created). The session ends without its tasks' completion and the requested mode becomes `frozen`. Result: `{ maintenance_id, requested_mode: "frozen",
next_session_verified, restart_required, state_revision, restart }`. Errors: `state_conflict` (not thawed, or the provider reports a wrong session), `provider_unavailable` (the provider cannot discard: uwf, native, recovery),
`maintenance_not_found`. Event: `maintenance_discarded` (warning). A restart is needed to be protected again.

### 5.17 Idempotency (`command_id`)
Every state-changing operation accepts `command_id`. The first **successful** execution is remembered (512 commands, 14 days, persisted); a repeated id returns the original result with
`"replayed": true` and does nothing. Failures are not remembered, so a retry after a failure runs again. Session tokens are never stored in the replay record (a replayed redemption returns no token).
Concurrent mutations are serialised; each works on a copy of the state and commits atomically.

---

## 6. State, durability, recovery

### 6.1 Layout (`C:\ProgramData\DMS\Freeze`, ACL SYSTEM + Administrators only)

| Directory | Content |
|---|---|
| `state` | `state.a.json` / `state.b.json`: two slots, each `header line (format, sequence, length, SHA-256) + JSON payload`; the higher valid sequence wins; a torn write falls back to the other slot |
| `events` | `events.jsonl` (append-only, torn last line tolerated), `acks.jsonl`; compacted past 4 MiB, acknowledged events older than 30 days are dropped |
| `logs` | `dmsfreeze-yyyyMMdd.log` (UTC, one line per entry, 10 MB roll, 14 days) |
| `secrets` | the recovery secret (DPAPI `LocalMachine`, 32 bytes), `recovery-state.{a,b}.json` (challenges, used codes, lockout), `local-auth.{a,b}.json` (password hash, lockout) |

A corrupt state file never disables protection: the engine reports `error`, leaves the provider alone, refuses changes (`state_conflict`) and quarantines the files only when an
operator asks (`recover_from_corrupt_state`). A secret that cannot be unprotected (for example after a restore changed the DPAPI machine key) is regenerated and reported
(`recovery_secret_regenerated`, critical) so the server receives the new key.

### 6.2 Exclusions of the engine's own directories
Before protection is enabled the engine excludes `state`, `events`, `logs` and `secrets` (creating the directories first), reads the exclusion list back and refuses to claim success otherwise.
UWF exclusions take effect only at the next boot.

### 6.3 `state_not_durable` (amendment C-2/C-5)
While the filter is active in the **current** session the engine reads back the **current-session** exclusion list. If any of its four directories is not effectively excluded
(a parent directory exclusion counts) it:
1. reports `errors[] { code: "state_not_durable", severity: "critical" }` (`warning` when the current list cannot be read: unknown is never reported as fine);
2. refuses `recovery_redeem` with `state_conflict` (`details.durable: false|null`, `details.not_excluded`): a reverted state would let a used code be replayed or reset a lockout;
3. queues the missing exclusions for the next boot (events `state_not_durable`, `engine_exclusions_queued`);
4. in the meantime commits its state, event, auth and recovery files through the provider (`commit_file`), once per changed file.
The condition ends at the first restart after the exclusions were queued.

### 6.4 Recovery codes
Secret: 32 random bytes per installation, delivered once through `protection.recovery_key`. Challenge: 9 digits shown as `123-456-789` bound to a purpose.
Response: `HMAC-SHA256(secret, "dmsfz-recovery-v1|" + digits + "|" + purpose)`, first 8 bytes as an unsigned big-endian integer, `mod 10^10`, zero-padded to 10 digits.
Test vector (asserted by the engine's tests): secret `00 01 … 1F`, challenge `123456789`, purpose `thaw_next_restart` → **2687275063**.
Single use, 24 h expiry, 5 failures → 15 minutes lockout (state persisted).

---

## 7. Providers

### 7.1 Selection
`provider: auto` = UWF if available, else native if available, else none (the order and the eligibility come from the engine's `ProviderCatalog`; `vhdx` and `recovery` are never chosen by `auto`). `uwf` / `native` / `vhdx` / `recovery` force one. With no usable provider the effective state is `unsupported` and state-changing
operations return `provider_unavailable` / `edition_unsupported`.

### 7.2 UWF (Unified Write Filter)
- **Edition gate:** exact `EditionID` match (case-insensitive, never substring) against **Enterprise, EnterpriseN, Education, EducationN, IoTEnterprise, IoTEnterpriseS, EnterpriseS, EnterpriseSN**.
  Pro, Pro Education, Enterprise multi-session, Server and anything else → `edition_unsupported`, no write attempt. `*Eval` editions are *not* on the list (not documented by Microsoft).
  Availability additionally needs positive evidence (a readable `UWF_Filter` instance, or understood `uwfmgr` output); a failed probe is never "unprotected".
- **Primary path:** WMI namespace `root\standardcimv2\embedded` (`UWF_Filter`, `UWF_Volume`, `UWF_Overlay`, `UWF_OverlayConfig`, `UWF_RegistryFilter`, `UWF_Servicing`) through Windows PowerShell 5.1 CIM
  cmdlets started with `-EncodedCommand`; data goes in through an environment variable (base64 JSON), never interpolated into script text; results come back as a marker line. Drive letters are validated twice.
  **Fallback:** `uwfmgr.exe` (only when the CIM path fails with an internal error or timeout; a parser that tolerates format drift).
- **Feature:** `Client-UnifiedWriteFilter` is checked with `Get-WindowsOptionalFeature`/DISM and enabled by `configure` when missing (exit 740 → `not_elevated`, 3010 → `restart_required`).
- **Next session vs current:** every write targets the next session and is read back; "current" is read only from the live configuration. Overlay type and size cannot change while the filter is on: the engine does not ask for a value that already is configured for the next session and refuses a different one before it changes anything (`configure`, section 5.4). The `Overlay` script makes the same comparison, records an `unchanged` step for an equal value and refuses a different one (`filter_enabled_in_current_session`, mapped to `state_conflict`).
- **Domain trust:** preset `domain_trust` sets `UWF_RegistryFilter.PersistDomainSecretKey = true` — **not** a registry exclusion of `HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC`
  (amendment C-1; Microsoft lists that path under "Don't add exclusions for"). Microsoft documents the property, not a `uwfmgr` command for it, so only the CIM property is used.
- **Commit:** `UWF_Volume.CommitFile` / `UWF_RegistryFilter.CommitRegistry` (and the `uwfmgr file/registry commit` equivalents).

### 7.3 Native provider
The native provider drives the DMS Freeze volume filter driver (`DmsFreezeFlt.sys`, `freeze/driver`, protocol 2 and 3): writes of a protected volume go into a **RAM overlay** that is discarded
when the volume stops (at restart), or, with protocol 3, into an encrypted overlay file of the volume itself. **Nothing in this section has run on a real machine with the driver loaded**
(see `KNOWN_LIMITATIONS.md` section 4). Section 7.3.1 is the Phase 6 (protocol 3, engine 0.3.0) part; this part describes what a protocol 2 driver and the legacy volumes do and is still true for them. Phase 5 scope:

- **Volumes:** with a protocol 2 driver (or a driver without the `system_volume` capability) secondary (non-system) volumes only. The system/boot volume is refused (`invalid_request`, `details.reason = "driver_lacks_capability"`, `details.volume`; before 0.3.0: `system_volume_not_supported`). A volume holding a paging
  file, hibernation file or crash-dump target is refused (`details.reason = "paging_or_dump_on_volume"`). A drive letter that cannot be resolved to a volume device is refused
  (`details.reason = "volume_not_found"`). These refusals happen before anything is changed (`configure` calls the provider's preflight right after selection).
- **Overlay:** `type` `ram` (or absent) is the default of a secondary volume; `disk` needs the driver's `disk_overlay` capability, otherwise it is refused (`invalid_request`, `details.reason = "driver_lacks_capability"`; before 0.3.0: `overlay_type_not_supported`). `max_size_mb` is ONE budget shared by every protected volume, split evenly
  (the first `budget mod n` volumes get one MiB more, so the sum is exact) and clamped by the driver to 16..16384 MiB per volume (the driver also caps the overlay at a quarter of RAM; a smaller value
  in force shows in `overlay.max_size_mb` against `overlay.next_max_size_mb`, and `restart_required` stays true until they agree). A budget above 16384 MiB x volumes, or below 16 MiB x volumes, is refused
  (`details.reason = "overlay_size_out_of_range"`). Thresholds are kept by the engine (`EngineWarningThresholdMb`/`EngineCriticalThresholdMb` under the driver's `Parameters` key; the driver has none);
  `overlay.status` is the worst per-volume level the driver reports. Unlike UWF, the overlay size may be changed while frozen: it is a next-session registry value the driver reads when a volume starts.
- **No exclusions, no commit, no servicing mode.** `add/remove exclusions`, `commit_file`, `commit_registry`, `servicing_mode` and a provider restart return `provider_unavailable`. `configure` still works with
  the usual (even empty) exclusion lists: an exclusion matters only on a protected volume, so entries on volumes that are not protected (the engine's own state directories on the system volume
  included; that volume is never protected by this provider) are accepted with a warning and persist anyway, while an entry on a volume the configuration protects is refused
  (`invalid_request`, `details.reason = "exclusion_on_protected_volume"`, `details.paths`). Registry exclusions are likewise moot (the registry is on the system volume). The engine's state is therefore
  durable (`state_not_durable` is never raised for it) as long as the system volume is the one that holds it.
- **Configuration is registry only** and takes effect when the volume starts: `HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Volumes`, one REG_DWORD per protected volume, value name = the
  volume's device instance id, data = overlay MiB. `configure`/`set_mode frozen` (1) resolve the drive letter to the instance id (`QueryDosDevice` NT name, matched with
  `CM_DRP_PHYSICAL_DEVICE_OBJECT_NAME` of every present `STORAGE\VOLUME\*` devnode), (2) append `DmsFreezeFlt` to **that device's** `UpperFilters` (`CM_Set_DevNode_Registry_Property(CM_DRP_UPPERFILTERS)`;
  append only, other filters preserved, never class-wide) and read it back, (3) write the value and read it back. Unprotecting a volume deletes its value only (the filter stays: pass-through).
  Thawing (`set_mode thawed`, filter disabled) deletes every value. The shared budget is re-split when the set of protected volumes changes.
- **Current session** comes from the driver's control device (`\\.\DmsFreezeFlt`, `IOCTL_DMSFZ_GET_STATUS` / `GET_VOLUMES`, read only), matched by instance id. The device exists only while a volume is filtered:
  absent + service stopped (or not installed) = confirmed "nothing protected"; absent + service running, access denied, a protocol other than 2 or an unreadable list = unknown (`null`), never "unprotected".
  `protected_next` is true only when the value exists AND the filter is in that device's `UpperFilters`.
- **Detection (`providers[]` entry):** `available` needs the driver service key AND either a control device answering protocol 2 with the RAM-overlay capability, or an absent control device (then it can configure the next
  session). Reasons: `driver_not_installed`, `driver_version_mismatch` (wrong protocol or capability), `not_elevated` (control device access denied), `probe_failed`. Details: `implemented: true`,
  `driver_service_present`, `driver_package_bundled`, `driver_version`, `protocol_version`, `capabilities` (`["ram_overlay"]`), `attached_volumes`, `attach_failures`, `control_device`
  (`open|absent|access_denied|error`), `test_signing` (read from `SystemStartOptions`; `null` when unreadable), `system_volume_supported: false`, `overlay_types: ["ram"]`, and `note`/`service_state`/`error` when relevant.
- **"Installed" (0.2.1):** the service control manager knows `DmsFreezeFlt`, it is a kernel driver (type 1) and its binary (`\SystemRoot\...`, `System32\drivers\...`, `\??\...`) exists. A registry key alone is never enough. The engine's own settings
  (budget, thresholds) live in `HKLM\SOFTWARE\DMS\Freeze\NativeProvider`; the old location (the driver's `Parameters` key) is read as a fallback and never written, and nothing is ever written under `Services\DmsFreezeFlt` unless the driver is installed.
  For a request that protects a volume the order is: verify or install the driver (`pnputil`), re-verify, append `UpperFilters`, write the values; if the driver cannot be installed or verified the call fails with
  `provider_unavailable` (`details.reason = "driver_not_installed"`) and changes nothing. This applies to `set_mode frozen` as well as `configure`.
- **Thawing is always possible (decision):** with the native driver not installed the provider reports `driver_not_installed` (unavailable), but a request that protects nothing (`set_mode thawed`, `thawed_restarts`, a maintenance thaw, a `configure` whose volumes are all `protect: false` or
  whose mode is not frozen) is served by the native provider anyway as a verified no-op: leftover `Parameters\Volumes` values are removed and the dangling-filter heal runs (event `driver_not_installed_thaw`). The engine special-cases it (`ProviderForRequest`) rather than reporting the provider
  as available, so `providers[]` keeps telling the truth about the driver.
- **Dangling filter heal:** a volume device whose `UpperFilters` names `DmsFreezeFlt` while the driver is not installed cannot start. The report carries `errors[]` `driver_filter_without_driver` (critical; the read-only probe only reports, `providers[].details.dangling_filter_volumes` lists the devices). The engine
  (SYSTEM) removes only its own entry, preserving other filters, at service start and before it applies a configuration, and records `driver_filter_removed` (warning). It does nothing when the SCM cannot be queried.
- **Installing the driver:** when `provider` is `native` (explicitly; `auto` never installs a driver), the driver is not installed and the package is bundled (`<engine install dir>\driver`, from a release built with
  `-DriverPackage`), `configure` runs `pnputil /add-driver DmsFreezeFlt.inf /install`. It refuses first (`provider_unavailable`) when test signing is known to be off: the package is test-signed. Installing never attaches the
  filter to a volume. pnputil failures are `install_failed`.
- **Volumes in the report** (native only, otherwise omitted): `instance_id`, `driver_state` (`pass_through|protected|protection_failed|not_attached`), `overlay_max_mb`, `overlay_used_mb`, `overlay_status`, `writes_redirected`,
  `writes_failed`, `reads_served`, `last_error` (for example `"0xC000009A"`).
- Safe Mode is not protected (the driver is not registered for Safe Mode, decision OQ-D2): a reboot into Safe Mode is an unprotected session.

### 7.3.1 Native provider, Phase 6 (driver protocol 3, engine 0.3.0)
Contract: `PHASE6_DESIGN.md`. A volume that needs more than a RAM overlay (the system volume, a disk overlay, persistent spaces) is run **from a layout**: a persistent area on the volume,
a layout value in the driver's `Parameters\Layout` and a control block that carries the mode of the next boot. All of it is created in a thawed session.

- **Capabilities.** The engine accepts a driver of protocol 2 or 3. `providers[native].details.capabilities` lists `ram_overlay`, `disk_overlay`, `system_volume`, `pass_through_ranges`, `control_block`,
  `overlay_encryption`; `system_volume_supported` is true when the driver has `system_volume`, `overlay_types` lists `ram` and (with `disk_overlay`) `disk`. The control device does not exist before a volume
  is filtered, so the last protocol and capability mask seen are kept in `HKLM\SOFTWARE\DMS\Freeze\NativeProvider` (`DriverProtocol`, `DriverCapabilities`, written from the control device and, at the install of
  the package, from `driver\driver.json`); an unknown capability counts as missing. A request that needs one the driver lacks fails with `invalid_request`, `details.reason = "driver_lacks_capability"`
  (`details.required`, `details.capabilities`, `details.protocol_version`, `details.capabilities_known`) before anything is changed.
- **Which volumes use a layout.** The system volume; a volume that already has one; any volume when `overlay.type` is `disk`; the host of a persistent space. Any other volume keeps the legacy `Volumes` value and a RAM
  overlay (protocol 2 behaviour). Writing a layout removes the legacy value of that volume. Overlay sizing: `max_size_mb` is the budget, split over the layout volumes; default 4096 MiB (disk) for the system
  volume when none was configured, 1024 MiB (RAM) otherwise; a disk overlay is 256 to 1048576 MiB per volume and its size is the size of `overlay.bin`.
- **The persistent area** `<volume>\DMSFreeze\` (hidden, system, ACL SYSTEM + Administrators): `control.bin` (1 MiB; zero filled; slot A holds the first record, written by the engine in the format of
  `dmsfz_ctl.h`), `overlay.bin` (disk overlay only), `state.vhdx` (system volume: fixed 256 MiB), `spaces\<id>.vhdx`, `spaces\spaces.json`. Created while the volume is thawed, never sparse or compressed, with valid data length = size
  (`SetFileValidData`, zero fill when the privilege or the call is not usable), clusters protected (`FSCTL_MARK_HANDLE`, handles held for the life of the service), extents from `FSCTL_GET_RETRIEVAL_POINTERS`. The layout blob
  (magic `DFZL`, version 1, extents, CRC32C) is published only after the files hold a valid control block. At every service start the extents are read again and compared: a difference is the report error `layout_moved` (critical)
  and a request to freeze that volume is refused (`details.reason = "layout_moved"`) while it is frozen; applying the configuration in a thawed session rebuilds the layout. Changes to the area need a thawed volume
  (`state_conflict`, `details.reason = "provisioning_requires_thawed"`, or `"persistent_space_requires_thawed"` when a space is created or deleted); the same plan again changes nothing and is accepted while frozen.
  Other refusals: `insufficient_space`, `filesystem_not_supported` (NTFS only), `volume_not_readable`, `provisioning_failed` (`internal_error`).
- **Modes.** For a volume with a layout the next boot's mode is written with `IOCTL_DMSFZ_SET_NEXT_STATE` (`0x8F5AA040`, 416 byte input, the volume's `DMSFZ_VOLUME_STATUS` read back) when the driver runs that layout, and through
  `control.bin` (inactive slot, sequence + 1) when it does not (the layout was just published, or the driver is not loaded). `frozen` = mode 1; `thawed`, `thawed_locked`, `audit_only`, `maintenance`, `emergency_recovery` = mode 2 with the
  control flags `0x1` locked, `0x4` audit, `0x2` maintenance, `0x8` emergency; `thawed_restarts` N = mode 3 with N. A thaw does not need the layout to be right and does not need the driver (file path). The DRIVER counts the thaw-N boots: at a new boot
  the engine reads the driver's remaining count (`next_mode` / `thaw_restarts_remaining`) and adopts it (event `thaw_restarts_decremented`, `details.counted_by = "driver"`); `next_mode = frozen` completes the countdown
  (`thaw_restarts_completed`) without a second request to the driver. Volumes without a layout are counted by the engine (`counted_by = "engine"`). `protected_next` of a layout volume is true only when the filter is in its `UpperFilters`
  AND the control block says frozen.
- **System volume.** `configure` / `set_mode frozen` for the system drive first applies the preparation (idempotent, thawed only): the paging file moved to the first unprotected fixed NTFS volume with 4 GiB free
  (`PagingFiles` = `<X>:\pagefile.sys 0 0`, automatic management off), else disabled; `powercfg /h off`; `HiberbootEnabled` 0; `Disable-ComputerRestore` for the volume; the `\Microsoft\Windows\Defrag\ScheduledDefrag` task disabled;
  `DedicatedDumpFile` removed when it is on the volume; driver service `Start` 0; `DependOnService` of the `DMSAgent` service includes `DmsFreeze`; then the persistent area, the layout (with the state space), the filter attachment and a
  THAWED control block. The request is then refused with `invalid_request`, `details.reason = "system_volume_not_ready"` unless this session is ready: `details.readiness` (the six members of `providers[native].details.system_volume_readiness`,
  each `true|false|null`), `details.blocking`, `details.unknown`, `details.state_migration_pending`, `details.restart_required`. Readiness is read from the CURRENT session (`ExistingPageFiles` = what Windows opened at boot, `hiberfil.sys`,
  `pagefile.sys`/`swapfile.sys` on the volume, `HibernateEnabled`, `HiberbootEnabled` and its policy, the System Protection client list, `DedicatedDumpFile`, `schtasks /Query`); unknown is never "off". After the restart the same request is accepted.
- **State space.** `state.vhdx` is attached (permanent lifetime) by the service before anything else and mounted at `C:\ProgramData\DMS\Persist` (marker `.dmsfz-state-space`). The engine's `state`, `events`, `logs`, `secrets` and the agent's `Agent\state`
  are junctions into `Persist\freeze\...` and `Persist\agent\state`: preparation copies, the next start in a thawed session swaps (`StateMigrationPending` in `HKLM\SOFTWARE\DMS\Freeze\NativeProvider`; see `PHASE6_DESIGN.md` section 5). A directory that is in use or a junction that cannot be
  verified is rolled back and retried at the next start. With the state space attached the engine's directories are durable on a frozen volume (no `state_not_durable`); the engine's exclusion entries on a natively protected system volume are
  satisfied by it (`CanPersistEngineData`), preset exclusions on a protected volume are warnings, explicit ones are refused as before. **Ordering:** `Dms.Freeze.Service` attaches the state space in `ServiceComposition.AddFreezeEngine`, before the log directory is created and
  before `FreezeEngine.InitializeAsync`; the agent service waits for it through `DependOnService = DmsFreeze` (the service control manager starts `DMSAgent` only when `DmsFreeze` reports running, which is after the attach and the engine's initialisation). If the
  state space cannot be attached the engine starts in a failed-closed mode: it does not touch the dangling directories, keeps a scratch event store outside the data root, reports the critical error `state_space_unavailable`, and refuses every change and every operation that needs its
  secrets with `state_conflict` (`details.reason = "state_space_unavailable"`); restart the service or the computer.
- **Persistent spaces.** `persistent_spaces[{id, label, size_mb 64 to 1048576, drive_letter|null, hidden, host_volume}]` in `configure` is the COMPLETE list for the host volume (default: the system volume when protected, else the first protected volume; at most 8 per volume):
  missing spaces are created (fixed VHDX through VirtDisk, attached permanent, initialised GPT + NTFS, given the letter or no access path), spaces that are no longer listed are deleted. `provider_unavailable` (`details.reason = "persistent_spaces_not_supported"`) for UWF; `driver_lacks_capability` without
  `pass_through_ranges` + `control_block`. Spaces are attached again at every service start. The report lists them in `persistent_spaces[]` (`id`, `label`, `size_mb`, `drive_letter`, `hidden`, `status` = `attached|detached|missing|error`, `host_volume`, `kind` = `user`) and the state space with
  `kind = "state"`, `id = "state"`.
- **Driver upgrade (0.3.3).** The engine stages a bundled driver that is newer than the installed one with `pnputil /add-driver <inf> /install`, at start and before a configuration. Versions are `major.minor.patch` of `driver.json` against the running driver's
  `DriverVersion` (else `DriverVersionInstalled` in the engine's settings key); equal, older or unknown: nothing. Not while the system volume is frozen in this session: the report error `driver_update_pending` (warning, "thaw the system volume to update the driver"). Not when
  the bundled protocol is lower than the layouts in use or the installed driver (the new driver must read the existing layouts and control blocks). After staging: `restart_required`, `details.driver_update = {installed, bundled, staged: true}`; details also carry
  `driver_version_installed`, `driver_version_bundled`, `driver_update_pending`. A failed pnputil is a step, not an error of the request.
- **Removing native protection:** `volumes[{volume, protect: false, remove_layout: true}]` while the volume is thawed (`state_conflict`, `details.reason = "native_protection_requires_thawed"` otherwise): control block thawed, layout deleted, driver `Start` 3 and the agent dependency removed (system volume). The files
  `control.bin` and `overlay.bin` are deleted at the next service start, when the driver no longer reports a layout for the volume (the driver in this session still writes to those clusters directly). The state space, its junctions and the spaces stay.
- **Report.** `volumes[]` additions (omitted when not reported): `is_system`, `overlay_type` (`ram|disk`), `session_mode` and `next_mode` (`frozen|thawed|thawed_restarts`), `thaw_restarts_remaining`, `control_status` (`ok|fail_safe_default|read_error|no_layout`), `overlay_encrypted`, `pass_through_mb`, `layout_valid`.
  `providers[native].details` additions: `boot_start` (the driver service `Start` is 0), `system_volume_readiness`, `system_volume_ready`, `state_space` (`{status: not_configured|attached|unavailable, size_mb}`), `persistent_spaces_supported`. Report-only errors: `layout_moved`, `state_space_unavailable` (both critical).

### 7.3.2 `vhdx` provider (DMS Native Protection Provider, experimental)
Certificate-free: Windows boots natively from a differencing child of a baseline VHDX on the host volume (`\DMSNative`), switched by the boot configuration. **Explicit only**
(`provider: "vhdx"`; never part of `auto`). Protects the system volume only. Full contract: `native-protection/VHDX_PROVIDER_CONTRACT.md`; design and power-loss analysis: `native-protection/VHDX_PROVIDER_DESIGN.md`.
- `providers[]` entry `vhdx`: available when Windows runs from a VHDX in `\DMSNative` and the edition can native boot; reasons `boot_environment_not_ready`, `edition_unsupported`, `probe_failed`, `not_windows`.
- `set_mode frozen` from a frozen session re-arms the next child; from a thawed session it is the first of two refreeze steps (a restart into the transition session follows, then the provider asks for one more restart through the restart path; the loop guard applies). `set_mode thawed` / `thawed_restarts` / `maintenance` create the thaw child (the thaw starts at the restart).
- Readiness refusals (`provider_unavailable` / `state_conflict`, `details.reason` = the failed check): `native_boot_not_active`, `edition`, `expand_on_mount`, `host_space`, `hibernation`, `bitlocker_host`, `state_durable`, `boot_entries`; `baseline_booted_directly`, `refreeze_in_progress`, `control_corrupt`, `layout_not_prepared`.
- No exclusions (`file_exclusions` / `registry_exclusions` are refused), no overlay type/size, no commit, no servicing mode. Engine and agent state live on the host volume behind junctions; `status` reports them as durable.
- `status.boot` (additive object) describes the session, the next boot, the baseline chain, boot entries, integrity and readiness; report errors `host_volume_low_space`, `boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active`.
- The DMS layout is authoritative (0.4.1): while Windows runs from a DMS child the `vhdx` provider is active whatever `provider` is configured (an unconfigured device reports `protected`); a conflicting configured provider is the report warning `provider_conflict` and is not acted on. An engine install is refused in a frozen/transition session and allowed in a thaw session.
- 0.4.4 hardening: no boot menu (`timeout 0`, `displayorder` = the entry that boots next, maintained at every default switch, drift repaired and reported), `dmsfreeze vhdx boot-once service-os` (recovery without a menu; no wire command yet), readiness items `host_volume_hidden` (NoDrives, set in a thaw session) and `dmsnative_acl_locked` (SYSTEM/Administrators only, re-applied at every start), both advisory.
- Provider hook `MaintainAsync` (tamper repair, integrity, exhaustion) runs after engine start and in the verification loop; a restart it needs is recorded as an immediate pending restart.

### 7.4 First-enable side effects (amendment C-8)
`providers[].details.first_enable_side_effects` (present for supported editions, even before the feature is installed) states what Microsoft documents: when the filter is first enabled Windows
**turns off** the paging file, System Restore, SysMain (SuperFetch), search indexing, fast startup and defragmentation and **does not restore** them when the filter is later disabled;
Windows Update, Store updates, registry reorganisation and the maintenance hour are blocked outside servicing mode. Each item carries `restored_when_the_filter_is_disabled: false`; `currently_enabled`
/ `currently_disabled` / `currently_unknown` list what is on right now (read from the registry; unreadable is *unknown*, never off). Preflight `uwf_side_effects` warns when any is currently on.

---

## 8. Exclusions

### 8.1 Presets (`exclusion_presets`; absent = `dms_agent_state`, plus `domain_trust` on domain-joined devices; `[]` = none)
| Preset | Effect |
|---|---|
| `dms_agent_state` | `C:\ProgramData\DMS\{Telemetry, Logs, Diagnostics, State, Agent\state}` (created if missing). Never binaries, never `…\DMS\Security`, never `…\DMS\agent\agent`. |
| `domain_trust` | `PersistDomainSecretKey = on` (UWF); no registry exclusion. |
| `defender_definitions` | `C:\ProgramData\Microsoft\Windows Defender` and `HKLM\SOFTWARE\Microsoft\Windows Defender` (signature and scan data only; binaries and service keys stay protected). Skipped when absent. |

Always added by the engine: its four directories (6.2). At most 512 exclusions per configuration.

### 8.2 Normalisation (before any rule is applied)
Case-insensitive; `/` and `\`; repeated separators; `.` and `..` segments; trailing dots and spaces; `\\?\`, `\??\` and `\\.\` prefixes; `%SystemRoot%`-style variables (known ones only); 8.3 short names
resolved to long names; alternate data streams stripped; registry hive aliases (`HKEY_LOCAL_MACHINE`, `HKLM:`), `CurrentControlSet`/`ControlSet00x`, `WOW6432Node`; registry paths outside HKLM are denied.
A path that crosses a junction, symbolic link or mount point is `exclusion_denied` (it cannot be checked against the rules). Anything else that cannot be normalised is `invalid_request`, never allowed.

### 8.3 Deny-list (`exclusion_denied`)
Files: volume roots; `\Windows` and `\Windows\System32` (and anything *directly* inside System32/SysWOW64: it is on the executable search path); `\Windows\System32\{config, drivers, DriverStore, spool\drivers, CodeIntegrity, catroot, catroot2, Tasks, GroupPolicy, GroupPolicyUsers, wbem, WindowsPowerShell}`;
`\Windows\{inf, Tasks, WinSxS, servicing, Boot}`; `\Boot`, `\EFI`, `bootmgr`, `BOOTNXT`, `\Recovery`, `\System Volume Information`; `\Program Files`, `\Program Files (x86)`, `\ProgramData`, `\Users` and every
user profile root; autorun (`Start Menu\Programs\StartUp`) folders and their ancestors; the DMS binaries and tamper-protection data (`\Program Files\DMS Freeze`, `\Program Files\DMS Agent`, `\ProgramData\DMS\Security`, `\ProgramData\DMS\agent\{agent, installer}`).
**Microsoft never-exclude list (amendment C-3), wherever the file is:** hive files under `\Windows\System32\config`; any `NTUSER.DAT` or `UsrClass.dat` (and their `.LOG1`/`.LOG2` companions); `BOOTSTAT.DAT` (in `\Windows`, `\Windows\System32`, `\Boot`, `\EFI\Microsoft\Boot` and anywhere else — excluding it causes stop error 0x7E);
`pagefile.sys`, `swapfile.sys`, `hiberfil.sys`. Names are matched exactly, not as substrings (`NTUSER.DATA` is a different file).
Registry: `HKLM` itself; `SAM`, `SECURITY` (except the domain-secret handling above), `BCD00000000`, `COMPONENTS`, `HARDWARE`; `…\CurrentControlSet\Services`, `Control\{Session Manager, Lsa, SecurityProviders, SafeBoot, Class, CI, Print\Monitors, NetworkProvider}`;
`SOFTWARE\Classes`; every `Run*` autorun key, `Policies\System`, `Winlogon`, `Image File Execution Options`, `AeDebug`, `SilentProcessExit`, `Svchost`, `Windows` (AppInit_DLLs), `Active Setup\Installed Components`, credential providers, shell hooks.
A denial names the rule and the reason: `error.details` is `{ path, rule, reason }`.

---

## 9. Service behaviour

- **Start:** initialise (create directories, load state/secrets), reconcile the boot (record the boot, apply thaw-N countdown, enforce an overdue maintenance deadline, verify the provider against the requested mode and correct drift, queue missing engine exclusions),
  then open the pipe. A pipe that cannot be opened never stops the background jobs. An engine that cannot initialise exits with code 1 so the service manager's recovery actions apply.
- **Background jobs** (`ServiceLoops`, tick 5 s): maintenance deadline 30 s, overlay monitor 60 s (warning/critical/exhausted events; safe restart when exhausted), state verification 5 min (drift correction, durability), pending restarts 15 s.
  A failing job is logged (at most every 10 minutes per job) and retried at its next interval; a clock that jumps backwards makes jobs due again.
- **Logging:** rolling files in `logs`; the Windows Event Log source **`DMS Freeze`** (Application) receives warnings and errors **only if the installer registered the source** — the service never creates it. Requests are logged (caller, operation, result, duration) without arguments or credentials; routine reads (`hello`, `get_status`, …) are not logged unless they fail.
- **Running it by hand:** `Dms.Freeze.Service.exe` from an elevated prompt runs the same service in the foreground with console logging; `--version` prints the version. Do this only on purpose: it uses the real data directory, provider and pipe.

### Installer (`installer\install-engine.ps1`, `uninstall-engine.ps1`) — written, parse-checked, never executed during development
- **Install** (elevated): verifies `SHA256SUMS`; copies to `C:\Program Files\DMS Freeze` (SYSTEM/Administrators full control, Users read+execute); creates `C:\ProgramData\DMS\Freeze\{state,events,logs,secrets}` (SYSTEM/Administrators only);
  registers the event source `DMS Freeze`; registers the service (LocalSystem, automatic, depends on `Winmgmt`) with recovery actions *restart after 5 s, 30 s, 60 s* (reset after one day, non-crash failures count); starts it and verifies the handshake (`dmsfreeze hello`).
  A failed fresh install is rolled back; a failed `-Upgrade` is restored from a backup copy. `-WhatIf` shows the plan. Installing changes no protection.
- **Uninstall** (elevated) **refuses** while the engine reports protection in the current or the next session, a running maintenance window, a pending restart, or a state it cannot read (exit code 4). There is no switch to skip that check against a working engine;
  the authorised ways to an unprotected device are the DMS server's approved thaw/uninstall job or an `emergency_recovery` code redeemed with `--restart now`. `-EngineUnreachableOverride` exists only for an engine that cannot be reached at all and is written to the event log.
  The data directory is kept unless `-RemoveData` is given; the write filter and the Windows settings it changed are not touched.

---

## 10. Client SDK (`Dms.Freeze.Client`)

```csharp
// Construct (defaults: pipe dms-freeze-v1, connect 5 s, reads 100 s, changes 270 s; the agent runs as SYSTEM and needs no credentials)
IFreezeEngineClient client = new FreezeEngineClient();
IFreezeEngineClient custom = new FreezeEngineClient(new FreezeClientOptions { ConnectTimeout = TimeSpan.FromSeconds(10) });

HelloResult hello = await client.HelloAsync(ct);
ProtectionReport report = await client.GetStatusAsync(new StatusRequest { IncludeRecoveryKey = true }, ct);
SetModeResult r = await client.SetModeAsync(new SetModeRequest { Mode = RequestedMode.ThawedRestarts, Restarts = 2, CommandId = jobId }, ct);

// What the agent puts in a check-in: the engine's report, or the read-only probe's when the engine cannot be used
var collector = ProtectionReportCollector.CreateDefault();
ProtectionReport protection = await collector.CollectAsync(new ReportCollectionOptions { IncludeRecoveryKey = true }, ct);
```

`IFreezeEngineClient` members (all `Task<…>`, all take a `CancellationToken`): `HelloAsync`, `GetStatusAsync(StatusRequest?)`, `SetModeAsync(SetModeRequest)`, `ConfigureAsync(ConfigureRequest)`, `BeginMaintenanceAsync`, `UpdateMaintenanceAsync`, `EndMaintenanceAsync`,
`GetEventsAsync(GetEventsRequest?)`, `AckEventsAsync(IEnumerable<string>)`, `AckRecoveryKeyAsync(string)`, `RecoveryChallengeAsync(string purpose)`, `RecoveryRedeemAsync(RecoveryRedeemRequest)`, `SetLocalPasswordAsync(string hash, string? commandId)`,
`DiagnosticsAsync(DiagnosticsRequest?)`, `ScheduleRestartAsync`, `CancelRestartAsync`, `CommitFileAsync(string)`, `CommitRegistryAsync(string key, string? value)`. Request/result types live in `Dms.Freeze.Core.Engine` and `Dms.Freeze.Core.Models` (wire names = snake_case of the property names).

One connection per call; the client holds no state and is thread safe. It connects with identification-level impersonation and waits for a busy or starting pipe with `Task.Delay`, not by parking a thread pool thread.

**Errors** (all derive from `FreezeClientException`, which has `Code` (a contract error code) and `IsTransient`; cancelling a call throws `OperationCanceledException`):

| Exception | Code | When |
|---|---|---|
| `FreezeEngineUnavailableException` (`ServiceNotRunning`) | `engine_unavailable` | pipe missing, busy past `ConnectTimeout`, connection dropped, closed without answering. Transient |
| `FreezeNotElevatedException` | `not_elevated` | pipe access denied (not SYSTEM / not elevated), or the engine said so |
| `FreezeTimeoutException` (`ReportedByEngine`) | `timeout` | the call exceeded its time (client side) or the engine gave up (engine side; the change may still happen). Transient |
| `FreezeUnauthorizedException` (`PasswordRequired`, `LockedOut`, `RetryAfter`) | `unauthorized` | password missing/wrong/locked out |
| `FreezeUnsupportedApiVersionException` | `unsupported_api_version` | version mismatch either way |
| `FreezeApiException` (`Details`, `IsRestartRequired`) | any other code | the engine refused or failed the request (`state_conflict`, `exclusion_denied`, `recovery_code_invalid`, …) |
| `FreezeProtocolException` | `internal_error` | answer is not a valid response (bad JSON, wrong `id`, wrong shape, oversize) |
| `FreezeRequestTooLargeException` | `invalid_request` | the request exceeds 1 MiB; nothing was sent |

**Read-only probe (no engine needed).** `ProtectionProbe.CreateDefault().CollectAsync(new ProbeOptions { Timeout = TimeSpan.FromSeconds(30) }, ct)` (namespace `Dms.Freeze.Core.Reporting`) returns a `source: "agent_probe"` report
using only `IReadOnlyProtectionProvider` (no mutating call is even expressible), bounded by the timeout, with `requested_mode`, `pending`, `thaw_restarts_remaining`, `maintenance`, `events` and `recovery_key` empty and
`engine.installed` = the service key exists, `engine.reachable = false`. Whatever it cannot determine is `unknown` (never "unprotected") with an error entry. `ProtectionReportCollector` uses it automatically when the engine is unavailable and, if the engine is installed, adds an
`engine_unavailable` (or the engine's own) error. The probe only reads: registry, `Get-CimInstance`/`Get-WindowsOptionalFeature`/`Get-BitLockerVolume` through `powershell.exe`, `uwfmgr` queries.

---

## 11. Console (`dmsfreeze.exe`)

```
dmsfreeze status [--json]                         what is requested, what is in force, what needs attention
dmsfreeze freeze | thaw [--restart now|if-no-users|none] [--delay s] [--message t] [--reason t]     request the mode and restart (default: in 60 s)
dmsfreeze freeze-next | thaw-next [--reason t]    request the mode for the NEXT restart; starts no restart
dmsfreeze thaw-restarts <n> [restart options]     thawed for n restarts (1-50), then frozen
dmsfreeze maintenance begin [--minutes n] [--require-no-users] [--id uuid] [restart options]
dmsfreeze maintenance end [--id uuid] [--outcome completed|failed|cancelled] [--error t] [restart options]
dmsfreeze restart [--delay s] [--if-no-users] [--message t] [--force]      |   dmsfreeze restart cancel
dmsfreeze diagnostics [--lines n] [--json]        preflight, events, engine log
dmsfreeze events [--all] [--limit n] [--json]     (* = not yet delivered to the server)
dmsfreeze recovery challenge <purpose>            |   dmsfreeze recovery redeem <challenge> <code> [--restart …]
dmsfreeze password set [--new-password-stdin]     sets the local console password (≥8 characters; only the PBKDF2 hash is sent)
dmsfreeze hello [--json] | version | help [command]
```

Every command that talks to the engine needs an elevated administrator prompt: the pipe's access list admits SYSTEM and the Administrators group (`SecurePipe.BaseSddl`), and a UAC-filtered token has that group deny-only, so a normal prompt gets exit code 5 (`not_elevated`), even for `status`. Only `help` and `version` work without one. The general help says so.
The commands that change the machine are `freeze`, `thaw`, `thaw-restarts`, `freeze-next`, `thaw-next`, `maintenance`, `restart` and `password set`; they need the password when one is configured. `recovery redeem` changes the machine too, but its response code is its own proof, so it never asks for the password.
State-changing commands accept `--password-stdin` (first line of stdin) or `--recovery-token <token>`; otherwise, when a password is configured, they prompt without echo (`hello` is used to find out whether one is needed, so nobody is prompted for nothing).
The console never asks for the recovery key and never prints one. Exit codes: **0** done, **1** refused by the engine, **2** wrong command line, **3** password needed/wrong/locked, **4** engine not reachable, **5** not elevated, **6** timed out (a change may still apply), **7** answer not understood, **70** unexpected failure.
A stopped service gives: "The DMS Freeze engine is not running. Start the service (for example: Start-Service DmsFreeze) and try again."

---

## 12. Error codes (INTEGRATION_CONTRACT §6) as this engine uses them

| Code | Returned when |
|---|---|
| `engine_unavailable` | never by the engine; the client raises it when the pipe cannot be used |
| `unsupported_api_version` | `api_version` ≠ 1 |
| `provider_unavailable` | no usable provider; provider does not support commit; persistent spaces requested; tool missing |
| `edition_unsupported` | Windows edition not on the UWF allowlist |
| `not_elevated` | caller not elevated; a provider call was denied; fast startup could not be disabled |
| `invalid_request` | malformed envelope or arguments, unknown op/mode/preset/purpose, mode or option not supported in this build |
| `exclusion_denied` | deny-list (8.3), also for `commit_*` |
| `state_conflict` | invalid transition, corrupt state file, `require_no_users`, an overlay type or size that differs from the next session's while the write filter is on (the same value is accepted), recovery refused because state is not durable |
| `maintenance_active` / `maintenance_not_found` | maintenance state machine |
| `restart_required` | Windows needs a restart before the operation can complete (UWF feature just enabled) |
| `overlay_critical` / `overlay_exhausted` | in `errors[]` of the report (overlay thresholds), never as an operation error |
| `verification_failed` | a written setting could not be read back as written (operation error, and in `errors[]` when state and provider disagree) |
| `timeout` | operation time limit; provider call time limit |
| `unauthorized` | password/token missing or wrong; locked out; caller kind refused |
| `recovery_code_invalid` / `recovery_locked_out` | wrong, used or expired code / 5 failures |
| `artifact_hash_mismatch`, `download_failed` | not used by the engine (agent concerns) |
| `install_failed` | enabling the UWF feature failed |
| `internal_error` | unexpected failure (with `details.incident`), oversize result |
| `state_not_durable` | **report only** (6.3) |

---

## 13. Limitations and what is not verified

- **Not supported in this build:** `thawed_locked`, `audit_only`, `lock_users`, a tray application. Persistent spaces need the native provider and a driver with `pass_through_ranges` (section 7.3.1).
- **UWF output formats:** the `uwfmgr.exe` text output is not specified by Microsoft; the fallback parser is tolerant and tested against synthetic samples only. The CIM path is primary because it is structured.
- **Not verifiable from Microsoft documentation without a UWF machine:** creating `UWF_Volume` instances through `New-CimInstance` for a volume not yet listed; the semantics of `CommitRegistry` with an empty value name; when threshold changes take effect relative to the next boot; the System Restore interval probe used for the side-effect warning.
- **Never run on the development host:** feature enabling, any mutating UWF call, service registration, `shutdown`, `sc`, `bcdedit`. The unit suite uses fakes (process runner, registry, CIM/WMI output, clock, file system, sessions); tests that touch the real machine are read-only and opt-in (`DMS_FREEZE_VM_TESTS=1`).
- **Trust boundary:** an administrator can stop the service or replace the binaries; the engine protects against accidents and non-administrators, not against a determined local administrator. The engine does not authenticate itself to clients beyond having claimed the pipe name first (and clients connect with identification-level impersonation).
- **UWF side effects** of the first enable (7.4) are reported and warned about, and are not undone by the engine or the uninstaller.
