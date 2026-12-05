# 05 - Build vs Embed vs Integrate-Optional

Scope: DMS (Laravel backend + Windows .NET agent). Constraints: zero mandatory paid software/subscriptions/certificates/cloud; legally distributable (possibly commercially, closed-source); owner-controlled; organisation-independent; offline/self-hosted.
Date of analysis: 2026-12-01.

## 0. Method and evidence status (read first)

- Licences below are from my knowledge of the projects' official repos and sites, listed as URLs in each section. **I did not re-fetch these pages in this session.** Treat every licence line as "confirmed by official source as of my last knowledge; re-verify the exact licence file/tag you ship before release". Items flagged **(VERIFY)** are ones where licensing has changed historically or I am less sure.
- "Confirmed facts" = statements tied to an official URL. "Assumptions" = my engineering judgement. They are separated in section 11.
- Not legal advice. Anything shipping in a commercial distribution needs counsel review of the GPL/AGPL "aggregation vs derivative work" question.

### Repo state (verified by reading the repo)
- `backend/app/Domain/RemoteConnect/` is an **empty directory**. `agent/src/Dms.Agent.UiController/` contains **no source files** (empty dir; only referenced by name in `freeze/docs/native-protection/EXISTING_ARCHITECTURE_AUDIT.md`).
- `freeze/docs/IMPLEMENTATION_STATUS.md` line 71: "Remote support / RDP - Missing (removed). Commit `e59f827` removed the routes and tests... `devices.meshcentral_device_id` is still editable... although no remote feature uses it."
- So: remote support is **greenfield** in code; the only residue is a MeshCentral device-id column. Other domains exist (Assistant, Autonomy, Correlation, EndpointIntelligence, Health, Remediation, Risk) and are the natural plug points for AI, automation and monitoring.

### Licence rules of thumb used
| Licence | Closed/commercial distribution | Note |
|---|---|---|
| MIT / BSD / Apache-2.0 | OK | Keep notices; Apache adds patent grant + NOTICE file |
| LGPL | OK if dynamically linked / replaceable | Static link in a .NET single-file is risky |
| GPL-2/3 | Only as a **separate program** invoked/shipped alongside (aggregation) with source offer; not linked into DMS | Do not link into agent |
| AGPL-3 | Network clause: if you **modify** it and users interact over a network, you must offer source. Unmodified, separately run is fine but obligations travel with you if you bundle | Never link/embed into closed DMS code |
| SSPL / BUSL / "Sustainable Use" / source-available | Not OSI open source; field-of-use restrictions | Avoid as mandatory dependency |

---

