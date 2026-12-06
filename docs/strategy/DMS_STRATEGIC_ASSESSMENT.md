# DMS Enterprise: Strategic Assessment and Direction

Date: 2026-12-01. Answers the owner's brief "DMS Enterprise — Strategic Vision, Product Objectives and Architectural Freedom" (section 30).

**Sources.** Seven parallel audits and research reports in `docs/strategy/research/`:
- 01 backend architecture and security
- 02 Windows agent
- 03 feature reality (what works versus what only appears to)
- 04 identity and access
- 05 build versus integrate
- 06 endpoint protection
- 07 platform architecture

Plus the DMS Freeze lab evidence in `freeze/docs/native-protection/PRODUCTION_READINESS_REPORT.md`.

**How claims are marked.** Statements are either:
- facts with a file or source reference in the research reports;
- lab results;
- my recommendations, which are labelled as such.

Licence statements still need one verification pass against the exact files we would ship (see section 10). Nothing here is legal advice.

---

## 1. Verdict in one paragraph

DMS is a solid **endpoint management core with a strong protection subsystem**, not yet an enterprise platform.
- **What works today:**
  - device enrolment and signed check-in;
  - software deployment (winget, MSI, EXE, archive);
  - 12 policy rule types;
  - jobs and agent updates;
  - DMS Freeze, which is the best-engineered and most-tested area.
- **What blocks the vision:**
  - **Security:** several High findings in the backend and agent trust model must be fixed before any production use.
  - **Shape:** a 10,443-line admin controller, partial multi-tenancy, no settings or integration framework.
  - **Missing modules:** about half the vision is missing (identity/SSO, remote support, patching, network, assets, ITSM, backup).

**Recommendation:** keep the code, fix the trust model, then build a platform shell (settings, integrations, setup wizard, internal PKI, modules). Add the missing capabilities as modules on that shell, integrating mature free components where they are stronger than anything we would build. **No rewrite.**

---

## 2. What DMS already does well (preserve)

- **Endpoint core:**
  - enrolment and per-device Ed25519 request signing (exists, but optional; see section 4);
  - signed command envelopes;
  - 16 general job types plus 16 protection and power job types in the agent, all with handlers;
  - no backend job type lacks an agent handler (03).
- **Software deployment:** winget, MSI, EXE, archive and custom installers, plus detection rules (03).
- **Policy engine:** 12 rule kinds, versions, apply and remove, catalogue (03).
- **DMS Freeze (reboot-to-restore):**
  - layered services, 361 feature tests plus 83 unit tests on the backend, 1968 engine tests, 725 agent tests;
  - an approval and audit pipeline.
  - **Lab-verified on a Windows 11 Pro VM** with the certificate-free provider:
    - Secure Boot ON;
    - Memory Integrity running in protected mode;
    - restore of files, HKLM and System32 after restart;
    - thaw, maintenance, refreeze into new baseline versions;
    - a hard power-off;
    - a hidden boot menu, a locked state folder and a hidden host drive;
    - a host-space guard;
    - a refreeze across mixed engine versions.

    Physical hardware is not tested yet. Note: report 03 rates reboot-to-restore "<5% verified" because it read the outdated `freeze/docs/KNOWN_LIMITATIONS.md`, which describes the old kernel-driver prototype. That document must be updated (section 8, P0).
- **Honest-by-design UI patterns in Protection:** no fake telemetry; display status comes only from engine-reported state.
- **Licences:** no GPL, AGPL or commercial dependency in production PHP, JS or NuGet. One election is needed: `nette/*` is tri-licensed, so we elect BSD-3 (01, 02).

## 3. Maturity by capability area

Report 03, corrected for the Protection lab evidence.

