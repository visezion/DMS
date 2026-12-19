<?php

return [
    // ---------------------------------------------------------------- Network
    'admin.network.index' => [
        'purpose' => 'A summary of what the computers running the DMS agent can see on the network. Nothing is scanned unless you turn a sweep on for a subnet.',
        'actions' => [
            'Click the Unknown devices tile to open the list of devices that do not run the agent.',
            'Click a switch name to open its ports page.',
            'Use the tabs (Subnets, Unknown devices, Switches and ports, Find an address, Settings) to manage each part.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Four tiles: number of subnets, addresses seen, unknown devices and switches.',
            'A red box appears when two devices (two MAC addresses) use the same IP address.',
            'A gray note appears when no vendor list is loaded, so vendor names are missing.',
            'Subnets table: subnet, name, VLAN, addresses seen out of possible hosts, enrolled, unknown, percent used, and address conflicts.',
            'Switches list: each switch with its address and whether the last read worked, failed or has not happened yet.',
        ],
        'know' => [
            'This page is read only. Changes are made on the other tabs.',
            'Subnets are found automatically from what the agents report. Without an active sweep DMS only reads what the computers already know.',
        ],
        'related' => [['Subnets', 'admin.network.subnets'], ['Unknown devices', 'admin.network.unknown'], ['Switches and ports', 'admin.network.switches'], ['Network settings', 'admin.network.settings']],
    ],

    'admin.network.subnets' => [
        'purpose' => 'The networks DMS knows about, how many of their addresses were seen and how full they are. You can add, correct or remove subnets.',
        'actions' => [
            'Open a subnet (click its line) to edit name, VLAN, gateway and site, then Save. Needs the network manage permission.',
            'Add a subnet by typing the network in CIDR form (like 192.168.10.0/24) and clicking Add.',
            'Remove takes the subnet out of the list after a confirmation.',
            'Allow this subnet to be swept and choose the computer that does it and how often (hours). Off by default; needs the network probe permission.',
            'Read network info now / Sweep now asks the chosen computer to gather information about the subnet right away.',
        ],
        'sees' => [
            'Table columns: subnet, name, VLAN, seen (of possible hosts), enrolled, unknown, percent used.',
            'Problems column in red shows address conflicts (two devices on one IP).',
        ],
        'know' => [
            'A sweep sends one ping to every address of the subnet (at most 254, slowly) from the computer you choose. Only private address ranges can be swept.',
            'Turning on a sweep needs the network probe permission. Editing and removing need the network manage permission; without it you only see the table.',
            'Removing a subnet only removes it from DMS lists. It does not change the network.',
        ],
        'related' => [['Overview', 'admin.network.index'], ['Unknown devices', 'admin.network.unknown'], ['Find an address', 'admin.network.search']],
    ],

    'admin.network.unknown' => [
        'purpose' => 'Devices that were seen on the network but do not run the DMS agent. Decide what each one is.',
        'actions' => [
            'Enroll opens the enrollment page so you can install the DMS agent on that device.',
            'Ignore moves the device to the Ignored list (needs the network manage permission).',
            'Create asset adds the device to the asset inventory. Shown only when the asset module is available and you have the manage permission.',
            'List as unknown again (in the Ignored section) puts an ignored device back in the list.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Table columns: IP address, MAC address, vendor, name, last seen and what to do.',
            'Vendor reads "unknown vendor" when no vendor list is loaded or the MAC is not in it.',
            'The Ignored section appears only when something has been ignored.',
        ],
        'know' => [
            'The list is paged. Ignoring a device does not block it on the network; it only hides it here.',
            'Vendor names need the IEEE vendor list, which you import on the Settings tab.',
        ],
        'related' => [['Network overview', 'admin.network.index'], ['Find an address', 'admin.network.search'], ['Network settings', 'admin.network.settings'], ['Enroll devices', 'admin.enroll-devices']],
    ],

    'admin.network.switches' => [
        'purpose' => 'Switches that DMS reads over SNMP. A computer that can reach the switch reads it, so switches on other networks also work.',
        'actions' => [
            'Click a switch name to see its ports and what is plugged in.',
            'Poll now asks for a fresh read of that switch (needs the network probe permission).',
            'Add a switch: name, IPv4 address, SNMP port (161 by default), SNMP credentials, the computer that reads it, how often (minutes) and whether it is read automatically. Needs the network manage permission.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Each switch with its address and its state: read (with time), last read failed (with the error) or not read yet.',
            'A hint appears if no SNMP credentials exist yet; save them on the Settings tab first.',
        ],
        'know' => [
            'DMS only reads switches. It never changes switch settings.',
            'The default read interval is 60 minutes and "Pick one automatically" lets DMS choose the reading computer.',
        ],
        'related' => [['Network settings', 'admin.network.settings'], ['Network overview', 'admin.network.index'], ['Unknown devices', 'admin.network.unknown']],
    ],

    'admin.network.switches.show' => [
        'purpose' => 'One switch: its read status, its ports and the devices seen on each port.',
        'actions' => [
            'Poll now reads the switch again (needs the network probe permission).',
            'Edit opens the same form as Add a switch so you can change name, address, credentials, reading computer and interval (needs manage permission).',
            'Remove deletes the switch and its port list after a confirmation (needs manage permission).',
        ],
        'sees' => [
            'The header line shows the switch description and uptime when the switch reported them.',
            'Status line: read (with time), last read failed (red, with the error) or not read yet. Amber lines are warnings from the last read.',
            'Per port: name, up or down status (green when up), speed, alias, and in/out traffic in Mbit/s when known.',
            'A port that connects to another switch is marked as an uplink and only shows how many devices are reachable through it.',
            'Devices on a normal port show IP, MAC, name, vendor, VLAN, and "unknown device" in amber if it has no agent.',
        ],
        'know' => [
            'If there are no ports, poll the switch first.',
            'Removing a switch only removes it from DMS.',
        ],
        'related' => [['Switches and ports', 'admin.network.switches'], ['Unknown devices', 'admin.network.unknown'], ['Network settings', 'admin.network.settings']],
    ],

    'admin.network.search' => [
        'purpose' => 'Find an address on the network by IP, MAC, name or vendor.',
        'actions' => [
            'Type part of an IP address, MAC address, host name or vendor and click Search.',
        ],
        'sees' => [
            'Result columns: IP address, MAC, vendor, name, status and last seen.',
            'Status shows "enrolled device" when the address belongs to a computer with the agent, otherwise the address status (for example unknown).',
            'Enrolled computers whose name matches but that have no address yet are listed under the table.',
            'A message says "Nothing found" when there is no match.',
        ],
        'know' => [
            'The search covers the addresses DMS has already seen and the names of enrolled computers. It does not scan the network.',
        ],
        'related' => [['Network overview', 'admin.network.index'], ['Subnets', 'admin.network.subnets'], ['Unknown devices', 'admin.network.unknown']],
    ],

    'admin.network.settings' => [
        'purpose' => 'SNMP credentials for reading switches, the vendor list for MAC addresses, and the optional network integrations.',
        'actions' => [
            'Save credentials: name, SNMPv3 (user, authentication and encryption protocols and passphrases of 8+ characters) or SNMPv2c (community). Remove deletes a saved set. Needs the network manage permission.',
            'Import uploads the IEEE oui.csv vendor list so MAC addresses show a vendor name.',
            'Sync with NetBox now exchanges subnets and addresses with NetBox. Shown only for an enabled NetBox integration.',
            'Show device status loads device status from an enabled LibreNMS or Zabbix integration.',
        ],
        'sees' => [
            'List of saved SNMP credential sets with their version. Secrets are never shown again.',
            'How many vendors are loaded, or a note that none are.',
            'The integrations list with on or off for each, and a status table (name, address, status) after you ask for it.',
        ],
        'know' => [
            'Credentials are stored encrypted and sent only to the computer that reads the switch. Use SNMPv3 where possible: v2c sends its community in clear text on your network.',
            'DMS does not include the IEEE vendor list. Download oui.csv (free) from standards-oui.ieee.org and import it here.',
            'LibreNMS and Zabbix are read only. Integrations themselves are set up under Settings, Integrations.',
        ],
        'related' => [['Switches and ports', 'admin.network.switches'], ['Integrations', 'admin.integrations.index'], ['Network overview', 'admin.network.index']],
    ],

    // ---------------------------------------------------------------- Updates (patch)
    'admin.patch.index' => [
        'purpose' => 'See which PCs are missing Windows updates, and follow patch runs. Patching of protected PCs is done safely: unfreeze, install, check, freeze again.',
        'actions' => [
            'Click a PC name to open its update status page.',
            'Click a patch run name to follow its progress.',
            'Click the "update(s) wait for your decision" link to go to the approval list.',
            'Use the tabs Updates, Rings and Patch runs for the other parts.',
        ],
        'sees' => [
            'In Modern view: you see jobs on a timeline, an updates readiness board, rollout rings, a release shelf for agents, and a Dispatch or Schedule button that opens the form as a side sheet.',
            'Tiles: missing critical (and how many PCs are affected), missing important, moderate/low/unrated, and up to date out of scanned PCs.',
            'A note under the tiles counts PCs not yet scanned (not counted as up to date), scans older than 7 days, PCs waiting for a restart and updates waiting for a decision.',
            'Worth a look (blue box): suggestions only. Nothing is approved or run until a person does it.',
            'Patch runs in progress, with a status badge.',
            'PCs missing critical updates. A sky badge says a PC is protected and is patched in a window.',
        ],
        'know' => [
            'PCs report their updates after each scan; scans run about once a day.',
            'This page changes nothing by itself.',
        ],
        'related' => [['Updates to approve', 'admin.patch.updates'], ['Rings', 'admin.patch.rings'], ['Patch runs', 'admin.patch.runs']],
    ],

    'admin.patch.updates' => [
        'purpose' => 'The updates PCs are missing. Approve what should be installed. Declined updates are never installed.',
        'actions' => [
            'Filter: Waiting for a decision, Approved, Declined or All.',
            'Approve or Decline an update, for every ring or for one chosen ring. Needs the patch approve permission.',
        ],
        'sees' => [
            'Each update shows title, KB number, classification, size, release date and restart behavior.',
            'Badges: severity (critical red, important amber, moderate blue, low gray), how many PCs miss it, and status (waiting for a decision, approved, declined).',
            'A line "Ring decisions" lists per-ring decisions and marks automatic ones.',
        ],
        'know' => [
            'Updates appear after the first PC scan.',
            'A ring can approve some updates automatically by its own rule (set on the Rings page). Feature updates and drivers always need a person.',
            'Without the patch approve permission you can only view the list.',
        ],
        'related' => [['Updates overview', 'admin.patch.index'], ['Rings', 'admin.patch.rings'], ['Patch runs', 'admin.patch.runs']],
    ],

    'admin.patch.rings' => [
        'purpose' => 'Rings roll updates out in steps: a pilot group first, then most PCs, then PCs that must not break. Each ring has its own Windows Update settings and approval rule.',
        'actions' => [
            'Edit a ring and click Save ring: name, type (pilot, broad, late), the device group it covers, order, waiting days for quality and feature updates, target Windows version and product, active hours, and how Windows may install by itself.',
            'Tick or untick: updates need approval, no automatic restart while someone is signed in, leave drivers out, pause Windows updates (up to 35 days).',
            'Automatic approval: choose update classes and severities and the waiting days. Matching updates are then approved for the ring.',
            'Delete this ring, or Add a ring with the form at the bottom. Needs the patch approve permission.',
        ],
        'sees' => [
            'Each ring shows badges: type, number of PCs, and "needs approval" or "installs everything not declined".',
            'Without the approve permission you only see the deferral days.',
        ],
        'know' => [
            'Automatic approval for the first ring waits the set days after the update became known. For later rings it needs approval and installation in the ring before, with no failure for the waiting days.',
            'A ring that does not need approval installs everything not declined; use with care.',
        ],
        'related' => [['Updates to approve', 'admin.patch.updates'], ['Patch runs', 'admin.patch.runs'], ['Updates overview', 'admin.patch.index']],
    ],

    'admin.patch.runs' => [
        'purpose' => 'A patch run installs approved updates inside a time window. Protected PCs are unfrozen first, checked after the install, and frozen again only when everything is fine.',
        'actions' => [
            'Schedule a patch run: name, target (a ring or a group), window start (empty means now), window length (30 to 1440 minutes), what to do if a PC fails the check, restarts allowed per PC (0 to 3), and whether Windows may restart PCs. Needs the patch run permission.',
            'Click a run name to open its live page.',
        ],
        'sees' => [
            'Each run with its window and a note when it includes protected PCs.',
            'Status badge: awaiting approval, scheduled, running, needs attention, completed, canceled or rejected.',
        ],
        'know' => [
            'A run that includes protected PCs restarts them, so you confirm it with your password and it is approved at once.',
            'On failure you can keep the PC unfrozen and get an alert (recommended) or freeze it anyway and get an alert.',
        ],
        'related' => [['Updates overview', 'admin.patch.index'], ['Updates to approve', 'admin.patch.updates'], ['Rings', 'admin.patch.rings']],
    ],

    'admin.patch.runs.show' => [
        'purpose' => 'Live progress of one patch run, PC by PC. The page refreshes itself every 30 seconds while the run is open.',
        'actions' => [
            'Approve this run (confirm with your password) or Reject it, when it waits for approval. Needs the patch approve and protection operate permissions; the person who scheduled it may approve it.',
            'Cancel the run while it is awaiting approval, scheduled or running (needs the patch run permission).',
            'For a PC that needs attention: Check again, Freeze it as it is (confirmation; needs protection operate permission), or Discard the changes (starts a protection action that needs a reason and an approval).',
            'Open the Timeline of a PC to see each step with time.',
            'Click a PC name to open its update page.',
        ],
        'sees' => [
            'Run status badge and the window, ring and failure rule.',
            'Per PC: a "Protected PC" badge and a step badge such as Waiting, Checking updates, Unfreezing (restart), Installing, Restarting, Checking the result, Freezing again (restart), Done, Failed, Skipped or Deferred.',
            'A red "Needs you: left unfrozen" state means the check failed and the PC was left unfrozen. The error text is shown under the PC.',
            'Counts of installed and failed updates and restarts used.',
        ],
        'know' => [
            'Freezing a PC as it is keeps the problem on record. Discarding changes throws away the updates and every other change made while unfrozen.',
            'Protected PCs are restarted during a run.',
        ],
        'related' => [['Patch runs', 'admin.patch.runs'], ['Updates overview', 'admin.patch.index']],
    ],

    'admin.patch.devices.show' => [
        'purpose' => 'Update status of one PC: which updates are missing, installed or failed, and its recent patch runs.',
        'actions' => [
            'Scan now asks the PC to check its updates (needs the patch run permission).',
            'Click a patch run date to open that run.',
        ],
        'sees' => [
            'Status badge: not scanned yet, missing critical updates, missing updates or up to date. A blue badge marks a protected PC.',
            'Last scan time, missing counts (critical, important, other), a waiting restart, and the result of the last install.',
            'Missing updates list with KB, severity, decision status, and the last error for a failed install.',
            'Recent update history (up to 10 entries) and the patch runs that included this PC.',
        ],
        'know' => [
            'On a protected PC updates are installed only inside a patch window.',
            'A PC that has never reported shows "has not reported its updates yet".',
        ],
        'related' => [['Updates overview', 'admin.patch.index'], ['Patch runs', 'admin.patch.runs'], ['Updates to approve', 'admin.patch.updates']],
    ],

    // ---------------------------------------------------------------- Remote support
    'admin.remote.sessions' => [
        'purpose' => 'A record of who connected to which computer, how, why, and whether the person at the computer agreed. Sessions are started from a computer page.',
        'actions' => [
            'Click a session date to open its details.',
            'Use the tabs Computer links and Rules per group.',
            'Use "Set up MeshCentral, Guacamole or RustDesk" to go to Integrations.',
            'To start a session, open a computer under Devices and use its Remote support section.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Columns: when, computer, technician, tool and method, reason, person at the PC, and state.',
            'Person at the PC: not required, asked with no answer, said yes, said no, no answer (counts as no), nobody signed in, was told, or could not ask.',
            'State: waiting for approval, waiting for the person, ready to open, open (with minutes after it ends), ended, declined, expired, failed or canceled.',
        ],
        'know' => [
            'DMS does not include MeshCentral, Guacamole or RustDesk. You install them yourself; DMS connects to them, asks for the reason, asks the person where the rule says so, and keeps the record.',
            'Session links expire and are never stored.',
        ],
        'related' => [['Computer links', 'admin.remote.links'], ['Rules per group', 'admin.remote.rules'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.remote.sessions.show' => [
        'purpose' => 'One remote session in detail. Every step is recorded in the audit log.',
        'actions' => [
            'Approve (confirm with your password) or Decline a session that waits for approval. Needs the remote.unattended permission; the person who started it may approve it.',
            'Open session (or Open the session again) creates the connection link in a new tab. Only the technician who started it can do this, with the remote start permission.',
            'Cancel a session that is not open yet, or End session while it is open.',
        ],
        'sees' => [
            'Computer, technician, tool and method, the rule that applied, reason and note.',
            'Person at the PC: their answer and, when known, the user name.',
            'State, who approved and when, and when the session opened and ended.',
        ],
        'know' => [
            'The link is created when you click, works only for this computer, and stops after the maximum minutes shown. It is not saved anywhere.',
            'When the person at the PC is asked, the question appears on the PC at its next check-in. Reload this page to see the answer.',
        ],
        'related' => [['Remote sessions', 'admin.remote.sessions'], ['Rules per group', 'admin.remote.rules']],
    ],

    'admin.remote.links' => [
        'purpose' => 'Shows which entry in the remote tool belongs to which DMS computer. Automatic matches are only suggestions until a person confirms them.',
        'actions' => [
            'Match MeshCentral devices by name, MAC address and serial number creates suggested links. Needs the remote start permission.',
            'Confirm accepts a suggested link. Remove deletes a link.',
        ],
        'sees' => [
            'Columns: computer, tool, entry in the tool, matched by, and state.',
            'State is Confirmed or "Suggested, needs your check".',
            'A note says when no remote tool is switched on yet.',
        ],
        'know' => [
            'Nobody can connect through a link until it is confirmed.',
            'Guacamole and RustDesk links are set on each computer page (address or RustDesk ID), not here. Automatic matching exists only for MeshCentral.',
        ],
        'related' => [['Remote sessions', 'admin.remote.sessions'], ['Rules per group', 'admin.remote.rules'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.remote.rules' => [
        'purpose' => 'Decide when the person at the computer must agree to a remote session. A computer in several groups gets the strictest rule.',
        'actions' => [
            'Per group (and the Default row): choose the mode, the minutes allowed (5 to 1440) and whether the technician confirms with their password before the session opens, then Save.',
            'Remove this rule deletes a rule so the row falls back to the default behavior.',
        ],
        'sees' => [
            'One row for the default (computers with no group rule) and one per group.',
            'Each row says "Rule set" or "No rule (asks the person at the PC)".',
            'Modes: ask the person first, tell the person without waiting, or allowed without asking.',
        ],
        'know' => [
            'With no rule at all DMS always asks the person at the PC.',
            'Saving or removing rules needs the settings manage permission; otherwise the fields are read only.',
            '"Allowed without asking" works only for technicians with the remote.unattended permission. Everyone else is still asked.',
        ],
        'related' => [['Remote sessions', 'admin.remote.sessions'], ['Computer links', 'admin.remote.links']],
    ],

    // ---------------------------------------------------------------- Application control (lockdown)
    'admin.lockdown.index' => [
        'purpose' => 'Decide which programs may run on the PCs. DMS first watches without blocking (audit), you approve the apps you need, then you turn blocking on.',
        'actions' => [
            'Allow this app, or Allow its whole folder, for a program the PCs would have blocked. Needs the audit or enforce permission.',
            'Approve and publish (confirm with your password) or Reject an older request that is still waiting (needs the enforce permission).',
            'Review and enforce opens a policy so you can switch it to enforce.',
            'Click a computer name to open its application control page.',
        ],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Tiles: learning (audit), enforcing, ready to enforce, and PCs where DMS itself would be blocked.',
            'Apps to approve: programs seen that are not part of Windows, not signed by Microsoft and not yet allowed, with PC counts, would-be-blocked counts and blocked counts.',
            'A red note marks a program that is part of DMS itself. It cannot be allowed here and must be fixed before enforcing.',
            'Ready to enforce: per policy, how many PCs passed and how many audit hours are required.',
            'Computers table: mode, audit progress bar, would be blocked (and blocked), last report, and badges Policy missing, Restart needed or DMS affected.',
        ],
        'know' => [
            'Enforce asks you to confirm with your own password and then runs at once. Nothing is blocked before then.',
            'A local administrator can remove unsigned policies; DMS detects this and re-applies them. Application control does not stop an administrator.',
            'DMS itself needs PowerShell, cmd and reg, so those cannot be blocked.',
        ],
        'related' => [['Policies', 'admin.lockdown.policies']],
    ],

    'admin.lockdown.policies' => [
        'purpose' => 'Application control and USB rules. Start with the audit policy, which blocks nothing.',
        'actions' => [
            'Create and send to the PCs: choose a preset and a target (a room/group or one PC). The list shows only presets you may use.',
            'Click a policy to open its page.',
            'Approve (confirm with your password) or reject older requests that are still waiting (shown at the top when there are any).',
        ],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Application control policies with a mode badge, revision, number of allowed apps and how many PCs are ready.',
            'USB and device rules, listed by name.',
        ],
        'know' => [
            'A PC can have only one application control policy.',
            'Enforce is not in the preset list. You reach it from an audit policy, confirmed with your password.',
            'Creating application control policies needs the audit permission; USB rules need the device control permission.',
        ],
        'related' => [['Application control overview', 'admin.lockdown.index']],
    ],

    'admin.lockdown.policies.show' => [
        'purpose' => 'One application control policy: its mode, audit evidence, approvals, and the buttons to go forward or back.',
        'actions' => [
            'Enforce: type ENFORCE and confirm with your password, with an optional reason. It runs at once. Available only in audit mode, when every PC passed and you have the enforce permission.',
            'Back to audit for every PC puts an enforcing policy back to audit at once, with no approval (needs the kill switch permission).',
            'Approve and publish (confirm with your password) or Reject an older pending request.',
        ],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Mode badge, revision, required audit hours and the number of allowed apps and folders.',
            'Is every PC ready to enforce: per computer, audit hours, and Ready or Not ready with the reason.',
            'The Switch to blocking box lists what enforce does: unapproved programs will not start, PowerShell is restricted for unapproved scripts, and new software appears blocked until allowed.',
            'History of revisions with the approval that allowed each, and a list of approvals.',
        ],
        'know' => [
            'Enforce stays unavailable until every PC reached by the policy has audited long enough and DMS itself would not be blocked.',
            'Back to audit is safe: nothing is blocked in audit mode.',
            'A local administrator can remove unsigned policies; DMS re-applies them.',
        ],
        'related' => [['Application control overview', 'admin.lockdown.index'], ['Policies', 'admin.lockdown.policies']],
    ],

    'admin.lockdown.devices.show' => [
        'purpose' => 'Application control on one PC: its mode, how far the audit is, and what would be blocked.',
        'actions' => [
            'Revert to audit now puts this PC back to audit (needs the kill switch permission).',
            'Refresh report asks the PC to send a new application control report.',
            'Remove from this PC: type REMOVE to confirm. Removes the DMS policies from the PC and the policy assigned to this PC (needs the kill switch permission). A policy that reaches the PC through a group stays; the message names the group.',
        ],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Mode badge, plus Restart needed or "DMS policy missing: it will be re-applied" when they apply.',
            'Tiles: audit hours, would be blocked (event 3076, last 24 hours), blocked (event 3077) and DMS affected (must be 0 to enforce).',
            'A yellow note explains when the PC refused to switch to blocking, and why it is not ready to enforce.',
            'Programs seen: file, would-be-blocked and blocked counts and last seen. A DMS component is marked in red.',
            'Policies on this PC, with enforced or audit badges, and a history of kill switch uses and removals.',
        ],
        'know' => [
            'Removing application control: if the policy is still assigned, DMS puts it back. Windows own policies are never touched.',
            'To allow apps, use Apps to approve on the overview.',
        ],
        'related' => [['Application control overview', 'admin.lockdown.index'], ['Policies', 'admin.lockdown.policies']],
    ],

    // ---------------------------------------------------------------- Backups and configuration history
    'admin.backups.index' => [
        'purpose' => 'Encrypted backups of this DMS server (database, keys, certificate authority, settings), checked automatically and tested with restore drills.',
        'actions' => [
            'Back up now runs a backup immediately (needs the backup manage permission).',
            'Verify checks a backup. Without a key it checks the checksum and file structure; with your secret key or passphrase it also decrypts and re-hashes every file.',
            'Restore drill restores a backup into a temporary database to prove it works; it needs your key or passphrase. The live database is never touched.',
            'Download (encrypted) needs your password and the platform admin permission.',
            'Set key stores the public key for encryption, from a passphrase (12+ characters) or a pasted recipient.',
            'Save the schedule (hourly, daily or weekly), how many backups to keep, include the .env file or uploaded packages, restore drill on every backup, and copy-off-server destinations.',
        ],
        'sees' => [
            'In Modern view: the front card is the newest backup. The dial is the schedule; the teal hand marks the hour.',
            'Tiles: last successful backup, size, last verification and last restore drill (red when failed).',
            'A yellow warning when backups are enabled but the last good one is too old, or when no key is set.',
            'Backups table: when and trigger, result, file with size, encryption, key id and checksum, verify result, drill report and copies per destination.',
        ],
        'know' => [
            'Backups are never written unencrypted. DMS keeps only a public key; keep the secret key or passphrase off this server, because it is needed to read or restore a backup.',
            'Restoring the live server is done on the host with dmsctl, never from this page. The "How to restore" box shows the steps.',
            'Including .env puts APP_KEY and passwords in the backup. Without an off-server destination, backups stay on this server and you must copy them by hand.',
        ],
        'related' => [['Configuration history', 'admin.config-history.index'], ['Endpoint file backup', 'admin.backups.endpoints'], ['Integrations', 'admin.integrations.index']],
    ],

    'admin.backups.endpoints' => [
        'purpose' => 'Optional: back up user folders of Windows PCs to your own restic repository. DMS does not bundle restic.',
        'actions' => [
            'Create policy: name, target (group or one device), folders (one per line), excludes, restic repository, restic.exe path and its SHA-256, restore folder, interval hours, snapshots to keep, and storage credentials.',
            'Queue sends one action to one PC: Back up now, List snapshots or Restore files (with a snapshot id and optional path).',
            'Delete policy removes a policy.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Each policy with its repository, interval, snapshots kept and folders.',
            'Recent activity: time, device, action, status and result (snapshot ids for a listing).',
            'Devices without an encryption key yet are marked "no key yet".',
        ],
        'know' => [
            'Needs the endpoint backup manage permission.',
            'Windows and Program Files folders are refused. The agent runs only a restic.exe whose SHA-256 matches.',
            'Files are restored into a new sub-folder of the restore folder, never over the originals.',
            'Credentials are stored encrypted and delivered to each PC sealed to its own key.',
            'On DMS Freeze PCs, user data must be on persistent folders or a data drive, otherwise a restart discards it.',
        ],
        'related' => [['Server backups', 'admin.backups.index'], ['Configuration history', 'admin.config-history.index']],
    ],

    'admin.config-history.index' => [
        'purpose' => 'Every change to policies, protection policies, application control, agent policies and integration settings is kept as a version. Secrets are never kept.',
        'actions' => [
            'Filter the item list by Type.',
            'Click an item on the left to see its versions.',
            'Diff to previous compares a version with the one before it.',
            'Roll back to this version creates a new version from an old one, after a confirmation. Needs the config history rollback permission.',
        ],
        'sees' => [
            'In Modern view: pick an item on the left, read its commits from newest to oldest, and use Diff to previous to see what changed.',
            'Items with type, latest version number and time.',
            'Versions table: version, when, source and note.',
            'Changes table: setting, kind of change, value before and value after.',
        ],
        'know' => [
            'A rollback does not delete anything: it adds a new version with the old values.',
            'The oldest version has no rollback button. Items appear after the next change of a policy, agent policy or integration.',
        ],
        'related' => [['Backups and recovery', 'admin.backups.index'], ['Integrations', 'admin.integrations.index']],
    ],

    // ---------------------------------------------------------------- Branch relays
    'admin.relays.index' => [
        'purpose' => 'A relay on a branch network keeps devices working while the link to the server is down, queues their results and serves cached downloads. Register relays here and watch their status.',
        'actions' => [
            'Register a relay: relay id (must match Identity:RelayId on the relay), name, optional site, address devices use, client certificate serial and fingerprint, and notes. A one-time token is created.',
            'New enrollment token (or Enrol again with a new key) creates a fresh one-time token. Revoke open token cancels an unused one.',
            'Disable and Enable pause or resume a relay.',
            'Revoke ends a relay for good, with an optional reason, after a confirmation.',
            'Edit details changes name, site, address, certificate details and notes.',
        ],
        'sees' => [
            'In Modern view: relays hang from the server on a line that shows their heartbeat; a schedule page shows a 24 hour dial and a dock with Edit, Test it now, readiness, history and delete.',
            'Status badge: Online (green), No heartbeat (amber), Waiting for enrollment, Disabled or Revoked (red).',
            'Last seen, queue waiting (and size), items refused by the server, download cache size, uptime and server link up or down.',
            'A red warning appears when the server refused queued items. Check the relay clock and the audit log (relay.queue.rejected).',
            'An amber warning appears when the oldest waiting item is old, so the relay is probably cut off from the server.',
        ],
        'know' => [
            'Changes need the relays manage permission; viewing needs the relays view permission.',
            'The token is shown once, works once and expires. It is not stored and cannot be shown again.',
            'Revoking is permanent: delayed deliveries stop being accepted and the relay cannot be enrolled again.',
        ],
        'related' => [['Integrations', 'admin.integrations.index'], ['Enroll devices', 'admin.enroll-devices']],
    ],
];