## 1. Remote support

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| RustDesk (client + hbbs/hbbr server) | AGPL-3.0; github.com/rustdesk/rustdesk, github.com/rustdesk/rustdesk-server (server also AGPL). "Pro" server is paid/closed | Excellent UX, self-hostable relay, Windows service, unattended access | Free OSS; no Pro features (web console, SSO, address book API) | AGPL: bundling into a closed installer is aggregation only if separate processes; modifying = source obligation. Branding/trademark. Agent runs as separate product, so DMS cannot deeply control it; no audit hooks except via logs |
| MeshCentral | Apache-2.0; github.com/Ylianst/MeshCentral | Full stack: web console, Windows agent (service + user-session helper), remote desktop/terminal/files, relay, Intel AMT, runs on Node.js + embedded NeDB or Mongo/Postgres. Repo already has `devices.meshcentral_device_id` | Free | Node runtime as extra service; agent is Ylianst's C binary (their signing; unsigned custom builds trigger AV). Apache-2.0 permits commercial embedding. Dependencies' licences must be checked (npm tree mostly MIT/Apache) |
| Apache Guacamole | Apache-2.0 (guacamole-client) and guacd (Apache-2.0); guacamole.apache.org | Clientless browser gateway for RDP/VNC/SSH to targets with a listening protocol. Not a push-agent | Free | Needs RDP enabled on targets (Windows Pro can *host* RDP; Home cannot) and network reachability/NAT. Java + guacd (C, uses FreeRDP Apache-2.0, libvncserver GPL - **VERIFY** guacd's bundled deps) |
| noVNC | MPL-2.0 (core) with some MIT parts; github.com/novnc/noVNC | Browser VNC client, embeddable | Free | MPL is file-level copyleft: fine to ship unmodified/with modified files published. Needs a VNC server on target |
| TightVNC | GPL-2.0 (free edition; commercial licence sold); tightvnc.com | Simple VNC server | Free | GPL: ship as separate installer only. No UAC secure-desktop story beyond service mode |
| UltraVNC | GPL-2.0+; uvnc.com | Mature Windows VNC with service mode, SC (single click), handles UAC desktop | Free | GPL aggregation OK; driver (mirror) is separate. Security of legacy VNC auth: must tunnel via TLS |
| Native WebRTC in .NET agent | Libraries: SIPSorcery (BSD-3 variant - VERIFY), Microsoft MixedReality-WebRTC (MIT, archived), libwebrtc (BSD-3), Vortice.Windows/SharpDX (MIT) for Desktop Duplication | Total control, consent UI, audit, no 3rd-party process | Large engineering (months): capture, encode (H.264 via Media Foundation, hardware if present, VP8 via libvpx BSD), input, clipboard, multi-monitor, reconnect, TURN | Hard problems below; but zero licence risk if using MIT/BSD pieces. H.264 patent pool: Windows MFT encoder uses OS-licensed codec (assumption: OS licence covers); shipping your own x264 (GPL) would be bad |

### Windows technical limits for a native build (confirmed in Microsoft docs, learn.microsoft.com "Desktop Duplication API")
- Session 0 isolation: a Windows service cannot capture an interactive user's desktop; needs a **per-session helper process** launched with `CreateProcessAsUser` using the user's token (the pattern `UiController` name suggests) plus IPC (named pipe) to the service.
- Desktop Duplication (DXGI) fails/returns black on the **secure desktop** (UAC prompt, Ctrl-Alt-Del, lock screen) unless the helper runs as SYSTEM in session and attaches to the `Winlogon` desktop (`SetThreadDesktop`); this works for SYSTEM processes but not user-level. UIAccess/`uiAccess=true` needs a **signed** binary in a trusted location to inject into elevated windows. That is where code signing (section 9) matters.
- Input injection: `SendInput` is blocked by UIPI toward higher-integrity windows; SYSTEM helper on the right desktop required.
- Hardware acceleration/GPU absent in VMs: fall back to GDI/BitBlt capture.
- Consent/privacy/audit (design requirement, assumption): per-device policy (attended = prompt user; unattended = admin-only + signed policy), visible indicator banner while connected, recorded session metadata (who/when/why/duration/ticket id) in an append-only log, optional session recording off by default, role-based access, kill switch, auto-timeout. GDPR/POPIA-style notice for employees.

### Recommendation (Area 1)
1. **Integrate-optional: MeshCentral** as the first remote-support backend. Apache-2.0 = safest licence for a distributable product; already half-wired in the DB column. DMS orchestrates: install MeshAgent via DMS enrolment, store device id, deep-link the dashboard to the MeshCentral session, and write DMS audit rows (who requested, ticket, consent).
2. **Integrate-optional: Guacamole** for browser RDP/SSH to servers (no agent needed).
3. **Do not bundle RustDesk** as a default; offer a documented "bring your own RustDesk server" connector (AGPL stays with the customer).
4. **Build natively later** (phase 2) only the minimum: view-only screen share + consent for the classroom feature (area 2) because the same capture helper is needed there. Do not start with full remote control.
5. Avoid TightVNC/UltraVNC bundling; documented optional.

---

## 2. Classroom / lab

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| Veyon | GPL-2.0 (veyon.io; github.com/veyon/veyon) **(VERIFY current tag)** | Real classroom tool: screen broadcast, monitoring, lock, messaging, remote control, power ops, Windows+Linux, key-pair auth, no cloud | Free | GPL-2: ship/offer as a separate installer, drive via its CLI (`veyon-cli`) or its network protocol; do not link its libs. Its own master UI duplicates DMS UI |
| Native in DMS agent | n/a | Lock screen = full-screen topmost window in user-session helper (or `LockWorkStation`), messaging = toast/window in helper, screen thumbnails = periodic GDI/DXGI capture downscaled, broadcast = WebRTC/multicast later | Engineering | Same session-0 helper as above. UI-level locks are bypassable by task manager unless combined with policy (disable TaskMgr via policy) or kiosk shell |
| Web filtering: DNS-based | Pi-hole (EUPL-1.2), AdGuard Home (GPL-3), Unbound/dnsmasq (BSD/GPL), CoreDNS (Apache-2.0) | Central, network-wide, no agent; DoH bypass risk on clients | Free | Student can change DNS unless firewall blocks 53/853/known DoH; lists have own licences (check blocklist licences, many CC/GPL) |
| Hosts file | n/a | Trivial, agent-managed | Free | Easily bypassed by admins, no wildcard, doesn't cover IP/DoH |
| Windows Filtering Platform (WFP) | Windows API (no licence cost); user-mode via `FwpmEngine*` / `netsh advfirewall` / Windows Firewall rules with FQDN-less IPs | Strong block by IP/port/app; no DNS names (resolve+refresh) | Free | Kernel callout drivers require **EV/WHQL signing** (cannot do free). User-mode WFP filters (FWPM) need no driver: OK |
| Local proxy | Squid (GPL-2, **VERIFY**), mitmproxy (MIT) | Rich categories, HTTPS needs SSL-bump and root CA on clients (see area 9) | Free | TLS interception = privacy/legal; breaks pinning; heavy |
| App restriction | AppLocker (Enterprise/Edu SKUs only for enforcement - **VERIFY**; Pro supports SRP/Software Restriction Policies), WDAC (App Control for Business; supported policy deployment on Pro via CI policy file/CSP, MS docs), or agent kill-list by process name | Free in-box | WDAC needs signed policies for tamper resistance (code signing, internal CA works for policy signing) |
| Exam mode | Native: kiosk (Assigned Access needs Pro+; single-app), lock down via policy + allowlisted firewall + disable clipboard/USB (policy) + monitoring screenshots | Free | Bypass resistance is limited without a secure-boot/driver stack - state honestly |

### Recommendation (Area 2)
Build **natively**: lock, message, thumbnail monitoring, exam profile (policy bundle: firewall allowlist + app block + USB policy + timer). Offer **Veyon as an optional integration** (detect/install, trigger via veyon-cli) rather than copying. Web filter: **DNS resolver (CoreDNS/Unbound) as optional server module + agent-enforced firewall rules blocking alternative DNS/DoH**; no TLS interception by default.

---

## 3. Patch and software

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| Windows Update for Business policy (registry/CSP/GPO keys) | Part of Windows; docs learn.microsoft.com/windows/deployment/update/waas-manage-updates-wufb | Deferrals, active hours, reboot behaviour, target version, pause: set by agent via `HKLM\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate` on Pro | Free | Home SKU ignores most; policies are Pro/Ent/Edu. Reading state: `Microsoft.Update.Session` COM / WUA API |
| WSUS | Windows Server role (needs **Windows Server licence**); MS announced WSUS deprecation (Sept 2024) but still ships/supported - **VERIFY current status** | Central approvals, offline-ish metadata | Server licence + CALs per MS licensing | Paid dependency and deprecated: **cannot be mandatory**. Optional integration only |
| WUA API direct (`IUpdateSearcher`) | In-box | Agent can list/download/install updates from Microsoft Update on each device; DMS gets compliance reporting without WSUS | Free | Bandwidth per device (mitigate with Delivery Optimization peer cache); no approval gating except via policies/hiding updates |
| Delivery Optimization | In-box; policies for LAN peer caching, `DOMaxCacheSize`, Group ID | Free LAN P2P | Free | Needs internet at least once; Microsoft Connected Cache (Windows Server/Linux) is separate and free-ish but Azure-linked - **VERIFY**, treat optional |
| winget | MIT, github.com/microsoft/winget-cli. winget-pkgs manifests: MIT, github.com/microsoft/winget-pkgs | Client present on Win10 21H1+/11 via App Installer; supports private REST source (`winget source add --type Microsoft.Rest`) | Free | Redistributing the *packages themselves* is governed by each vendor's EULA, not winget's MIT. Reference implementation of REST source is open (github.com/microsoft/winget-cli-restsource, MIT) but heavy (Azure Functions) - **VERIFY**; could implement the REST API natively in Laravel |
| Chocolatey | OSS client Apache-2.0 (github.com/chocolatey/choco); Business/Pro features and community package repo terms limit organisational use (community repo ToS: not for heavy commercial/org use; rate limits) | Familiar, packages = PowerShell | Free OSS; paid for central management | Do not depend on community repo; fine to use `choco` + self-hosted NuGet feed optional |
| DMS package repository (native) | Own | Store installers + silent args + detection rule + hash + version in DMS, agent downloads over HTTPS from DMS (+ optional LAN peer caching), verify SHA-256 and signature | Engineering | Must own legal review per package (only redistribute what licences allow; otherwise store "fetch from vendor URL + hash") |
| Third-party patching | winget `upgrade --all`, vendor-URL catalogues, Patch My PC (commercial), Chocolatey | winget upgrade is the free route | Free | Coverage gaps (not all apps in winget; manifests can lag); hash mismatches when vendors change files |

### Recommendation (Area 3)
Build **natively**: (a) WUfB policy management via agent registry/CSP writes plus WUA compliance scan/report; (b) DMS package repo with two modes (hosted blob / vendor-URL+hash), using winget as an **optional** installer backend; (c) Delivery Optimization policies for LAN. WSUS = optional integrator only, never required. Do not base anything on Chocolatey community repo.

---

## 4. Monitoring / network

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| SharpSnmpLib (Lextm) | MIT (github.com/lextudio/sharpsnmplib) **(VERIFY - was LGPL for old versions, MIT now)** | .NET SNMP v1/2c/3 | Free | Check exact version licence |
| Net-SNMP | BSD-style (net-snmp.org) | Server side tools (snmpwalk) | Free | Fine |
| Native SNMP in Laravel | PHP `snmp` ext (PHP licence) | Poller | Free | ext availability on Windows PHP |
| LibreNMS | GPL-3.0; librenms.org | Full NMS with auto-discovery | Free | Separate product; integrate-optional (API); do not embed |
| Zabbix | **AGPL-3.0 starting with 7.0** (before: GPL-2). zabbix.com/license - VERIFY | Mature | Free | AGPL: integrate via API only, separate deployment |
| Prometheus + exporters | Apache-2.0; prometheus.io; windows_exporter MIT | Metrics TSDB | Free | Extra stack; DMS can expose `/metrics` for scraping (cheap integration) |
| Grafana | AGPL-3.0 (since 2021) | Dashboards | Free | Optional integrate only; do not embed/bundle |
| NetBox | Apache-2.0; github.com/netbox-community/netbox | IPAM/DCIM | Free | Python/Postgres stack; optional two-way sync via API. DMS inventory covers endpoints, not racks |
| nmap | **NPSL** (Nmap Public Source License, derived from GPLv2 with extra terms; nmap.org/book/man-legal.html). Redistribution inside a proprietary product requires a paid OEM licence (Npcap likewise: free for personal/internal use, **OEM licence required to redistribute**) | Best scanner | Free to *use* internally; **not free to bundle/redistribute commercially** | **RED** for bundling. Use only as "detect if installed on server" optional, or avoid |
| Native discovery | ARP table (`GetIpNetTable`), ICMP ping, TCP connect scan with .NET sockets, mDNS (RFC 6762) via Makaretu.Dns (MIT) or own, SSDP, NetBIOS, reverse DNS, SNMP sysDescr, LLDP via SNMP (LLDP-MIB) or Windows `Get-NetAdapter`... (Windows has no built-in LLDP listener; agent can receive LLDP frames with raw capture - needs a driver like Npcap, **again licence-limited**; prefer polling switches via SNMP) | Free | Medium engineering | OUI vendor lookup: IEEE OUI list is public (check usage terms, assumption: free) |
| RADIUS: FreeRADIUS | GPL-2.0 (some LGPL libs); freeradius.org | Standard 802.1X server | Free | Separate daemon, integrate-optional via its rlm_rest / SQL module reading DMS device/certificate state |
| RADIUS native | RFC 2865 + EAP-TLS is complex (TLS inside EAP, MS-CHAPv2 needs MD4/DES); security-critical | | High | Do not build; only a policy API for FreeRADIUS |

### Recommendation (Area 4)
Build **native**: discovery (ARP/ICMP/TCP/mDNS/SNMP) and SNMP polling (SharpSnmpLib if MIT confirmed in the version used), threshold alerts, Prometheus `/metrics` endpoint. **Integrate-optional**: NetBox sync, LibreNMS/Zabbix via API, FreeRADIUS driven by DMS data. **Never bundle nmap/Npcap** (state this in docs).

---

## 5. Security / compliance

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| osquery | Apache-2.0 **or** GPL-2.0 (dual; github.com/osquery/osquery) | SQL over system state; Windows service | Free | Choose Apache-2.0 option explicitly; distributed binary is large (~tens of MB); Linux Foundation stewardship. Good embedded inventory/compliance engine |
| Wazuh | GPL-2.0 (agent+manager, wazuh.com; github.com/wazuh/wazuh); some third-party parts differ | Full XDR/SIEM | Free | Heavy stack (indexer/OpenSearch Apache-2.0, dashboard). Integrate-optional: DMS ingests alerts via API; do not bundle |
| Sysmon | Free from Microsoft Sysinternals; **Sysinternals Software License Terms - no redistribution right** (learn.microsoft.com/sysinternals/license-terms; redistribution needs a separate licence) | Excellent telemetry | Free to download | **RED** to bundle. DMS may *instruct admin/download* from Microsoft at install time. Alternative: native ETW consumption (Microsoft-Windows-Kernel-Process, TraceEvent library MIT) and Windows built-in event log (4688 with command-line auditing) |
| Defender status | `Get-MpComputerStatus`, `MSFT_MpComputerStatus` WMI (root\Microsoft\Windows\Defender), Security Center `root\SecurityCenter2` | Free, in-box | None | Third-party AV may disable Defender; use SecurityCenter2 |
| CIS Benchmarks | **CIS content (PDF/XCCDF/SecureSuite) is under CIS Terms of Use**: non-commercial/internal use; redistribution and commercial use of content needs CIS SecureSuite membership (cisecurity.org/terms-of-use-for-non-member-cis-products) - **VERIFY** | Compliance reference | Not free to redistribute | **RED**: do not ship CIS text/checks. Write DMS's own baseline ("DMS Secure Baseline") citing public Microsoft Security Baselines/SCT (free, MS licence terms - VERIFY redistribution) and NIST/DISA STIG (US government works, public domain-ish; DISA STIGs freely downloadable) |
| OpenSCAP | LGPL-2.1+ (open-scap.org); SCAP Security Guide content BSD-3 | Linux compliance, SCAP content | Free | Mostly Linux; OK as optional for Linux endpoints |
| NVD API | US government data, free; API key free (nvd.nist.gov/developers) | CVE/CPE/CVSS | Free | Rate limits; CPE matching to installed software is noisy. Offline mode: mirror JSON feeds |
| MSRC API | Free (msrc.microsoft.com/update-guide/); CVRF/CSAF | Windows patch to KB mapping | Free | Terms of use review (assumption: data use OK) |
| CISA KEV, EPSS | Public, free (cisa.gov/kev; first.org/epss CC-style - VERIFY) | Risk prioritisation | Free | - |
| SIGMA rules | Rule repo under **Detection Rule License (DRL) 1.1** (github.com/SigmaHQ/sigma); engine pySigma LGPL-2.1 | Detection content | Free | DRL requires attribution; allows commercial use and distribution with attribution (VERIFY text). Amber |

### Recommendation (Area 5)
Build **native** collectors (Defender, firewall, BitLocker `Get-BitLockerVolume`, local admins, patch level, services, startup items, Event Log, ETW) with DMS-authored baseline. **Embed osquery optionally** (Apache-2.0 option) as the "deep inventory" engine if the owner wants SQL-style queries. Wazuh = integrate-optional. NVD/MSRC/KEV mirrored server-side (works offline once mirrored). **Do not ship Sysmon, CIS content, nmap.**

---

## 6. Backup / imaging / DR

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| Clonezilla | GPL-2.0+ (clonezilla.org) | Sector/partition imaging via bootable Linux | Free | Aggregation: distribute unmodified ISO with source offer / download pointer; orchestrating via PXE is fine. Do not claim it as DMS code |
| DISM / WIM | In-box DISM (Windows) | Capture/apply WIM | Free on target | Needs offline/WinPE to capture an online system volume safely (or VSS-based online capture with wimlib/DISM `/Capture-Image` limitations) |
| wimlib | LGPL-3.0+ for library, GPL-3 for `wimlib-imagex` (wimlib.net) | Cross-platform WIM, no ADK | Free | Linking library dynamically is OK; CLI separate is OK |
| restic | BSD-2-Clause (restic.net) | Deduplicated encrypted file backup, REST server (BSD) | Free | Excellent optional file-level backup engine; Windows VSS supported (`--use-fs-snapshot`) |
| Borg | BSD-3 (borgbackup.org) | Strong dedupe | Free | Windows only experimental/WSL - poor fit for Windows endpoints |
| iPXE | GPL-2.0 w/ UEFI exception? (ipxe.org/licensing; **VERIFY**, mostly GPL-2 with some permissive bits) + commercial licence option | Network boot | Free | Distribute binary + source; secure boot needs signed shim (Microsoft-signed shim is not obtainable free for own builds) |
| TFTP/DHCP | dnsmasq (GPL-2), Tftpd64 (GPL) | PXE services | Free | Separate daemons |
| Windows ADK / WinPE | **Windows ADK is free to download, but the ADK licence terms generally do not allow redistributing WinPE images/ADK** except under conditions: WinPE can be used by the licensee on licensed Windows devices for deployment/recovery; **distributing a prebuilt WinPE ISO inside a commercial product is not permitted without OEM terms (VERIFY)** | Best Windows imaging environment | Free to build yourself on-site | **RED** for shipping prebuilt WinPE. Solution: DMS ships a script/wizard that tells the **customer** to install ADK and builds WinPE locally (customer is the licensee). Alternatively WinRE is already on every Windows install (`C:\Windows\System32\Recovery\Winre.wim`) - can be used as recovery boot environment on the same machine |

### Recommendation (Area 6)
**Integrate-optional**: restic for file backup (ship as optional add-on binary or "download at install" with BSD notices). Imaging: native orchestration of **customer-built WinPE** (local build script) + wimlib/DISM; Clonezilla as optional bare-metal alternative. Do not redistribute prebuilt WinPE. Secure-boot PXE needs shim signing which you cannot get free: document "disable Secure Boot for PXE or use customer-enrolled keys".

---

## 7. Local AI

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| Ollama | MIT (github.com/ollama/ollama) | Simple local model server with REST API, Windows installer | Free | Model licences are separate |
| llama.cpp | MIT (github.com/ggml-org/llama.cpp) | CPU/GPU GGUF inference, can be embedded (`llama-server`) | Free | Best option to *bundle* (MIT) |
| vLLM | Apache-2.0 | High-throughput GPU serving, Linux | Free | Needs NVIDIA GPU; no native Windows (WSL) |
| Model: Qwen (2.5/3 families) | Apache-2.0 for most sizes (some sizes e.g. Qwen2.5 3B/72B had the Qwen licence - **VERIFY per model card**) | Good for tool/JSON | Free | Per-model check |
| Model: Mistral (7B, Nemo, Small) | Apache-2.0 for open weights (some models are MRL/research-only - VERIFY) | | | |
| Model: Phi (Microsoft) | MIT (huggingface.co/microsoft) | Small, runs on CPU | | |
| Model: Llama | **Llama Community Licence**: not OSI; 700M MAU clause, attribution "Built with Llama", naming rules, acceptable-use policy | | | Amber/Red for redistribution: do not bundle; let customer download |
| Model: Gemma | **Gemma Terms of Use** (not OSI; use restrictions policy flows down) | | | Amber: do not bundle |
| Hardware | 3-4B Q4 model: ~3-4 GB RAM, usable on CPU (5-15 tokens/s); 7-8B Q4: ~6-8 GB RAM, 8 GB VRAM comfortable; 14B+: 12-16 GB VRAM; embeddings models (bge/nomic, MIT/Apache) tiny | | | Assumption: figures approximate |
| RAG over logs | Postgres + pgvector (PostgreSQL licence) or SQLite-vec / Qdrant (Apache-2.0); embed with nomic-embed (Apache-2.0)/bge (MIT) | | | Logs contain secrets: redact before embedding; keep tenant isolation |

### Guardrails (design requirement)
- AI **only proposes**: output must be a structured proposal (JSON schema) stored as `pending`; execution only after a human approves in DMS; approval recorded (who/when/diff).
- Allow-list of action types; no free shell generation executed directly; dry-run/simulate first; risk tier determines approver role; kill switch; full prompt/response/audit log; model + version recorded per proposal; no data leaves the server (no cloud fallback by default).
- Prompt-injection: log text is untrusted; AI output never auto-escalates; strip/quote log content in prompts.
- Existing `Domain/Assistant`, `Autonomy`, `Remediation` are the natural landing zones (assumption: not audited in depth here).

### Recommendation (Area 7)
**Integrate-optional via an OpenAI-compatible HTTP endpoint** (Ollama or llama-server, both MIT). DMS ships no weights; recommended-model list marks licence class (Apache/MIT green; Llama/Gemma amber). Everything works with AI disabled.

---

## 8. Automation

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| Native workflow on Laravel queues | Laravel MIT | Triggers (alert, schedule, event) -> steps (agent command, notify, ticket, approval gate) -> audit; DB-backed state machine | Engineering (moderate) | Must design retries, idempotency, timeouts, human-approval steps. Simplest legally |
| Temporal | MIT (server + SDKs; github.com/temporalio/temporal) | Durable workflows | Free | Heavy extra stack; no PHP SDK officially (community) - poor fit |
| n8n | **Sustainable Use License** (fair-code; not OSI; n8n.io/legal) | Nice UI | Free internal use | **RED**: cannot be embedded/redistributed/offered as part of product commercially; optional "customer installs" only |
| Node-RED | Apache-2.0 (nodered.org) | Flow editor | Free | Optional; security of function nodes |
| Ansible | GPL-3.0 (ansible.com; github.com/ansible/ansible) | Strong for Linux/network via SSH; Windows via WinRM works but needs Python control node (Linux/WSL) | Free | Separate tool; DMS can generate inventory and call `ansible-runner` (Apache-2.0) optionally. Do not bundle |
| Windows-side | PowerShell + DSC (MIT; PowerShell 7 is MIT; Windows PowerShell 5.1 in-box) | Agent runs signed scripts | Free | Script signing policy (section 9) |

### Recommendation (Area 8)
**Build natively** (Laravel queue + state machine + approvals). Ansible/Node-RED = optional connectors. Do not use n8n.

---

## 9. Internal PKI / TLS / code signing

| Option | Licence + source | Fit | Cost | Risk |
|---|---|---|---|---|
| step-ca (Smallstep) | Apache-2.0 (github.com/smallstep/certificates); smallstep.com paid "Certificate Manager" is separate | ACME/JWK/SCEP internal CA, short-lived certs | Free | Another service; CA key protection is critical (assumption) |
| Caddy internal CA | Apache-2.0 (caddyserver.com) | Auto internal TLS for the web server | Free | Root must still be distributed to clients |
| Windows AD CS | Windows Server licence | | Paid server | Optional only |
| .NET/OpenSSL native CA | `CertificateRequest` (.NET BCL, MIT) / OpenSSL (Apache-2.0) | DMS can be its own CA: issue server cert + per-agent client certs (mTLS) at enrolment | Engineering (small) | Key custody, revocation (CRL/short lifetimes), renewal |
| Let's Encrypt | Free ACME (letsencrypt.org) | Public trust for a **public DNS name**; DNS-01 works for internal hostnames if you own the domain | Free (domain costs money - note) | Needs a registered domain and, for HTTP-01, internet reachability; offline/air-gapped impossible |

### Distribution of trust
- Agent enrolment can pin the DMS server cert/CA (agent embeds the CA fingerprint or fetches over a one-time token), so agent<->server needs **no public CA** at all (mTLS with DMS CA). Browser access to the dashboard: install root via GPO/Intune/DMS agent (`certutil -addstore -f Root`, needs admin/SYSTEM) - agent running as SYSTEM can do this. BYOD/browsers with own stores (Firefox) need policy `Certificates.Install` or enterprise roots flag.
- **Code signing**: Authenticode with a self-issued/internal CA certificate is free, but:
  - **SmartScreen** reputation is not built by internal-CA signatures; an internal-root-signed binary downloaded from the web on an unmanaged PC will still warn. On managed devices where the root is in the Trusted Root store *and* the file is installed by SYSTEM/agent (no Mark-of-the-Web), no prompt appears.
  - **Smart App Control** (Win 11 consumer, when enabled): blocks unsigned apps and requires signatures that chain to Microsoft's trusted CA programme; an internal root generally does **not** satisfy it (VERIFY); managed fleets should use WDAC instead, where **you** author the policy and can trust your internal signer or hash rules (WDAC supports signer rules for custom roots, MS docs: learn.microsoft.com/windows/security/application-security/application-control).
  - **WDAC / AppLocker**: allow by publisher from internal CA = works.
  - Kernel drivers (e.g., Freeze native driver in this repo) need Microsoft attestation/WHQL: **cannot be done free** with an internal CA (production Windows requires Microsoft signing, which requires an EV code-signing certificate for Partner Center). Test-signing mode is dev-only.
  - UIAccess (area 1) needs a signed binary whose chain is trusted in the machine store: an internal root deployed to the device satisfies this.
  - Antivirus false positives for unsigned remote-control agents are likely regardless.

### Recommendation (Area 9)
**Build natively**: DMS-embedded internal CA (or step-ca as an optional alternative) issuing server + per-agent mTLS certs; agent pins CA at enrolment. Sign agent/updater/scripts with an internal Authenticode code-signing key (protected offline, HSM-less: encrypted key + passphrase; assumption), deploy the root through enrolment/GPO. Let's Encrypt optional if the owner has a domain.

---

## 10. Combined licence-risk table (for proprietary distribution)

Green = safe to bundle with attribution. Amber = ship separately / conditions / verify. Red = do not bundle (or cannot be done free).

| Component | Licence | Rating | How to use |
|---|---|---|---|
| MeshCentral | Apache-2.0 | Green | Bundle optional, keep NOTICE |
| Guacamole | Apache-2.0 | Green/Amber (guacd native deps) | Optional install |
| noVNC | MPL-2.0 | Amber | Unmodified, keep file notices |
| RustDesk | AGPL-3 | Red for bundling; Amber as customer-supplied | Connector only |
| TightVNC / UltraVNC | GPL-2 | Amber | Separate installer, source offer |
| Veyon | GPL-2 | Amber | Optional separate install, CLI only |
| winget / winget-pkgs | MIT | Green (tool) / package payloads per vendor EULA = Amber | |
| Chocolatey OSS | Apache-2.0 | Green (client); community repo terms = Amber | |
| WSUS | Server licence | Red as mandatory | Optional |
| SharpSnmpLib | MIT (VERIFY version) | Green | |
| Net-SNMP | BSD-like | Green | |
| LibreNMS | GPL-3 | Amber | API integrate |
| Zabbix | AGPL-3 (7.0+) | Red for bundling/Amber integrate | API only |
| Grafana | AGPL-3 | Red for bundling | Optional external |
| Prometheus | Apache-2.0 | Green | |
| NetBox | Apache-2.0 | Green | |
| nmap / Npcap | NPSL / Npcap licence | **Red** | Don't ship; optional detect |
| FreeRADIUS | GPL-2 | Amber | Separate daemon |
| osquery | Apache-2.0 option | Green | |
| Wazuh | GPL-2 | Amber | Integrate |
| Sysmon | Sysinternals terms (no redistribution) | **Red** | User downloads |
| CIS Benchmarks content | CIS ToU | **Red** | Write own baseline |
| OpenSCAP | LGPL-2.1 | Amber/Green | Optional |
| SCAP Security Guide | BSD-3 | Green | |
| NVD / MSRC / KEV data | Public / MS terms | Green (verify MSRC terms) | |
| SIGMA rules | DRL 1.1 | Amber | Attribute |
| Clonezilla | GPL-2 | Amber | Separate |
| wimlib | LGPL/GPL | Amber | Dynamic/CLI |
| restic | BSD-2 | Green | |
| Borg | BSD-3 | Green licence / poor Windows fit | |
| iPXE | GPL-2(+) | Amber | Separate binary |
| WinPE / ADK | MS ADK terms | **Red** to ship prebuilt | Customer builds locally |
| Ollama / llama.cpp | MIT | Green | |
| vLLM | Apache-2.0 | Green (Linux GPU) | |
| Qwen / Mistral / Phi weights | Apache/MIT (per model) | Green (verify per model) | |
| Llama weights | Llama Community Licence | Amber/Red | Customer downloads |
| Gemma weights | Gemma ToU | Amber | Customer downloads |
| Temporal | MIT | Green but poor fit | |
| n8n | Sustainable Use | **Red** | Don't embed |
| Node-RED | Apache-2.0 | Green | |
| Ansible | GPL-3 | Amber | Don't bundle |
| step-ca / Caddy | Apache-2.0 | Green | |
| Let's Encrypt | Free service | Green (needs domain/internet) | |

---

## 11. Things that cannot be done free (or cannot be done fully offline)

1. **Kernel-mode drivers on production Windows** (e.g., Freeze native filter driver, WFP callout driver, virtual display for remote support): need Microsoft attestation/WHQL signing (Partner Center account + EV certificate = paid). User-mode alternatives exist and should be preferred.
2. **SmartScreen reputation and Smart App Control trust** for downloaded installers on unmanaged PCs: needs a public CA certificate (paid, EV for instant reputation). Free mitigation: managed deployment via agent/GPO + WDAC.
3. **Secure Boot PXE with a custom boot loader**: needs Microsoft-signed shim; not free for your own build.
4. **Redistributing WinPE/ADK, Sysinternals, nmap/Npcap, CIS content** commercially: needs OEM/membership licences. Workaround = customer downloads/builds.
5. **WSUS**: needs a Windows Server licence (and Microsoft has deprecated it - VERIFY status). Replacement = WUA + WUfB policies.
6. **Publicly trusted TLS** without a domain: not possible (Let's Encrypt needs a public DNS name); internal CA is the free substitute.
7. **Absolute exam-mode / tamper resistance** against a local admin user: not achievable without kernel/driver-level protection or hardware-backed measures; state limits honestly.
8. **Home-edition limits**: WUfB, AppLocker, Assigned Access, RDP hosting not available on Windows Home.
9. **H.264/HEVC encoding via own codecs**: patent licensing; rely on Windows Media Foundation encoders or VP8/VP9/AV1 (royalty-free) instead.

## 12. Confirmed facts vs assumptions

### Confirmed (official sources; re-verify at release)
- Repo: RemoteConnect empty, UiController no source, remote support removed in commit `e59f827` (freeze/docs/IMPLEMENTATION_STATUS.md line 71).
- RustDesk AGPL-3: github.com/rustdesk/rustdesk, /rustdesk-server
- MeshCentral Apache-2.0: github.com/Ylianst/MeshCentral
- Guacamole Apache-2.0: guacamole.apache.org
- noVNC MPL-2.0: github.com/novnc/noVNC
- Veyon GPL-2.0: github.com/veyon/veyon
- winget-cli MIT: github.com/microsoft/winget-cli; winget-pkgs MIT: github.com/microsoft/winget-pkgs
- Chocolatey Apache-2.0 client: github.com/chocolatey/choco
- nmap NPSL: nmap.org/book/man-legal.html; Npcap licence: npcap.com/oem
- Zabbix AGPL from 7.0: zabbix.com/license
- Grafana AGPL-3: grafana.com/licensing
- Prometheus Apache-2.0: github.com/prometheus/prometheus
- NetBox Apache-2.0: github.com/netbox-community/netbox
- osquery Apache-2.0/GPL-2 dual: github.com/osquery/osquery
- Wazuh GPL-2: github.com/wazuh/wazuh
- Sysinternals terms: learn.microsoft.com/sysinternals/license-terms
- CIS terms: cisecurity.org/terms-of-use-for-non-member-cis-products
- SigmaHQ DRL 1.1: github.com/SigmaHQ/sigma
- restic BSD-2: github.com/restic/restic; Borg BSD-3: github.com/borgbackup/borg
- wimlib: wimlib.net
- Clonezilla GPL: clonezilla.org
- iPXE licensing: ipxe.org/licensing
- Windows ADK download/terms: learn.microsoft.com/windows-hardware/get-started/adk-install
- Ollama MIT: github.com/ollama/ollama; llama.cpp MIT: github.com/ggml-org/llama.cpp; vLLM Apache-2.0: github.com/vllm-project/vllm
- Llama licence: llama.com/llama3_1/license ; Gemma terms: ai.google.dev/gemma/terms; Qwen/Mistral/Phi licences on each Hugging Face model card
- Temporal MIT: github.com/temporalio/temporal; n8n Sustainable Use: docs.n8n.io/sustainable-use-license; Node-RED Apache-2.0: github.com/node-red/node-red
- Ansible GPL-3: github.com/ansible/ansible
- step-ca Apache-2.0: github.com/smallstep/certificates; Caddy Apache-2.0: github.com/caddyserver/caddy; Let's Encrypt: letsencrypt.org
- Desktop Duplication, session 0 isolation, WUfB, WDAC, Delivery Optimization: learn.microsoft.com (respective topics)

### Assumptions / judgement (not independently confirmed)
- That nothing in this session's snapshot has changed licences since my knowledge (items marked VERIFY are highest risk: SharpSnmpLib version, iPXE terms, Squid, WSUS deprecation status, Smart App Control vs internal CA, ADK redistribution wording, Qwen/Mistral per-model licences, guacd native deps, SIGMA DRL scope).
- GPL "separate program" aggregation is acceptable for a commercial installer that merely ships/launches the tool; needs counsel.
- Hardware sizing numbers; effort estimates; that Windows MFT H.264 encoder usage is covered by OS licence.
- That Domain/Assistant/Autonomy/Remediation can host AI and workflow features (not audited).
- Internal-CA signed binaries do not satisfy SmartScreen/Smart App Control on unmanaged devices.

## 13. Overall recommendation (summary)

Native: workflow/automation, package repo, WUfB/WUA patch management, discovery + SNMP polling, compliance collectors with a DMS-authored baseline, internal CA + mTLS, classroom lock/message/monitor, approval-gated AI orchestration.
Integrate-optional: MeshCentral (remote, first choice), Guacamole, Veyon, osquery, restic, NetBox, Prometheus, LibreNMS/Zabbix/Wazuh via APIs, FreeRADIUS, Ollama/llama.cpp, Node-RED/Ansible, WSUS.
Avoid/never bundle: nmap/Npcap, Sysinternals Sysmon, CIS content, prebuilt WinPE, n8n, RustDesk server (AGPL; BYO only), Grafana/Zabbix inside the product, Llama/Gemma weights.
