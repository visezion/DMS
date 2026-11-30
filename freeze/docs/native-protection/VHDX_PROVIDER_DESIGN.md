# DMS Native Protection Provider (`vhdx`) - design, state machine and power-loss analysis

Status: implemented behind interfaces and verified over fakes only (`VhdxProviderTests`). The real calls (bcdedit, VirtDisk differencing, diskpart,
PowerShell boot facts, junctions to a volume GUID path) were never run on a development host and are for the lab VM (section 8).
Mechanism proven in the lab (Windows 11 Pro 26300, native boot, Secure Boot off): differencing child boot, child-of-child creation while the parent
chain is open read-only (diskpart, about 2 s), BCD switch of `device`/`osdevice`, restore of files, a registry key and a scheduled task, persistence
on the host volume, `VirtualDiskExpandOnMount = 4` required. Contract of the report: `VHDX_PROVIDER_CONTRACT.md`.

## 1. Layout and ownership

```
<host volume>\DMSNative\
    base\base-v1.vhdx, v2.vhdx, ...   baseline versions: a CHAIN (v2 is a child of v1 ...). Never booted read-write in production.
    child-a.vhdx, child-b.vhdx        frozen children of the current version (one runs, the other is the prepared next one)
    thaw.vhdx                         T, the thaw child (persistent while thawed)
    transition.vhdx                   R, the refreeze helper (disposable)
    control.a.json / control.b.json   control: two alternating slots, header line (format, sequence, length, SHA-256) + JSON payload
    persist\freeze\..., persist\agent\...   engine and agent state (junction targets), never inside the chain
```

BCD entries (created by copying the original loader entry, ids kept in control): `frozen`, `thaw`, `transition`. The original entry is untouched
and is the manual fallback.

Principles:
1. **Control is the intent; the BCD is converged to it** (`ConvergeAsync`), never the other way round. Control is written before the BCD changes.
2. Every step is idempotent and re-enters from the persisted facts (files present, control, BCD), so a power loss anywhere resumes at the next engine start.
3. **The running disk and its ancestors are never deleted, moved or recreated.** Rotation always works on the OTHER child; the second refreeze step runs in R, where T is closed.
4. An entry or the default is **never pointed at a file that does not exist** (a missing target is reported, the BCD is left alone).
5. Entries are compared by FILE NAME inside DMSNative, never by path or drive letter (lab facts 6 and 7); the BCD drive letter written is the host volume's letter as the running system sees it, resolved at write time; files are addressed by volume GUID path.
6. Protection is never claimed without readback: `FilterCurrent` comes from the disk Windows runs from, `FilterNext` from the BCD default entry; both are `null` when unreadable.

## 2. States

Session (from the running disk): `frozen` (child-a/child-b), `thawed` (thaw), `transition` (R, disposable, counted as protected: it is discarded), `base` (baseline booted directly: critical, no arming possible, lab fact 4), `other` (not a DMSNative VHDX: `native_boot_not_active`).
Phase (control): `idle`, `thaw_pending`, `thawed`, `refreeze_pending`.

```mermaid
stateDiagram-v2
    [*] --> Frozen_X: provisioned (child X of version N)
    Frozen_X --> Frozen_X: boot / start: recreate the OTHER child of N,\npoint frozen entry at it (rotation)
    Frozen_X --> ThawPending: thaw: create T (child of N),\ncontrol phase=thaw_pending, default=thaw entry
    ThawPending --> Frozen_X: frozen request (cancel): delete T at next frozen start
    ThawPending --> Thawed: restart (boot T)
    Thawed --> Thawed: thawed restarts (T kept)
    Thawed --> RefreezePending: refreeze step 1 (in T): create R (child of N),\ncontrol phase=refreeze_pending, default=transition entry
    RefreezePending --> Thawed: thaw request before the restart
    RefreezePending --> Transition_R: restart (boot R)
    Transition_R --> Transition_R: step 2 (at start): promote T -> v(N+1),\ncreate child-a of v(N+1), frozen entry, default=frozen, phase=idle
    Transition_R --> Frozen_X: restart (boot child of v(N+1)); R deleted at start
    Thawed --> Frozen_X: discard: create frozen child of N, delete T at next frozen start
    Frozen_X --> Frozen_X: rollback to version k: child of k, control.current=k, restart
```

