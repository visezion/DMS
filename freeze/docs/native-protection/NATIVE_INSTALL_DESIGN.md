# DMS Native Protection — easy installation on a real PC (design, v0)

Status: **implemented in engine 0.5.0 over fakes (experimental, not run on any real device)**; the decisions that differ from or refine this text: progress reaches the server as the report's `native_install` object and agent-made `native_install_progress` events (INTEGRATION_CONTRACT.md section 4); the result of the service-OS helper is the engine event `native_service_op`; the preflight JSON, install state and helper files are specified in VHDX_PROVIDER_CONTRACT.md section 9; usage in PROVISIONING.md and DEPLOYMENT_AND_MIGRATION.md section 8.

Original status: **design for implementation; experimental.** Owner request (2026-11-30): installing DMS Native Protection on a real device
must be easy and controllable from the dashboard, with production-grade safety. Nothing here is run on a real device without the
owner's explicit approval of that device.

## 1. Two ways to get a protected baseline

| Path | When | What happens |
|---|---|---|
| **Convert this PC** | The PC already runs the Windows (with apps) that should be protected | A VSS snapshot of C: is captured with DISM into a temporary WIM on the host volume, applied into a new fixed or dynamic VHDX (`\DMSNative\base\base-v1.vhdx`), then `provision` runs. The physical Windows stays as the **service OS** (recovery path, hidden from the boot menu). |
| **Build from an image** | Labs that reimage from a standard WIM (official media or the lab's own captured image) | DISM applies the given WIM/index into the new VHDX with an unattend file (local admin, DMS agent + engine install at first logon), then `provision` runs. |

Both end with the same layout and the same `provision` (PROVISIONING.md), and the device keeps its DMS identity in the convert path
(the agent's device id and keys are captured with the OS).

## 2. Engine console (`dmsfreeze.exe`, elevated / SYSTEM)

- `dmsfreeze vhdx preflight [--json]` — read-only: edition (Pro/Education/Enterprise), UEFI, Secure Boot state, TPM, BitLocker on the
  system volume (blocks: native VHDX boot cannot use BitLocker — the operator must turn it off explicitly; DMS never does it silently),
  NTFS host volume, free space ≥ used × 1.7 + critical host-space threshold + page file, no existing DMS layout, not booted from VHDX,
  pending reboot, disk health (SMART via Get-PhysicalDisk HealthStatus), dynamic disk (blocks), domain join (info), Fast Startup /
  hibernation (will be turned off in the baseline). Each check: pass / warn / fail with a plain-language reason.
- `dmsfreeze vhdx convert [--fixed] [--dry-run]` — runs the convert path end to end, resumable by phase, with progress lines
  (`phase=<name> percent=<n>`): preflight → snapshot → capture (DISM /Capture-Image from the shadow copy path) → create VHDX →
  apply (DISM /Apply-Image) → bcd-ready offline fixes (ExpandOnMount, hibernation off, Fast Startup off, page file defaults) →
  provision (existing code) → disable the DMS agent and engine services **in the service OS** (so two instances never share one
  identity) and install the service-OS helper (§4) → cleanup (WIM, shadow copy) → done (restart needed). Any failure before
  `provision` leaves the PC exactly as it was (only temporary files, removed); a failure after it is undone by `--undo`.
- `dmsfreeze vhdx build-baseline --wim <path> --index <n> [--unattend <file>] [--stage <dms setup folder>]` — the image path.
- `dmsfreeze vhdx uninstall --request` (from the protected Windows) — schedules removal: writes `\DMSNative\pending-service-op.json`
  `{op:"undo", requested_at, requested_by}` and sets `boot-once service-os`; the helper in the service OS performs it.

## 3. Agent jobs (signed command envelopes, SYSTEM)

- `protection_native_preflight` `{}` → result `{ checks: [ {id, status, detail} ], can_convert: bool, estimate: { temp_mb, minutes } }`.
- `protection_native_install` `{ mode: "convert"|"image", image?: { url, sha256, index }, fixed_vhdx: bool, restart: {...} }` →
  long-running; posts progress events (`native_install_progress` with phase and percent) through the existing job-progress /
  event path; result on success `{ restart_scheduled: true }`. Refused with `state_conflict` when preflight fails or a layout exists.
- `protection_native_uninstall` `{ reason }` → from a protected session: requests the service-OS undo (§4) and restarts; the
  dashboard then sees the device check in from the service OS (agent re-enabled by the helper) as unprotected.
- `protection_native_boot_once` `{ target: "service-os" }` → one-time recovery boot (engine `BootOnceAsync`).

## 4. Service-OS helper

A small scheduled task (SYSTEM, at startup) installed in the physical Windows during convert: if
`\DMSNative\pending-service-op.json` exists it performs the operation (`undo` → `dmsfreeze vhdx provision --undo`, re-enable the
agent, restart into the original Windows; `rebuild`/`rollback` later), records the outcome in `\DMSNative\persist\service-op-result.json`
(read by the engine and reported), and deletes the request. With no request it does nothing, so a manual boot into the service OS is
an ordinary recovery boot.

## 5. Dashboard

Device page → **"Install DMS Native Protection"**: runs the preflight job and shows the checks; **Convert** is enabled only when it
passes, needs `protection.manage` and the admin's own password (since 0.9.5; recorded as an approval in their name), shows live progress from the events, and
then the device appears as protected after its restart. Also: **Uninstall DMS Native Protection** (approval), **Recovery boot (once)**.
Fleet: the same for a group with a stagger, preflight first, conversions limited to N at a time.

## 6. Safety rules

Preflight must pass; BitLocker is never turned off silently; nothing destructive happens to the original Windows (it stays bootable as
the service OS); every step is resumable or undoable; real devices only after owner approval; the first real device should be a spare
lab PC with a full disk image backup.
