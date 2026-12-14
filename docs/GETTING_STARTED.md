# Getting started: what to do first and next

[Türkçe](GETTING_STARTED.tr.md)

This page is the short path through DMS: the order of the setup, and the order in which to look when something does not work. The same text is in the dashboard under **Docs**. The dashboard page **Getting started** (menu, Overview) checks every step below live from the real state of your system.

## The big picture

The server holds the dashboard, a scheduler, a queue worker and the database. An agent on every managed PC checks in to the server over HTTPS and runs the signed jobs it receives. A directory (LDAP or OpenLDAP), Samba AD and a print server are optional.

![How DMS works: the administrator's browser, the DMS server with dashboard, scheduler, queue worker and database, the agents on the PCs, and the optional directory, Samba AD and print server](../backend/public/images/docs/how-dms-works.svg)

## The setup path

DMS is set up in four parts. Do them in this order. Solid boxes are required for production, dashed boxes are optional.

![The 16 setup steps in four parts, required steps solid and optional steps dashed](../backend/public/images/docs/setup-path.svg)

### Part 1. Secure the server

| Step | Needed | Details |
|---|---|---|
| The server uses HTTPS | Required | Server mode in the Docs page; `sudo dmsctl mode production` |
| Your account uses two-step sign-in | Required | Setup wizard (`/setup`) creates the first administrator with an authenticator app |
| A second administrator exists | Required | Access, Users |
| Backups run and are recent | Required | [`BACKUP_AND_DR.md`](strategy/BACKUP_AND_DR.md) |
| Background services are running (scheduler and queue worker) | Required | `sudo dmsctl status`; see the debugging order below |

### Part 2. Connect your organization

| Step | Needed | Details |
|---|---|---|
| Organization name and time zone | Required | Settings, Organization |
| Your user directory (LDAP, OpenLDAP or SSO) is connected | Optional | [`INTEGRATIONS_FRAMEWORK.md`](strategy/INTEGRATIONS_FRAMEWORK.md) |
| The Windows domain (Samba AD) is connected | Optional | [`IDENTITY.md`](strategy/IDENTITY.md) |
| Email (SMTP) for alerts | Optional | Settings, Integrations |

### Part 3. Prepare the PCs

| Step | Needed | Details |
|---|---|---|
| The agent installer is ready | Required | Agent delivery: Build and Register, one release Active |
| The first PC is enrolled | Required | Enroll Devices: One-Click Install Agent, run as Administrator on the PC |
| PCs are in groups | Required | Groups |

### Part 4. Deliver software and settings

| Step | Needed | Details |
|---|---|---|
| Software to install | Optional | Software Packages |
| A policy is assigned | Optional | Policies, assigned to a group |
| The protection engine is ready (DMS builds it itself) | Optional | Protection (DMS Freeze) |
| A health check passes on a test PC | Optional | Settings, Health check (tests the server and one always-on PC; runs daily) |
| Printers reach the PCs | Optional | Printing |

## The Getting started page

![The Getting started page with five numbered callouts](../backend/public/images/docs/getting-started-page.svg)

1. **Progress.** Shows how many required and optional steps are done.
2. **Ready for production.** When every required step is done, an administrator ticks "This system is ready for production". It is written to the audit log. If a required step breaks later, the page shows "Was ready, now needs attention".
3. **Next step.** The first step that is not done, with a button that opens the right page. A bar at the top of that page brings you back to Getting started.
4. **Parts and steps.** Every step with its state, how to do it, and Check again.
5. **Skip.** An optional step you do not need can be skipped. Use Undo skip to bring it back.

After the first sign-in a banner on Overview leads you to this page. "Skip setup for now" hides the banner for you only; the page stays in the menu.

## When something does not work: check in this order

Stop at the first stage that is not OK: fixing it often fixes everything below it.

One PC is broken? Open the computer and click **Diagnose this PC** first. It checks the PC and lists what is wrong, worst first, with a next step. To test the whole system, run **Settings, Health check**.

![Flowchart of the six debugging stages](../backend/public/images/docs/debug-path.svg)

1. **The server and its background services.** On the server run `sudo dmsctl status` and `sudo dmsctl logs` (add a service name to read one log, for example `sudo dmsctl logs agent-backend`; `sudo dmsctl doctor` runs a wider check). The scheduler and the queue worker write a heartbeat; if one stops, a "Required services are not running" notice appears at the top of the dashboard. Restart with `sudo dmsctl restart`.
2. **HTTPS, the certificate and the address PCs use.** In Settings, Certificates and trust, compare the addresses of the server certificate with the address in the install command. The agent refuses a certificate made for another address. The PC must reach the server on TCP 443 with a name it can resolve.
3. **The agent on the PC.** Devices shows the Last Check-in of the PC. On the PC, Windows Event Viewer, Windows Logs, Application holds the messages of the DMS agent service. A refused enrollment token is written to `C:\ProgramData\DMS\Diagnostics\last-enrollment-error.txt`. On the server, Agent delivery has **Run Connectivity Test**.
4. **The job.** Jobs, then the job: each PC has its own run with its state, output and last error. A job shown as canceled or expired explains itself in that last error.
5. **The module's own page.** The **Set up printing** checklist on Printing, **Imaging readiness**, **Protection readiness**, and the **Test** button on each connection under Settings, Integrations.
6. **The audit log.** Audit logs show who changed what and when. It cannot be edited.

More: [Operations runbook](runbooks/operations.md), [Function guide](FUNCTIONS_GUIDE.md).
