# DMS Workstation Protection - Server API

Backend module of the DMS Freeze project (`backend/`, Laravel 11). This document describes everything the
server exposes or consumes for Workstation Protection:

| Section | Content |
|---|---|
| 1-2 | Conventions shared by all endpoints (errors, pagination, idempotency, tenancy) and the permission model |
| 3 | What the agent sends (the optional `protection` report) and what the server answers (`protection_ack`) |
| 4 | The job types the server emits to devices, command lifecycle, maintenance and Wake-on-LAN payloads |
| 5 | Every admin REST endpoint: method, path, permission, request, response, errors |
| 6-9 | Approvals, display-status derivation, maintenance scheduling semantics, recovery codes |
| 10-11 | Operations (scheduler, artisan commands) and the data model |
| 12-13 | Additions to `INTEGRATION_CONTRACT.md`, and what is and is not verified |

`INTEGRATION_CONTRACT.md` stays authoritative. Section 12 lists what this implementation adds to it and the
(few) places where it chose between options the contract leaves open. Examples use shortened, made-up ids and
hostnames; the response shapes shown here come from the real code (see section 13 for what is tested).

---

## 1. Conventions

### 1.1 Base paths and authentication

| Surface | Path | Authentication |
|---|---|---|
| Admin REST API | `/api/v1/protection/...` | Laravel Sanctum bearer token (`Authorization: Bearer <token>`), plus a permission per route (section 2) |
| Engine artifact download | `GET /api/v1/protection/engine-releases/{releaseId}/download` | none - the relative URL signature (`signed:relative`) authorises it; used by devices through the link inside `protection_engine_install` jobs |
| Agent endpoints (existing) | `POST /api/v1/device/checkin`, `/heartbeat`, `/job-result` | existing device authentication (unchanged) |

Send `Accept: application/json` and `Content-Type: application/json` (except the release upload, which is
`multipart/form-data`). Missing/invalid token: `401 {"message":"Unauthenticated."}`.

### 1.2 Data conventions

- **Timestamps** in every protection API response are UTC ISO-8601 with a trailing `Z`
  (`2026-11-27T10:00:00Z`). Input timestamps may be any ISO-8601 string with an offset. Fields of the
  *existing* agent endpoints (for example `server_time`) keep their existing format.
- **Ids** are UUID strings. User ids (`requested_by`, `decided_by`, `created_by`, ...) are integers.
- **Empty objects** that the server stores (for example `providers[].details`, or `params` of an action that has
  no parameters) are rendered as `[]` because PHP cannot tell an empty object from an empty list. Treat an
  empty array as an empty object.
- **Booleans** in query strings accept `true`, `false`, `1`, `0`.
- **Lists** are paginated with the envelope below unless an endpoint says otherwise (`/groups`, `/policies`,
  `/events/trend`, `/schedules/preview` return `{"data": [...]}` only).

```json
{
  "data": [ ],
  "meta": { "current_page": 1, "per_page": 25, "total": 130, "last_page": 6, "from": 1, "to": 25 }
}
```

`page` (1-100000) and `per_page` (1-200) are accepted by every paginated endpoint. Default `per_page` is 25,
except events, volumes and persistent spaces (50).

### 1.3 Error envelope

Errors produced by the module:

```json
{ "message": "Human readable text", "code": "snake_case_code", "errors": { "field": ["..."] }, "details": { } }
```

`errors` (validation) and `details` (machine-readable context) are present only when they have content.
Two other shapes can occur and are not produced by this module: the route-level permission check answers
`403 {"message":"Forbidden"}` (no `code`), and the generic approval endpoints answer
`409 {"message":"Protection approvals must be decided through ..."}`.

| HTTP | `code` | Meaning |
|---|---|---|
| 401 | - | No/invalid bearer token |
| 403 | - (`message: Forbidden`) | Route middleware: the caller lacks the route's permission or is inactive |
| 403 | `forbidden` | Controller-level permission (the permission depends on the request, e.g. the action of a command) |
| 403 | `self_approval_not_allowed` | `protection.approvals.require_distinct_approver` is on and the approver is the requester |
| 403 | `protection_job_type_reserved` | Generic `POST /api/v1/admin/jobs` was used with a protection job type |
| 404 | `not_found` | Unknown device, group, command, batch, schedule, blackout, release or approval |
| 404 | `release_not_found` | `engine_install` referenced an unknown release |
| 409 | `idempotency_key_reused` | Same idempotency key, different request |
| 409 | `command_not_cancellable` | Command already started or finished |
| 409 | `approval_already_decided`, `approval_expired` | Approval was decided / is past its 24 h window |
| 409 | `release_exists`, `release_active`, `release_in_use`, `release_retired`, `artifact_missing` | Release lifecycle conflicts (section 5.7) |
| 409 | `recovery_key_unavailable`, `recovery_key_unreadable`, `no_refused_recovery_key` | No usable recovery key for the device (`recovery_key_unavailable` is also the answer of the forget action when no key is stored). `no_refused_recovery_key`: the forget action needs a different key that the device offered and the server refused (section 5.8) |
| 422 | `validation_failed` | Field validation (`errors` keyed by field; command params are keyed `params.<field>`) |
| 422 | `unknown_devices`, `unknown_groups`, `no_targets`, `too_many_targets` | Target resolution (`details` lists the offending ids / count) |
| 422 | `local_password_not_configured` | `set_local_password` without a stored console password |
| 422 | `public_base_url_unreachable` | The artifact link would point at localhost / 127.0.0.1 / ::1 |
| 422 | `task_package_missing`, `task_payload_failed`, `task_invalid` | A maintenance task cannot be turned into a job payload |
| 429 | `rate_limited` | More than `protection.recovery.max_codes_per_device_per_hour` codes for one device (`details.retry_after_seconds`) |
| 429 | - | Laravel throttle (`protection-recovery` 10/min, `protection-secret` 5/min) |

### 1.4 Idempotency

`POST /commands`, `POST /releases/{id}/deploy` and `POST /settings/local-password/push` accept an
`Idempotency-Key` header; `POST /commands` also accepts `idempotency_key` in the body (if both are present they
must be equal). Allowed characters: letters, digits, `.`, `_`, `:`, `-` (max 128). The key is scoped per
**device**:

- the same key with the same request returns the existing commands (`200`, `status: "unchanged"`, every command
  flagged `"duplicate": true`) and creates nothing;
- the same key with a different request is `409 idempotency_key_reused`.

Independently of keys, an identical request (same device, action, params, reason and expiry) while a matching
command is still open is returned as a duplicate instead of creating a second job.

### 1.5 Tenancy, audit, rate limits

- Standalone mode (`DMS_STANDALONE_MODE=true`, the default): one organisation, no tenant scoping.
  Multi-tenant mode: every protection model carries `tenant_id`, is scoped by the existing `BelongsToTenant`
  global scope and every query, command, approval and schedule stays inside the caller's tenant.
- Every mutation writes an `audit_logs` entry through the existing `AuditLogger`
  (`protection.command.create|cancel|approved|rejected|failed`, `protection.schedule.create|update|delete`,
  `protection.blackout.create|update|delete`, `protection.release.create|update|activate|retire|delete`,
  `protection.settings.update`, `protection.local_password.set|cleared`,
  `protection.recovery.requested|issued|approved|rejected`, `protection.recovery_key.stored|rotated|refused|forgotten`).
  Recovery secrets, challenges, response codes, the console password and its hash are never written to audit
  entries, events or logs.

---

## 2. Permissions

| Slug | Grants (contract section 8) | Routes |
|---|---|---|
| `protection.view` | All read-only pages and queries | every `GET`, plus `GET /recovery/coverage`, `GET /settings`, `GET /commands/catalog` |
| `protection.operate` | Freeze/thaw, restart/power, notify, status, diagnostics, maintenance cancel, wake-on-LAN | `POST /commands` for the actions below, `POST /commands/{id}/cancel` |
| `protection.manage` | Policies, volumes/overlay/exclusions (`configure`), maintenance, schedules, blackouts, settings, console password | schedule/blackout/settings/policy-validate routes, `configure`, `maintenance`, `set_local_password` |
| `protection.recovery` | Recovery codes, emergency recovery, engine uninstall | `POST /recovery/response`, `POST /devices/{deviceId}/recovery-key/forget`, `GET /recovery/operations`, `engine_uninstall`, deciding recovery/uninstall approvals |
| `protection.releases` | Engine releases and deployment | release routes, `engine_install` |

`super-admin` roles receive all five (migration `2026_11_27_100500_add_protection_permissions` for existing
installs, `RolePermissionSeeder` for fresh installs; both idempotent). Permission needed per command action:

| `action` | Permission | Always needs approval |
|---|---|---|
| `set_mode`, `status`, `diagnostics`, `maintenance_cancel`, `power`, `notify`, `wake_on_lan` | `protection.operate` | no |
| `discard_maintenance` | `protection.manage` | **always** (it throws away maintenance work); reason required; never offered to AI |
| `configure`, `maintenance`, `set_local_password` | `protection.manage` | no |
| `engine_install` | `protection.releases` | no |
| `engine_uninstall` | `protection.recovery` | **yes** (every origin) |
| `native_preflight`, `native_boot_once` | `protection.operate` | no |
| `native_install`, `native_uninstall` | `protection.manage` | **yes**: the requester confirms with their own password (`confirm_password`) and the command runs at once; an AI-created request waits for one admin's password |

AI-originated commands (`origin: "ai"`, possible only through the PHP service, never through this REST
endpoint, which always records `origin: "human"`) need a human approval for every mutating action; read-only
actions (`status`, `diagnostics`, `notify`) do not. `GET /commands/catalog` reports `allowed` per action for the
calling user.

---

## 3. Agent ingestion: the `protection` report

The agent adds an **optional** `protection` object (contract section 2, schema `dms.protection-report.v1`) to
the JSON body of `POST /api/v1/device/checkin` and `POST /api/v1/device/heartbeat`. Job results of protection
jobs carry the same object under `result.protection` (taken after the operation).

### 3.1 Server behaviour

- **Absent** `protection` key (older agents): nothing changes; the response has no `protection_ack`.
- **Unknown keys** are ignored, never rejected. Only keys that are *present* are applied, so a partial report
  cannot erase earlier state (an explicit `null`, e.g. `"pending": null`, does clear a value).
- **The report can never make the request fail.** A malformed report is recorded as a
  `protection_report_invalid` server event (throttled per problem signature) and the previous good state is kept:
  - *fatal* problems (nothing but events and the recovery key is applied): not an object, empty report (no known
    key), larger than 1 MiB, unsupported `schema`, or the wrong type in a core field (`engine`, `providers`,
    `requested_mode`, `effective_state`, `restart_required`, `maintenance`, `volumes`, `overlay`, `errors`);
  - *non-fatal* problems (applied, sanitised): bad timestamps, over-long strings, unknown enum values, ...
- **Staleness**: a report whose `state_revision` is lower than the stored one (same `engine.install_id`) - or, when
  no revision is present, whose `collected_at` is older - is ignored.
- **Secrets**: keys that look secret (`secret`, `password`, `token`, `private_key`, `credential`, `recovery_key`)
  inside free-form detail objects are redacted. `result.protection.recovery_key.secret_b64` is replaced by
  `"[redacted]"` before the job result is stored or audited.
- **Events** (`events[]`, max 100 per report) are inserted idempotently per `(device, id)`; every accepted or
  already-known id is acknowledged.
- **Recovery key** (`recovery_key {key_id, secret_b64}`): the 32-byte secret is stored encrypted with Laravel
  `Crypt`. The first key a device delivers is stored (event `recovery_key_received`, audit `protection.recovery_key.stored`).
  A report with a different `key_id` replaces the stored key only when the request was verified with the device's
  registered Ed25519 request-signing key (`VerifyDeviceRequest`, `auth_mode` `signature`; a key past its `valid_to`,
  a year after its last verified request, does not count, see `IMPLEMENTATION_STATUS.md` F-18): event `recovery_key_rotated`
  (warning), audit `protection.recovery_key.rotated`. In an unsigned request a different key is refused: it is neither
  stored nor acknowledged (`protection_ack.recovery_key_id` is null, so the engine keeps offering it with each report),
  the stored key is kept, and a critical event `recovery_key_refused` (details `key_id`, `stored_key_id`) and an audit
  entry `protection.recovery_key.refused` are recorded once per refused key id. The rest of the report is still applied,
  and the same rule holds for a report in a job result. A refused key is accepted after an administrator forgets the
  stored key (`POST /devices/{deviceId}/recovery-key/forget`, section 5.8). The key is acknowledged by `key_id`. The
  secret is never logged, returned or audited: events and audit entries carry key ids only.
