# ADR-0001: Certificate-free protection engine

- Status: Proposed (pending spike results listed below)
- Date: 2026-11-30
- Deciders: product owner, architecture
- Evidence base: FEASIBILITY_INVESTIGATION.md, ARCHITECTURE_COMPARISON.md (same folder). Nothing has been lab-tested.

## Context

DMS Freeze must provide Deep-Freeze-style reboot-to-restore on physical Windows 10/11 Pro, Education and Enterprise PCs (UEFI, TPM 2.0, Secure Boot ON, Memory Integrity ON), without our own kernel driver (no EV certificate, no Microsoft driver submission, no test signing), without Microsoft UWF (owner decision; also not available on Pro), without weakening endpoint security, and with BitLocker compatibility as a stated requirement.

Facts that constrain the design (see feasibility doc for URLs):
1. A reboot-to-restore engine needs write interception below the file system. Without a driver, the only Microsoft-signed layer that provides copy-on-write for a boot volume is the VHDX differencing mechanism (native boot).
2. Microsoft documents native VHDX boot and differencing disks, but says BitLocker cannot protect the host volume or volumes inside the VHD, and recommends differencing disks only for dev/test.
3. Client Windows has no revert-to-shadow-copy (Server-only).
4. WinPE redistribution by an ISV is unresolved; WinRE can unlock BitLocker only if unmodified.

## Decision

Adopt a two-engine strategy, with the engines selected per device by a hard preflight check:

**Engine A (primary for non-BitLocker-mandated devices): VHDX base + disposable differencing child.**
Layout: ESP + host NTFS partition holding `base.vhdx` (fixed, read-only in normal operation), child A and child B differencing files, ThawSpace storage, and previous bases. The running OS lives in the chain. While booted from child X, the engine creates a fresh child Y from the base, then points the persistent BCD default at Y. The next boot, including after power loss, always starts clean. Thaw = BCD default points at `base.vhdx` directly; children are discarded and recreated at refreeze. Baseline versioning = retain prior base files. ThawSpace = folders or VHDXs on the host volume, outside the chain.

**Engine B (research track, for BitLocker-mandated devices): offline revert via the device's own WinRE**, only if the spike shows (a) the TPM auto-unlocks the OS volume in the chosen recovery environment without recovery-key prompts and (b) restore is complete and resumable. Until then BitLocker-mandated devices are declared unsupported rather than silently downgraded.

Rejected as primary: shadow-copy revert (Server-only), Reset-this-PC, Hyper-V/Sandbox/Shared-PC (not C: restoration), UWF (excluded and not on Pro).

The decision for Engine A is conditional on the validation gates below. If gate 1 or 2 fails the decision reverts to Engine B alone.

## Alternatives considered

| Alternative | Why not primary |
|---|---|
| UWF | Not on Pro; owner excluded |
| VSS revert | Client has none (RevertToSnapshot "None supported" client) |
| Offline WinRE revert (B) | Slow per boot or complex; WinPE licensing; BitLocker unlock uncertain; correctness risk; kept as second engine |
| Windows Reset | Not a restore of the customised baseline; minutes-to-hours |
| Hyper-V guest as the user OS | Host unprotected; peripheral and GPU limits; double licensing |
| Windows Sandbox | Apps only |
| Shared PC mode | Account cleanup only |
| ReFS block cloning / Dev Drive | File-level on non-system volumes |
| Own driver | Violates the certificate-free requirement |

## Assessment of the candidate (Engine A), honestly

Strengths
- No driver, no certificate; boot chain and storage stack are all Microsoft inbox components.
- Whole-C: semantic: registry, services, profiles, installed software revert together.
- Revert is near-instant (create a differencing child).
- Base is read-only while chained; a corrupt child is disposable.
- A/B plus `default` flip gives clean-boot-after-power-loss by construction (if the flip is atomic; BCD writes are not documented as atomic. Spike).

Weaknesses
1. BitLocker: Microsoft states the host volume and volumes inside the VHD cannot use BitLocker. Engine A therefore cannot meet the BitLocker requirement for the OS volume. Data-only volumes can be BitLocker'd but lose auto-unlock because the OS drive is not BitLocker-protected.
2. Tamper: a local admin can edit BCD (on an unencrypted ESP), run diskpart/mountvol on the host volume, delete or replace the base or children. Offline attackers can read or replace everything.
3. Feature updates and in-place upgrades on a native-boot VHDX: no Microsoft support statement; community reports conflict. Cumulative updates have regressed native VHDX boot at least once in reports. New-base-from-image is the safe path and costs a rebuild.
4. Conversion of existing installs: requires a host partition and VHDX layout, so shrink and repartition or reinstall, remove BitLocker first, capture via DISM or Disk2vhd (Disk2vhd refuses BitLocker volumes and has dated OEM licence language; attaching its output on the source PC changes disk signature). Highest field-risk item.
5. Disk space: fixed base (used size) + child growth + pagefile (outside the VHD, on the host) + each retained baseline. Exhaustion of the host volume mid-session produces guest write failures; differencing children cannot be preallocated.
6. Performance: no published data; Microsoft favours fixed disks for performance and calls differencing dev/test only. Must be measured (boot, random IO, fragmentation). 4Kn disks unverified.
7. HVCI with VHD boot, WinRE inside the VHD, Fast Startup/hibernation under VHD boot: undocumented; must be proven.
8. Data drives: only C: is protected. A second protected volume needs a different technique.
9. Hibernate is unsupported; sleep works. Fast Startup behaviour must be checked.
10. Licensing: Windows EULA coverage for VHD boot on the licensed device is unverified. Needs legal review.
11. Microsoft support stance: the product would rely on a configuration Microsoft documents but does not recommend for production. Support cases against Microsoft may be refused.

