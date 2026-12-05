# DMS Freeze - Feature Parity Matrix

Status: set at integration, 2026-11-28, from the code in this repository. **No row is hardware-verified.** The code behind every
"Implemented" row has automated tests (fakes and read-only probes) and has never run on a protected Windows machine. See
`IMPLEMENTATION_STATUS.md` and `TEST_RESULTS.md`.

## Purpose and limits

This matrix compares what the vendor **documents** for two commercial products with what DMS Freeze plans to offer, and records
what the DMS Freeze code does today.

- Compared products: Faronics Deep Freeze Enterprise (on-premises console) and Faronics Deep Freeze Cloud (cloud console).
  Product names appear only to identify what is being compared.
- DMS Freeze is an original implementation. No vendor code, text, logos or look-and-feel are used. Vendor wording is
  paraphrased. Quoted strings are short feature labels (five words or fewer).
- A feature is "documented" only when a vendor page or guide describes it. Absence from the documents is reported as
  "not found", which is not proof the product lacks the feature.
- Parity is not a goal in itself. Rows marked "Out of scope" are deliberate, and several DMS Freeze items have no vendor
  counterpart.
- DMS Freeze does not claim feature parity with either product. The rows marked Partial, Not implemented or Blocked are the gaps, and the
  rows marked Implemented describe code that has not been run on a protected machine.

## Sources

All sources were accessed on 2026-11-27. "Web" means the page was fetched and read for this matrix. "Guide" means the
claim comes from the printed page of a PDF guide as extracted during research; the PDFs were not re-read when this file was
written, so treat guide citations as one verification step weaker than web citations.

| ID | Source | URL | Notes |
|---|---|---|---|
| FE-WEB | Deep Freeze Enterprise product page | https://www.faronics.com/products/deep-freeze/enterprise | Web, re-fetched. Lists Windows 11 up to 25H2. Edition check marks did not survive text extraction. |
| FC-WEB | Deep Freeze Cloud product page | https://www.faronics.com/deep-freeze-on-cloud | Web, re-fetched. Three tiers plus add-ons; tier-to-feature mapping is not machine-readable. |
| FE-UG | Deep Freeze Enterprise User Guide (PDF, 204 pages, "Last modified: 2026", content matches version 10.20) | https://www.faronics.com/assets/DFE_Manual.pdf | Guide. Library page: https://www.faronics.com/en-uk/document-library/document/deep-freeze-enterprise-user-guide_en-uk |
| FC-UG | Deep Freeze Cloud User Guide (PDF, "Last modified: 2026") | https://www.faronics.com/assets/DFC_Manual.pdf | Guide. Library page: https://www.faronics.com/en-uk/document-library/document/deep-freeze-cloud-user-guide |
| FE-RN | Enterprise release notes (10.20.220.5844 dated 2026-09-29; 10.10.220.5788 2025-02-10; 9.0.220.5760 2024-06-26; 8.71.220.5734 2023-11-29) | https://www.faronics.com/en-uk/document-library/document/deep-freeze-enterprise-release-notes | Web. |
| FE-FH | Enterprise feature history | https://www.faronics.com/en-uk/document-library/document/deep-freeze-enterprise-feature-history | Web. |
| FE-SPEC | Deep Freeze product spec sheet (version 10.20) | https://www.faronics.com/en-uk/document-library/document/deep-freeze-product-spec-sheet | Web. |
| FC-DOC | Deep Freeze Cloud online help | https://docs.faronics.com/deep-freeze-cloud/ | Web; undated. `.../using-deep-freeze-on-demand/manage-schedules.md` was re-fetched for this matrix. |
| FE-DI | Data Igloo product page and "Retaining User Data" guide | https://www.faronics.com/products/data-igloo , https://www.faronics.com/en-uk/document-library/document/deep-freeze-retaining-user-data_en-uk | Web; guide undated. |
| FC-CON | Deep Freeze Cloud Connector | https://www.faronics.com/en-uk/deepfreeze-cloud-connector/ | Web. |
| MS-UWF | Unified Write Filter overview | https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/ | Web, re-fetched. Used for the DMS Freeze UWF provider column. |
| MS-EXC | UWF common exclusions | https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwfexclusions | Web, re-fetched. |
| MS-OVL | UWF overlay | https://learn.microsoft.com/en-us/windows/configuration/unified-write-filter/uwfoverlay | Web, re-fetched. |

