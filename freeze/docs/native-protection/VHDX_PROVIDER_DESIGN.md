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
    base\v<N+1>.vhdx                  T, the thaw child, created DIRECTLY at its final path next to its parent (persistent while thawed); never moved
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
point the frozen entry at it, make sure the default is the frozen entry. The abandoned thaw file (`thaw_version` still set while the phase is `idle`: cancel or discard) and `transition.vhdx` are deleted in an idle frozen session.

**Thaw.** From a frozen child: readiness (native boot, edition, host space), ensure the three entries, create T as a child of the current version (allowed: the
version is open read-only), control `mode=thawed, phase=thaw_pending`, point the thaw entry at T, default = thaw entry. T that was requested before but never
booted is reused. At T's first start `thaw_pending` becomes `thawed`.

**Refreeze step 1 (in T).** Prepare the baseline (ExpandOnMount = 4, state junctions, entries - they travel into the new version), readiness, create R (child
of the current version), control `phase=refreeze_pending`, transition entry -> R, default = transition entry.

**Refreeze step 2 (at start in R; retried by the upkeep until it succeeds).** (a) PROMOTION IS A CONTROL CHANGE ONLY (0.4.2): T was created at
`base\v<N+1>.vhdx` (its number is `thaw_version` in control) and is never moved; record identifier, length, last write; control `current_version = N+1, thaw_version = null` in ONE write. (b) delete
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
| (nothing to resume before the control write) | R: step 2 re-runs from `thaw_version` |
| control `current_version = N+1, thaw_version = null` (one write) | R: nothing to promote; child creation continues |
| control `current_version = N+1` | R: nothing to promote; child creation continues |
| child-b deleted / child-a created | R: both are recreated (parent = the new version) |
| control `phase=idle` | R (default not yet changed): converge sets the frozen entry and default; the upkeep asks for the restart |
| frozen entry -> child-a | R: converge sets the default |
| default = frozen entry | boots the new frozen child; R deleted at its start |

The thaw is never lost: it is in `base\v<N+1>.vhdx` from the moment it is created until the end, and the number is persisted with control the move.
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
6. T created at `\DMSNative\base\v2.vhdx` (no move) and creation of a child of it in R; boot of the chain v1 <- v2 <- child; parent timestamp/identifier acceptance after the move.
7. `GetVirtualDiskInformation` identifier/parent location decoding on a real disk (also while the disk is in the running chain).
8. Timings: rotation (about 2 s), refreeze total, boot with chain depth 3-8; consolidation decision.
9. Windows servicing that touches the BCD or the boot stack while thawed; the 3 minute tamper upkeep against a real `bcdedit` run time.

## 9. The layout is authoritative (0.4.1, lab finding)

While Windows runs from a DMS frozen child or R, the device IS frozen at the disk level, whatever the engine configuration says (the lab device was never configured, and its first
configure failed, yet every write was discarded at the restart). Therefore:

- `ProviderBehavior.AuthoritativeWhenAvailable` (catalog: `vhdx`). When the provider is available (Windows runs from a VHDX in `\DMSNative`), `ProviderSelector` returns it as the active
  provider for every operation and for the report, whether the configured preference is `auto`, `uwf`, `native` or `vhdx`. The agent's read-only probe applies the same rule.
- Effective state, `volumes[C:]`, `overlay`, `restart_required` and the `boot` object come from the vhdx readback: frozen child and transition = protected (`protected_current` true), thaw = unprotected,
  baseline booted directly = unprotected plus the critical finding `baseline_integrity_failed`. An unconfigured device therefore reports `protected`, `active_provider = "vhdx"`, `requested_mode = null`.
