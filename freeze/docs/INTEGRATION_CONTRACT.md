# DMS Freeze — Integration Contract v1

Status: **authoritative** for the `feature/dms-freeze-foundation` iteration.
Every component (engine, DMS agent, DMS backend, console) implements against this file.
If an implementation needs to deviate, it must stay backward compatible with this file
and the deviation must be recorded in `IMPLEMENTATION_STATUS.md`.

---

## 0. Components and ownership

| Component | Location | Runtime | Responsibility |
|---|---|---|---|
| Freeze Engine (core library) | `freeze/src/Dms.Freeze.Core` | .NET 8 (`net8.0-windows`) | State machine, providers, persistence, recovery codes |
| Freeze Engine (service) | `freeze/src/Dms.Freeze.Service` | Windows service `DmsFreeze` | Hosts engine, local API, boot reconciliation, deadlines |
| Freeze client SDK | `freeze/src/Dms.Freeze.Client` | .NET 8 | Local API client used by the DMS agent and the console |
| Local console | `freeze/src/Dms.Freeze.Console` | .NET 8 | Local CLI/tray administration |
| Native storage engine (reference) | `freeze/storage-engine` | Portable C17 (kernel-compatible subset) | Block-level copy-on-write core, overlay format, control block |
| Kernel driver | `freeze/driver` | WDK (WDM) | **Phase 4 pass-through prototype** (2026-11-30): built with the WDK from NuGet, protects nothing, never loaded; no signing certificate, test VMs being set up |
| DMS agent integration | `agent/` | existing .NET 8 agent | Job handlers, protection report, maintenance orchestration |
| DMS backend module | `backend/` | Laravel 11 | Data model, API, scheduling, UI, RBAC, audit |

The engine must work with **no DMS server** (standalone) and must keep protection in force
when the DMS server, the network or the DMS agent is unavailable.

---

## 1. Modes and states

### 1.1 Requested mode (`requested_mode`)

| Value | Meaning |
|---|---|
| `frozen` | Protected volumes are restored to baseline on every restart |
| `thawed` | Changes are permanent |
| `thawed_locked` | Thawed; ordinary (non-admin) interactive use is restricted |
| `thawed_restarts` | Thawed for the next N boots, then frozen automatically (see 1.4) |
| `maintenance` | Engine-tracked maintenance session (thawed) with a hard deadline |
| `audit_only` | No write redirection; protection-relevant changes are recorded as events |
| `emergency_recovery` | Entered only through a recovery code or a signed recovery command; protection disabled for next boot |

"Freeze on next restart" = `frozen` with restart `none`. "Freeze now" = `frozen` with restart `now`.
Same for thaw.

### 1.2 Effective state (`effective_state`) — current boot session only

| Value | Meaning |
|---|---|
| `protected` | Provider **confirmed** every volume configured for protection is protected in the current session |
| `unprotected` | Provider confirmed protection is not active in the current session |
| `partial` | Some configured volumes protected, others not |
| `maintenance` | A maintenance session is active and the provider confirms the current session is thawed |
| `error` | Engine/provider failure (probe failure with engine installed, overlay exhausted, corrupt state, ...) |
| `unsupported` | No provider can protect this device (e.g. Windows Pro without the native driver) |
| `unknown` | State cannot be determined |

**Never report `protected` unless the active provider has read back and confirmed it.**
A probe that fails is `unknown`/`error`, never `false`/`unprotected` by default.

### 1.3 Convergence fields
- `restart_required` (bool): current session differs from the configured next-session state.
- `pending` (object|null): `{ "mode": <requested_mode>, "reason": "string" }` describing what the next boot will apply.
- `thaw_restarts_remaining` (int|null).
- `maintenance` (object|null): see 2.

### 1.4 Thawed for N restarts (exact semantics)
At command time `R = N` and the next session is configured thawed. On every **new boot** detected by
the engine service: `R = R - 1`; when `R == 0` the engine sets `requested_mode = frozen` and configures
the next session as protected. Result: boots 1..N after the command are thawed, boot N+1 is frozen.

### 1.5 Display status (server-side derivation, first match wins)
1. Device offline (last seen older than `protection.offline_after_minutes`, default 15) → `offline`
2. No protection report ever received → `unknown`
3. `effective_state = unsupported` → `unsupported`
4. `effective_state = error`, or any report error with `severity = critical` → `error`
5. `effective_state = maintenance` → `maintenance`
6. `restart_required = true` → `pending_restart`
7. `effective_state = protected` → `protected`
8. `effective_state = unprotected` → `unprotected`
9. `effective_state = partial` → `error`
10. otherwise → `unknown`

UI labels: Protected, Unprotected, Maintenance, Pending restart, Offline, Unsupported, Error, Unknown.

---

## 2. Protection report (agent → server)

