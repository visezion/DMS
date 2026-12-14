# DMS: self-hosted device management for Windows fleets

[![Backend](https://github.com/visezion/DMS/actions/workflows/backend.yml/badge.svg?branch=main)](https://github.com/visezion/DMS/actions/workflows/backend.yml)
[![Agent and engine](https://github.com/visezion/DMS/actions/workflows/agent-engine.yml/badge.svg?branch=main)](https://github.com/visezion/DMS/actions/workflows/agent-engine.yml)
[![Licences](https://github.com/visezion/DMS/actions/workflows/licences.yml/badge.svg?branch=main)](https://github.com/visezion/DMS/actions/workflows/licences.yml)

DMS manages Windows PCs from one web dashboard that you host yourself: inventory, software and patches, policies, reboot-to-restore
protection, application control, Windows sign-in with the accounts you already have, Group Policy, imaging, remote support,
classrooms, network, assets and helpdesk, automation and backups.

It is built for schools, universities, businesses and public organisations that want to run their own IT management **without paying
anyone**:

- no licences, subscriptions or per-device fees;
- no purchased certificates (DMS has its own certificate authority);
- no required cloud service (AI is optional and can run locally);
- it works with what you already run: **OpenLDAP, Samba AD, Active Directory, Keycloak, MeshCentral, NetBox, Zabbix, S3 storage** and
  more ([integrations](#works-with-what-you-already-have)).

> **Current release: 0.9.0, a pilot release.** Core features are tested automatically and have been run against a real Samba AD
> domain controller, an OpenLDAP server, a virtual PC and a physical PC. Start with a pilot of a few PCs. Version 1.0.0 follows when
> the pilot has passed. Details: [Project status](#project-status).

---

## Contents

- [Install in about 15 minutes](#install-in-about-15-minutes)
- [What DMS does](#what-dms-does)
- [Works with what you already have](#works-with-what-you-already-have)
- [A typical school or university setup](#a-typical-school-or-university-setup)
- [Security](#security)
- [Versions, upgrades and deploying from GitHub](#versions-upgrades-and-deploying-from-github)
- [Project status](#project-status)
- [Known limits](#known-limits)
- [For developers](#for-developers)
- [Documentation](#documentation)
- [Licences](#licences)

---

## Install in about 15 minutes

### What you need

| | Minimum | Recommended for a pilot |
|---|---|---|
| Server | Ubuntu 22.04/24.04 or Debian 12, 64-bit (a VM is fine) | Ubuntu 24.04 LTS |
| CPU / memory | 2 CPU, 2 GB | 4 CPU, 8 GB |
| Disk | 15 GB free | 100 GB (images, backups) |
| Network | A fixed address; ports 80 and 443 open to the PCs | A DNS name such as `dms.your-org.example` |
| PCs | Windows 10/11 (Pro, Education or Enterprise) | |

Windows Server is supported too (native, no Docker): see [`deploy/windows/README.md`](deploy/windows/README.md).

### 1. Run the installer

```bash
curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash
```

If the menu closes at once (newer sudo versions run a piped command in the background, without keyboard input; the
installer tries to take the keyboard back and otherwise says so), start it this way, which always works:
`sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh)"`

A full-screen menu opens. Choose **Install DMS Server**:

```text
  ┌────────────────────────────────────────────────────────────────┐
  │                  ██████╗ ███╗   ███╗███████╗                   │
  │                  ██╔══██╗████╗ ████║██╔════╝                   │
  │                  ██║  ██║██╔████╔██║███████╗                   │
  │                  ██║  ██║██║╚██╔╝██║╚════██║                   │
  │                  ██████╔╝██║ ╚═╝ ██║███████║                   │
  │                  ╚═════╝ ╚═╝     ╚═╝╚══════╝                   │
  │                    DEVICE MANAGEMENT SYSTEM                    │
  │                    Ubuntu Server Installer                     │
  ├────────────────────────────────────────────────────────────────┤
  │  ❯ Install DMS Server                                          │
  │    Upgrade DMS                                                 │
  │    Configure Integrations                                      │
  │    Manage Services                                             │
  │    Backup & Restore                                            │
  │    System Diagnostics                                          │
  │    Repair Installation                                         │
  │    Uninstall DMS                                               │
  │    Exit                                                        │
  ├────────────────────────────────────────────────────────────────┤
  │  ↑↓ Navigate    ENTER Select    ESC Back    Q Quit             │
  └────────────────────────────────────────────────────────────────┘
```

It checks the server (memory, disk, ports, clock, internet) and asks for the address people and PCs will use. Then it installs
everything it needs, Docker included, and shows a progress screen. It installs **the newest stable release** and shows a
**one-time setup token**. There is no default account or password.

For scripts, give the answers instead: `... | sudo bash -s -- --url https://dms.your-org.example --yes`. To preview the screens
without installing anything: `bash install.sh --demo`.

### 2. Finish the setup wizard

Open `http://<server>/setup` in a browser and enter the token. The wizard creates:

1. your organisation (name, time zone);
2. the first administrator, with a password and an authenticator app (MFA);
3. the server address;
4. the certificates. Choose **internal CA**: DMS becomes its own free certificate authority.

### 3. Switch to production mode (HTTPS)

A new server starts in **testing mode**: plain HTTP only, for a first look or a test server. After the wizard made the
certificate, switch to **production mode**: HTTPS only, every HTTP request is redirected to HTTPS.

```bash
sudo dmsctl mode production          # or: sudo dms-setup > Configure Integrations > Server mode
```

Install the DMS root certificate on your PC (Settings → Certificates & trust shows how and its fingerprint). Push it to the lab PCs
with Group Policy once the domain connection works.

### 4. Add your first PCs

In the dashboard, open **Devices → Enroll devices** and build the agent installer. Install it on two or three PCs. They appear under
**Devices** within a minute.

### 5. Connect your directory (optional)

Under **Settings → Integrations**, add OpenLDAP, Active Directory or Samba AD. See
[what each integration adds](#works-with-what-you-already-have).

### Everyday commands

```bash
sudo dms-setup          # the full-screen menu again: upgrade, HTTPS, services, logs, backup, restore, repair
sudo dmsctl status      # health, certificates, latest backup
sudo dmsctl version     # installed version and the newest stable release
sudo dmsctl upgrade     # newest stable release: database dump, build, migrate, health check, rollback on failure
sudo dmsctl backup      # encrypted backup (copy it off the server)
sudo dmsctl doctor      # read-only checks of the server and the installation
```

The full step-by-step guide covers a test server first, then the live server, backups, restore drills and a pilot:
[`deploy/UBUNTU_GO_LIVE.md`](deploy/UBUNTU_GO_LIVE.md).

---

## What DMS does

| Area | What you can do |
|---|---|
| **Devices and inventory** | Enrol Windows PCs with a signed agent. Hardware and software inventory, groups, health and presence. Agent updates through DMS with automatic rollback |
| **Policies** | Settings, software, services, scheduled tasks and registry values per group, OU or person. Priority when two policies disagree, and automatic repair when someone changes a value outside DMS |
| **Software and patches** | Package catalogue (winget, MSI, EXE) with mandatory SHA-256. Windows Update rings and approvals. Patch runs that thaw protected PCs, install, verify and freeze them again |
| **Workstation protection (DMS Freeze)** | Reboot-to-restore: every restart returns the PC to an approved state. Maintenance windows, baseline versions, recovery. No kernel driver, Secure Boot stays on |
| **Application and device control** | Windows App Control for Business: audit first, then enforce, confirmed with your password. "Allow this app" from audit results, a one-click kill switch, USB restrictions |
| **Windows sign-in** | People sign in to domain PCs with their existing OpenLDAP user name and password. Accounts are created at the first sign-in and placed in an OU and groups per role. People who leave lose access automatically. [Details](#openldap--samba-ad-sign-in-to-windows-with-the-accounts-you-already-have) |
| **Group Policy** | Manage Samba AD Group Policy from the dashboard: GPOs, settings, links, security filtering, WMI filters, ADMX templates, import and export, which GPOs reach each PC, conflicts with DMS policies |
| **Imaging** | A library of Windows images. Re-image enrolled PCs from the dashboard, capture a reference PC, driver packs, USB kits for new or broken PCs |
| **Identity and access** | Directory of people, groups, OUs and computers. Single sign-on to the console (OpenID Connect), passkeys and security keys, MFA. Local admin password rotation with sealed escrow, temporary admin rights with approval |
| **Remote support** | Remote desktop, terminal and files through MeshCentral, Apache Guacamole or your own RustDesk server. Consent prompts on the user's screen, single-use links, full audit |
| **Classrooms and labs** | Rooms and timetables. Lab profiles applied and removed per class: website and app lists, USB, exam mode. Teacher console: lock with a message, sign out, restart, end the class |
| **Network** | Agent-based discovery, SNMP polling with switch ports, IP address management, unknown devices, Wake-on-LAN across subnets |
| **Assets and helpdesk** | Asset register fed by inventory, lifecycle and licence compliance. Tickets with SLAs, knowledge base, change approvals, self-service requests |
| **Automation** | Workflows with schedules, events, conditions, approvals and limits. Optional local AI that only proposes: a person always approves |
| **Backup and recovery** | Encrypted server backups to a key the server does not hold. Integrity checks and restore drills. Copies to a folder, NAS, S3 or SFTP |
| **Branch offices** | A relay that keeps working when the main server is unreachable and caches downloads |
| **Platform** | Setup wizard, internal certificate authority, several organisations in one installation, roles and permissions, tamper-evident audit log, your own branding, English and Turkish |

---

## Works with what you already have

DMS connects to the services an organisation already runs. Each integration is added in **Settings → Integrations** with a form,
a connection test and a health check; secrets are stored encrypted and never shown again. None of them is required, and DMS never
bundles them: you keep running and upgrading each service yourself.

### Directory and identity

| You run | What DMS does with it |
|---|---|
| **OpenLDAP** (or 389 DS) | Reads people, groups and computers into the DMS directory, including nested groups, administrator locks, expiry dates and extra attributes. Policies and dynamic groups can follow directory groups. DMS only reads; your directory stays the source of truth |
| **Active Directory** | The same directory sync: people, groups, computers and OUs. Dynamic device groups and policies by OU follow the computer accounts in AD |
| **Samba AD** | The domain your Windows PCs join. With OpenLDAP it enables Windows sign-in with OpenLDAP passwords (below). DMS also manages its **Group Policy**, places accounts in OUs and groups per role, and closes the accounts of people who leave |
| **Keycloak, Entra ID, Okta, Google Workspace** (any OpenID Connect provider) | Single sign-on for administrators into the DMS console. Local sign-in with a password and MFA stays available for emergencies |

#### OpenLDAP + Samba AD: sign in to Windows with the accounts you already have

Many schools and universities keep their accounts in OpenLDAP, but Windows needs a domain. DMS connects the two, so **nobody has to
change their password and you do not migrate accounts**:

1. A person types their OpenLDAP user name and password on a domain-joined PC.
2. The DMS sign-in service checks the password against OpenLDAP. It creates the person's Samba AD account if needed (restricted rights, in your managed OU) and aligns its password.
3. Windows signs the person in to the domain as usual: Group Policy, Kerberos and file shares all work.

On top of that:

- **Role rules:** students, lecturers and staff land in their own OU and security groups, decided from OpenLDAP attributes or groups. Link a different user GPO to each role on the same PC.
- **Account lifecycle:** when a person is locked, expires or is deleted in OpenLDAP, DMS disables their Samba AD account and moves it to a quarantine OU. It can also sign them out of PCs. Unlocking reverses everything. It runs in report-only mode until you switch it on, with limits on how many accounts one run may change.
- **Group Policy from the dashboard:** create and edit GPOs, link them to OUs, filter by security group or WMI, import ADMX templates, and see which GPOs reach each PC. Nothing is set up by hand on the domain controller: "Set up automatically" creates DMS's own accounts with only the rights they need.
- **Policies per OU or person:** a DMS policy can target every PC in an OU, or follow a person to every PC they sign in to.
- **Availability settings:** you decide what happens when DMS cannot be reached: refuse sign-in, or allow cached sign-ins for a limited time.

All of this was run against a real Samba AD domain controller, an OpenLDAP server and a physical PC (see [Project status](#project-status)).

### Remote support

| You run | What DMS does with it |
|---|---|
| **MeshCentral** | Technicians open a time-limited remote desktop, terminal or file session from a device page |
| **Apache Guacamole** | Remote desktop over RDP, SSH or VNC in the browser, without installing anything on the PC |
| **RustDesk** (your own server) | DMS links each PC to its RustDesk ID and shows technicians what to enter |

### Network and monitoring

| You run | What DMS does with it |
|---|---|
| **NetBox** | Prefixes from NetBox become DMS subnets; the subnets and addresses the agents see can be pushed back. DMS never deletes anything in NetBox |
| **LibreNMS**, **Zabbix** | Up/down status of the devices they monitor, shown next to the DMS network pages (read only) |
| **SNMP** switches and printers | Polling (v2c/v3) with LLDP neighbours and MAC-to-switch-port, no extra software |
| **Prometheus** | A `/metrics` endpoint (behind a token) with device, job, queue, backup and sync figures for your dashboards and alerts |

### Alerts, logging and automation

| You run | What DMS does with it |
|---|---|
| **Your mail server (SMTP)** | Alert and approval emails |
| **A SIEM or log collector (syslog)** | Security events in standard syslog (RFC 5424) |
| **Anything with a webhook** (chat, ticketing, your own scripts) | Each event as signed JSON over HTTPS |
| **Ollama, llama.cpp, vLLM** or any OpenAI-compatible API | Optional AI that summarises, explains and drafts. It only proposes; people decide. Without it DMS runs rule-based |

### Backups

| You run | What DMS does with it |
|---|---|
| **A NAS or mounted share** | Copies of the encrypted server backups |
| **S3-compatible storage** (MinIO, Ceph, Backblaze B2, Wasabi, AWS S3) | Uploads of the encrypted backups |
| **An SFTP server** | Uploads of the encrypted backups |
| **restic** (on the PCs) | Optional file backup of endpoints, with the binary you provide and verify by hash |

---

## A typical school or university setup

```text
   People (existing OpenLDAP accounts, no password change)
        │ sign in on a lab PC
        ▼
 ┌──────────────┐  checks the password   ┌────────────┐
 │ Windows PCs  │ ─────────────────────► │  OpenLDAP  │  source of truth for people and groups
 │  DMS agent   │                        └─────▲──────┘
 └──────┬───────┘                              │ reads people, groups, locks
        │ domain sign-in, Group Policy   ┌─────┴──────────────────────────────┐
        ▼                                │             DMS server              │
 ┌──────────────┐  accounts, OUs, groups │  dashboard · policies · protection  │
 │   Samba AD   │ ◄───────────────────── │  sign-in service · Group Policy     │
 │ (the domain) │  GPOs, lifecycle       │  imaging · backups · audit          │
 └──────────────┘                        └─────┬──────────────────────────────┘
                                               │ optional
                        MeshCentral · NetBox · Zabbix · S3 · SMTP · Keycloak · Ollama
```

1. Install DMS on an Ubuntu server ([above](#install-in-about-15-minutes)).
2. Add OpenLDAP as a directory source (read-only bind account).
3. Add the Samba AD connection and run **Group Policy → Domain connection → Set up automatically** with the domain Administrator login.
4. Turn on Windows sign-in and install the sign-in package on the lab PCs together with the agent.
5. Add role rules (for example students → `Students` OU), keep the account lifecycle in report mode for a week, then enforce it.
6. Protect lab PCs with DMS Freeze, add classroom timetables, and use patch runs in maintenance windows.

---

## Security

A management server can change every PC, so DMS is built to be hard to misuse:

- **Signed everything:** every command to a PC is signed and expires. Each PC signs its requests with its own key. Packages need a SHA-256 and a signature.
- **Pinned trust:** agents trust only your DMS root key, so a hijacked connection cannot inject commands.
- **People:** MFA, passkeys and security keys for every administrator, and no default accounts. Dangerous actions (enforcing lockdown, revealing passwords, running commands as SYSTEM, temporary admin rights, uninstalling protection) are confirmed with the admin's own password and audited.
- **Your data stays yours:**
  - secrets are encrypted at rest and never shown again;
  - organisations are strictly separated;
  - the audit log is tamper-evident;
  - backups are encrypted to a key the server does not hold.
- **Windows stays secure:** Secure Boot, Memory Integrity and driver signing stay on. DMS ships no kernel driver.
- **AI never acts on its own:** it can suggest, but never enforce, approve, restart, lock or run commands.

Details: [`SECURITY_REMEDIATION.md`](docs/strategy/SECURITY_REMEDIATION.md), [`AGENT_HARDENING.md`](docs/strategy/AGENT_HARDENING.md),
[`SETUP_AND_PKI.md`](docs/strategy/SETUP_AND_PKI.md).

---

## Versions, upgrades and deploying from GitHub

- **Versions** follow `MAJOR.MINOR.PATCH` ([`CHANGELOG.md`](CHANGELOG.md)). A **stable release** is a tag `vX.Y.Z`. It is published only after every test, security audit, licence check and build passes on GitHub.
- **Servers install only stable releases.** `sudo dmsctl upgrade` moves to the newest one: database dump first, automatic rollback if something fails, and no downgrades.
- **Deploy from GitHub (optional):** an organisation can let GitHub install each new stable release on its server after a person approves it. You need a restricted deploy user, a pinned host key and an approval step. It stays off until you configure it. Setup: [`docs/RELEASING.md`](docs/RELEASING.md).

---

## Project status

**0.9.0 is a pilot release.** *Built* means implemented and covered by automated tests. *Run on real systems* means tested
against real servers and PCs in a lab (Samba AD 4.19, OpenLDAP, Windows 11 virtual and physical PCs).

| Area | Built | Run on real systems |
|---|---|---|
| Devices, inventory, packages, policies (priority, drift repair, OU and per-person targeting) | yes | yes |
| Windows sign-in with OpenLDAP passwords, account creation, role rules, leaver lifecycle | yes | yes, including a physical PC |
| Group Policy for Samba AD (GPOs, filtering, WMI, ADMX, import/export) | yes | yes |
| Agent updates through DMS | yes | yes, virtual and physical PC |
| DMS Freeze reboot-to-restore | yes | one virtual PC; physical PCs pending |
| Application control | yes | audit mode on Windows 11 Pro |
| Load (server) | yes | about 40 requests/s with no errors on a desktop with PostgreSQL; the Linux server is to be measured |
| Ubuntu installer, backup, restore, upgrade | yes | not yet on a real Ubuntu server: try a test server first |
| Patch runs, imaging, remote support, classroom, network, helpdesk | yes | not yet |
| Offline sign-in grace, several domain controllers | yes | not yet |

Plan to 1.0.0: a pilot in one lab room (5–10 PCs, 1–2 weeks), the Ubuntu installer on a real server, DMS Freeze and re-imaging on
physical PCs, and a load test on the Linux server.

---

## Known limits

- **Endpoints are Windows only** (10/11). Linux and macOS agents are not planned for 1.0.
- **Windows domain sign-in needs Samba AD** (or Active Directory). OpenLDAP on its own cannot sign people in to Windows; DMS uses it as the password source.
- **BitLocker** cannot be combined with DMS Native Protection on the same volume (a Microsoft limitation). Use the re-image provider for BitLocker PCs.
- **Local administrators** can bypass most controls on their own PC. DMS detects, repairs and alerts. Keep students and staff out of the Administrators group and use temporary admin rights.
- **No purchased code-signing certificate:** SmartScreen trusts the agent only on PCs where the DMS root certificate is installed. The Windows files are not code-signed yet.
- **Browsers** warn on PCs that do not have the DMS root certificate installed. With a public DNS name you can use a public certificate instead (the wizard's public/ACME mode, for example with Caddy and Let's Encrypt: [`deploy/docker/Caddyfile.example`](deploy/docker/Caddyfile.example)).

---

## For developers

### Run from source

```bash
cd backend
cp .env.example .env            # SQLite works out of the box
composer install && npm install && npm run build
php artisan key:generate
php artisan migrate
php artisan dms:setup           # creates the first administrator (there is no default password)
php artisan serve               # http://127.0.0.1:8000/admin/login
php artisan schedule:work       # maintenance windows, timetables, health checks, backups
```

Agent, engine and gateway (.NET SDK as pinned in `agent/global.json`):

```bash
dotnet test agent/Dms.Agent.sln
dotnet test freeze/Dms.Freeze.sln
dotnet test gateway/Dms.Gateway.sln
```

### Stack

| Part | Technology |
|---|---|
| Server | Laravel 12 / PHP 8.2+, a modular monolith with enforced module boundaries (Deptrac) |
| Database, cache | PostgreSQL 16 (SQLite for development and tests), Valkey 8 |
| Windows agent | .NET 8 service in C#, no PowerShell dependency (keeps working under App Control enforce) |
| Protection engine | .NET 8 service and console (`dmsfreeze`) |
| Windows sign-in | C++ credential provider, .NET logon service, .NET authentication service |
| Branch relay | .NET 8, Windows or Linux |
| Deployment | Docker Compose (nginx, app, queue, scheduler, PostgreSQL, Valkey), `install.sh` and `dmsctl` |

### Repository layout

| Folder | Contents |
|---|---|
| [`backend/`](backend/) | Dashboard, REST and device API, all modules, about 2,000 tests |
| [`agent/`](agent/) | Windows agent, updater, classroom helper, GUI installer, tests |
| [`freeze/`](freeze/) | DMS Freeze protection engine, console, docs |
| [`identity/`](identity/) | Windows sign-in: credential provider, logon service, authentication service, package |
| [`gateway/`](gateway/) | Branch relay |
| [`deploy/`](deploy/) | Installer, `dmsctl`, Docker Compose, Windows Server installer, guides |
| [`docs/`](docs/) | Architecture, module designs, runbooks, release process |
| [`.github/workflows/`](.github/workflows/) | Tests, security audit, module boundaries, licence check, release, deploy |

### Tests and checks

Every pull request runs the backend tests (PHPUnit), `composer audit`, Deptrac module boundaries, the agent and engine tests
(.NET on Windows), a licence check that fails on GPL/AGPL/SSPL/BUSL or unknown licences in shipped dependencies, and CodeQL.
Contributions follow the same path: a pull request to `main` with green checks. Releases are cut as described in
[`docs/RELEASING.md`](docs/RELEASING.md).

---

## Documentation

| Topic | Document |
|---|---|
| Install a test server and a live server | [`deploy/UBUNTU_GO_LIVE.md`](deploy/UBUNTU_GO_LIVE.md) |
| Installer options, Docker, Windows Server | [`deploy/README.md`](deploy/README.md), [`deploy/windows/README.md`](deploy/windows/README.md) |
| Versions, releases, deploying from GitHub | [`docs/RELEASING.md`](docs/RELEASING.md), [`CHANGELOG.md`](CHANGELOG.md) |
| Setup path and debugging order, with pictures | [`docs/GETTING_STARTED.md`](docs/GETTING_STARTED.md) ([Türkçe](docs/GETTING_STARTED.tr.md)) |
| Daily operations and incidents | [`docs/runbooks/operations.md`](docs/runbooks/operations.md) |
| Every function, page and API | [`docs/FUNCTIONS_GUIDE.md`](docs/FUNCTIONS_GUIDE.md) |
| Diagnose this PC, health check, software usage, power schedules, room calendar | [`DIAGNOSTICS.md`](docs/DIAGNOSTICS.md) ([Türkçe](docs/DIAGNOSTICS.tr.md)), [`HEALTH_CHECK.md`](docs/HEALTH_CHECK.md) ([Türkçe](docs/HEALTH_CHECK.tr.md)), [`SOFTWARE_USAGE.md`](docs/SOFTWARE_USAGE.md) ([Türkçe](docs/SOFTWARE_USAGE.tr.md)), [`POWER_SCHEDULES.md`](docs/POWER_SCHEDULES.md) ([Türkçe](docs/POWER_SCHEDULES.tr.md)), [`ROOM_CALENDAR.md`](docs/ROOM_CALENDAR.md) ([Türkçe](docs/ROOM_CALENDAR.tr.md)) |
| Identity and Windows sign-in | [`IDENTITY.md`](docs/strategy/IDENTITY.md), [`IDENTITY_LOGON_CONTRACT.md`](docs/strategy/IDENTITY_LOGON_CONTRACT.md) |
| Integrations framework | [`INTEGRATIONS_FRAMEWORK.md`](docs/strategy/INTEGRATIONS_FRAMEWORK.md) |
| Setup wizard, certificates, `dmsctl` | [`SETUP_AND_PKI.md`](docs/strategy/SETUP_AND_PKI.md) |
| Backup and disaster recovery | [`BACKUP_AND_DR.md`](docs/strategy/BACKUP_AND_DR.md) |
| Application control, patching, remote support, classroom, network | [`APP_CONTROL_LOCKDOWN.md`](docs/strategy/APP_CONTROL_LOCKDOWN.md), [`PATCH_MANAGEMENT.md`](docs/strategy/PATCH_MANAGEMENT.md), [`REMOTE_SUPPORT.md`](docs/strategy/REMOTE_SUPPORT.md), [`CLASSROOM.md`](docs/strategy/CLASSROOM.md), [`NETWORK.md`](docs/strategy/NETWORK.md) |
| DMS Freeze | [`freeze/docs/`](freeze/docs/), especially [`native-protection/`](freeze/docs/native-protection/) |
| Architecture and strategy | [`docs/architecture/architecture.md`](docs/architecture/architecture.md), [`DMS_STRATEGIC_ASSESSMENT.md`](docs/strategy/DMS_STRATEGIC_ASSESSMENT.md) |

The dashboard has the same guides built in (English and Turkish) at `/admin/docs`, with a help panel on every page.

---

## Licences

- **A licence for DMS itself has not been published yet.** The code is owned by the project owner.
- DMS ships only permissively licensed dependencies (MIT, BSD, Apache-2.0, ISC). The licence check in CI enforces this; see
  [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md).
- Services DMS integrates with (Samba AD, OpenLDAP, MeshCentral, Guacamole, Keycloak, NetBox, Zabbix, LibreNMS, Ollama, restic)
  run as **separate programs you install**. DMS never bundles or links them. It also never bundles WinPE/ADK, CIS Benchmarks,
  Sysmon, nmap or AI model weights.
- Licence research: [`docs/strategy/research/08-licence-verification.md`](docs/strategy/research/08-licence-verification.md). This
  is not legal advice; get a legal review before commercial distribution.
