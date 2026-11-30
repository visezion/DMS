# Feature comparison: DMS Native Protection vs Deep Freeze vs DMS Kernel Protection vs UWF

Status: 2026-11-30. Rules for this table: Deep Freeze facts come only from the Faronics sources listed below and are graded; anything else is **unknown** (not verified in this study). No performance numbers are stated for any product: DMS products are **not yet benchmarked**. Deep Freeze's internals (driver, mechanism) were not verified. This is not a claim that DMS Native Protection matches Deep Freeze; in several rows it does not.

Faronics sources used (as recorded in `FEASIBILITY_INVESTIGATION.md` section 7, secondary via search of faronics.com, not re-fetched here):
- F1: Deep Freeze product spec sheet https://www.faronics.com/document-library/document/deep-freeze-product-spec-sheet : Windows 7, 8.1, 10 (to 22H2) and 11 (to 26H2), Server 2008 R2 to 2025; ThawSpace 16 MB to 1024 GB; compatible with Core Isolation; needs 10% free space.
- F2: Deep Freeze 7.61 release note https://faronics.kayako.com/article/386-deep-freeze-7-61-released : BitLocker support added in that release (old note; current status not verified).
- F3: Concepts recorded in the comparison doc as documented by Faronics: Frozen/Thawed/Locked drive states; drives Frozen by default and thawable per drive; Maintenance mode; Boot Control; a Faronics Cloud incident once required disabling Secure Boot (secondary).

DMS columns: Native Protection = `vhdx` provider (experimental); Kernel Protection = `native` provider with `DmsFreezeFlt` (research, test-signed in the lab); UWF = Microsoft Unified Write Filter provider (optional, production-grade in the engine but not available on Pro).

| Capability | DMS Native Protection (`vhdx`) | Deep Freeze (Faronics) | DMS Kernel Protection (`native`, research) | UWF (optional) |
|---|---|---|---|---|
| Mechanism | Boot from disposable differencing child of a read-only baseline VHDX; BCD switch | Unknown (not verified) | Own filter driver, RAM or disk overlay | Microsoft write filter overlay |
| Needs own kernel driver / certificate | No | Unknown | Yes (needs EV/WHQL path; test-signing only in lab) | No |
| Windows editions | Pro, Education, Enterprise expected (Pro by community reports; no Microsoft matrix); Home no | Windows 7 to 11 per F1; edition detail unknown | Any edition in principle; lab only | Enterprise, Education, IoT; **not Pro/Home** (Microsoft) |
| Restore scope | Whole C: (files, registry, services, profiles) via child discard. Lab-verified: file, HKLM key, scheduled task gone after restart | Unknown detail; product goal is full restoration | Per protected volume. Lab 4b: data volume E: only; system volume not lab-verified | Whole volume overlay |
| Other drives | Only C:. Others unprotected (needs a separate mechanism) | Per-drive Frozen/Thawed documented (F3) | Per volume (data volume lab-verified) | Per volume |
| ThawSpace / persistent folders | Folder(s) on the host volume outside the chain (`\DMSNative\persist`). Lab: file persisted. Dashboard persistent folders: **not implemented**; no ThawSpace-like sized virtual volume | ThawSpace 16 MB to 1024 GB (F1) | Persistent spaces designed; status not lab-verified | File/registry exclusions |
| Exclusions on C: | Not possible (no filter): redirect data instead | Unknown | Designed (exclusion engine) | Yes (file and registry) |
| Thaw modes | Frozen, Thawed, Thawed for N restarts (engine-counted), maintenance (thaw child promoted to next baseline; discard); two restarts needed to refreeze | Frozen/Thawed/Locked states and Maintenance mode documented (F3); detail unknown | Frozen/thawed lab-verified on data volume | Frozen/thawed; servicing mode |
| Maintenance / updates | Thaw, patch, refreeze (promotion). Cumulative updates not yet validated; feature updates unsupported/unknown | Maintenance mode (F3); detail unknown | Thaw and update; driver update only in thaw | Servicing mode |
| Baseline versions and rollback | Yes (chain of versions, `keep_versions`, rollback by provider; consolidation not implemented) | Unknown | No | No |
| Central console | DMS dashboard (signed commands, RBAC, approvals, audit, recovery codes) | A console exists (not verified here); Faronics Cloud mentioned (F3); features unknown | DMS dashboard (lab-driven) | DMS dashboard |
| Offline operation | Yes (no server needed; local engine) | Unknown | Yes | Yes |
| BitLocker on the protected volume | **No** (Microsoft: host volume and VHD volumes cannot use BitLocker) | BitLocker support added in 7.61 (F2, old; current unverified) | Supported in principle (volume unaffected), not lab-verified | Supported per Microsoft (not re-verified) |
| Secure Boot | No DMS code in boot path; **not yet lab-verified ON** | Unknown (a Faronics Cloud case needed Secure Boot disabled once, secondary) | Lab used test-signing with Secure Boot OFF; production signing needed | Yes |
| Memory Integrity (HVCI) | **Not yet lab-verified** | Compatible with Core Isolation (F1) | Driver built for HVCI (PE layout checks); not run with it ON | Yes |
| Power-loss safety | Designed (A/B children); fakes only, **hard reset campaign not yet run**; thaw/promotion path exposed to dynamic VHDX corruption | Unknown | Overlay discarded; RAM overlay lost at power loss by design | Overlay discarded |
| Resistance to local admin | **Low**: BCD and host volume editable; detection and repair only | Unknown (assumed driver-based; not verified) | Potentially higher (a driver can enforce); not tested adversarially | Admin can disable with `uwfmgr` |
| Resistance to offline attacker | **None**: unencrypted host volume, baseline replaceable | Unknown | Depends on BitLocker | With BitLocker |
| Free-space needs | Baseline + child growth + page file + retained versions; exhaustion handling untested | 10% free space needed (F1) | Overlay memory/disk | Overlay |
| Hibernate / Fast Startup | Hibernation unsupported (Microsoft); Fast Startup unverified | Unknown | Fast Startup disabled by the engine in lab | Not verified here |
| Performance | **Not yet benchmarked** | Unknown | **Not yet benchmarked** | Unknown (not benchmarked here) |
| Conversion of existing PCs | Needs partition layout and baseline (reinstall or image apply; BitLocker off; OEM licensing risk with Disk2vhd) | Install over existing (documented concept in comparison doc, unverified) | Install driver, filter volumes | Enable feature |
| Microsoft support stance | Differencing disks "dev/test" only per Microsoft; unusual for production | Commercial product | Unsigned/test-signed only | Fully supported feature |
| Maturity here | EXPERIMENTAL, one-VM lab proof | Commercial | Research | Production in engine; hardware coverage per Microsoft |

## Reading the table

- DMS Native Protection's real advantages: no driver or certificate, full-C: semantics, instant restore, baseline versions, DMS central management with signed commands and audit.
- Its real gaps compared with a kernel-filter product: no BitLocker, weaker tamper resistance (admin and offline), no exclusions or ThawSpace-style volumes, only C:, update caveats, support stance, and no benchmark or production evidence.
- Every "unknown" for Deep Freeze above is a gap in this study, not a statement that the feature is absent.