## Validation gates (all required before Engine A ships)

1. Pro, Secure Boot ON, HVCI ON, TPM 2.0: native boot of base and child works; Memory Integrity reports enabled.
2. Create child B from base while booted from child A. Reliability of `default` flip under power-cut fuzzing (create, flip, delete phases).
3. Behaviour on host-volume exhaustion and defined guard rails.
4. Cumulative update cycle in thaw; documented procedure for new-base replacement for feature updates.
5. Fallback boot path and repair when child/BCD is corrupt.
6. Measured overhead versus same-hardware conventional install, 512e and 4Kn.
7. Legal sign-off on Windows EULA/VHD boot; if conversion uses Disk2vhd or WinPE, sign-off on those terms.

## Capabilities that CANNOT be reproduced under the constraints, and strongest alternative

| Capability | Why it cannot be reproduced | Strongest alternative |
|---|---|---|
| Full-disk BitLocker on the protected OS volume while using native VHDX | Microsoft: BitLocker cannot protect the host volume or volumes inside a VHD | Engine B (OS volume stays BitLocker'd) if WinRE unlock proves workable; else declare BitLocker-mandated devices out of scope; protect data on a separate BitLocker data volume with password protector |
| Resistance to a local administrator tampering with the protection | No kernel filter; BCD, host volume and ESP are editable by admins | Restrict admin rights (users not admins), application control (WDAC/AppLocker) to block bcdedit/diskpart/mountvol for non-IT, tamper-detection and re-assert at boot, document as best-effort. Strongest real fix would be own driver (excluded) |
| Offline-attack resistance of the baseline (replace or read base.vhdx) | Host volume cannot be BitLocker'd | Physical security, UEFI password and boot order lock, measured integrity check of base hash at boot (detects, not prevents) |
| Per-file/per-folder write-through exclusions on C: with live overlay semantics | No write filter | Redirect user data to ThawSpace or redirected folders (folder redirection, known paths); accept that arbitrary exclusions on C: are impossible |
| Freezing arbitrary secondary data drives at block level | Only the VHD chain is copy-on-write | Place such data in additional differencing VHDX mounted by a boot task (still no driver), or offline restore of those volumes via Engine B |
| Updating via an in-place feature upgrade while frozen | Unsupported/unknown on VHDX | Replace the base with a new image-built baseline (maintenance window), keep prior base for rollback |
| Hibernate and Fast Startup | Hibernation unsupported with native VHDX | Sleep and cold boot; disable Fast Startup |
| Instant freeze of an existing installed OS without repartition | Needs the host layout | Staged conversion tool; or reinstall to VHDX |
| Deep-Freeze-style "unattended full lockdown" | Same admin-tamper limit | Managed policy plus Engine A with hardening |
| Seamless conversion of BitLocker-protected existing PCs | Must decrypt first | Maintenance workflow with explicit security downgrade approval, or Engine B |

## Consequences

- Positive: a driverless, Microsoft-signed-path product that delivers real reboot-to-restore on Pro.
- Negative: security posture on Engine A devices is lower than BitLocker'd fleets and this must be shown to customers plainly (no marketing claim of "BitLocker compatible" for Engine A).
- Negative: heavy validation burden; unsupported areas (feature updates, HVCI on VHD, WinRE in VHD) can invalidate the engine.
- The product must ship an explicit Compatibility Check (BitLocker present, edition, Secure Boot/HVCI state, free space, disk type, sector size, Zone.Identifier on base) that blocks installation rather than degrading.
- Engineering must keep the engine behind a stable interface so Engine B (or a future approved driver) can replace it without UI/policy changes.
- Customer-facing docs must state: BitLocker is not available on Engine A OS/host volumes.

## Unverified items this ADR depends on

See FEASIBILITY_INVESTIGATION.md section 8. Most important: edition matrix for native boot on Pro (community only), HVCI on VHD boot, feature-update behaviour, performance data, Windows EULA on VHD boot, WinPE redistribution terms, Deep Freeze's current BitLocker/Secure Boot behaviour.

## Related documents (security, risk, delivery)

- `THREAT_MODEL.md`: STRIDE threat model of the `vhdx` architecture.
- `RISK_ASSESSMENT.md`: risk register.
- `ROADMAP.md`: phases and exit gates to production.
- `DEPLOYMENT_AND_MIGRATION.md`: deployment, migration, rollback, runbooks.
- `SECURITY_AND_LICENSING_ASSESSMENT.md`: reliance, Secure Boot/HVCI, licensing questions.
- `DEEP_FREEZE_COMPARISON.md`: feature comparison.
- `PRODUCTION_READINESS_REPORT.md`: current status and open gates (verdict: EXPERIMENTAL).
