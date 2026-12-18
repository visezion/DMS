<?php

return [

    'admin.dashboard' => [
        'purpose' => 'The Overview page. It shows the state of your device fleet at a glance and lists what needs attention, with links to the pages where you fix it. Every number on it is live: it is read from the database and the DMS services each time the page opens.',
        'actions' => [
            'The six tiles show managed devices (with how many joined in the last 30 days), online, offline, active jobs, policy compliance and the security score. Each tile opens the list it counts, for example Offline opens the devices that are offline.',
            'The strip at the top names every problem in short and links to it. In Needs attention each item has a button (Review, Open jobs, Open policies, View devices) that goes to the page that handles it; items beyond the first three open under "Show more".',
            'Quick actions open Enroll devices, Create group, Deploy software, Policies, Workstation Protection, Helpdesk and Agent delivery. Only links you have permission for are shown. Refresh reads every number again; Export report downloads the same numbers as a CSV file.',
            'In Fleet health and compliance, pick a group in the scope list to see only its devices. The rows of the legend open the matching device list.',
            'Job run activity has a link to the Jobs page.',
            'Recent activity, System health and Scheduled power open the audit log, the health check and the power schedules.',
            'In Modern view the Overview shows a live board in its window: areas, server resources, the control graph, the fleet map, the jobs, health and fleet console and the live activity stream, with buttons for Fleet orbit (on the Groups page) and Export report. The board reads its numbers again every minute.',
        ],
        'sees' => [
            'In Modern view: fleet status at a glance on one board; select any area, square or device to open it, and use the scope list to see one group\'s health.',
            'Header: today’s date, Refresh and Export report. The CSV file holds counts and fixed labels only (devices, fleet health, jobs, compliance, security, job runs per day, system health), never names typed by people. Under it a strip says how many items need attention and names each one, or says that nothing does.',
            'Tiles: real counts. Online and offline use the check-in window (2 minutes by default). Policy compliance is the share of compliance results that are compliant. The security score is the one in the top bar (Security hardening).',
            'Attention list: kill switch on, devices without a request-signing key, failed job runs of the last 7 days, non-compliant policy results, PCs with a protection error, devices waiting to enroll, offline or quarantined devices, runs waiting for a retry, and a failed or warning health check. An empty list means nothing needs action.',
            'Fleet health and compliance: every device is counted once (online and compliant, online and non-compliant, offline, waiting to enroll, quarantined), with the total in the middle and one line under it that sums it up (for example All devices offline).',
            'Job run activity: per day for the last 7 days, runs that succeeded and failed (bars), and beside it the success rate of those 7 days. A table with the same numbers is there for screen readers.',
            'Recent activity: the newest audit events (people with the audit permission). System health: the checks of the last health check, plus branch relays (people who manage settings). Scheduled power: active schedules, the PCs they cover, the next wake or shutdown and the schedules themselves (people who may see power schedules). A panel with nothing to show says so.',
            'Latest job runs show what ran (job type and package) and on which PC. Recent devices show status badges (green Online or Succeeded, red Failed, blue Pending/Acked/Running, amber Quarantined, gray otherwise).',
            'Security posture: the security score as a gauge (the same score as in the top bar), when the latest command signing key was created and how many replay attempts were rejected. Audit events: how many are recorded, with a link to the audit log.',
            'A device authentication banner appears when some devices have no request-signing key. It says whether their unsigned requests are still accepted (compat mode) or already rejected.',
        ],
        'know' => [
            'The page only reads data. Nothing on it changes a device.',
            'Nothing is estimated: when there is no data (no health check yet, no power schedule, no compliance results) the panel says so instead of showing a number.',
            'Devices without a signing key must be re-enrolled with a new enrollment token once compat mode ends.',
            'Recently active devices, Latest job runs and Recent activity are short tables with a link to the full list under each.',
            'Which tiles, panels and links you see depends on your role permissions.',
        ],
        'related' => [
            ['Devices', 'admin.devices'],
            ['Jobs', 'admin.jobs'],
            ['Policies', 'admin.policies'],
            ['Enroll devices', 'admin.enroll-devices'],
            ['Getting started', 'admin.getting-started'],
        ],
    ],

    'admin.getting-started' => [
        'purpose' => 'The setup checklist: every step to do before DMS is used for real, in the order that works, and whether the system is ready for production.',
        'actions' => [
            'Each step has a button that opens the page where you do it. A bar on that page leads back here.',
            'Skip moves on to the next step; Undo skip brings it back. A skipped required step still counts as missing for production.',
            'Tick "This system is ready for production" once every required step is done. Untick it at any time.',
            'Skip setup for now hides the banner on Overview for you. This page stays in the menu.',
        ],
        'sees' => [
            'In Modern view: pick a station on the map to see why a step matters and how to finish it. The big number and the ticks show your required progress.',
            'Progress: required steps done, optional steps set up, and what production still needs.',
            'The next step, with why it matters and how to do it.',
            'Four parts: secure the server, connect your organization, prepare the PCs, deliver software and settings.',
        ],
        'know' => [
            'Every step is checked against the real state each time the page opens, never ticked by hand.',
            'If a required step breaks later (backups stop, HTTPS is off), the page and the Overview banner say so.',
            'Skipping and the production confirmation need the settings permission and are in the audit log.',
        ],
        'related' => [
            ['Overview', 'admin.dashboard'],
            ['Docs', 'admin.docs'],
        ],
    ],

    'admin.devices' => [
        'purpose' => 'The list of every device known to DMS, with its status. Use it to find a device, open its detail page, or do basic maintenance on it.',
        'actions' => [
            'Enroll New Device opens the enrollment page.',
            'Search filters by hostname, mesh ID, OS or device ID. Clear removes the filter.',
            'Cards and List (the two buttons next to Search) show the devices as cards or as a compact list with Details and a menu for Re-enroll, Delete and Force Delete. The choice is kept in this browser.',
            'Details opens the full device page.',
            'Re-enroll asks for confirmation, then revokes the device identity. The PC stops being managed and does not come back until you run the agent install command on it again, as administrator.',
            'Quick Edit lets you change the device status and Save it.',
            'Delete queues an agent uninstall first, then removes the record after the uninstall succeeds. It asks for your admin password.',
            'Force Delete removes the device and its server-side records immediately, without waiting for the uninstall. It asks for your admin password.',
        ],
        'sees' => [
            'In Modern view: in the modern view each device is a glass card with a status orb, a recency meter, its group and agent version; hover or focus a card for Details, Re-enroll, Delete, Force Delete and Quick Edit. A device page opens as an object view: a hero with live state and memory, storage and policy rings, an actions dock, and tabs for Overview, Software, Policies, Activity, Protection and Remote and power.',
            'One row per device with hostname, OS name and version, agent version and last check-in time.',
            'Status badge: Online (checked in within the last 2 minutes), Offline, Pending (enrollment not finished) or Quarantined.',
            'Summary tiles with the total, and counts that are highlighted in amber or red when something needs attention.',
            'Paging text such as "Page 1 of 3 | Showing 25 / 60".',
        ],
        'know' => [
            'Delete and Force Delete are protected actions: the admin password is required.',
            'Prefer Delete. Force Delete leaves the agent installed on the PC if it was not removed first.',
            'Re-enroll revokes the existing identity. The device is not managed again until the agent install command has been run on the PC again, as administrator.',
            'Which buttons you see depends on your permissions.',
        ],
        'related' => [
            ['Enroll devices', 'admin.enroll-devices'],
            ['Groups', 'admin.groups'],
            ['Jobs', 'admin.jobs'],
            ['Agent delivery', 'admin.agent'],
        ],
    ],

    'admin.devices.show' => [
        'purpose' => 'The detail page of one device. It shows the device identity and status, its protection state, inventory, policies, packages, job history and audit trail, and lets you run a few device actions.',
        'actions' => [
            'Back to Devices returns to the list.',
            'The link to the protection details goes to the Workstation Protection page for this device.',
            'Device Health, Executive Summary and Telemetry Detail open the Endpoint Intelligence pages for this device.',
            'Reboot Device restarts the device after you confirm with your admin password.',
            'Uninstall Agent (Danger Zone) queues an uninstall_agent job. Your admin password is required.',
            'Remove from DMS and the domain (Danger Zone, devices.decommission permission) opens a review of how the PC is taken out of management: DMS protection, apps and settings removed, a final local administrator password, the PC leaves the domain, the agent is removed and the AD computer account is deleted.',
            'Policies On This Device: Remove drops a policy assignment and queues a reconcile. Re-run retries a failed policy apply.',
            'Packages On This Device: Open package goes to the package, Uninstall queues an uninstall, Re-run retries a failed deployment.',
        ],
        'sees' => [
            'In Modern view: in the modern view each device is a glass card with a status orb, a recency meter, its group and agent version; hover or focus a card for Details, Re-enroll, Delete, Force Delete and Quick Edit. A device page opens as an object view: a hero with live state and memory, storage and policy rings, an actions dock, and tabs for Overview, Software, Policies, Activity, Protection and Remote and power.',
            'Overview: hostname, OS and version, agent version and build, status and last check-in. Device ID is shown for support.',
            'Workstation Protection panel: status, provider, requested mode, pending restart and last report, including native driver details when reported.',
            'Device Inventory: the latest hardware and software snapshot sent by the agent, with sync and snapshot times and the raw JSON.',
            'Policies On This Device with version, source and status (applied, non_compliant, failed) and the last error.',
            'Packages On This Device with installed, already installed or failed counts.',
            'Recent Job Runs with status, attempts, next retry and last error. Policy Compliance, Assigned Policy Versions and Audit Trail list the related records.',
        ],
        'know' => [
            'Reboot and Uninstall Agent act on a real machine. Unsaved work on the device can be lost.',
            'Actions are queued as jobs and run when the device next checks in. A device that is offline does them later.',
            'Uninstalling the agent ends management of the device until it is enrolled again.',
        ],
        'related' => [
            ['Devices', 'admin.devices'],
            ['Jobs', 'admin.jobs'],
            ['Policies', 'admin.policies'],
            ['Packages', 'admin.packages'],
            ['Audit logs', 'admin.audit'],
        ],
    ],

    'admin.devices.decommission.review' => [
        'purpose' => 'The review before a PC is removed from DMS and the domain. It lists, in order, what the run will do on this PC and what stays, and what stops it from starting.',
        'actions' => [
            'Read the steps: DMS protection, temporary administrator rights, the apps DMS installed, DMS settings, a new local administrator password, leaving the domain, the agent, and the clean-up on the server.',
            'Type a reason, the name of the PC and your own password, then press "Remove from DMS and the domain". Nothing is sent before that.',
            '"Cancel, change nothing" returns to the device page.',
        ],
        'sees' => [
            'A red box with what blocks the removal: the PC is offline, no local administrator password is stored for it, it looks like a domain controller, or you lack the permission to remove its protection.',
            'Per step what applies to this PC: protection found, active rights, the app names, the number of policies, the managed local administrator account.',
            'Whether the AD computer account can be deleted (Samba AD connected to DMS) or has to be deleted by hand.',
        ],
        'know' => [
            'After leaving the domain only a local account can sign in. That is why a managed local administrator (Directory, Local admin passwords) is required; its new password stays viewable after the removal.',
            'User files, profiles and apps DMS did not install are never touched. Removing DMS Native Protection loses what was stored only inside the protected disk since the last baseline.',
            'The device record, its history and the audit log are kept; the device is marked "Removed from DMS".',
        ],
        'related' => [
            ['Devices', 'admin.devices'],
            ['Local admin passwords', 'admin.directory.laps.index'],
        ],
    ],

    'admin.devices.decommission.show' => [
        'purpose' => 'The progress of one removal from DMS and the domain: each step with its state and what the PC reported.',
        'actions' => [
            'Wait: each step is sent only after the PC confirmed the one before. The page refreshes by itself while the run is in progress.',
            'When a step failed: "Retry this step" sends it again, "Skip this step" goes on with the next one (what it should have removed may stay on the PC).',
            '"Cancel the removal" stops the run. What the PC already removed stays removed.',
            'When the run is done, "Show its password" opens the local administrator password of the PC.',
        ],
        'sees' => [
            'The steps with Waiting, In progress, Done, Skipped or Failed, and one line per fact the step reported (apps uninstalled, groups left, the AD account deleted).',
            'Why a step failed, for example a DMS agent too old for the step or a PC that was switched off.',
        ],
        'know' => [
            'Steps that wait for the PC time out after 4 hours (protection, apps and settings after 24 hours); switch the PC on and retry.',
            'Removing protection may restart the PC; the run goes on when the PC reports the protection gone.',
            'Every start, retry, skip, cancel and the end are in the audit log.',
        ],
        'related' => [
            ['Devices', 'admin.devices'],
            ['Jobs', 'admin.jobs'],
            ['Audit logs', 'admin.audit'],
        ],
    ],

    'admin.enroll-devices' => [
        'purpose' => 'Bring a new Windows PC under management. It generates a fresh enrollment token and an install script that you run on the target PC.',
        'actions' => [
            'One-Click Install Agent prepares an install bundle with a new token and opens the PowerShell install script. It needs an active agent release.',
            'Generate Install Script (Agent Based Enrollment tab) builds the bundle from the release, expiry hours, API base URL and public base URL that you choose.',
            'Copy PowerShell and Copy CMD Script copy the command to paste on the target PC. Open .ps1 Script and Download install-dms-agent.cmd get the files.',
            'Download Agent Package downloads the installer for the selected release.',
            'Open Agent Delivery goes to the page where you build or activate a release when none is active.',
        ],
        'sees' => [
            'In Modern view: three numbered steps (device, way, installer link), the trust-root and certificate warnings as status bars, the install command with copy buttons, and the five latest tokens as a list.',
            'Platform tabs on the left. Windows enrollment is the supported flow on this page.',
            'Active release name, and the three steps: prepare token, launch installer, verify enrollment.',
            'Installer Ready panel with the PowerShell script and the Command Prompt launcher once generated.',
            'Recent Enrollment Tokens: the latest 5, with created and expiry times and a status of Active, Used (with the device) or Expired.',
        ],
        'know' => [
            'Before the first PC, follow the Getting started checklist: HTTPS on, the server certificate covers the address PCs use, an agent built and active on Agent delivery, Connectivity Test passed.',
            'Run the install script on the target PC in an elevated (Run as Administrator) PowerShell window.',
            'Without an active agent release no installer can be generated. Activate one in Agent Delivery first.',
            'Treat the generated command as a secret. It contains the enrollment token.',
            'Over HTTPS the command trusts only the certificate authority of this server, so a new PC needs nothing installed. The address in the command must be in the server certificate; if it is not, a red warning names it.',
            'After the device appears in Devices, assign policies and packages to manage it.',
        ],
        'related' => [
            ['Agent delivery', 'admin.agent'],
            ['Devices', 'admin.devices'],
            ['Groups', 'admin.groups'],
            ['Getting started', 'admin.getting-started'],
        ],
    ],

    'admin.groups' => [
        'purpose' => 'Groups collect devices so you can send policies, software and jobs to many devices at once.',
        'actions' => [
            'Create Group opens the create form. Create First Group does the same when the list is empty.',
            'Open Group shows the group page where you manage members, policies and packages.',
            'Delete removes the group after confirmation.',
            'Use the search box to filter groups by name.',
            'In Modern view each group is an orbit: its PCs are dots on slowly turning rings, lit while the PC is online, with the number of PCs in the middle. Open group, Manage members and Show on orbit are quick actions on the card; Delete is in its menu (the three dots).',
            'In Modern view the Fleet orbit sits above the groups: every PC around DMS, one sector per device group, lit while it is online. Select a PC or a group to see it in the Selected panel, or type in Find a PC; Open device and Open group go to their pages.',
        ],
        'sees' => [
            'One card per group with its name, member count, policy count, package count and last update time.',
            'Empty state messages: no groups yet, or no groups match your search.',
        ],
        'know' => [
            'Deleting a group detaches its members and queues cleanup jobs. The devices themselves are not deleted.',
            'Keep group names stable. Policies and packages are assigned by group.',
        ],
        'related' => [
            ['Devices', 'admin.devices'],
            ['Policies', 'admin.policies'],
            ['Packages', 'admin.packages'],
            ['Jobs', 'admin.jobs'],
        ],
    ],

    'admin.groups.create-page' => [
        'purpose' => 'Create a new device group. Only a name is needed. Members, policies and packages can be added later.',
        'actions' => [
            'Group name and Description describe the group.',
            'How PCs join this group: Static (you add the PCs) or Dynamic (PCs join and leave by a rule, for example every PC in an OU). Choose Dynamic and fill in the rule to make a dynamic group in one step.',
            'Members (optional, static groups) is a multi-select of devices. Hold Ctrl or Cmd to pick several.',
            'Create Group saves the group.',
            'Cancel and Back to Groups return to the list without saving.',
        ],
        'sees' => [
            'The number of devices available to choose from.',
            'A short tip: choose a clear name, add a short description, and add members only if you already know them.',
        ],
        'know' => [
            'You can change members, policies and packages at any time on the group page.',
            'Use names that describe the purpose, such as a department or a rollout ring.',
        ],
        'related' => [
            ['Groups', 'admin.groups'],
            ['Devices', 'admin.devices'],
        ],
    ],

    'admin.groups.show' => [
        'purpose' => 'Manage one group: who is in it, which policies apply to it and which software is deployed to it.',
        'actions' => [
            'Add Member picks a device from the searchable list and adds it. Remove takes a member out.',
            'Membership: choose Dynamic and a rule (for example OU of the computer is in or below /Site/Lab 1) so PCs join and leave by themselves and get the group policies and packages. Update members now applies the rule at once.',
            'Assign Policy adds a policy version to the group. The option "Queue apply policy now" sends the policy to current members straight away. Remove un-assigns it.',
            'Assign Package deploys a package version to the group. Remove un-assigns it and queues an uninstall on all current group devices.',
            'The tabs under the summary switch between PCs, Software, Policies, Printing and Advanced. One section shows at a time; the address keeps the tab (for example #software) and a form you send returns to the same tab.',
            'Under Assign Package you set the Priority, the stagger between PCs, how long the download link is valid and the server address the PCs download from.',
            'Printing lists the printers and print profiles of the group and lets you give another print profile to it.',
            'Advanced is folded away. Kiosk Lockdown Bundle applies a set of lockdown controls to the group through the normal policy engine: read the warning, choose which controls to include, and queue apply_policy jobs for current members now if you want. Agent policy sets the agent settings of the group.',
            'Delete Group removes the group after confirmation.',
            'Back to Groups returns to the list.',
        ],
        'sees' => [
            'In Modern view: a ring of PCs online, whether the group is static or dynamic, counts that jump to their section, and a row of actions.',
            'Summary tiles with PC, policy, package, printer and print profile counts.',
            'PCs in this group with each device status and agent version, and whether the group is Static or a Dynamic rule.',
            'Policies of this group with the policy version and its status.',
            'Software for this group with the package version, job type, job status and run counts (pending, running, success, failed).',
        ],
        'know' => [
            'Removing a package from a group queues an uninstall on every current member. Read the confirmation before accepting it.',
            'Removing a policy or a PC from a group also asks for confirmation. A PC that leaves gets remove jobs for the group policies and uninstalls for the group software.',
            'A package is listed once per version, also after you re-run its job from the Jobs page; removing it uninstalls it once per PC.',
            'Deleting the group detaches members and queues cleanup jobs.',
            'A dynamic group is updated every 15 minutes and after each directory sync; its members cannot be added or removed by hand. A change that would take more than half of the members out at once stops until you confirm it (type SYNC).',
            'Assigning with the queue option creates jobs. Check progress on the Jobs page.',
        ],
        'related' => [
            ['Groups', 'admin.groups'],
            ['Devices', 'admin.devices'],
            ['Policies', 'admin.policies'],
            ['Packages', 'admin.packages'],
            ['Jobs', 'admin.jobs'],
        ],
    ],

    'admin.jobs' => [
        'purpose' => 'Send actions to devices and follow their progress. A job is one action aimed at a device or a group, and it produces one run per device.',
        'actions' => [
            'Queue New Job: choose a job type, a target (device or group), priority and stagger seconds, give a payload as JSON, then press Queue Job.',
            'Quick Templates fill in a payload for a chosen job type, such as Run command, Create snapshot, Restore snapshot, Update agent, Uninstall agent, Install custom package, Uninstall EXE or Reconcile software inventory.',
            'The status filter and the quick filter box narrow the Jobs Timeline.',
            'Details opens the job. Re-run repeats a job with the same payload and target after confirmation.',
            'Archive and clear completed saves a snapshot and clears completed jobs. Archive and clear all does the same for all jobs.',
        ],
        'sees' => [
            'In Modern view: you see jobs on a timeline, an updates readiness board, rollout rings, a release shelf for agents, and a Dispatch or Schedule button that opens the form as a side sheet.',
            'Header chips: kill switch enabled or disabled, retry attempts and backoff seconds.',
            'Jobs Timeline columns: Job, Type, Target, Status, Priority, Created, Actions.',
            'Statuses: pending, acked, running, completed, failed, not compliant, canceled, expired.',
            'Runtime Policy Snapshot: kill switch, retry policy, backoff and allowed hashes. Change them in the settings page, not here.',
            'Jobs that were skipped because the software was already installed show a "Skipped installed" count.',
        ],
        'know' => [
            'When the kill switch is on, new commands are not sent to devices.',
            'Run command is off by default on agents. A device runs it only after a signed agent policy enables it, and only for allowlisted script hashes.',
            'Archive and clear all cannot be undone in the interface.',
            'Workstation Protection jobs cannot be re-run from here.',
            'Jobs that can never finish are closed every 15 minutes: canceled when the device was deleted, expired when it did not pick the job up before it expired or sent no answer within 24 hours. The reason is in the last error of the run.',
        ],
        'related' => [
            ['Overview', 'admin.dashboard'],
            ['Devices', 'admin.devices'],
            ['Groups', 'admin.groups'],
            ['Packages', 'admin.packages'],
            ['Audit logs', 'admin.audit'],
        ],
    ],

    'admin.jobs.show' => [
        'purpose' => 'The detail of one job: what was sent, to whom, and what happened on each device.',
        'actions' => [
            'Re-run Job repeats the whole job with the same payload and target after confirmation.',
            'Re-run This Run retries one failed device run.',
            'Back to Jobs returns to the list.',
        ],
        'sees' => [
            'Summary tiles: target type, priority, and run counts including failures.',
            'Job Metadata: target ID, created and updated times, current status.',
            'Payload: the original JSON that was dispatched.',
            'Run Outcomes: one entry per device with attempt count, update time and the result payload.',
            'Failure Diagnostics: exit code, start and finish times, next retry, rollback details and the last error.',
            'Console StdOut and StdErr, and a list of events for each run.',
        ],
        'know' => [
            'Re-run is not offered for Workstation Protection jobs. Their notice says the change is discarded at restart, so use a maintenance window.',
            'A run in a retry state is waiting for its next retry time. It does not need to be re-run by hand.',
            'Re-running sends the action to real devices again.',
        ],
        'related' => [
            ['Jobs', 'admin.jobs'],
            ['Devices', 'admin.devices'],
            ['Audit logs', 'admin.audit'],
        ],
    ],

    'admin.packages' => [
        'purpose' => 'The software library. A package is an application or file you can deploy to devices. Open a package to manage its versions and rollouts.',
        'actions' => [
            'App catalog lists common free apps: Add turns one into a ready winget package in one click.',
            'Import from URL takes an installer download link: DMS downloads and checks the file and suggests the silent switches.',
            'Create Package opens a form for name, slug, publisher and package type. You add versions afterwards on the package page.',
            'Search and the package type filter narrow the cards.',
            'Open Package shows versions and deployment history.',
            'Delete removes the package and all its versions, files and jobs after confirmation.',
            'In Modern view each package is one card: Open Package opens it, and Delete package is in the rollout dock of the package page, which asks first.',
        ],
        'sees' => [
            'In Modern view: a shelf of your packages with search and type filters, a package page with its rollout dock and a rollout bar per version, the app catalog as tiles, and the import as three steps.',
            'Summary tiles: package count and publisher count.',
            'One card per package with name, publisher, type, number of versions, deployments, latest version and last update.',
            'Package types: winget, msi, exe, custom, config_file and archive_bundle (shown as color tags on the card).',
            'An icon for each package when one can be found.',
        ],
        'know' => [
            'Deleting a package also deletes its versions, uploaded files and related jobs. This is permanent.',
            'Creating a package does not deploy anything. A version is needed first.',
        ],
        'related' => [
            ['Jobs', 'admin.jobs'],
            ['Groups', 'admin.groups'],
            ['Devices', 'admin.devices'],
            ['Agent delivery', 'admin.agent'],
        ],
    ],

    'admin.packages.catalog' => [
        'purpose' => 'Common free apps (browsers, office and PDF, media, utilities, development, runtimes) that become a ready package with one click, and a search over every app in the public winget catalog.',
        'actions' => [
            '"Search all winget apps" searches the whole public winget catalog by name, publisher, id or tag; Add turns a result into a winget package.',
            '"Update now" downloads the winget catalog at once; otherwise the server updates it once a day.',
            'Search or pick a category to find an app.',
            'Add creates a winget package: install for the whole PC, a check that it is installed where one is known, uninstall through winget. Then open the package to deploy it to devices or groups.',
            '"Another app from winget" adds any winget package id, for the whole PC or only the signed-in user.',
        ],
        'sees' => [
            'In Modern view: a shelf of your packages with search and type filters, a package page with its rollout dock and a rollout bar per version, the app catalog as tiles, and the import as three steps.',
            'One card per app with its publisher, category, a short description and its winget id.',
            '"In your packages: open" when the app is already a package; nothing is added twice.',
            'Search results: name, winget id and latest version, up to 50 at a time. Under the search box: how many apps the catalog lists and when it was updated.',
        ],
        'know' => [
            'Each PC downloads the app from the vendor through winget, so the PCs need internet access and App Installer (included in Windows 10 and 11). Without internet use Import from URL instead.',
            'The package installs the newest version each time it runs. Adding an app accepts the vendor\'s license for your organization.',
            'Paid apps found by the search (for example Microsoft 365 or Adobe Creative Cloud) install the same way; people then sign in with an account that has a license your organization owns.',
            'Servers without internet access: turn the search off with DMS_WINGET_INDEX_ENABLED=false.',
            'Organizations can add their own entries in config/app_catalog_local.php.',
        ],
        'related' => [
            ['Packages', 'admin.packages'],
            ['Import from URL', 'admin.packages.import.form'],
            ['Groups', 'admin.groups'],
        ],
    ],

    'admin.packages.import.form' => [
        'purpose' => 'Turn an installer download link into a package. DMS downloads the MSI or EXE onto this server, hashes it, recognizes the installer type and suggests the silent switches.',
        'actions' => [
            'Paste the download URL and press "Download and check". The page updates by itself while the file downloads.',
            'Check the name, version and silent switches, optionally add a detection value, then press "Create package".',
            '"Discard the download" removes the downloaded file.',
        ],
        'sees' => [
            'In Modern view: a shelf of your packages with search and type filters, a package page with its rollout dock and a rollout bar per version, the app catalog as tiles, and the import as three steps.',
            'File name, size, SHA-256 and the recognized installer type: MSI, Inno Setup, NSIS, WiX Burn or Squirrel.',
            'Why a download could not be used, for example a ZIP archive, a page that is not an installer, or an address inside your network.',
        ],
        'know' => [
            'PCs download the file from this DMS server, not from the vendor: no vendor site has to be allowed on the PCs, and it works without internet access on the PCs.',
            'The package keeps exactly the file downloaded now. Use a link to a fixed version; to update, import the new version.',
            'Addresses inside your own network are refused, and the size limit of package files applies.',
        ],
        'related' => [
            ['Packages', 'admin.packages'],
            ['App catalog', 'admin.packages.catalog'],
        ],
    ],

    'admin.packages.show' => [
        'purpose' => 'One software package: its versions, where each one is installed, and how to add the next version.',
        'actions' => [
            'Add a version: the version number, the file (upload it with a progress bar, or paste a download link and press Get checksum), how it installs and uninstalls, and how DMS checks that it is installed. The fields start with the settings of the newest version.',
            'Install on PCs, under each version: choose One PC, A group or Every PC, pick the name, then press Install now. More options holds the priority, the wait between PCs, how long the download link is valid and the server address PCs download from.',
            'Delete version removes one version with its file. Delete package removes the whole package. PCs that have it get an uninstall job.',
        ],
        'sees' => [
            'In Modern view: a shelf of your packages with search and type filters, a package page with its rollout dock and a rollout bar per version, the app catalog as tiles, and the import as three steps.',
            'Tiles: the number of versions and of successful, failed and waiting installs.',
            'Versions: for each one its installer file, its silent switches or MSI options, how DMS checks it and how it is uninstalled.',
            'Install history: when, where (a PC or a group), what, the status and how many PCs succeeded, failed or are still waiting. Details opens the job.',
        ],
        'know' => [
            'The largest file this server accepts is shown under the file field. A larger file is refused before the upload starts: use a download link instead.',
            'A download link needs its SHA-256 checksum so PCs can verify the file.',
            'Every PC reaches every PC that DMS manages. Try one PC or a small group first.',
            'Extra settings as JSON, under Advanced, are only for settings the fields do not cover.',
        ],
        'related' => [
            ['Packages', 'admin.packages'],
            ['Jobs', 'admin.jobs'],
            ['Groups', 'admin.groups'],
            ['Devices', 'admin.devices'],
        ],
    ],

    'admin.policies' => [
        'purpose' => 'Create policies and manage the ones you have made. A policy holds versions of rules that devices apply and can remove again.',
        'actions' => [
            'Your policies comes first. Search it, or use the All, Active, Draft and Disabled buttons to narrow the list.',
            'New policy jumps to Create Policy. Pick a preset card (filter them by area or search them) or Start blank; the card fills in the name, slug and category, and Create opens the new policy with the preset\'s rule already filled in, ready to choose where it goes and publish.',
            'Create Policy needs a name, slug and category. Use Create to save it.',
            'Open shows the policy page where you edit it and publish versions.',
            'The bin button deletes a policy after confirmation.',
            'The Policy Catalog link opens the preset library.',
            'A policy with the "Privileged (runs as SYSTEM)" badge has a version that can run a free-form command on devices. It cannot be sent to a device until an administrator with the privileged execution permission confirms it with their own password on the policy page.',
        ],
        'sees' => [
            'In Modern view: rule cards with a state lamp, the rule type, reach (groups, PCs, versions) and last pushed; on a policy, a hero with priority and reach, a section bar and a version rail; on categories, inline Add, Rename and Delete.',
            'Totals over all your policies: how many there are, how many are active, assigned and privileged.',
            'One row per policy with name, status, category, number of versions, what it is assigned to (groups and PCs, or Not assigned yet) and last update.',
            'The preset gallery: each card says what it does and whether it is for groups, PCs or both. The selected preset also says whether removing the policy sets the PCs back.',
        ],
        'know' => [
            'Delete versions first. A policy that still has versions cannot be deleted.',
            'Creating a policy does not apply it to any device. Publish a version and assign it to a device or group.',
            'Test a new policy on a pilot group before the whole fleet.',
            'Rules that run commands (command rules, scheduled task commands, script steps, removal commands) are privileged unless the command is exactly a built-in preset. Writing them needs the policies.privileged_execute permission.',
        ],
        'related' => [
            ['Policy catalog', 'admin.catalog'],
            ['Policy categories', 'admin.policy-categories'],
            ['Groups', 'admin.groups'],
            ['Devices', 'admin.devices'],
        ],
    ],

    'admin.policies.show' => [
        'purpose' => 'One policy. Edit its settings, publish new versions and assign versions to devices or groups.',
        'actions' => [
            'Save Policy Changes updates the name and other policy settings.',
            'Priority: when two DMS policies on one PC set the same registry value differently, the higher priority wins. Changing it sends the policy to its PCs again.',
            'Publish New Version creates a version. Choose a catalog preset (Use Preset or Apply Catalog) or write the apply and remove rules by hand with custom mode.',
            'Assignment Target Type and Target let you assign the version right away. Tick "Assign now and queue apply_policy job" to send it to the device.',
            'Built-in helpers cover Windows DNS server, NTP and timezone, WSUS source and update window, Windows IP assignment, reboot limits, exclusions and a scheduled task builder.',
            'Save Version Changes edits an existing version. Delete Version removes it.',
            'Add Assignment and Remove manage which devices or groups a version applies to.',
            'Add Assignment can target an OU (every PC in it or below, through a group DMS keeps), the people of a directory group or one person. A version for people may only contain per-user (HKCU) registry rules; it reaches them on every managed PC they sign in to.',
            'Delete (top) removes the policy after confirmation.',
            'A privileged version shows its commands (secrets masked), its approval status and these buttons: Confirm and allow (policies.privileged_execute, with a reason and your own password; the author may do it and the version can be sent at once), Reject, and Cancel queued jobs and revoke approval (emergency stop, policies.privileged_execute).',
            'A privileged version assigned to many devices needs "I confirm this wide scope" on the assignment form.',
        ],
        'sees' => [
            'In Modern view: rule cards with a state lamp, the rule type, reach (groups, PCs, versions) and last pushed; on a policy, a hero with priority and reach, a section bar and a version rail; on categories, inline Add, Rename and Delete.',
            'Summary tiles such as the category.',
            'Each version with its number, status, apply and remove details and its assignments.',
            'Remove mode: Auto (generated), JSON, or Command. This decides how the policy is undone.',
            'Messages "No assignments yet." when a version is not assigned.',
        ],
        'know' => [
            'Versions must be deleted before the policy can be deleted.',
            'Use policies that define both apply and remove steps so you can roll back.',
            'Validate JSON and commands before assigning widely. Start with a pilot group.',
            'Network, DNS and update policies change real machines. A wrong value can cut a device off the network.',
            'The confirmation is bound to the exact content: any edit cancels it and you confirm again. It expires if the version is not sent within the configured days (default 7).',
            'The dashboard, the audit log and the job pages mask passwords and tokens in command text; the device still receives the real command.',
        ],
        'related' => [
            ['Policies', 'admin.policies'],
            ['Policy catalog', 'admin.catalog'],
            ['Policy categories', 'admin.policy-categories'],
            ['Jobs', 'admin.jobs'],
        ],
    ],

    'admin.catalog' => [
        'purpose' => 'The library of reusable policy presets. Build a preset once and reuse it when you publish policy versions.',
        'actions' => [
            'Create Preset: set label, policy name, slug, category, description, what it applies to (device and group, device only, group only) and the rule type with the Apply Rule JSON. Use sample fills an example.',
            'Remove Behavior: Remove Mode auto, json or command, with its own remove rule type.',
            'Search the preset list to find one quickly.',
            'Edit opens a card for changes. Save Changes stores them.',
            'Delete removes a preset.',
            'Back to Policies returns to the policy list.',
        ],
        'sees' => [
            'In Modern view: rule cards with a state lamp, the rule type, reach (groups, PCs, versions) and last pushed; on a policy, a hero with priority and reach, a section bar and a version rail; on categories, inline Add, Rename and Delete.',
            'Catalog Presets: both default and custom presets.',
            'Each card shows label, category, rule type, description, what it applies to and the remove mode and type.',
            'Message "No catalog presets found." when the search has no match.',
        ],
        'know' => [
            'A preset is a template only. It does nothing on a device until used in a published policy version.',
            'Check the rule JSON before saving. A bad rule will fail on devices.',
            'Default presets ship with DMS. Changing the catalog affects what is offered, not versions already published.',
            'A preset whose command text is not exactly the shipped text is privileged: saving it needs the policies.privileged_execute permission, and versions made from it must be confirmed with your own password before they are sent.',
        ],
        'related' => [
            ['Policies', 'admin.policies'],
            ['Policy categories', 'admin.policy-categories'],
            ['Jobs', 'admin.jobs'],
        ],
    ],

    'admin.policy-categories' => [
        'purpose' => 'Manage the category paths that policies and catalog presets are filed under.',
        'actions' => [
            'Add Category creates a path such as security/device_control or operations/update_management.',
            'Rename category changes the name, with a New Name field and Rename button.',
            'Delete or replace category removes a category. Pick a Replace With value when it is still in use.',
            'Back to Policies returns to the policy list.',
        ],
        'sees' => [
            'In Modern view: rule cards with a state lamp, the rule type, reach (groups, PCs, versions) and last pushed; on a policy, a hero with priority and reach, a section bar and a version rail; on categories, inline Add, Rename and Delete.',
            'Category Directory with one row per category.',
            'Usage badges for policies and presets. The color goes from gray (not used) through green (little use) to amber (5 or more uses).',
            'A hint that explains usage before you rename or delete.',
        ],
        'know' => [
            'Categories are shared by policies and catalog presets. Keep names stable.',
            'If a category is in use, choose a replacement. Deleting without replacement is only for unused categories.',
            'Renaming updates the policies and presets that use it.',
        ],
        'related' => [
            ['Policies', 'admin.policies'],
            ['Policy catalog', 'admin.catalog'],
        ],
    ],

    'admin.agent' => [
        'purpose' => 'Agent Delivery. Build or upload the Windows agent, choose the active release and push updates to devices.',
        'actions' => [
            'The agent backend runs as its own service on the server and restarts by itself; this page shows whether it answers.',
            'Run Connectivity Test checks from the server that the agent endpoints can be reached.',
            'Build and Register (Auto Build Agent) compiles the agent on this server. Choose version, runtime and whether to activate it after the build.',
            'Upload Release stores an installer file with version, platform and notes.',
            'Queue Agent Update pushes a release to all devices, a group or one device. Advanced options set stagger, expiry, priority and allow downgrade.',
            'Make Active selects the release new installs use. Delete removes a release after confirmation.',
        ],
        'sees' => [
            'In Modern view: you see jobs on a timeline, an updates readiness board, rollout rings, a release shelf for agents, and a Dispatch or Schedule button that opens the form as a side sheet.',
            'Agent Backend Server status: not configured, running or not running, with host, port and start command.',
            'Agent Releases table: version, file, size, status (Active or Inactive), whether the build is signed (and by which certificate thumbprint) and actions.',
            'Generated Installer Bundle: script URL, download URL, one-liner and CMD script with an expiry time.',
            'Latest Build Output and the Connectivity Report with status and latency.',
        ],
        'know' => [
            'Keep one stable active release for production.',
            'Agents built here are signed with the code-signing certificate of this server when a signer is available (Settings, Certificates and trust, Agent code signing). An unsigned build is marked Unsigned.',
            'An installer cannot be built while the server has no agent trust root: a red warning explains it and links to Settings, Certificates and trust, where a platform administrator creates the root.',
            'Over HTTPS the command trusts only the certificate authority of this server, so a new PC needs nothing installed. The address in the command must be in the server certificate; if it is not, a red warning names it.',
            'Auto build runs on the Laravel server and needs the .NET 8 SDK and PowerShell. Do not close the tab while it builds.',
            'Downgrade is not supported below version 1.7.0, because the device loses its protected key.',
            'After queueing an update, check the Jobs page and the Agent and Build values in Devices.',
        ],
        'related' => [
            ['Enroll devices', 'admin.enroll-devices'],
            ['Devices', 'admin.devices'],
            ['Jobs', 'admin.jobs'],
            ['Groups', 'admin.groups'],
        ],
    ],

    'admin.audit' => [
        'purpose' => 'The audit log. It is an append-only record of who did what, kept for investigation and compliance.',
        'actions' => [
            'Read the list from newest to oldest.',
            'Use the paging links under the table to go to older entries.',
            'Press Show details on a row to see the IP address and what changed (before and after). Secrets are never shown. A date that is not valid is reported above the table.',
        ],
        'sees' => [
            'Columns: # (entry number), Action, Entity (type and ID), Actor User, Actor Device and When.',
            'Actor User is filled when an administrator did the action. Actor Device is filled when a device did it.',
        ],
        'know' => [
            'Entries cannot be edited or removed from this page.',
            'IDs are shown as stored. Use them to find the matching device, user or job.',
        ],
        'related' => [
            ['Overview', 'admin.dashboard'],
            ['Devices', 'admin.devices'],
            ['Jobs', 'admin.jobs'],
        ],
    ],

    'admin.docs' => [
        'purpose' => 'The operator handbook. It describes the modules, daily tasks, runbooks and recent interface changes.',
        'actions' => [
            'Use the section links at the top to jump to Quick Start, Capabilities, Intelligence Guide, Workstation Protection, Feature Guide, Admin Functions, API Reference, Security and Ops, Troubleshooting, Runbooks and the UI Update Log.',
            'Read the Admin Function Map for what each page is for.',
            'Watch a video tutorial: pick one in the list next to the player under Video tutorials. Open this page goes to the page the video covers.',
            'In the Modern view, press / or Ctrl+K to search every section, and use the contents on the left or Previous and Next to move between sections.',
        ],
        'sees' => [
            'Quick Start steps for the backend and the agent.',
            'Video tutorials: 45 narrated tours (two to four minutes each), one per menu page, grouped like the menu.',
            'Guides for Endpoint Intelligence and Workstation Protection (DMS Freeze), with permissions and safe operation notes.',
            'An Agent lifecycle section, API reference and troubleshooting notes.',
            'The UI Update Log with a last update date.',
        ],
        'know' => [
            'The page is read only.',
            'The videos are not in the code because they are large. The server administrator copies the MP4 files into storage/app/tutorials (on a Docker install, the shared folder of the install, for example /opt/dms/shared/storage/app/tutorials). Until then the section says how. The help panel of a page links to its video when the file is there.',
            'DMS Native Protection is experimental: on one physical Windows 11 Pro PC the convert install, freeze (changes are gone after a restart), maintenance (a program installed in the window stays) and recovery boot work. Uninstall and Install from image on hardware are not tested yet. Treat first deployments as pilots.',
            'Start with Getting started at the top of this page: install the server, enroll a PC, first policy.',
        ],
        'related' => [
            ['Overview', 'admin.dashboard'],
            ['Audit logs', 'admin.audit'],
        ],
    ],

    'admin.notes' => [
        'purpose' => 'Shared admin notes for handovers, deployment reminders and incident context.',
        'actions' => [
            'Create Note: enter a title and body, optionally tick "Pin this note", then Save Note.',
            'Search filters the Notes Board. Clear removes the filter.',
            'Edit opens a small form on the note. Update saves the changes.',
            'Delete removes a note after confirmation.',
            'In Modern view the notes are a glass notebook lying on the desk: the contents on the left page, the open note on the right page, pinned notes as tabs on the edge. Write on the page itself, save with Save changes, start a fresh page with New page, and Tear out this page deletes it after asking.',
        ],
        'sees' => [
            'Notes Board with each note, its author and last update time.',
            'Pinned notes are marked "Pinned" and highlighted in amber.',
            'A count such as "Showing 10 / 24".',
        ],
        'know' => [
            'Notes are visible to other administrators who can open this page.',
            'Do not store passwords or tokens in notes.',
            'Use pinned notes for priority instructions.',
        ],
        'related' => [
            ['Docs', 'admin.docs'],
            ['Audit logs', 'admin.audit'],
        ],
    ],

    'admin.security-hardening' => [
        'purpose' => 'A read-only check of runtime security controls, environment flags and job health. It reports status and does not change any setting.',
        'actions' => [
            'Open Security Settings goes to the settings page where controls can be changed.',
            'Read each control in the Checklist and follow the advice for any warning.',
        ],
        'sees' => [
            'In Modern view: the gate track, apps waiting for approval, policy readiness rings, the PC wall (Application control); the GPO shelf, the change journal and the per-PC layer stack (Group Policy); the control list (Security hardening).',
            'Summary tiles with open warnings, critical and high counts, and warning pressure as a percentage.',
            'The time of the last check. The target is to keep warnings under 10 percent.',
            'Hardening Radar with three groups: Command Integrity (signed envelopes, replay checks, hash policy), Operational Containment (kill switch, retries, rollout limits) and Environment Posture (HTTPS, debug, session cookie, environment profile).',
            'Checklist with the number of controls.',
        ],
        'know' => [
            'Only a super administrator can open this page.',
            'The page only reads. Fix warnings in Settings or in the server .env file.',
        ],
        'related' => [
            ['Settings', 'admin.settings'],
            ['Audit logs', 'admin.audit'],
            ['Overview', 'admin.dashboard'],
        ],
    ],

];