- **Display status** is derived from the report with the contract 1.5 rules and stored (`display_status`);
  *offline* is **not** stored: it is computed at query time from `devices.last_seen_at` and the setting
  `protection.offline_after_minutes` (default 15) and always wins.

### 3.2 Accepted fields

| Field | Type | Notes |
|---|---|---|
| `schema` | string | must be `dms.protection-report.v1` when present |
| `collected_at` | ISO-8601 | agent clock |
| `source` | string | `engine` or `agent_probe` |
| `engine` | object | `installed`, `reachable`, `version`, `api_version`, `install_id`, `operating_mode` |
| `active_provider` | string\|null | `uwf`, `native`, or null |
| `providers[]` | list | `{id, available, reason, details}` (`reason` per contract 2). The `native` entry's `details` are typed, see 3.2.1 |
| `requested_mode` | string\|null | `frozen`, `thawed`, `thawed_locked`, `thawed_restarts`, `maintenance`, `audit_only`, `emergency_recovery` |
| `effective_state` | string | `protected`, `unprotected`, `partial`, `maintenance`, `error`, `unsupported`, `unknown` |
| `restart_required` | bool | drives `pending_restart` |
| `pending` | object\|null | `{mode, reason}` |
| `thaw_restarts_remaining` | int\|null | |
| `maintenance` | object\|null | `{id, phase, started_at, deadline_at, tasks_total, tasks_completed, last_error}` |
| `volumes[]` | list | `{volume, protected_current, protected_next, filesystem, size_bytes, free_bytes}` plus, from the native driver, the optional keys of 3.2.1 |
| `overlay` | object | `{type, max_size_mb, used_mb, available_mb, warning_threshold_mb, critical_threshold_mb, status}` |
| `exclusions` | object | `{files[], registry[]}` |
| `persistent_spaces[]` | list | `{id, label, drive_letter, size_mb, hidden, status}` |
| `compatibility` | object | OS, edition, build, architecture, firmware, secure boot, BitLocker, fast startup, hibernation, domain |
| `recovery_key` | object\|null | `{key_id, secret_b64}`, present only until acknowledged |
| `events[]` | list | `{id, type, severity, occurred_at, details}` |
| `errors[]` | list | `{code, message, severity}`; a `critical` error makes the status `error` |
| `state_revision` | int | monotonic per engine installation |

#### 3.2.1 Native kernel driver fields (Phase 5, all optional and additive)

A report from a device that uses, or could use, the native driver may carry more keys. Missing keys stay missing in what
is stored (a UWF report is stored exactly as before); unknown keys are ignored; values of the wrong type or outside the
vocabulary degrade to `null` (or `unknown` for `overlay_status`, `error` for `control_device`), never to a "good" value.

`volumes[]` entries:

| Key | Type | Notes |
|---|---|---|
| `instance_id` | string | the driver's volume instance (<= 128 chars) |
| `driver_state` | string | `pass_through`, `protected`, `protection_failed`, `not_attached`; anything else is stored as `null` |
| `overlay_max_mb`, `overlay_used_mb` | number >= 0 | per-volume share of the overlay budget and its use |
| `overlay_status` | string | `normal`, `warning`, `critical`, `exhausted`, `unknown` |
| `writes_redirected`, `writes_failed`, `reads_served` | int >= 0 | driver counters |
| `last_error` | string\|null | for example `"0xC000009A"` (<= 64 chars) |

`providers[]` entry `native`, `details`: `implemented`, `driver_service_present`, `driver_package_bundled`, `test_signing`,
`system_volume_supported` (bool\|null); `driver_version` (string\|null, for example `0.2.0-phase5`); `protocol_version`,
`attached_volumes`, `attach_failures` (int >= 0 \| null); `capabilities`, `overlay_types` (string lists, <= 16 items);
`control_device` (`open`, `absent`, `access_denied`, `error`). Other keys are kept as a redacted free-form object.
`overlay` for native is `{type: "ram", max_size_mb, used_mb, status}`.

The display status is unchanged: it comes from `effective_state` only (section 7). A volume in `driver_state = protected`
never makes a device `protected` on its own, and `protection_failed` never changes the status by itself; the pages and risk
signals show it as a problem instead. When a report newly shows a volume in `protection_failed`, the server records one
critical server event `driver_volume_failed` (`details.volumes`).

Engine refusals of a native request reach the server as a job result with `error_code` `invalid_request` and
`details.reason` one of `system_volume_not_supported`, `paging_or_dump_on_volume`, `overlay_type_not_supported` (and the Phase 6 reasons of 3.2.2); unsupported
operations (commit, servicing mode, exclusions, persistent spaces) are `provider_unavailable`. The command's
`result_summary.reason` carries the machine-readable reason (`[a-z0-9_]{1,64}` only) next to `error_code`.

#### 3.2.2 Native driver protocol 3 fields (Phase 6, all optional and additive)

Same rules as 3.2.1 (missing stays missing, unknown keys ignored, wrong values degrade to `null`).

`volumes[]` entries gain: `is_system` (bool), `overlay_type` (`ram|disk`), `session_mode` and `next_mode` (`frozen|thawed|thawed_restarts`; `next_mode`
is the control block), `thaw_restarts_remaining` (int >= 0), `control_status` (`ok|fail_safe_default|read_error|no_layout`), `overlay_encrypted`
(bool), `pass_through_mb` (number >= 0), `layout_valid` (bool|null).

`providers[native].details` gains: `capabilities` may list `disk_overlay`, `system_volume`, `pass_through_ranges`, `control_block`,
`overlay_encryption`; `boot_start` (bool); `system_volume_readiness` `{paging_file_on_volume, hibernation_enabled, fast_startup_enabled,
system_restore_enabled, dedicated_dump_on_volume, defrag_task_enabled}` (each bool|null, `true` = still in effect, so C: is ready only when
all are `false`; other keys are dropped); `state_space` `{status (attached|detached|missing|error), size_mb}`.

`persistent_spaces[]` entries gain `host_volume` (drive letter, normalised to `X:`) and `kind` (`user|state`); `drive_letter` may be `null` (hidden).

Report-only error codes `layout_moved` and `state_space_unavailable` (next to `state_not_durable` and `driver_filter_without_driver`): critical,
the device shows as `error`; plain-language hints on the pages. Refusal reasons in `result_summary.reason`: `system_volume_not_ready`,
`layout_moved`, `persistent_space_requires_thawed` (error code `state_conflict`), `driver_lacks_capability`, plus the Phase 5 ones
(`system_volume_not_supported` now only means an older driver build).

Display status is unchanged (only `effective_state` protected means protected). Derived facts (`NativeDriverFacts`, shown under
`GET /devices/{id}` `protection.native_driver` and the fleet blocks): `has_system_volume_capability`, `has_disk_overlay_capability`,
`system_volume_readiness`, `readiness_problems[]`, `system_volume_wanted|protected|not_ready`, `control_problem_volumes[]`,
`layout_invalid_volumes[]`, `state_space`, `persistent_spaces[]`, and warnings `system_volume_not_ready`, `control_block_fail_safe`,
`layout_invalid`, `state_space_detached|missing|error`. `GET /overview` and `GET /reports/summary` `native_driver` also carry
`system_protected_devices`, `system_not_ready_devices`, `layout_moved_devices`, `state_space_unavailable_devices`.

Command results: `result_summary` keeps `restart` (`{requested, scheduled, deferred_reason}`) and `warnings[]` from the engine result, so a
`set_mode` with `restart.when = now` that the engine did not schedule (`deferred_reason: restart_loop_guard`) is visible in the command object
(`scheduled: false`) and the pages show an amber "Restart not scheduled" notice.

#### 3.2.3 Providers and DMS Native Protection (`vhdx`) fields (draft v0, experimental, all optional and additive)

Provider catalog (single source in the backend: `App\Support\Protection\ProtectionProviders`, mirrored from the engine `ProviderCatalog`). Wire ids never change:

| id | Display name | Stability | In a rule / volume command | Rule fields beyond the common ones (`provider`, `volumes`, `initial_mode`, `disable_fast_startup`) |
|---|---|---|---|---|
| `uwf` | Microsoft UWF (optional) | production | yes | `overlay`, `file_exclusions`, `registry_exclusions`, `exclusion_presets`, `persistent_spaces` |
| `native` | DMS Kernel Protection (research) | research | yes | `overlay`, `persistent_spaces` |
| `vhdx` | DMS Native Protection (experimental) | experimental | yes | `baseline`, `host_space`, `persistent_folders` |
| `recovery` | DMS Recovery (experimental) | experimental | no (refused with `provider_not_available`; later) | none |

`auto` is also accepted in rules and volume commands. `GET /devices` accepts `provider` = `uwf|native|vhdx|recovery|none`; a device row also carries
`provider_summary` (`{id, label, stability, stability_tone, summary}`, `summary` = `{text, warnings[], host_status}` for `vhdx`, else `null`). Unknown
provider ids in a report are stored as received (bounded, redacted) and shown by their id.