**Not fetchable** (reported, not guessed): `faronics.kayako.com` knowledge base (HTTP 490), `support.faronics.com`
(page body only "Loading"), `docs.faronics.com/deep-freeze-enterprise/` (redirects to a GitBook shell without content),
`https://www.faronics.com/products/deep-freeze/cloud` (returned unrelated privacy-policy text),
`https://www.faronics.com/products/deep-freeze/data-retention` (404).

**Versions.** Enterprise 10.20 is the newest documented. No Deep Freeze Cloud product, service or agent version number
appears in any document read, and no Cloud release notes were found. Cloud guide content lacks several 10.20 options, so the
Cloud service is probably older than Enterprise 10.20 (inference).

## Status values

| Status | Meaning |
|---|---|
| Implemented (not hardware-verified) | The code exists and automated tests cover it. It has never run on a protected Windows machine. |
| Partial | Part of the feature exists. The note names what is missing. |
| Not implemented in this build | The code refuses the request (for example the engine answers `invalid_request`) or switches the feature off. |
| Not implemented (later phase) | Not written. It belongs to a later phase of `DEVELOPMENT_ROADMAP.md`. |
| Blocked | An environment limit stops the work or its verification: no WDK, no signing certificate and no disposable test VMs (see `KNOWN_LIMITATIONS.md`). |
| Out of scope | A deliberate decision not to offer it. |

