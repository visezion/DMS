# DMS Native Protection (`vhdx`): Roadmap to production

Status: 2026-11-30. The plan is organised by phases and exit gates, not dates; no schedule is claimed because none can be justified yet. A phase does not start until the previous gate is passed, except where stated.
Current position: end of Phase 0, inside Phase 1 (functional lab proof on one VM, Secure Boot OFF). The product is EXPERIMENTAL.

Rules for all phases: evidence is recorded in `TEST_RESULTS.md`-style tables with machine, build, firmware settings and raw logs; benchmark numbers are recorded only when measured; physical hardware is used only on PCs the owner approves in writing as test devices.

## Phase 0: design and feasibility (done)

Feasibility, ADR-0001, provider design/contract, provisioning command, fakes-based tests, first lab proof (see `PRODUCTION_READINESS_REPORT.md`).

## Phase 1: lab VM validation

Environment: VMware (and then Hyper-V) VMs with UEFI, vTPM, **Secure Boot ON**, **Memory Integrity ON**, Windows 11 Pro retail/GA build (not only build 26300), Windows 10 22H2 Pro, plus Education/Enterprise where available.

| Step | Work | Pass criteria |
|---|---|---|
| 1.1 | Re-run provisioning and boot with Secure Boot ON and HVCI ON (G1) | Boots base/child/thaw; Memory Integrity reports On inside the child; no Secure Boot violation; recorded `msinfo32`/`Get-CimInstance Win32_DeviceGuard` output |
| 1.2 | Engine 0.4.1 re-verification: unconfigured frozen child no longer reported `unsupported`; all lab-found bugs have regression tests | Tests green; lab re-run of fixed cases |
| 1.3 | Restart cycles: 1,000 frozen restarts (scripted, with a marker written each session) | 0 boots failing; every session starts without the previous session's marker; `next_child_ready` true after each start; no unexplained `child_rotation_failed`; time-to-ready distribution recorded |
| 1.4 | Power-loss cycles: 100 hard resets (hypervisor "reset", not guest shutdown) with randomised timing across: idle frozen, rotation, thaw creation, refreeze steps 1 and 2, promotion move, discard, rollback | 0 unbootable outcomes; every outcome is one of the states predicted in `VHDX_PROVIDER_DESIGN.md` section 5; no loss of a completed thaw; the early-boot window outcomes counted |
| 1.5 | Host exhaustion: fill the host volume in a frozen session and during thaw; at critical thresholds; during rotation | Defined behaviour: reports, forced restart discards the session, no unbootable state, engine recovers once space exists; document guest-visible failures |
| 1.6 | Updates in maintenance: cumulative update in thaw, refreeze, restart; baseline rollback to the previous version; new-baseline rebuild instead of feature update; attempt (negative test) of a feature update in thaw | Cumulative update persists across refreeze; rollback returns the previous state; feature-update result documented as supported/unsupported |
| 1.7 | Tamper tests (T3/T4 in `THREAT_MODEL.md`): `bcdedit /default`, `/bootsequence`, delete a DMS entry, delete `child-b`, delete/replace a non-running baseline version, edit control, stop the service, boot the baseline entry directly, Zone.Identifier on base, fill host | Each: detected and reported as specified; repair restores BCD within one upkeep period; unrepairable cases documented as such; list of what is NOT prevented confirmed |
| 1.8 | Identity/enrolment: domain join, Entra join/Intune, activation, TPM-bound secrets, BitLocker data volume, sleep, Fast Startup | Documented support matrix |
| 1.9 | Recovery drills: corrupt BCD, corrupt control, corrupt child, missing host letter; recovery through the service OS and `--undo` | Documented, repeatable; each drill timed |
| 1.10 | Benchmarks (boot time, rotation, refreeze, storage random/sequential IO, fragmentation) against a same-VM conventional install | Numbers published only with method and raw data. **Not yet benchmarked.** |

**Gate G1 (exit of Phase 1):** 1.1 to 1.9 pass on Windows 11 and Windows 10, with Secure Boot ON and Memory Integrity ON; open defects triaged; no data-loss or unbootable outcome unexplained; legal review of licensing started.

## Phase 2: physical hardware pilot (owner-approved test PCs only)

Preconditions: G1 passed; service OS entry retained; written recovery plan per PC; a disk image backup of each pilot PC; BitLocker off with the owner's explicit acceptance of the security downgrade.

Matrix (minimum): Intel and AMD platforms; SATA SSD, NVMe, HDD; 512e (and 4Kn if available); at least two OEM vendors' firmware; TPM 2.0; with and without Modern Standby/S3; Windows 10 and 11 Pro; one Education or Enterprise.

