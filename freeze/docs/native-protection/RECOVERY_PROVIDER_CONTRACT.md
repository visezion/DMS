# DMS Recovery Provider (`recovery`) — job, result and report contract (draft v0)

Status: **experimental, draft; engine side partly implemented (0.6.0-preview), wire/agent/backend side NOT implemented.** Additive to `INTEGRATION_CONTRACT.md` and `VHDX_PROVIDER_CONTRACT.md`; nothing here
changes the `uwf`, `native` or `vhdx` contracts. Mechanism and decisions: `RECOVERY_PROVIDER_DESIGN.md`. This file is for the agent and backend agents; a change here is a contract change (engine, agent, backend and this file together).

What exists today: the engine library (`RecoveryManager`, `RecoveryProtectionProvider`) and the **local console** (`dmsfreeze recovery ...`, not through the engine pipe). What does **not** exist: engine wire ops
(`EngineOps`), the agent job handlers, the backend endpoints and the dashboard. Everything below marked *(proposed)* is a proposal for them.

## 1. Job types *(proposed; agent command names follow the existing `protection_*` family)*

All four are `protection_*` commands executed by the agent against the local engine. Common request fields: `request_id` (uuid), `requested_by` (identity shown in events). Every job has a **dry run** (`dry_run: true`: plan only, nothing changed).

### 1.1 `protection_recovery_preflight` (read only)

Payload: `{}`. Result:

```json
{ "ok": true,
  "checks": [ { "id": "winpe_hash", "status": "pass|warn|fail|unknown", "detail": "..." } ],
  "can_build_winpe": false, "can_capture": true, "can_reimage": true,
  "winpe_present": true, "winpe_hash_ok": true, "baseline_present": true, "baseline_hash_ok": true,
  "bitlocker": "on|off|unknown", "host_free_mb": 24000, "default_baseline_id": "gold1" }
```

Check ids: `windows`, `elevated`, `uefi`, `secure_boot` (info), `host_volume`, `build_space`, `capture_space`, `adk`, `winpe_present`, `winpe_hash`, `baseline_present`, `baseline_hash`, `bitlocker`. `fail` blocks the operations the check belongs to.

### 1.2 `protection_recovery_capture`

Payload: `{ "baseline_id": "gold1", "volume": "C:"?, "note": "text"?, "dry_run": false }`. `baseline_id` = 1-40 of letters, digits, `-`, `_`. Never overwrites. Long running. Result:
`{ "ok": true, "dry_run": false, "steps": [ {"name","status","detail"} ], "baseline_id": "gold1", "sha256": "..." }`. Refusals below.

### 1.3 `protection_recovery_reimage`

Payload:

```json
{ "baseline_id": "gold1",              // optional: default = newest baseline that is present
  "when": "now|next_restart",          // now = the engine restarts through its restart path after arming (not wired yet); next_restart = armed only
  "bitlocker_unlock": "suspend|recovery_key",   // default suspend (unattended). recovery_key = attended, no suspension
  "key_escrow_confirmed": false,       // set by the backend only when the recovery key is escrowed; required for suspend on a BitLocker PC
  "keep_paths": ["Persistent"],        // top-level folder names on the host volume that are never touched; \DMSRecovery is always kept
  "dry_run": false }
```

Result: `{ "ok": true, "restart_required": true, "steps": [...], "entry_id": "{guid}", "nonce": "<32 hex>", "baseline_id": "gold1" }`. The nonce is echoed in the runner's result. The request carries **no BitLocker key, ever**.

### 1.4 `protection_recovery_boot_once`

Payload: `{ "dry_run": false }`. Arms one boot into the WinPE shell (emergency tools); no image applied, no BitLocker action. Result as 1.3 (`op: "boot_once"`, no baseline). Administrator/lab only until the shell is authenticated.

### 1.5 `protection_recovery_cancel` *(proposed, extra)*

Payload: `{}`. Clears the armed one-time boot (only when it names the recovery entry), deletes the pending request, resumes BitLocker if the request suspended it. Result: `{ "ok": true, "steps": [...] }`.

### 1.6 Build (not a dashboard job)

