# DMS: self-hosted IT management platform

DMS is a **self-hosted, organisation-independent IT management platform** for Windows fleets. One dashboard covers endpoint
management, reboot-to-restore protection, application lockdown, software and patch deployment, identity, remote support,
classroom labs, network visibility, assets and helpdesk, automation and backup.

It started as a university computer-lab tool. The goal now is a platform that any school, business or public organisation can
run on its own infrastructure, with **no mandatory third-party payments**:
- no paid licences, subscriptions or per-device fees;
- no purchased TLS or code-signing certificates;
- no paid cloud or AI services.

> **Status: experimental, not production-ready.** Most modules are implemented and covered by automated tests. Only parts have been
> verified on real Windows, on a single lab VM (Windows 11 Pro, Secure Boot ON, Memory Integrity ON). Physical-hardware pilots,
> load tests and real-server verification of several connectors are still open. See [Project status](#project-status) and
> [`docs/strategy/DMS_STRATEGIC_ASSESSMENT.md`](docs/strategy/DMS_STRATEGIC_ASSESSMENT.md).

---

## Contents

- [What DMS does](#what-dms-does)
- [Design principles](#design-principles)
- [Architecture](#architecture)
- [Repository layout](#repository-layout)
- [DMS Freeze: reboot-to-restore](#dms-freeze-reboot-to-restore)
- [Security model](#security-model)
- [Getting started](#getting-started)
- [Operator commands](#operator-commands)
- [Testing and CI](#testing-and-ci)
- [Project status](#project-status)
- [Known limits](#known-limits)
- [Documentation map](#documentation-map)
- [Licences and third-party software](#licences-and-third-party-software)

---

## What DMS does

| Area | What you can do | Where |
|---|---|---|
| **Devices and inventory** | Enrol Windows PCs with a signed agent; hardware and software inventory (delta updates); groups; device health and presence; agent updates with automatic rollback | Devices |
| **Workstation protection (DMS Freeze)** | Reboot-to-restore for C:. Every restart returns the PC to an approved baseline. Freeze/thaw, scheduled maintenance windows, baseline versions, recovery boot, re-image recovery (preview) | Workstation Protection |
| **Application control and device control** | Windows App Control for Business policies: audit first, then enforce with a second person's approval; "allow this app" from audit results; one-click kill switch; USB / device-installation restrictions | Security → Application control |
| **Software and patches** | Package catalogue (winget, MSI, EXE, archives) with mandatory SHA-256 and signed packages; policy engine (12+ rule types); Windows Update for Business policies, update scans, rings and approvals; **patch runs that thaw protected PCs, install, verify and refreeze** | Software and updates |
| **Identity and access** | Directory (OUs, people, groups, computers); LDAP / Active Directory sync; console SSO (OIDC); passkeys and security keys (WebAuthn); TOTP and recovery codes; local admin password rotation (LAPS-like, sealed escrow); temporary admin rights with approval | People and support → Directory |
| **Remote support** | MeshCentral and Apache Guacamole connectors (RustDesk as bring-your-own-server); consent prompts on the user's screen; single-use session links; full audit | People and support → Remote support |
| **Classrooms and labs** | Rooms and timetable; lab profiles applied and reverted automatically per class (website lists, app lists, USB, exam mode); teacher console (lock with message, messages, sign-out, restart, end class); usage reports | Classrooms and network |
| **Network** | Agent-based discovery (interfaces, ARP, opt-in subnet sweep); SNMP v2c/v3 polling incl. LLDP and MAC-to-switch-port; IPAM-lite; unknown-device list; cross-subnet Wake-on-LAN; NetBox, LibreNMS and Zabbix connectors | Classrooms and network |
| **Assets and helpdesk** | Asset register fed by inventory, lifecycle history, barcode labels, licence compliance, replacement planning; tickets with SLAs, knowledge base, change approvals, automatic incident tickets from critical events, self-service request form | Devices / People and support |
| **Automation and AI** | Workflow engine (schedules, events, conditions, approvals, retries, blast-radius limits); templates such as protected maintenance, self-heal and offline alerts; optional **local** AI (Ollama, llama.cpp or any OpenAI-compatible endpoint) that only **proposes**, while a person approves | Automation |
| **Integrations** | Connector framework with UI-generated settings, write-only secrets, health checks and a delivery outbox: SMTP, signed webhooks, syslog, LDAP, OIDC, MeshCentral, Guacamole, NetBox, backup targets, LLM providers | Settings → Integrations |
| **Backup and recovery** | Encrypted DMS server backups (the server holds only a public key); integrity checks; automatic restore drills; local, S3 or SFTP destinations; configuration history with rollback; optional endpoint file backup (restic) | Settings → Backup and recovery |
| **Branch offices** | Agent Gateway / relay: pass-through relay with store-and-forward when the main server is unreachable, a hash-verified download cache, agent failover | Devices → Branch relays |
| **Platform** | First-run setup wizard; internal certificate authority (server TLS + device mTLS); fail-closed multi-tenancy (one install can host several organisations); role-based access; audit log; branding on every page; Settings hub and Ctrl+K quick search | Settings |

---

## Design principles

These come from the owner's product brief and drive every decision:

1. **Zero mandatory cost.** Anything DMS needs must be usable without paying a third party. Optional integrations, such as WSUS or
   commercial identity providers, stay optional. GPL/AGPL components run only as separate, customer-installed services, never linked
   into DMS.
2. **Organisation-independent.** No hardcoded IPs, domains, LDAP servers or names. Everything is configured in the dashboard or the
   setup wizard.
3. **Security first.** A compromised management server compromises the organisation, so the defaults are:
   - signed commands, signed device requests, root-pinned trust and signed packages;
   - MFA and approvals for dangerous actions;
   - fail-closed tenancy and a tamper-evident audit log.
4. **Never weaken Windows security.** Secure Boot, Memory Integrity (HVCI) and driver signing stay on. DMS ships **no kernel
   driver** in production.
5. **Honesty.** No fake dashboards or simulated success. Nothing is called production-ready without evidence. AI never acts on its
   own.

---

## Architecture

```text
            Administrators (browser: password + MFA / passkey, optional SSO)
                                   │ HTTPS
                       ┌───────────▼────────────┐
                       │  Reverse proxy (nginx)  │  internal CA or your own certificate
                       └───────┬───────────┬─────┘
             admin UI / API    │           │  agent traffic (signed, optional mTLS)
        ┌──────────────────────▼──┐     ┌──▼──────────────────────┐      branch / offline site
        │  DMS core (Laravel 11)   │◄────┤ Agent Gateway (.NET 8)  │◄───── relay: store & forward,
        │  modular monolith        │     │ (optional, stateless)    │       hash-verified cache
        │  web + API, queue        │     └──────────────────────────┘
        │  workers, scheduler      │
        └──┬─────────┬─────────┬───┘
           │         │         │
     PostgreSQL   Valkey    File / object storage        Optional, customer-installed services:
     (SQLite      (queue,   (packages, releases,         Samba AD, Keycloak, MeshCentral, Guacamole,
      for dev)    cache)     backups)                    NetBox, LibreNMS, Ollama, restic, …
                                   ▲
                                   │ HTTPS polling with Ed25519-signed requests;
                                   │ commands Ed25519-signed by the server
                  ┌────────────────┴─────────────────┐
                  │  Windows agent (.NET 8 service)   │  inventory, jobs, policies, patching,
                  │  + DMS Freeze engine               │  lockdown, classroom, remote consent,
                  └────────────────────────────────────┘  identity (LAPS/JIT), backup
```

- **Backend:** Laravel 11 / PHP 8.2+. A modular monolith, with area controllers and domain services enforced by deptrac layers. The
  former 10,000-line admin controller has been split.
- **Agent:** .NET 8 Windows service written in C#. It avoids PowerShell so it keeps working under App Control "enforce", which puts
  PowerShell into Constrained Language Mode. Updates are applied by a C# updater with automatic rollback.
- **DMS Freeze engine:** .NET 8 service and console (`dmsfreeze`) that implements the protection providers.
- **Agent Gateway:** .NET 8, cross-platform (Windows or Linux), with no signing keys. It can delay traffic but never forge commands
  or device requests.
- **Database:** PostgreSQL 16 in production (row-level security available); SQLite for development and tests. Valkey (BSD) is used
  instead of Redis because of Redis 7.4+ licence terms.

---

## Repository layout

| Folder | Contents |
|---|---|
| [`backend/`](backend/) | Laravel application: admin dashboard, REST API, device API, all modules, tests (about 1,700) |
| [`agent/`](agent/) | Windows agent (`Dms.Agent.Service`, `Dms.Agent.Core`), C# updater, classroom session helper, GUI installer, tests (about 1,190) |
| [`freeze/`](freeze/) | DMS Freeze protection engine, console, docs; the kernel-driver research is kept separately on branch `feature/dms-freeze-kernel-driver` |
| [`gateway/`](gateway/) | Agent Gateway / branch relay (Windows/Linux, Docker image, systemd unit) |
| [`deploy/`](deploy/) | Docker Compose (PostgreSQL + Valkey + nginx), `dmsctl` install/backup/restore/upgrade tool, TLS examples |
| [`docs/`](docs/) | Architecture, strategy and research, module designs, runbooks |
| [`.github/workflows/`](.github/workflows/) | CI: backend tests, agent/engine/gateway tests, licence check, release build |

---

## DMS Freeze: reboot-to-restore

DMS Freeze makes a lab PC come back clean after every restart, like Deep Freeze, without a custom kernel driver and without buying a
code-signing certificate.

| Provider | How it works | Status |
|---|---|---|
| **DMS Native Protection (`vhdx`)**, primary | Windows boots natively from a baseline VHDX through a per-boot differencing disk. Microsoft-signed bootmgr/winload/vhdmp only. Maintenance boots a thaw disk; refreeze turns it into a new baseline version | **Lab-verified on one VM** (see below) |
| Re-image recovery (`recovery`) | One-time WinPE boot re-applies a baseline image; covers BitLocker PCs and unbootable machines | Preview (designed and simulated, not lab-run) |
| UWF | Windows Unified Write Filter | Optional; Enterprise/Education only; not promoted |
| Kernel filter driver | Research only; needs an EV certificate and Microsoft signing to load with Secure Boot/HVCI | Not used in production |

**Verified on the lab VM (Windows 11 Pro, Secure Boot ON, Memory Integrity running):**
- restore of files, registry and System32 after a restart;
- a hard power-off;
- thaw → install → refreeze into new baseline versions;
- hands-off refreeze across engine versions;
- hidden boot menu and locked state folder for students;
- host-space guard;
- the hardened agent upgrading inside a maintenance window.

Full evidence log: [`freeze/docs/native-protection/PRODUCTION_READINESS_REPORT.md`](freeze/docs/native-protection/PRODUCTION_READINESS_REPORT.md).

**Trade-offs (disclosed):**
- BitLocker cannot protect the host volume with native VHDX boot (a Microsoft limitation); use the re-image provider for BitLocker PCs.
- Hibernation is unsupported.
- A local administrator or someone with physical access can tamper. DMS detects, repairs and alerts. It does not claim to be
  tamper-proof. **Students should not be local administrators.**

---

## Security model

- **Commands:** every job sent to a PC is an Ed25519-signed envelope with an expiry and replay protection.
- **Trust root:** the agent pins an offline-style root key (`dms:trust-root`). Command keysets, key rotations and packages are
  signed by it, so a hijacked connection cannot inject commands.
- **Device identity:** each PC signs every request with its own key, stored encrypted with Windows DPAPI on the device. Strict
  mode (`dms:device-auth required`) rejects anything unsigned. Optional mTLS uses device certificates from the internal CA.
- **Downloads:** a SHA-256 is mandatory, downloads only come from the server's origin (or origins the signed policy allows), and the
  package signature is verified. `run_command` is off unless a signed agent policy enables it.
- **Administrators:**
  - MFA (TOTP, passkeys or security keys, recovery codes);
  - expiring API tokens with scopes;
  - no default accounts (`dms:setup` or the setup wizard);
  - `platform.admin` is separated from tenant administrators;
  - second-person approval for dangerous actions such as enforcing lockdown, installing protection, revealing local admin
    passwords, granting temporary admin rights or running patch windows on protected PCs.
- **AI guardrails:** AI and automation may suggest, but they can never enforce, approve, restart, lock or run commands.
- **Data:**
  - secrets are encrypted at rest and write-only in the UI;
  - fail-closed tenant isolation;
  - hash-chained audit log;
  - backups encrypted to a key the server does not hold.
- **Certificates:** the built-in internal CA gives free HTTPS and agent mTLS. Install its root on managed PCs through enrolment or
  Group Policy. Browsers on unmanaged PCs will warn.

Details: [`docs/strategy/SECURITY_REMEDIATION.md`](docs/strategy/SECURITY_REMEDIATION.md),
[`docs/strategy/AGENT_HARDENING.md`](docs/strategy/AGENT_HARDENING.md),
[`docs/strategy/SETUP_AND_PKI.md`](docs/strategy/SETUP_AND_PKI.md).

---

## Getting started

### Install

On a fresh Ubuntu 22.04/24.04 or Debian 12 server, one command checks the server, installs Docker and every other
dependency, installs **the newest stable release**, and prints a one-time setup token. It asks for the server address:

```bash
curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash
```

Then open `http://<server>/setup`, enter the token and finish the wizard (organisation, first admin with MFA, server
address, certificates), and run `sudo dmsctl enable-tls`. Everyday use:

```bash
sudo dmsctl status      # health, certificates, latest backup
sudo dmsctl version     # installed version and the newest stable release
sudo dmsctl upgrade     # newest stable release: database dump, build, migrate, health check, rollback on failure
sudo dmsctl backup      # encrypted backup (store it off the server)
```

Step-by-step guide for a test server and a live server: [`deploy/UBUNTU_GO_LIVE.md`](deploy/UBUNTU_GO_LIVE.md). Options,
ports and the Windows Server route: [`deploy/README.md`](deploy/README.md#install-on-a-new-server). Versions, releases and
deploying from GitHub with an approval step: [`docs/RELEASING.md`](docs/RELEASING.md); changes per version:
[`CHANGELOG.md`](CHANGELOG.md). The Linux install path has not yet been run on a real server: try it on a test server first.
### Development (Windows or Linux)

**Backend** (PHP 8.2+, Composer, Node for front-end assets):

```bash
cd backend
cp .env.example .env            # SQLite works out of the box for development
composer install
php artisan key:generate
php artisan migrate
php artisan dms:setup           # creates the first administrator (there is no default password)
php artisan serve               # http://127.0.0.1:8000/admin/login
```

The scheduler (`php artisan schedule:work`) runs maintenance windows, patch runs, classroom timetables, health checks and backups.

**Agent, engine and gateway** (.NET SDK as pinned in `agent/global.json`):

```bash
dotnet test agent/Dms.Agent.sln
dotnet test freeze/Dms.Freeze.sln
dotnet test gateway/Dms.Gateway.sln
```

Build and push an agent release to a PC from the server:

```bash
php artisan dms:agent:release build 1.7.1
php artisan dms:agent:release push --device=<host name> --base-url=https://dms.example.org
```

### First steps in the dashboard

1. **Settings → All settings** (gear icon): set organisation name, branding and integrations.
2. **Devices → Enroll devices**: create an enrolment token and installer, install the agent on a PC.
3. **Workstation Protection → Computers → Check this PC**: run the pre-install check for DMS Native Protection. Test it on a spare
   PC with a full disk backup first.
4. Press **Ctrl+K** anywhere to jump to any page or setting.

---

## Operator commands

| Command | Purpose |
|---|---|
| `dms:setup [--web]` | Create the first administrator, or a one-time token for the web setup wizard |
| `dms:pki init / status / renew` | Internal certificate authority, server certificate, device certificates |
| `dms:trust-root init / status / rotate / offer` | Agent trust root that signs keysets and packages |
| `dms:device-auth status / required / compat` | Device request-signing mode |
| `dms:agent:release build / push / list` | Build, register and push agent releases |
| `dms:backup run / verify / drill / keygen` | Encrypted server backups (restore is CLI-only via `dmsctl restore`) |
| `dms:tenancy:audit [--fix]` | Check that all business rows belong to an organisation |
| `dms:packages:hash` | Backfill SHA-256 for packages (agents refuse unhashed downloads) |
| `dms:directory:sync` | Sync LDAP / Active Directory sources |
| `dms:keys:rotate` | Rotate the command-signing key |

Scheduled ticks (`dms:*:tick`, health, delivery, sweeps) run from `routes/console.php` via the Laravel scheduler.

---

## Testing and CI

| Suite | Command | Approximate size |
|---|---|---|
| Backend (PHPUnit, in-memory SQLite) | `cd backend && php artisan test` | about 1,700 tests |
| Windows agent | `dotnet test agent/Dms.Agent.sln` | about 1,190 tests |
| DMS Freeze engine | `dotnet test freeze/Dms.Freeze.sln` | about 2,000 tests |
| Agent Gateway | `dotnet test gateway/Dms.Gateway.sln` | about 40 tests |

GitHub Actions run all suites, a `composer audit`, deptrac module boundaries and a **licence check** that fails on GPL/AGPL/SSPL/BUSL
or unknown licences in production dependencies. That check also generates `THIRD-PARTY-NOTICES.md`. A tag `vX.Y.Z` runs all of
them again and publishes a GitHub release only when everything passes (see [`docs/RELEASING.md`](docs/RELEASING.md)).

Real Windows behaviour (boot, BCD, VSS, DISM, App Control, WUA, Win32 account APIs) is covered by fakes in CI and by lab experiments
documented in the strategy and Freeze docs.

---

## Project status

Rough maturity per area. *Code* means implemented and tested with fakes. *Proven* means verified on real Windows or real services.

| Area | Code | Proven on real systems |
|---|---|---|
| Endpoint management, inventory, packages, policies | mature | lab VM |
| DMS Native Protection (reboot-to-restore) | mature | **one lab VM**; physical PCs pending |
| Security hardening (signing, trust root, DPAPI keys, MFA) | mature | lab VM (agent 1.7.1) |
| Application control (App Control for Business) | implemented | audit verified on Win11 Pro; enforce partially |
| Patch management | implemented | not yet |
| Identity (directory, LDAP, OIDC, WebAuthn, LAPS, JIT) | implemented | not yet (needs real AD/IdP) |
| Remote support, classroom, network, assets/helpdesk | v1 implemented | not yet |
| Automation and local AI | v1 implemented | not yet |
| Backup and DR, setup wizard, PKI, relay | v1 implemented | not yet (needs a real server) |
| Multi-tenancy | implemented (fail-closed) | tests only |

**Next milestones:**
- a physical-PC pilot on owner-approved spare lab machines;
- a real Linux server install with `dmsctl`;
- verification against a real AD/OpenLDAP, MeshCentral and Guacamole;
- optional Samba AD integration for Windows logons with OpenLDAP credentials;
- load tests (5,000 simulated agents).

---

## Known limits

- **Windows only** for endpoints today. Linux/macOS agents are future research.
- **BitLocker** cannot be used with DMS Native Protection on the host volume (Microsoft limitation). Use the re-image provider for
  BitLocker PCs.
- **Local administrators** can bypass most client-side controls. DMS detects, repairs and alerts. Keep students and staff out of
  the Administrators group and use temporary admin rights instead.
- **Windows domain logon** needs Active Directory, or Samba AD as a separate service. Plain OpenLDAP cannot sign users in to Windows
  by itself.
- **Code signing:** without a purchased certificate, SmartScreen and Smart App Control trust works only on managed PCs where the
  internal CA root is installed.
- Several connectors and modules are verified only against simulated services so far (see the status table).

---

## Documentation map

| Topic | Document |
|---|---|
| Strategy, decisions, roadmap | [`docs/strategy/DMS_STRATEGIC_ASSESSMENT.md`](docs/strategy/DMS_STRATEGIC_ASSESSMENT.md) |
| Research (backend, agent, identity, protection, architecture, licences) | [`docs/strategy/research/`](docs/strategy/research/) |
| Security fixes / agent hardening | [`SECURITY_REMEDIATION.md`](docs/strategy/SECURITY_REMEDIATION.md), [`AGENT_HARDENING.md`](docs/strategy/AGENT_HARDENING.md) |
| Setup wizard, internal PKI, `dmsctl` | [`SETUP_AND_PKI.md`](docs/strategy/SETUP_AND_PKI.md) |
| Multi-tenancy | [`TENANCY.md`](docs/strategy/TENANCY.md) |
| Modules and controllers | [`MODULES.md`](docs/strategy/MODULES.md) |
| Integrations framework | [`INTEGRATIONS_FRAMEWORK.md`](docs/strategy/INTEGRATIONS_FRAMEWORK.md) |
| Application control | [`APP_CONTROL_LOCKDOWN.md`](docs/strategy/APP_CONTROL_LOCKDOWN.md) |
| Identity | [`IDENTITY.md`](docs/strategy/IDENTITY.md) |
| Patch management | [`PATCH_MANAGEMENT.md`](docs/strategy/PATCH_MANAGEMENT.md) |
| Remote support / classroom / network | [`REMOTE_SUPPORT.md`](docs/strategy/REMOTE_SUPPORT.md), [`CLASSROOM.md`](docs/strategy/CLASSROOM.md), [`NETWORK.md`](docs/strategy/NETWORK.md) |
| Assets and helpdesk | [`ASSETS_AND_HELPDESK.md`](docs/strategy/ASSETS_AND_HELPDESK.md) |
| Automation and AI | [`AUTOMATION_AND_AI.md`](docs/strategy/AUTOMATION_AND_AI.md) |
| Backup and disaster recovery | [`BACKUP_AND_DR.md`](docs/strategy/BACKUP_AND_DR.md) |
| Agent Gateway / relays | [`AGENT_GATEWAY.md`](docs/strategy/AGENT_GATEWAY.md) |
| Dashboard design system and branding | [`DESIGN_SYSTEM.md`](docs/strategy/DESIGN_SYSTEM.md) |
| DMS Freeze (protection engine) | [`freeze/docs/`](freeze/docs/), especially [`native-protection/`](freeze/docs/native-protection/) |
| Deployment | [`deploy/README.md`](deploy/README.md) |
| Functions guide (admin reference) | [`docs/FUNCTIONS_GUIDE.md`](docs/FUNCTIONS_GUIDE.md) |

The dashboard also has built-in documentation and an update log at `/admin/docs`.

---

## Licences and third-party software

- DMS code is owned by the project owner. **A licence for DMS itself has not been published yet.**
- DMS ships only permissively licensed dependencies (MIT, BSD, Apache-2.0, ISC, MPL as files). The CI licence check enforces this
  and generates [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md). Icons are Lucide (ISC).
- **Never bundled:** CIS Benchmarks, Sysmon, nmap/Npcap, WinPE/ADK, AI model weights.
- **External tools are optional, customer-installed services** that DMS talks to over the network:
  - Copyleft tools (Samba AD, Zabbix 7+, LibreNMS, FreeRADIUS) only run as separate programs.
  - Permissive ones (MeshCentral, Apache Guacamole, Keycloak, NetBox, restic, Ollama) are also kept external, so DMS stays small and
    each tool stays independently upgradable.
- Verified licence research: [`docs/strategy/research/08-licence-verification.md`](docs/strategy/research/08-licence-verification.md).
  Nothing here is legal advice; a legal review is recommended before commercial distribution.
