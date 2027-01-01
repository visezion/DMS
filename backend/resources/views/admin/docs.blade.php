<x-admin-layout title="Documentation" heading="Project Documentation">
    @php
        $featureGuides = [
            [
                'title' => 'Overview Dashboard',
                'summary' => 'Use the dashboard as the first stop for fleet health, rollout risk, and security posture.',
                'paths' => ['/admin', '/admin/groups'],
                'works' => [
                    'The dashboard aggregates device state, job outcomes, security posture, and operational controls into one admin landing page.',
                    'It is meant to answer what changed, what is broken, and where you should drill in next.',
                    'The value of the dashboard is navigation: it should send you to Devices, Jobs, Policies, or Security Hardening to take action.',
                    'In Modern view the Overview is one board: areas and quick actions, server resources, what needs attention, the control graph, the fleet map with fleet health and a scope-by-group filter, security posture, scheduled power, job run activity, a Jobs / Health / Devices console and the live activity stream. Every number appears once and the board refreshes every minute; it changes nothing. The separate Command Center page was removed; its old address opens the Overview.',
                    'Around the DMS core of the Overview board, an orbit shows each managed PC as a dot on a slowly turning ring, sorted by device group. Point at a dot to see its name and group; select it to open the device.',
                    'In Modern view, Groups opens with the Fleet orbit: every PC around DMS, one sector per device group, lit while it is online. Select a PC to see its status, group, last check-in, operating system and agent version, or a group to see its PCs; Find a PC dims the others. It reads the states again every minute, and Fleet orbit on the Overview board opens it.',
                    'In Modern view, Getting started is a transit map: required steps are stations on the main route and optional steps branch off as side routes, and the line is lit up to the first required step that is not done. Select a station to open its step panel beside the map, with Go, Skip, Previous step and Next step.',
                    'Every page of the Modern view is black-and-white glass: only white and grays, with color kept for status marks (green for done or online, amber for a warning, red for a failure or offline). The organization\'s brand colors are used in the classic view, the sign-in page, e-mails and printed labels.',
                    'The Modern view now uses one liquid glass system: large-title pages, inset glass cards, capsule buttons, segmented tabs, glass form fields, inset-list tables and spring-opening menus on every page, even those without their own design.',
                    'Modern view (the Modern view button in the top bar) turns the dashboard into a desktop: the wallpaper chosen in Settings, Branding (a painting unless it is changed), the top bar as separate floating glass pieces (brand, page, clock, a long search, settings, language and account), a dock of white app icons on clear glass on the left (each opens its app\'s home screen; the name shows beside the icon you point at, or the dock opens with the names when Branding says so), a menu card beside the window that shows the open app\'s pages with their names, counts and the sub-pages of the open page (Branding can make it a slim column of icons, or one that opens on hover), and each page as one dark see-through glass window with a title bar (the page scrolls inside the window and never shows behind the top bar). Inside the window each menu group is its own app, with its own title style and menu place, all in the same clear white glass (no colors except small status dots): Devices has tabs across the top, Workstation Protection a centered switch, Software and updates an icon rail, Security its menu on the right, Automation a floating tab bar at the bottom, Rooms and network a row of tiles, and People and support, Records and help and Settings each their own sidebar; the title bar shows the app\'s icon and name. The numbers of a page are one status line, and moving between pages keeps the desktop and the window still while the content, the window title and the highlight in the dock and the app menu glide to their new place. A- and A+ in the title bar change the text size and the window button makes the window wider. The pages, forms, buttons and permissions are exactly the same as in the classic view. The view and the text size are kept in your browser; Classic view in the same place switches back.',
                    'In Modern view every app has its own home screen: Overview is a live board (areas and server resources on the left, a greeting with what is online and what needs attention, the control graph around the DMS core, the fleet map, a jobs, health and fleet console and the live activity stream), Devices a roster of glass cards, Rooms a seating plan and Network a topology map, Workstation Protection a status strip with gauge tiles, Security a radar with a live feed, Software an app store, Automation a flow canvas, People and support a contacts app and a message thread, Records a timeline and Settings a set of preference tiles. The classic sections stay below them.',
                    'In Modern view, Groups shows every group as an orbit: its PCs are dots on up to three slowly turning rings, lit while the PC is online, with the number of PCs in the middle (more than 60 show as +N). Each card lists how many PCs are online, a health bar, the policies and packages of the group and quick actions (Open group, Manage members, Show on orbit); Delete (which asks first) is in the card menu. Search, the filter capsules and the sort work right away.',
                    'In Modern view, Admin Notes is a glass notebook on the desk: the left page lists the notes (search and page turning included), the right page is the open note that you write and edit in place, pinned notes stick out as colored tabs with a ribbon bookmark, and New page gives a fresh sheet. Tear out this page deletes a note and asks first.',
                    'In Modern view, Documentation is a docs reader: the contents on the left fold by group, mark the sections you have read and light the one you are on; the article in the middle fades in as you scroll under a reading progress bar, with a copy-link button on every heading and Previous and Next at the end of each section; On this page on the right lists the topics of the section you are reading. Press / or Ctrl+K to search every section: matches are marked in the results and in the article, the arrow keys move, Enter opens and Esc closes.',
                    'In the Modern view, Asset reports lays your counts out as printed sheets on a desk: a big headline number and a self-drawing chart for the register, kinds, age, warranty and license compliance, with a Print the desk button.',
                    'In Modern view, Inventory and assets opens as a stockroom: a glass cabinet with one drawer for devices, hardware, software, deployment, the asset register, licenses, planning, reports and data freshness. The face of a drawer shows its count as a row of blocks (the filled share is the active, recent, managed or deployed part); click a drawer to pull it open and see what is inside, the top software as crates, and the same links as the classic page. Open all drawers opens every one at once.',
                    'In Modern view, Power schedules is a 24 hour dial: every schedule is a ring that glows from its wake-up to its shutdown, a hand turns with the time now, and the weekday chips redraw the dial for any day. Pick a ring or a schedule in the list to read its times, days, next action and last results; Open and Edit are on its card, and the energy estimate and its settings are under Energy and settings.',
                    'In Modern view, the menu card beside the window is the only menu of Software and updates and also lists Policy catalog and Policy categories.',
                    'In Modern view, Imaging is "the image bay": Windows images are discs on a shelf with their latest and approved version, Deployments is a departures board with a five-leg track per PC, one deployment is a flight tracker with Cancel or Close in its dock, and Readiness is a gauge; the setup checklist is a pipeline whose next step is a small amber mark.',
                    'In Modern view the Printing pages are one Print Room: a rail on the left lists the sections (the lamp shows whether printing is on and who manages the printers), the overview draws the setup steps as stations on a paper path and the PC sync status as output trays, and printers, print profiles, PCs and PrintTickets are glass cards with a status dot.',
                    'In Modern view, the Imaging pages each have their own layout: an image opens as a disc label with its versions on a timeline, Group images is a lab roster with a ring per lab, USB kits is a tray of stick cards with use meters, Sealed agent is a vault of key cards, Re-image computers is a departure gate with a three-stage rail, Boot environments is a bay of cartridge cards, and Driver packs is a shelf of pack cards. The Printing sub-pages are laid out the same way: Settings is a control panel with switches and tiles, Print servers is a rack of server units with status lamps, the PaperCut client is a three-stage install line, shared printers is a tick-to-pick list, the printer form is a setup sheet with a live receipt, and a print profile is a recipe card with a step strip.',
                    'In Modern view, Branch relays is a map: the server is on top and every relay hangs from it on a line that flows while the relay sends its heartbeat, turns dashed when the heartbeat stops and breaks when it is revoked. Power schedule forms show a live ticket with the wake and shutdown times on a 24 hour bar, and a schedule page opens with a dial, its state and an actions dock.',
                    'In Modern view the Endpoint Intelligence pages share one stage dial: eight stages (Detect, Investigate, Correlate, Explain, Decide, Act, Review, Control) with a sliding thumb on the stage you are on, a large stage word with what the page is for, and the next steps as capsules. Only stages you may open are links. Approvals is a deck of cards: each waiting request has a ring that fills as its time runs out and Approve and Reject buttons, and decided requests sit below as an inset list.',
                    'Workstation Protection pages now sit on glass: a status strip gathers the key numbers, rooms are gauge tiles, history is a flight recorder with a growing 14-day chart and severity filter, and Native readiness is a pre-flight checklist with a progress ring.',
                    'In Modern view the Directory is a contacts app: the overview is a home of live tiles around a ring of active people, People is an alphabetical contact list with Add person and Units sheets, a person opens as a contact card with a status dock, and CSV import is a three-step sheet. Groups are folder cards with a member ring, a group is an object view with a member avatar wall, Computers sit on a machine shelf, and Sources and sign-in is a settings-style list with an iOS switch.',
                    'Local admin passwords is a keychain with one key card per account (the detail page is a vault door), and Temporary admin rights shows each request as a boarding pass.',
                    'Windows sign-in is five small apps: Authentication activity is a console with a success ring, a line chart and a timeline; Settings is a phone-style Settings app; Service is a mission-control panel with an action dock; Account lifecycle is an animated life track with a preview-then-run dock; Role rules are if/then rule cards with the approval flows kept.',
                    'In Modern view, Workstation Protection > Computers is a fleet shelf: a status bar and status filters above one glass tile per PC with its state, overlay meter and last seen; tick tiles and use the floating action bar, and Continue still shows the review page first. One PC opens as a machine bay with its state ring, plain-words headline and fact sheet, the action buttons below it, and the technical sections as glass rows; Batch is a delivery receipt, Recovery codes a key rack, and Review a confirmation sheet with a sticky confirm bar.',
                    'In the Modern view the Assets pages are separate apps: the register is a shelf of hanging tags, an asset is a product sheet with its history timeline, licenses are a wallet of cards with seat rings, hardware is a set of spec plates, and Software usage shows each licensed program as a seat rail, a day-by-day usage timeline and a leaderboard.',
                    'Helpdesk and Rooms look like two apps: a ticket reads as a message thread with a reply bar, reports are a scorecard, the knowledge base is a library of books on shelves, and a room is a seating plan of live monitor tiles with the teacher controls docked in one glass bar; bookings are an agenda and usage is a heat floor.',
                    'In Modern view, Network is a topology map (a hub, switches and subnets wired together, a radar for unknown devices, a rack for switches with port lights, and a Spotlight search); Remote support is a switchboard (live calls, a call log and a step timeline); Profile is an ID badge; My security keys is a keychain; Endpoint file backup is a vault; and Automation Runs is a flight recorder.',
                    'The last Automation, Protection and Network pages now have layouts of their own: AI helpers is an assistant console, the workflow editor draws the trigger and steps as Shortcuts-style cards, a workflow is a recipe card with its run lane, the maintenance schedule form shows a live 24-hour window and calendar, a schedule is a dial card, protected drives are a bay of drive cards, and network settings is a split settings view.',
                    'Modern view animates what you do, and each app moves its own way: Devices sweeps in like screens powering on, Workstation Protection opens like a vault door, Software fans its cards in, Security sweeps in like a radar, Automation flows left to right, People and support slides its panes in, Rooms drops its tiles into place, Records unrolls, Settings fades in and Overview zooms in from the desktop. Pages follow the menu: going down the dock comes from below, going up from above, and pages of one app slide sideways, while the dock highlight, the menu card and the window title glide along. Buttons answer in their own way (a shine on main buttons, a lift on others, a spin on icon buttons, a shake on delete), a click sends a burst of light, folds open and close smoothly, dialogs and the quick search pop in, and numbers count up. Reduced motion in your system settings turns all of it off.',
                    'The sign-in page is a lock screen over the Branding wallpaper: a large clock with a greeting and the date on the left, and a glass panel on the right with the brand, the e-mail and password fields (show password and a Caps Lock warning), the captcha, single sign-on and the language; the picture moves slightly with the pointer. The two-step and registration pages use the same wallpaper. Signing in works exactly as before (password, captcha, single sign-on, passkeys and two-step codes).',
                    'DMS Desktop is an optional Windows program that opens the DMS dashboard in its own window instead of a browser tab, in the modern view. Enter your DMS server address on first start (change it later with Ctrl+Shift+S); you sign in on the page as usual and stay signed in. Links to other sites open in your normal browser. Its title bar follows the Windows dark or light mode, and the server address, reload, back, forward and zoom are in the window menu (click the icon at the top left or press Alt+Space). It needs the Microsoft Edge WebView2 Runtime, which Windows 10 and 11 normally include. The program is not signed, so Windows SmartScreen warns about it and Smart App Control, when it is on, blocks it.',
                    'In Modern view each page window is see-through smoky glass, so the wallpaper stays sharp behind it, and the panels inside it add no darker tint; the dock, the menu card and the top bar pieces are clear glass. The Glass slider in the account menu frosts all of them together (it is kept in your browser); pop-up menus and the quick search stay smoked glass so they read over the page.',
                ],
                'example_title' => 'Example: investigate a bad rollout',
                'example_steps' => [
                    'You notice failed jobs or a lower security score after a change window.',
                    'Open the affected metric from Overview, inspect the impacted devices, then move into Jobs or Policies to rerun, remove, or correct the rollout.',
                ],
            ],
            [
                'title' => 'Enroll Devices',
                'summary' => 'Bring a new Windows endpoint under management using the browser-based install script.',
                'paths' => ['/admin/enroll-devices', '/admin/devices'],
                'works' => [
                    'One-Click Install Agent generates a fresh enrollment token and opens a signed PowerShell install script.',
                    'Run the script as Administrator on the target PC so the agent enrolls, starts the Windows service, and begins heartbeat/check-in traffic.',
                    'After enrollment, the device appears in Devices and becomes available for group membership, policy assignment, package deployment, and jobs.',
                    'On the Modern view, Enroll devices is a guided installer: choose the device on a glass picker, choose browser or agent enrollment with a segmented control, then set the installer link; the one-click steps light up as the installer is prepared, and the generated commands and recent tokens follow in the same flow.',
                ],
                'example_title' => 'Example: onboard a new lab PC',
                'example_steps' => [
                    'Open Enroll Devices, click One-Click Install Agent, and run the script on LAB-PC-22 as Administrator.',
                    'Confirm the device appears in Devices, then add it to the Lab group so it inherits the correct restrictions and packages.',
                ],
            ],
            [
                'title' => 'Devices',
                'summary' => 'Manage one endpoint directly when you need diagnostics, lifecycle actions, or emergency targeting.',
                'paths' => ['/admin/devices', '/admin/devices/{deviceId}', '/admin/devices/{deviceId}/live'],
                'works' => [
                    'The Devices list is the operational inventory for hostnames, status, agent version, and last check-in.',
                    'Device Detail shows deeper data such as inventory, network information, assignments, and queued actions.',
                    'From a device you can re-enroll, reboot, uninstall the agent, remove assignments, or queue one-off actions when group targeting is too broad.',
                    'Devices is a roster of glass cards: each PC shows its state, OS, last check-in, group and agent version at a glance, and hovering a card reveals its quick actions; the device page is an object view with a live hero, health rings, an actions dock and one section at a time.',
                ],
                'example_title' => 'Example: fix one offline laptop',
                'example_steps' => [
                    'Search for a staff laptop in Devices and open Device Detail.',
                    'Use the live view to confirm recent check-in and inventory, then queue a reboot or remove a bad assignment if that single device is broken.',
                ],
            ],
            [
                'title' => 'Groups',
                'summary' => 'Groups are the main targeting container for members, policies, packages, and bundled lockdown workflows.',
                'paths' => ['/admin/groups', '/admin/groups/{groupId}'],
                'works' => [
                    'A group collects devices so you can assign policy versions and package deployments once instead of device by device.',
                    'Group Detail opens with who is in the group and what it gives its PCs, with tabs for PCs, Software, Policies, Printing and Advanced (one section at a time; the address keeps the tab). Rare or risky settings (the kiosk lockdown bundle and the agent policy) are folded away under Advanced.',
                    'The kiosk lockdown bundle composes multiple existing policies into one controlled rollout for labs or kiosks.',
                    'A dynamic group follows a rule instead: every PC whose computer account is in an OU (from the directory sync), or whose host name or operating system matches. New PCs of the OU join and get the group policies and packages by themselves; PCs that move away leave and their policies are removed.',
                    'In Modern view, Groups shows each group as a glass orbit card with a health bar, quick actions (Open group, Manage members, Show on orbit) and Delete in the menu; a group page opens with an online ring and an actions dock, and Create Group is a guided sheet with a Static/Dynamic switch.',
                ],
                'example_title' => 'Example: build a lab group',
                'example_steps' => [
                    'Create a group named Lab - Floor 2, then search and add the room devices as members.',
                    'Apply the kiosk lockdown bundle and add required packages so every current and future member receives the same baseline.',
                ],
            ],
            [
                'title' => 'Software Packages',
                'summary' => 'Packages are the software catalog for install, uninstall, versioning, and rollout history.',
                'paths' => ['/admin/packages', '/admin/packages/{packageId}'],
                'works' => [
                    'Create a package shell first, then add versions with artifacts or source URIs, hashes, detection rules, and install arguments.',
                    'Each version can be deployed to a device, a group, or all devices through the package detail view.',
                    'Deployment results are recorded through jobs and deployment history so admins can see what shipped and what failed.',
                    'In Modern view, Software packages is an app-store shelf: search the whole library, pick a package type, and each package is a glass card with its latest version, versions and deployments; a package opens as an app page with a rollout dock (Install on PCs, Add a version, Install history, Delete package) and a rollout bar for every version. The App catalog is a store shelf of tiles, Import from URL is a three-step guided form, and the Policy catalog is a preset shelf with its create form behind the Create Catalog Preset button.',
                ],
                'example_title' => 'Example: deploy Notepad++',
                'example_steps' => [
                    'Create a Notepad++ package, add version 8.9.2 with detection data, then open that version in Package Detail.',
                    'Deploy the version to the Accounting group and monitor completion in Deployment History and Jobs.',
                ],
            ],
            [
                'title' => 'Policies',
                'summary' => 'Policies are versioned configuration rules that can be assigned safely and removed cleanly.',
                'paths' => ['/admin/policies', '/admin/policies/{policyId}', '/admin/catalog'],
                'works' => [
                    'A policy contains one or more typed rules such as registry, firewall, local_group, command, DNS, or network_adapter.',
                    'Admins assign a specific policy version to a device or group so changes are explicit and auditable.',
                    'A policy version can also go to an OU (every PC whose computer account is in it or below, through a dynamic group DMS keeps for the OU) or to people: the people of a directory group or one person. A version for people may only contain per-user (HKCU) registry rules; the agent reports which domain accounts are signed in and writes the settings only into those people\'s profiles, on every managed PC they use.',
                    'Two DMS policies that set the same registry value differently: the one with the higher priority wins on the PC (the other one leaves the value alone, also during drift checks). With equal priorities the value is reported as a conflict and not set back.',
                    'When a policy is removed, the platform can queue cleanup logic so Windows returns to its default or previous state where supported.',
                    'Rules that can run a free-form command as SYSTEM (command rules, scheduled task commands, script steps, removal commands) are privileged. Only people with the policies.privileged_execute permission can write them, and the administrator confirms the exact content with their own password before it is sent to any device (no second person is needed). Built-in presets with unchanged command text are vetted and need no approval.',
                    'An approval is bound to the exact version content (any edit cancels it), expires if the version is not sent within the configured days (default 7), records a reason, and is refused for the author or last editor. Privileged versions have a device limit unless the wide scope is confirmed, and the same permission can cancel every queued job of a version in an emergency.',
                    'Passwords and tokens in command text are masked on pages, in the audit log and in job results; the device still receives the real command.',
                    'Policies is a rules deck: every policy is a rule card with its state lamp, rule, reach (groups, PCs, versions) and when it last went out, with filters for Active, Draft, Retired and Reaches no PC. A policy opens as a rule sheet with its state, actions and a version rail, and Policy categories is an inset list where you add, rename and delete in place.',
                ],
                'example_title' => 'Example: restrict a lab safely',
                'example_steps' => [
                    'Assign Disable Control Panel and Lab - Local Admin Restriction to the Lab group.',
                    'If the group no longer needs those controls, remove the assignments and the cleanup logic restores the Control Panel default and previous local admin state.',
                ],
            ],
            [
                'title' => 'Network Policies',
                'summary' => 'Network policy rules let admins manage DNS and IPv4 adapter state without raw command payloads.',
                'paths' => ['/admin/policies/{policyId}'],
                'works' => [
                    'DNS rules support automatic or manual server configuration and can target adapters by alias, index, or description.',
                    'Network adapter rules support DHCP or static IPv4 settings, including subnet mask or gateway data through the guided editor.',
                    'Removal behavior is important: DNS returns to automatic and IPv4 returns to DHCP when the policy cleanup runs.',
                ],
                'example_title' => 'Example: set branch office DNS',
                'example_steps' => [
                    'Create a DNS policy that targets the Ethernet adapter and sets preferred and alternate DNS servers for the branch office.',
                    'Assign it to the branch group, then remove it later to send those devices back to automatic DNS.',
                ],
            ],
            [
                'title' => 'Jobs',
                'summary' => 'Jobs are the execution layer for packages, policies, reboots, commands, updates, and rollback operations.',
                'paths' => ['/admin/jobs', '/admin/jobs/{jobId}'],
                'works' => [
                    'Every remote operation eventually becomes a job and one or more device runs with statuses such as pending, running, acked, completed, or failed.',
                    'The Jobs page lets admins queue a new job manually, filter the current queue, rerun items, and inspect payload history.',
                    'Jobs are the main place to confirm whether a rollout actually executed on endpoints, not just whether it was assigned in the UI.',
                    'A run_command job runs its script as SYSTEM, so writing one needs the policies.privileged_execute permission, a reason and your own password; it is then queued at once. A command job that nobody confirmed (a rollback, a re-run, automation, the API without confirm_password) is held (awaiting approval) until one administrator with that permission confirms it with their password on the job page. A job changed after confirmation is not delivered. Unconfirmed jobs expire after 24 hours.',
                    'In Modern view, Jobs is a live run timeline (jobs on a rail grouped by day, with Dispatch a job as a slide-in sheet), Updates is a set of apps (a readiness board, concentric rollout rings, a triage deck, patch run lanes and a step pipeline per PC), and Agent delivery is a release shelf with the active release in front.',
                ],
                'example_title' => 'Example: test a command on one endpoint',
                'example_steps' => [
                    'Queue a run_command job with a simple payload such as hostname against a single device, with a reason.',
                    'Ask a colleague with the policies.privileged_execute permission to approve it on the job page.',
                    'Watch the status move through pending to completed, then open the job detail to verify the output and timing.',
                ],
            ],
            [
                'title' => 'Agent Delivery',
                'summary' => 'This tool manages the full agent release lifecycle and update workflow.',
                'paths' => ['/admin/agent'],
                'works' => [
                    'Agent Delivery handles release upload or autobuild, release activation, installer generation, push updates, and connectivity checks.',
                    'Autobuild requires the .NET SDK 10.x (x64) on the host that runs the build script.',
                    'Use the connectivity test to confirm API endpoints are reachable from client PCs before deployment.',
                ],
                'example_title' => 'Example: ship a new agent release',
                'example_steps' => [
                    'Autobuild or upload agent release 1.3.0, activate it, and generate a fresh install script for new devices.',
                    'Run the script on a pilot device, verify clean check-ins, then push update so enrolled devices move to the new release.',
                ],
            ],
            [
                'title' => 'Settings and Security Hardening',
                'summary' => 'Settings control global safety rails, trust boundaries, branding, and authentication posture.',
                'paths' => ['/admin/settings', '/admin/security-hardening', '/admin/settings/branding'],
                'works' => [
                    'Operations controls include kill switch, retry counts, backoff, behavior detection mode, and script hash allowlist controls.',
                    'Security settings cover signature bypass rules, auth hardening, HTTPS app URL, and other trust-sensitive options.',
                    'These are high-impact controls because they affect the whole platform, not just one device or group.',
                    'Branding also sets, for everyone, the wallpaper of the modern view and the sign-in page (the painting, Golden hour, Night lake or an uploaded PNG, JPEG or WebP picture of at most 25 MB, shown whole and never enlarged), and how the modern view menus open: the dock of app icons is icons only (the default; the name shows beside the icon you point at) or opens on hover, and the menu of the open app is always open (the default), icons only, or opens on hover. On phones and tablets the menu stays a drawer.',
                    'In Modern view, Settings > General is a mixing desk: the posture meters sit on top, every group of settings is a rack panel, and each form is a channel strip with physical switches and faders. A strip glows amber and the bar at the bottom lists it as soon as you change something; each strip still saves on its own. The emergency kill switch sits under a hazard guard and still asks for your password and the phrase.',
                    'In Modern view, Settings > Organization is a passport: your organization\'s name, time zone, language and support contact are on a hologram data page that updates as you type, and the form beside it is the passport pages with a Save seal.',
                    'In Modern view, Branding is a brand book: a specimen sheet (logo, name, tagline, favicon sizes, palette and corners) and live previews of every place the brand appears (the sign-in screen, the browser tab, e-mails, printed labels, the classic view and the modern desktop) redraw as you change anything, and nothing is saved until you press Save Branding.',
                    'In Modern view, Integrations is a patch bay: each integration is a module with a status light and a cable to the DMS hub that lights up while it is connected. Open a module to test, enable, disable, configure or delete it, plug free connectors into empty slots, route notifications with the crosspoint matrix, and review deliveries in the signal log.',
                    'If the saved secrets of an integration cannot be read because the server key changed (for example after a restore on another server), the Integrations pages still open and its form asks you to enter them again; nothing is deleted.',
                    'In Modern view, Certificates and trust is a keyring: each certificate hangs as a key with a gauge showing the days left, a short engraved fingerprint and a link to its settings below, and lanes show which certificate signs which.',
                    'In Modern view, Backups and recovery stacks the newest backups as snapshot cards over a glowing timeline. Click a card to jump to its row for verify, restore drill and download. The dial shows when scheduled backups run.',
                    'In Modern view, Health check is a vital-signs monitor: a heartbeat line whose rhythm shows the last result (steady, irregular, alarm), one channel per check with its value and state, and the test PC and run history beside it.',
                    'In Modern view, Configuration history is a version tape: each saved change is a commit on a glowing line with who, when, source and a fingerprint; the compared commit opens a red and green diff, and Roll back keeps its confirmation.',
                    'In Modern view, Application control is a gate: a Learn, Approve, Enforce track shows where your PCs are, apps waiting at the gate can be allowed in place (the password check stays), and each policy has a release rail with the PCs that passed and the Enforce sheet; Group Policy objects are tiles on a searchable shelf, changes are a day-by-day journal, and a PC\'s report is a stack of applied and skipped GPO layers.',
                    'Group Policy now has a different app layout per page: Organization is a column browser of your OUs, Domain connection a network-settings pane, the Settings list a searchable settings finder, WMI filters a library of query cards, and each section of a GPO its own layout (settings pane, link map, control panel, audience, ledger, fleet grid).',
                ],
                'example_title' => 'Example: freeze dispatch during maintenance',
                'example_steps' => [
                    'Before backend maintenance, enable the kill switch in Settings so no new dispatches are sent.',
                    'Complete the maintenance, verify health, then disable the kill switch so normal delivery resumes.',
                ],
            ],
            [
                'title' => 'Access Control, Audit Logs, and Notes',
                'summary' => 'Use these modules to control who can act, trace what happened, and keep shared operator notes.',
                'paths' => ['/admin/access', '/admin/audit', '/admin/notes'],
                'works' => [
                    'Access Control creates staff users, roles, and permission sets so teams only see or change the modules they own.',
                    'Audit Logs record important admin and device-side actions for forensics, compliance, and rollback analysis.',
                    'Admin Notes provide a lightweight internal knowledge base for change windows, exceptions, and operator reminders.',
                    'A role only sees what it may use: buttons, links and forms for actions the role lacks are hidden or shown read-only, and the server refuses them anyway. Users and roles themselves are managed by Super Admins only. A user who is disabled while signed in is signed out at the next click and sees why.',
                    'In Modern view, Users is a badge wall: each account is an ID badge with its roles, a light for active and one for MFA; Edit User flips the badge open to the same edit form.',
                    'In Modern view, Roles are keycards showing what each role opens, grouped by area, and how many people hold it; Edit Permissions opens the same permission checkboxes.',
                    'In Modern view with several tenants, the SaaS dashboard is a city skyline: each tenant is a building sized by its devices and lit by its online devices, with the totals on the horizon; click a building to see that tenant and switch to it. SaaS tenants is a departures board with each tenant\'s state, usage and the forms to switch context or edit it.',
                ],
                'example_title' => 'Example: delegate helpdesk access safely',
                'example_steps' => [
                    'Create a Helpdesk role with read access to Devices and Jobs but without policy or package write permissions.',
                    'When a change is made, use Audit Logs to see who performed it and pin a note with the agreed support procedure.',
                ],
            ],
            [
                'title' => 'API and Agent Flow',
                'summary' => 'The API and Windows agent form the execution pipeline behind every UI action.',
                'paths' => ['/api/v1/device/*', '/api/v1/admin/*'],
                'works' => [
                    'A device enrolls once, then repeatedly heartbeats, checks in for work, acknowledges job receipt, executes locally, and reports results back.',
                    'Admin APIs expose the same core entities that the web UI uses: devices, groups, packages, policies, jobs, and audit logs.',
                    'Understanding this flow matters when debugging because a UI issue may actually be a check-in, signing, or job-result problem.',
                ],
                'example_title' => 'Example: package deployment end-to-end',
                'example_steps' => [
                    'An admin deploys a package version to a group from the web UI.',
                    'The backend creates jobs, each device receives the command at check-in, downloads metadata, executes the install, and posts ACK plus result back to the API.',
                ],
            ],
        ];

        $capabilities = [
            [
                'title' => 'Enroll Windows Endpoints',
                'meaning' => 'Generate a signed PowerShell install script that enrolls a PC and starts the agent service.',
                'example' => 'Onboard LAB-PC-22, then verify it appears in Devices within minutes.',
            ],
            [
                'title' => 'Maintain Device Inventory',
                'meaning' => 'Track hostnames, OS details, agent version, IPs, and last check-in status.',
                'example' => 'Find a staff laptop, confirm it is online, and review hardware inventory.',
            ],
            [
                'title' => 'Target with Groups',
                'meaning' => 'Use groups as the targeting layer for policies, packages, and jobs.',
                'example' => 'Add room devices to Lab - Floor 2 and manage them as one unit.',
            ],
            [
                'title' => 'Deploy Software Packages',
                'meaning' => 'Create package versions with hashes and detection rules, then deploy to devices or groups.',
                'example' => 'Deploy Notepad++ to Accounting and monitor job completion.',
            ],
            [
                'title' => 'Apply Policy Rules',
                'meaning' => 'Assign versioned policy rules (registry, firewall, DNS, scheduled tasks, etc.) with cleanup logic.',
                'example' => 'Disable Control Panel for lab PCs, then remove it to restore defaults.',
            ],
            [
                'title' => 'Run Jobs and Actions',
                'meaning' => 'Queue install/uninstall, run_command, snapshots, reboot, and update actions across targets.',
                'example' => 'Run hostname on one endpoint to validate connectivity.',
            ],
            [
                'title' => 'Agent Release Lifecycle',
                'meaning' => 'Upload or autobuild releases, activate them, and push updates to the fleet.',
                'example' => 'Activate agent 1.3.0, pilot on one device, then push update to all devices.',
            ],
            [
                'title' => 'Security and Operations Controls',
                'meaning' => 'Kill switch, signature allowlist controls, auth posture, and environment hardening.',
                'example' => 'Enable kill switch during maintenance to pause dispatch.',
            ],
            [
                'title' => 'Audit and Access Control',
                'meaning' => 'Role-based access and an immutable audit trail for changes and actions.',
                'example' => 'Grant helpdesk read-only access and audit who changed a policy.',
            ],
            [
                'title' => 'Golden Windows Images (Pilot)',
                'meaning' => 'Keep versioned Windows images, re-image enrolled PCs without network boot (they keep their record and rejoin the domain), capture a reference PC, image new PCs from a USB kit, and put a sealed agent inside images so every PC enrols on its own.',
                'example' => 'Capture the Lab 2 reference PC, pilot the new version on two PCs, then let Group images replace the rest of Lab 2 on Saturday night.',
            ],
            [
                'title' => 'Endpoint Intelligence (Optional)',
                'meaning' => 'Collect health and behavior telemetry and surface incidents, risk, and remediation queues.',
                'example' => 'Review a new incident and approve remediation.',
            ],
        ];

        $intelligenceModules = [
            [
                'title' => 'Health',
                'path' => '/admin/intelligence/health',
                'meaning' => 'Shows fleet health, unhealthy devices, stale telemetry, and the best place to start triage.',
            ],
            [
                'title' => 'Risk',
                'path' => '/admin/intelligence/risk',
                'meaning' => 'Highlights elevated risk, active findings, and which devices or signals require deeper investigation.',
            ],
            [
                'title' => 'Incidents',
                'path' => '/admin/intelligence/incidents',
                'meaning' => 'Groups related findings into an investigation view so operators can follow a security event instead of isolated alerts.',
            ],
            [
                'title' => 'Approvals',
                'path' => '/admin/intelligence/approvals',
                'meaning' => 'Queues remediation actions that need human approval before execution.',
            ],
            [
                'title' => 'Remediation',
                'path' => '/admin/intelligence/remediation',
                'meaning' => 'Tracks recommended, approved, executing, failed, and rolled-back remediation work.',
            ],
            [
                'title' => 'Autonomy',
                'path' => '/admin/intelligence/autonomy',
                'meaning' => 'Controls how much the platform can recommend, queue, or automatically carry out response actions.',
            ],
            [
                'title' => 'AI Assistant',
                'path' => '/admin/intelligence/assistant',
                'meaning' => 'Lets admins ask for explanation, triage help, and grounded next steps using current platform context.',
            ],
        ];

        $intelligenceWorkflow = [
            'Open Health first to see which devices are healthy, degraded, or critical and whether the telemetry is fresh enough to trust.',
            'Open Risk or Incidents when a device, finding, or pattern looks suspicious and you need to understand severity and scope.',
            'Review the proposed response in Approvals or Remediation before acting, especially when an action affects production users or critical devices.',
            'Use Autonomy settings to decide whether the platform should only recommend, require approval, or auto-execute under strict policy guardrails.',
            'Use the AI Assistant when you need a faster explanation of what the signals mean or which operational step to take next.',
        ];

        $protectionPages = [
            ['title' => 'Overview', 'path' => '/admin/protection', 'permission' => 'protection.view', 'meaning' => 'Counts of devices per protection status, installed engine versions, upcoming maintenance windows, the latest commands and events. Every enrolled device is counted in exactly one status.'],
            ['title' => 'Protected Devices', 'path' => '/admin/protection/devices', 'permission' => 'protection.view (actions need the permission of the action)', 'meaning' => 'Filter and sort devices, select some (or everything matching a filter) and act: freeze or thaw, thaw for N restarts, maintenance, status refresh, diagnostics, restart, shutdown, log off, lock, notify, Wake-on-LAN, deploy or uninstall the engine, push the console password. Device Detail shows the full report, history and command log.'],
            ['title' => 'Groups', 'path' => '/admin/protection/groups', 'permission' => 'protection.view (actions need the permission of the action)', 'meaning' => 'Protection status per device group, and the same actions for every member of a group.'],
            ['title' => 'Policies', 'path' => '/admin/protection/policies', 'permission' => 'protection.view; pushing and validating need protection.manage', 'meaning' => 'Lists the policies whose versions carry a workstation_protection rule. Create, version and assign them on the existing Policies pages; push a version straight to devices from here, or check a configuration without saving it.'],
            ['title' => 'Volume Management', 'path' => '/admin/protection/volumes', 'permission' => 'protection.view; changes need protection.manage', 'meaning' => 'Restore-on-restart per volume as last reported (now and at the next restart), with free space and overlay state. Turn it on or off for selected devices and adjust the overlay. New policies offer only DMS Native Protection (experimental) and Microsoft UWF; this page still shows and manages volumes set up earlier with Auto or the native kernel driver. That driver takes secondary volumes and, when the device reports the system_volume capability, C:, with a RAM or disk overlay; the review step counts the targeted devices without that capability or not ready.'],
            ['title' => 'Persistent Storage', 'path' => '/admin/protection/persistent-storage', 'permission' => 'protection.view; requests need protection.manage', 'meaning' => 'Persistent spaces devices report (label, drive letter, host volume, size, status). The native driver supports them (up to 8 per volume, 64 MiB to 1 TiB) but creating or deleting one needs the host volume thawed; UWF refuses non-empty lists.'],
            ['title' => 'Maintenance Schedules', 'path' => '/admin/protection/schedules', 'permission' => 'protection.view; changes need protection.manage', 'meaning' => 'Recurring maintenance windows (once, daily, weekly, monthly in a time zone), their run history, blackout periods such as busy periods, and maintenance started by hand. A refused schedule or blackout form shows each problem under its field. A schedule can be deleted from its list row and from its own page.'],
            ['title' => 'Protection Events', 'path' => '/admin/protection/events', 'permission' => 'protection.view', 'meaning' => 'Events from device engines and from the server (status changes, restarts needed, overlay warnings), with filters and a daily trend.'],
            ['title' => 'Recovery Management', 'path' => '/admin/protection/recovery', 'permission' => 'protection.view for coverage and approvals; codes, their audit and engine uninstall need protection.recovery', 'meaning' => 'Recovery code responses for people standing at a locked device (shown once), the inbox of requests waiting for one admin\'s password (for example from the automated assistant), and the audit of issued codes.'],
            ['title' => 'Engine & Driver Releases', 'path' => '/admin/protection/releases', 'permission' => 'protection.view; registering, activating, retiring, deleting and deploying need protection.releases', 'meaning' => 'Engine packages devices install from. A package can bundle the test-signed native kernel driver (driver/driver.json): its version, protocol and signing are shown per release, marked lab only.'],
            ['title' => 'Reports & Analytics', 'path' => '/admin/protection/reports', 'permission' => 'protection.view', 'meaning' => 'Maintenance and command outcomes in a date range, fullest overlays, and the devices that need attention now.'],
            ['title' => 'Protection Settings', 'path' => '/admin/protection/settings', 'permission' => 'protection.view; changes need protection.manage', 'meaning' => 'Offline threshold, command expiry, maintenance concurrency, retention, the artifact base URL, and the local console password.'],
            ['title' => 'Native readiness', 'path' => '/admin/protection/readiness', 'permission' => 'protection.view', 'meaning' => 'Ten criteria measured from the records of this installation (PCs converted, freeze and thaw cycles, uninstall and recovery tests, HTTPS, errors) with Met or Not yet and the evidence. DMS never removes the experimental label by itself: a person decides once every criterion holds.'],
        ];

        $protectionPermissions = [
            ['slug' => 'protection.view', 'grants' => 'Every Workstation Protection page, read-only.'],
            ['slug' => 'protection.operate', 'grants' => 'Freeze, thaw, restart, shutdown, log off, lock, notify, status, diagnostics, cancel maintenance, Wake-on-LAN.'],
            ['slug' => 'protection.manage', 'grants' => 'Protection policy pushes, volumes and overlay, schedules, blackout periods, maintenance, settings and the console password.'],
            ['slug' => 'protection.recovery', 'grants' => 'Recovery code responses, emergency recovery, engine uninstall, and deciding those approvals.'],
            ['slug' => 'protection.releases', 'grants' => 'Engine releases and deploying the engine.'],
        ];

        $protectionSafety = [
            'Everything written to a protected volume is discarded at the next restart. Software, scripts and updates that must last belong in a maintenance window; Job Detail warns when a result says a change will be discarded.',
            'Freeze now, thaw, maintenance, restart, shutdown, log off, engine uninstall and recovery all pass a review step that shows the exact number of devices. Maintenance and engine uninstall also need a reason.',
            'Engine uninstall, Native Protection install and uninstall, discarding maintenance changes and emergency recovery codes ask you for your own password. When it is right the action runs at once; a wrong password changes nothing. Both are recorded in the audit log. There is no second-person rule.',
            'A device is shown as Protected only when its engine read back and confirmed protection in the current session. A device that has not checked in recently is Offline whatever it last reported, and a device that never reported is Unknown. The legacy UWF policy compliance is never used for this.',
            'A recovery response is shown once, on the page that answers your request. It is not stored, not logged and not in any URL: do not refresh that page.',
            'The console password is stored only as a salted PBKDF2 hash. Pushing it sends the hash; devices keep the hash they already received until a new one arrives.',
            'The current engine build refuses thawed_locked, audit_only, locking users out during maintenance, and non-empty persistent spaces. The pages show these disabled or say so; no request for them succeeds.',
        ];

        $intelligenceImportance = [
            'It reduces alert noise by turning raw telemetry into prioritized health, risk, and incident views.',
            'It shortens response time because operators can move from detection to action without leaving the DMS control plane.',
            'It improves safety by routing actions through approvals, policy controls, audit logging, and rollback-aware remediation paths.',
            'It helps less experienced admins work consistently because the platform explains what is wrong and which next action is appropriate.',
        ];
    @endphp