- A configured provider that conflicts (`uwf`, `native`) is not acted on (uwf and native never run under the layout; the engine's mode changes go to vhdx) and is reported as the warning
  `provider_conflict` ("fix the configuration").
- Agent guards (`SystemVolumeChangesDiscarded` from `volumes[C:].protected_current`) are therefore correct without any configuration.

## 10. Engine and software updates under vhdx

- **Frozen or transition session: refused.** An install of the engine (or of any software) would be discarded at the restart. The agent's `protection_engine_install` job refuses with `state_conflict`
  ("thaw the device (protection_set_mode thawed with a restart), install, then freeze it again"); the message now says that, with the vhdx provider, an installation made in the thawed session becomes
  part of the next baseline at refreeze.
- **Thaw session: allowed.** The install lands in T and is promoted to the next baseline version by the two step refreeze; the engine upgrade restarts the service, the control record and BCD are untouched.
- Because the engine's data lives on the host volume behind junctions, an engine upgrade keeps its state; the engine binaries themselves live in the baseline and are versioned with it (rollback to an older
  version also rolls the engine back).

## 11. Exclusions with a provider that has none

`SupportsExclusions = false` providers (native, vhdx) still go through the exclusion planner: it validates the configured paths (deny-list, strict junction rules), creates the engine's directories and
refuses explicit exclusions on a protected volume (they cannot be honoured). Engine-required entries and the built-in presets are engine-defined and skip only the user-path junction check
(`ExclusionPolicy.ValidateEngineDefinedFile`), because the vhdx provider turns `C:\ProgramData\DMS\Freeze\*` and `Agent\state` into junctions on purpose. A preset directory that the provider keeps
durable (`CanPersistEngineData`: a junction into the host volume) is not reported as volatile. Decision: keep building the entries (needed for the validation and the directories); they are never a reason to refuse.

## 12. A VHDX that is part of a chain is never moved or renamed (0.4.2, lab finding)

0.4.0/0.4.1 created the thaw child as `\DMSNative\thaw.vhdx` and MOVED it to `base\v2.vhdx` at promotion. Windows then did not boot the new frozen child (it stayed at 4 MB and the VM looped at
the boot menu), although attaching the chain from the service OS worked: the boot path resolves a child's parent through the RELATIVE parent locator written at creation (`\DMSNative\thaw.vhdx` ->
`.\base\base-v1.vhdx`), which is wrong after the file moved; a running OS finds it through the absolute volume path. A fresh two-level chain created without any move (`base\exp-mid.vhdx`, `\DMSNative\exp-leaf.vhdx`) boots.