`boot` (top-level object, `null` or absent for other providers; a report from another active provider that omits it clears the stored one; stored in the
nullable JSON column `device_protection_states.boot`, migration `2026_11_30_120000`): `provider`, `booted_from` (`child_a|child_b|base|other|unknown`),
`session` (`frozen|thawed|unknown`), `next_boot` (`child_a|child_b|base|unknown`), `next_child_ready` (bool), `child_reused` (additive bool: true when this frozen session started in a child an earlier session had already used, so that session's changes may still be present; absent when unknown; set by two signals: the engine's own session stamp, and the number of `Microsoft-Windows-Kernel-General` event 12 records in the running child's System log after the child was created: 2 or more means it was booted before, even in a session where the engine did not run), `baseline {version, created_at, size_mb, identifier}`,
`baselines[]` (max 16, `{version, created_at, size_mb, current}`), `host_free_mb`, `child_used_mb` (numbers >= 0), `boot_entries {frozen, baseline, default
(frozen|baseline|other), consistent}`, `rotation {last_at, duration_ms, error}`, `integrity {baseline_unchanged_since_freeze, boot_configuration_expected}`.
Unknown enum values degrade to `unknown`/`null`, wrong types to `null`, unknown keys are dropped. `providers[vhdx].details` is typed: `display_name`,
`stability`, `implemented`, `native_boot`, `host_volume` (`X:`), `bitlocker_compatible`. The report's `overlay` may use `type: "vhdx_child"`.

Report-only error codes (never returned by an operation; same handling as `state_not_durable`): `host_volume_low_space` (warning or critical as the report says),
`boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active` (critical). A critical error makes the device show as
`error`; nothing else about `boot` changes the display status (the device is Protected only while `effective_state` is `protected`). Plain-language hints on the pages
(`ProtectionFormat::errorHint`), risk findings `protection_<code>` (high), and the assistant is diagnostic first for them (collect diagnostics, then refresh status):
there is no new mutating AI action, and `bcdedit` and `DMSNative` paths are reserved tooling in `ProtectionJobGuard`.

Derived facts (`VhdxProviderFacts`, under `GET /devices/{id}` `protection.vhdx` and `protection.boot`): `present`, `active`, `native_boot`, `has_boot`,
`booted_from`, `session`, `next_boot`, `next_child_ready`, `baseline`, `baselines[]`, `host_free_mb`, `host_status` (`normal|warning|critical|unknown`, from the
policy's `host_space` thresholds, defaults warning below 20480 MB and critical below 10240 MB), `child_used_mb`, `boot_entries`, `rotation`, `integrity`,
`warnings[]` (`native_boot_not_active`, `next_child_not_ready`, `child_rotation_failed`, `boot_configuration_tampered`, `baseline_integrity_failed`,
`host_volume_low_space`), `has_tamper_alert`, `low_host_space`, and the fixed `bitlocker_notice`. `GET /overview` and `GET /reports/summary` gain
`provider_fleet` = `{providers[] {id,label,stability,devices,protected}, vhdx {native_boot_devices, low_host_space_devices, critical_host_space_devices,
tamper_alert_devices, not_active_devices, rotation_problem_devices}}`.

Limitation to show honestly: BitLocker is not available with this provider (Microsoft does not support BitLocker on the host volume or inside a VHDX that Windows
boots from; ADR-0001). The provider is experimental, not production-ready and pending validation on lab devices.

### 3.3 The acknowledgement

Every check-in/heartbeat that carried a `protection` object adds this key to its response (older agents ignore it):

```json
"protection_ack": { "recovery_key_id": "key-1", "event_ids": ["6f1c9b0e-7a43-4b0e-9b53-1d1f3d5f9a10"] }
```

`recovery_key_id` is `null` unless a key was stored or already known in this report (a different key in an unsigned
request is not acknowledged, section 3.1); `event_ids` lists the acknowledged engine events. The same key is also added to the **job-result** response when the result carried a protection
report (an additive extension, see section 12). If the server fails internally while ingesting, it answers
`{"recovery_key_id": null, "event_ids": []}` so the engine keeps its events and key for the next attempt.

Check-in also never hands out a job whose `jobs.expires_at` has passed. While the kill switch
(`jobs.kill_switch`) is on, check-in returns no commands (existing behaviour) but still ingests the report.

### 3.4 Server events

Besides the engine's own events (`source: "engine"`), the server records `source: "server"` events:
`first_report`, `protection_report_invalid`, `effective_state_changed`, `display_status_changed`,
`restart_required_changed`, `overlay_status_changed`, `driver_volume_failed`, `maintenance_phase_changed`, `engine_installed`,
`engine_removed`, `engine_version_changed`, `recovery_key_received`, `recovery_key_rotated`, `recovery_key_refused`,
`recovery_key_forgotten`, `command_finished`,
`maintenance_dispatched`, `maintenance_finished`, `maintenance_window_missed`, `maintenance_blocked`,
`maintenance_skipped`, `protection_notice`, `job_state_conflict`. `GET /events/types` returns the types seen so far
merged with this list. Events older than `protection.events.retention_days` are pruned daily.

### 3.5 Notices and refusals on jobs that are not protection commands

Contract section 4 ("Changes on a protected device") lets the agent report two things on the results of the
*existing* job types. They arrive on `POST /api/v1/device/job-result` like any result and need no new endpoint:

| What the agent sends | Where it ends up |
|---|---|
| `result_payload.protection_notice` = `{code: "changes_discarded_on_restart", effective_state, message}` on a software (`install_*`, `uninstall_*`, `install_package`, ...), `run_command` or `update_agent` result while the current session is protected and not in maintenance | **1.** The whole result - notice included - is stored unchanged in `job_runs.result_payload` (that is where the Jobs pages can read `protection_notice` from; `ProtectionPresenter::resultNotice($run->result_payload)` returns it normalised: lower-cased `code`, `effective_state` <= 32 and `message` <= 500 characters, `null` when absent or malformed). **2.** One `protection_notice` event (severity `warning`, source `server`, `message` = the notice message, `details {code, effective_state, job_type, job_id, job_run_id, job_status}`) is recorded **once per job run** - a result the agent posts twice does not repeat it - so the notice shows on the Protection Events page and the device detail (`GET /events?type=protection_notice`, `GET /devices/{id}` -> `events`). A malformed notice is ignored; it never fails the result. While a retry is pending nothing is recorded until the final result |
| `error_code: "state_conflict"` on a failed result of any non-protection job, in practice `uninstall_agent` refused while a volume is protected | The run ends `failed` **without automatic retries** (a refusal does not resolve by waiting) and **without the legacy uninstall fallback** (that applies only to `E_UNSUPPORTED`; a script fallback would bypass the refusal); `job_runs.last_error` is set to `state_conflict` so the Jobs pages show the reason; one `job_state_conflict` event (severity `warning`, `details {error_code, job_type, job_id, job_run_id}`) is recorded once per job run |

`protection_engine_install` and `protection_engine_uninstall` are protection commands: when the engine refuses them
with `state_conflict` the command ends `failed` with `error_code: "state_conflict"` (and `result_summary.message`),
a `command_finished` event is recorded, and nothing is retried.

The report-only error code **`state_not_durable`** (contract sections 3 and 6) arrives in `protection.errors[]`
with severity `critical`. It is stored like any report error (`GET /devices/{id}` -> `protection.errors`), a
critical error makes the display status `error` even when `effective_state` is `protected` (contract 1.5 rule 4),
and a `display_status_changed` event (severity `critical`) is recorded. It is not part of the shared operation
error codes (`ProtectionStatus::ERROR_CODES`); `ProtectionStatus::REPORT_ONLY_ERROR_CODES` lists it.

---

## 4. Job types the server emits (server -> agent)

All jobs use the existing pipeline: a `jobs` row plus one `job_runs` row per device, handed out by
`POST /api/v1/device/checkin` inside the signed command envelope (`CommandEnvelopeSigner`, Ed25519, TTL, replay
protection), acknowledged with `job-ack` and completed with `job-result`. There is no parallel dispatch path.

Properties common to every protection job:

- `payload.command_id` = the id of the server-side `protection_commands` row. The payload is therefore always a
  JSON **object** (never `[]`), which the agent's `Dictionary<string, object?>` envelope payload requires. The
  agent must treat a repeated `command_id` as already applied.
- `jobs.expires_at` = creation (or approval) time + `expires_in_minutes` (default `protection.commands.default_expiry_minutes` = 60).
  Check-in never delivers it afterwards; housekeeping marks the command `expired`.
- `jobs.priority`: `protection_maintenance_cancel` 120, `wake_on_lan` 110, `protection_status` and
  `protection_diagnostics` 80, `protection_native_preflight` 90, everything else 100 (higher is delivered first).
- No automatic generic retry: a failed protection job (and `power_action`, `notify_users`, `wake_on_lan`) is not
  re-run by the generic retry loop, because re-running a freeze/thaw, restart or maintenance would repeat a
  disruptive action. The agent's explicit `E_TRANSIENT` retry request is still honoured.
- The generic `POST /api/v1/admin/jobs` endpoint refuses these job types (`403 protection_job_type_reserved`). The web
  re-run routes of the Jobs pages (`POST /admin/jobs/{id}/rerun`, `POST /admin/job-runs/{id}/rerun`) refuse them too
  and the pages show no Re-run button for them: send the action again with `POST /commands`, so that its permission and
  approval apply.
- `GET /api/v1/admin/jobs` and Job Detail show the `password_hash` of a `protection_set_local_password` payload as
  `"[redacted]"`. The device still receives the hash in its signed job.

| `action` -> job type | Payload emitted (besides `command_id`) |
|---|---|
| `set_mode` -> `protection_set_mode` | `{mode, restarts?, restart{when,delay_seconds,message}, reason}` |
| `configure` -> `protection_configure` | the normalised `workstation_protection` config + optional `restart` |
| `status` -> `protection_status` | `{}` |
| `diagnostics` -> `protection_diagnostics` | `{include_events, max_events}` |
| `maintenance` -> `protection_maintenance` | contract 4.1 object, section 4.2 |
| `maintenance_cancel` -> `protection_maintenance_cancel` | `{maintenance_id}` |
| `discard_maintenance` -> `protection_discard_maintenance` | `{maintenance_id?, restart, reason}` |
| `engine_install` -> `protection_engine_install` | `{version, artifact_url, sha256, size_bytes, allow_downgrade}` |
| `engine_uninstall` -> `protection_engine_uninstall` | `{reason}` |
| `set_local_password` -> `protection_set_local_password` | `{password_hash}` (`pbkdf2-sha256$600000$<salt_b64>$<hash_b64>`) |
| `power` -> `power_action` | `{action, delay_seconds, message, only_if_no_users, force}` |
| `notify` -> `notify_users` | `{title, message, timeout_seconds}` |
| `wake_on_lan` -> `wake_on_lan` | `{targets:[{device_id, mac, broadcast, port, command_id}]}` (section 4.3) |
| `native_preflight` -> `protection_native_preflight` | `{}` (section 4.4) |
| `native_install` -> `protection_native_install` | `{mode, fixed_vhdx, restart{when,delay_seconds,message}, image?{url, sha256, index}}` (section 4.4) |
| `native_uninstall` -> `protection_native_uninstall` | `{reason}` (section 4.4) |
| `native_boot_once` -> `protection_native_boot_once` | `{target:"service-os", restart?{...}}` (section 4.4) |

Real examples (emitted by the code):

```json
{ "mode": "thawed_restarts", "restarts": 2,
  "restart": { "when": "if_no_users", "delay_seconds": 120, "message": "Restarting for maintenance" },
  "reason": "Install teaching software", "command_id": "..." }

{ "provider": "auto", "volumes": [ { "volume": "C:", "protect": true } ],
  "overlay": { "type": "disk", "max_size_mb": 4096, "warning_threshold_mb": 3072, "critical_threshold_mb": 3584 },
  "exclusion_presets": ["dms_agent_state", "domain_trust"], "disable_fast_startup": true,
  "restart": { "when": "none", "delay_seconds": 0, "message": "" }, "command_id": "..." }

{ "version": "0.2.0",
  "artifact_url": "https://dms.school.example/api/v1/protection/engine-releases/<id>/download?expires=...&signature=...",
  "sha256": "3a34...4caa", "size_bytes": 2048, "allow_downgrade": false, "command_id": "..." }
```

### 4.1 Command lifecycle and results

`protection_commands.status`:

```
pending_approval -> queued -> sent -> acked -> running -> succeeded | failed
                       \-> expired | cancelled | rejected      (terminal, besides succeeded/failed)
```

- `queued`: job created, waiting for the device. `sent`: handed out by a check-in. `acked`: the device
  acknowledged it (a maintenance execution moves to `running`). `running`: the agent reported
  `status: running`.
- `succeeded` / `failed` come from `job-result` (`status: success` or not). `error_code` is taken from
  `result.error_code` (a contract section 6 code) or, for older shapes, from `result.error` when it is a known
  code. A `command_finished` event is recorded.
- `expired`: not picked up before `expires_at`. `cancelled`: by an operator (`error_code: cancelled`), because a
  newer `set_mode`/`configure` for the same device superseded it (`superseded`), or because its job vanished
  (`job_removed`). `rejected`: its approval was rejected (`approval_rejected`) or expired (`approval_expired`).
- A device that refuses a job because of its protection state (`protection_engine_install` or
  `protection_engine_uninstall` on a protected device) answers `status: failed` with `error_code: state_conflict`:
  the command ends `failed` with that code and is not retried (see 3.5 for `uninstall_agent` and notices).
- A command can be cancelled while `pending_approval`, `queued` or `sent` (best effort for `sent`: a job already
  handed to a check-in but not acknowledged may still run). After `acked` use `maintenance_cancel` for a running
  maintenance.
- `result_summary` is a bounded digest (32 KiB max): `status`, `exit_code`, `error_code`, `message`, `sessions`,
  `preflight[]`, `engine_log_tail[]`, `events_received`, and for maintenance `maintenance_phases|tasks|log`.

Devices that cannot meaningfully run an action are **skipped and reported** in the response, never queued:

| Skip `code` | When |
|---|---|
| `engine_not_installed` | the action needs the engine and the device reported it as not installed |
| `already_current` | `engine_install` and the device already runs that version (unless `force: true`) |
| `downgrade_not_allowed` | `engine_install` and the device runs a newer engine than the release (plain `x.y.z` versions only), unless `allow_downgrade: true`. The agent would refuse it with `state_conflict` |
| `target_online` | `wake_on_lan` and the target checked in within the offline threshold |

### 4.2 `protection_maintenance` payload

Built at dispatch time (so artifact links are always fresh):

```json
{
  "maintenance_id": "uuid", "duration_minutes": 118, "lock_users": false, "require_no_users": false,
  "restart_delay_seconds": 120,
  "notify": { "title": "Scheduled maintenance", "message": "This computer will restart for maintenance." },
  "on_failure": "refreeze",
  "tasks": [
    { "job_type": "install_msi", "payload": { "package_id": "...", "package_version_id": "...", "msi_args": "/qn /norestart",
      "download_url": "https://.../packages/files/<id>/download?...", "sha256": "...", "file_name": "app.msi" }, "continue_on_error": false },
    { "job_type": "run_command", "payload": { "script": "...", "script_sha256": "...", "run_as": "system", "timeout_seconds": 300 }, "continue_on_error": false },
    { "job_type": "reconcile_software_inventory", "payload": { "reason": "protection_maintenance" }, "continue_on_error": true }
  ],
  "command_id": "uuid"
}
```

Task intents (stored on schedules and ad-hoc commands; max 50) and what they become:

| Intent | Fields | Becomes |
|---|---|---|
| `package` | `package_version_id` (uuid, must exist), `action: "install"` (only install is supported), `continue_on_error` | the same payload the existing "deploy package version" action builds: `install_package` (winget), `install_msi`, `install_exe`, `install_archive`, or config-file push (`install_exe`). Download links are relative-signed, valid at least 24 h and for the whole window |
| `script` | `script` (max 20000 chars), `run_as` (`default`/`elevated`/`system`, default `system`), `timeout_seconds` (30-3600, default 300), `continue_on_error` | `run_command` with `script_sha256`. The script's SHA-256 must be on the existing allow-list (`scripts.allowed_sha256`) or `scripts.auto_allow_run_command_hashes` must be on; otherwise `422 validation_failed` (`tasks.N.script`) |
| `inventory` | `continue_on_error` | `reconcile_software_inventory` with `{"reason": "protection_maintenance"}` |

The `duration_minutes` of a *scheduled* run is the time left in its window minus 2 minutes of delivery margin
(section 8). The base URL of artifact links is, in order: `public_base_url` of the request, the setting
`protection.artifact_base_url`, `APP_URL`. A localhost/loopback base is refused.

### 4.3 Wake-on-LAN

The server only uses inventory the agent really reports (`tags.inventory.network.adapters[]` with `mac` and
`ips`, `tags.inventory.windows_telemetry...`, gateways). For each offline target it picks the MAC (preferring a
wired physical adapter) and an **online relay device in the same IPv4 /24 or behind the same default gateway**
(the agent does not report prefix lengths, hence the /24 assumption), then creates one `wake_on_lan` job per
relay containing all its targets. The job's `command_id` is the job id; every target carries its own
`command_id`. The relay's result `targets[]` (`{device_id, status: sent|ok|success|failed, error_code}`) is
mapped back to the individual commands. When no MAC, no IPv4 address or no relay exists the command is created
as `failed` with `error_code` `target_mac_unknown`, `target_network_unknown` or `no_relay_available` - the server
never pretends a wake-up can happen.

---

### 4.4 DMS Native Protection install jobs (experimental)

Installation of DMS Native Protection (`vhdx`) on a real PC, driven from the dashboard (design: `native-protection/NATIVE_INSTALL_DESIGN.md`).
Experimental, not production-ready: test on a spare lab PC with a full disk backup first. All four actions are **human only**
(never offered to or proposed by AI; `native_*`, `boot_once` and `vhdx` keys are reserved in `ProtectionAiActions`, the job types are reserved by
`ProtectionJobGuard`) and require the engine (devices that report it as not installed are skipped with `engine_not_installed`).

**`native_preflight`** (P: `protection.operate`, no approval) -> `protection_native_preflight`, payload `{command_id}`. Result:

```json
{ "checks": [ { "id": "bitlocker", "status": "pass|warn|fail", "detail": "BitLocker is off on C:." } ],
  "can_convert": true, "estimate": { "temp_mb": 22000, "minutes": 35 } }
```

Stored (bounded: 40 checks, `detail` 400 characters, unknown statuses dropped) in `result_summary.native = {checks, can_convert, estimate}`. A device
that answers `can_convert: true` next to a `fail` check is not believed. Check ids the page has labels for: `edition`, `uefi`, `secure_boot`, `tpm`,
`bitlocker`, `ntfs`, `host_volume`, `free_space`, `existing_layout`, `native_boot`, `pending_reboot`, `disk_health`, `dynamic_disk`, `domain`,
`fast_startup`; any other id is shown humanised.

**`native_install`** (P: `protection.manage`, **always confirmed with the requester's own password** (`confirm_password`), `critical` approval risk) -> `protection_native_install`.
Params (validated, strict types):

| Param | Rule |
|---|---|
| `mode` | required, `convert` or `image` |
| `image` | required for `image` (`422 params.image`), refused for `convert`: `{url, sha256, index}`; `url` http(s) up to 1000 characters and not localhost, `sha256` 64 hex (stored lower case), `index` 1..99 (default 1) |
| `fixed_vhdx` | bool, default `false` |
| `restart` | `{when: none|now|if_no_users, delay_seconds 0..3600, message}`, default no restart |

Payload: `{mode, fixed_vhdx, restart, image?{url, sha256, index}, command_id}`. The job is long running. It reports progress as engine events
`native_install_progress` with `details {phase, percent 0..100, message?}` (through the check-in `protection.events` or the job result `events`, section 3.4),
and/or as running job results carrying `{phase, percent, message?}`. Phases of the convert path: `preflight`, `snapshot`, `capture`, `create-vhdx`, `apply`,
`bcd-ready`, `provision`, `service-os`, `cleanup`, `done` (any `[a-z0-9_.-]{1,48}` is accepted and shown humanised). Result on success `{restart_scheduled: bool}` (kept in
`result_summary.native.restart_scheduled`). A refusal by the device is `state_conflict` (`details.reason`), never retried automatically.

Refusals by the server (the device is **skipped**, no command, no approval; `skipped[].code`):

| Code | When |
|---|---|
| `preflight_missing` | no finished `native_preflight` command exists for the device |
| `preflight_failed` | the latest pre-flight failed to run, returned no checks, reported `can_convert: false` or has a `fail` check (`reason` names the failed checks) |
| `preflight_stale` | the latest pre-flight finished more than 24 hours ago |
| `native_layout_present` | the device reports a vhdx layout: `active_provider` `vhdx`, a `boot` object of provider `vhdx`, or `providers[vhdx].details.native_boot = true` (a provider list entry alone is not a layout) |
| `native_install_in_progress` | another `native_install` (different params) is waiting for approval, queued or running on the device; an identical open request is returned as a duplicate |
| `engine_not_installed` | the engine is reported as not installed |

The same rules are checked again when the job is built (after the approval): a device that became ineligible meanwhile gets a `failed` command with the code
(`409`-style `preflight_*` / `native_layout_present`) and no job.

Delivery: besides `stagger_seconds`, `POST /commands` accepts `wave_size` (1..500) and `wave_gap_minutes` (1..1440), given together: the n-th device (in resolution order) becomes
deliverable `floor(n / wave_size) * wave_gap_minutes` minutes after the approval, and its delivery window starts then. Waves are timed, not confirmed: the server does not wait for the
previous wave to finish, so choose a gap longer than the expected time per PC.

**`native_uninstall`** (P: `protection.manage`, **always confirmed with the requester's own password** (`confirm_password`), `reason` required) -> `protection_native_uninstall`, payload `{reason, command_id}`. Skipped with
`native_layout_missing` when the device reports no vhdx layout. The agent requests the service-OS undo and restarts; the device then checks in from the original Windows as unprotected.

**`native_boot_once`** (P: `protection.operate`, no approval) -> `protection_native_boot_once`, params `{target: "service-os", restart?}` (`target` is the only value, else `422 params.target`).
Payload `{target: "service-os", command_id}` plus `restart` only when the operator asked for one (additive to the design; without it the recovery boot happens at the next
restart). Skipped with `native_layout_missing` without a layout.

**Install facts and progress** are derived from stored commands and events (no extra table): `GET /devices/{deviceId}` `native` (section 5.2) and, for the dashboard,
`GET /admin/protection/devices/{deviceId}/native` (same object, `protection.view`, polled every 5 seconds while an install or a check is active). `install` is
`{command_id, batch_id, approval_id, status, state(awaiting_approval|queued|running|succeeded|failed|expired|cancelled|rejected), mode, phase, phase_label, percent, progress_message, progress_at, restart_scheduled, error_code, message, created_at, finished_at}`;
progress is the newest `native_install_progress` event since the install command was created, else the progress of the last running result; a succeeded install reports `phase: done`, `percent: 100`.

## 5. Endpoint reference

All paths are relative to `/api/v1/protection`. `P:` = permission. Unless stated, errors are those of section
1.3 (`401`, `403`, `404`, `422`). Unknown filter values that are validated answer `422 validation_failed`.

### 5.1 Overview and reports

#### `GET /overview` - P: `protection.view`
Fleet metrics for the Protection Overview page.

```json
{
  "metrics": { "total_enrolled": 120, "protection_capable": 112, "protected": 98, "unprotected": 3, "maintenance": 2,
    "offline": 9, "unsupported": 5, "pending_restart": 1, "error": 2, "unknown": 0, "overlay_warnings": 4,
    "engine_installed": 110, "reported": 115, "native_devices": 4, "native_failed_devices": 1,
    "by_status": { "protected": 98, "unprotected": 3, "maintenance": 2, "pending_restart": 1, "offline": 9, "unsupported": 5, "error": 2, "unknown": 0 } },
  "engine_versions": { "versions": [ { "version": "0.2.0", "count": 90 } ], "not_installed": 2, "never_reported": 5,
    "active_release": { "id": "uuid", "version": "0.2.0", "channel": "stable" }, "outdated": 20 },
  "native_driver": { "native_devices": 4, "native_protected": 3, "uwf_devices": 106, "uwf_protected": 95, "failed_devices": 1,
    "test_signing_off_devices": 0, "overlay_problem_devices": 0, "driver_versions": [ { "version": "0.2.0-phase5", "count": 4 } ] },
  "upcoming_schedules": [ { "id": "uuid", "name": "Friday evening refresh", "target": { "type": "group", "id": "uuid", "name": "Lab 1" },
    "next_run_at": "2026-11-27T17:00:00Z", "timezone": "Europe/Nicosia", "local_start_time": "19:00", "duration_minutes": 180, "task_count": 2 } ],
  "recent_events": [ { "id": "uuid", "device_id": "uuid", "hostname": "LAB-PC-001", "type": "mode_changed", "severity": "info",
    "source": "engine", "message": null, "details": { }, "occurred_at": "2026-11-27T09:58:00Z", "received_at": "2026-11-27T09:05:25Z" } ],
  "generated_at": "2026-11-27T09:05:25Z"
}
```
Every enrolled device is counted in exactly one status (offline computed at query time). `native_driver` splits the
devices by active provider (`native_protected` and `uwf_protected` use the effective display status, so an offline device
never counts), lists the driver versions devices report (newest first) and counts the devices with a volume in
`protection_failed` (`failed_devices`), with test signing off while the driver is required (`test_signing_off_devices`) and with a
critical or exhausted overlay on the native provider (`overlay_problem_devices`).

#### `GET /reports/summary` - P: `protection.view`
Query: `from`, `to` (dates; default last 30 days, inclusive). Response keys: `range{from,to}`,
`status_distribution` (counts per display status), `maintenance_outcomes{by_status,total,success_rate_percent}`,
`command_outcomes{by_action{action:{status:count}},total,success_rate_percent,top_errors[{error_code,count}]}`,
`event_trend[{date,info,warning,critical}]`, `top_overlay_usage[{device_id,hostname,used_mb,max_mb,used_percent,status}]` (top 10),
`devices_needing_attention{error,pending_restart,overlay_critical_or_exhausted,not_reporting_24h,critical_events_24h}`, `native_driver` (the same object as in `GET /overview`).

### 5.2 Devices, groups, volumes, persistent storage

#### `GET /devices` - P: `protection.view`
Query: `status` (one display status or a comma list: `protected, unprotected, maintenance, pending_restart, offline,
unsupported, error, unknown`), `group_id`, `search` (case-insensitive substring of hostname, serial number or OS
name - `%`, `_` and `!` match literally - or an exact device id; every `search` parameter of this API works
this way), `provider`
(`uwf|native|none`), `engine_version`, `engine_installed`, `capable`, `restart_required`, `has_recovery_key`,
`overlay_status` (`normal|warning|critical|exhausted|unknown`), `requested_mode`, `sort` (`hostname` default,
`display_status`, `last_seen_at`, `reported_at`, `engine_version`, `overlay_used_percent`, `os_name`,
`agent_version`), `direction` (`asc` default | `desc`), `page`, `per_page`.

Row (`data[]`):
```json
{ "device_id": "uuid", "hostname": "LAB-PC-001", "os_name": "Windows 11 Enterprise", "os_version": "10.0.26100", "agent_version": "2.0.0",
  "last_seen_at": "2026-11-27T09:05:25Z", "display_status": "protected", "display_label": "Protected",
  "last_reported_display_status": "protected", "effective_state": "protected", "requested_mode": "frozen",
  "restart_required": false, "thaw_restarts_remaining": null,
  "engine": { "installed": true, "reachable": true, "version": "0.1.0" }, "active_provider": "uwf", "protection_capable": true,
  "overlay": { "status": "normal", "used_mb": 312.5, "max_mb": 4096, "used_percent": 7.6 }, "maintenance_phase": null,
  "recovery_key_available": true, "reported_at": "2026-11-27T09:05:25Z", "collected_at": "2026-11-27T10:00:00Z" }
```
`display_status` is the effective status (offline applied); `last_reported_display_status` is what the last report
said. `meta.status_counts` holds the count per display status for the same filters **except** `status` (drives the
status tabs).

#### `GET /devices/{deviceId}` - P: `protection.view`
`404 not_found` for an unknown device. Response:
`device{id,hostname,os_name,os_version,agent_version,serial_number,status,last_seen_at,online}`,
`protection{reported,display_status,display_label,last_reported_display_status,effective_state,requested_mode,restart_required,pending,thaw_restarts_remaining,source,schema,engine{installed,reachable,version,api_version,install_id,operating_mode},active_provider,providers[],protection_capable,maintenance,volumes[],overlay,exclusions,persistent_spaces[],compatibility,errors[],state_revision,collected_at,reported_at,last_report_channel,desired_config,recovery_key{available,key_id,received_at}}`,
`groups[{id,name}]`, `events[]` (latest 25), `commands[]` (latest 15), `maintenance_executions[]` (latest 10).
`native` (DMS Native Protection install facts, section 4.4): `{layout_present, engine_installed, preflight{state,checking,command_id,checked_at,checks[],can_convert,estimate,counts,message,error_code}, install|null, uninstall|null, boot_once|null, can_install, install_block{code,message}|null, active}`.
A device that never reported has `protection: {reported:false, display_status, display_label}`. Recovery key
material is never part of the response (only `recovery_key.available/key_id/received_at`).
`desired_config` is `{policy_version_id, config_sha256, status, applied_at, job_id, job_run_id}` once a
`workstation_protection` policy was applied.

#### `GET /groups` - P: `protection.view`
Query: `search`. Not paginated: `{"data": [ { "group_id", "name", "description", "device_count", "by_status": {display status: count}, "protected_percent" } ]}`
plus a final bucket `{"group_id": null, "name": "Ungrouped devices", ...}` (omitted when `search` is given).

#### `GET /groups/{groupId}/devices` - P: `protection.view`
Same filters, sorting and rows as `GET /devices` (without `meta.status_counts`). `404 not_found` for an unknown group.

#### `GET /volumes` - P: `protection.view`
Volumes flattened across devices that reported any. Query: `volume` (`C:`), `protected_current`, `protected_next`,
`overlay_status`, `driver_state` (`pass_through|protected|protection_failed|not_attached`), `search` (hostname), `status` (display status or comma list; unknown values ignored),
`group_id`, `page`, `per_page` (default 50). Row: `{device_id, hostname, display_status, volume, protected_current,
protected_next, filesystem, size_bytes, free_bytes, free_percent, convergence_pending, overlay_status, provider, instance_id, driver_state,
overlay_used_mb, overlay_max_mb, overlay_used_percent, writes_redirected, writes_failed, reads_served, last_error, reported_at}`
(`convergence_pending` = current and next session differ; the driver keys are `null` for a volume without driver data, and
`overlay_status` is the volume's own status when the driver reported one, else the device's).

#### `GET /volumes/totals` - P: `protection.view`
`{"volumes": 130, "protected_current": 120, "unprotected_current": 10, "convergence_pending": 3, "devices": 118}`.

#### `GET /persistent-spaces` - P: `protection.view`
Query: `status` (`attached|detached|missing|error`), `search` (label or hostname), `group_id`, `page`, `per_page`
(default 50). Row: `{device_id, hostname, display_status, id, label, drive_letter, size_mb, hidden, status, reported_at}`.

### 5.3 Events

#### `GET /events` - P: `protection.view`
Query: `device_id`, `group_id`, `type` (comma list), `severity` (comma list of `info|warning|critical`, unknown -> 422),
`source` (`engine|server`), `from`, `to` (inclusive, on `occurred_at`), `search` (type or message), `order`
(`desc` default | `asc`), `page`, `per_page` (default 50). Row:
`{id, device_id, hostname, type, severity, source, message, details, occurred_at, received_at}`.
`occurred_at` is the engine's clock for engine events; `received_at` the server's.

#### `GET /events/types` - P: `protection.view`
`{"types": ["command_finished", "first_report", "mode_changed", ...], "severities": ["info","warning","critical"]}`.

#### `GET /events/trend` - P: `protection.view`
Query: `days` (1-365, default 14). `{"data": [ {"date": "2026-11-27", "info": 4, "warning": 1, "critical": 0} ]}`, one entry per day.

### 5.4 Protection policies

Protection policies are ordinary policies of the existing policy system whose version carries a
`workstation_protection` rule (contract section 3). Create, version, assign and publish them with the existing
policy endpoints/pages; the module validates the rule strictly in every place a rule can be saved
(`POST /api/v1/admin/policies/{id}/versions` answers `422 validation_failed` with `errors` keyed
`rules.<i>.config.<path>`; the web policy forms reject it with the same messages).

#### `GET /policies` - P: `protection.view`
Query: `search` (policy name). Not paginated:
```json
{ "data": [ { "id": "uuid", "name": "Lab baseline", "slug": "lab-baseline", "category": "...", "status": "active",
  "versions": [ { "id": "uuid", "version_number": 3, "status": "published", "published_at": "...", "enforce": true,
    "config": { }, "summary": { "provider": "auto", "protected_volumes": ["C:"], "overlay_type": "disk", "overlay_max_mb": 4096,
    "file_exclusions": 0, "registry_exclusions": 0, "exclusion_presets": ["dms_agent_state"], "persistent_spaces": 0,
    "initial_mode": "frozen", "disable_fast_startup": true },
    "assignments": [ { "id": "uuid", "target_type": "group", "target_id": "uuid", "target_name": "Lab 1" } ],
    "assigned_device_count": 24, "applied_device_count": 22 } ] } ] }
```

#### `POST /policies/validate` - P: `protection.manage`
Body `{"config": { ...workstation_protection config... }}`. Validates without saving. `200` valid / `422` invalid
(both with this body, not the generic error envelope):
```json
{ "valid": false, "errors": [ { "path": "file_exclusions.0", "code": "exclusion_denied", "message": "Exclusions inside C:\\WINDOWS are not allowed ..." } ], "config": null }
```
On success `config` is the normalised copy (trimmed strings, upper-case drive letters, de-duplicated exclusions).

Config rules (strict types, no coercion; unknown keys are errors): `provider` `auto|uwf|native|vhdx` (`recovery` is refused with `provider_not_available`); `volumes[]`
non-empty `{volume: "C:", protect: bool}` without duplicates; `overlay {type: ram|disk, max_size_mb 128-1048576,
warning_threshold_mb, critical_threshold_mb}` (thresholds 64-1048576, `warning < critical`, neither above
`max_size_mb`); `file_exclusions[]`, `registry_exclusions[]` (max 500 each, de-duplicated; code
`exclusion_denied` for the deny-list: non-absolute or UNC paths, wildcards, `.` and `..` segments (a segment made only of dots
or spaces is refused too), a colon after the drive letter (an alternate data stream), a segment that looks like an 8.3
short name such as `PROGRA~1` (only the device can resolve it, so the server refuses it: use the long name), volume
roots, everything inside `\Windows`, `\Boot`, `\EFI`, `\Recovery`, `\System Volume Information` and the DMS security/binary
folders, the broad roots `\Program Files`, `\Program Files (x86)`, `\ProgramData`, `\Users` and every
`\Users\<name>` profile root, boot-critical files (`bootmgr`, `BOOTNXT`, and - wherever they sit - `pagefile.sys`,
`hiberfil.sys`, `swapfile.sys`, `BOOTSTAT.DAT`, `NTUSER.DAT`, `UsrClass.dat`); registry keys outside HKLM/HKCU/HKU or shallower
than two levels, all of `HKLM\SYSTEM`, `SAM`, `SECURITY` and `BCD00000000`, and autorun/logon/hijack keys
(`Run`, `RunOnce`, `RunServices`, `Winlogon`, `Image File Execution Options`, `Session Manager`));
`exclusion_presets[]` from `dms_agent_state`, `domain_trust`, `defender_definitions`; `persistent_spaces[]`
(max 64: `{id?, label (1-64 chars), drive_letter? (not C:, unique), size_mb?, hidden?}`); `disable_fast_startup`
bool; `initial_mode` `frozen|thawed|thawed_locked|audit_only`. With `provider: "native"` (Phase 5 kernel driver) the following rules apply on top, with
these error codes: `volumes_required` (an explicit `volumes` list is needed; the driver never guesses C:),
`system_volume_not_supported` (`C:` with `protect: true`; listing `C:` with `protect: false` is accepted), `too_many` (more than 16
volumes), `overlay_type_not_supported` (`overlay.type` other than `ram`), `out_of_range` (`overlay.max_size_mb` divided evenly
across the protected volumes must give 16 to 16384 MiB each; the driver also caps the budget at a quarter of the RAM, which only
the device can check), and `not_supported_by_provider` (any non-empty `file_exclusions`, `registry_exclusions`,
`exclusion_presets` or `persistent_spaces`; empty lists are accepted). Drive letters must match `^[A-Za-z]:$`. With `provider: "vhdx"` (DMS Native Protection, experimental, draft contract v0): `volumes` may list `C:` only (`not_supported_by_provider` for another
letter, `too_many` for more than one); `baseline {keep_versions: 1-5}` (`out_of_range`); `host_space {warning_free_mb, critical_free_mb, reserve_mb}` (thresholds integers 1024-4194304; `reserve_mb` 0 = off or 256-1048576, default 4096 in the engine,
critical below warning, else `invalid_order`); `persistent_folders[]` (max 16, `{path, label?}`; `unsafe_path` unless the path is absolute on `C:`, below
`C:\Users\<user>\<folder>` or `C:\ProgramData\<folder>`, without `.`/`..`/empty segments, wildcards, stream names or trailing dots or spaces, and outside Windows,
Program Files, `C:\ProgramData\DMS` and `Microsoft`, `C:\DMSNative` and other system folders; `/` is accepted and normalised to `\`; labels are 1-32 of
`[A-Za-z0-9_-]` and unique; paths are unique ignoring case; `duplicate`, `too_many`, `invalid_value`); non-empty `overlay`, `file_exclusions`,
`registry_exclusions`, `exclusion_presets` or `persistent_spaces` are refused with `not_supported_by_provider` and a message saying what to use instead.
`baseline`, `host_space` and `persistent_folders` with any other provider are `not_supported_by_provider`. `auto` and `uwf`
configurations are validated exactly as before. The rule only configures; it never forces a
mode change on an initialised engine. The server-side deny-list is a defence-in-depth mirror of the engine's
`exclusion_denied` rules (contract section 3 incl. amendment C-3: the hive files under `\Windows\System32\config`
are covered by the `\Windows` tree rule); the engine still performs its own check. Like Windows and the engine, the
server removes trailing dots and spaces from each path segment before it compares (`C:\Windows.` is `C:\Windows`),
and duplicate detection does the same. The server cannot resolve short names or check junctions: the engine does.
The same rule can be pushed again to a protected device: an overlay `type` or `max_size_mb` that equals what the
device has configured for its next session is accepted, and a different one is refused by the engine with
`state_conflict` before anything is changed (`LOCAL_ENGINE_API.md` section 5.4).

### 5.5 Commands and approvals

#### `POST /commands` - P: depends on `action` (section 2)
Creates one command per target device (bulk). Body:

| Field | Type | Notes |
|---|---|---|
| `action` | string, required | `set_mode`, `configure`, `status`, `diagnostics`, `maintenance`, `maintenance_cancel`, `engine_install`, `engine_uninstall`, `set_local_password`, `power`, `notify`, `wake_on_lan` |
| `params` | object | per action, below |
| `targets` | object, required | `device_ids[]` (max 5000), `group_ids[]` (max 200), `all` (bool); at least one; the union of devices is resolved, max 5000 devices (`too_many_targets`) |
| `reason` | string <= 500 | required (>= 3 chars) for `maintenance` and `engine_uninstall` |
| `idempotency_key` | string | or the `Idempotency-Key` header |
| `expires_in_minutes` | int 1-10080 | default `protection.commands.default_expiry_minutes` |
| `stagger_seconds` | int 0-3600 | delays the i-th device's delivery by `i * stagger_seconds` |
| `wave_size`, `wave_gap_minutes` | int 1-500, int 1-1440 (together) | staged delivery: wave `floor(i / wave_size)` becomes deliverable `wave * wave_gap_minutes` minutes later (section 4.4; meant for `native_install`) |
| `public_base_url` | url | base for artifact links (`engine_install`, `maintenance`) |

`params` per action (validation errors are keyed `params.<field>`):

| Action | `params` |
|---|---|
| `set_mode` | `mode` (`frozen`, `thawed`, `thawed_locked`, `thawed_restarts`, `audit_only`); `restarts` 1-50 (required iff `thawed_restarts`, forbidden otherwise); `restart {when: none\|now\|if_no_users, delay_seconds 0-3600, message <= 500}` (default `none`). "Freeze on next restart" = `frozen` + `restart.when: none`; "freeze now" = `frozen` + `now` |
| `configure` | a `workstation_protection` config (section 5.4) plus optional `restart` |
| `status` | none |
| `diagnostics` | `include_events` (default true), `max_events` 1-1000 (default 200) |
| `maintenance` | `duration_minutes` 15-1440 (required), `lock_users` (default false; the current engine build refuses `true` with `invalid_request`), `require_no_users` (default false), `restart_delay_seconds` 0-3600 (default 120), `on_failure` (`refreeze`), `notify {title <= 120, message <= 500}`, `tasks[]` (required, section 4.2) |
| `maintenance_cancel` | `maintenance_id` (uuid) |
| `engine_install` | `release_id` (uuid), `force` (bool), `allow_downgrade` (bool, default false: devices on a newer engine are skipped with `downgrade_not_allowed`) |
| `engine_uninstall` | none (needs `reason`) |
| `set_local_password` | none - the stored console password hash is sent (`422 local_password_not_configured` if none is stored) |
| `power` | `action` (`restart`, `shutdown`, `logoff` or `lock`), `delay_seconds` 0-3600, `message` <= 500, `only_if_no_users`, `force` |
| `notify` | `title` (required, <= 120), `message` (required, <= 1000), `timeout_seconds` 0-3600 |
| `wake_on_lan` | `port` 1-65535 (default 9), `broadcast` (IPv4, optional) |

Responses:

| Status | When |
|---|---|
| `201` | at least one command was created and queued |
| `202` | created but waiting for approval (`status: "pending_approval"`, `approval` present) |
| `200` | nothing new: replay/duplicates only, or every device skipped (`status: "unchanged"`) |

```json
{
  "batch_id": "uuid-or-null",
  "status": "queued",
  "summary": { "requested": 24, "created": 22, "duplicates": 0, "skipped": 2 },
  "approval": null,
  "commands": [ { "id": "uuid", "batch_id": "uuid", "device_id": "uuid", "hostname": "LAB-PC-001", "relay_device_id": null,
    "action": "set_mode", "job_type": "protection_set_mode",
    "params": { "mode": "thawed_restarts", "restarts": 2, "restart": { "when": "if_no_users", "delay_seconds": 120, "message": "..." } },
    "reason": "Install teaching software", "origin": "human", "requested_by": 1, "idempotency_key": null,
    "status": "queued", "expires_at": "2026-11-27T10:05:25Z", "approval": null, "job_id": "uuid", "job_run_id": "uuid",
    "dispatched_at": null, "acked_at": null, "finished_at": null, "result_status": null, "error_code": null, "result_summary": null,
    "created_at": "...", "updated_at": "...", "duplicate": false } ],
  "skipped": [ { "device_id": "uuid", "hostname": "LAB-PC-009", "code": "engine_not_installed", "reason": "The protection engine is not installed on this device." } ]
}
```
`batch_id` identifies the batch that holds the commands this request created. For a request that created nothing
it is the batch the returned (existing) commands already belong to, or `null` when they belong to several
batches or none exist (everything skipped), so a returned id can always be fetched with `GET /command-batches/{id}`.
Errors: `403 forbidden` (missing action permission), `404 release_not_found`, `409 idempotency_key_reused`,
`409 release_retired`, `422` (`validation_failed`, target errors, `local_password_not_configured`,
`public_base_url_unreachable`, `task_*`).

Behaviours: a newer queued/sent `set_mode` or `configure` for the same device **supersedes** older queued ones
(`cancelled`, `error_code: superseded`) so an offline device never replays "freeze" then "thaw"; identical open
requests are returned as duplicates; each command is audited.

A command that waits for approval (`pending_approval`, for example an AI-originated one) supersedes nothing while it
waits. It supersedes older queued commands only when it is approved and dispatched, so a proposal that is later
rejected never cancels an operator's queued command. *(Fixed at integration, with regression tests.)*

**AI-originated commands.** The DMS remediation and autonomy modules can propose exactly three protection actions:
`protection_refresh_status`, `protection_collect_diagnostics` and `protection_refreeze` (`set_mode` frozen,
restart `none`). They are submitted through this service with `origin: "ai"`.
- Read-only actions are recommend-only.
- `protection_refreeze` needs an approved remediation plan, and then a second approval of the command itself by a
  user who holds `protection.operate`.
- Thaw, power, Wake-on-LAN, maintenance, configuration, engine install or uninstall, local passwords and recovery
  are never available to AI.
- `App\Domain\Remediation\ProtectionJobGuard` refuses protection job types and UWF, engine, disk and driver tooling
  on every generic remediation, rollback and autonomy path (`403 protection_job_type_reserved`).

#### `GET /commands` - P: `protection.view`
Query: `device_id`, `batch_id`, `action` (comma list), `status` (comma list), `origin` (`human|ai|system`),
`requested_by` (user id), `from`, `to` (on `created_at`), `search` (hostname, command id or batch id). Newest first.
Row = the command object above (without `duplicate`).

#### `GET /commands/catalog` - P: `protection.view`
What the UI may offer: `actions[{action, job_type, permission, allowed, requires_engine, requires_approval, reason_required}]`,
`limits{max_targets:5000, restarts{1,50}, delay_seconds{0,3600}, expires_in_minutes{1,10080}}`, `modes[]`,
`restart_when[]`, `power_actions[]`, `statuses[]`, `display_statuses[]`.

#### `GET /commands/{commandId}` - P: `protection.view`
The command object, with `approval` expanded (`{id,status,risk_level,required_permission,reason,requested_by,decided_by,decided_at,decision_note,expires_at}`).

#### `GET /command-batches/{batchId}` - P: `protection.view`
`{batch_id, action, total, by_status{status: count}, approval, commands[]}`; `404` for an unknown batch.

#### `POST /commands/{commandId}/cancel` - P: the permission of the command's action
Body `{"reason": "..."}` (optional, <= 500). `200 {"command": {...}}`. `409 command_not_cancellable` once the
device acknowledged the job or the command finished.

#### `POST /approvals/{approvalId}/approve` and `/reject` - P: the approval's `required_permission`
Body `{"note": "..."}` (optional, <= 500). Applies to approvals of type `protection_batch` (engine uninstall, AI
requests) and `protection_recovery` (emergency recovery); anything else is `404`. The generic
`/api/v1/admin/approvals/*` endpoints refuse these approvals (`409`) because they would only flip the status.

- batch approval -> `200 {"approval": {...}, "released": 3, "commands": [...]}` (jobs are created now, with the
  expiry window starting at approval time); reject -> `200 {"approval": {...}, "rejected": 3}`.
- recovery approval -> `200 {"approval": {...}, "operation": {...}}` (the requester then repeats
  `POST /recovery/response` to receive the code).

Errors: `403 forbidden` (missing permission), `403 self_approval_not_allowed` (only while `require_distinct_approver` is on), `409 approval_already_decided`,
`409 approval_expired`. Approvals expire after 24 h.

### 5.6 Maintenance schedules, executions, blackouts

#### Schedule object
```json
{ "id": "uuid", "name": "Friday evening refresh", "description": "...",
  "target": { "type": "group", "id": "uuid", "name": "Lab 1" },
  "recurrence": { "type": "weekly", "interval": 1, "weekdays": [5], "day_of_month": null, "start_date": "2026-11-27", "end_date": null },
  "local_start_time": "19:00", "timezone": "Europe/Nicosia", "duration_minutes": 180,
  "tasks": [ { "type": "inventory", "continue_on_error": true } ],
  "require_no_users": true, "lock_users": false, "on_failure": "refreeze", "restart_delay_seconds": 120,
  "notify": { "title": "Scheduled maintenance", "message": "This computer will restart for maintenance." },
  "max_concurrency": 10, "enabled": true,
  "next_run_at": "2026-11-27T17:00:00Z", "last_run_at": null, "last_run_status": null,
  "created_by": 1, "created_at": "...", "updated_at": "..." }
```

#### `GET /schedules` - P: `protection.view`
Query: `enabled`, `target_type` (`device|group|all`), `search` (name). Ordered by `next_run_at` (none last), then name.

#### `POST /schedules` - P: `protection.manage` -> `201` schedule object
Body (all validated; errors keyed by field):

| Field | Rules |
|---|---|
| `name` | required, <= 160 |
| `description` | optional, <= 2000 |
| `target_type`, `target_id` | `device` / `group` / `all`; `target_id` (uuid, must exist) required unless `all` |
| `recurrence_type` | `once`, `daily`, `weekly`, `monthly` |
| `recurrence_interval` | integer; `once` 1, `daily` 1-365, `weekly` 1-52, `monthly` 1-12 (default 1) |
| `weekdays` | weekly only: ISO weekdays, 1 = Monday ... 7 = Sunday, at least one |
| `day_of_month` | monthly only: 1-31 (months with fewer days run on their last day) |
| `start_date` | `YYYY-MM-DD`, local date in `timezone` |
| `end_date` | optional `YYYY-MM-DD`, >= `start_date`, inclusive; ignored for `once` |
| `local_start_time` | `HH:MM` wall clock in `timezone` |
| `timezone` | IANA zone, e.g. `Europe/Nicosia` |
| `duration_minutes` | 15-1440 (absolute minutes) |
| `tasks` | 1-50 task intents (section 4.2); packages must exist, scripts must be approved |
| `require_no_users`, `lock_users` | booleans (both default false; the current engine build refuses `lock_users: true` with `invalid_request`) |
| `on_failure` | only `refreeze` (a failed maintenance always returns the device to its protected mode) |
| `restart_delay_seconds` | 0-3600 (default 120) |
| `notify` | `{title <= 120, message <= 500}` or omitted |
| `max_concurrency` | 1-500 (default 10): devices of one run that may be in flight at once |
| `enabled` | boolean (default true) |

An enabled schedule that can never run again (a one-time schedule in the past, `end_date` already passed) is
rejected (`start_date` / `end_date` error). `next_run_at` is computed by the server.

#### `POST /schedules/preview` - P: `protection.manage`
Same body (tasks and target are not needed) plus `count` (1-25, default 5). `{"data": [{"starts_at", "ends_at", "local_start": "2026-11-27 19:00 EET"}]}`.

#### `GET /schedules/{scheduleId}` - P: `protection.view`
Schedule object plus `execution_summary{status: count}`.

#### `PUT|PATCH /schedules/{scheduleId}` - P: `protection.manage`
Any subset of the create fields (the stored values are merged; `PUT` behaves like `PATCH`). Re-validated as a
whole; `next_run_at` is recomputed from now (a disabled schedule has none). `200` schedule object.

#### `DELETE /schedules/{scheduleId}` - P: `protection.manage`
`{"deleted": true}`. Executions keep their history; ones still `scheduled` become `skipped` (`outcome: schedule_deleted`).

#### `GET /schedules/{scheduleId}/executions` and `GET /maintenance-executions` - P: `protection.view`
Query: `device_id`, `status` (comma list), `from`, `to` (on `window_start`). Newest window first. Row:
```json
{ "id": "uuid", "schedule_id": "uuid", "schedule_name": "Friday evening refresh", "device_id": "uuid", "hostname": "LAB-PC-001",
  "maintenance_id": "uuid", "protection_command_id": "uuid", "window_start": "...", "window_end": "...",
  "phase": "executing", "status": "running", "outcome": null, "started_at": "...", "finished_at": null, "details": { } }
```
`status`: `scheduled`, `dispatched`, `running`, `completed`, `failed`, `cancelled`, `timed_out`, `skipped`.
`outcome` explains skipped/failed runs (section 8.3). `details` holds the per-phase/task log reported by the agent.

#### Blackout periods
Object: `{id, name, starts_at, ends_at, target{type,id,name}, reason, enabled, created_by, created_at}`.

- `GET /blackouts` (P: `protection.view`): query `active` (true = enabled and covering now), `from`, `to`; ordered by `starts_at`.
- `POST /blackouts` (P: `protection.manage`) -> `201`: `name` (required, <= 160), `starts_at`, `ends_at` (ISO-8601, `ends_at > starts_at`, span <= 366 days),
  `target_type` (`all` default, `device`, `group`), `target_id` (uuid for device/group), `reason` (<= 500), `enabled` (default true).
- `PUT|PATCH /blackouts/{id}` (P: `protection.manage`): any subset; `DELETE /blackouts/{id}`: `{"deleted": true}`.

### 5.7 Engine releases

Release object: `{id, version, channel, platform, file_name, size_bytes, sha256, driver, notes, status, uploaded_by, activated_at, created_at}`;
`status` is `draft` -> `active` -> `retired`. `driver` is `null`, or the kernel driver bundled in the package:
`{version, protocol_version, signing, sys_sha256, capabilities[], test_signed}`. When a package is registered (upload or `artifact_path`)
and is a zip containing `driver/driver.json` (`{"version": "0.2.0-phase5", "protocol_version": 2, "signing": "test",
"sys_sha256": "<64 hex>", "capabilities": ["disk_overlay", "system_volume"]}`, <= 16 KiB; `capabilities` optional, <= 16 names of `[a-z0-9_]`, stored in `driver_capabilities`, migration `2026_11_30_110000`), the server reads that manifest (never the driver binary) and stores it on the release
(columns `driver_version`, `driver_protocol_version`, `driver_signing`, `driver_sys_sha256`). A missing, unreadable or malformed manifest (no
`version`, not a JSON object, not a zip) means no bundled driver, and the registration still succeeds. `signing` is `test`,
`production` or `unknown` (any other value); `test_signed` is true for everything except `production`, and the pages show a
"test-signed: lab only" badge for it. A driver is never registered or deployed on its own: it travels inside the engine
package and `engine_install` is unchanged.

- `GET /releases` (P: `protection.view`): query `status`, `channel` (`stable|beta|canary`), `platform`
  (`windows-x64|windows-arm64`); newest first. List rows carry two extra keys, `installed_devices` (how many
  devices currently report that engine version) and `installed_driver_devices` (how many report the bundled driver's version as
  `providers[native].details.driver_version`; 0 without a driver).
- `POST /releases` (P: `protection.releases`) -> `201`, a `draft` release. Either `multipart/form-data` with
  `artifact` (file, max 300 MiB) or a body with `artifact_path` - a file that already sits below
  `storage/app/protection-engine-releases/` (no traversal; other storage areas are refused). Plus `version`
  (`1.2.3`, optional `-pre`/`+build`), `channel` (default `stable`), `platform` (`windows-x64` default |
  `windows-arm64`), `notes` (<= 2000). **SHA-256 and size are computed by the server**, never taken from the
  request. `409 release_exists` for a duplicate (version, channel, platform).
- `PUT|PATCH /releases/{id}` (P: `protection.releases`): `notes`, `channel`. `409 release_active` when moving an
  active release to another channel.
- `POST /releases/{id}/activate` (P: `protection.releases`): makes it the active release of its (channel, platform);
  the previously active one is retired. `409 artifact_missing` if the file vanished.
- `POST /releases/{id}/retire` (P: `protection.releases`): retired releases cannot be deployed.
- `DELETE /releases/{id}` (P: `protection.releases`) -> `{"deleted": true}` and removes the file;
  `409 release_active`, `409 release_in_use` (open install commands reference it).
- `POST /releases/{id}/deploy` (P: `protection.releases`): body `targets` (as for commands), `force`, `allow_downgrade`, `reason`,
  `expires_in_minutes`, `stagger_seconds`, `public_base_url`. Creates one `engine_install` command per device
  (draft and active releases can be deployed, retired ones cannot: `409 release_retired`). `201`/`200`:
  `{release, batch_id, summary, commands[], skipped[]}`. Devices already running that version are skipped
  (`already_current`) unless `force`; devices on a newer engine are skipped (`downgrade_not_allowed`) unless `allow_downgrade`.
- `GET /engine-releases/{releaseId}/download` (public, `signed:relative`): streams the artifact with
  `Content-Type: application/octet-stream` and `X-Content-SHA256`. Invalid/expired signature: `403`; unknown or
  retired release or missing file: `404 not_found`. The link in the job is valid for `expires_in_minutes + 120`
  minutes.

### 5.8 Recovery

#### `POST /recovery/response` - P: `protection.recovery`, throttle 10/min
Body: `device_id` (uuid), `challenge` (9 digits, separators allowed: `123-456-789`), `purpose`
(`thaw_next_restart`, `unlock_console_60m`, `emergency_recovery`), `reason` (5-500 chars, required).
Returns the 10-digit response code (section 9). Never cached (`Cache-Control: no-store`).

```json
{ "status": "issued", "code": "2687275063", "purpose": "thaw_next_restart", "device_id": "uuid",
  "operation": { "id": "uuid", "device_id": "uuid", "hostname": "LAB-PC-001", "purpose": "thaw_next_restart", "challenge_last3": "789",
    "reason": "Technician locked out of the console", "status": "issued", "requested_by": 1, "approved_by": null,
    "approval_request_id": null, "issued_at": "...", "expires_at": null, "created_at": "..." } }
```

`emergency_recovery` always needs an approval by a user who holds `protection.recovery`. The requester may approve
their own request unless the setting `require_distinct_approver` is on (it is off by default; section 6). The first
call answers `202`:
```json
{ "status": "approval_required", "message": "This purpose needs an approval. Ask an approver to approve the request, then repeat this call to receive the code.", "operation": { "status": "pending_approval", ... }, "approval": { "id": "uuid", "required_permission": "protection.recovery", ... } }
```
An approver decides it with `POST /approvals/{approval.id}/approve`; the **same** requester repeating the same
call (same device, challenge, purpose) then receives the code. Errors: `409 recovery_key_unavailable` (no key
stored for the device), `409 recovery_key_unreadable` (the stored key cannot be decrypted, e.g. the
application key changed), `422` (bad challenge/purpose/reason), `429 rate_limited`.

#### `POST /devices/{deviceId}/recovery-key/forget` - P: `protection.recovery`
Forgets the stored recovery key, so that the next key the engine delivers is stored as a first key. It is how an
administrator accepts a new key from a device that does not sign its requests, for example after a reinstall that
removed the engine's data: a different key in an unsigned request is refused (section 3.1, event
`recovery_key_refused`) and the old key stays until it is forgotten. Body: `{"reason": "..."}` (required, 5-500 characters).

```json
{ "status": "forgotten", "device_id": "uuid", "forgotten_key_id": "key-1", "refused_key_id": "key-2" }
```

The call is allowed only when the device offered a different key that was refused since the stored key arrived
(`refused_key_id` is the most recent one). The engine keeps offering an unacknowledged key with every report, but
not a key that was acknowledged, so forgetting a key without such a refusal would leave the device without one.
The key id, the encrypted secret and the receipt time are cleared. The call records a warning event
`recovery_key_forgotten` (details `key_id`, `refused_key_id`, `user_id`) and an audit entry
`protection.recovery_key.forgotten` (the reason and `refused_key_id` are in `after`). No recovery code can be
produced for the device (`409 recovery_key_unavailable` from `POST /recovery/response`) until its next report
delivers a key. Errors: `403` without `protection.recovery`, `404 not_found` (unknown device),
`409 recovery_key_unavailable` (no key is stored), `409 no_refused_recovery_key` (the device has not offered a
different key since the stored one arrived), `422 validation_failed` (`reason` missing or not 5-500 characters).
The dashboard offers it as "Forget stored key" in the Recovery code panel of the protection device page, shown only
when a refused key is waiting.

#### `GET /recovery/operations` - P: `protection.recovery`
Audit view of issued/requested codes. Query: `device_id`, `purpose`, `status`
(`issued|pending_approval|approved|rejected|expired`), `requested_by`. Rows are the `operation` object above.
Only the **last three digits** of a challenge are stored (plus a keyed hash); codes and secrets are never stored.

#### `GET /recovery/coverage` - P: `protection.view`
`{"devices_with_recovery_key", "engines_installed", "engines_installed_without_key", "pending_approvals", "issued_last_24h"}`.

### 5.9 Settings

#### `GET /settings` - P: `protection.view`
```json
{ "offline_after_minutes": 15, "default_command_expiry_minutes": 60, "max_maintenance_concurrency": 20,
  "require_distinct_approver": false, "recovery_max_codes_per_device_per_hour": 10, "event_retention_days": 365,
  "artifact_base_url": null, "local_password": { "configured": true, "iterations": 600000, "set_at": "2026-11-27T09:10:17Z", "set_by": 1 } }
```

#### `PUT|PATCH /settings` - P: `protection.manage`
Any subset (returns the full settings, audited as `protection.settings.update`): `offline_after_minutes` 1-1440,
`default_command_expiry_minutes` 5-10080, `max_maintenance_concurrency` 1-500, `require_distinct_approver` bool,
`recovery_max_codes_per_device_per_hour` 1-100, `event_retention_days` 7-3650, `artifact_base_url` (url or null).
They are stored in the existing control-plane settings table under `protection.*` keys.

#### `PUT /settings/local-password` - P: `protection.manage`, throttle 5/min
Body `{"password": "...", "password_confirmation": "..."}` (8-128 characters, no leading/trailing whitespace).
The plaintext is hashed here (`pbkdf2-sha256$600000$<salt_b64>$<hash_b64>`, 16-byte salt, 32-byte key) and never
stored, returned, logged or audited; the hash is not returned either. `200 {"local_password": {configured, iterations, set_at, set_by}}`.

#### `DELETE /settings/local-password` - P: `protection.manage`
Clears the stored hash (`200 {"local_password": {"configured": false, ...}}`). Devices keep the hash they already received.

#### `POST /settings/local-password/push` - P: `protection.manage`
Body `targets` (as for commands) and optional `reason`. Creates one `set_local_password` command per device
(`201`/`200`, body `{batch_id, summary, commands[], skipped[]}`). `422 local_password_not_configured` if no hash is stored.

---

## 6. Approvals in one place

| Trigger | Approval `request_type` | Required permission | Decided with |
|---|---|---|---|
| `engine_uninstall` (any origin) | `protection_batch` | `protection.recovery` | `POST /approvals/{id}/approve` or `/reject` |
| any mutating action with `origin: ai` | `protection_batch` | the action's permission | same |
| `emergency_recovery` code | `protection_recovery` | `protection.recovery` | same |

Approval requests are normal `approval_requests` rows (risk `critical`/`high`, 24 h expiry). Until approved no
job exists. Rejected or expired approvals cancel their commands. The requester may approve their own request
unless `protection.approvals.require_distinct_approver` is on (it is off by default); with it on, the requester
cannot approve their own request (`403 self_approval_not_allowed`). The dashboard pages say which applies.

---

## 7. Display status (server-side derivation, contract 1.5)

First match wins: (1) offline, (2) no report ever received -> `unknown`, (3) `unsupported`, (4) `effective_state: error`
or any `critical` report error -> `error`, (5) `maintenance`, (6) `restart_required` -> `pending_restart`,
(7) `protected`, (8) `unprotected`, (9) `partial` -> `error`, (10) otherwise `unknown`. Labels: Protected,
Unprotected, Maintenance, Pending restart, Offline, Unsupported, Error, Unknown. `protected` is only ever shown
when the engine's report says `effective_state: protected`; the server never infers it from a requested mode.

---

## 8. Maintenance scheduling semantics

### 8.1 Recurrence and time zones
- The schedule is "`local_start_time` wall clock in `timezone`" (a DST-aware IANA zone). Every stored instant is UTC.
- `daily`: every `interval` days from `start_date`. `weekly`: the given weekdays in every `interval`-th ISO week
  (weeks start on Monday) counted from the week of `start_date`. `monthly`: `day_of_month` in every `interval`-th
  month from the start month; 29-31 fall on that month's last day when it is shorter. `once`: the single date.
  Nothing is produced before `start_date` or after the inclusive `end_date`.
- A local time that does not exist (spring-forward gap, e.g. 02:30 when clocks jump 02:00 -> 03:00) runs at the
  same offset after the gap (03:30). A local time that occurs twice (fall-back) runs once, at its first
  occurrence. The window length is absolute minutes, so a window across a transition keeps its true duration.

### 8.2 The scheduler tick
`php artisan dms:protection:dispatch-maintenance` runs every minute (section 10) and does four things:

1. **Open due windows.** For every enabled schedule whose `next_run_at` has arrived, one `maintenance_executions`
   row per target device is created (`scheduled`, or `skipped` with an outcome) and `last_run_at` /
   `next_run_at` advance (a `once` schedule ends with `next_run_at: null`). Up to 20 missed occurrences per
   schedule are caught up per tick. A window whose end had already passed (scheduler was down) is recorded as
   `skipped` / `window_missed` for every device, never run late, and raises a `maintenance_window_missed` event.
2. **Dispatch in waves.** Scheduled executions inside their window are dispatched as normal `maintenance`
   protection commands (origin `system`, idempotency key `maintenance-<execution id>`), at most
   `schedule.max_concurrency` devices of one run - and `protection.maintenance.max_concurrency` fleet-wide -
   in flight at once; further devices start as slots free up until the window ends. The job's
   `duration_minutes` is the time left in the window minus a 2-minute delivery margin (a device that cannot get
   at least 15 minutes is skipped: `window_too_short`) and the job expires at the window end. One maintenance at a
   time per device. **Offline devices keep their place in the queue** and start when they check in within the
   window; if they never do the execution ends `skipped` / `window_ended`.
3. **End windows.** `scheduled` executions past their window become `skipped` (`window_ended`); `running` ones that
   never reported get `timed_out` (`no_result`) 30 minutes after the window end.
4. **Housekeeping.** Undelivered commands past `expires_at` become `expired`, stale approvals are resolved and
   commands whose job was deleted are cancelled (`job_removed`).

The tick honours the existing jobs kill switch (`jobs.kill_switch`): while it is on, nothing is dispatched
(windows still open and end). Two ticks never overlap (cache lock plus `withoutOverlapping`).

### 8.3 Execution outcomes
`skipped`: `no_protection_report`, `engine_not_installed`, `unsupported`, `blackout`, `window_missed`,
`window_too_short`, `window_ended`, `device_missing`, `schedule_deleted`, `expired` (command not delivered in
time) or the dispatch error code. `failed`: `dispatch_rejected` / `dispatch_failed` or the agent's `error_code`.
`timed_out`: `no_result`, or the agent's `timed_out` phase. `completed`/`cancelled` follow the job result (phase
`cancelled`, or status `success`). Each skip or failure writes a `maintenance_*` event for the device.

### 8.4 Blackouts
A blackout is an absolute UTC interval (<= 366 days) for all devices, one group or one device. A device whose
window overlaps an applicable enabled blackout is skipped (`blackout`, with `blackout_id`/`blackout_name` in
`details`). The check runs when the window opens **and again at dispatch time**, so a blackout created in between
still blocks the run.

---

## 9. Recovery codes

- Algorithm (contract 7): `HMAC-SHA256(secret, "dmsfz-recovery-v1|" + challenge_digits + "|" + purpose)` -> first
  8 bytes as an unsigned big-endian 64-bit integer (computed with `bcmath`, never floats) -> `mod 10^10` ->
  zero-padded to 10 digits. Test vector (asserted by the unit tests and through the HTTP API): secret = bytes
  `0x00..0x1F`, challenge `123456789`, purpose `thaw_next_restart` -> `2687275063`.
- The per-installation secret arrives once in `protection.recovery_key`, is stored encrypted (Laravel `Crypt`,
  column `recovery_secret_encrypted`, hidden from every serialisation) and is acknowledged with
  `protection_ack.recovery_key_id`. A reinstalled engine whose data was removed delivers a new key. The server replaces the
  stored key (`recovery_key_rotated`) only when the report is signed with the device's key; otherwise it refuses and
  records `recovery_key_refused`, and an administrator forgets the stored key (`POST /devices/{deviceId}/recovery-key/forget`,
  section 5.8) so that the next key is stored. The engine also makes a new key when it cannot unprotect its stored one
  (engine event `recovery_secret_regenerated`).
- Per device at most `protection.recovery.max_codes_per_device_per_hour` codes (default 10) are issued per hour.
  The engine enforces single use, the 24 h challenge lifetime and the 5-attempt lockout (the server cannot
  observe redemption or failed attempts; it audits request, approval and issuance).
- `emergency_recovery` is approval-gated (section 5.8); engine uninstall is approval-gated (section 6).

---

## 10. Operations

| Item | Detail |
|---|---|
| Laravel scheduler | `routes/console.php` registers `dms:protection:dispatch-maintenance` every minute (`withoutOverlapping(10)`, `runInBackground`) and `dms:protection:prune-events` daily at 03:15. A cron/Task Scheduler entry running `php artisan schedule:run` every minute is required for schedules to fire |
| `dms:protection:dispatch-maintenance` | `--now=<ISO-8601>` evaluates as of another instant (diagnostics, it dispatches real jobs), `--skip-housekeeping` skips command expiry. Prints the counters `windows opened/missed/ended`, `skipped`, `dispatched`, `failed`, `timed out`, `commands expired` |
| `dms:protection:prune-events` | `--days=N` (default `protection.events.retention_days`, 365): deletes protection events and finished maintenance executions older than that; commands and audit logs are kept |
| Stale-run caveat | The codebase has no job-run reaper that mutates stuck runs (only a read-only security command centre check that counts pending/acked/running runs older than 30 minutes). A `protection_maintenance` run legitimately stays `acked` for up to its window, so that dashboard check can list it; the protection module settles such runs itself (`timed_out` 30 minutes after the window end) |
| Storage | engine artifacts live on the `local` disk under `storage/app/protection-engine-releases/` |

---

## 11. Data model

| Table | Purpose |
|---|---|
| `device_protection_states` | One row per device: engine facts, requested/effective state, stored display status, providers/volumes/overlay/exclusions/persistent spaces/compatibility/errors/pending/maintenance (JSON), `state_revision`, `collected_at`, `reported_at`, `last_report_channel`, `desired_config`, `recovery_key_id` and `recovery_secret_encrypted` (never serialised) |
| `protection_events` | Engine and server events; unique `(device_id, engine_event_id)` makes ingestion idempotent |
| `protection_commands` | One row per (command, device): action, job type, params, reason, origin, requester, idempotency key + request hash (unique per device), status, expiry, approval, job/job-run ids, timestamps, result status, error code, result summary, target scope |
| `maintenance_schedules`, `maintenance_executions`, `protection_blackout_periods` | Section 5.6 / 8 |
| `protection_engine_releases` | Release metadata and storage path, and the bundled driver's `driver_version`, `driver_protocol_version`, `driver_signing`, `driver_sys_sha256` (nullable, migration `2026_11_30_100000`) |
| `protection_recovery_operations` | Recovery audit rows (challenge hash + last 3 digits only) |

Protection settings reuse `control_plane_settings` (`protection.*` keys), approvals reuse `approval_requests`,
jobs reuse `jobs` / `job_runs`, audit reuses `audit_logs`.

---

## 12. Additions to, and choices within, INTEGRATION_CONTRACT.md

The contract is implemented as written. These are the additions and interpretation choices:

1. **`protection_ack` also on the job-result response** (contract 2.1 names check-in/heartbeat). Additive; the
   protection report inside a job result must be acknowledged too, otherwise the engine would keep sending the
   recovery key and events that arrived that way.
2. **Display status is stored without `offline`; offline is computed per query** from `devices.last_seen_at` and
   `protection.offline_after_minutes` (rule 1 of contract 1.5), so a device goes offline without any report.
3. **`protection_status` payload is `{"command_id": "..."}`** rather than a literally empty `{}`: the generic
   envelope stores payloads as PHP arrays and would send an empty one as `[]`, which the agent's object-typed
   payload cannot read. The same reason is why the inventory maintenance task carries `{"reason": ...}`
   (the shape the existing remediation planner already uses). `command_id` is allowed on every protection job by
   contract section 4.
4. **Maintenance tasks are stored as intents and resolved at dispatch** (`package` / `script` / `inventory`), so
   artifact links are never stored and always fresh. The resulting `tasks[]` match contract 4.1 and only use job
   types the contract allows (`install_*`, `uninstall_*`, `install_custom`, `reconcile_software_inventory`,
   `run_command`; the server currently emits install-type package tasks, scripts and inventory only).
5. **Server-enforced approvals**: `engine_uninstall` and `emergency_recovery` are always human-approved; AI
   origin is only reachable through the PHP service layer and is approval-gated for every mutating action.
6. **Wake-on-LAN relay selection** uses "same IPv4 /24 or same default gateway" because the agent does not report
   prefix lengths; the limitation is reported to the operator (`no_relay_available`) rather than guessed around.
7. **Scheduler honours the kill switch** and never starts a window late (`window_missed`).
8. **Exclusion deny-list and rule validation** are enforced on the server for `workstation_protection` rules and
   `protection_configure`, in addition to the engine's own checks (defence in depth; contract section 3).
9. **`GET /commands/catalog`, `/schedules/preview`, `/policies/validate`, `/events/trend`, `/volumes/totals`,
   `/recovery/coverage`** are convenience endpoints for the dashboard pages and are not mentioned in the contract.
10. **Recovery audit**: contract section 7 says both sides audit. The server cannot observe whether a code was
    redeemed or how many attempts failed (that happens offline on the device), so it audits the request, the
    approval and the issuance of every code - never the code, the secret or the full challenge.
11. **Engine install on a protected device.** An earlier draft of contract section 4 said `protection_engine_install` is refused with
    `state_conflict` while protected "unless it runs as a task inside `protection_maintenance`", while the 4.1 allow-list of maintenance task job
    types does not include it. *Resolved at integration:* contract section 4 was amended. The server does not offer engine install as a
    maintenance task and does not try to predict the engine's refusal: the command simply ends `failed` with the engine's `error_code`
    (`state_conflict`). Thaw the device first (`set_mode`), install, then freeze it again. Upgrading inside a maintenance window is a later-phase item.
12. **A different recovery key needs a signed request** (contract 2.1, amended at integration). The first key a device
    delivers is stored. A different key replaces it only from a request signed with the device's key; otherwise it is
    refused, not acknowledged and recorded (`recovery_key_refused`). `POST /devices/{deviceId}/recovery-key/forget` is how
    an administrator accepts a new key from a device that does not sign. `SECURITY_MODEL.md` SR-03 asked for
    first-write-wins per `install_id`; that rule was not used because the engine makes a new key under the same install id
    when it cannot unprotect its stored one (`recovery_secret_regenerated`).
13. **Native kernel driver (Phase 5, 2026-11-30).** The additive report fields of section 3.2.1, the native validation of
    section 5.4, `driver/driver.json` on releases (section 5.7), the `driver_volume_failed` server event and the `native_driver`
    blocks of `GET /overview`, `GET /reports/summary`, `GET /devices` (`native_driver` per row: `active`, `driver_version`,
    `protocol_version`, `test_signing`, `control_device`, `attach_failures`, `attached_volumes`, `failed_volumes`,
    `worst_overlay_status`, `warnings[]`) and `GET /devices/{id}` (`protection.native_driver`, the same plus `volumes[]`,
    `capabilities`, `overlay_types`, `required`, `present`). The server judges the driver by these rules and shows them as
    warnings (codes `protection_failed`, `overlay_exhausted`, `overlay_critical`, `test_signing_off` - only when the native
    driver is the active or the requested provider -, `control_device_absent|access_denied|error`, `driver_missing`,
    `attach_failures`); none of them changes a display status. A risk factor `protection_volume_failed` (weight 14) is
    added, and the per-volume overlay status counts for `protection_overlay_critical` / `protection_overlay_exhausted`; the
    assistant gets the same facts read-only and no new mutating AI action exists. Not enforced on the server: the driver's
    own limit of a quarter of the RAM, and paging or crash-dump files on a volume (`paging_or_dump_on_volume`, only the
    device can see them).


14. **Native driver protocol 3 (Phase 6, 2026-11-30).** The fields of 3.2.2; the native validation now allows `C:` with `protect: true`, overlay
    `disk` and `persistent_spaces` (`label`, `size_mb` 64..1048576, `drive_letter` A-Z or null, `hidden`, optional `id`; at most 8 per volume),
    while file and registry exclusions and presets stay refused (`not_supported_by_provider`); auto and uwf validation is unchanged. The server
    cannot know the driver capabilities of a device when it validates, so it accepts C: and disk overlays and the review steps count the
    targeted devices that report no `system_volume` or `disk_overlay` capability, readiness problems, or a frozen volume (spaces); the engine
    is the authority. New risk factors `protection_layout_moved` and `protection_state_space_unavailable` (14 each), and
    `protection_system_volume_not_ready` (6); read-only for the assistant, no new mutating AI action. `result_summary.restart` and `.warnings`
    as in 3.2.2.

15. **DMS Native Protection install from the dashboard (experimental, 2026-11-30).** Actions `native_preflight`, `native_install`, `native_uninstall`,
    `native_boot_once` and their jobs (section 4.4), the second-person approval rule (also when `require_distinct_approver` is off), the server refusal
    codes, `wave_size` / `wave_gap_minutes` delivery, `GET /devices/{id}` `native`, the `native_install_progress` engine event, and the Device Detail
    section, confirmation screen and fleet actions. `GET /commands/catalog` lists 16 actions. Engine and agent implement the jobs in parallel; until they do, no real
    device answers them.
---

## 13. Verification status

Run with `cd backend && php artisan test` (sqlite in-memory). The protection suites live in
`tests/Unit/Protection` and `tests/Feature/Protection` (the `Web` subfolder covers the dashboard pages). The results of the integration runs, with counts, are in
[`../TEST_RESULTS.md`](../TEST_RESULTS.md). They cover: display-status derivation, report normalisation, rule
validation and the exclusion deny-list, recurrence/DST maths, the recovery test vector (also through the HTTP API)
and password hash, ingestion, command service, job lifecycle, approvals, maintenance dispatching, schedule
service, the package payload builder (pinned against the existing deploy actions), pruning and scheduler
registration, protection notices and `state_conflict` refusals, the read/command/admin APIs, RBAC, the AI actions and their guard, and tenant
isolation. The tenant tests are skipped in
standalone mode and run with `DMS_STANDALONE_MODE=false php artisan test --filter=ProtectionTenantIsolationTest`.

What these tests do **not** cover: MySQL and PostgreSQL (the SQL was written to be portable but was only executed on
SQLite), a real engine, agent or Windows device (the engine and agent integrations are done elsewhere; the
payloads and reports used in the tests are built from this contract), and load behaviour with thousands of devices.
