# DMS Native Protection Provider (`vhdx`) — report and policy contract (draft v1)

Status: **experimental; implemented in the engine (`freeze/src/Dms.Freeze.Core/Providers/Vhdx`), verified over fakes, pending lab verification.** Draft v0 was written
2026-11-30 while the mechanism was being proven; v1 (same day) follows the lab proof and the implementation. Additive to `INTEGRATION_CONTRACT.md`; nothing here changes the
`uwf` or `native` (kernel) providers. A change here is a contract change: update engine, backend and this file together. Mechanism, state machine and power-loss analysis:
`VHDX_PROVIDER_DESIGN.md`.

## 1. Mechanism (summary; ADR-0001 and FEASIBILITY_INVESTIGATION.md have the evidence)

Windows boots natively from a VHDX on the physical system partition (the *host volume*), using only Microsoft-signed components
(boot manager, winload, vhdmp). Layout on the host volume:

```
\DMSNative\
    base\base-v1.vhdx, v2.vhdx, ...   baseline VERSIONS, a chain (v2 is a differencing child of v1, ...); never booted read-write in production
    child-a.vhdx, child-b.vhdx        frozen children of the current version
    base\v<N+1>.vhdx                  T, the thaw child: created DIRECTLY here (next to its parent); promotion at refreeze is a control change, the file is never moved
    transition.vhdx                   R, the refreeze helper
    control.a.json, control.b.json    engine control record (two slots + checksum): mode, phase, current version, versions, boot entry ids
    persist\...                       engine and agent durable state (junction targets), persistent folders; outside the chain: never restored
```

- **Frozen:** Windows runs from one child. FIRST thing at engine start the engine recreates the *other* child as an empty differencing disk of the current version and points the
  frozen boot entry at it, so the next boot (also after a power loss) starts clean. The window between the start of a session and that step (seconds of early boot) is
  documented honestly: a power loss inside it boots the same child once more.
- **Thaw:** T is created as a child of the current version; the default boot entry becomes the thaw entry; thawed sessions (also `thawed_restarts N`, counted by the engine) run on T.
- **Refreeze (two steps):** in T the engine creates R (a child of the current version), makes the transition entry the default and restarts; in R (T is closed) it promotes T to the
  next version, creates the frozen child with it as parent, points the frozen entry at it, makes it the default and restarts once more.
- **Discard** (maintenance rollback): T is dropped, frozen children of the current version again. **Baseline rollback** to version k: a child of k, then restart.
- The page file of a native-boot system lives on the host volume; hibernation is not supported. `VirtualDiskExpandOnMount = 4` must be set in the baseline.
- **BitLocker cannot be used** on the host volume or inside the VHDX (Microsoft docs). The dashboard must say so.

## 2. Report additions (agent -> server, all optional)

- `active_provider`: `"vhdx"` when this provider is in use (only by an explicit `provider: "vhdx"`; never chosen by `auto`). `providers[]` has `{ "id": "vhdx", ... }` with `details`:
  `display_name` ("DMS Native Protection Provider"), `stability` (`experimental`), `implemented` (true), `native_boot` (bool|null), `host_volume` (the letter as the running
  Windows sees it, e.g. `"E:"`; may differ from the letter in the host Windows), `booted_from` (`base`, `child_a`, `child_b`, `thaw`, `transition`), `bitlocker_compatible: false`.
  Reasons: `ok`, `not_windows`, `edition_unsupported` (Home), `probe_failed` (boot facts unreadable), `boot_environment_not_ready` (Windows is not running from a VHDX in DMSNative).
  While the provider is not implemented (older engines) it is `not_implemented`.
- New top-level object `boot` (absent for other providers; every member `null` when it could not be read):

```json
"boot": {
  "provider": "vhdx",
  "booted_from": "child_a|child_b|thaw|transition|base|other|unknown",
  "session": "frozen|thawed|transition|unknown",
  "next_boot": "child_a|child_b|thaw|transition|other|unknown",
  "next_child_ready": true,
  "phase": "idle|thaw_pending|thawed|refreeze_pending",
  "baseline": { "version": 3, "parent": 2, "created_at": "2026-11-30T12:00:00Z", "size_mb": 15400, "identifier": "guid", "current": true, "rollback_target": false },
  "baselines": [ { "version": 2, "parent": 1, "created_at": "...", "size_mb": 15100, "identifier": "guid", "current": false, "rollback_target": true } ],
  "chain_depth": 3,
  "consolidation_recommended": false,
  "host_free_mb": 24000,
  "child_used_mb": 820,
  "boot_entries": { "frozen": "{guid}", "thaw": "{guid}", "transition": "{guid}", "default": "frozen|thaw|transition|other|unknown", "consistent": true },
  "rotation": { "last_at": "...", "duration_ms": 2100, "error": null },
  "integrity": { "baseline_unchanged_since_freeze": true, "boot_configuration_expected": true },
  "create_method": "virtdisk|diskpart|null",
  "readiness": [ { "id": "expand_on_mount", "ok": true, "detail": "VirtualDiskExpandOnMount = 4" } ]
}
```

  - `session`: `frozen` (a frozen child), `thawed` (T, or the baseline booted directly), `transition` (R: disposable, counts as protected).
  - `next_child_ready`: only in a frozen/transition session with phase `idle`: the child the frozen entry names exists, is not the running one, and the default is the frozen entry.
  - `baselines[]`: every version, newest first; `rollback_target` = within `keep_versions` and its file is present. `chain_depth` = length of the current chain (ancestors are never deleted).
  - `readiness[]` ids: `native_boot`, `edition`, `layout`, `expand_on_mount`, `host_space`, `hibernation`, `bitlocker_host`, `boot_entries`, `state_durable`; `ok` false blocks freezing, `null` = could not be determined.