Sent as an **optional** `protection` object in the body of `POST /api/v1/device/checkin` and
`POST /api/v1/device/heartbeat`. Older agents omit it; the server must accept its absence and must
not reject unknown keys inside it.

```json
{
  "schema": "dms.protection-report.v1",
  "collected_at": "2026-11-27T10:00:00Z",
  "source": "engine",
  "engine": {
    "installed": true,
    "reachable": true,
    "version": "0.1.0",
    "api_version": 1,
    "install_id": "uuid",
    "operating_mode": "managed"
  },
  "active_provider": "uwf",
  "providers": [
    { "id": "uwf", "available": true, "reason": "ok", "details": {} },
    { "id": "native", "available": false, "reason": "driver_not_installed", "details": {} }
  ],
  "requested_mode": "frozen",
  "effective_state": "protected",
  "restart_required": false,
  "pending": null,
  "thaw_restarts_remaining": null,
  "maintenance": null,
  "volumes": [
    { "volume": "C:", "protected_current": true, "protected_next": true,
      "filesystem": "NTFS", "size_bytes": 255000000000, "free_bytes": 90000000000 }
  ],
  "overlay": {
    "type": "disk", "max_size_mb": 4096, "used_mb": 312.5, "available_mb": 3783.5,
    "warning_threshold_mb": 3072, "critical_threshold_mb": 3584, "status": "normal"
  },
  "exclusions": { "files": ["C:\\ProgramData\\DMS\\Freeze\\state"], "registry": [] },
  "persistent_spaces": [],
  "compatibility": {
    "os_caption": "Microsoft Windows 11 Enterprise", "edition_id": "Enterprise", "build": "26100",
    "architecture": "x64", "firmware": "uefi", "secure_boot": true,
    "bitlocker": { "C:": "on" }, "fast_startup_enabled": false, "hibernation_enabled": false,
    "domain_joined": true
  },
  "recovery_key": null,
  "events": [],
  "errors": [],
  "state_revision": 42
}
```

Field rules:
- `source`: `engine` (engine service answered) or `agent_probe` (engine not installed/unreachable;
  the agent used `Dms.Freeze.Core` providers **read-only** to probe). With `agent_probe`,
  `engine.installed` / `engine.reachable` tell which case applies and `requested_mode` is `null`.
- `providers[].reason` values: `ok`, `not_windows`, `edition_unsupported`, `feature_not_installed`,
  `feature_pending_restart`, `tool_missing`, `not_elevated`, `probe_failed`, `driver_not_installed`,
  `driver_version_mismatch`, `disabled_by_policy`, and (additive, provider catalog) `not_implemented` (a registered provider with no implementation yet: `vhdx`, `recovery`)
  and `experimental_disabled` (implemented but its experimental gate is off). Both map to the error code `provider_unavailable`.
- `providers[]` lists every registered provider in catalog order: `uwf`, `native`, `vhdx`, `recovery`. The ids and display names are fixed by the engine's `ProviderCatalog`:
  `uwf` = "Microsoft UWF Provider" (production, optional), `native` = "DMS Kernel Protection Provider" (research; the wire id stays `native`),
  `vhdx` = "DMS Native Protection Provider" (experimental, certificate-free), `recovery` = "DMS Recovery Provider" (experimental, offline/emergency). An unimplemented
  provider reports `available: false`, `reason: "not_implemented"` and `details` `{ "display_name", "stability", "implemented": false }`.
  *(Additive.)* The `vhdx` provider is now implemented (experimental, explicit only): it reports `available: true` (`reason: ok`) when Windows runs from a VHDX in `DMSNative`, otherwise `boot_environment_not_ready`, `edition_unsupported` or `probe_failed`;
  `reason: "boot_environment_not_ready"` is a new additive value. The report gains the optional `boot` object and the report-only error codes `host_volume_low_space`, `boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active`
  (see `native-protection/VHDX_PROVIDER_CONTRACT.md`). `recovery` stays `not_implemented`.
- `maintenance` (when active): `{ "id": "uuid", "phase": "<phase>", "started_at": "...",
  "deadline_at": "...", "tasks_total": 3, "tasks_completed": 1, "last_error": null }`.
  Phases: `preflight`, `thaw_requested`, `thawed_verified`, `executing`, `refreeze_requested`,
  `verifying`, `completed`, `failed`, `cancelled`, `timed_out`.
- `overlay.status`: `normal`, `warning`, `critical`, `exhausted`, `unknown`.
- `exclusions.files_current`, `exclusions.registry_current` *(additive)*: the exclusions in force in the current session. `exclusions.durable_paths_current` *(additive, engine 0.7.5)*:
  the directories the active provider keeps durable across a restart without a write-filter exclusion (the `vhdx` and `native` providers redirect the engine and agent state directories
  into the host volume or the state space), only those the provider verified in force now; an empty array when there are none (`uwf`), omitted when the provider state could not be read
  and by engines before 0.7.5. A consumer treats an absent field as "not known to be durable". The agent (1.15.6) accepts its maintenance state directory when it is equal to or under an entry.