| Area | Code | Proven | Notes |
|---|---|---|---|
| Endpoint and device management | ~65% | partly | No dynamic groups or scheduled jobs; mTLS not implemented |
| Inventory | ~45% | partly | Full inventory on every check-in (too heavy); no history or export |
| Policy | ~60% | partly | Five or more overlapping policy systems to merge |
| Software deployment | ~50% | partly | Packages strong. No package signatures. Empty hash means no check (02) |
| Patch management | ~5% | no | `windows_update` rule only sets settings |
| Reboot-to-restore (DMS Native Protection) | ~70% | **VM only** | Physical pilot, Windows 10, cumulative update in maintenance, statistics: open |
| Preventive lockdown | ~30% | partly | Kiosk bundles (registry, shell, USB). App Control for Business not used yet |
| Identity and SSO | ~10% | — | Local users, RBAC, TOTP. No LDAP, AD, OIDC or SAML. API login skips MFA |
| Remote support | 0% | — | Removed earlier. Only leftovers remain |
| Classroom and lab | ~10% | — | Groups, kiosk, Wake-on-LAN, notify |
| Security and compliance | ~40% | partly | Fixed-weight risk scoring; no vulnerability data or benchmarks |
| Network and infrastructure | ~5% | — | Endpoint firewall, DNS and NIC rules only |
| Assets and lifecycle | ~15% | — | Serial and hostname only |
| ITSM / helpdesk | 0% | — | — |
| Automation | ~35% | partly | Job queue and approval-gated autonomy; no generic workflows |
| AI | ~25% | — | Rule-based unless an OpenAI key is set. README overstates it |
| Backup and DR | ~55% | partly | v1 built: encrypted server self-backup with verification and restore drills, off-server targets, configuration history with rollback, optional restic endpoint backup, DR runbook (`BACKUP_AND_DR.md`). Not yet run on a real server; no incremental or point-in-time recovery |
| Settings and integrations | ~40% | — | Branding and auth policy. The UI writes `.env` (unsafe) |

## 4. What blocks production today (must fix first)

### 4.1 Security (High)

Backend (01):
1. Unsigned device requests are accepted from devices without a key. The key is optional at enrolment, and the device is identified by a client-supplied id.
2. API login skips MFA, and tokens never expire.
3. A seeded default `admin@example.com` / `admin123` account.
4. Unauthenticated package metadata (`download-meta`) exposes the install source and arguments.
5. The command-signing private key is plaintext on disk, one key for all tenants. `jobs.write` can rotate it, spawn a host process and build agents.
6. The web UI edits `.env` and has a signature-bypass switch, gated only by the tenant super-admin.

Agent (02):
7. The agent trusts whatever command-signing keyset the server sends each cycle, with no pinned root. The default URL is plain HTTP.
8. The device's private key is plaintext and readable by standard users. The enrolment token is never deleted.
9. `run_command` (`cmd /c` as SYSTEM) is on by default, and a local `DMS_SIGNATURE_BYPASS` exists.
10. Downloads and agent updates skip the hash check when it is empty, check no signatures, accept any URL, and have no rollback.
11. The replay store lives only in memory.
12. The agent calls the third-party `http://ip-api.com` about once a minute. This violates the zero-third-party rule and leaks the public IP.

**Status:** two remediation agents started on 2026-12-01. One covers backend findings 1–6 plus mediums; the other covers agent findings 7–12. Results go to `docs/strategy/SECURITY_REMEDIATION.md` and `docs/strategy/AGENT_HARDENING.md`.

### 4.2 Honesty (things that look real but are not)

From 03:
- the Engine/Rule Tuning page has hardcoded proposals;
- the dashboard behaviour widgets are permanently empty;
- the server rewrites failed legacy UWF results to "compliant";
- the `meshcentral_device_id` field does nothing;
- "AI" features run without a model and with no "rule-based" label;
- a dev-only "Start backend server" button;
- the README claims "train/retrain behavior models" that do not exist.

Each of these breaks the owner's rule that every visible feature must be real. Fix: remove, label, or finish (section 8, P0).

### 4.3 Architecture limits