- `volumes[]` entry for the system volume: `protected_current` = the running disk is a frozen child or R; `protected_next` = the default boot entry leads to a frozen child or R (read back from the BCD; `null` when it cannot be read).
- `overlay` (reused): `type: "disk"`, `max_size_mb` = host free space + child used, `used_mb` = child used, `available_mb` = host free space; `status` from the host free-space thresholds
  (`critical_free_mb` -> `critical`, `warning_free_mb` -> `warning`). Warning/critical thresholds are not reported as consumption thresholds.
- `errors[]` (report only): `host_volume_low_space` (warning below `warning_free_mb`, critical below `critical_free_mb`), `boot_configuration_tampered` (critical while the BCD differs from
  control or a repair failed; warning for 24 h after a successful restore), `baseline_integrity_failed` (critical: a version file is missing or changed after it was sealed, or Windows runs from the baseline itself),
  `child_rotation_failed` (critical: the next frozen child (or the second refreeze step) could not be completed, so the next boot would not start clean), `native_boot_not_active` (critical: configured but Windows is not running from a VHDX in DMSNative).
  The generic `state_not_durable` applies when the engine/agent state directories are not junctions into `\DMSNative\persist`.

## 3. Policy rule `workstation_protection` with `provider: "vhdx"`

```json
{
  "provider": "vhdx",
  "volumes": [ { "volume": "C:", "protect": true } ],
  "baseline": { "keep_versions": 2 },
  "host_space": { "warning_free_mb": 20480, "critical_free_mb": 10240 },
  "persistent_folders": [ { "path": "C:\\Users\\Public\\Persistent", "label": "Persistent" } ],
  "initial_mode": "frozen"
}
```

- Only the system volume (`C:`) in v1 (any other `protect: true` volume is `invalid_request`, `details.reason = volume_not_supported`). `overlay` type/size, `file_exclusions`, `registry_exclusions`,
  `exclusion_presets` and `persistent_spaces` are not used by this provider (overlay type/size and exclusions are refused with a clear message; overlay thresholds are ignored).
- `baseline.keep_versions` 1–5 (default 2), `host_space` thresholds in MB, critical < warning. (Engine-side options `VhdxOptions`; wiring of the rule fields into the engine configuration is the next step.)
- `persistent_folders` (optional, max 16): folders redirected to `\DMSNative\persist\folders\<label>` on the host volume, so their content survives restores (not implemented yet).

## 4. Commands and errors

Existing actions keep their meaning: `set_mode` frozen / thawed / thawed_restarts, `maintenance`, `power`, `status`, `diagnostics`.
- Frozen from a thawed session = refreeze step 1 (a restart follows; the provider asks for the second restart itself through the engine's restart path, loop guard respected).
- Thaw from a frozen session creates T; the thaw is applied at the restart.
- Provider API (engine, not yet a wire command): `DiscardThawAsync`, `RollbackBaselineAsync(version)`; wire commands `baseline_rollback` / `baseline_list` come later.
- Refusals use `provider_unavailable` (`details.reason`: `native_boot_not_active`, edition) or `state_conflict` (`details.reason`: the failed readiness id, `baseline_booted_directly`, `layout_not_prepared`,
  `control_corrupt`, `refreeze_in_progress`, `wrong_session`, `host_space`, `baseline_missing`, `child_creation_failed`, `boot_entries_missing`, `baseline_not_prepared`, `boot_configuration_failed`),
  `invalid_request` (`volume_not_supported`, `overlay_not_supported`, `version_not_available`). `details.failed_checks` lists every blocking readiness id.
- Installing on a machine that is not yet native-booting runs a *conversion* only through the documented, verified conversion procedure (never silently). The first frozen child cannot be created
  from the baseline while it runs read-write (`baseline_booted_directly`): the conversion step creates it.

## 5. Engine/contract additions outside the provider

- `ProviderReason`: `not_implemented`, `experimental_disabled`, `boot_environment_not_ready` (additive wire values).
- Provider hook `MaintainAsync` (default: nothing) and `pending_restart.immediate` (state field, additive) for provider-requested restarts.
- Error codes (report only): `host_volume_low_space`, `boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active`.

## 6. Authoritative layout and wire names (0.4.1)

- When Windows runs from the DMS layout the vhdx provider is `active_provider` whatever is configured (also on a never-configured device); `effective_state`, `volumes[]` and `boot` come from it. A conflicting
  configured provider is a report warning `provider_conflict` and is not acted on.
- Wire strings (all lowercase snake_case): `booted_from` and `providers[vhdx].details.booted_from`: `child_a`, `child_b`, `thaw`, `transition`, `base`, `other`, `unknown`; `session`: `frozen`, `thawed`, `transition`, `unknown`;
  `next_boot`: `child_a`, `child_b`, `thaw`, `transition`, `other`, `unknown`; `boot_entries.default`: `frozen`, `thaw`, `transition`, `other`, `unknown`; `phase`: `idle`, `thaw_pending`, `thawed`, `refreeze_pending`. While thawed, `booted_from` is `thaw` although the disk is `base\v<N+1>.vhdx` (recognised by the control record).
  (0.4.0 wrote `childa`/`childb` in `providers[].details.booted_from`; fixed in 0.4.1.)
- Report-only error `provider_conflict` (warning).
- Engine install/updates: refused in a frozen or transition session, allowed in a thaw session (see `VHDX_PROVIDER_DESIGN.md` section 10).