Rules (code and tests):
- The thaw child is created directly at its final path `base\v<N+1>.vhdx`, in the same folder as its parent (`ThawVersion` in control; the thaw entry's `device`/`osdevice` are set to that path at thaw time).
- Promotion at refreeze only adds the version to control (identifier, length, last write sealed) and clears `thaw_version`. No file operation.
- Discard or a cancelled thaw: `thaw_version` stays while the phase is `idle`; the file is deleted at the next frozen start (a leaf is deleted, never renamed).
- Rollback creates new children (never renames), retention and pruning delete leaves of abandoned branches, consolidation (TODO) must write a NEW base file and create new children of it.
- The provisioning moves the base into the layout only while it has no children and no parent (preconditions refuse otherwise).
- The fake world fails any move or rename of a disk that has a parent or a child and counts the attempts (`ChainMoves`, asserted 0 in the life-cycle tests).
- While thawed the running disk is `base\v<N+1>.vhdx`; the slot is `thaw` because the control record names that version (a `base\*.vhdx` that is not `thaw_version` is a baseline booted directly).

## 13. Who owns control, and the baseline booted directly (0.4.3, lab finding)

- **Control belongs to the provisioning.** `dmsfreeze vhdx provision` writes it fresh (mode frozen, phase idle, version 1 = the sealed base, the entry ids it created or adopted) as the last step before the default
  is set; the engine only maintains it afterwards (thaw, refreeze, rotation, rollback). Provisioning never accepts a record that does not match its own entry ids and base: a mismatch is saved as
  `control.prev.json` and replaced; a record with history (more than version 1) stops the run.
- **A baseline booted directly is only reported.** `ObserveAsync` marks the slot `base`; start, upkeep, `set_mode` and the state-link bootstrap do nothing there (no control, no BCD, no registry, no files);
  `set_mode frozen` is refused with `baseline_booted_directly`, `set_mode thawed` is a no-op success. The report shows `boot.booted_from = base`, unprotected, plus the critical finding `baseline_integrity_failed`.
  The engine may be installed into the baseline in this state (the provisioning stage); nothing it does changes the layout.
- **Entries.** `EnsureEntries`: ids that control names and the store has are untouched; a role without a valid id is adopted from an existing entry whose description is
  `DMS Native Protection (frozen|thaw|transition)`; only a role with neither is copied, from `BootEntryLocator.ResolveLoaderSource` (explicit, remembered, `{current}`, default, the single physical Windows
  loader that is not a DMS entry; case-insensitive path; works inside the VHDX OS where `{current}` is a DMS entry and the service OS entry has `osdevice=partition=E:`).
- **Tamper note.** The repaired-tamper problem is a warning ("repaired at <time>"), kept 24 h; it is critical only while the BCD differs from control or a repair failed.

## 14. Hardening for students (0.4.4)

- Menu: `ConvergeAsync` sets `displayorder = [expected default]` and timeout 0 after the default is switched (only when the default's disk file exists, never hiding the last bootable entry); `Analyse` reports the
  drift. Power loss between the default switch and the menu update is harmless: the default entry boots (timeout 0) and the next upkeep repairs the menu.
- Boot once: `BootOnceAsync` writes a boot sequence naming `control.entry_original`; `BootSequenceAllowed` accepts the three engine entries and the original entry.
- Hiding: `NoDrives` is written in the thaw session (start of the thaw session and refreeze step 1), because the registry of a frozen session is discarded. Letter-free hiding was not chosen (the page file and the BCD
  use the host letter; removing it is unverified). The ACL lock is not session dependent: the host volume is not reverted.
- None of this is applied while the baseline is booted directly (rule of section 13).

## Host-exhaustion guard (engine 0.5.1)

**Incident (lab, real).** A thaw session (baseline v3, host volume E:, a 78 GB disk) ran Windows Update: a .NET cumulative update, a Defender platform update and 2 GB of `SoftwareDistribution`. The thaw child
grew and the host volume went from 8.5 GB to 119 MB free in about an hour; Windows then hung and the VMware Tools heartbeat was lost. The refreeze had been refused correctly (8.5 GB < the 10240 MB critical level),
but a restart does not free space in a thaw (its writes persist), so `RestartReason` only restarts frozen children, and **nothing protected a thaw or maintenance session**.

**Design.** `VhdxHostGuard` runs at every upkeep (the engine's verification loop) in every session of the layout (not in a directly booted baseline or the service OS). Three independent measures:

1. *Reserve* `\DMSNative\reserve.bin`: `host_space.reserve_mb` (default 4096, 0 = off). Created while free stays at least the warning level (so: free >= warning + reserve), with `FileStream.SetLength` - the clusters are
   taken, nothing is written, no `SetFileValidData` privilege. Below the critical level, in any session, it is deleted immediately: the space buys time for a discard, a refreeze or the user (critical event
   `host_volume_reserve_released`, once per episode); it comes back only at free >= warning + reserve. The reserve is never counted as free (it occupies the space the volume reports as used) and is reported as
   `details.host_space.reserve_mb_present`.
2. *Update pause* in a session that persists its writes (thaw, maintenance, transition), below the warning level: Windows Update is paused for 24 hours with the documented `HKLM\SOFTWARE\Microsoft\WindowsUpdate\UX\Settings`
   Pause* values and `HKLM\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate\AU\NoAutoUpdate = 1`; `wuauserv`, `BITS` and `UsoSvc` are stopped best effort (they restart on a trigger, the pause is what holds). Every
   previous value is recorded in `\DMSNative\persist\wu-pause.json` first and restored exactly when the space recovers and **before the refreeze's baseline preparation** (the thaw child becomes the next baseline, so a leftover
   pause would be baked into it). Warning event `maintenance_updates_paused` (plain language, once per episode); below the critical level also critical `host_volume_low_space` with "refreeze or discard maintenance now;
   an update in maintenance can fill the disk".
3. *Admission*: a thaw / maintenance session starts only with at least the **warning** level free (not just the critical level): maintenance sessions grow. Refreeze below the critical level stays refused (its
   child and the promoted version need room). **Discard of the thaw is allowed at any free level**; if its new frozen child cannot be created the reserve is released and the creation retried once.

*Limits.* The guard cannot stop a process that writes faster than the upkeep interval (the verification loop, seconds to minutes); the reserve is the margin for that. Pausing updates does not stop other writers
(installers, a user copying files); a thaw session on a small host volume stays dangerous: size the host volume for the baseline plus child growth, and keep thaw sessions short. The policy values (`warning_free_mb`,
`critical_free_mb`, `reserve_mb`) reach the provider through `configure` (0.4.5/0.5.0); the lab needs lower thresholds for its small disks.

## 15. Version skew in the refreeze (0.5.2, lab finding)

A refreeze runs engines of two versions on purpose. Step 1 runs in the thaw session (the engine installed in maintenance, say 0.5.1). It creates `transition.vhdx` as a differencing child of the CURRENT version
(a child of the read-write thaw disk cannot be made), so the transition session runs the engine that is inside the OLD version (0.4.3 in the lab). That old engine performs step 2 (promote the thaw child to the next
version, create the new frozen child, set the default to the frozen entry) and knows nothing newer than itself. **Everything step 1 leaves behind must therefore be safe for the oldest engine that can be in the
previous version.** Whatever a newer release adds to the boot configuration (here the display order hardening of 0.4.4), the next release must assume that an older engine finishes the refreeze without it. The same
holds for the first frozen session after the promotion: its engine is the new one again and cleans up (the order is reduced to the frozen entry alone).

## 16. The default and the display order are one operation (0.5.2)

With `timeout 0` the boot manager boots the `default`, but only if it is in `displayorder`; when it is not, it boots the FIRST entry of `displayorder`. Setting the default alone, or the order alone, can therefore
leave a configuration that boots the wrong entry. `BootDefaultOrder.SetAsync` is the only code that changes the default: (1) widen the order (old order + old default + new default), (2) set the default, (3) set the
final order (new default first). Each write leaves a bootable configuration, so a power loss between them is harmless. Users: rotation, `set_mode`, thaw, refreeze (step 1 final order [transition, frozen]), discard,
rollback, the tamper repair, provisioning and `--undo` (which keeps the restored default in the restored order). The fake BCD records every write that leaves the default outside a non-empty order, and the lifecycle tests
assert there is none. The expected order is `[next entry]` everywhere except refreeze step 1.

## 17. Refreeze boot-loop guard (0.5.2)

The transition session asks for a restart ("refreeze: start the new frozen session") when its step 2 is done. If the machine boots the transition session again anyway, restarting again cannot help. The guard
counts the boots of the transition session per control state (`v<current version>-<frozen child>`, once per boot, persisted in `persist\refreeze-loop.json`). After 2 restarts it: stops asking; repairs default and display
order itself; raises the critical error and event `refreeze_boot_loop` ("The refreeze restarted this computer N times and it still started the transition session ..."); restarts once more only when the repair worked; when
it did not, it stays quiet for good and the message names the recovery (`dmsfreeze vhdx boot-once service-os`, or set the default entry to the frozen entry by hand). The record is deleted when a frozen session runs.
It is a safety net: the display order of step 1 (section 15) is what prevents the loop; the guard bounds the damage of any other cause.

## 18. The generic restart-loop guard and the refreeze (0.5.3, lab finding)

The engine limits itself to 4 restarts it schedules in 60 minutes (a runaway engine must not reboot a PC forever). Lab: after several maintenance operations in the same hour the guard was full, and the transition
session's single restart into the new frozen session was held back: the PC stayed in the transition session. The refreeze completion is a restart the PC cannot do without, and it is already bounded by its own
guard (section 17: 2 restarts per control state, plus one after a repair), so it is **exempt** from the generic guard and does not use up its budget. The generic guard counts only restarts the engine scheduled
itself (not user or OS restarts, not an agent `power_action`, not forced or exempt ones). A restart that is held back is never silent: `details.pending_restart {reason, blocked_by, since}` and the warning
`restart_pending` ("The PC must restart to finish ...") stay in the report until the machine restarts, so the dashboard can show "Waiting for restart" and offer "Restart now".
