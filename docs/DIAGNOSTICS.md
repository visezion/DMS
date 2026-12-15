# Diagnose this PC

The device page has a panel "Why is this PC not working?" with the button **Diagnose this PC**. DMS looks at what the server knows about the PC and asks the PC to check itself, then lists what is wrong in plain words, most serious first, each with the next step to take. When nothing is wrong it says so.

## What it does

- Queues the read-only agent job `collect_diagnostics` (agent 1.14.0 or newer). The PC reports Windows and agent facts, disks, important services, the connection to the server, grouped error events of the last 24 hours and the warning/error lines of the agent. Secrets are removed on the PC and again on the server. Nothing on the PC is changed.
- An agent older than 1.14.0, or a PC that is offline, still gets a diagnosis at once from the server's own data, with a note why the PC part is missing.
- The page waits and refreshes by itself. After 3 minutes without an answer the server findings are shown and the diagnosis is marked timed out; a late answer still completes it.
- The last 10 diagnoses of a PC are kept.

## Findings

Server side: PC offline (15 minutes / 1 day), agent older than the active release, failed jobs in the last 7 days (most frequent reasons), low disk space, restart pending (Windows updates, application control, protection), protection errors, application control blocking DMS programs, printer sync failures.

PC side: signature checking switched off, results waiting to be delivered, system drive below 10 percent or 5 GB free, restart pending, DNS or TCP to the server failing, stopped services (Print Spooler when printing is used, a disabled Windows Update service, DMS services, time, DNS, workstation, WMI), and event groups with a known meaning: SideBySide (a Visual C++ runtime is missing, the matching redistributable year is named), Disk/Ntfs (disk problem), Service Control Manager 7031/7034 (service crash), Application Error 1000 (program crash, the program is named), Kernel-Power 41. Lines of the Windows Application log from DMS or .NET programs are shown as hints.

Below the findings the raw sections (services, disks, events, agent log) are folded.

## Permissions

Viewing needs `devices.read`. Asking for a diagnosis needs `devices.diagnose` (given to the super-admin role). Every request is written to the audit log (`device.diagnose.requested`).

## Limits

The report is validated on the server: unknown keys are dropped, lists are shortened (40 events, 60 services, 50 log lines), text is cut to 300 characters, numbers are clamped. A report that is not `dms.diagnostics.v1` marks the diagnosis failed.
