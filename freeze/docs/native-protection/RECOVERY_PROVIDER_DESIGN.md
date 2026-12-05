# DMS Recovery Provider (`recovery`): WinPE re-image recovery — design (draft v0)

Status: **experimental, lab only, unverified on real hardware.** Written 2026-12-01 for engine 0.6.0-preview. Implements decision **D5** of `docs/strategy/DMS_STRATEGIC_ASSESSMENT.md`:
DMS Native Protection (`vhdx`) stays the primary reboot-to-restore engine for lab PCs; this provider adds a re-image path for (a) devices that must keep BitLocker (slower restore: a baseline image is
re-applied) and (b) emergency recovery of an unbootable PC, including a broken VHDX layout. It is **not production-ready**, nothing in it has run against a real BCD, DISM or `manage-bde`
(the engine code runs over fakes: `RecoveryProviderTests`), and the numbers that matter (restore time, WinPE boot time, size) are **to be measured** (lab plan: `RECOVERY_LAB_PLAN.md`).
Wire contract: `RECOVERY_PROVIDER_CONTRACT.md`. Background: `docs/strategy/research/06-endpoint-protection-strategy.md` (sections 4.3, 7), `08-licence-verification.md` (ADK/WinPE row).

Evidence labels: **[FACT]** = read on a Microsoft Learn page during this pass (URL given); **[INF]** = inference or general knowledge not confirmed on a page in this pass, with the lab experiment that settles it;
**[LAB]** = observed on the DMS lab VM by an earlier DMS document.

## 1. Goal, scope, non-goals

- **Goal:** put a PC back to a known baseline by booting a small recovery OS (WinPE) outside the running Windows and applying a baseline image to the Windows volume, triggered from the dashboard or the console, with no
  certificate and no driver of ours, and with Secure Boot on.
- **Roles:** (1) *Engine 2* for BitLocker-required devices: slower than the VHDX engine because it re-applies an image, but the volume can stay encrypted. (2) *Disaster recovery for Engine 1*: the vhdx provider has no
  recovery path when `child-*.vhdx`, the BCD or the chain is corrupt (open gap in `ARCHITECTURE_COMPARISON.md`). (3) *Post-tamper reset*.
- **Not in scope of this release:** FFU images, network (PXE/SMB) recovery, a hidden recovery partition, an authenticated WinPE shell, automatic restart at the engine level, the dashboard/backend/agent work
  (the contract lists it), key escrow for BitLocker recovery passwords (section 8), and coordination with the vhdx upkeep (section 14, item 1).
- **Never shipped by DMS:** WinPE, the ADK, `winpe.wim`, `boot.sdi`, DISM from the ADK. See section 10.

## 2. Architecture options and decision

