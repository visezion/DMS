# DMS Native Protection (`vhdx` provider): Threat Model

Status: analysis, 2026-11-30. EXPERIMENTAL. No control below has been exercised against an adversary; lab evidence is limited to the functional runs listed in
`PRODUCTION_READINESS_REPORT.md`. This document covers the certificate-free `vhdx` architecture only. The existing DMS server/agent/engine-pipe threats (IDs SRV-, AGT-, ENG-, REC-, ...) stay in
`../THREAT_MODEL.md` and `../SECURITY_MODEL.md`; section 7 here says what of that still applies. Mechanism: `VHDX_PROVIDER_DESIGN.md`; evidence for Microsoft statements: `FEASIBILITY_INVESTIGATION.md`
(URLs below are the ones listed there).

Disposition legend: **MITIGATED** (a control prevents it; control named), **DETECTED** (not prevented; the engine/server notices and reports, and where stated repairs), **NOT MITIGATED** (accepted or
open; only organisational/physical measures). "Planned" means not implemented or not lab-verified.

## 1. The honest summary

The architecture has **no kernel filter**. Its protection is a boot configuration: Windows boots from a disposable differencing child of a read-only baseline VHDX, selected by the BCD. Consequences:

1. Anything that can write the BCD store (on the unencrypted EFI System Partition) or the host volume can bypass or destroy the protection. A **local administrator can do this with built-in tools** (`bcdedit`, `diskpart`, `mountvol`, `Mount-DiskImage`, plain file deletion of `\DMSNative`). The engine can only **detect and repair**, never prevent.
2. The **host volume is unencrypted**. Microsoft states BitLocker cannot protect the host volume of a native-boot VHD nor volumes inside the VHD
   (https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/deploy-windows-on-a-vhd--native-boot). An offline attacker (boot another OS, remove the disk) can read everything, including the user's data, the page file and the baseline, and can replace the baseline.
3. Recovery paths (the service OS boot entry, Safe Mode, WinRE) are deliberate and are also bypass paths for anyone with physical access and the right to choose a boot entry.
4. What it does give: a standard user or user-level malware cannot persist anything on C: across a restart; a power loss during a frozen session still yields a clean boot except in a documented early-boot window.

Do not describe this product as tamper-proof, BitLocker-compatible, or equivalent to a kernel-filter product.

## 2. Assets

| ID | Asset | Location | Why it matters |
|---|---|---|---|
| A1 | Baseline VHDX chain (`base-v1.vhdx`, v2, ...) | `\DMSNative\base` on host volume | The restore point. Replace/alter it and every restart restores to attacker content. |
| A2 | Children (`child-a/b`, `thaw`, `transition`) | `\DMSNative` | Running OS; disposable (frozen) or the pending baseline (thaw). |
| A3 | Control files (`control.a/b.json`, `provision.json`) | `\DMSNative` | The engine's intent: mode, phase, version, entry ids. A tampered control redirects the engine. Two slots + SHA-256 detect torn writes, not malicious edits. |
| A4 | BCD store | `\EFI\Microsoft\Boot\BCD` on the ESP (unencrypted FAT32) | Decides what boots. |
| A5 | Host volume | NTFS partition holding `\DMSNative` | Unencrypted, contains page file and persistent data. |
| A6 | Engine/agent state on the host volume | `\DMSNative\persist\...` behind junctions | Recovery secret (DPAPI LocalMachine), local password hash, events, logs, device request-signing key, agent state. Never restored. |
| A7 | Management channel | Server/API <-> agent <-> engine named pipe | Signed command envelopes (Ed25519), device request signing, pipe ACL. |
| A8 | Recovery codes / local password | `persist\freeze\secrets`, server | Allow thaw/uninstall on a device. |
| A9 | Dashboard / server | Laravel backend | RBAC, approvals, audit. |
| A10 | Boot chain components | `bootmgfw.efi`, `winload.efi`, `vhdmp.sys` | Microsoft-signed; DMS adds none. |

## 3. Actors