Mode requests (engine `set_mode`, maintenance): `frozen` / `thawed` / `thawed_restarts N` / maintenance map to the transitions above. The countdown
of `thawed_restarts` is the ENGINE's (it decrements at each boot and calls `frozen` at zero); the provider stores the count for the report and keeps T.
Restart hook: `IProtectionProvider.MaintainAsync` returns a reason when a restart is needed now (after step 2, or when the host volume is critically
low in a frozen session); the engine records an immediate restart intent that goes through `ExecuteRestartAsync`, so the reboot-loop guard applies.

## 3. Operations in detail

**Frozen session start (FIRST thing, `OnEngineStartAsync`).** If the frozen entry already points at an existing, correctly parented OTHER child: nothing
(service restart). Otherwise delete the other child, `CreateDifferencing(other, current version)`, verify it exists, write control (`frozen_child = other`),
point the frozen entry at it, make sure the default is the frozen entry. Stale `thaw.vhdx` (after discard) and `transition.vhdx` are deleted in an idle frozen session.

**Thaw.** From a frozen child: readiness (native boot, edition, host space), ensure the three entries, create T as a child of the current version (allowed: the
version is open read-only), control `mode=thawed, phase=thaw_pending`, point the thaw entry at T, default = thaw entry. T that was requested before but never
booted is reused. At T's first start `thaw_pending` becomes `thawed`.

**Refreeze step 1 (in T).** Prepare the baseline (ExpandOnMount = 4, state junctions, entries - they travel into the new version), readiness, create R (child
of the current version), control `phase=refreeze_pending`, transition entry -> R, default = transition entry.

**Refreeze step 2 (at start in R; retried by the upkeep until it succeeds).** (a) write `promoting_to = max(version)+1` to control; move `thaw.vhdx` to
`base\v<N+1>.vhdx` (T is closed); record identifier, length, last write; control `current_version = N+1, promoting_to = null` in ONE write. (b) delete
child-b, create child-a with the new version as parent. (c) control `phase=idle, frozen_child=a`, prune versions; converge the BCD (frozen entry -> child-a, default = frozen).
Then `MaintainAsync` asks for the restart into the new frozen child; R is deleted at that start.

**Discard / maintenance rollback.** From T: create a frozen child of the current version (T's parent is open read-only), control `phase=idle, delete_thaw`,
converge; T is deleted at the next frozen start. From a frozen session with a pending thaw: same without a new child.

**Baseline rollback to version k** (frozen session, `phase=idle`, k within `keep_versions`): create a child of k in the other slot, control `current_version = k`,
converge, restart. Versions above k become an abandoned branch.

**Retention.** `keep_versions` (1-5) = rollback targets: the first K of the current chain plus the newest K versions overall. Versions that are neither
ancestors of those nor within the newest K are deleted at the next promotion (abandoned branches). **Ancestors of the current version are never deleted:
they are the chain.** Consolidation (a flattened copy of the top chain into a new base while frozen, then children of it) is a TODO; the report gives
`chain_depth` and `consolidation_recommended` (from depth 8) so the dashboard can show it.

**Tamper (upkeep, at start and every 3 minutes).** Expected default and entry devices are derived from control; any difference (including a foreign
`bootsequence`) is repaired with readback and reported as `boot_configuration_tampered` (critical while present or if the repair failed, a warning for 24 h after a
successful repair). **Integrity.** Versions are sealed (VirtDisk identifier, length, last write) the first time the upkeep runs while the baseline is closed;
a changed size, timestamp or identifier, or a missing file, is `baseline_integrity_failed` (critical). **Exhaustion.** Host free space below `critical_free_mb`:
`host_volume_low_space` critical; in a frozen session the upkeep asks for a restart (the session is discarded); `SafeRestartAsync` schedules it with delay 0.

**Engine and agent state.** `VhdxStateLinks` makes the engine's four directories and the agent state junctions into `\DMSNative\persist\...` (target = volume GUID
path). It runs in the service bootstrap (before anything opens a file) and in the prepare step, only in a session whose writes persist (thawed/base).
A directory that cannot be renamed because a file is open stays as it is and the readiness check `state_durable` blocks freezing.

