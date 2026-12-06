# DMS Freeze: Architecture Comparison

Companion to FEASIBILITY_INVESTIGATION.md (evidence and URLs live there; section numbers refer to it). Date: 2026-11-30. Nothing here is lab-tested.

Legend: **Y** meets, **P** partially / with caveats, **N** cannot, **?** unknown until a spike proves it. "[doc]" = backed by a Microsoft page, "[inf]" = my inference.

## Architectures compared

- **A. VHDX base + per-boot differencing child** (the coordinator's candidate): physical partition holds base.vhdx and children A/B, BCD alternates.
- **B. Offline revert from WinRE** (own WinRE tooling or the existing on-disk WinRE; file-level diff via NTFS journal, or image re-apply).
- **C. UWF** (reference only; excluded by owner, not on Pro).
- **D. Hyper-V "OS in a VM"** with differencing disk (reference).
- **Deep Freeze** column: what Faronics documents. Mechanism details of Deep Freeze were not verified; cited facts only.

## Requirement matrix

| Requirement | A. VHDX base+child | B. Offline WinRE revert | C. UWF (ref) | D. VM (ref) | Deep Freeze (Faronics docs) |
|---|---|---|---|---|---|
| No own kernel driver / no cert | **Y** [doc: inbox vhdmp/FsDepends, MS-signed boot chain] | **Y** (user-mode tools in MS WinRE) but custom WinPE image: see licensing | Y (Microsoft) | Y | Unknown (product ships its own components; not verified) |
| Available on Pro | **P** works per community, no official edition matrix; Home no [sec 1.2] | **Y** | **N** (Home/Pro No) [doc] | Y (Pro/Ent/Edu) [doc] | Yes; Windows 10/11 supported per spec sheet |
| Full C: restoration (files, registry, services, profiles) | **Y** (entire volume reverts) [inf from design] | **Y** if restore is complete incl. ACLs, ADS, hardlinks, reparse; hardest part | Y | Guest C: only | Unknown detail; product goal is full |
| Data drives (frozen or thawed per drive) | **P** only C: is in the chain; other partitions are normal and unprotected unless a separate mechanism is added; data drives frozen is **N** | P (could restore other volumes offline too, slow) | P (per-volume) | N | Documented: drives Frozen by default, can be thawed per drive |
| Freeze / Thaw / Thaw N reboots | **Y** thaw = boot base directly; "thaw N" = count in a boot-time service; reliability of counter depends on the service surviving [inf] | P (count held by boot tool) | Y | Y | Documented concept (Thawed/Frozen/Locked) |
| Next-boot mode switch | **Y** persistent via BCD `/default`, one-shot via `bcdedit /bootsequence` [doc] | Y | Y | Y | Boot Control (secondary) |
| ThawSpace-like persistent store | **Y** folder or separate VHDX on host volume outside chain [inf]; host volume is unencrypted | **Y** separate partition/folder excluded from restore | Y via exclusions | Y | ThawSpace 16 MB-1024 GB [secondary] |
| Large sessions (days of heavy writes) | **P** child grows to host free space; no pre-allocation for differencing [doc]; fragmentation | **Y** (nothing buffered; cost paid at restore) | P (overlay size) | P | Needs 10% free space [secondary] |
| Exhaustion behaviour | **N/?** child cannot grow: guest I/O errors, possible bugcheck; mitigation = monitor free space, warn, auto-reboot [inf] | n/a | Warn/reboot | same as A | Unknown |
| Baseline versioning | **Y** keep prior base.vhdx files; each needs a matching child chain; cost = full size per version | **P** each baseline = another image/store | N | Y via checkpoints | Unknown |
| Emergency recovery (corrupt child, bad BCD, base failure) | **P** need a fallback boot entry + an offline repair path outside the VHDX; WinRE in VHD unverified [sec 1.7] | **P** bricks if WinRE entry/BCD damaged | Y (safe mode off) | Y | Unknown |
| Updates in maintenance (Windows Update, apps) | **P** thaw, patch base, refreeze (children recreated). Cumulative: community-OK, one known CU regression [secondary]. Feature update: **unsupported/unknown** [sec 1.6] | **Y** (patch live OS in thaw; no VHD layer) | Y (servicing mode) | Y | Documented Maintenance mode (secondary) |
| Offline operation (no server) | **Y** | **Y** | Y | Y | Y (local) |
| **BitLocker on OS volume** | **N** documented [doc]: host volume and VHD volumes cannot be BitLocker-protected. Data-only volume BitLocker OK but no auto-unlock [doc] | **P/?** OS volume stays BitLocker; WinRE auto-unlock needs unmodified WinRE and PCR7; custom WinPE likely asks for recovery key [sec 5] | Y (volume unaffected) | Host can have BitLocker | Support added in 7.61 (old note) [secondary]; current unverified |
| Secure Boot ON | **Y?** no known requirement to disable; [inf] test | **Y** (MS-signed WinRE/WinPE) [inf] | Y | Y | Faronics Cloud incident required disabling Secure Boot once (secondary) |
| HVCI/Memory Integrity ON | **?** inbox drivers only; no official statement for VHD boot [sec 1.5] | **Y** (OS untouched) | Y | Y | "Compatible with Core Isolation" (Faronics spec) |
| Performance (steady state) | **P/?** no published data; Microsoft recommends fixed over dynamic/differencing "to increase performance" [doc] | **Y** native NTFS | Y/overlay costs | P | Unknown |
| Performance (reboot-to-restore time) | **Y** seconds (create child) [inf] | **N/P** WinRE boot + restore of changed data; minutes worst case [inf, unmeasured] | Y | Y | Unknown |
| Power-loss safety | **Y/P** base read-only; child disposable; A/B means any cut yields a clean boot if BCD flip is atomic; child corruption possible (dynamic disk caveat [doc]) so fallback needed | **P** must make restore resumable and idempotent | Y | P | Unknown |
| Tamper resistance vs local admin | **N** admin can run bcdedit/diskpart, assign letter to host volume, delete or edit files/ESP. Policy hardening only [inf] | **N** same: BCD/WinRE entry editable, journal deletable | P (UWF cmd needs admin) | P | Faronics uses its own driver (not verified); assumed stronger |
| Tamper resistance offline (stolen/boot USB) | **N** nothing encrypted on host; base replaceable | P if OS volume BitLocker'd and baseline inside it | Y with BitLocker | Y with host BitLocker | Y with BitLocker if used |
| Conversion of existing installs | **P** hard: needs new partition layout, shrink, image capture (DISM or Disk2vhd; Disk2vhd refuses BitLocker, licence text dated, disk-signature trap) [doc]; BitLocker must be removed first | **Y** (in place; add recovery entry + baseline) | Y | N | Y (install over existing) |
| Disk space | 1x base (fixed, whole used size) + child growth + pagefile outside + prior baselines | 1x baseline copy/store + journal | Overlay RAM/disk | 2x | ~10% free [secondary] |
| Licensing risk | Windows EULA for VHD boot unverified; P2V of OEM licences [doc dated] | WinPE redistribution unresolved [secondary] | none | guest licence | n/a |
| Maturity / Microsoft stance | Documented feature; differencing "dev/test only" [doc]; not a product pattern | Custom, no precedent from Microsoft | Supported | Supported | Commercial product |

## Reading the table

- Only architecture A gives instant, near-atomic whole-C: revert without a driver, which is the closest match to the Deep Freeze experience. Its blocking defect is the documented BitLocker prohibition on the OS volume, plus unverified feature-update, HVCI and performance behaviour.
- Architecture B keeps the BitLocker OS volume in principle, but trades speed, adds hard correctness work (complete NTFS restore semantics), and has an unresolved WinPE licensing and WinRE-unlock problem.
- Neither A nor B can stop a local administrator from tampering. A kernel-level filter is what normally closes that gap, which is exactly what the constraints forbid.
- Neither A nor B freezes secondary data drives. A needs an additional mechanism (e.g. per-drive restore or folder redirection); B can restore other volumes offline.
