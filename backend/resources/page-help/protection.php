<?php

return [
    'admin.protection.overview' => [
        'purpose' => 'A one-screen answer to "is the lab protected?". It counts the enrolled PCs by what each one last reported and lists the ones that need action.',
        'actions' => [
            'Click one of the four count boxes (Protected, In maintenance, Needs attention, Offline) to open the Computers list filtered to that state.',
            'The "What do you want to do?" buttons (Restart PCs, Start maintenance, Refreeze, Install protection on a PC, Recovery code) only appear if your role allows them. The first three open the Computers list with that action preselected; you still tick PCs and review before anything is sent.',
            'In "Needs attention", each PC row has a one-click button that depends on its state: Restart now or Restart (restart pending), Refreeze (unprotected), Refresh status (error). It goes to a review page first.',
            '"Open" or "Open and fix" on a row opens that PC\'s detail page. "See all" shows the full attention list on the Computers page.',
            'The "Review approvals" link appears when requests are waiting for approval.',
            '"More details" expands technical sections: fleet counts, status ring, engine versions, protection types, upcoming maintenance windows, active releases, recent commands and recent events.',
        ],
        'sees' => [
            'In Modern view: you see a glass strip of the key numbers, then rooms as gauge tiles, events as a timeline with a 14-day chart, and readiness as a checklist.',
            'Protected: the engine confirmed protection is active now, so changes are erased at restart. In maintenance: changes are kept until refreeze.',
            'Needs attention covers PCs that are unprotected, pending restart, in error or unsupported. Offline PCs are counted separately because their protection cannot be confirmed.',
            'A PC that has not checked in recently is always shown as Offline, never as Protected. A PC that never reported is Unknown.',
            'An amber box shows how many requests are waiting for approval. Nothing happens on the PC until an admin confirms with their password.',
            'In the details: the status ring and legend per status, installed engine versions with counts, "Differ from active" (PCs not on the active release), overlay warnings, and events per day for 14 days split into info, warning and critical.',
            'Recent commands show the action, the PC, its status badge and a link to the batch it belongs to.',
        ],
        'know' => [
            'DMS Native Protection is experimental. The page itself says to test on a spare lab PC with a full disk backup first.',
            'Counts reflect each PC\'s last report, not a live check. Use "Refresh status" on a PC to ask for a new report.',
            'Action buttons are hidden for roles without the needed protection permission (operate, manage or recovery).',
        ],
        'related' => [
            ['Computers', 'admin.protection.devices'],
            ['Rooms and groups', 'admin.protection.groups'],
            ['Recovery codes and approvals', 'admin.protection.recovery'],
            ['Scheduled maintenance', 'admin.protection.schedules'],
            ['History', 'admin.protection.events'],
        ],
    ],

    'admin.protection.devices' => [
        'purpose' => 'The list of every enrolled PC with its protection status. From here you pick PCs and start an action on them.',
        'actions' => [
            'Status tabs (All, Needs attention, and one per status) filter the list; the number on each tab is the count.',
            'Filter by search text (hostname, serial number, OS or device id), group and protection type, then "Apply filters". "More filters" adds engine version, overlay state, requested mode, engine installed, restart needed, recovery key stored and can be protected. "Clear" resets them.',
            'Tick PCs (or the select-all box for the page), choose an action under "What should the selected PCs do?", and press Continue. This opens a review page; nothing is sent yet.',
            '"Apply to every device matching the current filters" extends the action to all matching PCs, not only the ticked rows.',
            'Column headers Device, Status, Protection type and engine, Overlay, Last seen and Last report sort the list. "Show technical columns" reveals the mode, protection type, overlay and last report columns.',
            'Click a PC name to open its detail page.',
        ],
        'sees' => [
            'In Modern view: computers as glass tiles with a status bar and filters, a floating action bar for the ticked PCs, and one PC as a machine bay with its state, actions and technical sections.',
            'Status badge per PC: Protected, Unprotected, Maintenance, Pending restart, Offline, Unsupported, Error, Unknown. A maintenance phase is shown under Maintenance.',
            'Requested mode shows what the PC is set to do; "restart needed to apply" means the change waits for a restart.',
            'Protection type and engine: the active provider, a stability badge when it is not production, driver details for the native driver, warning badges, and the engine version or "not installed".',
            'Overlay: a bar of space used for changes, with a badge when it is warning, critical or exhausted.',
            'Last seen is the last check-in; Last report is the last protection report received.',
        ],
        'know' => [
            'The action list only contains actions your role may run. Options this engine build refuses are shown grayed out.',
            'Before anything is sent you see how many PCs are affected and must confirm; dangerous actions also ask for a reason and your own password.',
            'When you arrive from an Overview task button, a hint at the top explains the next step. "Install" tells you to open the PC first.',
        ],
        'related' => [
            ['Overview', 'admin.protection.overview'],
            ['Rooms and groups', 'admin.protection.groups'],
            ['Protected drives', 'admin.protection.volumes'],
            ['Engine updates', 'admin.protection.releases'],
        ],
    ],

    'admin.protection.devices.show' => [
        'purpose' => 'Everything about one PC: its protection state in plain words, the actions you can take on it, and technical details and history.',
        'actions' => [
            'The status card shows a main button chosen for the state: Start maintenance (protected), Refreeze (maintenance or unprotected), Restart the PC (pending restart), otherwise Refresh status. Secondary buttons include Restart, Cancel maintenance, Discard changes, Collect diagnostics and Wake up (offline). Each goes to a review page.',
            'The override restart button appears when a change is waiting for a restart; it forces the restart.',
            '"More actions for this PC" holds every other action, including ones that turn protection off, uninstall software or ask for your password.',
            '"Install DMS Native Protection on this PC" (or Manage, once installed) first checks the PC, then offers the install. Shown only if your role allows it.',
            'While an install runs, the Native Protection section shows a progress bar with the percent, the phase in plain words, when the PC last reported and how long it has been running.',
            '"Give a recovery code to someone at this PC": enter the 9-digit number from the PC screen, a purpose and a reason, and you get a 10-digit code. Needs the recovery permission.',
            'Command history lists every command sent to this PC, with Cancel for commands not yet finished. Group badges link to the group page.',
        ],
        'sees' => [
            'In Modern view: computers as glass tiles with a status bar and filters, a floating action bar for the ticked PCs, and one PC as a machine bay with its state, actions and technical sections.',
            'A headline and next step for the current status, with "Why does it say this?" explaining how the status was decided.',
            'A yellow note when a change waits for a restart, and a red list "What the PC reported as wrong" with error codes and hints.',
            'Technical details (collapsed): status details, engine and provider availability, Windows compatibility, drives and overlay (Now and Next restart per volume), exclusions and applied policy, recovery key stored or not, kernel driver, maintenance sessions, recent events.',
            'Command history columns: Created, Command, Status, Requested by, with the reason and any error hint.',
            'If the PC is offline, the values shown are its last report and are not confirmed now.',
            'A red warning "The protection engine is not running" when a PC says it is protected but its engine has been down, or the clean disk for the next restart not ready, for more than 10 minutes. Such a PC counts under Needs attention.',
            'A PC with the engine but without Windows UWF shows "Ready for DMS Native Protection": it is not protected yet; check it, then install.',
            'A PC whose Windows edition has Microsoft UWF (Enterprise, Education, IoT) and that nothing protects yet shows "Protect this PC with Microsoft UWF": assign the policy "Microsoft UWF: Freeze C:" to it or its group. UWF needs almost no extra disk space. While no protection type is active, the page offers Refresh status and diagnostics instead of Refreeze.',
            'A PC that Microsoft UWF already protects cannot get DMS Native Protection on top: the install is refused until UWF is turned off.',
            'The actions list has a Microsoft UWF group: "UWF: set up and freeze C:", UWF freeze (now or at the next restart) and UWF unfreeze (now or at the next restart). PCs that UWF cannot serve (Pro editions, PCs on DMS Native Protection, PCs without UWF set up) are listed as skipped on the review page before anything is sent. The group only appears for PCs whose Windows edition has UWF: on the Computers list once such a PC is ticked, and on the page of such a PC.',
        ],
        'know' => [
            'Protected means the engine confirmed it in the current session. Offline or never-reported PCs are never shown as Protected.',
            'If the PC reaches DMS through a VPN, the install section warns you: after each protected restart it stays offline until someone signs in and connects the VPN.',
            'Convert needs free disk space of about 1.7 times the space Windows uses now, because the original Windows is kept: Windows is stored twice. Install from image has not been tested on real hardware yet.',
            'No progress for more than 15 minutes during an install is shown as a note; check that the PC is on and online.',
            'Refreeze and Restart restart the PC. Changes made during maintenance are kept as the new clean state when it refreezes.',
            'A recovery code is shown once and cannot be shown again. Each request is audited with the reason.',
            'If no recovery key is stored, no code can be produced until the engine delivers its key with its first report.',
            'DMS Native Protection and the kernel driver are experimental or lab-only; the page labels them.',
        ],
        'related' => [
            ['All computers', 'admin.protection.devices'],
            ['History', 'admin.protection.events'],
            ['Scheduled maintenance', 'admin.protection.schedules'],
            ['Recovery codes and approvals', 'admin.protection.recovery'],
        ],
    ],

    'admin.protection.groups' => [
        'purpose' => 'Protection status per room or group, so you can see which rooms are in good shape and act on a whole room at once.',
        'actions' => [
            'Search groups by name; "Clear" removes the search.',
            '"Members and actions" opens the group page to act on its PCs.',
            '"Open as device list" opens the Computers list filtered to that group.',
            '"Manage groups" (for PCs in no group, if you may view groups) opens the general Groups page, where groups are created and filled.',
        ],
        'sees' => [
            'In Modern view: you see a glass strip of the key numbers, then rooms as gauge tiles, events as a timeline with a 14-day chart, and readiness as a checklist.',
            'One card per group with its name, description and the number of PCs.',
            'The share of PCs confirmed protected in that group.',
            'A colored bar and legend counting the group\'s PCs per status (Protected, Unprotected, Maintenance, Pending restart, Offline, Unsupported, Error, Unknown).',
            'A card for PCs that belong to no group appears when there are such PCs.',
        ],
        'know' => [
            'Groups are managed on the general Groups page, not here. This page only reports and acts.',
            'A PC can be in several groups, so the same PC can count in more than one card.',
        ],
        'related' => [
            ['Computers', 'admin.protection.devices'],
            ['Overview', 'admin.protection.overview'],
            ['Scheduled maintenance', 'admin.protection.schedules'],
        ],
    ],

    'admin.protection.groups.show' => [
        'purpose' => 'The members of one group with their protection status, and actions for selected members or for the whole group.',
        'actions' => [
            'Status tabs filter the members; "Search members" matches hostname, serial number or OS.',
            'Tick members, choose an action, and press Continue to open a review page. Nothing is sent before you confirm.',
            '"Apply to every member of this group" extends the action to all members (or all matching the filters), not only ticked rows.',
            '"All groups" goes back to the list; "Group page" (if allowed) opens the general group page where membership is edited.',
            'Click a member name to open that PC.',
        ],
        'sees' => [
            'The same member table as the Computers page: status, requested mode, protection type and engine, overlay, last seen, last report.',
            'Tab counts per status for this group.',
            'An empty-state message tells you to add devices on the Groups page when the group has none.',
        ],
        'know' => [
            'The action list only offers what your role may run, and you see the exact PC count before confirming.',
            'Membership cannot be changed here.',
        ],
        'related' => [
            ['Rooms and groups', 'admin.protection.groups'],
            ['Computers', 'admin.protection.devices'],
            ['Scheduled maintenance', 'admin.protection.schedules'],
        ],
    ],

    'admin.protection.actions.review' => [
        'purpose' => 'The check step before any protection action is sent. It shows which PCs are affected and what will happen. Nothing has been sent yet.',
        'actions' => [
            'Fill in any fields the action needs (for example restart timing, tasks, package or release choice).',
            'Type a reason. It is required for some actions and optional for others; it is kept with the command and in the audit log.',
            '"Delivery options": set how many minutes the command lasts before it expires (1-10080), and a delay in seconds between PCs (0-3600) so a whole lab does not restart at once.',
            'The confirm button, labelled with the action and the PC count, creates the commands.',
            '"Cancel, send nothing" returns you to the page you came from.',
        ],
        'sees' => [
            'In Modern view: computers as glass tiles with a status bar and filters, a floating action bar for the ticked PCs, and one PC as a machine bay with its state, actions and technical sections.',
            '"Affected devices": the number of PCs, a description of how they were chosen, and a sample of their names.',
            'A summary of what the action does, with a warning box for risky actions.',
            'For dangerous actions, a notice and a password field: you confirm with your own password and the action is sent at once.',
            'Notes on which PCs are skipped, such as PCs without the engine installed, PCs already on the chosen version, or PCs that are already awake for Wake-on-LAN.',
            'A yellow box that names each PC the action would skip and why, before you confirm. The confirm button counts only the other PCs. When every selected PC would be skipped, the page asks for no password and only offers "Back to the computers", because nothing would be sent.',
        ],
        'know' => [
            'The review link is for one request. If it has expired, start the action again.',
            'Uninstall asks for your own password. When it is correct the jobs are created at once; a wrong password changes nothing. The confirmation is recorded in the audit log.',
            'A newer mode or configuration command for the same PC replaces an older one that was not delivered yet.',
        ],
        'related' => [
            ['Computers', 'admin.protection.devices'],
            ['Recovery codes and approvals', 'admin.protection.recovery'],
            ['Protection settings', 'admin.protection.settings'],
        ],
    ],

    'admin.protection.batches.show' => [
        'purpose' => 'Shows everything one request created and what happened to each PC\'s command.',
        'actions' => [
            'Approve (with your own password and an optional note) or Reject when the batch is waiting for a decision and you have the required permission.',
            'Cancel a command that is waiting, queued or sent, if your role allows it. A command the PC already received may still run.',
            'Restart buttons may appear next to a command result that says a restart is still needed.',
            'Click a PC name to open it. "Protected Devices" at the top returns to the list.',
        ],
        'sees' => [
            'In Modern view: computers as glass tiles with a status bar and filters, a floating action bar for the ticked PCs, and one PC as a machine bay with its state, actions and technical sections.',
            'A summary: action, who requested it, when, how many PCs, and the reason.',
            'Status badges with counts: waiting for approval, queued, sent, acknowledged, running, succeeded, failed, expired, canceled, rejected.',
            'The approval box (if any) with its risk level, reason, expiry and decision note.',
            'The commands table: PC, status, details (parameters, error code with a hint, message), created time.',
        ],
        'know' => [
            'While a request waits for a decision no job exists. It expires after 24 hours.',
            'Deciding an approval needs the permission named on the page; without it you only see the state.',
            'Commands have an expiry. A PC that does not pick one up in time never runs it.',
        ],
        'related' => [
            ['Computers', 'admin.protection.devices'],
            ['Recovery codes and approvals', 'admin.protection.recovery'],
            ['History', 'admin.protection.events'],
        ],
    ],

    'admin.protection.events' => [
        'purpose' => 'A log of what happened on the lab PCs, newest first: restarts, maintenance, warnings and problems.',
        'actions' => [
            'Filter by search text, event type, severity, source (engine or server), group, From and To dates and order, then "Apply filters". "Clear" resets them.',
            'Click a PC name to open it. When opened from a PC, "Show all devices" removes the single-PC filter.',
            'Open "details" on an event to see its technical data.',
        ],
        'sees' => [
            'In Modern view: you see a glass strip of the key numbers, then rooms as gauge tiles, events as a timeline with a 14-day chart, and readiness as a checklist.',
            'A 14-day chart of events per day split into info, warning and critical.',
            'The table: Occurred, Severity, Event (type and message), Device, Source and Received.',
            'Occurred is when it happened on the PC; Received is when the server got it.',
            'Source is either the engine on the PC or the server (for example a status change the server noticed).',
        ],
        'know' => [
            'Old events are deleted after the retention period set in Protection settings. Commands and the audit log are kept.',
            'Times use the application time zone.',
        ],
        'related' => [
            ['Reports', 'admin.protection.reports'],
            ['Computers', 'admin.protection.devices'],
            ['Protection settings', 'admin.protection.settings'],
        ],
    ],

    'admin.protection.recovery' => [
        'purpose' => 'Gives a recovery code to someone locked out at a PC, handles requests waiting for approval, and lists issued codes.',
        'actions' => [
            'The recovery code form: enter the PC (hostname or id), the 9-digit challenge shown on its screen, the purpose and a reason. You get a 10-digit response.',
            'Approve (with your own password and an optional note) or Reject requests waiting in "Approvals waiting for a decision", if you have the required permission.',
            '"Uninstall the protection engine": choose a group, matching PCs or all PCs, then "Review uninstall request". You confirm it with your own password.',
            'Filter the audit table by purpose and status.',
        ],
        'sees' => [
            'In Modern view: computers as glass tiles with a status bar and filters, a floating action bar for the ticked PCs, and one PC as a machine bay with its state, actions and technical sections.',
            'Coverage boxes: PCs with a recovery key, engines installed, installed without a key, approvals waiting, codes issued in 24 hours.',
            'Each waiting approval: what it is for, risk level, reason, who asked, when it expires and which permission can decide it.',
            'The audit table: When, Device, Purpose, Challenge (last 3 digits only), Status (issued, pending approval, approved, rejected, expired), Requested by and Reason.',
        ],
        'know' => [
            'The response code is shown once, on the next page, and is not stored. Do not refresh that page.',
            'A PC with no stored recovery key cannot get a code until its engine delivers the key.',
            'Uninstall and emergency recovery need your own password and run at once. Requests left waiting (for example from the automated assistant) expire after 24 hours.',
            'Giving codes and viewing the audit table need the "Recover protection" permission; without it you only see coverage and waiting approvals.',
            'A PC refuses engine uninstall while a drive is protected: thaw it first.',
        ],
        'related' => [
            ['Computers', 'admin.protection.devices'],
            ['Protection settings', 'admin.protection.settings'],
            ['Overview', 'admin.protection.overview'],
        ],
    ],

    'admin.protection.policies' => [
        'purpose' => 'Lists the policies that carry protection rules, shows who they are assigned to, and lets you push a configuration to PCs or check one.',
        'actions' => [
            'Search policies by name.',
            'The links to the policy pages (and the catalog, for super administrators) go to the general policy pages, where policies are created, versioned and assigned.',
            'The push button on a version: choose a group, matching PCs or all PCs, then "Review push". Needs the manage permission.',
            'The configuration checker: pick a template or paste JSON and press Validate. Nothing is saved.',
        ],
        'sees' => [
            'The three-step guide: create, assign, optionally push now.',
            'A guide to the protection providers: Auto, Microsoft UWF, DMS Native Protection, DMS Recovery and DMS Kernel Protection.',
            'Per policy: name, slug, status. Per version: number, status, a "not enforced" badge, a one-line summary of the settings, how many PCs it is assigned to, and how many reported it applied.',
            'Validation result: valid with a normalized copy, or a list of errors with path and code.',
        ],
        'know' => [
            'A policy carries configuration only. It never forces a freeze or thaw on a PC whose engine is already running, so it cannot undo a thaw or a running maintenance.',
            'Exclusions that would let system changes survive are rejected.',
            'DMS Native Protection (vhdx) is experimental and not production-ready, and BitLocker is not available with it. DMS Kernel Protection is a research track with a test-signed driver, for lab VMs only. DMS Recovery cannot be selected yet.',
            'Pushing a configuration goes through the review page first.',
        ],
        'related' => [
            ['Engine updates', 'admin.protection.releases'],
            ['Protected drives', 'admin.protection.volumes'],
            ['Computers', 'admin.protection.devices'],
        ],
    ],

    'admin.protection.readiness' => [
        'purpose' => 'What still keeps DMS Native Protection experimental, measured from this installation\'s own records instead of a promise.',
        'actions' => ['Read each line: "Not yet" shows what is missing, with the numbers behind it.', 'Close the gaps on spare lab PCs with a full disk backup: convert more PCs, run freeze/thaw cycles, test uninstall and the recovery boot, move PCs to HTTPS.'],
        'sees' => [
            'In Modern view: you see a glass strip of the key numbers, then rooms as gauge tiles, events as a timeline with a 14-day chart, and readiness as a checklist.',
            'Ten criteria with Met or Not yet and the evidence for each, and how many are met.',
        ],
        'know' => ['DMS never removes the "experimental" label by itself; a person decides once every criterion holds.', 'Counts come from protection commands and the reported state of each PC, so they only include what DMS did.'],
        'related' => [['Engine updates', 'admin.protection.releases'], ['Protection settings', 'admin.protection.settings']],
    ],

    'admin.protection.releases' => [
        'purpose' => 'Keeps the protection engine ready for PCs. DMS builds the engine itself from the source it ships with, so normally there is nothing to do here except Install on PCs.',
        'actions' => [
            'Install on PCs: choose a group, matching PCs or all, then Review and install. The next page shows exactly which PCs get it and asks you to confirm.',
            'Build the engine now, Build again or Try again: DMS builds the engine on this server (one to three minutes) and makes it active. Needs the releases permission.',
            'Use the new engine: shown when an engine uploaded by hand is active and this server has built a newer one.',
            'Advanced: register an engine package by hand, for example one with the test-signed kernel driver. Then Activate, Retire or Delete it in the list.',
        ],
        'sees' => [
            'At the top, whether the engine is ready, being built or could not be built, and the technical details of the last build.',
            'A notice that the native kernel driver is test-signed and lab only. A server build never contains the driver.',
            'Every engine version: status (draft, active, retired), channel, file, size, SHA-256, how many PCs report it, and the bundled driver if there is one.',
        ],
        'know' => [
            'After every DMS upgrade the server builds the new engine version by itself within a few minutes and makes it active, unless an engine uploaded by hand is active.',
            'Building or activating installs nothing on a PC. Only Install on PCs does, after the review step.',
            'The server signs its build with its own code-signing certificate, and PCs check the SHA-256 of the package before they install it.',
            'Do not deploy the test-signed driver to PCs you cannot put in test-signing mode.',
        ],
        'related' => [
            ['Computers', 'admin.protection.devices'],
            ['Policies', 'admin.protection.policies'],
            ['Overview', 'admin.protection.overview'],
        ],
    ],

    'admin.protection.reports' => [
        'purpose' => 'Shows how maintenance and commands went over a date range, and which PCs need attention right now.',
        'actions' => [
            'Choose From and To dates and press "Show range", or use "Last 7 days", "Last 30 days" or "Last 90 days".',
            'The attention boxes link to the matching Computers or History filters.',
            '"Open the run history for this range" goes to the maintenance run history for the same dates.',
            'Click a PC name in the "Fullest overlays" table to open it.',
        ],
        'sees' => [
            'In Modern view: you see a glass strip of the key numbers, then rooms as gauge tiles, events as a timeline with a 14-day chart, and readiness as a checklist.',
            'Attention boxes: In error, Restart pending, Overlay critical or full, Silent for 24 h, Critical events in 24 h.',
            'Status distribution: how many PCs are in each status right now.',
            'Maintenance outcomes for the range: number of runs, success rate (completed out of finished runs) and a bar per status.',
            'Command outcomes: a table of actions by result, the success rate (succeeded out of succeeded plus failed) and the most common failures with hints.',
            'Provider and native driver fleet summaries, the fullest overlays, and events per day.',
        ],
        'know' => [
            'Status distribution, attention boxes and overlays describe the lab right now, not the chosen range.',
            'If the dates are not valid, the last 30 days are shown instead and a message says so.',
        ],
        'related' => [
            ['History', 'admin.protection.events'],
            ['Overview', 'admin.protection.overview'],
            ['Scheduled maintenance', 'admin.protection.schedules'],
            ['Computers', 'admin.protection.devices'],
        ],
    ],

    'admin.protection.schedules' => [
        'purpose' => 'Maintenance windows. Changes on a protected PC are erased at restart unless made in a window, which thaws the PC, runs the tasks and refreezes it.',
        'actions' => [
            'Four tabs: Schedules, Run history, Blackout periods, Run maintenance now.',
            'Schedules tab: filter by name, state (enabled or paused) and target. Per row, Pause or Enable, Edit, Delete. The create button at the top starts a new one. These need the "Manage protection" permission.',
            'Click a schedule name to see its details and run history.',
            'Run history tab: filter by status and dates to see every run per PC.',
            'Blackout periods tab: add, edit or delete periods in which no maintenance may run, for a target of all PCs, a group or one PC.',
            'Run maintenance now tab: choose PCs, then continue to pick tasks and review. Needs the manage permission.',
        ],
        'sees' => [
            'Schedule rows: name, window length and task count, target, recurrence, next run, last run with its result, and a "paused" badge.',
            'A red "overdue" badge on a next run that is more than 5 minutes late, meaning the scheduler may not be running.',
            'Run history columns: Window, Schedule, Device, Status and phase, What happened (outcome and log), Started, Finished.',
            'Blackout rows with name, dates, target, reason, and "active now" or "disabled" badges.',
        ],
        'know' => [
            'Schedules fire only while the Laravel scheduler runs (php artisan schedule:run every minute). A window the scheduler misses is recorded as missed and not run late.',
            'A blackout blocks a run when the window opens and again when the command is sent.',
            'This engine build cannot lock users out during maintenance, so schedules never request it.',
            'Deleting a schedule keeps its history; runs that have not started are skipped.',
        ],
        'related' => [
            ['Computers', 'admin.protection.devices'],
            ['Reports', 'admin.protection.reports'],
            ['Protection settings', 'admin.protection.settings'],
            ['Overview', 'admin.protection.overview'],
        ],
    ],

    'admin.protection.schedules.create' => [
        'purpose' => 'Creates a maintenance schedule: when a window opens, which PCs it covers and what tasks run in it.',
        'actions' => [
            'Basics: name, optional description, and an Enabled box (a paused schedule never opens a window).',
            'Which devices: all PCs, a group, or one PC given by hostname or id.',
            'When: repeats once, every N days, every N weeks on chosen days, or every N months on a day; start and end date, start time, time zone and window length (15-1440 minutes).',
            'How each PC is handled: restart delay (0-3600 s), PCs at once (1-500), "only start when nobody is signed in", and an optional message title and text.',
            'Tasks (at least one): install package versions, run an approved script, refresh software inventory, and "keep going when a task fails".',
            '"Preview the next 5 windows" shows upcoming start times without saving; the create button saves.',
        ],
        'sees' => [
            'In Modern view: the maintenance schedule form previews the window on a 24-hour track with a calendar and the first windows; the workflow pages draw the flow of the definition as cards you can move or remove.',
            'The start is a wall-clock time in the chosen zone, so it keeps its local time across daylight-saving changes. The length is in real minutes.',
            'In monthly schedules, months with fewer days run on their last day.',
            'After a preview, a list of the next windows with local start and end times.',
            'A refused form shows each problem in red under its field, in the same words as the field labels, and in a list at the top of the page.',
        ],
        'know' => [
            'Needs the manage permission.',
            'A script runs only if its SHA-256 is on the approved list (or auto-allow is on); otherwise the error shows the hash to approve.',
            'Without "keep going", the first failed task stops the rest; the PC is frozen again either way.',
            'The fleet-wide limit on maintenance at once in Protection settings also applies.',
            'Lock users out is not supported in this engine build and cannot be turned on.',
        ],
        'related' => [
            ['Scheduled maintenance', 'admin.protection.schedules'],
            ['Protection settings', 'admin.protection.settings'],
            ['Rooms and groups', 'admin.protection.groups'],
        ],
    ],

    'admin.protection.schedules.edit' => [
        'purpose' => 'Changes an existing maintenance schedule: its target, timing, handling of PCs and tasks.',
        'actions' => [
            'Edit the basics, target, recurrence, window length, restart delay, PCs at once, notification text and tasks, then "Save schedule".',
            '"Preview the next 5 windows" shows upcoming start times for the current form values without saving.',
            'Cancel returns to the schedule page without saving.',
            'Untick Enabled to pause the schedule.',
        ],
        'sees' => [
            'In Modern view: the maintenance schedule form previews the window on a 24-hour track with a calendar and the first windows; the workflow pages draw the flow of the definition as cards you can move or remove.',
            'The same fields as when creating a schedule, filled with the current values.',
            'The next windows list after you press Preview.',
            'Validation errors next to the fields.',
        ],
        'know' => [
            'Needs the manage permission.',
            'Times are wall-clock in the chosen time zone.',
            'If the schedule had "lock users" requested, saving switches it off because this engine build refuses it.',
            'A script task runs only if its SHA-256 is approved (or auto-allow is on).',
        ],
        'related' => [
            ['Scheduled maintenance', 'admin.protection.schedules'],
            ['Protection settings', 'admin.protection.settings'],
        ],
    ],

    'admin.protection.schedules.show' => [
        'purpose' => 'One maintenance schedule: its settings, tasks and the history of its runs on each PC.',
        'actions' => [
            'Pause or Enable the schedule (needs the "Manage protection" permission).',
            'Edit opens the schedule form. Delete removes the schedule after a confirmation; its run history is kept.',
            'Filter the run history by status; the status list shows counts.',
            'Click a PC in the history to open it. "All schedules" returns to the list.',
        ],
        'sees' => [
            'State (enabled or paused), target, recurrence and window length, next run, last run and its result.',
            'An "overdue" badge when the next run is more than 5 minutes late.',
            'Options: only when nobody is signed in or not, restart delay, PCs at once, and whether lock users was requested.',
            'The ordered list of tasks.',
            'Run history: window, PC, status and phase, outcome with an optional log, started and finished times.',
        ],
        'know' => [
            'Runs happen only while the Laravel scheduler is running. A missed window is recorded as missed.',
            'Lock users is refused by this engine build; saving the schedule switches it off.',
            'Blackout periods can block a run.',
        ],
        'related' => [
            ['Scheduled maintenance', 'admin.protection.schedules'],
            ['Computers', 'admin.protection.devices'],
            ['Reports', 'admin.protection.reports'],
        ],
    ],

    'admin.protection.settings' => [
        'purpose' => 'Fleet-wide limits and warning levels for workstation protection, and the local console password that PCs ask for.',
        'actions' => [
            'Set Offline after (minutes), Command expiry, Maintenance at once, Recovery codes per PC per hour, Keep events for (days) and the artifact base URL, then save.',
            'Set a console password (enter it twice), then save it.',
            '"Push the stored password to devices": choose PCs and "Review push".',
            '"Remove password" deletes the stored hash from the server.',
        ],
        'sees' => [
            'Whether a console password is stored, with its PBKDF2 iterations, when it was set and by whom.',
            'A help line under each setting saying what it controls.',
            'Operating notes: running migrations, the Laravel scheduler, the test-signed driver, system volume protection, the provider model and native device problems.',
        ],
        'know' => [
            'Changing settings, setting or pushing the password needs the "Manage protection" permission. Without it the values are read-only.',
            'The server stores only a salted hash of the password and sends only the hash to PCs. PCs keep the hash they already have until you push a new one.',
            'Removing the password does not remove it from PCs that already received it.',
            'The artifact base URL must be reachable from the PCs; a localhost link is refused.',
            'The event retention job deletes old events and finished maintenance runs, not commands or the audit log.',
        ],
        'related' => [
            ['Recovery codes and approvals', 'admin.protection.recovery'],
            ['Scheduled maintenance', 'admin.protection.schedules'],
            ['Engine updates', 'admin.protection.releases'],
            ['History', 'admin.protection.events'],
        ],
    ],

    'admin.protection.storage' => [
        'purpose' => 'Shows the saved-data (persistent) spaces PCs report, and lets you request or remove them. These keep users\' files across restarts on a frozen drive.',
        'actions' => [
            'Filter by label or PC, space status (attached, detached, missing, error) and group.',
            '"Request a persistent space": enter a label, optional drive letter (not C:), size in MB (64-1048576) and Hidden, pick PCs, then "Review request". Needs the manage permission.',
            '"Remove all persistent spaces": pick PCs and "Review removal".',
            'Click a PC name to open it.',
        ],
        'sees' => [
            'Columns: Device, Device status, Label, Drive, Host volume, Size, Hidden, Space status, Last report.',
            'A "state" badge marks the engine\'s own state space; it is listed but you do not manage it.',
            'Space status colors: attached is green, detached is amber, missing or error is red.',
        ],
        'know' => [
            'Persistent spaces work with the native kernel driver only, which is research and test-signed. The Microsoft UWF provider does not support them.',
            'Creating or deleting a space needs the host volume thawed. A frozen volume refuses with persistent_space_requires_thawed. Thaw, change, then freeze again.',
            'A space is a fixed-size virtual disk, 64 MiB to 1 TiB, up to 8 per volume.',
            'The page shows what PCs report, so changes show up after the next report.',
        ],
        'related' => [
            ['Protected drives', 'admin.protection.volumes'],
            ['Computers', 'admin.protection.devices'],
            ['Policies', 'admin.protection.policies'],
        ],
    ],

    'admin.protection.volumes' => [
        'purpose' => 'Shows, per drive on each PC, whether the drive is restored at restart now and after the next restart, and lets you change that.',
        'actions' => [
            'Filter by PC search, volume letter, device status, group, "on in this session", "on at next restart", overlay state and native driver state.',
            'The volume change form: choose provider, volume, Turn on or Turn off, and optional overlay type, size, warning and critical levels, then "Review change". Needs the manage permission.',
            'Tick rows, or "Apply to every device matching" the status, group and search filters. The review page shows the exact PCs.',
            'Click a PC name to open it.',
        ],
        'sees' => [
            'Totals: volumes reported, on in this session, off in this session, changing at next restart, and devices. A red box counts native driver protection failures.',
            'Table columns: Device, Device status, Volume, Now, Next restart (with a "changes at restart" badge), Driver, File system, Free space, Overlay and Last report.',
            'For offline or unknown PCs, Now and Next restart are marked "last report".',
            'Driver badge: protected is green, protection failed is red, not attached is amber.',
        ],
        'know' => [
            'A PC refuses an overlay change while its filter is active in the current session.',
            'Changes take effect at the next restart.',
            'DMS Kernel Protection (native) is research and test-signed, for lab PCs with test signing on. C: needs a capable driver and a ready system, and a restart. It has no file or registry exclusions.',
            'The values are each PC\'s last report, not live.',
        ],
        'related' => [
            ['Saved-data space', 'admin.protection.storage'],
            ['Policies', 'admin.protection.policies'],
            ['Computers', 'admin.protection.devices'],
            ['Engine updates', 'admin.protection.releases'],
        ],
    ],
];