| Option | What | For | Against | Verdict |
|---|---|---|---|---|
| **A. Customised WinRE** (`winre.wim` + `reagentc`) | Add the DMS runner to the Microsoft recovery image already on the disk | Already present, already trusted by Windows, Microsoft documents customising it (`customize-windows-re`, cited in research 06). Default WinRE contains WinPE-WMI, WinPE-SecureStartup, WinPE-Scripting, WinPE-Setup, WinPE-WDS-Tools, WinPE-EnhancedStorage, WinPE-Rejuv, WinPE-SRT **[FACT]** | It does **not** contain WinPE-NetFX, WinPE-PowerShell, WinPE-StorageWMI or WinPE-DismCmdlets **[FACT]** (cmd/DISM only unless we add them). Servicing may replace or re-register `winre.wim` (**E8**). Whether a modified WinRE still auto-unlocks BitLocker is unproven (**E7**). The recovery partition is often small. Touches an OS component. | Not chosen for v1. Re-evaluate after E7/E8. |
| **B. Separate WinPE on a one-time BCD ramdisk entry, files in a host-volume folder `\DMSRecovery\winpe\`** | Customer builds `boot.wim` + `boot.sdi`; the engine creates a hidden `osloader` entry with `device ramdisk=[C:]\DMSRecovery\winpe\boot.wim,{ramdiskoptions}` and arms it with `bcdedit /bootsequence` | No repartitioning. Fully under DMS control, independent of Windows servicing. Boots with the system's own Microsoft-signed boot manager (section 3). Same code path whether the entry is armed by the engine or by hand | The folder lives on the host volume: a local administrator or an offline attacker can modify it (section 11). WinPE must fit in RAM as a ramdisk (contiguous memory for the whole WIM, 512 MB minimum for base WinPE) **[FACT, winpe-intro]** | **Chosen for v1.** |
| **C. Hidden recovery partition** | Same WinPE on its own GPT partition (no letter) | Harder to tamper with (not a mounted volume), survives a purge of C: | Needs a repartition (shrink C:), a risky operation on a PC that has data; more moving parts | Phase 2. The code is the same (`RecoveryPaths` decides the location). |
| **D. USB / ISO media** | `MakeWinPEMedia /UFD` or `/ISO` from the same working files | The only way to start recovery when the PC cannot boot and the menu is hidden; works with the firmware boot menu | Physical presence; a USB stick is itself a bypass if the firmware allows it | **Required complement** for emergency recovery. v1 documents the procedure (lab plan step 8); `build-winpe` does not emit media yet. |
| **E. Network (PXE/SMB)** | WinPE from the network, image from a share | Central | Under Secure Boot a PXE client needs a firmware-trusted loader: the free route is to serve Microsoft's own signed boot manager + BCD + `boot.wim` (research 06 section 7) **[INF]**; school networks often block PXE/DHCP options; credentials for the share | Phase 3. |

**Decision:** B for v1, with D as the emergency complement; C and A are re-evaluated after E7/E8. The recovery runner works unchanged for all of them, because it finds its host volume by scanning for
`\DMSRecovery\pending-op.json`.

### 2.1 Runner inside WinPE: PowerShell script (chosen) vs .NET

- WinPE has no .NET (Core) and WinPE-NetFX is "a subset of the .NET Framework 4.5 designed for client applications", with several features missing or reduced **[FACT, optional components reference]**.
- **PowerShell script (chosen):** WinPE-PowerShell is supported (no remoting, no ISE, no PowerShell 2.0) and needs WinPE-WMI, then WinPE-NetFX, then WinPE-Scripting installed first **[FACT]**. A script is auditable text,
  its SHA-256 is recorded in the WinPE manifest, there is no extra toolchain, and the heavy lifting is done by DISM, robocopy and manage-bde anyway. Cost: a bigger WinPE (NetFX, PowerShell, WMI, StorageWMI, DismCmdlets,
  SecureStartup) and a slower start (**to be measured**).
- **.NET Framework console app (net48):** possible on WinPE-NetFX, but a second toolchain and a language the rest of Freeze does not use. Rejected for v1.
- **Native AOT .NET 8 exe:** attractive (one file, same language as the engine, no NetFX/PowerShell in the image) but unproven: AOT needs the C++ build tooling on the build host, and whether a self-contained AOT exe runs on WinPE's reduced API set is **[INF]** unverified. Reconsider once the runner's logic is stable; the `pending-op.json` / `result.json` contract (section 9) does not change.
- Template: `freeze/recovery/winpe/dms-recovery-runner.ps1` (header: "LAB ONLY. UNVERIFIED"). Parses clean; has never been run.

## 3. How a recovery boot is triggered, and why it works under Secure Boot

1. **Entry:** `BcdEditRecoveryEntryWriter` creates (or repairs) `{ramdiskoptions}` (`ramdisksdidevice partition=C:`, `ramdisksdipath \DMSRecovery\winpe\boot.sdi`) and an OS loader described
   `DMS Recovery (WinPE)` with `device`/`osdevice` = `ramdisk=[C:]\DMSRecovery\winpe\boot.wim,{ramdiskoptions}`, `path \windows\system32\winload.efi`, `systemroot \windows`, `winpe yes`, `detecthal yes`,
   removes it from `displayorder` (it is never shown), and reads the device back. **[INF]**: the element names follow the commonly documented WinPE ramdisk recipe; the exact bcdedit spelling is what **E6** proves.
2. **Arm:** `bcdedit /bootsequence {entry}` through the existing `IBootConfigurationStore.SetBootSequenceAsync` (with its own read-back). **[FACT]** Microsoft: `/bootsequence` "specifies a one-time display order to be used for the next boot ... Afterwards, the computer reverts to the original display order"; a normal shutdown and reboot is needed to flush BCD changes (`bcdedit-command-line-options`). The default entry and the menu (timeout 0, display order only the default, set by the vhdx hardening) are **not** touched. The entry is consumed by the boot: a failed WinPE does not loop.
3. **Secure Boot [INF, E6]:** the firmware validates the boot manager already on the ESP (Microsoft-signed, the system's own); the boot manager validates `winload.efi` of the entry it starts, which here comes from the WinPE image built from the ADK, i.e. Microsoft-signed as well. Secure Boot validates the **boot components, not the contents of `boot.wim`** (the research 06 inference, same property that makes a plain USB WinPE boot with Secure Boot on). So no DMS certificate is needed and Secure Boot is never weakened; and the same property means **the WIM content is not protected by Secure Boot** (section 11).
   - Revocations matter **[FACT]**: the ADK pages warn to "choose the correct boot media based on the target device's revocation state for Windows UEFI 2011 CA signed boot managers" (KB5025885) and to use ADK 10.1.26100.2454 (December 2024) or later with `MakeWinPEMedia ... /bootex` for the *Windows UEFI 2023 CA* signed media. For a ramdisk entry the boot manager is the one on the ESP, and the WinPE's `winload.efi` has to be acceptable to it (revoked/older-SVN loaders are refused). So the WinPE **must be rebuilt with a current ADK + WinPE add-on and the current updates** whenever the PCs' boot manager generation changes; `build-winpe` records the ADK path, `winpe-manifest.json` the build time. Whether a revoked-generation WinPE is refused (and what the error looks like) is part of **E6**.
4. **Emergency triggers when Windows will not boot (the menu is hidden, so nobody can select the entry):**
   (a) USB/ISO built from the same `boot.wim` (option D) from the firmware boot menu. Its runner finds the pending request on the disk and can finish an interrupted re-image.
   (b) **[INF, E6b]** point the OS loaders' `recoverysequence` at the DMS entry so that the boot manager's automatic recovery after repeated boot failures starts it (the mechanism that starts WinRE today). Not implemented; the design is one `bcdedit /set {loader} recoverysequence {entry}` per loader plus `recoveryenabled yes`, and it must be coordinated with the vhdx BCD hardening.
   (c) from a working service OS: `dmsfreeze vhdx boot-once service-os`, then `dmsfreeze recovery boot-once`.

## 4. What the engine does (v0 skeleton)

`RecoveryManager` (Core, `Providers/Recovery`) over interfaces (`IRecoveryHost`, `IBootConfigurationStore`, `IRecoveryBootEntryWriter`, `IBitLockerController`, `ISystemInfo`, `IProcessRunner`, `IShadowCopyService`, `IImagingService`):

- **`preflight`** (read only): windows, elevated, UEFI (BIOS blocks: the entry loads `winload.efi`), Secure Boot (info), host volume NTFS/fixed, free space for the WinPE build and for a capture
  (**provisional** thresholds in `RecoveryOptions`: 2048 MB reserve; the capture check compares free space with used space as an upper bound because the WIM compression ratio is *to be measured*), ADK + add-on parts present,
  WinPE present and its SHA-256 equals `winpe-manifest.json`, at least one baseline and its SHA-256 equals its manifest, BitLocker state of the host volume. Each operation lists the checks that block it.
- **`build-winpe`:** section 10.
- **`capture <id>`** (plan = `--dry-run`): VSS snapshot of the volume (`IShadowCopyService`) -> DISM `/Capture-Image` through the same `IImagingService` the vhdx `convert` uses, excluding `\DMSNative`, `\DMSRecovery`, page/hibernation/swap files
  (the DISM exclusion list now also names `\DMSRecovery`) -> SHA-256 -> `baseline-<id>.json` manifest. Never overwrites an existing id. A failed capture deletes the partial image and always deletes the snapshot.
  Capture from a *thawed/physical* Windows only (a frozen VHDX session would capture the guest, not the host).
- **`reimage`** (plan = `--dry-run`): preflight must allow it -> the named (default newest) baseline is verified against its manifest -> BitLocker rule (section 8) -> existing request refused (`operation_pending`) -> ensure the entry ->
  write `pending-op.json` (with a random nonce) -> suspend BitLocker for one reboot **if needed** -> arm the one-time boot, reading it back. **Any failure after the pending file is written undoes it** (pending file deleted, BitLocker resumed if
  this request suspended it) so nothing stays half armed. The engine never restarts the PC itself in this release: `RestartRequired = true`; the caller (console: `dmsfreeze restart`; dashboard: the existing restart path) restarts.
- **`boot-once`:** same without an image: verified WinPE only, `op: boot_once`, no BitLocker action; the runner stops at a WinPE command prompt.
- **`cancel`:** clears the boot sequence **only when it names the recovery entry** (a foreign one, such as the vhdx `service-os` one-time boot, is left alone), deletes the request, resumes BitLocker if this request suspended it.
- **`status`:** pending request, whether the one-time boot is armed, last runner result, baselines, WinPE manifest, entry id, BitLocker, problems (a request pending but not armed and no result = "consumed or died"; a failed result).
- **Provider** `recovery` (replaces the stub in the composition for the real data root; the stub remains for test roots): an **operations provider**. `DetectAsync` returns `available=false`, reason `operation_only` (new additive `ProviderReason`) with the readiness in `details` (contract section 4), so selecting it can never claim protection; every protection call is refused `provider_unavailable`. It is never in `auto`.
- **Console:** `dmsfreeze recovery preflight|build-winpe|capture|reimage|boot-once|cancel|status`, local (not through the engine pipe), elevated, `--dry-run` everywhere that mutates. The existing `recovery challenge|redeem` (offline admin codes) is unchanged and shares the verb.

## 5. Image format

- **WIM via DISM `/Apply-Image` (implemented):** file-level, works on a differently sized or encrypted-volume target, compresses (`/Compress:fast` in the existing capture), `/Verify` on apply. Captured from a live OS through a VSS snapshot: crash-consistent, restoring the **same machine** needs no sysprep (**[INF]**, check in E6 that the restored Windows boots cleanly without a long first-boot).
- **FFU (reserved, not implemented):** DISM `/Capture-Ffu`/`/Apply-Ffu` is a sector-based whole-disk image: faster to apply, but whole-disk (it also restores the partition table and ESP), the target disk must be at least as large, and it is not file-selective, which conflicts with "keep the data folders". `kind: "ffu"` is reserved in the manifest; a request for it is refused (`image_kind_not_supported`). **[INF]**

## 6. Where the baseline image lives

- **v1: `\DMSRecovery\images\baseline-<id>.wim` on the host volume.** The image shares the volume with its target, so the runner uses **purge-in-place**: `robocopy <empty> <volume> /MIR /B` with `/XD` for `\DMSRecovery`, the keep paths, `System Volume Information`, `$RECYCLE.BIN` and `/XF` for pagefile/hiberfil/swapfile, then `DISM /Apply-Image`. This is the riskiest step (**unverified**: whether robocopy in WinPE with backup rights removes TrustedInstaller-owned files; whether `/MIR` over the volume root behaves). Everything before it is validated (section 7) and a failure before it leaves the volume untouched; a failure after it leaves the PC unbootable but the image intact and the runner re-runnable (header of the script).
- **Phase 2: recovery partition** (no purge needed: format + apply, `mode: "format"` is reserved in `pending-op.json`). **Phase 3: network share** (WinPE supports TCP/IP and NetBIOS over TCP/IP **[FACT, winpe-intro]**; credentials and Secure Boot PXE are the open problems).
- Disk cost: one full OS image per baseline on the same disk (**size to be measured**); `capture_space` warns when free space is below used space plus the reserve.

## 7. The WinPE-side runner

`pending-op.json` (written by the engine) -> runner (reads it, writes `result.json`, restarts). Order, with the point of no return marked:

1. scan fixed drives for `\DMSRecovery\pending-op.json` (WinPE drive letters differ from Windows), parse, require a nonce, write `result.json` = `running`;
2. `boot_once` -> stop at the command prompt (nothing changed);
3. validate: baseline file name matches `baseline-<id>.wim` and sits directly in `\DMSRecovery\images`, **SHA-256 equals the request's** (a mismatch touches nothing and restarts), `DISM /Get-WimInfo` reads the index;
4. BitLocker: if the volume is locked -> unlock with the recovery password (attended `recovery_key` mode only) or stop untouched (section 8);
5. **purge** (point of no return; `result.json` is rewritten as `interrupted` first) -> `DISM /Apply-Image /Verify` -> optional BitLocker re-suspend -> `result.json` `ok` -> `wpeutil reboot`.

Every step is timestamped in `result.json` (so restore time is measured, not guessed). The engine reads `result.json` at its next start (`ConsumeResult`: reports it once, stamps `reported_at`, removes the finished request). **Not yet wired into the engine start-up/events** (contract section 6).

## 8. BitLocker handling (honest version)

Facts: BitLocker cannot be used on the vhdx host volume (Microsoft, quoted in `FEASIBILITY_INVESTIGATION.md`), which is why this provider exists for BitLocker devices. `WinPE-SecureStartup` provides manage-bde, the BitLocker WMI libraries and the TPM driver and needs WinPE-WMI **[FACT]**.

| Situation | Flow | Honest caveats |
|---|---|---|
| **BitLocker off** | no BitLocker action | none |
| **On, `bitlocker_unlock = suspend`** (unattended, default) | engine runs `manage-bde -protectors -disable C: -RebootCount 1` **before** arming the boot; protectors are suspended, so the volume key is stored in the clear and WinPE can read the volume without a key; after applying, the runner suspends once more (`-RebootCount 1`) so the first Windows boot does not ask for the key, and the agent/engine must resume protection (`manage-bde -protectors -enable`, check `protection_status`) after that boot | (1) **Exposure window:** while suspended the key is on the disk in the clear; an offline attacker in that window reads the volume. (2) Whether a suspension of "1 reboot" survives *into* WinPE and *through* the reboot back to Windows, or is consumed by the WinPE boot itself, is **unproven (E7)**: the runner fails safe (volume still locked => nothing touched => restart). (3) After a re-image the TPM-sealed protector may still ask for the recovery key if the boot measurements differ **(E7)**. (4) Re-applying files to an encrypted volume keeps it encrypted (writes go through the BitLocker driver) **[INF]**. (5) The "resume after" step is not implemented in the engine yet. |
| **On, `bitlocker_unlock = recovery_key`** (attended / emergency) | no suspension; the runner prompts for the 48-digit recovery password and runs `manage-bde -unlock C: -RecoveryPassword ...` | needs a person at the console and the key. This is also the only honest path when the volume is already locked (unbootable PC). |

**Key escrow:** an unattended BitLocker flow is only safe if the recovery password is recoverable if anything goes wrong. DMS does not escrow BitLocker recovery passwords today. Design: the agent reads protectors (`manage-bde -protectors -get C:`), sends the password to the backend over the existing authenticated channel, the backend stores it **encrypted at rest with reveal permissions and an audit trail** (it is as sensitive as the disk), and the dashboard's "Re-image" on a BitLocker PC is only enabled when escrow is confirmed; the engine enforces this with `key_escrow_not_confirmed` (the request must carry `key_escrow_confirmed: true`, set by the backend). **None of the escrow pipeline exists yet**; until it does, the flag is an operator attestation. Plain-text keys in logs, events or the pending file are forbidden: the request never carries a key.

## 9. Files and state

On the host volume (`\DMSRecovery`, ACL to SYSTEM+Administrators is a to-do; the vhdx provider's ACL helper is not reused yet):

```
\DMSRecovery\winpe\boot.wim, boot.sdi, winpe-manifest.json   {file, sha256, size_bytes, built_at, architecture, adk_root, packages[], runner_sha256, built_by}
\DMSRecovery\images\baseline-<id>.wim, baseline-<id>.json     {id, kind, file, sha256, size_bytes, image_index, image_name, created_at, source_volume, os_build, captured_by, engine_version}
\DMSRecovery\pending-op.json                                 {op, requested_at, requested_by, nonce, volume, baseline_id, baseline_file, baseline_sha256, image_index, winpe_sha256, mode, keep_paths[], entry_id, bitlocker{state,suspended,unlock}}
\DMSRecovery\result.json                                     {op, nonce, ok, message, started_at, finished_at, baseline_id, image_hash_verified, steps[{name,ok,detail,at}], reported_at?}
```

JSON is snake_case (`FreezeJson`). Writes are write-temp-then-replace.

## 10. Customer-side build pipeline (`dmsfreeze recovery build-winpe`)

DMS never redistributes WinPE or the ADK (research 08: ADK/WinPE row is RED to redistribute, EULA read still pending; the WinPE add-on is a Microsoft download "for the ADK" **[FACT, winpe-intro]**). The customer installs both from Microsoft (lab plan step 1); the command drives **their** installation:

1. locate `...\Windows Kits\10\Assessment and Deployment Kit` (or `--adk`), require `Windows Preinstallation Environment\amd64\en-us\winpe.wim`, `Media\Boot\boot.sdi`, the ADK's `dism.exe`, and the optional-component cabs;
2. work folder `%ProgramData%\DMS\Freeze\recovery-build`: copy `winpe.wim` -> `build\boot.wim` (the ADK file is never modified), `boot.sdi`;
3. `dism /Mount-Image`, then `/Add-Package` in the **documented dependency order** (+ each `en-us` language cab): WinPE-WMI, WinPE-NetFX, WinPE-Scripting, WinPE-PowerShell, WinPE-StorageWMI, WinPE-DismCmdlets, WinPE-SecureStartup **[FACT]** (optional components must come from the same ADK build and architecture as the image);
4. copy `dms-recovery-runner.ps1` into `Windows\System32\DMS`, write `startnet.cmd` (`wpeinit` then the runner);
5. `dism /Unmount-Image /Commit` (on any failure after the mount: `/Unmount-Image /Discard`);
6. copy `boot.wim` and `boot.sdi` to `\DMSRecovery\winpe\`, hash `boot.wim`, write `winpe-manifest.json`.

amd64 only; `--dry-run` prints the plan and runs nothing; every DISM call is a process-runner request (list of arguments, never a shell string). **Unverified against a real ADK** (the lab plan runs it). The release ships only the runner script (`bin\recovery\winpe\`), never WinPE.

## 11. Tamper and security

- **Customer builds and hashes the WinPE;** the engine verifies `boot.wim` against `winpe-manifest.json` **before arming any boot** (`winpe_hash`; a mismatch blocks `reimage` and `boot-once`) and verifies the baseline image the same way; the runner re-verifies the baseline against the request.
- **Known gap (must close before any pilot):** the manifest sits next to the files it describes, so a local administrator or an offline attacker can change both. The trust anchor has to live elsewhere: design = the engine pins `winpe_sha256` (and each baseline's hash) in its own protected state at build/capture time (`ProgramData\DMS\Freeze`, ACL'd, and mirrored in the backend policy), and the preflight compares against the pin. Not implemented. Secure Boot does **not** close it (it does not validate WIM contents).
- **TOCTOU:** the file is verified, then booted later; a swap in between is possible for anyone who can write the folder. Same root cause as above.
- **Forged request:** a local administrator can write a `pending-op.json` with their own image and matching hash, and arm the boot with bcdedit; the runner cannot tell. Accepted for the same reason the local-administrator case is "detect + repair + alert only" in research 06; an HMAC-signed request would need a key readable inside WinPE, i.e. on the same volume.
- **Threat model delta** (versus `THREAT_MODEL.md`): (1) **New pre-OS shell path:** the `boot_once` WinPE is a root shell with access to every disk. Unlike a USB stick it is selected from inside Windows and therefore **bypasses firmware boot-order locks**; the firmware password does not stop it. Mitigations to design before use outside the lab: gate the shell on the existing offline challenge/response code, keep `boot_once` dashboard-only. (2) **Images are a copy of the whole OS**, readable offline when the volume is not encrypted (secrets, cached credentials); with BitLocker they are protected at rest. (3) **Destructive requests:** a forged or stale request wipes a PC; mitigations: nonce, one-time boot, request needs elevation, runner validation, `result.json`. (4) **BitLocker exposure window** during suspension (section 8). (5) **WinPE stale-ness:** an old WinPE can be rejected by updated boot managers (revocations), so recovery may fail exactly when needed; preflight cannot know yet (E6). (6) WinPE has no network by default: no remote attack surface added. (7) Microsoft's WinPE licence limits it to deployment and recovery use (not a general OS; the shell restarts after 240 h) **[FACT, winpe-intro]**: this use is recovery.
- A power loss during apply leaves an unbootable PC with the image intact; recovery = USB/ISO WinPE (its runner re-runs the pending request) or a manual `dism /Apply-Image` (documented in the runner header).

## 12. Persistent data

Only the host volume is purged. Preserved: `\DMSRecovery` always, plus the folders named with `keep_paths` (single top-level names, validated: no separators, `..`, drive letters or wildcards). **Anything else on the volume, including `C:\Users`, is replaced.** A separate data partition (`D:`) is untouched by construction and is the recommended place for persistent data; redirected folders (`Persistent`, as in the vhdx `persistent_folders`) must be listed in `keep_paths`. Profile state (registry hives in `C:\Users`) is lost by design; this is a restore-to-baseline product, not a backup. A broken VHDX layout: the default keeps only `\DMSRecovery` (so `\DMSNative` is purged); keep it explicitly to preserve baselines (`--keep DMSNative`).

## 13. Dashboard operations (for the backend/frontend agents; the engine has no wire command yet)

- **Re-image now** (`protection_recovery_reimage`, `when: now`): request, then restart through the existing engine restart path (loop guard respected). **Re-image at next restart** (`when: next_restart`): arm only; shows "Re-image armed" until consumed, with **Cancel**. Warning text: *this replaces Windows with the baseline; unsaved work on the PC is lost; BitLocker: ...*. On BitLocker PCs the button is disabled until escrow is confirmed.
- **Recovery boot once** (`protection_recovery_boot_once`): arms the WinPE shell (emergency tools); lab/administrator only until the shell is authenticated.
- **Capture baseline image** (`protection_recovery_capture`): needs a thawed/physical Windows; progress is long-running (the job result carries steps; percentages come later).
- **Recovery status** card from `providers[recovery].details` and the `recovery` object (contract section 4): WinPE present/hash ok, baselines (id, size, created), pending/armed, last result, BitLocker and escrow state.

## 14. Integration risks and open items

1. **vhdx upkeep vs the recovery boot sequence.** `VhdxSessionManager.BootSequenceAllowed` accepts only the frozen/thaw/transition/original entries; any other `bootsequence` is "foreign", cleared and reported as `boot_configuration_tampered`. On a vhdx machine the engine would clear the recovery boot before it happens. Fixed in 0.6.1-preview: `BootSequenceAllowed` accepts an entry only when its id equals the `entry_id` recorded in `pending-op.json` on the vhdx host volume AND the BCD shows it as an OS loader described `DMS Recovery (WinPE)` that boots the `\DMSRecovery\winpe\boot.wim` ramdisk; everything else is still cleared as tampering (tests in `VhdxHardeningTests`). Limit: the recovery folder must be on the vhdx host volume.
2. **Host volume in a VHDX session.** `RecoveryOptions.HostVolume` defaults to the system drive. In a frozen/thaw VHDX session `C:` is the guest, the host volume is another (hidden) letter. v1 operations assume the physical Windows or the service OS; the engine must pass the host letter (`VhdxPaths`) before the recovery provider runs inside a VHDX session.
3. Restart at the engine level, result reporting at engine start, `recovery` report object, wire ops and job handlers: not done (contract).
4. Trust-anchor pinning (section 11), shell authentication, ACL of `\DMSRecovery`, escrow pipeline, post-restore BitLocker resume: not done.
5. `recoverysequence` auto-trigger and the media (ISO/USB) output of `build-winpe`: not done.
6. The research file numbers the experiments E5 (ASR), E6 (WinPE ramdisk + USB), E7 (BitLocker), E8 (winre servicing); the lab plan covers E6 and E7 (and the part of E8 that does not need a servicing run).

## 15. Sources

- WinPE intro (RAM disk boot needs contiguous memory for the whole WIM; 512 MB; recovery/deployment-only licence limit; 240 h restart; TCP/IP + NetBIOS networking): https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/winpe-intro
- WinPE optional components reference (dependencies, NetFX subset, default WinRE contents): https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/winpe-add-packages--optional-components-reference
- WinPE: Create bootable media (`copype`, `MakeWinPEMedia`, `/bootex`, KB5025885 revocation note): https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/winpe-create-usb-bootable-drive
- BCDEdit command-line options (`/bootsequence`, `/create`, flush on reboot): https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/bcdedit-command-line-options
- Download and install the ADK and the WinPE add-on: https://learn.microsoft.com/en-us/windows-hardware/get-started/adk-install
- Customise WinRE (research 06): https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/customize-windows-re

## 15. Golden images (DMS Imaging), added 2026-12-05

The recovery provider is also the engine side of the DMS Imaging module (`backend/app/Services/Imaging`, `docs/FUNCTIONS_GUIDE.md` 1.14):
a centrally built, sysprep-generalized image is deployed to an enrolled PC, which re-images itself from its own disk. Status: **pilot**.
The code runs over fakes and the runner's logic over Pester; nothing of it has run on a machine yet (gates in the Imaging plan: VM first,
then a physical pilot PC).

- **Import instead of capture.** `ImportImageAsync` moves an image the agent downloaded into `\DMSRecovery\images\baseline-<id>.wim`
  (move, not copy), hashes it once and refuses it unless it equals the SHA-256 of the signed request; the manifest records `generalized`
  and `origin: import`. The same id with the same hash is a no-op, another hash is refused (`baseline_exists`). Only the newest imported
  image is kept (`KeepImportedImages = 1`); captures are never pruned. `ImportWinPeAsync` does the same for a WinPE built with the
  customer's ADK (boot.wim + boot.sdi) and refuses while a recovery boot is armed.
- **Trust anchor (closes the gap of section 11 for imported files).** The hashes from signed requests are pinned in
  `%ProgramData%\DMS\Freeze\recovery-pins.json`, outside `\DMSRecovery`. The preflight and the re-image compare the files with the pin;
  a manifest that no longer matches its pin fails (`winpe_hash` / `baseline_hash`: "the folder was changed"). Captures made before any
  import have no pin and keep the manifest check.
- **Loader and staged runner.** WinPE now contains `dms-recovery-loader.ps1` (startnet starts it) plus the runner as a fallback. At every
  request the engine copies its own runner to `\DMSRecovery\runner\` and writes its hash into `pending-op.json` (`runner_sha256`); the
  loader runs that file only when the hash matches, otherwise it changes nothing and restarts. Runner fixes therefore ship with engine
  releases; WinPE is rebuilt only for new ADK / boot-signer generations. A golden image request fails when the runner cannot be staged.
  Without a request (or with an unreadable disk, e.g. a missing storage driver) the loader restarts after 120 s instead of waiting.
- **Personalization** (`ReimageRequest.Personalize`, required for a generalized baseline, refused for a capture): the agent stages the
  answer file, the first-boot bootstrap (agent installer + `imaging-bootstrap.ps1`) and the model's drivers; the engine copies them to
  `\DMSRecovery\stage` (deleted again on a failed arm and on cancel: the answer file carries the offline domain join data). After applying
  the image the runner: adds the drivers (`dism /Add-Driver /Recurse`, a failure is recorded, not fatal), removes answer files that came
  with the image, writes `Windows\Panther\unattend.xml`, writes `SetupComplete.cmd` (fast path; the answer file also registers the
  `DMS\Bootstrap` task because SetupComplete is skipped with OEM keys), writes `HKLM\SOFTWARE\DMS\Image` offline (marker), and runs
  `bcdboot <vol>\Windows /s <ESP> /f UEFI [/bootex]`, then deletes the old VHD loader entries of DMS Native Protection.
- **Purge hardening.** `robocopy /MIR /B /XJ` with the keep names, then every remaining top-level item that is not kept is removed;
  junctions and symbolic links as links, never followed (Pester test: a junction into `\DMSRecovery` does not delete the image), then
  the root is checked for leftovers.
- **Retry and boot-back.** The apply is tried twice. A failure after the purge makes the recovery entry the BCD default
  (`runner-state.json` keeps the previous default and the attempt count), so the PC returns to the runner instead of booting an empty
  volume; after 3 attempts it stays at the prompt. Success restores the previous default (or bcdboot sets the new one). Logs (transcript,
  DISM, tools) go to `\DMSRecovery\logs`.
- **BitLocker** for golden images: `RequireBitLockerOff` refuses the request unless BitLocker is off (the ramdisk boot changes the TPM
  measurements); the answer file prevents automatic device encryption until DMS policy re-encrypts with escrow.
- **Host volume.** On a PC that boots DMS Native Protection, `C:` is the VHDX: the provider uses the volume holding
  `\DMSNative\provision.json` as the host, so WinPE finds the request on the physical disk.
- **Capture op** (for the reference-PC capture of Imaging P4): `op: capture` with `capture_id` / `capture_name`; the runner captures the
  volume with `DISM /Capture-Image /Compress:max /CheckIntegrity` and an exclusion list (`\DMSRecovery`, `\DMSNative`, paging files,
  restore points), records `capture_sha256` in `result.json`, and only then writes the reference PC's own answer file.
- **Console verbs** (the agent runs them as SYSTEM, `--json` for a machine-readable answer): `recovery import-image`, `recovery
  import-winpe`, `recovery reimage --unattend --bootstrap [--drivers] [--bootex] [--marker k=v;...] [--require-bitlocker-off]`.
- **Hardening after review (0.7.2).** Native tools never throw on stderr (`Invoke-Tool` runs with a local `Continue` preference); every
  exception after the purge makes the recovery entry the default and reboots after the countdown, pre-purge crashes reboot too, and the
  loader reboots on any runner exit except the deliberate stay-at-prompt code 42. The engine records the host volume serial in
  `pending-op.json` (`host_volume_serial`); loader and runner refuse when several volumes carry a request or the serial differs. Non-UEFI
  firmware is refused before the purge. The purge fallback removes reparse points as links at any depth. Bare metal: hardware facts are read
  before the disk is chosen, the kit stick's disk is never offered, drive letters are chosen free and verified after diskpart, drivers expand
  to the target volume with DISM `/ScratchDir` there, and an unattended kit reboots on failure. `tools.log` redacts BitLocker recovery keys.
- **Sealed agent in the image (0.7.1).** An image may carry a sealed DMS agent (no identity, the image enrolment token of a profile).
  Wherever DMS brings a PC back itself (re-image, the reference PC after a capture, a USB kit), `Set-SetupComplete` first runs
  `Clear-SealedAgent`, which removes `ProgramData\DMS\seal.json`, `seal-pending.json` and `enrollment-token.txt` from the applied Windows:
  the DMS bootstrap enrols the PC with its own token and the sealed agent cannot enrol first as a new device. The backend requires engine
  0.7.1 to re-image with a sealed image; a USB kit gets the step from a WinPE built with engine 0.7.1 or later.
- **Arm a capture from the standalone console (0.7.0).** For the Imaging capture the agent and the engine service are uninstalled before
  sysprep, so `ArmCaptureAsync` (console `recovery arm-capture`) runs from a copy of the engine in `\DMSRecovery\tools\engine`. It needs
  the WinPE already imported, BitLocker off and no pending operation, stages the reference PC's own answer file and bootstrap (so it
  rebinds after the capture and uploads `\DMSRecovery\images\<capture>.wim`), stages the runner and arms the one-time boot.
- **Bare metal from a USB kit (0.7.0).** The loader looks for `\DMSKit\kit.json` on every volume; when found it runs the runner built into
  WinPE with `-KitRoot` (no `pending-op.json`, no staged runner: the stick was built by `New-DmsImagingKit.ps1` from verified downloads).
  The runner offers internal disks only (never USB), asks for the disk number and the word ERASE unless the kit allows an unattended
  wipe and exactly one disk is eligible, creates GPT (ESP 260 MB as S:, MSR 16 MB, Windows as W:), applies `\DMSKit\image\install.wim`,
  adds the model's driver pack from `drivers.json` (manufacturer + model, SKU when set), names the PC from the kit pattern (`{serial}`,
  `{mac}` or a counter from `counter.txt`), fills the answer file template, copies the bootstrap, writes the marker, runs `bcdboot` and
  writes `kit-done.json`. Windows then enrolls with the kit token into the kit's group.