`dmsfreeze recovery build-winpe` is a local, interactive tool (it needs the customer's ADK and runs for minutes). A future `protection_recovery_build_winpe` is possible but not proposed.

## 2. Refusals

`ok: false` with `error_code` and `details.reason` (and `details.failed_checks` for preflight-based refusals):

| `error_code` | `details.reason` |
|---|---|
| `state_conflict` | a failed check id (`uefi`, `winpe_present`, `winpe_hash`, `baseline_present`, `baseline_hash`, `host_volume`, `capture_space`, `elevated`, `windows`), `operation_pending`, `baseline_exists`, `key_escrow_not_confirmed` |
| `invalid_request` | `invalid_baseline_id`, `invalid_keep_path`, `invalid_bitlocker_unlock`, `volume_not_supported` (only the host volume), `baseline_not_available`, `image_kind_not_supported`, `runner_script_missing` |
| `verification_failed` | `boot_entry` (BCD entry/readback), `arm_boot_sequence`, `bitlocker_suspend`, a hash id |
| `provider_unavailable` | `adk_not_installed`, `adk_incomplete`, `imaging_unavailable` |
| `install_failed` | a build/capture step name |

## 3. Runner files (host volume `\DMSRecovery`)

`pending-op.json` (engine -> runner) and `result.json` (runner -> engine) are specified field by field in the design document section 9. The result is consumed once: the engine reports it and stamps `reported_at`.
Event *(proposed)*: `recovery_result` (severity `info` when `ok`, `warning`/`critical` when not; details `op, ok, message, baseline_id, finished_at, requested_by`).

## 4. Report fields *(provider details exist today; the top-level object is proposed)*

- `providers[]` entry `{ "id": "recovery", "available": false, "reason": "operation_only", "details": { ... } }`. **Available is always false and the reason `operation_only`** (new additive `ProviderReason` wire value, engine 0.6.0-preview): the provider never protects a volume live, so `active_provider` is never `recovery` and `effective_state` never counts it. `details`:
  `display_name` ("DMS Recovery Provider"), `stability` (`experimental`), `implemented` (true), `operation_only` (true), `lab_only` (true), `winpe_present`, `winpe_hash_ok`, `baseline_present`, `baseline_hash_ok`, `adk_present`, `bitlocker` (`on|off|unknown`), `host_free_mb`,
  `can_reimage`, `can_capture`, `can_build_winpe`, `baselines[] {id, size_bytes, created_at, sha256}`, `pending_op {op, baseline_id, requested_at, armed} | null`, `last_result {op, ok, message, finished_at, baseline_id} | null`, `checks[] {id, status, detail}`, `problems[]`, `probe_error?`.
  `reason` is `probe_failed` when the readiness probe itself threw.
- `recovery` *(proposed new optional top-level object, absent for engines without the provider)*: `{ "status": "idle|armed|ran", "pending": {...}|null, "last_result": {...}|null, "bitlocker_resumed": true|null, "escrow": "confirmed|missing|unknown" }`. `bitlocker_resumed` and `escrow` need the post-restore resume and the escrow pipeline, which do not exist yet.
- Errors (report only, *proposed*): `recovery_failed` (critical: last runner result `ok: false`, the PC may be unbootable), `recovery_request_stale` (warning: request pending, boot not armed, no result), `recovery_winpe_tampered` (critical: `winpe_hash` fails).

## 5. Policy *(proposed)*

`workstation_protection` keeps its `provider` meaning. Recovery settings are a separate optional rule block, not a provider choice:
`{ "recovery": { "baseline_id": "gold1", "keep_paths": ["Persistent"], "bitlocker_unlock": "suspend", "winpe_sha256": "<pin>" } }`. `winpe_sha256` is the trust-anchor pin of design section 11 (not implemented).

## 6. Not yet wired / for the agent and backend agents

1. Engine wire ops and handlers for sections 1.1-1.5; the restart for `when: now` through the engine restart path (loop guard applies).
2. Reading `result.json` at engine start (`RecoveryManager.ConsumeResult`) and raising the `recovery_result` event.
3. The vhdx upkeep must accept the recovery entry as an allowed `bootsequence` (design section 14, item 1), otherwise on a vhdx machine the boot is cleared as foreign.
4. BitLocker recovery-password escrow (agent reads, backend stores encrypted with audited reveal) and the post-restore protector resume.
5. Dashboard operations: Re-image now / at next restart, Recovery boot once, Capture baseline image, Cancel, status card (design section 13).
6. Console-only today: preflight, build-winpe, capture, reimage, boot-once, cancel, status (`dmsfreeze recovery ...`).

## 7. Golden images (2026-12-05, pilot)
Engine 0.7.0 with agent 1.8.0: the agent jobs `image_stage`, `image_deploy`, `image_capture`, `image_cancel` drive these verbs and the backend
orchestrates them (`docs/FUNCTIONS_GUIDE.md` 1.14). Pilot until the VM and physical-PC gates pass.
- `dmsfreeze recovery import-image --file <wim> --id <id> --sha256 <hex> [--index n] [--name s] [--build s] [--generalized] --json`:
  refusals `invalid_baseline_id`, `invalid_request`, `baseline_exists`, `operation_pending`, `source_missing`; failure
  `verify_image` (file deleted) / `move_image` / `manifest` / `pin`.
- `dmsfreeze recovery import-winpe --wim --wim-sha256 --sdi --sdi-sha256 [--arch] --json`: refusals `invalid_request`,
  `verify_winpe`, `operation_pending`.
- `dmsfreeze recovery reimage --baseline <id> --unattend <file> --bootstrap <folder> [--drivers <folder>] [--bootex] [--no-bcdboot]
  [--marker k=v;k=v] [--require-bitlocker-off] --json`: new refusals `personalize_required`, `personalize_not_allowed`,
  `unattend_missing`, `bootstrap_missing`, `bitlocker_on`, `stage_personalize`; failure `stage_runner`.
- `pending-op.json` adds `runner_sha256`, `personalize {unattend, bootstrap, drivers, bcdboot, boot_ex, marker}`, `capture_id`,
  `capture_name`; `result.json` adds `attempt`, `runner_version` and, for a capture, `capture_file`, `capture_sha256`,
  `capture_size_bytes`.
- Pins: `%ProgramData%\DMS\Freeze\recovery-pins.json` `{winpe_sha256, sdi_sha256, images: {id: sha256}}`.
- `dmsfreeze recovery arm-capture --id <capture id> [--name s] [--unattend <file> --bootstrap <folder>] --json` (0.7.0): refusals
  `invalid_capture_id`, `capture_exists`, the blocking preflight checks (`windows`, `elevated`, `uefi`, `host_volume`, `winpe_present`,
  `winpe_hash`, `capture_space`), `bitlocker_on`, `operation_pending`, `stage_personalize`. Runs from the standalone copy in
  `\DMSRecovery\tools\engine` after the engine service is removed.
- 0.7.1: every personalization (re-image, capture return, USB kit) removes a sealed DMS agent's `seal.json`, `seal-pending.json` and
  `enrollment-token.txt` from the applied Windows (step `sealed_agent` in `result.json` when something was removed).
