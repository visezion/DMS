# Classroom and lab management (v1)

Status: v1 built natively (research/05-build-vs-integrate.md: build the classroom basics, do not bolt on a paid or GPL product). This is "context-aware policy" (strategic assessment, innovation 3): the timetable decides which policy a lab has right now.

## What works end to end in v1

| Area | What it does | Where |
| --- | --- | --- |
| Rooms | Room (name, building, site, seats) with PCs and seat labels; a room can be filled from an existing device group (for example the lab's Protection group). A PC is in one room. | Classrooms > Rooms and PCs |
| Timetable | A class = title, course code, room, lab profile, lecturer (directory person), student group (directory group), start, length, once / daily / weekly until a date. Overlapping classes in one room are refused. Occurrences become "runs". | Classrooms > Timetable |
| Lab profiles | Website allow or deny list, programs to close (or "close visible programs not on the list"), USB storage block, messaging apps closed, exam mode, end-of-class cleanup (sign out / restart / nothing). | Classrooms > Lab profiles |
| Context-aware policy | `dms:classroom:tick` (every minute): creates runs 36 h ahead, starts due runs (queues `classroom_apply_profile` to each PC), ends finished runs (queues `classroom_revert_profile` + `classroom_unlock`, then the cleanup via the existing `power_action`), asks the PCs of running classes who is signed in. | `ClassroomScheduler` |
| Teacher console | Live room (online, signed-in user, locked, profile state), lock screens with a message, unlock, message (WTSSendMessage via `notify_users`), sign out, restart, shut down, end class. Works on a tablet (large touch targets, polling every 10 s, no websockets). | `/admin/classrooms/rooms/{room}` |
| Scope | `classroom.manage` controls any room any time. `classroom.teach` controls a room only while a class is running in it whose lecturer is a directory person linked (`console_user_id`) to that console account. `classroom.view` is read only. Students: no account, no route. | `ClassroomControl` |
| Usage | Busiest PCs in use per room and hour of day; users and PCs per class. Built from the agents' sign-in reports taken while classes run. | Classrooms > Usage |
| Guardrails | AI may suggest, never lock, message, sign out, end a class or start exam mode (see "AI" below). | `ClassroomRules`, `ProtectionJobGuard` |

Permissions (migration `2026_12_05_100100_add_classroom_permissions`, granted to super-admin): `classroom.view`, `classroom.teach`, `classroom.manage`. Nothing is granted to other roles automatically.

## Agent (no PowerShell anywhere)

`agent/src/Dms.Agent.Core/Classroom/`, registered in `JobProcessor` (3 lines). All in C# and Win32: App Control enforce puts PowerShell in Constrained Language Mode (APP_CONTROL_LOCKDOWN.md), so nothing here calls it.

Job types (all arrive as signed commands like every other job; device id, expiry and replay checks apply):

- `classroom_apply_profile` `{ run_id, ends_at, profile }`: validates every list (domains and program names are strictly checked: they end up in the hosts file and in policy), snapshots what it is about to change, writes policy, starts the kill-list. State is saved to `<agent state>\classroom\active.json` first so a crash half way still reverts cleanly.
- `classroom_revert_profile` `{ run_id? }`: restores every snapshotted value (an earlier policy, from another DMS rule or a GPO, comes back), removes the hosts section. A late revert of an older run does not undo a newer class.
- `classroom_lock` `{ run_id, title, message, minutes }` / `classroom_unlock`.
- `classroom_report`: signed-in users, lock state, profile state, kill count. No screen content, no keystrokes, no window titles.

Automatic revert: the profile carries `ends_at`. A 3 s timer in the service ends it at that time even when the server is unreachable, and the agent resumes or reverts it after a restart. The server also sends an explicit revert.

### Web filtering (no paid service)

Chosen approach: browser policy plus a hosts-file deny list, both reverted at the end. Windows Filtering Platform and a local DNS proxy were rejected for v1: more code, more risk of breaking a PC, and the browsers are what students use.

- Edge: `HKLM\SOFTWARE\Policies\Microsoft\Edge`; Chrome: `HKLM\SOFTWARE\Policies\Google\Chrome`.
- Deny list: `URLBlocklist` (values `1..n`). Allow list: `URLBlocklist = ["*"]` plus `URLAllowlist = [domains]`. A domain such as `example.com` also matches its subdomains.
- `DnsOverHttpsMode = "off"` while a web list is active, otherwise the browser resolves names around the hosts file.
- Edge policy reference: https://learn.microsoft.com/deployedge/microsoft-edge-policies (URLBlocklist, URLAllowlist, DnsOverHttpsMode, InPrivateModeAvailability, DeveloperToolsAvailability, PrintingEnabled, DefaultClipboardSetting). Chrome: https://chromeenterprise.google/policies/ (same names; `IncognitoModeAvailability`).
- Hosts file: `0.0.0.0 domain` and `0.0.0.0 www.domain` between `# DMS-CLASSROOM-BEGIN` and `# DMS-CLASSROOM-END` markers; deny mode only.

Limits, stated plainly: only Edge and Chrome obey the browser policy (block other browsers with the program list or Application control). The hosts file is bypassed by a site opened by IP address, by DNS-over-HTTPS or a proxy inside another program, and by a local administrator. HTTPS content is not inspected. This is classroom control, not a content-security product.

### Exam mode (a profile flag)

Exam mode forces on: USB storage blocked (`Software\Policies\Microsoft\Windows\RemovableStorageDevices\Deny_All` = 1, the "All Removable Storage classes: Deny all access" policy), messaging apps closed (WhatsApp, Telegram, Discord, Slack, Signal, Skype, Teams, Zoom, WeChat, Viber, Element, Messenger), browser developer tools off, InPrivate and Incognito off, browser printing off, browser `DefaultClipboardSetting = 2` (sites cannot read the clipboard), Windows clipboard history and cross-device clipboard off (`Software\Policies\Microsoft\Windows\System\AllowClipboardHistory`, `AllowCrossDeviceClipboard`). Combine it with a website allow list for the exam site and "close visible programs not on the list" for a program allow-list. Everything reverts at the end of the class.

Honest boundary: the program list is a kill-list checked every N seconds (default 5): a deterrent, not security. Clipboard policy does not stop copy and paste inside a PC. Printing is switched off in the browsers only. A local administrator can stop the agent, rename a program or change policy, so students must not be administrators. For a robust program allow-list use Application control (Lockdown) with a supplemental policy for the exam.

### Screen lock

Design (implemented):

1. The service (SYSTEM) finds the displayable sessions with `WTSEnumerateSessions`.
2. For each, `Dms.Agent.SessionHelper.exe` is started with `WTSQueryUserToken` + `DuplicateTokenEx` + `CreateProcessAsUser` on `winsta0\default`, so it appears on the student's desktop. It shows a topmost, borderless window on every monitor and ignores Alt+F4.
3. The lock text is in `C:\ProgramData\DMS\ClassroomLock\lock.json`, written by the service only after validation, with an ACL of SYSTEM and Administrators full control and Users read only. The helper polls it twice a second and exits when it is removed or past `expires_at`. A lock never outlives its class and is capped at 120 minutes (8 hours absolute).
4. The service watchdog (every 3 s) restarts the helper if it is closed and starts it in sessions that sign in during the lock.
5. If the helper is not installed or fails its hash check, the lock falls back to `WTSDisconnectSession` (the PC returns to the sign-in screen, which is a real lock) and the result says `method: disconnect`.

Security of the helper: it lives under `Program Files\DMS Agent\SessionHelper` (administrators only can write); the service starts only that path (never one from a job) and, when a `Dms.Agent.SessionHelper.exe.sha256` file sits next to it, refuses a helper that does not match; the helper refuses any lock file outside `ProgramData\DMS\ClassroomLock`; it has no network, capture or input code; add it to the App Control policy with the same path rule as the agent (the DMS base policy allows `Program Files\DMS Agent`). Limits: the helper runs as the student, so a student who opens Task Manager can end it (the watchdog restarts it within about 3 s; a standard user cannot stop the service); Ctrl+Alt+Del cannot be blocked. A hardening option for later is to start the helper with the service's own token moved into the user session so the student cannot end it.

The helper is framework-dependent in the solution build; the release script must publish it (self-contained) into `SessionHelper\` next to the agent and write the `.sha256` file. The agent installer does not do this yet (see deferred).

### Sign-in and usage data

`classroom_report` returns the interactive users. The server stores the first and last time a user was seen on a PC during a class (`classroom_attendance`) and the latest state per PC. The agent has no logon-time field; sign-in time is the first report that sees the user, so it is accurate to the report interval (3 minutes while a class runs). Outside classes nothing is polled, so occupancy covers class time only. Attendance rows name users and are deleted after `classroom.attendance_retention_days` (180).

## Controls and offline PCs

The room console says what it did: after Lock, Unlock, Message, Sign out, Restart or Shut down it reports how many PCs got the command, and a second
note says how many of them are offline. An offline PC does not act at once: the command waits and applies only if the PC comes back online before
it expires (10 to 30 minutes). With no PC ticked a button acts on every PC of the room, and its confirmation says so ("all PCs of this room").
Deleting a room or profile and cancelling a class series ask for confirmation; a failed save of the room or profile form keeps what was typed.

## Privacy and monitoring

Principles: a classroom tool must not become a surveillance tool.

- No student ever has access, an account, a route or a view. Teacher access is limited to the room and the time of their own class.
- No screen capture, thumbnails, keystroke logging, clipboard reading, browsing history or window titles are collected. The report contains only the user name, session state, lock state, profile state and a count of programs closed.
- Every control action (lock, unlock, message, sign out, restart, end class, profile start and end) is written to the audit log with the person and the room.
- Students see what is happening: the lock screen says why, the profile message appears, pop-ups come from the teacher. Policies are applied openly and reverted at the end.
- Sign-in records are deleted after 180 days by default.
- AI suggestions never act. `ClassroomSuggestions` produces read-only text (for example "2 PCs in Lab 3 are offline and class starts in 20 minutes").

### Deferred: screen thumbnails and monitoring (design only, not implemented)

Not built, deliberately. If an institution wants it, the design must include:

- A legal and policy basis, a written notice to students and parents/guardians where required, and a per-room, per-class opt-in by the lecturer (never always on). The default is off everywhere. Exam rooms may need it, which is the usual justification; say so in the notice.
- Capture in the user session by the SessionHelper (the service cannot see the user desktop), on request only, low resolution thumbnails, kept in memory, never written to disk or the server unless an incident is flagged.
- A visible indicator on the student's screen while a teacher is viewing ("Your screen can be viewed by your teacher").
- A viewing log (who, which PC, when) shown to the institution's privacy officer, a retention of zero for thumbnails, no capture outside a running class, none of the private-looking windows (password managers, banking) where detectable.
- A separate permission (`classroom.monitor`), a setting that must be switched on by an administrator and the DMS audit trail, and an exclusion for devices that are not school-owned.
- Veyon (GPL-2) is an acceptable separate option for institutions that already use it; DMS does not embed or link it.

## AI guardrails

AI may suggest, never act: `ClassroomRules::assertNotAi` refuses any origin except a person or the timetable the person set up; classroom job types are refused by `ProtectionJobGuard` for remediation and autonomous response, by the generic job endpoint (`classroom_job_type_reserved`, 403), and have no automatic retry (a lock must not reappear after the class). No classroom action is in the AI action catalogs.

## Deferred (v1 does not do these)

- Screen thumbnails and remote viewing (design above); remote control belongs to the Remote support module.
- Open a URL or an application on all PCs. A job that launches a program in the user session is easy with the helper but needs an allow-list design first.
- Profile-driven protection mode switching (thaw or freeze for a class). The cleanup restart returns a protected PC to its clean state; a profile does not change the protection mode.
- Installer integration for the SessionHelper (publish step, hash file, App Control path rule); today it is a manual copy.
- Wake-on-LAN of a room before class from the timetable; top applications in the usage report; per-student allocation of a PC (the lecturer's group is stored for the timetable and not yet used to restrict who may sign in); exam question distribution; Firefox policy.
- Real logon timestamps from the agent (currently first-seen).

## Lab test plan (on a test PC or VM, never a production PC)

Prerequisites: a Windows 11 VM with the DMS agent, a standard (non-admin) student account, Edge, a second VM optional. Publish the helper and copy it to `C:\Program Files\DMS Agent\SessionHelper\`.

1. Rooms: create a room, add the VM. Create a lab profile "Exam": web allow `example.org`, program mode block `notepad`, USB block, exam mode, cleanup restart. Create a class starting in 3 minutes for 10 minutes with a lecturer linked to a console account with `classroom.teach`.
2. Start: within a minute of the start time, `classroom_apply_profile` succeeds. Check as the student: `example.com` is blocked in Edge, `example.org` opens, `edge://policy` lists URLBlocklist and URLAllowlist, a USB stick cannot be read, DevTools (F12) and InPrivate are unavailable, opening notepad closes it within about 5 seconds.
3. Console: sign in as the lecturer on a tablet. Open the room: the VM shows the student signed in within about 3 minutes. Lock with a message: the full-screen lock appears; close it with Task Manager as the student and confirm it returns in about 3 s; unlock removes it. Send a message: a pop-up appears. As a different lecturer (or one with only `classroom.view`) confirm the room cannot be controlled.
4. End: press End class. Profile is reverted (policy keys and hosts section gone, USB works, notepad opens), the student is signed out and the VM restarts (on a frozen VM it returns to the clean state).
5. Automatic revert: apply a profile, stop the network on the VM, wait past the end time; the profile is taken off by the agent alone. Restart the agent service mid-class: the profile is resumed.
6. Failure: rename the helper; lock falls back to the sign-in screen and says so. Add `http://x` as a domain: the profile form refuses it.
7. Usage: after the class, Classrooms > Usage shows the sign-in and the busy hour.
8. Admin bypass (expected): as a local admin, `edge://policy` can be circumvented by another browser; this is the documented limit.

## Files

- Backend: `backend/routes/classroom.php`, `app/Http/Controllers/Web/Classroom/ClassroomController.php`, `app/Services/Classroom/*`, `app/Models/Classroom/*`, `app/Console/Commands/ClassroomTick.php`, `config/classroom.php`, migrations `2026_12_05_100000_create_classroom_tables` and `2026_12_05_100100_add_classroom_permissions`, views `resources/views/admin/classroom/*`, `resources/views/components/classroom/page.blade.php`, tests `tests/Feature/Classroom/ClassroomTest.php`.
- Shared files touched (small additions only): `routes/web.php` and `routes/console.php` (one line each), `components/admin-layout.blade.php` (the "Classrooms" nav link, desktop and mobile menus), `DeviceCheckinController` (retry rule and result ingestion), `JobAdminController` and `ProtectionJobGuard` (reserved job types), `admin/docs.blade.php` (update log).
- Agent: `agent/src/Dms.Agent.Core/Classroom/*`, `agent/src/Dms.Agent.SessionHelper/*`, `JobProcessor.cs` (registration), tests `agent/src/Dms.Agent.Tests/Classroom/ClassroomTests.cs`.