## 4. Readiness (blocking unless noted)

`native_boot`, `edition` (not Home), `layout` (control not corrupt), `expand_on_mount` (= 4), `host_space` (>= critical; below warning is a note), `hibernation` (off; unknown = note),
`bitlocker_host` (off; unknown = note), `boot_entries` (exist; created on prepare), `state_durable` (junctions in place). In a thawed session `expand_on_mount`, `state_durable`, `boot_entries`,
`layout` are PREPARED by the configure call instead of blocking the preflight. A baseline booted directly can be prepared but never armed (`baseline_booted_directly`).

## 5. Power-loss analysis

Counted steps in the fake world: every file delete/move/write, disk creation and BCD write. `Power_loss_at_every_step_*` crashes before EACH step of the sequence and then
boots, lets the engine repeat its request, and follows restarts to the end; the invariants asserted are: the machine boots, no thaw change is lost, no frozen-session
change survives, the final state is frozen on a child of the promoted version, no file of the running chain was touched.

### 5.1 Frozen rotation (start of a frozen session on child X)
| Loss after | State | Next boot |
|---|---|---|
| boot, before any step | frozen entry -> X (the child that just ran) | boots X again: **dirty**, rotation runs at that start. This is the documented window: a few seconds of early boot, while the service starts. |
| other child deleted | other missing, entry -> X | boots X (dirty), rotates |
| other child created | control still names X | entry -> X: boots X (dirty), recreates the other |
| control written (`frozen_child = other`) | control says other, entry -> X | the upkeep converges the entry to other; if power is lost first, boots X (dirty) |
| frozen entry -> other | consistent | boots the other: **clean** |

### 5.2 Thaw
| Loss after | Next boot |
|---|---|
| T created, control not written | frozen child (default unchanged); stale T is recreated by the next thaw |
| control `thaw_pending` | the upkeep converges the thaw entry and default; if lost first, frozen child |
| thaw entry -> T | frozen child |
| default = thaw entry | boots T |

### 5.3 Refreeze step 1 (in T)
| Loss after | Next boot |
|---|---|
| R created | T (default still thaw); step 1 is repeated, R recreated |
| control `refreeze_pending` | T; the upkeep converges transition entry and default (control wins), then the restart is the user's/engine's |
| transition entry -> R | T (default unchanged) |
| default = transition entry | R: step 2 runs |

### 5.4 Refreeze step 2 (in R)
| Loss after | Next boot (always R: default = transition entry until the end) |
|---|---|
| `promoting_to` written | R: step 2 resumes with the same number |
| T moved to `v<N+1>` | R: T is gone but `promoting_to` is set and the file exists: seal, add version, continue |
| control `current_version = N+1` | R: nothing to promote; child creation continues |
| child-b deleted / child-a created | R: both are recreated (parent = the new version) |
| control `phase=idle` | R (default not yet changed): converge sets the frozen entry and default; the upkeep asks for the restart |
| frozen entry -> child-a | R: converge sets the default |
| default = frozen entry | boots the new frozen child; R deleted at its start |

The thaw is never lost: before the move it is in `thaw.vhdx`, after it in `v<N+1>.vhdx`, and the number is persisted before the move.
A failure of a step (no space, disk service error) is recorded in control (`last_rotation_error`), reported as `child_rotation_failed`, and retried by the upkeep.