- `persistent_spaces[]`: `{ "id", "label", "drive_letter", "size_mb", "hidden", "status" }`,
  status `attached|detached|missing|error`.
- `recovery_key`: `{ "key_id": "string", "secret_b64": "base64 32 bytes" }` — present **only** until the
  server acknowledges it (2.1). Never logged by either side.
- `events[]`: undelivered engine events, max 100 per report:
  `{ "id": "uuid", "type": "string", "severity": "info|warning|critical", "occurred_at": "...", "details": {} }`.
  Server inserts idempotently by `id`.
- `errors[]`: `{ "code": "<error code §6>", "message": "string", "severity": "warning|critical" }`.
- *(Amended, native provider, all additive and optional; a consumer must ignore unknown keys and treat a missing key as unknown.)*
  - `volumes[]` entries of the native provider may also carry: `instance_id` (string, the volume's device instance id),
    `driver_state` (`pass_through|protected|protection_failed|not_attached`), `overlay_max_mb` (number), `overlay_used_mb` (number),
    `overlay_status` (`normal|warning|critical|exhausted|unknown`), `writes_redirected`, `writes_failed`, `reads_served` (integers) and
    `last_error` (string such as `"0xC000009A"`, or null). The keys are omitted for UWF. `protected_current` is still the only
    key that says a volume is protected; `driver_state: "protection_failed"` means configured but passing through (fail open).
  - `providers[]` entry `native`, `details`: `implemented` (true), `driver_service_present` (bool), `driver_package_bundled` (bool),
    `driver_version` (string|null), `protocol_version` (int|null), `capabilities` (string array, for example `["ram_overlay"]`),
    `attached_volumes` (int|null), `attach_failures` (int|null), `control_device` (`open|absent|access_denied|error`),
    `test_signing` (bool|null), `system_volume_supported` (false), `overlay_types` (`["ram"]`); plus `note`, `service_state` or `error` when relevant.
  - *(Amended, Phase 6, driver protocol 3, engine 0.3.0; additive and optional.)* `volumes[]` may also carry: `is_system` (bool), `overlay_type` (`ram|disk`), `session_mode` and `next_mode`
    (`frozen|thawed|thawed_restarts|null`; `next_mode` is the driver's control block, the only source of the next boot's mode for a volume with a layout), `thaw_restarts_remaining` (int),
    `control_status` (`ok|fail_safe_default|read_error|no_layout`), `overlay_encrypted` (bool), `pass_through_mb` (number), `layout_valid` (bool|null). `providers[native].details` may also carry `boot_start` (bool|null),
    `system_volume_readiness` `{paging_file_on_volume, hibernation_enabled, fast_startup_enabled, system_restore_enabled, dedicated_dump_on_volume, defrag_task_enabled}` (each bool|null, read from the CURRENT session),
    `state_space` `{status: not_configured|attached|unavailable, size_mb}`, capabilities `disk_overlay`, `system_volume`, `pass_through_ranges`, `control_block`, `overlay_encryption`, `system_volume_supported` true when the driver has `system_volume`
    and `overlay_types` `["ram","disk"]`. `persistent_spaces[]` entries (`id`, `label`, `size_mb`, `drive_letter|null`, `hidden`, `status`) add `host_volume` and `kind` (`user|state`); the state space is listed as `kind: "state"`.
    Report-only error codes `layout_moved` and `state_space_unavailable` (critical).
  - `overlay` for the native provider: `type: "ram"` (`"disk"` when a disk overlay is in force), `max_size_mb` = the sum of the overlay limits of the protected volumes in force, `used_mb` = the sum
    used, `status` = the worst per-volume level the driver reports; `next_max_size_mb` is the configured shared budget when it differs.

### 2.1 Check-in response acknowledgement
The server adds an optional key to the existing check-in/heartbeat JSON response
(older agents ignore it):

```json
"protection_ack": { "recovery_key_id": "string|null", "event_ids": ["uuid", "..."] }
```

The agent forwards the acknowledgement to the engine, which then stops sending the recovery key and
the acknowledged events.

*Amended at integration:* the server acknowledges a recovery key whose `key_id` differs from the one it
stores only when the request is signed with the device's request-signing key. Otherwise it does not
acknowledge it (`recovery_key_id` is `null`, so the engine keeps sending the key with each report) and it
records the event `recovery_key_refused`. After such a refusal an administrator can forget the stored key,
so that the next key the engine delivers is accepted as a first key.

---

## 3. Policy rule type `workstation_protection`

Delivered through the **existing** policy system (`policies` → `policy_versions` → `policy_assignments`
→ `apply_policy` job). The rule carries **configuration only**; it never forces a mode change on an
already-initialised engine, so re-application cannot undo an operator's thaw or maintenance session.

```json
{
  "type": "workstation_protection",
  "config": {
    "provider": "auto",
    "volumes": [ { "volume": "C:", "protect": true } ],
    "overlay": { "type": "disk", "max_size_mb": 4096, "warning_threshold_mb": 3072, "critical_threshold_mb": 3584 },
    "file_exclusions": [],
    "registry_exclusions": [],
    "exclusion_presets": ["dms_agent_state", "domain_trust"],
    "persistent_spaces": [],
    "disable_fast_startup": true,
    "initial_mode": "frozen"
  }
}
```

- `provider`: `auto` (UWF if available, else native if available, else none) | `uwf` | `native` | `vhdx` | `recovery`. *(Additive.)* `vhdx` and `recovery` are NOT part of `auto` until they pass acceptance; they are selectable only explicitly, and while unimplemented every state-changing call on them returns `provider_unavailable`.
- *(Amended, native provider.)* With `provider: "native"` (or `auto` when UWF is unavailable and the driver answers): the system/boot volume cannot be protected
  (`invalid_request`, `details.reason = "driver_lacks_capability"` for a driver without `system_volume`; see the Phase 6 amendment below); a volume with a paging file or crash dump target is refused (`paging_or_dump_on_volume`);
  `overlay.type` `disk` needs the driver's `disk_overlay` (`driver_lacks_capability`) and `overlay.max_size_mb` is one budget shared by all protected volumes, split evenly (RAM: 16..16384 MiB each);
  file and registry exclusions do not exist for this provider: entries on unprotected volumes are accepted and ignored with a warning, entries on a protected volume are
  refused (`exclusion_on_protected_volume`); `servicing_mode` and commits are `provider_unavailable`; `persistent_spaces` are `provider_unavailable` unless the driver has `pass_through_ranges`. `auto` never installs the driver; an explicit `native` installs the
  bundled (test-signed) package when it is missing. Protection takes effect at the next restart of the volume, and Safe Mode is unprotected.
- *(Amended, Phase 6, native provider, driver protocol 3; PHASE6_DESIGN.md.)*
  - `volumes[].protect: true` on the **system volume** prepares it (paging file off it, hibernation, Fast Startup, System Restore, scheduled defragmentation, dedicated dump file, driver boot start, agent
    service dependency, state space) and is refused with `invalid_request`, `details.reason = "system_volume_not_ready"` (and `details.readiness`, `details.restart_required`) until the CURRENT session is ready;
    repeat it after the restart. `volumes[].remove_layout` (with `protect: false`, thawed only) removes the native layout of a volume. A driver without the capability gives `details.reason = "driver_lacks_capability"`.
  - `overlay.type = "disk"` (driver `disk_overlay`): the overlay is a file of the protected volume, encrypted by the driver; `max_size_mb` is its size; default for the system volume is `disk`, 4096 MiB. The size and
    type can only change while the volume is thawed (`state_conflict`, as for UWF).
  - `persistent_spaces[{id, label, size_mb 64..1048576, drive_letter|null, hidden, host_volume}]` is the complete list of persistent spaces (default host: the system volume when protected, else the first protected volume).
    Creating or deleting one needs the host volume thawed (`state_conflict`, `details.reason = "persistent_space_requires_thawed"`); the same list again is accepted while frozen; a space that is not listed is deleted (its data with it).
  - Next-boot mode of a volume with a layout is committed to the driver's control block (`IOCTL_DMSFZ_SET_NEXT_STATE`), also while the volume is frozen; `thawed_restarts` is counted by the driver and adopted by the engine.
- `initial_mode` applies only when the engine has never had a requested mode.
- `exclusion_presets` (engine-defined, documented in `LOCAL_ENGINE_API.md`):
  - `dms_agent_state` — DMS data directories only (never binaries, never `C:\ProgramData\DMS\Security`).
  - `domain_trust` — keeps the machine-account secret so domain trust survives restores; default on for
    domain-joined devices. *(Amended, review item C-1.)* For UWF this maps to the provider setting
    `PersistDomainSecretKey = on`, **not** to a registry exclusion: Microsoft lists
    `HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC` under "Don't add exclusions for".
  - `defender_definitions` — optional, Microsoft-documented Defender signature locations.
- The engine **always** excludes its own directories (`C:\ProgramData\DMS\Freeze\state`, `...\events`,
  `...\logs`, `...\secrets`) before enabling protection, so its state survives restores. *(Amended, C-2/C-5.)*
  UWF exclusions take effect only at the next boot. While the current session is protected, the engine reads
  back the current-session exclusion list. If any of its directories is not effectively excluded, it reports
  error `state_not_durable` (critical), refuses `recovery_redeem` with `state_conflict` (to prevent replay or
  lockout reset), and re-adds the exclusion for the next boot.
- The engine **rejects** exclusions that would let unauthorised system changes persist: volume roots,
  `\Windows`, `\Windows\System32`, driver stores, `\Program Files` roots, user profile roots,
  `HKLM\SYSTEM\CurrentControlSet\Services`, autorun keys (`...\Run`, `...\RunOnce`, Winlogon), etc.
  It also rejects Microsoft's never-exclude list *(amended, C-3)*: hive files under
  `\Windows\System32\config`, `NTUSER.DAT` / `UsrClass.dat`, `BOOTSTAT.DAT` (excluding it causes stop error
  0x7E), `pagefile.sys`, `swapfile.sys` and `hiberfil.sys`. Error code `exclusion_denied`.
- *(Amended, C-8.)* The UWF provider reports Microsoft's documented first-enable side effects in
  `providers[].details`: paging file, System Restore, SysMain, indexing, fast boot and defrag are disabled
  and not restored when the filter is disabled, and Windows Update is blocked outside servicing.

---

## 4. Job types (server → agent)

All jobs travel through the existing signed command-envelope pipeline (`jobs` / `job_runs`, Ed25519,
TTL, replay protection). Payload fields below are the envelope `payload`. Every protection job may carry
`"command_id": "uuid"` (server-side `protection_commands` id) for idempotency; the agent/engine must treat a
repeated `command_id` as already applied and return the original outcome.

Results use the standard `status` / `exit_code` / `result`. Protection results always include
`"protection": <report §2>` taken **after** the operation, and `"error_code"` on failure (§6).

*Amended at integration:* every restart or shutdown that the agent starts waits at least 10 seconds,
whatever `delay_seconds` (or `restart_delay_seconds`) the payload asks for, so that the job result is posted
before the restart. `power_action` results report `requested_delay_seconds` next to the delay used. A
`force` inside the `restart` object of a job payload is ignored: the agent never bypasses the engine's
reboot-loop guard (§1.1); that switch is for an operator at the device.

| Job type | Payload | `status = success` means |
|---|---|---|
| `protection_set_mode` | `{ "mode": "frozen\|thawed\|thawed_locked\|thawed_restarts\|audit_only", "restarts": 1-50 (thawed_restarts only), "restart": { "when": "none\|now\|if_no_users", "delay_seconds": 0-3600, "message": "string" }, "reason": "string" }` | Request accepted **and** next-session configuration read back and verified. It does **not** mean "protected now". |
| `protection_configure` | Same object as the `workstation_protection` rule `config`, plus optional `restart` | Configuration applied and read back |
| `protection_status` | `{}` | Report collected |
| `protection_diagnostics` | `{ "include_events": true, "max_events": 200 }` | Diagnostics collected. Result adds `preflight[] {check, status pass\|warn\|fail, detail}`, `events[]`, `engine_log_tail[]` |
| `protection_maintenance` | see 4.1 | Whole workflow completed and protection re-verified (or device returned to its prior mode) |
| `protection_maintenance_cancel` | `{ "maintenance_id": "uuid" }` | Maintenance ended, prior mode re-requested |
| `protection_discard_maintenance` | `{ "maintenance_id": "uuid" (optional), "restart": { "when": "none|now|if_no_users", "delay_seconds": 0-3600 } (optional) }` | The changes made while thawed or in maintenance were thrown away (engine `discard_maintenance`, vhdx provider only) and `frozen` is requested; a restart is needed to be protected again. Refused with `maintenance_active` while this agent runs a maintenance workflow, `state_conflict` when the device is not thawed, `provider_unavailable` for uwf/native/recovery |
| `protection_engine_install` | `{ "version": "x.y.z", "artifact_url": "https://...", "sha256": "hex", "size_bytes": 123, "allow_downgrade": false }` | Engine installed/upgraded, service running, local API handshake returned that version. A version lower than the installed one is refused with `state_conflict` unless `allow_downgrade` is true *(amended at integration)* |
| `protection_engine_uninstall` | `{ "reason": "string" }` | Engine removed. Refused with `state_conflict` while any volume is protected in the current **or** next session |
| `protection_native_preflight` | `{ "fixed_vhdx": false }` (optional) | Read only. Result `{ "checks": [ { "id", "status": "pass|warn|fail", "detail" } ], "can_convert": bool, "estimate": { "temp_mb", "minutes", "used_mb", "vhdx_mb", "required_free_mb", "free_mb", "fixed_vhdx" }, "host_volume", "resumable_phase"?, "already_installed"? }`. `can_convert` is false when any check is `fail`. *(Experimental, engine 0.5.0.)* |
| `protection_native_install` | `{ "mode": "convert|image", "fixed_vhdx": bool, "image": { "url", "sha256", "index", "size_bytes"? } (mode image), "restart": { "when": "none|now|if_no_users", "delay_seconds", "message" } }` | Long running; the job is answered later (deferred) with one result. Success: `{ "restart_scheduled": bool, "mode", "phase": "done" }` (with `restart_required: true` when no restart was scheduled). Refused with `state_conflict` (`error_details.reason`: `preflight_failed`, `native_layout_present`, `native_install_in_progress`, `protected_session`); `invalid_request` for a bad payload; `download_failed` / `artifact_hash_mismatch` for the image (SHA-256 and size checked, again after staging); `install_failed` with `rolled_back`, `console_exit_code`, `console_output_tail`; `install_failed` with reason `interrupted` after 3 interrupted continuations (the install was cleaned up). Without `restart` a restart is scheduled; `when: none` leaves it to the operator. *(Experimental.)* |
| `protection_native_uninstall` | `{ "reason": "string" }` | Removal requested (`dmsfreeze vhdx uninstall --request`) and the restart scheduled (`restart_scheduled`; optional `restart` as above); the service OS removes the layout and restarts into the original Windows. `state_conflict` when not in a protected session or not installed. Idempotent by `command_id`. *(Experimental.)* |
| `protection_native_boot_once` | `{ "target": "service-os", "restart": { "when", "delay_seconds", "message" } }` (`restart` optional) | The next restart boots the service OS once. `restart_scheduled` reports the optional restart (scheduled like the other protection commands). `state_conflict` when the layout is missing. Idempotent by `command_id`. *(Experimental.)* |
| `protection_set_local_password` | `{ "password_hash": "pbkdf2-sha256$<iterations>$<salt_b64>$<hash_b64>" }` | Local console password set. Plaintext never leaves the admin's browser session / server request |
| `power_action` | `{ "action": "restart\|shutdown\|logoff\|lock", "delay_seconds": 0-3600, "message": "string", "only_if_no_users": false, "force": false }` | Action scheduled/executed |
| `notify_users` | `{ "title": "string", "message": "string", "timeout_seconds": 0-3600 }` | Message delivered to at least one session, or no session present (`result.sessions = 0`) |
| `wake_on_lan` | `{ "targets": [ { "device_id": "uuid", "mac": "AA-BB-CC-DD-EE-FF", "broadcast": "192.168.1.255\|null", "port": 9 } ] }` | Magic packets sent by this (relay) device; `result.targets[]` per target |

**Native install progress** *(experimental, engine 0.5.0 / agent)*. `protection_native_install` runs for minutes to
hours and posts its single result at the end (a deferred job: the agent keeps checking in meanwhile). Progress travels with the
check-ins: the report's `protection.native_install` object `{ "command_id", "mode", "state": "running|succeeded|failed", "phase", "percent", "message"?, "started_at", "updated_at" }`
(kept for 24 h after the end), and `protection.events[]` entries of type `native_install_progress`
`{ "id": "<uuid>", "type": "native_install_progress", "severity", "occurred_at", "details": { "phase", "percent", "message"? } }` at every phase change and every 10 %.
These events are made by the agent (the engine does not run the install); their `id` is a name-based (version 5) UUID of `native-install:<command_id>:<n>` (the server only accepts UUID ids; the number continues after an agent restart, so an id is never reused), and the agent does not pass their
acknowledgements to the engine (it keeps the ids it made with the job record). They are placed in `protection.events[]` of the check-in report body. `phase` is one of `download` (image mode, 0-10 %), `preflight, snapshot, capture, create_vhdx, apply, bcd_ready, provision, service_os, cleanup, done`.
The agent survives its own restart: the record lives in `ProgramData\DMS\Agent\state\native-install\job.json`; the persisted signed command is verified again and the (resumable)
console is run again, at most 3 times. The engine event `native_service_op` (VHDX_PROVIDER_CONTRACT.md section 9) reports the outcome of an uninstall carried out in the service OS.

**Changes on a protected device** *(amended, review items C-7 / C-9)*. Anything installed while the current
session writes to the overlay is discarded at the next restart.
- `protection_engine_install` is refused with `state_conflict` while the current session is protected.
  *(Resolved at integration: it is not a §4.1 maintenance task type, and the server does not offer it as one.)*
  To upgrade a protected device, an operator first thaws it (`protection_set_mode` thawed with a restart),
  installs, and then freezes it again. Upgrading inside a maintenance window is a later-phase item, listed in
  `KNOWN_LIMITATIONS.md`.
- Existing software jobs, `run_command` and `update_agent` keep their behaviour, for backward compatibility.
  If the current session is protected and not in maintenance, the agent adds this to their result:
  `"protection_notice": { "code": "changes_discarded_on_restart", "effective_state": "protected", "message": "..." }`.
  The server shows the notice and recommends `protection_maintenance`.
- `uninstall_agent` never deletes `C:\ProgramData\DMS\Freeze`, because the engine is independent of the
  agent. While any volume is protected in the current session it is refused with `state_conflict`, because
  the removal would be reverted at the next restart.

### 4.1 `protection_maintenance`

```json
{
  "maintenance_id": "uuid",
  "duration_minutes": 120,
  "lock_users": false,
  "require_no_users": false,
  "restart_delay_seconds": 120,
  "notify": { "title": "Scheduled maintenance", "message": "This computer will restart for maintenance." },
  "on_failure": "refreeze",
  "tasks": [
    { "job_type": "install_msi", "payload": { "...": "existing handler payload" }, "continue_on_error": false }
  ]
}
```

- Allowed `tasks[].job_type`: the existing software handlers (`install_package`, `uninstall_package`,
  `install_msi`, `uninstall_msi`, `install_exe`, `uninstall_exe`, `install_archive`, `uninstall_archive`,
  `install_custom`, `reconcile_software_inventory`) and `run_command`. Tasks are covered by the outer
  envelope signature and run through the existing handler implementations in-process.
- Workflow (agent orchestrator, state persisted in a restore-proof location so it survives restarts):
  `preflight` (engine reachable, provider available, disk space, no conflicting maintenance)
  → notify users → `thaw_requested` (engine `begin_maintenance`, restart)
  → `thawed_verified` (provider confirms current session thawed)
  → `executing` (tasks in order; stop at first failure unless `continue_on_error`)
  → `refreeze_requested` (engine `end_maintenance`, restart)
  → `verifying` (provider confirms protected again)
  → `completed` | `failed` | `cancelled` | `timed_out`.
- If the device was already thawed when maintenance started, no restarts are performed and the prior
  mode is restored at the end.
- **Deadline guarantee (engine-owned):** `started_at + duration_minutes`. When it passes, the engine
  re-requests the prior mode for the next boot even if the agent or server is gone, and records
  `maintenance_deadline_enforced`. A device is never left thawed indefinitely by a failed maintenance.
- *Amended at integration:* `begin_maintenance` also takes an optional `on_deadline` restart request
  (`Dms.Freeze.Client`). The DMS agent does not send one, so the engine default applies:
  `{ "when": "if_no_users", "delay_seconds": 120 }`. When it enforces the deadline, the engine schedules a
  restart with a 120-second countdown if nobody is signed in. If someone is signed in, the restart stays
  pending and happens once nobody is signed in, for up to 24 hours. The reboot-loop guard (at most 4
  engine-requested restarts in 60 minutes) can block it (event `restart_blocked_by_guard`); without a restart
  the restored mode takes effect at the next restart. `{ "when": "none" }` turns the restart off.
- *Amended (engine 0.5.3):* the guard counts only restarts the engine itself scheduled (not user/OS restarts, not `power_action`, not forced ones) and does not apply to the vhdx refreeze completion restart.
  A restart that is blocked or waiting for users is reported: `providers[<active>].details.pending_restart { reason, blocked_by, since }` and the warning `restart_pending`.
- The job result is posted **once**, at the end, with a per-phase/per-task log. Intermediate progress is
  visible through `protection.maintenance` in check-in reports.

---

## 5. Engine local API (summary — `Dms.Freeze.Client` is the reference)

- Transport: named pipe `\\.\pipe\dms-freeze-v1`, remote clients rejected, pipe ACL = `SYSTEM` +
  `BUILTIN\Administrators` only. The server verifies the caller's token (impersonation) on every request.
- Framing: 4-byte little-endian length prefix + UTF-8 JSON. Request
  `{ "api_version": 1, "id": "uuid", "op": "string", "args": {} }`, response
  `{ "api_version": 1, "id": "uuid", "ok": true, "result": {}, "error": { "code": "...", "message": "..." } }`.
- Unknown `api_version` → `unsupported_api_version`. Additive changes keep version 1.
- Callers running as `SYSTEM` (the DMS agent) are trusted by identity. Interactive administrators must also
  pass the local console password when one is configured, or a valid recovery code.
- Full operation list, arguments and errors: `freeze/docs/api/LOCAL_ENGINE_API.md`.

---

## 6. Error codes (shared)

`engine_unavailable`, `unsupported_api_version`, `provider_unavailable`, `edition_unsupported`,
`not_elevated`, `invalid_request`, `exclusion_denied`, `state_conflict`, `maintenance_active`,
`maintenance_not_found`, `restart_required`, `overlay_critical`, `overlay_exhausted`,
`verification_failed`, `timeout`, `unauthorized`, `recovery_code_invalid`, `recovery_locked_out`,
`artifact_hash_mismatch`, `download_failed`, `install_failed`, `internal_error`.

Report-only error codes (in `errors[]`, never returned by an operation): `state_not_durable` (§3, amended C-2/C-5) and *(amended, native provider)* `driver_filter_without_driver` (critical: a volume device lists the DMS Freeze filter while its driver is not installed; the engine removes its own entry and records `driver_filter_removed`). *(amended, agent 1.15.5)* `recovery_key_withheld` (warning, added by the agent, not the engine: the report's `recovery_key` was removed because the DMS address is not https and `DMS_ALLOW_INSECURE_RECOVERY_KEY` is not set; older agents sent this warning as `internal_error` with the same message, and the server reads it as `recovery_key_withheld`).

*Amended at integration:*
- `E_WRONG_DEVICE` is an agent job-pipeline code, not an engine code. A validly signed command addressed to
  another device is refused with it: it is neither acknowledged nor executed.
- When the agent withholds the recovery key (the server address is plain `http` to another computer, see
  `IMPLEMENTATION_STATUS.md` A-4), the report carries `recovery_key: null` and an `errors[]` entry with code
  `internal_error` and severity `warning`. The engine keeps the key until a server acknowledges it.
- `lock_users` (§4.1) and the modes `thawed_locked` and `audit_only` are refused with `invalid_request` by the
  current engine build, which has no session restrictor. The server therefore defaults `lock_users` to false.

---

## 7. Recovery codes (offline, one-time)

- The engine generates a 32-byte per-installation secret at first start (DPAPI `LocalMachine`, file ACL
  SYSTEM + Administrators). It is delivered once to the server through `protection.recovery_key` and is
  stored server-side **encrypted** (Laravel `Crypt`). After `protection_ack.recovery_key_id` the engine
  stops sending it.
- Challenge: the engine shows 9 random digits (`123-456-789`) bound to a purpose:
  `thaw_next_restart`, `unlock_console_60m`, `emergency_recovery`.
- Response (10 digits):
  `HMAC-SHA256(secret, "dmsfz-recovery-v1|" + challenge_digits + "|" + purpose)` → first 8 bytes as an
  unsigned big-endian 64-bit integer → `mod 10^10` → left-pad with zeros to 10 digits.
- Single use; a challenge expires after 24 h; 5 failed attempts → 15-minute lockout. Both sides audit.
- Test vector (verified independently with .NET `HMACSHA256` and PHP `hash_hmac` + bcmath):
  secret = 32 bytes `0x00, 0x01, ..., 0x1F`, challenge `123456789`, purpose `thaw_next_restart`
  → HMAC hex `48689ddb1b2124379df01ae2b6f6eb88376c6d8c3fef65eaefb133b162f7d31b`
  → first 8 bytes as uint64 `5217593732687275063` → **response `2687275063`**.
  Engine and server unit tests must both assert this value.
- PHP note: 64-bit unsigned arithmetic must use `bcmath` (installed); never floats, never signed `unpack('J')`.

## 7.1 Local console password hash
`pbkdf2-sha256$<iterations>$<salt_b64>$<hash_b64>` — PBKDF2-HMAC-SHA256, 16-byte random salt,
32-byte derived key, standard base64 with padding. Server default 600000 iterations; the engine rejects
hashes with fewer than 100000 iterations. Verification uses a constant-time comparison.

---

## 8. Permissions (backend RBAC slugs)

| Slug | Grants |
|---|---|
| `protection.view` | All Workstation Protection pages, read-only |
| `protection.operate` | Freeze/thaw/restart/power/notify/status/diagnostics commands |
| `protection.manage` | Protection policies, volumes, overlay, exclusions, schedules, blackout periods, settings |
| `protection.recovery` | Recovery codes, emergency recovery, engine uninstall |
| `protection.releases` | Engine releases, engine deploy/update |

`super-admin` receives all. Every protection mutation writes an audit-log entry through the existing
`AuditLogger`. AI-originated protection actions must go through the existing approval workflow; engine
uninstall, emergency recovery, storage formatting and driver installation are always human-approved.

---

## 9. Safety rules for this development environment

The development host is the owner's **primary Windows 10 Pro workstation** (not elevated).

- Never run state-changing system commands: `dism /enable-feature`, any mutating `uwfmgr` command,
  `bcdedit`, `sc create|config|delete`, `pnputil`, `devcon`, `manage-bde`, `shutdown`, `schtasks /create`,
  `reg add|delete` under HKLM, `diskpart`, `format`, VHD creation/attach, driver or service installation.
- Unit tests use fakes for process execution, registry, WMI and the clock.
- Tests that change machine state are opt-in only (`DMS_FREEZE_VM_TESTS=1`) and are meant for disposable VMs.
- Do not claim a validation that did not run. Record what ran and what is blocked.