"For UWF" means the provider built on the Windows Unified Write Filter. "For native" means the block-level driver, which does not exist yet:
`freeze/driver` holds only a pass-through prototype that protects nothing (the engine's native provider only detects a driver).

---

## A. Protection modes

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Frozen: changes discarded at restart | Documented | Documented | `requested_mode = frozen` (contract 1.1). UWF provider first; native provider later. | Implemented (not hardware-verified) for UWF; Blocked for native | Vendor tasks fire only while frozen. [FE-UG p.131], [FC-UG p.66] DMS Freeze: mode `frozen`. The device is `protected` only after the provider reads the state back in the current session. |
| Thawed: changes kept | Documented | Documented | `thawed` | Implemented (not hardware-verified) | Same sources. |
| Thawed for the next N restarts | Documented; console keeps the machine thawed or thawed-locked for a chosen count (reported maximum 99; workstation-side limit not verified) | Documented | `thawed_restarts`, 1-50, exact semantics in contract 1.4 (boots 1..N thawed, boot N+1 frozen) | Implemented (not hardware-verified) | [FE-UG p.82, 131], [FC-UG p.66]. Added in Enterprise 8.60 per [FE-FH]. DMS limit differs from the vendor console; no conflict. DMS Freeze: counted once per new boot, 1 to 50, in the engine, the server and the pages. |
| Thawed Locked | Documented; restart thawed with keyboard and mouse disabled so changes arrive only remotely | Documented; two Cloud pages describe it differently (logon restriction vs keyboard and mouse lock) | `thawed_locked`: thawed, ordinary non-administrator interactive use restricted | Not implemented in this build | Semantics differ on purpose: DMS restricts ordinary interactive use, it does not lock input devices. [FE-UG p.70-72], [FC-DOC manage-schedules] (web, re-fetched: keyboard and mouse locked, files changeable remotely only) DMS Freeze: the engine refuses `thawed_locked` with `invalid_request` (no session restrictor). The pages show it disabled. |
| Lock or unlock keyboard and mouse without a restart | Documented | Documented | none | Out of scope | [FE-UG p.70], [FC-UG p.65] |
| Maintenance state or maintenance period | Documented as a status | Documented as a Maintenance Period that can also suspend chosen services | `maintenance` mode with an engine-owned deadline (contract 4.1) | Implemented (not hardware-verified) | [FE-UG p.71, 89], [FC-UG p.123-124]. DMS ends maintenance even if the agent or server is gone. DMS Freeze: the engine owns the deadline. When it passes, the engine re-requests the prior mode for the next boot and, by default, restarts the device when nobody is signed in (`on_deadline`, a 120-second countdown; the restart-loop guard can drop it). |
| Audit-only (observe, do not redirect) | Not found | Not found | `audit_only` (contract 1.1) | Not implemented in this build | DMS-specific. DMS Freeze: the engine refuses `audit_only` with `invalid_request` (no change auditor). The pages show it disabled. |
| Emergency recovery mode entered with a code | Not found as a mode | Not found as a mode | `emergency_recovery` via recovery code or signed command (contract 1.1, 7) | Partial | DMS-specific. Vendor equivalents are password and one-time-password recovery (section G). DMS Freeze: works through a recovery code (the server needs an approval). The signed-command route named in the contract is not offered: `set_mode` does not accept `emergency_recovery`. |
| State changes need a restart; passwords and tasks apply immediately | Documented | Documented | `restart_required`, `pending`, optional `restart` argument | Implemented (not hardware-verified) | [FE-UG p.63, 84], [FC-UG p.64, 75] |
| Windows versions | Windows 7, 8.1, 10 up to 22H2, 11 up to 25H2 (product page) or 26H2 (guide), Embedded 7/8.1, console on Server 2008-2025. ARM added in 10.20. | Windows 7, 8.1, 10 up to 22H2, 11 up to 25H2; servers 2016-2025 receive only the freeze service | UWF provider: Windows 10/11 Enterprise, Education, IoT Enterprise (see `WINDOWS_COMPATIBILITY.md`). Native provider: design stage. | Implemented (not hardware-verified) for UWF; Blocked for native | [FE-WEB] (web), [FE-UG p.15], [FE-SPEC], [FC-UG p.25]. Sources disagree on the Windows 11 ceiling (see "Contradictions"). Home, Pro and LTSC support level was not verified. DMS Freeze: the engine accepts an exact list of `EditionID` values and refuses the rest with `edition_unsupported`. Windows 11 support is an inference (see `KNOWN_LIMITATIONS.md`). |
| Disks and file systems | SATA/ATA/SCSI/IDE/SSD; FAT, FAT32, NTFS, ReFS; basic and dynamic disks; only local partitions can be frozen; 10% free space required | Partly documented | UWF provider: FAT and NTFS fully, exFAT without exclusions, no Storage Spaces, up to 16 TB; removable media never protected (MS-UWF). Native provider: NTFS first, design stage. | Implemented (not hardware-verified) for UWF; Blocked for native | [FE-SPEC], [FE-UG p.29, 33, 54], [FC-UG p.25, 126]. Vendor known issues include Storage Spaces, Hyper-V Generation 2 and FAT32 corruption [FE-RN]. DMS Freeze: the engine reports file system, size and free space per volume, and the diagnostics preflight fails for a removable or external volume. It has no Storage Spaces check; UWF decides. |
| Protect the master boot record / GPT | Documented ("Protect MBR/GPT") | Not found | none | Out of scope | DMS does not protect firmware, boot sector or the EFI system partition. UWF cannot protect hidden partitions. See `KNOWN_LIMITATIONS.md`. |
| BitLocker, UEFI and Secure Boot statements | Unclear: the guide is silent; one history entry says used-space-only BitLocker works on Windows 8; one fix concerns a recovery-key prompt after a Windows Update task | Not found | Verified in the VM lab only (tests T-17, T-18) | Blocked | [FE-FH 7.60], [FE-RN]. Nothing firmer is published. DMS Freeze: the engine reports BitLocker, Secure Boot and firmware facts read-only. Behaviour with them is untested: T-17 and T-18 have not been run. |
| macOS and Linux | Not found | macOS documented; "Deep Freeze Mac" is an add-on | Windows only | Out of scope | [FC-UG p.25, 210-217], [FC-WEB]. Linux appears only in a dual-boot known issue [FE-RN]. |

## B. Persistent storage (ThawSpace-like)

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Persistent virtual drive: size, count, drive letter, visible or hidden | Documented: 16 MB to 1024 GB each, up to eight, default letter T:, visible or hidden, host drive may be frozen or thawed. The product page also lists a configurable file system. | Size documented; count not stated | `persistent_spaces[]` in policy and report (contract 2, 3): id, label, drive letter, size, hidden, status | Partial | [FE-UG p.30-31], [FE-WEB] (web), [FC-UG p.127]. A ThawSpace file system choice was not verified in the guide. DMS Freeze: the server validates, stores and shows `persistent_spaces`, and the report carries them. The engine refuses every non-empty list with `provider_unavailable`, so no space is ever created. |
| Provisioning: create, format, attach, delete a persistent space | Documented: format and delete as console actions, schedule tasks and command-line switches; add takes effect at the next thawed restart | Format and delete documented | Create, format and attach a backing store (partition or virtual disk) under human approval ("storage formatting" is always human-approved, contract 8) | Not implemented (later phase) | [FE-UG p.84, 87, 187], [FC-UG p.262-263]. Virtual-disk creation is a forbidden command on the development host (contract 9); needs the VM lab. |
| Automatic growth | Documented (grows by 25% when free space falls to 25%, thawed only) | Not found | none | Out of scope | [FE-UG p.30], [FE-FH 8.60] |
| Resize | Not found | Not found | none | Out of scope | Neither product documents resizing. |
| Data kept across uninstall | Documented ("Retain", on by default) | Not found | Keep a persistent space on engine uninstall unless deletion is explicit | Not implemented (later phase) | [FE-UG] DMS Freeze: no persistent spaces exist. The engine uninstaller keeps the engine's own data directory unless `-RemoveData` is given. |

## C. Data retention and exclusions

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Choose which fixed drives are frozen | Documented (all frozen by default; clear a letter to thaw it) | Documented | `volumes[]` with `protect` | Implemented (not hardware-verified) | [FE-UG p.29], [FC-UG p.126] |
| External drives always thawed | Documented | Not found | External and removable media are never protected | Out of scope | UWF cannot protect removable drives (MS-UWF). |
| File and folder exclusions | Not found as a native feature | Not found | `file_exclusions` with a deny-list (contract 3). UWF provider only. | Implemented (not hardware-verified) | Vendor retains data only through thawed drives, persistent spaces and redirection. UWF applies exclusions after a restart and requires the folder to exist (MS-EXC). DMS Freeze: UWF provider only. The engine and the server both check the deny-list. The server mirror removes trailing dots and spaces and refuses alternate data streams and 8.3-looking names, but it cannot resolve short names or check junctions, so the engine is the enforcement point (`IMPLEMENTATION_STATUS.md` S-3). |
| Registry key exclusions | Not found | Not found | `registry_exclusions` with a deny-list. UWF provider only. | Implemented (not hardware-verified) | A block-level provider cannot exclude a single registry key; see `DRIVER_DESIGN.md`. DMS Freeze: UWF provider only. `domain_trust` uses `PersistDomainSecretKey`, not a registry exclusion. |
| Redirect folders, profiles or registry keys to a thawed target | Documented as the separate "Data Igloo" utility | Cloud policy service; tier not verified | none | Out of scope | [FE-DI], [FC-UG p.146-148]. Redirection needs NTFS and has its own restrictions. |
| Event-log retention in a dedicated space | Documented | Documented | none | Out of scope | [FE-UG p.55], [FC-UG p.140]. |

## D. Scheduling and maintenance

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Workstation tasks of six kinds (Windows Update, Restart, Shutdown, Idle Time, Batch File, Thawed Period) | Documented; stored on the machine, no overlap, five-minute gaps, user message up to five minutes, 15-minute minimum window | Documented | `protection_maintenance` tasks plus `power_action`, `notify_users`; backend schedules and blackout periods | Partial | [FE-UG p.34-47], [FC-UG p.129-135] DMS Freeze: maintenance tasks are package install, script (`run_command`) and inventory. `power_action` and `notify_users` are on-demand commands, not entries of a recurring schedule. There is no Idle Time task and no dedicated Windows Update task. |
| Windows Update task: download while frozen, restart thawed, apply, return frozen | Documented, with a six-hour cap and optional hidden cache | Documented | Windows Update runs as a `run_command` task inside a maintenance session; UWF servicing mode is an alternative on the UWF provider | Partial | [FE-UG p.35-38, 48-49], [FC-UG p.130-137]. The contract has no dedicated Windows Update task type. UWF servicing requires every user account to have a password (MS servicing page). DMS Freeze: only as a script task inside a maintenance session. UWF servicing mode can be set only through the engine's local API (`configure` with `servicing_mode`); the console, the agent and the server do not offer it. |
| Batch-file task | Documented | Documented | `run_command` task inside maintenance | Implemented (not hardware-verified) | [FE-UG p.43], [FC-UG p.132-133] DMS Freeze: the script's SHA-256 must be on the allow-list (`scripts.allowed_sha256`) or `scripts.auto_allow_run_command_hashes` must be on. |
| Idle-time restart or shutdown | Documented | Documented | none yet | Not implemented (later phase) | [FE-UG p.42] |
| Maintenance (thawed) period | Documented | Documented | Maintenance session with engine-owned deadline (`started_at + duration_minutes`) | Implemented (not hardware-verified) | [FE-UG p.45], [FC-UG p.134] |
| Restart and shutdown scheduling, user messages | Documented | Documented | `power_action`, `notify_users` (contract 4) | Partial | [FE-UG p.99-105], [FC-UG p.265-267] DMS Freeze: `power_action` (0 to 3600 s delay; the agent waits at least 10 s before any restart or shutdown) and `notify_users` work as commands. They are not recurring schedule entries. |
| Combination task (up to five tasks within 20 hours) | Documented | Documented (re-fetched) | The `tasks[]` list of a maintenance job | Implemented (not hardware-verified) | [FC-DOC manage-schedules] (web) DMS Freeze: up to 50 task intents per schedule or command. |
| Tasks keep running when the console is unreachable | Documented for workstation tasks; console tasks need connectivity | Not stated | Only the maintenance **deadline** is engine-local. Schedules are orchestrated by the server and agent. | Partial | A local schedule store is a later phase. DMS Freeze: once a window has started, the agent runs the signed tasks from its own saved state and retries posting the result for up to a day. A schedule still needs the server to open the window. |
| Blackout periods (no maintenance allowed) | Not found | Not found | Backend blackout periods | Implemented (not hardware-verified) | DMS-specific. DMS Freeze: checked when a window opens and again at dispatch. |

## E. Remote management and console

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Central console | Enterprise Console | Web console | DMS "Workstation Protection" module in the existing admin UI | Implemented (not hardware-verified) | DMS Freeze: twelve pages under `/admin/protection`, covered by HTTP-level tests. Nobody has opened them in a browser. |
| Configuration Administrator builds custom installers | Documented | Not applicable (policies in the web console) | Policy rule `workstation_protection` plus installer scripts | Out of scope | Different model: DMS configures through signed policy, not a per-site installer. |
| Communication-only agent ("Seed") | Documented | Not applicable | The existing DMS agent is the communication layer | Out of scope |  |
| Groups, tags, directory import | Documented (groups with filters, AD/LDAP import, tags) | Sites, groups, tags, policies | Existing static groups and assignments; dynamic groups are missing in the baseline | Partial | See `IMPLEMENTATION_STATUS.md` section 8. |
| Command-line control | Documented (DFC) | Documented on endpoints | Local console `dmsfreeze.exe` | Implemented (not hardware-verified) | [FE-UG p.184-187], [FC-UG p.141-143] DMS Freeze: `dmsfreeze.exe`; it needs an elevated prompt for every command. |
| Public API for automation | Not found | Not found | Admin API v1 plus protection endpoints (`API_DOCUMENTATION.md`) | Implemented (not hardware-verified) | Vendor offers command line, install switches, CSV generation and XML action files only. DMS Freeze: REST API under `/api/v1/protection` with Sanctum tokens. API login ignores MFA (finding F-14). |
| Remote launch and push-and-launch of programs | Documented | Documented | Existing software deployment and `run_command` | Out of scope |  |
| Launch RDP or VNC from the console | Documented | Documented | none | Out of scope | DMS removed remote support in commit `e59f827`. |
| Console roles and permissions | No role system found; passworded console connections | Roles (Super, Administrator, Reporting, Limited, Teacher, Remote Connect Only), scoping, AD and SAML sign-in | RBAC slugs `protection.view`, `.operate`, `.manage`, `.recovery`, `.releases` (contract 8) | Implemented (not hardware-verified) | [FE-UG p.75-80], [FC-UG p.44-56] |
| Local boot-control window for administrators | Documented | Not found | Local console protected by a local password or a recovery code | Implemented (not hardware-verified) | [FE-UG p.131] DMS Freeze: a command-line console only. There is no tray application and no boot-time window. |

## F. Wake-on-LAN

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Wake sleeping or powered-off machines | Documented (console action, schedule task, across subnets since 6.5) | Documented, using a relay per subnet for on-demand actions | `wake_on_lan` job sent by a relay device (contract 4) | Implemented (not hardware-verified) | [FE-UG p.70, 100, 110], [FC-UG p.65, 261, 265-266]. Packet sender, port and broadcast details are not verified for either product. DMS Freeze: the server picks an online relay in the same IPv4 /24 or behind the same gateway; without a MAC, an address or a relay the command fails with a named code. |

## G. Passwords, one-time passwords and authentication

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Fixed passwords (up to 15; workstation and command-line types) | Documented | Documented | One local console password, PBKDF2-SHA256, at least 100,000 iterations enforced by the engine (contract 7.1) | Implemented (not hardware-verified) | [FE-UG p.28], [FC-UG p.126]. The vendor password entry field is shown in clear text. DMS Freeze: set locally with `dmsfreeze password set`, or pushed from the server as a PBKDF2 hash. The console never takes a password on its command line. |
| One-time passwords | Documented (single-use or multi-use, expire at midnight of the day, not usable with the command line) | Documented | Recovery codes: challenge and response, single use, 24-hour challenge, 5 failures then 15-minute lockout; purposes `thaw_next_restart`, `unlock_console_60m`, `emergency_recovery` (contract 7) | Implemented (not hardware-verified) | [FE-UG p.23, 71], [FC-UG p.238]. The vendor algorithm and network needs were not verified. The mechanisms are different. DMS Freeze: the server computes the response from the stored secret. A standalone install cannot export its secret in this build. |
| Customization code that encrypts components | Documented | Term only | none (signed command envelopes and a local API restricted to SYSTEM and Administrators) | Out of scope | [FE-UG p.21] |
| Lockout after failed logins | Documented (ten failures force a restart) | Not found | 5 failed recovery attempts lock for 15 minutes | Implemented (not hardware-verified) | [FE-UG p.130] |
| Console sign-in hardening | None found | AD and SAML sign-in documented. A two-step sign-in claim appeared in research notes but was **not found** on the pages re-fetched for this matrix (unverified). | Existing TOTP MFA on the web login; API token login is not covered by MFA (finding F-14) | Partial | [FC-UG p.44-56] |

## H. Deployment

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Attended and silent install with switches | Documented (install, seed, thawed, uninstall, password, freeze and thaw switches; inactive unless enabled) | Not applicable | Scripts in `freeze/installer/` and the `protection_engine_install` job | Implemented (not hardware-verified) | [FE-UG p.58-59, 120-125] DMS Freeze: `install-engine.ps1` (`-Upgrade`, `-AddToPath`, `-WhatIf`). The installer scripts have never been executed. |
| Cloud agent install variants (web installer, AD MSI, URL, utility) | Not applicable | Documented | Existing DMS agent installer plus engine job | Partial | [FC-UG p.32-35, 237-239] |
| Master-image deployment (clone flag) | Documented | Imaging is an Ultimate-tier service | DMS Imaging module (backend + agent + recovery WinPE) | Implemented, pilot (engine 0.7.0, agent 1.8.0; not yet run on a machine) | [FE-UG p.125-126]; `docs/FUNCTIONS_GUIDE.md` 1.14, `native-protection/RECOVERY_PROVIDER_DESIGN.md` section 15 |
| MSI converter | Documented (the converted MSI cannot uninstall) | Not applicable | none | Out of scope |  DMS Freeze: the engine ships as a zip with PowerShell scripts, not an MSI. |
| In-place upgrade; uninstall requires thawed state | Documented | Upgrade services; optional uninstall password | `protection_engine_install` upgrades; `protection_engine_uninstall` refused while any volume is protected now or next (`state_conflict`) | Implemented (not hardware-verified) | [FE-UG p.21, 89, 120-125], [FC-UG p.65, 123-124] DMS Freeze: both are refused with `state_conflict` while a volume is protected (install: current session; uninstall: current or next). A rollback needs `allow_downgrade`. |

## I. Stealth and boot control

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Hide the tray icon ("Stealth Mode") | Documented | Documented | none. DMS Freeze is not a rootkit: its service and console stay visible and there are no hidden processes. | Out of scope | [FE-UG p.56, 130], [FC-UG p.141] |
| Hardening options (strip local privileges, restart on log-off, disable command-line install options) | Documented | Documented | none in this iteration | Out of scope |  |

## J. Reporting

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Status, history, compliance and utilisation reports | Documented (several reports, spreadsheet export from 10.10) | Documented (HTML, PDF, CSV; dashboards) | Protection report in every check-in, idempotent engine events, device status derivation, module dashboards | Implemented (not hardware-verified) | [FE-UG p.88, 93-95], [FC-UG p.43, 62, 225-227, 251-254] DMS Freeze: Reports & Analytics, Protection Events and the overview. There is no CSV or PDF export. |
| Alert when a machine stays thawed too long | Thawed alerts documented | Documented (web, email, mobile) | Maintenance deadline events; alerting beyond events is later | Partial |  DMS Freeze: the maintenance deadline and risk findings (for example protection not enforced for four hours) exist. There are no email, web or mobile alerts. |
| Local event log of state changes | Documented | Not found | Engine event store and logs under the engine data directory | Implemented (not hardware-verified) |  |

## K. Cloud-only services and separately licensed items

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Cloud tiers (Basic, Premium, Ultimate) | Not applicable | Documented. Reported: Basic is reboot-to-restore only; Premium adds asset and patch management, kiosk and desktop lockdown, security and data-loss features; Ultimate adds imaging, software deployment and power management. | Asset inventory, software deployment and kiosk lockdown already exist in DMS Enterprise (baseline) | Out of scope | [FC-WEB] re-fetched: the tier-to-feature mapping could not be recovered from the page text, so the mapping is **not independently verified**. |
| Add-ons: Mac, Anti-Malware, Anti-Virus | Anti-Virus for Enterprise is a separate license | Add-ons | none. Reboot-to-restore is not a replacement for antivirus, EDR or backups. | Out of scope | [FC-WEB], [FE-UG p.14] |
| Cloud Connector | Extra subscription for existing Enterprise customers | Documented | none | Out of scope | [FC-CON] |
| Other products (Anti-Executable, Power Save, Core, Server editions) | Separate products | Separate products | none | Out of scope | [FE-WEB] (web) |

## L. Safety and recovery behaviours

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Behaviour when protected write space is exhausted | **Not verified**: neither guide describes it (only the 10% free-space rule) | Not verified | UWF provider: writes fail and Windows 10 19H1 and later restarts automatically when the maximum overlay size is exceeded (MS-OVL). Native provider: `EXHAUSTED` state, writes fail, never write the baseline. | Implemented (not hardware-verified) for UWF; Blocked for native | Overlay events and thresholds are first-class in the DMS report. DMS Freeze: the engine raises overlay events at the warning, critical and exhausted levels and uses UWF's safe restart when the overlay is nearly full. |
| Lost password | Configuration Administrator password is unrecoverable; workstation password recovered with a one-time password | One-time-password generator | Recovery codes; the secret is held encrypted by the DMS server and delivered once | Implemented (not hardware-verified) | [FE-UG p.27], [FC-UG p.238] |
| Safe-mode behaviour | **Not verified** | Not verified | Open design question for the native provider (see `DRIVER_DESIGN.md`) | Blocked |  |
| Windows feature updates | Known issues documented; a "Delay Frozen reboot" option exists | Not found | Maintenance workflow; feature updates are a stated limitation | Not implemented (later phase) | [FE-UG p.55], [FE-RN] |

## M. DMS-only additions (no vendor comparison was made)

| Feature | Deep Freeze Enterprise | Deep Freeze Cloud / separately licensed | DMS Freeze target | DMS Freeze status | Notes / source |
|---|---|---|---|---|---|
| Signed jobs with an idempotent `command_id` | Not compared | Not compared | Every protection job travels in the signed envelope and carries the server's command id; the engine and the agent return the original outcome for a repeat | Implemented (not hardware-verified) | Engine replay cache (512 commands, 14 days) and the agent's durable journal (2 days). The Jobs page does not re-run a protection job (finding S-1 in `IMPLEMENTATION_STATUS.md`): the action is sent again from Workstation Protection, where its permission and approval apply. |
| Separate approval step | Not compared | Not compared | Engine uninstall and emergency recovery codes always need an approval from a user with `protection.recovery`; every mutating AI action needs a human approval | Implemented (not hardware-verified) | Approvals expire after 24 hours. By default the requester can approve their own request; `protection.approvals.require_distinct_approver` (off by default) forbids it. The pages say which applies (finding S-6). |
| AI-assisted checks and re-freeze proposals | Not compared | Not compared | Three fixed actions: refresh status, collect diagnostics, re-freeze (no restart). Everything else is human-only | Implemented (not hardware-verified) | No live model was run. |
| Protection risk signals | Not compared | Not compared | Findings for protection not enforced, overlay critical or exhausted, `state_not_durable`, engine unreachable, repeated maintenance failures and a long pending restart | Implemented (not hardware-verified) | Thresholds in `config('dms.protection_risk')`. |
| `state_not_durable` detection | Not compared | Not compared | The engine notices when its own state directories are not excluded in the current session, reports a critical error and refuses recovery codes until the next restart | Implemented (not hardware-verified) | Tested against a fake provider only (X-01). |
| Engine rollback | Not compared | Not compared | `allow_downgrade` on an engine install; devices on a newer engine are skipped unless it is set | Implemented (not hardware-verified) | The engine-install form has the checkbox "Allow a rollback to an older release". |

---

## Contradictions inside the vendor sources

1. Windows 11 ceiling: the Enterprise guide and spec sheet say 26H2; the product page, the 10.10 release notes and the Cloud documents say 25H2; a technical data sheet says 22H2. The product page also lists Windows Vista, which the guide does not.
2. Thawed Locked in the Cloud documents: one page says non-administrators cannot log on, another says keyboard and mouse are locked.
3. Windows Update categories: Enterprise guide p.38 (only critical and security updates without WSUS) versus p.49 and release notes 10.20 (everything, with opt-in feature and driver updates); the Cloud guide still shows the older scheme.
4. ThawSpace changes by configuration update: guide p.84 says they cannot be changed that way; p.32 and 63 and the feature history describe configuration-driven add and delete.
5. Minimum version for in-place update: guide p.18 and 125 say 6.5, p.89 says 7.7.
6. The Enterprise product page marks tags, reports and dashboards as Cloud-only, while the guide and release notes document tags and reports in the Enterprise console from 10.10.
7. Cloud Relay: described as optional on one page and as required to assign schedules on another.

## Not verified

- Space-exhaustion behaviour and safe-mode behaviour in either product.
- One-time-password algorithm, validity beyond midnight and offline use.
- Wake-on-LAN packet sender, port and the Cloud path.
- Cloud schedule behaviour when the console, relay or machine is offline.
- ThawSpace count in Cloud, ThawSpace file-system choice in the guides, resizing.
- Any Enterprise or Cloud API; Windows edition-level support (Home, Pro, LTSC); full-disk BitLocker.
- Cloud tier mapping and prices; Cloud service version.
- Every DMS Freeze row above: none has been checked on a protected Windows machine or in a VM. The console pages were looked at in one browser engine only (`TEST_RESULTS.md` section 5.5).