<x-ui.page-header title="Documentation" description="Operator handbook" help="The operator handbook for daily administration, incident response and rollout tasks." icon="book-open" />
    @php
        // Table of contents. Section ids are stable anchors: keep them when you rename a title.
        $toc = [
            'Getting started' => [
                ['setup-path', 'The setup path: what to do first and next'],
                ['video-tutorials', 'Video tutorials'],
                ['quick-start', 'Install, prepare, enroll, first policy'],
                ['project-capabilities', 'What DMS can do'],
            ],
            'Guides' => [
                ['guide-devices', 'Devices and the agent'],
                ['workstation-protection', 'Protection (DMS Freeze)'],
                ['guide-windows-signin', 'Windows sign-in and domain join'],
                ['guide-group-policy', 'Group Policy (Samba AD)'],
                ['guide-imaging', 'Windows images (Imaging)'],
                ['guide-network', 'Network'],
                ['guide-printing', 'Printing'],
                ['guide-policies', 'Policies'],
                ['guide-patching', 'Patching'],
                ['guide-remote', 'Remote support'],
                ['guide-classroom', 'Rooms'],
                ['guide-room-calendar', 'Room calendar and session booking'],
                ['guide-power-schedules', 'Power schedules'],
                ['guide-assets-helpdesk', 'Assets and helpdesk'],
                ['guide-software-usage', 'Software usage'],
                ['guide-lockdown', 'Application control'],
                ['guide-integrations', 'Integrations and identity'],
                ['guide-backup', 'Backup and recovery'],
                ['endpoint-intelligence', 'Endpoint intelligence'],
                ['feature-playbooks', 'Module playbooks'],
            ],
            'Reference' => [
                ['admin-functions', 'Admin function map'],
                ['agent-lifecycle', 'Agent lifecycle'],
                ['api-reference', 'API reference'],
                ['security-ops', 'Security and operations'],
                ['guide-health-check', 'Health check'],
                ['guide-diagnose-pc', 'Diagnose this PC'],
                ['debug-path', 'When something does not work: check in this order'],
                ['troubleshooting', 'Troubleshooting'],
                ['runbooks', 'Embedded runbooks'],
                ['sources', 'Documentation sources'],
            ],
            'Changelog' => [
                ['ui-updates', 'UI update log'],
            ],
        ];
    @endphp

    <style>
        .dk { display: grid; gap: 1.25rem; grid-template-columns: minmax(0, 1fr); align-items: start; }
        @media (min-width: 1024px) { .dk { grid-template-columns: 16rem minmax(0, 1fr); gap: 2rem; } }
        .dk-nav { min-width: 0; }
        @media (min-width: 1024px) { .dk-nav { position: sticky; top: 4.5rem; max-height: calc(100vh - 6rem); overflow-y: auto; padding-right: .25rem; } }
        .dk-nav summary { cursor: pointer; font-weight: 600; font-size: .875rem; padding: .6rem .85rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface); color: var(--ds-text); list-style: none; }
        @media (min-width: 1024px) { .dk-nav summary { display: none; } }
        .dk-search { position: relative; margin-bottom: .75rem; }
        .dk-search input { width: 100%; padding: .5rem .75rem .5rem 2.1rem; border: 1px solid var(--ds-border-strong); border-radius: var(--ds-radius-sm); background: var(--ds-surface); color: var(--ds-text); font-size: .875rem; }
        .dk-search svg { position: absolute; left: .65rem; top: 50%; transform: translateY(-50%); color: var(--ds-muted); pointer-events: none; }
        .dk-nav-group { margin: .9rem 0 .25rem; font-size: .7rem; letter-spacing: .08em; text-transform: uppercase; color: var(--ds-muted); font-weight: 600; }
        .dk-nav a { display: block; padding: .3rem .65rem; border-left: 2px solid var(--ds-border); font-size: .85rem; color: var(--ds-muted); text-decoration: none; overflow-wrap: anywhere; }
        .dk-nav a:hover { color: var(--ds-text); background: var(--ds-hover); }
        .dk-nav a[aria-current="true"] { color: var(--ds-accent-text); border-left-color: var(--ds-accent-text); background: var(--ds-accent-soft); font-weight: 600; }
        .dk-nav a[hidden], .dk-nav .dk-nav-group[hidden] { display: none; }
        .dk-content { min-width: 0; color: var(--ds-text); font-size: .95rem; line-height: 1.65; }
        .dk-section { scroll-margin-top: 5rem; padding: 1.5rem 1.5rem 1.75rem; margin-bottom: 1.25rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-xl); background: var(--ds-surface); box-shadow: var(--ds-shadow); min-width: 0; }
        @media (max-width: 640px) { .dk-section { padding: 1rem 1rem 1.25rem; } }
        .dk-section > .dk-eyebrow { display: inline-flex; padding: .1rem .55rem; border-radius: 999px; background: var(--ds-accent-soft); color: var(--ds-accent-text); }
        .dk-section .dk-tile, .dk-section .dk-steps > li, .dk-section details.dk-details { background: var(--ds-bg); }
        .dk-start { display: grid; gap: .75rem; grid-template-columns: minmax(0, 1fr); margin-top: .9rem; }
        @media (min-width: 640px) { .dk-start { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (min-width: 1100px) { .dk-start { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
        .dk-content a.dk-start-card { display: flex; align-items: flex-start; gap: .6rem; padding: .75rem .85rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface); color: var(--ds-text); text-decoration: none; font-size: .88rem; font-weight: 600; }
        .dk-content a.dk-start-card:hover { border-color: var(--ds-accent); box-shadow: var(--ds-shadow-hover); }
        .dk-content a.dk-start-card > .ds-icon { flex: none; box-sizing: content-box; padding: .3rem; border-radius: .5rem; background: var(--ds-accent-soft); color: var(--ds-accent-text); }
        .dk-nav-group > .ds-icon { vertical-align: -2px; margin-right: .3rem; }
        .dk-section[hidden] { display: none; }
        .dk-section h2 { font-size: 1.45rem; font-weight: 700; line-height: 1.25; margin: 0 0 .5rem; display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; }
        .dk-section h3 { font-size: 1.05rem; font-weight: 650; margin: 1.5rem 0 .5rem; scroll-margin-top: 5rem; display: flex; align-items: center; gap: .4rem; }
        .dk-eyebrow { font-size: .72rem; letter-spacing: .08em; text-transform: uppercase; color: var(--ds-muted); font-weight: 600; margin: 0 0 .25rem; }
        .dk-lead { color: var(--ds-muted); margin: 0 0 1rem; }
        .dk-content p { margin: .5rem 0; overflow-wrap: anywhere; }
        .dk-content ul.dk-list { list-style: disc; padding-left: 1.25rem; margin: .5rem 0; }
        .dk-content li { margin: .25rem 0; overflow-wrap: anywhere; }
        .dk-content code { font-family: var(--ds-mono); font-size: .84em; padding: .08rem .3rem; border: 1px solid var(--ds-border); border-radius: .3rem; background: var(--ds-hover); overflow-wrap: anywhere; }
        .dk-content a:not(.dk-anchor) { color: var(--ds-accent-text); text-decoration: underline; text-underline-offset: 2px; }
        .dk-anchor { opacity: 0; border: 0; background: none; color: var(--ds-muted); cursor: pointer; padding: .15rem; border-radius: .3rem; line-height: 0; }
        h2:hover .dk-anchor, h3:hover .dk-anchor, .dk-anchor:focus-visible { opacity: 1; }
        @media (hover: none) { .dk-anchor { opacity: .6; } }
        .dk-steps { counter-reset: dk; list-style: none; padding: 0; margin: .75rem 0; display: grid; gap: .6rem; }
        .dk-steps > li { counter-increment: dk; position: relative; padding: .7rem .9rem .7rem 3rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface); margin: 0; }
        .dk-steps > li::before { content: counter(dk); position: absolute; left: .8rem; top: .7rem; width: 1.7rem; height: 1.7rem; border-radius: 999px; background: var(--ds-accent-soft); color: var(--ds-accent-text); font-weight: 700; font-size: .85rem; display: grid; place-items: center; }
        .dk-code { position: relative; margin: .6rem 0; border: 1px solid var(--ds-border-strong); border-radius: var(--ds-radius-sm); background: var(--ds-hover); }
        .dk-code pre { margin: 0; padding: .8rem 4.5rem .8rem .9rem; overflow-x: auto; font-family: var(--ds-mono); font-size: .8rem; line-height: 1.55; white-space: pre; max-width: 100%; }
        .dk-code button { position: absolute; top: .4rem; right: .4rem; display: inline-flex; align-items: center; gap: .3rem; font-size: .75rem; padding: .25rem .5rem; border: 1px solid var(--ds-border-strong); border-radius: .4rem; background: var(--ds-surface); color: var(--ds-text); cursor: pointer; }
        .dk-code button:hover { background: var(--ds-accent-soft); }
        .dk-label { font-size: .75rem; color: var(--ds-muted); margin: .75rem 0 0; font-weight: 600; }
        .dk-callout { margin: .9rem 0; }
        .dk-callout .ds-alert { align-items: flex-start; }
        .dk-callout strong.dk-callout-title { display: block; margin-bottom: .1rem; }
        .dk-grid { display: grid; gap: .75rem; grid-template-columns: minmax(0, 1fr); }
        @media (min-width: 720px) { .dk-grid.dk-grid-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (min-width: 1100px) { .dk-grid.dk-grid-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .dk-tile { border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface); padding: .8rem .95rem; font-size: .88rem; min-width: 0; }
        .dk-tile .dk-tile-title { font-weight: 650; color: var(--ds-text); }
        .dk-tile .dk-muted, .dk-muted { color: var(--ds-muted); font-size: .8rem; }
        .dk-path { display: inline-block; max-width: 100%; font-family: var(--ds-mono); font-size: .72rem; border: 1px solid var(--ds-border); background: var(--ds-hover); color: var(--ds-muted); border-radius: 999px; padding: .05rem .5rem; overflow-wrap: anywhere; }
        .dk-content details.dk-details { border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-surface); padding: .7rem .9rem; margin: .6rem 0; }
        .dk-content details.dk-details > summary { cursor: pointer; font-weight: 600; }
        .dk-content pre.dk-raw { margin: .7rem 0 0; padding: .8rem; max-height: 28rem; overflow: auto; background: var(--ds-hover); border-radius: var(--ds-radius-sm); font-family: var(--ds-mono); font-size: .75rem; white-space: pre-wrap; overflow-wrap: anywhere; }
        .dk-table-wrap { overflow-x: auto; max-width: 100%; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); }
        .dk-table-wrap table { width: 100%; font-size: .85rem; border-collapse: collapse; }
        .dk-table-wrap th, .dk-table-wrap td { text-align: left; vertical-align: top; padding: .5rem .7rem; border-bottom: 1px solid var(--ds-border); }
        .dk-table-wrap th { color: var(--ds-muted); font-weight: 600; background: var(--ds-hover); }
        .dk-log { display: grid; gap: .75rem; margin-top: .75rem; }
        .dk-log .doc-card { background: var(--ds-surface); border: 1px solid var(--ds-border); color: var(--ds-text); }
        .dk-log .doc-card p { margin: .35rem 0; line-height: 1.55; }
        .dk-log .doc-card .text-slate-900 { color: var(--ds-text); }
        .dk-log .doc-card .text-slate-500 { color: var(--ds-muted); }
        .dk-empty { padding: 1.5rem; text-align: center; color: var(--ds-muted); border: 1px dashed var(--ds-border-strong); border-radius: var(--ds-radius-sm); }
        .dk-top { font-size: .8rem; }
        .dk-figure { margin: 1rem 0; }
        .dk-figure img { display: block; width: 100%; max-width: 900px; height: auto; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: #fff; }
        .dk-figure figcaption { margin-top: .4rem; font-size: .8rem; color: var(--ds-muted); }
        .dk-vt { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); margin-top: 1rem; }
        @media (min-width: 1180px) { .dk-vt { grid-template-columns: minmax(0, 1.75fr) minmax(16rem, 1fr); align-items: start; } }
        .dk-vt-player video { display: block; width: 100%; aspect-ratio: 16 / 9; background: #0b1220; border-radius: var(--ds-radius-sm); border: 1px solid var(--ds-border); }
        .dk-vt-now { display: flex; align-items: baseline; gap: .5rem; margin: .75rem 0 .15rem; font-size: 1rem; }
        .dk-vt-now .dk-vt-num { flex: none; }
        .dk-vt-meta { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem 1rem; margin-top: .35rem; font-size: .8rem; }
        .dk-vt-list { border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); background: var(--ds-bg); padding: .35rem; }
        @media (min-width: 1180px) { .dk-vt-list { max-height: 34rem; overflow-y: auto; } }
        .dk-vt-group { margin: .6rem .5rem .25rem; font-size: .68rem; letter-spacing: .08em; text-transform: uppercase; color: var(--ds-muted); font-weight: 600; }
        .dk-vt-group:first-child { margin-top: .3rem; }
        .dk-vt-item { display: flex; width: 100%; align-items: flex-start; gap: .6rem; padding: .45rem .55rem; border: 1px solid transparent; border-radius: .5rem; background: none; color: var(--ds-text); text-align: left; cursor: pointer; font: inherit; }
        .dk-vt-item:hover:not(:disabled) { background: var(--ds-hover); }
        .dk-vt-item[aria-current="true"] { background: var(--ds-accent-soft); border-color: var(--ds-accent); }
        .dk-vt-item:disabled { cursor: not-allowed; opacity: .55; }
        .dk-vt-item:focus-visible { outline: 2px solid var(--ds-focus); outline-offset: 1px; }
        .dk-vt-num { flex: none; min-width: 1.9rem; padding: .05rem .3rem; border-radius: .35rem; background: var(--ds-hover); color: var(--ds-muted); font-size: .72rem; font-weight: 700; text-align: center; font-variant-numeric: tabular-nums; }
        .dk-vt-item[aria-current="true"] .dk-vt-num { background: var(--ds-accent); color: #fff; }
        .dk-vt-text { display: grid; min-width: 0; }
        .dk-vt-title { font-size: .85rem; font-weight: 600; line-height: 1.3; }
        .dk-vt-intro { font-size: .75rem; color: var(--ds-muted); line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        @media print { .dk-nav { display: none; } .dk { display: block; } .dk-vt-player video { display: none; } }
    </style>

    <div class="dk" data-docs-root>
        <nav class="dk-nav" aria-label="Documentation contents" data-docs-nav>
            <details open data-docs-nav-details>
                <summary>On this page</summary>
                <div style="margin-top:.75rem">
                    <label class="dk-search">
                        <x-icon name="search" :size="16" />
                        <input type="search" placeholder="Search the docs" aria-label="Search the documentation" data-docs-search autocomplete="off">
                    </label>
                    <p class="dk-muted" data-docs-count aria-live="polite"></p>
                    <p hidden><span data-docs-word-one>section matches</span> <span data-docs-word-many>sections match</span></p>
                    @foreach ($toc as $group => $items)
                        <p class="dk-nav-group" data-docs-group="{{ $group }}"><x-icon :name="['Getting started' => 'rocket', 'Guides' => 'book-open', 'Reference' => 'library', 'Changelog' => 'history'][$group] ?? 'book-open'" :size="14" />{{ $group }}</p>
                        @foreach ($items as $item)
                            <a href="#{{ $item[0] }}" data-docs-link="{{ $item[0] }}">{{ $item[1] }}</a>
                        @endforeach
                    @endforeach
                </div>
            </details>
        </nav>

        <div class="dk-content" data-docs-content>
            <x-ui.hero tone="accent" icon="book-open" eyebrow="Documentation" title="Operator handbook" class="mb-4" data-docs-start>
                <p class="text-sm text-slate-600">Find a topic with the search box, or jump straight to one of these.</p>
                <div class="dk-start">
                    @foreach ([['quick-start', 'rocket', 'Install, prepare, enroll, first policy'], ['video-tutorials', 'play', 'Video tutorials'], ['guide-devices', 'laptop', 'Devices and the agent'], ['troubleshooting', 'life-buoy', 'Troubleshooting']] as [$startId, $startIcon, $startTitle])
                        <a class="dk-start-card" href="#{{ $startId }}"><x-icon :name="$startIcon" :size="16" /><span>{{ $startTitle }}</span></a>
                    @endforeach
                </div>
            </x-ui.hero>

            <x-ui.alert tone="info" class="mb-4">
                <strong>Operator handbook.</strong> New here? Start with <a href="#quick-start">Install, prepare, enroll, first policy</a>. Use the search box to find a topic. The <a href="#ui-updates">UI update log</a> is at the end of the page.
            </x-ui.alert>

            {{-- video tutorials (files in config dms.tutorials_path; catalog: App/Support/Docs/TutorialVideos) --}}
            @php
                $tutorialNav = \App\Support\Navigation\NavContext::forRequest();
                $tutorialList = collect($tutorials ?? [])->flatten(1);
                $tutorialInstalled = $tutorialList->where('installed', true)->values();
                $tutorialFirst = $tutorialInstalled->first();
                $tutorialPage = function (array $video) use ($tutorialNav): string {
                    if (! \Illuminate\Support\Facades\Route::has($video['route']) || ! $tutorialNav->allows(['route' => $video['route']])) {
                        return '';
                    }
                    try {
                        return route($video['route']);
                    } catch (\Throwable) {
                        return '';
                    }
                };
            @endphp
            {{-- ===================== GETTING STARTED ===================== --}}
            {{-- setup path --}}
            <section id="setup-path" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Getting started</p>
                <h2>The setup path: what to do first and next</h2>
                <p class="dk-lead">DMS is set up in four parts. Do them in this order. The first part makes the server safe, the second connects it to your organization, the third gets your PCs under management, and the fourth delivers software and settings to them.</p>

                <h3>The big picture</h3>
                <p>The server holds the dashboard, a scheduler, a queue worker and the database. An agent on every managed PC checks in to the server over HTTPS and runs the signed jobs it receives. A directory, Samba AD and a print server are optional.</p>
                <figure class="dk-figure">
                    <img src="{{ asset('images/docs/how-dms-works.svg') }}" alt="Diagram: the administrator's browser opens the DMS server, which holds the dashboard, scheduler, queue worker and database. Agents on the PCs check in over HTTPS and run signed jobs. A directory, Samba AD and a print server are optional." loading="lazy">
                    <figcaption>How the parts of DMS fit together.</figcaption>
                </figure>

                <h3>The four parts at a glance</h3>
                <figure class="dk-figure">
                    <img src="{{ asset('images/docs/setup-path.svg') }}" alt="Diagram: four parts from left to right. Part 1 secure the server, part 2 connect your organization, part 3 prepare the PCs, part 4 deliver software and settings. Solid boxes are required for production and dashed boxes are optional." loading="lazy">
                    <figcaption>The 16 setup steps. Solid boxes are required for production, dashed boxes are optional.</figcaption>
                </figure>
                <p>The <a href="{{ route('admin.getting-started') }}">Getting started page</a> in the menu checks every step below from the real state of your system, so you do not have to remember where you stopped. This section explains each step and links to the part of this handbook that has the details.</p>

                <h3>Part 1. Secure the server</h3>
                <div class="dk-table-wrap"><table>
                    <thead><tr><th>Step</th><th>Needed</th><th>Details</th></tr></thead>
                    <tbody>
                        <tr><td>The server uses HTTPS</td><td>Required</td><td><a href="#server-mode">Server mode</a></td></tr>
                        <tr><td>Your account uses two-step sign-in</td><td>Required</td><td><a href="#install-server">Install the server</a></td></tr>
                        <tr><td>A second administrator exists</td><td>Required</td><td><a href="#security-ops">Security and operations</a></td></tr>
                        <tr><td>Backups run and are recent</td><td>Required</td><td><a href="#guide-backup">Backup and recovery</a></td></tr>
                        <tr><td>Background services are running</td><td>Required</td><td><a href="#debug-path">Check in this order</a></td></tr>
                    </tbody>
                </table></div>
                <p>The background services are the scheduler and the queue worker. Without them nothing timed or slow happens, for example builds, cleanups and printing.</p>

                <h3>Part 2. Connect your organization</h3>
                <div class="dk-table-wrap"><table>
                    <thead><tr><th>Step</th><th>Needed</th><th>Details</th></tr></thead>
                    <tbody>
                        <tr><td>Organization name and time zone</td><td>Required</td><td><a href="#before-enroll">Prepare the server</a></td></tr>
                        <tr><td>Your user directory (LDAP, OpenLDAP or SSO) is connected</td><td>Optional</td><td><a href="#guide-integrations">Integrations and identity</a></td></tr>
                        <tr><td>The Windows domain (Samba AD) is connected</td><td>Optional</td><td><a href="#guide-windows-signin">Windows sign-in and domain join</a></td></tr>
                        <tr><td>Email (SMTP) for alerts</td><td>Optional</td><td><a href="#guide-integrations">Integrations and identity</a></td></tr>
                    </tbody>
                </table></div>

                <h3>Part 3. Prepare the PCs</h3>
                <div class="dk-table-wrap"><table>
                    <thead><tr><th>Step</th><th>Needed</th><th>Details</th></tr></thead>
                    <tbody>
                        <tr><td>The agent installer is ready</td><td>Required</td><td><a href="#before-enroll">Prepare the server</a></td></tr>
                        <tr><td>The first PC is enrolled</td><td>Required</td><td><a href="#enroll-pc">Enroll a PC</a></td></tr>
                        <tr><td>PCs are in groups</td><td>Required</td><td><a href="#first-policy">Make your first policy</a></td></tr>
                    </tbody>
                </table></div>

                <h3>Part 4. Deliver software and settings</h3>
                <div class="dk-table-wrap"><table>
                    <thead><tr><th>Step</th><th>Needed</th><th>Details</th></tr></thead>
                    <tbody>
                        <tr><td>Software to install</td><td>Optional</td><td><a href="#project-capabilities">What DMS can do</a></td></tr>
                        <tr><td>A policy is assigned</td><td>Optional</td><td><a href="#guide-policies">Policies</a></td></tr>
                        <tr><td>The protection engine is ready</td><td>Optional</td><td><a href="#workstation-protection">Protection (DMS Freeze)</a></td></tr>
                        <tr><td>Printers reach the PCs</td><td>Optional</td><td><a href="#guide-printing">Printing</a></td></tr>
                    </tbody>
                </table></div>
                <p>The protection engine is built by DMS itself, so you need no extra tools.</p>

                <h3>How to use the Getting started page</h3>
                <figure class="dk-figure">
                    <img src="{{ asset('images/docs/getting-started-page.svg') }}" alt="Drawing of the Getting started page with five numbered callouts: the progress bar, the production checkbox, the Next step card with its buttons, the list of parts and steps, and the Skip button of an optional step." loading="lazy">
                    <figcaption>The Getting started page. The numbers are explained below.</figcaption>
                </figure>
                <ol class="dk-steps">
                    <li><strong>Progress.</strong> Shows how many required and optional steps are done.</li>
                    <li><strong>Ready for production.</strong> When every required step is done, an administrator ticks "This system is ready for production". The choice is written to the audit log. If a required step breaks later, the page shows "Was ready, now needs attention".</li>
                    <li><strong>Next step.</strong> The first step that is not done, with a button that opens the right page. When you follow it, a bar at the top of that page brings you back to Getting started.</li>
                    <li><strong>Parts and steps.</strong> Every step with its state. Open the details of a step to read how to do it, then use Check again.</li>
                    <li><strong>Skip.</strong> An optional step you do not need can be skipped. Use Undo skip to bring it back.</li>
                </ol>
                <p>After the first sign-in, a banner on Overview leads you to this page. "Skip setup for now" hides the banner for you only. The page stays in the menu under Overview.</p>
            </section>

            <section id="video-tutorials" class="dk-section" data-docs-section data-tutorials>
                <p class="dk-eyebrow">Getting started</p>
                <h2>Video tutorials</h2>
                <p class="dk-lead">Short narrated tours of every part of DMS, two to four minutes each, in the order of the menu. They were recorded on a demo server with made-up data, so names and numbers differ from yours. The narration is in English.</p>
                @if ($tutorialFirst === null)
                    <x-ui.alert tone="info" class="dk-callout" data-tutorials-missing><div><strong class="dk-callout-title">The videos are not on this server yet</strong><span>The tutorial videos are large, so they are not part of the code. Copy the MP4 files into this folder on the server and reload this page:</span> <code translate="no">storage/app/tutorials</code><br><span>On a Docker install the folder is inside the shared folder of the install, for example:</span> <code translate="no">/opt/dms/shared/storage/app/tutorials</code></div></x-ui.alert>
                @else
                    <div class="dk-vt">
                        <div class="dk-vt-player">
                            <video controls preload="metadata" playsinline data-tutorial-player src="{{ route('admin.docs.video', $tutorialFirst['id']) }}"></video>
                            <p class="dk-vt-now"><span class="dk-vt-num" translate="no" data-tutorial-now-num>{{ sprintf('%02d', $tutorialFirst['number']) }}</span> <strong data-tutorial-now-title>{{ $tutorialFirst['title'] }}</strong></p>
                            <p class="dk-muted" style="margin:0" data-tutorial-now-intro>{{ $tutorialFirst['intro'] }}</p>
                            <div class="dk-vt-meta">
                                <span class="dk-muted" data-tutorial-now-section>{{ $tutorialFirst['section'] }}</span>
                                <a href="{{ $tutorialPage($tutorialFirst) }}" data-tutorial-now-page @if ($tutorialPage($tutorialFirst) === '') hidden @endif>Open this page</a>
                            </div>
                        </div>
                        <div class="dk-vt-list" data-tutorial-list>
                            @foreach ($tutorials as $tutorialSection => $sectionVideos)
                                <p class="dk-vt-group">{{ $tutorialSection }}</p>
                                @foreach ($sectionVideos as $video)
                                    <button type="button" class="dk-vt-item" id="video-{{ $video['id'] }}" data-tutorial="{{ $video['id'] }}" data-section="{{ $video['section'] }}"
                                        data-src="{{ $video['installed'] ? route('admin.docs.video', $video['id']) : '' }}" data-page="{{ $tutorialPage($video) }}"
                                        @if (! $video['installed']) disabled @endif @if ($video['id'] === $tutorialFirst['id']) aria-current="true" @endif>
                                        <span class="dk-vt-num" translate="no">{{ sprintf('%02d', $video['number']) }}</span>
                                        <span class="dk-vt-text">
                                            <span class="dk-vt-title">{{ $video['title'] }}</span>
                                            <span class="dk-vt-intro">{{ $video['installed'] ? $video['intro'] : 'Not on this server yet.' }}</span>
                                        </span>
                                    </button>
                                @endforeach
                            @endforeach
                        </div>
                    </div>
                    @if ($tutorialInstalled->count() < $tutorialList->count())
                        <p class="dk-muted" data-tutorials-partial>{{ $tutorialList->count() - $tutorialInstalled->count() }} of {{ $tutorialList->count() }} videos are not on this server yet.</p>
                    @endif
                    <p class="dk-muted">The help panel (the question mark next to a page title) links to the video of that page when there is one.</p>
                @endif
            </section>

            <section id="quick-start" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Getting started</p>
                <h2>Install, prepare, enroll, first policy</h2>
                <p class="dk-lead">Four tasks take you from an empty server to a managed PC. Do them in this order.</p>

                <h3 id="install-server">1. Install the server</h3>
                <p>Pick the installer for your server. Each one installs everything it needs, starts DMS and prints a one-time setup token. No default account exists: you create the first administrator in the browser.</p>

                <p class="dk-label">Ubuntu or Debian (Docker). Run as a user with sudo. The installer asks for the server address.</p>
                <div class="dk-code"><pre><code>curl -fsSL https://raw.githubusercontent.com/visezion/DMS/main/deploy/scripts/install.sh | sudo bash</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <p>It checks the server (memory, disk, port 80, clock, internet), installs every dependency including Docker, and installs the newest stable release. For scripts give the answers: <code>sudo bash -s -- --url https://dms.example.org --yes</code>.</p>
                <p>In a terminal the installer is a full-screen menu: install, upgrade, HTTPS and Windows sign-in, services and logs, backup and restore, diagnostics, repair and uninstall, with a progress screen for every step. Open it again later with <code>sudo dms-setup</code>. Uninstall keeps all data unless you type the server's name to delete everything.</p>
                <p>Options: <code>--ref</code> (<code>latest</code>, a release such as <code>v0.9.0</code>, or a branch on test servers only), <code>--dir</code>, <code>--port</code>, <code>--with-identity</code> (also start the Windows sign-in service). Open ports 80 and 443 in the firewall, and 9443 only with <code>--with-identity</code>. Running it again upgrades the install, with a database dump first and an automatic rollback. Step-by-step guide: <code>deploy/UBUNTU_GO_LIVE.md</code>.</p>

                <p class="dk-label">Windows Server 2019, 2022 or 2025 (native, no Docker). Run in Windows PowerShell as Administrator.</p>
                <div class="dk-code"><pre><code>&amp; ([scriptblock]::Create((irm https://raw.githubusercontent.com/visezion/DMS/main/deploy/windows/install.ps1))) -Url https://dms.example.org -Ref main</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <p>Options: <code>-Dir</code> (default <code>C:\DMS</code>), <code>-Port</code>, <code>-Database sqlite|pgsql</code> (use <code>pgsql</code> for production), <code>-WithIdentity</code>, <code>-EnableTls</code> (run it after the setup wizard). Use the same ref in the address and in <code>-Ref</code>; for a live server use a stable release tag such as <code>v0.9.0</code>. Details: <code>deploy/windows/README.md</code>.</p>

                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Note</strong>When the installer ends, open <code>/setup</code> on the server, enter the one-time setup token and finish the wizard: organization, first administrator with authenticator-app MFA, server address, and certificates. Then sign in at <code>/admin</code>.</div></x-ui.alert>

                <h3 id="versions">Versions and upgrades</h3>
                <p>DMS is released in versions (MAJOR.MINOR.PATCH, listed in <code>CHANGELOG.md</code>). A server installs only stable releases.</p>
                <ul>
                    <li><strong>Stable release:</strong> a tag <code>vX.Y.Z</code> on GitHub, published only after every test and check passed. Pre-releases (<code>v1.0.0-rc.1</code>) and branches are for test servers.</li>
                    <li><strong>Check:</strong> <code>sudo dmsctl version</code> shows the installed version and the newest stable release.</li>
                    <li><strong>Upgrade:</strong> <code>sudo dmsctl upgrade</code> installs the newest stable release: free-disk check, database dump, build, migrations, a health check that includes the sign-in page, and the previous version back if something fails. Afterwards it removes unused image layers and old build cache and keeps the newest 10 pre-upgrade dumps.</li>
                    <li><strong>Going back:</strong> downgrades are refused, because database changes are not undone. Restore a backup made with the older version instead.</li>
                    <li><strong>From GitHub:</strong> an organization can let GitHub install each stable release on its server after a person approves it (<code>docs/RELEASING.md</code>). It is off until configured.</li>
                </ul>
                <p>Try every new release on a test server first, and read its changelog.</p>

                <details class="dk-details">
                    <summary>For developers: run from source</summary>
                    <div class="dk-grid dk-grid-2" style="margin-top:.6rem">
                        <div>
                            <p class="dk-label">Backend (Laravel)</p>
                            <div class="dk-code"><pre><code>cd backend
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve</code></pre><button type="button" data-docs-copy>Copy</button></div>
                        </div>
                        <div>
                            <p class="dk-label">Agent (.NET 8)</p>
                            <div class="dk-code"><pre><code>cd agent
dotnet restore .\src\Dms.Agent.Service\Dms.Agent.Service.csproj
dotnet publish .\src\Dms.Agent.Service\Dms.Agent.Service.csproj -c Release -r win-x64 -p:PublishSingleFile=true -o .\dist\manual-test</code></pre><button type="button" data-docs-copy>Copy</button></div>
                        </div>
                    </div>
                </details>

                <h3 id="before-enroll">2. Prepare the server before you enroll PCs</h3>
                <p>Do these once, in this order. The install command for a PC is made from the active agent release and the server certificate, so both must be ready first.</p>
                <ol class="dk-steps">
                    <li><strong>Finish the setup wizard.</strong> Open <code>/setup</code>, create the first administrator with MFA, enter every address PCs will use to reach the server (a DNS name, the LAN IP, or both) and choose the internal CA.</li>
                    <li><strong>Switch the server to production mode (HTTPS only).</strong> On Ubuntu run <code>sudo dmsctl mode production</code>, or open <code>sudo dms-setup</code> and choose Configure Integrations, then Server mode (Windows Server: install with <code>-EnableTls</code>). From then on open the dashboard with <code>https://</code>. See <a href="#server-mode">Server mode</a>.</li>
                    <li><strong>Check that the server certificate covers the address PCs use.</strong> Open <strong>Settings, Certificates and trust</strong> and compare its addresses with the address in the install command. If one is missing, issue the server certificate again with every address, then reload the proxy. The agent refuses a certificate made for another address, for example a certificate for a name when the command uses the IP.</li>
                    <li><strong>Check the agent trust root.</strong> It is the key every PC pins to verify the commands of this server, and it is created for you by the install and the setup wizard. Open <strong>Settings, Certificates and trust</strong>: the card <em>Agent trust root</em> must show a key id (on the server: <code>sudo dmsctl status</code> prints it). If it says that none exists, create it there. Without it every job on a new PC fails with <code>E_SIG_UNKNOWN_KID</code> and Agent delivery refuses to build an installer. A PC installed before the root existed must be reinstalled with an installer built afterwards.</li>
                    <li><strong>Build the agent.</strong> Open <strong>Agent delivery</strong> (<code>https://&lt;your server&gt;/admin/agent</code>), keep <strong>Activate after build</strong> ticked and click <strong>Build and Register</strong>. Keep the tab open until it finishes. You can also use <strong>Upload Release</strong> and then <strong>Make Active</strong>.</li>
                    <li><strong>Check that one release is Active</strong> in the Agent Releases table. Enroll Devices makes install commands only from the active release.</li>
                    <li><strong>Run Connectivity Test</strong> on Agent delivery. It checks from the server that the agent endpoints answer.</li>
                    <li><strong>Open the network path.</strong> PCs must reach the server on TCP 443 (port 80 only redirects to 443). Use a DNS name the PCs can resolve or the LAN IP of the server, never localhost.</li>
                    <li><strong>Optional: create a group</strong> in Groups, for example one per lab room, so new PCs can go straight into it.</li>
                    <li><strong>Optional: printing.</strong> If you will deploy printers, you need agent 1.10.0 or newer and a CUPS or Samba print server of your own. See <a href="#guide-printing">Printing</a>. It can wait until the first PCs are enrolled.</li>
                </ol>
                <p class="dk-label">Ubuntu: check and fix the certificate addresses from a terminal</p>
                <div class="dk-code"><pre><code>sudo dmsctl exec php artisan dms:pki status
sudo dmsctl exec php artisan dms:pki issue-server --host=dms.example.org --host=10.0.0.5
sudo dmsctl reload-proxy</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <p>List every address with <code>--host</code>: the new certificate replaces the old list.</p>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Before you run a command on a PC</strong>A red box "The server certificate does not cover this address" on Enroll Devices or Agent delivery means the PCs would install the agent and never connect: fix the certificate first. Make a new command after you change the certificate or build a new agent, because an old command keeps the old values. For a test lab without HTTPS, Enroll Devices has a lab-only box that allows plain HTTP on that PC; never use it for real PCs.</div></x-ui.alert>

                <h3 id="enroll-pc">3. Enroll a PC</h3>
                <ol class="dk-steps">
                    <li>Open <strong>Enroll Devices</strong> in the console (<code>/admin/enroll-devices</code>).</li>
                    <li>Click <strong>One-Click Install Agent</strong>. DMS makes a fresh enrollment token and opens a signed PowerShell script.</li>
                    <li>On the PC, open PowerShell <strong>as Administrator</strong> and run the script. The agent enrolls, starts its Windows service and begins to check in.</li>
                    <li>Open the Devices page. The PC appears within minutes. Add it to a group so it receives policies and packages.</li>
                </ol>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Nothing is pushed to a PC for you</strong>On Network, Unknown devices, "How to enroll" only opens Enroll Devices. You must run the generated command on the PC yourself, as administrator. If the PC cannot reach the install address, use a LAN IP or a DNS name that the PC can resolve.</div></x-ui.alert>

                <h3 id="first-policy">4. Make your first policy</h3>
                <ol class="dk-steps">
                    <li>Open the Groups page, create a group (for example "Lab - Floor 2") and add the enrolled PCs.</li>
                    <li>Open the Policies page or the Catalog and pick a ready-made rule, for example "Disable Control Panel".</li>
                    <li>Assign the policy version to the group.</li>
                    <li>Open the Jobs page to confirm it ran on each PC. Remove the assignment later and cleanup logic restores the previous setting where supported.</li>
                </ol>
                <p>Next: read the guide for the module you need, such as <a href="#workstation-protection">Protection (DMS Freeze)</a> or <a href="#guide-windows-signin">Windows sign-in</a>.</p>
            </section>

            <section id="project-capabilities" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Getting started</p>
                <h2>What DMS can do</h2>
                <p class="dk-lead">The core capabilities, each with a simple example.</p>
                <div class="dk-grid dk-grid-2">
                    @foreach($capabilities as $capability)
                        <div class="dk-tile">
                            <p class="dk-tile-title">{{ $capability['title'] }}</p>
                            <p>{{ $capability['meaning'] }}</p>
                            <p class="dk-muted">Example: {{ $capability['example'] }}</p>
                        </div>
                    @endforeach
                </div>
            </section>

            {{-- ===================== GUIDES ===================== --}}
            <section id="guide-devices" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Devices and the agent</h2>
                <p class="dk-lead">The DMS agent is a Windows service on each PC. It enrolls once, then checks in for work and reports results.</p>
                <ul class="dk-list">
                    <li><strong>Devices</strong> (<code>/admin/devices</code>) lists hostname, status, agent version and last check-in. Open a device for inventory, network data, assignments and queued actions.</li>
                    <li><strong>Cards or list</strong>: the two buttons next to Search on Devices show the devices as cards or as a compact list with Details and a menu for Re-enroll, Delete and Force Delete. The choice is kept in this browser.</li>
                    <li>From a device you can re-enroll, reboot, uninstall the agent, remove assignments or queue a one-off action.</li>
                    <li><strong>Groups</strong> collect devices so you assign policies and packages once. The kiosk lockdown bundle combines several policies for labs and kiosks.</li>
                    <li><strong>Software Packages</strong> hold versions with hashes, detection rules and install arguments. Deploy a version to a device, a group or all devices, and follow it in Jobs.</li>
                    <li><strong>App catalog</strong> (Software Packages, App catalog): common free apps such as Chrome, Firefox, 7-Zip, VLC, LibreOffice and VS Code. Add creates a winget package that installs for the whole PC; any other winget id can be added too. The PCs need internet access and App Installer (winget).</li>
                    <li><strong>Import from URL</strong>: paste an installer's download link. DMS downloads the MSI or EXE onto its server, checks it, recognizes Inno Setup, NSIS, WiX and Squirrel installers and suggests the silent switches. PCs then download the file from DMS, also without internet access.</li>
                    <li>A version's detection check (file, product_code, registry key path|value name|expected value, version file path|minimum version) tells the PC whether the install really worked.</li>
                    <li><strong>Agent Delivery</strong> uploads or auto-builds agent releases, activates them, creates installers, pushes updates and tests connectivity. Autobuild needs the .NET SDK 10.x (x64) on the build host.</li>
                    <li><strong>Branch relays</strong> (Devices, Branch relays) let remote sites check in through a local relay and deliver results later, up to 7 days after the device signed them. See the log entry "Branch relays" below.</li>
                </ul>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Tip</strong>Test an agent release on one pilot device first. Verify clean check-ins, then push the update to the rest.</div></x-ui.alert>
            </section>

            <section id="workstation-protection" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Protection (DMS Freeze)</h2>
                <p class="dk-lead">Workstation Protection (DMS Freeze) is reboot-to-restore protection for lab and office PCs: protected volumes return to their baseline at every restart. This module shows the state devices report, sends commands to them and schedules the maintenance windows in which changes may last. Pages live under <span class="dk-path">/admin/protection/*</span>.</p>

                <h3>Choose a protection provider</h3>
                <p>When you create or edit a protection policy, you can choose only these two providers.</p>
                <div class="dk-grid dk-grid-2">
                    <div class="dk-tile">
                        <p class="dk-tile-title">DMS Native Protection <x-ui.badge tone="warning" label="Experimental" /></p>
                        <p>Wire id <code>vhdx</code>. Windows boots from a protected virtual disk and a disposable child disk. For Windows Pro PCs.</p>
                        <p class="dk-muted">Not production-ready. BitLocker is not available with it. Test on a spare lab PC with a full disk backup first.</p>
                    </div>
                    <div class="dk-tile">
                        <p class="dk-tile-title">Microsoft UWF <x-ui.badge tone="neutral" label="Optional" /></p>
                        <p>Wire id <code>uwf</code>. Windows' own Unified Write Filter. Works only on Enterprise, Education and IoT editions.</p>
                        <p class="dk-muted">A UWF rule on an edition without UWF stays non-compliant with the reason "not supported on this Windows edition".</p>
                        <p class="dk-muted">Needs almost no extra disk space, so it suits PCs with little free space. A PC that can use it and is not protected yet says so on its page. DMS Native Protection cannot be installed on a PC while UWF protects it. Use the preset "Microsoft UWF: Freeze C:", not "Older UWF setup (agent only)", and never both on one PC. Not tested on a real Windows Education or Enterprise PC yet.</p>
                        <p class="dk-muted">Without a policy: tick PCs on the Computers page and choose from the Microsoft UWF group: set up and freeze C:, freeze now or at the next restart, unfreeze now or at the next restart. On a PC where the UWF feature is off, the first setup turns it on and asks for a restart; restart the PC and run the setup again. PCs UWF cannot serve are skipped and listed before you confirm. The UWF group only appears for PCs whose Windows edition has UWF.</p>
                    </div>
                </div>
                <p>Auto, DMS Kernel Protection (<code>native</code>) and DMS Recovery are hidden from policy choices. Existing policies that use them keep working, and the Volume Management page still shows and manages them.</p>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Experimental: DMS Native Protection</strong>It is not production-ready. Do not describe it as tamper-proof. On real hardware it has been tried once: a Windows 11 Pro PC was converted, installed and started protected. Treat first deployments as pilots on a few devices.</div></x-ui.alert>

                <h3 id="native-install">Install DMS Native Protection from a PC page</h3>
                <ul class="dk-list">
                    <li><strong>Ready, not protected.</strong> A Windows Pro PC that has the engine but not the Windows Unified Write Filter shows <strong>Ready for DMS Native Protection</strong>. It is still not protected and stays under Needs attention. Open <strong>Install DMS Native Protection on this PC</strong>, press Check this PC, then install (experimental).</li>
                    <li><strong>Progress.</strong> While the install runs, the page shows a progress bar with the percent, the current phase in plain words, when the PC last reported and how long the install has been running. After more than 15 minutes without a report, the page says so.</li>
                    <li><strong>Disk space.</strong> Convert needs free space of about 1.7 times the space Windows uses now. The original Windows is kept as the recovery system, so Windows is stored twice.</li>
                    <li><strong>VPN.</strong> If the adapter that carries the traffic to DMS looks like a VPN, the page warns you. After each protected restart such a PC stays offline in DMS until someone signs in and connects the VPN.</li>
                    <li><strong>Engine not running.</strong> A PC that says it is protected while its protection engine is not running, or whose clean disk for the next restart is not ready, for more than 10 minutes (both are normal for a moment after every restart), shows a red warning and counts under Needs attention, never as plainly Protected. Restart the PC; if it persists, collect diagnostics with Diagnose this PC.</li>
                    <li><strong>Tested so far.</strong> On one Windows 11 Pro PC: convert (installed and started protected), freeze (a program installed while frozen was gone after a restart), maintenance (a program installed in the window stayed after frozen restarts) and recovery boot (back on the protected disk after a local restart). Not tested yet: uninstall on that PC, and Install from image on real hardware.</li>
                </ul>

                <h3>Before you use it</h3>
                <ol class="dk-steps">
                    <li><strong>Run <code>php artisan migrate</code>.</strong> The module adds its own tables and the five protection permissions. Roles with super-admin receive them.</li>
                    <li><strong>Keep the scheduler running.</strong> Add a cron job (Linux) or Task Scheduler entry (Windows) that runs <code>php artisan schedule:run</code> every minute. Without it, maintenance schedules never open a window, and a missed window is recorded as missed, never run late.</li>
                    <li><strong>Set the artifact base URL</strong> in Protection Settings to an address client PCs can reach. Engine and package downloads use it, and a link to localhost is refused.</li>
                    <li><strong>Grant the permissions</strong> to the roles that need them (below). Pages and buttons hide what a user may not do.</li>
                </ol>

                <h3>What is not available</h3>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">The native kernel driver is test-signed and lab only.</strong>It loads only where Windows test signing is on and arrives inside an engine release (driver/driver.json). It has no file or registry exclusions, commit or servicing mode: the server refuses a configuration that asks for them. Production needs an attestation-signed driver (EV certificate and Microsoft Partner Center).</div></x-ui.alert>
                <p>The native driver can protect C: on Windows 10 and 11 Pro and every other edition when the device reports the system_volume capability. Today it is test-signed (lab VMs only); production needs an attestation-signed driver. This applies to devices configured before the driver was hidden from policy choices.</p>
                <p>Nothing has been validated on a physical Windows machine yet. Treat first deployments as pilots on a few devices.</p>

                <h3>The thirteen pages</h3>
                <div class="dk-grid dk-grid-2">
                    @foreach($protectionPages as $page)
                        <div class="dk-tile">
                            <p class="dk-tile-title">{{ $page['title'] }}</p>
                            <p><span class="dk-path">{{ $page['path'] }}</span></p>
                            <p>{{ $page['meaning'] }}</p>
                            <p class="dk-muted">Needs: {{ $page['permission'] }}</p>
                        </div>
                    @endforeach
                </div>

                <h3>Permissions</h3>
                <ul class="dk-list">
                    @foreach($protectionPermissions as $permission)
                        <li><code>{{ $permission['slug'] }}</code>: {{ $permission['grants'] }}</li>
                    @endforeach
                </ul>

                <h3>Safe operation</h3>
                <ul class="dk-list">
                    @foreach($protectionSafety as $note)
                        <li>{{ $note }}</li>
                    @endforeach
                </ul>

                <h3>Example: update software on a protected lab</h3>
                <ol class="dk-steps">
                    <li>Add the package version on Software Packages, then create a schedule on Maintenance Schedules (target: the lab group, task: install that version, a window outside session hours).</li>
                    <li>Optionally add a blackout period for busy periods. At the window each device thaws, installs, and is frozen again; the engine re-freezes it at the deadline even if this server is unreachable.</li>
                    <li>Follow the run on the schedule's history, and on Protection Events. A device that was offline simply starts when it checks in inside the window.</li>
                </ol>
            </section>

            <section id="guide-windows-signin" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Windows sign-in and domain join</h2>
                <p class="dk-lead">Let people sign in to Windows PCs with their directory account (OpenLDAP behind Samba AD). Open <strong>Windows sign-in</strong> in the Directory area to manage the service.</p>
                <ul class="dk-list">
                    <li>The <strong>Organization sign-in tile</strong> (package 0.2.2) appears only on domain-joined PCs. Installing it on a PC that is not joined is refused.</li>
                    <li>Local accounts still work. On the sign-in screen choose <strong>Other user</strong> and type <code>.\name</code>.</li>
                </ul>
                <h3>Join a computer to the domain</h3>
                <p><strong>From DMS (recommended):</strong> on the Windows sign-in service page, in the card <strong>Join a computer to the domain</strong>, choose the computer and, if you like, the OU for a new computer account, then press <strong>Join to the domain</strong>.</p>
                <ul class="dk-list">
                    <li>The domain controller prepares the join for the computer's name (offline domain join). DMS sends it encrypted to a one-time key of that computer only, once. No domain password reaches the computer and nobody has to go to it.</li>
                    <li>The agent joins the computer at its next check-in and restarts it about a minute later. A computer that already has an account in the domain keeps it, in its OU.</li>
                    <li>It needs agent 1.15.11 or newer, a Samba AD connection with Group Policy access, and a name of 1 to 15 letters, digits or dashes. A computer protected by DMS Freeze must be thawed first. The card lists the computers that cannot be joined now and why.</li>
                    <li>After the restart the computer must find the domain through its DNS servers. If its network does not hand out the domain controller as DNS server, set it first (for example with a DNS rule in a policy).</li>
                </ul>
                <p><strong>On the computer:</strong></p>
                <ol class="dk-steps">
                    <li>Open the Windows sign-in service page and find the card <strong>Join a computer to the domain</strong>.</li>
                    <li>If DMS Freeze protects the PC, <strong>thaw it first</strong>. Otherwise it forgets the join at the next restart.</li>
                    <li>Copy the command. On the PC, run it in PowerShell as administrator. It sets the PC's DNS to the domain controller, runs <code>Add-Computer</code> and restarts the PC.</li>
                    <li>When Windows asks, type the password of the join account. The password is prompted and is never part of the command.</li>
                    <li>After the restart the agent reports the PC as domain-joined at its next check-in. Now you can install the sign-in tile.</li>
                </ol>
                <h3 id="signin-availability">When DMS cannot be reached</h3>
                <p>Choose the behavior in <strong>Windows sign-in, Settings, If the service is unreachable</strong>, then press <strong>Configure</strong> for the PCs. Changing a password never falls back: it always needs DMS.</p>
                <ul class="dk-list">
                    <li><strong>Deny</strong> (default, recommended): the tile says the sign-in service is unavailable and nobody signs in with it. Nothing is checked against a stale copy of the password.</li>
                    <li><strong>Offline grace</strong>: a person who DMS verified successfully on <em>this</em> PC within the last N hours (1 to 720, default 24) can still sign in. The PC keeps only a keyed hash of the user name and a time, protected by Windows, readable by the system only, never a password or password hash. Anyone else is denied.</li>
                    <li><strong>Native</strong> (legacy, insecure): Windows signs people in without any OpenLDAP check, using the older password in the domain or cached credentials. Choosing it needs an explicit confirmation. A person who was disabled or whose password was changed can still get in.</li>
                    <li>Local accounts (<code>.\name</code> or <code>COMPUTERNAME\name</code>, for example the DMS-managed administrator) always sign in through Windows itself, in every mode, so emergency access is never locked out.</li>
                    <li>Windows can still accept <strong>cached domain logons</strong> through its own sign-in option. Deny only governs the DMS tile; turn on <strong>Organization sign-in only</strong> to hide the other options, and lower the Group Policy <em>Interactive logon: Number of previous logons to cache</em> (CachedLogonsCount, 0 disables cached logons) if cached logons must stop too.</li>
                    <li>Older sign-in software that does not know these modes stays strict: it receives Deny instead of Offline grace, and an unknown value always means Deny.</li>
                </ul>
                <h3 id="signin-multi-dc">Several domain controllers and new accounts</h3>
                <ul class="dk-list">
                    <li>After DMS sets a password on the domain controller it writes to, it also sets it (and the sync marker) on every other reachable domain controller, in parallel, with a short limit per controller, so Windows does not meet a controller that has not replicated yet. Failures are counted in the sign-in record (<code>ad_replicas_ok</code>, <code>ad_replicas_failed</code>) and never block the sign-in. Set the list or switch it off in the Samba AD connection.</li>
                    <li>A new person's account is created disabled and enabled together with the first password. If that second step failed before, the account used to stay disabled. Now an account that DMS created, is disabled and has no sync marker is finished at the next sign-in. A disabled account with any marker (for example <code>dms-off:</code>) or one an administrator disabled stays refused.</li>
                    <li>If the Samba AD connection names a <strong>password policy group</strong>, a new person is added to it before the first password is set, so the password policy applies to it.</li>
                </ul>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Note</strong>If Windows says the domain does not exist, the PC cannot find the domain controller. Check that its DNS points to a domain controller.</div></x-ui.alert>
                <h3 id="guide-account-lifecycle">When someone leaves: the account lifecycle</h3>
                <p>The first DMS sign-in creates a Samba AD account with the person's OpenLDAP password. Without the account lifecycle, that account keeps working after the person is disabled or deleted in OpenLDAP, through the normal Windows sign-in, Remote Desktop and file shares. Open <strong>Windows sign-in</strong>, <strong>Account lifecycle</strong>.</p>
                <ol class="dk-steps">
                    <li>Make sure the directory sync of the OpenLDAP connection runs (Directory, Sync). The lifecycle only acts on a recent sync that finished without being stopped.</li>
                    <li>Press <strong>Preview now</strong> and read the list: who would be disabled, who enabled again, which accounts are orphans.</li>
                    <li>Choose <strong>Make the changes</strong> and save. DMS then runs every 15 minutes (you choose) and right after each sync. The account of a person who is disabled, suspended or deleted in OpenLDAP is disabled in AD; when the person is active again, the account is enabled again.</li>
                    <li>Optionally sign people out of the computers they used in the last 12 hours (agent 1.9.0 or newer), move disabled accounts to a quarantine OU, or disable orphan accounts after a grace period.</li>
                </ol>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Limits</strong>A computer that is offline can still sign a person in with cached Windows credentials until it reaches a domain controller, and Kerberos tickets already issued stay valid until they expire (normally up to 10 hours). DMS never deletes files or Windows profiles, never enables an account someone else disabled, and stops when a run would disable more accounts than the safety limit.</div></x-ui.alert>

                <h3 id="identity-openldap-data">OpenLDAP groups, locks and expiry</h3>
                <p>The directory source reads more than people and their DN groups. In <strong>Settings, Integrations</strong>, open the OpenLDAP directory source:</p>
                <ul class="dk-list">
                    <li><strong>Groups: member attribute(s)</strong>: list every attribute your groups use, for example <code>member, uniqueMember, memberUid</code>. DN values are matched to people and nested groups; plain values (memberUid) are matched to user names; the optional <code>#'…'B</code> part of uniqueMember is ignored. People whose primary <code>gidNumber</code> equals a posixGroup's are members too.</li>
                    <li><strong>Password-policy lock</strong> (default <code>pwdAccountLockedTime</code>): an administrator lock disables the person in DMS (and so, through the lifecycle, in AD). A temporary lockout after wrong passwords does not; it ends by itself.</li>
                    <li><strong>Account expiry</strong> (default <code>accountExpires</code>; use <code>shadowExpire</code> or any date attribute on OpenLDAP): an expired account is treated as disabled.</li>
                    <li><strong>Extra attributes to copy</strong>, for example <code>department, employeeType</code>: shown on the person's page under From the directory and usable as <code>attr.&lt;name&gt;</code> in dynamic groups and role rules (with "has the value" for attributes with several values). Password attributes are never read.</li>
                </ul>

                <h3 id="identity-role-rules">Different settings per role: role rules</h3>
                <p>To give participants, hosts and staff different user settings on the same PC, put their Samba AD accounts in different OUs or groups and target Group Policy at those. Open <strong>Windows sign-in</strong>, <strong>Role rules</strong>.</p>
                <ol class="dk-steps">
                    <li>Add a rule, for example <em translate="no">Contractors</em>: when <code>attr.employeeType</code> has the value <code>contractor</code>, target OU <code>Contractors</code>, group <code>DMS Contractors</code>. Conditions can also use a synced directory group (<code>group</code>, nested membership counts) or the user name. Exceptions skip the rule for some people.</li>
                    <li>Use <strong>Test a person</strong> to check what one person gets.</li>
                    <li>On <strong>Account lifecycle</strong>, press <strong>Preview now</strong>: the report lists every move and group change. With "Make the changes" on, the next run creates the OUs inside the managed OU and the groups in <code>OU=DMS Groups</code>, moves the accounts and fills the groups.</li>
                    <li>In <strong>Group Policy</strong>, link user GPOs to the role OUs, or filter them by the DMS groups.</li>
                </ol>
                <ul class="dk-list">
                    <li>Lowest priority number first: the first matching rule with a target OU decides the OU; the groups of all matching rules are combined.</li>
                    <li>DMS moves only accounts in the managed OU itself, in a rule's OU, or where DMS put them. An account someone moved elsewhere stays and is reported. Disabled accounts and the quarantine OU are left alone.</li>
                    <li>DMS removes only group members it added. Members someone added by hand stay. Groups and OUs are never deleted. Built-in AD groups (Domain Admins, Administrators and so on) can never be used.</li>
                    <li>A new account created at the first DMS sign-in starts in the managed OU and moves to its role OU at the next lifecycle run.</li>
                    <li>Moves and group changes have their own safety limit (the same numbers as the lifecycle). A rule change that would move many people stops; disabling leavers still goes ahead.</li>
                </ul>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Administrator rights need a password confirmation</strong>Tick "This rule gives administrator rights" when a rule's group is made a local administrator through Group Policy (groups named with admin, operator, owner, root or sudo are always treated so). Such a rule must require a named directory group or list the people, an attribute alone is refused, and it takes effect only after someone with the <code>identity.roles.approve</code> permission confirms it with their password. Changing who it matches or what it gives needs a new confirmation, and DMS takes its memberships away until then.</div></x-ui.alert>
                <p>Run the automatic setup again (Group Policy, Domain connection, tick Account lifecycle account) once, so the lifecycle account gets its rights on <code>OU=DMS Groups</code>.</p>

                <h3 id="signin-sealed">Sealed secret delivery, token and key rotation</h3>
                <p>The sign-in service gets the directory account passwords from DMS only in sealed form. At its first start it creates its own key pair and registers the public key with DMS. From then on DMS encrypts the passwords to that key and every request from the service is signed, so listening on the local connection or holding a copied token is not enough to read the passwords.</p>
                <ul class="dk-list">
                    <li>On the Windows sign-in service page, the card Sealed secret delivery shows the key fingerprint. Compare it with the line Sealed delivery key in the service log, then press Confirm fingerprint.</li>
                    <li>Create a new token, Rotate the key, or Rotate token and key whenever you want. The running service picks the new values up by itself and the old ones keep working for 10 minutes.</li>
                    <li>Revoke delivery stops everything at once: the token and the key are wiped. Turn the service on again to enrol it with new ones.</li>
                    <li>Every rotation and revocation is written to the audit log. Passwords and keys never are.</li>
                </ul>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Legacy unsealed delivery</strong>Installs that existed before this feature have the switch Allow legacy unsealed delivery on, so an old service keeps working, and the page shows a warning while it is on. Update the service, wait until a key is shown, then switch it off. New installs start with it off.</div></x-ui.alert>
            </section>

            <section id="guide-group-policy" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Group Policy (Samba AD)</h2>
                <p class="dk-lead">Manage the domain's native Group Policy from DMS: GPOs, their settings, links, OUs and which PCs applied them. Nothing is done on the domain controller by hand. The <strong>Group Policy</strong> menu exists only while a Samba AD connection is enabled; without one its pages answer "not found".</p>

                <h3 id="gpo-connect">1. Connect once</h3>
                <ol class="dk-steps">
                    <li>In <strong>Settings, Integrations</strong> add a <strong>Samba AD</strong> connection (domain controllers, base DN, realm, NetBIOS name) and enable it.</li>
                    <li>In the same connection, <strong>Where samba-tool runs</strong>: keep "local" on a Linux or Docker DMS server (the image includes the Samba tools; the server needs TCP 389 and 445 to the DC). On a Windows DMS server choose "ssh" and give an existing SSH login (a normal user, no sudo) of a Linux host with the Samba tools; a domain controller works.</li>
                    <li>Open <strong>Group Policy, Domain connection</strong>.</li>
                    <li>For SSH, press <strong>Read the host key</strong>, compare the fingerprint with the server's own key, then press <strong>Trust this host key</strong>. DMS refuses to connect if the key ever changes.</li>
                    <li>Press <strong>Set up</strong> and type the domain's built-in <strong>Administrator</strong> login. DMS creates the OU "DMS Service Accounts" and its Windows sign-in account with only the rights it needs, and keeps the Administrator login encrypted for Group Policy. Tick <strong>Account lifecycle account</strong> for the account that disables leavers, and <strong>Password policy for people who sign in with DMS</strong> so their passwords follow OpenLDAP without relaxing the rules of the whole domain.</li>
                </ol>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Why the Administrator login</strong>Samba 4.19 writes GPO files correctly only for the built-in Administrator (RID 500). A separate account, even in Domain Admins, is refused or leaves a broken GPO. Setup checks that the login really is that account.</div></x-ui.alert>
                <p>Copy a GPO: on its Status tab, Copy makes a new, unlinked GPO with its registry settings (Administrative Templates). Security settings, scripts and software installation are not copied.</p>
                <h3 id="gpo-unlock">Not storing the Administrator password</h3>
                <p>Tick <strong>Do not store the password: unlock per session</strong> during setup, or press <strong>Remove the stored password</strong> on the Domain connection page. DMS then keeps only the user name. The Group Policy pages say changes are locked; type the Administrator password and press <strong>Unlock changes</strong>. DMS checks it with the domain controller and keeps it encrypted in your session for 15 minutes (you can change this), then forgets it. <strong>Lock now</strong> forgets it at once. Other people and scheduled tasks never use your unlock.</p>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Imaging needs the stored password</strong>Re-imaging a PC rejoins it to the domain without anybody signed in to DMS, so it cannot use an unlock. Keep the password stored if you re-image PCs with DMS.</div></x-ui.alert>

                <h3 id="gpo-pages">2. Pages</h3>
                <ul class="dk-list">
                    <li><strong>Group Policy objects:</strong> every GPO with status, version, links, how many PCs applied it and conflict warnings. Create, rename, turn the computer or user part on or off, and delete (DMS takes a backup first; type the name to confirm). Default Domain Policy and Default Domain Controllers Policy are read-only.</li>
                    <li><strong>GPO detail, Settings tab:</strong> add, change or remove settings from the ready-made list (for example Disable CMD, Task Manager, Registry Editor, Control Panel, Run; block USB storage and AutoPlay; Windows Update, Defender, telemetry, Remote Desktop, OneDrive) or as an advanced registry entry. If someone changed the GPO elsewhere since you opened it, saving is refused so nothing is overwritten.</li>
                    <li><strong>Organization:</strong> the domain's OU tree with the PCs in each OU and the GPOs that apply to them. See the next section.</li>
                    <li><strong>Settings list:</strong> add, edit and delete your own ready-made settings next to the built-in ones, and import Administrative Templates (an ADMX file with its ADML file): their settings appear in every GPO under Imported Administrative Templates, grouped by the template's categories.</li>
                    <li><strong>GPO detail, Filtering tab:</strong> choose the security groups the GPO applies to (instead of Authenticated Users) and a WMI filter. Computers always keep read access to the GPO, so their own settings keep working. Built-in GPOs are never changed.</li>
                    <li><strong>WMI filters:</strong> create filters such as "Windows 11 only" (WQL queries each PC runs); link one to a GPO on its Filtering tab. A filter a GPO uses cannot be deleted.</li>
                    <li><strong>Export and import:</strong> download a GPO as a DMS file (Status and name tab) and import it as a new GPO here or in another DMS, with its security filtering and WMI filter if you want; or import the Registry.pol of a Windows GPMC backup.</li>
                    <li><strong>History:</strong> every change with who, when, before and after, and whether it worked. Passwords never appear.</li>
                    <li><strong>PCs:</strong> on Device Detail and on the GPO's PCs tab. <strong>Refresh Group Policy now</strong> runs <code>gpupdate</code> on the PC and <strong>Collect report</strong> runs <code>gpresult</code>: applied and denied GPOs, with the reason. Needs agent 1.7.9 or later on a domain-joined PC. Reports are refreshed daily by themselves.</li>
                    <li>The refresh applies computer settings at once. User settings reach a person at the next sign-in or at Windows' own background refresh, about every 90 minutes, so a new user GPO can be missing from the report until then.</li>
                </ul>

                <h3 id="gpo-organisation">3. Organization: OUs, PCs and GPOs</h3>
                <p>Open <strong>Group Policy, Organization</strong>. On the left is the OU tree: each OU shows how many PCs it holds (with the OUs inside it) and how many GPOs are linked to it. Find an OU by name, and open or close branches; the tree remembers what you closed. Pick an OU to open it on the right.</p>
                <ul class="dk-list">
                    <li><strong>Header:</strong> where the OU sits, its counts, and Rename, Move (with everything inside it), Block inheritance, Refresh Group Policy and Collect reports on its PCs, and Delete (only an empty OU).</li>
                    <li><strong>PCs in this OU:</strong> each PC with whether DMS manages it and if it is online, and a Move to list. <strong>Add PCs to this OU</strong> lists the computers elsewhere in the domain: tick them (up to 25) and add them in one go. A PC appears once it has joined the domain. <strong>Computers in no OU</strong> (under the tree) are the ones that only get the domain's GPOs.</li>
                    <li><strong>Group Policy:</strong> <em>Linked here</em> lists the OU's own links with order, Enforce, Turn off and Unlink. Link an existing GPO, or type a name and press <strong>Create and link</strong> to make a new GPO for the OU and open it to add settings. <em>That apply to PCs here</em> lists every GPO a PC in the OU gets, in precedence order (1 wins), and where each one comes from.</li>
                    <li><strong>OUs inside:</strong> create one OU, or press <strong>Create several OUs at once</strong> and write one name per line, indenting an OU to put it inside the one above. OUs that already exist are kept; <strong>Use the organization example</strong> fills in a ready structure to adjust.</li>
                </ul>
                <p>Example structure for an organization:</p>
                <div class="dk-code"><pre><code>Computer Rooms
    Training Room
    Open Lab
Staff
    Management
    Administration
Users
    Team A
    Team B</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Safe by design</strong>The Domain Controllers OU and the OUs DMS uses are never renamed, moved or deleted, domain controllers are never moved, and links on the whole domain or the Domain Controllers OU ask for confirmation. Every change is in History.</div></x-ui.alert>

                <h3 id="gpo-permissions">Permissions</h3>
                <ul class="dk-list">
                    <li><code>gpo.view</code>: see GPOs, the Organization page, history and reports.</li>
                    <li><code>gpo.manage</code>: every change, the domain connection and PC refresh or report.</li>
                </ul>

                <h3 id="gpo-example">Example: block the command prompt for users</h3>
                <ol class="dk-steps">
                    <li>Create the GPO "Users - restrictions".</li>
                    <li>On its Settings tab add <strong>Prevent access to the command prompt</strong> (a user setting) and press Save settings.</li>
                    <li>On <strong>Organization</strong> open the users' OU and link it under <strong>Link a GPO here</strong> (or make the GPO right there with <strong>Create and link</strong>).</li>
                    <li>On the PC's Device Detail press <strong>Refresh Group Policy now</strong>, then check the report: the GPO is listed as applied. A user who signs in can no longer open cmd.</li>
                </ol>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">DMS policies and GPOs</strong>If a DMS policy and a GPO set the same registry value they overwrite each other. Both pages show a conflict warning, with how many PCs get both (a conflict on PCs the GPO does not reach is shown but not counted); keep each setting in one place. The policy page also warns when another DMS policy sets the same value differently. On a frozen PC a refresh lasts only until the next restart unless it runs in a maintenance window.</div></x-ui.alert>
            </section>

            <section id="guide-imaging" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Windows images (Imaging)</h2>
                <p class="dk-lead">Keep standard Windows images with numbered versions, for example one per lab. Open <strong>Windows images</strong> under Software and updates.</p>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Pilot</strong>Re-imaging, capture, USB kits, group images and the sealed agent are built. Until <strong>Readiness</strong> shows every check passed on a test machine and a physical pilot PC, treat Imaging as a pilot and keep a way back (a snapshot or nothing needed on drive C:).</div></x-ui.alert>

                <h3 id="imaging-add">Add your first image</h3>
                <ol class="dk-steps">
                    <li>Create an image, for example "Lab 2 - Windows 11 Education", with its architecture.</li>
                    <li>On its page, upload a WIM file. A Windows ISO contains <code>sources\install.wim</code> (an <code>install.esd</code> must first be exported to WIM with DISM). Big files are sent in pieces: if the upload stops, choose the same file again and it continues. For very large files copy the WIM to <code>storage/app/imaging/incoming/</code> on the server and use <strong>Register a file already on the server</strong>.</li>
                    <li>Wait until the file shows <strong>checked</strong>. DMS computes its SHA-256 and reads the Windows editions inside.</li>
                    <li><strong>Add a version</strong>: pick the edition (an install.wim holds several). It starts as a draft.</li>
                    <li>If DMS could not look inside the image, use <strong>Confirm what this image is</strong>: Microsoft installation media are generalized and contain no DMS agent.</li>
                    <li><strong>Approve</strong> the version. Set how many pilot computers must succeed before every computer may get it.</li>
                </ol>
                <x-ui.alert tone="danger" class="dk-callout"><div><strong class="dk-callout-title">Generalized images only</strong>A copy of a running PC that was not prepared with sysprep keeps that PC's identity. Put on other computers it breaks their domain trust. DMS refuses to approve an image it knows is not generalized or that contains an enrolled DMS agent (a sealed agent is fine, see below).</div></x-ui.alert>

                <h3 id="imaging-boot">Boot environments</h3>
                <p>A computer re-images itself by starting WinPE from its own disk. DMS does not ship WinPE: install the free Microsoft ADK and its WinPE add-on on any Windows PC, run <code>dmsfreeze recovery build-winpe</code>, then upload the resulting <code>boot.wim</code> and <code>boot.sdi</code> on <strong>Boot environments</strong> and activate it. PCs that use the Windows UEFI CA 2023 boot files need a WinPE built with ADK 10.1.26100.2454 or later. Add storage drivers (for example Intel VMD/RST) to WinPE if your PCs need them.</p>

                <h3 id="imaging-drivers">Driver packs</h3>
                <p>Zip the extracted driver folders (with .inf files) of a model and add the zip as a driver pack for its manufacturer and model, spelled exactly as the <strong>Models in your fleet</strong> list shows. DMS adds those drivers after applying an image on that model. Computers Windows already supports need no pack.</p>

                <h3 id="imaging-deploy">Re-image computers</h3>
                <p>Re-imaging replaces everything on drive C: of an enrolled PC with an approved version. The PC keeps its name, its DMS record, groups and history, and joins the domain again by itself. No network boot is needed: the PC downloads the image first and then starts WinPE from its own disk.</p>
                <ol class="dk-steps">
                    <li>Before the first re-image: activate agent 1.8.0 or later and protection engine 0.7.0 or later on the PCs, and activate a boot environment. BitLocker must be off on drive C:.</li>
                    <li>On the image page press <strong>Deploy</strong> next to an approved version and choose the PCs.</li>
                    <li><strong>Review</strong> shows every PC's checks. PCs that fail a check are skipped and the reason is shown.</li>
                    <li>Give a reason, choose now or a later time, and type <code>REIMAGE</code>. A version that has not passed its pilot can only be deployed as a pilot, to as many PCs as its pilot needs.</li>
                    <li>Follow it on <strong>Deployments</strong>: downloading, ready, restarting into WinPE, done. You can cancel until the PC restarts.</li>
                </ol>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Everything on drive C: is replaced</strong>Files, programs and local accounts on C: are gone afterwards. Other drives are not touched. To go back, deploy the previous version.</div></x-ui.alert>
                <p>If a PC does not come back within 6 hours it is marked <strong>stalled</strong>: go to the PC; the logs are in <code>\DMSRecovery\logs</code>. When you have checked it, press <strong>Close</strong> on the deployment so the PC can be re-imaged again. A PC that stays off fails by itself (nothing on it changed).</p>
                <p>New to Imaging? The <strong>Setup checklist</strong> at the top of Windows images shows the next step and server problems (scheduler not running, low disk space).</p>

                <h3 id="imaging-capture">Capture a reference PC</h3>
                <p>Set up one PC the way the lab needs it (a virtual machine is best; not a PC with Native Protection; turn App Control lockdown off for it). On the image page choose it under <strong>Capture</strong> and type <code>CAPTURE</code>. DMS removes its agent (or, if you choose <strong>Keep a sealed agent</strong>, seals it, see below), runs sysprep, captures drive C: in WinPE, brings the PC back and uploads the image. It appears as a new draft version: test it as a pilot before approving it for everyone.</p>

                <h3 id="imaging-group">Group images</h3>
                <p>On <strong>Group images</strong> give a group its image: the latest approved version, or one fixed version. The page shows which PCs already run it. With <strong>replace automatically</strong> DMS re-images the PCs that do not, a few at a time, at the day and time you choose.</p>

                <h3 id="imaging-kit">USB kit for new or broken PCs</h3>
                <ol class="dk-steps">
                    <li>On <strong>USB kits</strong> create a kit: version, group, a name pattern such as <code>LAB1-{n:3}</code>, how many PCs and for how many days.</li>
                    <li>Download the configuration and the kit tool. On a Windows PC with the Microsoft ADK and WinPE add-on run, as administrator, <code>New-DmsImagingKit.ps1 -Config dms-kit.json -DiskNumber N</code> for the USB stick.</li>
                    <li>Start the new PC from the stick. It asks which internal disk to erase (unless the kit allows unattended wipe on a PC with one disk), installs Windows, names itself, enrolls into the group and joins the domain.</li>
                </ol>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">The configuration is a key</strong>Anyone with <code>dms-kit.json</code> can enroll PCs into the group until the kit expires or is used up. Revoke the kit when a stick is lost.</div></x-ui.alert>

                <h3 id="imaging-sealed">Sealed agent inside an image</h3>
                <p>The DMS agent can live inside a golden image without giving every PC the same identity. A <strong>sealed</strong> agent has no keys, no certificate and no device record; it only knows the server and an image token. It stays silent on the reference PC. After sysprep, every PC made from the image creates its own keys at first start and enrols into a group by itself, also when another tool or a PC vendor deploys the image.</p>
                <ol class="dk-steps">
                    <li>On <strong>Sealed agent</strong> create a profile: the group the PCs join, how many PCs and for how long. Copy the token it shows.</li>
                    <li>On a fresh reference PC, install the agent with the commands shown (<code>-Sealed</code>). For a reference PC that is already enrolled, use <strong>Seal a reference PC</strong> instead; its record stops reporting. Or capture it through DMS and choose <strong>Keep a sealed agent</strong>.</li>
                    <li>Run <code>sysprep /generalize /oobe /shutdown</code> and capture the image. DMS approves images with a sealed agent and refuses images with an enrolled one.</li>
                </ol>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">The image carries a key</strong>Anyone with a copy of the image can enrol PCs into the profile's group until the profile expires or is revoked. Revoke the profile if an image leaks; PCs already enrolled keep working.</div></x-ui.alert>
                <p>A PC that was in the group before (same hardware ID and serial number, silent for 15 minutes) gets its old record back. When DMS itself re-images a PC, the seal is removed and DMS enrols the PC with its own token (needs protection engine 0.7.1).</p>

                <h3 id="imaging-readiness">Readiness</h3>
                <p><strong>Readiness</strong> lists what has been proven in your organization: a virtual and a physical PC re-imaged, a domain rejoin, a capture, a kit enrollment, few failures, nothing stalled and HTTPS downloads. Imaging stays a pilot until every line is green.</p>

                <h3 id="imaging-permissions">Permissions</h3>
                <ul class="dk-list">
                    <li><code>imaging.view</code>: see images, boot environments, driver packs, deployments, group images, USB kits, sealed-agent profiles and readiness (not the tokens).</li>
                    <li><code>imaging.manage</code>: upload, register, approve, retire and delete; download library files.</li>
                    <li><code>imaging.deploy</code>: re-image PCs, cancel, group images, USB kits and sealed-agent profiles (create, show the token, revoke, seal a reference PC).</li>
                    <li><code>imaging.capture</code>: capture a reference PC.</li>
                </ul>
            </section>

            <section id="guide-network" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Network</h2>
                <p class="dk-lead">See what is on your network without installing anything else. Open <strong>Network</strong> in the console.</p>
                <ul class="dk-list">
                    <li><strong>Discovery</strong> uses the agents. Each PC reports its own interfaces and its ARP table (the neighbours it already knows). Nothing is scanned.</li>
                    <li>A <strong>sweep</strong> (a ping of each address in a subnet) is off by default. It runs only when a person clicks <strong>Discover with sweep</strong> on a subnet that allows it. Results appear after 1 to 2 minutes. Sweeps never cover more than a /24 and only private ranges.</li>
                    <li><strong>Unknown devices</strong> are things seen on the network that do not run the agent. "How to enroll" only opens Enroll Devices. Run the generated command on that PC as administrator.</li>
                    <li><strong>Switches</strong> are read over SNMP (v2c, or v3 with authentication and encryption) by a computer that can reach them. Credentials are stored encrypted.</li>
                    <li>Also on Network: address conflicts, search by IP, MAC, name or vendor, and optional NetBox, LibreNMS and Zabbix integrations.</li>
                </ul>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Permissions</strong><code>network.view</code>, <code>network.manage</code> and <code>network.probe</code>. AI cannot scan, sweep, poll or wake a device.</div></x-ui.alert>
            </section>

            <section id="guide-printing" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Printing</h2>
                <p class="dk-lead">Give lab PCs their printers from one place. DMS connects to the CUPS or Samba print server your organization already runs. <a href="{{ route('admin.printing.index') }}">Open the Printing page in the console.</a></p>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Pilot</strong>Printing is tested with automated tests only. A real Samba print server and a live PaperCut server have not been tested end to end yet: try a small test group first.</div></x-ui.alert>
                <ol class="dk-steps">
                    <li><strong>Turn printing on.</strong> <span>In Printing, Settings, tick "Turn printing on for this organization" and save. Printing is off until you do.</span></li>
                    <li><strong>Add your print server.</strong> <span>In Printing, Print servers, add a CUPS server or a Samba or Windows print server. DMS installs nothing on it. Add the address first (no key). For a new Ubuntu server, then use "Prepare a new print server" on the same page: make the key, run the script it shows, and pin the fingerprint the script prints.</span></li>
                    <li><strong>Import the queues.</strong> <span>Import the queues the server already has (read only), or create a new queue from DMS. Creating and removing a queue asks for your password again.</span></li>
                    <li><strong>Add printers.</strong> <span>In Printing, Printers, add each printer and assign it to a group or a PC. Start with a pilot group.</span></li>
                    <li><strong>Check the PCs.</strong> <span>Each PC shows the state of every printer. Use "Sync printers now" on a PC to send the list again.</span></li>
                    <li><strong>Notices.</strong> <span>While printing is turned off, a note on the Printers, Print profiles and PCs pages says that nothing is sent to PCs until you turn it on. With PaperCut Print Deploy managing the printers, the print server and printer steps of the checklist do not apply and are not counted: the forms to add printers stay usable but are not used in that mode.</span></li>
                    <li><strong>Print server forms.</strong> <span>The forms to add or change a print server open from the Print servers page and return there after saving. All problems of a form are shown together. A print server that is turned off says to test it and then turn it on.</span></li>
                </ol>
                <ul class="dk-list">
                    <li><strong>Printer kinds.</strong> <span>IPP is the default and the safest: there is no driver to manage. SMB is a printer shared by your print server and appears at the next user sign-in. A direct TCP/IP printer needs its driver to be on the PC already.</span></li>
                    <li><strong>What DMS sends.</strong> <span>One list per PC: everything it should have. The agent adds what is missing and removes only printers DMS added. A printer with the same name that DMS did not add is never touched.</span></li>
                    <li><strong>States.</strong> <span>A printer is installed, waiting for the next sign-in, refused by protected print mode, blocked because the name is already used, or failed with a reason.</span></li>
                    <li><strong>Agent version.</strong> <span>Agent 1.10.0 or newer is needed. Older PCs are shown as refused and get their printers after they upgrade.</span></li>
                    <li><strong>PaperCut (optional).</strong> <span>Connect your own PaperCut server (read only: health, printers in error, username check) and add the DMS address to the allowed addresses of PaperCut. On the PaperCut client page, upload the client folder of your own PaperCut server as a ZIP and tick the groups that get it. DMS ships nothing of PaperCut.</span></li>
                </ul>
                <h3 id="guide-print-profiles">Print profiles: printers with their settings, for groups and PCs</h3>
                <p><span>A print profile is a ready-made printer setup that you give to groups or single PCs. It holds the printers, how each one prints, the default printer and the PaperCut server. Make one profile per kind of room or department, for example "Labs, black and white" and "Staff, color".</span></p>
                <ol class="dk-steps">
                    <li><strong>Make the profile.</strong> <span>In Printing, Print profiles, click New print profile and give it a name.</span></li>
                    <li><strong>Choose the printers.</strong> <span>Tick existing printers, or paste a printer address at the top of the page to add one.</span></li>
                    <li><strong>Choose how they print.</strong> <span>Click a ready-made setting (Save paper, Standard, Draft, Photo) or choose color, two-sided, paper size, orientation, quality, pages per sheet and collate yourself. "Leave as it is" keeps what the printer already has.</span> <span>DMS writes only the values you choose: a value that an earlier profile wrote stays on the printer until a profile chooses another one.</span></li>
                    <li><strong>Choose a default printer (optional).</strong> <span>Set it once, so people may choose another one, or set it again at every sign-in.</span></li>
                    <li><strong>Give it to groups or PCs.</strong> <span>Save, then give the profile to a group or a PC. The PCs get it at their next check-in.</span></li>
                </ol>
                <ul class="dk-list">
                    <li><strong>When profiles disagree.</strong> <span>A PC gets the printers of all its profiles. For the settings of one printer, the default printer and PaperCut, a profile given to the PC itself wins over one given through a group; then the higher priority wins (0 to 1000); then the name. The profile page and the PC page show which profile wins.</span></li>
                    <li><strong>Trays, paper types and vendor options.</strong> <span>Use "Read options" to let a PC read what one printer offers (nothing on the PC changes). The trays, paper types and the vendor's own options then appear under Advanced. A printer that lists its trays as a job or document input bin (some Xerox models do) still gets them in the Paper tray menu.</span></li>
                    <li><strong>PrintTicket.</strong> <span>For every other setting, upload a Windows PrintTicket file, or use the settings a PC read. The choices of the profile are applied on top of it.</span></li>
                    <li><strong>PrintTickets list.</strong> <span>Under the table of print profiles, PrintTickets lists every PrintTicket that was uploaded or read from a PC, with its size, the profiles that use it and its date. Delete one that nobody uses. A PrintTicket that a profile still uses is refused and the profile is named.</span></li>
                    <li><strong>Share profiles.</strong> <span>Export a profile to a file and import it on another DMS server or organization. You see what will happen first: every value is checked with the same rules as the forms and each problem is listed in plain words. The imported profile starts turned off.</span></li>
                    <li><strong>What people can still do.</strong> <span>The settings become the printer's defaults for everyone on the PC. People can still change them for one print job. A shared printer on a print server takes its settings from the print server.</span></li>
                    <li><strong>Agent version.</strong> <span>Printer settings, the default printer and reading options need agent 1.13.0 or newer. Older agents still get the printers, and the profile page says that their settings need a newer agent.</span></li>
                </ul>
                <h3 id="guide-printers-fast">Printers in a few clicks, from any kind of print server</h3>
                <ul>
                    <li><strong>Paste an address.</strong> <span>On the Printers page, paste the address of a printer or a print server queue. DMS fills in the rest and opens "Who gets this printer".</span></li>
                    <li><strong>CUPS servers.</strong> <span>Turn on SSH for the server, confirm its host key, then import its queues. You can give the new printers to a group in the same step.</span></li>
                    <li><strong>Windows print servers.</strong> <span>On Print servers, click List shared printers, tick the shares and add them. If the server asks for a sign-in, add a user name and password in the server settings; the password is stored encrypted and never shown again. A share name with a space needs agent 1.13.1 or newer on the PC; a PC with an older agent skips that printer and says so, and its other printers still sync.</span></li>
                    <li><strong>Many printers to one group.</strong> <span>On the Printers page, tick the printers, choose a group and click Give to group.</span></li>
                    <li><strong>Names and addresses.</strong> <span>A printer name is unique even when only capital letters differ, because Windows treats "Lab 1" and "lab 1" as the same printer. In the IPP address you can also paste an http:// or https:// address: DMS saves it as ipp:// or ipps://. The Printers list and the printer page also show the print profiles that contain a printer. Deleting a printer names the profiles that lose it, and a profile left with no printers shows the warning "This profile has no printers."</span></li>
                    <li><strong>Which PCs are behind a number.</strong> <span>On the Printing page, click any number under PCs by printer sync status to see those PCs and what went wrong on each.</span></li>
                    <li><strong>PaperCut end to end.</strong> <span>The PaperCut card and the PaperCut client page check every step, from the connector to the client settings on each PC, and link the next thing to do. Each PC page says whether the client is installed and which PaperCut server it uses.</span></li>
                    <li><strong>What is supported.</strong> <span>Windows PCs only. Printers by host name or IPv4 address, over IPP, IPPS, SMB shares, raw port 9100 or LPR. Share names may have spaces (agent 1.13.1 or newer).</span></li>
                </ul>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Windows security is never lowered</strong>DMS refuses any policy or Group Policy setting that would let standard users install printer drivers or turn off print encryption. If Windows 11 cannot print to a Samba share, use IPP instead; do not use the named-pipe workaround.</div></x-ui.alert>
                <p><strong>Firewall on the print server.</strong> <span>Open port 631 from the PCs (IPP), ports 445 and 135 plus the Samba RPC port range for SMB printing, and port 22 from the DMS server only.</span></p>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Permissions</strong><span>{{ \App\Support\Access\PermissionLabels::label('printing.view') }}, {{ \App\Support\Access\PermissionLabels::label('printing.manage') }}, {{ \App\Support\Access\PermissionLabels::label('printing.deploy') }}.</span><span>AI cannot add, assign or remove a printer.</span></div></x-ui.alert>
            </section>

            <section id="guide-policies" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Policies</h2>
                <p class="dk-lead">A policy holds typed rules, such as registry, firewall, local group, command, DNS or network adapter. You assign a specific version to a device or group, so every change is explicit.</p>
                <ul class="dk-list">
                    <li>Removing a policy queues cleanup logic where supported, so Windows returns to its default or previous state.</li>
                    <li><strong>Network rules:</strong> DNS rules use automatic or manual servers and can target an adapter by alias, index or description. Adapter rules use DHCP or static IPv4. On removal DNS returns to automatic and IPv4 to DHCP.</li>
                    <li><strong>Protection rules:</strong> policies with a <code>workstation_protection</code> rule appear on the Protection, Policies page. See <a href="#workstation-protection">Protection (DMS Freeze)</a>.</li>
                    <li>Settings, Configuration history keeps every policy version, shows differences and can roll back by creating a new version.</li>
                    <li><strong>Priority:</strong> when two policies on one PC set the same value differently, the higher priority wins (0 to 1000, default 50). Equal priorities are reported as a conflict.</li>
                    <li><strong>Drift checks:</strong> agent 1.9.0 checks the applied policies every 30 minutes and sets back a value someone changed, also a change made by a GPO or by hand.</li>
                    <li><strong>Assign to an OU:</strong> the policy reaches every PC whose computer account is in that OU or below it. DMS needs the computer accounts for this: when people come from OpenLDAP, add a second directory source for the Samba AD domain that reads only computers (a people filter that matches nothing, groups off).</li>
                    <li><strong>Assign to people:</strong> a version with only per-user registry settings (HKCU) can follow the people of a directory group, or one person, to every managed PC they sign in to with their domain account.</li>
                </ul>
            </section>

            <section id="guide-patching" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Patching</h2>
                <p class="dk-lead">Windows patch management that works with DMS Freeze. Open <strong>Updates</strong>.</p>
                <ul class="dk-list">
                    <li>PCs are scanned about once a day (read only). A PC that was never scanned shows as not scanned, never as up to date.</li>
                    <li>Approve or decline each update, for every ring or one ring (pilot, broad, late).</li>
                    <li>Protected PCs are never patched while frozen, because the update would be discarded. A patch run thaws them, installs the approved updates, restarts if needed, checks again and freezes them only when the check passes.</li>
                    <li>If the check fails, the PC stays unfrozen and a <code>patch.failed</code> alert is raised. Choose to check again or freeze it as it is.</li>
                    <li>A run that restarts protected PCs needs your password when you schedule it, and is then approved at once; a run made by automation waits for one administrator to confirm with a password. AI and automation may recommend updates but cannot approve them.</li>
                </ul>
            </section>

            <section id="guide-remote" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Remote support</h2>
                <p class="dk-lead">Open a time-limited remote session from the Remote support page or a computer's page: write a reason, then pick a method.</p>
                <ul class="dk-list">
                    <li>MeshCentral (desktop, terminal, files), Guacamole (RDP, SSH or VNC in the browser) or RustDesk on your own server. DMS does not include them: install them yourself, then add them under Settings, Integrations.</li>
                    <li>Rules per group decide whether the person at the PC is asked, only told, or not asked (lab PCs; needs <code>remote.unattended</code>). A rule can require the technician to confirm with their own password before the session opens.</li>
                    <li>Links are created when you click, expire, and are never stored. Every step is in the audit log.</li>
                    <li>AI, automation and API tokens can never start, approve or open a remote session.</li>
                </ul>
            </section>

            <section id="guide-classroom" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Rooms</h2>
                <p class="dk-lead">Rooms, bookings, room profiles, strict mode and a host console that works on a tablet.</p>
                <ul class="dk-list">
                    <li>A room holds PCs (fill it from a device group). A session is anything you run in a room: a training, meeting, workshop, class or exam. A session links a room, a host and a participant group to a room profile.</li>
                    <li>A profile can allow or deny websites, close programs, block USB and turn on strict mode (for example for exams, assessments or certification tests). It applies when the session starts and comes off when it ends. The PC also removes it by itself if the server cannot be reached.</li>
                    <li>The host console shows who is signed in and lets the host lock screens, send a message, sign users out, restart, shut down or end the session, but only while their own session is running.</li>
                </ul>
                <x-ui.alert tone="warning" class="dk-callout"><div><strong class="dk-callout-title">Honest limits</strong>Website limits cover Edge and Chrome (plus a hosts-file block). Program limits are a deterrent. A local administrator can bypass all of it, so users must use standard accounts. The lock screen needs the Dms.Agent.SessionHelper program next to the agent. There are no screen thumbnails or keystroke capture.</div></x-ui.alert>
            </section>

            <section id="guide-room-calendar" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Room calendar and session booking</h2>
                <p class="dk-lead">See every session of a week in one grid and book a session in a few clicks. Open <strong>Rooms, Calendar</strong>.</p>
                <ul class="dk-list">
                    <li>The grid shows Monday to Sunday for every room or for one room. Repeating sessions are shown on each day. Strict-mode sessions have an amber dashed block and a Strict badge. The session that is running now is highlighted, and the strip on top says when the room is next free.</li>
                    <li><strong>Book a session:</strong> click an empty hour, then choose the room, the date, the start and end time and a room profile (strict profiles are listed first). The booking is a one-time session, so strict mode starts and stops by itself.</li>
                    <li>A booking that overlaps another session in the same room is refused and the message names the clash. Use <strong>Book anyway</strong> only when you mean it. A booking inside a maintenance window gets a warning.</li>
                    <li>No strict profile yet? Click <strong>Create a standard strict profile</strong>. It turns on strict mode, blocks USB and messaging, blocks remote control and chat programs, and signs people out at the end. Websites stay open.</li>
                    <li>Download one room's week as an .ics file for your own calendar. Times use the time zone of your organization.</li>
                </ul>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Who can do what</strong><span>Anyone with <code translate="no">classroom.view</code> can look and download. Booking needs <code translate="no">classroom.manage</code>.</span></div></x-ui.alert>
            </section>

            <section id="guide-power-schedules" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Power schedules</h2>
                <p class="dk-lead">Turn lab PCs off at night and on in the morning, and see roughly how much energy that saves. Open <strong>Devices, Power schedules</strong>.</p>
                <ol class="dk-steps">
                    <li>Create a schedule: pick groups or single PCs, the weekdays, a wake time, a shutdown time, the time zone and any holidays.</li>
                    <li>At the shutdown time each online PC that is not busy gets the normal shutdown command. A PC is busy when a session is running in its room, in a maintenance window, during an update run or in a blackout period.</li>
                    <li>At the wake time, offline PCs get a Wake-on-LAN signal sent through another online PC on the same network. If there is no such PC, the page says so plainly.</li>
                </ol>
                <ul class="dk-list">
                    <li><strong>Signed-in people:</strong> "Don't shut down a PC while someone is signed in" is on by default. A PC with someone signed in stays on; a PC with nobody signed in shuts down one minute after the check. Untick it (and confirm) to shut down signed-in PCs too, after a warning of zero to thirty minutes.</li>
                    <li>Each action runs once, at most ten minutes late. The results are listed per PC.</li>
                    <li><strong>Energy saved:</strong> the last thirty days, from the hours off after confirmed shutdowns times the watts per PC (default sixty). You can add a price and a currency label. It is an estimate and is never measured.</li>
                    <li>Creating or enabling a schedule, <strong>Run shutdown now</strong> and <strong>Wake now</strong> ask for your password and are written to the audit log.</li>
                </ul>
                <h3>Waking PCs without touching them</h3>
                <p>DMS wakes PCs with Wake-on-LAN only. For that to work, three things must be true on each PC: the network card may wake the PC, Fast Startup is off, and Wake-on-LAN is on in the BIOS. The <strong>Wake-up readiness</strong> table on a schedule (and the panel on the PC page) shows which of the three each PC has.</p>
                <ul class="dk-list">
                    <li><strong>Check</strong> only reads the PCs. <strong>Prepare</strong> sets the network card and turns Fast Startup off (a Group Policy that forces it on is respected and reported). <strong>Undo</strong> puts back what Prepare changed. Prepare and Undo ask for your password. PCs with an agent older than 1.15.0 are skipped.</li>
                    <li><strong>BIOS:</strong> tick <em>Also switch on Wake-on-LAN in the BIOS</em> to let the agent do it on Dell, HP and Lenovo business PCs through the vendor's own interface. It changes only Wake-on-LAN and the one power-saving switch that blocks it. Any other PC needs Wake-on-LAN switched on in the BIOS once by hand; the readiness table shows which PCs those are.</li>
                    <li><strong>BIOS password:</strong> if your BIOS has an administrator password, save it under <em>BIOS administrator password</em> on the Power schedules page. It is stored encrypted, never shown again, and sent to each PC sealed so only that PC can open it. The audit log says only whether it was used.</li>
                    <li><strong>One relay per network:</strong> a PC that is on in the same network has to send the wake-up signal. When a shutdown would turn off every PC of a network, DMS keeps one of them on (a PC you marked as <em>Wake relay for its network</em> on its page, else the PC seen most recently). Turn <em>Keep one PC on per network</em> off only if another PC there always stays on. The schedule&rsquo;s only PC in a network is not kept on (it would wake nobody): it is shut down, and the schedule page warns that nothing is left to wake it.</li>
                    <li><strong>Proof:</strong> after a wake, a PC that checks in is shown as <em>Woke up</em>; one that has not checked in after thirty minutes as <em>Did not wake up</em>, with what to check. Wake-on-LAN is called <em>Verified</em> only after a real wake.</li>
                </ul>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Permissions and command</strong><span><code translate="no">power.view</code> to look, <code translate="no">power.manage</code> to change. The scheduler runs <code translate="no">dms:power:tick</code> every minute.</span></div></x-ui.alert>
            </section>

            <section id="guide-assets-helpdesk" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Assets and helpdesk</h2>
                <ul class="dk-list">
                    <li><strong>Asset Register:</strong> enrolled computers appear by themselves from the agent inventory. Add other equipment by hand or by CSV (preview first). Each asset has a history, and you can print barcode labels. Warranty dates are entered by you.</li>
                    <li><strong>Licenses and replacement planning:</strong> compare installs with seats, and list old computers by thresholds that you set.</li>
                    <li><strong>Helpdesk:</strong> tickets (incident, request, change, maintenance) with SLA targets you configure, comments, attachments and links to devices and assets. Critical protection, security and patch events open an incident by themselves. A secret-link form lets people without an account send requests.</li>
                    <li>An AI assistant may draft replies. A person must publish them.</li>
                </ul>
            </section>

            <section id="guide-software-usage" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Software usage</h2>
                <p class="dk-lead">Find out which licensed programs people really use, and whether you pay for seats nobody needs. Open <strong>Software and updates, Software usage</strong>.</p>
                <ol class="dk-steps">
                    <li>Agents of version <code translate="no">1.14.0</code> or newer note once a minute which programs run in a signed-in session. They store no user names, command lines or window titles, and send daily minutes and launches per program about once an hour.</li>
                    <li>Add a licensed program: the file name of the program (for example <code translate="no">stats.exe</code>), optionally the installed-software name so installs can be counted, the number of seats and the cost per seat. On the <strong>All programs</strong> tab use <strong>Track as a licensed program</strong>.</li>
                    <li>Choose a period of thirty, ninety or three hundred sixty-five days. For each program you see the PCs that used it, the total hours, the busiest day, the PCs where it is installed but unused, the suggested number of seats and the possible saving.</li>
                </ol>
                <ul class="dk-list">
                    <li>Suggested seats are the busiest day, scaled to the share of PCs that reported. The installed count shows Unknown when installs cannot be matched.</li>
                    <li>Every program has a detail page, a CSV export and a panel on the PC's own page.</li>
                    <li>Usage is kept for four hundred days. <code translate="no">dms:software-usage:prune</code> removes older data every day.</li>
                </ul>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">Permissions</strong><span><code translate="no">software_usage.view</code> to look, <code translate="no">software_usage.manage</code> to add programs and change settings.</span></div></x-ui.alert>
            </section>

            <section id="guide-lockdown" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Application control</h2>
                <p class="dk-lead">Audit first, approve apps, then enforce.</p>
                <ol class="dk-steps">
                    <li>Put PCs in <strong>learning</strong> mode. The page shows audit progress in hours.</li>
                    <li>Review the programs that would have been blocked and click <strong>Allow this app</strong> (by fingerprint or whole folder).</li>
                    <li>When the "Ready to enforce" list shows the PCs, click <strong>Enforce</strong> and confirm with your own password; it runs at once. The server refuses to enforce unless every PC audited long enough and DMS itself would not be blocked.</li>
                </ol>
                <p>"Revert to audit" is one click with no approval. USB presets: Block USB storage and Read-only USB storage. AI and automation cannot enforce, approve or remove rules. Users should not be local administrators.</p>
            </section>

            <section id="guide-integrations" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Integrations and identity</h2>
                <ul class="dk-list">
                    <li><strong>Settings, Integrations:</strong> email (SMTP), signed webhook, syslog, LDAP or Active Directory sync, single sign-on (OpenID Connect), backup targets, NetBox and an optional AI model. Secrets are stored encrypted and never shown again.</li>
                    <li>Alerts are queued and delivered in the background with retries, so an offline mail server never slows DMS.</li>
                    <li><strong>Directory:</strong> people, groups, units and computers, with CSV import and export. Local admin passwords are random per PC and shown only after you re-enter your password. Temporary admin rights need approval and expire by themselves.</li>
                    <li><strong>Automation:</strong> workflows with approvals and templates. AI is optional and only proposes: it can never run, approve or publish.</li>
                    <li><strong>Settings, Certificates and trust</strong> manages the internal certificate authority, the agent trust root (the key agents pin to verify commands; a platform administrator can create it there if it is missing) and the optional mutual TLS switch.</li>
                </ul>
            </section>

            <section id="guide-backup" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Backup and recovery</h2>
                <ul class="dk-list">
                    <li><strong>Settings, Backups and recovery</strong> backs up the database, signing keys, certificate authority, APP_KEY and settings on a schedule, encrypted to a public key.</li>
                    <li>Keep the matching secret key or passphrase somewhere else. Without it a backup cannot be read.</li>
                    <li>Back up now stays disabled until a backup passphrase is set. Revoked branch relays can be removed from the Branch relays page, which frees their id; relay addresses must start with https://.</li>
                    <li>Each backup has a SHA-256 per file, a daily integrity check and a restore drill into a temporary copy. There is no restore button: restore on the server with <code>dmsctl restore</code>.</li>
                </ul>
                <div class="dk-label">Common server commands</div>
                <div class="dk-code"><pre><code>deploy/scripts/dmsctl backup     # encrypted backup, store it off the server
deploy/scripts/dmsctl status
deploy/scripts/dmsctl upgrade    # with automatic rollback</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <p>Optional endpoint file backup uses restic to back up user folders of Windows PCs to your own repository. On DMS Freeze PCs, keep data in persistent folders or on a data drive.</p>
            </section>

            <section id="endpoint-intelligence" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Endpoint intelligence</h2>
                <p class="dk-lead">Endpoint Intelligence turns device health, risk signals, findings, incidents and remediation into one workflow. Pages live under <span class="dk-path">/admin/intelligence/*</span>.</p>
                <p>This module is the security and self-healing layer of DMS. It watches endpoint telemetry, scores health and risk, groups related events into incidents, and routes response actions through recommendation, approval, execution and rollback.</p>
                <h3>Why it matters</h3>
                <ul class="dk-list">
                    @foreach($intelligenceImportance as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ul>
                <h3>Simple daily use</h3>
                <ol class="dk-steps">
                    @foreach($intelligenceWorkflow as $step)
                        <li>{{ $step }}</li>
                    @endforeach
                </ol>
                <h3>Main pages</h3>
                <div class="dk-grid dk-grid-2">
                    @foreach($intelligenceModules as $module)
                        <div class="dk-tile">
                            <p class="dk-tile-title">{{ $module['title'] }} <span class="dk-path">{{ $module['path'] }}</span></p>
                            <p>{{ $module['meaning'] }}</p>
                        </div>
                    @endforeach
                </div>
                <h3>Typical operator flow</h3>
                <ol class="dk-steps">
                    <li>Start in <strong>Health</strong> to see overall device condition and what needs review first.</li>
                    <li>Move to <strong>Risk</strong> or <strong>Incidents</strong> to understand why a device is unsafe or unstable.</li>
                    <li>Review the proposed action in <strong>Approvals</strong> or <strong>Remediation</strong>.</li>
                    <li>Approve, reject, execute, or roll back based on policy, confidence, and business impact.</li>
                </ol>
                <p><strong>Example.</strong> A device shows malware-related findings and its risk score spikes. Health and Risk surface it as urgent. The platform recommends actions such as isolate device or collect forensic data. If policy requires approval, the action waits in Approvals. If allowed, it moves into Remediation execution with audit logging and rollback tracking.</p>
            </section>

            <section id="feature-playbooks" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Guide</p>
                <h2>Module playbooks</h2>
                <p class="dk-lead">How each module works, with a real admin example. Open a card to read it.</p>
                @foreach($featureGuides as $guide)
                    <details class="dk-details" @if($loop->first) open @endif>
                        <summary>{{ $guide['title'] }} <span class="dk-muted">{{ $guide['summary'] }}</span></summary>
                        <p>@foreach($guide['paths'] as $path)<span class="dk-path">{{ $path }}</span> @endforeach</p>
                        <p class="dk-label">How it works</p>
                        <ul class="dk-list">
                            @foreach($guide['works'] as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                        <p class="dk-label">{{ $guide['example_title'] }}</p>
                        <ol class="dk-steps">
                            @foreach($guide['example_steps'] as $step)
                                <li>{{ $step }}</li>
                            @endforeach
                        </ol>
                    </details>
                @endforeach
            </section>

            {{-- ===================== REFERENCE ===================== --}}
            <section id="admin-functions" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Admin function map</h2>
                <div class="dk-table-wrap">
                    <table>
                        <thead><tr><th>Page</th><th>Purpose</th><th>Key actions</th></tr></thead>
                        <tbody>
                            <tr><td><strong>Enroll Devices</strong></td><td>Primary enrollment workflow page</td><td>Generate token, view steps, onboard Windows devices</td></tr>
                            <tr><td><strong>Overview</strong></td><td>Fleet health dashboard</td><td>KPI monitoring, security status, key rotation, recent activity</td></tr>
                            <tr><td><strong>Devices</strong></td><td>Device management and live diagnostics</td><td>Search, status tracking, re-enroll, detailed runtime data</td></tr>
                            <tr><td><strong>Groups</strong></td><td>Targeting and segmentation</td><td>Create groups, assign members for rollout scope</td></tr>
                            <tr><td><strong>Application Management</strong></td><td>Software package lifecycle</td><td>Create versions, assign/uninstall by target scope</td></tr>
                            <tr><td><strong>Policy Center</strong></td><td>Policy authoring and governance</td><td>Policies, catalog presets, categories, apply/remove mode versioning</td></tr>
                            <tr><td><strong>Jobs</strong></td><td>Remote execution workflow</td><td>Queue install/uninstall/policy jobs and track outcomes</td></tr>
                            <tr><td><strong>Deployment Center</strong></td><td>Delivery tooling</td><td>Agent Delivery workflows</td></tr>
                            <tr><td><strong>Settings</strong></td><td>System-wide operational controls</td><td>Kill switch, retries, backoff, allowlist, signature bypass, enrollment token</td></tr>
                            <tr><td><strong>Access Control</strong></td><td>Role and permission management</td><td>Create users, assign roles, restrict module access</td></tr>
                            <tr><td><strong>Notes</strong></td><td>Internal operator knowledge base</td><td>Store pinned runbooks, change notes, and support reminders</td></tr>
                            <tr><td><strong>Docs</strong></td><td>Operational documentation hub</td><td>Feature guide, API reference, runbooks, and update log</td></tr>
                            <tr><td><strong>Audit Logs</strong></td><td>Forensic trail</td><td>Review immutable admin and device action history</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section id="agent-lifecycle" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Agent lifecycle</h2>
                <ol class="dk-steps">
                    <li><strong>Enroll.</strong> Generate a token and run the installer from Windows PowerShell as Administrator.</li>
                    <li><strong>Check-in.</strong> The agent polls and receives signed commands with replay protection.</li>
                    <li><strong>Execute.</strong> Handlers run package and policy actions under safety controls.</li>
                    <li><strong>Report.</strong> Job results and compliance states are reported to the backend.</li>
                    <li><strong>Leave.</strong> "Remove from DMS and the domain" on the device page takes the PC out of management (below).</li>
                </ol>
                <p>Service path: <code>C:\Program Files\DMS Agent\Dms.Agent.Service.exe</code></p>
                <h3 id="agent-code-signing">Agent code signing</h3>
                <p>This server makes its own code-signing certificate and signs the DMS programs (Dms.*.exe and Dms.*.dll) of every agent it builds. The agent then trusts that one certificate on the PC, for code signing only, so Windows shows a verified publisher for DMS programs and any change to a signed file is detected. Settings, Certificates and trust has the card <em>Agent code signing</em>: thumbprint, valid until, how many PCs trust it, and Replace (password confirmation, audited).</p>
                <ul class="dk-list">
                    <li>An own certificate does not improve SmartScreen or antivirus reputation. Those services only know certificates from public authorities. It does give a verified publisher on the PCs of this server, tamper evidence, and a basis for App Control publisher rules.</li>
                    <li>The certificate is created automatically at install, at upgrade and before a build. Its private key is stored encrypted with APP_KEY and never leaves the server. Back up <code>.env</code> and <code>storage/app/pki</code> together (dmsctl backup does).</li>
                    <li>The PCs get the public certificate through a signed command (job <em>Trust DMS code signing</em>) at their next check-in. It goes into Trusted Publishers and Trusted Root on that PC. Its usage is code signing only, so Windows does not accept it for websites or anything else. An agent older than 1.14.0 simply does not install it.</li>
                    <li>Agent delivery shows for each release whether it is signed and by which thumbprint. A server without a signer (osslsigncode on Linux, PowerShell on Windows) builds an unsigned agent and says so.</li>
                    <li>Replacing the certificate: build and push a new agent. PCs trust the new certificate first and remove the old one after they run a build signed with the new one.</li>
                    <li>When an agent is uninstalled it removes this certificate from the PC.</li>
                </ul>
                <h3 id="remove-from-dms">Remove a PC from DMS and the domain</h3>
                <p>Device page, Danger Zone, "Remove from DMS and the domain" (permission devices.decommission). Use it when a PC leaves the organization. DMS shows what it will do on this PC; you confirm with a reason, the PC name and your password.</p>
                <ol class="dk-steps">
                    <li>DMS Native Protection and the protection engine are removed. The PC may restart; DMS waits until it reports the protection gone.</li>
                    <li>Temporary administrator rights are removed.</li>
                    <li>The PC leaves its DMS groups, and the apps DMS installed are uninstalled.</li>
                    <li>DMS policy settings, application control, the Windows Update policy and the Windows sign-in package are removed.</li>
                    <li>The managed local administrator gets a new password. It stays viewable in DMS, so you can sign in after the domain is gone.</li>
                    <li>The PC leaves the domain and joins the workgroup WORKGROUP.</li>
                    <li>The DMS agent removes itself, its watchdog task and its device certificate; the PC restarts a minute later.</li>
                    <li>DMS deletes the computer account from Samba AD (when Samba AD is connected), revokes the device certificate and marks the device "Removed from DMS".</li>
                </ol>
                <p>Each step waits for the PC. A failed step stops the run: retry it, skip it or cancel. User files, profiles and apps DMS did not install are never touched. The PC must be online and have a managed local administrator before you start.</p>
            </section>

            <section id="api-reference" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>API reference (core)</h2>
                <p class="dk-label">Device APIs</p>
                <div class="dk-code"><pre><code>POST /api/v1/device/enroll
POST /api/v1/device/heartbeat
POST /api/v1/device/checkin
POST /api/v1/device/behavior-log
GET  /api/v1/device/keyset
GET  /api/v1/device/policies
POST /api/v1/device/job-ack
POST /api/v1/device/job-result
POST /api/v1/device/compliance-report
GET  /api/v1/device/packages/{id}/download-meta</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <p class="dk-label">Branch relay APIs (relay-signed)</p>
                <div class="dk-code"><pre><code>POST /api/v1/relay/enroll      one-time token, binds the relay's Ed25519 key
POST /api/v1/relay/heartbeat   X-DMS-Relay-{Id,Timestamp,Nonce,Signature}

Delayed device requests (job-ack, job-result, compliance-report,
behavior-log, heartbeat, checkin) carry X-DMS-Relayed: 1 plus
X-DMS-Relay-{Id,Received-At,Signature}. See docs/strategy/AGENT_GATEWAY.md 7.</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <p class="dk-label">Admin APIs (Sanctum)</p>
                <div class="dk-code"><pre><code>POST /api/v1/auth/login
GET  /api/v1/auth/me
POST /api/v1/auth/logout
GET/PATCH /api/v1/admin/devices
GET/POST  /api/v1/admin/groups
GET/POST  /api/v1/admin/packages
GET/POST  /api/v1/admin/policies
GET/POST  /api/v1/admin/jobs
GET       /api/v1/admin/audit-logs</code></pre><button type="button" data-docs-copy>Copy</button></div>
                <h3>Example API flow</h3>
                <p>A new endpoint enrolls through <code>POST /api/v1/device/enroll</code>, checks in through <code>POST /api/v1/device/checkin</code>, uploads behavior telemetry through <code>POST /api/v1/device/behavior-log</code>, acknowledges work through <code>POST /api/v1/device/job-ack</code>, then reports the final result through <code>POST /api/v1/device/job-result</code>.</p>
            </section>

            <section id="security-ops" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Security and operations</h2>
                <div class="dk-grid dk-grid-3">
                    <div class="dk-tile"><p class="dk-tile-title">Command integrity</p><p>Ed25519-signed envelopes plus nonce and sequence replay protection.</p></div>
                    <div class="dk-tile"><p class="dk-tile-title">Safe execution</p><p><code>run_command</code> is restricted and script hash allowlist is enforced.</p></div>
                    <div class="dk-tile"><p class="dk-tile-title">Kill switch</p><p>Pause dispatch globally from <code>Settings</code> -&gt; <code>Operations Controls</code>.</p></div>
                </div>

                <h3 id="server-settings">Server settings (.env)</h3>
                <p>Some settings belong to the server, not the dashboard: <code>APP_URL</code> (use https://), <code>APP_ENV</code> (production), <code>APP_DEBUG</code> (false in production) and <code>SESSION_SECURE_COOKIE</code> (true with HTTPS). Change them in <code>/opt/dms/shared/.env</code> on the DMS server, then run <code>sudo dmsctl restart</code>. Security hardening shows whether they are set.</p>

                <h3 id="server-mode">Server mode: testing or production</h3>
                <p>The Ubuntu server runs in one of two modes. Choose it in the server menu (<code>sudo dms-setup</code>, then Configure Integrations, then Server mode) or with <code>sudo dmsctl mode testing</code> or <code>sudo dmsctl mode production</code>. <code>sudo dmsctl mode</code> shows the current mode.</p>
                <ul class="dk-list">
                    <li><strong>Testing mode:</strong> plain HTTP only, for a test server or a first look. A new server starts in this mode, because the certificate HTTPS needs is made in the setup wizard. Passwords and agent commands cross the network unencrypted, so never use it with real accounts. PCs need the lab HTTP override, which the PC install script sets when plain HTTP is allowed.</li>
                    <li><strong>Production mode:</strong> HTTPS only. Every HTTP request is redirected to HTTPS, sign-in cookies travel over HTTPS only and every link uses https. It needs the server certificate, and the certificate must name the address PCs use: DMS checks this before it switches.</li>
                </ul>
                <p>The mode wins over the address and the secure cookie setting saved in Settings. If the dashboard does not answer after a switch, the previous mode comes back by itself. Agents installed with an http address stop checking in after the switch to production: install them again with the https address. Security hardening shows the mode.</p>

                <h3 id="confirm-password">Dangerous actions are confirmed with your password</h3>
                <p>DMS asks for your own password before an action that can change many PCs or reach their administrator rights, and then runs it at once. No second person is needed.</p>
                <ul>
                    <li>Uninstalling the protection engine, installing or removing Native Protection, discarding maintenance changes, emergency recovery codes.</li>
                    <li>Commands that run as SYSTEM, privileged policies and agent policies that allow commands.</li>
                    <li>Application control in enforce mode, revealing local administrator passwords, temporary administrator rights, role rules that give administrator rights.</li>
                    <li>Patch runs that restart protected PCs, automation runs that wait for a confirmation, remote sessions that require one, helpdesk changes.</li>
                </ul>
                <p>Every confirmation and every refused password is in the audit log. Actions proposed by AI or by an automation still wait until an admin confirms them with their password.</p>

                <h3 id="tested-so-far">Tested so far</h3>
                <p>What ran against real systems (a Samba AD domain controller, an OpenLDAP server, a virtual PC and a physical PC) on 2026-12-06. Everything else has automated tests only. Treat the first deployment as a pilot on a few PCs.</p>
                <ul class="dk-list">
                    <li>Policies: priority, drift repair after a change made outside DMS, per-person policies, OU targeting with real computer accounts.</li>
                    <li>Group Policy: security filtering and WMI filters applied and refused by Windows, export and import, Administrative Templates.</li>
                    <li>Windows sign-in: the sign-in tile on a physical PC, account creation at the first sign-in with the restricted rights, sealed delivery of the directory passwords.</li>
                    <li>People who leave: an administrator lock in OpenLDAP disabled the domain account, moved it to quarantine and signed the person out of a PC; Kerberos and file shares refused it; unlocking reversed everything.</li>
                    <li>Agent updates through DMS on a virtual and a physical PC.</li>
                </ul>
                <p>Not tested yet on real systems: offline grace, several domain controllers, re-imaging on physical PCs, Native Protection freeze, maintenance, recovery and uninstall, Install from image for Native Protection, and the load of a large site on the Linux server stack.</p>

                <h3 id="load-test">Load test</h3>
                <p>Before a large roll-out, run the load test against a staging copy, never against production. It acts like many enrolled agents and signs every request the way the agent does. The steps are in the Operations Runbook below and in tools/loadtest/README.md.</p>
                <ul class="dk-list">
                    <li>The agent checks in about once a minute: 2,000 PCs mean about 100 requests per second at peak.</li>
                    <li>Measured on a Windows desktop with PostgreSQL: about 40 requests per second with no errors. A Linux server with php-fpm should do better; measure it on staging.</li>
                    <li>Use PostgreSQL and cache the configuration. SQLite and the built-in PHP server cannot carry the load.</li>
                </ul>
            </section>

            <section id="guide-health-check" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Health check</h2>
                <p class="dk-lead">One button that tests DMS from the server to a real PC. Open <strong>Settings, Health check</strong>. It is optional, and it needs <code translate="no">settings.manage</code>.</p>
                <ul class="dk-list">
                    <li><strong>The server:</strong> the database, pending migrations, the scheduler and queue heartbeats, storage, command signing, the agent release file, the engine release, backups and the server disk.</li>
                    <li><strong>One always-on test PC:</strong> it must be online, answer a diagnostics job within five minutes and have no critical findings. Choose it in the settings of the page.</li>
                    <li>It runs every day at <code translate="no">04:10</code>, once after each upgrade, and when you click <strong>Run now</strong>. The last twenty runs are listed.</li>
                    <li>The Overview shows an attention item when a test fails or warns, and "Health check passed" otherwise.</li>
                </ul>
                <p>On the server you can also run <code translate="no">php artisan dms:health-check</code>. A failed test says what to fix. If it points at one PC, continue with <a href="#guide-diagnose-pc">Diagnose this PC</a>.</p>
            </section>

            <section id="guide-diagnose-pc" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Diagnose this PC</h2>
                <p class="dk-lead">The first click for one broken PC. Open the computer and click <strong>Diagnose this PC</strong>.</p>
                <ul class="dk-list">
                    <li>The PC checks its disks, important services, DNS, network reachability and recent event log problems. DMS adds what it knows: last seen, failed jobs, protection and application control state, a pending restart and printing sync.</li>
                    <li>You get the findings worst first, each with a plain next step. Nothing on the PC is changed.</li>
                    <li>It needs agent <code translate="no">1.14.0</code> or newer and the PC online. Otherwise you still get a server-only result that says why.</li>
                    <li>The last ten diagnoses of each PC are kept. <code translate="no">devices.diagnose</code> starts one and <code translate="no">devices.read</code> shows the results.</li>
                </ul>
            </section>

            <section id="debug-path" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>When something does not work: check in this order</h2>
                <p class="dk-lead">Most problems are found in the first two stages. Go down the list and stop at the first stage that is not OK: fixing it often fixes everything below it.</p>
                <x-ui.alert tone="info" class="dk-callout"><div><strong class="dk-callout-title">One PC is broken?</strong><span>Open the computer and click <a href="#guide-diagnose-pc">Diagnose this PC</a> first. It lists what is wrong, worst first. To test the whole system, run the <a href="#guide-health-check">Health check</a>.</span></div></x-ui.alert>
                <figure class="dk-figure">
                    <img src="{{ asset('images/docs/debug-path.svg') }}" alt="Flowchart: check six stages from top to bottom. 1 the server and its background services, 2 HTTPS and the address, 3 the agent on the PC, 4 the job result, 5 the module's own page, 6 the audit log. Stop at the first stage that is not OK." loading="lazy">
                    <figcaption>The debugging order. Stop at the first stage that is not OK.</figcaption>
                </figure>
                <ol class="dk-steps">
                    <li><strong>The server and its background services.</strong> On the server run the two commands below. Every service must be healthy. The scheduler and the queue worker write a heartbeat; if one stops, a "Required services are not running" notice appears at the top of the dashboard. Restart with <code translate="no">sudo dmsctl restart</code> and read the log of the service that fails.
                        <div class="dk-code"><pre><code>sudo dmsctl status
sudo dmsctl logs</code></pre><button type="button" data-docs-copy>Copy</button></div>
                        <span class="dk-muted">Add a service name to read one log, for example <code translate="no">sudo dmsctl logs agent-backend</code>. <code translate="no">sudo dmsctl doctor</code> runs a wider check.</span>
                    </li>
                    <li><strong>HTTPS, the certificate and the address PCs use.</strong> Open <strong>Settings, Certificates and trust</strong> and compare the addresses of the server certificate with the address in the install command. The agent refuses a certificate made for another address. Check that the PC can reach the server on TCP 443 with a name it can resolve (see <a href="#before-enroll">Prepare the server</a> and <a href="#server-mode">Server mode</a>).</li>
                    <li><strong>The agent on the PC.</strong> Open <strong>Devices</strong>: the Last Check-in of the PC tells you if it talks to the server. If it does not, on the PC open Windows Event Viewer, Windows Logs, Application: the DMS agent service writes its messages there. A refused enrollment token is written to <code translate="no">C:\ProgramData\DMS\Diagnostics\last-enrollment-error.txt</code>. On the server open <strong>Agent delivery</strong> and press <strong>Run Connectivity Test</strong>. If the agent is old or broken, install it again with a fresh command from Enroll Devices.</li>
                    <li><strong>The job.</strong> Open <strong>Jobs</strong>, then the job: every PC has its own run with its state, output and last error. A job shown as canceled or expired explains itself in that last error (see <a href="#troubleshooting">Troubleshooting</a>). Fix the cause, then run it again.</li>
                    <li><strong>The module's own page.</strong> Each module checks its own setup: the <strong>Set up printing</strong> checklist on Printing, <strong>Imaging readiness</strong> on Imaging, <strong>Protection readiness</strong> under Protection, and the <strong>Test</strong> button on each connection under Settings, Integrations. They say in plain words what is missing.</li>
                    <li><strong>The audit log.</strong> Open <strong>Audit logs</strong> to see who changed what and when, for example a policy, a setting or a certificate that was changed just before the problem began. It cannot be edited.</li>
                </ol>
                <p>Still stuck? Write down the PC, the job, the time and the exact message, then look in <a href="#troubleshooting">Troubleshooting</a> and the <a href="#runbooks">Embedded runbooks</a>. The <a href="{{ route('admin.getting-started') }}">Getting started page</a> also shows quickly if a basic step has broken.</p>
            </section>

            <section id="troubleshooting" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Troubleshooting</h2>
                <ul class="dk-list">
                    <li>If agent install says file not found, rebuild release so updated installer scripts are included.</li>
                    <li>If enrollment token is missing or invalid, regenerate token and rerun script as Administrator.</li>
                    <li>If the install fails, the window stays open and says why; every run writes a log to C:\ProgramData\DMS\Diagnostics (agent-install-date-time.log). When an antivirus removed agent files, it lists what Microsoft Defender blocked and which files. When Windows App Control refused to start the agent, it names the policy (an old DMS lockdown, Smart App Control or the organization's policy) and what an administrator can do. With Smart App Control on, the installer stops before it changes anything and says how to switch it off; in evaluation it warns that Windows may switch it on later. Send that to the DMS team; do not switch Defender off.</li>
                    <li>If installer URL fails from client, use LAN IP or DNS host reachable from target machine.</li>
                    <li>If agent autobuild fails, verify .NET SDK 10.x (x64) is installed on the build host.</li>
                    <li>If auto-build fails with disk errors, free space or reduce publish footprint.</li>
                    <li>If the sign-in tile install is refused, the PC is not domain-joined yet. Join it first (see <a href="#guide-windows-signin">Windows sign-in</a>).</li>
                    <li>If a sweep shows no results, wait 1 to 2 minutes and reload. A sweep only runs after someone clicks Discover with sweep.</li>
                    <li>A job shows <strong>canceled</strong> or <strong>expired</strong> although nobody canceled it: housekeeping closes jobs that can never finish every 15 minutes. Canceled means the device was deleted or the job was canceled; expired means the device did not pick it up before the job expired, or picked it up and sent no answer within 24 hours (setting <code>jobs.stale_running_hours</code>). The reason is in the run's last error. Re-run it if it is still needed.</li>
                    <li>If the Group Policy menu is missing, no Samba AD connection is enabled. If its pages show "changes are unavailable", open Group Policy, Domain connection: the banner says what is missing (Administrator login, trusted host key, or the Samba tools).</li>
                    <li>If a PC's Group Policy report fails, the PC is not domain-joined or its agent is older than 1.7.9.</li>
                    <li>If a new user GPO is missing from a PC's report after Refresh Group Policy now, the person has not signed in again yet. User settings arrive at the next sign-in or at Windows' own refresh, about every 90 minutes.</li>
                    <li>If an OU group stays empty, DMS does not know the computer accounts. Add a directory source for the Samba AD domain that syncs computers (see Policies).</li>
                    <li>If a PC is skipped when you re-image it, the review page says why: usually an agent older than 1.8.0, a protection engine older than 0.7.0 (0.7.1 for an image with a sealed agent), no active boot environment, or a computer name Windows does not accept.</li>
                    <li>If a re-image shows <strong>stalled</strong>, the PC did not come back within 6 hours. Go to the PC: the WinPE logs are in <code>\DMSRecovery\logs</code>, the first-start log in <code>C:\DMSRecovery\logs\bootstrap.log</code>. See the Imaging part of the Operations Runbook below.</li>
                    <li>If a PC made from an image with a sealed agent does not appear, run <code>&amp; 'C:\Program Files\DMS Agent\Dms.Agent.Service.exe' seal-status</code> on it: it says whether it still waits (Windows setup not finished, or the image was not made with sysprep). A refused token (expired, used up, revoked) is in <code>C:\ProgramData\DMS\Diagnostics\last-enrollment-error.txt</code>.</li>
                    <li>If an image upload stops, choose the same file again and press Upload: it continues where the server stopped. A file stuck in "being checked" is finished by <code>php artisan dms:imaging:process</code>.</li>
                    <li>If a PC shows <strong>The protection engine is not running</strong>, it may still say Protected for the current session, but the clean disk for the next restart may not be prepared. Restart the PC; if it persists, open the device page and collect diagnostics with Diagnose this PC.</li>
                    <li>If a PC says <strong>Last restart did not reset this PC</strong>, the protection engine missed a session and a frozen session started in a disk that an earlier session had used, so changes from the last session may have survived one restart. The next restart resets it. The page also tells you when the agent restarted a stopped protection engine, or could not.</li>
                    <li>If a Native Protection install shows no progress for more than 15 minutes, check that the PC is on and online; long steps (copying Windows) can be quiet for a while. If it stays quiet, collect diagnostics with Diagnose this PC.</li>
                    <li>If a PC that reaches DMS through a VPN stays offline after a protected restart, someone has to sign in and connect the VPN first.</li>
                    <li>If you pressed Re-enroll by mistake, the PC stays unmanaged until you run the agent install command on it again, as administrator.</li>
                    <li>If the sign-in service log says the backend already has a different key for it, open the Windows sign-in service page and press Rotate the key. The service registers its key again by itself.</li>
                    <li>If Windows sign-in or its health page shows a directory server as not answering while the server itself is fine, check the Authentication Service log. Calls stuck inside the LDAP library are refused after 8 and the service restarts itself after 5 minutes; a manual restart is never required.</li>
                </ul>
            </section>

            <section id="runbooks" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Embedded runbooks</h2>
                @php
                    $runbookClass = 'dk-runbook max-h-[36rem] overflow-auto text-sm leading-6 [&_h1]:mt-2 [&_h1]:text-xl [&_h1]:font-semibold [&_h2]:mt-4 [&_h2]:text-lg [&_h2]:font-semibold [&_h3]:mt-3 [&_h3]:font-semibold [&_p]:mt-2 [&_ul]:mt-2 [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:mt-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_code]:rounded [&_code]:bg-slate-100 [&_code]:px-1 [&_pre]:mt-2 [&_pre]:overflow-x-auto [&_pre]:rounded-lg [&_pre]:bg-slate-100 [&_pre]:p-3 [&_table]:mt-2 [&_th]:border [&_th]:px-2 [&_td]:border [&_td]:px-2 [&_a]:text-skyline [&_a]:underline';
                    $renderRunbook = fn (string $text): string => \Illuminate\Support\Str::markdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
                    $runbooks = ['Operations Runbook' => [$operationsRunbook, $docsTranslated['operationsRunbook'] ?? false], 'Architecture' => [$architectureDoc, $docsTranslated['architectureDoc'] ?? false], 'Functions Guide' => [$functionsGuide, $docsTranslated['functionsGuide'] ?? false], 'Docs Maintenance Policy' => [$docsPolicy, $docsTranslated['docsPolicy'] ?? false]];
                    $englishReferenceCount = collect($runbooks)->filter(fn ($entry) => ! $entry[1])->count();
                @endphp
                @if (app()->getLocale() !== 'en' && $englishReferenceCount > 0)
                    <x-ui.alert tone="info" data-runbooks-english-only><span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-800">English reference</span> <span>The guides marked English reference have no copy in your language yet and are shown in English.</span> <span>Commands and file names stay exactly as written, so they can be copied as they are.</span></x-ui.alert>
                @endif
                @foreach ($runbooks as $runbookTitle => [$runbookText, $runbookIsTurkish])
                    <details class="dk-details" @if ($loop->first) open @endif>
                        <summary>{{ $runbookTitle }}@if (app()->getLocale() !== 'en' && ! $runbookIsTurkish) <span class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-800"><span>English reference</span></span>@endif</summary>
                        <article {!! $runbookIsTurkish ? 'lang="tr" ' : (app()->getLocale() === 'en' ? 'lang="en" ' : '') !!}translate="no" class="{{ $runbookClass }}">{!! $renderRunbook($runbookText) !!}</article>
                    </details>
                @endforeach
            </section>

            <section id="sources" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Reference</p>
                <h2>Documentation source files</h2>
                <p>Update these files whenever features or workflows change:</p>
                <div class="dk-code"><pre><code>docs/FUNCTIONS_GUIDE.md
docs/runbooks/operations.md
docs/architecture/architecture.md
docs/DOCS_MAINTENANCE_POLICY.md
backend/resources/views/admin/docs.blade.php</code></pre><button type="button" data-docs-copy>Copy</button></div>
            </section>

            {{-- ===================== CHANGELOG (last) ===================== --}}
            <section id="ui-updates" class="dk-section" data-docs-section>
                <p class="dk-eyebrow">Changelog</p>
                <h2>UI Update Log <span class="doc-kbd">Last update: 2026-12-08</span></h2>
                <p class="dk-lead">Newest first. Rule: when UI behavior or layout changes, update this section in the same change.</p>
                <details class="dk-details" data-docs-changelog>
                    <summary>Show all updates</summary>
                    <div class="dk-log">
                        @include('admin.docs.changelog-entries')
                    </div>
                </details>
            </section>

            <div class="dk-empty" data-docs-empty hidden>No section matches your search. Try a shorter word.</div>
            <p class="dk-top"><a href="#top" data-docs-top>Back to top</a></p>
        </div>
    </div>

    <script>
    (function () {
        var root = document.querySelector('[data-docs-root]');
        if (!root) return;
        var sections = Array.prototype.slice.call(root.querySelectorAll('[data-docs-section]'));
        var links = Array.prototype.slice.call(root.querySelectorAll('[data-docs-link]'));
        var groups = Array.prototype.slice.call(root.querySelectorAll('[data-docs-group]'));
        var navDetails = root.querySelector('[data-docs-nav-details]');
        var wide = window.matchMedia('(min-width: 1024px)');
        var icon = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>';

        function syncNav() { if (navDetails) { navDetails.open = wide.matches; } }
        syncNav();
        if (wide.addEventListener) wide.addEventListener('change', syncNav);

        function copyText(text, btn, done) {
            function ok() { var old = btn.textContent; btn.textContent = done; setTimeout(function () { btn.textContent = old; }, 1500); }
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(ok, function () { fallback(); });
            } else { fallback(); }
            function fallback() {
                var t = document.createElement('textarea'); t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
                document.body.appendChild(t); t.select();
                try { document.execCommand('copy'); ok(); } catch (e) {}
                document.body.removeChild(t);
            }
        }

        // Copy buttons on code blocks.
        root.querySelectorAll('[data-docs-copy]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var code = btn.parentNode.querySelector('pre');
                if (code) copyText(code.innerText.replace(/\s+$/, ''), btn, 'Copied');
            });
        });

        // Anchor (copy link) buttons on headings that have an id (section heading uses its section's id).
        root.querySelectorAll('.dk-section h2, .dk-section h3[id]').forEach(function (h) {
            var id = h.id || (h.parentNode && h.parentNode.id);
            if (!id) return;
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'dk-anchor'; b.innerHTML = icon;
            b.setAttribute('aria-label', 'Copy link to this section'); b.title = 'Copy link';
            b.addEventListener('click', function () {
                var url = location.href.split('#')[0] + '#' + id;
                history.replaceState(null, '', '#' + id);
                var span = document.createElement('span'); span.className = 'dk-muted'; span.textContent = 'Link copied'; span.setAttribute('role', 'status');
                copyText(url, b, '');
                h.appendChild(span); setTimeout(function () { if (span.parentNode) span.parentNode.removeChild(span); }, 1500);
            });
            h.appendChild(b);
        });

        // Scroll-spy.
        function setCurrent(id) {
            links.forEach(function (a) {
                if (a.getAttribute('data-docs-link') === id) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
            });
        }
        if ('IntersectionObserver' in window) {
            var seen = {};
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (e) { seen[e.target.id] = e.isIntersecting; });
                for (var i = 0; i < sections.length; i++) { if (seen[sections[i].id] && !sections[i].hidden) { setCurrent(sections[i].id); return; } }
            }, { rootMargin: '-80px 0px -60% 0px', threshold: 0 });
            sections.forEach(function (s) { io.observe(s); });
        }
        links.forEach(function (a) {
            a.addEventListener('click', function () { setCurrent(a.getAttribute('data-docs-link')); if (!wide.matches && navDetails) navDetails.open = false; });
        });

        // Search: filters the table of contents and hides sections without a match.
        var input = root.querySelector('[data-docs-search]');
        var count = root.querySelector('[data-docs-count]');
        // The words of the counter come from the page, so they are in the page language.
        var wordOne = (root.querySelector('[data-docs-word-one]') || {}).textContent || 'section matches';
        var wordMany = (root.querySelector('[data-docs-word-many]') || {}).textContent || 'sections match';
        var empty = root.querySelector('[data-docs-empty]');
        var changelog = root.querySelector('[data-docs-changelog]');
        var texts = sections.map(function (s) { return (s.textContent || '').toLowerCase(); });
        function filter() {
            var q = (input.value || '').trim().toLowerCase();
            var words = q.split(/\s+/).filter(Boolean);
            var shown = 0;
            sections.forEach(function (s, i) {
                var hit = words.every(function (w) { return texts[i].indexOf(w) !== -1; });
                s.hidden = !hit; if (hit) shown++;
                var a = root.querySelector('[data-docs-link="' + s.id + '"]');
                if (a) a.hidden = !hit;
            });
            groups.forEach(function (g) {
                var el = g.nextElementSibling, any = false;
                while (el && el.tagName === 'A') { if (!el.hidden) any = true; el = el.nextElementSibling; }
                g.hidden = !any;
            });
            if (changelog) changelog.open = words.length > 0 && !sections.filter(function (s) { return s.id === 'ui-updates'; })[0].hidden;
            if (empty) empty.hidden = shown !== 0;
            if (count) count.textContent = words.length ? (shown + ' ' + (shown === 1 ? wordOne : wordMany)) : '';
        }
        if (input) { input.addEventListener('input', filter); input.addEventListener('keydown', function (e) { if (e.key === 'Escape') { input.value = ''; filter(); } }); }

        // Video tutorials: a list item loads its video into the player; #video-<id> in the address opens that video.
        var player = root.querySelector('[data-tutorial-player]');
        if (player) {
            var items = Array.prototype.slice.call(root.querySelectorAll('[data-tutorial]'));
            var nowNum = root.querySelector('[data-tutorial-now-num]');
            var nowTitle = root.querySelector('[data-tutorial-now-title]');
            var nowIntro = root.querySelector('[data-tutorial-now-intro]');
            var nowSection = root.querySelector('[data-tutorial-now-section]');
            var nowPage = root.querySelector('[data-tutorial-now-page]');
            function pick(item, play) {
                if (!item || item.disabled || !item.getAttribute('data-src')) return;
                items.forEach(function (i) { if (i === item) i.setAttribute('aria-current', 'true'); else i.removeAttribute('aria-current'); });
                if (player.getAttribute('src') !== item.getAttribute('data-src')) { player.setAttribute('src', item.getAttribute('data-src')); player.load(); }
                nowNum.textContent = item.querySelector('.dk-vt-num').textContent;
                nowTitle.textContent = item.querySelector('.dk-vt-title').textContent;
                nowIntro.textContent = item.querySelector('.dk-vt-intro').textContent;
                var group = item.previousElementSibling;
                while (group && !group.classList.contains('dk-vt-group')) group = group.previousElementSibling;
                if (nowSection && group) nowSection.textContent = group.textContent;
                var page = item.getAttribute('data-page') || '';
                if (nowPage) { nowPage.hidden = page === ''; nowPage.setAttribute('href', page || '#'); }
                if (play) { var p = player.play(); if (p && p.catch) p.catch(function () {}); }
            }
            items.forEach(function (item) {
                item.addEventListener('click', function () {
                    pick(item, true);
                    history.replaceState(null, '', '#' + item.id);
                    if (!wide.matches) player.scrollIntoView({ behavior: 'smooth', block: 'center' });
                });
            });
            var wanted = (location.hash || '').replace(/^#/, '');
            if (wanted.indexOf('video-') === 0) {
                var target = document.getElementById(wanted);
                if (target && target.hasAttribute('data-tutorial')) {
                    pick(target, false);
                    var sec = document.getElementById('video-tutorials');
                    if (sec) setTimeout(function () { sec.scrollIntoView(); }, 0);
                    target.scrollIntoView({ block: 'nearest' });
                }
            }
        }

        var top = root.querySelector('[data-docs-top]');
        if (top) top.addEventListener('click', function (e) { e.preventDefault(); window.scrollTo({ top: 0, behavior: 'smooth' }); });
    })();
    </script>
    {{-- Modern view only: the docs reader (partials/modern-desk/docs): contents, article, on this page, search palette. --}}
    @include('partials.modern-desk.docs')
</x-admin-layout>