| ID | Actor | Capability assumed |
|---|---|---|
| T1 | Standard user | Interactive, no admin, can restart, can power-cycle, may pick a boot entry in the menu if visible |
| T2 | User-level malware | Runs as the standard user |
| T3 | Local administrator (insider) | Admin/SYSTEM via UAC or tools; knows the product |
| T4 | Admin-level malware | Runs elevated/SYSTEM |
| T5 | Compromised endpoint | Whole running OS under attacker control (any session type) |
| T6 | Physical attacker, offline | Removes disk or boots USB/other OS, has no credentials; firmware settings possibly unlocked |
| T7 | Compromised management credentials | Dashboard account or API token with some `protection.*` permissions; or the server signing key |

## 4. STRIDE by asset

Notation: S spoofing, T tampering, R repudiation, I information disclosure, D denial of service, E elevation.

### 4.1 A1/A2: baseline VHDX chain and children

| ID | Threat | STRIDE | Actor | Disposition | How |
|---|---|---|---|---|---|
| VH-1 | Malware in a frozen session tries to persist on C: | T | T1,T2,T4 | **MITIGATED** (functional) | Writes go to the disposable child; a restart boots a fresh child. Lab: file, HKLM key and scheduled task gone after restart. |
| VH-2 | Admin/malware in a frozen session writes to host-volume files outside the chain (`\DMSNative`, the host letter, e.g. `E:`) | T | T3,T4 | **NOT MITIGATED** (detected for the baseline only) | The host volume is visible inside the VHDX OS (lab: `E:`). Only the baseline is sealed (identifier, length, last write) and checked by upkeep -> `baseline_integrity_failed` (critical). Children are disposable. Persistent folders and `persist\` are intentionally writable and can be filled or abused. |
| VH-3 | Admin deletes/replaces `base-v*.vhdx` or a child while the system is booted from another disk of the chain | T,D | T3,T4 | **DETECTED** at best | Files in the running chain are held open by `vhdmp` (running disk and ancestors cannot normally be deleted); non-running files can be. Missing/changed baseline -> `baseline_integrity_failed`; missing next child -> `child_rotation_failed`/`next_child_ready:false`. No prevention. |
| VH-4 | Replacement of baseline offline with attacker-built VHDX of the same name | T,E | T6 | **NOT MITIGATED** | Host volume is unencrypted. A replaced parent also invalidates children (parent identifier/timestamp check by Windows), which turns most naive swaps into a boot failure (DoS) rather than silent substitution, but an attacker who replaces the whole chain (children and BCD references intact) can succeed. Hash check at boot detects only after the attacker's OS runs. |
| VH-5 | Dynamic VHDX corruption on power loss | D | any | **MITIGATED for frozen children** (disposable, A/B rotation; early-boot window documented), **NOT MITIGATED for thaw/promotion** (see RISK_ASSESSMENT R-04) | Microsoft warns dynamic VHDX can be corrupted on power loss (VHDX docs). A corrupt frozen child is replaced by the other child or recreated. A corrupt `thaw.vhdx` loses the maintenance session; the baseline chain below it is read-only and unaffected. |
| VH-6 | Baseline booted directly (e.g. via the original entry or menu) and modified | T | T1(menu),T3 | **DETECTED** | `session=base` reports `baseline_integrity_failed` (critical); baseline children become invalid after a write to the parent. Prevention only by hiding/locking the menu and firmware boot order. |
| VH-7 | Fill the host volume so the child cannot grow | D | T2,T4 | **DETECTED / partially mitigated** | `host_volume_low_space` warning/critical; at critical in a frozen session the upkeep requests a restart (session discarded). Between thresholds guest I/O errors or bugcheck are possible (differencing disks cannot be pre-allocated; Microsoft createvirtualdisk docs). |
| VH-8 | Zone.Identifier (Mark of the Web) on base.vhdx prevents native boot | D | operator/user | **MITIGATED** (procedure; check planned) | Provisioning procedure strips the stream; readiness check for it is planned (ADR). Source: boot-to-vhd Microsoft page. |

### 4.2 A3: control files

| ID | Threat | STRIDE | Actor | Disposition | How |
|---|---|---|---|---|---|
| CT-1 | Torn write on power loss | T | any | **MITIGATED** | Two slots, sequence, SHA-256; the older generation survives. |
| CT-2 | Admin edits control (e.g. `current_version`, entry ids, mode) | T | T3,T4 | **NOT MITIGATED** (partly detected) | No signature or encryption; checksum is integrity against accidents only. Effects that contradict the baseline seal or BCD are reported; a consistent forged control is accepted. A signature or HMAC with a locally held key would not stop an administrator, so none is planned; accepted. |
| CT-3 | Corrupt control (both slots) | D | any | **DETECTED** | Engine refuses every change (`control_corrupt`), never reinitialises silently; repair via `provision`/`--undo` from the service OS. |
| CT-4 | Control read offline by attacker | I | T6 | **NOT MITIGATED** | Plaintext on the host volume; contains no secrets (entry ids, versions). |

### 4.3 A4: BCD store on the ESP

| ID | Threat | STRIDE | Actor | Disposition | How |
|---|---|---|---|---|---|
| BC-1 | Admin changes the default entry to the thaw/baseline/service OS entry (`bcdedit /default`) or sets `bootsequence`, or deletes DMS entries | T | T3,T4 | **DETECTED and repaired after the fact; NOT PREVENTED** | Upkeep at engine start and every 3 min compares default/entries/bootsequence with control, repairs with readback, reports `boot_configuration_tampered` (critical while present or if repair failed; warning 24 h after repair). If the attacker boots into the changed entry before the next upkeep, the protection was bypassed for that session and nothing records it unless the engine runs there. |
| BC-2 | Same, but the attacker also stops the DMS service/agent | T,R | T4 | **NOT MITIGATED** | Admin can stop the service; the server notices missing check-ins (heartbeat) only if monitoring is configured. |
| BC-3 | Restrict who can edit BCD | E | T3 | **Mitigation, planned/optional** | Standard users do not run as admin (least privilege). App Control for Business (WDAC) or AppLocker rules that block `bcdedit.exe`, `diskpart.exe`, `mountvol.exe`, `bootcfg`, and PowerShell storage cmdlets for everyone except a DMS-signed caller/IT group. This raises the cost for casual admins; it does not stop an admin who can edit/disable the policy, nor malware using the Windows API directly (`BCD WMI provider`, VirtDisk) or its own copy of a tool. |
| BC-4 | Offline BCD edit (boot another OS, mount the ESP) | T | T6 | **NOT MITIGATED** | ESP is unencrypted. Detection at next boot only if DMS still runs. Physical measures: firmware password, boot-order lock, disable external boot, Secure Boot with firmware admin password. Secure Boot does not protect the BCD content; Microsoft's own mitigation for BitLocker systems (PCR 11 sealing; countermeasures page) does not apply because the OS volume cannot be BitLocker-protected. |
| BC-5 | Windows servicing rewrites BCD (feature update/repair) | T,D | system | **DETECTED** | Tamper upkeep sees the drift and reports; whether servicing breaks native boot is unverified (RISK R-02). |
| BC-6 | BCD write is not atomic | T,D | any | **MITIGATED (design)** | Control is intent, BCD is converged; the original entry is never modified and remains as manual fallback; every step idempotent. Not yet fuzzed on a real BCD (power-loss campaign pending). |
| BC-7 | Locale-dependent `bcdedit` output mis-parsed | D | n/a | **MITIGATED in design** | Parser identifies sections by GUID and `device`/`osdevice` elements; English element names assumed. Lab confirmation pending for non-English. |

### 4.4 A5: host volume

| ID | Threat | STRIDE | Actor | Disposition | How |
|---|---|---|---|---|---|
| HV-1 | Offline read of the whole disk including the page file, user data in persistent folders and in the VHDX | I | T6 | **NOT MITIGATED** | No BitLocker possible on host or VHDX volumes (Microsoft). Optional partial measure: a separate BitLocker-protected data volume for confidential data (no TPM auto-unlock without an encrypted OS volume; Microsoft BitLocker docs). Hibernation is unsupported with native boot, so no hiberfil exposure; page file at `E:\pagefile.sys` is. |
| HV-2 | Admin mounts/assigns letter to the host volume and edits files while running | T | T3,T4 | **NOT MITIGATED** (same as VH-2) | See BC-3 mitigations. |
| HV-3 | Host volume file-system corruption | D | any | **DETECTED** | Boot fails or engine unhealthy; recovery through service OS / WinRE (`DEPLOYMENT_AND_MIGRATION.md` runbook). |
| HV-4 | Compression or EFS on the host volume breaks the VHDX | D | admin | **MITIGATED** (readiness) | Microsoft states host volume cannot be compressed/EFS encrypted; provisioning requires NTFS and refuses BitLocker; compression/EFS checks planned. |

### 4.5 A6: engine and agent state on the host volume

| ID | Threat | STRIDE | Actor | Disposition | How |
|---|---|---|---|---|---|
| ST-1 | Restore wipes lockouts, used-challenge flags, sequence numbers (replay, unlimited guessing) | T | T1,T2 | **MITIGATED** (design), lab: persistence of a host file verified; junction durability lab-verified at provisioning | Engine and agent state directories are junctions into `\DMSNative\persist` (outside the chain). `state_durable` readiness blocks freezing if not in place. The kernel-provider caveat (excluded paths effective in session) disappears because the state is physically outside the restored disk. |
| ST-2 | Junction target not resolved inside the VHDX OS (different volume GUID) | D | system | **DETECTED** | Reported as not durable; blocks freezing; re-made in a thawed session. Lab: volume-GUID targets resolved inside the VHDX OS. |
| ST-3 | Standard user/malware reads or edits state in `persist` | I,T | T1,T2 | **MITIGATED** | Directory ACLs (SYSTEM, Administrators) as for the existing engine; host letter is visible, so ACLs are the only barrier. Verify ACLs survive junction creation (planned test). |
| ST-4 | Admin/offline reads DPAPI LocalMachine recovery secret | I | T3,T6 | **NOT MITIGATED** | Same as existing REC-6 (accepted); offline additionally readable only with the machine's DPAPI keys (which live in the unencrypted VHDX OS volume: offline attacker can decrypt LocalMachine secrets). |
| ST-5 | State never restored means an attacker who corrupts it persists the corruption | T,D | T3,T4 | **NOT MITIGATED** | Admin-level only; engine reports unhealthy state. |

### 4.6 A7: management channel

Unchanged from the existing model: Ed25519 signed command envelopes with TTL, nonce, sequence, `command_id`; device request signing; named pipe `\\.\pipe\dms-freeze-v1` ACL SYSTEM+Administrators with caller identity verified by impersonation; approval workflow for uninstall/emergency recovery/format.
Changes and additions for `vhdx`:

| ID | Threat | STRIDE | Actor | Disposition | How |
|---|---|---|---|---|---|
| MC-1 | Forged or replayed command (thaw, baseline rollback) | S,T | network, T7 | **MITIGATED** (existing control; end-to-end untested for vhdx) | Signed envelope + TTL + `command_id` idempotency. `DMS_SIGNATURE_BYPASS` finding F-02 must be closed for protection jobs (see `../SECURITY_MODEL.md`). |
| MC-2 | New commands `baseline_rollback`, `baseline_list` | E | T7 | **Planned** | Must be `protection.recovery`/approval class, audited. Not yet wire commands. |
| MC-3 | `vhdx provision` run by the agent on a fleet PC from the existing Windows | E,T | T7 | **Procedure** | Only after operator-confirmed preconditions (BitLocker off, space, verified baseline); explicit approval; audit. Irreversible security downgrade for BitLocker devices. |
| MC-4 | Management plane silent (agent stopped, network cut) hides tamper reports | R,D | T4 | **DETECTED (heartbeat), not prevented** | Server flags missed check-ins; local audit stays on the host volume (readable/deletable by admin). |
| MC-5 | Pipe squatting / frame abuse | S,D | T2,T4 | **Requirement** (existing SR items) | Not specific to vhdx. |

### 4.7 A8: recovery codes and local password

Same as `../THREAT_MODEL.md` section 6 (REC-1..9). Additional `vhdx` points:

| ID | Threat | Disposition |
|---|---|---|
| RC-1 | Lockout/challenge state used to be lost on restore (C-5) | **MITIGATED by layout** (state in `persist`); verify in lab (planned). |
| RC-2 | Emergency access path that bypasses codes exists by design: the service OS boot entry, Safe Mode and WinRE need no DMS code | **NOT MITIGATED**; a person with boot-menu access and an admin account on the service OS can undo provisioning. Control: restrict the service OS account (no standing local admin), firmware password, hide the menu (timeout 0 only after fallback is proven), audit of boots. |
| RC-3 | Recovery code lets an admin thaw | By design; audited server side. |

### 4.8 A9: dashboard and server

Unchanged (`../THREAT_MODEL.md` sections 3, 12, 13). Specific to this provider: the dashboard must show `bitlocker_compatible:false`, `boot.integrity`, `boot_configuration_tampered`, host free space and chain depth, and must never show "protected" without readback (`FilterNext` from the BCD default). Compromised management credentials (T7) can: thaw a fleet, roll baselines back, trigger re-provisioning. Controls: RBAC slugs, distinct approver option (off by default), rate-of-change limits and audit; these reduce but do not remove the risk that a compromised signer can fleet-thaw.

## 5. Actor-by-actor result

| Actor | What they can do | Outcome |
|---|---|---|
| T1 standard user | Change C: in a frozen session | Reverted at restart (MITIGATED). Can pick a boot entry if the menu shows (10 s menu, service OS entry visible): then boots the service OS, where they are a standard user as well, with no more rights than before; the baseline still needs admin to change. Hide the menu only after recovery is validated. |
| T2 user malware | Write inside the session, fill host space, write persistent folders | Persistence on C: removed; persistent folders and `persist` are exposure; fill-up detected. |
| T3 local admin | Edit BCD, delete files, run diskpart, boot service OS, stop service | NOT PREVENTED. BCD drift is detected and repaired at next upkeep (3 min), baseline change is detected at next check, everything is reported if the agent still reports. WDAC/AppLocker rules and least privilege are the only preventive controls. |
| T4 admin malware | Same, plus kills engine/agent first | NOT MITIGATED. Equivalent to the existing "SYSTEM can disable the filter" assumption but with more built-in tools (bcdedit, diskpart). |
| T5 compromised endpoint | Everything above; may persist by replacing the baseline from a thawed session or by editing BCD/ESP | Only detection from an uncompromised server perspective (missed heartbeat, integrity report). Recovery: re-provision from a known-good baseline. |
| T6 physical offline | Read all data; replace baseline/BCD; plant a boot implant on the ESP or in the baseline | NOT MITIGATED. Only physical controls: firmware password, disable external boot, chassis lock, TPM/Secure Boot (which does not authenticate BCD content here). |
| T7 compromised mgmt credentials | Thaw, rollback, uninstall requests, provisioning | Mitigated by RBAC, approvals, audit, signing-key custody; a compromised signer remains a fleet risk (existing accepted risk). |

## 6. What is relied on and what is not

Relied on (Microsoft-signed, inbox): `bootmgfw.efi`, `winload.efi`, `vhdmp.sys`, `FsDepends`, VirtDisk API, BCD. DMS adds **no** boot-time code, so Secure Boot validation is unaffected by DMS in principle (not yet lab-verified with Secure Boot ON). Not relied on: any driver of ours, any certificate.

## 7. Existing DMS security (kept) and what it covers

| Control | Covers in this architecture | Does not cover |
|---|---|---|
| Ed25519 signed command envelopes, TTL, nonce, command_id | Remote mode changes, rollbacks, provisioning requests | A local admin acting locally; compromised signer |
| RBAC (`protection.*`), MFA/login controls | Who can request actions | API-token MFA gap F-14 (existing) |
| Approvals (uninstall, emergency recovery, format, provisioning) | Human gate on destructive/security-downgrade actions | Self-approval by default (`require_distinct_approver` off) |
| Recovery codes, lockout | Device-side thaw/uninstall authorisation | Anyone using the service OS entry/WinRE; LocalMachine DPAPI readable by admin |
| Audit (append-only triggers, hash chain unverified F-13) | Server-side accountability | Local logs are deletable by admin |
| Engine tamper repair (boot entries, 3 min) and baseline sealing | Detection and self-repair | Prevention |
| Pipe ACL and caller verification | Local API abuse by standard users | SYSTEM/Administrators |

## 8. Required mitigations (planned, to be listed as gates)

1. Least privilege: standard users everywhere; separate IT admin account.
2. App Control for Business/AppLocker policy for `bcdedit`, `diskpart`, `mountvol`, `Mount-DiskImage`/storage cmdlets, unless DMS-signed or from an IT group (to be authored and lab-tested; bypassable by admins).
3. Firmware: administrator password, external boot disabled, boot order locked, Secure Boot ON.
4. Server alerting on missed heartbeat and on `boot_configuration_tampered`, `baseline_integrity_failed`, `child_rotation_failed`, `native_boot_not_active`.
5. Boot menu policy: keep the service OS entry until the DMS Recovery Provider (WinRE) is validated; then consider hiding it.
6. Engine tamper repair: confirm in the lab that repair succeeds against `bcdedit /default`, `/bootsequence`, entry deletion and ESP file replacement (tamper test campaign in `ROADMAP.md`).
7. Separate encrypted data volume for confidential data (password protector), documented as not auto-unlocked.
8. Customer-facing statement: not BitLocker-compatible; offline attackers can read the disk.

## 9. Residual risk accepted by the design

Administrator and offline attackers defeat the protection; confidentiality at rest is absent on the OS and host volumes; the early-boot window before child rotation (seconds) boots the same child once more after a power loss in that window; recovery paths exist by design. These must be shown to customers plainly.

## 10. Physical boot-menu and firmware attacks (engine 0.4.4)

| ID | Threat | Actor | Disposition | How |
|---|---|---|---|---|
| VH-20 | Student picks another boot entry from the Windows boot menu (the service OS, the thaw entry, the baseline) | T1 | **MITIGATED by DMS** | The menu is hidden: `timeout 0`, `displayorder` = only the entry that boots next, re-applied at every switch and repaired when it drifts (`boot_configuration_tampered`, warning once repaired). Entries stay in the store (boot-once recovery by an administrator). |
| VH-21 | Student boots another medium (USB, PXE, optical) or opens the firmware boot menu / setup | T1 | **NOT MITIGATED BY DMS** | Mitigated only by firmware hardening: UEFI administrator password, boot order locked to the internal disk, USB/network boot disabled, boot menu key gated, Secure Boot on. See DEPLOYMENT_AND_MIGRATION.md section 7. DMS cannot see or prevent a boot that never reaches the Windows boot manager. |
| VH-22 | Anyone with physical access reads or replaces the unencrypted host volume (baseline, children, control, BCD) from another OS or by removing the disk | T6 | **NOT MITIGATED** (already VH-4) | BitLocker cannot be used with this design; physical custody and firmware hardening are the controls. |
| VH-23 | Student with a local administrator account edits the BCD, runs diskpart, opens `\DMSNative` | T3 | **NOT MITIGATED BY DMS** (detected) | Standard accounts only; WDAC/AppLocker denying `bcdedit`/`diskpart`/`mountvol` for non-admins. DMS detects BCD changes (repair + warning) and baseline changes (`baseline_integrity_failed`), and locks `\DMSNative` to SYSTEM/Administrators, but an administrator is outside the model. |
| VH-24 | Standard user browses the host volume in Explorer | T1 | **MITIGATED (shell only)** + **ACL** | `NoDrives` hides the drive letter in Explorer (not a boundary); the ACL on `\DMSNative` denies Users read/list. The rest of the host volume root is not DMS's. |
| VH-25 | A boot-once service-OS sequence left set by an administrator | T3 | **DETECTED** | The sequence is allowed only for the remembered service OS entry and is consumed by the boot manager at the next boot; any other entry in a sequence is repaired and reported. |

Rule of thumb: **anything that happens before the Windows boot manager runs, or with administrator rights, is outside what DMS can defend; the deployment's firmware and account hardening is what carries it.**

## Host exhaustion in a thaw or maintenance session (engine 0.5.1)

*Threat / accident:* an update, an installer or a user fills the host volume while the session persists its writes; Windows hangs or crashes and the baseline under construction may be corrupt. Seen in the lab
(Windows Update, 8.5 GB to 119 MB in an hour). *Mitigations:* reserve file released at the critical level, Windows Update paused below the warning level (and undone at the refreeze), a thaw only starts with the warning
level free, discard always allowed; critical events for the dashboard. *Residual:* a fast writer beats the upkeep interval; a deliberate local administrator can delete the reserve or re-enable updates (the
engine re-pauses at the next upkeep, it does not fight an administrator); a baseline built from a session that hung must be verified or rolled back (`RollbackBaselineAsync`).
