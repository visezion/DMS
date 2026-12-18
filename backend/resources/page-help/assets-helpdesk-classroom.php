<?php

return [
    'admin.assets' => [
        'purpose' => 'A summary of the devices that report inventory to DMS and the software installed on them. It is the starting page of Asset management.',
        'actions' => [
            'The tabs at the top open Hardware inventory, Software inventory and Client management. Users with the View assets permission also see Asset register, Software licenses, Replacement planning and Reports.',
            'Open Client Management, Open Hardware Inventory, Open Software Inventory and Review Install Counts jump to those pages.',
            'Open Health and Open Risk (Endpoint Intelligence box) show the health and risk pages. The box is only shown when endpoint intelligence is enabled.',
            'Software Packages, Jobs & Deployment Queue and Devices open the matching pages so you can assign software or deploy updates.',
            'Each kind of inventory is a drawer: click one to pull it open, or use Open all drawers.',
        ],
        'sees' => [
            'Modern view: tags on a shelf (register), a product sheet with history (asset), a license wallet, spec plates (hardware), a seat rail per program and a usage timeline (Software usage).',
            'Four counters: Tracked Devices (active and inactive), Hardware Snapshots (and how many were updated in the last 7 days), Software Installations (with titles and unmanaged titles) and Deployment Linked Assets.',
            'Health Data Age, Risk Data Age and Findings Data Age: how old the latest health, risk and finding data is. Old data means the numbers on other pages may be out of date.',
            'Asset register card (only with the View assets permission): total assets, how many are managed from inventory and how many are unmanaged.',
            'Top Software table: installations, number of devices and a Catalog Status badge. Green Managed means the title is in the package catalog. Amber Unmanaged means it is not.',
        ],
        'know' => [
            'This page needs the View devices permission. It only reads data; nothing here changes a device.',
            'Install counts are a basis for comparing with purchased licenses by hand. License comparison itself is on the Software licenses tab.',
        ],
        'related' => [['Hardware inventory', 'admin.assets.hardware'], ['Software inventory', 'admin.assets.software'], ['Client management', 'admin.assets.clients'], ['Asset register', 'admin.assets.register']],
    ],

    'admin.assets.hardware' => [
        'purpose' => 'Shows the CPU, memory and disk capacity each device last reported, so you can compare machines before upgrades or replacements.',
        'actions' => [
            'Search box: filter by host name, serial number or operating system, then press Search.',
            'Open Device: opens the device detail page for that machine.',
            'The tabs at the top switch to the other asset pages.',
        ],
        'sees' => [
            'Modern view: tags on a shelf (register), a product sheet with history (asset), a license wallet, spec plates (hardware), a seat rail per program and a usage timeline (Software usage).',
            'Client column: host name, operating system, serial number and a status badge (green online, amber pending, gray anything else).',
            'CPU: model and core count, or "Not reported" when the device sent nothing.',
            'Memory: total physical memory. Storage: number of disks and total capacity.',
            'Snapshot: when the last hardware inventory arrived, or "No hardware snapshot" if none. It also shows when the device was last seen.',
        ],
        'know' => [
            'Values come from the agent inventory on each device. A device that has not reported yet shows blanks, not guesses.',
            'Needs the View devices permission. The page is read-only.',
        ],
        'related' => [['Asset overview', 'admin.assets'], ['Software inventory', 'admin.assets.software'], ['Client management', 'admin.assets.clients'], ['Devices', 'admin.devices']],
    ],

    'admin.assets.software' => [
        'purpose' => 'Shows the software that devices report as installed and which of it is managed through the DMS package catalog.',
        'actions' => [
            'Search box: filter by software name, publisher or version, then press Search.',
            'Open Device (in the footprint table): opens the device detail page.',
            'The tabs at the top switch to the other asset pages.',
        ],
        'sees' => [
            'Four counters: Software Titles, Total Installations, Reporting Devices and Unmanaged Titles.',
            'Software Installation Counts table: name with up to three versions, publisher, installations, devices and a Catalog badge (green Managed, amber Unmanaged).',
            'Unmanaged Software Signals: amber boxes for titles that are not in the package catalog, with install and device counts.',
            'Clients with Highest Software Footprint: devices with the most installed titles and the time of their inventory snapshot.',
        ],
        'know' => [
            'Unmanaged means only "not in the DMS package catalog". It does not mean the software is forbidden or unlicensed.',
            'Install counts are for manual license comparison. Use the Software licenses tab for seat and expiry tracking.',
            'Needs the View devices permission. The page is read-only.',
        ],
        'related' => [['Asset overview', 'admin.assets'], ['Hardware inventory', 'admin.assets.hardware'], ['Software licenses', 'admin.assets.licences'], ['Packages', 'admin.packages']],
    ],

    'admin.assets.clients' => [
        'purpose' => 'Lists every client device with its state, software count and last deployment, with shortcuts to assign software or deploy updates.',
        'actions' => [
            'Search box: filter by host name, serial number or operating system.',
            'Device: opens the device detail page.',
            'Assign Software: opens the Packages page.',
            'Deploy Updates: opens the Jobs page.',
        ],
        'sees' => [
            'Counters: Matched Clients, Active and Inactive.',
            'Client column: host name, OS and version, agent version and serial number.',
            'State: green Active or amber Inactive, when the device was last seen and when its inventory was last updated.',
            'Software: number of installed titles. Last Deployment: type, status and time of the most recent deployment, or "No deployment activity".',
        ],
        'know' => [
            'The Assign Software and Deploy Updates buttons only open other pages. Nothing is deployed from here.',
            'Needs the View devices permission.',
        ],
        'related' => [['Asset overview', 'admin.assets'], ['Hardware inventory', 'admin.assets.hardware'], ['Packages', 'admin.packages'], ['Jobs', 'admin.jobs']],
    ],

    'admin.assets.register' => [
        'purpose' => 'The asset register: every device and piece of equipment with tag, owner, location, purchase and warranty data. Managed computers appear by themselves from the agent inventory.',
        'actions' => [
            'Filter: search by tag, name, serial, model, person or room, and limit by Status and Kind.',
            'Add asset and Import CSV (only with the Manage assets permission): add equipment by hand, or load many rows from a file.',
            'Sync from inventory (only with the Manage assets permission): creates an asset for every enrolled device that has none yet.',
            'Export CSV: downloads the register as a CSV file.',
            'Print labels: opens a printable sheet of barcode labels in a new tab, for the current status filter.',
            'Click a tag to open the asset record.',
        ],
        'sees' => [
            'Modern view: tags on a shelf (register), a product sheet with history (asset), a license wallet, spec plates (hardware), a seat rail per program and a usage timeline (Software usage).',
            'Columns: Tag, Name, Kind, Model, Serial, Status, Assigned to, Location, Warranty ends.',
            'A sky "managed" badge next to the name means the asset is linked to an enrolled device.',
            'Status badge: green Deployed, amber In repair, gray Retired or Disposed, blue In stock.',
        ],
        'know' => [
            'Viewing, export and labels need the View assets permission. Adding, editing, import and sync need the Manage assets permission.',
            'Warranty dates are typed in or imported. DMS does not look them up from manufacturers.',
        ],
        'related' => [['Software licenses', 'admin.assets.licences'], ['Replacement planning', 'admin.assets.planning'], ['Asset reports', 'admin.assets.reports'], ['Asset overview', 'admin.assets']],
    ],

    'admin.assets.register.create' => [
        'purpose' => 'Register one piece of equipment that has no agent, such as a monitor, printer, projector or network device.',
        'actions' => [
            'Fill in Identity (asset tag, name, kind, manufacturer, model, serial, status, condition). Leave the asset tag empty to get the suggested next tag.',
            'Owner and location: assign to a person from the directory or type free text, then site, building and room.',
            'Purchase and warranty: supplier, purchase date, cost, currency, invoice reference, warranty end and provider.',
            'Save creates the asset. Cancel returns to the register.',
        ],
        'sees' => [
            'Status choices: In stock, Deployed, In repair, Retired, Disposed.',
            'Kind choices: Computer, Server, Monitor, Printer, Projector, Network equipment, Phone or tablet, Peripheral, Other.',
            'Condition choices: New, Good, Fair, Poor, Broken (optional).',
        ],
        'know' => [
            'Needs the Manage assets permission.',
            'Warranty dates are entered by hand. DMS does not look them up on manufacturer websites.',
            'Computers with an agent do not need to be added here; they appear in the register by themselves.',
        ],
        'related' => [['Asset register', 'admin.assets.register'], ['Import CSV', 'admin.assets.register.import']],
    ],

    'admin.assets.register.edit' => [
        'purpose' => 'Change the details of an existing asset.',
        'actions' => [
            'Edit identity, owner and location, purchase and warranty data and notes, then press Save.',
            'Cancel returns to the asset record.',
            'Changing the status, assignment or location is written to the asset history.',
        ],
        'sees' => [
            'The same fields as the Add asset form, filled with the current values. The asset tag cannot be edited here.',
            'Fields of a managed computer that the agent reports (such as CPU, RAM and disk) are filled in automatically from inventory.',
        ],
        'know' => [
            'Needs the Manage assets permission.',
            'History entries are append-only. Saving a change adds entries; it never rewrites old ones.',
        ],
        'related' => [['Asset register', 'admin.assets.register'], ['Replacement planning', 'admin.assets.planning']],
    ],

    'admin.assets.register.import' => [
        'purpose' => 'Load or update many assets from a CSV file. You see a preview first and nothing is saved until you confirm.',
        'actions' => [
            'Choose a CSV file (up to 2 MB) and press Preview.',
            'Download current register as a template: gives you a CSV with the correct columns.',
            'Import N row(s): appears under the preview and saves the rows.',
        ],
        'sees' => [
            'The list of expected columns and the allowed status values (in_stock, deployed, in_repair, retired, disposed). Dates look like 2025-09-30.',
            'Preview summary: how many rows will be created and how many updated, then a table of the first 100 rows with Line, Action, Tag, Name, Serial and Status.',
            'Red messages list rows or problems found in the file.',
            'For a row that updates an asset, the Changes column shows each field that changes, as old value to new value. An empty cell keeps the stored value.',
        ],
        'know' => [
            'Rows are matched by asset tag, otherwise by serial number. A match updates that asset; any other row creates a new one.',
            'There is a maximum number of rows per file; the limit is shown next to the file field.',
            'Needs the Manage assets permission.',
        ],
        'related' => [['Asset register', 'admin.assets.register']],
    ],

    'admin.assets.register.show' => [
        'purpose' => 'The full record of one asset: what it is, who has it, where it is, what it cost and everything that happened to it.',
        'actions' => [
            'Print label: opens a printable barcode label for this asset in a new tab.',
            'Edit (only with the Manage assets permission): opens the edit form.',
            'Record repair or maintenance (Manage assets permission): choose Repair, Maintenance or Note, an outcome and a summary, then Add to history. "Repair started" sets the status to In repair; "Repair completed" puts it back in service.',
            'Retire (Manage assets permission): mark the asset Retired (kept) or Disposed, with an optional disposal method and note. It is hidden once the asset is retired or disposed.',
            'New ticket for this asset (needs the Work on tickets permission): opens a helpdesk ticket linked to the asset.',
        ],
        'sees' => [
            'Modern view: tags on a shelf (register), a product sheet with history (asset), a license wallet, spec plates (hardware), a seat rail per program and a usage timeline (Software usage).',
            'Details: status and condition, kind, make and model, serial, assigned person, location, purchase and warranty.',
            'Managed device box: the linked device, and CPU, RAM, disk, OS, BIOS and MAC addresses that the agent reported, with the time of the last inventory.',
            'Tickets: helpdesk tickets linked to this asset and their status.',
            'History: dated entries with a colored type badge (created, inventory, assigned, moved, status, repair, maintenance, retired, disposed) and who did it.',
        ],
        'know' => [
            'History is append-only: entries cannot be edited or deleted.',
            'Seeing this needs the View assets permission; changes need the Manage assets permission.',
        ],
        'related' => [['Asset register', 'admin.assets.register'], ['Replacement planning', 'admin.assets.planning'], ['Tickets', 'admin.helpdesk.index']],
    ],

    'admin.assets.licences' => [
        'purpose' => 'Compares how many devices have a piece of software installed with the license seats you own, and tracks license expiry.',
        'actions' => [
            'Add a license (Manage assets permission): name, publisher, a text that the installed title must contain, seats, expiry, supplier, key, cost and invoice reference.',
            'Edit (per row): change the license, enter a new key, or tick Remove the stored key. An empty key field keeps the stored key.',
            'Delete (per row): removes the license record.',
        ],
        'sees' => [
            'Modern view: tags on a shelf (register), a product sheet with history (asset), a license wallet, spec plates (hardware), a seat rail per program and a usage timeline (Software usage).',
            'License compliance table: Software, the match text, Installed (devices), Seats, Expires, Key (only the last four characters) and State.',
            'State badges: compliant (green), more installs than seats (red, with the excess), expired (red), expiring soon (amber).',
            'Installed software: the most installed titles with publisher, device count and versions, taken from agent inventory.',
        ],
        'know' => [
            'Installs are counted once per device. A license matches any installed title that contains its match text.',
            'License keys are stored encrypted and are never shown in full again.',
            'Viewing needs the View assets permission. Adding, editing and deleting need the Manage assets permission.',
        ],
        'related' => [['Software inventory', 'admin.assets.software'], ['Asset reports', 'admin.assets.reports'], ['Asset register', 'admin.assets.register']],
    ],

    'admin.assets.planning' => [
        'purpose' => 'Lists computers that meet replacement thresholds you set, such as age, warranty end, low RAM or low disk.',
        'actions' => [
            'Set thresholds: Older than (years), Warranty ends within (days), Less RAM than (GB), Less disk than (GB), License expiry warning (days), and Flag warranties that already ended.',
            'Save thresholds stores the rules. Without the Manage assets permission the form is replaced by a note.',
            'Click an asset tag in the candidates table to open its record.',
        ],
        'sees' => [
            'Candidates: asset, assigned person and the reasons it was flagged.',
            'Cannot be judged yet: assets missing the data a rule needs (for example no purchase date), with the missing items listed.',
            'An empty candidates list means no threshold is set or no computer meets the ones set.',
        ],
        'know' => [
            'DMS ships with no thresholds. A rule you leave empty is not applied.',
            'Assets without the needed data are listed as unknown. DMS does not guess values.',
            'Viewing needs the View assets permission. Changing thresholds needs the Manage assets permission.',
        ],
        'related' => [['Asset register', 'admin.assets.register'], ['Asset reports', 'admin.assets.reports'], ['Software licenses', 'admin.assets.licences']],
    ],

    'admin.assets.reports' => [
        'purpose' => 'Counts calculated from the asset register and agent inventory, for audits and budgeting.',
        'actions' => [
            'Open licenses: jumps to the Software licenses page.',
            'There are no filters or forms. The page only reads data.',
            'In the Modern view, hover a sheet to lift it; Open register and Open licenses go to the details, and Print the desk prints every sheet.',
        ],
        'sees' => [
            'Top tiles: total assets with managed and unmanaged counts, then one tile per status.',
            'By kind: number of assets of each kind.',
            'By age (in service) and Warranty (in service): valid, expired and no end date recorded. Assets that are retired or disposed are not counted here.',
            'Software license compliance: how many licenses are compliant, over, expiring and expired.',
        ],
        'know' => [
            'Needs the View assets permission.',
            'Age and warranty figures depend on purchase and warranty dates being entered. Assets with no date show under "no end date recorded".',
        ],
        'related' => [['Asset register', 'admin.assets.register'], ['Software licenses', 'admin.assets.licences'], ['Replacement planning', 'admin.assets.planning']],
    ],

    'admin.helpdesk.index' => [
        'purpose' => 'One queue for all tickets: incidents, service requests, changes and maintenance, with SLA due times.',
        'actions' => [
            'Filter by search text (reference such as TKT-00012, subject, requester), Status, Priority, Type and Assigned (anyone, me, unassigned), then press Filter.',
            'The Status filter also offers Open (new, open, waiting), SLA breached and All.',
            'New ticket (needs the Work on tickets permission): opens the create form.',
            'Click a ticket reference to open it.',
        ],
        'sees' => [
            'Columns: Ticket, Subject, Type, Priority, Status, Assigned, Resolve by.',
            'A small "x3" after a subject means the same event happened that many times and was added to one ticket.',
            'Priority badge colors: red Critical, orange High, blue Medium, gray Low.',
            'Resolve by: the due time, a red "breached" badge if it has passed, or "no target" if no SLA target is set for that priority.',
        ],
        'know' => [
            'Tickets come from this page, from the request form, and automatically from critical protection, security and patch events when that is enabled in Settings.',
            'Needs the View help desk permission.',
        ],
        'related' => [['Knowledge base', 'admin.helpdesk.kb'], ['Helpdesk reports', 'admin.helpdesk.reports'], ['Helpdesk settings', 'admin.helpdesk.settings'], ['New ticket', 'admin.helpdesk.create']],
    ],

    'admin.helpdesk.create' => [
        'purpose' => 'Open a ticket by hand, optionally linked to a device or an asset so the technician sees its health.',
        'actions' => [
            'Fill in Subject, Type, Priority, Requester (a directory person or an e-mail address), Category, Device, Asset, Team and Description.',
            'Assign to: choose a technician. Without the Manage help desk permission you can only assign to yourself.',
            'Create ticket saves it. Cancel returns to the queue.',
        ],
        'sees' => [
            'Types: Incident, Service request, Change, Maintenance. Priorities: Low, Medium, High, Critical.',
            'Device and Asset take an id. When you arrive from a device or asset page the id is filled in and the name is shown beside it.',
        ],
        'know' => [
            'Needs the Work on tickets permission.',
            'The requester must be a person from the directory or a valid e-mail address. Anything else is refused with a message under the field.',
            'A Change ticket also opens an approval request. Work on it can start only after a person with the Manage help desk permission approves it by confirming with their password.',
            'SLA due times are set from the Settings page when the ticket is created.',
        ],
        'related' => [['Tickets', 'admin.helpdesk.index'], ['Asset register', 'admin.assets.register'], ['Helpdesk settings', 'admin.helpdesk.settings']],
    ],

    'admin.helpdesk.show' => [
        'purpose' => 'Work on one ticket: read it, reply, change its status, assign it and link a device, asset, articles and files.',
        'actions' => [
            'Add comment: choose Internal note (team only) or Public reply (the requester may see it).',
            'Workflow box (the Work on tickets permission): Change status moves the ticket to an allowed next status with an optional note. Priority, Technician and Team can be saved. Only people with the Manage help desk permission can assign to others or change the team.',
            'Approve or Reject a change (the Manage help desk permission, pending approvals only).',
            'Device and asset: Update link sets the device id and asset id. The Go to list gives shortcuts to existing device pages.',
            'Knowledge base: Link an article, or remove a linked one. Attachments: Upload a file.',
            'Publish as my reply: appears on AI drafts after you have reviewed them.',
        ],
        'sees' => [
            'In Modern view: the ticket as a conversation, with public replies as light bubbles, internal notes as dashed bubbles, the SLA clocks on top and the reply bar at the bottom.',
            'Badges: priority, status, response SLA breached, resolution SLA breached and "happened N times".',
            'Requester, assigned person and team, and First response due and Resolution due times (marked breached when late).',
            'Conversation: internal notes in amber, public replies in gray, AI drafts labelled "AI draft, not sent".',
            'History: every step with time and who did it. Device box: host name, status, last seen, OS, agent, protection and health score.',
        ],
        'know' => [
            'Statuses are New, Open, Waiting for requester, Resolved, Closed and Canceled. Only certain moves are allowed, so the list shows only valid targets.',
            'A change ticket cannot be started or resolved until its approval is approved, and the requester cannot approve it. A rejected change is canceled.',
            'An AI assistant can only write drafts. Resolving, closing, canceling and approving always need a person.',
            'Attachments: PNG, JPEG, GIF, WebP, PDF or plain text, up to 5 MB. Viewing needs the View help desk permission; changes need the Work on tickets permission.',
        ],
        'related' => [['Tickets', 'admin.helpdesk.index'], ['Knowledge base', 'admin.helpdesk.kb'], ['Helpdesk settings', 'admin.helpdesk.settings']],
    ],

    'admin.helpdesk.kb' => [
        'purpose' => 'The knowledge base: step-by-step answers that technicians can link from tickets.',
        'actions' => [
            'Search by text.',
            'New article (needs the Manage knowledge base permission): opens the editor.',
            'Click an article title to read it.',
        ],
        'sees' => [
            'A list of articles with title and category.',
            'An amber "draft" badge marks an article that is not published.',
        ],
        'know' => [
            'Needs the View help desk permission to read. Writing, editing and deleting need the Manage knowledge base permission.',
            'Drafts are only visible to people who can edit articles.',
        ],
        'related' => [['Tickets', 'admin.helpdesk.index'], ['Helpdesk reports', 'admin.helpdesk.reports'], ['New article', 'admin.helpdesk.kb.create']],
    ],

    'admin.helpdesk.kb.create' => [
        'purpose' => 'Write a new knowledge base article in Markdown.',
        'actions' => [
            'Fill in Title, Category, Status (Draft or Published) and the article text.',
            'Save stores the article. Cancel returns to the list.',
        ],
        'sees' => [
            'Status Draft: only editors see the article. Status Published: everyone with the View help desk permission sees it.',
            'The article field accepts Markdown.',
        ],
        'know' => [
            'Needs the Manage knowledge base permission.',
            'Raw HTML is removed and only safe links are kept when the article is shown.',
        ],
        'related' => [['Knowledge base', 'admin.helpdesk.kb'], ['Tickets', 'admin.helpdesk.index']],
    ],

    'admin.helpdesk.kb.edit' => [
        'purpose' => 'Change an existing knowledge base article.',
        'actions' => [
            'Edit Title, Category, Status and the Markdown text, then press Save.',
            'Cancel returns to the list without saving.',
        ],
        'sees' => [
            'Status Draft hides the article from everyone who cannot edit; Published shows it to helpdesk users.',
            'The current text of the article in the Markdown box.',
        ],
        'know' => [
            'Needs the Manage knowledge base permission.',
            'Raw HTML is removed and only safe links are kept when the article is shown.',
        ],
        'related' => [['Knowledge base', 'admin.helpdesk.kb'], ['Tickets', 'admin.helpdesk.index']],
    ],

    'admin.helpdesk.kb.show' => [
        'purpose' => 'Read one knowledge base article.',
        'actions' => [
            'Edit (needs the Manage knowledge base permission): opens the editor.',
            'Delete (needs the Manage knowledge base permission): removes the article. Technicians can link articles to tickets from the ticket page.',
        ],
        'sees' => [
            'The article text, rendered from Markdown.',
            'The subtitle shows the last update date, and DRAFT if the article is not published.',
        ],
        'know' => [
            'A draft is only visible to technicians who can edit articles.',
            'Raw HTML in an article is removed and only safe links are kept.',
        ],
        'related' => [['Knowledge base', 'admin.helpdesk.kb'], ['Tickets', 'admin.helpdesk.index']],
    ],

    'admin.helpdesk.reports' => [
        'purpose' => 'Ticket counts and SLA results for a chosen period.',
        'actions' => [
            'Period: choose the last 7, 30, 90, 180 or 365 days, then press Show.',
            'There are no other controls. The page only reads data.',
        ],
        'sees' => [
            'Tiles: Open now, Created in period, Resolved in period, Mean time to resolve, Response SLA breached, Resolution SLA breached.',
            'By status (all time), Open by priority (with mean time to resolve) and Created in period by type, plus a count by source.',
            'By technician: open tickets, resolved in the period, mean time to resolve and resolution SLA breaches (all time).',
        ],
        'know' => [
            'Figures are computed from the tickets themselves. Times are calendar time. Nothing is compared with outside benchmarks.',
            'A ticket with no SLA target has no due time and cannot breach.',
            'Needs the View help desk permission.',
        ],
        'related' => [['Tickets', 'admin.helpdesk.index'], ['Helpdesk settings', 'admin.helpdesk.settings']],
    ],

    'admin.helpdesk.settings' => [
        'purpose' => 'Set SLA targets, choose which events open tickets automatically, and manage the secret link for the request form.',
        'actions' => [
            'SLA targets: enter first response and resolution minutes for each priority, then Save SLA targets. An empty field means no target.',
            'Automatic tickets: switch creation on or off, pick the sources (critical protection events, critical agent security events, patch failures) and the priority, then Save.',
            'Request form: tick Accept requests through the form. Tick Create a new link to replace the current link, then Save.',
        ],
        'sees' => [
            'A new request link appears once, in a green box, after you create it. Copy it then; it is not shown again.',
            'When a link exists, only the first characters of it are shown as a hint.',
        ],
        'know' => [
            'Needs the Manage help desk permission.',
            'SLA minutes are calendar time from ticket creation. There is no business-hours calendar.',
            'A repeat of the same event on the same device is added to the open ticket instead of creating another.',
            'DMS has no end-user sign-in. The request form is protected by the secret link, rate limiting and a hidden trap field. Creating a new link cancels the old one.',
        ],
        'related' => [['Tickets', 'admin.helpdesk.index'], ['Helpdesk reports', 'admin.helpdesk.reports']],
    ],

    'admin.classroom.index' => [
        'purpose' => 'Shows every room, which session is running in it and how many PCs are online.',
        'actions' => [
            'Open room: opens the live room console. A host can open a room only while one of their own sessions is running in it.',
            'My sessions: your own sessions. Open room is active only while the session is running.',
            'The tabs open Bookings, Rooms and PCs, Room profiles and Usage (these need the View rooms or Manage rooms permission).',
        ],
        'sees' => [
            'One card per room with building, site and seats. A session is anything you run in a room: a training, meeting, workshop, class or exam.',
            'Badge: green "session running" or "strict session running", gray "free".',
            'PCs online out of PCs in the room, the running session with its end time, or the next session.',
            'Suggestions (amber box, if any): hints only. Nothing is done automatically.',
        ],
        'know' => [
            'Permissions: View rooms to look, Host sessions in a room to operate a room during your own session, Manage rooms for everything.',
            'There is no participant page. Only a signed-in person can lock, message, sign out or end a session.',
        ],
        'related' => [['Bookings', 'admin.classroom.timetable'], ['Rooms and PCs', 'admin.classroom.rooms'], ['Room profiles', 'admin.classroom.profiles'], ['Usage', 'admin.classroom.usage']],
    ],

    'admin.classroom.room' => [
        'purpose' => 'Live view of one room with controls for the PCs in it during a session.',
        'actions' => [
            'Tick the PCs to act on. If none is ticked, the action applies to all PCs in the room.',
            'Lock screens, Unlock and Send message (type the text in the Message box).',
            'Sign users out and Restart or Shut down the selected PCs. Each asks you to confirm.',
            'End session (only while a session is running): removes restrictions, signs users out and resets the PCs, after confirmation.',
        ],
        'sees' => [
            'In Modern view: every PC of the room as a monitor tile that is lit when online, frosted with a padlock when locked and dark when offline, with the session ribbon and the controls bar.',
            'Header: the running session with its end time and an amber "strict mode" badge, or "No session is running".',
            'One card per PC: seat and host name, green online or red offline, who is signed in, Screen locked or Screen open, and the room profile.',
            'The cards refresh by themselves every 10 seconds while the page is visible.',
        ],
        'know' => [
            'Users without control rights see "You can look at this room but not control it". Hosts can control only while their own session runs; the Manage rooms permission can control any room at any time.',
            'Signing out loses unsaved work, so use it with care.',
            'This console never shows screen content.',
        ],
        'related' => [['Rooms now', 'admin.classroom.index'], ['Room profiles', 'admin.classroom.profiles'], ['Bookings', 'admin.classroom.timetable']],
    ],

    'admin.classroom.rooms' => [
        'purpose' => 'Define rooms and which PCs belong to each one.',
        'actions' => [
            'Edit a room (Manage rooms permission): name, building, site, seats, notes, and Save room.',
            'Add all PCs of a device group: fills the room from an existing group, for example the Protection group of that lab.',
            'Tick individual PCs and give each an optional seat label.',
            'Delete this room, and Add a room at the bottom.',
        ],
        'sees' => [
            'One section per room with a badge showing how many PCs it has.',
            'PCs already in another room appear grayed out and cannot be ticked.',
            'Without the Manage rooms permission you only see the PC count and the building and site.',
        ],
        'know' => [
            'A PC belongs to one room only.',
            'Changing rooms needs the Manage rooms permission. Viewing needs the View rooms or Manage rooms permission.',
        ],
        'related' => [['Rooms now', 'admin.classroom.index'], ['Bookings', 'admin.classroom.timetable'], ['Room profiles', 'admin.classroom.profiles']],
    ],

    'admin.classroom.profiles' => [
        'purpose' => 'Define room profiles: the limits applied to a room\'s PCs when a session starts and taken off when it ends.',
        'actions' => [
            'Edit a profile (Manage rooms permission): name, description, website limit, program limit, end-of-session action, check interval and options. Save profile stores it.',
            'Websites: no limits, block the listed sites, or only the listed sites open. Enter one site per line.',
            'Programs: no limits, close the listed programs, or close visible programs that are not listed. Enter file names, one per line.',
            'When the session ends: sign users out, restart, or do nothing. Options: block USB storage, close messaging apps, strict mode.',
            'Delete this profile, and Add a room profile at the bottom.',
        ],
        'sees' => [
            'Badges per profile: strict mode, web mode, program mode, USB blocked.',
            'An amber note listing what these controls can and cannot do.',
        ],
        'know' => [
            'Website lists use browser policy for Microsoft Edge and Google Chrome only, plus a hosts-file block. Other browsers, sites reached by IP address and other DNS-over-HTTPS programs are not covered.',
            'Program lists close programs every few seconds. They are a deterrent, not a security boundary. A local administrator can bypass them, so users should use standard accounts. Use Application control (Lockdown) for real blocking.',
            'Strict mode (for example for exams, assessments or certification tests) blocks USB storage, closes messaging apps, and turns off browser developer tools, private browsing, printing and clipboard history. Add a website allow list for the sites people need.',
        ],
        'related' => [['Bookings', 'admin.classroom.timetable'], ['Rooms and PCs', 'admin.classroom.rooms'], ['Rooms now', 'admin.classroom.index']],
    ],

    'admin.classroom.timetable' => [
        'purpose' => 'Schedule sessions by room and time. A session applies its room profile when it starts and removes it when it ends.',
        'actions' => [
            'Add a session (Manage rooms permission): title, session code, room, room profile, host, participant group, start time, length (5 to 720 minutes) and repeat (once, every day, every week, with an end date).',
            'Cancel this one (or End now for a running session) on a single occurrence under Coming up.',
            'Cancel series on a scheduled session removes the whole series.',
        ],
        'sees' => [
            'Coming up: each occurrence with room, time and a state badge (green when active) and an amber "strict" badge for strict profiles.',
            'Scheduled sessions: the series with session code, room, first start, length and repeat rule.',
            'Times are shown in the organization time zone (Settings, Organization). When none is set, your browser\'s time zone is used for the times you type and the times shown, and the zone is named on the page. Sessions are stored in UTC.',
        ],
        'know' => [
            'The host is a directory person who must be linked to a console account to host from the room console.',
            'Choosing "None" for the room profile means no restrictions are applied during that session.',
            'Adding, canceling and ending sessions needs the Manage rooms permission. Viewing needs the View rooms permission.',
        ],
        'related' => [['Rooms now', 'admin.classroom.index'], ['Rooms and PCs', 'admin.classroom.rooms'], ['Room profiles', 'admin.classroom.profiles'], ['Usage', 'admin.classroom.usage']],
    ],

    'admin.classroom.usage' => [
        'purpose' => 'Shows how busy each room was, based on the sign-ins that PCs reported while sessions were running.',
        'actions' => [
            'Days: choose 7, 14, 30 or 90 days. The page reloads when you change it.',
            'There are no other controls. The page only reads data.',
        ],
        'sees' => [
            'Table by room: number of PCs, sign-ins and, for each hour from 6 to 22, how many PCs were in use.',
            'Cell colors: gray zero, blue some use, green when 70 percent or more of the PCs were in use.',
            'Recent sessions: date, title, room, and how many users on how many PCs.',
        ],
        'know' => [
            'Sign-in records name users and are deleted after the retention period shown in the page description.',
            'Figures only reflect what PCs reported during sessions, not all use of a room.',
            'Needs the View rooms or Manage rooms permission.',
        ],
        'related' => [['Rooms now', 'admin.classroom.index'], ['Bookings', 'admin.classroom.timetable'], ['Rooms and PCs', 'admin.classroom.rooms']],
    ],
];