Work: repeat 1.1 to 1.9 and 1.10 on hardware (restart cycles reduced to a justified number per device, power-loss cycles by real power pull on a UPS-less test bench), driver/OEM-update behaviour, firmware updates, GPU and peripheral behaviour, sleep/wake, Windows Update in the field cadence, USB boot attempts, firmware-password tests.

**Gate G2:** all pilot PCs complete the cycles with zero unbootable outcomes unexplained; measured performance compared with the conventional install is published and accepted by the owner; support matrix written; any NVMe/4Kn/OEM-specific failure fixed or marked unsupported.

## Phase 3: DMS Recovery Provider (WinRE-based offline repair and rollback)

Goal: a recovery path that does not depend on a surviving service OS. Uses the device's own WinRE, customised only as Microsoft documents (https://learn.microsoft.com/en-us/windows-hardware/manufacture/desktop/customize-windows-re; **content of that page not re-verified in this session**). No WinPE shipped.

Open questions to answer first (spikes): can a custom WinRE tool be added without breaking the WinRE signature/trust state; does WinRE boot when the OS lives in a VHDX (WinRE location and BCD recovery entry); does BitLocker matter (not applicable to the VHDX host, but relevant for other volumes); how does the recovery entry survive feature updates.

Deliverables: offline provisioning/`--undo`/repair commands runnable in WinRE (`--source-entry` already exists for this), BCD and control repair, chain verification, rollback to a baseline version, reporting after recovery. Status 2026-12-05: implemented as a customer-built WinPE ramdisk instead of WinRE (`RECOVERY_PROVIDER_DESIGN.md`), extended for golden images (section 15 there: import, personalization, capture arming from the standalone console, bare metal from a USB kit; engine 0.7.0, driven by the DMS Imaging agent jobs of agent 1.8.0); pilot, not yet run on a machine.

**Gate G3:** recovery drills (1.9) pass from WinRE with the service OS entry removed, on VM and on pilot hardware.

## Phase 4: baseline consolidation

Flatten long chains into a new standalone base while frozen (merge on a copy, verify, then re-parent children); prune obsolete versions; resumable and power-loss tested; `consolidation_recommended` already reported at depth 8.

**Gate G4:** consolidation under power-loss fuzzing never damages the live chain; measured effect on boot/IO recorded.

## Phase 5: feature-update rebuild pipeline

Replace in-place feature updates by building a new baseline: capture/build a new reference image (DISM), inject engine/agent, validate in a test child, distribute and install as a new base version (versioned, rollbackable). Includes size/bandwidth handling and the maintenance workflow in the dashboard.

**Gate G5:** a Windows feature-update cycle (for example 23H2 to 24H2, whichever is current) completed on the VM and pilot set via the pipeline with rollback tested; unattended in-place feature updates blocked by policy.

## Phase 6: fleet provisioning pipeline

Conversion tooling (partition layout creation, baseline apply, `vhdx provision`), compatibility check (BitLocker, edition, Secure Boot/HVCI state, free space, sector size, Zone.Identifier), dashboard policy (`workstation_protection` with `provider: "vhdx"`, `baseline.keep_versions`, `host_space`, persistent folders), wire commands `baseline_list`/`baseline_rollback` with RBAC and approvals, alert rules for the five report errors, release signing for artifacts, install of engine/agent inside the baseline, documentation and runbooks (`DEPLOYMENT_AND_MIGRATION.md`).

**Gate G6:** pilot of 10 or more owner-approved PCs through the pipeline with an operator who did not write the code; every runbook executed from the document; no manual undocumented steps.

## Phase 7: security and legal closure

Threat model validated by the tamper campaign; WDAC/AppLocker policy shipped and tested; third-party/independent security review; code-signing of installers; legal sign-off on the items in `SECURITY_AND_LICENSING_ASSESSMENT.md`; Microsoft stance documented in customer terms; support policy.

**Gate G7:** security review findings closed or accepted by the owner; legal sign-off recorded.

## Acceptance criteria for "limited production" (all required)

1. G1 to G7 passed and recorded.
2. Zero unexplained unbootable outcomes in the restart (1,000) and power-loss (100) campaigns, on VM and on pilot hardware.
3. Secure Boot ON and Memory Integrity ON verified on every supported hardware class and Windows version.
4. Measured, published performance and space overhead.
5. Customer-facing documents state: not BitLocker-compatible, admin/offline tamper limits, unsupported identity scenarios, Microsoft's dev/test statement for differencing disks.
6. Rollback and recovery procedures proven from the document.
7. Legal sign-off on licensing.
8. Owner's written acceptance.

Until these hold, the verdict stays EXPERIMENTAL.