From 01 and 07:
- **God controller:** `AdminConsoleController` has 247 methods.
- **Tenancy:** multi-tenancy is opt-in and fails open (null tenant means no filter); 21 models are unscoped.
- **Telemetry:** no retention, and an N+1 query on check-in.
- **Agent channel:** 60-second polling with no jitter. Estimate: about 83 check-ins/s at 5,000 devices, to be measured in a load test.
- **Deployment:**
  - long operations run in web requests;
  - SQLite, database queue and cache by default, while compose uses MySQL and `.env.example` says pgsql;
  - DB and Redis ports are published by compose;
  - agents are built on the production server;
  - an extra Python `agent-backend` runtime.
- **Audit:** the hash chain can fork under concurrency and omits the actor.

## 5. Mandatory costs and licence findings

**Things that cannot be done for free** (05 and 06; confirm in the verification pass):

| Need | Why it costs | DMS answer |
|---|---|---|
| Production kernel driver under Secure Boot and Memory Integrity | Needs Microsoft attestation signing, which needs an EV certificate | Not needed: the certificate-free VHDX engine is primary. The driver stays research only |
| SmartScreen / Smart App Control trust on **unmanaged** PCs | Needs a publicly trusted code-signing certificate | Managed PCs: an internal CA root deployed at enrolment or by GPO, plus an App Control allow rule. State the limitation for unmanaged PCs |
| Secure Boot PXE with our own boot loader | Needs a Microsoft-signed shim | USB or recovery-partition WinPE built by the customer; no custom PXE loader |
| Redistributing WinPE/ADK, Sysmon, nmap/Npcap, CIS benchmark content | Licence terms forbid it or require OEM/paid terms | Never ship them. The customer builds WinPE locally; DMS writes its own baselines |
| WSUS | Needs a Windows Server licence | Optional integration. Native Windows Update for Business policies plus Windows Update Agent scanning instead |
| Publicly trusted TLS | Needs a public domain (Let's Encrypt itself is free) | Internal CA by default; ACME optional |
| Windows domain logon with organisational credentials | Microsoft AD needs Windows Server and CALs | Samba AD (GPLv3) as an optional separate process, never linked. Legal review of the CAL position |

**Licence rules** (recommendation):
- **Ship only permissive code** (MIT, BSD, Apache, MPL as files) inside DMS.
- **GPL and AGPL components** run as separate, optional, customer-installed services that DMS drives over network or CLI protocols:
  - Samba AD, RustDesk server, Veyon, Clonezilla, iPXE, LibreNMS, Zabbix 7+, FreeRADIUS, Wazuh.
- **Non-OSI licences** (n8n Sustainable Use, EMQX BSL, HashiCorp Vault BSL, TimescaleDB TSL features) are excluded or optional only.
- **Redis 7.4+ licence:** prefer Valkey (BSD).
- Generate `THIRD-PARTY-NOTICES` in CI.

## 6. Strategic decisions (recommendations, with why)

| # | Decision | Why (and what it replaces) |
|---|---|---|
| D1 | **Modular monolith (Laravel) + one small stateless Agent Gateway**, which also serves as the branch relay. No microservices | One team, the customer runs the install, approvals/jobs/audit must be atomic. The gateway is the only part with a different runtime profile (07) |
| D2 | **PostgreSQL** as the single supported database, with partitioned telemetry. **Valkey** for queue and cache | Ends the SQLite/MySQL/Postgres drift. Row-level security for tenant isolation. Licence-clean |
| D3 | **Platform shell first:** setup wizard, typed DB-backed Settings, connector framework (manifest, JSON-schema UI, health checks, outbox), internal PKI, signed releases, `dmsctl` install/upgrade/backup/restore | Meets the "no hardcoded config, integrations optional" rule. Every later module plugs in |
| D4 | **Identity: DMS owns the directory model and access control.** It connects to external directories and identity providers instead of building protocol servers. Samba AD and Keycloak (or Kanidm) are optional bundled components running as separate processes | Don't recreate Kerberos/LDAP/AD. DMS adds what others lack: approval-gated temporary admin rights, LAPS-style local-admin rotation with escrow (Windows LAPS cannot work without AD or Entra; 04, 06), and break-glass access |
| D5 | **Protection: DMS Native Protection (VHDX) stays the primary reboot-to-restore engine for lab, classroom and kiosk PCs.** Add a **WinPE/WinRE re-image recovery provider** and **App Control for Business** lockdown (supported on Pro) | The only certificate-free, driver-free, Pro-capable engine that restores in seconds (06). Trade-off accepted and disclosed: no BitLocker on the host volume. The re-image provider covers BitLocker devices and unbootable recovery. UWF stays optional and is not promoted (Enterprise/Education only) |
| D6 | **Honest tamper boundary:** "every restart restores the OS against users, malware and in-session admins. A local admin or offline attacker can tamper; DMS detects, repairs and alerts." Never "tamper-proof" | Protected Process Light needs a Microsoft-certified ELAM driver; device health attestation needs MDM (06). Strengthen with service ACLs, App Control rules, students not in Administrators, temporary elevation, and a DIY TPM quote (research) |
| D7 | **Remote support:** integrate **MeshCentral** (Apache-2.0) first, plus **Guacamole** for browser RDP/SSH. RustDesk (AGPL) only as a bring-your-own-server connector. Native WebRTC screen-share later | Fastest legal route to TeamViewer-class support with consent and audit. A native screen-share needs session-0, secure-desktop and UIAccess work (05) |
| D8 | **Patch:** native Windows Update for Business policies plus Windows Update Agent compliance scanning, rings, maintenance windows **integrated with Freeze** (thaw → patch → verify → refreeze). WSUS optional | Free on Pro. The Freeze link is a differentiator (section 7) |
| D9 | **Network:** native discovery (ARP, mDNS, LLDP, SNMP) and IPAM-lite. NetBox, LibreNMS, Zabbix (API only) and FreeRADIUS as optional connectors. Never bundle nmap | Don't rebuild PRTG; integrate where they are stronger (05) |
| D10 | **Security and compliance:** native collectors (Defender, firewall, BitLocker, patches, config baseline written by DMS), a server-side mirror of NVD/MSRC/KEV, osquery as an optional embed. No Sysmon or CIS content shipped | Complements antivirus; never claims to replace it |
| D11 | **AI:** an OpenAI-compatible endpoint setting (local Ollama or llama.cpp by default; any provider optional). No model weights shipped. **AI only proposes; a human approves.** A clear "rule-based mode" label when no model is configured | Zero paid AI, data stays in the organisation, honest UI |
| D12 | **Automation:** a native workflow engine on Laravel queues (triggers, conditions, approvals, actions, verification). Node-RED and Ansible as optional connectors. No n8n | Licence-clean, and safe because every step goes through the existing approval and audit pipeline |
| D13 | **Agent channel:** keep HTTPS polling with mandatory request signing. Turn on mTLS by default (internal CA). Add jitter, delta inventory and a heartbeat/inventory split. WebSocket "nudge" later. No MQTT or gRPC | Cheapest path to thousands of devices (07) |
| D14 | **Retire:** the Python `agent-backend`, the legacy UWF rule path and its compliance rewrite, the empty RemoteConnect/UiController leftovers, duplicate approval and autonomy UIs, the Tuning placeholder | Less code, fewer contradictions |

**Earlier suggestions I challenge:**
- **"DMS replaces Active Directory":** not by reimplementing it. Windows domain logon needs a real AD protocol stack (Samba AD or Microsoft AD).
- **"Kernel driver is the most direct Deep Freeze route":** not viable under the no-paid-certificate rule.
- **"VHDX everywhere":** not for devices that must keep BitLocker; those use the re-image provider plus lockdown.
- **"UWF as the answer":** excludes Pro.
- **"Build every protocol server natively":** it multiplies risk.

## 7. Innovation: where DMS can be better than the reference products

1. **Protected maintenance as one workflow.** Schedule or trigger it, then: thaw, install or patch, verify health, refreeze into a new baseline version, report. Automatic rollback to the previous baseline if verification fails. Deep Freeze plus WSUS/SCCM need two products and manual steps.
2. **Self-healing by baseline.** A compromised or broken lab PC is fixed by restoring its approved baseline version remotely. Done in seconds with VHDX, or minutes with re-imaging.
3. **Context-aware policy.** Room timetable and course data drive exam mode, web filtering, software sets and protection mode automatically.
4. **Temporary admin with approval** for staff and students, plus DMS-managed local-admin rotation. That makes "students are local admins" unnecessary, which is the strongest real answer to admin tampering.
5. **Branch relay** with store-and-forward and content cache. Offline sites keep receiving signed commands and packages, and the relay cannot forge commands (envelopes are signed).
6. **Tamper-evident everything:** a hash-chained, externally anchored audit trail; signed releases; signed commands.
7. **Lab usage analytics from protection sessions.** Real occupancy and software-usage data for planning.
8. **AI-assisted diagnosis under guardrails:** log and event summaries, failed-deployment analysis, proposed fixes that must pass approval. Runs on a local model.

## 8. Prioritised roadmap

Durations are estimates.

**P0: Make it safe and honest (now, about 2–4 weeks)**
- Security remediation of all High findings, backend and agent. *(In progress.)*
- **Honesty cleanup:**
  - remove or label the placeholders (4.2);
  - fix the README;
  - update `freeze/docs/KNOWN_LIMITATIONS.md` and the protection docs for DMS Native Protection.
- Stabilise:
  - Postgres decision and compose fixes (no published DB ports, no source mounts, images built in CI);
  - fix or quarantine the 7 failing policy tests;
  - CI for the backend, agent and engine suites.
- **DMS Freeze:**
  - finish engine 0.5.3 (restart-guard fix);
  - simplified Protection UI (in progress);
  - **physical pilot on one owner-approved spare lab PC** (convert, cycles, power loss, cumulative update in maintenance);
  - a 1,000-cycle automated restart run on the VM.

**P1: Platform shell (about 6–10 weeks)**
- Setup wizard and `dmsctl`: install, upgrade and rollback, backup and verified restore.
- Typed Settings service with encrypted secrets, replacing `.env` writes.
- Settings & Integrations page with the connector framework and outbox. First connectors: SMTP, webhook, syslog.
- Internal PKI (embedded CA or step-ca). Agent mTLS by default. Signed agent releases and packages. Internal Authenticode signing.
- Tenancy: `tenant_id` everywhere, fail-closed scoping, Postgres row-level security.
- Split `AdminConsoleController` into modules (`App\Modules\*`, deptrac in CI).
- Scale basics: jitter, delta check-in, telemetry partitioning and retention, permission cache, a load test at 5,000 simulated agents.

**P2: Identity, lockdown, patch, recovery (about 8–12 weeks)**
- Directory model, users, groups, OUs.
- LDAP/AD sync and bind connector. OIDC/SAML login for the console. WebAuthn.
- DMS-managed local-admin rotation and temporary admin rights through approvals.
- App Control for Business policies (author, deploy, audit, enforce) and USB/device-installation control.
- Patch management: Windows Update for Business plus Windows Update Agent scanning, rings, maintenance windows coupled with Freeze.
- WinPE/WinRE re-image recovery provider.

**P3: Remote, classroom, assets, ITSM-lite, network (about 8–12 weeks)**
- MeshCentral and Guacamole connectors with consent and audit.
- Classroom: rooms and timetable, lock, message, thumbnails, exam profile, DNS/firewall web filtering.
- Assets and lifecycle records fed by inventory.
- Tickets linked to devices and users.
- Network discovery, SNMP, Wake-on-LAN relay.

**P4: Automation, AI, backup, scale-out**
- Workflow engine. Local AI connector with guardrails.
- restic endpoint backup and DMS self-backup drills.
- Agent Gateway and branch relay. WebSocket nudge.
- Optional Samba AD and Keycloak bundles.
- Multi-tenant edition and HA recipes.
- Linux agent research.

**Exit criteria for every phase:**
- tests in CI;
- a restore drill and an upgrade/rollback drill;
- an agent N-1 compatibility test;
- real-device evidence where devices are involved;
- the licence notices file updated.

## 9. What is running right now (2026-12-01)

- **Backend security remediation** (High findings 1–6 and mediums).
- **Agent hardening** (findings 7–12).
- **Engine 0.5.3:** the restart guard must not park a refreeze in the transition session.
- **Simplified Protection dashboard:** organised by task, plain language, blocked restarts made visible.
- **DMS Freeze 0.5.2 lab result:** the refreeze across engine versions landed on frozen baseline v4 with no boot loop; Secure Boot and Memory Integrity on.

## 10. To verify before decisions are final

**Licence verification done** (2026-12-01): `research/08-licence-verification.md`. Most rows were checked against the LICENSE file at the latest release tag; 38 corrections were made to reports 01/04/05/07. Findings that change decisions:

- **Redis:**
  - Redis 7.4+ is RSAL/SSPL. Valkey (BSD) replaces it; done in `deploy/` by the stabilisation work.
- **Remote support (Guacamole and noVNC):**
  - guacd's VNC plugin links libvncclient (GPL-2.0). If we ever ship a guacd binary, build it without VNC, or have the customer install Guacamole.
  - noVNC is mixed: MPL-2.0 core, plus CC BY-SA images.
- **Local AI (D11) default model guidance:**
  - Green: Phi-3/4 (MIT), Qwen2.5 7B/14B (Apache-2.0).
  - Amber: Llama (700M-MAU clause, "Built with Llama" display, acceptable-use policy) and Gemma (prohibited-use terms must be passed on to customers).
  - Red: Qwen2.5-3B (research only) and Ministral-8B (research licence).
  - DMS still ships no weights.
- **Identity (D4):**
  - authentik's core is MIT, but `enterprise/` is proprietary.
  - Casdoor builds include proprietary `ee/` code.
  - Zitadel is AGPL from v3.
  - This strengthens Keycloak (Apache-2.0) or Kanidm (MPL-2.0) as the optional identity component.
- **Never ship (RED):**
  - CIS Benchmarks (CC BY-NC-SA, no redistribution);
  - Sysmon;
  - nmap and Npcap (Npcap free use capped at 5 installs);
  - n8n;
  - MinIO (AGPL, and no longer maintained).
- **Use as separate programs only:**
  - Samba (GPL-3.0+);
  - Zabbix 7+ (AGPL);
  - iPXE (GPL-2.0, no UEFI exception);
  - Meilisearch enterprise parts (BUSL).
- **Data sources:**
  - CISA KEV is CC0.
  - NVD terms need a "not endorsed" notice and per-requester API keys, so use one key per customer install.
- **Corrections to our own reports:**
  - Vault is BSL from 1.14.9 (not 1.15).
  - EMQX's blocker is its "hosted or embedded" ban.

Still needs a legal read:
- the Windows ADK/WinPE EULA (kept RED);
- the Let's Encrypt subscriber agreement;
- Chocolatey community-repo terms;
- MSRC API terms;
- the full texts of DRL, TSL and the Npcap EULA;
- other model sizes and versions.
- **Microsoft positions:**
  - CAL requirements when Samba AD is used;
  - WinPE/WinRE redistribution;
  - whether an internal-CA-signed agent satisfies Smart App Control on managed PCs.
- **Lab experiments** E1–E15 from 06, especially:
  - an unsigned App Control policy on Pro, and whether an admin can remove it;
  - registry USB restrictions;
  - a WinPE recovery entry under Secure Boot;
  - BitLocker with a custom WinRE.
- **Load test:** replace the 5,000-agent load estimates in 07 with measurements.
- **Legal:** review of the tamper-boundary wording and the licence model for commercial distribution.