### 5.5 Discard, rollback
Discard from T: frozen child of N created, control written, then BCD: any loss leaves default = thaw entry (boots T again, nothing lost) or the frozen entry (boots the new child). Rollback to k: child of k
created, control `current_version = k` written, then BCD; a loss before the control write boots the old chain; after it the upkeep converges to the child of k.

### 5.6 Control itself
Two slots, checksum, sequence: a torn write damages only the older generation (`Control_survives_a_torn_write...`). A corrupt control (no valid slot) refuses every change and never reinitialises silently.

## 6. What the engine does with the provider

`ConfigureNextSessionAsync(FilterEnabled, Mode, ThawRestarts)` -> the transitions above, always followed by the engine's readback (`ReadStateAsync`: `FilterNext` from the BCD). `PreflightProtectionAsync` runs
readiness first. `OnEngineStartAsync` = rotation / step 2. `MaintainAsync` (new, additive hook, called after start and by the verification loop) = tamper repair, sealing, integrity, exhaustion and restart needs.
`SupportsExclusions = false`; `CanPersistEngineData` = junction durable; `DurablePathsCurrent` feeds `StateDurability`. Not in `auto`.

## 7. Decisions recorded

- BCD through bcdedit (see `PROVIDER_CATALOG_AND_VHDX_PREP.md`); new entries are created by `/copy` of the original loader entry; the original entry is never modified.
- Child creation: VirtDisk v2 `ParentPath` first, diskpart (proven in the lab) as fallback; the report names the method that worked (`boot.create_method`).
- Versions form a chain; `keep_versions` limits rollback targets and prunes only abandoned branches. No consolidation yet.
- `transition` counts as protected in the report (it is discarded), so a refreeze never shows an unprotected gap in `effective_state`.
- A controlled restart after step 2 uses the engine's restart path with an `immediate` intent (new additive field `pending_restart.immediate`), so the loop guard still applies and "when nobody is signed in" is not required.
- Initial child creation from a baseline booted directly is impossible (lab fact 4); the first frozen child is produced by the conversion step (outside the engine) - the engine refuses with `baseline_booted_directly`.

## 8. To verify on the lab VM

1. `bcdedit /enum all /v` parsing on a real store (sections, `locate=custom:12000002` suffix, `{current}`), and on a non-English OS (element names).
2. `bcdedit /copy {current} /d ...` output yields the new GUID; `/set`, `/default`, `/bootsequence`, `/deletevalue {bootmgr} bootsequence`, `/delete` behave as coded; the copied entries start with the original's device.
3. VirtDisk `CreateVirtualDisk` v2 with `ParentPath` (and with `explicitParentType`) while the parent chain is open read-only; if it fails, the diskpart fallback is used and `create_method` says so. Partial child file left by a failed VirtDisk call (the fallback would then see "exists").
4. `Get-Disk | ? IsBoot` Location for the running child/thaw/transition disk, `Get-Volume` GUID path with `Test-Path ...\DMSNative`, the drive letter inside the VHDX OS.
5. Junction creation with a `\\?\Volume{guid}\DMSNative\persist\...` target (`mklink /J`), `IsJunction` target text normalisation (tail match), and the service bootstrap in a thawed/base session.
6. T promotion by `File.Move` from `\DMSNative\thaw.vhdx` to `\DMSNative\base\v2.vhdx` and creation of a child of it in R; boot of the chain v1 <- v2 <- child; parent timestamp/identifier acceptance after the move.
7. `GetVirtualDiskInformation` identifier/parent location decoding on a real disk (also while the disk is in the running chain).
8. Timings: rotation (about 2 s), refreeze total, boot with chain depth 3-8; consolidation decision.
9. Windows servicing that touches the BCD or the boot stack while thawed; the 3 minute tamper upkeep against a real `bcdedit` run time.
